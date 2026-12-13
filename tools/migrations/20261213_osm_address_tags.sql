-- Retain explicit source address tags in both atomic OSM snapshot tables.
ALTER TABLE osm_nearest_services ADD COLUMN IF NOT EXISTS address_tags JSON NULL;
ALTER TABLE osm_resource_import_stage ADD COLUMN IF NOT EXISTS address_tags JSON NULL;
