-- Separate ODbL source reference catalog. Never updates published Place geometry.
CREATE TABLE IF NOT EXISTS osm_campground_boundary_snapshots (
    region VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    snapshot_date DATE NULL,
    feature_count INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS osm_campground_boundaries (
    region VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    osm_type ENUM('way','relation') NOT NULL,
    osm_id BIGINT UNSIGNED NOT NULL,
    min_lat DOUBLE NOT NULL, max_lat DOUBLE NOT NULL,
    min_lon DOUBLE NOT NULL, max_lon DOUBLE NOT NULL,
    element_json JSON NOT NULL,
    PRIMARY KEY(region,osm_type,osm_id),
    KEY boundary_lat(min_lat,max_lat),
    KEY boundary_lon(min_lon,max_lon),
    CONSTRAINT campground_snapshot_region FOREIGN KEY(region) REFERENCES osm_campground_boundary_snapshots(region)
) ENGINE=InnoDB;
