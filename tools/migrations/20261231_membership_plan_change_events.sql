CREATE TABLE IF NOT EXISTS membership_plan_change_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL, stripe_subscription_id VARCHAR(255) NOT NULL,
 from_interval ENUM('monthly','annual') NOT NULL, to_interval ENUM('monthly','annual') NOT NULL,
 changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, last_attempt_at DATETIME NULL, sent_at DATETIME NULL,
 KEY idx_membership_plan_change_pending (sent_at,last_attempt_at,id), KEY idx_membership_plan_change_user (user_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
