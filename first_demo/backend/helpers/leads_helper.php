<?php
/**
 * Calling CRM & WhatsApp Leads Helper
 * Manages database schema, auth/role guards, lead upserts, message logs,
 * and round-robin assignment to Call Agents.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/whatsapp.php';
require_once __DIR__ . '/response.php';
require_once __DIR__ . '/jwt.php';

/**
 * Allowed lead workflow statuses.
 */
function getCallLeadAllowedStatuses(): array {
    return ['New', 'Assigned', 'Called', 'Follow-up', 'Converted', 'Not Interested'];
}

/**
 * Allowed lead priorities.
 */
function getCallLeadAllowedPriorities(): array {
    return ['Hot', 'Normal', 'Low'];
}

/**
 * Allowed lead subscription statuses.
 */
function getCallLeadAllowedSubscriptionStatuses(): array {
    return ['Unknown', 'Taken', 'Not Taken'];
}

/**
 * Idempotently ensure Calling CRM tables exist.
 */
function ensureCallLeadsTables(PDO $pdo): void {
    static $done = false;
    if ($done) {
        return;
    }

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `call_agents` (
                `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `full_name`        VARCHAR(150) NOT NULL,
                `email`            VARCHAR(255) NOT NULL,
                `phone`            VARCHAR(25)  DEFAULT NULL,
                `password`         VARCHAR(255) NOT NULL,
                `is_active`        TINYINT(1)   NOT NULL DEFAULT 1,
                `is_online`        TINYINT(1)   NOT NULL DEFAULT 0,
                `last_seen_at`     DATETIME     DEFAULT NULL,
                `last_login_at`    DATETIME     DEFAULT NULL,
                `last_logout_at`   DATETIME     DEFAULT NULL,
                `last_assigned_at` DATETIME     DEFAULT NULL,
                `created_at`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_call_agent_email` (`email`),
                KEY `idx_call_agent_active` (`is_active`, `is_online`, `last_assigned_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        foreach ([
            "ALTER TABLE `call_agents` ADD COLUMN `is_online` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_active`",
            "ALTER TABLE `call_agents` ADD COLUMN `last_seen_at` DATETIME DEFAULT NULL AFTER `is_online`",
            "ALTER TABLE `call_agents` ADD COLUMN `last_login_at` DATETIME DEFAULT NULL AFTER `last_seen_at`",
            "ALTER TABLE `call_agents` ADD COLUMN `last_logout_at` DATETIME DEFAULT NULL AFTER `last_login_at`",
        ] as $alterSql) {
            try {
                $pdo->exec($alterSql);
            } catch (PDOException $ign) {}
        }

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `call_leads` (
                `id`                     INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `lead_bucket`            VARCHAR(20)  NOT NULL DEFAULT 'live',
                `source`                 VARCHAR(30)  NOT NULL DEFAULT 'whatsapp',
                `customer_name`     VARCHAR(150) NOT NULL DEFAULT '',
                `phone`             VARCHAR(30)  NOT NULL,
                `wa_phone`          VARCHAR(30)  NOT NULL DEFAULT '',
                `city_area`         VARCHAR(180) NOT NULL DEFAULT '',
                `campaign_ref`      VARCHAR(255) DEFAULT NULL,
                `last_message`      TEXT         DEFAULT NULL,
                `last_message_at`   DATETIME     DEFAULT NULL,
                `unread_count`      INT UNSIGNED NOT NULL DEFAULT 0,
                `status`            VARCHAR(40)  NOT NULL DEFAULT 'New',
                `priority`          VARCHAR(20)  NOT NULL DEFAULT 'Normal',
                `assigned_agent_id` INT UNSIGNED DEFAULT NULL,
                `assigned_at`       DATETIME     DEFAULT NULL,
                `next_followup_at`       DATETIME     DEFAULT NULL,
                `subscription_status`    VARCHAR(30)  NOT NULL DEFAULT 'Unknown',
                `subscription_plan_name` VARCHAR(120) DEFAULT NULL,
                `notes`                  TEXT         DEFAULT NULL,
                `enquiry_id`        INT UNSIGNED DEFAULT NULL,
                `created_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_cl_bucket` (`lead_bucket`),
                KEY `idx_cl_source` (`source`),
                KEY `idx_cl_wa_phone` (`wa_phone`),
                KEY `idx_cl_phone` (`phone`),
                KEY `idx_cl_status` (`status`),
                KEY `idx_cl_agent` (`assigned_agent_id`),
                KEY `idx_cl_enquiry` (`enquiry_id`),
                KEY `idx_cl_last_msg` (`last_message_at`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        foreach ([
            "ALTER TABLE `call_leads` ADD COLUMN `lead_bucket` VARCHAR(20) NOT NULL DEFAULT 'live' AFTER `id`",
            "ALTER TABLE `call_leads` ADD INDEX `idx_cl_bucket` (`lead_bucket`)",
            "ALTER TABLE `call_leads` ADD COLUMN `subscription_status` VARCHAR(30) NOT NULL DEFAULT 'Unknown' AFTER `next_followup_at`",
            "ALTER TABLE `call_leads` ADD COLUMN `subscription_plan_name` VARCHAR(120) DEFAULT NULL AFTER `subscription_status`",
        ] as $alterSql) {
            try {
                $pdo->exec($alterSql);
            } catch (PDOException $ign) {}
        }

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `call_lead_messages` (
                `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `lead_id`         INT UNSIGNED NOT NULL,
                `direction`       VARCHAR(20)  NOT NULL DEFAULT 'inbound',
                `wa_message_id`   VARCHAR(160) DEFAULT NULL,
                `message_type`    VARCHAR(30)  NOT NULL DEFAULT 'text',
                `message_text`    TEXT         DEFAULT NULL,
                `sender_name`     VARCHAR(150) DEFAULT NULL,
                `delivery_status` VARCHAR(30)  NOT NULL DEFAULT 'received',
                `raw_payload`     MEDIUMTEXT   DEFAULT NULL,
                `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_clm_lead_id` (`lead_id`, `id`),
                KEY `idx_clm_wa_msg` (`wa_message_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `call_lead_settings` (
                `setting_key`   VARCHAR(100) NOT NULL,
                `setting_value` VARCHAR(255) NOT NULL DEFAULT '',
                `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`setting_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `call_lead_webhook_logs` (
                `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `http_method`   VARCHAR(16)  NOT NULL DEFAULT 'GET',
                `query_string`  TEXT         DEFAULT NULL,
                `content_type`  VARCHAR(120) DEFAULT NULL,
                `raw_body`      TEXT         DEFAULT NULL,
                `response_note` VARCHAR(255) DEFAULT NULL,
                `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_clwl_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        try {
            $pdo->exec("ALTER TABLE `call_lead_webhook_logs` ADD COLUMN `user_agent` VARCHAR(255) DEFAULT NULL AFTER `content_type`");
        } catch (PDOException $ign) {}

        $pdo->prepare("
            INSERT IGNORE INTO `call_lead_settings` (`setting_key`, `setting_value`) VALUES
            ('auto_assign_round_robin', '0'),
            ('max_pending_per_agent', '10'),
            ('webhook_verify_token', :verify_token)
        ")->execute([':verify_token' => CLICK2API_WEBHOOK_VERIFY_TOKEN]);

        $done = true;
    } catch (PDOException $e) {
        error_log('[Calling CRM Schema Error] ' . $e->getMessage());
    }
}

/**
 * Safely log incoming webhook requests for troubleshooting handshake issues.
 */
function logCallLeadWebhookHit(string $method, string $query, string $contentType, string $rawBody, string $note = '', string $userAgent = ''): void {
    try {
        $pdo = getDBConnection();
        ensureCallLeadsTables($pdo);
        $stmt = $pdo->prepare("
            INSERT INTO call_lead_webhook_logs (http_method, query_string, content_type, user_agent, raw_body, response_note)
            VALUES (:m, :q, :ct, :ua, :b, :n)
        ");
        $stmt->execute([
            ':m'  => substr($method, 0, 16),
            ':q'  => substr($query, 0, 1500),
            ':ct' => substr($contentType, 0, 120),
            ':ua' => substr($userAgent, 0, 255),
            ':b'  => substr($rawBody, 0, 2000),
            ':n'  => substr($note, 0, 255),
        ]);
    } catch (Throwable $e) {
        error_log('[Webhook Log Warning] ' . $e->getMessage());
    }
}

/**
 * Verify JWT and enforce allowed panel roles ('admin' / 'call_agent').
 */
function requireCallingPanelAuth(PDO $pdo, array $allowedRoles = ['admin', 'call_agent']): array {
    $token   = JWT::getBearerToken();
    $payload = $token ? JWT::verify($token) : null;
    $role    = $payload['role'] ?? '';

    if (!$payload || !isset($payload['sub']) || !in_array($role, $allowedRoles, true)) {
        sendError('Unauthorized. Valid Calling/Admin login required.', 401);
    }

    ensureCallLeadsTables($pdo);

    if ($role === 'call_agent') {
        $stmt = $pdo->prepare("SELECT id, full_name, email, phone, is_active FROM call_agents WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => (int)$payload['sub']]);
        $agent = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$agent || !(bool)$agent['is_active']) {
            sendError('Your Call Agent account has been deactivated.', 403);
        }
        $payload['agent_profile'] = $agent;
    }

    return $payload;
}

/**
 * Get a setting from call_lead_settings.
 */
function getCallLeadSetting(PDO $pdo, string $key, string $default = ''): string {
    ensureCallLeadsTables($pdo);
    $stmt = $pdo->prepare("SELECT setting_value FROM call_lead_settings WHERE setting_key = :k LIMIT 1");
    $stmt->execute([':k' => $key]);
    $val = $stmt->fetchColumn();
    return $val !== false ? (string)$val : $default;
}

/**
 * Set a setting in call_lead_settings.
 */
function setCallLeadSetting(PDO $pdo, string $key, string $value): void {
    ensureCallLeadsTables($pdo);
    $stmt = $pdo->prepare("
        INSERT INTO call_lead_settings (setting_key, setting_value)
        VALUES (:k, :v)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
    ");
    $stmt->execute([':k' => $key, ':v' => $value]);
}

/**
 * Normalize phone number to standard WhatsApp format (e.g., 91xxxxxxxxxx).
 */
function normalizeLeadPhone(string $phone): string {
    $clean = preg_replace('/[^0-9]/', '', $phone);
    $clean = ltrim($clean, '0');
    if (strlen($clean) === 10) {
        return '91' . $clean;
    }
    return $clean;
}

/**
 * Pick the next currently logged-in (online & active) call agent using least-loaded + round-robin.
 * Enforces `max_pending_per_agent` (default 10) so 1 agent logging in early doesn't absorb the whole backlog.
 */
function pickNextRoundRobinAgent(PDO $pdo, ?int $excludeAgentId = null, bool $enforceCap = true): ?array {
    $cap = max(0, (int)getCallLeadSetting($pdo, 'max_pending_per_agent', '10'));

    $sql = "
        SELECT ca.id, ca.full_name, ca.email, ca.phone,
               COUNT(cl.id) AS pending_count
        FROM call_agents ca
        LEFT JOIN call_leads cl
               ON cl.assigned_agent_id = ca.id
              AND cl.lead_bucket = 'live'
              AND cl.status IN ('New', 'Assigned')
        WHERE ca.is_active = 1
          AND ca.is_online = 1
    ";
    $params = [];
    if ($excludeAgentId !== null && $excludeAgentId > 0) {
        $sql .= " AND ca.id <> :excl";
        $params[':excl'] = $excludeAgentId;
    }
    $sql .= " GROUP BY ca.id";
    if ($enforceCap && $cap > 0) {
        $sql .= " HAVING pending_count < :cap";
        $params[':cap'] = $cap;
    }
    $sql .= " ORDER BY pending_count ASC, COALESCE(ca.last_assigned_at, '1970-01-01 00:00:00') ASC, ca.id ASC LIMIT 1";

    $stmt = $pdo->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, PDO::PARAM_INT);
    }
    $stmt->execute();
    $agent = $stmt->fetch(PDO::FETCH_ASSOC);
    return $agent ?: null;
}

/**
 * Assign any unassigned pending leads (`New` / `Assigned` with no agent) to online agents when auto-assign is ON.
 */
function assignUnassignedPendingLeadsToOnlineAgents(PDO $pdo, string $actorName = 'Auto Login Queue'): int {
    if (getCallLeadSetting($pdo, 'auto_assign_round_robin', '0') !== '1') {
        return 0;
    }

    $stmt = $pdo->query("
        SELECT id
        FROM call_leads
        WHERE lead_bucket = 'live'
          AND assigned_agent_id IS NULL
          AND status IN ('New', 'Assigned')
        ORDER BY COALESCE(last_message_at, created_at) ASC, id ASC
        LIMIT 200
    ");
    $leadIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $assigned = 0;

    foreach ($leadIds as $lid) {
        $nextAgent = pickNextRoundRobinAgent($pdo);
        if (!$nextAgent) {
            break;
        }
        $resName = assignCallLeadToAgent($pdo, (int)$lid, (int)$nextAgent['id'], $actorName);
        if ($resName !== null) {
            $assigned++;
        }
    }

    return $assigned;
}

/**
 * Mark a Call Agent online on login / active heartbeat and assign queued pending leads if auto-assign is ON.
 */
function markCallAgentOnline(PDO $pdo, int $agentId, bool $isLogin = false): int {
    ensureCallLeadsTables($pdo);
    if ($isLogin) {
        $pdo->prepare("
            UPDATE call_agents
            SET is_online = 1, last_seen_at = NOW(), last_login_at = NOW()
            WHERE id = :id
        ")->execute([':id' => $agentId]);
    } else {
        $pdo->prepare("
            UPDATE call_agents
            SET is_online = 1, last_seen_at = NOW()
            WHERE id = :id
        ")->execute([':id' => $agentId]);
    }

    return assignUnassignedPendingLeadsToOnlineAgents($pdo, 'Auto Round-Robin (Agent Online)');
}

/**
 * Mark a Call Agent offline on logout / admin action and roll over their pending (`New`/`Assigned`) leads
 * to other currently online agents, or to the unassigned queue if nobody is online.
 */
function markCallAgentOffline(PDO $pdo, int $agentId, string $reason = 'Agent signed out'): array {
    ensureCallLeadsTables($pdo);

    $aStmt = $pdo->prepare("SELECT id, full_name FROM call_agents WHERE id = :id LIMIT 1");
    $aStmt->execute([':id' => $agentId]);
    $agent = $aStmt->fetch(PDO::FETCH_ASSOC);
    $agentName = $agent['full_name'] ?? ('Agent #' . $agentId);

    $pdo->prepare("
        UPDATE call_agents
        SET is_online = 0, last_logout_at = NOW()
        WHERE id = :id
    ")->execute([':id' => $agentId]);

    $pStmt = $pdo->prepare("
        SELECT id
        FROM call_leads
        WHERE lead_bucket = 'live'
          AND assigned_agent_id = :aid
          AND status IN ('New', 'Assigned')
        ORDER BY id ASC
    ");
    $pStmt->execute([':aid' => $agentId]);
    $pendingIds = $pStmt->fetchAll(PDO::FETCH_COLUMN);

    $reassigned = 0;
    $queued = 0;
    $autoAssign = getCallLeadSetting($pdo, 'auto_assign_round_robin', '0') === '1';

    foreach ($pendingIds as $lid) {
        $leadId = (int)$lid;
        $nextAgent = $autoAssign ? pickNextRoundRobinAgent($pdo, $agentId) : null;

        if ($nextAgent) {
            $pdo->prepare("
                UPDATE call_leads
                SET assigned_agent_id = :new_aid,
                    assigned_at = NOW(),
                    status = 'Assigned',
                    updated_at = NOW()
                WHERE id = :lid
            ")->execute([':new_aid' => (int)$nextAgent['id'], ':lid' => $leadId]);

            $pdo->prepare("UPDATE call_agents SET last_assigned_at = NOW() WHERE id = :aid")
                ->execute([':aid' => (int)$nextAgent['id']]);

            appendCallLeadMessage($pdo, $leadId, [
                'direction'       => 'system',
                'message_type'    => 'assignment',
                'message_text'    => "Pending lead auto-reassigned from {$agentName} to {$nextAgent['full_name']} ({$reason})",
                'sender_name'     => 'Auto Rollover',
                'delivery_status' => 'logged',
            ]);
            $reassigned++;
        } else {
            $pdo->prepare("
                UPDATE call_leads
                SET assigned_agent_id = NULL,
                    assigned_at = NULL,
                    status = 'New',
                    updated_at = NOW()
                WHERE id = :lid
            ")->execute([':lid' => $leadId]);

            appendCallLeadMessage($pdo, $leadId, [
                'direction'       => 'system',
                'message_type'    => 'assignment',
                'message_text'    => "Pending lead moved to unassigned queue as {$agentName} went offline ({$reason})",
                'sender_name'     => 'Auto Rollover',
                'delivery_status' => 'logged',
            ]);
            $queued++;
        }
    }

    return [
        'total_pending' => count($pendingIds),
        'reassigned'    => $reassigned,
        'queued'        => $queued,
    ];
}

/**
 * Append a message or system log to call_lead_messages, deduplicating by wa_message_id when present.
 */
function appendCallLeadMessage(PDO $pdo, int $leadId, array $msgData): int {
    $waMsgId = !empty($msgData['wa_message_id']) ? trim((string)$msgData['wa_message_id']) : null;
    if ($waMsgId !== null) {
        $chk = $pdo->prepare("SELECT id FROM call_lead_messages WHERE wa_message_id = :wid LIMIT 1");
        $chk->execute([':wid' => $waMsgId]);
        $existingId = $chk->fetchColumn();
        if ($existingId) {
            return (int)$existingId;
        }
    }

    $stmt = $pdo->prepare("
        INSERT INTO call_lead_messages (
            lead_id, direction, wa_message_id, message_type, message_text,
            sender_name, delivery_status, raw_payload, created_at
        ) VALUES (
            :lead_id, :direction, :wa_message_id, :message_type, :message_text,
            :sender_name, :delivery_status, :raw_payload, :created_at
        )
    ");

    $stmt->execute([
        ':lead_id'         => $leadId,
        ':direction'       => $msgData['direction'] ?? 'inbound',
        ':wa_message_id'   => $waMsgId,
        ':message_type'    => $msgData['message_type'] ?? 'text',
        ':message_text'    => $msgData['message_text'] ?? '',
        ':sender_name'     => $msgData['sender_name'] ?? null,
        ':delivery_status' => $msgData['delivery_status'] ?? 'received',
        ':raw_payload'     => $msgData['raw_payload'] ?? null,
        ':created_at'      => $msgData['created_at'] ?? date('Y-m-d H:i:s'),
    ]);

    return (int)$pdo->lastInsertId();
}

/**
 * Assign a lead to an agent (or unassign when $agentId is null/0).
 */
function assignCallLeadToAgent(PDO $pdo, int $leadId, ?int $agentId, string $actorName = 'Admin'): ?string {
    $agentName = null;
    if ($agentId && $agentId > 0) {
        $aStmt = $pdo->prepare("SELECT id, full_name FROM call_agents WHERE id = :id LIMIT 1");
        $aStmt->execute([':id' => $agentId]);
        $agent = $aStmt->fetch(PDO::FETCH_ASSOC);
        if (!$agent) {
            return null;
        }
        $agentName = $agent['full_name'];

        $pdo->prepare("
            UPDATE call_leads
            SET assigned_agent_id = :aid,
                assigned_at = NOW(),
                status = CASE WHEN status = 'New' THEN 'Assigned' ELSE status END,
                updated_at = NOW()
            WHERE id = :lid
        ")->execute([':aid' => $agentId, ':lid' => $leadId]);

        $pdo->prepare("UPDATE call_agents SET last_assigned_at = NOW() WHERE id = :aid")
            ->execute([':aid' => $agentId]);

        appendCallLeadMessage($pdo, $leadId, [
            'direction'       => 'system',
            'message_type'    => 'assignment',
            'message_text'    => "Assigned to agent {$agentName} by {$actorName}",
            'sender_name'     => $actorName,
            'delivery_status' => 'logged',
        ]);
    } else {
        $pdo->prepare("
            UPDATE call_leads
            SET assigned_agent_id = NULL,
                assigned_at = NULL,
                status = CASE WHEN status = 'Assigned' THEN 'New' ELSE status END,
                updated_at = NOW()
            WHERE id = :lid
        ")->execute([':lid' => $leadId]);

        appendCallLeadMessage($pdo, $leadId, [
            'direction'       => 'system',
            'message_type'    => 'assignment',
            'message_text'    => "Lead unassigned by {$actorName}",
            'sender_name'     => $actorName,
            'delivery_status' => 'logged',
        ]);
        $agentName = '';
    }

    return $agentName;
}

/**
 * Create or update a lead cleanly (dedupes active WhatsApp/Website leads by normalized wa_phone or enquiry_id).
 */
function upsertCallLead(PDO $pdo, array $data): array {
    ensureCallLeadsTables($pdo);

    $leadBucket  = trim((string)($data['lead_bucket'] ?? 'live'));
    $source      = trim((string)($data['source'] ?? 'whatsapp'));
    $rawPhone    = trim((string)($data['phone'] ?? ''));
    $waPhone     = normalizeLeadPhone($rawPhone);
    $custName    = trim((string)($data['customer_name'] ?? ''));
    $cityArea    = trim((string)($data['city_area'] ?? ''));
    $campaignRef = !empty($data['campaign_ref']) ? trim((string)$data['campaign_ref']) : null;
    $messageText = trim((string)($data['message_text'] ?? ''));
    $waMsgId     = !empty($data['wa_message_id']) ? trim((string)$data['wa_message_id']) : null;
    $msgType     = trim((string)($data['message_type'] ?? 'text'));
    $rawPayload  = $data['raw_payload'] ?? null;
    $enquiryId   = !empty($data['enquiry_id']) ? (int)$data['enquiry_id'] : null;
    $priority    = in_array($data['priority'] ?? '', getCallLeadAllowedPriorities(), true) ? $data['priority'] : 'Normal';
    $createdAt   = !empty($data['created_at']) ? (string)$data['created_at'] : date('Y-m-d H:i:s');
    $msgAt       = !empty($data['last_message_at']) ? (string)$data['last_message_at'] : $createdAt;

    if ($waPhone === '') {
        throw new InvalidArgumentException('Valid phone number is required for lead.');
    }

    // Deduplicate inbound message ID early if already ingested
    if ($waMsgId !== null) {
        $dupStmt = $pdo->prepare("SELECT lead_id FROM call_lead_messages WHERE wa_message_id = :wid LIMIT 1");
        $dupStmt->execute([':wid' => $waMsgId]);
        $existingLeadId = $dupStmt->fetchColumn();
        if ($existingLeadId) {
            return ['lead_id' => (int)$existingLeadId, 'created' => false, 'deduplicated' => true];
        }
    }

    $existing = null;
    if ($enquiryId !== null && $enquiryId > 0) {
        $st = $pdo->prepare("SELECT * FROM call_leads WHERE enquiry_id = :eid LIMIT 1");
        $st->execute([':eid' => $enquiryId]);
        $existing = $st->fetch(PDO::FETCH_ASSOC);
    }
    if (!$existing) {
        $st = $pdo->prepare("SELECT * FROM call_leads WHERE lead_bucket = :lb AND wa_phone = :wp ORDER BY id DESC LIMIT 1");
        $st->execute([':lb' => $leadBucket, ':wp' => $waPhone]);
        $existing = $st->fetch(PDO::FETCH_ASSOC);
    }

    $created = false;
    $leadId  = 0;

    if ($existing) {
        $leadId = (int)$existing['id'];
        $newName = ($custName !== '' && ($existing['customer_name'] === '' || stripos($existing['customer_name'], 'WhatsApp Lead') === 0))
            ? $custName
            : $existing['customer_name'];
        $newCity = $cityArea !== '' ? $cityArea : $existing['city_area'];
        $newStatus = $existing['status'];
        if (in_array($newStatus, ['Closed', 'Not Interested'], true) && ($data['direction'] ?? 'inbound') === 'inbound') {
            $newStatus = !empty($existing['assigned_agent_id']) ? 'Follow-up' : 'New';
        }
        $unreadDelta = (($data['increment_unread'] ?? true) && ($data['direction'] ?? 'inbound') === 'inbound') ? 1 : 0;

        $pdo->prepare("
            UPDATE call_leads
            SET customer_name   = :name,
                city_area       = :city,
                last_message    = CASE WHEN :msg1 <> '' THEN :msg2 ELSE last_message END,
                last_message_at = CASE WHEN :msg3 <> '' THEN :msg_at ELSE last_message_at END,
                unread_count    = unread_count + :unread_delta,
                status          = :status,
                campaign_ref    = COALESCE(campaign_ref, :campaign_ref),
                enquiry_id      = COALESCE(enquiry_id, :enquiry_id),
                updated_at      = NOW()
            WHERE id = :id
        ")->execute([
            ':name'         => $newName,
            ':city'         => $newCity,
            ':msg1'         => $messageText,
            ':msg2'         => $messageText,
            ':msg3'         => $messageText,
            ':msg_at'       => $msgAt,
            ':unread_delta' => $unreadDelta,
            ':status'       => $newStatus,
            ':campaign_ref' => $campaignRef,
            ':enquiry_id'   => $enquiryId,
            ':id'           => $leadId,
        ]);
    } else {
        $created = true;
        $displayName = $custName !== '' ? $custName : ('WhatsApp Lead ' . substr($waPhone, -4));
        $requestedAgentId = !empty($data['assigned_agent_id']) ? (int)$data['assigned_agent_id'] : null;

        $pdo->prepare("
            INSERT INTO call_leads (
                lead_bucket, source, customer_name, phone, wa_phone, city_area, campaign_ref,
                last_message, last_message_at, unread_count, status, priority,
                assigned_agent_id, assigned_at, notes, enquiry_id, created_at
            ) VALUES (
                :lead_bucket, :source, :name, :phone, :wa_phone, :city_area, :campaign_ref,
                :last_message, :last_message_at, :unread_count, :status, :priority,
                NULL, NULL, :notes, :enquiry_id, :created_at
            )
        ")->execute([
            ':lead_bucket'     => $leadBucket,
            ':source'          => $source,
            ':name'            => $displayName,
            ':phone'           => $rawPhone !== '' ? $rawPhone : $waPhone,
            ':wa_phone'        => $waPhone,
            ':city_area'       => $cityArea,
            ':campaign_ref'    => $campaignRef,
            ':last_message'    => $messageText !== '' ? $messageText : null,
            ':last_message_at' => $messageText !== '' ? $msgAt : null,
            ':unread_count'    => ($data['increment_unread'] ?? true) ? 1 : 0,
            ':status'          => 'New',
            ':priority'        => $priority,
            ':notes'           => !empty($data['notes']) ? trim((string)$data['notes']) : null,
            ':enquiry_id'      => $enquiryId,
            ':created_at'      => $createdAt,
        ]);

        $leadId = (int)$pdo->lastInsertId();

        if ($requestedAgentId && $requestedAgentId > 0) {
            assignCallLeadToAgent($pdo, $leadId, $requestedAgentId, 'Admin');
        } elseif (!isset($data['skip_auto_assign']) || !$data['skip_auto_assign']) {
            if (getCallLeadSetting($pdo, 'auto_assign_round_robin', '0') === '1') {
                $nextAgent = pickNextRoundRobinAgent($pdo);
                if ($nextAgent) {
                    assignCallLeadToAgent($pdo, $leadId, (int)$nextAgent['id'], 'Auto Round-Robin');
                }
            }
        }
    }

    if ($messageText !== '') {
        appendCallLeadMessage($pdo, $leadId, [
            'direction'       => $data['direction'] ?? 'inbound',
            'wa_message_id'   => $waMsgId,
            'message_type'    => $msgType,
            'message_text'    => $messageText,
            'sender_name'     => $custName !== '' ? $custName : $waPhone,
            'delivery_status' => 'received',
            'raw_payload'     => is_string($rawPayload) ? $rawPayload : ($rawPayload !== null ? json_encode($rawPayload) : null),
            'created_at'      => $msgAt,
        ]);
    }

    return ['lead_id' => $leadId, 'created' => $created, 'deduplicated' => false];
}

/**
 * Sync existing website enquiries rows into call_leads if not already present.
 */
function syncWebsiteEnquiriesToCallLeads(PDO $pdo): int {
    ensureCallLeadsTables($pdo);
    ensureEnquiriesTable($pdo);

    $stmt = $pdo->query("
        SELECT e.*
        FROM enquiries e
        LEFT JOIN call_leads cl ON cl.enquiry_id = e.id
        WHERE cl.id IS NULL
        ORDER BY e.id ASC
        LIMIT 500
    ");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $synced = 0;

    foreach ($rows as $row) {
        $cityParts = array_filter([
            trim((string)($row['area'] ?? '')),
            trim((string)($row['taluka'] ?? '')),
            trim((string)($row['district'] ?? '')),
            trim((string)($row['state'] ?? '')),
        ]);
        $cityArea = implode(', ', $cityParts);
        $notesText = trim((string)($row['notes'] ?? ''));

        $res = upsertCallLead($pdo, [
            'source'           => 'website',
            'customer_name'    => $row['name'] ?? '',
            'phone'            => $row['phone'] ?? '',
            'city_area'        => $cityArea,
            'message_text'     => $notesText !== '' ? $notesText : ('Website enquiry from ' . ($cityArea ?: 'website')),
            'message_type'     => 'enquiry',
            'notes'            => $notesText,
            'enquiry_id'       => (int)$row['id'],
            'created_at'       => $row['created_at'] ?? date('Y-m-d H:i:s'),
            'last_message_at'  => $row['created_at'] ?? date('Y-m-d H:i:s'),
            'increment_unread' => false,
            'skip_auto_assign' => true,
        ]);
        if (!empty($res['lead_id'])) {
            $synced++;
        }
    }

    return $synced;
}

/**
 * Extract last 10 digits of a phone number for cross-table matching (+91 / 0 / spaces safe).
 */
function normalizePhoneLast10(string $phone): string {
    $digits = preg_replace('/[^0-9]/', '', $phone);
    if (strlen($digits) > 10) {
        return substr($digits, -10);
    }
    return $digits;
}

/**
 * Enrich leads with whether their phone number matches an existing registered Customer or Vendor.
 * Adds: `is_existing_user`, `user_type_badge` ('Existing' | 'New'), `matched_user_roles`, `matched_user_name`.
 */
function enrichCallLeadsWithUserMatch(PDO $pdo, array $leads): array {
    if (empty($leads)) {
        return $leads;
    }

    $last10List = [];
    foreach ($leads as $l) {
        $p1 = normalizePhoneLast10((string)($l['phone'] ?? ''));
        $p2 = normalizePhoneLast10((string)($l['wa_phone'] ?? ''));
        if (strlen($p1) >= 7) $last10List[$p1] = true;
        if (strlen($p2) >= 7) $last10List[$p2] = true;
    }

    $matchesByPhone = [];
    $uniquePhones = array_keys($last10List);

    if (!empty($uniquePhones)) {
        $placeholders = [];
        $params = [];
        foreach ($uniquePhones as $i => $phVal) {
            $key = ':p_' . $i;
            $placeholders[] = $key;
            $params[$key] = $phVal;
        }
        $inSql = implode(', ', $placeholders);

        // 1. Check registered Customers (`customers.phone_number`)
        try {
            $cSql = "
                SELECT full_name, phone_number
                FROM customers
                WHERE phone_number IS NOT NULL
                  AND TRIM(phone_number) <> ''
                  AND RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone_number), '+', ''), ' ', ''), '-', ''), '(', ''), 10) IN ({$inSql})
            ";
            $cStmt = $pdo->prepare($cSql);
            $cStmt->execute($params);
            foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $cRow) {
                $k = normalizePhoneLast10((string)($cRow['phone_number'] ?? ''));
                if ($k !== '') {
                    $matchesByPhone[$k]['roles']['Customer'] = true;
                    if (empty($matchesByPhone[$k]['name']) && !empty($cRow['full_name'])) {
                        $matchesByPhone[$k]['name'] = trim((string)$cRow['full_name']);
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('[Lead Customer Match Warning] ' . $e->getMessage());
        }

        // 2. Check registered Vendors (`vendors.phone` / `vendors.mobile_number`)
        try {
            $vSql = "
                SELECT full_name, business_name, phone, mobile_number
                FROM vendors
                WHERE (
                    phone IS NOT NULL AND TRIM(phone) <> ''
                    AND RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), '+', ''), ' ', ''), '-', ''), '(', ''), 10) IN ({$inSql})
                ) OR (
                    mobile_number IS NOT NULL AND TRIM(mobile_number) <> ''
                    AND RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(mobile_number), '+', ''), ' ', ''), '-', ''), '(', ''), 10) IN ({$inSql})
                )
            ";
            $vStmt = $pdo->prepare($vSql);
            $vStmt->execute($params);
            foreach ($vStmt->fetchAll(PDO::FETCH_ASSOC) as $vRow) {
                $vName = trim((string)($vRow['business_name'] ?: $vRow['full_name'] ?: ''));
                foreach (['phone', 'mobile_number'] as $col) {
                    $k = normalizePhoneLast10((string)($vRow[$col] ?? ''));
                    if ($k !== '' && isset($last10List[$k])) {
                        $matchesByPhone[$k]['roles']['Vendor'] = true;
                        if (empty($matchesByPhone[$k]['name']) && $vName !== '') {
                            $matchesByPhone[$k]['name'] = $vName;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('[Lead Vendor Match Warning] ' . $e->getMessage());
        }
    }

    foreach ($leads as &$lead) {
        $p1 = normalizePhoneLast10((string)($lead['phone'] ?? ''));
        $p2 = normalizePhoneLast10((string)($lead['wa_phone'] ?? ''));
        $hit = $matchesByPhone[$p1] ?? ($matchesByPhone[$p2] ?? null);
        $roles = !empty($hit['roles']) ? array_keys($hit['roles']) : [];
        $isExisting = !empty($roles);

        $lead['is_existing_user']   = $isExisting;
        $lead['user_type_badge']    = $isExisting ? 'Existing' : 'New';
        $lead['matched_user_roles'] = $roles;
        $lead['matched_user_name']  = $hit['name'] ?? null;
    }
    unset($lead);

    return $leads;
}
