<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| E-Signatures (Adobe Acrobat Sign style)
|--------------------------------------------------------------------------
| Used by legacy/esign.php (pages + POST actions) and legacy/esign-file.php
| (serves documents).
|
| Flow
|   Draft        sender uploads a PDF, picks people in signing order
|                (Signer or Approver) and places Signature / Name / Date
|                fields for each of them on the pages.
|   In Progress  only the current person is "Pending"; everyone after them
|                is "Waiting". When they sign, the next person is notified
|                (in-app + email), up to the last approval.
|   Completed    after the last person: signatures are stamped onto the PDF
|                (when setasign/fpdi + setasign/fpdf are installed) and a
|                signing certificate (audit trail) is appended; the result is
|                returned to the sender (notification + email attachment) and
|                copied to every signer.
|   Declined     anyone may decline with a reason: it returns to the sender,
|                who can correct it and send it again (signatures cleared).
|   Cancelled    the sender withdrew it.
|
| The original upload is never modified; its SHA-256 is recorded and shown
| on the certificate. Signatures are copied into esign_recipients so a later
| profile change never alters a signed document.
*/

require_once __DIR__ . '/voucher-approval.php';   // pva_profile_signature, pva_read_signature_input, pva_data_uri, pva_user_email

const ESG_STATUSES = ['Draft', 'In Progress', 'Completed', 'Declined', 'Cancelled'];
const ESG_ROLES = ['Signer', 'Approver'];
const ESG_FIELD_KINDS = ['signature', 'name', 'date'];
const ESG_MAX_BYTES = 26214400;      // 25 MB, further clipped by php.ini
const ESG_MAX_RECIPIENTS = 20;
const ESG_MAX_FIELDS = 200;
const ESG_REMIND_GAP = 3600;         // seconds between reminders
const ESG_NO_RECIPIENT_ROLES = ['Applicant'];
const ESG_TOKEN_DAYS = 30;          // personal links for external signers
const ESG_OTP_TTL = 600;            // email code valid for 10 minutes
const ESG_OTP_ATTEMPTS = 5;         // wrong guesses before a new code is needed
const ESG_OTP_RESEND_GAP = 60;      // seconds between code emails
const ESG_OTP_MAX_SENDS = 5;        // code emails per hour
const ESG_OTP_SESSION_TTL = 43200;  // a verified browser stays verified 12 hours

if (!function_exists('esg_h')) {
    function esg_h(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

/* -------------------------------------------------------------------------
 | Schema
 * ---------------------------------------------------------------------- */

if (!function_exists('esg_ensure_schema')) {
    /** Creates the tables if database/migrations/2026_12_02_esign.sql has not been run. */
    function esg_ensure_schema(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }

        $tables = [
            "CREATE TABLE IF NOT EXISTS esign_envelopes (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS esign_recipients (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS esign_fields (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS esign_events (
                event_id INT AUTO_INCREMENT PRIMARY KEY,
                envelope_id INT NOT NULL,
                user_id INT NULL,
                event VARCHAR(40) NOT NULL,
                detail VARCHAR(500) NULL,
                ip_address VARCHAR(45) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_esign_events_env (envelope_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];

        try {
            foreach ($tables as $sql) {
                if (!$conn->query($sql)) {
                    error_log('[esign] schema: ' . $conn->error);
                    return $ready = false;
                }
            }

            // External signers (2026-12-02b): added to tables created before them.
            $columns = [
                'esign_recipients' => [
                    'external_name' => 'VARCHAR(150) NULL',
                    'external_email' => 'VARCHAR(190) NULL',
                    'token_hash' => 'CHAR(64) NULL',
                    'token_expires' => 'DATETIME NULL',
                    // One-time email code for outside signers (2026-12-02c).
                    'otp_hash' => 'CHAR(64) NULL',
                    'otp_expires' => 'DATETIME NULL',
                    'otp_attempts' => 'TINYINT NOT NULL DEFAULT 0',
                    'otp_sent_at' => 'DATETIME NULL',
                    'otp_sends' => 'TINYINT NOT NULL DEFAULT 0',
                    'otp_window' => 'DATETIME NULL',
                ],
                'esign_events' => [
                    'actor_name' => 'VARCHAR(190) NULL',
                ],
            ];
            foreach ($columns as $table => $wanted) {
                $existing = [];
                $result = $conn->query('SHOW COLUMNS FROM ' . $table);
                while ($result && ($row = $result->fetch_assoc())) {
                    $existing[strtolower((string)$row['Field'])] = true;
                }
                foreach ($wanted as $name => $definition) {
                    if (!isset($existing[$name]) && !$conn->query("ALTER TABLE $table ADD COLUMN `$name` $definition")) {
                        error_log('[esign] could not add ' . $table . '.' . $name . ': ' . $conn->error);
                        return $ready = false;
                    }
                }
            }
            $index = $conn->query("SHOW INDEX FROM esign_recipients WHERE Key_name = 'idx_esign_rec_token'");
            if ($index && $index->num_rows === 0) {
                $conn->query('ALTER TABLE esign_recipients ADD INDEX idx_esign_rec_token (token_hash)');
            }
            return $ready = true;
        } catch (Throwable $e) {
            error_log('[esign] schema check failed: ' . $e->getMessage());
            return $ready = false;
        }
    }
}

/* -------------------------------------------------------------------------
 | Small helpers
 * ---------------------------------------------------------------------- */

if (!function_exists('esg_dir')) {
    function esg_dir(int $envelopeId): string
    {
        return dirname(__DIR__) . '/uploads/esign/' . $envelopeId;
    }
}

if (!function_exists('esg_waiting_for')) {
    /**
     * Documents whose turn is with this user right now (dashboard + list).
     * Each row: envelope_id, title, original_name, due_date, role, sender_name,
     * waiting_since, total, signed. Most urgent first (overdue, due soonest,
     * then oldest). Returns [] when the e-sign tables don't exist yet.
     */
    function esg_waiting_for(mysqli $conn, int $userId, int $limit = 6): array
    {
        if ($userId <= 0) {
            return [];
        }
        $exists = $conn->query("SHOW TABLES LIKE 'esign_recipients'");
        if (!$exists || $exists->num_rows === 0) {
            return [];
        }
        $limit = max(1, min(50, $limit));
        $stmt = $conn->prepare(
            "SELECT e.envelope_id, e.title, e.original_name, e.due_date, r.role,
                    COALESCE(s.full_name, 'Someone') AS sender_name,
                    COALESCE(r.notified_at, e.sent_at) AS waiting_since,
                    (SELECT COUNT(*) FROM esign_recipients x WHERE x.envelope_id = e.envelope_id) AS total,
                    (SELECT COUNT(*) FROM esign_recipients x WHERE x.envelope_id = e.envelope_id AND x.status = 'Signed') AS signed
               FROM esign_recipients r
               JOIN esign_envelopes e ON e.envelope_id = r.envelope_id
               LEFT JOIN users s ON s.user_id = e.sender_id
              WHERE r.user_id = ? AND r.status = 'Pending' AND e.status = 'In Progress'
              ORDER BY (e.due_date IS NULL), e.due_date, waiting_since
              LIMIT " . $limit
        );
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    /** Number of documents waiting for this user's signature. */
    function esg_waiting_count(mysqli $conn, int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $exists = $conn->query("SHOW TABLES LIKE 'esign_recipients'");
        if (!$exists || $exists->num_rows === 0) {
            return 0;
        }
        $stmt = $conn->prepare(
            "SELECT COUNT(*) FROM esign_recipients r JOIN esign_envelopes e ON e.envelope_id = r.envelope_id
              WHERE r.user_id = ? AND r.status = 'Pending' AND e.status = 'In Progress'"
        );
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $count = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
        $stmt->close();
        return $count;
    }
}

if (!function_exists('esg_ref')) {
    function esg_ref(int $envelopeId): string
    {
        return 'ES-' . str_pad((string)$envelopeId, 5, '0', STR_PAD_LEFT);
    }
}

if (!function_exists('esg_clean')) {
    function esg_clean(mixed $value, int $max): string
    {
        $value = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$value) ?? '');
        return mb_substr($value, 0, $max, 'UTF-8');
    }
}

if (!function_exists('esg_ip')) {
    function esg_ip(): string
    {
        return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    }
}

if (!function_exists('esg_can_send')) {
    /** Who may upload documents and send them for signature. */
    function esg_can_send(): bool
    {
        return function_exists('ims_allowed')
            && ims_allowed('esign.send', defined('IMS_STAFF_ROLES') ? IMS_STAFF_ROLES : ['Administrator'], 'Send documents for e-signature');
    }
}

if (!function_exists('esg_can_view_all')) {
    function esg_can_view_all(): bool
    {
        return function_exists('ims_allowed')
            && ims_allowed('esign.view_all', ['Administrator'], 'View every e-signature document (audit)');
    }
}

if (!function_exists('esg_ini_bytes')) {
    function esg_ini_bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        $number = (int)$value;
        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1073741824,
            'm' => $number * 1048576,
            'k' => $number * 1024,
            default => $number,
        };
    }
}

if (!function_exists('esg_max_upload')) {
    function esg_max_upload(): int
    {
        $limit = ESG_MAX_BYTES;
        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            $ini = esg_ini_bytes((string)ini_get($key));
            if ($ini > 0) {
                $limit = min($limit, $ini);
            }
        }
        return $limit;
    }
}

