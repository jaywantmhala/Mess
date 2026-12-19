<?php
/**
 * GET /api/customer/subscription/current
 *
 * Fetch the authenticated customer's current/latest subscription.
 */

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../helpers/response.php';
require_once __DIR__ . '/../../../helpers/jwt.php';
require_once __DIR__ . '/../../../helpers/subscription_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendError('Method not allowed. Use GET.', 405);
}

$token   = JWT::getBearerToken();
$payload = $token ? JWT::verify($token) : null;

if (!$payload || !isset($payload['sub'])) {
    sendError('Unauthorized. Please log in.', 401);
}

$customerId = (int)$payload['sub'];

try {
    $pdo = getDBConnection();
    ensureComplementaryMealSchema($pdo);

    // Safely expire past-due plans and clear ONLY unused plan credits
    expireOverdueSubscriptionsAndResetPlanCredit($pdo, $customerId);

    // 1. Fetch ACTIVE subscription (must be active, not expired, have remaining deliveries)
    $subSql = "
        SELECT cs.*, 
               COALESCE(p.plan_name, sp.plan_name, 'Active Subscription') AS plan_name,
               COALESCE(p.price, sp.price, 0.00) AS price,
               CASE
                   WHEN cs.end_date IS NOT NULL AND cs.start_date IS NOT NULL AND DATEDIFF(cs.end_date, cs.start_date) > 0
                   THEN DATEDIFF(cs.end_date, cs.start_date)
                   ELSE COALESCE(p.duration, sp.duration, cs.total_deliveries)
               END AS duration,
               COALESCE(p.total_deliveries, sp.total_deliveries, cs.total_deliveries) AS plan_total_deliveries, 
               COALESCE(p.meals_per_day, sp.meals_per_day, 1) AS meals_per_day,
               COALESCE(p.meal_type, sp.meal_type, 'VEG') AS meal_type,
               COALESCE(p.delivery_time_slot, sp.delivery_time_slot, '12:00 PM - 02:00 PM') AS delivery_time_slot,
               COALESCE(p.service_location_id, sp.sub_area_id, 0) AS sub_area_id,
               COALESCE(sl.location_name, sa.sub_area_name, 'Service Zone') AS sub_area_name,
               COALESCE(sl.region, a.area_name, '') AS area_name
        FROM customer_subscriptions cs
        LEFT JOIN plans p ON cs.plan_id = p.id
        LEFT JOIN service_locations sl ON p.service_location_id = sl.id
        LEFT JOIN subscription_plans sp ON cs.plan_id = sp.id
        LEFT JOIN sub_areas sa ON sp.sub_area_id = sa.id
        LEFT JOIN areas a ON sa.area_id = a.id
        WHERE cs.customer_id = ?
          AND cs.status = 'ACTIVE'
          AND cs.end_date >= CURDATE()
          AND cs.remaining_deliveries > 0
        ORDER BY cs.id DESC
        LIMIT 1
    ";
    $subStmt = $pdo->prepare($subSql);
    $subStmt->execute([$customerId]);
    $subscription = $subStmt->fetch(PDO::FETCH_ASSOC);

    if (!$subscription) {
        sendSuccess('No subscription found.', [
            'subscription' => null,
            'next_delivery' => null,
            'deliveries' => [],
            'is_serviceable_at_address' => true,
            'address_warning' => null
        ]);
        exit;
    }

    // Format fields
    $subscription['id'] = (int)$subscription['id'];
    $subscription['customer_id'] = (int)$subscription['customer_id'];
    $subscription['plan_id'] = (int)$subscription['plan_id'];
    $subscription['remaining_deliveries'] = (int)$subscription['remaining_deliveries'];
    $subscription['total_deliveries'] = (int)$subscription['total_deliveries'];
    $subscription['completed_deliveries'] = (int)$subscription['completed_deliveries'];
    $subscription['auto_renew'] = (bool)$subscription['auto_renew'];
    $subscription['price'] = number_format((float)$subscription['price'], 2, '.', '');
    $subscription['pause_history'] = json_decode($subscription['pause_history'] ?? '[]', true);

    $compState = resolveComplementaryMealState($pdo, $customerId, $subscription);
    $subscription['is_complementary_meal_next']    = $compState['is_complementary_meal_next'];
    $subscription['complementary_meals_remaining'] = $compState['complementary_meals_remaining'];
    $subscription['locked_vendor_id']              = $compState['locked_vendor_id'];
    $subscription['locked_hotel_id']               = $compState['locked_hotel_id'];
    $subscription['locked_hotel_name']             = $compState['locked_hotel_name'];

    // 2. Check if customer's current address is serviceable (cross-city roaming enabled):
    //    Any active Hungrily service_location OR active sub_area OR active nearby mess/hotel (<= 5.5 km)
    //    allows the subscribed customer to order from their current location using that city/zone's rate.
    $isServiceableAtAddress = true;
    $addressWarning         = null;

    if ($subscription['status'] === 'ACTIVE') {
        // Prefer GET parameters (current selected address from app), fallback to saved default
        $customerLat = isset($_GET['latitude'])  ? (float)$_GET['latitude']  : 0.0;
        $customerLng = isset($_GET['longitude']) ? (float)$_GET['longitude'] : 0.0;

        if ($customerLat == 0.0 && $customerLng == 0.0) {
            $addrStmt = $pdo->prepare(
                "SELECT latitude, longitude FROM customer_addresses
                 WHERE customer_id = ? AND latitude != 0 AND longitude != 0
                 ORDER BY is_default DESC, id DESC LIMIT 1"
            );
            $addrStmt->execute([$customerId]);
            $addrRow = $addrStmt->fetch(PDO::FETCH_ASSOC);
            if ($addrRow) {
                $customerLat = (float)($addrRow['latitude']  ?? 0.0);
                $customerLng = (float)($addrRow['longitude'] ?? 0.0);
            }
        }

        $hasCoords = ($customerLat != 0.0 && $customerLng != 0.0);

        if ($hasCoords) {
            // A. Check if ANY active service_locations covers current coordinates
            $anyZoneStmt = $pdo->prepare("
                SELECT sl.id
                FROM service_locations sl
                WHERE sl.status = 'active'
                  AND sl.latitude != 0 AND sl.longitude != 0
                  AND ST_Distance_Sphere(
                      sl.location,
                      ST_PointFromText(CONCAT('POINT(', :clng, ' ', :clat, ')'), 4326)
                  ) <= (sl.radius_km + 0.2) * 1000
                LIMIT 1
            ");
            $anyZoneStmt->execute([':clat' => $customerLat, ':clng' => $customerLng]);
            $matchedZone = $anyZoneStmt->fetch(PDO::FETCH_ASSOC);

            // B. Fallback: check any legacy sub_areas or any mess/hotel within 5.5 km
            $matchedLegacy = false;
            $matchedHotel  = false;
            if (!$matchedZone) {
                try {
                    $legStmt = $pdo->prepare("
                        SELECT sa.id FROM sub_areas sa
                        WHERE sa.latitude != 0 AND sa.longitude != 0
                          AND ST_Distance_Sphere(
                              sa.location,
                              ST_PointFromText(CONCAT('POINT(', :clng, ' ', :clat, ')'), 4326)
                          ) <= (sa.delivery_radius + 0.2) * 1000
                        LIMIT 1
                    ");
                    $legStmt->execute([':clat' => $customerLat, ':clng' => $customerLng]);
                    $matchedLegacy = (bool)$legStmt->fetch();
                } catch (Throwable $e) {}
            }

            if (!$matchedZone && !$matchedLegacy) {
                try {
                    $hNearStmt = $pdo->prepare("
                        SELECT id
                        FROM hotels
                        WHERE latitude != 0 AND longitude != 0
                          AND (
                              6371 * acos(
                                  LEAST(1.0, GREATEST(-1.0,
                                      cos(radians(:lat1)) * cos(radians(latitude)) *
                                      cos(radians(longitude) - radians(:lng)) +
                                      sin(radians(:lat2)) * sin(radians(latitude))
                                  ))
                              )
                          ) <= 5.5
                        LIMIT 1
                    ");
                    $hNearStmt->execute([
                        ':lat1' => $customerLat,
                        ':lng'  => $customerLng,
                        ':lat2' => $customerLat,
                    ]);
                    $matchedHotel = (bool)$hNearStmt->fetch();
                } catch (Throwable $e) {}
            }

            if (!$matchedZone && !$matchedLegacy && !$matchedHotel) {
                $isServiceableAtAddress = false;
                $addressWarning = "No partner messes or service zones are available at this selected location yet.";
            }
        }
    }

    // 3. Fetch next pending delivery date
    $nextDelSql = "
        SELECT delivery_date 
        FROM subscription_deliveries 
        WHERE subscription_id = ? AND status = 'PENDING' AND delivery_date >= CURDATE()
        ORDER BY delivery_date ASC
        LIMIT 1
    ";
    $nextDelStmt = $pdo->prepare($nextDelSql);
    $nextDelStmt->execute([$subscription['id']]);
    $nextDeliveryDate = $nextDelStmt->fetchColumn() ?: null;

    // 4. Fetch deliveries calendar (list of dates and statuses)
    $delSql = "
        SELECT id, delivery_date, status, order_id 
        FROM subscription_deliveries 
        WHERE subscription_id = ? 
        ORDER BY delivery_date ASC
    ";
    $delStmt = $pdo->prepare($delSql);
    $delStmt->execute([$subscription['id']]);
    $deliveries = $delStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($deliveries as &$d) {
        $d['id'] = (int)$d['id'];
        $d['order_id'] = $d['order_id'] ? (int)$d['order_id'] : null;
    }
    unset($d);

    sendSuccess('Subscription details retrieved successfully.', [
        'subscription'  => $subscription,
        'next_delivery' => $nextDeliveryDate,
        'deliveries'    => $deliveries,
        'is_serviceable_at_address' => $isServiceableAtAddress,
        'address_warning' => $addressWarning
    ]);

} catch (PDOException $e) {
    sendError('Database error: ' . $e->getMessage(), 500);
}
