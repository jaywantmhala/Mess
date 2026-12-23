<?php
/**
 * subscription_helper.php
 * Shared helpers for subscription plan filtering, complementary meal rules
 * (30-day plans grant +1 complementary meal; <28-day short trial plans grant 0),
 * and last-meal vendor locking.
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
     * Returns true ONLY for the discontinued 15-day plan.
     * Monthly / 28-31+ day plans with 15 meals/deliveries per month (e.g. 30 days, 15 meals)
     * are valid monthly plans and must NEVER be excluded.
     */
    function isExcludedSubscriptionPlan(array $plan): bool
    {
        $duration        = (int)($plan['base_duration'] ?? $plan['duration'] ?? 0);
        $totalDeliveries = (int)($plan['base_total_deliveries'] ?? $plan['total_deliveries'] ?? 0);
        $name            = (string)($plan['plan_name'] ?? '');

        if ($duration >= 28) {
            return false;
        }
        // Only exclude the legacy discontinued 15-day / 15-meal plan; allow short meal packs (e.g. 2 or 7 meals) with 15-day validity
        if ($duration === 15 && ($totalDeliveries === 15 || preg_match('/\b15\s*-?\s*day/i', $name) === 1)) {
            return true;
        }
        if ($duration <= 0 && $totalDeliveries === 15) {
            return true;
        }
        return preg_match('/\b15\s*-?\s*day/i', $name) === 1 && ($totalDeliveries === 15 || $duration <= 0);
    }
}

if (!function_exists('getEffectivePlanTotalDeliveries')) {
    /**
     * Returns total deliveries including any complementary meals (+1 by default).
     */
    function getEffectivePlanTotalDeliveries(int $baseTotalDeliveries, int $complementaryMeals = 1): int
    {
        return max(1, $baseTotalDeliveries) + max(0, $complementaryMeals);
    }
}

if (!function_exists('getPlanComplementaryMealCount')) {
    /**
     * Returns complementary meals granted by a plan:
     * Short-term trial plans (2 days, 7 days, < 28 days) get 0 complementary meals;
     * 30-day (monthly) & longer plans get 1 complementary meal.
     */
    function getPlanComplementaryMealCount(array $plan): int
    {
        if (isShortTrialPlan($plan)) {
            return 0;
        }
        return 1;
    }
}

if (!function_exists('getCalendarMonthDays')) {
    /**
     * Returns the exact calendar days (28, 29, 30, or 31) in the month of $referenceDate (default: today).
     */
    function getCalendarMonthDays(?string $referenceDate = null): int
    {
        $ts = ($referenceDate !== null && $referenceDate !== '')
            ? strtotime($referenceDate)
            : time();
        if ($ts === false) {
            $ts = time();
        }
        return (int)date('t', $ts);
    }
}

if (!function_exists('isCalendarMonthlyPlan')) {
    /**
     * Returns true if a plan has admin-configured base duration of 30 days (1 calendar month).
     */
    function isCalendarMonthlyPlan(array $plan): bool
    {
        $baseDuration = (int)($plan['base_duration'] ?? $plan['duration'] ?? 0);
        return $baseDuration === 30;
    }
}

if (!function_exists('isShortTrialPlan')) {
    /**
     * Returns true if a plan is a short-term plan (< 30 days, e.g. 2, 3, or 7 Days).
     * Calendar-monthly plans (base_duration = 30) are never classified as short trial plans,
     * even in 28/29-day February months.
     */
    function isShortTrialPlan(array $plan): bool
    {
        if (isCalendarMonthlyPlan($plan)) {
            return false;
        }
        $duration = (int)($plan['base_duration'] ?? $plan['duration'] ?? 0);
        if ($duration > 0) {
            return $duration < 28;
        }
        $totalDeliveries = (int)($plan['base_total_deliveries'] ?? $plan['total_deliveries'] ?? 0);
        if ($totalDeliveries > 0 && $totalDeliveries < 28) {
            return true;
        }
        $name = (string)($plan['plan_name'] ?? '');
        return preg_match('/\b(2|3|5|7|10|14|15)\s*-?\s*day/i', $name) === 1;
    }
}

