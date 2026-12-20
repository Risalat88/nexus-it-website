import 'dart:async';
import 'dart:io';
import 'dart:typed_data';

import 'package:print_bluetooth_thermal/print_bluetooth_thermal.dart';
import 'package:usb_serial/usb_serial.dart';

import 'escpos.dart';

enum PrinterStatus { ready, paperOut, offline, unknown }

class PrinterException implements Exception {
  PrinterException(this.status, this.message);

  final PrinterStatus status;
  final String message;

  @override
  String toString() => 'PrinterException(${status.name}): $message';
}

abstract class PrinterTransport {
  /// Best effort: [PrinterStatus.unknown] when the link can't read the printer back.
  Future<PrinterStatus> status();

  Future<void> write(Uint8List bytes);

  Future<void> close();
}

/// Wi-Fi / LAN printers on raw port 9100. Reads the paper sensor before printing.
class LanTransport implements PrinterTransport {
  LanTransport(this.host, {this.port = 9100, this.timeout = const Duration(seconds: 5)});

  final String host;
  final int port;
  final Duration timeout;
  Socket? _socket;
  StreamSubscription<Uint8List>? _sub;
  Completer<int>? _reply;

  Future<Socket> _open() async {
    if (_socket != null) return _socket!;
    try {
      final s = await Socket.connect(host, port, timeout: timeout);
      _sub = s.listen((data) {
        if (data.isNotEmpty && !(_reply?.isCompleted ?? true)) _reply!.complete(data.first);
      }, onError: (_) => _drop(), onDone: _drop);
      return _socket = s;
    } on SocketException catch (e) {
      throw PrinterException(PrinterStatus.offline, 'Cannot reach $host:$port (${e.message})');
    }
  }

  void _drop() {
    _sub?.cancel();
    _socket?.destroy();
    _socket = null;
    _sub = null;
  }

  @override
  Future<PrinterStatus> status() async {
    try {
      final s = await _open();
      _reply = Completer<int>();
      s.add(paperStatusQuery);
      await s.flush();
      final b = await _reply!.future.timeout(const Duration(seconds: 2));
      return paperOutFromStatus(b) ? PrinterStatus.paperOut : PrinterStatus.ready;
    } on PrinterException {
      return PrinterStatus.offline;
    } on TimeoutException {
      return PrinterStatus.unknown;
    }
  }

  @override
  Future<void> write(Uint8List bytes) async {
    final s = await _open();
    try {
      s.add(bytes);
      await s.flush().timeout(timeout);
    } on Object catch (e) {
      _drop();
      throw PrinterException(PrinterStatus.offline, 'Write to $host failed: $e');
    }
  }

  @override
  Future<void> close() async => _drop();
}

/// Bluetooth (SPP) printers paired with the phone, by MAC address.
class BluetoothTransport implements PrinterTransport {
  BluetoothTransport(this.mac);

  final String mac;

  Future<void> _ensure() async {
    if (await PrintBluetoothThermal.connectionStatus) return;
    if (!await PrintBluetoothThermal.connect(macPrinterAddress: mac)) {
      throw PrinterException(PrinterStatus.offline, 'Bluetooth printer $mac not connected');
    }
  }

  @override
  Future<PrinterStatus> status() async => await PrintBluetoothThermal.connectionStatus ? PrinterStatus.unknown : PrinterStatus.offline;

  @override
  Future<void> write(Uint8List bytes) async {
    await _ensure();
    if (!await PrintBluetoothThermal.writeBytes(bytes)) {
      throw PrinterException(PrinterStatus.offline, 'Bluetooth write to $mac failed');
    }
  }

  @override
  Future<void> close() async => PrintBluetoothThermal.disconnect;
}

/// USB OTG printers (Android), by device id from `UsbSerial.listDevices()`.
class UsbTransport implements PrinterTransport {
  UsbTransport(this.deviceId, {this.baudRate = 9600});

  final int deviceId;
  final int baudRate;
  UsbPort? _port;

  Future<UsbPort> _open() async {
    if (_port != null) return _port!;
    final port = await UsbSerial.createFromDeviceId(deviceId);
    if (port == null || !await port.open()) {
      throw PrinterException(PrinterStatus.offline, 'USB printer $deviceId not attached');
    }
    await port.setPortParameters(baudRate, UsbPort.DATABITS_8, UsbPort.STOPBITS_1, UsbPort.PARITY_NONE);
    return _port = port;
  }

  @override
  Future<PrinterStatus> status() async {
    try {
      final port = await _open();
      final reply = port.inputStream?.first.timeout(const Duration(seconds: 2));
      await port.write(Uint8List.fromList(paperStatusQuery));
      final data = await reply;
      if (data == null || data.isEmpty) return PrinterStatus.unknown;
      return paperOutFromStatus(data.first) ? PrinterStatus.paperOut : PrinterStatus.ready;
    } on PrinterException {
      return PrinterStatus.offline;
    } on TimeoutException {
      return PrinterStatus.unknown;
    }
  }

  @override
  Future<void> write(Uint8List bytes) async {
    final port = await _open();
    try {
      await port.write(bytes);
    } on Object catch (e) {
      await close();
      throw PrinterException(PrinterStatus.offline, 'USB write failed: $e');
    }
  }

  @override
  Future<void> close() async {
    await _port?.close();
    _port = null;
  }
}
