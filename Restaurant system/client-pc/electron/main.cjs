const path = require('node:path');
const os = require('node:os');
const fs = require('node:fs/promises');
const { app, BrowserWindow, dialog, ipcMain, safeStorage, session } = require('electron');
const { openStore } = require('./store.cjs');
const { createApi } = require('./api.cjs');
const { SyncEngine } = require('./sync.cjs');
const { PrintQueue, transportFor, EscPos } = require('./printing.cjs');
const { checkServerUrl, pageGuard } = require('./guard.cjs');

const DEV = process.argv.includes('--dev');
const EXPORTS = ['orders', 'customers', 'menu_bom', 'ledger'];
const DEV_URL = 'http://localhost:5173';
let win;
let db;
let engine;
let printer;
let user = null;
let token = null;

const apiBase = () => db.kv.get('api_base', process.env.NEXIS_API ?? 'http://127.0.0.1:8000/api/v1/');
const api = createApi({ baseUrl: apiBase, token: () => token, onUnauthorized: () => signOut({ revoke: false }) });
const send = (channel, data) => win?.webContents.send(channel, data);
const INDEX = path.join(__dirname, '../dist/renderer/index.html');
const trusted = pageGuard({ dev: DEV, devUrl: DEV_URL, indexFile: INDEX });

function saveToken(t) {
  token = t;
  // Token at rest is encrypted with the OS keychain (DPAPI on Windows); without one the PC signs in each launch.
  db.kv.set('session', t && safeStorage.isEncryptionAvailable() ? safeStorage.encryptString(t).toString('base64') : null);
}

function restoreSession() {
  const saved = db.kv.get('session');
  user = db.kv.get('user');
  try { token = saved && safeStorage.isEncryptionAvailable() ? safeStorage.decryptString(Buffer.from(saved, 'base64')) : null; } catch { token = null; }
  if (!token) user = null;
  if (user) startEngine();
}

function startEngine() {
  engine = new SyncEngine({ db, api, printer, role: () => user?.role });
  engine.on('changed', () => send('desk:changed', status()));
  engine.on('conflicts', (list) => send('desk:alert', { type: 'conflict', count: list.length }));
  engine.start();
}

function signOut({ revoke = true } = {}) {
  // Revoke on the server so a copied token dies too; fire-and-forget so an offline sign-out is still instant.
  if (revoke && token) {
    fetch(new URL('auth/logout', apiBase()), { method: 'POST', headers: { Accept: 'application/json', Authorization: `Bearer ${token}` }, signal: AbortSignal.timeout(5000) }).catch(() => {});
  }
  engine?.stop();
  engine = null;
  user = null;
  saveToken(null);
  db.kv.set('user', null);
  // Next person may have a smaller role: drop the cached rows (and any unsent setting edits) rather than show them.
  db.prepare('DELETE FROM records').run();
  db.kv.set('cursor', null);
  send('desk:changed', status());
}

function status() {
  const count = (sql) => db.prepare(sql).get().n;
  return {
    user,
    apiBase: apiBase(),
    manifest: db.kv.get('manifest'),
    online: engine?.online ?? false,
    lastSyncAt: engine?.lastSyncAt ?? null,
    lastError: engine?.lastError ?? null,
    pending: count("SELECT count(*) AS n FROM outbox WHERE status = 'pending'"),
    failed: count("SELECT count(*) AS n FROM outbox WHERE status = 'failed'"),
    unprinted: count('SELECT count(*) AS n FROM print_jobs WHERE kot_printed = 0'),
  };
}

const kotFlags = (orders) => {
  const printed = new Set(db.prepare("SELECT ref FROM print_jobs WHERE kind = 'kot' AND kot_printed = 1").all().map((r) => r.ref));
  return orders.map((o) => ({ ...o, kot_printed: printed.has(String(o.id)) || printed.has(`tab:${o.client_ref}`) }));
};

const VIEWS = {
  orders: () => kotFlags(db.rows('orders')),
  menu: () => db.rows('menu_items'),
  brands: () => db.rows('brands'),
  quotas: () => db.rows('daily_quotas'),
  ingredients: () => db.rows('raw_ingredients'),
  alarms: () => db.rows('stock_alarms'),
  zones: () => db.rows('delivery_zones'),
  sims: () => db.rows('mfs_personal_sims'),
  wastage: () => db.rows('stock_wastage_logs').reverse(),
  tabs: () => engine.tabs(),
  bill: (a) => engine.bill(a.tabId),
  outbox: () => db.prepare('SELECT id, action, status, attempts, last_error, created_at FROM outbox ORDER BY id').all(),
  conflicts: () => db.prepare('SELECT * FROM conflicts ORDER BY id DESC LIMIT 30').all(),
  printJobs: () => db.prepare('SELECT id, kind, ref, printer, kot_printed, attempts, last_error, created_at FROM print_jobs ORDER BY id DESC LIMIT 50').all(),
};

/** Every channel checks the calling frame is our own page; results are plain data, never handles or SQL. */
function handle(channel, fn, { auth = true } = {}) {
  ipcMain.handle(channel, async (event, ...args) => {
    if (!trusted(event.senderFrame?.url)) return { ok: false, error: 'Blocked' };
    if (auth && !user) return { ok: false, error: 'Not signed in', status: 401 };
    try {
      return { ok: true, data: await fn(...args) };
    } catch (e) {
      return { ok: false, error: e.message, status: e.status };
    }
  });
}

