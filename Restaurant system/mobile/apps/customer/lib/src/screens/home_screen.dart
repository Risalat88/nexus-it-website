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
  Manifest? _manifest;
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
      _loadManifest();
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

  bool get _paused => _manifest?.orderingPaused ?? false;

  Future<void> _loadManifest() async {
    final m = await attempt(context, CustomerScope.of(context).manifest.load);
    if (m != null && mounted) setState(() => _manifest = m);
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
      body: Column(children: [
        if (_paused) pausedBanner,
        Expanded(
          child: _plans
              ? MealPlansTab(menu: _menu, me: _me, onChanged: _loadMe, paused: _paused)
              : RefreshIndicator(onRefresh: () => Future.wait([_loadMenu(), _loadMe(), _loadManifest()]), child: _orderNow(scope.basket)),
        ),
      ]),
      bottomNavigationBar: _plans
          ? null
          : ListenableBuilder(
              listenable: scope.basket,
              builder: (context, _) {
                final s = Theme.of(context).colorScheme;
                final text = Theme.of(context).textTheme;
                return AnimatedSwitcher(
                  duration: const Duration(milliseconds: 420),
                  switchInCurve: Curves.easeOutBack,
                  transitionBuilder: (c, a) => SlideTransition(position: Tween(begin: const Offset(0, 1.2), end: Offset.zero).animate(a), child: c),
                  child: scope.basket.count == 0
                      ? const SizedBox.shrink(key: ValueKey('empty'))
                      : SafeArea(
                          key: const ValueKey('bar'),
                          child: Padding(
                            padding: const EdgeInsets.fromLTRB(16, 4, 16, 12),
                            child: Material(
                              color: s.onSurface,
                              shape: const StadiumBorder(),
                              elevation: 8,
                              shadowColor: Colors.black45,
                              child: InkWell(
                                customBorder: const StadiumBorder(),
                                onTap: () => Navigator.push(context, MaterialPageRoute<void>(builder: (_) => const CheckoutScreen())),
                                child: Padding(
                                  padding: const EdgeInsets.fromLTRB(8, 8, 22, 8),
                                  child: Row(children: [
                                    _Bump(scope.basket.count),
                                    const SizedBox(width: 12),
                                    Text('Checkout', style: text.titleMedium?.copyWith(color: s.surface)),
                                    const Spacer(),
                                    Text(money(scope.basket.subtotal), style: text.titleLarge?.copyWith(color: s.surface)),
                                  ]),
                                ),
                              ),
                            ),
                          ),
                        ),
                );
              },
            ),
    );
  }

  Widget _orderNow(Basket basket) {
    final brands = {for (final i in _menu) i['brand'] as String};
    final shown = _menu.where((i) => _brand == null || i['brand'] == _brand).toList();
    final piggyback = _me?['piggyback'] as Map<String, dynamic>?;
    final lunches = _me?['lunch_orders_this_week'] as int? ?? 0;
    final hasActivePlan = (_me?['subscriptions'] as List? ?? []).any((s) => s['status'] == 'active');

    final t = Theme.of(context);
    final cooking = _menu.where((i) => i['sold_out'] != true).length;
    return ListView(padding: const EdgeInsets.fromLTRB(16, 4, 16, 24), children: [
      Rise(
        child: Padding(
          padding: const EdgeInsets.only(bottom: 16),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('What are you\nhungry for?', style: t.textTheme.displaySmall),
            if (cooking > 0) ...[
              const SizedBox(height: 8),
              Row(children: [
                Container(width: 8, height: 8, decoration: BoxDecoration(color: t.colorScheme.primary, shape: BoxShape.circle)),
                const SizedBox(width: 8),
                Text('$cooking dishes cooking today', style: t.textTheme.bodyMedium?.copyWith(color: t.colorScheme.onSurfaceVariant)),
              ]),
            ],
          ]),
        ),
      ),
      if (piggyback != null)
        ListenableBuilder(
          listenable: basket,
          builder: (context, _) => _Banner(
            color: Theme.of(context).colorScheme.primaryContainer,
            text: 'Add extras to your ${dayLabel(piggyback['date'] as String)} meal-plan delivery: free delivery until ${timeLabel(piggyback['free_until'] as String)}.',
            action: basket.piggybackCalendarId == null ? 'Attach my basket' : 'Attached ✓',
            onAction: () => basket.setPiggyback(basket.piggybackCalendarId == null ? piggyback['subscription_calendar_id'] as int : null),
          ),
        ),
      if (lunches >= 3 && !hasActivePlan)
        _Banner(
          color: nexisTurmeric.withValues(alpha: .25),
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
      ...riseAll([for (final item in shown) _MenuCard(key: ValueKey(item['menu_item_id']), item: item, basket: basket, onAdd: _paused ? null : () => _add(item, basket))]),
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
  const _MenuCard({super.key, required this.item, required this.basket, required this.onAdd});

  final Map<String, dynamic> item;
  final Basket basket;
  final VoidCallback? onAdd;

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context);
    final s = t.colorScheme;
    final name = item['name'] as String;
    final soldOut = item['sold_out'] == true;
    final left = item['remaining_qty'] as int;
    final badge = soldOut ? 'Sold out' : left <= 5 ? 'Only $left left' : null;
    final kcal = item['kcal'];
    final combo = (item['combo_groups'] as List).isNotEmpty;
    final key = '${item['menu_item_id']}';
    return Container(
      padding: const EdgeInsets.symmetric(vertical: 16),
      decoration: BoxDecoration(border: Border(bottom: BorderSide(color: s.outlineVariant))),
      child: Row(children: [
        Expanded(
          child: Opacity(
            opacity: soldOut ? .45 : 1,
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(name, style: t.textTheme.titleLarge),
              const SizedBox(height: 4),
              Text([item['brand'], if (kcal != null) '$kcal kcal · ${item['protein_g'] ?? 0} g protein'].join(' · '),
                  style: t.textTheme.bodyMedium?.copyWith(color: s.onSurfaceVariant)),
              if (badge != null) Padding(padding: const EdgeInsets.only(top: 4), child: Text(badge, style: t.textTheme.labelLarge?.copyWith(color: soldOut ? s.onSurfaceVariant : s.primary))),
            ]),
          ),
        ),
        const SizedBox(width: 12),
        Column(crossAxisAlignment: CrossAxisAlignment.end, children: [
          Opacity(opacity: soldOut ? .45 : 1, child: Text(money(asDouble(item['price'])), style: t.textTheme.titleLarge)),
          const SizedBox(height: 8),
          if (combo)
            OutlinedButton(
              style: OutlinedButton.styleFrom(minimumSize: const Size(64, 40), padding: const EdgeInsets.symmetric(horizontal: 18)),
              onPressed: soldOut ? null : onAdd,
              child: const Text('Build'),
            )
          else
            ListenableBuilder(
              listenable: basket,
              builder: (context, _) {
                final qty = basket.lines.where((l) => l.key == key).fold(0, (n, l) => n + l.qty);
                return AnimatedSwitcher(
                  duration: const Duration(milliseconds: 320),
                  transitionBuilder: (c, a) => ScaleTransition(scale: CurvedAnimation(parent: a, curve: Curves.easeOutBack), child: FadeTransition(opacity: a, child: c)),
                  child: qty == 0
                      ? IconButton.filled(key: const ValueKey('add'), tooltip: 'Add $name', onPressed: soldOut ? null : onAdd, icon: const Icon(Icons.add))
                      : _Stepper(key: const ValueKey('stepper'), name: name, qty: qty, onLess: () => basket.change(key, -1), onMore: qty >= left ? null : onAdd),
                );
              },
            ),
        ]),
      ]),
    );
  }
}

