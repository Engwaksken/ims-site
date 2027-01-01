<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Staff time and attendance (clock exports from NGTeco devices)
|--------------------------------------------------------------------------
| Not the same as event attendance (attendance-import.php).
|
| 1. Import: a CSV is mapped, previewed and saved. Only staff number, name,
|    time, in/out and device are read; any other column (fingerprint or face
|    data included) is never stored. The same punch is stored once, however
|    often a file is uploaded.
| 2. Matching: each device number belongs to one staff member, chosen by HR or
|    IT. Names are only shown to help, never matched automatically.
| 3. Days: att_compute() works every day out from the punches, the schedule,
|    public holidays, approved leave and the day records HR makes. A day with
|    missing evidence is "unresolved", never absent by itself.
| 4. Reports: HR verifies a week or month. That saves a version that does not
|    change. Later changes make a new version.
| 5. Advisories: after HR releases a verified report, staff strictly below the
|    target get one message per report version. No other consequence.
|
| Attendance % = credited days / eligible scheduled days. Comparisons use whole
| numbers (credited * 100 < target * eligible), so nothing is rounded first.
|
| Page: staff-attendance.php. Migration: 2027_01_01_staff_attendance.sql.
*/

require_once __DIR__ . '/hr.php';
require_once __DIR__ . '/leave.php';

const ATT_MAX_ROWS = 20000;
const ATT_MAX_BYTES = 8 * 1024 * 1024;
const ATT_FIELDS = ['device_user' => 'Staff number on the device', 'name' => 'Name (only to check)', 'timestamp' => 'Date and time together', 'date' => 'Date', 'time' => 'Time', 'type' => 'In or out', 'device' => 'Device or place', 'first_in' => 'First in (daily file)', 'last_out' => 'Last out (daily file)'];
const ATT_DATE_FORMATS = ['Y-m-d' => '2027-01-31', 'd/m/Y' => '31/01/2027', 'm/d/Y' => '01/31/2027', 'd-m-Y' => '31-01-2027', 'm-d-Y' => '01-31-2027', 'Y/m/d' => '2027/01/31', 'd.m.Y' => '31.01.2027', 'd/m/y' => '31/01/27', 'm/d/y' => '01/31/27', 'd M Y' => '31 Jan 2027', 'd-M-Y' => '31-Jan-2027'];
const ATT_TIME_FORMATS = ['H:i:s', 'H:i', 'G:i:s', 'G:i', 'h:i:s A', 'h:i A', 'g:i:s A', 'g:i A', 'h:iA', 'g:iA'];
/** Day records HR can make. 'out' days leave the calculation; 'absent' counts as not attended. */
const ATT_DAY_KINDS = ['Fieldwork' => 'out', 'Official travel' => 'out', 'Training' => 'out', 'Approved absence' => 'out', 'Device problem, worked' => 'credit', 'Absent' => 'absent'];
const ATT_DEFAULTS = ['target' => '80', 'pairing' => 'first_last', 'repeat_minutes' => '2', 'leave_treatment' => 'out', 'week_start' => '1', 'date_format' => 'd/m/Y', 'encoding' => 'auto', 'timezone' => 'Africa/Kampala', 'send_email' => '1', 'long_hours' => '12', 'short_minutes' => '15', 'count_break' => '1', 'policy_confirmed' => ''];
const ATT_ADVICE = "Dear {name},\n\nYour verified attendance for {period} was {percent}%, below the minimum target of {target}%. Please improve your punctuality, consistent clocking in/out and time management.{facts}\n\nIf any records relate to approved leave, fieldwork or device issues, contact HR for verification. You can also ask for a correction under My Attendance.\n\nThank you for your commitment to improvement.";

/* ======================================================================
 | Access
 * ==================================================================== */

/** Upload device files and match device numbers to staff. */
function att_can_import(): bool
{
    return ims_allowed('attendance.import', ['Administrator', 'HR', 'IT Officer'], 'Upload clock device files and match device numbers to staff');
}

/** Correct days, verify reports, release advisories, change the policy. */
function att_can_manage(): bool
{
    return ims_allowed('attendance.manage', ['Administrator', 'HR'], 'Correct attendance, verify reports and send advisories');
}

/** See everybody's attendance. Supervisors see their own team without this. */
function att_can_view_all(): bool
{
    return att_can_manage() || ims_allowed('attendance.view_all', ['Administrator', 'HR', 'Executive Director'], 'See the attendance of all staff');
}

/** User ids whose attendance this person may see; null means everybody. */
function att_scope(mysqli $conn, int $uid): ?array
{
    return att_can_view_all() ? null : leave_reports_of($conn, $uid);
}

function att_can_view(mysqli $conn, int $uid, int $userId): bool
{
    $scope = att_scope($conn, $uid);
    return $uid > 0 && ($uid === $userId || $scope === null || in_array($userId, $scope, true));
}

/* ======================================================================
 | Schema, settings, log
 * ==================================================================== */

function att_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    if (!leave_ensure_schema($conn)) {
        return $ready = false;
    }
    $end = ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    try {
        foreach ([
            "CREATE TABLE IF NOT EXISTS att_settings (setting_key VARCHAR(40) NOT NULL PRIMARY KEY, setting_value VARCHAR(255) NOT NULL DEFAULT '' $end",
            "CREATE TABLE IF NOT EXISTS att_log (
                log_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, about_user_id INT NULL, action VARCHAR(60) NOT NULL, old_value TEXT NULL, new_value TEXT NULL, reason VARCHAR(1000) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_att_log_about (about_user_id), KEY idx_att_log_action (action) $end",
            "CREATE TABLE IF NOT EXISTS att_schedules (
                schedule_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, workdays VARCHAR(20) NOT NULL DEFAULT '1,2,3,4,5', start_time TIME NOT NULL DEFAULT '08:00:00', end_time TIME NOT NULL DEFAULT '17:00:00' COMMENT 'before the start = ends the next day',
                break_minutes SMALLINT NOT NULL DEFAULT 60, grace_minutes SMALLINT NOT NULL DEFAULT 15, min_minutes SMALLINT NOT NULL DEFAULT 540 COMMENT 'worked time needed for the day to count', is_flexible TINYINT(1) NOT NULL DEFAULT 0, is_default TINYINT(1) NOT NULL DEFAULT 0,
                UNIQUE KEY uq_att_schedule_name (name) $end",
            "CREATE TABLE IF NOT EXISTS att_assignments (
                user_id INT NOT NULL, from_date DATE NOT NULL, schedule_id INT UNSIGNED NOT NULL, PRIMARY KEY (user_id, from_date), CONSTRAINT fk_att_assign_schedule FOREIGN KEY (schedule_id) REFERENCES att_schedules (schedule_id) $end",
            "CREATE TABLE IF NOT EXISTS att_people (
                device_user VARCHAR(64) NOT NULL PRIMARY KEY, seen_name VARCHAR(200) NOT NULL DEFAULT '', user_id INT NULL, is_ignored TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'visitor or test number', mapped_by INT NULL, mapped_at DATETIME NULL, KEY idx_att_people_user (user_id) $end",
            "CREATE TABLE IF NOT EXISTS att_imports (
                import_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, file_name VARCHAR(255) NOT NULL, sha256 CHAR(64) NOT NULL, mapping TEXT NOT NULL, rows_total INT NOT NULL DEFAULT 0, events_new INT NOT NULL DEFAULT 0, events_known INT NOT NULL DEFAULT 0, rows_bad INT NOT NULL DEFAULT 0,
                first_at DATETIME NULL, last_at DATETIME NULL, uploaded_by INT NOT NULL, uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                removed_by INT NULL, removed_at DATETIME NULL, removed_reason VARCHAR(500) NOT NULL DEFAULT '', KEY idx_att_import_hash (sha256) $end",
            "CREATE TABLE IF NOT EXISTS att_raw (
                raw_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, import_id INT UNSIGNED NOT NULL, line_no INT NOT NULL, raw_values TEXT NOT NULL COMMENT 'the mapped columns as they were in the file', state VARCHAR(10) NOT NULL COMMENT 'ok, known, bad', message VARCHAR(255) NOT NULL DEFAULT '',
                KEY idx_att_raw_import (import_id, state), CONSTRAINT fk_att_raw_import FOREIGN KEY (import_id) REFERENCES att_imports (import_id) $end",
            "CREATE TABLE IF NOT EXISTS att_events (
                event_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, device_user VARCHAR(64) NULL, user_id INT NULL COMMENT 'only for a correction; device punches go through att_people', event_at DATETIME NOT NULL, event_type VARCHAR(3) NOT NULL DEFAULT '', device VARCHAR(100) NOT NULL DEFAULT '',
                event_key CHAR(64) NOT NULL COMMENT 'the same punch always has the same key', import_id INT UNSIGNED NULL, correction_id INT UNSIGNED NULL, voided_by INT NULL, voided_at DATETIME NULL, void_reason VARCHAR(500) NOT NULL DEFAULT '',
                UNIQUE KEY uq_att_event (event_key), KEY idx_att_event_device (device_user, event_at), KEY idx_att_event_user (user_id, event_at), CONSTRAINT fk_att_event_import FOREIGN KEY (import_id) REFERENCES att_imports (import_id) $end",
            "CREATE TABLE IF NOT EXISTS att_days (
                day_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, work_date DATE NOT NULL, kind VARCHAR(40) NOT NULL, reason VARCHAR(500) NOT NULL, created_by INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_att_day (user_id, work_date) $end",
            "CREATE TABLE IF NOT EXISTS att_exits (
                user_id INT NOT NULL PRIMARY KEY, last_day DATE NOT NULL, reason VARCHAR(500) NOT NULL DEFAULT '', set_by INT NOT NULL, set_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP $end",
            "CREATE TABLE IF NOT EXISTS att_corrections (
                correction_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, work_date DATE NOT NULL, kind VARCHAR(20) NOT NULL COMMENT 'in, out, day, remove, other', value VARCHAR(60) NOT NULL DEFAULT '', event_id INT UNSIGNED NULL, reason VARCHAR(1000) NOT NULL,
                status VARCHAR(12) NOT NULL DEFAULT 'Pending', requested_by INT NOT NULL, requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, decided_by INT NULL, decided_at DATETIME NULL, decision_note VARCHAR(1000) NOT NULL DEFAULT '', KEY idx_att_correction (status), KEY idx_att_correction_user (user_id, work_date) $end",
            "CREATE TABLE IF NOT EXISTS att_reports (
                report_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, period_type VARCHAR(5) NOT NULL, period_start DATE NOT NULL, period_end DATE NOT NULL, version INT NOT NULL, previous_id INT UNSIGNED NULL, policy TEXT NOT NULL, verified_by INT NOT NULL, verified_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                released_by INT NULL, released_at DATETIME NULL, note VARCHAR(1000) NOT NULL DEFAULT '', UNIQUE KEY uq_att_report (period_type, period_start, version) $end",
            "CREATE TABLE IF NOT EXISTS att_report_rows (
                report_id INT UNSIGNED NOT NULL, user_id INT NOT NULL, staff_name VARCHAR(200) NOT NULL, department VARCHAR(150) NOT NULL DEFAULT '', scheduled INT NOT NULL, eligible INT NOT NULL, credited INT NOT NULL, excused INT NOT NULL, unresolved INT NOT NULL, absent INT NOT NULL, short_days INT NOT NULL,
                late INT NOT NULL, early INT NOT NULL, missing INT NOT NULL, minutes INT NOT NULL, state VARCHAR(20) NOT NULL, PRIMARY KEY (report_id, user_id), KEY idx_att_row_user (user_id), CONSTRAINT fk_att_row_report FOREIGN KEY (report_id) REFERENCES att_reports (report_id) $end",
            "CREATE TABLE IF NOT EXISTS att_advisories (
                advisory_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, report_id INT UNSIGNED NOT NULL, user_id INT NOT NULL, kind VARCHAR(12) NOT NULL DEFAULT 'Advice' COMMENT 'Advice, Correction, Withdrawal', previous_id INT UNSIGNED NULL, credited INT NOT NULL, eligible INT NOT NULL, body TEXT NOT NULL,
                bell_state VARCHAR(10) NOT NULL DEFAULT 'Waiting', email_state VARCHAR(10) NOT NULL DEFAULT 'Waiting', tries TINYINT NOT NULL DEFAULT 0, sent_at DATETIME NULL, read_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_att_advisory (report_id, user_id), KEY idx_att_advisory_user (user_id), CONSTRAINT fk_att_advisory_report FOREIGN KEY (report_id) REFERENCES att_reports (report_id) $end",
            "INSERT INTO att_schedules (name, is_default) SELECT 'Office hours (proposed)', 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM att_schedules)",
        ] as $sql) {
            if (!$conn->query($sql)) {
                throw new RuntimeException($conn->error);
            }
        }
        // Added after the first version of the table.
        if (!$conn->query("SHOW COLUMNS FROM att_imports LIKE 'removed_at'")?->fetch_row()
            && !$conn->query("ALTER TABLE att_imports ADD COLUMN removed_by INT NULL AFTER uploaded_at, ADD COLUMN removed_at DATETIME NULL AFTER removed_by, ADD COLUMN removed_reason VARCHAR(500) NOT NULL DEFAULT '' AFTER removed_at")) {
            throw new RuntimeException($conn->error);
        }
        att_full_day($conn);
        return $ready = true;
    } catch (Throwable $e) {
        error_log('[staff-attendance] schema: ' . $e->getMessage());
        return $ready = false;
    }
}

