-- Planning and performance: plans, KPI links, monthly milestones, weekly plans and reports.
-- legacy/includes/performance.php creates the same tables and columns by itself on first use;
-- this file is for setting them up beforehand.

CREATE TABLE IF NOT EXISTS pm_plans (
    plan_id INT AUTO_INCREMENT PRIMARY KEY,
    plan_type VARCHAR(20) NOT NULL,
    slot VARCHAR(60) NOT NULL,
    title VARCHAR(200) NOT NULL,
    start_year SMALLINT NOT NULL,
    end_year SMALLINT NOT NULL,
    department_id INT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Draft',
    created_by INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    submitted_by INT NULL,
    submitted_at DATETIME NULL,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    review_comment TEXT NULL,
    UNIQUE KEY uq_pm_plan_slot (slot),
    KEY idx_pm_plan_type (plan_type, start_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pm_items (
    item_id INT AUTO_INCREMENT PRIMARY KEY,
    plan_id INT NOT NULL,
    parent_id INT NULL,
    kind VARCHAR(20) NOT NULL,
    code VARCHAR(40) NOT NULL DEFAULT '',
    title VARCHAR(300) NOT NULL,
    description TEXT NULL,
    unit VARCHAR(50) NOT NULL DEFAULT '',
    baseline DECIMAL(18,2) NULL,
    target DECIMAL(18,2) NULL,
    start_date DATE NULL,
    due_date DATE NULL,
    budget DECIMAL(18,2) NULL,
    currency CHAR(3) NOT NULL DEFAULT 'UGX',
    responsible_user_id INT NULL,
    department_id INT NULL,
    weight DECIMAL(7,2) NOT NULL DEFAULT 1,
    link_mode VARCHAR(10) NOT NULL DEFAULT 'percent',
    removed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_pm_item_plan (plan_id, removed_at),
    KEY idx_pm_item_parent (parent_id),
    KEY idx_pm_item_due (due_date, responsible_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pm_item_targets (
    item_id INT NOT NULL,
    year SMALLINT NOT NULL,
    target DECIMAL(18,2) NOT NULL,
    PRIMARY KEY (item_id, year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pm_item_updates (
    update_id INT AUTO_INCREMENT PRIMARY KEY,
    item_id INT NOT NULL,
    year SMALLINT NOT NULL,
    actual DECIMAL(18,2) NOT NULL,
    note TEXT NULL,
    user_id INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_pm_update (item_id, year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pm_milestones (
    kpi_id INT NOT NULL,
    month TINYINT NOT NULL,
    target DECIMAL(18,2) NULL,
    deliverable VARCHAR(500) NOT NULL DEFAULT '',
    PRIMARY KEY (kpi_id, month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pm_weeks (
    week_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    week_start DATE NOT NULL,
    supervisor_id INT NULL,
    department_id INT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Draft',
    planned_at DATETIME NULL,
    submitted_at DATETIME NULL,
    challenges TEXT NULL,
    solutions TEXT NULL,
    support_needed TEXT NULL,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    review_comment TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pm_week (user_id, week_start),
    KEY idx_pm_week_sup (supervisor_id, status),
    KEY idx_pm_week_start (week_start, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pm_results (
    result_id INT AUTO_INCREMENT PRIMARY KEY,
    kpi_id INT NOT NULL,
    kind VARCHAR(10) NOT NULL DEFAULT 'Weekly',
    week_id INT NULL,
    task_id INT NULL,
    user_id INT NOT NULL,
    department_id INT NULL,
    supervisor_id INT NULL,
    kpi_title VARCHAR(300) NOT NULL,
    activity VARCHAR(300) NOT NULL DEFAULT '',
    result_date DATE NOT NULL,
    value DECIMAL(18,2) NOT NULL,
    note TEXT NULL,
    approved_by INT NULL,
    approved_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    voided_at DATETIME NULL,
    void_reason VARCHAR(500) NULL,
    KEY idx_pm_result_kpi (kpi_id, voided_at, result_date),
    KEY idx_pm_result_week (week_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pm_evidence (
    evidence_id INT AUTO_INCREMENT PRIMARY KEY,
    week_id INT NOT NULL,
    task_id INT NULL,
    original_name VARCHAR(255) NOT NULL,
    stored_name VARCHAR(120) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    file_size INT UNSIGNED NOT NULL DEFAULT 0,
    uploaded_by INT NOT NULL,
    uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_pm_evidence_week (week_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pm_changes (
    change_id INT AUTO_INCREMENT PRIMARY KEY,
    subject_type VARCHAR(10) NOT NULL,
    subject_id INT NOT NULL,
    plan_id INT NULL,
    owner_id INT NULL,
    action VARCHAR(10) NOT NULL DEFAULT 'edit',
    subject_title VARCHAR(300) NOT NULL,
    changes_json MEDIUMTEXT NOT NULL,
    reason TEXT NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Pending',
    requested_by INT NOT NULL,
    requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_by INT NULL,
    decided_at DATETIME NULL,
    decision_note TEXT NULL,
    KEY idx_pm_change_status (status, subject_type),
    KEY idx_pm_change_subject (subject_type, subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pm_log (
    log_id INT AUTO_INCREMENT PRIMARY KEY,
    subject_type VARCHAR(10) NOT NULL,
    subject_id INT NOT NULL,
    action VARCHAR(60) NOT NULL,
    note TEXT NULL,
    actor_id INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_pm_log (subject_type, subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pm_reminders (
    user_id INT NOT NULL,
    reminder_key VARCHAR(80) NOT NULL,
    sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, reminder_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE kpis
    ADD COLUMN IF NOT EXISTS plan_item_id INT NULL,
    ADD COLUMN IF NOT EXISTS link_mode VARCHAR(10) NOT NULL DEFAULT 'percent';

ALTER TABLE employee_tasks
    ADD COLUMN IF NOT EXISTS pm_week_id INT NULL,
    ADD COLUMN IF NOT EXISTS planned_hours DECIMAL(6,2) NULL,
    ADD COLUMN IF NOT EXISTS actual_hours DECIMAL(6,2) NULL,
    ADD COLUMN IF NOT EXISTS expected_deliverable VARCHAR(500) NULL,
    ADD COLUMN IF NOT EXISTS result_value DECIMAL(18,2) NULL,
    ADD COLUMN IF NOT EXISTS result_note TEXT NULL,
    ADD COLUMN IF NOT EXISTS evidence_link VARCHAR(500) NULL,
    ADD COLUMN IF NOT EXISTS unplanned TINYINT(1) NOT NULL DEFAULT 0;

CREATE INDEX IF NOT EXISTS idx_employee_tasks_pm_week ON employee_tasks (pm_week_id);
