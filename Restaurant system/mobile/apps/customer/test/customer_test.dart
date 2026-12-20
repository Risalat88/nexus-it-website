import 'dart:convert';
import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:nexis_core/nexis_core.dart';
import 'package:nexis_customer/src/customer_scope.dart';
import 'package:nexis_customer/src/screens/checkout_screen.dart';
import 'package:nexis_customer/src/screens/combo_builder_sheet.dart';
import 'package:nexis_customer/src/tracker_map.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

Future<LocalStore> _store() => LocalStore.open(factory: databaseFactoryFfi, path: '${Directory.systemTemp.createTempSync('nexis').path}/t.db');

final _bowl = {
  'menu_item_id': 4, 'brand': 'Fit Bowls', 'name': 'Custom Combo', 'price': '180.00', 'kcal': 0, 'protein_g': 0.0,
  'combo_groups': [
    {'combo_group_id': 1, 'name': 'Base', 'min': 1, 'max': 1, 'options': [
      {'combo_option_id': 11, 'name': 'Rice', 'extra_price': '0.00', 'kcal': 200, 'protein_g': 4.0, 'sold_out': false},
      {'combo_option_id': 12, 'name': 'Quinoa', 'extra_price': '30.00', 'kcal': 220, 'protein_g': 8.0, 'sold_out': false},
    ]},
    {'combo_group_id': 2, 'name': 'Sides', 'min': 2, 'max': 2, 'options': [
      {'combo_option_id': 21, 'name': 'Salad', 'extra_price': '0.00', 'kcal': 40, 'protein_g': 2.0, 'sold_out': false},
      {'combo_option_id': 22, 'name': 'Dal', 'extra_price': '0.00', 'kcal': 120, 'protein_g': 8.0, 'sold_out': false},
      {'combo_option_id': 23, 'name': 'Egg', 'extra_price': '15.00', 'kcal': 80, 'protein_g': 7.0, 'sold_out': false},
    ]},
  ],
};

void main() {
  sqfliteFfiInit();

  test('basket and addresses survive a restart', () async {
    final store = await _store();
    Basket(store)
      ..add(BasketLine(key: '1', menuItemId: 1, name: 'Biryani', brand: 'Biryani Box', unit: 220))
      ..add(BasketLine(key: '1', menuItemId: 1, name: 'Biryani', brand: 'Biryani Box', unit: 220))
      ..add(BasketLine(key: '4:12', menuItemId: 4, name: 'Bowl', brand: 'Fit Bowls', unit: 210, comboOptionIds: [12]))
      ..setPiggyback(9);
    AddressBook(store).save(const Address(id: 1, label: 'Home', lat: 23.78, lng: 90.41, zoneId: 2));
    await Future<void>.delayed(const Duration(milliseconds: 200));

    final basket = Basket(store);
    final book = AddressBook(store);
    await Future.wait([basket.load(), book.load()]);
    expect([basket.count, basket.subtotal, basket.piggybackCalendarId], [3, 650, 9]);
    expect(basket.toOrderItems(), [
      {'menu_item_id': 1, 'qty': 2},
      {'menu_item_id': 4, 'qty': 1, 'combo_option_ids': [12]},
    ]);
    expect(book.selected?.label, 'Home');
  });

  testWidgets('combo builder enforces pick limits and totals price, kcal and protein', (tester) async {
    BasketLine? added;
    await tester.pumpWidget(MaterialApp(
      home: Builder(
        builder: (context) => TextButton(
          onPressed: () async => added = await showModalBottomSheet<BasketLine>(context: context, isScrollControlled: true, builder: (_) => ComboBuilderSheet(item: _bowl)),
          child: const Text('open'),
        ),
      ),
    ));
    await tester.tap(find.text('open'));
    await tester.pumpAndSettle();

    FilledButton add() => tester.widget<FilledButton>(find.byType(FilledButton));
    expect(add().onPressed, isNull);

    await tester.tap(find.textContaining('Rice'));
    await tester.tap(find.textContaining('Quinoa')); // single pick group: replaces Rice
    await tester.tap(find.textContaining('Salad'));
    await tester.tap(find.textContaining('Egg'));
    await tester.tap(find.textContaining('Dal')); // max 2: ignored
    await tester.pump();

    expect(find.text('≈ 340 kcal · 17 g protein'), findsOneWidget);
    expect(find.text('Add · ৳225'), findsOneWidget);
    await tester.tap(find.text('Add · ৳225'));
    await tester.pumpAndSettle();
    expect(added?.comboOptionIds, [12, 21, 23]);
    expect(added?.key, '4:12,21,23');
  });

  test('tracker map falls back to OpenStreetMap until a Google adapter is registered', () {
    expect(TrackerMapAdapter.forProvider('google'), isA<OsmMapAdapter>());
    expect(TrackerMapAdapter.forProvider(null), isA<OsmMapAdapter>());
  });

  for (final (mode, shows, hides, licence) in [
    ('trxid', ['bKash (Send Money)', 'Nagad (Send Money)', 'Place order'], ['Coming soon'], 'active'),
    ('official_api', ['Coming soon'], ['bKash (Send Money)'], 'active'),
    ('trxid', ['Online ordering temporarily paused. You can still track your orders.', 'Online ordering paused'], ['Place order'], 'read_only_locked'),
  ]) {
    testWidgets('checkout follows manifest mfs_mode=$mode, licence=$licence', (tester) async {
      tester.view.physicalSize = const Size(2400, 4800); // 800x1600 logical at DPR 3
      addTearDown(tester.view.resetPhysicalSize);
      final store = (await tester.runAsync(_store))!;
      final api = ApiClient(
        baseUrl: Uri.parse('https://api.test/api/v1/'),
        sessions: MemorySessionStore(const Session(token: 't', userId: 1, role: AppRole.customer, phone: '01700000001')),
        httpClient: MockClient((req) async => http.Response(
            jsonEncode(req.url.path.endsWith('manifest')
                ? {'setup_type': 'mobile_only', 'mfs_mode': mode, 'license_status': licence}
                : {'zones': [{'id': 2, 'name': 'Gulshan', 'base_fee': '50.00', 'sla_minutes': 30}]}),
            200)),
      );
      final basket = Basket(store)..lines = [BasketLine(key: '1', menuItemId: 1, name: 'Biryani', brand: 'Biryani Box', unit: 220)];
      final addresses = AddressBook(store)..all = [const Address(id: 1, label: 'Home', lat: 23.78, lng: 90.41, zoneId: 2)];

      await tester.pumpWidget(CustomerScope(
        api: api, store: store, session: SessionController(MemorySessionStore()), manifest: ManifestRepository(api, store),
        basket: basket, addresses: addresses,
        child: const MaterialApp(home: CheckoutScreen()),
      ));
      await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 300)));
      await tester.pump();

      for (final t in shows) {
        expect(find.text(t), findsOneWidget, reason: t);
      }
      for (final t in hides) {
        expect(find.text(t), findsNothing, reason: t);
      }
      expect(find.text('৳270'), findsOneWidget); // 220 food + 50 Gulshan delivery
      final place = tester.widget<FilledButton>(find.ancestor(of: find.textContaining(RegExp('Place order|ordering paused')), matching: find.byType(FilledButton)));
      expect(place.onPressed == null, licence == 'read_only_locked');
    });
  }
}
