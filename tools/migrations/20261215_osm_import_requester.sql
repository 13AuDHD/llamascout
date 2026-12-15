-- Primary database. Track the admin who authorized a full import and publication.
ALTER TABLE osm_resource_import_jobs ADD COLUMN IF NOT EXISTS requested_by BIGINT UNSIGNED NULL;
