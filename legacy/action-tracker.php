<?php
declare(strict_types=1);

/* Management Action Tracker (includes/management-actions.php). ?id=N opens one action. */

$page_title = 'Action Tracker';
ob_start();
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/management-actions.php';
check_role(IMS_STAFF_ROLES);

$uid = (int)$_SESSION['user_id'];
$e = 'hr_h';
if (!ma_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="card"><div class="card-body"><div class="alert alert-warning">The action tracker is unavailable right now. Please try again later.</div></div></div>';
    include 'includes/footer.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $id = (int)($_POST['action_id'] ?? 0);
    $result = match ((string)($_POST['action'] ?? '')) {
        'save' => ma_save($conn, $_POST, $uid),
        'progress' => ma_progress($conn, $id, (string)($_POST['status'] ?? ''), (string)($_POST['note'] ?? ''), $uid),
        default => hr_result(false, 'Unknown action.'),
    };
    if (!$result['ok'] && ($_POST['action'] ?? '') === 'save') {
        $_SESSION['ma_old'] = array_diff_key($_POST, ['csrf_token' => 1]);
    }
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];
    header('Location: action-tracker' . ($id ? '?id=' . $id : ''), true, 303);
    exit;
}

$one = isset($_GET['id']) ? ma_action($conn, (int)$_GET['id']) : null;
if (isset($_GET['id']) && (!$one || !ma_can_read($conn, $one, $uid))) {
    $_SESSION['notification'] = ['message' => 'Action not found.', 'type' => 'danger'];
    header('Location: action-tracker');
    exit;
}
$manage = ma_can_manage();
$shows = ['open' => 'Open', 'overdue' => 'Overdue', 'soon' => 'Due in 7 days', 'mine' => 'Mine', 'done' => 'Closed', 'all' => 'All'];
$show = isset($shows[$_GET['show'] ?? '']) ? (string)$_GET['show'] : 'open';
$list = $one ? [] : ma_list($conn, $uid, $show);
$soon = fn($a) => !ma_is_overdue($a) && $a['due_date'] <= date('Y-m-d', strtotime('+7 days'));
if ($show === 'soon' || $show === 'mine') {
    $list = array_filter($list, $show === 'soon' ? $soon : fn($a) => (int)$a['owner_id'] === $uid);
}
$doneIn = $show === 'done' ? (int)($_GET['year'] ?? 0) : 0; // only what was done in that year
if ($doneIn) {
    $list = array_filter($list, fn($a) => $a['status'] === 'Done' && (int)substr((string)$a['closed_at'], 0, 4) === $doneIn);
}

