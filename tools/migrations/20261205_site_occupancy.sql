-- Current voluntary occupancy only; never a public check-in ledger.
CREATE TABLE IF NOT EXISTS site_occupancy_stays (
    user_id BIGINT UNSIGNED NOT NULL,
    place_id BIGINT UNSIGNED NOT NULL,
    site_id BIGINT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (user_id),
    KEY ix_site_occupancy_target (place_id, site_id, expires_at),
    KEY ix_site_occupancy_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
