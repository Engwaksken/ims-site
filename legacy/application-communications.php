<?php
ob_start();

$page_title = 'Application Communications';
require_once 'includes/header.php';
require_once __DIR__ . '/includes/application-comms.php';

/*
|--------------------------------------------------------------------------
| Application Communications
|--------------------------------------------------------------------------
| The only place where applicants are told an outcome. Per opportunity:
| communication policy, screening confirmation, communication drafts with a
| fixed recipient snapshot, independent approvals, explicit release,
| delivery status and the audit trail. All rules are enforced in
| includes/application-comms.php; this page only collects input and shows
| state (disabled buttons explain why, the server still checks).
*/

if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

$uid = (int)($_SESSION['user_id'] ?? 0);
$ready = acg_ensure_schema($conn); // first: it may grant new role defaults
$can = array_map('acg_can', array_combine(array_keys(ACG_PERMS), array_keys(ACG_PERMS)));
$opportunity_id = (int)($_GET['opportunity_id'] ?? $_POST['opportunity_id'] ?? 0);
$batch_id = (int)($_GET['batch_id'] ?? $_POST['batch_id'] ?? 0);
// Links from notifications and the dashboard carry only the batch.
if ($ready && $batch_id > 0 && $opportunity_id <= 0 && ($acp_b = acg_batch($conn, $batch_id))) {
    $opportunity_id = (int)$acp_b['opportunity_id'];
}

// People assigned to an opportunity (reviewers, consultants, any staff) get in
// for the opportunities they are assigned to, even without the view permission.
$acp_named = $ready ? acg_named_opportunities($conn, $uid) : [];
$acp_full_view = $can['view'];
if (!$acp_full_view && (!$acp_named || ($opportunity_id > 0 && !in_array($opportunity_id, $acp_named, true)))) {
    $_SESSION['error'] = 'You do not have access to application communications.';
    header('Location: dashboard');
    exit();
}
// Assigned people act in their slot for this opportunity; with nobody
// assigned to a slot, the role permission decides.
if ($ready && $opportunity_id > 0) {
    $acp_members = acg_members($conn, $opportunity_id);
    $can['selection'] = acg_slot_ok($acp_members, 'selection', $uid, $can['selection']);
    $can['comms'] = acg_slot_ok($acp_members, 'communication', $uid, $can['comms']);
    $can['release'] = acg_slot_ok($acp_members, 'release', $uid, $can['release']);
}

function acp_back(int $oppId, int $batchId = 0, string $anchor = ''): string
{
    return 'application-communications?opportunity_id=' . $oppId . ($batchId ? '&batch_id=' . $batchId : '') . $anchor;
}

function acp_finish(string $url, bool|string $result, string $ok): void
{
    if ($result === true) {
        $_SESSION['success'] = $ok;
    } else {
        $_SESSION['error'] = (string)$result;
    }
    header('Location: ' . $url);
    exit();
}

function acp_dispatch_message(array $r): string
{
    $parts = [];
    $parts[] = $r['sent'] . ' sent';
    if ($r['failed']) {
        $parts[] = $r['failed'] . ' failed';
    }
    if ($r['blocked']) {
        $parts[] = $r['blocked'] . ' blocked';
    }
    $msg = 'Delivery: ' . implode(', ', $parts) . '.';
    if ($r['errors']) {
        $msg .= ' Stopped: ' . implode(' ', $r['errors']);
    }
    return $msg;
}

