<?php
declare(strict_types=1);

/*
| Finance approvals: what waits for the Accountant, the Head of Finance and the Executive Director.
|   finance-approvals                        waiting for me, totals, what was authorised
|   finance-approvals?view=pipeline          refunds, purchases and concept notes with filters (&export=csv|xlsx|pdf)
|   finance-approvals?view=receipts          receipts that need attention
|   finance-approvals?view=settings          who does what, currencies, AI reading (finance.approval_settings)
|   finance-approvals?type=purchase&id=ID    one purchase request: approval, history, internal discussion
| Rules: includes/finance-approvals.php. Refunds open in staff-refunds, concept notes in activity-event-requests.
| Exports never hold the internal discussion.
*/

$page_title = 'Finance Approvals';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/staff-refunds.php';
require_once __DIR__ . '/includes/activity-requests.php';
require_once __DIR__ . '/includes/event-summary.php'; // evs_stat_card
check_role(IMS_STAFF_ROLES);

$uid = (int)($_SESSION['user_id'] ?? 0);
$e = 'hr_h';
$day = static fn($v): string => $v ? date('j M Y', (int)strtotime((string)$v)) : '-';

if (!rfd_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="alert alert-warning">Finance approvals are unavailable: the database tables could not be created. Ask an Administrator to run database/migrations/2027_01_01_finance_approvals.sql.</div>';
    include 'includes/footer.php';
    exit;
}
$member = fap_is_member($conn, $uid);
$canSet = fap_can_configure();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $type = (string)($_POST['type'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    $to = 'finance-approvals';
    switch ((string)($_POST['action'] ?? '')) {
        case 'comment':
            $result = isset(FAP_TYPES[$type]) ? fap_add_comment($conn, $uid, $type, $id, $_POST) : hr_result(false, 'Unknown request.');
            $to = isset(FAP_TYPES[$type]) ? fap_url($type, $id) . '#discussion' : $to;
            break;
        case 'decide':
            $result = fap_decide($conn, $uid, 'purchase', $id, (int)($_POST['version'] ?? 0), (string)($_POST['status'] ?? ''), (string)($_POST['decision'] ?? ''), (string)($_POST['comments'] ?? ''));
            $to = fap_url('purchase', $id);
            break;
        case 'revise':
            $result = fap_purchase_revise($conn, $uid, $id, $_POST);
            $to = fap_url('purchase', $id);
            break;
        case 'settings':
            $to = 'finance-approvals?view=settings';
            if (!$canSet) {
                $result = hr_result(false, 'You cannot change these settings.');
                break;
            }
            $staff = array_map('intval', array_column(hr_staff_users($conn), 'user_id'));
            foreach (['accountant', 'head', 'payer'] as $role) {
                fap_set($conn, 'people_' . $role, implode(',', array_intersect(array_unique(array_map('intval', (array)($_POST['people_' . $role] ?? []))), $staff)), $uid);
            }
            $alternate = (int)($_POST['ed_alternate'] ?? 0);
            fap_set($conn, 'ed_alternate', in_array($alternate, $staff, true) ? (string)$alternate : '', $uid);
            $assistants = array_diff(array_intersect(array_unique(array_map('intval', (array)($_POST['ed_assistants'] ?? []))), $staff), [$alternate], array_keys(fap_people($conn, 'ed')));
            fap_set($conn, 'ed_assistants', implode(',', $assistants), $uid);
            fap_set($conn, 'payer_separate', empty($_POST['payer_separate']) ? '0' : '1', $uid);
            preg_match_all('/\b[A-Z]{3}\b/', strtoupper((string)($_POST['currencies'] ?? '')), $codes);
            fap_set($conn, 'currencies', implode(',', array_unique($codes[0])) ?: 'UGX', $uid);
            fap_set($conn, 'max_file_mb', (string)max(1, min(25, (int)($_POST['max_file_mb'] ?? 10))), $uid);
            $ai = (int)($_POST['ai_receipts'] ?? 0);
            fap_set($conn, 'ai_receipts', $ai > 0 && !empty($_POST['ai_approved']) && hr_row($conn, 'SELECT 1 AS x FROM ai_api WHERE ai_api_id = ? AND is_active = 1', 'i', [$ai]) ? (string)$ai : '0', $uid);
            $result = hr_result(true, 'Settings saved.' . ($ai > 0 && empty($_POST['ai_approved']) ? ' AI reading stays off until you confirm that the service is approved.' : ''));
            break;
        default:
            $result = hr_result(false, 'Unknown action.');
    }
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];
    header('Location: ' . $to, true, 303);
    exit;
}

