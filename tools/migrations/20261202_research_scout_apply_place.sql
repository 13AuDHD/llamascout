-- Track successful Place-answer application separately from approval.
-- Run in the main Llama Scout database after the reviews migration.
ALTER TABLE research_scout_reviews
    ADD COLUMN IF NOT EXISTS applied_at TIMESTAMP NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS applied_by_user_id BIGINT UNSIGNED NULL DEFAULT NULL;
