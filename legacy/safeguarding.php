<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Safeguarding (see includes/safeguarding.php)
|--------------------------------------------------------------------------
| view=cases      case log with filters and counts
| view=case       one case (?id=): details, update, timeline
| view=report     report a concern or incident
| view=trainings  training and policy sign-off records, expiry, who is missing
*/

ob_start();
$page_title = 'Safeguarding';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/menu-defaults.php';
require_once __DIR__ . '/includes/area-roles.php';
require_once __DIR__ . '/includes/safeguarding.php';
require_login();
ims_apply_area_roles($conn);   // the roles named in the permissions below

if (!sg_can('view')) {
    $_SESSION['notification'] = ['message' => 'You do not have access to Safeguarding.', 'type' => 'danger'];
    header('Location: dashboard');
    exit;
}

$uid = (int)$_SESSION['user_id'];
$esc = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$go = static function (string $to, string $message = '', string $type = 'success'): never {
    if ($message !== '') {
        $_SESSION['notification'] = ['message' => $message, 'type' => $type];
    }
    header('Location: ' . $to, true, 303);
    exit;
};

if (!sg_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="alert alert-warning">Safeguarding is unavailable right now. Please ask IT to check the error log.</div>';
    include 'includes/footer.php';
    exit;
}

$canAll = sg_can('view_all');
$canManage = sg_can('manage');
$canTrainings = sg_can('trainings');
$view = in_array($_GET['view'] ?? '', ['case', 'report', 'trainings'], true) ? (string)$_GET['view'] : 'cases';
$errors = [];
$old = [];

/*
|--------------------------------------------------------------------------
| Actions
|--------------------------------------------------------------------------
*/
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!verify_csrf_token((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'report') {
            $result = sg_report($conn, $_POST, $uid, $canManage);
            if (isset($result['id'])) {
                log_action($uid, 'Report Safeguarding Case', 'sg_cases', $result['id'], $result['ref']);
                $go('safeguarding?view=case&id=' . $result['id'], "Case {$result['ref']} recorded. Only the safeguarding team and you can see it.");
            }
            $errors = $result['errors'];
            $old = $_POST;
            $view = 'report';
        } elseif ($action === 'update') {
            $id = (int)($_POST['case_id'] ?? 0);
            if (!$canManage) {
                $go('safeguarding', 'Only the safeguarding team can update cases.', 'danger');
            }
            $result = sg_update($conn, $id, $_POST, $uid);
            if (isset($result['error'])) {
                $go('safeguarding?view=case&id=' . $id, $result['error'], 'danger');
            }
            log_action($uid, 'Update Safeguarding Case', 'sg_cases', $id, (string)($_POST['status'] ?? ''));
            $go('safeguarding?view=case&id=' . $id, 'Case updated.');
        } elseif ($action === 'note') {
            // Whoever reported or holds the case can add to its timeline.
            $id = (int)($_POST['case_id'] ?? 0);
            $case = sg_case($conn, $id);
            if (!$case || !sg_can_see($case, $uid, $canAll)) {
                $go('safeguarding', 'That case is not available.', 'danger');
            }
            $note = sg_text($_POST, 'note', 5000);
            if ($note === '') {
                $go('safeguarding?view=case&id=' . $id, 'Write the note first.', 'warning');
            }
            $share = $canManage && !empty($_POST['share_note']) && $case['tracking_hash'];
            sg_add_action($conn, $id, $uid, $note, '', (bool)$share);
            $go('safeguarding?view=case&id=' . $id, $share ? 'Message sent to the reporter.' : 'Note added.');
        } elseif ($action === 'training_save') {
            if (!$canTrainings) {
                $go('safeguarding?view=trainings', 'You cannot edit training records.', 'danger');
            }
            $result = sg_save_training($conn, (int)($_POST['record_id'] ?? 0), $_POST, $uid);
            if (isset($result['error'])) {
                $go('safeguarding?view=trainings', $result['error'], 'danger');
            }
            log_action($uid, 'Save Safeguarding Training', 'sg_trainings', (int)($_POST['record_id'] ?? 0), (string)($_POST['title'] ?? ''));
            $go('safeguarding?view=trainings', $result['count'] > 1 ? $result['count'] . ' records saved.' : 'Record saved.');
        } elseif ($action === 'training_delete') {
            if (!$canTrainings) {
                $go('safeguarding?view=trainings', 'You cannot edit training records.', 'danger');
            }
            sg_query($conn, 'DELETE FROM sg_trainings WHERE record_id = ?', 'i', [(int)($_POST['record_id'] ?? 0)])->close();
            log_action($uid, 'Delete Safeguarding Training', 'sg_trainings', (int)($_POST['record_id'] ?? 0), '');
            $go('safeguarding?view=trainings', 'Record deleted.');
        } else {
            $go('safeguarding');
        }
    } catch (Throwable $e) {
        error_log('[safeguarding] ' . $e->getMessage());
        $go('safeguarding' . ($view !== 'cases' ? '?view=' . $view : ''), 'That could not be saved. Please try again.', 'danger');
    }
}

