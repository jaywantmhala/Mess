<?php
/**
 * POST /api/driver/orders/respond
 * Allows a driver to accept, reject, or report timeout on a dispatch request.
 * On reject/timeout, immediately escalates the order to the next nearest driver.
 * Requires: Authorization: Bearer <JWT> (Driver role required)
 * Body: { order_id, action: 'accept'|'reject'|'timeout' }
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { sendError('Method not allowed. Use POST.', 405); }

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../helpers/jwt.php';
require_once __DIR__ . '/../../../helpers/response.php';
require_once __DIR__ . '/../../../helpers/driver_dispatch_helper.php';

$token   = JWT::getBearerToken();
$payload = $token ? JWT::verify($token) : null;

if (!$payload || ($payload['role'] ?? '') !== 'driver') {
    sendError('Unauthorized access. Driver token required.', 401);
}

$driverId = (int)$payload['sub'];
$input    = json_decode(file_get_contents('php://input'), true);
$orderId  = isset($input['order_id']) ? (int)$input['order_id'] : 0;
$action   = isset($input['action']) ? trim($input['action']) : '';

if ($orderId <= 0 || empty($action)) {
    sendError('Required fields: order_id and action (accept, reject, timeout).', 400);
}

try {
    $pdo = getDBConnection();
    $res = DriverDispatchHelper::respondToRequest($pdo, $orderId, $driverId, $action);

    if (empty($res['ok'])) {
        sendError($res['message'] ?? 'Unable to respond to request.', (int)($res['code'] ?? 400));
    }

    sendSuccess($res['message'] ?? 'Updated.', $res['data'] ?? []);
} catch (Throwable $e) {
    sendError('Database or system error: ' . $e->getMessage(), 500);
}
