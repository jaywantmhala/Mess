// lib/widgets/driver_dispatch_sheet.dart
import 'dart:async';
import 'package:flutter/material.dart';
import '../services/order_service.dart';
import '../services/websocket_service.dart';
import '../theme/app_theme.dart';

class DriverDispatchSheet extends StatefulWidget {
  final int orderId;
  final VoidCallback onAssigned;
  final DriverDispatchSnapshot? initialSnapshot;
  final List<DriverOnline>? initialDrivers;

  const DriverDispatchSheet({
    super.key,
    required this.orderId,
    required this.onAssigned,
    this.initialSnapshot,
    this.initialDrivers,
  });

  @override
  State<DriverDispatchSheet> createState() => _DriverDispatchSheetState();
}

class _DriverDispatchSheetState extends State<DriverDispatchSheet> {
  bool _isStarting = true;
  DriverDispatchSnapshot? _snapshot;
  List<DriverOnline> _manualDrivers = [];
  bool _loadingManualDrivers = false;
  bool _showManualList = false;
  int? _assigningDriverId;
  int _countdown = 0;

  Timer? _pollTimer;
  Timer? _tickTimer;
  StreamSubscription? _wsSubscription;

  @override
  void initState() {
    super.initState();
    if (widget.initialSnapshot != null) {
      _snapshot = widget.initialSnapshot;
      _countdown = widget.initialSnapshot!.expiresInSeconds;
      _isStarting = false;
      _showManualList = widget.initialSnapshot!.dispatchStatus == 'exhausted' ||
          widget.initialSnapshot!.dispatchStatus == 'error';
      if (widget.initialDrivers != null) {
        _manualDrivers = widget.initialDrivers!;
      }
      return;
    }
    _startOrResumeDispatch(forceRestart: false);
    _listenWebSocket();
    _tickTimer = Timer.periodic(const Duration(seconds: 1), (_) {
      if (!mounted) return;
      if (_countdown > 0 && _snapshot?.dispatchStatus == 'pending') {
        setState(() => _countdown--);
      }
    });
    _pollTimer = Timer.periodic(const Duration(seconds: 3), (_) {
      if (!mounted) return;
      if (_snapshot?.dispatchStatus == 'pending') {
        _refreshDispatchStatus();
      }
    });
  }

  @override
  void dispose() {
    _pollTimer?.cancel();
    _tickTimer?.cancel();
    _wsSubscription?.cancel();
    super.dispose();
  }

  void _listenWebSocket() {
    _wsSubscription = WebSocketService.instance.messages.listen((msg) {
      final event = msg['event'] as String?;
      final data = msg['data'];
      if (data is! Map) return;
      final eventOrderId = int.tryParse((data['order_id'] ?? '').toString()) ?? 0;
      if (eventOrderId != widget.orderId) return;

      if (event == 'DISPATCH_STATUS_UPDATED' || event == 'ORDER_STATUS_UPDATED' || event == 'ORDER_ASSIGNED') {
        _refreshDispatchStatus();
      }
    });
  }

  Future<void> _startOrResumeDispatch({required bool forceRestart}) async {
    setState(() => _isStarting = true);
    final snap = await OrderService.instance.dispatchNearestDriver(
      widget.orderId,
      forceRestart: forceRestart,
    );
    if (!mounted) return;
    _applySnapshot(snap);
    setState(() => _isStarting = false);
    if (snap == null || snap.dispatchStatus == 'exhausted' || snap.dispatchStatus == 'error') {
      _loadManualDrivers();
    }
  }

  Future<void> _refreshDispatchStatus() async {
    final snap = await OrderService.instance.getDispatchStatus(widget.orderId);
    if (!mounted || snap == null) return;
    _applySnapshot(snap);
  }

  void _applySnapshot(DriverDispatchSnapshot? snap) {
    if (snap == null) return;
    final prevStatus = _snapshot?.dispatchStatus;
    setState(() {
      _snapshot = snap;
      _countdown = snap.expiresInSeconds;
      if (snap.dispatchStatus == 'exhausted' || snap.dispatchStatus == 'error') {
        _showManualList = true;
      }
    });
    if (snap.dispatchStatus == 'accepted' && prevStatus != 'accepted') {
      widget.onAssigned();
    }
    if ((snap.dispatchStatus == 'exhausted' || snap.dispatchStatus == 'error') &&
        _manualDrivers.isEmpty) {
      _loadManualDrivers();
    }
  }

  Future<void> _loadManualDrivers() async {
    setState(() => _loadingManualDrivers = true);
    final list = await OrderService.instance.getOnlineDrivers();
    if (!mounted) return;
    setState(() {
      _manualDrivers = list;
      _loadingManualDrivers = false;
    });
  }

