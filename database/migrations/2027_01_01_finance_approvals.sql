-- Finance approvals: Accountant, Head of Finance, Executive Director (legacy/includes/finance-approvals.php).
-- Safe to run again. Nothing existing is changed or removed.
-- gate_from is the moment this is installed: purchases created after it need authorisation.
-- The page creates the same tables by itself on first use; this file is for running ahead of the deploy.

CREATE TABLE IF NOT EXISTS `fin_settings` (
  `setting_key` varchar(60) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `updated_by` int(11) DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fin_gates` (
  `gate_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `subject_type` varchar(20) NOT NULL,
  `subject_id` int(11) NOT NULL,
  `reference` varchar(40) NOT NULL,
  `title` varchar(255) NOT NULL,
  `requester_id` int(11) NOT NULL,
  `prepared_by` int(11) DEFAULT NULL COMMENT 'who entered it for the requester',
  `currency` varchar(3) NOT NULL DEFAULT 'UGX',
  `amount` decimal(15,2) NOT NULL DEFAULT 0.00,
  `authorized_amount` decimal(15,2) DEFAULT NULL,
  `authorized_by` int(11) DEFAULT NULL,
  `authorized_at` datetime DEFAULT NULL,
  `version` int(11) NOT NULL DEFAULT 1,
  `status` varchar(20) NOT NULL,
  `stage_since` datetime NOT NULL DEFAULT current_timestamp(),
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`gate_id`),
  UNIQUE KEY `uq_fin_gate_subject` (`subject_type`,`subject_id`),
  KEY `idx_fin_gate_status` (`status`,`stage_since`),
  KEY `idx_fin_gate_requester` (`requester_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fin_gate_actions` (
  `action_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `gate_id` int(10) unsigned NOT NULL,
  `version` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `user_name` varchar(200) NOT NULL,
  `acted_as` varchar(40) NOT NULL,
  `action` varchar(40) NOT NULL,
  `from_status` varchar(20) DEFAULT NULL,
  `to_status` varchar(20) NOT NULL,
  `amount` decimal(15,2) DEFAULT NULL,
  `comments` text DEFAULT NULL,
  `snapshot` mediumtext DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`action_id`),
  KEY `idx_fin_gate_action` (`gate_id`,`action_id`),
  CONSTRAINT `fk_fin_action_gate` FOREIGN KEY (`gate_id`) REFERENCES `fin_gates` (`gate_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fin_files` (
  `file_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `kind` varchar(12) NOT NULL,
  `owner_id` int(10) unsigned NOT NULL,
  `original_name` varchar(255) NOT NULL,
  `stored_name` varchar(80) NOT NULL,
  `mime` varchar(60) NOT NULL,
  `size` int(10) unsigned NOT NULL,
  `sha256` char(64) NOT NULL,
  `uploaded_by` int(11) NOT NULL,
  `uploaded_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`file_id`),
  KEY `idx_fin_file_owner` (`kind`,`owner_id`),
  KEY `idx_fin_file_hash` (`sha256`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fin_comments` (
  `comment_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `subject_type` varchar(20) NOT NULL,
  `subject_id` int(11) NOT NULL,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `user_id` int(11) NOT NULL,
  `body` text NOT NULL,
  `mentions` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`comment_id`),
  KEY `idx_fin_comment_subject` (`subject_type`,`subject_id`,`comment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO fin_settings (setting_key, setting_value) VALUES ('gate_from', DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s'));
