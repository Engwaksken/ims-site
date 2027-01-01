<?php
declare(strict_types=1);

/*
| Staff time and attendance. Rules: includes/staff-attendance.php.
|   staff-attendance                          my attendance: days, hours, messages, ask for a correction
|   staff-attendance?user=ID                  the same for someone I may see
|   staff-attendance?view=team                week or month for my team, or for everybody (HR, ED)
|   staff-attendance?view=import              upload, map, preview and save a device file (HR, IT)
|   staff-attendance?view=people              which device number belongs to whom (HR, IT)
|   staff-attendance?view=corrections|messages|settings|log   (HR)
| &export=csv|xlsx|pdf on team; ?template=1 and ?errors=IMPORT for CSV downloads.
*/

$page_title = 'Staff Attendance';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/staff-attendance.php';
require_once __DIR__ . '/includes/finance-approvals.php'; // fap_export, fap_export_links
require_once __DIR__ . '/includes/csv-import.php';        // ims_csv_send_template
require_once __DIR__ . '/includes/event-summary.php';     // evs_stat_card
check_role(IMS_STAFF_ROLES);

$uid = (int)($_SESSION['user_id'] ?? 0);
$e = 'hr_h';
$day = static fn($v): string => $v ? date('j M Y', (int)strtotime((string)$v)) : '-';
$clock = static fn(?string $v, string $date = ''): string => $v ? date('H:i', (int)strtotime($v)) . ($date !== '' && substr($v, 0, 10) > $date ? ' (next day)' : '') : '-';

if (!att_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="alert alert-warning">Staff attendance is unavailable: the database tables could not be created. Ask an Administrator to run database/migrations/2027_01_01_staff_attendance.sql.</div>';
    include 'includes/footer.php';
    exit;
}
$canImport = att_can_import();
$canManage = att_can_manage();
$scope = att_scope($conn, $uid);
$set = att_settings($conn);

