<?php
declare(strict_types=1);

require_once __DIR__ . '/shop-precancel-preview.php';

function shop_precancel_plan(PDO $db, int $orderId, array $quote): array
{
    $selected = [];
    foreach ($quote['lines'] as $line) $selected[(int) $line['order_item_id']] = (int) $line['quantity'];
    $stmt = $db->prepare('SELECT fi.* FROM shop_order_fulfillment_items fi
        JOIN shop_order_fulfillments f ON f.id = fi.fulfillment_id WHERE f.order_id = ? ORDER BY fi.order_item_id');
    $stmt->execute([$orderId]);
    return shop_precancel_fulfillment_plan(shop_customer_order_items($db, $orderId),
        shop_customer_fulfillments($db, $orderId), $stmt->fetchAll(PDO::FETCH_ASSOC), $selected);
}

/** Never issue money without a durable request and a still-valid exact quote. */
function shop_precancel_issue(PDO $db, int $orderId, int $actorId, array $confirmed, string $key, object $stripe): array
{
    if (!shop_precancel_available($db) || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
        throw new InvalidArgumentException('Cancellation migration or verified quote is missing.');
    }
    return shop_item_refund_with_lock($db, $orderId, static function () use ($db,$orderId,$actorId,$confirmed,$key,$stripe): array {
        $existing = shop_precancel_record($db, $orderId);
        if ($existing) {
            if ($existing['request_key'] !== $key) throw new InvalidArgumentException('Review the existing cancellation refund first.');
            return $existing;
        }
        $quote = shop_precancel_preview($db, $orderId, (int) $confirmed['request_id'], $stripe);
        if ($quote !== $confirmed || $quote['full_order'] || $quote['shipping_tax_review'] || $quote['refund_cents'] < 1) {
            throw new InvalidArgumentException('A fresh verified partial-cancellation amount is required. Shipping tax must be resolved first.');
        }
        $order = shop_item_refund_order($db, $orderId);
        // This first rollout is intentionally test-only, never a live refund.
        if (!str_starts_with((string) $order['stripe_checkout_session_id'], 'cs_test_')) {
            throw new InvalidArgumentException('Automatic partial cancellation is currently available for Stripe test orders only.');
        }
        $db->beginTransaction();
        try {
            $stmt = $db->prepare('SELECT id FROM shop_orders WHERE id = ? FOR UPDATE');
            $stmt->execute([$orderId]);
            if (!$stmt->fetchColumn()) throw new InvalidArgumentException('Order not found.');
            $request = $db->prepare("SELECT id FROM shop_order_requests WHERE id = ? AND order_id = ? AND status = 'pending' AND request_type = 'cancel' FOR UPDATE");
            $request->execute([$quote['request_id'], $orderId]);
            if (!$request->fetchColumn()) throw new InvalidArgumentException('The cancellation request is no longer pending.');
            $lockedOrder = shop_item_refund_order($db, $orderId);
            if (!shop_order_request_can_cancel($lockedOrder, shop_customer_fulfillments($db, $orderId))) throw new InvalidArgumentException('Fulfillment is no longer eligible.');
            $quote['plan'] = shop_precancel_plan($db, $orderId, $quote);
            $stmt = $db->prepare('INSERT INTO shop_precancellations (order_id,request_id,requested_by,request_key,stripe_payment_intent_id,currency,amount_cents,quote_json) VALUES (?,?,?,?,?,?,?,?)');
            $stmt->execute([$orderId,$quote['request_id'],$actorId,$key,$quote['stripe_payment_intent_id'],$quote['currency'],$quote['refund_cents'],json_encode($quote,JSON_THROW_ON_ERROR)]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        return shop_precancel_send($db, shop_precancel_record($db,$orderId), $stripe);
    });
}

function shop_precancel_send(PDO $db, array $row, object $stripe): array
{
    $refund = $stripe->refunds->create([
        'payment_intent'=>(string) $row['stripe_payment_intent_id'],
        'amount'=>(int) $row['amount_cents'],
        'reason'=>'requested_by_customer',
        'metadata'=>['llama_checkout_type'=>'shop_precancel','llama_order_id'=>(string) $row['order_id'],
            'llama_precancel_key'=>(string) $row['request_key']],
    ], ['idempotency_key'=>'llama-shop-precancel-' . $row['request_key']]);
    return shop_precancel_sync($db, $refund);
}

function shop_precancel_sync(PDO $db, object $refund): array
{
    $orderId = (int) ($refund->metadata->llama_order_id ?? 0);
    $key = (string) ($refund->metadata->llama_precancel_key ?? '');
    $id = (string) ($refund->id ?? '');
    if ($orderId < 1 || !preg_match('/^[a-f0-9]{32}$/D',$key) || $id === ''
        || ($refund->metadata->llama_checkout_type ?? '') !== 'shop_precancel' || ($refund->livemode ?? null) !== false) {
        throw new InvalidArgumentException('Cancellation refund identity is invalid or is not a test refund.');
    }
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('SELECT * FROM shop_orders WHERE id = ? FOR UPDATE');
        $stmt->execute([$orderId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        $row = shop_precancel_record($db,$orderId,true);
        $pi = is_string($refund->payment_intent ?? null) ? $refund->payment_intent : (string) ($refund->payment_intent->id ?? '');
        if (!$order || !$row || $row['request_key'] !== $key || ($row['stripe_refund_id'] && $row['stripe_refund_id'] !== $id)
            || !str_starts_with((string) $order['stripe_checkout_session_id'],'cs_test_')
            || $pi !== $row['stripe_payment_intent_id'] || $pi !== $order['stripe_payment_intent_id']
            || (int) ($refund->amount ?? -1) !== (int) $row['amount_cents']
            || strtolower((string) ($refund->currency ?? '')) !== $row['currency']) {
            throw new RuntimeException('Stripe refund does not match the persisted cancellation.');
        }
        // Webhook and admin recheck can both see the success; apply exactly once.
        if ($row['status'] === 'succeeded') { $db->commit(); return $row; }
        $status = shop_refund_normalize_status((string) ($refund->status ?? 'pending'));
        if (!shop_precancel_active($row) && in_array($status,['pending','requires_action'],true)) $status = $row['status'];
        if ($status === 'succeeded') {
            $quote = json_decode($row['quote_json'], true, 512, JSON_THROW_ON_ERROR);
            if (!shop_order_request_can_cancel($order, shop_customer_fulfillments($db,$orderId))
                || shop_precancel_plan($db,$orderId,$quote) !== $quote['plan']) {
                throw new RuntimeException('Refund confirmed by Stripe but fulfillment has changed. Hold remains; manual review required.');
            }
            $stmt = $db->prepare("SELECT id FROM shop_order_requests WHERE id = ? AND order_id = ? AND status = 'pending' AND request_type = 'cancel' FOR UPDATE");
            $stmt->execute([$row['request_id'],$orderId]);
            if (!$stmt->fetchColumn()) throw new RuntimeException('Cancellation hold no longer exists.');
            // Keep a zero-quantity link for fully canceled lines so routing cannot recreate them.
            $stmt = $db->prepare('UPDATE shop_order_fulfillment_items SET quantity = ? WHERE fulfillment_id = ? AND order_item_id = ?');
            foreach ($quote['plan']['remaining'] as $itemId=>$quantity) {
                $stmt->execute([$quantity,$quote['plan']['fulfillment_id'],$itemId]);
            }
            $stmt = $db->prepare("UPDATE shop_order_requests SET status='resolved',reviewed_by=?,reviewed_at=UTC_TIMESTAMP() WHERE id=? AND status='pending'");
            $stmt->execute([$row['requested_by'],$row['request_id']]);
            if ($stmt->rowCount() !== 1) throw new RuntimeException('Cancellation request could not be resolved.');
        }
        $db->prepare('UPDATE shop_precancellations SET stripe_refund_id=?,status=?,updated_at=UTC_TIMESTAMP() WHERE id=?')->execute([$id,$status,$row['id']]);
        $db->commit();
        $row['stripe_refund_id']=$id;
        $row['status']=$status;
        if ($status === 'succeeded' && function_exists('shop_send_followup_safely')) shop_send_followup_safely($db,'request',(int) $row['request_id']);
        return $row;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function shop_precancel_recheck(PDO $db, int $orderId, object $stripe): array
{
    return shop_item_refund_with_lock($db,$orderId,static function () use ($db,$orderId,$stripe): array {
        $row = shop_precancel_record($db,$orderId);
        if (!$row) throw new InvalidArgumentException('No cancellation refund is recorded.');
        if ($row['status'] === 'succeeded') return $row;
        // Find a lost response without creating another refund.
        $list = $stripe->refunds->all(['payment_intent'=>$row['stripe_payment_intent_id'],'limit'=>100]);
        if (!empty($list->has_more)) throw new InvalidArgumentException('Refund history requires manual review.');
        $matches = [];
        foreach ($list->data ?? [] as $refund) {
            if (($refund->metadata->llama_precancel_key ?? '') === $row['request_key']) $matches[]=$refund;
        }
        if (count($matches) !== 1) throw new InvalidArgumentException('No unique Stripe cancellation refund found. Keep the hold and escalate; do not send another refund.');
        return shop_precancel_sync($db,$matches[0]);
    });
}
