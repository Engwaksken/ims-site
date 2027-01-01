-- Staff refunds (legacy/includes/staff-refunds.php). Run after 2027_01_01_finance_approvals.sql. Safe to run again.
-- The page creates the same tables by itself on first use; this file is for running ahead of the deploy.

CREATE TABLE IF NOT EXISTS `fin_refunds` (
  `refund_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ref_no` varchar(30) DEFAULT NULL,
  `requester_id` int(11) NOT NULL,
  `prepared_by` int(11) DEFAULT NULL COMMENT 'who entered it for the requester',
  `staff_no` varchar(30) NOT NULL DEFAULT '',
  `staff_name` varchar(200) NOT NULL,
  `department` varchar(150) NOT NULL DEFAULT '',
  `purpose` varchar(1000) NOT NULL DEFAULT '',
  `activity` varchar(255) NOT NULL DEFAULT '',
  `entity_type` varchar(10) DEFAULT NULL,
  `entity_id` int(11) DEFAULT NULL,
  `budget_line_id` int(11) DEFAULT NULL,
  `cost_centre` varchar(150) NOT NULL DEFAULT '',
  `currency` varchar(3) NOT NULL DEFAULT 'UGX',
  `total_spent` decimal(15,2) NOT NULL DEFAULT 0.00,
  `amount_requested` decimal(15,2) NOT NULL DEFAULT 0.00,
  `partial_reason` varchar(1000) NOT NULL DEFAULT '',
  `pay_method` varchar(30) NOT NULL DEFAULT '',
  `declared_at` datetime DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'Draft',
  `amount_paid` decimal(15,2) NOT NULL DEFAULT 0.00,
  `submitted_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`refund_id`),
  UNIQUE KEY `uq_fin_refund_ref` (`ref_no`),
  KEY `idx_fin_refund_requester` (`requester_id`,`status`),
  KEY `idx_fin_refund_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fin_refund_items` (
  `item_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `refund_id` int(10) unsigned NOT NULL,
  `line_no` int(11) NOT NULL,
  `description` varchar(500) NOT NULL,
  `category` varchar(60) NOT NULL,
  `supplier` varchar(200) NOT NULL DEFAULT '',
  `expense_date` date DEFAULT NULL,
  `amount` decimal(15,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`item_id`),
  KEY `idx_fin_item_refund` (`refund_id`,`line_no`),
  CONSTRAINT `fk_fin_item_refund` FOREIGN KEY (`refund_id`) REFERENCES `fin_refunds` (`refund_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fin_receipts` (
  `receipt_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `refund_id` int(10) unsigned NOT NULL,
  `file_id` int(10) unsigned NOT NULL,
  `ai_state` varchar(12) NOT NULL DEFAULT 'Waiting' COMMENT 'Waiting, Read, Unreadable, Failed',
  `ai_tries` tinyint(4) NOT NULL DEFAULT 0,
  `ai_next_at` datetime DEFAULT NULL,
  `ai_locked_at` datetime DEFAULT NULL,
  `ai_note` varchar(255) NOT NULL DEFAULT '',
  `ai_data` text DEFAULT NULL COMMENT 'what the AI read, as JSON',
  `merchant` varchar(200) NOT NULL DEFAULT '',
  `receipt_no` varchar(100) NOT NULL DEFAULT '',
  `receipt_date` date DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT '',
  `paid_total` decimal(15,2) DEFAULT NULL,
  `tax` decimal(15,2) DEFAULT NULL,
  `eligible` decimal(15,2) DEFAULT NULL COMMENT 'what counts for this claim, set by the accountant',
  `checked_by` int(11) DEFAULT NULL,
  `checked_at` datetime DEFAULT NULL,
  `not_duplicate` tinyint(1) NOT NULL DEFAULT 0,
  `removed_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`receipt_id`),
  KEY `idx_fin_receipt_refund` (`refund_id`),
  KEY `idx_fin_receipt_queue` (`ai_state`,`ai_next_at`),
  KEY `idx_fin_receipt_no` (`receipt_no`),
  KEY `fk_fin_receipt_file` (`file_id`),
  CONSTRAINT `fk_fin_receipt_file` FOREIGN KEY (`file_id`) REFERENCES `fin_files` (`file_id`),
  CONSTRAINT `fk_fin_receipt_refund` FOREIGN KEY (`refund_id`) REFERENCES `fin_refunds` (`refund_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fin_receipt_items` (
  `receipt_id` int(10) unsigned NOT NULL,
  `item_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`receipt_id`,`item_id`),
  KEY `idx_fin_ri_item` (`item_id`),
  CONSTRAINT `fk_fin_ri_item` FOREIGN KEY (`item_id`) REFERENCES `fin_refund_items` (`item_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_fin_ri_receipt` FOREIGN KEY (`receipt_id`) REFERENCES `fin_receipts` (`receipt_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fin_receipt_checks` (
  `check_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `receipt_id` int(10) unsigned NOT NULL,
  `user_id` int(11) NOT NULL,
  `user_name` varchar(200) NOT NULL,
  `reason` varchar(1000) NOT NULL DEFAULT '',
  `old_values` text DEFAULT NULL,
  `new_values` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`check_id`),
  KEY `idx_fin_check_receipt` (`receipt_id`),
  CONSTRAINT `fk_fin_check_receipt` FOREIGN KEY (`receipt_id`) REFERENCES `fin_receipts` (`receipt_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fin_refund_payments` (
  `payment_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `refund_id` int(10) unsigned NOT NULL,
  `kind` varchar(10) NOT NULL DEFAULT 'payment',
  `amount` decimal(15,2) NOT NULL COMMENT 'negative for a reversal',
  `paid_on` date NOT NULL,
  `method` varchar(30) NOT NULL,
  `reference` varchar(100) NOT NULL,
  `reference_key` varchar(140) NOT NULL,
  `note` varchar(1000) NOT NULL DEFAULT '',
  `proof_file_id` int(10) unsigned DEFAULT NULL,
  `reverses_id` int(10) unsigned DEFAULT NULL,
  `created_by` int(11) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`payment_id`),
  UNIQUE KEY `uq_fin_payment_reference` (`reference_key`),
  UNIQUE KEY `uq_fin_payment_reversal` (`reverses_id`),
  KEY `idx_fin_payment_refund` (`refund_id`),
  CONSTRAINT `fk_fin_payment_refund` FOREIGN KEY (`refund_id`) REFERENCES `fin_refunds` (`refund_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
