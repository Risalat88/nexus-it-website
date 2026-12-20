import 'dart:convert';

import '../db/local_store.dart';
import 'api_client.dart';

/// `GET /api/v1/system/manifest`: what this install runs and which payment mode is on.
class Manifest {
  Manifest(this.raw);

  final Map<String, dynamic> raw;

  String get setupType => raw['setup_type'] as String? ?? 'mobile_only';

  bool get isHybrid => setupType == 'hybrid';

  String get mfsMode => raw['mfs_mode'] as String? ?? 'trxid';

  bool get trxIdEnabled => mfsMode == 'trxid';

  Map<String, bool> get verticals => (raw['verticals'] as Map<String, dynamic>? ?? {}).map((k, v) => MapEntry(k, v == true));

  /// starter_mobile_only | pro_hybrid | private_buyout
  String get planTier => raw['plan_tier'] as String? ?? 'starter_mobile_only';

  /// active | grace | read_only_locked
  String get licenseStatus => raw['license_status'] as String? ?? 'active';

  /// New orders are refused (402); in-flight orders, tracking, history and exports keep working.
  bool get orderingPaused => licenseStatus == 'read_only_locked';

  DateTime? get paidUntil => DateTime.tryParse(raw['paid_until'] as String? ?? '');

  /// osm (OpenStreetMap, default) | google
  String get mapsProvider => raw['maps_provider'] == 'google' ? 'google' : 'osm';

  List<Map<String, dynamic>> get brands => (raw['brands'] as List? ?? []).cast<Map<String, dynamic>>();
}

class ManifestRepository {
  ManifestRepository(this.api, this.store);

  final ApiClient api;
  final LocalStore store;

  static const _key = 'manifest';

  /// Fresh from the server when reachable, otherwise the last cached copy, so the app still boots offline.
  Future<Manifest> load() async {
    try {
      final raw = await api.get('system/manifest');
      await store.write(_key, jsonEncode(raw));
      return Manifest(raw);
    } on ApiOffline {
      final cached = await store.read(_key);
      if (cached == null) rethrow;
      return Manifest(jsonDecode(cached) as Map<String, dynamic>);
    }
  }
}
