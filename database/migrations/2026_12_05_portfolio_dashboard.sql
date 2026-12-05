-- Projects & Programs dashboard (legacy/portfolio.php, legacy/includes/portfolio.php).
-- pf_ensure_schema() also creates these on first use. The sidebar entry is added by menu-defaults.php.
CREATE TABLE IF NOT EXISTS portfolio_leads (
    entity_type VARCHAR(10) NOT NULL,
    entity_id INT NOT NULL,
    lead_user_id INT NULL,
    updated_by INT NULL,
    updated_at DATETIME NULL,
    PRIMARY KEY (entity_type, entity_id),
    KEY idx_pf_lead_user (lead_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS portfolio_followups (
    followup_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    entity_type VARCHAR(10) NOT NULL,
    entity_id INT NOT NULL,
    title VARCHAR(255) NOT NULL,
    owner_user_id INT NULL,
    due_date DATE NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'Open',
    created_by INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    done_by INT NULL,
    done_at DATETIME NULL,
    done_note VARCHAR(500) NULL,
    PRIMARY KEY (followup_id),
    KEY idx_pf_fu_entity (entity_type, entity_id, status),
    KEY idx_pf_fu_owner (owner_user_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
