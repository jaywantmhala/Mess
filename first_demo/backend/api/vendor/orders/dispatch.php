<?php
/**
 * POST /api/vendor/orders/dispatch
 * Starts (or restarts) nearest-driver cascade dispatch for a vendor's order.
 * Requires: Authorization: Bearer <JWT> (Vendor role required)
 * Body: { order_id, force_restart?: bool }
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

if (!$payload || ($payload['role'] ?? '') !== 'vendor') {
    sendError('Unauthorized access. Vendor token required.', 401);
}

$vendorId     = (int)$payload['sub'];
$input        = json_decode(file_get_contents('php://input'), true);
$orderId      = isset($input['order_id']) ? (int)$input['order_id'] : 0;
$forceRestart = !empty($input['force_restart']);

if ($orderId <= 0) {
    sendError('Required field: order_id.', 400);
}

try {
    $pdo = getDBConnection();
    $res = DriverDispatchHelper::startDispatch($pdo, $orderId, $vendorId, $forceRestart);

    if (empty($res['ok'])) {
        sendError($res['message'] ?? 'Failed to start dispatch.', (int)($res['code'] ?? 400));
    }

    $snapshot = $res['snapshot'] ?? [];
    $msg = ($snapshot['dispatch_status'] ?? '') === 'exhausted'
        ? 'No online drivers available right now.'
        : 'Nearest driver dispatch started.';

    sendSuccess($msg, $snapshot);
} catch (Throwable $e) {
    sendError('Database or system error: ' . $e->getMessage(), 500);
}
