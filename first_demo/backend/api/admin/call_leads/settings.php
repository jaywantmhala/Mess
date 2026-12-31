<?php
/**
 * POST /api/admin/call-leads/settings
 *
 * Update Calling CRM automation settings (`auto_assign_round_robin`, `webhook_verify_token`). Admin only.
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
    $pdo = getDBConnection();
    requireCallingPanelAuth($pdo, ['admin']);
    $body = getJsonBody();

    $assignedFromQueue = 0;
    if (array_key_exists('max_pending_per_agent', $body)) {
        $cap = max(1, min(200, (int)$body['max_pending_per_agent']));
        setCallLeadSetting($pdo, 'max_pending_per_agent', (string)$cap);
    }

    if (array_key_exists('auto_assign_round_robin', $body)) {
        $enabled = !empty($body['auto_assign_round_robin']) ? '1' : '0';
        setCallLeadSetting($pdo, 'auto_assign_round_robin', $enabled);
    }

    if (getCallLeadSetting($pdo, 'auto_assign_round_robin', '0') === '1') {
        $assignedFromQueue = assignUnassignedPendingLeadsToOnlineAgents($pdo, 'Auto Round-Robin Queue');
    }

    if (isset($body['webhook_verify_token'])) {
        $tok = trim((string)$body['webhook_verify_token']);
        if ($tok !== '') {
            setCallLeadSetting($pdo, 'webhook_verify_token', $tok);
        }
    }

    if (array_key_exists('myoperator_default_agent_phone', $body)) {
        setCallLeadSetting($pdo, 'myoperator_default_agent_phone', trim((string)$body['myoperator_default_agent_phone']));
    }

    if (array_key_exists('myoperator_public_ivr_id', $body)) {
        setCallLeadSetting($pdo, 'myoperator_public_ivr_id', trim((string)$body['myoperator_public_ivr_id']));
    }

    sendSuccess('Calling CRM settings updated.', [
        'auto_assign_round_robin'         => getCallLeadSetting($pdo, 'auto_assign_round_robin', '0') === '1',
        'max_pending_per_agent'           => max(1, (int)getCallLeadSetting($pdo, 'max_pending_per_agent', '10')),
        'assigned_from_queue'             => $assignedFromQueue,
        'webhook_verify_token'            => getCallLeadSetting($pdo, 'webhook_verify_token', CLICK2API_WEBHOOK_VERIFY_TOKEN),
        'myoperator_default_agent_phone'  => getCallLeadSetting($pdo, 'myoperator_default_agent_phone', ''),
        'myoperator_public_ivr_id'        => getCallLeadSetting($pdo, 'myoperator_public_ivr_id', ''),
    ]);
} catch (Throwable $e) {
    sendError('Failed to update settings: ' . $e->getMessage(), 500);
}
