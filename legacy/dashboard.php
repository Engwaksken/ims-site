<?php
$page_title = 'Dashboard';

require_once 'includes/config.php';
require_once 'helpers/auth_redirect.php';

require_login();

$restricted_roles = ['Member', 'Applicant', 'job_seeker'];
if (in_array($_SESSION['role'], $restricted_roles)) {
    redirect_by_role($_SESSION['role']);
}

$load_chartjs = true; // header.php loads Chart.js in <head> so inline chart scripts can run
require_once 'includes/header.php';

$user_id = $_SESSION['user_id'];
$role    = $_SESSION['role'];

// -- Dashboard sections (editable under Role Permissions) -------
$is_admin     = ims_allowed('dashboard.admin_tools', ['Administrator', 'Operations/Admin'], 'See admin shortcuts on the dashboard');
$can_programs = ims_allowed('dashboard.programs', ['Administrator', 'Operations/Admin', 'Programs Lead', 'Program Manager', 'Program Officer', 'MEAL Lead'], 'See the Programs & Participants dashboard tabs');
$can_kpi_hr   = ims_allowed('dashboard.kpi_hr', ['Administrator', 'Operations/Admin', 'HR', 'Program Director', 'Executive Director', 'Finance', 'Accountant'], 'See the KPIs & HR dashboard tab');
$can_indicators = ims_allowed('dashboard.indicators', ['Administrator', 'Operations/Admin', 'Programs Lead', 'MEAL Lead', 'Program Manager', 'Program Officer'], 'See the Indicators dashboard tab');

// -- Stats -----------------------------------------------------
$stats = [];

$result = $conn->query("SELECT COUNT(*) as t FROM programs"); $stats['total_programs'] = (int)$result->fetch_assoc()['t'];
$result = $conn->query("SELECT COUNT(*) as t FROM programs WHERE status='Active'"); $stats['active_programs'] = (int)$result->fetch_assoc()['t'];
$result = $conn->query("SELECT COUNT(*) as t FROM projects"); $stats['total_projects'] = (int)$result->fetch_assoc()['t'];
$result = $conn->query("SELECT COUNT(*) as t FROM projects WHERE status='Ongoing'"); $stats['ongoing_projects'] = (int)$result->fetch_assoc()['t'];
$result = $conn->query("SELECT COUNT(DISTINCT beneficiary_id) as t FROM (SELECT beneficiary_id FROM programs_beneficiaries WHERE status='Active' UNION SELECT beneficiary_id FROM project_beneficiaries WHERE status='Active') x"); $stats['total_participants'] = (int)$result->fetch_assoc()['t'];
$result = $conn->query("SELECT COUNT(*) as t FROM indicators"); $stats['total_indicators'] = (int)$result->fetch_assoc()['t'];
$result = $conn->query("SELECT COUNT(*) as t FROM hub_events WHERE MONTH(event_date)=MONTH(CURRENT_DATE()) AND YEAR(event_date)=YEAR(CURRENT_DATE())"); $stats['events_this_month'] = (int)$result->fetch_assoc()['t'];
$result = $conn->query("SELECT COUNT(*) as t FROM members WHERE membership_status='Active'"); $stats['active_memberships'] = (int)$result->fetch_assoc()['t'];

// -- Program / Project status ----------------------------------
$program_status = ['Active'=>0,'Completed'=>0,'Pending'=>0,'Cancelled'=>0];
$result = $conn->query("SELECT status, COUNT(*) as c FROM programs GROUP BY status");
while ($r = $result->fetch_assoc()) { if (isset($program_status[$r['status']])) $program_status[$r['status']] = (int)$r['c']; }

$project_status = ['Ongoing'=>0,'Completed'=>0,'Pending'=>0,'Cancelled'=>0];
$result = $conn->query("SELECT status, COUNT(*) as c FROM projects GROUP BY status");
while ($r = $result->fetch_assoc()) { $project_status[$r['status']] = (int)($r['c']); }

// -- Beneficiary trend (12 months) ----------------------------
$beneficiary_labels = [];
$beneficiary_trend  = [];
for ($i = 11; $i >= 0; $i--) {
    $m  = date('Y-m', strtotime("-$i months"));
    $ml = date('M Y', strtotime("-$i months"));
    $r1 = $conn->query("SELECT COUNT(*) as c FROM programs_beneficiaries WHERE DATE_FORMAT(enrollment_date,'%Y-%m')='$m'")->fetch_assoc()['c'];
    $r2 = $conn->query("SELECT COUNT(*) as c FROM project_beneficiaries  WHERE DATE_FORMAT(enrollment_date,'%Y-%m')='$m'")->fetch_assoc()['c'];
    $beneficiary_labels[] = $ml;
    $beneficiary_trend[]  = (int)$r1 + (int)$r2;
}

// -- Indicator achievement -------------------------------------
$indicator_achievement = ['achieved'=>0,'on_track'=>0,'below_target'=>0];
$result = $conn->query("SELECT CASE WHEN target_value>0 THEN (current_value/target_value*100) ELSE 0 END AS pct FROM indicators WHERE target_value>0");
while ($r = $result->fetch_assoc()) {
    $p = (float)$r['pct'];
    if ($p >= 100) $indicator_achievement['achieved']++;
    elseif ($p >= 50) $indicator_achievement['on_track']++;
    else $indicator_achievement['below_target']++;
}

// -- Gender distribution ---------------------------------------
$gender_distribution = ['Male'=>0,'Female'=>0,'Other'=>0];
$result = $conn->query("SELECT b.gender, COUNT(DISTINCT b.beneficiary_id) as c FROM beneficiaries b WHERE b.beneficiary_id IN (SELECT beneficiary_id FROM programs_beneficiaries WHERE status='Active' UNION SELECT beneficiary_id FROM project_beneficiaries WHERE status='Active') GROUP BY b.gender");
while ($r = $result->fetch_assoc()) { if (isset($gender_distribution[$r['gender']])) $gender_distribution[$r['gender']] = (int)$r['c']; }

// -- PWD stats -------------------------------------------------
$pwd_stats = $conn->query("SELECT SUM(CASE WHEN is_pwd=1 THEN 1 ELSE 0 END) as pwd_count, COUNT(DISTINCT beneficiary_id) as total_count FROM beneficiaries WHERE beneficiary_id IN (SELECT beneficiary_id FROM programs_beneficiaries WHERE status='Active' UNION SELECT beneficiary_id FROM project_beneficiaries WHERE status='Active')")->fetch_assoc();

// -- Recent programs & projects --------------------------------
$recent_programs = $conn->query("SELECT p.*, d.donor_name FROM programs p LEFT JOIN donors d ON p.donor_id=d.donor_id ORDER BY p.created_at DESC LIMIT 3")->fetch_all(MYSQLI_ASSOC);
$recent_projects = $conn->query("SELECT p.*, d.donor_name FROM projects p LEFT JOIN donors d ON p.donor_id=d.donor_id ORDER BY p.created_at DESC LIMIT 3")->fetch_all(MYSQLI_ASSOC);

// -- Top indicators --------------------------------------------
$indicators_performance = $conn->query("SELECT i.*, p.project_name, p.project_code, pr.program_name, pr.program_code, CASE WHEN i.project_id IS NOT NULL THEN 'Project' WHEN i.program_id IS NOT NULL THEN 'Program' ELSE 'General' END as context_type, CASE WHEN i.project_id IS NOT NULL THEN p.project_code WHEN i.program_id IS NOT NULL THEN pr.program_code ELSE 'N/A' END as context_code, CASE WHEN i.target_value>0 THEN (i.current_value/i.target_value*100) ELSE 0 END as achievement_percentage FROM indicators i LEFT JOIN projects p ON i.project_id=p.project_id LEFT JOIN programs pr ON i.program_id=pr.id WHERE (p.status='Ongoing' OR pr.status='Active') ORDER BY achievement_percentage DESC LIMIT 5")->fetch_all(MYSQLI_ASSOC);

