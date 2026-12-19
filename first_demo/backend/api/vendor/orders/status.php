<?php
// backend/api/vendor/orders/status.php
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../helpers/jwt.php';
require_once __DIR__ . '/../../../helpers/response.php';
require_once __DIR__ . '/../../../helpers/fcm.php';
require_once __DIR__ . '/../../../helpers/ably_helper.php';

// ── JWT Authentication ────────────────────────────────────────────────────────
$token   = JWT::getBearerToken();
$payload = $token ? JWT::verify($token) : null;

if (!$payload || ($payload['role'] ?? '') !== 'vendor') {
    sendError('Unauthorized access. Vendor token required.', 401);
}

$vendorId = (int)$payload['sub'];

// Read JSON input
$input = json_decode(file_get_contents('php://input'), true);
$orderId = isset($input['order_id']) ? (int)$input['order_id'] : 0;
$status = isset($input['status']) ? trim($input['status']) : '';

if ($orderId <= 0 || empty($status)) {
    sendError('Required fields: order_id and status.', 400);
}

// Validate status enum
$validStatuses = ['created_order', 'accepted', 'rejected', 'preparing', 'ready', 'completed', 'cancelled'];
if (!in_array($status, $validStatuses)) {
    sendError('Invalid order status. Allowed: ' . implode(', ', $validStatuses), 400);
}

