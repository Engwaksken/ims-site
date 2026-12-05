<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Leave management
|--------------------------------------------------------------------------
| Page: leave.php
|   view=mine       every staff member: balances, request leave, my requests
|   view=approvals  supervisors (for their reports) and HR: decide requests
|   view=dashboard  HR / Admin / Executive Director: who is on leave now,
|                   when they return, upcoming leave, balances for all staff
|   view=setup      HR: leave types and entitlements, public holidays,
|                   balance adjustments, record leave on behalf of staff
|
| Balance for a year = entitlement (hr_leave_types.days_per_year)
|                      + adjustments for that year (carry-over, opening
|                        balances, pro-rating; may be negative)
|                      - approved leave starting in that year.
| Pending requests are shown separately and reserved when a new request is
| checked against the balance.
|
| Days are working days: Monday-Friday, excluding hr_leave_holidays.
| Approver: the staff member's supervisor (employee_directory.supervisor_id);
| HR (leave.manage) can decide any request.
|
| Tables are created on first use (leave_ensure_schema) and by
| database/migrations/2026_12_05_leave_management.sql.
*/

require_once __DIR__ . '/hr.php';

const LEAVE_STATUSES = [
    'Pending'   => 'badge-warning',
    'Approved'  => 'badge-success',
    'Rejected'  => 'badge-danger',
    'Cancelled' => 'badge-secondary',
];

/** Seeded on first run only; HR edits them under Leave > Setup. */
const LEAVE_DEFAULT_TYPES = [
    // name, days per year, tracks balance, paid, sort
    ['Annual leave', 21, 1, 1, 10],
    ['Sick leave', 0, 0, 1, 20],
    ['Maternity leave', 60, 1, 1, 30],
    ['Paternity leave', 4, 1, 1, 40],
    ['Compassionate leave', 0, 0, 1, 50],
    ['Study leave', 0, 0, 1, 60],
    ['Unpaid leave', 0, 0, 0, 70],
];

function leave_can_manage(): bool
{
    return ims_allowed('leave.manage', ['Administrator', 'HR'], 'Manage leave: types, holidays, balances, decide any request');
}

function leave_can_view_all(): bool
{
    return leave_can_manage()
        || ims_allowed('leave.view_all', ['Administrator', 'HR', 'Executive Director'], 'View the leave dashboard and every staff member\'s leave balance');
}

/* ======================================================================
 | Schema
 * ==================================================================== */

