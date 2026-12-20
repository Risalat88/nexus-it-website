const { EventEmitter } = require('node:events');
const { randomUUID } = require('node:crypto');
const { Offline, ApiError, backoff } = require('./api.cjs');
const { merge3, same } = require('./merge.cjs');
const { kotSlip, billSlip } = require('./printing.cjs');

const MGR = ['manager', 'owner'];
const KITCHEN = ['kitchen', 'manager', 'owner'];
const COUNTER = ['cashier', 'manager', 'owner'];

const id = (v) => { const n = Number(v); if (!Number.isInteger(n) || n <= 0) throw new Error('Bad id'); return n; };
const str = (v, max = 255) => { if (typeof v !== 'string' || v.length > max) throw new Error('Bad text'); return v; };

/** Every server call the renderer can trigger, by name. queue: safe to retry later (server-side idempotent), so it survives offline. */
const ACTIONS = {
  acceptCod: { roles: MGR, req: (a) => ['POST', `manager/orders/${id(a.orderId)}/accept`] },
  cancelOrder: { roles: MGR, req: (a) => ['POST', `manager/orders/${id(a.orderId)}/cancel`] },
  approveTrxId: { roles: MGR, trxid: true, req: (a) => ['POST', `manager/orders/${id(a.orderId)}/approve-trxid`, { received_amount: Number(a.receivedAmount) }] },
  kitchenStatus: { roles: KITCHEN, req: (a) => ['POST', `kitchen/orders/${id(a.orderId)}/status`, { status: str(a.status, 20) }] },
  handover: { roles: KITCHEN, req: (a) => ['POST', `kitchen/orders/${id(a.orderId)}/handover`, { pin: str(a.pin, 4) }] },
  ackAlarm: { roles: KITCHEN, queue: true, req: (a) => ['POST', `desk/alarms/${id(a.alarmId)}/ack`] },
  capacity: { roles: MGR, req: (a) => ['GET', 'manager/capacity', undefined, { date: a.date }] },
  publishQuotas: { roles: MGR, req: (a) => ['POST', 'manager/quotas/publish', { date: str(a.date, 10), items: a.items }] },
  restock: { roles: MGR, req: (a) => ['POST', 'manager/pantry/restocks', a] },
  wastage: { roles: MGR, req: (a) => ['POST', 'manager/pantry/wastage', { raw_ingredient_id: id(a.raw_ingredient_id), qty: Number(a.qty), reason: str(a.reason) }] },
  journal: { roles: MGR, req: (a) => ['GET', 'desk/journal', undefined, { from: a.from, to: a.to }] },
  reverse: { roles: MGR, req: (a) => ['POST', `desk/journal/${id(a.entryId)}/reverse`, { pin: str(a.pin, 8), reason: str(a.reason) }] },
  pnl: { roles: ['owner'], req: (a) => ['GET', 'desk/reports/pnl', undefined, { from: a.from, to: a.to }] },
  dineIn: { roles: COUNTER, queue: true, req: (a) => ['POST', 'desk/dine-in', a] },
  settle: { roles: COUNTER, queue: true, req: (a) => ['POST', 'desk/dine-in/settle', a] },
};

/** Mirrors DeskController::EDITABLE: the only fields this PC edits offline and merges. */
const EDITABLE = {
  delivery_zones: ['sla_minutes', 'peak_buffer_min', 'base_fee', 'on_time_bonus', 'late_base_fee', 'is_active'],
  raw_ingredients: ['low_stock_threshold'],
  mfs_personal_sims: ['monthly_cap', 'is_active'],
};

const FINAL = ['delivered', 'cancelled', 'voided'];

class SyncEngine extends EventEmitter {
  constructor({ db, api, printer, role, now = Date.now }) {
    super();
    Object.assign(this, { db, api, printer, role, now, online: false, lastError: null, lastSyncAt: null, running: false, ticking: null });
  }

