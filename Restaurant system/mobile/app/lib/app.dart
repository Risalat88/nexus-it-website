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
  if (flavor == Flavor.manager) return runApp(ManagerApp(api: api, session: session));
  final outbox = Outbox(store, api);
  final manifest = ManifestRepository(api, store);

  runApp(MaterialApp(
    title: flavor.title,
    theme: nexisTheme(Brightness.light),
          darkTheme: nexisTheme(Brightness.dark),
    home: RoleGuard(
      session: session,
      allowed: flavor.roles,
      signIn: StaffSignInScreen(api: api, session: session, title: flavor.title),
      child: _Home(flavor: flavor, manifest: manifest, outbox: outbox, session: session),
    ),
  ));
}

class _Home extends StatefulWidget {
  const _Home({required this.flavor, required this.manifest, required this.outbox, required this.session});

  final Flavor flavor;
  final SessionController session;
  final ManifestRepository manifest;
  final Outbox outbox;

  @override
  State<_Home> createState() => _HomeState();
}

class _HomeState extends State<_Home> with WidgetsBindingObserver {
  late final Poller _poller = Poller(_flush);
  Manifest? _manifest;
  int _pending = 0;
  DateTime? _syncedAt;

  Future<int> _flush() async {
    final sent = await widget.outbox.flush();
    final pending = await widget.outbox.pendingCount();
    if (mounted) {
      setState(() {
        _pending = pending;
        _syncedAt = DateTime.now();
      });
    }
    return sent;
  }

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _poller.start();
    widget.manifest.load().then((m) => mounted ? setState(() => _manifest = m) : null, onError: (_) {});
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) =>
      state == AppLifecycleState.resumed ? _poller.start() : _poller.stop();

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _poller.stop();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context);
    final m = _manifest;
    final name = widget.session.value?.name;
    return Scaffold(
      appBar: AppBar(title: Text(widget.flavor.title), actions: [
        IconButton(tooltip: 'Sign out', icon: const Icon(Icons.logout), onPressed: widget.session.signOut),
      ]),
      body: RefreshIndicator(
        onRefresh: () async {
          await _flush();
          final fresh = await widget.manifest.load();
          if (mounted) setState(() => _manifest = fresh);
        },
        child: ListView(padding: const EdgeInsets.all(16), children: [
          Text(name == null ? 'Welcome' : 'Hi, $name', style: t.textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.w800)),
          const SizedBox(height: 16),
          if (m == null)
            const Padding(padding: EdgeInsets.all(32), child: Center(child: CircularProgressIndicator()))
          else ...[
            _Tile(icon: Icons.devices, label: 'Setup', value: m.isHybrid ? 'Hybrid (Restaurant PC + apps)' : 'Mobile only'),
            _Tile(icon: Icons.payments_outlined, label: 'bKash / Nagad', value: m.trxIdEnabled ? 'TrxID approval' : 'Official API'),
            _Tile(
              icon: _pending == 0 ? Icons.cloud_done_outlined : Icons.cloud_upload_outlined,
              label: 'Uploads',
              value: _pending == 0 ? 'All saved to the server' : '$_pending waiting to upload',
              warn: _pending > 0,
            ),
            if (_syncedAt != null)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Text('Last checked ${TimeOfDay.fromDateTime(_syncedAt!).format(context)} · pull down to refresh',
                    style: t.textTheme.bodySmall?.copyWith(color: t.colorScheme.onSurfaceVariant)),
              ),
          ],
        ]),
      ),
    );
  }
}

class _Tile extends StatelessWidget {
  const _Tile({required this.icon, required this.label, required this.value, this.warn = false});

  final IconData icon;
  final String label;
  final String value;
  final bool warn;

  @override
  Widget build(BuildContext context) {
    final c = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: Card(
        child: ListTile(
          contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 6),
          leading: CircleAvatar(backgroundColor: warn ? c.tertiaryContainer : c.primaryContainer, child: Icon(icon, color: warn ? c.onTertiaryContainer : c.onPrimaryContainer)),
          title: Text(label, style: TextStyle(color: c.onSurfaceVariant, fontSize: 13)),
          subtitle: Text(value, style: TextStyle(color: c.onSurface, fontSize: 16, fontWeight: FontWeight.w600)),
        ),
      ),
    );
  }
}
