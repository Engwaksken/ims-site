<?php
declare(strict_types=1);

/*
| QuickBooks sign-in: ?start=1 sends an administrator to Intuit, which sends
| them back here with a code. Its address is the app's Redirect URI.
*/

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/quickbooks.php';

check_role(IMS_ADMIN_ROLES);

$userId = (int)($_SESSION['user_id'] ?? 0);
$back = static function (string $type, string $message) use ($userId): never {
    send_notification($userId, $message, $type);
    header('Location: settings?tab=quickbooks');
    exit;
};

if (isset($_GET['start'])) {
    try {
        header('Location: ' . qbo_auth_url($conn));
        exit;
    } catch (Throwable $e) {
        $back('danger', $e->getMessage());
    }
}

$state = $_SESSION['qbo_oauth_state'] ?? null;
unset($_SESSION['qbo_oauth_state']);
if (!is_array($state) || time() - (int)$state['at'] > 900 || !hash_equals((string)$state['value'], (string)($_GET['state'] ?? ''))) {
    $back('danger', 'The QuickBooks sign-in could not be verified. Click Connect to QuickBooks again.');
}
if (!empty($_GET['error'])) {
    $back('danger', $_GET['error'] === 'access_denied' ? 'QuickBooks was not connected: access was not approved.' : 'QuickBooks was not connected. Try again.');
}
$code = (string)($_GET['code'] ?? '');
$realm = (string)($_GET['realmId'] ?? '');
if ($code === '' || !preg_match('/\A\d{5,30}\z/', $realm)) {
    $back('danger', 'QuickBooks did not say which company to connect. Try again.');
}

try {
    $company = qbo_connect($conn, $code, $realm, $userId);
} catch (Throwable $e) {
    error_log('[quickbooks] connect: ' . $e->getMessage());
    $back('danger', 'QuickBooks was not fully connected: ' . $e->getMessage());
}
log_action($userId, 'Connect QuickBooks', 'system_settings', null, $company . ' (' . $realm . ', ' . qbo_setting($conn, 'environment', 'sandbox') . ')');
$back('success', 'Connected to ' . $company . ' in QuickBooks. Finance can now match accounts on the QuickBooks page.');
