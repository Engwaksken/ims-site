<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Weekly plans and reports (see includes/performance.php)
|--------------------------------------------------------------------------
| view=week    my plan or report for one week (?week=Monday)
| view=mine    my earlier weeks
| view=read    one week, for its author and the supervisor (?id=)
| view=team    reports waiting for me and who has reported (supervisors, HR)
*/

$page_title = 'Weekly Plans';
ob_start();
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/performance.php';
check_role(array_merge(IMS_STAFF_ROLES, [BOARD_CHAIR_ROLE]));

$uid = (int)$_SESSION['user_id'];
$e = 'hr_h';

if (!pm_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="card"><div class="card-body"><div class="alert alert-warning">Weekly plans are unavailable right now. Please try again later.</div></div></div>';
    include 'includes/footer.php';
    exit;
}

// The browser posts more than PHP accepts: $_POST arrives empty.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $week = pm_clean_date($_POST['week'] ?? '') ?: pm_monday();
    $id = (int)($_POST['week_id'] ?? 0);
    $back = 'weekly-plans?view=week&week=' . $week;
    switch ((string)($_POST['action'] ?? '')) {
        case 'save':
            $mode = ($_POST['mode'] ?? '') === 'report' ? 'report' : 'plan';
            $send = ($_POST['submit_mode'] ?? '') === 'send';
            $result = pm_save_week($conn, $_POST, $uid, $mode, $send);
            if ($result['ok'] && $send) {
                $back = 'weekly-plans?view=read&id=' . (int)$result['id'];
            }
            break;
        case 'remove_file':
            $result = pm_remove_evidence($conn, (int)($_POST['evidence_id'] ?? 0), $uid);
            break;
        case 'review':
            $result = pm_review_week($conn, $id, (string)($_POST['decision'] ?? ''), (string)($_POST['comment'] ?? ''), $uid);
            $back = 'weekly-plans?view=read&id=' . $id;
            break;
        case 'reopen':
            $result = pm_reopen_week($conn, $id, (string)($_POST['comment'] ?? ''), $uid);
            $back = 'weekly-plans?view=read&id=' . $id;
            break;
        case 'comment':
            $result = pm_comment_week($conn, $id, (string)($_POST['comment'] ?? ''), $uid);
            $back = 'weekly-plans?view=read&id=' . $id;
            break;
        default:
            $result = hr_result(false, 'Unknown action.');
    }
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];
    header('Location: ' . $back, true, 303);
    exit;
}

$waiting = pm_weeks_waiting($conn, $uid);
$team = mr_reports_of($conn, $uid);
$hasTeam = $team || $waiting || pm_can_manage() || kpi_is_board_chair();
$requested = (string)($_GET['view'] ?? '');
$view = in_array($requested, ['week', 'mine', 'read'], true) || ($requested === 'team' && $hasTeam) ? $requested : (kpi_is_board_chair() ? 'team' : 'week');

