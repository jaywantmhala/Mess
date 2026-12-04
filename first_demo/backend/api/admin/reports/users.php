<?php
/**
 * GET /api/admin/reports/users
 * Returns all customers matching active UI filters for Excel report download.
 */

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../helpers/response.php';
require_once __DIR__ . '/../../../helpers/jwt.php';
require_once __DIR__ . '/../../../helpers/admin_report_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'GET')     { sendError('Method not allowed. Use GET.', 405); }

requireAdminTokenPayload();

try {
    $pdo = getDBConnection();
    $filters = readAdminListFilters($_GET);
    $users = fetchUserReportRows($pdo, $filters);

    sendSuccess('Filtered customer report generated successfully.', [
        'generated_at'    => date('Y-m-d H:i:s'),
        'total_records'   => count($users),
        'applied_filters' => $filters,
        'users'           => $users,
    ]);
} catch (Throwable $e) {
    sendError('Failed to generate customer report: ' . $e->getMessage(), 500);
}
