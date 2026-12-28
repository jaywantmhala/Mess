<?php
/**
 * POST /api/admin/call-leads/delete
 *
 * Delete a lead and its message timeline (Admin only).
 */

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../helpers/response.php';
require_once __DIR__ . '/../../../helpers/validation.php';
require_once __DIR__ . '/../../../helpers/leads_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { sendError('Method not allowed. Use POST.', 405); }

try {
    $pdo  = getDBConnection();
    requireCallingPanelAuth($pdo, ['admin']);
    $body = getJsonBody();

    $leadId = (int)($body['id'] ?? $body['lead_id'] ?? 0);
    if ($leadId <= 0) {
        sendError('Valid lead id is required.', 422);
    }

    $pdo->prepare("DELETE FROM call_lead_messages WHERE lead_id = :lid")->execute([':lid' => $leadId]);
    $del = $pdo->prepare("DELETE FROM call_leads WHERE id = :id");
    $del->execute([':id' => $leadId]);

    if ($del->rowCount() === 0) {
        sendError('Lead not found.', 404);
    }

    sendSuccess("Lead #{$leadId} deleted successfully.");
} catch (Throwable $e) {
    sendError('Failed to delete lead: ' . $e->getMessage(), 500);
}
