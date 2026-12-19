const path = require('node:path');
const { pathToFileURL } = require('node:url');
const crypto = require('node:crypto');
const { app, BrowserWindow, ipcMain, safeStorage, session } = require('electron');
const { openStore } = require('./store.cjs');
const { PROBES, FIXES, normalizeBase, dccBase, parseKey, request, assess } = require('./probe.cjs');

const DEV = process.argv.includes('--dev');
const DEV_URL = 'http://localhost:5174';
const POLL_MS = 60_000;
const BADGES = ['slate', 'emerald', 'sky', 'violet', 'rose', 'amber'];
let win;
let db;
const live = new Map(); // profile_id -> { health, error, checkedAt, okAt, pending }
const secrets = new Map(); // decrypted { key_id, secret }, main-process memory only

const send = (channel, data) => win?.webContents.send(channel, data);
const INDEX = path.join(__dirname, '../dist/renderer/index.html');
// Only our own page may call IPC: the Vite dev origin, or the exact bundled index.html (not any file:// page).
const trusted = (raw = '') => {
  try {
    const u = new URL(raw);
    return DEV ? u.origin === DEV_URL : `${u.protocol}//${u.host}${u.pathname}` === pathToFileURL(INDEX).href;
  } catch {
    return false;
  }
};

async function seal(secret) {
  if (!(await safeStorage.isAsyncEncryptionAvailable())) throw new Error('OS encryption is unavailable on this PC, so a client secret cannot be stored.');
  return safeStorage.encryptStringAsync(secret);
}

async function secretFor(id) {
  if (secrets.has(id)) return secrets.get(id);
  const { result, shouldReEncrypt } = await safeStorage.decryptStringAsync(db.secret(id));
  if (shouldReEncrypt) db.setSecret(id, await seal(result));
  secrets.set(id, JSON.parse(result));
  return secrets.get(id);
}

function view(p) {
  const s = live.get(p.profile_id) ?? {};
  return { ...p, host: new URL(p.api_base_url).host, health: s.health ?? null, error: s.error ?? null, checkedAt: s.checkedAt ?? null, okAt: s.okAt ?? null, checking: Boolean(s.pending), assessment: assess(p, s.error ? null : s.health, s.error) };
}

/** Checks one client; overlapping calls share the request in flight. */
function check(id) {
  if (!db.profile(id)) return Promise.resolve();
  const s = live.get(id) ?? live.set(id, db.lastHealth(id) ?? {}).get(id);
  s.pending ??= (async () => {
    const p = db.profile(id);
    try {
      s.health = await request(dccBase(p.api_base_url), 'health', { key: await secretFor(id) });
      s.error = null;
      s.okAt = Date.now();
      db.saveHealth(id, s.health, s.okAt);
    } catch (e) {
      s.error = e.status === 401 ? 'Key refused: it was rotated or revoked (php artisan dcc:rotate-key). Remove and re-add this client with a new key.' : e.message;
    } finally {
      s.checkedAt = Date.now();
      s.pending = null;
      const fresh = db.profile(id);
      if (fresh) send('profile:update', view(fresh));
    }
  })();
  send('profile:update', view(db.profile(id)));
  return s.pending;
}

const checkAll = () => Promise.allSettled(db.profiles().map((p) => check(p.profile_id)));

async function verify(form) {
  const setup = form?.setup_type;
  if (!['mobile_only', 'hybrid'].includes(setup)) throw new Error('Pick a template first.');
  const base = normalizeBase(form.domain);
  if (db.byBase(base)) throw new Error('This hosting already has a profile.');
  const key = parseKey(form.pairing_key);
  await seal('probe'); // fail before anything is saved

  const manifest = await request(base, 'system/manifest');
  if (manifest.setup_type !== setup) throw new Error(`This hosting runs ${manifest.setup_type.replace('_', '-')}, not ${setup.replace('_', '-')}. Pick the matching template.`);
  let health;
  try {
    health = await request(dccBase(base), 'health', { key });
  } catch (e) {
    throw e.status === 401 ? new Error('The hosting refused this key: it is wrong, revoked or rotated. Issue a new one with php artisan dcc:rotate-key.') : e;
  }

  const active = Object.entries(manifest.verticals ?? {}).filter(([, on]) => on).map(([v]) => v);
  const profile = {
    profile_id: crypto.randomUUID(),
    display_name: String(form.display_name || new URL(base).hostname).trim().slice(0, 80),
    setup_type: setup,
    api_base_url: base,
    expected_vertical: form.expected_vertical || active[0] || null,
    active_probes: PROBES.filter((k) => (setup === 'hybrid' || k !== 'desk') && (manifest.mfs_mode === 'trxid' || !['trxid', 'sims'].includes(k))),
    ui_theme_badge: BADGES.includes(form.ui_theme_badge) ? form.ui_theme_badge : 'slate',
  };
  db.insert(profile, await seal(JSON.stringify(key)));
  secrets.set(profile.profile_id, key);
  live.set(profile.profile_id, { health, error: null, checkedAt: Date.now(), okAt: Date.now() });
  db.saveHealth(profile.profile_id, health, Date.now());
  return { profile: view(db.profile(profile.profile_id)), manifest };
}

