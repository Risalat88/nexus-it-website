const test = require('node:test');
const assert = require('node:assert/strict');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');
const fs = require('node:fs');
const { openStore } = require('../electron/store.cjs');
const { merge3 } = require('../electron/merge.cjs');
const { ApiError, Offline, createApi } = require('../electron/api.cjs');
const { SyncEngine } = require('../electron/sync.cjs');
const { PrintQueue, EscPos, lanTransport } = require('../electron/printing.cjs');

const tmpStore = () => openStore(path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'nexis-pc-')), 'c.sqlite'));

/** Fake server: routes(method, path, opts) returns a body or throws ApiError/Offline. */
function fakeApi(routes) {
  const calls = [];
  const send = async (method, p, opts = {}) => { calls.push({ method, path: p, body: opts.body, query: opts.query }); return routes(method, p, opts); };
  return { calls, send, get: (p, query) => send('GET', p, { query }), post: (p, body) => send('POST', p, { body }) };
}

function engine(db, routes, role = 'manager') {
  const api = fakeApi(routes);
  const printed = [];
  const printer = new PrintQueue(db, { transport: (id) => async (bytes) => printed.push({ id, bytes }) });
  const e = new SyncEngine({ db, api, printer, role: () => role });
  return { e, api, printed };
}

const zone = { id: 1, name: 'Gulshan', sla_minutes: 30, base_fee: '50.00', is_active: 1 };
const manifest = { setup_type: 'hybrid', mfs_mode: 'trxid', vat_rate: 0.05 };

test('merge3 keeps local-only edits, takes server-only edits, server wins clashes', () => {
  const base = { sla_minutes: 30, base_fee: '50.00', is_active: 1, peak_buffer_min: 0 };
  const local = { ...base, sla_minutes: 35, is_active: false, peak_buffer_min: 5 };
  const server = { ...base, base_fee: '55.00', is_active: 0, peak_buffer_min: 10 };
  const r = merge3(base, local, server);
  assert.deepEqual(r.merged, { sla_minutes: 35, base_fee: '55.00', is_active: 0, peak_buffer_min: 10 });
  assert.deepEqual(r.pending, { sla_minutes: 35 });
  assert.deepEqual(r.conflicts, [{ field: 'peak_buffer_min', mine: 5, theirs: 10 }]);
});

test('pull caches rows; an offline edit survives a pull and is pushed with its base', async () => {
  const db = tmpStore();
  let server = { ...zone };
  const { e, api } = engine(db, (m, p, o) => {
    if (p === 'system/manifest') return manifest;
    if (p === 'desk/sync') return { cursor: 'c1', tables: { delivery_zones: [server] } };
    if (m === 'PATCH') {
      const theirs = server.sla_minutes;
      const c = o.body.changes.sla_minutes;
      if (theirs !== c.base) return { row: server, conflicts: [{ field: 'sla_minutes', base: c.base, mine: c.value, theirs }] };
      server = { ...server, sla_minutes: c.value };
      return { row: server, conflicts: [] };
    }
    throw new Error(`unexpected ${p}`);
  });

  await e.pull();
  assert.equal(db.kv.get('cursor'), 'c1');
  e.edit('delivery_zones', 1, { sla_minutes: 40 });
  assert.equal(db.rows('delivery_zones')[0]._pending, true);
  assert.throws(() => e.edit('delivery_zones', 1, { name: 'X' }), /Not editable/);

  server = { ...server, base_fee: '60.00' }; // another PC changed the fee meanwhile
  await e.pull();
  assert.deepEqual([db.rows('delivery_zones')[0].sla_minutes, db.rows('delivery_zones')[0].base_fee], [40, '60.00']);

  await e.pushEdits();
  assert.deepEqual(api.calls.at(-1).body, { changes: { sla_minutes: { base: 30, value: 40 } } });
  assert.equal(server.sla_minutes, 40);
  assert.equal(db.rows('delivery_zones')[0]._pending, false);

  e.edit('delivery_zones', 1, { sla_minutes: 45 });
  server = { ...server, sla_minutes: 50 };
  await e.pushEdits(); // stale base 40: the server keeps 50 and the clash is logged
  assert.equal(db.rows('delivery_zones')[0].sla_minutes, 50);
  assert.equal(db.prepare('SELECT field FROM conflicts').get().field, 'sla_minutes');
});

