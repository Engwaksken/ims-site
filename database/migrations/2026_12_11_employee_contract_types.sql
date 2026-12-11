-- Employee contract types: Full time, Part time, Temporary, Contract, Consultant, Internship, Volunteer, Casual.
-- Old values are renamed (Staff -> Full time, Temp -> Temporary).
-- legacy/includes/employee-profile.php employee_ensure_contract_types() does the same on first use.
ALTER TABLE employee_directory MODIFY contract_type VARCHAR(50) NULL DEFAULT NULL;
UPDATE employee_directory SET contract_type = 'Full time' WHERE contract_type = 'Staff';
UPDATE employee_directory SET contract_type = 'Temporary' WHERE contract_type = 'Temp';
