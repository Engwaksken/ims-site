<?php
declare(strict_types=1);

/*
| One KPI in the chain: what it supports, its months, its approved results,
| and (for its owner) requests to change it. See includes/performance.php.
*/

$page_title = 'KPI Milestones';
ob_start();
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/performance.php';
check_role(array_merge(IMS_STAFF_ROLES, [BOARD_CHAIR_ROLE]));

$uid = (int)$_SESSION['user_id'];
$e = 'hr_h';
$ready = pm_ensure_schema($conn);

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $result = match ((string)($_POST['action'] ?? '')) {
        'milestones' => pm_save_milestones($conn, $_POST, $uid),
        'change' => pm_change_kpi($conn, $_POST, $uid),
        default => hr_result(false, 'Unknown action.'),
    };
    if (!$result['ok']) {
        $_SESSION['pm_kpi_old'] = array_diff_key($_POST, ['csrf_token' => 1]);
    }
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];
    header('Location: kpi-milestones?id=' . (int)($_POST['kpi_id'] ?? 0), true, 303);
    exit;
}

$kpi = $ready ? pm_kpi($conn, (int)($_GET['id'] ?? 0)) : null;
if (!$kpi || !pm_can_read_person($conn, (int)$kpi['user_id'], $uid) || ((int)$kpi['user_id'] !== $uid && $kpi['status'] === 'Draft')) {
    $_SESSION['notification'] = ['message' => 'That KPI was not found or is not shared with you.', 'type' => 'danger'];
    header('Location: my-kpis', true, 303);
    exit;
}
$id = (int)$kpi['kpi_id'];
$own = (int)$kpi['user_id'] === $uid;
$months = pm_milestones($conn, $id);
$results = pm_results($conn, $id, true);
$mode = pm_measure_mode($kpi);
$byMonth = [];
foreach ($results as $r) {
    if (!$r['voided_at'] && $r['kind'] === 'Weekly') {
        $m = (int)date('n', (int)strtotime((string)$r['result_date']));
        $byMonth[$m] = $mode === 'latest' ? (float)$r['value'] : ($byMonth[$m] ?? 0) + (float)$r['value'];
    }
}
$chain = pm_chain($conn, (int)$kpi['plan_item_id']);
$pending = hr_row($conn, "SELECT change_id FROM pm_changes WHERE subject_type = 'kpi' AND subject_id = ? AND status = 'Pending'", 'i', [$id]);
$options = pm_kpi_link_options($conn, (int)$kpi['department_id'], (int)$kpi['fiscal_year']);
$old = $_SESSION['pm_kpi_old'] ?? null;
unset($_SESSION['pm_kpi_old']);
$editMonths = $own && $kpi['status'] !== 'Completed' && !$pending;
$oldMonths = ($old['action'] ?? '') === 'milestones' ? $old : null;
$oldChange = ($old['action'] ?? '') === 'change' ? $old : null;
$value = fn(string $f): string => (string)($oldChange[$f] ?? $kpi[$f]);
$progress = pm_kpi_progress($kpi);

