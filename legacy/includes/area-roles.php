<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Safeguarding and Communications roles
|--------------------------------------------------------------------------
| MEAL and IT already have built-in roles (MEAL Lead, IT Officer). These
| added roles (see includes/roles.php) cover the Safeguarding and
| Communications sidebar sections. Each works like "Staff", starts with
| Staff's page access and menu, and is also given:
|   actions  ims_allowed() permission names
|   pages    [file, the roles that file passes to check_role()]: page access
|   menu     sidebar entries (page slugs), when they exist
|
| Created once (key AREA_ROLES_KEY in menu_relocations_applied). A role
| that already exists, e.g. one an administrator added by hand, is left
| alone. After that, User Permissions / Role Permissions / Menu Permissions
| stay in control. Bump the key to create roles added to the list later.
*/

if (!defined('AREA_ROLES_KEY')) {
    define('AREA_ROLES_KEY', 'area-roles@2026-12-18');
}
// Grants for the Safeguarding and Communications tracker pages, applied once
// to the roles above that exist (also when they were created earlier).
if (!defined('AREA_MODULES_KEY')) {
    define('AREA_MODULES_KEY', 'area-modules@2026-12-18');
}

if (!function_exists('ims_area_module_grants')) {
    /** role => ims_allowed permission names for safeguarding.php / communications-tracker.php. */
    function ims_area_module_grants(): array
    {
        $commsTeam = ['comms_tracker.view', 'comms_tracker.manage'];
        return [
            'Safeguarding Lead'         => ['safeguarding.view', 'safeguarding.view_all', 'safeguarding.manage', 'safeguarding.trainings'],
            'Safeguarding Officer'      => ['safeguarding.view', 'safeguarding.view_all', 'safeguarding.manage', 'safeguarding.trainings'],
            'Safeguarding Focal Person' => ['safeguarding.view'],
            'Communications Lead'       => array_merge($commsTeam, ['comms_tracker.delete', 'greetings.manage']),
            'Communications Officer'    => $commsTeam,
            'Social Media Officer'      => $commsTeam,
            'Media and Content Officer' => $commsTeam,
        ];
    }
}

if (!function_exists('ims_area_roles')) {
    function ims_area_roles(): array
    {
        // Keep in step with EVENT_OUTREACH_ROLES in event-outreach.php.
        $outreach = ['event-outreach', ['Administrator', 'Programs Lead', 'MEAL Lead', 'Operations/Admin', 'Project Officer', 'Program Director', 'Program Manager', 'Program Officer']];
        $safeguardingMenu = ['safeguarding', 'submit-feedback', 'my-feedback', 'view-feedback', 'respond-feedback', 'manage_risk_ratings', 'risk_rating', 'risk_ratings_report'];
        $commsMenu = ['communications-tracker', 'application-communications', 'event-outreach', 'events'];

        return [
            'Safeguarding Lead' => [
                'description' => 'Designated safeguarding lead: handles concerns and complaints, safeguarding risk ratings and their reports.',
                'actions' => ['feedback.view_all', 'feedback.respond', 'risk_ratings.view', 'risk_ratings.edit', 'risk_ratings.report'],
                'pages' => [],
                'menu' => $safeguardingMenu,
            ],
            'Safeguarding Officer' => [
                'description' => 'Follows up safeguarding concerns and complaints and keeps risk ratings up to date.',
                'actions' => ['feedback.view_all', 'feedback.respond', 'risk_ratings.view', 'risk_ratings.edit'],
                'pages' => [],
                'menu' => $safeguardingMenu,
            ],
            'Safeguarding Focal Person' => [
                'description' => 'Safeguarding contact for a project or hub: sees concerns and risk ratings and refers cases to the lead.',
                'actions' => ['feedback.view_all', 'risk_ratings.view'],
                'pages' => [],
                'menu' => ['safeguarding', 'submit-feedback', 'my-feedback', 'view-feedback', 'manage_risk_ratings'],
            ],
            'Communications Lead' => [
                'description' => 'Leads communications: approves applicant decision messages, event invitations and thank-you messages.',
                'actions' => ['applications.comms_view', 'applications.comms_approve'],
                'pages' => [$outreach],
                'menu' => array_merge($commsMenu, ['greetings']),
            ],
            'Communications Officer' => [
                'description' => 'Prepares applicant decision messages, event invitations and thank-you messages.',
                'actions' => ['applications.comms_view', 'applications.comms_prepare'],
                'pages' => [$outreach],
                'menu' => $commsMenu,
            ],
            'Social Media Officer' => [
                'description' => 'Runs social media and online channels; sends event invitations and thank-you messages.',
                'actions' => ['applications.comms_view'],
                'pages' => [$outreach],
                'menu' => $commsMenu,
            ],
            'Media and Content Officer' => [
                'description' => 'Photos, videos, stories and publications from programmes and events.',
                'actions' => ['applications.comms_view'],
                'pages' => [$outreach],
                'menu' => $commsMenu,
            ],
        ];
    }
}

