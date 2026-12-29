<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Strategic plan and work plans (see includes/performance.php)
|--------------------------------------------------------------------------
| view=strategic | organizational | departmental   the plans of a year
| view=changes                                     requests to change approved plans and KPIs
| ?plan=ID opens one plan; &export=xlsx|pdf|template downloads it.
*/

$page_title = 'Plans';
ob_start();
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/performance.php';
check_role(array_merge(IMS_STAFF_ROLES, [BOARD_CHAIR_ROLE]));

$uid = (int)$_SESSION['user_id'];
$e = 'hr_h';

if (!pm_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="card"><div class="card-body"><div class="alert alert-warning">Plans are unavailable right now. Please try again later.</div></div></div>';
    include 'includes/footer.php';
    exit;
}

$views = ['strategic' => ['Strategic Plan', 'fa-compass', 'Strategic'], 'organizational' => ['Organizational Work Plan', 'fa-building', 'Organizational'], 'departmental' => ['Departmental Work Plans', 'fa-people-group', 'Departmental'], 'changes' => ['Changes', 'fa-code-compare', '']];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $planId = (int)($_POST['plan_id'] ?? 0);
    $back = $planId > 0 ? 'plans?plan=' . $planId . (isset($_POST['year']) ? '&year=' . (int)$_POST['year'] : '') : 'plans';
    switch ((string)($_POST['action'] ?? '')) {
        case 'create':
            $result = pm_create_plan($conn, $_POST, $uid);
            // A completed template can be sent along with a new plan.
            if (!empty($result['id']) && ($_FILES['plan_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                require_once __DIR__ . '/includes/performance-export.php';
                if (pm_items($conn, (int)$result['id'])) {
                    $result = ['message' => 'This plan already exists and has content, so the file was not added. Use Upload Excel here if you want to add its lines.', 'ok' => false] + $result;
                } else {
                    $added = pmx_import($conn, pm_plan($conn, (int)$result['id']), $uid);
                    $result = ['message' => ($added['ok'] ? 'Plan created. ' : 'The plan was created without the file. ') . $added['message'], 'ok' => $added['ok']] + $result;
                }
            }
            $back = !empty($result['id']) ? 'plans?plan=' . (int)$result['id'] : 'plans?view=' . rawurlencode(strtolower((string)($_POST['plan_type'] ?? '')));
            break;
        case 'save_item':
            $result = pm_save_item($conn, $_POST, $uid);
            if (!$result['ok']) {
                $_SESSION['pm_item_old'] = array_diff_key($_POST, ['csrf_token' => 1]);
            }
            break;
        case 'remove_item':
            $result = pm_remove_item($conn, $_POST, $uid);
            break;
        case 'progress':
            $result = pm_save_update($conn, $_POST, $uid);
            break;
        case 'submit':
            $result = pm_submit_plan($conn, $planId, $uid);
            break;
        case 'decide':
            $result = pm_decide_plan($conn, $planId, (string)($_POST['decision'] ?? ''), (string)($_POST['comment'] ?? ''), $uid);
            break;
        case 'import':
            require_once __DIR__ . '/includes/performance-export.php';
            $plan = pm_plan($conn, $planId);
            $result = $plan ? pmx_import($conn, $plan, $uid) : hr_result(false, 'Plan not found.');
            break;
        case 'decide_change':
            $result = pm_decide_change($conn, (int)($_POST['change_id'] ?? 0), (string)($_POST['decision'] ?? ''), (string)($_POST['comment'] ?? ''), $uid);
            $back = 'plans?view=changes';
            break;
        default:
            $result = hr_result(false, 'Unknown action.');
    }
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];
    header('Location: ' . $back, true, 303);
    exit;
}

$plan = null;
if (isset($_GET['plan'])) {
    $plan = pm_plan($conn, (int)$_GET['plan']);
    if (!$plan || !pm_can_view_plan($conn, $plan, $uid)) {
        $_SESSION['notification'] = ['message' => 'That plan was not found or is not shared with you.', 'type' => 'danger'];
        header('Location: plans', true, 303);
        exit;
    }
}
$year = (int)($_GET['year'] ?? date('Y'));
if ($year < 2020 || $year > (int)date('Y') + 5) {
    $year = (int)date('Y');
}
$view = $plan ? strtolower((string)$plan['plan_type']) : (isset($views[$_GET['view'] ?? '']) ? (string)$_GET['view'] : 'strategic');

