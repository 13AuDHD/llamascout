ALTER TABLE resources
    ADD COLUMN IF NOT EXISTS access_policy ENUM('public','registered_guests','customers','members','restricted','unknown') NOT NULL DEFAULT 'unknown';
