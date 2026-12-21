<?php
declare(strict_types=1);

/*
| Browser push for staff (see includes/web-push.php).
|   GET  push-api?action=key          VAPID public key + whether this user has devices
|   POST push-api  action=subscribe   {endpoint}  (X-CSRF-Token header)
|   POST push-api  action=unsubscribe {endpoint}
|   GET  push-api?action=pending      queued alerts for the signed-in user (service worker)
| Anyone signed in can subscribe their own devices; what pops up follows notification-prefs.php.
*/

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/web-push.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function pushapi_out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$uid = (int)($_SESSION['user_id'] ?? 0);
$role = (string)($_SESSION['role'] ?? '');
$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');
$conn = $conn ?? (function_exists('db_connect') ? db_connect() : null);

if ($action === 'pending') {
    // Signed out (or session expired): the worker shows a generic alert.
    pushapi_out(['signed_in' => $uid > 0, 'items' => ($uid > 0 && $conn instanceof mysqli) ? wp_take_pending($conn, $uid) : []]);
}

// Anyone signed in may turn on pop-ups for their own devices (My Profile > Notifications).
if ($uid <= 0 || !$conn instanceof mysqli) {
    pushapi_out(['ok' => false, 'error' => 'Not available.'], 403);
}

if ($action === 'key') {
    $v = wp_vapid($conn);
    pushapi_out($v ? ['ok' => true, 'key' => $v['public'], 'devices' => wp_subscription_count($conn, $uid)] : ['ok' => false, 'error' => 'Push is not configured on this server.']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    pushapi_out(['ok' => false, 'error' => 'POST required.'], 405);
}
// config.php's global CSRF guard has already checked the X-CSRF-Token header.
$in = json_decode((string)file_get_contents('php://input'), true);
$endpoint = (string)(is_array($in) ? ($in['endpoint'] ?? '') : ($_POST['endpoint'] ?? ''));

if ($action === 'subscribe') {
    $r = wp_subscribe($conn, $uid, $endpoint, (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    if ($r === true) {
        // Turning pop-ups on for a device also turns on the master switch (My Profile > Notifications).
        require_once __DIR__ . '/includes/notification-prefs.php';
        $np = np_get($conn, $uid);
        if (!$np['popups']) {
            np_save($conn, $uid, true, $np['groups']);
        }
    }
    pushapi_out($r === true ? ['ok' => true] : ['ok' => false, 'error' => $r], $r === true ? 200 : 422);
}
if ($action === 'unsubscribe') {
    wp_unsubscribe($conn, $uid, $endpoint);
    pushapi_out(['ok' => true]);
}
pushapi_out(['ok' => false, 'error' => 'Unknown action.'], 400);