class _Stepper extends StatelessWidget {
  const _Stepper({super.key, required this.name, required this.qty, required this.onLess, required this.onMore});

  final String name;
  final int qty;
  final VoidCallback onLess;
  final VoidCallback? onMore;

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    return DecoratedBox(
      decoration: ShapeDecoration(color: s.onSurface, shape: const StadiumBorder()),
      child: Row(mainAxisSize: MainAxisSize.min, children: [
        IconButton(tooltip: 'One less $name', color: s.surface, onPressed: onLess, icon: const Icon(Icons.remove)),
        AnimatedSwitcher(
          duration: const Duration(milliseconds: 220),
          transitionBuilder: (c, a) => SlideTransition(position: Tween(begin: const Offset(0, .6), end: Offset.zero).animate(a), child: FadeTransition(opacity: a, child: c)),
          child: Text('$qty', key: ValueKey(qty), style: Theme.of(context).textTheme.titleMedium?.copyWith(color: s.surface)),
        ),
        IconButton(tooltip: 'One more $name', color: s.surface, disabledColor: s.surface.withValues(alpha: .4), onPressed: onMore, icon: const Icon(Icons.add)),
      ]),
    );
  }
}

/// Count bubble that springs each time the number changes.
class _Bump extends StatelessWidget {
  const _Bump(this.count);

  final int count;

  @override
  Widget build(BuildContext context) {
    final s = Theme.of(context).colorScheme;
    return AnimatedSwitcher(
      duration: const Duration(milliseconds: 380),
      transitionBuilder: (c, a) => ScaleTransition(scale: CurvedAnimation(parent: a, curve: Curves.elasticOut), child: c),
      child: Container(
        key: ValueKey(count),
        constraints: const BoxConstraints(minWidth: 40),
        height: 40,
        alignment: Alignment.center,
        padding: const EdgeInsets.symmetric(horizontal: 8),
        decoration: ShapeDecoration(color: s.primary, shape: const StadiumBorder()),
        child: Text('$count', style: Theme.of(context).textTheme.titleMedium?.copyWith(color: s.onPrimary)),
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