  start() {
    this.running = true;
    const loop = async () => {
      if (!this.running) return;
      await this.tick();
      if (this.running) this.timer = setTimeout(loop, 5000 + Math.random() * 5000); // 5-10 s polling; no sockets on shared hosting
    };
    loop();
  }

  stop() { this.running = false; clearTimeout(this.timer); }

  wake() { if (this.running) this.tick(); }

  /** One pass at a time; a wake during a pass runs one more pass right after it. */
  tick() {
    if (this.ticking) { this.again = true; return this.ticking; }
    this.ticking = (async () => {
      do { this.again = false; await this.pass(); } while (this.again);
    })().finally(() => { this.ticking = null; });
    return this.ticking;
  }

  async pass() {
    try {
      await this.flushOutbox();
      await this.pushEdits();
      await this.pull();
      Object.assign(this, { online: true, lastError: null, lastSyncAt: this.now() });
    } catch (e) {
      Object.assign(this, { online: !(e instanceof Offline), lastError: e.message });
    }
    await this.printer.drain().catch(() => {});
    this.emit('changed');
  }

  async pull() {
    if (!this.db.kv.get('manifest') || this.now() - this.db.kv.get('manifest_at', 0) > 60000) {
      this.db.kv.set('manifest', await this.api.get('system/manifest'));
      this.db.kv.set('manifest_at', this.now());
    }
    const stuck = this.db.prepare('SELECT count(*) AS n, max(last_error) AS error FROM print_jobs WHERE kot_printed = 0').get();
    const res = await this.api.get('desk/sync', { since: this.db.kv.get('cursor') ?? undefined, unprinted: stuck.n, printer_error: stuck.error ?? undefined });
    const conflicts = [];
    this.db.transaction(() => {
      for (const [tbl, rows] of Object.entries(res.tables)) for (const row of rows) conflicts.push(...this.receive(tbl, row));
      this.db.kv.set('cursor', res.cursor);
      // Finished orders drop out once the day is over; julianday compares instants, whatever offset each timestamp carries.
      this.db.prepare(`DELETE FROM records WHERE tbl = 'orders' AND json_extract(base, '$.status') IN (${FINAL.map(() => '?').join(',')}) AND julianday(json_extract(base, '$.updated_at')) < julianday(?)`)
        .run(...FINAL, new Date(new Date(this.now()).setHours(0, 0, 0, 0)).toISOString());
    })();
    if (conflicts.length) this.emit('conflicts', conflicts);
    this.autoKot(res.tables.orders ?? []);
  }

  /** Stores a server row; if this PC has unsent edits to it, 3-way merges them field by field. */
  receive(tbl, row) {
    const cur = this.db.prepare('SELECT base, local FROM records WHERE tbl = ? AND id = ?').get(tbl, row.id);
    let local = null;
    let conflicts = [];
    if (cur?.local) {
      const r = merge3(JSON.parse(cur.base), JSON.parse(cur.local), row);
      conflicts = r.conflicts.map((c) => ({ tbl, row_id: row.id, ...c }));
      if (Object.keys(r.pending).length) local = JSON.stringify(r.merged);
    }
    this.db.prepare('INSERT INTO records (tbl, id, base, local) VALUES (?, ?, ?, ?) ON CONFLICT (tbl, id) DO UPDATE SET base = excluded.base, local = excluded.local')
      .run(tbl, row.id, JSON.stringify(row), local);
    this.logConflicts(conflicts);
    return conflicts;
  }

  logConflicts(list) {
    const ins = this.db.prepare('INSERT INTO conflicts (tbl, row_id, field, mine, theirs, at) VALUES (?, ?, ?, ?, ?, ?)');
    for (const c of list) ins.run(c.tbl, c.row_id, c.field, JSON.stringify(c.mine), JSON.stringify(c.theirs), this.now());
  }

