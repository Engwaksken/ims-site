<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Default sidebar entries for staff modules
|--------------------------------------------------------------------------
| Modules added after the original menu seed (Appointments, IT Support, HR) used
| to appear only once their migration SQL had been run. sidebar.php calls
| ims_ensure_default_menu_items() so a missing entry is created on the fly
| and granted to every staff role, including admin-added roles based on a
| staff role. Entries that already exist are left as configured in Menu
| Permissions; one with no role at all is granted to staff again.
| Costs one indexed SELECT per page view once the entries exist.
*/

if (!function_exists('ims_default_menu_items')) {
    function ims_default_menu_items(): array
    {
        return [
            'requisitions' => ['icon' => 'fa-money-bill-wave', 'label' => 'Petty Cash', 'category' => 'General', 'sort_order' => 5],
            'staff-refunds' => ['icon' => 'fa-hand-holding-dollar', 'label' => 'Staff Refunds', 'category' => 'General', 'sort_order' => 6, 'roles' => array_values(array_diff(IMS_STAFF_ROLES, ['Reviewer']))],
            'staff-attendance' => ['icon' => 'fa-user-clock', 'label' => 'Staff Attendance', 'category' => 'HR', 'sort_order' => 4, 'roles' => array_values(array_diff(IMS_STAFF_ROLES, ['Reviewer']))],
            'finance-approvals' => ['icon' => 'fa-stamp', 'label' => 'Finance Approvals', 'category' => 'Finance', 'sort_order' => 1, 'roles' => ['Administrator', 'Finance', 'Accountant', 'Executive Director']],
            'appointments' => ['icon' => 'fa-handshake', 'label' => 'Appointments', 'category' => 'Operations', 'sort_order' => 16],
            'guest-bookings' => ['icon' => 'fa-user-clock', 'label' => 'Guest Bookings', 'category' => 'Operations', 'sort_order' => 17, 'roles' => ['Administrator', 'Operations/Admin', 'Finance', 'Accountant']],
            'enquiries' => ['icon' => 'fa-circle-question', 'label' => 'Enquiries', 'category' => 'Operations', 'sort_order' => 17, 'roles' => ['Administrator', 'Operations/Admin', 'Communications Lead']],
            'budget-vs-actual' => ['icon' => 'fa-scale-balanced', 'label' => 'Budget vs Actual', 'category' => 'Finance', 'sort_order' => 6, 'roles' => ['Administrator', 'Finance', 'Accountant', 'Executive Director']],
            'quickbooks' => ['icon' => 'fa-file-invoice-dollar', 'label' => 'QuickBooks', 'category' => 'Finance', 'sort_order' => 31, 'roles' => ['Administrator', 'Finance', 'Accountant']],
            'payment-details' => ['icon' => 'fa-building-columns', 'label' => 'Payment Details', 'category' => 'Finance', 'sort_order' => 30, 'roles' => ['Administrator', 'Finance', 'Accountant']],
            'it-support' => ['icon' => 'fa-screwdriver-wrench', 'label' => 'IT Support', 'category' => 'IT', 'sort_order' => 17],
            'esign' => ['icon' => 'fa-file-signature', 'label' => 'E-Signatures', 'category' => 'Operations', 'sort_order' => 18],
            'portfolio' => ['icon' => 'fa-diagram-project', 'label' => 'Projects & Programs Dashboard', 'category' => 'Programs', 'sort_order' => 1],
            // 'roles': granted only to these roles instead of every staff role.
            'management-report' => ['icon' => 'fa-file-lines', 'label' => 'Management Report', 'category' => 'Programs', 'sort_order' => 2, 'roles' => ['Administrator', 'Executive Director', 'Program Director', 'Programs Lead', 'HR', 'MEAL Lead']],
            'enterprise-data' => ['icon' => 'fa-building', 'label' => 'Enterprise Data', 'category' => 'Programs', 'sort_order' => 3, 'roles' => ['Administrator', 'Executive Director', 'Program Director', 'Programs Lead', 'MEAL Lead', 'Program Manager', 'Program Officer', 'Project Officer', 'Operations/Admin', 'Staff']],
            // Every staff member can report (anonymously) and check a report.
            'report-concern' => ['icon' => 'fa-hand-holding-heart', 'label' => 'Report a Concern', 'category' => 'Safeguarding', 'sort_order' => 0],
            'safeguarding' => ['icon' => 'fa-shield-heart', 'label' => 'Safeguarding Cases & Trainings', 'category' => 'Safeguarding', 'sort_order' => 1, 'roles' => ['Administrator', 'Executive Director', 'Safeguarding Lead', 'Safeguarding Officer', 'Safeguarding Focal Person']],
            'communications-tracker' => ['icon' => 'fa-bullhorn', 'label' => 'Communications Tracker', 'category' => 'Communications', 'sort_order' => 1, 'roles' => ['Administrator', 'Executive Director', 'Programs Lead', 'Program Director', 'Communications Lead', 'Communications Officer', 'Social Media Officer', 'Media and Content Officer']],
            'greetings' => ['icon' => 'fa-cake-candles', 'label' => 'Birthday & Holiday Messages', 'category' => 'Communications', 'sort_order' => 2, 'roles' => ['Administrator', 'HR', 'Communications Lead']],
            // HR section (see ims_menu_hr_group(), which also moves older entries here).
            'hr-directory' => ['icon' => 'fa-address-book', 'label' => 'HR Directory', 'category' => 'HR', 'sort_order' => 1],
            'org-chart' => ['icon' => 'fa-sitemap', 'label' => 'Org Chart', 'category' => 'HR', 'sort_order' => 1, 'roles' => array_values(array_diff(IMS_STAFF_ROLES, ['Reviewer']))],
            // Granted by board_chair_seed() (kpi-privacy.php).
            'board-kpis' => ['icon' => 'fa-user-shield', 'label' => 'Executive Director KPIs', 'category' => 'HR', 'sort_order' => 5, 'roles' => ['Board Chair']],
            'my-profile' => ['icon' => 'fa-id-badge', 'label' => 'My Employee Profile', 'category' => 'HR', 'sort_order' => 2],
            'my-hr' => ['icon' => 'fa-id-card-clip', 'label' => 'My HR Docs', 'category' => 'HR', 'sort_order' => 3],
            'leave' => ['icon' => 'fa-umbrella-beach', 'label' => 'Leave', 'category' => 'HR', 'sort_order' => 4],
            'my-kpis' => ['icon' => 'fa-bullseye', 'label' => 'My KPIs', 'category' => 'HR', 'sort_order' => 5],
            'monthly-reports' => ['icon' => 'fa-file-pen', 'label' => 'Monthly Reports', 'category' => 'HR', 'sort_order' => 5],
            // The page shows each person only the plans they may read (includes/performance.php).
            'plans' => ['icon' => 'fa-compass', 'label' => 'Strategic & Work Plans', 'category' => 'HR', 'sort_order' => 4, 'roles' => array_merge(array_values(array_diff(IMS_STAFF_ROLES, ['Reviewer'])), ['Board Chair'])],
            'weekly-plans' => ['icon' => 'fa-calendar-week', 'label' => 'Weekly Plans & Reports', 'category' => 'HR', 'sort_order' => 5, 'roles' => array_merge(array_values(array_diff(IMS_STAFF_ROLES, ['Reviewer'])), ['Board Chair'])],
            'team-performance' => ['icon' => 'fa-users-line', 'label' => 'Team Performance', 'category' => 'HR', 'sort_order' => 6, 'roles' => array_values(array_diff(IMS_STAFF_ROLES, ['Reviewer']))],
            'executive-dashboard' => ['icon' => 'fa-gauge-high', 'label' => 'Executive Dashboard', 'category' => 'HR', 'sort_order' => 1, 'roles' => ['Administrator', 'Executive Director']],
            'board-dashboard' => ['icon' => 'fa-landmark', 'label' => 'Board Dashboard', 'category' => 'HR', 'sort_order' => 2, 'roles' => ['Administrator', 'Executive Director', 'Board Chair']],
            'action-tracker' => ['icon' => 'fa-list-check', 'label' => 'Action Tracker', 'category' => 'HR', 'sort_order' => 6, 'roles' => array_values(array_diff(IMS_STAFF_ROLES, ['Reviewer']))],
            'quarterly-appraisals' => ['icon' => 'fa-clipboard-check', 'label' => 'Quarterly Appraisals', 'category' => 'HR', 'sort_order' => 7, 'roles' => array_values(array_diff(IMS_STAFF_ROLES, ['Reviewer']))],
            'organization-figures' => ['icon' => 'fa-building-columns', 'label' => 'Organization Figures', 'category' => 'HR', 'sort_order' => 8, 'roles' => ['Administrator', 'Executive Director', 'Operations/Admin', 'Safeguarding Officer', 'Finance', 'Accountant']],
            'my-appraisals' => ['icon' => 'fa-clipboard-check', 'label' => 'My Appraisals', 'category' => 'HR', 'sort_order' => 6],
            'kpi-management' => ['icon' => 'fa-list-check', 'label' => 'KPI Management', 'category' => 'HR', 'sort_order' => 20, 'roles' => ['Administrator', 'Programs Lead', 'MEAL Lead', 'Operations/Admin', 'HR']],
            'hr-operations' => ['icon' => 'fa-people-roof', 'label' => 'HR Operations', 'category' => 'HR', 'sort_order' => 21, 'roles' => ['Administrator', 'HR']],
            'recruitment' => ['icon' => 'fa-user-check', 'label' => 'Recruitment', 'category' => 'HR', 'sort_order' => 22, 'roles' => ['Administrator', 'HR']],
            'departments' => ['icon' => 'fa-sitemap', 'label' => 'Departments', 'category' => 'HR', 'sort_order' => 24, 'roles' => ['Administrator', 'HR']],
            'employee-reports' => ['icon' => 'fa-chart-column', 'label' => 'Employee Reports', 'category' => 'HR', 'sort_order' => 25, 'roles' => ['Administrator', 'Programs Lead', 'HR']],
        ];
    }
}

