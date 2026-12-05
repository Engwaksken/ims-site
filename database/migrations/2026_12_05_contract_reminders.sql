-- Contract expiry reminders (legacy/includes/hr.php hr_contract_reminders, run by legacy/cron/hr-reminders.php).
-- employee_directory.contract_end_date already exists. hr_ensure_schema also creates this table on first use.
CREATE TABLE IF NOT EXISTS hr_contract_reminders (
    reminder_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    employee_id INT NOT NULL,
    contract_end_date DATE NOT NULL,
    stage SMALLINT UNSIGNED NOT NULL,
    recipients VARCHAR(1000) NULL,
    sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (reminder_id),
    UNIQUE KEY uq_hr_contract_rem (employee_id, contract_end_date, stage)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
