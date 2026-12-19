import 'package:flutter/material.dart';

import '../common.dart';
import '../customer_scope.dart';

/// Skip, pause or swap any day before its cutoff (8 PM the evening before, set by the server).
class PlanCalendarScreen extends StatefulWidget {
  const PlanCalendarScreen({super.key, required this.subscriptionId});

  final int subscriptionId;

  @override
  State<PlanCalendarScreen> createState() => _PlanCalendarScreenState();
}

class _PlanCalendarScreenState extends State<PlanCalendarScreen> {
  Map<String, dynamic>? _data;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final res = await attempt(context, () => CustomerScope.of(context).api.get('subscriptions/${widget.subscriptionId}/calendar'));
    if (res != null && mounted) setState(() => _data = res);
  }

  List<Map<String, dynamic>> get _options => (_data!['swap_options'] as List).cast<Map<String, dynamic>>();

  String _dish(Map<String, dynamic> day) {
    final id = ((day['menu'] as List).firstOrNull as Map?)?['menu_item_id'];
    return _options.where((o) => o['id'] == id).firstOrNull?['name'] as String? ?? '#$id';
  }

  bool _editable(Map<String, dynamic> d) =>
      (d['status'] == 'scheduled' || d['status'] == 'swapped') && DateTime.now().isBefore(DateTime.parse(d['editable_until'] as String));

  Future<void> _change(Map<String, dynamic> day) async {
    final result = await showModalBottomSheet<(String, int?)>(
      context: context,
      showDragHandle: true,
      builder: (context) => SafeArea(
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          ListTile(title: Text('${dayLabel(day['date'] as String)} · ${_dish(day)}', style: const TextStyle(fontWeight: FontWeight.w600))),
          ListTile(leading: const Icon(Icons.skip_next), title: const Text('Skip this day'), onTap: () => Navigator.pop(context, ('skip', null))),
          ListTile(leading: const Icon(Icons.pause), title: const Text('Pause this day'), onTap: () => Navigator.pop(context, ('pause', null))),
          const Divider(),
          const ListTile(title: Text('Swap to')),
          for (final o in _options)
            ListTile(leading: const Icon(Icons.swap_horiz), title: Text(o['name'] as String), onTap: () => Navigator.pop(context, ('swap', o['id'] as int))),
        ]),
      ),
    );
    if (result == null || !mounted) return;
    final api = CustomerScope.of(context).api;
    final date = (day['date'] as String).substring(0, 10);
    final ok = await attempt(context, () => api.patch('subscriptions/${widget.subscriptionId}/calendar/$date', {'action': result.$1, 'menu_item_id': result.$2}));
    if (ok != null) await _load();
  }

  @override
  Widget build(BuildContext context) {
    final data = _data;
    return Scaffold(
      appBar: AppBar(title: Text(data == null ? 'Meal plan' : 'Plan · ends ${dayLabel(data['end_date'] as String)}')),
      body: data == null
          ? const Center(child: CircularProgressIndicator())
          : ListView(padding: const EdgeInsets.all(12), children: [
              if (data['status'] == 'pending')
                Card(color: Colors.amber.shade50, child: const Padding(padding: EdgeInsets.all(12), child: Text('Awaiting payment. The plan starts once payment is confirmed.'))),
              const Padding(
                padding: EdgeInsets.symmetric(vertical: 8),
                child: Text('Changes close at 8 PM the evening before. Skipped or paused days move to the end of the plan.'),
              ),
              GridView.count(
                crossAxisCount: 5,
                shrinkWrap: true,
                physics: const NeverScrollableScrollPhysics(),
                mainAxisSpacing: 6,
                crossAxisSpacing: 6,
                children: [for (final d in (data['days'] as List).cast<Map<String, dynamic>>()) _DayTile(day: d, dish: _dish(d), onTap: _editable(d) ? () => _change(d) : null)],
              ),
            ]),
    );
  }
}

class _DayTile extends StatelessWidget {
  const _DayTile({required this.day, required this.dish, required this.onTap});

  final Map<String, dynamic> day;
  final String dish;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final status = day['status'] as String;
    final off = status == 'skipped' || status == 'paused';
    final color = switch (status) {
      'scheduled' => Colors.green,
      'swapped' => Colors.blue,
      'delivered' => Colors.grey,
      _ => Colors.grey,
    };
    return Semantics(
      button: onTap != null,
      label: '${dayLabel(day['date'] as String)}: $dish, $status',
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(8),
        child: Opacity(
          opacity: onTap == null ? 0.55 : 1,
          child: Container(
            padding: const EdgeInsets.all(4),
            decoration: BoxDecoration(color: color.shade50, border: Border.all(color: color.shade400), borderRadius: BorderRadius.circular(8)),
            child: ExcludeSemantics(
              child: Column(mainAxisAlignment: MainAxisAlignment.center, children: [
                Text('${int.parse((day['date'] as String).substring(8, 10))}', style: const TextStyle(fontWeight: FontWeight.bold)),
                Text(dish, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(fontSize: 11, decoration: off ? TextDecoration.lineThrough : null)),
              ]),
            ),
          ),
        ),
      ),
    );
  }
}