  Future<void> _assignDriverManually(int driverId) async {
    setState(() => _assigningDriverId = driverId);
    final success = await OrderService.instance.assignDriver(widget.orderId, driverId);
    if (!mounted) return;
    setState(() => _assigningDriverId = null);

    if (success) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text('Order assigned to driver!'),
          backgroundColor: AppColors.success,
        ),
      );
      widget.onAssigned();
      Navigator.pop(context);
    } else {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text('Driver could not be assigned. They may have an active order.'),
          backgroundColor: AppColors.error,
        ),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    return SizedBox(
      width: double.maxFinite,
      child: Padding(
        padding: const EdgeInsets.all(20),
        child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              Expanded(
                child: Text(
                  'Transfer Order #${widget.orderId}',
                  style: const TextStyle(
                    fontSize: 18,
                    fontWeight: FontWeight.w800,
                    color: AppColors.ink,
                  ),
                ),
              ),
              IconButton(
                onPressed: () {
                  widget.onAssigned();
                  Navigator.pop(context);
                },
                icon: const Icon(Icons.close_rounded, color: AppColors.textSecondary),
              ),
            ],
          ),
          const Divider(height: 18),
          if (_isStarting)
            const Padding(
              padding: EdgeInsets.symmetric(vertical: 28),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  CircularProgressIndicator(color: AppColors.primary),
                  SizedBox(height: 14),
                  Text(
                    'Finding nearest available driver...',
                    style: TextStyle(fontWeight: FontWeight.w600, color: AppColors.ink),
                  ),
                ],
              ),
            )
          else ...[
            _buildLiveStatusCard(),
            if (_showManualList) ...[
              const SizedBox(height: 14),
              const Text(
                'Online Drivers (Sorted Nearest First)',
                style: TextStyle(
                  fontSize: 13,
                  fontWeight: FontWeight.w800,
                  color: AppColors.ink,
                ),
              ),
              const SizedBox(height: 8),
              _buildManualDriverList(),
            ] else if (_snapshot?.dispatchStatus == 'pending') ...[
              const SizedBox(height: 8),
              TextButton.icon(
                onPressed: () {
                  setState(() => _showManualList = true);
                  if (_manualDrivers.isEmpty) _loadManualDrivers();
                },
                icon: const Icon(Icons.list_alt_rounded, size: 17),
                label: const Text('Or choose a driver manually'),
              ),
            ],
          ],
        ],
      ),
      ),
    );
  }

  Widget _buildLiveStatusCard() {
    final snap = _snapshot;
    if (snap == null) {
      return const SizedBox.shrink();
    }

    if (snap.dispatchStatus == 'accepted') {
      return Container(
        padding: const EdgeInsets.all(16),
        decoration: BoxDecoration(
          color: AppColors.success.withValues(alpha: 0.08),
          borderRadius: BorderRadius.circular(16),
          border: Border.all(color: AppColors.success.withValues(alpha: 0.3)),
        ),
        child: Column(
          children: [
            const Icon(Icons.check_circle_rounded, color: AppColors.success, size: 42),
            const SizedBox(height: 10),
            Text(
              'Accepted by ${snap.driverName ?? "Driver"}',
              style: const TextStyle(
                fontSize: 16,
                fontWeight: FontWeight.w800,
                color: AppColors.ink,
              ),
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 4),
            Text(
              'Driver is on the way to your hotel for pickup.'
                  '${(snap.vehicleNumber ?? '').isNotEmpty ? ' Vehicle: ${snap.vehicleNumber}' : ''}',
              style: const TextStyle(fontSize: 12.5, color: AppColors.textSecondary),
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 14),
            SizedBox(
              width: double.infinity,
              child: ElevatedButton(
                onPressed: () {
                  widget.onAssigned();
                  Navigator.pop(context);
                },
                style: ElevatedButton.styleFrom(
                  backgroundColor: AppColors.success,
                  foregroundColor: Colors.white,
                  shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                ),
                child: const Text('Done', style: TextStyle(fontWeight: FontWeight.w800)),
              ),
            ),
          ],
        ),
      );
    }

    if (snap.dispatchStatus == 'pending') {
      final distText = (snap.distanceKm > 0 && snap.distanceKm < 9000)
          ? '${snap.distanceKm.toStringAsFixed(1)} km from hotel'
          : 'Nearby';
      return Container(
        padding: const EdgeInsets.all(16),
        decoration: BoxDecoration(
          color: AppColors.primary.withValues(alpha: 0.07),
          borderRadius: BorderRadius.circular(16),
          border: Border.all(color: AppColors.primary.withValues(alpha: 0.25)),
        ),
        child: Column(
          children: [
            Row(
              children: [
                Container(
                  padding: const EdgeInsets.all(10),
                  decoration: BoxDecoration(
                    color: AppColors.primary.withValues(alpha: 0.14),
                    shape: BoxShape.circle,
                  ),
                  child: const Icon(Icons.radar_rounded, color: AppColors.primary, size: 24),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        'Requesting Driver ${snap.attemptNumber} of ${snap.totalCandidates}',
                        style: const TextStyle(
                          fontSize: 11,
                          fontWeight: FontWeight.w800,
                          color: AppColors.primary,
                        ),
                      ),
                      const SizedBox(height: 2),
                      Text(
                        snap.driverName ?? 'Nearest Driver',
                        style: const TextStyle(
                          fontSize: 16,
                          fontWeight: FontWeight.w800,
                          color: AppColors.ink,
                        ),
                      ),
                      Text(
                        '$distText'
                        '${(snap.vehicleNumber ?? '').isNotEmpty ? ' • ${snap.vehicleNumber}' : ''}',
                        style: const TextStyle(fontSize: 12, color: AppColors.textSecondary),
                      ),
                    ],
                  ),
                ),
                Container(
                  padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
                  decoration: BoxDecoration(
                    color: AppColors.primary,
                    borderRadius: BorderRadius.circular(10),
                  ),
                  child: Text(
                    '${_countdown}s',
                    style: const TextStyle(
                      color: Colors.white,
                      fontWeight: FontWeight.w900,
                      fontSize: 13,
                    ),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 10),
            const Text(
              'Waiting for driver to accept. If rejected or timed out, request will automatically move to the next nearest driver.',
              style: TextStyle(fontSize: 11.5, color: AppColors.textSecondary, height: 1.35),
            ),
          ],
        ),
      );
    }

    // Exhausted or error
    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: Colors.orange.shade50,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: Colors.orange.shade200),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Icon(Icons.info_outline_rounded, color: Colors.orange.shade800, size: 22),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  snap.errorMessage ??
                      (snap.totalCandidates == 0
                          ? 'No free online drivers nearby right now.'
                          : 'Nearby drivers declined or did not respond (${snap.totalCandidates} tried).'),
                  style: TextStyle(
                    fontSize: 12.5,
                    fontWeight: FontWeight.w700,
                    color: Colors.orange.shade900,
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 10),
          ElevatedButton.icon(
            onPressed: () => _startOrResumeDispatch(forceRestart: true),
            style: ElevatedButton.styleFrom(
              backgroundColor: AppColors.primary,
              foregroundColor: Colors.white,
              elevation: 0,
              shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
            ),
            icon: const Icon(Icons.refresh_rounded, size: 17),
            label: const Text(
              'Retry Auto-Dispatch Nearest Driver',
              style: TextStyle(fontSize: 12.5, fontWeight: FontWeight.w800),
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildManualDriverList() {
    if (_loadingManualDrivers) {
      return const Padding(
        padding: EdgeInsets.symmetric(vertical: 16),
        child: Center(child: CircularProgressIndicator(color: AppColors.primary)),
      );
    }
    if (_manualDrivers.isEmpty) {
      return const Padding(
        padding: EdgeInsets.symmetric(vertical: 12),
        child: Text(
          'No registered drivers found online.',
          style: TextStyle(fontSize: 12.5, color: AppColors.textSecondary),
          textAlign: TextAlign.center,
        ),
      );
    }
    return SizedBox(
      width: double.infinity,
      child: ConstrainedBox(
        constraints: const BoxConstraints(maxHeight: 240),
        child: SingleChildScrollView(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: _manualDrivers.map((d) {
              final isAssigning = _assigningDriverId == d.id;
              final bool isBusy = d.activeOrderCount >= 1 || !d.isOnline;
              final distLabel = d.distanceKm != null
                  ? ' • ${d.distanceKm!.toStringAsFixed(1)} km'
                  : '';
              return Container(
                width: double.infinity,
                margin: const EdgeInsets.only(bottom: 8),
                padding: const EdgeInsets.all(11),
                decoration: BoxDecoration(
                  color: isBusy ? Colors.grey.shade100 : Colors.white,
                  borderRadius: BorderRadius.circular(12),
                  border: Border.all(color: Colors.grey.shade200),
                ),
                child: Row(
                  children: [
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            d.fullName,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: const TextStyle(
                              fontWeight: FontWeight.bold,
                              fontSize: 13.5,
                              color: AppColors.ink,
                            ),
                          ),
                          Text(
                            '${d.vehicleNumber}$distLabel',
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: const TextStyle(fontSize: 11.5, color: AppColors.textSecondary),
                          ),
                          Text(
                            !d.isOnline
                                ? 'Offline'
                                : (d.activeOrderCount >= 1 ? 'Busy (active order)' : 'Online & Available'),
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: TextStyle(
                              fontSize: 11,
                              fontWeight: FontWeight.w700,
                              color: isBusy ? AppColors.error : AppColors.success,
                            ),
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(width: 10),
                    ElevatedButton(
                      style: ElevatedButton.styleFrom(
                        backgroundColor: isBusy ? Colors.grey.shade400 : AppColors.primary,
                        foregroundColor: Colors.white,
                        elevation: 0,
                        minimumSize: const Size(76, 36),
                        tapTargetSize: MaterialTapTargetSize.shrinkWrap,
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(8)),
                        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                      ),
                      onPressed: (isAssigning || isBusy) ? null : () => _assignDriverManually(d.id),
                      child: isAssigning
                          ? const SizedBox(
                              width: 14,
                              height: 14,
                              child: CircularProgressIndicator(color: Colors.white, strokeWidth: 2),
                            )
                          : Text(
                              !d.isOnline ? 'Offline' : (d.activeOrderCount >= 1 ? 'Busy' : 'Assign'),
                              style: const TextStyle(fontSize: 11.5, fontWeight: FontWeight.w800),
                            ),
                    ),
                  ],
                ),
              );
            }).toList(),
          ),
        ),
      ),
    );
  }
}
