<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Monthly Reports (see includes/monthly-reports.php)
|--------------------------------------------------------------------------
| view=mine         my reports, write a report for a month (every staff member)
| view=write        write / edit my report (?period=YYYY-MM or ?id=)
| view=report       read one report (?id=); supervisor approves or returns it
| view=team         reports waiting for me + who has reported for a month
|                   (supervisors; everyone for view_all)
| view=supervisors  assign supervisors (Admin, HR, Chief Operations Officer)
*/

$page_title = 'Monthly Reports';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/monthly-reports.php';
check_role(IMS_STAFF_ROLES);

$uid = (int)$_SESSION['user_id'];
$e = 'hr_h';

if (!mr_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="card"><div class="card-body"><div class="alert alert-warning">Monthly reports are unavailable right now. Please try again later.</div></div></div>';
    include 'includes/footer.php';
    exit;
}

$canAssign = mr_can_assign($conn, $uid);
$canViewAll = mr_can_view_all($conn, $uid);
$reviewAny = mr_can_review_any();
$myTeam = mr_reports_of($conn, $uid);
$waiting = mr_waiting_for($conn, $uid, $reviewAny);
$hasTeamView = $canViewAll || $reviewAny || $myTeam || $waiting;

$views = ['mine' => 'My reports'];
if ($hasTeamView) {
    $views['team'] = $canViewAll ? 'Staff reports' : 'My team';
}
if ($canAssign) {
    $views['supervisors'] = 'Supervisors';
}
$hidden = ['write', 'report'];
$requested = (string)($_GET['view'] ?? '');
$view = array_key_exists($requested, $views) || in_array($requested, $hidden, true) ? $requested : ($waiting ? 'team' : 'mine');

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
    $back = 'monthly-reports';
    switch ($action) {
        case 'save':
            $result = mr_save($conn, $_POST, $uid, ($_POST['submit_mode'] ?? '') === 'submit');
            $rid = (int)($result['id'] ?? 0);
            if ($rid <= 0) {
                $back = 'monthly-reports?view=write&period=' . rawurlencode((string)($_POST['period'] ?? ''));
            } elseif ((mr_report($conn, $rid)['status'] ?? '') === 'Submitted') {
                $back = 'monthly-reports?view=report&id=' . $rid;
            } else {
                $back = 'monthly-reports?view=write&id=' . $rid;
            }
            break;
        case 'review':
            $result = mr_review($conn, (int)($_POST['report_id'] ?? 0), (string)($_POST['decision'] ?? ''), (string)($_POST['comment'] ?? ''), $uid);
            $back = 'monthly-reports?view=report&id=' . (int)($_POST['report_id'] ?? 0);
            break;
        case 'delete_draft':
            $result = mr_delete_draft($conn, (int)($_POST['report_id'] ?? 0), $uid);
            break;
        case 'assign':
            $result = $canAssign
                ? mr_assign_supervisor($conn, (array)($_POST['user_ids'] ?? []), (int)($_POST['supervisor_id'] ?? 0), $uid)
                : hr_result(false, 'You do not have permission to assign supervisors.');
            $back = 'monthly-reports?view=supervisors' . (!empty($_POST['return_q']) ? '&q=' . rawurlencode((string)$_POST['return_q']) : '')
                . (!empty($_POST['return_filter']) ? '&filter=' . rawurlencode((string)$_POST['return_filter']) : '');
            break;
        default:
            $result = hr_result(false, 'Unknown action.');
    }
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];
    header('Location: ' . $back, true, 303);
    exit;
}

/*
|--------------------------------------------------------------------------
| Data
|--------------------------------------------------------------------------
*/
$badge = fn(string $s) => '<span class="badge ' . (MR_STATUSES[$s] ?? 'badge-secondary') . '">' . hr_h($s) . '</span>';
$fmtDate = fn(?string $d) => $d ? date('j M Y', strtotime($d)) : '-';
$mySupervisorId = mr_supervisor_id($conn, $uid);
$mySupervisor = $mySupervisorId > 0 ? (hr_users_by_ids($conn, [$mySupervisorId])[0] ?? null) : null;

