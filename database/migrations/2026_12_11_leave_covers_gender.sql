-- Leave (2026-12-11): several covering staff per request, gender-limited leave types.
-- legacy/includes/leave.php (leave_ensure_schema) also does this on first use.
CREATE TABLE IF NOT EXISTS hr_leave_covers (
    request_id INT UNSIGNED NOT NULL,
    user_id INT NOT NULL,
    PRIMARY KEY (request_id, user_id),
    KEY idx_hr_leave_cover_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hr_leave_types ADD COLUMN gender_only VARCHAR(10) NULL DEFAULT NULL;
UPDATE hr_leave_types SET gender_only = 'Female' WHERE name LIKE '%maternity%';
UPDATE hr_leave_types SET gender_only = 'Male' WHERE name LIKE '%paternity%';
