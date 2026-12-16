<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Staff monthly reports (page: legacy/monthly-reports.php)
|--------------------------------------------------------------------------
| Each staff member writes one report per month and submits it to their
| supervisor (employee_directory.supervisor_id, the same field Leave and
| Appraisals use). The supervisor approves it or returns it with comments;
| a returned report can be revised and submitted again.
|
| Status: Draft -> Submitted -> Approved
|                           \-> Returned -> Submitted ...
|
| Who does what
|   every staff member      write / submit their own reports
|   the supervisor          review reports of the people they supervise
|   monthly_reports.review_any (Admin, HR)   review any submitted report
|   monthly_reports.view_all (Admin, HR, Executive Director) + the Chief
|                           Operations Officer: read every report
|   supervisors.assign (Admin, HR) + the Chief Operations Officer:
|                           assign each staff member's supervisor
| The Chief Operations Officer is recognised by role name or job title.
|
| Tables are created on first use (mr_ensure_schema) and by
| database/migrations/2026_12_16_staff_monthly_reports.sql.
*/

require_once __DIR__ . '/hr.php';

const MR_STATUSES = [
    'Draft'     => 'badge-secondary',
    'Submitted' => 'badge-warning',
    'Returned'  => 'badge-danger',
    'Approved'  => 'badge-success',
];

/** Report sections: column => [label, hint, required to submit]. */
const MR_SECTIONS = [
    'achievements'   => ['Key achievements', 'What you delivered this month: results, outputs, milestones reached.', true],
    'activities'     => ['Activities carried out', 'Main tasks, meetings, events and field work, with dates where useful.', true],
    'challenges'     => ['Challenges and how they were handled', 'What slowed you down and what you did about it.', false],
    'next_plans'     => ['Plans for next month', 'Priorities and targets for the coming month.', true],
    'support_needed' => ['Support needed', 'Anything you need from your supervisor or the organisation.', false],
];

/** Months back a staff member may still write a report for. */
const MR_MONTHS_BACK = 12;
const MR_MAX_SECTION_LENGTH = 20000;
/** Role name or job title of the Chief Operations Officer. */
const MR_COO_PATTERN = '/\bchief\s+(of\s+)?operations?(\s+officer)?\b|\bCOO\b/i';

/* ======================================================================
 | Permissions
 * ==================================================================== */

/** Is this user the Chief Operations Officer (role name or job title)? */
function mr_is_coo(mysqli $conn, int $uid): bool
{
    static $cache = [];
    if ($uid <= 0) {
        return false;
    }
    if (!array_key_exists($uid, $cache)) {
        $r = hr_row(
            $conn,
            'SELECT u.role, ed.job_title FROM users u
               LEFT JOIN employee_directory ed ON ed.employee_id = (SELECT MAX(e2.employee_id) FROM employee_directory e2 WHERE e2.user_id = u.user_id)
              WHERE u.user_id = ? AND u.is_active = 1',
            'i',
            [$uid]
        );
        $cache[$uid] = $r !== null
            && (preg_match(MR_COO_PATTERN, (string)$r['role']) === 1 || preg_match(MR_COO_PATTERN, (string)($r['job_title'] ?? '')) === 1);
    }
    return $cache[$uid];
}

function mr_can_assign(mysqli $conn, int $uid): bool
{
    return ims_allowed('supervisors.assign', ['Administrator', 'HR'], "Assign each staff member's supervisor")
        || mr_is_coo($conn, $uid);
}

function mr_can_view_all(mysqli $conn, int $uid): bool
{
    return ims_allowed('monthly_reports.view_all', ['Administrator', 'HR', 'Executive Director'], "Read every staff member's monthly reports")
        || mr_is_coo($conn, $uid);
}

function mr_can_review_any(): bool
{
    return ims_allowed('monthly_reports.review_any', ['Administrator', 'HR'], 'Approve or return any submitted monthly report');
}

/* ======================================================================
 | Schema
 * ==================================================================== */

