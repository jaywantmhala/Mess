<?php
/**
 * subscription_helper.php
 * Shared helpers for subscription plan filtering, +1 complementary meal tracking,
 * and last-meal vendor locking rules.
 */

if (!function_exists('ensureComplementaryMealSchema')) {
    /**
     * Ensures required columns for complementary meal tracking exist on
     * customer_subscriptions and orders. Must be called outside active transactions.
     */
    function ensureComplementaryMealSchema(PDO $pdo): void
    {
        static $ensured = false;
        if ($ensured) {
            return;
        }
        $ensured = true;

        try {
            $subCols = $pdo->query("SHOW COLUMNS FROM customer_subscriptions")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('complementary_meals_remaining', $subCols, true)) {
                $pdo->exec("ALTER TABLE `customer_subscriptions` ADD COLUMN `complementary_meals_remaining` TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `completed_deliveries`");
            }
            if (!in_array('complementary_locked_vendor_id', $subCols, true)) {
                $pdo->exec("ALTER TABLE `customer_subscriptions` ADD COLUMN `complementary_locked_vendor_id` INT UNSIGNED DEFAULT NULL AFTER `complementary_meals_remaining`");
            }
            if (!in_array('complementary_locked_hotel_id', $subCols, true)) {
                $pdo->exec("ALTER TABLE `customer_subscriptions` ADD COLUMN `complementary_locked_hotel_id` INT UNSIGNED DEFAULT NULL AFTER `complementary_locked_vendor_id`");
            }
            if (!in_array('complementary_locked_hotel_name', $subCols, true)) {
                $pdo->exec("ALTER TABLE `customer_subscriptions` ADD COLUMN `complementary_locked_hotel_name` VARCHAR(255) DEFAULT NULL AFTER `complementary_locked_hotel_id`");
            }
        } catch (Throwable $e) {
            error_log("ensureComplementaryMealSchema (customer_subscriptions): " . $e->getMessage());
        }

        try {
            $ordCols = $pdo->query("SHOW COLUMNS FROM orders")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('is_complementary_meal', $ordCols, true)) {
                $pdo->exec("ALTER TABLE `orders` ADD COLUMN `is_complementary_meal` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_subscription_order`");
            }
            if (!in_array('delivery_counted', $ordCols, true)) {
                $pdo->exec("ALTER TABLE `orders` ADD COLUMN `delivery_counted` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_complementary_meal`");
            }
        } catch (Throwable $e) {
            error_log("ensureComplementaryMealSchema (orders): " . $e->getMessage());
        }
    }
}

if (!function_exists('isExcludedSubscriptionPlan')) {
    /**
     * Returns true if a plan is the discontinued 15-day plan.
     */
    function isExcludedSubscriptionPlan(array $plan): bool
    {
        $duration = (int)($plan['duration'] ?? 0);
        if ($duration === 15) {
            return true;
        }
        $name = (string)($plan['plan_name'] ?? '');
        return preg_match('/\b15\s*-?\s*day/i', $name) === 1;
    }
}

if (!function_exists('getEffectivePlanTotalDeliveries')) {
    /**
     * Returns total deliveries including +1 complementary meal.
     */
    function getEffectivePlanTotalDeliveries(int $baseTotalDeliveries): int
    {
        return max(1, $baseTotalDeliveries) + 1;
    }
}

if (!function_exists('enrichPlansWithComplementaryMetadata')) {
    /**
     * Filters out discontinued 15-day plans and annotates remaining plans with
     * complementary meal metadata.
     */
    function enrichPlansWithComplementaryMetadata(array $plans): array
    {
        $filtered = [];
        foreach ($plans as $plan) {
            if (isExcludedSubscriptionPlan($plan)) {
                continue;
            }
            $baseDeliveries = (int)($plan['total_deliveries'] ?? 0);
            $plan['complementary_meals'] = 1;
            $plan['base_total_deliveries'] = $baseDeliveries;
            $plan['effective_total_deliveries'] = getEffectivePlanTotalDeliveries($baseDeliveries);
            $plan['complementary_meal_note'] = '1 Meal Complementary (served FREE as your last meal from your previous order\'s vendor)';
            $filtered[] = $plan;
        }
        return $filtered;
    }
}

