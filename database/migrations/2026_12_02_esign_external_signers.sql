-- ============================================================================
-- IMS: E-Signatures - signers outside the IMS (by email link)
-- ============================================================================
-- Run AFTER 2026_12_02_esign.sql, ONCE (MySQL has no ADD COLUMN IF NOT EXISTS).
-- legacy/includes/esign.php adds these automatically on first use, so this
-- file is only needed if you prefer to apply schema changes by hand.
--
-- External recipients have user_id = 0 and their name/email here. They sign
-- at /esign-sign?t=<token>; only the SHA-256 of the token is stored.
-- ============================================================================

ALTER TABLE esign_recipients
  ADD COLUMN external_name VARCHAR(150) NULL,
  ADD COLUMN external_email VARCHAR(190) NULL,
  ADD COLUMN token_hash CHAR(64) NULL,
  ADD COLUMN token_expires DATETIME NULL,
  ADD INDEX idx_esign_rec_token (token_hash);

ALTER TABLE esign_events
  ADD COLUMN actor_name VARCHAR(190) NULL;