// -- Upcoming events -------------------------------------------
$upcoming_events = $conn->query("SELECT * FROM hub_events WHERE event_date >= CURDATE() AND event_status != 'Cancelled' ORDER BY event_date ASC LIMIT 5")->fetch_all(MYSQLI_ASSOC);

// -- KPI data --------------------------------------------------
$kpi_status_dist = ['Draft'=>0,'Submitted'=>0,'Approved'=>0,'Rejected'=>0,'Completed'=>0];
require_once __DIR__ . '/includes/kpi-privacy.php';
$kpi_visible = kpi_private_sql($conn); // the Executive Director's KPIs are not counted for others
$result = $conn->query("SELECT status, COUNT(*) as c FROM kpis k WHERE fiscal_year=YEAR(CURDATE()) AND $kpi_visible GROUP BY status");
while ($r = $result->fetch_assoc()) { if (isset($kpi_status_dist[$r['status']])) $kpi_status_dist[$r['status']] = (int)$r['c']; }

$kpi_submission_labels = [];
$kpi_submission_trend  = [];
for ($i = 5; $i >= 0; $i--) {
    $m  = date('Y-m', strtotime("-$i months"));
    $ml = date('M Y', strtotime("-$i months"));
    $c  = $conn->query("SELECT COUNT(*) as c FROM kpis k WHERE DATE_FORMAT(submitted_at,'%Y-%m')='$m' AND status!='Draft' AND $kpi_visible")->fetch_assoc()['c'];
    $kpi_submission_labels[] = $ml;
    $kpi_submission_trend[]  = (int)$c;
}

$dept_kpi_stats = [];
$dq = $conn->query("SELECT d.department_id, d.department_name, COUNT(k.kpi_id) AS total_kpis, SUM(CASE WHEN k.status='Approved' THEN 1 ELSE 0 END) AS approved_kpis, AVG(k.overall_achievement) AS avg_achievement FROM departments d LEFT JOIN employee_directory e ON d.department_id=e.department_id LEFT JOIN kpis k ON e.user_id=k.user_id AND k.fiscal_year=YEAR(CURDATE()) AND $kpi_visible GROUP BY d.department_id, d.department_name HAVING COUNT(k.kpi_id)>0 ORDER BY avg_achievement DESC LIMIT 5");
if ($dq) { $dept_kpi_stats = $dq->fetch_all(MYSQLI_ASSOC); }

$profile_stats = ['Approved'=>0,'Submitted'=>0,'Draft'=>0,'Rejected'=>0];
$result = $conn->query("SELECT status, COUNT(*) as c FROM employee_directory GROUP BY status");
while ($r = $result->fetch_assoc()) { if (isset($profile_stats[$r['status']])) $profile_stats[$r['status']] = (int)$r['c']; }

// -- Tab definitions (role-gated) ------------------------------
$tabs = [
    'overview'   => ['label'=>'Overview',           'icon'=>'fa-gauge-high',      'show'=> true],
    'programs'   => ['label'=>'Programs & Projects', 'icon'=>'fa-diagram-project', 'show'=> $can_programs || $is_admin],
    'participants'=> ['label'=>'Participants',        'icon'=>'fa-users',           'show'=> $can_programs],
    'indicators' => ['label'=>'Indicators',           'icon'=>'fa-chart-line',      'show'=> $can_indicators],
    'kpi_hr'     => ['label'=>'KPIs & HR',            'icon'=>'fa-bullseye',        'show'=> $can_kpi_hr],
    'events'     => ['label'=>'Events',               'icon'=>'fa-calendar-alt',    'show'=> true],
];

// -- Requests, approvals and documents waiting for me -----------
$waiting_items = [];
try {
    require_once __DIR__ . '/includes/waiting-for-me.php';
    $waiting_items = wfm_items($conn, (int)$user_id);
} catch (Throwable $e) {
    error_log('Dashboard waiting list: ' . $e->getMessage());
}
$waiting_kinds = array_count_values(array_column($waiting_items, 'kind'));
$waiting_first = 3; // per card, also for today's tasks; the rest open with "See more"

// -- What I have to work on today (null: no access to My Tasks) --
$daily_tasks = null;
try {
    require_once __DIR__ . '/includes/daily-tasks.php';
    $daily_tasks = dtk_today($conn, (int)$user_id);
} catch (Throwable $e) {
    error_log('Dashboard daily tasks: ' . $e->getMessage());
}

// -- Statistics cards and Overview panels for this person's role --
$dash_areas = [];
$role_dash = ['cards' => [], 'panels' => []];
try {
    require_once __DIR__ . '/includes/dashboard-roles.php';
    $dash_areas = dsr_areas();
    $role_dash = dsr_build($conn, (int)$user_id, $dash_areas, [
        'stats' => $stats, 'pwd' => $pwd_stats ?: [], 'indicators' => $indicator_achievement, 'tasks' => $daily_tasks,
    ]);
} catch (Throwable $e) {
    error_log('Dashboard role cards: ' . $e->getMessage());
}
// Program / project status and recent lists: only for people working with them.
$show_programme_overview = (bool)array_intersect($dash_areas, ['programmes', 'meal', 'executive']);

$visible_tabs = array_filter($tabs, fn($t) => $t['show']);
$first_tab    = array_key_first($visible_tabs);
$active_tab   = $_GET['tab'] ?? $first_tab;
if (!isset($visible_tabs[$active_tab])) $active_tab = $first_tab;
?>

<link rel="stylesheet" href="css/assets.css?v=<?= (int)@filemtime(dirname(__DIR__) . '/public/css/assets.css') ?>">
<link rel="stylesheet" href="css/dashboard.css?v=<?= (int)@filemtime(dirname(__DIR__) . '/public/css/dashboard.css') ?>">

