const Database = require('better-sqlite3');

/** Local cache. Only the main process opens it; the renderer sees named views through IPC. */
function openStore(file) {
  const db = new Database(file);
  db.pragma('journal_mode = WAL');
  db.pragma('foreign_keys = ON');
  db.exec(`
    -- base: last row the server sent; local: this PC's edited copy until the server accepts it (3-way merge).
    CREATE TABLE IF NOT EXISTS records (tbl TEXT NOT NULL, id INTEGER NOT NULL, base TEXT NOT NULL, local TEXT, PRIMARY KEY (tbl, id));
    CREATE TABLE IF NOT EXISTS outbox (
      id INTEGER PRIMARY KEY, action TEXT NOT NULL, args TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'pending',
      attempts INTEGER NOT NULL DEFAULT 0, next_attempt_at INTEGER NOT NULL DEFAULT 0, last_error TEXT, created_at INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS print_jobs (
      id INTEGER PRIMARY KEY, kind TEXT NOT NULL, ref TEXT NOT NULL, printer TEXT NOT NULL, bytes BLOB NOT NULL,
      kot_printed INTEGER NOT NULL DEFAULT 0, attempts INTEGER NOT NULL DEFAULT 0, next_attempt_at INTEGER NOT NULL DEFAULT 0,
      last_error TEXT, printed_at INTEGER, created_at INTEGER NOT NULL, UNIQUE (kind, ref));
    CREATE TABLE IF NOT EXISTS tabs (
      id TEXT PRIMARY KEY, table_label TEXT NOT NULL, lines TEXT NOT NULL DEFAULT '[]', fired TEXT NOT NULL DEFAULT '[]',
      status TEXT NOT NULL DEFAULT 'open', updated_at INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS conflicts (id INTEGER PRIMARY KEY, tbl TEXT NOT NULL, row_id INTEGER NOT NULL, field TEXT NOT NULL, mine TEXT, theirs TEXT, at INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS kv (k TEXT PRIMARY KEY, v TEXT);
  `);

  const get = db.prepare('SELECT v FROM kv WHERE k = ?');
  const put = db.prepare('INSERT INTO kv (k, v) VALUES (?, ?) ON CONFLICT (k) DO UPDATE SET v = excluded.v');
  const del = db.prepare('DELETE FROM kv WHERE k = ?');
  db.kv = {
    get: (k, fallback = null) => { const r = get.get(k); return r ? JSON.parse(r.v) : fallback; },
    set: (k, v) => (v === null || v === undefined ? del.run(k) : put.run(k, JSON.stringify(v))),
  };
  // _pending: edited on this PC and not yet accepted by the server.
  db.rows = (tbl) => db.prepare('SELECT coalesce(local, base) AS row, local IS NOT NULL AS pending FROM records WHERE tbl = ? ORDER BY id').all(tbl)
    .map((r) => ({ ...JSON.parse(r.row), _pending: r.pending === 1 }));
  return db;
}

module.exports = { openStore };
