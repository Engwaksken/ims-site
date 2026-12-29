-- Automatic replies, saved answers, office hours and reminders for enquiries (also created on first use).
CREATE TABLE IF NOT EXISTS enquiry_auto_replies (
    topic VARCHAR(20) NOT NULL PRIMARY KEY,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    body TEXT NOT NULL,
    assign_to VARCHAR(110) NOT NULL DEFAULT '',
    updated_by INT NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS enquiry_settings (
    setting_key VARCHAR(40) NOT NULL PRIMARY KEY,
    setting_value TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS enquiry_answers (
    answer_id INT AUTO_INCREMENT PRIMARY KEY,
    topic VARCHAR(20) NOT NULL DEFAULT '',
    question VARCHAR(200) NOT NULL,
    body TEXT NOT NULL,
    on_form TINYINT(1) NOT NULL DEFAULT 0,
    updated_by INT NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS enquiry_alerts (
    enquiry_id INT NOT NULL,
    kind VARCHAR(10) NOT NULL,
    sent_at DATETIME NOT NULL,
    PRIMARY KEY (enquiry_id, kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