function leave_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    if (!hr_ensure_schema($conn)) {
        return $ready = false;
    }

    $tables = [
        "CREATE TABLE IF NOT EXISTS hr_leave_types (
            type_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(80) NOT NULL,
            days_per_year DECIMAL(5,1) NOT NULL DEFAULT 0,
            tracks_balance TINYINT(1) NOT NULL DEFAULT 1,
            is_paid TINYINT(1) NOT NULL DEFAULT 1,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            sort_order SMALLINT NOT NULL DEFAULT 0,
            PRIMARY KEY (type_id),
            UNIQUE KEY uq_hr_leave_type_name (name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS hr_leave_requests (
            request_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT NOT NULL,
            type_id INT UNSIGNED NOT NULL,
            start_date DATE NOT NULL,
            end_date DATE NOT NULL,
            half_day TINYINT(1) NOT NULL DEFAULT 0,
            days DECIMAL(5,1) NOT NULL,
            reason VARCHAR(1000) NULL,
            cover_user_id INT NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'Pending',
            approver_id INT NULL,
            decided_by INT NULL,
            decided_at DATETIME NULL,
            decision_note VARCHAR(500) NULL,
            created_by INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (request_id),
            KEY idx_hr_leave_user (user_id, start_date),
            KEY idx_hr_leave_dates (status, start_date, end_date),
            KEY idx_hr_leave_approver (approver_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS hr_leave_adjustments (
            adjustment_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT NOT NULL,
            type_id INT UNSIGNED NOT NULL,
            leave_year SMALLINT UNSIGNED NOT NULL,
            days DECIMAL(5,1) NOT NULL,
            note VARCHAR(255) NULL,
            created_by INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (adjustment_id),
            KEY idx_hr_leave_adj (user_id, type_id, leave_year)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS hr_leave_holidays (
            holiday_date DATE NOT NULL,
            name VARCHAR(120) NOT NULL,
            PRIMARY KEY (holiday_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    try {
        foreach ($tables as $sql) {
            if (!$conn->query($sql)) {
                error_log('leave_ensure_schema: ' . $conn->error);
                return $ready = false;
            }
        }
        $has = $conn->query('SELECT 1 FROM hr_leave_types LIMIT 1');
        if ($has && $has->num_rows === 0) {
            foreach (LEAVE_DEFAULT_TYPES as [$name, $days, $tracks, $paid, $sort]) {
                hr_exec($conn, 'INSERT IGNORE INTO hr_leave_types (name, days_per_year, tracks_balance, is_paid, sort_order) VALUES (?, ?, ?, ?, ?)', 'sdiii', [$name, (float)$days, $tracks, $paid, $sort]);
            }
        }
    } catch (Throwable $e) {
        error_log('leave_ensure_schema: ' . $e->getMessage());
        return $ready = false;
    }

    return $ready = true;
}

/* ======================================================================
 | Dates and working days
 * ==================================================================== */

function leave_valid_date(string $d): ?string
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d ? $d : null;
}

/** Holiday dates (Y-m-d => name) between two dates inclusive. */
function leave_holidays_between(mysqli $conn, string $from, string $to): array
{
    $out = [];
    foreach (hr_rows($conn, 'SELECT holiday_date, name FROM hr_leave_holidays WHERE holiday_date BETWEEN ? AND ?', 'ss', [$from, $to]) as $h) {
        $out[(string)$h['holiday_date']] = (string)$h['name'];
    }
    return $out;
}

function leave_is_working_day(DateTimeImmutable $d, array $holidays): bool
{
    return (int)$d->format('N') <= 5 && !isset($holidays[$d->format('Y-m-d')]);
}

/** Working days from $from to $to inclusive. */
function leave_working_days(mysqli $conn, string $from, string $to): int
{
    if ($to < $from) {
        return 0;
    }
    $holidays = leave_holidays_between($conn, $from, $to);
    $n = 0;
    $d = new DateTimeImmutable($from);
    $end = new DateTimeImmutable($to);
    while ($d <= $end) {
        if (leave_is_working_day($d, $holidays)) {
            $n++;
        }
        $d = $d->modify('+1 day');
    }
    return $n;
}

/** First working day after $endDate: the day the person is back at work. */
function leave_return_date(mysqli $conn, string $endDate): string
{
    $d = (new DateTimeImmutable($endDate))->modify('+1 day');
    $holidays = leave_holidays_between($conn, $d->format('Y-m-d'), $d->modify('+60 days')->format('Y-m-d'));
    for ($i = 0; $i < 60 && !leave_is_working_day($d, $holidays); $i++) {
        $d = $d->modify('+1 day');
    }
    return $d->format('Y-m-d');
}

function leave_fmt_date(?string $d): string
{
    return $d ? date('D j M Y', strtotime($d)) : '-';
}

function leave_fmt_days(float|string|null $n): string
{
    $n = (float)$n;
    return rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.');
}

/* ======================================================================
 | Types, holidays
 * ==================================================================== */

function leave_types(mysqli $conn, bool $activeOnly = true): array
{
    return hr_rows($conn, 'SELECT * FROM hr_leave_types' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort_order, name');
}

function leave_save_types(mysqli $conn, array $post): array
{
    $saved = 0;
    foreach ((array)($post['types'] ?? []) as $id => $t) {
        $name = mb_substr(trim((string)($t['name'] ?? '')), 0, 80);
        if ($name === '') {
            continue;
        }
        $days = max(0, min(366, (float)($t['days_per_year'] ?? 0)));
        $vals = [$name, $days, empty($t['tracks_balance']) ? 0 : 1, empty($t['is_paid']) ? 0 : 1, empty($t['is_active']) ? 0 : 1, (int)($t['sort_order'] ?? 0)];
        if ($id === 'new') {
            $ok = hr_exec($conn, 'INSERT INTO hr_leave_types (name, days_per_year, tracks_balance, is_paid, is_active, sort_order) VALUES (?, ?, ?, ?, ?, ?)', 'sdiiii', $vals);
        } else {
            $vals[] = (int)$id;
            $ok = hr_exec($conn, 'UPDATE hr_leave_types SET name = ?, days_per_year = ?, tracks_balance = ?, is_paid = ?, is_active = ?, sort_order = ? WHERE type_id = ?', 'sdiiiii', $vals);
        }
        if ($ok !== false) {
            $saved++;
        }
    }
    return $saved ? hr_result(true, 'Leave types saved.') : hr_result(false, 'Nothing was saved. Leave type names must be unique.');
}

function leave_holidays(mysqli $conn, int $year): array
{
    return hr_rows($conn, 'SELECT holiday_date, name FROM hr_leave_holidays WHERE YEAR(holiday_date) = ? ORDER BY holiday_date', 'i', [$year]);
}

function leave_add_holiday(mysqli $conn, string $date, string $name): array
{
    $date = leave_valid_date($date);
    $name = mb_substr(trim($name), 0, 120);
    if (!$date || $name === '') {
        return hr_result(false, 'Enter a date and a name for the holiday.');
    }
    hr_exec($conn, 'INSERT INTO hr_leave_holidays (holiday_date, name) VALUES (?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name)', 'ss', [$date, $name]);
    return hr_result(true, 'Holiday saved. Leave already requested over this date keeps its original day count.');
}

function leave_delete_holiday(mysqli $conn, string $date): array
{
    $date = leave_valid_date($date);
    if ($date) {
        hr_exec($conn, 'DELETE FROM hr_leave_holidays WHERE holiday_date = ?', 's', [$date]);
    }
    return hr_result(true, 'Holiday removed.');
}

/* ======================================================================
 | People
 * ==================================================================== */

/** Staff with name, department, supervisor (from the latest employee profile). */
function leave_staff(mysqli $conn): array
{
    $out = [];
    foreach (hr_employees($conn) as $e) {
        $out[(int)$e['user_id']] = $e;
    }
    return $out;
}

function leave_supervisor_id(mysqli $conn, int $userId): int
{
    $r = hr_row($conn, 'SELECT supervisor_id FROM employee_directory WHERE user_id = ? ORDER BY employee_id DESC LIMIT 1', 'i', [$userId]);
    return (int)($r['supervisor_id'] ?? 0);
}

/** User ids whose latest profile names $uid as supervisor. */
function leave_reports_of(mysqli $conn, int $uid): array
{
    $rows = hr_rows(
        $conn,
        'SELECT ed.user_id FROM employee_directory ed
          WHERE ed.supervisor_id = ? AND ed.employee_id = (SELECT MAX(e2.employee_id) FROM employee_directory e2 WHERE e2.user_id = ed.user_id)',
        'i',
        [$uid]
    );
    return array_map(fn($r) => (int)$r['user_id'], $rows);
}

/** Users who hold leave.manage by default (to notify when a person has no supervisor). */
function leave_hr_users(mysqli $conn): array
{
    return hr_rows($conn, "SELECT user_id, full_name, email FROM users WHERE is_active = 1 AND role = 'HR'")
        ?: hr_rows($conn, "SELECT user_id, full_name, email FROM users WHERE is_active = 1 AND role = 'Administrator'");
}

/* ======================================================================
 | Balances
 * ==================================================================== */

/**
 * Balances for one year: [user_id][type_id] => entitlement, adjustment,
 * taken, pending, remaining. Only types that track a balance.
 */
function leave_balances(mysqli $conn, int $year, array $userIds = []): array
{
    $types = array_filter(leave_types($conn), fn($t) => (int)$t['tracks_balance'] === 1);
    if (!$types) {
        return [];
    }
    $userFilter = '';
    $uTypes = '';
    $uParams = [];
    if ($userIds) {
        $userIds = array_values(array_map('intval', $userIds));
        $userFilter = ' AND user_id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')';
        $uTypes = str_repeat('i', count($userIds));
        $uParams = $userIds;
    }

    $adj = [];
    foreach (hr_rows($conn, 'SELECT user_id, type_id, SUM(days) AS d FROM hr_leave_adjustments WHERE leave_year = ?' . $userFilter . ' GROUP BY user_id, type_id', 'i' . $uTypes, array_merge([$year], $uParams)) as $r) {
        $adj[(int)$r['user_id']][(int)$r['type_id']] = (float)$r['d'];
    }
    $used = [];
    foreach (hr_rows(
        $conn,
        "SELECT user_id, type_id, SUM(CASE WHEN status = 'Approved' THEN days ELSE 0 END) AS taken,
                SUM(CASE WHEN status = 'Pending' THEN days ELSE 0 END) AS pending
           FROM hr_leave_requests WHERE YEAR(start_date) = ? AND status IN ('Approved', 'Pending')" . $userFilter . '
          GROUP BY user_id, type_id',
        'i' . $uTypes,
        array_merge([$year], $uParams)
    ) as $r) {
        $used[(int)$r['user_id']][(int)$r['type_id']] = [(float)$r['taken'], (float)$r['pending']];
    }

    $ids = $userIds ?: array_keys(leave_staff($conn));
    $out = [];
    foreach ($ids as $uid) {
        foreach ($types as $t) {
            $tid = (int)$t['type_id'];
            $ent = (float)$t['days_per_year'];
            $a = $adj[$uid][$tid] ?? 0.0;
            [$taken, $pending] = $used[$uid][$tid] ?? [0.0, 0.0];
            $out[$uid][$tid] = [
                'entitlement' => $ent,
                'adjustment' => $a,
                'taken' => $taken,
                'pending' => $pending,
                'remaining' => $ent + $a - $taken,
            ];
        }
    }
    return $out;
}

function leave_adjust(mysqli $conn, array $post, int $uid): array
{
    $userIds = array_filter(array_map('intval', (array)($post['user_ids'] ?? [])));
    $typeId = (int)($post['type_id'] ?? 0);
    $year = (int)($post['leave_year'] ?? date('Y'));
    $days = round((float)($post['days'] ?? 0) * 2) / 2;
    $note = mb_substr(trim((string)($post['note'] ?? '')), 0, 255);
    if (!$userIds || !$typeId || $days == 0.0 || $year < 2000 || $year > 2100) {
        return hr_result(false, 'Choose staff, a leave type and a non-zero number of days (use a minus sign to deduct).');
    }
    if ($note === '') {
        return hr_result(false, 'Add a short note explaining the adjustment, e.g. "Carried over from last year".');
    }
    $n = 0;
    foreach ($userIds as $u) {
        if (hr_exec($conn, 'INSERT INTO hr_leave_adjustments (user_id, type_id, leave_year, days, note, created_by) VALUES (?, ?, ?, ?, ?, ?)', 'iiidsi', [$u, $typeId, $year, $days, $note, $uid]) !== false) {
            $n++;
        }
    }
    return hr_result($n > 0, $n . ' balance adjustment' . ($n === 1 ? '' : 's') . ' saved.');
}

function leave_adjustments(mysqli $conn, int $year): array
{
    return hr_rows(
        $conn,
        'SELECT a.*, t.name AS type_name, u.full_name AS user_name, c.full_name AS created_by_name
           FROM hr_leave_adjustments a
           JOIN hr_leave_types t ON t.type_id = a.type_id
           LEFT JOIN users u ON u.user_id = a.user_id
           LEFT JOIN users c ON c.user_id = a.created_by
          WHERE a.leave_year = ? ORDER BY a.created_at DESC LIMIT 300',
        'i',
        [$year]
    );
}

function leave_delete_adjustment(mysqli $conn, int $id): array
{
    hr_exec($conn, 'DELETE FROM hr_leave_adjustments WHERE adjustment_id = ?', 'i', [$id]);
    return hr_result(true, 'Adjustment removed.');
}

/* ======================================================================
 | Requests
 * ==================================================================== */

const LEAVE_REQUEST_SELECT = "SELECT r.*, t.name AS type_name, t.tracks_balance,
        u.full_name AS user_name, u.email AS user_email,
        a.full_name AS approver_name, d.full_name AS decided_by_name, c.full_name AS cover_name
   FROM hr_leave_requests r
   JOIN hr_leave_types t ON t.type_id = r.type_id
   LEFT JOIN users u ON u.user_id = r.user_id
   LEFT JOIN users a ON a.user_id = r.approver_id
   LEFT JOIN users d ON d.user_id = r.decided_by
   LEFT JOIN users c ON c.user_id = r.cover_user_id";

function leave_request(mysqli $conn, int $id): ?array
{
    return hr_row($conn, LEAVE_REQUEST_SELECT . ' WHERE r.request_id = ?', 'i', [$id]);
}

function leave_my_requests(mysqli $conn, int $uid): array
{
    return hr_rows($conn, LEAVE_REQUEST_SELECT . ' WHERE r.user_id = ? ORDER BY r.start_date DESC LIMIT 200', 'i', [$uid]);
}

/** Pending requests $uid may decide (all of them for HR). */
function leave_pending_for(mysqli $conn, int $uid, bool $isManager): array
{
    if ($isManager) {
        return hr_rows($conn, LEAVE_REQUEST_SELECT . " WHERE r.status = 'Pending' ORDER BY r.start_date");
    }
    return hr_rows($conn, LEAVE_REQUEST_SELECT . " WHERE r.status = 'Pending' AND r.approver_id = ? AND r.user_id <> ? ORDER BY r.start_date", 'ii', [$uid, $uid]);
}

/** Recently decided requests visible to $uid in the approvals view. */
function leave_decided_for(mysqli $conn, int $uid, bool $isManager): array
{
    if ($isManager) {
        return hr_rows($conn, LEAVE_REQUEST_SELECT . " WHERE r.status <> 'Pending' ORDER BY COALESCE(r.decided_at, r.created_at) DESC LIMIT 100");
    }
    return hr_rows($conn, LEAVE_REQUEST_SELECT . " WHERE r.status <> 'Pending' AND (r.approver_id = ? OR r.decided_by = ?) AND r.user_id <> ? ORDER BY COALESCE(r.decided_at, r.created_at) DESC LIMIT 100", 'iii', [$uid, $uid, $uid]);
}

function leave_can_decide(mysqli $conn, array $req, int $uid, bool $isManager): bool
{
    if ((int)$req['user_id'] === $uid) {
        return false; // nobody approves their own leave
    }
    return $isManager || (int)$req['approver_id'] === $uid || leave_supervisor_id($conn, (int)$req['user_id']) === $uid;
}

/**
 * Create a request. $onBehalf: HR recording leave for someone (approved at
 * once, balance check skipped so past leave can be entered).
 */
function leave_submit(mysqli $conn, array $post, int $actorId, ?int $forUserId = null): array
{
    $onBehalf = $forUserId !== null;
    $userId = $onBehalf ? $forUserId : $actorId;
    $typeId = (int)($post['type_id'] ?? 0);
    $start = leave_valid_date((string)($post['start_date'] ?? ''));
    $end = leave_valid_date((string)($post['end_date'] ?? '')) ?? $start;
    $halfDay = !empty($post['half_day']) && $start === $end ? 1 : 0;
    $reason = mb_substr(trim((string)($post['reason'] ?? '')), 0, 1000);
    $cover = (int)($post['cover_user_id'] ?? 0) ?: null;

    $type = hr_row($conn, 'SELECT * FROM hr_leave_types WHERE type_id = ? AND is_active = 1', 'i', [$typeId]);
    if ($userId <= 0 || !$type) {
        return hr_result(false, 'Choose a member of staff and a leave type.');
    }
    if (!$start || !$end || $end < $start) {
        return hr_result(false, 'Enter a valid start date and an end date on or after it.');
    }
    if (!$onBehalf && $start < date('Y-m-d', strtotime('-30 days'))) {
        return hr_result(false, 'Leave that started more than 30 days ago has to be recorded by HR.');
    }
    if (substr($start, 0, 4) !== substr($end, 0, 4)) {
        return hr_result(false, 'Leave cannot run across the new year. Split it into two requests, one for each year.');
    }
    $days = (float)leave_working_days($conn, $start, $end);
    if ($days <= 0) {
        return hr_result(false, 'Those dates are all weekends or public holidays, so no leave days are needed.');
    }
    if ($halfDay) {
        $days = 0.5;
    }
    if ($cover === $userId) {
        $cover = null;
    }

    $clash = hr_row(
        $conn,
        "SELECT r.start_date, r.end_date, t.name FROM hr_leave_requests r JOIN hr_leave_types t ON t.type_id = r.type_id
          WHERE r.user_id = ? AND r.status IN ('Pending', 'Approved') AND r.start_date <= ? AND r.end_date >= ? LIMIT 1",
        'iss',
        [$userId, $end, $start]
    );
    if ($clash) {
        return hr_result(false, 'These dates overlap ' . $clash['name'] . ' already booked from ' . leave_fmt_date($clash['start_date']) . ' to ' . leave_fmt_date($clash['end_date']) . '.');
    }

    if (!$onBehalf && (int)$type['tracks_balance'] === 1) {
        $bal = leave_balances($conn, (int)substr($start, 0, 4), [$userId])[$userId][$typeId] ?? null;
        if ($bal) {
            $available = $bal['remaining'] - $bal['pending'];
            if ($days > $available) {
                return hr_result(false, 'You have ' . leave_fmt_days(max(0, $available)) . ' day(s) of ' . $type['name'] . ' available for ' . substr($start, 0, 4) . ' (after pending requests) but asked for ' . leave_fmt_days($days) . '. Speak to HR if you think your balance is wrong.');
            }
        }
    }

    $approver = leave_supervisor_id($conn, $userId) ?: null;
    if ($approver === $userId) {
        $approver = null;
    }
    $status = $onBehalf ? 'Approved' : 'Pending';
    $id = hr_exec(
        $conn,
        'INSERT INTO hr_leave_requests (user_id, type_id, start_date, end_date, half_day, days, reason, cover_user_id, status, approver_id, decided_by, decided_at, decision_note, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ' . ($onBehalf ? 'NOW()' : 'NULL') . ', ?, ?)',
        'iissidsisiisi',
        [$userId, $typeId, $start, $end, $halfDay, $days, $reason, $cover, $status, $approver, $onBehalf ? $actorId : null, $onBehalf ? 'Recorded by HR' : null, $actorId]
    );
    if (!$id) {
        return hr_result(false, 'The leave could not be saved. Please try again.');
    }

    $req = leave_request($conn, (int)$id);
    if ($onBehalf) {
        return hr_result(true, 'Leave recorded for ' . ($req['user_name'] ?? 'the staff member') . ' (' . leave_fmt_days($days) . ' day(s)).');
    }
    leave_notify_approvers($conn, $req);
    return hr_result(true, 'Leave request sent for approval (' . leave_fmt_days($days) . ' working day(s)).');
}

function leave_period_text(array $r): string
{
    $txt = leave_fmt_date($r['start_date']);
    if ($r['end_date'] !== $r['start_date']) {
        $txt .= ' to ' . leave_fmt_date($r['end_date']);
    }
    return $txt . ' (' . leave_fmt_days($r['days']) . ' day' . ((float)$r['days'] == 1.0 ? '' : 's') . ($r['half_day'] ? ', half day' : '') . ')';
}

function leave_notify_approvers(mysqli $conn, ?array $req): void
{
    if (!$req) {
        return;
    }
    $recipients = [];
    if ((int)$req['approver_id'] > 0) {
        $recipients = hr_users_by_ids($conn, [(int)$req['approver_id']]);
    }
    if (!$recipients) {
        $recipients = leave_hr_users($conn); // nobody named as supervisor: HR decides
    }
    $title = 'Leave request from ' . $req['user_name'];
    $summary = $req['type_name'] . ': ' . leave_period_text($req);
    foreach ($recipients as $p) {
        if ((int)$p['user_id'] === (int)$req['user_id']) {
            continue;
        }
        notify_user((int)$p['user_id'], $title, $summary, 'info', (int)$req['request_id'], 'leave');
        hr_email(
            (string)$p['email'],
            (string)$p['full_name'],
            $title,
            '<p>' . hr_h($req['user_name']) . ' has asked for <strong>' . hr_h($summary) . '</strong>.</p>'
            . ($req['reason'] ? '<p>Reason: ' . hr_h($req['reason']) . '</p>' : '')
            . '<p><a href="' . hr_h(hr_app_url('leave?view=approvals')) . '">Open Leave approvals</a> to approve or decline it.</p>'
        );
    }
}

function leave_decide(mysqli $conn, array $ids, string $decision, string $note, int $uid, bool $isManager): array
{
    if (!in_array($decision, ['Approved', 'Rejected'], true)) {
        return hr_result(false, 'Unknown decision.');
    }
    $note = mb_substr(trim($note), 0, 500);
    if ($decision === 'Rejected' && $note === '') {
        return hr_result(false, 'Give a reason when declining leave so the staff member knows why.');
    }
    $done = 0;
    foreach (array_unique(array_map('intval', $ids)) as $id) {
        $req = leave_request($conn, $id);
        if (!$req || $req['status'] !== 'Pending' || !leave_can_decide($conn, $req, $uid, $isManager)) {
            continue;
        }
        if (hr_exec($conn, "UPDATE hr_leave_requests SET status = ?, decided_by = ?, decided_at = NOW(), decision_note = ? WHERE request_id = ? AND status = 'Pending'", 'sisi', [$decision, $uid, $note ?: null, $id])) {
            $done++;
            $word = $decision === 'Approved' ? 'approved' : 'declined';
            $msg = 'Your ' . $req['type_name'] . ' for ' . leave_period_text($req) . ' was ' . $word . '.';
            notify_user((int)$req['user_id'], 'Leave ' . $word, $msg . ($note ? ' ' . $note : ''), $decision === 'Approved' ? 'success' : 'warning', $id, 'leave');
            hr_email(
                (string)$req['user_email'],
                (string)$req['user_name'],
                'Your leave was ' . $word,
                '<p>' . hr_h($msg) . '</p>' . ($note ? '<p>Note: ' . hr_h($note) . '</p>' : '')
                . '<p><a href="' . hr_h(hr_app_url('leave')) . '">Open My leave</a> to see your balance.</p>'
            );
        }
    }
    if (!$done) {
        return hr_result(false, 'No requests were updated. They may already have been decided.');
    }
    return hr_result(true, $done . ' request' . ($done === 1 ? '' : 's') . ' ' . ($decision === 'Approved' ? 'approved' : 'declined') . '.');
}

/** The requester cancels a pending request or approved leave that has not started; HR can cancel any. */
function leave_cancel(mysqli $conn, int $id, int $uid, bool $isManager): array
{
    $req = leave_request($conn, $id);
    if (!$req || !in_array($req['status'], ['Pending', 'Approved'], true)) {
        return hr_result(false, 'That request cannot be cancelled.');
    }
    $own = (int)$req['user_id'] === $uid;
    if (!$isManager && !($own && ($req['status'] === 'Pending' || $req['start_date'] > date('Y-m-d')))) {
        return hr_result(false, 'Leave that has already started can only be cancelled by HR.');
    }
    hr_exec($conn, "UPDATE hr_leave_requests SET status = 'Cancelled', decided_by = ?, decided_at = NOW(), decision_note = ? WHERE request_id = ?", 'isi', [$uid, $own ? 'Cancelled by staff member' : 'Cancelled by HR', $id]);
    if (!$own) {
        notify_user((int)$req['user_id'], 'Leave cancelled', 'HR cancelled your ' . $req['type_name'] . ' for ' . leave_period_text($req) . '.', 'warning', $id, 'leave');
    } elseif ($req['status'] === 'Approved' && (int)$req['approver_id'] > 0) {
        notify_user((int)$req['approver_id'], 'Leave cancelled', $req['user_name'] . ' cancelled ' . $req['type_name'] . ' for ' . leave_period_text($req) . '.', 'info', $id, 'leave');
    }
    return hr_result(true, 'Leave cancelled. The days are back in the balance.');
}

/* ======================================================================
 | Dashboard
 * ==================================================================== */

/** Approved leave covering $date, with the return-to-work date. */
function leave_on_leave(mysqli $conn, string $date): array
{
    $rows = hr_rows($conn, LEAVE_REQUEST_SELECT . " WHERE r.status = 'Approved' AND r.start_date <= ? AND r.end_date >= ? ORDER BY r.end_date", 'ss', [$date, $date]);
    foreach ($rows as &$r) {
        $r['return_date'] = leave_return_date($conn, (string)$r['end_date']);
    }
    return $rows;
}

/** Approved and pending leave starting after $date and within $days days. */
function leave_upcoming(mysqli $conn, string $date, int $days): array
{
    $to = date('Y-m-d', strtotime($date . ' +' . $days . ' days'));
    $rows = hr_rows($conn, LEAVE_REQUEST_SELECT . " WHERE r.status IN ('Approved', 'Pending') AND r.start_date > ? AND r.start_date <= ? ORDER BY r.start_date", 'ss', [$date, $to]);
    foreach ($rows as &$r) {
        $r['return_date'] = leave_return_date($conn, (string)$r['end_date']);
    }
    return $rows;
}

function leave_pending_count(mysqli $conn): int
{
    return (int)(hr_row($conn, "SELECT COUNT(*) AS n FROM hr_leave_requests WHERE status = 'Pending'")['n'] ?? 0);
}

/** All requests in a year (for the dashboard history and CSV). */
function leave_year_requests(mysqli $conn, int $year, int $typeId = 0): array
{
    $sql = LEAVE_REQUEST_SELECT . ' WHERE YEAR(r.start_date) = ?';
    $types = 'i';
    $params = [$year];
    if ($typeId > 0) {
        $sql .= ' AND r.type_id = ?';
        $types .= 'i';
        $params[] = $typeId;
    }
    return hr_rows($conn, $sql . ' ORDER BY r.start_date DESC', $types, $params);
}