if (!function_exists('esg_log')) {
    /** $actorName names an external signer (no user account). */
    function esg_log(mysqli $conn, int $envelopeId, ?int $userId, string $event, string $detail = '', string $actorName = ''): void
    {
        $stmt = $conn->prepare('INSERT INTO esign_events (envelope_id, user_id, event, detail, ip_address, actor_name) VALUES (?, ?, ?, ?, ?, ?)');
        if (!$stmt) {
            return;
        }
        $detail = mb_substr($detail, 0, 500, 'UTF-8');
        $actorName = $actorName !== '' ? mb_substr($actorName, 0, 190, 'UTF-8') : null;
        $ip = esg_ip();
        $stmt->bind_param('iissss', $envelopeId, $userId, $event, $detail, $ip, $actorName);
        $stmt->execute();
        $stmt->close();
    }
}

if (!function_exists('esg_people')) {
    /**
     * Everyone who can be asked to sign: active users (staff first), so hub
     * members and partners with a login can sign too.
     *
     * @return list<array{user_id:int,full_name:string,role:string,department:string,email:string}>
     */
    /**
     * 'staff' for team roles, 'member' for members, partners and other
     * external accounts: the two lists on the "who signs" picker.
     */
    function esg_person_group(string $role): string
    {
        $external = defined('IMS_EXTERNAL_ROLES') ? IMS_EXTERNAL_ROLES : ['Member', 'Donor/Partner', 'Applicant'];
        if (in_array($role, $external, true) || in_array(strtolower($role), ['member', 'job_seeker'], true)) {
            return 'member';
        }
        return 'staff';
    }

    function esg_people(mysqli $conn): array
    {
        $staff = defined('IMS_STAFF_ROLES') ? IMS_STAFF_ROLES : ['Administrator'];
        $staffMarks = implode(',', array_fill(0, count($staff), '?'));
        $skipMarks = implode(',', array_fill(0, count(ESG_NO_RECIPIENT_ROLES), '?'));
        $stmt = $conn->prepare(
            "SELECT u.user_id, u.full_name, u.role, u.email, COALESCE(d.department_name, '') AS department
             FROM users u
             LEFT JOIN employee_directory ed ON ed.user_id = u.user_id
             LEFT JOIN departments d ON d.department_id = ed.department_id
             WHERE u.is_active = 1 AND u.role NOT IN ($skipMarks)
             ORDER BY u.role IN ($staffMarks) DESC, u.full_name"
        );
        if (!$stmt) {
            return [];
        }
        $params = array_merge(ESG_NO_RECIPIENT_ROLES, $staff);
        $stmt->bind_param(str_repeat('s', count($params)), ...$params);
        $stmt->execute();
        $rows = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $rows[] = [
                'user_id' => (int)$row['user_id'],
                'full_name' => (string)$row['full_name'],
                'role' => (string)$row['role'],
                'department' => (string)$row['department'],
                'email' => (string)$row['email'],
                'group' => esg_person_group((string)$row['role']),
            ];
        }
        $stmt->close();
        return $rows;
    }
}

/* -------------------------------------------------------------------------
 | Reading
 * ---------------------------------------------------------------------- */

if (!function_exists('esg_find')) {
    /** Envelope with sender name, or null. */
    function esg_find(mysqli $conn, int $envelopeId): ?array
    {
        $stmt = $conn->prepare(
            'SELECT e.*, u.full_name AS sender_name, u.email AS sender_email
             FROM esign_envelopes e
             LEFT JOIN users u ON u.user_id = e.sender_id
             WHERE e.envelope_id = ? LIMIT 1'
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('i', $envelopeId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }
}

if (!function_exists('esg_recipients')) {
    /** Recipients in signing order (signature bytes included). */
    function esg_recipients(mysqli $conn, int $envelopeId): array
    {
        $stmt = $conn->prepare(
            "SELECT r.*, COALESCE(u.full_name, r.external_name, '') AS full_name,
                    COALESCE(u.email, r.external_email, '') AS email, u.role AS user_role,
                    (r.user_id = 0) AS is_external
             FROM esign_recipients r
             LEFT JOIN users u ON u.user_id = r.user_id AND r.user_id > 0
             WHERE r.envelope_id = ?
             ORDER BY r.sign_order, r.recipient_id"
        );
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $envelopeId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }
}

if (!function_exists('esg_fields')) {
    function esg_fields(mysqli $conn, int $envelopeId): array
    {
        $stmt = $conn->prepare('SELECT * FROM esign_fields WHERE envelope_id = ? ORDER BY page, pos_y, pos_x');
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $envelopeId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }
}

if (!function_exists('esg_events')) {
    function esg_events(mysqli $conn, int $envelopeId): array
    {
        $stmt = $conn->prepare(
            'SELECT ev.*, COALESCE(u.full_name, ev.actor_name) AS full_name
             FROM esign_events ev
             LEFT JOIN users u ON u.user_id = ev.user_id
             WHERE ev.envelope_id = ?
             ORDER BY ev.created_at, ev.event_id'
        );
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $envelopeId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }
}

if (!function_exists('esg_current')) {
    /** The recipient whose turn it is, or null. */
    function esg_current(array $recipients): ?array
    {
        foreach ($recipients as $r) {
            if ($r['status'] === 'Pending') {
                return $r;
            }
        }
        return null;
    }
}

if (!function_exists('esg_can_view')) {
    /**
     * The sender, anyone whose turn has come (or who already acted), every
     * recipient once the document is completed, or esign.view_all.
     */
    function esg_can_view(array $envelope, array $recipients, int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        if ((int)$envelope['sender_id'] === $userId) {
            return true;
        }
        foreach ($recipients as $r) {
            if ((int)$r['user_id'] === $userId
                && ($r['status'] !== 'Waiting' || $envelope['status'] === 'Completed')
                && $envelope['status'] !== 'Draft') {
                return true;
            }
        }
        return esg_can_view_all();
    }
}

/* -------------------------------------------------------------------------
 | Notifications
 * ---------------------------------------------------------------------- */

if (!function_exists('esg_base_url')) {
    function esg_base_url(): string
    {
        $base = defined('APP_URL') ? (string)APP_URL : '';
        if ($base === '') {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? '')) ?? '';
            $base = $host !== '' ? $scheme . '://' . $host : '';
        }
        return rtrim($base, '/');
    }
}

if (!function_exists('esg_link')) {
    function esg_link(int $envelopeId, string $extra = ''): string
    {
        $base = esg_base_url();
        return $base !== '' ? $base . '/esign?id=' . $envelopeId . $extra : '';
    }
}

/* -------------------------------------------------------------------------
 | External signers: personal links
 * ---------------------------------------------------------------------- */

if (!function_exists('esg_issue_token')) {
    /**
     * New personal link for an external recipient. Only the SHA-256 of the
     * token is stored; issuing a new one invalidates the previous link.
     */
    function esg_issue_token(mysqli $conn, int $recipientId): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $hash = hash('sha256', $token);
        $expires = date('Y-m-d H:i:s', time() + ESG_TOKEN_DAYS * 86400);
        $stmt = $conn->prepare('UPDATE esign_recipients SET token_hash = ?, token_expires = ?, otp_hash = NULL, otp_expires = NULL, otp_attempts = 0 WHERE recipient_id = ?');
        if (!$stmt) {
            return '';
        }
        $stmt->bind_param('ssi', $hash, $expires, $recipientId);
        $stmt->execute();
        $stmt->close();
        return $token;
    }
}

if (!function_exists('esg_sign_url')) {
    function esg_sign_url(string $token): string
    {
        $base = esg_base_url();
        return ($base !== '' && $token !== '') ? $base . '/esign-sign?t=' . rawurlencode($token) : '';
    }
}

if (!function_exists('esg_by_token')) {
    /**
     * Resolves a personal link to [envelope, recipients, recipient], or null
     * when the token is malformed, unknown or expired.
     *
     * @return array{envelope:array,recipients:array,recipient:array}|null
     */
    function esg_by_token(mysqli $conn, string $token): ?array
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{40,60}\z/', $token)) {
            return null;
        }
        $hash = hash('sha256', $token);
        $stmt = $conn->prepare('SELECT recipient_id, envelope_id, token_hash, token_expires FROM esign_recipients WHERE token_hash = ? AND user_id = 0 LIMIT 1');
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('s', $hash);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row || !hash_equals((string)$row['token_hash'], $hash)
            || (int)strtotime((string)$row['token_expires']) < time()) {
            return null;
        }
        $envelope = esg_find($conn, (int)$row['envelope_id']);
        if (!$envelope || in_array($envelope['status'], ['Draft', 'Cancelled'], true)) {
            return null;
        }
        $recipients = esg_recipients($conn, (int)$row['envelope_id']);
        foreach ($recipients as $r) {
            if ((int)$r['recipient_id'] === (int)$row['recipient_id']) {
                return ['envelope' => $envelope, 'recipients' => $recipients, 'recipient' => $r];
            }
        }
        return null;
    }
}

/* -------------------------------------------------------------------------
 | Notifications
 * ---------------------------------------------------------------------- */

/* -------------------------------------------------------------------------
 | External signers: one-time email code
 |--------------------------------------------------------------------------
 | Before an outside signer can open the document (view, download, sign or
 | decline) they confirm a 6-digit code emailed to their address, so a
 | forwarded link alone is not enough. The code is stored only as a keyed
 | hash, expires after 10 minutes and allows 5 guesses; emails are limited
 | to one a minute and 5 an hour. A verified browser session stays verified
 | for 12 hours, for that link only (a new link needs a new code).
 * ---------------------------------------------------------------------- */

