-- Questions sent on /enquiry and the replies staff send from /enquiries (also created on first use).
CREATE TABLE IF NOT EXISTS enquiries (
    enquiry_id INT AUTO_INCREMENT PRIMARY KEY,
    topic VARCHAR(20) NOT NULL,
    full_name VARCHAR(150) NOT NULL,
    email VARCHAR(190) NOT NULL,
    phone VARCHAR(40) NOT NULL,
    organisation VARCHAR(150) NULL,
    message TEXT NOT NULL,
    preferred_date DATE NULL,
    heard_from VARCHAR(150) NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'New',
    assigned_to INT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    KEY idx_enq_status (status, created_at),
    KEY idx_enq_assigned (assigned_to)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS enquiry_messages (
    message_id INT AUTO_INCREMENT PRIMARY KEY,
    enquiry_id INT NOT NULL,
    kind VARCHAR(10) NOT NULL,
    body TEXT NOT NULL,
    emailed TINYINT(1) NOT NULL DEFAULT 0,
    user_id INT NULL,
    created_at DATETIME NOT NULL,
    KEY idx_enqm_enquiry (enquiry_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
