import 'dart:async';
import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:nexis_core/nexis_core.dart';
import 'package:nexis_manager/nexis_manager.dart';

const _manager = Session(token: 't', userId: 2, role: AppRole.manager, name: 'Rafi');

ApiClient _api(FutureOr<http.Response> Function(http.Request) handler, [Session? s = _manager]) => ApiClient(
      baseUrl: Uri.parse('https://api.test/api/v1/'),
      sessions: MemorySessionStore(s),
      httpClient: MockClient((r) async => handler(r)),
      sleep: (_) async {},
    );

http.Response _json(Object body, [int status = 200]) => http.Response(jsonEncode(body), status);

final _orders = [
  {
    'id': 41, 'status': 'pending_approval', 'mode': 'delivery', 'label': null, 'payment_method': 'bkash', 'total': '250.00',
    'created_at': DateTime.now().toIso8601String(), 'items': [{'name': 'Biryani', 'qty': 1}],
    'payment': {'id': 9, 'status': 'auto_matched', 'amount': '250.00', 'trx_id': 'BKX12345AB', 'sender_last4': '9999', 'sim_number': '01711111111'},
  },
  {
    'id': 42, 'status': 'pending_approval', 'mode': 'delivery', 'label': null, 'payment_method': 'cod', 'total': '180.00',
    'created_at': DateTime.now().toIso8601String(), 'items': [{'name': 'Khichuri', 'qty': 2}], 'payment': null,
  },
  {
    'id': 40, 'status': 'preparing', 'mode': 'delivery', 'label': null, 'payment_method': 'cod', 'total': '90.00',
    'created_at': DateTime.now().toIso8601String(), 'items': [{'name': 'Tea', 'qty': 3}], 'payment': null,
  },
];

Future<SessionController> _session([Session? s = _manager]) async {
  final c = SessionController(MemorySessionStore(s));
  await c.restore();
  return c;
}

void main() {
  testWidgets('queue shows TrxID details; approve confirms and posts the received amount', (tester) async {
    final posts = <String, Object?>{};
    final api = _api((r) {
      if (r.method == 'GET') return _json({'orders': _orders});
      posts[r.url.path] = r.body.isEmpty ? null : jsonDecode(r.body);
      return _json({'status': 'approved'});
    });
    await tester.pumpWidget(ManagerApp(api: api, session: await _session()));
    await tester.pumpAndSettle();

    expect(find.text('BKX12345AB'), findsOneWidget);
    expect(find.text('SMS on the SIM matched this TrxID'), findsOneWidget);
    expect(find.text('Tea'), findsNothing, reason: 'in-progress orders are on the other tab');

    await tester.tap(find.text('Approve'));
    await tester.pumpAndSettle();
    expect(find.text('Approve ৳250?'), findsOneWidget);
    await tester.tap(find.widgetWithText(FilledButton, 'Approve').last);
    await tester.pumpAndSettle();
    expect(posts['/api/v1/manager/orders/41/approve-trxid'], {'received_amount': '250.00'});

    await tester.tap(find.text('In progress'));
    await tester.pumpAndSettle();
    expect(find.text('3 × Tea'), findsOneWidget);
  });

  testWidgets('reject asks first and does nothing when backed out', (tester) async {
    final posts = <String>[];
    final api = _api((r) {
      if (r.method == 'GET') return _json({'orders': [_orders[1]]});
      posts.add(r.url.path);
      return _json({'status': 'cancelled'});
    });
    await tester.pumpWidget(ManagerApp(api: api, session: await _session()));
    await tester.pumpAndSettle();

    await tester.tap(find.text('Reject'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Back'));
    await tester.pumpAndSettle();
    expect(posts, isEmpty);

    await tester.tap(find.text('Reject'));
    await tester.pumpAndSettle();
    await tester.tap(find.widgetWithText(FilledButton, 'Reject'));
    await tester.pumpAndSettle();
    expect(posts, ['/api/v1/manager/orders/42/cancel']);
  });

  testWidgets('staff sign-in stores the manager session', (tester) async {
    final session = await _session(null);
    final api = _api((r) {
      if (r.url.path.endsWith('auth/staff/login')) {
        expect(jsonDecode(r.body), {'login': 'm@nexis.test', 'password': 'secret-pass', 'device': 'phone'});
        return _json({'token': 'abc', 'user': {'id': 2, 'name': 'Rafi', 'phone': null, 'role': 'manager'}});
      }
      return _json({'orders': []});
    }, null);
    await tester.pumpWidget(ManagerApp(api: api, session: session));
    await tester.enterText(find.widgetWithText(TextField, 'Email or phone'), 'm@nexis.test');
    await tester.enterText(find.widgetWithText(TextField, 'Password'), 'secret-pass');
    await tester.tap(find.widgetWithText(FilledButton, 'Sign in'));
    await tester.pumpAndSettle();

    expect(session.value?.role, AppRole.manager);
    expect(find.text('No orders waiting'), findsOneWidget);
  });
}