if (!function_exists('esg_otp_hash')) {
    function esg_otp_hash(array $recipient, string $code): string
    {
        return hash_hmac('sha256', (int)$recipient['recipient_id'] . '|' . $code, (string)$recipient['token_hash']);
    }
}

if (!function_exists('esg_mask_email')) {
    /** jane.doe@example.com -> ja******@example.com */
    function esg_mask_email(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $keep = mb_substr($local, 0, min(2, max(1, mb_strlen($local) - 1)));
        return $keep . str_repeat('*', max(3, mb_strlen($local) - mb_strlen($keep))) . ($domain !== '' ? '@' . $domain : '');
    }
}

if (!function_exists('esg_otp_verified')) {
    /** Has this browser confirmed the code for this recipient's current link? */
    function esg_otp_verified(array $recipient): bool
    {
        $entry = $_SESSION['esign_otp'][(int)$recipient['recipient_id']] ?? null;
        return is_array($entry)
            && hash_equals((string)($entry['token'] ?? ''), (string)$recipient['token_hash'])
            && (int)($entry['at'] ?? 0) > time() - ESG_OTP_SESSION_TTL;
    }
}

if (!function_exists('esg_otp_send')) {
    /** Emails a fresh 6-digit code to the outside signer. */
    function esg_otp_send(mysqli $conn, array $envelope, array $recipient): array
    {
        $rid = (int)$recipient['recipient_id'];
        $now = time();
        $sentAt = (int)strtotime((string)($recipient['otp_sent_at'] ?? ''));
        if ($sentAt > 0 && $now - $sentAt < ESG_OTP_RESEND_GAP) {
            return ['ok' => false, 'message' => 'A code was sent less than a minute ago. Check your inbox (and spam folder), or try again shortly.'];
        }
        $window = (int)strtotime((string)($recipient['otp_window'] ?? ''));
        $sends = ($window > 0 && $now - $window < 3600) ? (int)$recipient['otp_sends'] : 0;
        if ($sends >= ESG_OTP_MAX_SENDS) {
            return ['ok' => false, 'message' => 'Too many codes were requested. Please wait an hour and try again.'];
        }

        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $hash = esg_otp_hash($recipient, $code);
        $expires = date('Y-m-d H:i:s', $now + ESG_OTP_TTL);
        $windowStart = $sends === 0 ? date('Y-m-d H:i:s', $now) : date('Y-m-d H:i:s', $window);
        $sends++;
        $stmt = $conn->prepare('UPDATE esign_recipients SET otp_hash = ?, otp_expires = ?, otp_attempts = 0, otp_sent_at = NOW(), otp_sends = ?, otp_window = ? WHERE recipient_id = ?');
        if (!$stmt) {
            return ['ok' => false, 'message' => 'The code could not be created. Please try again.'];
        }
        $stmt->bind_param('ssisi', $hash, $expires, $sends, $windowStart, $rid);
        $stmt->execute();
        $stmt->close();

        $minutes = (int)(ESG_OTP_TTL / 60);
        esg_mail((string)$recipient['email'],
            'Your signing code: ' . $code,
            'Dear ' . $recipient['full_name'] . ",\n\nYour code to open \"" . $envelope['title'] . '" (' . esg_ref((int)$envelope['envelope_id']) . ') is:'
            . "\n\n" . $code . "\n\nIt expires in " . $minutes . ' minutes. If you did not ask for it, you can ignore this email; nobody can sign without it.',
            '', '');
        esg_log($conn, (int)$envelope['envelope_id'], null, 'Code sent', 'One-time code emailed to ' . $recipient['email'], (string)$recipient['full_name']);
        return ['ok' => true, 'message' => 'We emailed a 6-digit code to ' . esg_mask_email((string)$recipient['email']) . '. It expires in ' . $minutes . ' minutes.'];
    }
}

if (!function_exists('esg_otp_verify')) {
    /** Checks a code; on success marks this browser session as verified. */
    function esg_otp_verify(mysqli $conn, array $envelope, array $recipient, string $code): array
    {
        $rid = (int)$recipient['recipient_id'];
        $code = preg_replace('/\D+/', '', $code) ?? '';
        if (empty($recipient['otp_hash']) || (int)strtotime((string)$recipient['otp_expires']) < time()) {
            return ['ok' => false, 'message' => 'That code has expired. Ask for a new one.'];
        }
        if ((int)$recipient['otp_attempts'] >= ESG_OTP_ATTEMPTS) {
            return ['ok' => false, 'message' => 'Too many wrong attempts. Ask for a new code.'];
        }
        if (strlen($code) !== 6 || !hash_equals((string)$recipient['otp_hash'], esg_otp_hash($recipient, $code))) {
            $conn->query('UPDATE esign_recipients SET otp_attempts = otp_attempts + 1 WHERE recipient_id = ' . $rid);
            $left = ESG_OTP_ATTEMPTS - (int)$recipient['otp_attempts'] - 1;
            if ($left <= 0) {
                esg_log($conn, (int)$envelope['envelope_id'], null, 'Code locked', 'Too many wrong codes for ' . $recipient['email'], (string)$recipient['full_name']);
            }
            return ['ok' => false, 'message' => $left > 0 ? 'That code is not correct. ' . $left . ' attempt(s) left.' : 'Too many wrong attempts. Ask for a new code.'];
        }

        $conn->query('UPDATE esign_recipients SET otp_hash = NULL, otp_expires = NULL, otp_attempts = 0 WHERE recipient_id = ' . $rid);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['esign_otp'][$rid] = ['token' => (string)$recipient['token_hash'], 'at' => time()];
        esg_log($conn, (int)$envelope['envelope_id'], null, 'Email verified', 'One-time code confirmed for ' . $recipient['email'], (string)$recipient['full_name']);
        return ['ok' => true, 'message' => 'Thank you, your email address is confirmed.'];
    }
}

