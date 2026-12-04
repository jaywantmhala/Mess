<?php
/**
 * Admin Excel Report & Master Sheet Data Helper
 *
 * Centralizes admin authentication, shared vendor/customer filter builders,
 * and aggregated reporting queries so table views and Excel exports never drift.
 */

if (file_exists(__DIR__ . '/driver_duty_helper.php')) {
    require_once __DIR__ . '/driver_duty_helper.php';
}

if (!function_exists('requireAdminTokenPayload')) {
    function requireAdminTokenPayload(): array
    {
        $token = JWT::getBearerToken();
        $payload = $token ? JWT::verify($token) : null;
        if (!$payload || !isset($payload['sub']) || ($payload['role'] ?? '') !== 'admin') {
            sendError('Unauthorized. Admin access required.', 401);
        }
        return $payload;
    }
}

if (!function_exists('readAdminListFilters')) {
    function readAdminListFilters(array $query): array
    {
        return [
            'search'   => isset($query['search']) ? trim((string)$query['search']) : '',
            'status'   => isset($query['status']) ? trim((string)$query['status']) : 'all',
            'sort'     => isset($query['sort']) ? trim((string)$query['sort']) : 'newest',
            'date'     => isset($query['date']) ? trim((string)$query['date']) : '',
            'country'  => isset($query['country']) ? trim((string)$query['country']) : '',
            'state'    => isset($query['state']) ? trim((string)$query['state']) : '',
            'district' => isset($query['district']) ? trim((string)$query['district']) : '',
            'taluka'   => isset($query['taluka']) ? trim((string)$query['taluka']) : '',
            'region'   => isset($query['region']) ? trim((string)$query['region']) : '',
            'area'     => isset($query['area']) ? trim((string)$query['area']) : '',
        ];
    }
}

if (!function_exists('buildAdminVendorQueryParts')) {
    function buildAdminVendorQueryParts(array $filters): array
    {
        $where = [];
        $params = [];

        $search   = $filters['search'] ?? '';
        $status   = $filters['status'] ?? 'all';
        $sort     = $filters['sort'] ?? 'newest';
        $date     = $filters['date'] ?? '';
        $country  = $filters['country'] ?? '';
        $state    = $filters['state'] ?? '';
        $district = $filters['district'] ?? '';
        $taluka   = $filters['taluka'] ?? '';
        $region   = $filters['region'] ?? '';
        $area     = $filters['area'] ?? '';

        if ($search !== '') {
            $searchId = preg_replace('/[^0-9]/', '', $search);
            $searchPattern = '%' . $search . '%';
            $searchFields = [
                'v.full_name', 'v.email', 'v.phone', 'v.mobile_number',
                'v.owner_name', 'v.business_name', 'h.hotel_name', 'h.city', 'h.hotel_address',
            ];
            $searchParts = [];
            if ($searchId !== '' && (strpos($search, '#') === 0 || is_numeric($search))) {
                $searchParts[] = "v.id = :search_id";
                $params[':search_id'] = (int)$searchId;
            }
            foreach ($searchFields as $idx => $field) {
                $key = ':s_' . $idx;
                $searchParts[] = "$field LIKE $key";
                $params[$key] = $searchPattern;
            }
            $where[] = '(' . implode(' OR ', $searchParts) . ')';
        }

        if ($status === 'active') {
            $where[] = "v.is_active = 1";
        } elseif ($status === 'inactive') {
            $where[] = "v.is_active = 0";
        } elseif ($status === 'online') {
            $where[] = "v.is_online = 1";
        } elseif ($status === 'offline') {
            $where[] = "(v.is_online = 0 OR v.is_online IS NULL)";
        }

        if ($date !== '' && strtolower($date) !== 'all') {
            $where[] = "DATE(v.created_at) = :filter_date";
            $params[':filter_date'] = $date;
        }

        if ($country !== '' && strtolower($country) !== 'all') {
            if (in_array(strtolower($country), ['india', 'in'], true)) {
                $where[] = "(v.country IN ('India', 'IN') OR v.country IS NULL OR v.country = '')";
            } else {
                $where[] = "(v.country = :country1 OR LOWER(h.hotel_address) LIKE :country2)";
                $params[':country1'] = $country;
                $params[':country2'] = '%' . strtolower($country) . '%';
            }
        }

        if ($state !== '' && strtolower($state) !== 'all') {
            $where[] = "(v.state = :state OR (COALESCE(v.state, '') = '' AND h.state = :state))";
            $params[':state'] = $state;
        }

        if ($district !== '' && strtolower($district) !== 'all') {
            $where[] = "(v.district = :district OR (COALESCE(v.district, '') = '' AND (h.district = :district OR h.city = :district)))";
            $params[':district'] = $district;
        }

        if ($taluka !== '' && strtolower($taluka) !== 'all') {
            $where[] = "(v.taluka = :taluka OR (COALESCE(v.taluka, '') = '' AND h.taluka = :taluka))";
            $params[':taluka'] = $taluka;
        }

        if ($region !== '' && strtolower($region) !== 'all') {
            $where[] = "(v.region = :region OR (COALESCE(v.region, '') = '' AND h.region = :region))";
            $params[':region'] = $region;
        }

        if ($area !== '' && strtolower($area) !== 'all') {
            $where[] = "(v.area = :area OR (COALESCE(v.area, '') = '' AND h.area = :area))";
            $params[':area'] = $area;
        }

        $orderBy = $sort === 'oldest'
            ? 'v.created_at ASC, v.id ASC'
            : ($sort === 'online'
                ? 'COALESCE(v.is_online, 0) DESC, v.created_at DESC, v.id DESC'
                : 'v.created_at DESC, v.id DESC');

        return [
            'whereClause' => count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '',
            'params'      => $params,
            'orderBy'     => $orderBy,
        ];
    }
}

