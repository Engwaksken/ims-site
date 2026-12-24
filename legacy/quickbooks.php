<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| QuickBooks: send approved payment vouchers as unpaid bills
|--------------------------------------------------------------------------
|   quickbooks               approved vouchers not sent yet
|   quickbooks?tab=sent      vouchers already in QuickBooks
|   quickbooks?tab=matching  budget categories -> accounts, projects, suppliers
|
| Rules and calls to QuickBooks: includes/quickbooks.php. An administrator
| connects the company under Settings > QuickBooks.
*/

ob_start();
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/quickbooks.php';
check_login();

if (!qbo_can_use()) {
    http_response_code(403);
    exit('Only Finance can use the QuickBooks page.');
}
if (!qbo_ensure_schema($conn) || !pva_ready($conn) || !bva_ensure_schema($conn)) {
    http_response_code(500);
    exit('QuickBooks is not set up. Ask an administrator to run database/migrations/2026_12_24_quickbooks.sql.');
}

function pva_ready(mysqli $conn): bool
{
    require_once __DIR__ . '/includes/voucher-approval.php';
    return pva_ensure_schema($conn);
}

$uid = (int)$_SESSION['user_id'];
$e = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$realm = qbo_realm($conn);
$tab = in_array($_GET['tab'] ?? '', ['sent', 'matching'], true) ? $_GET['tab'] : 'send';
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(419);
        exit('Your session expired. Go back, refresh the page and try again.');
    }
    $good = $bad = '';
    $action = (string)($_POST['action'] ?? '');
    $talks = in_array($action, ['send', 'check', 'refresh', 'options'], true);
    if ($talks) {
        session_write_close();   // keep the rest of the site usable for this user meanwhile
    }
    try {
        if ($realm === '') {
            throw new InvalidArgumentException('QuickBooks is not connected.');
        }
        switch ($action) {
            case 'send':
                $ids = array_slice(array_filter(array_map('intval', (array)($_POST['vouchers'] ?? []))), 0, 100);
                if (!$ids) {
                    throw new InvalidArgumentException('Tick the vouchers to send.');
                }
                $result = qbo_send($conn, $ids, $uid);
                $done = $result['sent'] + $result['linked'];
                if ($done) {
                    log_action($uid, 'Send Vouchers To QuickBooks', 'payment_vouchers', null, $done . ' of ' . count($ids) . ' to company ' . $realm);
                    $good = $done . ' voucher' . ($done === 1 ? ' is' : 's are') . ' in QuickBooks.' . ($result['linked'] ? ' ' . $result['linked'] . ' of them already had a bill there, which is now linked.' : '');
                }
                if ($result['stopped'] !== '') {
                    $bad = $result['stopped'] . ' Sending stopped.';
                } elseif ($result['failed']) {
                    $first = (string)reset($result['failed']);
                    $bad = count($result['failed']) . ' could not be sent. ' . (count(array_unique($result['failed'])) > 1 ? 'The first: ' : '') . $first;
                }
                if ($result['left']) {
                    $bad = trim($bad . ' ' . $result['left'] . ' not sent yet: send them again.');
                }
                break;

            case 'check':
                $good = qbo_check_voucher($conn, (int)($_POST['voucher_id'] ?? 0), $uid);
                break;

            case 'refresh':
                qbo_locked($conn, static fn() => qbo_read_company($conn, $uid));
                $good = 'The lists were read again from QuickBooks.';
                break;

            case 'options':
                $tracking = (string)($_POST['tracking'] ?? 'none');
                $start = (string)($_POST['start_date'] ?? '');
                $day = DateTimeImmutable::createFromFormat('!Y-m-d', $start);
                if (!isset(QBO_TRACKING[$tracking]) || !$day || $day->format('Y-m-d') !== $start) {
                    throw new InvalidArgumentException('Choose how projects are tracked and a start date.');
                }
                $changed = $tracking !== qbo_setting($conn, 'tracking', 'none');
                qbo_save($conn, ['tracking' => $tracking, 'start_date' => $start], $uid);
                if ($changed) {
                    qbo_sql($conn, "DELETE FROM qbo_matches WHERE realm_id = ? AND kind = 'entity'", 's', $realm);   // IDs of the other list
                    qbo_locked($conn, static fn() => qbo_read_company($conn, $uid));
                }
                log_action($uid, 'QuickBooks Options', 'system_settings', null, 'Tracking ' . $tracking . ', from ' . $start);
                $good = 'Options saved.';
                break;

            case 'accounts':
                foreach (bva_categories($conn) as $letter => $name) {
                    qbo_set_match($conn, 'category', $letter, (string)($_POST['category'][$letter] ?? ''), $uid);
                }
                qbo_set_match($conn, 'other', '*', (string)($_POST['other'] ?? ''), $uid);
                log_action($uid, 'Match QuickBooks Accounts', 'qbo_matches', null, 'Budget categories');
                $good = 'Accounts saved.';
                break;

            case 'entities':
                foreach ((array)($_POST['entity'] ?? []) as $key => $id) {
                    if (preg_match('/\A(Project|Program)-\d+\z/', (string)$key)) {
                        qbo_set_match($conn, 'entity', (string)$key, (string)$id, $uid);
                    }
                }
                log_action($uid, 'Match QuickBooks Projects', 'qbo_matches', null, '');
                $good = 'Projects saved.';
                break;

            case 'line':
                $code = bva_clean_code((string)($_POST['code'] ?? ''));
                if (!qbo_sql($conn, 'SELECT 1 FROM project_program_budget_lines WHERE budget_code = ?', 's', $code)) {
                    throw new InvalidArgumentException('Choose a budget code from the list.');
                }
                if ((string)($_POST['account'] ?? '') === '') {
                    throw new InvalidArgumentException('Choose an account.');
                }
                qbo_set_match($conn, 'line', $code, (string)$_POST['account'], $uid);
                log_action($uid, 'Match QuickBooks Account', 'qbo_matches', null, $code);
                $good = $code . ' now has its own account.';
                break;

            case 'vendor':
                $key = (string)($_POST['supplier'] ?? '');
                $name = mb_strtolower(trim((string)($_POST['vendor_name'] ?? '')));
                $currency = substr((string)strrchr($key, '|'), 1);
                $vendor = '';
                foreach (qbo_refs($conn, 'vendor') as $id => $row) {
                    if (mb_strtolower($row['name']) === $name && $row['detail'] === $currency) {
                        $vendor = (string)$id;
                    }
                }
                if ($currency === '' || $vendor === '') {
                    throw new InvalidArgumentException('Choose a QuickBooks supplier from the list, in the same currency (' . ($currency ?: 'none') . ').');
                }
                qbo_set_match($conn, 'vendor', $key, $vendor, $uid);
                log_action($uid, 'Match QuickBooks Supplier', 'qbo_matches', null, $key);
                $good = 'Supplier matched.';
                break;

            case 'remove':
                $kind = (string)($_POST['kind'] ?? '');
                if (!in_array($kind, ['line', 'vendor'], true)) {
                    throw new InvalidArgumentException('Nothing to remove.');
                }
                qbo_set_match($conn, $kind, (string)($_POST['key'] ?? ''), '', $uid);
                $good = 'Match removed.';
                break;

            default:
                throw new InvalidArgumentException('Unknown action.');
        }
    } catch (Throwable $ex) {
        error_log('[quickbooks] ' . $action . ': ' . $ex->getMessage());
        $bad = $ex->getMessage();
    }
    if ($talks) {
        session_start();
    }
    $_SESSION['qbo_flash'] = [$good, $bad];
    header('Location: quickbooks' . ($tab === 'send' ? '' : '?tab=' . $tab));
    exit;
}

