-- Communications content and media coverage (also auto-created by legacy/includes/comms-tracker.php).

CREATE TABLE IF NOT EXISTS comms_content (
    item_id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(190) NOT NULL,
    content_type VARCHAR(40) NOT NULL,
    channels VARCHAR(255) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Idea',
    owner_id INT NULL,
    project_name VARCHAR(190) NULL,
    due_date DATE NULL,
    published_on DATE NULL,
    link VARCHAR(500) NULL,
    reach INT UNSIGNED NULL,
    engagements INT UNSIGNED NULL,
    notes TEXT NULL,
    created_by INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_ct_status (status),
    KEY idx_ct_owner (owner_id),
    KEY idx_ct_published (published_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS comms_media (
    media_id INT AUTO_INCREMENT PRIMARY KEY,
    outlet VARCHAR(190) NOT NULL,
    media_type VARCHAR(40) NOT NULL,
    coverage_date DATE NOT NULL,
    headline VARCHAR(255) NOT NULL,
    link VARCHAR(500) NULL,
    tone VARCHAR(20) NOT NULL DEFAULT 'Neutral',
    project_name VARCHAR(190) NULL,
    notes TEXT NULL,
    created_by INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_ct_media_date (coverage_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
