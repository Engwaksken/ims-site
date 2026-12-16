-- ============================================================================
-- IMS: staff monthly reports (/monthly-reports)
-- ============================================================================
-- Staff write one report per month and submit it to their supervisor
-- (employee_directory.supervisor_id), who approves it or returns it with
-- comments. See legacy/includes/monthly-reports.php, which also creates
-- these tables on first use. Safe to run more than once.
-- ============================================================================

CREATE TABLE IF NOT EXISTS staff_monthly_reports (
    report_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    period CHAR(7) NOT NULL,                      -- YYYY-MM
    supervisor_id INT NULL,                       -- who it was sent to
    status VARCHAR(20) NOT NULL DEFAULT 'Draft',  -- Draft, Submitted, Returned, Approved
    achievements MEDIUMTEXT NULL,
    activities MEDIUMTEXT NULL,
    challenges MEDIUMTEXT NULL,
    next_plans MEDIUMTEXT NULL,
    support_needed MEDIUMTEXT NULL,
    submitted_at DATETIME NULL,
    reviewed_at DATETIME NULL,
    reviewed_by INT NULL,
    review_comment TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_smr_user_period (user_id, period),
    KEY idx_smr_supervisor (supervisor_id, status),
    KEY idx_smr_period (period, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_monthly_report_log (
    log_id INT AUTO_INCREMENT PRIMARY KEY,
    report_id INT NOT NULL,
    action VARCHAR(30) NOT NULL,                  -- Created, Submitted, Resubmitted, Approved, Returned
    note TEXT NULL,
    actor_id INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_smrl_report (report_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
