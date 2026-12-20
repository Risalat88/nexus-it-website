import 'dart:async';

import 'package:flutter/material.dart';
import 'package:nexis_core/nexis_core.dart';
import 'package:print_bluetooth_thermal/print_bluetooth_thermal.dart';

/// shortcut: one prep budget for every dish; move to a per-dish or per-station target when kitchens ask for it.
const prepBudget = Duration(minutes: 15);

/// Green under 60% of the budget, amber up to 100%, red after.
AlarmLevel prepLevel(Duration elapsed) => elapsed < prepBudget * .6
    ? AlarmLevel.ok
    : elapsed < prepBudget
    ? AlarmLevel.amber
    : AlarmLevel.red;

String mmss(Duration d) => '${d.inMinutes}:${(d.inSeconds % 60).toString().padLeft(2, '0')}';

DateTime? parseTime(Object? iso) => iso is String ? DateTime.tryParse(iso)?.toLocal() : null;

String ymd(DateTime d) => '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';

/// Rebuilds every second, for live timers.
class Ticking extends StatefulWidget {
  const Ticking({super.key, required this.builder});

  final WidgetBuilder builder;

  @override
  State<Ticking> createState() => _TickingState();
}

class _TickingState extends State<Ticking> {
  late final Timer _t = Timer.periodic(const Duration(seconds: 1), (_) => setState(() {}));

  @override
  void dispose() {
    _t.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => widget.builder(context);
}

class SectionTitle extends StatelessWidget {
  const SectionTitle(this.text, {super.key, this.trailing});

  final String text;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.fromLTRB(4, 20, 4, 8),
    child: Row(
      children: [
        Expanded(
          child: Text(text, style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700)),
        ),
        ?trailing,
      ],
    ),
  );
}

/// Labelled 0..1 gauge that turns amber at [warnAt] and red when full.
class Gauge extends StatelessWidget {
  const Gauge({super.key, required this.value, required this.label, this.warnAt = .8});

  final double value;
  final String label;
  final double warnAt;

  @override
  Widget build(BuildContext context) {
    final v = value.isFinite ? value.clamp(0.0, 1.0) : 0.0;
    final level = v >= 1
        ? AlarmLevel.red
        : v >= warnAt
        ? AlarmLevel.amber
        : AlarmLevel.ok;
    return Semantics(
      label: label,
      value: '${(v * 100).round()}%',
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(label, style: Theme.of(context).textTheme.bodySmall),
          const SizedBox(height: 4),
          LinearProgressIndicator(value: v, minHeight: 8, color: level.color, borderRadius: BorderRadius.circular(4)),
        ],
      ),
    );
  }
}

Future<String?> askText(BuildContext context, String title, {String initial = '', String? label, bool number = false, bool obscure = false}) {
  final c = TextEditingController(text: initial);
  return showDialog<String>(
    context: context,
    builder: (d) => AlertDialog(
      title: Text(title),
      content: TextField(
        controller: c,
        autofocus: true,
        obscureText: obscure,
        keyboardType: number ? const TextInputType.numberWithOptions(decimal: true) : null,
        decoration: InputDecoration(labelText: label),
        onSubmitted: (v) => Navigator.pop(d, v.trim()),
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(d), child: const Text('Cancel')),
        FilledButton(onPressed: () => Navigator.pop(d, c.text.trim()), child: const Text('Save')),
      ],
    ),
  );
}

/// This phone's KOT printer: id (`bt:<mac>`, `lan:<ip>[:port]`, `usb:<deviceId>`) and paper width.
class PrinterSettings {
  PrinterSettings(this.store);

  final LocalStore store;

  Future<String?> printer() => store.read('printer');

  Future<PaperWidth> width() async => await store.read('paper') == '58' ? PaperWidth.mm58 : PaperWidth.mm80;

  Future<void> save(String printer, PaperWidth width) async {
    await store.write('printer', printer);
    await store.write('paper', width == PaperWidth.mm58 ? '58' : '80');
  }

  /// Queues the KOT (deduplicated per order) and starts printing; a failed print stays queued and retries.
  Future<bool> printKot(PrinterService service, Map<String, dynamic> order) async {
    final id = await printer();
    if (id == null) return false;
    final bytes = kotSlip(
      width: await width(),
      orderId: order['id'] as int,
      brand: order['brand'] as String? ?? '',
      label: order['label'] as String?,
      at: DateTime.now(),
      lines: [for (final i in (order['items'] as List).cast<Map<String, dynamic>>()) SlipLine(i['name'] as String, i['qty'] as int)],
    );
    await service.enqueue(kind: SlipKind.kot, orderId: order['id'] as int, printer: id, bytes: bytes);
    unawaited(service.drain());
    return true;
  }
}

/// Pick a paired Bluetooth printer, or type a LAN/USB id; choose 58 or 80 mm paper.
Future<void> showPrinterSetup(BuildContext context, PrinterSettings settings) async {
  final current = await settings.printer();
  var width = await settings.width();
  List<BluetoothInfo> paired = const [];
  try {
    paired = await PrintBluetoothThermal.pairedBluetooths;
  } on Object {
    // No Bluetooth on this device or permission refused: the typed id still works.
  }
  if (!context.mounted) return;
  final id = TextEditingController(text: current ?? '');
  await showModalBottomSheet<void>(
    context: context,
    isScrollControlled: true,
    showDragHandle: true,
    builder: (sheet) => StatefulBuilder(
      builder: (sheet, set) => Padding(
        padding: EdgeInsets.fromLTRB(16, 0, 16, 16 + MediaQuery.viewInsetsOf(sheet).bottom),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text('KOT printer', style: Theme.of(sheet).textTheme.titleLarge),
            RadioGroup<String>(
              groupValue: id.text,
              onChanged: (v) => set(() => id.text = v!),
              child: Column(
                children: [for (final p in paired) RadioListTile<String>(value: 'bt:${p.macAdress}', title: Text(p.name), subtitle: Text(p.macAdress))],
              ),
            ),
            TextField(
              controller: id,
              decoration: const InputDecoration(labelText: 'Printer id', helperText: 'bt:AA:BB:CC:DD:EE:FF · lan:192.168.1.50 · usb:1002'),
            ),
            const SizedBox(height: 12),
            SegmentedButton<PaperWidth>(
              segments: const [
                ButtonSegment(value: PaperWidth.mm58, label: Text('58 mm')),
                ButtonSegment(value: PaperWidth.mm80, label: Text('80 mm')),
              ],
              selected: {width},
              onSelectionChanged: (s) => set(() => width = s.first),
            ),
            const SizedBox(height: 16),
            FilledButton(
              onPressed: () async {
                final v = id.text.trim();
                if (!RegExp(r'^(bt|lan|usb):.+').hasMatch(v)) return;
                await settings.save(v, width);
                if (sheet.mounted) Navigator.pop(sheet);
              },
              child: const Text('Save printer'),
            ),
          ],
        ),
      ),
    ),
  );
}
