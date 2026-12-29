<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Projects & Programs dashboard (see includes/portfolio.php)
|--------------------------------------------------------------------------
| Every project and program: lead, status, timeline, workplan progress,
| indicators, budget, health and what needs follow-up. Leads and
| follow-up items are managed here.
*/

$page_title = 'Projects & Programs';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/portfolio.php';
check_role(IMS_STAFF_ROLES);

$uid = (int)$_SESSION['user_id'];
$e = 'hr_h';

if (!pf_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="card"><div class="card-body"><div class="alert alert-warning">The Projects &amp; Programs dashboard is unavailable right now. Please try again later.</div></div></div>';
    include 'includes/footer.php';
    exit;
}

$viewAll = pf_can_view_all();
$canManage = pf_can_manage();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $type = in_array($_POST['entity_type'] ?? '', ['Project', 'Program'], true) ? (string)$_POST['entity_type'] : '';
    $result = match ((string)($_POST['action'] ?? '')) {
        'set_lead' => $canManage && $type !== ''
            ? pf_set_lead($conn, $type, (int)($_POST['entity_id'] ?? 0), (int)($_POST['lead_user_id'] ?? 0), $uid)
            : hr_result(false, 'You do not have permission to assign leads.'),
        'add_followup' => pf_add_followup($conn, $_POST, $uid, $viewAll),
        'close_followup' => pf_close_followup($conn, (int)($_POST['followup_id'] ?? 0), (string)($_POST['done_note'] ?? ''), $uid, $viewAll),
        default => hr_result(false, 'Unknown action.'),
    };
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];
    $back = 'portfolio';
    $qs = preg_replace('/[^A-Za-z0-9_\-=&%.+]/', '', (string)($_POST['return_qs'] ?? ''));
    $open = preg_replace('/[^A-Za-z0-9:]/', '', (string)($_POST['open'] ?? ''));
    header('Location: ' . $back . ($qs !== '' ? '?' . $qs : '') . ($open !== '' ? '#pf-' . str_replace(':', '-', $open) : ''), true, 303);
    exit;
}

/*
|--------------------------------------------------------------------------
| Data
|--------------------------------------------------------------------------
*/
$year = max(2024, min((int)date('Y') + 1, (int)($_GET['year'] ?? date('Y'))));
$all = pf_portfolio($conn, $year);
if (!$viewAll) {
    $all = array_filter($all, fn($it) => $it['lead_user_id'] === $uid);
}

$filters = [
    'q' => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100),
    'type' => in_array($_GET['type'] ?? '', ['Project', 'Program'], true) ? (string)$_GET['type'] : '',
    'health' => array_key_exists((string)($_GET['health'] ?? ''), PF_HEALTH) ? (string)$_GET['health'] : '',
    'lead' => (string)($_GET['lead'] ?? ''),
    'show' => in_array($_GET['show'] ?? '', ['active', 'all', 'followups'], true) ? (string)$_GET['show'] : 'active',
];
$items = array_filter($all, function ($it) use ($filters) {
    if ($filters['show'] === 'followups' && ($it['health'] === 'Closed' || !$it['followups_open'])) return false;
    if ($filters['show'] === 'active' && $it['health'] === 'Closed' && $filters['health'] !== 'Closed') return false;
    if ($filters['type'] !== '' && $it['type'] !== $filters['type']) return false;
    if ($filters['health'] !== '' && $it['health'] !== $filters['health']) return false;
    if ($filters['lead'] === 'none' && $it['lead_user_id']) return false;
    if (ctype_digit($filters['lead']) && $it['lead_user_id'] !== (int)$filters['lead']) return false;
    if ($filters['q'] !== '' && !str_contains(mb_strtolower($it['name'] . ' ' . $it['code'] . ' ' . $it['donor_name'] . ' ' . $it['lead_name']), mb_strtolower($filters['q']))) return false;
    return true;
});

