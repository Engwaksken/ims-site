<?php
declare(strict_types=1);

/*
| KPIs of the people I supervise (HR: any department), KPIs waiting for my
| approval, and for HR which departments report weekly. The Executive
| Director's KPIs are never listed (kpi-privacy.php).
*/

$page_title = 'Team Performance';
ob_start();
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/performance.php';
check_role(IMS_STAFF_ROLES);

$uid = (int)$_SESSION['user_id'];
$e = 'hr_h';
$ready = pm_ensure_schema($conn);
$manage = pm_can_manage();

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $result = ($_POST['action'] ?? '') === 'scope' ? pm_save_weekly_scope($conn, $_POST, $uid) : hr_result(false, 'Unknown action.');
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];
    header('Location: team-performance?view=setup', true, 303);
    exit;
}
if (!$ready) {
    include 'includes/header.php';
    echo '<div class="card"><div class="card-body"><div class="alert alert-warning">Team performance is unavailable right now. Please try again later.</div></div></div>';
    include 'includes/footer.php';
    exit;
}

$view = $manage && ($_GET['view'] ?? '') === 'setup' ? 'setup' : 'team';
$year = max(2020, min((int)date('Y') + 2, (int)($_GET['year'] ?? date('Y'))));
$all = $manage && ($_GET['scope'] ?? '') === 'all';
$department = $all ? (int)($_GET['department'] ?? 0) : 0;
$people = [];
foreach (pm_staff($conn, $department ? ['department' => $department] : []) as $p) {
    $person = (int)$p['user_id'];
    if ($person !== $uid && !kpi_is_private($conn, $person) && ($all || (int)$p['supervisor_id'] === $uid)) {
        $people[$person] = $p + ['kpis' => []];
    }
}
foreach (hr_rows($conn, "SELECT * FROM kpis WHERE fiscal_year = ? AND status <> 'Draft' ORDER BY weight_percentage DESC, kpi_id", 'i', [$year]) as $k) {
    if (isset($people[(int)$k['user_id']])) {
        $people[(int)$k['user_id']]['kpis'][] = $k;
    }
}
// Weighted by KPI; an approved KPI without results counts as 0 once another has started.
$score = static function (array $kpis): ?float {
    $open = array_filter($kpis, fn($k) => in_array($k['status'], ['Approved', 'Completed'], true) && (float)$k['weight_percentage'] > 0);
    $pcts = array_map(fn($k) => pm_kpi_progress($k)['pct'], $open);
    if (!array_filter($pcts, fn($p) => $p !== null)) {
        return null;
    }
    $sum = 0.0;
    foreach ($open as $n => $k) {
        $sum += min(100.0, (float)$pcts[$n]) * (float)$k['weight_percentage'];
    }
    return round($sum / array_sum(array_column($open, 'weight_percentage')), 1);
};

if (($_GET['export'] ?? '') === 'csv') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="team-performance-' . $year . '.csv"');
    $out = fopen('php://output', 'w');
    $safe = static fn(array $r): array => array_map(fn($c) => is_string($c) && preg_match('/^[=+\-@\t\r]/', $c) ? "'" . $c : $c, $r);
    fputcsv($out, ['Staff', 'Department', 'KPI', 'Supports', 'Weight %', 'Target', 'Measured in', 'Result so far', 'Progress %', 'Status']);
    foreach ($people as $p) {
        foreach ($p['kpis'] as $k) {
            $f = pm_kpi_progress($k);
            fputcsv($out, $safe([(string)$p['name'], (string)$p['department_name'], (string)$k['kpi_title'], pm_chain($conn, (int)$k['plan_item_id'])[0]['label'] ?? '', $k['weight_percentage'], $k['target_value'], (string)$k['unit_of_measure'], $f['actual'], $f['pct'], $k['status']]));
        }
    }
    exit;
}