/**
 * A full day is 9 hours with the lunch break, 08:00 to 17:00. Once, schedules still on an earlier proposal move up
 * where the day is long enough, and HR confirms the policy again: 4 hours to 8 without the break
 * (2027_01_02_attendance_eight_hours.sql), then 8 to 9 with it (2027_01_03_attendance_nine_hours.sql).
 */
function att_full_day(mysqli $conn): void
{
    $length = 'MOD(TIME_TO_SEC(end_time) - TIME_TO_SEC(start_time) + 86400, 86400) / 60';
    $done = (int)($conn->query("SELECT setting_value FROM att_settings WHERE setting_key = 'full_day_minutes'")?->fetch_row()[0] ?? 0);
    if ($done >= 540) {
        return;
    }
    $changed = 0;
    if ($done === 0) {
        $conn->query("UPDATE att_schedules SET min_minutes = 480 WHERE min_minutes = 240 AND $length - break_minutes >= 480");
        $changed = $conn->affected_rows;
    }
    $conn->query("UPDATE att_schedules SET min_minutes = 540 WHERE min_minutes = 480 AND $length >= 540");
    if ($changed + $conn->affected_rows > 0) {
        $conn->query("UPDATE att_settings SET setting_value = '' WHERE setting_key = 'policy_confirmed'");
    }
    $conn->query("INSERT INTO att_settings (setting_key, setting_value) VALUES ('full_day_minutes', '540') ON DUPLICATE KEY UPDATE setting_value = '540'");
}

/** @return array<string,string> */
function att_settings(mysqli $conn, bool $fresh = false): array
{
    static $cache = null;
    if ($cache === null || $fresh) {
        $cache = array_column(hr_rows($conn, 'SELECT setting_key, setting_value FROM att_settings'), 'setting_value', 'setting_key') + ATT_DEFAULTS;
    }
    return $cache;
}

function att_log(mysqli $conn, int $uid, string $action, ?int $about = null, mixed $old = null, mixed $new = null, string $reason = ''): void
{
    $text = static fn(mixed $v): ?string => $v === null ? null : (is_scalar($v) ? (string)$v : (string)json_encode($v, JSON_UNESCAPED_UNICODE));
    if (hr_exec($conn, 'INSERT INTO att_log (user_id, about_user_id, action, old_value, new_value, reason) VALUES (?, ?, ?, ?, ?, ?)', 'iissss', [$uid, $about, $action, $text($old), $text($new), mb_substr($reason, 0, 1000)]) === false) {
        throw new RuntimeException('log not written');
    }
}

/** Save the policy. Any change takes HR's confirmation away until it is ticked again. */
function att_save_settings(mysqli $conn, int $uid, array $post): array
{
    $old = att_settings($conn);
    $tz = (string)($post['timezone'] ?? '');
    $new = [
        'target' => (string)max(1, min(100, (int)($post['target'] ?? 80))),
        'pairing' => ($post['pairing'] ?? '') === 'pairs' ? 'pairs' : 'first_last',
        'repeat_minutes' => (string)max(0, min(60, (int)($post['repeat_minutes'] ?? 2))),
        'leave_treatment' => ($post['leave_treatment'] ?? '') === 'credit' ? 'credit' : 'out',
        'count_break' => ($post['count_break'] ?? $old['count_break']) === '0' ? '0' : '1',
        'week_start' => ($post['week_start'] ?? '') === '7' ? '7' : '1',
        'timezone' => in_array($tz, DateTimeZone::listIdentifiers(), true) ? $tz : $old['timezone'],
        'send_email' => empty($post['send_email']) ? '0' : '1',
        'long_hours' => (string)max(0, min(24, (int)($post['long_hours'] ?? $old['long_hours']))),
        'short_minutes' => (string)max(0, min(60, (int)($post['short_minutes'] ?? $old['short_minutes']))),
    ];
    $changed = array_diff_assoc($new, array_intersect_key($old, $new));
    $new['policy_confirmed'] = !empty($post['confirm']) ? date('Y-m-d H:i') . ' by ' . att_name($conn, $uid) : ($changed ? '' : $old['policy_confirmed']);
    foreach ($new as $k => $v) {
        hr_exec($conn, 'INSERT INTO att_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)', 'ss', [$k, $v]);
    }
    att_log($conn, $uid, 'Policy changed', null, $old, $new);
    att_settings($conn, true);
    return hr_result(true, 'Attendance policy saved.' . ($new['policy_confirmed'] === '' ? ' Confirm it before you verify reports.' : ''));
}

function att_name(mysqli $conn, int $uid): string
{
    return (string)(hr_row($conn, 'SELECT full_name FROM users WHERE user_id = ?', 'i', [$uid])['full_name'] ?? 'Someone');
}

/* ======================================================================
 | Schedules
 * ==================================================================== */

/** @return array<int,array> schedule_id => schedule */
function att_schedules(mysqli $conn): array
{
    return array_column(hr_rows($conn, 'SELECT * FROM att_schedules ORDER BY is_default DESC, name'), null, 'schedule_id');
}

function att_save_schedule(mysqli $conn, int $uid, array $post): array
{
    $id = (int)($post['schedule_id'] ?? 0);
    $none = !empty($post['no_clock']);
    $days = $none ? [] : array_values(array_intersect(['1', '2', '3', '4', '5', '6', '7'], array_map('strval', (array)($post['workdays'] ?? []))));
    $name = mb_substr(trim((string)($post['name'] ?? '')), 0, 100);
    $time = static fn(string $k): ?string => preg_match('/^([01]\d|2[0-3]):[0-5]\d/', (string)($post[$k] ?? ''), $m) ? $m[0] . ':00' : null;
    $n = static fn(string $k, int $max): int => max(0, min($max, (int)($post[$k] ?? 0)));
    if ($none && !empty($post['is_default'])) {
        return hr_result(false, 'The schedule for everyone else must have working days.');
    }
    if ($name === '' || (!$days && !$none) || !$time('start_time') || !$time('end_time') || $time('start_time') === $time('end_time')) {
        return hr_result(false, 'Give the schedule a name, working days, and a start and end time that differ.');
    }
    $values = [$name, implode(',', $days), $time('start_time'), $time('end_time'), $n('break_minutes', 600), $n('grace_minutes', 240), $n('min_minutes', 1440), empty($post['is_flexible']) ? 0 : 1];
    $old = $id ? hr_row($conn, 'SELECT * FROM att_schedules WHERE schedule_id = ?', 'i', [$id]) : null;
    $ok = $old
        ? hr_exec($conn, 'UPDATE att_schedules SET name = ?, workdays = ?, start_time = ?, end_time = ?, break_minutes = ?, grace_minutes = ?, min_minutes = ?, is_flexible = ? WHERE schedule_id = ?', 'ssssiiiii', [...$values, $id])
        : hr_exec($conn, 'INSERT INTO att_schedules (name, workdays, start_time, end_time, break_minutes, grace_minutes, min_minutes, is_flexible) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', 'ssssiiii', $values);
    if ($ok === false) {
        return hr_result(false, 'The schedule could not be saved. Is the name already used?');
    }
    if (!empty($post['is_default'])) {
        hr_exec($conn, 'UPDATE att_schedules SET is_default = (schedule_id = ?)', 'i', [$old ? $id : $ok]);
    }
    att_log($conn, $uid, $old ? 'Schedule changed' : 'Schedule added', null, $old, $values);
    hr_exec($conn, "INSERT INTO att_settings (setting_key, setting_value) VALUES ('policy_confirmed', '') ON DUPLICATE KEY UPDATE setting_value = ''");
    att_settings($conn, true);
    return hr_result(true, 'Schedule saved. Confirm the policy before you verify reports.');
}

/** Give staff a schedule from a date on. */
function att_assign(mysqli $conn, int $uid, array $post): array
{
    $schedule = (int)($post['schedule_id'] ?? 0);
    $from = att_date($post['from_date'] ?? '');
    $users = array_intersect(array_map('intval', (array)($post['users'] ?? [])), array_map('intval', array_column(hr_staff_users($conn), 'user_id')));
    if (!isset(att_schedules($conn)[$schedule]) || !$from || !$users) {
        return hr_result(false, 'Choose staff, a schedule and a start date.');
    }
    foreach ($users as $u) {
        hr_exec($conn, 'REPLACE INTO att_assignments (user_id, from_date, schedule_id) VALUES (?, ?, ?)', 'isi', [$u, $from, $schedule]);
        att_log($conn, $uid, 'Schedule given', $u, null, ['schedule' => $schedule, 'from' => $from]);
    }
    return hr_result(true, 'Schedule given to ' . count($users) . (count($users) === 1 ? ' person.' : ' people.'));
}

function att_date(mixed $v): ?string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', is_string($v) ? $v : '');
    return $d && $d->format('Y-m-d') === $v ? $v : null;
}

/* ======================================================================
 | Import
 * ==================================================================== */

/**
 * Read a text file into a header and rows. Handles UTF-8, UTF-16 and Windows-1252, and comma, semicolon, tab or bar.
 * @return array{error:string,head:list<string>,rows:array<int,list<string>>,sha256:string} rows keyed by line number
 */
function att_read_file(string $path, string $encoding = 'auto'): array
{
    $out = ['error' => '', 'head' => [], 'rows' => [], 'sha256' => ''];
    $raw = is_file($path) && filesize($path) <= ATT_MAX_BYTES ? (string)file_get_contents($path) : '';
    $out['sha256'] = hash('sha256', $raw);
    if ($raw === '') {
        return ['error' => 'The file is empty or larger than ' . ATT_MAX_BYTES / 1048576 . ' MB.'] + $out;
    }
    if (str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "\xFE\xFF")) {
        $raw = (string)mb_convert_encoding(substr($raw, 2), 'UTF-8', $raw[0] === "\xFF" ? 'UTF-16LE' : 'UTF-16BE');
    } else {
        $raw = str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;
        if (str_contains($raw, "\0") || str_starts_with($raw, 'PK') || str_starts_with($raw, "\xD0\xCF")) {
            return ['error' => 'This is not a CSV file. In Excel or the device software, save or export it as CSV.'] + $out;
        }
        if ($encoding === 'Windows-1252' || !mb_check_encoding($raw, 'UTF-8')) {
            $raw = (string)mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
    }
    $first = strtok($raw, "\r\n") ?: '';
    $counts = array_map(static fn(string $d): int => substr_count($first, $d), [',' => ',', ';' => ';', "\t" => "\t", '|' => '|']);
    arsort($counts);
    $delimiter = (string)array_key_first($counts);
    $handle = fopen('php://temp', 'r+');
    fwrite($handle, $raw);
    rewind($handle);
    $line = 0;
    while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
        $line++;
        $cells = array_map(static fn($c): string => mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$c)), 0, 300), $cells);
        if (implode('', $cells) === '' || str_starts_with($cells[0], '#')) {
            continue;
        }
        if (!$out['head']) {
            $out['head'] = $cells;
            continue;
        }
        if (count($out['rows']) >= ATT_MAX_ROWS) {
            return ['error' => 'The file has more than ' . number_format(ATT_MAX_ROWS) . ' rows. Export a shorter period.'] + $out;
        }
        $out['rows'][$line] = $cells;
    }
    $card = att_timecard($out['head'], $out['rows']);
    if ($card) {
        $out = $card + $out;
        if ($card['error'] !== '') {
            return $out;
        }
    }
    if (count($out['head']) < 2 || !$out['rows']) {
        $out['error'] = 'No rows were found. The first line must hold the column names.';
    }
    return $out;
}

