<?php
/**
 * POST /api/admin/call-leads/reply
 *
 * Sends a WhatsApp reply to a lead via Click2Api (`click2api_helper.php`)
 * and logs it in `call_lead_messages`.
 */

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../helpers/response.php';
require_once __DIR__ . '/../../../helpers/validation.php';
require_once __DIR__ . '/../../../helpers/leads_helper.php';
require_once __DIR__ . '/../../../helpers/click2api_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { sendError('Method not allowed. Use POST.', 405); }

try {
    $pdo  = getDBConnection();
    $auth = requireCallingPanelAuth($pdo, ['admin', 'call_agent']);
    $body = getJsonBody();

    $leadId = (int)($body['lead_id'] ?? $body['id'] ?? 0);
    $message = trim((string)($body['message'] ?? ''));
    if ($leadId <= 0 || $message === '') {
        sendError('lead_id and message are required.', 422);
    }

    $stmt = $pdo->prepare("SELECT * FROM call_leads WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $leadId]);
    $lead = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$lead) {
        sendError('Lead not found.', 404);
    }

    if ($auth['role'] === 'call_agent' && (int)$lead['assigned_agent_id'] !== (int)$auth['sub']) {
        sendError('Forbidden. You can only reply to leads assigned to you.', 403);
    }

    $sendResult = sendWhatsAppTextMessage((string)$lead['wa_phone'], $message);
    $waMsgId = $sendResult['response']['messages'][0]['id'] ?? null;
    $senderName = $auth['full_name'] ?? ($auth['role'] === 'call_agent' ? 'Call Agent' : 'Admin');

    $deliveryStatus = !empty($sendResult['success']) ? 'sent' : 'failed';
    appendCallLeadMessage($pdo, $leadId, [
        'direction'       => 'outbound',
        'wa_message_id'   => $waMsgId,
        'message_type'    => 'text',
        'message_text'    => $message,
        'sender_name'     => $senderName,
        'delivery_status' => $deliveryStatus,
        'raw_payload'     => json_encode($sendResult),
    ]);

    if (!empty($sendResult['success'])) {
        $pdo->prepare("
            UPDATE call_leads
            SET last_message = :msg,
                last_message_at = NOW(),
                unread_count = 0,
                status = CASE WHEN status IN ('New', 'Assigned') THEN 'Called' ELSE status END,
                updated_at = NOW()
            WHERE id = :id
        ")->execute([':msg' => $message, ':id' => $leadId]);

        $refilledCount = in_array($lead['status'], ['New', 'Assigned'], true)
            ? assignUnassignedPendingLeadsToOnlineAgents($pdo, 'Auto Refill Queue')
            : 0;

        sendSuccess('WhatsApp reply sent successfully.', [
            'wa_message_id'   => $waMsgId,
            'delivery_status' => 'sent',
            'refilled_count'  => $refilledCount,
        ]);
    } else {
        sendError('WhatsApp delivery failed: ' . ($sendResult['message'] ?? 'Unknown Click2Api error'), 502, [
            'delivery_status' => 'failed',
            'api_response'    => $sendResult['response'] ?? null,
        ]);
    }
} catch (Throwable $e) {
    sendError('Failed to send WhatsApp reply: ' . $e->getMessage(), 500);
}
