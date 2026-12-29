<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Leave (see includes/leave.php)
|--------------------------------------------------------------------------
| view=mine       balances, request leave, my requests (every staff member)
| view=calendar   month calendar of approved leave (all staff)
| view=approvals  requests waiting for me (supervisors, HR)
| view=dashboard  who is on leave, returns, upcoming, balances (HR, Admin, ED)
| view=setup      leave types, holidays, adjustments, record leave (HR)
*/

$page_title = 'Leave';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/leave.php';
check_role(IMS_STAFF_ROLES);

$uid = (int)$_SESSION['user_id'];
$e = 'hr_h';

if (!leave_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="card"><div class="card-body"><div class="alert alert-warning">Leave is unavailable right now. Please try again later.</div></div></div>';
    include 'includes/footer.php';
    exit;
}

$isManager = leave_can_manage();
$canViewAll = leave_can_view_all();
$reports = leave_reports_of($conn, $uid);
$canApprove = $isManager || $reports || leave_pending_for($conn, $uid, false);
$covering = leave_covering($conn, $uid);

// Leave form PDF: requester, approver, person covering, HR / leave dashboard users.
if (isset($_GET['doc'])) {
    $docReq = leave_request($conn, (int)$_GET['doc']);
    if (!$docReq || !leave_can_view_doc($conn, $docReq, $uid, $canViewAll)) {
        http_response_code(404);
        exit('Leave form not found.');
    }
    $built = leave_pdf($conn, (int)$docReq['request_id']);
    if ($built['pdf'] === null) {
        http_response_code(500);
        exit($built['error']);
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . (isset($_GET['download']) ? 'attachment' : 'inline') . '; filename="' . $built['file'] . '"');
    header('X-Content-Type-Options: nosniff');
    echo $built['pdf'];
    exit;
}

$canDelete = ims_allowed('leave.delete', ['Administrator'], 'Delete upcoming leave');
$views = ['mine' => 'My leave'];
if (leave_can_see_calendar()) {
    $views['calendar'] = 'Leave calendar';
}
if ($covering) {
    $views['covering'] = 'Covering';
}
if ($canApprove) {
    $views['approvals'] = 'Approvals';
}
if ($canViewAll) {
    $views['dashboard'] = 'Leave dashboard';
}
if ($isManager) {
    $views['setup'] = 'Setup';
}
$view = array_key_exists((string)($_GET['view'] ?? ''), $views) ? (string)$_GET['view'] : ($canViewAll ? 'dashboard' : 'mine');
$year = max(2000, min(2100, (int)($_GET['year'] ?? date('Y'))));

/*
|--------------------------------------------------------------------------
| Actions
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $action = (string)($_POST['action'] ?? '');
    $needsManager = in_array($action, ['record', 'save_types', 'add_holiday', 'delete_holiday', 'adjust', 'delete_adjustment'], true);
    if ($needsManager && !$isManager) {
        $result = hr_result(false, 'You do not have permission to do that.');
    } else {
        $result = match ($action) {
            'request' => leave_submit($conn, $_POST, $uid),
            'cancel' => leave_cancel($conn, (int)($_POST['request_id'] ?? 0), $uid, $isManager),
            'decide' => leave_decide($conn, (array)($_POST['request_ids'] ?? []), (string)($_POST['decision'] ?? ''), (string)($_POST['note'] ?? ''), $uid, $isManager),
            'record' => leave_submit($conn, $_POST, $uid, (int)($_POST['user_id'] ?? 0)),
            'save_types' => leave_save_types($conn, $_POST),
            'add_holiday' => leave_add_holiday($conn, (string)($_POST['holiday_date'] ?? ''), (string)($_POST['name'] ?? '')),
            'delete_holiday' => leave_delete_holiday($conn, (string)($_POST['holiday_date'] ?? '')),
            'adjust' => leave_adjust($conn, $_POST, $uid),
            'delete_upcoming' => $canDelete
                ? leave_delete_upcoming($conn, (array)($_POST['request_ids'] ?? []), $uid)
                : hr_result(false, 'You do not have permission to delete leave.'),
            'delete_adjustment' => leave_delete_adjustment($conn, (int)($_POST['adjustment_id'] ?? 0)),
            default => hr_result(false, 'Unknown action.'),
        };
    }
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];
    $back = array_key_exists((string)($_POST['return_view'] ?? ''), $views) ? (string)$_POST['return_view'] : $view;
    header('Location: leave?view=' . $back . (isset($_POST['return_year']) ? '&year=' . (int)$_POST['return_year'] : ''), true, 303);
    exit;
}

/*
|--------------------------------------------------------------------------
| Data
|--------------------------------------------------------------------------
*/
$today = date('Y-m-d');
$types = leave_types($conn);
$tracked = array_values(array_filter($types, fn($t) => (int)$t['tracks_balance'] === 1));
$staff = leave_staff($conn);

