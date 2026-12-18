<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Report a safeguarding concern (any staff member) and follow it up
|--------------------------------------------------------------------------
| view=report  the form: anonymous (default) or with my name
| view=done    the tracking code, shown once after reporting
| view=track   enter a tracking code: status, messages from the team, and
|              a form to add information (the code is posted each time,
|              never kept in the session or the URL)
| view=mine    reports made under my own name
|
| Anonymous reports store no user id and are not written to the activity
| log; only a hash of the tracking code links the reporter to the case.
*/

ob_start();
$page_title = 'Report a Concern';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/safeguarding.php';
check_role(IMS_STAFF_ROLES);

$uid = (int)$_SESSION['user_id'];
$esc = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$fmt = static fn(?string $d): string => $d ? date('d M Y', strtotime($d)) : '-';

if (!sg_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="alert alert-warning">Reporting is unavailable right now. Please speak to the safeguarding lead directly.</div>';
    include 'includes/footer.php';
    exit;
}

$view = in_array($_GET['view'] ?? '', ['done', 'track', 'mine'], true) ? (string)$_GET['view'] : 'report';
$errors = [];
$old = [];
$tracked = null;
$trackError = '';
$trackCode = '';
$flash = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!verify_csrf_token((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'report') {
        $anonymous = ($_POST['identity'] ?? 'anonymous') !== 'named';
        try {
            $result = sg_report($conn, $_POST, $uid, false, $anonymous, true);
        } catch (Throwable $e) {
            error_log('[report-concern] report failed');   // no details: the report may be anonymous
            $result = ['errors' => ['_' => 'The report could not be saved. Please try again, or speak to the safeguarding lead.']];
        }
        if (isset($result['id'])) {
            if (!$anonymous && function_exists('log_action')) {
                log_action($uid, 'Report Safeguarding Concern', 'sg_cases', $result['id'], $result['ref']);
            }
            // Shown once on the next page, then forgotten.
            $_SESSION['sg_new_report'] = ['code' => $result['code'], 'ref' => $result['ref'], 'anonymous' => $anonymous];
            header('Location: report-concern?view=done', true, 303);
            exit;
        }
        $errors = $result['errors'];
        $old = $_POST;
        $view = 'report';
    } elseif ($action === 'track' || $action === 'add_info') {
        $view = 'track';
        $trackCode = strtoupper(trim((string)($_POST['code'] ?? '')));
        $limitKey = 'sg-track|' . session_id();
        if (function_exists('ims_rate_limit_too_many') && ims_rate_limit_too_many($limitKey, 10, 900)) {
            $trackError = 'Too many attempts. Please wait 15 minutes and try again.';
        } else {
            $tracked = $trackCode !== '' ? sg_case_by_code($conn, $trackCode) : null;
            if (!$tracked) {
                if (function_exists('ims_rate_limit_hit')) {
                    ims_rate_limit_hit($limitKey, 900);
                }
                $trackError = 'No report has that tracking code. Check it and try again.';
            } elseif ($action === 'add_info') {
                $info = sg_text($_POST, 'info', 5000);
                if ($info === '') {
                    $trackError = 'Write the information you want to add.';
                } else {
                    sg_add_action($conn, (int)$tracked['case_id'], $tracked['is_anonymous'] ? null : $uid, $info, '', true, true);
                    foreach (array_keys($tracked['assigned_to'] ? [(int)$tracked['assigned_to'] => 1] : sg_case_handlers($conn)) as $to) {
                        sg_notify((int)$to, 'Safeguarding case ' . $tracked['case_ref'], 'The reporter added information. Open Safeguarding to see it.', (int)$tracked['case_id'], (string)$tracked['risk_level']);
                    }
                    $flash = 'Thank you. Your information was added and the safeguarding team has been told.';
                }
            }
        }
    }
}

if ($view === 'done') {
    $new = $_SESSION['sg_new_report'] ?? null;
    unset($_SESSION['sg_new_report']);
    if (!$new) {
        header('Location: report-concern?view=track');
        exit;
    }
}
$updates = $tracked ? sg_reporter_updates($conn, (int)$tracked['case_id']) : [];
$mine = $view === 'mine' ? sg_my_reports($conn, $uid) : [];
$statusBadge = ['Reported' => 'badge-warning', 'Assessing' => 'badge-info', 'Action taken' => 'badge-purple', 'Referred' => 'badge-info', 'Closed' => 'badge-success'];

