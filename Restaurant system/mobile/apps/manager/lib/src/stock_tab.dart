import 'package:flutter/material.dart';
import 'package:nexis_core/nexis_core.dart';

import 'desk_data.dart';
import 'ops_widgets.dart';

/// Pantry stock-in, the capacity estimator (limiting ingredient, subscription reserve first) and one-tap quota publish.
class StockTab extends StatefulWidget {
  const StockTab({super.key, required this.api, required this.desk});

  final ApiClient api;
  final DeskData desk;

  @override
  State<StockTab> createState() => _StockTabState();
}

class _StockTabState extends State<StockTab> {
  List<Map<String, dynamic>>? _capacity;
  final _onDemand = <int, int>{};
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _estimate());
  }

  Future<void> _estimate([List<Map<String, dynamic>>? fresh]) async {
    final items = fresh ?? ((await attempt(context, () => widget.api.get('manager/capacity')))?['items'] as List?)?.cast<Map<String, dynamic>>();
    if (items == null || !mounted) return;
    setState(() {
      _capacity = items;
      _onDemand
        ..clear()
        ..addAll({
          for (final i in items)
            if (i['max_portions'] != null) i['menu_item_id'] as int: (i['suggested_on_demand_qty'] as int?) ?? 0,
        });
    });
  }

  Future<void> _publish() async {
    setState(() => _busy = true);
    final ok = await attempt(
      context,
      () => widget.api.post('manager/quotas/publish', {
        'date': ymd(DateTime.now()),
        'items': [
          for (final MapEntry(:key, :value) in _onDemand.entries) {'menu_item_id': key, 'on_demand_qty': value},
        ],
      }),
    );
    if (!mounted) return;
    setState(() => _busy = false);
    if (ok != null) {
      ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('Live stock published to the menu')));
      await widget.desk.poller.wake();
    }
  }

  Future<void> _stockIn() async {
    final capacity = await showModalBottomSheet<List<Map<String, dynamic>>>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (_) => _StockInSheet(api: widget.api, desk: widget.desk),
    );
    if (capacity != null) {
      await _estimate(capacity);
      await widget.desk.poller.wake();
    }
  }

  @override
  Widget build(BuildContext context) => ListenableBuilder(
    listenable: widget.desk,
    builder: (context, _) {
      final quotas = {for (final q in widget.desk.rows('daily_quotas')) q['menu_item_id']: q};
      final capacity = _capacity;
      return RefreshIndicator(
        onRefresh: () => Future.wait([_estimate(), widget.desk.sync()]),
        child: ListView(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 32),
          children: [
            FilledButton.tonalIcon(onPressed: _stockIn, icon: const Icon(Icons.add_shopping_cart), label: const Text('Stock-in purchase')),
            SectionTitle(
              'Today\'s batch & quotas',
              trailing: IconButton(tooltip: 'Re-estimate', onPressed: _estimate, icon: const Icon(Icons.refresh)),
            ),
            if (capacity == null)
              const Padding(
                padding: EdgeInsets.all(32),
                child: Center(child: CircularProgressIndicator()),
              )
            else if (capacity.isEmpty)
              const EmptyState(icon: Icons.restaurant_menu, title: 'No active dishes')
            else
              for (final item in capacity) _row(item, quotas[item['menu_item_id']]),
            const SizedBox(height: 12),
            FilledButton.icon(
              style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
              onPressed: _busy || _onDemand.isEmpty ? null : _publish,
              icon: const Icon(Icons.publish),
              label: const Text('Publish Live Stock'),
            ),
          ],
        ),
      );
    },
  );

  Widget _row(Map<String, dynamic> item, Map<String, dynamic>? live) {
    final id = item['menu_item_id'] as int;
    final max = (item['max_portions'] as int?) ?? 0;
    final value = (_onDemand[id] ?? 0).clamp(0, max);
    final bottleneck = item['bottleneck'] as Map?;
    final t = Theme.of(context).textTheme;
    return Card(
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 12, 16, 4),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(item['name'] as String, style: t.titleSmall?.copyWith(fontWeight: FontWeight.w700)),
                ),
                Text('$value on-demand', style: t.titleSmall),
              ],
            ),
            Text(
              [
                'Reserved for plans: ${item['subscription_reserved_qty']}',
                item['max_portions'] == null ? 'No recipe: not published here' : 'Max $max',
                if (bottleneck != null) 'Limited by ${bottleneck['name']}',
              ].join(' · '),
              style: t.bodySmall,
            ),
            if (live != null)
              Text(
                'Live now: ${live['on_demand_qty']} on-demand · ${live['subscription_reserved_qty']} reserved · ${live['soft_locked_qty']} in checkout',
                style: t.bodySmall?.copyWith(color: Theme.of(context).colorScheme.primary),
              ),
            Slider(
              value: value.toDouble(),
              max: max < 1 ? 1 : max.toDouble(),
              divisions: max < 1 ? 1 : max,
              label: '$value',
              semanticFormatterCallback: (v) => '${v.round()} portions on demand',
              onChanged: max < 1 ? null : (v) => setState(() => _onDemand[id] = v.round()),
            ),
          ],
        ),
      ),
    );
  }
}

