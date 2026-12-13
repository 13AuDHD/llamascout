-- Explicit admin dismissal of an unpublished OSM identity. Existing records stay intact.
ALTER TABLE osm_resource_publications MODIFY COLUMN disposition ENUM('published','review','archived') NOT NULL;