if (!function_exists('getEffectivePlanValidityDays')) {
    /**
     * Returns effective validity days for a plan:
     * - 30-day plans connect to the purchase/reference calendar month (28/29 in Feb, 30, or 31 in Jan/Mar/etc.).
     * - Short-term plans (2, 3, 7 days, etc.) and custom plans use their exact admin-configured duration.
     */
    function getEffectivePlanValidityDays(array $plan, ?string $referenceDate = null): int
    {
        $duration = (int)($plan['base_duration'] ?? $plan['duration'] ?? 0);
        if ($duration === 30) {
            return getCalendarMonthDays($referenceDate);
        }
        return $duration > 0 ? $duration : getCalendarMonthDays($referenceDate);
    }
}

if (!function_exists('resolveEffectivePlanBaseDeliveries')) {
    /**
     * Resolves base paid deliveries (before +1 complementary meal) for a plan.
     * When a 30-day calendar-monthly plan has daily-matched deliveries (30, 60, etc.),
     * scales deliveries to match the calendar month's day count (e.g., 28 in Feb, 31 in Mar).
     */
    function resolveEffectivePlanBaseDeliveries(array $plan, ?string $referenceDate = null): int
    {
        $baseDuration  = (int)($plan['base_duration'] ?? $plan['duration'] ?? 0);
        $rawDeliveries = (int)($plan['base_total_deliveries'] ?? $plan['total_deliveries'] ?? 0);
        $deliveries    = max(1, $rawDeliveries > 0 ? $rawDeliveries : ($baseDuration > 0 ? $baseDuration : 30));

        if ($baseDuration === 30 && ($deliveries % 30 === 0)) {
            $calendarDays    = getCalendarMonthDays($referenceDate);
            $mealsMultiplier = max(1, (int)($deliveries / 30));
            return $calendarDays * $mealsMultiplier;
        }

        return $deliveries;
    }
}

