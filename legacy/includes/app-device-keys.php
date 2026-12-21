<?php
declare(strict_types=1);

/*
| Fingerprint sign-in for the phone app (mobile/).
| After a normal sign-in (password + emailed code) in the app, the person can turn on fingerprint
| sign-in: the server gives the phone a device key, which the app keeps in the phone's secure
| storage and only releases after a fingerprint. The server keeps a hash of it.
|
| Key = "<selector>.<secret>": selector finds the row, the secret is compared by SHA-256 hash.
| A key stops working when:
|   - it is turned off in the app or on My Profile > Account (revoked_at),
|   - the account's password changes anywhere (password_tag no longer matches),
|   - the account is deactivated, or it is unused for APPDEV_IDLE_DAYS days.
*/

const APPDEV_IDLE_DAYS = 90;
const APPDEV_MAX_KEYS = 5; // per person; the oldest is retired when a sixth phone is added

function appdev_ensure_table(mysqli $conn): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        $ok = (bool)$conn->query("CREATE TABLE IF NOT EXISTS app_device_keys (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            selector CHAR(24) NOT NULL,
            secret_hash CHAR(64) NOT NULL,
            password_tag CHAR(64) NOT NULL,
            device_name VARCHAR(100) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_used_at DATETIME NULL,
            revoked_at DATETIME NULL,
            UNIQUE KEY uq_app_device_selector (selector),
            KEY idx_app_device_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('app_device_keys table: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/** Ties a key to the password it was made under: a password change retires the key. */
function appdev_password_tag(string $passwordHash): string
{
    return hash('sha256', 'app-device|' . $passwordHash);
}

/** Make a key for this person's phone; returns the key to hand to the app once, or null. */
function appdev_create_key(mysqli $conn, int $userId, string $deviceName): ?string
{
    if ($userId <= 0 || !appdev_ensure_table($conn)) {
        return null;
    }
    $stmt = $conn->prepare('SELECT password_hash FROM users WHERE user_id = ? AND is_active = 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $hash = (string)($stmt->get_result()->fetch_column() ?? '');
    $stmt->close();
    if ($hash === '') {
        return null;
    }

    $selector = bin2hex(random_bytes(12));
    $secret = bin2hex(random_bytes(32));
    $secretHash = hash('sha256', $secret);
    $tag = appdev_password_tag($hash);
    $name = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $deviceName) ?? ''), 0, 100, 'UTF-8');
    if ($name === '') {
        $name = 'Phone';
    }

    $stmt = $conn->prepare('INSERT INTO app_device_keys (user_id, selector, secret_hash, password_tag, device_name) VALUES (?, ?, ?, ?, ?)');
    $stmt->bind_param('issss', $userId, $selector, $secretHash, $tag, $name);
    $ok = $stmt->execute();
    $stmt->close();
    if (!$ok) {
        return null;
    }

    // Keep at most APPDEV_MAX_KEYS working phones per person.
    $stmt = $conn->prepare('SELECT id FROM app_device_keys WHERE user_id = ? AND revoked_at IS NULL ORDER BY COALESCE(last_used_at, created_at) DESC, id DESC');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $ids = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id'));
    $stmt->close();
    foreach (array_slice($ids, APPDEV_MAX_KEYS) as $oldId) {
        appdev_revoke($conn, $userId, $oldId);
    }

    return $selector . '.' . $secret;
}

/** The active key row and its user for a presented key, or null. Constant-time secret check. */
function appdev_find(mysqli $conn, string $key): ?array
{
    if (!preg_match('/\A([a-f0-9]{24})\.([a-f0-9]{64})\z/', $key, $m) || !appdev_ensure_table($conn)) {
        return null;
    }
    $stmt = $conn->prepare('SELECT k.id, k.user_id, k.secret_hash, k.password_tag, k.created_at, k.last_used_at,
            u.username, u.full_name, u.role, u.password_hash, u.is_active
        FROM app_device_keys k JOIN users u ON u.user_id = k.user_id
        WHERE k.selector = ? AND k.revoked_at IS NULL LIMIT 1');
    $stmt->bind_param('s', $m[1]);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row || !hash_equals((string)$row['secret_hash'], hash('sha256', $m[2]))) {
        return null;
    }

    $lastUse = strtotime((string)($row['last_used_at'] ?? $row['created_at'] ?? '')) ?: 0;
    $stale = $lastUse > 0 && $lastUse < time() - APPDEV_IDLE_DAYS * 86400;
    $passwordChanged = !hash_equals((string)$row['password_tag'], appdev_password_tag((string)$row['password_hash']));
    if ((int)$row['is_active'] !== 1 || $stale || $passwordChanged) {
        appdev_revoke($conn, (int)$row['user_id'], (int)$row['id']);
        return null;
    }
    return $row;
}