include 'includes/header.php';
?>
<style>
.rc-tabbar { padding: 0; }
.rc-tabbar .tab-nav { border-bottom: 0; }
.rc-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 14px 18px; }
.rc-grid .form-group { margin: 0; }
.rc-wide { grid-column: 1 / -1; }
.rc-err { color: var(--red-fg, #b91c1c); font-size: 13px; font-weight: 600; margin-top: 4px; }
.rc-choice { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 12px; }
.rc-choice label { display: flex; gap: 10px; align-items: flex-start; padding: 14px; border: 2px solid var(--ink-100, #e5e7eb); border-radius: 10px; cursor: pointer; text-transform: none; letter-spacing: 0; font-size: 14px; font-weight: 500; }
.rc-choice label:has(input:checked) { border-color: var(--brand-500, #4f46e5); background: var(--brand-50, #eef2ff); }
.rc-choice strong { display: block; margin-bottom: 2px; }
.rc-code { font: 700 28px/1.2 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; letter-spacing: 3px; padding: 14px 18px; border: 2px dashed var(--brand-500, #4f46e5); border-radius: 10px; display: inline-block; background: var(--surface-card, #fff); user-select: all; }
.rc-steps { list-style: none; display: flex; flex-wrap: wrap; gap: 6px; margin: 10px 0 0; padding: 0; }
.rc-steps li { padding: 6px 12px; border-radius: 999px; background: var(--ink-50, #f3f4f6); color: var(--ink-400, #6b7280); font-size: 13px; font-weight: 600; }
.rc-steps li.on { background: var(--brand-500, #4f46e5); color: #fff; }
.rc-updates { list-style: none; margin: 0; padding: 0; }
.rc-updates li { padding: 10px 0; border-bottom: 1px solid var(--ink-50, #f3f4f6); }
.rc-updates li:last-child { border-bottom: 0; }
.rc-updates .rc-when { font-size: 12px; color: var(--ink-400, #6b7280); }
.rc-updates p { margin: 4px 0 0; white-space: pre-wrap; }
.rc-named[hidden] { display: none; }
</style>

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-shield-heart" aria-hidden="true"></i> Report a Concern</h1>
            <p>Tell the safeguarding team about abuse, exploitation, harassment or misconduct. You can stay anonymous and still follow what happens.</p>
        </div>
    </div>

    <div class="card rc-tabbar">
        <nav class="tab-nav" aria-label="Report a concern">
            <?php foreach (['report' => ['fa-plus', 'Report a concern'], 'track' => ['fa-magnifying-glass', 'Check a report'], 'mine' => ['fa-list', 'Reports under my name']] as $key => [$icon, $label]):
                $active = $view === $key || ($key === 'report' && $view === 'done'); ?>
                <a class="tab-btn<?= $active ? ' active' : '' ?>" href="report-concern<?= $key === 'report' ? '' : '?view=' . $key ?>"<?= $active ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $label ?></a>
            <?php endforeach; ?>
        </nav>
    </div>

<?php if ($view === 'report'):
    $val = static fn(string $k): string => $esc($old[$k] ?? '');
    $err = static fn(string $k): string => isset($errors[$k]) ? '<div class="rc-err">' . $esc($errors[$k]) . '</div>' : '';
    $named = ($old['identity'] ?? 'anonymous') === 'named';
?>
    <?php if (isset($errors['_'])): ?><div class="alert alert-danger" role="alert"><?= $esc($errors['_']) ?></div><?php elseif ($errors): ?><div class="alert alert-danger" role="alert">Not sent yet. Please correct the entries marked below.</div><?php endif; ?>
    <div class="alert alert-info"><span><i class="fas fa-phone" aria-hidden="true"></i> If someone is in immediate danger, call the police or emergency services first.</span></div>

    <form method="POST" action="report-concern" class="card" autocomplete="off">
        <?= csrf_field() ?><input type="hidden" name="action" value="report">
        <div class="card-body">
            <fieldset class="form-group" style="margin-bottom:18px">
                <legend style="font-size:inherit;font-weight:700;margin-bottom:8px">How do you want to report?</legend>
                <div class="rc-choice">
                    <label><input type="radio" name="identity" value="anonymous"<?= $named ? '' : ' checked' ?>><span><strong><i class="fas fa-user-secret" aria-hidden="true"></i> Anonymously</strong>Your name and account are not saved with the report, and it is not written to the activity log. You get a tracking code to check progress.</span></label>
                    <label><input type="radio" name="identity" value="named"<?= $named ? ' checked' : '' ?>><span><strong><i class="fas fa-user" aria-hidden="true"></i> With my name</strong>The safeguarding team can contact you for details. You can follow the report here and with a tracking code.</span></label>
                </div>
                <p class="cell-muted" style="margin:8px 0 0">To stay anonymous, leave out details that would identify you in the description.</p>
            </fieldset>
            <div class="rc-grid">
                <div class="form-group"><label class="required" for="rcCat">Type of concern</label><select id="rcCat" name="category" class="form-control" required><option value="">Select...</option><?php foreach (SG_CATEGORIES as $c): ?><option<?= ($old['category'] ?? '') === $c ? ' selected' : '' ?>><?= $esc($c) ?></option><?php endforeach; ?></select><?= $err('category') ?></div>
                <div class="form-group"><label class="required" for="rcRisk">How serious is it?</label><select id="rcRisk" name="risk_level" class="form-control" required>
                    <?php foreach (['Low' => 'Low: a worry, no one at risk now', 'Medium' => 'Medium: someone could be harmed', 'High' => 'High: someone is being harmed', 'Critical' => 'Critical: urgent danger'] as $r => $label): ?><option value="<?= $r ?>"<?= ($old['risk_level'] ?? 'Medium') === $r ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
                </select><?= $err('risk_level') ?></div>
                <div class="form-group"><label for="rcDate">When it happened</label><input type="date" id="rcDate" name="incident_date" class="form-control" max="<?= date('Y-m-d') ?>" value="<?= $val('incident_date') ?>"><?= $err('incident_date') ?></div>
                <div class="form-group"><label for="rcLoc">Where</label><input id="rcLoc" name="location" class="form-control" maxlength="190" value="<?= $val('location') ?>" placeholder="e.g. Gulu hub, online, field visit"></div>
                <div class="form-group"><label for="rcProj">Project / program (if any)</label><input id="rcProj" name="project_name" class="form-control" maxlength="190" value="<?= $val('project_name') ?>"></div>
                <div class="form-group rc-wide"><label class="required" for="rcDesc">What happened</label><textarea id="rcDesc" name="description" class="form-control" rows="6" maxlength="10000" required placeholder="What you saw or were told, when, and whether anyone else knows"><?= $val('description') ?></textarea><?= $err('description') ?></div>
                <div class="form-group rc-wide"><label for="rcPeople">People involved</label><textarea id="rcPeople" name="people_involved" class="form-control" rows="2" maxlength="5000" placeholder="Who was affected and who is said to be responsible, if you know"><?= $val('people_involved') ?></textarea></div>
                <div class="form-group rc-wide rc-named" id="rcContactWrap"<?= $named ? '' : ' hidden' ?>><label for="rcContact">Best way to reach you (optional)</label><input id="rcContact" name="reporter_contact" class="form-control" maxlength="190" value="<?= $val('reporter_contact') ?>" placeholder="Phone or email, if not your work email"></div>
            </div>
            <div style="margin-top:18px"><button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane" aria-hidden="true"></i> Send report</button></div>
        </div>
    </form>
    <script>
    document.querySelectorAll('input[name="identity"]').forEach(function (r) {
        r.addEventListener('change', function () {
            const named = document.querySelector('input[name="identity"]:checked').value === 'named';
            const wrap = document.getElementById('rcContactWrap');
            wrap.hidden = !named;
            if (!named) document.getElementById('rcContact').value = '';
        });
    });
    </script>

<?php elseif ($view === 'done'): ?>
    <div class="card">
        <div class="card-body">
            <h2 style="margin-top:0"><i class="fas fa-circle-check" aria-hidden="true" style="color:var(--green-fg,#15803d)"></i> Thank you. Your report was sent.</h2>
            <p>The safeguarding team has been told a new case is waiting<?= $new['anonymous'] ? '. They do not know who sent it.' : ' and may contact you.' ?></p>
            <p style="margin-bottom:6px"><strong>Your tracking code</strong> (write it down or save it somewhere private; it is shown only once):</p>
            <div class="rc-code" id="rcCode"><?= $esc($new['code']) ?></div>
            <p style="margin-top:10px"><button type="button" class="btn btn-secondary btn-sm" onclick="navigator.clipboard && navigator.clipboard.writeText(document.getElementById('rcCode').textContent.trim()).then(function(){ this.textContent = 'Copied'; }.bind(this))"><i class="fas fa-copy" aria-hidden="true"></i> Copy code</button></p>
            <p>Use it on <a href="report-concern?view=track">Check a report</a> to see the status, read messages from the safeguarding team and add more information. Anyone with the code can read those updates, so keep it private.</p>
        </div>
    </div>

<?php elseif ($view === 'track'): ?>
    <?php if ($flash !== ''): ?><div class="alert alert-success" role="status"><?= $esc($flash) ?></div><?php endif; ?>
    <?php if ($trackError !== ''): ?><div class="alert alert-danger" role="alert"><?= $esc($trackError) ?></div><?php endif; ?>

    <?php if (!$tracked): ?>
    <form method="POST" action="report-concern?view=track" class="card" autocomplete="off">
        <?= csrf_field() ?><input type="hidden" name="action" value="track">
        <div class="card-body">
            <label class="required" for="rcTrack">Tracking code</label>
            <input id="rcTrack" name="code" class="form-control" style="max-width:320px;font-family:ui-monospace,Consolas,monospace;letter-spacing:2px;text-transform:uppercase" placeholder="XXXX-XXXX-XXXX" maxlength="20" required value="<?= $esc($trackCode) ?>">
            <button type="submit" class="btn btn-primary" style="margin-top:12px"><i class="fas fa-magnifying-glass" aria-hidden="true"></i> Check</button>
        </div>
    </form>
    <?php else: $steps = ['Reported', 'Assessing', 'Action taken', 'Referred', 'Closed']; $at = array_search($tracked['status'], $steps, true); ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-folder-open" aria-hidden="true"></i> Report <?= $esc($tracked['case_ref']) ?> <span class="badge <?= $statusBadge[$tracked['status']] ?? 'badge-secondary' ?>"><?= $esc($tracked['status']) ?></span></h3></div>
        <div class="card-body">
            <p style="margin:0"><?= $esc(sg_status_explained((string)$tracked['status'])) ?></p>
            <ol class="rc-steps" aria-label="Progress"><?php foreach ($steps as $i => $s): ?><li class="<?= $at !== false && $i <= $at ? 'on' : '' ?>"<?= $s === $tracked['status'] ? ' aria-current="step"' : '' ?>><?= $s ?></li><?php endforeach; ?></ol>
            <p class="cell-muted" style="margin:10px 0 0">Sent <?= $fmt($tracked['created_at']) ?> &middot; <?= $esc($tracked['category']) ?><?= $tracked['updated_at'] ? ' &middot; last updated ' . $fmt($tracked['updated_at']) : '' ?></p>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h3><i class="fas fa-comments" aria-hidden="true"></i> Updates</h3></div>
        <div class="card-body">
            <ul class="rc-updates">
                <?php foreach (array_reverse($updates) as $u): ?>
                    <li><span class="rc-when"><?= $fmt($u['action_date']) ?> &middot; <?= $u['from_reporter'] ? 'You' : 'Safeguarding team' ?></span><p><?= $esc($u['note']) ?></p></li>
                <?php endforeach; ?>
            </ul>
            <form method="POST" action="report-concern?view=track" style="margin-top:14px" autocomplete="off">
                <?= csrf_field() ?><input type="hidden" name="action" value="add_info"><input type="hidden" name="code" value="<?= $esc($trackCode) ?>">
                <label for="rcInfo">Add information or answer the team</label>
                <textarea id="rcInfo" name="info" class="form-control" rows="3" maxlength="5000" required></textarea>
                <button type="submit" class="btn btn-primary btn-sm" style="margin-top:8px"><i class="fas fa-paper-plane" aria-hidden="true"></i> Send</button>
                <a class="btn btn-secondary btn-sm" style="margin-top:8px" href="report-concern?view=track">Close this report</a>
            </form>
        </div>
    </div>
    <?php endif; ?>

<?php else: ?>
    <div class="card">
        <div class="card-body">
        <?php if (!$mine): ?>
            <div class="empty-state"><i class="fas fa-list" aria-hidden="true"></i><p>No reports under your name. Anonymous reports are only found with their tracking code.</p></div>
        <?php else: ?>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>Reference</th><th>Type</th><th>Status</th><th>Sent</th><th>Last update</th></tr></thead>
                <tbody><?php foreach ($mine as $m): ?>
                    <tr><td><strong><?= $esc($m['case_ref']) ?></strong></td><td><?= $esc($m['category']) ?></td><td><span class="badge <?= $statusBadge[$m['status']] ?? 'badge-secondary' ?>"><?= $esc($m['status']) ?></span><div class="cell-muted"><?= $esc(sg_status_explained((string)$m['status'])) ?></div></td><td><?= $fmt($m['created_at']) ?></td><td><?= $fmt($m['updated_at']) ?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <p class="cell-muted">To read messages from the team or add information, use the tracking code you were given on <a href="report-concern?view=track">Check a report</a>.</p>
        <?php endif; ?>
        </div>
    </div>
<?php endif; ?>
</div>
<?php include 'includes/footer.php'; ?>
