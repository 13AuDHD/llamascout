-- Run on the REFERENCE database (reference_database), not the main database.
CREATE TABLE IF NOT EXISTS public_lands_recreation_sources (
    provider VARCHAR(16) NOT NULL,
    source_id VARCHAR(64) NOT NULL,
    source_name VARCHAR(255) NOT NULL,
    source_type VARCHAR(64) NOT NULL,
    source_hash CHAR(64) NOT NULL,
    source_json MEDIUMTEXT NOT NULL,
    synced_at DATETIME NOT NULL,
    PRIMARY KEY (provider, source_id),
    KEY idx_public_lands_name (provider, source_name, source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
