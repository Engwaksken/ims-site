<?php
declare(strict_types=1);

/*
| Fingerprint sign-in on computers (passkeys). Helpers: includes/passkeys.php.
|   POST passkey action=register_options  -> options for navigator.credentials.create   (session + CSRF)
|   POST passkey action=register          browser answer (JSON) -> {ok}                 (session + CSRF)
|   POST passkey action=login_options     -> options for navigator.credentials.get
|   POST passkey action=login             browser answer (JSON) -> {ok, redirect}; signs in
|   POST passkey action=revoke            id (0 = all) -> back to My Profile            (session + CSRF)
| The global CSRF guard skips this script (security.php): sign-in can arrive with an old session
| cookie and is protected by the one-time challenge; the other actions call csrf_protect().
*/

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/roles.php';
require_once __DIR__ . '/includes/passkeys.php';

$conn = $conn ?? (function_exists('db_connect') ? db_connect() : null);
$action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
$uid = (int)($_SESSION['user_id'] ?? 0);

function pk_json(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function pk_log(?int $userId, string $what, string $description): void
{
    if (function_exists('log_action')) {
        try {
            log_action($userId, $what, 'users', $userId, $description);
        } catch (Throwable $e) {
            // the activity log is never a reason to fail a sign-in
        }
    }
}

/** The browser's answer, sent as JSON in the "credential" field. */
function pk_input(): array
{
    $in = json_decode((string)($_POST['credential'] ?? ''), true);
    return is_array($in) ? $in : [];
}

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    pk_json(['ok' => false, 'error' => 'Use POST.'], 405);
}
if (!$conn instanceof mysqli || !pk_ensure_table($conn)) {
    pk_json(['ok' => false, 'error' => 'The system is temporarily unavailable.'], 503);
}
if (pk_rp_id() === '') {
    pk_json(['ok' => false, 'error' => 'Fingerprint sign-in is not available on this address.'], 400);
}

if ($action === 'register_options' || $action === 'register') {
    if ($uid <= 0) {
        pk_json(['ok' => false, 'error' => 'Sign in first.'], 401);
    }
    csrf_protect();
    if ($action === 'register_options') {
        $stmt = $conn->prepare('SELECT username, full_name, email FROM users WHERE user_id = ?');
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $u = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();
        $site = (string)($GLOBALS['IMS_SITE_BRANDING']['name'] ?? (defined('SITE_NAME') ? SITE_NAME : 'IMS'));
        $login = (string)(($u['email'] ?? '') !== '' ? $u['email'] : ($u['username'] ?? 'user'));
        $display = trim((string)($u['full_name'] ?? '')) ?: $login;
        pk_json(['ok' => true, 'options' => pk_register_options($conn, $uid, $login, $display, $site)]);
    }
    try {
        pk_register($conn, $uid, pk_input(), (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    } catch (RuntimeException $e) {
        pk_json(['ok' => false, 'error' => $e->getMessage()], 400);
    }
    pk_log($uid, 'Fingerprint Sign-in On', 'Fingerprint sign-in turned on for a computer: ' . pk_device_name((string)($_SERVER['HTTP_USER_AGENT'] ?? '')));
    pk_json(['ok' => true]);
}

if ($action === 'login_options') {
    pk_json(['ok' => true, 'options' => pk_login_options()]);
}

if ($action === 'login') {
    // Same IP limit as the password form: 20 failures in 15 minutes.
    $ipKey = 'login:ip:' . ims_client_ip();
    if (ims_rate_limit_too_many($ipKey, 20, 900)) {
        pk_json(['ok' => false, 'error' => 'Too many failed sign-in attempts. Please wait 15 minutes and try again.'], 429);
    }
    try {
        $row = pk_login($conn, pk_input());
    } catch (RuntimeException $e) {
        ims_rate_limit_hit($ipKey, 900);
        pk_log(null, 'Failed Login', 'Fingerprint sign-in on a computer failed: ' . $e->getMessage());
        pk_json(['ok' => false, 'error' => $e->getMessage()], 401);
    }

    $userId = (int)$row['user_id'];
    $role = trim((string)$row['role']);
    // As includes/verify-process.php does after a correct email code; start from an empty session.
    $_SESSION = [];
    session_regenerate_id(true);
    ims_csrf_rotate();
    $_SESSION['user_id'] = $userId;
    $_SESSION['username'] = (string)$row['username'];
    $_SESSION['full_name'] = trim((string)$row['full_name']) ?: (string)$row['username'];
    ims_set_session_role($conn, $role);

    $stmt = $conn->prepare('UPDATE users SET last_login = NOW() WHERE user_id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
    pk_log($userId, 'Login', 'User logged in with fingerprint on a computer');
    pk_json(['ok' => true, 'redirect' => appdev_home($role)]);
}

if ($action === 'revoke') {
    if ($uid <= 0) {
        header('Location: /login', true, 303);
        exit;
    }
    csrf_protect();
    $id = (int)($_POST['id'] ?? 0);
    $n = pk_revoke($conn, $uid, $id);
    pk_log($uid, 'Fingerprint Sign-in Off', $id > 0 ? 'Fingerprint sign-in turned off for one computer' : 'Fingerprint sign-in turned off for all computers');
    $_SESSION['success'] = $n > 0 ? 'Fingerprint sign-in turned off for that computer.' : 'That computer was already turned off.';
    header('Location: /user-profile#tab-fingerprint', true, 303);
    exit;
}

pk_json(['ok' => false, 'error' => 'Unknown action.'], 400);