if (!function_exists('esg_mail')) {
    /**
     * One email with a button. Failure is logged, never fatal.
     *
     * @param list<string> $attachments absolute file paths
     */
    function esg_mail(string $email, string $title, string $message, string $button, string $link, array $attachments = []): void
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        if (!function_exists('sendEmail') && is_file(__DIR__ . '/mail-function.php')) {
            require_once __DIR__ . '/mail-function.php';
        }
        if (!function_exists('sendEmail')) {
            return;
        }
        $body = '<h3>' . esg_h($title) . '</h3><p>' . nl2br(esg_h($message)) . '</p>'
            . ($link !== '' ? '<p><a href="' . esg_h($link) . '" class="btn">' . esg_h($button) . '</a></p>' : '');
        if (function_exists('email_wrapper')) {
            $body = email_wrapper($body);
        }
        try {
            $result = sendEmail($email, $title, $body, $message . ($link !== '' ? "\n\n" . $link : ''), [], [], array_values(array_filter($attachments, 'is_file')));
            if ($result !== true) {
                error_log('[esign] email failed: ' . (is_string($result) ? $result : 'unknown'));
            }
        } catch (Throwable $e) {
            error_log('[esign] email failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('esg_notify')) {
    /**
     * In-app notification plus email to a user account.
     *
     * @param list<string> $attachments absolute file paths
     */
    function esg_notify(mysqli $conn, int $userId, string $title, string $message, string $type, int $envelopeId, string $button, array $attachments = [], string $linkExtra = ''): void
    {
        if ($userId <= 0) {
            return;
        }
        if (function_exists('notify_user')) {
            notify_user($userId, $title, $message, $type, $envelopeId, 'esign');
        }
        $email = function_exists('pva_user_email') ? pva_user_email($conn, $userId) : '';
        if ($email !== '') {
            esg_mail($email, $title, $message, $button, esg_link($envelopeId, $linkExtra), $attachments);
        }
    }
}

if (!function_exists('esg_notify_recipient')) {
    /**
     * Notify a recipient: user accounts get an in-app notification + email
     * linking to /esign; external signers get an email with a fresh personal
     * link (when $withLink) to /esign-sign.
     *
     * @param list<string> $attachments
     */
    function esg_notify_recipient(mysqli $conn, array $envelope, array $recipient, string $title, string $message, string $type, string $button, array $attachments = [], bool $withLink = true): void
    {
        if ((int)$recipient['user_id'] > 0) {
            esg_notify($conn, (int)$recipient['user_id'], $title, $message, $type, (int)$envelope['envelope_id'], $button, $attachments);
            return;
        }
        $link = $withLink ? esg_sign_url(esg_issue_token($conn, (int)$recipient['recipient_id'])) : '';
        $note = $link !== '' ? "\n\nThis link is personal to you; please do not forward it. When you open it we will email you a one-time code to confirm it's you. The link expires in " . ESG_TOKEN_DAYS . ' days.' : '';
        esg_mail((string)$recipient['email'], $title, 'Dear ' . $recipient['full_name'] . ",\n\n" . $message . $note, $button, $link, $attachments);
    }
}

if (!function_exists('esg_notify_turn')) {
    /** Tell a recipient it is their turn to sign / approve. */
    function esg_notify_turn(mysqli $conn, array $envelope, array $recipient, bool $reminder = false): void
    {
        $verb = $recipient['role'] === 'Approver' ? 'approve' : 'sign';
        $title = ($reminder ? 'Reminder: ' : '') . 'Please ' . $verb . ': ' . $envelope['title'];
        $message = ($envelope['sender_name'] ?? 'A colleague') . ' sent you "' . $envelope['title'] . '" (' . esg_ref((int)$envelope['envelope_id']) . ') to ' . $verb . '.'
            . (trim((string)$envelope['message']) !== '' ? "\n\nMessage: " . trim((string)$envelope['message']) : '')
            . (!empty($envelope['due_date']) ? "\n\nPlease complete by " . date('j M Y', (int)strtotime((string)$envelope['due_date'])) . '.' : '');
        esg_notify_recipient($conn, $envelope, $recipient, $title, $message, 'warning', 'Review and ' . $verb);

        $stmt = $conn->prepare('UPDATE esign_recipients SET ' . ($reminder ? 'reminded_at' : 'notified_at') . ' = NOW() WHERE recipient_id = ?');
        if ($stmt) {
            $rid = (int)$recipient['recipient_id'];
            $stmt->bind_param('i', $rid);
            $stmt->execute();
            $stmt->close();
        }
    }
}

/* -------------------------------------------------------------------------
 | Draft: create / update / fields
 * ---------------------------------------------------------------------- */

if (!function_exists('esg_read_recipients')) {
    /**
     * Ordered recipients from the form. Parallel arrays per row:
     * recipient_user[] (user id, or "ext" for someone outside the IMS),
     * recipient_name[] + recipient_email[] (external rows), recipient_role[].
     * An external email that belongs to an active user becomes that user.
     *
     * @return array{list:list<array{user_id:int,role:string,name:string,email:string,key:string}>,error:string}
     */
    function esg_read_recipients(mysqli $conn, array $post): array
    {
        $users = array_values((array)($post['recipient_user'] ?? []));
        $names = array_values((array)($post['recipient_name'] ?? []));
        $emails = array_values((array)($post['recipient_email'] ?? []));
        $roles = array_values((array)($post['recipient_role'] ?? []));
        $valid = [];
        $byEmail = [];
        foreach (esg_people($conn) as $person) {
            $valid[$person['user_id']] = true;
            if ($person['email'] !== '') {
                $byEmail[strtolower($person['email'])] = $person['user_id'];
            }
        }

        $list = [];
        $seen = [];
        foreach ($users as $i => $raw) {
            $raw = (string)$raw;
            $role = in_array((string)($roles[$i] ?? ''), ESG_ROLES, true) ? (string)$roles[$i] : 'Signer';
            $name = '';
            $email = '';

            if ($raw === 'ext') {
                $name = esg_clean($names[$i] ?? '', 150);
                $email = strtolower(esg_clean($emails[$i] ?? '', 190));
                if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    return ['list' => [], 'error' => 'Give each outside signer a name and a valid email address.'];
                }
                $userId = $byEmail[$email] ?? 0;
                if ($userId > 0) {
                    $name = $email = '';   // has an IMS account: sign there
                }
            } else {
                $userId = (int)$raw;
                if ($userId <= 0) {
                    continue;
                }
                if (!isset($valid[$userId])) {
                    return ['list' => [], 'error' => 'One of the selected people is not an active user.'];
                }
            }

            $key = $userId > 0 ? 'u:' . $userId : 'e:' . $email;
            if (isset($seen[$key])) {
                return ['list' => [], 'error' => 'Each person can appear only once in the signing order.'];
            }
            $seen[$key] = true;
            $list[] = ['user_id' => $userId, 'role' => $role, 'name' => $name, 'email' => $email, 'key' => $key];
        }

        if (!$list) {
            return ['list' => [], 'error' => 'Add at least one person to sign or approve.'];
        }
        if (count($list) > ESG_MAX_RECIPIENTS) {
            return ['list' => [], 'error' => 'At most ' . ESG_MAX_RECIPIENTS . ' people can sign one document.'];
        }
        return ['list' => $list, 'error' => ''];
    }
}

if (!function_exists('esg_store_upload')) {
    /**
     * Validates and stores an uploaded PDF in the envelope folder.
     *
     * @return array{ok:bool,error:string,stored:string,name:string,sha:string,size:int}
     */
    function esg_store_upload(?array $upload, int $envelopeId): array
    {
        $fail = static fn(string $m): array => ['ok' => false, 'error' => $m, 'stored' => '', 'name' => '', 'sha' => '', 'size' => 0];

        if (!is_array($upload) || (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return $fail('Choose the PDF document to be signed.');
        }
        $error = (int)$upload['error'];
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return $fail('The document is larger than the server allows (' . round(esg_max_upload() / 1048576, 1) . ' MB).');
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string)$upload['tmp_name'])) {
            return $fail('The upload failed. Please try again.');
        }
        $size = (int)filesize((string)$upload['tmp_name']);
        if ($size <= 0 || $size > ESG_MAX_BYTES) {
            return $fail('The document must be a PDF of at most ' . (ESG_MAX_BYTES / 1048576) . ' MB.');
        }
        $handle = fopen((string)$upload['tmp_name'], 'rb');
        $head = $handle ? (string)fread($handle, 1024) : '';
        if ($handle) {
            fclose($handle);
        }
        if (!str_contains($head, '%PDF-')) {
            return $fail('Only PDF documents can be sent for signature. Save Word/Excel files as PDF first.');
        }

        $dir = esg_dir($envelopeId);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return $fail('Could not create the storage folder for the document.');
        }
        $stored = 'original-' . bin2hex(random_bytes(12)) . '.pdf';
        if (!move_uploaded_file((string)$upload['tmp_name'], $dir . '/' . $stored)) {
            return $fail('Could not save the uploaded document.');
        }

        $name = esg_clean(basename(str_replace('\\', '/', (string)($upload['name'] ?? 'document.pdf'))), 200);
        if (!preg_match('/\.pdf$/i', $name)) {
            $name .= '.pdf';
        }

        return ['ok' => true, 'error' => '', 'stored' => $stored, 'name' => $name, 'sha' => (string)hash_file('sha256', $dir . '/' . $stored), 'size' => $size];
    }
}

if (!function_exists('esg_save_draft')) {
    /**
     * Create (envelope_id 0) or update a draft: title, message, due date,
     * recipients, and optionally a new PDF. Fields of removed recipients are
     * dropped; replacing the PDF drops every field.
     *
     * @return array{ok:bool,message:string,id:int}
     */
    function esg_save_draft(mysqli $conn, int $userId, int $envelopeId, array $post, ?array $upload): array
    {
        if (!esg_can_send()) {
            return ['ok' => false, 'message' => 'You do not have permission to send documents for signature.', 'id' => 0];
        }

        $title = esg_clean($post['title'] ?? '', 200);
        $message = esg_clean($post['message'] ?? '', 2000);
        $due = (string)($post['due_date'] ?? '');
        $due = preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) && strtotime($due) ? $due : null;
        $pages = max(0, min(5000, (int)($post['page_count'] ?? 0)));

        if ($title === '') {
            return ['ok' => false, 'message' => 'Give the document a title.', 'id' => $envelopeId];
        }
        $recipients = esg_read_recipients($conn, $post);
        if ($recipients['error'] !== '') {
            return ['ok' => false, 'message' => $recipients['error'], 'id' => $envelopeId];
        }

        $hasUpload = is_array($upload) && (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        $existing = null;
        if ($envelopeId > 0) {
            $existing = esg_find($conn, $envelopeId);
            if (!$existing || (int)$existing['sender_id'] !== $userId) {
                return ['ok' => false, 'message' => 'Document not found.', 'id' => 0];
            }
            if ($existing['status'] !== 'Draft') {
                return ['ok' => false, 'message' => 'Only drafts can be edited.', 'id' => $envelopeId];
            }
        } elseif (!$hasUpload) {
            return ['ok' => false, 'message' => 'Choose the PDF document to be signed.', 'id' => 0];
        }

        $conn->begin_transaction();
        try {
            if ($envelopeId === 0) {
                $stmt = $conn->prepare(
                    "INSERT INTO esign_envelopes (title, message, sender_id, status, original_name, stored_name, original_sha256, due_date, page_count)
                     VALUES (?, ?, ?, 'Draft', '', '', '', ?, ?)"
                );
                $stmt->bind_param('ssisi', $title, $message, $userId, $due, $pages);
                $stmt->execute();
                $envelopeId = (int)$stmt->insert_id;
                $stmt->close();
            } else {
                $stmt = $conn->prepare('UPDATE esign_envelopes SET title = ?, message = ?, due_date = ?, updated_at = NOW() WHERE envelope_id = ?');
                $stmt->bind_param('sssi', $title, $message, $due, $envelopeId);
                $stmt->execute();
                $stmt->close();
            }

            $oldFile = null;
            if ($hasUpload) {
                $file = esg_store_upload($upload, $envelopeId);
                if (!$file['ok']) {
                    throw new RuntimeException($file['error']);
                }
                $stmt = $conn->prepare('UPDATE esign_envelopes SET original_name = ?, stored_name = ?, original_sha256 = ?, file_size = ?, page_count = ? WHERE envelope_id = ?');
                $stmt->bind_param('sssiii', $file['name'], $file['stored'], $file['sha'], $file['size'], $pages, $envelopeId);
                $stmt->execute();
                $stmt->close();
                $conn->query('DELETE FROM esign_fields WHERE envelope_id = ' . $envelopeId);
                $oldFile = $existing['stored_name'] ?? null;
            }

            // Recipients: keep rows (and their fields) for people still listed.
            $current = [];
            foreach (esg_recipients($conn, $envelopeId) as $r) {
                $key = (int)$r['user_id'] > 0 ? 'u:' . (int)$r['user_id'] : 'e:' . strtolower((string)$r['external_email']);
                $current[$key] = (int)$r['recipient_id'];
            }
            $keep = [];
            $update = $conn->prepare("UPDATE esign_recipients SET sign_order = ?, role = ?, external_name = ?, status = 'Waiting' WHERE recipient_id = ?");
            $insert = $conn->prepare("INSERT INTO esign_recipients (envelope_id, user_id, sign_order, role, external_name, external_email, status) VALUES (?, ?, ?, ?, ?, ?, 'Waiting')");
            foreach ($recipients['list'] as $i => $r) {
                $order = $i + 1;
                $extName = $r['user_id'] > 0 ? null : $r['name'];
                $extEmail = $r['user_id'] > 0 ? null : $r['email'];
                if (isset($current[$r['key']])) {
                    $rid = $current[$r['key']];
                    $update->bind_param('issi', $order, $r['role'], $extName, $rid);
                    $update->execute();
                    $keep[$rid] = true;
                } else {
                    $insert->bind_param('iiisss', $envelopeId, $r['user_id'], $order, $r['role'], $extName, $extEmail);
                    $insert->execute();
                }
            }
            $update->close();
            $insert->close();
            foreach ($current as $rid) {
                if (!isset($keep[$rid])) {
                    $conn->query('DELETE FROM esign_fields WHERE recipient_id = ' . (int)$rid);
                    $conn->query('DELETE FROM esign_recipients WHERE recipient_id = ' . (int)$rid);
                }
            }

            esg_log($conn, $envelopeId, $userId, $existing ? 'Draft updated' : 'Created', $hasUpload ? 'Document: ' . ($file['name'] ?? '') : '');
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            if (isset($file['stored']) && $file['stored'] !== '') {
                @unlink(esg_dir($envelopeId) . '/' . $file['stored']);
            }
            $msg = $e instanceof RuntimeException ? $e->getMessage() : 'The document could not be saved.';
            if (!($e instanceof RuntimeException)) {
                error_log('[esign] save draft: ' . $e->getMessage());
            }
            return ['ok' => false, 'message' => $msg, 'id' => $existing ? $envelopeId : 0];
        }

        if (!empty($oldFile)) {
            @unlink(esg_dir($envelopeId) . '/' . basename((string)$oldFile));
        }

        return ['ok' => true, 'message' => 'Saved. Now place the signature fields, then send.', 'id' => $envelopeId];
    }
}

