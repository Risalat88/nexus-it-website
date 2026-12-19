import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:latlong2/latlong.dart';
import 'package:nexis_core/nexis_core.dart';

import '../common.dart';
import '../customer_scope.dart';

const _steps = [('placed', 'Order placed'), ('accepted', 'Accepted'), ('ready', 'Ready'), ('picked_up', 'On the way'), ('delivered', 'Delivered')];
const _final = {'delivered', 'cancelled', 'voided'};

/// Polls `orders/{id}/tracking` every 5-10 s while out for delivery, 20-30 s before that, and stops once the order ends.
class TrackerScreen extends StatefulWidget {
  const TrackerScreen({super.key, required this.orderId});

  final int orderId;

  @override
  State<TrackerScreen> createState() => _TrackerScreenState();
}

class _TrackerScreenState extends State<TrackerScreen> with WidgetsBindingObserver {
  Map<String, dynamic>? _t;
  Poller? _poller;
  bool _live = false;
  final _map = MapController();
  bool _mapReady = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _setRate(live: false);
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) => state == AppLifecycleState.resumed ? _poller?.start() : _poller?.stop();

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _poller?.stop();
    super.dispose();
  }

  void _setRate({required bool live}) {
    _poller?.stop();
    _live = live;
    _poller = live ? Poller(_tick) : Poller(_tick, min: const Duration(seconds: 20), max: const Duration(seconds: 30));
    _poller!.start();
  }

  Future<void> _tick() async {
    final t = await CustomerScope.of(context).api.get('orders/${widget.orderId}/tracking');
    if (!mounted) return;
    setState(() => _t = t);
    final status = t['status'] as String;
    if (_final.contains(status)) return _poller?.stop();
    if ((status == 'out_for_delivery') != _live) _setRate(live: !_live);
    final rider = _latLng(t['rider_location']);
    if (rider != null && _mapReady && !_map.camera.visibleBounds.contains(rider)) _map.move(rider, _map.camera.zoom);
  }

  static LatLng? _latLng(Object? p) => p is Map ? LatLng(asDouble(p['lat']), asDouble(p['lng'])) : null;

  @override
  Widget build(BuildContext context) {
    final t = _t;
    final status = t?['status'] as String?;
    final timeline = (t?['timeline'] as Map?) ?? {};
    final text = Theme.of(context).textTheme;
    return Scaffold(
      appBar: AppBar(title: Text('Order #${widget.orderId}')),
      body: t == null
          ? const Center(child: CircularProgressIndicator())
          : ListView(padding: const EdgeInsets.all(16), children: [
              if (t['eta_minutes'] != null && !_final.contains(status)) Text('Arriving in about ${t['eta_minutes']} min', style: text.titleMedium),
              if (t['label'] != null) Text(t['label'] as String, style: TextStyle(color: Colors.amber.shade900, fontWeight: FontWeight.w600)),
              const SizedBox(height: 8),
              Card(
                child: Padding(
                  padding: const EdgeInsets.symmetric(vertical: 8),
                  child: Column(children: [
                    for (final (key, label) in _steps)
                      ListTile(
                        dense: true,
                        leading: Icon(timeline[key] != null ? Icons.check_circle : Icons.radio_button_unchecked, color: timeline[key] != null ? Theme.of(context).colorScheme.primary : Colors.grey),
                        title: Text(label, style: TextStyle(color: timeline[key] != null ? null : Colors.grey)),
                        trailing: timeline[key] == null ? null : Text(timeLabel(timeline[key] as String)),
                      ),
                    if (status == 'cancelled' || status == 'voided')
                      ListTile(leading: Icon(Icons.cancel, color: Colors.red.shade700), title: const Text('This order was cancelled.')),
                    if (status == 'pending_payment' || status == 'pending_approval')
                      const ListTile(leading: Icon(Icons.hourglass_top), title: Text('Waiting for the restaurant to confirm.')),
                  ]),
                ),
              ),
              if (status == 'out_for_delivery') ...[
                const SizedBox(height: 12),
                SizedBox(height: 300, child: ClipRRect(borderRadius: BorderRadius.circular(12), child: _mapView(t))),
                const SizedBox(height: 12),
                if (t['delivery_otp'] != null)
                  Card(
                    child: ListTile(
                      title: const Text('Give the rider this code'),
                      trailing: Text(t['delivery_otp'] as String, style: text.headlineMedium?.copyWith(letterSpacing: 6, fontWeight: FontWeight.bold)),
                    ),
                  ),
              ],
            ]),
    );
  }

  Widget _mapView(Map<String, dynamic> t) {
    final rider = _latLng(t['rider_location']);
    final drop = _latLng(t['drop']);
    final points = [?rider, ?drop];
    return Semantics(
      label: rider == null ? 'Waiting for the rider location' : 'Map with the rider location',
      child: FlutterMap(
        mapController: _map,
        options: MapOptions(
          initialCenter: points.firstOrNull ?? dhaka,
          initialZoom: 15,
          initialCameraFit: points.length == 2 ? CameraFit.coordinates(coordinates: points, padding: const EdgeInsets.all(48)) : null,
          onMapReady: () => _mapReady = true,
        ),
        children: [
          ...osmLayers(),
          MarkerLayer(markers: [
            if (drop != null) pin(drop, Colors.red.shade700, 'Your drop point'),
            if (rider != null) pin(rider, Colors.green.shade700, 'Rider'),
          ]),
        ],
      ),
    );
  }
}
