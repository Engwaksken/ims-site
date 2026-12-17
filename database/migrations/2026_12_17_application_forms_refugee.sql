-- Refugee and IDP are separate Yes/No questions on application forms.
-- apf_ensure_schema adds this column on first use; run this once only if the
-- web user cannot ALTER tables. Each saved form is then updated the first time
-- it is opened (apf_upgrade_questions), and marked with questions_rev = 1.
ALTER TABLE `application_forms`
    ADD COLUMN `questions_rev` TINYINT NOT NULL DEFAULT 0;
