import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:latlong2/latlong.dart';

import 'common.dart';

/// Draws the live tracker map. OpenStreetMap by default; a build that bundles google_maps_flutter
/// sets [TrackerMapAdapter.google] at startup and the manifest's `maps_provider: google` switches to it.
abstract interface class TrackerMapAdapter {
  Widget build({LatLng? rider, LatLng? drop});

  static TrackerMapAdapter? google;

  static TrackerMapAdapter forProvider(String? provider) => provider == 'google' ? google ?? const OsmMapAdapter() : const OsmMapAdapter();
}

class OsmMapAdapter implements TrackerMapAdapter {
  const OsmMapAdapter();

  @override
  Widget build({LatLng? rider, LatLng? drop}) => _OsmTrackerMap(rider: rider, drop: drop);
}

class _OsmTrackerMap extends StatefulWidget {
  const _OsmTrackerMap({this.rider, this.drop});

  final LatLng? rider;
  final LatLng? drop;

  @override
  State<_OsmTrackerMap> createState() => _OsmTrackerMapState();
}

class _OsmTrackerMapState extends State<_OsmTrackerMap> {
  final _map = MapController();
  bool _ready = false;

  @override
  void didUpdateWidget(_OsmTrackerMap old) {
    super.didUpdateWidget(old);
    final rider = widget.rider;
    if (rider != null && _ready && !_map.camera.visibleBounds.contains(rider)) _map.move(rider, _map.camera.zoom);
  }

  @override
  Widget build(BuildContext context) {
    final rider = widget.rider, drop = widget.drop;
    final points = [?rider, ?drop];
    return FlutterMap(
      mapController: _map,
      options: MapOptions(
        initialCenter: points.firstOrNull ?? dhaka,
        initialZoom: 15,
        initialCameraFit: points.length == 2 ? CameraFit.coordinates(coordinates: points, padding: const EdgeInsets.all(48)) : null,
        onMapReady: () => _ready = true,
      ),
      children: [
        ...osmLayers(),
        MarkerLayer(markers: [
          if (drop != null) pin(drop, Colors.red.shade700, 'Your drop point'),
          if (rider != null) pin(rider, Colors.green.shade700, 'Rider'),
        ]),
      ],
    );
  }
}
