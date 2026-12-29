<?php
declare(strict_types=1);

/*
| Quarterly appraisals (includes/quarter-appraisals.php).
| view=mine   my appraisal in each round; &round=N opens the form
| view=team   the people I supervise
| view=rounds HR: open and close rounds, and where everybody is
*/

$page_title = 'Quarterly Appraisals';
ob_start();
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/quarter-appraisals.php';
check_role(IMS_STAFF_ROLES);

$uid = (int)$_SESSION['user_id'];
$e = 'hr_h';
if (!qa_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="card"><div class="card-body"><div class="alert alert-warning">Quarterly appraisals are unavailable right now. Please try again later.</div></div></div>';
    include 'includes/footer.php';
    exit;
}
$manage = pm_can_manage();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $id = (int)($_POST['round_id'] ?? 0);
    $back = 'quarterly-appraisals?view=rounds' . ($id ? '&round=' . $id : '');
    switch ((string)($_POST['action'] ?? '')) {
        case 'open':
            $result = qa_open_round($conn, $_POST, $uid);
            break;
        case 'close':
        case 'reopen':
            $result = qa_set_round($conn, $id, $_POST['action'] === 'reopen', $_POST['due_date'] ?? '', $uid);
            break;
        case 'start':
            $round = qa_round($conn, $id);
            $result = $round ? qa_start($conn, $uid, $round) : hr_result(false, 'Round not found.');
            $back = 'quarterly-appraisals' . ($result['ok'] ? '?round=' . $id : '');
            break;
        case 'save':
        case 'send':
            $result = qa_save($conn, $_POST, $uid, $_POST['action'] === 'send');
            $back = !empty($result['sent']) ? 'view-appraisal?id=' . (int)$result['sent'] : 'quarterly-appraisals?round=' . $id;
            break;
        default:
            $result = hr_result(false, 'Unknown action.');
            $back = 'quarterly-appraisals';
    }
    if ($result['message'] !== '') {
        $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];
    }
    header('Location: ' . $back, true, 303);
    exit;
}

$team = mr_reports_of($conn, $uid);
$views = ['mine' => ['My appraisals', 'fa-user']] + ($team ? ['team' => ['My team', 'fa-users']] : []) + ($manage ? ['rounds' => ['Rounds', 'fa-gear']] : []);
$view = isset($views[$_GET['view'] ?? '']) ? (string)$_GET['view'] : 'mine';
$rounds = qa_rounds($conn);
$round = array_values(array_filter($rounds, fn($r) => (int)$r['round_id'] === (int)($_GET['round'] ?? 0)))[0] ?? null;
$mine = $kras = null;
if ($view === 'mine' && $round) {
    $mine = qa_of($conn, $uid, (int)$round['round_id']);
    if (!$mine) {
        $round = null;
    } elseif ($mine['status'] !== 'draft') {
        header('Location: view-appraisal?id=' . (int)$mine['appraisal_id']);
        exit;
    } else {
        if ($round['status'] === 'Open') {
            $fresh = qa_start($conn, $uid, $round); // show the results as they are today
            if (!$fresh['ok']) {
                $_SESSION['notification'] = ['message' => $fresh['message'], 'type' => 'warning'];
            }
            $mine = qa_of($conn, $uid, (int)$round['round_id']);
        }
        $kras = qa_lines($conn, (int)$mine['appraisal_id']);
    }
}
if ($view !== 'mine') {
    $round ??= $rounds[0] ?? null;
}
$people = $view !== 'mine' && $round ? qa_progress($conn, $round, $view === 'team' ? $uid : 0) : [];
if ($people && ($_GET['export'] ?? '') === 'csv') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="appraisals-' . (int)$round['year'] . '-q' . (int)$round['quarter'] . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Staff', 'Department', 'State', 'Agreed score out of 5']);
    foreach ($people as $p) {
        fputcsv($out, array_map(fn($c) => preg_match('/^[=+\-@\t\r]/', (string)$c) ? "'" . $c : (string)$c, [$p['name'], $p['department'], $p['state'], $p['score']]));
    }
    exit;
}
$states = array_count_values(array_column($people, 'state'));
$only = isset($_GET['state']) && isset($states[$_GET['state']]) ? (string)$_GET['state'] : '';
if ($only !== '') {
    $people = array_filter($people, fn($p) => $p['state'] === $only);
}
$tone = ['Reviewed' => 'badge-success', 'With supervisor' => 'badge-warning', 'Being written' => 'badge-info', 'Not started' => 'badge-danger', 'No approved KPIs' => 'badge-secondary'];