if (!function_exists('ims_ensure_default_menu_items')) {
    function ims_ensure_default_menu_items(mysqli $conn): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $defaults = ims_default_menu_items();
        $pages = [];
        foreach (array_keys($defaults) as $page) {
            $pages[] = $page;
            $pages[] = $page . '.php';
        }

        try {
            $marks = implode(',', array_fill(0, count($pages), '?'));
            $stmt = $conn->prepare(
                "SELECT mi.menu_id, mi.page, COUNT(mrp.menu_id) AS grants
                 FROM menu_items mi
                 LEFT JOIN menu_role_permissions mrp ON mrp.menu_id = mi.menu_id
                 WHERE mi.page IN ($marks)
                 GROUP BY mi.menu_id, mi.page"
            );
            if (!$stmt) {
                return;
            }
            $stmt->bind_param(str_repeat('s', count($pages)), ...$pages);
            $stmt->execute();
            $existing = [];
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $existing[(string)preg_replace('/\.php$/', '', (string)$row['page'])] = $row;
            }
            $stmt->close();

            // Pages replaced by a default entry: hide their old sidebar row once
            // (employees-list = old Employee Directory, now hr-directory).
            if (isset($existing['hr-directory'])) {
                $conn->query("UPDATE menu_items SET is_active = 0 WHERE page IN ('employees-list', 'employees-list.php') AND is_active = 1");
            }
            // Older "Department Management" rows pointed at pages that never
            // existed; their paths now open Departments, so keep one entry.
            if (isset($existing['departments'])) {
                $conn->query("UPDATE menu_items SET is_active = 0 WHERE page IN ('manage-departments', 'manage-departments.php', 'department-management', 'department-management.php', 'manage_departments', 'manage_departments.php') AND is_active = 1");
            }

            $grantTo = [];   // menu_id => page
            foreach ($defaults as $page => $item) {
                if (isset($existing[$page])) {
                    if ((int)$existing[$page]['grants'] === 0) {
                        $grantTo[(int)$existing[$page]['menu_id']] = $page;
                    }
                    continue;
                }
                $insert = $conn->prepare('INSERT INTO menu_items (page, icon, label, category, sort_order, is_active) VALUES (?, ?, ?, ?, ?, 1)');
                if (!$insert) {
                    continue;
                }
                $insert->bind_param('ssssi', $page, $item['icon'], $item['label'], $item['category'], $item['sort_order']);
                $insert->execute();
                $grantTo[(int)$insert->insert_id] = $page;
                $insert->close();
            }

            if (!$grantTo) {
                return;
            }

            $roles = ims_default_menu_roles($conn);
            $grant = $conn->prepare('INSERT IGNORE INTO menu_role_permissions (menu_id, role) VALUES (?, ?)');
            if (!$grant) {
                return;
            }
            foreach ($grantTo as $menuId => $page) {
                // A restricted entry also goes to admin-added roles based on one of its roles
                // (e.g. a "Super Admin" role based on Administrator).
                $pageRoles = isset($defaults[$page]['roles'])
                    ? array_values(array_filter($roles, fn($r) => in_array($r, $defaults[$page]['roles'], true)
                        || (function_exists('ims_effective_role') && in_array(ims_effective_role($conn, $r), $defaults[$page]['roles'], true))))
                    : $roles;
                foreach ($pageRoles as $role) {
                    $grant->bind_param('is', $menuId, $role);
                    $grant->execute();
                }
            }
            $grant->close();
        } catch (Throwable $e) {
            error_log('ims_ensure_default_menu_items: ' . $e->getMessage());
        }
    }
}

