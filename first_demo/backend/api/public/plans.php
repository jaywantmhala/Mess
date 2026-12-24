<?php
/**
 * GET /api/public/plans
 *
 * Public endpoint returning active service locations and their active, enriched
 * subscription pricing plans for display on the marketing website (customers & vendors).
 */

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../helpers/response.php';
require_once __DIR__ . '/../../helpers/subscription_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    sendError('Method not allowed. Use GET.', 405);
}

try {
    $pdo = getDBConnection();

    $locStmt = $pdo->query("
        SELECT id, location_name, address, region, country, tiffin_charge, original_tiffin_charge, radius_km
        FROM service_locations
        WHERE status = 'active'
          AND TRIM(location_name) != ''
          AND CHAR_LENGTH(TRIM(location_name)) > 2
        ORDER BY CASE
            WHEN LOWER(TRIM(location_name)) = 'pune' THEN 0
            WHEN LOWER(TRIM(location_name)) = 'ahilyanagar' THEN 1
            ELSE 2
        END ASC, location_name ASC
    ");
    $locations = $locStmt ? $locStmt->fetchAll(PDO::FETCH_ASSOC) : [];

    $planStmt = $pdo->prepare("
        SELECT id, service_location_id, plan_name, description, price, duration,
               total_deliveries, meals_per_day, meal_type, delivery_time_slot,
               discount, delivery_charge, tiffin_charge, status, legacy_plan_id
        FROM plans
        WHERE service_location_id = :sl_id
          AND status = 'active'
        ORDER BY price ASC, id ASC
    ");

    $resultLocations = [];
    foreach ($locations as $loc) {
        $locId = (int)$loc['id'];
        $planStmt->execute([':sl_id' => $locId]);
        $rawPlans = $planStmt->fetchAll(PDO::FETCH_ASSOC);

        $areaTiffin = (!empty($loc['tiffin_charge']) && (float)$loc['tiffin_charge'] > 0)
            ? (float)$loc['tiffin_charge']
            : 50.0;
        $origTiffin = !empty($loc['original_tiffin_charge'])
            ? (float)$loc['original_tiffin_charge']
            : 0.0;

        foreach ($rawPlans as &$p) {
            $p['id']                  = (int)$p['id'];
            $p['service_location_id'] = (int)$p['service_location_id'];
            $p['price']               = number_format((float)$p['price'], 2, '.', '');
            $p['duration']            = (int)$p['duration'];
            $p['total_deliveries']    = (int)$p['total_deliveries'];
            $p['meals_per_day']       = (int)$p['meals_per_day'];
            $p['discount']            = number_format((float)$p['discount'], 2, '.', '');
            $p['tiffin_charge']       = number_format($areaTiffin, 2, '.', '');
            $p['original_tiffin_charge'] = number_format($origTiffin, 2, '.', '');
            $p['legacy_plan_id']      = !empty($p['legacy_plan_id']) ? (int)$p['legacy_plan_id'] : null;
        }
        unset($p);

        $enriched = enrichPlansWithComplementaryMetadata($rawPlans, null);
        if (empty($enriched)) {
            continue;
        }

        $resultLocations[] = [
            'id'                     => $locId,
            'location_name'          => (string)$loc['location_name'],
            'region'                 => (string)($loc['region'] ?? ''),
            'country'                => (string)($loc['country'] ?? 'IN'),
            'tiffin_charge'          => $areaTiffin,
            'original_tiffin_charge' => $origTiffin,
            'radius_km'              => (float)($loc['radius_km'] ?? 0),
            'plans'                  => $enriched,
        ];
    }

    sendSuccess('Public pricing plans retrieved successfully.', [
        'locations' => $resultLocations,
        'upcoming'  => [
            'ios_app' => [
                'status' => 'upcoming',
                'title'  => 'Hungrily iOS Apps (Customer & Vendor Partner)',
            ],
            'premium_meals' => [
                'status' => 'upcoming',
                'title'  => 'Hungrily Premium Meals',
            ],
        ],
    ]);
} catch (Throwable $e) {
    sendError('Failed to fetch pricing plans: ' . $e->getMessage(), 500);
}
