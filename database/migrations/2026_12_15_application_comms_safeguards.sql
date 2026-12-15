-- Application decision communication safeguards (legacy/includes/application-comms.php).
-- Additive and idempotent: safe to rerun. The code also creates these tables lazily
-- (acg_ensure_schema). No existing row is changed: every opportunity starts with NO
-- policy row, which blocks decision communication until an administrator sets one up.
-- Historical outcome emails stay recorded in application_status_emails.

CREATE TABLE IF NOT EXISTS app_comm_policies (
    opportunity_id INT NOT NULL PRIMARY KEY,
    comms_enabled TINYINT(1) NOT NULL DEFAULT 0,
    required_selection_approvals TINYINT UNSIGNED NOT NULL DEFAULT 2,
    required_comms_approvals TINYINT UNSIGNED NOT NULL DEFAULT 1,
    timezone VARCHAR(64) NOT NULL DEFAULT 'Africa/Kampala',
    release_independent TINYINT(1) NOT NULL DEFAULT 1,
    closing_at DATETIME NULL COMMENT 'UTC release cutoff; required for undated/rolling intakes',
    screening_finalized_at DATETIME NULL COMMENT 'UTC',
    screening_finalized_by INT NULL,
    finalized_fingerprint CHAR(40) NULL,
    updated_by INT NULL,
    updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_comm_batches (
    batch_id INT AUTO_INCREMENT PRIMARY KEY,
    opportunity_id INT NOT NULL,
    outcome_status VARCHAR(50) NOT NULL,
    channel VARCHAR(20) NOT NULL DEFAULT 'email',
    subject VARCHAR(255) NOT NULL,
    body TEXT NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'draft',
    revision INT NOT NULL DEFAULT 1,
    content_hash CHAR(64) NOT NULL,
    prepared_by INT NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    return_reason TEXT NULL,
    released_by INT NULL,
    released_at DATETIME NULL,
    released_hash CHAR(64) NULL,
    cancelled_by INT NULL,
    cancelled_at DATETIME NULL,
    KEY idx_acb_opp (opportunity_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_comm_recipients (
    recipient_id INT AUTO_INCREMENT PRIMARY KEY,
    batch_id INT NOT NULL,
    application_id INT NOT NULL,
    email VARCHAR(255) NOT NULL,
    contact_name VARCHAR(255) NULL,
    snapshot_status VARCHAR(50) NOT NULL,
    excluded TINYINT(1) NOT NULL DEFAULT 0,
    delivery_status VARCHAR(20) NOT NULL DEFAULT 'pending',
    attempts INT NOT NULL DEFAULT 0,
    last_error VARCHAR(500) NULL,
    claimed_at DATETIME NULL,
    sent_at DATETIME NULL,
    UNIQUE KEY uq_acr_batch_app (batch_id, application_id),
    KEY idx_acr_app (application_id),
    KEY idx_acr_delivery (batch_id, delivery_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_comm_approvals (
    approval_id INT AUTO_INCREMENT PRIMARY KEY,
    batch_id INT NOT NULL,
    content_hash CHAR(64) NOT NULL,
    kind VARCHAR(20) NOT NULL,
    approver_id INT NOT NULL,
    decision VARCHAR(20) NOT NULL,
    reason TEXT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_aca_once (batch_id, content_hash, approver_id),
    KEY idx_aca_batch (batch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_comm_audit (
    audit_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    opportunity_id INT NULL,
    batch_id INT NULL,
    application_id INT NULL,
    actor_id INT NULL,
    event VARCHAR(60) NOT NULL,
    details TEXT NULL,
    created_at DATETIME NOT NULL,
    KEY idx_acau_opp (opportunity_id, created_at),
    KEY idx_acau_batch (batch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Optional named approvers / release officers per opportunity (kind: selection, communication, release).
CREATE TABLE IF NOT EXISTS app_comm_scope_members (
    opportunity_id INT NOT NULL,
    kind VARCHAR(20) NOT NULL,
    user_id INT NOT NULL,
    added_by INT NULL,
    added_at DATETIME NOT NULL,
    PRIMARY KEY (opportunity_id, kind, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- application_status_emails gains `verified TINYINT(1) NOT NULL DEFAULT 1` the first time the code
-- loads (appstatus_ensure_schema): existing rows stay verified (they record real emails); a ledger
-- created from scratch seeds existing outcomes as verified = 0 (hidden, never auto-sent, staff confirm).
-- To add it now instead (MySQL has no ADD COLUMN IF NOT EXISTS; skip if the column is already there):
-- ALTER TABLE application_status_emails ADD COLUMN verified TINYINT(1) NOT NULL DEFAULT 1;

-- Browser push alerts for staff (includes/web-push.php also creates these on first use).
CREATE TABLE IF NOT EXISTS push_subscriptions (
    subscription_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    endpoint VARCHAR(700) NOT NULL,
    endpoint_hash CHAR(64) NOT NULL,
    user_agent VARCHAR(255) NULL,
    created_at DATETIME NOT NULL,
    last_success_at DATETIME NULL,
    UNIQUE KEY uq_push_endpoint (endpoint_hash),
    KEY idx_push_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS push_queue (
    push_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    title VARCHAR(190) NOT NULL,
    body VARCHAR(500) NOT NULL,
    url VARCHAR(500) NOT NULL,
    created_at DATETIME NOT NULL,
    delivered_at DATETIME NULL,
    KEY idx_pushq_user (user_id, delivered_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The VAPID key pair is generated by the application on first use (never paste one here).
CREATE TABLE IF NOT EXISTS push_vapid (
    id TINYINT NOT NULL PRIMARY KEY,
    public_key VARCHAR(120) NOT NULL,
    private_pem TEXT NOT NULL,
    created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Sidebar entry next to the other application pages.
INSERT INTO menu_items (page, icon, label, category, sort_order, is_active)
SELECT 'application-communications', 'fa-envelope-open-text', 'Application Communications',
       COALESCE((SELECT m.category FROM (SELECT category FROM menu_items WHERE page IN ('application-opportunities', 'application-opportunities.php') LIMIT 1) m), 'Programs'),
       99, 1 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE page IN ('application-communications', 'application-communications.php'));

INSERT IGNORE INTO menu_role_permissions (menu_id, role)
SELECT mi.menu_id, r.role
FROM menu_items mi
CROSS JOIN (SELECT 'Administrator' AS role UNION ALL SELECT 'Programs Lead' UNION ALL SELECT 'MEAL Lead'
            UNION ALL SELECT 'Program Director' UNION ALL SELECT 'Executive Director') r
WHERE mi.page = 'application-communications';