$kpis = array_merge(...array_values(array_map(fn($p) => $p['kpis'], $people)) ?: [[]]);
$isApproved = fn($k) => in_array($k['status'], ['Approved', 'Completed'], true);
$filters = [
    'waiting' => ['KPIs waiting for approval', fn($k) => in_array($k['status'], ['Submitted', 'Under Review'], true)],
    'unlinked' => ['approved KPIs not linked to a plan', fn($k) => $isApproved($k) && !$k['plan_item_id']],
    'approved' => ['approved KPIs', $isApproved],
];
$unlinked = count(array_filter($kpis, $filters['unlinked'][1]));
$toReview = count(array_filter($kpis, $filters['waiting'][1]));
$only = isset($filters[$_GET['kpi'] ?? '']) ? (string)$_GET['kpi'] : '';
$shown = array_map(fn($p) => $only ? array_filter($p['kpis'], $filters[$only][1]) : $p['kpis'], $people);
$scopeNow = $view === 'setup' ? pm_weekly_scope($conn) : [];

include 'includes/header.php';
require_once __DIR__ . '/includes/event-summary.php'; // evs_stat_card()
$link = fn(array $x) => 'team-performance?' . http_build_query(array_filter($x + ['year' => $year, 'scope' => $all ? 'all' : '', 'department' => $department]));
?>
<link rel="stylesheet" href="css/hr.css">
<link rel="stylesheet" href="css/performance.css?v=2">
<div class="page-stack">
    <div class="page-hero"><div><h1><i class="fas fa-users-line" aria-hidden="true"></i> Team Performance</h1><p>KPIs and progress of the people you supervise.</p></div>
        <?php if ($view === 'team'): ?><div class="hero-actions"><a class="btn" href="<?= $e($link(['export' => 'csv'])) ?>"><i class="fas fa-file-csv" aria-hidden="true"></i> Export</a></div><?php endif; ?></div>
    <?php if ($manage): ?><div class="card hr-tabbar"><nav class="tab-nav" aria-label="Team performance"><a class="tab-btn<?= $view === 'team' ? ' active' : '' ?>" href="team-performance"><i class="fas fa-users" aria-hidden="true"></i> Team</a><a class="tab-btn<?= $view === 'setup' ? ' active' : '' ?>" href="team-performance?view=setup"><i class="fas fa-gear" aria-hidden="true"></i> Setup</a></nav></div><?php endif; ?>

<?php if ($view === 'setup'): ?>
    <div class="card"><div class="card-header"><h3><i class="fas fa-calendar-week" aria-hidden="true"></i> Who reports weekly</h3></div><div class="card-body">
        <p>Staff in the departments chosen here get reminders for weekly plans and reports. Everyone can use the page before that.</p>
        <form method="POST" action="team-performance"><?= csrf_field() ?><input type="hidden" name="action" value="scope">
            <label class="hr-check" style="display:flex"><input type="checkbox" name="scope" value="all"<?= $scopeNow === 'all' ? ' checked' : '' ?>> All departments</label>
            <?php foreach (dept_list($conn) as $d): ?><label class="hr-check" style="display:flex"><input type="checkbox" name="departments[]" value="<?= (int)$d['department_id'] ?>"<?= is_array($scopeNow) && in_array((int)$d['department_id'], $scopeNow, true) ? ' checked' : '' ?>> <?= $e($d['department_name']) ?></label><?php endforeach; ?>
            <p style="margin-top:12px"><button class="btn btn-primary">Save</button></p></form></div></div>
