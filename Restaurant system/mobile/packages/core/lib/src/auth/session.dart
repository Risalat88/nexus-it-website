import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// Mirrors `users.role` on the server.
enum AppRole { customer, rider, cashier, manager, owner, kitchen }

class Session {
  const Session({required this.token, required this.userId, required this.role, this.name, this.phone});

  final String token;
  final int userId;
  final AppRole role;
  final String? name;
  final String? phone;

  Session copyWith({String? token}) => Session(token: token ?? this.token, userId: userId, role: role, name: name, phone: phone);

  Map<String, dynamic> toJson() => {'token': token, 'user_id': userId, 'role': role.name, 'name': name, 'phone': phone};

  static Session fromJson(Map<String, dynamic> j) => Session(
        token: j['token'] as String,
        userId: j['user_id'] as int,
        role: AppRole.values.byName(j['role'] as String),
        name: j['name'] as String?,
        phone: j['phone'] as String?,
      );
}

abstract class SessionStore {
  Future<Session?> read();
  Future<void> write(Session session);
  Future<void> clear();
}

/// Token lives in the Keychain / Android Keystore, never in SQLite or SharedPreferences.
class SecureSessionStore implements SessionStore {
  SecureSessionStore([FlutterSecureStorage? storage]) : _storage = storage ?? const FlutterSecureStorage();

  final FlutterSecureStorage _storage;
  static const _key = 'nexis.session';
  Session? _cached;

  @override
  Future<Session?> read() async {
    if (_cached != null) return _cached;
    final raw = await _storage.read(key: _key);
    return _cached = raw == null ? null : Session.fromJson(jsonDecode(raw) as Map<String, dynamic>);
  }

  @override
  Future<void> write(Session session) async {
    _cached = session;
    await _storage.write(key: _key, value: jsonEncode(session.toJson()));
  }

  @override
  Future<void> clear() async {
    _cached = null;
    await _storage.delete(key: _key);
  }
}

class MemorySessionStore implements SessionStore {
  MemorySessionStore([this._session]);

  Session? _session;

  @override
  Future<Session?> read() async => _session;

  @override
  Future<void> write(Session session) async => _session = session;

  @override
  Future<void> clear() async => _session = null;
}

/// Current session for widgets; `null` means signed out.
class SessionController extends ValueNotifier<Session?> {
  SessionController(this.store, {Stream<void>? signedOut, this.revoke}) : super(null) {
    signedOut?.listen((_) => value = null);
  }

  final SessionStore store;

  /// Revokes the token on the server (POST auth/logout).
  final Future<void> Function()? revoke;

  Future<void> restore() async => value = await store.read();

  Future<void> signIn(Session session) async {
    await store.write(session);
    value = session;
  }

  Future<void> signOut() async {
    // Server first so a copied token dies too; an offline or failed call must never keep the user signed in.
    try {
      await revoke?.call().timeout(const Duration(seconds: 5));
    } catch (_) {}
    await store.clear();
    value = null;
  }
}
