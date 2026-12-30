-- Run deliberately on the Llama Scout DB after backing it up.
-- Separate item refund requests from the existing whole-order refund record.
CREATE TABLE IF NOT EXISTS shop_item_refunds (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    order_item_id BIGINT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    amount_cents BIGINT UNSIGNED NOT NULL,
    currency CHAR(3) NOT NULL,
    stripe_payment_intent_id VARCHAR(255) NOT NULL,
    stripe_line_item_id VARCHAR(255) NOT NULL,
    stripe_refund_id VARCHAR(255) NULL,
    request_key CHAR(32) NOT NULL,
    status VARCHAR(32) NOT NULL,
    requested_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_shop_item_refund_request (request_key),
    UNIQUE KEY uq_shop_item_refund_stripe (stripe_refund_id),
    KEY idx_shop_item_refunds_order (order_id, status),
    KEY idx_shop_item_refunds_item (order_item_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
