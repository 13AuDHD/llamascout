<?php

declare(strict_types=1);

require_once __DIR__ . '/shop-returns.php';
require_once __DIR__ . '/shop-precancel-ledger.php';

function shop_item_refund_table_exists(PDO $db): bool
{
    $stmt = $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'shop_item_refunds'");
    return $stmt && (int) $stmt->fetchColumn() === 1;
}

function shop_item_refund_rows(PDO $db, int $orderId): array
{
    if (!shop_item_refund_table_exists($db)) {
        return [];
    }
    $stmt = $db->prepare('SELECT * FROM shop_item_refunds WHERE order_id = ? ORDER BY id DESC');
    $stmt->execute([$orderId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function shop_item_refund_active(string $status): bool
{
    return !in_array(strtolower($status), ['failed', 'canceled', 'cancelled'], true);
}

function shop_item_refund_has_active_history(PDO $db, int $orderId): bool
{
    if (shop_precancel_active(shop_precancel_record($db,$orderId))) return true;
    foreach (shop_item_refund_rows($db, $orderId) as $row) {
        if (shop_item_refund_active((string) $row['status'])) {
            return true;
        }
    }
    return false;
}

/** Match the original item snapshots to Stripe's actual paid line amounts.
 * An ambiguous match is not a license to estimate a refund.
 */
function shop_item_refund_match_lines(array $items, array $lines): array
{
    if (!$items || count($items) !== count($lines)) {
        throw new InvalidArgumentException('Stripe line items do not match this order.');
    }
    $matched = [];
    $used = [];
    foreach ($items as $item) {
        $name = trim((string) ($item['product_name'] ?? ''));
        $variant = trim((string) ($item['variant_name'] ?? ''));
        if ($variant !== '' && strcasecmp($variant, 'Standard') !== 0) {
            $name .= ' - ' . $variant;
        }
        $quantity = (int) ($item['quantity'] ?? 0);
        $currency = strtolower((string) ($item['currency'] ?? ''));
        $subtotal = (int) ($item['unit_price_cents'] ?? 0) * $quantity;
        if ((int) ($item['id'] ?? 0) < 1 || $quantity < 1 || $subtotal < 1) {
            throw new InvalidArgumentException('An order line is missing its original purchase information.');
        }
        $candidates = [];
        foreach ($lines as $line) {
            if ((string) ($line->description ?? '') === $name
                && (int) ($line->quantity ?? 0) === $quantity
                && strtolower((string) ($line->currency ?? '')) === $currency
                && (int) ($line->amount_subtotal ?? -1) === $subtotal
                && isset($line->amount_total)
                && (int) $line->amount_total >= 0
                && trim((string) ($line->id ?? '')) !== '') {
                $candidates[] = $line;
            }
        }
        if (count($candidates) !== 1 || isset($used[(string) $candidates[0]->id])) {
            throw new InvalidArgumentException('The paid Stripe line cannot be identified uniquely. Review in Stripe instead of guessing.');
        }
        $line = $candidates[0];
        $used[(string) $line->id] = true;
        $matched[(int) $item['id']] = $line;
    }
    return $matched;
}

/** Allocate the paid line total (including its actual tax/discounts) to units.
 * Cumulative integer allocation means all units sum exactly to the paid line.
 * Shipping is not included in a Checkout merchandise line.
 */
function shop_item_refund_amount(int $lineTotal, int $ordered, int $previous, int $quantity): int
{
    if ($lineTotal < 0 || $ordered < 1 || $previous < 0 || $quantity < 1
        || $previous > $ordered || $quantity > $ordered - $previous) {
        throw new InvalidArgumentException('Invalid item refund quantity.');
    }
    return intdiv($lineTotal * ($previous + $quantity), $ordered)
        - intdiv($lineTotal * $previous, $ordered);
}

function shop_item_refund_order(PDO $db, int $orderId): array
{
    if (!shop_item_refund_table_exists($db)) {
        throw new InvalidArgumentException('Install the item refund ledger migration before issuing item refunds.');
    }
    if (!function_exists('shop_return_shipped_quantities')) {
        throw new InvalidArgumentException('Install the per-item shipped return eligibility fix before issuing item refunds.');
    }
    $stmt = $db->prepare('SELECT * FROM shop_orders WHERE id = ? LIMIT 1');
    $stmt->execute([$orderId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order || (string) $order['payment_status'] !== 'paid'
        || empty($order['inventory_committed_at'])
        || empty($order['stripe_payment_intent_id'])
        || empty($order['stripe_checkout_session_id'])) {
        throw new InvalidArgumentException('Only a paid, fulfilled Shop order with verified payment details can use item refunds.');
    }
    $fullRefund = shop_refund_for_order($db, $orderId);
    if ($fullRefund && shop_item_refund_active((string) $fullRefund['status'])) {
        throw new InvalidArgumentException('A full-order refund already exists or is pending.');
    }
    return $order;
}

function shop_item_refund_remote_history(object $stripe, array $order, array $rows, ?array $retry = null): ?object
{
    $list = $stripe->refunds->all(['payment_intent' => (string) $order['stripe_payment_intent_id'], 'limit' => 100]);
    if (!empty($list->has_more)) {
        throw new InvalidArgumentException('Refund history is too large to safely reconcile automatically.');
    }
    $known = [];
    foreach ($rows as $row) {
        if (!empty($row['stripe_refund_id'])) {
            $known[(string) $row['stripe_refund_id']] = $row;
        }
    }
    $foundRetry = null;
    $seen = [];
    foreach ($list->data ?? [] as $refund) {
        $id = (string) ($refund->id ?? '');
        $status = strtolower((string) ($refund->status ?? ''));
        if ($retry && (string) ($refund->metadata->llama_item_refund_key ?? '') === (string) $retry['request_key']) {
            if ($foundRetry !== null) {
                throw new InvalidArgumentException('More than one refund matches this request. Manual review required.');
            }
            $foundRetry = $refund;
            continue;
        }
        if (!shop_item_refund_active($status)) {
            continue;
        }
        $row = $known[$id] ?? null;
        if (!$row || (int) ($refund->amount ?? -1) !== (int) $row['amount_cents']
            || strtolower((string) ($refund->currency ?? '')) !== (string) $row['currency']
            || $status !== 'succeeded' || (string) $row['status'] !== 'succeeded') {
            throw new InvalidArgumentException('Stripe shows an unmatched or unresolved refund. Reconcile before issuing another.');
        }
        $seen[$id] = true;
    }
    foreach ($known as $id => $row) {
        if ((string) $row['status'] === 'succeeded' && !isset($seen[$id])) {
            throw new InvalidArgumentException('A local successful refund is missing from Stripe history.');
        }
    }
    return $foundRetry;
}

function shop_item_refund_quote(PDO $db, int $orderId, int $itemId, int $quantity, object $stripe): array
{
    $order = shop_item_refund_order($db, $orderId);
    $rows = shop_item_refund_rows($db, $orderId);
    $cancel = shop_precancel_record($db,$orderId);
    if (shop_precancel_active($cancel) && $cancel['status'] !== 'succeeded') throw new InvalidArgumentException('A cancellation refund is unresolved.');
    $cancelledQty = 0;
    foreach (shop_precancel_confirmed_items($cancel) as $line) {
        if ((int) $line['order_item_id'] === $itemId) $cancelledQty += (int) $line['quantity'];
    }
    $previous = 0;
    $alreadyCents = ($cancel['status'] ?? '') === 'succeeded' ? (int) $cancel['amount_cents'] : 0;
    foreach ($rows as $row) {
        if (!shop_item_refund_active((string) $row['status'])) {
            continue;
        }
        if ((string) $row['status'] !== 'succeeded') {
            throw new InvalidArgumentException('An item refund is still pending. Resolve it before another refund.');
        }
        $alreadyCents += (int) $row['amount_cents'];
        if ((int) $row['order_item_id'] === $itemId) {
            $previous += (int) $row['quantity'];
        }
    }
    $stmt = $db->prepare('SELECT * FROM shop_order_items WHERE order_id = ? ORDER BY id');
    $stmt->execute([$orderId]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $item = null;
    foreach ($items as $candidate) {
        if ((int) $candidate['id'] === $itemId) {
            $item = $candidate;
            break;
        }
    }
    if (!$item || (int) $item['requires_shipping'] !== 1) {
        throw new InvalidArgumentException('Choose a physical item from this order.');
    }
    $shipped = shop_return_shipped_quantities($db, $orderId);
    $received = min((int) $item['quantity'], (int) ($shipped[$itemId] ?? 0), shop_return_received_quantity($db, $itemId));
    if ($quantity < 1 || $quantity > max(0, $received - $previous)) {
        throw new InvalidArgumentException('Choose a quantity already received and not previously refunded.');
    }
    $sessionId = (string) $order['stripe_checkout_session_id'];
    $session = $stripe->checkout->sessions->retrieve($sessionId, []);
    $paymentIntent = is_string($session->payment_intent ?? null) ? $session->payment_intent : (string) ($session->payment_intent->id ?? '');
    if ((string) ($session->id ?? '') !== $sessionId
        || $paymentIntent !== (string) $order['stripe_payment_intent_id']
        || (string) ($session->payment_status ?? '') !== 'paid'
        || (int) ($session->amount_total ?? -1) !== (int) $order['total_cents']
        || strtolower((string) ($session->currency ?? '')) !== strtolower((string) $order['currency'])
        || (int) ($session->metadata->llama_order_id ?? 0) !== $orderId
        || (string) ($session->metadata->llama_checkout_type ?? '') !== 'shop') {
        throw new InvalidArgumentException('The original paid checkout could not be verified.');
    }
    $list = $stripe->checkout->sessions->allLineItems($sessionId, ['limit' => 100]);
    if (!empty($list->has_more)) {
        throw new InvalidArgumentException('This order has too many lines for automatic item refund verification.');
    }
    $matched = shop_item_refund_match_lines($items, $list->data ?? []);
    $line = $matched[$itemId];
    $amount = shop_item_refund_amount((int) $line->amount_total, (int) $item['quantity'], $previous + $cancelledQty, $quantity);
    if ($amount < 1 || $amount > (int) $order['total_cents'] - $alreadyCents) {
        throw new InvalidArgumentException('The calculated amount is zero or exceeds the remaining payment.');
    }
    if (($cancel['status'] ?? '') === 'succeeded') $rows[] = $cancel;
    shop_item_refund_remote_history($stripe, $order, $rows);
    return [
        'order_id' => $orderId, 'order_item_id' => $itemId,
        'quantity' => $quantity, 'amount_cents' => $amount,
        'currency' => strtolower((string) $order['currency']),
        'stripe_payment_intent_id' => $paymentIntent,
        'stripe_line_item_id' => (string) $line->id,
        'product_name' => (string) $item['product_name'],
    ];
}

/** Exact locally persisted request identity; no inventory or full-refund side effects. */
function shop_item_refund_sync(PDO $db, object $refund): array
{
    $key = trim((string) ($refund->metadata->llama_item_refund_key ?? ''));
    $id = trim((string) ($refund->id ?? ''));
    $orderId = (int) ($refund->metadata->llama_order_id ?? 0);
    if ($id === '' || !preg_match('/^[a-f0-9]{32}$/', $key) || $orderId < 1
        || (string) ($refund->metadata->llama_checkout_type ?? '') !== 'shop_item_refund') {
        throw new RuntimeException('Item refund identity is incomplete.');
    }
    $db->beginTransaction();
    try {
        $orderStmt = $db->prepare('SELECT * FROM shop_orders WHERE id = ? FOR UPDATE');
        $orderStmt->execute([$orderId]);
        $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
        $stmt = $db->prepare('SELECT * FROM shop_item_refunds WHERE request_key = ? AND order_id = ? FOR UPDATE');
        $stmt->execute([$key, $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $pi = is_string($refund->payment_intent ?? null) ? $refund->payment_intent : (string) ($refund->payment_intent->id ?? '');
        if (!$order || !$row
            || (int) ($refund->metadata->llama_order_item_id ?? 0) !== (int) $row['order_item_id']
            || (!empty($row['stripe_refund_id']) && $row['stripe_refund_id'] !== $id)
            || $pi !== (string) $row['stripe_payment_intent_id']
            || $pi !== (string) $order['stripe_payment_intent_id']
            || (int) ($refund->amount ?? -1) !== (int) $row['amount_cents']
            || strtolower((string) ($refund->currency ?? '')) !== (string) $row['currency']) {
            throw new RuntimeException('Stripe item refund does not match the persisted order, item and exact amount.');
        }
        $status = shop_refund_normalize_status((string) ($refund->status ?? 'pending'));
        if ((string) $row['status'] === 'succeeded' && $status !== 'succeeded') {
            $status = 'succeeded';
        }
        if (!shop_item_refund_active((string) $row['status']) && in_array($status, ['pending','requires_action'], true)) {
            $status = (string) $row['status'];
        }
        $update = $db->prepare('UPDATE shop_item_refunds SET stripe_refund_id = ?, status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?');
        $update->execute([$id, $status, (int) $row['id']]);

        if ($status === 'succeeded') {
            $sum = $db->prepare('SELECT COALESCE(SUM(amount_cents),0) FROM shop_item_refunds WHERE order_id = ? AND status = "succeeded"');
            $sum->execute([$orderId]);
            $total = (int) $sum->fetchColumn();
            $cancel = shop_precancel_record($db,$orderId);
            if (($cancel['status'] ?? '') === 'succeeded') $total += (int) $cancel['amount_cents'];
            if ($total > (int) $order['total_cents']) {
                throw new RuntimeException('Total successful item refunds exceed the original charge.');
            }
            if ($total === (int) $order['total_cents']) {
                $db->prepare('UPDATE shop_orders SET payment_status = "refunded", order_status = "refunded", updated_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$orderId]);
            }
        }
        // Physical returns already restore sellable stock. Do not restock again.
        $db->commit();
        $row['stripe_refund_id'] = $id;
        $row['status'] = $status;
        if ($status === 'succeeded' && function_exists('shop_send_followup_safely')) {
            shop_send_followup_safely($db, 'item_refund', (int) $row['id']);
        }
        return $row;
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function shop_item_refund_send_request(PDO $db, object $stripe, array $row): array
{
    $refund = $stripe->refunds->create([
        'payment_intent' => (string) $row['stripe_payment_intent_id'],
        'amount' => (int) $row['amount_cents'],
        'reason' => 'requested_by_customer',
        'metadata' => [
            'llama_checkout_type' => 'shop_item_refund',
            'llama_order_id' => (string) $row['order_id'],
            'llama_order_item_id' => (string) $row['order_item_id'],
            'llama_item_refund_key' => (string) $row['request_key'],
        ],
    ], ['idempotency_key' => 'llama-shop-item-refund-' . (string) $row['request_key']]);
    return shop_item_refund_sync($db, $refund);
}

function shop_item_refund_with_lock(PDO $db, int $orderId, callable $work): array
{
    $name = 'llamascout_shop_refund_' . $orderId;
    $lock = $db->prepare('SELECT GET_LOCK(?, 10)');
    $lock->execute([$name]);
    if ((int) $lock->fetchColumn() !== 1) {
        throw new InvalidArgumentException('Another refund is being processed for this order.');
    }
    try {
        return $work();
    } finally {
        $release = $db->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$name]);
    }
}

function shop_item_refund_issue(PDO $db, int $orderId, int $actorId, array $confirmed, string $key, object $stripe): array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $key)) {
        throw new InvalidArgumentException('This refund confirmation has expired.');
    }
    return shop_item_refund_with_lock($db, $orderId, static function () use ($db, $orderId, $actorId, $confirmed, $key, $stripe): array {
        $stmt = $db->prepare('SELECT * FROM shop_item_refunds WHERE request_key = ? LIMIT 1');
        $stmt->execute([$key]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if ((int) $existing['order_id'] !== $orderId || (int) $existing['order_item_id'] !== (int) $confirmed['order_item_id']) {
                throw new InvalidArgumentException('Refund request belongs to a different item.');
            }
            return $existing; // duplicate form submission must not issue another refund
        }
        $quote = shop_item_refund_quote($db, $orderId, (int) $confirmed['order_item_id'], (int) $confirmed['quantity'], $stripe);
        if ($quote !== $confirmed) {
            throw new InvalidArgumentException('The verified refund quote changed. Review the new amount before proceeding.');
        }
        $ins = $db->prepare('INSERT INTO shop_item_refunds (order_id,order_item_id,quantity,amount_cents,currency,stripe_payment_intent_id,stripe_line_item_id,request_key,status,requested_by,created_at,updated_at)
            VALUES (?,?,?,?,?,?,?,?,"requesting",?,UTC_TIMESTAMP(),UTC_TIMESTAMP())');
        $ins->execute([$orderId,$quote['order_item_id'],$quote['quantity'],$quote['amount_cents'],$quote['currency'],$quote['stripe_payment_intent_id'],$quote['stripe_line_item_id'],$key,$actorId]);
        // Persist before the API call; a lost response leaves a recoverable requesting record.
        return shop_item_refund_send_request($db, $stripe, $quote + ['request_key'=>$key]);
    });
}

function shop_item_refund_recheck(PDO $db, int $orderId, string $key, bool $retry, object $stripe): array
{
    return shop_item_refund_with_lock($db, $orderId, static function () use ($db, $orderId, $key, $retry, $stripe): array {
        $order = shop_item_refund_order($db, $orderId);
        $rows = shop_item_refund_rows($db, $orderId);
        $row = null;
        foreach ($rows as $candidate) {
            if (hash_equals((string) $candidate['request_key'], $key)) {
                $row = $candidate;
                break;
            }
        }
        if (!$row) {
            throw new InvalidArgumentException('Refund request not found.');
        }
        if (!empty($row['stripe_refund_id'])) {
            return shop_item_refund_sync($db, $stripe->refunds->retrieve((string) $row['stripe_refund_id'], []));
        }
        if ((string) $row['status'] !== 'requesting') {
            return $row;
        }
        $cancel = shop_precancel_record($db,$orderId);
        if (($cancel['status'] ?? '') === 'succeeded') $rows[] = $cancel;
        $matched = shop_item_refund_remote_history($stripe, $order, $rows, $row);
        if ($matched) {
            return shop_item_refund_sync($db, $matched);
        }
        if (!$retry) {
            return $row;
        }
        // Stripe may prune idempotency keys after 24 hours. Never replay an older uncertain request.
        if (strtotime((string) $row['created_at'] . ' UTC') < time() - 23 * 3600) {
            throw new InvalidArgumentException('The uncertain request is too old to retry safely. Review the original payment in Stripe.');
        }
        return shop_item_refund_send_request($db, $stripe, $row);
    });
}
