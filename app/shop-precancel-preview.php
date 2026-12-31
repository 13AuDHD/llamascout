<?php
declare(strict_types=1);

require_once __DIR__ . '/shop-order-requests.php';
require_once __DIR__ . '/shop-item-refunds.php';
require_once __DIR__ . '/shop-refunds.php';
require_once __DIR__ . '/shop-pod-checkout.php';
require_once __DIR__ . '/shop-checkout.php';

require_once __DIR__ . '/shop-precancel-calculations.php';
require_once __DIR__ . '/shop-precancel-ledger.php';

/** Preview only: no refund, stock update, supplier submission or request resolution. */
function shop_precancel_preview(PDO $db, int $orderId, int $requestId, object $stripe): array
{
    $order = shop_item_refund_order($db, $orderId);
    if (shop_precancel_record($db, $orderId)) throw new InvalidArgumentException('A cancellation refund is already recorded. Review its existing status.');
    $requests = shop_order_requests_for_order($db, $orderId);
    $request = null;
    foreach ($requests as $candidate) {
        if ((int) $candidate['id'] === $requestId && $candidate['request_type'] === 'cancel' && $candidate['status'] === 'pending') {
            $request = $candidate;
            break;
        }
    }
    if (!$request || !shop_order_request_can_cancel($order, shop_customer_fulfillments($db, $orderId))) {
        throw new InvalidArgumentException('Only a pending cancellation before supplier fulfillment can be quoted.');
    }
    // A later cancellation workflow must account for prior cancellations and
    // refunds. Do not estimate against an already adjusted payment.
    $refundRows = shop_item_refund_rows($db, $orderId);
    foreach ($refundRows as $row) {
        if (shop_item_refund_active((string) $row['status'])) throw new InvalidArgumentException('This order already has refund activity. Manual review is required.');
    }
    $items = shop_customer_order_items($db, $orderId);
    $selection = json_decode((string) $request['items_json'], true, 512, JSON_THROW_ON_ERROR);
    $selected = [];
    foreach ($selection as $row) {
        $id = (int) ($row['item_id'] ?? 0);
        $qty = (int) ($row['quantity'] ?? 0);
        if ($id < 1 || $qty < 1 || isset($selected[$id])) throw new InvalidArgumentException('Cancellation request contains invalid line items.');
        $selected[$id] = $qty;
    }
    $remaining = shop_precancel_remaining_items($items, $selected);
    if (!$remaining) {
        return ['full_order'=>true, 'request_id'=>$requestId, 'order_id'=>$orderId];
    }

    $sessionId = (string) $order['stripe_checkout_session_id'];
    $session = $stripe->checkout->sessions->retrieve($sessionId, []);
    $pi = is_string($session->payment_intent ?? null) ? $session->payment_intent : (string) ($session->payment_intent->id ?? '');
    if ((string) ($session->id ?? '') !== $sessionId || $pi !== (string) $order['stripe_payment_intent_id']
        || (string) ($session->payment_status ?? '') !== 'paid'
        || (int) ($session->amount_total ?? -1) !== (int) $order['total_cents']
        || strtolower((string) ($session->currency ?? '')) !== strtolower((string) $order['currency'])
        || (string) ($session->metadata->llama_checkout_type ?? '') !== 'shop'
        || (int) ($session->metadata->llama_order_id ?? 0) !== $orderId
        || (string) ($session->metadata->llama_shipping_quote_required ?? '') !== '1') {
        throw new InvalidArgumentException('The original paid checkout could not be verified.');
    }

    $shippingDetails = $session->collected_information->shipping_details ?? ($session->shipping_details ?? null);
    $originalShipping = (int) $order['shipping_cents'];
    if (shop_pod_shipping_review_reason($order, $session, $originalShipping, $shippingDetails) !== null
        || (int) ($session->shipping_cost->amount_subtotal ?? -1) !== $originalShipping) {
        throw new InvalidArgumentException('The original shipping charge and destination could not be verified.');
    }
    $addressObject = $shippingDetails->address;
    $address = method_exists($addressObject, 'toArray') ? $addressObject->toArray() : (array) $addressObject;
    $details = ['name'=>(string) ($shippingDetails->name ?? $order['shipping_name']), 'address'=>$address];

    $list = $stripe->checkout->sessions->allLineItems($sessionId, ['limit'=>100]);
    if (!empty($list->has_more)) throw new InvalidArgumentException('Too many Stripe line items for automatic verification.');
    $matched = shop_item_refund_match_lines($items, $list->data ?? []);
    shop_item_refund_remote_history($stripe, $order, $refundRows);
    $itemRefund = 0;
    $lines = [];
    foreach ($items as $item) {
        $id = (int) $item['id'];
        if (!isset($selected[$id])) continue;
        $amount = shop_item_refund_amount((int) $matched[$id]->amount_total, (int) $item['quantity'], 0, $selected[$id]);
        $itemRefund += $amount;
        $lines[] = ['order_item_id'=>$id,'quantity'=>$selected[$id],'amount_cents'=>$amount];
    }

    $remainingPhysical = array_values(array_filter($remaining, static fn($item) => !empty($item['requires_shipping'])));
    $remainingShipping = $remainingPhysical
        ? shop_pod_shipping_quote($remainingPhysical, $details, shop_checkout_settings()['shipping_countries'])['amount_cents']
        : 0;
    $shippingRefund = shop_precancel_shipping_refund($originalShipping, $remainingShipping);

    // Item tax and discounts come from paid Stripe lines. Shipping tax may
    // have jurisdiction-specific allocation: never infer a tax rate from totals.
    $originalShippingTax = $session->shipping_cost->amount_tax ?? null;
    $shippingTaxReview = $shippingRefund > 0 && (!is_int($originalShippingTax) || $originalShippingTax !== 0);
    $refund = $itemRefund + $shippingRefund;
    if ($refund > (int) $order['total_cents']) throw new InvalidArgumentException('The preview exceeds the paid order amount.');
    return [
        'full_order'=>false, 'request_id'=>$requestId,'order_id'=>$orderId,
        'item_refund_cents'=>$itemRefund,'original_shipping_cents'=>$originalShipping,
        'remaining_shipping_cents'=>$remainingShipping,'shipping_refund_cents'=>$shippingRefund,
        'shipping_tax_review'=>$shippingTaxReview,'refund_cents'=>$refund,'currency'=>strtolower((string) $order['currency']),
        'stripe_payment_intent_id'=>$pi,'lines'=>$lines
    ];
}
