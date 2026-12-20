import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:latlong2/latlong.dart';
import 'package:nexis_core/nexis_core.dart' show EmptyState;

import '../common.dart';
import '../customer_scope.dart';

class AddressesScreen extends StatelessWidget {
  const AddressesScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final book = CustomerScope.of(context).addresses;
    return Scaffold(
      appBar: AppBar(title: const Text('Saved addresses')),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () => Navigator.push(context, MaterialPageRoute<void>(builder: (_) => const AddressEditor())),
        icon: const Icon(Icons.add_location_alt),
        label: const Text('Add address'),
      ),
      body: ListenableBuilder(
        listenable: book,
        builder: (context, _) => book.all.isEmpty
            ? const EmptyState(icon: Icons.location_on_outlined, title: 'No saved addresses yet', message: 'Add one at checkout so the rider can find you.')
            : RadioGroup<int>(
                groupValue: book.selected?.id,
                onChanged: (id) => book.select(id!),
                child: ListView(children: [
                  for (final a in book.all)
                    RadioListTile<int>(
                      value: a.id,
                      title: Text(a.label),
                      subtitle: Text(a.note.isEmpty ? '${a.lat.toStringAsFixed(5)}, ${a.lng.toStringAsFixed(5)}' : a.note),
                      secondary: PopupMenuButton<String>(
                        onSelected: (v) => v == 'edit'
                            ? Navigator.push(context, MaterialPageRoute<void>(builder: (_) => AddressEditor(existing: a)))
                            : book.remove(a.id),
                        itemBuilder: (_) => const [PopupMenuItem(value: 'edit', child: Text('Edit')), PopupMenuItem(value: 'delete', child: Text('Delete'))],
                      ),
                    ),
                ]),
              ),
      ),
    );
  }
}

/// Label, delivery area and a map pin the rider navigates to.
class AddressEditor extends StatefulWidget {
  const AddressEditor({super.key, this.existing});

  final Address? existing;

  @override
  State<AddressEditor> createState() => _AddressEditorState();
}

class _AddressEditorState extends State<AddressEditor> {
  late final _label = TextEditingController(text: widget.existing?.label ?? 'Home');
  late final _note = TextEditingController(text: widget.existing?.note ?? '');
  late LatLng? _pin = widget.existing == null ? null : LatLng(widget.existing!.lat, widget.existing!.lng);
  late int? _zone = widget.existing?.zoneId;
  List<Map<String, dynamic>> _zones = [];

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) async {
      final res = await attempt(context, () => CustomerScope.of(context).api.get('delivery-zones'));
      if (res == null || !mounted) return;
      setState(() {
        _zones = (res['zones'] as List).cast<Map<String, dynamic>>();
        _zone ??= _zones.firstOrNull?['id'] as int?;
      });
    });
  }

  void _save() {
    CustomerScope.of(context).addresses.save(Address(
        id: widget.existing?.id ?? DateTime.now().millisecondsSinceEpoch,
        label: _label.text.trim().isEmpty ? 'Address' : _label.text.trim(),
        lat: _pin!.latitude,
        lng: _pin!.longitude,
        zoneId: _zone!,
        note: _note.text.trim()));
    Navigator.pop(context);
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: Text(widget.existing == null ? 'New address' : 'Edit address')),
        body: Column(children: [
          SizedBox(
            height: 300,
            child: FlutterMap(
              options: MapOptions(initialCenter: _pin ?? dhaka, initialZoom: 16, onTap: (_, at) => setState(() => _pin = at)),
              children: [...osmLayers(), if (_pin != null) MarkerLayer(markers: [pin(_pin!, Colors.red.shade700, 'Delivery pin')])],
            ),
          ),
          Padding(
            padding: const EdgeInsets.all(8),
            child: Text(_pin == null ? 'Tap the map where the rider should come.' : 'Pin set. Tap again to move it.',
                style: Theme.of(context).textTheme.bodySmall),
          ),
          Expanded(
            child: ListView(padding: const EdgeInsets.symmetric(horizontal: 16), children: [
              TextField(controller: _label, decoration: const InputDecoration(labelText: 'Label (Home, Office…)')),
              DropdownButtonFormField<int>(
                initialValue: _zone,
                decoration: const InputDecoration(labelText: 'Delivery area'),
                items: [for (final z in _zones) DropdownMenuItem(value: z['id'] as int, child: Text('${z['name']} · ${money(asDouble(z['base_fee']))}'))],
                onChanged: (v) => setState(() => _zone = v),
              ),
              TextField(controller: _note, decoration: const InputDecoration(labelText: 'Directions for the rider (optional)')),
              const SizedBox(height: 16),
              FilledButton(onPressed: _pin == null || _zone == null ? null : _save, child: const Text('Save address')),
            ]),
          ),
        ]),
      );
}
