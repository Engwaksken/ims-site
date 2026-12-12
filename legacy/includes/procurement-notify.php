<?php
declare(strict_types=1);

/*
 * Bell notifications for asset and purchase requests (emails are sent
 * separately). New requests go to everyone whose role may process them, as set
 * under Role Permissions; decisions go to the person who asked.
 * A notification problem never stops the request itself.
 */

/** Same names and default roles as the checks on the Procurement and Assets pages. */
const PRN_KINDS = [
    'asset_request'    => ['permission' => 'assets.manage', 'label' => 'Asset request', 'prefix' => 'REQ-'],
    'purchase_request' => ['permission' => 'procurement.manage', 'label' => 'Purchase request', 'prefix' => 'PROC-'],
];
const PRN_DEFAULT_ROLES = ['Administrator', 'Operations/Admin', 'Accountant', 'Procurement Officer'];

/** Active users who can process this kind of request. @return list<int> */
function prn_managers(mysqli $conn, string $permission): array
{
    $roles = PRN_DEFAULT_ROLES;
    if (function_exists('ims_perm_ensure_tables') && ims_perm_ensure_tables($conn)) {
        $key = ims_action_key($permission);
        if (isset(ims_perm_registry($conn)[$key])) {
            $stmt = $conn->prepare('SELECT role_name FROM ims_role_permissions WHERE perm_key = ?');
            $stmt->bind_param('s', $key);
            $stmt->execute();
            $roles = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'role_name');
            $stmt->close();
        } else {
            $roles = ims_perm_default_grantees($conn, PRN_DEFAULT_ROLES);
        }
    }
    if (!$roles) {
        return [];
    }

    $stmt = $conn->prepare("SELECT user_id FROM users WHERE (is_active = 1 OR status = 'Active') AND role IN (" . implode(',', array_fill(0, count($roles), '?')) . ')');
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param(str_repeat('s', count($roles)), ...$roles);
    $stmt->execute();
    $ids = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'user_id'));
    $stmt->close();

    return $ids;
}

/** A request was sent, or changed while it waits for a decision. $message replaces the standard text. */
function prn_submitted(mysqli $conn, string $kind, int $requestId, string $item, int $byUserId, string $urgency = '', string $message = '', bool $changed = false): void
{
    try {
        $k = PRN_KINDS[$kind];
        if ($message === '') {
            $who = 'A staff member';
            $stmt = $conn->prepare('SELECT full_name FROM users WHERE user_id = ?');
            if ($stmt) {
                $stmt->bind_param('i', $byUserId);
                $stmt->execute();
                $who = (string)($stmt->get_result()->fetch_row()[0] ?? '') ?: $who;
                $stmt->close();
            }
            $message = $who . ($changed ? ' changed the request for "' : ' asked for "') . $item . '" (' . prn_ref($kind, $requestId) . ($urgency !== '' ? ', ' . strtolower($urgency) . ' urgency' : '') . ').';
        }
        foreach (prn_managers($conn, $k['permission']) as $userId) {
            if ($userId !== $byUserId) {
                notify_user($userId, $k['label'] . ' to review', $message, 'info', $requestId, $kind);
            }
        }
    } catch (Throwable $e) {
        error_log('[procurement-notify] ' . $e->getMessage());
    }
}

/** The request was approved or rejected. */
function prn_decided(string $kind, int $requestId, string $item, int $requesterId, int $byUserId, bool $approved, string $note = ''): void
{
    if ($requesterId === $byUserId) {
        return;
    }
    try {
        notify_user(
            $requesterId,
            PRN_KINDS[$kind]['label'] . ($approved ? ' approved' : ' rejected'),
            'Your request for "' . $item . '" (' . prn_ref($kind, $requestId) . ') was ' . ($approved ? 'approved.' : 'rejected.')
                . (trim($note) !== '' ? ($approved ? ' Comment: ' : ' Reason: ') . trim($note) : ''),
            $approved ? 'success' : 'warning',
            $requestId,
            $kind
        );
    } catch (Throwable $e) {
        error_log('[procurement-notify] ' . $e->getMessage());
    }
}

function prn_ref(string $kind, int $requestId): string
{
    return PRN_KINDS[$kind]['prefix'] . str_pad((string)$requestId, 5, '0', STR_PAD_LEFT);
}
