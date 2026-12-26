-- Editing documents in Word, Excel or PowerPoint (legacy/includes/office-edit.php).
-- The page also creates this on first use. Safe to re-run.

CREATE TABLE IF NOT EXISTS document_office_edits (
    edit_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    token_hash CHAR(64) NOT NULL,
    document_id INT NOT NULL,
    user_id INT NOT NULL,
    password_mark CHAR(64) NOT NULL,
    file_name VARCHAR(120) NOT NULL,
    base_version INT NOT NULL,
    saved_version INT NULL,
    lock_token VARCHAR(80) NULL,
    lock_until DATETIME NULL,
    made_checkout TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (edit_id),
    UNIQUE KEY uq_office_edit_token (token_hash),
    KEY idx_office_edit_document (document_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
