<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Petty cash requests
|--------------------------------------------------------------------------
| Staff raise petty cash requests, pick a Reviewer and an Approver, and follow them
| through review and approval. Workflow, notifications and the branded PDF:
| includes/requisitions.php.
|
|   requisitions                 statistics + tabbed lists with a progress
|                                tracker (?view=mine|action|handled|all)
|   requisitions?view=codes      project/program codes for the form's dropdown
|                                (Administrators, Finance, Accountants)
|   requisitions?new=1           list with the "New petty cash request" modal open
|   requisitions?id=ID           tabbed petty cash request page (details, items,
|                                tracking, history, form preview)
|   requisitions?id=ID&decide=1  ... with the review / approval modal open
|   requisitions?edit=ID         ... with the edit modal open
|   requisitions?pdf=ID          branded PDF (&download=1 to save)
*/

$page_title = 'Petty Cash';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/requisitions.php';
check_role(IMS_STAFF_ROLES);

$uid = (int)($_SESSION['user_id'] ?? 0);
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

if (!rqn_ensure_schema($conn)) {
    include 'includes/header.php'; ?>
    <div class="card"><div class="card-body"><div class="alert alert-warning">Petty cash requests are unavailable: the database tables could not be created. Ask an Administrator to run database/migrations/2026_12_02_requisitions.sql.</div></div></div>
    <?php include 'includes/footer.php';
    exit;
}

$canViewAll = rqn_can_view_all();
$canCodes = rqn_can_manage_codes($conn);