if (!function_exists('buildAdminUserQueryParts')) {
    function buildAdminUserQueryParts(array $filters): array
    {
        $where = [];
        $params = [];

        $search   = $filters['search'] ?? '';
        $status   = $filters['status'] ?? 'all';
        $sort     = $filters['sort'] ?? 'newest';
        $date     = $filters['date'] ?? '';
        $country  = $filters['country'] ?? '';
        $state    = $filters['state'] ?? '';
        $district = $filters['district'] ?? '';
        $taluka   = $filters['taluka'] ?? '';
        $region   = $filters['region'] ?? '';
        $area     = $filters['area'] ?? '';

        if ($search !== '') {
            $searchId = preg_replace('/[^0-9]/', '', $search);
            $searchPattern = '%' . $search . '%';
            $searchParts = [];
            if ($searchId !== '' && (strpos($search, '#') === 0 || is_numeric($search))) {
                $searchParts[] = "c.id = :search_id";
                $params[':search_id'] = (int)$searchId;
            }
            $searchParts[] = "c.full_name LIKE :us_name";
            $params[':us_name'] = $searchPattern;
            $searchParts[] = "c.email LIKE :us_email";
            $params[':us_email'] = $searchPattern;
            $searchParts[] = "c.phone_number LIKE :us_phone";
            $params[':us_phone'] = $searchPattern;
            $searchParts[] = "ca.full_address LIKE :us_addr";
            $params[':us_addr'] = $searchPattern;
            $searchParts[] = "ca.city LIKE :us_city";
            $params[':us_city'] = $searchPattern;
            $searchParts[] = "ca.district LIKE :us_dist";
            $params[':us_dist'] = $searchPattern;
            $where[] = '(' . implode(' OR ', $searchParts) . ')';
        }

        if ($status === 'active') {
            $where[] = "c.is_active = 1";
        } elseif ($status === 'inactive') {
            $where[] = "c.is_active = 0";
        } elseif ($status === 'online') {
            $where[] = "(c.is_online = 1 AND c.last_seen_at IS NOT NULL AND c.last_seen_at >= (NOW() - INTERVAL 5 MINUTE))";
        } elseif ($status === 'offline') {
            $where[] = "(c.is_online = 0 OR c.last_seen_at IS NULL OR c.last_seen_at < (NOW() - INTERVAL 5 MINUTE))";
        }

        if ($date !== '' && strtolower($date) !== 'all') {
            $where[] = "DATE(c.created_at) = :filter_date";
            $params[':filter_date'] = $date;
        }

        if ($country !== '' && strtolower($country) !== 'all') {
            if (in_array(strtolower($country), ['india', 'in'], true)) {
                $where[] = "(c.country IN ('India', 'IN') OR ca.country IN ('India', 'IN') OR c.country IS NULL OR c.country = '')";
            } else {
                $where[] = "(c.country = :country1 OR ca.country = :country2 OR LOWER(ca.full_address) LIKE :country3)";
                $params[':country1'] = $country;
                $params[':country2'] = $country;
                $params[':country3'] = '%' . strtolower($country) . '%';
            }
        }

        if ($state !== '' && strtolower($state) !== 'all') {
            $where[] = "(c.state = :state1 OR ca.state = :state2 OR LOWER(ca.full_address) LIKE :state3)";
            $params[':state1'] = $state;
            $params[':state2'] = $state;
            $params[':state3'] = '%' . strtolower($state) . '%';
        }

        if ($district !== '' && strtolower($district) !== 'all') {
            $where[] = "(c.district = :district1 OR ca.district = :district2 OR ca.city = :district3 OR LOWER(ca.full_address) LIKE :district4)";
            $params[':district1'] = $district;
            $params[':district2'] = $district;
            $params[':district3'] = $district;
            $params[':district4'] = '%' . strtolower($district) . '%';
        }

        if ($taluka !== '' && strtolower($taluka) !== 'all') {
            $where[] = "(c.taluka = :taluka1 OR ca.taluka = :taluka2 OR LOWER(ca.full_address) LIKE :taluka3)";
            $params[':taluka1'] = $taluka;
            $params[':taluka2'] = $taluka;
            $params[':taluka3'] = '%' . strtolower($taluka) . '%';
        }

        if ($region !== '' && strtolower($region) !== 'all') {
            $where[] = "(COALESCE(c.region, '') = :region1 OR LOWER(COALESCE(ca.full_address, '')) LIKE :region2 OR LOWER(COALESCE(ca.area, '')) LIKE :region3 OR LOWER(COALESCE(ca.region, '')) LIKE :region4)";
            $rPattern = '%' . strtolower($region) . '%';
            $params[':region1'] = $region;
            $params[':region2'] = $rPattern;
            $params[':region3'] = $rPattern;
            $params[':region4'] = $rPattern;
        }

        if ($area !== '' && strtolower($area) !== 'all') {
            $where[] = "(COALESCE(ca.area, '') = :area1 OR LOWER(COALESCE(ca.area, '')) LIKE :area2 OR LOWER(COALESCE(ca.full_address, '')) LIKE :area3 OR LOWER(COALESCE(ca.address_line1, '')) LIKE :area4 OR LOWER(COALESCE(c.area, '')) LIKE :area5)";
            $aPattern = '%' . strtolower($area) . '%';
            $params[':area1'] = $area;
            $params[':area2'] = $aPattern;
            $params[':area3'] = $aPattern;
            $params[':area4'] = $aPattern;
            $params[':area5'] = $aPattern;
        }

        $orderBy = $sort === 'oldest'
            ? 'c.created_at ASC, c.id ASC'
            : ($sort === 'online'
                ? 'is_online DESC, c.last_seen_at DESC, c.created_at DESC'
                : 'c.created_at DESC, c.id DESC');

        return [
            'whereClause' => count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '',
            'params'      => $params,
            'orderBy'     => $orderBy,
        ];
    }
}