/* A file waiting for its preview. Only the columns people may choose are kept, outside the website, for a day. */
$stageDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'ims-attendance';
$stageFile = static fn(string $token): string => $stageDir . DIRECTORY_SEPARATOR . $token . '.json';
$staged = static function () use ($stageFile): ?array {
    $s = $_SESSION['att_stage'] ?? null;
    $data = $s && is_file($stageFile($s['token'])) ? json_decode((string)file_get_contents($stageFile($s['token'])), true) : null;
    return is_array($data) ? $data + ['name' => $s['name']] : null;
};
$dropStage = static function () use ($stageFile): void {
    if (isset($_SESSION['att_stage'])) {
        @unlink($stageFile($_SESSION['att_stage']['token']));
        unset($_SESSION['att_stage']);
    }
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $action = (string)($_POST['action'] ?? '');
    $need = ['upload' => $canImport, 'map' => $canImport, 'commit' => $canImport, 'discard' => $canImport, 'people' => $canImport, 'request' => true,
        'decide' => $canManage, 'correct' => $canManage, 'absent' => $canManage, 'verify' => $canManage, 'release' => $canManage, 'resend' => $canManage, 'settings' => $canManage, 'schedule' => $canManage, 'assign' => $canManage];
    $back = (string)($_POST['back'] ?? '');
    $to = preg_match('/^staff-attendance(\?[A-Za-z0-9_=&%.-]*)?$/', $back) ? $back : 'staff-attendance';
    if (empty($need[$action])) {
        $result = hr_result(false, 'You cannot do this.');
    } else {
        switch ($action) {
            case 'upload':
                $to = 'staff-attendance?view=import';
                $problem = ims_csv_upload_error($_FILES['file'] ?? null, ATT_MAX_BYTES);
                if ($problem !== null) {
                    $result = hr_result(false, $problem);
                    break;
                }
                $file = att_read_file((string)$_FILES['file']['tmp_name'], ($_POST['encoding'] ?? '') === 'Windows-1252' ? 'Windows-1252' : 'auto');
                if ($file['error'] !== '') {
                    $result = hr_result(false, $file['error']);
                    break;
                }
                // Biometric columns are emptied before anything touches the disk.
                foreach ($file['head'] as $i => $h) {
                    if (att_is_biometric($h)) {
                        foreach ($file['rows'] as &$cells) {
                            if (isset($cells[$i])) {
                                $cells[$i] = '';
                            }
                        }
                        unset($cells);
                    }
                }
                $dropStage();
                if (!is_dir($stageDir)) {
                    @mkdir($stageDir, 0700, true);
                }
                foreach (glob($stageDir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $old) {
                    if (filemtime($old) < time() - 86400) {
                        @unlink($old);
                    }
                }
                $token = bin2hex(random_bytes(16));
                if (@file_put_contents($stageFile($token), json_encode($file, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX) === false) {
                    $result = hr_result(false, 'The file could not be kept for the preview. Ask an Administrator to check the temporary folder.');
                    break;
                }
                $_SESSION['att_stage'] = ['token' => $token, 'name' => mb_substr(basename((string)$_FILES['file']['name']), 0, 200)];
                $result = hr_result(true, 'File read. Check the columns below.');
                break;
            case 'map':
            case 'commit':
                $to = 'staff-attendance?view=import';
                $file = $staged();
                if (!$file) {
                    $result = hr_result(false, 'The file is no longer here. Upload it again.');
                    break;
                }
                if ($action === 'map') {
                    [$map, $problem] = att_mapping($_POST, $file['head']);
                    $format = (string)($_POST['format'] ?? '');
                    if ($problem !== '' || !isset(ATT_DATE_FORMATS[$format])) {
                        $result = hr_result(false, $problem ?: 'Choose the date format of the file.');
                        break;
                    }
                    $_SESSION['att_stage']['mapping'] = ['map' => $map, 'format' => $format, 'timezone' => $set['timezone']];
                    header('Location: staff-attendance?view=import', true, 303);
                    exit;
                }
                $mapping = $_SESSION['att_stage']['mapping'] ?? null;
                if (!$mapping) {
                    $result = hr_result(false, 'Check the columns first.');
                    break;
                }
                set_time_limit(300);
                $result = att_commit($conn, $uid, $file['name'], $file, att_parse($file, $mapping['map'], $mapping['format'], $mapping['timezone']), $mapping);
                if ($result['ok']) {
                    $dropStage();
                }
                break;
            case 'discard':
                $dropStage();
                $to = 'staff-attendance?view=import';
                $result = hr_result(true, 'Nothing was imported.');
                break;
            case 'people':
                $result = hr_result(true, 'Nothing changed.');
                $n = 0;
                foreach (array_slice((array)($_POST['person'] ?? []), 0, 1000, true) as $number => $user) {
                    $one = att_map_person($conn, $uid, (string)$number, (int)$user);
                    $n += $one['ok'] && $one['message'] !== '' ? 1 : 0;
                    $result = $one['ok'] ? $result : $one;
                }
                $result = $n && $result['ok'] ? hr_result(true, "$n saved.") : $result;
                break;
            case 'request':
                $result = att_request($conn, $uid, $_POST);
                break;
            case 'decide':
                $result = att_decide($conn, $uid, (int)($_POST['id'] ?? 0), ($_POST['decision'] ?? '') === 'accept', (string)($_POST['note'] ?? ''));
                break;
            case 'correct':
                $result = att_correct($conn, $uid, $_POST);
                break;
            case 'absent':
                $result = att_confirm_absent($conn, $uid, (string)($_POST['period'] ?? ''), (string)($_POST['date'] ?? ''), (array)($_POST['users'] ?? []), (string)($_POST['reason'] ?? ''));
                break;
            case 'verify':
                $result = att_verify($conn, $uid, (string)($_POST['period'] ?? ''), (string)($_POST['date'] ?? ''), (string)($_POST['note'] ?? ''));
                break;
            case 'release':
                $result = att_release($conn, $uid, (int)($_POST['id'] ?? 0));
                break;
            case 'resend':
                $failed = att_deliver($conn, (int)($_POST['id'] ?? 0));
                $result = hr_result($failed === 0, $failed ? "$failed emails still could not be sent." : 'Everything was sent.');
                break;
            case 'settings':
                $result = att_save_settings($conn, $uid, $_POST);
                break;
            case 'schedule':
                $result = att_save_schedule($conn, $uid, $_POST);
                break;
            default:
                $result = att_assign($conn, $uid, $_POST);
        }
    }
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];
    header('Location: ' . $to, true, 303);
    exit;
}

/* ---- downloads ---- */
if (isset($_GET['template']) && $canImport) {
    ims_csv_send_template('attendance-template.csv', ['Employee ID', 'Name', 'Date/Time', 'Status', 'Device'], [['1001', 'Example Person', '31/01/2027 08:02', 'C/In', 'Main office'], ['1001', 'Example Person', '31/01/2027 17:05', 'C/Out', 'Main office']],
        ['Employee ID is the staff number on the clock device. Name is only used to check.', 'Status is C/In or C/Out and can be left empty.', 'A daily file also works: Employee ID, Name, Date, First In, Last Out.', 'Do not include fingerprint or face data. Lines that start with # are ignored.']);
}
if (isset($_GET['errors']) && $canImport) {
    $rows = hr_rows($conn, "SELECT line_no, message, raw_values FROM att_raw WHERE import_id = ? AND state = 'bad' ORDER BY line_no", 'i', [(int)$_GET['errors']]);
    fap_export('csv', '', '', ['Line in the file', 'Problem', 'What the line said'], array_map(static fn(array $r): array => [(int)$r['line_no'], $r['message'], implode(' | ', (array)json_decode((string)$r['raw_values'], true))], $rows), 'attendance-problems-' . (int)$_GET['errors']);
}

$views = ['my' => ['My Attendance', 'fa-user-clock']];
if ($scope === null || $scope) {
    $views['team'] = [$scope === null ? 'All staff' : 'My team', 'fa-users'];
}
if ($canImport) {
    $views += ['import' => ['Import', 'fa-file-arrow-up'], 'people' => ['Device numbers', 'fa-id-badge']];
}
if ($canManage) {
    $views += ['corrections' => ['Corrections', 'fa-pen-to-square'], 'messages' => ['Advisories', 'fa-envelope'], 'settings' => ['Settings', 'fa-gear'], 'log' => ['Audit log', 'fa-clock-rotate-left']];
}
$view = isset($views[$_GET['view'] ?? '']) ? (string)$_GET['view'] : 'my';
$person = (int)($_GET['user'] ?? $uid) ?: $uid;
if ($person !== $uid && !att_can_view($conn, $uid, $person)) {
    $_SESSION['notification'] = ['message' => 'You can see your own attendance and that of your team.', 'type' => 'warning'];
    header('Location: staff-attendance', true, 303);
    exit;
}
$kind = ($_GET['period'] ?? ($view === 'team' ? 'week' : 'month')) === 'month' ? 'month' : 'week';
$date = att_date($_GET['date'] ?? '') ?? date('Y-m-d');
$period = att_period($conn, $kind, $date);
$previous = date('Y-m-d', (int)strtotime($period['start'] . ' -1 day'));
$next = date('Y-m-d', (int)strtotime($period['end'] . ' +1 day'));
$here = 'staff-attendance?' . http_build_query(array_filter(['view' => $view, 'user' => $person !== $uid ? $person : '', 'period' => $kind, 'date' => $period['start']]));
$tone = ['credited' => 'badge-success', 'excused' => 'badge-info', 'unresolved' => 'badge-warning', 'absent' => 'badge-danger', 'short' => 'badge-danger', 'Meets target' => 'badge-success', 'Below target' => 'badge-danger', 'Provisional' => 'badge-warning'];
$words = ['credited' => 'Attended', 'excused' => 'Not counted', 'unresolved' => 'To be checked', 'absent' => 'Absent', 'short' => 'Too short', 'holiday' => 'Public holiday', 'off' => 'Day off', 'outside' => 'Not employed', 'coming' => 'Not over yet'];
$hidden = static fn(string $action, array $more = []): string => csrf_field() . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="back" value="' . hr_h($here) . '">' . implode('', array_map(static fn($k, $v): string => '<input type="hidden" name="' . $k . '" value="' . hr_h((string)$v) . '">', array_keys($more), $more));
$periodNav = static function (string $base) use ($kind, $period, $previous, $next, $e): string {
    $link = static fn(string $k, string $d): string => $e($base . '&period=' . $k . '&date=' . $d);
    return '<div class="att-nav"><a class="btn btn-soft btn-sm" href="' . $link($kind, $previous) . '"><i class="fas fa-chevron-left" aria-hidden="true"></i> Earlier</a><strong>' . $e($period['label']) . '</strong><a class="btn btn-soft btn-sm" href="' . $link($kind, $next) . '">Later <i class="fas fa-chevron-right" aria-hidden="true"></i></a>'
        . '<a class="btn btn-sm ' . ($kind === 'week' ? 'btn-primary' : 'btn-secondary') . '" href="' . $link('week', $period['start']) . '">Week</a><a class="btn btn-sm ' . ($kind === 'month' ? 'btn-primary' : 'btn-secondary') . '" href="' . $link('month', $period['start']) . '">Month</a></div>';
};

/* ---- team figures, used by the page and the exports ---- */
$team = $report = null;
if ($view === 'team') {
    $staff = att_staff($conn, $scope);
    $live = att_compute($conn, $staff, $period['start'], $period['end']);
    $report = att_report_latest($conn, $period);
    $saved = $report ? att_report_rows($conn, (int)$report['report_id']) : [];
    $all = array_filter($live, static fn(array $l): bool => $l['total']['scheduled'] + $l['total']['extra'] > 0);
    $stale = $report && $scope === null && att_changed($saved, $all);
    $useSaved = $report && !isset($_GET['live']);
    $team = [];
    foreach ($useSaved ? array_intersect_key($saved, $scope === null ? $saved : $staff) : $all as $id => $r) {
        $t = $useSaved ? $r : $r['total'];
        $team[$id] = ['name' => $useSaved ? $r['staff_name'] : $staff[$id]['name'], 'department' => $useSaved ? $r['department'] : $staff[$id]['department'], 'short_days' => $t['short_days'] ?? $t['short'] ?? 0] + $t;
    }
    $want = (string)($_GET['state'] ?? '');
    $dept = (string)($_GET['department'] ?? '');
    $departments = array_unique(array_filter(array_column($team, 'department')));
    sort($departments);
    $team = array_filter($team, static fn(array $t): bool => ($want === '' || $t['state'] === $want) && ($dept === '' || $t['department'] === $dept));
    if (isset($_GET['export'])) {
        $status = $useSaved ? 'Verified, version ' . $report['version'] : 'Not verified yet, figures can still change';
        fap_export((string)$_GET['export'], 'Staff attendance, ' . $period['label'], $status . '. Target ' . $set['target'] . '%', ['Staff', 'Department', 'Scheduled days', 'Days that count', 'Attended', 'Not counted (leave, travel)', 'To be checked', 'Absent', 'Too short', 'Late', 'Left early', 'Missing punches', 'Hours', 'Attendance %', 'Status'],
            array_values(array_map(static fn(array $t): array => [$t['name'], $t['department'], (int)$t['scheduled'], (int)$t['eligible'], (int)$t['credited'], (int)$t['excused'], (int)$t['unresolved'], (int)$t['absent'], (int)$t['short_days'], (int)$t['late'], (int)$t['early'], (int)$t['missing'], round((int)$t['minutes'] / 60, 2), att_percent((int)$t['credited'], (int)$t['eligible']), $t['state']], $team)), 'attendance-' . $kind . '-' . $period['start']);
    }
}
$mine = $view === 'my' ? (att_compute($conn, att_staff($conn, [$person]), $period['start'], $period['end'])[$person] ?? null) : null;
if ($view === 'my' && $person === $uid) {
    hr_exec($conn, "UPDATE att_advisories SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL", 'i', [$uid]);
}

include 'includes/header.php';
?>
<style>
.att-nav{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:14px}
.att-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(200px,100%),1fr));gap:0 14px}
.att-grid .is-wide{grid-column:1/-1}
.att-num{text-align:right;white-space:nowrap}
.att-body{white-space:pre-wrap;margin:8px 0 0}
</style>
<div class="page-stack">
    <div class="page-hero"><div><h1><i class="fas fa-user-clock" aria-hidden="true"></i> Staff Attendance</h1><p>Clock records, hours and attendance. A day without a clear record is checked with you first; it is never called an absence by the system.</p></div></div>
    <?php if (count($views) > 1): ?><nav class="tab-nav" aria-label="Staff attendance"><?php foreach ($views as $k => [$label, $icon]): ?><a class="tab-btn<?= $view === $k ? ' active' : '' ?>" href="staff-attendance?view=<?= $k ?>"<?= $view === $k ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $e($label) ?></a><?php endforeach; ?></nav><?php endif; ?>

