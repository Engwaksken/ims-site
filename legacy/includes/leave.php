<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Leave management
|--------------------------------------------------------------------------
| Page: leave.php
|   view=mine       every staff member: balances, request leave, my requests
|   view=calendar   all staff: month calendar of approved leave (leave_calendar)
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

/** Roles that do not get leave (also roles based on them, and any role named like "intern"/"consultant"). */
const LEAVE_NO_LEAVE_ROLES = ['Consultant', 'Reviewer', 'Intern', 'Interne'];
/** Contract types that do not get leave (employee_directory.contract_type). */
const LEAVE_NO_LEAVE_CONTRACTS = ['Consultant', 'Internship'];
/** Leave limited to one gender: hr_leave_types.gender_only (NULL = everyone). */
const LEAVE_GENDERS = ['Female', 'Male'];
/** Most people one request can name as cover. */
const LEAVE_MAX_COVERS = 10;

function leave_can_manage(): bool
{
    return ims_allowed('leave.manage', ['Administrator', 'HR'], 'Manage leave: types, holidays, balances, decide any request');
}

function leave_can_view_all(): bool
{
    return leave_can_manage()
        || ims_allowed('leave.view_all', ['Administrator', 'HR', 'Executive Director'], 'View the leave dashboard and every staff member\'s leave balance');
}