$p = null;
if (($_GET['type'] ?? '') === 'purchase') {
    $p = fap_purchase($conn, (int)($_GET['id'] ?? 0));
    if (!$p || !fap_can_view_purchase($conn, $p, $uid)) {
        $_SESSION['notification'] = ['message' => 'Purchase request not found.', 'type' => 'warning'];
        header('Location: manage_procurement', true, 303);
        exit;
    }
}
$waiting = fap_waiting($conn, $uid);
if (!$p && !$member && !$canSet && !$waiting) {
    $_SESSION['notification'] = ['message' => 'Finance approvals are for the Finance team and the Executive Director.', 'type' => 'warning'];
    header('Location: staff-refunds', true, 303);
    exit;
}
$views = ($member || $waiting ? ['overview' => ['Waiting and totals', 'fa-inbox']] : []) + ($member ? ['pipeline' => ['All requests', 'fa-layer-group'], 'receipts' => ['Receipt problems', 'fa-receipt']] : []) + ($canSet ? ['settings' => ['Settings', 'fa-gear']] : []);
$view = isset($views[$_GET['view'] ?? '']) ? (string)$_GET['view'] : (string)array_key_first($views ?: ['overview' => 1]);

$filter = [];
foreach (['type', 'state', 'department', 'project', 'budget_line', 'from', 'to', 'min', 'max', 'q'] as $k) {
    $filter[$k] = mb_substr(trim(is_string($_GET[$k] ?? null) ? $_GET[$k] : ''), 0, 120);
}
foreach (['from', 'to'] as $k) {
    $filter[$k] = rfd_date($filter[$k]) ?? '';
}
foreach (['min', 'max'] as $k) {
    $cents = fap_cents($filter[$k]);
    $filter[$k] = $cents === null ? '' : fap_decimal($cents);
}
if ($view === 'pipeline' && isset($_GET['export']) && !$p) {
    $rows = fap_pipeline($conn, $filter);
    fap_export((string)$_GET['export'], 'Refunds, purchases and concept notes', count($rows) . ' requests. Totals: ' . (fap_sum($rows) ?: '0'), ['Reference', 'Kind', 'Title', 'Requested by', 'Department', 'Project or program', 'Budget line', 'Sent', 'Currency', 'Amount', 'Status'],
        array_map(static fn(array $r): array => [$r['ref'], FAP_TYPES[$r['type']], $r['title'], $r['requester'], $r['department'], $r['project'], $r['budget_line'], substr((string)$r['sent'], 0, 10), $r['currency'], $r['amount'], $r['label']], $rows), 'finance-requests-' . date('Y-m-d'));
}

include 'includes/header.php';
?>
<style>
.fin-num{text-align:right;white-space:nowrap}
.fin-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(200px,100%),1fr));gap:0 14px}
.fin-grid .is-wide{grid-column:1/-1}
</style>
<div class="page-stack">
    <div class="page-hero">
        <div><h1><i class="fas fa-scale-balanced" aria-hidden="true"></i> <?= $p ? 'Purchase Request' : 'Finance Approvals' ?></h1><p>The Accountant reviews, the Head of Finance approves and the Executive Director authorises. Nothing is bought or paid before that.</p></div>
        <div class="hero-actions"><?php if ($p): ?><a class="btn" href="manage_procurement?tab=purchases#pr-<?= (int)$p['procurement_id'] ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> Procurement</a><?php endif; ?><?php if ($p && $member): ?><a class="btn" href="finance-approvals"><i class="fas fa-scale-balanced" aria-hidden="true"></i> Finance approvals</a><?php endif; ?></div>
    </div>

<?php if ($p):
    $id = (int)$p['procurement_id'];
    $gate = fap_gate($conn, 'purchase', $id);
    $actions = $gate ? fap_actions($conn, (int)$gate['gate_id']) : [];
    $items = hr_rows($conn, 'SELECT * FROM procurement_items WHERE procurement_id = ? ORDER BY item_id', 'i', [$id]);
    $orders = hr_rows($conn, 'SELECT po_number, total_amount, status FROM purchase_orders WHERE procurement_id = ?', 'i', [$id]);
    $stage = fap_my_stage($conn, $gate, $uid);
    $prepared = (int)($gate['prepared_by'] ?? 0);
    $fix = fap_may_send($gate, $uid) && ((int)$p['created_by'] === $uid || ($prepared === $uid && isset(fap_enters_for($conn, $uid)[(int)$p['created_by']]))) && in_array($p['status'], ['Draft', 'Rejected'], true);
    $data = fap_purchase_data($p);
