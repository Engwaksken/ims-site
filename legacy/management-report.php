<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Monthly management report (Executive Director)
|--------------------------------------------------------------------------
| One printable report for a month: People & HR (headcount, leave, contracts,
| compliance, recruitment) and Projects & Programs (health, progress,
| overdue work, follow-ups). Built from the leave module, HR module and the
| Projects & Programs dashboard; nothing is stored. Print / Save as PDF uses
| the browser's print dialog.
*/

$page_title = 'Management Report';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/leave.php';
require_once __DIR__ . '/includes/portfolio.php';
check_role(['Administrator', 'Executive Director', 'Program Director', 'Programs Lead', 'HR', 'MEAL Lead']);

$e = 'hr_h';
$ready = leave_ensure_schema($conn) && pf_ensure_schema($conn);
if (!$ready) {
    include 'includes/header.php';
    echo '<div class="card"><div class="card-body"><div class="alert alert-warning">The management report is unavailable right now. Please try again later.</div></div></div>';
    include 'includes/footer.php';
    exit;
}

// Period: a calendar month (default: this month to date).
$month = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['month'] ?? '')) ? (string)$_GET['month'] : date('Y-m');
$from = $month . '-01';
$to = date('Y-m-t', strtotime($from));
$today = date('Y-m-d');
$asOf = min($to, $today);
$periodLabel = date('F Y', strtotime($from)) . ($to > $today && $from <= $today ? ' (to ' . date('j M', strtotime($today)) . ')' : '');
$year = (int)substr($from, 0, 4);

/*
|--------------------------------------------------------------------------
| People & HR
|--------------------------------------------------------------------------
*/
$staff = hr_employees($conn);
$headcount = count($staff);
$byDept = [];
$byContract = [];
$newStaff = [];
foreach ($staff as $s) {
    $byDept[$s['department_name'] ?: 'No department']= ($byDept[$s['department_name'] ?: 'No department'] ?? 0) + 1;
    $byContract[$s['contract_type'] ?: 'Not set'] = ($byContract[$s['contract_type'] ?: 'Not set'] ?? 0) + 1;
    if (!empty($s['start_date']) && $s['start_date'] >= $from && $s['start_date'] <= $to) {
        $newStaff[] = $s;
    }
}
arsort($byDept);
arsort($byContract);

$onLeave = leave_on_leave($conn, $asOf);
$leaveInPeriod = hr_rows(
    $conn,
    "SELECT t.name, COUNT(*) AS requests, COUNT(DISTINCT r.user_id) AS people, SUM(r.days) AS days
       FROM hr_leave_requests r JOIN hr_leave_types t ON t.type_id = r.type_id
      WHERE r.status = 'Approved' AND r.start_date BETWEEN ? AND ?
      GROUP BY t.type_id, t.name ORDER BY days DESC",
    'ss',
    [$from, $to]
);
$leavePending = leave_pending_count($conn);

$annual = null;
foreach (leave_types($conn) as $t) {
    if ((int)$t['tracks_balance'] === 1) {
        $annual = $t;
        break;
    }
}
$annualRows = [];
if ($annual) {
    $bal = leave_balances($conn, $year);
    foreach ($staff as $s) {
        $b = $bal[(int)$s['user_id']][(int)$annual['type_id']] ?? null;
        if ($b) {
            $annualRows[] = ['name' => $s['name'], 'remaining' => $b['remaining'], 'taken' => $b['taken'], 'allowed' => $b['entitlement'] + $b['adjustment']];
        }
    }
    usort($annualRows, fn($a, $b) => $b['remaining'] <=> $a['remaining']);
}
$annualTaken = array_sum(array_column($annualRows, 'taken'));
$annualAllowed = array_sum(array_column($annualRows, 'allowed'));