include 'includes/header.php';
require_once __DIR__ . '/includes/event-summary.php'; // evs_stat_card()
?>
<link rel="stylesheet" href="css/hr.css">
<link rel="stylesheet" href="css/performance.css?v=2">
<div class="page-stack" data-tab-group="appraisals-<?= $view ?>" data-tab-open="Progress">
    <div class="page-hero"><div><h1><i class="fas fa-clipboard-check" aria-hidden="true"></i> Quarterly Appraisals</h1><p>Built from your approved KPIs and the results in your weekly reports.</p></div>
        <?php if ($people): ?><div class="hero-actions"><a class="btn" href="quarterly-appraisals?view=<?= $view ?>&round=<?= (int)$round['round_id'] ?>&export=csv"><i class="fas fa-file-csv" aria-hidden="true"></i> Export</a></div><?php endif; ?></div>
    <?php if (count($views) > 1): ?><div class="card hr-tabbar"><nav class="tab-nav" aria-label="Appraisals"><?php foreach ($views as $k => [$label, $icon]): ?><a class="tab-btn<?= $k === $view ? ' active' : '' ?>" href="quarterly-appraisals?view=<?= $k ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $label ?></a><?php endforeach; ?></nav></div><?php endif; ?>

<?php if ($kras !== null): $open = $round['status'] === 'Open';
    // Open at the first part that still needs a rating.
    $todo = array_values(array_filter($kras, fn($k) => in_array(null, array_column($k['kpis'], 'emp_rating'), true)))[0]['title'] ?? ''; ?>
    <form method="POST" action="quarterly-appraisals"><?= csrf_field() ?><input type="hidden" name="round_id" value="<?= (int)$round['round_id'] ?>">
    <div class="card"><div class="card-header"><h3><?= $e(qa_label($round)) ?></h3><span class="hr-muted"><?= $open ? 'Due ' . $e(pm_date($round['due_date'])) : 'Closed' ?></span></div><div class="card-body">
        <?php if ($mine['mgr_overall_comment']): ?><div class="alert alert-warning"><strong><?= $e($mine['supervisor_name']) ?> asked for changes:</strong> <?= nl2br($e($mine['mgr_overall_comment'])) ?></div><?php endif; ?>
        <p>Rate your own work on each KPI from 1 (lowest) to 5 (highest). Targets and results come from your KPIs, so there is nothing to retype.</p>
        <div data-tab-group="appraisal-<?= (int)$mine['appraisal_id'] ?>"<?= $todo !== '' ? ' data-tab-open="' . $e($todo) . '"' : '' ?>>
        <?php foreach ($kras as $kra): $first = (int)$kra['kpis'][array_key_first($kra['kpis'])]['source_kpi_id']; ?>
        <section class="pm-act" data-tab-name="<?= $e($kra['title']) ?>"><div class="pm-act-head"><h4><?= $e($kra['title']) ?></h4><span class="hr-muted">Weight <?= $e(pm_num($kra['weight'])) ?>%</span></div>
            <div class="table-responsive"><table class="table table-stack"><thead><tr><th>KPI</th><th>Weight</th><th>Target</th><th>Result</th><th>Achieved</th><th>My rating</th></tr></thead><tbody>
            <?php foreach ($kra['kpis'] as $k): ?><tr><td data-label="KPI"><?= $e($k['title']) ?></td><td data-label="Weight"><?= $e(pm_num($k['weight'])) ?>%</td><td data-label="Target"><?= $e($k['target_value'] === null ? '-' : pm_num($k['target_value']) . ' ' . $k['unit']) ?></td><td data-label="Result"><?= $e($k['actual_value'] === null ? 'No results' : pm_num($k['actual_value'])) ?></td><td data-label="Achieved"><?= $k['result_pct'] === null ? '-' : $e(pm_num($k['result_pct'])) . '%' ?></td>
                <td data-label="My rating"><select name="rating[<?= (int)$k['source_kpi_id'] ?>]" class="form-control" aria-label="My rating for <?= $e($k['title']) ?>"<?= $open ? '' : ' disabled' ?>><option value="">Choose</option><?php for ($r = 1; $r <= 5; $r++): ?><option<?= (int)$k['emp_rating'] === $r ? ' selected' : '' ?>><?= $r ?></option><?php endfor; ?></select></td></tr><?php endforeach; ?>
            </tbody></table></div>
            <div class="form-group"><label for="c<?= $first ?>">My comments</label><textarea id="c<?= $first ?>" name="comment[<?= $first ?>]" class="form-control" rows="2" maxlength="5000"<?= $open ? '' : ' disabled' ?>><?= $e($kra['emp_comments']) ?></textarea></div></section>
        <?php endforeach; ?></div>
        <?php if ($open): ?><p class="hr-muted">Goes to <?= $e($mine['supervisor_name']) ?>.</p><div class="actions"><button class="btn" name="action" value="save"><i class="fas fa-save" aria-hidden="true"></i> Save</button><button class="btn btn-primary" name="action" value="send"><i class="fas fa-paper-plane" aria-hidden="true"></i> Send to supervisor</button></div><?php endif; ?>
    </div></div></form>

