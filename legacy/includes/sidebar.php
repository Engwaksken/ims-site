<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}


require_once __DIR__ . '/config.php';

if (function_exists('check_login')) {
    check_login();
}

$current_page = basename($_SERVER['PHP_SELF'] ?? '');
// Page name without ".php", for matching extensionless menu links.
$current_page_name = (string)preg_replace('/\.php$/i', '', $current_page);
$user_role    = (string)($_SESSION['role'] ?? '');
// Display name: an admin-added role's own name.
$user_role_label = (string)($_SESSION['role_name'] ?? $user_role);
// Menu: an added role's own menu (Menu Permissions), else its base role's.
$menu_role = (isset($conn) && $conn instanceof mysqli && function_exists('ims_menu_role'))
    ? ims_menu_role($conn)
    : $user_role;
$user_name    = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');

$menu_items = [];

// Entries for newer modules (Appointments, IT Support) even if their migration was never run.
if (isset($conn) && $conn instanceof mysqli) {
    require_once __DIR__ . '/menu-defaults.php';
    ims_ensure_default_menu_items($conn);
    ims_apply_menu_relocations($conn);
    ims_apply_menu_hr_group($conn);
    ims_apply_menu_label_renames($conn);
    ims_apply_menu_procurement_merge($conn);
    ims_apply_menu_activity_log($conn);
    // Safeguarding and Communications roles (created once).
    require_once __DIR__ . '/area-roles.php';
    ims_apply_area_roles($conn);
    ims_apply_enquiries_access($conn);
    ims_apply_figure_owners($conn);
    require_once __DIR__ . '/kpi-privacy.php';
    board_chair_seed($conn);
    board_chair_seed_planning($conn);

    // Event attendance reminders when cron is not scheduled (throttled, runs after the page is sent).
    require_once __DIR__ . '/event-reminders.php';
    evr_dispatch_lazily();

    // Birthday and holiday messages, the same way.
    require_once __DIR__ . '/greetings-lazy.php';
    greet_dispatch_lazily();

    // Alert about new or changed program files, the same way.
    require_once __DIR__ . '/file-watch-lazy.php';
    fw_check_lazily();
}