  /** Renderer edit of a whitelisted field; saved locally first, so it works offline. */
  edit(tbl, rowId, patch) {
    const fields = EDITABLE[tbl] ?? [];
    const bad = Object.keys(patch).filter((f) => !fields.includes(f));
    if (bad.length) throw new Error(`Not editable here: ${bad.join(', ')}`);
    const cur = this.db.prepare('SELECT base, local FROM records WHERE tbl = ? AND id = ?').get(tbl, id(rowId));
    if (!cur) throw new Error('Not found');
    const next = { ...JSON.parse(cur.local ?? cur.base), ...patch };
    this.db.prepare('UPDATE records SET local = ? WHERE tbl = ? AND id = ?').run(JSON.stringify(next), tbl, rowId);
    this.wake();
    return next;
  }

  /** Sends each locally edited field with the base it was edited from; the server applies it only if nobody changed it since. */
  async pushEdits() {
    for (const r of this.db.prepare('SELECT tbl, id, base, local FROM records WHERE local IS NOT NULL').all()) {
      const base = JSON.parse(r.base);
      const local = JSON.parse(r.local);
      const changes = Object.fromEntries((EDITABLE[r.tbl] ?? []).filter((f) => !same(local[f], base[f])).map((f) => [f, { base: base[f], value: local[f] }]));
      if (!Object.keys(changes).length) {
        this.db.prepare('UPDATE records SET local = NULL WHERE tbl = ? AND id = ?').run(r.tbl, r.id);
        continue;
      }
      try {
        const res = await this.api.send('PATCH', `desk/records/${r.tbl}/${r.id}`, { body: { changes } });
        // Accepted fields are now on the server; conflicting ones keep the server value (logged for the manager).
        this.db.prepare('UPDATE records SET base = ?, local = NULL WHERE tbl = ? AND id = ?').run(JSON.stringify({ ...base, ...res.row }), r.tbl, r.id);
        this.logConflicts(res.conflicts.map((c) => ({ tbl: r.tbl, row_id: r.id, ...c })));
        if (res.conflicts.length) this.emit('conflicts', res.conflicts);
      } catch (e) {
        if (!(e instanceof ApiError) || e.retryable) throw e;
        this.db.prepare('UPDATE records SET local = NULL WHERE tbl = ? AND id = ?').run(r.tbl, r.id);
        this.logConflicts(Object.keys(changes).map((field) => ({ tbl: r.tbl, row_id: r.id, field, mine: changes[field].value, theirs: `rejected: ${e.message}` })));
      }
    }
  }

  async action(name, args = {}) {
    const def = ACTIONS[name];
    if (!def) throw new Error(`Unknown action ${name}`);
    if (!def.roles.includes(this.role())) throw new Error('Your role cannot do this.');
    if (def.trxid && this.db.kv.get('manifest')?.mfs_mode !== 'trxid') throw new Error('TrxID approval is off for this restaurant.');
    const [method, path, body, query] = def.req(args);
    if (def.queue && this.pendingCount() > 0) return this.enqueue(name, args); // keep order behind earlier offline work
    try {
      const res = await this.api.send(method, path, { body, query, attempts: def.queue ? 1 : 3 });
      this.wake();
      return res;
    } catch (e) {
      if (def.queue && (e instanceof Offline || (e instanceof ApiError && e.retryable))) return this.enqueue(name, args);
      throw e;
    }
  }

  enqueue(action, args) {
    this.db.prepare('INSERT INTO outbox (action, args, created_at) VALUES (?, ?, ?)').run(action, JSON.stringify(args), this.now());
    this.wake();
    return { queued: true };
  }

  pendingCount() { return this.db.prepare("SELECT count(*) AS n FROM outbox WHERE status = 'pending'").get().n; }

