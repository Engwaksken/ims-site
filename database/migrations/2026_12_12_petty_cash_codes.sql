-- Project/program codes for the Petty Cash request form dropdown. The page also
-- creates this table on first use (rqn_ensure_schema in legacy/includes/requisitions.php).

CREATE TABLE IF NOT EXISTS petty_cash_codes (
    code_id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(60) NOT NULL,
    name VARCHAR(190) NOT NULL DEFAULT '',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pcc_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
