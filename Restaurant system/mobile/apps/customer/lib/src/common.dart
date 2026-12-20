import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:latlong2/latlong.dart';
import 'package:nexis_core/nexis_core.dart' show AlarmBanner, AlarmLevel;

export 'package:nexis_core/nexis_core.dart' show money, asDouble, attempt;

const dhaka = LatLng(23.7808, 90.4161);

/// Shown while the licence is read_only_locked: new orders and plans are off, tracking still works.
const pausedBanner = AlarmBanner(level: AlarmLevel.amber, message: 'Online ordering temporarily paused. You can still track your orders.');

String dayLabel(String isoDate) {
  final d = DateTime.parse(isoDate.substring(0, 10));
  const w = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
  const m = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  return '${w[d.weekday - 1]} ${d.day} ${m[d.month - 1]}';
}

String timeLabel(String iso) {
  final t = DateTime.parse(iso).toLocal();
  final h = t.hour % 12 == 0 ? 12 : t.hour % 12;
  return '$h:${t.minute.toString().padLeft(2, '0')} ${t.hour < 12 ? 'AM' : 'PM'}';
}

String ymd(DateTime d) => '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';

List<Widget> osmLayers() => [
      TileLayer(urlTemplate: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', userAgentPackageName: 'com.nexisit.nexis_app'),
      SimpleAttributionLayer.singleLink(text: '© OpenStreetMap contributors'),
    ];

Marker pin(LatLng at, Color color, String label) => Marker(
      point: at,
      width: 36,
      height: 36,
      child: Semantics(label: label, child: Icon(Icons.location_on, color: color, size: 36)),
    );