/** Who is away and when. The kind of leave is private: see leave_calendar(). */
function leave_can_see_calendar(): bool
{
    return ims_allowed('leave.calendar', array_values(array_diff(IMS_STAFF_ROLES, ['Reviewer'])), 'See the leave calendar (names and dates of approved leave)');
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
        // 2026-12-11: gender-limited types (Maternity = Female, Paternity = Male).
        $col = $conn->query("SHOW COLUMNS FROM hr_leave_types LIKE 'gender_only'");
        if ($col && $col->num_rows === 0) {
            if (!$conn->query('ALTER TABLE hr_leave_types ADD COLUMN gender_only VARCHAR(10) NULL DEFAULT NULL')) {
                error_log('leave_ensure_schema: ' . $conn->error);
                return $ready = false;
            }
            $conn->query("UPDATE hr_leave_types SET gender_only = 'Female' WHERE name LIKE '%maternity%'");
            $conn->query("UPDATE hr_leave_types SET gender_only = 'Male' WHERE name LIKE '%paternity%'");
        }
        // 2026-12-11: several people can cover one request (cover_user_id keeps the first).
        if (!$conn->query("CREATE TABLE IF NOT EXISTS hr_leave_covers (
                request_id INT UNSIGNED NOT NULL,
                user_id INT NOT NULL,
                PRIMARY KEY (request_id, user_id),
                KEY idx_hr_leave_cover_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci")) {
            error_log('leave_ensure_schema: ' . $conn->error);
            return $ready = false;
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

/** $date itself when it is a working day, else the next working day. */
function leave_first_working_day(mysqli $conn, string $date): string
{
    $d = new DateTimeImmutable($date);
    $holidays = leave_holidays_between($conn, $date, $d->modify('+60 days')->format('Y-m-d'));
    for ($i = 0; $i < 60 && !leave_is_working_day($d, $holidays); $i++) {
        $d = $d->modify('+1 day');
    }
    return $d->format('Y-m-d');
}

/**
 * Last day of leave that starts on $start (a working day) and lasts $days
 * working days. A trailing half day (e.g. 2.5) ends on the 3rd working day.
 */
function leave_end_for_days(mysqli $conn, string $start, float $days): string
{
    $need = max(1, (int)ceil($days));
    $d = new DateTimeImmutable($start);
    // Generous window: weekends plus a few holidays.
    $holidays = leave_holidays_between($conn, $start, $d->modify('+' . ($need * 2 + 60) . ' days')->format('Y-m-d'));
    $count = 0;
    for ($i = 0; $i < 800; $i++) {
        if (leave_is_working_day($d, $holidays)) {
            $count++;
            if ($count >= $need) {
                break;
            }
        }
        $d = $d->modify('+1 day');
    }
    return $d->format('Y-m-d');
}

/** Public holidays (Y-m-d list) from the start of this year to the end of next, for the form's date maths. */
function leave_holiday_dates(mysqli $conn): array
{
    $from = date('Y') . '-01-01';
    $to = ((int)date('Y') + 1) . '-12-31';
    return array_keys(leave_holidays_between($conn, $from, $to));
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
        $gender = in_array($t['gender_only'] ?? '', LEAVE_GENDERS, true) ? (string)$t['gender_only'] : null;
        $vals = [$name, $days, empty($t['tracks_balance']) ? 0 : 1, empty($t['is_paid']) ? 0 : 1, empty($t['is_active']) ? 0 : 1, (int)($t['sort_order'] ?? 0), $gender];
        if ($id === 'new') {
            $ok = hr_exec($conn, 'INSERT INTO hr_leave_types (name, days_per_year, tracks_balance, is_paid, is_active, sort_order, gender_only) VALUES (?, ?, ?, ?, ?, ?, ?)', 'sdiiiis', $vals);
        } else {
            $vals[] = (int)$id;
            $ok = hr_exec($conn, 'UPDATE hr_leave_types SET name = ?, days_per_year = ?, tracks_balance = ?, is_paid = ?, is_active = ?, sort_order = ?, gender_only = ? WHERE type_id = ?', 'sdiiiisi', $vals);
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
        if (leave_no_leave_reason($conn, (int)$e['user_id']) === null) {   // Consultants, interns, reviewers get no leave
            $out[(int)$e['user_id']] = $e;
        }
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
    return hr_users_with_base_role($conn, 'HR') ?: hr_users_with_base_role($conn, 'Administrator');
}

/**
 * Role, contract type and gender of every active user (latest employee
 * profile), cached per request: user_id => [role, contract_type, gender].
 */
function leave_people_info(mysqli $conn): array
{
    static $info = null;
    if ($info !== null) {
        return $info;
    }
    $info = [];
    // Gender: the employee profile first, else the one set on the Users page.
    $userGender = function_exists('ims_users_ensure_gender') && ims_users_ensure_gender($conn) ? "NULLIF(u.gender, '')" : 'NULL';
    foreach (hr_rows(
        $conn,
        "SELECT u.user_id, u.role, ed.contract_type, COALESCE(NULLIF(ed.gender, ''), $userGender) AS gender
           FROM users u
           LEFT JOIN employee_directory ed ON ed.employee_id = (SELECT MAX(e2.employee_id) FROM employee_directory e2 WHERE e2.user_id = u.user_id)
          WHERE u.is_active = 1"
    ) as $r) {
        $info[(int)$r['user_id']] = ['role' => (string)$r['role'], 'contract_type' => (string)($r['contract_type'] ?? ''), 'gender' => (string)($r['gender'] ?? '')];
    }
    return $info;
}

/** Why this person gets no leave (Consultant, Intern, Reviewer), or null when they do. */
function leave_no_leave_reason(mysqli $conn, int $userId): ?string
{
    $p = leave_people_info($conn)[$userId] ?? null;
    if (!$p) {
        return null;
    }
    $role = $p['role'];
    $base = function_exists('ims_effective_role') ? ims_effective_role($conn, $role) : $role;
    if (in_array($role, LEAVE_NO_LEAVE_ROLES, true) || in_array($base, LEAVE_NO_LEAVE_ROLES, true) || preg_match('/\b(interns?|interne|internship|consultants?)\b/i', $role)) {
        return 'Leave is not available for the ' . $role . ' role.';
    }
    $contract = function_exists('employee_contract_type') ? (employee_contract_type($p['contract_type']) ?: $p['contract_type']) : $p['contract_type'];
    if (in_array($contract, LEAVE_NO_LEAVE_CONTRACTS, true)) {
        return 'Leave is not available on a ' . $contract . ' contract.';
    }
    return null;
}

function leave_gender(mysqli $conn, int $userId): string
{
    $g = (string)(leave_people_info($conn)[$userId]['gender'] ?? '');
    return in_array($g, LEAVE_GENDERS, true) ? $g : '';
}

/** Can someone of $gender ('' = not set) take this leave type? */
function leave_type_allowed(array $type, string $gender): bool
{
    $only = (string)($type['gender_only'] ?? '');
    return $only === '' || $only === $gender;
}

/** Leave types this person may take. */
function leave_types_for(mysqli $conn, array $types, int $userId): array
{
    $g = leave_gender($conn, $userId);
    return array_values(array_filter($types, fn($t) => leave_type_allowed($t, $g)));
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
        $gender = leave_gender($conn, (int)$uid);
        foreach ($types as $t) {
            if (!leave_type_allowed($t, $gender)) {
                continue;   // e.g. no Maternity balance for men
            }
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
        a.full_name AS approver_name, d.full_name AS decided_by_name,
        COALESCE((SELECT GROUP_CONCAT(cu.full_name ORDER BY cu.full_name SEPARATOR ', ') FROM hr_leave_covers lc JOIN users cu ON cu.user_id = lc.user_id WHERE lc.request_id = r.request_id), c.full_name) AS cover_name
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
    // "Number of days" mode: the system works out the last day from the
    // first day and the working days asked for (weekends/holidays skipped).
    $askedDays = round((float)($post['days_requested'] ?? 0) * 2) / 2;
    if ($askedDays > 0 && $start) {
        if ($askedDays > 366) {
            return hr_result(false, 'Enter a number of days up to 366.');
        }
        $start = leave_first_working_day($conn, $start);
        $end = leave_end_for_days($conn, $start, $askedDays);
    } else {
        $askedDays = 0.0;
        $end = leave_valid_date((string)($post['end_date'] ?? '')) ?? $start;
    }
    $halfDay = $askedDays > 0
        ? (fmod($askedDays, 1.0) > 0 ? 1 : 0)
        : (!empty($post['half_day']) && $start === $end ? 1 : 0);
    $reason = mb_substr(trim((string)($post['reason'] ?? '')), 0, 1000);
    // Covering staff: several may be named (cover_user_ids[]); cover_user_id keeps the first.
    $staffIds = array_map(fn($s) => (int)$s['user_id'], hr_staff_users($conn));
    $covers = array_values(array_unique(array_filter(
        array_map('intval', (array)($post['cover_user_ids'] ?? [$post['cover_user_id'] ?? 0])),
        fn($c) => $c > 0 && $c !== $userId && in_array($c, $staffIds, true)
    )));
    if (count($covers) > LEAVE_MAX_COVERS) {
        return hr_result(false, 'Name at most ' . LEAVE_MAX_COVERS . ' people to cover your work.');
    }
    $cover = $covers[0] ?? null;

    $type = hr_row($conn, 'SELECT * FROM hr_leave_types WHERE type_id = ? AND is_active = 1', 'i', [$typeId]);
    if ($userId <= 0 || !$type) {
        return hr_result(false, 'Choose a member of staff and a leave type.');
    }
    if ($noLeave = leave_no_leave_reason($conn, $userId)) {
        return hr_result(false, $noLeave . ' Speak to HR if this is wrong.');
    }
    if (!leave_type_allowed($type, leave_gender($conn, $userId))) {
        return hr_result(false, $type['name'] . ' is for ' . strtolower((string)$type['gender_only']) . ' staff only'
            . (leave_gender($conn, $userId) === '' ? '. Set your gender on My Employee Profile first.' : '.'));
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
    if ($askedDays > 0) {
        $days = $askedDays;
    } elseif ($halfDay) {
        $days = 0.5;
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
    foreach ($covers as $c) {
        hr_exec($conn, 'INSERT IGNORE INTO hr_leave_covers (request_id, user_id) VALUES (?, ?)', 'ii', [(int)$id, $c]);
    }

    $req = leave_request($conn, (int)$id);
    if ($onBehalf) {
        leave_notify_cover($conn, $req, 'Approved');
        return hr_result(true, 'Leave recorded for ' . ($req['user_name'] ?? 'the staff member') . ' (' . leave_fmt_days($days) . ' day(s)).');
    }
    leave_notify_approvers($conn, $req);
    leave_notify_cover($conn, $req, 'Pending');
    $left = '';
    if ((int)$type['tracks_balance'] === 1 && isset($available)) {
        $left = ' You will have ' . leave_fmt_days(max(0, $available - $days)) . ' day(s) of ' . $type['name'] . ' left if it is approved.';
    }
    return hr_result(true, 'Leave request sent for approval: ' . leave_period_text($req) . ', back at work ' . leave_fmt_date(leave_return_date($conn, $end)) . '.' . $left
        . ($req && $req['cover_name'] ? ' ' . $req['cover_name'] . (count($covers) > 1 ? ' have' : ' has') . ' been told they are covering.' : ''));
}

function leave_period_text(array $r): string
{
    $txt = leave_fmt_date($r['start_date']);
    if ($r['end_date'] !== $r['start_date']) {
        $txt .= ' to ' . leave_fmt_date($r['end_date']);
    }
    $half = '';
    if ($r['half_day']) {
        $half = (float)$r['days'] <= 0.5 ? ', half day' : ', last day is a half day';
    }
    return $txt . ' (' . leave_fmt_days($r['days']) . ' day' . ((float)$r['days'] == 1.0 ? '' : 's') . $half . ')';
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

/**
 * Tell the person covering the leave, in the app and by email with the
 * leave form (PDF) attached. $event: Pending (just requested), Approved,
 * Rejected or Cancelled.
 */
function leave_cover_ids(mysqli $conn, array $req): array
{
    $ids = array_map(fn($r) => (int)$r['user_id'], hr_rows($conn, 'SELECT user_id FROM hr_leave_covers WHERE request_id = ?', 'i', [(int)$req['request_id']]));
    if (!$ids && (int)($req['cover_user_id'] ?? 0) > 0) {
        $ids = [(int)$req['cover_user_id']];   // requests from before several covers were allowed
    }
    return array_values(array_diff($ids, [(int)$req['user_id']]));
}

function leave_notify_cover(mysqli $conn, ?array $req, string $event): void
{
    if (!$req) {
        return;
    }
    $covers = hr_users_by_ids($conn, leave_cover_ids($conn, $req));
    if (!$covers) {
        return;
    }
    $who = (string)$req['user_name'];
    $period = $req['type_name'] . ': ' . leave_period_text($req);
    $back = leave_fmt_date(leave_return_date($conn, (string)$req['end_date']));
    [$title, $lead, $type] = match ($event) {
        'Approved' => ['You are covering for ' . $who, $who . '\'s leave has been approved and you are named to cover their work while they are away.', 'success'],
        'Rejected' => ['Leave cover no longer needed: ' . $who, $who . '\'s leave request was declined, so you no longer need to cover for them.', 'info'],
        'Cancelled' => ['Leave cover no longer needed: ' . $who, $who . '\'s leave was cancelled, so you no longer need to cover for them.', 'info'],
        default => ['Leave cover request from ' . $who, $who . ' has asked for leave and named you to cover their work while they are away. The request is waiting for approval.', 'info'],
    };
    $all = array_column($covers, 'full_name');
    $msg = $lead . ' ' . $period . '. Back at work ' . $back . '.' . (count($all) > 1 ? ' Covering: ' . implode(', ', $all) . '.' : '');

    $attach = [];
    $dir = null;
    if (in_array($event, ['Pending', 'Approved'], true)) {
        $pdf = leave_pdf($conn, (int)$req['request_id']);
        if ($pdf['pdf'] !== null) {
            $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'leave-' . bin2hex(random_bytes(6));
            if (@mkdir($dir, 0700) && file_put_contents($dir . DIRECTORY_SEPARATOR . $pdf['file'], $pdf['pdf']) !== false) {
                $attach[] = $dir . DIRECTORY_SEPARATOR . $pdf['file'];
            }
        }
    }
    foreach ($covers as $cover) {
        notify_user((int)$cover['user_id'], $title, $msg, $type, (int)$req['request_id'], 'leave');
        hr_email(
            (string)$cover['email'],
            (string)$cover['full_name'],
            $title,
            '<p>' . hr_h($lead) . '</p>'
            . '<p><strong>' . hr_h($period) . '</strong><br>Back at work: ' . hr_h($back) . '</p>'
            . (count($all) > 1 ? '<p>Covering: ' . hr_h(implode(', ', $all)) . '</p>' : '')
            . ($event !== 'Rejected' && $event !== 'Cancelled' && $req['reason'] ? '<p>Note from ' . hr_h($who) . ': ' . hr_h($req['reason']) . '</p>' : '')
            . ($attach ? '<p>The leave form is attached.</p>' : '')
            . '<p><a href="' . hr_h(hr_app_url('leave?view=covering')) . '">Open Leave</a> to see the leave you are covering.</p>',
            $attach
        );
    }
    foreach ($attach as $f) {
        @unlink($f);
    }
    if ($dir) {
        @rmdir($dir);
    }
}

/** Leave the user is named to cover (not finished, not declined/cancelled). */
function leave_covering(mysqli $conn, int $uid): array
{
    return hr_rows(
        $conn,
        LEAVE_REQUEST_SELECT . " WHERE (r.cover_user_id = ? OR EXISTS (SELECT 1 FROM hr_leave_covers lc2 WHERE lc2.request_id = r.request_id AND lc2.user_id = ?))
           AND r.status IN ('Pending', 'Approved') AND r.end_date >= ? ORDER BY r.start_date",
        'iis',
        [$uid, $uid, date('Y-m-d', strtotime('-30 days'))]
    );
}

/** Who may open a request's leave form. */
function leave_can_view_doc(mysqli $conn, array $req, int $uid, bool $canViewAll): bool
{
    return $canViewAll
        || in_array($uid, [(int)$req['user_id'], (int)$req['approver_id'], (int)$req['decided_by'], (int)$req['cover_user_id']], true)
        || in_array($uid, leave_cover_ids($conn, $req), true)
        || leave_supervisor_id($conn, (int)$req['user_id']) === $uid;
}

/* ======================================================================
 | Leave form (PDF)
 * ==================================================================== */

function leave_pdf_html(mysqli $conn, array $r): string
{
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $logoFile = dirname(__DIR__, 2) . '/public/images/requisition-logo.jpg';
    $logo = is_file($logoFile) ? 'data:image/jpeg;base64,' . base64_encode((string)file_get_contents($logoFile)) : '';
    $emp = hr_row(
        $conn,
        'SELECT ed.job_title, d.department_name FROM employee_directory ed LEFT JOIN departments d ON d.department_id = ed.department_id WHERE ed.user_id = ? ORDER BY ed.employee_id DESC LIMIT 1',
        'i',
        [(int)$r['user_id']]
    ) ?? [];
    $bal = null;
    if ((int)$r['tracks_balance'] === 1) {
        $bal = leave_balances($conn, (int)substr((string)$r['start_date'], 0, 4), [(int)$r['user_id']])[(int)$r['user_id']][(int)$r['type_id']] ?? null;
    }
    $row = static fn(string $k, string $v): string => '<tr><th>' . $k . '</th><td>' . $v . '</td></tr>';
    $status = (string)$r['status'];
    $decided = $r['decided_at'] ? leave_fmt_date(substr((string)$r['decided_at'], 0, 10)) : '';

    $rows = $row('Staff member', $e($r['user_name']))
        . $row('Job title', $e($emp['job_title'] ?? ''))
        . $row('Department', $e($emp['department_name'] ?? ''))
        . $row('Leave type', $e($r['type_name']))
        . $row('First day', $e(leave_fmt_date((string)$r['start_date'])))
        . $row('Last day', $e(leave_fmt_date((string)$r['end_date'])))
        . $row('Working days', $e(leave_fmt_days($r['days'])) . ($r['half_day'] ? ' (includes a half day)' : ''))
        . $row('Back at work', $e(leave_fmt_date(leave_return_date($conn, (string)$r['end_date']))))
        . ($bal ? $row('Balance', $e(leave_fmt_days($bal['entitlement'] + $bal['adjustment'])) . ' allowed for ' . $e(substr((string)$r['start_date'], 0, 4)) . ', '
            . $e(leave_fmt_days($bal['remaining'] - ($status === 'Approved' ? 0 : (float)$r['days']))) . ' remaining after this leave') : '')
        . $row('Covering while away', $e($r['cover_name'] ?: 'Not named'))
        . $row('Reason / note', nl2br($e($r['reason'] ?: '-')))
        . $row('Requested on', $e(leave_fmt_date(substr((string)$r['created_at'], 0, 10))));

    $decision = $row('Status', '<b>' . $e(strtoupper($status)) . '</b>')
        . $row('Approver', $e($r['decided_by_name'] ?: ($r['approver_name'] ?: 'HR')))
        . ($decided ? $row('Decided on', $e($decided)) : '')
        . ($r['decision_note'] ? $row('Comments', nl2br($e($r['decision_note']))) : '');

    return '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>
        @page { margin: 16mm 18mm; }
        body { font-family: "Times New Roman", Times, serif; font-size: 11.5pt; color: #000; }
        .head { width: 100%; border-collapse: collapse; }
        .head td { vertical-align: top; }
        .logo img { width: 46mm; }
        .addr { text-align: right; font-size: 10pt; line-height: 1.35; }
        h1 { text-align: center; font-size: 15pt; text-decoration: underline; margin: 7mm 0 1mm; }
        .ref { text-align: right; font-size: 9.5pt; margin-bottom: 4mm; }
        h2 { font-size: 12pt; margin: 6mm 0 2mm; }
        table.f { width: 100%; border-collapse: collapse; }
        table.f th, table.f td { border: 1px solid #000; padding: 2mm 2.5mm; vertical-align: top; text-align: left; }
        table.f th { width: 38%; background: #f2f2f2; }
        .sig { margin-top: 12mm; width: 100%; }
        .sig td { width: 33%; padding-top: 12mm; border-top: 1px dotted #000; font-size: 10pt; }
        .foot { position: fixed; bottom: -8mm; left: 0; right: 0; font-size: 8pt; color: #555; text-align: center; }
    </style></head><body>'
        . '<table class="head"><tr><td class="logo">' . ($logo !== '' ? '<img src="' . $logo . '" alt="">' : '') . '</td>'
        . '<td class="addr">' . $e(hr_org_name()) . '</td></tr></table>'
        . '<h1>LEAVE APPLICATION FORM</h1>'
        . '<div class="ref">No. LV-' . str_pad((string)(int)$r['request_id'], 5, '0', STR_PAD_LEFT) . '</div>'
        . '<h2>Leave details</h2><table class="f">' . $rows . '</table>'
        . '<h2>Approval</h2><table class="f">' . $decision . '</table>'
        . '<table class="sig"><tr><td>Staff member</td><td>Person covering</td><td>Supervisor / HR</td></tr></table>'
        . '<div class="foot">LV-' . (int)$r['request_id'] . ' | generated ' . $e(date('d M Y, H:i')) . ' from the IMS</div>'
        . '</body></html>';
}

/** @return array{pdf:?string,file:string,error:string} */
function leave_pdf(mysqli $conn, int $id): array
{
    $r = leave_request($conn, $id);
    if (!$r) {
        return ['pdf' => null, 'file' => '', 'error' => 'Leave request not found.'];
    }
    $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        return ['pdf' => null, 'file' => '', 'error' => 'The PDF library is not installed.'];
    }
    require_once $autoload;
    try {
        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'Times-Roman');
        $pdf = new \Dompdf\Dompdf($options);
        $pdf->setPaper('A4', 'portrait');
        $pdf->loadHtml(leave_pdf_html($conn, $r), 'UTF-8');
        $pdf->render();
        $name = preg_replace('/[^A-Za-z0-9]+/', '-', (string)$r['user_name']);
        return ['pdf' => (string)$pdf->output(), 'file' => 'leave-form-LV' . (int)$id . '-' . trim((string)$name, '-') . '.pdf', 'error' => ''];
    } catch (Throwable $e) {
        error_log('[leave] pdf: ' . $e->getMessage());
        return ['pdf' => null, 'file' => '', 'error' => 'The leave form could not be generated.'];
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
            leave_notify_cover($conn, leave_request($conn, $id), $decision);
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
    leave_notify_cover($conn, leave_request($conn, $id), 'Cancelled');
    return hr_result(true, 'Leave cancelled. The days are back in the balance.');
}

/**
 * Delete leave that has not started yet (Administrators). Each one is
 * cancelled first, so the staff member and the people covering are told.
 */
function leave_delete_upcoming(mysqli $conn, array $ids, int $uid): array
{
    $ids = array_slice(array_unique(array_filter(array_map('intval', $ids))), 0, 200);
    if (!$ids) {
        return hr_result(false, 'Select the leave to delete first.');
    }
    $deleted = 0;
    foreach ($ids as $id) {
        $req = leave_request($conn, $id);
        if (!$req || $req['start_date'] <= date('Y-m-d') || !leave_cancel($conn, $id, $uid, true)['ok']) {
            continue;
        }
        if (hr_exec($conn, "DELETE FROM hr_leave_requests WHERE request_id = ? AND status = 'Cancelled'", 'i', [$id]) === false) {
            continue;   // stays in the records as cancelled
        }
        hr_exec($conn, 'DELETE FROM hr_leave_covers WHERE request_id = ?', 'i', [$id]);
        log_action($uid, 'Delete Leave', 'hr_leave_requests', $id, $req['user_name'] . ': ' . $req['type_name'] . ', ' . leave_period_text($req));
        $deleted++;
    }
    $left = count($ids) - $deleted;
    if ($deleted === 0) {
        return hr_result(false, 'Nothing was deleted. Only leave that has not started can be deleted.');
    }
    return hr_result(true, $deleted . ' leave record' . ($deleted === 1 ? '' : 's') . ' deleted.' . ($left ? ' ' . $left . ' could not be deleted.' : ''));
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

/**
 * Approved leave touching $from to $to, for the calendar. type_name is only
 * filled in for the person's own leave, their supervisor and people who may see
 * the leave dashboard: sick or maternity leave is nobody else's business.
 */
function leave_calendar(mysqli $conn, string $from, string $to, int $uid, int $department = 0): array
{
    $all = leave_can_view_all();
    $reports = $all ? [] : leave_reports_of($conn, $uid);
    $rows = hr_rows($conn, "SELECT r.request_id, r.user_id, r.start_date, r.end_date, r.days, r.half_day, t.name AS type_name, u.full_name AS user_name, dp.department_id, dp.department_name
           FROM hr_leave_requests r
           JOIN hr_leave_types t ON t.type_id = r.type_id
           JOIN users u ON u.user_id = r.user_id AND u.is_active = 1
           LEFT JOIN employee_directory ed ON ed.employee_id = (SELECT MAX(e2.employee_id) FROM employee_directory e2 WHERE e2.user_id = r.user_id)
           LEFT JOIN departments dp ON dp.department_id = ed.department_id
          WHERE r.status = 'Approved' AND r.start_date <= ? AND r.end_date >= ?" . ($department > 0 ? ' AND dp.department_id = ' . $department : '') . '
          ORDER BY r.start_date, r.end_date DESC, u.full_name', 'ss', [$to, $from]);
    foreach ($rows as &$r) {
        if (!$all && (int)$r['user_id'] !== $uid && !in_array((int)$r['user_id'], $reports, true)) {
            $r['type_name'] = '';
        }
        $r['days_text'] = (int)$r['half_day'] === 1 ? 'half day' : leave_fmt_days($r['days']) . ((float)$r['days'] === 1.0 ? ' day' : ' days');
    }
    return $rows;
}

/**
 * The bars of one calendar week starting $monday: [row, first column 1-7,
 * columns, lane, starts here, ends here]. Bars that overlap get their own lane.
 */
function leave_calendar_bars(array $rows, string $monday): array
{
    $first = new DateTimeImmutable($monday);
    $sunday = $first->modify('+6 days')->format('Y-m-d');
    $lanes = [];
    $bars = [];
    foreach ($rows as $r) {
        if ($r['start_date'] > $sunday || $r['end_date'] < $monday) {
            continue;
        }
        $from = (int)$first->diff(new DateTimeImmutable(max($r['start_date'], $monday)))->days + 1;
        $to = (int)$first->diff(new DateTimeImmutable(min($r['end_date'], $sunday)))->days + 1;
        $lane = 0;
        while (($lanes[$lane] ?? 0) >= $from) {
            $lane++;
        }
        $lanes[$lane] = $to;
        $bars[] = [$r, $from, $to - $from + 1, $lane, $r['start_date'] >= $monday, $r['end_date'] <= $sunday];
    }
    return $bars;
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