if (!function_exists('fetchVendorReportRows')) {
    /**
     * Fetches filtered vendor rows in a single aggregated query (no N+1 loops).
     */
    function fetchVendorReportRows(PDO $pdo, array $filters = []): array
    {
        if (function_exists('ensureVendorLocationColumns')) {
            ensureVendorLocationColumns($pdo);
        }

        $parts = buildAdminVendorQueryParts($filters);
        $todayStr = date('Y-m-d');
        $weekAgoStr = date('Y-m-d', strtotime('-7 days'));

        $sql = "
            SELECT v.id,
                   COALESCE(NULLIF(TRIM(v.full_name), ''), v.owner_name, '') AS full_name,
                   COALESCE(v.business_name, '') AS business_name,
                   COALESCE(v.email, '') AS email,
                   COALESCE(NULLIF(TRIM(v.phone), ''), NULLIF(TRIM(v.mobile_number), ''), '') AS phone,
                   COALESCE(v.is_active, 1) AS is_active,
                   COALESCE(v.is_online, 0) AS is_online,
                   MAX(COALESCE(NULLIF(TRIM(v.country), ''), 'India')) AS country,
                   MAX(COALESCE(NULLIF(TRIM(v.state), ''), NULLIF(TRIM(h.state), ''), '')) AS state,
                   MAX(COALESCE(NULLIF(TRIM(v.district), ''), NULLIF(TRIM(h.district), ''), NULLIF(TRIM(h.city), ''), '')) AS district,
                   MAX(COALESCE(NULLIF(TRIM(v.taluka), ''), NULLIF(TRIM(h.taluka), ''), '')) AS taluka,
                   MAX(COALESCE(NULLIF(TRIM(v.region), ''), NULLIF(TRIM(h.region), ''), '')) AS region,
                   MAX(COALESCE(NULLIF(TRIM(v.area), ''), NULLIF(TRIM(h.area), ''), '')) AS area,
                   COALESCE(GROUP_CONCAT(DISTINCT h.hotel_name ORDER BY h.id SEPARATOR ' | '), '') AS hotel_names,
                   COUNT(DISTINCT h.id) AS hotel_count,
                   COUNT(DISTINCT d.id) AS driver_count,
                   COALESCE(MAX(rev.total_orders), 0) AS total_orders,
                   COALESCE(MAX(rev.daily_revenue), 0.00) AS daily_revenue,
                   COALESCE(MAX(rev.weekly_revenue), 0.00) AS weekly_revenue,
                   COALESCE(MAX(rev.lifetime_revenue), 0.00) AS lifetime_revenue,
                   COALESCE(v.bank_name, '') AS bank_name,
                   COALESCE(v.account_holder_name, '') AS account_holder_name,
                   COALESCE(v.account_number, '') AS account_number,
                   COALESCE(v.ifsc_code, '') AS ifsc_code,
                   v.created_at
            FROM vendors v
            LEFT JOIN hotels h ON h.vendor_id = v.id
            LEFT JOIN drivers d ON d.vendor_id = v.id
            LEFT JOIN (
                SELECT h2.vendor_id,
                       COUNT(o.order_id) AS total_orders,
                       COALESCE(SUM(CASE WHEN DATE(o.created_at) = :rev_today THEN o.grand_total ELSE 0 END), 0.00) AS daily_revenue,
                       COALESCE(SUM(CASE WHEN DATE(o.created_at) >= :rev_week_ago THEN o.grand_total ELSE 0 END), 0.00) AS weekly_revenue,
                       COALESCE(SUM(o.grand_total), 0.00) AS lifetime_revenue
                FROM orders o
                JOIN hotels h2 ON h2.id = o.hotel_id
                WHERE o.status != 'cancelled'
                GROUP BY h2.vendor_id
            ) rev ON rev.vendor_id = v.id
            {$parts['whereClause']}
            GROUP BY v.id
            ORDER BY {$parts['orderBy']}
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':rev_today', $todayStr);
        $stmt->bindValue(':rev_week_ago', $weekAgoStr);
        foreach ($parts['params'] as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['hotel_count'] = (int)$row['hotel_count'];
            $row['driver_count'] = (int)$row['driver_count'];
            $row['total_orders'] = (int)$row['total_orders'];
            $row['account_status'] = !empty($row['is_active']) ? 'Active' : 'Inactive';
            $row['online_status'] = !empty($row['is_online']) ? 'Online' : 'Offline';
            $row['daily_revenue'] = number_format((float)$row['daily_revenue'], 2, '.', '');
            $row['weekly_revenue'] = number_format((float)$row['weekly_revenue'], 2, '.', '');
            $row['lifetime_revenue'] = number_format((float)$row['lifetime_revenue'], 2, '.', '');
            unset($row['is_active'], $row['is_online']);
        }

        return $rows;
    }
}

