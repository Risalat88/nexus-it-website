import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:math';
import 'dart:typed_data';

import 'package:http/http.dart' as http;

import '../auth/session.dart';

class ApiException implements Exception {
  ApiException(this.status, this.message, [this.body]);

  final int status;
  final String message;
  final Map<String, dynamic>? body;

  bool get isRetryable => status == 408 || status == 429 || status >= 500;

  @override
  String toString() => 'ApiException($status): $message';
}

/// HTTP 402 `ordering_paused`: the restaurant's licence is read-only. Tracking, history and exports still work.
class OrderingPaused extends ApiException {
  OrderingPaused([Map<String, dynamic>? body]) : super(402, 'Online ordering is temporarily paused.', body);
}

/// The request never got a usable answer (no network, DNS, timeout).
class ApiOffline implements Exception {
  ApiOffline(this.cause);

  final Object cause;

  @override
  String toString() => 'ApiOffline: $cause';
}

/// Swap an expired token for a new one; return null when the user must sign in again.
typedef TokenRefresher = Future<String?> Function(ApiClient api, Session current);

class ApiClient {
  ApiClient({
    required Uri baseUrl,
    required this.sessions,
    http.Client? httpClient,
    this.refresh,
    this.maxAttempts = 4,
    this.baseDelay = const Duration(milliseconds: 500),
    this.timeout = const Duration(seconds: 15),
    this.appVersion,
    Future<void> Function(Duration)? sleep,
    Random? random,
  })  : _base = baseUrl.path.endsWith('/') ? baseUrl : baseUrl.replace(path: '${baseUrl.path}/'),
        _http = httpClient ?? http.Client(),
        _sleep = sleep ?? Future.delayed,
        _random = random ?? Random();

  final Uri _base;
  final SessionStore sessions;
  final TokenRefresher? refresh;
  final int maxAttempts;
  final Duration baseDelay;
  final Duration timeout;

  /// Sent as X-App-Version (e.g. rider/0.1.0+1) so diagnostics can see which builds are live.
  final String? appVersion;
  final http.Client _http;
  final Future<void> Function(Duration) _sleep;
  final Random _random;
  final _signedOut = StreamController<void>.broadcast();

  /// Fires when the server rejects the session and it cannot be refreshed.
  Stream<void> get signedOut => _signedOut.stream;

  Future<Map<String, dynamic>> get(String path, {Map<String, String>? query}) => send('GET', path, query: query);

  Future<Map<String, dynamic>> post(String path, [Map<String, dynamic>? body]) => send('POST', path, body: body);

  Future<Map<String, dynamic>> patch(String path, [Map<String, dynamic>? body]) => send('PATCH', path, body: body);

  /// GETs retry on network errors, 408/429 and 5xx with exponential backoff. Mutations retry the same way
  /// and carry an Idempotency-Key so a replay after a lost response can be recognised server-side.
  Future<Map<String, dynamic>> send(String method, String path,
      {Map<String, dynamic>? body, Map<String, String>? query, String? idempotencyKey, int? maxAttempts}) async {
    final attempts = maxAttempts ?? this.maxAttempts;
    var refreshed = false;
    for (var attempt = 1;; attempt++) {
      final session = await sessions.read();
      final http.Response res;
      try {
        res = await _once(method, path, body, query, session?.token, idempotencyKey).timeout(timeout);
      } on Object catch (e) {
        if (e is! SocketException && e is! TimeoutException && e is! http.ClientException && e is! HandshakeException) rethrow;
        if (attempt >= attempts) throw ApiOffline(e);
        await _sleep(_backoff(attempt));
        continue;
      }

      if (res.statusCode == 401 && session != null) {
        final token = !refreshed && refresh != null ? await refresh!(this, session) : null;
        if (token != null) {
          await sessions.write(session.copyWith(token: token));
          refreshed = true;
          attempt--;
          continue;
        }
        await sessions.clear();
        _signedOut.add(null);
      }

      final decoded = _decode(res.body);
      if (res.statusCode < 400) return decoded;
      final error = _error(res.statusCode, decoded);
      if (!error.isRetryable || attempt >= attempts) throw error;
      final retryAfter = int.tryParse(res.headers['retry-after'] ?? '');
      await _sleep(retryAfter != null ? Duration(seconds: min(retryAfter, 60)) : _backoff(attempt));
    }
  }

  /// Raw file download (e.g. owner CSV/PDF exports). One attempt with a long timeout; errors decode like [send].
  Future<({String name, Uint8List bytes})> download(String path, {Map<String, String>? query}) async {
    final session = await sessions.read();
    final http.Response res;
    try {
      res = await _once('GET', path, null, query, session?.token, null).timeout(const Duration(minutes: 3));
    } on Object catch (e) {
      if (e is SocketException || e is TimeoutException || e is http.ClientException || e is HandshakeException) throw ApiOffline(e);
      rethrow;
    }
    if (res.statusCode >= 400) throw _error(res.statusCode, _decode(res.body));
    final name = RegExp(r'filename="?([^";]+)').firstMatch(res.headers['content-disposition'] ?? '')?.group(1) ?? path.split('/').last;
    return (name: name, bytes: res.bodyBytes);
  }

  static ApiException _error(int status, Map<String, dynamic> decoded) => status == 402 && decoded['error'] == 'ordering_paused'
      ? OrderingPaused(decoded)
      : ApiException(status, decoded['message'] as String? ?? 'Request failed ($status)', decoded);

  Future<http.Response> _once(String method, String path, Map<String, dynamic>? body, Map<String, String>? query, String? token, String? key) {
    final uri = _base.resolve(path.startsWith('/') ? path.substring(1) : path).replace(queryParameters: query);
    final req = http.Request(method, uri)
      ..headers.addAll({
        'Accept': 'application/json',
        'X-App-Version': ?appVersion,
        if (body != null) 'Content-Type': 'application/json',
        if (token != null) 'Authorization': 'Bearer $token',
        'Idempotency-Key': ?key,
      });
    if (body != null) req.body = jsonEncode(body);
    return _http.send(req).then(http.Response.fromStream);
  }

  Duration _backoff(int attempt) {
    final ms = baseDelay.inMilliseconds * (1 << (attempt - 1));
    return Duration(milliseconds: min(ms, 30000) + _random.nextInt(baseDelay.inMilliseconds + 1));
  }

  static Map<String, dynamic> _decode(String body) {
    if (body.isEmpty) return {};
    try {
      final v = jsonDecode(body);
      return v is Map<String, dynamic> ? v : {'data': v};
    } on FormatException {
      return {'message': 'Unexpected response from server.'};
    }
  }

  void close() {
    _http.close();
    _signedOut.close();
  }
}
