import 'package:flutter/material.dart';
import 'package:nexis_core/nexis_core.dart';

import 'gps_broadcaster.dart';
import 'screens/active_delivery_screen.dart';
import 'screens/gigs_tab.dart';
import 'screens/wallet_tab.dart';

class RiderScope extends InheritedWidget {
  const RiderScope({super.key, required this.api, required this.session, required this.gps, required super.child});

  final ApiClient api;
  final SessionController session;
  final GpsBroadcaster gps;

  static RiderScope of(BuildContext context) => context.dependOnInheritedWidgetOfExactType<RiderScope>()!;

  @override
  bool updateShouldNotify(RiderScope old) => false;
}

class RiderApp extends StatelessWidget {
  const RiderApp({super.key, required this.api, required this.session, this.gps});

  final ApiClient api;
  final SessionController session;
  final GpsBroadcaster? gps;

  @override
  Widget build(BuildContext context) => RiderScope(
        api: api,
        session: session,
        gps: gps ?? GpsBroadcaster(api),
        child: MaterialApp(
          title: 'Nexis Rider',
          theme: nexisTheme(Brightness.light),
          darkTheme: nexisTheme(Brightness.dark),
          home: RoleGuard(
            session: session,
            allowed: const {AppRole.rider},
            signIn: SignInScreen(api: api, session: session, title: 'Nexis Rider'),
            child: const RiderHome(),
          ),
        ),
      );
}

class RiderHome extends StatefulWidget {
  const RiderHome({super.key});

  @override
  State<RiderHome> createState() => _RiderHomeState();
}

class _RiderHomeState extends State<RiderHome> {
  int _tab = 0;
  Map<String, dynamic>? _me;
  List<Map<String, dynamic>> _gigs = [];
  bool _switching = false;
  late final _poller = Poller(_refresh);

  bool get _verified => _me?['kyc_status'] == 'verified';

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _poller.start());
  }

  @override
  void dispose() {
    _poller.stop();
    super.dispose();
  }

  Future<void> _refresh() async {
    final api = RiderScope.of(context).api;
    final me = await api.get('rider/me');
    final gigs = me['kyc_status'] == 'verified' && me['is_online'] == true ? (await api.get('rider/gigs'))['orders'] as List : const [];
    if (mounted) {
      setState(() {
        _me = me;
        _gigs = gigs.cast<Map<String, dynamic>>();
      });
    }
  }

  Future<void> _setOnline(bool online) async {
    setState(() => _switching = true);
    final api = RiderScope.of(context).api;
    await attempt(context, () => api.post('rider/online', {'online': online}));
    if (!mounted) return;
    await attempt(context, _refresh);
    if (mounted) setState(() => _switching = false);
  }

  Future<void> _open(int orderId) async {
    await Navigator.push(context, MaterialPageRoute<void>(builder: (_) => ActiveDeliveryScreen(orderId: orderId)));
    await _poller.wake();
  }

  @override
  Widget build(BuildContext context) {
    final me = _me;
    final active = (me?['active_orders'] as List? ?? []).cast<Map<String, dynamic>>();
    return Scaffold(
      appBar: AppBar(
        title: const Text('Nexis Rider'),
        actions: [IconButton(tooltip: 'Sign out', icon: const Icon(Icons.logout), onPressed: RiderScope.of(context).session.signOut)],
      ),
      body: me == null
          ? const Center(child: CircularProgressIndicator())
          : !_verified
              ? _KycNotice(status: me['kyc_status'] as String)
              : Column(children: [
                  _StatusCard(me: me, switching: _switching, onOnline: _setOnline),
                  for (final o in active)
                    MaterialBanner(
                      backgroundColor: Colors.green.shade50,
                      leading: const Icon(Icons.delivery_dining),
                      content: Text('Order #${o['order_id']} · ${(o['status'] as String).replaceAll('_', ' ')}'),
                      actions: [TextButton(onPressed: () => _open(o['order_id'] as int), child: const Text('Open'))],
                    ),
                  Expanded(
                    child: _tab == 0
                        ? GigsTab(me: me, gigs: _gigs, onClaimed: _open, onRefresh: _refresh)
                        : WalletTab(me: me, onRedeemed: _poller.wake),
                  ),
                ]),
      bottomNavigationBar: _verified
          ? NavigationBar(
              selectedIndex: _tab,
              onDestinationSelected: (i) => setState(() => _tab = i),
              destinations: const [
                NavigationDestination(icon: Icon(Icons.list_alt), label: 'Gigs'),
                NavigationDestination(icon: Icon(Icons.account_balance_wallet), label: 'Wallet & meals'),
              ],
            )
          : null,
    );
  }
}

class _KycNotice extends StatelessWidget {
  const _KycNotice({required this.status});

  final String status;

  @override
  Widget build(BuildContext context) => Center(
        child: Padding(
          padding: const EdgeInsets.all(32),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            Icon(status == 'rejected' ? Icons.gpp_bad : Icons.hourglass_top, size: 56, color: status == 'rejected' ? Colors.red.shade700 : Colors.amber.shade800),
            const SizedBox(height: 16),
            Text(status == 'rejected' ? 'KYC rejected' : 'KYC under review', style: Theme.of(context).textTheme.titleLarge),
            const SizedBox(height: 8),
            Text(
              status == 'rejected' ? 'Please contact the restaurant manager to resubmit your documents.' : 'You can take deliveries once the manager verifies your documents.',
              textAlign: TextAlign.center,
            ),
          ]),
        ),
      );
}

/// Online switch and how much COD cash the rider can still carry: min(deposit, cap) less COD already in hand.
class _StatusCard extends StatelessWidget {
  const _StatusCard({required this.me, required this.switching, required this.onOnline});

  final Map<String, dynamic> me;
  final bool switching;
  final ValueChanged<bool> onOnline;

  @override
  Widget build(BuildContext context) {
    final deposit = asDouble(me['cod_deposit_balance']);
    final cap = asDouble(me['cod_cap']);
    final limit = deposit < cap ? deposit : cap;
    final headroom = asDouble(me['cod_headroom']);
    final used = limit <= 0 ? 1.0 : ((limit - headroom) / limit).clamp(0.0, 1.0);
    final online = me['is_online'] == true;
    return Card(
      margin: const EdgeInsets.all(12),
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            title: Text(online ? 'Online' : 'Offline', style: const TextStyle(fontWeight: FontWeight.bold)),
            subtitle: Text(online ? 'Receiving gigs' : 'Go online to see gigs'),
            secondary: Chip(avatar: const Icon(Icons.verified, size: 18), label: const Text('KYC verified'), backgroundColor: Colors.green.shade50),
            value: online,
            onChanged: switching ? null : onOnline,
          ),
          Text('COD you can still carry: ${money(headroom)} of ${money(limit)}'),
          const SizedBox(height: 6),
          Semantics(
            label: 'COD limit used ${(used * 100).round()} percent',
            child: LinearProgressIndicator(
              value: used,
              minHeight: 10,
              borderRadius: BorderRadius.circular(5),
              color: used >= 0.9 ? Colors.red.shade700 : used >= 0.7 ? Colors.amber.shade800 : Colors.green.shade700,
            ),
          ),
          const SizedBox(height: 4),
          Text('Security deposit ${money(deposit)} · cash cap ${money(cap)}', style: Theme.of(context).textTheme.bodySmall),
        ]),
      ),
    );
  }
}
