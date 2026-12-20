import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:nexis_core/nexis_core.dart';

import 'desk_data.dart';
import 'monitor_tab.dart';
import 'ops_widgets.dart';
import 'owner_tab.dart';
import 'stock_tab.dart';

/// Manager App (mobile-only setups): orders, stock and quotas, the live monitor and the owner dashboard.
class ManagerApp extends StatelessWidget {
  const ManagerApp({super.key, required this.api, required this.session, this.store, this.printer});

  final ApiClient api;
  final SessionController session;

  /// Local KOT printer settings and queue; without them orders are accepted but not printed here.
  final LocalStore? store;
  final PrinterService? printer;

  @override
  Widget build(BuildContext context) => MaterialApp(
    title: 'Nexis Manager',
    theme: nexisTheme(Brightness.light),
    darkTheme: nexisTheme(Brightness.dark),
    home: RoleGuard(
      session: session,
      allowed: const {AppRole.manager, AppRole.owner},
      signIn: StaffSignInScreen(api: api, session: session, title: 'Nexis Manager'),
      child: ManagerHome(api: api, session: session, store: store, printer: printer),
    ),
  );
}

const _incoming = {'pending_approval', 'pending_payment'};

class ManagerHome extends StatefulWidget {
  const ManagerHome({super.key, required this.api, required this.session, this.store, this.printer});

  final ApiClient api;
  final SessionController session;
  final LocalStore? store;
  final PrinterService? printer;

  @override
  State<ManagerHome> createState() => _ManagerHomeState();
}

class _ManagerHomeState extends State<ManagerHome> with WidgetsBindingObserver {
  late final _poller = Poller(_refresh);
  late final _desk = DeskData(widget.api, heartbeat: _printerHealth);
  late final _printerSettings = widget.store == null ? null : PrinterSettings(widget.store!);
  List<Map<String, dynamic>>? _orders;
  Manifest? _manifest;
  final _seen = <int>{};
  bool _offline = false;
  int _section = 0;
  bool _inProgress = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _poller.start();
    _desk.poller.start();
    _loadManifest();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    final on = state == AppLifecycleState.resumed;
    for (final p in [_poller, _desk.poller]) {
      on ? p.start() : p.stop();
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _poller.stop();
    _desk.dispose();
    super.dispose();
  }

  Future<void> _loadManifest() async {
    try {
      final raw = await widget.api.get('system/manifest');
      if (mounted) setState(() => _manifest = Manifest(raw));
    } on Object {
      // keep the last one; the strip shows "unknown" until it loads
    }
  }

  Future<Map<String, String>> _printerHealth() async {
    final p = widget.printer;
    if (p == null) return const {};
    return {'unprinted': '${(await p.pending()).length}'};
  }

  Future<void> _refresh() async {
    try {
      final res = await widget.api.get('manager/orders');
      final orders = (res['orders'] as List).cast<Map<String, dynamic>>();
      final fresh = orders.where((o) => _incoming.contains(o['status']) && !_seen.contains(o['id'])).toList();
      // Chime only for orders that arrive while the app is open, not for the first load.
      if (_orders != null && fresh.isNotEmpty) {
        SystemSound.play(SystemSoundType.alert);
        HapticFeedback.heavyImpact();
      }
      _seen.addAll(orders.map((o) => o['id'] as int));
      if (mounted) {
        setState(() {
          _orders = orders;
          _offline = false;
        });
      }
    } on ApiOffline {
      if (mounted) setState(() => _offline = true);
    }
  }

