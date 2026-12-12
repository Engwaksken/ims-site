-- What has been copied to Google Drive from the documents library. Also
-- created on first use by legacy/includes/documents-drive-backup.php.

CREATE TABLE IF NOT EXISTS document_drive_files (
    document_id INT NOT NULL PRIMARY KEY,
    drive_id VARCHAR(128) NULL,
    file_path VARCHAR(500) NULL COMMENT 'stored file last copied',
    drive_name VARCHAR(255) NULL,
    drive_parent VARCHAR(128) NULL,
    backed_up_at DATETIME NULL,
    attempts INT NOT NULL DEFAULT 0,
    last_attempt_at DATETIME NULL,
    last_error VARCHAR(500) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS document_drive_folders (
    folder_id INT NOT NULL PRIMARY KEY COMMENT '0 = the IMS Documents folder',
    drive_id VARCHAR(128) NOT NULL,
    drive_name VARCHAR(255) NOT NULL,
    drive_parent VARCHAR(128) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
