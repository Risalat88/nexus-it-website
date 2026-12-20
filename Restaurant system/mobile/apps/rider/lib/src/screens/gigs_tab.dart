import 'package:flutter/material.dart';
import 'package:nexis_core/nexis_core.dart';

import '../rider_app.dart';

/// The server already hides COD orders above the rider's headroom; this list shows what's left and what each pays.
class GigsTab extends StatelessWidget {
  const GigsTab({super.key, required this.me, required this.gigs, required this.onClaimed, required this.onRefresh});

  final Map<String, dynamic> me;
  final List<Map<String, dynamic>> gigs;
  final ValueChanged<int> onClaimed;
  final Future<void> Function() onRefresh;

  @override
  Widget build(BuildContext context) {
    if (me['is_online'] != true) return const EmptyState(icon: Icons.power_settings_new, title: 'You are offline', message: 'Go online to start receiving gigs.');
    return RefreshIndicator(
      onRefresh: onRefresh,
      child: ListView(padding: const EdgeInsets.symmetric(horizontal: 12), children: [
        Padding(
          padding: const EdgeInsets.symmetric(vertical: 4),
          child: Text('COD orders above ${money(asDouble(me['cod_headroom']))} are hidden until you settle cash.', style: Theme.of(context).textTheme.bodySmall),
        ),
        if (gigs.isEmpty) const EmptyState(icon: Icons.delivery_dining, title: 'No gigs right now', message: 'New ones appear automatically.'),
        ...riseAll([for (final g in gigs) _GigCard(gig: g, onClaimed: onClaimed)]),
      ]),
    );
  }
}

class _GigCard extends StatefulWidget {
  const _GigCard({required this.gig, required this.onClaimed});

  final Map<String, dynamic> gig;
  final ValueChanged<int> onClaimed;

  @override
  State<_GigCard> createState() => _GigCardState();
}

class _GigCardState extends State<_GigCard> {
  bool _busy = false;

  Future<void> _claim() async {
    setState(() => _busy = true);
    final id = widget.gig['order_id'] as int;
    final api = RiderScope.of(context).api;
    final ok = await attempt(context, () => api.post('rider/orders/$id/claim'));
    if (!mounted) return;
    setState(() => _busy = false);
    if (ok != null) widget.onClaimed(id);
  }

  @override
  Widget build(BuildContext context) {
    final g = widget.gig;
    final base = asDouble(g['payout_base']);
    final bonus = asDouble(g['payout_on_time_bonus']);
    final cod = g['payment_method'] == 'cod';
    final text = Theme.of(context).textTheme;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            Expanded(child: Text('#${g['order_id']} · ${g['zone']}', style: text.titleMedium)),
            Text(money(base + bonus), style: text.titleLarge?.copyWith(color: Colors.green.shade800, fontWeight: FontWeight.bold)),
          ]),
          Text('${money(base)} base + ${money(bonus)} on-time bonus · +${g['on_time_points']} meal points if on time'),
          const SizedBox(height: 4),
          Wrap(spacing: 8, children: [
            Chip(
              label: Text(cod ? 'Collect ${money(asDouble(g['cash_to_collect']))} cash' : 'Prepaid'),
              backgroundColor: cod ? Colors.amber.shade50 : Colors.green.shade50,
            ),
            Chip(label: Text('${g['sla_minutes']} min road time')),
            Chip(label: Text((g['status'] as String).replaceAll('_', ' '))),
          ]),
          Align(alignment: Alignment.centerRight, child: FilledButton(onPressed: _busy ? null : _claim, child: const Text('Accept gig'))),
        ]),
      ),
    );
  }
}
