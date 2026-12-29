<?php
/**
 * POST /api/admin/logout
 *
 * Marks a Call Agent offline and rolls over any pending (`New` / `Assigned`)
 * leads to other currently logged-in agents (or back to the unassigned queue).
 */

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/jwt.php';
require_once __DIR__ . '/../../helpers/leads_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { sendError('Method not allowed. Use POST.', 405); }

$token   = JWT::getBearerToken();
$payload = $token ? JWT::verify($token) : null;

if (!$payload || !isset($payload['sub'])) {
    sendSuccess('Logged out.', ['rollover' => null]);
}

$rollover = null;
if (($payload['role'] ?? '') === 'call_agent') {
    try {
        $pdo = getDBConnection();
        $rollover = markCallAgentOffline($pdo, (int)$payload['sub'], 'Agent signed out');
    } catch (Throwable $e) {
        error_log('[Call Agent Logout Rollover Error] ' . $e->getMessage());
    }
}

sendSuccess('Logged out successfully.', ['rollover' => $rollover]);
