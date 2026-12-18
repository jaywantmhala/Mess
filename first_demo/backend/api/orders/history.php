<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/jwt.php';
require_once __DIR__ . '/../../helpers/order_packaging_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'GET') { sendError('Method not allowed.', 405); }

$token = JWT::getBearerToken();
$payload = $token ? JWT::verify($token) : null;
if (!$payload || !isset($payload['sub'])) { sendError('Unauthorized.', 401); }
$customerId = (int) $payload['sub'];

$page  = max(1, (int) ($_GET['page']  ?? 1));
$limit = max(1, min(50, (int) ($_GET['limit'] ?? 10)));
$offset = ($page - 1) * $limit;

try {
    $pdo = getDBConnection();
    ensureOrderPackagingColumn($pdo);

    // Count total orders for this customer
    $countStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM orders WHERE customer_id = ?"
    );
    $countStmt->execute([$customerId]);
    $total = (int) $countStmt->fetchColumn();

    // Fetch paginated orders with hotel name and item count
    $stmt = $pdo->prepare(
        "SELECT
            o.order_id,
            h.hotel_name  AS hotel_name,
            o.status,
            COALESCE(o.meal_type, 'Lunch') AS meal_type,
            COALESCE(o.packaging_type, 'tiffin') AS packaging_type,
            o.grand_total,
            o.wallet_deducted,
            o.tiffin_charge,
            o.created_at,
            o.tiffin_received_to_hotel,
            COUNT(oi.order_item_id) AS item_count
         FROM orders o
         JOIN hotels      h  ON h.id  = o.hotel_id
         LEFT JOIN order_items oi ON oi.order_id = o.order_id
         WHERE o.customer_id = :customer_id
         GROUP BY
            o.order_id, h.hotel_name, o.status, o.meal_type, o.packaging_type,
            o.grand_total, o.wallet_deducted, o.tiffin_charge, o.created_at, o.tiffin_received_to_hotel
         ORDER BY o.created_at DESC
         LIMIT :limit OFFSET :offset"
    );
    $stmt->bindValue(':customer_id', $customerId, PDO::PARAM_INT);
    $stmt->bindValue(':limit',       $limit,      PDO::PARAM_INT);
    $stmt->bindValue(':offset',      $offset,     PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $orders = array_map(function ($row) {
        return [
            'order_id'                  => (int)    $row['order_id'],
            'hotel_name'                =>          $row['hotel_name'],
            'status'                    =>          $row['status'],
            'meal_type'                 =>          $row['meal_type'] ?? 'Lunch',
            'packaging_type'            =>          normalizePackagingType($row['packaging_type'] ?? 'tiffin'),
            'grand_total'               => number_format((float) $row['grand_total'],     2, '.', ''),
            'wallet_deducted'           => number_format((float) $row['wallet_deducted'], 2, '.', ''),
            'tiffin_charge'             => number_format((float) ($row['tiffin_charge'] ?? 50.00), 2, '.', ''),
            'item_count'                => (int)    $row['item_count'],
            'created_at'                =>          $row['created_at'],
            'tiffin_received_to_hotel'  =>          $row['tiffin_received_to_hotel'],
        ];
    }, $rows);

    sendSuccess('Order history fetched successfully.', [
        'orders' => $orders,
        'page'   => $page,
        'limit'  => $limit,
        'total'  => $total,
    ]);

} catch (PDOException $e) {
    sendError('Database error: ' . $e->getMessage(), 500);
}
