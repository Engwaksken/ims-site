-- Asset location and yearly asset audits. Also created on first use by
-- legacy/includes/asset-location.php and legacy/includes/asset-audit.php.

ALTER TABLE assets ADD COLUMN IF NOT EXISTS location VARCHAR(150) NULL;

CREATE TABLE IF NOT EXISTS asset_audits (
    audit_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    audit_year SMALLINT NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'Open',
    notes TEXT NULL,
    started_by INT NULL,
    started_at DATETIME NOT NULL,
    completed_by INT NULL,
    completed_at DATETIME NULL,
    UNIQUE KEY uq_asset_audit_year (audit_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per asset: what the register said when it was added, then what was found.
CREATE TABLE IF NOT EXISTS asset_audit_items (
    item_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    audit_id INT NOT NULL,
    asset_id INT NOT NULL,
    asset_code VARCHAR(191) NULL,
    asset_name VARCHAR(255) NULL,
    category_name VARCHAR(191) NULL,
    serial_number VARCHAR(191) NULL,
    location VARCHAR(191) NULL,
    condition_status VARCHAR(50) NULL,
    assigned_to VARCHAR(191) NULL,
    purchase_cost DECIMAL(18,2) NOT NULL DEFAULT 0,
    result VARCHAR(12) NOT NULL DEFAULT 'Not checked',
    found_location VARCHAR(150) NULL,
    found_condition VARCHAR(50) NULL,
    found_serial VARCHAR(100) NULL,
    remarks VARCHAR(500) NULL,
    checked_by INT NULL,
    checked_at DATETIME NULL,
    UNIQUE KEY uq_asset_audit_item (audit_id, asset_id),
    KEY idx_asset_audit_result (audit_id, result)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
