-- Preserve existing ratings and track which negative feedback staff have reviewed.
ALTER TABLE kb_article_feedback ADD COLUMN IF NOT EXISTS reviewed_at DATETIME NULL DEFAULT NULL;