<div class="assets-wrap">

    <!-- -- Page Hero -------------------------------------------- -->
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-gauge-high"></i> Dashboard</h1>
            <p>Welcome back, <?= htmlspecialchars($_SESSION['full_name'] ?? $role) ?>, <?= date('l, d F Y') ?></p>
        </div>
        <div class="hero-actions">
            <?php if ($is_admin): ?>
                <a href="users" class="btn btn-primary">
                    <i class="fas fa-users-cog"></i> Manage Users
                </a>
            <?php endif; ?>
            <a href="reports" class="btn btn-dark">
                <i class="fas fa-chart-column"></i> Reports
            </a>
        </div>
    </div>

    <!-- -- Waiting for me + today's tasks, side by side ----------- -->
    <?php if ($waiting_items || $daily_tasks !== null): ?>
    <div class="dash-top-row">
    <?php endif; ?>

    <!-- -- Waiting for your response (only when something is waiting) -- -->
    <?php if ($waiting_items): ?>
    <section class="panel dash-sign dash-collapsible is-collapsed" id="dashWaiting" data-collapse-key="waiting" aria-labelledby="dashWaitingTitle">
        <div class="panel-head">
            <h3 id="dashWaitingTitle">
                <button type="button" class="dash-collapse-btn" aria-expanded="false" aria-controls="dashBody-waiting">
                    <i class="fas fa-inbox" style="color:var(--amber-fg, #b45309)" aria-hidden="true"></i>
                    Waiting for your response
                    <span class="badge badge-pending"><?= count($waiting_items) ?></span>
                    <i class="fas fa-chevron-down dash-collapse-icon" aria-hidden="true"></i>
                </button>
            </h3>
        </div>
        <div id="dashBody-waiting" hidden>
        <?php if (count($waiting_kinds) > 1): ?>
        <div class="dash-wait-filter" role="group" aria-label="Show only one kind">
            <button type="button" class="btn btn-sm btn-soft" data-wait-kind="" aria-pressed="true">All</button>
            <?php foreach ($waiting_kinds as $kind => $n): ?>
            <button type="button" class="btn btn-sm btn-soft" data-wait-kind="<?= htmlspecialchars($kind) ?>" aria-pressed="false"><?= htmlspecialchars($kind) ?> (<?= $n ?>)</button>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <ul class="dash-sign-list">
            <?php foreach ($waiting_items as $n => $item):
                // Only documents and purchases have a date to act by; the others show theirs in the details.
                $dueLabel = ['E-signature' => 'Due', 'Purchase request' => 'Needed by'][$item['kind']] ?? '';
                $due = $dueLabel !== '' ? $item['due'] : null;
                $late = $due !== null && $due < strtotime('today');
                $dueSoon = $due !== null && !$late && $due <= strtotime('+2 days');
                $title = htmlspecialchars($item['title'], ENT_QUOTES | ENT_SUBSTITUTE);
                $url = htmlspecialchars($item['url'], ENT_QUOTES);
            ?>
            <li class="dash-sign-item<?= $late ? ' is-late' : '' ?>" data-kind="<?= htmlspecialchars($item['kind']) ?>"<?= $n >= $waiting_first ? ' hidden' : '' ?>>
                <span class="dash-sign-icon" aria-hidden="true"><i class="fas <?= $item['icon'] ?>"></i></span>
                <div class="dash-sign-main">
                    <a class="dash-sign-title" href="<?= $url ?>"><?= $title ?></a>
                    <div class="dash-sign-meta">
                        <strong><?= htmlspecialchars($item['kind']) ?></strong>
                        <?php foreach ($item['meta'] as $bit): ?><span><?= htmlspecialchars($bit, ENT_QUOTES | ENT_SUBSTITUTE) ?></span><?php endforeach; ?>
                        <?php if ($item['since']): ?><span>Waiting since <?= date('j M', $item['since']) ?></span><?php endif; ?>
                        <?php if ($due !== null): ?>
                            <span class="dash-sign-due<?= $late ? ' is-late' : ($dueSoon ? ' is-soon' : '') ?>">
                                <i class="fas fa-calendar-day" aria-hidden="true"></i>
                                <?= $late ? 'Overdue, was ' . lcfirst($dueLabel) : $dueLabel ?> <?= date('j M Y', $due) ?>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
                <a href="<?= $url ?>" class="btn btn-sm btn-primary dash-sign-go" aria-label="<?= htmlspecialchars($item['go']) ?>: <?= $title ?>">
                    <?= htmlspecialchars($item['go']) ?> <i class="fas fa-arrow-right" aria-hidden="true"></i>
                </a>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php if (count($waiting_items) > $waiting_first): ?>
        <div class="dash-wait-more"><button type="button" class="btn btn-sm btn-soft" data-wait-all aria-expanded="false">See more (<?= count($waiting_items) - $waiting_first ?>)</button></div>
        <?php endif; ?>
        </div>
    </section>
    <script>
    (function () {
        const box = document.getElementById('dashWaiting'), first = <?= (int)$waiting_first ?>;
        const more = box.querySelector('[data-wait-all]');
        let kind = '', all = false;
        const draw = function () {
            let shown = 0, total = 0;
            box.querySelectorAll('.dash-sign-item').forEach(function (li) {
                const match = kind === '' || li.dataset.kind === kind;
                if (match) total++;
                li.hidden = !match || (!all && shown >= first);
                if (!li.hidden) shown++;
            });
            if (more) {
                more.parentNode.hidden = total <= first;
                more.textContent = all ? 'See less' : 'See more (' + (total - first) + ')';
                more.setAttribute('aria-expanded', all ? 'true' : 'false');
            }
        };
        box.addEventListener('click', function (ev) {
            const chip = ev.target.closest('[data-wait-kind]');
            if (chip) {
                kind = chip.dataset.waitKind;
                all = false;
                box.querySelectorAll('[data-wait-kind]').forEach(function (b) { b.setAttribute('aria-pressed', b === chip ? 'true' : 'false'); });
                draw();
            } else if (more && ev.target === more) {
                all = !all;
                draw();
            }
        });
    })();
    </script>
    <?php endif; ?>

    <!-- -- My tasks for today -------------------------------------- -->
    <?php if ($daily_tasks !== null):
        $task_todo = count($daily_tasks['open']);
        $task_done = count($daily_tasks['done']);
        $task_rows = array_merge($daily_tasks['open'], $daily_tasks['overdue'], $daily_tasks['done']);
        $task_today = date('Y-m-d');
    ?>
    <section class="panel dash-sign dash-tasks dash-collapsible is-collapsed" id="dashTasks" data-collapse-key="daily-tasks" aria-labelledby="dashTasksTitle">
        <div class="panel-head">
            <h3 id="dashTasksTitle">
                <button type="button" class="dash-collapse-btn" aria-expanded="false" aria-controls="dashBody-daily-tasks">
                    <i class="fas fa-list-check" style="color:var(--brand-500)" aria-hidden="true"></i>
                    My tasks for today
                    <span class="badge <?= $task_todo ? 'badge-pending' : 'badge-light' ?>"><?= $task_todo ?> to do</span>
                    <?php if ($daily_tasks['overdue_total']): ?><span class="badge badge-rejected"><?= $daily_tasks['overdue_total'] ?> overdue</span><?php endif; ?>
                    <?php if ($task_done): ?><span class="badge badge-approved"><?= $task_done ?> done</span><?php endif; ?>
                    <i class="fas fa-chevron-down dash-collapse-icon" aria-hidden="true"></i>
                </button>
            </h3>
        </div>
        <div id="dashBody-daily-tasks" hidden>
        <?php if (!$task_rows): ?>
            <div class="dash-empty"><i class="fas fa-list-check" aria-hidden="true"></i><p>No tasks planned for today.</p></div>
        <?php else: ?>
        <ul class="dash-sign-list">
            <?php foreach ($task_rows as $n => $task):
                $isDone = $task['status'] === 'Completed';
                $isLate = !$isDone && $task['task_date'] < $task_today;
                $inProgress = $task['status'] === 'In Progress';
                $dueAt = $task['task_due_at'] ? strtotime((string)$task['task_due_at']) : false;
                $timePassed = !$isDone && !$isLate && $dueAt && $dueAt < time();
                $details = mb_strimwidth(trim((string)preg_replace('/\s+/u', ' ', (string)$task['details'])), 0, 140, '...', 'UTF-8');
                $title = htmlspecialchars((string)$task['title'], ENT_QUOTES | ENT_SUBSTITUTE);
                $taskUrl = 'my-tasks?view=' . ($isLate ? 'overdue' : 'today');
            ?>
            <li class="dash-sign-item<?= $isLate ? ' is-late' : '' ?><?= $isDone ? ' is-done' : '' ?>"<?= $n >= $waiting_first ? ' data-task-extra hidden' : '' ?>>
                <span class="dash-sign-icon" aria-hidden="true"><i class="fas <?= $isDone ? 'fa-circle-check' : ($isLate ? 'fa-triangle-exclamation' : ($inProgress ? 'fa-spinner' : 'fa-list-check')) ?>"></i></span>
                <div class="dash-sign-main">
                    <a class="dash-sign-title" href="<?= $taskUrl ?>"><?= $title ?></a>
                    <?php if ($details !== ''): ?><div class="dash-sign-meta"><span><?= htmlspecialchars($details, ENT_QUOTES | ENT_SUBSTITUTE) ?></span></div><?php endif; ?>
                    <div class="dash-sign-meta">
                        <strong><?= htmlspecialchars((string)$task['status']) ?></strong>
                        <?php if ($isLate): ?>
                            <span class="dash-sign-due is-late"><i class="fas fa-calendar-day" aria-hidden="true"></i> Overdue, was for <?= date('j M Y', strtotime((string)$task['task_date'])) ?></span>
                        <?php elseif (!$isDone && $task['task_date'] > $task_today): ?>
                            <span class="dash-sign-due"><i class="fas fa-calendar-day" aria-hidden="true"></i> Ends <?= date('j M Y', strtotime((string)$task['task_date'])) ?></span>
                        <?php elseif ($dueAt && !$isDone): ?>
                            <span class="dash-sign-due<?= $timePassed ? ' is-late' : '' ?>"><i class="fas fa-clock" aria-hidden="true"></i> Due by <?= date('H:i', $dueAt) ?></span>
                        <?php endif; ?>
                        <?php if ($task['task_frequency'] === 'Weekly'): ?><span>Weekly priority</span><?php endif; ?>
                        <?php if ((int)$task['assigned_to'] !== (int)$user_id): ?>
                            <span>Working with <?= htmlspecialchars((string)$task['assignee_name'], ENT_QUOTES | ENT_SUBSTITUTE) ?></span>
                        <?php elseif ((int)$task['created_by'] !== (int)$user_id && $task['creator_name']): ?>
                            <span>From <?= htmlspecialchars((string)$task['creator_name'], ENT_QUOTES | ENT_SUBSTITUTE) ?></span>
                        <?php endif; ?>
                    </div>
                </div>
                <form method="post" action="my-tasks" class="dash-task-actions" data-row-menu>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="status">
                    <input type="hidden" name="return_to" value="dashboard">
                    <input type="hidden" name="task_id" value="<?= (int)$task['task_id'] ?>">
                    <?php if ($isDone): ?>
                        <button type="submit" name="status" value="Pending" class="btn btn-sm btn-soft" aria-label="Reopen: <?= $title ?>">Reopen</button>
                    <?php else: ?>
                        <?php if (!$inProgress): ?><button type="submit" name="status" value="In Progress" class="btn btn-sm btn-soft" aria-label="Start: <?= $title ?>">Start</button><?php endif; ?>
                        <button type="submit" name="status" value="Completed" class="btn btn-sm btn-primary" aria-label="Mark done: <?= $title ?>"><i class="fas fa-check" aria-hidden="true"></i> Done</button>
                    <?php endif; ?>
                </form>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <div class="dash-wait-more">
            <?php if (count($task_rows) > $waiting_first): ?><button type="button" class="btn btn-sm btn-soft" data-task-more aria-expanded="false">See more (<?= count($task_rows) - $waiting_first ?>)</button><?php endif; ?>
            <?php if ($daily_tasks['overdue_total'] > count($daily_tasks['overdue'])): ?><a href="my-tasks?view=overdue" class="btn btn-sm btn-soft">See all <?= $daily_tasks['overdue_total'] ?> overdue</a><?php endif; ?>
            <a href="my-tasks?view=today" class="btn btn-sm btn-soft"><?= $task_rows ? 'Open My Tasks' : 'Plan my day' ?></a>
        </div>
        </div>
    </section>
    <script>
    (function () {
        const box = document.getElementById('dashTasks');
        const more = box.querySelector('[data-task-more]');
        if (!more) return;
        const label = more.textContent;
        more.addEventListener('click', function () {
            const open = more.getAttribute('aria-expanded') !== 'true';
            box.querySelectorAll('[data-task-extra]').forEach(function (li) { li.hidden = !open; });
            more.setAttribute('aria-expanded', open ? 'true' : 'false');
            more.textContent = open ? 'See less' : label;
        });
    })();
    </script>
    <?php endif; ?>

    <?php if ($waiting_items || $daily_tasks !== null): ?>
    </div>
    <?php endif; ?>

    <!-- -- Stats strip (by role, see includes/dashboard-roles.php) -- -->
    <?php if ($role_dash['cards']): ?>
    <div class="stats-grid dash-stats">
        <?php foreach ($role_dash['cards'] as $c): $tag = $c['url'] !== '' ? 'a' : 'div'; ?>
        <<?= $tag ?> class="stat-card"<?= $c['url'] !== '' ? ' href="' . htmlspecialchars($c['url'], ENT_QUOTES) . '"' : '' ?><?= $c['title'] !== '' ? ' title="' . htmlspecialchars($c['title'], ENT_QUOTES) . '"' : '' ?>>
            <div class="stat-icon <?= $c['bg'] ?>"><i class="fas <?= $c['icon'] ?>" aria-hidden="true"></i></div>
            <div class="stat-info">
                <span class="stat-label"><?= htmlspecialchars($c['label']) ?></span>
                <span class="stat-value"><?= htmlspecialchars($c['value']) ?></span>
                <?php if ($c['sub'] !== ''): ?><span class="dash-stat-sub"><?= htmlspecialchars($c['sub']) ?></span><?php endif; ?>
            </div>
        </<?= $tag ?>>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- -- Tab Navigation -------------------------------------- -->
    <nav class="tab-nav dash-tab-nav" role="tablist">
        <?php foreach ($visible_tabs as $key => $tab): ?>
            <a
                href="?tab=<?= $key ?>"
                class="tab-btn<?= $active_tab === $key ? ' active' : '' ?>"
                role="tab"
                aria-selected="<?= $active_tab === $key ? 'true' : 'false' ?>"
            >
                <i class="fas <?= $tab['icon'] ?>"></i>
                <?= $tab['label'] ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <!-- ----------------------------------------------------------
         TAB: OVERVIEW
    ----------------------------------------------------------- -->
    <?php if ($active_tab === 'overview'): ?>

    <div class="dash-collapse-bar">
        <button type="button" class="btn btn-sm btn-soft" data-dash-collapse-all="expand">
            <i class="fas fa-up-right-and-down-left-from-center" aria-hidden="true"></i> Expand all
        </button>
        <button type="button" class="btn btn-sm btn-soft" data-dash-collapse-all="collapse">
            <i class="fas fa-down-left-and-up-right-to-center" aria-hidden="true"></i> Collapse all
        </button>
    </div>

    <!-- -- Panels for this role ------------------------------ -->
    <?php if ($role_dash['panels']): ?>
    <div class="dash-grid-2">
        <?php foreach ($role_dash['panels'] as $p): ?>
        <div class="panel dash-collapsible is-collapsed" data-collapse-key="<?= $p['key'] ?>">
            <div class="panel-head">
                <h3>
                    <button type="button" class="dash-collapse-btn" aria-expanded="false" aria-controls="dashBody-<?= $p['key'] ?>">
                        <i class="fas <?= $p['icon'] ?>" style="color:var(--brand-500)" aria-hidden="true"></i> <?= htmlspecialchars($p['title']) ?>
                        <i class="fas fa-chevron-down dash-collapse-icon" aria-hidden="true"></i>
                    </button>
                </h3>
                <?php if ($p['url'] !== ''): ?><a href="<?= htmlspecialchars($p['url'], ENT_QUOTES) ?>" class="btn btn-sm btn-soft">View All</a><?php endif; ?>
            </div>
            <div class="panel-body no-pad" id="dashBody-<?= $p['key'] ?>" hidden>
                <?php if (!$p['rows']): ?>
                    <div class="dash-empty"><i class="fas <?= $p['icon'] ?>" aria-hidden="true"></i><p><?= htmlspecialchars($p['empty']) ?></p></div>
                <?php endif; ?>
                <?php foreach ($p['rows'] as $item): ?>
                <div class="recent-item">
                    <div class="recent-item-head">
                        <a class="dash-sign-title" href="<?= htmlspecialchars($item['url'], ENT_QUOTES) ?>"><?= htmlspecialchars($item['title'], ENT_QUOTES | ENT_SUBSTITUTE) ?></a>
                        <span class="badge <?= $item['tone'] ?>"><?= htmlspecialchars($item['badge'], ENT_QUOTES | ENT_SUBSTITUTE) ?></span>
                    </div>
                    <div class="recent-meta">
                        <?php foreach ($item['meta'] as $bit): if (trim((string)$bit) === '') continue; ?><span><?= htmlspecialchars((string)$bit, ENT_QUOTES | ENT_SUBSTITUTE) ?></span><?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($show_programme_overview): ?>
    <div class="dash-grid-2">
        <!-- Program status donut -->
        <div class="panel dash-collapsible is-collapsed" data-collapse-key="program-status">
            <div class="panel-head">
                <h3>
                    <button type="button" class="dash-collapse-btn" aria-expanded="false" aria-controls="dashBody-program-status">
                        <i class="fas fa-sitemap" style="color:var(--brand-500)" aria-hidden="true"></i> Program Status
                        <i class="fas fa-chevron-down dash-collapse-icon" aria-hidden="true"></i>
                    </button>
                </h3>
            </div>
            <div class="panel-body" id="dashBody-program-status" hidden>
                <div class="chart-wrap"><canvas id="programStatusChart"></canvas></div>
            </div>
        </div>

        <!-- Project status donut -->
        <div class="panel dash-collapsible is-collapsed" data-collapse-key="project-status">
            <div class="panel-head">
                <h3>
                    <button type="button" class="dash-collapse-btn" aria-expanded="false" aria-controls="dashBody-project-status">
                        <i class="fas fa-project-diagram" style="color:var(--blue-fg)" aria-hidden="true"></i> Project Status
                        <i class="fas fa-chevron-down dash-collapse-icon" aria-hidden="true"></i>
                    </button>
                </h3>
            </div>
            <div class="panel-body" id="dashBody-project-status" hidden>
                <div class="chart-wrap"><canvas id="projectStatusChart"></canvas></div>
            </div>
        </div>
    </div>

    <!-- -- Overview quick-lists ------------------------------ -->
    <div class="dash-grid-2">
        <!-- Recent programs list -->
        <div class="panel dash-collapsible is-collapsed" data-collapse-key="recent-programs">
            <div class="panel-head">
                <h3>
                    <button type="button" class="dash-collapse-btn" aria-expanded="false" aria-controls="dashBody-recent-programs">
                        <i class="fas fa-sitemap" style="color:var(--brand-500)" aria-hidden="true"></i> Recent Programs <span class="badge badge-light dash-collapse-count"><?= count($recent_programs) ?></span>
                        <i class="fas fa-chevron-down dash-collapse-icon" aria-hidden="true"></i>
                    </button>
                </h3>
                <a href="programs" class="btn btn-sm btn-soft">View All</a>
            </div>
            <div class="panel-body no-pad" id="dashBody-recent-programs" hidden>
                <?php if (empty($recent_programs)): ?>
                    <div class="dash-empty"><i class="fas fa-sitemap"></i><p>No programs found</p></div>
                <?php else: ?>
                    <?php foreach ($recent_programs as $p): ?>
                    <div class="recent-item" style="--item-accent:var(--brand-500)">
                        <div class="recent-item-head">
                            <div>
                                <span class="recent-code"><?= htmlspecialchars($p['program_code']) ?></span>
                                <strong class="recent-name"><?= htmlspecialchars($p['program_name']) ?></strong>
                            </div>
                            <span class="badge <?= $p['status']==='Active' ? 'badge-issued' : ($p['status']==='Completed' ? 'badge-approved' : 'badge-pending') ?>">
                                <?= htmlspecialchars($p['status']) ?>
                            </span>
                        </div>
                        <div class="recent-meta">
                            <span><i class="fas fa-hand-holding-usd"></i> <?= htmlspecialchars($p['donor_name'] ?? 'N/A') ?></span>
                            <span><i class="fas fa-calendar"></i> <?= date('M Y', strtotime($p['start_date'])) ?></span>
                        </div>
                        <a href="program-details?id=<?= (int)$p['id'] ?>" class="btn btn-sm btn-soft" style="margin-top:8px;">
                            <i class="fas fa-eye"></i> View
                        </a>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Recent projects list -->
        <div class="panel dash-collapsible is-collapsed" data-collapse-key="recent-projects">
            <div class="panel-head">
                <h3>
                    <button type="button" class="dash-collapse-btn" aria-expanded="false" aria-controls="dashBody-recent-projects">
                        <i class="fas fa-project-diagram" style="color:var(--blue-fg)" aria-hidden="true"></i> Recent Projects <span class="badge badge-light dash-collapse-count"><?= count($recent_projects) ?></span>
                        <i class="fas fa-chevron-down dash-collapse-icon" aria-hidden="true"></i>
                    </button>
                </h3>
                <a href="projects" class="btn btn-sm btn-soft">View All</a>
            </div>
            <div class="panel-body no-pad" id="dashBody-recent-projects" hidden>
                <?php if (empty($recent_projects)): ?>
                    <div class="dash-empty"><i class="fas fa-project-diagram"></i><p>No projects found</p></div>
                <?php else: ?>
                    <?php foreach ($recent_projects as $p): ?>
                    <div class="recent-item" style="--item-accent:var(--blue-fg)">
                        <div class="recent-item-head">
                            <div>
                                <span class="recent-code" style="color:var(--blue-fg)"><?= htmlspecialchars($p['project_code']) ?></span>
                                <strong class="recent-name"><?= htmlspecialchars($p['project_name']) ?></strong>
                            </div>
                            <span class="badge <?= $p['status']==='Ongoing' ? 'badge-issued' : ($p['status']==='Completed' ? 'badge-approved' : ($p['status']==='Pending' ? 'badge-pending' : 'badge-rejected')) ?>">
                                <?= htmlspecialchars($p['status']) ?>
                            </span>
                        </div>
                        <div class="recent-meta">
                            <span><i class="fas fa-hand-holding-usd"></i> <?= htmlspecialchars($p['donor_name'] ?? 'N/A') ?></span>
                            <span><i class="fas fa-calendar"></i> <?= date('M Y', strtotime($p['start_date'])) ?></span>
                        </div>
                        <a href="project-details?id=<?= (int)$p['project_id'] ?>" class="btn btn-sm btn-soft" style="margin-top:8px;">
                            <i class="fas fa-eye"></i> View
                        </a>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php endif; // $show_programme_overview ?>

    <?php endif; ?>


    <!-- ----------------------------------------------------------
         TAB: PROGRAMS & PROJECTS
    ----------------------------------------------------------- -->
    <?php if ($active_tab === 'programs' && ($can_programs || $is_admin)): ?>

    <div class="dash-grid-2">
        <div class="panel">
            <div class="panel-head">
                <h3><i class="fas fa-sitemap" style="color:var(--brand-500)"></i> Program Status Distribution</h3>
            </div>
            <div class="panel-body">
                <div class="chart-wrap"><canvas id="programStatusChartTab"></canvas></div>
            </div>
        </div>
        <div class="panel">
            <div class="panel-head">
                <h3><i class="fas fa-project-diagram" style="color:var(--blue-fg)"></i> Project Status Distribution</h3>
            </div>
            <div class="panel-body">
                <div class="chart-wrap"><canvas id="projectStatusChartTab"></canvas></div>
            </div>
        </div>
    </div>

    <div class="dash-grid-2">
        <div class="panel">
            <div class="panel-head">
                <h3><i class="fas fa-sitemap" style="color:var(--brand-500)"></i> All Recent Programs</h3>
                <a href="programs" class="btn btn-sm btn-soft">View All</a>
            </div>
            <div class="panel-body no-pad">
                <?php foreach ($recent_programs as $p): ?>
                <div class="recent-item" style="--item-accent:var(--brand-500)">
                    <div class="recent-item-head">
                        <div>
                            <span class="recent-code"><?= htmlspecialchars($p['program_code']) ?></span>
                            <strong class="recent-name"><?= htmlspecialchars($p['program_name']) ?></strong>
                        </div>
                        <span class="badge <?= $p['status']==='Active' ? 'badge-issued' : ($p['status']==='Completed' ? 'badge-approved' : 'badge-pending') ?>">
                            <?= htmlspecialchars($p['status']) ?>
                        </span>
                    </div>
                    <div class="recent-meta">
                        <span><i class="fas fa-hand-holding-usd"></i> <?= htmlspecialchars($p['donor_name'] ?? 'N/A') ?></span>
                        <span><i class="fas fa-calendar"></i> <?= date('M Y', strtotime($p['start_date'])) ?></span>
                    </div>
                    <a href="program-details?id=<?= (int)$p['id'] ?>" class="btn btn-sm btn-soft" style="margin-top:8px;"><i class="fas fa-eye"></i> View</a>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="panel">
            <div class="panel-head">
                <h3><i class="fas fa-project-diagram" style="color:var(--blue-fg)"></i> All Recent Projects</h3>
                <a href="projects" class="btn btn-sm btn-soft">View All</a>
            </div>
            <div class="panel-body no-pad">
                <?php foreach ($recent_projects as $p): ?>
                <div class="recent-item" style="--item-accent:var(--blue-fg)">
                    <div class="recent-item-head">
                        <div>
                            <span class="recent-code" style="color:var(--blue-fg)"><?= htmlspecialchars($p['project_code']) ?></span>
                            <strong class="recent-name"><?= htmlspecialchars($p['project_name']) ?></strong>
                        </div>
                        <span class="badge <?= $p['status']==='Ongoing' ? 'badge-issued' : ($p['status']==='Completed' ? 'badge-approved' : ($p['status']==='Pending' ? 'badge-pending' : 'badge-rejected')) ?>">
                            <?= htmlspecialchars($p['status']) ?>
                        </span>
                    </div>
                    <div class="recent-meta">
                        <span><i class="fas fa-hand-holding-usd"></i> <?= htmlspecialchars($p['donor_name'] ?? 'N/A') ?></span>
                        <span><i class="fas fa-calendar"></i> <?= date('M Y', strtotime($p['start_date'])) ?></span>
                    </div>
                    <a href="project-details?id=<?= (int)$p['project_id'] ?>" class="btn btn-sm btn-soft" style="margin-top:8px;"><i class="fas fa-eye"></i> View</a>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <?php endif; ?>


    <!-- ----------------------------------------------------------
         TAB: PARTICIPANTS
    ----------------------------------------------------------- -->
    <?php if ($active_tab === 'participants' && $can_programs): ?>

    <div class="dash-grid-2">
        <div class="panel">
            <div class="panel-head">
                <h3><i class="fas fa-chart-line"></i> Participant Enrollment Trend (12 months)</h3>
            </div>
            <div class="panel-body">
                <div class="chart-wrap chart-tall"><canvas id="beneficiaryChart"></canvas></div>
            </div>
        </div>
        <div class="panel">
            <div class="panel-head">
                <h3><i class="fas fa-venus-mars"></i> Gender Distribution</h3>
            </div>
            <div class="panel-body">
                <div class="chart-wrap"><canvas id="genderChart"></canvas></div>
            </div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">
            <h3><i class="fas fa-wheelchair"></i> PWD Participation</h3>
        </div>
        <div class="panel-body">
            <div class="pwd-summary">
                <div class="pwd-stat">
                    <span class="pwd-number"><?= number_format((int)$pwd_stats['pwd_count']) ?></span>
                    <span class="pwd-label">PWD Participants</span>
                </div>
                <div class="pwd-stat">
                    <span class="pwd-number"><?= number_format((int)$pwd_stats['total_count']) ?></span>
                    <span class="pwd-label">Total Active Participants</span>
                </div>
                <div class="pwd-stat">
                    <span class="pwd-number" style="color:var(--green-fg)">
                        <?= $pwd_stats['total_count'] > 0 ? round(($pwd_stats['pwd_count']/$pwd_stats['total_count'])*100, 1) : 0 ?>%
                    </span>
                    <span class="pwd-label">PWD Inclusion Rate</span>
                </div>
            </div>
            <!-- PWD progress bar -->
            <?php $pwd_pct = $pwd_stats['total_count'] > 0 ? min(100, round(($pwd_stats['pwd_count']/$pwd_stats['total_count'])*100,1)) : 0; ?>
            <div style="margin-top:16px;">
                <div style="display:flex;justify-content:space-between;font-size:12px;color:var(--ink-300);margin-bottom:6px;">
                    <span>PWD inclusion</span><span><?= $pwd_pct ?>%</span>
                </div>
                <div class="progress-track">
                    <div class="progress-fill" style="width:<?= $pwd_pct ?>%;background:var(--green-fg);"></div>
                </div>
            </div>
        </div>
    </div>

    <?php endif; ?>


    <!-- ----------------------------------------------------------
         TAB: INDICATORS
    ----------------------------------------------------------- -->
    <?php if ($active_tab === 'indicators' && $can_indicators): ?>

    <div class="panel">
        <div class="panel-head">
            <h3><i class="fas fa-chart-bar"></i> Indicator Achievement Status</h3>
        </div>
        <div class="panel-body">
            <div class="chart-wrap"><canvas id="indicatorChart"></canvas></div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">
            <h3><i class="fas fa-trophy"></i> Top Performing Indicators</h3>
            <a href="indicators" class="btn btn-sm btn-soft">View All</a>
        </div>
        <div class="panel-body">
            <?php if (empty($indicators_performance)): ?>
                <div class="dash-empty"><i class="fas fa-chart-line"></i><p>No indicators found</p></div>
            <?php else: ?>
                <?php foreach ($indicators_performance as $ind):
                    $pct   = (float)$ind['achievement_percentage'];
                    $color = $pct >= 100 ? 'var(--green-fg)' : ($pct >= 50 ? 'var(--amber-fg)' : 'var(--red-fg)');
                    $track = $pct >= 100 ? '#16a34a' : ($pct >= 50 ? '#d97706' : '#dc2626');
                ?>
                <div class="indicator-row">
                    <div class="indicator-info">
                        <strong class="indicator-name"><?= htmlspecialchars($ind['indicator_name']) ?></strong>
                        <span class="indicator-ctx">
                            <?php if ($ind['context_type']==='Program'): ?>
                                <i class="fas fa-sitemap" style="color:var(--brand-500)"></i>
                                <span style="color:var(--brand-500)"><?= htmlspecialchars($ind['context_code']) ?></span>
                            <?php elseif ($ind['context_type']==='Project'): ?>
                                <i class="fas fa-project-diagram" style="color:var(--blue-fg)"></i>
                                <span style="color:var(--blue-fg)"><?= htmlspecialchars($ind['context_code']) ?></span>
                            <?php else: ?>
                                <i class="fas fa-folder"></i> General
                            <?php endif; ?>
                        </span>
                    </div>
                    <div class="indicator-right">
                        <span class="indicator-pct" style="color:<?= $color ?>"><?= number_format($pct, 1) ?>%</span>
                        <div class="progress-track" style="width:200px;">
                            <div class="progress-fill" style="width:<?= min($pct,100) ?>%;background:<?= $track ?>;"></div>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <?php endif; ?>


    <!-- ----------------------------------------------------------
         TAB: KPIs & HR
    ----------------------------------------------------------- -->
    <?php if ($active_tab === 'kpi_hr' && $can_kpi_hr): ?>

    <div class="dash-grid-2">
        <div class="panel">
            <div class="panel-head">
                <h3><i class="fas fa-bullseye"></i> KPI Status Distribution (<?= date('Y') ?>)</h3>
            </div>
            <div class="panel-body">
                <div class="chart-wrap"><canvas id="kpiStatusChart"></canvas></div>
            </div>
        </div>
        <div class="panel">
            <div class="panel-head">
                <h3><i class="fas fa-user-circle"></i> Employee Profile Status</h3>
            </div>
            <div class="panel-body">
                <div class="chart-wrap"><canvas id="profileStatusChart"></canvas></div>
            </div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">
            <h3><i class="fas fa-chart-area"></i> KPI Submission Trend (6 months)</h3>
        </div>
        <div class="panel-body">
            <div class="chart-wrap chart-tall"><canvas id="kpiTrendChart"></canvas></div>
        </div>
    </div>

    <?php if (!empty($dept_kpi_stats)): ?>
    <div class="panel">
        <div class="panel-head">
            <h3><i class="fas fa-building"></i> Department KPI Performance</h3>
            <a href="kpi-reports" class="btn btn-sm btn-soft">View Reports</a>
        </div>
        <div class="panel-body">
            <div class="chart-wrap chart-tall"><canvas id="deptKpiChart"></canvas></div>
        </div>
    </div>
    <?php endif; ?>

    <?php endif; ?>


    <!-- ----------------------------------------------------------
         TAB: EVENTS
    ----------------------------------------------------------- -->
    <?php if ($active_tab === 'events'): ?>

    <div class="panel">
        <div class="panel-head">
            <h3><i class="fas fa-calendar-alt"></i> Upcoming Events</h3>
            <a href="events" class="btn btn-sm btn-soft">View All</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>Event</th>
                    <th>Type</th>
                    <th>Date</th>
                    <th>Time</th>
                    <th>Venue</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php if (empty($upcoming_events)): ?>
                    <tr>
                        <td colspan="7" style="text-align:center;padding:48px 16px;color:var(--ink-200);font-size:13px;">
                            <i class="fas fa-calendar-xmark" style="display:block;font-size:1.6rem;margin-bottom:10px;opacity:.3;"></i>
                            No upcoming events scheduled.
                        </td>
                    </tr>
                <?php endif; ?>
                <?php foreach ($upcoming_events as $ev):
                    $type_badge = ['Training'=>'badge-pending','Workshop'=>'badge-approved','Meeting'=>'badge-assigned','Conference'=>'badge-issued','Other'=>'badge-returned'][$ev['event_type']] ?? 'badge-returned';
                ?>
                <tr>
                    <td><strong><?= htmlspecialchars($ev['event_title']) ?></strong></td>
                    <td><span class="badge <?= $type_badge ?>"><?= htmlspecialchars($ev['event_type']) ?></span></td>
                    <td class="note"><?= date('d M Y', strtotime($ev['event_date'])) ?></td>
                    <td class="note"><?= $ev['start_time'] ? date('h:i A', strtotime($ev['start_time'])) : 'TBA' ?></td>
                    <td class="note"><?= htmlspecialchars($ev['venue'] ?? 'TBA') ?></td>
                    <td>
                        <span class="badge <?= $ev['event_status']==='Planned' ? 'badge-pending' : 'badge-approved' ?>">
                            <?= htmlspecialchars($ev['event_status']) ?>
                        </span>
                    </td>
                    <td>
                        <a href="event-attendance?id=<?= (int)$ev['event_id'] ?>" class="btn btn-sm btn-soft" title="Attendance">
                            <i class="fas fa-users"></i>
                        </a>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php endif; ?>

