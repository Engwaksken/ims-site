-- ============================================================================
-- IMS: E-Signatures (/esign)
-- ============================================================================
-- A sender uploads a PDF, chooses people to sign or approve in order and
-- places their fields. Each person is notified in turn; after the last
-- approval the signed PDF (signatures stamped + signing certificate) is
-- returned to the sender. Files live in legacy/uploads/esign/<envelope id>/
-- under random names and are served only by legacy/esign-file.php.
-- legacy/includes/esign.php creates these tables on first use too.
-- Stamping signatures onto the pages needs: composer require setasign/fpdi setasign/fpdf
-- Idempotent: safe to run more than once.
-- ============================================================================

CREATE TABLE IF NOT EXISTS esign_envelopes (
  envelope_id INT AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(200) NOT NULL,
  message TEXT NULL,
  sender_id INT NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'Draft',
  original_name VARCHAR(255) NOT NULL,
  stored_name VARCHAR(100) NOT NULL,
  original_sha256 CHAR(64) NOT NULL,
  file_size INT NOT NULL DEFAULT 0,
  page_count INT NOT NULL DEFAULT 0,
  final_name VARCHAR(100) NULL,
  final_sha256 CHAR(64) NULL,
  certificate_name VARCHAR(100) NULL,
  due_date DATE NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at DATETIME NULL,
  completed_at DATETIME NULL,
  updated_at DATETIME NULL,
  KEY idx_esign_sender (sender_id, status),
  KEY idx_esign_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS esign_recipients (
  recipient_id INT AUTO_INCREMENT PRIMARY KEY,
  envelope_id INT NOT NULL,
  user_id INT NOT NULL,
  sign_order INT NOT NULL,
  role VARCHAR(20) NOT NULL DEFAULT 'Signer',
  status VARCHAR(20) NOT NULL DEFAULT 'Waiting',
  signature MEDIUMBLOB NULL,
  signature_mime VARCHAR(40) NULL,
  signed_at DATETIME NULL,
  comments TEXT NULL,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  notified_at DATETIME NULL,
  reminded_at DATETIME NULL,
  KEY idx_esign_rec_env (envelope_id, sign_order),
  KEY idx_esign_rec_user (user_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS esign_fields (
  field_id INT AUTO_INCREMENT PRIMARY KEY,
  envelope_id INT NOT NULL,
  recipient_id INT NOT NULL,
  page INT NOT NULL,
  kind VARCHAR(12) NOT NULL DEFAULT 'signature',
  pos_x DECIMAL(7,5) NOT NULL,
  pos_y DECIMAL(7,5) NOT NULL,
  width DECIMAL(7,5) NOT NULL,
  height DECIMAL(7,5) NOT NULL,
  KEY idx_esign_fields_env (envelope_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS esign_events (
  event_id INT AUTO_INCREMENT PRIMARY KEY,
  envelope_id INT NOT NULL,
  user_id INT NULL,
  event VARCHAR(40) NOT NULL,
  detail VARCHAR(500) NULL,
  ip_address VARCHAR(45) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_esign_events_env (envelope_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