if ($plan) {
    $strategic = $plan['plan_type'] === 'Strategic';
    $year = $strategic ? max((int)$plan['start_year'], min((int)$plan['end_year'], $year)) : (int)$plan['start_year'];
    $items = pm_ordered(pm_items($conn, (int)$plan['plan_id']));
    $figures = pm_figures($conn, $year);
    $canEdit = pm_can_edit_plan($conn, $plan, $uid);
    $approved = $plan['status'] === 'Approved';
    $editable = $canEdit && $plan['status'] !== 'Submitted';
    $export = (string)($_GET['export'] ?? '');
    if ($export === 'xlsx' || ($export === 'template' && $canEdit)) {
        require_once __DIR__ . '/includes/performance-export.php';
        pmx_excel($conn, $plan, $items, $figures, $export === 'template');
    }
    if ($export === 'pdf') {
        require_once __DIR__ . '/includes/performance-export.php';
        $rows = array_map(function ($i) use ($figures, $strategic, $year) {
            $f = $figures[(int)$i['item_id']] ?? ['actual' => null, 'pct' => null];
            $target = $strategic ? ($i['year_targets'][$year] ?? null) : $i['target'];
            return [($strategic ? $i['kind'] . ' ' : '') . $i['code'], $i['title'], $strategic ? '' : (string)$i['parent_title'], trim(pm_num($target) . ' ' . ($target !== null ? $i['unit'] : '')), $f['pct'] === null ? 'No results yet' : pm_num($f['pct']) . '%',
                $i['budget'] !== null ? $i['currency'] . ' ' . pm_num($i['budget']) : '-', pm_date($i['due_date']), trim(($i['responsible_name'] ?? '') . "\n" . ($i['department_name'] ?? ''))];
        }, $items);
        pmx_pdf((string)$plan['title'], 'Status: ' . $plan['status'] . '. Progress for ' . $year . ', as of ' . date('j M Y') . '.', ['Code', 'Title', 'Supports', "Target $year", 'Progress', 'Budget', 'Deadline', 'Responsible'], array_values($rows), $plan['title'] . '-' . $year);
    }
    $parents = $strategic ? array_filter($items, fn($i) => $i['kind'] !== 'Indicator') : pm_parent_options($conn, $plan);
    $pendingItems = array_flip(array_map('intval', array_column(hr_rows($conn, "SELECT subject_id FROM pm_changes WHERE plan_id = ? AND subject_type = 'item' AND status = 'Pending'", 'i', [(int)$plan['plan_id']]), 'subject_id')));
    $itemOld = $_SESSION['pm_item_old'] ?? null;
    unset($_SESSION['pm_item_old']);
} elseif ($view !== 'changes') {
    $type = $views[$view][2];
    $departments = dept_list($conn);
    $creatable = $view === 'departmental'
        ? array_values(array_filter($departments, fn($d) => pm_can_edit_plan($conn, ['plan_type' => $type, 'department_id' => $d['department_id']], $uid)))
        : (pm_can_edit_plan($conn, ['plan_type' => $type, 'department_id' => 0], $uid) ? [true] : []);
    // The template before there is a plan.
    if (($_GET['export'] ?? '') === 'template' && $creatable) {
        require_once __DIR__ . '/includes/performance-export.php';
        $endYear = $view === 'strategic' ? max($year, min($year + 9, (int)($_GET['end_year'] ?? $year + 2))) : $year;
        pmx_excel($conn, ['plan_type' => $type, 'start_year' => $year, 'end_year' => $endYear, 'title' => PM_PLAN_TYPES[$type] . ' ' . $year], [], [], true);
    }
    $list = array_values(array_filter(pm_plans($conn, $type, $year), fn($p) => pm_can_view_plan($conn, $p, $uid)));
    // One plan a year: open it straight away.
    if ($view !== 'departmental' && count($list) === 1 && !isset($_GET['list'])) {
        header('Location: plans?plan=' . (int)$list[0]['plan_id'] . '&year=' . $year);
        exit;
    }
    $figures = pm_figures($conn, $year);
} else {
    $changes = pm_changes($conn, $uid);
}

include 'includes/header.php';
require_once __DIR__ . '/includes/event-summary.php'; // evs_stat_card()
?>
<link rel="stylesheet" href="css/hr.css">
<link rel="stylesheet" href="css/performance.css?v=2">
<script src="js/hr-ui.js"></script>

<div class="page-stack" data-tab-group="plans-<?= $plan ? (int)$plan['plan_id'] : $view ?>"<?= $plan && isset($_GET['show']) ? ' data-tab-open="Plan"' : '' ?>>
    <div class="page-hero">
        <div>
            <h1><i class="fas <?= $views[$view][1] ?>" aria-hidden="true"></i> <?= $e($plan ? $plan['title'] : $views[$view][0]) ?></h1>
            <p>The strategic plan leads to the organizational work plan, the departmental work plans, and then to each person's KPIs.</p>
        </div>
        <?php if ($plan): ?>
        <div class="hero-actions">
            <a class="btn" href="plans?view=<?= $view ?>&year=<?= $year ?>&list=1"><i class="fas fa-folder-open" aria-hidden="true"></i> Other years</a>
            <a class="btn" href="plans?plan=<?= (int)$plan['plan_id'] ?>&year=<?= $year ?>&export=xlsx"><i class="fas fa-file-excel" aria-hidden="true"></i> Excel</a>
            <a class="btn" href="plans?plan=<?= (int)$plan['plan_id'] ?>&year=<?= $year ?>&export=pdf"><i class="fas fa-file-pdf" aria-hidden="true"></i> PDF</a>
        </div>
        <?php endif; ?>
    </div>

    <div class="card hr-tabbar">
        <nav class="tab-nav" aria-label="Plans">
            <?php foreach ($views as $key => [$label, $icon]): ?>
                <a class="tab-btn<?= $view === $key ? ' active' : '' ?>" href="plans?view=<?= $key ?>&year=<?= $year ?>"<?= $view === $key ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $e($label) ?></a>
            <?php endforeach; ?>
        </nav>
    </div>

