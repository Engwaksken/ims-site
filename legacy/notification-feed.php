<?php
declare(strict_types=1);

/*
| Pop-up notifications (settings: includes/notification-prefs.php).
|   GET  notification-feed?after=ID         new pop-ups for the signed-in person (js/notify-popup.js);
|                                           without after: just {latest_id} to start from
|   POST notification-feed action=save      My Profile > Notifications form (session + CSRF)
|   POST notification-feed action=app_on    device_name -> {ok, token} pop-up key for the phone app (session + CSRF)
|   POST notification-feed action=poll      token, after -> new pop-ups (phone app background check, no session)
|   POST notification-feed action=app_off   token -> turns that phone's pop-ups off
|   POST notification-feed action=app_remove id -> turn off a phone from My Profile (session + CSRF)
| Only unread notifications in groups the person lets pop up are returned, newest 5, oldest first.
*/

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/notification-prefs.php';
require_once __DIR__ . '/includes/notification-links.php';
require_once __DIR__ . '/includes/app-device-keys.php';

$conn = $conn ?? (function_exists('db_connect') ? db_connect() : null);
$action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uid = (int)($_SESSION['user_id'] ?? 0);

function nf_json(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/** New pop-ups for $userId after notification id $after. */
function nf_items(mysqli $conn, int $userId, int $after): array
{
    $latest = 0;
    $stmt = $conn->prepare('SELECT COALESCE(MAX(id), 0) FROM notifications WHERE user_id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $latest = (int)$stmt->get_result()->fetch_column();
    $stmt->close();
    $groups = np_popup_types($conn, $userId);
    if ($after <= 0 || $groups === null || $groups === []) {
        return ['latest_id' => $latest, 'items' => []];
    }
    $stmt = $conn->prepare('SELECT id, title, message, reference_type, reference_id FROM notifications
        WHERE user_id = ? AND id > ? AND is_read = 0 ORDER BY id DESC LIMIT 20');
    $stmt->bind_param('ii', $userId, $after);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $items = [];
    foreach ($rows as $r) {
        if (!in_array(np_group_for($r['reference_type'] ?? null), $groups, true)) {
            continue;
        }
        $link = ims_notification_link($r['reference_type'] ?? null, (int)($r['reference_id'] ?? 0));
        $items[] = [
            'id' => (int)$r['id'],
            'title' => mb_substr((string)$r['title'], 0, 190),
            'message' => mb_substr(trim(strip_tags((string)$r['message'])), 0, 300),
            'url' => $link[0] ?? 'notifications',
        ];
        if (count($items) === 5) {
            break;
        }
    }
    return ['latest_id' => $latest, 'items' => array_reverse($items)];
}

if (!$conn instanceof mysqli) {
    nf_json(['ok' => false, 'error' => 'The system is temporarily unavailable.'], 503);
}

if ($method === 'GET') {
    if ($uid <= 0) {
        nf_json(['signed_in' => false, 'latest_id' => 0, 'items' => []]);
    }
    nf_json(['signed_in' => true] + nf_items($conn, $uid, (int)($_GET['after'] ?? 0)));
}

// Phone app background check and switch-off: the pop-up key, never a session.
if ($action === 'poll') {
    $owner = appnt_user($conn, (string)($_POST['token'] ?? ''));
    if ($owner <= 0) {
        nf_json(['ok' => false, 'error' => 'Pop-ups are turned off for this phone.'], 401);
    }
    nf_json(['ok' => true] + nf_items($conn, $owner, (int)($_POST['after'] ?? 0)));
}
if ($action === 'app_off') {
    appnt_revoke_token($conn, (string)($_POST['token'] ?? ''));
    nf_json(['ok' => true]);
}

// Everything else changes the signed-in person's own settings (the global guard checks CSRF).
if ($uid <= 0) {
    nf_json(['ok' => false, 'error' => 'Sign in first.'], 401);
}

if ($action === 'save') {
    $groups = [];
    foreach (NP_GROUPS as $g => $_) {
        $groups[$g] = [
            'bell' => isset($_POST['bell'][$g]),
            'popup' => isset($_POST['popup'][$g]),
        ];
    }
    $ok = np_save($conn, $uid, isset($_POST['popups_enabled']), $groups);
    $_SESSION[$ok ? 'success' : 'error'] = $ok ? 'Notification settings saved.' : 'Notification settings could not be saved.';
    header('Location: /user-profile#tab-notifications', true, 303);
    exit;
}

if ($action === 'app_on') {
    $token = appnt_create($conn, $uid, (string)($_POST['device_name'] ?? ''));
    if ($token === null) {
        nf_json(['ok' => false, 'error' => 'Pop-ups could not be turned on for this phone.'], 500);
    }
    // Turning pop-ups on for a phone also turns on the master switch.
    $p = np_get($conn, $uid);
    if (!$p['popups']) {
        np_save($conn, $uid, true, $p['groups']);
    }
    // latest_id: the phone starts from now, without popping up older notifications.
    nf_json(['ok' => true, 'token' => $token, 'latest_id' => nf_items($conn, $uid, 0)['latest_id']]);
}

if ($action === 'app_remove') {
    appnt_revoke_id($conn, $uid, (int)($_POST['id'] ?? 0));
    $_SESSION['success'] = 'Pop-ups turned off for that phone.';
    header('Location: /user-profile#tab-notifications', true, 303);
    exit;
}

nf_json(['ok' => false, 'error' => 'Unknown action.'], 400);
