// lib/screens/driver_home_shell.dart
import 'dart:async';
import 'dart:ui';
import 'package:flutter/material.dart';
import '../theme/app_theme.dart';
import 'driver_dashboard_tab.dart';
import 'driver_orders_tab.dart';
import 'driver_profile_tab.dart';
import '../services/websocket_service.dart';
import '../services/driver_order_service.dart';
import '../services/driver_auth_service.dart';
import '../services/fcm_service.dart';
import '../services/driver_background_tracking_service.dart';
import 'package:mobile_scanner/mobile_scanner.dart';

class DriverHomeShell extends StatefulWidget {
  const DriverHomeShell({super.key});

  @override
  @override
  State<DriverHomeShell> createState() => DriverHomeShellState();
}

class DriverHomeShellState extends State<DriverHomeShell> with TickerProviderStateMixin {
  int _currentIndex = 0;
  late PageController _pageController;
  late List<Widget> _tabs;
  OverlayEntry? _assignmentOverlay;
  Timer? _assignmentTimer;
  int? _activeOfferOrderId;
  OverlayEntry? _tiffinOverlay;
  StreamSubscription? _wsSubscription;
  final TextEditingController _tiffinOtpController = TextEditingController();

  // GlobalKey so we can call reload() on DriverOrdersTab when a new order arrives
  final GlobalKey<DriverOrdersTabState> _ordersTabKey = GlobalKey<DriverOrdersTabState>();

  late List<AnimationController> _iconControllers;
  late List<Animation<double>> _iconScales;

  static const _navItems = [
    _NavItem(icon: Icons.delivery_dining_rounded, activeIcon: Icons.delivery_dining_rounded, label: 'Home'),
    _NavItem(icon: Icons.receipt_long_outlined, activeIcon: Icons.receipt_long_rounded, label: 'Orders'),
    _NavItem(icon: Icons.person_outline_rounded, activeIcon: Icons.person_rounded, label: 'Profile'),
  ];

  @override
  void initState() {
    super.initState();
    _pageController = PageController();

    // Pass the GlobalKey so we can call reload() from outside
    _tabs = [
      const DriverDashboardTab(),
      DriverOrdersTab(key: _ordersTabKey),
      const DriverProfileTab(),
    ];

    _iconControllers = List.generate(
      _navItems.length,
      (_) => AnimationController(
        vsync: this,
        duration: const Duration(milliseconds: 350),
      ),
    );
    _iconScales = _iconControllers.map((ctrl) {
      return TweenSequence<double>([
        TweenSequenceItem(
            tween: Tween(begin: 1.0, end: 1.28).chain(CurveTween(curve: Curves.easeOut)),
            weight: 40),
        TweenSequenceItem(
            tween: Tween(begin: 1.28, end: 1.0).chain(CurveTween(curve: Curves.elasticOut)),
            weight: 60),
      ]).animate(ctrl);
    }).toList();

    _iconControllers[0].forward(from: 0);

    // Connect WebSocket and listen for notifications
    WebSocketService.instance.connect(role: 'driver');
    FcmService.instance.registerToken('driver');
    DriverBackgroundTrackingService.instance.syncWithSavedDriverState();
    _startWSListener();
    _subscribeDriverChannelOnLoad();
  }

  Future<void> _subscribeDriverChannelOnLoad() async {
    try {
      final driver = await DriverAuthService.instance.getSavedDriver();
      if (driver != null && driver.id > 0) {
        debugPrint('DriverHomeShell: Subscribing to driver channel driver_${driver.id}');
        await WebSocketService.instance.subscribeToDriver(driver.id);
      }
    } catch (e) {
      debugPrint('DriverHomeShell: Error subscribing to driver channel on load: $e');
    }
  }

