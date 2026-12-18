// lib/services/driver_order_service.dart
import 'dart:convert';
import 'package:http/http.dart' as http;
import 'driver_auth_service.dart';
import '../utils/app_config.dart';

final String _baseUrl = '$kApiHost/driver/orders';
const Duration _timeout = Duration(seconds: 15);

class DriverOrder {
  final int orderId;
  final String status;
  final double grandTotal;
  final String paymentMethod;
  final String deliveryAddress;
  final String createdAt;
  final String hotelName;
  final String hotelAddress;
  final double hotelLat;
  final double hotelLng;
  final double customerLat;
  final double customerLng;
  final String customerName;
  final String customerPhone;
  final String packagingType;

  const DriverOrder({
    required this.orderId,
    required this.status,
    required this.grandTotal,
    required this.paymentMethod,
    required this.deliveryAddress,
    required this.createdAt,
    required this.hotelName,
    required this.hotelAddress,
    required this.hotelLat,
    required this.hotelLng,
    required this.customerLat,
    required this.customerLng,
    required this.customerName,
    required this.customerPhone,
    this.packagingType = 'tiffin',
  });

  factory DriverOrder.fromJson(Map<String, dynamic> json) {
    return DriverOrder(
      orderId: int.tryParse(json['order_id'].toString()) ?? 0,
      status: json['status'] as String? ?? '',
      grandTotal: double.tryParse(json['grand_total'].toString()) ?? 0.0,
      paymentMethod: json['payment_method'] as String? ?? 'UPI',
      deliveryAddress: json['delivery_address'] as String? ?? '',
      createdAt: json['created_at'] as String? ?? '',
      hotelName: json['hotel_name'] as String? ?? '',
      hotelAddress: json['hotel_address'] as String? ?? '',
      hotelLat: double.tryParse(json['hotel_lat'].toString()) ?? 0.0,
      hotelLng: double.tryParse(json['hotel_lng'].toString()) ?? 0.0,
      customerLat: double.tryParse(json['customer_lat'].toString()) ?? 0.0,
      customerLng: double.tryParse(json['customer_lng'].toString()) ?? 0.0,
      customerName: json['customer_name'] as String? ?? '',
      customerPhone: json['customer_phone'] as String? ?? '',
      packagingType: (json['packaging_type'] ?? 'tiffin').toString(),
    );
  }
}

class DriverOrderRequest {
  final int requestId;
  final int orderId;
  final int driverId;
  final String hotelName;
  final String pickupAddress;
  final String dropAddress;
  final double grandTotal;
  final double driverEarning;
  final double distanceKm;
  final double dropDistanceKm;
  final int expiresInSeconds;
  final double hotelLat;
  final double hotelLng;

  const DriverOrderRequest({
    required this.requestId,
    required this.orderId,
    required this.driverId,
    required this.hotelName,
    required this.pickupAddress,
    required this.dropAddress,
    required this.grandTotal,
    required this.driverEarning,
    required this.distanceKm,
    required this.dropDistanceKm,
    required this.expiresInSeconds,
    required this.hotelLat,
    required this.hotelLng,
  });

  factory DriverOrderRequest.fromJson(Map<String, dynamic> json) {
    return DriverOrderRequest(
      requestId: int.tryParse((json['request_id'] ?? 0).toString()) ?? 0,
      orderId: int.tryParse((json['order_id'] ?? 0).toString()) ?? 0,
      driverId: int.tryParse((json['driver_id'] ?? 0).toString()) ?? 0,
      hotelName: json['hotel_name']?.toString() ?? 'Mess',
      pickupAddress: json['pickup_address']?.toString() ?? json['hotel_address']?.toString() ?? '',
      dropAddress: json['drop_address']?.toString() ?? json['delivery_address']?.toString() ?? '',
      grandTotal: double.tryParse((json['grand_total'] ?? 0).toString()) ?? 0.0,
      driverEarning: double.tryParse((json['driver_earning'] ?? 0).toString()) ?? 0.0,
      distanceKm: double.tryParse((json['distance_km'] ?? json['pickup_distance'] ?? 0).toString()) ?? 0.0,
      dropDistanceKm: double.tryParse((json['drop_distance'] ?? 0).toString()) ?? 0.0,
      expiresInSeconds: int.tryParse((json['expires_in_seconds'] ?? 30).toString()) ?? 30,
      hotelLat: double.tryParse((json['hotel_lat'] ?? 0).toString()) ?? 0.0,
      hotelLng: double.tryParse((json['hotel_lng'] ?? 0).toString()) ?? 0.0,
    );
  }
}

class DriverOrdersResponse {
  final List<DriverOrder> orders;
  final List<DriverOrderRequest> pendingRequests;

