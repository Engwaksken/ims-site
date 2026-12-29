<?php
declare(strict_types=1);

/* Fundraising pipeline, risk register and monthly finance figures, for the dashboards (includes/org-dashboards.php). */

$page_title = 'Organization Figures';
ob_start();
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/org-dashboards.php';
check_role(IMS_STAFF_ROLES);

$uid = (int)$_SESSION['user_id'];
$e = 'hr_h';
$tabs = array_filter(OD_TABS, 'od_can_view', ARRAY_FILTER_USE_KEY);
if (!$tabs) {
    $_SESSION['notification'] = ['message' => 'You do not have access to that page.', 'type' => 'danger'];
    header('Location: dashboard');
    exit;
}
if (!od_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="card"><div class="card-body"><div class="alert alert-warning">These figures are unavailable right now. Please try again later.</div></div></div>';
    include 'includes/footer.php';
    exit;
}
$wanted = (string)($_POST['tab'] ?? $_GET['tab'] ?? '');
$tab = isset($tabs[$wanted]) ? $wanted : (string)array_key_first($tabs);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $result = match ((string)($_POST['action'] ?? '')) {
        'save' => od_save($conn, $tab, $_POST, $uid),
        'check' => od_decide($conn, $tab, (int)($_POST['id'] ?? 0), (int)($_POST['version'] ?? -1), ($_POST['answer'] ?? '') === 'yes', is_string($_POST['note'] ?? null) ? $_POST['note'] : '', $uid),
        'remove' => od_remove($conn, $tab, (int)($_POST['id'] ?? 0), $uid),
        default => hr_result(false, 'Unknown action.'),
    };
    if (!$result['ok'] && ($_POST['action'] ?? '') === 'save') {
        $_SESSION['od_old'] = array_diff_key($_POST, ['csrf_token' => 1]);
    }
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];
    header('Location: organization-figures?tab=' . $tab, true, 303);
    exit;
}

$rows = od_records($conn, $tab);
$checks = od_checks($conn, $tab);
$edit = od_can_edit($tab);
$check = od_can_check($tab);
$enter = od_people($conn, $tab, 'edit');
$second = od_people($conn, $tab, 'check');
// Lines nobody but the one who entered them could check.
$stuck = $enter && !array_filter($enter, fn($p) => array_diff(array_column($second, 'user_id'), [$p['user_id']]));
// Only the lines behind one figure of the dashboards.
$only = '';
$inYear = max(0, (int)($_GET['year'] ?? 0));
$found = $rows;
$counted = isset($_GET['stage']) || isset($_GET['level']) || $inYear ? od_checked($conn, $tab) : []; // what the dashboards count
if ($tab === 'funding' && in_array($_GET['stage'] ?? '', OD_STAGES, true)) {
    $only = 'stage ' . $_GET['stage'] . ($inYear ? " in $inYear" : '');
    $found = array_filter($counted, fn($r) => $r['stage'] === $_GET['stage'] && (!$inYear || str_starts_with((string)$r['decision_on'], (string)$inYear)));
} elseif ($tab === 'risks' && in_array($_GET['level'] ?? '', ['High', 'Medium', 'Low'], true)) {
    $only = 'open risks, ' . strtolower((string)$_GET['level']) . ' level';
    $found = array_filter($counted, fn($r) => $r['status'] === 'Open' && od_risk_level($r) === $_GET['level']);
} elseif ($tab === 'finance' && $inYear) {
    $only = "months of $inYear";
    $found = array_filter($counted, fn($r) => str_starts_with($r['period'], (string)$inYear));
}
$old = $_SESSION['od_old'] ?? null;
unset($_SESSION['od_old']);
$form = $old;
if (!$form && $edit && isset($_GET['edit'])) {
    $form = array_values(array_filter($rows, fn($r) => (int)$r['id'] === (int)$_GET['edit']))[0] ?? null;
}
$v = fn(string $k, string $default = '') => $e($form[$k] ?? $default);
$option = fn(array $list, string $k, string $default = '') => implode('', array_map(fn($o) => '<option' . ((string)($form[$k] ?? $default) === (string)$o ? ' selected' : '') . '>' . $e($o) . '</option>', $list));
$staff = $edit && $tab !== 'finance' ? hr_staff_users($conn) : [];
$number = fn(string $k) => $form && is_numeric($form[$k] ?? null) ? $e(pm_num($form[$k])) : $v($k);