<?php if ($view === 'my'):
    $own = $person === $uid;
    $who = att_staff($conn, [$person])[$person] ?? null;
    $numbers = array_column(hr_rows($conn, 'SELECT device_user FROM att_people WHERE user_id = ?', 'i', [$person]), 'device_user');
    $letters = $own || $canManage ? hr_rows($conn, 'SELECT a.*, r.period_type, r.period_start FROM att_advisories a JOIN att_reports r ON r.report_id = a.report_id WHERE a.user_id = ? ORDER BY a.advisory_id DESC LIMIT 24', 'i', [$person]) : [];
    $asked = $own || $canManage ? hr_rows($conn, 'SELECT * FROM att_corrections WHERE user_id = ? ORDER BY correction_id DESC LIMIT 30', 'i', [$person]) : [];
    $history = hr_rows($conn, 'SELECT r.period_type, r.period_start, r.version, r.policy, w.* FROM att_report_rows w JOIN att_reports r ON r.report_id = w.report_id WHERE w.user_id = ? AND NOT EXISTS (SELECT 1 FROM att_reports n WHERE n.period_type = r.period_type AND n.period_start = r.period_start AND n.version > r.version) ORDER BY r.period_start DESC, r.period_type LIMIT 24', 'i', [$person]);
?>
    <?php if (!$own): ?><div class="alert alert-info">You are looking at the attendance of <?= $e($who['name'] ?? 'this person') ?>.</div><?php endif; ?>
    <?php if (!$mine): ?><div class="card"><div class="card-body"><div class="empty-state"><i class="fas fa-user-clock" aria-hidden="true"></i><p>There is no staff record to show attendance for.</p></div></div></div>
    <?php else: $t = $mine['total']; ?>
    <?php if (!$numbers): ?><div class="alert alert-warning">No clock number is linked to <?= $own ? 'you' : 'this person' ?> yet, so no punches are shown. HR or IT can link it under Device numbers.</div><?php endif; ?>
    <div class="stats-grid reports-stats">
        <?= evs_stat_card('fa-percent', $t['state'] === 'Below target' ? 'red' : 'green', 'Attendance', att_percent($t['credited'], $t['eligible']) . ($t['eligible'] ? '%' : ''), $t['state'] === 'Provisional' ? 'Not final yet' : 'Target ' . $set['target'] . '%') ?>
        <?= evs_stat_card('fa-calendar-check', 'blue', 'Days attended', $t['credited'] . ' of ' . $t['eligible']) ?>
        <?= evs_stat_card('fa-clock', 'purple', 'Hours', att_hours($t['minutes'])) ?>
        <?= evs_stat_card('fa-hourglass-half', 'amber', 'Late arrivals', $t['late']) ?>
        <?= evs_stat_card('fa-circle-question', 'slate', 'Days to check', $t['unresolved']) ?>
    </div>
    <div class="page-stack" data-tab-group="attendance">
    <div class="card" data-tab-name="Days"><div class="card-body">
        <?= $periodNav('staff-attendance?view=my' . ($own ? '' : '&user=' . $person)) ?>
        <div class="table-responsive"><table class="table table-stack" data-page-size="50"><thead><tr><th>Day</th><th>In</th><th>Out</th><th class="att-num">Hours</th><th>Result</th><th>Notes</th></tr></thead><tbody>
        <?php foreach ($mine['days'] as $d => $x): if ((in_array($x['state'], ['off', 'outside'], true) && !$x['in']) || $d > date('Y-m-d')) { continue; } ?>
            <tr><td data-label="Day"><?= $e(date('D j M', (int)strtotime($d))) ?></td><td data-label="In"><?= $e($clock($x['in'], $d)) ?><?= $x['late'] ? ' <span class="badge badge-warning">Late</span>' : '' ?></td><td data-label="Out"><?= $e($clock($x['out'], $d)) ?><?= $x['early'] ? ' <span class="badge badge-warning">Early</span>' : '' ?></td><td data-label="Hours" class="att-num"><?= $x['minutes'] ? $e(att_hours($x['minutes'])) : '-' ?></td>
            <td data-label="Result"><span class="badge <?= $tone[$x['state']] ?? 'badge-secondary' ?>"><?= $e($words[$x['state']]) ?></span></td><td data-label="Notes"><?= $e(implode('. ', array_filter([$x['problem'], $x['note'], $x['repeated'] ? $x['repeated'] . ' repeated punches ignored' : '']))) ?: '-' ?>
            <?php if ($canManage && !$own && $x['punches']): ?><details><summary>Punches</summary><?php foreach ($x['punches'] as $p): ?><form method="POST" action="staff-attendance" style="margin:6px 0"><?= $hidden('correct', ['user_id' => $person, 'work_date' => $d, 'kind' => 'remove', 'event_id' => $p['id']]) ?><?= $e(date('j M H:i:s', (int)strtotime($p['at'])) . ' ' . ($p['type'] ?: 'no type') . ($p['device'] !== '' ? ', ' . $p['device'] : '')) ?> <input class="form-control" name="reason" required maxlength="500" aria-label="Why is this punch wrong?" placeholder="Why is this punch wrong?"> <button class="btn btn-soft btn-sm" data-confirm="Leave this punch out? The record stays in the audit log."><i class="fas fa-ban" aria-hidden="true"></i> Leave out</button></form><?php endforeach; ?></details><?php endif; ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
        <p class="form-hint">Days on approved leave, travel or public holidays are <?= $set['leave_treatment'] === 'credit' ? 'counted as attended or left out' : 'left out of the percentage' ?>. Days "to be checked" count until HR settles them, so the percentage can still go up.</p>
    </div></div>

    <?php if ($own || $canManage): ?>
    <div class="card" data-tab-name="<?= $own ? 'Ask for a correction' : 'Correct a day' ?>"><div class="card-body"><form method="POST" action="staff-attendance"><?= $hidden($own ? 'request' : 'correct', $own ? [] : ['user_id' => $person]) ?>
        <div class="att-grid"><div class="form-group"><label for="cDay">Day</label><input class="form-control" type="date" id="cDay" name="work_date" required max="<?= date('Y-m-d') ?>"></div>
        <?php if (!$own): ?><div class="form-group"><label for="cDayTo">Until (only for a kind of day)</label><input class="form-control" type="date" id="cDayTo" name="work_date_to"></div><?php endif; ?>
        <div class="form-group"><label for="cKind">What is wrong?</label><select class="form-control" id="cKind" name="kind" required><option value="in">Clock in is missing</option><option value="out">Clock out is missing</option><option value="day">I was working elsewhere, or another kind of day</option></select></div>
        <div class="form-group"><label for="cTime">Time, for a missing clock in or out</label><input class="form-control" type="time" id="cTime" name="time"></div>
        <div class="form-group"><label for="cWork">Kind of day</label><select class="form-control" id="cWork" name="day_kind"><option value="">Not needed for a missing time</option><?php foreach (array_keys(ATT_DAY_KINDS) as $k): if ($own && $k === 'Absent') { continue; } ?><option><?= $e($k) ?></option><?php endforeach; ?><?php if (!$own): ?><option value="Clear">Remove the kind of day set earlier</option><?php endif; ?></select></div>
        <div class="form-group is-wide"><label for="cWhy">Reason</label><textarea class="form-control" id="cWhy" name="reason" rows="3" required maxlength="<?= $own ? 1000 : 500 ?>" placeholder="For example: The device was off when I arrived at 8:05"></textarea></div></div>
        <button class="btn btn-primary"><i class="fas fa-paper-plane" aria-hidden="true"></i> <?= $own ? 'Send to HR' : 'Save correction' ?></button></form>
        <?php if ($asked): ?><h4 style="margin-top:20px">Earlier corrections</h4><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Day</th><th>Correction</th><th>Reason</th><th>Decision</th></tr></thead><tbody><?php foreach ($asked as $c): ?><tr><td data-label="Day"><?= $e($day($c['work_date'])) ?></td><td data-label="Correction"><?= $e(['in' => 'Clock in ', 'out' => 'Clock out ', 'day' => '', 'remove' => 'Punch left out'][$c['kind']] . $c['value']) ?></td><td data-label="Reason"><?= $e($c['reason']) ?></td><td data-label="Decision"><span class="badge <?= ['Pending' => 'badge-warning', 'Accepted' => 'badge-success'][$c['status']] ?? 'badge-danger' ?>"><?= $e($c['status']) ?></span><div class="cell-muted"><?= $e($c['decision_note']) ?></div></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
    </div></div>
    <?php endif; ?>

    <div class="card" data-tab-name="Progress"><div class="card-body"><?php if (!$history): ?><p class="cell-muted" style="margin:0">Verified weeks and months will be listed here.</p><?php else: ?><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Period</th><th class="att-num">Attendance</th><th>Days</th><th>Late</th><th>Change</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($history as $i => $h): $before = null; foreach (array_slice($history, $i + 1) as $o) { if ($o['period_type'] === $h['period_type'] && $o['state'] !== 'Provisional' && $o['eligible'] > 0) { $before = $o; break; } }
            $gap = $before && $h['state'] !== 'Provisional' && $h['eligible'] > 0 ? round($h['credited'] * 100 / $h['eligible'] - $before['credited'] * 100 / $before['eligible'], 2) : null; ?>
        <tr><td data-label="Period"><?= $e(att_period($conn, $h['period_type'], $h['period_start'])['label']) ?></td><td data-label="Attendance" class="att-num"><?= $e(att_percent((int)$h['credited'], (int)$h['eligible'])) ?><?= $h['eligible'] ? '%' : '' ?></td><td data-label="Days"><?= (int)$h['credited'] ?> of <?= (int)$h['eligible'] ?></td><td data-label="Late"><?= (int)$h['late'] ?></td><td data-label="Change"><?= $gap === null ? '-' : $e($gap > 0 ? 'Up ' . $gap . ' points' : ($gap < 0 ? 'Down ' . abs($gap) . ' points' : 'Same')) ?></td><td data-label="Status"><span class="badge <?= $tone[$h['state']] ?? 'badge-secondary' ?>"><?= $e($h['state']) ?></span></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>
    <?php if ($letters): ?><div class="card" data-tab-name="Messages from HR"><div class="card-body"><?php foreach ($letters as $a): ?><details<?= $a === $letters[0] ? ' open' : '' ?> style="margin-bottom:14px"><summary><strong><?= $e(att_period($conn, $a['period_type'], $a['period_start'])['label']) ?></strong> | <?= $e($a['kind']) ?> | <?= $e($day($a['created_at'])) ?></summary><p class="att-body"><?= $e($a['body']) ?></p></details><?php endforeach; ?></div></div><?php endif; ?>
    </div>
    <?php endif; ?>

