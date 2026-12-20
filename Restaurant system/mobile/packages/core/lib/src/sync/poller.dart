import 'dart:async';
import 'dart:math';

/// Runs [task] every 5-10 s (jittered so devices don't sync in lockstep). An FCM data message
/// calls [wake] to run it at once; polling keeps the app correct when a push is late or lost.
class Poller {
  Poller(this.task, {this.min = const Duration(seconds: 5), this.max = const Duration(seconds: 10), Random? random})
      : assert(min <= max),
        _random = random ?? Random();

  final Future<void> Function() task;
  final Duration min;
  final Duration max;
  final Random _random;
  Timer? _timer;
  bool _running = false;
  bool _again = false;
  bool _active = false;

  bool get isActive => _active;

  void start() {
    if (_active) return;
    _active = true;
    wake();
  }

  /// Pause while the app is in the background; FCM then wakes it.
  void stop() {
    _active = false;
    _timer?.cancel();
  }

  Future<void> wake() async {
    if (_running) {
      _again = true;
      return;
    }
    _timer?.cancel();
    _running = true;
    try {
      do {
        _again = false;
        try {
          await task();
        } on Object {
          // A failed tick (offline, server error) just waits for the next one.
        }
      } while (_again);
    } finally {
      _running = false;
      if (_active) _timer = Timer(_nextDelay(), wake);
    }
  }

  Duration _nextDelay() => min + Duration(milliseconds: _random.nextInt(max.inMilliseconds - min.inMilliseconds + 1));
}