?>
    <div class="card"><div class="card-body">
        <div class="cell-muted"><?= $e($data['reference']) ?> | <?= $gate ? fap_badge((string)$gate['status']) : '<span class="badge badge-secondary">' . $e($p['status']) . '</span>' ?></div>
        <h2 style="margin:4px 0"><?= $e($p['title']) ?></h2>
        <div class="cell-muted"><strong><?= $e(fap_money($gate['amount'] ?? $p['estimated_budget'], 'UGX')) ?></strong> | <?= $e($p['creator_name']) ?><?= $prepared ? ' (entered by ' . $e(fap_user_name($conn, $prepared)) . ')' : '' ?><?= $p['department'] ? ' | ' . $e($p['department']) : '' ?><?= $p['entity_name'] !== '' ? ' | ' . $e($p['entity_name']) : '' ?></div>
        <?php if ($gate): ?><div style="margin-top:16px"><?= fap_track_html($gate, $actions) ?></div>
            <?php if ($gate['authorized_amount'] !== null): ?><p style="margin:12px 0 0">The Executive Director authorised up to <strong><?= $e(fap_money($gate['authorized_amount'], 'UGX')) ?></strong> on <?= $e($day($gate['authorized_at'])) ?>.<?= in_array($gate['status'], array_keys(FAP_STAGES), true) ? ' A change is waiting for renewed authorisation, so nothing can be ordered now.' : '' ?></p><?php endif; ?>
        <?php elseif (!in_array($p['status'], ['Draft', 'Rejected'], true)): ?><p class="alert alert-info" style="margin:12px 0 0">This request was sent before Executive Director authorisation was introduced. It follows the earlier process and carries no such authorisation.</p><?php endif; ?>
        <?php if ($p['status'] === 'Rejected' && $p['rejection_reason']): ?><div class="alert alert-warning" style="margin:12px 0 0"><strong>Reason:</strong> <?= $e($p['rejection_reason']) ?></div><?php endif; ?>
    </div></div>
    <div class="page-stack" data-tab-group="purchase">
    <div class="card" data-tab-name="Items"><div class="card-body">
        <?php if (trim((string)$p['description']) !== ''): ?><p style="white-space:pre-wrap"><?= $e($p['description']) ?></p><?php endif; ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Item</th><th>Specifications</th><th class="fin-num">Quantity</th><th class="fin-num">Unit price</th><th class="fin-num">Total</th></tr></thead><tbody>
            <?php foreach ($items as $i): ?><tr><td data-label="Item"><?= $e($i['item_name']) ?></td><td data-label="Specifications"><?= $e($i['specifications']) ?: '-' ?></td><td data-label="Quantity" class="fin-num"><?= (int)$i['quantity'] ?> <?= $e($i['unit']) ?></td><td data-label="Unit price" class="fin-num"><?= $e(fap_money($i['estimated_unit_price'], 'UGX')) ?></td><td data-label="Total" class="fin-num"><?= $e(fap_money(fap_decimal((int)$i['quantity'] * (fap_cents($i['estimated_unit_price']) ?? 0)), 'UGX')) ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <?php foreach ($orders as $o): ?><p>Order <?= $e($o['po_number']) ?>: <?= $e(fap_money($o['total_amount'], 'UGX')) ?>, <?= $e($o['status']) ?></p><?php endforeach; ?>
    </div></div>
    <?php if ($fix): $row = static function (string $n, array $i) use ($e): string {
        return '<div class="fin-grid" data-repeat-row style="border:1px solid var(--border,#e2e8f0);border-radius:10px;padding:12px;margin-bottom:10px">'
            . '<div class="form-group"><label>Item<input class="form-control" name="items[' . $n . '][name]" maxlength="255" value="' . $e($i['item_name'] ?? '') . '" placeholder="For example: Laptop"></label></div>'
            . '<div class="form-group"><label>Quantity<input class="form-control" type="number" min="1" name="items[' . $n . '][qty]" value="' . $e((string)($i['quantity'] ?? '1')) . '"></label></div>'
            . '<div class="form-group"><label>Unit<input class="form-control" name="items[' . $n . '][unit]" maxlength="50" value="' . $e($i['unit'] ?? '') . '" placeholder="For example: piece"></label></div>'
            . '<div class="form-group"><label>Unit price (UGX)<input class="form-control" name="items[' . $n . '][price]" inputmode="decimal" value="' . $e((string)($i['estimated_unit_price'] ?? '')) . '" placeholder="For example: 2500000"></label></div>'
            . '<div class="form-group is-wide"><label>Specifications<input class="form-control" name="items[' . $n . '][spec]" value="' . $e($i['specifications'] ?? '') . '" placeholder="Size, model or other details"></label></div>'
            . '<div><button type="button" class="btn btn-soft btn-sm" data-repeat-remove><i class="fas fa-trash" aria-hidden="true"></i> Remove</button></div></div>';
    }; ?>
    <div class="card" data-tab-name="Correct and send again"><div class="card-body"><form method="POST" action="finance-approvals"><?= csrf_field() ?><input type="hidden" name="action" value="revise"><input type="hidden" name="id" value="<?= $id ?>">
        <div class="form-group"><label for="pTitle">Title</label><input class="form-control" id="pTitle" name="title" required maxlength="255" value="<?= $e($p['title']) ?>" placeholder="What you need"></div>
        <div class="form-group"><label for="pText">Why it is needed</label><textarea class="form-control" id="pText" name="description" rows="3" placeholder="For example: Two trainers share one laptop"><?= $e($p['description']) ?></textarea></div>
        <div data-repeat data-repeat-max="100"><div data-repeat-list><?php foreach ($items ?: [[]] as $n => $i) { echo $row((string)$n, $i); } ?></div><template><?= $row('__i__', []) ?></template><button type="button" class="btn btn-secondary btn-sm" data-repeat-add><i class="fas fa-plus" aria-hidden="true"></i> Add another item</button></div>
        <div class="form-group" style="margin-top:12px"><label for="pReply">What did you change?</label><input class="form-control" id="pReply" name="reply" maxlength="1000" placeholder="For example: Lowered the quantity to 2"></div>
        <button class="btn btn-primary"><i class="fas fa-paper-plane" aria-hidden="true"></i> Send</button></form></div></div>
    <script src="../js/repeat-rows.js"></script>
    <?php endif; ?>
    <?php if ($stage): ?><div class="card" data-tab-name="Decision"><div class="card-body"><?= fap_decide_html($gate, $stage, 'finance-approvals') ?></div></div><?php endif; ?>
    <?php if ($actions): ?><div class="card" data-tab-name="History"><div class="card-body"><?= fap_history_html($actions) ?></div></div><?php endif; ?>
    <?php if (fap_can_discuss($conn, 'purchase', $id, $uid)): require_once __DIR__ . '/includes/finance-discussion.php'; ?><div class="card" data-tab-name="Internal Discussion"><div class="card-body"><?= fap_discussion_html($conn, 'purchase', $id, $uid, fap_url('purchase', $id)) ?></div></div><?php endif; ?>
    </div>

