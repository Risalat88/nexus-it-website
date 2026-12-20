import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:nexis_core/nexis_core.dart';

/// `desk/sync` delta feed. In mobile_only setups the Manager/Kitchen phones play the Restaurant PC's role.
/// Rows merge by id; the cursor lives in memory, so every app start begins with a full sync.
class DeskData extends ChangeNotifier {
  DeskData(this.api, {this.heartbeat});

  final ApiClient api;

  /// Extra query sent with each sync, e.g. this phone's print-queue health for diagnostics.
  final Future<Map<String, String>> Function()? heartbeat;

  final Map<String, Map<int, Map<String, dynamic>>> _tables = {};
  late final poller = Poller(sync);
  String? _cursor;
  bool offline = false;
  bool loaded = false;

  List<Map<String, dynamic>> rows(String table) => [...?_tables[table]?.values];

  Future<void> sync() async {
    try {
      final res = await api.get('desk/sync', query: {'since': ?_cursor, ...?await heartbeat?.call()});
      for (final MapEntry(:key, :value) in ((res['tables'] as Map?) ?? const {}).entries) {
        final table = _tables.putIfAbsent(key as String, () => {});
        if (key == 'riders') table.clear(); // always sent whole
        for (final r in (value as List).cast<Map<String, dynamic>>()) {
          table[r['id'] as int] = r;
        }
      }
      _cursor = res['cursor'] as String? ?? _cursor;
      offline = false;
      loaded = true;
    } on ApiOffline {
      offline = true;
    } on ApiException {
      loaded = true; // e.g. a role that may not read some tables; show what we have
    }
    notifyListeners();
  }

  /// Field-level compare-and-set (the same merge the PC uses): returns the server's conflicting fields, if any.
  Future<List<Map<String, dynamic>>> update(String table, int id, String field, Object? base, Object value) async {
    final res = await api.patch('desk/records/$table/$id', {
      'changes': {
        field: {'base': base, 'value': value},
      },
    });
    final row = (res['row'] as Map?)?.cast<String, dynamic>();
    if (row != null) _tables.putIfAbsent(table, () => {})[id] = {...?_tables[table]?[id], ...row};
    notifyListeners();
    return ((res['conflicts'] as List?) ?? const []).cast<Map<String, dynamic>>();
  }

  @override
  void dispose() {
    poller.stop();
    super.dispose();
  }
}
