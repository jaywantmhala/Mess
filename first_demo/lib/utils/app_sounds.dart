import 'dart:math' as math;
import 'dart:typed_data';
import 'package:audioplayers/audioplayers.dart';

/// Synthesizes pleasant, gentle PCM WAV chimes in pure Dart so audio updates
/// ship cleanly via Shorebird OTA without needing binary asset replacements.
class AppSounds {
  AppSounds._();

  static const int _sampleRate = 22050;

  static Uint8List? _orderSuccessBytes;
  static Uint8List? _notificationChimeBytes;
  static Uint8List? _incomingOrderChimeBytes;

  /// Warm ascending chime for order confirmed / delivered / subscription success.
  static Source orderSuccessSource() {
    _orderSuccessBytes ??= _buildSequenceWav(
      totalSeconds: 1.15,
      notes: const [
        _ChimeNote(freqHz: 523.25, startSec: 0.00, durSec: 0.42, gain: 0.24, decay: 6.5), // C5
        _ChimeNote(freqHz: 659.25, startSec: 0.11, durSec: 0.45, gain: 0.25, decay: 6.0), // E5
        _ChimeNote(freqHz: 783.99, startSec: 0.22, durSec: 0.55, gain: 0.26, decay: 5.2), // G5
        _ChimeNote(freqHz: 1046.50, startSec: 0.34, durSec: 0.78, gain: 0.22, decay: 4.0), // C6
      ],
    );
    return BytesSource(_orderSuccessBytes!, mimeType: 'audio/wav');
  }

  /// Soft two-note chime for status updates and non-urgent alerts.
  static Source notificationChimeSource() {
    _notificationChimeBytes ??= _buildSequenceWav(
      totalSeconds: 0.78,
      notes: const [
        _ChimeNote(freqHz: 659.25, startSec: 0.00, durSec: 0.38, gain: 0.22, decay: 7.0), // E5
        _ChimeNote(freqHz: 880.00, startSec: 0.12, durSec: 0.62, gain: 0.24, decay: 5.2), // A5
      ],
    );
    return BytesSource(_notificationChimeBytes!, mimeType: 'audio/wav');
  }

  /// Gentle, refined doorbell chime with a 1.6s pause for looping new-order alerts.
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
        // Smooth cosine fade-in prevents clicks; exponential decay creates bell warmth
        final double attack = t < attackSec
            ? 0.5 * (1.0 - math.cos(math.pi * (t / attackSec)))
            : 1.0;
        final double releaseStart = note.durSec - 0.06;
        final double release = t > releaseStart
            ? ((note.durSec - t) / 0.06).clamp(0.0, 1.0)
            : 1.0;
        final double env = attack * release * math.exp(-t * note.decay);

        // Fundamental + gentle octave overtone for soft marimba/bell character
        final double w = 2.0 * math.pi * note.freqHz * t;
        final double wave = 0.84 * math.sin(w) + 0.16 * math.sin(2.0 * w);
        mix[idx] += wave * env * note.gain;
      }
    }

    // Soft-limit peak to 0.70 max so it is never harsh or distorted
    double peak = 0.0;
    for (int i = 0; i < sampleCount; i++) {
      final double absVal = mix[i].abs();
      if (absVal > peak) peak = absVal;
    }
    final double scale = peak > 0.70 ? (0.70 / peak) : 1.0;

    final int dataBytes = sampleCount * 2;
    final ByteData wav = ByteData(44 + dataBytes);

    // RIFF/WAVE header (PCM 16-bit mono)
    wav.setUint32(0, 0x52494646, Endian.big); // "RIFF"
    wav.setUint32(4, 36 + dataBytes, Endian.little);
    wav.setUint32(8, 0x57415645, Endian.big); // "WAVE"
    wav.setUint32(12, 0x666d7420, Endian.big); // "fmt "
    wav.setUint32(16, 16, Endian.little); // Subchunk1Size (16 for PCM)
    wav.setUint16(20, 1, Endian.little); // AudioFormat (1 = PCM)
    wav.setUint16(22, 1, Endian.little); // NumChannels (1 = Mono)
    wav.setUint32(24, _sampleRate, Endian.little);
    wav.setUint32(28, _sampleRate * 2, Endian.little); // ByteRate
    wav.setUint16(32, 2, Endian.little); // BlockAlign
    wav.setUint16(34, 16, Endian.little); // BitsPerSample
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
