-- Bank and mobile money details people pay to (also created when staff open /payment-details).
CREATE TABLE IF NOT EXISTS payment_details (
    detail_key VARCHAR(40) NOT NULL PRIMARY KEY,
    detail_value VARCHAR(500) NOT NULL,
    updated_by INT NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
