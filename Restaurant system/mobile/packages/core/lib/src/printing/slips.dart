import 'dart:typed_data';

import 'escpos.dart';

class SlipLine {
  const SlipLine(this.name, this.qty, {this.options = const [], this.amount});

  final String name;
  final int qty;
  final List<String> options;
  final String? amount;
}

String _time(DateTime t) => '${t.hour.toString().padLeft(2, '0')}:${t.minute.toString().padLeft(2, '0')}';

/// Kitchen order ticket: big order number, no prices.
Uint8List kotSlip({required PaperWidth width, required int orderId, required String brand, required List<SlipLine> lines, required DateTime at, String? label, String? note}) {
  final p = EscPos(width)
    ..align(PrintAlign.center)
    ..bold(true)
    ..size(2)
    ..text('KOT #$orderId')
    ..size(1)
    ..text(brand)
    ..bold(false)
    ..text(_time(at));
  if (label != null) {
    p
      ..bold(true)
      ..text('** $label **')
      ..bold(false);
  }
  p
    ..align(PrintAlign.left)
    ..divider();
  for (final l in lines) {
    p
      ..bold(true)
      ..text('${l.qty} x ${l.name}')
      ..bold(false);
    for (final o in l.options) {
      p.text('   + $o');
    }
  }
  if (note != null && note.isNotEmpty) {
    p
      ..divider()
      ..text('NOTE: $note');
  }
  return (p
        ..feed(3)
        ..cut())
      .build();
}

/// Label stuck on the delivery bag: what's inside and how it's paid. No full phone number.
Uint8List bagSlip({
  required PaperWidth width,
  required int orderId,
  required List<SlipLine> lines,
  required String total,
  required String paymentMethod,
  required bool paid,
  String? customerName,
  String? zone,
}) {
  final p = EscPos(width)
    ..align(PrintAlign.center)
    ..bold(true)
    ..size(2)
    ..text('#$orderId')
    ..size(1)
    ..text(paid ? 'PAID' : 'COLLECT ${paymentMethod.toUpperCase()}')
    ..bold(false)
    ..align(PrintAlign.left);
  if (customerName != null) p.text(customerName);
  if (zone != null) p.text(zone);
  p.divider();
  for (final l in lines) {
    p.row('${l.qty} x ${l.name}', l.amount ?? '');
  }
  return (p
        ..divider()
        ..bold(true)
        ..row('TOTAL', total)
        ..bold(false)
        ..feed(3)
        ..cut())
      .build();
}
