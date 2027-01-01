<?php
declare(strict_types=1);

/*
| Staff Refunds: claim back money spent on official work.
|   staff-refunds                 my refunds; Finance and the ED also get "Sent by staff"
|   staff-refunds?new=1           new claim        ?edit=ID   draft or returned claim
|   staff-refunds?id=ID           one claim: expenses, receipts, approval, payment, internal discussion
|   staff-refunds?pdf=ID          the claim as PDF (never holds the internal discussion)
|   staff-refunds?export=csv|xlsx|pdf
| Rules: includes/staff-refunds.php and includes/finance-approvals.php.
*/

$page_title = 'Staff Refunds';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/staff-refunds.php';
require_once __DIR__ . '/includes/event-summary.php'; // evs_stat_card
check_role(IMS_STAFF_ROLES);

$uid = (int)($_SESSION['user_id'] ?? 0);
$e = 'hr_h';
$day = static fn($v): string => $v ? date('j M Y', (int)strtotime((string)$v)) : '-';

if (!rfd_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="alert alert-warning">Staff refunds are unavailable: the database tables could not be created. Ask an Administrator to run database/migrations/2027_01_01_staff_refunds.sql.</div>';
    include 'includes/footer.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    $result = match ($action) {
        'save', 'send' => rfd_save($conn, $uid, $id, $_POST, $action === 'send'),
        'cancel' => rfd_cancel($conn, $uid, $id),
        'decide' => fap_decide($conn, $uid, 'refund', $id, (int)($_POST['version'] ?? 0), (string)($_POST['status'] ?? ''), (string)($_POST['decision'] ?? ''), (string)($_POST['comments'] ?? '')),
        'check' => rfd_check_receipt($conn, $uid, (int)($_POST['receipt_id'] ?? 0), $_POST),
        'read_again' => rfd_ai_again($conn, $uid, (int)($_POST['receipt_id'] ?? 0)),
        'pay' => rfd_pay($conn, $uid, $id, $_POST),
        'reverse' => rfd_reverse($conn, $uid, (int)($_POST['payment_id'] ?? 0), (string)($_POST['reason'] ?? '')),
        'send_back' => rfd_send_back($conn, $uid, $id, (string)($_POST['reason'] ?? '')),
        default => hr_result(false, 'Unknown action.'),
    };
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];
    $saved = (int)($result['id'] ?? $id);
    if (in_array($action, ['save', 'send'], true) && !$result['ok']) {
        $_SESSION['rfd_old'] = array_diff_key($_POST, ['csrf_token' => 1]); // what was typed comes back; files have to be chosen again
        $to = $saved ? "staff-refunds?edit=$saved" : 'staff-refunds?new=1';
    } else {
        $to = ($action === 'cancel' && $result['ok']) || !$saved ? 'staff-refunds' : ($action === 'save' ? "staff-refunds?edit=$saved" : "staff-refunds?id=$saved" . (in_array($action, ['check', 'read_again'], true) ? '#receipts' : ''));
    }
    header('Location: ' . $to, true, 303);
    exit;
}

$old = $_SESSION['rfd_old'] ?? null;
unset($_SESSION['rfd_old']);
$member = fap_is_member($conn, $uid);

$r = null;
$wanted = (int)($_GET['id'] ?? $_GET['edit'] ?? $_GET['pdf'] ?? 0);
if ($wanted > 0) {
    $r = rfd_find($conn, $wanted);
    if (!$r || !rfd_can_view($conn, $r, $uid) || (isset($_GET['edit']) && !rfd_can_edit($r, $uid))) {
        $_SESSION['notification'] = ['message' => 'Refund not found, or it can no longer be edited.', 'type' => 'warning'];
        header('Location: staff-refunds', true, 303);
        exit;
    }
}
$formOpen = isset($_GET['new']) || isset($_GET['edit']);

if (isset($_GET['pdf']) && $r) {
    $gate = fap_gate($conn, 'refund', (int)$r['refund_id']);
    $rows = array_map(static fn(array $i): array => [(string)$i['line_no'], $i['description'], $i['category'], $i['supplier'], $i['expense_date'] ? date('j M Y', (int)strtotime($i['expense_date'])) : '', fap_money($i['amount'], (string)$r['currency'])], rfd_items($conn, (int)$r['refund_id']));
    $intro = '';
    foreach (['Staff' => $r['staff_name'] . ($r['staff_no'] !== '' ? " (staff number {$r['staff_no']})" : ''), 'Entered by' => $r['prepared_by'] ? fap_user_name($conn, (int)$r['prepared_by']) : '', 'Department' => $r['department'], 'Purpose' => $r['purpose'], 'Activity' => trim($r['entity_name'] . ' ' . $r['activity']), 'Budget line or cost centre' => trim($r['budget_line'] . ' ' . $r['cost_centre']),
        'Total spent' => fap_money($r['total_spent'], (string)$r['currency']), 'Amount requested' => fap_money($r['amount_requested'], (string)$r['currency']), 'Reason for a partial claim' => $r['partial_reason'], 'Amount paid' => fap_money($r['amount_paid'], (string)$r['currency'])] as $k => $v) {
        $intro .= trim((string)$v) === '' ? '' : '<p><strong>' . $e($k) . ':</strong> ' . $e($v) . '</p>';
    }
    foreach ($gate ? fap_actions($conn, (int)$gate['gate_id']) : [] as $a) {
        $intro .= (int)$a['version'] === (int)$gate['version'] ? '<p>' . $e($a['action'] . ' by ' . $a['user_name'] . ' (' . $a['acted_as'] . ') on ' . date('j M Y, H:i', (int)strtotime($a['created_at']))) . '</p>' : '';
    }
    require_once __DIR__ . '/includes/performance-export.php';
    pmx_pdf('Staff refund ' . $r['ref_no'], rfd_state($r, $gate['status'] ?? null)[0], ['Line', 'Description', 'Category', 'Supplier', 'Date', 'Amount'], $rows, (string)$r['ref_no'], $intro);
}