/*
|--------------------------------------------------------------------------
| Sidebar relocations
|--------------------------------------------------------------------------
| page => new category for existing entries. Each move runs once: it is
| recorded in menu_relocations_applied, so Menu Permissions stays in control
| afterwards (moving an entry elsewhere there sticks). To move an entry
| again later, add it under a new key ("page@2" style is fine: the part
| before "@" is the page).
*/
if (!function_exists('ims_menu_relocations')) {
    function ims_menu_relocations(): array
    {
        return [
            'payment-voucher' => 'Finance',
            'finance-reports' => 'Finance',
            // 2026-12-18: MEAL, Safeguarding, Communications and IT sections.
            'indicators@meal'               => 'MEAL',
            'report-indicators@meal'        => 'MEAL',
            'surveys@meal'                  => 'MEAL',
            'survey-builder@meal'           => 'MEAL',
            'survey-analytics@meal'         => 'MEAL',
            'progress-board@meal'           => 'MEAL',
            'startup-field-visits@meal'     => 'MEAL',
            'submit-feedback@safeguarding'  => 'Safeguarding',
            'my-feedback@safeguarding'      => 'Safeguarding',
            'view-feedback@safeguarding'    => 'Safeguarding',
            'respond-feedback@safeguarding' => 'Safeguarding',
            'risk_rating@safeguarding'      => 'Safeguarding',
            'manage_risk_ratings@safeguarding' => 'Safeguarding',
            'risk_ratings_report@safeguarding' => 'Safeguarding',
            'application-communications@comms' => 'Communications',
            'event-outreach@comms'          => 'Communications',
            'it-support@it'                 => 'IT',
            'it_support@it'                 => 'IT',
            'hotspot@it'                    => 'IT',
            'internet_plans@it'             => 'IT',
            'internet_subscriptions@it'     => 'IT',
            'internet_connected@it'         => 'IT',
            'internet_connection_logs@it'   => 'IT',
            'manage-ai-apis@it'             => 'IT',
            // 2026-12-18: Procurement section (purchasing, suppliers, quotations, assets).
            'manage_procurement@procurement'       => 'Procurement',
            'my_procurement_requests@procurement'  => 'Procurement',
            'manage_quotations@procurement'        => 'Procurement',
            'manage_quotation_reviews@procurement' => 'Procurement',
            'manage_suppliers@procurement'         => 'Procurement',
            'procurement_categories@procurement'   => 'Procurement',
            'manage_assets@procurement'            => 'Procurement',
            'asset_categories@procurement'         => 'Procurement',
            'asset_maintenance@procurement'        => 'Procurement',
        ];
    }
}

