<?php
declare(strict_types=1);

require_once __DIR__ . '/shop-customer-orders.php';
require_once __DIR__ . '/shop-returns.php';
require_once __DIR__ . '/shop-precancel-ledger.php';

function shop_order_requests_available(PDO $db): bool
{
    $stmt = $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'shop_order_requests'");
    return (int) $stmt->fetchColumn() === 1;
}

function shop_order_requests_for_order(PDO $db, int $orderId): array
{
    if (!shop_order_requests_available($db)) return [];
    $stmt = $db->prepare('SELECT * FROM shop_order_requests WHERE order_id = ? ORDER BY id DESC');
    $stmt->execute([$orderId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function shop_order_request_pending_cancel(PDO $db, int $orderId): bool
{
    if (!shop_order_requests_available($db)) return false;
    $stmt = $db->prepare("SELECT COUNT(*) FROM shop_order_requests WHERE order_id = ? AND request_type = 'cancel' AND status = 'pending'");
    $stmt->execute([$orderId]);
    return (int) $stmt->fetchColumn() > 0;
}

function shop_order_request_assert_no_cancel_hold(PDO $db, int $orderId): void
{
    if (shop_order_request_pending_cancel($db, $orderId)) {
        throw new InvalidArgumentException('A customer cancellation request is pending. Review it before sending this order to fulfillment.');
    }
}

function shop_order_request_can_cancel(array $order, array $fulfillments): bool
{
    if (($order['payment_status'] ?? '') !== 'paid' || ($order['order_status'] ?? '') !== 'paid' || !$fulfillments) return false;
    foreach ($fulfillments as $f) {
        if (($f['status'] ?? '') !== 'pending' || !empty($f['provider_order_id']) || !empty($f['submitted_at']) || !empty($f['shipped_at']) || !empty($f['delivered_at'])) return false;
        if (!in_array($f['fulfillment_provider'] ?? '', ['printful', 'printify'], true)) return false;
    }
    return true;
}

function shop_order_request_limits(PDO $db, array $order, array $items, array $fulfillments): array
{
    if (!in_array($order['payment_status'] ?? '', ['paid', 'partially_refunded'], true)) return [];
    $type = shop_order_request_can_cancel($order, $fulfillments) && !shop_precancel_record($db,(int) $order['id']) ? 'cancel' : 'return';
    $shipped = $type === 'return' && shop_returns_table_exists($db)
        ? shop_return_shipped_quantities($db, (int) $order['id']) : [];
    $limits = [];
    foreach ($items as $item) {
        if (empty($item['requires_shipping'])) continue;
        $id = (int) $item['id'];
        $max = $type === 'cancel' ? (int) $item['quantity'] :
            max(0, min((int) $item['quantity'], (int) ($shipped[$id] ?? 0)) - shop_return_received_quantity($db, $id));
        if ($max > 0) $limits[$id] = $max;
    }
    return $limits ? ['type' => $type, 'quantities' => $limits] : [];
}

function shop_order_request_validate_quantities(array $posted, array $limits): array
{
    $selected = [];
    foreach ($posted as $id => $raw) {
        if (!is_scalar($raw) || preg_match('/^[0-9]+$/D', (string) $id) !== 1 || preg_match('/^[0-9]+$/D', (string) $raw) !== 1) throw new InvalidArgumentException('Choose valid item quantities.');
        $quantity = (int) $raw;
        if ($quantity === 0) continue;
        if (!isset($limits[(int) $id]) || $quantity > $limits[(int) $id]) throw new InvalidArgumentException('An item quantity is no longer eligible.');
        $selected[(int) $id] = $quantity;
    }
    if (!$selected) throw new InvalidArgumentException('Choose at least one item.');
    return $selected;
}

function shop_order_request_create(PDO $db, int $orderId, int $userId, string $email, string $type, array $posted, string $reason): void
{
    if (!shop_order_requests_available($db)) throw new InvalidArgumentException('Order requests are temporarily unavailable.');
    if ($userId < 1 || !shop_customer_order($db, $orderId, $userId, $email)) throw new InvalidArgumentException('Order not found.');
    if (!in_array($type, ['cancel', 'return'], true)) throw new InvalidArgumentException('Choose a valid request type.');
    $reason = trim($reason);
    if (mb_strlen($reason) > 255) throw new InvalidArgumentException('Please use 255 characters or fewer.');
    // Provider creation uses these exact per-fulfillment locks. Acquire them
    // before rechecking cancellation eligibility and recording a hold.
    $locks = [];
    try {
        if ($type === 'cancel') {
            foreach (shop_customer_fulfillments($db, $orderId) as $f) {
                $provider = (string) $f['fulfillment_provider'];
                if (!in_array($provider, ['printful','printify'], true)) throw new InvalidArgumentException('Contact support about this fulfillment.');
                $lock = 'llamascout_' . $provider . '_fulfillment_' . (int) $f['id'];
                $stmt = $db->prepare('SELECT GET_LOCK(?, 10)');
                $stmt->execute([$lock]);
                if ((int) $stmt->fetchColumn() !== 1) throw new RuntimeException('Order fulfillment is busy.');
                $locks[] = $lock;
            }
        }
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT id FROM shop_orders WHERE id = ? FOR UPDATE');
        $stmt->execute([$orderId]);
        if (!$stmt->fetchColumn()) throw new InvalidArgumentException('Order not found.');
        $order = shop_customer_order($db, $orderId, $userId, $email);
        if (!$order) throw new InvalidArgumentException('Order not found.');
        foreach (shop_order_requests_for_order($db, $orderId) as $request) {
            if ($request['status'] === 'pending') throw new InvalidArgumentException('There is already a request awaiting review for this order.');
        }
        $items = shop_customer_order_items($db, $orderId);
        $fulfillments = shop_customer_fulfillments($db, $orderId);
        if ($type === 'cancel') {
            $currentLocks = array_map(fn($f) => 'llamascout_' . (string) $f['fulfillment_provider'] . '_fulfillment_' . (int) $f['id'], $fulfillments);
            if ($locks !== $currentLocks) throw new InvalidArgumentException('Fulfillment changed; refresh the order.');
        }
        $limits = shop_order_request_limits($db, $order, $items, $fulfillments);
        if (($limits['type'] ?? '') !== $type) throw new InvalidArgumentException('This order is no longer eligible for that request.');
        $selected = shop_order_request_validate_quantities($posted, $limits['quantities']);
        $snapshot = [];
        foreach ($items as $item) {
            $id = (int) $item['id'];
            if (isset($selected[$id])) $snapshot[] = ['item_id' => $id, 'name' => (string) $item['product_name'], 'variant' => (string) ($item['variant_name'] ?? ''), 'quantity' => $selected[$id]];
        }
        $stmt = $db->prepare("INSERT INTO shop_order_requests (order_id, requested_by, request_type, items_json, reason, status) VALUES (?, ?, ?, ?, ?, 'pending')");
        $stmt->execute([$orderId, $userId, $type, json_encode($snapshot, JSON_THROW_ON_ERROR), $reason !== '' ? $reason : null]);
        $requestId = (int) $db->lastInsertId();
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    } finally {
        foreach (array_reverse($locks) as $lock) {
            $stmt = $db->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([$lock]);
        }
    }
    if (function_exists('shop_send_followup_safely')) {
        shop_send_followup_safely($db, 'request', $requestId);
    }
}

function shop_order_request_review(PDO $db, int $orderId, int $requestId, int $adminId, string $status): void
{
    if (!in_array($status, ['resolved','declined'], true)) throw new InvalidArgumentException('Choose a valid review action.');
    $db->beginTransaction();
    try {
        $lock = $db->prepare('SELECT id FROM shop_orders WHERE id = ? FOR UPDATE');
        $lock->execute([$orderId]);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('Order not found.');
        $cancel = shop_precancel_record($db,$orderId,true);
        if (shop_precancel_active($cancel) && (int) $cancel['request_id'] === $requestId) throw new InvalidArgumentException('A cancellation refund is already recorded. Recheck the refund instead of releasing its hold.');
        $stmt = $db->prepare("UPDATE shop_order_requests SET status = ?, reviewed_by = ?, reviewed_at = UTC_TIMESTAMP() WHERE id = ? AND order_id = ? AND status = 'pending'");
        $stmt->execute([$status, $adminId, $requestId, $orderId]);
        if ($stmt->rowCount() !== 1) throw new InvalidArgumentException('This request has already been reviewed.');
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    if (function_exists('shop_send_followup_safely')) {
        shop_send_followup_safely($db, 'request', $requestId);
    }
}

function shop_order_pending_request_ids(PDO $db): array
{
    if (!shop_order_requests_available($db)) return [];
    return array_map('intval', $db->query("SELECT DISTINCT order_id FROM shop_order_requests WHERE status = 'pending'")->fetchAll(PDO::FETCH_COLUMN));
}
