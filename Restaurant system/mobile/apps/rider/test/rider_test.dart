import 'dart:async';
import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:nexis_core/nexis_core.dart';
import 'package:nexis_rider/nexis_rider.dart';
import 'package:nexis_rider/src/screens/active_delivery_screen.dart';

const _rider = Session(token: 't', userId: 3, role: AppRole.rider, phone: '01611000000');

ApiClient _api(FutureOr<http.Response> Function(http.Request) handler) => ApiClient(
      baseUrl: Uri.parse('https://api.test/api/v1/'),
      sessions: MemorySessionStore(_rider),
      httpClient: MockClient((r) async => handler(r)),
      sleep: (_) async {},
    );

http.Response _json(Object body, [int status = 200]) => http.Response(jsonEncode(body), status);

Map<String, dynamic> _me({String kyc = 'verified', bool online = true, List<Map<String, dynamic>> active = const []}) => {
      'kyc_status': kyc, 'is_online': online, 'cod_deposit_balance': '1000.00', 'cod_cap': '500.00', 'cod_headroom': '250.00',
      'tier': 'gold', 'tier_multipliers': {'silver': 1.0, 'gold': 1.2, 'elite': 1.5}, 'points_balance': 120, 'points_per_taka': 1.0, 'active_orders': active,
    };

void main() {
  group('GpsBroadcaster', () {
    test('posts the latest fix with heading and km/h, and stops once the order leaves the road', () async {
      final sent = <Map<String, dynamic>>[];
      var delivered = false;
      final positions = StreamController<Fix>();
      final gps = GpsBroadcaster(
        _api((r) {
          sent.add(jsonDecode(r.body) as Map<String, dynamic>);
          return delivered ? _json({'message': 'Order is not out for delivery.'}, 422) : http.Response('', 204);
        }),
        positions: (_) => positions.stream,
        permit: () async => true,
        min: const Duration(milliseconds: 10),
        max: const Duration(milliseconds: 20),
      );

      await gps.start(7);
      positions.add((lat: 23.79, lng: 90.41, heading: 359.6, speed: 5.0));
      await Future<void>.delayed(const Duration(milliseconds: 60));
      expect(sent.first, {'lat': 23.79, 'lng': 90.41, 'heading': 0, 'speed': 18.0});

      delivered = true;
      await Future<void>.delayed(const Duration(milliseconds: 60));
      expect(gps.active, isFalse);
      final count = sent.length;
      await Future<void>.delayed(const Duration(milliseconds: 60));
      expect(sent.length, count);
    });

    test('does not start without location permission', () async {
      final gps = GpsBroadcaster(_api((_) => _json({})), positions: (_) => const Stream.empty(), permit: () async => false);
      await gps.start(7);
      expect([gps.active, gps.error != null], [false, true]);
    });
  });

  Widget app(ApiClient api, Widget child, {GpsBroadcaster? gps}) => RiderScope(
        api: api,
        session: SessionController(MemorySessionStore(_rider)),
        gps: gps ?? GpsBroadcaster(api, positions: (_) => const Stream.empty(), permit: () async => true),
        child: MaterialApp(home: child),
      );

  testWidgets('KYC under review blocks gigs', (tester) async {
    await tester.pumpWidget(app(_api((_) => _json(_me(kyc: 'pending'))), const RiderHome()));
    await tester.pump();
    await tester.pump();
    expect(find.text('KYC under review'), findsOneWidget);
    expect(find.text('Gigs'), findsNothing);
    await tester.pumpWidget(const SizedBox());
  });

  testWidgets('online rider sees COD meter and gig payout with points', (tester) async {
    final api = _api((r) => r.url.path.endsWith('gigs')
        ? _json({'orders': [
            {'order_id': 5, 'status': 'accepted', 'zone': 'Gulshan', 'payment_method': 'cod', 'cash_to_collect': '230.00', 'sla_minutes': 30,
              'payout_base': '60.00', 'payout_on_time_bonus': '24.00', 'on_time_points': 10},
          ]})
        : _json(_me()));
    await tester.pumpWidget(app(api, const RiderHome()));
    await tester.pump();
    await tester.pump();

    expect(find.text('COD you can still carry: ৳250 of ৳500'), findsOneWidget);
    expect(find.text('৳84'), findsOneWidget);
    expect(find.textContaining('৳60 base + ৳24 on-time bonus · +10 meal points'), findsOneWidget);
    expect(find.text('Collect ৳230 cash'), findsOneWidget);
    await tester.pumpWidget(const SizedBox());
  });

  testWidgets('before pickup the screen shows the PIN; on the road a far drop asks for the customer code', (tester) async {
    var status = 'ready_for_pickup';
    Map<String, dynamic>? delivered;
    final api = _api((r) {
      if (r.url.path.endsWith('/deliver')) {
        delivered = jsonDecode(r.body) as Map<String, dynamic>;
        return _json({'order_id': 9, 'status': 'delivered', 'sla_result': 'on_time'});
      }
      if (r.url.path.endsWith('/location')) return http.Response('', 204);
      return _json({
        'order_id': 9, 'status': status, 'pickup_pin': '4821', 'drop_lat': '23.78000', 'drop_lng': '90.41000', 'cash_to_collect': '230.00',
        'customer_phone': '01700000001', 'sla_minutes': 30, 'picked_up_at': status == 'out_for_delivery' ? DateTime.now().toIso8601String() : null,
      });
    });
    await tester.pumpWidget(app(api, const ActiveDeliveryScreen(orderId: 9, currentFix: _farFix)));
    await tester.pump();
    await tester.pump();
    expect(find.text('4821'), findsOneWidget);
    expect(find.text('Collect ৳230 cash from the customer'), findsOneWidget);

    status = 'out_for_delivery';
    await tester.pump(const Duration(seconds: 11));
    await tester.pump();
    expect(find.text('COD amount due'), findsOneWidget);
    expect(find.textContaining('left to deliver on time'), findsOneWidget);
    expect(find.text('01700000001'), findsOneWidget);

    await tester.tap(find.text('Mark Delivered'));
    await tester.pumpAndSettle(const Duration(milliseconds: 100));
    expect(find.text('Customer code needed'), findsOneWidget);
    await tester.enterText(find.byType(TextField), '4821');
    await tester.pump();
    await tester.tap(find.text('Confirm'));
    await tester.pump();
    await tester.pump();
    expect(delivered, {'lat': 23.80, 'lng': 90.43, 'otp': '4821'});
    await tester.pumpWidget(const SizedBox());
  });
}

Future<Fix?> _farFix() async => (lat: 23.80, lng: 90.43, heading: -1.0, speed: -1.0);
