import 'package:flutter/material.dart';
import 'package:nexis_core/nexis_core.dart';

import '../rider_app.dart';

const _tiers = ['silver', 'gold', 'elite'];

/// Points balance, tier multiplier ladder and today's menu priced in points; redeeming sends a ৳0 order to the kitchen.
class WalletTab extends StatefulWidget {
  const WalletTab({super.key, required this.me, required this.onRedeemed});

  final Map<String, dynamic> me;
  final Future<void> Function() onRedeemed;

  @override
  State<WalletTab> createState() => _WalletTabState();
}

class _WalletTabState extends State<WalletTab> {
  List<Map<String, dynamic>> _menu = [];
  int? _redeeming;
  // Same refresh as the storefront so Sold Out shows up here too.
  late final _poller = Poller(_load, min: const Duration(seconds: 15), max: const Duration(seconds: 20));

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _poller.start());
  }

  @override
  void dispose() {
    _poller.stop();
    super.dispose();
  }

  Future<void> _load() async {
    final res = await RiderScope.of(context).api.get('menu/availability');
    // Combos need picks the redeem endpoint does not take, so only single dishes are redeemable.
    if (mounted) setState(() => _menu = (res['items'] as List).cast<Map<String, dynamic>>().where((i) => (i['combo_groups'] as List).isEmpty).toList());
  }

  int _cost(Map<String, dynamic> item) => (asDouble(item['price']) * asDouble(widget.me['points_per_taka'])).ceil();

  Future<void> _redeem(Map<String, dynamic> item) async {
    final id = item['menu_item_id'] as int;
    setState(() => _redeeming = id);
    final api = RiderScope.of(context).api;
    final res = await attempt(context, () => api.post('rider/rewards/redeem', {'menu_item_id': id}));
    if (!mounted) return;
    setState(() => _redeeming = null);
    if (res == null) return;
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('${item['name']} sent to the kitchen (order #${res['order_id']}). Collect it at the counter.')));
    await Future.wait([widget.onRedeemed(), _poller.wake()]);
  }

  @override
  Widget build(BuildContext context) {
    final me = widget.me;
    final points = me['points_balance'] as int;
    final tier = me['tier'] as String;
    final multipliers = (me['tier_multipliers'] as Map).map((k, v) => MapEntry(k as String, asDouble(v)));
    final text = Theme.of(context).textTheme;
    return ListView(padding: const EdgeInsets.all(12), children: [
      Card(
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('$points meal points', style: text.headlineSmall?.copyWith(fontWeight: FontWeight.bold)),
            const SizedBox(height: 12),
            Text('Tier: ${tier[0].toUpperCase()}${tier.substring(1)} · ${multipliers[tier]}× payouts', style: text.titleMedium),
            const SizedBox(height: 8),
            Semantics(
              label: 'Tier ${_tiers.indexOf(tier) + 1} of ${_tiers.length}',
              child: LinearProgressIndicator(value: (_tiers.indexOf(tier) + 1) / _tiers.length, minHeight: 8, borderRadius: BorderRadius.circular(4)),
            ),
            const SizedBox(height: 6),
            Row(mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
              for (final t in _tiers)
                Text('${t[0].toUpperCase()}${t.substring(1)} ${multipliers[t]}×',
                    style: TextStyle(fontWeight: t == tier ? FontWeight.bold : FontWeight.normal, color: t == tier ? Colors.green.shade800 : null)),
            ]),
          ]),
        ),
      ),
      Padding(padding: const EdgeInsets.fromLTRB(4, 12, 4, 4), child: Text('Redeem a meal', style: text.titleMedium)),
      if (_menu.isEmpty) const EmptyState(icon: Icons.restaurant_menu, title: 'No dishes available right now'),
      for (final item in _menu) _catalogRow(item, points),
    ]);
  }

  Widget _catalogRow(Map<String, dynamic> item, int points) {
    final cost = _cost(item);
    final soldOut = item['sold_out'] == true;
    final short = cost - points;
    final left = item['remaining_qty'] as int;
    return Card(
      child: ListTile(
        title: Text(item['name'] as String),
        subtitle: Text(soldOut ? 'Sold Out' : short > 0 ? '$cost points · need $short more' : left <= 5 ? '$cost points · only $left left' : '$cost points'),
        trailing: FilledButton(
          onPressed: soldOut || short > 0 || _redeeming != null ? null : () => _redeem(item),
          child: Text(_redeeming == item['menu_item_id'] ? '…' : 'Redeem ৳0'),
        ),
      ),
    );
  }
}
