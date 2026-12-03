<?php
/**
 * POST /api/driver/status
 * Updates driver online/offline status after validating mandatory vehicle
 * odometer (meter) photo and driver selfie for both Online and Offline.
 *
 * Requires: Authorization: Bearer <JWT>
 * Accepts multipart/form-data:
 *   - is_online: 1 | 0
 *   - meter_photo: file (required when transitioning to Online or Offline)
 *   - selfie_photo: file (required when transitioning to Online or Offline)
 *   - odometer_reading: optional string
 *   - latitude, longitude: optional numbers
 */

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/jwt.php';
require_once __DIR__ . '/../../helpers/driver_duty_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { sendError('Method not allowed. Use POST.', 405); }

$token   = JWT::getBearerToken();
$payload = $token ? JWT::verify($token) : null;
if (!$payload || !isset($payload['sub']) || ($payload['role'] ?? '') !== 'driver') {
    sendError('Unauthorized. Please log in again.', 401);
}

$driverId = (int)$payload['sub'];

$rawBody = file_get_contents('php://input');
$jsonInput = $rawBody ? json_decode($rawBody, true) : null;
$input = is_array($jsonInput) ? array_merge($_POST, $jsonInput) : $_POST;

$isOnline = isset($input['is_online']) && ((string)$input['is_online'] === '1' || $input['is_online'] === true) ? 1 : 0;
$latitude = isset($input['latitude']) && is_numeric($input['latitude']) ? (float)$input['latitude'] : null;
$longitude = isset($input['longitude']) && is_numeric($input['longitude']) ? (float)$input['longitude'] : null;
$odometerReading = isset($input['odometer_reading']) ? trim((string)$input['odometer_reading']) : null;
if ($odometerReading === '') {
    $odometerReading = null;
}

try {
    $pdo = getDBConnection();
    ensureDriverDutySchema($pdo);

    $curStmt = $pdo->prepare("SELECT id, is_online FROM drivers WHERE id = :id LIMIT 1");
    $curStmt->execute([':id' => $driverId]);
    $driverRow = $curStmt->fetch(PDO::FETCH_ASSOC);
    if (!$driverRow) {
        sendError('Driver profile not found.', 404);
    }

    $currentOnline = (int)($driverRow['is_online'] ?? 0);
    $hasPhotos = isset($_FILES['meter_photo']) && isset($_FILES['selfie_photo']);
    $isStateChange = ($isOnline !== $currentOnline);

    // Require meter photo & selfie on every Online/Offline transition (or when toggling to Online).
    if ($isStateChange || ($isOnline === 1 && !$hasPhotos && $currentOnline === 0)) {
        if (!isset($_FILES['meter_photo']) || ($_FILES['meter_photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $actionWord = $isOnline === 1 ? 'going Online' : 'going Offline';
            sendError("Please capture and upload your vehicle meter photo before {$actionWord}.", 422);
        }
        if (!isset($_FILES['selfie_photo']) || ($_FILES['selfie_photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $actionWord = $isOnline === 1 ? 'going Online' : 'going Offline';
            sendError("Please capture and upload your selfie before {$actionWord}.", 422);
        }
    }

    $meterPhotoUrl = null;
    $selfiePhotoUrl = null;
    $dutyLogId = null;
    $actionType = $isOnline === 1 ? 'ONLINE' : 'OFFLINE';

    if ($isStateChange || $hasPhotos) {
        $meterPhotoUrl = saveDriverVerificationUpload('meter_photo', 'Vehicle meter photo', $driverId);
        $selfiePhotoUrl = saveDriverVerificationUpload('selfie_photo', 'Driver selfie photo', $driverId);
    }

    $hasValidCoords = ($latitude !== null && $longitude !== null && (abs($latitude) > 0.0001 || abs($longitude) > 0.0001));

    $pdo->beginTransaction();

    if ($meterPhotoUrl !== null && $selfiePhotoUrl !== null) {
        $logStmt = $pdo->prepare("
            INSERT INTO driver_duty_logs
                (driver_id, action_type, meter_photo_url, selfie_photo_url, odometer_reading, latitude, longitude)
            VALUES
                (:driver_id, :action_type, :meter_url, :selfie_url, :odometer_reading, :latitude, :longitude)
        ");
        $logStmt->execute([
            ':driver_id'        => $driverId,
            ':action_type'      => $actionType,
            ':meter_url'        => $meterPhotoUrl,
            ':selfie_url'       => $selfiePhotoUrl,
            ':odometer_reading' => $odometerReading,
            ':latitude'         => $hasValidCoords ? $latitude : null,
            ':longitude'        => $hasValidCoords ? $longitude : null,
        ]);
        $dutyLogId = (int)$pdo->lastInsertId();
    }

    $updateSql = "UPDATE drivers SET is_online = :is_online, updated_at = NOW()";
    $params = [
        ':is_online' => $isOnline,
        ':id'        => $driverId,
    ];

    if ($hasValidCoords) {
        $updateSql .= ", latitude = :latitude, longitude = :longitude";
        $params[':latitude'] = $latitude;
        $params[':longitude'] = $longitude;
    }

    if ($meterPhotoUrl !== null && $selfiePhotoUrl !== null) {
        $updateSql .= ", last_meter_photo_url = :meter_url, last_selfie_photo_url = :selfie_url, last_duty_action = :action_type, last_duty_at = NOW()";
        $params[':meter_url'] = $meterPhotoUrl;
        $params[':selfie_url'] = $selfiePhotoUrl;
        $params[':action_type'] = $actionType;
    }

    $updateSql .= " WHERE id = :id";
    $updStmt = $pdo->prepare($updateSql);
    $updStmt->execute($params);

    $pdo->commit();

    sendSuccess(
        $isOnline === 1 ? 'You are now Online.' : 'You are now Offline.',
        [
            'is_online'        => (bool)$isOnline,
            'latitude'         => $hasValidCoords ? $latitude : null,
            'longitude'        => $hasValidCoords ? $longitude : null,
            'duty_log_id'      => $dutyLogId,
            'action_type'      => $actionType,
            'meter_photo_url'  => $meterPhotoUrl,
            'selfie_photo_url' => $selfiePhotoUrl,
        ]
    );
} catch (Exception $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $code = (int)$e->getCode();
    $status = ($code >= 400 && $code < 600) ? $code : 500;
    sendError($e->getMessage(), $status);
}