<?php else: ?>
    <nav class="tab-nav" aria-label="Finance approvals"><?php foreach ($views as $k => [$label, $icon]): ?><a class="tab-btn<?= $view === $k ? ' active' : '' ?>" href="finance-approvals?view=<?= $k ?>"<?= $view === $k ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $e($label) ?></a><?php endforeach; ?></nav>

<?php if ($view === 'overview'):
    $all = $member ? fap_pipeline($conn) : [];
    $in = static fn(array $s, string $t = ''): array => array_values(array_filter($all, static fn(array $r): bool => in_array($r['state'], $s, true) && ($t === '' || $r['type'] === $t)));
    $groups = ['refund' => [], 'purchase' => [], 'concept' => []];
    foreach ($waiting as $g) {
        $issue = '';
        if ($g['subject_type'] === 'refund') {
            $state = rfd_verification($conn, rfd_find($conn, (int)$g['subject_id']), rfd_receipts($conn, (int)$g['subject_id']))['status'];
            $issue = in_array($state, ['Matched', 'Manually Verified'], true) ? 'Receipts match' : 'Receipts: ' . strtolower($state);
        } elseif ($g['authorized_amount'] !== null) {
            $issue = 'Changed after authorisation of ' . fap_money($g['authorized_amount'], (string)$g['currency']);
        }
        $finance = hr_row($conn, "SELECT user_name, action, comments FROM fin_gate_actions WHERE gate_id = ? AND version = ? AND action IN ('Recommended', 'Approved') ORDER BY action_id DESC LIMIT 1", 'ii', [(int)$g['gate_id'], (int)$g['version']]);
        $groups[$g['subject_type']][] = ['ref' => $g['reference'], 'title' => $g['title'], 'who' => $g['requester'], 'currency' => $g['currency'], 'amount' => $g['amount'], 'since' => $g['stage_since'], 'issue' => $issue,
            'finance' => $finance ? $finance['action'] . ' by ' . $finance['user_name'] . ($finance['comments'] ? ': ' . $finance['comments'] : '') : '', 'url' => fap_url((string)$g['subject_type'], (int)$g['subject_id']), 'id' => (int)$g['subject_id']];
    }
    foreach (aer_ensure_schema($conn) ? aer_list($conn, $uid, 'action') : [] as $c) {
        $sign = array_values(array_filter(aer_reviews($conn, (int)$c['request_id']), static fn(array $x): bool => $x['action'] === 'Approved'));
        $groups['concept'][] = ['ref' => $c['reference_code'], 'title' => $c['title'], 'who' => $c['requester'], 'currency' => $c['currency'], 'amount' => $c['requested_amount'], 'since' => $c['updated_at'], 'issue' => '',
            'finance' => $sign ? 'Signed by ' . end($sign)['reviewer'] . (end($sign)['comments'] ? ': ' . end($sign)['comments'] : '') : '', 'url' => fap_url('concept', (int)$c['request_id']), 'id' => (int)$c['request_id']];
    }
    $talk = array_column(hr_rows($conn, "SELECT CONCAT(subject_type, subject_id) AS k, COUNT(*) AS n FROM fin_comments GROUP BY subject_type, subject_id"), 'n', 'k');
