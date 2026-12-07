import 'package:flutter/material.dart';
import '../services/auth_service.dart';
import '../services/hotel_service.dart';
import 'add_hotel_screen.dart';
import 'home_shell.dart';

/// Resolves whether an authenticated vendor may enter [HomeShell] or must
/// complete Mess & location registration on [AddHotelScreen] first.
class VendorEntryGate extends StatefulWidget {
  const VendorEntryGate({super.key});

  /// Returns [AddHotelScreen(requireRegistration: true)] when the vendor has no
  /// registered Mess yet, or [HomeShell] once at least one Mess exists.
  static Future<Widget> resolveVendorHome() async {
    final remoteHasMess = await HotelService.instance.checkHasRegisteredMess();
    if (remoteHasMess == true) {
      return const HomeShell();
    }
    if (remoteHasMess == false) {
      return const AddHotelScreen(requireRegistration: true);
    }

    // Network/API unreachable: respect explicit incomplete-signup cache if present.
    final cachedHasMess = await AuthService.instance.getCachedHasRegisteredMess();
    if (cachedHasMess == false) {
      return const AddHotelScreen(requireRegistration: true);
    }
    return const HomeShell();
  }

  @override
  State<VendorEntryGate> createState() => _VendorEntryGateState();
}

class _VendorEntryGateState extends State<VendorEntryGate> {
  @override
  void initState() {
    super.initState();
    _routeVendor();
  }

  Future<void> _routeVendor() async {
    final nextScreen = await VendorEntryGate.resolveVendorHome();
    if (!mounted) return;
    Navigator.of(context).pushReplacement(
      MaterialPageRoute(builder: (_) => nextScreen),
    );
  }

  @override
  Widget build(BuildContext context) {
    return const Scaffold(
      backgroundColor: Color(0xFFFAF8F5),
      body: Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            CircularProgressIndicator(color: Color(0xFFF58220)),
            SizedBox(height: 16),
            Text(
              'Checking mess registration...',
              style: TextStyle(
                fontSize: 14,
                fontWeight: FontWeight.w600,
                color: Color(0xFF6B7280),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