</div><!-- /.assets-wrap -->

<script>
/* Collapsible overview panels: collapsed by default; state remembered per browser. */
(function () {
    var panels = Array.prototype.slice.call(document.querySelectorAll('.dash-collapsible'));
    if (!panels.length) return;

    function storeKey(panel) { return 'ims.dashboard.collapsed.' + panel.dataset.collapseKey; }

    function setOpen(panel, open, remember) {
        var btn = panel.querySelector('.dash-collapse-btn');
        var body = document.getElementById(btn.getAttribute('aria-controls'));
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        panel.classList.toggle('is-collapsed', !open);
        if (body) body.hidden = !open;
        if (remember) {
            try { localStorage.setItem(storeKey(panel), open ? '0' : '1'); } catch (e) {}
        }
    }

    panels.forEach(function (panel) {
        var collapsed = true;
        // Today's tasks start collapsed on every visit, except right after
        // Start / Done / Reopen, which come back to dashboard#dashTasks.
        var remembers = panel.id !== 'dashTasks';
        if (remembers) {
            try { collapsed = localStorage.getItem(storeKey(panel)) !== '0'; } catch (e) {}
        } else if (location.hash === '#dashTasks') {
            collapsed = false;
            history.replaceState(null, '', location.pathname + location.search);
        }
        setOpen(panel, !collapsed, false);
        panel.querySelector('.dash-collapse-btn').addEventListener('click', function () {
            setOpen(panel, this.getAttribute('aria-expanded') !== 'true', remembers);
        });
    });

    document.querySelectorAll('[data-dash-collapse-all]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var open = btn.dataset.dashCollapseAll === 'expand';
            // The waiting list and today's tasks at the top have their own buttons.
            panels.forEach(function (panel) { if (!panel.classList.contains('dash-sign')) setOpen(panel, open, true); });
        });
    });
})();

