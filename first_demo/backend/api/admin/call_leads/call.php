<?php
/**
 * POST /api/admin/call-leads/call
 *
 * Initiates a MyOperator Click-to-Call (OBD) bridge call between the Agent's
 * phone number (`number`) and the Lead's phone number (`number_2`).
 */

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../config/myoperator.php';
require_once __DIR__ . '/../../../helpers/response.php';
require_once __DIR__ . '/../../../helpers/validation.php';
require_once __DIR__ . '/../../../helpers/leads_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { sendError('Method not allowed. Use POST.', 405); }

function formatE164India(string $phone): string {
    $digits = preg_replace('/[^0-9]/', '', $phone);
    $digits = ltrim($digits, '0');
    if (strlen($digits) === 10) {
        return '+91' . $digits;
    }
    if (strlen($digits) === 12 && strpos($digits, '91') === 0) {
        return '+' . $digits;
    }
    return '+' . $digits;
}

try {
    $pdo  = getDBConnection();
    $auth = requireCallingPanelAuth($pdo, ['admin', 'call_agent']);
    $body = getJsonBody();

    $leadId = (int)($body['lead_id'] ?? $body['id'] ?? 0);
    if ($leadId <= 0) {
        sendError('Valid lead_id is required.', 422);
    }

    $stmt = $pdo->prepare("
        SELECT cl.*, ca.phone AS assigned_agent_phone, ca.full_name AS assigned_agent_name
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

    if ($auth['role'] === 'call_agent' && (int)$lead['assigned_agent_id'] !== (int)$auth['sub']) {
        sendError('Forbidden. You can only call leads assigned to you.', 403);
    }

    // Resolve agent phone number
    $agentPhone = trim((string)($body['agent_phone'] ?? ''));
    if ($agentPhone === '' && $auth['role'] === 'call_agent') {
        $agentPhone = trim((string)($auth['agent_profile']['phone'] ?? ''));
    }
    if ($agentPhone === '') {
        $agentPhone = trim((string)($lead['assigned_agent_phone'] ?? ''));
    }
    if ($agentPhone === '') {
        $agentPhone = trim(getCallLeadSetting($pdo, 'myoperator_default_agent_phone', ''));
    }

    $agentDigits = preg_replace('/[^0-9]/', '', $agentPhone);
    if (strlen($agentDigits) < 10) {
        sendError('Agent mobile number is required to bridge the call. Please enter your 10-digit phone number.', 422, [
            'needs_agent_phone' => true,
        ]);
    }

    // Save agent phone if requested or if agent had none
    if (!empty($body['save_agent_phone'])) {
        if ($auth['role'] === 'call_agent') {
            $pdo->prepare("UPDATE call_agents SET phone = :p WHERE id = :id")
                ->execute([':p' => $agentPhone, ':id' => (int)$auth['sub']]);
        } else {
            setCallLeadSetting($pdo, 'myoperator_default_agent_phone', $agentPhone);
        }
    }

    $customerRaw = (string)($lead['wa_phone'] ?: $lead['phone']);
    if (strlen(preg_replace('/[^0-9]/', '', $customerRaw)) < 8) {
        sendError('Lead phone number is invalid.', 422);
    }

    $e164Agent    = formatE164India($agentPhone);
    $e164Customer = formatE164India($customerRaw);
    $publicIvrId  = trim(getCallLeadSetting($pdo, 'myoperator_public_ivr_id', ''));

    $payload = [
        'company_id'   => MYOPERATOR_COMPANY_ID,
        'secret_token' => MYOPERATOR_SECRET_TOKEN,
        'type'         => '1',
        'number'       => $e164Agent,
        'number_2'     => $e164Customer,
    ];
    if ($publicIvrId !== '') {
        $payload['public_ivr_id'] = $publicIvrId;
    }

    $ch = curl_init(MYOPERATOR_OBD_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => [
            'x-api-key: ' . MYOPERATOR_X_API_KEY,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload),
    ]);
    $rawResp  = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    if (PHP_VERSION_ID < 80000) {
        @curl_close($ch);
    }

    if ($curlErr) {
        sendError('MyOperator connection failed: ' . $curlErr, 502);
    }

    $decoded = json_decode((string)$rawResp, true);
    $isSuccess = ($httpCode >= 200 && $httpCode < 300)
        && (
            (isset($decoded['status']) && in_array(strtolower((string)$decoded['status']), ['success', 'ok', '1', 'true'], true))
            || (!isset($decoded['error']) && empty($decoded['errors']) && (!isset($decoded['code']) || (int)$decoded['code'] === 200))
        );

    $actorName = $auth['full_name'] ?? ($auth['role'] === 'call_agent' ? 'Call Agent' : 'Admin');

    if ($isSuccess) {
        appendCallLeadMessage($pdo, $leadId, [
            'direction'       => 'system',
            'message_type'    => 'cloud_call',
            'message_text'    => "MyOperator Click-to-Call initiated ({$e164Agent} → {$e164Customer}) by {$actorName}",
            'sender_name'     => $actorName,
            'delivery_status' => 'initiated',
            'raw_payload'     => is_string($rawResp) ? $rawResp : null,
        ]);

        if (in_array($lead['status'], ['New', 'Assigned'], true)) {
            $pdo->prepare("UPDATE call_leads SET status = 'Called', updated_at = NOW() WHERE id = :id")
                ->execute([':id' => $leadId]);
            assignUnassignedPendingLeadsToOnlineAgents($pdo, 'Auto Refill Queue');
        }

        sendSuccess("Calling your phone ({$e164Agent}) first — once you pick up, it will connect to {$e164Customer}!", [
            'myoperator_response' => $decoded ?? $rawResp,
            'agent_phone'         => $e164Agent,
            'customer_phone'      => $e164Customer,
        ]);
    } else {
        $errMsg = $decoded['message'] ?? ($decoded['error'] ?? (is_string($rawResp) && $rawResp !== '' ? $rawResp : ('HTTP ' . $httpCode)));
        if (is_array($errMsg)) {
            $errMsg = json_encode($errMsg);
        }
        sendError('MyOperator Call failed: ' . $errMsg, 502, [
            'http_code'           => $httpCode,
            'myoperator_response' => $decoded ?? $rawResp,
        ]);
    }
} catch (Throwable $e) {
    sendError('Click-to-Call error: ' . $e->getMessage(), 500);
}