<?php elseif ($view === 'team'): $base = 'staff-attendance?view=team'; $clocked = att_clocked($conn); $over = $period['end'] < date('Y-m-d'); $count = array_count_values(array_column($team, 'state')); ?>
    <div class="stats-grid reports-stats">
        <?= evs_stat_card('fa-circle-check', 'green', 'Meets target', $count['Meets target'] ?? 0, '', '', "$base&period=$kind&date={$period['start']}&state=Meets+target") ?>
        <?= evs_stat_card('fa-arrow-trend-down', 'red', 'Below target', $count['Below target'] ?? 0, '', '', "$base&period=$kind&date={$period['start']}&state=Below+target") ?>
        <?= evs_stat_card('fa-circle-question', 'amber', 'Not final yet', $count['Provisional'] ?? 0, '', '', "$base&period=$kind&date={$period['start']}&state=Provisional") ?>
    </div>
    <div class="card"><div class="card-body">
        <?= $periodNav($base) ?>
        <?php if ($report): ?><div class="alert alert-<?= $stale ? 'warning' : 'success' ?>">Version <?= (int)$report['version'] ?> was verified by <?= $e($report['verifier']) ?> on <?= $e($day($report['verified_at'])) ?><?= $report['released_at'] ? ' and released on ' . $e($day($report['released_at'])) : ', not released yet' ?>.<?= $stale ? ' Records changed since then. <a href="' . $e("$base&period=$kind&date={$period['start']}&live=1") . '">See the figures as they are now</a>.' : '' ?></div>
        <?php else: ?><div class="alert alert-info">HR has not verified this period yet. The figures can still change.</div><?php endif; ?>
        <form class="filters-bar" method="GET" action="staff-attendance"><input type="hidden" name="view" value="team"><input type="hidden" name="period" value="<?= $kind ?>"><label>Date<input class="form-control" type="date" name="date" value="<?= $e($period['start']) ?>"></label><label>Department<select class="form-control" name="department"><option value="">All</option><?php foreach ($departments as $d): ?><option<?= $dept === $d ? ' selected' : '' ?>><?= $e($d) ?></option><?php endforeach; ?></select></label><label>Status<select class="form-control" name="state"><option value="">All</option><?php foreach (['Meets target', 'Below target', 'Provisional', 'N/A'] as $s): ?><option<?= $want === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></label><button class="btn btn-secondary">Show</button></form>
        <p><?= fap_export_links('staff-attendance', ['view' => 'team', 'period' => $kind, 'date' => $period['start'], 'department' => $dept, 'state' => $want, 'live' => isset($_GET['live']) ? '1' : '']) ?></p>
        <?php if (!$team): ?><div class="empty-state"><i class="fas fa-users" aria-hidden="true"></i><p>No staff to show for this period.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table table-stack" data-page-size="50"><thead><tr><?= $canManage ? '<th></th>' : '' ?><th>Staff</th><th class="att-num">Attendance</th><th>Days</th><th>Not counted</th><th>To check</th><th>Absent or short</th><th>Late or early</th><th class="att-num">Hours</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($team as $id => $t): ?><tr><?php if ($canManage): ?><td><input type="checkbox" form="absentForm" name="users[]" value="<?= (int)$id ?>" aria-label="Choose <?= $e($t['name']) ?>"></td><?php endif; ?><td data-label="Staff"><a href="staff-attendance?user=<?= (int)$id ?>&amp;period=<?= $kind ?>&amp;date=<?= $e($period['start']) ?>"><?= $e($t['name']) ?></a><div class="cell-muted"><?= $e($t['department']) ?></div><?= isset($clocked[$id]) ? '' : '<div class="cell-muted">No clock number linked</div>' ?></td><td data-label="Attendance" class="att-num"><?= $e(att_percent((int)$t['credited'], (int)$t['eligible'])) ?><?= $t['eligible'] ? '%' : '' ?><?= $t['state'] === 'Provisional' && $t['eligible'] ? '<div class="cell-muted">so far</div>' : '' ?></td><td data-label="Days"><?= (int)$t['credited'] ?> of <?= (int)$t['eligible'] ?></td><td data-label="Not counted"><?= (int)$t['excused'] ?></td><td data-label="To check"><?= (int)$t['unresolved'] ?><?= $t['missing'] ? '<div class="cell-muted">' . (int)$t['missing'] . ' missing punch</div>' : '' ?></td><td data-label="Absent or short"><?= (int)$t['absent'] + (int)$t['short_days'] ?></td><td data-label="Late or early"><?= (int)$t['late'] ?> late<div class="cell-muted"><?= (int)$t['early'] ?> early</div></td><td data-label="Hours" class="att-num"><?= $e(att_hours((int)$t['minutes'])) ?></td><td data-label="Status"><span class="badge <?= $tone[$t['state']] ?? 'badge-secondary' ?>"><?= $e($t['state']) ?></span></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
    </div></div>
    <?php if ($canManage): ?>
    <div class="card"><div class="card-header"><h3>Verify and release</h3></div><div class="card-body">
        <?php if (!$over): ?><p class="cell-muted" style="margin:0">You can verify this period when it is over.</p><?php else: ?>
        <form method="POST" action="staff-attendance" id="absentForm"><?= $hidden('absent', ['period' => $kind, 'date' => $period['start']]) ?><p>1. Settle the days to check. Open a person to correct a day. For the staff you ticked, you can confirm that days with no punches at all were absences. People without a clock number are left out.</p><div class="form-group"><label for="aWhy">How did you check?</label><input class="form-control" id="aWhy" name="reason" required maxlength="400" placeholder="For example: Asked each person and their supervisor"></div><button class="btn btn-secondary" data-confirm="Confirm every day without punches as an absence for the ticked staff?"><i class="fas fa-user-xmark" aria-hidden="true"></i> Confirm absences for ticked staff</button></form><hr>
        <form method="POST" action="staff-attendance"><?= $hidden('verify', ['period' => $kind, 'date' => $period['start']]) ?><p>2. Save the figures as a verified report. People with days to check stay "Provisional" and get no message.</p><?php if ($set['policy_confirmed'] === ''): ?><p class="alert alert-warning">The attendance policy is not confirmed yet. Do that under <a href="staff-attendance?view=settings">Settings</a>.</p><?php endif; ?><div class="form-group"><label for="vNote"><?= $report ? 'Why is the report revised?' : 'Note (optional)' ?></label><input class="form-control" id="vNote" name="note" maxlength="1000"<?= $report ? ' required' : '' ?> placeholder="For example: Checked against the leave list"></div><button class="btn btn-primary"<?= $report && !$stale ? ' disabled' : '' ?>><i class="fas fa-check" aria-hidden="true"></i> <?= $report ? 'Verify a new version' : 'Verify this period' ?></button><?= $report && !$stale ? ' <span class="cell-muted">Nothing changed since the last version.</span>' : '' ?></form><hr>
        <p>3. Release it. Staff strictly below <?= $e($set['target']) ?>% get one advisory message. Nothing else happens.</p>
        <?php if ($report && !$report['released_at']): $below = count(array_filter($saved, static fn(array $s): bool => $s['state'] === 'Below target')); ?><form method="POST" action="staff-attendance"><?= $hidden('release', ['id' => (int)$report['report_id']]) ?><button class="btn btn-primary" data-confirm="Release version <?= (int)$report['version'] ?>? <?= $below ?> staff are below the target."><i class="fas fa-paper-plane" aria-hidden="true"></i> Release version <?= (int)$report['version'] ?></button></form><?php else: ?><p class="cell-muted" style="margin:0"><?= $report ? 'This version is already released.' : 'Verify the period first.' ?></p><?php endif; endif; ?>
    </div></div>
    <?php endif; ?>

