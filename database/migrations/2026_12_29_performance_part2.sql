-- Management actions, quarterly appraisals, and figures for the Executive Director and Board dashboards.
-- The includes (management-actions, quarter-appraisals, org-dashboards) create the same by themselves on first use;
-- this file is for setting them up beforehand. Run after 2026_12_29_performance.sql.

CREATE TABLE IF NOT EXISTS pm_actions (
    action_id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(300) NOT NULL,
    details TEXT NULL,
    meeting VARCHAR(200) NOT NULL DEFAULT '',
    decided_on DATE NULL,
    owner_id INT NOT NULL,
    due_date DATE NOT NULL,
    first_due_date DATE NOT NULL,
    priority VARCHAR(10) NOT NULL DEFAULT 'Normal',
    plan_item_id INT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Open',
    latest_note TEXT NULL,
    created_by INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL,
    closed_at DATETIME NULL,
    KEY idx_pm_action_owner (owner_id, status),
    KEY idx_pm_action_due (status, due_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pm_rounds (
    round_id INT AUTO_INCREMENT PRIMARY KEY,
    year SMALLINT NOT NULL,
    quarter TINYINT NOT NULL,
    due_date DATE NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'Open',
    opened_by INT NULL,
    opened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_by INT NULL,
    closed_at DATETIME NULL,
    UNIQUE KEY uq_pm_round (year, quarter)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pm_funding (
    funding_id INT AUTO_INCREMENT PRIMARY KEY,
    funder VARCHAR(200) NOT NULL,
    title VARCHAR(300) NOT NULL,
    amount DECIMAL(18,2) NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'UGX',
    stage VARCHAR(20) NOT NULL DEFAULT 'Prospect',
    decision_on DATE NULL,
    owner_id INT NULL,
    note TEXT NULL,
    removed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_pm_funding_stage (stage, decision_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pm_risks (
    risk_id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(300) NOT NULL,
    area VARCHAR(40) NOT NULL,
    likelihood TINYINT NOT NULL,
    impact TINYINT NOT NULL,
    mitigation TEXT NULL,
    owner_id INT NULL,
    review_on DATE NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'Open',
    removed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_pm_risk_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pm_finance (
    finance_id INT AUTO_INCREMENT PRIMARY KEY,
    period CHAR(7) NOT NULL,
    income DECIMAL(18,2) NOT NULL,
    spending DECIMAL(18,2) NOT NULL,
    reserves DECIMAL(18,2) NULL,
    currency CHAR(3) NOT NULL DEFAULT 'UGX',
    note TEXT NULL,
    removed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pm_finance_period (period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE performance_appraisals
    ADD COLUMN IF NOT EXISTS round_id INT NULL,
    ADD COLUMN IF NOT EXISTS overall_score DECIMAL(5,2) NULL,
    ADD COLUMN IF NOT EXISTS total_kra_weight DECIMAL(6,2) NULL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_appraisal_round ON performance_appraisals (user_id, round_id);

ALTER TABLE appraisal_kpis
    ADD COLUMN IF NOT EXISTS source_kpi_id INT NULL,
    ADD COLUMN IF NOT EXISTS unit VARCHAR(50) NULL,
    ADD COLUMN IF NOT EXISTS target_value DECIMAL(18,2) NULL,
    ADD COLUMN IF NOT EXISTS actual_value DECIMAL(18,2) NULL,
    ADD COLUMN IF NOT EXISTS result_pct DECIMAL(9,2) NULL;
