-- Staff time and attendance (legacy/includes/staff-attendance.php). Safe to run again.
-- The page creates the same tables by itself on first use; this file is for running ahead of the deploy.

CREATE TABLE IF NOT EXISTS `att_settings` (
  `setting_key` varchar(40) NOT NULL,
  `setting_value` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `att_log` (
  `log_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `about_user_id` int(11) DEFAULT NULL,
  `action` varchar(60) NOT NULL,
  `old_value` text DEFAULT NULL,
  `new_value` text DEFAULT NULL,
  `reason` varchar(1000) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`log_id`),
  KEY `idx_att_log_about` (`about_user_id`),
  KEY `idx_att_log_action` (`action`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `att_schedules` (
  `schedule_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `workdays` varchar(20) NOT NULL DEFAULT '1,2,3,4,5',
  `start_time` time NOT NULL DEFAULT '08:00:00',
  `end_time` time NOT NULL DEFAULT '17:00:00' COMMENT 'before the start = ends the next day',
  `break_minutes` smallint(6) NOT NULL DEFAULT 60,
  `grace_minutes` smallint(6) NOT NULL DEFAULT 15,
  `min_minutes` smallint(6) NOT NULL DEFAULT 240 COMMENT 'worked time needed for the day to count',
  `is_flexible` tinyint(1) NOT NULL DEFAULT 0,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`schedule_id`),
  UNIQUE KEY `uq_att_schedule_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `att_assignments` (
  `user_id` int(11) NOT NULL,
  `from_date` date NOT NULL,
  `schedule_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`user_id`,`from_date`),
  KEY `fk_att_assign_schedule` (`schedule_id`),
  CONSTRAINT `fk_att_assign_schedule` FOREIGN KEY (`schedule_id`) REFERENCES `att_schedules` (`schedule_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `att_people` (
  `device_user` varchar(64) NOT NULL,
  `seen_name` varchar(200) NOT NULL DEFAULT '',
  `user_id` int(11) DEFAULT NULL,
  `is_ignored` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'visitor or test number',
  `mapped_by` int(11) DEFAULT NULL,
  `mapped_at` datetime DEFAULT NULL,
  PRIMARY KEY (`device_user`),
  KEY `idx_att_people_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `att_imports` (
  `import_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `file_name` varchar(255) NOT NULL,
  `sha256` char(64) NOT NULL,
  `mapping` text NOT NULL,
  `rows_total` int(11) NOT NULL DEFAULT 0,
  `events_new` int(11) NOT NULL DEFAULT 0,
  `events_known` int(11) NOT NULL DEFAULT 0,
  `rows_bad` int(11) NOT NULL DEFAULT 0,
  `first_at` datetime DEFAULT NULL,
  `last_at` datetime DEFAULT NULL,
  `uploaded_by` int(11) NOT NULL,
  `uploaded_at` datetime NOT NULL DEFAULT current_timestamp(),
  `removed_by` int(11) DEFAULT NULL,
  `removed_at` datetime DEFAULT NULL,
  `removed_reason` varchar(500) NOT NULL DEFAULT '',
  PRIMARY KEY (`import_id`),
  KEY `idx_att_import_hash` (`sha256`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `att_raw` (
  `raw_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `import_id` int(10) unsigned NOT NULL,
  `line_no` int(11) NOT NULL,
  `raw_values` text NOT NULL COMMENT 'the mapped columns as they were in the file',
  `state` varchar(10) NOT NULL COMMENT 'ok, known, bad',
  `message` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`raw_id`),
  KEY `idx_att_raw_import` (`import_id`,`state`),
  CONSTRAINT `fk_att_raw_import` FOREIGN KEY (`import_id`) REFERENCES `att_imports` (`import_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `att_events` (
  `event_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `device_user` varchar(64) DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL COMMENT 'only for a correction; device punches go through att_people',
  `event_at` datetime NOT NULL,
  `event_type` varchar(3) NOT NULL DEFAULT '',
  `device` varchar(100) NOT NULL DEFAULT '',
  `event_key` char(64) NOT NULL COMMENT 'the same punch always has the same key',
  `import_id` int(10) unsigned DEFAULT NULL,
  `correction_id` int(10) unsigned DEFAULT NULL,
  `voided_by` int(11) DEFAULT NULL,
  `voided_at` datetime DEFAULT NULL,
  `void_reason` varchar(500) NOT NULL DEFAULT '',
  PRIMARY KEY (`event_id`),
  UNIQUE KEY `uq_att_event` (`event_key`),
  KEY `idx_att_event_device` (`device_user`,`event_at`),
  KEY `idx_att_event_user` (`user_id`,`event_at`),
  KEY `fk_att_event_import` (`import_id`),
  CONSTRAINT `fk_att_event_import` FOREIGN KEY (`import_id`) REFERENCES `att_imports` (`import_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `att_days` (
  `day_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `work_date` date NOT NULL,
  `kind` varchar(40) NOT NULL,
  `reason` varchar(500) NOT NULL,
  `created_by` int(11) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`day_id`),
  UNIQUE KEY `uq_att_day` (`user_id`,`work_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `att_exits` (
  `user_id` int(11) NOT NULL,
  `last_day` date NOT NULL,
  `reason` varchar(500) NOT NULL DEFAULT '',
  `set_by` int(11) NOT NULL,
  `set_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `att_corrections` (
  `correction_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `work_date` date NOT NULL,
  `kind` varchar(20) NOT NULL COMMENT 'in, out, day, remove, other',
  `value` varchar(60) NOT NULL DEFAULT '',
  `event_id` int(10) unsigned DEFAULT NULL,
  `reason` varchar(1000) NOT NULL,
  `status` varchar(12) NOT NULL DEFAULT 'Pending',
  `requested_by` int(11) NOT NULL,
  `requested_at` datetime NOT NULL DEFAULT current_timestamp(),
  `decided_by` int(11) DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `decision_note` varchar(1000) NOT NULL DEFAULT '',
  PRIMARY KEY (`correction_id`),
  KEY `idx_att_correction` (`status`),
  KEY `idx_att_correction_user` (`user_id`,`work_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `att_reports` (
  `report_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `period_type` varchar(5) NOT NULL,
  `period_start` date NOT NULL,
  `period_end` date NOT NULL,
  `version` int(11) NOT NULL,
  `previous_id` int(10) unsigned DEFAULT NULL,
  `policy` text NOT NULL,
  `verified_by` int(11) NOT NULL,
  `verified_at` datetime NOT NULL DEFAULT current_timestamp(),
  `released_by` int(11) DEFAULT NULL,
  `released_at` datetime DEFAULT NULL,
  `note` varchar(1000) NOT NULL DEFAULT '',
  PRIMARY KEY (`report_id`),
  UNIQUE KEY `uq_att_report` (`period_type`,`period_start`,`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `att_report_rows` (
  `report_id` int(10) unsigned NOT NULL,
  `user_id` int(11) NOT NULL,
  `staff_name` varchar(200) NOT NULL,
  `department` varchar(150) NOT NULL DEFAULT '',
  `scheduled` int(11) NOT NULL,
  `eligible` int(11) NOT NULL,
  `credited` int(11) NOT NULL,
  `excused` int(11) NOT NULL,
  `unresolved` int(11) NOT NULL,
  `absent` int(11) NOT NULL,
  `short_days` int(11) NOT NULL,
  `late` int(11) NOT NULL,
  `early` int(11) NOT NULL,
  `missing` int(11) NOT NULL,
  `minutes` int(11) NOT NULL,
  `state` varchar(20) NOT NULL,
  PRIMARY KEY (`report_id`,`user_id`),
  KEY `idx_att_row_user` (`user_id`),
  CONSTRAINT `fk_att_row_report` FOREIGN KEY (`report_id`) REFERENCES `att_reports` (`report_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `att_advisories` (
  `advisory_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `report_id` int(10) unsigned NOT NULL,
  `user_id` int(11) NOT NULL,
  `kind` varchar(12) NOT NULL DEFAULT 'Advice' COMMENT 'Advice, Correction, Withdrawal',
  `previous_id` int(10) unsigned DEFAULT NULL,
  `credited` int(11) NOT NULL,
  `eligible` int(11) NOT NULL,
  `body` text NOT NULL,
  `bell_state` varchar(10) NOT NULL DEFAULT 'Waiting',
  `email_state` varchar(10) NOT NULL DEFAULT 'Waiting',
  `tries` tinyint(4) NOT NULL DEFAULT 0,
  `sent_at` datetime DEFAULT NULL,
  `read_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`advisory_id`),
  UNIQUE KEY `uq_att_advisory` (`report_id`,`user_id`),
  KEY `idx_att_advisory_user` (`user_id`),
  CONSTRAINT `fk_att_advisory_report` FOREIGN KEY (`report_id`) REFERENCES `att_reports` (`report_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO att_schedules (name, is_default) SELECT 'Office hours (proposed)', 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM att_schedules);