$report = null;
if ($view === 'report' || ($view === 'write' && isset($_GET['id']))) {
    $report = mr_report($conn, (int)($_GET['id'] ?? 0));
    if (!$report || !mr_can_read($conn, $report, $uid)) {
        $_SESSION['notification'] = ['message' => 'That report was not found or is not shared with you.', 'type' => 'danger'];
        header('Location: monthly-reports', true, 303);
        exit;
    }
}
if ($view === 'write') {
    if (!$report) {
        $period = mr_valid_period((string)($_GET['period'] ?? '')) ?? mr_default_period();
        $report = mr_report_for($conn, $uid, $period);
    }
    if ($report && !mr_can_edit($report, $uid)) {
        header('Location: monthly-reports?view=report&id=' . (int)$report['report_id'], true, 303);
        exit;
    }
    $writePeriod = $report ? (string)$report['period'] : $period;
}
if ($view === 'mine') {
    $mine = mr_my_reports($conn, $uid);
    $mineByPeriod = array_column($mine, null, 'period');
}
if ($view === 'team') {
    $teamPeriod = mr_valid_period((string)($_GET['period'] ?? ''), true) ?? mr_default_period();
    $scope = $canViewAll && ($_GET['scope'] ?? '') !== 'team' ? 'all' : 'team';
    $deptFilter = (int)($_GET['department'] ?? 0);
    $people = hr_employees($conn, $deptFilter > 0 ? ['department' => $deptFilter] : []);
    if ($scope === 'team') {
        $teamIds = array_flip($myTeam);
        $people = array_values(array_filter($people, fn($p) => isset($teamIds[(int)$p['user_id']])));
    }
    $monthReports = mr_reports_in($conn, $teamPeriod);
    $counts = ['Not started' => 0, 'Draft' => 0, 'Submitted' => 0, 'Returned' => 0, 'Approved' => 0];
    foreach ($people as $p) {
        $st = $monthReports[(int)$p['user_id']]['status'] ?? 'Not started';
        $counts[$st] = ($counts[$st] ?? 0) + 1;
    }
    $departments = $canViewAll ? hr_departments($conn) : [];
}
if ($view === 'supervisors') {
    $allStaff = hr_employees($conn);
    $q = trim((string)($_GET['q'] ?? ''));
    $filter = (string)($_GET['filter'] ?? '');
    $teamSizes = [];
    $withoutSupervisor = 0;
    foreach ($allStaff as $s) {
        if (empty($s['supervisor_id'])) {
            $withoutSupervisor++;
        } else {
            $teamSizes[(int)$s['supervisor_id']] = ($teamSizes[(int)$s['supervisor_id']] ?? 0) + 1;
        }
    }
    $needle = mb_strtolower($q);
    $staffList = array_values(array_filter($allStaff, fn($s) =>
        ($filter !== 'none' || empty($s['supervisor_id']))
        && ($needle === '' || str_contains(mb_strtolower($s['name'] . ' ' . $s['email'] . ' ' . ($s['job_title'] ?? '') . ' ' . ($s['department_name'] ?? '') . ' ' . ($s['supervisor_name'] ?? '')), $needle))));
    $supervisorOptions = hr_staff_users($conn);
}

