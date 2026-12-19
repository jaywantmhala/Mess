<?php
/**
 * tiffin_charge_helper.php
 * Resolves the area-specific tiffin charge and area name for a customer.
 * Includes original price, discounted price, and discount percentage.
 */

if (!function_exists('buildAreaTiffinChargeResult')) {
    function buildAreaTiffinChargeResult(array $locRow, string $source, float $defaultCharge = 50.00): array
    {
        $charge = (!empty($locRow['tiffin_charge']) && (float)$locRow['tiffin_charge'] > 0)
            ? (float)$locRow['tiffin_charge']
            : $defaultCharge;
        $origCharge = !empty($locRow['original_tiffin_charge'])
            ? (float)$locRow['original_tiffin_charge']
            : 0.0;
        $disc = ($origCharge > $charge && $origCharge > 0)
            ? round((($origCharge - $charge) / $origCharge) * 100, 1)
            : 0;

        $result = [
            'tiffin_charge'          => $charge,
            'original_tiffin_charge' => $origCharge,
            'discount_percentage'    => $disc,
            'has_discount'           => ($origCharge > $charge && $origCharge > 0),
            'area_name'              => $locRow['location_name'] ?? 'Standard Area',
            'source'                 => $source,
        ];
        if (!empty($locRow['id'])) {
            $result['service_location_id'] = (int)$locRow['id'];
        }
        return $result;
    }
}

