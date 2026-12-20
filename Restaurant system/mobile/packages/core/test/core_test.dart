import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:nexis_core/nexis_core.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

const _staff = Session(token: 'old', userId: 7, role: AppRole.kitchen);

typedef Handler = Future<http.Response> Function(http.Request req);

ApiClient _api(Handler handler, {SessionStore? sessions, TokenRefresher? refresh, List<Duration>? slept}) => ApiClient(
      baseUrl: Uri.parse('https://api.test/api/v1'),
      sessions: sessions ?? MemorySessionStore(_staff),
      httpClient: MockClient(handler),
      refresh: refresh,
      sleep: (d) async => slept?.add(d),
    );

http.Response _json(int status, Object body, [Map<String, String> headers = const {}]) =>
    http.Response(jsonEncode(body), status, headers: {'content-type': 'application/json', ...headers});

Future<LocalStore> _store() => LocalStore.open(factory: databaseFactoryFfi, path: '${Directory.systemTemp.createTempSync('nexis').path}/t.db');

class FakeTransport implements PrinterTransport {
  PrinterStatus next = PrinterStatus.ready;
  final written = <Uint8List>[];

  @override
  Future<PrinterStatus> status() async => next;

  @override
  Future<void> write(Uint8List bytes) async => written.add(bytes);

  @override
  Future<void> close() async {}
}

