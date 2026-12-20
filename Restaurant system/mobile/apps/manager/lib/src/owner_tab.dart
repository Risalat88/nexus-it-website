import 'dart:async';

import 'package:flutter/material.dart';
import 'package:nexis_core/nexis_core.dart';
import 'package:path_provider/path_provider.dart';

import 'desk_data.dart';
import 'ops_widgets.dart';

/// Plan/licence strip, stock alarms, P&L, Manager-PIN voids, read-only COD cash-up, printer heartbeat and data exports.
class OwnerTab extends StatefulWidget {
  const OwnerTab({super.key, required this.api, required this.desk, required this.manifest, required this.session, this.printer, this.printerSettings});

  final ApiClient api;
  final DeskData desk;
  final Manifest? manifest;
  final SessionController session;
  final PrinterService? printer;
  final PrinterSettings? printerSettings;

  @override
  State<OwnerTab> createState() => _OwnerTabState();
}

class _OwnerTabState extends State<OwnerTab> {
  Map<String, dynamic>? _pnl;
  List<Map<String, dynamic>>? _journal;
  PrinterStatus? _printerStatus;
  int _unprinted = 0;
  String? _exporting;
  StreamSubscription<PrintAlert>? _alerts;

  bool get _owner => widget.session.value?.role == AppRole.owner;

  @override
  void initState() {
    super.initState();
    _alerts = widget.printer?.alerts.listen((a) => mounted ? setState(() => _printerStatus = a.status) : null);
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    _alerts?.cancel();
    super.dispose();
  }

  Future<void> _load() async {
    final today = ymd(DateTime.now());
    final journal = await attempt(context, () => widget.api.get('desk/journal', query: {'from': today, 'to': today}));
    final pnl = _owner && mounted ? await attempt(context, () => widget.api.get('desk/reports/pnl', query: {'from': today, 'to': today})) : null;
    await _checkPrinter();
    if (!mounted) return;
    setState(() {
      _journal = (journal?['entries'] as List?)?.cast<Map<String, dynamic>>() ?? _journal;
      _pnl = pnl ?? _pnl;
    });
  }

  Future<void> _checkPrinter() async {
    final id = await widget.printerSettings?.printer();
    final printer = widget.printer;
    if (id == null || printer == null) return;
    PrinterStatus status;
    try {
      status = await printer.transportFor(id).status();
    } on Object {
      status = PrinterStatus.offline;
    }
    final unprinted = (await printer.pending()).length;
    if (mounted) {
      setState(() {
        _printerStatus = status;
        _unprinted = unprinted;
      });
    }
  }

