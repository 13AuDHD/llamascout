-- Immutable source-only OSM geometry retained independently of published Place features.
CREATE TABLE IF NOT EXISTS osm_boundary_source_baselines (
    source_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    osm_type ENUM('way','relation') NOT NULL,
    osm_id BIGINT UNSIGNED NOT NULL,
    source_snapshot JSON NOT NULL,
    captured_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY osm_identity(osm_type,osm_id)
) ENGINE=InnoDB;
