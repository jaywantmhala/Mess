<?php
/**
 * GET /api/admin/users
 *
 * Retrieves paginated list of customers for admin panel with optional location filters.
 * Requires: Authorization: Bearer <JWT>
 */

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../helpers/response.php';
require_once __DIR__ . '/../../../helpers/jwt.php';
require_once __DIR__ . '/../../../helpers/admin_report_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendError('Method not allowed. Use GET.', 405);
}

$token = JWT::getBearerToken();
$payload = $token ? JWT::verify($token) : null;

if (!$payload || !isset($payload['sub']) || ($payload['role'] ?? '') !== 'admin') {
    sendError('Unauthorized. Admin access required.', 401);
}

$filters = readAdminListFilters($_GET);
$sort    = $filters['sort'];
$page    = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit   = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;

if ($page < 1) $page = 1;
if ($limit < 1 || $limit > 100) $limit = 10;
$offset = ($page - 1) * $limit;

$pdo = getDBConnection();
ensureCustomerLocationColumns($pdo);
ensureCustomerAddressLocationColumns($pdo);
ensureCustomerSearchIndexes($pdo);

$queryParts  = buildAdminUserQueryParts($filters);
$whereClause = $queryParts['whereClause'];
$params      = $queryParts['params'];

try {
    // Get total count and online count
    $countSql = "
        SELECT COUNT(DISTINCT c.id) AS total_count,
               COUNT(DISTINCT CASE WHEN c.is_online = 1 AND c.last_seen_at IS NOT NULL AND c.last_seen_at >= (NOW() - INTERVAL 5 MINUTE) THEN c.id END) AS online_count
        FROM customers c
        LEFT JOIN customer_addresses ca ON ca.customer_id = c.id
        $whereClause
    ";
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($params);
    $countRow = $countStmt->fetch(PDO::FETCH_ASSOC) ?: ['total_count' => 0, 'online_count' => 0];
    $totalRecords  = (int) ($countRow['total_count'] ?? 0);
    $onlineRecords = (int) ($countRow['online_count'] ?? 0);
    $totalPages    = $totalRecords > 0 ? ceil($totalRecords / $limit) : 1;

    // Get paginated results with wallet balance and order count, showing online users FIRST at the top
    $sql = "
        SELECT c.id, c.full_name, c.email, c.password, COALESCE(c.phone_number, '') AS phone_number, COALESCE(c.phone_number, '') AS phone,
               MAX(COALESCE(NULLIF(TRIM(ca.country), ''), NULLIF(TRIM(c.country), ''), 'India')) AS country,
               MAX(COALESCE(NULLIF(TRIM(ca.state), ''), NULLIF(TRIM(c.state), ''))) AS state,
               MAX(COALESCE(NULLIF(TRIM(ca.district), ''), NULLIF(TRIM(ca.city), ''), NULLIF(TRIM(c.district), ''))) AS district,
               MAX(COALESCE(NULLIF(TRIM(ca.taluka), ''), NULLIF(TRIM(c.taluka), ''))) AS taluka,
               MAX(COALESCE(NULLIF(TRIM(ca.area), ''), '')) AS area,
               MAX(COALESCE(NULLIF(TRIM(ca.full_address), ''), '')) AS full_address,
               c.is_active, c.email_verified, c.profile_picture, c.created_at, c.updated_at,
               c.last_login_at, c.last_seen_at,
               (CASE WHEN c.is_online = 1 AND c.last_seen_at IS NOT NULL AND c.last_seen_at >= (NOW() - INTERVAL 5 MINUTE) THEN 1 ELSE 0 END) AS is_online,
               COALESCE(MAX(w.balance), 0.00) AS wallet_balance,
               COUNT(DISTINCT o.order_id) AS order_count
        FROM customers c
        LEFT JOIN customer_addresses ca ON ca.customer_id = c.id
        LEFT JOIN wallets w ON w.customer_id = c.id
        LEFT JOIN orders o ON o.customer_id = c.id
        $whereClause
        GROUP BY c.id
        ORDER BY " . ($sort === 'oldest' ? 'c.created_at ASC, c.id ASC' : ($sort === 'online' ? 'is_online DESC, c.last_seen_at DESC, c.created_at DESC' : 'c.created_at DESC, c.id DESC')) . "
        LIMIT :limit OFFSET :offset
    ";
    
    $stmt = $pdo->prepare($sql);
    
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val);
    }
    
    $stmt->execute();
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Format fields
    foreach ($users as &$user) {
        $user['id'] = (int) $user['id'];
        $user['is_active'] = (bool) $user['is_active'];
        $user['is_online'] = (bool) $user['is_online'];
        $user['email_verified'] = (bool) $user['email_verified'];
        $user['wallet_balance'] = number_format((float)$user['wallet_balance'], 2, '.', '');
        $user['order_count'] = (int) $user['order_count'];
    }

    sendSuccess('Customers fetched successfully.', [
        'users' => $users,
        'online_count' => $onlineRecords,
        'pagination' => [
            'total_records'  => $totalRecords,
            'online_records' => $onlineRecords,
            'total_pages'    => $totalPages,
            'current_page'   => $page,
            'per_page'       => $limit
        ]
    ]);

} catch (PDOException $e) {
    sendError('Database error fetching customers: ' . $e->getMessage(), 500);
}
