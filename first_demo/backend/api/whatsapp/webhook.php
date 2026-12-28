<?php
/**
 * GET / POST /api/whatsapp/webhook
 *
 * Click2Api / Meta WhatsApp Cloud API Webhook Receiver.
 * - GET: Responds to hub.challenge verification for webhook registration.
 * - POST: Captures inbound WhatsApp messages/leads into `call_leads` & `call_lead_messages`
 *         and updates outbound delivery statuses (`sent`, `delivered`, `read`, `failed`).
 */

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/whatsapp.php';
require_once __DIR__ . '/../../helpers/leads_helper.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Hub-Signature-256');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$pdo = getDBConnection();
ensureCallLeadsTables($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $mode        = $_GET['hub_mode'] ?? ($_GET['mode'] ?? '');
    $verifyToken = $_GET['hub_verify_token'] ?? ($_GET['verify_token'] ?? '');
    $challenge   = $_GET['hub_challenge'] ?? ($_GET['challenge'] ?? '');

    $expectedToken = getCallLeadSetting($pdo, 'webhook_verify_token', CLICK2API_WEBHOOK_VERIFY_TOKEN);

    if ($challenge !== '' && ($mode === 'subscribe' || $mode === '') && hash_equals($expectedToken, (string)$verifyToken)) {
        http_response_code(200);
        header('Content-Type: text/plain; charset=utf-8');
        echo $challenge;
        exit;
    }

    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Invalid webhook verification token.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$rawBody = file_get_contents('php://input');
$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    $payload = $_POST ?: [];
}

/**
 * Extract readable text + type from Meta message object.
 */
function extractWhatsAppMessagePreview(array $msg): array {
    $type = strtolower((string)($msg['type'] ?? 'text'));
    $text = '';

    if ($type === 'text' && isset($msg['text']['body'])) {
        $text = (string)$msg['text']['body'];
    } elseif ($type === 'button' && isset($msg['button']['text'])) {
        $text = (string)$msg['button']['text'];
    } elseif ($type === 'interactive') {
        $text = (string)($msg['interactive']['button_reply']['title']
            ?? $msg['interactive']['list_reply']['title']
            ?? '[Interactive Reply]');
    } elseif (in_array($type, ['image', 'video', 'document'], true)) {
        $caption = trim((string)($msg[$type]['caption'] ?? ''));
        $label = ucfirst($type) . ' attachment';
        $text = $caption !== '' ? "[$label] $caption" : "[$label]";
    } elseif ($type === 'location') {
        $locName = trim((string)($msg['location']['name'] ?? $msg['location']['address'] ?? ''));
        $lat = $msg['location']['latitude'] ?? '';
        $lng = $msg['location']['longitude'] ?? '';
        $text = $locName !== '' ? "[Location] $locName ($lat, $lng)" : "[Location] $lat, $lng";
    } elseif ($type === 'audio') {
        $text = '[Voice / Audio message]';
    } else {
        $text = trim((string)($msg['text']['body'] ?? $msg['message'] ?? $msg['body'] ?? "[$type message]"));
    }

    return [$type, trim($text)];
}

$ingestedLeads = 0;
$updatedStatuses = 0;

try {
    // Format 1: Standard Meta / Click2Api Cloud API Webhook envelope (`entry[].changes[].value`)
    if (!empty($payload['entry']) && is_array($payload['entry'])) {
        foreach ($payload['entry'] as $entry) {
            $changes = $entry['changes'] ?? [];
            if (!is_array($changes)) {
                continue;
            }
            foreach ($changes as $change) {
                $value = $change['value'] ?? [];
                if (!is_array($value)) {
                    continue;
                }

                // Map wa_id -> profile name from contacts[]
                $contactNames = [];
                foreach (($value['contacts'] ?? []) as $contact) {
                    $waId = normalizeLeadPhone((string)($contact['wa_id'] ?? ''));
                    $cName = trim((string)($contact['profile']['name'] ?? ''));
                    if ($waId !== '' && $cName !== '') {
                        $contactNames[$waId] = $cName;
                    }
                }

                // Handle inbound messages
                foreach (($value['messages'] ?? []) as $msg) {
                    if (!is_array($msg)) {
                        continue;
                    }
                    $fromRaw = (string)($msg['from'] ?? '');
                    $waPhone = normalizeLeadPhone($fromRaw);
                    if ($waPhone === '') {
                        continue;
                    }

                    [$msgType, $msgText] = extractWhatsAppMessagePreview($msg);
                    $ts = !empty($msg['timestamp']) && is_numeric($msg['timestamp'])
                        ? date('Y-m-d H:i:s', (int)$msg['timestamp'])
                        : date('Y-m-d H:i:s');

                    $referralHeadline = trim((string)($msg['referral']['headline'] ?? $msg['referral']['source_url'] ?? ''));

                    upsertCallLead($pdo, [
                        'source'           => 'whatsapp',
                        'customer_name'    => $contactNames[$waPhone] ?? '',
                        'phone'            => $waPhone,
                        'campaign_ref'     => $referralHeadline !== '' ? $referralHeadline : null,
                        'message_text'     => $msgText !== '' ? $msgText : '[WhatsApp Message]',
                        'message_type'     => $msgType,
                        'wa_message_id'    => $msg['id'] ?? null,
                        'raw_payload'      => $rawBody,
                        'last_message_at'  => $ts,
                        'increment_unread' => true,
                    ]);
                    $ingestedLeads++;
                }

                // Handle delivery/read status updates
                foreach (($value['statuses'] ?? []) as $statusEvt) {
                    $wamid = trim((string)($statusEvt['id'] ?? ''));
                    $st = strtolower(trim((string)($statusEvt['status'] ?? '')));
                    if ($wamid !== '' && $st !== '') {
                        $upd = $pdo->prepare("UPDATE call_lead_messages SET delivery_status = :st WHERE wa_message_id = :wid");
                        $upd->execute([':st' => $st, ':wid' => $wamid]);
                        $updatedStatuses += $upd->rowCount();
                    }
                }
            }
        }
    } else {
        // Format 2: Flat / custom Click2Api webhook payloads
        $node = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : $payload;
        $rawPhone = (string)($node['from'] ?? $node['wa_id'] ?? $node['phone'] ?? $node['mobile'] ?? $node['sender'] ?? '');
        if ($rawPhone !== '') {
            $name = trim((string)($node['name'] ?? $node['profile_name'] ?? $node['sender_name'] ?? ''));
            $text = trim((string)($node['text']['body'] ?? $node['message'] ?? $node['text'] ?? $node['body'] ?? 'Incoming WhatsApp Lead'));
            $waMsgId = !empty($node['message_id']) ? (string)$node['message_id'] : (!empty($node['id']) ? (string)$node['id'] : null);

            upsertCallLead($pdo, [
                'source'           => 'whatsapp',
                'customer_name'    => $name,
                'phone'            => $rawPhone,
                'message_text'     => $text,
                'message_type'     => strtolower((string)($node['type'] ?? 'text')),
                'wa_message_id'    => $waMsgId,
                'raw_payload'      => $rawBody,
                'increment_unread' => true,
            ]);
            $ingestedLeads++;
        }
    }
} catch (Throwable $e) {
    error_log('[WhatsApp Webhook Error] ' . $e->getMessage());
}

http_response_code(200);
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'success'          => true,
    'ingested_leads'   => $ingestedLeads,
    'updated_statuses' => $updatedStatuses,
]);