try {
    if (isset($conn) && $conn instanceof mysqli && $user_role !== '') {
        $sidebar_stmt = $conn->prepare("
            SELECT  mi.page,
                    mi.icon,
                    mi.label,
                    mi.category,
                    mi.sort_order
            FROM    menu_items mi
            INNER JOIN menu_role_permissions mrp
                    ON mrp.menu_id = mi.menu_id
                   AND mrp.role = ?
            WHERE   mi.is_active = 1
            ORDER BY mi.sort_order ASC, mi.label ASC
        ");

        if ($sidebar_stmt) {
            $sidebar_stmt->bind_param('s', $menu_role);
            $sidebar_stmt->execute();

            $sidebar_res = $sidebar_stmt->get_result();
            while ($sidebar_row = $sidebar_res->fetch_assoc()) {
                $menu_items[] = $sidebar_row;
            }

            $sidebar_stmt->close();
        }
    }
} catch (Throwable $e) {
    $menu_items = [];
}

/*
 * Build the menu: validate each row, then group by menu_items.category so the
 * sidebar shows collapsible sections instead of one long scrolling list.
 */
/*
 * Counts shown as badges on menu links, keyed by page name. Only pages in
 * this user's menu are queried; a missing table or query error just means
 * no badge.
 */
$sidebar_badges = [];
$sidebar_menu_pages = [];
foreach ($menu_items as $sidebar_item) {
    $sidebar_menu_pages[strtolower(basename((string)strtok((string)preg_replace('#\.php(?=[?\#]|$)#i', '', trim((string)($sidebar_item['page'] ?? ''))), '?#')))] = true;
}
$sidebar_uid = (int)($_SESSION['user_id'] ?? 0);
if ($sidebar_uid > 0 && isset($conn) && $conn instanceof mysqli && isset($sidebar_menu_pages['esign'])) {
    try {
        // Documents where it is this user's turn to sign or approve.
        $badge_stmt = $conn->prepare(
            "SELECT COUNT(*) FROM esign_recipients r
               JOIN esign_envelopes e ON e.envelope_id = r.envelope_id
              WHERE r.user_id = ? AND r.status = 'Pending' AND e.status = 'In Progress'"
        );
        if ($badge_stmt) {
            $badge_stmt->bind_param('i', $sidebar_uid);
            $badge_stmt->execute();
            $sidebar_badges['esign'] = (int)($badge_stmt->get_result()->fetch_row()[0] ?? 0);
            $badge_stmt->close();
        }
    } catch (Throwable $e) {
        // e-sign tables not created yet
    }
}

if ($sidebar_uid > 0 && isset($conn) && $conn instanceof mysqli && isset($sidebar_menu_pages['requisitions'])) {
    // Requisitions waiting for this user's review or approval.
    require_once __DIR__ . '/requisitions.php';
    $sidebar_badges['requisitions'] = rqn_waiting_count($conn, $sidebar_uid);
}

if ($sidebar_uid > 0 && isset($conn) && $conn instanceof mysqli && isset($sidebar_menu_pages['activity-event-requests'])) {
    // Concept notes waiting for this user's signature (0 until the signer columns exist).
    require_once __DIR__ . '/activity-requests.php';
    $sidebar_badges['activity-event-requests'] = aer_waiting_count($conn, $sidebar_uid);
}

if ($sidebar_uid > 0 && isset($conn) && $conn instanceof mysqli && isset($sidebar_menu_pages['finance-approvals'])) {
    // Refunds and purchases waiting for this user's review, approval or authorisation.
    require_once __DIR__ . '/finance-approvals.php';
    $sidebar_badges['finance-approvals'] = fap_ensure_schema($conn) ? count(fap_waiting($conn, $sidebar_uid)) : 0;
}

// Section names that mean the same thing (lower-case => shown as).
$sidebar_category_alias = [
    'administration'  => 'Admin',
    'reports'         => 'Reporting',
    'human resources' => 'HR',
    'hr management'   => 'HR',
    'hr directory'    => 'HR',
    'meal'            => 'MEAL',
    'm&e'             => 'MEAL',
    'safeguarding'    => 'Safeguarding',
    'communications'  => 'Communications',
    'procurement'     => 'Procurement',
    'it'              => 'IT',
    'mel'             => 'MEAL',
    'monitoring & evaluation' => 'MEAL',
    'communication'   => 'Communications',
    'comms'           => 'Communications',
    'it support'      => 'IT',
    'ict'             => 'IT',
];

$sidebar_pinned = [];   // dashboards: always visible at the top
$sidebar_groups = [];   // category => list of entries, in first-seen order

// Everything set here is seen by the page that includes the menu, so the names start
// with sidebar_: a plain $page here replaced the page number of paged lists.
foreach ($menu_items as $sidebar_item) {
    $sidebar_page  = trim((string)($sidebar_item['page'] ?? ''));
    // menu_items is editable from Menu Permissions: never render a
    // javascript:/data:/protocol-relative link. Unsafe rows are skipped.
    $sidebar_page_ok = function_exists('ims_is_safe_link')
        ? ims_is_safe_link($sidebar_page)
        : (bool)preg_match('#^[A-Za-z0-9_./?=&%-]+$#', $sidebar_page);
    if (!$sidebar_page_ok) {
        continue;
    }
    // Local pages are linked extensionless ("dashboard.php?x=1" -> "dashboard?x=1");
    // absolute http(s) URLs are left untouched.
    $sidebar_is_local = !preg_match('#^https?://#i', $sidebar_page);
    $sidebar_href     = $sidebar_is_local ? (string)preg_replace('#\.php(?=[?\#]|$)#i', '', $sidebar_page) : $sidebar_page;
    $sidebar_basename = basename((string)strtok($sidebar_href, '?#'));

    $sidebar_entry = [
        'href'   => $sidebar_href,
        'icon'   => (string)($sidebar_item['icon'] ?? 'fa-circle'),
        'label'  => (string)($sidebar_item['label'] ?? 'Menu'),
        'active' => $sidebar_is_local && $current_page_name !== '' && $current_page_name === $sidebar_basename,
        'badge'  => $sidebar_is_local ? (int)($sidebar_badges[strtolower($sidebar_basename)] ?? 0) : 0,
    ];

    if ($sidebar_is_local && preg_match('/(^|-)dashboard$/i', $sidebar_basename)) {
        $sidebar_pinned[] = $sidebar_entry;
        continue;
    }

    $sidebar_category = trim((string)($sidebar_item['category'] ?? '')) ?: 'General';
    // Older seeds used different names for the same section: show them as one.
    $sidebar_category = $sidebar_category_alias[strtolower($sidebar_category)] ?? $sidebar_category;
    $sidebar_groups[$sidebar_category][] = $sidebar_entry;
}

// Preferred section order; categories not listed follow alphabetically.
$sidebar_group_order = [
    'General', 'HR', 'Programs', 'Applications', 'People', 'MEAL', 'Safeguarding', 'Communications',
    'Operations', 'Finance', 'Procurement', 'IT', 'General Management', 'Reporting', 'Admin', 'Member', 'Applicant',
];
uksort($sidebar_groups, static function (string $a, string $b) use ($sidebar_group_order): int {
    $ia = array_search($a, $sidebar_group_order, true);
    $ib = array_search($b, $sidebar_group_order, true);
    $ia = $ia === false ? PHP_INT_MAX : $ia;
    $ib = $ib === false ? PHP_INT_MAX : $ib;
    return $ia <=> $ib ?: strcasecmp($a, $b);
});

$sidebar_group_icons = [
    'General'            => 'fa-th-large',
    'HR'                 => 'fa-user-tie',
    'Programs'           => 'fa-project-diagram',
    'Applications'       => 'fa-file-signature',
    'People'             => 'fa-users',
    'Operations'         => 'fa-cogs',
    'Finance'            => 'fa-coins',
    'Procurement'        => 'fa-cart-shopping',
    'MEAL'               => 'fa-chart-line',
    'Safeguarding'       => 'fa-shield-heart',
    'Communications'     => 'fa-bullhorn',
    'IT'                 => 'fa-laptop-code',
    'General Management' => 'fa-briefcase',
    'Reporting'          => 'fa-chart-bar',
    'Admin'              => 'fa-user-shield',
    'Member'             => 'fa-id-card',
    'Applicant'          => 'fa-user-graduate',
];

// A single section (e.g. Member, Applicant roles) is shown as a flat list.
$sidebar_use_groups = count($sidebar_groups) > 1;

$sidebar_link = static function (array $e): string {
    $h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    return '<li class="' . ($e['active'] ? 'active' : '') . '">'
        . '<a href="' . $h($e['href']) . '"' . ($e['active'] ? ' aria-current="page"' : '') . '>'
        . '<i class="fas ' . $h($e['icon']) . '" aria-hidden="true"></i>'
        . '<span>' . $h($e['label']) . '</span>'
        . (!empty($e['badge'])
            ? '<span class="sidebar-badge" title="' . (int)$e['badge'] . ' waiting for you">'
                . ($e['badge'] > 99 ? '99+' : (int)$e['badge'])
                . '<span class="sr-only"> waiting for you</span></span>'
            : '')
        . '</a></li>';
};
?>

<aside class="sidebar" id="appSidebar" aria-label="Main navigation">
    <div class="sidebar-header">
        <div class="sidebar-brand">
            <?php $sidebarBranding = $GLOBALS['IMS_SITE_BRANDING'] ?? ['name' => (string)(defined('SITE_NAME') ? SITE_NAME : 'Dashboard'), 'logo' => '/images/logo.png']; ?>
            <img src="<?= htmlspecialchars((string)($sidebarBranding['logo'] ?? '/images/logo.png'), ENT_QUOTES, 'UTF-8') ?>" alt="" class="sidebar-brand-logo">
            <h1><?= htmlspecialchars((string)($sidebarBranding['name'] ?? 'Dashboard'), ENT_QUOTES, 'UTF-8') ?></h1>
        </div>

        <a href="user-profile" class="sidebar-user" title="My profile">
            <div class="user-avatar" aria-hidden="true">
                <i class="fas fa-user-circle"></i>
            </div>

            <div class="user-info">
                <div class="user-name"><?= htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8') ?></div>
                <div class="user-role"><?= htmlspecialchars($user_role_label, ENT_QUOTES, 'UTF-8') ?></div>
            </div>
        </a>
    </div>

    <nav class="sidebar-nav" aria-label="Main menu">
        <?php if ($sidebar_use_groups): ?>
        <div class="sidebar-search" role="search">
            <i class="fas fa-search" aria-hidden="true"></i>
            <input type="search" id="sidebarSearch" placeholder="Find a page..." aria-label="Find a page in the menu" autocomplete="off">
        </div>
        <p class="sidebar-search-empty" id="sidebarSearchEmpty" hidden>No page matches. Ask your administrator if you need access.</p>
        <?php endif; ?>
        <ul class="sidebar-menu">
            <?php if (empty($sidebar_pinned) && empty($sidebar_groups)): ?>
                <li class="sidebar-empty">
                    No menu items available.
                </li>
            <?php else: ?>
                <?php foreach ($sidebar_pinned as $sidebar_entry): ?>
                    <?= $sidebar_link($sidebar_entry) ?>
                <?php endforeach; ?>

                <?php foreach ($sidebar_groups as $sidebar_category => $sidebar_group_entries): ?>
                    <?php if (!$sidebar_use_groups): ?>
                        <?php foreach ($sidebar_group_entries as $sidebar_entry): ?>
                            <?= $sidebar_link($sidebar_entry) ?>
                        <?php endforeach; ?>
                        <?php continue; ?>
                    <?php endif; ?>
                    <?php
                    $group_active = (bool)array_filter($sidebar_group_entries, static fn(array $e): bool => $e['active']);
                    $group_icon   = $sidebar_group_icons[$sidebar_category] ?? 'fa-folder';
                    $group_badge  = array_sum(array_map(static fn(array $e): int => (int)($e['badge'] ?? 0), $sidebar_group_entries));
                    ?>
                    <li class="sidebar-group<?= $group_active ? ' has-active' : '' ?>">
                        <?php /* Same name = only one section open at a time (native accordion). */ ?>
                        <details name="sidebar-group"<?= $group_active ? ' open' : '' ?>>
                            <summary class="sidebar-group-toggle">
                                <i class="fas <?= htmlspecialchars($group_icon, ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true"></i>
                                <span><?= htmlspecialchars($sidebar_category, ENT_QUOTES, 'UTF-8') ?></span>
                                <?php if ($group_badge > 0): ?>
                                    <span class="sidebar-badge" title="<?= $group_badge ?> waiting for you"><?= $group_badge > 99 ? '99+' : $group_badge ?><span class="sr-only"> waiting for you</span></span>
                                <?php else: ?>
                                    <span class="sidebar-group-count"><?= count($sidebar_group_entries) ?></span>
                                <?php endif; ?>
                                <i class="fas fa-chevron-down sidebar-group-chevron" aria-hidden="true"></i>
                            </summary>
                            <ul class="sidebar-submenu">
                                <?php foreach ($sidebar_group_entries as $sidebar_entry): ?>
                                    <?= $sidebar_link($sidebar_entry) ?>
                                <?php endforeach; ?>
                            </ul>
                        </details>
                    </li>
                <?php endforeach; ?>
            <?php endif; ?>
        </ul>
    </nav>

    <div class="sidebar-footer">
        <a href="logout" class="logout-btn">
            <i class="fas fa-sign-out-alt" aria-hidden="true"></i>
            <span>Logout</span>
        </a>
    </div>
</aside>
<script>
(function () {
    var groups = document.querySelectorAll('#appSidebar details[name="sidebar-group"]');
    // Fallback for browsers without native exclusive <details name>: keep one open.
    groups.forEach(function (d) {
        d.addEventListener('toggle', function () {
            if (!d.open || (search && search.value.trim() !== '')) { return; } // searching: several open
            groups.forEach(function (other) { if (other !== d && other.open) { other.open = false; } });
        });
    });
    // Menu search: shows every matching link, opening the sections they are in.
    var search = document.getElementById('sidebarSearch');
    var empty = document.getElementById('sidebarSearchEmpty');
    if (search) {
        var links = Array.prototype.slice.call(document.querySelectorAll('#appSidebar .sidebar-menu li:not(.sidebar-group)'));
        var wasOpen = null;
        var norm = function (s) { return (s || '').toLowerCase().replace(/\s+/g, ' ').trim(); };
        var run = function () {
            var q = norm(search.value);
            if (q && wasOpen === null) {
                wasOpen = Array.prototype.map.call(groups, function (d) { return d.open; });
            }
            var shown = 0;
            links.forEach(function (li) {
                var hit = !q || norm(li.textContent).indexOf(q) !== -1;
                li.hidden = !hit;
                if (hit) { shown++; }
            });
            groups.forEach(function (d, i) {
                var li = d.closest('li.sidebar-group');
                if (q) {
                    var any = d.querySelector('.sidebar-submenu li:not([hidden])');
                    li.hidden = !any;
                    d.removeAttribute('name'); // let every matching section stay open
                    d.open = !!any;
                } else {
                    li.hidden = false;
                    d.setAttribute('name', 'sidebar-group');
                    if (wasOpen) { d.open = wasOpen[i]; }
                }
            });
            if (!q) { wasOpen = null; }
            if (empty) { empty.hidden = !q || shown > 0; }
        };
        search.addEventListener('input', run);
        search.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { search.value = ''; run(); }
            if (e.key === 'Enter') {
                var first = document.querySelector('#appSidebar .sidebar-menu li:not(.sidebar-group):not([hidden]) > a');
                if (first && search.value.trim() !== '') { e.preventDefault(); window.location.href = first.href; }
            }
        });
    }

    var current = document.querySelector('#appSidebar li.active > a');
    if (current && current.scrollIntoView) {
        current.scrollIntoView({ block: 'nearest' });
    }
})();
</script>
