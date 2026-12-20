import 'dart:typed_data';

enum PaperWidth {
  mm58(32),
  mm80(48);

  const PaperWidth(this.columns);

  /// Characters per line in Font A.
  final int columns;
}

enum PrintAlign { left, center, right }

/// Minimal ESC/POS command builder: enough for KOT and bag slips, no images.
class EscPos {
  EscPos(this.width) {
    _out.add(const [0x1b, 0x40]); // ESC @ initialise
  }

  final PaperWidth width;
  final _out = BytesBuilder(copy: false);
  int _scale = 1;

  void align(PrintAlign a) => _out.add([0x1b, 0x61, a.index]);

  void bold(bool on) => _out.add([0x1b, 0x45, on ? 1 : 0]);

  /// 1 = normal, 2 = double width and height.
  void size(int scale) {
    _scale = scale.clamp(1, 2);
    final n = (_scale - 1) * 0x11;
    _out.add([0x1d, 0x21, n]);
  }

  int get _cols => width.columns ~/ _scale;

  void text(String s) {
    for (final line in wrap(s, _cols)) {
      _out
        ..add(_encode(line))
        ..addByte(0x0a);
    }
  }

  /// Left text and right-aligned value on one line, left side wrapping if needed.
  void row(String left, String right) {
    final room = _cols - right.length - 1;
    final lines = wrap(left, room < 1 ? _cols : room);
    for (var i = 0; i < lines.length; i++) {
      final r = i == lines.length - 1 ? right : '';
      _out
        ..add(_encode(lines[i].padRight(_cols - r.length) + r))
        ..addByte(0x0a);
    }
  }

  void divider([String ch = '-']) => text(ch * _cols);

  void feed([int lines = 1]) => _out.add([0x1b, 0x64, lines]);

  /// Feed past the cutter, then partial cut.
  void cut() => _out.add(const [0x1d, 0x56, 0x42, 0x03]);

  Uint8List build() => _out.toBytes();

  /// shortcut: ASCII only (Bangla prints as '?'), upgrade to raster-image text when Bangla slips are needed.
  static List<int> _encode(String s) => [for (final c in s.runes) c < 0x80 ? c : 0x3f];

  static List<String> wrap(String s, int cols) {
    final out = <String>[];
    for (final para in s.split('\n')) {
      var line = '';
      for (final word in para.split(' ')) {
        var w = word;
        while (w.length > cols) {
          if (line.isNotEmpty) {
            out.add(line);
            line = '';
          }
          out.add(w.substring(0, cols));
          w = w.substring(cols);
        }
        if (line.isEmpty) {
          line = w;
        } else if (line.length + 1 + w.length <= cols) {
          line = '$line $w';
        } else {
          out.add(line);
          line = w;
        }
      }
      out.add(line);
    }
    return out;
  }
}

/// ESC/POS real-time status (DLE EOT 4, paper sensor): bits 5-6 set means paper end.
const paperStatusQuery = [0x10, 0x04, 0x04];

bool paperOutFromStatus(int byte) => byte & 0x60 == 0x60;