function appdev_touch(mysqli $conn, int $keyId): void
{
    $stmt = $conn->prepare('UPDATE app_device_keys SET last_used_at = NOW() WHERE id = ?');
    $stmt->bind_param('i', $keyId);
    $stmt->execute();
    $stmt->close();
}

/** Turn off one key (or all of this person's keys when $keyId is 0). */
function appdev_revoke(mysqli $conn, int $userId, int $keyId = 0): int
{
    if (!appdev_ensure_table($conn)) {
        return 0;
    }
    if ($keyId > 0) {
        $stmt = $conn->prepare('UPDATE app_device_keys SET revoked_at = NOW() WHERE id = ? AND user_id = ? AND revoked_at IS NULL');
        $stmt->bind_param('ii', $keyId, $userId);
    } else {
        $stmt = $conn->prepare('UPDATE app_device_keys SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL');
        $stmt->bind_param('i', $userId);
    }
    $stmt->execute();
    $n = $stmt->affected_rows;
    $stmt->close();
    return max(0, (int)$n);
}

/** This person's phones that can still sign in with a fingerprint, newest use first. */
function appdev_list(mysqli $conn, int $userId): array
{
    if ($userId <= 0 || !appdev_ensure_table($conn)) {
        return [];
    }
    $stmt = $conn->prepare('SELECT id, device_name, created_at, last_used_at FROM app_device_keys
        WHERE user_id = ? AND revoked_at IS NULL ORDER BY COALESCE(last_used_at, created_at) DESC');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** Home page for a role; same targets as redirect_by_role() in helpers/auth_redirect.php. */
function appdev_home(string $role): string
{
    return match ($role) {
        'Member' => '/member-dashboard',
        'Applicant' => '/applicant-dashboard',
        'job_seeker' => '/job-seeker-dashboard',
        default => '/dashboard',
    };
}

/*
| Pop-up key for the phone app's background check (notification-feed?action=poll).
| Separate from the fingerprint key: it can only read pop-up titles, never sign anyone in, so the
| app may use it without a fingerprint. Same rules: hashed, retired by a password change,
| deactivation, 90 days unused, or turning pop-ups off on the phone.
*/

function appnt_ensure_table(mysqli $conn): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        $ok = (bool)$conn->query("CREATE TABLE IF NOT EXISTS app_notify_tokens (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            selector CHAR(24) NOT NULL,
            secret_hash CHAR(64) NOT NULL,
            password_tag CHAR(64) NOT NULL,
            device_name VARCHAR(100) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_used_at DATETIME NULL,
            revoked_at DATETIME NULL,
            UNIQUE KEY uq_app_notify_selector (selector),
            KEY idx_app_notify_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('app_notify_tokens table: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

function appnt_create(mysqli $conn, int $userId, string $deviceName): ?string
{
    if ($userId <= 0 || !appnt_ensure_table($conn)) {
        return null;
    }
    $stmt = $conn->prepare('SELECT password_hash FROM users WHERE user_id = ? AND is_active = 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $hash = (string)($stmt->get_result()->fetch_column() ?? '');
    $stmt->close();
    if ($hash === '') {
        return null;
    }
    $selector = bin2hex(random_bytes(12));
    $secret = bin2hex(random_bytes(32));
    $secretHash = hash('sha256', $secret);
    $tag = appdev_password_tag($hash);
    $name = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $deviceName) ?? ''), 0, 100, 'UTF-8') ?: 'Phone';
    // Turning pop-ups on again on the same phone replaces its old key.
    $stmt = $conn->prepare('UPDATE app_notify_tokens SET revoked_at = NOW() WHERE user_id = ? AND device_name = ? AND revoked_at IS NULL');
    $stmt->bind_param('is', $userId, $name);
    $stmt->execute();
    $stmt->close();
    $stmt = $conn->prepare('INSERT INTO app_notify_tokens (user_id, selector, secret_hash, password_tag, device_name) VALUES (?, ?, ?, ?, ?)');
    $stmt->bind_param('issss', $userId, $selector, $secretHash, $tag, $name);
    $ok = $stmt->execute();
    $stmt->close();
    if (!$ok) {
        return null;
    }
    // At most APPDEV_MAX_KEYS phones per person.
    $stmt = $conn->prepare('SELECT id FROM app_notify_tokens WHERE user_id = ? AND revoked_at IS NULL ORDER BY COALESCE(last_used_at, created_at) DESC, id DESC');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $ids = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id'));
    $stmt->close();
    foreach (array_slice($ids, APPDEV_MAX_KEYS) as $old) {
        $conn->query('UPDATE app_notify_tokens SET revoked_at = NOW() WHERE id = ' . (int)$old);
    }
    return $selector . '.' . $secret;
}

/** User id for a valid pop-up key (and marks it used), or 0. */
function appnt_user(mysqli $conn, string $token): int
{
    if (!preg_match('/\A([a-f0-9]{24})\.([a-f0-9]{64})\z/', $token, $m) || !appnt_ensure_table($conn)) {
        return 0;
    }
    $stmt = $conn->prepare('SELECT t.id, t.user_id, t.secret_hash, t.password_tag, t.created_at, t.last_used_at, u.password_hash, u.is_active
        FROM app_notify_tokens t JOIN users u ON u.user_id = t.user_id WHERE t.selector = ? AND t.revoked_at IS NULL LIMIT 1');
    $stmt->bind_param('s', $m[1]);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row || !hash_equals((string)$row['secret_hash'], hash('sha256', $m[2]))) {
        return 0;
    }
    $lastUse = strtotime((string)($row['last_used_at'] ?? $row['created_at'] ?? '')) ?: 0;
    $stale = $lastUse > 0 && $lastUse < time() - APPDEV_IDLE_DAYS * 86400;
    if ((int)$row['is_active'] !== 1 || $stale
        || !hash_equals((string)$row['password_tag'], appdev_password_tag((string)$row['password_hash']))) {
        $conn->query('UPDATE app_notify_tokens SET revoked_at = NOW() WHERE id = ' . (int)$row['id']);
        return 0;
    }
    $conn->query('UPDATE app_notify_tokens SET last_used_at = NOW() WHERE id = ' . (int)$row['id']);
    return (int)$row['user_id'];
}

function appnt_revoke_token(mysqli $conn, string $token): void
{
    if (preg_match('/\A([a-f0-9]{24})\.([a-f0-9]{64})\z/', $token, $m) && appnt_ensure_table($conn)) {
        $stmt = $conn->prepare('UPDATE app_notify_tokens SET revoked_at = NOW() WHERE selector = ? AND secret_hash = ? AND revoked_at IS NULL');
        $h = hash('sha256', $m[2]);
        $stmt->bind_param('ss', $m[1], $h);
        $stmt->execute();
        $stmt->close();
    }
}

/** Phones with pop-ups on, for My Profile. */
function appnt_list(mysqli $conn, int $userId): array
{
    if ($userId <= 0 || !appnt_ensure_table($conn)) {
        return [];
    }
    $stmt = $conn->prepare('SELECT id, device_name, created_at, last_used_at FROM app_notify_tokens WHERE user_id = ? AND revoked_at IS NULL ORDER BY COALESCE(last_used_at, created_at) DESC');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function appnt_revoke_id(mysqli $conn, int $userId, int $id): void
{
    if (appnt_ensure_table($conn)) {
        $stmt = $conn->prepare('UPDATE app_notify_tokens SET revoked_at = NOW() WHERE id = ? AND user_id = ? AND revoked_at IS NULL');
        $stmt->bind_param('ii', $id, $userId);
        $stmt->execute();
        $stmt->close();
    }
}