<?php elseif ($view === 'import'): $file = $staged(); ?>
    <?php if ($file): $map = $_SESSION['att_stage']['mapping']['map'] ?? att_guess($file['head']); $mapped = $_SESSION['att_stage']['mapping'] ?? null;
        $fits = isset($map['device_user']) ? att_fitting_formats($file, $map, $set['timezone']) : []; $format = $mapped['format'] ?? (in_array($set['date_format'], $fits, true) ? $set['date_format'] : ($fits[0] ?? $set['date_format'])); ?>
    <div class="card"><div class="card-header"><h3><?= $e($file['name']) ?>, <?= number_format(count($file['rows'])) ?> rows</h3><form method="POST" action="staff-attendance"><?= $hidden('discard') ?><button class="btn btn-soft btn-sm"><i class="fas fa-xmark" aria-hidden="true"></i> Use another file</button></form></div><div class="card-body">
        <form method="POST" action="staff-attendance"><?= $hidden('map') ?><p>1. Say what each column is. The system made a first guess.</p><div class="att-grid">
            <?php foreach (ATT_FIELDS as $f => $label): ?><div class="form-group"><label for="m<?= $f ?>"><?= $e($label) ?></label><select class="form-control" id="m<?= $f ?>" name="map[<?= $f ?>]"><option value="">Not in the file</option><?php foreach ($file['head'] as $i => $h): if (att_is_biometric($h)) { continue; } ?><option value="<?= $i ?>"<?= ($map[$f] ?? -1) === $i ? ' selected' : '' ?>><?= $e($h !== '' ? $h : 'Column ' . ($i + 1)) ?></option><?php endforeach; ?></select></div><?php endforeach; ?>
            <div class="form-group"><label for="mFormat">Date format</label><select class="form-control" id="mFormat" name="format"><?php foreach (ATT_DATE_FORMATS as $k => $example): ?><option value="<?= $e($k) ?>"<?= $format === $k ? ' selected' : '' ?>><?= $e($example) ?><?= in_array($k, $fits, true) ? ' (fits)' : '' ?></option><?php endforeach; ?></select><small class="form-hint">The example is 31 January 2027. Times are read as <?= $e($set['timezone']) ?>.</small></div>
        </div>
        <?php if (count($fits) > 1): ?><div class="alert alert-warning">More than one date format fits this file, for example day first and month first. Check the format before you go on.</div><?php endif; ?>
        <button class="btn btn-primary"><i class="fas fa-eye" aria-hidden="true"></i> <?= $mapped ? 'Check again' : 'Check the file' ?></button></form>
        <details style="margin-top:12px"><summary>First rows of the file</summary><div class="table-responsive"><table class="table" data-no-paginate><thead><tr><?php foreach ($file['head'] as $h): ?><th><?= $e($h) ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach (array_slice($file['rows'], 0, 5) as $r): ?><tr><?php foreach ($file['head'] as $i => $h): ?><td><?= att_is_biometric($h) ? 'not read' : $e($r[$i] ?? '') ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div></details>
    </div></div>
    <?php if ($mapped): $rows = att_parse($file, $mapped['map'], $mapped['format'], $mapped['timezone']); $sum = att_preview($conn, $file, $rows); $bad = array_filter($rows, static fn(array $r): bool => $r['state'] === 'bad'); ?>
    <div class="card"><div class="card-header"><h3>2. What will be saved</h3></div><div class="card-body">
        <div class="stats-grid reports-stats"><?= evs_stat_card('fa-plus', 'green', 'New punches', $sum['new']) ?><?= evs_stat_card('fa-clone', 'slate', 'Already here', $sum['known']) ?><?= evs_stat_card('fa-triangle-exclamation', 'red', 'Rows with a problem', $sum['bad']) ?><?= evs_stat_card('fa-user-slash', 'amber', 'Numbers without a staff member', count($sum['unknown'])) ?></div>
        <?php if ($sum['earlier']): ?><div class="alert alert-info">This same file was imported on <?= $e($day($sum['earlier']['uploaded_at'])) ?> by <?= $e($sum['earlier']['full_name']) ?>. Punches are never counted twice.</div><?php endif; ?>
        <?php if ($sum['first']): ?><p>Punches from <strong><?= $e(date('j M Y H:i', (int)strtotime($sum['first']))) ?></strong> to <strong><?= $e(date('j M Y H:i', (int)strtotime($sum['last']))) ?></strong>. Check that these dates are right.</p><?php endif; ?>
        <?php if ($sum['unknown']): ?><p>Numbers to match afterwards: <?= $e(implode(', ', array_map(static fn($n, $name): string => $n . ($name !== '' ? ' (' . $name . ')' : ''), array_keys(array_slice($sum['unknown'], 0, 20, true)), array_slice($sum['unknown'], 0, 20, true)))) ?><?= count($sum['unknown']) > 20 ? ' and more' : '' ?></p><?php endif; ?>
        <?php if ($bad): ?><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Line</th><th>Problem</th><th>What the line says</th></tr></thead><tbody><?php foreach (array_slice($bad, 0, 50) as $r): ?><tr><td data-label="Line"><?= $r['line'] ?></td><td data-label="Problem"><?= $e($r['message']) ?></td><td data-label="What the line says"><?= $e(implode(' | ', $r['raw'])) ?></td></tr><?php endforeach; ?></tbody></table></div><p class="form-hint">These rows are kept with the import and can be downloaded afterwards. They do not become punches.</p><?php endif; ?>
        <form method="POST" action="staff-attendance"><?= $hidden('commit') ?><button class="btn btn-primary"<?= $sum['events'] ? '' : ' disabled' ?>><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save <?= number_format($sum['new']) ?> new punches</button></form>
    </div></div>
    <?php endif; else: ?>
    <div class="card"><div class="card-header"><h3>Upload a file from the clock device</h3><a class="btn btn-secondary btn-sm" href="staff-attendance?template=1"><i class="fas fa-download" aria-hidden="true"></i> Sample file</a></div><div class="card-body"><form method="POST" action="staff-attendance" enctype="multipart/form-data"><?= $hidden('upload') ?><div class="att-grid"><div class="form-group"><label for="uFile">CSV file</label><input class="form-control" type="file" id="uFile" name="file" accept=".csv" required><small class="form-hint">The NGTeco Timecard Report works as it is, and so does a plain list of punches. CSV, up to <?= ATT_MAX_BYTES / 1048576 ?> MB. Do not include fingerprint or face data.</small></div><div class="form-group"><label for="uEnc">Letters look wrong?</label><select class="form-control" id="uEnc" name="encoding"><option value="auto">Find out automatically</option><option value="Windows-1252">Windows (older Excel files)</option></select></div></div><button class="btn btn-primary"><i class="fas fa-upload" aria-hidden="true"></i> Upload and check</button></form></div></div>
    <?php endif; $imports = hr_rows($conn, 'SELECT i.*, u.full_name FROM att_imports i LEFT JOIN users u ON u.user_id = i.uploaded_by ORDER BY i.import_id DESC LIMIT 200'); ?>
    <div class="card"><div class="card-header"><h3>Earlier imports</h3></div><div class="card-body"><?php if (!$imports): ?><p class="cell-muted" style="margin:0">Nothing was imported yet.</p><?php else: ?><div class="table-responsive"><table class="table table-stack"><thead><tr><th>File</th><th>Punches from and to</th><th class="att-num">Rows</th><th class="att-num">New</th><th class="att-num">Already here</th><th class="att-num">Problems</th></tr></thead><tbody><?php foreach ($imports as $i): ?><tr><td data-label="File"><?= $e($i['file_name']) ?><div class="cell-muted"><?= $e($i['full_name']) ?>, <?= $e(date('j M Y H:i', (int)strtotime($i['uploaded_at']))) ?></div></td><td data-label="Punches from and to"><?= $e($day($i['first_at'])) ?> to <?= $e($day($i['last_at'])) ?></td><td data-label="Rows" class="att-num"><?= (int)$i['rows_total'] ?></td><td data-label="New" class="att-num"><?= (int)$i['events_new'] ?></td><td data-label="Already here" class="att-num"><?= (int)$i['events_known'] ?></td><td data-label="Problems" class="att-num"><?= $i['rows_bad'] ? '<a href="staff-attendance?errors=' . (int)$i['import_id'] . '">' . (int)$i['rows_bad'] . ' <i class="fas fa-download" aria-hidden="true"></i></a>' : '0' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>

