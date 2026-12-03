// lib/services/driver_auth_service.dart
import 'dart:convert';
import 'dart:io';
import 'package:geolocator/geolocator.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import '../models/driver.dart';
import 'fcm_service.dart';
import 'driver_background_tracking_service.dart';
import '../utils/app_config.dart';

final String _baseUrl = '$kApiHost/driver';
const Duration _timeout = Duration(seconds: 15);

// SharedPreferences keys
const _kToken = 'driver_token';
const _kDriver = 'driver_profile';

class DriverAuthResult {
  final bool success;
  final String message;
  final String? token;
  final Driver? driver;

  const DriverAuthResult({
    required this.success,
    required this.message,
    this.token,
    this.driver,
  });
}

class DriverStatusUpdateResult {
  final bool success;
  final String message;
  final String? meterPhotoUrl;
  final String? selfiePhotoUrl;

  const DriverStatusUpdateResult({
    required this.success,
    required this.message,
    this.meterPhotoUrl,
    this.selfiePhotoUrl,
  });
}

class DriverAuthService {
  DriverAuthService._();
  static final DriverAuthService instance = DriverAuthService._();

  Future<DriverAuthResult> signUp({
    required String fullName,
    required String email,
    required String password,
    required String confirmPassword,
    required String vehicleNumber,
    required String phoneNumber,
    double? latitude,
    double? longitude,
  }) async {
    try {
      final fcmToken = await FcmService.instance.getToken();
      double? lat = latitude;
      double? lng = longitude;
      if (lat == null || lng == null) {
        try {
          final permission = await Geolocator.checkPermission();
          if (permission == LocationPermission.always || permission == LocationPermission.whileInUse) {
            final pos = await Geolocator.getCurrentPosition(desiredAccuracy: LocationAccuracy.medium)
                .timeout(const Duration(seconds: 3));
            lat = pos.latitude;
            lng = pos.longitude;
          }
        } catch (_) {}
      }

      final Map<String, dynamic> reqBody = {
        'full_name': fullName.trim(),
        'email': email.trim().toLowerCase(),
        'password': password,
        'confirm_password': confirmPassword,
        'vehicle_number': vehicleNumber.trim(),
        'phone_number': phoneNumber.trim(),
      };
      if (lat != null && lng != null && lat != 0.0 && lng != 0.0) {
        reqBody['latitude'] = lat;
        reqBody['longitude'] = lng;
      }
      if (fcmToken != null && fcmToken.isNotEmpty) {
        reqBody['fcm_token'] = fcmToken;
      }

      final response = await http
          .post(
            Uri.parse('$_baseUrl/signup'),
            headers: {'Content-Type': 'application/json; charset=utf-8'},
            body: jsonEncode(reqBody),
          )
          .timeout(_timeout);

      final body = jsonDecode(response.body) as Map<String, dynamic>;
      final bool ok = body['success'] == true;

      if (ok) {
        final data = body['data'] as Map<String, dynamic>;
        final token = data['token'] as String;
        final driver = Driver.fromJson(data['driver'] as Map<String, dynamic>);
        await _persist(token, driver);
        return DriverAuthResult(
          success: true,
          message: body['message'] as String,
          token: token,
          driver: driver,
        );
      }

      return DriverAuthResult(
        success: false,
        message: body['message'] as String? ?? 'Sign up failed.',
      );
    } on SocketException {
      return const DriverAuthResult(
        success: false,
        message: 'Cannot connect to server. Is the PHP server running?',
      );
    } catch (e) {
      return DriverAuthResult(success: false, message: 'Error: $e');
    }
  }

  Future<DriverAuthResult> login({
    required String email,
    required String password,
  }) async {
    try {
      final fcmToken = await FcmService.instance.getToken();
      final Map<String, dynamic> reqBody = {
        'email': email.trim().toLowerCase(),
        'password': password,
      };
      if (fcmToken != null && fcmToken.isNotEmpty) {
        reqBody['fcm_token'] = fcmToken;
      }

      final response = await http
          .post(
            Uri.parse('$_baseUrl/login'),
            headers: {'Content-Type': 'application/json; charset=utf-8'},
            body: jsonEncode(reqBody),
          )
          .timeout(_timeout);

      final body = jsonDecode(response.body) as Map<String, dynamic>;
      final bool ok = body['success'] == true;

      if (ok) {
        final data = body['data'] as Map<String, dynamic>;
        final token = data['token'] as String;
        final driver = Driver.fromJson(data['driver'] as Map<String, dynamic>);
        await _persist(token, driver);
        return DriverAuthResult(
          success: true,
          message: body['message'] as String,
          token: token,
          driver: driver,
        );
      }

      return DriverAuthResult(
        success: false,
        message: body['message'] as String? ?? 'Login failed.',
      );
    } on SocketException {
      return const DriverAuthResult(
        success: false,
        message: 'Cannot connect to server. Is the PHP server running?',
      );
    } catch (e) {
      return DriverAuthResult(success: false, message: 'Error: $e');
    }
  }

