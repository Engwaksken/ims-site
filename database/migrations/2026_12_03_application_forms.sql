-- Custom application forms (Google-Forms style), one per opportunity.
-- Builder: /opportunity-form-builder?id=OPPORTUNITY_ID   Public form: /apply-form?opportunity_id=ID
-- legacy/includes/application-forms.php (apf_ensure_schema) creates the same
-- schema on first use; run this once if the web user cannot ALTER tables.

CREATE TABLE IF NOT EXISTS `application_forms` (
    `form_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `opportunity_id` INT NOT NULL,
    `title` VARCHAR(255) NOT NULL DEFAULT '',
    `intro_html` MEDIUMTEXT NULL,
    `confirmation_message` TEXT NULL,
    `questions` LONGTEXT NOT NULL,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `updated_by` INT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`form_id`),
    UNIQUE KEY `uq_application_forms_opportunity` (`opportunity_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The project or programme a call for applications belongs to.
ALTER TABLE `application_opportunities`
    ADD COLUMN `project_id` INT NULL DEFAULT NULL,
    ADD COLUMN `program_id` INT NULL DEFAULT NULL;

-- Responses: which form, and a JSON snapshot of every answer with its question text.
ALTER TABLE `applications`
    ADD COLUMN `form_id` INT UNSIGNED NULL DEFAULT NULL,
    ADD COLUMN `form_answers` LONGTEXT NULL;

-- Form responses can come from people without an account. Keep the column's
-- existing type (check with SHOW COLUMNS FROM applications LIKE 'submitted_by')
-- and only allow NULL, e.g.:
-- ALTER TABLE `applications` MODIFY `submitted_by` INT NULL DEFAULT NULL;
