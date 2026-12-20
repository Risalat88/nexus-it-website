import 'package:flutter/material.dart';
import 'package:nexis_core/nexis_core.dart';

import 'desk_data.dart';
import 'ops_widgets.dart';

const _cooking = {'accepted', 'preparing', 'ready_for_pickup'};

/// Live kitchen timers, rider COD caps, zone SLA/commission settings and the personal-SIM rotator gauges.
class MonitorTab extends StatelessWidget {
  const MonitorTab({super.key, required this.desk});

  final DeskData desk;

  Future<void> _edit(BuildContext context, String table, Map<String, dynamic> row, String field, String label) async {
    final v = await askText(context, label, initial: '${row[field] ?? ''}', number: true);
    if (v == null || v.isEmpty || !context.mounted) return;
    final conflicts = await attempt(context, () => desk.update(table, row['id'] as int, field, row[field], num.tryParse(v) ?? v));
    if (conflicts != null && conflicts.isNotEmpty && context.mounted) {
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('Someone changed $label meanwhile; it is now ${conflicts.first['theirs']}.')));
    }
  }

  @override
  Widget build(BuildContext context) => ListenableBuilder(
    listenable: desk,
    builder: (context, _) {
      final kitchen = desk.rows('orders').where((o) => _cooking.contains(o['status'])).toList()
        ..sort((a, b) => '${a['accepted_at']}'.compareTo('${b['accepted_at']}'));
      final riders = desk.rows('riders')..sort((a, b) => (b['is_online'] == true ? 1 : 0) - (a['is_online'] == true ? 1 : 0));
      final t = Theme.of(context).textTheme;
      return RefreshIndicator(
        onRefresh: desk.sync,
        child: ListView(
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 32),
          children: [
            SectionTitle('Kitchen (${kitchen.length})'),
            if (kitchen.isEmpty) const Text('Nothing cooking right now.'),
            Ticking(builder: (context) => Column(children: [for (final o in kitchen) _prepTile(context, o)])),
            const SectionTitle('Riders & COD caps'),
            if (riders.isEmpty) const Text('No riders yet.'),
            for (final r in riders) _riderTile(context, r),
            const SectionTitle('Delivery zones'),
            for (final z in desk.rows('delivery_zones'))
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(12),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('${z['name']} · ${z['radius_km']} km', style: t.titleSmall?.copyWith(fontWeight: FontWeight.w700)),
                      Wrap(
                        spacing: 8,
                        children: [
                          for (final (field, label, prefix) in const [
                            ('sla_minutes', 'SLA min', ''),
                            ('base_fee', 'Base', '৳'),
                            ('on_time_bonus', 'On-time bonus', '৳'),
                            ('late_base_fee', 'Late fee', '৳'),
                            ('peak_buffer_min', 'Peak buffer min', ''),
                          ])
                            ActionChip(label: Text('$label $prefix${z[field]}'), onPressed: () => _edit(context, 'delivery_zones', z, field, label)),
                        ],
                      ),
                    ],
                  ),
                ),
              ),
            const SectionTitle('Personal SIMs (rotate at 80%)'),
            for (final s in desk.rows('mfs_personal_sims'))
              Card(
                child: ListTile(
                  title: Text('${s['provider']} ${s['number']}${s['is_active'] == true || s['is_active'] == 1 ? '' : ' (off)'}'),
                  subtitle: Gauge(
                    value: asDouble(s['month_used']) / (asDouble(s['monthly_cap']) == 0 ? 1 : asDouble(s['monthly_cap'])),
                    label: '${money(asDouble(s['month_used']))} of ${money(asDouble(s['monthly_cap']))} this month',
                  ),
                  trailing: IconButton(
                    tooltip: 'Change monthly cap',
                    icon: const Icon(Icons.edit),
                    onPressed: () => _edit(context, 'mfs_personal_sims', s, 'monthly_cap', 'Monthly cap'),
                  ),
                ),
              ),
          ],
        ),
      );
    },
  );

  Widget _prepTile(BuildContext context, Map<String, dynamic> o) {
    final since = parseTime(o['accepted_at']) ?? parseTime(o['created_at']);
    final elapsed = since == null ? Duration.zero : DateTime.now().difference(since);
    final level = o['status'] == 'ready_for_pickup' ? AlarmLevel.info : prepLevel(elapsed);
    return ListTile(
      contentPadding: EdgeInsets.zero,
      leading: Icon(level.icon, color: level.color),
      title: Text('KOT #${o['id']} · ${(o['status'] as String).replaceAll('_', ' ')}'),
      subtitle: Text((o['items'] as List).map((i) => '${i['qty']}× ${i['name']}').join(', '), maxLines: 1, overflow: TextOverflow.ellipsis),
      trailing: Text(
        mmss(elapsed),
        style: TextStyle(color: level.color, fontWeight: FontWeight.w700, fontFeatures: const [FontFeature.tabularFigures()]),
      ),
    );
  }

  Widget _riderTile(BuildContext context, Map<String, dynamic> r) {
    final deposit = asDouble(r['cod_deposit_balance']), cap = asDouble(r['cod_cap']);
    final limit = deposit < cap ? deposit : cap;
    final online = r['is_online'] == true || r['is_online'] == 1;
    return Card(
      child: ListTile(
        leading: Icon(Icons.circle, size: 12, color: online ? Colors.green.shade600 : Colors.grey),
        title: Text('${r['name']} · ${(r['tier'] as String? ?? '').toUpperCase()}${r['kyc_status'] == 'verified' ? '' : ' · KYC ${r['kyc_status']}'}'),
        subtitle: Gauge(
          value: limit == 0 ? 0 : asDouble(r['cod_today']) / limit,
          label: 'COD today ${money(asDouble(r['cod_today']))} of ${money(limit)} limit',
        ),
      ),
    );
  }
}