/**
 * The NGTeco "Timecard Report": a block per person, with "Employee,,,Name (number)" above the days.
 * It becomes an ordinary table with one row per line that holds a time. Null when the file is something else.
 *
 * The clock splits a day over two lines when the times do not pair (it does so for days over about ten hours).
 * The second line has no date and belongs to the day above it. Days without a time are not rows at all.
 */
function att_timecard(array $head, array $rows): ?array
{
    $rows = [1 => $head] + $rows;
    if (!array_filter($rows, static fn(array $c): bool => strcasecmp($c[0], 'Employee') === 0) || !array_filter($rows, static fn(array $c): bool => strcasecmp($c[0], 'Date') === 0 && in_array('IN', array_map('strtoupper', $c), true))) {
        return null;
    }
    $out = [];
    $dates = [];
    $number = $name = $date = '';
    $in = $last = -1;
    foreach ($rows as $line => $c) {
        $first = strtolower($c[0]);
        if ($first === 'employee') {
            $who = implode('', array_slice($c, 1));
            [$name, $number] = preg_match('/^(.*?)\s*\(([^()]+)\)$/u', $who, $m) ? [$m[1], trim($m[2])] : [$who, ''];
            $date = '';
        } elseif ($first === 'date') {
            $upper = array_map('strtoupper', $c);
            $in = (int)array_search('IN', $upper, true);
            $last = (int)array_search('OUT', $upper, true);
        } elseif ($in > 0 && $last > 0 && !in_array($first, ['pay period', 'total hours'], true)) {
            if (preg_match('/^\d+[\/.-]\d+[\/.-]\d+$/', $c[1] ?? '')) {
                $date = $c[1];
                $dates[$date] = strtolower(substr($c[0], 0, 3));
            }
            if (($c[$in] ?? '') !== '' || ($c[$last] ?? '') !== '') {
                $out[$line] = [$number, $name, $date, $c[$in] ?? '', $c[$last] ?? ''];
            }
        }
    }
    // The weekday beside each date settles whether the day or the month comes first.
    $fits = array_values(array_filter(array_keys(ATT_DATE_FORMATS), static function (string $f) use ($dates): bool {
        foreach ($dates as $text => $weekday) {
            $d = DateTimeImmutable::createFromFormat("!$f", (string)$text);
            if (!$d || DateTimeImmutable::getLastErrors() || strtolower($d->format('D')) !== $weekday) {
                return false;
            }
        }
        return $dates !== [];
    }));
    $result = ['head' => ['Employee ID', 'Employee Name', 'Date', 'Clock In', 'Clock Out'], 'rows' => $out, 'error' => ''];
    if (!$out) {
        return ['error' => 'This timecard report holds no clock times.'] + $result;
    }
    if (count($fits) !== 1) {
        return ['error' => 'The dates in this timecard report do not match the weekdays beside them. Export it again without changing it in Excel.'] + $result;
    }
    foreach ($result['rows'] as &$r) {
        $r[2] = $r[2] === '' ? '' : DateTimeImmutable::createFromFormat('!' . $fits[0], $r[2])->format('Y-m-d');
    }
    return $result;
}

/** Columns that could hold biometric data are never offered or stored. */
function att_is_biometric(string $heading): bool
{
    return (bool)preg_match('/finger|face|palm|iris|retina|template|biometric|photo|image|minutiae|\bvein\b/i', $heading);
}

/** A first guess of which column is what. People confirm it on the screen. @return array<string,int> */
function att_guess(array $head): array
{
    $rules = [
        'device_user' => '/^(ac[\s_-]?no\.?|no\.?|user[\s_-]?id|(emp(loyee)?|staff|person|pers|enroll|badge|device)[\s_.-]*(user)?[\s_.-]*(id|no\.?|number|code)|id)$/i',
        'name' => '/name$/i', 'timestamp' => '/^(date\s*[\/_-]?\s*time|(punch|clock|check|event|attendance)[\s_-]*(date)?[\s_-]*time|time[\s_-]*stamp)$/i',
        'date' => '/^((punch|clock|work|att\w*)[\s_-]*)?date$/i', 'time' => '/^time$/i', 'type' => '/^(state|status|type|in\s*\/?\s*out|(punch|event|check|clock)[\s_-]*(state|type|status))$/i',
        'device' => '/device|terminal|location|area|machine/i', 'first_in' => '/^(first[\s_-]*(check|clock|punch)?[\s_-]*in|(check|clock)[\s_-]*in([\s_-]*time)?|on[\s_-]*duty|time[\s_-]*in)$/i', 'last_out' => '/^(last[\s_-]*(check|clock|punch)?[\s_-]*out|(check|clock)[\s_-]*out([\s_-]*time)?|off[\s_-]*duty|time[\s_-]*out)$/i',
    ];
    $map = [];
    foreach ($rules as $field => $rule) {
        foreach ($head as $i => $h) {
            if (!in_array($i, $map, true) && !att_is_biometric($h) && preg_match($rule, trim($h))) {
                $map[$field] = $i;
                break;
            }
        }
    }
    // NGTeco calls its date and time column just "Time".
    if (isset($map['time']) && !isset($map['date']) && !isset($map['timestamp'])) {
        $map['timestamp'] = $map['time'];
        unset($map['time']);
    }
    return $map;
}

/** Column choices from the form, or what is wrong with them. @return array{0:array<string,int>,1:string} */
function att_mapping(array $post, array $head): array
{
    $map = [];
    foreach (array_keys(ATT_FIELDS) as $f) {
        $i = $post['map'][$f] ?? '';
        if ($i !== '' && ctype_digit((string)$i) && isset($head[(int)$i]) && !att_is_biometric($head[(int)$i])) {
            $map[$f] = (int)$i;
        }
    }
    $problem = match (true) {
        !isset($map['device_user']) => 'Choose the column with the staff number on the device.',
        count(array_unique($map)) !== count($map) => 'Each column can be used once.',
        isset($map['timestamp']), isset($map['date'], $map['time']) => '',
        isset($map['date']) && (isset($map['first_in']) || isset($map['last_out'])) => '',
        default => 'Choose either one date and time column, a date and a time column, or a date with first in and last out.',
    };
    return [$map, $problem];
}

/** "31/01/2027 08:05" in the chosen date format => "2027-01-31 08:05:00", or null. Real dates only. */
function att_parse_time(string $text, string $format, string $zone): ?string
{
    $text = trim((string)preg_replace('/\s+/', ' ', $text));
    // A time that carries its own zone is moved to the organisation's zone.
    if (preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d)?(\.\d+)?(Z|[+-]\d\d:?\d\d)$/', $text)) {
        try {
            return (new DateTimeImmutable($text))->setTimezone(new DateTimeZone($zone))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }
    $text = str_replace('T', ' ', preg_match('/^\d{4}-\d\d-\d\dT/', $text) ? $text : str_replace('T', "\u{1}", $text));
    $text = str_replace("\u{1}", 'T', $text);
    foreach (ATT_TIME_FORMATS as $time) {
        $d = DateTimeImmutable::createFromFormat("!$format $time", $text);
        $bad = DateTimeImmutable::getLastErrors();
        if ($d && !$bad && (int)$d->format('Y') >= 2000) {
            return $d->format('Y-m-d H:i:s');
        }
    }
    return null;
}

function att_event_type(string $v): string
{
    $v = strtolower(trim($v));
    return match (true) {
        in_array($v, ['0', 'i', 'in'], true), (bool)preg_match('/(^|[^a-z])in$|^(check|clock|c)[\s\/_-]*in|^on[\s_-]*duty/', $v) => 'in',
        in_array($v, ['1', 'o', 'out'], true), (bool)preg_match('/(^|[^a-z])out$|^(check|clock|c)[\s\/_-]*out|^off[\s_-]*duty/', $v) => 'out',
        default => '',
    };
}

/**
 * Turn the rows into punches, without saving.
 * @return list<array{line:int,raw:array,state:string,message:string,events:list<array>}> state: ok | bad
 */
function att_parse(array $file, array $map, string $format, string $zone): array
{
    $now = (new DateTimeImmutable('now', new DateTimeZone($zone)))->modify('+1 day')->format('Y-m-d H:i:s');
    $out = [];
    foreach ($file['rows'] as $line => $cells) {
        $raw = [];
        foreach ($map as $f => $i) {
            $raw[$f] = $cells[$i] ?? '';
        }
        $row = ['line' => $line, 'raw' => $raw, 'state' => 'ok', 'message' => '', 'events' => []];
        $who = ltrim($raw['device_user'], "'");
        $bad = '';
        $times = [];
        if (count($cells) !== count($file['head']) && count($cells) <= max($map)) {
            $bad = 'The row has fewer columns than the heading.';
        } elseif (!preg_match('/^[A-Za-z0-9._\/-]{1,64}$/', $who)) {
            $bad = $who === '' ? 'No staff number.' : 'The staff number has unexpected characters.';
        } elseif (isset($map['timestamp'])) {
            $times[] = [$raw['timestamp'], att_event_type($raw['type'] ?? '')];
        } elseif (isset($map['time'])) {
            $times[] = [$raw['date'] . ' ' . $raw['time'], att_event_type($raw['type'] ?? '')];
        } else {
            foreach (['first_in' => 'in', 'last_out' => 'out'] as $f => $type) {
                if (!in_array($raw[$f] ?? '', ['', '-', '--', '--:--', '00:00', '00:00:00'], true)) {
                    $times[] = [$raw['date'] . ' ' . $raw[$f], $type];
                }
            }
            $bad = $times ? '' : 'No first in and no last out.';
        }
        foreach ($bad === '' ? $times : [] as [$text, $type]) {
            $at = att_parse_time($text, $format, $zone);
            if ($at === null) {
                $bad = 'The date or time "' . mb_substr(trim($text), 0, 40) . '" does not fit the date format.';
                break;
            }
            if ($at > $now) {
                $bad = 'The time is in the future.';
                break;
            }
            $row['events'][] = ['device_user' => $who, 'name' => $raw['name'] ?? '', 'at' => $at, 'type' => $type, 'device' => mb_substr($raw['device'] ?? '', 0, 100), 'key' => hash('sha256', $who . '|' . $at)];
        }
        // A daily file for a night shift: out is earlier than in, so it belongs to the next morning.
        if (count($row['events']) === 2 && $row['events'][1]['at'] < $row['events'][0]['at']) {
            $at = date('Y-m-d H:i:s', (int)strtotime($row['events'][1]['at'] . ' +1 day'));
            $row['events'][1] = ['at' => $at, 'key' => hash('sha256', $who . '|' . $at)] + $row['events'][1];
        }
        if ($bad !== '') {
            $row = ['state' => 'bad', 'message' => $bad, 'events' => []] + $row;
        }
        $out[] = $row;
    }
    return $out;
}

