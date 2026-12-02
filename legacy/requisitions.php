<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Requisitions
|--------------------------------------------------------------------------
| Staff raise requisitions, pick a Reviewer and an Approver, and follow them
| through review and approval. Workflow, notifications and the branded PDF:
| includes/requisitions.php.
|
|   requisitions                 lists (?view=mine|action|handled|all)
|   requisitions?new=1           new requisition
|   requisitions?edit=ID         edit a draft / returned requisition
|   requisitions?id=ID           details, signatures, history, decision
|   requisitions?pdf=ID          branded PDF (&download=1 to save)
*/

$page_title = 'Requisitions';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/requisitions.php';
check_role(IMS_STAFF_ROLES);

$uid = (int)($_SESSION['user_id'] ?? 0);
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

if (!rqn_ensure_schema($conn)) {
    include 'includes/header.php'; ?>
    <div class="card"><div class="card-body"><div class="alert alert-warning">Requisitions are unavailable: the database tables could not be created. Ask an Administrator to run database/migrations/2026_12_02_requisitions.sql.</div></div></div>
    <?php include 'includes/footer.php';
    exit;
}

$canViewAll = rqn_can_view_all();

/*
|--------------------------------------------------------------------------
| PDF
|--------------------------------------------------------------------------
*/
if (isset($_GET['pdf'])) {
    $r = rqn_find($conn, (int)$_GET['pdf']);
    if (!$r || !rqn_can_view($r, $uid)) {
        http_response_code(404);
        exit('Requisition not found.');
    }
    $built = rqn_pdf($conn, (int)$r['requisition_id']);
    if ($built['pdf'] === null) {
        http_response_code(500);
        exit($e($built['error']));
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . (!empty($_GET['download']) ? 'attachment' : 'inline') . '; filename="' . $built['file'] . '"');
    header('Content-Length: ' . strlen($built['pdf']));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    echo $built['pdf'];
    exit;
}

/*
|--------------------------------------------------------------------------
| POST (Post/Redirect/Get)
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }

    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['requisition_id'] ?? 0);
    $result = match ($action) {
        'save', 'submit' => rqn_save($conn, $uid, $id, $_POST, $action === 'submit'),
        'decide' => rqn_decide($conn, $uid, $id, (string)($_POST['decision'] ?? ''), (string)($_POST['comments'] ?? '')),
        'remind', 'cancel', 'delete' => rqn_requester_action($conn, $uid, $id, $action),
        default => ['ok' => false, 'message' => 'Unknown action.', 'id' => 0],
    };
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];

    if (in_array($action, ['save', 'submit'], true) && !$result['ok']) {
        // Keep what was typed so a validation error does not lose the form.
        $_SESSION['rqn_old'] = array_intersect_key($_POST, array_flip(['project_code', 'req_date', 'payment_mode', 'cheque_no', 'currency', 'description', 'reviewer_id', 'approver_id', 'items']));
        $target = (int)$result['id'] > 0 ? 'requisitions?edit=' . (int)$result['id'] : 'requisitions?new=1';
    } elseif ($action === 'save' && $result['ok']) {
        $target = 'requisitions?edit=' . (int)$result['id'];
    } elseif ((int)$result['id'] > 0) {
        $target = 'requisitions?id=' . (int)$result['id'];
    } else {
        $target = 'requisitions';
    }
    header('Location: ' . $target, true, 303);
    exit;
}

$statusBadge = static fn(string $s): string => '<span class="badge ' . (RQN_STATUSES[$s] ?? 'badge-secondary') . '">' . htmlspecialchars($s) . '</span>';
$fmtDate = static fn($v): string => $v ? date('j M Y', (int)strtotime((string)$v)) : '';
$fmtTime = static fn($v): string => $v ? date('j M Y, H:i', (int)strtotime((string)$v)) : '';
$mySignature = pva_profile_signature($conn, $uid);
$mySignatureUri = $mySignature ? pva_data_uri($mySignature['data'], $mySignature['mime']) : '';

/** Signature box: profile signature by default, or draw / upload. */
$signBox = static function (string $label) use ($e, $mySignatureUri): string {
    ob_start(); ?>
    <div class="rqn-sign" data-rqn-sign data-profile="<?= $e($mySignatureUri) ?>">
        <span class="detail-label"><?= $e($label) ?></span>
        <img class="rqn-sign-img" data-sign-preview alt="Your signature"<?= $mySignatureUri === '' ? ' hidden' : ' src="' . $e($mySignatureUri) . '"' ?>>
        <canvas class="rqn-sign-canvas" width="440" height="130" data-sign-canvas aria-label="Draw your signature"<?= $mySignatureUri === '' ? '' : ' hidden' ?>></canvas>
        <input type="hidden" name="signature_data" data-sign-value>
        <div class="rqn-sign-tools">
            <?php if ($mySignatureUri !== ''): ?><button type="button" class="btn btn-sm btn-secondary" data-sign-profile><i class="fas fa-id-card" aria-hidden="true"></i> Profile signature</button><?php endif; ?>
            <button type="button" class="btn btn-sm btn-secondary" data-sign-draw><i class="fas fa-pen" aria-hidden="true"></i> <?= $mySignatureUri === '' ? 'Clear' : 'Draw' ?></button>
            <label class="btn btn-sm btn-secondary" style="margin:0"><i class="fas fa-upload" aria-hidden="true"></i> Upload<input type="file" name="signature_file" accept="image/png,image/jpeg" hidden data-sign-file></label>
        </div>
        <p class="form-hint" data-sign-hint><?= $mySignatureUri !== '' ? 'Your profile signature will be used. Draw or upload to use a different one.' : 'Draw your signature in the box, or upload a PNG/JPEG image (max 2 MB).' ?></p>
    </div>
    <?php return (string)ob_get_clean();
};

