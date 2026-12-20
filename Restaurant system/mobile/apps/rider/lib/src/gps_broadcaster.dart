import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:geolocator/geolocator.dart';
import 'package:nexis_core/nexis_core.dart';

typedef Fix = ({double lat, double lng, double heading, double speed});

/// Shares the rider's position for one order every 5-10 s while it is out for delivery.
/// On Android a foreground-service notification keeps it running with the screen off; on iOS it uses
/// background location updates. It stops itself once the server says the order is no longer on the road.
class GpsBroadcaster extends ChangeNotifier {
  GpsBroadcaster(this.api, {Stream<Fix> Function(int orderId)? positions, Future<bool> Function()? permit, this.min = const Duration(seconds: 5), this.max = const Duration(seconds: 10)})
      : _positions = positions ?? _devicePositions,
        _permit = permit ?? _devicePermit;

  final ApiClient api;
  final Duration min;
  final Duration max;
  final Stream<Fix> Function(int orderId) _positions;
  final Future<bool> Function() _permit;

  int? orderId;
  Fix? last;
  String? error;
  StreamSubscription<Fix>? _sub;
  Poller? _poller;

  bool get active => orderId != null;

  Future<void> start(int id) async {
    if (orderId == id) return;
    await stop();
    if (!await _permit()) {
      error = 'Allow location access so the customer can follow the delivery.';
      notifyListeners();
      return;
    }
    orderId = id;
    error = null;
    _sub = _positions(id).listen((f) {
      last = f;
      notifyListeners();
    }, onError: (Object e) {
      error = 'Location unavailable: $e';
      notifyListeners();
    });
    _poller = Poller(_send, min: min, max: max)..start();
    notifyListeners();
  }

  Future<void> _send() async {
    final f = last, id = orderId;
    if (f == null || id == null) return;
    try {
      await api.send('POST', 'rider/orders/$id/location', maxAttempts: 1, body: {
        'lat': f.lat,
        'lng': f.lng,
        if (f.heading >= 0) 'heading': f.heading.round() % 360,
        if (f.speed >= 0) 'speed': double.parse((f.speed * 3.6).clamp(0, 300).toStringAsFixed(1)), // m/s → km/h
      });
    } on ApiException catch (e) {
      if (!e.isRetryable) await stop(); // delivered, cancelled or reassigned
    }
  }

  Future<void> stop() async {
    _poller?.stop();
    _poller = null;
    await _sub?.cancel();
    _sub = null;
    if (orderId != null) {
      orderId = null;
      notifyListeners();
    }
  }

  @override
  void dispose() {
    stop();
    super.dispose();
  }

  static Future<bool> _devicePermit() async {
    if (!await Geolocator.isLocationServiceEnabled()) return false;
    var p = await Geolocator.checkPermission();
    if (p == LocationPermission.denied) p = await Geolocator.requestPermission();
    return p == LocationPermission.whileInUse || p == LocationPermission.always;
  }

  static Stream<Fix> _devicePositions(int orderId) {
    final LocationSettings settings = switch (defaultTargetPlatform) {
      TargetPlatform.android => AndroidSettings(
          accuracy: LocationAccuracy.high,
          intervalDuration: const Duration(seconds: 5),
          foregroundNotificationConfig: ForegroundNotificationConfig(
            notificationTitle: 'Delivering order #$orderId',
            notificationText: 'Sharing your location with the customer until delivery.',
            enableWakeLock: true,
            setOngoing: true,
          ),
        ),
      TargetPlatform.iOS => AppleSettings(
          accuracy: LocationAccuracy.high,
          activityType: ActivityType.otherNavigation,
          allowBackgroundLocationUpdates: true,
          showBackgroundLocationIndicator: true,
          pauseLocationUpdatesAutomatically: false,
        ),
      _ => const LocationSettings(accuracy: LocationAccuracy.high),
    };
    return Geolocator.getPositionStream(locationSettings: settings)
        .map((p) => (lat: p.latitude, lng: p.longitude, heading: p.heading, speed: p.speed));
  }

  /// One fresh fix, for the delivery proximity check when the stream has nothing yet.
  static Future<Fix?> currentFix() async {
    if (!await _devicePermit()) return null;
    final p = await Geolocator.getCurrentPosition(locationSettings: const LocationSettings(accuracy: LocationAccuracy.high, timeLimit: Duration(seconds: 15)));
    return (lat: p.latitude, lng: p.longitude, heading: p.heading, speed: p.speed);
  }
}