if (!function_exists('fetchUserReportRows')) {
    /**
     * Fetches filtered customer rows with wallet balance, active plan, and order stats.
     */
    function fetchUserReportRows(PDO $pdo, array $filters = []): array
    {
        if (function_exists('ensureCustomerLocationColumns')) {
            ensureCustomerLocationColumns($pdo);
        }
        if (function_exists('ensureCustomerAddressLocationColumns')) {
            ensureCustomerAddressLocationColumns($pdo);
        }

        $parts = buildAdminUserQueryParts($filters);

        $sql = "
            SELECT c.id,
                   COALESCE(c.full_name, '') AS full_name,
                   COALESCE(c.email, '') AS email,
                   COALESCE(c.phone_number, '') AS phone_number,
                   MAX(COALESCE(NULLIF(TRIM(ca.country), ''), NULLIF(TRIM(c.country), ''), 'India')) AS country,
                   MAX(COALESCE(NULLIF(TRIM(ca.state), ''), NULLIF(TRIM(c.state), ''), '')) AS state,
                   MAX(COALESCE(NULLIF(TRIM(ca.district), ''), NULLIF(TRIM(ca.city), ''), NULLIF(TRIM(c.district), ''), '')) AS district,
                   MAX(COALESCE(NULLIF(TRIM(ca.taluka), ''), NULLIF(TRIM(c.taluka), ''), '')) AS taluka,
                   MAX(COALESCE(NULLIF(TRIM(ca.area), ''), '')) AS area,
                   MAX(COALESCE(NULLIF(TRIM(ca.full_address), ''), '')) AS full_address,
                   c.is_active,
                   c.email_verified,
                   (CASE WHEN c.is_online = 1 AND c.last_seen_at IS NOT NULL AND c.last_seen_at >= (NOW() - INTERVAL 5 MINUTE) THEN 1 ELSE 0 END) AS is_online,
                   COALESCE(MAX(w.balance), 0.00) AS wallet_balance,
                   COUNT(DISTINCT o.order_id) AS order_count,
                   COALESCE(SUM(CASE WHEN o.status != 'cancelled' THEN o.grand_total ELSE 0 END), 0.00) AS total_spent,
                   MAX(CASE WHEN cs.status = 'ACTIVE' THEN COALESCE(pl.plan_name, sp.plan_name, 'Active Plan') ELSE NULL END) AS active_plan_name,
                   MAX(CASE WHEN cs.status = 'ACTIVE' THEN cs.remaining_deliveries ELSE NULL END) AS active_remaining_deliveries,
                   MAX(CASE WHEN cs.status = 'ACTIVE' THEN cs.end_date ELSE NULL END) AS active_plan_end_date,
                   c.last_login_at,
                   c.created_at
            FROM customers c
            LEFT JOIN customer_addresses ca ON ca.customer_id = c.id
            LEFT JOIN wallets w ON w.customer_id = c.id
            LEFT JOIN orders o ON o.customer_id = c.id
            LEFT JOIN customer_subscriptions cs ON cs.customer_id = c.id AND cs.status = 'ACTIVE'
            LEFT JOIN plans pl ON cs.plan_id = pl.id
            LEFT JOIN subscription_plans sp ON cs.plan_id = sp.id
            {$parts['whereClause']}
            GROUP BY c.id
            ORDER BY {$parts['orderBy']}
        ";

        $stmt = $pdo->prepare($sql);
        foreach ($parts['params'] as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['order_count'] = (int)$row['order_count'];
            $row['account_status'] = !empty($row['is_active']) ? 'Active' : 'Inactive';
            $row['online_status'] = !empty($row['is_online']) ? 'Online' : 'Offline';
            $row['email_verified'] = !empty($row['email_verified']) ? 'Yes' : 'No';
            $row['wallet_balance'] = number_format((float)$row['wallet_balance'], 2, '.', '');
            $row['total_spent'] = number_format((float)$row['total_spent'], 2, '.', '');
            $row['active_plan_name'] = $row['active_plan_name'] ?: 'None';
            $row['active_remaining_deliveries'] = $row['active_remaining_deliveries'] !== null ? (int)$row['active_remaining_deliveries'] : 0;
            $row['active_plan_end_date'] = $row['active_plan_end_date'] ?: '';
            unset($row['is_active'], $row['is_online']);
        }

        return $rows;
    }
}

