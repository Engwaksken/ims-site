-- Fingerprint sign-in for the phone app (legacy/includes/app-device-keys.php).
-- The table is also created on first use; this file is for a planned migration.
CREATE TABLE IF NOT EXISTS app_device_keys (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    selector CHAR(24) NOT NULL,
    secret_hash CHAR(64) NOT NULL,
    password_tag CHAR(64) NOT NULL,
    device_name VARCHAR(100) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME NULL,
    revoked_at DATETIME NULL,
    UNIQUE KEY uq_app_device_selector (selector),
    KEY idx_app_device_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