$contracts = hr_contracts($conn, HR_CONTRACT_NOTICE_DAYS, true);
$compliance = [
    'no_profile' => count(array_filter($staff, fn($s) => !$s['has_profile'])),
    'missing_docs' => count(array_filter($staff, fn($s) => (bool)$s['missing_docs'])),
    'pending_policies' => count(array_filter($staff, fn($s) => $s['policies_pending'] > 0)),
    'compliant' => count(array_filter($staff, fn($s) => $s['compliant'])),
];
$recruit = [
    'open_jobs' => (int)(hr_row($conn, "SELECT SUM(status = 'Published' AND (deadline IS NULL OR deadline >= CURDATE())) AS n FROM jobs")['n'] ?? 0),
    'applications' => (int)(hr_row($conn, "SELECT COUNT(*) AS n FROM job_applications WHERE status <> 'Draft' AND submitted_at BETWEEN ? AND ?", 'ss', [$from . ' 00:00:00', $to . ' 23:59:59'])['n'] ?? 0),
    'interviews' => (int)(hr_row($conn, "SELECT COUNT(*) AS n FROM hr_interviews WHERE status <> 'Cancelled' AND scheduled_at BETWEEN ? AND ?", 'ss', [$from . ' 00:00:00', $to . ' 23:59:59'])['n'] ?? 0),
    'hired' => (int)(hr_row($conn, "SELECT COUNT(*) AS n FROM hr_candidates WHERE stage = 'Hired' AND stage_changed_at BETWEEN ? AND ?", 'ss', [$from . ' 00:00:00', $to . ' 23:59:59'])['n'] ?? 0),
];

/*
|--------------------------------------------------------------------------
| Projects & Programs
|--------------------------------------------------------------------------
*/
$portfolio = pf_portfolio($conn);
$activeItems = array_filter($portfolio, fn($it) => $it['health'] !== 'Closed');
$health = array_fill_keys(array_keys(PF_HEALTH), 0);
foreach ($portfolio as $it) {
    $health[$it['health']]++;
}
$overdueActivities = array_sum(array_map(fn($it) => (int)($it['workplan']['activities_overdue'] ?? 0), $activeItems));
$withProgress = array_filter($activeItems, fn($it) => !empty($it['workplan']) && (int)$it['workplan']['activities'] > 0);
$avgProgress = $withProgress ? round(array_sum(array_map(fn($it) => (float)$it['workplan']['progress'], $withProgress)) / count($withProgress), 1) : null;
$withInd = array_filter($activeItems, fn($it) => $it['indicator_pct'] !== null);
$avgIndicators = $withInd ? round(array_sum(array_column($withInd, 'indicator_pct')) / count($withInd), 1) : null;
$attentionItems = array_filter($activeItems, fn($it) => in_array($it['health'], ['At risk', 'Needs attention'], true));
$fu = hr_row(
    $conn,
    "SELECT SUM(status = 'Open') AS open_n, SUM(status = 'Open' AND due_date IS NOT NULL AND due_date < ?) AS overdue_n,
            SUM(status = 'Done' AND done_at BETWEEN ? AND ?) AS closed_n, SUM(created_at BETWEEN ? AND ?) AS raised_n
       FROM portfolio_followups",
    'sssss',
    [$today, $from . ' 00:00:00', $to . ' 23:59:59', $from . ' 00:00:00', $to . ' 23:59:59']
) ?? [];
$endingSoon = array_filter($activeItems, fn($it) => $it['days_to_end'] !== null && $it['days_to_end'] >= 0 && $it['days_to_end'] <= PF_ENDING_SOON_DAYS);

$fmt = fn($n) => rtrim(rtrim(number_format((float)$n, 1), '0'), '.');
$months = [];
for ($i = 0; $i < 12; $i++) {
    $m = date('Y-m', strtotime(date('Y-m-01') . " -{$i} months"));
    $months[$m] = date('F Y', strtotime($m . '-01'));
}