<?php elseif ($view === 'people'): $people = hr_rows($conn, 'SELECT p.*, (SELECT MAX(e.event_at) FROM att_events e WHERE e.device_user = p.device_user) AS last_at FROM att_people p ORDER BY (p.user_id IS NULL AND p.is_ignored = 0) DESC, p.device_user'); $users = hr_staff_users($conn); ?>
    <div class="card"><div class="card-body"><p>Choose who each number on the device belongs to. The name from the device is only a hint, because names can be the same or spelled differently. Changing a number changes the attendance of both people.</p>
    <?php if (!$people): ?><div class="empty-state"><i class="fas fa-id-badge" aria-hidden="true"></i><p>Numbers appear here after the first import.</p></div><?php else: ?><form method="POST" action="staff-attendance"><?= $hidden('people') ?><div class="table-responsive"><table class="table table-stack" data-page-size="100"><thead><tr><th>Number</th><th>Name on the device</th><th>Last punch</th><th>Staff member</th></tr></thead><tbody><?php foreach ($people as $p): ?><tr><td data-label="Number"><?= $e($p['device_user']) ?></td><td data-label="Name on the device"><?= $e($p['seen_name']) ?: '-' ?></td><td data-label="Last punch"><?= $e($day($p['last_at'])) ?></td><td data-label="Staff member"><select class="form-control" name="person[<?= $e($p['device_user']) ?>]" aria-label="Staff member for number <?= $e($p['device_user']) ?>"><option value="0">Not matched yet</option><option value="-1"<?= $p['is_ignored'] ? ' selected' : '' ?>>Not a staff member</option><?php foreach ($users as $u): ?><option value="<?= (int)$u['user_id'] ?>"<?= (int)$p['user_id'] === (int)$u['user_id'] ? ' selected' : '' ?>><?= $e($u['full_name']) ?></option><?php endforeach; ?></select></td></tr><?php endforeach; ?></tbody></table></div><button class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button></form><?php endif; ?></div></div>