  void _startWSListener() {
    _wsSubscription = WebSocketService.instance.messages.listen((msg) {
      try {
        final event = msg['event'] as String?;
        final eventData = msg['data'];
        
        debugPrint('DriverHomeShell: Received WebSocket event: $event');

        if (eventData == null) return;

        if (event == 'ORDER_ASSIGNED' ||
            event == 'order_assigned' ||
            event == 'DRIVER_ORDER_REQUEST' ||
            event == 'driver_order_request') {
          _showAssignmentNotification(eventData);
        } else if (event == 'DRIVER_REQUEST_CANCELLED') {
          final cancelledOrderId = eventData is Map
              ? (int.tryParse((eventData['order_id'] ?? '').toString()) ?? 0)
              : 0;
          if (_activeOfferOrderId == null || cancelledOrderId == 0 || cancelledOrderId == _activeOfferOrderId) {
            _dismissAssignmentOverlay();
          }
          _ordersTabKey.currentState?.reload();
        } else if (event == 'tiffin-return-required' || event == 'PENDING_TIFFIN_RETURN') {
          showTiffinReturnPopup(eventData);
        } else if (event == 'TIFFIN_RETURN_CONFIRMED' || event == 'tiffin-return-completed') {
          final hotelName = eventData is Map ? (eventData['hotel_name']?.toString() ?? 'Restaurant') : 'Restaurant';
          _dismissTiffinReturnPopup(hotelName: hotelName);
        }
      } catch (e, stack) {
        debugPrint('DriverHomeShell WS Listener Error: $e\n$stack');
        if (mounted) {
          ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(
              content: Text('WS Listener Error: $e'),
              backgroundColor: AppColors.error,
              duration: const Duration(seconds: 8),
            ),
          );
        }
      }
    });
  }

  void showTiffinReturnPopup(dynamic data) {
    debugPrint('DriverHomeShell: _showTiffinReturnPopup called with: $data');
    try {
      if (!mounted) {
        debugPrint('DriverHomeShell: Not mounted, skipping dialog.');
        return;
      }
      
      final previousOrderId = data['pending_tiffin_order_id'] ?? data['previous_order_id'] ?? data['order_id'] ?? 0;
      final hotelName = data['hotel_name']?.toString() ?? 'Restaurant';

      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (!mounted) return;

        if (_tiffinOverlay != null) {
          debugPrint('DriverHomeShell: Overlay already showing, removing old one.');
          _tiffinOverlay?.remove();
          _tiffinOverlay = null;
        }

        // Clear OTP controller before displaying
        _tiffinOtpController.clear();

        _tiffinOverlay = OverlayEntry(
          builder: (context) {
            bool isVerifying = false;
            bool isVerified = false;
            bool showScanner = false;
            bool showManualInput = false;
            String? errorMessage;
            String? successMessage;

            return Positioned.fill(
              child: StatefulBuilder(
                builder: (context, setState) {
                  return Stack(
                    children: [
                      // Full-screen blurred backdrop
                      BackdropFilter(
                        filter: ImageFilter.blur(sigmaX: 8, sigmaY: 8),
                        child: Container(
                          color: Colors.black.withOpacity(0.55),
                        ),
                      ),
                      // Centered Popup Card
                      Center(
                        child: SingleChildScrollView(
                          physics: const BouncingScrollPhysics(),
                          padding: const EdgeInsets.symmetric(horizontal: 20.0, vertical: 32.0),
                          child: Material(
                            color: Colors.transparent,
                            child: Container(
                              decoration: BoxDecoration(
                                color: const Color(0xFF151522),
                                borderRadius: BorderRadius.circular(24),
                                border: Border.all(
                                  color: Colors.white.withOpacity(0.08),
                                  width: 1,
                                ),
                              ),
                              padding: const EdgeInsets.all(20.0),
                              child: Column(
                                mainAxisSize: MainAxisSize.min,
                                children: [
                                  Container(
                                    padding: const EdgeInsets.all(14),
                                    decoration: BoxDecoration(
                                      color: AppColors.primary.withOpacity(0.15),
                                      shape: BoxShape.circle,
                                    ),
                                    child: const Icon(
                                      Icons.assignment_return_rounded,
                                      color: AppColors.primary,
                                      size: 32,
                                    ),
                                  ),
                                  const SizedBox(height: 18),
                                  Container(
                                    padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
                                    decoration: BoxDecoration(
                                      color: AppColors.success.withOpacity(0.2),
                                      borderRadius: BorderRadius.circular(20),
                                      border: Border.all(color: AppColors.success.withOpacity(0.5)),
                                    ),
                                    child: const Row(
                                      mainAxisSize: MainAxisSize.min,
                                      children: [
                                        Icon(Icons.check_circle_rounded, color: AppColors.success, size: 16),
                                        SizedBox(width: 6),
                                        Text(
                                          'Delivery Successful ✓',
                                          style: TextStyle(
                                            fontSize: 12,
                                            fontWeight: FontWeight.bold,
                                            color: AppColors.success,
                                          ),
                                        ),
                                      ],
                                    ),
                                  ),
                                  const SizedBox(height: 14),
                                  const Text(
                                    'Previous Tiffin Return Required',
                                    textAlign: TextAlign.center,
                                    style: TextStyle(
                                      fontSize: 18,
                                      fontWeight: FontWeight.w900,
                                      color: Colors.white,
                                    ),
                                  ),
                                  const SizedBox(height: 8),
                                  Text(
                                    'Please verify the empty tiffin container from $hotelName before continuing.',
                                    textAlign: TextAlign.center,
                                    style: TextStyle(
                                      fontSize: 13,
                                      color: Colors.white.withOpacity(0.7),
                                    ),
                                  ),
                                  const SizedBox(height: 20),

                                  // Details Card
                                  Container(
                                    padding: const EdgeInsets.all(16),
                                    decoration: BoxDecoration(
                                      color: Colors.white.withOpacity(0.04),
                                      borderRadius: BorderRadius.circular(16),
                                      border: Border.all(
                                        color: Colors.white.withOpacity(0.08),
                                      ),
                                    ),
                                    child: Column(
                                      children: [
                                        Row(
                                          mainAxisAlignment: MainAxisAlignment.spaceBetween,
                                          children: [
                                            Text(
                                              'Mess:',
                                              style: TextStyle(color: Colors.white.withOpacity(0.4), fontSize: 12),
                                            ),
                                            Text(
                                              hotelName,
                                              style: const TextStyle(color: Colors.white, fontWeight: FontWeight.bold, fontSize: 13),
                                            ),
                                          ],
                                        ),
                                        const SizedBox(height: 8),
                                        Row(
                                          mainAxisAlignment: MainAxisAlignment.spaceBetween,
                                          children: [
                                            Text(
                                              'Prev Order ID:',
                                              style: TextStyle(color: Colors.white.withOpacity(0.4), fontSize: 12),
                                            ),
                                            Text(
                                              '#$previousOrderId',
                                              style: const TextStyle(color: Colors.white, fontWeight: FontWeight.bold, fontSize: 13),
                                            ),
                                          ],
                                        ),
                                      ],
                                    ),
                                  ),
                                  const SizedBox(height: 20),

                                  if (errorMessage != null) ...[
                                    Container(
                                      padding: const EdgeInsets.all(12),
                                      margin: const EdgeInsets.only(bottom: 16),
                                      decoration: BoxDecoration(
                                        color: AppColors.error.withOpacity(0.15),
                                        borderRadius: BorderRadius.circular(12),
                                        border: Border.all(color: AppColors.error.withOpacity(0.4)),
                                      ),
                                      child: Row(
                                        children: [
                                          const Icon(Icons.error_outline_rounded, color: AppColors.error, size: 20),
                                          const SizedBox(width: 8),
                                          Expanded(
                                            child: Text(
                                              errorMessage!,
                                              style: const TextStyle(color: AppColors.error, fontSize: 12, fontWeight: FontWeight.bold),
                                            ),
                                          ),
                                        ],
                                      ),
                                    ),
                                  ],

                                  if (isVerified) ...[
                                    Container(
                                      width: double.infinity,
                                      padding: const EdgeInsets.all(16),
                                      margin: const EdgeInsets.only(bottom: 20),
                                      decoration: BoxDecoration(
                                        color: AppColors.success.withOpacity(0.15),
                                        borderRadius: BorderRadius.circular(16),
                                        border: Border.all(color: AppColors.success.withOpacity(0.4)),
                                      ),
                                      child: Column(
                                        children: [
                                          const Icon(Icons.check_circle_rounded, color: AppColors.success, size: 56),
                                          const SizedBox(height: 12),
                                          const Text(
                                            'Tiffin Verified Successfully!',
                                            style: TextStyle(
                                              color: Colors.white,
                                              fontWeight: FontWeight.bold,
                                              fontSize: 16,
                                            ),
                                          ),
                                          const SizedBox(height: 6),
                                          Text(
                                            successMessage ?? '$hotelName Tiffin Verified',
                                            textAlign: TextAlign.center,
                                            style: TextStyle(
                                              color: AppColors.success.withOpacity(0.9),
                                              fontSize: 13,
                                              fontWeight: FontWeight.w600,
                                            ),
                                          ),
                                        ],
                                      ),
                                    ),
                                    SizedBox(
                                      width: double.infinity,
                                      child: ElevatedButton.icon(
                                        style: ElevatedButton.styleFrom(
                                          backgroundColor: AppColors.success,
                                          foregroundColor: Colors.white,
                                          shape: RoundedRectangleBorder(
                                            borderRadius: BorderRadius.circular(16),
                                          ),
                                          padding: const EdgeInsets.symmetric(vertical: 16),
                                        ),
                                        icon: const Icon(Icons.check_rounded, size: 22),
                                        label: const Text(
                                          'Submit / Confirm Return',
                                          style: TextStyle(fontWeight: FontWeight.bold, fontSize: 15),
                                        ),
                                        onPressed: () {
                                          _dismissTiffinReturnPopup(hotelName: hotelName);
                                        },
                                      ),
                                    ),
                                  ] else if (showScanner) ...[
                                    // Live Inline Camera Scanner below details card
                                    Container(
                                      height: 220,
                                      width: double.infinity,
                                      decoration: BoxDecoration(
                                        borderRadius: BorderRadius.circular(20),
                                        border: Border.all(
                                          color: isVerifying
                                              ? Colors.orange
                                              : (errorMessage != null ? AppColors.error : AppColors.primary),
                                          width: 2.5,
                                        ),
                                      ),
                                      child: ClipRRect(
                                        borderRadius: BorderRadius.circular(18),
                                        child: Stack(
                                          children: [
                                            MobileScanner(
                                              onDetect: (capture) async {
                                                if (isVerifying || isVerified) return;
                                                final barcodes = capture.barcodes;
                                                if (barcodes.isEmpty) return;
                                                final rawValue = barcodes.first.rawValue;
                                                if (rawValue == null || rawValue.trim().isEmpty) return;

                                                final code = rawValue.trim();

                                                setState(() {
                                                  isVerifying = true;
                                                  errorMessage = null;
                                                });

                                                try {
                                                  final res = await DriverOrderService.instance.verifyTiffinOtp(
                                                    orderId: previousOrderId,
                                                    otp: code,
                                                  );

                                                  if (res['success'] == true) {
                                                    setState(() {
                                                      isVerifying = false;
                                                      isVerified = true;
                                                      showScanner = false;
                                                      showManualInput = false;
                                                      successMessage = res['message'] ?? '$hotelName Tiffin Returned Successfully ✓';
                                                    });
                                                  } else {
                                                    setState(() {
                                                      isVerifying = false;
                                                      errorMessage = res['message'] ?? 'This QR code is invalid.';
                                                    });
                                                  }
                                                } catch (e) {
                                                  setState(() {
                                                    isVerifying = false;
                                                    errorMessage = 'This QR code is invalid.';
                                                  });
                                                }
                                              },
                                            ),
                                            if (isVerifying)
                                              Container(
                                                color: Colors.black.withOpacity(0.65),
                                                child: const Center(
                                                  child: Column(
                                                    mainAxisSize: MainAxisSize.min,
                                                    children: [
                                                      CircularProgressIndicator(color: Colors.white, strokeWidth: 3),
                                                      SizedBox(height: 10),
                                                      Text(
                                                        'Verifying Barcode...',
                                                        style: TextStyle(color: Colors.white, fontWeight: FontWeight.bold, fontSize: 13),
                                                      ),
                                                    ],
                                                  ),
                                                ),
                                              ),
                                          ],
                                        ),
                                      ),
                                    ),
                                    const SizedBox(height: 10),
                                    Text(
                                      'Point camera at the QR code on $hotelName tiffin box',
                                      textAlign: TextAlign.center,
                                      style: TextStyle(color: Colors.white.withOpacity(0.7), fontSize: 12, fontWeight: FontWeight.w600),
                                    ),
                                    const SizedBox(height: 10),
                                    TextButton.icon(
                                      icon: const Icon(Icons.arrow_back_rounded, color: Colors.white70, size: 16),
                                      label: const Text('Back to Options', style: TextStyle(color: Colors.white70, fontSize: 13)),
                                      onPressed: () {
                                        setState(() {
                                          showScanner = false;
                                          errorMessage = null;
                                        });
                                      },
                                    ),
                                  ] else if (showManualInput) ...[
                                    // Manual Entry Section
                                    TextField(
                                      controller: _tiffinOtpController,
                                      keyboardType: TextInputType.text,
                                      textCapitalization: TextCapitalization.characters,
                                      textAlign: TextAlign.center,
                                      style: const TextStyle(
                                        color: Colors.white,
                                        fontSize: 20,
                                        fontWeight: FontWeight.bold,
                                        letterSpacing: 4,
                                      ),
                                      decoration: InputDecoration(
                                        hintText: 'Enter Barcode or OTP',
                                        hintStyle: TextStyle(
                                          color: Colors.white.withOpacity(0.3),
                                          letterSpacing: 2,
                                          fontSize: 15,
                                        ),
                                        counterText: '',
                                        filled: true,
                                        fillColor: Colors.white.withOpacity(0.04),
                                        contentPadding: const EdgeInsets.symmetric(vertical: 16, horizontal: 12),
                                        enabledBorder: OutlineInputBorder(
                                          borderRadius: BorderRadius.circular(16),
                                          borderSide: BorderSide(color: Colors.white.withOpacity(0.12)),
                                        ),
                                        focusedBorder: OutlineInputBorder(
                                          borderRadius: BorderRadius.circular(16),
                                          borderSide: const BorderSide(color: AppColors.primary, width: 2),
                                        ),
                                      ),
                                    ),
                                    const SizedBox(height: 16),
                                    SizedBox(
                                      width: double.infinity,
                                      child: ElevatedButton(
                                        style: ElevatedButton.styleFrom(
                                          backgroundColor: AppColors.primary,
                                          foregroundColor: Colors.white,
                                          shape: RoundedRectangleBorder(
                                            borderRadius: BorderRadius.circular(16),
                                          ),
                                          padding: const EdgeInsets.symmetric(vertical: 14),
                                        ),
                                        onPressed: isVerifying
                                            ? null
                                            : () async {
                                                final enteredOtp = _tiffinOtpController.text.trim();
                                                if (enteredOtp.isEmpty) {
                                                  setState(() {
                                                    errorMessage = 'Please enter Barcode or OTP.';
                                                  });
                                                  return;
                                                }

                                                setState(() {
                                                  isVerifying = true;
                                                  errorMessage = null;
                                                });

                                                final res = await DriverOrderService.instance.verifyTiffinOtp(
                                                  orderId: previousOrderId,
                                                  otp: enteredOtp,
                                                );

                                                if (res['success'] == true) {
                                                  setState(() {
                                                    isVerifying = false;
                                                    isVerified = true;
                                                    showScanner = false;
                                                    showManualInput = false;
                                                    successMessage = res['message'] ?? '$hotelName Tiffin Returned Successfully ✓';
                                                  });
                                                } else {
                                                  setState(() {
                                                    isVerifying = false;
                                                    errorMessage = res['message'] ?? 'This QR code is invalid.';
                                                  });
                                                }
                                              },
                                        child: isVerifying
                                            ? const SizedBox(
                                                width: 20,
                                                height: 20,
                                                child: CircularProgressIndicator(
                                                  color: Colors.white,
                                                  strokeWidth: 2,
                                                ),
                                              )
                                            : const Text(
                                                'Verify Barcode',
                                                style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
                                              ),
                                      ),
                                    ),
                                    const SizedBox(height: 10),
                                    TextButton.icon(
                                      icon: const Icon(Icons.arrow_back_rounded, color: Colors.white70, size: 16),
                                      label: const Text(
                                        'Back to Options',
                                        style: TextStyle(color: Colors.white70, fontSize: 13),
                                      ),
                                      onPressed: () {
                                        setState(() {
                                          showManualInput = false;
                                          errorMessage = null;
                                        });
                                      },
                                    ),
                                  ] else ...[
                                    // 1. Scan QR Code Button (Primary Option)
                                    SizedBox(
                                      width: double.infinity,
                                      child: ElevatedButton.icon(
                                        style: ElevatedButton.styleFrom(
                                          backgroundColor: AppColors.primary,
                                          foregroundColor: Colors.white,
                                          shape: RoundedRectangleBorder(
                                            borderRadius: BorderRadius.circular(16),
                                          ),
                                          padding: const EdgeInsets.symmetric(vertical: 16),
                                        ),
                                        icon: const Icon(Icons.qr_code_scanner_rounded, size: 22),
                                        label: const Text(
                                          'Scan QR Code',
                                          style: TextStyle(fontWeight: FontWeight.bold, fontSize: 15),
                                        ),
                                        onPressed: () {
                                          setState(() {
                                            showScanner = true;
                                            showManualInput = false;
                                            errorMessage = null;
                                          });
                                        },
                                      ),
                                    ),
                                    const SizedBox(height: 12),

                                    // 2. Enter Barcode Manually Button (Secondary Option)
                                    SizedBox(
                                      width: double.infinity,
                                      child: OutlinedButton.icon(
                                        style: OutlinedButton.styleFrom(
                                          foregroundColor: Colors.white,
                                          side: BorderSide(color: Colors.white.withOpacity(0.2)),
                                          shape: RoundedRectangleBorder(
                                            borderRadius: BorderRadius.circular(16),
                                          ),
                                          padding: const EdgeInsets.symmetric(vertical: 14),
                                        ),
                                        icon: const Icon(Icons.keyboard_rounded, size: 20),
                                        label: const Text(
                                          'Enter Barcode Manually',
                                          style: TextStyle(fontWeight: FontWeight.w600, fontSize: 14),
                                        ),
                                        onPressed: () {
                                          setState(() {
                                            showManualInput = true;
                                            showScanner = false;
                                            errorMessage = null;
                                          });
                                        },
                                      ),
                                    ),
                                  ],
                                ],
                              ),
                            ),
                          ),
                        ),
                      ),
                    ],
                  );
                },
              ),
            );
          },
        );

        final overlayState = Overlay.of(context);
        overlayState.insert(_tiffinOverlay!);

        if (mounted) {
          ScaffoldMessenger.of(context).showSnackBar(
            const SnackBar(
              content: Text('Tiffin return overlay inserted successfully!'),
              backgroundColor: AppColors.success,
            ),
          );
        }
      });

    } catch (e, stack) {
      debugPrint('DriverHomeShell _showTiffinReturnPopup error: $e\n$stack');
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text('Overlay Show Error: $e'),
            backgroundColor: AppColors.error,
            duration: const Duration(seconds: 8),
          ),
        );
      }
    }
  }

  void _dismissTiffinReturnPopup({String hotelName = 'Restaurant'}) {
    if (_tiffinOverlay != null) {
      _tiffinOverlay?.remove();
      _tiffinOverlay = null;

      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Row(
              children: [
                const Icon(Icons.check_circle_rounded, color: Colors.white),
                const SizedBox(width: 8),
                Expanded(
                  child: Text('$hotelName Tiffin Returned Successfully ✓'),
                ),
              ],
            ),
            backgroundColor: AppColors.success,
            duration: const Duration(seconds: 4),
          ),
        );
      }

      _ordersTabKey.currentState?.reload();
    }
  }

  void _dismissAssignmentOverlay() {
    _assignmentTimer?.cancel();
    _assignmentTimer = null;
    _activeOfferOrderId = null;
    WebSocketService.instance.stopAlertSound();
    _assignmentOverlay?.remove();
    _assignmentOverlay = null;
  }

  void _showAssignmentNotification(dynamic orderData) {
    if (!mounted) return;
    final orderId = int.tryParse((orderData['order_id'] ?? 0).toString()) ?? 0;
    if (_assignmentOverlay != null && orderId > 0 && _activeOfferOrderId == orderId) {
      return;
    }
    _dismissAssignmentOverlay();
    final hotelName = (orderData['hotel_name'] ?? 'Restaurant').toString();
    final pickupAddress = (orderData['pickup_address'] ?? orderData['hotel_address'] ?? '').toString();
    final distanceKm = double.tryParse((orderData['distance_km'] ?? orderData['pickup_distance'] ?? 0).toString()) ?? 0.0;
    final grandTotal = double.tryParse((orderData['driver_earning'] ?? orderData['grand_total'] ?? 0).toString()) ?? 0.0;
    final timeoutSecs = (int.tryParse((orderData['expires_in_seconds'] ?? 30).toString()) ?? 30).clamp(5, 60);
    _activeOfferOrderId = orderId;

    _assignmentOverlay = OverlayEntry(
      builder: (context) {
        return Positioned.fill(
          child: Stack(
            children: [
              BackdropFilter(
                filter: ImageFilter.blur(sigmaX: 8, sigmaY: 8),
                child: Container(
                  color: Colors.black.withOpacity(0.55),
                ),
              ),
              Center(
                child: Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 24.0),
                  child: Material(
                    color: Colors.transparent,
                    child: _DriverNotificationOverlayContent(
                      orderId: orderId,
                      hotelName: hotelName,
                      pickupAddress: pickupAddress,
                      distanceKm: distanceKm,
                      grandTotal: grandTotal,
                      timeoutSeconds: timeoutSecs,
                      onClose: _dismissAssignmentOverlay,
                      onReject: () async {
                        _dismissAssignmentOverlay();
                        await DriverOrderService.instance.respondToOrderRequest(
                          orderId: orderId,
                          action: 'reject',
                        );
                        _ordersTabKey.currentState?.reload();
                      },
                      onAccept: () async {
                        _dismissAssignmentOverlay();
                        final res = await DriverOrderService.instance.respondToOrderRequest(
                          orderId: orderId,
                          action: 'accept',
                        );
                        _ordersTabKey.currentState?.reload();
                        if (!mounted) return;
                        if (res['success'] == true) {
                          _onTabSelected(1);
                        } else {
                          ScaffoldMessenger.of(this.context).showSnackBar(
                            SnackBar(
                              content: Text(res['message']?.toString() ?? 'Request expired or already accepted.'),
                              backgroundColor: AppColors.error,
                              behavior: SnackBarBehavior.floating,
                            ),
                          );
                        }
                      },
                    ),
                  ),
                ),
              ),
            ],
          ),
        );
      },
    );

    final overlayState = Overlay.of(context);
    overlayState.insert(_assignmentOverlay!);

    _assignmentTimer = Timer(Duration(seconds: timeoutSecs), () {
      if (_assignmentOverlay != null && _activeOfferOrderId == orderId) {
        _dismissAssignmentOverlay();
        DriverOrderService.instance.respondToOrderRequest(
          orderId: orderId,
          action: 'timeout',
        );
        _ordersTabKey.currentState?.reload();
      }
    });
  }

  @override
  void dispose() {
    _tiffinOtpController.dispose();
    _dismissAssignmentOverlay();
    _wsSubscription?.cancel();
    _pageController.dispose();
    for (final c in _iconControllers) {
      c.dispose();
    }
    super.dispose();
  }

  void _onTabSelected(int index) {
    if (index == _currentIndex) return;
    setState(() {
      _currentIndex = index;
    });
    _pageController.animateToPage(
      index,
      duration: const Duration(milliseconds: 300),
      curve: Curves.easeOutQuad,
    );
    _iconControllers[index].forward(from: 0);
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: AppColors.surface,
      body: PageView(
        controller: _pageController,
        physics: const NeverScrollableScrollPhysics(),
        children: _tabs,
      ),
      bottomNavigationBar: Container(
        decoration: BoxDecoration(
          color: Colors.white,
          boxShadow: [
            BoxShadow(
              color: Colors.black.withOpacity(0.06),
              blurRadius: 20,
              offset: const Offset(0, -6),
            ),
          ],
        ),
        child: SafeArea(
          child: Container(
            height: 64,
            padding: const EdgeInsets.symmetric(horizontal: 16),
            child: Row(
              mainAxisAlignment: MainAxisAlignment.spaceAround,
              children: List.generate(_navItems.length, (index) {
                final item = _navItems[index];
                final isSelected = index == _currentIndex;
                return GestureDetector(
                  onTap: () => _onTabSelected(index),
                  behavior: HitTestBehavior.opaque,
                  child: SizedBox(
                    width: 72,
                    child: Column(
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        ScaleTransition(
                          scale: _iconScales[index],
                          child: Icon(
                            isSelected ? item.activeIcon : item.icon,
                            color: isSelected ? AppColors.primary : AppColors.textHint,
                            size: 24,
                          ),
                        ),
                        const SizedBox(height: 4),
                        Text(
                          item.label,
                          style: TextStyle(
                            fontSize: 10,
                            fontWeight: isSelected ? FontWeight.w800 : FontWeight.w500,
                            color: isSelected ? AppColors.primary : AppColors.textHint,
                          ),
                        ),
                      ],
                    ),
                  ),
                );
              }),
            ),
          ),
        ),
      ),
    );
  }
}