Chart.defaults.font.family = getComputedStyle(document.documentElement).getPropertyValue('--font-body') || 'DM Sans, sans-serif';
Chart.defaults.font.size   = 12;
Chart.defaults.color       = '#374151';

const COLORS = {
    green:  '#16a34a',
    blue:   '#1d4ed8',
    amber:  '#d97706',
    red:    '#dc2626',
    slate:  '#475569',
    purple: '#7c3aed',
    brand:  '#f97316',
};

const donutOpts = (extra = {}) => ({
    responsive: true,
    maintainAspectRatio: false,
    plugins: {
        legend: { position: 'bottom', labels: { padding: 14, font: { size: 12 } } },
        tooltip: {
            callbacks: {
                label: ctx => {
                    const total = ctx.dataset.data.reduce((a,b)=>a+b,0);
                    const pct   = total > 0 ? ((ctx.parsed/total)*100).toFixed(1) : 0;
                    return `${ctx.label}: ${ctx.parsed} (${pct}%)`;
                }
            }
        }
    },
    ...extra
});

const lineOpts = (color) => ({
    responsive: true,
    maintainAspectRatio: false,
    scales: { y: { beginAtZero: true, ticks: { callback: v => Number.isInteger(v) ? v : '' } } },
    plugins: { legend: { display: false }, tooltip: { backgroundColor: 'rgba(13,17,23,.85)', padding: 12 } }
});