/** Date formats that fit every row; more than one means a person has to say which. @return list<string> */
function att_fitting_formats(array $file, array $map, string $zone): array
{
    if (!isset($map['timestamp']) && !isset($map['date'])) {
        return [];
    }
    $sample = ['rows' => array_slice($file['rows'], 0, 400, true)] + $file;
    $score = [];
    foreach (array_keys(ATT_DATE_FORMATS) as $f) {
        $score[$f] = count(array_filter(att_parse($sample, $map, $f, $zone), static fn(array $r): bool => $r['state'] === 'ok'));
    }
    $best = max($score);
    return $best > 0 ? array_keys($score, $best, true) : [];
}

/**
 * The columns and date format of a file that needs no questions: the headings are known, every needed column is there
 * and only one date format fits. Null when a person has to choose.
 * @return array{map:array<string,int>,format:string,timezone:string}|null
 */
function att_auto_mapping(array $file, string $zone): ?array
{
    $map = att_guess($file['head']);
    if (att_mapping(['map' => array_map('strval', $map)], $file['head'])[1] !== '') {
        return null;
    }
    $fits = att_fitting_formats($file, $map, $zone);
    return count($fits) === 1 ? ['map' => $map, 'format' => $fits[0], 'timezone' => $zone] : null;
}

/** What saving would do: counts, numbers without a staff member, and the first problem rows. */
function att_preview(mysqli $conn, array $file, array $rows): array
{
    $events = array_merge([], ...array_column($rows, 'events'));
    $known = [];
    foreach (array_chunk(array_unique(array_column($events, 'key')), 500) as $keys) {
        foreach (hr_rows($conn, 'SELECT event_key FROM att_events WHERE event_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')', str_repeat('s', count($keys)), $keys) as $k) {
            $known[$k['event_key']] = true;
        }
    }
    $people = array_column(hr_rows($conn, 'SELECT device_user, user_id, is_ignored FROM att_people'), null, 'device_user');
    $unknown = [];
    $repeat = 0;
    $seen = [];
    foreach ($events as $ev) {
        $repeat += isset($known[$ev['key']]) || isset($seen[$ev['key']]) ? 1 : 0;
        $seen[$ev['key']] = true;
        if (empty($people[$ev['device_user']]['user_id']) && empty($people[$ev['device_user']]['is_ignored'])) {
            $unknown[$ev['device_user']] = $ev['name'];
        }
    }
    $at = array_column($events, 'at');
    return ['rows' => count($rows), 'events' => count($events), 'new' => count($events) - $repeat, 'known' => $repeat, 'bad' => count(array_filter($rows, static fn(array $r): bool => $r['state'] === 'bad')), 'unknown' => $unknown,
        'first' => $at ? min($at) : null, 'last' => $at ? max($at) : null, 'earlier' => hr_row($conn, 'SELECT i.uploaded_at, u.full_name FROM att_imports i LEFT JOIN users u ON u.user_id = i.uploaded_by WHERE i.sha256 = ? AND i.removed_at IS NULL ORDER BY i.import_id DESC LIMIT 1', 's', [$file['sha256']])];
}

/** Save a file that was previewed. Punches already known are counted, not stored again. */
function att_commit(mysqli $conn, int $uid, string $name, array $file, array $rows, array $mapping): array
{
    $conn->begin_transaction();
    try {
        $heads = [];
        foreach ($mapping['map'] as $f => $i) {
            $heads[$f] = $file['head'][$i];
        }
        $import = hr_exec($conn, 'INSERT INTO att_imports (file_name, sha256, mapping, uploaded_by) VALUES (?, ?, ?, ?)', 'sssi', [mb_substr($name, 0, 255), $file['sha256'], json_encode(['columns' => $heads, 'format' => $mapping['format'], 'timezone' => $mapping['timezone']], JSON_UNESCAPED_UNICODE), $uid]);
        $event = $conn->prepare('INSERT IGNORE INTO att_events (device_user, event_at, event_type, device, event_key, import_id) VALUES (?, ?, ?, ?, ?, ?)');
        $raw = $conn->prepare('INSERT INTO att_raw (import_id, line_no, raw_values, state, message) VALUES (?, ?, ?, ?, ?)');
        $person = $conn->prepare("INSERT INTO att_people (device_user, seen_name) VALUES (?, ?) ON DUPLICATE KEY UPDATE seen_name = IF(VALUES(seen_name) <> '', VALUES(seen_name), seen_name)");
        if (!$import || !$event || !$raw || !$person) {
            throw new RuntimeException($conn->error);
        }
        $n = ['ok' => 0, 'known' => 0, 'bad' => 0];
        $at = $names = [];
        foreach ($rows as $r) {
            $state = $r['state'];
            $new = 0;
            foreach ($r['events'] as $ev) {
                $event->bind_param('sssssi', $ev['device_user'], $ev['at'], $ev['type'], $ev['device'], $ev['key'], $import);
                $event->execute();
                $event->affected_rows === 1 ? $new++ : $n['known']++;
                $at[] = $ev['at'];
                $names[$ev['device_user']] = mb_substr($ev['name'], 0, 200);
            }
            $n['ok'] += $new;
            if ($state === 'bad') {
                $n['bad']++;
            } elseif ($new === 0) {
                $state = 'known';
            }
            $values = (string)json_encode($r['raw'], JSON_UNESCAPED_UNICODE);
            $raw->bind_param('iisss', $import, $r['line'], $values, $state, $r['message']);
            $raw->execute();
        }
        foreach ($names as $number => $seen) {
            $number = (string)$number;
            $person->bind_param('ss', $number, $seen);
            $person->execute();
        }
        hr_exec($conn, 'UPDATE att_imports SET rows_total = ?, events_new = ?, events_known = ?, rows_bad = ?, first_at = ?, last_at = ? WHERE import_id = ?', 'iiiissi', [count($rows), $n['ok'], $n['known'], $n['bad'], $at ? min($at) : null, $at ? max($at) : null, $import]);
        att_log($conn, $uid, 'File imported', null, null, ['import' => $import, 'file' => $name, 'new' => $n['ok'], 'known' => $n['known'], 'bad' => $n['bad']]);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('[staff-attendance] import: ' . $e->getMessage());
        return hr_result(false, 'The file could not be saved. Nothing was imported.');
    }
    // HR hears about a file someone else uploaded.
    foreach (leave_hr_users($conn) as $hr) {
        if ((int)$hr['user_id'] !== $uid) {
            notify_user((int)$hr['user_id'], 'Attendance file imported', att_name($conn, $uid) . " imported $name: {$n['ok']} new punches, {$n['bad']} problem rows.", $n['bad'] ? 'warning' : 'info', $import, 'attendance_import');
        }
    }
    return hr_result(true, "Imported {$n['ok']} new punches. {$n['known']} were already here and {$n['bad']} rows had a problem.", ['id' => $import]);
}

/** Verified periods that overlap these dates, newest first. Only the latest version of each. @return list<string> labels */
function att_reports_over(mysqli $conn, ?string $first, ?string $last): array
{
    if (!$first || !$last) {
        return [];
    }
    $rows = hr_rows($conn, 'SELECT period_type, period_start FROM att_reports WHERE period_start <= ? AND period_end >= ? GROUP BY period_type, period_start ORDER BY period_start DESC, period_type', 'ss', [substr($last, 0, 10), substr($first, 0, 10)]);
    return array_map(static fn(array $r): string => att_period($conn, $r['period_type'], $r['period_start'])['label'], $rows);
}

/** HR can take any import back. Who uploaded it can too, until HR verified a period it has times for. */
function att_can_remove_import(mysqli $conn, int $uid, array $import): bool
{
    return $import['removed_at'] === null && (att_can_manage()
        || (att_can_import() && (int)$import['uploaded_by'] === $uid && !att_reports_over($conn, $import['first_at'], $import['last_at'])));
}

/**
 * Take an uploaded file back. The punches it brought leave the calculation; the import, its rows and the audit log stay.
 * A punch that another file also holds moves to that file. Punches HR left out, corrections, kinds of day and
 * verified reports are not touched, so a report of these dates shows that its figures changed.
 */
function att_remove_import(mysqli $conn, int $uid, int $id, string $reason): array
{
    $reason = mb_substr(trim($reason), 0, 500);
    if ($reason === '') {
        return hr_result(false, 'Say why the file is removed.');
    }
    $moved = 0;
    $conn->begin_transaction();
    try {
        $import = hr_row($conn, 'SELECT * FROM att_imports WHERE import_id = ? FOR UPDATE', 'i', [$id]);
        if (!$import || !att_can_remove_import($conn, $uid, $import)) {
            $conn->rollback();
            return hr_result(false, match (true) {
                !$import => 'This file was not found.',
                $import['removed_at'] !== null => 'This file was already removed.',
                default => 'Only HR can remove this file.',
            });
        }
        $numbers = array_column(hr_rows($conn, 'SELECT DISTINCT device_user FROM att_events WHERE import_id = ? AND voided_at IS NULL', 'i', [$id]), 'device_user');
        $gone = hr_exec($conn, 'DELETE FROM att_events WHERE import_id = ? AND voided_at IS NULL', 'i', [$id]);
        $done = hr_exec($conn, 'UPDATE att_imports SET removed_by = ?, removed_at = NOW(), removed_reason = ? WHERE import_id = ?', 'isi', [$uid, $reason, $id]);
        if ($gone === false || $done === false) {
            throw new RuntimeException($conn->error);
        }
        foreach ($gone > 0 ? hr_rows($conn, 'SELECT * FROM att_imports WHERE import_id <> ? AND removed_at IS NULL AND events_known > 0 AND first_at <= ? AND last_at >= ? ORDER BY import_id', 'iss', [$id, $import['last_at'], $import['first_at']]) : [] as $other) {
            $moved += att_restore_known($conn, $other);
        }
        // Numbers that came with this file only, and that nobody matched yet, go with it.
        foreach ($numbers as $number) {
            hr_exec($conn, 'DELETE FROM att_people WHERE device_user = ? AND user_id IS NULL AND is_ignored = 0 AND mapped_by IS NULL AND NOT EXISTS (SELECT 1 FROM att_events e WHERE e.device_user = ?)', 'ss', [$number, $number]);
        }
        att_log($conn, $uid, 'File removed', null, ['import' => $id, 'file' => $import['file_name'], 'punches' => $gone], ['kept because another file has them' => $moved], $reason);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('[staff-attendance] remove import: ' . $e->getMessage());
        return hr_result(false, 'The file could not be removed. Nothing was changed.');
    }
    $left = $gone - $moved;
    foreach (leave_hr_users($conn) as $hr) {
        if ((int)$hr['user_id'] !== $uid) {
            notify_user((int)$hr['user_id'], 'Attendance file removed', att_name($conn, $uid) . " removed {$import['file_name']} with $left punches. Reason: $reason", 'warning', $id, 'attendance_import');
        }
    }
    $reports = att_reports_over($conn, $import['first_at'], $import['last_at']);
    return hr_result(true, ($left === 1 ? 'File removed. 1 punch was taken out.' : "File removed. $left punches were taken out.")
        . ($moved ? " $moved stay because another file has them." : '')
        . ($reports ? ' Check these verified periods again: ' . implode(', ', array_slice($reports, 0, 6)) . (count($reports) > 6 ? ' and ' . (count($reports) - 6) . ' more.' : '.') : '')
        . ' You can upload the file again.', ['removed' => $left, 'moved' => $moved]);
}

