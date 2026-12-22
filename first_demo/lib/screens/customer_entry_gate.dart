import 'package:flutter/material.dart';
import '../services/address_service.dart';
import '../services/auth_service.dart';
import 'home_shell.dart';
import 'saved_addresses_screen.dart';

/// Resolves whether a signed-in customer may enter [HomeShell] directly or must
/// save at least one delivery address on [SavedAddressesScreen] first.
class CustomerEntryGate extends StatefulWidget {
  const CustomerEntryGate({super.key});

  /// Returns [SavedAddressesScreen(requireAddress: true)] if the customer has no
  /// saved delivery address yet, or [HomeShell] once an address exists.
  static Future<Widget> resolveCustomerHome() async {
    final remoteHasAddress = await AddressService.instance.checkHasSavedAddress();
    if (remoteHasAddress == true) {
      return const HomeShell();
    }
    if (remoteHasAddress == false) {
      return const SavedAddressesScreen(requireAddress: true);
    }

    // Network/API unreachable: fail closed unless both cached flag and local
    // cached address confirm the customer has already completed address setup.
    final cachedHasAddress = await AuthService.instance.getCachedHasSavedAddress();
    if (cachedHasAddress == true) {
      final cachedAddress = await AddressService.instance.getAddress();
      if (cachedAddress != null) {
        return const HomeShell();
      }
    }
    return const SavedAddressesScreen(requireAddress: true);
  }

  @override
  State<CustomerEntryGate> createState() => _CustomerEntryGateState();
}

class _CustomerEntryGateState extends State<CustomerEntryGate> {
  @override
  void initState() {
    super.initState();
    _routeCustomer();
  }

  Future<void> _routeCustomer() async {
    final nextScreen = await CustomerEntryGate.resolveCustomerHome();
    if (!mounted) return;
    Navigator.of(context).pushReplacement(
      MaterialPageRoute(builder: (_) => nextScreen),
    );
  }

  @override
  Widget build(BuildContext context) {
    return const Scaffold(
      backgroundColor: Color(0xFFFDFBF7),
      body: Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            CircularProgressIndicator(color: Color(0xFFF58220)),
            SizedBox(height: 16),
            Text(
              'Checking your delivery address...',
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
