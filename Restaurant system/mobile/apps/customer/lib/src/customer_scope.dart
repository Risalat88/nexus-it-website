import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:nexis_core/nexis_core.dart';

/// Core services plus the customer's basket and saved addresses, available to every screen.
class CustomerScope extends InheritedWidget {
  const CustomerScope({super.key, required this.api, required this.store, required this.session, required this.manifest, required this.basket, required this.addresses, required super.child});

  final ApiClient api;
  final LocalStore store;
  final SessionController session;
  final ManifestRepository manifest;
  final Basket basket;
  final AddressBook addresses;

  static CustomerScope of(BuildContext context) => context.dependOnInheritedWidgetOfExactType<CustomerScope>()!;

  @override
  bool updateShouldNotify(CustomerScope old) => false;
}

class BasketLine {
  BasketLine({required this.key, required this.menuItemId, required this.name, required this.brand, required this.unit, this.qty = 1, this.comboOptionIds = const [], this.summary = ''});

  final String key;
  final int menuItemId;
  final String name;
  final String brand;
  final double unit;
  int qty;
  final List<int> comboOptionIds;
  final String summary;

  Map<String, dynamic> toJson() => {'key': key, 'menu_item_id': menuItemId, 'name': name, 'brand': brand, 'unit': unit, 'qty': qty, 'combo_option_ids': comboOptionIds, 'summary': summary};

  static BasketLine fromJson(Map<String, dynamic> j) => BasketLine(
      key: j['key'] as String, menuItemId: j['menu_item_id'] as int, name: j['name'] as String, brand: j['brand'] as String, unit: (j['unit'] as num).toDouble(),
      qty: j['qty'] as int, comboOptionIds: (j['combo_option_ids'] as List).cast<int>(), summary: j['summary'] as String);
}

/// One basket across brands, kept on the device so it survives restarts.
class Basket extends ChangeNotifier {
  Basket(this._store);

  final LocalStore _store;
  List<BasketLine> lines = [];

  /// Meal-plan delivery day this basket rides along with (free delivery before cutoff).
  int? piggybackCalendarId;

  int get count => lines.fold(0, (n, l) => n + l.qty);

  double get subtotal => lines.fold(0, (n, l) => n + l.unit * l.qty);

  Future<void> load() async {
    final raw = await _store.read('basket');
    if (raw == null) return;
    final j = jsonDecode(raw) as Map<String, dynamic>;
    lines = (j['lines'] as List).map((l) => BasketLine.fromJson(l as Map<String, dynamic>)).toList();
    piggybackCalendarId = j['piggyback'] as int?;
    notifyListeners();
  }

  void add(BasketLine line) {
    final same = lines.where((l) => l.key == line.key).firstOrNull;
    same == null ? lines.add(line) : same.qty++;
    _changed();
  }

  void change(String key, int by) {
    lines.firstWhere((l) => l.key == key).qty += by;
    lines.removeWhere((l) => l.qty <= 0);
    _changed();
  }

  void setPiggyback(int? calendarId) {
    piggybackCalendarId = calendarId;
    _changed();
  }

  void clear() {
    lines = [];
    piggybackCalendarId = null;
    _changed();
  }

  List<Map<String, dynamic>> toOrderItems() =>
      [for (final l in lines) {'menu_item_id': l.menuItemId, 'qty': l.qty, if (l.comboOptionIds.isNotEmpty) 'combo_option_ids': l.comboOptionIds}];

  void _changed() {
    notifyListeners();
    _store.write('basket', jsonEncode({'lines': lines, 'piggyback': piggybackCalendarId}));
  }
}

class Address {
  const Address({required this.id, required this.label, required this.lat, required this.lng, required this.zoneId, this.note = ''});

  final int id;
  final String label;
  final double lat;
  final double lng;
  final int zoneId;
  final String note;

  Map<String, dynamic> toJson() => {'id': id, 'label': label, 'lat': lat, 'lng': lng, 'zone_id': zoneId, 'note': note};

  static Address fromJson(Map<String, dynamic> j) => Address(
      id: j['id'] as int, label: j['label'] as String, lat: (j['lat'] as num).toDouble(), lng: (j['lng'] as num).toDouble(), zoneId: j['zone_id'] as int, note: j['note'] as String? ?? '');
}

/// shortcut: addresses live on this device only (no server endpoint yet); add `/me/addresses` when customers need them across devices.
class AddressBook extends ChangeNotifier {
  AddressBook(this._store);

  final LocalStore _store;
  List<Address> all = [];
  int? selectedId;

  Address? get selected => all.where((a) => a.id == selectedId).firstOrNull ?? all.firstOrNull;

  Future<void> load() async {
    final raw = await _store.read('addresses');
    if (raw == null) return;
    final j = jsonDecode(raw) as Map<String, dynamic>;
    all = (j['all'] as List).map((a) => Address.fromJson(a as Map<String, dynamic>)).toList();
    selectedId = j['selected'] as int?;
    notifyListeners();
  }

  void save(Address a) {
    all = [...all.where((x) => x.id != a.id), a];
    selectedId = a.id;
    _changed();
  }

  void remove(int id) {
    all = all.where((a) => a.id != id).toList();
    if (selectedId == id) selectedId = null;
    _changed();
  }

  void select(int id) {
    selectedId = id;
    _changed();
  }

  void _changed() {
    notifyListeners();
    _store.write('addresses', jsonEncode({'all': all, 'selected': selectedId}));
  }
}
