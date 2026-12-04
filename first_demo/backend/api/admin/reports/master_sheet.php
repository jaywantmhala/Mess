<?php
/**
 * GET /api/admin/reports/master-sheet
 * Returns full platform datasets for Admin Dashboard Master Excel export.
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
    $datasets = fetchMasterSheetDatasets($pdo);
    sendSuccess('Master sheet data exported successfully.', $datasets);
} catch (Throwable $e) {
    sendError('Failed to generate master sheet: ' . $e->getMessage(), 500);
}
