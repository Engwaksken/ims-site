<?php
declare(strict_types=1);

/*
| Fingerprint sign-in for the phone app (see includes/app-device-keys.php).
|   GET  app-device?action=status   {signed_in, name, app_keys}            (session)
|   POST app-device action=enrol    device_name -> {ok, key}               (session + X-CSRF-Token)
|   POST app-device action=login    key -> signs in, redirects to the person's home page;
|                                   a bad key redirects to login?app_key=invalid, and the app forgets it
|   POST app-device action=forget   key -> turns that key off              (the app's "Turn off")
|   POST app-device action=revoke   id (0 = all) -> back to My Profile     (session + CSRF)
| The global CSRF guard skips this script (security.php) because login/forget can arrive with an
| old session cookie; enrol and revoke check the token themselves.
*/

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/roles.php';
require_once __DIR__ . '/includes/app-device-keys.php';

$conn = $conn ?? (function_exists('db_connect') ? db_connect() : null);
$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uid = (int)($_SESSION['user_id'] ?? 0);

function appdev_json(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function appdev_log(?int $userId, string $what, string $description): void
{
    if (function_exists('log_action')) {
        try {
            log_action($userId, $what, 'users', $userId, $description);
        } catch (Throwable $e) {
            // the activity log is never a reason to fail a sign-in
        }
    }
}

if (!$conn instanceof mysqli) {
    appdev_json(['ok' => false, 'error' => 'The system is temporarily unavailable.'], 503);
}

if ($action === 'status') {
    appdev_json([
        'signed_in' => $uid > 0,
        'name' => $uid > 0 ? (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? '') : '',
        'app_keys' => $uid > 0 ? count(appdev_list($conn, $uid)) : 0,
    ]);
}

if ($method !== 'POST') {
    appdev_json(['ok' => false, 'error' => 'Use POST.'], 405);
}

if ($action === 'enrol') {
    if ($uid <= 0) {
        appdev_json(['ok' => false, 'error' => 'Sign in first.'], 401);
    }
    csrf_protect();
    $key = appdev_create_key($conn, $uid, (string)($_POST['device_name'] ?? ''));
    if ($key === null) {
        appdev_json(['ok' => false, 'error' => 'Fingerprint sign-in could not be turned on.'], 500);
    }
    appdev_log($uid, 'Fingerprint Sign-in On', 'Fingerprint sign-in turned on for a phone: ' . mb_substr((string)($_POST['device_name'] ?? ''), 0, 100));
    appdev_json(['ok' => true, 'key' => $key]);
}

if ($action === 'login') {
    // Same IP limit as the password form: 20 failures in 15 minutes.
    $ipKey = 'login:ip:' . ims_client_ip();
    if (ims_rate_limit_too_many($ipKey, 20, 900)) {
        $_SESSION['login_error'] = 'Too many failed sign-in attempts. Please wait 15 minutes and try again.';
        header('Location: /login?app_key=throttled', true, 303);
        exit;
    }
    $row = appdev_find($conn, (string)($_POST['key'] ?? ''));
    if ($row === null) {
        ims_rate_limit_hit($ipKey, 900);
        appdev_log(null, 'Failed Login', 'Fingerprint sign-in with a key that is turned off or unknown');
        $_SESSION['login_error'] = 'Fingerprint sign-in is no longer set up on this phone. Sign in with your password, then turn it on again.';
        header('Location: /login?app_key=invalid', true, 303);
        exit;
    }

    $userId = (int)$row['user_id'];
    $fullName = trim((string)$row['full_name']) ?: (string)$row['username'];
    $role = trim((string)$row['role']);

    // As includes/verify-process.php does after a correct email code.
    // Start from an empty session: someone else may have been signed in on this phone.
    $_SESSION = [];
    session_regenerate_id(true);
    ims_csrf_rotate();
    $_SESSION['user_id'] = $userId;
    $_SESSION['username'] = (string)$row['username'];
    $_SESSION['full_name'] = $fullName;
    ims_set_session_role($conn, $role);

    appdev_touch($conn, (int)$row['id']);
    $stmt = $conn->prepare('UPDATE users SET last_login = NOW() WHERE user_id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
    appdev_log($userId, 'Login', 'User logged in with fingerprint on the phone app');

    header('Location: ' . appdev_home($role), true, 303);
    exit;
}

if ($action === 'forget') {
    $row = appdev_find($conn, (string)($_POST['key'] ?? ''));
    if ($row !== null) {
        appdev_revoke($conn, (int)$row['user_id'], (int)$row['id']);
        appdev_log((int)$row['user_id'], 'Fingerprint Sign-in Off', 'Fingerprint sign-in turned off in the phone app');
    }
    appdev_json(['ok' => true]);
}

if ($action === 'revoke') {
    if ($uid <= 0) {
        header('Location: /login', true, 303);
        exit;
    }
    csrf_protect();
    $id = (int)($_POST['id'] ?? 0);
    $n = appdev_revoke($conn, $uid, $id);
    appdev_log($uid, 'Fingerprint Sign-in Off', $id > 0 ? 'Fingerprint sign-in turned off for one phone' : 'Fingerprint sign-in turned off for all phones');
    $_SESSION['success'] = $n > 0 ? 'Fingerprint sign-in turned off.' : 'That phone was already turned off.';
    header('Location: /user-profile#tab-fingerprint', true, 303);
    exit;
}

appdev_json(['ok' => false, 'error' => 'Unknown action.'], 400);
