import 'dart:io';
import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';

class DriverDutyVerificationResult {
  final String meterPhotoPath;
  final String selfiePhotoPath;
  final String? odometerReading;

  const DriverDutyVerificationResult({
    required this.meterPhotoPath,
    required this.selfiePhotoPath,
    this.odometerReading,
  });
}

/// Modal bottom sheet requiring live camera captures of both the vehicle
/// odometer (meter) and a driver selfie before transitioning Online or Offline.
class DriverDutyVerificationSheet extends StatefulWidget {
  final bool goingOnline;

  const DriverDutyVerificationSheet({
    super.key,
    required this.goingOnline,
  });

  static Future<DriverDutyVerificationResult?> show(
    BuildContext context, {
    required bool goingOnline,
  }) {
    return showModalBottomSheet<DriverDutyVerificationResult>(
      context: context,
      isScrollControlled: true,
      isDismissible: false,
      enableDrag: false,
      backgroundColor: Colors.transparent,
      builder: (_) => DriverDutyVerificationSheet(goingOnline: goingOnline),
    );
  }

  @override
  State<DriverDutyVerificationSheet> createState() =>
      _DriverDutyVerificationSheetState();
}

class _DriverDutyVerificationSheetState
    extends State<DriverDutyVerificationSheet> {
  static const Color _brandOrange = Color(0xFFF58220);
  static const Color _ink = Color(0xFF1A1A2E);
  static const Color _greySub = Color(0xFF6B7280);
  static const Color _green = Color(0xFF10B981);

  final ImagePicker _picker = ImagePicker();
  final TextEditingController _odometerController = TextEditingController();

  String? _meterPhotoPath;
  String? _selfiePhotoPath;
  bool _capturingMeter = false;
  bool _capturingSelfie = false;

  bool get _canSubmit =>
      _meterPhotoPath != null &&
      _selfiePhotoPath != null &&
      !_capturingMeter &&
      !_capturingSelfie;

  @override
  void dispose() {
    _odometerController.dispose();
    super.dispose();
  }

  Future<void> _capturePhoto({required bool isMeter}) async {
    if (_capturingMeter || _capturingSelfie) return;
    setState(() {
      if (isMeter) {
        _capturingMeter = true;
      } else {
        _capturingSelfie = true;
      }
    });

    try {
      final XFile? photo = await _picker.pickImage(
        source: ImageSource.camera,
        preferredCameraDevice:
            isMeter ? CameraDevice.rear : CameraDevice.front,
        imageQuality: 75,
        maxWidth: 1280,
        maxHeight: 1280,
      );
      if (!mounted) return;
      if (photo != null) {
        setState(() {
          if (isMeter) {
            _meterPhotoPath = photo.path;
          } else {
            _selfiePhotoPath = photo.path;
          }
        });
      }
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text('Could not open camera: $e'),
          behavior: SnackBarBehavior.floating,
        ),
      );
    } finally {
      if (mounted) {
        setState(() {
          _capturingMeter = false;
          _capturingSelfie = false;
        });
      }
    }
  }

  Widget _buildCaptureTile({
    required String title,
    required String subtitle,
    required IconData icon,
    required String? imagePath,
    required bool isBusy,
    required VoidCallback onTap,
  }) {
    final bool hasImage = imagePath != null && imagePath.isNotEmpty;

    return Expanded(
      child: InkWell(
        onTap: isBusy ? null : onTap,
        borderRadius: BorderRadius.circular(16),
        child: Container(
          height: 158,
          decoration: BoxDecoration(
            color: hasImage
                ? const Color(0xFFECFDF5)
                : const Color(0xFFF9FAFB),
            borderRadius: BorderRadius.circular(16),
            border: Border.all(
              color: hasImage ? _green : const Color(0xFFE5E7EB),
              width: hasImage ? 1.6 : 1.2,
            ),
          ),
          clipBehavior: Clip.antiAlias,
          child: hasImage
              ? Stack(
                  fit: StackFit.expand,
                  children: [
                    Image.file(File(imagePath), fit: BoxFit.cover),
                    Positioned(
                      left: 0,
                      right: 0,
                      bottom: 0,
                      child: Container(
                        padding: const EdgeInsets.symmetric(
                          horizontal: 8,
                          vertical: 6,
                        ),
                        color: Colors.black.withValues(alpha: 0.65),
                        child: Row(
                          children: [
                            const Icon(
                              Icons.check_circle_rounded,
                              color: Color(0xFF34D399),
                              size: 14,
                            ),
                            const SizedBox(width: 4),
                            Expanded(
                              child: Text(
                                '$title (Retake)',
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: const TextStyle(
                                  color: Colors.white,
                                  fontSize: 11,
                                  fontWeight: FontWeight.w700,
                                ),
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                  ],
                )
              : Padding(
                  padding: const EdgeInsets.all(12),
                  child: Column(
                    mainAxisAlignment: MainAxisAlignment.center,
                    children: [
                      Container(
                        width: 46,
                        height: 46,
                        decoration: BoxDecoration(
                          color: _brandOrange.withValues(alpha: 0.12),
                          shape: BoxShape.circle,
                        ),
                        child: isBusy
                            ? const Padding(
                                padding: EdgeInsets.all(12),
                                child: CircularProgressIndicator(
                                  strokeWidth: 2,
                                  color: _brandOrange,
                                ),
                              )
                            : Icon(icon, color: _brandOrange, size: 24),
                      ),
                      const SizedBox(height: 10),
                      Text(
                        title,
                        textAlign: TextAlign.center,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(
                          fontSize: 13,
                          fontWeight: FontWeight.w800,
                          color: _ink,
                        ),
                      ),
                      const SizedBox(height: 3),
                      Text(
                        subtitle,
                        textAlign: TextAlign.center,
                        maxLines: 2,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(
                          fontSize: 11,
                          color: _greySub,
                          fontWeight: FontWeight.w500,
                        ),
                      ),
                    ],
                  ),
                ),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final bottomInset = MediaQuery.viewInsetsOf(context).bottom;
    final goingOnline = widget.goingOnline;
    final accent = goingOnline ? _green : const Color(0xFFEF4444);

    return Container(
      decoration: const BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
      ),
      padding: EdgeInsets.fromLTRB(20, 14, 20, 20 + bottomInset),
      child: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Center(
              child: Container(
                width: 42,
                height: 4,
                decoration: BoxDecoration(
                  color: const Color(0xFFE5E7EB),
                  borderRadius: BorderRadius.circular(2),
                ),
              ),
            ),
            const SizedBox(height: 14),
            Row(
              children: [
                Container(
                  width: 40,
                  height: 40,
                  decoration: BoxDecoration(
                    color: accent.withValues(alpha: 0.12),
                    borderRadius: BorderRadius.circular(12),
                  ),
                  child: Icon(
                    goingOnline
                        ? Icons.verified_user_rounded
                        : Icons.power_settings_new_rounded,
                    color: accent,
                    size: 22,
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        goingOnline
                            ? 'Start Duty Verification'
                            : 'End Duty Verification',
                        style: const TextStyle(
                          fontSize: 17,
                          fontWeight: FontWeight.w900,
                          color: _ink,
                        ),
                      ),
                      const SizedBox(height: 2),
                      Text(
                        goingOnline
                            ? 'Capture vehicle meter photo & selfie to go Online'
                            : 'Capture vehicle meter photo & selfie to go Offline',
                        style: const TextStyle(
                          fontSize: 12.5,
                          color: _greySub,
                          fontWeight: FontWeight.w500,
                        ),
                      ),
                    ],
                  ),
                ),
                IconButton(
                  onPressed: () => Navigator.pop(context),
                  icon: const Icon(Icons.close_rounded, color: _greySub),
                ),
              ],
            ),
            const SizedBox(height: 16),
            Row(
              children: [
                _buildCaptureTile(
                  title: 'Gadi Meter Photo',
                  subtitle: 'Tap to click odometer km',
                  icon: Icons.speed_rounded,
                  imagePath: _meterPhotoPath,
                  isBusy: _capturingMeter,
                  onTap: () => _capturePhoto(isMeter: true),
                ),
                const SizedBox(width: 12),
                _buildCaptureTile(
                  title: 'Driver Selfie',
                  subtitle: 'Tap to click front selfie',
                  icon: Icons.face_retouching_natural_rounded,
                  imagePath: _selfiePhotoPath,
                  isBusy: _capturingSelfie,
                  onTap: () => _capturePhoto(isMeter: false),
                ),
              ],
            ),
            const SizedBox(height: 14),
            TextField(
              controller: _odometerController,
              keyboardType: TextInputType.number,
              decoration: InputDecoration(
                labelText: 'Odometer KM Reading (Optional)',
                hintText: 'e.g. 24518',
                prefixIcon: const Icon(Icons.pin_outlined, size: 20),
                border: OutlineInputBorder(
                  borderRadius: BorderRadius.circular(12),
                ),
                contentPadding: const EdgeInsets.symmetric(
                  horizontal: 12,
                  vertical: 12,
                ),
              ),
            ),
            const SizedBox(height: 16),
            ElevatedButton(
              onPressed: _canSubmit
                  ? () {
                      Navigator.pop(
                        context,
                        DriverDutyVerificationResult(
                          meterPhotoPath: _meterPhotoPath!,
                          selfiePhotoPath: _selfiePhotoPath!,
                          odometerReading:
                              _odometerController.text.trim().isEmpty
                                  ? null
                                  : _odometerController.text.trim(),
                        ),
                      );
                    }
                  : null,
              style: ElevatedButton.styleFrom(
                backgroundColor: accent,
                foregroundColor: Colors.white,
                disabledBackgroundColor: const Color(0xFFE5E7EB),
                disabledForegroundColor: _greySub,
                minimumSize: const Size(double.infinity, 50),
                shape: RoundedRectangleBorder(
                  borderRadius: BorderRadius.circular(14),
                ),
              ),
              child: Text(
                _canSubmit
                    ? (goingOnline
                        ? 'Upload & Go Online'
                        : 'Upload & Go Offline')
                    : 'Capture Meter Photo & Selfie First',
                style: const TextStyle(
                  fontSize: 14.5,
                  fontWeight: FontWeight.w800,
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
