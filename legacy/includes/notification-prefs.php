<?php
declare(strict_types=1);

/*
| Personal notification settings (My Profile > Notifications).
|   - Master switch "Pop-up notifications": off unless the person turns it on (or already had
|     browser push turned on before this existed).
|   - Per group: show in the bell (muted = saved on the Notifications page as already read)
|     and pop up. Approvals and Safeguarding always show in the bell.
| Pop-ups reach: open pages (js/notify-popup.js), browsers/installed site with push turned on
| (web-push.php), and the phone app (notification-feed, background check).
| Used by notify_user() in security.php; anything missing here falls back to "show, no pop-up".
*/

/** group => [label, description, can_mute_bell] */
const NP_GROUPS = [
    'approvals'    => ['Approvals & requests', 'Vouchers, requisitions, procurement, leave, e-signatures, activity requests, application communications', false],
    'tasks'        => ['Tasks & work', 'Tasks, portfolio, KPIs, monthly reports, appraisals, IT support', true],
    'hr'           => ['HR', 'Policies, contracts, reminders, recruitment and interviews, employee profile', true],
    'applications' => ['Applications & reviews', 'Applications assigned to you to review', true],
    'events'       => ['Events & appointments', 'Appointments, hub events, event registrations', true],
    'safeguarding' => ['Safeguarding', 'Safeguarding cases', false],
    'security'     => ['Security alerts', 'New or changed program files on the server (administrators only)', false],
    'greetings'    => ['Birthday and holiday messages', 'Birthday wishes, public holidays and other greetings. Turn off "Show in bell" to stop them completely, emails too', true],
    'other'        => ['Everything else', 'System messages and anything not listed above', true],
];

/** reference_type (see notification-links.php) => group */
const NP_TYPE_GROUP = [
    'fin_refund' => 'approvals', 'fin_purchase' => 'approvals', 'fin_concept' => 'approvals', 'fin_refund_talk' => 'approvals', 'fin_purchase_talk' => 'approvals', 'fin_concept_talk' => 'approvals',
    'attendance' => 'hr', 'attendance_advice' => 'approvals', 'attendance_correction' => 'approvals', 'attendance_import' => 'hr',
    'payment_voucher' => 'approvals', 'requisition' => 'approvals', 'asset_request' => 'approvals',
    'purchase_request' => 'approvals', 'activity_event_request' => 'approvals', 'esign' => 'approvals',
    'account_deletion' => 'approvals', 'leave' => 'approvals', 'app_comm_batch' => 'approvals', 'app_comm_scope' => 'approvals',
    'employee_task' => 'tasks', 'portfolio' => 'tasks', 'kpi' => 'tasks', 'monthly_report' => 'tasks',
    'monthly_report_home' => 'tasks', 'monthly_report_team' => 'tasks', 'performance_appraisal' => 'tasks',
    'pm_week' => 'tasks', 'pm_week_home' => 'tasks', 'pm_week_team' => 'tasks', 'pm_dashboard' => 'tasks', 'pm_action' => 'tasks', 'pm_round' => 'tasks', 'pm_plan' => 'approvals', 'pm_change' => 'approvals',
    'it_support' => 'tasks', 'enquiry' => 'tasks', 'figures_funding' => 'tasks', 'figures_risks' => 'tasks', 'figures_finance' => 'tasks',
    'hr_policy' => 'hr', 'hr_reminder' => 'hr', 'hr_contract' => 'hr', 'hr_interview' => 'hr',
    'hr_recruitment' => 'hr', 'job_application' => 'hr', 'employee_profile' => 'hr',
    'application_review' => 'applications',
    'appointment' => 'events', 'hub_event' => 'events', 'event_registration' => 'events',
    'safeguarding_case' => 'safeguarding',
    'greeting' => 'greetings',
    'file_watch' => 'security',
];

function np_group_for(?string $referenceType): string
{
    return NP_TYPE_GROUP[(string)$referenceType] ?? 'other';
}

function np_ensure_table(mysqli $conn): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        $ok = (bool)$conn->query("CREATE TABLE IF NOT EXISTS notification_prefs (
            user_id INT NOT NULL PRIMARY KEY,
            popups_enabled TINYINT(1) NOT NULL DEFAULT 0,
            prefs TEXT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('notification_prefs table: ' . $e->getMessage());
        $ok = false;
    }
    return $ok;
}

