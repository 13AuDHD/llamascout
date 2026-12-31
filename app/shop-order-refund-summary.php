<?php
declare(strict_types=1);

/** Read-only view of confirmed refunds. Never rewrite the original purchase. */
function shop_order_refund_summary(array $order, array $itemRefunds, ?array $fullRefund): array
{
    $items = [];
    $refunded = 0;
    foreach ($itemRefunds as $refund) {
        if (($refund['status'] ?? '') !== 'succeeded') continue;
        $id = (int) ($refund['order_item_id'] ?? 0);
        $amount = max(0, (int) ($refund['amount_cents'] ?? 0));
        $quantity = max(0, (int) ($refund['quantity'] ?? 0));
        $items[$id] ??= ['quantity' => 0, 'amount_cents' => 0];
        $items[$id]['quantity'] += $quantity;
        $items[$id]['amount_cents'] += $amount;
        $refunded += $amount;
    }
    if (($fullRefund['status'] ?? '') === 'succeeded') {
        $refunded += max(0, (int) ($fullRefund['amount_cents'] ?? 0));
    }
    $original = max(0, (int) ($order['total_cents'] ?? 0));
    $status = (string) ($order['payment_status'] ?? '');
    if ($status === 'paid' && $refunded > 0 && $refunded < $original) $status = 'partially_refunded';
    return [
        'items' => $items,
        'refund_cents' => $refunded,
        'net_cents' => $original - $refunded,
        'payment_status' => $status,
    ];
}

function shop_order_refund_display(PDO $db, array $order): array
{
    require_once __DIR__ . '/shop-refunds.php';
    $id = (int) $order['id'];
    return shop_order_refund_summary($order, shop_item_refund_rows($db, $id), shop_refund_for_order($db, $id));
}