try {
    $pdo = getDBConnection();
    
    // Check if order exists and belongs to this vendor
    $checkStmt = $pdo->prepare("
        SELECT o.status, o.customer_id, o.hotel_id, h.vendor_id, h.photo_url
        FROM orders o
        JOIN hotels h ON o.hotel_id = h.id
        WHERE o.order_id = ?
    ");
    $checkStmt->execute([$orderId]);
    $order = $checkStmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        sendError('Order not found.', 404);
    }

    if ((int)$order['vendor_id'] !== $vendorId) {
        sendError('Forbidden. You do not manage this hotel\'s orders.', 403);
    }

    if ($status === 'completed') {
        require_once __DIR__ . '/../../../helpers/vendor_wallet_helper.php';
        VendorWalletHelper::ensureVendorWalletSchema($pdo);
    }

    $pdo->beginTransaction();

    $lockStmt = $pdo->prepare("
        SELECT status, customer_id, subscription_id, is_subscription_order,
               COALESCE(is_complementary_meal, 0) AS is_complementary_meal,
               COALESCE(delivery_counted, 0) AS delivery_counted,
               COALESCE(wallet_deducted, 0.00) AS wallet_deducted
        FROM orders
        WHERE order_id = ?
        FOR UPDATE
    ");
    $lockStmt->execute([$orderId]);
    $lockedOrder = $lockStmt->fetch(PDO::FETCH_ASSOC);
    $previousStatus = $lockedOrder ? (string)$lockedOrder['status'] : '';

    // Prevent reverting already completed orders back to rejected/cancelled
    if ($previousStatus === 'completed' && in_array($status, ['rejected', 'cancelled'], true)) {
        $pdo->rollBack();
        sendError('Completed orders cannot be rejected or cancelled.', 422);
    }

    // Update the status in DB
    if ($status === 'completed') {
        $updateStmt = $pdo->prepare("UPDATE orders SET status = ?, updated_at = NOW() WHERE order_id = ?");
    } else {
        $updateStmt = $pdo->prepare("UPDATE orders SET status = ?, updated_at = NOW() WHERE order_id = ?");
    }
    $updateStmt->execute([$status, $orderId]);

    // Refund customer wallet & restore subscription delivery if transitioning newly to rejected/cancelled
    $refundedWalletAmount = 0.00;
    if (in_array($status, ['rejected', 'cancelled'], true) && !in_array($previousStatus, ['rejected', 'cancelled'], true) && $lockedOrder) {
        $deducted = round((float)($lockedOrder['wallet_deducted'] ?? 0.00), 2);
        $custId = (int)$lockedOrder['customer_id'];

        if ($deducted > 0 && $custId > 0) {
            $wLock = $pdo->prepare("SELECT wallet_id, balance, COALESCE(plan_credit_balance, 0.00) AS plan_credit_balance FROM wallets WHERE customer_id = ? FOR UPDATE");
            $wLock->execute([$custId]);
            $wRow = $wLock->fetch(PDO::FETCH_ASSOC);
            if ($wRow) {
                $wId = (int)$wRow['wallet_id'];
                // Idempotency guard so the same order refund cannot run twice
                $refundDesc = "Refund for " . $status . " Order #" . $orderId;
                $dupRefund = $pdo->prepare("SELECT id FROM wallet_transactions WHERE wallet_id = ? AND type = 'CREDIT' AND description LIKE ? LIMIT 1");
                $dupRefund->execute([$wId, "%Order #" . $orderId . "%"]);
                if (!$dupRefund->fetch()) {
                    $newBal = round((float)$wRow['balance'] + $deducted, 2);
                    $updW = $pdo->prepare("UPDATE wallets SET balance = ?, plan_credit_balance = plan_credit_balance + ? WHERE wallet_id = ?");
                    $updW->execute([$newBal, ($lockedOrder['is_subscription_order'] ? $deducted : 0.00), $wId]);
                    $insTxn = $pdo->prepare("INSERT INTO wallet_transactions (wallet_id, type, amount, description, balance_after) VALUES (?, 'CREDIT', ?, ?, ?)");
                    $insTxn->execute([$wId, $deducted, $refundDesc, $newBal]);
                    $refundedWalletAmount = $deducted;
                }
            }
        }

        $countedDeliveries = (int)($lockedOrder['delivery_counted'] ?? 0);
        if (!empty($lockedOrder['is_subscription_order']) && !empty($lockedOrder['subscription_id']) && $countedDeliveries > 0) {
            $subId = (int)$lockedOrder['subscription_id'];
            $isComp = ((int)$lockedOrder['is_complementary_meal'] === 1);
            $pdo->prepare("
                UPDATE customer_subscriptions
                SET remaining_deliveries = LEAST(total_deliveries, remaining_deliveries + ?),
                    completed_deliveries = GREATEST(0, completed_deliveries - ?),
                    complementary_meals_remaining = CASE WHEN ? = 1 THEN 1 ELSE complementary_meals_remaining END,
                    status = CASE WHEN status = 'COMPLETED' AND end_date >= CURDATE() THEN 'ACTIVE' ELSE status END,
                    updated_at = NOW()
                WHERE id = ?
            ")->execute([$countedDeliveries, $countedDeliveries, $isComp ? 1 : 0, $subId]);
            $pdo->prepare("UPDATE subscription_deliveries SET status = 'PENDING', order_id = NULL WHERE order_id = ?")->execute([$orderId]);
            $pdo->prepare("UPDATE orders SET delivery_counted = 0 WHERE order_id = ?")->execute([$orderId]);
        }
    }

    // If order is completed, process vendor wallet crediting (area tiffin charge) & subscription delivery deduction
    $creditedAmount = 0.00;
    if ($status === 'completed') {
        $creditedAmount = VendorWalletHelper::creditVendorWalletForOrder($pdo, $orderId);

        $orderSubStmt = $pdo->prepare("SELECT subscription_id, is_subscription_order, COALESCE(delivery_counted, 0) AS delivery_counted FROM orders WHERE order_id = ?");
        $orderSubStmt->execute([$orderId]);
        $orderSub = $orderSubStmt->fetch(PDO::FETCH_ASSOC);

        if ($orderSub && $orderSub['is_subscription_order'] && $orderSub['subscription_id']) {
            $subId = (int)$orderSub['subscription_id'];
            $alreadyCounted = ((int)($orderSub['delivery_counted'] ?? 0) > 0);

            // 1. Update subscription_deliveries status to COMPLETED
            $updDel = $pdo->prepare("UPDATE subscription_deliveries SET status = 'COMPLETED' WHERE order_id = ?");
            $updDel->execute([$orderId]);

            // 2. Fetch subscription for update
            if ($previousStatus !== 'completed') {
                $qtyStmt = $pdo->prepare("SELECT COALESCE(SUM(quantity), 1) FROM order_items WHERE order_id = ?");
                $qtyStmt->execute([$orderId]);
                $orderQty = max(1, (int)$qtyStmt->fetchColumn());

                $subDataStmt = $pdo->prepare("SELECT remaining_deliveries, completed_deliveries, total_deliveries, customer_id FROM customer_subscriptions WHERE id = ? FOR UPDATE");
                $subDataStmt->execute([$subId]);
                $subData = $subDataStmt->fetch(PDO::FETCH_ASSOC);

                if ($subData) {
                    $decQty = min((int)$subData['remaining_deliveries'], $orderQty);
                    $rem = $alreadyCounted
                        ? max(0, (int)$subData['remaining_deliveries'])
                        : max(0, (int)$subData['remaining_deliveries'] - $decQty);
                    $comp = $alreadyCounted
                        ? (int)$subData['completed_deliveries']
                        : (int)$subData['completed_deliveries'] + $decQty;
                    
                    $newStatus = 'ACTIVE';
                    $expiryTime = null;
                    if ($rem === 0) {
                        $newStatus = 'COMPLETED';
                        $expiryTime = date('Y-m-d H:i:s');
                    }

                    $updSub = $pdo->prepare("
                        UPDATE customer_subscriptions 
                        SET remaining_deliveries = ?, 
                            completed_deliveries = ?, 
                            status = ?, 
                            expiration_timestamp = ?,
                            updated_at = NOW() 
                        WHERE id = ?
                    ");
                    $updSub->execute([$rem, $comp, $newStatus, $expiryTime, $subId]);

                    if ($rem === 0) {
                        // Cancel any remaining PENDING deliveries
                        $cancelDel = $pdo->prepare("UPDATE subscription_deliveries SET status = 'CANCELLED' WHERE subscription_id = ? AND status = 'PENDING'");
                        $cancelDel->execute([$subId]);
                        
                        // Send FCM notification
                        FcmHelper::sendToCustomer((int)$subData['customer_id'], "🍽️ Subscription Completed", "You have received all meals in your subscription. Renew now to get more meals!");
                    }
                }
            }
        }
    }

    $pdo->commit();

    $customerId = (int)$order['customer_id'];
    $hotelId = (int)$order['hotel_id'];

    // ── Send real-time notification via Ably ─────────────────
    try {
        $statusData = [
            'order_id'    => $orderId,
            'customer_id' => $customerId,
            'hotel_id'    => $hotelId,
            'vendor_id'   => $vendorId,
            'status'      => $status
        ];
        AblyHelper::publishOrderUpdate($orderId, $statusData);
        AblyHelper::publish('ORDER_STATUS_UPDATED', $statusData, AblyHelper::getVendorChannel($vendorId));

        if ($status === 'completed' && $creditedAmount > 0) {
            AblyHelper::publish('VENDOR_WALLET_UPDATED', [
                'order_id'      => $orderId,
                'vendor_id'     => $vendorId,
                'hotel_id'      => $hotelId,
                'credit_amount' => (float)$creditedAmount,
                'status'        => 'completed'
            ], AblyHelper::getVendorChannel($vendorId));

            AblyHelper::publish('VENDOR_WALLET_UPDATED', [
                'order_id'      => $orderId,
                'vendor_id'     => $vendorId,
                'credit_amount' => (float)$creditedAmount,
                'status'        => 'completed'
            ]);
        }

        // Send FCM Notifications
        $statusBody = "Your order #$orderId status has changed to: $status";
        if ($status === 'preparing') {
            $statusBody = "Your order #$orderId is being prepared.";
        } elseif ($status === 'ready') {
            $statusBody = "Your order #$orderId is ready for pickup.";
        } elseif ($status === 'completed') {
            $statusBody = "Your order #$orderId has been delivered and completed.";
        } elseif ($status === 'cancelled') {
            $statusBody = "Your order #$orderId has been cancelled.";
        } elseif ($status === 'rejected') {
            $statusBody = "Your order #$orderId has been rejected by the kitchen.";
        } elseif ($status === 'accepted') {
            $statusBody = "Your order #$orderId has been accepted by the kitchen.";
        }

        FcmHelper::sendToCustomer($customerId, "Order Status Update", $statusBody, [
            'order_id'  => (string)$orderId,
            'event'     => 'ORDER_STATUS_UPDATED',
            'status'    => $status,
            'image_url' => $order['photo_url'] ?? ''
        ]);
    } catch (Throwable $e) {
        error_log("Notification error in status.php: " . $e->getMessage());
    }

    sendSuccess('Order status updated successfully.', [
        'order_id'               => $orderId,
        'status'                 => $status,
        'credited_amount'        => (float)$creditedAmount,
        'refunded_wallet_amount' => (float)$refundedWalletAmount,
    ]);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
    sendError('Database or system error: ' . $e->getMessage(), 500);
}
