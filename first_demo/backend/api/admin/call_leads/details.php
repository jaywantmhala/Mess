<?php
/**
 * GET /api/admin/call-leads/details?id=<lead_id>
 *
 * Returns lead details + full WhatsApp/call activity timeline and resets unread_count.
 */

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../helpers/response.php';
require_once __DIR__ . '/../../../helpers/leads_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'GET')     { sendError('Method not allowed. Use GET.', 405); }

try {
    $pdo  = getDBConnection();
    $auth = requireCallingPanelAuth($pdo, ['admin', 'call_agent']);

    $leadId = (int)($_GET['id'] ?? 0);
    if ($leadId <= 0) {
        sendError('Valid lead id is required.', 422);
    }

    $stmt = $pdo->prepare("
        SELECT cl.*, ca.full_name AS assigned_agent_name, ca.email AS assigned_agent_email, ca.phone AS assigned_agent_phone
        FROM call_leads cl
        LEFT JOIN call_agents ca ON ca.id = cl.assigned_agent_id
        WHERE cl.id = :id
        LIMIT 1
    ");
    $stmt->execute([':id' => $leadId]);
    $lead = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$lead) {
        sendError('Lead not found.', 404);
    }

    $lead = enrichCallLeadsWithUserMatch($pdo, [$lead])[0];

    if ($auth['role'] === 'call_agent' && (int)$lead['assigned_agent_id'] !== (int)$auth['sub']) {
        sendError('Forbidden. This lead is not assigned to you.', 403);
    }

    if ((int)($lead['unread_count'] ?? 0) > 0) {
        $pdo->prepare("UPDATE call_leads SET unread_count = 0 WHERE id = :id")->execute([':id' => $leadId]);
        $lead['unread_count'] = 0;
    }

    $mStmt = $pdo->prepare("
        SELECT id, lead_id, direction, wa_message_id, message_type, message_text,
               sender_name, delivery_status, created_at
        FROM call_lead_messages
        WHERE lead_id = :lid
        ORDER BY id ASC
        LIMIT 200
    ");
    $mStmt->execute([':lid' => $leadId]);
    $messages = $mStmt->fetchAll(PDO::FETCH_ASSOC);

    sendSuccess('Lead details fetched.', [
        'lead'     => $lead,
        'messages' => $messages,
    ]);
} catch (Throwable $e) {
    sendError('Failed to fetch lead details: ' . $e->getMessage(), 500);
}