/** ['popups' => bool, 'groups' => [group => ['bell' => bool, 'popup' => bool]], 'saved' => bool] */
function np_get(mysqli $conn, int $userId, bool $fresh = false): array
{
    static $cache = [];
    if (isset($cache[$userId]) && !$fresh) {
        return $cache[$userId];
    }
    $groups = [];
    foreach (NP_GROUPS as $g => $_) {
        $groups[$g] = ['bell' => true, 'popup' => true];
    }
    $out = ['popups' => false, 'groups' => $groups, 'saved' => false];
    if ($userId <= 0 || !np_ensure_table($conn)) {
        return $out;
    }
    try {
        $stmt = $conn->prepare('SELECT popups_enabled, prefs FROM notification_prefs WHERE user_id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            $out['saved'] = true;
            $out['popups'] = (int)$row['popups_enabled'] === 1;
            $stored = json_decode((string)($row['prefs'] ?? ''), true);
            foreach (is_array($stored) ? $stored : [] as $g => $v) {
                if (isset($groups[$g]) && is_array($v)) {
                    $out['groups'][$g] = [
                        'bell' => NP_GROUPS[$g][2] ? !empty($v['bell']) : true,
                        'popup' => !empty($v['popup']),
                    ];
                }
            }
            return $cache[$userId] = $out;
        }
    } catch (Throwable $e) {
        // no settings table: fall through to the default below
    }
    // Nothing saved: turning on browser push before this setting existed was the opt-in.
    // Not kept between calls, so a device turned on later in this request counts.
    unset($cache[$userId]);
    try {
        $res = $conn->query('SELECT 1 FROM push_subscriptions WHERE user_id = ' . (int)$userId . ' LIMIT 1');
        $out['popups'] = $res instanceof mysqli_result && $res->num_rows > 0;
    } catch (Throwable $e) {
        $out['popups'] = false;
    }
    return $out;
}

/** Save from the profile form: $popups master switch, $groups [group => ['bell'=>bool,'popup'=>bool]]. */
function np_save(mysqli $conn, int $userId, bool $popups, array $groups): bool
{
    if ($userId <= 0 || !np_ensure_table($conn)) {
        return false;
    }
    $clean = [];
    foreach (NP_GROUPS as $g => [, , $canMute]) {
        $clean[$g] = [
            'bell' => $canMute ? !empty($groups[$g]['bell']) : true,
            'popup' => !empty($groups[$g]['popup']),
        ];
    }
    $json = json_encode($clean, JSON_UNESCAPED_SLASHES);
    $on = $popups ? 1 : 0;
    $stmt = $conn->prepare('INSERT INTO notification_prefs (user_id, popups_enabled, prefs) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE popups_enabled = VALUES(popups_enabled), prefs = VALUES(prefs)');
    $stmt->bind_param('iis', $userId, $on, $json);
    $ok = $stmt->execute();
    $stmt->close();
    np_get($conn, $userId, true); // later checks in this request see the new settings
    return $ok;
}

/** False when the person muted this group in the bell (the notification is then saved as read). */
function np_shows_in_bell(mysqli $conn, int $userId, ?string $referenceType): bool
{
    $g = np_group_for($referenceType);
    return np_get($conn, $userId)['groups'][$g]['bell'] ?? true;
}

/** True when this notification should pop up for the person (master switch and group both on). */
function np_popup_allowed(mysqli $conn, int $userId, ?string $referenceType): bool
{
    $p = np_get($conn, $userId);
    $g = np_group_for($referenceType);
    return $p['popups'] && ($p['groups'][$g]['popup'] ?? false) && ($p['groups'][$g]['bell'] ?? true);
}

/** Groups (as reference types) that pop up for the person, for the feed query; null = none. */
function np_popup_types(mysqli $conn, int $userId): ?array
{
    $p = np_get($conn, $userId);
    if (!$p['popups']) {
        return null;
    }
    $groups = array_keys(array_filter($p['groups'], static fn($v) => $v['popup'] && $v['bell']));
    return $groups;
}