async function runFix(id, fix, confirmHost, orderId) {
  const p = db.profile(id) ?? (() => { throw new Error('Unknown client'); })();
  if (!Object.hasOwn(FIXES, fix)) throw new Error('Unknown fix');
  if (confirmHost !== new URL(p.api_base_url).host) throw new Error('Confirmation does not match this client.');
  const body = FIXES[fix].perOrder ? { order_id: Number.isInteger(orderId) && orderId > 0 ? orderId : (() => { throw new Error('Pick an order'); })() } : undefined;
  let ok = false;
  let output;
  try {
    const r = await request(dccBase(p.api_base_url), `repair/${fix}`, { method: 'POST', body, key: await secretFor(id), timeoutMs: 60_000 });
    ok = r.ok;
    output = r.output;
  } catch (e) {
    output = e.data?.output || e.message;
  }
  db.logFix(id, body ? `${fix} #${body.order_id}` : fix, ok, output);
  check(id);
  return { ok, output };
}

/** Every channel checks the calling frame is our own page. Secrets never cross into the renderer. */
function handle(channel, fn) {
  ipcMain.handle(channel, async (event, ...args) => {
    if (!trusted(event.senderFrame?.url)) return { ok: false, error: 'Blocked' };
    try {
      return { ok: true, data: await fn(...args) };
    } catch (e) {
      return { ok: false, error: e.message };
    }
  });
}

function registerIpc() {
  handle('app:info', async () => ({ encryption: await safeStorage.isAsyncEncryptionAvailable(), probes: PROBES, fixes: FIXES, badges: BADGES, version: app.getVersion() }));
  handle('profiles:list', () => db.profiles().map(view));
  handle('profiles:verify', (form) => verify(Object(form)));
  handle('profiles:update', (id, patch) => {
    const p = Object(patch);
    const clean = {};
    if ('display_name' in p) clean.display_name = String(p.display_name).trim().slice(0, 80) || (() => { throw new Error('Name is required'); })();
    if ('expected_vertical' in p) clean.expected_vertical = p.expected_vertical ? String(p.expected_vertical).slice(0, 40) : null;
    if ('active_probes' in p) clean.active_probes = PROBES.filter((k) => [].concat(p.active_probes).includes(k));
    if ('ui_theme_badge' in p) clean.ui_theme_badge = BADGES.includes(p.ui_theme_badge) ? p.ui_theme_badge : 'slate';
    db.update(String(id), clean);
    return view(db.profile(String(id)));
  });
  handle('profiles:remove', (id) => { db.remove(String(id)); live.delete(id); secrets.delete(id); });
  handle('profiles:refresh', async (id) => { if (id) await check(String(id)); else await checkAll(); });
  handle('fixes:run', (id, fix, confirmHost, orderId) => runFix(String(id), String(fix), String(confirmHost), Number(orderId)));
  handle('fixes:log', (id) => db.fixes(String(id)));
}

function createWindow() {
  win = new BrowserWindow({
    width: 1400,
    height: 900,
    minWidth: 1100,
    minHeight: 700,
    title: 'Nexis Developer Diagnostics',
    autoHideMenuBar: true,
    webPreferences: { preload: path.join(__dirname, 'preload.cjs'), contextIsolation: true, sandbox: true, nodeIntegration: false, webviewTag: false, spellcheck: false },
  });
  win.webContents.on('will-navigate', (e, url) => { if (!trusted(url)) e.preventDefault(); });
  win.webContents.setWindowOpenHandler(() => ({ action: 'deny' }));
  if (DEV) win.loadURL(DEV_URL);
  else win.loadFile(INDEX);
}

if (!app.requestSingleInstanceLock()) {
  app.quit();
} else {
  app.on('second-instance', () => { if (win) { if (win.isMinimized()) win.restore(); win.focus(); } });
  app.whenReady().then(() => {
    session.defaultSession.setPermissionRequestHandler((_wc, _permission, cb) => cb(false));
    db = openStore(path.join(app.getPath('userData'), 'dcc.sqlite'));
    registerIpc();
    createWindow();
    checkAll();
    setInterval(checkAll, POLL_MS);
  });
  app.on('web-contents-created', (_e, wc) => wc.on('will-attach-webview', (ev) => ev.preventDefault()));
  app.on('window-all-closed', () => app.quit());
}
