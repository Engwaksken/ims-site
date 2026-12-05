-- Leave management (legacy/includes/leave.php). The page also creates these on first use.
CREATE TABLE IF NOT EXISTS hr_leave_types (
    type_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(80) NOT NULL,
    days_per_year DECIMAL(5,1) NOT NULL DEFAULT 0,
    tracks_balance TINYINT(1) NOT NULL DEFAULT 1,
    is_paid TINYINT(1) NOT NULL DEFAULT 1,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    PRIMARY KEY (type_id),
    UNIQUE KEY uq_hr_leave_type_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO hr_leave_types (name, days_per_year, tracks_balance, is_paid, sort_order) VALUES
    ('Annual leave', 21, 1, 1, 10),
    ('Sick leave', 0, 0, 1, 20),
    ('Maternity leave', 60, 1, 1, 30),
    ('Paternity leave', 4, 1, 1, 40),
    ('Compassionate leave', 0, 0, 1, 50),
    ('Study leave', 0, 0, 1, 60),
    ('Unpaid leave', 0, 0, 0, 70);

CREATE TABLE IF NOT EXISTS hr_leave_requests (
    request_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,
    type_id INT UNSIGNED NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    half_day TINYINT(1) NOT NULL DEFAULT 0,
    days DECIMAL(5,1) NOT NULL,
    reason VARCHAR(1000) NULL,
    cover_user_id INT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'Pending',
    approver_id INT NULL,
    decided_by INT NULL,
    decided_at DATETIME NULL,
    decision_note VARCHAR(500) NULL,
    created_by INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (request_id),
    KEY idx_hr_leave_user (user_id, start_date),
    KEY idx_hr_leave_dates (status, start_date, end_date),
    KEY idx_hr_leave_approver (approver_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hr_leave_adjustments (
    adjustment_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,
    type_id INT UNSIGNED NOT NULL,
    leave_year SMALLINT UNSIGNED NOT NULL,
    days DECIMAL(5,1) NOT NULL,
    note VARCHAR(255) NULL,
    created_by INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (adjustment_id),
    KEY idx_hr_leave_adj (user_id, type_id, leave_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hr_leave_holidays (
    holiday_date DATE NOT NULL,
    name VARCHAR(120) NOT NULL,
    PRIMARY KEY (holiday_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
