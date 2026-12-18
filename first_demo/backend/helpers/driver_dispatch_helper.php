<?php
/**
 * Nearest-Driver Cascade Dispatch Engine
 * Handles distance-sorted driver selection, atomic single-winner acceptance,
 * rejection/timeout escalation to the next nearest available driver,
 * and real-time notifications via Ably + FCM.
 */

require_once __DIR__ . '/ably_helper.php';
require_once __DIR__ . '/fcm.php';
require_once __DIR__ . '/order_packaging_helper.php';

class DriverDispatchHelper {
    public const REQUEST_TIMEOUT_SECONDS = 30;

    private static bool $schemaEnsured = false;
    private static ?bool $driversHasVendorId = null;

    /**
     * Create driver_dispatch_requests table & ensure drivers.vendor_id column outside any active transaction.
     */
    public static function ensureSchema(PDO $pdo): void {
        if (self::$schemaEnsured) {
            return;
        }
        ensureOrderPackagingColumn($pdo);

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `driver_dispatch_requests` (
                `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `order_id`     INT UNSIGNED NOT NULL,
                `hotel_id`     INT UNSIGNED NOT NULL,
                `vendor_id`    INT UNSIGNED NOT NULL,
                `driver_id`    INT UNSIGNED NOT NULL,
                `distance_km`  DECIMAL(8,2) NOT NULL DEFAULT 0.00,
                `sort_order`   INT UNSIGNED NOT NULL DEFAULT 1,
                `status`       ENUM('queued','pending','accepted','rejected','expired','cancelled') NOT NULL DEFAULT 'queued',
                `offered_at`   DATETIME DEFAULT NULL,
                `expires_at`   DATETIME DEFAULT NULL,
                `responded_at` DATETIME DEFAULT NULL,
                `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_dispatch_order_status` (`order_id`, `status`, `sort_order`),
                KEY `idx_dispatch_driver_status` (`driver_id`, `status`),
                KEY `idx_dispatch_expires` (`status`, `expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        if (!self::hasDriverVendorIdColumn($pdo)) {
            try {
                $pdo->exec("ALTER TABLE `drivers` ADD COLUMN `vendor_id` INT UNSIGNED DEFAULT NULL AFTER `id`");
                self::$driversHasVendorId = true;
            } catch (Throwable $e) {
                // Ignore if already added concurrently
            }
        }

        self::$schemaEnsured = true;
    }

    public static function hasDriverVendorIdColumn(PDO $pdo): bool {
        if (self::$driversHasVendorId !== null) {
            return self::$driversHasVendorId;
        }
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM `drivers` LIKE 'vendor_id'")->fetchAll(PDO::FETCH_COLUMN);
            self::$driversHasVendorId = !empty($cols);
        } catch (Throwable $e) {
            self::$driversHasVendorId = false;
        }
        return self::$driversHasVendorId;
    }