include 'includes/header.php';
?>
<link rel="stylesheet" href="css/hr.css">
<script src="js/hr-ui.js"></script>
<style>
.mr-stats { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 12px; }
.mr-stat { border: 1px solid var(--border); border-radius: var(--radius-md, 10px); padding: 12px 14px; background: var(--surface-card); }
.mr-stat .n { font-size: 26px; font-weight: 800; color: var(--ink-900); line-height: 1.1; font-variant-numeric: tabular-nums; }
.mr-stat .lbl { color: var(--ink-600, #667); font-size: 13px; }
@media (max-width: 480px) { .mr-stats { grid-template-columns: 1fr 1fr; gap: 8px; } .mr-stat { padding: 10px; } .mr-stat .n { font-size: 21px; } }
.mr-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.mr-filters .form-control { width: auto; }
.mr-section { margin-bottom: 18px; }
.mr-section h4 { font-size: 15px; margin: 0 0 6px; color: var(--ink-900); }
.mr-section .mr-text { white-space: pre-wrap; line-height: 1.55; color: var(--ink-800, #222); }
.mr-section .mr-empty { color: var(--ink-600, #667); font-style: italic; }
.mr-field textarea { min-height: 120px; resize: vertical; }
.mr-field .form-hint { margin-top: 2px; }
.mr-meta { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 8px 18px; margin-bottom: 4px; }
.mr-meta .k { display: block; font-size: 12px; color: var(--ink-600, #667); }
.mr-meta .v { font-weight: 600; color: var(--ink-900); }
.mr-comment { border-left: 4px solid var(--red-fg, #c0392b); background: var(--surface-muted, #f7f8fa); padding: 10px 14px; border-radius: 6px; margin-bottom: 14px; }
.mr-comment.ok { border-left-color: var(--green-fg, #1e8449); }
.mr-log { list-style: none; padding: 0; margin: 0; }
.mr-log li { padding: 6px 0; border-bottom: 1px solid var(--border); }
.mr-log li:last-child { border-bottom: 0; }
.mr-assign { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; margin-top: 12px; }
.mr-assign .form-group { margin: 0; min-width: 240px; }
@media print {
    .sidebar, .main-header, .sidebar-overlay, .hr-tabbar, .no-print, .page-hero .hero-actions { display: none !important; }
    .main-content { margin: 0 !important; padding: 0 !important; }
    .card { box-shadow: none !important; border: 0 !important; }
}
</style>

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-file-pen" aria-hidden="true"></i> Monthly Reports</h1>
            <p>Write your monthly report and send it to your supervisor. Supervisors approve reports or return them with comments.</p>
        </div>
        <div class="hero-actions">
            <a class="btn btn-primary" href="monthly-reports?view=write&period=<?= $e(mr_default_period()) ?>"><i class="fas fa-plus" aria-hidden="true"></i> Write <?= $e(mr_period_label(mr_default_period())) ?> report</a>
        </div>
    </div>

    <?php if (count($views) > 1): ?>
    <div class="card hr-tabbar">
        <nav class="tab-nav" aria-label="Monthly report views">
            <?php foreach ($views as $key => $label):
                $icon = ['mine' => 'fa-user', 'team' => 'fa-users', 'supervisors' => 'fa-sitemap'][$key];
                $n = $key === 'team' ? count($waiting) : 0;
                $active = $view === $key || ($key === 'mine' && $view === 'write'); ?>
                <a class="tab-btn<?= $active ? ' active' : '' ?>" href="monthly-reports?view=<?= $key ?>"<?= $active ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $e($label) ?><?php if ($n): ?> <span class="badge"><?= $n ?></span><?php endif; ?></a>
            <?php endforeach; ?>
        </nav>
    </div>
    <?php endif; ?>

<?php if ($view === 'mine'): ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-user-tie" aria-hidden="true"></i> Your supervisor</h3></div>
        <div class="card-body">
            <?php if ($mySupervisor): ?>
                <p>Your reports go to <strong><?= $e($mySupervisor['full_name']) ?></strong>.</p>
            <?php else: ?>
                <div class="alert alert-warning"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> You have no supervisor yet, so you can write reports but not submit them. Ask HR or the Chief Operations Officer to assign your supervisor.</div>
            <?php endif; ?>
            <form method="GET" action="monthly-reports" class="mr-filters">
                <input type="hidden" name="view" value="write">
                <label for="mrPeriodPick">Write or continue the report for</label>
                <select id="mrPeriodPick" name="period" class="form-control">
                    <?php foreach (mr_period_options() as $p => $label):
                        $st = $mineByPeriod[$p]['status'] ?? ''; ?>
                        <option value="<?= $e($p) ?>" <?= $p === mr_default_period() ? 'selected' : '' ?>><?= $e($label) ?><?= $st ? ' (' . $e($st) . ')' : '' ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="btn btn-primary" type="submit"><i class="fas fa-pen" aria-hidden="true"></i> Open</button>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h3><i class="fas fa-folder-open" aria-hidden="true"></i> My reports</h3></div>
        <div class="card-body">
            <?php if (!$mine): ?>
                <div class="empty-state"><i class="fas fa-file-circle-plus" aria-hidden="true"></i><p>You have not written a monthly report yet.</p></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-stack hr-table"<?= sd_list('monthly_report') ?>>
                        <thead><tr><th>Month</th><th>Status</th><th>Supervisor</th><th>Submitted</th><th>Reviewed</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($mine as $r): ?>
                            <tr<?= sd_row('monthly_report', $r) ?>>
                                <td data-label="Month"><strong><?= $e(mr_period_label((string)$r['period'])) ?></strong></td>
                                <td data-label="Status"><?= $badge((string)$r['status']) ?></td>
                                <td data-label="Supervisor"><?= $e($r['supervisor_name'] ?: '-') ?></td>
                                <td data-label="Submitted"><?= $e($fmtDate($r['submitted_at'])) ?></td>
                                <td data-label="Reviewed"><?= $e($fmtDate($r['reviewed_at'])) ?><?php if ($r['status'] === 'Returned' && $r['review_comment']): ?><div class="hr-muted"><?= $e(mb_strimwidth((string)$r['review_comment'], 0, 90, '...')) ?></div><?php endif; ?></td>
                                <td data-label="">
                                    <?php if (mr_can_edit($r, $uid)): ?>
                                        <a class="btn btn-sm btn-primary" href="monthly-reports?view=write&id=<?= (int)$r['report_id'] ?>"><i class="fas fa-pen" aria-hidden="true"></i> <?= $r['status'] === 'Returned' ? 'Revise' : 'Continue' ?></a>
                                    <?php endif; ?>
                                    <a class="btn btn-sm" href="monthly-reports?view=report&id=<?= (int)$r['report_id'] ?>"><i class="fas fa-eye" aria-hidden="true"></i> View</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

<?php elseif ($view === 'write'): ?>
    <?php
    // A new report starts from the month's weekly reports (performance.php).
    $fromWeeks = [];
    if (!$report) {
        require_once __DIR__ . '/includes/performance.php';
        $fromWeeks = pm_ensure_schema($conn) ? array_map(fn($t) => mb_substr($t, 0, MR_MAX_SECTION_LENGTH), pm_month_text($conn, $uid, $writePeriod)) : [];
    }
    ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-file-pen" aria-hidden="true"></i> Monthly report: <?= $e(mr_period_label($writePeriod)) ?></h3><?= $report ? $badge((string)$report['status']) : '' ?></div>
        <div class="card-body">
            <?php if ($report && $report['status'] === 'Returned'): ?>
                <div class="mr-comment"><strong>Returned by <?= $e($report['reviewer_name'] ?: 'your supervisor') ?> on <?= $e($fmtDate($report['reviewed_at'])) ?>:</strong><div class="mr-text" style="white-space:pre-wrap"><?= $e($report['review_comment']) ?></div></div>
            <?php endif; ?>
            <?php if (!$mySupervisor): ?>
                <div class="alert alert-warning"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> You have no supervisor yet. You can save a draft now and submit once HR or the Chief Operations Officer assigns your supervisor.</div>
            <?php endif; ?>
            <?php if ($fromWeeks): ?><div class="alert alert-info">Filled in from your weekly reports for this month. Check it and add what is missing.</div><?php endif; ?>
            <form method="POST" action="monthly-reports" id="mrWriteForm">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">
                <?php if ($report): ?>
                    <input type="hidden" name="period" value="<?= $e($writePeriod) ?>">
                <?php else: ?>
                    <div class="form-group" style="max-width:320px">
                        <label for="mrPeriod" class="required">Month</label>
                        <select id="mrPeriod" name="period" class="form-control" onchange="location.href='monthly-reports?view=write&period=' + encodeURIComponent(this.value)">
                            <?php foreach (mr_period_options() as $p => $label): ?>
                                <option value="<?= $e($p) ?>" <?= $p === $writePeriod ? 'selected' : '' ?>><?= $e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <?php foreach (MR_SECTIONS as $col => [$label, $hint, $required]): ?>
                    <div class="form-group mr-field">
                        <label for="mr_<?= $col ?>"<?= $required ? ' class="required"' : '' ?>><?= $e($label) ?></label>
                        <textarea id="mr_<?= $col ?>" name="<?= $col ?>" class="form-control" maxlength="<?= MR_MAX_SECTION_LENGTH ?>" data-required="<?= $required ? '1' : '0' ?>"><?= $e($report[$col] ?? $fromWeeks[$col] ?? '') ?></textarea>
                        <p class="form-hint"><?= $e($hint) ?></p>
                    </div>
                <?php endforeach; ?>
                <p class="hr-muted">Fields marked as required must be filled in before you submit. You can save a draft at any time.</p>
                <div class="hr-inline">
                    <button class="btn" type="submit" name="submit_mode" value="draft"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save draft</button>
                    <button class="btn btn-primary" type="submit" name="submit_mode" value="submit" <?= $mySupervisor ? '' : 'disabled' ?> onclick="return mrConfirmSubmit();"><i class="fas fa-paper-plane" aria-hidden="true"></i> Submit to <?= $e($mySupervisor['full_name'] ?? 'supervisor') ?></button>
                    <a class="btn" href="monthly-reports">Cancel</a>
                </div>
            </form>
            <?php if ($report && $report['status'] === 'Draft'): ?>
                <form method="POST" action="monthly-reports" style="margin-top:12px" onsubmit="return confirm('Delete this draft? This cannot be undone.');">
                    <?= csrf_field() ?><input type="hidden" name="action" value="delete_draft"><input type="hidden" name="report_id" value="<?= (int)$report['report_id'] ?>">
                    <button class="btn btn-sm btn-danger" type="submit"><i class="fas fa-trash" aria-hidden="true"></i> Delete draft</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

<?php elseif ($view === 'report'): ?>
    <?php $canReview = mr_can_review($conn, $report, $uid); $own = (int)$report['user_id'] === $uid; ?>
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-file-lines" aria-hidden="true"></i> <?= $e($report['user_name']) ?>: <?= $e(mr_period_label((string)$report['period'])) ?></h3>
            <div class="hr-inline no-print">
                <?= $badge((string)$report['status']) ?>
                <?php if (mr_can_edit($report, $uid)): ?><a class="btn btn-sm btn-primary" href="monthly-reports?view=write&id=<?= (int)$report['report_id'] ?>"><i class="fas fa-pen" aria-hidden="true"></i> <?= $report['status'] === 'Returned' ? 'Revise' : 'Edit' ?></a><?php endif; ?>
                <button type="button" class="btn btn-sm" onclick="window.print()"><i class="fas fa-print" aria-hidden="true"></i> Print</button>
            </div>
        </div>
        <div class="card-body">
            <div class="mr-meta">
                <div><span class="k">Staff member</span><span class="v"><?= $e($report['user_name']) ?></span></div>
                <div><span class="k">Job title</span><span class="v"><?= $e($report['job_title'] ?: '-') ?></span></div>
                <div><span class="k">Department</span><span class="v"><?= $e($report['department_name'] ?: '-') ?></span></div>
                <div><span class="k">Supervisor</span><span class="v"><?= $e($report['supervisor_name'] ?: '-') ?></span></div>
                <div><span class="k">Submitted</span><span class="v"><?= $e($fmtDate($report['submitted_at'])) ?></span></div>
                <div><span class="k">Status</span><span class="v"><?= $e($report['status']) ?><?= $report['reviewed_at'] ? ' ' . $e($fmtDate($report['reviewed_at'])) . ($report['reviewer_name'] ? ' by ' . $e($report['reviewer_name']) : '') : '' ?></span></div>
            </div>
        </div>
    </div>

    <?php if ($report['review_comment'] && in_array($report['status'], ['Returned', 'Approved'], true)): ?>
        <div class="mr-comment<?= $report['status'] === 'Approved' ? ' ok' : '' ?>"><strong><?= $report['status'] === 'Approved' ? 'Supervisor comments' : 'Returned for changes' ?>:</strong><div style="white-space:pre-wrap"><?= $e($report['review_comment']) ?></div></div>
    <?php endif; ?>

    <div class="card">
        <div class="card-body">
            <?php foreach (MR_SECTIONS as $col => [$label]): ?>
                <div class="mr-section">
                    <h4><?= $e($label) ?></h4>
                    <?php if (trim((string)$report[$col]) !== ''): ?>
                        <div class="mr-text"><?= $e($report[$col]) ?></div>
                    <?php else: ?>
                        <div class="mr-empty">Nothing written.</div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if ($canReview): ?>
    <div class="card no-print">
        <div class="card-header"><h3><i class="fas fa-clipboard-check" aria-hidden="true"></i> Your review</h3></div>
        <div class="card-body">
            <form method="POST" action="monthly-reports">
                <?= csrf_field() ?><input type="hidden" name="action" value="review"><input type="hidden" name="report_id" value="<?= (int)$report['report_id'] ?>">
                <div class="form-group"><label for="mrComment">Comments to <?= $e($report['user_name']) ?> (required when returning)</label><textarea id="mrComment" name="comment" class="form-control" rows="4" maxlength="5000"></textarea></div>
                <div class="hr-inline">
                    <button class="btn btn-primary" name="decision" value="Approved"><i class="fas fa-check" aria-hidden="true"></i> Approve</button>
                    <button class="btn btn-danger" name="decision" value="Returned" onclick="var c=document.getElementById('mrComment'); if(!c.value.trim()){c.focus(); c.setCustomValidity('Say what needs to change.'); c.reportValidity(); c.setCustomValidity(''); return false;}"><i class="fas fa-rotate-left" aria-hidden="true"></i> Return for changes</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php $log = mr_log($conn, (int)$report['report_id']); if ($log): ?>
    <div class="card no-print">
        <div class="card-header"><h3><i class="fas fa-clock-rotate-left" aria-hidden="true"></i> History</h3></div>
        <div class="card-body">
            <ul class="mr-log">
                <?php foreach ($log as $l): ?>
                    <li><strong><?= $e($l['action']) ?></strong> by <?= $e($l['actor_name'] ?: 'someone') ?> <span class="hr-muted"><?= $e(date('j M Y, H:i', strtotime((string)$l['created_at']))) ?></span><?php if ($l['note']): ?><div class="hr-muted" style="white-space:pre-wrap"><?= $e($l['note']) ?></div><?php endif; ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>
    <?php endif; ?>
    <p class="no-print"><a href="monthly-reports?view=<?= $own ? 'mine' : 'team' ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back</a></p>

<?php elseif ($view === 'team'): ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-inbox" aria-hidden="true"></i> Waiting for your review</h3></div>
        <div class="card-body">
            <?php if (!$waiting): ?>
                <div class="empty-state"><i class="fas fa-mug-hot" aria-hidden="true"></i><p>No monthly reports are waiting for you.</p></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-stack hr-table"<?= sd_list('monthly_report') ?>>
                        <thead><tr><th>Staff</th><th>Month</th><th>Submitted</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($waiting as $r): ?>
                            <tr<?= sd_row('monthly_report', $r) ?>>
                                <td data-label="Staff"><strong><?= $e($r['user_name']) ?></strong><div class="hr-muted"><?= $e(trim(($r['job_title'] ?: '') . ($r['department_name'] ? ' | ' . $r['department_name'] : ''), ' |')) ?></div></td>
                                <td data-label="Month"><?= $e(mr_period_label((string)$r['period'])) ?></td>
                                <td data-label="Submitted"><?= $e($fmtDate($r['submitted_at'])) ?></td>
                                <td data-label=""><a class="btn btn-sm btn-primary" href="monthly-reports?view=report&id=<?= (int)$r['report_id'] ?>"><i class="fas fa-clipboard-check" aria-hidden="true"></i> Review</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h3><i class="fas fa-calendar-check" aria-hidden="true"></i> Who has reported for <?= $e(mr_period_label($teamPeriod)) ?></h3></div>
        <div class="card-body">
            <form method="GET" action="monthly-reports" class="mr-filters" style="margin-bottom:14px">
                <input type="hidden" name="view" value="team">
                <label for="mrTeamPeriod">Month</label>
                <select id="mrTeamPeriod" name="period" class="form-control" onchange="this.form.submit()">
                    <?php foreach (mr_period_options() as $p => $label): ?><option value="<?= $e($p) ?>" <?= $p === $teamPeriod ? 'selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
                </select>
                <?php if ($canViewAll): ?>
                    <select name="scope" class="form-control" aria-label="Whose reports" onchange="this.form.submit()">
                        <option value="all" <?= $scope === 'all' ? 'selected' : '' ?>>All staff</option>
                        <option value="team" <?= $scope === 'team' ? 'selected' : '' ?>>People I supervise</option>
                    </select>
                    <select name="department" class="form-control" aria-label="Department" onchange="this.form.submit()">
                        <option value="0">All departments</option>
                        <?php foreach ($departments as $d): ?><option value="<?= (int)$d['department_id'] ?>" <?= (int)$d['department_id'] === $deptFilter ? 'selected' : '' ?>><?= $e($d['department_name']) ?></option><?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </form>
            <div class="mr-stats" style="margin-bottom:14px">
                <?php foreach ($counts as $label => $n): ?>
                    <div class="mr-stat"><div class="n"><?= (int)$n ?></div><div class="lbl"><?= $e($label === 'Draft' ? 'Draft (not sent)' : $label) ?></div></div>
                <?php endforeach; ?>
            </div>
            <?php if (!$people): ?>
                <div class="empty-state"><i class="fas fa-users" aria-hidden="true"></i><p><?= $scope === 'team' ? 'Nobody is assigned to you as supervisor yet.' : 'No staff found.' ?></p></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-stack hr-table"<?= sd_list('monthly_report') ?>>
                        <thead><tr><th>Staff</th><th>Department</th><th>Supervisor</th><th>Status</th><th>Submitted</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($people as $p):
                            $r = $monthReports[(int)$p['user_id']] ?? null;
                            $st = $r['status'] ?? 'Not started'; ?>
                            <tr<?= sd_row('monthly_report', $r ?? 0) ?>>
                                <td data-label="Staff"><strong><?= $e($p['name']) ?></strong><?php if (!empty($p['job_title'])): ?><div class="hr-muted"><?= $e($p['job_title']) ?></div><?php endif; ?></td>
                                <td data-label="Department"><?= $e($p['department_name'] ?: '-') ?></td>
                                <td data-label="Supervisor"><?= $p['supervisor_name'] ? $e($p['supervisor_name']) : '<span class="hr-muted">None assigned</span>' ?></td>
                                <td data-label="Status"><?= $r ? $badge($st) : '<span class="badge badge-light">Not started</span>' ?></td>
                                <td data-label="Submitted"><?= $e($fmtDate($r['submitted_at'] ?? null)) ?></td>
                                <td data-label=""><?php if ($r && $r['status'] !== 'Draft'): ?><a class="btn btn-sm" href="monthly-reports?view=report&id=<?= (int)$r['report_id'] ?>"><i class="fas fa-eye" aria-hidden="true"></i> Open</a><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

<?php elseif ($view === 'supervisors'): ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-sitemap" aria-hidden="true"></i> Assign supervisors</h3></div>
        <div class="card-body">
            <p class="hr-muted">A staff member's supervisor receives their monthly reports, and also approves their leave and reviews their appraisals. Tick the staff, choose the supervisor, then apply.</p>
            <form method="GET" action="monthly-reports" class="mr-filters" style="margin-bottom:12px">
                <input type="hidden" name="view" value="supervisors">
                <input type="search" name="q" class="form-control" placeholder="Search name, job, department" value="<?= $e($q) ?>" aria-label="Search staff">
                <select name="filter" class="form-control" aria-label="Show" onchange="this.form.submit()">
                    <option value="">All staff</option>
                    <option value="none" <?= $filter === 'none' ? 'selected' : '' ?>>No supervisor (<?= (int)$withoutSupervisor ?>)</option>
                </select>
                <button class="btn" type="submit"><i class="fas fa-magnifying-glass" aria-hidden="true"></i> Search</button>
                <?php if ($q !== '' || $filter !== ''): ?><a class="btn" href="monthly-reports?view=supervisors">Clear</a><?php endif; ?>
            </form>
            <?php if ($withoutSupervisor > 0 && $filter !== 'none'): ?>
                <div class="alert alert-warning"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> <?= (int)$withoutSupervisor ?> staff <?= $withoutSupervisor === 1 ? 'member has' : 'members have' ?> no supervisor and cannot submit monthly reports. <a href="monthly-reports?view=supervisors&filter=none">Show them</a>.</div>
            <?php endif; ?>
            <form method="POST" action="monthly-reports" data-bulk-scope id="mrAssignForm">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="assign">
                <input type="hidden" name="return_q" value="<?= $e($q) ?>">
                <input type="hidden" name="return_filter" value="<?= $e($filter) ?>">
                <?php if (!$staffList): ?>
                    <div class="empty-state"><i class="fas fa-users" aria-hidden="true"></i><p>No staff match.</p></div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-stack hr-table">
                        <thead><tr><th class="hr-sel-col"><input type="checkbox" class="hr-sel-all" aria-label="Select all staff"></th><th>Staff</th><th>Job title</th><th>Department</th><th>Current supervisor</th><th>Supervises</th></tr></thead>
                        <tbody>
                        <?php foreach ($staffList as $s): ?>
                            <tr>
                                <td data-label="Select"><input type="checkbox" class="hr-sel" name="user_ids[]" value="<?= (int)$s['user_id'] ?>" aria-label="Select <?= $e($s['name']) ?>"></td>
                                <td data-label="Staff"><strong><?= $e($s['name']) ?></strong><div class="hr-muted"><?= $e($s['role']) ?><?= empty($s['employee_id']) ? ' | no HR profile yet' : '' ?></div></td>
                                <td data-label="Job title"><?= $e($s['job_title'] ?: '-') ?></td>
                                <td data-label="Department"><?= $e($s['department_name'] ?: '-') ?></td>
                                <td data-label="Current supervisor"><?= $s['supervisor_name'] ? $e($s['supervisor_name']) : '<span class="badge badge-warning">None</span>' ?></td>
                                <td data-label="Supervises"><?= (int)($teamSizes[(int)$s['user_id']] ?? 0) ?: '-' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="mr-assign">
                    <div class="form-group">
                        <label for="mrSupervisor" class="required">Supervisor for the ticked staff</label>
                        <select id="mrSupervisor" name="supervisor_id" class="form-control" required>
                            <option value="">Choose a supervisor</option>
                            <?php foreach ($supervisorOptions as $o): ?><option value="<?= (int)$o['user_id'] ?>"><?= $e($o['full_name']) ?> (<?= $e($o['role']) ?>)</option><?php endforeach; ?>
                            <option value="0">Remove supervisor</option>
                        </select>
                    </div>
                    <button class="btn btn-primary" type="submit" data-bulk-required onclick="return mrConfirmAssign();"><i class="fas fa-user-check" aria-hidden="true"></i> Apply to ticked staff</button>
                </div>
                <?php endif; ?>
            </form>
        </div>
    </div>
<?php endif; ?>
</div>

<script>
function mrConfirmSubmit() {
    var form = document.getElementById('mrWriteForm');
    var missing = [];
    form.querySelectorAll('textarea[data-required="1"]').forEach(function (t) {
        if (!t.value.trim()) missing.push(t.closest('.form-group').querySelector('label').textContent.trim());
    });
    if (missing.length) {
        alert('Please fill in: ' + missing.join(', ') + '.');
        return false;
    }
    return confirm('Submit this report to your supervisor? You cannot change it unless it is returned to you.');
}
function mrConfirmAssign() {
    var form = document.getElementById('mrAssignForm');
    var n = form.querySelectorAll('input.hr-sel:checked').length;
    var sel = document.getElementById('mrSupervisor');
    if (!n) { alert('Tick at least one staff member.'); return false; }
    if (sel.value === '') { sel.reportValidity(); return false; }
    var who = sel.value === '0' ? 'remove the supervisor of' : 'make ' + sel.options[sel.selectedIndex].text + ' the supervisor of';
    return confirm('This will ' + who + ' ' + n + ' staff member' + (n === 1 ? '' : 's') + '. Continue?');
}
</script>

<?php include 'includes/footer.php'; ?>