if (!function_exists('ims_apply_menu_relocations')) {
    function ims_apply_menu_relocations(mysqli $conn): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $relocations = ims_menu_relocations();
        if (!$relocations) {
            return;
        }

        try {
            $applied = [];
            try {
                $result = $conn->query('SELECT relocation_key FROM menu_relocations_applied');
            } catch (Throwable $e) {
                $result = false;
            }

            if ($result === false) {
                if (!$conn->query(
                    'CREATE TABLE IF NOT EXISTS menu_relocations_applied (
                        relocation_key VARCHAR(191) NOT NULL PRIMARY KEY,
                        applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                     ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
                )) {
                    return;
                }
            } else {
                foreach ($result->fetch_all(MYSQLI_NUM) as [$key]) {
                    $applied[(string)$key] = true;
                }
            }

            $pending = array_diff_key($relocations, $applied);
            if (!$pending) {
                return;   // the usual case: one small SELECT per page view
            }

            $move = $conn->prepare('UPDATE menu_items SET category = ? WHERE page IN (?, ?)');
            $mark = $conn->prepare('INSERT IGNORE INTO menu_relocations_applied (relocation_key) VALUES (?)');
            if (!$move || !$mark) {
                return;
            }

            foreach ($pending as $key => $category) {
                $page = (string)strtok((string)$key, '@');
                $withExtension = $page . '.php';
                $move->bind_param('sss', $category, $page, $withExtension);
                $move->execute();
                $mark->bind_param('s', $key);
                $mark->execute();
            }

            $move->close();
            $mark->close();
        } catch (Throwable $e) {
            error_log('ims_apply_menu_relocations: ' . $e->getMessage());
        }
    }
}