  Future<void> _accepted(Map<String, dynamic> order) async {
    final settings = _printerSettings, printer = widget.printer;
    if (settings == null || printer == null) return;
    final queued = await settings.printKot(printer, order);
    if (!queued && mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: const Text('No KOT printer set up on this phone.'),
          action: SnackBarAction(label: 'Set up', onPressed: () => showPrinterSetup(context, settings)),
        ),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final orders = _orders;
    final incoming = orders?.where((o) => _incoming.contains(o['status'])).toList() ?? const [];
    final active = orders?.where((o) => !_incoming.contains(o['status'])).toList() ?? const [];
    final shown = _inProgress ? active : incoming;
    final redAlarms = _desk.rows('stock_alarms').where((a) => a['tier'] == 'red' && a['status'] == 'open').length;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Nexis Manager'),
        actions: [IconButton(tooltip: 'Sign out', icon: const Icon(Icons.logout), onPressed: widget.session.signOut)],
      ),
      body: Column(
        children: [
          if (_offline)
            MaterialBanner(
              leading: const Icon(Icons.cloud_off),
              content: const Text('No connection. Showing the last orders we loaded.'),
              actions: [TextButton(onPressed: _poller.wake, child: const Text('Retry'))],
            ),
          Expanded(
            child: IndexedStack(
              index: _section,
              children: [
                for (final (i, tab) in <Widget>[
                  Column(
                    children: [
                      Padding(
                        padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
                        child: SegmentedButton<bool>(
                          segments: [
                            ButtonSegment(value: false, label: Text('Incoming${incoming.isEmpty ? '' : ' (${incoming.length})'}')),
                            ButtonSegment(value: true, label: Text('In progress${active.isEmpty ? '' : ' (${active.length})'}')),
                          ],
                          selected: {_inProgress},
                          showSelectedIcon: false,
                          onSelectionChanged: (v) => setState(() => _inProgress = v.first),
                        ),
                      ),
                      Expanded(
                        child: orders == null
                            ? const Center(child: CircularProgressIndicator())
                            : RefreshIndicator(
                                onRefresh: _refresh,
                                child: shown.isEmpty
                                    ? ListView(
                                        children: [
                                          SizedBox(
                                            height: 420,
                                            child: _inProgress
                                                ? const EmptyState(icon: Icons.soup_kitchen_outlined, title: 'Nothing in progress')
                                                : const EmptyState(
                                                    icon: Icons.inbox_outlined,
                                                    title: 'No orders waiting',
                                                    message: 'New app orders appear here within 10 seconds.',
                                                  ),
                                          ),
                                        ],
                                      )
                                    : ListView.separated(
                                        padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
                                        itemCount: shown.length,
                                        separatorBuilder: (_, _) => const SizedBox(height: 12),
                                        itemBuilder: (_, i) => Rise(
                                          key: ValueKey(shown[i]['id']),
                                          index: i,
                                          child: OrderCard(
                                            order: shown[i],
                                            api: widget.api,
                                            onDone: _poller.wake,
                                            onAccepted: _accepted,
                                            trxIdEnabled: _manifest?.trxIdEnabled ?? true,
                                          ),
                                        ),
                                      ),
                              ),
                      ),
                    ],
                  ),
                  StockTab(api: widget.api, desk: _desk),
                  MonitorTab(desk: _desk),
                  OwnerTab(
                    api: widget.api,
                    desk: _desk,
                    manifest: _manifest,
                    session: widget.session,
                    printer: widget.printer,
                    printerSettings: _printerSettings,
                  ),
                ].indexed)
                  TickerMode(enabled: i == _section, child: tab), // hidden tabs keep state but stop animating
              ],
            ),
          ),
        ],
      ),
      bottomNavigationBar: ListenableBuilder(
        listenable: _desk,
        builder: (context, _) => NavigationBar(
          selectedIndex: _section,
          onDestinationSelected: (i) => setState(() => _section = i),
          destinations: [
            NavigationDestination(
              icon: Badge(isLabelVisible: incoming.isNotEmpty, label: Text('${incoming.length}'), child: const Icon(Icons.inbox_outlined)),
              label: 'Orders',
            ),
            const NavigationDestination(icon: Icon(Icons.inventory_2_outlined), label: 'Stock'),
            const NavigationDestination(icon: Icon(Icons.monitor_heart_outlined), label: 'Monitor'),
            NavigationDestination(
              icon: Badge(isLabelVisible: redAlarms > 0, label: Text('$redAlarms'), child: const Icon(Icons.dashboard_outlined)),
              label: 'Owner',
            ),
          ],
        ),
      ),
    );
  }
}

class OrderCard extends StatefulWidget {
  const OrderCard({super.key, required this.order, required this.api, required this.onDone, this.onAccepted, this.trxIdEnabled = true});

  final Map<String, dynamic> order;
  final ApiClient api;
  final Future<void> Function() onDone;

  /// Runs after a successful accept/approval: prints the KOT.
  final Future<void> Function(Map<String, dynamic> order)? onAccepted;

  /// TrxID details and approval appear only when the manifest's mfs_mode is trxid.
  final bool trxIdEnabled;

  @override
  State<OrderCard> createState() => _OrderCardState();
}

class _OrderCardState extends State<OrderCard> {
  late final _received = TextEditingController(text: '${widget.order['payment']?['amount'] ?? widget.order['total']}');
  bool _busy = false;

  Map<String, dynamic> get o => widget.order;

