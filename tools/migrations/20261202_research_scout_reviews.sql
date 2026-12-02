-- Research Scout proposal decisions; run in the main database.
CREATE TABLE IF NOT EXISTS research_scout_reviews (
    run_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    proposal_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    decision ENUM('approved','rejected','pending') NOT NULL,
    reviewer_user_id BIGINT UNSIGNED NOT NULL,
    reviewed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (run_id, proposal_hash),
    KEY research_scout_reviews_run_decision (run_id, decision),
    CONSTRAINT fk_research_scout_reviews_run
        FOREIGN KEY (run_id) REFERENCES research_scout_runs (run_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