if (!function_exists('getCustomerMonthlyShortPlanStatus')) {
    /**
     * Checks whether the customer has already purchased a 2-day or 7-day (< 30 days)
     * plan in the current calendar month. Only 1 short plan is allowed per month;
     * subsequent plans in the same month must be >= 30 days.
     */
    function getCustomerMonthlyShortPlanStatus(PDO $pdo, int $customerId): array
    {
        $nextMonthStart = date('Y-m-01', strtotime('first day of next month'));
        $nextMonthLabel = date('d M Y', strtotime('first day of next month'));

        $default = [
            'short_plan_used_this_month' => false,
            'monthly_only_required'      => false,
            'used_short_plan_name'       => null,
            'used_short_plan_duration'   => null,
            'used_short_plan_date'       => null,
            'eligible_from_next_month'   => $nextMonthStart,
            'restriction_message'        => null,
        ];

        if ($customerId <= 0) {
            return $default;
        }

        try {
            $stmt = $pdo->prepare("
                SELECT cs.id, cs.plan_id, cs.start_date, cs.end_date, cs.created_at,
                       COALESCE(p.plan_name, sp.plan_name, '') AS plan_name,
                       COALESCE(NULLIF(p.duration, 0), NULLIF(sp.duration, 0), 0) AS plan_duration,
                       DATEDIFF(cs.end_date, cs.start_date) AS span_days
                FROM customer_subscriptions cs
                LEFT JOIN plans p ON cs.plan_id = p.id
                LEFT JOIN subscription_plans sp ON cs.plan_id = sp.id
                WHERE cs.customer_id = ?
                  AND COALESCE(cs.created_at, CONCAT(cs.start_date, ' 00:00:00')) >= DATE_FORMAT(CURDATE(), '%Y-%m-01 00:00:00')
                  AND COALESCE(cs.created_at, CONCAT(cs.start_date, ' 00:00:00')) < DATE_ADD(DATE_FORMAT(CURDATE(), '%Y-%m-01 00:00:00'), INTERVAL 1 MONTH)
                ORDER BY cs.id DESC
            ");
            $stmt->execute([$customerId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as $row) {
                $planDur = (int)($row['plan_duration'] ?? 0);
                $spanDays = (int)($row['span_days'] ?? 0);
                $dur = $planDur > 0 ? $planDur : $spanDays;
                $name = trim((string)($row['plan_name'] ?? ''));
                $isShort = ($planDur > 0)
                    ? ($planDur < 28)
                    : (($spanDays > 0 && $spanDays < 28) || ($spanDays <= 0 && preg_match('/\b(2|3|5|7|10|14|15)\s*-?\s*day/i', $name) === 1));

                if ($isShort) {
                    $label = $name !== '' ? $name : ($dur > 0 ? "{$dur} Days Plan" : '2/7 Days Plan');
                    $usedDate = !empty($row['start_date'])
                        ? (string)$row['start_date']
                        : substr((string)($row['created_at'] ?? ''), 0, 10);

                    return [
                        'short_plan_used_this_month' => true,
                        'monthly_only_required'      => true,
                        'used_short_plan_name'       => $label,
                        'used_short_plan_duration'   => $dur > 0 ? $dur : null,
                        'used_short_plan_date'       => $usedDate,
                        'eligible_from_next_month'   => $nextMonthStart,
                        'restriction_message'        => "You have already taken a short-term plan ({$label}) this month. You can only take one short-term plan per calendar month — please choose a Monthly (1 Calendar Month) plan to continue this month (short plans unlock again on {$nextMonthLabel}).",
                    ];
                }
            }
        } catch (Throwable $e) {
            error_log("getCustomerMonthlyShortPlanStatus error: " . $e->getMessage());
        }

        return $default;
    }
}

if (!function_exists('assertPlanPurchaseEligible')) {
    /**
     * Throws 422 Exception if plan is discontinued or blocked by the monthly
     * short-term plan limit.
     */
    function assertPlanPurchaseEligible(PDO $pdo, int $customerId, array $plan): void
    {
        if (isExcludedSubscriptionPlan($plan)) {
            throw new Exception("The 15 Days plan is no longer available. Please choose another plan.", 422);
        }

        if (isShortTrialPlan($plan)) {
            $status = getCustomerMonthlyShortPlanStatus($pdo, $customerId);
            if (!empty($status['monthly_only_required'])) {
                throw new Exception(
                    $status['restriction_message']
                        ?: "You can only take one short-term plan per month. Please choose a Monthly (1 Calendar Month) plan.",
                    422
                );
            }
        }
    }
}

if (!function_exists('enrichPlansWithComplementaryMetadata')) {
    /**
     * Filters out discontinued 15-day plans, connects 30-day plans to the current calendar
     * month length (28/29/30/31 days), preserves exact admin-configured durations for short
     * plans, and annotates complementary meal & eligibility metadata.
     */
    function enrichPlansWithComplementaryMetadata(array $plans, ?array $monthlyStatus = null): array
    {
        $monthlyOnlyRequired = !empty($monthlyStatus['monthly_only_required']);
        $calendarDays = getCalendarMonthDays();
        $calendarMonthLabel = date('F');
        $filtered = [];

        foreach ($plans as $plan) {
            if (isExcludedSubscriptionPlan($plan)) {
                continue;
            }

            $rawDuration       = (int)($plan['duration'] ?? 0);
            $effectiveValidity = getEffectivePlanValidityDays($plan);
            $baseDeliveries    = resolveEffectivePlanBaseDeliveries($plan);
            $isCalendarMonthly = isCalendarMonthlyPlan($plan);
            $isShort           = isShortTrialPlan($plan);
            $isEligible        = !($monthlyOnlyRequired && $isShort);
            $compMeals         = getPlanComplementaryMealCount($plan);

            $plan['base_duration']              = $rawDuration > 0 ? $rawDuration : $effectiveValidity;
            $plan['duration']                   = $effectiveValidity;
            $plan['validity_days']              = $effectiveValidity;
            $plan['is_calendar_monthly']        = $isCalendarMonthly;
            $plan['calendar_month_days']        = $calendarDays;
            $plan['calendar_month_label']       = $calendarMonthLabel;
            $plan['is_short_trial_plan']        = $isShort;
            $plan['complementary_meals']        = $compMeals;
            $plan['base_total_deliveries']      = $baseDeliveries;
            $plan['total_deliveries']           = $baseDeliveries;
            $plan['effective_total_deliveries'] = getEffectivePlanTotalDeliveries($baseDeliveries, $compMeals);
            $plan['complementary_meal_note']    = $compMeals > 0
                ? '1 Meal Complementary (served FREE as your last meal from your previous order\'s vendor)'
                : null;
            $plan['is_eligible']                = $isEligible;
            $plan['ineligible_reason']          = $isEligible
                ? null
                : 'Already used short-term plan this month — Monthly plan required.';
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

        $compRemaining = (int)($subscription['complementary_meals_remaining'] ?? 0);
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

if (!function_exists('expireOverdueSubscriptionsAndResetPlanCredit')) {
    /**
     * Atomically expires subscriptions whose end_date < CURDATE() and resets ONLY
     * unused plan credits (never wiping customer's own manual wallet recharges unless
     * a legacy plan without tracked plan_credit_balance just expired).
     */
    function expireOverdueSubscriptionsAndResetPlanCredit(PDO $pdo, int $customerId): void
    {
        if ($customerId <= 0) {
            return;
        }

        $startedTx = false;
        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $startedTx = true;
            }

            // 1. Mark strictly past-due subscriptions as EXPIRED (today's end_date remains valid)
            $expUpd = $pdo->prepare("
                UPDATE customer_subscriptions
                SET status = 'EXPIRED', expiration_timestamp = NOW(), updated_at = NOW()
                WHERE customer_id = ? AND status = 'ACTIVE' AND end_date < CURDATE()
            ");
            $expUpd->execute([$customerId]);
            $newlyExpiredCount = $expUpd->rowCount();

            // 2. Check if any active unexpired subscription remains
            $actCheck = $pdo->prepare("
                SELECT COUNT(*) FROM customer_subscriptions
                WHERE customer_id = ? AND status = 'ACTIVE' AND end_date >= CURDATE() AND remaining_deliveries > 0
            ");
            $actCheck->execute([$customerId]);

            if ((int)$actCheck->fetchColumn() === 0) {
                $wStmt = $pdo->prepare("
                    SELECT wallet_id, balance, COALESCE(plan_credit_balance, 0.00) AS plan_credit_balance
                    FROM wallets
                    WHERE customer_id = ?
                    FOR UPDATE
                ");
                $wStmt->execute([$customerId]);
                $w = $wStmt->fetch(PDO::FETCH_ASSOC);

                if ($w && (float)$w['balance'] > 0) {
                    $balance = (float)$w['balance'];
                    $planCredit = (float)$w['plan_credit_balance'];

                    $resetAmount = 0.00;
                    if ($planCredit > 0) {
                        $resetAmount = min($balance, $planCredit);
                    } elseif ($newlyExpiredCount > 0) {
                        $resetAmount = $balance;
                    }

                    if ($resetAmount > 0) {
                        $newBalance = max(0.00, round($balance - $resetAmount, 2));
                        $newPlanCredit = max(0.00, round($planCredit - $resetAmount, 2));
                        $walletId = (int)$w['wallet_id'];

                        $pdo->prepare("UPDATE wallets SET balance = ?, plan_credit_balance = ? WHERE wallet_id = ?")
                            ->execute([$newBalance, $newPlanCredit, $walletId]);

                        $pdo->prepare("
                            INSERT INTO wallet_resets (customer_id, subscription_id, previous_balance, reset_amount, balance_after, reason)
                            VALUES (?, NULL, ?, ?, ?, 'NO_ACTIVE_PLAN_EXPIRED')
                        ")->execute([$customerId, $balance, $resetAmount, $newBalance]);

                        $pdo->prepare("
                            INSERT INTO wallet_transactions (wallet_id, type, amount, description, balance_after)
                            VALUES (?, 'DEBIT', ?, 'Plan Expired - Plan Credit Reset', ?)
                        ")->execute([$walletId, $resetAmount, $newBalance]);
                    }
                }
            }

            if ($startedTx && $pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("expireOverdueSubscriptionsAndResetPlanCredit warning: " . $e->getMessage());
        }
    }
}

if (!function_exists('syncUpdatedPlanSubscriptions')) {
    /**
     * Extends existing customer_subscriptions when an admin increases a plan's
     * validity duration (e.g. 2/7 days -> 15 days). Reactivates subscriptions
     * that expired early under the old duration (while remaining_deliveries > 0
     * and within the new end_date) and restores any reset plan credits once.
     */
    function syncUpdatedPlanSubscriptions(PDO $pdo, array $planIds, int $newDuration): array
    {
        $summary = [
            'extended_active'   => 0,
            'reactivated'       => 0,
            'wallets_restored'  => 0,
        ];

        $planIds = array_values(array_unique(array_filter(array_map('intval', $planIds), static function ($id) {
            return $id > 0;
        })));
        if (empty($planIds) || $newDuration <= 0) {
            return $summary;
        }

        $placeholders = implode(',', array_fill(0, count($planIds), '?'));
        $startedTx = false;

        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $startedTx = true;
            }

            // 1. Extend active or paused subscriptions whose current end_date is shorter than start_date + newDuration
            $extSql = "
                UPDATE customer_subscriptions
                SET end_date = DATE_ADD(start_date, INTERVAL ? DAY),
                    updated_at = NOW()
                WHERE plan_id IN ({$placeholders})
                  AND status IN ('ACTIVE', 'PAUSED')
                  AND remaining_deliveries > 0
                  AND start_date IS NOT NULL
                  AND end_date < DATE_ADD(start_date, INTERVAL ? DAY)
            ";
            $extStmt = $pdo->prepare($extSql);
            $extStmt->execute(array_merge([$newDuration], $planIds, [$newDuration]));
            $summary['extended_active'] = $extStmt->rowCount();

            // 2. Reactivate subscriptions that expired ONLY because of the older shorter validity
            //    and have not been superseded by a newer subscription
            $expSql = "
                SELECT cs.id, cs.customer_id, cs.start_date, cs.end_date
                FROM customer_subscriptions cs
                WHERE cs.plan_id IN ({$placeholders})
                  AND cs.status = 'EXPIRED'
                  AND cs.remaining_deliveries > 0
                  AND cs.start_date IS NOT NULL
                  AND DATEDIFF(cs.end_date, cs.start_date) < ?
                  AND DATE_ADD(cs.start_date, INTERVAL ? DAY) >= CURDATE()
                  AND NOT EXISTS (
                      SELECT 1 FROM customer_subscriptions cs2
                      WHERE cs2.customer_id = cs.customer_id
                        AND cs2.id > cs.id
                  )
                FOR UPDATE
            ";
            $expStmt = $pdo->prepare($expSql);
            $expStmt->execute(array_merge($planIds, [$newDuration, $newDuration]));
            $earlyExpiredRows = $expStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($earlyExpiredRows as $row) {
                $subId      = (int)$row['id'];
                $customerId = (int)$row['customer_id'];
                $startDate  = (string)$row['start_date'];

                $reactUpd = $pdo->prepare("
                    UPDATE customer_subscriptions
                    SET status = 'ACTIVE',
                        end_date = DATE_ADD(start_date, INTERVAL ? DAY),
                        expiration_timestamp = NULL,
                        updated_at = NOW()
                    WHERE id = ?
                ");
                $reactUpd->execute([$newDuration, $subId]);
                $summary['reactivated']++;

                // Restore any wallet credit that was wiped solely due to the premature expiry
                $resetStmt = $pdo->prepare("
                    SELECT id, reset_amount
                    FROM wallet_resets
                    WHERE customer_id = ?
                      AND (subscription_id = ? OR subscription_id IS NULL)
                      AND reason IN ('PLAN_EXPIRED', 'NO_ACTIVE_PLAN_EXPIRED')
                      AND created_at >= CONCAT(?, ' 00:00:00')
                      AND reset_amount > 0
                    ORDER BY id DESC
                    LIMIT 1
                ");
                $resetStmt->execute([$customerId, $subId, $startDate]);
                $resetRow = $resetStmt->fetch(PDO::FETCH_ASSOC);

                if ($resetRow) {
                    $resetAmt = round((float)$resetRow['reset_amount'], 2);
                    if ($resetAmt > 0) {
                        $wStmt = $pdo->prepare("SELECT wallet_id, balance, COALESCE(plan_credit_balance, 0.00) AS plan_credit_balance FROM wallets WHERE customer_id = ? FOR UPDATE");
                        $wStmt->execute([$customerId]);
                        $wRow = $wStmt->fetch(PDO::FETCH_ASSOC);

                        if ($wRow) {
                            $walletId = (int)$wRow['wallet_id'];
                            $restoreDesc = "Plan Validity Extended - Restored Credit (Sub #{$subId})";

                            $dupChk = $pdo->prepare("SELECT id FROM wallet_transactions WHERE wallet_id = ? AND description = ? LIMIT 1");
                            $dupChk->execute([$walletId, $restoreDesc]);
                            if (!$dupChk->fetch()) {
                                $newBal = round((float)$wRow['balance'] + $resetAmt, 2);
                                $newPlanCredit = round((float)$wRow['plan_credit_balance'] + $resetAmt, 2);

                                $pdo->prepare("UPDATE wallets SET balance = ?, plan_credit_balance = ? WHERE wallet_id = ?")
                                    ->execute([$newBal, $newPlanCredit, $walletId]);

                                $pdo->prepare("
                                    INSERT INTO wallet_transactions (wallet_id, type, amount, description, balance_after)
                                    VALUES (?, 'CREDIT', ?, ?, ?)
                                ")->execute([$walletId, $resetAmt, $restoreDesc, $newBal]);

                                $summary['wallets_restored']++;
                            }
                        }
                    }
                }
            }

            if ($startedTx && $pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("syncUpdatedPlanSubscriptions warning: " . $e->getMessage());
        }

        return $summary;
    }
}

if (!function_exists('syncExtendedShortPlanSubscriptions')) {
    /**
     * Catch-up sync for all active short-term plans (< 28 days, e.g. 2/7-meal packs
     * updated to 15-day validity) so existing subscribers match the plan's duration.
     * Skips >= 28-day plans so February 28-day calendar plans are never altered.
     */
    function syncExtendedShortPlanSubscriptions(PDO $pdo): array
    {
        $totals = [
            'plans_checked'    => 0,
            'extended_active'  => 0,
            'reactivated'      => 0,
            'wallets_restored' => 0,
        ];

        try {
            $pStmt = $pdo->query("
                SELECT id, duration, legacy_plan_id
                FROM plans
                WHERE status = 'active' AND duration > 1 AND duration < 28
            ");
            $plans = $pStmt ? $pStmt->fetchAll(PDO::FETCH_ASSOC) : [];

            $handledLegacyIds = [];
            foreach ($plans as $p) {
                $ids = [(int)$p['id']];
                $legId = !empty($p['legacy_plan_id']) ? (int)$p['legacy_plan_id'] : 0;
                if ($legId > 0) {
                    $ids[] = $legId;
                    $handledLegacyIds[$legId] = true;
                }
                $totals['plans_checked']++;
                $res = syncUpdatedPlanSubscriptions($pdo, $ids, (int)$p['duration']);
                $totals['extended_active']  += $res['extended_active'];
                $totals['reactivated']      += $res['reactivated'];
                $totals['wallets_restored'] += $res['wallets_restored'];
            }

            $spStmt = $pdo->query("
                SELECT id, duration
                FROM subscription_plans
                WHERE is_active = 1 AND duration > 1 AND duration < 28
            ");
            $legacyPlans = $spStmt ? $spStmt->fetchAll(PDO::FETCH_ASSOC) : [];
            foreach ($legacyPlans as $sp) {
                $spId = (int)$sp['id'];
                if (!empty($handledLegacyIds[$spId])) {
                    continue;
                }
                $totals['plans_checked']++;
                $res = syncUpdatedPlanSubscriptions($pdo, [$spId], (int)$sp['duration']);
                $totals['extended_active']  += $res['extended_active'];
                $totals['reactivated']      += $res['reactivated'];
                $totals['wallets_restored'] += $res['wallets_restored'];
            }
        } catch (Throwable $e) {
            error_log("syncExtendedShortPlanSubscriptions warning: " . $e->getMessage());
        }

        return $totals;
    }
}
