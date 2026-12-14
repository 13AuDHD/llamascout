-- Run after 20261127_osm_browser_import.sql. Preserve existing job modes and rows.
ALTER TABLE osm_resource_import_jobs MODIFY COLUMN import_mode ENUM('local','browser','full') NOT NULL DEFAULT 'local';