/** Give an import the punches that were counted as already here and have since gone with another file. Returns how many. */
function att_restore_known(mysqli $conn, array $import): int
{
    $rows = [];
    foreach (hr_rows($conn, "SELECT line_no, raw_values FROM att_raw WHERE import_id = ? AND state <> 'bad'", 'i', [(int)$import['import_id']]) as $r) {
        $rows[(int)$r['line_no']] = (array)json_decode((string)$r['raw_values'], true);
    }
    if (!$rows) {
        return 0;
    }
    $mapping = (array)json_decode((string)$import['mapping'], true);
    $fields = array_keys((array)$mapping['columns']);
    $file = ['head' => $fields, 'rows' => array_map(static fn(array $raw): array => array_map(static fn(string $f): string => (string)($raw[$f] ?? ''), $fields), $rows)];
    $n = 0;
    foreach (att_parse($file, array_flip($fields), (string)$mapping['format'], (string)$mapping['timezone']) as $r) {
        foreach ($r['events'] as $ev) {
            $one = hr_exec($conn, 'INSERT IGNORE INTO att_events (device_user, event_at, event_type, device, event_key, import_id) VALUES (?, ?, ?, ?, ?, ?)', 'sssssi', [$ev['device_user'], $ev['at'], $ev['type'], $ev['device'], $ev['key'], (int)$import['import_id']]);
            if ($one === false) {
                throw new RuntimeException($conn->error);
            }
            $n += $one > 0 ? 1 : 0;
        }
    }
    hr_exec($conn, 'UPDATE att_imports SET events_new = events_new + ?, events_known = events_known - ? WHERE import_id = ?', 'iii', [$n, $n, (int)$import['import_id']]);
    return $n;
}

/** Say who a device number belongs to. $userId 0 clears it; -1 marks it as not a staff member. */
function att_map_person(mysqli $conn, int $uid, string $number, int $userId): array
{
    $old = hr_row($conn, 'SELECT user_id, is_ignored FROM att_people WHERE device_user = ?', 's', [$number]);
    if ($old && (int)$old['user_id'] === max(0, $userId) && (int)$old['is_ignored'] === ($userId === -1 ? 1 : 0)) {
        return hr_result(true, '');
    }
    if (!$old || ($userId > 0 && !in_array($userId, array_map('intval', array_column(hr_staff_users($conn), 'user_id')), true))) {
        return hr_result(false, 'Choose a device number and an active staff member.');
    }
    hr_exec($conn, 'UPDATE att_people SET user_id = NULLIF(?, 0), is_ignored = ?, mapped_by = ?, mapped_at = NOW() WHERE device_user = ?', 'iiis', [max(0, $userId), $userId === -1 ? 1 : 0, $uid, $number]);
    att_log($conn, $uid, 'Device number matched', $userId > 0 ? $userId : null, ['number' => $number] + $old, ['number' => $number, 'user_id' => $userId]);
    return hr_result(true, 'Device number ' . $number . ' saved.');
}

/* ======================================================================
 | Working the days out
 * ==================================================================== */

/** Staff who have a number on the clock. @return array<int,int> user_id => user_id */
function att_clocked(mysqli $conn): array
{
    $ids = array_map('intval', array_column(hr_rows($conn, 'SELECT DISTINCT user_id FROM att_people WHERE user_id IS NOT NULL AND is_ignored = 0'), 'user_id'));
    return array_combine($ids, $ids);
}

/** Without the staff HR took off the list before this day, also when their number still shows punches. */
function att_still_listed(array $staff, string $from): array
{
    return array_filter($staff, static fn(array $s): bool => $s['exit'] === null || $s['exit'] >= $from);
}

/** Staff HR took off the attendance list, with their last day. */
function att_exits(mysqli $conn): array
{
    return hr_rows($conn, 'SELECT x.*, u.full_name, s.full_name AS setter FROM att_exits x JOIN users u ON u.user_id = x.user_id LEFT JOIN users s ON s.user_id = x.set_by ORDER BY x.last_day DESC, u.full_name');
}

/**
 * Take someone who left off the list after their last day, or ('' as last day) put them back.
 * Only attendance: the account and the HR record do not change, and nothing recorded is deleted.
 */
function att_set_exit(mysqli $conn, int $uid, int $user, string $lastDay, string $reason): array
{
    $reason = mb_substr(trim($reason), 0, 500);
    $old = hr_row($conn, 'SELECT last_day, reason FROM att_exits WHERE user_id = ?', 'i', [$user]);
    $who = att_staff($conn, [$user])[$user] ?? null;
    if ($user === $uid) {
        return hr_result(false, 'Someone else in HR has to do this for you.');
    }
    if (!$who || ($lastDay === '' && !$old)) {
        return hr_result(false, 'Choose a staff member from the list.');
    }
    $day = att_date($lastDay);
    if ($lastDay !== '' && (!$day || $reason === '' || $day > date('Y-m-d', (int)strtotime('+1 year')) || ($who['joined'] && $day < $who['joined']))) {
        return hr_result(false, 'Give the last working day, not before they started, and the reason.');
    }
    $conn->begin_transaction();
    try {
        $ok = $lastDay === ''
            ? hr_exec($conn, 'DELETE FROM att_exits WHERE user_id = ?', 'i', [$user])
            : hr_exec($conn, 'REPLACE INTO att_exits (user_id, last_day, reason, set_by) VALUES (?, ?, ?, ?)', 'issi', [$user, $day, $reason, $uid]);
        if ($ok === false) {
            throw new RuntimeException($conn->error);
        }
        att_log($conn, $uid, $lastDay === '' ? 'Put back on the list' : 'Taken off the list', $user, $old, $lastDay === '' ? null : ['last day' => $day], $reason);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('[staff-attendance] exit: ' . $e->getMessage());
        return hr_result(false, 'This could not be saved. Please try again.');
    }
    if ($lastDay === '') {
        return hr_result(true, $who['name'] . ' is back on the attendance list.');
    }
    $reports = att_reports_over($conn, $day, date('Y-m-d'));
    $later = (int)(hr_row($conn, 'SELECT COUNT(*) AS n FROM att_events e JOIN att_people p ON p.device_user = e.device_user WHERE p.user_id = ? AND e.voided_at IS NULL AND e.event_at >= ?', 'is', [$user, date('Y-m-d', (int)strtotime("$day +1 day"))])['n'] ?? 0);
    return hr_result(true, $who['name'] . ' is off the attendance list after ' . date('j M Y', (int)strtotime($day)) . '. Earlier attendance stays.'
        . ($later ? " The clock has $later later punches with their number: check the last day." : '')
        . ($reports ? ' Check these verified periods again: ' . implode(', ', array_slice($reports, 0, 4)) . (count($reports) > 4 ? ' and more.' : '.') : ''));
}

