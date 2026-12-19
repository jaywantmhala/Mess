<?php
/**
 * cart_summary.php — Shared helper: returns cart summary array for a customer.
 * Included by add.php, list.php, update.php — NOT a standalone endpoint.
 */

require_once __DIR__ . '/../../helpers/tiffin_charge_helper.php';
require_once __DIR__ . '/../../helpers/subscription_helper.php';

if (!function_exists('getCartSummary')) {
    function getCartSummary(PDO $pdo, int $customerId): array
    {
        $stmt = $pdo->prepare(
            "SELECT
                ci.cart_item_id,
                ci.menu_item_id,
                m.food_name AS name,
                m.price,
                ci.quantity,
                (m.price * ci.quantity) AS subtotal,
                m.image_url,
                m.food_type,
                ci.hotel_id,
                ci.customizations,
                h.hotel_name AS hotel_name,
                h.vendor_id AS vendor_id
             FROM cart_items ci
             JOIN menus  m ON m.id = ci.menu_item_id
             JOIN hotels h ON h.id = ci.hotel_id
             WHERE ci.customer_id = ?
             ORDER BY ci.cart_item_id ASC"
        );
        $stmt->execute([$customerId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $activeSub = getActiveSubscriptionRow($pdo, $customerId, false);
        $compState = resolveComplementaryMealState($pdo, $customerId, $activeSub);
        $isComplementaryMeal = $compState['is_complementary_meal_next'];

        if (empty($rows)) {
            $areaInfo = resolveAreaTiffinCharge($pdo, $customerId);
            $emptyTiffin = $isComplementaryMeal ? 0.0 : (float)($areaInfo['tiffin_charge'] > 0 ? $areaInfo['tiffin_charge'] : 50.0);
            return [
                'items'                       => [],
                'hotel'                       => null,
                'total_quantity'              => 0,
                'subtotal'                    => '0.00',
                'original_subtotal'           => '0.00',
                'delivery_fee'                => '0.00',
                'tax_amount'                  => '0.00',
                'grand_total'                 => '0.00',
                'tiffin_charge'               => number_format($emptyTiffin, 2, '.', ''),
                'original_tiffin_charge'      => number_format((float)($areaInfo['original_tiffin_charge'] ?? 0.0), 2, '.', ''),
                'discount_percentage'         => (float)($areaInfo['discount_percentage'] ?? 0.0),
                'has_discount'                => !empty($areaInfo['has_discount']),
                'area_name'                   => $areaInfo['area_name'],
                'is_complementary_meal'       => $isComplementaryMeal,
                'complementary_vendor_mismatch' => false,
                'locked_vendor_id'            => $compState['locked_vendor_id'],
                'locked_hotel_id'             => $compState['locked_hotel_id'],
                'locked_hotel_name'           => $compState['locked_hotel_name'],
            ];
        }

        $items         = [];
        $subtotal      = 0.0;
        $totalQuantity = 0;
        $hotelId       = (int) $rows[0]['hotel_id'];
        $vendorId      = (int) $rows[0]['vendor_id'];
        $hotelName     = $rows[0]['hotel_name'];

        foreach ($rows as $row) {
            $itemSubtotal  = (float) $row['price'] * (int) $row['quantity'];
            $subtotal     += $itemSubtotal;
            $totalQuantity += (int) $row['quantity'];

            $customizations = null;
            if (!empty($row['customizations'])) {
                $decoded = json_decode($row['customizations'], true);
                $customizations = is_array($decoded) ? $decoded : [$row['customizations']];
            }

            $items[] = [
                'cart_item_id'   => (int)    $row['cart_item_id'],
                'menu_item_id'   => (int)    $row['menu_item_id'],
                'name'           =>          $row['name'],
                'price'          => number_format((float) $row['price'], 2, '.', ''),
                'quantity'       => (int)    $row['quantity'],
                'subtotal'       => number_format($itemSubtotal, 2, '.', ''),
                'image_url'      =>          $row['image_url'],
                'food_type'      =>          $row['food_type'],
                'customizations' =>          $customizations,
            ];
        }

        $areaInfo = resolveAreaTiffinCharge($pdo, $customerId, $hotelId);
        $unitTiffinCharge = (float)$areaInfo['tiffin_charge'];
        if ($unitTiffinCharge <= 0) {
            $unitTiffinCharge = 50.00;
        }
        $unitOrigTiffin = (float)($areaInfo['original_tiffin_charge'] ?? 0.0);
        $areaName = $areaInfo['area_name'];

        $deliveryFee = 0.00;
        $taxAmount   = 0.00;
        $originalSubtotal = $subtotal;
        $vendorMismatch = ($isComplementaryMeal && $compState['locked_vendor_id'] !== null && $vendorId !== (int)$compState['locked_vendor_id']);

        $effectiveQty = max(1, $totalQuantity);
        if ($isComplementaryMeal) {
            // Only 1 meal is complementary (FREE); any extra items beyond 1 are charged normally.
            $paidQty = max(0, $effectiveQty - 1);
            $freeItemUnitPrice = (float)($rows[0]['price'] ?? 0.0);
            $subtotal     = $paidQty > 0 ? round(max(0.0, $subtotal - $freeItemUnitPrice), 2) : 0.00;
            $tiffinCharge = round($unitTiffinCharge * $paidQty, 2);
            $totalOrigTiffin = round($unitOrigTiffin * $paidQty, 2);
        } else {
            $tiffinCharge = round($unitTiffinCharge * $effectiveQty, 2);
            $totalOrigTiffin = round($unitOrigTiffin * $effectiveQty, 2);
        }

        $grandTotal  = round($subtotal + $deliveryFee + $taxAmount + $tiffinCharge, 2);

        return [
            'items'                         => $items,
            'hotel'                         => ['id' => $hotelId, 'vendor_id' => $vendorId, 'name' => $hotelName],
            'total_quantity'                => $totalQuantity,
            'subtotal'                      => number_format($subtotal,     2, '.', ''),
            'original_subtotal'             => number_format($originalSubtotal, 2, '.', ''),
            'delivery_fee'                  => number_format($deliveryFee,  2, '.', ''),
            'tax_amount'                    => number_format($taxAmount,    2, '.', ''),
            'grand_total'                   => number_format($grandTotal,   2, '.', ''),
            'unit_tiffin_charge'            => number_format($unitTiffinCharge, 2, '.', ''),
            'tiffin_charge'                 => number_format($tiffinCharge, 2, '.', ''),
            'original_tiffin_charge'        => number_format($totalOrigTiffin, 2, '.', ''),
            'discount_percentage'           => (float)($areaInfo['discount_percentage'] ?? 0.0),
            'has_discount'                  => !empty($areaInfo['has_discount']),
            'area_name'                     => $areaName,
            'is_complementary_meal'         => $isComplementaryMeal,
            'complementary_vendor_mismatch' => $vendorMismatch,
            'locked_vendor_id'              => $compState['locked_vendor_id'],
            'locked_hotel_id'               => $compState['locked_hotel_id'],
            'locked_hotel_name'             => $compState['locked_hotel_name'],
        ];
    }
}
