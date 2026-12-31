<?php
declare(strict_types=1);

require_once __DIR__ . '/shop-precancel-preview.php';
require_once __DIR__ . '/shop-precancel-finalize.php';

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

function shop_precancel_test_payment_intent(object $stripe, string $pi): object
{
    $payment = $stripe->paymentIntents->retrieve($pi, []);
    if (($payment->livemode ?? null) !== false || ($payment->id ?? '') !== $pi || ($payment->status ?? '') !== 'succeeded') {
        throw new InvalidArgumentException('Cancellation requires the original succeeded Stripe test payment.');
    }
    return $payment;
}

function shop_precancel_sync_from_stripe(PDO $db, object $refund, object $stripe): array
{
    $pi = is_string($refund->payment_intent ?? null) ? $refund->payment_intent : (string) ($refund->payment_intent->id ?? '');
    if ($pi === '') throw new InvalidArgumentException('Cancellation refund is missing its payment.');
    return shop_precancel_sync($db,$refund,shop_precancel_test_payment_intent($stripe,$pi));
}

function shop_precancel_send(PDO $db, array $row, object $stripe): array
{
    $payment = shop_precancel_test_payment_intent($stripe,(string) $row['stripe_payment_intent_id']);
    $refund = $stripe->refunds->create([
        'payment_intent'=>(string) $row['stripe_payment_intent_id'],
        'amount'=>(int) $row['amount_cents'],
        'reason'=>'requested_by_customer',
        'metadata'=>['llama_checkout_type'=>'shop_precancel','llama_order_id'=>(string) $row['order_id'],
            'llama_precancel_key'=>(string) $row['request_key']],
    ], ['idempotency_key'=>'llama-shop-precancel-' . $row['request_key']]);
    return shop_precancel_sync($db, $refund, $payment);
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
        return shop_precancel_sync_from_stripe($db,$matches[0],$stripe);
    });
}