class _StockInSheet extends StatefulWidget {
  const _StockInSheet({required this.api, required this.desk});

  final ApiClient api;
  final DeskData desk;

  @override
  State<_StockInSheet> createState() => _StockInSheetState();
}

class _Line {
  int? ingredientId;
  final qty = TextEditingController();
  final cost = TextEditingController();
}

class _StockInSheetState extends State<_StockInSheet> {
  final _lines = [_Line()];
  final _supplier = TextEditingController();
  String _paidVia = 'supplier_payable';
  int? _simId;
  bool _busy = false;

  bool get _valid =>
      _lines.every((l) => l.ingredientId != null && asDouble(l.qty.text) > 0 && l.cost.text.trim().isNotEmpty) &&
      _lines.map((l) => l.ingredientId).toSet().length == _lines.length &&
      (_paidVia != 'mfs_sim' || _simId != null);

  Future<void> _save() async {
    setState(() => _busy = true);
    final res = await attempt(
      context,
      () => widget.api.post('manager/pantry/restocks', {
        'paid_via': _paidVia,
        if (_paidVia == 'mfs_sim') 'mfs_personal_sim_id': _simId,
        if (_supplier.text.trim().isNotEmpty) 'supplier_name': _supplier.text.trim(),
        'lines': [
          for (final l in _lines) {'raw_ingredient_id': l.ingredientId, 'qty': l.qty.text.trim(), 'unit_cost': l.cost.text.trim()},
        ],
      }),
    );
    if (!mounted) return;
    if (res == null) return setState(() => _busy = false);
    Navigator.pop(context, (res['capacity'] as List).cast<Map<String, dynamic>>());
  }

  @override
  Widget build(BuildContext context) {
    final ingredients = widget.desk.rows('raw_ingredients')..sort((a, b) => (a['name'] as String).compareTo(b['name'] as String));
    final sims = widget.desk.rows('mfs_personal_sims').where((s) => s['is_active'] == true || s['is_active'] == 1).toList();
    return Padding(
      padding: EdgeInsets.fromLTRB(16, 0, 16, 16 + MediaQuery.viewInsetsOf(context).bottom),
      child: SingleChildScrollView(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text('Stock-in purchase', style: Theme.of(context).textTheme.titleLarge),
            for (final (n, l) in _lines.indexed)
              Padding(
                padding: const EdgeInsets.only(top: 12),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Expanded(
                      flex: 3,
                      child: DropdownButtonFormField<int>(
                        initialValue: l.ingredientId,
                        isExpanded: true,
                        decoration: const InputDecoration(labelText: 'Ingredient'),
                        items: [for (final i in ingredients) DropdownMenuItem(value: i['id'] as int, child: Text('${i['name']} (${i['unit']})'))],
                        onChanged: (v) => setState(() => l.ingredientId = v),
                      ),
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      flex: 2,
                      child: TextField(
                        controller: l.qty,
                        keyboardType: const TextInputType.numberWithOptions(decimal: true),
                        decoration: const InputDecoration(labelText: 'Qty'),
                        onChanged: (_) => setState(() {}),
                      ),
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      flex: 2,
                      child: TextField(
                        controller: l.cost,
                        keyboardType: const TextInputType.numberWithOptions(decimal: true),
                        decoration: const InputDecoration(labelText: 'Unit cost', prefixText: '৳'),
                        onChanged: (_) => setState(() {}),
                      ),
                    ),
                    if (_lines.length > 1)
                      IconButton(tooltip: 'Remove line ${n + 1}', onPressed: () => setState(() => _lines.removeAt(n)), icon: const Icon(Icons.close)),
                  ],
                ),
              ),
            Align(
              alignment: Alignment.centerLeft,
              child: TextButton.icon(onPressed: () => setState(() => _lines.add(_Line())), icon: const Icon(Icons.add), label: const Text('Add line')),
            ),
            TextField(
              controller: _supplier,
              decoration: const InputDecoration(labelText: 'Supplier (optional)'),
            ),
            const SizedBox(height: 12),
            SegmentedButton<String>(
              segments: const [
                ButtonSegment(value: 'supplier_payable', label: Text('On credit')),
                ButtonSegment(value: 'cash', label: Text('Cash')),
                ButtonSegment(value: 'mfs_sim', label: Text('MFS SIM')),
              ],
              selected: {_paidVia},
              onSelectionChanged: (v) => setState(() => _paidVia = v.first),
            ),
            if (_paidVia == 'mfs_sim')
              DropdownButtonFormField<int>(
                initialValue: _simId,
                decoration: const InputDecoration(labelText: 'Paid from SIM'),
                items: [for (final s in sims) DropdownMenuItem(value: s['id'] as int, child: Text('${s['provider']} ${s['number']}'))],
                onChanged: (v) => setState(() => _simId = v),
              ),
            const SizedBox(height: 16),
            FilledButton(onPressed: _busy || !_valid ? null : _save, child: const Text('Save stock-in')),
          ],
        ),
      ),
    );
  }
}