// -- Program Status ---------------------------------------------
// Overview tab uses #programStatusChart, Programs tab uses #programStatusChartTab (unique ids).
const programCtx = document.getElementById('programStatusChart') || document.getElementById('programStatusChartTab');
if (programCtx) {
    new Chart(programCtx, {
        type: 'doughnut',
        data: {
            labels: ['Active','Completed','Pending','Cancelled'],
            datasets: [{ data: [<?= $program_status['Active'] ?>,<?= $program_status['Completed'] ?>,<?= $program_status['Pending'] ?>,<?= $program_status['Cancelled'] ?>], backgroundColor: [COLORS.green, COLORS.blue, COLORS.amber, COLORS.red], borderWidth: 2, borderColor: '#fff' }]
        },
        options: donutOpts()
    });
}

// -- Project Status ---------------------------------------------
const projectCtx = document.getElementById('projectStatusChart') || document.getElementById('projectStatusChartTab');
if (projectCtx) {
    new Chart(projectCtx, {
        type: 'doughnut',
        data: {
            labels: ['Ongoing','Completed','Pending','Cancelled'],
            datasets: [{ data: [<?= $project_status['Ongoing'] ?>,<?= $project_status['Completed'] ?>,<?= $project_status['Pending'] ?>,<?= $project_status['Cancelled'] ?>], backgroundColor: [COLORS.green, COLORS.blue, COLORS.amber, COLORS.red], borderWidth: 2, borderColor: '#fff' }]
        },
        options: donutOpts()
    });
}