if (!function_exists('esg_parse_fields')) {
    /**
     * Validates the fields JSON from the placement editor.
     * [{recipient_id, page, kind, x, y, w, h}] with x/y/w/h as page fractions.
     *
     * @param array<int,true> $recipientIds
     * @return list<array{recipient_id:int,page:int,kind:string,x:float,y:float,w:float,h:float}>|null
     */
    function esg_parse_fields(string $json, array $recipientIds, int $pageCount): ?array
    {
        $data = json_decode($json, true);
        if (!is_array($data) || count($data) > ESG_MAX_FIELDS) {
            return null;
        }
        $fields = [];
        foreach ($data as $f) {
            if (!is_array($f)) {
                return null;
            }
            $rid = (int)($f['recipient_id'] ?? 0);
            $page = (int)($f['page'] ?? 0);
            $kind = (string)($f['kind'] ?? '');
            $w = round((float)($f['w'] ?? 0), 5);
            $h = round((float)($f['h'] ?? 0), 5);
            $x = round((float)($f['x'] ?? -1), 5);
            $y = round((float)($f['y'] ?? -1), 5);
            if (!isset($recipientIds[$rid]) || !in_array($kind, ESG_FIELD_KINDS, true) || $page < 1
                || ($pageCount > 0 && $page > $pageCount)
                || $w < 0.01 || $h < 0.005 || $w > 1 || $h > 1
                || $x < 0 || $y < 0 || $x + $w > 1.0001 || $y + $h > 1.0001) {
                return null;
            }
            $fields[] = ['recipient_id' => $rid, 'page' => $page, 'kind' => $kind, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h];
        }
        return $fields;
    }
}