/** Built-in staff roles plus admin-added roles whose base role is a staff role. */
if (!function_exists('ims_default_menu_roles')) {
    function ims_default_menu_roles(mysqli $conn): array
    {
        $staff = defined('IMS_STAFF_ROLES') ? IMS_STAFF_ROLES : ['Administrator', 'Staff'];
        $roles = $staff;

        if (function_exists('ims_effective_role')) {
            $result = $conn->query('SELECT DISTINCT role FROM menu_role_permissions');
            if ($result) {
                foreach ($result->fetch_all(MYSQLI_NUM) as [$role]) {
                    $role = (string)$role;
                    if (!in_array($role, $roles, true) && in_array(ims_effective_role($conn, $role), $staff, true)) {
                        $roles[] = $role;
                    }
                }
            }
        }

        return $roles;
    }
}

/*
|--------------------------------------------------------------------------
| HR section
|--------------------------------------------------------------------------
| Every HR page in one sidebar section, "HR". page => [sort_order, roles]
| where roles = null means every staff role (the page itself limits what
| each person sees, e.g. HR Directory shows staff their own team).
|
| Applied once (key HR_MENU_GROUP_KEY in menu_relocations_applied): each
| existing entry is moved to HR and re-sorted, and the roles listed are
| granted it if they were missing (grants are only added, never removed).
| Pages without a sidebar entry are created by ims_ensure_default_menu_items().
| Menu Permissions stays in control afterwards. Bump the key to apply again.
*/
if (!defined('HR_MENU_GROUP_KEY')) {
    define('HR_MENU_GROUP_KEY', 'hr-group@2026-12-11');
}

