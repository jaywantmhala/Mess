<?php
/**
 * POST /api/admin/call-leads/sync-enquiries
 *
 * Imports existing website enquiries into Calling & WhatsApp Leads (Admin only).
 */

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../helpers/response.php';
require_once __DIR__ . '/../../../helpers/leads_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { sendError('Method not allowed. Use POST.', 405); }

try {
    $pdo = getDBConnection();
    requireCallingPanelAuth($pdo, ['admin']);

    $synced = syncWebsiteEnquiriesToCallLeads($pdo);
    sendSuccess("Synced {$synced} website enquiry lead(s) into Calling Inbox.", ['synced_count' => $synced]);
} catch (Throwable $e) {
    sendError('Failed to sync enquiries: ' . $e->getMessage(), 500);
}
