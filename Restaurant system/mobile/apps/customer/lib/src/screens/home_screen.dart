import 'package:flutter/material.dart';
import 'package:nexis_core/nexis_core.dart';

import '../common.dart';
import '../customer_scope.dart';
import 'addresses_screen.dart';
import 'checkout_screen.dart';
import 'combo_builder_sheet.dart';
import 'meal_plans_tab.dart';

class HomeScreen extends StatefulWidget {
  const HomeScreen({super.key});

  @override
  State<HomeScreen> createState() => _HomeScreenState();
}

class _HomeScreenState extends State<HomeScreen> {
  bool _plans = false;
  List<Map<String, dynamic>> _menu = [];
  Map<String, dynamic>? _me;
  String? _brand;
  bool _loading = true;
  // Quotas change as others order: refresh so badges count down and flip to Sold Out.
  late final _poller = Poller(_loadMenu, min: const Duration(seconds: 15), max: const Duration(seconds: 20));

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      _poller.start();
      _loadMe();
    });
  }

  @override
  void dispose() {
    _poller.stop();
    super.dispose();
  }

  Future<void> _loadMenu() async {
    final res = await CustomerScope.of(context).api.get('menu/availability');
    if (mounted) {
      setState(() {
        _menu = (res['items'] as List).cast<Map<String, dynamic>>();
        _loading = false;
      });
    }
  }

  Future<void> _loadMe() async {
    final res = await attempt(context, () => CustomerScope.of(context).api.get('me'));
    if (res != null && mounted) setState(() => _me = res);
  }

  @override
  Widget build(BuildContext context) {
    final scope = CustomerScope.of(context);
    return Scaffold(
      appBar: AppBar(
        title: SegmentedButton<bool>(
          segments: const [ButtonSegment(value: false, label: Text('Order Now')), ButtonSegment(value: true, label: Text('Meal Plans'))],
          selected: {_plans},
          showSelectedIcon: false,
          onSelectionChanged: (s) => setState(() => _plans = s.first),
        ),
        actions: [
          PopupMenuButton<String>(
            onSelected: (v) => v == 'addresses'
                ? Navigator.push(context, MaterialPageRoute<void>(builder: (_) => const AddressesScreen()))
                : scope.session.signOut(),
            itemBuilder: (_) => const [PopupMenuItem(value: 'addresses', child: Text('Saved addresses')), PopupMenuItem(value: 'out', child: Text('Sign out'))],
          ),
        ],
      ),
      body: _plans
          ? MealPlansTab(menu: _menu, me: _me, onChanged: _loadMe)
          : RefreshIndicator(onRefresh: () => Future.wait([_loadMenu(), _loadMe()]), child: _orderNow(scope.basket)),
      bottomNavigationBar: _plans
          ? null
          : ListenableBuilder(
              listenable: scope.basket,
              builder: (context, _) => scope.basket.count == 0
                  ? const SizedBox.shrink()
                  : SafeArea(
                      child: Padding(
                        padding: const EdgeInsets.all(12),
                        child: FilledButton(
                          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
                          onPressed: () => Navigator.push(context, MaterialPageRoute<void>(builder: (_) => const CheckoutScreen())),
                          child: Text('${scope.basket.count} in basket · ${money(scope.basket.subtotal)}'),
                        ),
                      ),
                    ),
            ),
    );
  }

  Widget _orderNow(Basket basket) {
    final brands = {for (final i in _menu) i['brand'] as String};
    final shown = _menu.where((i) => _brand == null || i['brand'] == _brand).toList();
    final piggyback = _me?['piggyback'] as Map<String, dynamic>?;
    final lunches = _me?['lunch_orders_this_week'] as int? ?? 0;
    final hasActivePlan = (_me?['subscriptions'] as List? ?? []).any((s) => s['status'] == 'active');

    return ListView(padding: const EdgeInsets.all(12), children: [
      if (piggyback != null)
        ListenableBuilder(
          listenable: basket,
          builder: (context, _) => _Banner(
            color: Colors.green.shade50,
            text: 'Add extras to your ${dayLabel(piggyback['date'] as String)} meal-plan delivery: free delivery until ${timeLabel(piggyback['free_until'] as String)}.',
            action: basket.piggybackCalendarId == null ? 'Attach my basket' : 'Attached ✓',
            onAction: () => basket.setPiggyback(basket.piggybackCalendarId == null ? piggyback['subscription_calendar_id'] as int : null),
          ),
        ),
      if (lunches >= 3 && !hasActivePlan)
        _Banner(
          color: Colors.amber.shade50,
          text: 'You ordered lunch $lunches times this week. A 30-day plan saves about ${(asDouble((_me!['plan_discounts'] as Map)['30']) * 100).round()}%.',
          action: 'See plans',
          onAction: () => setState(() => _plans = true),
        ),
      SizedBox(
        height: 48,
        child: ListView(scrollDirection: Axis.horizontal, children: [
          for (final b in [null, ...brands])
            Padding(
              padding: const EdgeInsets.only(right: 8),
              child: ChoiceChip(label: Text(b ?? 'All'), selected: _brand == b, onSelected: (_) => setState(() => _brand = b)),
            ),
        ]),
      ),
      if (_loading) const Padding(padding: EdgeInsets.all(32), child: Center(child: CircularProgressIndicator())),
      if (!_loading && shown.isEmpty) const EmptyState(icon: Icons.restaurant_menu, title: 'Nothing on the menu right now', message: 'Check back soon — the menu refreshes on its own.'),
      for (final item in shown) _MenuCard(item: item, onAdd: () => _add(item, basket)),
    ]);
  }

  Future<void> _add(Map<String, dynamic> item, Basket basket) async {
    final groups = item['combo_groups'] as List;
    if (groups.isEmpty) {
      basket.add(BasketLine(key: '${item['menu_item_id']}', menuItemId: item['menu_item_id'] as int, name: item['name'] as String, brand: item['brand'] as String, unit: asDouble(item['price'])));
    } else {
      final line = await showModalBottomSheet<BasketLine>(context: context, isScrollControlled: true, showDragHandle: true, builder: (_) => ComboBuilderSheet(item: item));
      if (line != null) basket.add(line);
    }
  }
}

