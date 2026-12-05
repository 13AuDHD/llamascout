-- Primary Llama Scout database. No existing data is rewritten.
CREATE TABLE IF NOT EXISTS place_campsite_ridb_sources (
    source_external_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    place_id BIGINT UNSIGNED NOT NULL,
    campsite_id BIGINT UNSIGNED NOT NULL,
    facility_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source_snapshot LONGTEXT NOT NULL,
    confirmed_by_user_id BIGINT UNSIGNED NOT NULL,
    confirmed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (source_external_id),
    KEY site_sources (place_id, campsite_id),
    KEY facility_sources (place_id, facility_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
