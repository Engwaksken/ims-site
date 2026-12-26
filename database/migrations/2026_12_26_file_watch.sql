-- File watch (includes/file-watch.php). The tables are also created by the first check.
CREATE TABLE IF NOT EXISTS file_watch_files (
    path_hash CHAR(64) NOT NULL PRIMARY KEY,
    path VARCHAR(1000) NOT NULL,
    sha256 VARCHAR(64) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS file_watch_changes (
    change_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    path_hash CHAR(64) NOT NULL,
    path VARCHAR(1000) NOT NULL,
    kind VARCHAR(10) NOT NULL,
    sha256 VARCHAR(64) NOT NULL,
    is_urgent TINYINT(1) NOT NULL DEFAULT 0,
    file_time DATETIME NULL,
    found_at DATETIME NOT NULL,
    notified_at DATETIME NULL,
    emailed_at DATETIME NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'open',
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    KEY idx_fw_status (status),
    KEY idx_fw_path (path_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS file_watch_state (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    trusted_at DATETIME NOT NULL,
    checked_at DATETIME NOT NULL,
    files INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