/*
|--------------------------------------------------------------------------
| Page data
|--------------------------------------------------------------------------
*/
$filters = [
    'status' => is_string($_GET['status'] ?? null) ? $_GET['status'] : 'open',
    'risk'   => is_string($_GET['risk'] ?? null) ? $_GET['risk'] : '',
    'q'      => is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '',
    'mine'   => !empty($_GET['mine']),
];
$tFilters = [
    'type'  => is_string($_GET['type'] ?? null) ? $_GET['type'] : '',
    'state' => is_string($_GET['state'] ?? null) ? $_GET['state'] : '',
    'q'     => is_string($_GET['tq'] ?? null) ? mb_substr(trim($_GET['tq']), 0, 100) : '',
];
$staff = sg_staff($conn);
$handlers = $canManage ? sg_case_handlers($conn) : [];
$case = null;
if ($view === 'case') {
    $case = sg_case($conn, (int)($_GET['id'] ?? 0));
    if (!$case || !sg_can_see($case, $uid, $canAll)) {
        $go('safeguarding', 'That case is not available.', 'danger');
    }
    $actions = sg_actions($conn, (int)$case['case_id']);
    if ($canManage && $case['assigned_to'] && !isset($handlers[(int)$case['assigned_to']])) {
        $handlers[(int)$case['assigned_to']] = (string)$case['assigned_name'];
    }
} elseif ($view === 'cases') {
    $totals = sg_case_totals($conn, $uid, $canAll);
    $cases = sg_cases($conn, $uid, $canAll, $filters);
} elseif ($view === 'trainings') {
    $trainings = sg_trainings($conn, $tFilters, $canAll || $canTrainings ? null : $uid);
    $tTotals = sg_training_totals($conn);
    $missing = $canAll || $canTrainings ? sg_staff_without($conn) : [];
}
$riskBadge = ['Low' => 'badge-secondary', 'Medium' => 'badge-info', 'High' => 'badge-warning', 'Critical' => 'badge-danger'];
$statusBadge = ['Reported' => 'badge-warning', 'Assessing' => 'badge-info', 'Action taken' => 'badge-purple', 'Referred' => 'badge-info', 'Closed' => 'badge-success'];
$fmt = static fn(?string $d): string => $d ? date('d M Y', strtotime($d)) : '-';

