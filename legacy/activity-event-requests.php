<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Concept Notes
|--------------------------------------------------------------------------
| Staff submit an activity/event concept with its budget, choose a Reviewer,
| an Authoriser and an Approver, and sign. Each signs in turn; on approval
| the concept note PDF is available and Procurement is notified.
| Workflow: includes/activity-requests.php. PDF: includes/activity-request-pdf.php.
|
|   activity-event-requests                 stats, tabbed lists with tracker
|   activity-event-requests?new=1           ... with the new request modal open
|   activity-event-requests?id=ID           tabbed request page
|   activity-event-requests?id=ID&decide=1  ... with the sign-off modal open
|   activity-event-requests?edit=ID         ... with the resubmit modal open (Returned)
|   activity-event-requests?concept_pdf=ID  approved concept note (PDF)
|   activity-event-requests?budget_template=1  budget lines CSV template (Finance)
*/

$page_title = 'Concept Notes';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/activity-requests.php';
check_login();

$uid = (int)($_SESSION['user_id'] ?? 0);
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

if (($_GET['budget_template'] ?? '') === '1') {
    if (!aer_has_role(['Administrator', 'Finance', 'Accountant'])) {
        http_response_code(403);
        exit('Finance access required.');
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="project-program-budget-template.csv"');
    $out = fopen('php://output', 'wb');
    fputcsv($out, ['entity_type', 'entity_code', 'activity_name', 'fiscal_year', 'currency', 'allocated_amount']);
    fputcsv($out, ['Project', 'PRJ-001', 'Example activity', date('Y'), 'UGX', '1000000']);
    fputcsv($out, ['Program', 'PRG-001', 'Example activity', date('Y'), 'UGX', '500000']);
    fclose($out);
    exit;
}

if (!aer_ensure_schema($conn)) {
    include 'includes/header.php'; ?>
    <div class="card"><div class="card-body"><div class="alert alert-warning">Concept notes are unavailable: the request tables or signature columns are missing. Ask an Administrator to run the activity request migrations (database/migrations/2026_10_24_activity_*.sql and 2026_12_02_activity_request_signers.sql).</div></div></div>
    <?php include 'includes/footer.php';
    exit;
}

// Live status check for auto-refresh: {statuses: {id: "status|updated_at"}, waiting: n}.
if (isset($_GET['status_poll'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $ids = array_slice(array_values(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? ''))))), 0, 300);
    $out = ['statuses' => (object)[], 'waiting' => aer_waiting_count($conn, $uid)];
    if ($ids) {
        $rows = $conn->query('SELECT request_id, status, created_by, reviewer_id, verifier_id, authoriser_id, approver_id, updated_at FROM activity_event_requests WHERE request_id IN (' . implode(',', $ids) . ')');
        $map = [];
        foreach ($rows ? $rows->fetch_all(MYSQLI_ASSOC) : [] as $row) {
            if (aer_can_view($row, $uid)) {
                $map[(string)$row['request_id']] = (string)$row['status'];
            }
        }
        $out['statuses'] = (object)$map;
    }
    echo json_encode($out);
    exit;
}

// Approved concept note as PDF; must run before any page output.
if (isset($_GET['concept_pdf'])) {
    require_once __DIR__ . '/includes/activity-request-pdf.php';
    aer_concept_note_pdf($conn, (int)$_GET['concept_pdf'], $uid, (string)($_SESSION['role_name'] ?? $_SESSION['role'] ?? ''));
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
    $id = (int)($_POST['request_id'] ?? 0);
    try {
        $result = match ($action) {
            'submit' => aer_submit($conn, $uid, $_POST),
            'resubmit' => aer_resubmit($conn, $uid, $id, $_POST),
            'review' => aer_decide($conn, $uid, $id, (string)($_POST['decision'] ?? ''), (string)($_POST['comments'] ?? '')),
            'remind' => aer_remind($conn, $uid, $id),
            default => ['ok' => false, 'message' => 'Unknown action.', 'id' => 0],
        };
    } catch (Throwable $ex) {
        error_log('[activity-requests] ' . $action . ': ' . $ex->getMessage());
        $result = ['ok' => false, 'message' => 'The request could not be completed. Please try again or contact an administrator.', 'id' => $id];
    }
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];

    if (!$result['ok'] && in_array($action, ['submit', 'resubmit'], true)) {
        // Keep what was typed (not the signature) and reopen the form.
        $_SESSION['aer_old'] = array_diff_key($_POST, array_flip(['csrf_token', 'signature_data', 'action']));
        $target = $action === 'submit' ? 'activity-event-requests?new=1' : 'activity-event-requests?edit=' . $id;
    } elseif (!$result['ok'] && $action === 'review') {
        $target = 'activity-event-requests?id=' . $id . '&decide=1';
    } elseif ((int)$result['id'] > 0) {
        $target = 'activity-event-requests?id=' . (int)$result['id'];
    } else {
        $target = 'activity-event-requests';
    }
    header('Location: ' . $target, true, 303);
    exit;
}

/*
|--------------------------------------------------------------------------
| What to show
|--------------------------------------------------------------------------
*/
$seeAll = aer_can_see_all();
$old = $_SESSION['aer_old'] ?? null;
unset($_SESSION['aer_old']);

$r = null;
$openForm = isset($_GET['new']);
if (isset($_GET['id']) || isset($_GET['edit'])) {
    $r = aer_find($conn, (int)($_GET['id'] ?? $_GET['edit']));
    if (!$r || !aer_can_view($r, $uid)) {
        $_SESSION['notification'] = ['message' => 'Request not found.', 'type' => 'warning'];
        header('Location: activity-event-requests', true, 303);
        exit;
    }
    $openForm = false;
}
$canResubmit = $r !== null && (int)$r['created_by'] === $uid && $r['status'] === 'Returned';
if (isset($_GET['edit']) && $r) {
    if ($canResubmit) {
        $openForm = true;
    } else {
        $_SESSION['notification'] = ['message' => 'Only a returned request can be edited, by its requester.', 'type' => 'warning'];
    }
}
$myStage = $r ? aer_my_stage($r, $uid) : null;
$openDecide = $myStage !== null && isset($_GET['decide']);
$stats = aer_stats($conn, $uid, $seeAll);
$fxRate = ims_usd_ugx_rate($conn);

$statusBadge = static fn(string $s, int $flow = 2): string => $s === 'Approved' && $flow >= 3 ? '<span class="badge badge-success">Authorised by ED</span>' : '<span class="badge ' . (AER_STATUS_BADGES[$s] ?? 'badge-secondary') . '">' . htmlspecialchars(match ($s) {
    'Supervisor Review' => 'In review', 'Verification' => 'Awaiting verification', 'Finance Review' => 'Awaiting authorisation', 'Director Approval' => 'Awaiting approval', default => $s,
}) . '</span>';
$fmtDate = static fn($v): string => $v ? date('j M Y', (int)strtotime((string)$v)) : '';
$fmtTime = static fn($v): string => $v ? date('j M Y, H:i', (int)strtotime((string)$v)) : '';
$money = static fn($amount, string $cur): string => strtoupper($cur) . ' ' . number_format((float)$amount, in_array(strtoupper($cur), ['UGX', 'KES', 'TZS', 'RWF'], true) ? 0 : 2);
$usdHint = static function ($amount, string $cur) use ($fxRate): string {
    if (strtoupper($cur) !== 'UGX') {
        return '';
    }
    $usd = ims_convert_amount((float)$amount, 'UGX', 'USD', $fxRate);
    return $usd === null ? '' : 'about USD ' . number_format($usd, 2);
};
$mySignature = pva_profile_signature($conn, $uid);
$mySignatureUri = $mySignature ? pva_data_uri($mySignature['data'], $mySignature['mime']) : '';