  Future<DriverStatusUpdateResult> updateStatus({
    required bool isOnline,
    String? meterPhotoPath,
    String? selfiePhotoPath,
    String? odometerReading,
    double? latitude,
    double? longitude,
  }) async {
    try {
      final token = await getSavedToken();
      if (token == null) {
        return const DriverStatusUpdateResult(
          success: false,
          message: 'Please log in again.',
        );
      }

      final request = http.MultipartRequest('POST', Uri.parse('$_baseUrl/status'));
      request.headers['Authorization'] = 'Bearer $token';
      request.fields['is_online'] = isOnline ? '1' : '0';

      if (latitude != null && longitude != null) {
        request.fields['latitude'] = latitude.toString();
        request.fields['longitude'] = longitude.toString();
      }
      if (odometerReading != null && odometerReading.trim().isNotEmpty) {
        request.fields['odometer_reading'] = odometerReading.trim();
      }
      if (meterPhotoPath != null && meterPhotoPath.isNotEmpty) {
        request.files.add(
          await http.MultipartFile.fromPath('meter_photo', meterPhotoPath),
        );
      }
      if (selfiePhotoPath != null && selfiePhotoPath.isNotEmpty) {
        request.files.add(
          await http.MultipartFile.fromPath('selfie_photo', selfiePhotoPath),
        );
      }

      final streamed = await request.send().timeout(const Duration(seconds: 30));
      final rawResp = await streamed.stream.bytesToString();
      final body = jsonDecode(rawResp) as Map<String, dynamic>;
      final success = body['success'] == true;
      final data = body['data'] is Map<String, dynamic>
          ? body['data'] as Map<String, dynamic>
          : const <String, dynamic>{};

      if (success) {
        final saved = await getSavedDriver();
        if (saved != null) {
          final updated = Driver(
            id: saved.id,
            fullName: saved.fullName,
            email: saved.email,
            vehicleNumber: saved.vehicleNumber,
            phoneNumber: saved.phoneNumber,
            isOnline: isOnline,
            totalDeliveries: saved.totalDeliveries,
            completionRate: saved.completionRate,
            rating: saved.rating,
            yearsOnPlatform: saved.yearsOnPlatform,
          );
          final prefs = await SharedPreferences.getInstance();
          await prefs.setString(_kDriver, jsonEncode(updated.toJson()));
        }
      }

      return DriverStatusUpdateResult(
        success: success,
        message: body['message'] as String? ??
            (success ? 'Status updated.' : 'Could not update status.'),
        meterPhotoUrl: data['meter_photo_url']?.toString(),
        selfiePhotoUrl: data['selfie_photo_url']?.toString(),
      );
    } on SocketException {
      return const DriverStatusUpdateResult(
        success: false,
        message: 'Network error. Check your internet connection.',
      );
    } catch (e) {
      return DriverStatusUpdateResult(
        success: false,
        message: 'Error updating status: $e',
      );
    }
  }

  Future<void> logout() async {
    await DriverBackgroundTrackingService.instance.stopTracking();
    final prefs = await SharedPreferences.getInstance();
    await prefs.remove(_kToken);
    await prefs.remove(_kDriver);
    await prefs.remove('active_role');
  }

  Future<void> _persist(String token, Driver driver) async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString(_kToken, token);
    await prefs.setString(_kDriver, jsonEncode(driver.toJson()));
    await prefs.setString('active_role', 'driver');
    // Register FCM token for Driver
    FcmService.instance.registerToken('driver');
  }

  Future<String?> getSavedToken() async {
    final prefs = await SharedPreferences.getInstance();
    return prefs.getString(_kToken);
  }

  Future<Driver?> getSavedDriver() async {
    final prefs = await SharedPreferences.getInstance();
    final raw = prefs.getString(_kDriver);
    if (raw == null) return null;
    return Driver.fromJson(jsonDecode(raw) as Map<String, dynamic>);
  }

  Future<bool> isLoggedIn() async {
    final token = await getSavedToken();
    return token != null && token.isNotEmpty;
  }
}