function mr_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $sql = [
        "CREATE TABLE IF NOT EXISTS staff_monthly_reports (
            report_id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            period CHAR(7) NOT NULL,
            supervisor_id INT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'Draft',
            achievements MEDIUMTEXT NULL,
            activities MEDIUMTEXT NULL,
            challenges MEDIUMTEXT NULL,
            next_plans MEDIUMTEXT NULL,
            support_needed MEDIUMTEXT NULL,
            submitted_at DATETIME NULL,
            reviewed_at DATETIME NULL,
            reviewed_by INT NULL,
            review_comment TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_smr_user_period (user_id, period),
            KEY idx_smr_supervisor (supervisor_id, status),
            KEY idx_smr_period (period, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS staff_monthly_report_log (
            log_id INT AUTO_INCREMENT PRIMARY KEY,
            report_id INT NOT NULL,
            action VARCHAR(30) NOT NULL,
            note TEXT NULL,
            actor_id INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_smrl_report (report_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    $ready = true;
    foreach ($sql as $q) {
        try {
            if (!$conn->query($q)) {
                $ready = false;
                error_log('monthly-reports schema: ' . $conn->error);
            }
        } catch (Throwable $e) {
            $ready = false;
            error_log('monthly-reports schema: ' . $e->getMessage());
        }
    }
    return $ready;
}

/* ======================================================================
 | Periods
 * ==================================================================== */

/** 'YYYY-MM' when valid and not in the future (and not too old), else null. */
function mr_valid_period(string $p, bool $allowOld = false): ?string
{
    if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $p)) {
        return null;
    }
    if ($p > date('Y-m')) {
        return null;
    }
    if (!$allowOld && $p < date('Y-m', strtotime('first day of -' . MR_MONTHS_BACK . ' months'))) {
        return null;
    }
    return $p;
}

function mr_period_label(string $p): string
{
    $t = strtotime($p . '-01');
    return $t ? date('F Y', $t) : $p;
}

/** Months a report can be written for, newest first: 'YYYY-MM' => 'Month YYYY'. */
function mr_period_options(): array
{
    $out = [];
    $first = new DateTimeImmutable('first day of this month');
    for ($i = 0; $i <= MR_MONTHS_BACK; $i++) {
        $p = $first->modify("-{$i} months")->format('Y-m');
        $out[$p] = mr_period_label($p);
    }
    return $out;
}

/** The month a report is normally due for: last month until the 10th, then this month. */
function mr_default_period(): string
{
    return (int)date('j') <= 10 ? date('Y-m', strtotime('first day of last month')) : date('Y-m');
}

/* ======================================================================
 | People
 * ==================================================================== */

/** Current supervisor (user id) from the latest employee profile, 0 if none. */
function mr_supervisor_id(mysqli $conn, int $userId): int
{
    $r = hr_row($conn, 'SELECT supervisor_id FROM employee_directory WHERE user_id = ? ORDER BY employee_id DESC LIMIT 1', 'i', [$userId]);
    return (int)($r['supervisor_id'] ?? 0);
}

/** User ids whose latest profile names $uid as supervisor. */
function mr_reports_of(mysqli $conn, int $uid): array
{
    $rows = hr_rows(
        $conn,
        'SELECT ed.user_id FROM employee_directory ed
           JOIN users u ON u.user_id = ed.user_id AND u.is_active = 1
          WHERE ed.supervisor_id = ? AND ed.employee_id = (SELECT MAX(e2.employee_id) FROM employee_directory e2 WHERE e2.user_id = ed.user_id)',
        'i',
        [$uid]
    );
    return array_map(fn($r) => (int)$r['user_id'], $rows);
}

/**
 * Set the supervisor of several staff members (latest employee profile).
 * Staff without a profile get a draft profile holding just the supervisor,
 * which they complete later on My Employee Profile. $supervisorId 0 = clear.
 */
function mr_assign_supervisor(mysqli $conn, array $userIds, int $supervisorId, int $actorId): array
{
    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), fn($i) => $i > 0)));
    if (!$userIds) {
        return hr_result(false, 'Tick at least one staff member.');
    }
    $staff = [];
    foreach (hr_staff_users($conn) as $s) {
        $staff[(int)$s['user_id']] = $s;
    }
    if ($supervisorId > 0 && !isset($staff[$supervisorId])) {
        return hr_result(false, 'Choose an active staff member as supervisor.');
    }
    $supName = $supervisorId > 0 ? (string)$staff[$supervisorId]['full_name'] : '';

    $done = [];
    $skipped = [];
    foreach ($userIds as $userId) {
        $person = $staff[$userId] ?? null;
        if (!$person) {
            continue;
        }
        $name = (string)$person['full_name'];
        if ($userId === $supervisorId) {
            $skipped[] = $name . ' (cannot supervise themselves)';
            continue;
        }
        $emp = hr_row($conn, 'SELECT employee_id, supervisor_id FROM employee_directory WHERE user_id = ? ORDER BY employee_id DESC LIMIT 1', 'i', [$userId]);
        $old = (int)($emp['supervisor_id'] ?? 0);
        if ($emp && $old === $supervisorId) {
            continue;
        }
        if ($emp) {
            $ok = hr_exec($conn, 'UPDATE employee_directory SET supervisor_id = ? WHERE employee_id = ?', 'ii',
                [$supervisorId > 0 ? $supervisorId : null, (int)$emp['employee_id']]);
            $employeeId = (int)$emp['employee_id'];
        } else {
            try {
                $ok = hr_exec($conn, "INSERT INTO employee_directory (user_id, full_name, supervisor_id, status) VALUES (?, ?, ?, 'Draft')", 'isi',
                    [$userId, $name, $supervisorId > 0 ? $supervisorId : null]);
            } catch (Throwable $e) {
                error_log('monthly-reports: draft profile for user ' . $userId . ': ' . $e->getMessage());
                $ok = false;
            }
            $employeeId = is_int($ok) ? $ok : 0;
        }
        if ($ok === false) {
            $skipped[] = $name . ' (could not be saved: ' . ($emp ? 'try again' : 'ask them to start My Employee Profile first') . ')';
            continue;
        }
        if ($employeeId > 0) {
            hr_exec($conn, 'INSERT INTO employee_directory_history (employee_id, field_name, old_value, new_value, changed_by) VALUES (?, ?, ?, ?, ?)',
                'isssi', [$employeeId, 'supervisor_id', (string)($old ?: ''), (string)($supervisorId ?: ''), $actorId]);
        }
        // Reports still waiting for review move to the new supervisor.
        if ($supervisorId > 0) {
            hr_exec($conn, "UPDATE staff_monthly_reports SET supervisor_id = ? WHERE user_id = ? AND status = 'Submitted'", 'ii', [$supervisorId, $userId]);
        }
        if ($userId !== $actorId) {
            notify_user($userId, 'Supervisor updated',
                $supervisorId > 0 ? 'Your supervisor is now ' . $supName . '.' : 'Your supervisor has been removed. HR will assign a new one.',
                'info', 0, 'monthly_report_home');
        }
        $done[] = $name;
    }

    if ($supervisorId > 0 && $done && $supervisorId !== $actorId) {
        notify_user($supervisorId, 'New staff to supervise',
            'You now supervise ' . implode(', ', array_slice($done, 0, 5)) . (count($done) > 5 ? ' and ' . (count($done) - 5) . ' more' : '') . '. Their monthly reports will come to you.',
            'info', 0, 'monthly_report_team');
    }
    if (function_exists('log_action') && $done) {
        log_action($actorId, 'Assign supervisor', 'employee_directory', $supervisorId,
            ($supervisorId > 0 ? 'Set supervisor ' . $supName : 'Cleared supervisor') . ' for ' . implode(', ', $done));
    }

    $msg = $done
        ? ($supervisorId > 0 ? $supName . ' is now the supervisor of ' : 'Supervisor cleared for ') . count($done) . (count($done) === 1 ? ' staff member.' : ' staff members.')
        : 'Nothing changed.';
    if ($skipped) {
        $msg .= ' Skipped: ' . implode('; ', $skipped) . '.';
    }
    return hr_result((bool)$done || !$skipped, $msg);
}