  Future<void> _void(Map<String, dynamic> entry) async {
    final reason = await askText(context, 'Void entry #${entry['id']}?', label: 'Reason');
    if (reason == null || reason.isEmpty || !mounted) return;
    final pin = await askText(context, 'Second manager\'s PIN', label: 'A different manager enters their PIN', number: true, obscure: true);
    if (pin == null || pin.isEmpty || !mounted) return;
    final ok = await attempt(context, () => widget.api.post('desk/journal/${entry['id']}/reverse', {'pin': pin, 'reason': reason}));
    if (ok != null && mounted) {
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('Entry #${entry['id']} reversed')));
      await _load();
    }
  }

  Future<void> _export(String dataset, String format) async {
    setState(() => _exporting = '$dataset.$format');
    try {
      final dir = await getApplicationDocumentsDirectory();
      if (!mounted) return;
      final file = await attempt(context, () => ExportDownloader(widget.api).save(dataset, format, dir));
      if (file != null && mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('Saved ${file.path}')));
    } finally {
      if (mounted) setState(() => _exporting = null);
    }
  }

  @override
  Widget build(BuildContext context) => ListenableBuilder(
    listenable: widget.desk,
    builder: (context, _) {
      final alarms = widget.desk.rows('stock_alarms').where((a) => a['status'] == 'open').toList()
        ..sort((a, b) => (a['tier'] == 'red' ? 0 : 1) - (b['tier'] == 'red' ? 0 : 1));
      final t = Theme.of(context).textTheme;
      return RefreshIndicator(
        onRefresh: () => Future.wait([_load(), widget.desk.sync()]),
        child: ListView(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 32),
          children: [
            _licenseStrip(context),
            const SectionTitle('Alarms'),
            if (alarms.isEmpty) const AlarmBanner(level: AlarmLevel.ok, message: 'No open stock alarms'),
            for (final a in alarms)
              Padding(
                padding: const EdgeInsets.only(bottom: 8),
                child: AlarmBanner(
                  level: AlarmLevel.fromTier(a['tier'] as String?),
                  message: a['dish'] != null
                      ? '${a['dish']}: today\'s quota is nearly sold out'
                      : '${a['ingredient']} low: ${a['current_qty']} ${a['unit']} left',
                  action: 'Acknowledge',
                  onAction: () async {
                    await attempt(context, () => widget.api.post('desk/alarms/${a['id']}/ack'));
                    await widget.desk.sync();
                  },
                ),
              ),
            _printerCard(context),
            if (_owner) ...[
              const SectionTitle('Today\'s P&L'),
              if (_pnl == null)
                const Text('Loading…')
              else ...[
                Wrap(
                  spacing: 24,
                  runSpacing: 8,
                  children: [
                    for (final (label, key) in const [('Income', 'income'), ('Expense', 'expense'), ('Net', 'net')])
                      Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(label, style: t.bodySmall),
                          Text(money(asDouble((_pnl!['totals'] as Map)[key])), style: t.titleLarge?.copyWith(fontWeight: FontWeight.w700)),
                        ],
                      ),
                  ],
                ),
                for (final b in (_pnl!['by_brand'] as Map).values)
                  ListTile(dense: true, contentPadding: EdgeInsets.zero, title: Text('${b['name']}'), trailing: Text(money(asDouble(b['net'])))),
                if (_pnl!['chain_ok'] != true) const AlarmBanner(level: AlarmLevel.red, message: 'Ledger hash chain check failed. Contact support.'),
              ],
            ],
            const SectionTitle('COD cash-up (read-only)'),
            for (final r in widget.desk.rows('riders').where((r) => asDouble(r['cod_today']) > 0 || r['is_online'] == true || r['is_online'] == 1))
              ListTile(
                contentPadding: EdgeInsets.zero,
                title: Text('${r['name']}'),
                subtitle: Text('Deposit ${money(asDouble(r['cod_deposit_balance']))} · cap ${money(asDouble(r['cod_cap']))}'),
                trailing: Text('${money(asDouble(r['cod_today']))} in hand', style: t.titleSmall),
              ),
            if (widget.desk.rows('riders').isEmpty) const Text('No riders yet.'),
            const SectionTitle('Today\'s journal'),
            if (_journal == null) const Text('Loading…'),
            for (final e in _journal ?? const <Map<String, dynamic>>[])
              ListTile(
                contentPadding: EdgeInsets.zero,
                title: Text('#${e['id']} ${e['event']}'),
                subtitle: Text('${e['memo'] ?? ''}${e['reversed'] == true ? ' · reversed' : ''}', maxLines: 1, overflow: TextOverflow.ellipsis),
                trailing: e['reversed'] == true || e['reverses_entry_id'] != null ? null : TextButton(onPressed: () => _void(e), child: const Text('Void')),
              ),
            const SectionTitle('Data export'),
            Text('Always available, even when online ordering is paused.', style: t.bodySmall),
            const SizedBox(height: 8),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                for (final d in ExportDownloader.datasets)
                  for (final f in ExportDownloader.formats)
                    OutlinedButton.icon(
                      onPressed: _exporting != null ? null : () => _export(d, f),
                      icon: _exporting == '$d.$f'
                          ? const SizedBox.square(dimension: 16, child: CircularProgressIndicator(strokeWidth: 2))
                          : const Icon(Icons.download),
                      label: Text('${d.replaceAll('_', ' ')} ${f.toUpperCase()}'),
                    ),
              ],
            ),
          ],
        ),
      );
    },
  );

  Widget _licenseStrip(BuildContext context) {
    final m = widget.manifest;
    if (m == null) return const AlarmBanner(level: AlarmLevel.info, message: 'Plan status loading…');
    final until = m.paidUntil;
    final plan = '${m.planTier.replaceAll('_', ' ')}${until == null ? '' : ' · paid until ${ymd(until)}'}';
    return switch (m.licenseStatus) {
      'read_only_locked' => AlarmBanner(
        level: AlarmLevel.red,
        message: 'Online ordering paused (licence locked). Deliveries in progress, history and exports still work. $plan',
      ),
      'grace' => AlarmBanner(level: AlarmLevel.amber, message: 'Licence in grace period: renew to keep online ordering. $plan'),
      _ => AlarmBanner(level: AlarmLevel.ok, message: 'Licence active · $plan'),
    };
  }

  Widget _printerCard(BuildContext context) {
    final settings = widget.printerSettings;
    final status = _printerStatus;
    final level = switch (status) {
      PrinterStatus.ready || PrinterStatus.unknown => _unprinted > 0 ? AlarmLevel.amber : AlarmLevel.ok,
      null => AlarmLevel.info,
      _ => AlarmLevel.red,
    };
    return Padding(
      padding: const EdgeInsets.only(top: 8),
      child: AlarmBanner(
        level: level,
        message: settings == null
            ? 'Printing is off on this device'
            : status == null
            ? 'KOT printer not set up'
            : 'KOT printer ${status.name}${_unprinted > 0 ? ' · $_unprinted slip(s) waiting' : ''}',
        action: settings == null ? null : 'Printer',
        onAction: settings == null
            ? null
            : () async {
                await showPrinterSetup(context, settings);
                await _checkPrinter();
              },
      ),
    );
  }
}
