-- Personal notification settings and phone-app pop-up keys (My Profile > Notifications).
-- The code also creates these on first use (np_ensure_table, appnt_ensure_table).

CREATE TABLE IF NOT EXISTS notification_prefs (
    user_id INT NOT NULL PRIMARY KEY,
    popups_enabled TINYINT(1) NOT NULL DEFAULT 0,
    prefs TEXT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS app_notify_tokens (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    selector CHAR(24) NOT NULL,
    secret_hash CHAR(64) NOT NULL,
    password_tag CHAR(64) NOT NULL,
    device_name VARCHAR(100) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME NULL,
    revoked_at DATETIME NULL,
    UNIQUE KEY uq_app_notify_selector (selector),
    KEY idx_app_notify_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
