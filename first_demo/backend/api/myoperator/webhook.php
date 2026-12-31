<?php
/**
 * POST / GET /api/myoperator/webhook
 *
 * Receives MyOperator After-Call / CDR webhook notifications (call status, duration,
 * recording URL) and logs them into the matching `call_leads` timeline.
 */

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/leads_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(['success' => true, 'message' => 'MyOperator webhook active.']);
    exit;
}

$rawBody = file_get_contents('php://input');
$payload = json_decode((string)$rawBody, true);
if (!is_array($payload)) {
    $payload = $_POST ?: $_GET;
}

try {
    $pdo = getDBConnection();
    ensureCallLeadsTables($pdo);

    $rawPhone = (string)($payload['_cl'] ?? $payload['caller_number'] ?? $payload['number_2'] ?? $payload['customer_number'] ?? $payload['phone'] ?? '');
    $last10   = normalizePhoneLast10($rawPhone);
    $duration = trim((string)($payload['_du'] ?? $payload['duration'] ?? $payload['call_duration'] ?? ''));
    $status   = trim((string)($payload['_su'] ?? $payload['status'] ?? $payload['call_status'] ?? 'completed'));
    $recUrl   = trim((string)($payload['_fu'] ?? $payload['recording_url'] ?? $payload['file_url'] ?? ''));

    $logged = 0;
    if (strlen($last10) >= 8) {
        $stmt = $pdo->prepare("
            SELECT id FROM call_leads
            WHERE RIGHT(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(NULLIF(wa_phone,''), phone)), '+', ''), ' ', ''), '-', ''), 10) = :p10
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([':p10' => $last10]);
        $leadId = (int)$stmt->fetchColumn();

        if ($leadId > 0) {
            $summary = "MyOperator Call Log — Status: {$status}"
                . ($duration !== '' ? " • Duration: {$duration}s" : '')
                . ($recUrl !== '' ? " • Recording: {$recUrl}" : '');

            appendCallLeadMessage($pdo, $leadId, [
                'direction'       => 'system',
                'message_type'    => 'cloud_call_cdr',
                'message_text'    => $summary,
                'sender_name'     => 'MyOperator',
                'delivery_status' => strtolower($status),
                'raw_payload'     => is_string($rawBody) && $rawBody !== '' ? $rawBody : json_encode($payload),
            ]);
            $logged = 1;
        }
    }

    echo json_encode(['success' => true, 'logged' => $logged]);
} catch (Throwable $e) {
    error_log('[MyOperator Webhook Error] ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
