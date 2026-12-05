-- Run on the primary Llama Scout database, not the RIDB mirror.
ALTER TABLE place_campsites
    ADD COLUMN IF NOT EXISTS ridb_source_facility_id VARCHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS ridb_source_loop VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS ridb_source_site_label VARCHAR(160) NULL;