/** Staff with what the calculation needs. @return array<int,array> */
function att_staff(mysqli $conn, ?array $only = null): array
{
    $out = [];
    $exits = array_column(att_exits($conn), 'last_day', 'user_id');
    // People whose account was closed keep their past attendance. Without a known last day it is the day of their last punch.
    $closed = hr_rows($conn, "SELECT u.user_id, COALESCE(NULLIF(ed.full_name, ''), u.full_name) AS name, u.email, COALESCE(d.department_name, '') AS department_name, ed.start_date,
            COALESCE(ed.contract_end_date, (SELECT DATE(MAX(e.event_at)) FROM att_events e JOIN att_people p ON p.device_user = e.device_user WHERE p.user_id = u.user_id AND e.voided_at IS NULL), '2000-01-01') AS contract_end_date
        FROM users u LEFT JOIN employee_directory ed ON ed.employee_id = (SELECT MAX(x.employee_id) FROM employee_directory x WHERE x.user_id = u.user_id) LEFT JOIN departments d ON d.department_id = ed.department_id
        WHERE u.is_active = 0 AND (EXISTS (SELECT 1 FROM att_people p WHERE p.user_id = u.user_id) OR EXISTS (SELECT 1 FROM att_exits t WHERE t.user_id = u.user_id))");
    foreach ([...hr_employees($conn), ...$closed] as $s) {
        $id = (int)$s['user_id'];
        if ($only === null || in_array($id, $only, true)) {
            $out[$id] = ['user_id' => $id, 'name' => (string)$s['name'], 'email' => (string)$s['email'], 'department' => (string)$s['department_name'], 'joined' => $s['start_date'] ?: null, 'left' => $exits[$id] ?? ($s['contract_end_date'] ?: null), 'exit' => $exits[$id] ?? null];
        }
    }
    return $out;
}

/** One day's punches => in, out, minutes, and what is wrong. $punches: [['at','type','id'],...] in time order. */
function att_pair(array $punches, string $pairing, int $repeat): array
{
    $kept = [];
    $repeated = 0;
    foreach ($punches as $p) {
        $last = end($kept);
        if ($last && strtotime($p['at']) - strtotime($last['at']) <= $repeat * 60 && ($p['type'] === '' || $last['type'] === '' || $p['type'] === $last['type'])) {
            $repeated++;
            continue;
        }
        $kept[] = $p;
    }
    $r = ['in' => null, 'out' => null, 'seconds' => 0, 'problem' => '', 'repeated' => $repeated, 'count' => count($kept), 'pairs' => 0];
    if (!$kept) {
        return $r;
    }
    $typed = !in_array('', array_column($kept, 'type'), true);
    if ($typed && $pairing === 'pairs') {
        // Every in needs its own out.
        $open = null;
        foreach ($kept as $p) {
            if ($p['type'] === 'in') {
                $r['problem'] = $open ? 'A clock out is missing' : $r['problem'];
                $open = $p;
                $r['in'] ??= $p['at'];
            } elseif ($open) {
                $r['seconds'] += strtotime($p['at']) - strtotime($open['at']);
                $r['out'] = $p['at'];
                $r['pairs']++;
                $open = null;
            } else {
                $r['problem'] = 'A clock in is missing';
                $r['out'] = $p['at'];
            }
        }
        $r['problem'] = $open ? 'A clock out is missing' : $r['problem'];
        return $r;
    }
    if (!$typed && $pairing === 'pairs') {
        $r['in'] = $kept[0]['at'];
        if (count($kept) % 2) {
            return ['problem' => count($kept) === 1 ? 'Only one punch' : 'An odd number of punches'] + $r;
        }
        for ($i = 0; $i < count($kept); $i += 2) {
            $r['seconds'] += strtotime($kept[$i + 1]['at']) - strtotime($kept[$i]['at']);
            $r['pairs']++;
        }
        $r['out'] = end($kept)['at'];
        return $r;
    }
    $ins = array_values(array_filter($kept, static fn(array $p): bool => $p['type'] !== 'out'));
    $outs = array_values(array_filter($kept, static fn(array $p): bool => $p['type'] !== 'in'));
    $r['in'] = $ins[0]['at'] ?? null;
    $r['out'] = $outs ? end($outs)['at'] : null;
    if (count($kept) === 1 && $kept[0]['type'] === '') {
        return ['out' => null, 'problem' => 'Only one punch'] + $r;
    }
    if ($r['in'] === null || $r['out'] === null || $r['out'] <= $r['in']) {
        if ($r['in'] !== null && !$outs && count($ins) > 1) {
            // Probably the wrong key, but that is for HR to say.
            $last = date('H:i', (int)strtotime(end($ins)['at']));
            if (strtotime(end($ins)['at']) - strtotime($r['in']) < 4 * 3600) {
                return ['problem' => 'In was pressed again at ' . $last . ' and Out was not'] + $r;
            }
            return ['likely_out' => $last, 'problem' => 'In was pressed again at ' . $last . ' and Out was not. That is probably the clock out, HR has to confirm it'] + $r;
        }
        return ['problem' => $r['in'] === null ? 'The clock in is missing' : 'The clock out is missing', 'out' => $r['in'] === null ? $r['out'] : null] + $r;
    }
    $r['seconds'] = strtotime($r['out']) - strtotime($r['in']);
    $r['pairs'] = 1;
    return $r;
}

/**
 * Every day of every person, from the saved records.
 * Day 'state': credited, short, absent, unresolved (these four count), excused, holiday, off, outside (not employed), coming.
 * @param array<int,array> $staff from att_staff()
 * @return array<int,array{days:array<string,array>,total:array}>
 */
function att_compute(mysqli $conn, array $staff, string $from, string $to, ?string $today = null): array
{
    if (!$staff) {
        return [];
    }
    $set = att_settings($conn);
    $today ??= (new DateTimeImmutable('now', new DateTimeZone($set['timezone'])))->format('Y-m-d');
    $in = implode(',', array_map('intval', array_keys($staff)));
    $holidays = leave_holidays_between($conn, $from, $to);
    $schedules = att_schedules($conn);
    $default = null;
    foreach ($schedules as $s) {
        $default = $s['is_default'] ? $s : ($default ?? $s);
    }
    $given = $leave = $records = $punches = $asked = [];
    foreach (hr_rows($conn, "SELECT * FROM att_assignments WHERE user_id IN ($in) AND from_date <= ? ORDER BY from_date", 's', [$to]) as $a) {
        $given[(int)$a['user_id']][] = $a;
    }
    foreach (hr_rows($conn, "SELECT r.user_id, r.start_date, r.end_date, r.half_day, t.name FROM hr_leave_requests r LEFT JOIN hr_leave_types t ON t.type_id = r.type_id WHERE r.status = 'Approved' AND r.user_id IN ($in) AND r.start_date <= ? AND r.end_date >= ?", 'ss', [$to, $from]) as $l) {
        $leave[(int)$l['user_id']][] = $l;
    }
    foreach (hr_rows($conn, "SELECT user_id, work_date, kind, reason FROM att_days WHERE user_id IN ($in) AND work_date BETWEEN ? AND ?", 'ss', [$from, $to]) as $d) {
        $records[(int)$d['user_id']][$d['work_date']] = $d;
    }
    foreach (hr_rows($conn, "SELECT user_id, work_date FROM att_corrections WHERE status = 'Pending' AND user_id IN ($in) AND work_date BETWEEN ? AND ?", 'ss', [$from, $to]) as $c) {
        $asked[(int)$c['user_id']][$c['work_date']] = true;
    }
    // A day either side: night shifts start or end outside the period.
    $a = date('Y-m-d 00:00:00', (int)strtotime("$from -1 day"));
    $b = date('Y-m-d 23:59:59', (int)strtotime("$to +2 days"));
    foreach (hr_rows($conn, "SELECT COALESCE(e.user_id, p.user_id) AS uid, e.event_id AS id, e.event_at AS at, e.event_type AS type, e.device, e.correction_id FROM att_events e LEFT JOIN att_people p ON p.device_user = e.device_user
            WHERE e.voided_at IS NULL AND e.event_at BETWEEN ? AND ? AND (e.user_id IN ($in) OR (e.user_id IS NULL AND p.user_id IN ($in))) ORDER BY e.event_at, e.event_id", 'ss', [$a, $b]) as $p) {
        $punches[(int)$p['uid']][] = $p;
    }

    $out = [];
    foreach ($staff as $id => $person) {
        $schedule = static function (string $date) use ($given, $schedules, $default, $id): array {
            $s = $default;
            foreach ($given[$id] ?? [] as $g) {
                $s = $g['from_date'] <= $date ? $schedules[(int)$g['schedule_id']] : $s;
            }
            return $s;
        };
        // Each punch belongs to one day. After midnight it is the day before when that day's night shift is running.
        $byDay = [];
        foreach ($punches[$id] ?? [] as $p) {
            $day = substr($p['at'], 0, 10);
            $before = date('Y-m-d', (int)strtotime("$day -1 day"));
            $s = $schedule($before);
            if ($s['end_time'] < $s['start_time'] && in_array(date('N', (int)strtotime($before)), explode(',', $s['workdays']), true) && substr($p['at'], 11) <= date('H:i:s', (int)strtotime("2000-01-01 {$s['end_time']} +4 hours"))) {
                $day = $before;
            }
            $byDay[$day][] = $p;
        }
        $days = [];
        $total = array_fill_keys(['scheduled', 'eligible', 'credited', 'excused', 'unresolved', 'absent', 'short', 'late', 'early', 'missing', 'minutes', 'coming', 'extra', 'long', 'over', 'leave'], 0);
        for ($date = $from; $date <= $to; $date = date('Y-m-d', (int)strtotime("$date +1 day"))) {
            $s = $schedule($date);
            $pair = att_pair($byDay[$date] ?? [], $set['pairing'], (int)$set['repeat_minutes']);
            $minutes = intdiv($pair['seconds'], 60);
            $lunch = $set['count_break'] === '1';
            if ($lunch && $pair['pairs'] > 1 && $pair['in'] && $pair['out']) {
                // Clocked out for the break: it is part of the day, up to its length.
                $minutes = min(intdiv((int)strtotime($pair['out']) - (int)strtotime($pair['in']), 60), $minutes + (int)$s['break_minutes']);
            }
            // Otherwise it is taken off a single long stretch; separate pairs already leave it out.
            $minutes -= !$lunch && $pair['pairs'] === 1 && $minutes > 2 * (int)$s['break_minutes'] && $minutes > 300 ? (int)$s['break_minutes'] : 0;
            $day = ['in' => $pair['in'], 'out' => $pair['out'], 'minutes' => $minutes, 'problem' => $pair['problem'], 'repeated' => $pair['repeated'], 'late' => false, 'early' => false, 'state' => '', 'note' => '', 'punches' => $byDay[$date] ?? []];
            $day['likely_out'] = $pair['likely_out'] ?? null;
            $day['long'] = (int)$set['long_hours'] > 0 && $minutes >= 60 * (int)$set['long_hours'];
            $day['over'] = 0;
            $day['leave'] = '';
            $day['comment'] = att_hours_comment($date, $pair, $s, $minutes, $day['long']);
            $works = in_array(date('N', (int)strtotime($date)), explode(',', $s['workdays']), true);
            $record = $records[$id][$date] ?? null;
            $off = null;
            foreach ($leave[$id] ?? [] as $l) {
                $off = $l['start_date'] <= $date && $l['end_date'] >= $date ? $l : $off;
            }
            $half = $off && (int)$off['half_day'] === 1;
            $need = (int)$s['min_minutes'];
            // Half a day has no lunch break in it: 4 hours, not 4 and a half.
            $need = $half ? intdiv($need - ($lunch && $need > 300 ? (int)$s['break_minutes'] : 0), 2) : $need;
            $treat = $record ? ATT_DAY_KINDS[$record['kind']] ?? '' : '';
            $ended = $person['left'] && $date > $person['left'];
            if ($ended && $works && !isset($holidays[$date]) && ($pair['in'] || $pair['out'])) {
                // Still clocking in: the contract date on file is probably out of date, so HR has to look.
                $day['state'] = 'unresolved';
                $day['problem'] = 'The contract end date on file has passed';
                $total['scheduled']++;
                $total['eligible']++;
                $total['unresolved']++;
            } elseif (($person['joined'] && $date < $person['joined']) || $ended) {
                $day['state'] = 'outside';
            } elseif (!$works || isset($holidays[$date])) {
                $day['state'] = $works ? 'holiday' : 'off';
                $day['note'] = $works ? $holidays[$date] : '';
                $total['extra'] += $pair['in'] ? 1 : 0;
            } else {
                $total['scheduled']++;
                if ($treat === 'out' || ($off && !$half && $set['leave_treatment'] === 'out')) {
                    $day['state'] = 'excused';
                    $day['note'] = $record ? $record['kind'] . ': ' . $record['reason'] : (string)$off['name'];
                    $total['excused']++;
                } elseif ($treat === 'credit' || ($off && !$half)) {
                    $day['state'] = 'credited';
                    $day['note'] = $record ? $record['kind'] . ': ' . $record['reason'] : (string)$off['name'];
                } elseif ($treat === 'absent') {
                    $day['state'] = 'absent';
                    $day['note'] = 'Confirmed by HR: ' . $record['reason'];
                } elseif ($date >= $today) {
                    $day['state'] = 'coming';
                    $total['coming']++;
                } elseif (!$pair['in'] && !$pair['out']) {
                    $day['state'] = 'unresolved';
                    $day['problem'] = 'No punches';
                } elseif ($pair['problem'] !== '') {
                    $day['state'] = 'unresolved';
                    $total['missing']++;
                } else {
                    // A few minutes less still counts. Extra hours start at the full day all the same.
                    $day['state'] = $minutes >= $need - (int)$set['short_minutes'] ? 'credited' : 'short';
                    $day['note'] = $minutes < $need ? att_hours($need - $minutes) . ' less than the ' . att_hours($need) . ' needed' . ($day['state'] === 'credited' ? ', within the ' . (int)$set['short_minutes'] . ' minutes allowed' : '') : '';
                }
                if (isset($asked[$id][$date]) && in_array($day['state'], ['credited', 'short', 'absent'], true)) {
                    $day['state'] = 'unresolved';
                    $day['problem'] = 'A correction is waiting for HR';
                }
                $day['note'] = $half ? implode('. ', array_filter([$day['note'], 'Half day on leave: ' . $off['name']])) : $day['note'];
                if ($off && !$half && !$record && in_array($day['state'], ['excused', 'credited'], true)) {
                    $day['leave'] = (string)$off['name'];
                    $total['leave']++;
                    $day['note'] .= $pair['in'] || $pair['out'] ? '. Clocked in while on leave' : '';
                }
                if (!$s['is_flexible'] && !$half && !$record) {
                    $start = strtotime("$date {$s['start_time']}") + 60 * (int)$s['grace_minutes'];
                    $end = strtotime("$date {$s['end_time']}" . ($s['end_time'] < $s['start_time'] ? ' +1 day' : '')) - 60 * (int)$s['grace_minutes'];
                    $day['late'] = $pair['in'] && strtotime($pair['in']) > $start && in_array($day['state'], ['credited', 'short', 'unresolved'], true);
                    $day['early'] = $pair['out'] && strtotime($pair['out']) < $end && in_array($day['state'], ['credited', 'short'], true);
                }
                if (in_array($day['state'], ['credited', 'short', 'absent', 'unresolved'], true)) {
                    $total['eligible']++;
                    $total[$day['state']]++;
                }
                $total['late'] += $day['late'] ? 1 : 0;
                $total['early'] += $day['early'] ? 1 : 0;
            }
            // Extra hours: what was worked above the full day of the schedule.
            $day['over'] = $works && $need > 0 && $pair['problem'] === '' ? max(0, $minutes - $need) : 0;
            $total['over'] += $day['over'];
            $total['minutes'] += $minutes;
            $total['long'] += $day['long'] ? 1 : 0;
            $days[$date] = $day;
        }
        $total['state'] = att_state($total, (int)$set['target']);
        $out[$id] = ['days' => $days, 'total' => $total];
    }
    return $out;
}

/** N/A, Provisional, Below target or Meets target. */
function att_state(array $t, int $target): string
{
    return match (true) {
        (int)$t['unresolved'] > 0 || (int)($t['coming'] ?? 0) > 0 => 'Provisional',
        (int)$t['eligible'] === 0 => 'N/A',
        (int)$t['credited'] * 100 < $target * (int)$t['eligible'] => 'Below target',
        default => 'Meets target',
    };
}

/** What the times say about a long day: "Long day, 16h 00m. Came 2h 00m before working hours. Left 6h 00m after". Facts only. */
function att_hours_comment(string $date, array $pair, array $schedule, int $minutes, bool $long): string
{
    if (!$pair['in'] || !$pair['out'] || $minutes <= 0) {
        return '';
    }
    $parts = $long ? ['Long day, ' . att_hours($minutes)] : [];
    if (!$schedule['is_flexible'] && in_array(date('N', (int)strtotime($date)), explode(',', $schedule['workdays']), true)) {
        $before = intdiv((int)strtotime("$date {$schedule['start_time']}") - (int)strtotime($pair['in']), 60);
        $after = intdiv((int)strtotime($pair['out']) - (int)strtotime("$date {$schedule['end_time']}" . ($schedule['end_time'] < $schedule['start_time'] ? ' +1 day' : '')), 60);
        $before >= 60 && $parts[] = 'Came ' . att_hours($before) . ' before working hours';
        $after >= 60 && $parts[] = 'Left ' . att_hours($after) . ' after working hours';
    }
    return implode('. ', $parts);
}

/** "79.99", cut and not rounded up, so 79.999 never looks like 80. N/A without eligible days. */
function att_percent(int $credited, int $eligible): string
{
    if ($eligible <= 0) {
        return 'N/A';
    }
    $n = intdiv($credited * 10000, $eligible);
    return rtrim(rtrim(intdiv($n, 100) . '.' . str_pad((string)($n % 100), 2, '0', STR_PAD_LEFT), '0'), '.');
}

function att_hours(int $minutes): string
{
    return intdiv($minutes, 60) . 'h ' . str_pad((string)($minutes % 60), 2, '0', STR_PAD_LEFT) . 'm';
}

/* ======================================================================
 | Periods and verified reports
 * ==================================================================== */

/** The day of the latest punch of these staff (null: everybody), or null when there is none. Numbers of others do not count. */
function att_last_day(mysqli $conn, ?array $users): ?string
{
    if ($users === []) {
        return null;
    }
    $who = $users === null ? '> 0' : 'IN (' . implode(',', array_map('intval', $users)) . ')';
    $last = hr_row($conn, "SELECT GREATEST(COALESCE((SELECT MAX(e.event_at) FROM att_events e JOIN att_people p ON p.device_user = e.device_user WHERE e.voided_at IS NULL AND p.user_id $who), '1970-01-01'),
        COALESCE((SELECT MAX(c.event_at) FROM att_events c WHERE c.voided_at IS NULL AND c.user_id $who), '1970-01-01')) AS at");
    $day = substr((string)($last['at'] ?? ''), 0, 10);
    return $day > '1970-01-01' ? min($day, date('Y-m-d')) : null;
}

/** The week or month a date falls in. @return array{type:string,start:string,end:string,label:string} */
function att_period(mysqli $conn, string $type, string $date): array
{
    $d = new DateTimeImmutable(att_date($date) ?? 'today');
    if ($type === 'month') {
        return ['type' => 'month', 'start' => $d->format('Y-m-01'), 'end' => $d->format('Y-m-t'), 'label' => $d->format('F Y')];
    }
    $back = ((int)$d->format('N') - (int)att_settings($conn)['week_start'] + 7) % 7;
    $start = $d->modify("-$back days");
    $end = $start->modify('+6 days');
    return ['type' => 'week', 'start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d'), 'label' => $start->format('j M') . ' to ' . $end->format('j M Y')];
}

function att_report_latest(mysqli $conn, array $period): ?array
{
    return hr_row($conn, 'SELECT r.*, u.full_name AS verifier FROM att_reports r LEFT JOIN users u ON u.user_id = r.verified_by WHERE period_type = ? AND period_start = ? ORDER BY version DESC LIMIT 1', 'ss', [$period['type'], $period['start']]);
}

/** @return array<int,array> user_id => saved row */
function att_report_rows(mysqli $conn, int $reportId): array
{
    return array_column(hr_rows($conn, 'SELECT * FROM att_report_rows WHERE report_id = ? ORDER BY department, staff_name', 'i', [$reportId]), null, 'user_id');
}

/** The columns a report saves, in att_report_rows order. */
function att_row_values(array $t): array
{
    return [(int)$t['scheduled'], (int)$t['eligible'], (int)$t['credited'], (int)$t['excused'], (int)$t['unresolved'], (int)$t['absent'], (int)($t['short'] ?? $t['short_days']), (int)$t['late'], (int)$t['early'], (int)$t['missing'], (int)$t['minutes'], (string)$t['state']];
}

/** Save the period as it stands now. People with unresolved days stay provisional in it. */
function att_verify(mysqli $conn, int $uid, string $type, string $start, string $note): array
{
    $set = att_settings($conn);
    $period = att_period($conn, $type === 'month' ? 'month' : 'week', $start);
    $today = (new DateTimeImmutable('now', new DateTimeZone($set['timezone'])))->format('Y-m-d');
    if ($set['policy_confirmed'] === '') {
        return hr_result(false, 'HR has to confirm the attendance policy under Settings first.');
    }
    if ($period['end'] >= $today) {
        return hr_result(false, 'This period is not over yet.');
    }
    $staff = att_staff($conn);
    $live = att_live($conn, $period, $staff);
    if (!$live) {
        return hr_result(false, 'Nobody was scheduled in this period.');
    }
    $conn->begin_transaction();
    try {
        $last = hr_row($conn, 'SELECT * FROM att_reports WHERE period_type = ? AND period_start = ? ORDER BY version DESC LIMIT 1 FOR UPDATE', 'ss', [$period['type'], $period['start']]);
        if ($last && !att_changed(att_report_rows($conn, (int)$last['report_id']), $live)) {
            $conn->rollback();
            return hr_result(false, 'Nothing changed since version ' . $last['version'] . '.');
        }
        if ($last && trim($note) === '') {
            $conn->rollback();
            return hr_result(false, 'Say why the verified report is being revised.');
        }
        $version = (int)($last['version'] ?? 0) + 1;
        $policy = json_encode(['settings' => $set, 'schedules' => array_values(att_schedules($conn))], JSON_UNESCAPED_UNICODE);
        $id = hr_exec($conn, 'INSERT INTO att_reports (period_type, period_start, period_end, version, previous_id, policy, verified_by, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', 'sssiisis', [$period['type'], $period['start'], $period['end'], $version, $last['report_id'] ?? null, $policy, $uid, mb_substr(trim($note), 0, 1000)]);
        foreach ($id ? $live : [] as $user => $l) {
            if (hr_exec($conn, 'INSERT INTO att_report_rows (report_id, user_id, staff_name, department, scheduled, eligible, credited, excused, unresolved, absent, short_days, late, early, missing, minutes, state) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', 'iissiiiiiiiiiiis', [$id, $user, $staff[$user]['name'], $staff[$user]['department'], ...att_row_values($l['total'])]) === false) {
                throw new RuntimeException('row not saved');
            }
        }
        if (!$id) {
            throw new RuntimeException('report not saved');
        }
        att_log($conn, $uid, 'Report verified', null, null, ['report' => $id, 'period' => $period['label'], 'version' => $version], $note);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('[staff-attendance] verify: ' . $e->getMessage());
        return hr_result(false, 'The report could not be saved. Please try again.');
    }
    return hr_result(true, "Report for {$period['label']} verified, version $version. Nobody has been told yet: release it to send advisories.", ['id' => $id]);
}

/** The figures as they are now, for everybody who was scheduled or came in. @return array<int,array> */
function att_live(mysqli $conn, array $period, ?array $staff = null): array
{
    return array_filter(att_compute($conn, att_still_listed($staff ?? att_staff($conn), $period['start']), $period['start'], $period['end']), static fn(array $l): bool => $l['total']['scheduled'] + $l['total']['extra'] > 0);
}

/** Every version of a period, newest first. */
function att_report_versions(mysqli $conn, array $period): array
{
    return hr_rows($conn, 'SELECT r.*, v.full_name AS verifier, l.full_name AS releaser, (SELECT COUNT(*) FROM att_advisories a WHERE a.report_id = r.report_id) AS messages FROM att_reports r LEFT JOIN users v ON v.user_id = r.verified_by LEFT JOIN users l ON l.user_id = r.released_by WHERE r.period_type = ? AND r.period_start = ? ORDER BY r.version DESC', 'ss', [$period['type'], $period['start']]);
}

/** Do the live figures differ from a saved report? */
function att_changed(array $saved, array $live): bool
{
    if (array_diff(array_keys($live), array_keys($saved)) || array_diff(array_keys($saved), array_keys($live))) {
        return true;
    }
    foreach ($live as $user => $l) {
        if (att_row_values($saved[$user]) !== att_row_values($l['total'])) {
            return true;
        }
    }
    return false;
}

/* ======================================================================
 | Advisories
 * ==================================================================== */

/** The text, from verified figures only. No reasons are guessed and nobody else is mentioned. */
function att_advice_text(array $row, string $period, int $target): string
{
    $facts = [];
    foreach (['absent' => ['day without attendance', 'days without attendance'], 'short_days' => ['day shorter than required', 'days shorter than required'], 'late' => ['late arrival', 'late arrivals'], 'early' => ['early departure', 'early departures']] as $k => [$one, $many]) {
        if ((int)$row[$k] > 0) {
            $facts[] = $row[$k] . ' ' . ((int)$row[$k] === 1 ? $one : $many);
        }
    }
    return strtr(ATT_ADVICE, ['{name}' => $row['staff_name'], '{period}' => $period, '{percent}' => att_percent((int)$row['credited'], (int)$row['eligible']), '{target}' => (string)$target,
        '{facts}' => "\n\nYou attended {$row['credited']} of {$row['eligible']} working days." . ($facts ? ' The records show ' . implode(', ', $facts) . '.' : '')]);
}

/**
 * Release the newest verified version: one message for each person strictly below the target.
 * For a revised report the earlier message is corrected, withdrawn, or left alone when nothing changed.
 */
function att_release(mysqli $conn, int $uid, int $reportId): array
{
    $report = hr_row($conn, 'SELECT * FROM att_reports WHERE report_id = ?', 'i', [$reportId]);
    if (!$report) {
        return hr_result(false, 'Report not found.');
    }
    $period = att_period($conn, (string)$report['period_type'], (string)$report['period_start']);
    $target = (int)(json_decode((string)$report['policy'], true)['settings']['target'] ?? 80);
    if ($report['released_at'] === null && att_changed(att_report_rows($conn, $reportId), att_live($conn, $period))) {
        return hr_result(false, 'Records changed after this version was verified. Verify a new version first, so that nobody is told an old figure.');
    }
    $made = 0;
    $conn->begin_transaction();
    try {
        $newest = hr_row($conn, 'SELECT report_id, released_at FROM att_reports WHERE period_type = ? AND period_start = ? ORDER BY version DESC LIMIT 1 FOR UPDATE', 'ss', [$report['period_type'], $report['period_start']]);
        if ((int)$newest['report_id'] !== $reportId || $newest['released_at'] !== null) {
            $conn->rollback();
            return hr_result(false, $newest['released_at'] !== null && (int)$newest['report_id'] === $reportId ? 'This report was already released.' : 'There is a newer version of this report. Release that one.');
        }
        $earlier = [];
        foreach (hr_rows($conn, 'SELECT a.* FROM att_advisories a JOIN att_reports r ON r.report_id = a.report_id WHERE r.period_type = ? AND r.period_start = ? ORDER BY a.advisory_id', 'ss', [$report['period_type'], $report['period_start']]) as $a) {
            $earlier[(int)$a['user_id']] = $a;
        }
        $rows = att_report_rows($conn, $reportId);
        foreach ($rows as $user => $row) {
            $was = $earlier[$user] ?? null;
            $standing = $was && $was['kind'] !== 'Withdrawal' ? $was : null;
            $percent = att_percent((int)$row['credited'], (int)$row['eligible']);
            if ($row['state'] === 'Below target') {
                if ($standing && (int)$standing['credited'] === (int)$row['credited'] && (int)$standing['eligible'] === (int)$row['eligible']) {
                    continue; // they already have this message
                }
                $kind = $standing ? 'Correction' : 'Advice';
                $body = ($standing ? "This replaces our earlier message about {$period['label']}. Your attendance was checked again.\n\n" : '') . att_advice_text($row, $period['label'], $target);
            } elseif ($standing && in_array($row['state'], ['Meets target', 'N/A', 'Provisional'], true)) {
                $kind = 'Withdrawal';
                $body = "Dear {$row['staff_name']},\n\nPlease ignore our earlier message about your attendance for {$period['label']}. Your records were checked again" . ($row['state'] === 'Meets target' ? " and your attendance was $percent%, which meets the target." : ($row['state'] === 'N/A' ? ' and no working days counted in that period.' : ' and are still being verified.')) . "\n\nWe are sorry for the mistake.";
            } else {
                continue;
            }
            if (!hr_exec($conn, 'INSERT INTO att_advisories (report_id, user_id, kind, previous_id, credited, eligible, body) VALUES (?, ?, ?, ?, ?, ?, ?)', 'iisiiis', [$reportId, $user, $kind, $standing['advisory_id'] ?? null, (int)$row['credited'], (int)$row['eligible'], $body])) {
                throw new RuntimeException('advisory not saved');
            }
            $made++;
        }
        hr_exec($conn, 'UPDATE att_reports SET released_by = ?, released_at = NOW() WHERE report_id = ?', 'ii', [$uid, $reportId]);
        att_log($conn, $uid, 'Report released', null, null, ['report' => $reportId, 'messages' => $made]);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('[staff-attendance] release: ' . $e->getMessage());
        return hr_result(false, 'The report could not be released. Nobody was told. Please try again.');
    }
    $failed = att_deliver($conn, $reportId);
    return hr_result(true, 'Report released. ' . ($made === 1 ? '1 message was made.' : "$made messages were made.") . ($failed ? " $failed could not be sent by email; see Advisories to try again." : ''));
}

/** Send what is still waiting or failed for a report. Returns how many emails failed. */
function att_deliver(mysqli $conn, int $reportId): int
{
    $email = att_settings($conn)['send_email'] === '1';
    $failed = 0;
    foreach (hr_rows($conn, "SELECT a.*, u.email, u.full_name FROM att_advisories a JOIN users u ON u.user_id = a.user_id WHERE a.report_id = ? AND (a.bell_state IN ('Waiting', 'Failed') OR a.email_state IN ('Waiting', 'Failed'))", 'i', [$reportId]) as $a) {
        $id = (int)$a['advisory_id'];
        // Claimed by its number of tries, so two people pressing the button do not send it twice.
        if (hr_exec($conn, 'UPDATE att_advisories SET tries = tries + 1 WHERE advisory_id = ? AND tries = ?', 'ii', [$id, (int)$a['tries']]) !== 1) {
            continue;
        }
        $bell = $a['bell_state'];
        if ($bell !== 'Sent') {
            $bell = notify_user((int)$a['user_id'], 'A message about your attendance', 'HR has sent you a message about your attendance. Open My Attendance to read it.', 'info', $id, 'attendance_advice') ? 'Sent' : 'Failed';
        }
        $mail = $a['email_state'];
        if ($mail !== 'Sent') {
            $mail = !$email ? 'Off' : (hr_email((string)$a['email'], (string)$a['full_name'], 'A message about your attendance', hr_text_html((string)$a['body'])) ? 'Sent' : 'Failed');
        }
        $failed += $mail === 'Failed' ? 1 : 0;
        hr_exec($conn, "UPDATE att_advisories SET bell_state = ?, email_state = ?, sent_at = IF(? = 'Sent' OR ? = 'Sent', COALESCE(sent_at, NOW()), sent_at) WHERE advisory_id = ?", 'ssssi', [$bell, $mail, $bell, $mail, $id]);
    }
    return $failed;
}

/* ======================================================================
 | Corrections and day records
 * ==================================================================== */

/** A person asks HR to correct one of their own days. */
function att_request(mysqli $conn, int $uid, array $post): array
{
    $date = att_date($post['work_date'] ?? '');
    $kind = (string)($post['kind'] ?? '');
    $reason = mb_substr(trim((string)($post['reason'] ?? '')), 0, 1000);
    $value = '';
    if (in_array($kind, ['in', 'out'], true)) {
        $value = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)($post['time'] ?? '')) ? (string)$post['time'] : '';
    } elseif ($kind === 'day') {
        $value = isset(ATT_DAY_KINDS[$post['day_kind'] ?? '']) && $post['day_kind'] !== 'Absent' ? (string)$post['day_kind'] : '';
    }
    if (!$date || $date > date('Y-m-d') || $date < date('Y-m-d', strtotime('-1 year')) || $value === '' || $reason === '') {
        return hr_result(false, 'Choose the day, what should be corrected and the time or kind of work, and give the reason.');
    }
    if (hr_row($conn, "SELECT 1 AS x FROM att_corrections WHERE user_id = ? AND work_date = ? AND kind = ? AND status = 'Pending'", 'iss', [$uid, $date, $kind])) {
        return hr_result(false, 'You already asked for this correction. HR has not decided yet.');
    }
    $id = hr_exec($conn, 'INSERT INTO att_corrections (user_id, work_date, kind, value, reason, requested_by) VALUES (?, ?, ?, ?, ?, ?)', 'issssi', [$uid, $date, $kind, $value, $reason, $uid]);
    if (!$id) {
        return hr_result(false, 'Your request could not be saved. Please try again.');
    }
    foreach (leave_hr_users($conn) as $hr) {
        if ((int)$hr['user_id'] !== $uid) {
            notify_user((int)$hr['user_id'], 'Attendance correction to decide', att_name($conn, $uid) . ' asked for a correction for ' . date('j M Y', (int)strtotime($date)) . '.', 'warning', $id, 'attendance_correction');
        }
    }
    return hr_result(true, 'Sent to HR. You will hear when it is decided.');
}