class _MenuCard extends StatelessWidget {
  const _MenuCard({required this.item, required this.onAdd});

  final Map<String, dynamic> item;
  final VoidCallback onAdd;

  @override
  Widget build(BuildContext context) {
    final soldOut = item['sold_out'] == true;
    final left = item['remaining_qty'] as int;
    final badge = soldOut ? 'Sold Out' : left <= 5 ? 'Only $left left' : null;
    final kcal = item['kcal'];
    return Card(
      child: ListTile(
        contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
        title: Text(item['name'] as String, style: const TextStyle(fontWeight: FontWeight.w600)),
        subtitle: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(item['brand'] as String),
          Text([money(asDouble(item['price'])), if (kcal != null) '$kcal kcal · ${item['protein_g'] ?? 0} g protein'].join(' · ')),
          if (badge != null)
            Container(
              margin: const EdgeInsets.only(top: 4),
              padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
              decoration: BoxDecoration(color: soldOut ? Colors.grey.shade300 : Colors.amber.shade100, borderRadius: BorderRadius.circular(4)),
              child: Text(badge, style: TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: soldOut ? Colors.grey.shade700 : Colors.amber.shade900)),
            ),
        ]),
        trailing: FilledButton(onPressed: soldOut ? null : onAdd, child: Text((item['combo_groups'] as List).isEmpty ? 'Add' : 'Build')),
      ),
    );
  }
}

class _Banner extends StatelessWidget {
  const _Banner({required this.color, required this.text, required this.action, required this.onAction});

  final Color color;
  final String text;
  final String action;
  final VoidCallback onAction;

  @override
  Widget build(BuildContext context) => Card(
        color: color,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 12, 8, 4),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(text),
            Align(alignment: Alignment.centerRight, child: TextButton(onPressed: onAction, child: Text(action))),
          ]),
        ),
      );
}