  const DriverOrdersResponse({
    required this.orders,
    required this.pendingRequests,
  });
}

class DriverOrderService {
  DriverOrderService._();
  static final DriverOrderService instance = DriverOrderService._();

  Future<DriverOrdersResponse> fetchOrdersWithRequests() async {
    try {
      final token = await DriverAuthService.instance.getSavedToken();
      if (token == null) {
        return const DriverOrdersResponse(orders: [], pendingRequests: []);
      }

      final response = await http.get(
        Uri.parse(_baseUrl),
        headers: {
          'Content-Type': 'application/json; charset=utf-8',
          'Authorization': 'Bearer $token',
        },
      ).timeout(_timeout);

      final body = jsonDecode(response.body) as Map<String, dynamic>;
      if (body['success'] == true && body['data'] is Map) {
        final data = body['data'] as Map<String, dynamic>;
        final ordersList = (data['orders'] as List? ?? [])
            .map((item) => DriverOrder.fromJson(item as Map<String, dynamic>))
            .toList();
        final reqList = (data['pending_requests'] as List? ?? [])
            .map((item) => DriverOrderRequest.fromJson(item as Map<String, dynamic>))
            .toList();
        return DriverOrdersResponse(orders: ordersList, pendingRequests: reqList);
      }
      return const DriverOrdersResponse(orders: [], pendingRequests: []);
    } catch (_) {
      return const DriverOrdersResponse(orders: [], pendingRequests: []);
    }
  }

  Future<List<DriverOrder>> fetchOrders() async {
    final res = await fetchOrdersWithRequests();
    return res.orders;
  }

  /// Respond to an incoming dispatch request: action = 'accept' | 'reject' | 'timeout'
  Future<Map<String, dynamic>> respondToOrderRequest({
    required int orderId,
    required String action,
  }) async {
    try {
      final token = await DriverAuthService.instance.getSavedToken();
      if (token == null) return {'success': false, 'message': 'No token'};

      final response = await http.post(
        Uri.parse('$_baseUrl/respond'),
        headers: {
          'Content-Type': 'application/json; charset=utf-8',
          'Authorization': 'Bearer $token',
        },
        body: jsonEncode({
          'order_id': orderId,
          'action': action,
        }),
      ).timeout(_timeout);

      final body = jsonDecode(response.body) as Map<String, dynamic>;
      return body;
    } catch (e) {
      return {'success': false, 'message': e.toString()};
    }
  }

  Future<Map<String, dynamic>> updateOrderStatus({
    required int orderId,
    required String status,
    String? otp,
  }) async {
    try {
      final token = await DriverAuthService.instance.getSavedToken();
      if (token == null) return {'success': false, 'message': 'No token'};

      final response = await http.post(
        Uri.parse('$_baseUrl/status'),
        headers: {
          'Content-Type': 'application/json; charset=utf-8',
          'Authorization': 'Bearer $token',
        },
        body: jsonEncode({
          'order_id': orderId,
          'status': status,
          if (otp != null) 'otp': otp,
        }),
      ).timeout(_timeout);

      final body = jsonDecode(response.body) as Map<String, dynamic>;
      return body;
    } catch (e) {
      return {'success': false, 'message': e.toString()};
    }
  }

  Future<Map<String, dynamic>> verifyTiffinOtp({
    required int orderId,
    required String otp,
  }) async {
    try {
      final token = await DriverAuthService.instance.getSavedToken();
      if (token == null) {
        return {'success': false, 'message': 'No driver token found.'};
      }

      final response = await http.post(
        Uri.parse('$_baseUrl/tiffin_verify'),
        headers: {
          'Content-Type': 'application/json; charset=utf-8',
          'Authorization': 'Bearer $token',
        },
        body: jsonEncode({
          'order_id': orderId,
          'otp': otp,
        }),
      ).timeout(_timeout);

      final body = jsonDecode(response.body) as Map<String, dynamic>;
      return body;
    } catch (e) {
      return {'success': false, 'message': 'Failed to verify OTP: $e'};
    }
  }

  Future<Map<String, dynamic>> checkPendingTiffin() async {
    try {
      final token = await DriverAuthService.instance.getSavedToken();
      if (token == null) {
        return {'success': false, 'message': 'No driver token found.'};
      }

      final response = await http.get(
        Uri.parse('$_baseUrl/pending_tiffin'),
        headers: {
          'Content-Type': 'application/json; charset=utf-8',
          'Authorization': 'Bearer $token',
        },
      ).timeout(_timeout);

      final body = jsonDecode(response.body) as Map<String, dynamic>;
      return body;
    } catch (e) {
      return {'success': false, 'message': 'Failed to check pending tiffin: $e'};
    }
  }
}
