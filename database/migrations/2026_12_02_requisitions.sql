-- Requisitions (legacy/requisitions.php). The page also creates these tables
-- on first use (rqn_ensure_schema in legacy/includes/requisitions.php), and
-- the sidebar entry (General > Requisitions) is added by menu-defaults.php.

CREATE TABLE IF NOT EXISTS requisitions (
    requisition_id INT AUTO_INCREMENT PRIMARY KEY,
    req_no VARCHAR(30) NULL,
    requester_id INT NOT NULL,
    project_code VARCHAR(60) NOT NULL DEFAULT '',
    req_date DATE NOT NULL,
    payment_mode VARCHAR(10) NOT NULL DEFAULT 'Cash',
    cheque_no VARCHAR(60) NOT NULL DEFAULT '',
    currency VARCHAR(3) NOT NULL DEFAULT 'UGX',
    description TEXT NOT NULL,
    total_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'Draft',
    reviewer_id INT NOT NULL DEFAULT 0,
    approver_id INT NOT NULL DEFAULT 0,
    prepared_signature MEDIUMBLOB NULL,
    prepared_signature_mime VARCHAR(40) NULL,
    submitted_at DATETIME NULL,
    reviewed_signature MEDIUMBLOB NULL,
    reviewed_signature_mime VARCHAR(40) NULL,
    reviewed_at DATETIME NULL,
    review_comments TEXT NULL,
    approved_signature MEDIUMBLOB NULL,
    approved_signature_mime VARCHAR(40) NULL,
    approved_at DATETIME NULL,
    approval_comments TEXT NULL,
    return_reason TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_rqn_requester (requester_id),
    KEY idx_rqn_reviewer (reviewer_id, status),
    KEY idx_rqn_approver (approver_id, status),
    KEY idx_rqn_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS requisition_items (
    item_id INT AUTO_INCREMENT PRIMARY KEY,
    requisition_id INT NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    donor_code VARCHAR(60) NOT NULL DEFAULT '',
    cost_centre VARCHAR(60) NOT NULL DEFAULT '',
    gl_code VARCHAR(60) NOT NULL DEFAULT '',
    description VARCHAR(500) NOT NULL DEFAULT '',
    qty DECIMAL(12,2) NOT NULL DEFAULT 0,
    unit_cost DECIMAL(15,2) NOT NULL DEFAULT 0,
    total DECIMAL(15,2) NOT NULL DEFAULT 0,
    KEY idx_rqni_req (requisition_id, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS requisition_events (
    event_id INT AUTO_INCREMENT PRIMARY KEY,
    requisition_id INT NOT NULL,
    user_id INT NOT NULL DEFAULT 0,
    action VARCHAR(40) NOT NULL,
    comments TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_rqne_req (requisition_id, event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