class _NavItem {
  final IconData icon;
  final IconData activeIcon;
  final String label;

  const _NavItem({
    required this.icon,
    required this.activeIcon,
    required this.label,
  });
}

// ─────────────────────────────────────────────────────────────────────────────
// Overlay popup — shown when vendor assigns an order to this driver.
// Matches the vendor's NEW_ORDER popup: danger_alert.mp3 sound + Accept + Reject
// ─────────────────────────────────────────────────────────────────────────────

class _DriverNotificationOverlayContent extends StatefulWidget {
  final int orderId;
  final String hotelName;
  final String pickupAddress;
  final double distanceKm;
  final double grandTotal;
  final int timeoutSeconds;
  final VoidCallback onClose;
  final VoidCallback onReject;
  final VoidCallback onAccept;

  const _DriverNotificationOverlayContent({
    required this.orderId,
    required this.hotelName,
    this.pickupAddress = '',
    this.distanceKm = 0.0,
    required this.grandTotal,
    this.timeoutSeconds = 30,
    required this.onClose,
    required this.onReject,
    required this.onAccept,
  });

  @override
  State<_DriverNotificationOverlayContent> createState() =>
      _DriverNotificationOverlayContentState();
}

class _DriverNotificationOverlayContentState
    extends State<_DriverNotificationOverlayContent>
    with TickerProviderStateMixin {
  bool _isAccepting = false;
  bool _isRejecting = false;

  late AnimationController _entryController;
  late Animation<double> _scaleAnimation;
  late Animation<double> _fadeAnimation;

  late AnimationController _pulseController;
  late Animation<double> _pulseAnimation;

  late AnimationController _timerController;

  @override
  void initState() {
    super.initState();
    // Entry animations
    _entryController = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 400),
    );
    _scaleAnimation = CurvedAnimation(
      parent: _entryController,
      curve: Curves.easeOutBack,
    );
    _fadeAnimation = CurvedAnimation(
      parent: _entryController,
      curve: Curves.easeOut,
    );
    _entryController.forward();

    // Pulse animation
    _pulseController = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 1000),
    )..repeat(reverse: true);
    _pulseAnimation = Tween<double>(begin: 0.9, end: 1.1).animate(
      CurvedAnimation(parent: _pulseController, curve: Curves.easeInOut),
    );

    // Draining timer animation
    _timerController = AnimationController(
      vsync: this,
      duration: Duration(seconds: widget.timeoutSeconds),
    )..forward();
  }

  @override
  void dispose() {
    _entryController.dispose();
    _pulseController.dispose();
    _timerController.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return FadeTransition(
      opacity: _fadeAnimation,
      child: ScaleTransition(
        scale: _scaleAnimation,
        child: Container(
          constraints: const BoxConstraints(maxWidth: 340),
          decoration: BoxDecoration(
            color: const Color(0xFF151522), // Premium dark theme
            borderRadius: BorderRadius.circular(24),
            border: Border.all(
              color: Colors.white.withOpacity(0.08),
              width: 1.5,
            ),
            boxShadow: [
              BoxShadow(
                color: AppColors.primary.withOpacity(0.18),
                blurRadius: 36,
                offset: const Offset(0, 12),
              ),
              BoxShadow(
                color: Colors.black.withOpacity(0.3),
                blurRadius: 16,
                spreadRadius: -4,
                offset: const Offset(0, 8),
              ),
            ],
          ),
          padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              // Pulsing Icon Header
              Center(
                child: ScaleTransition(
                  scale: _pulseAnimation,
                  child: Container(
                    padding: const EdgeInsets.all(12),
                    decoration: BoxDecoration(
                      color: AppColors.primary.withOpacity(0.15),
                      shape: BoxShape.circle,
                      border: Border.all(
                        color: AppColors.primary.withOpacity(0.3),
                        width: 2,
                      ),
                    ),
                    child: const Icon(
                      Icons.delivery_dining_rounded,
                      color: AppColors.primary,
                      size: 28,
                    ),
                  ),
                ),
              ),
              const SizedBox(height: 16),

              // Spaced Badge Title
              const Text(
                'NEW DELIVERY ASSIGNED',
                style: TextStyle(
                  color: AppColors.primaryLight,
                  fontSize: 11,
                  fontWeight: FontWeight.w900,
                  letterSpacing: 1.5,
                ),
              ),
              const SizedBox(height: 4),

              // Order Number
              Text(
                'Order #${widget.orderId}',
                style: const TextStyle(
                  color: Colors.white,
                  fontSize: 22,
                  fontWeight: FontWeight.w800,
                ),
              ),
              const SizedBox(height: 2),

              // Hotel Name
              Text(
                widget.hotelName,
                style: TextStyle(
                  color: Colors.white.withOpacity(0.6),
                  fontSize: 13,
                  fontWeight: FontWeight.w500,
                ),
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 16),

              // Countdown Timer Bar
              AnimatedBuilder(
                animation: _timerController,
                builder: (context, child) {
                  return Container(
                    height: 4,
                    width: double.infinity,
                    decoration: BoxDecoration(
                      color: Colors.white.withOpacity(0.08),
                      borderRadius: BorderRadius.circular(2),
                    ),
                    child: Align(
                      alignment: Alignment.centerLeft,
                      child: FractionallySizedBox(
                        widthFactor: 1.0 - _timerController.value,
                        child: Container(
                          decoration: BoxDecoration(
                            gradient: const LinearGradient(
                              colors: [AppColors.primary, AppColors.primaryLight],
                            ),
                            borderRadius: BorderRadius.circular(2),
                          ),
                        ),
                      ),
                    ),
                  );
                },
              ),
              const SizedBox(height: 20),

              // Restaurant details info container
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
                decoration: BoxDecoration(
                  color: Colors.white.withOpacity(0.04),
                  borderRadius: BorderRadius.circular(16),
                  border: Border.all(
                    color: Colors.white.withOpacity(0.05),
                    width: 1,
                  ),
                ),
                child: Row(
                  children: [
                    Container(
                      padding: const EdgeInsets.all(8),
                      decoration: BoxDecoration(
                        color: AppColors.primary.withOpacity(0.1),
                        borderRadius: BorderRadius.circular(10),
                      ),
                      child: const Icon(
                        Icons.storefront_rounded,
                        color: AppColors.primaryLight,
                        size: 18,
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            'PICKUP FROM',
                            style: TextStyle(
                              color: Colors.white.withOpacity(0.4),
                              fontSize: 9,
                              fontWeight: FontWeight.w700,
                              letterSpacing: 0.8,
                            ),
                          ),
                          const SizedBox(height: 2),
                          Text(
                            widget.hotelName,
                            style: const TextStyle(
                              color: Colors.white,
                              fontSize: 13,
                              fontWeight: FontWeight.bold,
                            ),
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                          ),
                          if (widget.pickupAddress.isNotEmpty) ...[
                            const SizedBox(height: 2),
                            Text(
                              widget.pickupAddress,
                              style: TextStyle(
                                color: Colors.white.withOpacity(0.65),
                                fontSize: 11,
                              ),
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                            ),
                          ],
                          if (widget.distanceKm > 0 && widget.distanceKm < 9000) ...[
                            const SizedBox(height: 3),
                            Text(
                              '${widget.distanceKm.toStringAsFixed(1)} km from you',
                              style: const TextStyle(
                                color: AppColors.primaryLight,
                                fontSize: 11,
                                fontWeight: FontWeight.w700,
                              ),
                            ),
                          ],
                        ],
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 20),

              // Earnings Section
              Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [
                  Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        'ESTIMATED EARNINGS',
                        style: TextStyle(
                          color: Colors.white.withOpacity(0.4),
                          fontSize: 9,
                          fontWeight: FontWeight.w700,
                          letterSpacing: 0.8,
                        ),
                      ),
                      const SizedBox(height: 2),
                      Text(
                        '₹${widget.grandTotal.toStringAsFixed(2)}',
                        style: const TextStyle(
                          color: AppColors.primaryLight,
                          fontSize: 20,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                    ],
                  ),
                  IconButton(
                    icon: const Icon(Icons.close, color: Colors.white38, size: 20),
                    style: IconButton.styleFrom(
                      backgroundColor: Colors.white.withOpacity(0.05),
                      padding: const EdgeInsets.all(10),
                    ),
                    onPressed: (_isAccepting || _isRejecting) ? null : widget.onClose,
                  ),
                ],
              ),
              const SizedBox(height: 24),

              // Action Buttons
              Row(
                children: [
                  // Reject button
                  Expanded(
                    child: OutlinedButton(
                      style: OutlinedButton.styleFrom(
                        foregroundColor: AppColors.error,
                        side: const BorderSide(color: AppColors.error, width: 1.5),
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                        padding: const EdgeInsets.symmetric(vertical: 14),
                      ),
                      onPressed: (_isAccepting || _isRejecting)
                          ? null
                          : () async {
                              setState(() => _isRejecting = true);
                              widget.onReject();
                            },
                      child: _isRejecting
                          ? const SizedBox(
                              width: 18,
                              height: 18,
                              child: CircularProgressIndicator(color: AppColors.error, strokeWidth: 2),
                            )
                          : const Text(
                              'Reject',
                              style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
                            ),
                    ),
                  ),
                  const SizedBox(width: 12),
                  // Accept button
                  Expanded(
                    child: ElevatedButton(
                      style: ElevatedButton.styleFrom(
                        backgroundColor: AppColors.success,
                        foregroundColor: Colors.white,
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                        padding: const EdgeInsets.symmetric(vertical: 14),
                        elevation: 0,
                      ),
                      onPressed: (_isAccepting || _isRejecting)
                          ? null
                          : () async {
                              setState(() => _isAccepting = true);
                              widget.onAccept();
                            },
                      child: _isAccepting
                          ? const SizedBox(
                              width: 18,
                              height: 18,
                              child: CircularProgressIndicator(color: Colors.white, strokeWidth: 2),
                            )
                          : const Text(
                              'Accept',
                              style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
                            ),
                    ),
                  ),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }
}
