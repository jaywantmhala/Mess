<?php
/**
 * Notification Retention & New-User Cutoff Helper
 *
 * Enforces two policies across customer, vendor, and admin notification endpoints:
 * 1. Automatic 7-day retention: notifications and read receipts older than 7 days
 *    are deleted from storage and never returned in feeds.
 * 2. New-user isolation: a user never sees notifications created before their
 *    account's `created_at` timestamp.
 */

if (!defined('NOTIFICATION_RETENTION_DAYS')) {
    define('NOTIFICATION_RETENTION_DAYS', 7);
}

if (!function_exists('purgeExpiredNotifications')) {
    /**
     * Deletes notification records and read receipts older than `$days` days.
     */
    function purgeExpiredNotifications(PDO $pdo, int $days = NOTIFICATION_RETENTION_DAYS): array
    {
        $days = max(1, $days);
        $cutoff = date('Y-m-d H:i:s', strtotime("-{$days} days"));
        $cutoffDate = date('Y-m-d', strtotime("-{$days} days"));
        $deleted = [
            'admin_notifications'     => 0,
            'user_notifications'      => 0,
            'user_notification_reads' => 0,
            'daily_reminder_logs'     => 0,
        ];

        $queries = [
            'admin_notifications'     => ["DELETE FROM admin_notifications WHERE created_at < ?", [$cutoff]],
            'user_notifications'      => ["DELETE FROM user_notifications WHERE created_at < ?", [$cutoff]],
            'user_notification_reads' => ["DELETE FROM user_notification_reads WHERE read_at < ?", [$cutoff]],
            'daily_reminder_logs'     => ["DELETE FROM daily_reminder_logs WHERE reminder_date < ?", [$cutoffDate]],
        ];

        foreach ($queries as $key => [$sql, $params]) {
            try {
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $deleted[$key] = $stmt->rowCount();
            } catch (Throwable $e) {
                // Table may not exist yet on fresh installations; skip silently.
            }
        }

        return $deleted;
    }
}

if (!function_exists('purgeExpiredNotificationsThrottled')) {
    /**
     * Runs 7-day auto-cleanup at most once every 15 minutes during API traffic
     * so read endpoints stay fast while keeping storage clean automatically.
     */
    function purgeExpiredNotificationsThrottled(PDO $pdo, int $days = NOTIFICATION_RETENTION_DAYS): void
    {
        $stampFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'hungrily_notif_purge.stamp';
        $now = time();
        $lastRun = @filemtime($stampFile);
        if ($lastRun !== false && ($now - $lastRun) < 900) {
            return;
        }
        @touch($stampFile, $now);
        purgeExpiredNotifications($pdo, $days);
    }
}

if (!function_exists('getNotificationMinCreatedAt')) {
    /**
     * Computes the earliest notification timestamp visible to a user:
     * max(now - 7 days, user.created_at).
     * Guarantees new users never receive pre-signup notifications and nothing
     * older than 7 days is ever returned.
     */
    function getNotificationMinCreatedAt(
        PDO $pdo,
        string $userTable,
        int $userId,
        int $days = NOTIFICATION_RETENTION_DAYS
    ): string {
        $days = max(1, $days);
        $retentionCutoffTs = strtotime("-{$days} days");
        $effectiveTs = $retentionCutoffTs;

        $allowedTables = ['customers', 'vendors', 'drivers'];
        if ($userId > 0 && in_array($userTable, $allowedTables, true)) {
            try {
                $stmt = $pdo->prepare("SELECT created_at FROM `{$userTable}` WHERE id = ? LIMIT 1");
                $stmt->execute([$userId]);
                $createdAtStr = $stmt->fetchColumn();
                if (!empty($createdAtStr)) {
                    $userTs = strtotime((string)$createdAtStr);
                    if ($userTs !== false && $userTs > $effectiveTs) {
                        $effectiveTs = $userTs;
                    }
                }
            } catch (Throwable $e) {
                // Fall back to retention cutoff if lookup fails.
            }
        }

        return date('Y-m-d H:i:s', $effectiveTs);
    }
}