if ($view === 'read') {
    $w = pm_week($conn, (int)($_GET['id'] ?? 0));
    if (!$w || !pm_can_read_week($conn, $w, $uid)) {
        $_SESSION['notification'] = ['message' => 'That week was not found or is not shared with you.', 'type' => 'danger'];
        header('Location: weekly-plans', true, 303);
        exit;
    }
    $tasks = pm_week_tasks($conn, (int)$w['week_id']);
    $files = pm_evidence($conn, (int)$w['week_id']);
} elseif ($view === 'week') {
    $monday = pm_monday(pm_clean_date($_GET['week'] ?? '') ?: 'today');
    if (!pm_valid_week($monday)) {
        $monday = pm_monday();
    }
    $w = pm_week_of($conn, $uid, $monday);
    if ($w && in_array($w['status'], ['Submitted', 'Approved'], true)) {
        header('Location: weekly-plans?view=read&id=' . (int)$w['week_id']);
        exit;
    }
    $status = $w['status'] ?? 'Draft';
    // A week that is over is written straight as a report.
    $over = date('Y-m-d') > date('Y-m-d', (int)strtotime($monday . ' +4 days'));
    $mode = $status !== 'Draft' || $over ? 'report' : 'plan';
    $kpis = pm_open_kpis($conn, $uid, pm_week_year($monday));
    $month = (int)date('n', (int)strtotime($monday . ' +4 days'));
    $tasks = $w ? array_values(pm_week_tasks($conn, (int)$w['week_id'])) : [];
    $files = $w ? pm_evidence($conn, (int)$w['week_id']) : [];
    $loose = pm_loose_tasks($conn, $uid, $monday);
    $old = $_SESSION['pm_week_old'] ?? null;
    unset($_SESSION['pm_week_old']);
    if ($old && $old['week'] === $monday) {
        // What was typed before the mistake; locked plan rows keep their own text.
        $byId = array_column($tasks, null, 'task_id');
        $tasks = array_map(function ($a) use ($byId) {
            $typed = array_intersect_key($a, array_flip(['title', 'kpi_id', 'planned_hours', 'expected_deliverable', 'actual_hours', 'result_value', 'result_note', 'evidence_link', 'status'])) + ['task_id' => (int)($a['task_id'] ?? 0), 'start_date' => $a['start'] ?? null, 'task_date' => $a['day'] ?? null];
            return array_filter($typed, fn($v) => $v !== null) + ($byId[(int)($a['task_id'] ?? 0)] ?? []);
        }, array_values(array_filter((array)($old['post']['activity'] ?? []), 'is_array')));
        $w = array_merge($w ?? [], array_intersect_key($old['post'], array_flip(['challenges', 'solutions', 'support_needed'])));
    }
    if (!$tasks) {
        $tasks = [[]];
    }
    $supervisors = array_column(hr_users_by_ids($conn, pm_reviewers_of($conn, $uid)), 'full_name');
} elseif ($view === 'mine') {
    $mine = hr_rows($conn, "SELECT w.*, r.full_name AS reviewer_name, (SELECT COUNT(*) FROM employee_tasks t WHERE t.pm_week_id = w.week_id AND t.status <> 'Cancelled') AS activities,
        (SELECT SUM(t.actual_hours) FROM employee_tasks t WHERE t.pm_week_id = w.week_id AND t.status <> 'Cancelled') AS hours
        FROM pm_weeks w LEFT JOIN users r ON r.user_id = w.reviewed_by WHERE w.user_id = ? ORDER BY w.week_start DESC", 'i', [$uid]);
} else {
    $teamWeek = pm_monday(pm_clean_date($_GET['week'] ?? '') ?: 'today');
    $people = pm_can_manage() && ($_GET['scope'] ?? '') === 'all'
        ? pm_weekly_staff($conn)
        : array_values(array_filter(pm_staff($conn), fn($p) => in_array((int)$p['user_id'], $team, true)));
    $weeks = array_column(hr_rows($conn, 'SELECT * FROM pm_weeks WHERE week_start = ?', 's', [$teamWeek]), null, 'user_id');
}

include 'includes/header.php';

/** One activity in the form. $n is its number, or __N__ in the template. */
function wp_activity(array $t, string $n, string $mode, bool $planLocked, array $kpis, string $monday): void
{
    $e = 'hr_h';
    $locked = $planLocked && !empty($t['task_id']) && empty($t['unplanned']);
    $name = "activity[$n]";
    $i = 'a' . $n;
    ?>
    <div class="pm-act" data-activity>
        <input type="hidden" name="<?= $name ?>[task_id]" value="<?= (int)($t['task_id'] ?? 0) ?>">
        <div class="pm-act-head">
            <strong><?= $locked ? $e($t['title']) : ($planLocked ? 'Unplanned activity' : 'Activity') ?></strong>
            <?php if (!$locked): ?><button type="button" class="btn btn-sm" data-act-remove><i class="fas fa-xmark" aria-hidden="true"></i> Take off</button><?php endif; ?>
        </div>
        <?php if ($locked): ?>
            <p class="hr-muted"><?= $e(task_dates_label($t) . pm_repeat_note($t)) ?>. Planned <?= $e(pm_num($t['planned_hours'])) ?> hours. Expected: <?= $e($t['expected_deliverable'] ?: '-') ?><?= !empty($t['kpi_title']) ? '. KPI: ' . $e($t['kpi_title']) : '' ?></p>
        <?php endif; ?>
        <div class="pm-act-grid">
            <?php if (!$locked): ?>
            <?php if (pm_repeat_note($t) !== ''): ?><p class="hr-muted is-wide">Repeating task<?= $e(pm_repeat_note($t)) ?>.</p><?php endif; ?>
            <div class="form-group is-wide"><label for="<?= $i ?>t">What you will do</label><input id="<?= $i ?>t" name="<?= $name ?>[title]" class="form-control" maxlength="240" value="<?= $e($t['title'] ?? '') ?>"></div>
            <div class="form-group span-2"><label for="<?= $i ?>k">KPI it contributes to</label><select id="<?= $i ?>k" name="<?= $name ?>[kpi_id]" class="form-control" data-kpi><option value="" data-unit="">Not part of a KPI</option>
                <?php foreach ($kpis as $k): ?><option value="<?= (int)$k['kpi_id'] ?>" data-unit="<?= $e($k['unit_of_measure']) ?>"<?= (int)($t['kpi_id'] ?? 0) === (int)$k['kpi_id'] ? ' selected' : '' ?>><?= $e($k['kpi_title']) ?></option><?php endforeach; ?></select></div>
            <?php $end = (string)($t['task_date'] ?? date('Y-m-d', (int)strtotime("$monday +4 days"))); $start = (string)(($t['start_date'] ?? '') ?: ($t['task_date'] ?? $monday)); ?>
            <?php foreach (['s' => ['start', 'Start date', $start], 'd' => ['day', 'End date', $end]] as $suffix => [$field, $label, $chosen]): ?><div class="form-group"><label for="<?= $i . $suffix ?>"><?= $label ?></label><select id="<?= $i . $suffix ?>" name="<?= $name ?>[<?= $field ?>]" class="form-control"><?php for ($x = 0; $x < 7; $x++): $d = date('Y-m-d', (int)strtotime("$monday +$x days")); ?><option value="<?= $d ?>"<?= $chosen === $d ? ' selected' : '' ?>><?= date('l j M', (int)strtotime($d)) ?></option><?php endfor; ?></select></div><?php endforeach; ?>
            <div class="form-group"><label for="<?= $i ?>h">Estimated hours</label><input id="<?= $i ?>h" name="<?= $name ?>[planned_hours]" class="form-control" inputmode="decimal" value="<?= $e($t['planned_hours'] ?? '') ?>"></div>
            <div class="form-group is-wide"><label for="<?= $i ?>e">Expected deliverable</label><input id="<?= $i ?>e" name="<?= $name ?>[expected_deliverable]" class="form-control" maxlength="500" value="<?= $e($t['expected_deliverable'] ?? '') ?>"></div>
            <?php endif; ?>
            <?php if ($mode === 'report'): $unit = $locked ? (string)($t['kpi_unit'] ?? '') : (string)($kpis[(int)($t['kpi_id'] ?? 0)]['unit_of_measure'] ?? ''); ?>
            <div class="form-group is-wide"><label for="<?= $i ?>r">What was achieved</label><textarea id="<?= $i ?>r" name="<?= $name ?>[result_note]" class="form-control" rows="2" maxlength="5000"><?= $e($t['result_note'] ?? '') ?></textarea></div>
            <div class="form-group"><label for="<?= $i ?>s">Status</label><select id="<?= $i ?>s" name="<?= $name ?>[status]" class="form-control"><?php if (($t['status'] ?? '') === '' || ($t['status'] === 'Pending' && trim((string)($t['result_note'] ?? '')) === '')): $t['status'] = ''; ?><option value="">Choose</option><?php endif; ?><?php foreach (['Completed' => 'Done', 'In Progress' => 'In progress', 'Pending' => 'Not done'] as $v => $label): ?><option value="<?= $v ?>"<?= ($t['status'] ?? '') === $v ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label for="<?= $i ?>ah">Hours spent</label><input id="<?= $i ?>ah" name="<?= $name ?>[actual_hours]" class="form-control" inputmode="decimal" value="<?= $e($t['actual_hours'] ?? '') ?>"></div>
            <?php if (!$locked || ($t['kpi_source'] ?? '') === 'employee'): ?>
            <div class="form-group" data-value<?= $locked || !empty($t['kpi_id']) ? '' : ' hidden' ?>><label for="<?= $i ?>v">Result for the KPI (<span data-unit><?= $e($unit) ?></span>)</label><input id="<?= $i ?>v" name="<?= $name ?>[result_value]" class="form-control" inputmode="decimal" value="<?= $e($t['result_value'] ?? '') ?>"></div>
            <?php endif; ?>
            <div class="form-group"><label for="<?= $i ?>l">Evidence link</label><input type="url" id="<?= $i ?>l" name="<?= $name ?>[evidence_link]" class="form-control" maxlength="500" placeholder="https://" value="<?= $e($t['evidence_link'] ?? '') ?>"></div>
            <?php endif; ?>
        </div>
    </div>
    <?php
}
?>
<link rel="stylesheet" href="css/hr.css">
<link rel="stylesheet" href="css/performance.css?v=2">
<script src="js/hr-ui.js"></script>

<div class="page-stack" data-tab-group="week-<?= $view ?><?= $view === 'read' ? '-' . (int)$w['week_id'] : '' ?>">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-calendar-week" aria-hidden="true"></i> Weekly Plans and Reports</h1>
            <p>Plan the week by Monday 10:00 and report by Friday 17:00. Approved results are added to your KPIs for you. Activities also show on <a href="my-tasks?view=week">My Tasks</a>.</p>
        </div>
    </div>
    <div class="card hr-tabbar"><nav class="tab-nav" aria-label="Weekly plans">
        <?php foreach (['week' => ['This week', 'fa-pen'], 'mine' => ['My weeks', 'fa-folder-open']] + ($hasTeam ? ['team' => ['My team', 'fa-users']] : []) as $key => [$label, $icon]): if ($key !== 'team' && kpi_is_board_chair()) { continue; } ?>
            <a class="tab-btn<?= $view === $key ? ' active' : '' ?>" href="weekly-plans?view=<?= $key ?>"<?= $view === $key ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $label ?><?php if ($key === 'team' && $waiting): ?> <span class="badge"><?= count($waiting) ?></span><?php endif; ?></a>
        <?php endforeach; ?>
    </nav></div>

<?php if ($view === 'week'): $planLocked = $status !== 'Draft'; ?>
    <div class="card">
        <div class="card-header"><h3><?= $mode === 'plan' ? 'Plan' : 'Report' ?>: <?= $e(pm_week_label($monday)) ?></h3>
            <div class="pm-weeknav"><?= pm_badge($status) ?>
                <?php foreach (['-7 days' => 'Previous week', '+7 days' => 'Next week'] as $step => $label): $to = date('Y-m-d', (int)strtotime("$monday $step")); if (pm_valid_week($to)): ?><a class="btn btn-sm" href="weekly-plans?view=week&week=<?= $to ?>"><?= $label ?></a><?php endif; endforeach; ?></div></div>
        <div class="card-body">
            <?php if ($status === 'Returned'): ?><div class="alert alert-warning" data-persist><strong>Returned by <?= $e($w['reviewer_name'] ?? '') ?>:</strong>&nbsp;<?= nl2br($e($w['review_comment'] ?? '')) ?></div><?php endif; ?>
            <?php if (!$kpis): ?><div class="alert alert-info">You have no approved KPIs for <?= pm_week_year($monday) ?>, so this week's results cannot count towards one yet. <a href="my-kpis?year=<?= pm_week_year($monday) ?>">Open My KPIs</a></div>
            <?php else: $targets = []; foreach ($kpis as $k) { $m = pm_milestones($conn, (int)$k['kpi_id'])[$month] ?? null; if ($m) { $targets[] = $k['kpi_title'] . ': ' . trim(($m['target'] !== null ? pm_num($m['target']) . ' ' . $k['unit_of_measure'] : '') . ($m['deliverable'] !== '' ? ' ' . $m['deliverable'] : '')); } } ?>
                <?php if ($targets): ?><div class="alert alert-info" data-persist><div><strong>Your milestones for <?= PM_MONTHS[$month] ?></strong><?php foreach ($targets as $t): ?><div><?= $e($t) ?></div><?php endforeach; ?></div></div><?php endif; ?>
            <?php endif; ?>

            <form method="POST" action="weekly-plans" enctype="multipart/form-data" id="weekForm" data-tab-group="week-form"<?= $old ? ' data-tab-open="Activities"' : '' ?>>
                <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="mode" value="<?= $mode ?>"><input type="hidden" name="week" value="<?= $monday ?>">
                <div data-tab-name="Activities">
                <div id="activities"><?php foreach ($tasks as $n => $t) { wp_activity($t, (string)$n, $mode, $planLocked, $kpis, $monday); } ?></div>
                <p><button type="button" class="btn btn-sm" id="addActivity"><i class="fas fa-plus" aria-hidden="true"></i> <?= $planLocked ? 'Add unplanned activity' : 'Add activity' ?></button></p>

                <?php if ($loose): ?><details><summary>Add from My Tasks (<?= count($loose) ?>)</summary>
                    <p class="form-hint">Tick the tasks you will work on this week, then save. They are not typed again. Longer tasks and repeating tasks come in as one activity for this week.</p>
                    <?php foreach ($loose as $t): ?><label class="hr-check" style="display:flex"><input type="checkbox" name="include[]" value="<?= (int)$t['task_id'] ?>"> <?= $e($t['title']) ?> <span class="hr-muted"><?= $e($t['note']) ?></span></label><?php endforeach; ?>
                </details><?php endif; ?>
                </div>

                <?php if ($mode === 'report'): ?>
                <div data-tab-name="Challenges and evidence">
                <div class="form-group"><label for="wCh">Challenges</label><textarea id="wCh" name="challenges" class="form-control" rows="2" maxlength="5000"><?= $e($w['challenges'] ?? '') ?></textarea></div>
                <div class="form-group"><label for="wSo">Proposed solutions</label><textarea id="wSo" name="solutions" class="form-control" rows="2" maxlength="5000"><?= $e($w['solutions'] ?? '') ?></textarea></div>
                <div class="form-group"><label for="wSu">Support needed</label><textarea id="wSu" name="support_needed" class="form-control" rows="2" maxlength="5000"><?= $e($w['support_needed'] ?? '') ?></textarea></div>
                <div class="form-group"><label for="wEv">Evidence files</label>
                    <?php if ($files): ?><ul class="pm-files"><?php foreach ($files as $f): ?><li><a href="performance-evidence?id=<?= (int)$f['evidence_id'] ?>" target="_blank" rel="noopener"><?= $e($f['original_name']) ?></a> <button class="btn btn-sm" form="rmFile<?= (int)$f['evidence_id'] ?>">Remove</button></li><?php endforeach; ?></ul><?php endif; ?>
                    <input type="file" id="wEv" name="evidence[]" class="form-control" multiple><p class="form-hint">Photos, PDF or Office files, up to 20 MB each.</p></div>
                </div>
                <?php endif; ?>

                <p class="hr-muted"><?= $supervisors ? 'Goes to ' . $e(implode(', ', $supervisors)) . '.' : 'You have no supervisor yet. You can save, and send once HR assigns one.' ?></p>
                <div class="hr-inline">
                    <button class="btn" name="submit_mode" value="save"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button>
                    <?php if ($monday <= date('Y-m-d') || $mode === 'plan'): ?><button class="btn btn-primary" name="submit_mode" value="send"><i class="fas fa-paper-plane" aria-hidden="true"></i> <?= $mode === 'plan' ? 'Send plan' : 'Send report' ?></button><?php endif; ?>
                </div>
            </form>
            <?php foreach ($files as $f): ?><form method="POST" action="weekly-plans" id="rmFile<?= (int)$f['evidence_id'] ?>"><?= csrf_field() ?><input type="hidden" name="action" value="remove_file"><input type="hidden" name="week" value="<?= $monday ?>"><input type="hidden" name="evidence_id" value="<?= (int)$f['evidence_id'] ?>"></form><?php endforeach; ?>
            <template id="activityTemplate"><?php wp_activity([], '__N__', $mode, $planLocked, $kpis, $monday); ?></template>
        </div>
    </div>
    <script>
    (function () {
        const list = document.getElementById('activities');
        let next = list.children.length;
        document.getElementById('addActivity').addEventListener('click', function () {
            const box = document.createElement('div');
            box.innerHTML = document.getElementById('activityTemplate').innerHTML.replaceAll('__N__', next++);
            const row = box.firstElementChild;
            list.append(row);
            row.querySelector('input:not([type=hidden])').focus();
        });
        list.addEventListener('click', function (ev) {
            const b = ev.target.closest('[data-act-remove]');
            if (b) b.closest('[data-activity]').remove();
        });
        list.addEventListener('change', function (ev) {
            if (!ev.target.matches('[data-kpi]')) return;
            const value = ev.target.closest('[data-activity]').querySelector('[data-value]');
            if (!value) return;
            value.hidden = !ev.target.value;
            value.querySelector('[data-unit]').textContent = ev.target.selectedOptions[0].dataset.unit;
        });
    })();
    </script>

<?php elseif ($view === 'read'): $own = (int)$w['user_id'] === $uid; $reported = in_array($w['status'], ['Submitted', 'Approved', 'Returned'], true); ?>
    <div class="card" data-tab-name="Report">
        <div class="card-header"><h3><?= $e($w['user_name']) ?>: <?= $e(pm_week_label((string)$w['week_start'])) ?></h3><?= pm_badge((string)$w['status']) ?></div>
        <div class="card-body">
            <p class="hr-muted"><?= $e(implode(' | ', array_filter([$w['department_name'], $w['supervisor_name'] ? 'Supervisor: ' . $w['supervisor_name'] : '', $w['planned_at'] ? 'Plan sent ' . date('j M, H:i', (int)strtotime((string)$w['planned_at'])) : 'No plan was sent', $w['submitted_at'] ? 'Report sent ' . date('j M, H:i', (int)strtotime((string)$w['submitted_at'])) : '']))) ?></p>
            <?php if ($w['review_comment']): ?><div class="alert <?= $w['status'] === 'Approved' ? 'alert-success' : 'alert-warning' ?>" data-persist><strong><?= $e($w['reviewer_name']) ?>:</strong>&nbsp;<?= nl2br($e($w['review_comment'])) ?></div><?php endif; ?>
            <div class="table-responsive"><table class="table table-stack">
                <thead><tr><th>Activity</th><th>KPI</th><th>Hours</th><th>Expected deliverable</th><?php if ($reported): ?><th>Achieved</th><th>KPI result</th><th>Status</th><?php endif; ?></tr></thead><tbody>
                <?php foreach ($tasks as $t): ?><tr>
                    <td data-label="Activity"><div><strong><?= $e($t['title']) ?></strong><?php if ($t['unplanned']): ?> <span class="badge badge-secondary">Unplanned</span><?php endif; ?><div class="hr-muted"><?= $e(task_dates_label($t) . pm_repeat_note($t)) ?></div></div></td>
                    <td data-label="KPI"><?= $t['kpi_title'] ? $e($t['kpi_title']) : '-' ?></td>
                    <td data-label="Hours"><div><?= $e(pm_num($t['planned_hours'])) ?> planned<?php if ($reported): ?><div><?= $e(pm_num($t['actual_hours'])) ?> spent</div><?php endif; ?></div></td>
                    <td data-label="Expected"><?= $e($t['expected_deliverable'] ?: '-') ?></td>
                    <?php if ($reported): ?>
                    <td data-label="Achieved"><div><div class="pm-text"><?= $e($t['result_note'] ?: '-') ?></div><?php if ($t['evidence_link'] && preg_match('#^https?://#i', (string)$t['evidence_link'])): ?><a href="<?= $e($t['evidence_link']) ?>" target="_blank" rel="noopener noreferrer">Evidence</a><?php endif; ?></div></td>
                    <td data-label="KPI result"><?= $t['result_value'] !== null ? $e(pm_num($t['result_value']) . ' ' . $t['kpi_unit']) : '-' ?></td>
                    <td data-label="Status"><?= $e(['Completed' => 'Done', 'In Progress' => 'In progress', 'Pending' => 'Not done'][$t['status']] ?? $t['status']) ?></td>
                    <?php endif; ?>
                </tr><?php endforeach; ?>
                <tr><td data-label="Activity"><strong>Total</strong></td><td data-label="KPI">-</td><td data-label="Hours"><div><?= $e(pm_num(array_sum(array_column($tasks, 'planned_hours')))) ?> planned<?php if ($reported): ?><div><?= $e(pm_num(array_sum(array_column($tasks, 'actual_hours')))) ?> spent</div><?php endif; ?></div></td><td colspan="<?= $reported ? 4 : 1 ?>"></td></tr>
            </tbody></table></div>
            <?php foreach (['challenges' => 'Challenges', 'solutions' => 'Proposed solutions', 'support_needed' => 'Support needed'] as $f => $label): if (trim((string)$w[$f]) !== ''): ?><h4><?= $label ?></h4><p class="pm-text"><?= $e($w[$f]) ?></p><?php endif; endforeach; ?>
            <?php if ($files): ?><h4>Evidence</h4><ul class="pm-files"><?php foreach ($files as $f): ?><li><i class="fas fa-paperclip" aria-hidden="true"></i> <a href="performance-evidence?id=<?= (int)$f['evidence_id'] ?>" target="_blank" rel="noopener"><?= $e($f['original_name']) ?></a></li><?php endforeach; ?></ul><?php endif; ?>
            <?php if ($own && in_array($w['status'], ['Planned', 'Returned'], true)): ?><a class="btn btn-primary" href="weekly-plans?view=week&week=<?= $e($w['week_start']) ?>">Write the report</a><?php endif; ?>
        </div>
    </div>
    <?php if (pm_can_review_week($conn, $w, $uid) && in_array($w['status'], ['Submitted', 'Approved'], true)): $isReview = $w['status'] === 'Submitted'; ?>
    <div class="card" data-tab-name="<?= $isReview ? 'Your review' : 'Correct it' ?>"><div class="card-header"><h3><i class="fas fa-clipboard-check" aria-hidden="true"></i> <?= $isReview ? 'Your review' : 'Correct an approved report' ?></h3></div><div class="card-body">
        <form method="POST" action="weekly-plans"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $isReview ? 'review' : 'reopen' ?>"><input type="hidden" name="week_id" value="<?= (int)$w['week_id'] ?>">
            <div class="form-group"><label for="rvC"><?= $isReview ? 'Comments (needed when you return it)' : 'Why it is reopened' ?></label><textarea id="rvC" name="comment" class="form-control" rows="3" maxlength="5000"<?= $isReview ? '' : ' required' ?>></textarea></div>
            <?php if ($isReview): ?><p class="form-hint">Approving adds the KPI results to <?= $e($w['user_name']) ?>'s KPIs.</p><div class="hr-inline"><button class="btn btn-primary" name="decision" value="Approved">Approve</button><button class="btn btn-danger" name="decision" value="Returned">Return for changes</button></div>
            <?php else: ?><p class="form-hint">Its results stop counting until the corrected report is approved. The earlier figures are kept in the record.</p><button class="btn">Reopen report</button><?php endif; ?>
        </form></div></div>
    <?php endif; ?>
    <div class="card" data-tab-name="Comments and history"><div class="card-header"><h3><i class="fas fa-comments" aria-hidden="true"></i> Comments and history</h3></div><div class="card-body">
        <ul class="pm-log"><?php foreach (pm_history($conn, 'week', (int)$w['week_id']) as $l): ?><li><strong><?= $e($l['action']) ?></strong> by <?= $e($l['actor_name']) ?> <span class="hr-muted"><?= $e(date('j M Y, H:i', (int)strtotime((string)$l['created_at']))) ?></span><?php if ($l['note']): ?><div class="pm-text"><?= $e($l['note']) ?></div><?php endif; ?></li><?php endforeach; ?></ul>
        <form method="POST" action="weekly-plans" class="pm-decide"><?= csrf_field() ?><input type="hidden" name="action" value="comment"><input type="hidden" name="week_id" value="<?= (int)$w['week_id'] ?>"><input name="comment" class="form-control" maxlength="2000" required placeholder="Write a comment" aria-label="Comment"><button class="btn">Add comment</button></form>
    </div></div>

<?php elseif ($view === 'mine'): ?>
    <div class="card"><div class="card-body">
        <?php if (!$mine): ?><div class="empty-state"><i class="fas fa-calendar-week" aria-hidden="true"></i><p>You have not planned a week yet.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Week</th><th>Status</th><th>Activities</th><th>Hours spent</th><th>Reviewed by</th><th>Actions</th></tr></thead><tbody>
            <?php foreach ($mine as $r): $open = in_array($r['status'], ['Draft', 'Planned', 'Returned'], true) && pm_valid_week((string)$r['week_start']); ?><tr>
                <td data-label="Week"><strong><?= $e(pm_week_label((string)$r['week_start'])) ?></strong></td><td data-label="Status"><?= pm_badge((string)$r['status']) ?></td><td data-label="Activities"><?= (int)$r['activities'] ?></td><td data-label="Hours spent"><?= $e(pm_num($r['hours'])) ?></td><td data-label="Reviewed by"><?= $e($r['reviewer_name'] ?: '-') ?></td>
                <td data-label="Actions"><a class="btn btn-sm" href="weekly-plans?<?= $open ? 'view=week&week=' . $e($r['week_start']) : 'view=read&id=' . (int)$r['week_id'] ?>"><?= $open ? 'Continue' : 'Open' ?></a></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?>
    </div></div>

<?php else: ?>
    <div class="card" data-tab-name="Waiting for your review"><div class="card-header"><h3><i class="fas fa-inbox" aria-hidden="true"></i> Waiting for your review</h3></div><div class="card-body">
        <?php if (!$waiting): ?><div class="empty-state"><i class="fas fa-inbox" aria-hidden="true"></i><p>No weekly reports are waiting for you.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Staff</th><th>Week</th><th>Sent</th><th>Actions</th></tr></thead><tbody><?php foreach ($waiting as $r): ?><tr>
            <td data-label="Staff"><strong><?= $e($r['user_name']) ?></strong></td><td data-label="Week"><?= $e(pm_week_label((string)$r['week_start'])) ?></td>
            <td data-label="Sent"><div><?= $e(pm_date($r['submitted_at'])) ?><?php if (time() > strtotime($r['week_start'] . ' ' . PM_REVIEW_DUE)): ?> <span class="badge badge-danger">Review overdue</span><?php endif; ?></div></td>
            <td data-label="Actions"><a class="btn btn-sm btn-primary" href="weekly-plans?view=read&id=<?= (int)$r['week_id'] ?>">Review</a></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
    </div></div>
    <?php if (!kpi_is_board_chair()): ?>
    <div class="card" data-tab-name="Who has reported"><div class="card-header"><h3 id="who-reported"><i class="fas fa-users" aria-hidden="true"></i> Who has reported: <?= $e(pm_week_label($teamWeek)) ?></h3>
        <div class="pm-weeknav"><?php $scope = ($_GET['scope'] ?? '') === 'all' && pm_can_manage() ? '&scope=all' : ''; foreach (['-7 days' => 'Previous week', '+7 days' => 'Next week'] as $step => $label): ?><a class="btn btn-sm" href="weekly-plans?view=team<?= $scope ?>&week=<?= date('Y-m-d', (int)strtotime("$teamWeek $step")) ?>"><?= $label ?></a><?php endforeach; ?>
        <?php if (pm_can_manage()): ?><a class="btn btn-sm" href="weekly-plans?view=team&week=<?= $teamWeek ?><?= $scope ? '' : '&scope=all' ?>"><?= $scope ? 'My direct reports' : 'All staff who report weekly' ?></a><?php endif; ?></div></div>
        <div class="card-body"><?php if (!$people): ?><div class="empty-state"><i class="fas fa-users" aria-hidden="true"></i><p><?= $scope ? 'Weekly reporting has not started in any department. Choose departments under Team Performance, Setup.' : 'Nobody has you as supervisor yet.' ?></p></div><?php else: ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Staff</th><th>Department</th><th>Plan</th><th>Report</th><th>Status</th><th>Actions</th></tr></thead><tbody>
            <?php foreach ($people as $p): $r = $weeks[(int)$p['user_id']] ?? null; $st = $r['status'] ?? 'Not started'; ?><tr>
                <td data-label="Staff"><strong><?= $e($p['name']) ?></strong></td><td data-label="Department"><?= $e($p['department_name'] ?: '-') ?></td>
                <td data-label="Plan"><?= $e(!empty($r['planned_at']) ? date('j M, H:i', (int)strtotime((string)$r['planned_at'])) : '-') ?></td><td data-label="Report"><?= $e(!empty($r['submitted_at']) ? date('j M, H:i', (int)strtotime((string)$r['submitted_at'])) : '-') ?></td>
                <td data-label="Status"><?= pm_badge($st) ?></td>
                <td data-label="Actions"><?php if ($r && $st !== 'Draft'): ?><a class="btn btn-sm" href="weekly-plans?view=read&id=<?= (int)$r['week_id'] ?>">Open</a><?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
    <?php endif; ?>
<?php endif; ?>
</div>
<?php include 'includes/page-tabs.php'; ?>
<?php include 'includes/footer.php'; ?>