// Lists
$view = $member && ($_GET['view'] ?? '') === 'all' ? 'all' : 'mine';
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
$statuses = ['Draft' => 'Draft', 'Accountant' => 'Accountant review', 'Head' => 'Financial approval', 'Executive' => 'ED authorisation', 'Authorized' => 'Authorised, to be paid', 'Part Paid' => 'Partly paid', 'Paid' => 'Paid', 'Returned' => 'Returned', 'Rejected' => 'Rejected', 'Cancelled' => 'Cancelled'];
$status = isset($statuses[$_GET['status'] ?? '']) ? (string)$_GET['status'] : '';
$rows = !$r && !$formOpen ? rfd_list($conn, $uid, $view === 'mine', $q, $status) : [];
if (isset($_GET['export']) && !$r) {
    fap_export((string)$_GET['export'], $view === 'mine' ? 'My refunds' : 'Staff refunds', date('j M Y'), ['Reference', 'Staff', 'Department', 'Purpose', 'Sent', 'Currency', 'Total spent', 'Requested', 'Paid', 'Status'],
        array_map(static fn(array $x): array => [$x['ref_no'], $x['staff_name'], $x['department'], $x['purpose'], substr((string)$x['submitted_at'], 0, 10), $x['currency'], $x['total_spent'], $x['amount_requested'], $x['amount_paid'], rfd_state($x, $x['stage'])[0]], $rows), 'staff-refunds-' . date('Y-m-d'));
}

