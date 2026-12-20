const crypto = require('node:crypto');

const TIMEOUT_MS = 6000;
const PROBES = ['cron', 'backup', 'offsite', 'queue', 'trxid', 'ledger', 'gps', 'sims', 'alarms', 'apps', 'migrations', 'desk', 'printer', 'clock', 'license', 'vps'];
const FIXES = {
  run_hosting_check: { label: 'Run hosting check', tone: 'green', detail: 'Read-only: DB triggers, writable folders, cron, backups, queue.' },
  release_expired_locks: { label: 'Release expired order locks', tone: 'green', detail: 'Releases expired quota locks held by abandoned checkouts.' },
  redispatch_order: { label: 'Re-dispatch order', tone: 'amber', detail: 'Takes the order off its silent rider and puts it back in the gig feed. Refused once the food is picked up.', perOrder: true },
  retry_failed_jobs: { label: 'Retry failed SMS / webhooks', tone: 'amber', detail: 'Re-queues every failed job. Customers may get an SMS or push they missed.' },
  reset_frozen_timer: { label: 'Reset frozen scheduler timer', tone: 'amber', detail: 'Clears stuck scheduler locks so quota release, queue and backups run again.' },
  clear_cache: { label: 'Clear caches', tone: 'amber', detail: 'Clears the config, route, view and event caches. First requests are slower.' },
  verify_offsite_backup: { label: 'Verify off-site backup', tone: 'green', detail: 'Read-only: checks the newest S3/B2 copy exists with the size that was uploaded.' },
  run_migrations: { label: 'Run pending migrations', tone: 'red', detail: 'Changes the live database schema. Take a verified backup first.' },
};
const DUE_SOON_DAYS = 7;

/** Active | Due Soon | Grace | Read-Only Locked, from the hosting's tenant_licenses row. */
function licenseBadge(l, now = Date.now()) {
  if (!l) return { label: 'Unknown', level: 'gray' };
  if (l.status === 'read_only_locked') return { label: 'Read-Only Locked', level: 'red' };
  if (l.status === 'grace') return { label: 'Grace', level: 'amber' };
  const days = l.paid_until ? Math.floor((Date.parse(`${l.paid_until}T23:59:59`) - now) / 864e5) : null;
  if (days !== null && days <= DUE_SOON_DAYS) return { label: 'Due Soon', level: 'amber', days };
  return { label: 'Active', level: 'green', days };
}

/** One line on whether the box needs more room: 4 GB -> 8 GB -> a second VPS. */
function vpsPressure(v) {
  if (!v || v.ram_total_mb == null) return { level: v?.disk_used_pct > 70 ? 'amber' : 'green', text: v?.disk_used_pct == null ? 'Shared hosting: RAM and disk hidden' : `Disk ${v.disk_used_pct}% used; RAM hidden (shared hosting)` };
  const ramTight = v.ram_available_pct < 10 || v.swap_used_pct > 50;
  const ramWarm = v.ram_available_pct < 20 || v.swap_used_pct > 20;
  const cpuBusy = v.load_1m != null && v.cpus && v.load_1m > v.cpus;
  const disk = v.disk_used_pct ?? 0;
  const level = disk > 85 || ramTight ? 'red' : disk > 70 || ramWarm || cpuBusy ? 'amber' : 'green';
  const next = v.ram_total_mb < 6000 ? 'resize to 8 GB' : 'add a second VPS (move busy clients off)';
  const why = [ramTight || ramWarm ? `RAM ${v.ram_available_pct}% free, swap ${v.swap_used_pct}%` : null, cpuBusy ? `load ${v.load_1m} on ${v.cpus} CPU(s): PHP-FPM workers queueing` : null, disk > 70 ? `disk ${disk}%` : null].filter(Boolean);
  return { level, text: level === 'green' ? `RAM ${v.ram_available_pct}% free, swap ${v.swap_used_pct}%, disk ${disk}%` : `${why.join('; ')}: ${level === 'red' ? next : `watch; next step ${next}`}` };
}

/** "shop.com", "https://shop.com/" or ".../api/v1" become https://shop.com/api/v1/. Plain http only for local test hosts. */
function normalizeBase(input) {
  let raw = String(input ?? '').trim();
  if (!/^https?:\/\//i.test(raw)) raw = `https://${raw}`;
  const url = new URL(raw);
  const local = ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname) || /\.(test|localhost)$/.test(url.hostname);
  if (url.protocol !== 'https:' && !local) throw new Error('Use https:// for a live hosting: the pairing reply carries the secret.');
  let p = url.pathname.replace(/\/+$/, '');
  if (!p.endsWith('/api/v1')) p += '/api/v1';
  return `${url.origin}${p}/`;
}

const sha256 = (s) => crypto.createHash('sha256').update(s).digest('hex');

