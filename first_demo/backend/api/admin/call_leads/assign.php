<?php
/**
 * POST /api/admin/call-leads/assign
 *
 * Assign one or many leads to a Call Agent (or unassign when agent_id is empty/0). Admin only.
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

    $leadIds = [];
    if (!empty($body['lead_ids']) && is_array($body['lead_ids'])) {
        foreach ($body['lead_ids'] as $id) {
            if ((int)$id > 0) $leadIds[] = (int)$id;
        }
    } elseif (!empty($body['lead_id']) && (int)$body['lead_id'] > 0) {
        $leadIds[] = (int)$body['lead_id'];
    }
    $leadIds = array_values(array_unique($leadIds));

    if (empty($leadIds)) {
        sendError('At least one lead_id is required.', 422);
    }

    $agentId = isset($body['agent_id']) && $body['agent_id'] !== '' ? (int)$body['agent_id'] : 0;
    if ($agentId > 0) {
        $chk = $pdo->prepare("SELECT id, full_name FROM call_agents WHERE id = :id LIMIT 1");
        $chk->execute([':id' => $agentId]);
        if (!$chk->fetch()) {
            sendError('Selected Call Agent not found.', 404);
        }
    }

    $actorName = $auth['full_name'] ?? 'Admin';
    $updated = 0;
    $lastAgentName = '';
    foreach ($leadIds as $lid) {
        $resName = assignCallLeadToAgent($pdo, $lid, $agentId > 0 ? $agentId : null, $actorName);
        if ($resName !== null) {
            $updated++;
            $lastAgentName = $resName;
        }
    }

    sendSuccess(
        $agentId > 0
            ? "Assigned {$updated} lead(s) to {$lastAgentName}."
            : "Unassigned {$updated} lead(s).",
        ['updated_count' => $updated, 'agent_id' => $agentId > 0 ? $agentId : null]
    );
} catch (Throwable $e) {
    sendError('Failed to assign lead(s): ' . $e->getMessage(), 500);
}