include 'includes/header.php';
?>
<link rel="stylesheet" href="css/hr.css">
<link rel="stylesheet" href="css/performance.css?v=2">
<div class="page-stack" data-tab-group="figures" data-tab-open="<?= $form ? 'Add or change' : 'List' ?>">
    <div class="page-hero"><div><h1><i class="fas fa-building-columns" aria-hidden="true"></i> Organization Figures</h1><p>Fundraising, risks and finance figures for the Executive Director and Board dashboards. A figure counts after a second person checks it.</p></div></div>
    <div class="card hr-tabbar"><nav class="tab-nav" aria-label="Figures"><?php foreach ($tabs as $k => [$label, $icon]): ?><a class="tab-btn<?= $k === $tab ? ' active' : '' ?>" href="organization-figures?tab=<?= $k ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $label ?></a><?php endforeach; ?></nav></div>

    <div class="card" data-tab-name="List"><div class="card-body"><?= $only !== '' ? pm_showing($only, count($found), "organization-figures?tab=$tab") : '' ?><?php if (!$found): ?><div class="empty-state"><i class="fas <?= $tabs[$tab][1] ?>" aria-hidden="true"></i><p><?= $only === '' ? 'Nothing recorded yet.' : 'Nothing here.' ?></p></div><?php else:
        $head = ['funding' => ['Funder', 'For', 'Amount', 'Stage', 'Decision', 'Responsible'], 'risks' => ['Risk', 'Area', 'Level', 'What we do about it', 'Next review', 'Responsible'], 'finance' => ['Month', 'Income', 'Spending', 'Reserves', 'Note']][$tab]; ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><?php foreach ($head as $h): ?><th><?= $h ?></th><?php endforeach; ?><?php if ($only === ''): ?><th>Second check</th><?php if ($edit || $check): ?><th>Actions</th><?php endif; ?><?php endif; ?></tr></thead><tbody>
        <?php foreach ($found as $r):
            $level = $tab === 'risks' ? od_risk_level($r) : '';
            $cells = match ($tab) {
                'funding' => ['<strong>' . $e($r['funder']) . '</strong>', $e($r['title']), $e(od_money((float)$r['amount'], $r['currency'])), '<span class="badge ' . (['Won' => 'badge-success', 'Lost' => 'badge-secondary'][$r['stage']] ?? 'badge-info') . '">' . $e($r['stage']) . '</span>', $e(pm_date($r['decision_on'])), $e($r['owner_name'] ?: '-')],
                'risks' => ['<strong>' . $e($r['title']) . '</strong>', $e($r['area']), $r['status'] === 'Closed' ? '<span class="badge badge-secondary">Closed</span>' : '<span class="badge ' . ['High' => 'badge-danger', 'Medium' => 'badge-warning', 'Low' => 'badge-success'][$level] . '">' . $level . '</span>', nl2br($e($r['mitigation'] ?: '-')), $e(pm_date($r['review_on'])), $e($r['owner_name'] ?: '-')],
                default => ['<strong>' . $e(date('F Y', (int)strtotime($r['period'] . '-01'))) . '</strong>', $e(od_money((float)$r['income'], $r['currency'])), $e(od_money((float)$r['spending'], $r['currency'])), $e(od_money($r['reserves'] === null ? null : (float)$r['reserves'], $r['currency'])), $e($r['note'] ?: '-')],
            }; ?><tr><?php foreach ($cells as $n => $cell): ?><td data-label="<?= $head[$n] ?>"><?= $cell ?></td><?php endforeach; ?>
            <?php if ($only === ''): $c = $checks[$r['id']] ?? ['state' => 'Waiting', 'removing' => 0, 'version' => 0, 'entered_by' => null, 'entered_name' => null, 'checked_values' => null, 'note' => null];
                $was = $c['state'] !== 'Checked' && !(int)$c['removing'] && $c['checked_values'] ? od_differences((array)json_decode((string)$c['checked_values'], true), array_diff_key($r, ['owner_name' => 1, 'id' => 1])) : []; ?>
            <td data-label="Second check"><div><?= match (true) { (int)$c['removing'] === 1 => '<span class="badge badge-warning">Removal waiting</span>', $c['state'] === 'Checked' => '<span class="badge badge-success">Checked</span>', $c['state'] === 'Returned' => '<span class="badge badge-danger">Sent back</span>', default => '<span class="badge badge-warning">Waiting</span>' } ?>
                <div class="hr-muted"><?= $e(implode('. ', array_filter([$c['entered_name'] ? 'By ' . $c['entered_name'] : '', $c['state'] === 'Checked' && !empty($c['checked_name']) ? 'Checked by ' . $c['checked_name'] . ', ' . pm_date(substr((string)$c['checked_at'], 0, 10)) : '', $was ? 'The dashboards still use the last checked values: ' . implode(', ', $was) : '', (string)$c['note']]))) ?></div></div></td>
            <?php if ($edit || $check): ?><td data-label="Actions"><div class="actions"><?php if ($check && $c['state'] === 'Waiting' && (int)$c['entered_by'] !== $uid): ?><form method="POST" action="organization-figures"><?= csrf_field() ?><input type="hidden" name="action" value="check"><input type="hidden" name="answer" value="yes"><input type="hidden" name="tab" value="<?= $tab ?>"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="version" value="<?= (int)$c['version'] ?>"><button class="btn btn-sm btn-primary"><?= (int)$c['removing'] ? 'Agree to remove' : 'Approve' ?></button></form><button type="button" class="btn btn-sm" data-return="<?= (int)$r['id'] ?>" data-version="<?= (int)$c['version'] ?>">Send back</button><?php endif; ?><?php if ($edit): ?><a class="btn btn-sm" href="organization-figures?tab=<?= $tab ?>&edit=<?= (int)$r['id'] ?>#form">Edit</a><form method="POST" action="organization-figures" data-confirm="Remove this line from the figures?" data-confirm-title="Remove" data-confirm-ok="Remove"><?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="tab" value="<?= $tab ?>"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm btn-danger">Remove</button></form><?php endif; ?></div></td><?php endif; ?><?php endif; ?></tr>
        <?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>

    <div class="card" data-tab-name="Who does this"><div class="card-body">
        <?php if (!$enter): ?><div class="alert alert-warning">Nobody can enter these figures yet. An administrator gives someone the role <?= $e(implode(' or ', OD_ACCESS[$tab]['edit'][1])) ?> under Users.</div><?php endif; ?>
        <?php if (!$second || $stuck): ?><div class="alert alert-warning">There is no second person to check these figures. An administrator gives someone else the role <?= $e(implode(' or ', OD_ACCESS[$tab]['check'][1])) ?> under Users.</div><?php endif; ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Step</th><th>People</th></tr></thead><tbody>
            <tr><td data-label="Step"><strong>Enter and correct</strong></td><td data-label="People"><?= $e(implode(', ', array_column($enter, 'full_name')) ?: 'Nobody yet') ?></td></tr>
            <tr><td data-label="Step"><strong>Check</strong></td><td data-label="People"><?= $e(implode(', ', array_column($second, 'full_name')) ?: 'Nobody yet') ?></td></tr></tbody></table></div>
        <p class="hr-muted">Nobody can check their own entry. Every entry, change and check is kept with the name and time. Access follows roles and is changed under Role Permissions.</p></div></div>

    <?php if ($edit): ?>
    <div class="card" id="form" data-tab-name="Add or change"><div class="card-header"><h3><?= !empty($form['id']) ? 'Change' : 'Add' ?></h3></div><div class="card-body">
        <form method="POST" action="organization-figures"><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="tab" value="<?= $tab ?>"><input type="hidden" name="id" value="<?= (int)($form['id'] ?? 0) ?>">
        <div class="hr-form-grid">
        <?php if ($tab === 'funding'): ?>
            <div class="form-group"><label for="funder" class="required">Funder</label><input id="funder" name="funder" class="form-control" maxlength="200" value="<?= $v('funder') ?>" required></div>
            <div class="form-group"><label for="title" class="required">For</label><input id="title" name="title" class="form-control" maxlength="300" value="<?= $v('title') ?>" required></div>
            <div class="form-group"><label for="amount" class="required">Amount</label><div class="pm-money"><select name="currency" class="form-control" aria-label="Currency"><?= $option(['UGX', 'USD'], 'currency') ?></select><input id="amount" name="amount" class="form-control" inputmode="decimal" value="<?= $number('amount') ?>" required></div></div>
            <div class="form-group"><label for="stage">Stage</label><select id="stage" name="stage" class="form-control"><?= $option(OD_STAGES, 'stage') ?></select></div>
            <div class="form-group"><label for="decision_on">Decision expected or made on</label><input type="date" id="decision_on" name="decision_on" class="form-control" value="<?= $v('decision_on') ?>"></div>
        <?php elseif ($tab === 'risks'): ?>
            <div class="form-group is-wide"><label for="title" class="required">Risk</label><input id="title" name="title" class="form-control" maxlength="300" value="<?= $v('title') ?>" required><p class="form-hint">The Board sees the risk and the answer to it. Do not name staff, or anyone in a safeguarding case.</p></div>
            <div class="form-group"><label for="area">Area</label><select id="area" name="area" class="form-control"><?= $option(OD_RISK_AREAS, 'area') ?></select></div>
            <div class="form-group"><label for="likelihood">How likely (1 to 5)</label><select id="likelihood" name="likelihood" class="form-control"><?= $option([1, 2, 3, 4, 5], 'likelihood', '3') ?></select></div>
            <div class="form-group"><label for="impact">How serious (1 to 5)</label><select id="impact" name="impact" class="form-control"><?= $option([1, 2, 3, 4, 5], 'impact', '3') ?></select></div>
            <div class="form-group"><label for="status">Status</label><select id="status" name="status" class="form-control"><?= $option(['Open', 'Closed'], 'status') ?></select></div>
            <div class="form-group"><label for="review_on">Next review</label><input type="date" id="review_on" name="review_on" class="form-control" value="<?= $v('review_on') ?>"></div>
            <div class="form-group is-wide"><label for="mitigation">What we do about it</label><textarea id="mitigation" name="mitigation" class="form-control" rows="2" maxlength="5000"><?= $v('mitigation') ?></textarea></div>
        <?php else: ?>
            <div class="form-group"><label for="period" class="required">Month</label><input type="month" id="period" name="period" class="form-control" max="<?= date('Y-m') ?>" value="<?= $v('period') ?>" required></div>
            <div class="form-group"><label for="currency">Currency</label><select id="currency" name="currency" class="form-control"><?= $option(['UGX', 'USD'], 'currency') ?></select></div>
            <div class="form-group"><label for="income" class="required">Income in the month</label><input id="income" name="income" class="form-control" inputmode="decimal" value="<?= $number('income') ?>" required></div>
            <div class="form-group"><label for="spending" class="required">Spending in the month</label><input id="spending" name="spending" class="form-control" inputmode="decimal" value="<?= $number('spending') ?>" required></div>
            <div class="form-group"><label for="reserves">Reserves at the end of the month</label><input id="reserves" name="reserves" class="form-control" inputmode="decimal" value="<?= $number('reserves') ?>"></div>
        <?php endif; ?>
        <?php if ($tab !== 'finance'): ?><div class="form-group"><label for="owner">Responsible person</label><select id="owner" name="owner_id" class="form-control"><option value="0">Nobody yet</option><?php foreach ($staff as $s): ?><option value="<?= (int)$s['user_id'] ?>"<?= (int)$s['user_id'] === (int)($form['owner_id'] ?? 0) ? ' selected' : '' ?>><?= $e($s['full_name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($tab !== 'risks'): ?><div class="form-group is-wide"><label for="note">Note</label><input id="note" name="note" class="form-control" maxlength="2000" value="<?= $v('note') ?>"></div><?php endif; ?>
        </div><div class="actions"><button class="btn btn-primary">Save</button><?php if ($form): ?><a class="btn" href="organization-figures?tab=<?= $tab ?>">Cancel</a><?php endif; ?></div></form></div></div>
    <?php endif; ?>
    <?php if ($check): ?><div id="odReturn" class="modal" role="dialog" aria-modal="true" aria-labelledby="odReturnTitle" aria-hidden="true"><div class="modal-content">
        <div class="modal-header"><h3 id="odReturnTitle">Send back</h3><button type="button" class="modal-close" data-close aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="organization-figures"><div class="modal-body"><?= csrf_field() ?><input type="hidden" name="action" value="check"><input type="hidden" name="answer" value="no"><input type="hidden" name="tab" value="<?= $tab ?>"><input type="hidden" name="id"><input type="hidden" name="version">
            <div class="form-group"><label for="odNote" class="required">What needs to be corrected?</label><textarea id="odNote" name="note" class="form-control" rows="3" maxlength="500" required></textarea></div></div>
        <div class="modal-footer"><button type="button" class="btn" data-close>Cancel</button><button class="btn btn-primary">Send back</button></div></form></div></div>
    <script>
    document.addEventListener('click', function (ev) {
        var b = ev.target.closest('[data-return]'), form = document.querySelector('#odReturn form');
        if (b) { form.elements.id.value = b.dataset.return; form.elements.version.value = b.dataset.version; openModal('odReturn'); }
        if (ev.target.closest('#odReturn [data-close]')) { closeModal('odReturn'); }
    });
    </script><?php endif; ?>
</div>
<?php include 'includes/page-tabs.php'; ?>
<?php include 'includes/footer.php'; ?>