include 'includes/header.php';
?>
<style>
.rfd-line{border:1px solid var(--border,#e2e8f0);border-radius:10px;padding:14px;margin-bottom:12px}
.rfd-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(190px,100%),1fr));gap:0 14px}
.rfd-grid .is-wide{grid-column:1/-1}
.rfd-line-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:8px}
.rfd-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.rfd-actions form{margin:0}
.rfd-receipt{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(320px,100%),1fr));gap:18px;border:1px solid var(--border,#e2e8f0);border-radius:10px;padding:14px;margin-bottom:14px}
.rfd-receipt iframe,.rfd-receipt img{width:100%;height:460px;object-fit:contain;border:1px solid var(--border,#e2e8f0);border-radius:8px;background:#f8fafc}
.rfd-num{text-align:right;white-space:nowrap}
</style>
<div class="page-stack">
    <div class="page-hero">
        <div><h1><i class="fas fa-hand-holding-dollar" aria-hidden="true"></i> Staff Refunds</h1><p>Claim back money you spent on official work. Every expense needs a receipt.</p></div>
        <div class="hero-actions">
            <?php if ($r || $formOpen): ?><a class="btn" href="staff-refunds"><i class="fas fa-arrow-left" aria-hidden="true"></i> All refunds</a><?php endif; ?>
            <?php if ($member): ?><a class="btn" href="finance-approvals"><i class="fas fa-scale-balanced" aria-hidden="true"></i> Finance approvals</a><?php endif; ?>
            <?php if (!$formOpen): ?><a class="btn btn-primary" href="staff-refunds?new=1"><i class="fas fa-plus" aria-hidden="true"></i> New refund</a><?php endif; ?>
        </div>
    </div>

<?php if ($formOpen):
    /* ---------------------------------------------------------------- Form */
    $v = is_array($old) ? $old : ($r ? ['entity' => $r['entity_id'] ? $r['entity_type'] . ':' . $r['entity_id'] : ''] + $r : []);
    $val = static fn(string $k): string => is_scalar($v[$k] ?? null) ? (string)$v[$k] : '';
    $receiptsOf = [];
    foreach ($r ? rfd_receipts($conn, (int)$r['refund_id']) : [] as $c) {
        foreach (explode(',', (string)$c['item_ids']) as $item) {
            $receiptsOf[(int)$item][] = $c;
        }
    }
    $lines = is_array($old) ? array_values((array)($old['items'] ?? [])) : ($r ? rfd_items($conn, (int)$r['refund_id']) : []);
    $lines = $lines ?: [[]];
    $gate = $r ? fap_gate($conn, 'refund', (int)$r['refund_id']) : null;
    $asked = $gate ? array_values(array_filter(fap_actions($conn, (int)$gate['gate_id']), static fn(array $a): bool => $a['to_status'] === 'Returned')) : [];
    $row = static function (string $n, array $l) use ($e, $receiptsOf): string {
        $g = static fn(string $k): string => is_scalar($l[$k] ?? null) ? (string)$l[$k] : '';
        ob_start(); ?>
        <div class="rfd-line" data-repeat-row>
            <div class="rfd-line-head"><strong>Line <span data-repeat-number>1</span></strong><button type="button" class="btn btn-soft btn-sm" data-repeat-remove><i class="fas fa-trash" aria-hidden="true"></i> Remove</button></div>
            <input type="hidden" name="items[<?= $n ?>][item_id]" value="<?= $e($g('item_id')) ?>">
            <div class="rfd-grid">
                <div class="form-group is-wide"><label for="d<?= $n ?>">What was it for?</label><input class="form-control" id="d<?= $n ?>" name="items[<?= $n ?>][description]" maxlength="500" value="<?= $e($g('description')) ?>" placeholder="For example: Taxi to the Gulu training venue and back"></div>
                <div class="form-group"><label for="c<?= $n ?>">Category</label><select class="form-control" id="c<?= $n ?>" name="items[<?= $n ?>][category]"><option value="">Choose...</option><?php foreach (RFD_CATEGORIES as $c): ?><option<?= $g('category') === $c ? ' selected' : '' ?>><?= $e($c) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label for="s<?= $n ?>">Supplier</label><input class="form-control" id="s<?= $n ?>" name="items[<?= $n ?>][supplier]" maxlength="200" value="<?= $e($g('supplier')) ?>" placeholder="Name on the receipt"></div>
                <div class="form-group"><label for="t<?= $n ?>">Date</label><input class="form-control" type="date" id="t<?= $n ?>" name="items[<?= $n ?>][expense_date]" max="<?= date('Y-m-d') ?>" value="<?= $e($g('expense_date')) ?>" data-repeat-copy></div>
                <div class="form-group"><label for="a<?= $n ?>">Amount</label><input class="form-control" id="a<?= $n ?>" name="items[<?= $n ?>][amount]" inputmode="decimal" value="<?= $e($g('amount')) ?>" placeholder="For example: 45000" data-rfd-amount></div>
                <div class="form-group"><label for="r<?= $n ?>">Receipts (PDF, JPG or PNG)</label><input class="form-control" type="file" id="r<?= $n ?>" name="receipts_<?= $n ?>[]" multiple accept=".pdf,.jpg,.jpeg,.png"></div>
                <div class="form-group"><label for="w<?= $n ?>">Or same receipt as line</label><input class="form-control" type="number" min="1" id="w<?= $n ?>" name="items[<?= $n ?>][same_as]" value="<?= $e($g('same_as')) ?>" placeholder="Line number, when one receipt covers both"></div>
            </div>
            <?php foreach ($receiptsOf[(int)$g('item_id')] ?? [] as $c): ?>
                <div><a href="finance-file?id=<?= (int)$c['file_id'] ?>" target="_blank" rel="noopener"><i class="fas fa-paperclip" aria-hidden="true"></i> <?= $e($c['original_name']) ?></a> <label style="display:inline;font-weight:400"><input type="checkbox" name="remove_receipts[]" value="<?= (int)$c['receipt_id'] ?>"> Remove</label></div>
            <?php endforeach; ?>
        </div>
        <?php return (string)ob_get_clean();
    };
?>
    <?php if ($r && $r['status'] === 'Returned' && $asked): ?><div class="alert alert-warning"><strong>Returned by the <?= $e(end($asked)['acted_as']) ?>:</strong> <?= $e(end($asked)['comments']) ?></div><?php endif; ?>
    <form method="POST" action="staff-refunds" enctype="multipart/form-data" class="page-stack" id="rfdForm">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)($r['refund_id'] ?? 0) ?>">
        <div class="card"><div class="card-header"><h3><?= $r ? $e($r['ref_no']) : 'New refund' ?></h3></div><div class="card-body"><div class="rfd-grid">
            <?php if (!$r && ($entersFor = fap_enters_for($conn, $uid))): ?><div class="form-group is-wide"><label for="fFor">This refund is for</label><select class="form-control" id="fFor" name="for_user"><option value="0">Myself</option><?php foreach ($entersFor as $forId => $forName): ?><option value="<?= (int)$forId ?>"<?= $val('for_user') === (string)$forId ? ' selected' : '' ?>><?= $e($forName) ?> (Executive Director)</option><?php endforeach; ?></select><small class="form-hint">This cannot be changed after the first save.</small></div><?php elseif ($r && $r['prepared_by']): ?><p class="is-wide">This refund is for <strong><?= $e($r['staff_name']) ?></strong>.</p><?php endif; ?>
            <div class="form-group is-wide"><label for="fPurpose">Business purpose</label><textarea class="form-control" id="fPurpose" name="purpose" rows="2" maxlength="1000" placeholder="For example: Transport and lunch for the mentors at the March coding camp"><?= $e($val('purpose')) ?></textarea></div>
            <div class="form-group"><label for="fEntity">Project or program</label><select class="form-control" id="fEntity" name="entity"><option value="">None</option><?php foreach (rfd_entities($conn) as $k => $name): ?><option value="<?= $e($k) ?>"<?= $val('entity') === $k ? ' selected' : '' ?>><?= $e($name) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label for="fActivity">Activity</label><input class="form-control" id="fActivity" name="activity" maxlength="255" value="<?= $e($val('activity')) ?>" placeholder="For example: Coding camp, week 2"></div>
            <div class="form-group"><label for="fLine">Budget line</label><select class="form-control" id="fLine" name="budget_line_id"><option value="0">Not sure or none</option><?php foreach (rfd_budget_lines($conn) as $b): ?><option value="<?= (int)$b['budget_line_id'] ?>" data-entity="<?= $e($b['entity_type'] . ':' . $b['entity_id']) ?>"<?= (int)$val('budget_line_id') === (int)$b['budget_line_id'] ? ' selected' : '' ?>><?= $e(trim($b['budget_code'] . ' ' . $b['activity_name']) . ' (' . $b['fiscal_year'] . ')') ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label for="fCentre">Or cost centre</label><input class="form-control" id="fCentre" name="cost_centre" maxlength="150" value="<?= $e($val('cost_centre')) ?>" placeholder="For example: Office administration"></div>
            <div class="form-group"><label for="fCurrency">Currency of all expenses</label><select class="form-control" id="fCurrency" name="currency"><?php foreach (fap_currencies($conn) as $c): ?><option<?= $val('currency') === $c ? ' selected' : '' ?>><?= $e($c) ?></option><?php endforeach; ?></select><small class="form-hint">Use one refund per currency.</small></div>
            <div class="form-group"><label for="fMethod">How you would like to be paid (optional)</label><select class="form-control" id="fMethod" name="pay_method"><option value="">No preference</option><?php foreach (RFD_METHODS as $m): ?><option<?= $val('pay_method') === $m ? ' selected' : '' ?>><?= $e($m) ?></option><?php endforeach; ?></select><small class="form-hint">Finance uses the payment details on your staff profile. Do not write account numbers here.</small></div>
        </div></div></div>

        <div class="card"><div class="card-header"><h3>Expenses</h3></div><div class="card-body" data-repeat data-repeat-max="<?= RFD_MAX_ITEMS ?>">
            <div data-repeat-list><?php foreach ($lines as $n => $l) { echo $row((string)$n, (array)$l); } ?></div>
            <template><?= $row('__i__', []) ?></template>
            <button type="button" class="btn btn-secondary" data-repeat-add><i class="fas fa-plus" aria-hidden="true"></i> Add another expense</button>
            <p style="margin-top:14px">Total spent: <strong id="rfdTotal">0</strong></p>
        </div></div>

        <div class="card"><div class="card-body"><div class="rfd-grid">
            <div class="form-group"><label for="fAsked">Amount requested</label><input class="form-control" id="fAsked" name="amount_requested" inputmode="decimal" value="<?= $e($val('amount_requested')) ?>" placeholder="Leave empty to ask for everything you spent"></div>
            <div class="form-group"><label for="fReason">If less than you spent, why?</label><input class="form-control" id="fReason" name="partial_reason" maxlength="1000" value="<?= $e($val('partial_reason')) ?>" placeholder="For example: The project covers lunch for 10 people only"></div>
            <?php if ($r && $r['submitted_at']): ?><div class="form-group is-wide"><label for="fReply">What did you change?</label><input class="form-control" id="fReply" name="reply" maxlength="1000" value="<?= $e($val('reply')) ?>" placeholder="For example: Added the missing taxi receipt"></div><?php endif; ?>
            <div class="form-group is-wide"><label style="font-weight:400"><input type="checkbox" name="declare" value="1"> I declare that these expenses are official and accurate, and that they were not refunded before.</label></div>
        </div>
        <div class="rfd-actions">
            <button class="btn btn-primary" name="action" value="send"><i class="fas fa-paper-plane" aria-hidden="true"></i> Send for approval</button>
            <button class="btn btn-secondary" name="action" value="save"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save draft</button>
        </div></div></div>
    </form>
    <script src="../js/repeat-rows.js?v=<?= (int)@filemtime(dirname(__DIR__) . '/public/js/repeat-rows.js') ?>"></script>
    <script>
    (function () {
        const form = document.getElementById('rfdForm');
        // A guide only: the server works the total out again.
        function total() {
            let cents = 0;
            form.querySelectorAll('[data-repeat-list] [data-rfd-amount]').forEach(function (i) { cents += Math.round((parseFloat(i.value.replace(/[ ,]/g, '')) || 0) * 100); });
            document.getElementById('rfdTotal').textContent = form.elements.currency.value + ' ' + (cents / 100).toLocaleString(undefined, { maximumFractionDigits: 2 });
        }
        form.addEventListener('input', total);
        form.addEventListener('change', total);
        form.addEventListener('click', function () { setTimeout(total, 0); });
        const line = document.getElementById('fLine');
        const entity = document.getElementById('fEntity');
        function keep() {
            Array.from(line.options).forEach(function (o) { o.hidden = !!(entity.value && o.dataset.entity && o.dataset.entity !== entity.value); });
            if (line.selectedOptions[0] && line.selectedOptions[0].hidden) { line.value = '0'; }
        }
        entity.addEventListener('change', keep);
        line.addEventListener('change', function () { const o = line.selectedOptions[0]; if (o && o.dataset.entity) { entity.value = o.dataset.entity; keep(); } });
        keep();
        total();
    })();
    </script>

<?php elseif ($r):
    /* ------------------------------------------------------------- One claim */
    $id = (int)$r['refund_id'];
    $cur = (string)$r['currency'];
    $gate = fap_gate($conn, 'refund', $id);
    $actions = $gate ? fap_actions($conn, (int)$gate['gate_id']) : [];
    $items = rfd_items($conn, $id);
    $receipts = rfd_receipts($conn, $id);
    $payments = rfd_payments($conn, $id);
    $mine = fap_is_own($r, $uid);
    $v = rfd_verification($conn, $r, $receipts);
    [$label, $badge, $next] = rfd_state($r, $gate['status'] ?? null);
    $stage = fap_my_stage($conn, $gate, $uid);
    $reviewer = !$mine || $stage; // the requester sees the receipts, not how they were judged, unless they decide
    $canCheck = rfd_can_check($conn, $gate, $uid);
    $canPay = rfd_can_pay($conn, $r, $gate, $uid);
    $ai = $canCheck ? rfd_ai($conn) : null;
    $left = $gate && $gate['authorized_amount'] !== null ? fap_decimal(fap_cents($gate['authorized_amount']) - fap_cents($r['amount_paid'])) : null;
    $returned = array_values(array_filter($actions, static fn(array $a): bool => in_array($a['to_status'], ['Returned', 'Rejected'], true)));
?>
    <div class="card"><div class="card-body">
        <div style="display:flex;flex-wrap:wrap;gap:12px 24px;justify-content:space-between">
            <div><div class="cell-muted"><?= $e($r['ref_no']) ?> | <span class="badge <?= $badge ?>"><?= $e($label) ?></span></div>
                <h2 style="margin:4px 0"><?= $e(fap_money($r['amount_requested'], $cur)) ?></h2><div class="cell-muted"><?= $e($r['staff_name']) ?><?= $r['prepared_by'] ? ' (entered by ' . $e(fap_user_name($conn, (int)$r['prepared_by'])) . ')' : '' ?><?= $r['department'] !== '' ? ' | ' . $e($r['department']) : '' ?><?= $next !== '' ? ' | ' . $e($next) : '' ?></div></div>
            <div class="rfd-actions">
                <?php if (rfd_can_edit($r, $uid)): ?><a class="btn btn-primary" href="staff-refunds?edit=<?= $id ?>"><i class="fas fa-pen" aria-hidden="true"></i> <?= $r['status'] === 'Returned' ? 'Correct and send again' : 'Continue' ?></a><?php endif; ?>
                <a class="btn btn-secondary" href="staff-refunds?pdf=<?= $id ?>"><i class="fas fa-file-pdf" aria-hidden="true"></i> PDF</a>
                <?php if ($mine && in_array($r['status'], ['Draft', 'In Review', 'Returned'], true)): ?><form method="POST" action="staff-refunds" data-confirm="<?= $r['submitted_at'] ? 'Cancel this refund?' : 'Delete this draft?' ?>"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= $id ?>"><button class="btn btn-secondary"><i class="fas fa-xmark" aria-hidden="true"></i> <?= $r['submitted_at'] ? 'Cancel refund' : 'Delete draft' ?></button></form><?php endif; ?>
            </div>
        </div>
        <?php if ($gate): ?><div style="margin-top:16px"><?= fap_track_html($gate, $actions) ?></div><?php endif; ?>
        <?php if (in_array($r['status'], ['Returned', 'Rejected'], true) && $returned): ?><div class="alert alert-<?= $r['status'] === 'Rejected' ? 'danger' : 'warning' ?>" style="margin:16px 0 0"><strong><?= $e($r['status']) ?> by the <?= $e(end($returned)['acted_as']) ?>:</strong> <?= $e(end($returned)['comments']) ?></div><?php endif; ?>
    </div></div>

    <div class="page-stack" data-tab-group="refund">
    <div class="card" data-tab-name="Expenses"><div class="card-body">
        <dl class="detail-grid">
            <?php foreach (['Purpose' => $r['purpose'], 'Project or program' => $r['entity_name'], 'Activity' => $r['activity'], 'Budget line or cost centre' => trim($r['budget_line'] . ' ' . $r['cost_centre']), 'Staff number' => $r['staff_no'], 'Sent' => $day($r['submitted_at']), 'Preferred payment' => $r['pay_method'], 'Reason for a partial claim' => $r['partial_reason']] as $k => $x): if (trim((string)$x) === '') { continue; } ?>
                <div class="detail-item"><dt class="detail-label"><?= $e($k) ?></dt><dd class="detail-value"><?= $e($x) ?></dd></div>
            <?php endforeach; ?>
        </dl>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Line</th><th>Description</th><th>Category</th><th>Supplier</th><th>Date</th><th class="rfd-num">Amount</th></tr></thead><tbody>
            <?php foreach ($items as $i): ?><tr><td data-label="Line"><?= (int)$i['line_no'] ?></td><td data-label="Description"><?= $e($i['description']) ?></td><td data-label="Category"><?= $e($i['category']) ?></td><td data-label="Supplier"><?= $e($i['supplier']) ?></td><td data-label="Date"><?= $e($day($i['expense_date'])) ?></td><td data-label="Amount" class="rfd-num"><?= $e(fap_money($i['amount'], $cur)) ?></td></tr><?php endforeach; ?>
            </tbody><tfoot><tr><th colspan="5" class="rfd-num">Total spent</th><th class="rfd-num"><?= $e(fap_money($r['total_spent'], $cur)) ?></th></tr><tr><th colspan="5" class="rfd-num">Amount requested</th><th class="rfd-num"><?= $e(fap_money($r['amount_requested'], $cur)) ?></th></tr></tfoot></table></div>
    </div></div>

    <div class="card" data-tab-name="Receipts" id="receipts"><div class="card-body">
        <?php if (!$reviewer): ?>
            <?php foreach ($receipts as $c): ?><p><a href="finance-file?id=<?= (int)$c['file_id'] ?>" target="_blank" rel="noopener"><i class="fas fa-paperclip" aria-hidden="true"></i> <?= $e($c['original_name']) ?></a> <span class="cell-muted">| line <?= $e(str_replace(',', ', ', (string)$c['lines'])) ?></span></p><?php endforeach; ?>
        <?php else: ?>
            <div class="stats-grid reports-stats">
                <?= evs_stat_card('fa-hand-holding-dollar', 'blue', 'Requested', fap_money($v['requested'], $cur)) ?>
                <?= evs_stat_card('fa-list-ol', 'slate', 'Total of the lines', fap_money($v['lines'], $cur)) ?>
                <?= evs_stat_card('fa-receipt', 'green', 'Verified receipts', fap_money($v['verified'], $cur), $v['unchecked'] ? $v['unchecked'] . ' to check' : '') ?>
                <?= evs_stat_card('fa-not-equal', fap_cents(ltrim($v['difference'], '-')) === 0 ? 'green' : 'amber', 'Verified minus requested', fap_money($v['difference'], $cur)) ?>
            </div>
            <p style="margin-top:12px">Receipt check: <span class="badge <?= RFD_CHECK_BADGES[$v['status']] ?>"><?= $e($v['status']) ?></span><?= $v['read'] !== null ? ' <span class="cell-muted">AI read ' . $e(fap_money($v['read'], $cur)) . ' in total. This is a suggestion only.</span>' : '' ?></p>
            <?php foreach ($receipts as $c): $rid = (int)$c['receipt_id']; $src = $c['checked_by'] !== null ? $c : $c['ai'] + ['currency' => $cur]; $same = $v['duplicates'][$rid] ?? []; $f = static fn(string $k): string => $e((string)($src[$k] ?? '')); ?>
                <div class="rfd-receipt">
                    <div><p><a href="finance-file?id=<?= (int)$c['file_id'] ?>" target="_blank" rel="noopener"><i class="fas fa-up-right-from-square" aria-hidden="true"></i> <?= $e($c['original_name']) ?></a> <span class="cell-muted">| line <?= $e(str_replace(',', ', ', (string)$c['lines'])) ?></span></p>
                        <?php if ($c['mime'] === 'application/pdf'): ?><iframe src="finance-file?id=<?= (int)$c['file_id'] ?>" title="Receipt <?= $e($c['original_name']) ?>" loading="lazy"></iframe><?php else: ?><img src="finance-file?id=<?= (int)$c['file_id'] ?>" alt="Receipt <?= $e($c['original_name']) ?>" loading="lazy"><?php endif; ?></div>
                    <div>
                        <p><?php if ($c['checked_by'] !== null): ?><span class="badge badge-success">Checked</span> by <?= $e($c['checker']) ?>, <?= $e($day($c['checked_at'])) ?><?php else: ?><span class="badge badge-warning"><?= $e(['Waiting' => 'To check', 'Read' => 'Read by AI, to check', 'Unreadable' => 'AI could not read it', 'Failed' => 'AI reading failed'][$c['ai_state']] ?? $c['ai_state']) ?></span><?php endif; ?>
                            <?php if (isset($c['ai']['confidence'])): ?><span class="cell-muted">AI confidence <?= (int)$c['ai']['confidence'] ?>%<?= isset($c['ai']['subtotal']) ? ', subtotal ' . $e(number_format((float)$c['ai']['subtotal'], 2)) : '' ?><?= !empty($c['ai']['amount_due']) ? ', still due ' . $e(number_format((float)$c['ai']['amount_due'], 2)) : '' ?></span><?php endif; ?></p>
                        <?php if ($c['ai_note'] !== '' && $c['checked_by'] === null): ?><p class="cell-muted"><?= $e($c['ai_note']) ?></p><?php endif; ?>
                        <?php if ($same): ?><div class="alert alert-warning">Looks like a receipt in <?= $e(implode(', ', array_map(static fn(array $x): string => $x['ref_no'] . ' (' . $x['why'] . ')', $same))) ?>. Compare them before you decide.</div><?php endif; ?>
                        <?php if ($canCheck): ?>
                        <form method="POST" action="staff-refunds"><?= csrf_field() ?><input type="hidden" name="action" value="check"><input type="hidden" name="receipt_id" value="<?= $rid ?>">
                            <div class="rfd-grid">
                                <div class="form-group"><label>Supplier<input class="form-control" name="merchant" maxlength="200" value="<?= $f('merchant') ?>" placeholder="As on the receipt"></label></div>
                                <div class="form-group"><label>Receipt number<input class="form-control" name="receipt_no" maxlength="100" value="<?= $f('receipt_no') ?>" placeholder="If there is one"></label></div>
                                <div class="form-group"><label>Date<input class="form-control" type="date" name="receipt_date" value="<?= $f('receipt_date') ?>"></label></div>
                                <div class="form-group"><label>Currency<input class="form-control" name="currency" maxlength="3" required value="<?= $f('currency') ?>" placeholder="UGX"></label></div>
                                <div class="form-group"><label>Total paid<input class="form-control" name="paid_total" inputmode="decimal" required value="<?= $f('paid_total') ?>" placeholder="Including tax"></label></div>
                                <div class="form-group"><label>Tax<input class="form-control" name="tax" inputmode="decimal" value="<?= $f('tax') ?>" placeholder="If shown"></label></div>
                                <div class="form-group"><label>Counts for this refund<input class="form-control" name="eligible" inputmode="decimal" required value="<?= $e((string)($c['eligible'] ?? $src['paid_total'] ?? '')) ?>" placeholder="0 when not accepted"></label></div>
                                <div class="form-group is-wide"><label>Reason<input class="form-control" name="reason" maxlength="1000" placeholder="Needed when you change what was read or count only a part"></label></div>
                                <?php if ($same || $c['not_duplicate']): ?><div class="form-group is-wide"><label style="font-weight:400"><input type="checkbox" name="not_duplicate" value="1"<?= $c['not_duplicate'] ? ' checked' : '' ?>> I compared them and this is not a duplicate</label></div><?php endif; ?>
                            </div>
                            <button class="btn btn-primary btn-sm"><i class="fas fa-check" aria-hidden="true"></i> Confirm receipt</button>
                        </form>
                        <?php if ($ai && $c['checked_by'] === null && $c['ai_state'] !== 'Waiting'): ?><form method="POST" action="staff-refunds" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="action" value="read_again"><input type="hidden" name="receipt_id" value="<?= $rid ?>"><button class="btn btn-soft btn-sm"><i class="fas fa-rotate" aria-hidden="true"></i> Read again with AI</button></form><?php endif; ?>
                        <?php else: ?>
                        <dl class="detail-grid"><?php foreach (['Supplier' => 'merchant', 'Receipt number' => 'receipt_no', 'Date' => 'receipt_date', 'Currency' => 'currency', 'Total paid' => 'paid_total', 'Tax' => 'tax', 'Counts for this refund' => 'eligible'] as $k => $key): ?><div class="detail-item"><dt class="detail-label"><?= $k ?></dt><dd class="detail-value"><?= $f($key) ?: '-' ?></dd></div><?php endforeach; ?></dl>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php if ($checks = rfd_checks($conn, $id)): $show = static fn(?string $j): string => implode(', ', array_map(static fn($k, $x): string => str_replace('_', ' ', $k) . ' ' . $x, array_keys($a = array_filter(json_decode((string)$j, true) ?: [], static fn($x): bool => is_scalar($x) && (string)$x !== '')), $a)); ?>
                <h3>Receipt check history</h3><div class="table-responsive"><table class="table table-stack"><thead><tr><th>When</th><th>Who</th><th>Receipt</th><th>Before</th><th>After</th><th>Reason</th></tr></thead><tbody>
                <?php foreach ($checks as $k): ?><tr><td data-label="When"><?= $e(date('j M Y, H:i', (int)strtotime($k['created_at']))) ?></td><td data-label="Who"><?= $e($k['user_name']) ?></td><td data-label="Receipt"><?= $e($k['original_name']) ?></td><td data-label="Before"><?= $e($show($k['old_values'])) ?: '-' ?></td><td data-label="After"><?= $e($show($k['new_values'])) ?></td><td data-label="Reason"><?= $e($k['reason']) ?></td></tr><?php endforeach; ?></tbody></table></div>
            <?php endif; ?>
        <?php endif; ?>
    </div></div>

    <?php if ($stage): ?><div class="card" data-tab-name="Decision"><div class="card-body"><?= fap_decide_html($gate, $stage, 'staff-refunds') ?></div></div><?php endif; ?>

    <?php $waitsForOther = !$canPay && in_array($r['status'], ['Authorized', 'Part Paid'], true) && fap_is($conn, $uid, 'payer') && rfd_pay_conflict($conn, $gate, $uid); ?><?php if ($payments || $canPay || $waitsForOther): ?>
    <div class="card" data-tab-name="Payment"><div class="card-body">
        <p>Paid <strong><?= $e(fap_money($r['amount_paid'], $cur)) ?></strong><?= $left !== null ? ', still to pay <strong>' . $e(fap_money($left, $cur)) . '</strong>' : '' ?></p>
        <?php if ($payments): ?><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Date</th><th>Method</th><th>Reference</th><th class="rfd-num">Amount</th><th>Recorded by</th><th>Proof</th><th></th></tr></thead><tbody>
            <?php foreach ($payments as $p): ?><tr><td data-label="Date"><?= $e($day($p['paid_on'])) ?></td><td data-label="Method"><?= $e($p['method']) ?></td><td data-label="Reference"><?= $e($p['reference']) ?><?= $p['note'] !== '' ? '<div class="cell-muted">' . $e($p['note']) . '</div>' : '' ?></td><td data-label="Amount" class="rfd-num"><?= $e(fap_money($p['amount'], $cur)) ?></td><td data-label="Recorded by"><?= $e($p['payer']) ?></td>
                <td data-label="Proof"><?= $p['proof_file_id'] ? '<a href="finance-file?id=' . (int)$p['proof_file_id'] . '" target="_blank" rel="noopener">' . $e($p['proof_name']) . '</a>' : '-' ?></td>
                <td><?php if ($canPay && $p['kind'] === 'payment' && !$p['reversed_by']): ?><form method="POST" action="staff-refunds" class="rfd-actions" data-confirm="Reverse this payment?"><?= csrf_field() ?><input type="hidden" name="action" value="reverse"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="payment_id" value="<?= (int)$p['payment_id'] ?>"><input class="form-control" name="reason" required maxlength="1000" placeholder="Why is it wrong?" aria-label="Reason for the reversal" style="max-width:200px"><button class="btn btn-soft btn-sm">Reverse</button></form><?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?>
        <?php if ($waitsForOther): ?><div class="alert alert-info">You recommended this refund, so another payment officer records the payment.</div><?php endif; ?>
        <?php if ($canPay && fap_cents($left) > 0): ?>
        <h3>Record a payment</h3>
        <form method="POST" action="staff-refunds" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="action" value="pay"><input type="hidden" name="id" value="<?= $id ?>">
            <div class="rfd-grid">
                <div class="form-group"><label>Amount (<?= $e($cur) ?>)<input class="form-control" name="amount" inputmode="decimal" required value="<?= $e($left) ?>" placeholder="What was paid"></label></div>
                <div class="form-group"><label>Date paid<input class="form-control" type="date" name="paid_on" required max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>"></label></div>
                <div class="form-group"><label>Method<select class="form-control" name="method" required><?php foreach (RFD_METHODS as $m): ?><option<?= $r['pay_method'] === $m ? ' selected' : '' ?>><?= $e($m) ?></option><?php endforeach; ?></select></label></div>
                <div class="form-group"><label>Payment reference<input class="form-control" name="reference" required minlength="3" maxlength="100" placeholder="Transaction or cheque number"></label></div>
                <div class="form-group"><label>Proof of payment<input class="form-control" type="file" name="proof" required accept=".pdf,.jpg,.jpeg,.png"></label></div>
                <div class="form-group"><label>Note<input class="form-control" name="note" maxlength="1000" placeholder="Optional"></label></div>
            </div><button class="btn btn-primary"><i class="fas fa-money-check-dollar" aria-hidden="true"></i> Record payment</button></form>
        <?php endif; ?>
        <?php if ($canPay && fap_cents($r['amount_paid']) === 0): ?>
        <h3>Something is wrong with this refund?</h3>
        <form method="POST" action="staff-refunds" class="rfd-actions" data-confirm="Send this refund back? It will need every approval again."><?= csrf_field() ?><input type="hidden" name="action" value="send_back"><input type="hidden" name="id" value="<?= $id ?>"><input class="form-control" name="reason" required maxlength="1000" placeholder="What has to be corrected?" aria-label="Reason" style="max-width:360px"><button class="btn btn-secondary">Send back</button></form>
        <?php endif; ?>
    </div></div>
    <?php endif; ?>

    <?php if ($actions): ?><div class="card" data-tab-name="History"><div class="card-body"><?= fap_history_html($actions) ?></div></div><?php endif; ?>
    <?php if (fap_can_discuss($conn, 'refund', $id, $uid)): require_once __DIR__ . '/includes/finance-discussion.php'; ?><div class="card" data-tab-name="Internal Discussion"><div class="card-body"><?= fap_discussion_html($conn, 'refund', $id, $uid, "staff-refunds?id=$id") ?></div></div><?php endif; ?>
    </div>

<?php else:
    /* ---------------------------------------------------------------- Lists */
    $mineAll = rfd_list($conn, $uid, true);
    $pick = static fn(array $s): array => array_values(array_filter($mineAll, static fn(array $x): bool => in_array($x['status'], $s, true)));
    $owed = array_map(static fn(array $x): array => ['currency' => $x['currency'], 'amount' => fap_decimal(fap_cents($x['amount_requested']) - fap_cents($x['amount_paid']))], $pick(['Authorized', 'Part Paid']));
?>
    <div class="stats-grid reports-stats">
        <?= evs_stat_card('fa-hourglass-half', 'blue', 'My refunds in review', count($pick(['In Review']))) ?>
        <?= evs_stat_card('fa-pen', 'amber', 'I need to finish or correct', count($pick(['Draft', 'Returned']))) ?>
        <?= evs_stat_card('fa-wallet', 'purple', 'Authorised, still to be paid to me', $owed ? fap_sum($owed) : '0') ?>
        <?= evs_stat_card('fa-circle-check', 'green', 'Paid to me', count($pick(['Paid']))) ?>
    </div>
    <div class="card">
        <?php if ($member): ?><nav class="tab-nav" aria-label="Refund lists"><a class="tab-btn<?= $view === 'mine' ? ' active' : '' ?>" href="staff-refunds"><i class="fas fa-user" aria-hidden="true"></i> My refunds</a><a class="tab-btn<?= $view === 'all' ? ' active' : '' ?>" href="staff-refunds?view=all"><i class="fas fa-users" aria-hidden="true"></i> Sent by staff</a></nav><?php endif; ?>
        <div class="card-body">
            <form method="GET" action="staff-refunds" class="filters-bar"><input type="hidden" name="view" value="<?= $view ?>">
                <input type="search" class="form-control" name="q" value="<?= $e($q) ?>" placeholder="Search reference, purpose, staff or department" aria-label="Search">
                <select class="form-control" name="status" aria-label="Status"><option value="">All statuses</option><?php foreach ($statuses as $k => $l): ?><option value="<?= $e($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?></select>
                <button class="btn btn-secondary"><i class="fas fa-filter" aria-hidden="true"></i> Filter</button></form>
            <div style="text-align:right;margin-bottom:8px"><?= fap_export_links('staff-refunds', ['view' => $view, 'q' => $q, 'status' => $status]) ?></div>
            <?php if (!$rows): ?><div class="empty-state"><i class="fas fa-receipt" aria-hidden="true"></i><p><?= $q . $status !== '' ? 'Nothing matches.' : ($view === 'mine' ? 'You have no refunds yet.' : 'No refunds were sent yet.') ?></p></div><?php else: ?>
            <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Reference</th><th>Purpose</th><th>Sent</th><th class="rfd-num">Requested</th><th class="rfd-num">Paid</th><th>Status</th><th></th></tr></thead><tbody>
                <?php foreach ($rows as $x): [$label, $badge, $next] = rfd_state($x, $x['stage']); ?>
                <tr><td data-label="Reference"><a href="staff-refunds?id=<?= (int)$x['refund_id'] ?>"><?= $e($x['ref_no']) ?></a><?= $view === 'all' ? '<div class="cell-muted">' . $e($x['staff_name'] . ($x['department'] !== '' ? ', ' . $x['department'] : '')) . '</div>' : '' ?></td><td data-label="Purpose"><?= $e(mb_strimwidth((string)$x['purpose'], 0, 110, '...')) ?: '-' ?></td><td data-label="Sent"><?= $e($day($x['submitted_at'])) ?></td>
                    <td data-label="Requested" class="rfd-num"><?= $e(fap_money($x['amount_requested'], (string)$x['currency'])) ?></td><td data-label="Paid" class="rfd-num"><?= $e(fap_money($x['amount_paid'], (string)$x['currency'])) ?></td><td data-label="Status"><span class="badge <?= $badge ?>"><?= $e($label) ?></span><?= $next !== '' ? '<div class="cell-muted">' . $e($next) . '</div>' : '' ?></td>
                    <td><a class="btn btn-soft btn-sm" href="staff-refunds?<?= rfd_can_edit($x, $uid) ? 'edit' : 'id' ?>=<?= (int)$x['refund_id'] ?>"><?= rfd_can_edit($x, $uid) ? 'Continue' : 'Open' ?></a></td></tr>
                <?php endforeach; ?></tbody></table></div><?php endif; ?>
        </div>
    </div>
<?php endif; ?>
</div>
<?php include 'includes/page-tabs.php'; include 'includes/footer.php'; ?>