/** HR decides a request, never their own. */
function att_decide(mysqli $conn, int $uid, int $id, bool $accept, string $note): array
{
    $note = mb_substr(trim($note), 0, 1000);
    if (!$accept && $note === '') {
        return hr_result(false, 'Say why it is refused.');
    }
    $conn->begin_transaction();
    try {
        $c = hr_row($conn, "SELECT * FROM att_corrections WHERE correction_id = ? AND status = 'Pending' FOR UPDATE", 'i', [$id]);
        if (!$c || (int)$c['user_id'] === $uid) {
            $conn->rollback();
            return hr_result(false, $c ? 'Someone else in HR has to decide your own request.' : 'This request was already decided.');
        }
        if ($accept) {
            att_apply($conn, $uid, $c);
        }
        hr_exec($conn, 'UPDATE att_corrections SET status = ?, decided_by = ?, decided_at = NOW(), decision_note = ? WHERE correction_id = ?', 'sisi', [$accept ? 'Accepted' : 'Refused', $uid, $note, $id]);
        att_log($conn, $uid, $accept ? 'Correction accepted' : 'Correction refused', (int)$c['user_id'], null, array_intersect_key($c, array_flip(['correction_id', 'work_date', 'kind', 'value'])), $note !== '' ? $note : (string)$c['reason']);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('[staff-attendance] decide: ' . $e->getMessage());
        return hr_result(false, 'The decision could not be saved. Please try again.');
    }
    notify_user((int)$c['user_id'], 'Attendance correction ' . ($accept ? 'accepted' : 'refused'), 'Your request for ' . date('j M Y', (int)strtotime($c['work_date'])) . ' was ' . ($accept ? 'accepted.' : 'refused. Reason: ' . $note), $accept ? 'success' : 'warning', $id, 'attendance');
    return hr_result(true, $accept ? 'Correction accepted.' : 'Correction refused.');
}

