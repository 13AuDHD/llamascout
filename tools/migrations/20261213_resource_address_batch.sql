-- Persistent provider jobs, exact half-credit accounting and manual field protection.
ALTER TABLE resources ADD COLUMN IF NOT EXISTS manual_address_fields JSON NULL;
ALTER TABLE resource_address_daily_usage ADD COLUMN IF NOT EXISTS batch_half_credits INT UNSIGNED NOT NULL DEFAULT 0;
CREATE TABLE IF NOT EXISTS resource_address_batch_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    status ENUM('submitting','pending','received','complete','blocked') NOT NULL,
    provider_job_id VARCHAR(128) CHARACTER SET ascii NULL,
    inputs JSON NOT NULL,
    results JSON NULL,
    summary JSON NULL,
    message VARCHAR(255) NULL,
    next_poll_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_resource_batch_status(status,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
