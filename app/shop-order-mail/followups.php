<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/shop-item-refunds.php';
require_once dirname(__DIR__) . '/shop-order-requests.php';

/** Use existing order notification ledger and a per-event lock across webhook and retry. */
function shop_send_followup_email(PDO $db, array $order, string $type, string $template, array $context): bool
{
    if (!shop_order_notification_table_exists($db) || !llama_mail_delivery_enabled()
        || !llama_shop_order_email_enabled($db, $template)) return false;
    $orderId = (int) $order['id'];
    $email = trim((string) ($order['customer_email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
    $lock = 'ls_shop_mail_' . $orderId . '_' . substr(hash('sha256', $type), 0, 24);
    $stmt = $db->prepare('SELECT GET_LOCK(?, 0)');
    $stmt->execute([$lock]);
    if ((int) $stmt->fetchColumn() !== 1) return false;
    try {
        if (!shop_notification_can_attempt($db, $orderId, $type)) return false;
        $context += [
            'customer_name' => shop_order_mail_customer_name($order['shipping_name'] ?? null),
            'order_number' => (string) $order['order_number'],
            'order_action_url' => 'https://account.llamascout.com/order.php?id=' . $orderId,
        ];
        try {
            $sent = llama_email_send_template(
                $db, llama_shop_order_email_template_key($template), $email, $context,
                false, (int) ($order['user_id'] ?? 0) ?: null
            );
            if (!$sent) throw new RuntimeException('Shop follow-up email was not sent.');
            shop_order_record_notification($db, $orderId, $type, $email, 'sent');
            return true;
        } catch (Throwable $e) {
            shop_order_record_notification($db, $orderId, $type, $email, 'failed', $e->getMessage());
            throw $e;
        }
    } finally {
        $stmt = $db->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->execute([$lock]);
    }
}

function shop_send_item_refund_confirmation(PDO $db, int $refundId): bool
{
    $stmt = $db->prepare('SELECT r.*, i.product_name, i.variant_name FROM shop_item_refunds r INNER JOIN shop_order_items i ON i.id = r.order_item_id AND i.order_id = r.order_id WHERE r.id = ? AND r.status = "succeeded"');
    $stmt->execute([$refundId]);
    $refund = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$refund) return false;
    $order = shop_order_mail_customer($db, (int) $refund['order_id']);
    if (!$order) return false;
    $item = (int) $refund['quantity'] . ' × ' . (string) $refund['product_name'];
    if (!empty($refund['variant_name'])) $item .= ' – ' . $refund['variant_name'];
    return shop_send_followup_email($db, $order, 'item_refund_' . $refundId, 'item_refund_confirmation', [
        'order_items' => $item,
        'refund_amount' => shop_order_mail_money((int) $refund['amount_cents'], (string) $refund['currency']),
    ]);
}

function shop_order_request_email_context(array $request): array
{
    $type = $request['request_type'] === 'cancel' ? 'Cancellation' : 'Return';
    $items = json_decode((string) $request['items_json'], true);
    $lines = [];
    foreach (is_array($items) ? $items : [] as $item) {
        $lines[] = (int) $item['quantity'] . ' × ' . (string) $item['name'] . (!empty($item['variant']) ? ' – ' . $item['variant'] : '');
    }
    $status = (string) $request['status'];
    $message = match ($status) {
        'pending' => $type === 'Cancellation'
            ? 'We received your cancellation request. Supplier fulfillment is on hold while we review the request. No refund has been issued.'
            : 'We received your return request. It is awaiting review; no refund has been issued.',
        'declined' => 'Your request was declined. Any payment or refund information is available on your order.',
        'resolved' => 'Your request has been reviewed and closed. See your order for the current outcome and any confirmed refund.',
        default => throw new InvalidArgumentException('Invalid order request status.'),
    };
    return [
        'order_items' => implode("\n", $lines),
        'order_request_type' => $type,
        'order_request_status' => match ($status) {'pending'=>'received', 'declined'=>'declined', 'resolved'=>'closed'},
        'order_request_message' => $message,
    ];
}

function shop_send_order_request_update(PDO $db, int $requestId): bool
{
    $stmt = $db->prepare('SELECT * FROM shop_order_requests WHERE id = ?');
    $stmt->execute([$requestId]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$request) return false;
    $order = shop_order_mail_customer($db, (int) $request['order_id']);
    if (!$order) return false;
    return shop_send_followup_email($db, $order, 'req_' . $requestId . '_' . $request['status'], 'order_request_update', shop_order_request_email_context($request));
}

/** Financial and request state has committed before this best-effort call. */
function shop_send_followup_safely(PDO $db, string $kind, int $id): void
{
    try {
        if ($kind === 'item_refund') shop_send_item_refund_confirmation($db, $id);
        elseif ($kind === 'request') shop_send_order_request_update($db, $id);
    } catch (Throwable $e) {
        if (function_exists('llama_log_caught_exception')) {
            llama_log_caught_exception($e, 'shop.followup_notification', ['kind' => $kind, 'id' => $id]);
        }
    }
}