$active = array_filter($all, fn($it) => $it['health'] !== 'Closed');
$stats = [
    'projects' => count(array_filter($active, fn($it) => $it['type'] === 'Project')),
    'programs' => count(array_filter($active, fn($it) => $it['type'] === 'Program')),
    'risk' => count(array_filter($active, fn($it) => $it['health'] === 'At risk')),
    'attention' => count(array_filter($active, fn($it) => $it['health'] === 'Needs attention')),
    'ontrack' => count(array_filter($active, fn($it) => $it['health'] === 'On track')),
    'nolead' => count(array_filter($active, fn($it) => !$it['lead_user_id'])),
    'followups' => array_sum(array_map(fn($it) => $it['followups_open'], $active)),
];

// CSV export of the filtered list.
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="projects-programs-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Type', 'Code', 'Name', 'Donor', 'Lead', 'Status', 'Start', 'End', 'Time used %', 'Workplan year', 'Workplan progress %', 'Activities done', 'Activities total', 'Activities overdue', 'Indicators achieved %', 'Budget', 'Currency', 'Health', 'Open follow-ups', 'Needs follow-up']);
    foreach ($items as $it) {
        $w = $it['workplan'];
        fputcsv($out, [
            $it['type'], $it['code'], $it['name'], $it['donor_name'], $it['lead_name'], $it['status'], $it['start_date'], $it['end_date'], $it['elapsed_pct'],
            $w['workplan_year'] ?? '', $w['progress'] ?? '', $w['activities_done'] ?? '', $w['activities'] ?? '', $w['activities_overdue'] ?? '',
            $it['indicator_pct'], $it['budget'], $it['currency'], $it['health'], $it['followups_open'], implode('; ', array_map(fn($f) => $f[1], $it['flags'])),
        ]);
    }
    fclose($out);
    exit;
}

$myFollowups = pf_followups($conn, null, null, true, $uid);
$staff = hr_staff_users($conn);
$leadOptions = [];
foreach ($all as $it) {
    if ($it['lead_user_id']) {
        $leadOptions[$it['lead_user_id']] = $it['lead_name'];
    }
}
asort($leadOptions);
$returnQs = http_build_query(array_filter($filters, fn($v) => $v !== '' && $v !== 'active') + ($year === (int)date('Y') ? [] : ['year' => $year]));
$today = date('Y-m-d');

$bar = function (?float $pct, string $cls = ''): string {
    if ($pct === null) {
        return '<span class="hr-muted">-</span>';
    }
    $c = $cls ?: ($pct >= 70 ? 'is-high' : ($pct >= 40 ? 'is-mid' : 'is-low'));
    return '<div class="hr-score"><div class="hr-score-bar ' . $c . '"><span style="width:' . max(0, min(100, $pct)) . '%"></span></div><b>' . rtrim(rtrim(number_format($pct, 1), '0'), '.') . '%</b></div>';
};
$money = fn($amount, $cur) => $amount === null || $amount === '' ? '-' : hr_h(($cur ?: '') . ' ' . number_format((float)$amount, 0));