<?php else: ?>
    <div class="stats-grid"><?= evs_stat_card('fa-users', 'blue', 'People', count($people), '', '', $link([])) ?><?= evs_stat_card('fa-bullseye', 'primary', 'KPIs', count($kpis), '', '', $link([])) ?><?= evs_stat_card('fa-inbox', 'amber', 'Waiting for approval', $toReview, '', '', $link(['kpi' => 'waiting'])) ?><?= evs_stat_card('fa-link-slash', 'purple', 'Not linked to a plan', $unlinked, '', '', $link(['kpi' => 'unlinked'])) ?></div>
    <div class="card"><div class="card-header"><h3><?= $all ? 'All staff' : 'My direct reports' ?>, <?= $year ?></h3>
        <form method="GET" action="team-performance" class="hr-inline"><select name="year" class="form-control" aria-label="Year" onchange="this.form.submit()"><?php for ($y = (int)date('Y') + 1; $y >= 2024; $y--): ?><option<?= $y === $year ? ' selected' : '' ?>><?= $y ?></option><?php endfor; ?></select>
        <?php if ($manage): ?><select name="scope" class="form-control" aria-label="Whose" onchange="this.form.submit()"><option value="">My direct reports</option><option value="all"<?= $all ? ' selected' : '' ?>>All staff</option></select><?php if ($all): ?><select name="department" class="form-control" aria-label="Department" onchange="this.form.submit()"><option value="0">All departments</option><?php foreach (dept_list($conn) as $d): ?><option value="<?= (int)$d['department_id'] ?>"<?= (int)$d['department_id'] === $department ? ' selected' : '' ?>><?= $e($d['department_name']) ?></option><?php endforeach; ?></select><?php endif; ?><?php endif; ?></form></div>
        <div class="card-body"><?= $only ? pm_showing($filters[$only][0], array_sum(array_map('count', $shown)), $link([])) : '' ?><?php if (!$people): ?><div class="empty-state"><i class="fas fa-users" aria-hidden="true"></i><p>Nobody has you as supervisor yet. HR assigns supervisors under Monthly Reports, Supervisors.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Staff</th><th>KPI</th><th>Supports</th><th>Weight</th><th>Progress</th><th>Status</th><th>Actions</th></tr></thead><tbody>
        <?php foreach ($people as $person => $p): if ($only && !$shown[$person]) { continue; } $total = $score($p['kpis']); ?>
            <tr><td data-label="Staff"><div><strong><?= $e($p['name']) ?></strong><div class="hr-muted"><?= $e($p['department_name'] ?: 'No department') ?></div></div></td><td data-label="KPI"><strong><?= count($p['kpis']) ?: 'No' ?> <?= count($p['kpis']) === 1 ? 'KPI' : 'KPIs' ?></strong></td><td data-label="Supports">-</td><td data-label="Weight"><?= $e(pm_num(array_sum(array_map(fn($k) => $k['status'] === 'Rejected' ? 0 : (float)$k['weight_percentage'], $p['kpis'])))) ?>%</td><td data-label="Progress" class="pm-progress"><div><?= pm_meter($total) ?></div></td><td data-label="Status">-</td><td data-label="Actions"></td></tr>
            <?php foreach ($shown[$person] as $k): $chain = pm_chain($conn, (int)$k['plan_item_id']); ?><tr>
                <td data-label="Staff"><span class="sr-only"><?= $e($p['name']) ?></span></td><td data-label="KPI"><?= $e($k['kpi_title']) ?></td><td data-label="Supports"><?= $chain ? $e($chain[0]['label']) : '<span class="cell-muted">Not linked</span>' ?></td><td data-label="Weight"><?= $e(pm_num($k['weight_percentage'])) ?>%</td>
                <td data-label="Progress" class="pm-progress"><div><?= pm_meter(pm_kpi_progress($k)['pct']) ?></div></td><td data-label="Status"><span class="badge <?= ['Approved' => 'badge-success', 'Completed' => 'badge-success', 'Rejected' => 'badge-danger'][$k['status']] ?? 'badge-warning' ?>"><?= $e($k['status']) ?></span></td>
                <td data-label="Actions"><a class="btn btn-sm" href="<?= in_array($k['status'], ['Submitted', 'Under Review'], true) ? 'view-kpi' : 'kpi-milestones' ?>?id=<?= (int)$k['kpi_id'] ?>"><?= in_array($k['status'], ['Submitted', 'Under Review'], true) ? 'Review' : 'Open' ?></a></td></tr><?php endforeach; ?>
        <?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>
<?php endif; ?>
</div>
<?php include 'includes/footer.php'; ?>
