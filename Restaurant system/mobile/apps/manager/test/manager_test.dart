import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:nexis_core/nexis_core.dart';
import 'package:nexis_manager/nexis_manager.dart';
import 'package:nexis_manager/src/ops_widgets.dart';
import 'package:nexis_manager/src/stock_tab.dart';
import 'package:nexis_manager/src/desk_data.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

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

    await tester.tap(find.text('Approve & Print KOT'));
    await tester.pumpAndSettle();
    expect(find.text('Approve ৳250?'), findsOneWidget);
    await tester.tap(find.widgetWithText(FilledButton, 'Approve').last);
    await tester.pumpAndSettle();
    expect(posts['/api/v1/manager/orders/41/approve-trxid'], {'received_amount': '250.00'});

    await tester.tap(find.textContaining('In progress'));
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

  testWidgets('Accept & Print KOT accepts, then hands the order to the printer hook', (tester) async {
    final posts = <String>[];
    Map<String, dynamic>? printed;
    final api = _api((r) {
      posts.add(r.url.path);
      return _json({'status': 'accepted'});
    });
    await tester.pumpWidget(MaterialApp(
      home: Scaffold(body: OrderCard(order: _orders[1], api: api, onDone: () async {}, onAccepted: (o) async => printed = o)),
    ));
    await tester.tap(find.text('Accept & Print KOT'));
    await tester.pumpAndSettle();
    expect(posts, ['/api/v1/manager/orders/42/accept']);
    expect(printed?['id'], 42);
  });

  testWidgets('with mfs_mode=official_api the card shows no TrxID approval', (tester) async {
    await tester.pumpWidget(MaterialApp(
      home: Scaffold(body: OrderCard(order: _orders[0], api: _api((_) => _json({})), onDone: () async {}, trxIdEnabled: false)),
    ));
    expect(find.text('BKX12345AB'), findsNothing);
    expect(find.text('Approve & Print KOT'), findsNothing);
    expect(find.text('Paid online: waiting for the payment gateway to confirm.'), findsOneWidget);
  });

  testWidgets('Publish Live Stock sends each dish with a recipe, skipping ones without', (tester) async {
    Object? published;
    final api = _api((r) {
      if (r.url.path.endsWith('manager/capacity')) {
        return _json({
          'items': [
            {'menu_item_id': 1, 'name': 'Biryani', 'max_portions': 40, 'bottleneck': {'raw_ingredient_id': 3, 'name': 'Rice'}, 'subscription_reserved_qty': 5, 'suggested_on_demand_qty': 30},
            {'menu_item_id': 2, 'name': 'Tea', 'max_portions': null, 'bottleneck': null, 'subscription_reserved_qty': 0, 'suggested_on_demand_qty': null},
          ],
        });
      }
      if (r.url.path.endsWith('quotas/publish')) published = jsonDecode(r.body);
      return _json({'tables': {}, 'cursor': 'c'});
    });
    await tester.pumpWidget(MaterialApp(home: Scaffold(body: StockTab(api: api, desk: DeskData(api)))));
    await tester.pumpAndSettle();
    expect(find.textContaining('Limited by Rice'), findsOneWidget);
    expect(find.textContaining('No recipe'), findsOneWidget);
    await tester.tap(find.text('Publish Live Stock'));
    await tester.pumpAndSettle();
    expect((published as Map)['items'], [{'menu_item_id': 1, 'on_demand_qty': 30}]);
  });

  test('a KOT is queued once per order on the configured printer', () async {
    sqfliteFfiInit();
    final store = await LocalStore.open(factory: databaseFactoryFfi, path: '${Directory.systemTemp.createTempSync('nexis').path}/t.db');
    final settings = PrinterSettings(store);
    final service = PrinterService(store, transportFor: (_) => _Offline());
    expect(await settings.printKot(service, {..._orders[1], 'brand': 'Biryani Box'}), isFalse, reason: 'no printer set up');
    await settings.save('bt:AA:BB:CC:DD:EE:FF', PaperWidth.mm58);
    await settings.printKot(service, {..._orders[1], 'brand': 'Biryani Box'});
    await settings.printKot(service, {..._orders[1], 'brand': 'Biryani Box'});
    final jobs = await service.pending();
    expect(jobs.map((j) => (j['order_id'], j['printer'])), [(42, 'bt:AA:BB:CC:DD:EE:FF')]);
  });

  testWidgets('kitchen filters by station and hands over with the rider PIN', (tester) async {
    final posts = <String, Object?>{};
    final api = _api((r) {
      if (r.method == 'POST') {
        posts[r.url.path] = jsonDecode(r.body);
        return _json({'status': 'picked_up'});
      }
      return _json({
        'cursor': 'c',
        'tables': {
          'menu_items': [{'id': 1, 'name': 'Kebab', 'station': 'grill'}, {'id': 2, 'name': 'Chowmein', 'station': 'wok'}],
          'orders': [
            {'id': 50, 'status': 'accepted', 'accepted_at': DateTime.now().toIso8601String(), 'items': [
              {'menu_item_id': 1, 'name': 'Kebab', 'qty': 2}, {'menu_item_id': 2, 'name': 'Chowmein', 'qty': 1},
            ]},
            {'id': 51, 'status': 'ready_for_pickup', 'items': [{'menu_item_id': 2, 'name': 'Chowmein', 'qty': 1}]},
          ],
        },
      });
    }, const Session(token: 't', userId: 3, role: AppRole.kitchen));
    await tester.pumpWidget(KitchenApp(api: api, session: await _session(const Session(token: 't', userId: 3, role: AppRole.kitchen))));
    await tester.pumpAndSettle();
    expect(find.text('2 × Kebab'), findsOneWidget);
    await tester.tap(find.widgetWithText(ChoiceChip, 'Wok'));
    await tester.pumpAndSettle();
    expect(find.text('2 × Kebab'), findsNothing);
    expect(find.text('1 × Chowmein'), findsOneWidget);

    await tester.tap(find.text('Handover'));
    await tester.pumpAndSettle();
    await tester.enterText(find.widgetWithText(TextField, 'PIN'), '4821');
    await tester.tap(find.byTooltip('Hand over order 51'));
    await tester.pumpAndSettle();
    expect(posts['/api/v1/kitchen/orders/51/handover'], {'pin': '4821'});
  });
}

class _Offline implements PrinterTransport {
  @override
  Future<PrinterStatus> status() async => PrinterStatus.offline;

  @override
  Future<void> write(Uint8List bytes) => throw PrinterException(PrinterStatus.offline, 'offline');

  @override
  Future<void> close() async {}
}
