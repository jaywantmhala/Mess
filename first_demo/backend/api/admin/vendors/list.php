<?php
/**
 * GET /api/admin/vendors
 *
 * Retrieves paginated list of vendors for admin panel with optional location filters.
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
ensureVendorLocationColumns($pdo);

$queryParts = buildAdminVendorQueryParts($filters);
$whereClause = $queryParts['whereClause'];
$params      = $queryParts['params'];

try {
    // Get total count
    $countSql = "SELECT COUNT(DISTINCT v.id) FROM vendors v LEFT JOIN hotels h ON h.vendor_id = v.id $whereClause";
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($params);
    $totalRecords = (int) $countStmt->fetchColumn();
    $totalPages   = $totalRecords > 0 ? ceil($totalRecords / $limit) : 1;

    // Get paginated results with hotel count and associated driver count, showing online vendors first
    $sql = "
        SELECT v.id, v.full_name, v.email, COALESCE(v.phone, '') AS phone, v.is_active,
               COALESCE(v.is_online, 0) AS is_online,
               MAX(COALESCE(NULLIF(TRIM(v.country), ''), 'India')) AS country,
               MAX(COALESCE(NULLIF(TRIM(v.state), ''), '')) AS state,
               MAX(COALESCE(NULLIF(TRIM(v.district), ''), NULLIF(TRIM(h.city), ''), '')) AS district,
               MAX(COALESCE(NULLIF(TRIM(v.taluka), ''), NULLIF(TRIM(h.taluka), ''), '')) AS taluka,
               MAX(COALESCE(NULLIF(TRIM(v.region), ''), NULLIF(TRIM(h.region), ''), '')) AS region,
               MAX(COALESCE(NULLIF(TRIM(v.area), ''), NULLIF(TRIM(h.area), ''), '')) AS area,
               v.bank_name, v.account_holder_name, v.account_number, v.ifsc_code, v.created_at, v.updated_at,
               COUNT(DISTINCT h.id) AS hotel_count,
               COUNT(DISTINCT d.id) AS driver_count
        FROM vendors v
        LEFT JOIN hotels h ON h.vendor_id = v.id
        LEFT JOIN drivers d ON d.vendor_id = v.id
        $whereClause
        GROUP BY v.id
        ORDER BY " . ($sort === 'oldest' ? 'v.created_at ASC, v.id ASC' : ($sort === 'online' ? 'COALESCE(v.is_online, 0) DESC, v.created_at DESC, v.id DESC' : 'v.created_at DESC, v.id DESC')) . "
        LIMIT :limit OFFSET :offset
    ";
    
    $stmt = $pdo->prepare($sql);
    
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val);
    }
    
    $stmt->execute();
    $vendors = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Format fields & fetch hotels/revenue per vendor
    foreach ($vendors as &$vendor) {
        $vendor['id'] = (int) $vendor['id'];
        $vendor['is_active'] = (bool) $vendor['is_active'];
        $vendor['is_online'] = (bool) $vendor['is_online'];
        $vendor['hotel_count'] = (int) $vendor['hotel_count'];
        $vendor['driver_count'] = (int) $vendor['driver_count'];

        // Bank details sub-object
        $vendor['bank_details'] = [
            'bank_name' => $vendor['bank_name'] ?? '',
            'account_holder_name' => $vendor['account_holder_name'] ?? '',
            'account_number' => $vendor['account_number'] ?? '',
            'ifsc_code' => $vendor['ifsc_code'] ?? '',
        ];

        // Fetch registered hotels for this vendor
        $hotelStmt = $pdo->prepare("SELECT id, hotel_name, hotel_address, owner_name, mobile_number, email, pan_number, pan_photo_url, aadhar_number, aadhar_photo_url, fssai_number, fssai_photo_url, shop_act_number, shop_act_photo_url, udyam_aadhar_number, udyam_aadhar_photo_url, photo_url FROM hotels WHERE vendor_id = :vendor_id");
        $hotelStmt->execute([':vendor_id' => $vendor['id']]);
        $vendor['hotels'] = $hotelStmt->fetchAll(PDO::FETCH_ASSOC);

        // Calculate Daily and Weekly Revenue for this vendor
        $todayStr = date('Y-m-d');
        $weekAgoStr = date('Y-m-d', strtotime('-7 days'));

        $revStmt = $pdo->prepare("
            SELECT 
                COALESCE(SUM(CASE WHEN DATE(o.created_at) = :today THEN o.grand_total ELSE 0 END), 0.00) AS daily_revenue,
                COALESCE(SUM(CASE WHEN DATE(o.created_at) >= :week_ago THEN o.grand_total ELSE 0 END), 0.00) AS weekly_revenue
            FROM orders o
            JOIN hotels h ON h.id = o.hotel_id
            WHERE h.vendor_id = :vendor_id AND o.status != 'cancelled'
        ");
        $revStmt->execute([
            ':today' => $todayStr,
            ':week_ago' => $weekAgoStr,
            ':vendor_id' => $vendor['id']
        ]);
        $rev = $revStmt->fetch(PDO::FETCH_ASSOC);

        $vendor['daily_revenue'] = number_format((float)($rev['daily_revenue'] ?? 0), 2, '.', '');
        $vendor['weekly_revenue'] = number_format((float)($rev['weekly_revenue'] ?? 0), 2, '.', '');
    }

    sendSuccess('Vendors fetched successfully.', [
        'vendors' => $vendors,
        'pagination' => [
            'total_records' => $totalRecords,
            'total_pages'   => $totalPages,
            'current_page'  => $page,
            'per_page'      => $limit
        ]
    ]);

} catch (PDOException $e) {
    sendError('Database error fetching vendors: ' . $e->getMessage(), 500);
}
