-- Place-owned factual answers; do not backfill from individual Site observations.
ALTER TABLE place_amenities
    ADD COLUMN IF NOT EXISTS accessible_restrooms TINYINT NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS shared_picnic_table TINYINT NULL DEFAULT NULL;