include 'includes/header.php';
?>
<link rel="stylesheet" href="css/hr.css">
<style>
.mr-head { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 12px; align-items: flex-end; }
.mr-kpis { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(170px, 100%), 1fr)); gap: 12px; }
@media (max-width: 480px) { .mr-kpis { grid-template-columns: 1fr 1fr; gap: 8px; } .mr-kpi { padding: 10px; } .mr-kpi .n { font-size: 21px; } }
.mr-kpi { border: 1px solid var(--border); border-radius: var(--radius-md, 10px); padding: 12px 14px; background: var(--surface-card); }
.mr-kpi .n { font-size: 26px; font-weight: 800; color: var(--ink-900); line-height: 1.1; font-variant-numeric: tabular-nums; }
.mr-kpi .l { font-size: 12px; color: var(--ink-500); font-weight: 600; }
.mr-kpi.is-red .n { color: var(--red-fg); }
.mr-kpi.is-amber .n { color: var(--amber-fg); }
.mr-kpi.is-green .n { color: var(--green-fg); }
.mr-cols { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(300px, 100%), 1fr)); gap: 18px; }
.mr-cols h4 { font-size: 13px; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-300); margin: 0 0 8px; }
.mr-t { width: 100%; border-collapse: collapse; font-size: 13px; }
.mr-t th, .mr-t td { padding: 6px 6px; border-bottom: 1px solid var(--border); text-align: left; vertical-align: top; }
.mr-t th { font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-300); }
.mr-t .r { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.mr-red { color: var(--red-fg); font-weight: 700; }
.mr-section { page-break-inside: avoid; }
@media print {
    .mr-noprint { display: none !important; }
    .page-hero { padding: 0 !important; background: none !important; box-shadow: none !important; }
    .card { break-inside: avoid; }
    a { color: inherit; text-decoration: none; }
}
</style>

<div class="page-stack">
    <div class="page-hero">
        <div class="mr-head" style="width:100%">
            <div>
                <h1><i class="fas fa-file-lines" aria-hidden="true"></i> Management report: <?= $e($periodLabel) ?></h1>
                <p><?= $e(hr_org_name()) ?> | People &amp; HR and Projects &amp; Programs | produced <?= $e(date('j M Y, H:i')) ?></p>
            </div>
            <form method="GET" action="management-report" class="hr-inline mr-noprint">
                <label class="sr-only" for="mrMonth">Month</label>
                <select id="mrMonth" name="month" class="form-control" onchange="this.form.submit()"><?php foreach ($months as $k => $lbl): ?><option value="<?= $k ?>"<?= $k === $month ? ' selected' : '' ?>><?= $e($lbl) ?></option><?php endforeach; ?></select>
                <noscript><button class="btn btn-secondary">Show</button></noscript>
                <button type="button" class="btn btn-primary" onclick="window.print()"><i class="fas fa-print" aria-hidden="true"></i> Print / Save as PDF</button>
            </form>
        </div>
    </div>

    <div class="card mr-section">
        <div class="card-header"><h3>Summary</h3></div>
        <div class="card-body">
            <div class="mr-kpis">
                <div class="mr-kpi"><div class="n"><?= $headcount ?></div><div class="l">Active staff</div></div>
                <div class="mr-kpi"><div class="n"><?= count($onLeave) ?></div><div class="l">On leave <?= $asOf === $today ? 'today' : 'on ' . $e(date('j M', strtotime($asOf))) ?></div></div>
                <div class="mr-kpi"><div class="n"><?= $fmt(array_sum(array_column($leaveInPeriod, 'days'))) ?></div><div class="l">Leave days approved (starting this month)</div></div>
                <div class="mr-kpi<?= $contracts ? ' is-amber' : '' ?>"><div class="n"><?= count($contracts) ?></div><div class="l">Contracts ending within <?= HR_CONTRACT_NOTICE_DAYS ?> days</div></div>
                <div class="mr-kpi"><div class="n"><?= count(array_filter($activeItems, fn($it) => $it['type'] === 'Project')) ?> | <?= count(array_filter($activeItems, fn($it) => $it['type'] === 'Program')) ?></div><div class="l">Active projects | programs</div></div>
                <div class="mr-kpi is-red"><div class="n"><?= $health['At risk'] ?></div><div class="l">At risk</div></div>
                <div class="mr-kpi is-amber"><div class="n"><?= $health['Needs attention'] ?></div><div class="l">Need attention</div></div>
                <div class="mr-kpi is-green"><div class="n"><?= $health['On track'] ?></div><div class="l">On track</div></div>
                <div class="mr-kpi"><div class="n"><?= $avgProgress === null ? '-' : $fmt($avgProgress) . '%' ?></div><div class="l">Average workplan progress</div></div>
                <div class="mr-kpi<?= $overdueActivities ? ' is-red' : '' ?>"><div class="n"><?= $overdueActivities ?></div><div class="l">Workplan activities overdue</div></div>
            </div>
        </div>
    </div>

    <div class="card mr-section">
        <div class="card-header"><h3><i class="fas fa-users" aria-hidden="true"></i> People &amp; HR</h3></div>
        <div class="card-body">
            <div class="mr-cols">
                <div>
                    <h4>Headcount by department</h4>
                    <table class="mr-t"><tbody>
                        <?php foreach ($byDept as $d => $n): ?><tr><td><?= $e($d) ?></td><td class="r"><?= $n ?></td></tr><?php endforeach; ?>
                        <tr><th>Total</th><th class="r"><?= $headcount ?></th></tr>
                    </tbody></table>
                    <p class="hr-muted" style="margin-top:6px">By contract: <?= $e(implode(', ', array_map(fn($k, $v) => $k . ' ' . $v, array_keys($byContract), $byContract))) ?><?= $newStaff ? ' | Joined this month: ' . $e(implode(', ', array_column($newStaff, 'name'))) : '' ?></p>
                </div>
                <div>
                    <h4>Leave approved this month</h4>
                    <?php if (!$leaveInPeriod): ?><p class="hr-muted">No approved leave starting this month.</p><?php else: ?>
                    <table class="mr-t"><thead><tr><th>Type</th><th class="r">People</th><th class="r">Days</th></tr></thead><tbody>
                        <?php foreach ($leaveInPeriod as $l): ?><tr><td><?= $e($l['name']) ?></td><td class="r"><?= (int)$l['people'] ?></td><td class="r"><?= $fmt($l['days']) ?></td></tr><?php endforeach; ?>
                    </tbody></table>
                    <?php endif; ?>
                    <p class="hr-muted" style="margin-top:6px"><?= $leavePending ?> request<?= $leavePending === 1 ? '' : 's' ?> waiting for approval.<?php if ($annual && $annualAllowed > 0): ?> <?= $e($annual['name']) ?> <?= $year ?>: <?= $fmt($annualTaken) ?> of <?= $fmt($annualAllowed) ?> days taken across staff (<?= $fmt($annualTaken / $annualAllowed * 100) ?>%).<?php endif; ?></p>
                </div>
                <div>
                    <h4>On leave <?= $asOf === $today ? 'today' : 'on ' . $e(date('j M', strtotime($asOf))) ?></h4>
                    <?php if (!$onLeave): ?><p class="hr-muted">Nobody.</p><?php else: ?>
                    <table class="mr-t"><thead><tr><th>Staff</th><th>Type</th><th>Back</th></tr></thead><tbody>
                        <?php foreach ($onLeave as $r): ?><tr><td><?= $e($r['user_name']) ?></td><td><?= $e($r['type_name']) ?></td><td><?= $e(date('j M', strtotime((string)$r['return_date']))) ?></td></tr><?php endforeach; ?>
                    </tbody></table>
                    <?php endif; ?>
                </div>
            </div>

            <div class="mr-cols" style="margin-top:18px">
                <div>
                    <h4>Contracts ending within <?= HR_CONTRACT_NOTICE_DAYS ?> days</h4>
                    <?php if (!$contracts): ?><p class="hr-muted">None recorded.</p><?php else: ?>
                    <table class="mr-t"><thead><tr><th>Staff</th><th>Ends</th><th class="r">Days</th></tr></thead><tbody>
                        <?php foreach ($contracts as $c): $left = (int)$c['contract_days_left']; ?><tr><td><?= $e($c['name']) ?><div class="hr-muted"><?= $e($c['job_title'] ?: $c['role']) ?></div></td><td><?= $e(date('j M Y', strtotime((string)$c['contract_end_date']))) ?></td><td class="r<?= $left <= HR_CONTRACT_FOLLOWUP_DAYS ? ' mr-red' : '' ?>"><?= $left < 0 ? 'ended' : $left ?></td></tr><?php endforeach; ?>
                    </tbody></table>
                    <?php endif; ?>
                </div>
                <div>
                    <h4>HR files &amp; policies</h4>
                    <table class="mr-t"><tbody>
                        <tr><td>Staff with everything complete</td><td class="r"><?= $compliance['compliant'] ?> / <?= $headcount ?></td></tr>
                        <tr><td>Missing required documents</td><td class="r<?= $compliance['missing_docs'] ? ' mr-red' : '' ?>"><?= $compliance['missing_docs'] ?></td></tr>
                        <tr><td>Policies not yet acknowledged</td><td class="r"><?= $compliance['pending_policies'] ?></td></tr>
                        <tr><td>No employee profile yet</td><td class="r"><?= $compliance['no_profile'] ?></td></tr>
                    </tbody></table>
                </div>
                <div>
                    <h4>Recruitment this month</h4>
                    <table class="mr-t"><tbody>
                        <tr><td>Open job adverts (today)</td><td class="r"><?= $recruit['open_jobs'] ?></td></tr>
                        <tr><td>Applications received</td><td class="r"><?= $recruit['applications'] ?></td></tr>
                        <tr><td>Interviews held or scheduled</td><td class="r"><?= $recruit['interviews'] ?></td></tr>
                        <tr><td>Candidates marked hired</td><td class="r"><?= $recruit['hired'] ?></td></tr>
                    </tbody></table>
                </div>
            </div>
            <?php if ($annualRows): ?>
                <p class="hr-muted" style="margin-top:14px">Most <?= $e(strtolower($annual['name'])) ?> still to take: <?= $e(implode(', ', array_map(fn($r) => $r['name'] . ' ' . $fmt($r['remaining']), array_slice($annualRows, 0, 5)))) ?>.</p>
            <?php endif; ?>
        </div>
    </div>

    <div class="card mr-section">
        <div class="card-header"><h3><i class="fas fa-diagram-project" aria-hidden="true"></i> Projects &amp; Programs</h3></div>
        <div class="card-body">
            <div class="mr-cols">
                <div>
                    <h4>Portfolio</h4>
                    <table class="mr-t"><tbody>
                        <tr><td>Active projects and programs</td><td class="r"><?= count($activeItems) ?></td></tr>
                        <tr><td>Without a named lead</td><td class="r<?= count(array_filter($activeItems, fn($it) => !$it['lead_user_id'])) ? ' mr-red' : '' ?>"><?= count(array_filter($activeItems, fn($it) => !$it['lead_user_id'])) ?></td></tr>
                        <tr><td>Average workplan progress</td><td class="r"><?= $avgProgress === null ? '-' : $fmt($avgProgress) . '%' ?></td></tr>
                        <tr><td>Average indicator achievement</td><td class="r"><?= $avgIndicators === null ? '-' : $fmt($avgIndicators) . '%' ?></td></tr>
                        <tr><td>Activities overdue</td><td class="r<?= $overdueActivities ? ' mr-red' : '' ?>"><?= $overdueActivities ?></td></tr>
                        <tr><td>Ending within <?= PF_ENDING_SOON_DAYS ?> days</td><td class="r"><?= count($endingSoon) ?></td></tr>
                    </tbody></table>
                </div>
                <div>
                    <h4>Follow-ups</h4>
                    <table class="mr-t"><tbody>
                        <tr><td>Raised this month</td><td class="r"><?= (int)($fu['raised_n'] ?? 0) ?></td></tr>
                        <tr><td>Closed this month</td><td class="r"><?= (int)($fu['closed_n'] ?? 0) ?></td></tr>
                        <tr><td>Open now</td><td class="r"><?= (int)($fu['open_n'] ?? 0) ?></td></tr>
                        <tr><td>Open and past due</td><td class="r<?= (int)($fu['overdue_n'] ?? 0) ? ' mr-red' : '' ?>"><?= (int)($fu['overdue_n'] ?? 0) ?></td></tr>
                    </tbody></table>
                </div>
            </div>

            <h4 style="margin:18px 0 8px;font-size:13px;text-transform:uppercase;letter-spacing:.04em;color:var(--ink-300)">Needing attention</h4>
            <?php if (!$attentionItems): ?>
                <p class="hr-muted">Nothing flagged: every active project and program is on track.</p>
            <?php else: ?>
            <div class="table-responsive">
                <table class="mr-t">
                    <thead><tr><th>Project / program</th><th>Lead</th><th class="r">Progress</th><th>Health</th><th>Why</th></tr></thead>
                    <tbody>
                    <?php foreach ($attentionItems as $it): ?>
                        <tr>
                            <td><strong><?= $e($it['name']) ?></strong><div class="hr-muted"><?= $e($it['type']) ?><?= $it['code'] ? ' | ' . $e($it['code']) : '' ?><?= $it['donor_name'] ? ' | ' . $e($it['donor_name']) : '' ?></div></td>
                            <td><?= $it['lead_name'] ? $e($it['lead_name']) : '<span class="mr-red">None</span>' ?></td>
                            <td class="r"><?= !empty($it['workplan']) && (int)$it['workplan']['activities'] ? $fmt($it['workplan']['progress']) . '%' : '-' ?></td>
                            <td><span class="badge <?= PF_HEALTH[$it['health']] ?>"><?= $e($it['health']) ?></span></td>
                            <td><?= $e(implode('; ', array_map(fn($f) => $f[1], $it['flags']))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <p class="hr-muted">Sources: Leave and HR Operations (staff profiles, leave, contracts, policies, recruitment) and the Projects &amp; Programs dashboard (workplans, indicators, follow-ups). Figures are only as current as the records in the IMS. <span class="mr-noprint"><a href="portfolio">Projects &amp; Programs dashboard</a> | <a href="leave?view=dashboard">Leave dashboard</a></span></p>
</div>

<?php include 'includes/footer.php'; ?>
