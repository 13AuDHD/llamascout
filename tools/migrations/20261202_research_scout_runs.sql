-- Durable Research Scout previews. Run in the main Llama Scout database.
-- No questionnaire or usage rows are changed.
CREATE TABLE IF NOT EXISTS research_scout_runs (
    run_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    place_id BIGINT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    model_id VARCHAR(80) NOT NULL,
    research_mode ENUM('local','web') NOT NULL,
    status ENUM('running','partial','completed','failed') NOT NULL DEFAULT 'running',
    context_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    site_count INT UNSIGNED NOT NULL DEFAULT 0,
    proposal_count INT UNSIGNED NOT NULL DEFAULT 0,
    result_json LONGTEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY research_scout_runs_place_created (place_id, created_at, run_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
