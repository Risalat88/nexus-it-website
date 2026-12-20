import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:nexis_core/nexis_core.dart';

import '../common.dart';
import '../customer_scope.dart';
import 'addresses_screen.dart';
import 'tracker_screen.dart';

class CheckoutScreen extends StatefulWidget {
  const CheckoutScreen({super.key});

  @override
  State<CheckoutScreen> createState() => _CheckoutScreenState();
}

class _CheckoutScreenState extends State<CheckoutScreen> {
  Manifest? _manifest;
  List<Map<String, dynamic>> _zones = [];
  String _pay = 'cod';
  bool _busy = false;
  Map<String, dynamic>? _mfs; // set once a bKash/Nagad order is waiting for its TrxID
  final _trx = TextEditingController();
  final _last4 = TextEditingController();

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) async {
      final scope = CustomerScope.of(context);
      final (manifest, zones) = await (attempt(context, scope.manifest.load), attempt(context, () => scope.api.get('delivery-zones'))).wait;
      if (!mounted) return;
      setState(() {
        _manifest = manifest;
        _zones = ((zones?['zones'] as List?) ?? []).cast<Map<String, dynamic>>();
      });
    });
  }

  double _fee(Basket basket, Address? address) {
    if (basket.piggybackCalendarId != null || address == null) return 0;
    return asDouble(_zones.where((z) => z['id'] == address.zoneId).firstOrNull?['base_fee']);
  }

  Future<void> _place(CustomerScope scope) async {
    final address = scope.addresses.selected!;
    setState(() => _busy = true);
    final order = await attempt(context, () => scope.api.post('orders', {
          'items': scope.basket.toOrderItems(),
          'payment_method': _pay,
          'delivery_zone_id': address.zoneId,
          'drop_lat': address.lat,
          'drop_lng': address.lng,
          'subscription_calendar_id': scope.basket.piggybackCalendarId,
        }));
    if (order == null || !mounted) return setState(() => _busy = false);
    scope.basket.clear();
    final orderId = order['order_id'] as int;
    if (_pay == 'cod') return _track(orderId);

    final mfs = await attempt(context, () => scope.api.post('checkout/mfs', {'order_id': orderId, 'provider': _pay, 'phone': scope.session.value?.phone}));
    if (!mounted) return;
    setState(() {
      _busy = false;
      _mfs = mfs == null ? null : {...mfs, 'order_id': orderId};
    });
    if (mfs == null) _track(orderId); // order exists; the tracker shows it as awaiting payment
  }

  Future<void> _submitTrx(CustomerScope scope) async {
    setState(() => _busy = true);
    final res = await attempt(context, () => scope.api.post('payments/${_mfs!['payment_id']}/trxid',
        {'phone': scope.session.value?.phone, 'trx_id': _trx.text.trim().toUpperCase(), 'sender_last4': _last4.text.trim()}));
    if (!mounted) return;
    if (res == null) return setState(() => _busy = false);
    _track(_mfs!['order_id'] as int);
  }

  void _track(int orderId) =>
      Navigator.pushReplacement(context, MaterialPageRoute<void>(builder: (_) => TrackerScreen(orderId: orderId)));

  @override
  Widget build(BuildContext context) {
    final scope = CustomerScope.of(context);
    return Scaffold(
      appBar: AppBar(title: Text(_mfs == null ? 'Checkout' : 'Pay with ${_mfs!['provider'] == 'nagad' ? 'Nagad' : 'bKash'}')),
      body: _mfs != null
          ? _trxIdForm(scope)
          : ListenableBuilder(listenable: Listenable.merge([scope.basket, scope.addresses]), builder: (context, _) => _summary(scope)),
    );
  }

  Widget _summary(CustomerScope scope) {
    final basket = scope.basket;
    final address = scope.addresses.selected;
    final manifest = _manifest;
    if (basket.count == 0) return const EmptyState(icon: Icons.shopping_bag_outlined, title: 'Your basket is empty', message: 'Add dishes from the menu to check out.');
    final fee = _fee(basket, address);

    final paused = manifest?.orderingPaused ?? false;
    return ListView(padding: const EdgeInsets.all(16), children: [
      if (paused) ...[pausedBanner, const SizedBox(height: 8)],
      for (final l in basket.lines)
        ListTile(
          contentPadding: EdgeInsets.zero,
          title: Text(l.name),
          subtitle: Text([l.brand, if (l.summary.isNotEmpty) l.summary].join(' · '), maxLines: 2, overflow: TextOverflow.ellipsis),
          trailing: Row(mainAxisSize: MainAxisSize.min, children: [
            IconButton(onPressed: () => basket.change(l.key, -1), icon: const Icon(Icons.remove_circle_outline), tooltip: 'Less'),
            Text('${l.qty}'),
            IconButton(onPressed: () => basket.change(l.key, 1), icon: const Icon(Icons.add_circle_outline), tooltip: 'More'),
            SizedBox(width: 64, child: Text(money(l.unit * l.qty), textAlign: TextAlign.right)),
          ]),
        ),
      const Divider(),
      ListTile(
        contentPadding: EdgeInsets.zero,
        leading: const Icon(Icons.place),
        title: Text(address?.label ?? 'Add a delivery address'),
        subtitle: address == null ? null : Text(address.note.isEmpty ? 'Pin set on map' : address.note),
        trailing: const Icon(Icons.chevron_right),
        onTap: () => Navigator.push(context, MaterialPageRoute<void>(builder: (_) => address == null ? const AddressEditor() : const AddressesScreen())),
      ),
      if (basket.piggybackCalendarId != null) Text('Riding with your meal-plan delivery: free delivery before the cutoff.', style: TextStyle(color: Colors.green.shade800)),
      const Divider(),
      Text('Payment', style: Theme.of(context).textTheme.titleSmall),
      RadioGroup<String>(
        groupValue: _pay,
        onChanged: (v) => setState(() => _pay = v!),
        child: Column(children: [
          const RadioListTile(value: 'cod', title: Text('Cash on delivery')),
          if (manifest?.trxIdEnabled ?? false) ...const [
            RadioListTile(value: 'bkash', title: Text('bKash (Send Money)')),
            RadioListTile(value: 'nagad', title: Text('Nagad (Send Money)')),
          ],
          // shortcut: official bKash/Nagad API redirect is not built yet; this slot appears only when the manifest switches mfs_mode to official_api.
          if (manifest?.mfsMode == 'official_api')
            const ListTile(enabled: false, leading: Icon(Icons.open_in_new), title: Text('bKash / Nagad online payment'), subtitle: Text('Coming soon')),
        ]),
      ),
      const Divider(),
      _row('Food', money(basket.subtotal)),
      _row('Delivery', money(fee)),
      _row('Total', money(basket.subtotal + fee), bold: true),
      const Text('VAT, if any, is added when you place the order.', style: TextStyle(fontSize: 12)),
      const SizedBox(height: 16),
      FilledButton(
        style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
        onPressed: _busy || address == null || manifest == null || paused ? null : () => _place(scope),
        child: Text(paused ? 'Online ordering paused' : 'Place order'),
      ),
    ]);
  }

  Widget _trxIdForm(CustomerScope scope) {
    final m = _mfs!;
    return ListView(padding: const EdgeInsets.all(16), children: [
      Card(
        color: Colors.red.shade50,
        child: const Padding(
          padding: EdgeInsets.all(12),
          child: Text('Use Send Money only. Do not use Cash Out or Payment.', style: TextStyle(fontWeight: FontWeight.w700, color: Color(0xFF991B1B))),
        ),
      ),
      ListTile(
        title: Text('${m['provider'] == 'nagad' ? 'Nagad' : 'bKash'} number'),
        subtitle: SelectableText(m['send_to'] as String, style: Theme.of(context).textTheme.headlineSmall),
        trailing: IconButton(
          tooltip: 'Copy number',
          icon: const Icon(Icons.copy),
          onPressed: () => Clipboard.setData(ClipboardData(text: m['send_to'] as String)),
        ),
      ),
      ListTile(title: const Text('Exact amount'), trailing: Text(money(asDouble(m['amount'])), style: Theme.of(context).textTheme.titleLarge)),
      if (m['expires_at'] != null) ListTile(title: const Text('Pay before'), trailing: Text(timeLabel(m['expires_at'] as String))),
      TextField(
        controller: _trx,
        textCapitalization: TextCapitalization.characters,
        inputFormatters: [FilteringTextInputFormatter.allow(RegExp('[A-Za-z0-9]')), LengthLimitingTextInputFormatter(20)],
        decoration: const InputDecoration(labelText: 'TrxID'),
      ),
      TextField(
        controller: _last4,
        keyboardType: TextInputType.number,
        inputFormatters: [FilteringTextInputFormatter.digitsOnly, LengthLimitingTextInputFormatter(4)],
        decoration: const InputDecoration(labelText: 'Last 4 digits of the number you sent from'),
      ),
      const SizedBox(height: 16),
      ListenableBuilder(
        listenable: Listenable.merge([_trx, _last4]),
        builder: (context, _) => FilledButton(
          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
          onPressed: _busy || _trx.text.trim().length < 8 || _last4.text.length != 4 ? null : () => _submitTrx(scope),
          child: const Text('Submit payment'),
        ),
      ),
    ]);
  }

  Widget _row(String label, String value, {bool bold = false}) => Padding(
        padding: const EdgeInsets.symmetric(vertical: 2),
        child: Row(mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
          Text(label, style: bold ? const TextStyle(fontWeight: FontWeight.bold, fontSize: 16) : null),
          Text(value, style: bold ? const TextStyle(fontWeight: FontWeight.bold, fontSize: 16) : null),
        ]),
      );
}
