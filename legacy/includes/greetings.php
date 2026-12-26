<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Birthday and public holiday messages
|--------------------------------------------------------------------------
| Page: greetings.php (HR, Communications Lead, Administrator).
| Sent by cron/greetings.php, and in small batches after page views when
| cron is not scheduled (greetings-lazy.php, called from sidebar.php).
|
| Occasions, checked for today only:
|   birthday  each person on their date of birth (29 February: 28 February
|             in other years)
|   holiday   the public holidays kept under Leave > Setup
|   custom    a message somebody wrote for one date
|
| Dates of birth: staff = My Employee Profile, accounts = users.date_of_birth
| (My Profile; filled once from an applicant's own application), participants
| without an account = the participant record. Ages are never shown or sent.
|
| When several messages fit a person, one written for that holiday wins, then
| the one for the fewest groups, then the newest.
| greeting_log has one row per person and occasion, so nobody gets it twice.
|
| Tables are created on first use and by
| database/migrations/2026_12_26_greetings.sql.
*/

require_once __DIR__ . '/hr.php';

const GREET_KINDS = [
    'birthday' => 'Birthday',
    'holiday'  => 'Public holiday',
    'custom'   => 'One date',
];

/** In sending order: the first groups get their email first when the daily limit is short. */
const GREET_AUDIENCES = [
    'staff'       => 'Staff',
    'member'      => 'Members',
    'applicant'   => 'Applicants',
    'other'       => 'Other accounts (donors, partners, reviewers)',
    'participant' => 'Participants without an account',
];

const GREET_PLACEHOLDERS = [
    '{first_name}' => 'First name',
    '{full_name}'  => 'Full name',
    '{holiday}'    => 'Name of the holiday',
    '{date}'       => 'Today\'s date',
    '{org}'        => 'Our organisation',
];

/** Nothing goes out before this hour. */
const GREET_FROM_HOUR = 7;   // also in greetings-lazy.php
const GREET_MAX_ATTEMPTS = 3;
const GREET_MAX_BODY = 4000;

function greet_can_manage(): bool
{
    return ims_allowed('greetings.manage', ['Administrator', 'HR', 'Communications Lead'], 'Write and manage birthday and public holiday messages');
}

/* ======================================================================
 | Schema
 * ==================================================================== */

/** users.date_of_birth, for people without an employee profile. */
function greet_ensure_dob_column(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        $col = $conn->query("SHOW COLUMNS FROM users LIKE 'date_of_birth'");
        return $ready = ($col && $col->num_rows > 0)
            || (bool)$conn->query('ALTER TABLE users ADD COLUMN date_of_birth DATE NULL DEFAULT NULL');
    } catch (Throwable $e) {
        error_log('greet_ensure_dob_column: ' . $e->getMessage());
        return $ready = false;
    }
}