<?php elseif ($view === 'mine'): ?>
    <div class="card"><div class="card-body"><?php if (!$rounds): ?><div class="empty-state"><i class="fas fa-clipboard-check" aria-hidden="true"></i><p>No appraisal round has been opened yet. HR opens one after each quarter.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Quarter</th><th>Due</th><th>State</th><th>Agreed score</th><th>Actions</th></tr></thead><tbody>
        <?php foreach ($rounds as $r): $a = qa_of($conn, $uid, (int)$r['round_id']); $open = $r['status'] === 'Open'; $state = !$a ? 'Not started' : ($a['status'] === 'draft' ? 'Being written' : (in_array($a['status'], QA_DONE, true) ? 'Reviewed' : 'With supervisor')); ?><tr>
            <td data-label="Quarter"><strong><?= $e(qa_label($r)) ?></strong></td><td data-label="Due"><?= $open ? $e(pm_date($r['due_date'])) : 'Closed' ?></td><td data-label="State"><span class="badge <?= $tone[$state] ?>"><?= $state ?></span></td><td data-label="Agreed score"><?= $state === 'Reviewed' && $a['overall_score'] !== null ? $e(pm_num($a['overall_score'])) . ' of 5' : '-' ?></td>
            <td data-label="Actions"><?php if ($a && $a['status'] !== 'draft'): ?><a class="btn btn-sm" href="view-appraisal?id=<?= (int)$a['appraisal_id'] ?>">Open</a><?php elseif ($a): ?><a class="btn btn-sm btn-primary" href="quarterly-appraisals?round=<?= (int)$r['round_id'] ?>"><?= $open ? 'Continue' : 'Open' ?></a><?php elseif ($open): ?><form method="POST" action="quarterly-appraisals"><?= csrf_field() ?><input type="hidden" name="action" value="start"><input type="hidden" name="round_id" value="<?= (int)$r['round_id'] ?>"><button class="btn btn-sm btn-primary">Start</button></form><?php else: ?>-<?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>