?>
    <?php if ($member): $month = array_filter($in(['Authorized', 'Part Paid', 'Paid']), static fn(array $r): bool => substr((string)$r['since'], 0, 7) === date('Y-m')); $unpaid = $in(['Authorized', 'Part Paid'], 'refund'); ?>
    <div class="stats-grid reports-stats">
        <?= evs_stat_card('fa-calculator', 'amber', 'Accountant review', count($in(['Accountant'])), '', '', 'finance-approvals?view=pipeline&state=Accountant') ?>
        <?= evs_stat_card('fa-stamp', 'blue', 'Financial approval', count($in(['Head'])), '', '', 'finance-approvals?view=pipeline&state=Head') ?>
        <?= evs_stat_card('fa-signature', 'purple', 'ED authorisation', count($in(['Executive'])), '', '', 'finance-approvals?view=pipeline&state=Executive') ?>
        <?= evs_stat_card('fa-wallet', 'slate', 'Refunds to pay', count($unpaid), '', '', 'finance-approvals?view=pipeline&type=refund&state=unpaid') ?>
        <?= evs_stat_card('fa-circle-check', 'green', 'Refunds paid', count($in(['Paid'], 'refund')), '', '', 'finance-approvals?view=pipeline&type=refund&state=Paid') ?>
    </div>
    <p class="cell-muted">Authorised this month: <?= $e(fap_sum($month) ?: 'nothing yet') ?>. Currencies are not added together.</p>
    <?php endif; ?>
    <?php foreach ($groups as $t => $list): ?>
    <div class="card"><div class="card-header"><h3><?= $e(FAP_TYPES[$t]) ?>s waiting for me (<?= count($list) ?>)</h3><?php if ($list): ?><span class="cell-muted"><?= $e(fap_sum($list)) ?></span><?php endif; ?></div><div class="card-body">
        <?php if (!$list): ?><p class="cell-muted" style="margin:0">Nothing is waiting for you.</p><?php else: ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Request</th><th class="fin-num">Amount</th><th>Finance said</th><th>To look at</th><th>Waiting since</th><th></th></tr></thead><tbody>
        <?php foreach ($list as $x): ?><tr><td data-label="Request"><a href="<?= $e($x['url']) ?>"><?= $e($x['ref']) ?></a><div><?= $e(mb_strimwidth((string)$x['title'], 0, 110, '...')) ?></div><div class="cell-muted"><?= $e($x['who']) ?></div></td><td data-label="Amount" class="fin-num"><?= $e(fap_money($x['amount'], (string)$x['currency'])) ?></td><td data-label="Finance said"><?= $e($x['finance']) ?: '-' ?></td><td data-label="To look at"><?= $e($x['issue']) ?: '-' ?><?php if ($member && !empty($talk[$t . $x['id']])): ?><div class="cell-muted"><i class="fas fa-comments" aria-hidden="true"></i> <?= (int)$talk[$t . $x['id']] ?> internal messages</div><?php endif; ?></td><td data-label="Waiting since"><?= $e($day($x['since'])) ?></td><td><a class="btn btn-primary btn-sm" href="<?= $e($x['url']) ?>">Open</a></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
    </div></div>
    <?php endforeach; ?>