/** HR corrects a day directly. Device records stay; a removed punch is only marked. */
function att_correct(mysqli $conn, int $uid, array $post): array
{
    $user = (int)($post['user_id'] ?? 0);
    $kind = (string)($post['kind'] ?? '');
    $reason = mb_substr(trim((string)($post['reason'] ?? '')), 0, 500);
    $from = att_date($post['work_date'] ?? '');
    $to = $kind === 'day' ? att_date($post['work_date_to'] ?? '') ?? $from : $from;
    $value = $kind === 'day' ? (string)($post['day_kind'] ?? '') : (string)($post['time'] ?? '');
    $valid = match ($kind) {
        'in', 'out' => (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value),
        'day' => isset(ATT_DAY_KINDS[$value]) || $value === 'Clear',
        'remove' => (int)($post['event_id'] ?? 0) > 0,
        default => false,
    };
    if ($user === $uid) {
        return hr_result(false, 'Someone else in HR has to correct your own attendance.');
    }
    if (!$valid || !$from || $to < $from || strtotime($to) - strtotime($from) > 92 * 86400 || $reason === '' || !isset(att_staff($conn, [$user])[$user])) {
        return hr_result(false, 'Choose the person, the day and the correction, and give the reason.');
    }
    $conn->begin_transaction();
    try {
        for ($d = $from; $d <= $to; $d = date('Y-m-d', (int)strtotime("$d +1 day"))) {
            $c = ['user_id' => $user, 'work_date' => $d, 'kind' => $kind, 'value' => $value, 'event_id' => (int)($post['event_id'] ?? 0), 'reason' => $reason];
            $c['correction_id'] = hr_exec($conn, "INSERT INTO att_corrections (user_id, work_date, kind, value, event_id, reason, status, requested_by, decided_by, decided_at) VALUES (?, ?, ?, ?, NULLIF(?, 0), ?, 'Accepted', ?, ?, NOW())", 'isssisii', [$user, $d, $kind, $value, $c['event_id'], $reason, $uid, $uid]);
            att_apply($conn, $uid, $c);
        }
        att_log($conn, $uid, 'Attendance corrected', $user, null, ['from' => $from, 'to' => $to, 'kind' => $kind, 'value' => $value, 'event' => (int)($post['event_id'] ?? 0)], $reason);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('[staff-attendance] correct: ' . $e->getMessage());
        return hr_result(false, 'The correction could not be saved. Please try again.');
    }
    return hr_result(true, 'Correction saved.');
}

/** Carry a correction out. Inside the caller's transaction. */
function att_apply(mysqli $conn, int $uid, array $c): void
{
    $user = (int)$c['user_id'];
    $ok = match ($c['kind']) {
        'in', 'out' => hr_exec($conn, 'INSERT INTO att_events (user_id, event_at, event_type, device, event_key, correction_id) VALUES (?, ?, ?, \'Correction\', ?, ?)', 'isssi',
            [$user, "{$c['work_date']} {$c['value']}:00", $c['kind'], hash('sha256', 'correction|' . $c['correction_id']), (int)$c['correction_id']]),
        'remove' => hr_exec($conn, 'UPDATE att_events e LEFT JOIN att_people p ON p.device_user = e.device_user SET e.voided_by = ?, e.voided_at = NOW(), e.void_reason = ? WHERE e.event_id = ? AND e.voided_at IS NULL AND COALESCE(e.user_id, p.user_id) = ?', 'isii', [$uid, mb_substr((string)$c['reason'], 0, 500), (int)$c['event_id'], $user]) === 1,
        'day' => $c['value'] === 'Clear'
            ? hr_exec($conn, 'DELETE FROM att_days WHERE user_id = ? AND work_date = ?', 'is', [$user, $c['work_date']]) !== false
            : hr_exec($conn, 'INSERT INTO att_days (user_id, work_date, kind, reason, created_by) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE kind = VALUES(kind), reason = VALUES(reason), created_by = VALUES(created_by), created_at = NOW()', 'isssi', [$user, $c['work_date'], $c['value'], mb_substr((string)$c['reason'], 0, 500), $uid]) !== false,
        default => false,
    };
    if (!$ok) {
        throw new RuntimeException('correction not applied');
    }
}

/** HR confirms that days with no punches at all in a finished period were absences. Days with one punch stay open. */
function att_confirm_absent(mysqli $conn, int $uid, string $type, string $start, array $users, string $reason): array
{
    $reason = mb_substr(trim($reason), 0, 400);
    $period = att_period($conn, $type === 'month' ? 'month' : 'week', $start);
    $staff = att_staff($conn, array_map('intval', $users));
    unset($staff[$uid]);
    // Without a clock number there are never punches, so that says nothing about these people.
    $staff = array_intersect_key($staff, att_clocked($conn));
    if (!$staff || $reason === '') {
        return hr_result(false, 'Tick staff who have a clock number, and say how you checked.');
    }
    $n = 0;
    foreach (att_compute($conn, $staff, $period['start'], $period['end']) as $user => $l) {
        foreach ($l['days'] as $date => $day) {
            if ($day['state'] === 'unresolved' && $day['problem'] === 'No punches') {
                $n += att_correct($conn, $uid, ['user_id' => $user, 'work_date' => $date, 'kind' => 'day', 'day_kind' => 'Absent', 'reason' => $reason])['ok'] ? 1 : 0;
            }
        }
    }
    return hr_result(true, $n === 1 ? '1 day confirmed as absent.' : "$n days confirmed as absent.");
}
