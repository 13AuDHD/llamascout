-- PRIMARY Llama Scout database, not the NPS source database.
ALTER TABLE place_images
    ADD COLUMN IF NOT EXISTS photo_credit VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS photo_caption TEXT NULL,
    ADD COLUMN IF NOT EXISTS photo_source_url VARCHAR(2048) NULL;
