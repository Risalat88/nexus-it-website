import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:geolocator/geolocator.dart';
import 'package:nexis_core/nexis_core.dart';
import 'package:qr_flutter/qr_flutter.dart';
import 'package:url_launcher/url_launcher.dart';

import '../gps_broadcaster.dart';
import '../rider_app.dart';

const dropRadiusMetres = 100.0;

class ActiveDeliveryScreen extends StatefulWidget {
  const ActiveDeliveryScreen({super.key, required this.orderId, this.currentFix = GpsBroadcaster.currentFix});

  final int orderId;
  final Future<Fix?> Function() currentFix;

  @override
  State<ActiveDeliveryScreen> createState() => _ActiveDeliveryScreenState();
}

class _ActiveDeliveryScreenState extends State<ActiveDeliveryScreen> {
  Map<String, dynamic>? _o;
  bool _busy = false;
  late final _poller = Poller(_load);
  late final GpsBroadcaster _gps = RiderScope.of(context).gps;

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
    final o = await RiderScope.of(context).api.get('rider/orders/${widget.orderId}');
    if (!mounted) return;
    setState(() => _o = o);
    if (o['status'] == 'out_for_delivery') {
      await _gps.start(widget.orderId); // PIN accepted at the counter: road time has started
    } else if (_gps.orderId == widget.orderId) {
      await _gps.stop();
    }
    if (const {'delivered', 'cancelled', 'voided'}.contains(o['status'])) _poller.stop();
  }

  double? _metresToDrop(Fix? f) {
    final o = _o;
    if (f == null || o?['drop_lat'] == null) return null;
    return Geolocator.distanceBetween(f.lat, f.lng, asDouble(o!['drop_lat']), asDouble(o['drop_lng']));
  }

  Future<void> _markDelivered() async {
    setState(() => _busy = true);
    final fix = _gps.last ?? await widget.currentFix();
    if (!mounted) return;
    if (fix == null) {
      setState(() => _busy = false);
      ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('Turn on location to mark the order delivered.')));
      return;
    }
    final distance = _metresToDrop(fix);
    String? otp;
    if (distance == null || distance > dropRadiusMetres) {
      otp = await showDialog<String>(context: context, builder: (_) => _OtpDialog(distance: distance));
      if (otp == null) {
        if (mounted) setState(() => _busy = false);
        return;
      }
    }
    if (!mounted) return;
    final api = RiderScope.of(context).api;
    final res = await attempt(context, () => api.post('rider/orders/${widget.orderId}/deliver', {'lat': fix.lat, 'lng': fix.lng, 'otp': ?otp}));
    if (!mounted) return;
    setState(() => _busy = false);
    if (res == null) return;
    await _gps.stop();
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(res['sla_result'] == 'on_time' ? 'Delivered on time. Bonus and points added.' : 'Delivered late.')));
    Navigator.pop(context);
  }

  @override
  Widget build(BuildContext context) {
    final o = _o;
    return Scaffold(
      appBar: AppBar(title: Text('Order #${widget.orderId}')),
      body: o == null
          ? const Center(child: CircularProgressIndicator())
          : ListenableBuilder(listenable: _gps, builder: (context, _) => _body(o)),
    );
  }

  Widget _body(Map<String, dynamic> o) {
    final status = o['status'] as String;
    final text = Theme.of(context).textTheme;
    final cod = asDouble(o['cash_to_collect']);
    if (status == 'delivered') return const EmptyState(icon: Icons.check_circle_outline, title: 'Delivered. Thank you!');
    if (status == 'cancelled' || status == 'voided') return const EmptyState(icon: Icons.undo, title: 'This order was cancelled', message: 'Return the food to the counter.');

    if (status != 'out_for_delivery') {
      final pin = o['pickup_pin'] as String? ?? '----';
      return ListView(padding: const EdgeInsets.all(24), children: [
        Text(status == 'ready_for_pickup' ? 'Ready at the counter' : 'Being prepared (${status.replaceAll('_', ' ')})', style: text.titleMedium, textAlign: TextAlign.center),
        const SizedBox(height: 16),
        const Text('Show this to the counter to pick up', textAlign: TextAlign.center),
        Semantics(label: 'Pickup PIN ${pin.split('').join(' ')}', child: Text(pin, textAlign: TextAlign.center, style: text.displayLarge?.copyWith(letterSpacing: 16, fontWeight: FontWeight.bold))),
        Center(child: QrImageView(data: 'NXPICKUP:${widget.orderId}:$pin', size: 200, backgroundColor: Colors.white, semanticsLabel: 'Pickup QR code')),
        if (cod > 0) Card(color: Colors.amber.shade50, child: ListTile(leading: const Icon(Icons.payments), title: Text('Collect ${money(cod)} cash from the customer'))),
        const Text('The road-time clock starts when the counter accepts your PIN.', textAlign: TextAlign.center),
      ]);
    }

    final distance = _metresToDrop(_gps.last);
    final phone = o['customer_phone'] as String?;
    return ListView(padding: const EdgeInsets.all(16), children: [
      if (o['picked_up_at'] != null)
        _SlaCountdown(due: DateTime.parse(o['picked_up_at'] as String).add(Duration(minutes: (o['sla_minutes'] as num?)?.toInt() ?? 0))),
      if (_gps.error != null)
        AlarmBanner(level: AlarmLevel.red, message: _gps.error!)
      else
        ListTile(
          leading: Icon(_gps.active ? Icons.gps_fixed : Icons.gps_off, color: _gps.active ? Colors.green.shade700 : Colors.grey),
          title: Text(_gps.active ? 'Sharing live location' : 'Location sharing is off'),
          subtitle: distance == null ? null : Text('${distance < 1000 ? '${distance.round()} m' : '${(distance / 1000).toStringAsFixed(1)} km'} to the drop pin'),
        ),
      if (cod > 0)
        Card(
          color: Colors.amber.shade50,
          child: ListTile(leading: const Icon(Icons.payments), title: const Text('COD amount due'), trailing: Text(money(cod), style: text.titleLarge)),
        ),
      Card(
        child: Column(children: [
          ListTile(
            leading: const Icon(Icons.place),
            title: const Text('Customer drop pin'),
            subtitle: o['drop_lat'] == null ? const Text('No pin set') : Text('${asDouble(o['drop_lat']).toStringAsFixed(5)}, ${asDouble(o['drop_lng']).toStringAsFixed(5)}'),
            trailing: o['drop_lat'] == null
                ? null
                : IconButton(
                    tooltip: 'Navigate',
                    icon: const Icon(Icons.navigation),
                    onPressed: () => launchUrl(Uri.parse('https://www.google.com/maps/dir/?api=1&destination=${o['drop_lat']},${o['drop_lng']}'), mode: LaunchMode.externalApplication),
                  ),
          ),
          if (phone != null)
            ListTile(
              leading: const Icon(Icons.phone),
              title: Text(phone),
              trailing: IconButton(tooltip: 'Call customer', icon: const Icon(Icons.call), onPressed: () => launchUrl(Uri(scheme: 'tel', path: phone))),
            ),
        ]),
      ),
      const SizedBox(height: 16),
      FilledButton.icon(
        style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(56)),
        onPressed: _busy ? null : _markDelivered,
        icon: const Icon(Icons.check),
        label: const Text('Mark Delivered'),
      ),
      const Padding(
        padding: EdgeInsets.only(top: 8),
        child: Text('Within 100 m of the pin it completes at once; farther away, ask the customer for their 4-digit code.', textAlign: TextAlign.center),
      ),
    ]);
  }
}

