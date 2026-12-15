<?php
/**
 * GET /api/admin/drivers/work-history?id=X
 *
 * Returns a delivery driver's chronological duty / work history entries:
 * vehicle meter photos, driver selfies, odometer readings, GPS coordinates,
 * sequence numbers, shift duration, and odometer delta per shift.
 *
 * Requires: Authorization: Bearer <JWT> (role: admin)
 */

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../helpers/response.php';
require_once __DIR__ . '/../../../helpers/jwt.php';
require_once __DIR__ . '/../../../helpers/driver_duty_helper.php';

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

$driverId = isset($_GET['id']) ? (int)$_GET['id'] : (isset($_GET['driver_id']) ? (int)$_GET['driver_id'] : 0);
if ($driverId <= 0) {
    sendError('Invalid driver ID.', 400);
}

$actionFilter = strtoupper(trim($_GET['action'] ?? 'ALL'));
if (!in_array($actionFilter, ['ALL', 'ONLINE', 'OFFLINE'], true)) {
    $actionFilter = 'ALL';
}

$dateFilter = trim($_GET['date'] ?? '');
if ($dateFilter !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFilter)) {
    $dateFilter = '';
}

$sortOrder = strtolower(trim($_GET['order'] ?? 'asc'));
if (!in_array($sortOrder, ['asc', 'desc'], true)) {
    $sortOrder = 'asc';
}

function parseOdometerNumeric($raw): ?float
{
    if ($raw === null) {
        return null;
    }
    $clean = preg_replace('/[^0-9.]/', '', (string)$raw);
    if ($clean === '' || !is_numeric($clean)) {
        return null;
    }
    return (float)$clean;
}

$pdo = getDBConnection();

try {
    ensureDriverDutySchema($pdo);

    $driverStmt = $pdo->prepare("
        SELECT d.id, d.vendor_id, d.full_name, d.email,
               COALESCE(d.phone_number, '') AS phone_number,
               COALESCE(d.vehicle_number, '') AS vehicle_number,
               COALESCE(d.is_online, 0) AS is_online,
               COALESCE(d.status, 'active') AS status,
               d.last_meter_photo_url, d.last_selfie_photo_url,
               d.last_duty_action, d.last_duty_at,
               d.created_at,
               COALESCE(v.business_name, v.full_name, '') AS vendor_name
        FROM drivers d
        LEFT JOIN vendors v ON v.id = d.vendor_id
        WHERE d.id = :id
        LIMIT 1
    ");
    $driverStmt->execute([':id' => $driverId]);
    $driver = $driverStmt->fetch(PDO::FETCH_ASSOC);

    if (!$driver) {
        sendError('Driver profile not found.', 404);
    }

    $driver['id'] = (int)$driver['id'];
    $driver['is_online'] = (bool)$driver['is_online'];

    // Fetch all duty logs chronologically so sequence numbers & shift deltas stay consistent
    $logsStmt = $pdo->prepare("
        SELECT id, driver_id, action_type, meter_photo_url, selfie_photo_url,
               odometer_reading, latitude, longitude, created_at
        FROM driver_duty_logs
        WHERE driver_id = :driver_id
        ORDER BY created_at ASC, id ASC
    ");
    $logsStmt->execute([':driver_id' => $driverId]);
    $rawLogs = $logsStmt->fetchAll(PDO::FETCH_ASSOC);

    $sequence = 0;
    $onlineCount = 0;
    $offlineCount = 0;
    $completedShifts = 0;
    $totalDistanceKm = 0.0;
    $lastOnlineEntry = null;

    $enrichedLogs = [];
    foreach ($rawLogs as $row) {
        $sequence++;
        $actionType = strtoupper((string)($row['action_type'] ?? ''));
        $readingNum = parseOdometerNumeric($row['odometer_reading'] ?? null);
        $createdTs = !empty($row['created_at']) ? strtotime($row['created_at']) : false;

        $shiftDurationSec = null;
        $distanceKm = null;

        if ($actionType === 'ONLINE') {
            $onlineCount++;
            $lastOnlineEntry = [
                'created_ts'  => $createdTs,
                'reading_num' => $readingNum,
            ];
        } elseif ($actionType === 'OFFLINE') {
            $offlineCount++;
            if ($lastOnlineEntry !== null) {
                $completedShifts++;
                if ($createdTs !== false && $lastOnlineEntry['created_ts'] !== false && $createdTs >= $lastOnlineEntry['created_ts']) {
                    $shiftDurationSec = $createdTs - $lastOnlineEntry['created_ts'];
                }
                if ($readingNum !== null && $lastOnlineEntry['reading_num'] !== null && $readingNum >= $lastOnlineEntry['reading_num']) {
                    $distanceKm = round($readingNum - $lastOnlineEntry['reading_num'], 2);
                    $totalDistanceKm += $distanceKm;
                }
                $lastOnlineEntry = null;
            }
        }

        $entryDate = !empty($row['created_at']) ? substr((string)$row['created_at'], 0, 10) : '';

        if ($actionFilter !== 'ALL' && $actionType !== $actionFilter) {
            continue;
        }
        if ($dateFilter !== '' && $entryDate !== $dateFilter) {
            continue;
        }

        $enrichedLogs[] = [
            'id'                     => (int)$row['id'],
            'sequence_no'            => $sequence,
            'driver_id'              => (int)$row['driver_id'],
            'action_type'            => $actionType,
            'meter_photo_url'        => $row['meter_photo_url'] ?? '',
            'selfie_photo_url'       => $row['selfie_photo_url'] ?? '',
            'odometer_reading'       => $row['odometer_reading'] !== null ? (string)$row['odometer_reading'] : null,
            'odometer_numeric'       => $readingNum,
            'distance_km'            => $distanceKm,
            'shift_duration_seconds' => $shiftDurationSec,
            'latitude'               => $row['latitude'] !== null ? (float)$row['latitude'] : null,
            'longitude'              => $row['longitude'] !== null ? (float)$row['longitude'] : null,
            'created_at'             => $row['created_at'],
        ];
    }

    if ($sortOrder === 'desc') {
        $enrichedLogs = array_reverse($enrichedLogs);
    }

    sendSuccess('Driver work history retrieved successfully.', [
        'driver' => $driver,
        'stats'  => [
            'total_entries'     => $sequence,
            'filtered_entries'  => count($enrichedLogs),
            'online_count'      => $onlineCount,
            'offline_count'     => $offlineCount,
            'completed_shifts'  => $completedShifts,
            'total_distance_km' => round($totalDistanceKm, 2),
        ],
        'entries' => $enrichedLogs,
    ]);
} catch (PDOException $e) {
    sendError('Database error: ' . $e->getMessage(), 500);
}
