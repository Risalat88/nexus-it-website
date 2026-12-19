import 'package:flutter/material.dart';
import 'package:nexis_core/nexis_core.dart';

/// Manager App (mobile-only setups): the incoming queue, COD accept/reject and bKash/Nagad TrxID approval.
class ManagerApp extends StatelessWidget {
  const ManagerApp({super.key, required this.api, required this.session});

  final ApiClient api;
  final SessionController session;

  @override
  Widget build(BuildContext context) => MaterialApp(
        title: 'Nexis Manager',
        theme: nexisTheme(Brightness.light),
        darkTheme: nexisTheme(Brightness.dark),
        home: RoleGuard(
          session: session,
          allowed: const {AppRole.manager, AppRole.owner},
          signIn: StaffSignInScreen(api: api, session: session, title: 'Nexis Manager'),
          child: ManagerHome(api: api, session: session),
        ),
      );
}

const _incoming = {'pending_approval', 'pending_payment'};

class ManagerHome extends StatefulWidget {
  const ManagerHome({super.key, required this.api, required this.session});

  final ApiClient api;
  final SessionController session;

  @override
  State<ManagerHome> createState() => _ManagerHomeState();
}

class _ManagerHomeState extends State<ManagerHome> with WidgetsBindingObserver {
  late final _poller = Poller(_refresh);
  List<Map<String, dynamic>>? _orders;
  bool _offline = false;
  int _tab = 0;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _poller.start();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) => state == AppLifecycleState.resumed ? _poller.start() : _poller.stop();

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _poller.stop();
    super.dispose();
  }

  Future<void> _refresh() async {
    try {
      final res = await widget.api.get('manager/orders');
      if (mounted) {
        setState(() {
          _orders = (res['orders'] as List).cast<Map<String, dynamic>>();
          _offline = false;
        });
      }
    } on ApiOffline {
      if (mounted) setState(() => _offline = true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final orders = _orders;
    final incoming = orders?.where((o) => _incoming.contains(o['status'])).toList() ?? const [];
    final active = orders?.where((o) => !_incoming.contains(o['status'])).toList() ?? const [];
    final shown = _tab == 0 ? incoming : active;
    return Scaffold(
      appBar: AppBar(title: const Text('Nexis Manager'), actions: [
        IconButton(tooltip: 'Sign out', icon: const Icon(Icons.logout), onPressed: widget.session.signOut),
      ]),
      body: Column(children: [
        if (_offline)
          MaterialBanner(
            leading: const Icon(Icons.cloud_off),
            content: const Text('No connection. Showing the last orders we loaded.'),
            actions: [TextButton(onPressed: _poller.wake, child: const Text('Retry'))],
          ),
        Expanded(
          child: orders == null
              ? const Center(child: CircularProgressIndicator())
              : RefreshIndicator(
                  onRefresh: _refresh,
                  child: shown.isEmpty
                      ? ListView(children: [
                          SizedBox(
                            height: 420,
                            child: _tab == 0
                                ? const EmptyState(icon: Icons.inbox_outlined, title: 'No orders waiting', message: 'New app orders appear here within 10 seconds.')
                                : const EmptyState(icon: Icons.soup_kitchen_outlined, title: 'Nothing in progress'),
                          ),
                        ])
                      : ListView.separated(
                          padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
                          itemCount: shown.length,
                          separatorBuilder: (_, _) => const SizedBox(height: 12),
                          itemBuilder: (_, i) => Rise(key: ValueKey(shown[i]['id']), index: i, child: OrderCard(order: shown[i], api: widget.api, onDone: _poller.wake)),
                        ),
                ),
        ),
      ]),
      bottomNavigationBar: NavigationBar(
        selectedIndex: _tab,
        onDestinationSelected: (i) => setState(() => _tab = i),
        destinations: [
          NavigationDestination(
            icon: Badge(isLabelVisible: incoming.isNotEmpty, label: Text('${incoming.length}'), child: const Icon(Icons.inbox_outlined)),
            label: 'Incoming',
          ),
          NavigationDestination(
            icon: Badge(isLabelVisible: active.isNotEmpty, label: Text('${active.length}'), child: const Icon(Icons.soup_kitchen_outlined)),
            label: 'In progress',
          ),
        ],
      ),
    );
  }
}

class OrderCard extends StatefulWidget {
  const OrderCard({super.key, required this.order, required this.api, required this.onDone});

  final Map<String, dynamic> order;
  final ApiClient api;
  final Future<void> Function() onDone;

  @override
  State<OrderCard> createState() => _OrderCardState();
}

class _OrderCardState extends State<OrderCard> {
  late final _received = TextEditingController(text: '${widget.order['payment']?['amount'] ?? widget.order['total']}');
  bool _busy = false;

  Map<String, dynamic> get o => widget.order;

  Future<void> _act(String path, String done, {Map<String, dynamic>? body}) async {
    setState(() => _busy = true);
    final ok = await attempt(context, () => widget.api.post('manager/orders/${o['id']}/$path', body));
    if (ok != null && mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(done)));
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
    if (await _confirm('Approve ${money(amount)}?', 'TrxID ${p['trx_id']} to SIM ${p['sim_number']}. Approve only if the SIM\'s SMS shows this TrxID and amount.', 'Approve')) {
      await _act('approve-trxid', 'Payment approved; order #${o['id']} sent to the kitchen', body: {'received_amount': _received.text.trim()});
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
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text('#${o['id']}${o['label'] != null ? ' · ${o['label']}' : ''}', style: t.textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700)),
                Text([(o['mode'] as String? ?? '').replaceAll('_', ' '), if (mins != null) '$mins min ago'].join(' · '),
                    style: t.textTheme.bodySmall?.copyWith(color: t.colorScheme.onSurfaceVariant)),
              ]),
            ),
            Column(crossAxisAlignment: CrossAxisAlignment.end, children: [
              Text(money(asDouble(o['total'])), style: t.textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700)),
              const SizedBox(height: 4),
              Chip(label: Text(method.toUpperCase()), visualDensity: VisualDensity.compact, padding: EdgeInsets.zero),
            ]),
          ]),
          const SizedBox(height: 8),
          for (final i in items) Text('${i['qty']} × ${i['name']}'),
          if (!_incoming.contains(status)) ...[
            const SizedBox(height: 8),
            Text(status.replaceAll('_', ' '), style: TextStyle(color: t.colorScheme.primary, fontWeight: FontWeight.w600)),
          ],
          if (status == 'pending_payment') _note(context, 'Waiting for the customer to pay.'),
          if (status == 'pending_approval' && !mfs) ...[
            const SizedBox(height: 12),
            Row(children: [
              Expanded(child: OutlinedButton(onPressed: _busy ? null : _reject, child: const Text('Reject'))),
              const SizedBox(width: 12),
              Expanded(child: FilledButton(onPressed: _busy ? null : () => _act('accept', 'Order #${o['id']} accepted; KOT sent'), child: const Text('Accept COD'))),
            ]),
          ],
          if (status == 'pending_approval' && mfs && p?['trx_id'] == null) _note(context, 'Waiting for the customer\'s TrxID.'),
          if (status == 'pending_approval' && mfs && p?['trx_id'] != null) ...[
            const SizedBox(height: 12),
            Container(
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(color: t.colorScheme.secondaryContainer.withValues(alpha: .5), borderRadius: BorderRadius.circular(14)),
              child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                _kv(context, 'TrxID', '${p!['trx_id']}', mono: true),
                _kv(context, 'Sender ends', '…${p['sender_last4']}', mono: true),
                _kv(context, 'Sent to SIM', '${p['sim_number']}', mono: true),
                if (p['status'] == 'auto_matched')
                  Padding(
                    padding: const EdgeInsets.only(top: 6),
                    child: Row(children: [
                      Icon(Icons.verified, size: 18, color: t.colorScheme.primary),
                      const SizedBox(width: 6),
                      const Expanded(child: Text('SMS on the SIM matched this TrxID')),
                    ]),
                  ),
                const SizedBox(height: 12),
                TextField(
                  controller: _received,
                  keyboardType: const TextInputType.numberWithOptions(decimal: true),
                  decoration: const InputDecoration(labelText: 'Amount received', prefixText: '৳ '),
                ),
                const SizedBox(height: 12),
                Row(children: [
                  Expanded(child: OutlinedButton(onPressed: _busy ? null : _reject, child: const Text('Reject'))),
                  const SizedBox(width: 12),
                  Expanded(child: FilledButton(onPressed: _busy ? null : _approve, child: const Text('Approve'))),
                ]),
              ]),
            ),
          ],
        ]),
      ),
    );
  }

  Widget _note(BuildContext context, String text) =>
      Padding(padding: const EdgeInsets.only(top: 8), child: Text(text, style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant)));

  Widget _kv(BuildContext context, String k, String v, {bool mono = false}) => Padding(
        padding: const EdgeInsets.symmetric(vertical: 2),
        child: Row(children: [
          Expanded(child: Text(k, style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant))),
          Text(v, style: TextStyle(fontWeight: FontWeight.w600, fontFamily: mono ? 'monospace' : null)),
        ]),
      );
}
