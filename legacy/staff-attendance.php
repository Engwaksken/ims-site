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
    $need = ['upload' => $canImport, 'map' => $canImport, 'commit' => $canImport, 'discard' => $canImport, 'remove_import' => $canImport || $canManage, 'people' => $canImport, 'request' => true,
        'decide' => $canManage, 'correct' => $canManage, 'absent' => $canManage, 'verify' => $canManage, 'release' => $canManage, 'resend' => $canManage, 'settings' => $canManage, 'schedule' => $canManage, 'assign' => $canManage, 'exit' => $canManage];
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
                // A file whose columns are known, such as the NGTeco Timecard Report, goes straight to the check.
                $auto = att_auto_mapping($file, $set['timezone']);
                if ($auto) {
                    $_SESSION['att_stage'] += ['mapping' => $auto, 'auto' => true];
                }
                $result = hr_result(true, $auto ? 'File read and its columns recognised. Nothing is saved yet: check it below.' : 'File read. Choose the columns below.');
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
                    unset($_SESSION['att_stage']['auto']);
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
                $result = hr_result(true, 'The file was dropped. Nothing was saved.');
                break;
            case 'remove_import':
                $to = 'staff-attendance?view=import';
                set_time_limit(300);
                $result = att_remove_import($conn, $uid, (int)($_POST['id'] ?? 0), (string)($_POST['reason'] ?? ''));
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
            case 'exit':
                $result = att_set_exit($conn, $uid, (int)($_POST['user_id'] ?? 0), (string)($_POST['last_day'] ?? ''), (string)($_POST['reason'] ?? ''));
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
    $views['summary'] = ['Summary', 'fa-chart-pie'];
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
// Without a chosen date the list opens on the latest clock records, which are often older than this week.
$asked = att_date($_GET['date'] ?? '');
$date = $asked ?? att_last_day($conn, in_array($view, ['team', 'summary'], true) ? $scope : [$person]) ?? date('Y-m-d');
$period = att_period($conn, $kind, $date);
$previous = date('Y-m-d', (int)strtotime($period['start'] . ' -1 day'));
$next = date('Y-m-d', (int)strtotime($period['end'] . ' +1 day'));
$here = 'staff-attendance?' . http_build_query(array_filter(['view' => $view, 'user' => $person !== $uid ? $person : '', 'period' => $kind, 'date' => $period['start']]));
$tone = ['credited' => 'badge-success', 'excused' => 'badge-info', 'unresolved' => 'badge-warning', 'absent' => 'badge-danger', 'short' => 'badge-danger', 'Meets target' => 'badge-success', 'Below target' => 'badge-danger', 'Provisional' => 'badge-warning'];
$words = ['credited' => 'Attended', 'excused' => 'Not counted', 'unresolved' => 'To be checked', 'absent' => 'Absent', 'short' => 'Too short', 'holiday' => 'Public holiday', 'off' => 'Day off', 'outside' => 'Not employed', 'coming' => 'Not over yet'];
$hidden = static fn(string $action, array $more = []): string => csrf_field() . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="back" value="' . hr_h($here) . '">' . implode('', array_map(static fn($k, $v): string => '<input type="hidden" name="' . $k . '" value="' . hr_h((string)$v) . '">', array_keys($more), $more));
$periodNav = static function (string $base) use ($kind, $period, $previous, $next, $e): string {
    $link = static fn(string $k, string $d): string => $e($base . '&period=' . $k . '&date=' . $d);
    $pick = static fn(string $k, string $label): string => '<a href="' . $link($k, $period['start']) . '"' . ($kind === $k ? ' class="is-on" aria-current="true"' : '') . '>' . $label . '</a>';
    return '<div class="att-nav"><div class="att-step-nav"><a href="' . $link($kind, $previous) . '" aria-label="Earlier ' . $kind . '" title="Earlier"><i class="fas fa-chevron-left" aria-hidden="true"></i></a><strong>' . $e($period['label']) . '</strong><a href="' . $link($kind, $next) . '" aria-label="Later ' . $kind . '" title="Later"><i class="fas fa-chevron-right" aria-hidden="true"></i></a></div>'
        . '<div class="att-seg" role="group" aria-label="Period">' . $pick('week', 'Week') . $pick('month', 'Month') . '</div></div>';
};

$latest = !$asked && $period['end'] < date('Y-m-d') ? '<p class="cell-muted" style="margin:0 0 18px">These are the latest clock records. <a style="text-decoration:underline;font-weight:600" href="staff-attendance?view=' . $view . ($person !== $uid ? '&amp;user=' . $person : '') . '&amp;period=' . $kind . '&amp;date=' . date('Y-m-d') . '">Go to this ' . $kind . '</a></p>' : '';

/** Numbered steps. Each is [title, text, done | now | warn | wait]. */
$steps = static function (array $items) use ($e): string {
    $html = '<ol class="att-steps">';
    foreach ($items as $i => [$title, $text, $state]) {
        $html .= '<li class="is-' . $state . '"' . ($state === 'now' ? ' aria-current="step"' : '') . '><span class="att-dot">' . match ($state) {
            'done' => '<i class="fas fa-check" aria-hidden="true"></i><span class="sr-only">Done</span>', 'warn' => '<i class="fas fa-exclamation" aria-hidden="true"></i><span class="sr-only">Needs attention</span>', default => $i + 1
        } . '</span><div><strong>' . $e($title) . '</strong><small>' . $e($text) . '</small></div></li>';
    }
    return $html . '</ol>';
};

/* ---- team figures, used by the page and the exports ---- */
$team = $report = null;
if ($view === 'team') {
    $staff = att_still_listed(att_staff($conn, $scope), $period['start']);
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
        // Leave and extra hours are not in a saved report: shown only while the saved figures still agree with the live ones.
        $same = $useSaved ? ($live[$id]['total'] ?? []) : $t;
        $team[$id]['leave'] = ($same['excused'] ?? null) === (int)$t['excused'] || !$useSaved ? (int)($same['leave'] ?? 0) : 0;
        $team[$id]['over'] = ($same['minutes'] ?? null) === (int)$t['minutes'] ? (int)$same['over'] : 0;
    }
    $want = (string)($_GET['state'] ?? '');
    $dept = (string)($_GET['department'] ?? '');
    $departments = array_unique(array_filter(array_column($team, 'department')));
    sort($departments);
    $team = array_filter($team, static fn(array $t): bool => ($want === '' || $t['state'] === $want) && ($dept === '' || $t['department'] === $dept));
    if (isset($_GET['export'])) {
        $status = $useSaved ? 'Verified, version ' . $report['version'] : 'Not verified yet, figures can still change';
        fap_export((string)$_GET['export'], 'Staff attendance, ' . $period['label'], $status . '. Target ' . $set['target'] . '%', ['Staff', 'Department', 'Scheduled days', 'Days that count', 'Attended', 'Not counted (leave, travel)', 'To be checked', 'Absent', 'Too short', 'Late', 'Left early', 'Missing punches', 'Hours', 'Extra hours', 'On leave', 'Attendance %', 'Status'],
            array_values(array_map(static fn(array $t): array => [$t['name'], $t['department'], (int)$t['scheduled'], (int)$t['eligible'], (int)$t['credited'], (int)$t['excused'], (int)$t['unresolved'], (int)$t['absent'], (int)$t['short_days'], (int)$t['late'], (int)$t['early'], (int)$t['missing'], round((int)$t['minutes'] / 60, 2), round((int)$t['over'] / 60, 2), (int)$t['leave'], att_percent((int)$t['credited'], (int)$t['eligible']), $t['state']], $team)), 'attendance-' . $kind . '-' . $period['start']);
    }
}
$summary = null;
if ($view === 'summary') {
    require_once __DIR__ . '/includes/attendance-summary.php';
    $dept = (string)($_GET['department'] ?? '');
    $summary = ats_summary($conn, $scope, $period, $dept);
    $report = att_report_latest($conn, $period);
    if (isset($_GET['export'])) {
        [$head, $rows] = ats_table($summary);
        $title = 'Staff attendance summary, ' . $period['label'];
        $sub = ($dept !== '' ? $dept . '. ' : ($scope === null ? 'All staff. ' : 'My team. ')) . 'Figures as they are now. Target ' . $set['target'] . '%';
        if ($_GET['export'] === 'pdf') {
            require_once __DIR__ . '/includes/performance-export.php';
            pmx_pdf($title, $sub, $head, array_map(static fn(array $r): array => array_map('strval', $r), $rows), 'attendance-summary-' . $kind . '-' . $period['start'], ats_pdf_intro($summary, (int)$set['target']));
        }
        fap_export((string)$_GET['export'], $title, $sub, $head, $rows, 'attendance-summary-' . $kind . '-' . $period['start']);
    }
}
$mine = $view === 'my' ? (att_compute($conn, att_staff($conn, [$person]), $period['start'], $period['end'])[$person] ?? null) : null;
if ($view === 'my' && $person === $uid) {
    hr_exec($conn, "UPDATE att_advisories SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL", 'i', [$uid]);
}

include 'includes/header.php';
?>
<link rel="stylesheet" href="css/hr.css">
<style>
<?= $summary ? evs_page_css() : '' ?>