if (!function_exists('ims_apply_area_roles')) {
    function ims_apply_area_roles(mysqli $conn): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        try {
            // Table created by ims_apply_menu_hr_group(), which runs first.
            $key = AREA_ROLES_KEY;
            $check = $conn->prepare('SELECT 1 FROM menu_relocations_applied WHERE relocation_key = ?');
            if (!$check) {
                return;
            }
            $check->bind_param('s', $key);
            $check->execute();
            $applied = (bool)$check->get_result()->fetch_row();
            $check->close();
            if ($applied) {
                ims_apply_area_module_grants($conn);
                return;   // the usual case
            }

            require_once __DIR__ . '/roles.php';
            require_once __DIR__ . '/permissions.php';
            if (!ims_roles_ensure_table($conn) || !ims_perm_ensure_tables($conn)) {
                return;
            }

            $base = 'Staff';
            $insert = $conn->prepare('INSERT IGNORE INTO ims_roles (role_name, base_role, description) VALUES (?, ?, ?)');
            $find = $conn->prepare('SELECT menu_id FROM menu_items WHERE page IN (?, ?)');
            $grantMenu = $conn->prepare('INSERT IGNORE INTO menu_role_permissions (menu_id, role) VALUES (?, ?)');
            if (!$insert || !$find || !$grantMenu) {
                return;
            }

            foreach (ims_area_roles() as $role => $spec) {
                if (ims_validate_role_name($conn, $role) !== '') {
                    continue;   // already exists (or not allowed): leave it as configured
                }
                if (!ims_roles_allow_in_enum($conn, $role) || !ims_roles_allow_in_enum($conn, $role, 'menu_role_permissions')) {
                    error_log("ims_apply_area_roles: the database would not accept the role \"{$role}\"");
                    continue;
                }
                $insert->bind_param('sss', $role, $base, $spec['description']);
                $insert->execute();
                if ($insert->affected_rows !== 1) {
                    continue;
                }
                ims_custom_roles($conn, true);

                // Staff's page access and menu, then the extras.
                ims_perm_copy_role($conn, $base, $role);
                ims_menu_copy_role($conn, $base, $role);

                $keys = array_map('ims_action_key', $spec['actions']);
                foreach ($spec['pages'] as [$file, $codeRoles]) {
                    $keys[] = ims_perm_register($conn, $file, $codeRoles);
                }
                ims_perm_grant_many_for_role($conn, $role, $keys);

                foreach ($spec['menu'] as $page) {
                    $withExtension = $page . '.php';
                    $find->bind_param('ss', $page, $withExtension);
                    $find->execute();
                    foreach ($find->get_result()->fetch_all(MYSQLI_NUM) as [$menuId]) {
                        $menuId = (int)$menuId;
                        $grantMenu->bind_param('is', $menuId, $role);
                        $grantMenu->execute();
                    }
                }
            }
            $insert->close();
            $find->close();
            $grantMenu->close();

            $mark = $conn->prepare('INSERT IGNORE INTO menu_relocations_applied (relocation_key) VALUES (?)');
            if ($mark) {
                $mark->bind_param('s', $key);
                $mark->execute();
                $mark->close();
            }
            ims_apply_area_module_grants($conn);
        } catch (Throwable $e) {
            error_log('ims_apply_area_roles: ' . $e->getMessage());
        }
    }
}

if (!function_exists('ims_apply_area_module_grants')) {
    function ims_apply_area_module_grants(mysqli $conn): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        try {
            $key = AREA_MODULES_KEY;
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

            require_once __DIR__ . '/roles.php';
            require_once __DIR__ . '/permissions.php';
            if (!ims_perm_ensure_tables($conn)) {
                return;
            }
            $existing = ims_custom_roles($conn, true);
            foreach (ims_area_module_grants() as $role => $actions) {
                if (isset($existing[$role])) {
                    ims_perm_grant_many_for_role($conn, $role, array_map('ims_action_key', $actions));
                }
            }

            $mark = $conn->prepare('INSERT IGNORE INTO menu_relocations_applied (relocation_key) VALUES (?)');
            if ($mark) {
                $mark->bind_param('s', $key);
                $mark->execute();
                $mark->close();
            }
        } catch (Throwable $e) {
            error_log('ims_apply_area_module_grants: ' . $e->getMessage());
        }
    }
}