if (!function_exists('ims_menu_hr_group')) {
    function ims_menu_hr_group(): array
    {
        $kpiRoles = ['Administrator', 'Programs Lead', 'MEAL Lead', 'Operations/Admin', 'HR'];
        return [
            // For everyone
            'hr-directory'            => [1, null],
            'my-profile'              => [2, null],
            'my-hr'                   => [3, null],
            'leave'                   => [4, null],
            'my-kpis'                 => [5, null],
            'my-appraisals'           => [6, null],
            'performance-appraisal'   => [7, null],
            'employee-competency'     => [8, null],
            'kpi-reports'             => [9, null],
            // For HR and managers
            'kpi-management'          => [20, $kpiRoles],
            'hr-operations'           => [21, ['Administrator', 'HR']],
            'recruitment'             => [22, ['Administrator', 'HR']],
            'jobs'                    => [23, ['Administrator', 'HR', 'Operations/Admin', 'Executive Director', 'Programs Lead']],
            'departments'             => [24, ['Administrator', 'HR']],
            'employee-reports'        => [25, ['Administrator', 'Programs Lead', 'HR']],
            'behavioral-competencies' => [26, ['Administrator', 'HR']],
        ];
    }
}

if (!function_exists('ims_apply_menu_hr_group')) {
    function ims_apply_menu_hr_group(mysqli $conn): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        try {
            $conn->query(
                'CREATE TABLE IF NOT EXISTS menu_relocations_applied (
                    relocation_key VARCHAR(191) NOT NULL PRIMARY KEY,
                    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
            $key = HR_MENU_GROUP_KEY;
            $check = $conn->prepare('SELECT 1 FROM menu_relocations_applied WHERE relocation_key = ?');
            if (!$check) {
                return;
            }
            $check->bind_param('s', $key);
            $check->execute();
            $applied = (bool)$check->get_result()->fetch_row();
            $check->close();
            if ($applied) {
                return;   // the usual case
            }

            $allRoles = ims_default_menu_roles($conn);
            $find  = $conn->prepare('SELECT menu_id FROM menu_items WHERE page IN (?, ?)');
            $move  = $conn->prepare("UPDATE menu_items SET category = 'HR', sort_order = ? WHERE menu_id = ?");
            $grant = $conn->prepare('INSERT IGNORE INTO menu_role_permissions (menu_id, role) VALUES (?, ?)');
            if (!$find || !$move || !$grant) {
                return;
            }

            foreach (ims_menu_hr_group() as $page => [$sort, $roles]) {
                $withExtension = $page . '.php';
                $find->bind_param('ss', $page, $withExtension);
                $find->execute();
                $ids = array_map(static fn(array $r): int => (int)$r[0], $find->get_result()->fetch_all(MYSQLI_NUM));
                if (!$ids) {
                    continue;
                }
                // Listed roles, plus admin-added roles based on one of them.
                $pageRoles = $roles === null ? $allRoles : array_values(array_filter(
                    $allRoles,
                    static fn(string $r): bool => in_array($r, $roles, true)
                        || (function_exists('ims_effective_role') && in_array(ims_effective_role($conn, $r), $roles, true))
                ));
                foreach ($ids as $menuId) {
                    $move->bind_param('ii', $sort, $menuId);
                    $move->execute();
                    foreach ($pageRoles as $role) {
                        $grant->bind_param('is', $menuId, $role);
                        $grant->execute();
                    }
                }
            }
            $find->close();
            $move->close();
            $grant->close();

            $mark = $conn->prepare('INSERT IGNORE INTO menu_relocations_applied (relocation_key) VALUES (?)');
            if ($mark) {
                $mark->bind_param('s', $key);
                $mark->execute();
                $mark->close();
            }
        } catch (Throwable $e) {
            error_log('ims_apply_menu_hr_group: ' . $e->getMessage());
        }
    }
}

