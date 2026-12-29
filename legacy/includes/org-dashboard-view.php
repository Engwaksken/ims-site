<?php
declare(strict_types=1);

/*
| Both dashboards (executive-dashboard.php and board-dashboard.php set
| $executive and $title, and check who may open them).
*/

require_once __DIR__ . '/org-dashboards.php';
$e = 'hr_h';
$self = $executive ? 'executive-dashboard' : 'board-dashboard';
if (!od_ensure_schema($conn)) {
    include __DIR__ . '/header.php';
    echo '<div class="card"><div class="card-body"><div class="alert alert-warning">The dashboard is unavailable right now. Please try again later.</div></div></div>';
    include __DIR__ . '/footer.php';
    exit;
}
$year = max(2024, min((int)date('Y') + 1, (int)($_GET['year'] ?? date('Y'))));
$f = od_figures($conn, $year, $executive);
if (in_array($_GET['export'] ?? '', ['pdf', 'csv'], true)) {
    od_export($f, $title, (string)$_GET['export']);
}
$x = $f['executive'] ?? null;
$to = od_links($f);
// A figure in a table: a link when it opens another page.
$fig = fn(string $key, $text) => str_starts_with($to[$key] ?? '#', '#') || $to[$key] === '' ? hr_h((string)$text) : '<a href="' . hr_h($to[$key]) . '">' . hr_h((string)$text) . '</a>';
$pct = fn($p) => $p === null ? '-' : pm_num($p) . '%';