include 'includes/header.php';
?>
<link rel="stylesheet" href="css/hr.css">
<script src="js/hr-ui.js"></script>
<style>
.pf-type { display: inline-block; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-300); }
.pf-flags { margin: 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: 4px; font-size: 13px; }
.pf-flags li::before { content: "\f111"; font-family: "Font Awesome 6 Free"; font-weight: 900; font-size: 8px; margin-right: 6px; }
.pf-flags .high::before { color: var(--red-fg); }
.pf-flags .medium::before { color: var(--amber-fg); }
.pf-detail > td { background: var(--surface-subtle, #f8f9fb); }
.pf-detail-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(280px, 100%), 1fr)); gap: 18px; padding: 6px 2px; }
.pf-detail-grid h4 { font-size: 13px; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-300); margin: 0 0 8px; }
.pf-mini { width: 100%; border-collapse: collapse; font-size: 13px; }
.pf-mini td { padding: 5px 4px; border-bottom: 1px solid var(--border); vertical-align: top; }
.pf-overdue { color: var(--red-fg); font-weight: 700; }
.pf-toggle { white-space: nowrap; }
.pf-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.pf-filters .form-control { width: auto; }
.lv-num { font-variant-numeric: tabular-nums; text-align: right; white-space: nowrap; }
</style>

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-diagram-project" aria-hidden="true"></i> Projects &amp; Programs</h1>
            <p><?= $viewAll ? 'Every project and program in one place: who leads it, how the work is progressing and what needs follow-up.' : 'The projects and programs you lead, and follow-ups assigned to you.' ?></p>
        </div>
        <div class="hero-actions">
            <?php if ($viewAll): ?><a href="management-report" class="btn"><i class="fas fa-file-lines" aria-hidden="true"></i> Monthly report</a><?php endif; ?>
            <a href="portfolio?<?= $e($returnQs . ($returnQs ? '&' : '') . 'export=csv') ?>" class="btn"><i class="fas fa-file-csv" aria-hidden="true"></i> Export CSV</a>
            <a href="milestones" class="btn"><i class="fas fa-flag-checkered" aria-hidden="true"></i> Milestones</a>
            <a href="workplan" class="btn btn-primary"><i class="fas fa-calendar-days" aria-hidden="true"></i> Workplans</a>
        </div>
    </div>

    <?php if ($myFollowups): ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-list-check" aria-hidden="true"></i> Follow-ups assigned to you <span class="badge"><?= count($myFollowups) ?></span></h3></div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-stack hr-table"<?= sd_list('followup') ?>>
                    <thead><tr><th>Follow-up</th><th>Project / program</th><th>Due</th><th>From</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($myFollowups as $f): $ent = $all[pf_key((string)$f['entity_type'], (int)$f['entity_id'])] ?? pf_entity($conn, (string)$f['entity_type'], (int)$f['entity_id']); ?>
                        <tr<?= sd_row('followup', $f) ?>>
                            <td data-label="Follow-up"><strong><?= $e($f['title']) ?></strong></td>
                            <td data-label="Project / program"><?= $e(trim(($ent['code'] ?? '') . ' ' . ($ent['name'] ?? ''))) ?><div class="pf-type"><?= $e($f['entity_type']) ?></div></td>
                            <td data-label="Due" class="<?= $f['due_date'] && $f['due_date'] < $today ? 'pf-overdue' : '' ?>"><?= $f['due_date'] ? $e(date('j M Y', strtotime((string)$f['due_date']))) : '-' ?></td>
                            <td data-label="From"><?= $e($f['created_by_name'] ?: '-') ?></td>
                            <td data-label="Actions">
                                <form method="POST" action="portfolio" class="hr-inline">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="close_followup"><input type="hidden" name="followup_id" value="<?= (int)$f['followup_id'] ?>"><input type="hidden" name="return_qs" value="<?= $e($returnQs) ?>">
                                    <label class="sr-only" for="pfDone<?= (int)$f['followup_id'] ?>">What was done</label>
                                    <input id="pfDone<?= (int)$f['followup_id'] ?>" name="done_note" class="form-control" placeholder="What was done (optional)" maxlength="500" style="max-width:220px">
                                    <button class="btn btn-sm btn-success"><i class="fas fa-check" aria-hidden="true"></i> Done</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="stats-grid reports-stats">
        <div class="stat-card" data-stat-href="portfolio?type=Project"><div class="stat-icon bg-primary"><i class="fas fa-diagram-project" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Active projects</span><span class="stat-value"><?= $stats['projects'] ?></span></div></div>
        <div class="stat-card" data-stat-href="portfolio?type=Program"><div class="stat-icon bg-teal"><i class="fas fa-layer-group" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Active programs</span><span class="stat-value"><?= $stats['programs'] ?></span></div></div>
        <div class="stat-card" data-stat-href="portfolio?health=At+risk"><div class="stat-icon bg-red"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">At risk</span><span class="stat-value"><?= $stats['risk'] ?></span></div></div>
        <div class="stat-card" data-stat-href="portfolio?health=Needs+attention"><div class="stat-icon bg-amber"><i class="fas fa-eye" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Needs attention</span><span class="stat-value"><?= $stats['attention'] ?></span></div></div>
        <div class="stat-card" data-stat-href="portfolio?health=On+track"><div class="stat-icon bg-green"><i class="fas fa-circle-check" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">On track</span><span class="stat-value"><?= $stats['ontrack'] ?></span></div></div>
        <div class="stat-card" data-stat-href="portfolio?show=followups"><div class="stat-icon bg-blue"><i class="fas fa-list-check" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Open follow-ups</span><span class="stat-value"><?= $stats['followups'] ?></span></div></div>
        <?php if ($viewAll): ?><div class="stat-card" data-stat-href="portfolio?lead=none"><div class="stat-icon bg-slate"><i class="fas fa-user-slash" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Without a lead</span><span class="stat-value"><?= $stats['nolead'] ?></span></div></div><?php endif; ?>
    </div>

    <div class="card">
        <div class="card-body">
            <form method="GET" action="portfolio" class="hr-toolbar">
                <div class="pf-filters">
                    <label class="sr-only" for="pfQ">Search</label><input id="pfQ" name="q" class="form-control" placeholder="Search name, code, donor, lead" value="<?= $e($filters['q']) ?>">
                    <label class="sr-only" for="pfType">Type</label>
                    <select id="pfType" name="type" class="form-control"><option value="">Projects and programs</option><option<?= $filters['type'] === 'Project' ? ' selected' : '' ?>>Project</option><option<?= $filters['type'] === 'Program' ? ' selected' : '' ?>>Program</option></select>
                    <label class="sr-only" for="pfHealth">Health</label>
                    <select id="pfHealth" name="health" class="form-control"><option value="">Any health</option><?php foreach (array_keys(PF_HEALTH) as $h): ?><option<?= $filters['health'] === $h ? ' selected' : '' ?>><?= $e($h) ?></option><?php endforeach; ?></select>
                    <?php if ($viewAll): ?>
                    <label class="sr-only" for="pfLead">Lead</label>
                    <select id="pfLead" name="lead" class="form-control"><option value="">Any lead</option><option value="none"<?= $filters['lead'] === 'none' ? ' selected' : '' ?>>No lead yet</option><?php foreach ($leadOptions as $lid => $lname): ?><option value="<?= (int)$lid ?>"<?= $filters['lead'] === (string)$lid ? ' selected' : '' ?>><?= $e($lname) ?></option><?php endforeach; ?></select>
                    <?php endif; ?>
                    <label class="sr-only" for="pfShow">Show</label>
                    <select id="pfShow" name="show" class="form-control"><option value="active">Active only</option><option value="all"<?= $filters['show'] === 'all' ? ' selected' : '' ?>>Include completed</option><option value="followups"<?= $filters['show'] === 'followups' ? ' selected' : '' ?>>With open follow-ups</option></select>
                    <?php if ($year !== (int)date('Y')): ?><input type="hidden" name="year" value="<?= $year ?>"><span class="hr-muted">Against the workplans of <?= $year ?></span><?php endif; ?>
                    <button class="btn btn-secondary">Filter</button>
                    <?php if ($returnQs !== ''): ?><a href="portfolio" class="btn btn-link">Clear</a><?php endif; ?>
                </div>
            </form>

            <?php if (!$items): ?>
                <div class="empty-state"><i class="fas fa-diagram-project" aria-hidden="true"></i><p><?= $all ? 'Nothing matches these filters.' : ($viewAll ? 'No projects or programs have been added yet.' : 'You are not the lead for any project or program yet.') ?></p></div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-stack hr-table">
                    <thead><tr><th>Project / program</th><th>Lead</th><th>Timeline</th><th>Workplan progress</th><th>Indicators</th><th>Budget</th><th>Health</th><th>Follow-up</th></tr></thead>
                    <tbody>
                    <?php foreach ($items as $k => $it):
                        $w = $it['workplan'];
                        $rowId = 'pf-' . str_replace(':', '-', $k);
                        $detailsUrl = $it['type'] === 'Project' ? 'project-details?id=' . (int)$it['id'] : 'program-details?id=' . (int)$it['id'];
                        $nFlags = count($it['flags']) + $it['followups_open']; ?>
                        <tr id="<?= $e($rowId) ?>">
                            <td data-label="Project / program">
                                <span class="pf-type"><?= $e($it['type']) ?><?= $it['code'] ? ' | ' . $e($it['code']) : '' ?></span><br>
                                <a class="hr-name" href="<?= $e($detailsUrl) ?>"><?= $e($it['name']) ?></a>
                                <div class="hr-muted"><?= $e($it['donor_name'] ?: 'No donor') ?> | <?= $e($it['status'] ?: '-') ?></div>
                            </td>
                            <td data-label="Lead"><?= $it['lead_name'] ? $e($it['lead_name']) : '<span class="text-warning">Not assigned</span>' ?></td>
                            <td data-label="Timeline">
                                <div class="hr-muted"><?= $it['start_date'] ? $e(date('M Y', strtotime((string)$it['start_date']))) : '?' ?> - <?= $it['end_date'] ? $e(date('M Y', strtotime((string)$it['end_date']))) : '?' ?></div>
                                <?= $bar($it['elapsed_pct'], 'is-mid') ?>
                                <?php if ($it['days_to_end'] !== null && $it['days_to_end'] >= 0 && $it['health'] !== 'Closed'): ?><div class="hr-muted"><?= (int)$it['days_to_end'] ?> days left</div><?php endif; ?>
                            </td>
                            <td data-label="Workplan progress">
                                <?php if ($w): ?>
                                    <?= $bar((float)$w['progress']) ?>
                                    <div class="hr-muted"><?= (int)$w['workplan_year'] ?>: <?= (int)$w['activities_done'] ?>/<?= (int)$w['activities'] ?> activities done<?php if ((int)$w['activities_overdue']): ?> | <span class="pf-overdue"><?= (int)$w['activities_overdue'] ?> overdue</span><?php endif; ?></div>
                                <?php else: ?><span class="hr-muted">No workplan</span><?php endif; ?>
                            </td>
                            <td data-label="Indicators"><?= $it['indicator_count'] ? $bar($it['indicator_pct']) . '<div class="hr-muted">' . (int)$it['indicator_count'] . ' indicator' . ($it['indicator_count'] === 1 ? '' : 's') . '</div>' : '<span class="hr-muted">None</span>' ?></td>
                            <td data-label="Budget" class="lv-num"><?= $money($it['budget'], (string)$it['currency']) ?></td>
                            <td data-label="Health"><span class="badge <?= PF_HEALTH[$it['health']] ?>"><?= $e($it['health']) ?></span></td>
                            <td data-label="Follow-up">
                                <button type="button" class="btn btn-sm btn-soft pf-toggle" aria-expanded="false" aria-controls="<?= $e($rowId) ?>-d"><i class="fas fa-chevron-down" aria-hidden="true"></i> <?= $nFlags ? $nFlags . ' item' . ($nFlags === 1 ? '' : 's') : 'Details' ?></button>
                            </td>
                        </tr>
                        <tr class="pf-detail" id="<?= $e($rowId) ?>-d" hidden>
                            <td colspan="8">
                                <div class="pf-detail-grid">
                                    <div>
                                        <h4>Needs follow-up</h4>
                                        <?php if ($it['flags']): ?>
                                            <ul class="pf-flags"><?php foreach ($it['flags'] as [$sev, $txt]): ?><li class="<?= $e($sev) ?>"><?= $e($txt) ?></li><?php endforeach; ?></ul>
                                        <?php else: ?><p class="hr-muted"><?= $it['health'] === 'Closed' ? 'Closed.' : 'Nothing flagged.' ?></p><?php endif; ?>
                                        <div class="hr-inline" style="margin-top:12px">
                                            <a class="btn btn-sm btn-secondary" href="<?= $e($detailsUrl) ?>">Open <?= strtolower($it['type']) ?></a>
                                            <?php if ($w): ?><a class="btn btn-sm btn-secondary" href="workplan?workplan_id=<?= (int)$w['id'] ?>">Workplan <?= (int)$w['workplan_year'] ?></a><?php endif; ?>
                                            <a class="btn btn-sm btn-secondary" href="milestones?entity_type=<?= $e($it['type']) ?>&amp;entity=<?= (int)$it['id'] ?>">Milestones</a>
                                        </div>
                                        <?php if ($canManage): ?>
                                            <form method="POST" action="portfolio" class="hr-inline" style="margin-top:12px">
                                                <?= csrf_field() ?><input type="hidden" name="action" value="set_lead"><input type="hidden" name="entity_type" value="<?= $e($it['type']) ?>"><input type="hidden" name="entity_id" value="<?= (int)$it['id'] ?>">
                                                <input type="hidden" name="return_qs" value="<?= $e($returnQs) ?>"><input type="hidden" name="open" value="<?= $e($k) ?>">
                                                <label for="<?= $e($rowId) ?>-lead">Lead</label>
                                                <select id="<?= $e($rowId) ?>-lead" name="lead_user_id" class="form-control" style="max-width:220px"><option value="0">Not assigned</option><?php foreach ($staff as $s): ?><option value="<?= (int)$s['user_id'] ?>"<?= (int)$s['user_id'] === $it['lead_user_id'] ? ' selected' : '' ?>><?= $e($s['full_name']) ?></option><?php endforeach; ?></select>
                                                <button class="btn btn-sm btn-primary">Save lead</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                    <div>
                                        <h4>Activities overdue or due in 30 days</h4>
                                        <?php $acts = $w ? pf_activities($conn, (int)$w['id']) : []; ?>
                                        <?php if (!$acts): ?><p class="hr-muted">None.</p><?php else: ?>
                                            <table class="pf-mini"><tbody>
                                            <?php foreach ($acts as $a): ?>
                                                <tr>
                                                    <td><strong><?= $e($a['title']) ?></strong><div class="hr-muted"><?= $e($a['milestone_name']) ?><?= $a['responsible_person'] ? ' | ' . $e($a['responsible_person']) : '' ?></div></td>
                                                    <td class="<?= (int)$a['is_overdue'] ? 'pf-overdue' : '' ?>" style="white-space:nowrap"><?= $a['end_date'] ? $e(date('j M', strtotime((string)$a['end_date']))) : '-' ?><div class="hr-muted"><?= $e($a['status'] ?: 'Pending') ?> | <?= (int)$a['progress_percentage'] ?>%</div></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody></table>
                                        <?php endif; ?>
                                    </div>
                                    <div>
                                        <h4>Follow-up items</h4>
                                        <?php $fus = pf_followups($conn, $it['type'], (int)$it['id'], false); $openFus = array_filter($fus, fn($f) => $f['status'] === 'Open'); ?>
                                        <?php if (!$openFus): ?><p class="hr-muted">No open items.</p><?php else: ?>
                                            <table class="pf-mini"><tbody>
                                            <?php foreach ($openFus as $f): ?>
                                                <tr>
                                                    <td><strong><?= $e($f['title']) ?></strong><div class="hr-muted"><?= $e($f['owner_name'] ?: 'No owner') ?><?php if ($f['due_date']): ?> | <span class="<?= $f['due_date'] < $today ? 'pf-overdue' : '' ?>">due <?= $e(date('j M', strtotime((string)$f['due_date']))) ?></span><?php endif; ?></div></td>
                                                    <td><form method="POST" action="portfolio"><?= csrf_field() ?><input type="hidden" name="action" value="close_followup"><input type="hidden" name="followup_id" value="<?= (int)$f['followup_id'] ?>"><input type="hidden" name="return_qs" value="<?= $e($returnQs) ?>"><input type="hidden" name="open" value="<?= $e($k) ?>"><button class="btn btn-sm btn-soft" title="Mark done" aria-label="Mark “<?= $e($f['title']) ?>” done"><i class="fas fa-check" aria-hidden="true"></i></button></form></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody></table>
                                        <?php endif; ?>
                                        <?php $doneFus = array_slice(array_filter($fus, fn($f) => $f['status'] !== 'Open'), 0, 3); if ($doneFus): ?>
                                            <p class="hr-muted" style="margin:8px 0 0">Recently done: <?= $e(implode('; ', array_map(fn($f) => $f['title'] . ($f['done_note'] ? ' (' . $f['done_note'] . ')' : ''), $doneFus))) ?></p>
                                        <?php endif; ?>
                                        <form method="POST" action="portfolio" style="margin-top:12px">
                                            <?= csrf_field() ?><input type="hidden" name="action" value="add_followup"><input type="hidden" name="entity_type" value="<?= $e($it['type']) ?>"><input type="hidden" name="entity_id" value="<?= (int)$it['id'] ?>">
                                            <input type="hidden" name="return_qs" value="<?= $e($returnQs) ?>"><input type="hidden" name="open" value="<?= $e($k) ?>">
                                            <label class="sr-only" for="<?= $e($rowId) ?>-fu">New follow-up</label>
                                            <input id="<?= $e($rowId) ?>-fu" name="title" class="form-control" maxlength="255" required placeholder="What needs follow-up?">
                                            <div class="hr-inline" style="margin-top:6px">
                                                <label class="sr-only" for="<?= $e($rowId) ?>-fuo">Owner</label>
                                                <select id="<?= $e($rowId) ?>-fuo" name="owner_user_id" class="form-control" style="max-width:180px"><option value="<?= $it['lead_user_id'] ?: 0 ?>"><?= $it['lead_user_id'] ? 'Lead: ' . $e($it['lead_name']) : 'Owner...' ?></option><?php foreach ($staff as $s): if ((int)$s['user_id'] === $it['lead_user_id']) continue; ?><option value="<?= (int)$s['user_id'] ?>"><?= $e($s['full_name']) ?></option><?php endforeach; ?></select>
                                                <label class="sr-only" for="<?= $e($rowId) ?>-fud">Due date</label>
                                                <input id="<?= $e($rowId) ?>-fud" type="date" name="due_date" class="form-control" style="max-width:160px" min="<?= $today ?>">
                                                <button class="btn btn-sm btn-primary">Add</button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="form-hint">Health: <strong>At risk</strong> = <?= PF_AT_RISK_OVERDUE ?>+ overdue activities, workplan <?= PF_AT_RISK_POINTS ?>+ points behind the calendar, end date passed while still open, or a follow-up past due. <strong>Needs attention</strong> = anything else flagged (no lead, no current workplan, overdue items, ending within <?= PF_ENDING_SOON_DAYS ?> days, indicators behind). Progress comes from the activity progress recorded in workplans, so it is only as current as those updates.</p>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
(function () {
    function toggle(btn, open) {
        var row = document.getElementById(btn.getAttribute('aria-controls'));
        if (!row) return;
        open = open === undefined ? row.hidden : open;
        row.hidden = !open;
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        btn.querySelector('i').className = 'fas ' + (open ? 'fa-chevron-up' : 'fa-chevron-down');
    }
    document.querySelectorAll('.pf-toggle').forEach(function (btn) {
        btn.addEventListener('click', function () { toggle(btn); });
    });
    // Re-open the row that was just changed (#pf-Project-12).
    if (location.hash.indexOf('#pf-') === 0) {
        var btn = document.querySelector('[aria-controls="' + location.hash.slice(1) + '-d"]');
        if (btn) { toggle(btn, true); btn.scrollIntoView({block: 'center'}); }
    }
})();
</script>

<?php include 'includes/footer.php'; ?>
