CREATE TABLE IF NOT EXISTS shop_precancellations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    request_id BIGINT UNSIGNED NOT NULL,
    requested_by BIGINT UNSIGNED NOT NULL,
    request_key CHAR(32) NOT NULL,
    stripe_payment_intent_id VARCHAR(255) NOT NULL,
    stripe_refund_id VARCHAR(255) NULL,
    currency CHAR(3) NOT NULL,
    amount_cents INT UNSIGNED NOT NULL,
    quote_json LONGTEXT NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'requesting',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_shop_precancel_order (order_id),
    UNIQUE KEY uq_shop_precancel_key (request_key),
    UNIQUE KEY uq_shop_precancel_stripe (stripe_refund_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
