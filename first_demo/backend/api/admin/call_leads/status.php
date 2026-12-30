<?php
/**
 * POST /api/admin/call-leads/status
 *
 * Update lead status, priority, city_area, next_followup_at, and call notes.
 * Admin can update any lead; Call Agent can update only leads assigned to them.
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
    $auth = requireCallingPanelAuth($pdo, ['admin', 'call_agent']);
    $body = getJsonBody();

    $leadId = (int)($body['id'] ?? $body['lead_id'] ?? 0);
    if ($leadId <= 0) {
        sendError('Valid lead id is required.', 422);
    }

    $stmt = $pdo->prepare("SELECT * FROM call_leads WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $leadId]);
    $lead = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$lead) {
        sendError('Lead not found.', 404);
    }

    if ($auth['role'] === 'call_agent' && (int)$lead['assigned_agent_id'] !== (int)$auth['sub']) {
        sendError('Forbidden. You can only update leads assigned to you.', 403);
    }

    $updates = [];
    $params  = [':id' => $leadId];
    $logParts = [];

    if (isset($body['status'])) {
        $status = trim((string)$body['status']);
        if (!in_array($status, getCallLeadAllowedStatuses(), true)) {
            sendError('Invalid status value.', 422);
        }
        $updates[] = 'status = :status';
        $params[':status'] = $status;
        if ($status !== $lead['status']) {
            $logParts[] = "Status changed from '{$lead['status']}' to '{$status}'";
        }
    }

    if (isset($body['priority'])) {
        $priority = trim((string)$body['priority']);
        if (!in_array($priority, getCallLeadAllowedPriorities(), true)) {
            sendError('Invalid priority value.', 422);
        }
        $updates[] = 'priority = :priority';
        $params[':priority'] = $priority;
    }

    if (array_key_exists('city_area', $body)) {
        $updates[] = 'city_area = :city_area';
        $params[':city_area'] = trim((string)$body['city_area']);
    }

    if (array_key_exists('notes', $body)) {
        $notes = trim((string)$body['notes']);
        $updates[] = 'notes = :notes';
        $params[':notes'] = $notes !== '' ? $notes : null;
        if ($notes !== '' && $notes !== (string)($lead['notes'] ?? '')) {
            $logParts[] = 'Notes: ' . $notes;
        }
    }

    if (array_key_exists('next_followup_at', $body)) {
        $fu = trim((string)$body['next_followup_at']);
        $updates[] = 'next_followup_at = :next_followup_at';
        $newFu = $fu !== '' ? date('Y-m-d H:i:s', strtotime(str_replace('T', ' ', $fu))) : null;
        $params[':next_followup_at'] = $newFu;
        if ($newFu !== null && $newFu !== ($lead['next_followup_at'] ?? null)) {
            $logParts[] = 'Follow-up scheduled: ' . date('d M Y, h:i A', strtotime($newFu));
        }
    }

    if (isset($body['subscription_status'])) {
        $subStatus = trim((string)$body['subscription_status']);
        if (!in_array($subStatus, getCallLeadAllowedSubscriptionStatuses(), true)) {
            sendError('Invalid subscription_status value.', 422);
        }
        $updates[] = 'subscription_status = :subscription_status';
        $params[':subscription_status'] = $subStatus;
        if ($subStatus !== ($lead['subscription_status'] ?? 'Unknown')) {
            $logParts[] = "Subscription: '{$subStatus}'";
        }
    } elseif (isset($status) && $status === 'Converted' && ($lead['subscription_status'] ?? 'Unknown') === 'Unknown') {
        $updates[] = 'subscription_status = :subscription_status';
        $params[':subscription_status'] = 'Taken';
        $logParts[] = "Subscription: 'Taken'";
    }

    if (array_key_exists('subscription_plan_name', $body)) {
        $planName = trim((string)$body['subscription_plan_name']);
        $updates[] = 'subscription_plan_name = :subscription_plan_name';
        $params[':subscription_plan_name'] = $planName !== '' ? $planName : null;
        if ($planName !== '' && $planName !== (string)($lead['subscription_plan_name'] ?? '')) {
            $logParts[] = "Plan: {$planName}";
        }
    }

    if (empty($updates)) {
        sendError('No fields provided to update.', 422);
    }

    $updates[] = 'updated_at = NOW()';
    $sql = 'UPDATE call_leads SET ' . implode(', ', $updates) . ' WHERE id = :id';
    $pdo->prepare($sql)->execute($params);

    if (!empty($logParts)) {
        appendCallLeadMessage($pdo, $leadId, [
            'direction'       => 'system',
            'message_type'    => 'status_update',
            'message_text'    => implode(' • ', $logParts),
            'sender_name'     => $auth['full_name'] ?? ($auth['role'] === 'call_agent' ? 'Call Agent' : 'Admin'),
            'delivery_status' => 'logged',
        ]);
    }

    $refilledCount = 0;
    if (isset($status) && in_array($lead['status'], ['New', 'Assigned'], true) && !in_array($status, ['New', 'Assigned'], true)) {
        $refilledCount = assignUnassignedPendingLeadsToOnlineAgents($pdo, 'Auto Refill Queue');
    }

    sendSuccess('Lead updated successfully.', ['refilled_count' => $refilledCount]);
} catch (Throwable $e) {
    sendError('Failed to update lead: ' . $e->getMessage(), 500);
}