/*
|--------------------------------------------------------------------------
| Sidebar label renames
|--------------------------------------------------------------------------
| key => [page, new label or null, new icon or null]. Each runs once (recorded in
| menu_relocations_applied), so a label or icon changed later in Menu
| Permissions sticks. Use a new key to change the same page again.
*/
if (!function_exists('ims_menu_label_renames')) {
    function ims_menu_label_renames(): array
    {
        return [
            'label:activity-event-requests@2026-12-11' => ['activity-event-requests', 'Concept Notes'],
            'label:requisitions@2026-12-11' => ['requisitions', 'Petty Cash'],
            'label:my-hr@2026-12-12' => ['my-hr', 'My HR Docs'],
            'icon:notifications@2026-12-11' => ['notifications', null, 'fa-bell'],
        ];
    }
}

if (!function_exists('ims_apply_menu_label_renames')) {
    function ims_apply_menu_label_renames(mysqli $conn): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $renames = ims_menu_label_renames();
        if (!$renames) {
            return;
        }
        try {
            // Table created by ims_apply_menu_hr_group(), which runs first.
            $keys = array_keys($renames);
            $marks = implode(',', array_fill(0, count($keys), '?'));
            $stmt = $conn->prepare("SELECT relocation_key FROM menu_relocations_applied WHERE relocation_key IN ($marks)");
            if (!$stmt) {
                return;
            }
            $stmt->bind_param(str_repeat('s', count($keys)), ...$keys);
            $stmt->execute();
            $applied = [];
            foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as [$key]) {
                $applied[(string)$key] = true;
            }
            $stmt->close();

            $pending = array_diff_key($renames, $applied);
            if (!$pending) {
                return;
            }
            $rename = $conn->prepare('UPDATE menu_items SET label = COALESCE(?, label), icon = COALESCE(?, icon) WHERE page IN (?, ?)');
            $mark = $conn->prepare('INSERT IGNORE INTO menu_relocations_applied (relocation_key) VALUES (?)');
            if (!$rename || !$mark) {
                return;
            }
            foreach ($pending as $key => $change) {
                [$page, $label] = $change;
                $icon = $change[2] ?? null;
                $withExtension = $page . '.php';
                $rename->bind_param('ssss', $label, $icon, $page, $withExtension);
                $rename->execute();
                $mark->bind_param('s', $key);
                $mark->execute();
            }
            $rename->close();
            $mark->close();
        } catch (Throwable $e) {
            error_log('ims_apply_menu_label_renames: ' . $e->getMessage());
        }
    }
}

