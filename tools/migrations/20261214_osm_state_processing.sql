-- Persist the processing phase and exact counters for each state import batch.
CREATE TABLE IF NOT EXISTS osm_resource_processing_jobs (
    region VARCHAR(64) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    batch_id CHAR(32) CHARACTER SET ascii NOT NULL,
    phase ENUM('reconcile','publish','complete') NOT NULL DEFAULT 'reconcile',
    after_resource_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    reconciled INT UNSIGNED NOT NULL DEFAULT 0,
    updated_resources INT UNSIGNED NOT NULL DEFAULT 0,
    published INT UNSIGNED NOT NULL DEFAULT 0,
    held INT UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
