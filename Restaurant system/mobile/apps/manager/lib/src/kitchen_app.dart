import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:mobile_scanner/mobile_scanner.dart';
import 'package:nexis_core/nexis_core.dart';

import 'desk_data.dart';
import 'ops_widgets.dart';

/// Kitchen App (mobile-only setups): prep board by station, batch counters with stock alarms, and rider handover.
class KitchenApp extends StatelessWidget {
  const KitchenApp({super.key, required this.api, required this.session});

  final ApiClient api;
  final SessionController session;

  @override
  Widget build(BuildContext context) => MaterialApp(
    title: 'Nexis Kitchen',
    theme: nexisTheme(Brightness.light),
    darkTheme: nexisTheme(Brightness.dark),
    home: RoleGuard(
      session: session,
      allowed: const {AppRole.kitchen, AppRole.manager, AppRole.owner},
      signIn: StaffSignInScreen(api: api, session: session, title: 'Nexis Kitchen'),
      child: KitchenHome(api: api, session: session),
    ),
  );
}

const stations = ['grill', 'wok', 'beverage', 'packing'];

class KitchenHome extends StatefulWidget {
  const KitchenHome({super.key, required this.api, required this.session});

  final ApiClient api;
  final SessionController session;

  @override
  State<KitchenHome> createState() => _KitchenHomeState();
}

