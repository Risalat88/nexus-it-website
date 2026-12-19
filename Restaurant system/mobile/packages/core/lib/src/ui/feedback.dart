import 'package:flutter/material.dart';

import '../api/api_client.dart';

String money(num? v) {
  final n = (v ?? 0).toDouble();
  return '৳${n == n.roundToDouble() ? n.toStringAsFixed(0) : n.toStringAsFixed(2)}';
}

/// API decimals arrive as strings ("120.00"); numbers pass through.
double asDouble(Object? v) => v is num ? v.toDouble() : double.tryParse('$v') ?? 0;

/// Runs an API call and turns failures into a snackbar; returns null on failure.
Future<T?> attempt<T>(BuildContext context, Future<T> Function() call) async {
  try {
    return await call();
  } on ApiException catch (e) {
    if (context.mounted) _snack(context, e.message);
  } on ApiOffline {
    if (context.mounted) _snack(context, 'No connection. Check your internet and try again.');
  }
  return null;
}

void _snack(BuildContext context, String text) => ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(text)));
