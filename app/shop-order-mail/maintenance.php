<?php

declare(strict_types=1);


function shop_notification_maintenance_storage_available(
    PDO $db
): bool {
    $stmt = $db->prepare(
        'SELECT 1
         FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name = ?
         LIMIT 1'
    );

    $stmt->execute([
        'app_maintenance',
    ]);

    return (bool) $stmt->fetchColumn();
}


function shop_notification_maintenance_is_due(
    PDO $db,
    int $intervalSeconds = 300
): bool {
    $intervalSeconds =
        max(60, $intervalSeconds);

    if (
        !shop_notification_maintenance_storage_available(
            $db
        )
    ) {
        throw new RuntimeException(
            'Shop notification maintenance storage is not initialized. Missing table: app_maintenance'
        );
    }

    $stmt = $db->prepare(
        'SELECT last_run_at
         FROM app_maintenance
         WHERE maintenance_key = ?
         LIMIT 1'
    );

    $stmt->execute([
        'shop_notification_email',
    ]);

    $lastRun =
        $stmt->fetchColumn();

    if (!$lastRun) {
        return true;
    }

    $timestamp =
        shop_notification_utc_timestamp(
            (string) $lastRun
        );

    return
        $timestamp === null
        || (
            time() - $timestamp
        ) >= $intervalSeconds;
}