/** Signature box: profile signature by default, or draw / upload. */
$signBox = static function (string $label) use ($e, $mySignatureUri): string {
    ob_start(); ?>
    <div class="aer-sign" data-aer-sign data-profile="<?= $e($mySignatureUri) ?>">
        <span class="detail-label"><?= $e($label) ?></span>
        <img class="aer-sign-img" data-sign-preview alt="Your signature"<?= $mySignatureUri === '' ? ' hidden' : ' src="' . $e($mySignatureUri) . '"' ?>>
        <canvas class="aer-sign-canvas" width="440" height="130" data-sign-canvas aria-label="Draw your signature"<?= $mySignatureUri === '' ? '' : ' hidden' ?>></canvas>
        <input type="hidden" name="signature_data" data-sign-value>
        <div class="aer-sign-tools">
            <?php if ($mySignatureUri !== ''): ?><button type="button" class="btn btn-sm btn-secondary" data-sign-profile><i class="fas fa-id-card" aria-hidden="true"></i> Profile signature</button><?php endif; ?>
            <button type="button" class="btn btn-sm btn-secondary" data-sign-draw><i class="fas fa-pen" aria-hidden="true"></i> <?= $mySignatureUri === '' ? 'Clear' : 'Draw' ?></button>
            <label class="btn btn-sm btn-secondary"><i class="fas fa-upload" aria-hidden="true"></i> Upload<input type="file" name="signature_file" accept="image/png,image/jpeg" hidden data-sign-file></label>
        </div>
        <p class="form-hint" data-sign-hint><?= $mySignatureUri !== '' ? 'Your profile signature will be used. Draw or upload to use a different one.' : 'Draw your signature in the box, or upload a PNG/JPEG image (max 2 MB).' ?></p>
    </div>
    <?php return (string)ob_get_clean();
};

/** Progress tracker: Prepared -> Reviewed -> Verified -> Approved -> Authorised (flow 2). */
$tracker = static function (array $row, bool $compact = true) use ($e): string {
    $t = aer_track($row);
    $icons = ['done' => 'fa-check', 'now' => 'fa-hourglass-half', 'bad' => 'fa-xmark'];
    $words = ['done' => 'done', 'now' => 'in progress', 'bad' => 'stopped', 'todo' => 'not yet'];
    $html = '<div class="aer-track' . ($compact ? ' is-compact' : '') . '"><ol class="aer-track-steps">';
    foreach ($t['steps'] as $i => $st) {
        $html .= '<li class="is-' . $st['state'] . '" title="' . $e($st['label'] . ($st['who'] !== '' ? ': ' . $st['who'] : '')) . '"><span class="aer-dot">'
            . (isset($icons[$st['state']]) ? '<i class="fas ' . $icons[$st['state']] . '" aria-hidden="true"></i>' : (string)($i + 1))
            . '</span><span class="aer-track-label">' . $e($st['label']) . '<span class="sr-only"> (' . $words[$st['state']] . ')</span>'
            . (!$compact && $st['who'] !== '' ? '<small>' . $e($st['who']) . '</small>' : '') . '</span></li>';
    }
    $pending = aer_stage($row) !== null;
    $age = aer_age($t['since']);
    return $html . '</ol><div class="aer-track-note">' . $e($t['note'])
        . ($pending && $t['holder'] !== '' ? ' | with <strong>' . $e($t['holder']) . '</strong>' : '')
        . ($age !== '' ? ' | ' . $e($pending ? 'for ' . $age : ($age === 'just now' ? $age : $age . ' ago')) : '')
        . '</div></div>';
};

