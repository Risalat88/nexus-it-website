import 'dart:io';

import 'api_client.dart';

/// Owner/Manager data-ownership exports (`GET /api/v1/owner/export/{dataset}`). Open even when ordering is paused.
class ExportDownloader {
  ExportDownloader(this.api);

  final ApiClient api;

  static const datasets = ['orders', 'customers', 'menu_bom', 'ledger'];
  static const formats = ['csv', 'pdf'];

  /// Saves into [dir] (the app picks it, e.g. via path_provider) and returns the file to share or open.
  Future<File> save(String dataset, String format, Directory dir) async {
    if (!datasets.contains(dataset) || !formats.contains(format)) throw ArgumentError('Unknown export $dataset.$format');
    final file = await api.download('owner/export/$dataset', query: {'format': format});
    // The server names the file; keep only the last path segment so it cannot escape [dir].
    final name = file.name.split(RegExp(r'[\\/]')).last;
    return File('${dir.path}${Platform.pathSeparator}${name.isEmpty ? '$dataset.$format' : name}').writeAsBytes(file.bytes, flush: true);
  }
}
