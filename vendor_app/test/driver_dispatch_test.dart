import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:vendor_app/models/order.dart';
import 'package:vendor_app/screens/welcome_screen.dart';
import 'package:vendor_app/services/driver_order_service.dart';
import 'package:vendor_app/services/order_service.dart';
import 'package:vendor_app/services/websocket_service.dart';
import 'package:vendor_app/theme/app_theme.dart';
import 'package:vendor_app/widgets/driver_dispatch_sheet.dart';

void main() {
  group('Nearest-Driver Cascade Dispatch Models', () {
    test('DriverOrderRequest parses backend offer payload accurately', () {
      final req = DriverOrderRequest.fromJson({
        'request_id': 42,
        'order_id': 108,
        'driver_id': 7,
        'hotel_name': 'Annapurna Mess',
        'pickup_address': 'FC Road, Pune',
        'drop_address': 'Kothrud, Pune',
        'grand_total': 180.5,
        'driver_earning': 45.0,
        'distance_km': 1.35,
        'drop_distance': 3.8,
        'expires_in_seconds': 27,
        'hotel_lat': 18.5284,
        'hotel_lng': 73.8412,
      });

      expect(req.requestId, 42);
      expect(req.orderId, 108);
      expect(req.driverId, 7);
      expect(req.hotelName, 'Annapurna Mess');
      expect(req.pickupAddress, 'FC Road, Pune');
      expect(req.dropAddress, 'Kothrud, Pune');
      expect(req.driverEarning, 45.0);
      expect(req.distanceKm, 1.35);
      expect(req.dropDistanceKm, 3.8);
      expect(req.expiresInSeconds, 27);
    });

    test('DriverDispatchSnapshot parses live cascade snapshot fields', () {
      final snap = DriverDispatchSnapshot.fromJson({
        'order_id': 108,
        'order_status': 'ready',
        'dispatch_status': 'pending',
        'driver_id': 9,
        'driver_name': 'Rahul Patil',
        'vehicle_number': 'MH12XY9988',
        'distance_km': 2.4,
        'expires_in_seconds': 22,
        'attempt_number': 2,
        'total_candidates': 4,
        'rejected_count': 1,
        'expired_count': 0,
      });

      expect(snap.orderId, 108);
      expect(snap.dispatchStatus, 'pending');
      expect(snap.driverId, 9);
      expect(snap.driverName, 'Rahul Patil');
      expect(snap.distanceKm, 2.4);
      expect(snap.expiresInSeconds, 22);
      expect(snap.attemptNumber, 2);
      expect(snap.totalCandidates, 4);
      expect(snap.rejectedCount, 1);
    });

    test('VendorOrder & DriverOnline parse dispatch & distance fields cleanly', () {
      final order = VendorOrder.fromJson({
        'order_id': 200,
        'customer_id': 5,
        'hotel_id': 3,
        'subtotal': 100,
        'delivery_fee': 20,
        'tax_amount': 5,
        'grand_total': 125,
        'wallet_deducted': 0,
        'payment_method': 'UPI',
        'delivery_address': 'Karve Nagar',
        'status': 'ready',
        'created_at': '2026-12-02 12:00:00',
        'customer_name': 'Anush',
        'customer_email': 'a@b.com',
        'hotel_name': 'Swaad Kitchen',
        'dispatch_status': 'pending',
        'dispatch_driver_name': 'Amit Verma',
        'dispatch_distance_km': 1.15,
        'dispatch_expires_in': 19,
        'items': [],
      });

      expect(order.dispatchStatus, 'pending');
      expect(order.dispatchDriverName, 'Amit Verma');
      expect(order.dispatchDistanceKm, 1.15);
      expect(order.dispatchExpiresIn, 19);

      final drv = DriverOnline.fromJson({
        'id': 11,
        'full_name': 'Vikram',
        'vehicle_number': 'MH14AB1234',
        'phone_number': '9876543210',
        'active_order_count': 0,
        'max_capacity': 3,
        'is_online': 1,
        'distance_km': 0.85,
      });

      expect(drv.isOnline, true);
      expect(drv.distanceKm, 0.85);
    });

    test('WebSocketService deduplicates per (orderId, requestId) offer key', () {
      final ws = WebSocketService.instance;
      expect(ws.isDispatchOfferProcessed('108_41'), false);
      ws.markDispatchOfferProcessed('108_41');
      expect(ws.isDispatchOfferProcessed('108_41'), true);
      // Escalated attempt for same order gets a new requestId so it is not suppressed
      expect(ws.isDispatchOfferProcessed('108_42'), false);
    });
  });

  group('WelcomeScreen Driver Onboarding Entry', () {
    testWidgets('displays Register Driver and Driver Login buttons', (tester) async {
      await tester.pumpWidget(
        const MaterialApp(home: WelcomeScreen()),
      );
      await tester.pump(const Duration(milliseconds: 800));

      expect(find.text('Delivery Partner'), findsOneWidget);
      expect(find.text('Register Driver'), findsOneWidget);
      expect(find.text('Driver Login'), findsOneWidget);
    });
  });

  group('DriverDispatchSheet Dialog Layout', () {
    testWidgets('does not squeeze Row text when AppTheme ElevatedButtonTheme uses infinite width', (tester) async {
      await tester.pumpWidget(
        MaterialApp(
          theme: AppTheme.light,
          home: Scaffold(
            body: Center(
              child: Dialog(
                insetPadding: const EdgeInsets.symmetric(horizontal: 24, vertical: 40),
                child: ConstrainedBox(
                  constraints: const BoxConstraints(maxWidth: 480),
                  child: DriverDispatchSheet(
                    orderId: 191,
                    onAssigned: () {},
                    initialSnapshot: DriverDispatchSnapshot(
                      orderId: 191,
                      dispatchStatus: 'exhausted',
                      totalCandidates: 2,
                    ),
                    initialDrivers: [
                      DriverOnline(
                        id: 1,
                        fullName: 'sushantbhawal',
                        vehicleNumber: 'MH12AB1234',
                        phoneNumber: '9876543210',
                        activeOrderCount: 0,
                        maxCapacity: 3,
                        isOnline: true,
                        distanceKm: 1.2,
                      ),
                    ],
                  ),
                ),
              ),
            ),
          ),
        ),
      );
      await tester.pump();

      expect(find.text('Transfer Order #191'), findsOneWidget);
      expect(find.text('sushantbhawal'), findsOneWidget);
      expect(find.text('Assign'), findsOneWidget);

      final nameBox = tester.getSize(find.text('sushantbhawal'));
      expect(nameBox.width, greaterThan(80));
      expect(nameBox.height, lessThan(30));
    });
  });
}