/* ======================================================================
 | Reports
 * ==================================================================== */

function mr_select(): string
{
    return 'SELECT r.*, u.full_name AS user_name, u.email AS user_email, s.full_name AS supervisor_name, s.email AS supervisor_email,
                   rv.full_name AS reviewer_name, ed.job_title, d.department_name
              FROM staff_monthly_reports r
              JOIN users u ON u.user_id = r.user_id
              LEFT JOIN users s ON s.user_id = r.supervisor_id
              LEFT JOIN users rv ON rv.user_id = r.reviewed_by
              LEFT JOIN employee_directory ed ON ed.employee_id = (SELECT MAX(e2.employee_id) FROM employee_directory e2 WHERE e2.user_id = r.user_id)
              LEFT JOIN departments d ON d.department_id = ed.department_id';
}

function mr_report(mysqli $conn, int $id): ?array
{
    return $id > 0 ? hr_row($conn, mr_select() . ' WHERE r.report_id = ?', 'i', [$id]) : null;
}

function mr_report_for(mysqli $conn, int $userId, string $period): ?array
{
    return hr_row($conn, mr_select() . ' WHERE r.user_id = ? AND r.period = ?', 'is', [$userId, $period]);
}

function mr_my_reports(mysqli $conn, int $uid): array
{
    return hr_rows($conn, mr_select() . ' WHERE r.user_id = ? ORDER BY r.period DESC', 'i', [$uid]);
}

