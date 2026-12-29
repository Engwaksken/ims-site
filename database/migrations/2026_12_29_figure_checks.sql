-- Second check of fundraising, risk and finance figures (also created on first use).
-- checked_values holds what was last approved: only that counts on the dashboards.
CREATE TABLE IF NOT EXISTS pm_figure_checks (
    kind VARCHAR(10) NOT NULL,
    ref_id INT NOT NULL,
    state VARCHAR(10) NOT NULL DEFAULT 'Waiting',
    removing TINYINT(1) NOT NULL DEFAULT 0,
    version INT NOT NULL DEFAULT 1,
    entered_by INT NULL,
    entered_at DATETIME NULL,
    checked_by INT NULL,
    checked_at DATETIME NULL,
    note VARCHAR(500) NULL,
    checked_values TEXT NULL,
    PRIMARY KEY (kind, ref_id),
    KEY idx_pm_check_state (state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