if (!$one && ($_GET['export'] ?? '') !== '') {
    $rows = array_map(fn($a) => [(string)$a['title'], (string)$a['meeting'], pm_date($a['decided_on']), (string)$a['owner_name'], pm_date($a['due_date']) . ($a['due_date'] !== $a['first_due_date'] ? "\nFirst: " . pm_date($a['first_due_date']) : ''), ma_is_overdue($a) ? 'Overdue' : (string)$a['status'], (string)$a['latest_note']], $list);
    $head = ['Action', 'Decided in', 'Decided on', 'Owner', 'Deadline', 'Status', 'Latest note'];
    if ($_GET['export'] === 'pdf') {
        require_once __DIR__ . '/includes/performance-export.php';
        pmx_pdf('Management actions', $shows[$show] . ' actions on ' . date('j F Y'), $head, $rows, 'management-actions');
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="management-actions.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, $head);
    foreach ($rows as $r) {
        fputcsv($out, array_map(fn($c) => preg_match('/^[=+\-@\t\r]/', $c) && $c !== '-' ? "'" . $c : $c, $r));
    }
    exit;
}

$reports = mr_reports_of($conn, $uid);
$owners = array_filter(hr_staff_users($conn), fn($s) => $manage || in_array((int)$s['user_id'], $reports, true));
$mayAssign = $one ? ma_can_assign($conn, (int)$one['owner_id'], $uid) : (bool)$owners;
$form = $_SESSION['ma_old'] ?? null;
unset($_SESSION['ma_old']);
$reopenForm = $form !== null;
$form ??= $one ?? ['priority' => 'Normal', 'decided_on' => date('Y-m-d')];
$items = [];
if ($mayAssign) {
    $items = hr_rows($conn, "SELECT i.item_id, i.code, i.title, p.title AS plan_title FROM pm_items i JOIN pm_plans p ON p.plan_id = i.plan_id
        WHERE p.status = 'Approved' AND p.plan_type = 'Organizational' AND i.removed_at IS NULL AND p.start_year >= YEAR(CURDATE()) - 1 ORDER BY p.start_year DESC, i.code, i.item_id");
}
$all = $one ? [] : ma_list($conn, $uid, 'open');

include 'includes/header.php';
require_once __DIR__ . '/includes/event-summary.php'; // evs_stat_card()
$badge = fn(array $a) => ma_is_overdue($a) ? '<span class="badge badge-danger">Overdue</span>' : '<span class="badge ' . MA_STATUSES[$a['status']] . '">' . $e($a['status']) . '</span>';
?>
<link rel="stylesheet" href="css/hr.css">
<link rel="stylesheet" href="css/performance.css?v=2">
<div class="page-stack" data-tab-group="action-<?= (int)($one['action_id'] ?? 0) ?>">
    <div class="page-hero"><div><h1><i class="fas fa-list-check" aria-hidden="true"></i> Management Action Tracker</h1><p>Decisions, who carries them out, and by when.</p></div>
        <div class="hero-actions">
        <?php if ($one): ?><a class="btn" href="action-tracker"><i class="fas fa-arrow-left" aria-hidden="true"></i> All actions</a><?php else: ?>
            <a class="btn" href="action-tracker?show=<?= $show . ($doneIn ? "&year=$doneIn" : '') ?>&export=csv"><i class="fas fa-file-csv" aria-hidden="true"></i> CSV</a><a class="btn" href="action-tracker?show=<?= $show . ($doneIn ? "&year=$doneIn" : '') ?>&export=pdf"><i class="fas fa-file-pdf" aria-hidden="true"></i> PDF</a>
        <?php endif; ?>
        <?php if ($mayAssign && (!$one || ma_is_open($one))): ?><button type="button" class="btn" onclick="openModal('maForm')"><i class="fas <?= $one ? 'fa-pen' : 'fa-plus' ?>" aria-hidden="true"></i> <?= $one ? 'Edit' : 'New action' ?></button><?php endif; ?>
        </div></div>

<?php if ($one): ?>
    <div class="card" data-tab-name="Action"><div class="card-header"><h3><?= $e($one['title']) ?></h3><?= $badge($one) ?></div><div class="card-body">
        <p class="hr-muted">Owner: <?= $e($one['owner_name']) ?> | Due <?= $e(pm_date($one['due_date'])) ?><?= $one['due_date'] !== $one['first_due_date'] ? ' (first deadline ' . $e(pm_date($one['first_due_date'])) . ')' : '' ?> | Priority: <?= $e($one['priority']) ?> | Recorded by <?= $e($one['creator_name']) ?></p>
        <?php if ($one['meeting'] || $one['decided_on']): ?><p><strong>Decided:</strong> <?= $e(trim($one['meeting'] . ($one['decided_on'] ? ', ' . pm_date($one['decided_on']) : ''), ', ')) ?></p><?php endif; ?>
        <?php if ($one['plan_item_id']): ?><p><strong>Supports:</strong> <?= $e(trim($one['item_code'] . ' ' . $one['item_title'])) ?></p><?php endif; ?>
        <?php if ($one['details']): ?><p class="pm-text"><?= $e($one['details']) ?></p><?php endif; ?>
        <?php if ($mayAssign || ((int)$one['owner_id'] === $uid && ma_is_open($one))): ?>
        <form method="POST" action="action-tracker" class="pm-start"><?= csrf_field() ?><input type="hidden" name="action" value="progress"><input type="hidden" name="action_id" value="<?= (int)$one['action_id'] ?>">
            <div class="form-group"><label for="maStatus">Status</label><select id="maStatus" name="status" class="form-control"><?php foreach (array_keys(MA_STATUSES) as $s): if ($s !== 'Cancelled' || $mayAssign): ?><option<?= $s === $one['status'] ? ' selected' : '' ?>><?= $s ?></option><?php endif; endforeach; ?></select></div>
            <div class="form-group pm-grow"><label for="maNote" class="required">What has been done</label><input id="maNote" name="note" class="form-control" maxlength="2000" required></div>
            <button class="btn btn-primary">Save</button></form>
        <?php endif; ?></div></div>
    <div class="card" data-tab-name="History"><div class="card-header"><h3><i class="fas fa-clock-rotate-left" aria-hidden="true"></i> History</h3></div><div class="card-body"><ul class="pm-log">
        <?php foreach (pm_history($conn, 'action', (int)$one['action_id']) as $h): ?><li><strong><?= $e($h['action']) ?></strong> by <?= $e($h['actor_name']) ?> <span class="hr-muted"><?= $e(date('j M Y, H:i', (int)strtotime($h['created_at']))) ?></span><?= $h['note'] ? '<div class="pm-text">' . $e($h['note']) . '</div>' : '' ?></li><?php endforeach; ?></ul></div></div>
<?php else: ?>
    <div class="stats-grid"><?= evs_stat_card('fa-list-check', 'blue', 'Open', count($all), '', '', 'action-tracker?show=open') ?><?= evs_stat_card('fa-clock', 'red', 'Overdue', count(array_filter($all, 'ma_is_overdue')), '', '', 'action-tracker?show=overdue') ?><?= evs_stat_card('fa-calendar-day', 'amber', 'Due in 7 days', count(array_filter($all, $soon)), '', '', 'action-tracker?show=soon') ?><?= evs_stat_card('fa-user', 'primary', 'Mine', count(array_filter($all, fn($a) => (int)$a['owner_id'] === $uid)), '', '', 'action-tracker?show=mine') ?></div>
    <div class="card hr-tabbar"><nav class="tab-nav" aria-label="Show"><?php foreach ($shows as $k => $label): ?><a class="tab-btn<?= $k === $show ? ' active' : '' ?>" href="action-tracker?show=<?= $k ?>"><?= $label ?></a><?php endforeach; ?></nav></div>
    <div class="card"><div class="card-body"><?= $doneIn ? pm_showing("actions done in $doneIn", count($list), 'action-tracker?show=done') : '' ?><?php if (!$list): ?><div class="empty-state"><i class="fas fa-list-check" aria-hidden="true"></i><p>No actions here.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Action</th><th>Decided in</th><th>Owner</th><th>Deadline</th><th>Status</th><th>Actions</th></tr></thead><tbody>
        <?php foreach ($list as $a): ?><tr>
            <td data-label="Action"><div><a href="action-tracker?id=<?= (int)$a['action_id'] ?>"><strong><?= $e($a['title']) ?></strong></a><?php if ($a['priority'] === 'High'): ?> <span class="badge badge-warning">High priority</span><?php endif; ?><?= $a['latest_note'] ? '<div class="hr-muted">' . $e(mb_strimwidth($a['latest_note'], 0, 140, '...')) . '</div>' : '' ?></div></td>
            <td data-label="Decided in"><?= $e($a['meeting'] ?: '-') ?></td><td data-label="Owner"><?= $e($a['owner_name']) ?></td><td data-label="Deadline"><?= $e(pm_date($a['due_date'])) ?></td><td data-label="Status"><?= $badge($a) ?></td>
            <td data-label="Actions"><a class="btn btn-sm" href="action-tracker?id=<?= (int)$a['action_id'] ?>">Open</a></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>
<?php endif; ?>

<?php if ($mayAssign): ?>
    <div id="maForm" class="modal" role="dialog" aria-modal="true" aria-labelledby="maFormTitle" aria-hidden="true"><div class="modal-content pm-modal">
        <div class="modal-header"><h3 id="maFormTitle"><?= $one ? 'Edit action' : 'New action' ?></h3><button type="button" class="modal-close" data-close aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="action-tracker"><div class="modal-body"><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="action_id" value="<?= (int)($one['action_id'] ?? 0) ?>">
            <div class="hr-form-grid">
                <div class="form-group is-wide"><label for="fTitle" class="required">Action</label><input id="fTitle" name="title" class="form-control" maxlength="300" value="<?= $e($form['title'] ?? '') ?>" required></div>
                <div class="form-group"><label for="fOwner" class="required">Owner</label><select id="fOwner" name="owner_id" class="form-control" required><option value="">Choose</option><?php foreach ($owners as $s): ?><option value="<?= (int)$s['user_id'] ?>"<?= (int)$s['user_id'] === (int)($form['owner_id'] ?? 0) ? ' selected' : '' ?>><?= $e($s['full_name']) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label for="fDue" class="required">Deadline</label><input type="date" id="fDue" name="due_date" class="form-control" value="<?= $e($form['due_date'] ?? '') ?>" required></div>
                <div class="form-group"><label for="fMeeting">Decided in</label><input id="fMeeting" name="meeting" class="form-control" maxlength="200" placeholder="e.g. Management meeting" value="<?= $e($form['meeting'] ?? '') ?>"></div>
                <div class="form-group"><label for="fOn">Decided on</label><input type="date" id="fOn" name="decided_on" class="form-control" value="<?= $e($form['decided_on'] ?? '') ?>"></div>
                <div class="form-group"><label for="fPriority">Priority</label><select id="fPriority" name="priority" class="form-control"><?php foreach (MA_PRIORITIES as $p): ?><option<?= $p === ($form['priority'] ?? 'Normal') ? ' selected' : '' ?>><?= $p ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label for="fItem">Supports</label><select id="fItem" name="plan_item_id" class="form-control"><option value="0">Not linked</option><?php foreach ($items as $i): ?><option value="<?= (int)$i['item_id'] ?>"<?= (int)$i['item_id'] === (int)($form['plan_item_id'] ?? 0) ? ' selected' : '' ?>><?= $e(trim($i['code'] . ' ' . $i['title'])) ?></option><?php endforeach; ?></select></div>
                <div class="form-group is-wide"><label for="fDetails">Details</label><textarea id="fDetails" name="details" class="form-control" rows="3" maxlength="5000"><?= $e($form['details'] ?? '') ?></textarea></div>
                <?php if ($one): ?><div class="form-group is-wide"><label for="fReason">Reason, when the deadline changes</label><input id="fReason" name="reason" class="form-control" maxlength="1000" value="<?= $e($form['reason'] ?? '') ?>"></div><?php endif; ?>
            </div></div><div class="modal-footer"><button type="button" class="btn" data-close>Cancel</button><button class="btn btn-primary">Save</button></div></form></div></div>
    <script src="js/performance.js"></script>
    <?php if ($reopenForm): ?><script>window.addEventListener('load', () => openModal('maForm'));</script><?php endif; ?>
<?php endif; ?>
</div>
<?php include 'includes/page-tabs.php'; ?>
<?php include 'includes/footer.php'; ?>