<?php elseif ($view === 'corrections'): $open = hr_rows($conn, "SELECT c.*, u.full_name, d.full_name AS decider FROM att_corrections c LEFT JOIN users u ON u.user_id = c.user_id LEFT JOIN users d ON d.user_id = c.decided_by ORDER BY (c.status = 'Pending') DESC, c.correction_id DESC LIMIT 300"); ?>
    <div class="card"><div class="card-body"><?php if (!$open): ?><div class="empty-state"><i class="fas fa-pen-to-square" aria-hidden="true"></i><p>No corrections yet.</p></div><?php else: ?><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Staff</th><th>Day</th><th>Correction</th><th>Reason</th><th>Decision</th></tr></thead><tbody><?php foreach ($open as $c): ?><tr><td data-label="Staff"><a href="staff-attendance?user=<?= (int)$c['user_id'] ?>&amp;date=<?= $e($c['work_date']) ?>"><?= $e($c['full_name']) ?></a></td><td data-label="Day"><?= $e($day($c['work_date'])) ?></td><td data-label="Correction"><?= $e(['in' => 'Clock in ', 'out' => 'Clock out ', 'day' => '', 'remove' => 'Punch left out'][$c['kind']] . $c['value']) ?></td><td data-label="Reason"><?= $e($c['reason']) ?></td><td data-label="Decision"><?php if ($c['status'] !== 'Pending'): ?><?= $e($c['status']) ?> by <?= $e($c['decider']) ?><div class="cell-muted"><?= $e($c['decision_note']) ?></div><?php elseif ((int)$c['user_id'] === $uid): ?>Someone else in HR has to decide this<?php else: ?><form method="POST" action="staff-attendance"><?= $hidden('decide', ['id' => (int)$c['correction_id']]) ?><input class="form-control" name="note" maxlength="1000" aria-label="Note" placeholder="Note, needed to refuse"><div style="margin-top:6px"><button class="btn btn-primary btn-sm" name="decision" value="accept">Accept</button> <button class="btn btn-soft btn-sm" name="decision" value="refuse">Refuse</button></div></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>

<?php elseif ($view === 'messages'): $list = hr_rows($conn, 'SELECT a.*, u.full_name, r.period_type, r.period_start, r.version FROM att_advisories a JOIN att_reports r ON r.report_id = a.report_id LEFT JOIN users u ON u.user_id = a.user_id ORDER BY a.advisory_id DESC LIMIT 500'); ?>
    <div class="card"><div class="card-body"><?php if (!$list): ?><div class="empty-state"><i class="fas fa-envelope" aria-hidden="true"></i><p>Advisories appear here after a verified report is released.</p></div><?php else: ?><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Staff</th><th>Period</th><th>Message</th><th>In the system</th><th>Email</th><th>Read</th><th></th></tr></thead><tbody><?php foreach ($list as $a): ?><tr><td data-label="Staff"><?= $e($a['full_name']) ?></td><td data-label="Period"><?= $e(att_period($conn, $a['period_type'], $a['period_start'])['label']) ?><div class="cell-muted">Version <?= (int)$a['version'] ?></div></td><td data-label="Message"><details><summary><?= $e($a['kind']) ?>, <?= $e(att_percent((int)$a['credited'], (int)$a['eligible'])) ?>%</summary><p class="att-body"><?= $e($a['body']) ?></p></details></td><td data-label="In the system"><?= $e($a['bell_state']) ?></td><td data-label="Email"><?= $e($a['email_state']) ?><div class="cell-muted"><?= $a['tries'] > 1 ? (int)$a['tries'] . ' tries' : '' ?></div></td><td data-label="Read"><?= $e($day($a['read_at'])) ?></td><td><?php if (in_array('Failed', [$a['bell_state'], $a['email_state']], true) || in_array('Waiting', [$a['bell_state'], $a['email_state']], true)): ?><form method="POST" action="staff-attendance"><?= $hidden('resend', ['id' => (int)$a['report_id']]) ?><button class="btn btn-secondary btn-sm">Try again</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>