include 'includes/header.php';
?>
<link rel="stylesheet" href="css/hr.css">
<link rel="stylesheet" href="css/performance.css?v=2">
<div class="page-stack" data-tab-group="milestones-<?= $id ?>"<?= $oldChange ? ' data-tab-open="Ask for a change"' : ($oldMonths ? ' data-tab-open="Milestones"' : '') ?>>
    <div class="page-hero"><div><h1><i class="fas fa-bullseye" aria-hidden="true"></i> <?= $e($kpi['kpi_title']) ?></h1><p><?= $e($kpi['owner_name']) ?>, <?= (int)$kpi['fiscal_year'] ?>. Target <?= $e(pm_num($kpi['target_value']) . ' ' . $kpi['unit_of_measure']) ?>, weight <?= $e(pm_num($kpi['weight_percentage'])) ?>%.</p></div>
        <div class="hero-actions"><a class="btn" href="view-kpi?id=<?= $id ?>">KPI details</a><a class="btn" href="<?= $own ? 'my-kpis' : (kpi_is_private($conn, (int)$kpi['user_id']) ? 'board-kpis' : 'team-performance') ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back</a></div></div>

    <?php if ($pending): ?><div class="alert alert-info" data-persist>A change to this KPI is waiting for a decision.&nbsp;<a href="plans?view=changes#change-<?= (int)$pending['change_id'] ?>">Open it</a></div><?php endif; ?>

    <div class="hr-grid-2" data-tab-name="Milestones">
        <div class="card"><div class="card-header"><h3><i class="fas fa-calendar-days" aria-hidden="true"></i> Monthly milestones</h3></div><div class="card-body">
            <?php if ($editMonths): ?><p class="hr-muted"><?= $mode === 'sum' ? 'Split each quarter target over its months.' : 'This KPI aims for the same rate all year, so each month has its own rate.' ?><?= $kpi['status'] === 'Approved' ? ' Months you set for the first time are saved at once. Changing a month already set goes to your supervisor.' : '' ?></p><?php endif; ?>
            <form method="POST" action="kpi-milestones"><?= csrf_field() ?><input type="hidden" name="action" value="milestones"><input type="hidden" name="kpi_id" value="<?= $id ?>">
                <div class="pm-months" data-tab-group="milestone-quarters-<?= $id ?>" data-tab-default="Quarter <?= (int)$kpi['fiscal_year'] === (int)date('Y') ? (int)ceil((int)date('n') / 3) : 1 ?>"><?php foreach ([1, 2, 3, 4] as $q): ?><fieldset data-tab-name="Quarter <?= $q ?>"><legend>Q<?= $q ?>, target <?= $e(pm_num($kpi["q{$q}_target"])) ?></legend>
                    <?php for ($m = $q * 3 - 2; $m <= $q * 3; $m++): $t = $oldMonths['target'][$m] ?? $months[$m]['target'] ?? ''; $d = $oldMonths['deliverable'][$m] ?? $months[$m]['deliverable'] ?? ''; ?>
                        <div class="form-group"><label for="m<?= $m ?>"><?= PM_MONTHS[$m] ?><?php if (isset($byMonth[$m])): ?>: <?= $e(pm_num($byMonth[$m])) ?> reached<?php endif; ?></label>
                        <?php if ($editMonths): ?><input id="m<?= $m ?>" name="target[<?= $m ?>]" class="form-control" inputmode="decimal" placeholder="Target" value="<?= $e($t) ?>"><input name="deliverable[<?= $m ?>]" class="form-control" maxlength="500" placeholder="Deliverable" aria-label="<?= PM_MONTHS[$m] ?> deliverable" value="<?= $e($d) ?>" style="margin-top:6px">
                        <?php else: ?><div><?= $e(pm_num($t)) ?><?= $d !== '' ? ', ' . $e($d) : '' ?></div><?php endif; ?></div>
                    <?php endfor; ?></fieldset><?php endforeach; ?></div>
                <?php if ($editMonths): ?>
                    <?php if ($kpi['status'] === 'Approved' && $months): ?><div class="form-group" style="margin-top:14px"><label for="mReason">Why, if you change a month already set</label><input id="mReason" name="reason" class="form-control" maxlength="2000" value="<?= $e($oldMonths['reason'] ?? '') ?>"></div><?php endif; ?>
                    <p style="margin-top:14px"><button class="btn btn-primary">Save milestones</button></p>
                <?php endif; ?>
            </form></div></div>
        <div class="hr-col">
            <div class="card"><div class="card-header"><h3><i class="fas fa-link" aria-hidden="true"></i> What it supports</h3></div><div class="card-body">
                <?php if ($chain): ?><ul class="pm-chain"><?php foreach ($chain as $c): ?><li><span class="hr-muted"><?= $e($c['level']) ?></span><?= $e($c['label']) ?></li><?php endforeach; ?></ul><p class="hr-muted"><?= $e(PM_LINK_MODES[$kpi['link_mode']] ?? '') ?></p>
                <?php else: ?><p>Not linked to a work plan yet.<?= $own && $kpi['status'] === 'Approved' ? ' Use "Ask for a change" to link it.' : '' ?></p><?php endif; ?></div></div>
            <div class="card"><div class="card-header"><h3><i class="fas fa-chart-line" aria-hidden="true"></i> Year so far</h3></div><div class="card-body pm-progress"><?= pm_meter($progress['pct']) ?><?php if ($progress['actual'] !== null): ?><div class="hr-muted"><?= $e(pm_num($progress['actual'])) ?> of <?= $e(pm_num($kpi['target_value']) . ' ' . $kpi['unit_of_measure']) ?></div><?php endif; ?></div></div>
        </div>
    </div>

    <div class="card" data-tab-name="Results"><div class="card-header"><h3><i class="fas fa-list-check" aria-hidden="true"></i> Approved results</h3></div><div class="card-body">
        <?php if (!$results): ?><div class="empty-state"><i class="fas fa-list-check" aria-hidden="true"></i><p>Results appear here when weekly reports are approved.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Date</th><th>Activity</th><th>Result</th><th>Note</th><th>Approved by</th></tr></thead><tbody><?php foreach (array_reverse($results) as $r): ?><tr>
            <td data-label="Date"><?= $e(pm_date($r['result_date'])) ?></td><td data-label="Activity"><?php if ($r['week_id']): ?><a href="weekly-plans?view=read&id=<?= (int)$r['week_id'] ?>"><?= $e($r['activity']) ?></a><?php else: ?><?= $e($r['activity']) ?><?php endif; ?></td>
            <td data-label="Result"><div><?= $e(pm_num($r['value'])) ?><?php if ($r['voided_at']): ?> <span class="badge badge-secondary">Not counted</span><div class="hr-muted"><?= $e($r['void_reason']) ?></div><?php endif; ?></div></td>
            <td data-label="Note"><?= $e($r['note'] ?: '-') ?></td><td data-label="Approved by"><?= $e($r['approver_name'] ?: '-') ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>

    <?php if ($own && $kpi['status'] === 'Approved' && !$pending): ?>
    <div class="card" data-tab-name="Ask for a change"><div class="card-header"><h3><i class="fas fa-code-compare" aria-hidden="true"></i> Ask for a change to this KPI</h3></div><div class="card-body"><form method="POST" action="kpi-milestones"><?= csrf_field() ?><input type="hidden" name="action" value="change"><input type="hidden" name="kpi_id" value="<?= $id ?>">
        <div class="hr-form-grid">
            <div class="form-group is-wide"><label for="cT">KPI</label><input id="cT" name="kpi_title" class="form-control" maxlength="200" value="<?= $e($value('kpi_title')) ?>" required></div>
            <div class="form-group is-wide"><label for="cS">Supports</label><select id="cS" name="plan_item_id" class="form-control"><option value="">Not linked</option><?php foreach ($options as $o): ?><option value="<?= (int)$o['item_id'] ?>"<?= (int)$value('plan_item_id') === (int)$o['item_id'] ? ' selected' : '' ?>><?= $e(($o['kind'] === 'Objective' ? 'Strategic objective: ' : '') . pm_item_label($o) . ($o['unit'] !== '' ? ' (' . $o['unit'] . ')' : '')) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label for="cL">How it counts</label><select id="cL" name="link_mode" class="form-control"><?php foreach (PM_LINK_MODES as $m => $label): ?><option value="<?= $m ?>"<?= $value('link_mode') === $m ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label for="cU">Measured in</label><input id="cU" name="unit_of_measure" class="form-control" maxlength="50" value="<?= $e($value('unit_of_measure')) ?>" required></div>
            <?php foreach (['target_value', 'weight_percentage', 'q1_target', 'q2_target', 'q3_target', 'q4_target'] as $f): ?><div class="form-group"><label for="c<?= $f ?>"><?= $e(PM_KPI_FIELDS[$f]) ?></label><input id="c<?= $f ?>" name="<?= $f ?>" class="form-control" inputmode="decimal" value="<?= $e($value($f)) ?>" required></div><?php endforeach; ?>
            <div class="form-group is-wide"><label for="cR" class="required">Why</label><textarea id="cR" name="reason" class="form-control" rows="2" maxlength="2000" required><?= $e($oldChange['reason'] ?? '') ?></textarea></div>
        </div><button class="btn btn-primary">Send for approval</button></form></div></div>
    <?php endif; ?>

    <?php $log = pm_history($conn, 'kpi', $id); if ($log): ?><div class="card" data-tab-name="History"><div class="card-header"><h3><i class="fas fa-clock-rotate-left" aria-hidden="true"></i> Changes made</h3></div><div class="card-body"><ul class="pm-log"><?php foreach ($log as $l): ?><li><strong><?= $e($l['action']) ?></strong> by <?= $e($l['actor_name']) ?> <span class="hr-muted"><?= $e(pm_date($l['created_at'])) ?></span><div><?= $e($l['note']) ?></div></li><?php endforeach; ?></ul></div></div><?php endif; ?>
</div>
<?php include 'includes/page-tabs.php'; ?>
<?php include 'includes/footer.php'; ?>