class _SlaCountdown extends StatefulWidget {
  const _SlaCountdown({required this.due});

  final DateTime due;

  @override
  State<_SlaCountdown> createState() => _SlaCountdownState();
}

class _SlaCountdownState extends State<_SlaCountdown> {
  late final Timer _tick;

  @override
  void initState() {
    super.initState();
    _tick = Timer.periodic(const Duration(seconds: 1), (_) => setState(() {}));
  }

  @override
  void dispose() {
    _tick.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final left = widget.due.difference(DateTime.now());
    final late = left.isNegative;
    final s = left.abs();
    final clock = '${s.inMinutes}:${(s.inSeconds % 60).toString().padLeft(2, '0')}';
    final level = late ? AlarmLevel.red : left.inMinutes < 5 ? AlarmLevel.amber : AlarmLevel.ok;
    return AlarmBanner(level: level, message: late ? 'Late by $clock' : '$clock left to deliver on time');
  }
}

class _OtpDialog extends StatefulWidget {
  const _OtpDialog({required this.distance});

  final double? distance;

  @override
  State<_OtpDialog> createState() => _OtpDialogState();
}

class _OtpDialogState extends State<_OtpDialog> {
  final _code = TextEditingController();

  @override
  Widget build(BuildContext context) => AlertDialog(
        title: const Text('Customer code needed'),
        content: Column(mainAxisSize: MainAxisSize.min, children: [
          Text(widget.distance == null ? 'Your distance to the pin is unknown.' : 'You are ${widget.distance!.round()} m from the pin.'),
          TextField(
            controller: _code,
            autofocus: true,
            keyboardType: TextInputType.number,
            inputFormatters: [FilteringTextInputFormatter.digitsOnly, LengthLimitingTextInputFormatter(4)],
            decoration: const InputDecoration(labelText: "Customer's 4-digit code"),
          ),
        ]),
        actions: [
          TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')),
          ListenableBuilder(
            listenable: _code,
            builder: (context, _) => FilledButton(onPressed: _code.text.length == 4 ? () => Navigator.pop(context, _code.text) : null, child: const Text('Confirm')),
          ),
        ],
      );
}
