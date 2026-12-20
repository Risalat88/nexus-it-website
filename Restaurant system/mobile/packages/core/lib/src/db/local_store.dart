import 'package:path/path.dart' as p;
import 'package:sqflite/sqflite.dart';

/// On-device SQLite: offline mutations, print jobs, sync cursors and small cached values.
class LocalStore {
  LocalStore._(this.db);

  final Database db;

  static const _version = 1;

  static Future<LocalStore> open({DatabaseFactory? factory, String? path}) async {
    final f = factory ?? databaseFactory;
    final file = path ?? p.join(await f.getDatabasesPath(), 'nexis_core.db');
    final db = await f.openDatabase(file, options: OpenDatabaseOptions(version: _version, onCreate: _create, onConfigure: (db) => db.execute('PRAGMA foreign_keys = ON')));
    return LocalStore._(db);
  }

  static Future<void> _create(Database db, int version) async {
    final batch = db.batch()
      ..execute('''
        CREATE TABLE pending_mutations (
          id INTEGER PRIMARY KEY AUTOINCREMENT,
          method TEXT NOT NULL,
          path TEXT NOT NULL,
          body TEXT,
          idempotency_key TEXT NOT NULL UNIQUE,
          status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'failed')),
          attempts INTEGER NOT NULL DEFAULT 0,
          next_attempt_at INTEGER NOT NULL,
          last_error TEXT,
          created_at INTEGER NOT NULL
        )''')
      ..execute('''
        CREATE TABLE print_jobs (
          id INTEGER PRIMARY KEY AUTOINCREMENT,
          kind TEXT NOT NULL CHECK (kind IN ('kot', 'bag')),
          order_id INTEGER NOT NULL,
          printer TEXT NOT NULL,
          bytes BLOB NOT NULL,
          kot_printed INTEGER NOT NULL DEFAULT 0,
          attempts INTEGER NOT NULL DEFAULT 0,
          next_attempt_at INTEGER NOT NULL,
          last_error TEXT,
          printed_at INTEGER,
          created_at INTEGER NOT NULL,
          UNIQUE (kind, order_id)
        )''')
      ..execute('CREATE INDEX print_jobs_due ON print_jobs (kot_printed, next_attempt_at)')
      ..execute('CREATE TABLE sync_cursors (name TEXT PRIMARY KEY, cursor TEXT NOT NULL, updated_at INTEGER NOT NULL)')
      ..execute('CREATE TABLE kv (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    await batch.commit(noResult: true);
  }

  Future<String?> cursor(String name) async =>
      (await db.query('sync_cursors', columns: ['cursor'], where: 'name = ?', whereArgs: [name])).firstOrNull?['cursor'] as String?;

  Future<void> setCursor(String name, String cursor) => db.insert('sync_cursors',
      {'name': name, 'cursor': cursor, 'updated_at': DateTime.now().millisecondsSinceEpoch}, conflictAlgorithm: ConflictAlgorithm.replace);

  Future<String?> read(String key) async =>
      (await db.query('kv', columns: ['value'], where: 'key = ?', whereArgs: [key])).firstOrNull?['value'] as String?;

  Future<void> write(String key, String value) =>
      db.insert('kv', {'key': key, 'value': value}, conflictAlgorithm: ConflictAlgorithm.replace);

  Future<void> close() => db.close();
}