<?php elseif ($view === 'pipeline'): $rows = fap_pipeline($conn, $filter); ?>
    <div class="card"><div class="card-body">
        <form method="GET" action="finance-approvals"><input type="hidden" name="view" value="pipeline"><div class="fin-grid">
            <div class="form-group"><label>Search<input class="form-control" type="search" name="q" value="<?= $e($filter['q']) ?>" placeholder="Reference, title or person"></label></div>
            <div class="form-group"><label>Kind<select class="form-control" name="type"><option value="">All</option><?php foreach (FAP_TYPES as $k => $l): ?><option value="<?= $k ?>"<?= $filter['type'] === $k ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?></select></label></div>
            <div class="form-group"><label>Status<select class="form-control" name="state"><option value="">All</option><?php foreach (['open' => 'Not decided yet'] + FAP_LABELS + ['unpaid' => 'Refunds to pay', 'Part Paid' => 'Partly paid', 'Paid' => 'Paid', 'Earlier' => 'Earlier process'] as $k => $l): ?><option value="<?= $e($k) ?>"<?= $filter['state'] === $k ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?></select></label></div>
            <div class="form-group"><label>Department<input class="form-control" name="department" value="<?= $e($filter['department']) ?>" placeholder="For example: Programs"></label></div>
            <div class="form-group"><label>Project or program<input class="form-control" name="project" value="<?= $e($filter['project']) ?>" placeholder="Part of the name"></label></div>
            <div class="form-group"><label>Budget line<input class="form-control" name="budget_line" value="<?= $e($filter['budget_line']) ?>" placeholder="Code or name"></label></div>
            <div class="form-group"><label>Sent from<input class="form-control" type="date" name="from" value="<?= $e($filter['from']) ?>"></label></div>
            <div class="form-group"><label>Sent until<input class="form-control" type="date" name="to" value="<?= $e($filter['to']) ?>"></label></div>
            <div class="form-group"><label>Amount from<input class="form-control" name="min" inputmode="decimal" value="<?= $e($filter['min']) ?>" placeholder="For example: 100000"></label></div>
            <div class="form-group"><label>Amount up to<input class="form-control" name="max" inputmode="decimal" value="<?= $e($filter['max']) ?>" placeholder="For example: 5000000"></label></div>
        </div><button class="btn btn-secondary"><i class="fas fa-filter" aria-hidden="true"></i> Filter</button> <a class="btn btn-soft" href="finance-approvals?view=pipeline">Clear</a></form>
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin:14px 0 8px"><span><strong><?= count($rows) ?></strong> requests<?= $rows ? ', ' . $e(fap_sum($rows)) : '' ?></span><?= fap_export_links('finance-approvals', ['view' => 'pipeline'] + $filter) ?></div>
        <?php if (!$rows): ?><div class="empty-state"><i class="fas fa-layer-group" aria-hidden="true"></i><p>No requests match.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Request</th><th>Department</th><th>Project and budget line</th><th class="fin-num">Amount</th><th>Sent</th><th>Status</th></tr></thead><tbody>
        <?php foreach (array_slice($rows, 0, 500) as $x): ?><tr><td data-label="Request"><a href="<?= $e(fap_url($x['type'], (int)$x['id'])) ?>"><?= $e($x['ref']) ?></a> <span class="cell-muted"><?= $e(FAP_TYPES[$x['type']]) ?></span><div><?= $e(mb_strimwidth((string)$x['title'], 0, 100, '...')) ?></div><div class="cell-muted"><?= $e($x['requester']) ?></div></td><td data-label="Department"><?= $e($x['department']) ?: '-' ?></td><td data-label="Project and budget line"><?= $e($x['project']) ?: '-' ?><div class="cell-muted"><?= $e($x['budget_line']) ?></div></td><td data-label="Amount" class="fin-num"><?= $e(fap_money($x['amount'], (string)$x['currency'])) ?></td><td data-label="Sent"><?= $e($day($x['sent'])) ?></td><td data-label="Status"><span class="badge <?= FAP_BADGES[$x['state']] ?? RFD_BADGES[$x['state']] ?? 'badge-secondary' ?>"><?= $e($x['label']) ?></span></td></tr><?php endforeach; ?></tbody></table></div>
        <?php if (count($rows) > 500): ?><p class="form-hint">Showing the newest 500. Exports hold all of them.</p><?php endif; endif; ?>
    </div></div>