/** The diagnostics API sits beside the app API: https://shop.com/api/v1/ -> https://shop.com/api/dcc/v1/. */
const dccBase = (apiBase) => new URL('../dcc/v1/', apiBase).href;

/** "dcc_xxxxxxxxxxxxxxxx.<64 hex>" as printed by php artisan dcc:rotate-key. */
function parseKey(input) {
  const m = /^(dcc_[a-z0-9]{16})\.([a-f0-9]{64})$/.exec(String(input ?? '').trim());
  if (!m) throw new Error('Paste the whole key printed by "php artisan dcc:rotate-key" (dcc_….<64 characters>).');
  return { key_id: m[1], secret: m[2] };
}

/** Must match VerifyDccSignature on the server; path is the URL path from "api/" on. */
function signHeaders(key, method, url, body = '', now = Date.now()) {
  const path = url.pathname.slice(url.pathname.indexOf('/api/') + 1);
  const ts = String(Math.floor(now / 1000));
  const nonce = crypto.randomBytes(18).toString('base64url');
  const sig = crypto.createHmac('sha256', key.secret).update([method, path, ts, nonce, sha256(body)].join('\n')).digest('hex');
  return { 'X-DCC-Key-Id': key.key_id, 'X-DCC-Timestamp': ts, 'X-DCC-Nonce': nonce, 'X-DCC-Signature': sig };
}

/** One call with its own short timeout, so a dead hosting never holds up the others. */
async function request(base, route, { method = 'GET', body, key, fetchImpl = fetch, timeoutMs = TIMEOUT_MS } = {}) {
  const url = new URL(route, base);
  const payload = body === undefined ? '' : JSON.stringify(body);
  const headers = { Accept: 'application/json', ...(payload ? { 'Content-Type': 'application/json' } : {}), ...(key ? signHeaders(key, method, url, payload) : {}) };
  let res;
  let text;
  try {
    res = await fetchImpl(url, { method, headers, body: payload || undefined, redirect: 'error', signal: AbortSignal.timeout(timeoutMs) });
    text = await res.text();
  } catch (e) {
    const msg = e.name === 'TimeoutError' ? `No answer within ${timeoutMs / 1000} s` : `Unreachable (${e.cause?.code ?? e.message})`;
    throw Object.assign(new Error(msg), { unreachable: true });
  }
  let data = null;
  try { data = text ? JSON.parse(text) : null; } catch { /* not JSON */ }
  if (!res.ok) throw Object.assign(new Error(data?.message || `HTTP ${res.status}`), { status: res.status, data });
  if (data === null) throw new Error('The answer was not JSON: check the API address.');
  return data;
}

const older = (a, b) => {
  const p = (v) => String(v).split(/[.+]/).map((n) => Number(n) || 0);
  const [x, y] = [p(a), p(b)];
  for (let i = 0; i < 3; i++) if (x[i] !== y[i]) return x[i] < y[i];
  return false;
};
const ago = (s) => (s < 90 ? `${s} s` : s < 5400 ? `${Math.round(s / 60)} min` : `${Math.round(s / 3600)} h`);
const RANK = { green: 0, amber: 1, red: 2 };