/** Submitted reports waiting for $uid (all of them for review_any). */
function mr_waiting_for(mysqli $conn, int $uid, bool $any): array
{
    return hr_rows(
        $conn,
        mr_select() . " WHERE r.status = 'Submitted' AND r.user_id <> ? AND (r.supervisor_id = ? OR ? = 1) ORDER BY r.submitted_at",
        'iii',
        [$uid, $uid, $any ? 1 : 0]
    );
}

/** Reports for one month, keyed by user id. */
function mr_reports_in(mysqli $conn, string $period): array
{
    $out = [];
    foreach (hr_rows($conn, mr_select() . ' WHERE r.period = ?', 's', [$period]) as $r) {
        $out[(int)$r['user_id']] = $r;
    }
    return $out;
}

function mr_log(mysqli $conn, int $reportId): array
{
    return hr_rows(
        $conn,
        'SELECT l.*, u.full_name AS actor_name FROM staff_monthly_report_log l LEFT JOIN users u ON u.user_id = l.actor_id
          WHERE l.report_id = ? ORDER BY l.created_at, l.log_id',
        'i',
        [$reportId]
    );
}

function mr_add_log(mysqli $conn, int $reportId, string $action, string $note, int $actorId): void
{
    hr_exec($conn, 'INSERT INTO staff_monthly_report_log (report_id, action, note, actor_id) VALUES (?, ?, NULLIF(?, \'\'), ?)', 'issi',
        [$reportId, $action, $note, $actorId]);
}

function mr_can_edit(array $r, int $uid): bool
{
    return (int)$r['user_id'] === $uid && in_array($r['status'], ['Draft', 'Returned'], true);
}

function mr_can_review(mysqli $conn, array $r, int $uid): bool
{
    if ($r['status'] !== 'Submitted' || (int)$r['user_id'] === $uid) {
        return false;
    }
    return (int)$r['supervisor_id'] === $uid || mr_supervisor_id($conn, (int)$r['user_id']) === $uid || mr_can_review_any();
}

/** Drafts are private to their author until submitted. */
function mr_can_read(mysqli $conn, array $r, int $uid): bool
{
    if ((int)$r['user_id'] === $uid) {
        return true;
    }
    if ($r['status'] === 'Draft') {
        return false;
    }
    return (int)$r['supervisor_id'] === $uid
        || mr_supervisor_id($conn, (int)$r['user_id']) === $uid
        || mr_can_view_all($conn, $uid)
        || mr_can_review_any();
}

/**
 * Save the staff member's own report for a month; $submit sends it to the
 * supervisor. Returns hr_result with 'id'.
 */