<?php elseif ($view === 'receipts'):
    $problems = [];
    foreach (hr_rows($conn, "SELECT r.* FROM fin_refunds r WHERE r.status IN ('In Review', 'Authorized', 'Part Paid') AND r.requester_id <> ? AND NOT (r.prepared_by <=> ?) ORDER BY r.submitted_at DESC LIMIT 300", 'ii', [$uid, $uid]) as $r) {
        $v = rfd_verification($conn, $r, rfd_receipts($conn, (int)$r['refund_id']));
        if (!in_array($v['status'], ['Matched', 'Manually Verified'], true)) {
            $problems[] = $r + ['check' => $v];
        }
    } ?>
    <div class="card"><div class="card-body"><?php if (!$problems): ?><div class="empty-state"><i class="fas fa-circle-check" aria-hidden="true"></i><p>Every receipt in an open refund is checked and matches.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Refund</th><th>Receipt check</th><th class="fin-num">Requested</th><th class="fin-num">Verified</th><th class="fin-num">Difference</th><th>Looks like</th></tr></thead><tbody>
        <?php foreach ($problems as $r): $v = $r['check']; $like = array_unique(array_merge([], ...array_map(static fn(array $d): array => array_column($d, 'ref_no'), array_values($v['duplicates'])))); ?><tr><td data-label="Refund"><a href="staff-refunds?id=<?= (int)$r['refund_id'] ?>#receipts"><?= $e($r['ref_no']) ?></a><div class="cell-muted"><?= $e($r['staff_name']) ?></div></td><td data-label="Receipt check"><span class="badge <?= RFD_CHECK_BADGES[$v['status']] ?>"><?= $e($v['status']) ?></span><?= $v['unchecked'] ? '<div class="cell-muted">' . $v['unchecked'] . ' to check</div>' : '' ?></td><td data-label="Requested" class="fin-num"><?= $e(fap_money($v['requested'], (string)$r['currency'])) ?></td><td data-label="Verified" class="fin-num"><?= $e(fap_money($v['verified'], (string)$r['currency'])) ?></td><td data-label="Difference" class="fin-num"><?= $e(fap_money($v['difference'], (string)$r['currency'])) ?></td><td data-label="Looks like"><?= $e(implode(', ', $like)) ?: '-' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>

