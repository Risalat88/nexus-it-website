import 'package:flutter/material.dart';

import '../common.dart';
import '../customer_scope.dart';

/// Base, protein, sides, drink: groups and their pick limits come from the menu API.
class ComboBuilderSheet extends StatefulWidget {
  const ComboBuilderSheet({super.key, required this.item});

  final Map<String, dynamic> item;

  @override
  State<ComboBuilderSheet> createState() => _ComboBuilderSheetState();
}

class _ComboBuilderSheetState extends State<ComboBuilderSheet> {
  late final List<Map<String, dynamic>> _groups = (widget.item['combo_groups'] as List).cast<Map<String, dynamic>>();
  late final Map<int, List<int>> _picks = {for (final g in _groups) g['combo_group_id'] as int: []};

  List<Map<String, dynamic>> get _chosen => [
        for (final g in _groups)
          for (final o in (g['options'] as List).cast<Map<String, dynamic>>())
            if (_picks[g['combo_group_id']]!.contains(o['combo_option_id'])) o,
      ];

  bool get _complete => _groups.every((g) => _picks[g['combo_group_id']]!.length >= (g['min'] as int));

  double get _price => asDouble(widget.item['price']) + _chosen.fold(0.0, (n, o) => n + asDouble(o['extra_price']));

  int get _kcal => ((widget.item['kcal'] as int?) ?? 0) + _chosen.fold(0, (n, o) => n + ((o['kcal'] as int?) ?? 0));

  int get _protein => (asDouble(widget.item['protein_g']) + _chosen.fold(0.0, (n, o) => n + asDouble(o['protein_g']))).round();

  void _toggle(Map<String, dynamic> g, int optionId) => setState(() {
        final p = _picks[g['combo_group_id']]!;
        if (p.remove(optionId)) return;
        if (g['max'] == 1) p.clear();
        if (p.length < (g['max'] as int)) p.add(optionId);
      });

  void _add() {
    final ids = _chosen.map((o) => o['combo_option_id'] as int).toList()..sort();
    Navigator.pop(
        context,
        BasketLine(
          key: '${widget.item['menu_item_id']}:${ids.join(',')}',
          menuItemId: widget.item['menu_item_id'] as int,
          name: widget.item['name'] as String,
          brand: widget.item['brand'] as String,
          unit: _price,
          comboOptionIds: ids,
          summary: _chosen.map((o) => o['name']).join(', '),
        ));
  }

  @override
  Widget build(BuildContext context) => DraggableScrollableSheet(
        expand: false,
        initialChildSize: 0.85,
        builder: (context, scroll) => Column(children: [
          Expanded(
            child: ListView(controller: scroll, padding: const EdgeInsets.symmetric(horizontal: 16), children: [
              Text(widget.item['name'] as String, style: Theme.of(context).textTheme.titleLarge),
              for (final g in _groups) ...[
                const SizedBox(height: 16),
                Text('${g['name']}  ·  ${g['min'] == g['max'] ? 'pick ${g['max']}' : 'up to ${g['max']}'}', style: Theme.of(context).textTheme.titleSmall),
                const SizedBox(height: 8),
                Wrap(spacing: 8, runSpacing: 8, children: [
                  for (final o in (g['options'] as List).cast<Map<String, dynamic>>())
                    FilterChip(
                      label: Text('${o['name']}${asDouble(o['extra_price']) > 0 ? ' +${money(asDouble(o['extra_price']))}' : ''} · ${o['kcal'] ?? 0} kcal'),
                      selected: _picks[g['combo_group_id']]!.contains(o['combo_option_id']),
                      onSelected: o['sold_out'] == true ? null : (_) => _toggle(g, o['combo_option_id'] as int),
                    ),
                ]),
              ],
            ]),
          ),
          SafeArea(
            top: false,
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(children: [
                Semantics(liveRegion: true, child: Text('≈ $_kcal kcal · $_protein g protein', style: Theme.of(context).textTheme.titleMedium)),
                const SizedBox(height: 8),
                FilledButton(
                  style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
                  onPressed: _complete ? _add : null,
                  child: Text('Add · ${money(_price)}'),
                ),
              ]),
            ),
          ),
        ]),
      );
}