  Future<void> _act(String path, String done, {Map<String, dynamic>? body, bool kot = false}) async {
    setState(() => _busy = true);
    final ok = await attempt(context, () => widget.api.post('manager/orders/${o['id']}/$path', body));
    if (ok != null && mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(done)));
    if (ok != null && kot) await widget.onAccepted?.call(o);
    await widget.onDone();
    if (mounted) setState(() => _busy = false);
  }

  Future<bool> _confirm(String title, String message, String yes, {bool danger = false}) async =>
      await showDialog<bool>(
        context: context,
        builder: (c) => AlertDialog(
          title: Text(title),
          content: Text(message),
          actions: [
            TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('Back')),
            FilledButton(
              style: danger ? FilledButton.styleFrom(backgroundColor: Theme.of(c).colorScheme.error) : null,
              onPressed: () => Navigator.pop(c, true),
              child: Text(yes),
            ),
          ],
        ),
      ) ??
      false;

  Future<void> _reject() async {
    if (await _confirm('Reject order #${o['id']}?', 'The customer is told it was cancelled.', 'Reject', danger: true)) {
      await _act('cancel', 'Order #${o['id']} cancelled');
    }
  }

  Future<void> _approve() async {
    final p = o['payment'] as Map<String, dynamic>;
    final amount = asDouble(_received.text);
    if (await _confirm(
      'Approve ${money(amount)}?',
      'TrxID ${p['trx_id']} to SIM ${p['sim_number']}. Approve only if the SIM\'s SMS shows this TrxID and amount.',
      'Approve',
    )) {
      await _act('approve-trxid', 'Payment approved; order #${o['id']} sent to the kitchen', body: {'received_amount': _received.text.trim()}, kot: true);
    }
  }

  @override
  void dispose() {
    _received.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context);
    final status = o['status'] as String;
    final method = o['payment_method'] as String? ?? '';
    final mfs = method == 'bkash' || method == 'nagad';
    final p = o['payment'] as Map<String, dynamic>?;
    final created = DateTime.tryParse('${o['created_at']}');
    final mins = created == null ? null : DateTime.now().difference(created).inMinutes;
    final items = (o['items'] as List).cast<Map<String, dynamic>>();

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('#${o['id']}${o['label'] != null ? ' · ${o['label']}' : ''}', style: t.textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700)),
                      Text(
                        [(o['mode'] as String? ?? '').replaceAll('_', ' '), if (mins != null) '$mins min ago'].join(' · '),
                        style: t.textTheme.bodySmall?.copyWith(color: t.colorScheme.onSurfaceVariant),
                      ),
                    ],
                  ),
                ),
                Column(
                  crossAxisAlignment: CrossAxisAlignment.end,
                  children: [
                    Text(money(asDouble(o['total'])), style: t.textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700)),
                    const SizedBox(height: 4),
                    Chip(label: Text(method.toUpperCase()), visualDensity: VisualDensity.compact, padding: EdgeInsets.zero),
                  ],
                ),
              ],
            ),
            const SizedBox(height: 8),
            for (final i in items) Text('${i['qty']} × ${i['name']}'),
            if (!_incoming.contains(status)) ...[
              const SizedBox(height: 8),
              Text(
                status.replaceAll('_', ' '),
                style: TextStyle(color: t.colorScheme.primary, fontWeight: FontWeight.w600),
              ),
            ],
            if (status == 'pending_payment') _note(context, 'Waiting for the customer to pay.'),
            if (status == 'pending_approval' && !mfs) ...[
              const SizedBox(height: 12),
              Row(
                children: [
                  Expanded(
                    child: OutlinedButton(onPressed: _busy ? null : _reject, child: const Text('Reject')),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: FilledButton(
                      onPressed: _busy ? null : () => _act('accept', 'Order #${o['id']} accepted; KOT sent', kot: true),
                      child: const Text('Accept & Print KOT'),
                    ),
                  ),
                ],
              ),
            ],
            if (status == 'pending_approval' && mfs && !widget.trxIdEnabled) _note(context, 'Paid online: waiting for the payment gateway to confirm.'),
            if (status == 'pending_approval' && mfs && widget.trxIdEnabled && p?['trx_id'] == null) _note(context, 'Waiting for the customer\'s TrxID.'),
            if (status == 'pending_approval' && mfs && widget.trxIdEnabled && p?['trx_id'] != null) ...[
              const SizedBox(height: 12),
              Container(
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(color: t.colorScheme.secondaryContainer.withValues(alpha: .5), borderRadius: BorderRadius.circular(14)),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    _kv(context, 'TrxID', '${p!['trx_id']}', mono: true),
                    _kv(context, 'Sender ends', '…${p['sender_last4']}', mono: true),
                    _kv(context, 'Sent to SIM', '${p['sim_number']}', mono: true),
                    if (p['status'] == 'auto_matched')
                      Padding(
                        padding: const EdgeInsets.only(top: 6),
                        child: Row(
                          children: [
                            Icon(Icons.verified, size: 18, color: t.colorScheme.primary),
                            const SizedBox(width: 6),
                            const Expanded(child: Text('SMS on the SIM matched this TrxID')),
                          ],
                        ),
                      ),
                    const SizedBox(height: 12),
                    TextField(
                      controller: _received,
                      keyboardType: const TextInputType.numberWithOptions(decimal: true),
                      decoration: const InputDecoration(labelText: 'Amount received', prefixText: '৳ '),
                    ),
                    const SizedBox(height: 12),
                    Row(
                      children: [
                        Expanded(
                          child: OutlinedButton(onPressed: _busy ? null : _reject, child: const Text('Reject')),
                        ),
                        const SizedBox(width: 12),
                        Expanded(
                          child: FilledButton(onPressed: _busy ? null : _approve, child: const Text('Approve & Print KOT')),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }

  Widget _note(BuildContext context, String text) => Padding(
    padding: const EdgeInsets.only(top: 8),
    child: Text(text, style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant)),
  );

  Widget _kv(BuildContext context, String k, String v, {bool mono = false}) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 2),
    child: Row(
      children: [
        Expanded(
          child: Text(k, style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant)),
        ),
        Text(
          v,
          style: TextStyle(fontWeight: FontWeight.w600, fontFamily: mono ? 'monospace' : null),
        ),
      ],
    ),
  );
}