[$success, $error] = $_SESSION['qbo_flash'] ?? ['', ''];
unset($_SESSION['qbo_flash']);

$columns = 'p.id, p.voucher_no, p.voucher_date, p.supplier, p.currency, p.exchange_rate, p.total_amount, p.project_code, p.items_json, p.approval_status';
$realmId = qbo_setting($conn, 'realm_id');
$start = qbo_setting($conn, 'start_date', date('Y-m-d'));
$rows = $plans = [];
$counts = ['waiting' => 0, 'ready' => 0, 'sent' => 0, 'changed' => 0];
$readProblem = '';
if ($realm !== '') {
    try {
        $ctx = qbo_context($conn);
        $waiting = qbo_sql($conn, "SELECT $columns, q.status AS qbo_status, q.error AS qbo_error FROM payment_vouchers p
            LEFT JOIN qbo_vouchers q ON q.voucher_id = p.id AND q.realm_id = ?
            WHERE p.approval_status = 'Approved' AND p.voucher_date >= ? AND COALESCE(q.status, '') <> 'Sent' ORDER BY p.voucher_date, p.id LIMIT 300", 'ss', $realmId, $start);
        foreach ($waiting as $row) {
            $plans[$row['id']] = qbo_plan($row, $ctx);
            $counts['waiting']++;
            $counts['ready'] += $plans[$row['id']]['problems'] ? 0 : 1;
        }
        $sent = qbo_sql($conn, "SELECT q.voucher_id, q.qbo_id, q.content_hash, q.updated_at, u.full_name, $columns FROM qbo_vouchers q
            LEFT JOIN payment_vouchers p ON p.id = q.voucher_id LEFT JOIN users u ON u.user_id = q.sent_by
            WHERE q.realm_id = ? AND q.status = 'Sent' ORDER BY q.updated_at DESC, q.voucher_id DESC", 's', $realmId);
        foreach ($sent as &$row) {
            $row['changed'] = $row['id'] === null || $row['approval_status'] !== 'Approved' || qbo_voucher_hash($row) !== $row['content_hash'];
            $counts['sent']++;
            $counts['changed'] += $row['changed'] ? 1 : 0;
        }
        unset($row);
    } catch (Throwable $ex) {
        error_log('[quickbooks] page: ' . $ex->getMessage());
        $readProblem = 'The vouchers could not be read. Try again, or tell an administrator.';
    }
}
$token = '<input type="hidden" name="csrf_token" value="' . $e($_SESSION['csrf_token']) . '">';
$money = static fn(array $v): string => $e($v['currency']) . ' ' . number_format((float)$v['total_amount'], 2);
$accountName = static fn(string $id): string => $ctx['refs']['account'][$id]['name'] ?? 'Removed in QuickBooks';
$options = static function (array $refs, string $chosen, string $empty) use ($e): string {
    $html = '<option value="">' . $e($empty) . '</option>';
    foreach ($refs as $id => $ref) {
        $html .= '<option value="' . $e($id) . '"' . ((string)$id === $chosen ? ' selected' : '') . '>' . $e($ref['name'] . ($ref['detail'] ? ' (' . $ref['detail'] . ')' : '')) . '</option>';
    }
    return $html;
};
$practice = qbo_setting($conn, 'environment', 'sandbox') !== 'production';

$page_title = 'QuickBooks';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/event-summary.php';   // evs_stat_card()
?>
<style>
.qbo .num{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
.qbo .qbo-line{font-size:12px;color:var(--ink-500,var(--ink-400));overflow-wrap:anywhere}
.qbo .qbo-actions{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin-top:16px}
.qbo .form-grid{align-items:start}
.qbo .table .cell-muted.qbo-date{white-space:nowrap}
</style>
<div class="page-stack qbo">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-file-invoice-dollar" aria-hidden="true"></i> QuickBooks</h1>
            <p><?= $realm !== '' ? $e(qbo_setting($conn, 'company_name')) . ($practice ? ' (practice company)' : '') : 'Send approved payment vouchers to QuickBooks as unpaid bills.' ?></p>
        </div>
        <?php if ($realm !== ''): ?>
        <div class="hero-actions">
            <form method="post" action="quickbooks?tab=<?= $tab ?>"><?= $token ?><button class="btn" name="action" value="refresh"><i class="fas fa-rotate" aria-hidden="true"></i> Refresh lists</button></form>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($success !== ''): ?><div class="alert alert-success" role="status"><?= $e($success) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= $e($error) ?></div><?php endif; ?>
    <?php if ($readProblem !== ''): ?><div class="alert alert-danger" role="alert"><?= $e($readProblem) ?></div><?php endif; ?>

<?php if ($realm === ''): ?>
    <div class="card"><div class="card-body"><div class="empty-state">
        <i class="fas fa-plug" aria-hidden="true"></i>
        <p><?= $e(qbo_setting($conn, 'problem') ?: 'QuickBooks is not connected yet. An administrator connects it under Settings > QuickBooks.') ?></p>
    </div></div></div>
<?php elseif ($readProblem === ''): ?>
    <?php if ($practice): ?><div class="alert alert-info" data-persist>This is a practice company. Nothing here reaches the real accounts.</div><?php endif; ?>
    <div class="stats-grid reports-stats">
        <?= evs_stat_card('fa-hourglass-half', 'amber', 'Not sent', number_format($counts['waiting'])) ?>
        <?= evs_stat_card('fa-circle-check', 'green', 'Ready to send', number_format($counts['ready'])) ?>
        <?= evs_stat_card('fa-file-invoice-dollar', 'blue', 'In QuickBooks', number_format($counts['sent'])) ?>
        <?= evs_stat_card('fa-triangle-exclamation', $counts['changed'] ? 'red' : 'slate', 'Changed after sending', number_format($counts['changed'])) ?>
    </div>

    <div class="tab-shell"><nav class="tab-nav" aria-label="QuickBooks">
        <?php foreach (['send' => 'To send', 'sent' => 'In QuickBooks', 'matching' => 'Matching'] as $key => $label): ?>
            <a class="tab-btn <?= $tab === $key ? 'active' : '' ?>" href="quickbooks<?= $key === 'send' ? '' : '?tab=' . $key ?>"><?= $label ?></a>
        <?php endforeach; ?>
    </nav></div>

    <?php if ($tab === 'send'): ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-paper-plane" aria-hidden="true"></i> Approved vouchers from <?= $e($start) ?></h3></div>
        <div class="card-body">
        <?php if (!$waiting): ?>
            <div class="empty-state"><i class="fas fa-circle-check" aria-hidden="true"></i><p>Every approved voucher since the start date is in QuickBooks.</p></div>
        <?php else: ?>
        <form method="post" action="quickbooks" id="qboSend"><?= $token ?>
            <div class="table-responsive"><table class="table">
                <thead><tr><th><input type="checkbox" id="qboAll" aria-label="Tick all ready vouchers"></th><th>Voucher</th><th>Supplier</th><th>Charged to</th><th class="num">Amount</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($waiting as $v): $plan = $plans[$v['id']]; ?>
                    <tr>
                        <td><input type="checkbox" name="vouchers[]" value="<?= (int)$v['id'] ?>" aria-label="Send voucher <?= $e($v['voucher_no']) ?>" <?= $plan['problems'] ? 'disabled' : '' ?>></td>
                        <td><strong><?= $e($v['voucher_no']) ?></strong><div class="cell-muted qbo-date"><?= $e($v["voucher_date"]) ?></div></td>
                        <td><?= $e($v['supplier']) ?><div class="cell-muted"><?= $plan['vendor_id'] !== '' ? $e($ctx['refs']['vendor'][$plan['vendor_id']]['name'] ?? 'Matched') : 'New supplier' ?></div></td>
                        <td><?php foreach ($plan['lines'] as $line): ?>
                            <div class="qbo-line"><?= $e($line['text']) ?>: <strong><?= $line['account'] !== '' ? $e($accountName($line['account'])) : 'no account' ?></strong><?= $line['track'] !== '' ? ', ' . $e($ctx['refs'][$ctx['tracking']][$line['track']]['name']) : '' ?></div>
                        <?php endforeach; ?></td>
                        <td class="num"><?= $money($v) ?><?php if ($plan['rate'] !== null): ?><div class="cell-muted">Rate <?= $e(rtrim(rtrim(number_format($plan['rate'], 6), '0'), '.')) ?></div><?php endif; ?></td>
                        <td>
                            <?php if ($plan['problems']): ?><span class="badge badge-warning">Not ready</span><?php foreach ($plan['problems'] as $problem): ?><div class="qbo-line"><?= $e($problem) ?></div><?php endforeach; ?>
                            <?php elseif ($v['qbo_status'] === 'Unsure'): ?><span class="badge badge-warning">Not confirmed</span><div class="qbo-line"><?= $e($v['qbo_error']) ?> Send again: the IMS first checks whether the bill is there.</div>
                            <?php elseif ($v['qbo_status'] === 'Failed'): ?><span class="badge badge-danger">Failed</span><div class="qbo-line"><?= $e($v['qbo_error']) ?></div>
                            <?php else: ?><span class="badge badge-success">Ready</span><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <div class="qbo-actions">
                <span class="form-hint">Each voucher becomes an unpaid bill. Record its payment in QuickBooks.</span>
                <button class="btn btn-primary" name="action" value="send"><i class="fas fa-paper-plane" aria-hidden="true"></i> Send to QuickBooks</button>
            </div>
        </form>
        <script>
        (function () {
            const form = document.getElementById('qboSend');
            const boxes = () => form.querySelectorAll('input[name="vouchers[]"]:not(:disabled)');
            document.getElementById('qboAll').addEventListener('change', e => boxes().forEach(b => { b.checked = e.target.checked; }));
            form.addEventListener('submit', e => {
                const count = [...boxes()].filter(b => b.checked).length;
                if (!count) { e.preventDefault(); alert('Tick the vouchers to send.'); return; }
                if (form.dataset.sent || !confirm('Send ' + count + ' voucher(s) to QuickBooks as unpaid bills?')) { e.preventDefault(); return; }
                form.dataset.sent = '1';
            });
        })();
        </script>
        <?php endif; ?>
        </div>
    </div>

    <?php elseif ($tab === 'sent'): ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-file-invoice-dollar" aria-hidden="true"></i> Vouchers in QuickBooks</h3></div>
        <div class="card-body">
        <?php if ($counts['changed']): ?><div class="alert alert-warning" data-persist>Vouchers marked Changed were edited in the IMS after they were sent. Correct the bill in QuickBooks, or delete it there to send the voucher again, then click Check.</div><?php endif; ?>
        <?php if (!$sent): ?>
            <div class="empty-state"><i class="fas fa-inbox" aria-hidden="true"></i><p>Nothing was sent yet.</p></div>
        <?php else: ?>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>Voucher</th><th>Supplier</th><th class="num">Amount</th><th>Sent</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($sent as $v): ?>
                    <tr>
                        <td><strong><?= $e($v['voucher_no'] ?? 'Deleted voucher ' . $v['voucher_id']) ?></strong><div class="cell-muted qbo-date"><?= $e($v["voucher_date"]) ?></div></td>
                        <td><?= $e($v['supplier']) ?></td>
                        <td class="num"><?= $v['id'] !== null ? $money($v) : '' ?></td>
                        <td><?= $e(substr((string)$v['updated_at'], 0, 16)) ?><div class="cell-muted"><?= $e($v['full_name']) ?></div></td>
                        <td><span class="badge badge-<?= $v['changed'] ? 'danger' : 'success' ?>"><?= $v['changed'] ? 'Changed' : 'Sent' ?></span></td>
                        <td><form method="post" action="quickbooks?tab=sent"><?= $token ?><input type="hidden" name="voucher_id" value="<?= (int)$v['voucher_id'] ?>"><button class="btn btn-sm btn-soft" name="action" value="check">Check</button></form></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
        </div>
    </div>

    <?php else:
        $matches = $ctx['matches'];
        $suppliers = [];
        foreach ($waiting as $v) {
            if ($plans[$v['id']]['vendor_id'] === '') {
                $suppliers[qbo_vendor_key((string)$v['supplier'], (string)$v['currency'])] = $v['supplier'] . ' (' . $v['currency'] . ')';
            }
        } ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-sliders" aria-hidden="true"></i> Options</h3></div>
        <div class="card-body"><form method="post" action="quickbooks?tab=matching"><?= $token ?>
            <div class="form-grid">
                <div class="form-group"><label for="tracking">Track projects and programs by</label>
                    <select class="form-control" id="tracking" name="tracking"><?php foreach (QBO_TRACKING as $key => $label): ?><option value="<?= $key ?>" <?= $ctx['tracking'] === $key ? 'selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label for="start_date">Send vouchers dated from</label>
                    <input class="form-control" type="date" id="start_date" name="start_date" required value="<?= $e($start) ?>">
                    <div class="form-hint">Leave out vouchers that are already in the books.</div></div>
            </div>
            <button class="btn btn-primary" name="action" value="options"><i class="fas fa-save" aria-hidden="true"></i> Save options</button>
        </form></div>
    </div>

    <div class="card">
        <div class="card-header"><h3><i class="fas fa-tags" aria-hidden="true"></i> Accounts for budget categories</h3></div>
        <div class="card-body"><form method="post" action="quickbooks?tab=matching"><?= $token ?>
            <div class="form-grid">
            <?php foreach (bva_categories($conn) as $letter => $name): ?>
                <div class="form-group"><label for="cat_<?= $e($letter) ?>"><?= $e($letter . ': ' . $name) ?></label>
                    <select class="form-control" id="cat_<?= $e($letter) ?>" name="category[<?= $e($letter) ?>]"><?= $options($ctx['refs']['account'], $matches['category'][$letter] ?? '', 'Not matched') ?></select></div>
            <?php endforeach; ?>
                <div class="form-group"><label for="other">Items without a budget code</label>
                    <select class="form-control" id="other" name="other"><?= $options($ctx['refs']['account'], $matches['other']['*'] ?? '', 'Do not send them') ?></select></div>
            </div>
            <button class="btn btn-primary" name="action" value="accounts"><i class="fas fa-save" aria-hidden="true"></i> Save accounts</button>
        </form></div>
    </div>

    <div class="card">
        <div class="card-header"><h3><i class="fas fa-code-branch" aria-hidden="true"></i> Budget codes with their own account</h3></div>
        <div class="card-body">
            <?php if ($matches['line']): ?><div class="table-responsive"><table class="table"><thead><tr><th>Budget code</th><th>Account</th><th></th></tr></thead><tbody>
                <?php foreach ($matches['line'] as $code => $id): ?><tr><td><strong><?= $e($code) ?></strong></td><td><?= $e($accountName((string)$id)) ?></td>
                    <td><form method="post" action="quickbooks?tab=matching"><?= $token ?><input type="hidden" name="kind" value="line"><input type="hidden" name="key" value="<?= $e($code) ?>"><button class="btn btn-sm btn-soft" name="action" value="remove">Remove</button></form></td></tr><?php endforeach; ?>
            </tbody></table></div><?php endif; ?>
            <form method="post" action="quickbooks?tab=matching"><?= $token ?>
                <div class="form-grid">
                    <div class="form-group"><label for="code">Budget code</label><input class="form-control" id="code" name="code" list="qboCodes" required autocomplete="off">
                        <datalist id="qboCodes"><?php foreach (bva_code_options($conn) as $o): ?><option value="<?= $e($o['value']) ?>"><?= $e($o['label']) ?></option><?php endforeach; ?></datalist></div>
                    <div class="form-group"><label for="account">Account</label><select class="form-control" id="account" name="account" required><?= $options($ctx['refs']['account'], '', 'Choose an account') ?></select></div>
                </div>
                <button class="btn btn-secondary" name="action" value="line"><i class="fas fa-plus" aria-hidden="true"></i> Add</button>
            </form>
        </div>
    </div>

    <?php if ($ctx['tracking'] !== 'none'): ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-diagram-project" aria-hidden="true"></i> Projects and programs</h3></div>
        <div class="card-body"><form method="post" action="quickbooks?tab=matching"><?= $token ?>
            <div class="form-grid">
            <?php foreach ($ctx['entities'] as $key => $row): ?>
                <div class="form-group"><label for="ent_<?= $e($key) ?>"><?= $e(trim($row['code'] . ' ' . $row['name'])) ?></label>
                    <select class="form-control" id="ent_<?= $e($key) ?>" name="entity[<?= $e($key) ?>]"><?= $options($ctx['refs'][$ctx['tracking']], $matches['entity'][$key] ?? '', 'Not matched') ?></select></div>
            <?php endforeach; ?>
            </div>
            <button class="btn btn-primary" name="action" value="entities"><i class="fas fa-save" aria-hidden="true"></i> Save projects</button>
        </form></div>
    </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-header"><h3><i class="fas fa-truck-field" aria-hidden="true"></i> Suppliers</h3></div>
        <div class="card-body">
            <p class="form-hint">A supplier with the same name and currency in QuickBooks is used by itself. Any other is added there when its voucher is sent, unless you match it here first.</p>
            <?php if ($matches['vendor']): ?><div class="table-responsive"><table class="table"><thead><tr><th>In the IMS</th><th>In QuickBooks</th><th></th></tr></thead><tbody>
                <?php foreach ($matches['vendor'] as $key => $id): ?><tr><td><?= $e(str_replace('|', ' (', (string)$key) . ')') ?></td><td><?= $e($ctx['refs']['vendor'][$id]['name'] ?? 'Removed in QuickBooks') ?></td>
                    <td><form method="post" action="quickbooks?tab=matching"><?= $token ?><input type="hidden" name="kind" value="vendor"><input type="hidden" name="key" value="<?= $e($key) ?>"><button class="btn btn-sm btn-soft" name="action" value="remove">Remove</button></form></td></tr><?php endforeach; ?>
            </tbody></table></div><?php endif; ?>
            <?php if ($suppliers): ?>
            <form method="post" action="quickbooks?tab=matching"><?= $token ?>
                <div class="form-grid">
                    <div class="form-group"><label for="supplier">New supplier on a waiting voucher</label><select class="form-control" id="supplier" name="supplier" required><?php foreach ($suppliers as $key => $label): ?><option value="<?= $e($key) ?>"><?= $e($label) ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label for="vendor_name">Is this supplier in QuickBooks</label><input class="form-control" id="vendor_name" name="vendor_name" list="qboVendors" required autocomplete="off">
                        <datalist id="qboVendors"><?php foreach ($ctx['refs']['vendor'] as $ref): ?><option value="<?= $e($ref['name']) ?>"><?= $e($ref['detail']) ?></option><?php endforeach; ?></datalist></div>
                </div>
                <button class="btn btn-secondary" name="action" value="vendor"><i class="fas fa-link" aria-hidden="true"></i> Match</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
<?php endif; ?>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