// -- Beneficiary Trend ------------------------------------------
const benCtx = document.getElementById('beneficiaryChart');
if (benCtx) {
    new Chart(benCtx, {
        type: 'line',
        data: {
            labels: <?= json_encode($beneficiary_labels) ?>,
            datasets: [{ label: 'Enrolled', data: <?= json_encode($beneficiary_trend) ?>, borderColor: COLORS.brand, backgroundColor: 'rgba(249,115,22,.1)', tension: .4, fill: true, borderWidth: 3, pointBackgroundColor: COLORS.brand, pointBorderColor: '#fff', pointBorderWidth: 2, pointRadius: 4 }]
        },
        options: lineOpts(COLORS.brand)
    });
}

// -- Indicator Achievement --------------------------------------
const indCtx = document.getElementById('indicatorChart');
if (indCtx) {
    new Chart(indCtx, {
        type: 'bar',
        data: {
            labels: ['Achieved (=100%)', 'On Track (50-99%)', 'Below Target (<50%)'],
            datasets: [{ data: [<?= $indicator_achievement['achieved'] ?>,<?= $indicator_achievement['on_track'] ?>,<?= $indicator_achievement['below_target'] ?>], backgroundColor: [COLORS.green, COLORS.amber, COLORS.red], borderWidth: 0 }]
        },
        options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true, ticks: { callback: v => Number.isInteger(v) ? v : '' } } }, plugins: { legend: { display: false } } }
    });
}

