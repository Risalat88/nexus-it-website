const test = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const crypto = require('node:crypto');
const { openStore } = require('../electron/store.cjs');
const { normalizeBase, dccBase, parseKey, signHeaders, request, assess, older } = require('../electron/probe.cjs');

test('normalizeBase adds https and api/v1, refuses plain http to live hosts', () => {
  assert.equal(normalizeBase('order.example.com'), 'https://order.example.com/api/v1/');
  assert.equal(normalizeBase('https://x.com/shop/api/v1'), 'https://x.com/shop/api/v1/');
  assert.equal(normalizeBase('http://127.0.0.1:8010'), 'http://127.0.0.1:8010/api/v1/');
  assert.throws(() => normalizeBase('http://order.example.com'), /https/);
});

test('pairing key, dcc base and signature match the server', () => {
  assert.equal(dccBase('https://x.com/shop/api/v1/'), 'https://x.com/shop/api/dcc/v1/');
  const key = parseKey(` dcc_abcdefgh12345678.${'a'.repeat(64)} `);
  assert.equal(key.key_id, 'dcc_abcdefgh12345678');
  assert.throws(() => parseKey('ABCDEF-GHIJKL-MNOPQR'), /dcc:rotate-key/);
  // Subfolder installs: Laravel signs the path from "api/" on.
  const h = signHeaders(key, 'POST', new URL('https://x.com/shop/api/dcc/v1/repair/clear_cache'), '{"a":1}');
  const sha = crypto.createHash('sha256').update('{"a":1}').digest('hex');
  const expected = crypto.createHmac('sha256', key.secret).update(`POST\napi/dcc/v1/repair/clear_cache\n${h['X-DCC-Timestamp']}\n${h['X-DCC-Nonce']}\n${sha}`).digest('hex');
  assert.equal(h['X-DCC-Signature'], expected);
  assert.equal(h['X-DCC-Key-Id'], 'dcc_abcdefgh12345678');
  assert.match(h['X-DCC-Nonce'], /^[A-Za-z0-9_-]{16,64}$/);
});

test('a hanging hosting times out without holding up a healthy one', async () => {
  const hang = http.createServer(() => {}).listen(0);
  const ok = http.createServer((_q, r) => r.end('{"ok":true}')).listen(0);
  try {
    const t0 = Date.now();
    const [slow, fast] = await Promise.allSettled([
      request(`http://127.0.0.1:${hang.address().port}/api/v1/`, 'dcc/health', { timeoutMs: 400 }),
      request(`http://127.0.0.1:${ok.address().port}/api/v1/`, 'dcc/health').then((d) => ({ d, at: Date.now() - t0 })),
    ]);
    assert.match(slow.reason.message, /No answer within 0.4 s/);
    assert.ok(fast.value.at < 390, `healthy hosting took ${fast.value.at} ms`); // answered before the hung one timed out
  } finally {
    hang.closeAllConnections(); hang.close(); ok.closeAllConnections(); ok.close();
  }
});

const health = (over = {}) => ({
  server_time: new Date().toISOString(), setup_type: 'hybrid', verticals: ['restaurant'], mfs_mode: 'trxid',
  cron: { lag_s: 30 }, backup: { age_h: 5 }, queue: { pending: 0, failed: 0, oldest_wait_s: 0 }, trxid_queue: 2,
  sims: [{ provider: 'bkash', is_active: true, used: 50, cap: 100 }], gps: { on_road: 0, stale: 0, orphans: 0 },
  ledger: { chain_ok: true, entries: 3 }, migrations: { pending: 0 }, apps: { min_version: '1.2.0', seen: [] },
  desk: [{ device: 'PC', last_sync_s: 8, unprinted: 0, printer_error: null }], alarms: [], stuck_orders: [], bt_printers: [], ...over,
});
const profile = { setup_type: 'hybrid', expected_vertical: 'restaurant', active_probes: undefined };

test('assess scores each probe and the worst wins', () => {
  assert.equal(assess(profile, health()).level, 'green');
  assert.equal(assess(profile, null, 'No answer').level, 'red');
  assert.equal(assess(profile, health({ cron: { lag_s: 120 } })).checks.cron.level, 'amber');
  assert.equal(assess(profile, health({ ledger: { chain_ok: false } })).level, 'red');
  assert.equal(assess(profile, health({ setup_type: 'mobile_only' })).checks.setup.level, 'red');
  assert.equal(assess(profile, health({ sims: [{ is_active: true, used: 95, cap: 100 }] })).checks.sims.level, 'amber');
  assert.equal(assess(profile, health({ apps: { min_version: '1.2.0', seen: [{ flavor: 'rider', version: '1.1.9+40' }] } })).checks.apps.level, 'amber');
  assert.equal(assess(profile, health({ desk: [{ device: 'PC', last_sync_s: 8, unprinted: 3 }] })).checks.desk.text, 'PC: 3 unprinted');
  assert.equal(assess(profile, health({ alarms: [{ tier: 'red' }] })).checks.alarms.level, 'amber');
  assert.match(assess(profile, health({ stuck_orders: [{ id: 4 }] })).checks.gps.text, /1 order\(s\) stuck/);
  const mobile = { setup_type: 'mobile_only' };
  assert.equal(assess(mobile, health({ setup_type: 'mobile_only', bt_printers: [{ app: 'manager', status: 'paper_out', age_s: 5 }] })).checks.printer.text, 'manager: paper out');
  // A probe switched off no longer counts.
  assert.equal(assess({ ...profile, active_probes: ['backup'] }, health({ cron: { lag_s: 999 } })).level, 'green');
  assert.ok(older('0.9.9', '1.0.0') && !older('1.0.0+5', '1.0.0'));
});

test('store never returns the encrypted secret with a profile', () => {
  const db = openStore(':memory:');
  db.insert({ profile_id: 'p1', display_name: 'A', setup_type: 'hybrid', api_base_url: 'https://a/api/v1/', expected_vertical: null, active_probes: ['cron'], ui_theme_badge: 'sky' }, Buffer.from('enc'));
  assert.deepEqual(Object.keys(db.profile('p1')).sort(), ['active_probes', 'api_base_url', 'display_name', 'expected_vertical', 'profile_id', 'setup_type', 'ui_theme_badge']);
  assert.equal(db.secret('p1').toString(), 'enc');
  assert.throws(() => db.update('p1', { api_base_url: 'https://evil/' }), /cannot be changed/);
  db.logFix('p1', 'clear_cache', true, 'ok');
  db.remove('p1');
  assert.equal(db.profiles().length, 0);
  assert.equal(db.fixes('p1').length, 0);
});
