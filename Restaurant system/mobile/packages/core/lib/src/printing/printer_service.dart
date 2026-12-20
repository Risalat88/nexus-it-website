import 'dart:async';
import 'dart:math';
import 'dart:typed_data';

import 'package:sqflite/sqflite.dart';

import '../db/local_store.dart';
import 'transports.dart';

enum SlipKind { kot, bag }

class PrintAlert {
  const PrintAlert(this.printer, this.status, this.message);

  final String printer;
  final PrinterStatus status;
  final String message;
}

/// Durable print queue. Jobs live in SQLite until the printer confirms the write, so a slip survives
/// paper-out, a dropped Bluetooth link or an app restart, and a KOT is never printed twice by accident.
class PrinterService {
  PrinterService(this.store, {required this.transportFor, DateTime Function()? clock}) : _now = clock ?? DateTime.now;

  final LocalStore store;

  /// Maps a configured printer id (e.g. `lan:192.168.1.50`, `bt:AA:BB:..`, `usb:1002`) to its transport.
  final PrinterTransport Function(String printer) transportFor;
  final DateTime Function() _now;
  final _alerts = StreamController<PrintAlert>.broadcast();
  bool _draining = false;

  static const maxDelay = Duration(minutes: 2);

  /// Paper out / disconnected, for the alarm banner.
  Stream<PrintAlert> get alerts => _alerts.stream;

  /// Queues a slip. A second request for the same order and kind is ignored: use [reprint].
  Future<int> enqueue({required SlipKind kind, required int orderId, required String printer, required Uint8List bytes}) async {
    final now = _now().millisecondsSinceEpoch;
    final id = await store.db.insert('print_jobs',
        {'kind': kind.name, 'order_id': orderId, 'printer': printer, 'bytes': bytes, 'next_attempt_at': now, 'created_at': now},
        conflictAlgorithm: ConflictAlgorithm.ignore);
    if (id != 0) return id;
    return (await store.db.query('print_jobs', columns: ['id'], where: 'kind = ? AND order_id = ?', whereArgs: [kind.name, orderId])).first['id'] as int;
  }

  Future<void> reprint(int jobId) => store.db.update('print_jobs',
      {'kot_printed': 0, 'attempts': 0, 'last_error': null, 'next_attempt_at': _now().millisecondsSinceEpoch}, where: 'id = ?', whereArgs: [jobId]);

  Future<bool> isPrinted(SlipKind kind, int orderId) async =>
      (await store.db.query('print_jobs', columns: ['kot_printed'], where: 'kind = ? AND order_id = ?', whereArgs: [kind.name, orderId])).firstOrNull?['kot_printed'] == 1;

  Future<List<Map<String, Object?>>> pending() =>
      store.db.query('print_jobs', columns: ['id', 'kind', 'order_id', 'printer', 'attempts', 'last_error'], where: 'kot_printed = 0', orderBy: 'id');

  /// Prints every due job, oldest first. A failing printer is skipped until its backoff ends; others keep printing.
  Future<int> drain() async {
    if (_draining) return 0;
    _draining = true;
    var printed = 0;
    final blocked = <String>{};
    final transports = <String, PrinterTransport>{};
    try {
      final jobs = await store.db.query('print_jobs',
          where: 'kot_printed = 0 AND next_attempt_at <= ?', whereArgs: [_now().millisecondsSinceEpoch], orderBy: 'id');
      for (final job in jobs) {
        final printer = job['printer'] as String;
        if (blocked.contains(printer)) continue;
        final t = transports[printer] ??= transportFor(printer);
        try {
          final status = await t.status();
          if (status == PrinterStatus.paperOut || status == PrinterStatus.offline) {
            throw PrinterException(status, status == PrinterStatus.paperOut ? 'Printer $printer is out of paper' : 'Printer $printer is not connected');
          }
          await t.write(job['bytes'] as Uint8List);
          await store.db.update('print_jobs', {'kot_printed': 1, 'printed_at': _now().millisecondsSinceEpoch, 'last_error': null},
              where: 'id = ?', whereArgs: [job['id']]);
          printed++;
        } on PrinterException catch (e) {
          blocked.add(printer);
          await _retryLater(job, e.message);
          _alerts.add(PrintAlert(printer, e.status, e.message));
        }
      }
    } finally {
      for (final t in transports.values) {
        await t.close();
      }
      _draining = false;
    }
    return printed;
  }

  Future<void> _retryLater(Map<String, Object?> job, String error) {
    final attempts = (job['attempts'] as int) + 1;
    final delay = Duration(seconds: min(maxDelay.inSeconds, 2 << min(attempts, 10)));
    return store.db.update('print_jobs', {'attempts': attempts, 'last_error': error, 'next_attempt_at': _now().add(delay).millisecondsSinceEpoch},
        where: 'id = ?', whereArgs: [job['id']]);
  }

  void dispose() => _alerts.close();
}

/// Default mapping for printer ids of the form `lan:<host>[:port]`, `bt:<mac>`, `usb:<deviceId>`.
PrinterTransport transportForId(String printer) {
  final i = printer.indexOf(':');
  final kind = printer.substring(0, i), target = printer.substring(i + 1);
  return switch (kind) {
    'lan' => _lan(target),
    'bt' => BluetoothTransport(target),
    'usb' => UsbTransport(int.parse(target)),
    _ => throw ArgumentError.value(printer, 'printer', 'expected lan:, bt: or usb:'),
  };
}

LanTransport _lan(String target) {
  final j = target.lastIndexOf(':');
  final port = j < 0 ? null : int.tryParse(target.substring(j + 1));
  return port == null ? LanTransport(target) : LanTransport(target.substring(0, j), port: port);
}
