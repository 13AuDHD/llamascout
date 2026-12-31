CREATE TABLE IF NOT EXISTS shop_order_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    requested_by BIGINT UNSIGNED NOT NULL,
    request_type ENUM('cancel','return') NOT NULL,
    items_json LONGTEXT NOT NULL,
    reason VARCHAR(255) NULL,
    status ENUM('pending','resolved','declined') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_shop_order_requests_order (order_id, status),
    KEY idx_shop_order_requests_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