test('table fired offline prints the KOT at once, uploads in order later, and splits the bill', async () => {
  const db = tmpStore();
  db.kv.set('printers', { kot: 'lan:10.0.0.9', paper: 'mm58' });
  db.kv.set('manifest', manifest);
  let online = false;
  const { e, api, printed } = engine(db, (m, p, o) => {
    if (!online) throw new Offline('down');
    if (p === 'desk/dine-in') return { order_id: 7, client_ref: o.body.client_ref, total: '420.00' };
    if (p === 'desk/dine-in/settle') return { orders: [] };
    throw new Error(`unexpected ${p}`);
  }, 'cashier');

  const tab = e.openTab('4');
  assert.equal(e.openTab('4').id, tab.id);
  e.setLines(tab.id, [{ menu_item_id: 3, name: 'Biryani', price: 200, qty: 2 }]);
  e.fire(tab.id);
  await e.printer.drain();
  assert.equal(printed.length, 1);
  assert.match(printed[0].bytes.toString('latin1'), /2 x Biryani/);

  await assert.rejects(e.flushOutbox(), Offline);
  assert.equal(e.pendingCount(), 1);
  assert.deepEqual(e.bill(tab.id).total, 420); // offline: local prices + 5% VAT from the manifest

  const bills = e.settle(tab.id, { mode: 'equal', guests: 3 });
  assert.deepEqual(bills.map((b) => b.total), [140, 140, 140]);
  await e.printer.drain();
  assert.equal(printed.length, 4);
  assert.deepEqual(e.tabs(), []);

  online = true;
  await e.flushOutbox();
  assert.deepEqual(api.calls.filter((c) => c.method === 'POST').map((c) => c.path), ['desk/dine-in', 'desk/dine-in', 'desk/dine-in/settle']);
  assert.equal(e.pendingCount(), 0);
});

test('items split scales each guest share to the server total', () => {
  const db = tmpStore();
  const { e } = engine(db, () => ({}), 'cashier');
  const tab = e.openTab('9');
  e.setLines(tab.id, [{ menu_item_id: 1, name: 'Tea', price: 30, qty: 1 }, { menu_item_id: 2, name: 'Kebab', price: 270, qty: 1 }]);
  const ref = e.fire(tab.id).fired[0].client_ref;
  db.prepare("INSERT INTO records (tbl, id, base) VALUES ('orders', 5, ?)").run(JSON.stringify({ id: 5, client_ref: ref, total: '315.00' }));
  const bills = e.settle(tab.id, { mode: 'items', assign: [1, 2] });
  assert.deepEqual(bills.map((b) => b.total), [31.5, 283.5]);
});

test('outbox: a rejected upload is parked as failed and later items still go', async () => {
  const db = tmpStore();
  const { e } = engine(db, (m, p) => {
    if (p.startsWith('desk/alarms/1')) throw new ApiError(422, 'No such alarm');
    return {};
  }, 'kitchen');
  e.enqueue('ackAlarm', { alarmId: 1 });
  e.enqueue('ackAlarm', { alarmId: 2 });
  await e.flushOutbox();
  assert.deepEqual(db.prepare('SELECT status, last_error FROM outbox').all(), [{ status: 'failed', last_error: 'No such alarm' }]);
  await assert.rejects(e.action('reverse', { entryId: 1, pin: '1234', reason: 'x' }), /role cannot/);
});

test('print queue retries with backoff, skips a dead printer, dedupes slips', async () => {
  const db = tmpStore();
  let t = 1000;
  const alerts = [];
  let paperIn = false;
  const q = new PrintQueue(db, { now: () => t, transport: (id) => async () => { if (id === 'lan:dead' || !paperIn) throw Object.assign(new Error('Out of paper'), { paperOut: true }); } });
  q.on('alert', (a) => alerts.push(a));
  assert.equal(q.enqueue('kot', 1, 'lan:k', Buffer.from('a')), true);
  assert.equal(q.enqueue('kot', 1, 'lan:k', Buffer.from('a')), false);
  q.enqueue('kot', 2, 'lan:k', Buffer.from('b'));
  await q.drain();
  assert.equal(alerts.length, 1); // second job on the same printer waits for the next pass
  assert.equal(alerts[0].paperOut, true);
  paperIn = true;
  await q.drain();
  assert.equal(q.isPrinted('kot', 1), false); // still backing off
  t += 2000;
  await q.drain();
  assert.deepEqual([q.isPrinted('kot', 1), q.isPrinted('kot', 2)], [true, true]);
});

