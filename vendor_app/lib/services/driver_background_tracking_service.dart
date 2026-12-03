import 'dart:async';
import 'dart:convert';
import 'dart:ui';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_background_service/flutter_background_service.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:geolocator/geolocator.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import '../utils/app_config.dart';

const String _kTrackingChannelId = 'driver_tracking_channel';
const int _kTrackingNotificationId = 8899;
const String _kTokenKey = 'driver_token';
const String _kDriverKey = 'driver_profile';
const String _kDisclosureShownKey = 'driver_bg_location_disclosure_shown';

@pragma('vm:entry-point')
Future<bool> onDriverIosBackground(ServiceInstance service) async {
  DartPluginRegistrant.ensureInitialized();
  return true;
}

@pragma('vm:entry-point')
Future<void> onDriverBackgroundStart(ServiceInstance service) async {
  DartPluginRegistrant.ensureInitialized();

  StreamSubscription<Position>? positionSub;
  Timer? heartbeatTimer;
  DateTime? lastSentAt;
  bool isDisposed = false;

  Future<void> stopEverything() async {
    if (isDisposed) return;
    isDisposed = true;
    heartbeatTimer?.cancel();
    await positionSub?.cancel();
    await service.stopSelf();
  }

  service.on('stopService').listen((_) async {
    await stopEverything();
  });

  Future<Map<String, dynamic>?> readDriverSession() async {
    try {
      final prefs = await SharedPreferences.getInstance();
      await prefs.reload();
      if (prefs.getString('active_role') != 'driver') return null;
      final token = prefs.getString(_kTokenKey);
      final rawDriver = prefs.getString(_kDriverKey);
      if (token == null || token.isEmpty || rawDriver == null) return null;

      final driverMap = jsonDecode(rawDriver) as Map<String, dynamic>;
      final isOnlineVal = driverMap['is_online'];
      final bool isOnline = isOnlineVal == true ||
          isOnlineVal == 1 ||
          isOnlineVal?.toString() == '1';
      if (!isOnline) return null;

      return {'token': token, 'driver': driverMap};
    } catch (_) {
      return null;
    }
  }

  Future<void> postPosition(Position pos) async {
    if (isDisposed) return;
    final session = await readDriverSession();
    if (session == null) {
      await stopEverything();
      return;
    }

    final now = DateTime.now();
    if (lastSentAt != null && now.difference(lastSentAt!).inSeconds < 8) {
      return;
    }
    lastSentAt = now;

    try {
      await http
          .post(
            Uri.parse('$kApiHost/driver/location'),
            headers: {
              'Content-Type': 'application/json',
              'Authorization': 'Bearer ${session['token']}',
            },
            body: jsonEncode({
              'latitude': pos.latitude,
              'longitude': pos.longitude,
            }),
          )
          .timeout(const Duration(seconds: 10));
    } catch (e) {
      debugPrint('DriverBackgroundTrackingService post error: $e');
    }
  }

  Future<void> pollAndSend() async {
    if (isDisposed) return;
    final session = await readDriverSession();
    if (session == null) {
      await stopEverything();
      return;
    }

    try {
      final serviceEnabled = await Geolocator.isLocationServiceEnabled();
      if (!serviceEnabled) return;

      final perm = await Geolocator.checkPermission();
      if (perm == LocationPermission.denied ||
          perm == LocationPermission.deniedForever) {
        return;
      }

      Position? pos;
      try {
        pos = await Geolocator.getCurrentPosition(
          desiredAccuracy: LocationAccuracy.high,
        ).timeout(const Duration(seconds: 10));
      } catch (_) {
        pos = await Geolocator.getLastKnownPosition();
      }
      if (pos != null) {
        await postPosition(pos);
      }
    } catch (e) {
      debugPrint('DriverBackgroundTrackingService poll error: $e');
    }
  }

  // Immediate first sync + distance stream + 15-second heartbeat fallback.
  await pollAndSend();

  try {
    const streamSettings = LocationSettings(
      accuracy: LocationAccuracy.high,
      distanceFilter: 25,
    );
    positionSub =
        Geolocator.getPositionStream(locationSettings: streamSettings).listen(
      (pos) => postPosition(pos),
      onError: (_) {},
    );
  } catch (_) {}

  heartbeatTimer = Timer.periodic(const Duration(seconds: 15), (_) async {
    await pollAndSend();
  });
}

/// Manages always-on foreground-service location tracking while a driver is Online.
class DriverBackgroundTrackingService {
  DriverBackgroundTrackingService._();
  static final DriverBackgroundTrackingService instance =
      DriverBackgroundTrackingService._();

  bool _initialized = false;

  bool get _isMobilePlatform =>
      !kIsWeb &&
      (defaultTargetPlatform == TargetPlatform.android ||
          defaultTargetPlatform == TargetPlatform.iOS);