/** The Communications Lead answers enquiries and writes the automatic replies (given once). */
function ims_apply_enquiries_access(mysqli $conn): void
{
    $key = 'enquiries-communications-lead@2026-12-29';
    try {
        $check = $conn->query("SELECT 1 FROM menu_relocations_applied WHERE relocation_key = '$key'");
        if (!$check || $check->fetch_row()) {
            return;
        }
        require_once __DIR__ . '/roles.php';
        require_once __DIR__ . '/permissions.php';
        $role = 'Communications Lead';
        if (!ims_perm_ensure_tables($conn) || !isset(ims_custom_roles($conn, true)[$role])) {
            return;
        }
        $keys = [
            ims_perm_register($conn, 'includes/enquiries', ['Administrator', 'Operations/Admin'], ims_action_key('enquiries.manage'), 'Read, assign and answer every enquiry'),
            ims_perm_register($conn, 'includes/enquiry-replies', ['Administrator', 'Operations/Admin', 'Communications Lead'], ims_action_key('enquiries.auto_replies'), 'Write automatic replies and saved answers for enquiries, and see response times'),
        ];
        ims_perm_grant_many_for_role($conn, $role, $keys);
        $conn->query("INSERT IGNORE INTO menu_role_permissions (menu_id, role) SELECT menu_id, '$role' FROM menu_items WHERE page IN ('enquiries', 'enquiries.php')");
        $conn->query("INSERT IGNORE INTO menu_relocations_applied (relocation_key) VALUES ('$key')");
    } catch (Throwable $x) {
        error_log('ims_apply_enquiries_access: ' . $x->getMessage());
    }
}

/**
 * Organization figures (org-dashboards.php): Finance enters fundraising and finance; Operations,
 * the Safeguarding Officer and administrators enter risks. Applied once; Role Permissions stays
 * in control afterwards.
 */
function ims_apply_figure_owners(mysqli $conn): void
{
    $key = 'organization-figure-owners-2@2026-12-29';
    try {
        $check = $conn->query("SELECT 1 FROM menu_relocations_applied WHERE relocation_key = '$key'");
        if (!$check || $check->fetch_row()) {
            return;
        }
        require_once __DIR__ . '/roles.php';
        require_once __DIR__ . '/permissions.php';
        if (!ims_perm_ensure_tables($conn)) {
            return;
        }
        $before = ims_perm_default_grantees($conn, ['Administrator', 'Executive Director', 'Program Director']);
        $take = $conn->prepare('DELETE FROM ims_role_permissions WHERE perm_key = ? AND role_name = ?');
        $defaults = $conn->prepare('UPDATE ims_permissions SET default_roles = ? WHERE perm_key = ?'); // used by "reset to defaults"
        foreach ([
            'performance.funding_edit' => [['Finance', 'Accountant'], 'Keep the fundraising pipeline'],
            'performance.risks_edit' => [['Operations/Admin', 'Safeguarding Officer', 'Administrator'], 'Keep the risk register'],
            'performance.finance_edit' => [['Finance', 'Accountant'], 'Keep the monthly income, spending and reserves figures'],
        ] as $permission => [$owners, $label]) {
            $perm = ims_perm_register($conn, 'includes/org-dashboards', $owners, ims_action_key($permission), $label);
            $json = json_encode($owners, JSON_UNESCAPED_SLASHES);
            $defaults->bind_param('ss', $json, $perm);
            $defaults->execute();
            $now = ims_perm_default_grantees($conn, $owners);
            foreach (array_diff($before, $now) as $role) {
                $take->bind_param('ss', $perm, $role);
                $take->execute();
            }
            ims_perm_grant_many($conn, $perm, $now);
        }
        // The menu entry follows.
        $menu = "SELECT menu_id FROM menu_items WHERE page IN ('organization-figures', 'organization-figures.php')";
        $add = $conn->prepare("INSERT IGNORE INTO menu_role_permissions (menu_id, role) SELECT menu_id, ? FROM ($menu) m");
        $drop = $conn->prepare("DELETE FROM menu_role_permissions WHERE role = ? AND menu_id IN ($menu)");
        foreach ([[$add, 'Safeguarding Officer'], [$drop, 'Program Director']] as [$change, $of]) {
            foreach (ims_perm_default_grantees($conn, [$of]) as $role) {
                $change->bind_param('s', $role);
                $change->execute();
            }
        }
        $conn->query("INSERT IGNORE INTO menu_relocations_applied (relocation_key) VALUES ('$key')");
    } catch (Throwable $x) {
        error_log('ims_apply_figure_owners: ' . $x->getMessage());
    }
}
