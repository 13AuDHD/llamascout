<?php

declare(strict_types=1);


function shop_send_refund_confirmation(
    PDO $db,
    int $orderId
): bool {
    if (!shop_order_notification_table_exists($db)) {
        return false;
    }

    if (!llama_mail_delivery_enabled()) {
        return false;
    }

    if (
        !llama_shop_order_email_enabled(
            $db,
            'refund_confirmation'
        )
    ) {
        return false;
    }

    $notificationType =
        'refund_confirmation';

    if (
        !shop_notification_can_attempt(
            $db,
            $orderId,
            $notificationType
        )
    ) {
        return false;
    }

    $order =
        shop_order_mail_customer(
            $db,
            $orderId
        );

    if (!$order) {
        return false;
    }

    $paymentStatus =
        strtolower(
            trim(
                (string) (
                    $order['payment_status']
                    ?? ''
                )
            )
        );

    $orderStatus =
        strtolower(
            trim(
                (string) (
                    $order['order_status']
                    ?? ''
                )
            )
        );

    if (
        $paymentStatus !== 'refunded'
        || $orderStatus !== 'refunded'
    ) {
        return false;
    }

    $email =
        trim(
            (string) (
                $order['customer_email']
                ?? ''
            )
        );

    if (
        $email === ''
        || !filter_var(
            $email,
            FILTER_VALIDATE_EMAIL
        )
    ) {
        return false;
    }

    $orderNumber =
        trim(
            (string) (
                $order['order_number']
                ?? ''
            )
        );

    if ($orderNumber === '') {
        $orderNumber =
            'Llama Scout order';
    }

    // A fully refunded order can also result from multiple item refunds.
    // Only send this whole-order confirmation for a successful full refund record.
    $refundStmt = $db->prepare('SELECT amount_cents FROM shop_refunds WHERE order_id = ? AND status = "succeeded" LIMIT 1');
    $refundStmt->execute([$orderId]);
    $fullRefundAmount = $refundStmt->fetchColumn();
    if ($fullRefundAmount === false) return false;

    $context = [
        'customer_name' =>
            shop_order_mail_customer_name(
                $order['shipping_name']
                ?? null
            ),

        'order_number' =>
            $orderNumber,

        'refund_amount' =>
            shop_order_mail_money(
                (int) (
                    $fullRefundAmount
                ),
                (string) (
                    $order['currency']
                    ?? 'usd'
                )
            ),
    ];

    try {
        $sent =
            send_shop_refund_confirmation_email(
                $db,
                $email,
                $context,
                (int) (
                    $order['user_id']
                    ?? 0
                ) ?: null
            );

        if (!$sent) {
            throw new RuntimeException(
                'Refund confirmation email is disabled or the mail server rejected it.'
            );
        }

        shop_order_record_notification(
            $db,
            $orderId,
            $notificationType,
            $email,
            'sent'
        );

        return true;

    } catch (Throwable $exception) {
        shop_order_record_notification(
            $db,
            $orderId,
            $notificationType,
            $email,
            'failed',
            $exception->getMessage()
        );

        throw $exception;
    }
}
