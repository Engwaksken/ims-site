-- ============================================================================
-- IMS: E-Signatures - one-time email code for outside signers
-- ============================================================================
-- Run AFTER 2026_12_02_esign_external_signers.sql, ONCE.
-- legacy/includes/esign.php adds these automatically on first use, so this
-- file is only needed if you prefer to apply schema changes by hand.
--
-- Outside signers confirm a 6-digit code emailed to them before they can
-- open, download, sign or decline. Only an HMAC of the code is stored.
-- ============================================================================

ALTER TABLE esign_recipients
  ADD COLUMN otp_hash CHAR(64) NULL,
  ADD COLUMN otp_expires DATETIME NULL,
  ADD COLUMN otp_attempts TINYINT NOT NULL DEFAULT 0,
  ADD COLUMN otp_sent_at DATETIME NULL,
  ADD COLUMN otp_sends TINYINT NOT NULL DEFAULT 0,
  ADD COLUMN otp_window DATETIME NULL;
