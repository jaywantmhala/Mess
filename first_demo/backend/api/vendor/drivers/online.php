<?php
/**
 * GET /api/vendor/drivers/online
 * Returns list of drivers available for assignment to the authenticated vendor.
 * Includes drivers registered under this vendor as well as independent drivers.
 * Requires: Authorization: Bearer <JWT> (Vendor role required)
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../helpers/jwt.php';
require_once __DIR__ . '/../../../helpers/response.php';
require_once __DIR__ . '/../../../helpers/driver_dispatch_helper.php';

// ── JWT Authentication ────────────────────────────────────────────────────────
$token   = JWT::getBearerToken();
$payload = $token ? JWT::verify($token) : null;

if (!$payload || ($payload['role'] ?? '') !== 'vendor') {
    sendError('Unauthorized access. Vendor token required.', 401);
}

$vendorId = (int)$payload['sub'];

try {
    $pdo = getDBConnection();
    DriverDispatchHelper::ensureSchema($pdo);

    $hotelId = isset($_GET['hotel_id']) ? (int)$_GET['hotel_id'] : 0;
    if ($hotelId > 0) {
        $hotelStmt = $pdo->prepare("SELECT latitude, longitude FROM hotels WHERE id = ? AND vendor_id = ? LIMIT 1");
        $hotelStmt->execute([$hotelId, $vendorId]);
    } else {
        $hotelStmt = $pdo->prepare("SELECT latitude, longitude FROM hotels WHERE vendor_id = ? ORDER BY id ASC LIMIT 1");
        $hotelStmt->execute([$vendorId]);
    }
    $hotelCoords = $hotelStmt->fetch(PDO::FETCH_ASSOC);
    $hotelLat = $hotelCoords ? (float)($hotelCoords['latitude'] ?? 0.0) : 0.0;
    $hotelLng = $hotelCoords ? (float)($hotelCoords['longitude'] ?? 0.0) : 0.0;

    $vendorScope = DriverDispatchHelper::hasDriverVendorIdColumn($pdo)
        ? " AND (d.vendor_id IS NULL OR d.vendor_id = 0 OR d.vendor_id = ?) "
        : "";

    // Fetch vendor drivers AND independent self-registered online drivers
    $sql = "
        SELECT d.id, d.full_name, d.vehicle_number, d.phone_number, d.max_capacity,
               d.is_online, d.latitude, d.longitude,
               COUNT(o.order_id) as active_order_count
        FROM drivers d
        LEFT JOIN orders o ON o.driver_id = d.id AND o.status IN ('assigned', 'accepted_by_driver', 'picked_up', 'arrived_at_customer')
        WHERE COALESCE(d.status, 'active') = 'active'
          {$vendorScope}
        GROUP BY d.id
        ORDER BY d.is_online DESC, active_order_count ASC, d.id DESC
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(DriverDispatchHelper::hasDriverVendorIdColumn($pdo) ? [$vendorId] : []);

    $drivers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Map output types and compute pickup distance from hotel
    foreach ($drivers as &$driver) {
        $driver['id'] = (int)$driver['id'];
        $driver['max_capacity'] = (int)$driver['max_capacity'];
        $driver['active_order_count'] = (int)$driver['active_order_count'];
        $driver['is_online'] = (int)($driver['is_online'] ?? 0);
        $dLat = (float)($driver['latitude'] ?? 0.0);
        $dLng = (float)($driver['longitude'] ?? 0.0);
        $dist = DriverDispatchHelper::calculateDistanceKm($hotelLat, $hotelLng, $dLat, $dLng);
        $driver['distance_km'] = ($dist >= 9999.0) ? null : $dist;
    }
    unset($driver);

    usort($drivers, function (array $a, array $b): int {
        if ($a['is_online'] !== $b['is_online']) {
            return $b['is_online'] <=> $a['is_online'];
        }
        $aBusy = $a['active_order_count'] >= 1 ? 1 : 0;
        $bBusy = $b['active_order_count'] >= 1 ? 1 : 0;
        if ($aBusy !== $bBusy) {
            return $aBusy <=> $bBusy;
        }
        $da = $a['distance_km'] ?? 9999.0;
        $db = $b['distance_km'] ?? 9999.0;
        return $da <=> $db;
    });

    sendSuccess('Online drivers retrieved.', ['drivers' => $drivers]);

} catch (PDOException $e) {
    sendError('Database error: ' . $e->getMessage(), 500);
}