/*
|--------------------------------------------------------------------------
| PDF
|--------------------------------------------------------------------------
*/
if (isset($_GET['pdf'])) {
    $r = rqn_find($conn, (int)$_GET['pdf']);
    if (!$r || !rqn_can_view($r, $uid)) {
        http_response_code(404);
        exit('Petty cash request not found.');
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
        'code_save', 'code_toggle', 'code_delete', 'code_import' => rqn_code_action($conn, $uid, $action, $_POST),
        default => ['ok' => false, 'message' => 'Unknown action.', 'id' => 0],
    };
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];

    if (in_array($action, ['save', 'submit'], true) && !$result['ok']) {
        // Keep what was typed so a validation error does not lose the form.
        $_SESSION['rqn_old'] = array_intersect_key($_POST, array_flip(['project_code', 'req_date', 'payment_mode', 'cheque_no', 'currency', 'description', 'reviewer_id', 'approver_id', 'items']));
        $target = (int)$result['id'] > 0 ? 'requisitions?edit=' . (int)$result['id'] : 'requisitions?new=1';
    } elseif (str_starts_with($action, 'code_')) {
        $target = 'requisitions?view=codes';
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

/** Progress tracker: Prepared -> Reviewed -> Approved, plus who has it and for how long. */
$tracker = static function (array $row, bool $compact = true) use ($e, $fmtDate): string {
    $t = rqn_track($row);
    $icons = ['done' => 'fa-check', 'now' => 'fa-hourglass-half', 'bad' => 'fa-xmark'];
    $words = ['done' => 'done', 'now' => 'in progress', 'bad' => 'stopped', 'todo' => 'not yet'];
    $html = '<div class="rqn-track' . ($compact ? ' is-compact' : '') . '"><ol class="rqn-track-steps">';
    foreach ($t['steps'] as $i => $st) {
        $title = $st['label'] . ($st['who'] !== '' ? ': ' . $st['who'] : '') . ($st['when'] ? ' | ' . $fmtDate($st['when']) : '');
        $html .= '<li class="is-' . $st['state'] . '" title="' . $e($title) . '"><span class="rqn-dot">'
            . (isset($icons[$st['state']]) ? '<i class="fas ' . $icons[$st['state']] . '" aria-hidden="true"></i>' : (string)($i + 1))
            . '</span><span class="rqn-track-label">' . $e($st['label']) . '<span class="sr-only"> (' . $words[$st['state']] . ')</span>'
            . (!$compact && $st['who'] !== '' ? '<small>' . $e($st['who']) . ($st['when'] ? ' | ' . $e($fmtDate($st['when'])) : '') . '</small>' : '')
            . '</span></li>';
    }
    $pending = in_array($row['status'], ['Pending Review', 'Pending Approval'], true);
    $age = rqn_age($t['since']);
    $html .= '</ol><div class="rqn-track-note">' . $e($t['note'])
        . ($pending && $t['holder'] !== '' ? ' | with <strong>' . $e($t['holder']) . '</strong>' : '')
        . ($age !== '' ? ' | ' . $e($pending ? 'for ' . $age : ($age === 'just now' ? $age : $age . ' ago')) : '')
        . '</div></div>';
    return $html;
};

// Values typed before a failed save (kept for one page view).
$old = $_SESSION['rqn_old'] ?? null;
unset($_SESSION['rqn_old']);

$r = null;
$openForm = isset($_GET['new']);
if (isset($_GET['id']) || isset($_GET['edit'])) {
    $r = rqn_find($conn, (int)($_GET['id'] ?? $_GET['edit']));
    if (!$r || !rqn_can_view($r, $uid)) {
        $_SESSION['notification'] = ['message' => 'Petty cash request not found.', 'type' => 'warning'];
        header('Location: requisitions', true, 303);
        exit;
    }
    $openForm = false;
    if (isset($_GET['edit'])) {
        if (rqn_is_editable($r, $uid)) {
            $openForm = true;
        } else {
            $_SESSION['notification'] = ['message' => 'That petty cash request can no longer be edited.', 'type' => 'warning'];
        }
    }
}
$canEdit = $r !== null && rqn_is_editable($r, $uid);
$step = $r ? rqn_my_step($r, $uid) : '';
$openDecide = $step !== '' && isset($_GET['decide']);
$stats = rqn_stats($conn, $uid);
$waiting = (int)$stats['waiting'];

include 'includes/header.php';
?>
<style>
.rqn-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(200px, 100%),1fr));gap:0 16px}
.rqn-grid .is-wide{grid-column:1/-1}
.rqn-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.rqn-actions form{margin:0}
.rqn-row-actions{display:flex;gap:6px;justify-content:flex-end;flex-wrap:nowrap}
.rqn-sign{display:flex;flex-direction:column;gap:6px;margin-top:8px}
.rqn-sign-img{max-width:280px;max-height:90px;border:1px solid var(--ink-100,#e2e8f0);border-radius:6px;background:#fff;padding:4px}
.rqn-sign-canvas{display:block;width:100%;max-width:440px;height:130px;border:1px solid var(--ink-100,#e2e8f0);border-radius:6px;background:#fff;touch-action:none;cursor:crosshair}
.rqn-sign-canvas[hidden],.rqn-sign-img[hidden]{display:none}
.rqn-sign-tools{display:flex;gap:6px;flex-wrap:wrap}
.rqn-sign-tools label.btn{text-transform:none;letter-spacing:normal;font-size:12px;font-weight:600;color:inherit}
/* new / edit form modal: standard size, step tabs */
/* site .btn / .form-group styles set display and would override the hidden attribute */
.page-stack [hidden],#rqnFormModal [hidden],#rqnDecideModal [hidden]{display:none !important}
.rqn-form-modal .modal-content{max-width:760px}
.rqn-form-modal .modal-body{height:min(60vh,520px);overflow:auto}
.rqn-form-modal .rqn-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
.rqn-mtabs{display:flex;gap:4px;padding:0 20px;border-bottom:1px solid var(--border,#e2e8f0);background:var(--surface-muted,#f8fafc);overflow-x:auto;overflow-y:hidden}
.rqn-mtabs [role=tab]{appearance:none;background:none;border:0;border-bottom:2px solid transparent;margin-bottom:-1px;padding:12px 10px;font:inherit;font-size:13.5px;font-weight:600;color:var(--ink-500,#64748b);cursor:pointer;white-space:nowrap;display:inline-flex;align-items:center;gap:8px}
.rqn-mtabs [role=tab]:hover{color:var(--ink-900,#0f172a)}
.rqn-mtabs [role=tab][aria-selected=true]{color:var(--brand-700,#3730a3);border-bottom-color:var(--brand-600,#4f46e5)}
.rqn-mtabs [role=tab]:focus-visible{outline:2px solid var(--brand-500,#6366f1);outline-offset:-4px;border-radius:6px}
.rqn-mtab-no{width:20px;height:20px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;font-size:11px;background:var(--ink-100,#e2e8f0);color:var(--ink-600,#475569)}
.rqn-mtabs [aria-selected=true] .rqn-mtab-no{background:var(--brand-600,#4f46e5);color:#fff}
.rqn-mtabs .is-past .rqn-mtab-no{background:#dcfce7;color:#15803d}
.rqn-item-head,.rqn-item-main{display:grid;grid-template-columns:minmax(0,1fr) 72px 118px 104px 32px;gap:6px;align-items:center}
.rqn-item-head{font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--ink-500,#64748b);padding:0 9px 6px}
.rqn-item-head .num,.rqn-item .num{text-align:right}
.rqn-item-list{display:flex;flex-direction:column;gap:8px}
.rqn-item{border:1px solid var(--ink-100,#e2e8f0);border-radius:8px;padding:8px;background:#fff}
.rqn-item:focus-within{border-color:var(--brand-300,#a5b4fc)}
.rqn-item .form-control{padding:6px 8px;font-size:.88rem;min-width:0}
.rqn-codes-head{display:flex;flex-wrap:wrap;gap:12px 24px;justify-content:space-between;align-items:center;margin-bottom:16px}
.rqn-codes-head p{flex:1 1 320px;max-width:60ch;margin:0}
.rqn-row-actions form{margin:0}
.rqn-line-total{text-align:right;font-weight:600;font-size:.88rem;white-space:nowrap}
.rqn-item-remove{padding:4px 6px}
.rqn-items-foot{display:flex;justify-content:space-between;align-items:center;margin-top:12px;gap:12px}
.rqn-grand{font-size:.95rem}.rqn-grand span{color:var(--ink-500,#64748b);margin-right:6px}.rqn-grand strong{font-size:1.1rem}
.rqn-form-foot{display:flex;gap:8px;align-items:center}
.rqn-foot-gap{flex:1}
@media(max-width:620px){
  .rqn-form-modal .rqn-grid{grid-template-columns:1fr}
  .rqn-item-head{display:none}
  .rqn-item-main{grid-template-columns:1fr 1fr 32px}
  .rqn-item-main>input:first-child{grid-column:1/-1}
  .rqn-line-total{grid-column:1/3;text-align:left}
}
/* tracker */
.rqn-track-steps{display:flex;align-items:flex-start;list-style:none;margin:0;padding:0}
.rqn-track-steps li{display:flex;align-items:center;gap:6px}
.rqn-track-steps li+li::before{content:"";width:18px;height:2px;background:var(--ink-200,#cbd5e1);margin:0 6px;flex:none;align-self:center}
.rqn-track-steps li.is-done::before,.rqn-track-steps li.is-now::before{background:#16a34a}
.rqn-dot{width:22px;height:22px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;background:var(--ink-100,#e2e8f0);color:var(--ink-500,#64748b);flex:none}
.is-done .rqn-dot{background:#dcfce7;color:#15803d}
.is-now .rqn-dot{background:#fef3c7;color:#b45309;box-shadow:0 0 0 3px rgba(245,158,11,.18)}
.is-bad .rqn-dot{background:#fee2e2;color:#b91c1c}
.rqn-track-label{font-size:.82rem;font-weight:600;display:flex;flex-direction:column;line-height:1.25}
.rqn-track-label small{font-weight:400;color:var(--ink-500,#64748b)}
.rqn-track.is-compact .rqn-track-label{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.rqn-track-note{font-size:.8rem;color:var(--ink-500,#64748b);margin-top:5px}
.rqn-track:not(.is-compact) .rqn-track-steps{flex-wrap:wrap;row-gap:10px}
.rqn-track:not(.is-compact) .rqn-track-steps li+li::before{width:48px}
.rqn-track:not(.is-compact) .rqn-dot{width:30px;height:30px;font-size:12px}
/* petty cash request page */
.rqn-head{display:flex;flex-wrap:wrap;gap:16px 24px;justify-content:space-between;align-items:flex-start}
.rqn-head h2{margin:2px 0 4px;font-size:1.6rem}
.rqn-tabs{padding:0}
.rqn-tablist{display:flex;gap:2px;padding:0 12px;border-bottom:1px solid var(--border,#e2e8f0);overflow-x:auto;overflow-y:hidden}
.rqn-tablist [role=tab]{appearance:none;background:none;border:0;border-bottom:2px solid transparent;margin-bottom:-1px;padding:13px 14px;font:inherit;font-size:14px;font-weight:600;color:var(--ink-500,#64748b);cursor:pointer;white-space:nowrap;display:inline-flex;align-items:center;gap:7px}
.rqn-tablist [role=tab]:hover{color:var(--ink-900,#0f172a)}
.rqn-tablist [role=tab][aria-selected=true]{color:var(--brand-700,#3730a3);border-bottom-color:var(--brand-600,#4f46e5)}
.rqn-tablist [role=tab]:focus-visible{outline:2px solid var(--brand-500,#6366f1);outline-offset:-4px;border-radius:6px}
.rqn-tab-count{min-width:20px;padding:1px 7px;border-radius:99px;background:var(--ink-100,#e2e8f0);color:var(--ink-600,#475569);font-size:11px;font-weight:700;text-align:center}
.rqn-panel{padding:20px}
.rqn-steps{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(auto-fit,minmax(min(220px, 100%),1fr));gap:14px}
.rqn-step{border:1px solid var(--ink-100,#e2e8f0);border-radius:10px;padding:14px;display:flex;flex-direction:column;gap:4px}
.rqn-step.is-done{border-color:#bbf7d0;background:#f0fdf4}.rqn-step.is-now{border-color:#fde68a;background:#fffbeb}.rqn-step.is-bad{border-color:#fecaca;background:#fef2f2}
.rqn-step img{display:block;max-width:180px;max-height:56px;margin-top:6px;background:#fff}
.rqn-history{list-style:none;margin:0;padding:0;font-size:.92rem}
.rqn-history li{padding:10px 0;border-bottom:1px solid var(--ink-100,#e2e8f0);display:flex;gap:10px}
.rqn-history li:last-child{border-bottom:0}
.rqn-history i{color:var(--ink-400,#94a3b8);margin-top:3px;width:18px;text-align:center}
.rqn-desc-text{white-space:pre-wrap}
.rqn-preview{width:100%;height:80vh;min-height:520px;border:1px solid var(--ink-100,#e2e8f0);border-radius:8px;background:#f8fafc}
</style>

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-money-bill-wave" aria-hidden="true"></i> Petty Cash</h1>
            <p>Request funds or purchases. Choose who reviews and who approves; each is notified by email and in the IMS.</p>
        </div>
        <div class="hero-actions">
            <?php if ($r): ?>
                <a href="requisitions" class="btn"><i class="fas fa-arrow-left" aria-hidden="true"></i> All petty cash requests</a>
                <a href="requisitions?new=1" class="btn btn-primary"><i class="fas fa-plus" aria-hidden="true"></i> New petty cash request</a>
            <?php else: ?>
                <button type="button" class="btn btn-primary" onclick="openModal('rqnFormModal')"><i class="fas fa-plus" aria-hidden="true"></i> New petty cash request</button>
            <?php endif; ?>
        </div>
    </div>

<?php if ($r):
    /* ------------------------------------------------------------------
     | One petty cash request: summary + tracker, then tabs
     * ------------------------------------------------------------------ */
    $id = (int)$r['requisition_id'];
    $items = rqn_items($conn, $id);
    $events = rqn_events($conn, $id);
    $isRequester = (int)$r['requester_id'] === $uid;
    $cur = (string)$r['currency'];
    $status = (string)$r['status'];
    $track = rqn_track($r);
    $actionLabels = ['created' => ['Created', 'fa-file-circle-plus'], 'submitted' => ['Signed and sent for review', 'fa-paper-plane'],
        'resubmitted' => ['Changed and sent again', 'fa-paper-plane'], 'reviewed' => ['Reviewed and signed', 'fa-signature'],
        'approved' => ['Approved and signed', 'fa-circle-check'], 'returned' => ['Returned for changes', 'fa-rotate-left'],
        'rejected' => ['Rejected', 'fa-ban'], 'cancelled' => ['Cancelled', 'fa-xmark'], 'reminded' => ['Sent a reminder', 'fa-bell']];
    $tabs = [
        'details' => ['Details', 'fa-circle-info', 0],
        'items' => ['Items', 'fa-list-ol', count($items)],
        'tracking' => ['Tracking', 'fa-route', 0],
        'history' => ['History', 'fa-clock-rotate-left', count($events)],
        'form' => ['Form', 'fa-file-pdf', 0],
    ];
?>
    <section class="card">
        <div class="card-body">
            <div class="rqn-head">
                <div>
                    <div class="cell-muted"><?= $e(rqn_ref($r)) ?> | <?= $statusBadge($status) ?></div>
                    <h2><?= $e(rqn_money((float)$r['total_amount'], $cur)) ?></h2>
                    <div class="cell-muted"><?= $e($r['requester_name']) ?><?= $r['project_code'] !== '' ? ' | ' . $e($r['project_code']) : '' ?> | <?= $e($fmtDate($r['req_date'])) ?> | <?= $e($r['payment_mode']) ?></div>
                </div>
                <div class="rqn-actions">
                    <?php if ($step !== ''): ?>
                        <button type="button" class="btn btn-primary" onclick="openModal('rqnDecideModal')"><i class="fas fa-signature" aria-hidden="true"></i> <?= $step === 'review' ? 'Review &amp; sign' : 'Approve &amp; sign' ?></button>
                    <?php endif; ?>
                    <?php if ($canEdit): ?>
                        <button type="button" class="btn btn-primary" onclick="openModal('rqnFormModal')"><i class="fas fa-pen" aria-hidden="true"></i> <?= $status === 'Returned' ? 'Edit &amp; resend' : 'Edit &amp; send' ?></button>
                    <?php endif; ?>
                    <div data-row-menu><a class="btn btn-secondary" href="requisitions?pdf=<?= $id ?>&amp;download=1"><i class="fas fa-download" aria-hidden="true"></i> PDF</a>
                    <?php if ($isRequester && in_array($status, ['Pending Review', 'Pending Approval'], true)): ?>
                        <form method="POST" action="requisitions"><?= csrf_field() ?><input type="hidden" name="action" value="remind"><input type="hidden" name="requisition_id" value="<?= $id ?>">
                            <button type="submit" class="btn btn-secondary"><i class="fas fa-bell" aria-hidden="true"></i> Remind</button></form>
                    <?php endif; ?>
                    <?php if ($isRequester && $status === 'Draft'): ?>
                        <form method="POST" action="requisitions" data-confirm="Delete this draft?" data-confirm-title="Delete draft" data-confirm-ok="Delete" data-confirm-danger><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="requisition_id" value="<?= $id ?>">
                            <button type="submit" class="btn btn-soft"><i class="fas fa-trash" aria-hidden="true"></i> Delete</button></form>
                    <?php elseif ($isRequester && in_array($status, ['Pending Review', 'Pending Approval', 'Returned'], true)): ?>
                        <form method="POST" action="requisitions" data-confirm="Cancel this petty cash request? The reviewer and approver will no longer be able to act on it." data-confirm-title="Cancel petty cash request" data-confirm-ok="Yes, cancel it" data-confirm-danger><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="requisition_id" value="<?= $id ?>">
                            <button type="submit" class="btn btn-soft"><i class="fas fa-ban" aria-hidden="true"></i> Cancel</button></form>
                    <?php endif; ?></div>
                </div>
            </div>
            <div style="margin-top:18px"><?= $tracker($r, false) ?></div>
            <?php if (in_array($status, ['Returned', 'Rejected'], true) && trim((string)$r['return_reason']) !== ''): ?>
                <div class="alert alert-<?= $status === 'Rejected' ? 'danger' : 'warning' ?>" style="margin:16px 0 0"><strong><?= $status === 'Rejected' ? 'Reason for rejection' : 'Returned for changes' ?>:</strong> <?= $e($r['return_reason']) ?></div>
            <?php endif; ?>
        </div>
    </section>

    <div class="card rqn-tabs" data-rqn-tabs>
        <div class="rqn-tablist" role="tablist" aria-label="Petty cash request sections">
            <?php foreach ($tabs as $key => [$label, $icon, $count]): ?>
                <button type="button" role="tab" id="rqnTab-<?= $key ?>" aria-controls="rqnPanel-<?= $key ?>" data-tab="<?= $key ?>"
                        aria-selected="<?= $key === 'details' ? 'true' : 'false' ?>" tabindex="<?= $key === 'details' ? '0' : '-1' ?>">
                    <i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $e($label) ?><?php if ($count): ?> <span class="rqn-tab-count"><?= (int)$count ?></span><?php endif; ?>
                </button>
            <?php endforeach; ?>
        </div>

        <div class="rqn-panel" role="tabpanel" id="rqnPanel-details" aria-labelledby="rqnTab-details">
            <dl class="detail-grid">
                <div class="detail-item"><dt class="detail-label">Reference</dt><dd class="detail-value"><?= $e(rqn_ref($r)) ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Project/Program code</dt><dd class="detail-value"><?= $e($r['project_code'] ?: '-') ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Date</dt><dd class="detail-value"><?= $e($fmtDate($r['req_date'])) ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Cash or cheque</dt><dd class="detail-value"><?= $e($r['payment_mode']) ?><?= $r['cheque_no'] !== '' ? ' | No. ' . $e($r['cheque_no']) : '' ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Total</dt><dd class="detail-value"><strong><?= $e(rqn_money((float)$r['total_amount'], $cur)) ?></strong></dd></div>
                <div class="detail-item"><dt class="detail-label">Requested by</dt><dd class="detail-value"><?= $e($r['requester_name']) ?><?= $r['requester_department'] !== '' ? ' <span class="cell-muted">(' . $e($r['requester_department']) . ')</span>' : '' ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Reviewer</dt><dd class="detail-value"><?= $e($r['reviewer_name'] ?: 'Not chosen yet') ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Approver</dt><dd class="detail-value"><?= $e($r['approver_name'] ?: 'Not chosen yet') ?></dd></div>
                <div class="detail-item is-wide"><dt class="detail-label">Description of transaction (incl. payee)</dt><dd class="detail-value rqn-desc-text"><?= $e($r['description'] ?: '-') ?></dd></div>
            </dl>
        </div>

        <div class="rqn-panel" role="tabpanel" id="rqnPanel-items" aria-labelledby="rqnTab-items" hidden>
            <?php $itemCodes = rqn_items_have_codes($items); // older requests only ?>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><?php if ($itemCodes): ?><th>Donor code(s)</th><th>Cost centre(s)</th><th>G.L code(s)</th><?php endif; ?><th>Description</th><th style="text-align:right">Qty</th><th style="text-align:right">Unit cost</th><th style="text-align:right">Total</th></tr></thead>
                    <tbody>
                    <?php foreach ($items as $it): ?>
                        <tr>
                            <?php if ($itemCodes): ?><td><?= $e($it['donor_code']) ?></td><td><?= $e($it['cost_centre']) ?></td><td><?= $e($it['gl_code']) ?></td><?php endif; ?>
                            <td><?= $e($it['description']) ?></td>
                            <td style="text-align:right"><?= $e(rtrim(rtrim(number_format((float)$it['qty'], 2), '0'), '.')) ?></td>
                            <td style="text-align:right;white-space:nowrap"><?= $e(rqn_money((float)$it['unit_cost'], $cur, false)) ?></td>
                            <td style="text-align:right;white-space:nowrap"><?= $e(rqn_money((float)$it['total'], $cur, false)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$items): ?><tr><td colspan="<?= $itemCodes ? 7 : 4 ?>" class="cell-muted">No items yet.</td></tr><?php endif; ?>
                    </tbody>
                    <tfoot><tr><th colspan="<?= $itemCodes ? 6 : 3 ?>" style="text-align:right">Total</th><th style="text-align:right;white-space:nowrap"><?= $e(rqn_money((float)$r['total_amount'], $cur)) ?></th></tr></tfoot>
                </table>
            </div>
        </div>

        <div class="rqn-panel" role="tabpanel" id="rqnPanel-tracking" aria-labelledby="rqnTab-tracking" hidden>
            <?php
            $sigs = [
                ['prepared_signature', 'prepared_signature_mime', null],
                ['reviewed_signature', 'reviewed_signature_mime', 'review_comments'],
                ['approved_signature', 'approved_signature_mime', 'approval_comments'],
            ];
            $stateText = ['done' => 'Signed', 'now' => 'Waiting', 'bad' => 'Stopped', 'todo' => 'Not yet'];
            ?>
            <ol class="rqn-steps">
                <?php foreach ($track['steps'] as $i => $st):
                    [$blobKey, $mimeKey, $commentKey] = $sigs[$i]; ?>
                    <li class="rqn-step is-<?= $st['state'] ?>">
                        <span class="detail-label"><?= $i + 1 ?>. <?= $e($st['label']) ?> by</span>
                        <strong><?= $e($st['who'] ?: 'Not chosen yet') ?></strong>
                        <span class="cell-muted"><?= $e($stateText[$st['state']]) ?><?= $st['when'] ? ' | ' . $e($fmtTime($st['when'])) : '' ?><?= $st['state'] === 'now' && $track['since'] ? ' | for ' . $e(rqn_age($track['since'])) : '' ?></span>
                        <?php if ($st['state'] === 'done' && !empty($r[$blobKey])): ?><img src="<?= $e(pva_data_uri($r[$blobKey], $r[$mimeKey])) ?>" alt="Signature of <?= $e($st['who']) ?>"><?php endif; ?>
                        <?php if ($st['state'] === 'done' && $commentKey && trim((string)$r[$commentKey]) !== ''): ?><div class="cell-muted rqn-desc-text">“<?= $e($r[$commentKey]) ?>”</div><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        </div>

        <div class="rqn-panel" role="tabpanel" id="rqnPanel-history" aria-labelledby="rqnTab-history" hidden>
            <ol class="rqn-history">
                <?php foreach (array_reverse($events) as $ev):
                    [$label, $icon] = $actionLabels[$ev['action']] ?? [ucfirst((string)$ev['action']), 'fa-circle']; ?>
                    <li><i class="fas <?= $icon ?>" aria-hidden="true"></i><div>
                        <strong><?= $e($ev['full_name'] ?? 'Someone') ?></strong> | <?= $e($label) ?>
                        <span class="cell-muted"> | <?= $e($fmtTime($ev['created_at'])) ?></span>
                        <?php if (trim((string)$ev['comments']) !== ''): ?><div class="cell-muted rqn-desc-text"><?= $e($ev['comments']) ?></div><?php endif; ?>
                    </div></li>
                <?php endforeach; ?>
                <?php if (!$events): ?><li class="cell-muted">No activity yet.</li><?php endif; ?>
            </ol>
        </div>

        <div class="rqn-panel" role="tabpanel" id="rqnPanel-form" aria-labelledby="rqnTab-form" hidden>
            <div class="rqn-actions" style="margin-bottom:12px">
                <a class="btn btn-secondary btn-sm" href="requisitions?pdf=<?= $id ?>" target="_blank" rel="noopener"><i class="fas fa-up-right-from-square" aria-hidden="true"></i> Open in new tab</a>
                <a class="btn btn-secondary btn-sm" href="requisitions?pdf=<?= $id ?>&amp;download=1"><i class="fas fa-download" aria-hidden="true"></i> Download PDF</a>
            </div>
            <iframe class="rqn-preview" title="Petty cash request form <?= $e(rqn_ref($r)) ?>" data-src="requisitions?pdf=<?= $id ?>"></iframe>
        </div>
    </div>

    <?php if ($step !== ''): ?>
    <!-- Review / approval modal -->
    <div id="rqnDecideModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="rqnDecideTitle" aria-hidden="true">
        <div class="modal-content">
            <div class="modal-header">
                <h3 id="rqnDecideTitle"><i class="fas fa-signature" aria-hidden="true"></i> <?= $step === 'review' ? 'Review' : 'Approve' ?> <?= $e(rqn_ref($r)) ?></h3>
                <button type="button" class="close" aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button>
            </div>
            <form method="POST" action="requisitions" enctype="multipart/form-data" id="rqnDecide">
                <div class="modal-body">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="decide">
                    <input type="hidden" name="requisition_id" value="<?= $id ?>">
                    <dl class="detail-grid">
                        <div class="detail-item"><dt class="detail-label">Requested by</dt><dd class="detail-value"><?= $e($r['requester_name']) ?></dd></div>
                        <div class="detail-item"><dt class="detail-label">Total</dt><dd class="detail-value"><strong><?= $e(rqn_money((float)$r['total_amount'], $cur)) ?></strong> | <?= count($items) ?> item<?= count($items) === 1 ? '' : 's' ?></dd></div>
                        <div class="detail-item is-wide"><dt class="detail-label">Description</dt><dd class="detail-value rqn-desc-text"><?= $e(rqn_excerpt((string)$r['description'], 400)) ?></dd></div>
                    </dl>
                    <p class="cell-muted"><?= $step === 'review'
                        ? 'Reviewing signs the form and sends it to ' . $e($r['approver_name'] ?? 'the approver') . ' for approval.'
                        : 'Approving signs the form and emails ' . $e($r['requester_name']) . ' the signed PDF.' ?>
                        <a href="requisitions?pdf=<?= $id ?>" target="_blank" rel="noopener">Preview the form</a>.</p>
                    <div class="form-group">
                        <label for="rqnComments">Comments</label>
                        <textarea id="rqnComments" name="comments" class="form-control" rows="3" maxlength="2000" placeholder="Optional when approving; required when returning or rejecting."></textarea>
                    </div>
                    <?= $signBox($step === 'review' ? 'Reviewed by: ' . (string)($_SESSION['full_name'] ?? '') : 'Approved by: ' . (string)($_SESSION['full_name'] ?? '')) ?>
                </div>
                <div class="modal-footer">
                    <button type="submit" name="decision" value="return" class="btn btn-secondary" data-needs-reason><i class="fas fa-rotate-left" aria-hidden="true"></i> Return</button>
                    <button type="submit" name="decision" value="reject" class="btn btn-danger" data-needs-reason><i class="fas fa-ban" aria-hidden="true"></i> Reject</button>
                    <button type="submit" name="decision" value="approve" class="btn btn-primary"><i class="fas fa-check" aria-hidden="true"></i> <?= $step === 'review' ? 'Sign &amp; send for approval' : 'Sign &amp; approve' ?></button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

<?php else:
    /* ------------------------------------------------------------------
     | Lists: statistics cards, tabs, table with progress tracker
     * ------------------------------------------------------------------ */
    $views = ['mine' => ['My petty cash requests', 'fa-user'], 'action' => ['Waiting for me', 'fa-hourglass-half'], 'handled' => ['Reviewed / approved by me', 'fa-signature']];
    if ($canViewAll) {
        $views['all'] = ['All petty cash requests', 'fa-layer-group'];
    }
    if ($canCodes) {
        $views['codes'] = ['Project/Program codes', 'fa-tags'];
    }
    $view = array_key_exists((string)($_GET['view'] ?? ''), $views) ? (string)$_GET['view'] : ($waiting > 0 ? 'action' : 'mine');
    $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
    $statusFilter = (string)($_GET['status'] ?? '');
    $rows = $view === 'codes' ? [] : rqn_list($conn, $uid, $view, $q, $statusFilter);
    $codes = $view === 'codes' ? rqn_codes($conn) : [];
    $statusOptions = ['open' => 'In progress', 'todo' => 'Drafts & returned'] + array_combine(array_keys(RQN_STATUSES), array_keys(RQN_STATUSES));
    $statCard = static function (string $label, string $value, string $icon, string $color, string $href, string $sub = '') use ($e): string {
        return '<div class="stat-card" data-stat-href="' . $e($href) . '"><div class="stat-icon ' . $color . '"><i class="fas ' . $icon . '" aria-hidden="true"></i></div>'
            . '<div class="stat-info"><span class="stat-label">' . $e($label) . '</span><span class="stat-value">' . $e($value) . '</span>'
            . ($sub !== '' ? '<span class="cell-muted" style="font-size:.78rem">' . $e($sub) . '</span>' : '') . '</div></div>';
    };
?>
    <div class="stats-grid reports-stats">
        <?= $statCard('Waiting for my action', (string)$stats['waiting'], 'fa-hourglass-half', 'bg-amber', 'requisitions?view=action') ?>
        <?= $statCard('My petty cash requests in progress', (string)$stats['mine_open'], 'fa-paper-plane', 'bg-blue', 'requisitions?view=mine&status=open') ?>
        <?= $statCard('Drafts & returned to me', (string)$stats['mine_todo'], 'fa-pen-to-square', 'bg-purple', 'requisitions?view=mine&status=todo') ?>
        <?= $statCard('My approved petty cash requests', (string)$stats['mine_approved'], 'fa-circle-check', 'bg-green', 'requisitions?view=mine&status=Approved') ?>
        <?php if ($canViewAll): ?>
            <?= $statCard('In progress, all staff', (string)$stats['all_open'], 'fa-layer-group', 'bg-slate', 'requisitions?view=all&status=open') ?>
            <?= $statCard('Approved this month, all staff', (string)$stats['all_month'], 'fa-calendar-check', 'bg-green', 'requisitions?view=all&status=Approved', $stats['all_month_ugx'] > 0 ? rqn_money((float)$stats['all_month_ugx'], 'UGX') : '') ?>
        <?php endif; ?>
    </div>

    <div class="card">
        <nav class="tab-nav" aria-label="Petty cash request views">
            <?php foreach ($views as $key => [$label, $icon]): ?>
                <a class="tab-btn<?= $view === $key ? ' active' : '' ?>" href="requisitions?view=<?= $key ?>"<?= $view === $key ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $e($label) ?><?php if ($key === 'action' && $waiting): ?> <span class="badge"><?= $waiting ?></span><?php endif; ?></a>
            <?php endforeach; ?>
        </nav>

        <?php if ($view === 'codes'): ?>
        <div class="card-body">
            <div class="rqn-codes-head">
                <p class="cell-muted">These codes fill the Project/Program code dropdown on the petty cash request form. Hidden codes stay on past requests but can no longer be chosen.</p>
                <div class="rqn-actions">
                    <form method="POST" action="requisitions" data-confirm="Add every code already recorded under Projects and Programs? Codes on this list are left as they are." data-confirm-title="Copy from Projects and Programs" data-confirm-ok="Add codes"><?= csrf_field() ?><input type="hidden" name="action" value="code_import">
                        <button type="submit" class="btn btn-secondary"><i class="fas fa-file-import" aria-hidden="true"></i> Copy from Projects &amp; Programs</button></form>
                    <button type="button" class="btn btn-primary" data-code-edit><i class="fas fa-plus" aria-hidden="true"></i> Add code</button>
                </div>
            </div>
            <?php if (!$codes): ?>
                <div class="empty-state"><i class="fas fa-tags" aria-hidden="true"></i><h4>No codes yet</h4><p>Add the first code, or copy the codes already recorded under Projects and Programs.</p></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-stack"<?= sd_list('petty_code') ?>>
                        <thead><tr><th scope="col">Code</th><th scope="col">Project / program</th><th scope="col">Status</th><th scope="col" style="text-align:right">Requests</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                        <tbody>
                        <?php foreach ($codes as $c): $on = (int)$c['is_active'] === 1; ?>
                            <tr<?= sd_row('petty_code', $c) ?>>
                                <td data-label="Code"><strong><?= $e($c['code']) ?></strong></td>
                                <td data-label="Project / program"><?= $e($c['name']) ?></td>
                                <td data-label="Status"><span class="badge <?= $on ? 'badge-success' : 'badge-secondary' ?>"><?= $on ? 'In the dropdown' : 'Hidden' ?></span></td>
                                <td data-label="Requests" style="text-align:right"><?= (int)$c['used'] ?></td>
                                <td data-label="Actions">
                                    <div class="rqn-row-actions">
                                        <button type="button" class="btn btn-secondary btn-sm" data-code-edit data-id="<?= (int)$c['code_id'] ?>" data-code="<?= $e($c['code']) ?>" data-name="<?= $e($c['name']) ?>"><i class="fas fa-pen" aria-hidden="true"></i> Edit</button>
                                        <form method="POST" action="requisitions"><?= csrf_field() ?><input type="hidden" name="action" value="code_toggle"><input type="hidden" name="code_id" value="<?= (int)$c['code_id'] ?>">
                                            <button type="submit" class="btn btn-soft btn-sm"><i class="fas <?= $on ? 'fa-eye-slash' : 'fa-eye' ?>" aria-hidden="true"></i> <?= $on ? 'Hide' : 'Show' ?></button></form>
                                        <form method="POST" action="requisitions" data-confirm="Delete the code <?= $e($c['code']) ?>? Past requests keep it." data-confirm-title="Delete code" data-confirm-ok="Delete" data-confirm-danger><?= csrf_field() ?><input type="hidden" name="action" value="code_delete"><input type="hidden" name="code_id" value="<?= (int)$c['code_id'] ?>">
                                            <button type="submit" class="btn btn-soft btn-sm" title="Delete" aria-label="Delete <?= $e($c['code']) ?>"><i class="fas fa-trash" aria-hidden="true"></i></button></form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?php else: ?>

        <form method="GET" action="requisitions" class="filters-bar card-body">
            <input type="hidden" name="view" value="<?= $e($view) ?>">
            <label class="sr-only" for="rqnQ">Search</label>
            <input id="rqnQ" type="search" name="q" class="form-control" value="<?= $e($q) ?>" placeholder="Search number, project code, description or requester">
            <label class="sr-only" for="rqnStatus">Status</label>
            <select id="rqnStatus" name="status" class="form-control" onchange="this.form.submit()">
                <option value="">All statuses</option>
                <?php foreach ($statusOptions as $value => $label): ?><option value="<?= $e($value) ?>"<?= $statusFilter === $value ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-secondary"><i class="fas fa-filter" aria-hidden="true"></i> Filter</button>
            <?php if ($q !== '' || $statusFilter !== ''): ?><a class="btn btn-soft" href="requisitions?view=<?= $e($view) ?>">Clear</a><?php endif; ?>
        </form>

        <div class="card-body">
            <?php if (!$rows): ?>
                <div class="empty-state">
                    <i class="fas fa-file-invoice" aria-hidden="true"></i>
                    <p><?= $q !== '' || $statusFilter !== '' ? 'No petty cash requests match these filters.' : match ($view) {
                        'action' => 'Nothing is waiting for your review or approval.',
                        'handled' => 'You have not reviewed or approved any petty cash requests yet.',
                        'all' => 'No petty cash requests have been sent yet.',
                        default => 'You have no petty cash requests yet. Use “New petty cash request” to raise one.',
                    } ?></p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-stack"<?= sd_list('requisition') ?>>
                        <thead><tr>
                            <th scope="col">Petty cash request</th>
                            <?php if ($view !== 'mine'): ?><th scope="col">Requested by</th><?php endif; ?>
                            <th scope="col" style="text-align:right">Amount</th>
                            <th scope="col">Status</th>
                            <th scope="col">Progress</th>
                            <th scope="col"><span class="sr-only">Actions</span></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($rows as $row):
                            $rid = (int)$row['requisition_id'];
                            $rowStep = rqn_my_step($row, $uid);
                            $rowEditable = rqn_is_editable($row, $uid); ?>
                            <tr<?= sd_row('requisition', $row) ?>>
                                <td data-label="Petty cash request">
                                    <a href="requisitions?id=<?= $rid ?>"><strong><?= $e(rqn_ref($row)) ?></strong></a>
                                    <div class="cell-muted"><?= $e($row['project_code'] !== '' ? $row['project_code'] . ' | ' : '') ?><?= $e($fmtDate($row['req_date'])) ?></div>
                                    <div class="cell-muted"><?= $e(rqn_excerpt((string)$row['description'], 80)) ?></div>
                                </td>
                                <?php if ($view !== 'mine'): ?><td data-label="Requested by"><?= $e($row['requester_name']) ?></td><?php endif; ?>
                                <td data-label="Amount" style="text-align:right;white-space:nowrap"><strong><?= $e(rqn_money((float)$row['total_amount'], (string)$row['currency'])) ?></strong></td>
                                <td data-label="Status"><?= $statusBadge((string)$row['status']) ?></td>
                                <td data-label="Progress"><?= $tracker($row) ?></td>
                                <td data-label="Actions">
                                    <div class="rqn-row-actions">
                                        <?php if ($rowStep !== ''): ?>
                                            <a class="btn btn-primary btn-sm" href="requisitions?id=<?= $rid ?>&amp;decide=1"><i class="fas fa-signature" aria-hidden="true"></i> <?= $rowStep === 'review' ? 'Review' : 'Approve' ?></a>
                                        <?php elseif ($rowEditable): ?>
                                            <a class="btn btn-secondary btn-sm" href="requisitions?edit=<?= $rid ?>"><i class="fas fa-pen" aria-hidden="true"></i> <?= $row['status'] === 'Returned' ? 'Fix &amp; resend' : 'Edit' ?></a>
                                        <?php endif; ?>
                                        <a class="btn btn-soft btn-sm" href="requisitions?id=<?= $rid ?>" title="Open" aria-label="Open <?= $e(rqn_ref($row)) ?>"><i class="fas fa-eye" aria-hidden="true"></i></a>
                                        <a class="btn btn-soft btn-sm" href="requisitions?pdf=<?= $rid ?>" target="_blank" rel="noopener" title="Form (PDF)" aria-label="PDF of <?= $e(rqn_ref($row)) ?>"><i class="fas fa-file-pdf" aria-hidden="true"></i></a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (count($rows) >= 300): ?><p class="form-hint">Showing the 300 most recent. Use search or a status to narrow down.</p><?php endif; ?>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
<?php endif; ?>
</div>

<?php
/* ------------------------------------------------------------------
 | New / edit petty cash request modal (lists: new; petty cash request page: edit)
 * ------------------------------------------------------------------ */
if (!$r || $canEdit):
    $src = is_array($old) ? $old : ($r ?? []);
    $items = is_array($old) ? array_values(array_filter((array)($old['items'] ?? []), 'is_array')) : ($r ? rqn_items($conn, (int)$r['requisition_id']) : []);
    while (count($items) < 3) {
        $items[] = [];
    }
    $reviewers = rqn_reviewers($conn, $uid);
    $approvers = rqn_approvers($conn, $uid);
    // Suggest the only Finance reviewer / approver when there is just one.
    $defaultReviewer = count($reviewers) === 1 ? (int)$reviewers[0]['user_id'] : 0;
    $reviewerSel = (int)($src['reviewer_id'] ?? 0) ?: ($r ? 0 : $defaultReviewer);
    $approverSel = (int)($src['approver_id'] ?? 0) ?: (!$r && count($approvers) === 1 ? (int)$approvers[0]['user_id'] : 0);
    $currencySel = (string)($src['currency'] ?? 'UGX');
    $modeSel = (string)($src['payment_mode'] ?? 'Cash');
    $codeSel = (string)($src['project_code'] ?? '');
    $codeOptions = rqn_codes($conn, true);
    $savedCode = (string)($r['project_code'] ?? '');
    if ($savedCode !== '' && !in_array($savedCode, array_column($codeOptions, 'code'), true)) {
        array_unshift($codeOptions, ['code' => $savedCode, 'name' => 'already on this request']);
    }
    // Stored DECIMAL ("10.00") or re-posted text -> plain number for the input.
    $numVal = static function ($v): string {
        $v = str_replace([',', ' '], '', trim((string)$v));
        return is_numeric($v) && (float)$v != 0.0 ? (string)(0 + (float)$v) : '';
    };
    $personOptions = static function (array $people, int $selected) use ($e): string {
        $html = '<option value="">' . ($people ? 'Choose a person...' : 'Nobody eligible: ask an Administrator') . '</option>';
        foreach ($people as $p) {
            $meta = trim(($p['job_title'] !== '' ? $p['job_title'] : $p['role']) . ($p['department'] !== '' ? ', ' . $p['department'] : ''));
            $html .= '<option value="' . (int)$p['user_id'] . '"' . ($selected === (int)$p['user_id'] ? ' selected' : '') . '>'
                . $e($p['full_name']) . ($meta !== '' ? ' (' . $e($meta) . ')' : '') . '</option>';
        }
        return $html;
    };
?>
<div id="rqnFormModal" class="modal rqn-form-modal" role="dialog" aria-modal="true" aria-labelledby="rqnFormTitle" aria-hidden="true">
    <div class="modal-content">
        <div class="modal-header">
            <h3 id="rqnFormTitle"><i class="fas fa-file-invoice" aria-hidden="true"></i> <?= $r ? 'Edit ' . $e(rqn_ref($r)) : 'New petty cash request' ?></h3>
            <button type="button" class="close" aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <form method="POST" action="requisitions" enctype="multipart/form-data" id="rqnForm">
            <div class="rqn-mtabs" role="tablist" aria-label="Petty cash request form steps">
                <?php foreach (['details' => 'Details', 'items' => 'Items', 'approval' => 'Approval &amp; signature'] as $n => $label): ?>
                    <button type="button" role="tab" id="rqnFTab-<?= $n ?>" aria-controls="rqnFPanel-<?= $n ?>" data-ftab="<?= $n ?>"
                            aria-selected="<?= $n === 'details' ? 'true' : 'false' ?>" tabindex="<?= $n === 'details' ? '0' : '-1' ?>">
                        <span class="rqn-mtab-no" aria-hidden="true"><?= array_search($n, ['details', 'items', 'approval'], true) + 1 ?></span> <?= $label ?>
                        <?php if ($n === 'items'): ?><span class="rqn-tab-count" id="rqnItemCount">0</span><?php endif; ?>
                    </button>
                <?php endforeach; ?>
            </div>
            <div class="modal-body">
                <?= csrf_field() ?>
                <input type="hidden" name="requisition_id" value="<?= (int)($r['requisition_id'] ?? 0) ?>">
                <?php if ($r && $r['status'] === 'Returned' && trim((string)$r['return_reason']) !== ''): ?>
                    <div class="alert alert-warning"><strong>Returned for changes:</strong> <?= $e($r['return_reason']) ?></div>
                <?php endif; ?>

                <div role="tabpanel" id="rqnFPanel-details" aria-labelledby="rqnFTab-details" data-panel="details">
                    <div class="rqn-grid">
                        <div class="form-group">
                            <label for="rqnProject">Project/Program code</label>
                            <select id="rqnProject" name="project_code" class="form-control"<?= $codeOptions ? '' : ' aria-describedby="rqnProjectHint"' ?>>
                                <option value=""><?= $codeOptions ? 'Choose a code...' : 'No codes set up yet' ?></option>
                                <?php foreach ($codeOptions as $c): ?><option value="<?= $e($c['code']) ?>"<?= $codeSel === (string)$c['code'] ? ' selected' : '' ?>><?= $e($c['code'] . ($c['name'] !== '' ? ' - ' . $c['name'] : '')) ?></option><?php endforeach; ?>
                            </select>
                            <?php if (!$codeOptions): ?><p class="form-hint" id="rqnProjectHint"><?= $canCodes ? '<a href="requisitions?view=codes" style="text-decoration:underline">Set up the codes</a>' : 'Ask Finance or an Administrator to set up the codes.' ?></p><?php endif; ?>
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
                        <div class="form-group">
                            <label for="rqnCurrency">Currency</label>
                            <select id="rqnCurrency" name="currency" class="form-control" aria-describedby="rqnCurrencyHint">
                                <option value="UGX" selected>UGX (Uganda shillings)</option>
                            </select>
                            <p class="form-hint" id="rqnCurrencyHint">Petty cash is paid in UGX only.</p>
                        </div>
                        <div class="form-group" id="rqnChequeGroup"<?= $modeSel === 'Cheque' ? '' : ' hidden' ?>>
                            <label for="rqnCheque">Cheque no.</label>
                            <input id="rqnCheque" name="cheque_no" class="form-control" maxlength="60" value="<?= $e($src['cheque_no'] ?? '') ?>" placeholder="If known">
                        </div>
                        <div class="form-group is-wide">
                            <label for="rqnDescription" class="required">Description of transaction (include payee)</label>
                            <textarea id="rqnDescription" name="description" class="form-control" rows="4" maxlength="5000" placeholder="What is being requested, why, and who is to be paid."><?= $e($src['description'] ?? '') ?></textarea>
                        </div>
                    </div>
                </div>

                <div role="tabpanel" id="rqnFPanel-items" aria-labelledby="rqnFTab-items" data-panel="items" hidden>
                    <div class="rqn-item-head" aria-hidden="true"><span>Description</span><span class="num">Qty</span><span class="num">Unit cost</span><span class="num">Total</span><span></span></div>
                    <div class="rqn-item-list" id="rqnItems">
                        <?php foreach ($items as $i => $it): ?>
                            <div class="rqn-item" data-item>
                                <div class="rqn-item-main">
                                    <input class="form-control" name="items[<?= $i ?>][description]" maxlength="500" value="<?= $e($it['description'] ?? '') ?>" placeholder="Item description" aria-label="Item description">
                                    <input class="form-control num" name="items[<?= $i ?>][qty]" inputmode="decimal" value="<?= $e($numVal($it['qty'] ?? '')) ?>" placeholder="0" aria-label="Quantity" data-qty>
                                    <input class="form-control num" name="items[<?= $i ?>][unit_cost]" inputmode="decimal" value="<?= $e($numVal($it['unit_cost'] ?? '')) ?>" placeholder="0" aria-label="Unit cost" data-unit>
                                    <output class="rqn-line-total" data-line-total>0</output>
                                    <button type="button" class="btn btn-sm btn-soft rqn-item-remove" data-remove-row aria-label="Remove item" title="Remove item"><i class="fas fa-trash-can" aria-hidden="true"></i></button>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="rqn-items-foot">
                        <button type="button" class="btn btn-sm btn-secondary" id="rqnAddRow"><i class="fas fa-plus" aria-hidden="true"></i> Add item</button>
                        <div class="rqn-grand"><span>Total</span> <strong id="rqnGrandTotal">0</strong></div>
                    </div>
                </div>

                <div role="tabpanel" id="rqnFPanel-approval" aria-labelledby="rqnFTab-approval" data-panel="approval" hidden>
                    <div class="rqn-grid">
                        <div class="form-group">
                            <label for="rqnReviewer" class="required">Reviewer</label>
                            <select id="rqnReviewer" name="reviewer_id" class="form-control"><?= $personOptions($reviewers, $reviewerSel) ?></select>
                            <p class="form-hint">Finance or Accountant only. Checks the request first.</p>
                        </div>
                        <div class="form-group">
                            <label for="rqnApprover" class="required">Approver</label>
                            <select id="rqnApprover" name="approver_id" class="form-control"><?= $personOptions($approvers, $approverSel) ?></select>
                            <p class="form-hint">Executive Director, an Administrator or the Chief Operations Officer. Gives final approval after the review.</p>
                        </div>
                        <div class="form-group is-wide">
                            <?= $signBox('Prepared by: ' . (string)($_SESSION['full_name'] ?? '')) ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer rqn-form-foot">
                <button type="submit" name="action" value="save" class="btn btn-soft" formnovalidate><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save draft</button>
                <span class="rqn-foot-gap"></span>
                <button type="button" class="btn btn-secondary" data-fprev hidden><i class="fas fa-arrow-left" aria-hidden="true"></i> Back</button>
                <button type="button" class="btn btn-primary" data-fnext>Next <i class="fas fa-arrow-right" aria-hidden="true"></i></button>
                <button type="submit" name="action" value="submit" class="btn btn-primary" data-fsend hidden><i class="fas fa-paper-plane" aria-hidden="true"></i> Sign &amp; send</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if (!$r && $canCodes): ?>
<!-- Add / edit a project/program code -->
<div id="rqnCodeModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="rqnCodeTitle" aria-hidden="true">
    <div class="modal-content" style="max-width:480px">
        <div class="modal-header">
            <h3 id="rqnCodeTitle">Add code</h3>
            <button type="button" class="close" aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <form method="POST" action="requisitions">
            <div class="modal-body">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="code_save">
                <input type="hidden" name="code_id" id="rqnCodeId" value="0">
                <div class="form-group">
                    <label for="rqnCodeCode" class="required">Code</label>
                    <input id="rqnCodeCode" name="code" class="form-control" maxlength="60" required placeholder="e.g. HC-ACC-24">
                </div>
                <div class="form-group">
                    <label for="rqnCodeName" class="required">Project or program name</label>
                    <input id="rqnCodeName" name="name" class="form-control" maxlength="190" required>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('rqnCodeModal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save code</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    /* Project/program codes: one modal to add or edit. */
    document.querySelectorAll('[data-code-edit]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('rqnCodeTitle').textContent = btn.dataset.id ? 'Edit code' : 'Add code';
            document.getElementById('rqnCodeId').value = btn.dataset.id || '0';
            document.getElementById('rqnCodeCode').value = btn.dataset.code || '';
            document.getElementById('rqnCodeName').value = btn.dataset.name || '';
            openModal('rqnCodeModal');
        });
    });

    /* Tabs on the petty cash request page (arrow keys; the #hash remembers the tab). */
    document.querySelectorAll('[data-rqn-tabs]').forEach(function (wrap) {
        const tabs = Array.from(wrap.querySelectorAll('[role="tab"]'));
        const select = function (tab, focus) {
            tabs.forEach(function (t) {
                const on = t === tab;
                t.setAttribute('aria-selected', on ? 'true' : 'false');
                t.tabIndex = on ? 0 : -1;
                const panel = document.getElementById(t.getAttribute('aria-controls'));
                panel.hidden = !on;
                if (on) {
                    const frame = panel.querySelector('iframe[data-src]');
                    if (frame && !frame.getAttribute('src')) frame.src = frame.dataset.src;
                }
            });
            if (focus) tab.focus();
            history.replaceState(null, '', location.pathname + location.search + '#' + tab.dataset.tab);
        };
        tabs.forEach(function (tab, i) {
            tab.addEventListener('click', function () { select(tab, false); });
            tab.addEventListener('keydown', function (ev) {
                const step = ev.key === 'ArrowRight' ? 1 : ev.key === 'ArrowLeft' ? -1 : 0;
                if (ev.key === 'Home' || ev.key === 'End') {
                    ev.preventDefault();
                    select(tabs[ev.key === 'Home' ? 0 : tabs.length - 1], true);
                } else if (step) {
                    ev.preventDefault();
                    select(tabs[(i + step + tabs.length) % tabs.length], true);
                }
            });
        });
        const fromHash = tabs.find(function (t) { return '#' + t.dataset.tab === location.hash; });
        if (fromHash) select(fromHash, false);
    });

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

    /* Petty cash request form modal: step tabs, line totals, add / remove items, checks before sending. */
    const form = document.getElementById('rqnForm');
    if (form) {
        const body = document.getElementById('rqnItems');
        const currency = document.getElementById('rqnCurrency');
        const ftabs = Array.from(form.querySelectorAll('[data-ftab]'));
        const prevBtn = form.querySelector('[data-fprev]');
        const nextBtn = form.querySelector('[data-fnext]');
        const sendBtn = form.querySelector('[data-fsend]');
        let current = 0;

        const showStep = function (index, focusTab) {
            current = Math.max(0, Math.min(ftabs.length - 1, index));
            ftabs.forEach(function (t, i) {
                const on = i === current;
                t.setAttribute('aria-selected', on ? 'true' : 'false');
                t.tabIndex = on ? 0 : -1;
                t.classList.toggle('is-past', i < current);
                document.getElementById(t.getAttribute('aria-controls')).hidden = !on;
            });
            prevBtn.hidden = current === 0;
            nextBtn.hidden = current === ftabs.length - 1;
            sendBtn.hidden = current !== ftabs.length - 1;
            form.querySelector('.modal-body').scrollTop = 0;
            if (focusTab) ftabs[current].focus();
        };
        const showPanel = function (key) {
            const i = ftabs.findIndex(function (t) { return t.dataset.ftab === key; });
            if (i !== -1) showStep(i, false);
        };
        ftabs.forEach(function (tab, i) {
            tab.addEventListener('click', function () { showStep(i, false); });
            tab.addEventListener('keydown', function (ev) {
                const step = ev.key === 'ArrowRight' ? 1 : ev.key === 'ArrowLeft' ? -1 : 0;
                if (step) { ev.preventDefault(); showStep((i + step + ftabs.length) % ftabs.length, true); }
            });
        });
        prevBtn.addEventListener('click', function () { showStep(current - 1, false); });
        nextBtn.addEventListener('click', function () { showStep(current + 1, false); });
        // A browser validation error in a hidden tab: show that tab first.
        form.addEventListener('invalid', function (ev) {
            const panel = ev.target.closest('[data-panel]');
            if (panel && panel.hidden) showPanel(panel.dataset.panel);
        }, true);

        const num = function (v) { const n = parseFloat(String(v).replace(/[ ,]/g, '')); return isFinite(n) ? n : 0; };
        const fmt = function (n) {
            const whole = ['UGX', 'KES'].indexOf(currency.value) !== -1;
            return n.toLocaleString(undefined, { minimumFractionDigits: whole ? 0 : 2, maximumFractionDigits: whole ? 0 : 2 });
        };
        let grand = 0;
        const recalc = function () {
            grand = 0;
            let filled = 0;
            body.querySelectorAll('[data-item]').forEach(function (row) {
                const t = Math.round(num(row.querySelector('[data-qty]').value) * num(row.querySelector('[data-unit]').value) * 100) / 100;
                row.querySelector('[data-line-total]').textContent = fmt(t);
                grand += t;
                if (t > 0 || row.querySelector('input').value.trim() !== '') filled++;
            });
            document.getElementById('rqnGrandTotal').textContent = currency.value + ' ' + fmt(grand);
            document.getElementById('rqnItemCount').textContent = filled;
        };
        let next = body.querySelectorAll('[data-item]').length;
        document.getElementById('rqnAddRow').addEventListener('click', function () {
            if (body.querySelectorAll('[data-item]').length >= <?= RQN_MAX_ITEMS ?>) return;
            const row = body.querySelector('[data-item]').cloneNode(true);
            row.querySelectorAll('input').forEach(function (input) {
                input.value = '';
                input.name = input.name.replace(/items\[\d+\]/, 'items[' + next + ']');
            });
            next++;
            body.appendChild(row);
            row.querySelector('input').focus();
            recalc();
        });
        body.addEventListener('click', function (ev) {
            const btn = ev.target.closest('[data-remove-row]');
            if (!btn) return;
            const row = btn.closest('[data-item]');
            if (body.querySelectorAll('[data-item]').length > 1) { row.remove(); } else { row.querySelectorAll('input').forEach(function (i) { i.value = ''; }); }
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
            let tab = '';
            if (!document.getElementById('rqnDescription').value.trim()) { msg = 'Describe the transaction, including the payee.'; tab = 'details'; }
            else if (grand <= 0) { msg = 'Add at least one item with a quantity and unit cost.'; tab = 'items'; }
            else if (!reviewer.value || !approver.value) { msg = 'Choose a reviewer and an approver.'; tab = 'approval'; }
            else if (reviewer.value === approver.value) { msg = 'The reviewer and the approver must be different people.'; tab = 'approval'; }
            if (msg) {
                ev.preventDefault();
                showPanel(tab);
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

    /* Open the right modal when arriving from a link (?new=1, ?edit=ID, ?decide=1). */
    window.addEventListener('load', function () {
        <?php if ($openForm): ?>openModal('rqnFormModal');<?php endif; ?>
        <?php if ($openDecide): ?>openModal('rqnDecideModal');<?php endif; ?>
    });
})();
</script>
<?php include 'includes/footer.php'; ?>
