<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| The Executive Director's KPIs are private to the Board Chair
|--------------------------------------------------------------------------
| Everyone else's KPIs keep the usual reviewers (kpis.approve and so on).
| The Executive Director's are seen by two people only: the Executive
| Director, and whoever has the role "Board Chair", who approves them.
|
| This is a fixed rule, not a tick on Role Permissions, so granting
| "View any staff member's KPI" (or being a Super Admin) does not open them.
| Every query that lists or counts KPIs adds kpi_private_sql(); every page
| or action on one KPI asks kpi_is_private() first.
*/

require_once __DIR__ . '/roles.php';

if (!defined('BOARD_CHAIR_ROLE')) {
    define('BOARD_CHAIR_ROLE', 'Board Chair');
}
if (!defined('BOARD_CHAIR_KEY')) {
    define('BOARD_CHAIR_KEY', 'board-chair@2026-12-28');
}
// Who may open org-chart.php (the page passes the same list to check_role).
if (!defined('ORG_CHART_ROLES')) {
    define('ORG_CHART_ROLES', array_merge(array_values(array_diff(IMS_STAFF_ROLES, ['Reviewer'])), [BOARD_CHAIR_ROLE]));
}

/** "Executive Director", plus added roles that are the same post under another name. */
function kpi_ed_roles(mysqli $conn): array
{
    $roles = ['Executive Director'];
    foreach (ims_custom_roles($conn) as $name => $row) {
        if ($row['base_role'] === 'Executive Director'
            && preg_match('/executive director|chief executive|\bCEO\b/i', (string)$name)
            && !preg_match('/deputy|assistant|associate/i', (string)$name)) {
            $roles[] = (string)$name;
        }
    }
    return $roles;
}

/** Is the signed-in person the Board Chair? */
function kpi_is_board_chair(): bool
{
    return !empty($_SESSION['user_id'])
        && strcasecmp(trim((string)($_SESSION['role_name'] ?? $_SESSION['role'] ?? '')), BOARD_CHAIR_ROLE) === 0;
}

/** Does this person's KPI go to the Board Chair only? */
function kpi_is_private(mysqli $conn, int $ownerId): bool
{
    static $cache = [];
    if (!isset($cache[$ownerId])) {
        $stmt = $conn->prepare('SELECT role FROM users WHERE user_id = ?');
        $stmt->bind_param('i', $ownerId);
        $stmt->execute();
        $role = (string)($stmt->get_result()->fetch_assoc()['role'] ?? '');
        $stmt->close();
        $cache[$ownerId] = in_array(mb_strtolower($role), array_map('mb_strtolower', kpi_ed_roles($conn)), true);
    }
    return $cache[$ownerId];
}

/**
 * SQL condition (no leading AND) that leaves out the Executive Director's
 * KPIs, except for the Executive Director. $alias is the kpis table's alias.
 */
function kpi_private_sql(mysqli $conn, string $alias = 'k'): string
{
    $me = (int)($_SESSION['user_id'] ?? 0);
    $in = implode(',', array_map(fn($r) => "'" . $conn->real_escape_string($r) . "'", kpi_ed_roles($conn)));
    return "($alias.user_id = $me OR NOT EXISTS (SELECT 1 FROM users kpu WHERE kpu.user_id = $alias.user_id AND kpu.role IN ($in)))";
}

/** Active Board Chair users: user_id, full_name, email. */
function board_chairs(mysqli $conn): array
{
    $role = BOARD_CHAIR_ROLE;
    $stmt = $conn->prepare('SELECT user_id, full_name, email FROM users WHERE is_active = 1 AND role = ? ORDER BY full_name');
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('s', $role);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Give the Board Chair the planning pages in the menu, once (called from
 * sidebar.php after board_chair_seed()). An administrator can remove them again.
 */
function board_chair_seed_planning(mysqli $conn): void
{
    try {
        $key = 'board-chair-planning@2026-12-29';
        $done = $conn->query("SELECT 1 FROM menu_relocations_applied WHERE relocation_key IN ('" . BOARD_CHAIR_KEY . "', '$key')");
        if (!$done || $done->num_rows !== 1) {
            return; // no role yet, or already given
        }
        $given = $conn->query("SELECT 1 FROM menu_relocations_applied WHERE relocation_key = '$key'");
        if ($given->num_rows > 0) {
            return;
        }
        $role = $conn->real_escape_string(BOARD_CHAIR_ROLE);
        $conn->query("INSERT IGNORE INTO menu_role_permissions (menu_id, role) SELECT menu_id, '$role' FROM menu_items WHERE page IN ('board-dashboard', 'plans', 'weekly-plans')");
        $conn->query("INSERT IGNORE INTO menu_relocations_applied (relocation_key) VALUES ('$key')");
    } catch (Throwable $e) {
        error_log('board_chair_seed_planning: ' . $e->getMessage());
    }
}

/**
 * Create the Board Chair role once (called from sidebar.php). It works like
 * Donor/Partner: read-only, outside the staff lists, leave and contracts. It
 * also gets the Executive Director KPIs page and the Org Chart. A role with
 * this name that an administrator made earlier is kept and only given those.
 */
function board_chair_seed(mysqli $conn): void
{
    try {
        $key = BOARD_CHAIR_KEY;
        $check = $conn->prepare('SELECT 1 FROM menu_relocations_applied WHERE relocation_key = ?');
        if (!$check) {
            return;
        }
        $check->bind_param('s', $key);
        $check->execute();
        $applied = (bool)$check->get_result()->fetch_row();
        $check->close();
        if ($applied) {
            return;
        }

        require_once __DIR__ . '/permissions.php';
        if (!ims_roles_ensure_table($conn) || !ims_perm_ensure_tables($conn)) {
            return;
        }
        $role = BOARD_CHAIR_ROLE;
        $base = 'Donor/Partner';
        if (!ims_roles_allow_in_enum($conn, $role) || !ims_roles_allow_in_enum($conn, $role, 'menu_role_permissions')) {
            error_log('board_chair_seed: the database would not accept the role "Board Chair"');
            return;
        }
        if (ims_validate_role_name($conn, $role) === '') {
            $about = "Chair of the board: the only person who sees and approves the Executive Director's KPIs. Keep this role's name.";
            $insert = $conn->prepare('INSERT IGNORE INTO ims_roles (role_name, base_role, description) VALUES (?, ?, ?)');
            $insert->bind_param('sss', $role, $base, $about);
            $insert->execute();
            $insert->close();
            ims_custom_roles($conn, true);
            ims_perm_copy_role($conn, $base, $role);
            ims_menu_copy_role($conn, $base, $role);
        }

        ims_perm_grant_many_for_role($conn, $role, [ims_perm_register($conn, 'org-chart', ORG_CHART_ROLES)]);
        $menu = $conn->prepare("INSERT IGNORE INTO menu_role_permissions (menu_id, role) SELECT menu_id, ? FROM menu_items WHERE page IN ('board-kpis', 'org-chart')");
        $menu->bind_param('s', $role);
        $menu->execute();
        $menu->close();

        $mark = $conn->prepare('INSERT IGNORE INTO menu_relocations_applied (relocation_key) VALUES (?)');
        $mark->bind_param('s', $key);
        $mark->execute();
        $mark->close();
    } catch (Throwable $e) {
        error_log('board_chair_seed: ' . $e->getMessage());
    }
}
