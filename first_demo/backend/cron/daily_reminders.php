<?php
/**
 * Daily Scheduled Meal & Menu Reminder Cron Job (IST)
 *
 * Schedule (Asia/Kolkata):
 * - 07:30 AM: Vendor Lunch Menu Update Reminder   (`vendor_morning_menu`)
 * - 08:00 AM: Customer Lunch Order Reminder       (`customer_morning_order`)
 * - 02:30 PM: Vendor Dinner Menu Update Reminder  (`vendor_afternoon_menu`)
 * - 03:00 PM: Customer Dinner Order Reminder      (`customer_afternoon_order`)
 *
 * Designed for idempotent execution via GitHub Actions cron, Hostinger cron,
 * or HTTP `GET|POST /api/cron/daily-reminders`.
 * Each slot uses a 2.5-hour (150-minute) grace window (absorbing scheduler queue delays)
 * and a UNIQUE (reminder_date, slot_key) lock table (`daily_reminder_logs`) so notifications
 * are never sent twice on the same day.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/fcm.php';
require_once __DIR__ . '/../helpers/notification_retention_helper.php';
if (file_exists(__DIR__ . '/../helpers/ably.php')) {
    require_once __DIR__ . '/../helpers/ably.php';
}

date_default_timezone_set('Asia/Kolkata');

$isCli = (php_sapi_name() === 'cli');
if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');
}

/**
 * Returns the 4 configured daily reminder slots in IST.
 */
function getDailyReminderSlots(): array {
    return [
        'vendor_morning_menu' => [
            'role'         => 'vendor',
            'target'       => 'vendors',
            'meal_slot'    => 'Lunch',
            'schedule_ist' => '07:30',
            'start_min'    => 7 * 60 + 30,
            'end_min'      => 10 * 60 + 0,
            'title'        => "Update Today's Lunch Menu",
            'body'         => 'Good morning! Please update your Lunch tiffin menu by 7:30 AM so customers can place orders on time.',
            'click_action' => 'OPEN_VENDOR_MENU',
        ],
        'customer_morning_order' => [
            'role'         => 'customer',
            'target'       => 'customers',
            'meal_slot'    => 'Lunch',
            'schedule_ist' => '08:00',
            'start_min'    => 8 * 60 + 0,
            'end_min'      => 10 * 60 + 30,
            'title'        => 'Order Your Lunch Tiffin Now!',
            'body'         => 'Fresh Lunch menus are live! Place your Lunch order now for timely delivery.',
            'click_action' => 'OPEN_HOME',
        ],
        'vendor_afternoon_menu' => [
            'role'         => 'vendor',
            'target'       => 'vendors',
            'meal_slot'    => 'Dinner',
            'schedule_ist' => '14:30',
            'start_min'    => 14 * 60 + 30,
            'end_min'      => 17 * 60 + 0,
            'title'        => "Update Today's Dinner Menu",
            'body'         => 'Afternoon reminder! Please update your Dinner tiffin menu by 2:30 PM so customers can place orders on time.',
            'click_action' => 'OPEN_VENDOR_MENU',
        ],
        'customer_afternoon_order' => [
            'role'         => 'customer',
            'target'       => 'customers',
            'meal_slot'    => 'Dinner',
            'schedule_ist' => '15:00',
            'start_min'    => 15 * 60 + 0,
            'end_min'      => 17 * 60 + 30,
            'title'        => 'Order Your Dinner Tiffin Now!',
            'body'         => 'Fresh Dinner menus are ready! Place your Dinner order now before the rush.',
            'click_action' => 'OPEN_HOME',
        ],
    ];
}

/**
 * Ensures the daily reminder idempotency table exists.
 */