class _KitchenHomeState extends State<KitchenHome> with WidgetsBindingObserver {
  late final _desk = DeskData(widget.api);
  int _section = 0;
  String? _station;
  final _seenRed = <int>{};

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _desk
      ..addListener(_alarmChime)
      ..poller.start();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) => state == AppLifecycleState.resumed ? _desk.poller.start() : _desk.poller.stop();

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _desk.dispose();
    super.dispose();
  }

  void _alarmChime() {
    final red = _desk.rows('stock_alarms').where((a) => a['tier'] == 'red' && a['status'] == 'open').map((a) => a['id'] as int).toSet();
    if (red.difference(_seenRed).isNotEmpty) {
      SystemSound.play(SystemSoundType.alert);
      HapticFeedback.heavyImpact();
    }
    _seenRed.addAll(red);
  }

  Future<void> _status(int orderId, String to) async {
    final ok = await attempt(context, () => widget.api.post('kitchen/orders/$orderId/status', {'status': to}));
    if (ok != null) await _desk.sync();
  }

  Future<void> _handover(int orderId, String pin) async {
    final ok = await attempt(context, () => widget.api.post('kitchen/orders/$orderId/handover', {'pin': pin}));
    if (ok != null && mounted) {
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('Order #$orderId handed to the rider')));
      await _desk.sync();
    }
  }

  Future<void> _scan() async {
    final code = await Navigator.of(context).push<String>(MaterialPageRoute(builder: (_) => const _ScanScreen()));
    final m = RegExp(r'^NXPICKUP:(\d+):(\d{4})$').firstMatch(code ?? '');
    if (m == null) {
      if (code != null && mounted) ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('Not a Nexis pickup code')));
      return;
    }
    await _handover(int.parse(m[1]!), m[2]!);
  }

  Future<void> _wastage() async {
    final ingredients = _desk.rows('raw_ingredients')..sort((a, b) => (a['name'] as String).compareTo(b['name'] as String));
    int? id;
    final qty = TextEditingController(), reason = TextEditingController();
    final send = await showDialog<bool>(
      context: context,
      builder: (d) => StatefulBuilder(
        builder: (d, set) => AlertDialog(
          title: const Text('Log wastage'),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              DropdownButtonFormField<int>(
                initialValue: id,
                isExpanded: true,
                decoration: const InputDecoration(labelText: 'Ingredient'),
                items: [for (final i in ingredients) DropdownMenuItem(value: i['id'] as int, child: Text('${i['name']} (${i['unit']})'))],
                onChanged: (v) => set(() => id = v),
              ),
              TextField(
                controller: qty,
                keyboardType: const TextInputType.numberWithOptions(decimal: true),
                decoration: const InputDecoration(labelText: 'Quantity'),
              ),
              Wrap(
                spacing: 6,
                children: [
                  for (final r in const ['Burnt', 'Spilled', 'Spoiled', 'Dropped']) ActionChip(label: Text(r), onPressed: () => set(() => reason.text = r)),
                ],
              ),
              TextField(
                controller: reason,
                decoration: const InputDecoration(labelText: 'Reason'),
              ),
            ],
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(d, false), child: const Text('Cancel')),
            FilledButton(onPressed: () => Navigator.pop(d, true), child: const Text('Log')),
          ],
        ),
      ),
    );
    if (send != true || id == null || asDouble(qty.text) <= 0 || reason.text.trim().isEmpty || !mounted) return;
    final ok = await attempt(
      context,
      () => widget.api.post('kitchen/wastage', {'raw_ingredient_id': id, 'qty': qty.text.trim(), 'reason': reason.text.trim()}),
    );
    if (ok != null && mounted) {
      ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('Wastage logged')));
      await _desk.sync();
    }
  }

  @override
  Widget build(BuildContext context) => ListenableBuilder(
    listenable: _desk,
    builder: (context, _) {
      final orders = _desk.rows('orders');
      final ready = orders.where((o) => o['status'] == 'ready_for_pickup').toList();
      final reds = _desk.rows('stock_alarms').where((a) => a['tier'] == 'red' && a['status'] == 'open').toList();
      return Scaffold(
        appBar: AppBar(
          title: const Text('Nexis Kitchen'),
          actions: [
            IconButton(tooltip: 'Log wastage', icon: const Icon(Icons.delete_sweep_outlined), onPressed: _wastage),
            IconButton(tooltip: 'Sign out', icon: const Icon(Icons.logout), onPressed: widget.session.signOut),
          ],
        ),
        body: Column(
          children: [
            if (_desk.offline) const AlarmBanner(level: AlarmLevel.amber, message: 'No connection. Showing the last board we loaded.'),
            for (final a in reds)
              AlarmBanner(
                level: AlarmLevel.red,
                message: a['dish'] != null ? '${a['dish']} is nearly finished' : '${a['ingredient']} nearly finished: ${a['current_qty']} ${a['unit']} left',
                action: 'Seen',
                onAction: () async {
                  await attempt(context, () => widget.api.post('desk/alarms/${a['id']}/ack'));
                  await _desk.sync();
                },
              ),
            Expanded(
              child: !_desk.loaded
                  ? const Center(child: CircularProgressIndicator())
                  : IndexedStack(
                      index: _section,
                      children: [
                        for (final (i, tab) in [_board(orders), _batches(), _handoverList(ready)].indexed) TickerMode(enabled: i == _section, child: tab),
                      ],
                    ),
            ),
          ],
        ),
        bottomNavigationBar: NavigationBar(
          selectedIndex: _section,
          onDestinationSelected: (i) => setState(() => _section = i),
          destinations: [
            const NavigationDestination(icon: Icon(Icons.soup_kitchen_outlined), label: 'Prep'),
            const NavigationDestination(icon: Icon(Icons.stacked_bar_chart), label: 'Batches'),
            NavigationDestination(
              icon: Badge(isLabelVisible: ready.isNotEmpty, label: Text('${ready.length}'), child: const Icon(Icons.delivery_dining_outlined)),
              label: 'Handover',
            ),
          ],
        ),
      );
    },
  );

  Widget _board(List<Map<String, dynamic>> orders) {
    final stationOf = {for (final m in _desk.rows('menu_items')) m['id']: m['station']};
    final cooking = [
      for (final o in orders.where((o) => o['status'] == 'accepted' || o['status'] == 'preparing'))
        (o, (o['items'] as List).cast<Map<String, dynamic>>().where((i) => _station == null || stationOf[i['menu_item_id']] == _station).toList()),
    ].where((e) => e.$2.isNotEmpty).toList()..sort((a, b) => '${a.$1['accepted_at']}'.compareTo('${b.$1['accepted_at']}'));
    return Column(
      children: [
        SingleChildScrollView(
          scrollDirection: Axis.horizontal,
          padding: const EdgeInsets.fromLTRB(12, 8, 12, 4),
          child: Row(
            children: [
              for (final s in [null, ...stations])
                Padding(
                  padding: const EdgeInsets.only(right: 8),
                  child: ChoiceChip(
                    label: Text(s == null ? 'All' : '${s[0].toUpperCase()}${s.substring(1)}'),
                    selected: _station == s,
                    onSelected: (_) => setState(() => _station = s),
                  ),
                ),
            ],
          ),
        ),
        Expanded(
          child: cooking.isEmpty
              ? const EmptyState(icon: Icons.soup_kitchen_outlined, title: 'Nothing to cook', message: 'Accepted orders appear here within 10 seconds.')
              : Ticking(
                  builder: (context) => ListView.separated(
                    padding: const EdgeInsets.fromLTRB(12, 4, 12, 24),
                    itemCount: cooking.length,
                    separatorBuilder: (_, _) => const SizedBox(height: 8),
                    itemBuilder: (context, i) => _ticket(context, cooking[i].$1, cooking[i].$2),
                  ),
                ),
        ),
      ],
    );
  }

  Widget _ticket(BuildContext context, Map<String, dynamic> o, List<Map<String, dynamic>> items) {
    final since = parseTime(o['accepted_at']) ?? parseTime(o['created_at']);
    final elapsed = since == null ? Duration.zero : DateTime.now().difference(since);
    final level = prepLevel(elapsed);
    final preparing = o['status'] == 'preparing';
    final t = Theme.of(context).textTheme;
    return Card(
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(12),
        side: BorderSide(color: level.color, width: 2),
      ),
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text('KOT #${o['id']}${o['label'] == null ? '' : ' · ${o['label']}'}', style: t.titleMedium?.copyWith(fontWeight: FontWeight.w800)),
                ),
                Semantics(
                  label: 'Waiting ${elapsed.inMinutes} minutes',
                  child: Text(
                    mmss(elapsed),
                    style: t.titleLarge?.copyWith(color: level.color, fontWeight: FontWeight.w800, fontFeatures: const [FontFeature.tabularFigures()]),
                  ),
                ),
              ],
            ),
            for (final i in items) Text('${i['qty']} × ${i['name']}', style: t.titleMedium),
            const SizedBox(height: 8),
            FilledButton(
              style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
              onPressed: () => _status(o['id'] as int, preparing ? 'ready_for_pickup' : 'preparing'),
              child: Text(preparing ? 'Ready for pickup' : 'Start cooking'),
            ),
          ],
        ),
      ),
    );
  }

  Widget _batches() {
    final names = {for (final m in _desk.rows('menu_items')) m['id']: m['name']};
    final quotas = _desk.rows('daily_quotas');
    if (quotas.isEmpty) {
      return const EmptyState(
        icon: Icons.stacked_bar_chart,
        title: 'No batch published today',
        message: 'The manager publishes today\'s quotas from the Stock tab.',
      );
    }
    return ListView(
      padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
      children: [
        for (final q in quotas)
          Card(
            child: ListTile(
              title: Text('${names[q['menu_item_id']] ?? 'Dish #${q['menu_item_id']}'}'),
              subtitle: Text('Plans ${q['subscription_reserved_qty']} · in checkout ${q['soft_locked_qty']}'),
              trailing: Column(
                mainAxisAlignment: MainAxisAlignment.center,
                crossAxisAlignment: CrossAxisAlignment.end,
                children: [
                  Text('${q['on_demand_qty']}', style: Theme.of(context).textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.w800)),
                  Text('left of ${q['total_qty']}', style: Theme.of(context).textTheme.bodySmall),
                ],
              ),
            ),
          ),
      ],
    );
  }

  Widget _handoverList(List<Map<String, dynamic>> ready) => ListView(
    padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
    children: [
      FilledButton.icon(
        style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
        onPressed: _scan,
        icon: const Icon(Icons.qr_code_scanner),
        label: const Text('Scan rider\'s pickup QR'),
      ),
      const SizedBox(height: 12),
      if (ready.isEmpty) const EmptyState(icon: Icons.delivery_dining_outlined, title: 'Nothing ready for pickup'),
      for (final o in ready) _PinTile(order: o, onSubmit: (pin) => _handover(o['id'] as int, pin)),
    ],
  );
}

