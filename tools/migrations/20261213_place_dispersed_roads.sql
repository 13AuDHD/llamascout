-- Separate line geometry from existing campground polygons. No existing feature is converted.
CREATE TABLE IF NOT EXISTS place_dispersed_roads (
    place_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    sections_json JSON NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    updated_by BIGINT UNSIGNED NOT NULL,
    CONSTRAINT fk_dispersed_road_place FOREIGN KEY (place_id) REFERENCES places(id) ON DELETE CASCADE
) ENGINE=InnoDB;
