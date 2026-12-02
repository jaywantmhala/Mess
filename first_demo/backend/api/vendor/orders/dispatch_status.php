<?php
/**
 * GET /api/vendor/orders/dispatch-status?order_id=...
 * Checks live cascade dispatch status and auto-advances expired offers to the next nearest driver.
 * Requires: Authorization: Bearer <JWT> (Vendor role required)
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'GET')     { sendError('Method not allowed. Use GET.', 405); }

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../helpers/jwt.php';
require_once __DIR__ . '/../../../helpers/response.php';
require_once __DIR__ . '/../../../helpers/driver_dispatch_helper.php';

$token   = JWT::getBearerToken();
$payload = $token ? JWT::verify($token) : null;

if (!$payload || ($payload['role'] ?? '') !== 'vendor') {
    sendError('Unauthorized access. Vendor token required.', 401);
}

$vendorId = (int)$payload['sub'];
$orderId  = isset($_GET['order_id']) ? (int)$_GET['order_id'] : 0;

if ($orderId <= 0) {
    sendError('Required query param: order_id.', 400);
}

try {
    $pdo = getDBConnection();

    $chkStmt = $pdo->prepare("
        SELECT h.vendor_id
        FROM orders o
        JOIN hotels h ON o.hotel_id = h.id
        WHERE o.order_id = ?
        LIMIT 1
    ");
    $chkStmt->execute([$orderId]);
    $row = $chkStmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        sendError('Order not found.', 404);
    }
    if ((int)$row['vendor_id'] !== $vendorId) {
        sendError('Forbidden. You do not manage this order.', 403);
    }

    DriverDispatchHelper::advanceExpiredDispatches($pdo, $orderId);
    $snapshot = DriverDispatchHelper::buildSnapshot($pdo, $orderId);

    sendSuccess('Dispatch status retrieved.', $snapshot);
} catch (Throwable $e) {
    sendError('Database or system error: ' . $e->getMessage(), 500);
}