.att-nav{display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between}
.att-card-nav{margin-bottom:22px}
.att-step-nav{display:flex;align-items:center;gap:6px}
.att-step-nav strong{min-width:150px;text-align:center;font-size:15px;color:var(--ink-900,#0d1117)}
.att-step-nav a{width:40px;height:40px;display:grid;place-items:center;border:1px solid var(--border,#e5e7eb);border-radius:8px;color:var(--ink-500,#374151);background:var(--surface-card,#fff)}
.att-step-nav a:hover{background:var(--surface-hover,#f9fafb);color:var(--brand-700,#c2410c)}
.att-seg{display:inline-flex;padding:3px;border-radius:9px;background:var(--ink-50,#f3f4f6)}
.att-seg a{padding:8px 16px;border-radius:7px;font-size:13px;font-weight:600;color:var(--ink-400,#4b5563);text-decoration:none}
.att-seg a.is-on{background:var(--surface-card,#fff);color:var(--ink-900,#0d1117);box-shadow:0 1px 3px rgba(13,17,23,.14)}
.att-head{display:flex;flex-wrap:wrap;gap:10px 14px;align-items:center;justify-content:space-between}
.att-head h3{margin:0}
.att-steps{list-style:none;display:grid;grid-auto-flow:column;grid-auto-columns:minmax(0,1fr);margin:0;padding:0}
.att-steps li{position:relative;display:flex;flex-direction:column;gap:10px;padding-right:16px}
.att-steps li:not(:last-child)::after{content:"";position:absolute;top:16px;left:42px;right:8px;height:2px;background:var(--border,#e5e7eb)}
.att-steps li.is-done:not(:last-child)::after{background:var(--green-fg,#15803d)}
.att-dot{width:34px;height:34px;border-radius:50%;display:grid;place-items:center;font-size:14px;font-weight:700;border:2px solid var(--border,#e5e7eb);color:var(--ink-300,#6b7280);background:var(--surface-card,#fff)}
.is-done>.att-dot{background:var(--green-fg,#15803d);border-color:var(--green-fg,#15803d);color:#fff}
.is-now>.att-dot{border-color:var(--brand-600,#ea580c);color:var(--brand-700,#c2410c);background:var(--brand-50,#fff4ed)}
.is-warn>.att-dot{border-color:var(--amber-fg,#b45309);color:var(--amber-fg,#b45309);background:var(--amber-bg,#fffbeb)}
.att-steps strong{display:block;font-size:14px;color:var(--ink-900,#0d1117)}
.att-steps .is-wait strong{color:var(--ink-300,#6b7280)}
.att-steps small{display:block;margin-top:2px;font-size:12.5px;line-height:1.45;color:var(--ink-400,#4b5563)}
.att-action{margin-top:22px;padding-top:20px;border-top:1px solid var(--border,#e5e7eb);display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:20px 32px;align-items:start}
.att-action h4{margin:0 0 6px;font-size:16px;color:var(--ink-900,#0d1117)}
.att-action p{margin:0 0 12px;color:var(--ink-400,#4b5563);line-height:1.5}
.att-action form{margin:0}
.att-action p a{color:var(--brand-700,#c2410c);font-weight:600}
.att-sums{display:grid;grid-template-columns:1fr auto;gap:0;margin:0;font-size:14px}
.att-sums dt,.att-sums dd{margin:0;padding:8px 0;border-bottom:1px solid var(--border,#e5e7eb);font-weight:400}
.att-sums dt{color:var(--ink-400,#4b5563)}
.att-sums dd{text-align:right;font-weight:700;color:var(--ink-900,#0d1117);font-variant-numeric:tabular-nums}
.att-more{margin-top:18px}
.att-more summary,.att-page details summary{cursor:pointer;font-weight:600;font-size:13px;color:var(--brand-700,#c2410c)}
.att-bar{position:relative;display:block;height:6px;min-width:90px;margin-top:6px;border-radius:3px;background:var(--ink-50,#f3f4f6)}
.att-bar i{position:absolute;inset:0 auto 0 0;border-radius:3px;background:var(--green-fg,#15803d)}
.att-bar.is-low i{background:var(--red-fg,#b91c1c)}
.att-bar.is-open i{background:var(--amber-fg,#b45309)}
.att-bar b{position:absolute;top:-3px;width:2px;height:12px;background:var(--ink-500,#374151)}
body .main-content .att-page table th{font-size:12px;padding:11px 9px;white-space:normal;letter-spacing:.02em}
.att-page .alert a{text-decoration:underline;font-weight:600}
body .main-content .att-page table td{vertical-align:middle}
@media (min-width:761px){body .main-content .att-page table td{padding:12px 9px}}
.att-page td.att-num,.att-page th.att-num{font-variant-numeric:tabular-nums}
.att-page .badge{border:1px solid transparent;padding:3px 10px;font-weight:600;white-space:nowrap}
.att-page .badge-success{background:var(--green-bg,#f0fdf4);color:var(--green-fg,#15803d);border-color:var(--green-border,#bbf7d0)}
.att-page .badge-warning{background:var(--amber-bg,#fffbeb);color:var(--amber-fg,#b45309);border-color:var(--amber-border,#fde68a)}
.att-page .badge-danger{background:var(--red-bg,#fef2f2);color:var(--red-fg,#b91c1c);border-color:var(--red-border,#fecaca)}
.att-page .badge-info{background:var(--blue-bg,#eff6ff);color:var(--blue-fg,#1d4ed8);border-color:var(--blue-border,#bfdbfe)}
.att-page .badge-secondary{background:var(--slate-bg,#f1f5f9);color:var(--slate-fg,#475569);border-color:var(--slate-border,#e2e8f0)}
.att-pairs{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 14px;padding:0;list-style:none}
.att-pairs li{padding:8px 12px;border:1px solid var(--border,#e5e7eb);border-radius:8px;font-size:13px}
.att-pairs small{display:block;color:var(--ink-400,#4b5563)}
.att-page input[type=file].form-control{padding:22px 18px;border:2px dashed var(--ink-100,#d1d5db);background:var(--surface-hover,#f9fafb);cursor:pointer}
.att-page input[type=file].form-control:hover{border-color:var(--brand-500,#f97316)}
.att-gone td{color:var(--ink-300,#6b7280)}
.ats-graph svg{display:block;width:100%;height:auto}
.att-page .evs-chart-body{flex-wrap:wrap}
body .main-content .att-page table.evs-legend{width:auto;min-width:0}
body .main-content .att-page table.evs-legend td{padding:4px 6px}
.ats-graph g:hover rect,.ats-graph g:hover circle{opacity:.85}
.ats-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(420px,100%),1fr));gap:20px}
.ats-grid>.card{margin:0;min-width:0}
.ats-legend{display:flex;flex-wrap:wrap;gap:4px 14px;margin-top:10px;font-size:13px;color:var(--ink-500,#374151)}
.ats-row{display:grid;grid-template-columns:minmax(90px,34%) minmax(0,1fr) auto;gap:12px;align-items:center;padding:8px 0;font-size:13.5px}
.ats-row strong{min-width:64px;text-align:right;font-variant-numeric:tabular-nums}
.ats-track{position:relative;height:14px;border-radius:0 4px 4px 0;background:var(--ink-50,#f3f4f6)}
.ats-track i{position:absolute;inset:0 auto 0 0;border-radius:0 4px 4px 0;background:#2a78d6}
.ats-track b{position:absolute;top:-3px;width:2px;height:20px;background:var(--ink-500,#374151)}
.att-page .evs-charts{grid-template-columns:repeat(auto-fit,minmax(min(320px,100%),1fr))}
.att-list{margin:0;padding-left:20px;line-height:1.7}
@media (max-width:760px){
.att-steps{grid-auto-flow:row;gap:18px}
.att-steps li{flex-direction:row;padding:0}
.att-steps li:not(:last-child)::after{top:38px;left:16px;right:auto;width:2px;height:calc(100% - 24px)}
.att-dot{flex:0 0 34px}
.att-action{grid-template-columns:minmax(0,1fr)}
.att-step-nav{flex:1 1 100%;justify-content:space-between}
}
.att-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(200px,100%),1fr));gap:0 14px}
.att-grid .is-wide{grid-column:1/-1}
.att-num{text-align:right;white-space:nowrap}
.att-body{white-space:pre-wrap;margin:8px 0 0}
</style>
<div class="page-stack att-page">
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
        <?= evs_stat_card('fa-clock', 'purple', 'Hours', att_hours($t['minutes']), $t['over'] ? att_hours($t['over']) . ' extra' : '') ?>
        <?= evs_stat_card('fa-umbrella-beach', 'teal', 'Days on leave', $t['leave']) ?>
        <?= evs_stat_card('fa-hourglass-half', 'amber', 'Late arrivals', $t['late']) ?>
        <?= evs_stat_card('fa-circle-question', 'slate', 'Days to check', $t['unresolved']) ?>
    </div>
    <?php if ($t['long']): $n = $t['long'] . ($t['long'] === 1 ? ' long day' : ' long days') . ', ' . (int)$set['long_hours'] . ' hours or more, in ' . $period['label']; ?>
    <div class="alert alert-info"><?= $own ? $e("You worked $n. Thank you for the effort. Please rest enough, and talk to your supervisor about the workload if this happens often. If a time is wrong, ask for a correction below.") : $e(($who['name'] ?? 'This person') . " worked $n. Check that the times are right, and talk about the workload and rest if this happens often.") ?></div><?php endif; ?>
    <div class="page-stack" data-tab-group="attendance">
    <div class="card" data-tab-name="Days"><div class="card-body">
        <div class="att-card-nav"><?= $periodNav('staff-attendance?view=my' . ($own ? '' : '&user=' . $person)) ?></div><?= $latest ?>
        <div class="table-responsive"><table class="table table-stack" data-page-size="50"><thead><tr><th>Day</th><th>In</th><th>Out</th><th class="att-num">Hours</th><th>Result</th><th>Notes</th></tr></thead><tbody>
        <?php foreach (array_reverse($mine['days'], true) as $d => $x): if ((in_array($x['state'], ['off', 'outside'], true) && !$x['in']) || $d > date('Y-m-d')) { continue; } ?>
            <tr><td data-label="Day"><?= $e(date('D j M', (int)strtotime($d))) ?></td><td data-label="In"><?= $e($clock($x['in'], $d)) ?><?= $x['late'] ? ' <span class="badge badge-warning">Late</span>' : '' ?></td><td data-label="Out"><?= $e($clock($x['out'], $d)) ?><?= $x['early'] ? ' <span class="badge badge-warning">Early</span>' : '' ?></td><td data-label="Hours" class="att-num"><?= $x['minutes'] ? $e(att_hours($x['minutes'])) : '-' ?><?= $x['over'] ? '<div class="cell-muted">' . $e(att_hours($x['over'])) . ' extra</div>' : '' ?></td>
            <td data-label="Result"><span class="badge <?= $x['leave'] !== '' ? 'badge-info' : ($tone[$x['state']] ?? 'badge-secondary') ?>"><?= $x['leave'] !== '' ? 'On leave' : $e($words[$x['state']]) ?></span></td><td data-label="Notes"><?= $e(implode('. ', array_filter([$x['problem'], $x['note'], $x['comment'], $x['repeated'] ? $x['repeated'] . ' repeated punches ignored' : '']))) ?: '-' ?>
            <?php if ($canManage && !$own && $x['likely_out'] && $x['state'] === 'unresolved'): ?><form method="POST" action="staff-attendance" style="margin:6px 0"><?= $hidden('correct', ['user_id' => $person, 'work_date' => $d, 'kind' => 'out', 'time' => $x['likely_out'], 'reason' => 'In was pressed instead of Out at ' . $x['likely_out']]) ?><button class="btn btn-soft btn-sm" data-confirm="Record <?= $e($x['likely_out']) ?> as the clock out of this day?" data-confirm-title="Clock out" data-confirm-ok="Record it"><i class="fas fa-check" aria-hidden="true"></i> Use <?= $e($x['likely_out']) ?> as clock out</button></form><?php endif; ?>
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

<?php elseif ($view === 'summary'): $t = $summary['totals']; [$head, $rows] = ats_table($summary);
    $closed = array_values(array_filter($summary['trend'], static fn(array $x): bool => $x['percent'] !== null));
    $was = count($closed) > 1 && $summary['trend'][count($summary['trend']) - 1]['percent'] !== null ? $closed[count($closed) - 2] : null;
    $gap = $was ? round((float)att_percent($t['credited'], $t['eligible']) - $was['percent'], 1) : null;
    $bars = array_map(static fn(string $name, array $d): array => [$name, (float)att_percent($d['credited'], $d['eligible']), att_percent($d['credited'], $d['eligible']) . ($d['eligible'] ? '%' : '')], array_map('strval', array_keys($summary['departments'])), $summary['departments']);
    $lateMax = max(1, ...array_column($summary['weekdays'], 'late'));
    $late = [];
    foreach ($summary['weekdays'] as $n => $x) {
        if ($x['in'] > 0) {
            $late[] = [date('l', (int)strtotime('2027-01-03 +' . $n . ' days')), $x['late'] * 100 / $lateMax, $x['late'] . ' of ' . $x['in']];
        }
    } ?>
    <div class="card"><div class="card-body">
        <div class="att-card-nav"><?= $periodNav('staff-attendance?view=summary' . ($dept !== '' ? '&department=' . rawurlencode($dept) : '')) ?></div><?= $latest ?>
        <form class="filters-bar" method="GET" action="staff-attendance"><input type="hidden" name="view" value="summary"><input type="hidden" name="period" value="<?= $kind ?>"><label>Date<input class="form-control" type="date" name="date" value="<?= $e($period['start']) ?>"></label><label>Department<select class="form-control" name="department"><option value="">All</option><?php foreach ($summary['all_departments'] as $d): ?><option<?= $dept === $d ? ' selected' : '' ?>><?= $e($d) ?></option><?php endforeach; ?></select></label><button class="btn btn-secondary">Show</button></form>
        <p class="cell-muted" style="margin:10px 0 0">Figures as they are now. <?= $report ? 'Version ' . (int)$report['version'] . ' of this period was verified on ' . $e($day($report['verified_at'])) . '.' : 'HR has not verified this period yet.' ?> Days to be checked count until HR settles them, so the percentage can still go up.<?= $summary['no_number'] ? ' ' . $summary['no_number'] . ' staff have no clock number, so their days are still to be checked.' : '' ?></p>
    </div></div>
    <?php if (!$summary['people']): ?><div class="card"><div class="card-body"><div class="empty-state"><i class="fas fa-chart-pie" aria-hidden="true"></i><p>There is no attendance to show for this period.</p></div></div></div>
    <?php else: ?>
    <div class="stats-grid reports-stats">
        <?= evs_stat_card('fa-percent', 'blue', 'Attendance', att_percent($t['credited'], $t['eligible']) . ($t['eligible'] ? '%' : ''), $gap === null ? 'Target ' . $set['target'] . '%' : ($gap > 0 ? "Up $gap points" : ($gap < 0 ? 'Down ' . abs($gap) . ' points' : 'Same as before'))) ?>
        <?= evs_stat_card('fa-users', 'purple', 'Staff', $t['staff']) ?>
        <?= evs_stat_card('fa-circle-question', 'amber', 'Days to check', $t['unresolved']) ?>
        <?= evs_stat_card('fa-user-xmark', 'red', 'Absent or too short', $t['missed'], $t['missed'] === 1 ? 'day' : 'days') ?>
        <?= evs_stat_card('fa-hourglass-half', 'slate', 'Late arrivals', $t['late']) ?>
        <?= evs_stat_card('fa-clock', 'green', 'Hours', att_hours($t['minutes']), $t['over'] ? att_hours($t['over']) . ' extra' : '') ?>
        <?= evs_stat_card('fa-umbrella-beach', 'teal', 'Days on leave', $t['leave']) ?>
        <?= evs_stat_card('fa-moon', 'teal', 'Long days', array_sum($summary['long'])) ?>
    </div>
    <div class="card"><div class="card-header att-head"><h3>Overview, <?= $e($period['label']) ?></h3><div><?= fap_export_links('staff-attendance', ['view' => 'summary', 'period' => $kind, 'date' => $period['start'], 'department' => $dept]) ?></div></div><div class="card-body"><?= evs_charts_html(ats_pies($summary)) ?></div></div>
    <div class="ats-grid">
        <div class="card"><div class="card-header"><h3>Attendance, last <?= count($summary['trend']) ?> <?= $kind ?>s</h3></div><div class="card-body"><div class="ats-graph"><?= ats_trend_svg($summary['trend'], (int)$set['target']) ?></div><p class="form-hint">An open circle means days are still to be checked. A gap means there are no clock records.</p></div></div>
        <div class="card"><div class="card-header"><h3>Staff per day</h3></div><div class="card-body"><?php if ($summary['days']): ?><div class="ats-graph"><?= ats_days_svg($summary['days']) ?></div><?= ats_legend() ?><?php else: ?><p class="cell-muted">No working days yet.</p><?php endif; ?></div></div>
        <div class="card"><div class="card-header"><h3>Attendance by department</h3></div><div class="card-body"><?= ats_bars($bars, (int)$set['target']) ?><p class="form-hint">The dark line is the target of <?= $e($set['target']) ?>%.</p></div></div>
        <div class="card"><div class="card-header"><h3>Late arrivals by weekday</h3></div><div class="card-body"><?php if ($late): ?><?= ats_bars($late) ?><p class="form-hint">Late arrivals of all arrivals on that weekday.</p><?php else: ?><p class="cell-muted">No arrivals were recorded.</p><?php endif; ?></div></div>
    </div>
    <?php if ($summary['long']): ?><div class="card"><div class="card-header"><h3>Staff with long days</h3></div><div class="card-body"><?= ats_bars(array_map(static fn(string $name, int $n): array => [$name, $n * 100 / max($summary['long']), $n . ($n === 1 ? ' day' : ' days')], array_keys($summary['long']), $summary['long'])) ?><p class="form-hint">Days of <?= (int)$set['long_hours'] ?> hours or more. Check that the times are right, and talk with the person about workload and rest.</p></div></div><?php endif; ?>
    <div class="card"><div class="card-header"><h3>Figures by department</h3></div><div class="card-body"><div class="table-responsive"><table class="table table-stack" data-no-paginate><thead><tr><?php foreach ($head as $i => $h): ?><th<?= $i ? ' class="att-num"' : '' ?>><?= $e($h) ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach ($rows as $n => $r): ?><tr><?php foreach ($r as $i => $v): ?><td data-label="<?= $e($head[$i]) ?>"<?= $i ? ' class="att-num"' : '' ?>><?= $n === count($rows) - 1 || !$i ? '<strong>' . $e((string)$v) . '</strong>' : $e((string)$v) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div></div></div>
    <?php endif; ?>

<?php elseif ($view === 'team'): $base = 'staff-attendance?view=team'; $clocked = att_clocked($conn); $over = $period['end'] < date('Y-m-d'); $count = array_count_values(array_column($team, 'state')); ?>

    <?php
    $here2 = "$base&period=$kind&date={$period['start']}";
    $open = array_filter($all, static fn(array $l): bool => $l['total']['unresolved'] > 0);
    $openDays = array_sum(array_map(static fn(array $l): int => (int)$l['total']['unresolved'], $open));
    $openText = $openDays . ($openDays === 1 ? ' day' : ' days') . ' to check for ' . count($open) . ' staff';
    $versions = $report ? att_report_versions($conn, $period) : [];
    $now = $versions[0] ?? null;
    $sent = array_values(array_filter($versions, static fn(array $v): bool => $v['released_at'] !== null))[0] ?? null;
    $status = match (true) {
        !$over => ['Period still open', 'badge-info'], $stale => ['Changed since it was verified', 'badge-warning'], $now && $now['released_at'] => ['Released', 'badge-success'],
        (bool)$now => ['Verified, not released', 'badge-info'], $openDays > 0 => ['Days to check', 'badge-warning'], default => ['Ready to verify', 'badge-info'],
    };
    $which = $useSaved ? 'In version ' . $report['version'] : ($report ? 'As it is now' : 'So far');
    $exits = $canManage ? array_column(att_exits($conn), null, 'user_id') : [];
    $active = $canManage ? array_flip(array_map('intval', array_column(hr_staff_users($conn), 'user_id'))) : [];
    $verifyNow = $over && (!$now || $stale);
    $tickable = $canManage && $over ? array_intersect_key($open, $clocked) : [];
    ?>
    <div class="card"><div class="card-header att-head"><h3><?= $canManage ? 'Verify and release' : 'Status of this period' ?></h3><span class="badge <?= $status[1] ?>"><?= $e($status[0]) ?></span></div><div class="card-body">
        <div class="att-card-nav"><?= $periodNav($base) ?></div><?= $latest ?>
        <?= $steps([
            ['Check the records', !$over ? 'Open until ' . $day($period['end']) . ($openDays ? '. ' . $openText . ' so far' : '') : ($openDays ? $openText : 'Nothing left to check'), !$over ? 'now' : ($openDays ? ($now ? 'warn' : 'now') : 'done')],
            ['Verify the figures', $now ? ($stale ? 'Records changed since version ' . $now['version'] : 'Version ' . $now['version'] . ' by ' . $now['verifier'] . ', ' . $day($now['verified_at'])) : 'HR saves the figures as a report', $now && !$stale ? 'done' : ($stale ? 'warn' : ($over && !$openDays ? 'now' : 'wait'))],
            ['Release', $sent ? 'Version ' . $sent['version'] . ' by ' . $sent['releaser'] . ', ' . $day($sent['released_at']) : 'Staff below ' . $set['target'] . '% get one message', $now && !$stale ? ($now['released_at'] ? 'done' : 'now') : 'wait'],
        ]) ?>
        <?php if ($canManage && $over): ?>
        <div class="att-action">
        <?php if ($verifyNow): $states = array_count_values(array_map(static fn(array $l): string => $l['total']['state'], $all)); ?>
            <div><h4><?= $now ? 'Verify a new version' : 'Verify this period' ?></h4><p>These figures are saved as version <?= (int)($now['version'] ?? 0) + 1 ?> and do not change afterwards. Nobody is told until you release it.</p>
            <dl class="att-sums"><dt>Meets the target of <?= $e($set['target']) ?>%</dt><dd><?= $states['Meets target'] ?? 0 ?></dd><dt>Below the target</dt><dd><?= $states['Below target'] ?? 0 ?></dd><dt>Provisional, days still to check</dt><dd><?= $states['Provisional'] ?? 0 ?></dd><dt>No days that count</dt><dd><?= $states['N/A'] ?? 0 ?></dd></dl></div>
            <div><?php if ($set['policy_confirmed'] === ''): ?><div class="alert alert-warning"><span>The attendance policy is not confirmed yet. Do that under <a href="staff-attendance?view=settings">Settings</a> first.</span></div><?php elseif ($open): ?><div class="alert alert-warning"><span><?= $e($openText) ?>. You can settle them first. People with days to check stay Provisional and get no message. <a href="<?= $e("$here2&live=1&state=Provisional") ?>">Show them</a></span></div><?php endif; ?>
            <form method="POST" action="staff-attendance"><?= $hidden('verify', ['period' => $kind, 'date' => $period['start']]) ?><div class="form-group"><label for="vNote"><?= $now ? 'Why is the report revised?' : 'Note (optional)' ?></label><input class="form-control" id="vNote" name="note" maxlength="1000"<?= $now ? ' required' : '' ?> placeholder="For example: Checked against the leave list"></div><button class="btn btn-primary"<?= $set['policy_confirmed'] === '' ? ' disabled' : '' ?>><i class="fas fa-check" aria-hidden="true"></i> <?= $now ? 'Verify a new version' : 'Verify this period' ?></button></form></div>
        <?php elseif (!$now['released_at']): $below = array_filter($saved, static fn(array $x): bool => $x['state'] === 'Below target'); ?>
            <div><h4>Release version <?= (int)$now['version'] ?></h4><p>Staff strictly below <?= $e($set['target']) ?>% get one private advisory message. Nothing else happens.<?= $sent ? ' Version ' . (int)$sent['version'] . ' was released before: people whose figures did not change get nothing again, and changed figures are corrected.' : '' ?></p>
            <form method="POST" action="staff-attendance"><?= $hidden('release', ['id' => (int)$now['report_id']]) ?><button class="btn btn-primary" data-confirm="Release version <?= (int)$now['version'] ?> for <?= $e($period['label']) ?>? <?= count($below) ?> staff are below the target." data-confirm-title="Release the report" data-confirm-ok="Release"><i class="fas fa-paper-plane" aria-hidden="true"></i> Release version <?= (int)$now['version'] ?></button></form></div>
            <div><h4><?= count($below) ?> staff below the target</h4><?php if ($below): ?><dl class="att-sums"><?php foreach (array_slice($below, 0, 8) as $b): ?><dt><?= $e($b['staff_name']) ?></dt><dd><?= $e(att_percent((int)$b['credited'], (int)$b['eligible'])) ?>%</dd><?php endforeach; ?></dl><?php if (count($below) > 8): ?><p style="margin:10px 0 0"><a href="<?= $e("$here2&state=Below+target") ?>">Show all <?= count($below) ?></a></p><?php endif; else: ?><p>Nobody gets a message.</p><?php endif; ?></div>
        <?php else: ?>
            <div><h4><?= $open ? 'Released, with days still to check' : 'This period is finished' ?></h4><p>Released by <?= $e($now['releaser']) ?> on <?= $e($day($now['released_at'])) ?>. <?= $open ? 'When you settle the remaining days, this page asks you to verify and release a new version.' : 'If a record changes later, this page asks you to verify a new version.' ?></p></div>
            <div><dl class="att-sums"><dt>Messages made</dt><dd><?= (int)$now['messages'] ?></dd><dt>Read by the staff member</dt><dd><?= (int)(hr_row($conn, 'SELECT COUNT(*) AS n FROM att_advisories WHERE report_id = ? AND read_at IS NOT NULL', 'i', [(int)$now['report_id']])['n'] ?? 0) ?></dd></dl><p style="margin:12px 0 0"><a href="staff-attendance?view=messages">Open the advisories</a></p></div>
        <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if ($canManage && $versions): ?><details class="att-more"><summary>Version history (<?= count($versions) ?>)</summary><div class="table-responsive"><table class="table table-stack" data-no-paginate><thead><tr><th>Version</th><th>Verified</th><th>Note</th><th>Released</th><th class="att-num">Messages</th></tr></thead><tbody><?php foreach ($versions as $v): ?><tr><td data-label="Version"><?= (int)$v['version'] ?></td><td data-label="Verified"><?= $e($v['verifier']) ?><div class="cell-muted"><?= $e(date('j M Y H:i', (int)strtotime($v['verified_at']))) ?></div></td><td data-label="Note"><?= $e($v['note']) ?: '-' ?></td><td data-label="Released"><?= $v['released_at'] ? $e($v['releaser']) . '<div class="cell-muted">' . $e(date('j M Y H:i', (int)strtotime($v['released_at']))) . '</div>' : 'Not released' ?></td><td data-label="Messages" class="att-num"><?= (int)$v['messages'] ?></td></tr><?php endforeach; ?></tbody></table></div></details><?php endif; ?>
    </div></div>

    <div class="stats-grid reports-stats">
        <?= evs_stat_card('fa-circle-check', 'green', 'Meets target', $count['Meets target'] ?? 0, $which, '', "$here2&state=Meets+target") ?>
        <?= evs_stat_card('fa-arrow-trend-down', 'red', 'Below target', $count['Below target'] ?? 0, $which, '', "$here2&state=Below+target") ?>
        <?= evs_stat_card('fa-circle-question', 'amber', 'Not final yet', $count['Provisional'] ?? 0, $which, '', "$here2&state=Provisional") ?>
    </div>

    <div class="card" data-bulk-scope><div class="card-header att-head"><h3>Staff, <?= $e($period['label']) ?></h3><div><?= fap_export_links('staff-attendance', ['view' => 'team', 'period' => $kind, 'date' => $period['start'], 'department' => $dept, 'state' => $want, 'live' => isset($_GET['live']) ? '1' : '']) ?></div></div><div class="card-body">
        <?php if ($stale): ?><div class="att-seg" style="margin-bottom:14px" role="group" aria-label="Which figures"><a href="<?= $e($here2) ?>"<?= $useSaved ? ' class="is-on" aria-current="true"' : '' ?>>Version <?= (int)$report['version'] ?></a><a href="<?= $e("$here2&live=1") ?>"<?= $useSaved ? '' : ' class="is-on" aria-current="true"' ?>>As it is now</a></div>
        <?php elseif (!$report): ?><p class="cell-muted">HR has not verified this period yet. The figures can still change.</p><?php endif; ?>
        <form class="filters-bar" method="GET" action="staff-attendance"><input type="hidden" name="view" value="team"><input type="hidden" name="period" value="<?= $kind ?>"><?= isset($_GET['live']) ? '<input type="hidden" name="live" value="1">' : '' ?><label>Date<input class="form-control" type="date" name="date" value="<?= $e($period['start']) ?>"></label><label>Department<select class="form-control" name="department"><option value="">All</option><?php foreach ($departments as $d): ?><option<?= $dept === $d ? ' selected' : '' ?>><?= $e($d) ?></option><?php endforeach; ?></select></label><label>Status<select class="form-control" name="state"><option value="">All</option><?php foreach (['Meets target', 'Below target', 'Provisional', 'N/A'] as $x): ?><option<?= $want === $x ? ' selected' : '' ?>><?= $x ?></option><?php endforeach; ?></select></label><button class="btn btn-secondary">Show</button></form>
        <?php if (!$team): ?><div class="empty-state"><i class="fas fa-users" aria-hidden="true"></i><p>No staff to show for this period.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table table-stack" data-page-size="50"><thead><tr><?= $tickable ? '<th class="hr-sel-col"><input type="checkbox" class="hr-sel-all" aria-label="Choose all staff with days to check"></th>' : '' ?><th>Staff</th><th>Attendance</th><th>Days</th><th class="att-num">To check</th><th class="att-num">Absent or short</th><th>Late or early</th><th class="att-num">Hours</th><th>Status</th><?= $canManage ? '<th>Actions</th>' : '' ?></tr></thead><tbody>
        <?php foreach ($team as $id => $t): $pct = att_percent((int)$t['credited'], (int)$t['eligible']); ?><tr><?php if ($tickable): ?><td><?php if (isset($tickable[$id]) && $id !== $uid): ?><input type="checkbox" class="hr-sel" form="absentForm" name="users[]" value="<?= (int)$id ?>" aria-label="Choose <?= $e($t['name']) ?>"><?php endif; ?></td><?php endif; ?>
            <td data-label="Staff"><a href="staff-attendance?user=<?= (int)$id ?>&amp;period=<?= $kind ?>&amp;date=<?= $e($period['start']) ?>"><strong><?= $e($t['name']) ?></strong></a><div class="cell-muted"><?= $e($t['department']) ?></div><?= isset($clocked[$id]) ? '' : '<div class="cell-muted">No clock number linked</div>' ?></td>
            <td data-label="Attendance"><strong><?= $e($pct) ?><?= $t['eligible'] ? '%' : '' ?></strong><?php if ($t['eligible']): ?><?= $t['state'] === 'Provisional' ? ' <span class="cell-muted">so far</span>' : '' ?><span class="att-bar<?= ['Below target' => ' is-low', 'Provisional' => ' is-open'][$t['state']] ?? '' ?>" aria-hidden="true"><i style="width:<?= min(100, (float)$pct) ?>%"></i><b style="left:<?= min(99, (int)$set['target']) ?>%" title="Target"></b></span><?php endif; ?></td>
            <td data-label="Days"><?= (int)$t['credited'] ?> of <?= (int)$t['eligible'] ?><?= $t['leave'] ? '<div class="cell-muted">' . (int)$t['leave'] . ' on leave</div>' : '' ?><?= ($away = (int)$t['excused'] - ($set['leave_treatment'] === 'out' ? (int)$t['leave'] : 0)) > 0 ? '<div class="cell-muted">' . $away . ' not counted</div>' : '' ?></td><td data-label="To check" class="att-num"><?= (int)$t['unresolved'] ?><?= $t['missing'] ? '<div class="cell-muted">' . (int)$t['missing'] . ' missing punch</div>' : '' ?></td><td data-label="Absent or short" class="att-num"><?= (int)$t['absent'] + (int)$t['short_days'] ?></td><td data-label="Late or early"><?= (int)$t['late'] ?> late<div class="cell-muted"><?= (int)$t['early'] ?> left early</div></td><td data-label="Hours" class="att-num"><?= $e(att_hours((int)$t['minutes'])) ?><?= $t['over'] ? '<div class="cell-muted">' . $e(att_hours((int)$t['over'])) . ' extra</div>' : '' ?></td><td data-label="Status"><span class="badge <?= $tone[$t['state']] ?? 'badge-secondary' ?>"><?= $e($t['state']) ?></span><?= isset($exits[$id]) ? '<div class="cell-muted">Last day ' . $e($day($exits[$id]['last_day'])) . '</div>' : '' ?></td>
            <?php if ($canManage): $link = $e('staff-attendance?user=' . (int)$id . '&period=' . $kind . '&date=' . $period['start']); ?><td data-label="Actions"><a class="btn btn-soft btn-sm" href="<?= $link ?>"><i class="fas fa-calendar-days" aria-hidden="true"></i> View days</a><?php if ($id !== $uid): ?>
            <a class="btn btn-soft btn-sm" href="<?= $link ?>#cDay"><i class="fas fa-pen" aria-hidden="true"></i> Correct a day</a>
            <?php if (isset($active[$id])): ?><button type="button" class="btn btn-soft btn-sm" data-att-open="attSchedule" data-user="<?= (int)$id ?>" data-name="<?= $e($t['name']) ?>"><i class="fas fa-business-time" aria-hidden="true"></i> Change schedule</button><?php endif; ?>
            <a class="btn btn-soft btn-sm" href="staff-attendance?view=people"><i class="fas fa-id-badge" aria-hidden="true"></i> Clock number</a>
            <button type="button" class="btn btn-soft btn-sm" data-att-open="attExit" data-user="<?= (int)$id ?>" data-name="<?= $e($t['name']) ?>" data-last="<?= $e($exits[$id]['last_day'] ?? '') ?>"><i class="fas fa-user-slash" aria-hidden="true"></i> <?= isset($exits[$id]) ? 'Change last day' : 'Remove, has left' ?></button><?php endif; ?></td><?php endif; ?></tr><?php endforeach; ?></tbody></table></div>
        <?php if ($tickable): ?><form method="POST" action="staff-attendance" id="absentForm" class="hr-bulkbar" data-bulk-bar><?= $hidden('absent', ['period' => $kind, 'date' => $period['start']]) ?><span data-bulk-count>None selected</span><input class="form-control" style="flex:1 1 260px" name="reason" required maxlength="400" aria-label="How did you check these absences?" placeholder="How did you check? For example: Asked each person"><button class="btn btn-secondary btn-sm" data-bulk-required data-confirm="Confirm every day without punches as an absence for the ticked staff?" data-confirm-title="Confirm absences" data-confirm-ok="Confirm"><i class="fas fa-user-xmark" aria-hidden="true"></i> Confirm absences</button></form>
        <p class="form-hint">Tick staff to confirm that their days with no punches at all were absences. Open a person to correct a single day. Days with one punch have to be corrected there.</p><?php endif; ?>
        <?php endif; ?>
    </div></div>
    <?php if ($canManage): ?>
    <?php if ($exits): ?><div class="card"><div class="card-header"><h3>Staff who left (<?= count($exits) ?>)</h3></div><div class="card-body"><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Staff</th><th>Last day</th><th>Reason</th><th>Removed by</th><th>Actions</th></tr></thead><tbody><?php foreach ($exits as $x): ?><tr><td data-label="Staff"><a href="staff-attendance?user=<?= (int)$x['user_id'] ?>&amp;period=month&amp;date=<?= $e($x['last_day']) ?>"><?= $e($x['full_name']) ?></a></td><td data-label="Last day"><?= $e($day($x['last_day'])) ?></td><td data-label="Reason"><?= $e($x['reason']) ?></td><td data-label="Removed by"><?= $e($x['setter']) ?>, <?= $e($day($x['set_at'])) ?></td><td data-label="Actions"><?php if ((int)$x['user_id'] !== $uid): ?><form method="POST" action="staff-attendance"><?= $hidden('exit', ['user_id' => (int)$x['user_id'], 'last_day' => '']) ?><button class="btn btn-soft btn-sm" data-confirm="Put <?= $e($x['full_name']) ?> back on the attendance list?" data-confirm-ok="Put back"><i class="fas fa-rotate-left" aria-hidden="true"></i> Put back</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></div></div><?php endif; ?>

    <div id="attExit" class="modal" role="dialog" aria-modal="true" aria-labelledby="attExitTitle" aria-hidden="true"><div class="modal-content"><div class="modal-header"><h3 id="attExitTitle">Remove staff who left</h3><button type="button" class="close" aria-label="Close" onclick="closeModal('attExit')"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="staff-attendance"><div class="modal-body"><?= $hidden('exit') ?><input type="hidden" name="user_id">
            <p><strong data-att-name></strong></p>
            <ul class="att-list"><li>After the last day they are no longer on the list, in reports or in messages.</li><li>Their attendance up to that day stays, and you can put them back.</li><li>Their sign-in account and HR record do not change. An Administrator closes the account under Users.</li></ul>
            <div class="att-grid" style="margin-top:16px"><div class="form-group"><label for="xDay">Last working day</label><input class="form-control" type="date" id="xDay" name="last_day" required></div><div class="form-group is-wide"><label for="xWhy">Reason</label><input class="form-control" id="xWhy" name="reason" required maxlength="500" placeholder="For example: Contract ended"></div></div>
        </div><div class="modal-footer"><button type="button" class="btn btn-soft" onclick="closeModal('attExit')">Cancel</button> <button class="btn btn-danger"><i class="fas fa-user-slash" aria-hidden="true"></i> Remove from the list</button></div></form>
    </div></div>
    <div id="attSchedule" class="modal" role="dialog" aria-modal="true" aria-labelledby="attScheduleTitle" aria-hidden="true"><div class="modal-content"><div class="modal-header"><h3 id="attScheduleTitle">Change schedule</h3><button type="button" class="close" aria-label="Close" onclick="closeModal('attSchedule')"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="staff-attendance"><div class="modal-body"><?= $hidden('assign') ?><input type="hidden" name="users[]">
            <p><strong data-att-name></strong></p>
            <div class="att-grid"><div class="form-group"><label for="gPlan">Schedule</label><select class="form-control" id="gPlan" name="schedule_id" required><?php foreach (att_schedules($conn) as $s): ?><option value="<?= (int)$s['schedule_id'] ?>"><?= $e($s['name']) ?></option><?php endforeach; ?></select></div><div class="form-group"><label for="gFrom">From</label><input class="form-control" type="date" id="gFrom" name="from_date" required value="<?= date('Y-m-d') ?>"></div></div>
        </div><div class="modal-footer"><button type="button" class="btn btn-soft" onclick="closeModal('attSchedule')">Cancel</button> <button class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button></div></form>
    </div></div>
    <script>
    document.addEventListener('click', function (e) {
        const b = e.target.closest('[data-att-open]');
        if (!b) return;
        const box = document.getElementById(b.dataset.attOpen);
        box.querySelector('input[name="user_id"], input[name="users[]"]').value = b.dataset.user;
        box.querySelector('[data-att-name]').textContent = b.dataset.name;
        if (b.dataset.attOpen === 'attExit') document.getElementById('xDay').value = b.dataset.last;
        openModal(b.dataset.attOpen);
    });
    </script>
    <?php endif; ?>

<?php elseif ($view === 'import'): $file = $staged(); ?>
    <?php $stage = $_SESSION['att_stage'] ?? []; $ready = $file && isset($stage['mapping']); ?>
    <div class="card"><div class="card-body"><?= $steps([
        ['Upload the file', $file ? $file['name'] : 'CSV from the clock device', $file ? 'done' : 'now'],
        ['Match the columns', !$file ? 'Automatic for NGTeco files' : ($ready ? (isset($stage['auto']) ? 'Recognised automatically' : 'Chosen by you') : 'Say what each column is'), !$file ? 'wait' : ($ready ? 'done' : 'now')],
        ['Check and save', $ready ? 'Nothing is saved yet' : 'You see everything before it is saved', $ready ? 'now' : 'wait'],
    ]) ?></div></div>
    <?php if ($file): $map = $_SESSION['att_stage']['mapping']['map'] ?? att_guess($file['head']); $mapped = $_SESSION['att_stage']['mapping'] ?? null;
        $fits = isset($map['device_user']) ? att_fitting_formats($file, $map, $set['timezone']) : []; $format = $mapped['format'] ?? (in_array($set['date_format'], $fits, true) ? $set['date_format'] : ($fits[0] ?? $set['date_format'])); ?>
    <div class="card"><div class="card-header att-head"><h3>Columns, <?= number_format(count($file['rows'])) ?> rows</h3><form method="POST" action="staff-attendance"><?= $hidden('discard') ?><button class="btn btn-soft btn-sm"><i class="fas fa-xmark" aria-hidden="true"></i> Drop this file</button></form></div><div class="card-body">
        <?php if ($mapped): ?><ul class="att-pairs"><?php foreach ($mapped['map'] as $f => $i): ?><li><small><?= $e(ATT_FIELDS[$f]) ?></small><strong><?= $e($file['head'][$i] !== '' ? $file['head'][$i] : 'Column ' . ($i + 1)) ?></strong></li><?php endforeach; ?><li><small>Dates like</small><strong><?= $e(ATT_DATE_FORMATS[$mapped['format']]) ?></strong></li></ul><?php endif; ?>
        <details<?= $mapped ? '' : ' open' ?>><summary><?= $mapped ? 'Change the columns' : 'Say what each column is' ?></summary><form method="POST" action="staff-attendance" style="margin-top:12px"><?= $hidden('map') ?><div class="att-grid">
            <?php foreach (ATT_FIELDS as $f => $label): ?><div class="form-group"><label for="m<?= $f ?>"><?= $e($label) ?></label><select class="form-control" id="m<?= $f ?>" name="map[<?= $f ?>]"><option value="">Not in the file</option><?php foreach ($file['head'] as $i => $h): if (att_is_biometric($h)) { continue; } ?><option value="<?= $i ?>"<?= ($map[$f] ?? -1) === $i ? ' selected' : '' ?>><?= $e($h !== '' ? $h : 'Column ' . ($i + 1)) ?></option><?php endforeach; ?></select></div><?php endforeach; ?>
            <div class="form-group"><label for="mFormat">Date format</label><select class="form-control" id="mFormat" name="format"><?php foreach (ATT_DATE_FORMATS as $k => $example): ?><option value="<?= $e($k) ?>"<?= $format === $k ? ' selected' : '' ?>><?= $e($example) ?><?= in_array($k, $fits, true) ? ' (fits)' : '' ?></option><?php endforeach; ?></select><small class="form-hint">The example is 31 January 2027. Times are read as <?= $e($set['timezone']) ?>.</small></div>
        </div>
        <?php if (count($fits) > 1): ?><div class="alert alert-warning">More than one date format fits this file, for example day first and month first. Check the format before you go on.</div><?php endif; ?>
        <button class="btn btn-primary"><i class="fas fa-eye" aria-hidden="true"></i> <?= $mapped ? 'Check again' : 'Check the file' ?></button></form></details>
        <details style="margin-top:12px"><summary>First rows of the file</summary><div class="table-responsive"><table class="table" data-no-paginate><thead><tr><?php foreach ($file['head'] as $h): ?><th><?= $e($h) ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach (array_slice($file['rows'], 0, 5) as $r): ?><tr><?php foreach ($file['head'] as $i => $h): ?><td><?= att_is_biometric($h) ? 'not read' : $e($r[$i] ?? '') ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div></details>
    </div></div>
    <?php if ($mapped): $rows = att_parse($file, $mapped['map'], $mapped['format'], $mapped['timezone']); $sum = att_preview($conn, $file, $rows); $bad = array_filter($rows, static fn(array $r): bool => $r['state'] === 'bad'); ?>
    <div class="card"><div class="card-header"><h3>What will be saved</h3></div><div class="card-body">
        <div class="stats-grid reports-stats"><?= evs_stat_card('fa-plus', 'green', 'New punches', $sum['new']) ?><?= evs_stat_card('fa-clone', 'slate', 'Already here', $sum['known']) ?><?= evs_stat_card('fa-triangle-exclamation', 'red', 'Rows with a problem', $sum['bad']) ?><?= evs_stat_card('fa-user-slash', 'amber', 'Numbers without a staff member', count($sum['unknown'])) ?></div>
        <?php if ($sum['earlier']): ?><div class="alert alert-info">This same file was imported on <?= $e($day($sum['earlier']['uploaded_at'])) ?> by <?= $e($sum['earlier']['full_name']) ?>. Punches are never counted twice.</div><?php endif; ?>
        <?php if ($sum['first']): ?><p>Punches from <strong><?= $e(date('j M Y H:i', (int)strtotime($sum['first']))) ?></strong> to <strong><?= $e(date('j M Y H:i', (int)strtotime($sum['last']))) ?></strong>. Check that these dates are right.</p><?php endif; ?>
        <?php if ($sum['unknown']): ?><p>Numbers to match afterwards: <?= $e(implode(', ', array_map(static fn($n, $name): string => $n . ($name !== '' ? ' (' . $name . ')' : ''), array_keys(array_slice($sum['unknown'], 0, 20, true)), array_slice($sum['unknown'], 0, 20, true)))) ?><?= count($sum['unknown']) > 20 ? ' and more' : '' ?></p><?php endif; ?>
        <?php if ($bad): ?><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Line</th><th>Problem</th><th>What the line says</th></tr></thead><tbody><?php foreach (array_slice($bad, 0, 50) as $r): ?><tr><td data-label="Line"><?= $r['line'] ?></td><td data-label="Problem"><?= $e($r['message']) ?></td><td data-label="What the line says"><?= $e(implode(' | ', $r['raw'])) ?></td></tr><?php endforeach; ?></tbody></table></div><p class="form-hint">These rows are kept with the import and can be downloaded afterwards. They do not become punches.</p><?php endif; ?>
        <form method="POST" action="staff-attendance" style="margin-top:16px"><?= $hidden('commit') ?><button class="btn btn-primary"<?= $sum['events'] ? '' : ' disabled' ?>><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save <?= number_format($sum['new']) ?> new punches</button></form>
    </div></div>
    <?php endif; else: ?>
    <div class="card"><div class="card-header"><h3>Upload a file from the clock device</h3><a class="btn btn-secondary btn-sm" href="staff-attendance?template=1"><i class="fas fa-download" aria-hidden="true"></i> Sample file</a></div><div class="card-body"><form method="POST" action="staff-attendance" enctype="multipart/form-data"><?= $hidden('upload') ?><div class="att-grid"><div class="form-group"><label for="uFile">CSV file</label><input class="form-control" type="file" id="uFile" name="file" accept=".csv" required><small class="form-hint">The NGTeco Timecard Report works as it is, and so does a plain list of punches. CSV, up to <?= ATT_MAX_BYTES / 1048576 ?> MB. Do not include fingerprint or face data.</small></div><div class="form-group"><label for="uEnc">Letters look wrong?</label><select class="form-control" id="uEnc" name="encoding"><option value="auto">Find out automatically</option><option value="Windows-1252">Windows (older Excel files)</option></select></div></div><button class="btn btn-primary"><i class="fas fa-upload" aria-hidden="true"></i> Upload and check</button></form></div></div>
    <?php endif; $imports = hr_rows($conn, 'SELECT i.*, u.full_name, x.full_name AS remover FROM att_imports i LEFT JOIN users u ON u.user_id = i.uploaded_by LEFT JOIN users x ON x.user_id = i.removed_by ORDER BY i.import_id DESC LIMIT 200'); ?>
    <div class="card"><div class="card-header"><h3>Uploaded files</h3></div><div class="card-body"><?php if (!$imports): ?><div class="empty-state"><i class="fas fa-file-arrow-up" aria-hidden="true"></i><p>Nothing was imported yet.</p></div><?php else: ?><div class="table-responsive"><table class="table table-stack"><thead><tr><th>File</th><th>Punches from and to</th><th class="att-num">Rows</th><th class="att-num">New</th><th class="att-num">Already here</th><th class="att-num">Problems</th><th>Status</th><th>Actions</th></tr></thead><tbody><?php foreach ($imports as $i): $span = $i['first_at'] ? $day($i['first_at']) . ' to ' . $day($i['last_at']) : '-'; ?><tr<?= $i['removed_at'] ? ' class="att-gone"' : '' ?>><td data-label="File"><strong><?= $e($i['file_name']) ?></strong><div class="cell-muted"><?= $e($i['full_name']) ?>, <?= $e(date('j M Y H:i', (int)strtotime($i['uploaded_at']))) ?></div></td><td data-label="Punches from and to"><?= $e($span) ?></td><td data-label="Rows" class="att-num"><?= (int)$i['rows_total'] ?></td><td data-label="New" class="att-num"><?= (int)$i['events_new'] ?></td><td data-label="Already here" class="att-num"><?= (int)$i['events_known'] ?></td><td data-label="Problems" class="att-num"><?= $i['rows_bad'] ? '<a href="staff-attendance?errors=' . (int)$i['import_id'] . '">' . (int)$i['rows_bad'] . ' <i class="fas fa-download" aria-hidden="true"></i></a>' : '0' ?></td>
        <td data-label="Status"><?php if ($i['removed_at']): ?><span class="badge badge-secondary">Removed</span><div class="cell-muted"><?= $e($i['remover']) ?>, <?= $e($day($i['removed_at'])) ?>. <?= $e($i['removed_reason']) ?></div><?php else: ?><span class="badge badge-success">In use</span><?php endif; ?></td>
        <td data-label="Actions"><?php if (att_can_remove_import($conn, $uid, $i)): ?><button type="button" class="btn btn-soft btn-sm" data-att-remove="<?= (int)$i['import_id'] ?>" data-file="<?= $e($i['file_name']) ?>" data-about="<?= $e(number_format((int)$i['events_new']) . ' punches, ' . $span) ?>" data-reports="<?= $e(implode(', ', att_reports_over($conn, $i['first_at'], $i['last_at']))) ?>"><i class="fas fa-trash" aria-hidden="true"></i> Remove this file</button><?php elseif (!$i['removed_at']): ?><span class="cell-muted">HR can remove it</span><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>

    <div id="attRemove" class="modal" role="dialog" aria-modal="true" aria-labelledby="attRemoveTitle" aria-hidden="true"><div class="modal-content"><div class="modal-header"><h3 id="attRemoveTitle">Remove an uploaded file</h3><button type="button" class="close" aria-label="Close" onclick="closeModal('attRemove')"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="staff-attendance"><div class="modal-body"><?= $hidden('remove_import') ?><input type="hidden" name="id" id="attRemoveId">
            <p><strong id="attRemoveFile"></strong><br><span class="cell-muted" id="attRemoveAbout"></span></p>
            <ul class="att-list"><li>The punches from this file leave the attendance figures. Punches that another uploaded file also holds stay.</li><li>Corrections, confirmed absences and matched numbers stay as they are.</li><li>The upload stays in this list as removed, and you can upload the file again.</li></ul>
            <div class="alert alert-warning" id="attRemoveReports" style="margin:14px 0 0"><span></span></div>
            <div class="form-group" style="margin:16px 0 0"><label for="attRemoveWhy">Why is it removed?</label><input class="form-control" id="attRemoveWhy" name="reason" required maxlength="500" placeholder="For example: Wrong month was exported"></div>
        </div><div class="modal-footer"><button type="button" class="btn btn-soft" onclick="closeModal('attRemove')">Keep it</button> <button class="btn btn-danger"><i class="fas fa-trash" aria-hidden="true"></i> Remove file</button></div></form>
    </div></div>
    <script>
    document.addEventListener('click', function (e) {
        const b = e.target.closest('[data-att-remove]');
        if (!b) return;
        document.getElementById('attRemoveId').value = b.dataset.attRemove;
        document.getElementById('attRemoveFile').textContent = b.dataset.file;
        document.getElementById('attRemoveAbout').textContent = b.dataset.about;
        const note = document.getElementById('attRemoveReports');
        note.style.display = b.dataset.reports ? '' : 'none';
        note.firstElementChild.textContent = 'Already verified with these times: ' + b.dataset.reports + '. Those reports stay, and have to be verified again.';
        openModal('attRemove');
    });
    </script>

<?php elseif ($view === 'people'): $people = hr_rows($conn, 'SELECT p.*, (SELECT u.full_name FROM users u WHERE u.user_id = p.user_id) AS owner, (SELECT MAX(e.event_at) FROM att_events e WHERE e.device_user = p.device_user) AS last_at FROM att_people p ORDER BY (p.user_id IS NULL AND p.is_ignored = 0) DESC, p.device_user'); $users = hr_staff_users($conn); $known = array_map('intval', array_column($users, 'user_id')); ?>
    <div class="card"><div class="card-body"><p>Choose who each number on the device belongs to. The name from the device is only a hint, because names can be the same or spelled differently. Changing a number changes the attendance of both people.</p>
    <?php if (!$people): ?><div class="empty-state"><i class="fas fa-id-badge" aria-hidden="true"></i><p>Numbers appear here after the first import.</p></div><?php else: ?><form method="POST" action="staff-attendance"><?= $hidden('people') ?><div class="table-responsive"><table class="table table-stack" data-page-size="100"><thead><tr><th>Number</th><th>Name on the device</th><th>Last punch</th><th>Staff member</th></tr></thead><tbody><?php foreach ($people as $p): ?><tr><td data-label="Number"><?= $e($p['device_user']) ?></td><td data-label="Name on the device"><?= $e($p['seen_name']) ?: '-' ?></td><td data-label="Last punch"><?= $e($day($p['last_at'])) ?></td><td data-label="Staff member"><select class="form-control" name="person[<?= $e($p['device_user']) ?>]" aria-label="Staff member for number <?= $e($p['device_user']) ?>"><option value="0">Not matched yet</option><option value="-1"<?= $p['is_ignored'] ? ' selected' : '' ?>>Not a staff member</option><?php foreach ($users as $u): ?><option value="<?= (int)$u['user_id'] ?>"<?= (int)$p['user_id'] === (int)$u['user_id'] ? ' selected' : '' ?>><?= $e($u['full_name']) ?></option><?php endforeach; ?><?php if ($p['user_id'] && !in_array((int)$p['user_id'], $known, true)): ?><option value="<?= (int)$p['user_id'] ?>" selected><?= $e($p['owner']) ?> (left)</option><?php endif; ?></select></td></tr><?php endforeach; ?></tbody></table></div><button class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button></form><?php endif; ?></div></div>

<?php elseif ($view === 'corrections'): $open = hr_rows($conn, "SELECT c.*, u.full_name, d.full_name AS decider FROM att_corrections c LEFT JOIN users u ON u.user_id = c.user_id LEFT JOIN users d ON d.user_id = c.decided_by ORDER BY (c.status = 'Pending') DESC, c.correction_id DESC LIMIT 300"); ?>
    <div class="page-stack" data-tab-group="attendance-corrections">
    <?php foreach (['Waiting' => true, 'Decided' => false] as $tab => $waits): $part = array_filter($open, static fn(array $c): bool => ($c['status'] === 'Pending') === $waits); ?>
    <div class="card" data-tab-name="<?= $tab ?> (<?= count($part) ?>)"><div class="card-body"><?php if (!$part): ?><div class="empty-state"><i class="fas <?= $waits ? 'fa-circle-check' : 'fa-pen-to-square' ?>" aria-hidden="true"></i><p><?= $waits ? 'Nothing is waiting for a decision.' : 'No corrections yet.' ?></p></div><?php else: ?><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Staff</th><th>Day</th><th>Correction</th><th>Reason</th><th>Decision</th></tr></thead><tbody><?php foreach ($part as $c): ?><tr><td data-label="Staff"><a href="staff-attendance?user=<?= (int)$c['user_id'] ?>&amp;date=<?= $e($c['work_date']) ?>"><?= $e($c['full_name']) ?></a></td><td data-label="Day"><?= $e($day($c['work_date'])) ?></td><td data-label="Correction"><?= $e(['in' => 'Clock in ', 'out' => 'Clock out ', 'day' => '', 'remove' => 'Punch left out'][$c['kind']] . $c['value']) ?></td><td data-label="Reason"><?= $e($c['reason']) ?></td><td data-label="Decision"><?php if ($c['status'] !== 'Pending'): ?><span class="badge <?= $c['status'] === 'Accepted' ? 'badge-success' : 'badge-danger' ?>"><?= $e($c['status']) ?></span> by <?= $e($c['decider']) ?><div class="cell-muted"><?= $e($c['decision_note']) ?></div><?php elseif ((int)$c['user_id'] === $uid): ?>Someone else in HR has to decide this<?php else: ?><form method="POST" action="staff-attendance"><?= $hidden('decide', ['id' => (int)$c['correction_id']]) ?><input class="form-control" name="note" maxlength="1000" aria-label="Note" placeholder="Note, needed to refuse"><div style="margin-top:6px"><button class="btn btn-primary btn-sm" name="decision" value="accept">Accept</button> <button class="btn btn-soft btn-sm" name="decision" value="refuse">Refuse</button></div></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>
    <?php endforeach; ?></div>

<?php elseif ($view === 'messages'): $list = hr_rows($conn, 'SELECT a.*, u.full_name, r.period_type, r.period_start, r.version FROM att_advisories a JOIN att_reports r ON r.report_id = a.report_id LEFT JOIN users u ON u.user_id = a.user_id ORDER BY a.advisory_id DESC LIMIT 500'); ?>
    <?php if ($list): $n = static fn(callable $f): int => count(array_filter($list, $f)); ?><div class="stats-grid reports-stats">
        <?= evs_stat_card('fa-envelope', 'blue', 'Messages', count($list)) ?>
        <?= evs_stat_card('fa-envelope-open', 'green', 'Read', $n(static fn(array $a): bool => $a['read_at'] !== null)) ?>
        <?= evs_stat_card('fa-triangle-exclamation', 'red', 'Not delivered', $n(static fn(array $a): bool => in_array('Failed', [$a['bell_state'], $a['email_state']], true))) ?>
    </div><?php endif; $mail = ['Sent' => 'badge-success', 'Failed' => 'badge-danger', 'Waiting' => 'badge-warning']; ?>
    <div class="card"><div class="card-body"><?php if (!$list): ?><div class="empty-state"><i class="fas fa-envelope" aria-hidden="true"></i><p>Advisories appear here after a verified report is released.</p></div><?php else: ?><div class="table-responsive"><table class="table table-stack"><thead><tr><th>Staff</th><th>Period</th><th>Message</th><th>In the system</th><th>Email</th><th>Read</th><th></th></tr></thead><tbody><?php foreach ($list as $a): ?><tr><td data-label="Staff"><?= $e($a['full_name']) ?></td><td data-label="Period"><?= $e(att_period($conn, $a['period_type'], $a['period_start'])['label']) ?><div class="cell-muted">Version <?= (int)$a['version'] ?></div></td><td data-label="Message"><details><summary><?= $e($a['kind']) ?>, <?= $e(att_percent((int)$a['credited'], (int)$a['eligible'])) ?>%</summary><p class="att-body"><?= $e($a['body']) ?></p></details></td><td data-label="In the system"><span class="badge <?= $mail[$a['bell_state']] ?? 'badge-secondary' ?>"><?= $e($a['bell_state']) ?></span></td><td data-label="Email"><span class="badge <?= $mail[$a['email_state']] ?? 'badge-secondary' ?>"><?= $e($a['email_state']) ?></span><div class="cell-muted"><?= $a['tries'] > 1 ? (int)$a['tries'] . ' tries' : '' ?></div></td><td data-label="Read"><?= $e($day($a['read_at'])) ?></td><td><?php if (in_array('Failed', [$a['bell_state'], $a['email_state']], true) || in_array('Waiting', [$a['bell_state'], $a['email_state']], true)): ?><form method="POST" action="staff-attendance"><?= $hidden('resend', ['id' => (int)$a['report_id']]) ?><button class="btn btn-secondary btn-sm">Try again</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>

<?php elseif ($view === 'settings'): $schedules = att_schedules($conn); $users = hr_staff_users($conn); $names = ['1' => 'Mon', '2' => 'Tue', '3' => 'Wed', '4' => 'Thu', '5' => 'Fri', '6' => 'Sat', '7' => 'Sun'];
    $given = hr_rows($conn, 'SELECT a.*, u.full_name, s.name FROM att_assignments a JOIN users u ON u.user_id = a.user_id JOIN att_schedules s ON s.schedule_id = a.schedule_id ORDER BY u.full_name, a.from_date'); ?>
    <?php if ($set['policy_confirmed'] === ''): ?><div class="alert alert-warning">These rules are proposals. Management and HR have to agree them, and then HR confirms them here. Reports cannot be verified before that.</div><?php else: ?><div class="alert alert-success">Policy confirmed on <?= $e($set['policy_confirmed']) ?>.</div><?php endif; ?>
    <div class="page-stack" data-tab-group="attendance-settings">
    <div class="card" data-tab-name="Policy"><div class="card-body"><form method="POST" action="staff-attendance"><?= $hidden('settings') ?><div class="att-grid">
        <div class="form-group"><label for="pTarget">Target (%)</label><input class="form-control" type="number" min="1" max="100" id="pTarget" name="target" value="<?= $e($set['target']) ?>"><small class="form-hint">Exactly this percentage passes.</small></div>
        <div class="form-group"><label for="pPair">Hours are worked out from</label><select class="form-control" id="pPair" name="pairing"><option value="first_last">First in to last out</option><option value="pairs"<?= $set['pairing'] === 'pairs' ? ' selected' : '' ?>>Every in and out, several times a day</option></select></div>
        <div class="form-group"><label for="pRepeat">Repeated punches within (minutes)</label><input class="form-control" type="number" min="0" max="60" id="pRepeat" name="repeat_minutes" value="<?= $e($set['repeat_minutes']) ?>"><small class="form-hint">Counted once.</small></div>
        <div class="form-group"><label for="pBreak">The lunch break</label><select class="form-control" id="pBreak" name="count_break"><option value="1">Is part of the working day</option><option value="0"<?= $set['count_break'] === '0' ? ' selected' : '' ?>>Is taken off the hours</option></select><small class="form-hint">If you change this, change the minutes for a full day under Schedules too.</small></div>
        <div class="form-group"><label for="pShort">Minutes a full day may be short</label><input class="form-control" type="number" min="0" max="60" id="pShort" name="short_minutes" value="<?= $e($set['short_minutes']) ?>"><small class="form-hint">The day still counts as attended. Extra hours do not start earlier. 0 turns it off.</small></div>
        <div class="form-group"><label for="pLong">A long day is, in hours</label><input class="form-control" type="number" min="0" max="24" id="pLong" name="long_hours" value="<?= $e($set['long_hours']) ?>"><small class="form-hint">Only adds a comment and advice. 0 turns it off.</small></div>
        <div class="form-group"><label for="pLeave">Days on approved leave</label><select class="form-control" id="pLeave" name="leave_treatment"><option value="out">Left out of the percentage</option><option value="credit"<?= $set['leave_treatment'] === 'credit' ? ' selected' : '' ?>>Counted as attended</option></select></div>
        <div class="form-group"><label for="pWeek">The week starts on</label><select class="form-control" id="pWeek" name="week_start"><option value="1">Monday</option><option value="7"<?= $set['week_start'] === '7' ? ' selected' : '' ?>>Sunday</option></select></div>
        <div class="form-group"><label for="pZone">Time zone of the device</label><input class="form-control" id="pZone" name="timezone" value="<?= $e($set['timezone']) ?>" placeholder="Africa/Kampala"></div>
        <div class="form-group is-wide"><label style="font-weight:400"><input type="checkbox" name="send_email" value="1"<?= $set['send_email'] === '1' ? ' checked' : '' ?>> Send advisories by email too</label><br><label style="font-weight:400"><input type="checkbox" name="confirm" value="1"> HR and management have agreed these rules and the schedules</label></div>
        </div><button class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save policy</button></form></div></div>
    <?php foreach ($schedules + [0 => ['schedule_id' => 0, 'name' => '', 'workdays' => '1,2,3,4,5', 'start_time' => '08:00:00', 'end_time' => '17:00:00', 'break_minutes' => 60, 'grace_minutes' => 15, 'min_minutes' => 540, 'is_flexible' => 0, 'is_default' => 0]] as $s): $n = (int)$s['schedule_id']; ?>
    <div class="card" data-tab-name="Schedules"><div class="card-header"><h3><?= $n ? $e($s['name']) . ($s['is_default'] ? ' (for everyone without another one)' : '') : 'Add a schedule' ?></h3></div><div class="card-body"><form method="POST" action="staff-attendance"><?= $hidden('schedule', ['schedule_id' => $n]) ?><div class="att-grid">
        <div class="form-group"><label for="n<?= $n ?>">Name</label><input class="form-control" id="n<?= $n ?>" name="name" required maxlength="100" value="<?= $e($s['name']) ?>" placeholder="For example: Night guard"></div><div class="form-group"><label for="s<?= $n ?>">Start</label><input class="form-control" type="time" id="s<?= $n ?>" name="start_time" required value="<?= substr($s['start_time'], 0, 5) ?>"></div><div class="form-group"><label for="t<?= $n ?>">End</label><input class="form-control" type="time" id="t<?= $n ?>" name="end_time" required value="<?= substr($s['end_time'], 0, 5) ?>"><small class="form-hint">Earlier than the start means the next morning.</small></div><div class="form-group"><label for="b<?= $n ?>">Break (minutes)</label><input class="form-control" type="number" min="0" id="b<?= $n ?>" name="break_minutes" value="<?= (int)$s['break_minutes'] ?>"></div><div class="form-group"><label for="g<?= $n ?>">Minutes allowed before late</label><input class="form-control" type="number" min="0" id="g<?= $n ?>" name="grace_minutes" value="<?= (int)$s['grace_minutes'] ?>"></div><div class="form-group"><label for="w<?= $n ?>">Least minutes for a full day</label><input class="form-control" type="number" min="0" id="w<?= $n ?>" name="min_minutes" value="<?= (int)$s['min_minutes'] ?>"><small class="form-hint">540 is 9 hours<?= $set['count_break'] === '1' ? ', with the break' : '. The break does not count, see Policy' ?>. More than this is shown as extra hours.</small></div>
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
