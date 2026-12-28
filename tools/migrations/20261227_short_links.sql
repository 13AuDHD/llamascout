-- Explicit one-time migration, never executed on a web request.
CREATE TABLE IF NOT EXISTS short_links (
    code VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    target_kind ENUM('place','resource','page') NOT NULL,
    entity_id BIGINT UNSIGNED DEFAULT NULL,
    target_path VARCHAR(1024) DEFAULT NULL,
    target_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY short_links_created (created_at, code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