include 'includes/header.php';
?>
<style>
/* Only what the global styles do not cover: tracker, signature pad, form steps, budget rows. */
.page-stack [hidden],#aerFormModal [hidden],#aerDecideModal [hidden]{display:none !important}
.aer-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:0 16px}
.aer-grid .is-wide{grid-column:1/-1}
.aer-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.aer-actions form{margin:0}
.aer-row-actions{display:flex;gap:6px;justify-content:flex-end}
.aer-title-cell{max-width:280px}
.aer-title-cell a{font-weight:600}
.aer-track-steps{display:flex;align-items:flex-start;list-style:none;margin:0;padding:0}
.aer-track-steps li{display:flex;align-items:center;gap:6px}
.aer-track-steps li+li::before{content:"";width:14px;height:2px;background:var(--ink-200,#cbd5e1);margin:0 5px;flex:none;align-self:center}
.aer-track-steps li.is-done::before,.aer-track-steps li.is-now::before{background:#16a34a}
.aer-dot{width:22px;height:22px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;background:var(--ink-100,#e2e8f0);color:var(--ink-500,#64748b);flex:none}
.is-done .aer-dot{background:#dcfce7;color:#15803d}.is-now .aer-dot{background:#fef3c7;color:#b45309;box-shadow:0 0 0 3px rgba(245,158,11,.18)}.is-bad .aer-dot{background:#fee2e2;color:#b91c1c}
.aer-track-label{font-size:.82rem;font-weight:600;display:flex;flex-direction:column;line-height:1.25}
.aer-track-label small{font-weight:400;color:var(--ink-500,#64748b)}
.aer-track.is-compact .aer-track-label{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.aer-track-note{font-size:.8rem;color:var(--ink-500,#64748b);margin-top:5px}
.aer-track:not(.is-compact) .aer-track-steps{flex-wrap:wrap;row-gap:10px}
.aer-track:not(.is-compact) .aer-track-steps li+li::before{width:40px}
.aer-track:not(.is-compact) .aer-dot{width:30px;height:30px;font-size:12px}
.aer-head{display:flex;flex-wrap:wrap;gap:16px 24px;justify-content:space-between;align-items:flex-start}
.aer-head h2{margin:2px 0 4px;font-size:1.35rem}
.aer-tabs{padding:0}
.aer-tablist,.aer-mtabs{display:flex;gap:2px;padding:0 12px;border-bottom:1px solid var(--border,#e2e8f0);overflow-x:auto;overflow-y:hidden}
.aer-mtabs{padding:0 20px;background:var(--surface-muted,#f8fafc)}
.aer-tablist [role=tab],.aer-mtabs [role=tab]{appearance:none;background:none;border:0;border-bottom:2px solid transparent;margin-bottom:-1px;padding:13px 12px;font:inherit;font-size:14px;font-weight:600;color:var(--ink-500,#64748b);cursor:pointer;white-space:nowrap;display:inline-flex;align-items:center;gap:7px}
.aer-mtabs [role=tab]{font-size:13.5px;padding:12px 9px}
.aer-tablist [role=tab]:hover,.aer-mtabs [role=tab]:hover{color:var(--ink-900,#0f172a)}
.aer-tablist [role=tab][aria-selected=true],.aer-mtabs [role=tab][aria-selected=true]{color:var(--brand-700,#3730a3);border-bottom-color:var(--brand-600,#4f46e5)}
.aer-tablist [role=tab]:focus-visible,.aer-mtabs [role=tab]:focus-visible{outline:2px solid var(--brand-500,#6366f1);outline-offset:-4px;border-radius:6px}
.aer-count{min-width:20px;padding:1px 7px;border-radius:99px;background:var(--ink-100,#e2e8f0);color:var(--ink-600,#475569);font-size:11px;font-weight:700;text-align:center}
.aer-step-no{width:20px;height:20px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;font-size:11px;background:var(--ink-100,#e2e8f0);color:var(--ink-600,#475569)}
.aer-mtabs [aria-selected=true] .aer-step-no{background:var(--brand-600,#4f46e5);color:#fff}
.aer-mtabs .is-past .aer-step-no{background:#dcfce7;color:#15803d}
.aer-panel{padding:20px}
.aer-text{white-space:pre-wrap;line-height:1.6}
.aer-section-title{font-size:.78rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--ink-500,#64748b);margin:0 0 6px}
.aer-concept>div+div{margin-top:18px}
.aer-steps{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(auto-fit,minmax(min(200px, 100%),1fr));gap:12px}
.aer-step{border:1px solid var(--ink-100,#e2e8f0);border-radius:10px;padding:14px;display:flex;flex-direction:column;gap:4px}
.aer-step.is-done{border-color:#bbf7d0;background:#f0fdf4}.aer-step.is-now{border-color:#fde68a;background:#fffbeb}.aer-step.is-bad{border-color:#fecaca;background:#fef2f2}
.aer-step img{display:block;max-width:180px;max-height:56px;margin-top:6px;background:#fff}
.aer-history{list-style:none;margin:20px 0 0;padding:0;font-size:.92rem}
.aer-history li{padding:10px 0;border-bottom:1px solid var(--ink-100,#e2e8f0);display:flex;gap:10px}
.aer-history li:last-child{border-bottom:0}
.aer-history i{color:var(--ink-400,#94a3b8);margin-top:3px;width:18px;text-align:center}
.aer-sign{display:flex;flex-direction:column;gap:6px;margin-top:8px}
.aer-sign-img{max-width:280px;max-height:90px;border:1px solid var(--ink-100,#e2e8f0);border-radius:6px;background:#fff;padding:4px}
.aer-sign-canvas{display:block;width:100%;max-width:440px;height:130px;border:1px solid var(--ink-100,#e2e8f0);border-radius:6px;background:#fff;touch-action:none;cursor:crosshair}
.aer-sign-tools{display:flex;gap:6px;flex-wrap:wrap}
.aer-sign-tools label.btn{margin:0;text-transform:none;letter-spacing:normal;font-size:12px;font-weight:600;color:inherit}
#aerFormModal .modal-content{max-width:760px}
#aerFormModal .modal-body{height:min(60vh,540px);overflow:auto}
.aer-item-head,.aer-item{display:grid;grid-template-columns:minmax(0,1fr) 80px 120px 110px 32px;gap:6px;align-items:center}
.aer-item-head{font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--ink-500,#64748b);padding:0 9px 6px}
.aer-item-list{display:flex;flex-direction:column;gap:8px}
.aer-item{border:1px solid var(--ink-100,#e2e8f0);border-radius:8px;padding:8px;background:#fff}
.aer-item .form-control{padding:6px 8px;font-size:.88rem;min-width:0}
.aer-item .num,.aer-item-head .num{text-align:right}
.aer-line-total{text-align:right;font-weight:600;font-size:.88rem;white-space:nowrap}
.aer-items-foot{display:flex;justify-content:space-between;align-items:center;margin-top:12px;gap:12px}
.aer-grand strong{font-size:1.1rem;margin-left:6px}
.aer-readonly{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin:0 0 16px}
.aer-readonly div{padding:10px 12px;border-radius:8px;background:var(--surface-muted,#f8fafc)}
.aer-foot{display:flex;gap:8px;align-items:center}.aer-foot-gap{flex:1}
@media(max-width:640px){.aer-grid,.aer-readonly{grid-template-columns:1fr}.aer-item-head{display:none}.aer-item{grid-template-columns:1fr 1fr 32px}.aer-item>input:first-child{grid-column:1/-1}.aer-line-total{grid-column:1/3;text-align:left}}
</style>

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-calendar-check" aria-hidden="true"></i> Concept Notes</h1>
            <p>Submit an activity or event concept with its budget. Choose who reviews, authorises and approves it; each signs in turn.</p>
        </div>
        <div class="hero-actions">
            <?php if ($r): ?>
                <a href="activity-event-requests" class="btn"><i class="fas fa-arrow-left" aria-hidden="true"></i> All requests</a>
                <a href="activity-event-requests?new=1" class="btn btn-primary"><i class="fas fa-plus" aria-hidden="true"></i> New request</a>
            <?php else: ?>
                <button type="button" class="btn btn-primary" onclick="openModal('aerFormModal')"><i class="fas fa-plus" aria-hidden="true"></i> New request</button>
            <?php endif; ?>
        </div>
    </div>

<?php if ($r):
    /* ------------------------------------------------------------------
     | One request: summary + tracker, then tabs
     * ------------------------------------------------------------------ */
    $id = (int)$r['request_id'];
    $reviews = aer_reviews($conn, $id);
    $parts = aer_parse_concept((string)$r['concept']);
    $cur = strtoupper((string)$r['currency']);
    $status = (string)$r['status'];
    $isRequester = (int)$r['created_by'] === $uid;
    $dates = $fmtDate($r['start_date']) . (!empty($r['end_date']) && $r['end_date'] !== $r['start_date'] ? ' - ' . $fmtDate($r['end_date']) : '');
    $track = aer_track($r);
    $lastApproved = [];
    foreach ($reviews as $v) {
        if ($v['action'] === 'Approved') {
            $lastApproved[(string)$v['stage']] = $v;
        }
    }
    $tabs = ['details' => ['Details', 'fa-circle-info', 0], 'concept' => ['Concept', 'fa-lightbulb', 0],
        'budget' => ['Budget', 'fa-coins', count($parts['items'])], 'signatures' => ['Signatures & history', 'fa-signature', count($reviews)]];
    $canDiscuss = fap_can_discuss($conn, 'concept', $id, $uid);
    if ($canDiscuss) {
        $tabs['discussion'] = ['Internal Discussion', 'fa-lock', 0];
    }
?>
    <section class="card">
        <div class="card-body">
            <div class="aer-head">
                <div>
                    <div class="cell-muted"><?= $e($r['reference_code']) ?> | <?= $e($r['event_type']) ?> | <?= $statusBadge($status, (int)$r['flow']) ?></div>
                    <h2><?= $e($r['title']) ?></h2>
                    <div class="cell-muted"><strong><?= $e($money($r['requested_amount'], $cur)) ?></strong><?= $usdHint($r['requested_amount'], $cur) !== '' ? ' (' . $e($usdHint($r['requested_amount'], $cur)) . ')' : '' ?> | <?= $e($dates) ?> | <?= $e($r['requester'] ?? 'Staff') ?></div>
                </div>
                <div class="aer-actions">
                    <?php if ($myStage): ?>
                        <button type="button" class="btn btn-primary" onclick="openModal('aerDecideModal')"><i class="fas fa-signature" aria-hidden="true"></i> <?= $e($myStage['verb']) ?> &amp; sign</button>
                    <?php endif; ?>
                    <?php if ($canResubmit): ?>
                        <button type="button" class="btn btn-primary" onclick="openModal('aerFormModal')"><i class="fas fa-pen" aria-hidden="true"></i> Edit &amp; resubmit</button>
                    <?php endif; ?>
                    <div data-row-menu><?php if ($status === 'Approved'): ?>
                        <a class="btn btn-secondary" href="activity-event-requests?concept_pdf=<?= $id ?>"><i class="fas fa-file-pdf" aria-hidden="true"></i> Concept note PDF</a>
                    <?php endif; ?>
                    <?php if (aer_stage($r) && ($isRequester || $seeAll)): ?>
                        <form method="POST" action="activity-event-requests"><?= csrf_field() ?><input type="hidden" name="action" value="remind"><input type="hidden" name="request_id" value="<?= $id ?>">
                            <button type="submit" class="btn btn-secondary"><i class="fas fa-bell" aria-hidden="true"></i> Remind</button></form>
                    <?php endif; ?></div>
                </div>
            </div>
            <div style="margin-top:18px"><?= $tracker($r, false) ?></div>
            <?php if (in_array($status, ['Returned', 'Rejected'], true) && $reviews && trim((string)end($reviews)['comments']) !== ''): ?>
                <div class="alert alert-<?= $status === 'Rejected' ? 'danger' : 'warning' ?>" style="margin:16px 0 0"><strong><?= $status === 'Rejected' ? 'Reason for rejection' : 'Returned for changes' ?>:</strong> <?= $e(end($reviews)['comments']) ?></div>
            <?php endif; ?>
        </div>
    </section>

    <div class="card aer-tabs" data-aer-tabs>
        <div class="aer-tablist" role="tablist" aria-label="Request sections">
            <?php foreach ($tabs as $key => [$label, $icon, $count]): ?>
                <button type="button" role="tab" id="aerTab-<?= $key ?>" aria-controls="aerPanel-<?= $key ?>" data-tab="<?= $key ?>"
                        aria-selected="<?= $key === 'details' ? 'true' : 'false' ?>" tabindex="<?= $key === 'details' ? '0' : '-1' ?>">
                    <i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $e($label) ?><?php if ($count): ?> <span class="aer-count"><?= (int)$count ?></span><?php endif; ?>
                </button>
            <?php endforeach; ?>
        </div>

        <div class="aer-panel" role="tabpanel" id="aerPanel-details" aria-labelledby="aerTab-details">
            <dl class="detail-grid">
                <div class="detail-item"><dt class="detail-label">Reference</dt><dd class="detail-value"><?= $e($r['reference_code']) ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Type</dt><dd class="detail-value"><?= $e($r['event_type']) ?></dd></div>
                <div class="detail-item"><dt class="detail-label"><?= $e($r['entity_type']) ?></dt><dd class="detail-value"><?= $e($r['entity_name'] ?? ('#' . $r['entity_id'])) ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Workplan milestone</dt><dd class="detail-value"><?= $e(($r['milestone_name'] ?? '') ?: '-') ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Activity</dt><dd class="detail-value"><?= $e($r['activity_name'] ?: '-') ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Dates</dt><dd class="detail-value"><?= $e($dates) ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Location</dt><dd class="detail-value"><?= $e(($r['location'] ?? '') ?: '-') ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Participants</dt><dd class="detail-value"><?= number_format((int)$r['participants']) ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Requested amount</dt><dd class="detail-value"><strong><?= $e($money($r['requested_amount'], $cur)) ?></strong><?php if ($usdHint($r['requested_amount'], $cur) !== ''): ?><br><span class="cell-muted"><?= $e($usdHint($r['requested_amount'], $cur)) ?></span><?php endif; ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Requested by</dt><dd class="detail-value"><?= $e($r['requester'] ?? 'Staff') ?><br><span class="cell-muted"><?= $e($fmtTime($r['created_at'])) ?></span></dd></div>
                <?php foreach (aer_stages($r) as $stg): $nm = (string)($r[strtolower($stg['role']) . '_name'] ?? ''); ?>
                    <div class="detail-item"><dt class="detail-label"><?= $e($stg['role']) ?></dt><dd class="detail-value"><?= $e($nm !== '' ? $nm : implode(' / ', AER_LEGACY_GROUPS[array_search($stg, aer_stages($r), true)] ?? ['-'])) ?></dd></div>
                <?php endforeach; ?>
            </dl>
        </div>

        <div class="aer-panel aer-concept" role="tabpanel" id="aerPanel-concept" aria-labelledby="aerTab-concept" hidden>
            <div><p class="aer-section-title">1. Background and justification</p><div class="aer-text"><?= $e($parts['background'] ?: '-') ?></div></div>
            <?php if ($parts['goal'] !== '' || $parts['objectives'] !== ''): ?>
                <div><p class="aer-section-title">2. Goal</p><div class="aer-text"><?= $e($parts['goal'] ?: '-') ?></div></div>
                <div><p class="aer-section-title">Objectives</p><div class="aer-text"><?= $e($parts['objectives'] ?: '-') ?></div></div>
            <?php endif; ?>
            <?php if ($parts['outcomes'] !== ''): ?><div><p class="aer-section-title">4. Expected outcomes</p><div class="aer-text"><?= $e($parts['outcomes']) ?></div></div><?php endif; ?>
        </div>

        <div class="aer-panel" role="tabpanel" id="aerPanel-budget" aria-labelledby="aerTab-budget" hidden>
            <?php if ($parts['items']): $sum = 0.0; ?>
                <div class="table-responsive">
                    <table class="table">
                        <thead><tr><th>Item / budget line</th><th style="text-align:right">Qty</th><th style="text-align:right">Unit cost</th><th style="text-align:right">Total (<?= $e($cur) ?>)</th></tr></thead>
                        <tbody>
                        <?php foreach ($parts['items'] as $it): $line = round((float)$it['quantity'] * (float)$it['unit_cost'], 2); $sum += $line; ?>
                            <tr><td><?= $e($it['name']) ?></td><td style="text-align:right"><?= $e(rtrim(rtrim(number_format((float)$it['quantity'], 2), '0'), '.')) ?></td><td style="text-align:right"><?= number_format((float)$it['unit_cost'], 2) ?></td><td style="text-align:right"><?= number_format($line, 2) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr><th colspan="3" style="text-align:right">Total requested</th><th style="text-align:right;white-space:nowrap"><?= $e($cur) ?> <?= number_format($sum, 2) ?></th></tr></tfoot>
                    </table>
                </div>
            <?php else: ?>
                <p class="cell-muted">No itemised budget. Requested amount: <?= $e($money($r['requested_amount'], $cur)) ?>.</p>
            <?php endif; ?>
        </div>

        <div class="aer-panel" role="tabpanel" id="aerPanel-signatures" aria-labelledby="aerTab-signatures" hidden>
            <ol class="aer-steps">
                <?php
                $stateText = ['done' => 'Signed', 'now' => 'Waiting', 'bad' => 'Stopped', 'todo' => 'Not yet'];
                foreach ($track['steps'] as $i => $st):
                    $sk = $st['key'];
                    $sig = $i === 0 ? ['data' => $r['requester_signature'] ?? null, 'mime' => $r['requester_signature_mime'] ?? null, 'at' => $r['created_at'], 'by' => $r['requester'] ?? '']
                        : (isset($lastApproved[$sk]) ? ['data' => $lastApproved[$sk]['signature_data'], 'mime' => $lastApproved[$sk]['signature_mime'], 'at' => $lastApproved[$sk]['reviewed_at'], 'by' => $lastApproved[$sk]['reviewer'] ?? ''] : null); ?>
                    <li class="aer-step is-<?= $st['state'] ?>">
                        <span class="detail-label"><?= $i + 1 ?>. <?= $e($st['label']) ?> by</span>
                        <strong><?= $e(($st['state'] === 'done' && $sig ? $sig['by'] : $st['who']) ?: ($i === 0 ? 'Requester' : ['Supervisor' => 'Supervisor / Operations', 'Verifier' => 'Verifier', 'Finance' => 'Finance', 'Director' => 'Director'][$sk] ?? '-')) ?></strong>
                        <span class="cell-muted"><?= $e($stateText[$st['state']]) ?><?= $st['state'] === 'done' && $sig ? ' | ' . $e($fmtTime($sig['at'])) : '' ?><?= $st['state'] === 'now' && $track['since'] ? ' | for ' . $e(aer_age($track['since'])) : '' ?></span>
                        <?php if ($st['state'] === 'done' && $sig && !empty($sig['data'])): ?><img src="<?= $e(pva_data_uri($sig['data'], $sig['mime'])) ?>" alt="Signature"><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
            <ol class="aer-history">
                <?php foreach (array_reverse($reviews) as $v):
                    $stageLabel = ['Supervisor' => 'Review', 'Verifier' => 'Verification', 'Procurement' => 'Procurement', 'Finance' => 'Authorisation', 'Director' => 'Approval'][$v['stage']] ?? $v['stage'];
                    $icon = ['Approved' => 'fa-circle-check', 'Returned' => 'fa-rotate-left', 'Rejected' => 'fa-ban'][$v['action']] ?? 'fa-circle'; ?>
                    <li><i class="fas <?= $icon ?>" aria-hidden="true"></i><div>
                        <strong><?= $e($v['reviewer'] ?? 'Someone') ?></strong> | <?= $e($stageLabel) ?>: <?= $e($v['action'] === 'Approved' ? 'signed' : strtolower((string)$v['action'])) ?>
                        <span class="cell-muted"> | <?= $e($fmtTime($v['reviewed_at'])) ?></span>
                        <?php if (trim((string)$v['comments']) !== ''): ?><div class="cell-muted aer-text"><?= $e($v['comments']) ?></div><?php endif; ?>
                    </div></li>
                <?php endforeach; ?>
                <li><i class="fas fa-paper-plane" aria-hidden="true"></i><div><strong><?= $e($r['requester'] ?? 'Staff') ?></strong> | submitted and signed <span class="cell-muted"> | <?= $e($fmtTime($r['created_at'])) ?></span></div></li>
            </ol>
        </div>

        <?php if ($canDiscuss): require_once __DIR__ . '/includes/finance-discussion.php'; ?>
        <div class="aer-panel" role="tabpanel" id="aerPanel-discussion" aria-labelledby="aerTab-discussion" hidden><?= fap_discussion_html($conn, 'concept', $id, $uid, "activity-event-requests?id=$id") ?></div>
        <?php endif; ?>
    </div>

    <?php if ($myStage): ?>
    <!-- Sign-off modal -->
    <div id="aerDecideModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="aerDecideTitle" aria-hidden="true">
        <div class="modal-content">
            <div class="modal-header">
                <h3 id="aerDecideTitle"><i class="fas fa-signature" aria-hidden="true"></i> <?= $e($myStage['verb']) ?> <?= $e($r['reference_code']) ?></h3>
                <button type="button" class="close" aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button>
            </div>
            <form method="POST" action="activity-event-requests" enctype="multipart/form-data" id="aerDecide">
                <div class="modal-body">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="review">
                    <input type="hidden" name="request_id" value="<?= $id ?>">
                    <dl class="detail-grid">
                        <div class="detail-item"><dt class="detail-label">Request</dt><dd class="detail-value"><?= $e($r['title']) ?></dd></div>
                        <div class="detail-item"><dt class="detail-label">Amount</dt><dd class="detail-value"><strong><?= $e($money($r['requested_amount'], $cur)) ?></strong></dd></div>
                        <div class="detail-item"><dt class="detail-label">Requested by</dt><dd class="detail-value"><?= $e($r['requester'] ?? 'Staff') ?></dd></div>
                        <div class="detail-item"><dt class="detail-label">Your role</dt><dd class="detail-value"><?= $e($myStage['role']) ?></dd></div>
                    </dl>
                    <p class="cell-muted">
                        <?php
                        $flow2 = (int)($r['flow'] ?? 1) >= 2;
                        $nextStage = aer_stages($r)[$myStage['next']] ?? null;
                        $nextName = $nextStage ? ((string)($r[strtolower($nextStage['role']) . '_name'] ?? '') ?: 'the ' . strtolower($nextStage['role'])) : '';
                        $checksBudget = $status === ($flow2 ? 'Director Approval' : 'Finance Review');
                        ?>
                        <?= $e(['Review' => 'Reviewing', 'Verify' => 'Verifying', 'Approve' => 'Approving', 'Authorise' => 'Authorising'][$myStage['verb']] ?? $myStage['verb']) ?> <?= $checksBudget ? 'checks the activity\'s budget line for ' . $e(substr((string)$r['start_date'], 0, 4)) . ', ' : '' ?>signs the concept note<?= $nextStage
                            ? ' and sends it to ' . $e($nextName) . ' for ' . $e(strtolower($nextStage['label'])) . '.'
                            : ', notifies ' . $e($r['requester'] ?? 'the requester') . ' and emails the PDF to Procurement.' ?>
                    </p>
                    <div class="form-group">
                        <label for="aerComments">Comments</label>
                        <textarea id="aerComments" name="comments" class="form-control" rows="3" maxlength="4000" placeholder="Optional when signing; required when returning or rejecting."></textarea>
                    </div>
                    <?= $signBox($myStage['done'] . ' by: ' . (string)($_SESSION['full_name'] ?? '')) ?>
                </div>
                <div class="modal-footer">
                    <button type="submit" name="decision" value="Returned" class="btn btn-secondary" data-needs-reason><i class="fas fa-rotate-left" aria-hidden="true"></i> Return</button>
                    <button type="submit" name="decision" value="Rejected" class="btn btn-danger" data-needs-reason><i class="fas fa-ban" aria-hidden="true"></i> Reject</button>
                    <button type="submit" name="decision" value="Approved" class="btn btn-primary"><i class="fas fa-check" aria-hidden="true"></i> <?= $e($myStage['verb']) ?> &amp; sign</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

<?php else:
    /* ------------------------------------------------------------------
     | Lists: statistics cards, tabs, table with progress tracker
     * ------------------------------------------------------------------ */
    $views = ['action' => ['Waiting for my signature', 'fa-signature'], 'mine' => ['My requests', 'fa-user'], 'involved' => ['Signed / assigned to me', 'fa-user-check']];
    if ($seeAll) {
        $views['all'] = ['All requests', 'fa-layer-group'];
    }
    $view = array_key_exists((string)($_GET['view'] ?? ''), $views) ? (string)$_GET['view'] : ($stats['waiting'] > 0 ? 'action' : 'mine');
    $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
    $statusFilter = (string)($_GET['status'] ?? '');
    $rows = aer_list($conn, $uid, $view, $q, $statusFilter);
    $statusOptions = ['open' => 'In progress', 'Supervisor Review' => 'In review', 'Verification' => 'Awaiting verification', 'Finance Review' => 'Awaiting authorisation', 'Director Approval' => 'Awaiting approval', 'Approved' => 'Approved', 'Returned' => 'Returned', 'Rejected' => 'Rejected'];
    $statCard = static fn(string $label, int $value, string $icon, string $color, string $href): string => '<div class="stat-card" data-stat-href="' . $e($href) . '"><div class="stat-icon ' . $color . '"><i class="fas ' . $icon . '" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">' . $e($label) . '</span><span class="stat-value">' . number_format($value) . '</span></div></div>';
?>
    <div class="stats-grid reports-stats">
        <?= $statCard('Waiting for my signature', $stats['waiting'], 'fa-signature', 'bg-amber', 'activity-event-requests?view=action') ?>
        <?= $statCard('My requests in progress', $stats['mine_open'], 'fa-paper-plane', 'bg-blue', 'activity-event-requests?view=mine&status=open') ?>
        <?= $statCard('Returned to me', $stats['mine_returned'], 'fa-rotate-left', 'bg-purple', 'activity-event-requests?view=mine&status=Returned') ?>
        <?= $statCard($seeAll ? 'Approved requests' : 'My approved requests', $stats['approved'], 'fa-circle-check', 'bg-green', 'activity-event-requests?view=' . ($seeAll ? 'all' : 'mine') . '&status=Approved') ?>
        <?php if ($seeAll): ?><?= $statCard('In progress, all staff', $stats['all_open'], 'fa-layer-group', 'bg-slate', 'activity-event-requests?view=all&status=open') ?><?php endif; ?>
    </div>

    <div class="card">
        <nav class="tab-nav" aria-label="Request views">
            <?php foreach ($views as $key => [$label, $icon]): ?>
                <a class="tab-btn<?= $view === $key ? ' active' : '' ?>" href="activity-event-requests?view=<?= $key ?>"<?= $view === $key ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $e($label) ?><?php if ($key === 'action' && $stats['waiting']): ?> <span class="badge"><?= $stats['waiting'] ?></span><?php endif; ?></a>
            <?php endforeach; ?>
        </nav>

        <div class="card-body">
        <form method="GET" action="activity-event-requests" class="filters-bar">
            <input type="hidden" name="view" value="<?= $e($view) ?>">
            <label class="sr-only" for="aerQ">Search</label>
            <input id="aerQ" type="search" name="q" class="form-control" value="<?= $e($q) ?>" placeholder="Search reference, title, activity, project or requester">
            <label class="sr-only" for="aerStatus">Status</label>
            <select id="aerStatus" name="status" class="form-control" onchange="this.form.submit()">
                <option value="">All statuses</option>
                <?php foreach ($statusOptions as $value => $label): ?><option value="<?= $e($value) ?>"<?= $statusFilter === $value ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-secondary"><i class="fas fa-filter" aria-hidden="true"></i> Filter</button>
            <?php if ($q !== '' || $statusFilter !== ''): ?><a class="btn btn-soft" href="activity-event-requests?view=<?= $e($view) ?>">Clear</a><?php endif; ?>
        </form>

            <?php if (!$rows): ?>
                <div class="empty-state">
                    <i class="fas fa-calendar-check" aria-hidden="true"></i>
                    <p><?= $q !== '' || $statusFilter !== '' ? 'No requests match these filters.' : match ($view) {
                        'action' => 'Nothing is waiting for your signature.',
                        'involved' => 'No requests are assigned to you or signed by you yet.',
                        'all' => 'No concept notes yet.',
                        default => 'You have not submitted any requests yet. Use "New request" to submit a concept.',
                    } ?></p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-stack"<?= sd_list('activity_request') ?>>
                        <thead><tr>
                            <th scope="col">Request</th>
                            <th scope="col">Project / activity</th>
                            <th scope="col" style="text-align:right">Amount</th>
                            <th scope="col">Status</th>
                            <th scope="col">Progress</th>
                            <th scope="col"><span class="sr-only">Actions</span></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($rows as $row):
                            $rid = (int)$row['request_id'];
                            $rowStage = aer_my_stage($row, $uid); ?>
                            <tr<?= sd_row('activity_request', $row) ?> data-aer-id="<?= $rid ?>" data-aer-status="<?= $e($row['status']) ?>">
                                <td data-label="Request" class="aer-title-cell">
                                    <a href="activity-event-requests?id=<?= $rid ?>"><?= $e($row['title']) ?></a>
                                    <div class="cell-muted"><?= $e($row['reference_code']) ?> | <?= $e($row['event_type']) ?> | <?= $e($fmtDate($row['start_date'])) ?></div>
                                    <?php if ($view !== 'mine'): ?><div class="cell-muted"><?= $e($row['requester'] ?? 'Staff') ?></div><?php endif; ?>
                                </td>
                                <td data-label="Project / activity">
                                    <?= $e($row['entity_name'] ?? ($row['entity_type'] . ' #' . $row['entity_id'])) ?>
                                    <div class="cell-muted"><?= $e($row['activity_name']) ?></div>
                                </td>
                                <td data-label="Amount" style="text-align:right;white-space:nowrap"><strong><?= $e($money($row['requested_amount'], (string)$row['currency'])) ?></strong>
                                    <?php if ($usdHint($row['requested_amount'], (string)$row['currency']) !== ''): ?><div class="cell-muted"><?= $e($usdHint($row['requested_amount'], (string)$row['currency'])) ?></div><?php endif; ?></td>
                                <td data-label="Status"><?= $statusBadge((string)$row['status'], (int)$row['flow']) ?></td>
                                <td data-label="Progress"><?= $tracker($row) ?></td>
                                <td data-label="Actions">
                                    <div class="aer-row-actions">
                                        <?php if ($rowStage): ?>
                                            <a class="btn btn-primary btn-sm" href="activity-event-requests?id=<?= $rid ?>&amp;decide=1"><i class="fas fa-signature" aria-hidden="true"></i> <?= $e($rowStage['verb']) ?></a>
                                        <?php elseif ((int)$row['created_by'] === $uid && $row['status'] === 'Returned'): ?>
                                            <a class="btn btn-secondary btn-sm" href="activity-event-requests?edit=<?= $rid ?>"><i class="fas fa-pen" aria-hidden="true"></i> Fix &amp; resubmit</a>
                                        <?php endif; ?>
                                        <a class="btn btn-soft btn-sm" href="activity-event-requests?id=<?= $rid ?>" title="Open" aria-label="Open <?= $e($row['reference_code']) ?>"><i class="fas fa-eye" aria-hidden="true"></i></a>
                                        <?php if ($row['status'] === 'Approved'): ?><a class="btn btn-soft btn-sm" href="activity-event-requests?concept_pdf=<?= $rid ?>" title="Concept note PDF" aria-label="Concept note PDF of <?= $e($row['reference_code']) ?>"><i class="fas fa-file-pdf" aria-hidden="true"></i></a><?php endif; ?>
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
    </div>
<?php endif; ?>
</div>

<?php
/* ------------------------------------------------------------------
 | New request / resubmit modal (step tabs)
 * ------------------------------------------------------------------ */
if (!$r || $canResubmit):
    $editing = $r !== null;
    $parts = $editing ? aer_parse_concept((string)$r['concept']) : ['background' => '', 'goal' => '', 'objectives' => '', 'outcomes' => '', 'items' => []];
    $src = is_array($old) ? $old : ($editing ? [
        'title' => $r['title'], 'event_type' => $r['event_type'], 'start_date' => $r['start_date'], 'end_date' => $r['end_date'],
        'location' => $r['location'], 'participants' => $r['participants'], 'currency' => $r['currency'], 'concept' => $parts['background'],
        'goal' => $parts['goal'], 'objectives' => $parts['objectives'], 'expected_outcomes' => $parts['outcomes'],
        'reviewer_id' => $r['reviewer_id'], 'verifier_id' => $r['verifier_id'] ?? 0, 'authoriser_id' => $r['authoriser_id'], 'approver_id' => $r['approver_id'],
    ] : []);
    if (is_array($old)) {
        $items = [];
        foreach ((array)($old['budget_item'] ?? []) as $i => $name) {
            $items[] = ['name' => (string)$name, 'quantity' => (string)($old['budget_quantity'][$i] ?? ''), 'unit_cost' => (string)($old['budget_unit_cost'][$i] ?? '')];
        }
    } else {
        $items = $parts['items'];
    }
    if (!$items) {
        $items = [['name' => '', 'quantity' => '1', 'unit_cost' => '']];
    }
    $people = pva_approvers($conn, $uid);
    $personOptions = static function (int $selected, ?array $list = null) use ($people, $e): string {
        $html = '<option value="">Choose a person...</option>';
        foreach ($list ?? $people as $p) {
            $p += ['role' => '', 'department' => ''];
            $meta = trim($p['role'] . ($p['department'] !== '' ? ', ' . $p['department'] : ''));
            $html .= '<option value="' . (int)$p['user_id'] . '"' . ($selected === (int)$p['user_id'] ? ' selected' : '') . '>'
                . $e($p['full_name']) . ($meta !== '' ? ' (' . $e($meta) . ')' : '') . '</option>';
        }
        return $html;
    };
    $defaultReviewer = $editing ? 0 : pva_default_approver($conn, $uid);
    $sel = static fn(string $key, $value): string => (string)($src[$key] ?? '') === (string)$value ? ' selected' : '';
    $num = static fn($v): string => is_numeric(str_replace(',', '', (string)$v)) && (float)str_replace(',', '', (string)$v) != 0.0 ? (string)(0 + (float)str_replace(',', '', (string)$v)) : '';
    if (!$editing) {
        $projects = $conn->query('SELECT project_id AS id, project_name AS name FROM projects ORDER BY project_name');
        $programs = $conn->query('SELECT id, program_name AS name FROM programs ORDER BY program_name');
        $milestones = $conn->query('SELECT milestone_id, entity_type, entity_id, milestone_name FROM milestones ORDER BY due_date DESC');
        $activities = $conn->query('SELECT deliverable_id, milestone_id, deliverable_title FROM milestone_deliverables ORDER BY deliverable_title');
    }
    $steps = ['request' => 'Request', 'planning' => 'Planning &amp; budget', 'concept' => 'Concept', 'signoff' => 'Sign-off'];
?>
<div id="aerFormModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="aerFormTitle" aria-hidden="true">
    <div class="modal-content">
        <div class="modal-header">
            <h3 id="aerFormTitle"><i class="fas fa-calendar-plus" aria-hidden="true"></i> <?= $editing ? 'Edit &amp; resubmit ' . $e($r['reference_code']) : 'New concept note' ?></h3>
            <button type="button" class="close" aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <form method="POST" action="activity-event-requests" enctype="multipart/form-data" id="aerForm">
            <div class="aer-mtabs" role="tablist" aria-label="Request form steps">
                <?php $n = 0; foreach ($steps as $key => $label): $n++; ?>
                    <button type="button" role="tab" id="aerFTab-<?= $key ?>" aria-controls="aerFPanel-<?= $key ?>" data-ftab="<?= $key ?>"
                            aria-selected="<?= $n === 1 ? 'true' : 'false' ?>" tabindex="<?= $n === 1 ? '0' : '-1' ?>">
                        <span class="aer-step-no" aria-hidden="true"><?= $n ?></span> <?= $label ?>
                    </button>
                <?php endforeach; ?>
            </div>
            <div class="modal-body">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="<?= $editing ? 'resubmit' : 'submit' ?>">
                <?php if ($editing): ?><input type="hidden" name="request_id" value="<?= (int)$r['request_id'] ?>"><?php endif; ?>

                <div role="tabpanel" id="aerFPanel-request" aria-labelledby="aerFTab-request" data-panel="request">
                    <div class="aer-grid">
                        <div class="form-group is-wide">
                            <label for="aerTitle" class="required">Title</label>
                            <input id="aerTitle" name="title" class="form-control" maxlength="255" required value="<?= $e($src['title'] ?? '') ?>" placeholder="e.g. Women in Tech bootcamp, Kampala">
                        </div>
                        <div class="form-group">
                            <label for="aerType">Request type</label>
                            <select id="aerType" name="event_type" class="form-control">
                                <?php foreach (AER_EVENT_TYPES as $t): ?><option<?= $sel('event_type', $t) ?>><?= $t ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <?php if ($editing): ?>
                            <div class="is-wide">
                                <dl class="aer-readonly">
                                    <div><dt class="detail-label"><?= $e($r['entity_type']) ?></dt><dd class="detail-value"><?= $e($r['entity_name'] ?? ('#' . $r['entity_id'])) ?></dd></div>
                                    <div><dt class="detail-label">Milestone</dt><dd class="detail-value"><?= $e(($r['milestone_name'] ?? '') ?: '-') ?></dd></div>
                                    <div><dt class="detail-label">Activity</dt><dd class="detail-value"><?= $e($r['activity_name']) ?></dd></div>
                                </dl>
                                <p class="form-hint">The project/program and workplan activity cannot change. Submit a new request for a different activity.</p>
                            </div>
                        <?php else: ?>
                            <div class="form-group">
                                <label for="aerEntityType" class="required">Project or program</label>
                                <select id="aerEntityType" name="entity_type" class="form-control" required>
                                    <option value="">Choose...</option>
                                    <option<?= $sel('entity_type', 'Project') ?>>Project</option>
                                    <option<?= $sel('entity_type', 'Program') ?>>Program</option>
                                </select>
                            </div>
                            <div class="form-group is-wide">
                                <label for="aerEntity" class="required">Project / program</label>
                                <select id="aerEntity" name="entity_id" class="form-control" required>
                                    <option value="">Choose the project or program</option>
                                    <?php foreach (['Project' => $projects, 'Program' => $programs] as $kind => $list): if ($list): while ($row = $list->fetch_assoc()): ?>
                                        <option data-type="<?= $kind ?>" value="<?= (int)$row['id'] ?>"<?= $sel('entity_id', $row['id']) ?>><?= $e($row['name']) ?></option>
                                    <?php endwhile; endif; endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group is-wide">
                                <label for="aerMilestone" class="required">Workplan milestone</label>
                                <select id="aerMilestone" name="milestone_id" class="form-control" required>
                                    <option value="">Choose a milestone</option>
                                    <?php if ($milestones): while ($m = $milestones->fetch_assoc()): ?>
                                        <option data-type="<?= $e($m['entity_type']) ?>" data-entity="<?= (int)$m['entity_id'] ?>" value="<?= (int)$m['milestone_id'] ?>"<?= $sel('milestone_id', $m['milestone_id']) ?>><?= $e($m['milestone_name']) ?></option>
                                    <?php endwhile; endif; ?>
                                </select>
                            </div>
                            <div class="form-group is-wide">
                                <label for="aerActivity" class="required">Workplan activity</label>
                                <input type="search" id="aerActivitySearch" class="form-control" placeholder="Type to filter activities" aria-label="Filter activities" style="margin-bottom:6px">
                                <select id="aerActivity" name="deliverable_id" class="form-control" required>
                                    <option value="">Choose a milestone first</option>
                                    <?php if ($activities): while ($a = $activities->fetch_assoc()): ?>
                                        <option data-milestone="<?= (int)$a['milestone_id'] ?>" value="<?= (int)$a['deliverable_id'] ?>"<?= $sel('deliverable_id', $a['deliverable_id']) ?>><?= $e($a['deliverable_title']) ?></option>
                                    <?php endwhile; endif; ?>
                                </select>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div role="tabpanel" id="aerFPanel-planning" aria-labelledby="aerFTab-planning" data-panel="planning" hidden>
                    <div class="aer-grid">
                        <div class="form-group">
                            <label for="aerStart" class="required">Start date</label>
                            <input id="aerStart" type="date" name="start_date" class="form-control" required value="<?= $e($src['start_date'] ?? '') ?>">
                        </div>
                        <div class="form-group">
                            <label for="aerEnd">End date</label>
                            <input id="aerEnd" type="date" name="end_date" class="form-control" value="<?= $e($src['end_date'] ?? '') ?>">
                        </div>
                        <div class="form-group">
                            <label for="aerLocation">Location</label>
                            <input id="aerLocation" name="location" class="form-control" maxlength="255" value="<?= $e($src['location'] ?? '') ?>">
                        </div>
                        <div class="form-group">
                            <label for="aerParticipants">Participants</label>
                            <input id="aerParticipants" type="number" min="0" name="participants" class="form-control" value="<?= $e($src['participants'] ?? '0') ?>">
                        </div>
                        <div class="form-group">
                            <label for="aerCurrency">Currency</label>
                            <select id="aerCurrency" name="currency" class="form-control">
                                <?php foreach (AER_CURRENCIES as $code => $name): ?><option value="<?= $code ?>"<?= ((string)($src['currency'] ?? 'UGX')) === $code ? ' selected' : '' ?>><?= $code ?> - <?= $e($name) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <p class="detail-label" style="margin:6px 0 8px">Budget breakdown</p>
                    <div class="aer-item-head" aria-hidden="true"><span>Item / budget line</span><span class="num">Qty</span><span class="num">Unit cost</span><span class="num">Total</span><span></span></div>
                    <div class="aer-item-list" id="aerItems">
                        <?php foreach ($items as $it): ?>
                            <div class="aer-item" data-item>
                                <input class="form-control" name="budget_item[]" maxlength="255" value="<?= $e($it['name'] ?? '') ?>" placeholder="e.g. Venue hire" aria-label="Budget item">
                                <input class="form-control num" name="budget_quantity[]" inputmode="decimal" value="<?= $e($num($it['quantity'] ?? '')) ?>" placeholder="1" aria-label="Quantity" data-qty>
                                <input class="form-control num" name="budget_unit_cost[]" inputmode="decimal" value="<?= $e($num($it['unit_cost'] ?? '')) ?>" placeholder="0" aria-label="Unit cost" data-unit>
                                <output class="aer-line-total" data-line-total>0</output>
                                <button type="button" class="btn btn-sm btn-soft" data-remove-row aria-label="Remove item" title="Remove item"><i class="fas fa-trash-can" aria-hidden="true"></i></button>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="aer-items-foot">
                        <button type="button" class="btn btn-sm btn-secondary" id="aerAddItem"><i class="fas fa-plus" aria-hidden="true"></i> Add item</button>
                        <div class="aer-grand"><span class="cell-muted">Total requested</span><strong id="aerGrandTotal">0</strong></div>
                    </div>
                </div>

                <div role="tabpanel" id="aerFPanel-concept" aria-labelledby="aerFTab-concept" data-panel="concept" hidden>
                    <div class="form-group">
                        <label for="aerBackground" class="required">1. Background and justification</label>
                        <textarea id="aerBackground" name="concept" class="form-control" rows="4" required placeholder="The context, need and rationale for this activity."><?= $e($src['concept'] ?? '') ?></textarea>
                    </div>
                    <div class="form-group">
                        <label for="aerGoal" class="required">2. Goal</label>
                        <textarea id="aerGoal" name="goal" class="form-control" rows="2" required placeholder="The overall goal."><?= $e($src['goal'] ?? '') ?></textarea>
                    </div>
                    <div class="form-group">
                        <label for="aerObjectives" class="required">Objectives</label>
                        <textarea id="aerObjectives" name="objectives" class="form-control" rows="3" required placeholder="The specific objectives."><?= $e($src['objectives'] ?? '') ?></textarea>
                    </div>
                    <div class="form-group">
                        <label for="aerOutcomes" class="required">4. Expected outcomes</label>
                        <textarea id="aerOutcomes" name="expected_outcomes" class="form-control" rows="3" required placeholder="The expected, measurable outcomes."><?= $e($src['expected_outcomes'] ?? '') ?></textarea>
                    </div>
                    <p class="form-hint">The budget breakdown from Planning &amp; budget is added to the concept note as section 5.</p>
                </div>

                <div role="tabpanel" id="aerFPanel-signoff" aria-labelledby="aerFTab-signoff" data-panel="signoff" hidden>
                    <div class="aer-grid">
                        <div class="form-group">
                            <label for="aerReviewer" class="required">1. Reviewer</label>
                            <select id="aerReviewer" name="reviewer_id" class="form-control" required><?= $personOptions((int)($src['reviewer_id'] ?? 0) ?: $defaultReviewer) ?></select>
                            <p class="form-hint">Checks the concept first.<?= $defaultReviewer > 0 ? ' Your supervisor is suggested.' : '' ?></p>
                        </div>
                        <div class="form-group">
                            <label for="aerVerifier" class="required">2. Verifier</label>
                            <select id="aerVerifier" name="verifier_id" class="form-control" required><?= $personOptions((int)($src['verifier_id'] ?? 0), fap_stage_people($conn, 'Accountant', $uid)) ?></select>
                            <p class="form-hint">An Accountant checks the details and figures after the review.</p>
                        </div>
                        <div class="form-group">
                            <label for="aerApprover" class="required">3. Approver</label>
                            <select id="aerApprover" name="approver_id" class="form-control" required><?= $personOptions((int)($src['approver_id'] ?? 0), fap_stage_people($conn, 'Head', $uid)) ?></select>
                            <p class="form-hint">The Head of Finance approves; the activity budget line is checked here.</p>
                        </div>
                        <div class="form-group">
                            <label for="aerAuthoriser" class="required">4. Authoriser</label>
                            <select id="aerAuthoriser" name="authoriser_id" class="form-control" required><?= $personOptions((int)($src['authoriser_id'] ?? 0), fap_stage_people($conn, 'Executive', $uid)) ?></select>
                            <p class="form-hint">The Executive Director gives the final authorisation; Procurement then gets the PDF.</p>
                        </div>
                        <div class="form-group is-wide">
                            <?= $signBox('Prepared by: ' . (string)($_SESSION['full_name'] ?? '')) ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer aer-foot">
                <button type="button" class="btn btn-soft" onclick="closeModal('aerFormModal')">Cancel</button>
                <span class="aer-foot-gap"></span>
                <button type="button" class="btn btn-secondary" data-fprev hidden><i class="fas fa-arrow-left" aria-hidden="true"></i> Back</button>
                <button type="button" class="btn btn-primary" data-fnext>Next <i class="fas fa-arrow-right" aria-hidden="true"></i></button>
                <button type="submit" class="btn btn-primary" data-fsend hidden><i class="fas fa-paper-plane" aria-hidden="true"></i> Sign &amp; <?= $editing ? 'resubmit' : 'submit' ?></button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    /* Tabs on the request page (arrow keys; the #hash remembers the tab). */
    document.querySelectorAll('[data-aer-tabs]').forEach(function (wrap) {
        const tabs = Array.from(wrap.querySelectorAll('[role="tab"]'));
        const select = function (tab, focus) {
            tabs.forEach(function (t) {
                const on = t === tab;
                t.setAttribute('aria-selected', on ? 'true' : 'false');
                t.tabIndex = on ? 0 : -1;
                document.getElementById(t.getAttribute('aria-controls')).hidden = !on;
            });
            if (focus) tab.focus();
            history.replaceState(null, '', location.pathname + location.search + '#' + tab.dataset.tab);
        };
        tabs.forEach(function (tab, i) {
            tab.addEventListener('click', function () { select(tab, false); });
            tab.addEventListener('keydown', function (ev) {
                const step = ev.key === 'ArrowRight' ? 1 : ev.key === 'ArrowLeft' ? -1 : 0;
                if (step) { ev.preventDefault(); select(tabs[(i + step + tabs.length) % tabs.length], true); }
            });
        });
        const fromHash = tabs.find(function (t) { return '#' + t.dataset.tab === location.hash; });
        if (fromHash) select(fromHash, false);
    });

    /* Signature boxes: profile signature by default, or draw / upload. */
    document.querySelectorAll('[data-aer-sign]').forEach(function (box) {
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
        canvas.addEventListener('pointerdown', function (ev) { drawing = true; canvas.setPointerCapture(ev.pointerId); const p = point(ev); ctx.beginPath(); ctx.moveTo(p.x, p.y); });
        canvas.addEventListener('pointermove', function (ev) { if (!drawing) return; const p = point(ev); ctx.lineTo(p.x, p.y); ctx.stroke(); });
        const end = function () { if (!drawing) return; drawing = false; value.value = canvas.toDataURL('image/png'); };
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

    /* Request form: steps, cascading project -> milestone -> activity, budget rows, checks. */
    const form = document.getElementById('aerForm');
    if (form) {
        const ftabs = Array.from(form.querySelectorAll('[data-ftab]'));
        const prevBtn = form.querySelector('[data-fprev]');
        const nextBtn = form.querySelector('[data-fnext]');
        const sendBtn = form.querySelector('[data-fsend]');
        let current = 0;
        const showStep = function (index, focus) {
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
            if (focus) ftabs[current].focus();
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
        form.addEventListener('invalid', function (ev) {
            const panel = ev.target.closest('[data-panel]');
            if (panel && panel.hidden) showPanel(panel.dataset.panel);
        }, true);

        // Project/program -> milestone -> activity
        const type = document.getElementById('aerEntityType');
        const entity = document.getElementById('aerEntity');
        const milestone = document.getElementById('aerMilestone');
        const activity = document.getElementById('aerActivity');
        const search = document.getElementById('aerActivitySearch');
        if (type && entity && milestone && activity) {
            const filter = function (select, keep) {
                Array.from(select.options).forEach(function (o) {
                    if (!o.value) return;
                    o.hidden = !keep(o);
                    o.disabled = o.hidden;
                    if (o.hidden && o.selected) select.value = '';
                });
            };
            const refresh = function () {
                filter(entity, function (o) { return o.dataset.type === type.value; });
                filter(milestone, function (o) { return o.dataset.type === type.value && o.dataset.entity === entity.value; });
                const q = (search.value || '').trim().toLowerCase();
                filter(activity, function (o) { return o.dataset.milestone === milestone.value && (q === '' || o.text.toLowerCase().indexOf(q) !== -1); });
                activity.options[0].text = milestone.value ? 'Choose an activity' : 'Choose a milestone first';
            };
            [type, entity, milestone].forEach(function (s) { s.addEventListener('change', refresh); });
            search.addEventListener('input', refresh);
            refresh();
        }

        // Budget rows
        const list = document.getElementById('aerItems');
        const currency = document.getElementById('aerCurrency');
        const num = function (v) { const n = parseFloat(String(v).replace(/[ ,]/g, '')); return isFinite(n) ? n : 0; };
        const fmt = function (n) { return n.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
        let grand = 0;
        const recalc = function () {
            grand = 0;
            list.querySelectorAll('[data-item]').forEach(function (row) {
                const t = Math.round(num(row.querySelector('[data-qty]').value) * num(row.querySelector('[data-unit]').value) * 100) / 100;
                row.querySelector('[data-line-total]').textContent = fmt(t);
                grand += t;
            });
            document.getElementById('aerGrandTotal').textContent = currency.value + ' ' + fmt(grand);
        };
        document.getElementById('aerAddItem').addEventListener('click', function () {
            if (list.querySelectorAll('[data-item]').length >= 100) return;
            const row = list.querySelector('[data-item]').cloneNode(true);
            row.querySelectorAll('input').forEach(function (i) { i.value = ''; });
            list.appendChild(row);
            row.querySelector('input').focus();
            recalc();
        });
        list.addEventListener('click', function (ev) {
            const btn = ev.target.closest('[data-remove-row]');
            if (!btn) return;
            const row = btn.closest('[data-item]');
            if (list.querySelectorAll('[data-item]').length > 1) { row.remove(); } else { row.querySelectorAll('input').forEach(function (i) { i.value = ''; }); }
            recalc();
        });
        list.addEventListener('input', recalc);
        currency.addEventListener('change', recalc);
        recalc();

        // Checks before submitting: jump to the step with the problem.
        const people = ['aerReviewer', 'aerVerifier', 'aerApprover', 'aerAuthoriser'].map(function (id) { return document.getElementById(id); });
        form.addEventListener('submit', function (ev) {
            let msg = '';
            let tab = '';
            if (grand <= 0) { msg = 'Add at least one budget item with a quantity and unit cost.'; tab = 'planning'; }
            else if (people.some(function (s) { return !s.value; })) { msg = 'Choose a reviewer, a verifier, an approver and an authoriser.'; tab = 'signoff'; }
            else if (new Set(people.map(function (s) { return s.value; })).size !== 4) { msg = 'The reviewer, verifier, approver and authoriser must be four different people.'; tab = 'signoff'; }
            if (msg) {
                ev.preventDefault();
                showPanel(tab);
                if (window.hrAlert) { window.hrAlert(msg, { title: 'Almost there' }); } else { window.alert(msg); }
            }
        });
    }

    /* Return / reject need a reason. */
    const decide = document.getElementById('aerDecide');
    if (decide) {
        decide.addEventListener('submit', function (ev) {
            const comments = document.getElementById('aerComments');
            if (ev.submitter && ev.submitter.hasAttribute('data-needs-reason') && !comments.value.trim()) {
                ev.preventDefault();
                comments.setAttribute('required', 'required');
                comments.reportValidity();
                comments.focus();
            }
        });
    }

    /* Auto-refresh: check the statuses on screen every 20 s and reload when one
       changes (or a new request is waiting for me). Never reloads over an open form. */
    (function () {
        const pageId = <?= $r ? (int)$r['request_id'] : 0 ?>;
        const known = {};
        if (pageId) { known[pageId] = <?= json_encode($r ? (string)$r['status'] : '') ?>; }
        document.querySelectorAll('[data-aer-id]').forEach(function (el) { known[el.dataset.aerId] = el.dataset.aerStatus; });
        let waiting = <?= (int)$stats['waiting'] ?>;
        let pendingReload = false;
        function modalOpen() { return !!document.querySelector('.modal.show'); }
        function reload() {
            if (modalOpen()) {
                if (!pendingReload && window.showToast) { window.showToast('A concept note status changed. It will refresh when you close this form.', 'info'); }
                pendingReload = true;
                return;
            }
            window.location.reload();
        }
        function poll() {
            if (document.hidden) { return; }
            if (pendingReload) { if (!modalOpen()) { window.location.reload(); } return; }
            const ids = Object.keys(known).slice(0, 300).join(',');
            fetch('activity-event-requests?status_poll=1&ids=' + encodeURIComponent(ids), { credentials: 'same-origin', cache: 'no-store' })
                .then(function (res) { return res.ok ? res.json() : null; })
                .then(function (data) {
                    if (!data) { return; }
                    let changed = data.waiting !== waiting;
                    Object.keys(data.statuses || {}).forEach(function (id) { if (known[id] !== undefined && data.statuses[id] !== known[id]) { changed = true; } });
                    if (changed) { reload(); }
                })
                .catch(function () {});
        }
        setInterval(poll, 20000);
        document.addEventListener('visibilitychange', function () { if (!document.hidden) { poll(); } });
    })();

    window.addEventListener('load', function () {
        <?php if ($openForm): ?>openModal('aerFormModal');<?php endif; ?>
        <?php if ($openDecide): ?>openModal('aerDecideModal');<?php endif; ?>
    });
})();
</script>
<?php include 'includes/footer.php'; ?>