<?php elseif ($view === 'settings'): $schedules = att_schedules($conn); $users = hr_staff_users($conn); $names = ['1' => 'Mon', '2' => 'Tue', '3' => 'Wed', '4' => 'Thu', '5' => 'Fri', '6' => 'Sat', '7' => 'Sun'];
    $given = hr_rows($conn, 'SELECT a.*, u.full_name, s.name FROM att_assignments a JOIN users u ON u.user_id = a.user_id JOIN att_schedules s ON s.schedule_id = a.schedule_id ORDER BY u.full_name, a.from_date'); ?>
    <?php if ($set['policy_confirmed'] === ''): ?><div class="alert alert-warning">These rules are proposals. Management and HR have to agree them, and then HR confirms them here. Reports cannot be verified before that.</div><?php else: ?><div class="alert alert-success">Policy confirmed on <?= $e($set['policy_confirmed']) ?>.</div><?php endif; ?>
    <div class="page-stack" data-tab-group="attendance-settings">
    <div class="card" data-tab-name="Policy"><div class="card-body"><form method="POST" action="staff-attendance"><?= $hidden('settings') ?><div class="att-grid">
        <div class="form-group"><label for="pTarget">Target (%)</label><input class="form-control" type="number" min="1" max="100" id="pTarget" name="target" value="<?= $e($set['target']) ?>"><small class="form-hint">Exactly this percentage passes.</small></div>
        <div class="form-group"><label for="pPair">Hours are worked out from</label><select class="form-control" id="pPair" name="pairing"><option value="first_last">First in to last out, minus the break</option><option value="pairs"<?= $set['pairing'] === 'pairs' ? ' selected' : '' ?>>Every in and out, several times a day</option></select></div>
        <div class="form-group"><label for="pRepeat">Repeated punches within (minutes)</label><input class="form-control" type="number" min="0" max="60" id="pRepeat" name="repeat_minutes" value="<?= $e($set['repeat_minutes']) ?>"><small class="form-hint">Counted once.</small></div>
        <div class="form-group"><label for="pLeave">Days on approved leave</label><select class="form-control" id="pLeave" name="leave_treatment"><option value="out">Left out of the percentage</option><option value="credit"<?= $set['leave_treatment'] === 'credit' ? ' selected' : '' ?>>Counted as attended</option></select></div>
        <div class="form-group"><label for="pWeek">The week starts on</label><select class="form-control" id="pWeek" name="week_start"><option value="1">Monday</option><option value="7"<?= $set['week_start'] === '7' ? ' selected' : '' ?>>Sunday</option></select></div>
        <div class="form-group"><label for="pZone">Time zone of the device</label><input class="form-control" id="pZone" name="timezone" value="<?= $e($set['timezone']) ?>" placeholder="Africa/Kampala"></div>
        <div class="form-group is-wide"><label style="font-weight:400"><input type="checkbox" name="send_email" value="1"<?= $set['send_email'] === '1' ? ' checked' : '' ?>> Send advisories by email too</label><br><label style="font-weight:400"><input type="checkbox" name="confirm" value="1"> HR and management have agreed these rules and the schedules</label></div>
        </div><button class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save policy</button></form></div></div>
    <?php foreach ($schedules + [0 => ['schedule_id' => 0, 'name' => '', 'workdays' => '1,2,3,4,5', 'start_time' => '08:00:00', 'end_time' => '17:00:00', 'break_minutes' => 60, 'grace_minutes' => 15, 'min_minutes' => 240, 'is_flexible' => 0, 'is_default' => 0]] as $s): $n = (int)$s['schedule_id']; ?>
    <div class="card" data-tab-name="Schedules"><div class="card-header"><h3><?= $n ? $e($s['name']) . ($s['is_default'] ? ' (for everyone without another one)' : '') : 'Add a schedule' ?></h3></div><div class="card-body"><form method="POST" action="staff-attendance"><?= $hidden('schedule', ['schedule_id' => $n]) ?><div class="att-grid">
        <div class="form-group"><label for="n<?= $n ?>">Name</label><input class="form-control" id="n<?= $n ?>" name="name" required maxlength="100" value="<?= $e($s['name']) ?>" placeholder="For example: Night guard"></div><div class="form-group"><label for="s<?= $n ?>">Start</label><input class="form-control" type="time" id="s<?= $n ?>" name="start_time" required value="<?= substr($s['start_time'], 0, 5) ?>"></div><div class="form-group"><label for="t<?= $n ?>">End</label><input class="form-control" type="time" id="t<?= $n ?>" name="end_time" required value="<?= substr($s['end_time'], 0, 5) ?>"><small class="form-hint">Earlier than the start means the next morning.</small></div><div class="form-group"><label for="b<?= $n ?>">Break (minutes)</label><input class="form-control" type="number" min="0" id="b<?= $n ?>" name="break_minutes" value="<?= (int)$s['break_minutes'] ?>"></div><div class="form-group"><label for="g<?= $n ?>">Minutes allowed before late</label><input class="form-control" type="number" min="0" id="g<?= $n ?>" name="grace_minutes" value="<?= (int)$s['grace_minutes'] ?>"></div><div class="form-group"><label for="w<?= $n ?>">Least minutes for a full day</label><input class="form-control" type="number" min="0" id="w<?= $n ?>" name="min_minutes" value="<?= (int)$s['min_minutes'] ?>"></div>
        <div class="form-group is-wide"><?php foreach ($names as $k => $label): ?><label style="font-weight:400;margin-right:12px"><input type="checkbox" name="workdays[]" value="<?= $k ?>"<?= in_array((string)$k, explode(',', $s['workdays']), true) ? ' checked' : '' ?>> <?= $label ?></label><?php endforeach; ?><br><label style="font-weight:400;margin-right:12px"><input type="checkbox" name="is_flexible" value="1"<?= $s['is_flexible'] ? ' checked' : '' ?>> Flexible hours, never late or early</label><label style="font-weight:400;margin-right:12px"><input type="checkbox" name="no_clock" value="1"<?= $n && $s['workdays'] === '' ? ' checked' : '' ?>> These people do not clock in, so they get no percentage and no message</label><label style="font-weight:400"><input type="checkbox" name="is_default" value="1"<?= $s['is_default'] ? ' checked' : '' ?>> Use for everyone without another schedule</label></div></div><button class="btn btn-secondary">Save schedule</button></form></div></div><?php endforeach; ?>
    <div class="card" data-tab-name="Who has which schedule"><div class="card-body"><p class="cell-muted">For people who do not use the clock, first add a schedule with "These people do not clock in", then give it to them here.</p><form method="POST" action="staff-attendance"><?= $hidden('assign') ?><div class="att-grid"><div class="form-group"><label for="aUsers">Staff</label><select class="form-control" id="aUsers" name="users[]" multiple size="8" required><?php foreach ($users as $u): ?><option value="<?= (int)$u['user_id'] ?>"><?= $e($u['full_name']) ?></option><?php endforeach; ?></select></div><div class="form-group"><label for="aSched">Schedule</label><select class="form-control" id="aSched" name="schedule_id"><?php foreach ($schedules as $s): ?><option value="<?= (int)$s['schedule_id'] ?>"><?= $e($s['name']) ?></option><?php endforeach; ?></select></div><div class="form-group"><label for="aFrom">From</label><input class="form-control" type="date" id="aFrom" name="from_date" required></div></div><button class="btn btn-primary">Give this schedule</button></form>
        <?php if ($given): ?><div class="table-responsive" style="margin-top:16px"><table class="table table-stack"><thead><tr><th>Staff</th><th>Schedule</th><th>From</th></tr></thead><tbody><?php foreach ($given as $g): ?><tr><td data-label="Staff"><?= $e($g['full_name']) ?></td><td data-label="Schedule"><?= $e($g['name']) ?></td><td data-label="From"><?= $e($day($g['from_date'])) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>
    </div>
    <p class="cell-muted">Public holidays and approved leave come from the <a href="leave">Leave</a> page. Start and contract end dates come from the employee profile.</p>

<?php else: $log = hr_rows($conn, 'SELECT l.*, u.full_name, a.full_name AS about FROM att_log l LEFT JOIN users u ON u.user_id = l.user_id LEFT JOIN users a ON a.user_id = l.about_user_id ORDER BY l.log_id DESC LIMIT 500'); ?>
    <div class="card"><div class="card-body"><?php if (!$log): ?><p class="cell-muted" style="margin:0">Nothing happened yet.</p><?php else: ?><div class="table-responsive"><table class="table table-stack"><thead><tr><th>When</th><th>Who</th><th>What</th><th>Before</th><th>After</th><th>Reason</th></tr></thead><tbody><?php foreach ($log as $l): ?><tr><td data-label="When"><?= $e(date('j M Y H:i', (int)strtotime($l['created_at']))) ?></td><td data-label="Who"><?= $e($l['full_name']) ?></td><td data-label="What"><?= $e($l['action']) ?><div class="cell-muted"><?= $e($l['about']) ?></div></td><td data-label="Before" style="overflow-wrap:anywhere"><?= $e(mb_strimwidth((string)$l['old_value'], 0, 300, '...')) ?: '-' ?></td><td data-label="After" style="overflow-wrap:anywhere"><?= $e(mb_strimwidth((string)$l['new_value'], 0, 300, '...')) ?: '-' ?></td><td data-label="Reason"><?= $e($l['reason']) ?: '-' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>
<?php endif; ?>
</div>
<?php include 'includes/page-tabs.php'; include 'includes/footer.php'; ?>
