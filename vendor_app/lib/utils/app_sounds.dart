import 'dart:math' as math;
import 'dart:typed_data';
import 'package:audioplayers/audioplayers.dart';

/// Synthesizes gentle, pleasant studio chime WAV tones in pure Dart so
/// sound updates ship cleanly via Shorebird OTA without binary asset edits.
class AppSounds {
  AppSounds._();

  static const int _sampleRate = 22050;

  static Uint8List? _incomingOrderChimeBytes;
  static Uint8List? _softPingBytes;

  /// Pleasant, clear 3-note bell chime followed by a calm 1.6s pause for looping
  /// Vendor & Driver incoming order alerts (replaces harsh danger_alert siren).
  static Source incomingOrderChimeSource() {
    _incomingOrderChimeBytes ??= _buildSequenceWav(
      totalSeconds: 2.60,
      notes: const [
        _ChimeNote(freqHz: 783.99, startSec: 0.00, durSec: 0.42, gain: 0.25, decay: 6.0), // G5
        _ChimeNote(freqHz: 987.77, startSec: 0.14, durSec: 0.45, gain: 0.24, decay: 5.8), // B5
        _ChimeNote(freqHz: 1174.66, startSec: 0.28, durSec: 0.68, gain: 0.22, decay: 4.4), // D6
      ],
    );
    return BytesSource(_incomingOrderChimeBytes!, mimeType: 'audio/wav');
  }

  /// Soft confirmation chime for order actions.
  static Source softPingSource() {
    _softPingBytes ??= _buildSequenceWav(
      totalSeconds: 0.78,
      notes: const [
        _ChimeNote(freqHz: 659.25, startSec: 0.00, durSec: 0.38, gain: 0.22, decay: 7.0), // E5
        _ChimeNote(freqHz: 880.00, startSec: 0.12, durSec: 0.62, gain: 0.24, decay: 5.2), // A5
      ],
    );
    return BytesSource(_softPingBytes!, mimeType: 'audio/wav');
  }

  static Uint8List _buildSequenceWav({
    required double totalSeconds,
    required List<_ChimeNote> notes,
  }) {
    final int sampleCount = (_sampleRate * totalSeconds).round();
    final Float64List mix = Float64List(sampleCount);

    for (final note in notes) {
      final int startIdx = (note.startSec * _sampleRate).round();
      final int noteSamples = (note.durSec * _sampleRate).round();
      const double attackSec = 0.018;

      for (int i = 0; i < noteSamples; i++) {
        final int idx = startIdx + i;
        if (idx < 0 || idx >= sampleCount) continue;

        final double t = i / _sampleRate;
        final double attack = t < attackSec
            ? 0.5 * (1.0 - math.cos(math.pi * (t / attackSec)))
            : 1.0;
        final double releaseStart = note.durSec - 0.06;
        final double release = t > releaseStart
            ? ((note.durSec - t) / 0.06).clamp(0.0, 1.0)
            : 1.0;
        final double env = attack * release * math.exp(-t * note.decay);

        final double w = 2.0 * math.pi * note.freqHz * t;
        final double wave = 0.84 * math.sin(w) + 0.16 * math.sin(2.0 * w);
        mix[idx] += wave * env * note.gain;
      }
    }

    double peak = 0.0;
    for (int i = 0; i < sampleCount; i++) {
      final double absVal = mix[i].abs();
      if (absVal > peak) peak = absVal;
    }
    final double scale = peak > 0.70 ? (0.70 / peak) : 1.0;

    final int dataBytes = sampleCount * 2;
    final ByteData wav = ByteData(44 + dataBytes);

    wav.setUint32(0, 0x52494646, Endian.big); // "RIFF"
    wav.setUint32(4, 36 + dataBytes, Endian.little);
    wav.setUint32(8, 0x57415645, Endian.big); // "WAVE"
    wav.setUint32(12, 0x666d7420, Endian.big); // "fmt "
    wav.setUint32(16, 16, Endian.little);
    wav.setUint16(20, 1, Endian.little);
    wav.setUint16(22, 1, Endian.little);
    wav.setUint32(24, _sampleRate, Endian.little);
    wav.setUint32(28, _sampleRate * 2, Endian.little);
    wav.setUint16(32, 2, Endian.little);
    wav.setUint16(34, 16, Endian.little);
    wav.setUint32(36, 0x64617461, Endian.big); // "data"
    wav.setUint32(40, dataBytes, Endian.little);

    for (int i = 0; i < sampleCount; i++) {
      final int pcm = (mix[i] * scale * 32767.0).round().clamp(-32768, 32767);
      wav.setInt16(44 + i * 2, pcm, Endian.little);
    }

    return wav.buffer.asUint8List();
  }
}

class _ChimeNote {
  final double freqHz;
  final double startSec;
  final double durSec;
  final double gain;
  final double decay;

  const _ChimeNote({
    required this.freqHz,
    required this.startSec,
    required this.durSec,
    required this.gain,
    required this.decay,
  });
}