  /** In order; stops at the first item that cannot go yet so later items never overtake it. */
  async flushOutbox() {
    for (const m of this.db.prepare("SELECT * FROM outbox WHERE status = 'pending' ORDER BY id").all()) {
      if (m.next_attempt_at > this.now()) return;
      const [method, path, body, query] = ACTIONS[m.action].req(JSON.parse(m.args));
      try {
        await this.api.send(method, path, { body, query, attempts: 1 });
        this.db.prepare('DELETE FROM outbox WHERE id = ?').run(m.id);
      } catch (e) {
        if (e instanceof Offline) throw e;
        if (e instanceof ApiError && e.retryable) {
          this.db.prepare('UPDATE outbox SET attempts = attempts + 1, next_attempt_at = ?, last_error = ? WHERE id = ?').run(this.now() + backoff(m.attempts + 1), e.message, m.id);
          return;
        }
        this.db.prepare("UPDATE outbox SET status = 'failed', attempts = attempts + 1, last_error = ? WHERE id = ?").run(e.message, m.id);
      }
    }
  }

  retryFailed(outboxId) { this.db.prepare("UPDATE outbox SET status = 'pending', next_attempt_at = 0 WHERE id = ? AND status = 'failed'").run(id(outboxId)); this.wake(); }

  discardFailed(outboxId) { this.db.prepare("DELETE FROM outbox WHERE id = ? AND status = 'failed'").run(id(outboxId)); }

  /** App orders the manager accepted print here once, if this PC drives the kitchen printer. Table orders print when fired. */
  autoKot(orders) {
    const p = this.db.kv.get('printers', {});
    if (!p.kot || !p.autoKot) return;
    for (const o of orders) {
      if (o.mode !== 'dine_in' && o.kot_requested_at && ['accepted', 'preparing'].includes(o.status)) this.printer.enqueue('kot', o.id, p.kot, kotSlip(o, p.paper));
    }
  }

  printKot(order) {
    const p = this.db.kv.get('printers', {});
    if (!p.kot) throw new Error('Set the kitchen printer first (Printers screen).');
    if (!this.printer.enqueue('kot', order.id, p.kot, kotSlip(order, p.paper))) this.printer.reprint('kot', order.id);
    this.wake();
  }

  // ---- Dine-in tables: held on this PC, so the counter keeps working offline ----

  tabs() { return this.db.prepare("SELECT * FROM tabs WHERE status = 'open' ORDER BY table_label").all().map((t) => ({ ...t, lines: JSON.parse(t.lines), fired: JSON.parse(t.fired) })); }

  tab(tabId) {
    const t = this.db.prepare('SELECT * FROM tabs WHERE id = ?').get(str(tabId, 40));
    if (!t) throw new Error('Table not found');
    return { ...t, lines: JSON.parse(t.lines), fired: JSON.parse(t.fired) };
  }

  openTab(table) {
    const label = str(table, 20).trim();
    if (!label) throw new Error('Table name needed');
    const open = this.db.prepare("SELECT id FROM tabs WHERE table_label = ? AND status = 'open'").get(label);
    if (open) return this.tab(open.id);
    const tabId = randomUUID();
    this.db.prepare('INSERT INTO tabs (id, table_label, updated_at) VALUES (?, ?, ?)').run(tabId, label, this.now());
    return this.tab(tabId);
  }

  setLines(tabId, lines) {
    const clean = lines.map((l) => ({ menu_item_id: id(l.menu_item_id), name: str(l.name), price: Number(l.price), qty: Math.min(50, id(l.qty)) }));
    this.db.prepare('UPDATE tabs SET lines = ?, updated_at = ? WHERE id = ?').run(JSON.stringify(clean), this.now(), this.tab(tabId).id);
    return this.tab(tabId);
  }