if (!function_exists('fetchMasterSheetDatasets')) {
    /**
     * Collects complete platform datasets for the Admin Dashboard Master Sheet export.
     */
    function fetchMasterSheetDatasets(PDO $pdo): array
    {
        if (function_exists('ensureDriverDutySchema')) {
            try {
                ensureDriverDutySchema($pdo);
            } catch (Throwable $e) {}
        }

        $vendors = fetchVendorReportRows($pdo, []);
        $customers = fetchUserReportRows($pdo, []);

        $hotels = $pdo->query("
            SELECT h.id, h.vendor_id, COALESCE(v.full_name, v.owner_name, '') AS vendor_name,
                   h.hotel_name, COALESCE(h.owner_name, '') AS owner_name,
                   COALESCE(h.mobile_number, '') AS mobile_number, COALESCE(h.email, '') AS email,
                   COALESCE(h.city, '') AS city, COALESCE(h.district, '') AS district,
                   COALESCE(h.taluka, '') AS taluka, COALESCE(h.state, '') AS state,
                   COALESCE(h.hotel_address, '') AS hotel_address,
                   COALESCE(h.fssai_number, '') AS fssai_number,
                   COALESCE(h.pan_number, '') AS pan_number,
                   COALESCE(h.aadhar_number, '') AS aadhar_number,
                   COALESCE(h.udyam_aadhar_number, '') AS udyam_aadhar_number,
                   h.created_at
            FROM hotels h
            LEFT JOIN vendors v ON v.id = h.vendor_id
            ORDER BY h.id DESC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $drivers = $pdo->query("
            SELECT d.id, d.vendor_id, COALESCE(v.full_name, v.business_name, 'Independent') AS vendor_name,
                   COALESCE(d.full_name, '') AS full_name, COALESCE(d.phone_number, '') AS phone_number,
                   COALESCE(d.email, '') AS email, COALESCE(d.vehicle_number, '') AS vehicle_number,
                   CASE WHEN d.is_online = 1 THEN 'Online' ELSE 'Offline' END AS online_status,
                   COALESCE(d.status, 'active') AS account_status,
                   COALESCE(d.district, '') AS district, COALESCE(d.state, '') AS state,
                   d.latitude, d.longitude,
                   COALESCE(d.last_duty_action, '') AS last_duty_action,
                   d.last_duty_at,
                   COALESCE(d.last_meter_photo_url, '') AS last_meter_photo_url,
                   COALESCE(d.last_selfie_photo_url, '') AS last_selfie_photo_url,
                   d.created_at
            FROM drivers d
            LEFT JOIN vendors v ON v.id = d.vendor_id
            ORDER BY d.id DESC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $orders = $pdo->query("
            SELECT o.order_id, o.created_at,
                   COALESCE(c.full_name, '') AS customer_name, COALESCE(c.phone_number, '') AS customer_phone,
                   COALESCE(h.hotel_name, '') AS hotel_name, COALESCE(h.city, '') AS city,
                   COALESCE(d.full_name, '') AS driver_name,
                   COALESCE(o.meal_type, 'Lunch') AS meal_type,
                   COALESCE(o.status, '') AS status,
                   COALESCE(o.payment_method, '') AS payment_method,
                   COALESCE(o.subtotal, 0.00) AS subtotal,
                   COALESCE(o.delivery_fee, 0.00) AS delivery_fee,
                   COALESCE(o.tiffin_charge, 0.00) AS tiffin_charge,
                   COALESCE(o.wallet_deducted, 0.00) AS wallet_deducted,
                   COALESCE(o.grand_total, 0.00) AS grand_total,
                   COALESCE(o.delivery_address, '') AS delivery_address
            FROM orders o
            LEFT JOIN customers c ON c.id = o.customer_id
            LEFT JOIN hotels h ON h.id = o.hotel_id
            LEFT JOIN drivers d ON d.id = o.driver_id
            ORDER BY o.order_id DESC
            LIMIT 5000
        ")->fetchAll(PDO::FETCH_ASSOC);

        $subscriptions = $pdo->query("
            SELECT cs.id, cs.customer_id, COALESCE(c.full_name, '') AS customer_name,
                   COALESCE(c.phone_number, '') AS customer_phone,
                   COALESCE(pl.plan_name, sp.plan_name, CONCAT('Plan #', cs.plan_id)) AS plan_name,
                   COALESCE(pl.price, sp.price, 0.00) AS plan_price,
                   cs.status, cs.total_deliveries, cs.remaining_deliveries,
                   COALESCE(cs.complementary_meals_remaining, 0) AS complementary_meals_remaining,
                   cs.start_date, cs.end_date, cs.created_at
            FROM customer_subscriptions cs
            LEFT JOIN customers c ON c.id = cs.customer_id
            LEFT JOIN plans pl ON cs.plan_id = pl.id
            LEFT JOIN subscription_plans sp ON cs.plan_id = sp.id
            ORDER BY cs.id DESC
            LIMIT 5000
        ")->fetchAll(PDO::FETCH_ASSOC);

        $payouts = [];
        try {
            $payouts = $pdo->query("
                SELECT p.id, p.vendor_id, COALESCE(v.full_name, v.owner_name, '') AS vendor_name,
                       p.payout_cycle, p.eligible_earnings, p.commission_deductions,
                       p.net_payout_amount, p.mode, p.status, COALESCE(p.utr, '') AS utr,
                       COALESCE(p.razorpay_payout_id, '') AS razorpay_payout_id,
                       p.initiated_at, p.processed_at, p.created_at
                FROM razorpay_vendor_payouts p
                LEFT JOIN vendors v ON v.id = p.vendor_id
                ORDER BY p.id DESC
                LIMIT 5000
            ")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {}

        $locationRevenue = $pdo->query("
            SELECT
                COALESCE(NULLIF(TRIM(h.city), ''), NULLIF(TRIM(h.district), ''), 'Unspecified') AS city,
                COUNT(o.order_id) AS total_orders,
                COALESCE(SUM(CASE WHEN o.status != 'cancelled' THEN o.grand_total ELSE 0 END), 0.00) AS gross_revenue
            FROM orders o
            LEFT JOIN hotels h ON h.id = o.hotel_id
            GROUP BY city
            ORDER BY gross_revenue DESC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $totalRevenue = 0.0;
        $activeOrdersCount = 0;
        foreach ($orders as $o) {
            if (strtolower((string)($o['status'] ?? '')) !== 'cancelled') {
                $totalRevenue += (float)($o['grand_total'] ?? 0);
                $activeOrdersCount++;
            }
        }
        $activeSubsCount = 0;
        foreach ($subscriptions as $s) {
            if (strtoupper((string)($s['status'] ?? '')) === 'ACTIVE') {
                $activeSubsCount++;
            }
        }

        $summary = [
            ['Metric' => 'Report Generated At (IST)', 'Value' => date('Y-m-d H:i:s')],
            ['Metric' => 'Total Vendors', 'Value' => count($vendors)],
            ['Metric' => 'Total Hotels / Messes', 'Value' => count($hotels)],
            ['Metric' => 'Total Customers', 'Value' => count($customers)],
            ['Metric' => 'Total Delivery Drivers', 'Value' => count($drivers)],
            ['Metric' => 'Active Subscriptions', 'Value' => $activeSubsCount],
            ['Metric' => 'Total Orders (Exported)', 'Value' => count($orders)],
            ['Metric' => 'Non-Cancelled Orders', 'Value' => $activeOrdersCount],
            ['Metric' => 'Gross Revenue (INR)', 'Value' => number_format($totalRevenue, 2, '.', '')],
            ['Metric' => 'Payout Records', 'Value' => count($payouts)],
        ];

        return [
            'generated_at'     => date('Y-m-d H:i:s'),
            'summary'          => $summary,
            'location_revenue' => $locationRevenue,
            'vendors'          => $vendors,
            'hotels'           => $hotels,
            'customers'        => $customers,
            'drivers'          => $drivers,
            'orders'           => $orders,
            'subscriptions'    => $subscriptions,
            'payouts'          => $payouts,
        ];
    }
}