if (!function_exists('getActiveSubscriptionRow')) {
    /**
     * Fetches the customer's active, unexpired subscription with remaining deliveries.
     */
    function getActiveSubscriptionRow(PDO $pdo, int $customerId, bool $forUpdate = false): ?array
    {
        ensureComplementaryMealSchema($pdo);
        $lockSql = $forUpdate ? ' FOR UPDATE' : '';
        $stmt = $pdo->prepare("
            SELECT id, customer_id, plan_id, status, remaining_deliveries, total_deliveries,
                   completed_deliveries, start_date, end_date,
                   COALESCE(complementary_meals_remaining, 1) AS complementary_meals_remaining,
                   complementary_locked_vendor_id,
                   complementary_locked_hotel_id,
                   complementary_locked_hotel_name
            FROM customer_subscriptions
            WHERE customer_id = ?
              AND status = 'ACTIVE'
              AND end_date >= CURDATE()
              AND remaining_deliveries > 0
            ORDER BY id DESC
            LIMIT 1{$lockSql}
        ");
        $stmt->execute([$customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}

if (!function_exists('resolveComplementaryMealState')) {
    /**
     * Resolves whether the customer's next subscription order is the final
     * complementary meal and which vendor it is locked to.
     */
    function resolveComplementaryMealState(PDO $pdo, int $customerId, ?array $subscription): array
    {
        $default = [
            'is_complementary_meal_next'    => false,
            'complementary_meals_remaining' => 0,
            'locked_vendor_id'              => null,
            'locked_hotel_id'               => null,
            'locked_hotel_name'             => null,
        ];

        if (!$subscription) {
            return $default;
        }

        $compRemaining = (int)($subscription['complementary_meals_remaining'] ?? 1);
        $remDeliveries = (int)($subscription['remaining_deliveries'] ?? 0);
        $isComplementaryNext = ($compRemaining > 0 && $remDeliveries === 1);

        $lockedVendorId  = !empty($subscription['complementary_locked_vendor_id'])
            ? (int)$subscription['complementary_locked_vendor_id']
            : null;
        $lockedHotelId   = !empty($subscription['complementary_locked_hotel_id'])
            ? (int)$subscription['complementary_locked_hotel_id']
            : null;
        $lockedHotelName = !empty($subscription['complementary_locked_hotel_name'])
            ? (string)$subscription['complementary_locked_hotel_name']
            : null;

        // Backfill lock from the immediately preceding non-cancelled meal order if needed
        if ($isComplementaryNext && $lockedVendorId === null) {
            $subId = (int)$subscription['id'];
            $prevStmt = $pdo->prepare("
                SELECT o.hotel_id, h.vendor_id, h.hotel_name
                FROM orders o
                JOIN hotels h ON h.id = o.hotel_id
                WHERE o.customer_id = ?
                  AND o.subscription_id = ?
                  AND o.status != 'cancelled'
                  AND COALESCE(o.is_complementary_meal, 0) = 0
                ORDER BY o.order_id DESC
                LIMIT 1
            ");
            $prevStmt->execute([$customerId, $subId]);
            $prevOrder = $prevStmt->fetch(PDO::FETCH_ASSOC);

            if (!$prevOrder && !empty($subscription['start_date'])) {
                $fallbackStmt = $pdo->prepare("
                    SELECT o.hotel_id, h.vendor_id, h.hotel_name
                    FROM orders o
                    JOIN hotels h ON h.id = o.hotel_id
                    WHERE o.customer_id = ?
                      AND DATE(o.created_at) >= ?
                      AND o.status != 'cancelled'
                      AND COALESCE(o.is_complementary_meal, 0) = 0
                    ORDER BY o.order_id DESC
                    LIMIT 1
                ");
                $fallbackStmt->execute([$customerId, $subscription['start_date']]);
                $prevOrder = $fallbackStmt->fetch(PDO::FETCH_ASSOC);
            }

            if ($prevOrder) {
                $lockedVendorId  = (int)$prevOrder['vendor_id'];
                $lockedHotelId   = (int)$prevOrder['hotel_id'];
                $lockedHotelName = (string)$prevOrder['hotel_name'];
            }
        }

        return [
            'is_complementary_meal_next'    => $isComplementaryNext,
            'complementary_meals_remaining' => $compRemaining,
            'locked_vendor_id'              => $isComplementaryNext ? $lockedVendorId : null,
            'locked_hotel_id'               => $isComplementaryNext ? $lockedHotelId : null,
            'locked_hotel_name'             => $isComplementaryNext ? $lockedHotelName : null,
        ];
    }
}

if (!function_exists('validateComplementaryVendorAccess')) {
    /**
     * Checks whether the customer is permitted to order from $targetHotelId.
     * Restricts ordering strictly to the locked vendor ONLY on the complementary meal.
     */
    function validateComplementaryVendorAccess(PDO $pdo, int $customerId, int $targetHotelId): array
    {
        $sub = getActiveSubscriptionRow($pdo, $customerId, false);
        $comp = resolveComplementaryMealState($pdo, $customerId, $sub);

        $hStmt = $pdo->prepare("SELECT id, vendor_id, hotel_name FROM hotels WHERE id = ? LIMIT 1");
        $hStmt->execute([$targetHotelId]);
        $hotel = $hStmt->fetch(PDO::FETCH_ASSOC);

        if (!$hotel) {
            return [
                'allowed' => true,
                'sub'     => $sub,
                'comp'    => $comp,
                'hotel'   => null,
                'message' => '',
            ];
        }

        if ($comp['is_complementary_meal_next'] && $comp['locked_vendor_id'] !== null) {
            if ((int)$hotel['vendor_id'] !== (int)$comp['locked_vendor_id']) {
                $lockedName = $comp['locked_hotel_name'] ?: 'your previous vendor';
                return [
                    'allowed' => false,
                    'sub'     => $sub,
                    'comp'    => $comp,
                    'hotel'   => $hotel,
                    'message' => "Your last meal is a Complementary Meal and can only be ordered from {$lockedName} (same vendor as your previous meal order).",
                ];
            }
        }

        return [
            'allowed' => true,
            'sub'     => $sub,
            'comp'    => $comp,
            'hotel'   => $hotel,
            'message' => '',
        ];
    }
}