// CSV export of balances (dashboard).
if ($view === 'dashboard' && ($_GET['export'] ?? '') === 'balances') {
    $balances = leave_balances($conn, $year);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="leave-balances-' . $year . '.csv"');
    $out = fopen('php://output', 'w');
    $head = ['Staff', 'Job title', 'Department', 'Supervisor'];
    foreach ($tracked as $t) {
        array_push($head, $t['name'] . ' entitlement', $t['name'] . ' adjustments', $t['name'] . ' taken', $t['name'] . ' pending', $t['name'] . ' remaining');
    }
    fputcsv($out, $head);
    foreach ($staff as $sid => $s) {
        $row = [$s['name'], $s['job_title'], $s['department_name'], $s['supervisor_name']];
        foreach ($tracked as $t) {
            $b = $balances[$sid][(int)$t['type_id']] ?? null;
            array_push($row, ...($b ? [$b['entitlement'], $b['adjustment'], $b['taken'], $b['pending'], $b['remaining']] : ['', '', '', '', '']));
        }
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

$myBalances = leave_balances($conn, (int)date('Y'), [$uid])[$uid] ?? [];
$myRequests = $view === 'mine' ? leave_my_requests($conn, $uid) : [];
$pending = $view === 'approvals' ? leave_pending_for($conn, $uid, $isManager) : [];
$decided = $view === 'approvals' ? leave_decided_for($conn, $uid, $isManager) : [];
$pendingBalances = [];
if ($pending) {
    $pendingBalances = leave_balances($conn, (int)date('Y'), array_unique(array_map(fn($r) => (int)$r['user_id'], $pending)));
}

if ($view === 'dashboard') {
    $onLeave = leave_on_leave($conn, $today);
    $upcoming = leave_upcoming($conn, $today, 30);
    $returningThisWeek = array_filter($onLeave, fn($r) => $r['return_date'] <= date('Y-m-d', strtotime('+7 days')));
    $balances = leave_balances($conn, $year);
    $pendingCount = leave_pending_count($conn);
    $deptFilter = (int)($_GET['department'] ?? 0);
    $q = mb_strtolower(trim((string)($_GET['q'] ?? '')));
    $departments = hr_departments($conn);
    $contracts = hr_contracts($conn, HR_CONTRACT_NOTICE_DAYS, true);
    // Same permission as employee-profile-view.php: open each staff member's HR file.
    $canOpenFiles = ims_allowed('employees.view_all', ['Administrator', 'Programs Lead', 'MEAL Lead', 'Operations/Admin', 'HR', 'Executive Director'], "View any employee's profile (not just their own)");
    $contractReminded = hr_contract_reminded($conn);
}
if ($view === 'calendar') {
    $month = DateTimeImmutable::createFromFormat('!Y-m', (string)($_GET['month'] ?? '')) ?: new DateTimeImmutable('first day of this month midnight');
    if ((int)$month->format('Y') < 2000 || (int)$month->format('Y') > 2100) {
        $month = new DateTimeImmutable('first day of this month midnight');
    }
    $monthEnd = $month->modify('last day of this month');
    $calStart = $month->modify('-' . ((int)$month->format('N') - 1) . ' days');
    $calEnd = $monthEnd->modify('+' . (7 - (int)$monthEnd->format('N')) . ' days');
    $calDept = max(0, (int)($_GET['department'] ?? 0));
    $calRows = leave_calendar($conn, $calStart->format('Y-m-d'), $calEnd->format('Y-m-d'), $uid, $calDept);
    $calList = array_filter($calRows, fn($r) => $r['start_date'] <= $monthEnd->format('Y-m-d') && $r['end_date'] >= $month->format('Y-m-d'));
    $calHolidays = leave_holidays_between($conn, $calStart->format('Y-m-d'), $calEnd->format('Y-m-d'));
    $awayToday = leave_calendar($conn, $today, $today, $uid, $calDept);
    $showType = (bool)array_filter($calList, fn($r) => $r['type_name'] !== '');
    $departments = hr_departments($conn);
    $calLink = fn(string $m) => 'leave?view=calendar&month=' . $m . ($calDept ? '&department=' . $calDept : '');
}
if ($view === 'setup') {
    $allTypes = leave_types($conn, false);
    $holidays = leave_holidays($conn, $year);
    $adjustments = leave_adjustments($conn, $year);
}

$staffOptions = hr_staff_users($conn);   // anyone can cover
// People who get leave (no consultants, interns, reviewers) for "Record leave".
$leaveStaffOptions = array_values(array_filter($staffOptions, fn($s) => leave_no_leave_reason($conn, (int)$s['user_id']) === null));
$myNoLeave = leave_no_leave_reason($conn, $uid);
$myGender = leave_gender($conn, $uid);
$myTypes = leave_types_for($conn, $types, $uid);
$hiddenGenderTypes = count($types) - count($myTypes);
$badge = fn(string $s) => '<span class="badge ' . (LEAVE_STATUSES[$s] ?? 'badge-secondary') . '">' . hr_h($s) . '</span>';

/** Tab buttons for includes/page-tabs.php: panel id => [label, icon, count]; the first is active. */
$tabNav = static function (string $label, array $tabs) use ($e): string {
    $html = '<div class="tab-nav" role="tablist" aria-label="' . $e($label) . '">';
    $first = true;
    foreach ($tabs as $id => [$text, $icon, $count]) {
        $html .= '<button type="button" role="tab" id="' . $id . '-btn" class="tab-btn' . ($first ? ' active' : '')
            . '" aria-controls="' . $id . '" aria-selected="' . ($first ? 'true' : 'false') . '"><i class="fas ' . $icon
            . '" aria-hidden="true"></i> ' . $e($text) . ($count ? ' <span class="badge">' . (int)$count . '</span>' : '') . '</button>';
        $first = false;
    }
    return $html . '</div>';
};

include 'includes/header.php';
?>
<link rel="stylesheet" href="css/hr.css">
<script src="js/hr-ui.js"></script>
<style>
.lv-bal { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(200px, 100%), 1fr)); gap: 14px; }
.lv-bal-card { border: 1px solid var(--border); border-radius: var(--radius-md, 10px); padding: 14px; background: var(--surface-card); }
.lv-bal-card .n { font-size: 28px; font-weight: 800; color: var(--ink-900); line-height: 1.1; font-variant-numeric: tabular-nums; }
.lv-bal-card .lbl { font-weight: 700; color: var(--ink-700); margin-bottom: 4px; }
.lv-num { font-variant-numeric: tabular-nums; text-align: right; white-space: nowrap; }
.lv-low { color: var(--red-fg); font-weight: 700; }
.lv-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.lv-filters .form-control { width: auto; }
.lv-calc { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; border: 1px solid var(--border); border-radius: var(--radius-md, 10px); padding: 10px 12px; background: var(--surface-muted, #f7f8fa); }
.lv-calc .lbl { display: block; font-size: 12px; color: var(--ink-600, #667); }
.lv-calc .v { font-weight: 700; color: var(--ink-900); font-variant-numeric: tabular-nums; }
.lv-calc .v.lv-low { color: var(--red-fg); }
@media (max-width: 560px) { .lv-calc { grid-template-columns: 1fr; } }
.lv-cover { border: 1px solid var(--border); border-radius: var(--radius-md, 10px); padding: 10px; display: flex; flex-direction: column; gap: 8px; }
.lv-cover-picked { display: flex; flex-wrap: wrap; gap: 6px; min-height: 26px; align-items: center; }
.lv-cover-chip { display: inline-flex; align-items: center; gap: 6px; background: var(--brand-50, #eef4ff); color: var(--ink-900); border-radius: 999px; padding: 3px 4px 3px 10px; font-size: 13px; font-weight: 600; }
.lv-cover-chip button { border: 0; background: transparent; cursor: pointer; color: var(--ink-600, #667); padding: 0 6px; font-size: 15px; line-height: 1; }
.lv-cover-list { max-height: 180px; overflow-y: auto; display: grid; grid-template-columns: repeat(auto-fill, minmax(min(210px, 100%), 1fr)); gap: 2px 12px; }
.lv-cover-item { display: flex; align-items: center; gap: 6px; padding: 4px 2px; margin: 0; font-weight: 400; cursor: pointer; }
.lv-cover-item small { margin-left: auto; }
.lv-cover-item[hidden] { display: none !important; }
.lv-cal { margin: 12px 0; border: 1px solid var(--border); border-radius: var(--radius-md, 10px); overflow: hidden; }
.lv-cal-head, .lv-week { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); }
.lv-cal-head span { padding: 8px 4px; text-align: center; font-size: 12px; font-weight: 800; color: var(--ink-500); background: var(--surface-hover); }
.lv-week { border-top: 1px solid var(--border); min-height: 96px; }
.lv-day { border-right: 1px solid var(--border); padding: 5px 6px; font-size: 12px; font-weight: 700; color: var(--ink-700); min-width: 0; }
.lv-day:nth-child(7) { border-right: 0; }
.lv-day.is-off { background: var(--surface-hover); }
.lv-day.is-other { color: var(--ink-300); font-weight: 500; }
.lv-day.is-today b { background: var(--brand-600); color: #fff; border-radius: 999px; padding: 2px 7px; }
.lv-day small { font-weight: 600; color: var(--red-fg); margin-left: 4px; }
.lv-bar { z-index: 1; margin: 0 3px 3px; padding: 3px 7px; border-radius: 6px; font-size: 12px; font-weight: 700; line-height: 1.35; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; text-decoration: none; border: 1px solid currentColor; }
.lv-bar.from-before { margin-left: 0; border-left: 0; border-radius: 0 6px 6px 0; }
.lv-bar.goes-on { margin-right: 0; border-right: 0; border-radius: 6px 0 0 6px; }
.lv-bar.from-before.goes-on { border-radius: 0; }
.lv-bar:hover, .lv-bar:focus-visible { text-decoration: underline; }
.lv-c0 { background: var(--blue-bg); color: var(--blue-fg); } .lv-c1 { background: var(--green-bg); color: var(--green-fg); }
.lv-c2 { background: var(--purple-bg); color: var(--purple-fg); } .lv-c3 { background: var(--amber-bg); color: var(--amber-fg); }
.lv-c4 { background: var(--teal-bg); color: var(--teal-fg); } .lv-c5 { background: var(--brand-50); color: var(--brand-700); }
.lv-cal-row:target td { background: var(--brand-50); }
@media (max-width: 640px) { .lv-week { min-height: 72px; } .lv-day { padding: 4px; } .lv-day small { display: none; } .lv-bar { font-size: 10px; padding: 2px 3px; margin: 0 1px 2px; } }
</style>

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-umbrella-beach" aria-hidden="true"></i> Leave</h1>
            <p><?= $canViewAll ? 'Who is on leave and when they return, leave balances, contracts ending and each staff member&rsquo;s HR file.' : 'Request leave, see your balance and approve your team&rsquo;s requests.' ?></p>
        </div>
        <div class="hero-actions">
            <button type="button" class="btn btn-primary" onclick="openModal('lvRequestModal')"><i class="fas fa-plus" aria-hidden="true"></i> Request leave</button>
            <?php if ($isManager): ?><button type="button" class="btn" onclick="openModal('lvRecordModal')"><i class="fas fa-pen-to-square" aria-hidden="true"></i> Record leave for staff</button><?php endif; ?>
        </div>
    </div>

    <?php if (count($views) > 1): ?>
    <div class="card hr-tabbar">
        <nav class="tab-nav" aria-label="Leave views">
            <?php foreach ($views as $key => $label):
                $icon = ['mine' => 'fa-user', 'calendar' => 'fa-calendar-days', 'covering' => 'fa-people-arrows', 'approvals' => 'fa-inbox', 'dashboard' => 'fa-gauge', 'setup' => 'fa-gear'][$key];
                $n = $key === 'approvals' ? count(leave_pending_for($conn, $uid, $isManager)) : ($key === 'covering' ? count($covering) : 0); ?>
                <a class="tab-btn<?= $view === $key ? ' active' : '' ?>" href="leave?view=<?= $key ?>"<?= $view === $key ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $e($label) ?><?php if ($n): ?> <span class="badge"><?= $n ?></span><?php endif; ?></a>
            <?php endforeach; ?>
        </nav>
    </div>
    <?php endif; ?>

<?php if ($view === 'mine'): ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-scale-balanced" aria-hidden="true"></i> My balance for <?= date('Y') ?></h3></div>
        <div class="card-body">
            <?php if ($myNoLeave): ?>
                <p class="hr-muted"><?= $e($myNoLeave) ?> Consultants, interns and reviewers do not take leave in the IMS.</p>
            <?php elseif (!$tracked): ?>
                <p class="hr-muted">HR has not set up leave entitlements yet.</p>
            <?php else: ?>
                <div class="lv-bal">
                    <?php foreach ($tracked as $t): $b = $myBalances[(int)$t['type_id']] ?? null; if (!$b) continue; ?>
                        <div class="lv-bal-card">
                            <div class="lbl"><?= $e($t['name']) ?></div>
                            <div class="n"><?= leave_fmt_days($b['remaining']) ?> <small class="hr-muted">days left</small></div>
                            <div class="hr-muted"><?= leave_fmt_days($b['entitlement'] + $b['adjustment']) ?> allowed | <?= leave_fmt_days($b['taken']) ?> taken<?= $b['pending'] ? ' | ' . leave_fmt_days($b['pending']) . ' waiting for approval' : '' ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h3><i class="fas fa-list" aria-hidden="true"></i> My requests</h3></div>
        <div class="card-body">
            <?php if (!$myRequests): ?>
                <div class="empty-state"><i class="fas fa-umbrella-beach" aria-hidden="true"></i><p>You have not requested any leave yet.</p></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-stack hr-table"<?= sd_list('leave') ?>>
                        <thead><tr><th>Type</th><th>Dates</th><th>Days</th><th>Covering</th><th>Status</th><th>Approver</th><th>Comments</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php foreach ($myRequests as $r):
                            $canCancel = $r['status'] === 'Pending' || ($r['status'] === 'Approved' && $r['start_date'] > $today); ?>
                            <tr<?= sd_row('leave', $r) ?>>
                                <td data-label="Type"><?= $e($r['type_name']) ?></td>
                                <td data-label="Dates"><?= $e(leave_fmt_date($r['start_date'])) ?><?= $r['end_date'] !== $r['start_date'] ? ' to ' . $e(leave_fmt_date($r['end_date'])) : '' ?><?php if ($r['reason']): ?><div class="hr-muted"><?= $e($r['reason']) ?></div><?php endif; ?></td>
                                <td data-label="Days" class="lv-num"><?= leave_fmt_days($r['days']) ?></td>
                                <td data-label="Covering"><?= $e($r['cover_name'] ?: '-') ?></td>
                                <td data-label="Status"><?= $badge($r['status']) ?></td>
                                <td data-label="Approver"><?= $e($r['decided_by_name'] ?: ($r['approver_name'] ?: 'HR')) ?></td>
                                <td data-label="Comments"><?= $e($r['decision_note'] ?: '-') ?></td>
                                <td data-label="Actions">
                                    <a class="btn btn-sm btn-secondary" href="leave?doc=<?= (int)$r['request_id'] ?>" target="_blank" rel="noopener"><i class="fas fa-file-pdf" aria-hidden="true"></i> Form</a>
                                    <?php if ($canCancel): ?>
                                        <form method="POST" action="leave" data-confirm="Cancel this leave request?" data-confirm-title="Cancel leave" data-confirm-ok="Cancel leave" data-confirm-danger>
                                            <?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="request_id" value="<?= (int)$r['request_id'] ?>"><input type="hidden" name="return_view" value="mine">
                                            <button class="btn btn-sm btn-secondary">Cancel</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

<?php elseif ($view === 'calendar'): ?>
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-calendar-days" aria-hidden="true"></i> <?= $e($month->format('F Y')) ?></h3>
            <div class="hr-inline">
                <a class="btn btn-sm btn-secondary" href="<?= $e($calLink($month->modify('-1 month')->format('Y-m'))) ?>" aria-label="Previous month"><i class="fas fa-chevron-left" aria-hidden="true"></i></a>
                <a class="btn btn-sm btn-secondary" href="<?= $e($calLink(date('Y-m'))) ?>">Today</a>
                <a class="btn btn-sm btn-secondary" href="<?= $e($calLink($month->modify('+1 month')->format('Y-m'))) ?>" aria-label="Next month"><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
                <form method="GET" action="leave" class="hr-inline"><input type="hidden" name="view" value="calendar">
                    <input type="month" name="month" class="form-control" value="<?= $month->format('Y-m') ?>" aria-label="Month" onchange="this.value && this.form.submit()">
                    <select name="department" class="form-control" aria-label="Department" onchange="this.form.submit()"><option value="0">All departments</option>
                        <?php foreach ($departments as $d): ?><option value="<?= (int)$d['department_id'] ?>"<?= (int)$d['department_id'] === $calDept ? ' selected' : '' ?>><?= $e($d['department_name']) ?></option><?php endforeach; ?></select>
                    <noscript><button class="btn btn-sm">Show</button></noscript>
                </form>
            </div>
        </div>
        <div class="card-body">
            <p><strong>On leave today:</strong> <?= $awayToday ? $e(implode(', ', array_unique(array_column($awayToday, 'user_name')))) : 'nobody' ?></p>
            <div class="lv-cal">
                <div class="lv-cal-head" aria-hidden="true"><?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $n): ?><span><?= $n ?></span><?php endforeach; ?></div>
                <?php for ($week = $calStart; $week <= $calEnd; $week = $week->modify('+7 days')): ?>
                <?php $bars = leave_calendar_bars($calRows, $week->format('Y-m-d')); $lanes = $bars ? max(array_column($bars, 3)) + 1 : 0; ?>
                <div class="lv-week" style="grid-template-rows:28px <?= str_repeat('min-content ', $lanes) ?>1fr">
                    <?php for ($i = 0; $i < 7; $i++): $day = $week->modify("+$i days"); $key = $day->format('Y-m-d'); $holiday = $calHolidays[$key] ?? ''; ?>
                        <div class="lv-day<?= $i > 4 || $holiday !== '' ? ' is-off' : '' ?><?= $day->format('m') !== $month->format('m') ? ' is-other' : '' ?><?= $key === $today ? ' is-today' : '' ?>" style="grid-column:<?= $i + 1 ?>;grid-row:1 / span <?= $lanes + 2 ?>"<?= $holiday !== '' ? ' title="' . $e($holiday) . '"' : '' ?>><b><?= $day->format('j') ?></b><?php if ($holiday !== ''): ?><small><?= $e($holiday) ?></small><?php endif; ?></div>
                    <?php endfor; ?>
                    <?php foreach ($bars as [$r, $col, $span, $lane, $starts, $ends]):
                        $text = $r['user_name'] . ', ' . $r['days_text'];
                        $dates = leave_fmt_date($r['start_date']) . ($r['end_date'] !== $r['start_date'] ? ' to ' . leave_fmt_date($r['end_date']) : ''); ?>
                        <a class="lv-bar lv-c<?= (int)$r['user_id'] % 6 ?><?= $starts ? '' : ' from-before' ?><?= $ends ? '' : ' goes-on' ?>" href="#leave-<?= (int)$r['request_id'] ?>" style="grid-column:<?= $col ?> / span <?= $span ?>;grid-row:<?= $lane + 2 ?>" title="<?= $e($text . ': ' . $dates) ?>"><?= $e($text) ?></a>
                    <?php endforeach; ?>
                </div>
                <?php endfor; ?>
            </div>
            <p class="hr-muted">Only approved leave is shown. The number of days leaves out weekends and public holidays.</p>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-list" aria-hidden="true"></i> On leave in <?= $e($month->format('F Y')) ?></h3><span class="badge"><?= count($calList) ?></span></div>
        <div class="card-body">
            <?php if (!$calList): ?>
                <div class="empty-state"><i class="fas fa-umbrella-beach" aria-hidden="true"></i><p>Nobody has approved leave in this month.</p></div>
            <?php else: ?>
            <div class="table-responsive"><table class="table table-stack hr-table">
                <thead><tr><th>Staff</th><th>Department</th><th>Dates</th><th>Days</th><th>Back at work</th><?php if ($showType): ?><th>Type</th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($calList as $r): ?>
                    <tr class="lv-cal-row" id="leave-<?= (int)$r['request_id'] ?>">
                        <td data-label="Staff"><strong><?= $e($r['user_name']) ?></strong></td>
                        <td data-label="Department"><?= $e($r['department_name'] ?: '-') ?></td>
                        <td data-label="Dates"><?= $e(leave_fmt_date($r['start_date'])) ?><?= $r['end_date'] !== $r['start_date'] ? ' to ' . $e(leave_fmt_date($r['end_date'])) : '' ?></td>
                        <td data-label="Days"><?= $e($r['days_text']) ?></td>
                        <td data-label="Back at work"><?= $e(leave_fmt_date(leave_return_date($conn, (string)$r['end_date']))) ?></td>
                        <?php if ($showType): ?><td data-label="Type"><?= $e($r['type_name'] ?: '-') ?></td><?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </div>
    </div>

<?php elseif ($view === 'covering'): ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-people-arrows" aria-hidden="true"></i> Leave you are covering</h3></div>
        <div class="card-body">
            <p class="hr-muted">Colleagues who named you to cover their work while they are on leave. Open the leave form for the details.</p>
            <div class="table-responsive">
                <table class="table table-stack hr-table">
                    <thead><tr><th>Staff</th><th>Type</th><th>Dates</th><th>Days</th><th>Back at work</th><th>Status</th><th>Form</th></tr></thead>
                    <tbody>
                    <?php foreach ($covering as $r): ?>
                        <tr>
                            <td data-label="Staff"><strong><?= $e($r['user_name']) ?></strong><?php if ($r['reason']): ?><div class="hr-muted"><?= $e($r['reason']) ?></div><?php endif; ?></td>
                            <td data-label="Type"><?= $e($r['type_name']) ?></td>
                            <td data-label="Dates"><?= $e(leave_fmt_date($r['start_date'])) ?><?= $r['end_date'] !== $r['start_date'] ? ' to ' . $e(leave_fmt_date($r['end_date'])) : '' ?></td>
                            <td data-label="Days" class="lv-num"><?= leave_fmt_days($r['days']) ?></td>
                            <td data-label="Back at work"><?= $e(leave_fmt_date(leave_return_date($conn, (string)$r['end_date']))) ?></td>
                            <td data-label="Status"><?= $badge($r['status']) ?></td>
                            <td data-label="Form"><a class="btn btn-sm btn-secondary" href="leave?doc=<?= (int)$r['request_id'] ?>" target="_blank" rel="noopener"><i class="fas fa-file-pdf" aria-hidden="true"></i> Leave form</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php elseif ($view === 'approvals'): ?>
    <div class="tab-shell" data-page-tabs="leave-approvals">
        <?= $tabNav('Leave approvals', [
            'lvTabWaiting' => ['Waiting for a decision', 'fa-inbox', count($pending)],
            'lvTabDecided' => ['Recently decided', 'fa-clock-rotate-left', 0],
        ]) ?>
        <div class="tab-panels">
        <section class="tab-panel active" id="lvTabWaiting" role="tabpanel" aria-labelledby="lvTabWaiting-btn">
            <?php if (!$pending): ?>
                <div class="empty-state"><i class="fas fa-mug-hot" aria-hidden="true"></i><p>No leave requests are waiting for you.</p></div>
            <?php else: ?>
                <form method="POST" action="leave" data-bulk-scope id="lvDecideForm">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="decide">
                    <input type="hidden" name="return_view" value="approvals">
                    <div class="table-responsive">
                        <table class="table table-stack hr-table"<?= sd_list('leave', '.hr-sel') ?>>
                            <thead><tr><th class="hr-sel-col"><input type="checkbox" class="hr-sel-all" aria-label="Select all requests"></th><th>Staff</th><th>Type</th><th>Dates</th><th>Days</th><th>Balance after</th><th>Cover</th></tr></thead>
                            <tbody>
                            <?php foreach ($pending as $r):
                                $b = $pendingBalances[(int)$r['user_id']][(int)$r['type_id']] ?? null;
                                $after = $b ? $b['remaining'] - (float)$r['days'] : null;
                                $self = (int)$r['user_id'] === $uid; ?>
                                <tr<?= sd_row('leave', $r) ?>>
                                    <td data-label="Select"><?php if (!$self): ?><input type="checkbox" class="hr-sel" name="request_ids[]" value="<?= (int)$r['request_id'] ?>" aria-label="Select request from <?= $e($r['user_name']) ?>"><?php endif; ?></td>
                                    <td data-label="Staff"><strong><?= $e($r['user_name']) ?></strong><?php if ($self): ?><div class="hr-muted">Your own request: someone else must decide it</div><?php endif; ?><div class="hr-muted">Requested <?= $e(date('j M Y', strtotime((string)$r['created_at']))) ?> | <a href="leave?doc=<?= (int)$r['request_id'] ?>" target="_blank" rel="noopener">Leave form</a></div></td>
                                    <td data-label="Type"><?= $e($r['type_name']) ?></td>
                                    <td data-label="Dates"><?= $e(leave_fmt_date($r['start_date'])) ?><?= $r['end_date'] !== $r['start_date'] ? ' to ' . $e(leave_fmt_date($r['end_date'])) : '' ?><?php if ($r['reason']): ?><div class="hr-muted"><?= $e($r['reason']) ?></div><?php endif; ?></td>
                                    <td data-label="Days" class="lv-num"><?= leave_fmt_days($r['days']) ?></td>
                                    <td data-label="Balance after" class="lv-num<?= $after !== null && $after < 0 ? ' lv-low' : '' ?>"><?= $after === null ? '-' : leave_fmt_days($after) ?></td>
                                    <td data-label="Cover"><?= $e($r['cover_name'] ?: '-') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="form-group" style="margin-top:12px"><label for="lvNote">Comments to the staff member (required when declining)</label><input id="lvNote" name="note" class="form-control" maxlength="500"></div>
                    <div class="hr-inline">
                        <button class="btn btn-primary" name="decision" value="Approved"><i class="fas fa-check" aria-hidden="true"></i> Approve selected</button>
                        <button class="btn btn-danger" name="decision" value="Rejected"><i class="fas fa-xmark" aria-hidden="true"></i> Decline selected</button>
                    </div>
                </form>
            <?php endif; ?>
        </section>

        <section class="tab-panel" id="lvTabDecided" role="tabpanel" aria-labelledby="lvTabDecided-btn">
            <?php if (!$decided): ?>
                <p class="hr-muted">Nothing decided yet.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-stack hr-table"<?= sd_list('leave') ?>>
                        <thead><tr><th>Staff</th><th>Type</th><th>Dates</th><th>Days</th><th>Status</th><th>By</th><th>Comments</th><th>Form</th></tr></thead>
                        <tbody>
                        <?php foreach ($decided as $r): ?>
                            <tr<?= sd_row('leave', $r) ?>>
                                <td data-label="Staff"><?= $e($r['user_name']) ?></td>
                                <td data-label="Type"><?= $e($r['type_name']) ?></td>
                                <td data-label="Dates"><?= $e(leave_fmt_date($r['start_date'])) ?><?= $r['end_date'] !== $r['start_date'] ? ' to ' . $e(leave_fmt_date($r['end_date'])) : '' ?></td>
                                <td data-label="Days" class="lv-num"><?= leave_fmt_days($r['days']) ?></td>
                                <td data-label="Status"><?= $badge($r['status']) ?></td>
                                <td data-label="By"><?= $e($r['decided_by_name'] ?: '-') ?></td>
                                <td data-label="Comments"><?= $e($r['decision_note'] ?: '-') ?></td>
                                <td data-label="Form"><a href="leave?doc=<?= (int)$r['request_id'] ?>" target="_blank" rel="noopener"><i class="fas fa-file-pdf" aria-hidden="true"></i> PDF</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        </div>
    </div>

<?php elseif ($view === 'dashboard'): ?>
    <div class="stats-grid reports-stats">
        <div class="stat-card"><div class="stat-icon bg-primary"><i class="fas fa-umbrella-beach" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">On leave today</span><span class="stat-value"><?= count($onLeave) ?></span></div></div>
        <div class="stat-card"><div class="stat-icon bg-green"><i class="fas fa-person-walking-arrow-right" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Back within 7 days</span><span class="stat-value"><?= count($returningThisWeek) ?></span></div></div>
        <div class="stat-card"><div class="stat-icon bg-blue"><i class="fas fa-calendar-days" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Leave starting in next 30 days</span><span class="stat-value"><?= count($upcoming) ?></span></div></div>
        <div class="stat-card"<?= $canApprove ? ' data-stat-href="leave?view=approvals"' : '' ?>><div class="stat-icon bg-amber"><i class="fas fa-hourglass-half" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Requests awaiting approval</span><span class="stat-value"><?= $pendingCount ?></span></div></div>
    </div>

    <div class="tab-shell" data-page-tabs="leave-dashboard">
        <?= $tabNav('Leave dashboard', [
            'lvTabToday' => ['On leave today', 'fa-umbrella-beach', count($onLeave)],
            'lvTabUpcoming' => ['Coming up (next 30 days)', 'fa-calendar-days', count($upcoming)],
            'lvTabContracts' => ['Contracts ending in the next ' . HR_CONTRACT_NOTICE_DAYS . ' days', 'fa-file-contract', count($contracts)],
            'lvTabBalances' => ['Leave balances', 'fa-scale-balanced', 0],
        ]) ?>
        <div class="tab-panels">
        <section class="tab-panel active" id="lvTabToday" role="tabpanel" aria-labelledby="lvTabToday-btn">
            <?php if (!$onLeave): ?>
                <div class="empty-state"><i class="fas fa-users" aria-hidden="true"></i><p>Nobody is on leave today.</p></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-stack hr-table">
                        <thead><tr><th>Staff</th><th>Department</th><th>Type</th><th>Away since</th><th>Last day</th><th>Back at work</th><th>Cover</th></tr></thead>
                        <tbody>
                        <?php foreach ($onLeave as $r): $s = $staff[(int)$r['user_id']] ?? []; ?>
                            <tr>
                                <td data-label="Staff"><strong><?= $e($r['user_name']) ?></strong><div class="hr-muted"><?= $e($s['job_title'] ?? '') ?></div></td>
                                <td data-label="Department"><?= $e($s['department_name'] ?? '-') ?></td>
                                <td data-label="Type"><?= $e($r['type_name']) ?></td>
                                <td data-label="Away since"><?= $e(leave_fmt_date($r['start_date'])) ?></td>
                                <td data-label="Last day"><?= $e(leave_fmt_date($r['end_date'])) ?></td>
                                <td data-label="Back at work"><strong><?= $e(leave_fmt_date($r['return_date'])) ?></strong></td>
                                <td data-label="Cover"><?= $e($r['cover_name'] ?: '-') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="tab-panel" id="lvTabUpcoming" role="tabpanel" aria-labelledby="lvTabUpcoming-btn">
            <?php if (!$upcoming): ?>
                <p class="hr-muted">No leave booked in the next 30 days.</p>
            <?php else: ?>
                <?php if ($canDelete): ?>
                <form method="POST" action="leave" data-bulk-scope>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="delete_upcoming">
                    <input type="hidden" name="return_view" value="dashboard">
                <?php endif; ?>
                <div class="table-responsive">
                    <table class="table table-stack hr-table">
                        <thead><tr><?php if ($canDelete): ?><th class="hr-sel-col"><input type="checkbox" class="hr-sel-all" aria-label="Select all upcoming leave"></th><?php endif; ?><th>Staff</th><th>Type</th><th>From</th><th>Last day</th><th>Back at work</th><th>Days</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php foreach ($upcoming as $r): ?>
                            <tr>
                                <?php if ($canDelete): ?><td data-label="Select"><input type="checkbox" class="hr-sel" name="request_ids[]" value="<?= (int)$r['request_id'] ?>" aria-label="Select leave for <?= $e($r['user_name']) ?> from <?= $e(leave_fmt_date($r['start_date'])) ?>"></td><?php endif; ?>
                                <td data-label="Staff"><?= $e($r['user_name']) ?></td>
                                <td data-label="Type"><?= $e($r['type_name']) ?></td>
                                <td data-label="From"><?= $e(leave_fmt_date($r['start_date'])) ?></td>
                                <td data-label="Last day"><?= $e(leave_fmt_date($r['end_date'])) ?></td>
                                <td data-label="Back at work"><?= $e(leave_fmt_date($r['return_date'])) ?></td>
                                <td data-label="Days" class="lv-num"><?= leave_fmt_days($r['days']) ?></td>
                                <td data-label="Status"><?= $badge($r['status']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($canDelete): ?>
                    <div class="hr-bulkbar" data-bulk-bar>
                        <span data-bulk-count>None selected</span>
                        <button type="submit" class="btn btn-danger" data-bulk-required data-confirm="Delete the selected leave for good? The days go back to the balance, and the staff and anyone covering are told it is cancelled." data-confirm-title="Delete leave" data-confirm-ok="Delete" data-confirm-danger><i class="fas fa-trash" aria-hidden="true"></i> Delete selected</button>
                    </div>
                </form>
                <?php endif; ?>
            <?php endif; ?>
        </section>

        <section class="tab-panel" id="lvTabContracts" role="tabpanel" aria-labelledby="lvTabContracts-btn">
            <?php if (!$contracts): ?>
                <p class="hr-muted">No contracts end in the next <?= HR_CONTRACT_NOTICE_DAYS ?> days. Contracts only appear here when an end date is recorded on the staff profile.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-stack hr-table">
                        <thead><tr><th>Staff</th><th>Department</th><th>Contract</th><th>Ends</th><th>Days left</th><th>Supervisor</th><th>HR reminded</th></tr></thead>
                        <tbody>
                        <?php foreach ($contracts as $c): $left = (int)$c['contract_days_left']; $rem = $contractReminded[(int)$c['employee_id'] . '|' . $c['contract_end_date']] ?? ''; ?>
                            <tr>
                                <td data-label="Staff"><strong><?= $e($c['name']) ?></strong><div class="hr-muted"><?= $e($c['job_title'] ?: $c['role']) ?></div></td>
                                <td data-label="Department"><?= $e($c['department_name'] ?: '-') ?></td>
                                <td data-label="Contract"><?= $e($c['contract_type'] ?: '-') ?></td>
                                <td data-label="Ends"><?= $e(leave_fmt_date((string)$c['contract_end_date'])) ?></td>
                                <td data-label="Days left" class="lv-num<?= $left <= HR_CONTRACT_FOLLOWUP_DAYS ? ' lv-low' : '' ?>"><?= $left < 0 ? 'Ended ' . abs($left) . ' days ago' : $left ?></td>
                                <td data-label="Supervisor"><?= $e($c['supervisor_name'] ?: '-') ?></td>
                                <td data-label="HR reminded"><?= $rem ? $e(date('j M Y', strtotime($rem))) : '<span class="hr-muted">Not yet</span>' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="form-hint">Contracts that have ended but still show here need a new end date (if renewed) or the staff account closed. <?php if ($isManager): ?><a href="hr-operations?view=employees&amp;compliance=contract_ending">Update contracts in HR Operations</a>.<?php endif; ?></p>
            <?php endif; ?>
        </section>

        <section class="tab-panel" id="lvTabBalances" role="tabpanel" aria-labelledby="lvTabBalances-btn">
            <form method="GET" action="leave" class="hr-toolbar">
                <input type="hidden" name="view" value="dashboard">
                <div class="lv-filters">
                    <label class="sr-only" for="lvQ">Search staff</label><input id="lvQ" name="q" class="form-control" placeholder="Search staff" value="<?= $e($_GET['q'] ?? '') ?>">
                    <label class="sr-only" for="lvDept">Department</label>
                    <select id="lvDept" name="department" class="form-control"><option value="0">All departments</option><?php foreach ($departments as $d): ?><option value="<?= (int)$d['department_id'] ?>"<?= $deptFilter === (int)$d['department_id'] ? ' selected' : '' ?>><?= $e($d['department_name']) ?></option><?php endforeach; ?></select>
                    <label class="sr-only" for="lvYear">Year</label>
                    <select id="lvYear" name="year" class="form-control"><?php for ($y = (int)date('Y') + 1; $y >= (int)date('Y') - 3; $y--): ?><option<?= $y === $year ? ' selected' : '' ?>><?= $y ?></option><?php endfor; ?></select>
                    <button class="btn btn-secondary">Filter</button>
                </div>
                <a class="btn" href="leave?view=dashboard&amp;year=<?= $year ?>&amp;export=balances"><i class="fas fa-file-csv" aria-hidden="true"></i> Export CSV</a>
            </form>
            <?php if (!$tracked): ?>
                <p class="hr-muted">No leave type tracks a balance. Set entitlements under Setup.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-stack hr-table">
                        <thead><tr><th>Staff</th><th>Department</th><?php if ($canOpenFiles): ?><th>HR file</th><?php endif; ?><th>On leave</th>
                            <?php foreach ($tracked as $t): ?><th class="lv-num"><?= $e($t['name']) ?><div class="hr-muted">taken / left</div></th><?php endforeach; ?>
                        </tr></thead>
                        <tbody>
                        <?php
                        $onLeaveIds = [];
                        foreach ($onLeave as $r) { $onLeaveIds[(int)$r['user_id']] = $r['return_date']; }
                        foreach ($staff as $sid => $s):
                            if ($deptFilter && (int)$s['department_id'] !== $deptFilter) continue;
                            if ($q !== '' && !str_contains(mb_strtolower($s['name'] . ' ' . $s['job_title']), $q)) continue; ?>
                            <tr>
                                <td data-label="Staff"><strong><?= $e($s['name']) ?></strong><div class="hr-muted"><?= $e($s['job_title'] ?: $s['role']) ?></div></td>
                                <td data-label="Department"><?= $e($s['department_name'] ?: '-') ?></td>
                                <?php if ($canOpenFiles): ?>
                                <td data-label="HR file">
                                    <?php if ($s['has_profile']): ?>
                                        <a class="btn btn-sm btn-soft" href="employee-profile-view?id=<?= (int)$s['employee_id'] ?>"><i class="fas fa-folder-open" aria-hidden="true"></i> Open</a>
                                        <div class="hr-muted <?= $s['missing_docs'] ? 'text-warning' : '' ?>" title="<?= $s['missing_docs'] ? 'Missing: ' . $e(implode(', ', $s['missing_docs'])) : 'All required documents uploaded' ?>"><?= (int)$s['docs_done'] ?>/<?= (int)$s['docs_total'] ?> documents</div>
                                    <?php else: ?><span class="hr-muted">No profile yet</span><?php endif; ?>
                                </td>
                                <?php endif; ?>
                                <td data-label="On leave"><?= isset($onLeaveIds[$sid]) ? '<span class="badge badge-info">Back ' . $e(date('j M', strtotime($onLeaveIds[$sid]))) . '</span>' : '-' ?></td>
                                <?php foreach ($tracked as $t): $b = $balances[$sid][(int)$t['type_id']] ?? null; ?>
                                    <td data-label="<?= $e($t['name']) ?>" class="lv-num"><?php if ($b): ?><?= leave_fmt_days($b['taken']) ?> / <strong class="<?= $b['remaining'] < 0 ? 'lv-low' : '' ?>"><?= leave_fmt_days($b['remaining']) ?></strong><?php if ($b['pending']): ?><div class="hr-muted"><?= leave_fmt_days($b['pending']) ?> pending</div><?php endif; ?><?php else: ?>-<?php endif; ?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="form-hint">Left = yearly entitlement + adjustments, minus approved leave starting in <?= $year ?>. Pending requests are not deducted until approved.</p>
            <?php endif; ?>
        </section>
        </div>
    </div>

<?php elseif ($view === 'setup'): ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-tags" aria-hidden="true"></i> Leave types and yearly entitlement</h3></div>
        <div class="card-body">
            <p class="hr-muted">The starting values follow common practice. Check them against your HR policy and employment contracts before staff start requesting leave.</p>
            <form method="POST" action="leave">
                <?= csrf_field() ?><input type="hidden" name="action" value="save_types"><input type="hidden" name="return_view" value="setup">
                <div class="table-responsive">
                    <table class="table hr-table">
                        <thead><tr><th>Name</th><th>Days per year</th><th>Who can take it</th><th>Track balance</th><th>Paid</th><th>Active</th><th>Order</th></tr></thead>
                        <tbody>
                        <?php foreach (array_merge($allTypes, [['type_id' => 'new', 'name' => '', 'days_per_year' => 0, 'tracks_balance' => 1, 'is_paid' => 1, 'is_active' => 1, 'sort_order' => 99]]) as $t): $k = $e($t['type_id']); ?>
                            <tr>
                                <td><input name="types[<?= $k ?>][name]" class="form-control" maxlength="80" value="<?= $e($t['name']) ?>" placeholder="<?= $t['type_id'] === 'new' ? 'Add a new leave type' : '' ?>" aria-label="Leave type name"></td>
                                <td><input type="number" step="0.5" min="0" max="366" name="types[<?= $k ?>][days_per_year]" class="form-control" value="<?= leave_fmt_days($t['days_per_year']) ?>" style="max-width:100px" aria-label="Days per year"></td>
                                <td><select name="types[<?= $k ?>][gender_only]" class="form-control" aria-label="Who can take it"><?php foreach (['' => 'Everyone', 'Female' => 'Female staff only', 'Male' => 'Male staff only'] as $gv => $gl): ?><option value="<?= $gv ?>"<?= (string)($t['gender_only'] ?? '') === $gv ? ' selected' : '' ?>><?= $gl ?></option><?php endforeach; ?></select></td>
                                <td><input type="checkbox" name="types[<?= $k ?>][tracks_balance]" value="1"<?= (int)$t['tracks_balance'] ? ' checked' : '' ?> aria-label="Track balance"></td>
                                <td><input type="checkbox" name="types[<?= $k ?>][is_paid]" value="1"<?= (int)$t['is_paid'] ? ' checked' : '' ?> aria-label="Paid"></td>
                                <td><input type="checkbox" name="types[<?= $k ?>][is_active]" value="1"<?= (int)$t['is_active'] ? ' checked' : '' ?> aria-label="Active"></td>
                                <td><input type="number" name="types[<?= $k ?>][sort_order]" class="form-control" value="<?= (int)$t['sort_order'] ?>" style="max-width:80px" aria-label="Order"></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="form-hint">Use <em>Who can take it</em> for leave limited by gender (Maternity: female staff, Paternity: male staff); it uses the gender on each employee profile. Consultants, interns and reviewers get no leave. Untick <em>Track balance</em> for leave given as needed (sick, compassionate, unpaid): it is still requested, approved and shown on the dashboard, but has no yearly limit.</p>
                <button class="btn btn-primary">Save leave types</button>
            </form>
        </div>
    </div>

    <div class="hr-grid-2">
        <div class="card">
            <div class="card-header"><h3><i class="fas fa-sliders" aria-hidden="true"></i> Balance adjustments <?= $year ?></h3></div>
            <div class="card-body">
                <p class="hr-muted">Use adjustments for days carried over, opening balances when you start using the IMS, or pro-rating for staff who joined during the year. Use a minus sign to deduct days.</p>
                <form method="POST" action="leave" class="hr-form-grid">
                    <?= csrf_field() ?><input type="hidden" name="action" value="adjust"><input type="hidden" name="return_view" value="setup"><input type="hidden" name="return_year" value="<?= $year ?>">
                    <div class="form-group is-wide"><label for="lvAdjUsers" class="required">Staff</label><select id="lvAdjUsers" name="user_ids[]" class="form-control" multiple size="6" required><?php foreach ($staffOptions as $s): ?><option value="<?= (int)$s['user_id'] ?>"><?= $e($s['full_name']) ?></option><?php endforeach; ?></select><span class="form-hint">Hold Ctrl (Cmd on a Mac) to choose several people.</span></div>
                    <div class="form-group"><label for="lvAdjType" class="required">Leave type</label><select id="lvAdjType" name="type_id" class="form-control" required><?php foreach ($tracked as $t): ?><option value="<?= (int)$t['type_id'] ?>"><?= $e($t['name']) ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label for="lvAdjYear">Year</label><input id="lvAdjYear" type="number" name="leave_year" class="form-control" value="<?= $year ?>" min="2000" max="2100"></div>
                    <div class="form-group"><label for="lvAdjDays" class="required">Days (+/-)</label><input id="lvAdjDays" type="number" step="0.5" name="days" class="form-control" required></div>
                    <div class="form-group"><label for="lvAdjNote" class="required">Note</label><input id="lvAdjNote" name="note" class="form-control" maxlength="255" required placeholder="e.g. Carried over from <?= $year - 1 ?>"></div>
                    <div class="is-wide"><button class="btn btn-primary">Save adjustment</button></div>
                </form>
                <?php if ($adjustments): ?>
                    <div class="table-responsive" style="margin-top:16px">
                        <table class="table table-stack hr-table"<?php if (ims_is_super_admin()): ?> data-bulk-delete="leave" data-bulk-delete-fields='{"action":"delete_adjustment","adjustment_id":"{id}"}' data-bulk-delete-label="adjustment|adjustments"<?php endif; ?>>
                            <thead><tr><th>Staff</th><th>Type</th><th>Days</th><th>Note</th><th></th></tr></thead>
                            <tbody>
                            <?php foreach ($adjustments as $a): ?>
                                <tr<?= ims_is_super_admin() ? ' data-row-id="' . (int)$a['adjustment_id'] . '"' : '' ?>>
                                    <td data-label="Staff"><?= $e($a['user_name']) ?></td>
                                    <td data-label="Type"><?= $e($a['type_name']) ?></td>
                                    <td data-label="Days" class="lv-num"><?= (float)$a['days'] > 0 ? '+' : '' ?><?= leave_fmt_days($a['days']) ?></td>
                                    <td data-label="Note"><?= $e($a['note']) ?><div class="hr-muted"><?= $e($a['created_by_name'] ?? '') ?> | <?= $e(date('j M Y', strtotime((string)$a['created_at']))) ?></div></td>
                                    <td data-label="Actions"><form method="POST" action="leave" data-confirm="Remove this adjustment?" data-confirm-danger><?= csrf_field() ?><input type="hidden" name="action" value="delete_adjustment"><input type="hidden" name="adjustment_id" value="<?= (int)$a['adjustment_id'] ?>"><input type="hidden" name="return_view" value="setup"><input type="hidden" name="return_year" value="<?= $year ?>"><button class="btn btn-sm btn-secondary" aria-label="Remove adjustment">Remove</button></form></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h3><i class="fas fa-calendar-xmark" aria-hidden="true"></i> Public holidays <?= $year ?></h3></div>
            <div class="card-body">
                <p class="hr-muted">Public holidays are not counted as leave days.</p>
                <form method="POST" action="leave" class="hr-form-grid">
                    <?= csrf_field() ?><input type="hidden" name="action" value="add_holiday"><input type="hidden" name="return_view" value="setup"><input type="hidden" name="return_year" value="<?= $year ?>">
                    <div class="form-group"><label for="lvHolDate" class="required">Date</label><input id="lvHolDate" type="date" name="holiday_date" class="form-control" required></div>
                    <div class="form-group"><label for="lvHolName" class="required">Name</label><input id="lvHolName" name="name" class="form-control" maxlength="120" required></div>
                    <div class="is-wide"><button class="btn btn-primary">Add holiday</button></div>
                </form>
                <div class="hr-inline" style="margin:12px 0"><?php foreach ([$year - 1, $year + 1] as $y): ?><a href="leave?view=setup&amp;year=<?= $y ?>" class="btn btn-sm btn-secondary"><?= $y ?></a><?php endforeach; ?></div>
                <?php if (!$holidays): ?>
                    <p class="hr-muted">No holidays added for <?= $year ?>.</p>
                <?php else: ?>
                    <ul class="hr-list" style="list-style:none;padding:0">
                    <?php foreach ($holidays as $h): ?>
                        <li class="hr-inline" style="justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--border)">
                            <span><strong><?= $e(date('D j M', strtotime((string)$h['holiday_date']))) ?></strong> | <?= $e($h['name']) ?></span>
                            <div data-row-menu><form method="POST" action="leave" data-confirm="Remove this holiday?" data-confirm-danger><?= csrf_field() ?><input type="hidden" name="action" value="delete_holiday"><input type="hidden" name="holiday_date" value="<?= $e($h['holiday_date']) ?>"><input type="hidden" name="return_view" value="setup"><input type="hidden" name="return_year" value="<?= $year ?>"><button class="btn btn-sm btn-secondary" aria-label="Remove <?= $e($h['name']) ?>">Remove</button></form></div>
                        </li>
                    <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php endif; ?>
</div>

<!-- Request leave -->
<div id="lvRequestModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="lvRequestTitle" aria-hidden="true">
    <div class="modal-content">
        <div class="modal-header"><h3 id="lvRequestTitle"><i class="fas fa-umbrella-beach" aria-hidden="true"></i> Request leave</h3><button type="button" class="close" aria-label="Close" onclick="closeModal('lvRequestModal')"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="leave">
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="request"><input type="hidden" name="return_view" value="mine">
                <?php if ($myNoLeave): ?>
                <div class="alert alert-info"><i class="fas fa-circle-info" aria-hidden="true"></i> <?= $e($myNoLeave) ?> Consultants, interns and reviewers do not take leave in the IMS. Speak to HR if this is wrong.</div>
                <?php else: ?>
                <?php if ($hiddenGenderTypes > 0 && $myGender === ''): ?>
                <div class="alert alert-warning">Maternity and paternity leave show once your gender is set on <a href="my-profile">My Employee Profile</a>.</div>
                <?php endif; ?>
                <div class="hr-form-grid">
                    <div class="form-group is-wide"><label for="lvType" class="required">Leave type</label>
                        <select id="lvType" name="type_id" class="form-control" required>
                            <?php foreach ($myTypes as $t): $b = $myBalances[(int)$t['type_id']] ?? null; ?>
                                <option value="<?= (int)$t['type_id'] ?>"<?= $b ? ' data-available="' . $e(leave_fmt_days($b['remaining'] - $b['pending'])) . '"' : '' ?>><?= $e($t['name']) ?><?= $b ? ' (' . leave_fmt_days($b['remaining'] - $b['pending']) . ' days available)' : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group"><label for="lvStart" class="required">First day</label><input id="lvStart" type="date" name="start_date" class="form-control" required min="<?= date('Y-m-d', strtotime('-30 days')) ?>"></div>
                    <div class="form-group"><label for="lvDays" class="required">Number of leave days</label><input id="lvDays" type="number" name="days_requested" class="form-control" required min="0.5" max="366" step="0.5" inputmode="decimal" placeholder="e.g. 5"><small class="form-hint">Working days. Use .5 for a half day.</small></div>
                    <div class="form-group is-wide">
                        <div class="lv-calc" id="lvCalc" aria-live="polite">
                            <div><span class="lbl">Last day</span><span class="v" id="lvCalcEnd">-</span></div>
                            <div><span class="lbl">Back at work</span><span class="v" id="lvCalcBack">-</span></div>
                            <div><span class="lbl">Days remaining after this</span><span class="v" id="lvCalcLeft">-</span></div>
                        </div>
                        <input type="hidden" name="end_date" id="lvEnd">
                    </div>
                    <div class="form-group is-wide">
                        <span class="form-label" id="lvCoverLabel">Who covers your work while you are away? <small class="hr-muted">(choose one or more)</small></span>
                        <div class="lv-cover" role="group" aria-labelledby="lvCoverLabel">
                            <input type="search" class="form-control lv-cover-search" id="lvCoverSearch" placeholder="Search staff..." aria-label="Search staff to cover">
                            <div class="lv-cover-picked" id="lvCoverPicked" aria-live="polite"><span class="hr-muted">Nobody chosen yet</span></div>
                            <div class="lv-cover-list" id="lvCoverList">
                                <?php foreach ($staffOptions as $s): if ((int)$s['user_id'] === $uid) continue; ?>
                                    <label class="lv-cover-item" data-name="<?= $e(mb_strtolower((string)$s['full_name'])) ?>"><input type="checkbox" name="cover_user_ids[]" value="<?= (int)$s['user_id'] ?>"> <span><?= $e($s['full_name']) ?></span> <small class="hr-muted"><?= $e($s['role']) ?></small></label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <small class="form-hint">Each person gets a notification and an email with your leave form, and again when it is approved. Up to <?= LEAVE_MAX_COVERS ?> people.</small>
                    </div>
                    <div class="form-group is-wide"><label for="lvReason">Comments</label><textarea id="lvReason" name="reason" class="form-control" rows="3" maxlength="1000" placeholder="Reason for the leave, handover notes or contact while away"></textarea></div>
                </div>
                <p class="form-hint">Weekends and public holidays are skipped when the last day is worked out. Your request goes to your supervisor<?= leave_supervisor_id($conn, $uid) ? '' : ' (none is set on your profile, so HR will decide it)' ?>.</p>
                <?php endif; ?>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('lvRequestModal')"><?= $myNoLeave ? 'Close' : 'Cancel' ?></button><?php if (!$myNoLeave): ?><button class="btn btn-primary">Send request</button><?php endif; ?></div>
        </form>
    </div>
</div>

<?php if ($isManager): ?>
<!-- Record leave on behalf of staff (approved at once) -->
<div id="lvRecordModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="lvRecordTitle" aria-hidden="true">
    <div class="modal-content">
        <div class="modal-header"><h3 id="lvRecordTitle"><i class="fas fa-pen-to-square" aria-hidden="true"></i> Record leave for staff</h3><button type="button" class="close" aria-label="Close" onclick="closeModal('lvRecordModal')"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="leave">
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="record"><input type="hidden" name="return_view" value="<?= $e($view) ?>">
                <div class="hr-form-grid">
                    <div class="form-group is-wide"><label for="lvRUser" class="required">Staff member</label><select id="lvRUser" name="user_id" class="form-control" required><option value="">Choose...</option><?php foreach ($leaveStaffOptions as $s): ?><option value="<?= (int)$s['user_id'] ?>" data-gender="<?= $e(leave_gender($conn, (int)$s['user_id'])) ?>"><?= $e($s['full_name']) ?></option><?php endforeach; ?></select><small class="form-hint">Consultants, interns and reviewers are not listed: they do not take leave.</small></div>
                    <div class="form-group is-wide"><label for="lvRType" class="required">Leave type</label><select id="lvRType" name="type_id" class="form-control" required><?php foreach ($types as $t): ?><option value="<?= (int)$t['type_id'] ?>" data-gender-only="<?= $e($t['gender_only'] ?? '') ?>"><?= $e($t['name']) ?><?= !empty($t['gender_only']) ? ' (' . $e(strtolower((string)$t['gender_only'])) . ' only)' : '' ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label for="lvRStart" class="required">First day</label><input id="lvRStart" type="date" name="start_date" class="form-control" required></div>
                    <div class="form-group"><label for="lvREnd" class="required">Last day</label><input id="lvREnd" type="date" name="end_date" class="form-control" required></div>
                    <div class="form-group is-wide"><label><input type="checkbox" name="half_day" value="1"> Half day</label></div>
                    <div class="form-group is-wide"><label for="lvRReason">Note</label><input id="lvRReason" name="reason" class="form-control" maxlength="1000" placeholder="e.g. Paper leave form approved by supervisor"></div>
                </div>
                <p class="form-hint">Recorded leave is approved straight away and deducted from the balance. Use it for leave already taken or agreed outside the IMS.</p>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('lvRecordModal')">Cancel</button><button class="btn btn-primary">Record leave</button></div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
// Request form: first day + number of working days -> last day, return date, days left.
(function () {
    var holidays = <?= json_encode(array_fill_keys(leave_holiday_dates($conn), 1)) ?: '{}' ?>;
    var start = document.getElementById('lvStart'), days = document.getElementById('lvDays'),
        type = document.getElementById('lvType'), end = document.getElementById('lvEnd');
    if (!start || !days || !type || !end) return;
    function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
    function working(d) { var w = d.getDay(); return w !== 0 && w !== 6 && !holidays[iso(d)]; }
    function nice(d) { return d.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' }); }
    function fmt(n) { return (Math.round(n * 10) / 10).toString(); }
    function calc() {
        var outEnd = document.getElementById('lvCalcEnd'), outBack = document.getElementById('lvCalcBack'), outLeft = document.getElementById('lvCalcLeft');
        var n = Math.round(parseFloat(days.value) * 2) / 2;
        var opt = type.options[type.selectedIndex], avail = opt ? opt.getAttribute('data-available') : null;
        outLeft.classList.remove('lv-low');
        if (avail === null) { outLeft.textContent = 'Not tracked'; }
        else if (n > 0) { var left = parseFloat(avail) - n; outLeft.textContent = fmt(left) + ' of ' + avail; if (left < 0) outLeft.classList.add('lv-low'); }
        else { outLeft.textContent = avail + ' available'; }
        if (!start.value || !(n > 0)) { outEnd.textContent = '-'; outBack.textContent = '-'; end.value = ''; return; }
        var p = start.value.split('-'), d = new Date(+p[0], +p[1] - 1, +p[2]), guard = 0;
        while (!working(d) && guard++ < 60) d.setDate(d.getDate() + 1);
        var need = Math.ceil(n), count = 0;
        for (guard = 0; guard < 800; guard++) {
            if (working(d) && ++count >= need) break;
            d.setDate(d.getDate() + 1);
        }
        end.value = iso(d);
        outEnd.textContent = nice(d) + (n % 1 ? ' (half day)' : '');
        var b = new Date(d); b.setDate(b.getDate() + 1);
        for (guard = 0; guard < 60 && !working(b); guard++) b.setDate(b.getDate() + 1);
        outBack.textContent = nice(b);
    }
    [start, days, type].forEach(function (el) { el.addEventListener('input', calc); el.addEventListener('change', calc); });
    calc();
})();

// Cover picker: search, chips for the people ticked, limit.
(function () {
    var list = document.getElementById('lvCoverList'), picked = document.getElementById('lvCoverPicked'), search = document.getElementById('lvCoverSearch');
    if (!list || !picked) return;
    var max = <?= LEAVE_MAX_COVERS ?>;
    function render() {
        var boxes = list.querySelectorAll('input:checked');
        picked.textContent = '';
        if (!boxes.length) { picked.innerHTML = '<span class="hr-muted">Nobody chosen yet</span>'; }
        boxes.forEach(function (b) {
            var chip = document.createElement('span'), x = document.createElement('button');
            chip.className = 'lv-cover-chip';
            chip.textContent = b.parentNode.querySelector('span').textContent;
            x.type = 'button'; x.textContent = '\u00d7'; x.setAttribute('aria-label', 'Remove ' + chip.textContent);
            x.addEventListener('click', function () { b.checked = false; render(); });
            chip.appendChild(x); picked.appendChild(chip);
        });
        list.querySelectorAll('input:not(:checked)').forEach(function (b) { b.disabled = boxes.length >= max; });
    }
    list.addEventListener('change', render);
    if (search) search.addEventListener('input', function () {
        var q = search.value.trim().toLowerCase();
        list.querySelectorAll('.lv-cover-item').forEach(function (it) { it.hidden = q !== '' && it.dataset.name.indexOf(q) === -1; });
    });
    render();
})();

// Record form: only leave types the chosen person's gender allows.
(function () {
    var u = document.getElementById('lvRUser'), t = document.getElementById('lvRType');
    if (!u || !t) return;
    u.addEventListener('change', function () {
        var g = u.options[u.selectedIndex] ? u.options[u.selectedIndex].getAttribute('data-gender') || '' : '';
        Array.prototype.forEach.call(t.options, function (o) {
            var only = o.getAttribute('data-gender-only') || '';
            o.hidden = o.disabled = only !== '' && only !== g;
        });
        if (t.selectedOptions[0] && t.selectedOptions[0].disabled) { var ok = Array.prototype.find.call(t.options, function (o) { return !o.disabled; }); if (ok) t.value = ok.value; }
    });
})();

// Record form: keep "last day" on or after "first day".
[['lvRStart', 'lvREnd']].forEach(function (p) {
    var s = document.getElementById(p[0]), en = document.getElementById(p[1]);
    if (!s || !en) return;
    s.addEventListener('change', function () { en.min = s.value; if (!en.value || en.value < s.value) en.value = s.value; });
});
</script>

<?php include 'includes/page-tabs.php'; ?>
<?php include 'includes/footer.php'; ?>
