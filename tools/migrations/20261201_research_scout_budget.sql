-- Research Scout pilot: a lifetime application budget and durable per-call ledger.
-- Run before using model/budget settings. No existing records are modified.
CREATE TABLE IF NOT EXISTS research_scout_settings (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    model_id VARCHAR(80) NOT NULL DEFAULT 'gpt-6-luna',
    budget_microusd BIGINT UNSIGNED NOT NULL DEFAULT 5000000,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO research_scout_settings (id, model_id, budget_microusd)
VALUES (1, 'gpt-6-luna', 5000000);

CREATE TABLE IF NOT EXISTS research_scout_usage (
    request_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    model_id VARCHAR(80) NOT NULL,
    status ENUM('reserved','settled','uncertain') NOT NULL DEFAULT 'reserved',
    reserved_microusd BIGINT UNSIGNED NOT NULL,
    actual_microusd BIGINT UNSIGNED NULL,
    input_tokens BIGINT UNSIGNED NULL,
    output_tokens BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
