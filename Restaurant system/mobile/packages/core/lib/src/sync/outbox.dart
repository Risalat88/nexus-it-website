import 'dart:convert';
import 'dart:math';

import '../api/api_client.dart';
import '../db/local_store.dart';

/// Mutations made while offline, replayed in order once the API is reachable.
class Outbox {
  Outbox(this.store, this.api, {DateTime Function()? clock}) : _now = clock ?? DateTime.now;

  final LocalStore store;
  final ApiClient api;
  final DateTime Function() _now;
  bool _flushing = false;

  static const maxDelay = Duration(minutes: 5);

  /// Sends now when online; queues when the network is down. Returns the response, or null if queued.
  Future<Map<String, dynamic>?> send(String method, String path, {Map<String, dynamic>? body}) async {
    final key = newIdempotencyKey();
    try {
      return await api.send(method, path, body: body, idempotencyKey: key);
    } on ApiOffline {
      await enqueue(method, path, body: body, idempotencyKey: key);
      return null;
    }
  }

  Future<int> enqueue(String method, String path, {Map<String, dynamic>? body, String? idempotencyKey}) {
    final now = _now().millisecondsSinceEpoch;
    return store.db.insert('pending_mutations', {
      'method': method, 'path': path, 'body': body == null ? null : jsonEncode(body),
      'idempotency_key': idempotencyKey ?? newIdempotencyKey(), 'next_attempt_at': now, 'created_at': now,
    });
  }

  Future<int> pendingCount() async =>
      (await store.db.rawQuery("SELECT COUNT(*) AS n FROM pending_mutations WHERE status = 'pending'")).first['n'] as int;

  Future<List<Map<String, Object?>>> failed() => store.db.query('pending_mutations', where: "status = 'failed'", orderBy: 'id');

  /// Replays due mutations oldest first. Stops at the first network failure so order is kept.
  Future<int> flush() async {
    if (_flushing) return 0;
    _flushing = true;
    var sent = 0;
    try {
      final rows = await store.db.query('pending_mutations', where: "status = 'pending'", orderBy: 'id');
      for (final row in rows) {
        if ((row['next_attempt_at'] as int) > _now().millisecondsSinceEpoch) break;
        final body = row['body'] as String?;
        try {
          await api.send(row['method'] as String, row['path'] as String,
              body: body == null ? null : jsonDecode(body) as Map<String, dynamic>, idempotencyKey: row['idempotency_key'] as String, maxAttempts: 1);
          await store.db.delete('pending_mutations', where: 'id = ?', whereArgs: [row['id']]);
          sent++;
        } on ApiOffline catch (e) {
          await _retryLater(row, e.toString());
          break;
        } on ApiException catch (e) {
          if (e.isRetryable) {
            await _retryLater(row, e.message);
            break;
          }
          // Rejected by the server (validation, state changed meanwhile): keep for the user to see, move on.
          await store.db.update('pending_mutations', {'status': 'failed', 'last_error': e.message}, where: 'id = ?', whereArgs: [row['id']]);
        }
      }
    } finally {
      _flushing = false;
    }
    return sent;
  }

  Future<void> discard(int id) => store.db.delete('pending_mutations', where: 'id = ?', whereArgs: [id]);

  Future<void> _retryLater(Map<String, Object?> row, String error) {
    final attempts = (row['attempts'] as int) + 1;
    final delay = Duration(seconds: min(maxDelay.inSeconds, 1 << min(attempts, 16)));
    return store.db.update('pending_mutations',
        {'attempts': attempts, 'last_error': error, 'next_attempt_at': _now().add(delay).millisecondsSinceEpoch},
        where: 'id = ?', whereArgs: [row['id']]);
  }
}

String newIdempotencyKey() {
  final r = Random.secure();
  return List.generate(16, (_) => r.nextInt(256).toRadixString(16).padLeft(2, '0')).join();
}