  /** Prints the KOT now and queues the server order; the client_ref makes the upload safe to retry. */
  fire(tabId) {
    const t = this.tab(tabId);
    if (!t.lines.length) throw new Error('Nothing to send');
    const p = this.db.kv.get('printers', {});
    const ref = randomUUID();
    this.db.transaction(() => {
      this.db.prepare('UPDATE tabs SET lines = ?, fired = ?, updated_at = ? WHERE id = ?')
        .run('[]', JSON.stringify([...t.fired, { client_ref: ref, lines: t.lines, at: new Date(this.now()).toISOString() }]), this.now(), t.id);
      if (p.kot) this.printer.enqueue('kot', `tab:${ref}`, p.kot, kotSlip({ label: `Table ${t.table_label}`, items: t.lines, kot_requested_at: new Date(this.now()).toISOString() }, p.paper));
      this.db.prepare('INSERT INTO outbox (action, args, created_at) VALUES (?, ?, ?)')
        .run('dineIn', JSON.stringify({ client_ref: ref, table: t.table_label, items: t.lines.map((l) => ({ menu_item_id: l.menu_item_id, qty: l.qty })) }), this.now());
    })();
    this.wake();
    return this.tab(tabId);
  }

  /** Bill for the whole table: the server's order totals once synced, else local prices plus VAT from the manifest. */
  bill(tabId) {
    const t = this.tab(tabId);
    const orders = new Map(this.db.rows('orders').filter((o) => o.client_ref).map((o) => [o.client_ref, o]));
    const vat = Number(this.db.kv.get('manifest')?.vat_rate ?? 0);
    const lines = t.fired.flatMap((f) => f.lines.map((l) => ({ ...l, client_ref: f.client_ref, amount: l.price * l.qty })));
    const total = t.fired.reduce((sum, f) => {
      const server = orders.get(f.client_ref);
      return sum + (server ? Number(server.total) : f.lines.reduce((s, l) => s + l.price * l.qty, 0) * (1 + vat));
    }, 0);
    return { table: t.table_label, lines, total: Math.round(total * 100) / 100 };
  }

  /**
   * Splits the bill (equal shares, or by which guest had which line; shares scale to the total so VAT is shared fairly),
   * prints one slip per guest, and queues the cash settlement. The ledger gets one cash receipt per order either way.
   */
  settle(tabId, { mode = 'equal', guests = 1, assign = [] } = {}) {
    const t = this.tab(tabId);
    const { table, lines, total } = this.bill(tabId);
    if (!lines.length) throw new Error('Nothing has been sent to the kitchen for this table');
    const n = Math.max(1, Math.min(20, mode === 'items' ? Math.max(...assign.map(Number), 1) : id(guests)));
    const raw = Array.from({ length: n }, (_, g) => (mode === 'items' ? lines.filter((_, i) => Number(assign[i] ?? 1) === g + 1) : lines));
    const sums = raw.map((ls) => ls.reduce((s, l) => s + l.amount, 0));
    const scale = mode === 'items' ? total / (sums.reduce((a, b) => a + b, 0) || 1) : 1 / n;
    const shares = sums.map((s) => Math.round((mode === 'items' ? s : total) * scale * 100) / 100);
    shares[n - 1] = Math.round((total - shares.slice(0, -1).reduce((a, b) => a + b, 0)) * 100) / 100; // rounding goes to the last guest
    const bills = shares.map((share, g) => ({ table, guest: g + 1, of: n, lines: raw[g].map((l) => ({ ...l, amount: Math.round(l.amount * (mode === 'items' ? scale : 1 / n) * 100) / 100 })), total: share }));

    const p = this.db.kv.get('printers', {});
    const printer = p.bill || p.kot;
    this.db.transaction(() => {
      if (printer) bills.forEach((b) => this.printer.enqueue('bill', `${t.id}:${b.guest}`, printer, billSlip(b, p.paper)));
      this.db.prepare('INSERT INTO outbox (action, args, created_at) VALUES (?, ?, ?)').run('settle', JSON.stringify({ client_refs: t.fired.map((f) => f.client_ref) }), this.now());
      this.db.prepare("UPDATE tabs SET status = 'closed', updated_at = ? WHERE id = ?").run(this.now(), t.id);
    })();
    this.wake();
    return bills;
  }
}

module.exports = { SyncEngine, ACTIONS, EDITABLE };
