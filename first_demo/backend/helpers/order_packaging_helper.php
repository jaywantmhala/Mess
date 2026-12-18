<?php
/**
 * Order Packaging Type Helpers
 * Canonical values:
 *   - 'tiffin'  : Reusable mess tiffin box (requires return on next order)
 *   - 'packing' : Disposable container & silicon/silver foil packing (no tiffin return required)
 */

function normalizePackagingType($raw): string
{
    $val = strtolower(trim((string) $raw));
    if (in_array($val, ['packing', 'polythene', 'plastic', 'foil', 'container'], true)) {
        return 'packing';
    }
    return 'tiffin';
}

function ensureOrderPackagingColumn(PDO $pdo): bool
{
    static $ensured = null;
    if ($ensured === true) {
        return true;
    }

    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `orders` LIKE 'packaging_type'")->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($cols)) {
            $ensured = true;
            return true;
        }
        $pdo->exec("ALTER TABLE `orders` ADD COLUMN `packaging_type` VARCHAR(32) NOT NULL DEFAULT 'tiffin' AFTER `meal_type`");
        $ensured = true;
        return true;
    } catch (Throwable $e) {
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM `orders` LIKE 'packaging_type'")->fetchAll(PDO::FETCH_COLUMN);
            if (!empty($cols)) {
                $ensured = true;
                return true;
            }
        } catch (Throwable $ignored) {}
        return false;
    }
}