class _PinTile extends StatefulWidget {
  const _PinTile({required this.order, required this.onSubmit});

  final Map<String, dynamic> order;
  final Future<void> Function(String pin) onSubmit;

  @override
  State<_PinTile> createState() => _PinTileState();
}

class _PinTileState extends State<_PinTile> {
  final _pin = TextEditingController();

  @override
  Widget build(BuildContext context) => Card(
    child: Padding(
      padding: const EdgeInsets.all(12),
      child: Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('#${widget.order['id']}', style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w800)),
                Text((widget.order['items'] as List).map((i) => '${i['qty']}× ${i['name']}').join(', '), maxLines: 2, overflow: TextOverflow.ellipsis),
              ],
            ),
          ),
          SizedBox(
            width: 96,
            child: TextField(
              controller: _pin,
              keyboardType: TextInputType.number,
              maxLength: 4,
              inputFormatters: [FilteringTextInputFormatter.digitsOnly],
              decoration: InputDecoration(labelText: 'PIN', counterText: '', semanticCounterText: 'Pickup PIN for order ${widget.order['id']}'),
              onSubmitted: (v) => v.length == 4 ? widget.onSubmit(v) : null,
            ),
          ),
          IconButton.filled(
            tooltip: 'Hand over order ${widget.order['id']}',
            onPressed: () => _pin.text.length == 4 ? widget.onSubmit(_pin.text) : null,
            icon: const Icon(Icons.check),
          ),
        ],
      ),
    ),
  );
}

class _ScanScreen extends StatefulWidget {
  const _ScanScreen();

  @override
  State<_ScanScreen> createState() => _ScanScreenState();
}

class _ScanScreenState extends State<_ScanScreen> {
  bool _done = false;

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('Scan pickup QR')),
    body: MobileScanner(
      onDetect: (capture) {
        final code = capture.barcodes.firstOrNull?.rawValue;
        if (_done || code == null) return;
        _done = true;
        Navigator.pop(context, code);
      },
    ),
  );
}