<?php elseif ($view === 'settings'):
    $set = fap_settings($conn);
    $staff = hr_staff_users($conn);
    require_once __DIR__ . '/includes/AiReviewService.php';
    $apis = in_array('ai_api', array_column($conn->query('SHOW TABLES')->fetch_all(MYSQLI_NUM), 0), true) ? hr_rows($conn, 'SELECT ai_api_id, provider_name, model_name, api_endpoint FROM ai_api WHERE is_active = 1') : [];
    $problem = fap_route_problem($conn, 0); ?>
    <?php if ($problem !== ''): ?><div class="alert alert-warning"><?= $e($problem) ?></div><?php endif; ?>
    <div class="card"><div class="card-body"><form method="POST" action="finance-approvals"><?= csrf_field() ?><input type="hidden" name="action" value="settings">
        <p>Executive Director (from the role, not chosen here): <strong><?= $e(implode(', ', array_column(fap_people($conn, 'ed'), 'full_name')) ?: 'nobody has this role') ?></strong></p>
        <div class="fin-grid">
        <?php foreach (['accountant' => 'Everyone with the Accountant role when nobody is chosen', 'head' => 'Everyone with the Finance role when nobody is chosen', 'payer' => 'Accountant and Finance roles when nobody is chosen'] as $role => $hint): $chosen = explode(',', $set['people_' . $role]); ?>
            <div class="form-group"><label for="s<?= $role ?>"><?= $e(FAP_ROLES[$role]) ?></label><select class="form-control" id="s<?= $role ?>" name="people_<?= $role ?>[]" multiple size="7"><?php foreach ($staff as $s): ?><option value="<?= (int)$s['user_id'] ?>"<?= in_array((string)$s['user_id'], $chosen, true) ? ' selected' : '' ?>><?= $e($s['full_name'] . ' (' . $s['role'] . ')') ?></option><?php endforeach; ?></select><small class="form-hint"><?= $e($hint) ?>. Now: <?= $e(implode(', ', array_column(fap_people($conn, $role), 'full_name')) ?: 'nobody') ?>.</small></div>
        <?php endforeach; ?>
            <div class="form-group"><label for="sAlt">Authorises requests the Executive Director sends personally</label><select class="form-control" id="sAlt" name="ed_alternate"><option value="0">Nobody yet</option><?php foreach ($staff as $s): ?><option value="<?= (int)$s['user_id'] ?>"<?= $set['ed_alternate'] === (string)$s['user_id'] ? ' selected' : '' ?>><?= $e($s['full_name'] . ' (' . $s['role'] . ')') ?></option><?php endforeach; ?></select><small class="form-hint">Only for requests they type in themselves. Until someone is chosen, they cannot send those. What the Assistant Executive enters is authorised by the Executive Director.</small></div>
            <div class="form-group"><label for="sAss">Enters requests for the Executive Director (Assistant Executive)</label><select class="form-control" id="sAss" name="ed_assistants[]" multiple size="7"><?php foreach ($staff as $s): ?><option value="<?= (int)$s['user_id'] ?>"<?= in_array((string)$s['user_id'], explode(',', $set['ed_assistants']), true) ? ' selected' : '' ?>><?= $e($s['full_name'] . ' (' . $s['role'] . ')') ?></option><?php endforeach; ?></select><small class="form-hint">They send refunds and purchases in the Executive Director's name. Finance checks them, then the Executive Director authorises. The assistant never approves, authorises or pays those.</small></div>
            <div class="form-group"><label for="sCur">Currencies for refunds</label><input class="form-control" id="sCur" name="currencies" value="<?= $e($set['currencies']) ?>" placeholder="UGX,USD"></div>
            <div class="form-group"><label for="sMb">Largest receipt file (MB)</label><input class="form-control" type="number" min="1" max="25" id="sMb" name="max_file_mb" value="<?= $e($set['max_file_mb']) ?>"></div>
            <div class="form-group is-wide"><label style="font-weight:400"><input type="checkbox" name="payer_separate" value="1"<?= $set['payer_separate'] === '1' ? ' checked' : '' ?>> The Accountant who recommended a refund cannot also pay it</label><small class="form-hint">Keep at least two payment officers, or nobody can pay.</small></div>
            <div class="form-group is-wide"><label for="sAi">AI that reads receipts</label><select class="form-control" id="sAi" name="ai_receipts"><option value="0">Off, the Accountant reads every receipt</option><?php foreach ($apis as $a): if (!AiReviewService::readsFiles($a)) { continue; } ?><option value="<?= (int)$a['ai_api_id'] ?>"<?= $set['ai_receipts'] === (string)$a['ai_api_id'] ? ' selected' : '' ?>><?= $e($a['provider_name'] . ', ' . $a['model_name']) ?></option><?php endforeach; ?></select>
                <label style="font-weight:400;margin-top:8px"><input type="checkbox" name="ai_approved" value="1"<?= $set['ai_receipts'] !== '0' ? ' checked' : '' ?>> The organisation has approved sending receipts to this service</label><small class="form-hint">Receipts are sent to the service named here. It only suggests amounts; the Accountant still confirms each one.</small></div>
        </div><button class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save settings</button></form>
        <p class="cell-muted" style="margin-top:14px">Purchase requests sent since <?= $e(date('j M Y, H:i', (int)strtotime($set['gate_from']))) ?> need Executive Director authorisation. Older ones keep the process they started with.</p></div></div>
<?php endif; endif; ?>
</div>
<?php include 'includes/page-tabs.php'; include 'includes/footer.php'; ?>