/*
|--------------------------------------------------------------------------
| My Asset Requests + Procurement = one "Procurement" entry
|--------------------------------------------------------------------------
| Runs once (key in menu_relocations_applied). Every role that had either
| entry gets Procurement; the page itself decides what each role sees. The
| old entry is hidden, not deleted. Menu Permissions stays in control after.
*/
if (!function_exists('ims_apply_menu_procurement_merge')) {
    function ims_apply_menu_procurement_merge(mysqli $conn): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $key = 'merge:my_requests-into-procurement@2026-12-12';
        try {
            // Table created by ims_apply_menu_hr_group(), which runs first.
            $check = $conn->query("SELECT 1 FROM menu_relocations_applied WHERE relocation_key = '$key'");
            if (!$check || $check->fetch_row()) {
                return;
            }
            $find = static function (string $page) use ($conn): array {
                $res = $conn->query("SELECT menu_id FROM menu_items WHERE page IN ('$page', '$page.php') ORDER BY is_active DESC, menu_id");

                return $res ? array_map(static fn(array $r): int => (int)$r[0], $res->fetch_all(MYSQLI_NUM)) : [];
            };
            $old = $find('my_requests');
            $keep = $find('manage_procurement')[0] ?? 0;
            if ($keep === 0 && $old) {
                $keep = array_shift($old);   // no Procurement entry yet: the old one becomes it
            }

            $conn->begin_transaction();
            $ok = true;
            if ($keep > 0) {
                $ok = (bool)$conn->query("UPDATE menu_items SET page = 'manage_procurement', label = 'Procurement', icon = 'fa-cart-shopping', is_active = 1 WHERE menu_id = $keep");
                foreach ($old as $id) {
                    $ok = $ok
                        && $conn->query("INSERT IGNORE INTO menu_role_permissions (menu_id, role) SELECT $keep, role FROM menu_role_permissions WHERE menu_id = $id")
                        && $conn->query("UPDATE menu_items SET is_active = 0 WHERE menu_id = $id");
                }
            }
            $ok = $ok && $conn->query("INSERT IGNORE INTO menu_relocations_applied (relocation_key) VALUES ('$key')");
            $ok ? $conn->commit() : $conn->rollback();
        } catch (Throwable $e) {
            error_log('ims_apply_menu_procurement_merge: ' . $e->getMessage());
        }
    }
}

/*
|--------------------------------------------------------------------------
| Activity Log under Admin
|--------------------------------------------------------------------------
| No migration ever added this entry, so some sites have it missing, hidden,
| in another section or not ticked for administrators. Runs once: one visible
| entry under Admin for the Administrator role and roles based on it. Other
| roles that already have it keep it. Menu Permissions stays in control after.
*/
if (!function_exists('ims_apply_menu_activity_log')) {
    function ims_apply_menu_activity_log(mysqli $conn): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $key = 'activity-log-under-admin@2026-12-29';
        try {
            // Table created by ims_apply_menu_relocations(), which runs first.
            $check = $conn->query("SELECT 1 FROM menu_relocations_applied WHERE relocation_key = '$key'");
            if (!$check || $check->fetch_row()) {
                return;
            }
            $res = $conn->query("SELECT menu_id FROM menu_items WHERE page IN ('activity_log', 'activity_log.php') ORDER BY is_active DESC, menu_id LIMIT 1");
            $id = $res ? (int)($res->fetch_row()[0] ?? 0) : 0;
            $roles = array_filter(ims_default_menu_roles($conn), static fn(string $r): bool => $r === 'Administrator'
                || (function_exists('ims_effective_role') && ims_effective_role($conn, $r) === 'Administrator'));

            $conn->begin_transaction();
            if ($id > 0) {
                $ok = (bool)$conn->query("UPDATE menu_items SET category = 'Admin', is_active = 1 WHERE menu_id = $id");
            } else {
                $ok = (bool)$conn->query("INSERT INTO menu_items (page, icon, label, category, sort_order, is_active) VALUES ('activity_log', 'fa-clock-rotate-left', 'Activity Log', 'Admin', 90, 1)");
                $id = (int)$conn->insert_id;
            }
            $grant = $conn->prepare('INSERT IGNORE INTO menu_role_permissions (menu_id, role) VALUES (?, ?)');
            foreach ($roles as $role) {
                $grant->bind_param('is', $id, $role);
                $ok = $grant->execute() && $ok;
            }
            $ok = $ok && $conn->query("INSERT IGNORE INTO menu_relocations_applied (relocation_key) VALUES ('$key')");
            $ok ? $conn->commit() : $conn->rollback();
        } catch (Throwable $e) {
            try {
                $conn->rollback();
            } catch (Throwable) {
                // the connection is gone
            }
            error_log('ims_apply_menu_activity_log: ' . $e->getMessage());
        }
    }
}
