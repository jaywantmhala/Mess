<?php
/**
 * GET /api/admin/call-leads/list
 *
 * Returns paginated Calling & WhatsApp Leads, summary KPIs, active call agents,
 * and webhook configuration. Call agents only see leads assigned to them.
 */

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../config/whatsapp.php';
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
    $role = $auth['role'];
    $uid  = (int)$auth['sub'];

    if ($role === 'call_agent') {
        markCallAgentOnline($pdo, $uid, false);
    }

    $leadBucket         = trim((string)($_GET['lead_bucket'] ?? 'live'));
    if (!in_array($leadBucket, ['live', 'archive_import'], true)) {
        $leadBucket = 'live';
    }
    $source             = strtolower(trim((string)($_GET['source'] ?? 'all')));
    $status             = trim((string)($_GET['status'] ?? 'all'));
    $subscriptionStatus = trim((string)($_GET['subscription_status'] ?? 'all'));
    $userType           = trim((string)($_GET['user_type'] ?? 'all'));
    $agentId            = trim((string)($_GET['agent_id'] ?? 'all'));
    $priority           = trim((string)($_GET['priority'] ?? 'all'));
    $search             = trim((string)($_GET['search'] ?? ''));
    $dateFilter         = strtolower(trim((string)($_GET['date_filter'] ?? 'all')));

    $page   = max(1, (int)($_GET['page'] ?? 1));
    $limit  = max(1, min(100, (int)($_GET['limit'] ?? 15)));
    $offset = ($page - 1) * $limit;

    $where  = ['cl.lead_bucket = :lead_bucket'];
    $params = [':lead_bucket' => $leadBucket];

    if ($role === 'call_agent') {
        $where[] = 'cl.assigned_agent_id = :scope_agent_id';
        $params[':scope_agent_id'] = $uid;
    } elseif ($agentId !== '' && strtolower($agentId) !== 'all') {
        if ($agentId === 'unassigned') {
            $where[] = 'cl.assigned_agent_id IS NULL';
        } else {
            $where[] = 'cl.assigned_agent_id = :filter_agent_id';
            $params[':filter_agent_id'] = (int)$agentId;
        }
    }

    if ($source !== '' && $source !== 'all') {
        $where[] = 'cl.source = :source';
        $params[':source'] = $source;
    }

    if ($status !== '' && strtolower($status) !== 'all') {
        $statusParts = array_values(array_filter(array_map('trim', explode(',', $status))));
        if (count($statusParts) > 1) {
            $placeholders = [];
            foreach ($statusParts as $idx => $stVal) {
                $ph = ':status_' . $idx;
                $placeholders[] = $ph;
                $params[$ph] = $stVal;
            }
            $where[] = 'cl.status IN (' . implode(', ', $placeholders) . ')';
        } elseif (count($statusParts) === 1) {
            $where[] = 'cl.status = :status';
            $params[':status'] = $statusParts[0];
        }
    }

    if ($subscriptionStatus !== '' && strtolower($subscriptionStatus) !== 'all') {
        if ($subscriptionStatus === 'Taken') {
            $where[] = "(cl.subscription_status = 'Taken' OR (cl.subscription_status = 'Unknown' AND cl.status = 'Converted'))";
        } else {
            $where[] = 'cl.subscription_status = :sub_status';
            $params[':sub_status'] = $subscriptionStatus;
        }
    }

    if ($userType !== '' && strtolower($userType) !== 'all') {
        $existingMatchSql = "(
            EXISTS (
                SELECT 1 FROM customers c
                WHERE c.phone_number IS NOT NULL AND TRIM(c.phone_number) <> ''
                  AND RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(c.phone_number), '+', ''), ' ', ''), '-', ''), '(', ''), 10)
                    = RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(NULLIF(cl.wa_phone, ''), cl.phone)), '+', ''), ' ', ''), '-', ''), '(', ''), 10)
            )
            OR EXISTS (
                SELECT 1 FROM vendors v
                WHERE (
                    v.phone IS NOT NULL AND TRIM(v.phone) <> ''
                    AND RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(v.phone), '+', ''), ' ', ''), '-', ''), '(', ''), 10)
                      = RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(NULLIF(cl.wa_phone, ''), cl.phone)), '+', ''), ' ', ''), '-', ''), '(', ''), 10)
                ) OR (
                    v.mobile_number IS NOT NULL AND TRIM(v.mobile_number) <> ''
                    AND RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(v.mobile_number), '+', ''), ' ', ''), '-', ''), '(', ''), 10)
                      = RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(NULLIF(cl.wa_phone, ''), cl.phone)), '+', ''), ' ', ''), '-', ''), '(', ''), 10)
                )
            )
        )";
        if (strcasecmp($userType, 'Existing') === 0) {
            $where[] = $existingMatchSql;
        } elseif (strcasecmp($userType, 'New') === 0) {
            $where[] = "NOT {$existingMatchSql}";
        }
    }

    if ($priority !== '' && strtolower($priority) !== 'all') {
        $where[] = 'cl.priority = :priority';
        $params[':priority'] = $priority;
    }

    if ($search !== '') {
        $where[] = '(cl.customer_name LIKE :s1 OR cl.phone LIKE :s2 OR cl.wa_phone LIKE :s3 OR cl.city_area LIKE :s4 OR cl.last_message LIKE :s5 OR cl.notes LIKE :s6)';
        $sp = '%' . $search . '%';
        $params[':s1'] = $sp;
        $params[':s2'] = $sp;
        $params[':s3'] = $sp;
        $params[':s4'] = $sp;
        $params[':s5'] = $sp;
        $params[':s6'] = $sp;
    }

    switch ($dateFilter) {
        case 'today':
            $where[] = 'DATE(COALESCE(cl.last_message_at, cl.created_at)) = CURDATE()';
            break;
        case 'yesterday':
            $where[] = 'DATE(COALESCE(cl.last_message_at, cl.created_at)) = DATE_SUB(CURDATE(), INTERVAL 1 DAY)';
            break;
        case 'this_week':
            $where[] = 'COALESCE(cl.last_message_at, cl.created_at) >= DATE_SUB(NOW(), INTERVAL 7 DAY)';
            break;
        case 'this_month':
            $where[] = 'YEAR(COALESCE(cl.last_message_at, cl.created_at)) = YEAR(CURDATE()) AND MONTH(COALESCE(cl.last_message_at, cl.created_at)) = MONTH(CURDATE())';
            break;
        case 'followup_due':
            $where[] = "cl.next_followup_at IS NOT NULL AND DATE(cl.next_followup_at) <= CURDATE() AND cl.status NOT IN ('Converted', 'Not Interested')";
            break;
        case 'followup_today':
            $where[] = "cl.next_followup_at IS NOT NULL AND DATE(cl.next_followup_at) = CURDATE() AND cl.status NOT IN ('Converted', 'Not Interested')";
            break;
    }

    $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM call_leads cl {$whereSql}");
    $countStmt->execute($params);
    $totalRecords = (int)$countStmt->fetchColumn();
    $totalPages   = $totalRecords > 0 ? (int)ceil($totalRecords / $limit) : 1;

    $sql = "
        SELECT cl.*,
               ca.full_name AS assigned_agent_name,
               ca.email     AS assigned_agent_email,
               ca.phone     AS assigned_agent_phone
        FROM call_leads cl
        LEFT JOIN call_agents ca ON ca.id = cl.assigned_agent_id
        {$whereSql}
        ORDER BY COALESCE(cl.last_message_at, cl.created_at) DESC, cl.id DESC
        LIMIT :limit OFFSET :offset
    ";
    $stmt = $pdo->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $leads = enrichCallLeadsWithUserMatch($pdo, $stmt->fetchAll(PDO::FETCH_ASSOC));

    // Role-scoped summary stats (scoped to active lead_bucket)
    $summaryWhere = $role === 'call_agent'
        ? 'WHERE lead_bucket = :sum_bucket AND assigned_agent_id = :sum_uid'
        : 'WHERE lead_bucket = :sum_bucket';
    $sumStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total_leads,
            SUM(CASE WHEN assigned_agent_id IS NULL THEN 1 ELSE 0 END) AS unassigned_count,
            SUM(CASE WHEN status IN ('New', 'Assigned') THEN 1 ELSE 0 END) AS new_count,
            SUM(CASE WHEN status IN ('Called', 'Follow-up') THEN 1 ELSE 0 END) AS followup_count,
            SUM(CASE WHEN status = 'Converted' THEN 1 ELSE 0 END) AS converted_count,
            SUM(CASE WHEN source = 'whatsapp' THEN 1 ELSE 0 END) AS whatsapp_count,
            SUM(CASE WHEN subscription_status = 'Taken' OR (subscription_status = 'Unknown' AND status = 'Converted') THEN 1 ELSE 0 END) AS subscribed_count,
            SUM(CASE WHEN next_followup_at IS NOT NULL AND DATE(next_followup_at) <= CURDATE() AND status NOT IN ('Converted', 'Not Interested') THEN 1 ELSE 0 END) AS followup_due_count,
            SUM(COALESCE(unread_count, 0)) AS unread_total
        FROM call_leads
        {$summaryWhere}
    ");
    $sumParams = [':sum_bucket' => $leadBucket];
    if ($role === 'call_agent') {
        $sumParams[':sum_uid'] = $uid;
    }
    $sumStmt->execute($sumParams);
    $summary = $sumStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $archiveCountSql = $role === 'call_agent'
        ? "SELECT COUNT(*) FROM call_leads WHERE lead_bucket = 'archive_import' AND assigned_agent_id = :ac_uid"
        : "SELECT COUNT(*) FROM call_leads WHERE lead_bucket = 'archive_import'";
    $acStmt = $pdo->prepare($archiveCountSql);
    if ($role === 'call_agent') {
        $acStmt->execute([':ac_uid' => $uid]);
    } else {
        $acStmt->execute();
    }
    $archiveTotalCount = (int)$acStmt->fetchColumn();

    // Due today / overdue follow-up call reminders for the current user & bucket
    $dueWhere = $role === 'call_agent'
        ? "WHERE cl.lead_bucket = :due_bucket AND cl.assigned_agent_id = :due_uid AND cl.next_followup_at IS NOT NULL AND DATE(cl.next_followup_at) <= CURDATE() AND cl.status NOT IN ('Converted', 'Not Interested')"
        : "WHERE cl.lead_bucket = :due_bucket AND cl.next_followup_at IS NOT NULL AND DATE(cl.next_followup_at) <= CURDATE() AND cl.status NOT IN ('Converted', 'Not Interested')";
    $dueStmt = $pdo->prepare("
        SELECT cl.id, cl.customer_name, cl.phone, cl.city_area, cl.status, cl.priority,
               cl.next_followup_at, cl.subscription_status, cl.assigned_agent_id,
               ca.full_name AS assigned_agent_name,
               (cl.next_followup_at <= NOW()) AS is_overdue
        FROM call_leads cl
        LEFT JOIN call_agents ca ON ca.id = cl.assigned_agent_id
        {$dueWhere}
        ORDER BY cl.next_followup_at ASC
        LIMIT 25
    ");
    $dueParams = [':due_bucket' => $leadBucket];
    if ($role === 'call_agent') {
        $dueParams[':due_uid'] = $uid;
    }
    $dueStmt->execute($dueParams);
    $dueFollowups = $dueStmt->fetchAll(PDO::FETCH_ASSOC);

    $agents = [];
    $settings = [];
    if ($role === 'admin') {
        $agents = $pdo->query("
            SELECT id, full_name, email, phone, is_active, is_online, last_seen_at, last_login_at, last_logout_at
            FROM call_agents
            ORDER BY is_active DESC, is_online DESC, full_name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host   = $_SERVER['HTTP_HOST'] ?? 'hungrilyfoods.com';
        $recentLogs = $pdo->query("
            SELECT id, http_method, query_string, content_type, user_agent, raw_body, response_note, created_at
            FROM call_lead_webhook_logs
            ORDER BY id DESC
            LIMIT 10
        ")->fetchAll(PDO::FETCH_ASSOC);
        $settings = [
            'auto_assign_round_robin'        => getCallLeadSetting($pdo, 'auto_assign_round_robin', '0') === '1',
            'max_pending_per_agent'          => max(1, (int)getCallLeadSetting($pdo, 'max_pending_per_agent', '10')),
            'webhook_url'                    => $scheme . '://' . $host . '/api/whatsapp/webhook',
            'webhook_verify_token'           => getCallLeadSetting($pdo, 'webhook_verify_token', CLICK2API_WEBHOOK_VERIFY_TOKEN),
            'phone_number_id'                => CLICK2API_PHONE_NUMBER_ID,
            'waba_id'                        => CLICK2API_WABA_ID,
            'myoperator_default_agent_phone' => getCallLeadSetting($pdo, 'myoperator_default_agent_phone', ''),
            'myoperator_public_ivr_id'       => getCallLeadSetting($pdo, 'myoperator_public_ivr_id', ''),
            'myoperator_webhook_url'         => $scheme . '://' . $host . '/api/myoperator/webhook',
            'recent_logs'                    => $recentLogs,
        ];
    }

    sendSuccess('Call leads fetched successfully.', [
        'role'          => $role,
        'lead_bucket'   => $leadBucket,
        'leads'         => $leads,
        'due_followups' => $dueFollowups,
        'agents'        => $agents,
        'settings'      => $settings,
        'summary'       => [
            'total_leads'         => (int)($summary['total_leads'] ?? 0),
            'unassigned_count'    => (int)($summary['unassigned_count'] ?? 0),
            'new_count'           => (int)($summary['new_count'] ?? 0),
            'followup_count'      => (int)($summary['followup_count'] ?? 0),
            'followup_due_count'  => (int)($summary['followup_due_count'] ?? 0),
            'converted_count'     => (int)($summary['converted_count'] ?? 0),
            'subscribed_count'    => (int)($summary['subscribed_count'] ?? 0),
            'whatsapp_count'      => (int)($summary['whatsapp_count'] ?? 0),
            'unread_total'        => (int)($summary['unread_total'] ?? 0),
            'archive_total_count' => $archiveTotalCount,
        ],
        'pagination' => [
            'current_page'  => $page,
            'total_pages'   => $totalPages,
            'total_records' => $totalRecords,
            'per_page'      => $limit,
        ],
    ]);
} catch (Throwable $e) {
    sendError('Failed to fetch call leads: ' . $e->getMessage(), 500);
}
