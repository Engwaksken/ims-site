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

-- Per-post figures and weekly / monthly channel figures.
ALTER TABLE comms_content
    ADD COLUMN views INT UNSIGNED NULL,
    ADD COLUMN likes INT UNSIGNED NULL,
    ADD COLUMN comments INT UNSIGNED NULL,
    ADD COLUMN shares INT UNSIGNED NULL,
    ADD COLUMN clicks INT UNSIGNED NULL;

CREATE TABLE IF NOT EXISTS comms_metrics (
    metric_id INT AUTO_INCREMENT PRIMARY KEY,
    period_type VARCHAR(10) NOT NULL,
    period_start DATE NOT NULL,
    channel VARCHAR(40) NOT NULL,
    followers INT UNSIGNED NULL,
    new_followers INT UNSIGNED NULL,
    posts INT UNSIGNED NULL,
    reach INT UNSIGNED NULL,
    impressions INT UNSIGNED NULL,
    views INT UNSIGNED NULL,
    likes INT UNSIGNED NULL,
    comments INT UNSIGNED NULL,
    shares INT UNSIGNED NULL,
    clicks INT UNSIGNED NULL,
    website_users INT UNSIGNED NULL,
    new_users INT UNSIGNED NULL,
    sessions INT UNSIGNED NULL,
    pageviews INT UNSIGNED NULL,
    avg_engagement_sec INT UNSIGNED NULL,
    engagement_rate DECIMAL(5,2) NULL,
    notes TEXT NULL,
    updated_by INT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ct_metric (period_type, period_start, channel)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