void main() {
  sqfliteFfiInit();

  group('ApiClient', () {
    test('retries 5xx with growing backoff, then returns the body', () async {
      var calls = 0;
      final slept = <Duration>[];
      final api = _api((req) async {
        expect(req.url.toString(), 'https://api.test/api/v1/system/manifest');
        expect(req.headers['Authorization'], 'Bearer old');
        return ++calls < 3 ? _json(503, {'message': 'down'}) : _json(200, {'setup_type': 'hybrid'});
      }, slept: slept);

      expect(await api.get('system/manifest'), {'setup_type': 'hybrid'});
      expect(calls, 3);
      expect(slept[1] > slept[0], isTrue);
    });

    test('does not retry validation errors', () async {
      var calls = 0;
      final api = _api((_) async {
        calls++;
        return _json(422, {'message': 'Wrong code.'});
      });
      await expectLater(api.post('auth/otp/verify', {}), throwsA(isA<ApiException>().having((e) => e.message, 'message', 'Wrong code.')));
      expect(calls, 1);
    });

    test('refreshes an expired token once and replays the request', () async {
      final sessions = MemorySessionStore(_staff);
      final api = _api((req) async => req.headers['Authorization'] == 'Bearer new' ? _json(200, {'ok': true}) : _json(401, {}),
          sessions: sessions, refresh: (_, _) async => 'new');

      expect(await api.get('kitchen/prep-sheet'), {'ok': true});
      expect((await sessions.read())!.token, 'new');
    });

    test('signs out when the token cannot be refreshed', () async {
      final sessions = MemorySessionStore(_staff);
      final api = _api((_) async => _json(401, {'message': 'Unauthenticated.'}), sessions: sessions);
      final signedOut = expectLater(api.signedOut, emits(null));

      await expectLater(api.get('me'), throwsA(isA<ApiException>()));
      await signedOut;
      expect(await sessions.read(), isNull);
    });

    test('reports offline after the last attempt', () async {
      final api = _api((_) async => throw const SocketException('no route'));
      await expectLater(api.get('me'), throwsA(isA<ApiOffline>()));
    });
  });

  group('Outbox', () {
    test('queues offline mutations and replays them in order with the same idempotency key', () async {
      final store = await _store();
      var online = false;
      final seen = <String>[];
      final api = _api((req) async {
        if (!online) throw const SocketException('offline');
        seen.add('${req.method} ${req.url.path} ${req.headers['Idempotency-Key']}');
        return req.url.path.endsWith('/bad') ? _json(422, {'message': 'Order already picked up.'}) : _json(200, {});
      });
      final outbox = Outbox(store, api);

      expect(await outbox.send('POST', 'kitchen/orders/1/status', body: {'status': 'preparing'}), isNull);
      await outbox.send('POST', 'kitchen/orders/1/bad');
      await outbox.send('POST', 'kitchen/orders/2/status', body: {'status': 'preparing'});
      expect(await outbox.pendingCount(), 3);
      final key = (await store.db.query('pending_mutations', orderBy: 'id')).first['idempotency_key'];

      online = true;
      expect(await outbox.flush(), 2);
      expect(seen.map((s) => s.split(' ')[1]).toList(), ['/api/v1/kitchen/orders/1/status', '/api/v1/kitchen/orders/1/bad', '/api/v1/kitchen/orders/2/status']);
      expect(seen.first.endsWith(key as String), isTrue);
      expect(await outbox.pendingCount(), 0);
      expect((await outbox.failed()).single['last_error'], 'Order already picked up.');
    });

    test('backs off and keeps order when still offline', () async {
      final store = await _store();
      var now = DateTime(2026, 12, 19, 12);
      final api = _api((_) async => throw const SocketException('offline'));
      final outbox = Outbox(store, api, clock: () => now);
      await outbox.enqueue('POST', 'a');
      await outbox.enqueue('POST', 'b');

      expect(await outbox.flush(), 0);
      final rows = await store.db.query('pending_mutations', orderBy: 'id');
      expect([rows[0]['attempts'], rows[1]['attempts']], [1, 0]);
      expect(rows[0]['next_attempt_at'] as int, greaterThan(now.millisecondsSinceEpoch));
    });
  });

  test('manifest falls back to the cached copy offline', () async {
    final store = await _store();
    var online = true;
    final api = _api((_) async => online ? _json(200, {'setup_type': 'hybrid', 'mfs_mode': 'trxid'}) : throw const SocketException('x'));
    final repo = ManifestRepository(api, store);

    expect((await repo.load()).isHybrid, isTrue);
    online = false;
    final cached = await repo.load();
    expect([cached.isHybrid, cached.trxIdEnabled], [true, true]);
  });

  test('402 ordering_paused is typed, not retried, and the manifest reports the licence', () async {
    var calls = 0;
    final api = _api((req) async {
      calls++;
      return req.url.path.endsWith('manifest')
          ? _json(200, {'license_status': 'read_only_locked', 'plan_tier': 'pro_hybrid', 'paid_until': '2026-12-31', 'maps_provider': 'google'})
          : _json(402, {'error': 'ordering_paused'});
    });

    await expectLater(api.post('orders', {}), throwsA(isA<OrderingPaused>()));
    expect(calls, 1);
    final m = await ManifestRepository(api, await _store()).load();
    expect([m.orderingPaused, m.planTier, m.mapsProvider, m.paidUntil], [true, 'pro_hybrid', 'google', DateTime(2026, 12, 31)]);
  });

  test('export download saves under the given folder only', () async {
    final api = _api((req) async {
      expect([req.url.path, req.url.queryParameters['format']], ['/api/v1/owner/export/ledger', 'csv']);
      return http.Response('entry_id,debit\n1,10.00\n', 200, headers: {'content-disposition': 'attachment; filename=../../ledger-20261220.csv'});
    });
    final dir = Directory.systemTemp.createTempSync('nexis-export');

    final file = await ExportDownloader(api).save('ledger', 'csv', dir);
    expect(file.parent.path, dir.path);
    expect(file.path.endsWith('ledger-20261220.csv'), isTrue);
    expect(await file.readAsString(), startsWith('entry_id,debit'));
    expect(() => ExportDownloader(api).save('payroll', 'csv', dir), throwsArgumentError);
  });

  group('ESC/POS', () {
    test('wraps words to the paper width and right-aligns amounts', () {
      expect(EscPos.wrap('Chicken Biryani with extra raita', 12), ['Chicken', 'Biryani with', 'extra raita']);
      expect(EscPos.wrap('ABCDEFGHIJKLMN', 5), ['ABCDE', 'FGHIJ', 'KLMN']);

      final bytes = (EscPos(PaperWidth.mm58)..row('2 x Biryani', '440')).build();
      final line = latin1.decode(bytes.sublist(2, bytes.length - 1));
      expect(line.length, 32);
      expect(line, endsWith(' 440'));
    });

    test('KOT slip starts with init, ends with a cut and masks non-ASCII', () {
      final b = kotSlip(width: PaperWidth.mm80, orderId: 42, brand: 'Biryani Box', at: DateTime(2026, 12, 19, 13, 5),
          lines: const [SlipLine('Kacchi', 2, options: ['No onion'])], label: 'SUBSCRIPTION', note: 'বেশি ঝাল');
      final text = latin1.decode(b);
      expect(b.sublist(0, 2), [0x1b, 0x40]);
      expect(b.sublist(b.length - 4), [0x1d, 0x56, 0x42, 0x03]);
      expect(text, contains('KOT #42'));
      expect(text, contains('2 x Kacchi'));
      expect(text, contains('+ No onion'));
      expect(text, contains('NOTE: ???? ???'));
    });

    test('paper sensor status', () {
      expect(paperOutFromStatus(0x12), isFalse);
      expect(paperOutFromStatus(0x72), isTrue);
    });
  });

  group('PrinterService', () {
    test('holds slips through paper-out, alerts, then prints once and flags kot_printed', () async {
      final store = await _store();
      var now = DateTime(2026, 12, 19, 12);
      final kitchen = FakeTransport()..next = PrinterStatus.paperOut;
      final counter = FakeTransport();
      final service = PrinterService(store, transportFor: (p) => p == 'lan:10.0.0.5' ? kitchen : counter, clock: () => now);
      final alerts = <PrintAlert>[];
      service.alerts.listen(alerts.add);

      final kot = await service.enqueue(kind: SlipKind.kot, orderId: 1, printer: 'lan:10.0.0.5', bytes: Uint8List.fromList([1]));
      expect(await service.enqueue(kind: SlipKind.kot, orderId: 1, printer: 'lan:10.0.0.5', bytes: Uint8List.fromList([9])), kot);
      await service.enqueue(kind: SlipKind.kot, orderId: 2, printer: 'lan:10.0.0.5', bytes: Uint8List.fromList([2]));
      await service.enqueue(kind: SlipKind.bag, orderId: 1, printer: 'bt:AA', bytes: Uint8List.fromList([3]));

      expect(await service.drain(), 1); // bag slip on the other printer still prints
      await Future<void>.delayed(Duration.zero);
      expect(alerts.single.status, PrinterStatus.paperOut);
      expect(await service.isPrinted(SlipKind.kot, 1), isFalse);
      expect(await service.drain(), 0); // backing off

      kitchen.next = PrinterStatus.ready;
      now = now.add(const Duration(minutes: 3));
      expect(await service.drain(), 2);
      expect(kitchen.written.map((b) => b.first), [1, 2]);
      expect(await service.isPrinted(SlipKind.kot, 1), isTrue);
      expect(await service.drain(), 0);

      await service.reprint(kot);
      expect(await service.drain(), 1);
    });

    test('maps printer ids to transports', () {
      expect(transportForId('lan:192.168.1.50'), isA<LanTransport>().having((t) => t.port, 'port', 9100));
      expect(transportForId('lan:192.168.1.50:9101'), isA<LanTransport>().having((t) => t.port, 'port', 9101));
      expect(transportForId('bt:AA:BB:CC:DD:EE:FF'), isA<BluetoothTransport>().having((t) => t.mac, 'mac', 'AA:BB:CC:DD:EE:FF'));
      expect(transportForId('usb:1002'), isA<UsbTransport>());
    });
  });

  test('poller runs on wake and survives a failing tick', () async {
    var runs = 0;
    final poller = Poller(() async {
      if (++runs == 1) throw const SocketException('offline');
    });
    await poller.wake();
    await poller.wake();
    expect(runs, 2);
  });

  testWidgets('role guard and alarm banner', (tester) async {
    final session = SessionController(MemorySessionStore());
    Widget app() => MaterialApp(
        home: RoleGuard(session: session, allowed: const {AppRole.kitchen}, signIn: const Text('sign in'),
            child: const Scaffold(body: AlarmBanner(level: AlarmLevel.red, message: 'Rice below red line'))));

    await tester.pumpWidget(app());
    expect(find.text('sign in'), findsOneWidget);

    await session.signIn(const Session(token: 't', userId: 1, role: AppRole.rider));
    await tester.pump();
    expect(find.textContaining('not for rider'), findsOneWidget);

    await session.signIn(_staff);
    await tester.pump();
    expect(find.text('Rice below red line'), findsOneWidget);
    expect(AlarmLevel.fromTier('amber'), AlarmLevel.amber);
  });

  test('sign out revokes the token on the server, and still signs out when offline', () async {
    final sessions = MemorySessionStore(_staff);
    final seen = <String>[];
    final api = _api((req) async {
      seen.add('${req.method} ${req.url.path} ${req.headers['authorization']}');
      return http.Response('', 204);
    }, sessions: sessions);
    final session = SessionController(sessions, signedOut: api.signedOut, revoke: () => api.post('auth/logout'));
    await session.restore();
    await session.signOut();
    expect(seen, ['POST /api/v1/auth/logout Bearer old']);
    expect(session.value, isNull);
    expect(await sessions.read(), isNull);

    final offlineStore = MemorySessionStore(_staff);
    final offline = SessionController(offlineStore, revoke: () async => throw const SocketException('no network'));
    await offline.restore();
    await offline.signOut();
    expect(offline.value, isNull);
    expect(await offlineStore.read(), isNull);
  });
}