if (!function_exists('resolveServiceLocationByCoords')) {
    function resolveServiceLocationByCoords(PDO $pdo, float $lat, float $lng, float $extraRadiusKm = 0.2): ?array
    {
        if ($lat == 0.0 && $lng == 0.0) {
            return null;
        }
        try {
            $stmt = $pdo->prepare("
                SELECT sl.id, sl.location_name, sl.tiffin_charge, sl.original_tiffin_charge,
                       ROUND(
                           ST_Distance_Sphere(
                               sl.location,
                               ST_PointFromText(CONCAT('POINT(', :lng, ' ', :lat, ')'), 4326)
                           ) / 1000, 3
                       ) AS distance_km
                FROM service_locations sl
                WHERE sl.status = 'active'
                  AND sl.latitude != 0 AND sl.longitude != 0
                  AND ST_Distance_Sphere(
                      sl.location,
                      ST_PointFromText(CONCAT('POINT(', :lng2, ' ', :lat2, ')'), 4326)
                  ) <= (sl.radius_km + :extra) * 1000
                ORDER BY distance_km ASC
                LIMIT 1
            ");
            $stmt->execute([
                ':lat'   => $lat,
                ':lng'   => $lng,
                ':lat2'  => $lat,
                ':lng2'  => $lng,
                ':extra' => $extraRadiusKm,
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('resolveAreaTiffinCharge')) {
    function resolveAreaTiffinCharge(
        PDO $pdo,
        int $customerId,
        ?int $hotelId = null,
        ?float $latitude = null,
        ?float $longitude = null
    ): array {
        $defaultCharge = 50.00;

        // 1. Resolve customer's CURRENT active location / default delivery address coordinates
        $lat = $latitude ?? 0.0;
        $lng = $longitude ?? 0.0;
        $custAreaName = null;

        if ($lat == 0.0 && $lng == 0.0) {
            try {
                $addrStmt = $pdo->prepare("
                    SELECT latitude, longitude, area, city
                    FROM customer_addresses
                    WHERE customer_id = ?
                    ORDER BY is_default DESC, id DESC LIMIT 1
                ");
                $addrStmt->execute([$customerId]);
                $addrRow = $addrStmt->fetch(PDO::FETCH_ASSOC);
                if ($addrRow) {
                    $lat = (float)($addrRow['latitude'] ?? 0);
                    $lng = (float)($addrRow['longitude'] ?? 0);
                    $custAreaName = $addrRow['area'] ?? null;
                }
            } catch (Exception $e) {}
        }

        // Fetch ordered mess/hotel info upfront so cross-city orders use the destination mess rate
        $hotelLat = 0.0;
        $hotelLng = 0.0;
        $hotelArea = null;
        if ($hotelId) {
            try {
                $hStmt = $pdo->prepare("SELECT latitude, longitude, area, city FROM hotels WHERE id = ?");
                $hStmt->execute([$hotelId]);
                $hRow = $hStmt->fetch(PDO::FETCH_ASSOC);
                if ($hRow) {
                    $hotelLat  = (float)($hRow['latitude'] ?? 0);
                    $hotelLng  = (float)($hRow['longitude'] ?? 0);
                    $hotelArea = $hRow['area'] ?? ($hRow['city'] ?? null);
                }
            } catch (Exception $e) {}
        }

        // If customer coordinates and ordered hotel are > 20 km apart (traveling / cross-city),
        // prefer the ordered mess's location rate first, then customer's GPS rate.
        $preferHotelLocation = false;
        if ($lat != 0.0 && $lng != 0.0 && $hotelLat != 0.0 && $hotelLng != 0.0) {
            $approxDist = 6371 * acos(min(1.0, max(-1.0,
                cos(deg2rad($lat)) * cos(deg2rad($hotelLat)) * cos(deg2rad($hotelLng - $lng))
                + sin(deg2rad($lat)) * sin(deg2rad($hotelLat))
            )));
            if ($approxDist > 20.0) {
                $preferHotelLocation = true;
            }
        }

        if ($preferHotelLocation) {
            $locRow = resolveServiceLocationByCoords($pdo, $hotelLat, $hotelLng, 0.5);
            if ($locRow) {
                return buildAreaTiffinChargeResult($locRow, 'hotel_location', $defaultCharge);
            }
        }

        // 2. Match customer's current delivery address GPS with active service_locations
        $locRow = resolveServiceLocationByCoords($pdo, $lat, $lng, 0.2);
        if ($locRow) {
            return buildAreaTiffinChargeResult($locRow, 'customer_location', $defaultCharge);
        }

        // 3. Match ordered hotel coordinates with active service_locations
        $locRow = resolveServiceLocationByCoords($pdo, $hotelLat, $hotelLng, 0.5);
        if ($locRow) {
            return buildAreaTiffinChargeResult($locRow, 'hotel_location', $defaultCharge);
        }

        // 4. Try name/text match with active service_locations (prefer ordered hotel area if cross-city)
        $candidateArea = $preferHotelLocation
            ? ($hotelArea ?? $custAreaName)
            : ($custAreaName ?? $hotelArea);
        if (!empty($candidateArea)) {
            try {
                $stmt = $pdo->prepare("
                    SELECT id, location_name, tiffin_charge, original_tiffin_charge
                    FROM service_locations
                    WHERE status = 'active'
                      AND (LOWER(location_name) LIKE LOWER(?) OR LOWER(?) LIKE CONCAT('%', LOWER(location_name), '%'))
                    LIMIT 1
                ");
                $param = '%' . trim($candidateArea) . '%';
                $stmt->execute([$param, $candidateArea]);
                $locRow = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($locRow) {
                    return buildAreaTiffinChargeResult($locRow, 'area_name_match', $defaultCharge);
                }
            } catch (Exception $e) {}
        }

        // 5. Fallback to active subscription plan's rate if no current-location zone matched
        try {
            $subStmt = $pdo->prepare("
                SELECT cs.id AS sub_id, cs.plan_id,
                       p.tiffin_charge AS plan_tiffin, p.original_tiffin_charge AS plan_orig_tiffin, p.plan_name,
                       sl.id AS sl_id, sl.location_name, sl.tiffin_charge AS sl_tiffin, sl.original_tiffin_charge AS sl_orig_tiffin,
                       sp.tiffin_charge AS sp_tiffin, sp.original_tiffin_charge AS sp_orig_tiffin, sp.plan_name AS sp_name
                FROM customer_subscriptions cs
                LEFT JOIN plans p ON p.id = cs.plan_id
                LEFT JOIN service_locations sl ON sl.id = p.service_location_id
                LEFT JOIN subscription_plans sp ON sp.id = cs.plan_id
                WHERE cs.customer_id = ?
                  AND cs.status = 'ACTIVE'
                  AND cs.end_date >= CURDATE()
                  AND cs.remaining_deliveries > 0
                ORDER BY cs.id DESC LIMIT 1
            ");
            $subStmt->execute([$customerId]);
            $subRow = $subStmt->fetch(PDO::FETCH_ASSOC);

            if ($subRow) {
                $charge = null;
                $origCharge = 0.0;
                if (!empty($subRow['sl_tiffin']) && (float)$subRow['sl_tiffin'] > 0) {
                    $charge = (float)$subRow['sl_tiffin'];
                    $origCharge = (float)($subRow['sl_orig_tiffin'] ?? 0.0);
                } elseif (!empty($subRow['plan_tiffin']) && (float)$subRow['plan_tiffin'] > 0) {
                    $charge = (float)$subRow['plan_tiffin'];
                    $origCharge = (float)($subRow['plan_orig_tiffin'] ?? 0.0);
                } elseif (!empty($subRow['sp_tiffin']) && (float)$subRow['sp_tiffin'] > 0) {
                    $charge = (float)$subRow['sp_tiffin'];
                    $origCharge = (float)($subRow['sp_orig_tiffin'] ?? 0.0);
                } else {
                    $charge = $defaultCharge;
                }

                $disc = ($origCharge > $charge && $origCharge > 0)
                    ? round((($origCharge - $charge) / $origCharge) * 100, 1)
                    : 0;

                return [
                    'tiffin_charge'          => $charge,
                    'original_tiffin_charge' => $origCharge,
                    'discount_percentage'    => $disc,
                    'has_discount'           => ($origCharge > $charge && $origCharge > 0),
                    'area_name'              => $subRow['location_name'] ?? $subRow['plan_name'] ?? $subRow['sp_name'] ?? 'Subscribed Area',
                    'source'                 => 'subscription',
                    'plan_id'                => (int)$subRow['plan_id'],
                    'subscription_id'        => (int)$subRow['sub_id'],
                    'service_location_id'    => $subRow['sl_id'] ? (int)$subRow['sl_id'] : null,
                ];
            }
        } catch (Exception $e) {}

        // 6. Default fallback: first active service location
        try {
            $stmt = $pdo->query("SELECT id, location_name, tiffin_charge, original_tiffin_charge FROM service_locations WHERE status = 'active' ORDER BY id ASC LIMIT 1");
            $firstLoc = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($firstLoc) {
                return buildAreaTiffinChargeResult($firstLoc, 'first_active_location', $defaultCharge);
            }
        } catch (Exception $e) {}

        return [
            'tiffin_charge'          => $defaultCharge,
            'original_tiffin_charge' => 0.00,
            'discount_percentage'    => 0,
            'has_discount'           => false,
            'area_name'              => 'Standard Area',
            'source'                 => 'default_fallback',
        ];
    }
}