function ensureDailyReminderSchema(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `daily_reminder_logs` (
            `id`              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `reminder_date`   DATE NOT NULL,
            `slot_key`        VARCHAR(50) NOT NULL,
            `role`            VARCHAR(20) NOT NULL,
            `meal_slot`       VARCHAR(20) NOT NULL,
            `tokens_targeted` INT NOT NULL DEFAULT 0,
            `sent_count`      INT NOT NULL DEFAULT 0,
            `created_at`      DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uq_reminder_date_slot` (`reminder_date`, `slot_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/**
 * Collects unique recipient FCM tokens for the given reminder slot.
 * For customer slots, skips customers who already have a non-cancelled order for that meal today.
 */
function fetchReminderRecipientTokens(PDO $pdo, array $slotConfig, string $todayIst): array {
    if ($slotConfig['role'] === 'vendor') {
        $stmt = $pdo->query("
            SELECT DISTINCT v.fcm_token
            FROM vendors v
            WHERE (v.is_active = 1 OR v.is_active IS NULL)
              AND (v.status = 'active' OR v.status IS NULL)
              AND v.fcm_token IS NOT NULL
              AND TRIM(v.fcm_token) != ''
        ");
        return array_values(array_unique(array_filter($stmt->fetchAll(PDO::FETCH_COLUMN))));
    }

    $stmt = $pdo->prepare("
        SELECT DISTINCT c.fcm_token
        FROM customers c
        WHERE c.fcm_token IS NOT NULL
          AND TRIM(c.fcm_token) != ''
          AND NOT EXISTS (
              SELECT 1
              FROM orders o
              WHERE o.customer_id = c.id
                AND o.meal_type = ?
                AND DATE(o.created_at) = ?
                AND LOWER(COALESCE(o.status, '')) NOT IN ('cancelled', 'canceled', 'rejected', 'failed')
          )
    ");
    $stmt->execute([$slotConfig['meal_slot'], $todayIst]);
    return array_values(array_unique(array_filter($stmt->fetchAll(PDO::FETCH_COLUMN))));
}

/**
 * Dispatches one reminder slot atomically (locked per IST date + slot_key).
 */
function dispatchReminderSlot(PDO $pdo, string $slotKey, array $slotConfig, string $todayIst, bool $force = false): array {
    if ($force) {
        $claimStmt = $pdo->prepare("
            INSERT INTO daily_reminder_logs (reminder_date, slot_key, role, meal_slot, tokens_targeted, sent_count)
            VALUES (?, ?, ?, ?, 0, 0)
            ON DUPLICATE KEY UPDATE
                tokens_targeted = 0,
                sent_count = 0,
                created_at = CURRENT_TIMESTAMP
        ");
        $claimStmt->execute([$todayIst, $slotKey, $slotConfig['role'], $slotConfig['meal_slot']]);
    } else {
        $claimStmt = $pdo->prepare("
            INSERT IGNORE INTO daily_reminder_logs (reminder_date, slot_key, role, meal_slot, tokens_targeted, sent_count)
            VALUES (?, ?, ?, ?, 0, 0)
        ");
        $claimStmt->execute([$todayIst, $slotKey, $slotConfig['role'], $slotConfig['meal_slot']]);
        if ($claimStmt->rowCount() === 0) {
            return [
                'slot'            => $slotKey,
                'status'          => 'already_sent',
                'schedule_ist'    => $slotConfig['schedule_ist'],
                'tokens_targeted' => 0,
                'sent_count'      => 0,
            ];
        }
    }

    $tokens = fetchReminderRecipientTokens($pdo, $slotConfig, $todayIst);
    $tokenCount = count($tokens);

    $logId = 0;
    try {
        $insAdmin = $pdo->prepare("
            INSERT INTO admin_notifications (title, body, target, state, district, taluka, target_count, click_action, image_url, created_at)
            VALUES (?, ?, ?, NULL, NULL, NULL, ?, ?, NULL, NOW())
        ");
        $insAdmin->execute([
            $slotConfig['title'],
            $slotConfig['body'],
            $slotConfig['target'],
            $tokenCount,
            $slotConfig['click_action'],
        ]);
        $logId = (int)$pdo->lastInsertId();
    } catch (Exception $e) {
        error_log("daily_reminders admin_notifications insert warning ($slotKey): " . $e->getMessage());
    }

    $extraData = [
        'event'           => 'ADMIN_BROADCAST',
        'type'            => 'daily_reminder',
        'slot'            => $slotKey,
        'meal_slot'       => $slotConfig['meal_slot'],
        'target'          => $slotConfig['target'],
        'id'              => $logId,
        'notification_id' => $logId > 0 ? ('admin_' . $logId) : ('reminder_' . $slotKey . '_' . $todayIst),
        'click_action'    => $slotConfig['click_action'],
        'title'           => $slotConfig['title'],
        'body'            => $slotConfig['body'],
        'timestamp'       => date('Y-m-d H:i:s'),
    ];

    $sentCount = 0;
    if ($tokenCount > 0) {
        $sentCount = FcmHelper::sendBatchNotifications($tokens, $slotConfig['title'], $slotConfig['body'], $extraData);
    }

    if ($logId > 0 && $sentCount > 0) {
        $upAdmin = $pdo->prepare("UPDATE admin_notifications SET target_count = ? WHERE id = ?");
        $upAdmin->execute([$sentCount, $logId]);
    }

    $updLog = $pdo->prepare("
        UPDATE daily_reminder_logs
        SET tokens_targeted = ?, sent_count = ?
        WHERE reminder_date = ? AND slot_key = ?
    ");
    $updLog->execute([$tokenCount, $sentCount, $todayIst, $slotKey]);

    if (class_exists('AblyHelper')) {
        AblyHelper::publish('ADMIN_BROADCAST', $extraData);
    }

    return [
        'slot'            => $slotKey,
        'status'          => 'sent',
        'role'            => $slotConfig['role'],
        'meal_slot'       => $slotConfig['meal_slot'],
        'schedule_ist'    => $slotConfig['schedule_ist'],
        'tokens_targeted' => $tokenCount,
        'sent_count'      => $sentCount,
    ];
}

try {
    $pdo = getDBConnection();
    ensureDailyReminderSchema($pdo);
    $purgedCounts = purgeExpiredNotifications($pdo);

    $todayIst = date('Y-m-d');
    $nowHour = (int)date('G');
    $nowMin = (int)date('i');
    $currentMinOfDay = $nowHour * 60 + $nowMin;

    $requestedSlot = null;
    $force = false;

    if ($isCli && !empty($argv)) {
        foreach ($argv as $arg) {
            if (strpos($arg, '--slot=') === 0) {
                $requestedSlot = trim(substr($arg, 7));
            } elseif ($arg === '--force') {
                $force = true;
            }
        }
    } else {
        $requestedSlot = isset($_GET['slot']) ? trim((string)$_GET['slot']) : null;
    }

    $slots = getDailyReminderSlots();
    $results = [];

    foreach ($slots as $slotKey => $slotConfig) {
        if ($requestedSlot !== null && $requestedSlot !== '' && $requestedSlot !== $slotKey) {
            continue;
        }

        $inWindow = ($currentMinOfDay >= $slotConfig['start_min'] && $currentMinOfDay <= $slotConfig['end_min']);
        if (!$inWindow && !($isCli && $force)) {
            $results[] = [
                'slot'         => $slotKey,
                'status'       => 'outside_window',
                'schedule_ist' => $slotConfig['schedule_ist'],
            ];
            continue;
        }

        $results[] = dispatchReminderSlot($pdo, $slotKey, $slotConfig, $todayIst, $isCli && $force);
    }

    $payload = [
        'status'        => true,
        'ist_date'      => $todayIst,
        'ist_time'      => date('H:i:s'),
        'purged_older'  => $purgedCounts,
        'results'       => $results,
    ];

    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
} catch (Throwable $e) {
    error_log('daily_reminders cron error: ' . $e->getMessage());
    if (!$isCli) {
        http_response_code(500);
    }
    echo json_encode([
        'status'  => false,
        'message' => $e->getMessage(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
}
