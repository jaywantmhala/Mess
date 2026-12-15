<?php
/**
 * GET /api/admin/delivery_tracking/drivers.php
 *
 * Returns live GPS coordinates, online/on-duty status, active delivery order info,
 * and last-updated freshness for every delivery driver in the fleet.
 */

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../helpers/response.php';
require_once __DIR__ . '/../../../helpers/jwt.php';
require_once __DIR__ . '/../../../helpers/redis_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'GET')     { sendError('Method not allowed. Use GET.', 405); }

$token   = JWT::getBearerToken();
$payload = $token ? JWT::verify($token) : null;

if (!$payload || !isset($payload['sub']) || ($payload['role'] ?? '') !== 'admin') {
    sendError('Unauthorized. Admin access required.', 401);
}

$search = isset($_GET['search']) ? trim((string)$_GET['search']) : '';
$status = isset($_GET['status']) ? strtolower(trim((string)$_GET['status'])) : 'all';

try {
    $pdo = getDBConnection();

    $where = [];
    $params = [];

    if ($search !== '') {
        $searchId = preg_replace('/[^0-9]/', '', $search);
        $pattern = '%' . $search . '%';
        $parts = [
            'd.full_name LIKE :s1',
            'd.phone_number LIKE :s2',
            'd.vehicle_number LIKE :s3',
            'd.district LIKE :s4',
            'd.state LIKE :s5',
            'v.full_name LIKE :s6',
            'v.business_name LIKE :s7',
        ];
        $params[':s1'] = $pattern;
        $params[':s2'] = $pattern;
        $params[':s3'] = $pattern;
        $params[':s4'] = $pattern;
        $params[':s5'] = $pattern;
        $params[':s6'] = $pattern;
        $params[':s7'] = $pattern;
        if ($searchId !== '' && (strpos($search, '#') === 0 || is_numeric($search))) {
            $parts[] = 'd.id = :sid';
            $params[':sid'] = (int)$searchId;
        }
        $where[] = '(' . implode(' OR ', $parts) . ')';
    }

    $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

    $sql = "
        SELECT
            d.id,
            d.vendor_id,
            d.full_name,
            d.phone_number,
            d.email,
            d.vehicle_number,
            COALESCE(d.is_online, 0) AS is_online,
            COALESCE(d.status, 'active') AS account_status,
            COALESCE(d.latitude, 0.0) AS latitude,
            COALESCE(d.longitude, 0.0) AS longitude,
            COALESCE(d.country, 'India') AS country,
            COALESCE(d.state, '') AS state,
            COALESCE(d.district, '') AS district,
            COALESCE(d.taluka, '') AS taluka,
            d.updated_at,
            d.created_at,
            COALESCE(
                NULLIF(TRIM(v.business_name), ''),
                NULLIF(TRIM(v.owner_name), ''),
                NULLIF(TRIM(v.full_name), ''),
                ''
            ) AS vendor_name,
            ao.order_id AS active_order_id,
            ao.status AS active_order_status,
            ao.delivery_address AS active_delivery_address,
            COALESCE(h.hotel_name, '') AS active_mess_name,
            COALESCE(h.latitude, 0.0) AS active_mess_lat,
            COALESCE(h.longitude, 0.0) AS active_mess_lng,
            COALESCE(c.full_name, '') AS active_customer_name,
            COALESCE(ca.latitude, 0.0) AS active_cust_lat,
            COALESCE(ca.longitude, 0.0) AS active_cust_lng
        FROM drivers d
        LEFT JOIN vendors v ON v.id = d.vendor_id
        LEFT JOIN orders ao ON ao.order_id = (
            SELECT o2.order_id
            FROM orders o2
            WHERE o2.driver_id = d.id
              AND o2.status IN ('assigned', 'accepted_by_driver', 'picked_up', 'arrived_at_customer')
            ORDER BY o2.order_id DESC
            LIMIT 1
        )
        LEFT JOIN hotels h ON ao.hotel_id = h.id
        LEFT JOIN customers c ON ao.customer_id = c.id
        LEFT JOIN customer_addresses ca ON ca.id = (
            SELECT ca2.id
            FROM customer_addresses ca2
            WHERE ca2.customer_id = ao.customer_id
            ORDER BY ca2.is_default DESC, ca2.id DESC
            LIMIT 1
        )
        $whereClause
        ORDER BY
            (ao.order_id IS NOT NULL) DESC,
            COALESCE(d.is_online, 0) DESC,
            (d.latitude IS NOT NULL AND d.latitude != 0) DESC,
            d.updated_at DESC,
            d.id DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $nowTs = time();
    $stats = [
        'total_drivers'       => 0,
        'online_drivers'      => 0,
        'on_delivery_drivers' => 0,
        'gps_active_drivers'  => 0,
        'offline_drivers'     => 0,
    ];

    $drivers = [];
    foreach ($rows as $row) {
        $driverId = (int)$row['id'];
        $lat = (float)$row['latitude'];
        $lng = (float)$row['longitude'];
        $updatedAt = $row['updated_at'] ?: $row['created_at'];
        $liveSource = 'mysql';

        // Prefer sub-minute live Redis coordinates when available.
        $redisLoc = RedisHelper::getDriverLocation($driverId);
        if (is_array($redisLoc) && isset($redisLoc['latitude'], $redisLoc['longitude'])) {
            $rLat = (float)$redisLoc['latitude'];
            $rLng = (float)$redisLoc['longitude'];
            if (abs($rLat) > 0.0001 || abs($rLng) > 0.0001) {
                $lat = $rLat;
                $lng = $rLng;
                if (!empty($redisLoc['updated_at'])) {
                    $updatedAt = (string)$redisLoc['updated_at'];
                }
                $liveSource = 'redis';
            }
        }

        $hasLocation = (abs($lat) > 0.0001 || abs($lng) > 0.0001);
        $isOnline = ((int)$row['is_online'] === 1);
        $hasActiveOrder = !empty($row['active_order_id']);

        $updatedTs = $updatedAt ? strtotime((string)$updatedAt) : false;
        $secondsAgo = $updatedTs ? max(0, $nowTs - $updatedTs) : null;

        $stats['total_drivers']++;
        if ($isOnline) {
            $stats['online_drivers']++;
        } else {
            $stats['offline_drivers']++;
        }
        if ($hasActiveOrder) {
            $stats['on_delivery_drivers']++;
        }
        if ($hasLocation) {
            $stats['gps_active_drivers']++;
        }

        if ($status === 'online' && !$isOnline) continue;
        if ($status === 'on_delivery' && !$hasActiveOrder) continue;
        if ($status === 'offline' && $isOnline) continue;

        $drivers[] = [
            'id'              => $driverId,
            'vendor_id'       => (int)($row['vendor_id'] ?? 0),
            'vendor_name'     => $row['vendor_name'],
            'full_name'       => $row['full_name'] ?? ('Driver #' . $driverId),
            'phone_number'    => $row['phone_number'] ?? '',
            'email'           => $row['email'] ?? '',
            'vehicle_number'  => $row['vehicle_number'] ?? '',
            'is_online'       => $isOnline,
            'account_status'  => $row['account_status'],
            'latitude'        => $lat,
            'longitude'       => $lng,
            'has_location'    => $hasLocation,
            'live_source'     => $liveSource,
            'country'         => $row['country'],
            'state'           => $row['state'],
            'district'        => $row['district'],
            'taluka'          => $row['taluka'],
            'updated_at'      => $updatedAt,
            'seconds_ago'     => $secondsAgo,
            'active_order'    => $hasActiveOrder ? [
                'order_id'         => (int)$row['active_order_id'],
                'status'           => $row['active_order_status'],
                'mess_name'        => $row['active_mess_name'],
                'mess_lat'         => (float)$row['active_mess_lat'],
                'mess_lng'         => (float)$row['active_mess_lng'],
                'customer_name'    => $row['active_customer_name'],
                'cust_lat'         => (float)$row['active_cust_lat'],
                'cust_lng'         => (float)$row['active_cust_lng'],
                'delivery_address' => $row['active_delivery_address'] ?? '',
            ] : null,
        ];
    }

    sendSuccess('Live driver locations retrieved.', [
        'stats'   => $stats,
        'drivers' => $drivers,
    ]);
} catch (Exception $e) {
    sendError('Database query error: ' . $e->getMessage(), 500);
}
