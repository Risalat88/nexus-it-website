const Database = require('better-sqlite3');

const COLS = 'profile_id, display_name, setup_type, api_base_url, expected_vertical, active_probes, ui_theme_badge';
const EDITABLE = ['display_name', 'expected_vertical', 'active_probes', 'ui_theme_badge'];

/** Profiles and the local fix log. The encrypted secret column is never part of a profile row handed out. */
function openStore(file) {
  const db = new Database(file);
  db.pragma('journal_mode = WAL');
  db.exec(`
    CREATE TABLE IF NOT EXISTS client_profiles (
      profile_id TEXT PRIMARY KEY,
      display_name TEXT NOT NULL,
      setup_type TEXT NOT NULL CHECK (setup_type IN ('mobile_only', 'hybrid')),
      api_base_url TEXT NOT NULL UNIQUE,
      expected_vertical TEXT,
      active_probes TEXT NOT NULL DEFAULT '[]',
      ui_theme_badge TEXT NOT NULL DEFAULT 'slate',
      secret_enc BLOB NOT NULL,
      last_health TEXT,
      last_ok_at INTEGER,
      created_at INTEGER NOT NULL DEFAULT (unixepoch() * 1000)
    );
    CREATE TABLE IF NOT EXISTS fix_log (
      id INTEGER PRIMARY KEY,
      profile_id TEXT NOT NULL,
      fix TEXT NOT NULL,
      ok INTEGER NOT NULL,
      output TEXT,
      at INTEGER NOT NULL
    );
  `);
  const pub = (r) => r && { ...r, active_probes: JSON.parse(r.active_probes) };
  const one = (sql, ...a) => pub(db.prepare(sql).get(...a));

  return {
    profiles: () => db.prepare(`SELECT ${COLS} FROM client_profiles ORDER BY display_name COLLATE NOCASE`).all().map(pub),
    profile: (id) => one(`SELECT ${COLS} FROM client_profiles WHERE profile_id = ?`, id),
    byBase: (base) => one(`SELECT ${COLS} FROM client_profiles WHERE api_base_url = ?`, base),
    insert(p, secretEnc) {
      db.prepare(`INSERT INTO client_profiles (${COLS}, secret_enc) VALUES (?, ?, ?, ?, ?, ?, ?, ?)`)
        .run(p.profile_id, p.display_name, p.setup_type, p.api_base_url, p.expected_vertical, JSON.stringify(p.active_probes), p.ui_theme_badge, secretEnc);
    },
    update(id, patch) {
      for (const [k, v] of Object.entries(patch)) {
        if (!EDITABLE.includes(k)) throw new Error(`${k} cannot be changed`);
        db.prepare(`UPDATE client_profiles SET ${k} = ? WHERE profile_id = ?`).run(k === 'active_probes' ? JSON.stringify(v) : v, id);
      }
    },
    remove: db.transaction((id) => {
      db.prepare('DELETE FROM fix_log WHERE profile_id = ?').run(id);
      db.prepare('DELETE FROM client_profiles WHERE profile_id = ?').run(id);
    }),
    secret: (id) => db.prepare('SELECT secret_enc FROM client_profiles WHERE profile_id = ?').get(id)?.secret_enc,
    setSecret: (id, enc) => db.prepare('UPDATE client_profiles SET secret_enc = ? WHERE profile_id = ?').run(enc, id),
    saveHealth: (id, h, at) => db.prepare('UPDATE client_profiles SET last_health = ?, last_ok_at = ? WHERE profile_id = ?').run(JSON.stringify(h), at, id),
    lastHealth(id) {
      const r = db.prepare('SELECT last_health, last_ok_at FROM client_profiles WHERE profile_id = ?').get(id);
      return r?.last_health ? { health: JSON.parse(r.last_health), okAt: r.last_ok_at } : null;
    },
    logFix: (id, fix, ok, output) => db.prepare('INSERT INTO fix_log (profile_id, fix, ok, output, at) VALUES (?, ?, ?, ?, ?)').run(id, fix, ok ? 1 : 0, output, Date.now()),
    fixes: (id) => db.prepare('SELECT fix, ok, output, at FROM fix_log WHERE profile_id = ? ORDER BY id DESC LIMIT 20').all(id),
    close: () => db.close(),
  };
}

module.exports = { openStore };