function shop_mark_notification_maintenance_run(
    PDO $db
): void {
    $stmt = $db->prepare(
        'INSERT INTO app_maintenance
         (
            maintenance_key,
            last_run_at
         )
         VALUES (?, UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE
            last_run_at = UTC_TIMESTAMP()'
    );

    $stmt->execute([
        'shop_notification_email',
    ]);
}


function shop_run_shipment_email_maintenance(
    PDO $db,
    int $limit = 5
): array {
    $summary = [
        'ran' => false,
        'sent' => 0,
        'failed' => 0,
    ];

    if (!llama_mail_delivery_enabled()) {
        return $summary;
    }

    if (
        !shop_order_notification_table_exists(
            $db
        )
        || !shop_notification_maintenance_is_due(
            $db
        )
    ) {
        return $summary;
    }

    $lockStmt = $db->query(
        "SELECT GET_LOCK('llamascout_shop_notification_email', 0)"
    );

    if (
        !$lockStmt
        || (int) $lockStmt->fetchColumn() !== 1
    ) {
        return $summary;
    }

    try {
        if (
            !shop_notification_maintenance_is_due(
                $db
            )
        ) {
            return $summary;
        }

        $summary['ran'] = true;

        $limit =
            max(
                1,
                min(
                    25,
                    $limit
                )
            );

        /*
         * Recover paid Shop orders whose initial confirmation was not sent.
         *
         * This covers orders that were committed while the Order
         * Confirmation template was intentionally disabled, plus ordinary
         * retryable send failures. Skip the recovery query while the
         * template is disabled so old paid orders cannot clog the batch.
         */
        if (
            llama_shop_order_email_enabled(
                $db,
                'order_confirmation'
            )
        ) {
            $confirmationStmt = $db->query(
                'SELECT o.id
                 FROM shop_orders o
                 LEFT JOIN shop_order_notifications confirmation_notice
                    ON confirmation_notice.order_id = o.id
                   AND confirmation_notice.notification_type =
                        "order_confirmation"
                 WHERE o.payment_status = "paid"
                   AND o.order_status NOT IN (
                        "problem",
                        "cancelled",
                        "canceled",
                        "refunded"
                   )
                   AND (
                        confirmation_notice.id IS NULL
                        OR (
                            confirmation_notice.status <> "sent"
                            AND (
                                confirmation_notice.failed_at IS NULL
                                OR confirmation_notice.failed_at <=
                                    DATE_SUB(
                                        UTC_TIMESTAMP(),
                                        INTERVAL 1 HOUR
                                    )
                            )
                        )
                   )
                 ORDER BY o.updated_at ASC, o.id ASC
                 LIMIT ' . $limit
            );

            $confirmationOrderIds =
                $confirmationStmt
                    ? (
                        $confirmationStmt->fetchAll(
                            PDO::FETCH_COLUMN
                        )
                        ?: []
                    )
                    : [];

            foreach (
                $confirmationOrderIds
                as $orderId
            ) {
                try {
                    if (
                        shop_send_order_confirmation(
                            $db,
                            (int) $orderId
                        )
                    ) {
                        $summary['sent']++;
                    }
                } catch (Throwable $exception) {
                    $summary['failed']++;

                    if (
                        function_exists(
                            'llama_log_caught_exception'
                        )
                    ) {
                        llama_log_caught_exception(
                            $exception,
                            'shop.order_confirmation_maintenance',
                            [
                                'order_id' =>
                                    (int) $orderId,
                            ]
                        );
                    }
                }
            }
        }

        /*
         * LIMIT applies only to fulfillments that still have
         * unsent or retryable notification work.
         */
        $fulfillmentStmt = $db->query(
            'SELECT
                f.id,
                f.status
             FROM shop_order_fulfillments f
             LEFT JOIN shop_order_notifications shipped_notice
                ON shipped_notice.order_id = f.order_id
               AND shipped_notice.notification_type =
                    CONCAT("fulfillment_shipped_", f.id)
             LEFT JOIN shop_order_notifications delivered_notice
                ON delivered_notice.order_id = f.order_id
               AND delivered_notice.notification_type =
                    CONCAT("fulfillment_delivered_", f.id)
             WHERE f.status IN ("shipped","delivered")
               AND (
                    (
                        shipped_notice.id IS NULL
                        OR (
                            shipped_notice.status <> "sent"
                            AND (
                                shipped_notice.failed_at IS NULL
                                OR shipped_notice.failed_at <=
                                    DATE_SUB(
                                        UTC_TIMESTAMP(),
                                        INTERVAL 1 HOUR
                                    )
                            )
                        )
                    )
                    OR (
                        f.status = "delivered"
                        AND (
                            delivered_notice.id IS NULL
                            OR (
                                delivered_notice.status <> "sent"
                                AND (
                                    delivered_notice.failed_at IS NULL
                                    OR delivered_notice.failed_at <=
                                        DATE_SUB(
                                            UTC_TIMESTAMP(),
                                            INTERVAL 1 HOUR
                                        )
                                )
                            )
                        )
                    )
               )
             ORDER BY f.updated_at ASC, f.id ASC
             LIMIT ' . $limit
        );

        $fulfillments =
            $fulfillmentStmt
                ? (
                    $fulfillmentStmt->fetchAll(
                        PDO::FETCH_ASSOC
                    )
                    ?: []
                )
                : [];

        foreach ($fulfillments as $row) {
            $fulfillmentId =
                (int) $row['id'];

            $events =
                strtolower(
                    (string) (
                        $row['status']
                        ?? ''
                    )
                ) === 'delivered'
                    ? [
                        'shipped',
                        'delivered',
                    ]
                    : [
                        'shipped',
                    ];

            foreach ($events as $event) {
                try {
                    if (
                        shop_send_fulfillment_status_email(
                            $db,
                            $fulfillmentId,
                            $event
                        )
                    ) {
                        $summary['sent']++;
                    }
                } catch (Throwable $exception) {
                    $summary['failed']++;

                    if (
                        function_exists(
                            'llama_log_caught_exception'
                        )
                    ) {
                        llama_log_caught_exception(
                            $exception,
                            'shop.fulfillment_notification',
                            [
                                'fulfillment_id' =>
                                    $fulfillmentId,
                                'event' =>
                                    $event,
                            ]
                        );
                    }
                }
            }
        }

        /*
         * LIMIT applies only to refunded orders whose message
         * has never been sent or is old enough to retry.
         */
        $refundStmt = $db->query(
            'SELECT o.id
             FROM shop_orders o
             INNER JOIN shop_refunds r ON r.order_id = o.id AND r.status = "succeeded"
             LEFT JOIN shop_order_notifications refund_notice
                ON refund_notice.order_id = o.id
               AND refund_notice.notification_type =
                    "refund_confirmation"
             WHERE o.payment_status = "refunded"
               AND o.order_status = "refunded"
               AND (
                    refund_notice.id IS NULL
                    OR (
                        refund_notice.status <> "sent"
                        AND (
                            refund_notice.failed_at IS NULL
                            OR refund_notice.failed_at <=
                                DATE_SUB(
                                    UTC_TIMESTAMP(),
                                    INTERVAL 1 HOUR
                                )
                        )
                    )
               )
             ORDER BY o.updated_at ASC, o.id ASC
             LIMIT ' . $limit
        );

        $refundOrderIds =
            $refundStmt
                ? (
                    $refundStmt->fetchAll(
                        PDO::FETCH_COLUMN
                    )
                    ?: []
                )
                : [];

        foreach ($refundOrderIds as $orderId) {
            try {
                if (
                    shop_send_refund_confirmation(
                        $db,
                        (int) $orderId
                    )
                ) {
                    $summary['sent']++;
                }
            } catch (Throwable $exception) {
                $summary['failed']++;

                if (
                    function_exists(
                        'llama_log_caught_exception'
                    )
                ) {
                    llama_log_caught_exception(
                        $exception,
                        'shop.refund_notification_maintenance',
                        [
                            'order_id' =>
                                (int) $orderId,
                        ]
                    );
                }
            }
        }

        // Retry missing confirmed item refund messages and current customer
        // request updates. Never backfill a stale pending request after review.
        $followups = [];
        if (shop_item_refund_table_exists($db) && llama_shop_order_email_enabled($db, 'item_refund_confirmation')) {
            $stmt = $db->query(
                'SELECT r.id FROM shop_item_refunds r
                 LEFT JOIN shop_order_notifications n ON n.order_id = r.order_id
                    AND BINARY n.notification_type = BINARY CONCAT("item_refund_", r.id)
                 WHERE r.status = "succeeded"
                   AND (n.id IS NULL OR (n.status <> "sent" AND (n.failed_at IS NULL OR n.failed_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR))))
                 ORDER BY r.id ASC LIMIT ' . $limit
            );
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) $followups[] = ['item_refund', (int) $id];
        }
        if (shop_precancel_available($db) && llama_shop_order_email_enabled($db,'cancellation_refund_confirmation')) {
            $stmt = $db->query(
                'SELECT c.id FROM shop_precancellations c
                 LEFT JOIN shop_order_notifications n ON n.order_id=c.order_id
                    AND BINARY n.notification_type=BINARY CONCAT("precancel_",c.id)
                 WHERE c.status="succeeded"
                   AND (n.id IS NULL OR (n.status <> "sent" AND (n.failed_at IS NULL OR n.failed_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR))))
                 ORDER BY c.id ASC LIMIT ' . $limit
            );
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) $followups[] = ['precancel',(int) $id];
        }
        if (shop_order_requests_available($db) && llama_shop_order_email_enabled($db, 'order_request_update')) {
            $skipConfirmedCancellation = shop_precancel_available($db)
                ? ' AND NOT EXISTS (SELECT 1 FROM shop_precancellations c WHERE c.request_id=r.id AND c.order_id=r.order_id AND c.status="succeeded")'
                : '';
            $stmt = $db->query(
                'SELECT r.id FROM shop_order_requests r
                 LEFT JOIN shop_order_notifications n ON n.order_id = r.order_id
                    AND BINARY n.notification_type = BINARY CONCAT("req_", r.id, "_", r.status)
                 WHERE (n.id IS NULL OR (n.status <> "sent" AND (n.failed_at IS NULL OR n.failed_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR))))'
                 . $skipConfirmedCancellation . ' ORDER BY r.id ASC LIMIT ' . $limit
            );
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) $followups[] = ['request', (int) $id];
        }
        foreach ($followups as [$kind, $id]) {
            try {
                $sent = match ($kind) {
                    'item_refund' => shop_send_item_refund_confirmation($db,$id),
                    'precancel' => shop_send_cancellation_refund_confirmation($db,$id),
                    default => shop_send_order_request_update($db,$id),
                };
                if ($sent) $summary['sent']++;
            } catch (Throwable $exception) {
                $summary['failed']++;
                if (function_exists('llama_log_caught_exception')) {
                    llama_log_caught_exception($exception, 'shop.followup_notification_maintenance', ['kind' => $kind, 'id' => $id]);
                }
            }
        }

        shop_mark_notification_maintenance_run(
            $db
        );

        return $summary;

    } finally {
        try {
            $db->query(
                "SELECT RELEASE_LOCK('llamascout_shop_notification_email')"
            );
        } catch (Throwable) {
            // Connection cleanup releases the lock.
        }
    }
}
