-- Which participant (beneficiaries row) each application belongs to. Also
-- created on first use by legacy/includes/applicant-participants.php, which
-- adds applicants to /participants and makes beneficiaries.gender nullable
-- (not every application form asks for it).

CREATE TABLE IF NOT EXISTS applicant_participants (
    application_id INT NOT NULL PRIMARY KEY,
    beneficiary_id INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_apt_beneficiary (beneficiary_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