function mr_save(mysqli $conn, array $post, int $uid, bool $submit): array
{
    $period = mr_valid_period((string)($post['period'] ?? ''));
    if ($period === null) {
        return hr_result(false, 'Choose a month that has started (up to ' . MR_MONTHS_BACK . ' months back).');
    }
    $existing = mr_report_for($conn, $uid, $period);
    if ($existing && !mr_can_edit($existing, $uid)) {
        return hr_result(false, 'Your report for ' . mr_period_label($period) . ' is ' . strtolower($existing['status']) . ' and can no longer be changed.', ['id' => (int)$existing['report_id']]);
    }

    $values = [];
    foreach (MR_SECTIONS as $col => [$label, , $required]) {
        $v = trim(str_replace("\0", '', (string)($post[$col] ?? '')));
        if (mb_strlen($v) > MR_MAX_SECTION_LENGTH) {
            return hr_result(false, $label . ' is too long (' . number_format(MR_MAX_SECTION_LENGTH) . ' characters at most).', ['id' => (int)($existing['report_id'] ?? 0)]);
        }
        $values[$col] = $v;
    }

    $supervisorId = mr_supervisor_id($conn, $uid);
    if ($submit) {
        $missing = [];
        foreach (MR_SECTIONS as $col => [$label, , $required]) {
            if ($required && $values[$col] === '') {
                $missing[] = $label;
            }
        }
        if ($missing) {
            $submit = false;   // keep their text as a draft
            $missingMsg = 'Saved as a draft. Fill in ' . implode(', ', $missing) . ' before submitting.';
        } elseif ($supervisorId <= 0 || $supervisorId === $uid) {
            $submit = false;
            $missingMsg = 'Saved as a draft. You have no supervisor yet, so it cannot be submitted. Ask HR or the Chief Operations Officer to assign your supervisor.';
        }
    }

    $status = $submit ? 'Submitted' : ($existing['status'] ?? 'Draft');
    $cols = array_keys(MR_SECTIONS);
    if ($existing) {
        $id = (int)$existing['report_id'];
        $set = implode(', ', array_map(fn($c) => "$c = ?", $cols));
        $ok = hr_exec(
            $conn,
            "UPDATE staff_monthly_reports SET $set, status = ?, supervisor_id = ?, submitted_at = IF(? = 1, NOW(), submitted_at) WHERE report_id = ?",
            str_repeat('s', count($cols)) . 'siii',
            array_merge(array_values($values), [$status, $supervisorId > 0 ? $supervisorId : null, $submit ? 1 : 0, $id])
        );
    } else {
        $ok = hr_exec(
            $conn,
            'INSERT INTO staff_monthly_reports (user_id, period, ' . implode(', ', $cols) . ', status, supervisor_id, submitted_at)
             VALUES (?, ?, ' . implode(', ', array_fill(0, count($cols), '?')) . ', ?, ?, IF(? = 1, NOW(), NULL))',
            'is' . str_repeat('s', count($cols)) . 'sii',
            array_merge([$uid, $period], array_values($values), [$status, $supervisorId > 0 ? $supervisorId : null, $submit ? 1 : 0])
        );
        $id = is_int($ok) ? $ok : 0;
    }
    if ($ok === false || $id <= 0) {
        return hr_result(false, 'Your report could not be saved. Please try again.');
    }

    if ($submit) {
        $resubmit = ($existing['status'] ?? '') === 'Returned';
        mr_add_log($conn, $id, $resubmit ? 'Resubmitted' : 'Submitted', '', $uid);
        mr_notify_supervisor($conn, mr_report($conn, $id), $resubmit);
        return hr_result(true, 'Your ' . mr_period_label($period) . ' report was sent to ' . (mr_report($conn, $id)['supervisor_name'] ?? 'your supervisor') . '.', ['id' => $id]);
    }
    if (!$existing) {
        mr_add_log($conn, $id, 'Created', '', $uid);
    }
    return hr_result(!isset($missingMsg), $missingMsg ?? 'Draft saved.', ['id' => $id]);
}