if (!function_exists('esg_save_fields')) {
    /** @return array{ok:bool,message:string,id:int} */
    function esg_save_fields(mysqli $conn, int $userId, int $envelopeId, string $json): array
    {
        $envelope = esg_find($conn, $envelopeId);
        if (!$envelope || (int)$envelope['sender_id'] !== $userId) {
            return ['ok' => false, 'message' => 'Document not found.', 'id' => 0];
        }
        if ($envelope['status'] !== 'Draft') {
            return ['ok' => false, 'message' => 'Fields can only be changed while the document is a draft.', 'id' => $envelopeId];
        }
        $ids = [];
        foreach (esg_recipients($conn, $envelopeId) as $r) {
            $ids[(int)$r['recipient_id']] = true;
        }
        $fields = esg_parse_fields($json, $ids, (int)$envelope['page_count']);
        if ($fields === null) {
            return ['ok' => false, 'message' => 'The field layout could not be read. Reload the page and try again.', 'id' => $envelopeId];
        }

        $conn->begin_transaction();
        try {
            $conn->query('DELETE FROM esign_fields WHERE envelope_id = ' . $envelopeId);
            $stmt = $conn->prepare('INSERT INTO esign_fields (envelope_id, recipient_id, page, kind, pos_x, pos_y, width, height) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($fields as $f) {
                $stmt->bind_param('iiisdddd', $envelopeId, $f['recipient_id'], $f['page'], $f['kind'], $f['x'], $f['y'], $f['w'], $f['h']);
                $stmt->execute();
            }
            $stmt->close();
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('[esign] save fields: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'The fields could not be saved.', 'id' => $envelopeId];
        }
        return ['ok' => true, 'message' => count($fields) . ' field(s) saved.', 'id' => $envelopeId];
    }
}

/* -------------------------------------------------------------------------
 | Workflow
 * ---------------------------------------------------------------------- */

if (!function_exists('esg_send')) {
    /** Draft -> In Progress; the first person in the order is notified. */
    function esg_send(mysqli $conn, int $userId, int $envelopeId): array
    {
        $envelope = esg_find($conn, $envelopeId);
        if (!$envelope || (int)$envelope['sender_id'] !== $userId) {
            return ['ok' => false, 'message' => 'Document not found.', 'id' => 0];
        }
        if ($envelope['status'] !== 'Draft') {
            return ['ok' => false, 'message' => 'This document has already been sent.', 'id' => $envelopeId];
        }
        if ((string)$envelope['stored_name'] === '' || !is_file(esg_dir($envelopeId) . '/' . $envelope['stored_name'])) {
            return ['ok' => false, 'message' => 'The document file is missing. Upload it again.', 'id' => $envelopeId];
        }
        $recipients = esg_recipients($conn, $envelopeId);
        if (!$recipients) {
            return ['ok' => false, 'message' => 'Add at least one person to sign.', 'id' => $envelopeId];
        }

        $first = $recipients[0];
        $conn->begin_transaction();
        try {
            $conn->query("UPDATE esign_recipients SET status = 'Waiting', signature = NULL, signature_mime = NULL, signed_at = NULL, comments = NULL, ip_address = NULL, user_agent = NULL, notified_at = NULL, reminded_at = NULL, token_hash = NULL, token_expires = NULL WHERE envelope_id = " . $envelopeId);
            $conn->query("UPDATE esign_recipients SET status = 'Pending' WHERE recipient_id = " . (int)$first['recipient_id']);
            $conn->query("UPDATE esign_envelopes SET status = 'In Progress', sent_at = NOW(), completed_at = NULL, updated_at = NOW() WHERE envelope_id = " . $envelopeId);
            $names = implode(', then ', array_map(static fn($r) => (string)$r['full_name'] . ((int)$r['user_id'] === 0 ? ' <' . $r['email'] . '>' : '') . ' (' . $r['role'] . ')', $recipients));
            esg_log($conn, $envelopeId, $userId, 'Sent', 'Signing order: ' . $names);
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('[esign] send: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'The document could not be sent.', 'id' => $envelopeId];
        }

        $envelope['status'] = 'In Progress';
        esg_notify_turn($conn, $envelope, $first);
        if (function_exists('log_action')) {
            log_action($userId, 'Send for e-signature', 'esign_envelopes', $envelopeId, (string)$envelope['title']);
        }
        return ['ok' => true, 'message' => 'Sent. ' . $first['full_name'] . ' has been notified to ' . ($first['role'] === 'Approver' ? 'approve' : 'sign') . ' first.', 'id' => $envelopeId];
    }
}

if (!function_exists('esg_read_signature')) {
    /**
     * Signature from the signing form: drawn / uploaded, or (for users with
     * an account) their profile signature.
     *
     * @return array{data:string,mime:string}|string the image, or an error message
     */
    function esg_read_signature(mysqli $conn, int $userId): array|string
    {
        if (empty($_POST['consent'])) {
            return 'Tick the box to agree to sign electronically.';
        }
        try {
            $signature = pva_read_signature_input('signature_data', 'signature_file');
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
        if ($signature === null && $userId > 0 && !empty($_POST['use_profile_signature'])) {
            $signature = pva_profile_signature($conn, $userId);
        }
        return $signature ?? 'Add your signature (draw or upload' . ($userId > 0 ? ', or use your profile signature' : '') . ') before signing.';
    }
}

if (!function_exists('esg_record_signature')) {
    /**
     * $current signs; moves the document on to the next person, or completes
     * it and returns it to the sender. Used for account holders and for
     * external signers (actorUserId null).
     *
     * @param array{data:string,mime:string} $signature
     */
    function esg_record_signature(mysqli $conn, array $envelope, array $recipients, array $current, ?int $actorUserId, array $signature, string $comments): array
    {
        $envelopeId = (int)$envelope['envelope_id'];
        $comments = esg_clean($comments, 1000);
        $agent = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $ip = esg_ip();
        $rid = (int)$current['recipient_id'];
        $external = (int)$current['user_id'] === 0;
        $next = null;
        foreach ($recipients as $r) {
            if ((int)$r['sign_order'] > (int)$current['sign_order'] && $r['status'] === 'Waiting') {
                $next = $r;
                break;
            }
        }

        $conn->begin_transaction();
        try {
            // Guard against a double submit: only a Pending row can be signed.
            $stmt = $conn->prepare("UPDATE esign_recipients SET status = 'Signed', signature = ?, signature_mime = ?, signed_at = NOW(), comments = ?, ip_address = ?, user_agent = ? WHERE recipient_id = ? AND status = 'Pending'");
            $null = null;
            $stmt->bind_param('bssssi', $null, $signature['mime'], $comments, $ip, $agent, $rid);
            $stmt->send_long_data(0, $signature['data']);
            $stmt->execute();
            $changed = $stmt->affected_rows;
            $stmt->close();
            if ($changed !== 1) {
                throw new RuntimeException('This document was already signed.');
            }
            if ($next) {
                $conn->query("UPDATE esign_recipients SET status = 'Pending' WHERE recipient_id = " . (int)$next['recipient_id']);
            }
            $conn->query('UPDATE esign_envelopes SET updated_at = NOW() WHERE envelope_id = ' . $envelopeId);
            $detail = trim(($external ? 'Via personal email link sent to ' . $current['email'] . '. ' : '') . ($comments !== '' ? 'Comment: ' . $comments : ''));
            esg_log($conn, $envelopeId, $actorUserId, $current['role'] === 'Approver' ? 'Approved' : 'Signed', $detail, $external ? (string)$current['full_name'] : '');
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            if (!($e instanceof RuntimeException)) {
                error_log('[esign] sign: ' . $e->getMessage());
            }
            return ['ok' => false, 'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Your signature could not be saved.', 'id' => $envelopeId];
        }

        if ($actorUserId && function_exists('log_action')) {
            log_action($actorUserId, 'E-signed document', 'esign_envelopes', $envelopeId, (string)$envelope['title']);
        }

        $verbPast = $current['role'] === 'Approver' ? 'approved' : 'signed';
        if ($next) {
            esg_notify_turn($conn, $envelope, $next);
            if ((int)$envelope['sender_id'] !== (int)$actorUserId && function_exists('notify_user')) {
                notify_user((int)$envelope['sender_id'], ucfirst($verbPast) . ': ' . $envelope['title'],
                    $current['full_name'] . ' ' . $verbPast . ' "' . $envelope['title'] . '". It has moved on to ' . $next['full_name'] . '.',
                    'info', $envelopeId, 'esign');
            }
            return ['ok' => true, 'message' => 'Thank you, you have ' . $verbPast . ' the document. ' . $next['full_name'] . ' has been notified.', 'id' => $envelopeId];
        }

        esg_complete($conn, $envelopeId);
        return ['ok' => true, 'message' => 'Thank you, you were the last to ' . ($current['role'] === 'Approver' ? 'approve' : 'sign') . '. The completed document has been returned to ' . $envelope['sender_name'] . '.', 'id' => $envelopeId];
    }
}

if (!function_exists('esg_sign')) {
    /** Signed-in user signs (or approves) when it is their turn. */
    function esg_sign(mysqli $conn, int $userId, int $envelopeId, string $comments): array
    {
        $envelope = esg_find($conn, $envelopeId);
        if (!$envelope) {
            return ['ok' => false, 'message' => 'Document not found.', 'id' => 0];
        }
        $recipients = esg_recipients($conn, $envelopeId);
        $current = esg_current($recipients);
        if ($envelope['status'] !== 'In Progress' || !$current || (int)$current['user_id'] !== $userId) {
            return ['ok' => false, 'message' => 'It is not your turn to sign this document.', 'id' => $envelopeId];
        }
        $signature = esg_read_signature($conn, $userId);
        if (is_string($signature)) {
            return ['ok' => false, 'message' => $signature, 'id' => $envelopeId];
        }
        return esg_record_signature($conn, $envelope, $recipients, $current, $userId, $signature, $comments);
    }
}

if (!function_exists('esg_complete')) {
    /** Everyone signed: build the final PDF, mark Completed, return it to the sender. */
    function esg_complete(mysqli $conn, int $envelopeId): void
    {
        $build = esg_build_final($conn, $envelopeId);

        $stmt = $conn->prepare("UPDATE esign_envelopes SET status = 'Completed', completed_at = NOW(), updated_at = NOW(), final_name = ?, final_sha256 = ?, certificate_name = ? WHERE envelope_id = ?");
        if ($stmt) {
            $final = $build['final'] !== '' ? $build['final'] : null;
            $sha = $build['final'] !== '' ? (string)hash_file('sha256', esg_dir($envelopeId) . '/' . $build['final']) : null;
            $cert = $build['certificate'] !== '' ? $build['certificate'] : null;
            $stmt->bind_param('sssi', $final, $sha, $cert, $envelopeId);
            $stmt->execute();
            $stmt->close();
        }
        esg_log($conn, $envelopeId, null, 'Completed', $build['note']);

        $envelope = esg_find($conn, $envelopeId);
        if (!$envelope) {
            return;
        }
        $dir = esg_dir($envelopeId);
        $files = $build['final'] !== ''
            ? [$dir . '/' . $build['final']]
            : array_filter([$dir . '/' . $envelope['stored_name'], $build['certificate'] !== '' ? $dir . '/' . $build['certificate'] : '']);

        // Mail attachments are named after the stored file; copy them to readable names.
        $attachments = [];
        $tmp = sys_get_temp_dir() . '/esign-' . $envelopeId . '-' . bin2hex(random_bytes(4));
        if (@mkdir($tmp, 0700)) {
            $base = preg_replace('/[^A-Za-z0-9._ -]+/', '_', preg_replace('/\.pdf$/i', '', (string)$envelope['original_name'])) ?: 'document';
            foreach ($files as $path) {
                $label = str_contains(basename($path), 'certificate') ? $base . ' - signing certificate.pdf'
                    : (str_contains(basename($path), 'final') ? $base . ' - signed.pdf' : $base . '.pdf');
                if (is_file($path) && @copy($path, $tmp . '/' . $label)) {
                    $attachments[] = $tmp . '/' . $label;
                }
            }
        }

        $total = 0;
        foreach ($attachments as $a) {
            $total += (int)filesize($a);
        }
        if ($total > 15 * 1048576) {
            $attachments = [];   // too big for most mail servers: link only
        }

        $title = 'Completed: ' . $envelope['title'];
        esg_notify($conn, (int)$envelope['sender_id'], $title,
            'Everyone has signed "' . $envelope['title'] . '" (' . esg_ref($envelopeId) . '). The completed document has been returned to you'
            . ($attachments ? ' and is attached.' : '; download it from E-Signatures.'),
            'success', $envelopeId, 'Download the signed document', $attachments);

        foreach (esg_recipients($conn, $envelopeId) as $r) {
            if ((int)$r['user_id'] === (int)$envelope['sender_id']) {
                continue;
            }
            // External signers get a fresh link to download the signed copy.
            esg_notify_recipient($conn, $envelope, $r, $title,
                '"' . $envelope['title'] . '" has been signed by everyone. A copy is ' . ($attachments ? 'attached for your records.' : 'available to download.'),
                'success', (int)$r['user_id'] > 0 ? 'Open the signed document' : 'Download the signed document', $attachments);
        }

        foreach ($attachments as $a) {
            @unlink($a);
        }
        if (is_dir($tmp)) {
            @rmdir($tmp);
        }
    }
}

if (!function_exists('esg_record_decline')) {
    /** $current declines: the document returns to the sender with the reason. */
    function esg_record_decline(mysqli $conn, array $envelope, array $current, ?int $actorUserId, string $reason): array
    {
        $envelopeId = (int)$envelope['envelope_id'];
        $reason = esg_clean($reason, 1000);
        if ($reason === '') {
            return ['ok' => false, 'message' => 'Give a reason so the sender knows what to correct.', 'id' => $envelopeId];
        }
        $external = (int)$current['user_id'] === 0;

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("UPDATE esign_recipients SET status = 'Declined', comments = ?, signed_at = NOW(), ip_address = ? WHERE recipient_id = ? AND status = 'Pending'");
            $ip = esg_ip();
            $rid = (int)$current['recipient_id'];
            $stmt->bind_param('ssi', $reason, $ip, $rid);
            $stmt->execute();
            $changed = $stmt->affected_rows;
            $stmt->close();
            if ($changed !== 1) {
                throw new RuntimeException('This document is no longer waiting for you.');
            }
            $conn->query("UPDATE esign_envelopes SET status = 'Declined', updated_at = NOW() WHERE envelope_id = " . $envelopeId);
            esg_log($conn, $envelopeId, $actorUserId, 'Declined', 'Reason: ' . $reason, $external ? (string)$current['full_name'] : '');
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            if (!($e instanceof RuntimeException)) {
                error_log('[esign] decline: ' . $e->getMessage());
            }
            return ['ok' => false, 'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Could not record your decision.', 'id' => $envelopeId];
        }

        esg_notify($conn, (int)$envelope['sender_id'], 'Returned to you: ' . $envelope['title'],
            $current['full_name'] . ($external ? ' (' . $current['email'] . ')' : '') . ' declined to ' . ($current['role'] === 'Approver' ? 'approve' : 'sign') . ' "' . $envelope['title'] . '" and returned it to you.' . "\n\nReason: " . $reason
            . "\n\nYou can correct the document and send it again.",
            'danger', $envelopeId, 'Review and resend');
        return ['ok' => true, 'message' => 'The document was returned to ' . $envelope['sender_name'] . ' with your reason.', 'id' => $envelopeId];
    }
}

if (!function_exists('esg_decline')) {
    /** Signed-in user declines when it is their turn. */
    function esg_decline(mysqli $conn, int $userId, int $envelopeId, string $reason): array
    {
        $envelope = esg_find($conn, $envelopeId);
        if (!$envelope) {
            return ['ok' => false, 'message' => 'Document not found.', 'id' => 0];
        }
        $current = esg_current(esg_recipients($conn, $envelopeId));
        if ($envelope['status'] !== 'In Progress' || !$current || (int)$current['user_id'] !== $userId) {
            return ['ok' => false, 'message' => 'It is not your turn on this document.', 'id' => $envelopeId];
        }
        return esg_record_decline($conn, $envelope, $current, $userId, $reason);
    }
}

if (!function_exists('esg_sender_action')) {
    /**
     * Sender actions: remind (current signer), cancel (withdraw), revise
     * (Declined/Cancelled -> Draft, signatures cleared), delete (Draft or
     * Cancelled; removes files).
     */
    function esg_sender_action(mysqli $conn, int $userId, int $envelopeId, string $action): array
    {
        $envelope = esg_find($conn, $envelopeId);
        if (!$envelope || (int)$envelope['sender_id'] !== $userId) {
            return ['ok' => false, 'message' => 'Document not found.', 'id' => 0];
        }
        $recipients = esg_recipients($conn, $envelopeId);
        $current = esg_current($recipients);

        switch ($action) {
            case 'remind':
                if ($envelope['status'] !== 'In Progress' || !$current) {
                    return ['ok' => false, 'message' => 'There is nobody to remind.', 'id' => $envelopeId];
                }
                $last = max((int)strtotime((string)($current['reminded_at'] ?? '')), (int)strtotime((string)($current['notified_at'] ?? '')));
                if ($last > 0 && time() - $last < ESG_REMIND_GAP) {
                    return ['ok' => false, 'message' => $current['full_name'] . ' was notified less than an hour ago.', 'id' => $envelopeId];
                }
                esg_notify_turn($conn, $envelope, $current, true);
                esg_log($conn, $envelopeId, $userId, 'Reminder sent', 'To ' . $current['full_name'] . ((int)$current['user_id'] === 0 ? ' (new personal link emailed)' : ''));
                return ['ok' => true, 'message' => 'Reminder sent to ' . $current['full_name'] . '.', 'id' => $envelopeId];

            case 'cancel':
                if (!in_array($envelope['status'], ['In Progress', 'Declined'], true)) {
                    return ['ok' => false, 'message' => 'Only documents out for signature can be cancelled.', 'id' => $envelopeId];
                }
                $conn->query("UPDATE esign_envelopes SET status = 'Cancelled', updated_at = NOW() WHERE envelope_id = " . $envelopeId);
                $conn->query("UPDATE esign_recipients SET status = 'Waiting' WHERE envelope_id = " . $envelopeId . " AND status = 'Pending'");
                $conn->query('UPDATE esign_recipients SET token_hash = NULL, token_expires = NULL WHERE envelope_id = ' . $envelopeId);
                esg_log($conn, $envelopeId, $userId, 'Cancelled');
                if ($current && (int)$current['user_id'] !== $userId) {
                    esg_notify_recipient($conn, $envelope, $current, 'Cancelled: ' . $envelope['title'],
                        $envelope['sender_name'] . ' withdrew "' . $envelope['title'] . '". You no longer need to sign it.', 'info', 'Open E-Signatures', [], false);
                }
                return ['ok' => true, 'message' => 'The signing request was cancelled.', 'id' => $envelopeId];

            case 'revise':
                if (!in_array($envelope['status'], ['Declined', 'Cancelled'], true)) {
                    return ['ok' => false, 'message' => 'Only declined or cancelled documents can be revised.', 'id' => $envelopeId];
                }
                $conn->query("UPDATE esign_recipients SET status = 'Waiting', signature = NULL, signature_mime = NULL, signed_at = NULL, ip_address = NULL, user_agent = NULL, token_hash = NULL, token_expires = NULL WHERE envelope_id = " . $envelopeId);
                $conn->query("UPDATE esign_envelopes SET status = 'Draft', updated_at = NOW() WHERE envelope_id = " . $envelopeId);
                esg_log($conn, $envelopeId, $userId, 'Reopened as draft', 'Earlier signatures were cleared');
                return ['ok' => true, 'message' => 'Back to draft. Correct the document, recipients or fields, then send it again.', 'id' => $envelopeId];

            case 'delete':
                if (!in_array($envelope['status'], ['Draft', 'Cancelled'], true)) {
                    return ['ok' => false, 'message' => 'Only drafts and cancelled documents can be deleted.', 'id' => $envelopeId];
                }
                foreach (['esign_fields', 'esign_recipients', 'esign_events', 'esign_envelopes'] as $table) {
                    $conn->query('DELETE FROM ' . $table . ' WHERE envelope_id = ' . $envelopeId);
                }
                $dir = esg_dir($envelopeId);
                foreach (glob($dir . '/*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($dir);
                if (function_exists('log_action')) {
                    log_action($userId, 'Delete e-signature document', 'esign_envelopes', $envelopeId, (string)$envelope['title']);
                }
                return ['ok' => true, 'message' => 'Deleted.', 'id' => 0];
        }

        return ['ok' => false, 'message' => 'Unknown action.', 'id' => $envelopeId];
    }
}

/* -------------------------------------------------------------------------
 | Final document
 * ---------------------------------------------------------------------- */

if (!function_exists('esg_load_vendor')) {
    function esg_load_vendor(): void
    {
        foreach ([dirname(__DIR__, 2) . '/vendor/autoload.php', dirname(__DIR__) . '/vendor/autoload.php'] as $autoload) {
            if (is_file($autoload)) {
                require_once $autoload;
                return;
            }
        }
    }
}

if (!function_exists('esg_certificate_pdf')) {
    /** Signing certificate (audit trail) rendered with Dompdf; '' when unavailable. */
    function esg_certificate_pdf(mysqli $conn, array $envelope, array $recipients): string
    {
        esg_load_vendor();
        if (!class_exists(\Dompdf\Dompdf::class)) {
            return '';
        }
        $id = (int)$envelope['envelope_id'];
        $date = static fn($v): string => $v ? date('j M Y, H:i', (int)strtotime((string)$v)) : '';

        $rows = '';
        foreach ($recipients as $r) {
            $sig = $r['status'] === 'Signed' ? pva_data_uri($r['signature'] ?? null, $r['signature_mime'] ?? null) : '';
            $rows .= '<tr><td class="c">' . (int)$r['sign_order'] . '</td>'
                . '<td><strong>' . esg_h($r['full_name']) . '</strong><br><span class="m">' . esg_h($r['email']) . '</span></td>'
                . '<td>' . esg_h($r['role']) . '</td>'
                . '<td>' . esg_h($r['status']) . '<br><span class="m">' . esg_h($date($r['signed_at'])) . '</span>'
                . (!empty($r['ip_address']) ? '<br><span class="m">IP ' . esg_h($r['ip_address']) . '</span>' : '') . '</td>'
                . '<td class="sig">' . ($sig !== '' ? '<img src="' . esg_h($sig) . '">' : '') . '</td></tr>'
                . (trim((string)$r['comments']) !== '' ? '<tr><td></td><td colspan="4" class="m">Comment: ' . esg_h($r['comments']) . '</td></tr>' : '');
        }
        $log = '';
        foreach (esg_events($conn, $id) as $ev) {
            $log .= '<tr><td>' . esg_h($date($ev['created_at'])) . '</td><td>' . esg_h($ev['event']) . '</td><td>' . esg_h($ev['full_name'] ?? 'System') . '</td><td class="m">' . esg_h($ev['detail']) . '</td></tr>';
        }

        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>
            body{font-family:DejaVu Sans,sans-serif;font-size:9pt;color:#1f2937;margin:0}
            h1{font-size:15pt;margin:0 0 4px} h2{font-size:11pt;margin:16px 0 6px;border-bottom:1px solid #cbd5e1;padding-bottom:3px}
            table{width:100%;border-collapse:collapse} td,th{border:1px solid #e2e8f0;padding:4px 5px;vertical-align:top;text-align:left}
            th{background:#f1f5f9;font-size:8pt} .c{text-align:center;width:22px} .m{color:#64748b;font-size:7.5pt}
            .sig{width:120px;height:44px} .sig img{max-width:115px;max-height:42px}
            .kv td{border:0;padding:2px 4px} .kv td:first-child{color:#64748b;width:120px}
        </style></head><body>'
            . '<h1>Signing certificate</h1><div class="m">' . esg_h(esg_ref($id)) . ' | generated ' . esg_h(date('j M Y, H:i')) . '</div>'
            . '<h2>Document</h2><table class="kv">'
            . '<tr><td>Title</td><td><strong>' . esg_h($envelope['title']) . '</strong></td></tr>'
            . '<tr><td>File</td><td>' . esg_h($envelope['original_name']) . '</td></tr>'
            . '<tr><td>Original SHA-256</td><td style="font-family:DejaVu Sans Mono,monospace;font-size:7.5pt">' . esg_h($envelope['original_sha256']) . '</td></tr>'
            . '<tr><td>Sent by</td><td>' . esg_h($envelope['sender_name']) . ' (' . esg_h($envelope['sender_email']) . ')</td></tr>'
            . '<tr><td>Sent</td><td>' . esg_h($date($envelope['sent_at'])) . '</td></tr>'
            . '<tr><td>Completed</td><td>' . esg_h($date($envelope['completed_at'] ?: date('Y-m-d H:i:s'))) . '</td></tr>'
            . '</table>'
            . '<h2>Signers and approvers</h2><table><thead><tr><th>#</th><th>Name</th><th>Role</th><th>Status / time</th><th>Signature</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            . '<h2>Audit trail</h2><table><thead><tr><th>Time</th><th>Event</th><th>By</th><th>Detail</th></tr></thead><tbody>' . $log . '</tbody></table>'
            . '<p class="m" style="margin-top:14px">Each person agreed to sign electronically. People with an IMS account signed after logging in with it; outside signers signed through a personal, single-recipient link emailed to the address shown, after confirming a one-time code sent to that same address. '
            . 'The SHA-256 fingerprint identifies the original file that was sent for signature.</p>'
            . '</body></html>';

        try {
            $options = new \Dompdf\Options();
            $options->set('isRemoteEnabled', false);
            $pdf = new \Dompdf\Dompdf($options);
            $pdf->setPaper('A4', 'portrait');
            require_once __DIR__ . '/pdf-branding.php';
            ims_pdf_load($pdf, $html);
            $pdf->render();
            if (is_file(__DIR__ . '/pdf-branding.php')) {
                require_once __DIR__ . '/pdf-branding.php';
                if (function_exists('ims_brand_pdf')) {
                    ims_brand_pdf($pdf);
                }
            }
            return (string)$pdf->output();
        } catch (Throwable $e) {
            error_log('[esign] certificate: ' . $e->getMessage());
            return '';
        }
    }
}

if (!function_exists('esg_image_file')) {
    /**
     * Writes a signature image to a temp file FPDF can read (re-encoded with
     * GD when available, since FPDF rejects interlaced PNGs).
     *
     * @return array{path:string,type:string}|null
     */
    function esg_image_file(string $bytes, string $mime): ?array
    {
        $type = $mime === 'image/jpeg' ? 'JPG' : 'PNG';
        if (function_exists('imagecreatefromstring')) {
            $image = @imagecreatefromstring($bytes);
            if ($image !== false) {
                imagesavealpha($image, true);
                imageinterlace($image, false);
                ob_start();
                imagepng($image);
                $bytes = (string)ob_get_clean();
                imagedestroy($image);
                $type = 'PNG';
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'esg');
        if ($path === false || file_put_contents($path, $bytes) === false) {
            return null;
        }
        return ['path' => $path, 'type' => $type];
    }
}

if (!function_exists('esg_pdf_text')) {
    /** FPDF core fonts are Windows-1252. */
    function esg_pdf_text(string $text): string
    {
        $converted = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $text);
        return $converted !== false ? $converted : (string)preg_replace('/[^\x20-\x7E]/', '?', $text);
    }
}

if (!function_exists('esg_build_final')) {
    /**
     * Stamps every signed field onto the original and appends the signing
     * certificate (needs setasign/fpdi + setasign/fpdf). Without them, or if
     * the PDF cannot be parsed, only the certificate is produced and the
     * original is kept as is.
     *
     * @return array{final:string,certificate:string,note:string}
     */
    function esg_build_final(mysqli $conn, int $envelopeId): array
    {
        $envelope = esg_find($conn, $envelopeId);
        $recipients = esg_recipients($conn, $envelopeId);
        $out = ['final' => '', 'certificate' => '', 'note' => ''];
        if (!$envelope) {
            return $out;
        }
        $dir = esg_dir($envelopeId);
        $envelope['completed_at'] = date('Y-m-d H:i:s');

        $certificate = esg_certificate_pdf($conn, $envelope, $recipients);
        if ($certificate !== '') {
            $name = 'certificate-' . bin2hex(random_bytes(6)) . '.pdf';
            if (file_put_contents($dir . '/' . $name, $certificate) !== false) {
                $out['certificate'] = $name;
            }
        }

        esg_load_vendor();
        if (!class_exists(\setasign\Fpdi\Fpdi::class)) {
            $out['note'] = 'Signatures are recorded on the signing certificate (PDF stamping library not installed).';
            return $out;
        }

        $byRecipient = [];
        foreach ($recipients as $r) {
            $byRecipient[(int)$r['recipient_id']] = $r;
        }
        $fieldsByPage = [];
        foreach (esg_fields($conn, $envelopeId) as $f) {
            $fieldsByPage[(int)$f['page']][] = $f;
        }

        try {
            $name = 'final-' . bin2hex(random_bytes(6)) . '.pdf';
            esg_stamp_pdf($dir . '/' . basename((string)$envelope['stored_name']), $fieldsByPage, $byRecipient, $certificate, $dir . '/' . $name);
            $out['final'] = $name;
            $out['note'] = 'Signatures stamped on the document; signing certificate appended.';
        } catch (Throwable $e) {
            error_log('[esign] stamping envelope ' . $envelopeId . ' failed: ' . $e->getMessage());
            $out['note'] = 'This PDF could not be stamped (' . mb_substr($e->getMessage(), 0, 120) . '); signatures are recorded on the signing certificate.';
        }

        return $out;
    }
}

if (!function_exists('esg_stamp_pdf')) {
    /**
     * Writes $target: every page of $source with signed fields drawn on it,
     * followed by the certificate pages. Throws when the PDF cannot be read.
     *
     * @param array<int,list<array>> $fieldsByPage page => esign_fields rows
     * @param array<int,array> $byRecipient recipient_id => esign_recipients row (+ full_name)
     */
    function esg_stamp_pdf(string $source, array $fieldsByPage, array $byRecipient, string $certificate, string $target): void
    {
        $temps = [];
        $images = [];
        try {
            $pdf = new \setasign\Fpdi\Fpdi();
            $pdf->SetAutoPageBreak(false);
            $pdf->SetCompression(true);
            $count = $pdf->setSourceFile($source);

            for ($page = 1; $page <= $count; $page++) {
                $tpl = $pdf->importPage($page);
                $size = $pdf->getTemplateSize($tpl);
                $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $pdf->useTemplate($tpl);

                foreach ($fieldsByPage[$page] ?? [] as $f) {
                    $r = $byRecipient[(int)$f['recipient_id']] ?? null;
                    if (!$r || $r['status'] !== 'Signed') {
                        continue;
                    }
                    $x = (float)$f['pos_x'] * $size['width'];
                    $y = (float)$f['pos_y'] * $size['height'];
                    $w = (float)$f['width'] * $size['width'];
                    $h = (float)$f['height'] * $size['height'];

                    if ($f['kind'] === 'signature') {
                        $rid = (int)$r['recipient_id'];
                        if (!isset($images[$rid])) {
                            $images[$rid] = esg_image_file((string)$r['signature'], (string)$r['signature_mime']);
                            if ($images[$rid]) {
                                $temps[] = $images[$rid]['path'];
                            }
                        }
                        $img = $images[$rid];
                        if (!$img) {
                            continue;
                        }
                        $info = @getimagesize($img['path']);
                        $ratio = ($info && $info[1] > 0) ? $info[0] / $info[1] : 3.0;
                        $dw = min($w, $h * $ratio);
                        $dh = $dw / $ratio;
                        $pdf->Image($img['path'], $x + ($w - $dw) / 2, $y + ($h - $dh) / 2, $dw, $dh, $img['type']);
                    } else {
                        $text = $f['kind'] === 'name'
                            ? (string)$r['full_name']
                            : date('j M Y', (int)strtotime((string)$r['signed_at']));
                        $pt = max(5.0, min(14.0, $h * 0.7 / 0.3528));   // mm -> pt
                        $pdf->SetFont('Helvetica', '', $pt);
                        while ($pt > 5.0 && $pdf->GetStringWidth(esg_pdf_text($text)) > $w) {
                            $pt -= 0.5;
                            $pdf->SetFont('Helvetica', '', $pt);
                        }
                        $pdf->SetTextColor(17, 24, 39);
                        $pdf->SetXY($x, $y);
                        $pdf->Cell($w, $h, esg_pdf_text($text), 0, 0, 'L');
                    }
                }
            }

            if ($certificate !== '') {
                $certCount = $pdf->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($certificate));
                for ($page = 1; $page <= $certCount; $page++) {
                    $tpl = $pdf->importPage($page);
                    $size = $pdf->getTemplateSize($tpl);
                    $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $pdf->useTemplate($tpl);
                }
            }

            $pdf->Output('F', $target);
        } finally {
            foreach ($temps as $t) {
                @unlink($t);
            }
        }
    }
}
