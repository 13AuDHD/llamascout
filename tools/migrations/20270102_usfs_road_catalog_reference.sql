-- Install in Llama Scout's dedicated reference database.
-- Road catalog generations contain metadata only; no Place or Site rows.
CREATE TABLE IF NOT EXISTS usfs_road_catalog_runs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    state_slug VARCHAR(40) CHARACTER SET ascii NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii NOT NULL DEFAULT 'running',
    cursor_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    geometry_json MEDIUMTEXT NOT NULL,
    rows_cached INT UNSIGNED NOT NULL DEFAULT 0,
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_usfs_catalog_runs_state (state_slug,status,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS usfs_road_catalog_routes (
    run_id BIGINT UNSIGNED NOT NULL,
    route_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    scope_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    road_id VARCHAR(100) NOT NULL,
    road_name VARCHAR(200) NOT NULL,
    forest VARCHAR(150) NOT NULL,
    district VARCHAR(150) NOT NULL,
    PRIMARY KEY (run_id,route_key,scope_key),
    KEY idx_usfs_catalog_scope (run_id,forest,district),
    KEY idx_usfs_catalog_road_id (run_id,road_id),
    CONSTRAINT fk_usfs_catalog_run FOREIGN KEY (run_id) REFERENCES usfs_road_catalog_runs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
