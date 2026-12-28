<?php
/**
 * POST /api/admin/call-leads/create
 *
 * Create a manual lead OR trigger a simulated WhatsApp webhook test lead (Admin only).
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
    $auth = requireCallingPanelAuth($pdo, ['admin']);
    $body = getJsonBody();

    $phone = trim((string)($body['phone'] ?? ''));
    if ($phone === '') {
        sendError('Phone number is required.', 422);
    }

    $isTest = !empty($body['is_test_webhook']);
    $result = upsertCallLead($pdo, [
        'source'            => $isTest ? 'whatsapp' : trim((string)($body['source'] ?? 'manual')),
        'customer_name'     => trim((string)($body['customer_name'] ?? '')),
        'phone'             => $phone,
        'city_area'         => trim((string)($body['city_area'] ?? '')),
        'message_text'      => trim((string)($body['message_text'] ?? ($isTest ? 'Test WhatsApp lead enquiry' : ''))),
        'message_type'      => $isTest ? 'text' : 'manual',
        'notes'             => trim((string)($body['notes'] ?? '')),
        'priority'          => trim((string)($body['priority'] ?? 'Normal')),
        'assigned_agent_id' => !empty($body['assigned_agent_id']) ? (int)$body['assigned_agent_id'] : null,
        'increment_unread'  => $isTest,
    ]);

    sendSuccess('Lead saved successfully.', $result, 201);
} catch (Throwable $e) {
    sendError('Failed to create lead: ' . $e->getMessage(), 500);
}
