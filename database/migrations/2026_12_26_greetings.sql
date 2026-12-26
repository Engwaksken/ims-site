-- Birthday and public holiday messages. Everything here is also created by
-- legacy/includes/greetings.php the first time it runs, which adds the starting messages too.
-- Cron: legacy/cron/greetings.php (0 7,9,11 * * *)

-- "Duplicate column name" means it is already there: carry on.
ALTER TABLE users ADD COLUMN date_of_birth DATE NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS greeting_messages (
    message_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(10) NOT NULL,
    holiday_name VARCHAR(120) NULL,
    send_date DATE NULL,
    audiences VARCHAR(100) NOT NULL,
    subject VARCHAR(190) NOT NULL,
    body TEXT NOT NULL,
    via_app TINYINT(1) NOT NULL DEFAULT 1,
    via_email TINYINT(1) NOT NULL DEFAULT 1,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    updated_by INT NULL,
    updated_at DATETIME NOT NULL,
    KEY idx_greet_kind (kind, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS greeting_settings (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    email_daily_limit INT UNSIGNED NOT NULL DEFAULT 300,
    skip_dates TEXT NULL,
    last_run_at DATETIME NULL,
    holidays_added_to SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    updated_by INT NULL,
    updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS greeting_log (
    log_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    occasion_key VARCHAR(60) NOT NULL,
    recipient_key VARCHAR(40) NOT NULL,
    message_id INT UNSIGNED NOT NULL,
    audience VARCHAR(12) NOT NULL,
    user_id INT NULL,
    recipient_name VARCHAR(200) NOT NULL,
    email VARCHAR(190) NULL,
    subject VARCHAR(190) NOT NULL,
    in_app TINYINT(1) NOT NULL DEFAULT 0,
    email_status VARCHAR(10) NOT NULL DEFAULT 'none',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    emailed_at DATETIME NULL,
    UNIQUE KEY uq_greet_once (occasion_key, recipient_key),
    KEY idx_greet_created (created_at),
    KEY idx_greet_emailed (emailed_at),
    KEY idx_greet_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS greeting_optouts (
    email_hash CHAR(64) NOT NULL PRIMARY KEY,
    email VARCHAR(190) NULL,
    created_by INT NULL,
    created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS greeting_dob_checked (
    application_id INT NOT NULL PRIMARY KEY
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