include 'includes/header.php';
?>
<style>
.sg-tabbar { padding: 0; }
.sg-tabbar .tab-nav { border-bottom: 0; }
.sg-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.sg-filters .form-control { width: auto; max-width: 220px; }
.sg-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 14px 18px; }
.sg-grid .form-group { margin: 0; }
.sg-wide { grid-column: 1 / -1; }
.sg-err { color: var(--red-fg, #b91c1c); font-size: 13px; font-weight: 600; margin-top: 4px; }
.sg-confidential { display: flex; gap: 10px; align-items: flex-start; }
.sg-dl { display: grid; grid-template-columns: 180px 1fr; gap: 8px 16px; margin: 0; }
.sg-dl dt { font-weight: 700; color: var(--ink-400, #6b7280); }
.sg-dl dd { margin: 0; white-space: pre-wrap; }
.sg-timeline { list-style: none; margin: 0; padding: 0; }
.sg-timeline li { padding: 10px 0; border-bottom: 1px solid var(--ink-50, #f3f4f6); }
.sg-timeline li:last-child { border-bottom: 0; }
.sg-timeline .sg-when { font-size: 12px; color: var(--ink-400, #6b7280); }
.sg-timeline p { margin: 4px 0 0; white-space: pre-wrap; }
.sg-overdue { color: var(--red-fg, #b91c1c); font-weight: 700; }
.sg-missing { columns: 3 200px; margin: 0; padding-left: 18px; }
.sg-case-head { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; }
.sg-modal-wide { max-width: 760px; }
.sg-row-actions { display: flex; gap: 6px; }
.sg-pick { border: 0; padding: 0; margin: 0 0 14px; min-width: 0; }
.sg-pick legend { font-size: inherit; font-weight: 600; margin-bottom: 6px; }
.sg-pick-tools { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 8px; }
.sg-pick-tools .form-control { flex: 1 1 200px; width: auto; }
.sg-pick-count { font-size: 13px; font-weight: 600; color: var(--ink-400, #6b7280); }
.sg-pick-list { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 2px 12px; max-height: 240px; overflow-y: auto; border: 1px solid var(--ink-100, #e5e7eb); border-radius: 8px; padding: 8px 10px; }
.sg-pick-item { display: flex; align-items: center; gap: 8px; padding: 4px 2px; font-weight: 500; text-transform: none; letter-spacing: 0; font-size: 14px; cursor: pointer; margin: 0; }
.sg-pick-item[hidden] { display: none; }
@media (max-width: 600px) { .sg-dl { grid-template-columns: 1fr; } .sg-filters .form-control { width: 100%; max-width: none; } }
</style>

<?php
// The report form's fields: on the "Report a concern" tab and in the modal on the other views.
$val = static fn(string $k): string => $esc($old[$k] ?? '');
$err = static fn(string $k): string => isset($errors[$k]) ? '<div class="sg-err" id="e_' . $k . '">' . $esc($errors[$k]) . '</div>' : '';
ob_start(); ?>
            <div class="sg-grid">
                <div class="form-group"><label class="required" for="sgCat">Type of concern</label><select id="sgCat" name="category" class="form-control" required><option value="">Select...</option><?php foreach (SG_CATEGORIES as $c): ?><option<?= ($old['category'] ?? '') === $c ? ' selected' : '' ?>><?= $esc($c) ?></option><?php endforeach; ?></select><?= $err('category') ?></div>
                <div class="form-group"><label class="required" for="sgRiskNew">Risk level</label><select id="sgRiskNew" name="risk_level" class="form-control" required><?php foreach (SG_RISKS as $r): ?><option<?= ($old['risk_level'] ?? 'Medium') === $r ? ' selected' : '' ?>><?= $r ?></option><?php endforeach; ?></select><?= $err('risk_level') ?></div>
                <div class="form-group"><label for="sgDate">When it happened</label><input type="date" id="sgDate" name="incident_date" class="form-control" max="<?= date('Y-m-d') ?>" value="<?= $val('incident_date') ?>"><?= $err('incident_date') ?></div>
                <div class="form-group"><label for="sgLoc">Where</label><input id="sgLoc" name="location" class="form-control" maxlength="190" value="<?= $val('location') ?>" placeholder="e.g. Gulu hub, online"></div>
                <div class="form-group"><label for="sgProj">Project / program</label><input id="sgProj" name="project_name" class="form-control" maxlength="190" value="<?= $val('project_name') ?>"></div>
                <div class="form-group"><label for="sgFrom">Received from (if someone else told you)</label><input id="sgFrom" name="reported_by_name" class="form-control" maxlength="190" value="<?= $val('reported_by_name') ?>" placeholder="Name or 'anonymous'"></div>
                <div class="form-group sg-wide"><label class="required" for="sgDesc">What happened</label><textarea id="sgDesc" name="description" class="form-control" rows="5" maxlength="10000" required placeholder="The facts as you know them: what, when, who was told"><?= $val('description') ?></textarea><?= $err('description') ?></div>
                <div class="form-group sg-wide"><label for="sgPeople">People involved</label><textarea id="sgPeople" name="people_involved" class="form-control" rows="2" maxlength="5000" placeholder="Who was affected and who is said to be responsible (only what is needed)"><?= $val('people_involved') ?></textarea></div>
                <?php if ($canManage): ?>
                    <div class="form-group"><label for="sgAssign">Held by</label><select id="sgAssign" name="assigned_to" class="form-control"><option value="0">Not assigned yet</option><?php foreach ($handlers as $id => $name): ?><option value="<?= (int)$id ?>"<?= (int)($old['assigned_to'] ?? 0) === $id ? ' selected' : '' ?>><?= $esc($name) ?></option><?php endforeach; ?></select><?= $err('assigned_to') ?></div>
                    <div class="form-group"><label for="sgNext">Next follow-up</label><input type="date" id="sgNext" name="next_followup" class="form-control" value="<?= $val('next_followup') ?>"></div>
                <?php endif; ?>
            </div>
<?php $reportFields = ob_get_clean(); ?>

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-shield-heart" aria-hidden="true"></i> Safeguarding</h1>
            <p>Concerns and incidents, what was done about them, and who has completed safeguarding training.</p>
        </div>
        <div class="hero-actions">
            <?php if ($view === 'report'): ?><a class="btn btn-primary" href="safeguarding?view=report"><i class="fas fa-plus" aria-hidden="true"></i> Report a concern</a>
            <?php else: ?><button type="button" class="btn btn-primary" onclick="openModal('sgReportModal')"><i class="fas fa-plus" aria-hidden="true"></i> Report a concern</button><?php endif; ?>
            <?php if ($view === 'trainings' && $canTrainings): ?><button type="button" class="btn btn-primary" onclick="sgTrainingOpen()"><i class="fas fa-graduation-cap" aria-hidden="true"></i> Add training or sign-off</button><?php endif; ?>
        </div>
    </div>

    <div class="card sg-tabbar">
        <nav class="tab-nav" aria-label="Safeguarding views">
            <?php foreach (['cases' => ['fa-folder-open', 'Cases'], 'report' => ['fa-plus', 'Report a concern'], 'trainings' => ['fa-graduation-cap', 'Trainings & sign-offs']] as $key => [$icon, $label]):
                $active = $view === $key || ($key === 'cases' && $view === 'case'); ?>
                <a class="tab-btn<?= $active ? ' active' : '' ?>" href="safeguarding<?= $key === 'cases' ? '' : '?view=' . $key ?>"<?= $active ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $label ?><?php if ($key === 'cases' && $view === 'cases' && !empty($totals['open_cases'])): ?> <span class="badge"><?= (int)$totals['open_cases'] ?></span><?php endif; ?></a>
            <?php endforeach; ?>
        </nav>
    </div>

<?php if ($view === 'cases'): ?>
    <div class="stats-grid">
        <?php foreach ([['Open cases', $totals['open_cases'] ?? 0, 'fa-folder-open', 'bg-primary', 'open'], ['High or critical risk', $totals['high_risk'] ?? 0, 'fa-triangle-exclamation', 'bg-red', 'high'],
            ['Follow-up overdue', $totals['overdue'] ?? 0, 'fa-clock', 'bg-amber', 'overdue'], ['Closed this year', $totals['closed_year'] ?? 0, 'fa-circle-check', 'bg-green', 'Closed']] as [$label, $count, $icon, $bg, $status]): ?>
            <a class="stat-card" href="safeguarding?status=<?= urlencode($status) ?>" data-stat-filter="none">
                <div class="stat-icon <?= $bg ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i></div>
                <div class="stat-info"><span class="stat-label"><?= $label ?></span><span class="stat-value"><?= number_format((int)$count) ?></span></div>
            </a>
        <?php endforeach; ?>
    </div>

    <div class="card">
        <div class="card-body">
            <form method="GET" action="safeguarding" class="sg-filters">
                <input type="search" name="q" class="form-control" placeholder="Search reference, type, place or project" aria-label="Search cases" value="<?= $esc($filters['q']) ?>">
                <select name="status" class="form-control" aria-label="Status">
                    <?php foreach (['open' => 'Open cases', 'high' => 'Open, high or critical risk', 'overdue' => 'Follow-up overdue', 'all' => 'All cases'] + array_combine(SG_STATUSES, SG_STATUSES) as $value => $label): ?>
                        <option value="<?= $esc($value) ?>"<?= $filters['status'] === $value ? ' selected' : '' ?>><?= $esc($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="risk" class="form-control" aria-label="Risk level"><option value="">Any risk</option><?php foreach (SG_RISKS as $r): ?><option<?= $filters['risk'] === $r ? ' selected' : '' ?>><?= $r ?></option><?php endforeach; ?></select>
                <?php if ($canManage): ?><label class="sg-check"><input type="checkbox" name="mine" value="1"<?= $filters['mine'] ? ' checked' : '' ?>> Only cases I hold</label><?php endif; ?>
                <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                <a class="btn btn-secondary btn-sm" href="safeguarding">Clear</a>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
        <?php if (!$cases): ?>
            <div class="empty-state"><i class="fas fa-shield-heart" aria-hidden="true"></i><p>No cases match. <?= $canAll ? '' : 'You only see cases you reported or hold.' ?></p></div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Reference</th><th>Type</th><th>Risk</th><th>Status</th><th>Held by</th><th>Next follow-up</th><th>Reported</th></tr></thead>
                    <tbody>
                    <?php foreach ($cases as $c): $late = $c['status'] !== 'Closed' && $c['next_followup'] && $c['next_followup'] < date('Y-m-d'); ?>
                        <tr>
                            <td><a href="safeguarding?view=case&amp;id=<?= (int)$c['case_id'] ?>"><strong><?= $esc($c['case_ref'] ?: sg_ref((int)$c['case_id'], (string)$c['created_at'])) ?></strong></a><?php if ($c['project_name']): ?><div class="cell-muted"><?= $esc($c['project_name']) ?></div><?php endif; ?></td>
                            <td><?= $esc($c['category']) ?></td>
                            <td><span class="badge <?= $riskBadge[$c['risk_level']] ?? 'badge-secondary' ?>"><?= $esc($c['risk_level']) ?></span></td>
                            <td><span class="badge <?= $statusBadge[$c['status']] ?? 'badge-secondary' ?>"><?= $esc($c['status']) ?></span></td>
                            <td><?= $esc($c['assigned_name'] ?: 'Not assigned') ?></td>
                            <td class="<?= $late ? 'sg-overdue' : '' ?>"><?= $fmt($c['next_followup']) ?><?= $late ? ' (overdue)' : '' ?></td>
                            <td><?= $fmt($c['created_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        </div>
    </div>

<?php elseif ($view === 'case'): $ref = $case['case_ref'] ?: sg_ref((int)$case['case_id'], (string)$case['created_at']); ?>
    <div class="sg-case">
        <div class="page-stack">
            <div class="card">
                <div class="card-header sg-case-head"><h3><i class="fas fa-folder-open" aria-hidden="true"></i> <?= $esc($ref) ?> <span class="badge <?= $riskBadge[$case['risk_level']] ?? '' ?>"><?= $esc($case['risk_level']) ?> risk</span> <span class="badge <?= $statusBadge[$case['status']] ?? '' ?>"><?= $esc($case['status']) ?></span></h3><?php if ($canManage): ?><button type="button" class="btn btn-primary btn-sm" onclick="openModal('sgUpdateModal')"><i class="fas fa-pen" aria-hidden="true"></i> Update case</button><?php endif; ?></div>
                <div class="card-body">
                    <dl class="sg-dl">
                        <dt>Type</dt><dd><?= $esc($case['category']) ?></dd>
                        <dt>What happened</dt><dd><?= $esc($case['description']) ?></dd>
                        <dt>People involved</dt><dd><?= $esc($case['people_involved'] ?: '-') ?></dd>
                        <dt>When it happened</dt><dd><?= $fmt($case['incident_date']) ?></dd>
                        <dt>Where</dt><dd><?= $esc($case['location'] ?: '-') ?></dd>
                        <dt>Project / program</dt><dd><?= $esc($case['project_name'] ?: '-') ?></dd>
                        <dt>Reported by</dt><dd><?= $esc(trim(($case['is_anonymous'] ? 'Anonymous' : ($case['reporter_name'] ?: 'Unknown')) . ($case['reported_by_name'] ? ', received from ' . $case['reported_by_name'] : ''))) ?> on <?= $fmt($case['created_at']) ?><?= $case['tracking_hash'] ? ' (follows the case with a tracking code)' : '' ?></dd>
                        <?php if ($case['reporter_contact']): ?><dt>Reporter's contact</dt><dd><?= $esc($case['reporter_contact']) ?></dd><?php endif; ?>
                        <dt>Held by</dt><dd><?= $esc($case['assigned_name'] ?: 'Not assigned yet') ?></dd>
                        <dt>Referred to</dt><dd><?= $esc($case['referred_to'] ?: '-') ?></dd>
                        <dt>Next follow-up</dt><dd><?= $fmt($case['next_followup']) ?></dd>
                        <?php if ($case['status'] === 'Closed'): ?><dt>Outcome</dt><dd><?= $esc($case['outcome'] ?: '-') ?></dd><dt>Closed</dt><dd><?= $fmt($case['closed_at']) ?></dd><?php endif; ?>
                    </dl>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h3><i class="fas fa-timeline" aria-hidden="true"></i> Timeline</h3></div>
                <div class="card-body">
                    <form method="POST" action="safeguarding" style="margin-bottom:14px">
                        <?= csrf_field() ?><input type="hidden" name="action" value="note"><input type="hidden" name="case_id" value="<?= (int)$case['case_id'] ?>">
                        <label for="sgNote">Add a note</label>
                        <textarea id="sgNote" name="note" class="form-control" rows="2" maxlength="5000" placeholder="e.g. Spoke with the survivor; agreed next steps" required></textarea>
                        <?php if ($canManage && $case['tracking_hash']): ?><label class="sg-check" style="display:block;margin-top:6px"><input type="checkbox" name="share_note" value="1"> Send this to the reporter (they see it when they check their tracking code)</label><?php endif; ?>
                        <button type="submit" class="btn btn-secondary btn-sm" style="margin-top:8px">Add note</button>
                    </form>
                    <ul class="sg-timeline">
                        <?php foreach ($actions as $a): ?>
                            <li><span class="sg-when"><?= $fmt($a['action_date']) ?> &middot; <?= $esc(!empty($a['from_reporter']) ? ($case['is_anonymous'] ? 'Anonymous reporter' : 'Reporter') : ($a['full_name'] ?: ($case['is_anonymous'] && !$a['user_id'] ? 'Anonymous reporter' : 'System'))) ?><?php if (!empty($a['shared_with_reporter']) && empty($a['from_reporter'])): ?> &middot; <span class="badge badge-info">Shared with reporter</span><?php endif; ?></span><p><?= $esc($a['note']) ?></p></li>
                        <?php endforeach; ?>
                        <?php if (!$actions): ?><li class="text-muted">Nothing recorded yet.</li><?php endif; ?>
                    </ul>
                </div>
            </div>
        </div>

    </div>

    <?php if ($canManage): ?>
    <div id="sgUpdateModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="sgUpdateTitle" aria-hidden="true">
        <div class="modal-content">
            <div class="modal-header"><h3 id="sgUpdateTitle"><i class="fas fa-pen" aria-hidden="true"></i> Update <?= $esc($ref) ?></h3><button type="button" class="close" aria-label="Close" onclick="closeModal('sgUpdateModal')">&times;</button></div>
                <form method="POST" action="safeguarding">
                    <div class="modal-body page-stack">
                    <?= csrf_field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="case_id" value="<?= (int)$case['case_id'] ?>">
                    <div class="form-group"><label for="sgStatus">Status</label><select id="sgStatus" name="status" class="form-control"><?php foreach (SG_STATUSES as $s): ?><option<?= $case['status'] === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label for="sgRisk">Risk level</label><select id="sgRisk" name="risk_level" class="form-control"><?php foreach (SG_RISKS as $r): ?><option<?= $case['risk_level'] === $r ? ' selected' : '' ?>><?= $r ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label for="sgAssigned">Held by</label><select id="sgAssigned" name="assigned_to" class="form-control"><option value="0">Not assigned</option><?php foreach ($handlers as $id => $name): ?><option value="<?= (int)$id ?>"<?= (int)$case['assigned_to'] === $id ? ' selected' : '' ?>><?= $esc($name) ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label for="sgFollow">Next follow-up</label><input type="date" id="sgFollow" name="next_followup" class="form-control" value="<?= $esc($case['next_followup']) ?>"></div>
                    <div class="form-group"><label for="sgReferred">Referred to</label><input id="sgReferred" name="referred_to" class="form-control" maxlength="190" value="<?= $esc($case['referred_to']) ?>" placeholder="e.g. Police, probation officer, health centre"></div>
                    <div class="form-group"><label for="sgOutcome">Outcome (needed to close)</label><textarea id="sgOutcome" name="outcome" class="form-control" rows="3" maxlength="5000"><?= $esc($case['outcome']) ?></textarea></div>
                    <div class="form-group"><label for="sgUpdNote">Note for the timeline</label><textarea id="sgUpdNote" name="note" class="form-control" rows="2" maxlength="5000" placeholder="What was done"></textarea>
                        <?php if ($case['tracking_hash']): ?><label class="sg-check" style="display:block;margin-top:6px"><input type="checkbox" name="share_note" value="1"> Send this note to the reporter</label><span class="cell-muted">A status change is always shown to the reporter, without names or details.</span><?php endif; ?></div>
                    <div class="form-group"><label for="sgActDate">Date of this action</label><input type="date" id="sgActDate" name="action_date" class="form-control" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>"></div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('sgUpdateModal')">Cancel</button> <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button></div>
                </form>
        </div>
    </div>
    <?php endif; ?>

<?php elseif ($view === 'report'): ?>
    <?php if ($errors): ?><div class="alert alert-danger" role="alert">Not saved yet. Please correct the entries marked below.</div><?php endif; ?>
    <div class="alert alert-info sg-confidential"><i class="fas fa-lock" aria-hidden="true"></i><span>Reports are confidential: only the safeguarding team and you can open this case. If someone is in immediate danger, call the police or emergency services first.</span></div>
    <form method="POST" action="safeguarding?view=report" class="card">
        <?= csrf_field() ?><input type="hidden" name="action" value="report">
        <div class="card-body">
<?= $reportFields ?>
            <div style="margin-top:18px"><button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane" aria-hidden="true"></i> Submit report</button></div>
        </div>
    </form>

<?php else: ?>
    <?php if ($canAll || $canTrainings): ?>
    <div class="stats-grid">
        <?php foreach ([['Staff with records', $tTotals['people'] ?? 0, 'fa-users', 'bg-primary', ''], ['Expired', $tTotals['expired'] ?? 0, 'fa-circle-xmark', 'bg-red', 'expired'],
            ['Expiring in 30 days', $tTotals['expiring'] ?? 0, 'fa-hourglass-half', 'bg-amber', 'expiring'], ['No safeguarding training', count($missing), 'fa-user-xmark', 'bg-blue', '']] as [$label, $count, $icon, $bg, $state]): ?>
            <a class="stat-card" href="safeguarding?view=trainings<?= $state !== '' ? '&amp;state=' . $state : '' ?><?= $label === 'No safeguarding training' ? '#sgMissing' : '' ?>" data-stat-filter="none">
                <div class="stat-icon <?= $bg ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i></div>
                <div class="stat-info"><span class="stat-label"><?= $label ?></span><span class="stat-value"><?= number_format((int)$count) ?></span></div>
            </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>


    <div class="card">
        <div class="card-body">
            <form method="GET" action="safeguarding" class="sg-filters">
                <input type="hidden" name="view" value="trainings">
                <input type="search" name="tq" class="form-control" placeholder="Search name, training or provider" aria-label="Search records" value="<?= $esc($tFilters['q']) ?>">
                <select name="type" class="form-control" aria-label="Type"><option value="">Trainings and sign-offs</option><?php foreach (SG_TRAINING_TYPES as $t): ?><option<?= $tFilters['type'] === $t ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select>
                <select name="state" class="form-control" aria-label="Expiry"><option value="">Any expiry</option><option value="expired"<?= $tFilters['state'] === 'expired' ? ' selected' : '' ?>>Expired</option><option value="expiring"<?= $tFilters['state'] === 'expiring' ? ' selected' : '' ?>>Expiring in 30 days</option></select>
                <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                <a class="btn btn-secondary btn-sm" href="safeguarding?view=trainings">Clear</a>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
        <?php if (!$trainings): ?>
            <div class="empty-state"><i class="fas fa-graduation-cap" aria-hidden="true"></i><p>No records match.</p></div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Staff</th><th>Training / policy</th><th>Type</th><th>Completed</th><th>Expires</th><?php if ($canTrainings): ?><th>Actions</th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php foreach ($trainings as $t): ?>
                        <tr>
                            <td><?= $esc($t['full_name'] ?: 'User #' . (int)$t['user_id']) ?></td>
                            <td><strong><?= $esc($t['title']) ?></strong><?php if ($t['provider'] || $t['notes']): ?><div class="cell-muted"><?= $esc(implode(' - ', array_filter([$t['provider'], $t['notes']]))) ?></div><?php endif; ?></td>
                            <td><?= $esc($t['item_type']) ?></td>
                            <td><?= $fmt($t['completed_on']) ?></td>
                            <td><?= $fmt($t['expires_on']) ?><?php if ($t['state'] === 'expired'): ?> <span class="badge badge-danger">Expired</span><?php elseif ($t['state'] === 'expiring'): ?> <span class="badge badge-warning">Expiring soon</span><?php endif; ?></td>
                            <?php if ($canTrainings): ?>
                            <td><div class="sg-row-actions">
                                <button type="button" class="btn btn-info btn-sm" data-training="<?= $esc(json_encode(array_intersect_key($t, array_flip(['record_id', 'user_id', 'item_type', 'title', 'provider', 'completed_on', 'expires_on', 'notes'])))) ?>" aria-label="Edit <?= $esc($t['title']) ?> for <?= $esc($t['full_name']) ?>"><i class="fas fa-pen" aria-hidden="true"></i></button>
                                <button type="button" class="btn btn-danger btn-sm" data-delete-id="<?= (int)$t['record_id'] ?>" data-delete-label="<?= $esc($t['title'] . ' for ' . ($t['full_name'] ?: 'User #' . (int)$t['user_id'])) ?>" aria-label="Delete <?= $esc($t['title']) ?> for <?= $esc($t['full_name']) ?>"><i class="fas fa-trash" aria-hidden="true"></i></button>
                            </div></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        </div>
    </div>

    <?php if ($missing): ?>
    <div class="card" id="sgMissing">
        <div class="card-header"><h3><i class="fas fa-user-xmark" aria-hidden="true"></i> Staff without current safeguarding training (<?= count($missing) ?>)</h3></div>
        <div class="card-body"><ul class="sg-missing"><?php foreach ($missing as $name): ?><li><?= $esc($name) ?></li><?php endforeach; ?></ul></div>
    </div>
    <?php endif; ?>
<?php endif; ?>
</div>

<?php if ($view !== 'report'): ?>
<div id="sgReportModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="sgReportTitle" aria-hidden="true">
    <div class="modal-content sg-modal-wide">
        <div class="modal-header"><h3 id="sgReportTitle"><i class="fas fa-shield-heart" aria-hidden="true"></i> Report a concern</h3><button type="button" class="close" aria-label="Close" onclick="closeModal('sgReportModal')">&times;</button></div>
        <form method="POST" action="safeguarding?view=report">
            <?= csrf_field() ?><input type="hidden" name="action" value="report">
            <div class="modal-body">
                <div class="alert alert-info sg-confidential"><i class="fas fa-lock" aria-hidden="true"></i><span>Only the safeguarding team and you can open this case. If someone is in immediate danger, call the police or emergency services first. To report without your name, use <a href="report-concern">Report a Concern</a>.</span></div>
<?= $reportFields ?>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('sgReportModal')">Cancel</button> <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane" aria-hidden="true"></i> Submit report</button></div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($view === 'trainings' && $canTrainings): ?>
<div id="sgTrainingModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="sgTrainingTitle" aria-hidden="true">
    <div class="modal-content sg-modal-wide">
        <div class="modal-header"><h3 id="sgTrainingTitle"><i class="fas fa-graduation-cap" aria-hidden="true"></i> <span>Add training or policy sign-off</span></h3><button type="button" class="close" aria-label="Close" onclick="closeModal('sgTrainingModal')">&times;</button></div>
        <form method="POST" action="safeguarding?view=trainings" id="sgTrainingForm">
            <?= csrf_field() ?><input type="hidden" name="action" value="training_save"><input type="hidden" name="record_id" value="0">
            <div class="modal-body">
                <fieldset class="form-group sg-pick" id="sgPickMany">
                    <legend class="required">Staff</legend>
                    <div class="sg-pick-tools">
                        <input type="search" class="form-control" id="sgPickFind" placeholder="Find a name" aria-label="Find a staff member" autocomplete="off">
                        <button type="button" class="btn btn-secondary btn-sm" data-pick="all">Select all shown</button>
                        <button type="button" class="btn btn-secondary btn-sm" data-pick="none">Clear</button>
                        <span class="sg-pick-count" id="sgPickCount" aria-live="polite">None selected</span>
                    </div>
                    <div class="sg-pick-list">
                        <?php foreach ($staff as $id => $name): ?><label class="sg-pick-item"><input type="checkbox" name="user_ids[]" value="<?= (int)$id ?>"> <span><?= $esc($name) ?></span></label><?php endforeach; ?>
                    </div>
                    <div class="sg-err" id="sgPickErr" hidden>Tick at least one staff member.</div>
                </fieldset>
                <div class="form-group" id="sgPickOne" hidden><label class="required" for="sgUserOne">Staff member</label><select id="sgUserOne" name="user_id" class="form-control" disabled><?php foreach ($staff as $id => $name): ?><option value="<?= (int)$id ?>"><?= $esc($name) ?></option><?php endforeach; ?></select></div>
                <div class="sg-grid">
                    <div class="form-group"><label class="required" for="sgType">Type</label><select id="sgType" name="item_type" class="form-control"><?php foreach (SG_TRAINING_TYPES as $t): ?><option><?= $t ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label class="required" for="sgTitle">Name</label><input id="sgTitle" name="title" class="form-control" maxlength="190" required list="sgTitles" placeholder="e.g. Safeguarding basics"></div>
                    <div class="form-group"><label for="sgProv">Provider</label><input id="sgProv" name="provider" class="form-control" maxlength="190" placeholder="e.g. In-house, Keeping Children Safe"></div>
                    <div class="form-group"><label class="required" for="sgDone">Completed / signed on</label><input type="date" id="sgDone" name="completed_on" class="form-control" max="<?= date('Y-m-d') ?>" required></div>
                    <div class="form-group"><label for="sgExp">Expires on</label><input type="date" id="sgExp" name="expires_on" class="form-control"></div>
                    <div class="form-group sg-wide"><label for="sgNotes">Notes</label><input id="sgNotes" name="notes" class="form-control" maxlength="2000" placeholder="e.g. certificate on file"></div>
                </div>
                <datalist id="sgTitles"><option value="Safeguarding basics"><option value="Child protection"><option value="PSEAH (prevention of sexual exploitation, abuse and harassment)"><option value="Code of conduct"><option value="Safeguarding policy"><option value="Data protection policy"><option value="Anti-fraud and corruption policy"></datalist>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('sgTrainingModal')">Cancel</button> <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button></div>
        </form>
    </div>
</div>

<div id="sgDeleteModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="sgDeleteTitle" aria-hidden="true">
    <div class="modal-content" style="max-width:460px">
        <div class="modal-header"><h3 id="sgDeleteTitle"><i class="fas fa-trash" aria-hidden="true"></i> Delete record</h3><button type="button" class="close" aria-label="Close" onclick="closeModal('sgDeleteModal')">&times;</button></div>
        <form method="POST" action="safeguarding?view=trainings">
            <?= csrf_field() ?><input type="hidden" name="action" value="training_delete"><input type="hidden" name="record_id" value="0">
            <div class="modal-body"><p style="margin:0">Delete <strong data-delete-label></strong>? This cannot be undone.</p></div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('sgDeleteModal')">Cancel</button> <button type="submit" class="btn btn-danger"><i class="fas fa-trash" aria-hidden="true"></i> Delete</button></div>
        </form>
    </div>
</div>

<script>
(function () {
    var form = document.getElementById('sgTrainingForm');
    var many = document.getElementById('sgPickMany');
    var one = document.getElementById('sgPickOne');
    var boxes = many.querySelectorAll('input[type="checkbox"]');
    var count = document.getElementById('sgPickCount');
    var find = document.getElementById('sgPickFind');
    var editing = false;

    function update() {
        var n = many.querySelectorAll('input[type="checkbox"]:checked').length;
        count.textContent = n ? n + ' selected' : 'None selected';
        if (n) { document.getElementById('sgPickErr').hidden = true; }
    }
    many.addEventListener('change', update);
    find.addEventListener('input', function () {
        var q = find.value.trim().toLowerCase();
        boxes.forEach(function (b) { b.closest('label').hidden = q !== '' && b.closest('label').textContent.toLowerCase().indexOf(q) === -1; });
    });
    many.querySelectorAll('[data-pick]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var all = btn.getAttribute('data-pick') === 'all';
            boxes.forEach(function (b) { if (!all) { b.checked = false; } else if (!b.closest('label').hidden) { b.checked = true; } });
            update();
        });
    });
    form.addEventListener('submit', function (e) {
        if (!editing && !many.querySelector('input[type="checkbox"]:checked')) {
            e.preventDefault();
            document.getElementById('sgPickErr').hidden = false;
            find.focus();
        }
    });

    // Add (no record) or edit one record: one staff member then, chosen from a list.
    window.sgTrainingOpen = function (rec) {
        editing = !!rec;
        rec = rec || {};
        form.reset();
        form.elements.record_id.value = rec.record_id || 0;
        many.hidden = editing;
        boxes.forEach(function (b) { b.disabled = editing; b.closest('label').hidden = false; });
        one.hidden = !editing;
        one.querySelector('select').disabled = !editing;
        ['user_id', 'item_type', 'title', 'provider', 'completed_on', 'expires_on', 'notes'].forEach(function (k) {
            if (rec[k] !== undefined && form.elements[k]) { form.elements[k].value = rec[k] === null ? '' : rec[k]; }
        });
        document.querySelector('#sgTrainingTitle span').textContent = editing ? 'Edit record' : 'Add training or policy sign-off';
        document.getElementById('sgPickErr').hidden = true;
        update();
        openModal('sgTrainingModal');
    };
    document.querySelectorAll('[data-training]').forEach(function (btn) {
        btn.addEventListener('click', function () { window.sgTrainingOpen(JSON.parse(btn.getAttribute('data-training'))); });
    });
    document.querySelectorAll('[data-delete-id]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var modal = document.getElementById('sgDeleteModal');
            modal.querySelector('input[name="record_id"]').value = btn.getAttribute('data-delete-id');
            modal.querySelector('[data-delete-label]').textContent = btn.getAttribute('data-delete-label');
            openModal('sgDeleteModal');
        });
    });
})();
</script>
<?php endif; ?>
<?php if ($view !== 'report' && $errors): ?><script>document.addEventListener('DOMContentLoaded', function () { openModal('sgReportModal'); });</script><?php endif; ?>
<?php include 'includes/footer.php'; ?>