/* ============================================================
   ACTIONS (POST; CSRF is checked globally for POSTs)
============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    $action = (string)($_POST['action'] ?? '');
    $batch = $batch_id ? acg_batch($conn, $batch_id) : null;
    if ($batch) {
        $opportunity_id = (int)$batch['opportunity_id']; // never trust a posted scope over the batch's own
    }
    if ($opportunity_id <= 0 || !acg_opportunity($conn, $opportunity_id)) {
        acp_finish('application-communications', 'Opportunity not found.', '');
    }
    $back = acp_back($opportunity_id, $batch_id);

    switch ($action) {
        case 'save_policy':
            if (!$can['policy']) acp_finish($back, 'You cannot change the communication policy.', '');
            acp_finish(acp_back($opportunity_id), acg_save_policy($conn, $opportunity_id, $_POST, $uid), 'Communication policy saved.');

        case 'save_members':
            if (!$can['assign']) acp_finish($back, 'You cannot assign people for this opportunity.', '');
            acp_finish(acp_back($opportunity_id), acg_save_members($conn, $opportunity_id, (array)($_POST['members'] ?? []), $uid), 'Assignments saved. Newly assigned people were notified.');

        case 'finalize_screening':
            if (!$can['finalize']) acp_finish($back, 'You cannot confirm screening.', '');
            if (empty($_POST['confirm'])) acp_finish($back, 'Tick the confirmation box first.', '');
            acp_finish(acp_back($opportunity_id), acg_finalize_screening($conn, $opportunity_id, $uid), 'Screening confirmed as finished.');

        case 'reopen_screening':
            if (!$can['finalize']) acp_finish($back, 'You cannot reopen screening.', '');
            acp_finish(acp_back($opportunity_id), acg_reopen_screening($conn, $opportunity_id, $uid), 'Screening reopened. Releases are blocked until it is confirmed finished again.');

        case 'resolve_unverified':
            if (!$can['release']) acp_finish($back, 'Only a release officer can confirm earlier outcomes.', '');
            $as = (string)($_POST['as'] ?? '');
            acp_finish(acp_back($opportunity_id), acg_resolve_unverified($conn, $opportunity_id, (array)($_POST['app_ids'] ?? []), $as, $uid),
                $as === 'told' ? 'Recorded as already told. Those applicants now see that outcome.' : 'Recorded as not told. Those outcomes can now be communicated.');

        case 'create_batch':
            if (!$can['prepare']) acp_finish($back, 'You cannot prepare communications.', '');
            $outcome = (string)($_POST['outcome_status'] ?? '');
            $r = acg_create_batch($conn, $opportunity_id, $outcome, (string)($_POST['subject'] ?? ''), (string)($_POST['body'] ?? ''), $uid,
                $outcome === ACG_GENERAL ? (array)($_POST['general_ids'] ?? []) : []);
            if (is_int($r)) acp_finish(acp_back($opportunity_id, $r), true, 'Draft communication created. Check the preview and recipients, then submit it for approval.');
            acp_finish($back, $r, '');

        case 'update_batch':
            if (!$can['prepare']) acp_finish($back, 'You cannot edit communications.', '');
            acp_finish($back, acg_update_batch($conn, $batch_id, (string)($_POST['subject'] ?? ''), (string)($_POST['body'] ?? ''), (array)($_POST['exclude'] ?? []), $uid),
                'Saved. Any earlier approvals no longer apply to this revision.');

        case 'submit_batch':
            if (!$can['prepare']) acp_finish($back, 'You cannot submit communications.', '');
            acp_finish($back, acg_submit($conn, $batch_id, $uid), 'Submitted for approval.');

        case 'decide':
            $kind = (string)($_POST['kind'] ?? '');
            if (($kind === 'selection' && !$can['selection']) || ($kind === 'communication' && !$can['comms']) || !in_array($kind, ['selection', 'communication'], true)) {
                acp_finish($back, 'You are not an approver for this step.', '');
            }
            $decision = ($_POST['decision'] ?? '') === 'returned' ? 'returned' : 'approved';
            acp_finish($back, acg_decide($conn, $batch_id, $kind, $decision, $uid, (string)($_POST['seen_hash'] ?? ''), (string)($_POST['reason'] ?? '')),
                $decision === 'returned' ? 'Returned for correction.' : 'Approval recorded.');

        case 'release':
            if (empty($_POST['confirm_release'])) acp_finish($back, 'Tick the confirmation box to release.', '');
            if ((string)($_POST['seen_hash'] ?? '') !== (string)($batch['content_hash'] ?? '')) acp_finish($back, 'The communication changed after you opened it. Review it again.', '');
            $r = acg_release($conn, $batch_id, $uid, $can['release']);
            if (!$r['ok'] && !$r['sent'] && !$r['failed'] && !$r['blocked']) acp_finish($back, 'Not released: ' . implode(' ', $r['errors']), '');
            acp_finish($back, ($r['failed'] || $r['blocked'] || $r['errors']) ? acp_dispatch_message($r) : true, 'Released. ' . acp_dispatch_message($r));

        case 'resume':
            if (!$can['release']) acp_finish($back, 'Only a release officer can resume delivery.', '');
            $r = acg_dispatch($conn, $batch_id, $uid);
            acp_finish($back, ($r['failed'] || $r['blocked'] || $r['errors']) ? acp_dispatch_message($r) : true, acp_dispatch_message($r));

        case 'retry_failed':
            if (!$can['release']) acp_finish($back, 'Only a release officer can retry delivery.', '');
            $r = acg_retry_failed($conn, $batch_id, $uid);
            acp_finish($back, ($r['failed'] || $r['blocked'] || $r['errors']) ? acp_dispatch_message($r) : true, acp_dispatch_message($r));

        case 'reconcile':
            if (!$can['release']) acp_finish($back, 'Only a release officer can reconcile delivery.', '');
            acp_finish($back, acg_reconcile($conn, (int)($_POST['recipient_id'] ?? 0), (string)($_POST['as'] ?? ''), $uid), 'Delivery record updated.');

        case 'cancel_batch':
            if (!$can['prepare'] && !$can['release']) acp_finish($back, 'You cannot cancel communications.', '');
            acp_finish($back, acg_cancel($conn, $batch_id, $uid), 'Communication cancelled. Unsent messages will not be delivered.');

        default:
            acp_finish($back, 'Unknown action.', '');
    }
}

/* Audit export (CSV) */
if (($_GET['export'] ?? '') === 'audit' && $ready && $opportunity_id > 0) {
    if (!$can['export']) {
        acp_finish(acp_back($opportunity_id), 'You cannot export the audit trail.', '');
    }
    $rows = acg_fetch_all($conn, 'SELECT x.created_at, x.event, x.batch_id, x.application_id, u.full_name, x.details
        FROM app_comm_audit x LEFT JOIN users u ON u.user_id = x.actor_id WHERE x.opportunity_id = ? ORDER BY x.audit_id', 'i', [$opportunity_id]);
    ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="communication-audit-' . $opportunity_id . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['When (UTC)', 'Event', 'Communication', 'Application', 'By', 'Details']);
    foreach ($rows as $r) {
        fputcsv($out, [$r['created_at'], $r['event'], $r['batch_id'], $r['application_id'], $r['full_name'], $r['details']]);
    }
    fclose($out);
    exit();
}

/* ============================================================
   VIEW DATA
============================================================ */
$STATUS_LABELS = [
    'draft' => ['Draft', 'badge-secondary'], 'awaiting_approval' => ['Awaiting approval', 'badge-warning'],
    'returned' => ['Returned', 'badge-danger'], 'approved' => ['Approved, not released', 'badge-info'],
    'released' => ['Released, delivering', 'badge-primary'], 'sent' => ['Sent', 'badge-success'],
    'partially_sent' => ['Partly sent', 'badge-warning'], 'cancelled' => ['Cancelled', 'badge-secondary'],
];
$DELIVERY_LABELS = [
    'pending' => 'Waiting', 'sending' => 'Sending (check)', 'sent' => 'Sent', 'failed' => 'Failed',
    'blocked' => 'Blocked', 'cancelled' => 'Not sent',
];

$fmt = function (?string $utc, ?string $tz): string {
    if (!$utc) {
        return '-';
    }
    try {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(acg_tz($tz))->format('d M Y, H:i T');
    } catch (Throwable) {
        return (string)$utc;
    }
};

$users = [];
$userName = function (int $id) use ($conn, &$users): string {
    if ($id <= 0) {
        return '-';
    }
    if (!isset($users[$id])) {
        $row = acg_fetch_one($conn, 'SELECT full_name FROM users WHERE user_id = ?', 'i', [$id]);
        $users[$id] = (string)($row['full_name'] ?? ('User #' . $id));
    }
    return $users[$id];
};

$opp = $opportunity_id > 0 && $ready ? acg_opportunity($conn, $opportunity_id) : null;
?>
<style>
.acp-pick { border: 1px solid var(--border, #e5e7eb); border-radius: 8px; padding: 10px; min-width: 0; }
.acp-pick legend { padding: 0 4px; }
.acp-pick-search { margin-bottom: 8px; }
.acp-pick-list { max-height: 220px; overflow-y: auto; display: flex; flex-direction: column; gap: 2px; }
.acp-pick-item { display: flex; align-items: center; gap: 8px; padding: 5px 6px; border-radius: 6px; cursor: pointer; font-weight: normal; margin: 0; }
.acp-pick-item:hover { background: var(--bg-soft, #f3f4f6); }
.acp-pick-item input { margin: 0; flex: none; }
.acp-pick-clear { padding-left: 0; margin-top: 4px; }
.acp-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; }
.tab-panel > .card:last-child { margin-bottom: 0; }
.acp-lock { border-left: 4px solid var(--red-fg, #b91c1c); }
.acp-open { border-left: 4px solid var(--green-fg, #15803d); }
.acp-lock ul, .acp-open ul { margin: 6px 0 0; padding-left: 18px; }
.acp-row { display: flex; gap: 12px; flex-wrap: wrap; align-items: flex-end; }
.acp-row .form-group { flex: 1 1 180px; margin: 0; }
.acp-preview { border: 1px solid var(--line, #e2e8f0); border-radius: 8px; padding: 14px; background: #fff; max-height: 420px; overflow: auto; }
.acp-muted { color: var(--ink-500, #64748b); font-size: 13px; }
.acp-actions { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
.acp-actions form { margin: 0; }
.acp-mono { font-family: ui-monospace, Consolas, monospace; font-size: 12px; }
</style>

<div class="page-stack">
<div class="page-header">
    <div>
        <h1><i class="fas fa-envelope-open-text" aria-hidden="true"></i> Application Communications</h1>
        <p class="acp-muted">Applicants learn an outcome only from here: after the deadline, once screening is confirmed finished,
            independently approved and explicitly released.</p>
        <p class="acp-muted" style="margin:6px 0 0"><button type="button" class="btn btn-secondary btn-sm" data-push-toggle data-csrf="<?= h(csrf_token()) ?>">Turn on push alerts on this device</button>
            <span data-push-status></span></p>
    </div>
    <?php if ($opp): ?>
        <a class="btn btn-secondary btn-sm" href="manage-applications?opportunity_id=<?= (int)$opportunity_id ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> Manage Applications</a>
    <?php endif; ?>
</div>

<?php if (!$ready): ?>
    <div class="alert alert-danger">The communication tables could not be created. Ask an administrator to run database/migrations/2026_12_15_application_comms_safeguards.sql.</div>
<?php elseif (!$opp): ?>
<?php
    // Inbox: work waiting for this user, then every opportunity with its lock state.
    $mine = acg_waiting_for($conn, $uid, $can);
    $opps = acg_fetch_all($conn, "SELECT o.opportunity_id, o.opportunity_title, o.deadline, o.status,
            (SELECT COUNT(*) FROM applications a WHERE a.opportunity_id = o.opportunity_id AND a.status <> 'Draft') AS apps
        FROM application_opportunities o ORDER BY o.deadline DESC, o.opportunity_id DESC LIMIT 200");
    if (!$acp_full_view) {
        $opps = array_values(array_filter($opps, static fn($o) => in_array((int)$o['opportunity_id'], $acp_named, true)));
    }
?>
    <div class="card"><div class="card-body">
        <h3>Waiting for you</h3>
        <?php if (!$mine): ?>
            <p class="acp-muted">Nothing needs your action.</p>
        <?php else: ?>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>Opportunity</th><th>Outcome</th><th>Status</th><th>Action</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($mine as $b): ?>
                    <tr>
                        <td><?= h($b['opportunity_title']) ?></td>
                        <td><?= h($b['outcome_status']) ?></td>
                        <td><span class="badge <?= h($STATUS_LABELS[$b['status']][1] ?? 'badge-secondary') ?>"><?= h($STATUS_LABELS[$b['status']][0] ?? $b['status']) ?></span></td>
                        <td><?= h($b['needs']) ?></td>
                        <td><a class="btn btn-primary btn-sm" href="<?= h(acp_back((int)$b['opportunity_id'], (int)$b['batch_id'])) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </div></div>

    <div class="card"><div class="card-body">
        <h3>Opportunities</h3>
        <div class="table-responsive"><table class="table">
            <thead><tr><th>Opportunity</th><th>Deadline</th><th>Applications</th><th>Decision communication</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($opps as $o): $lock = acg_scope_lock($conn, (int)$o['opportunity_id']); ?>
                <tr>
                    <td><?= h($o['opportunity_title']) ?></td>
                    <td><?= h($o['deadline'] ?: 'None') ?></td>
                    <td><?= (int)$o['apps'] ?></td>
                    <td><?= $lock ? '<i class="fas fa-lock" aria-hidden="true"></i> Locked: ' . h($lock[0]) : '<i class="fas fa-lock-open" aria-hidden="true"></i> Can be released' ?></td>
                    <td><a class="btn btn-secondary btn-sm" href="<?= h(acp_back((int)$o['opportunity_id'])) ?>">Open</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </div></div>
<?php else: ?>
<?php
    $policy = acg_policy($conn, $opportunity_id);
    $tz = $policy['timezone'] ?? ACG_DEFAULT_TIMEZONE;
    $lock = acg_scope_lock($conn, $opportunity_id);
    $close = acg_effective_close($policy, $opp);

    $statusCounts = [];
    foreach (acg_fetch_all($conn, "SELECT status, COUNT(*) n FROM applications WHERE opportunity_id = ? AND status <> 'Draft' GROUP BY status", 'i', [$opportunity_id]) as $r) {
        $statusCounts[(string)$r['status']] = (int)$r['n'];
    }
    $pendingOutcomes = appstatus_pending($conn, $opportunity_id);
    $pendingBy = [];
    foreach ($pendingOutcomes as $p) $pendingBy[$p['status']] = ($pendingBy[$p['status']] ?? 0) + 1;
    $eligibleBy = [];
    foreach (ACG_DECISION_STATUSES as $st) $eligibleBy[$st] = count(acg_eligible_applications($conn, $opportunity_id, $st));
    $generalCandidates = acg_general_candidates($conn, $opportunity_id);
    $unverified = acg_unverified($conn, $opportunity_id);
    $memberIds = [];
    foreach (acg_members($conn, $opportunity_id) as $m) $memberIds[$m['kind']][] = (int)$m['user_id'];
    $assignable = $can['assign'] ? acg_assignable_users($conn) : [];
    $eligibleMembers = ['selection' => $assignable, 'communication' => $assignable, 'release' => $assignable];
    $batches = acg_fetch_all($conn, 'SELECT * FROM app_comm_batches WHERE opportunity_id = ? ORDER BY batch_id DESC', 'i', [$opportunity_id]);
    $delivery = ['sent' => 0, 'failed' => 0, 'pending' => 0];
    foreach (acg_fetch_all($conn, "SELECT r.delivery_status, COUNT(*) n FROM app_comm_recipients r JOIN app_comm_batches b ON b.batch_id = r.batch_id
        WHERE b.opportunity_id = ? AND r.excluded = 0 GROUP BY r.delivery_status", 'i', [$opportunity_id]) as $r) {
        if (isset($delivery[$r['delivery_status']])) $delivery[$r['delivery_status']] = (int)$r['n'];
    }
    $awaiting = count(array_filter($batches, fn($b) => $b['status'] === 'awaiting_approval'));
    $screened = ($statusCounts['Under Review'] ?? 0) + array_sum(array_intersect_key($statusCounts, array_flip(ACG_DECISION_STATUSES)));
    $total = array_sum($statusCounts);
?>
    <div class="card"><div class="card-body acp-head">
        <div>
            <h2 style="margin:0"><?= h($opp['opportunity_title']) ?></h2>
            <p class="acp-muted" style="margin:4px 0 0">
                Opportunity status: <?= h($opp['status']) ?> &middot;
                Deadline: <?= h($opp['deadline'] ?: 'none (rolling)') ?> &middot;
                Communication may open: <?= $close ? h($close->setTimezone(acg_tz($tz))->format('d M Y, H:i T')) : 'not determined' ?>
            </p>
        </div>
        <span class="badge <?= $lock ? 'badge-danger' : 'badge-success' ?>"><i class="fas <?= $lock ? 'fa-lock' : 'fa-lock-open' ?>" aria-hidden="true"></i> <?= $lock ? 'Locked' : 'Open for release' ?></span>
    </div></div>

    <div class="stats-grid reports-stats">
        <div class="stat-card"><div class="stat-icon bg-primary"><i class="fas fa-file-lines" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Submitted applications</span><span class="stat-value"><?= (int)$total ?></span></div></div>
        <div class="stat-card"><div class="stat-icon bg-blue"><i class="fas fa-clipboard-check" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Reviewed or recommended</span><span class="stat-value"><?= (int)$screened ?></span><span class="stat-sub">of <?= (int)$total ?></span></div></div>
        <div class="stat-card"><div class="stat-icon bg-amber"><i class="fas fa-envelope" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Outcomes not yet communicated</span><span class="stat-value"><?= count($pendingOutcomes) ?></span></div></div>
        <div class="stat-card"><div class="stat-icon bg-purple"><i class="fas fa-user-check" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Awaiting approval</span><span class="stat-value"><?= (int)$awaiting ?></span></div></div>
        <div class="stat-card"><div class="stat-icon bg-slate"><i class="fas fa-hourglass-half" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Messages waiting</span><span class="stat-value"><?= (int)$delivery['pending'] ?></span></div></div>
        <div class="stat-card"><div class="stat-icon <?= $delivery['failed'] ? 'bg-red' : 'bg-green' ?>"><i class="fas fa-paper-plane" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Sent</span><span class="stat-value"><?= (int)$delivery['sent'] ?></span><span class="stat-sub"><?= (int)$delivery['failed'] ?> failed</span></div></div>
    </div>

    <div class="card <?= $lock ? 'acp-lock' : 'acp-open' ?>"><div class="card-body">
        <h3><i class="fas <?= $lock ? 'fa-lock' : 'fa-lock-open' ?>" aria-hidden="true"></i>
            Decision communication <?= $lock ? 'locked' : 'can be released (each communication still needs its approvals and an explicit release)' ?></h3>
        <?php if ($lock): ?><ul><?php foreach ($lock as $r): ?><li><?= h($r) ?></li><?php endforeach; ?></ul><?php endif; ?>
        <?php if ($policy && $policy['screening_finalized_at']): ?>
            <p class="acp-muted">Screening confirmed finished by <?= h($userName((int)$policy['screening_finalized_by'])) ?> on <?= h($fmt($policy['screening_finalized_at'], $tz)) ?>.</p>
        <?php endif; ?>
        <?php if ($can['finalize'] && $policy): ?>
            <div class="acp-actions">
            <?php if (!$policy['screening_finalized_at'] || $lock): ?>
                <form method="POST" onsubmit="return confirm('Confirm that screening for this opportunity is finished? Decisions may then be approved and released.');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="finalize_screening">
                    <input type="hidden" name="opportunity_id" value="<?= (int)$opportunity_id ?>">
                    <label><input type="checkbox" name="confirm" value="1" required> I confirm screening of every application is finished</label>
                    <button class="btn btn-primary btn-sm" <?= ($close && acg_now_utc() >= $close) ? '' : 'disabled title="Available after the application window closes"' ?>>Confirm screening finished</button>
                </form>
            <?php endif; ?>
            <?php if ($policy['screening_finalized_at']): ?>
                <form method="POST" onsubmit="return confirm('Reopen screening? Every release and unsent message for this opportunity is blocked until screening is confirmed finished again.');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="reopen_screening">
                    <input type="hidden" name="opportunity_id" value="<?= (int)$opportunity_id ?>">
                    <button class="btn btn-secondary btn-sm">Reopen screening</button>
                </form>
            <?php endif; ?>
            </div>
        <?php endif; ?>
    </div></div>

<?php
    // Tabs (includes/page-tabs.php). A link to one communication always opens its tab.
    $acpTabs = ['acpTabComms' => ['Communications', 'fa-envelope-open-text', count($batches)]];
    if ($can['prepare']) $acpTabs['acpTabPrepare'] = ['Prepare', 'fa-pen', null];
    $acpTabs['acpTabSetup'] = ['Policy & people', 'fa-sliders', null];
    if ($unverified) $acpTabs['acpTabEarlier'] = ['Earlier outcomes', 'fa-question-circle', count($unverified)];
    $acpTabs['acpTabAudit'] = ['Audit trail', 'fa-clock-rotate-left', null];
    $acpFirst = true;
?>
<?php if ($unverified): ?>
    <div class="alert alert-warning"><?= count($unverified) ?> earlier outcome(s) need checking before they can be shown or sent: see the <strong>Earlier outcomes</strong> tab.</div>
<?php endif; ?>
    <div class="tab-shell" data-page-tabs="acp-<?= (int)$opportunity_id ?>"<?= $batch_id ? ' data-page-tabs-fixed' : '' ?>>
        <div class="tab-nav" role="tablist" aria-label="Communication views">
        <?php foreach ($acpTabs as $tid => [$tl, $ti, $tn]): ?>
            <button type="button" role="tab" id="<?= $tid ?>-btn" class="tab-btn<?= $acpFirst ? ' active' : '' ?>" aria-controls="<?= $tid ?>" aria-selected="<?= $acpFirst ? 'true' : 'false' ?>">
                <i class="fas <?= $ti ?>" aria-hidden="true"></i> <?= h($tl) ?><?php if ($tn): ?> <span class="badge"><?= (int)$tn ?></span><?php endif; ?>
            </button>
        <?php $acpFirst = false; endforeach; ?>
        </div>
        <div class="tab-panels">
        <section class="tab-panel active" id="acpTabComms" role="tabpanel" aria-labelledby="acpTabComms-btn">
<?php if ($batch_id && ($batch = acg_batch($conn, $batch_id)) && (int)$batch['opportunity_id'] === $opportunity_id): ?>
<?php
    $recips = acg_recipients($conn, $batch_id);
    $approvals = acg_approvals($conn, $batch_id);
    $hash = acg_current_hash($conn, $batch);
    $count = acg_count_approvals($approvals, $hash, (int)$batch['prepared_by']);
    $isGeneral = acg_is_general($batch);
    $needSel = acg_need_selection($policy, $batch);
    $needCom = max(1, (int)($policy['required_comms_approvals'] ?? ACG_DEFAULT_COMMS_APPROVALS));
    $batchMembers = acg_members($conn, $opportunity_id);
    $iDecided = false;
    foreach ($approvals as $a) if ($a['content_hash'] === $hash && (int)$a['approver_id'] === $uid) $iDecided = true;
    $isPreparer = (int)$batch['prepared_by'] === $uid;
    $editable = acg_editable($batch);
    $active = array_values(array_filter($recips, fn($r) => !(int)$r['excluded']));
    $releaseReasons = acg_gate($conn, $batch_id, 'release', $can['release'], $uid);
    $sample = $active[0] ?? $recips[0] ?? null;
    [$pvSubject, $pvHtml] = $sample ? acg_render($batch, $sample, $opp) : ['', ''];
    $stuck = array_filter($recips, fn($r) => $r['delivery_status'] === 'sending');
?>
    <div class="card" id="batch"><div class="card-body">
        <div class="acp-actions" style="justify-content:space-between">
            <h3 style="margin:0">Communication #<?= (int)$batch_id ?>: <?= h($isGeneral ? 'General message (no outcome)' : $batch['outcome_status']) ?> &middot; revision <?= (int)$batch['revision'] ?></h3>
            <span class="badge <?= h($STATUS_LABELS[$batch['status']][1] ?? 'badge-secondary') ?>"><?= h($STATUS_LABELS[$batch['status']][0] ?? $batch['status']) ?></span>
        </div>
        <p class="acp-muted">Prepared by <?= h($userName((int)$batch['prepared_by'])) ?> &middot; <?= count($active) ?> recipient(s) &middot; revision code <span class="acp-mono"><?= h(substr($hash, 0, 12)) ?></span>
            <?php if ($batch['released_at']): ?> &middot; released by <?= h($userName((int)$batch['released_by'])) ?> on <?= h($fmt($batch['released_at'], $tz)) ?><?php endif; ?></p>
        <?php if ($batch['status'] === 'returned' && $batch['return_reason']): ?>
            <div class="alert alert-warning"><strong>Returned:</strong> <?= nl2br(h($batch['return_reason'])) ?></div>
        <?php endif; ?>

        <h4>Preview<?= $sample ? ' (as ' . h($sample['contact_name'] ?: 'first recipient') . ' will see it)' : '' ?></h4>
        <p><strong>Subject:</strong> <?= h($pvSubject) ?></p>
        <div class="acp-preview"><?= $pvHtml /* rendered from escaped template */ ?></div>

        <h4 style="margin-top:16px">Approvals</h4>
        <p><?php if (!$isGeneral): ?>Selection: <?= count($count['selection']) ?> of <?= $needSel ?> &middot; <?php endif; ?>Communications: <?= count($count['comms']) ?> of <?= $needCom ?></p>
        <?php if ($isGeneral): ?><p class="acp-muted">A general message reveals no outcome: it needs no deadline or screening confirmation, but still needs
            independent approval and an explicit release. It does not change what applicants see.</p><?php endif; ?>
        <?php if ($approvals): ?>
            <ul>
            <?php foreach ($approvals as $a): ?>
                <li class="<?= $a['content_hash'] === $hash ? '' : 'acp-muted' ?>">
                    <?= h($userName((int)$a['approver_id'])) ?>: <?= h($a['decision']) ?> (<?= h($a['kind']) ?>) <?= h($fmt($a['created_at'], $tz)) ?>
                    <?= $a['content_hash'] === $hash ? '' : ' &middot; earlier revision, no longer counts' ?>
                    <?= $a['reason'] ? ' &middot; ' . h($a['reason']) : '' ?>
                </li>
            <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <div class="acp-actions">
        <?php if (in_array($batch['status'], ['awaiting_approval', 'approved'], true)): ?>
            <?php foreach (($isGeneral ? ['communication' => 'content and audience'] : ['selection' => 'selection decisions', 'communication' => 'content and audience']) as $kind => $what): ?>
                <?php
                    $permitted = $kind === 'selection' ? $can['selection'] : $can['comms'];
                    $why = !$permitted ? 'You are not an approver for this step'
                        : (!acg_scope_allows($batchMembers, $kind, $uid) ? 'You are not named as an approver for this opportunity'
                        : ($isPreparer ? 'You prepared this communication'
                        : ($iDecided ? 'You already decided on this revision'
                        : ($kind === 'communication' && count($count['selection']) < $needSel ? 'Selection approvals come first' : ''))));
                ?>
                <form method="POST" onsubmit="return confirm('Approve the <?= h($what) ?> of revision <?= h(substr($hash, 0, 12)) ?> for <?= count($active) ?> recipient(s)?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="decide"><input type="hidden" name="kind" value="<?= h($kind) ?>">
                    <input type="hidden" name="decision" value="approved"><input type="hidden" name="batch_id" value="<?= (int)$batch_id ?>">
                    <input type="hidden" name="seen_hash" value="<?= h($hash) ?>">
                    <button class="btn btn-success btn-sm" <?= $why ? 'disabled title="' . h($why) . '"' : '' ?>>Approve <?= h($what) ?></button>
                </form>
            <?php endforeach; ?>
            <?php if (($can['selection'] || $can['comms']) && !$isPreparer && !$iDecided): ?>
                <form method="POST">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="decide"><input type="hidden" name="decision" value="returned">
                    <input type="hidden" name="kind" value="<?= ($can['selection'] && !$isGeneral) ? 'selection' : 'communication' ?>">
                    <input type="hidden" name="batch_id" value="<?= (int)$batch_id ?>"><input type="hidden" name="seen_hash" value="<?= h($hash) ?>">
                    <input class="form-control" style="display:inline-block;width:auto" name="reason" placeholder="Reason for returning" required>
                    <button class="btn btn-warning btn-sm">Return for correction</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($can['prepare'] && in_array($batch['status'], ['draft', 'returned'], true)): ?>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="submit_batch"><input type="hidden" name="batch_id" value="<?= (int)$batch_id ?>">
                <button class="btn btn-primary btn-sm">Submit for approval</button>
            </form>
        <?php endif; ?>
        </div>

        <?php if (in_array($batch['status'], ['approved', 'awaiting_approval'], true)): ?>
            <h4 style="margin-top:16px">Release</h4>
            <?php if ($releaseReasons): ?>
                <div class="alert alert-warning"><strong>Cannot be released yet:</strong><ul><?php foreach ($releaseReasons as $r): ?><li><?= h($r) ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
            <form method="POST" onsubmit="return confirm('Release now? <?= count($active) ?> applicant(s) will be emailed this <?= h($batch['outcome_status']) ?> message and will then see the outcome. Emails cannot be recalled once sent.');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="release"><input type="hidden" name="batch_id" value="<?= (int)$batch_id ?>">
                <input type="hidden" name="seen_hash" value="<?= h($hash) ?>">
                <label><input type="checkbox" name="confirm_release" value="1" required> I authorise sending this approved message to the <?= count($active) ?> recipient(s) listed below</label>
                <button class="btn btn-danger btn-sm" <?= $releaseReasons ? 'disabled' : '' ?>><i class="fas fa-paper-plane" aria-hidden="true"></i> Release</button>
            </form>
        <?php endif; ?>

        <?php if ($can['release'] && in_array($batch['status'], ['released', 'partially_sent'], true)): ?>
            <div class="acp-actions" style="margin-top:12px">
                <form method="POST"><?= csrf_field() ?><input type="hidden" name="action" value="resume"><input type="hidden" name="batch_id" value="<?= (int)$batch_id ?>">
                    <button class="btn btn-primary btn-sm">Continue delivery</button></form>
                <form method="POST" onsubmit="return confirm('Try the failed messages again?');"><?= csrf_field() ?><input type="hidden" name="action" value="retry_failed"><input type="hidden" name="batch_id" value="<?= (int)$batch_id ?>">
                    <button class="btn btn-secondary btn-sm">Retry failed</button></form>
            </div>
        <?php endif; ?>

        <?php if (!in_array($batch['status'], ['sent', 'cancelled'], true) && ($can['prepare'] || $can['release'])): ?>
            <form method="POST" style="margin-top:12px" onsubmit="return confirm('Cancel this communication? Messages not yet sent will not be delivered.');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="cancel_batch"><input type="hidden" name="batch_id" value="<?= (int)$batch_id ?>">
                <button class="btn btn-outline-danger btn-sm">Cancel communication</button>
            </form>
        <?php endif; ?>

        <h4 style="margin-top:16px">Recipients</h4>
        <?php if ($stuck): ?>
            <div class="alert alert-warning">Some messages were handed to the mail server but no result came back. Check the mail log before choosing:
                record them as sent, or as not sent so they can be retried. They are never resent automatically.</div>
        <?php endif; ?>
        <form method="POST" id="acp-edit">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="update_batch"><input type="hidden" name="batch_id" value="<?= (int)$batch_id ?>">
            <div class="table-responsive"><table class="table">
                <thead><tr><?php if ($editable && $can['prepare']): ?><th>Exclude</th><?php endif; ?><th>Applicant</th><th>Email</th><th>Outcome</th><th>Delivery</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($recips as $r): ?>
                    <tr class="<?= (int)$r['excluded'] ? 'acp-muted' : '' ?>">
                        <?php if ($editable && $can['prepare']): ?><td><input type="checkbox" name="exclude[]" value="<?= (int)$r['application_id'] ?>" <?= (int)$r['excluded'] ? 'checked' : '' ?>></td><?php endif; ?>
                        <td><a href="view-application?id=<?= (int)$r['application_id'] ?>"><?= h($r['contact_name'] ?: ('#' . $r['application_id'])) ?></a></td>
                        <td><?= h($r['email'] ?: 'none') ?></td>
                        <td><?= h($r['snapshot_status']) ?></td>
                        <td><?= h((int)$r['excluded'] ? 'Excluded' : ($DELIVERY_LABELS[$r['delivery_status']] ?? $r['delivery_status'])) ?><?= $r['last_error'] ? '<br><span class="acp-muted">' . h($r['last_error']) . '</span>' : '' ?></td>
                        <td>
                            <?php if ($r['delivery_status'] === 'sending' && $can['release']): ?>
                                <button form="rec-<?= (int)$r['recipient_id'] ?>-s" class="btn btn-secondary btn-sm">Was sent</button>
                                <button form="rec-<?= (int)$r['recipient_id'] ?>-f" class="btn btn-secondary btn-sm">Not sent</button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($editable && $can['prepare']): ?>
                <div class="form-group"><label class="form-label" for="b_subject">Subject</label>
                    <input id="b_subject" class="form-control" name="subject" maxlength="255" value="<?= h($batch['subject']) ?>" required></div>
                <div class="form-group"><label class="form-label" for="b_body">Message</label>
                    <textarea id="b_body" class="form-control" name="body" rows="9" required><?= h($batch['body']) ?></textarea>
                    <p class="acp-muted">Placeholders: {name}, {opportunity}, {reference}. Internal reasons and notes are never added automatically.</p></div>
                <button class="btn btn-primary btn-sm" onclick="return confirm('Saving creates a new revision. Approvals already given will no longer count. Continue?');">Save changes</button>
            <?php endif; ?>
        </form>
        <?php foreach ($stuck as $r): foreach (['s' => 'sent', 'f' => 'failed'] as $k => $as): ?>
            <form method="POST" id="rec-<?= (int)$r['recipient_id'] ?>-<?= $k ?>" onsubmit="return confirm('Record this message as <?= $as === 'sent' ? 'delivered' : 'not sent' ?>?');">
                <?= csrf_field() ?><input type="hidden" name="action" value="reconcile"><input type="hidden" name="batch_id" value="<?= (int)$batch_id ?>">
                <input type="hidden" name="recipient_id" value="<?= (int)$r['recipient_id'] ?>"><input type="hidden" name="as" value="<?= $as ?>">
            </form>
        <?php endforeach; endforeach; ?>
    </div></div>
<?php endif; ?>

    <div class="card"><div class="card-body">
        <h3>Communications</h3>
        <?php if ($batches): ?>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>#</th><th>Outcome</th><th>Status</th><th>Revision</th><th>Prepared by</th><th>Updated</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($batches as $b): ?>
                    <tr>
                        <td><?= (int)$b['batch_id'] ?></td>
                        <td><?= h($b['outcome_status']) ?></td>
                        <td><span class="badge <?= h($STATUS_LABELS[$b['status']][1] ?? 'badge-secondary') ?>"><?= h($STATUS_LABELS[$b['status']][0] ?? $b['status']) ?></span></td>
                        <td><?= (int)$b['revision'] ?></td>
                        <td><?= h($userName((int)$b['prepared_by'])) ?></td>
                        <td><?= h($fmt($b['updated_at'], $tz)) ?></td>
                        <td><a class="btn btn-secondary btn-sm" href="<?= h(acp_back($opportunity_id, (int)$b['batch_id'], '#batch')) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php else: ?>
            <p class="acp-muted">No communications prepared yet.</p>
        <?php endif; ?>
    </div></div>
        </section>
<?php if ($can['prepare']): ?>
        <section class="tab-panel" id="acpTabPrepare" role="tabpanel" aria-labelledby="acpTabPrepare-btn">
        <?php if ($can['prepare']): ?>
    <div class="card"><div class="card-body">
            <h3>Prepare a communication</h3>
            <p class="acp-muted">Drafts can be prepared at any time; they cannot be released until the lock above is lifted.
                Recipients are every applicant with the chosen outcome who has not been told it yet and is not in another live communication.</p>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_batch">
                <input type="hidden" name="opportunity_id" value="<?= (int)$opportunity_id ?>">
                <div class="form-group"><label class="form-label" for="c_outcome">Outcome</label>
                    <select id="c_outcome" class="form-control" name="outcome_status" required onchange="acpTemplate(this.value)">
                        <option value="">Choose...</option>
                        <?php foreach ($eligibleBy as $st => $n): ?>
                            <option value="<?= h($st) ?>" <?= $n ? '' : 'disabled' ?>><?= h($st) ?> (<?= (int)$n ?> waiting)</option>
                        <?php endforeach; ?>
                        <option value="<?= h(ACG_GENERAL) ?>" <?= $generalCandidates ? '' : 'disabled' ?>>General message, no outcome (e.g. request for information)</option>
                    </select></div>
                <div class="form-group" id="c_general" hidden>
                    <label class="form-label">Recipients of the general message</label>
                    <p class="acp-muted">Never use this to hint at a decision; an independent approver checks the wording.</p>
                    <div style="max-height:220px;overflow:auto;border:1px solid var(--line,#e2e8f0);border-radius:8px;padding:8px">
                    <?php foreach ($generalCandidates as $gc): ?>
                        <label style="display:block;font-weight:normal"><input type="checkbox" name="general_ids[]" value="<?= (int)$gc['application_id'] ?>">
                            <?= h(($gc['contact_name'] ?: $gc['startup_name']) . ($gc['startup_name'] && $gc['contact_name'] !== $gc['startup_name'] ? ' - ' . $gc['startup_name'] : '')) ?>
                            <?= trim((string)$gc['email']) === '' ? '<em class="acp-muted">(no email)</em>' : '' ?></label>
                    <?php endforeach; ?>
                    </div>
                </div>
                <div class="form-group"><label class="form-label" for="c_subject">Subject</label>
                    <input id="c_subject" class="form-control" name="subject" maxlength="255" required></div>
                <div class="form-group"><label class="form-label" for="c_body">Message</label>
                    <textarea id="c_body" class="form-control" name="body" rows="9" required></textarea>
                    <p class="acp-muted">Placeholders: {name}, {opportunity}, {reference}.</p></div>
                <button class="btn btn-primary btn-sm">Create draft</button>
            </form>
            <script>
            <?php $acpKinds = array_merge(ACG_DECISION_STATUSES, [ACG_GENERAL]); ?>
            const ACP_TEMPLATES = <?= json_encode(array_combine($acpKinds, array_map('acg_default_template', $acpKinds)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            function acpTemplate(outcome) {
                document.getElementById('c_general').hidden = outcome !== <?= json_encode(ACG_GENERAL) ?>;
                const t = ACP_TEMPLATES[outcome];
                if (!t) return;
                const s = document.getElementById('c_subject'), b = document.getElementById('c_body');
                if (!s.value || confirm('Replace the subject and message with the standard wording?')) { s.value = t[0]; b.value = t[1]; }
            }
            </script>
    </div></div>
        <?php endif; ?>
        </section>
<?php endif; ?>
        <section class="tab-panel" id="acpTabSetup" role="tabpanel" aria-labelledby="acpTabSetup-btn">
    <div class="card"><div class="card-body">
        <h3>Communication policy</h3>
        <?php if (!$policy): ?>
            <p class="acp-muted">No policy yet: decision communication is blocked for this opportunity until an administrator sets one up.</p>
        <?php endif; ?>
        <?php if ($can['policy']): ?>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_policy">
                <input type="hidden" name="opportunity_id" value="<?= (int)$opportunity_id ?>">
                <div class="acp-row">
                    <div class="form-group">
                        <label class="form-label" for="p_sel">Distinct selection approvers</label>
                        <input id="p_sel" class="form-control" type="number" min="1" max="5" name="required_selection_approvals" value="<?= (int)($policy['required_selection_approvals'] ?? ACG_DEFAULT_SELECTION_APPROVALS) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="p_com">Independent communications approvers</label>
                        <input id="p_com" class="form-control" type="number" min="1" max="5" name="required_comms_approvals" value="<?= (int)($policy['required_comms_approvals'] ?? ACG_DEFAULT_COMMS_APPROVALS) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="p_tz">Timezone</label>
                        <input id="p_tz" class="form-control" type="text" name="timezone" value="<?= h($tz) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="p_close">Release cutoff (optional; required if there is no deadline)</label>
                        <input id="p_close" class="form-control" type="datetime-local" name="closing_local"
                               value="<?= !empty($policy['closing_at']) ? h((new DateTimeImmutable($policy['closing_at'], new DateTimeZone('UTC')))->setTimezone(acg_tz($tz))->format('Y-m-d\TH:i')) : '' ?>">
                    </div>
                </div>
                <p class="acp-muted">The cutoff can only delay communication past the deadline, never bring it forward. Changing the deadline or cutoff
                    requires screening to be confirmed again. Lowering approval counts is recorded in the audit trail.</p>
                <label><input type="checkbox" name="release_independent" value="1" <?= (int)($policy['release_independent'] ?? 1) === 1 ? 'checked' : '' ?>>
                    The release officer must not be the preparer or one of the approvers (recommended)</label>
                <label><input type="checkbox" name="comms_enabled" value="1" <?= !empty($policy['comms_enabled']) ? 'checked' : '' ?>> Allow decision communication for this opportunity</label>
                <div><button class="btn btn-primary btn-sm">Save policy</button></div>
            </form>
        <?php elseif ($policy): ?>
            <p>Selection approvers: <?= (int)$policy['required_selection_approvals'] ?> &middot; Communications approvers: <?= (int)$policy['required_comms_approvals'] ?>
               &middot; Timezone: <?= h($tz) ?> &middot; Cutoff: <?= h($fmt($policy['closing_at'], $tz)) ?> &middot; <?= $policy['comms_enabled'] ? 'Enabled' : 'Disabled' ?>
               &middot; Independent release: <?= (int)($policy['release_independent'] ?? 1) === 1 ? 'yes' : 'no' ?></p>
        <?php endif; ?>
    </div></div>

    <div class="card"><div class="card-body">
        <h3>Assigned people</h3>
        <p class="acp-muted">Choose from all staff, reviewers and consultants. When names are chosen for a step, only they can act on it for
            this opportunity, even if their role would not normally allow it. Leave a list empty to let anyone whose role allows it act.
            Assigned people get a bell and push alert for each step. The release officer still cannot be the preparer or an approver.</p>
        <?php if ($can['assign']): ?>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_members">
                <input type="hidden" name="opportunity_id" value="<?= (int)$opportunity_id ?>">
                <div class="acp-row">
                <?php foreach (ACG_MEMBER_KINDS as $mk => $mlabel): ?>
                    <fieldset class="form-group acp-pick" data-acp-pick>
                        <legend class="form-label"><?= h($mlabel) ?> <span class="badge badge-secondary" data-acp-count><?= count($memberIds[$mk] ?? []) ?></span></legend>
                        <input type="search" class="form-control acp-pick-search" placeholder="Search names or roles" aria-label="Search <?= h($mlabel) ?>" data-acp-search>
                        <div class="acp-pick-list">
                            <?php
                            // Chosen people first, then everyone else by name.
                            $mkList = $eligibleMembers[$mk];
                            usort($mkList, static fn($a, $b) => [!in_array((int)$a['user_id'], $memberIds[$mk] ?? [], true), $a['full_name']]
                                <=> [!in_array((int)$b['user_id'], $memberIds[$mk] ?? [], true), $b['full_name']]);
                            foreach ($mkList as $su): $on = in_array((int)$su['user_id'], $memberIds[$mk] ?? [], true); ?>
                                <label class="acp-pick-item" data-acp-text="<?= h(strtolower($su['full_name'] . ' ' . $su['role'])) ?>">
                                    <input type="checkbox" name="members[<?= h($mk) ?>][]" value="<?= (int)$su['user_id'] ?>" <?= $on ? 'checked' : '' ?>>
                                    <span><?= h($su['full_name']) ?> <small class="acp-muted"><?= h($su['role']) ?></small></span>
                                </label>
                            <?php endforeach; ?>
                            <p class="acp-muted acp-pick-none" hidden>No matches.</p>
                        </div>
                        <button type="button" class="btn btn-link btn-sm acp-pick-clear" data-acp-clear>Clear</button>
                    </fieldset>
                <?php endforeach; ?>
                </div>
                <button class="btn btn-primary btn-sm">Save assignments</button>
            </form>
        <?php else: ?>
            <?php $anyNamed = false; foreach (ACG_MEMBER_KINDS as $mk => $mlabel): if (!empty($memberIds[$mk])): $anyNamed = true; ?>
                <p><?= h($mlabel) ?>: <?= h(implode(', ', array_map($userName, $memberIds[$mk]))) ?></p>
            <?php endif; endforeach; ?>
            <?php if (!$anyNamed): ?><p class="acp-muted">Nobody assigned: anyone with the permission can act.</p><?php endif; ?>
        <?php endif; ?>
    </div></div>
        </section>
<?php if ($unverified): ?>
        <section class="tab-panel" id="acpTabEarlier" role="tabpanel" aria-labelledby="acpTabEarlier-btn">
    <div class="card acp-lock"><div class="card-body">
        <h3><i class="fas fa-question-circle" aria-hidden="true"></i> <?= count($unverified) ?> earlier outcome(s) need checking</h3>
        <p class="acp-muted">These outcomes were recorded before this system tracked delivery. They may or may not have been emailed, so
            applicants do not see them and they are not offered for a new communication until someone confirms.</p>
        <?php if ($can['release']): ?>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="resolve_unverified"><input type="hidden" name="opportunity_id" value="<?= (int)$opportunity_id ?>">
            <div class="table-responsive"><table class="table">
                <thead><tr><th></th><th>Applicant</th><th>Recorded outcome</th><th>Current status</th></tr></thead>
                <tbody>
                <?php foreach ($unverified as $u): ?>
                    <tr><td><input type="checkbox" name="app_ids[]" value="<?= (int)$u['application_id'] ?>"></td>
                        <td><a href="view-application?id=<?= (int)$u['application_id'] ?>"><?= h($u['startup_name'] ?: '#' . $u['application_id']) ?></a></td>
                        <td><?= h($u['status']) ?></td><td><?= h($u['current_status']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <div class="acp-actions">
                <button class="btn btn-secondary btn-sm" name="as" value="told" onclick="return confirm('Confirm these applicants were already told this outcome? They will then see it.');">They were told</button>
                <button class="btn btn-secondary btn-sm" name="as" value="not_told" onclick="return confirm('Record that these applicants were NOT told? Their outcome can then be communicated.');">They were not told</button>
            </div>
        </form>
        <?php endif; ?>
    </div></div>
        </section>
<?php endif; ?>
        <section class="tab-panel" id="acpTabAudit" role="tabpanel" aria-labelledby="acpTabAudit-btn">
<?php
    $audit = acg_fetch_all($conn, 'SELECT x.*, u.full_name FROM app_comm_audit x LEFT JOIN users u ON u.user_id = x.actor_id
        WHERE x.opportunity_id = ? ORDER BY x.audit_id DESC LIMIT 50', 'i', [$opportunity_id]);
?>
    <div class="card"><div class="card-body">
        <div class="acp-actions" style="justify-content:space-between">
            <h3 style="margin:0">Audit trail (latest 50)</h3>
            <a class="btn btn-secondary btn-sm" href="application-communications?opportunity_id=<?= (int)$opportunity_id ?>&export=audit"><i class="fas fa-download" aria-hidden="true"></i> Export CSV</a>
        </div>
        <?php if (!$audit): ?>
            <p class="acp-muted">Nothing recorded yet.</p>
        <?php else: ?>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>When</th><th>Event</th><th>By</th><th>Communication</th><th>Application</th><th>Details</th></tr></thead>
                <tbody>
                <?php foreach ($audit as $x): ?>
                    <tr>
                        <td><?= h($fmt($x['created_at'], $tz)) ?></td>
                        <td><?= h(str_replace('_', ' ', $x['event'])) ?></td>
                        <td><?= h($x['full_name'] ?: '-') ?></td>
                        <td><?= $x['batch_id'] ? '#' . (int)$x['batch_id'] : '' ?></td>
                        <td><?= $x['application_id'] ? '#' . (int)$x['application_id'] : '' ?></td>
                        <td class="acp-mono"><?= h(mb_substr((string)$x['details'], 0, 300)) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </div></div>
        </section>
        </div>
    </div>
<?php endif; ?>
</div>

<script src="../js/push.js" defer></script>
<script>
/* Assigned people: checkbox lists with search, count and clear */
document.querySelectorAll('[data-acp-pick]').forEach(function (box) {
    var items = Array.prototype.slice.call(box.querySelectorAll('.acp-pick-item'));
    var count = box.querySelector('[data-acp-count]');
    var none = box.querySelector('.acp-pick-none');
    function recount() { count.textContent = box.querySelectorAll('input[type=checkbox]:checked').length; }
    box.addEventListener('change', recount);
    box.querySelector('[data-acp-search]').addEventListener('input', function () {
        var q = this.value.trim().toLowerCase(), shown = 0;
        items.forEach(function (it) { var ok = !q || it.dataset.acpText.indexOf(q) !== -1; it.hidden = !ok; if (ok) shown++; });
        none.hidden = shown > 0;
    });
    box.querySelector('[data-acp-clear]').addEventListener('click', function () {
        items.forEach(function (it) { it.querySelector('input').checked = false; });
        recount();
    });
});
</script>
<?php include 'includes/page-tabs.php'; ?>
<?php include 'includes/footer.php'; ?>