    public static function calculateDistanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float {
        if (abs($lat1) < 0.0001 || abs($lng1) < 0.0001 || abs($lat2) < 0.0001 || abs($lng2) < 0.0001) {
            return 9999.0;
        }
        $earthRadius = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) * sin($dLat / 2)
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) * sin($dLng / 2);
        $c = 2 * atan2(sqrt($a), sqrt(max(0.0, 1 - $a)));
        return round($earthRadius * $c, 2);
    }

    /**
     * Find all online, active, free drivers eligible for this vendor/order, sorted nearest first.
     */
    public static function fetchEligibleCandidates(
        PDO $pdo,
        int $orderId,
        int $vendorId,
        float $hotelLat,
        float $hotelLng,
        array $excludeDriverIds = []
    ): array {
        $vendorFilter = self::hasDriverVendorIdColumn($pdo)
            ? " AND (d.vendor_id IS NULL OR d.vendor_id = 0 OR d.vendor_id = :vendor_id) "
            : "";

        $sql = "
            SELECT
                d.id,
                d.full_name,
                d.phone_number,
                d.vehicle_number,
                d.latitude,
                d.longitude,
                d.is_online,
                d.updated_at
            FROM drivers d
            WHERE d.is_online = 1
              AND COALESCE(d.status, 'active') = 'active'
              {$vendorFilter}
              AND NOT EXISTS (
                  SELECT 1 FROM orders ao
                  WHERE ao.driver_id = d.id
                    AND ao.order_id != :order_id_active
                    AND ao.status IN ('assigned', 'accepted_by_driver', 'picked_up', 'arrived_at_customer')
              )
              AND NOT EXISTS (
                  SELECT 1 FROM driver_dispatch_requests pr
                  WHERE pr.driver_id = d.id
                    AND pr.order_id != :order_id_pending
                    AND pr.status = 'pending'
                    AND pr.expires_at > NOW()
              )
        ";

        $stmt = $pdo->prepare($sql);
        $params = [
            ':order_id_active'  => $orderId,
            ':order_id_pending' => $orderId,
        ];
        if (self::hasDriverVendorIdColumn($pdo)) {
            $params[':vendor_id'] = $vendorId;
        }
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $excludeMap = [];
        foreach ($excludeDriverIds as $exId) {
            $excludeMap[(int)$exId] = true;
        }

        $candidates = [];
        foreach ($rows as $row) {
            $driverId = (int)$row['id'];
            if (isset($excludeMap[$driverId])) {
                continue;
            }
            $dLat = (float)($row['latitude'] ?? 0.0);
            $dLng = (float)($row['longitude'] ?? 0.0);
            $distKm = self::calculateDistanceKm($hotelLat, $hotelLng, $dLat, $dLng);

            $candidates[] = [
                'driver_id'      => $driverId,
                'full_name'      => $row['full_name'] ?? 'Driver',
                'phone_number'   => $row['phone_number'] ?? '',
                'vehicle_number' => $row['vehicle_number'] ?? '',
                'latitude'       => $dLat,
                'longitude'      => $dLng,
                'distance_km'    => $distKm,
            ];
        }

        usort($candidates, function (array $a, array $b): int {
            if ($a['distance_km'] == $b['distance_km']) {
                return $a['driver_id'] <=> $b['driver_id'];
            }
            return $a['distance_km'] <=> $b['distance_km'];
        });

        return $candidates;
    }

    /**
     * Start or attach to nearest-driver cascade dispatch for an order.
     */
    public static function startDispatch(PDO $pdo, int $orderId, int $vendorId, bool $forceRestart = false): array {
        self::ensureSchema($pdo);
        self::advanceExpiredDispatches($pdo, $orderId);

        $notificationJob = null;
        $exhaustedJob = null;

        $pdo->beginTransaction();
        try {
            $orderStmt = $pdo->prepare("
                SELECT o.order_id, o.customer_id, o.hotel_id, o.driver_id, o.status,
                       o.grand_total, o.delivery_fee, o.delivery_address,
                       COALESCE(o.packaging_type, 'tiffin') AS packaging_type,
                       h.vendor_id, h.hotel_name, h.hotel_address,
                       h.latitude AS hotel_lat, h.longitude AS hotel_lng
                FROM orders o
                JOIN hotels h ON o.hotel_id = h.id
                WHERE o.order_id = ?
                FOR UPDATE
            ");
            $orderStmt->execute([$orderId]);
            $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

            if (!$order) {
                $pdo->rollBack();
                return ['ok' => false, 'code' => 404, 'message' => 'Order not found.'];
            }
            if ((int)$order['vendor_id'] !== $vendorId) {
                $pdo->rollBack();
                return ['ok' => false, 'code' => 403, 'message' => 'Forbidden. You do not manage this hotel\'s orders.'];
            }
            if (in_array($order['status'], ['completed', 'cancelled', 'rejected'], true)) {
                $pdo->rollBack();
                return ['ok' => false, 'code' => 400, 'message' => "Cannot dispatch an order in status '{$order['status']}'."];
            }

            if (!empty($order['driver_id']) && in_array($order['status'], ['assigned', 'accepted_by_driver', 'picked_up', 'arrived_at_customer'], true)) {
                $pdo->commit();
                return ['ok' => true, 'snapshot' => self::buildSnapshot($pdo, $orderId)];
            }

            // Ensure order status moves to 'ready' when transferred/dispatched
            if (in_array($order['status'], ['accepted', 'preparing'], true)) {
                $pdo->prepare("UPDATE orders SET status = 'ready', updated_at = NOW() WHERE order_id = ?")
                    ->execute([$orderId]);
                $order['status'] = 'ready';
            }

            // Check if an active unexpired pending offer already exists
            if (!$forceRestart) {
                $activePendingStmt = $pdo->prepare("
                    SELECT id FROM driver_dispatch_requests
                    WHERE order_id = ? AND status = 'pending' AND expires_at > NOW()
                    LIMIT 1 FOR UPDATE
                ");
                $activePendingStmt->execute([$orderId]);
                if ($activePendingStmt->fetch(PDO::FETCH_ASSOC)) {
                    $pdo->commit();
                    return ['ok' => true, 'snapshot' => self::buildSnapshot($pdo, $orderId)];
                }
            }

            if ($forceRestart) {
                $pdo->prepare("
                    UPDATE driver_dispatch_requests
                    SET status = 'cancelled', responded_at = NOW()
                    WHERE order_id = ? AND status IN ('queued', 'pending', 'rejected', 'expired')
                ")->execute([$orderId]);
                $excludedIds = [];
            } else {
                // Cancel any leftover queued rows before rebuilding fresh nearest list; keep rejected/expired excluded
                $pdo->prepare("
                    UPDATE driver_dispatch_requests
                    SET status = 'cancelled', responded_at = NOW()
                    WHERE order_id = ? AND status = 'queued'
                ")->execute([$orderId]);

                $exStmt = $pdo->prepare("
                    SELECT DISTINCT driver_id
                    FROM driver_dispatch_requests
                    WHERE order_id = ? AND status IN ('rejected', 'expired')
                ");
                $exStmt->execute([$orderId]);
                $excludedIds = array_map('intval', $exStmt->fetchAll(PDO::FETCH_COLUMN));
            }

            $hotelLat = (float)($order['hotel_lat'] ?? 0.0);
            $hotelLng = (float)($order['hotel_lng'] ?? 0.0);
            $candidates = self::fetchEligibleCandidates($pdo, $orderId, $vendorId, $hotelLat, $hotelLng, $excludedIds);

            if (empty($candidates)) {
                $pdo->commit();
                $exhaustedJob = $order;
            } else {
                $timeoutSec = self::REQUEST_TIMEOUT_SECONDS;
                $insertFirstStmt = $pdo->prepare("
                    INSERT INTO driver_dispatch_requests
                        (order_id, hotel_id, vendor_id, driver_id, distance_km, sort_order, status, offered_at, expires_at, created_at)
                    VALUES
                        (?, ?, ?, ?, ?, ?, 'pending', NOW(), DATE_ADD(NOW(), INTERVAL {$timeoutSec} SECOND), NOW())
                ");
                $insertQueuedStmt = $pdo->prepare("
                    INSERT INTO driver_dispatch_requests
                        (order_id, hotel_id, vendor_id, driver_id, distance_km, sort_order, status, offered_at, expires_at, created_at)
                    VALUES
                        (?, ?, ?, ?, ?, ?, 'queued', NULL, NULL, NOW())
                ");

                $firstRequestId = 0;
                $firstCandidate = null;

                foreach ($candidates as $idx => $cand) {
                    $isFirst = ($idx === 0);
                    $params = [
                        $orderId,
                        (int)$order['hotel_id'],
                        $vendorId,
                        (int)$cand['driver_id'],
                        (float)$cand['distance_km'],
                        $idx + 1,
                    ];
                    if ($isFirst) {
                        $insertFirstStmt->execute($params);
                        $firstRequestId = (int)$pdo->lastInsertId();
                        $firstCandidate = $cand;
                    } else {
                        $insertQueuedStmt->execute($params);
                    }
                }

                $pdo->commit();

                if ($firstCandidate !== null) {
                    $notificationJob = [
                        'order'      => $order,
                        'request_id' => $firstRequestId,
                        'candidate'  => $firstCandidate,
                        'attempt'    => 1,
                        'total'      => count($candidates),
                    ];
                }
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'message' => 'Dispatch error: ' . $e->getMessage()];
        }

        if ($notificationJob !== null) {
            self::sendOfferNotifications(
                $pdo,
                $notificationJob['order'],
                $notificationJob['request_id'],
                $notificationJob['candidate'],
                $notificationJob['attempt'],
                $notificationJob['total']
            );
        } elseif ($exhaustedJob !== null) {
            self::sendExhaustedNotifications($exhaustedJob);
        }

        return ['ok' => true, 'snapshot' => self::buildSnapshot($pdo, $orderId)];
    }

    /**
     * Expire any timed-out pending requests and escalate their orders to the next nearest queued driver.
     */
    public static function advanceExpiredDispatches(PDO $pdo, ?int $onlyOrderId = null): array {
        self::ensureSchema($pdo);

        if ($onlyOrderId !== null) {
            $stmt = $pdo->prepare("
                SELECT DISTINCT order_id
                FROM driver_dispatch_requests
                WHERE order_id = ? AND status = 'pending' AND expires_at IS NOT NULL AND expires_at <= NOW()
            ");
            $stmt->execute([$onlyOrderId]);
        } else {
            $stmt = $pdo->query("
                SELECT DISTINCT order_id
                FROM driver_dispatch_requests
                WHERE status = 'pending' AND expires_at IS NOT NULL AND expires_at <= NOW()
                LIMIT 20
            ");
        }

        $orderIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $results = [];
        foreach ($orderIds as $oid) {
            $results[$oid] = self::promoteNextCandidate($pdo, $oid, true);
        }
        return $results;
    }

    /**
     * Promote the next nearest queued (or newly available) driver for an order.
     */
    public static function promoteNextCandidate(PDO $pdo, int $orderId, bool $expireTimedOut = false): array {
        self::ensureSchema($pdo);

        $cancelledDriverIds = [];
        $nextJob = null;
        $exhaustedOrder = null;

        $pdo->beginTransaction();
        try {
            $orderStmt = $pdo->prepare("
                SELECT o.order_id, o.customer_id, o.hotel_id, o.driver_id, o.status,
                       o.grand_total, o.delivery_fee, o.delivery_address,
                       COALESCE(o.packaging_type, 'tiffin') AS packaging_type,
                       h.vendor_id, h.hotel_name, h.hotel_address,
                       h.latitude AS hotel_lat, h.longitude AS hotel_lng
                FROM orders o
                JOIN hotels h ON o.hotel_id = h.id
                WHERE o.order_id = ?
                FOR UPDATE
            ");
            $orderStmt->execute([$orderId]);
            $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

            if (!$order) {
                $pdo->rollBack();
                return ['promoted' => false, 'reason' => 'order_not_found'];
            }

            if (!empty($order['driver_id']) || !in_array($order['status'], ['ready'], true)) {
                $pdo->prepare("
                    UPDATE driver_dispatch_requests
                    SET status = 'cancelled', responded_at = NOW()
                    WHERE order_id = ? AND status IN ('queued', 'pending')
                ")->execute([$orderId]);
                $pdo->commit();
                return ['promoted' => false, 'reason' => 'order_already_handled'];
            }

            if ($expireTimedOut) {
                $expStmt = $pdo->prepare("
                    SELECT id, driver_id
                    FROM driver_dispatch_requests
                    WHERE order_id = ? AND status = 'pending' AND expires_at IS NOT NULL AND expires_at <= NOW()
                    FOR UPDATE
                ");
                $expStmt->execute([$orderId]);
                $expiredRows = $expStmt->fetchAll(PDO::FETCH_ASSOC);

                if (empty($expiredRows)) {
                    $pdo->commit();
                    return ['promoted' => false, 'reason' => 'nothing_expired'];
                }

                $pdo->prepare("
                    UPDATE driver_dispatch_requests
                    SET status = 'expired', responded_at = NOW()
                    WHERE order_id = ? AND status = 'pending' AND expires_at IS NOT NULL AND expires_at <= NOW()
                ")->execute([$orderId]);

                foreach ($expiredRows as $er) {
                    $cancelledDriverIds[] = (int)$er['driver_id'];
                }
            } else {
                // Ensure no stale active pending remains
                $stillPending = $pdo->prepare("
                    SELECT id FROM driver_dispatch_requests
                    WHERE order_id = ? AND status = 'pending' AND expires_at > NOW()
                    LIMIT 1 FOR UPDATE
                ");
                $stillPending->execute([$orderId]);
                if ($stillPending->fetch(PDO::FETCH_ASSOC)) {
                    $pdo->commit();
                    return ['promoted' => false, 'reason' => 'already_pending'];
                }
            }

            // Pick next queued driver who is still online & free
            $queuedStmt = $pdo->prepare("
                SELECT r.id, r.driver_id, r.distance_km, r.sort_order,
                       d.full_name, d.phone_number, d.vehicle_number, d.latitude, d.longitude, d.is_online,
                       COALESCE(d.status, 'active') AS driver_status
                FROM driver_dispatch_requests r
                JOIN drivers d ON r.driver_id = d.id
                WHERE r.order_id = ? AND r.status = 'queued'
                ORDER BY r.sort_order ASC, r.id ASC
                FOR UPDATE
            ");
            $queuedStmt->execute([$orderId]);
            $queuedRows = $queuedStmt->fetchAll(PDO::FETCH_ASSOC);

            $chosenRow = null;
            foreach ($queuedRows as $qr) {
                $candDriverId = (int)$qr['driver_id'];
                $isEligibleNow = ((int)$qr['is_online'] === 1) && ($qr['driver_status'] === 'active');
                if ($isEligibleNow) {
                    $busyStmt = $pdo->prepare("
                        SELECT 1 FROM orders
                        WHERE driver_id = ? AND order_id != ?
                          AND status IN ('assigned', 'accepted_by_driver', 'picked_up', 'arrived_at_customer')
                        LIMIT 1
                    ");
                    $busyStmt->execute([$candDriverId, $orderId]);
                    if ($busyStmt->fetchColumn()) {
                        $isEligibleNow = false;
                    }
                }
                if ($isEligibleNow) {
                    $pendOtherStmt = $pdo->prepare("
                        SELECT 1 FROM driver_dispatch_requests
                        WHERE driver_id = ? AND order_id != ? AND status = 'pending' AND expires_at > NOW()
                        LIMIT 1
                    ");
                    $pendOtherStmt->execute([$candDriverId, $orderId]);
                    if ($pendOtherStmt->fetchColumn()) {
                        $isEligibleNow = false;
                    }
                }

                if ($isEligibleNow) {
                    $chosenRow = $qr;
                    break;
                } else {
                    $pdo->prepare("UPDATE driver_dispatch_requests SET status = 'cancelled', responded_at = NOW() WHERE id = ?")
                        ->execute([(int)$qr['id']]);
                }
            }

            $timeoutSec = self::REQUEST_TIMEOUT_SECONDS;

            if ($chosenRow !== null) {
                // Recompute current distance based on latest driver GPS
                $hotelLat = (float)($order['hotel_lat'] ?? 0.0);
                $hotelLng = (float)($order['hotel_lng'] ?? 0.0);
                $freshDist = self::calculateDistanceKm(
                    $hotelLat,
                    $hotelLng,
                    (float)($chosenRow['latitude'] ?? 0.0),
                    (float)($chosenRow['longitude'] ?? 0.0)
                );

                $pdo->prepare("
                    UPDATE driver_dispatch_requests
                    SET status = 'pending', distance_km = ?, offered_at = NOW(), expires_at = DATE_ADD(NOW(), INTERVAL {$timeoutSec} SECOND)
                    WHERE id = ?
                ")->execute([$freshDist, (int)$chosenRow['id']]);

                $countStmt = $pdo->prepare("
                    SELECT COUNT(*) AS total_cnt,
                           SUM(CASE WHEN status IN ('rejected','expired','pending','accepted') THEN 1 ELSE 0 END) AS attempt_cnt
                    FROM driver_dispatch_requests
                    WHERE order_id = ? AND status != 'cancelled'
                ");
                $countStmt->execute([$orderId]);
                $counts = $countStmt->fetch(PDO::FETCH_ASSOC);

                $pdo->commit();

                $nextJob = [
                    'order'      => $order,
                    'request_id' => (int)$chosenRow['id'],
                    'candidate'  => [
                        'driver_id'      => (int)$chosenRow['driver_id'],
                        'full_name'      => $chosenRow['full_name'] ?? 'Driver',
                        'phone_number'   => $chosenRow['phone_number'] ?? '',
                        'vehicle_number' => $chosenRow['vehicle_number'] ?? '',
                        'distance_km'    => $freshDist,
                    ],
                    'attempt'    => max(1, (int)($counts['attempt_cnt'] ?? 1)),
                    'total'      => max(1, (int)($counts['total_cnt'] ?? 1)),
                ];
            } else {
                // Fallback: check if any brand-new driver came online who hasn't been tried yet for this order
                $exStmt = $pdo->prepare("
                    SELECT DISTINCT driver_id FROM driver_dispatch_requests
                    WHERE order_id = ? AND status IN ('rejected', 'expired')
                ");
                $exStmt->execute([$orderId]);
                $excludedIds = array_map('intval', $exStmt->fetchAll(PDO::FETCH_COLUMN));

                $vendorId = (int)$order['vendor_id'];
                $freshCandidates = self::fetchEligibleCandidates(
                    $pdo,
                    $orderId,
                    $vendorId,
                    (float)($order['hotel_lat'] ?? 0.0),
                    (float)($order['hotel_lng'] ?? 0.0),
                    $excludedIds
                );

                if (!empty($freshCandidates)) {
                    $cand = $freshCandidates[0];
                    $maxSortStmt = $pdo->prepare("SELECT COALESCE(MAX(sort_order), 0) FROM driver_dispatch_requests WHERE order_id = ?");
                    $maxSortStmt->execute([$orderId]);
                    $nextSort = (int)$maxSortStmt->fetchColumn() + 1;

                    $insStmt = $pdo->prepare("
                        INSERT INTO driver_dispatch_requests
                            (order_id, hotel_id, vendor_id, driver_id, distance_km, sort_order, status, offered_at, expires_at, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, 'pending', NOW(), DATE_ADD(NOW(), INTERVAL {$timeoutSec} SECOND), NOW())
                    ");
                    $insStmt->execute([
                        $orderId,
                        (int)$order['hotel_id'],
                        $vendorId,
                        (int)$cand['driver_id'],
                        (float)$cand['distance_km'],
                        $nextSort,
                    ]);
                    $newReqId = (int)$pdo->lastInsertId();

                    $pdo->commit();

                    $nextJob = [
                        'order'      => $order,
                        'request_id' => $newReqId,
                        'candidate'  => $cand,
                        'attempt'    => $nextSort,
                        'total'      => $nextSort + count($freshCandidates) - 1,
                    ];
                } else {
                    $pdo->commit();
                    $exhaustedOrder = $order;
                }
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['promoted' => false, 'reason' => $e->getMessage()];
        }

        foreach ($cancelledDriverIds as $expDriverId) {
            self::sendDriverRequestCancelled($expDriverId, $orderId, 'expired');
        }

        if ($nextJob !== null) {
            self::sendOfferNotifications(
                $pdo,
                $nextJob['order'],
                $nextJob['request_id'],
                $nextJob['candidate'],
                $nextJob['attempt'],
                $nextJob['total']
            );
            return ['promoted' => true, 'driver_id' => $nextJob['candidate']['driver_id']];
        }

        if ($exhaustedOrder !== null) {
            self::sendExhaustedNotifications($exhaustedOrder);
        }

        return ['promoted' => false, 'reason' => 'exhausted'];
    }

    /**
     * Handle driver's accept / reject / timeout response atomically.
     */
    public static function respondToRequest(PDO $pdo, int $orderId, int $driverId, string $action): array {
        self::ensureSchema($pdo);
        $action = strtolower(trim($action));
        if (!in_array($action, ['accept', 'reject', 'timeout'], true)) {
            return ['ok' => false, 'code' => 400, 'message' => 'Invalid action. Use accept, reject, or timeout.'];
        }

        $acceptedNotifyData = null;
        $shouldEscalate = false;
        $cancelNotifyDriverId = 0;

        $pdo->beginTransaction();
        try {
            $orderStmt = $pdo->prepare("
                SELECT o.order_id, o.customer_id, o.hotel_id, o.driver_id, o.status,
                       h.vendor_id, h.hotel_name, h.photo_url
                FROM orders o
                JOIN hotels h ON o.hotel_id = h.id
                WHERE o.order_id = ?
                FOR UPDATE
            ");
            $orderStmt->execute([$orderId]);
            $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

            if (!$order) {
                $pdo->rollBack();
                return ['ok' => false, 'code' => 404, 'message' => 'Order not found.'];
            }

            $reqStmt = $pdo->prepare("
                SELECT id, status, expires_at
                FROM driver_dispatch_requests
                WHERE order_id = ? AND driver_id = ?
                ORDER BY id DESC
                LIMIT 1
                FOR UPDATE
            ");
            $reqStmt->execute([$orderId, $driverId]);
            $req = $reqStmt->fetch(PDO::FETCH_ASSOC);

            $isLegacyManualAssigned = ((int)($order['driver_id'] ?? 0) === $driverId && $order['status'] === 'assigned');

            if ($action === 'accept') {
                // Idempotent check
                if ((int)($order['driver_id'] ?? 0) === $driverId && $order['status'] === 'accepted_by_driver') {
                    $pdo->commit();
                    return [
                        'ok'      => true,
                        'message' => 'Order already accepted.',
                        'data'    => ['order_id' => $orderId, 'status' => 'accepted_by_driver', 'driver_id' => $driverId],
                    ];
                }

                // Order taken by another driver or no longer open
                if (!empty($order['driver_id']) && (int)$order['driver_id'] !== $driverId) {
                    $pdo->rollBack();
                    return ['ok' => false, 'code' => 409, 'message' => 'This order has already been accepted by another driver.'];
                }
                if (!in_array($order['status'], ['ready', 'assigned'], true)) {
                    $pdo->rollBack();
                    return ['ok' => false, 'code' => 409, 'message' => "Order cannot be accepted (current status: {$order['status']})."];
                }

                if (!$isLegacyManualAssigned) {
                    if (!$req) {
                        $pdo->rollBack();
                        return ['ok' => false, 'code' => 403, 'message' => 'No active request found for you on this order.'];
                    }
                    if ($req['status'] !== 'pending') {
                        $pdo->rollBack();
                        return ['ok' => false, 'code' => 409, 'message' => 'This order request has expired or moved to another driver.'];
                    }
                }

                // Enforce single active delivery per driver
                $activeStmt = $pdo->prepare("
                    SELECT order_id FROM orders
                    WHERE driver_id = ? AND order_id != ?
                      AND status IN ('assigned', 'accepted_by_driver', 'picked_up', 'arrived_at_customer')
                    LIMIT 1
                ");
                $activeStmt->execute([$driverId, $orderId]);
                $existingActive = $activeStmt->fetchColumn();
                if ($existingActive) {
                    $pdo->rollBack();
                    return ['ok' => false, 'code' => 409, 'message' => "Complete your active Order #{$existingActive} before accepting a new order."];
                }

                if ($req) {
                    $pdo->prepare("UPDATE driver_dispatch_requests SET status = 'accepted', responded_at = NOW() WHERE id = ?")
                        ->execute([(int)$req['id']]);
                    $pdo->prepare("
                        UPDATE driver_dispatch_requests
                        SET status = 'cancelled', responded_at = NOW()
                        WHERE order_id = ? AND id != ? AND status IN ('queued', 'pending')
                    ")->execute([$orderId, (int)$req['id']]);
                }

                $pdo->prepare("
                    UPDATE orders
                    SET driver_id = ?, status = 'accepted_by_driver', updated_at = NOW()
                    WHERE order_id = ?
                ")->execute([$driverId, $orderId]);

                $drvStmt = $pdo->prepare("SELECT full_name, phone_number, vehicle_number FROM drivers WHERE id = ? LIMIT 1");
                $drvStmt->execute([$driverId]);
                $drv = $drvStmt->fetch(PDO::FETCH_ASSOC) ?: [];

                $pdo->commit();

                $acceptedNotifyData = [
                    'order'  => $order,
                    'driver' => $drv,
                ];
            } else {
                // Reject or timeout
                if ($req && $req['status'] === 'pending') {
                    $newReqStatus = ($action === 'timeout') ? 'expired' : 'rejected';
                    $pdo->prepare("UPDATE driver_dispatch_requests SET status = ?, responded_at = NOW() WHERE id = ?")
                        ->execute([$newReqStatus, (int)$req['id']]);
                    $pdo->commit();
                    $cancelNotifyDriverId = $driverId;
                    $shouldEscalate = true;
                } elseif ($isLegacyManualAssigned) {
                    $pdo->prepare("UPDATE orders SET driver_id = NULL, status = 'ready', updated_at = NOW() WHERE order_id = ?")
                        ->execute([$orderId]);
                    if ($req) {
                        $pdo->prepare("UPDATE driver_dispatch_requests SET status = 'rejected', responded_at = NOW() WHERE id = ?")
                            ->execute([(int)$req['id']]);
                    }
                    $pdo->commit();
                    $cancelNotifyDriverId = $driverId;
                    $shouldEscalate = true;
                } else {
                    $pdo->commit();
                    return [
                        'ok'      => true,
                        'message' => 'Request already closed.',
                        'data'    => ['order_id' => $orderId, 'status' => $order['status']],
                    ];
                }
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'code' => 500, 'message' => 'Error responding to request: ' . $e->getMessage()];
        }

        if ($acceptedNotifyData !== null) {
            $order = $acceptedNotifyData['order'];
            $drv = $acceptedNotifyData['driver'];
            $vendorId = (int)$order['vendor_id'];
            $customerId = (int)$order['customer_id'];
            $hotelId = (int)$order['hotel_id'];
            $driverName = $drv['full_name'] ?? 'Driver';

            try {
                $statusData = [
                    'order_id'       => $orderId,
                    'customer_id'    => $customerId,
                    'hotel_id'       => $hotelId,
                    'vendor_id'      => $vendorId,
                    'driver_id'      => $driverId,
                    'driver_name'    => $driverName,
                    'driver_phone'   => $drv['phone_number'] ?? '',
                    'vehicle_number' => $drv['vehicle_number'] ?? '',
                    'status'         => 'accepted_by_driver',
                ];
                AblyHelper::publishOrderUpdate($orderId, $statusData);
                AblyHelper::publish('ORDER_STATUS_UPDATED', $statusData, AblyHelper::getVendorChannel($vendorId));
                AblyHelper::publish('DISPATCH_STATUS_UPDATED', [
                    'order_id'        => $orderId,
                    'vendor_id'       => $vendorId,
                    'dispatch_status' => 'accepted',
                    'driver_id'       => $driverId,
                    'driver_name'     => $driverName,
                    'driver_phone'    => $drv['phone_number'] ?? '',
                    'vehicle_number'  => $drv['vehicle_number'] ?? '',
                ], AblyHelper::getVendorChannel($vendorId));

                FcmHelper::sendToCustomer($customerId, "Driver Assigned", "$driverName accepted your Order #$orderId and is heading to pickup.", [
                    'order_id'  => (string)$orderId,
                    'event'     => 'ORDER_STATUS_UPDATED',
                    'status'    => 'accepted_by_driver',
                    'image_url' => (string)($order['photo_url'] ?? ''),
                ]);
                FcmHelper::sendToVendor($vendorId, "Driver Accepted Order #$orderId", "$driverName accepted Order #$orderId and is coming to your kitchen for pickup.", [
                    'order_id'  => (string)$orderId,
                    'driver_id' => (string)$driverId,
                    'event'     => 'DISPATCH_STATUS_UPDATED',
                    'status'    => 'accepted_by_driver',
                ]);
            } catch (Throwable $e) {
                error_log("Accept dispatch notification error: " . $e->getMessage());
            }

            return [
                'ok'      => true,
                'message' => 'Order accepted successfully! Head to pickup location.',
                'data'    => ['order_id' => $orderId, 'status' => 'accepted_by_driver', 'driver_id' => $driverId],
            ];
        }

        if ($cancelNotifyDriverId > 0) {
            self::sendDriverRequestCancelled($cancelNotifyDriverId, $orderId, $action);
        }

        if ($shouldEscalate) {
            $promotion = self::promoteNextCandidate($pdo, $orderId, false);
            return [
                'ok'      => true,
                'message' => ($action === 'timeout') ? 'Request timed out. Moving to next nearest driver.' : 'Order declined. Forwarding to next nearest driver.',
                'data'    => [
                    'order_id'  => $orderId,
                    'escalated' => (bool)($promotion['promoted'] ?? false),
                ],
            ];
        }

        return ['ok' => true, 'message' => 'Updated.', 'data' => ['order_id' => $orderId]];
    }

    /**
     * Fetch active pending dispatch offers for a driver.
     */
    public static function getPendingOffersForDriver(PDO $pdo, int $driverId): array {
        self::advanceExpiredDispatches($pdo);

        $stmt = $pdo->prepare("
            SELECT
                r.id AS request_id,
                r.order_id,
                r.distance_km,
                r.sort_order,
                GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), r.expires_at)) AS expires_in_seconds,
                o.grand_total,
                o.delivery_fee,
                o.delivery_address,
                COALESCE(o.packaging_type, 'tiffin') AS packaging_type,
                o.created_at,
                o.customer_id,
                h.id AS hotel_id,
                h.hotel_name,
                h.hotel_address,
                h.latitude AS hotel_lat,
                h.longitude AS hotel_lng,
                cust.full_name AS customer_name,
                cust.phone_number AS customer_phone,
                (SELECT ca.latitude FROM customer_addresses ca WHERE ca.customer_id = o.customer_id ORDER BY ca.is_default DESC, ca.id DESC LIMIT 1) AS customer_lat,
                (SELECT ca.longitude FROM customer_addresses ca WHERE ca.customer_id = o.customer_id ORDER BY ca.is_default DESC, ca.id DESC LIMIT 1) AS customer_lng
            FROM driver_dispatch_requests r
            JOIN orders o ON r.order_id = o.order_id
            JOIN hotels h ON o.hotel_id = h.id
            JOIN customers cust ON o.customer_id = cust.id
            WHERE r.driver_id = ?
              AND r.status = 'pending'
              AND r.expires_at > NOW()
              AND o.driver_id IS NULL
              AND o.status = 'ready'
            ORDER BY r.id DESC
        ");
        $stmt->execute([$driverId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $hotelLat = (float)($row['hotel_lat'] ?? 0.0);
            $hotelLng = (float)($row['hotel_lng'] ?? 0.0);
            $custLat = (float)($row['customer_lat'] ?? 0.0);
            $custLng = (float)($row['customer_lng'] ?? 0.0);
            $dropDist = self::calculateDistanceKm($hotelLat, $hotelLng, $custLat, $custLng);
            if ($dropDist >= 9999.0) {
                $dropDist = 3.5;
            }
            $deliveryFee = (float)($row['delivery_fee'] ?? 0.0);
            $earning = $deliveryFee > 0 ? $deliveryFee : round(35.0 + ($dropDist * 6.0), 2);

            $row['request_id']         = (int)$row['request_id'];
            $row['order_id']           = (int)$row['order_id'];
            $row['hotel_id']           = (int)$row['hotel_id'];
            $row['driver_id']          = $driverId;
            $row['distance_km']        = (float)$row['distance_km'];
            $row['pickup_distance']    = (float)$row['distance_km'];
            $row['drop_distance']      = $dropDist;
            $row['expires_in_seconds'] = (int)$row['expires_in_seconds'];
            $row['grand_total']        = (float)$row['grand_total'];
            $row['driver_earning']     = $earning;
            $row['hotel_lat']          = $hotelLat;
            $row['hotel_lng']          = $hotelLng;
            $row['customer_lat']       = $custLat;
            $row['customer_lng']       = $custLng;
            $row['pickup_address']     = $row['hotel_address'] ?? '';
            $row['drop_address']       = $row['delivery_address'] ?? '';
            $row['packaging_type']     = normalizePackagingType($row['packaging_type'] ?? 'tiffin');
        }

        return $rows;
    }

    /**
     * Build live dispatch status snapshot for vendor UI.
     */
    public static function buildSnapshot(PDO $pdo, int $orderId): array {
        self::ensureSchema($pdo);

        $orderStmt = $pdo->prepare("
            SELECT o.order_id, o.status, o.driver_id,
                   d.full_name AS assigned_driver_name, d.phone_number AS assigned_driver_phone, d.vehicle_number AS assigned_vehicle
            FROM orders o
            LEFT JOIN drivers d ON o.driver_id = d.id
            WHERE o.order_id = ?
            LIMIT 1
        ");
        $orderStmt->execute([$orderId]);
        $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            return ['order_id' => $orderId, 'dispatch_status' => 'not_found'];
        }

        if (!empty($order['driver_id']) && in_array($order['status'], ['assigned', 'accepted_by_driver', 'picked_up', 'arrived_at_customer', 'completed'], true)) {
            return [
                'order_id'            => $orderId,
                'order_status'        => $order['status'],
                'dispatch_status'     => ($order['status'] === 'assigned') ? 'pending' : 'accepted',
                'driver_id'           => (int)$order['driver_id'],
                'driver_name'         => $order['assigned_driver_name'] ?? 'Driver',
                'driver_phone'        => $order['assigned_driver_phone'] ?? '',
                'vehicle_number'      => $order['assigned_vehicle'] ?? '',
                'distance_km'         => 0.0,
                'expires_in_seconds'  => 0,
                'attempt_number'      => 1,
                'total_candidates'    => 1,
                'rejected_count'      => 0,
                'expired_count'       => 0,
            ];
        }

        $pendingStmt = $pdo->prepare("
            SELECT r.id, r.driver_id, r.distance_km,
                   GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), r.expires_at)) AS expires_in_seconds,
                   d.full_name, d.phone_number, d.vehicle_number
            FROM driver_dispatch_requests r
            JOIN drivers d ON r.driver_id = d.id
            WHERE r.order_id = ? AND r.status = 'pending' AND r.expires_at > NOW()
            ORDER BY r.id DESC
            LIMIT 1
        ");
        $pendingStmt->execute([$orderId]);
        $pending = $pendingStmt->fetch(PDO::FETCH_ASSOC);

        $statsStmt = $pdo->prepare("
            SELECT
                SUM(CASE WHEN status != 'cancelled' THEN 1 ELSE 0 END) AS total_candidates,
                SUM(CASE WHEN status IN ('rejected','expired','pending','accepted') THEN 1 ELSE 0 END) AS attempt_number,
                SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) AS rejected_count,
                SUM(CASE WHEN status = 'expired' THEN 1 ELSE 0 END) AS expired_count,
                SUM(CASE WHEN status = 'queued' THEN 1 ELSE 0 END) AS queued_count
            FROM driver_dispatch_requests
            WHERE order_id = ?
        ");
        $statsStmt->execute([$orderId]);
        $stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $totalCand = (int)($stats['total_candidates'] ?? 0);
        $rejectedCnt = (int)($stats['rejected_count'] ?? 0);
        $expiredCnt = (int)($stats['expired_count'] ?? 0);

        if ($pending) {
            return [
                'order_id'           => $orderId,
                'order_status'       => $order['status'],
                'dispatch_status'    => 'pending',
                'request_id'         => (int)$pending['id'],
                'driver_id'          => (int)$pending['driver_id'],
                'driver_name'        => $pending['full_name'] ?? 'Driver',
                'driver_phone'       => $pending['phone_number'] ?? '',
                'vehicle_number'     => $pending['vehicle_number'] ?? '',
                'distance_km'        => (float)$pending['distance_km'],
                'expires_in_seconds' => (int)$pending['expires_in_seconds'],
                'attempt_number'     => max(1, (int)($stats['attempt_number'] ?? 1)),
                'total_candidates'   => max(1, $totalCand),
                'rejected_count'     => $rejectedCnt,
                'expired_count'      => $expiredCnt,
            ];
        }

        $statusLabel = ($totalCand > 0 || $rejectedCnt > 0 || $expiredCnt > 0) ? 'exhausted' : 'idle';
        return [
            'order_id'           => $orderId,
            'order_status'       => $order['status'],
            'dispatch_status'    => $statusLabel,
            'driver_id'          => null,
            'driver_name'        => null,
            'driver_phone'       => null,
            'vehicle_number'     => null,
            'distance_km'        => 0.0,
            'expires_in_seconds' => 0,
            'attempt_number'     => (int)($stats['attempt_number'] ?? 0),
            'total_candidates'   => $totalCand,
            'rejected_count'     => $rejectedCnt,
            'expired_count'      => $expiredCnt,
        ];
    }

    private static function sendOfferNotifications(
        PDO $pdo,
        array $order,
        int $requestId,
        array $candidate,
        int $attempt,
        int $total
    ): void {
        $orderId  = (int)$order['order_id'];
        $vendorId = (int)$order['vendor_id'];
        $hotelId  = (int)$order['hotel_id'];
        $driverId = (int)$candidate['driver_id'];
        $distKm   = (float)$candidate['distance_km'];

        $hotelLat = (float)($order['hotel_lat'] ?? 0.0);
        $hotelLng = (float)($order['hotel_lng'] ?? 0.0);
        $custAddrStmt = $pdo->prepare("SELECT latitude, longitude FROM customer_addresses WHERE customer_id = ? ORDER BY is_default DESC, id DESC LIMIT 1");
        $custAddrStmt->execute([(int)$order['customer_id']]);
        $custAddr = $custAddrStmt->fetch(PDO::FETCH_ASSOC);
        $custLat = $custAddr ? (float)$custAddr['latitude'] : 0.0;
        $custLng = $custAddr ? (float)$custAddr['longitude'] : 0.0;

        $dropDistKm = self::calculateDistanceKm($hotelLat, $hotelLng, $custLat, $custLng);
        if ($dropDistKm >= 9999.0) {
            $dropDistKm = 3.5;
        }
        $deliveryFee = (float)($order['delivery_fee'] ?? 0.0);
        $driverEarning = $deliveryFee > 0 ? $deliveryFee : round(35.0 + ($dropDistKm * 6.0), 2);

        $hotelName = $order['hotel_name'] ?? 'Mess';
        $payload = [
            'request_id'         => $requestId,
            'order_id'           => $orderId,
            'driver_id'          => $driverId,
            'hotel_id'           => $hotelId,
            'vendor_id'          => $vendorId,
            'hotel_name'         => $hotelName,
            'pickup_address'     => $order['hotel_address'] ?? '',
            'drop_address'       => $order['delivery_address'] ?? '',
            'packaging_type'     => normalizePackagingType($order['packaging_type'] ?? 'tiffin'),
            'grand_total'        => (float)($order['grand_total'] ?? 0.0),
            'driver_earning'     => $driverEarning,
            'distance_km'        => $distKm,
            'pickup_distance'    => $distKm,
            'drop_distance'      => $dropDistKm,
            'expires_in_seconds' => self::REQUEST_TIMEOUT_SECONDS,
            'attempt_number'     => $attempt,
            'total_candidates'   => $total,
        ];

        try {
            $drvChannel = AblyHelper::getDriverChannel($driverId);
            AblyHelper::publish('DRIVER_ORDER_REQUEST', $payload, $drvChannel);
            AblyHelper::publish('DRIVER_ORDER_REQUEST', $payload, "driver_{$driverId}");

            // Also publish ORDER_ASSIGNED for backward compatibility with older installed driver APKs
            $compatPayload = array_merge($payload, [
                'status'            => 'assigned',
                'is_dispatch_offer' => true,
            ]);
            AblyHelper::publish('ORDER_ASSIGNED', $compatPayload, $drvChannel);
            AblyHelper::publish('ORDER_ASSIGNED', $compatPayload, "driver_{$driverId}");

            AblyHelper::publish('DISPATCH_STATUS_UPDATED', [
                'order_id'           => $orderId,
                'vendor_id'          => $vendorId,
                'dispatch_status'    => 'pending',
                'request_id'         => $requestId,
                'driver_id'          => $driverId,
                'driver_name'        => $candidate['full_name'] ?? 'Driver',
                'driver_phone'       => $candidate['phone_number'] ?? '',
                'vehicle_number'     => $candidate['vehicle_number'] ?? '',
                'distance_km'        => $distKm,
                'expires_in_seconds' => self::REQUEST_TIMEOUT_SECONDS,
                'attempt_number'     => $attempt,
                'total_candidates'   => $total,
            ], AblyHelper::getVendorChannel($vendorId));

            $distText = ($distKm < 9000.0) ? "{$distKm} km away • " : '';
            FcmHelper::sendToDriver(
                $driverId,
                "New Order Request (#{$orderId})",
                "{$distText}Pickup from {$hotelName}. Tap to accept within 30s.",
                [
                    'event'      => 'DRIVER_ORDER_REQUEST',
                    'order_id'   => (string)$orderId,
                    'request_id' => (string)$requestId,
                    'driver_id'  => (string)$driverId,
                    'hotel_name' => (string)$hotelName,
                ]
            );
        } catch (Throwable $e) {
            error_log("sendOfferNotifications error: " . $e->getMessage());
        }
    }

    private static function sendDriverRequestCancelled(int $driverId, int $orderId, string $reason): void {
        try {
            $payload = [
                'order_id'  => $orderId,
                'driver_id' => $driverId,
                'reason'    => $reason,
            ];
            AblyHelper::publish('DRIVER_REQUEST_CANCELLED', $payload, AblyHelper::getDriverChannel($driverId));
            AblyHelper::publish('DRIVER_REQUEST_CANCELLED', $payload, "driver_{$driverId}");
        } catch (Throwable $e) {
            error_log("sendDriverRequestCancelled error: " . $e->getMessage());
        }
    }

    private static function sendExhaustedNotifications(array $order): void {
        $orderId = (int)$order['order_id'];
        $vendorId = (int)$order['vendor_id'];
        try {
            AblyHelper::publish('DISPATCH_STATUS_UPDATED', [
                'order_id'        => $orderId,
                'vendor_id'       => $vendorId,
                'dispatch_status' => 'exhausted',
            ], AblyHelper::getVendorChannel($vendorId));

            FcmHelper::sendToVendor(
                $vendorId,
                "No Driver Accepted Order #{$orderId}",
                "Nearby drivers did not accept Order #{$orderId}. Tap to retry or assign manually.",
                [
                    'order_id' => (string)$orderId,
                    'event'    => 'DISPATCH_STATUS_UPDATED',
                    'status'   => 'exhausted',
                ]
            );
        } catch (Throwable $e) {
            error_log("sendExhaustedNotifications error: " . $e->getMessage());
        }
    }
}