// -- Gender -----------------------------------------------------
const genderCtx = document.getElementById('genderChart');
if (genderCtx) {
    new Chart(genderCtx, {
        type: 'pie',
        data: {
            labels: ['Male','Female','Other'],
            datasets: [{ data: [<?= $gender_distribution['Male'] ?>,<?= $gender_distribution['Female'] ?>,<?= $gender_distribution['Other'] ?>], backgroundColor: [COLORS.blue,'#db2777',COLORS.purple], borderWidth: 2, borderColor: '#fff' }]
        },
        options: donutOpts()
    });
}

// -- KPI Status -------------------------------------------------
const kpiCtx = document.getElementById('kpiStatusChart');
if (kpiCtx) {
    new Chart(kpiCtx, {
        type: 'pie',
        data: {
            labels: ['Draft','Submitted','Approved','Rejected','Completed'],
            datasets: [{ data: [<?= $kpi_status_dist['Draft'] ?>,<?= $kpi_status_dist['Submitted'] ?>,<?= $kpi_status_dist['Approved'] ?>,<?= $kpi_status_dist['Rejected'] ?>,<?= $kpi_status_dist['Completed'] ?>], backgroundColor: [COLORS.slate, COLORS.blue, COLORS.green, COLORS.red, '#059669'], borderWidth: 2, borderColor: '#fff' }]
        },
        options: donutOpts()
    });
}

// -- Employee Profile -------------------------------------------
const profileCtx = document.getElementById('profileStatusChart');
if (profileCtx) {
    new Chart(profileCtx, {
        type: 'doughnut',
        data: {
            labels: ['Approved','Submitted','Draft','Rejected'],
            datasets: [{ data: [<?= $profile_stats['Approved'] ?>,<?= $profile_stats['Submitted'] ?>,<?= $profile_stats['Draft'] ?>,<?= $profile_stats['Rejected'] ?>], backgroundColor: [COLORS.green, COLORS.blue, COLORS.slate, COLORS.red], borderWidth: 2, borderColor: '#fff' }]
        },
        options: donutOpts()
    });
}

// -- KPI Trend --------------------------------------------------
const kpiTrendCtx = document.getElementById('kpiTrendChart');
if (kpiTrendCtx) {
    new Chart(kpiTrendCtx, {
        type: 'line',
        data: {
            labels: <?= json_encode($kpi_submission_labels) ?>,
            datasets: [{ label: 'KPIs Submitted', data: <?= json_encode($kpi_submission_trend) ?>, borderColor: COLORS.purple, backgroundColor: 'rgba(124,58,237,.12)', tension: .4, fill: true, borderWidth: 3, pointBackgroundColor: COLORS.purple, pointBorderColor: '#fff', pointBorderWidth: 2, pointRadius: 5 }]
        },
        options: lineOpts(COLORS.purple)
    });
}

// -- Dept KPI ---------------------------------------------------
<?php if (!empty($dept_kpi_stats)): ?>
const deptCtx = document.getElementById('deptKpiChart');
if (deptCtx) {
    const avgAchievement = <?= json_encode(array_column($dept_kpi_stats, 'avg_achievement')) ?>;
    new Chart(deptCtx, {
        type: 'bar',
        data: {
            labels: <?= json_encode(array_column($dept_kpi_stats, 'department_name')) ?>,
            datasets: [
                { label: 'Total KPIs',    data: <?= json_encode(array_column($dept_kpi_stats, 'total_kpis')) ?>,    backgroundColor: COLORS.blue,  borderWidth: 0 },
                { label: 'Approved KPIs', data: <?= json_encode(array_column($dept_kpi_stats, 'approved_kpis')) ?>, backgroundColor: COLORS.green, borderWidth: 0 }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            indexAxis: 'y',
            scales: { x: { beginAtZero: true, ticks: { callback: v => Number.isInteger(v) ? v : '' } } },
            plugins: {
                legend: { position: 'top', labels: { padding: 14 } },
                tooltip: { backgroundColor:'rgba(13,17,23,.85)', padding:12, callbacks: { afterLabel: ctx => `Avg Achievement: ${parseFloat(avgAchievement[ctx.dataIndex]).toFixed(1)}%` } }
            }
        }
    });
}
<?php endif; ?>
</script>

<?php include 'includes/footer.php'; ?>