$mode = 'list';
$r = null;
if (isset($_GET['new'])) {
    $mode = 'form';
} elseif (isset($_GET['edit'])) {
    $r = rqn_find($conn, (int)$_GET['edit']);
    if (!$r || !rqn_is_editable($r, $uid)) {
        $_SESSION['notification'] = ['message' => 'That requisition can no longer be edited.', 'type' => 'warning'];
        header('Location: ' . ($r && rqn_can_view($r, $uid) ? 'requisitions?id=' . (int)$r['requisition_id'] : 'requisitions'), true, 303);
        exit;
    }
    $mode = 'form';
} elseif (isset($_GET['id'])) {
    $r = rqn_find($conn, (int)$_GET['id']);
    if (!$r || !rqn_can_view($r, $uid)) {
        $_SESSION['notification'] = ['message' => 'Requisition not found.', 'type' => 'warning'];
        header('Location: requisitions', true, 303);
        exit;
    }
    $mode = 'view';
}

$waiting = rqn_waiting_count($conn, $uid);

include 'includes/header.php';
?>
<style>
.rqn-layout{display:grid;grid-template-columns:minmax(0,2fr) minmax(280px,1fr);gap:20px;align-items:start}
.rqn-col{display:flex;flex-direction:column;gap:20px;min-width:0}
.rqn-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:0 16px}
.rqn-grid .is-wide{grid-column:1/-1}
.rqn-items{width:100%;border-collapse:collapse;min-width:820px}
.rqn-items th{font-size:.78rem;text-transform:uppercase;letter-spacing:.03em;color:var(--ink-500,#64748b);text-align:left;padding:6px 4px;white-space:nowrap}
.rqn-items td{padding:4px;vertical-align:top}
.rqn-items .form-control{padding:6px 8px;min-width:0}
.rqn-items .num{text-align:right}
.rqn-items tfoot td{font-weight:700;padding-top:10px}
.rqn-items .rqn-desc{min-width:220px}
.rqn-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.rqn-sign{display:flex;flex-direction:column;gap:6px;margin-top:8px}
.rqn-sign-img{max-width:280px;max-height:90px;border:1px solid var(--ink-100,#e2e8f0);border-radius:6px;background:#fff;padding:4px}
.rqn-sign-canvas{display:block;width:100%;max-width:440px;height:130px;border:1px solid var(--ink-100,#e2e8f0);border-radius:6px;background:#fff;touch-action:none;cursor:crosshair}
.rqn-sign-canvas[hidden],.rqn-sign-img[hidden]{display:none}
.rqn-sign-tools{display:flex;gap:6px;flex-wrap:wrap}
.rqn-steps{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:12px}
.rqn-step{display:flex;gap:10px;align-items:flex-start}
.rqn-step i{width:22px;text-align:center;margin-top:3px;color:var(--ink-400,#94a3b8)}
.rqn-step.is-done i{color:#16a34a}.rqn-step.is-now i{color:#d97706}.rqn-step.is-bad i{color:#dc2626}
.rqn-step img{display:block;max-width:160px;max-height:50px;margin-top:4px}
.rqn-history{list-style:none;margin:0;padding:0;font-size:.9rem}
.rqn-history li{padding:6px 0;border-bottom:1px solid var(--ink-100,#e2e8f0)}
.rqn-history li:last-child{border-bottom:0}
.rqn-desc-text{white-space:pre-wrap}
.rqn-table-view td,.rqn-table-view th{white-space:nowrap}
.rqn-table-view td.rqn-wrap{white-space:normal}
@media(max-width:900px){.rqn-layout{grid-template-columns:1fr}}
</style>

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-file-invoice" aria-hidden="true"></i> Requisitions</h1>
            <p>Request funds or purchases. Choose who reviews and who approves; each is notified by email and in the IMS.</p>
        </div>
        <div class="hero-actions">
            <?php if ($mode !== 'list'): ?>
                <a href="requisitions" class="btn"><i class="fas fa-arrow-left" aria-hidden="true"></i> All requisitions</a>
            <?php endif; ?>
            <?php if ($mode !== 'form'): ?>
                <a href="requisitions?new=1" class="btn btn-primary"><i class="fas fa-plus" aria-hidden="true"></i> New requisition</a>
            <?php endif; ?>
        </div>
    </div>

<?php if ($mode === 'form'):
    $old = $_SESSION['rqn_old'] ?? null;
    unset($_SESSION['rqn_old']);
    $src = is_array($old) ? $old : ($r ?? []);
    $items = is_array($old) ? array_values(array_filter((array)($old['items'] ?? []), 'is_array')) : ($r ? rqn_items($conn, (int)$r['requisition_id']) : []);
    while (count($items) < 3) {
        $items[] = [];
    }
    $people = rqn_people($conn, $uid);
    // Stored DECIMAL ("10.00") or re-posted text -> plain number for the input.
    $numVal = static function ($v): string {
        $v = str_replace([',', ' '], '', trim((string)$v));
        return is_numeric($v) && (float)$v != 0.0 ? (string)(0 + (float)$v) : '';
    };
    $defaultReviewer = pva_default_approver($conn, $uid);
    $reviewerSel = (int)($src['reviewer_id'] ?? 0) ?: ($r ? 0 : $defaultReviewer);
    $approverSel = (int)($src['approver_id'] ?? 0);
    $currencySel = (string)($src['currency'] ?? 'UGX');
    $modeSel = (string)($src['payment_mode'] ?? 'Cash');
    $personOptions = static function (int $selected) use ($people, $e): string {
        $html = '<option value="">Choose a person…</option>';
        foreach ($people as $p) {
            $meta = trim($p['role'] . ($p['department'] !== '' ? ', ' . $p['department'] : ''));
            $html .= '<option value="' . (int)$p['user_id'] . '"' . ($selected === (int)$p['user_id'] ? ' selected' : '') . '>'
                . $e($p['full_name']) . ($meta !== '' ? ' (' . $e($meta) . ')' : '') . '</option>';
        }
        return $html;
    };
?>
    <form method="POST" action="requisitions" enctype="multipart/form-data" id="rqnForm" class="rqn-col">
        <?= csrf_field() ?>
        <input type="hidden" name="requisition_id" value="<?= (int)($r['requisition_id'] ?? 0) ?>">

        <?php if ($r && $r['status'] === 'Returned' && trim((string)$r['return_reason']) !== ''): ?>
            <div class="alert alert-warning"><strong>Returned for changes:</strong> <?= $e($r['return_reason']) ?></div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header"><h3><i class="fas fa-file-invoice" aria-hidden="true"></i> <?= $r ? 'Edit ' . $e(rqn_ref($r)) : 'New requisition' ?></h3></div>
            <div class="card-body rqn-grid">
                <div class="form-group">
                    <label for="rqnProject">Project code</label>
                    <input id="rqnProject" name="project_code" class="form-control" maxlength="60" value="<?= $e($src['project_code'] ?? '') ?>" placeholder="e.g. HC-ACC-24">
                </div>
                <div class="form-group">
                    <label for="rqnDate" class="required">Date</label>
                    <input id="rqnDate" type="date" name="req_date" class="form-control" required value="<?= $e($src['req_date'] ?? date('Y-m-d')) ?>">
                </div>
                <div class="form-group">
                    <label for="rqnMode">Cash or cheque</label>
                    <select id="rqnMode" name="payment_mode" class="form-control">
                        <option value="Cash"<?= $modeSel !== 'Cheque' ? ' selected' : '' ?>>Cash</option>
                        <option value="Cheque"<?= $modeSel === 'Cheque' ? ' selected' : '' ?>>Cheque</option>
                    </select>
                </div>
                <div class="form-group" id="rqnChequeGroup"<?= $modeSel === 'Cheque' ? '' : ' hidden' ?>>
                    <label for="rqnCheque">Cheque no.</label>
                    <input id="rqnCheque" name="cheque_no" class="form-control" maxlength="60" value="<?= $e($src['cheque_no'] ?? '') ?>" placeholder="If known">
                </div>
                <div class="form-group">
                    <label for="rqnCurrency">Currency</label>
                    <select id="rqnCurrency" name="currency" class="form-control">
                        <?php foreach (RQN_CURRENCIES as $c): ?><option<?= $currencySel === $c ? ' selected' : '' ?>><?= $c ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group is-wide">
                    <label for="rqnDescription" class="required">Description of transaction (include payee)</label>
                    <textarea id="rqnDescription" name="description" class="form-control" rows="3" maxlength="5000" placeholder="What is being requested, why, and who is to be paid."><?= $e($src['description'] ?? '') ?></textarea>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h3><i class="fas fa-list-ol" aria-hidden="true"></i> Items</h3></div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="rqn-items" id="rqnItems">
                        <thead><tr>
                            <th scope="col">Donor code(s)</th><th scope="col">Cost centre(s)</th><th scope="col">G.L code(s)</th>
                            <th scope="col">Description</th><th scope="col" class="num">Qty</th><th scope="col" class="num">Unit cost</th>
                            <th scope="col" class="num">Total</th><th scope="col"><span class="sr-only">Remove</span></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($items as $i => $it): ?>
                            <tr>
                                <td><input class="form-control" name="items[<?= $i ?>][donor_code]" maxlength="60" value="<?= $e($it['donor_code'] ?? '') ?>" aria-label="Donor code"></td>
                                <td><input class="form-control" name="items[<?= $i ?>][cost_centre]" maxlength="60" value="<?= $e($it['cost_centre'] ?? '') ?>" aria-label="Cost centre"></td>
                                <td><input class="form-control" name="items[<?= $i ?>][gl_code]" maxlength="60" value="<?= $e($it['gl_code'] ?? '') ?>" aria-label="G.L code"></td>
                                <td class="rqn-desc"><input class="form-control" name="items[<?= $i ?>][description]" maxlength="500" value="<?= $e($it['description'] ?? '') ?>" aria-label="Item description"></td>
                                <td style="width:90px"><input class="form-control num" name="items[<?= $i ?>][qty]" inputmode="decimal" value="<?= $e($numVal($it['qty'] ?? '')) ?>" aria-label="Quantity" data-qty></td>
                                <td style="width:130px"><input class="form-control num" name="items[<?= $i ?>][unit_cost]" inputmode="decimal" value="<?= $e($numVal($it['unit_cost'] ?? '')) ?>" aria-label="Unit cost" data-unit></td>
                                <td class="num" style="width:130px;padding-top:12px" data-line-total>0</td>
                                <td><button type="button" class="btn btn-sm btn-soft" data-remove-row aria-label="Remove row"><i class="fas fa-xmark" aria-hidden="true"></i></button></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr>
                            <td colspan="4"><button type="button" class="btn btn-sm btn-secondary" id="rqnAddRow"><i class="fas fa-plus" aria-hidden="true"></i> Add row</button></td>
                            <td colspan="2" class="num">Total</td>
                            <td class="num" id="rqnGrandTotal">0</td><td></td>
                        </tr></tfoot>
                    </table>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h3><i class="fas fa-route" aria-hidden="true"></i> Review, approval &amp; signature</h3></div>
            <div class="card-body rqn-grid">
                <div class="form-group">
                    <label for="rqnReviewer" class="required">Reviewer</label>
                    <select id="rqnReviewer" name="reviewer_id" class="form-control"><?= $personOptions($reviewerSel) ?></select>
                    <p class="form-hint">Checks the requisition first.<?= $defaultReviewer > 0 && !$r ? ' Your supervisor is suggested.' : '' ?></p>
                </div>
                <div class="form-group">
                    <label for="rqnApprover" class="required">Approver</label>
                    <select id="rqnApprover" name="approver_id" class="form-control"><?= $personOptions($approverSel) ?></select>
                    <p class="form-hint">Gives final approval after the review.</p>
                </div>
                <div class="form-group is-wide">
                    <?= $signBox('Prepared by: ' . (string)($_SESSION['full_name'] ?? '')) ?>
                </div>
            </div>
            <div class="card-body rqn-actions" style="border-top:1px solid var(--ink-100,#e2e8f0)">
                <a href="<?= $r ? 'requisitions?id=' . (int)$r['requisition_id'] : 'requisitions' ?>" class="btn btn-secondary">Cancel</a>
                <button type="submit" name="action" value="save" class="btn btn-secondary" formnovalidate><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save draft</button>
                <button type="submit" name="action" value="submit" class="btn btn-primary" style="margin-left:auto"><i class="fas fa-paper-plane" aria-hidden="true"></i> Sign &amp; send for review</button>
            </div>
        </div>
    </form>

<?php elseif ($mode === 'view'):
    $id = (int)$r['requisition_id'];
    $items = rqn_items($conn, $id);
    $events = rqn_events($conn, $id);
    $step = rqn_my_step($r, $uid);
    $isRequester = (int)$r['requester_id'] === $uid;
    $cur = (string)$r['currency'];
    $status = (string)$r['status'];
    $reviewed = !empty($r['reviewed_at']);
    $approved = $status === 'Approved';
    $stepState = static function (bool $done, bool $now, bool $bad): array {
        return $bad ? ['is-bad', 'fa-circle-xmark'] : ($done ? ['is-done', 'fa-circle-check'] : ($now ? ['is-now', 'fa-clock'] : ['', 'fa-circle']));
    };
    $actionLabels = ['created' => 'Created', 'submitted' => 'Signed and sent for review', 'resubmitted' => 'Changed and sent again',
        'reviewed' => 'Reviewed and signed', 'approved' => 'Approved and signed', 'returned' => 'Returned for changes',
        'rejected' => 'Rejected', 'cancelled' => 'Cancelled', 'reminded' => 'Sent a reminder'];
?>
    <div class="rqn-layout">
        <div class="rqn-col">
            <?php if ($step !== ''): ?>
                <div class="card" id="decide">
                    <div class="card-header"><h3><i class="fas fa-signature" aria-hidden="true"></i> <?= $step === 'review' ? 'Your review' : 'Your approval' ?></h3></div>
                    <div class="card-body">
                        <form method="POST" action="requisitions" enctype="multipart/form-data" id="rqnDecide">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="decide">
                            <input type="hidden" name="requisition_id" value="<?= $id ?>">
                            <p class="cell-muted"><?= $step === 'review'
                                ? 'Check the details and items. Reviewing signs the form and sends it to ' . $e($r['approver_name'] ?? 'the approver') . ' for approval.'
                                : 'Approving signs the form and notifies ' . $e($r['requester_name']) . ' with the signed PDF.' ?>
                                <a href="requisitions?pdf=<?= $id ?>" target="_blank" rel="noopener">Preview the form</a>.</p>
                            <div class="form-group">
                                <label for="rqnComments">Comments</label>
                                <textarea id="rqnComments" name="comments" class="form-control" rows="3" maxlength="2000" placeholder="Optional when approving; required when returning or rejecting."></textarea>
                            </div>
                            <?= $signBox($step === 'review' ? 'Reviewed by: ' . (string)($_SESSION['full_name'] ?? '') : 'Approved by: ' . (string)($_SESSION['full_name'] ?? '')) ?>
                            <div class="rqn-actions" style="margin-top:14px">
                                <button type="submit" name="decision" value="return" class="btn btn-secondary" data-needs-reason><i class="fas fa-rotate-left" aria-hidden="true"></i> Return for changes</button>
                                <button type="submit" name="decision" value="reject" class="btn btn-danger" data-needs-reason><i class="fas fa-ban" aria-hidden="true"></i> Reject</button>
                                <button type="submit" name="decision" value="approve" class="btn btn-primary" style="margin-left:auto"><i class="fas fa-check" aria-hidden="true"></i> <?= $step === 'review' ? 'Sign &amp; send for approval' : 'Sign &amp; approve' ?></button>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endif; ?>

            <div class="card">
                <div class="card-header">
                    <h3><span class="cell-muted"><?= $e(rqn_ref($r)) ?></span> <?= $e(rqn_money((float)$r['total_amount'], $cur)) ?></h3>
                    <div class="rqn-actions"><?= $statusBadge($status) ?></div>
                </div>
                <div class="card-body">
                    <?php if (in_array($status, ['Returned', 'Rejected'], true) && trim((string)$r['return_reason']) !== ''): ?>
                        <div class="alert alert-<?= $status === 'Rejected' ? 'danger' : 'warning' ?>"><strong><?= $status === 'Rejected' ? 'Reason for rejection' : 'Returned for changes' ?>:</strong> <?= $e($r['return_reason']) ?></div>
                    <?php endif; ?>
                    <dl class="detail-grid">
                        <div class="detail-item"><dt class="detail-label">Project code</dt><dd class="detail-value"><?= $e($r['project_code'] ?: '—') ?></dd></div>
                        <div class="detail-item"><dt class="detail-label">Date</dt><dd class="detail-value"><?= $e($fmtDate($r['req_date'])) ?></dd></div>
                        <div class="detail-item"><dt class="detail-label">Cash or cheque</dt><dd class="detail-value"><?= $e($r['payment_mode']) ?><?= $r['cheque_no'] !== '' ? ' · No. ' . $e($r['cheque_no']) : '' ?></dd></div>
                        <div class="detail-item"><dt class="detail-label">Requested by</dt><dd class="detail-value"><?= $e($r['requester_name']) ?><?= $r['requester_department'] !== '' ? ' <span class="cell-muted">(' . $e($r['requester_department']) . ')</span>' : '' ?></dd></div>
                        <div class="detail-item is-wide"><dt class="detail-label">Description of transaction (incl. payee)</dt><dd class="detail-value rqn-desc-text"><?= $e($r['description']) ?></dd></div>
                    </dl>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table rqn-table-view">
                            <thead><tr><th>Donor code(s)</th><th>Cost centre(s)</th><th>G.L code(s)</th><th>Description</th><th class="num" style="text-align:right">Qty</th><th style="text-align:right">Unit cost</th><th style="text-align:right">Total</th></tr></thead>
                            <tbody>
                            <?php foreach ($items as $it): ?>
                                <tr>
                                    <td><?= $e($it['donor_code']) ?></td><td><?= $e($it['cost_centre']) ?></td><td><?= $e($it['gl_code']) ?></td>
                                    <td class="rqn-wrap"><?= $e($it['description']) ?></td>
                                    <td style="text-align:right"><?= $e(rtrim(rtrim(number_format((float)$it['qty'], 2), '0'), '.')) ?></td>
                                    <td style="text-align:right"><?= $e(rqn_money((float)$it['unit_cost'], $cur, false)) ?></td>
                                    <td style="text-align:right"><?= $e(rqn_money((float)$it['total'], $cur, false)) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$items): ?><tr><td colspan="7" class="cell-muted">No items yet.</td></tr><?php endif; ?>
                            </tbody>
                            <tfoot><tr><th colspan="6" style="text-align:right">Total</th><th style="text-align:right"><?= $e(rqn_money((float)$r['total_amount'], $cur)) ?></th></tr></tfoot>
                        </table>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h3><i class="fas fa-clock-rotate-left" aria-hidden="true"></i> History</h3></div>
                <div class="card-body">
                    <ol class="rqn-history">
                        <?php foreach ($events as $ev): ?>
                            <li><strong><?= $e($ev['full_name'] ?? 'Someone') ?></strong> · <?= $e($actionLabels[$ev['action']] ?? ucfirst((string)$ev['action'])) ?>
                                <span class="cell-muted"> · <?= $e($fmtTime($ev['created_at'])) ?></span>
                                <?php if (trim((string)$ev['comments']) !== ''): ?><div class="cell-muted rqn-desc-text"><?= $e($ev['comments']) ?></div><?php endif; ?></li>
                        <?php endforeach; ?>
                    </ol>
                </div>
            </div>
        </div>

        <div class="rqn-col">
            <div class="card">
                <div class="card-header"><h3><i class="fas fa-file-pdf" aria-hidden="true"></i> Requisition form</h3></div>
                <div class="card-body rqn-actions">
                    <a class="btn btn-secondary" href="requisitions?pdf=<?= $id ?>" target="_blank" rel="noopener"><i class="fas fa-eye" aria-hidden="true"></i> View</a>
                    <a class="btn btn-secondary" href="requisitions?pdf=<?= $id ?>&amp;download=1"><i class="fas fa-download" aria-hidden="true"></i> Download PDF</a>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h3><i class="fas fa-route" aria-hidden="true"></i> Signatures</h3></div>
                <div class="card-body">
                    <?php
                    $bad = in_array($status, ['Rejected', 'Cancelled'], true);
                    [$c1, $i1] = $stepState($r['submitted_at'] !== null && $status !== 'Draft' && $status !== 'Returned', in_array($status, ['Draft', 'Returned'], true), false);
                    [$c2, $i2] = $stepState($reviewed, $status === 'Pending Review', $bad && !$reviewed);
                    [$c3, $i3] = $stepState($approved, $status === 'Pending Approval', $bad && $reviewed);
                    ?>
                    <ol class="rqn-steps">
                        <li class="rqn-step <?= $c1 ?>"><i class="fas <?= $i1 ?>" aria-hidden="true"></i><div><strong>Prepared by</strong><br><?= $e($r['requester_name']) ?>
                            <?php if (!empty($r['prepared_signature']) && $c1 === 'is-done'): ?><img src="<?= $e(pva_data_uri($r['prepared_signature'], $r['prepared_signature_mime'])) ?>" alt="Signature"><span class="cell-muted"><?= $e($fmtTime($r['submitted_at'])) ?></span><?php endif; ?></div></li>
                        <li class="rqn-step <?= $c2 ?>"><i class="fas <?= $i2 ?>" aria-hidden="true"></i><div><strong>Reviewed by</strong><br><?= $e($r['reviewer_name'] ?: 'Not chosen yet') ?>
                            <?php if ($reviewed && !empty($r['reviewed_signature'])): ?><img src="<?= $e(pva_data_uri($r['reviewed_signature'], $r['reviewed_signature_mime'])) ?>" alt="Signature"><span class="cell-muted"><?= $e($fmtTime($r['reviewed_at'])) ?></span><?php endif; ?>
                            <?php if ($reviewed && trim((string)$r['review_comments']) !== ''): ?><div class="cell-muted rqn-desc-text"><?= $e($r['review_comments']) ?></div><?php endif; ?></div></li>
                        <li class="rqn-step <?= $c3 ?>"><i class="fas <?= $i3 ?>" aria-hidden="true"></i><div><strong>Approved by</strong><br><?= $e($r['approver_name'] ?: 'Not chosen yet') ?>
                            <?php if ($approved && !empty($r['approved_signature'])): ?><img src="<?= $e(pva_data_uri($r['approved_signature'], $r['approved_signature_mime'])) ?>" alt="Signature"><span class="cell-muted"><?= $e($fmtTime($r['approved_at'])) ?></span><?php endif; ?>
                            <?php if ($approved && trim((string)$r['approval_comments']) !== ''): ?><div class="cell-muted rqn-desc-text"><?= $e($r['approval_comments']) ?></div><?php endif; ?></div></li>
                    </ol>
                </div>
            </div>

            <?php if ($isRequester && $status !== 'Approved' && $status !== 'Rejected' && $status !== 'Cancelled'): ?>
                <div class="card">
                    <div class="card-header"><h3><i class="fas fa-sliders" aria-hidden="true"></i> Your requisition</h3></div>
                    <div class="card-body rqn-actions">
                        <?php if (rqn_is_editable($r, $uid)): ?>
                            <a class="btn btn-primary btn-sm" href="requisitions?edit=<?= $id ?>"><i class="fas fa-pen" aria-hidden="true"></i> <?= $status === 'Returned' ? 'Edit &amp; resend' : 'Edit &amp; send' ?></a>
                        <?php endif; ?>
                        <?php if (in_array($status, ['Pending Review', 'Pending Approval'], true)): ?>
                            <form method="POST" action="requisitions"><?= csrf_field() ?><input type="hidden" name="action" value="remind"><input type="hidden" name="requisition_id" value="<?= $id ?>">
                                <button type="submit" class="btn btn-secondary btn-sm"><i class="fas fa-bell" aria-hidden="true"></i> Remind <?= $e($status === 'Pending Review' ? $r['reviewer_name'] : $r['approver_name']) ?></button></form>
                        <?php endif; ?>
                        <?php if ($status === 'Draft'): ?>
                            <form method="POST" action="requisitions" data-confirm="Delete this draft?" data-confirm-title="Delete draft" data-confirm-ok="Delete" data-confirm-danger><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="requisition_id" value="<?= $id ?>">
                                <button type="submit" class="btn btn-soft btn-sm"><i class="fas fa-trash" aria-hidden="true"></i> Delete draft</button></form>
                        <?php else: ?>
                            <form method="POST" action="requisitions" data-confirm="Cancel this requisition? The reviewer and approver will no longer be able to act on it." data-confirm-title="Cancel requisition" data-confirm-ok="Yes, cancel it" data-confirm-danger><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="requisition_id" value="<?= $id ?>">
                                <button type="submit" class="btn btn-soft btn-sm"><i class="fas fa-ban" aria-hidden="true"></i> Cancel requisition</button></form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>

<?php else:
    $views = ['mine' => 'My requisitions', 'action' => 'Waiting for me', 'handled' => 'Reviewed / approved by me'];
    if ($canViewAll) {
        $views['all'] = 'All requisitions';
    }
    $view = array_key_exists((string)($_GET['view'] ?? ''), $views) ? (string)$_GET['view'] : ($waiting > 0 ? 'action' : 'mine');
    $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
    $statusFilter = (string)($_GET['status'] ?? '');
    $rows = rqn_list($conn, $uid, $view, $q, $statusFilter);
?>
    <div class="card">
        <nav class="tab-nav" aria-label="Requisition views">
            <?php foreach ($views as $key => $label): ?>
                <a class="tab-btn<?= $view === $key ? ' active' : '' ?>" href="requisitions?view=<?= $key ?>"<?= $view === $key ? ' aria-current="page"' : '' ?>><?= $e($label) ?><?php if ($key === 'action' && $waiting): ?> <span class="badge"><?= $waiting ?></span><?php endif; ?></a>
            <?php endforeach; ?>
        </nav>

        <form method="GET" action="requisitions" class="filters-bar card-body">
            <input type="hidden" name="view" value="<?= $e($view) ?>">
            <label class="sr-only" for="rqnQ">Search</label>
            <input id="rqnQ" type="search" name="q" class="form-control" value="<?= $e($q) ?>" placeholder="Search number, project code, description or requester">
            <label class="sr-only" for="rqnStatus">Status</label>
            <select id="rqnStatus" name="status" class="form-control">
                <option value="">All statuses</option>
                <?php foreach (array_keys(RQN_STATUSES) as $s): ?><option<?= $statusFilter === $s ? ' selected' : '' ?>><?= $e($s) ?></option><?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-secondary"><i class="fas fa-filter" aria-hidden="true"></i> Filter</button>
            <?php if ($q !== '' || $statusFilter !== ''): ?><a class="btn btn-soft" href="requisitions?view=<?= $e($view) ?>">Clear</a><?php endif; ?>
        </form>

        <div class="card-body">
            <?php if (!$rows): ?>
                <div class="empty-state">
                    <i class="fas fa-file-invoice" aria-hidden="true"></i>
                    <p><?= match ($view) {
                        'action' => 'Nothing is waiting for your review or approval.',
                        'handled' => 'You have not reviewed or approved any requisitions yet.',
                        'all' => 'No requisitions have been sent yet.',
                        default => 'You have no requisitions yet. Use “New requisition” to raise one.',
                    } ?></p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-stack">
                        <thead><tr>
                            <th scope="col">Requisition</th>
                            <?php if ($view !== 'mine'): ?><th scope="col">Requested by</th><?php endif; ?>
                            <th scope="col" style="text-align:right">Amount</th>
                            <th scope="col">Status</th>
                            <th scope="col">Reviewer / approver</th>
                            <th scope="col">Updated</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($rows as $row):
                            $myTurn = rqn_my_step($row, $uid) !== ''; ?>
                            <tr>
                                <td data-label="Requisition">
                                    <a href="requisitions?id=<?= (int)$row['requisition_id'] ?><?= $myTurn ? '#decide' : '' ?>"><strong><?= $e(rqn_ref($row)) ?></strong></a><?= $myTurn ? ' <span class="badge badge-warning">Your turn</span>' : '' ?>
                                    <div class="cell-muted"><?= $e($row['project_code'] !== '' ? $row['project_code'] . ' · ' : '') ?><?= $e(rqn_excerpt((string)$row['description'], 90)) ?></div>
                                </td>
                                <?php if ($view !== 'mine'): ?><td data-label="Requested by"><?= $e($row['requester_name']) ?></td><?php endif; ?>
                                <td data-label="Amount" style="text-align:right;white-space:nowrap"><?= $e(rqn_money((float)$row['total_amount'], (string)$row['currency'])) ?></td>
                                <td data-label="Status"><?= $statusBadge((string)$row['status']) ?></td>
                                <td data-label="Reviewer / approver"><?= $e($row['reviewer_name'] ?: '—') ?><div class="cell-muted"><?= $e($row['approver_name'] ?: '—') ?></div></td>
                                <td data-label="Updated"><?= $e($fmtDate($row['updated_at'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>
</div>

<script>
(function () {
    /* Signature boxes: profile signature by default, or draw / upload. */
    document.querySelectorAll('[data-rqn-sign]').forEach(function (box) {
        const canvas = box.querySelector('[data-sign-canvas]');
        const preview = box.querySelector('[data-sign-preview]');
        const value = box.querySelector('[data-sign-value]');
        const file = box.querySelector('[data-sign-file]');
        const hint = box.querySelector('[data-sign-hint]');
        const profileBtn = box.querySelector('[data-sign-profile]');
        const ctx = canvas.getContext('2d');
        let drawing = false;
        ctx.lineWidth = 2.5; ctx.lineCap = 'round'; ctx.strokeStyle = '#111827';

        const point = function (ev) {
            const rect = canvas.getBoundingClientRect();
            return { x: (ev.clientX - rect.left) * canvas.width / rect.width, y: (ev.clientY - rect.top) * canvas.height / rect.height };
        };
        canvas.addEventListener('pointerdown', function (ev) {
            drawing = true; canvas.setPointerCapture(ev.pointerId);
            const p = point(ev); ctx.beginPath(); ctx.moveTo(p.x, p.y);
        });
        canvas.addEventListener('pointermove', function (ev) {
            if (!drawing) return;
            const p = point(ev); ctx.lineTo(p.x, p.y); ctx.stroke();
        });
        const end = function () {
            if (!drawing) return;
            drawing = false; value.value = canvas.toDataURL('image/png');
        };
        canvas.addEventListener('pointerup', end);
        canvas.addEventListener('pointercancel', end);

        box.querySelector('[data-sign-draw]').addEventListener('click', function () {
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            value.value = ''; file.value = '';
            preview.hidden = true; canvas.hidden = false;
            hint.textContent = 'Draw your signature in the box, or upload a PNG/JPEG image (max 2 MB).';
        });
        if (profileBtn) {
            profileBtn.addEventListener('click', function () {
                value.value = ''; file.value = '';
                preview.src = box.dataset.profile; preview.hidden = false; canvas.hidden = true;
                hint.textContent = 'Your profile signature will be used.';
            });
        }
        file.addEventListener('change', function () {
            const f = file.files[0];
            if (!f) return;
            value.value = '';
            preview.src = URL.createObjectURL(f); preview.hidden = false; canvas.hidden = true;
            hint.textContent = 'The uploaded image will be used: ' + f.name;
        });
    });

    /* Line items: totals, add / remove rows, cheque number toggle. */
    const form = document.getElementById('rqnForm');
    if (form) {
        const body = document.querySelector('#rqnItems tbody');
        const currency = document.getElementById('rqnCurrency');
        const num = function (v) { const n = parseFloat(String(v).replace(/[ ,]/g, '')); return isFinite(n) ? n : 0; };
        const fmt = function (n) {
            const whole = ['UGX', 'KES'].indexOf(currency.value) !== -1;
            return n.toLocaleString(undefined, { minimumFractionDigits: whole ? 0 : 2, maximumFractionDigits: whole ? 0 : 2 });
        };
        const recalc = function () {
            let sum = 0;
            body.querySelectorAll('tr').forEach(function (tr) {
                const t = Math.round(num(tr.querySelector('[data-qty]').value) * num(tr.querySelector('[data-unit]').value) * 100) / 100;
                tr.querySelector('[data-line-total]').textContent = fmt(t);
                sum += t;
            });
            document.getElementById('rqnGrandTotal').textContent = currency.value + ' ' + fmt(sum);
        };
        let next = body.querySelectorAll('tr').length;
        document.getElementById('rqnAddRow').addEventListener('click', function () {
            if (body.querySelectorAll('tr').length >= <?= RQN_MAX_ITEMS ?>) return;
            const tr = body.querySelector('tr').cloneNode(true);
            tr.querySelectorAll('input').forEach(function (input) {
                input.value = '';
                input.name = input.name.replace(/items\[\d+\]/, 'items[' + next + ']');
            });
            next++;
            body.appendChild(tr);
            tr.querySelector('input').focus();
            recalc();
        });
        body.addEventListener('click', function (ev) {
            const btn = ev.target.closest('[data-remove-row]');
            if (!btn) return;
            const tr = btn.closest('tr');
            if (body.querySelectorAll('tr').length > 1) { tr.remove(); } else { tr.querySelectorAll('input').forEach(function (i) { i.value = ''; }); }
            recalc();
        });
        body.addEventListener('input', recalc);
        currency.addEventListener('change', recalc);
        recalc();

        const modeSel = document.getElementById('rqnMode');
        modeSel.addEventListener('change', function () {
            document.getElementById('rqnChequeGroup').hidden = modeSel.value !== 'Cheque';
        });

        const reviewer = document.getElementById('rqnReviewer');
        const approver = document.getElementById('rqnApprover');
        form.addEventListener('submit', function (ev) {
            if (!ev.submitter || ev.submitter.value !== 'submit') return;
            let msg = '';
            if (!document.getElementById('rqnDescription').value.trim()) msg = 'Describe the transaction, including the payee.';
            else if (!reviewer.value || !approver.value) msg = 'Choose a reviewer and an approver.';
            else if (reviewer.value === approver.value) msg = 'The reviewer and the approver must be different people.';
            if (msg) {
                ev.preventDefault();
                if (window.hrAlert) { window.hrAlert(msg, { title: 'Almost there' }); } else { window.alert(msg); }
            }
        });
    }

    /* Return / reject need a reason. */
    const decide = document.getElementById('rqnDecide');
    if (decide) {
        decide.addEventListener('submit', function (ev) {
            const comments = document.getElementById('rqnComments');
            if (ev.submitter && ev.submitter.hasAttribute('data-needs-reason') && !comments.value.trim()) {
                ev.preventDefault();
                comments.setAttribute('required', 'required');
                comments.reportValidity();
                comments.focus();
            }
        });
    }

})();
</script>
<?php include 'includes/footer.php'; ?>