function greet_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    if (!greet_ensure_dob_column($conn)) {
        return $ready = false;
    }
    try {
        foreach ([
            "CREATE TABLE IF NOT EXISTS greeting_messages (
                message_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                kind VARCHAR(10) NOT NULL,
                holiday_name VARCHAR(120) NULL,
                send_date DATE NULL,
                audiences VARCHAR(100) NOT NULL,
                subject VARCHAR(190) NOT NULL,
                body TEXT NOT NULL,
                via_app TINYINT(1) NOT NULL DEFAULT 1,
                via_email TINYINT(1) NOT NULL DEFAULT 1,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                updated_by INT NULL,
                updated_at DATETIME NOT NULL,
                KEY idx_greet_kind (kind, is_active)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS greeting_settings (
                id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                email_daily_limit INT UNSIGNED NOT NULL DEFAULT 300,
                skip_dates TEXT NULL,
                last_run_at DATETIME NULL,
                holidays_added_to SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                updated_by INT NULL,
                updated_at DATETIME NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS greeting_log (
                log_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                occasion_key VARCHAR(60) NOT NULL,
                recipient_key VARCHAR(40) NOT NULL,
                message_id INT UNSIGNED NOT NULL,
                audience VARCHAR(12) NOT NULL,
                user_id INT NULL,
                recipient_name VARCHAR(200) NOT NULL,
                email VARCHAR(190) NULL,
                subject VARCHAR(190) NOT NULL,
                in_app TINYINT(1) NOT NULL DEFAULT 0,
                email_status VARCHAR(10) NOT NULL DEFAULT 'none',
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                emailed_at DATETIME NULL,
                UNIQUE KEY uq_greet_once (occasion_key, recipient_key),
                KEY idx_greet_created (created_at),
                KEY idx_greet_emailed (emailed_at),
                KEY idx_greet_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            // email is NULL for an erased account: only the hash is kept.
            "CREATE TABLE IF NOT EXISTS greeting_optouts (
                email_hash CHAR(64) NOT NULL PRIMARY KEY,
                email VARCHAR(190) NULL,
                created_by INT NULL,
                created_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS greeting_dob_checked (
                application_id INT NOT NULL PRIMARY KEY
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ] as $sql) {
            if (!$conn->query($sql)) {
                throw new RuntimeException(ims_db_error($conn->error));
            }
        }
        // Column added after the first version.
        $col = $conn->query("SHOW COLUMNS FROM greeting_settings LIKE 'holidays_added_to'");
        if ($col && $col->num_rows === 0 && !$conn->query('ALTER TABLE greeting_settings ADD COLUMN holidays_added_to SMALLINT UNSIGNED NOT NULL DEFAULT 0')) {
            throw new RuntimeException(ims_db_error($conn->error));
        }
        // The starting messages are added once, with the settings row: deleting them all sticks.
        $conn->begin_transaction();
        $conn->query('INSERT IGNORE INTO greeting_settings (id) VALUES (1)');
        if ($conn->affected_rows === 1) {
            foreach (greet_starting_messages() as $m) {
                if (hr_exec($conn, 'INSERT INTO greeting_messages (kind, audiences, subject, body, updated_at) VALUES (?, ?, ?, ?, ?)',
                    'sssss', [...$m, date('Y-m-d H:i:s')]) === false) {
                    throw new RuntimeException('the starting messages could not be saved');
                }
            }
        }
        $conn->commit();
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable) {
            // no transaction open
        }
        error_log('greet_ensure_schema: ' . $e->getMessage());
        return $ready = false;
    }
    return $ready = true;
}

/** [kind, audiences, subject, body] */
function greet_starting_messages(): array
{
    return [
        ['birthday', 'staff', 'Happy birthday, {first_name}',
            "Dear {first_name},\n\nHappy birthday! Thank you for the work you do and for being part of our team. We hope you have a wonderful day and a good year ahead.\n\nWarm wishes,\n{org}"],
        ['birthday', 'member,applicant,other', 'Happy birthday, {first_name}',
            "Dear {first_name},\n\nHappy birthday from all of us at {org}. We hope you have a wonderful day and a good year ahead.\n\nWarm wishes,\n{org}"],
        ['holiday', 'staff,member,applicant', '{holiday}: best wishes from {org}',
            "Dear {first_name},\n\nToday, {date}, is {holiday}. We wish you and your family a peaceful day.\n\nWarm wishes,\n{org}"],
    ];
}

/* ======================================================================
 | Settings
 * ==================================================================== */

function greet_settings(mysqli $conn): array
{
    $row = hr_row($conn, 'SELECT * FROM greeting_settings WHERE id = 1') ?? [];
    return [
        'enabled' => (int)($row['enabled'] ?? 0) === 1,
        'email_daily_limit' => (int)($row['email_daily_limit'] ?? 300),
        'skip_dates' => array_values(array_filter(explode(',', (string)($row['skip_dates'] ?? '')))),
        'last_run_at' => $row['last_run_at'] ?? null,
    ];
}

function greet_save_settings(mysqli $conn, array $post, int $uid): array
{
    $enabled = empty($post['enabled']) ? 0 : 1;
    $limit = max(0, min(100000, (int)($post['email_daily_limit'] ?? 0)));
    $ok = hr_exec($conn, 'UPDATE greeting_settings SET enabled = ?, email_daily_limit = ?, updated_by = ?, updated_at = ? WHERE id = 1',
        'iiis', [$enabled, $limit, $uid, date('Y-m-d H:i:s')]);
    return $ok === false ? hr_result(false, 'The settings could not be saved.')
        : hr_result(true, $enabled ? 'Saved. Messages are sent automatically.' : 'Saved. Automatic messages are paused.');
}

/** Send, or do not send, anything for the public holiday on $date. */
function greet_skip_holiday(mysqli $conn, string $date, bool $skip, int $uid): array
{
    if (!greet_date($date)) {
        return hr_result(false, 'Choose a holiday.');
    }
    // Dates that have passed are dropped, so the list stays short.
    $dates = array_filter(greet_settings($conn)['skip_dates'], static fn(string $d): bool => $d !== $date && $d >= date('Y-m-d'));
    if ($skip) {
        $dates[] = $date;
    }
    $ok = hr_exec($conn, 'UPDATE greeting_settings SET skip_dates = ?, updated_by = ?, updated_at = ? WHERE id = 1',
        'sis', [implode(',', $dates), $uid, date('Y-m-d H:i:s')]);
    return $ok === false ? hr_result(false, 'That could not be saved.')
        : hr_result(true, $skip ? 'No message will be sent on that holiday.' : 'A message will be sent on that holiday.');
}

/* ======================================================================
 | Messages
 * ==================================================================== */

/** "Y-m-d" when it is a real date, else null. */
function greet_date(mixed $value): ?string
{
    $value = is_string($value) ? trim($value) : '';
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $d && $d->format('Y-m-d') === $value ? $value : null;
}

function greet_messages(mysqli $conn, bool $activeOnly = false): array
{
    $rows = hr_rows($conn, 'SELECT m.*, u.full_name AS updated_by_name FROM greeting_messages m
        LEFT JOIN users u ON u.user_id = m.updated_by' . ($activeOnly ? ' WHERE m.is_active = 1' : '') . "
        ORDER BY FIELD(m.kind, 'birthday', 'holiday', 'custom'), m.send_date, m.message_id");
    foreach ($rows as &$r) {
        $r['audiences'] = array_values(array_intersect(array_keys(GREET_AUDIENCES), explode(',', (string)$r['audiences'])));
    }
    return $rows;
}

function greet_message(mysqli $conn, int $id): ?array
{
    foreach (greet_messages($conn) as $m) {
        if ((int)$m['message_id'] === $id) {
            return $m;
        }
    }
    return null;
}

function greet_save_message(mysqli $conn, int $id, array $post, int $uid): array
{
    $text = static fn(string $k): string => trim(str_replace(["\r\n", "\r"], "\n", is_string($post[$k] ?? null) ? $post[$k] : ''));
    $kind = $text('kind');
    $subject = (string)preg_replace('/\s+/u', ' ', $text('subject'));
    $body = $text('body');
    $audiences = array_values(array_intersect(array_keys(GREET_AUDIENCES), (array)($post['audiences'] ?? [])));
    $app = empty($post['via_app']) ? 0 : 1;
    $email = empty($post['via_email']) ? 0 : 1;
    $active = empty($post['is_active']) ? 0 : 1;
    $holiday = $kind === 'holiday' && $text('holiday_name') !== '' ? mb_substr($text('holiday_name'), 0, 120) : null;
    $date = $kind === 'custom' ? greet_date($post['send_date'] ?? '') : null;

    if (!isset(GREET_KINDS[$kind])) {
        return hr_result(false, 'Choose when the message is sent.');
    }
    if ($kind === 'custom' && !$date) {
        return hr_result(false, 'Choose the date to send it.');
    }
    if ($kind === 'custom' && $active && $date < date('Y-m-d')) {
        return hr_result(false, 'That date has passed. Choose today or a later date.');
    }
    if (!$audiences) {
        return hr_result(false, 'Choose who gets the message.');
    }
    if (!$app && !$email) {
        return hr_result(false, 'Choose how it is sent: notification, email or both.');
    }
    if ($audiences === ['participant'] && !$email) {
        return hr_result(false, 'Participants without an account can only be reached by email.');
    }
    if ($subject === '' || $body === '') {
        return hr_result(false, 'Write a subject and a message.');
    }
    if (mb_strlen($subject) > 190 || mb_strlen($body) > GREET_MAX_BODY) {
        return hr_result(false, 'The subject or the message is too long.');
    }
    preg_match_all('/\{[^{}\n]{1,40}\}/u', $subject . "\n" . $body, $found);
    $unknown = array_diff($found[0], array_keys(GREET_PLACEHOLDERS));
    if ($unknown) {
        return hr_result(false, 'This cannot be filled in: ' . implode(', ', array_unique($unknown)) . '. Use the names listed under the message.');
    }
    if ($kind !== 'holiday' && in_array('{holiday}', $found[0], true)) {
        return hr_result(false, '{holiday} only works in public holiday messages.');
    }

    $values = [$kind, $holiday, $date, implode(',', $audiences), $subject, $body, $app, $email, $active, $uid, date('Y-m-d H:i:s')];
    if ($id > 0) {
        if (!greet_message($conn, $id)) {
            return hr_result(false, 'That message no longer exists.');
        }
        $ok = hr_exec($conn, 'UPDATE greeting_messages SET kind = ?, holiday_name = ?, send_date = ?, audiences = ?, subject = ?, body = ?,
            via_app = ?, via_email = ?, is_active = ?, updated_by = ?, updated_at = ? WHERE message_id = ?', 'ssssssiiiisi', [...$values, $id]);
    } else {
        $ok = $id = hr_exec($conn, 'INSERT INTO greeting_messages (kind, holiday_name, send_date, audiences, subject, body,
            via_app, via_email, is_active, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', 'ssssssiiiis', $values);
    }
    return $ok === false ? hr_result(false, 'The message could not be saved.') : hr_result(true, 'Message saved.', ['id' => (int)$id]);
}

/** The one message a person in $audience gets, or null. */
function greet_pick(array $messages, string $kind, string $audience, string $holiday = ''): ?array
{
    $same = static fn(?string $name): bool => mb_strtolower(trim((string)$name)) === mb_strtolower(trim($holiday));
    $fits = array_filter($messages, static fn(array $m): bool => (int)$m['is_active'] === 1 && $m['kind'] === $kind
        && in_array($audience, $m['audiences'], true) && ($m['holiday_name'] === null || $same($m['holiday_name'])));
    usort($fits, static fn(array $a, array $b): int => [$a['holiday_name'] === null, count($a['audiences']), -(int)$a['message_id']]
        <=> [$b['holiday_name'] === null, count($b['audiences']), -(int)$b['message_id']]);
    return $fits[0] ?? null;
}

function greet_first_name(string $fullName): string
{
    $words = preg_split('/\s+/u', trim($fullName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    while (count($words) > 1 && preg_match('/^(mr|mrs|ms|miss|dr|prof|eng|rev|hon|sir|madam)\.?$/iu', $words[0])) {
        array_shift($words);
    }
    return $words[0] ?? 'friend';
}

function greet_render(string $template, string $fullName, string $date, string $holiday = ''): string
{
    return strtr($template, [
        '{first_name}' => greet_first_name($fullName),
        '{full_name}' => trim($fullName) !== '' ? trim($fullName) : 'friend',
        '{holiday}' => $holiday,
        '{date}' => date('j F Y', (int)strtotime($date)),
        '{org}' => hr_org_name(),
    ]);
}

/* ======================================================================
 | People
 * ==================================================================== */

/** A usable date of birth as "Y-m-d" (5 to 110 years ago), else null. */
function greet_dob(mixed $value): ?string
{
    $value = trim((string)$value);
    // Date answers on application forms read "05 Mar 2001" (apf_answer_text).
    $written = DateTimeImmutable::createFromFormat('!d M Y', $value);
    if ($written && $written->format('d M Y') === $value) {
        $value = $written->format('Y-m-d');
    }
    if (!preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $value, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return null;
    }
    $dob = sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
    return $dob <= date('Y-m-d', strtotime('-5 years')) && $dob >= date('Y-m-d', strtotime('-110 years')) ? $dob : null;
}

function greet_is_birthday(string $dob, string $day): bool
{
    $md = substr($dob, 5);
    if ($md === '02-29' && !checkdate(2, 29, (int)substr($day, 0, 4))) {
        $md = '02-28';
    }
    return $md === substr($day, 5);
}

/** Copy the date of birth an applicant gave in their own application to their account. Each application is read once. */
function greet_fill_applicant_dobs(mysqli $conn): int
{
    $filled = 0;
    try {
        $hasAnswers = $conn->query("SHOW COLUMNS FROM applications LIKE 'form_answers'");
        if (!$hasAnswers || $hasAnswers->num_rows === 0) {
            return 0;
        }
        require_once __DIR__ . '/application-export.php';
        $done = $conn->prepare('INSERT IGNORE INTO greeting_dob_checked (application_id) VALUES (?)');
        $save = $conn->prepare('UPDATE users SET date_of_birth = ? WHERE user_id = ? AND date_of_birth IS NULL');
        do {
            $rows = hr_rows($conn, "SELECT a.application_id, a.submitted_by, a.form_answers, u.date_of_birth
                FROM applications a JOIN users u ON u.user_id = a.submitted_by AND u.role = 'Applicant'
                LEFT JOIN greeting_dob_checked c ON c.application_id = a.application_id
                WHERE c.application_id IS NULL AND a.status <> 'Draft' ORDER BY a.application_id DESC LIMIT 300");
            foreach ($rows as $r) {
                $dob = $r['date_of_birth'] ? null
                    : greet_dob(apx_find_answer(apx_form_answers((string)$r['form_answers'], []), '/\bbirth|\bD\.?O\.?B\b/i', '/\b(place|country|district|certificate)\b/i'));
                if ($dob) {
                    $user = (int)$r['submitted_by'];
                    $save->bind_param('si', $dob, $user);
                    $save->execute();
                    $filled += max(0, $save->affected_rows);
                }
                $id = (int)$r['application_id'];
                $done->bind_param('i', $id);
                if (!$done->execute()) {
                    return $filled;
                }
            }
        } while (count($rows) === 300);
    } catch (Throwable $e) {
        error_log('greet_fill_applicant_dobs: ' . $e->getMessage());
    }
    return $filled;
}

function greet_email_key(string $email): string
{
    return mb_strtolower(trim($email), 'UTF-8');
}

/**
 * Everyone who can be greeted, in sending order:
 * key, user_id, audience, name, email ('' when missing or not usable), dob (or null).
 */
function greet_people(mysqli $conn): array
{
    $staffRoles = hr_staff_roles($conn);
    $employeeDob = [];
    foreach (hr_rows($conn, 'SELECT user_id, date_of_birth FROM employee_directory WHERE user_id IS NOT NULL AND date_of_birth IS NOT NULL ORDER BY employee_id') as $r) {
        $employeeDob[(int)$r['user_id']] = $r['date_of_birth'];
    }
    $clean = static fn(mixed $e): string => filter_var(trim((string)$e), FILTER_VALIDATE_EMAIL) ? trim((string)$e) : '';

    $groups = array_fill_keys(array_keys(GREET_AUDIENCES), []);
    $accounts = [];
    foreach (hr_rows($conn, 'SELECT user_id, full_name, email, role, is_active, date_of_birth FROM users ORDER BY user_id') as $u) {
        $accounts[greet_email_key((string)$u['email'])] = true;
        if ((int)$u['is_active'] !== 1) {
            continue;
        }
        $id = (int)$u['user_id'];
        $role = (string)$u['role'];
        $base = function_exists('ims_effective_role') ? ims_effective_role($conn, $role) : $role;
        $audience = match (true) {
            in_array($role, $staffRoles, true) => 'staff',
            $base === 'Member' => 'member',
            $base === 'Applicant' => 'applicant',
            default => 'other',
        };
        $groups[$audience][] = ['key' => 'u:' . $id, 'user_id' => $id, 'audience' => $audience, 'name' => trim((string)$u['full_name']),
            'email' => $clean($u['email']), 'dob' => greet_dob($employeeDob[$id] ?? $u['date_of_birth'])];
    }

    $seen = [];
    foreach (hr_rows($conn, "SELECT beneficiary_id, first_name, last_name, email, date_of_birth FROM beneficiaries WHERE email IS NOT NULL AND email <> '' ORDER BY beneficiary_id") as $b) {
        $email = $clean($b['email']);
        $name = trim($b['first_name'] . ' ' . $b['last_name']);
        $same = greet_email_key($email) . '|' . mb_strtolower($name, 'UTF-8');
        if ($email === '' || isset($accounts[greet_email_key($email)]) || isset($seen[$same])) {
            continue;   // reached through their account, or listed twice
        }
        $seen[$same] = true;
        $id = (int)$b['beneficiary_id'];
        $groups['participant'][] = ['key' => 'p:' . $id, 'user_id' => 0, 'audience' => 'participant', 'name' => $name,
            'email' => $email, 'dob' => greet_dob($b['date_of_birth'])];
    }
    return array_merge(...array_values($groups));
}

/** Birthdays from $from for $days days, soonest first: each person plus 'day' (Y-m-d). */
function greet_upcoming_birthdays(array $people, string $from, int $days): array
{
    $out = [];
    $start = new DateTimeImmutable($from);
    $calendar = [];
    for ($i = 0; $i < $days; $i++) {
        $day = $start->modify("+$i days")->format('Y-m-d');
        $calendar[substr($day, 5)] = $day;
        if (substr($day, 5) === '02-28' && !checkdate(2, 29, (int)substr($day, 0, 4))) {
            $calendar['02-29'] = $day;
        }
    }
    foreach ($people as $p) {
        $day = $p['dob'] ? ($calendar[substr($p['dob'], 5)] ?? null) : null;
        if ($day) {
            $out[] = $p + ['day' => $day];
        }
    }
    usort($out, static fn(array $a, array $b): int => [$a['day'], $a['name']] <=> [$b['day'], $b['name']]);
    return $out;
}

/* ---- People who asked not to be written to -------------------------------- */

function greet_hash(string $email): string
{
    return hash('sha256', greet_email_key($email));
}

/** hash => row */
function greet_optouts(mysqli $conn): array
{
    return array_column(hr_rows($conn, 'SELECT * FROM greeting_optouts ORDER BY created_at DESC'), null, 'email_hash');
}

function greet_set_optout(mysqli $conn, string $email, bool $stop, int $uid): array
{
    $email = greet_email_key($email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return hr_result(false, 'Enter an email address.');
    }
    $ok = $stop
        ? hr_exec($conn, 'INSERT IGNORE INTO greeting_optouts (email_hash, email, created_by, created_at) VALUES (?, ?, ?, ?)', 'ssis', [greet_hash($email), $email, $uid, date('Y-m-d H:i:s')])
        : hr_exec($conn, 'DELETE FROM greeting_optouts WHERE email_hash = ?', 's', [greet_hash($email)]);
    return $ok === false ? hr_result(false, 'That could not be saved.')
        : hr_result(true, $stop ? "$email will not get these messages." : "$email will get these messages again.");
}

/* ======================================================================
 | Public holidays (hr_leave_holidays, shared with Leave)
 * ==================================================================== */

/** date => name, both dates included. */
function greet_holidays(mysqli $conn, string $from, string $to): array
{
    require_once __DIR__ . '/leave.php';
    return leave_ensure_schema($conn) ? leave_holidays_between($conn, $from, $to) : [];
}

/** Uganda's public holidays with a known date. The two Eids follow the moon, so they are added by hand. */
function greet_uganda_holidays(int $year): array
{
    // Easter Sunday (Gregorian, anonymous algorithm).
    $a = $year % 19;
    $b = intdiv($year, 100);
    $c = $year % 100;
    $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
    $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
    $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $n = $h + $l - 7 * $m + 114;
    $easter = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, intdiv($n, 31), $n % 31 + 1));

    $days = [
        "$year-01-01" => 'New Year\'s Day',
        "$year-01-26" => 'NRM Liberation Day',
        "$year-02-16" => 'Archbishop Janani Luwum Day',
        "$year-03-08" => 'International Women\'s Day',
        $easter->modify('-2 days')->format('Y-m-d') => 'Good Friday',
        $easter->modify('+1 day')->format('Y-m-d') => 'Easter Monday',
        "$year-05-01" => 'Labour Day',
        "$year-06-03" => 'Uganda Martyrs\' Day',
        "$year-06-09" => 'National Heroes\' Day',
        "$year-10-09" => 'Independence Day',
        "$year-12-25" => 'Christmas Day',
        "$year-12-26" => 'Boxing Day',
    ];
    ksort($days);
    return $days;
}

/** Adds the ones missing from Leave > Setup; dates HR already named are left alone. */
function greet_add_uganda_holidays(mysqli $conn, int $year): array
{
    if ($year < 2020 || $year > 2100) {
        return hr_result(false, 'Choose a year.');
    }
    $have = greet_holidays($conn, "$year-01-01", "$year-12-31");
    $added = 0;
    foreach (array_diff_key(greet_uganda_holidays($year), $have) as $date => $name) {
        if (!leave_add_holiday($conn, $date, $name)['ok']) {
            return hr_result(false, 'The holidays could not all be added. Please try again.');
        }
        $added++;
    }
    return hr_result(true, $added ? "$added public holidays added for $year. Add Eid al-Fitr and Eid al-Adha when their dates are announced." : "The public holidays for $year were already there.");
}

/**
 * Add the coming holidays of this year and next, once a year. What HR changes
 * or removes afterwards stays that way. Today is left out, so adding the list
 * never sends a message by surprise.
 */
function greet_add_yearly_holidays(mysqli $conn): void
{
    $next = (int)date('Y') + 1;
    $before = (int)(hr_row($conn, 'SELECT holidays_added_to AS y FROM greeting_settings WHERE id = 1')['y'] ?? $next);
    if ($before >= $next) {
        return;
    }
    $today = date('Y-m-d');
    $have = greet_holidays($conn, $today, "$next-12-31");
    if (hr_exec($conn, 'UPDATE greeting_settings SET holidays_added_to = ? WHERE id = 1 AND holidays_added_to < ?', 'ii', [$next, $next]) !== 1) {
        return;   // another page is adding them
    }
    for ($year = max($next - 1, $before + 1); $year <= $next; $year++) {
        foreach (array_diff_key(greet_uganda_holidays($year), $have) as $date => $name) {
            if ($date > $today) {
                leave_add_holiday($conn, $date, $name);
            }
        }
    }
}

/** Add a holiday ($oldDate = '') or change the date or name of one. */
function greet_save_holiday(mysqli $conn, string $oldDate, string $date, string $name, int $uid): array
{
    $date = greet_date($date);
    $name = mb_substr(trim((string)preg_replace('/\s+/u', ' ', $name)), 0, 120);
    if (!$date || $name === '') {
        return hr_result(false, 'Enter a date and a name for the holiday.');
    }
    $there = greet_holidays($conn, $date, $date)[$date] ?? null;
    if ($there !== null && $oldDate !== $date) {
        return hr_result(false, date('j M Y', (int)strtotime($date)) . ' is already a holiday: ' . $there . '.');
    }
    if ($oldDate === '') {
        return leave_add_holiday($conn, $date, $name);
    }
    $oldName = greet_date($oldDate) ? (greet_holidays($conn, $oldDate, $oldDate)[$oldDate] ?? null) : null;
    if ($oldName === null) {
        return hr_result(false, 'That holiday no longer exists.');
    }
    if (hr_exec($conn, 'UPDATE hr_leave_holidays SET holiday_date = ?, name = ? WHERE holiday_date = ?', 'sss', [$date, $name, $oldDate]) === false) {
        return hr_result(false, 'The holiday could not be saved.');
    }
    // "Do not send" moves with the holiday.
    if ($oldDate !== $date && in_array($oldDate, greet_settings($conn)['skip_dates'], true)) {
        greet_skip_holiday($conn, $oldDate, false, $uid);
        greet_skip_holiday($conn, $date, true, $uid);
    }
    // So does a message written for it, unless another year still uses the old name.
    if ($oldName !== $name && !hr_row($conn, 'SELECT 1 FROM hr_leave_holidays WHERE name = ? LIMIT 1', 's', [$oldName])) {
        hr_exec($conn, 'UPDATE greeting_messages SET holiday_name = ? WHERE holiday_name = ?', 'ss', [$name, $oldName]);
    }
    return hr_result(true, 'Holiday saved. Leave already requested over it keeps its original day count.');
}

/** This week (from Monday), month and year: key => [label, first day, last day]. */
function greet_periods(?string $day = null): array
{
    $d = new DateTimeImmutable($day ?? 'today');
    $monday = $d->modify('-' . ((int)$d->format('N') - 1) . ' days');
    return [
        'week' => ['This week', $monday->format('Y-m-d'), $monday->modify('+6 days')->format('Y-m-d')],
        'month' => ['This month', $d->format('Y-m-01'), $d->format('Y-m-t')],
        'year' => ['This year', $d->format('Y-01-01'), $d->format('Y-12-31')],
    ];
}

function greet_period_days(string $from, string $to): int
{
    return (int)(new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;
}

/* ======================================================================
 | Sending
 * ==================================================================== */

/** One branded email. True when it was sent. */
function greet_email(string $email, string $subject, string $body, bool $hasAccount): bool
{
    require_once __DIR__ . '/mail-function.php';
    $contact = function_exists('ims_brand_email') ? ims_brand_email() : '';
    $stop = $hasAccount
        ? 'You can turn these messages off in the system: My Profile, Notifications, "Birthday and holiday messages".'
        : ($contact !== '' ? 'To stop these messages, write to ' . $contact . '.' : '');
    $html = hr_text_html($body) . ($stop !== '' ? '<p style="font-size:12px;color:#7f8c8d">' . hr_h($stop) . '</p>' : '');
    try {
        $result = sendEmail($email, $subject, email_wrapper($html), $body . ($stop !== '' ? "\n\n" . $stop : ''));
    } catch (Throwable $e) {
        $result = $e->getMessage();
    }
    if ($result !== true) {
        error_log('greet_email: ' . (is_string($result) ? $result : 'not sent'));
    }
    return $result === true;
}

/** What is due on $day: list of [occasion key, kind, holiday name, message or null]. */
function greet_occasions(mysqli $conn, string $day, array $messages, array $settings): array
{
    $out = [['birthday:' . substr($day, 0, 4), 'birthday', '', null]];
    if (!in_array($day, $settings['skip_dates'], true)) {
        foreach (greet_holidays($conn, $day, $day) as $name) {
            $out[] = ['holiday:' . $day, 'holiday', $name, null];
        }
    }
    foreach ($messages as $m) {
        if ($m['kind'] === 'custom' && $m['send_date'] === $day) {
            $out[] = ['message:' . $m['message_id'] . ':' . $day, 'custom', '', $m];
        }
    }
    return $out;
}

/**
 * Send what is due today and has not gone out yet.
 *
 * $limit   most people handled in this run (0 = everyone)
 * $dryRun  count only: nothing is sent or saved
 * $mailer  fn(email, subject, body, hasAccount): bool, for tests
 *
 * @return array{state:string,people:int,app:int,sent:int,failed:int,over_limit:int}
 */
function greet_dispatch(mysqli $conn, int $limit = 0, bool $dryRun = false, ?string $day = null, ?callable $mailer = null): array
{
    $done = ['state' => 'ok', 'people' => 0, 'app' => 0, 'sent' => 0, 'failed' => 0, 'over_limit' => 0];
    if (!greet_ensure_schema($conn)) {
        return ['state' => 'unavailable'] + $done;
    }
    $settings = greet_settings($conn);
    if (!$settings['enabled'] && !$dryRun) {
        return ['state' => 'paused'] + $done;
    }
    $lock = $conn->query("SELECT GET_LOCK(CONCAT(LEFT(DATABASE(), 40), '.greetings'), 0)");
    if (!$lock || (int)($lock->fetch_row()[0] ?? 0) !== 1) {
        return ['state' => 'busy'] + $done;
    }

    try {
        require_once __DIR__ . '/notification-prefs.php';
        $day ??= date('Y-m-d');
        $mailer ??= 'greet_email';
        if (!$dryRun) {
            hr_exec($conn, 'UPDATE greeting_settings SET last_run_at = ? WHERE id = 1', 's', [date('Y-m-d H:i:s')]);
            greet_fill_applicant_dobs($conn);
            greet_add_yearly_holidays($conn);
        }
        $messages = greet_messages($conn, true);
        $people = greet_people($conn);
        $optouts = greet_optouts($conn);
        $emailsLeft = max(0, $settings['email_daily_limit'] - (int)(hr_row($conn,
            "SELECT COUNT(*) AS n FROM greeting_log WHERE email_status = 'sent' AND emailed_at >= ?", 's', [date('Y-m-d 00:00:00')])['n'] ?? 0));

        foreach (greet_occasions($conn, $day, $messages, $settings) as [$occasion, $kind, $holiday, $fixed]) {
            $log = array_column(hr_rows($conn, 'SELECT log_id, recipient_key, email_status, attempts FROM greeting_log WHERE occasion_key = ?', 's', [$occasion]), null, 'recipient_key');
            $emailed = [];   // one email per address for a holiday, even when people share it
            foreach ($people as $p) {
                if ($kind === 'birthday' && (!$p['dob'] || !greet_is_birthday($p['dob'], $day))) {
                    continue;
                }
                $message = $fixed ?? greet_pick($messages, $kind, $p['audience'], $holiday);
                if (!$message || !in_array($p['audience'], $message['audiences'], true)) {
                    continue;
                }
                $address = greet_email_key($p['email']);
                $repeat = $kind !== 'birthday' && $address !== '' && isset($emailed[$address]);
                $emailed[$address] = true;

                $row = $log[$p['key']] ?? null;
                if ($row && ($row['email_status'] !== 'failed' || (int)$row['attempts'] >= GREET_MAX_ATTEMPTS)) {
                    continue;
                }
                $byApp = !$row && $p['user_id'] > 0 && (int)$message['via_app'] === 1;
                $byEmail = $p['email'] !== '' && (int)$message['via_email'] === 1 && !$repeat;
                if ((!$byApp && !$byEmail) || ($address !== '' && isset($optouts[greet_hash($address)]))
                    || ($p['user_id'] > 0 && !np_shows_in_bell($conn, $p['user_id'], 'greeting'))) {
                    continue;
                }
                if ($limit > 0 && $done['people'] >= $limit) {
                    return ['state' => 'more'] + $done;
                }
                $done['people']++;
                if ($dryRun) {
                    $done['app'] += $byApp ? 1 : 0;
                    $done['sent'] += $byEmail ? 1 : 0;
                    continue;
                }

                $subject = mb_substr(greet_render($message['subject'], $p['name'], $day, $holiday), 0, 190);
                $body = greet_render($message['body'], $p['name'], $day, $holiday);
                $status = !$byEmail ? 'none' : ($emailsLeft > 0 ? 'pending' : 'limit');
                if ($row) {
                    if ($status !== 'pending') {
                        continue;   // failed before, and today's email limit is used up
                    }
                    $logId = (int)$row['log_id'];
                    hr_exec($conn, "UPDATE greeting_log SET email_status = 'pending' WHERE log_id = ?", 'i', [$logId]);
                } else {
                    // Saved before sending: a crash can lose one message, never send it twice.
                    $logId = hr_exec($conn, 'INSERT IGNORE INTO greeting_log (occasion_key, recipient_key, message_id, audience, user_id, recipient_name, email, subject, email_status, created_at)
                        VALUES (?, ?, ?, ?, NULLIF(?, 0), ?, ?, ?, ?, ?)', 'ssisisssss', [$occasion, $p['key'], (int)$message['message_id'], $p['audience'], $p['user_id'],
                        mb_substr($p['name'], 0, 200), $p['email'], $subject, $status, date('Y-m-d H:i:s')]);
                    if (!$logId || $logId < 1) {
                        continue;
                    }
                }
                if ($byApp && notify_user($p['user_id'], $subject, $body, 'info', 0, 'greeting')) {
                    hr_exec($conn, 'UPDATE greeting_log SET in_app = 1 WHERE log_id = ?', 'i', [$logId]);
                    $done['app']++;
                }
                if ($status === 'limit') {
                    $done['over_limit']++;
                } elseif ($status === 'pending') {
                    $ok = $mailer($p['email'], $subject, $body, $p['user_id'] > 0);
                    hr_exec($conn, 'UPDATE greeting_log SET email_status = ?, attempts = attempts + 1, emailed_at = ? WHERE log_id = ?',
                        'ssi', [$ok ? 'sent' : 'failed', $ok ? date('Y-m-d H:i:s') : null, $logId]);
                    $done[$ok ? 'sent' : 'failed']++;
                    $emailsLeft -= $ok ? 1 : 0;
                }
            }
        }
    } finally {
        $conn->query("SELECT RELEASE_LOCK(CONCAT(LEFT(DATABASE(), 40), '.greetings'))");
    }
    return $done;
}