<?php else: ?>
    <?php if (!$round): ?><div class="card" data-tab-name="Progress"><div class="card-body"><div class="empty-state"><i class="fas fa-clipboard-check" aria-hidden="true"></i><p>No round has been opened yet.</p></div></div></div><?php else: ?>
    <div class="stats-grid"><?php foreach (['Not started' => ['fa-hourglass-start', 'red'], 'Being written' => ['fa-pen', 'blue'], 'With supervisor' => ['fa-user-check', 'amber'], 'Reviewed' => ['fa-check', 'green']] as $s => [$icon, $color]): ?><?= evs_stat_card($icon, $color, $s, $states[$s] ?? 0, '', '', "quarterly-appraisals?view=$view&round=" . (int)$round['round_id'] . '&state=' . rawurlencode($s)) ?><?php endforeach; ?></div>
    <div class="card" data-tab-name="Progress"><div class="card-header"><h3><?= $e(qa_label($round)) ?>, <?= $round['status'] === 'Open' ? 'due ' . $e(pm_date($round['due_date'])) : 'closed' ?></h3>
        <div class="hr-inline"><form method="GET" action="quarterly-appraisals"><input type="hidden" name="view" value="<?= $view ?>"><select name="round" class="form-control" aria-label="Round" onchange="this.form.submit()"><?php foreach ($rounds as $r): ?><option value="<?= (int)$r['round_id'] ?>"<?= $r['round_id'] === $round['round_id'] ? ' selected' : '' ?>><?= $e(qa_label($r)) ?></option><?php endforeach; ?></select></form>
        <?php if ($view === 'rounds'): ?><form method="POST" action="quarterly-appraisals" class="hr-inline"><?= csrf_field() ?><input type="hidden" name="round_id" value="<?= (int)$round['round_id'] ?>"><?php if ($round['status'] === 'Open'): ?><button class="btn btn-sm" name="action" value="close">Close round</button><?php else: ?><input type="date" name="due_date" class="form-control" aria-label="New deadline" min="<?= date('Y-m-d') ?>" required><button class="btn btn-sm" name="action" value="reopen">Open again</button><?php endif; ?></form><?php endif; ?></div></div>
        <div class="card-body"><?= $only !== '' ? pm_showing(lcfirst($only), count($people), "quarterly-appraisals?view=$view&round=" . (int)$round['round_id']) : '' ?><?php if (!$people): ?><div class="empty-state"><i class="fas fa-users" aria-hidden="true"></i><p>Nobody to show.</p></div><?php else: ?><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Staff</th><th>Department</th><th>State</th><th>Agreed score</th><th>Actions</th></tr></thead><tbody>
        <?php foreach ($people as $p): ?><tr><td data-label="Staff"><strong><?= $e($p['name']) ?></strong></td><td data-label="Department"><?= $e($p['department'] ?: '-') ?></td><td data-label="State"><span class="badge <?= $tone[$p['state']] ?>"><?= $e($p['state']) ?></span></td><td data-label="Agreed score"><?= $p['score'] === null ? '-' : $e(pm_num($p['score'])) . ' of 5' ?></td>
            <td data-label="Actions"><?php if (in_array($p['state'], ['With supervisor', 'Reviewed'], true)): ?><a class="btn btn-sm" href="view-appraisal?id=<?= $p['appraisal_id'] ?>"><?= $p['state'] === 'With supervisor' && $p['supervisor_id'] === $uid ? 'Review' : 'Open' ?></a><?php else: ?>-<?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>
    <?php endif; ?>
    <?php if ($view === 'rounds'): $q = (int)ceil((int)date('n') / 3); ?>
    <div class="card" data-tab-name="Open a round"><div class="card-header"><h3><i class="fas fa-plus" aria-hidden="true"></i> Open a round</h3></div><div class="card-body">
        <form method="POST" action="quarterly-appraisals" class="pm-start"><?= csrf_field() ?><input type="hidden" name="action" value="open">
            <div class="form-group"><label for="oQ">Quarter</label><select id="oQ" name="quarter" class="form-control"><?php for ($n = 1; $n <= 4; $n++): ?><option<?= $n === $q ? ' selected' : '' ?>><?= $n ?></option><?php endfor; ?></select></div>
            <div class="form-group"><label for="oY">Year</label><select id="oY" name="year" class="form-control"><?php for ($y = max(2026, (int)date('Y')); $y >= 2026 && $y >= (int)date('Y') - 1; $y--): ?><option><?= $y ?></option><?php endfor; ?></select></div>
            <div class="form-group"><label for="oD">Due</label><input type="date" id="oD" name="due_date" class="form-control" min="<?= date('Y-m-d') ?>" required></div><button class="btn btn-primary">Open round</button></form></div></div>
    <?php endif; ?>
<?php endif; ?>
</div>
<?php include 'includes/page-tabs.php'; ?>
<?php include 'includes/footer.php'; ?>
