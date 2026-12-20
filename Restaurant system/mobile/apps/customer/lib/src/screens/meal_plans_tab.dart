import 'package:flutter/material.dart';

import '../common.dart';
import '../customer_scope.dart';
import 'plan_calendar_screen.dart';

class MealPlansTab extends StatefulWidget {
  const MealPlansTab({super.key, required this.menu, required this.me, required this.onChanged, this.paused = false});

  final List<Map<String, dynamic>> menu;
  final Map<String, dynamic>? me;
  final VoidCallback onChanged;
  final bool paused;

  @override
  State<MealPlansTab> createState() => _MealPlansTabState();
}

class _MealPlansTabState extends State<MealPlansTab> {
  int _days = 30;
  final List<int> _picks = [];
  DateTime _start = DateTime.now().add(const Duration(days: 2));
  bool _busy = false;

  double _discount(int days) => asDouble((widget.me?['plan_discounts'] as Map?)?['$days']);

  Map<String, dynamic> _item(int id) => widget.menu.firstWhere((i) => i['menu_item_id'] == id);

  /// Single dishes of the first pick's brand: a plan is delivered by one brand.
  List<Map<String, dynamic>> get _dishes {
    final brand = _picks.isEmpty ? null : _item(_picks.first)['virtual_brand_id'];
    return widget.menu.where((i) => (i['combo_groups'] as List).isEmpty && (brand == null || i['virtual_brand_id'] == brand)).toList();
  }

  ({double full, double total}) get _price {
    final prices = _picks.map((id) => asDouble(_item(id)['price'])).toList();
    final full = List.generate(_days, (d) => prices[d % prices.length]).fold(0.0, (a, b) => a + b);
    return (full: full, total: (full * (1 - _discount(_days)) * 100).round() / 100);
  }

  Future<void> _create() async {
    setState(() => _busy = true);
    final api = CustomerScope.of(context).api;
    final res = await attempt(context, () => api.post('subscriptions', {'menu_item_ids': _picks, 'plan_days': _days, 'plan_type': 'lunch', 'start_date': ymd(_start)}));
    if (!mounted) return;
    setState(() => _busy = false);
    if (res == null) return;
    widget.onChanged();
    await Navigator.push(context, MaterialPageRoute<void>(builder: (_) => PlanCalendarScreen(subscriptionId: res['subscription_id'] as int)));
  }

  @override
  Widget build(BuildContext context) {
    final subs = (widget.me?['subscriptions'] as List? ?? []).cast<Map<String, dynamic>>();
    final text = Theme.of(context).textTheme;
    return ListView(padding: const EdgeInsets.all(16), children: [
      for (final s in subs)
        Card(
          child: ListTile(
            title: Text('${s['plan_days']}-day plan'),
            subtitle: Text('until ${dayLabel(s['end_date'] as String)}'),
            trailing: Text(s['status'] == 'active' ? 'Active' : 'Awaiting payment',
                style: TextStyle(color: s['status'] == 'active' ? Colors.green.shade700 : Colors.amber.shade900, fontWeight: FontWeight.w600)),
            onTap: () => Navigator.push(context, MaterialPageRoute<void>(builder: (_) => PlanCalendarScreen(subscriptionId: s['id'] as int))),
          ),
        ),
      const SizedBox(height: 8),
      Text('New meal plan', style: text.titleLarge),
      const SizedBox(height: 12),
      SegmentedButton<int>(
        segments: [
          for (final d in [15, 20, 30]) ButtonSegment(value: d, label: Text('$d days\nsave ${(_discount(d) * 100).round()}%', textAlign: TextAlign.center)),
        ],
        selected: {_days},
        showSelectedIcon: false,
        onSelectionChanged: (s) => setState(() => _days = s.first),
      ),
      const SizedBox(height: 16),
      Text('Rotation (dishes take turns, up to 7, one brand)', style: text.titleSmall),
      const SizedBox(height: 8),
      Wrap(spacing: 8, runSpacing: 8, children: [
        for (final i in _dishes)
          FilterChip(
            label: Text('${i['name']} · ${money(asDouble(i['price']))}'),
            selected: _picks.contains(i['menu_item_id']),
            onSelected: (on) => setState(() => on ? (_picks.length < 7 ? _picks.add(i['menu_item_id'] as int) : null) : _picks.remove(i['menu_item_id'])),
          ),
      ]),
      const SizedBox(height: 16),
      ListTile(
        contentPadding: EdgeInsets.zero,
        title: const Text('Start date'),
        subtitle: Text(dayLabel(ymd(_start))),
        trailing: const Icon(Icons.calendar_month),
        onTap: () async {
          final now = DateTime.now();
          final picked = await showDatePicker(context: context, initialDate: _start, firstDate: now.add(const Duration(days: 1)), lastDate: now.add(const Duration(days: 60)));
          if (picked != null) setState(() => _start = picked);
        },
      ),
      if (_picks.isNotEmpty)
        Row(children: [
          Text(money(_price.full), style: text.bodyMedium?.copyWith(decoration: TextDecoration.lineThrough, color: Colors.grey)),
          const SizedBox(width: 8),
          Text(money(_price.total), style: text.titleLarge),
        ]),
      const SizedBox(height: 12),
      FilledButton(onPressed: _picks.isEmpty || _busy || widget.paused ? null : _create, child: const Text('Create plan')),
    ]);
  }
}
