-- Budget vs actual (/budget-vs-actual): budget codes, revisions, recorded expenses,
-- and the budget line or concept note a purchase request is charged to.
-- legacy/includes/budget-lines.php makes the same changes on first use.
ALTER TABLE project_program_budget_lines
    ADD COLUMN budget_code VARCHAR(40) NULL AFTER entity_id,
    ADD UNIQUE KEY uq_budget_code (budget_code);

ALTER TABLE procurement_requests
    ADD COLUMN budget_line_id BIGINT UNSIGNED NULL,
    ADD COLUMN concept_request_id BIGINT UNSIGNED NULL;

CREATE TABLE IF NOT EXISTS budget_categories (
    letter CHAR(1) NOT NULL PRIMARY KEY,
    category_name VARCHAR(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO budget_categories (letter, category_name) VALUES ('A', 'Personnel'), ('C', 'Event Costs');

CREATE TABLE IF NOT EXISTS budget_line_revisions (
    revision_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    budget_line_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(15,2) NOT NULL,
    revised_on DATE NOT NULL,
    reason VARCHAR(500) NOT NULL,
    other_line_id BIGINT UNSIGNED NULL,
    created_by INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_revision_line (budget_line_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS budget_line_expenses (
    expense_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    budget_line_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(15,2) NOT NULL,
    posted_on DATE NOT NULL,
    description VARCHAR(500) NOT NULL,
    reference VARCHAR(100) NULL,
    commitment VARCHAR(60) NULL,
    created_by INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_expense_line (budget_line_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS budget_commitment_closures (
    kind VARCHAR(10) NOT NULL,
    ref_id BIGINT UNSIGNED NOT NULL,
    closed_on DATE NOT NULL,
    closed_by INT NOT NULL,
    PRIMARY KEY (kind, ref_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