/** Turns one health answer into per-probe red/amber/green with a plain-English line each. */
function assess(profile, h, error, now = Date.now()) {
  if (!h) return { level: 'red', checks: { reach: { level: 'red', text: error ?? 'Not checked yet' } } };
  const c = {};
  const set = (k, level, text) => { c[k] = { level, text }; };
  set('reach', 'green', 'API answering, signature accepted');
  set('setup', h.setup_type === profile.setup_type ? 'green' : 'red', h.setup_type === profile.setup_type ? h.setup_type : `Hosting runs ${h.setup_type}; profile says ${profile.setup_type}`);
  if (profile.expected_vertical && !h.verticals?.includes(profile.expected_vertical)) set('setup', 'amber', `Vertical "${profile.expected_vertical}" is not active`);

  const lag = h.cron?.lag_s;
  set('cron', lag == null || lag > 180 ? 'red' : lag > 90 ? 'amber' : 'green', lag == null ? 'Cron has never run' : `Heartbeat ${ago(lag)} ago`);
  const age = h.backup?.age_h;
  set('backup', age == null || age > 26 ? 'red' : age > 24.5 ? 'amber' : 'green', age == null ? 'No verified backup yet' : `Verified backup ${age} h old`);
  const off = h.backup?.offsite;
  if (off) set('offsite', off.status === 'failed' || (off.age_h ?? 0) > 26 ? 'red' : off.status === 'not_configured' || off.age_h == null ? 'amber' : 'green',
    off.status === 'not_configured' ? 'Off-site backup not configured: copies live only on this server' : off.status === 'failed' ? 'Last off-site upload FAILED' : off.age_h == null ? 'No off-site copy yet' : `Off-site (${off.status}) ${off.age_h} h old`);
  const lic = licenseBadge(h.license, now);
  if (h.license) set('license', lic.level, `${lic.label} · ${h.license.plan_tier.replaceAll('_', ' ')}${h.license.paid_until ? ` · paid until ${h.license.paid_until}` : ''}`);
  if (h.vps) set('vps', ...Object.values(vpsPressure(h.vps)));
  const q = h.queue ?? {};
  set('queue', q.failed || q.oldest_wait_s > 300 ? 'amber' : 'green', `${q.pending ?? 0} queued, ${q.failed ?? 0} failed${q.oldest_wait_s > 300 ? `, oldest waiting ${ago(q.oldest_wait_s)}` : ''}`);
  if (h.mfs_mode === 'trxid') set('trxid', h.trxid_queue >= 10 ? 'amber' : 'green', `${h.trxid_queue} TrxID(s) waiting for manager approval`);
  set('ledger', h.ledger?.chain_ok ? 'green' : 'red', h.ledger?.chain_ok ? `Hash chain intact (${h.ledger.entries} entries)` : 'Hash chain BROKEN: possible tampering');
  set('migrations', h.migrations?.pending ? 'amber' : 'green', h.migrations?.pending ? `${h.migrations.pending} migration(s) not run` : 'Schema up to date');
  const g = h.gps ?? {};
  set('gps', g.stale ? 'amber' : 'green', `${g.on_road ?? 0} on the road, ${g.stale ?? 0} silent over 2 min, ${g.orphans ?? 0} orphaned pin(s)`);
  const worst = Math.max(0, ...(h.sims ?? []).filter((s) => s.is_active && s.cap > 0).map((s) => s.used / s.cap));
  if (h.mfs_mode === 'trxid') set('sims', worst >= 1 ? 'red' : worst >= 0.9 ? 'amber' : 'green', h.sims?.length ? `Fullest SIM at ${Math.round(worst * 100)}% of its monthly cap` : 'No SIMs set up');
  const red = (h.alarms ?? []).filter((a) => a.tier === 'red').length;
  set('alarms', red ? 'amber' : 'green', h.alarms?.length ? `${red} red, ${h.alarms.length - red} amber stock alarm(s) open` : 'No open stock alarms');
  if (h.setup_type === 'mobile_only') {
    const bt = h.bt_printers ?? [];
    const bad = bt.filter((b) => b.status !== 'ok' || b.age_s > 600);
    set('printer', !bt.length || bad.length ? 'amber' : 'green', !bt.length ? 'No Bluetooth printer heartbeat yet'
      : bad.length ? bad.map((b) => `${b.app}: ${b.age_s > 600 ? `silent ${ago(b.age_s)}` : b.status.replace('_', ' ')}`).join('; ') : 'Bluetooth printer OK');
  }
  if (h.stuck_orders?.length) set('gps', 'amber', `${c.gps.text}; ${h.stuck_orders.length} order(s) stuck with a silent rider`);
  const outdated = (h.apps?.seen ?? []).filter((a) => older(a.version, h.apps.min_version));
  set('apps', outdated.length ? 'amber' : 'green', outdated.length ? `Outdated: ${outdated.map((a) => `${a.flavor} ${a.version}`).join(', ')}` : `${h.apps?.seen?.length ?? 0} app build(s) current`);
  if (h.setup_type === 'hybrid') {
    const pcs = h.desk ?? [];
    const bad = pcs.filter((d) => d.last_sync_s > 120 || d.unprinted || d.printer_error);
    set('desk', !pcs.length || bad.length ? 'amber' : 'green', !pcs.length ? 'No Client PC synced in 24 h'
      : bad.length ? bad.map((d) => `${d.device}: ${d.printer_error || (d.unprinted ? `${d.unprinted} unprinted` : `sync ${ago(d.last_sync_s)} ago`)}`).join('; ') : `${pcs.length} PC(s) syncing`);
  }
  const skew = Math.round(Math.abs(Date.parse(h.server_time) - now) / 1000);
  set('clock', skew > 120 ? 'amber' : 'green', skew > 120 ? `Server clock ${ago(skew)} off (signatures fail at 5 min)` : 'Clock in step');

  const active = new Set(['reach', 'setup', ...(profile.active_probes ?? PROBES)]);
  const checks = Object.fromEntries(Object.entries(c).filter(([k]) => active.has(k)));
  const level = Object.values(checks).reduce((w, x) => (RANK[x.level] > RANK[w] ? x.level : w), 'green');
  return { level, checks };
}

module.exports = { TIMEOUT_MS, PROBES, FIXES, normalizeBase, dccBase, parseKey, signHeaders, request, assess, older, licenseBadge, vpsPressure };