function registerIpc() {
  handle('session:get', () => status(), { auth: false });
  handle('session:login', async ({ apiBase: base, login, password }) => {
    const normalized = checkServerUrl(base);
    if (normalized !== apiBase()) {
      db.prepare('DELETE FROM records').run();
      db.kv.set('cursor', null);
    }
    db.kv.set('api_base', normalized);
    const manifest = await api.get('system/manifest');
    if (manifest.setup_type !== 'hybrid') throw new Error('This restaurant runs mobile-only. The PC app is used in hybrid setups.');
    const res = await api.post('desk/login', { login: String(login), password: String(password), device: os.hostname().slice(0, 64) });
    user = res.user;
    saveToken(res.token);
    db.kv.set('user', user);
    db.kv.set('manifest', manifest);
    db.kv.set('manifest_at', Date.now());
    startEngine();
    return status();
  }, { auth: false });
  handle('session:logout', () => signOut());

  handle('data:view', (name, args = {}) => {
    if (!Object.hasOwn(VIEWS, name)) throw new Error('Unknown view');
    return VIEWS[name](args);
  });
  handle('data:edit', (tbl, id, patch) => engine.edit(String(tbl), id, Object(patch)));
  handle('api:action', (name, args) => engine.action(String(name), Object(args ?? {})));
  handle('outbox:retry', (id) => engine.retryFailed(id));
  handle('outbox:discard', (id) => engine.discardFailed(id));

  handle('pos:open', (table) => engine.openTab(table));
  handle('pos:lines', (tabId, lines) => engine.setLines(tabId, Array.isArray(lines) ? lines : []));
  handle('pos:fire', (tabId) => engine.fire(tabId));
  handle('pos:settle', (tabId, split) => engine.settle(tabId, Object(split ?? {})));

  handle('print:get', () => db.kv.get('printers', { paper: 'mm80', autoKot: false }));
  handle('print:set', (cfg) => {
    const next = { kot: cfg.kot || null, bill: cfg.bill || null, paper: cfg.paper === 'mm58' ? 'mm58' : 'mm80', autoKot: Boolean(cfg.autoKot) };
    for (const p of [next.kot, next.bill]) if (p) transportFor(p); // throws on a malformed printer id
    db.kv.set('printers', next);
    return next;
  });
  handle('print:test', async (which = 'kot') => {
    const cfg = db.kv.get('printers', {});
    const target = cfg[which] || cfg.kot;
    if (!target) throw new Error('No printer set');
    printer.enqueue('test', `${which}:${Date.now()}`, target, new EscPos(cfg.paper).align('center').bold(true).text('Nexis test print').bold(false).text(new Date().toLocaleString()).feed().cut().build());
    await printer.drain();
  });
  handle('print:kot', (order) => engine.printKot(Object(order)));

  // Data ownership: owner/manager exports stay open even when the licence is read_only_locked.
  handle('export:save', async (dataset, format) => {
    if (!['manager', 'owner'].includes(user.role)) throw new Error('Exports are for managers and owners.');
    if (!EXPORTS.includes(dataset) || !['csv', 'pdf'].includes(format)) throw new Error('Unknown export');
    const file = await api.download(`owner/export/${dataset}`, { format });
    const name = path.basename(file.name || `${dataset}-${new Date().toLocaleDateString('en-CA')}.${format}`);
    const { canceled, filePath } = await dialog.showSaveDialog(win, { defaultPath: path.join(app.getPath('documents'), name), filters: [{ name: format.toUpperCase(), extensions: [format] }] });
    if (canceled || !filePath) return null;
    await fs.writeFile(filePath, file.bytes);
    return path.basename(filePath);
  });
  handle('print:reprint', ({ kind, ref }) => { printer.reprint(String(kind), String(ref)); engine.wake(); });
}

function createWindow() {
  win = new BrowserWindow({
    width: 1366,
    height: 860,
    minWidth: 1100,
    minHeight: 700,
    title: 'Nexis Restaurant PC',
    autoHideMenuBar: true,
    webPreferences: { preload: path.join(__dirname, 'preload.cjs'), contextIsolation: true, sandbox: true, nodeIntegration: false, webviewTag: false, spellcheck: false },
  });
  win.webContents.on('will-navigate', (e, url) => { if (!trusted(url)) e.preventDefault(); });
  win.webContents.setWindowOpenHandler(() => ({ action: 'deny' }));
  if (DEV) win.loadURL(DEV_URL);
  else win.loadFile(INDEX);
}

if (!app.requestSingleInstanceLock()) {
  app.quit(); // one writer per SQLite cache
} else {
  app.on('second-instance', () => { if (win) { if (win.isMinimized()) win.restore(); win.focus(); } });
  app.whenReady().then(() => {
    session.defaultSession.setPermissionRequestHandler((_wc, _permission, cb) => cb(false));
    db = openStore(path.join(app.getPath('userData'), 'client-pc.sqlite'));
    printer = new PrintQueue(db);
    printer.on('alert', (a) => send('desk:alert', { type: 'printer', ...a }));
    registerIpc();
    restoreSession();
    createWindow();
  });
  app.on('web-contents-created', (_e, wc) => wc.on('will-attach-webview', (ev) => ev.preventDefault()));
  app.on('window-all-closed', () => app.quit());
}