test('LAN printer: paper-out status refuses the job; ready status gets the bytes', async () => {
  let paperOut = true;
  let received = Buffer.alloc(0);
  const server = net.createServer((s) => {
    s.once('data', () => s.write(Buffer.from([paperOut ? 0x72 : 0x12])));
    s.on('data', (d) => { received = Buffer.concat([received, d]); });
  });
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const send = lanTransport('127.0.0.1', server.address().port, 2000);
  await assert.rejects(send(Buffer.from('KOT')), (e) => e.paperOut === true);
  paperOut = false;
  received = Buffer.alloc(0);
  await send(Buffer.from('KOT'));
  await new Promise((r) => setTimeout(r, 50));
  assert.ok(received.includes(Buffer.from('KOT')));
  server.close();
});

test('ESC/POS rows fit the paper width', () => {
  const line = new EscPos('mm58').row('2 x Chicken Biryani Special Family Pack', 'Tk 1250.00').build().subarray(2).toString('latin1').split('\n')[0]; // skip ESC @
  assert.equal(line.length, 32);
  assert.ok(line.endsWith('Tk 1250.00'));
});

test('finished orders from before local midnight are pruned, whatever their UTC offset', async () => {
  const db = tmpStore();
  const now = new Date(2026, 11, 19, 10, 0).getTime();
  const midnight = new Date(2026, 11, 19).getTime();
  const dhaka = (ms) => new Date(ms + 6 * 3600e3).toISOString().replace('Z', '+06:00');
  const orders = [
    { id: 1, status: 'delivered', updated_at: dhaka(midnight - 30 * 60e3) },
    { id: 2, status: 'delivered', updated_at: dhaka(midnight + 30 * 60e3) },
    { id: 3, status: 'preparing', updated_at: dhaka(midnight - 30 * 60e3) },
  ];
  const api = fakeApi((m, p) => (p === 'system/manifest' ? manifest : { cursor: dhaka(now), tables: { orders } }));
  const e = new SyncEngine({ db, api, printer: new PrintQueue(db, { transport: () => async () => {} }), role: () => 'manager', now: () => now });
  await e.pull();
  assert.deepEqual(db.rows('orders').map((o) => o.id).sort(), [2, 3]);
});

const { checkServerUrl, pageGuard } = require('../electron/guard.cjs');

test('staff sign-in never goes over plain http outside this shop', () => {
  for (const ok of ['https://shop.com/api/v1', 'http://127.0.0.1:8123/api/v1/', 'http://localhost:8000/api/v1/', 'http://192.168.1.20/api/v1/', 'http://10.0.0.5/api/v1/', 'http://172.20.1.1/api/v1/', 'http://nexis.test/api/v1/']) {
    assert.ok(checkServerUrl(ok).endsWith('/'), ok);
  }
  for (const bad of ['http://shop.com/api/v1/', 'http://172.32.0.1/api/v1/', 'http://8.8.8.8/api/v1/', 'ftp://shop.com/', 'file:///C:/x']) {
    assert.throws(() => checkServerUrl(bad), undefined, bad);
  }
});

test('IPC answers only the bundled page, not any file:// page or a look-alike dev origin', () => {
  const index = path.join(os.tmpdir(), 'nexis', 'dist', 'renderer', 'index.html');
  const prod = pageGuard({ dev: false, devUrl: 'http://localhost:5173', indexFile: index });
  const own = require('node:url').pathToFileURL(index).href;
  assert.ok(prod(own));
  assert.ok(prod(`${own}#/queue`));
  assert.ok(!prod(require('node:url').pathToFileURL(path.join(os.tmpdir(), 'evil.html')).href));
  assert.ok(!prod('https://evil.example/'));
  assert.ok(!prod(undefined));
  const dev = pageGuard({ dev: true, devUrl: 'http://localhost:5173', indexFile: index });
  assert.ok(dev('http://localhost:5173/#/pos'));
  assert.ok(!dev('http://localhost:51730/'));
});

test('exports download as bytes with the server file name; a licence lock reads as a plain message', async () => {
  const fetchImpl = async (url) => (String(url).includes('owner/export')
    ? new Response(Buffer.from('id,total\n1,250\n'), { headers: { 'content-disposition': 'attachment; filename="orders-2026-12-20.csv"' } })
    : new Response(JSON.stringify({ error: 'ordering_paused' }), { status: 402 }));
  const api = createApi({ baseUrl: () => 'https://api.test/api/v1/', token: () => 't', fetchImpl, sleep: async () => {} });
  const file = await api.download('owner/export/orders', { format: 'csv' });
  assert.equal(file.name, 'orders-2026-12-20.csv');
  assert.equal(file.bytes.toString(), 'id,total\n1,250\n');
  await assert.rejects(api.post('orders', {}), (e) => e.status === 402 && /licence is locked/.test(e.message));
});