include __DIR__ . '/header.php';
require_once __DIR__ . '/event-summary.php'; // evs_stat_card()
?>
<link rel="stylesheet" href="css/hr.css">
<link rel="stylesheet" href="css/performance.css?v=2">
<div class="page-stack" data-tab-group="<?= $self ?>">
    <div class="page-hero"><div><h1><i class="fas fa-gauge-high" aria-hidden="true"></i> <?= $e($title) ?></h1><p>Progress, money and risks of the organization in <?= $year ?>.</p></div>
        <div class="hero-actions"><form method="GET" action="<?= $self ?>"><select name="year" class="form-control" aria-label="Year" onchange="this.form.submit()"><?php for ($y = (int)date('Y') + 1; $y >= 2024; $y--): ?><option<?= $y === $year ? ' selected' : '' ?>><?= $y ?></option><?php endfor; ?></select></form><a class="btn" href="<?= $self ?>?year=<?= $year ?>&export=csv"><i class="fas fa-file-csv" aria-hidden="true"></i> CSV</a><a class="btn" href="<?= $self ?>?year=<?= $year ?>&export=pdf"><i class="fas fa-file-pdf" aria-hidden="true"></i> PDF</a></div></div>

    <div class="stats-grid"><?= evs_stat_card('fa-compass', 'primary', 'Strategic plan', $pct($f['strategic_pct']), '', '', $to['strategic']) ?><?= evs_stat_card('fa-building', 'blue', 'Work plan', $pct($f['work_pct']), '', '', $to['work']) ?><?= evs_stat_card('fa-clock', 'red', 'Deliverables overdue', $f['work']['overdue'], '', '', $to['work.overdue']) ?><?= evs_stat_card('fa-list-check', 'amber', 'Actions overdue', $f['actions']['overdue'], '', '', $to['actions.overdue']) ?>
    <?php if ($x): ?><?= evs_stat_card('fa-calendar-week', 'green', 'Weekly reports sent', $x['weekly']['sent'] . ' of ' . $x['weekly']['expected'], '', '', $to['weekly']) ?><?= evs_stat_card('fa-inbox', 'purple', 'KPIs waiting', $x['kpis']['waiting'], '', '', $to['kpi.waiting']) ?><?php endif; ?></div>

    <?php $summary = od_summary($f); ?>
    <div data-tab-name="Summary" id="odSummary" class="od-summary">
        <div class="card"><div class="card-header"><h3><i class="fas fa-align-left" aria-hidden="true"></i> Summary of <?= $year ?></h3><div class="hr-inline"><button type="button" class="btn btn-sm" id="odCopy"><i class="fas fa-copy" aria-hidden="true"></i> Copy</button><button type="button" class="btn btn-sm" id="odPresent"><i class="fas fa-expand" aria-hidden="true"></i> <span>Present</span></button></div></div><div class="card-body od-words" id="odWords">
            <div><h4>Where we are</h4><ul><?php foreach ($summary['now'] as $line): ?><li><?= $e($line) ?></li><?php endforeach; ?></ul></div>
            <div><h4>Needs attention</h4><?php if ($summary['attention']): ?><ul><?php foreach ($summary['attention'] as $line): ?><li><?= $e($line) ?></li><?php endforeach; ?></ul><?php else: ?><p>Nothing right now.</p><?php endif; ?></div></div></div>
        <div class="od-charts"><?php $charts = od_charts($f); foreach ($charts as [$name, $chart]): if ($chart === '') { continue; } ?><div class="card"><div class="card-header"><h3><?= $e($name) ?></h3></div><div class="card-body"><?= $chart ?></div></div><?php endforeach; ?></div>
        <?= od_no_charts($charts) ?>
    </div>

    <div class="card" data-tab-name="Progress"><div class="card-header"><h3 id="od-goals"><i class="fas fa-compass" aria-hidden="true"></i> Strategic goals</h3></div>
        <div class="card-body"><?php if (!$f['goals']): ?><div class="empty-state"><i class="fas fa-compass" aria-hidden="true"></i><p>No approved strategic plan covers <?= $year ?>.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Goal or objective</th><th>Progress <?= $year ?></th></tr></thead><tbody><?php foreach ($f['goals'] as $g): ?><tr><td data-label="<?= $g['kind'] ?>" class="<?= $g['kind'] === 'Objective' ? 'pm-depth-1' : '' ?>"><?= $g['kind'] === 'Goal' ? '<strong>' . $e($g['label']) . '</strong>' : $e($g['label']) ?></td><td data-label="Progress" class="pm-progress"><div><?= pm_meter($g['pct']) ?></div></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>

    <?php if ($x): ?>
    <div class="card" data-tab-name="Progress"><div class="card-header"><h3><i class="fas fa-people-group" aria-hidden="true"></i> Departments</h3><a class="btn btn-sm" href="plans?view=departmental&year=<?= $year ?>">Work plans</a></div><div class="card-body"><?php if (!$x['departments']): ?><div class="empty-state"><i class="fas fa-people-group" aria-hidden="true"></i><p>No departmental work plans for <?= $year ?> yet.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Work plan</th><th>Deliverables</th><th>Progress</th><th>Overdue</th><th>Status</th></tr></thead><tbody><?php foreach ($x['departments'] as $d): ?><tr><td data-label="Work plan"><a href="plans?plan=<?= $d['plan'] ?>"><strong><?= $e($d['name']) ?></strong></a></td><td data-label="Deliverables"><?= $d['lines'] ?></td><td data-label="Progress" class="pm-progress"><div><?= pm_meter($d['pct']) ?></div></td><td data-label="Overdue"><?php if ($d['overdue']): ?><a href="plans?plan=<?= $d['plan'] ?>&show=overdue"><?= $d['overdue'] ?></a><?php else: ?>0<?php endif; ?></td><td data-label="Status"><?= pm_badge($d['status']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>

    <div class="card" data-tab-name="Needs attention"><div class="card-header"><h3><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> Needs attention</h3><a class="btn btn-sm" href="action-tracker?show=overdue">Action tracker</a></div><div class="card-body"><?php if (!$x['overdue'] && !$x['actions']): ?><div class="empty-state"><i class="fas fa-check" aria-hidden="true"></i><p>Nothing is overdue.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>What</th><th>Type</th><th>Owner</th><th>Was due</th></tr></thead><tbody>
        <?php foreach ($x['actions'] as $a): ?><tr><td data-label="What"><a href="action-tracker?id=<?= (int)$a['action_id'] ?>"><?= $e($a['title']) ?></a></td><td data-label="Type">Action</td><td data-label="Owner"><?= $e($a['owner_name']) ?></td><td data-label="Was due"><?= $e(pm_date($a['due_date'])) ?></td></tr><?php endforeach; ?>
        <?php foreach ($x['overdue'] as $o): ?><tr><td data-label="What"><a href="plans?plan=<?= $o['plan'] ?>#item-<?= $o['id'] ?>"><?= $e($o['label']) ?></a></td><td data-label="Type">Deliverable</td><td data-label="Owner">-</td><td data-label="Was due"><?= $e(pm_date($o['due'])) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>

    <div class="card" data-tab-name="Staff"><div class="card-header"><h3 id="od-staff"><i class="fas fa-users" aria-hidden="true"></i> Staff performance</h3></div><div class="card-body"><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Measure</th><th>Figure</th></tr></thead><tbody>
        <tr><td data-label="Measure">Approved KPIs</td><td data-label="Figure"><?= $fig('kpi.approved', $x['kpis']['approved']) ?></td></tr><tr><td data-label="Measure">Approved KPIs not linked to a plan</td><td data-label="Figure"><?= $fig('kpi.unlinked', $x['kpis']['unlinked']) ?></td></tr>
        <tr><td data-label="Measure">Weekly reports for <?= $e($x['weekly']['week']) ?></td><td data-label="Figure"><?= $x['weekly']['expected'] ? $fig('weekly', $x['weekly']['sent'] . ' of ' . $x['weekly']['expected'] . ' sent') : 'Not started' ?></td></tr>
        <?php foreach ($x['appraisals']['states'] ?? [] as $state => $n): ?><tr><td data-label="Measure">Appraisals for <?= $e($x['appraisals']['label'] . ': ' . lcfirst($state)) ?></td><td data-label="Figure"><?= $fig("appraisal.$state", $n) ?></td></tr><?php endforeach; ?></tbody></table></div></div></div>
    <?php endif; ?>

    <div class="card" data-tab-name="Money"><div class="card-header"><h3 id="od-finance"><i class="fas fa-coins" aria-hidden="true"></i> Finance</h3><?php if ($x): ?><a class="btn btn-sm" href="organization-figures?tab=finance">Monthly figures</a><?php endif; ?></div><div class="card-body">
        <div class="stats-grid"><?= evs_stat_card('fa-arrow-down', 'green', 'Income', od_money($f['finance']['income']), '', '', $x ? $to['finance'] : '') ?><?= evs_stat_card('fa-arrow-up', 'amber', 'Spending', od_money($f['finance']['spending']), '', '', $x ? $to['finance'] : '') ?><?= evs_stat_card('fa-vault', 'blue', 'Reserves', od_money($f['finance']['reserves']), '', '', $x ? $to['finance'] : '') ?><?= evs_stat_card('fa-hourglass-half', 'purple', 'Months covered', $f['finance']['cover'] === null ? '-' : pm_num($f['finance']['cover']), '', '', $x ? $to['finance'] : '') ?></div>
        <p class="hr-muted"><?= $f['finance']['latest'] ? 'From ' . $f['finance']['months'] . ($f['finance']['months'] === 1 ? ' month' : ' months') . ' entered, up to ' . $e(date('F Y', (int)strtotime($f['finance']['latest'] . '-01'))) . '.' : 'No monthly figures entered for ' . $year . ' yet.' ?></p>
        <?php if ($f['finance']['by_month']): ?><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Month</th><th>Income</th><th>Spending</th></tr></thead><tbody><?php foreach ($f['finance']['by_month'] as $r): ?><tr><td data-label="Month"><?= $e(date('F Y', (int)strtotime($r['period'] . '-01'))) ?></td><td data-label="Income"><?= $e(od_money($r['income'])) ?></td><td data-label="Spending"><?= $e(od_money($r['spending'])) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
        <?php if ($f['budget']): ?><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Budget lines</th><th>Budget</th><th>Spent</th><th>Remaining after commitments</th></tr></thead><tbody><?php foreach ($f['budget'] as $currency => $b): ?><tr><td data-label="Budget lines">In <?= $e($currency) ?></td><td data-label="Budget"><?= $e(od_money($b['budget'], $currency)) ?></td><td data-label="Spent"><?= $e(od_money($b['spent'], $currency)) ?></td><td data-label="Remaining after commitments"><?= $e(od_money($b['remaining'], $currency)) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>

    <div class="card" data-tab-name="Money"><div class="card-header"><h3 id="od-funding"><i class="fas fa-hand-holding-dollar" aria-hidden="true"></i> Fundraising</h3><?php if ($x): ?><a class="btn btn-sm" href="organization-figures?tab=funding">Pipeline</a><?php endif; ?></div><div class="card-body"><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Stage</th><th>Number</th><th>Amount in UGX</th></tr></thead><tbody><?php foreach ($f['funding'] as $stage => $s): ?><tr><td data-label="Stage"><?= $stage . (in_array($stage, ['Won', 'Lost'], true) ? ' in ' . $year : '') ?></td><td data-label="Number"><?= $fig("funding.$stage", $s['count']) ?></td><td data-label="Amount in UGX"><?= $e($s['amount'] === null ? 'No exchange rate' : number_format($s['amount'])) ?></td></tr><?php endforeach; ?></tbody></table></div></div></div>

    <div class="card" data-tab-name="Risks"><div class="card-header"><h3 id="od-risks"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> Risks</h3><?php if ($x): ?><a class="btn btn-sm" href="organization-figures?tab=risks">Risk register</a><?php endif; ?></div><div class="card-body"><?php if (!$f['risks']): ?><div class="empty-state"><i class="fas fa-shield" aria-hidden="true"></i><p>No open risks recorded.</p></div><?php else: ?><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Risk</th><th>Area</th><th>Level</th><th>What we do about it</th></tr></thead><tbody><?php foreach ($f['risks'] as $r): ?><tr><td data-label="Risk"><strong><?= $e($r['title']) ?></strong></td><td data-label="Area"><?= $e($r['area']) ?></td><td data-label="Level"><span class="badge <?= ['High' => 'badge-danger', 'Medium' => 'badge-warning', 'Low' => 'badge-success'][$r['level']] ?>"><?= $r['level'] ?></span></td><td data-label="What we do about it"><?= nl2br($e($r['mitigation'] ?: '-')) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>

    <div class="card" data-tab-name="Projects and actions"><div class="card-header"><h3 id="od-projects"><i class="fas fa-diagram-project" aria-hidden="true"></i> Projects, programs and actions</h3><?php if ($x): ?><a class="btn btn-sm" href="portfolio">Projects</a><?php endif; ?></div><div class="card-body"><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Measure</th><th>Figure</th></tr></thead><tbody><?php foreach ($f['projects'] as $h => $n): ?><tr><td data-label="Measure">Projects and programs: <?= mb_strtolower($h) ?></td><td data-label="Figure"><?= $fig("project.$h", $n) ?></td></tr><?php endforeach; ?>
        <tr><td data-label="Measure">Management actions open</td><td data-label="Figure"><?= $fig('actions.open', $f['actions']['open']) ?></td></tr><tr><td data-label="Measure">Management actions done in <?= $year ?></td><td data-label="Figure"><?= $fig('actions.done', $f['actions']['done']) ?><?= $f['actions']['done'] ? ', ' . $f['actions']['on_time'] . ' by the first deadline' : '' ?></td></tr></tbody></table></div></div></div>
</div>
<script src="js/od-summary.js?v=2"></script>
<?php include __DIR__ . '/page-tabs.php'; ?>
<?php include __DIR__ . '/footer.php'; ?>