<?php if ($plan): ?>
    <?php if ($plan['status'] === 'Returned'): ?>
        <div class="alert alert-warning" data-persist><strong>Returned by <?= $e($plan['reviewer_name']) ?>:</strong>&nbsp;<?= nl2br($e($plan['review_comment'])) ?></div>
    <?php elseif ($plan['status'] === 'Submitted'): ?>
        <div class="alert alert-info" data-persist>Sent for approval by <?= $e($plan['submitted_name']) ?> on <?= $e(pm_date($plan['submitted_at'])) ?>. It cannot be changed until it is decided.</div>
    <?php elseif ($approved && $canEdit): ?>
        <div class="alert alert-info">This plan is approved. A change you make here is sent to the approver first, and the old version is kept under Changes.</div>
    <?php endif; ?>

    <?php
    $overdue = count(array_filter($items, fn($i) => pm_is_overdue($i, $figures[(int)$i['item_id']]['pct'] ?? null)));
    $budgets = [];
    foreach ($items as $i) {
        if ($i['budget'] !== null) {
            $budgets[$i['currency']] = ($budgets[$i['currency']] ?? 0) + (float)$i['budget'];
        }
    }
    $pct = $approved ? pm_plan_pct($items, $figures) : null;
    $part = ['overdue' => 'what is overdue', 'done' => 'what is finished', 'open' => 'what is not finished and not yet due'];
    $only = $approved && isset($part[$_GET['show'] ?? '']) ? (string)$_GET['show'] : '';
    $shown = $only === '' ? $items : array_filter($items, function ($i) use ($figures, $only) {
        $done = $figures[(int)$i['item_id']]['pct'] ?? null;
        return $only === ($done >= 100 ? 'done' : (pm_is_overdue($i, $done) ? 'overdue' : 'open'));
    });
    $here = 'plans?plan=' . (int)$plan['plan_id'] . "&year=$year";
    ?>
    <div class="stats-grid">
        <?= evs_stat_card('fa-flag', 'blue', 'Status', $plan['status'], '', '', '#plan-history') ?>
        <?= evs_stat_card('fa-chart-line', 'green', "Progress $year", $pct === null ? 'No results yet' : pm_num($pct) . '%') ?>
        <?= evs_stat_card('fa-list-check', 'primary', $strategic ? 'Goals, objectives, indicators' : 'Deliverables', count($items), '', '', $here) ?>
        <?= evs_stat_card('fa-clock', 'amber', 'Overdue', $overdue, '', '', $approved ? "$here&show=overdue" : '') ?>
        <?php foreach ($budgets as $cur => $sum): ?><?= evs_stat_card('fa-coins', 'purple', 'Budget', number_format($sum), '', $cur) ?><?php endforeach; ?>
    </div>

    <div class="card" data-tab-name="Plan">
        <div class="card-header">
            <h3><i class="fas fa-list" aria-hidden="true"></i> <?= $strategic ? 'Goals, objectives and indicators' : 'Deliverables' ?></h3>
            <div class="hr-inline">
                <?php if ($strategic && $plan['end_year'] > $plan['start_year']): ?>
                    <form method="GET" action="plans"><input type="hidden" name="plan" value="<?= (int)$plan['plan_id'] ?>">
                        <select name="year" class="form-control" aria-label="Year" onchange="this.form.submit()"><?php for ($y = (int)$plan['start_year']; $y <= (int)$plan['end_year']; $y++): ?><option<?= $y === $year ? ' selected' : '' ?>><?= $y ?></option><?php endfor; ?></select></form>
                <?php endif; ?>
                <?php if ($editable): ?>
                    <button type="button" class="btn btn-primary btn-sm" data-item-new><i class="fas fa-plus" aria-hidden="true"></i> <?= $strategic ? 'Add' : 'Add deliverable' ?></button>
                    <?php if (!$approved): ?>
                        <a class="btn btn-sm" href="plans?plan=<?= (int)$plan['plan_id'] ?>&export=template"><i class="fas fa-download" aria-hidden="true"></i> Download template</a>
                        <button type="button" class="btn btn-sm" onclick="openModal('pmImport')"><i class="fas fa-file-import" aria-hidden="true"></i> Upload Excel</button>
                        <?php if ($items): ?>
                        <form method="POST" action="plans" data-confirm="Send this plan for approval? You cannot change it until it is decided." data-confirm-title="Submit plan" data-confirm-ok="Submit">
                            <?= csrf_field() ?><input type="hidden" name="action" value="submit"><input type="hidden" name="plan_id" value="<?= (int)$plan['plan_id'] ?>">
                            <button class="btn btn-primary btn-sm"><i class="fas fa-paper-plane" aria-hidden="true"></i> Submit for approval</button>
                        </form>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
        <div class="card-body">
            <?= $only !== '' ? pm_showing($part[$only], count($shown), $here) : '' ?>
            <?php if (!$items): ?>
                <div class="empty-state"><i class="fas fa-list-check" aria-hidden="true"></i><p>Nothing in this plan yet.<?= $editable ? ' Add lines here, or upload them from Excel.' : '' ?></p></div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-stack">
                    <thead><tr><th><?= $strategic ? 'Goal, objective or indicator' : 'Deliverable' ?></th><?php if (!$strategic): ?><th>Supports</th><?php endif; ?><th>Target <?= $year ?></th><th>Progress</th><?php if (!$strategic): ?><th>Budget</th><?php endif; ?><th>Deadline</th><th>Responsible</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($shown as $id => $i):
                        $f = $figures[$id] ?? ['actual' => null, 'target' => null, 'pct' => null, 'source' => '', 'linked' => 0, 'note' => ''];
                        $target = $i['kind'] === 'Indicator' ? ($i['year_targets'][$year] ?? null) : $i['target'];
                        $mayRecord = $approved && $f['source'] !== 'linked' && ($canEdit || (int)$i['responsible_user_id'] === $uid) && !in_array($i['kind'], ['Goal', 'Objective'], true);
                        $data = array_intersect_key($i, PM_ITEM_FIELDS + ['item_id' => 1, 'kind' => 1, 'year_targets' => 1]); ?>
                        <tr id="item-<?= $id ?>">
                            <td data-label="Title"><div class="pm-title pm-depth-<?= min(2, (int)$i['depth']) ?>"><?php if ($strategic): ?><span class="pm-kind"><?= $e($i['kind']) ?></span> <?php endif; ?><strong><?= $e(pm_item_label($i)) ?></strong>
                                <?php if (isset($pendingItems[$id])): ?><span class="badge badge-warning">Change waiting</span><?php endif; ?>
                                <?php if ($i['description']): ?><div class="hr-muted"><?= nl2br($e($i['description'])) ?></div><?php endif; ?></div></td>
                            <?php if (!$strategic): ?><td data-label="Supports"><?php if ($i['parent_title']): ?><div><?= $e(trim($i['parent_code'] . ' ' . $i['parent_title'])) ?><div class="hr-muted"><?= $e(PM_LINK_MODES[$i['link_mode']] ?? '') ?></div></div><?php else: ?><span class="badge badge-warning">Not linked</span><?php endif; ?></td><?php endif; ?>
                            <td data-label="Target"><div><?= $e(pm_num($target)) ?> <span class="hr-muted"><?= $target !== null ? $e($i['unit']) : '' ?></span><?php if ($i['baseline'] !== null): ?><div class="hr-muted">Baseline <?= $e(pm_num($i['baseline'])) ?></div><?php endif; ?></div></td>
                            <td data-label="Progress" class="pm-progress"><div><?= $approved ? pm_meter($f['pct']) : '<span class="cell-muted">Starts after approval</span>' ?>
                                <?php if ($f['actual'] !== null): ?><div class="hr-muted"><?= $e(pm_num($f['actual'])) ?> <?= $e($i['unit']) ?> so far</div><?php endif; ?>
                                <?php if ($f['linked']): ?><div class="hr-muted"><?= (int)$f['linked'] ?> linked</div><?php endif; ?>
                                <?php if ($f['note'] !== ''): ?><div class="hr-muted"><?= $e($f['note']) ?></div><?php endif; ?></div></td>
                            <?php if (!$strategic): ?><td data-label="Budget"><?= $i['budget'] !== null ? $e($i['currency'] . ' ' . number_format((float)$i['budget'])) : '-' ?></td><?php endif; ?>
                            <td data-label="Deadline"><div><?= $e(pm_date($i['due_date'])) ?><?php if ($approved && pm_is_overdue($i, $f['pct'])): ?> <span class="badge badge-danger">Overdue</span><?php endif; ?></div></td>
                            <td data-label="Responsible"><div><?= $e($i['responsible_name'] ?: '-') ?><?php if ($i['department_name'] && $plan['plan_type'] !== 'Departmental'): ?><div class="hr-muted"><?= $e($i['department_name']) ?></div><?php endif; ?></div></td>
                            <td data-label="Actions">
                                <?php if ($mayRecord): ?><button type="button" class="btn btn-sm btn-primary" data-progress="<?= $id ?>" data-title="<?= $e(pm_item_label($i)) ?>" data-unit="<?= $e($target === null ? '% done' : $i['unit']) ?>" data-actual="<?= $e($f['actual']) ?>"><i class="fas fa-chart-line" aria-hidden="true"></i> Record progress</button><?php endif; ?>
                                <?php if ($editable && !isset($pendingItems[$id])): ?>
                                    <button type="button" class="btn btn-sm" data-item="<?= $e(json_encode($data)) ?>"><i class="fas fa-pen" aria-hidden="true"></i> Edit</button>
                                    <button type="button" class="btn btn-sm" data-remove="<?= $id ?>" data-title="<?= $e(pm_item_label($i)) ?>"><i class="fas fa-trash" aria-hidden="true"></i> Remove</button>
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

    <?php if ($plan['status'] === 'Submitted' && pm_can_approve_plan((string)$plan['plan_type'])): ?>
    <div class="card" data-tab-name="Your decision">
        <div class="card-header"><h3><i class="fas fa-clipboard-check" aria-hidden="true"></i> Your decision</h3></div>
        <div class="card-body">
            <form method="POST" action="plans">
                <?= csrf_field() ?><input type="hidden" name="action" value="decide"><input type="hidden" name="plan_id" value="<?= (int)$plan['plan_id'] ?>">
                <div class="form-group"><label for="pmDecision">Comments (needed when you return the plan)</label><textarea id="pmDecision" name="comment" class="form-control" rows="3" maxlength="5000"></textarea></div>
                <div class="hr-inline">
                    <button class="btn btn-primary" name="decision" value="Approved"><i class="fas fa-check" aria-hidden="true"></i> Approve plan</button>
                    <button class="btn btn-danger" name="decision" value="Returned"><i class="fas fa-rotate-left" aria-hidden="true"></i> Return for changes</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php $log = pm_history($conn, 'plan', (int)$plan['plan_id']); if ($log): ?>
    <div class="card" data-tab-name="History"><div class="card-header"><h3 id="plan-history"><i class="fas fa-clock-rotate-left" aria-hidden="true"></i> History</h3></div><div class="card-body"><ul class="pm-log">
        <?php foreach ($log as $l): ?><li><strong><?= $e($l['action']) ?></strong> by <?= $e($l['actor_name'] ?: 'the system') ?> <span class="hr-muted"><?= $e(date('j M Y, H:i', (int)strtotime((string)$l['created_at']))) ?></span><?php if ($l['note']): ?><div><?= nl2br($e($l['note'])) ?></div><?php endif; ?></li><?php endforeach; ?>
    </ul></div></div>
    <?php endif; ?>

    <?php if ($editable): $staff = hr_staff_users($conn); ?>
    <div id="pmItem" class="modal" role="dialog" aria-modal="true" aria-labelledby="pmItemTitle" aria-hidden="true"><div class="modal-content pm-modal">
        <div class="modal-header"><h3 id="pmItemTitle">Add</h3><button type="button" class="modal-close" data-close aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="plans" id="pmItemForm">
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="save_item"><input type="hidden" name="plan_id" value="<?= (int)$plan['plan_id'] ?>"><input type="hidden" name="item_id" value="0"><input type="hidden" name="year" value="<?= $year ?>">
                <div class="hr-form-grid">
                    <?php if ($strategic): ?>
                    <div class="form-group"><label for="iKind">Type</label><select id="iKind" name="kind" class="form-control"><option>Goal</option><option>Objective</option><option>Indicator</option></select></div>
                    <?php endif; ?>
                    <div class="form-group"><label for="iCode">Code</label><input id="iCode" name="code" class="form-control" maxlength="40" placeholder="<?= $strategic ? 'e.g. 1.2' : 'e.g. OP-01' ?>"></div>
                    <div class="form-group is-wide"><label for="iTitle" class="required">Title</label><input id="iTitle" name="title" class="form-control" maxlength="300" required></div>
                    <div class="form-group is-wide"><label for="iDesc">Description</label><textarea id="iDesc" name="description" class="form-control" rows="2" maxlength="5000"></textarea></div>
                    <div class="form-group is-wide" data-for="parent"><label for="iParent"><?= $strategic ? 'Belongs to' : 'Supports' ?></label>
                        <select id="iParent" name="parent_id" class="form-control"><option value="">Choose</option>
                            <?php foreach ($parents as $pid => $p): ?><option value="<?= (int)$pid ?>" data-kind="<?= $e($p['kind']) ?>" data-unit="<?= $e($p['unit']) ?>"><?= $e(($strategic || $p['kind'] !== 'Deliverable' ? $p['kind'] . ' ' : '') . pm_item_label($p)) ?></option><?php endforeach; ?>
                        </select>
                        <?php if (!$strategic && !$parents): ?><p class="form-hint">There is no approved <?= $plan['plan_type'] === 'Organizational' ? 'strategic plan' : 'organizational work plan' ?> for <?= (int)$plan['start_year'] ?> yet. You can write the plan now and link it before you submit.</p><?php endif; ?>
                    </div>
                    <div class="form-group" data-for="measure"><label for="iUnit">Measured in</label><input id="iUnit" name="unit" class="form-control" maxlength="50" placeholder="e.g. people, %, reports"></div>
                    <div class="form-group" data-for="measure"><label for="iBase">Baseline</label><input id="iBase" name="baseline" class="form-control" inputmode="decimal"></div>
                    <?php if ($strategic): for ($y = (int)$plan['start_year']; $y <= (int)$plan['end_year']; $y++): ?>
                        <div class="form-group" data-for="measure"><label for="iY<?= $y ?>">Target <?= $y ?></label><input id="iY<?= $y ?>" name="year_target[<?= $y ?>]" class="form-control" inputmode="decimal"></div>
                    <?php endfor; else: ?>
                        <div class="form-group"><label for="iTarget">Target</label><input id="iTarget" name="target" class="form-control" inputmode="decimal"><p class="form-hint">Leave empty when progress is only a percentage.</p></div>
                        <div class="form-group"><label for="iLink">How it counts</label><select id="iLink" name="link_mode" class="form-control"><?php foreach (PM_LINK_MODES as $m => $label): ?><option value="<?= $m ?>"<?= $m === 'percent' ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?></select></div>
                        <div class="form-group"><label for="iBudget">Budget</label><div class="pm-money"><select name="currency" class="form-control" aria-label="Currency"><?php foreach (['UGX', 'USD', 'EUR', 'GBP', 'KES'] as $c): ?><option><?= $c ?></option><?php endforeach; ?></select><input id="iBudget" name="budget" class="form-control" inputmode="decimal"></div></div>
                        <div class="form-group"><label for="iStart">Start</label><input type="date" id="iStart" name="start_date" class="form-control"></div>
                    <?php endif; ?>
                    <div class="form-group"><label for="iDue">Deadline</label><input type="date" id="iDue" name="due_date" class="form-control"></div>
                    <div class="form-group"><label for="iPerson">Responsible person</label><select id="iPerson" name="responsible_user_id" class="form-control"><option value="">Nobody yet</option><?php foreach ($staff as $s): ?><option value="<?= (int)$s['user_id'] ?>"><?= $e($s['full_name']) ?></option><?php endforeach; ?></select></div>
                    <?php if ($plan['plan_type'] === 'Organizational'): ?>
                        <div class="form-group"><label for="iDept">Responsible department</label><select id="iDept" name="department_id" class="form-control"><option value="">Choose</option><?php foreach (dept_list($conn) as $d): ?><option value="<?= (int)$d['department_id'] ?>"><?= $e($d['department_name']) ?></option><?php endforeach; ?></select></div>
                    <?php endif; ?>
                    <div class="form-group"><label for="iWeight">Weight</label><input id="iWeight" name="weight" class="form-control" inputmode="decimal" value="1"><p class="form-hint">How much it matters next to the others. Keep 1 when all are equal.</p></div>
                    <?php if ($approved): ?><div class="form-group is-wide"><label for="iReason" class="required">Why this change is needed</label><textarea id="iReason" name="reason" class="form-control" rows="2" maxlength="2000" required></textarea></div><?php endif; ?>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn" data-close>Cancel</button><button class="btn btn-primary"><?= $approved ? 'Send for approval' : 'Save' ?></button></div>
        </form>
    </div></div>

    <div id="pmRemove" class="modal" role="dialog" aria-modal="true" aria-labelledby="pmRemoveTitle" aria-hidden="true"><div class="modal-content">
        <div class="modal-header"><h3 id="pmRemoveTitle">Remove from the plan</h3><button type="button" class="modal-close" data-close aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="plans"><div class="modal-body">
            <?= csrf_field() ?><input type="hidden" name="action" value="remove_item"><input type="hidden" name="plan_id" value="<?= (int)$plan['plan_id'] ?>"><input type="hidden" name="item_id">
            <p>Remove <strong data-name></strong>?</p>
            <?php if ($approved): ?><div class="form-group"><label for="rReason" class="required">Why</label><textarea id="rReason" name="reason" class="form-control" rows="2" maxlength="2000" required></textarea></div><?php endif; ?>
        </div><div class="modal-footer"><button type="button" class="btn" data-close>Cancel</button><button class="btn btn-danger"><?= $approved ? 'Send for approval' : 'Remove' ?></button></div></form>
    </div></div>

    <?php if (!$approved): ?>
    <div id="pmImport" class="modal" role="dialog" aria-modal="true" aria-labelledby="pmImportTitle" aria-hidden="true"><div class="modal-content">
        <div class="modal-header"><h3 id="pmImportTitle">Upload from Excel</h3><button type="button" class="modal-close" data-close aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="plans" enctype="multipart/form-data"><div class="modal-body">
            <?= csrf_field() ?><input type="hidden" name="action" value="import"><input type="hidden" name="plan_id" value="<?= (int)$plan['plan_id'] ?>">
            <p>1. <a href="plans?plan=<?= (int)$plan['plan_id'] ?>&export=template">Download the template</a> and fill it in.</p>
            <div class="form-group"><label for="pmFile">2. Choose the completed file</label><input type="file" id="pmFile" name="plan_file" class="form-control" accept=".xlsx,.xls,.csv" required></div>
            <p class="form-hint">The lines are added to the plan. If a line has a mistake, nothing is added and you are told which one.</p>
        </div><div class="modal-footer"><button type="button" class="btn" data-close>Cancel</button><button class="btn btn-primary">Upload</button></div></form>
    </div></div>
    <?php endif; ?>
    <?php endif; ?>

    <div id="pmProgress" class="modal" role="dialog" aria-modal="true" aria-labelledby="pmProgressTitle" aria-hidden="true"><div class="modal-content">
        <div class="modal-header"><h3 id="pmProgressTitle">Record progress</h3><button type="button" class="modal-close" data-close aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="plans"><div class="modal-body">
            <?= csrf_field() ?><input type="hidden" name="action" value="progress"><input type="hidden" name="plan_id" value="<?= (int)$plan['plan_id'] ?>"><input type="hidden" name="year" value="<?= $year ?>"><input type="hidden" name="item_id">
            <p><strong data-name></strong></p>
            <div class="form-group"><label for="pActual" class="required">Total reached in <?= $year ?> so far (<span data-unit></span>)</label><input id="pActual" name="actual" class="form-control" inputmode="decimal" required></div>
            <div class="form-group"><label for="pNote">Note</label><textarea id="pNote" name="note" class="form-control" rows="2" maxlength="2000"></textarea></div>
            <p class="form-hint">Once KPIs or other plans are linked to this line, the figure is added up from them instead.</p>
        </div><div class="modal-footer"><button type="button" class="btn" data-close>Cancel</button><button class="btn btn-primary">Save</button></div></form>
    </div></div>
    <script>window.PM_ITEM_OLD = <?= json_encode($itemOld, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
    <script src="js/performance.js"></script>

<?php elseif ($view === 'changes'): ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-code-compare" aria-hidden="true"></i> Changes to approved plans and KPIs</h3></div>
        <div class="card-body">
        <?php if (!$changes): ?>
            <div class="empty-state"><i class="fas fa-code-compare" aria-hidden="true"></i><p>No changes have been asked for.</p></div>
        <?php endif; ?>
        <div data-tab-group="plan-changes">
        <?php foreach (['Waiting' => true, 'Decided' => false] as $tab => $isPending): $some = array_filter($changes, fn($c) => ($c['status'] === 'Pending') === $isPending); if (!$some) { continue; } ?>
        <div data-tab-name="<?= $tab ?>">
        <?php foreach ($some as $c): $lines = pm_change_lines($conn, $c); ?>
            <article class="pm-change" id="change-<?= (int)$c['change_id'] ?>">
                <header><div><strong><?= $e($c['subject_title']) ?></strong> <?= pm_badge((string)$c['status']) ?>
                    <div class="hr-muted"><?= $e(['edit' => 'Change', 'add' => 'New line', 'remove' => 'Removal'][$c['action']] ?? 'Change') ?> in <?= $e($c['plan_title'] ?: 'KPI') ?>, asked by <?= $e($c['requester_name']) ?> on <?= $e(pm_date($c['requested_at'])) ?></div></div></header>
                <p><strong>Reason:</strong> <?= nl2br($e($c['reason'])) ?></p>
                <table class="table"><thead><tr><th>What</th><?php if ($c['action'] !== 'add'): ?><th>Before</th><?php endif; ?><th>After</th></tr></thead><tbody>
                    <?php foreach ($lines as [$label, $old, $new]): ?><tr><td><?= $e($label) ?></td><?php if ($c['action'] !== 'add'): ?><td><?= $e($old) ?></td><?php endif; ?><td><?= $e($new) ?></td></tr><?php endforeach; ?>
                </tbody></table>
                <?php if ($c['status'] === 'Pending' && pm_can_decide_change($conn, $c, $uid)): ?>
                    <form method="POST" action="plans" class="pm-decide"><?= csrf_field() ?><input type="hidden" name="action" value="decide_change"><input type="hidden" name="change_id" value="<?= (int)$c['change_id'] ?>">
                        <input name="comment" class="form-control" maxlength="2000" placeholder="Comment (needed to decline)" aria-label="Comment">
                        <button class="btn btn-primary" name="decision" value="Approved">Approve</button><button class="btn btn-danger" name="decision" value="Declined">Decline</button></form>
                <?php elseif ($c['status'] !== 'Pending'): ?>
                    <p class="hr-muted"><?= $e($c['status']) ?> by <?= $e($c['decider_name']) ?> on <?= $e(pm_date($c['decided_at'])) ?><?= $c['decision_note'] ? ': ' . $e($c['decision_note']) : '' ?></p>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
        </div>
        </div>
    </div>

<?php else: ?>
    <div class="card" data-tab-name="Plans">
        <div class="card-header"><h3><i class="fas <?= $views[$view][1] ?>" aria-hidden="true"></i> <?= $e($views[$view][0]) ?></h3>
            <form method="GET" action="plans" class="hr-inline"><input type="hidden" name="view" value="<?= $view ?>">
                <select name="year" class="form-control" aria-label="Year" onchange="this.form.submit()"><?php for ($y = (int)date('Y') + 2; $y >= 2024; $y--): ?><option<?= $y === $year ? ' selected' : '' ?>><?= $y ?></option><?php endfor; ?></select></form>
        </div>
        <div class="card-body">
            <?php if (!$list): ?>
                <div class="empty-state"><i class="fas <?= $views[$view][1] ?>" aria-hidden="true"></i><p>No plan for <?= $year ?> that you can open yet.</p></div>
            <?php else: ?>
            <div class="table-responsive"><table class="table table-stack">
                <thead><tr><th>Plan</th><th>Years</th><th>Lines</th><th>Progress <?= $year ?></th><th>Status</th><th>Actions</th></tr></thead><tbody>
                <?php foreach ($list as $p): ?><tr>
                    <td data-label="Plan"><a href="plans?plan=<?= (int)$p['plan_id'] ?>&year=<?= $year ?>"><strong><?= $e($p['title']) ?></strong></a></td>
                    <td data-label="Years"><?= $e($p['start_year'] === $p['end_year'] ? $p['start_year'] : $p['start_year'] . ' to ' . $p['end_year']) ?></td>
                    <td data-label="Lines"><?= (int)$p['item_count'] ?></td>
                    <td data-label="Progress" class="pm-progress"><div><?= $p['status'] === 'Approved' ? pm_meter(pm_plan_pct(pm_items($conn, (int)$p['plan_id']), $figures)) : '<span class="cell-muted">Starts after approval</span>' ?></div></td>
                    <td data-label="Status"><?= pm_badge((string)$p['status']) ?></td>
                    <td data-label="Actions"><a class="btn btn-sm" href="plans?plan=<?= (int)$p['plan_id'] ?>&year=<?= $year ?>"><i class="fas fa-eye" aria-hidden="true"></i> Open</a></td>
                </tr><?php endforeach; ?>
            </tbody></table></div>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($creatable): ?>
    <div class="card" data-tab-name="Start a plan">
        <div class="card-header"><h3><i class="fas fa-plus" aria-hidden="true"></i> Start a plan</h3></div>
        <div class="card-body"><form method="POST" action="plans" class="pm-start" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="action" value="create"><input type="hidden" name="plan_type" value="<?= $e($type) ?>">
            <?php if ($view === 'departmental'): ?><div class="form-group"><label for="nDept">Department</label><select id="nDept" name="department_id" class="form-control" required><?php foreach ($creatable as $d): ?><option value="<?= (int)$d['department_id'] ?>"><?= $e($d['department_name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
            <div class="form-group"><label for="nStart"><?= $view === 'strategic' ? 'First year' : 'Year' ?></label><input type="number" id="nStart" name="start_year" class="form-control" min="2020" max="<?= (int)date('Y') + 5 ?>" value="<?= max($year, 2027) ?>" required></div>
            <?php if ($view === 'strategic'): ?><div class="form-group"><label for="nEnd">Last year</label><input type="number" id="nEnd" name="end_year" class="form-control" min="2020" max="<?= (int)date('Y') + 14 ?>" value="<?= max($year, 2027) + 2 ?>" required></div><?php endif; ?>
            <div class="form-group pm-grow"><label for="nTitle">Title</label><input id="nTitle" name="title" class="form-control" maxlength="200" placeholder="Filled in for you when empty"></div>
            <div class="form-group pm-grow"><label for="nFile">Completed template (optional)</label><input type="file" id="nFile" name="plan_file" class="form-control" accept=".xlsx,.xls,.csv"></div>
            <button class="btn btn-primary">Create</button>
            <?php $first = max($year, 2027); ?><a class="btn" id="nTemplate" href="plans?view=<?= $view ?>&year=<?= $first ?>&end_year=<?= $first + 2 ?>&export=template"><i class="fas fa-download" aria-hidden="true"></i> Download template</a>
        </form>
        <p class="form-hint">Create the plan and type its lines, or download the template, fill it in and choose it here. The template has an example, and lists to choose from.</p>
        <script>
        // The template follows the years chosen in the form.
        document.getElementById('nTemplate').addEventListener('click', function () {
            const end = document.getElementById('nEnd');
            this.href = 'plans?view=<?= $view ?>&export=template&year=' + encodeURIComponent(document.getElementById('nStart').value) + (end ? '&end_year=' + encodeURIComponent(end.value) : '');
        });
        </script></div>
    </div>
    <?php endif; ?>
<?php endif; ?>
</div>
<?php include 'includes/page-tabs.php'; ?>
<?php include 'includes/footer.php'; ?>
