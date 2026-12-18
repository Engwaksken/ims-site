-- Safeguarding cases, case timeline and training records (also auto-created by legacy/includes/safeguarding.php).

CREATE TABLE IF NOT EXISTS sg_cases (
    case_id INT AUTO_INCREMENT PRIMARY KEY,
    case_ref VARCHAR(20) NULL,
    category VARCHAR(80) NOT NULL,
    risk_level VARCHAR(20) NOT NULL DEFAULT 'Medium',
    status VARCHAR(20) NOT NULL DEFAULT 'Reported',
    incident_date DATE NULL,
    location VARCHAR(190) NULL,
    project_name VARCHAR(190) NULL,
    people_involved TEXT NULL,
    description TEXT NOT NULL,
    reported_by_name VARCHAR(190) NULL,
    reported_by INT NULL,
    assigned_to INT NULL,
    referred_to VARCHAR(190) NULL,
    next_followup DATE NULL,
    outcome TEXT NULL,
    closed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_sg_status (status),
    KEY idx_sg_assigned (assigned_to),
    KEY idx_sg_reported (reported_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sg_case_actions (
    action_id INT AUTO_INCREMENT PRIMARY KEY,
    case_id INT NOT NULL,
    user_id INT NULL,
    action_date DATE NOT NULL,
    note TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_sg_action_case (case_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sg_trainings (
    record_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    item_type VARCHAR(30) NOT NULL DEFAULT 'Training',
    title VARCHAR(190) NOT NULL,
    provider VARCHAR(190) NULL,
    completed_on DATE NOT NULL,
    expires_on DATE NULL,
    notes TEXT NULL,
    created_by INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_sg_training_user (user_id),
    KEY idx_sg_training_expiry (expires_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Anonymous reports with a tracking code, and messages to the reporter.
ALTER TABLE sg_cases
    ADD COLUMN is_anonymous TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN tracking_hash CHAR(64) NULL,
    ADD COLUMN reporter_contact VARCHAR(190) NULL,
    ADD UNIQUE KEY uq_sg_tracking (tracking_hash);
ALTER TABLE sg_case_actions
    ADD COLUMN shared_with_reporter TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN from_reporter TINYINT(1) NOT NULL DEFAULT 0;
