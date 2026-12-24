-- QuickBooks Online: lists read from QuickBooks, what IMS items are matched to,
-- and which vouchers were sent. Also created on first use by
-- legacy/includes/quickbooks.php. realm_id = the QuickBooks company, so a
-- practice company and the real one never mix.

CREATE TABLE IF NOT EXISTS qbo_refs (
    realm_id VARCHAR(30) NOT NULL,
    kind VARCHAR(10) NOT NULL COMMENT 'account, class, customer, vendor',
    qbo_id VARCHAR(30) NOT NULL,
    name VARCHAR(500) NOT NULL,
    detail VARCHAR(100) NULL COMMENT 'account type, or the vendor currency',
    PRIMARY KEY (realm_id, kind, qbo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS qbo_matches (
    realm_id VARCHAR(30) NOT NULL,
    kind VARCHAR(10) NOT NULL COMMENT 'category, line, other, entity, vendor',
    local_key VARCHAR(150) NOT NULL,
    qbo_id VARCHAR(30) NOT NULL,
    updated_by INT NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (realm_id, kind, local_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS qbo_vouchers (
    realm_id VARCHAR(30) NOT NULL,
    voucher_id INT NOT NULL,
    status VARCHAR(10) NOT NULL COMMENT 'Sent, Failed, Unsure (no answer from QuickBooks)',
    qbo_id VARCHAR(30) NULL,
    request_id VARCHAR(50) NOT NULL,
    content_hash CHAR(40) NOT NULL COMMENT 'voucher as it was sent',
    error VARCHAR(500) NULL,
    sent_by INT NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (realm_id, voucher_id),
    KEY idx_qbo_voucher (voucher_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
