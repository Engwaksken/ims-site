-- What has been copied to Google Drive from the upload folders. Also created
-- on first use by legacy/includes/files-drive-backup.php.

CREATE TABLE IF NOT EXISTS upload_drive_files (
    path_hash CHAR(40) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    path VARCHAR(700) NOT NULL,
    drive_id VARCHAR(128) NULL,
    file_size BIGINT NULL COMMENT 'when last copied',
    file_mtime BIGINT NULL COMMENT 'when last copied',
    backed_up_at DATETIME NULL,
    attempts INT NOT NULL DEFAULT 0,
    last_attempt_at DATETIME NULL,
    last_error VARCHAR(500) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS upload_drive_folders (
    path_hash CHAR(40) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    path VARCHAR(700) NOT NULL COMMENT 'empty = the IMS Files folder',
    drive_id VARCHAR(128) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
