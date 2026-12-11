-- Users page (2026-12-11): gender per user. Also added on first use by
-- ims_users_ensure_gender() in legacy/includes/roles.php.
ALTER TABLE users ADD COLUMN gender VARCHAR(20) NULL DEFAULT NULL;
