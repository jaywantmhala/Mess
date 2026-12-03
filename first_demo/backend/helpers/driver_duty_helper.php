<?php
/**
 * Driver Duty & Vehicle Meter / Selfie Verification Helper
 *
 * Manages schema initialization (`driver_duty_logs` + `drivers` audit columns)
 * and secure validation/storage of mandatory meter and selfie photos uploaded
 * whenever a driver goes Online or Offline.
 */

if (!function_exists('ensureDriverDutySchema')) {
    function ensureDriverDutySchema(PDO $pdo): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `driver_duty_logs` (
                `id`               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `driver_id`        INT UNSIGNED NOT NULL,
                `action_type`      ENUM('ONLINE', 'OFFLINE') NOT NULL,
                `meter_photo_url`  VARCHAR(500) NOT NULL,
                `selfie_photo_url` VARCHAR(500) NOT NULL,
                `odometer_reading` VARCHAR(50) DEFAULT NULL,
                `latitude`         DECIMAL(10,7) DEFAULT NULL,
                `longitude`        DECIMAL(10,7) DEFAULT NULL,
                `created_at`       DATETIME DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_duty_driver` (`driver_id`),
                KEY `idx_duty_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $columns = [
            'last_meter_photo_url'  => "VARCHAR(500) DEFAULT NULL",
            'last_selfie_photo_url' => "VARCHAR(500) DEFAULT NULL",
            'last_duty_action'      => "VARCHAR(20) DEFAULT NULL",
            'last_duty_at'          => "DATETIME DEFAULT NULL",
        ];

        $colStmt = $pdo->query("SHOW COLUMNS FROM `drivers`");
        $existing = [];
        foreach ($colStmt->fetchAll(PDO::FETCH_ASSOC) as $col) {
            $existing[$col['Field']] = true;
        }

        foreach ($columns as $colName => $definition) {
            if (!isset($existing[$colName])) {
                $pdo->exec("ALTER TABLE `drivers` ADD COLUMN `{$colName}` {$definition}");
            }
        }
    }
}

if (!function_exists('saveDriverVerificationUpload')) {
    /**
     * Validates and saves an uploaded verification image (meter photo or selfie)
     * into `uploads/driver_duty/` and returns its public URL.
     *
     * @throws Exception with HTTP status code on invalid or missing file
     */
    function saveDriverVerificationUpload(string $fieldName, string $label, int $driverId): string
    {
        if (!isset($_FILES[$fieldName]) || !is_array($_FILES[$fieldName])) {
            throw new Exception("{$label} is required.", 422);
        }

        $file = $_FILES[$fieldName];
        $errCode = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errCode !== UPLOAD_ERR_OK) {
            $msg = "{$label} could not be uploaded.";
            if ($errCode === UPLOAD_ERR_NO_FILE) {
                $msg = "{$label} is required.";
            } elseif ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
                $msg = "{$label} exceeds the maximum upload size limit.";
            }
            throw new Exception($msg, 422);
        }

        if ((int)$file['size'] <= 0) {
            throw new Exception("{$label} file is empty.", 422);
        }

        $maxSize = 10 * 1024 * 1024; // 10 MB
        if ((int)$file['size'] > $maxSize) {
            throw new Exception("{$label} exceeds 10MB size limit.", 422);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        $allowedMimes = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
        ];
        if (!isset($allowedMimes[$mime])) {
            throw new Exception("{$label} must be a valid JPG, PNG, or WEBP image.", 422);
        }

        $ext = $allowedMimes[$mime];
        $safePrefix = preg_replace('/[^a-z0-9_]/i', '', $fieldName);
        $safeFilename = "driver_{$driverId}_{$safePrefix}_" . time() . '_' . bin2hex(random_bytes(5)) . '.' . $ext;

        $rootDir = realpath(__DIR__ . '/..');
        if ($rootDir === false) {
            throw new Exception("Unable to resolve upload directory.", 500);
        }
        $uploadDir = $rootDir . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'driver_duty';
        if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0755, true)) {
            throw new Exception("Failed to initialize upload directory.", 500);
        }

        $destination = $uploadDir . DIRECTORY_SEPARATOR . $safeFilename;
        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            throw new Exception("Failed to store {$label} on server.", 500);
        }

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $scheme = $isHttps ? 'https://' : 'http://';
        $host = $_SERVER['HTTP_HOST'] ?? 'hungrilyfoods.com';
        return $scheme . $host . '/uploads/driver_duty/' . $safeFilename;
    }
}
