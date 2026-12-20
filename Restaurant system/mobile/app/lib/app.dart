import 'package:flutter/material.dart';
import 'package:nexis_core/nexis_core.dart';
import 'package:nexis_customer/nexis_customer.dart';
import 'package:nexis_manager/nexis_manager.dart';
import 'package:nexis_rider/nexis_rider.dart';

import 'flavor.dart';

const apiBaseUrl = String.fromEnvironment('API_BASE_URL', defaultValue: 'http://10.0.2.2:8000/api/v1/');

Future<void> runNexisApp(Flavor flavor) async {
  WidgetsFlutterBinding.ensureInitialized();
  final store = await LocalStore.open();
  final sessions = SecureSessionStore();
  final api = ApiClient(baseUrl: Uri.parse(apiBaseUrl), sessions: sessions, appVersion: '${flavor.name}/${const String.fromEnvironment('APP_VERSION', defaultValue: '0.1.0+1')}');
  final session = SessionController(sessions, signedOut: api.signedOut, revoke: () => api.post('auth/logout'));
  await session.restore();
  if (flavor == Flavor.customer) return runApp(await CustomerApp.create(api: api, store: store, session: session));
  if (flavor == Flavor.rider) return runApp(RiderApp(api: api, session: session));
  if (flavor == Flavor.manager) {
    final printer = PrinterService(store, transportFor: transportForId);
    return runApp(ManagerApp(api: api, session: session, store: store, printer: printer));
  }
  runApp(KitchenApp(api: api, session: session));
}
