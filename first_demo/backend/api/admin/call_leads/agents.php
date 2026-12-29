<?php
/**
 * GET / POST /api/admin/call-leads/agents
 *
 * Manage Call Agents (list, create, update, toggle status, reset password, delete). Admin only.
 */

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../helpers/response.php';
require_once __DIR__ . '/../../../helpers/validation.php';
require_once __DIR__ . '/../../../helpers/leads_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

try {
    $pdo = getDBConnection();
    requireCallingPanelAuth($pdo, ['admin']);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $stmt = $pdo->query("
            SELECT ca.id, ca.full_name, ca.email, ca.phone, ca.is_active, ca.is_online,
                   ca.last_seen_at, ca.last_login_at, ca.last_logout_at, ca.last_assigned_at, ca.created_at,
                   COUNT(cl.id) AS total_leads,
                   SUM(CASE WHEN cl.status = 'Converted' THEN 1 ELSE 0 END) AS converted_leads,
                   SUM(CASE WHEN cl.status IN ('New', 'Assigned', 'Follow-up') THEN 1 ELSE 0 END) AS active_leads
            FROM call_agents ca
            LEFT JOIN call_leads cl ON cl.assigned_agent_id = ca.id
            GROUP BY ca.id
            ORDER BY ca.is_active DESC, ca.is_online DESC, ca.id DESC
        ");
        $agents = $stmt->fetchAll(PDO::FETCH_ASSOC);
        sendSuccess('Call agents fetched successfully.', ['agents' => $agents]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        sendError('Method not allowed.', 405);
    }

    $body   = getJsonBody();
    $action = strtolower(trim((string)($body['action'] ?? 'create')));

    if ($action === 'create') {
        $name     = trim((string)($body['full_name'] ?? ''));
        $email    = strtolower(trim((string)($body['email'] ?? '')));
        $phone    = trim((string)($body['phone'] ?? ''));
        $password = (string)($body['password'] ?? '');

        if ($name === '' || !isValidEmail($email) || strlen($password) < 6) {
            sendError('Full name, valid email, and password (min 6 chars) are required.', 422);
        }

        // Prevent email collision with system admins or other agents
        $chkAdmin = $pdo->prepare("SELECT id FROM admins WHERE email = :email LIMIT 1");
        $chkAdmin->execute([':email' => $email]);
        if ($chkAdmin->fetch()) {
            sendError('This email is already registered as a System Admin.', 409);
        }

        $chkAgent = $pdo->prepare("SELECT id FROM call_agents WHERE email = :email LIMIT 1");
        $chkAgent->execute([':email' => $email]);
        if ($chkAgent->fetch()) {
            sendError('A Call Agent with this email already exists.', 409);
        }

        $hash = password_hash($password, PASSWORD_BCRYPT);
        $ins = $pdo->prepare("
            INSERT INTO call_agents (full_name, email, phone, password, is_active)
            VALUES (:name, :email, :phone, :pass, 1)
        ");
        $ins->execute([
            ':name'  => $name,
            ':email' => $email,
            ':phone' => $phone !== '' ? $phone : null,
            ':pass'  => $hash,
        ]);

        sendSuccess("Call Agent '{$name}' created successfully.", ['id' => (int)$pdo->lastInsertId()], 201);
    }

    $id = (int)($body['id'] ?? 0);
    if ($id <= 0) {
        sendError('Valid Call Agent id is required.', 422);
    }

    if ($action === 'toggle') {
        $isActive = !empty($body['is_active']) ? 1 : 0;
        $pdo->prepare("UPDATE call_agents SET is_active = :st WHERE id = :id")
            ->execute([':st' => $isActive, ':id' => $id]);
        $rollover = null;
        if ($isActive === 0) {
            $rollover = markCallAgentOffline($pdo, $id, 'Account deactivated by Admin');
        }
        sendSuccess('Call Agent status updated.', ['rollover' => $rollover]);
    }

    if ($action === 'set_offline') {
        $rollover = markCallAgentOffline($pdo, $id, 'Marked offline by Admin');
        sendSuccess('Call Agent marked offline and pending leads rolled over.', ['rollover' => $rollover]);
    }

    if ($action === 'update') {
        $name     = trim((string)($body['full_name'] ?? ''));
        $phone    = trim((string)($body['phone'] ?? ''));
        $password = (string)($body['password'] ?? '');

        if ($name === '') {
            sendError('Full name is required.', 422);
        }

        if ($password !== '') {
            if (strlen($password) < 6) {
                sendError('New password must be at least 6 characters.', 422);
            }
            $pdo->prepare("UPDATE call_agents SET full_name = :n, phone = :p, password = :pw WHERE id = :id")
                ->execute([
                    ':n'  => $name,
                    ':p'  => $phone !== '' ? $phone : null,
                    ':pw' => password_hash($password, PASSWORD_BCRYPT),
                    ':id' => $id,
                ]);
        } else {
            $pdo->prepare("UPDATE call_agents SET full_name = :n, phone = :p WHERE id = :id")
                ->execute([
                    ':n'  => $name,
                    ':p'  => $phone !== '' ? $phone : null,
                    ':id' => $id,
                ]);
        }
        sendSuccess('Call Agent updated successfully.');
    }

    if ($action === 'delete') {
        $pdo->prepare("UPDATE call_leads SET assigned_agent_id = NULL WHERE assigned_agent_id = :id")->execute([':id' => $id]);
        $pdo->prepare("DELETE FROM call_agents WHERE id = :id")->execute([':id' => $id]);
        sendSuccess('Call Agent deleted and leads unassigned.');
    }

    sendError('Unsupported agent action.', 422);
} catch (Throwable $e) {
    sendError('Call Agent action failed: ' . $e->getMessage(), 500);
}
