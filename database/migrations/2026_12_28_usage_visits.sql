-- Web and mobile app visits for the Activity Log (legacy/includes/usage-log.php).
-- The table is also created on first use; this file is for a planned migration.
CREATE TABLE IF NOT EXISTS usage_visits (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    channel VARCHAR(10) NOT NULL DEFAULT 'web',
    device_type VARCHAR(20) NOT NULL DEFAULT '',
    device_model VARCHAR(80) NOT NULL DEFAULT '',
    os VARCHAR(40) NOT NULL DEFAULT '',
    browser VARCHAR(40) NOT NULL DEFAULT '',
    app_version VARCHAR(20) NOT NULL DEFAULT '',
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    started_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    page_views INT UNSIGNED NOT NULL DEFAULT 1,
    KEY idx_usage_channel_seen (channel, last_seen_at),
    KEY idx_usage_user (user_id),
    KEY idx_usage_started (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
