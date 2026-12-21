-- Fingerprint sign-in on computers (passkeys: Windows Hello, Touch ID). See legacy/includes/passkeys.php,
-- which also creates this table on first use. Only public keys are stored.

CREATE TABLE IF NOT EXISTS web_passkeys (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    credential_id VARCHAR(255) NOT NULL,
    user_handle CHAR(32) NOT NULL,
    public_key TEXT NOT NULL,
    alg INT NOT NULL,
    sign_count INT UNSIGNED NOT NULL DEFAULT 0,
    password_tag CHAR(64) NOT NULL,
    device_name VARCHAR(100) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME NULL,
    revoked_at DATETIME NULL,
    UNIQUE KEY uq_web_passkey_cred (credential_id),
    KEY idx_web_passkey_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