function mr_notify_supervisor(mysqli $conn, ?array $r, bool $resubmit): void
{
    if (!$r || (int)$r['supervisor_id'] <= 0) {
        return;
    }
    $title = ($resubmit ? 'Revised monthly report from ' : 'Monthly report from ') . $r['user_name'];
    $summary = mr_period_label((string)$r['period']) . ' report is waiting for your review.';
    notify_user((int)$r['supervisor_id'], $title, $summary, 'info', (int)$r['report_id'], 'monthly_report');
    if (!empty($r['supervisor_email'])) {
        hr_email(
            (string)$r['supervisor_email'],
            (string)$r['supervisor_name'],
            $title . ' (' . mr_period_label((string)$r['period']) . ')',
            '<p>' . hr_h($r['user_name']) . ' has ' . ($resubmit ? 'revised and resubmitted' : 'submitted') . ' their monthly report for <strong>'
            . hr_h(mr_period_label((string)$r['period'])) . '</strong>.</p>'
            . '<p><a href="' . hr_h(hr_app_url('monthly-reports?view=report&id=' . (int)$r['report_id'])) . '">Open the report</a> to approve it or return it with comments.</p>'
        );
    }
}

/** Supervisor decision: Approved or Returned (comment required to return). */
function mr_review(mysqli $conn, int $id, string $decision, string $comment, int $uid): array
{
    $r = mr_report($conn, $id);
    if (!$r) {
        return hr_result(false, 'Report not found.');
    }
    if (!mr_can_review($conn, $r, $uid)) {
        return hr_result(false, 'This report is not waiting for your review.', ['id' => $id]);
    }
    if (!in_array($decision, ['Approved', 'Returned'], true)) {
        return hr_result(false, 'Choose approve or return.', ['id' => $id]);
    }
    $comment = trim(mb_substr($comment, 0, 5000));
    if ($decision === 'Returned' && $comment === '') {
        return hr_result(false, 'Say what needs to change before returning the report.', ['id' => $id]);
    }
    $ok = hr_exec(
        $conn,
        "UPDATE staff_monthly_reports SET status = ?, reviewed_at = NOW(), reviewed_by = ?, review_comment = NULLIF(?, '') WHERE report_id = ? AND status = 'Submitted'",
        'sisi',
        [$decision, $uid, $comment, $id]
    );
    if ($ok === false) {
        return hr_result(false, 'The decision could not be saved.', ['id' => $id]);
    }
    mr_add_log($conn, $id, $decision, $comment, $uid);

    $period = mr_period_label((string)$r['period']);
    $title = $decision === 'Approved' ? 'Monthly report approved' : 'Monthly report returned';
    $msg = $decision === 'Approved'
        ? 'Your ' . $period . ' report was approved.'
        : 'Your ' . $period . ' report was returned for changes: ' . mb_strimwidth($comment, 0, 200, '...');
    notify_user((int)$r['user_id'], $title, $msg, $decision === 'Approved' ? 'success' : 'warning', $id, 'monthly_report');
    if (!empty($r['user_email'])) {
        hr_email(
            (string)$r['user_email'],
            (string)$r['user_name'],
            $title . ' (' . $period . ')',
            '<p>' . hr_h($msg) . '</p>'
            . ($comment !== '' && $decision === 'Approved' ? '<p>Comments: ' . nl2br(hr_h($comment)) . '</p>' : '')
            . '<p><a href="' . hr_h(hr_app_url('monthly-reports?view=report&id=' . $id)) . '">Open the report</a>'
            . ($decision === 'Returned' ? ', make the changes and submit it again.' : '.') . '</p>'
        );
    }
    if (function_exists('log_action')) {
        log_action($uid, 'Review monthly report', 'staff_monthly_reports', $id, $decision . ': ' . $r['user_name'] . ' ' . $period);
    }
    return hr_result(true, $decision === 'Approved' ? 'Report approved.' : 'Report returned to ' . $r['user_name'] . '.', ['id' => $id]);
}

/** Delete one's own draft (never a submitted or reviewed report). */
function mr_delete_draft(mysqli $conn, int $id, int $uid): array
{
    $r = mr_report($conn, $id);
    if (!$r || (int)$r['user_id'] !== $uid || $r['status'] !== 'Draft') {
        return hr_result(false, 'Only your own drafts can be deleted.');
    }
    hr_exec($conn, 'DELETE FROM staff_monthly_report_log WHERE report_id = ?', 'i', [$id]);
    hr_exec($conn, "DELETE FROM staff_monthly_reports WHERE report_id = ? AND status = 'Draft'", 'i', [$id]);
    return hr_result(true, 'Draft deleted.');
}