  Future<void> initialize() async {
    if (_initialized || !_isMobilePlatform) return;

    if (defaultTargetPlatform == TargetPlatform.android) {
      final notifications = FlutterLocalNotificationsPlugin();
      const channel = AndroidNotificationChannel(
        _kTrackingChannelId,
        'Driver Live Location',
        description:
            'Keeps live GPS tracking active while you are Online for deliveries.',
        importance: Importance.low,
      );
      await notifications
          .resolvePlatformSpecificImplementation<
              AndroidFlutterLocalNotificationsPlugin>()
          ?.createNotificationChannel(channel);
    }

    final service = FlutterBackgroundService();
    await service.configure(
      androidConfiguration: AndroidConfiguration(
        onStart: onDriverBackgroundStart,
        autoStart: false,
        autoStartOnBoot: false,
        isForegroundMode: true,
        notificationChannelId: _kTrackingChannelId,
        initialNotificationTitle: 'Hungrily Rider • You are Online',
        initialNotificationContent:
            'Live GPS tracking is active even when screen is off',
        foregroundServiceNotificationId: _kTrackingNotificationId,
        foregroundServiceTypes: const [AndroidForegroundType.location],
      ),
      iosConfiguration: IosConfiguration(
        autoStart: false,
        onForeground: onDriverBackgroundStart,
        onBackground: onDriverIosBackground,
      ),
    );
    _initialized = true;
  }

  /// Ensures location services + permissions are granted, displaying a clear
  /// Play-Store-compliant disclosure before asking for background ("Always") access.
  Future<bool> ensureLocationReady(BuildContext context) async {
    final serviceEnabled = await Geolocator.isLocationServiceEnabled();
    if (!serviceEnabled) {
      if (context.mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text('Please turn on GPS / Location Services to go Online.'),
            behavior: SnackBarBehavior.floating,
          ),
        );
      }
      await Geolocator.openLocationSettings();
      return false;
    }

    LocationPermission permission = await Geolocator.checkPermission();
    if (permission == LocationPermission.denied) {
      if (context.mounted) {
        final accepted = await _showDisclosureDialog(context);
        if (!accepted) return false;
      }
      permission = await Geolocator.requestPermission();
    }

    if (permission == LocationPermission.deniedForever) {
      if (context.mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text(
              'Location permission is permanently denied. Enable it in Settings to go Online.',
            ),
            behavior: SnackBarBehavior.floating,
          ),
        );
      }
      await Geolocator.openAppSettings();
      return false;
    }

    if (permission == LocationPermission.denied) {
      return false;
    }

    if (permission == LocationPermission.whileInUse && context.mounted) {
      final prefs = await SharedPreferences.getInstance();
      final alreadyPrompted = prefs.getBool(_kDisclosureShownKey) ?? false;
      if (!alreadyPrompted) {
        await prefs.setBool(_kDisclosureShownKey, true);
        if (context.mounted) {
          final upgrade = await _showDisclosureDialog(context, isUpgradeToAlways: true);
          if (upgrade) {
            await Geolocator.requestPermission();
          }
        }
      }
    }

    return true;
  }

  Future<bool> _showDisclosureDialog(
    BuildContext context, {
    bool isUpgradeToAlways = false,
  }) async {
    final res = await showDialog<bool>(
      context: context,
      barrierDismissible: false,
      builder: (ctx) => AlertDialog(
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)),
        title: const Row(
          children: [
            Icon(Icons.my_location_rounded, color: Color(0xFFF58220)),
            SizedBox(width: 10),
            Expanded(
              child: Text(
                'Always-On Delivery Location',
                style: TextStyle(fontSize: 17, fontWeight: FontWeight.w800),
              ),
            ),
          ],
        ),
        content: Text(
          isUpgradeToAlways
              ? 'To assign nearby orders and track active deliveries reliably even when your phone screen is off or Google Maps is open, please choose "Allow all the time" for Location.'
              : 'Hungrily Rider collects your live location data even when the app is closed or running in the background while you are Online, so nearby orders can be dispatched and tracked.',
          style: const TextStyle(fontSize: 13.5, height: 1.45),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx, false),
            child: const Text('Not Now'),
          ),
          ElevatedButton(
            style: ElevatedButton.styleFrom(
              backgroundColor: const Color(0xFFF58220),
              foregroundColor: Colors.white,
              shape: RoundedRectangleBorder(
                borderRadius: BorderRadius.circular(10),
              ),
            ),
            onPressed: () => Navigator.pop(ctx, true),
            child: Text(isUpgradeToAlways ? 'Allow All Time' : 'Continue'),
          ),
        ],
      ),
    );
    return res ?? false;
  }

  Future<void> startTracking() async {
    if (!_isMobilePlatform) return;
    try {
      await initialize();
      final service = FlutterBackgroundService();
      final running = await service.isRunning();
      if (!running) {
        await service.startService();
      }
    } catch (e) {
      debugPrint('DriverBackgroundTrackingService start error: $e');
    }
  }

  Future<void> stopTracking() async {
    if (!_isMobilePlatform) return;
    try {
      final service = FlutterBackgroundService();
      final running = await service.isRunning();
      if (running) {
        service.invoke('stopService');
      }
    } catch (e) {
      debugPrint('DriverBackgroundTrackingService stop error: $e');
    }
  }

  Future<void> syncWithSavedDriverState() async {
    if (!_isMobilePlatform) return;
    try {
      final prefs = await SharedPreferences.getInstance();
      if (prefs.getString('active_role') != 'driver') {
        await stopTracking();
        return;
      }
      final token = prefs.getString(_kTokenKey);
      final rawDriver = prefs.getString(_kDriverKey);
      if (token == null || token.isEmpty || rawDriver == null) {
        await stopTracking();
        return;
      }
      final driverMap = jsonDecode(rawDriver) as Map<String, dynamic>;
      final isOnlineVal = driverMap['is_online'];
      final bool isOnline = isOnlineVal == true ||
          isOnlineVal == 1 ||
          isOnlineVal?.toString() == '1';
      if (isOnline) {
        await startTracking();
      } else {
        await stopTracking();
      }
    } catch (_) {}
  }
}
