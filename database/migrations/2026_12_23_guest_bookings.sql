-- Guest space bookings (also created when staff open /guest-bookings, see legacy/includes/guest-bookings.php).

CREATE TABLE IF NOT EXISTS guest_accounts (
    guest_id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(190) NOT NULL,
    full_name VARCHAR(150) NOT NULL,
    phone VARCHAR(40) NOT NULL,
    organisation VARCHAR(150) NULL,
    is_blocked TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    last_login_at DATETIME NULL,
    UNIQUE KEY uq_guest_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS guest_bookings (
    booking_id INT NOT NULL PRIMARY KEY,
    guest_id INT NOT NULL,
    pay_by DATETIME NULL,
    receipt_file VARCHAR(190) NULL,
    receipt_name VARCHAR(190) NULL,
    payment_method VARCHAR(40) NULL,
    payment_reference VARCHAR(150) NULL,
    receipt_at DATETIME NULL,
    receipt_note VARCHAR(500) NULL,
    paid_by INT NULL,
    paid_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    KEY idx_gb_guest (guest_id),
    KEY idx_gb_pay_by (pay_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS guest_booking_settings (
    setting_key VARCHAR(50) NOT NULL PRIMARY KEY,
    setting_value TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A guest's booking has no member. Keep the column's own type if it is not INT
-- (SHOW COLUMNS FROM space_bookings LIKE 'member_id').
ALTER TABLE space_bookings MODIFY member_id INT NULL;
