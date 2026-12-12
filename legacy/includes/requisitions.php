<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Petty cash requests
|--------------------------------------------------------------------------
| Staff raise a petty cash request (project code, cash/cheque, description incl.
| payee, line items) and choose a Reviewer and an Approver.
|
|   Draft -> Pending Review -> Pending Approval -> Approved
|                 |                  |
|                 +-- Returned / Rejected (back to the requester)
|
| Each step is signed: the requester on submit, then the reviewer, then the
| approver. Signatures default to the person's profile signature
| (employee_directory.signature_path, via the pva_* helpers) and are copied
| into the row so a later profile change never alters a signed form.
| Every hand-over notifies the next person in the app and by email. The
| branded PDF (layout of the paper "Petty cash request form") is rqn_pdf().
| Page: legacy/requisitions.php. Migration: 2026_12_02_requisitions.sql.
*/

require_once __DIR__ . '/voucher-approval.php';

const RQN_STATUSES = [
    'Draft' => 'badge-secondary',
    'Pending Review' => 'badge-warning',
    'Pending Approval' => 'badge-info',
    'Approved' => 'badge-success',
    'Returned' => 'badge-warning',
    'Rejected' => 'badge-danger',
    'Cancelled' => 'badge-secondary',
];
/** Petty cash is paid in Uganda shillings only (older records keep their stored currency). */
const RQN_CURRENCIES = ['UGX'];
/** Who may review: Finance / Accountant (role, a role based on them, or job title). */
const RQN_REVIEWER_ROLES = ['Finance', 'Accountant'];
const RQN_REVIEWER_TITLE = '/\\b(accountant|finance)\\b/i';
/** Who may approve: Executive Director, Administrators, Chief Operations Officer. */
const RQN_APPROVER_ROLES = ['Executive Director', 'Administrator'];
const RQN_APPROVER_TITLE = '/\\bexecutive\\s+director\\b|\\bchief\\s+(of\\s+)?operations?(\\s+officer)?\\b|\\bCOO\\b/i';
const RQN_MAX_ITEMS = 50;
const RQN_ORG_ADDRESS = [
    'Plot 90, Kanjokya Street',
    'Kampala, Uganda',
    'Tel: +256 392177978',
    'Email: info@hivecolab.com',
    'Website: www.hivecolab.org',
];

/*
|--------------------------------------------------------------------------
| Schema
|--------------------------------------------------------------------------
*/
function rqn_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    $tables = [
        "CREATE TABLE IF NOT EXISTS requisitions (
            requisition_id INT AUTO_INCREMENT PRIMARY KEY,
            req_no VARCHAR(30) NULL,
            requester_id INT NOT NULL,
            project_code VARCHAR(60) NOT NULL DEFAULT '',
            req_date DATE NOT NULL,
            payment_mode VARCHAR(10) NOT NULL DEFAULT 'Cash',
            cheque_no VARCHAR(60) NOT NULL DEFAULT '',
            currency VARCHAR(3) NOT NULL DEFAULT 'UGX',
            description TEXT NOT NULL,
            total_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'Draft',
            reviewer_id INT NOT NULL DEFAULT 0,
            approver_id INT NOT NULL DEFAULT 0,
            prepared_signature MEDIUMBLOB NULL,
            prepared_signature_mime VARCHAR(40) NULL,
            submitted_at DATETIME NULL,
            reviewed_signature MEDIUMBLOB NULL,
            reviewed_signature_mime VARCHAR(40) NULL,
            reviewed_at DATETIME NULL,
            review_comments TEXT NULL,
            approved_signature MEDIUMBLOB NULL,
            approved_signature_mime VARCHAR(40) NULL,
            approved_at DATETIME NULL,
            approval_comments TEXT NULL,
            return_reason TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_rqn_requester (requester_id),
            KEY idx_rqn_reviewer (reviewer_id, status),
            KEY idx_rqn_approver (approver_id, status),
            KEY idx_rqn_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS requisition_items (
            item_id INT AUTO_INCREMENT PRIMARY KEY,
            requisition_id INT NOT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            donor_code VARCHAR(60) NOT NULL DEFAULT '',
            cost_centre VARCHAR(60) NOT NULL DEFAULT '',
            gl_code VARCHAR(60) NOT NULL DEFAULT '',
            description VARCHAR(500) NOT NULL DEFAULT '',
            qty DECIMAL(12,2) NOT NULL DEFAULT 0,
            unit_cost DECIMAL(15,2) NOT NULL DEFAULT 0,
            total DECIMAL(15,2) NOT NULL DEFAULT 0,
            KEY idx_rqni_req (requisition_id, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS requisition_events (
            event_id INT AUTO_INCREMENT PRIMARY KEY,
            requisition_id INT NOT NULL,
            user_id INT NOT NULL DEFAULT 0,
            action VARCHAR(40) NOT NULL,
            comments TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_rqne_req (requisition_id, event_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS petty_cash_codes (
            code_id INT AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(60) NOT NULL,
            name VARCHAR(190) NOT NULL DEFAULT '',
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_by INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_pcc_code (code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];

    try {
        foreach ($tables as $sql) {
            if (!$conn->query($sql)) {
                error_log('[requisitions] schema: ' . $conn->error);
                return $ready = false;
            }
        }
        return $ready = true;
    } catch (Throwable $e) {
        error_log('[requisitions] schema: ' . $e->getMessage());
        return $ready = false;
    }
}

/*
|--------------------------------------------------------------------------
| Reading
|--------------------------------------------------------------------------
*/
function rqn_ref(array $r): string
{
    $no = trim((string)($r['req_no'] ?? ''));
    return $no !== '' ? $no : 'REQ-' . str_pad((string)(int)($r['requisition_id'] ?? 0), 4, '0', STR_PAD_LEFT);
}

function rqn_can_view_all(): bool
{
    return function_exists('ims_allowed')
        && ims_allowed('requisitions.view_all', ['Administrator', 'Finance'], 'View every staff requisition');
}

function rqn_find(mysqli $conn, int $id): ?array
{
    $stmt = $conn->prepare(
        "SELECT r.*, u.full_name AS requester_name, u.email AS requester_email,
                rv.full_name AS reviewer_name, ap.full_name AS approver_name,
                COALESCE(d.department_name, '') AS requester_department
           FROM requisitions r
           LEFT JOIN users u ON u.user_id = r.requester_id
           LEFT JOIN users rv ON rv.user_id = r.reviewer_id
           LEFT JOIN users ap ON ap.user_id = r.approver_id
           LEFT JOIN employee_directory ed ON ed.user_id = r.requester_id
           LEFT JOIN departments d ON d.department_id = ed.department_id
          WHERE r.requisition_id = ? LIMIT 1"
    );
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function rqn_items(mysqli $conn, int $id): array
{
    $stmt = $conn->prepare('SELECT * FROM requisition_items WHERE requisition_id = ? ORDER BY sort_order, item_id');
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function rqn_events(mysqli $conn, int $id): array
{
    $stmt = $conn->prepare(
        'SELECT e.*, u.full_name FROM requisition_events e LEFT JOIN users u ON u.user_id = e.user_id
          WHERE e.requisition_id = ? ORDER BY e.event_id'
    );
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** Requester, assigned reviewer/approver, or someone allowed to see all. */
function rqn_can_view(array $r, int $uid): bool
{
    if ($uid > 0 && ($r['status'] ?? '') === 'Draft') {
        return (int)$r['requester_id'] === $uid;   // drafts stay private to their author
    }
    return $uid > 0 && (
        (int)$r['requester_id'] === $uid
        || (int)$r['reviewer_id'] === $uid
        || (int)$r['approver_id'] === $uid
        || rqn_can_view_all()
    );
}

function rqn_is_editable(array $r, int $uid): bool
{
    return (int)$r['requester_id'] === $uid && in_array($r['status'], ['Draft', 'Returned'], true);
}

/** 'review' / 'approve' when it is this user's turn, else ''. */
function rqn_my_step(array $r, int $uid): string
{
    if ($uid <= 0) {
        return '';
    }
    if ($r['status'] === 'Pending Review' && (int)$r['reviewer_id'] === $uid) {
        return 'review';
    }
    if ($r['status'] === 'Pending Approval' && (int)$r['approver_id'] === $uid) {
        return 'approve';
    }
    return '';
}

/**
 * Lists for the page. $view: mine | action | handled | all.
 * @return list<array<string,mixed>>
 */
function rqn_list(mysqli $conn, int $uid, string $view, string $q = '', string $status = ''): array
{
    $where = [];
    $types = '';
    $params = [];

    switch ($view) {
        case 'action':
            $where[] = "((r.status = 'Pending Review' AND r.reviewer_id = ?) OR (r.status = 'Pending Approval' AND r.approver_id = ?))";
            $types .= 'ii';
            array_push($params, $uid, $uid);
            break;
        case 'handled':
            $where[] = "r.requester_id <> ? AND (r.reviewer_id = ? OR r.approver_id = ?) AND r.status <> 'Draft'";
            $types .= 'iii';
            array_push($params, $uid, $uid, $uid);
            break;
        case 'all':
            $where[] = "r.status <> 'Draft'";
            break;
        default:
            $where[] = 'r.requester_id = ?';
            $types .= 'i';
            $params[] = $uid;
    }

    if ($status === 'open') {
        $where[] = "r.status IN ('Pending Review', 'Pending Approval')";
    } elseif ($status === 'todo') {
        $where[] = "r.status IN ('Draft', 'Returned')";
    } elseif ($status !== '' && isset(RQN_STATUSES[$status])) {
        $where[] = 'r.status = ?';
        $types .= 's';
        $params[] = $status;
    }
    if ($q !== '') {
        $where[] = '(r.req_no LIKE ? OR r.project_code LIKE ? OR r.description LIKE ? OR u.full_name LIKE ?)';
        $like = '%' . $q . '%';
        $types .= 'ssss';
        array_push($params, $like, $like, $like, $like);
    }

    $sql = "SELECT r.requisition_id, r.req_no, r.project_code, r.req_date, r.payment_mode, r.currency,
                   r.description, r.total_amount, r.status, r.requester_id, r.reviewer_id, r.approver_id,
                   r.submitted_at, r.reviewed_at, r.approved_at, r.created_at,
                   r.updated_at, u.full_name AS requester_name, rv.full_name AS reviewer_name, ap.full_name AS approver_name
              FROM requisitions r
              LEFT JOIN users u ON u.user_id = r.requester_id
              LEFT JOIN users rv ON rv.user_id = r.reviewer_id
              LEFT JOIN users ap ON ap.user_id = r.approver_id
             WHERE " . implode(' AND ', $where) . '
             ORDER BY r.updated_at DESC, r.requisition_id DESC
             LIMIT 300';

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return [];
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** Petty cash requests waiting for this user's review or approval (sidebar badge, tab count). */
function rqn_waiting_count(mysqli $conn, int $uid): int
{
    try {
        $stmt = $conn->prepare(
            "SELECT COUNT(*) FROM requisitions
              WHERE (status = 'Pending Review' AND reviewer_id = ?) OR (status = 'Pending Approval' AND approver_id = ?)"
        );
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('ii', $uid, $uid);
        $stmt->execute();
        $count = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
        $stmt->close();
        return $count;
    } catch (Throwable $e) {
        return 0;   // table not created yet
    }
}

/** "UGX 1,450,000" / "USD 12.50"; $withCode = false leaves out the currency code. */
/**
 * Figures for the statistics cards. Personal counts always; the
 * organisation-wide ones only matter to people who can view all.
 * @return array<string,int|float>
 */
function rqn_stats(mysqli $conn, int $uid): array
{
    $empty = ['waiting' => 0, 'mine_open' => 0, 'mine_todo' => 0, 'mine_approved' => 0, 'mine_closed' => 0,
        'all_open' => 0, 'all_month' => 0, 'all_month_ugx' => 0.0];
    try {
        $stmt = $conn->prepare(
            "SELECT
                COALESCE(SUM((status = 'Pending Review' AND reviewer_id = ?) OR (status = 'Pending Approval' AND approver_id = ?)), 0) AS waiting,
                COALESCE(SUM(requester_id = ? AND status IN ('Pending Review', 'Pending Approval')), 0) AS mine_open,
                COALESCE(SUM(requester_id = ? AND status IN ('Draft', 'Returned')), 0) AS mine_todo,
                COALESCE(SUM(requester_id = ? AND status = 'Approved'), 0) AS mine_approved,
                COALESCE(SUM(requester_id = ? AND status IN ('Rejected', 'Cancelled')), 0) AS mine_closed,
                COALESCE(SUM(status IN ('Pending Review', 'Pending Approval')), 0) AS all_open,
                COALESCE(SUM(status = 'Approved' AND approved_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')), 0) AS all_month,
                COALESCE(SUM(CASE WHEN status = 'Approved' AND currency = 'UGX' AND approved_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN total_amount END), 0) AS all_month_ugx
               FROM requisitions"
        );
        if (!$stmt) {
            return $empty;
        }
        $stmt->bind_param('iiiiii', $uid, $uid, $uid, $uid, $uid, $uid);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();
        foreach ($empty as $key => $default) {
            $empty[$key] = is_float($default) ? (float)($row[$key] ?? 0) : (int)($row[$key] ?? 0);
        }
        return $empty;
    } catch (Throwable $e) {
        return $empty;
    }
}

/**
 * Where a petty cash request is in its journey, for the tracker.
 * @return array{steps:list<array{label:string,state:string,who:string,when:?string}>,holder:string,since:?string,note:string}
 */
function rqn_track(array $r): array
{
    $status = (string)$r['status'];
    $sent = !in_array($status, ['Draft', 'Returned'], true) && !empty($r['submitted_at']);
    $reviewed = !empty($r['reviewed_at']) && $status !== 'Returned';
    $approved = $status === 'Approved';
    $stopped = in_array($status, ['Rejected', 'Cancelled'], true);

    $state = static function (bool $done, bool $now, bool $bad): string {
        return $bad ? 'bad' : ($done ? 'done' : ($now ? 'now' : 'todo'));
    };
    $steps = [
        ['label' => 'Prepared', 'state' => $state($sent, !$sent && !$stopped, false), 'who' => (string)($r['requester_name'] ?? ''), 'when' => $sent ? $r['submitted_at'] : null],
        ['label' => 'Reviewed', 'state' => $state($reviewed, $status === 'Pending Review', $stopped && $sent && !$reviewed), 'who' => (string)($r['reviewer_name'] ?? ''), 'when' => $reviewed ? $r['reviewed_at'] : null],
        ['label' => 'Approved', 'state' => $state($approved, $status === 'Pending Approval', $stopped && $reviewed), 'who' => (string)($r['approver_name'] ?? ''), 'when' => $approved ? $r['approved_at'] : null],
    ];

    [$holder, $since, $note] = match ($status) {
        'Pending Review' => [(string)($r['reviewer_name'] ?? ''), $r['submitted_at'] ?? null, 'Waiting for review'],
        'Pending Approval' => [(string)($r['approver_name'] ?? ''), $r['reviewed_at'] ?? null, 'Waiting for approval'],
        'Returned' => [(string)($r['requester_name'] ?? ''), $r['updated_at'] ?? null, 'Returned for changes'],
        'Draft' => [(string)($r['requester_name'] ?? ''), $r['created_at'] ?? null, 'Not sent yet'],
        'Approved' => ['', $r['approved_at'] ?? null, 'Approved'],
        'Rejected' => ['', $r['updated_at'] ?? null, 'Rejected'],
        default => ['', $r['updated_at'] ?? null, $status],
    };
    return ['steps' => $steps, 'holder' => $holder, 'since' => $since, 'note' => $note];
}

/** "3 days", "5 hours", "just now". */
function rqn_age(?string $since): string
{
    if (!$since || ($t = strtotime($since)) === false) {
        return '';
    }
    $s = max(0, time() - $t);
    return match (true) {
        $s < 3600 => $s < 120 ? 'just now' : intdiv($s, 60) . ' min',
        $s < 86400 => intdiv($s, 3600) . ' h',
        default => intdiv($s, 86400) . ' day' . (intdiv($s, 86400) === 1 ? '' : 's'),
    };
}

function rqn_money(float $amount, string $currency = '', bool $withCode = true): string
{
    $decimals = in_array($currency, ['UGX', 'KES'], true) ? 0 : 2;
    $text = number_format($amount, $decimals);
    return $withCode && $currency !== '' ? $currency . ' ' . $text : $text;
}

/*
|--------------------------------------------------------------------------
| Writing
|--------------------------------------------------------------------------
*/
function rqn_log(mysqli $conn, int $id, int $uid, string $action, string $comments = ''): void
{
    $stmt = $conn->prepare('INSERT INTO requisition_events (requisition_id, user_id, action, comments) VALUES (?, ?, ?, ?)');
    if ($stmt) {
        $stmt->bind_param('iiss', $id, $uid, $action, $comments);
        $stmt->execute();
        $stmt->close();
    }
}

/** Active staff that can be chosen (any role), with their latest job title. */
function rqn_people(mysqli $conn, int $uid): array
{
    static $titles = null;
    $people = pva_approvers($conn, $uid);
    if ($titles === null) {
        $titles = [];
        $res = $conn->query('SELECT ed.user_id, ed.job_title FROM employee_directory ed
            WHERE ed.employee_id = (SELECT MAX(e2.employee_id) FROM employee_directory e2 WHERE e2.user_id = ed.user_id)');
        foreach ($res ? $res->fetch_all(MYSQLI_ASSOC) : [] as $row) {
            $titles[(int)$row['user_id']] = (string)$row['job_title'];
        }
    }
    foreach ($people as &$p) {
        $p['job_title'] = $titles[(int)$p['user_id']] ?? '';
    }
    unset($p);
    return $people;
}

/** True when $person's role (or the built-in role it is based on) or job title qualifies. */
function rqn_person_matches(mysqli $conn, array $person, array $roles, string $titlePattern): bool
{
    $role = (string)($person['role'] ?? '');
    $base = function_exists('ims_effective_role') ? ims_effective_role($conn, $role) : $role;
    return in_array($role, $roles, true) || in_array($base, $roles, true)
        || preg_match($titlePattern, $role) === 1
        || preg_match($titlePattern, (string)($person['job_title'] ?? '')) === 1;
}

/** People who may review petty cash: Finance / Accountant only. */
function rqn_reviewers(mysqli $conn, int $uid): array
{
    return array_values(array_filter(rqn_people($conn, $uid), static fn($p) => rqn_person_matches($conn, $p, RQN_REVIEWER_ROLES, RQN_REVIEWER_TITLE)));
}

/** People who may approve petty cash: Executive Director, Administrators, Chief Operations Officer only. */
function rqn_approvers(mysqli $conn, int $uid): array
{
    return array_values(array_filter(rqn_people($conn, $uid), static fn($p) => rqn_person_matches($conn, $p, RQN_APPROVER_ROLES, RQN_APPROVER_TITLE)));
}

/*
|--------------------------------------------------------------------------
| Project / program codes (the dropdown on the request form)
|--------------------------------------------------------------------------
| Set up by Administrators, Finance and Accountants on requisitions?view=codes.
| A request stores the code text itself, so renaming, hiding or deleting a
| code never changes requests that were already raised.
*/
function rqn_can_manage_codes(mysqli $conn): bool
{
    if (ims_allowed('requisitions.manage_codes', ['Administrator', 'Finance', 'Accountant'], 'Set up petty cash project/program codes')) {
        return true;
    }
    // Same rule as the petty cash reviewers: an Accountant / Finance role or job title.
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $stmt = $conn->prepare('SELECT job_title FROM employee_directory WHERE user_id = ? ORDER BY employee_id DESC LIMIT 1');
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $title = (string)($stmt->get_result()->fetch_assoc()['job_title'] ?? '');
    $stmt->close();
    return rqn_person_matches($conn, ['role' => (string)($_SESSION['role'] ?? ''), 'job_title' => $title], RQN_REVIEWER_ROLES, RQN_REVIEWER_TITLE);
}

/** @return list<array<string,mixed>> every code, with how many requests use it */
function rqn_codes(mysqli $conn, bool $activeOnly = false): array
{
    $res = $conn->query('SELECT c.code_id, c.code, c.name, c.is_active'
        . ($activeOnly ? '' : ', (SELECT COUNT(*) FROM requisitions r WHERE r.project_code = c.code) AS used')
        . ' FROM petty_cash_codes c' . ($activeOnly ? ' WHERE c.is_active = 1' : '') . ' ORDER BY c.is_active DESC, c.code');
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

/**
 * Add / change / show-hide / delete a code, or copy in the codes already on
 * Projects and Programs.
 * @return array{ok:bool,message:string,id:int}
 */
function rqn_code_action(mysqli $conn, int $uid, string $action, array $post): array
{
    $done = static fn(bool $ok, string $message): array => ['ok' => $ok, 'message' => $message, 'id' => 0];
    if (!rqn_can_manage_codes($conn)) {
        return $done(false, 'Only Administrators, Finance and Accountants can set up project/program codes.');
    }
    $codeId = (int)($post['code_id'] ?? 0);

    try {
        if ($action === 'code_import') {
            $added = 0;
            foreach (['SELECT project_code AS code, project_name AS name FROM projects', 'SELECT program_code AS code, program_name AS name FROM programs'] as $sql) {
                $res = $conn->query($sql);
                $ins = $conn->prepare('INSERT IGNORE INTO petty_cash_codes (code, name, created_by) VALUES (?, ?, ?)');
                foreach ($res ? $res->fetch_all(MYSQLI_ASSOC) : [] as $row) {
                    $code = mb_substr(trim((string)$row['code']), 0, 60);
                    $name = mb_substr(trim((string)$row['name']), 0, 190);
                    if ($code === '') {
                        continue;
                    }
                    $ins->bind_param('ssi', $code, $name, $uid);
                    $ins->execute();
                    $added += max(0, $ins->affected_rows);
                }
                $ins->close();
            }
            log_action($uid, 'Import Petty Cash Codes', 'petty_cash_codes', 0, "Added $added code(s) from projects and programs");
            return $done(true, $added > 0 ? $added . ' code' . ($added === 1 ? '' : 's') . ' added from Projects and Programs.' : 'Nothing to add: every project and program code is already listed.');
        }

        if ($action === 'code_save') {
            $code = mb_substr(trim((string)($post['code'] ?? '')), 0, 60);
            $name = mb_substr(trim((string)($post['name'] ?? '')), 0, 190);
            if ($code === '' || $name === '') {
                return $done(false, 'Enter both the code and the project or program name.');
            }
            $dup = $conn->prepare('SELECT 1 FROM petty_cash_codes WHERE code = ? AND code_id <> ? LIMIT 1');
            $dup->bind_param('si', $code, $codeId);
            $dup->execute();
            $exists = (bool)$dup->get_result()->fetch_assoc();
            $dup->close();
            if ($exists) {
                return $done(false, 'The code ' . $code . ' is already on the list.');
            }
            if ($codeId > 0) {
                $stmt = $conn->prepare('UPDATE petty_cash_codes SET code = ?, name = ? WHERE code_id = ?');
                $stmt->bind_param('ssi', $code, $name, $codeId);
            } else {
                $stmt = $conn->prepare('INSERT INTO petty_cash_codes (code, name, created_by) VALUES (?, ?, ?)');
                $stmt->bind_param('ssi', $code, $name, $uid);
            }
            $stmt->execute();
            $stmt->close();
            log_action($uid, $codeId > 0 ? 'Update Petty Cash Code' : 'Add Petty Cash Code', 'petty_cash_codes', $codeId ?: (int)$conn->insert_id, $code . ' - ' . $name);
            return $done(true, 'Code ' . $code . ' saved.');
        }

        if ($action === 'code_toggle') {
            $stmt = $conn->prepare('UPDATE petty_cash_codes SET is_active = 1 - is_active WHERE code_id = ?');
            $message = 'Code updated.';
        } else {
            $stmt = $conn->prepare('DELETE FROM petty_cash_codes WHERE code_id = ?');
            $message = 'Code deleted.';
        }
        $stmt->bind_param('i', $codeId);
        $stmt->execute();
        $changed = $stmt->affected_rows > 0;
        $stmt->close();
        if ($changed) {
            log_action($uid, $action === 'code_toggle' ? 'Show/Hide Petty Cash Code' : 'Delete Petty Cash Code', 'petty_cash_codes', $codeId);
        }
        return $done($changed, $changed ? $message : 'That code no longer exists.');
    } catch (Throwable $e) {
        error_log('[requisitions] codes: ' . $e->getMessage());
        return $done(false, 'The code could not be saved. Please try again.');
    }
}

/** True for items saved before the donor / cost centre / G.L fields left the form. */
function rqn_items_have_codes(array $items): bool
{
    foreach ($items as $it) {
        if (trim($it['donor_code'] . $it['cost_centre'] . $it['gl_code']) !== '') {
            return true;
        }
    }
    return false;
}

/**
 * Reads the line items posted as items[n][field].
 * @return list<array{description:string,qty:float,unit_cost:float,total:float}>
 */
function rqn_read_items(array $post): array
{
    $items = [];
    $clip = static fn($v, int $len): string => mb_substr(trim((string)$v), 0, $len);
    $num = static function ($v): float {
        $v = str_replace([',', ' '], '', trim((string)$v));
        return is_numeric($v) ? max(0.0, round((float)$v, 2)) : 0.0;
    };

    foreach ((array)($post['items'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $item = [
            'description' => $clip($row['description'] ?? '', 500),
            'qty' => $num($row['qty'] ?? ''),
            'unit_cost' => $num($row['unit_cost'] ?? ''),
        ];
        if ($item['description'] === '' && $item['qty'] == 0 && $item['unit_cost'] == 0) {
            continue;   // blank row
        }
        $item['total'] = round($item['qty'] * $item['unit_cost'], 2);
        $items[] = $item;
        if (count($items) >= RQN_MAX_ITEMS) {
            break;
        }
    }
    return $items;
}

/**
 * Create or update a draft; with $submit, validate everything, sign and
 * send it to the reviewer.
 * @return array{ok:bool,message:string,id:int}
 */
function rqn_save(mysqli $conn, int $uid, int $id, array $post, bool $submit): array
{
    $existing = null;
    if ($id > 0) {
        $existing = rqn_find($conn, $id);
        if (!$existing || !rqn_is_editable($existing, $uid)) {
            return ['ok' => false, 'message' => 'This petty cash request can no longer be edited.', 'id' => $id];
        }
    }

    $projectCode = mb_substr(trim((string)($post['project_code'] ?? '')), 0, 60);
    $date = (string)($post['req_date'] ?? '');
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) ? $date : date('Y-m-d');
    $mode = ($post['payment_mode'] ?? '') === 'Cheque' ? 'Cheque' : 'Cash';
    $chequeNo = $mode === 'Cheque' ? mb_substr(trim((string)($post['cheque_no'] ?? '')), 0, 60) : '';
    $currency = 'UGX';   // petty cash is UGX only
    $description = mb_substr(trim((string)($post['description'] ?? '')), 0, 5000);
    $reviewer = (int)($post['reviewer_id'] ?? 0);
    $approver = (int)($post['approver_id'] ?? 0);
    $items = rqn_read_items($post);
    $total = round(array_sum(array_column($items, 'total')), 2);

    // Must be on the list; an older request may keep the code it already has.
    if ($projectCode !== '' && $projectCode !== (string)($existing['project_code'] ?? '')
        && !in_array($projectCode, array_column(rqn_codes($conn, true), 'code'), true)) {
        return ['ok' => false, 'message' => 'Choose the project/program code from the list.', 'id' => $id];
    }
    if ($reviewer > 0 && !in_array($reviewer, array_column(rqn_reviewers($conn, $uid), 'user_id'), true)) {
        return ['ok' => false, 'message' => 'The reviewer must be from Finance (Finance or Accountant).', 'id' => $id];
    }
    if ($approver > 0 && !in_array($approver, array_column(rqn_approvers($conn, $uid), 'user_id'), true)) {
        return ['ok' => false, 'message' => 'The approver must be the Executive Director, an Administrator or the Chief Operations Officer.', 'id' => $id];
    }

    $signature = null;
    if ($submit) {
        $errors = [];
        if ($description === '') {
            $errors[] = 'describe the transaction (include the payee)';
        }
        if (!$items) {
            $errors[] = 'add at least one line item';
        } elseif ($total <= 0) {
            $errors[] = 'enter quantities and unit costs';
        }
        if ($reviewer <= 0) {
            $errors[] = 'choose a reviewer';
        }
        if ($approver <= 0) {
            $errors[] = 'choose an approver';
        }
        if ($reviewer > 0 && $reviewer === $approver) {
            $errors[] = 'choose different people as reviewer and approver';
        }
        if ($errors) {
            return ['ok' => false, 'message' => 'Before sending, please ' . implode(', ', $errors) . '.', 'id' => $id];
        }
        try {
            $signature = rqn_signature_input($conn, $uid);
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'id' => $id];
        }
    }

    $conn->begin_transaction();
    try {
        if ($existing) {
            $stmt = $conn->prepare(
                'UPDATE requisitions SET project_code = ?, req_date = ?, payment_mode = ?, cheque_no = ?, currency = ?,
                        description = ?, total_amount = ?, reviewer_id = ?, approver_id = ?
                  WHERE requisition_id = ?'
            );
            $stmt->bind_param('ssssssdiii', $projectCode, $date, $mode, $chequeNo, $currency, $description, $total, $reviewer, $approver, $id);
            $stmt->execute();
            $stmt->close();
            $del = $conn->prepare('DELETE FROM requisition_items WHERE requisition_id = ?');
            $del->bind_param('i', $id);
            $del->execute();
            $del->close();
        } else {
            $stmt = $conn->prepare(
                "INSERT INTO requisitions (requester_id, project_code, req_date, payment_mode, cheque_no, currency, description,
                                           total_amount, status, reviewer_id, approver_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Draft', ?, ?)"
            );
            $stmt->bind_param('issssssdii', $uid, $projectCode, $date, $mode, $chequeNo, $currency, $description, $total, $reviewer, $approver);
            $stmt->execute();
            $id = (int)$stmt->insert_id;
            $stmt->close();
            $no = 'PC-' . date('Y') . '-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
            $upd = $conn->prepare('UPDATE requisitions SET req_no = ? WHERE requisition_id = ?');
            $upd->bind_param('si', $no, $id);
            $upd->execute();
            $upd->close();
            rqn_log($conn, $id, $uid, 'created');
        }

        if ($items) {
            $ins = $conn->prepare(
                'INSERT INTO requisition_items (requisition_id, sort_order, description, qty, unit_cost, total)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            foreach ($items as $i => $item) {
                $ins->bind_param('iisddd', $id, $i, $item['description'], $item['qty'], $item['unit_cost'], $item['total']);
                $ins->execute();
            }
            $ins->close();
        }

        if ($submit && $signature) {
            $null = null;
            $stmt = $conn->prepare(
                "UPDATE requisitions SET status = 'Pending Review', prepared_signature = ?, prepared_signature_mime = ?,
                        submitted_at = NOW(), reviewed_signature = NULL, reviewed_signature_mime = NULL, reviewed_at = NULL,
                        review_comments = NULL, approved_signature = NULL, approved_signature_mime = NULL, approved_at = NULL,
                        approval_comments = NULL
                  WHERE requisition_id = ?"
            );
            $stmt->bind_param('bsi', $null, $signature['mime'], $id);
            $stmt->send_long_data(0, $signature['data']);
            $stmt->execute();
            $stmt->close();
            rqn_log($conn, $id, $uid, $existing && $existing['status'] === 'Returned' ? 'resubmitted' : 'submitted');
        }

        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('[requisitions] save: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'The petty cash request could not be saved. Please try again.', 'id' => (int)($existing['requisition_id'] ?? 0)];
    }

    if (!$submit) {
        return ['ok' => true, 'message' => 'Draft saved.', 'id' => $id];
    }

    $r = rqn_find($conn, $id);
    if ($r) {
        rqn_notify($conn, (int)$r['reviewer_id'], 'Petty cash request to review: ' . rqn_ref($r),
            ($r['requester_name'] ?? 'A colleague') . ' sent you petty cash request ' . rqn_ref($r) . ' ('
            . rqn_money((float)$r['total_amount'], (string)$r['currency']) . ') to review.' . "\n\n" . rqn_excerpt((string)$r['description']),
            'warning', $id);
    }
    return ['ok' => true, 'message' => 'Petty cash request sent to ' . ($r['reviewer_name'] ?? 'the reviewer') . ' for review.', 'id' => $id];
}

/**
 * The signature for this step: drawn / uploaded, else the profile signature.
 * @return array{data:string,mime:string}
 * @throws InvalidArgumentException
 */
function rqn_signature_input(mysqli $conn, int $uid): array
{
    $signature = pva_read_signature_input('signature_data', 'signature_file');
    if ($signature === null) {
        $signature = pva_profile_signature($conn, $uid);
    }
    if ($signature === null) {
        throw new InvalidArgumentException('Please sign: draw your signature or upload an image (or save one on your profile).');
    }
    return $signature;
}

/**
 * Reviewer / approver decision: approve | return | reject.
 * @return array{ok:bool,message:string,id:int}
 */
function rqn_decide(mysqli $conn, int $uid, int $id, string $decision, string $comments): array
{
    $r = rqn_find($conn, $id);
    $step = $r ? rqn_my_step($r, $uid) : '';
    if (!$r || $step === '') {
        return ['ok' => false, 'message' => 'This petty cash request is not waiting for you.', 'id' => $id];
    }
    $comments = mb_substr(trim($comments), 0, 2000);
    if (!in_array($decision, ['approve', 'return', 'reject'], true)) {
        return ['ok' => false, 'message' => 'Unknown decision.', 'id' => $id];
    }
    if ($decision !== 'approve' && $comments === '') {
        return ['ok' => false, 'message' => 'Please give a reason so the requester knows what to change.', 'id' => $id];
    }

    $ref = rqn_ref($r);
    $actor = pva_user_name($conn, $uid) ?: 'The ' . ($step === 'review' ? 'reviewer' : 'approver');
    $requester = (int)$r['requester_id'];

    if ($decision === 'approve') {
        try {
            $signature = rqn_signature_input($conn, $uid);
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'id' => $id];
        }
        $null = null;
        if ($step === 'review') {
            $stmt = $conn->prepare(
                "UPDATE requisitions SET status = 'Pending Approval', reviewed_signature = ?, reviewed_signature_mime = ?,
                        reviewed_at = NOW(), review_comments = ?
                  WHERE requisition_id = ? AND status = 'Pending Review'"
            );
        } else {
            $stmt = $conn->prepare(
                "UPDATE requisitions SET status = 'Approved', approved_signature = ?, approved_signature_mime = ?,
                        approved_at = NOW(), approval_comments = ?
                  WHERE requisition_id = ? AND status = 'Pending Approval'"
            );
        }
        $stmt->bind_param('bssi', $null, $signature['mime'], $comments, $id);
        $stmt->send_long_data(0, $signature['data']);
        $stmt->execute();
        $changed = $stmt->affected_rows > 0;
        $stmt->close();
        if (!$changed) {
            return ['ok' => false, 'message' => 'This petty cash request changed meanwhile. Refresh and try again.', 'id' => $id];
        }
        rqn_log($conn, $id, $uid, $step === 'review' ? 'reviewed' : 'approved', $comments);

        if ($step === 'review') {
            rqn_notify($conn, (int)$r['approver_id'], 'Petty cash request to approve: ' . $ref,
                ($r['requester_name'] ?? 'A colleague') . "'s petty cash request " . $ref . ' ('
                . rqn_money((float)$r['total_amount'], (string)$r['currency']) . ') was reviewed by ' . $actor . ' and is waiting for your approval.'
                . ($comments !== '' ? "\n\nReviewer's comments: " . $comments : ''),
                'warning', $id);
            rqn_notify($conn, $requester, 'Petty cash request reviewed: ' . $ref,
                $actor . ' reviewed your petty cash request ' . $ref . '. It is now with ' . ($r['approver_name'] ?? 'the approver') . ' for approval.',
                'info', $id);
            return ['ok' => true, 'message' => 'Reviewed and sent to ' . ($r['approver_name'] ?? 'the approver') . ' for approval.', 'id' => $id];
        }

        rqn_notify($conn, $requester, 'Petty cash request approved: ' . $ref,
            $actor . ' approved your petty cash request ' . $ref . ' (' . rqn_money((float)$r['total_amount'], (string)$r['currency']) . '). The signed form is attached.'
            . ($comments !== '' ? "\n\nComments: " . $comments : ''),
            'success', $id, true);
        rqn_notify($conn, (int)$r['reviewer_id'], 'Petty cash request approved: ' . $ref,
            'Petty cash request ' . $ref . ' that you reviewed was approved by ' . $actor . '.', 'success', $id);
        return ['ok' => true, 'message' => 'Petty cash request approved. ' . ($r['requester_name'] ?? 'The requester') . ' has been notified.', 'id' => $id];
    }

    $newStatus = $decision === 'return' ? 'Returned' : 'Rejected';
    $from = $step === 'review' ? 'Pending Review' : 'Pending Approval';
    $stmt = $conn->prepare('UPDATE requisitions SET status = ?, return_reason = ? WHERE requisition_id = ? AND status = ?');
    $stmt->bind_param('ssis', $newStatus, $comments, $id, $from);
    $stmt->execute();
    $changed = $stmt->affected_rows > 0;
    $stmt->close();
    if (!$changed) {
        return ['ok' => false, 'message' => 'This petty cash request changed meanwhile. Refresh and try again.', 'id' => $id];
    }
    rqn_log($conn, $id, $uid, $decision === 'return' ? 'returned' : 'rejected', $comments);

    if ($decision === 'return') {
        rqn_notify($conn, $requester, 'Petty cash request returned: ' . $ref,
            $actor . ' returned your petty cash request ' . $ref . " for changes.\n\nReason: " . $comments . "\n\nEdit it and send it again.", 'warning', $id);
        if ($step === 'approve') {
            rqn_notify($conn, (int)$r['reviewer_id'], 'Petty cash request returned: ' . $ref,
                'Petty cash request ' . $ref . ' that you reviewed was returned to the requester by ' . $actor . ".\n\nReason: " . $comments, 'info', $id);
        }
        return ['ok' => true, 'message' => 'Returned to ' . ($r['requester_name'] ?? 'the requester') . ' for changes.', 'id' => $id];
    }

    rqn_notify($conn, $requester, 'Petty cash request rejected: ' . $ref,
        $actor . ' rejected your petty cash request ' . $ref . ".\n\nReason: " . $comments, 'danger', $id);
    if ($step === 'approve') {
        rqn_notify($conn, (int)$r['reviewer_id'], 'Petty cash request rejected: ' . $ref,
            'Petty cash request ' . $ref . ' that you reviewed was rejected by ' . $actor . ".\n\nReason: " . $comments, 'info', $id);
    }
    return ['ok' => true, 'message' => 'Petty cash request rejected. ' . ($r['requester_name'] ?? 'The requester') . ' has been notified.', 'id' => $id];
}

/**
 * Requester actions: remind (re-notify whoever has it), cancel, delete (draft only).
 * @return array{ok:bool,message:string,id:int}
 */
function rqn_requester_action(mysqli $conn, int $uid, int $id, string $action): array
{
    $r = rqn_find($conn, $id);
    if (!$r || (int)$r['requester_id'] !== $uid) {
        return ['ok' => false, 'message' => 'Petty cash request not found.', 'id' => 0];
    }
    $ref = rqn_ref($r);

    if ($action === 'remind') {
        $target = match ($r['status']) {
            'Pending Review' => (int)$r['reviewer_id'],
            'Pending Approval' => (int)$r['approver_id'],
            default => 0,
        };
        if ($target <= 0) {
            return ['ok' => false, 'message' => 'Nobody is waiting to act on this petty cash request.', 'id' => $id];
        }
        $verb = $r['status'] === 'Pending Review' ? 'review' : 'approval';
        rqn_notify($conn, $target, 'Reminder: petty cash request ' . $ref . ' awaits your ' . $verb,
            ($r['requester_name'] ?? 'A colleague') . ' is waiting for your ' . $verb . ' of petty cash request ' . $ref . ' ('
            . rqn_money((float)$r['total_amount'], (string)$r['currency']) . ').', 'warning', $id);
        rqn_log($conn, $id, $uid, 'reminded');
        return ['ok' => true, 'message' => 'Reminder sent.', 'id' => $id];
    }

    if ($action === 'cancel') {
        if (!in_array($r['status'], ['Pending Review', 'Pending Approval', 'Returned'], true)) {
            return ['ok' => false, 'message' => 'Only a petty cash request that is in progress can be cancelled.', 'id' => $id];
        }
        $stmt = $conn->prepare("UPDATE requisitions SET status = 'Cancelled' WHERE requisition_id = ?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();
        rqn_log($conn, $id, $uid, 'cancelled');
        $target = match ($r['status']) {
            'Pending Review' => (int)$r['reviewer_id'],
            'Pending Approval' => (int)$r['approver_id'],
            default => 0,
        };
        if ($target > 0) {
            rqn_notify($conn, $target, 'Petty cash request cancelled: ' . $ref,
                ($r['requester_name'] ?? 'The requester') . ' cancelled petty cash request ' . $ref . '. No action is needed.', 'info', $id);
        }
        return ['ok' => true, 'message' => 'Petty cash request cancelled.', 'id' => $id];
    }

    if ($action === 'delete') {
        if ($r['status'] !== 'Draft') {
            return ['ok' => false, 'message' => 'Only drafts can be deleted.', 'id' => $id];
        }
        foreach (['requisition_items', 'requisition_events', 'requisitions'] as $table) {
            $stmt = $conn->prepare("DELETE FROM $table WHERE requisition_id = ?");
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
        }
        return ['ok' => true, 'message' => 'Draft deleted.', 'id' => 0];
    }

    return ['ok' => false, 'message' => 'Unknown action.', 'id' => $id];
}

function rqn_excerpt(string $text, int $len = 300): string
{
    $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
    return mb_strlen($text) > $len ? mb_substr($text, 0, $len - 1) . '…' : $text;
}

/*
|--------------------------------------------------------------------------
| Notifications: in-app + email (email failures are logged, never fatal)
|--------------------------------------------------------------------------
*/
function rqn_notify(mysqli $conn, int $userId, string $title, string $message, string $type, int $id, bool $attachPdf = false): void
{
    if ($userId <= 0) {
        return;
    }
    if (function_exists('notify_user')) {
        notify_user($userId, $title, $message, $type, $id, 'requisition');
    }

    $email = pva_user_email($conn, $userId);
    if ($email === '') {
        return;
    }
    if (!function_exists('sendEmail') && is_file(__DIR__ . '/mail-function.php')) {
        require_once __DIR__ . '/mail-function.php';
    }
    if (!function_exists('sendEmail')) {
        return;
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    $link = $host !== '' ? $scheme . '://' . $host . '/requisitions?id=' . $id : '';

    $safe = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $body = '<h3>' . $safe($title) . '</h3><p>' . nl2br($safe($message)) . '</p>'
        . ($link !== '' ? '<p><a href="' . $safe($link) . '" class="btn">Open petty cash request</a></p>' : '');
    if (function_exists('email_wrapper')) {
        $body = email_wrapper($body);
    }

    $attachment = null;
    $dir = null;
    if ($attachPdf) {
        $built = rqn_pdf($conn, $id);
        if ($built['pdf'] !== null) {
            $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'rqn-' . bin2hex(random_bytes(6));
            if (@mkdir($dir, 0700) && file_put_contents($dir . DIRECTORY_SEPARATOR . $built['file'], $built['pdf']) !== false) {
                $attachment = $dir . DIRECTORY_SEPARATOR . $built['file'];
            }
        }
    }

    try {
        $result = sendEmail($email, $title, $body, $message . ($link !== '' ? "\n\n" . $link : ''), [], [], $attachment ? [$attachment] : []);
        if ($result !== true) {
            error_log('[requisitions] email to user ' . $userId . ' failed: ' . (is_string($result) ? $result : 'unknown'));
        }
    } catch (Throwable $e) {
        error_log('[requisitions] email to user ' . $userId . ' failed: ' . $e->getMessage());
    } finally {
        if ($attachment) {
            @unlink($attachment);
        }
        if ($dir) {
            @rmdir($dir);
        }
    }
}

/*
|--------------------------------------------------------------------------
| Branded PDF (layout of the paper Petty cash request form)
|--------------------------------------------------------------------------
*/
function rqn_pdf_html(mysqli $conn, array $r, array $items): string
{
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $logoFile = dirname(__DIR__, 2) . '/public/images/requisition-logo.jpg';
    $logo = is_file($logoFile) ? 'data:image/jpeg;base64,' . base64_encode((string)file_get_contents($logoFile)) : '';
    $currency = (string)$r['currency'];
    $money = static fn($v): string => rqn_money((float)$v, $currency, false);
    $qty = static fn($v): string => rtrim(rtrim(number_format((float)$v, 2), '0'), '.');
    $date = static fn($v): string => $v ? date('d/m/Y', (int)strtotime((string)$v)) : '';

    $codes = rqn_items_have_codes($items);   // older requests only
    $rows = '';
    foreach ($items as $it) {
        $rows .= '<tr>' . ($codes ? '<td>' . $e($it['donor_code']) . '</td><td>' . $e($it['cost_centre']) . '</td><td>' . $e($it['gl_code']) . '</td>' : '')
            . '<td>' . $e($it['description']) . '</td><td class="num">' . $e($qty($it['qty']))
            . '</td><td class="num">' . $e($money($it['unit_cost'])) . '</td><td class="num">' . $e($money($it['total'])) . '</td></tr>';
    }
    for ($i = count($items); $i < 8; $i++) {
        $rows .= '<tr class="blank">' . str_repeat('<td></td>', $codes ? 7 : 4) . '</tr>';
    }

    $sig = static function (string $label, string $name, ?string $blob, ?string $mime, ?string $when) use ($e, $date): string {
        $uri = $blob ? pva_data_uri($blob, $mime) : '';
        return '<tr><td class="sl">' . $e($label) . '</td>'
            . '<td class="sv">' . $e($name) . '</td>'
            . '<td class="ss">' . ($uri !== '' ? '<img src="' . $e($uri) . '" alt="">' : '') . '</td>'
            . '<td class="sl sd">Date:</td><td class="sv sdv">' . $e($date($when)) . '</td></tr>';
    };

    $approved = $r['status'] === 'Approved';
    $reviewed = !empty($r['reviewed_at']);   // cleared again when a returned form is resubmitted
    $sigRows = $sig('Prepared by:', (string)$r['requester_name'], $r['prepared_signature'] ?? null, $r['prepared_signature_mime'] ?? null, $r['submitted_at'] ?? null)
        . $sig('Reviewed by:', (string)($r['reviewer_name'] ?? ''), $reviewed ? ($r['reviewed_signature'] ?? null) : null, $r['reviewed_signature_mime'] ?? null, $reviewed ? ($r['reviewed_at'] ?? null) : null)
        . $sig('Approved by:', (string)($r['approver_name'] ?? ''), $approved ? ($r['approved_signature'] ?? null) : null, $r['approved_signature_mime'] ?? null, $approved ? ($r['approved_at'] ?? null) : null);

    $box = static fn(bool $on): string => '<span class="box">' . ($on ? 'X' : '&nbsp;') . '</span>';
    $address = implode('<br>', array_map($e, RQN_ORG_ADDRESS));
    $stamp = $approved ? '' : '<div class="stamp">' . $e(strtoupper((string)$r['status'])) . '</div>';

    return '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>
        @page { margin: 16mm 18mm 16mm 18mm; }
        body { font-family: "Times New Roman", Times, serif; font-size: 11.5pt; color: #000; }
        .head { width: 100%; border-collapse: collapse; }
        .head td { vertical-align: top; }
        .logo img { width: 48mm; }
        .addr { text-align: right; font-size: 10.5pt; line-height: 1.35; }
        h1 { text-align: center; font-size: 15pt; font-weight: bold; text-decoration: underline; margin: 7mm 0 1mm; letter-spacing: .5pt; }
        .ref { text-align: right; font-size: 9.5pt; margin-bottom: 4mm; }
        .line { margin: 2.5mm 0; }
        .fill { border-bottom: 1px dotted #000; padding: 0 2mm; }
        .box { display: inline-block; width: 3.6mm; height: 3.6mm; border: 1px solid #000; text-align: center; font-size: 8pt; line-height: 3.6mm; font-weight: bold; margin: 0 1mm 0 2mm; }
        .desc { border-bottom: 1px dotted #000; min-height: 12mm; padding: 1mm 0 2mm; white-space: pre-wrap; }
        table.items { width: 100%; border-collapse: collapse; margin-top: 5mm; font-size: 10.5pt; }
        table.items th, table.items td { border: 1px solid #000; padding: 1.5mm 1.8mm; vertical-align: top; }
        table.items th { font-weight: bold; text-align: center; }
        table.items tr.blank td { height: 6mm; }
        table.items .num { text-align: right; white-space: nowrap; }
        table.items tfoot td { font-weight: bold; }
        table.sigs { width: 100%; border-collapse: collapse; margin-top: 9mm; }
        table.sigs td { padding: 3.5mm 1mm 0; vertical-align: bottom; }
        table.sigs .sl { width: 24mm; font-weight: bold; white-space: nowrap; }
        table.sigs .sv { border-bottom: 1px dotted #000; }
        table.sigs .ss { width: 42mm; height: 14mm; border-bottom: 1px dotted #000; text-align: center; }
        table.sigs .ss img { max-width: 40mm; max-height: 13mm; }
        table.sigs .sd { width: 11mm; padding-left: 4mm; }
        table.sigs .sdv { width: 26mm; }
        .comments { font-size: 9.5pt; margin-top: 4mm; }
        .stamp { position: fixed; top: 40%; left: 12%; right: 12%; text-align: center; font-size: 54pt; color: #c0392b; opacity: .12; transform: rotate(-24deg); font-weight: bold; }
        .foot { position: fixed; bottom: -8mm; left: 0; right: 0; font-size: 8pt; color: #555; text-align: center; }
    </style></head><body>'
        . $stamp
        . '<table class="head"><tr><td class="logo">' . ($logo !== '' ? '<img src="' . $logo . '" alt="HiveColab">' : '') . '</td>'
        . '<td class="addr">' . $address . '</td></tr></table>'
        . '<h1>PETTY CASH REQUEST FORM</h1>'
        . '<div class="ref">No. ' . $e(rqn_ref($r)) . '</div>'
        . '<div class="line"><b>PROJECT/PROGRAM CODE:</b> <span class="fill">' . $e($r['project_code'] !== '' ? $r['project_code'] : ' ') . '</span></div>'
        . '<div class="line"><b>Date:</b> <span class="fill">' . $e($date($r['req_date'])) . '</span>'
        . ' &nbsp;&nbsp; <b>Cash</b>' . $box($r['payment_mode'] === 'Cash') . ' or <b>Cheque</b>' . $box($r['payment_mode'] === 'Cheque')
        . ' &nbsp;&nbsp; <b>Cheque No.</b> <span class="fill">' . ($r['cheque_no'] !== '' ? $e($r['cheque_no']) : '&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;') . '</span></div>'
        . '<div class="line"><b>Description of Transaction (Include Payee):</b></div>'
        . '<div class="desc">' . $e($r['description']) . '</div>'
        . '<table class="items"><thead><tr>' . ($codes ? '<th style="width:13%">Donor Code(s)</th><th style="width:13%">Cost Centre(s)</th><th style="width:11%">G.L Code(s)</th>' : '')
        . '<th>Description</th><th style="width:7%">Qty</th><th style="width:13%">Unit Cost</th><th style="width:15%">Total Amount</th></tr></thead>'
        . '<tbody>' . $rows . '</tbody>'
        . '<tfoot><tr><td colspan="' . ($codes ? 6 : 3) . '" class="num">TOTAL (' . $e($currency) . ')</td><td class="num">' . $e($money($r['total_amount'])) . '</td></tr></tfoot></table>'
        . '<table class="sigs">' . $sigRows . '</table>'
        . (trim((string)($r['review_comments'] ?? '')) !== '' && $reviewed ? '<div class="comments"><b>Reviewer comments:</b> ' . $e($r['review_comments']) . '</div>' : '')
        . (trim((string)($r['approval_comments'] ?? '')) !== '' && $approved ? '<div class="comments"><b>Approver comments:</b> ' . $e($r['approval_comments']) . '</div>' : '')
        . '<div class="foot">' . $e(rqn_ref($r)) . ' &middot; generated ' . $e(date('d M Y, H:i')) . ' from the IMS</div>'
        . '</body></html>';
}

/** @return array{pdf:?string,file:string,error:string} */
function rqn_pdf(mysqli $conn, int $id): array
{
    $r = rqn_find($conn, $id);
    if (!$r) {
        return ['pdf' => null, 'file' => '', 'error' => 'Petty cash request not found.'];
    }
    $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        return ['pdf' => null, 'file' => '', 'error' => 'PDF export is unavailable: the PDF library is not installed.'];
    }
    require_once $autoload;
    try {
        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'Times-Roman');
        $pdf = new \Dompdf\Dompdf($options);
        $pdf->setPaper('A4', 'portrait');
        $pdf->loadHtml(rqn_pdf_html($conn, $r, rqn_items($conn, $id)), 'UTF-8');
        $pdf->render();
        $file = 'petty-cash-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', rqn_ref($r)) . '.pdf';
        return ['pdf' => (string)$pdf->output(), 'file' => $file, 'error' => ''];
    } catch (Throwable $e) {
        error_log('[requisitions] pdf: ' . $e->getMessage());
        return ['pdf' => null, 'file' => '', 'error' => 'The PDF could not be generated.'];
    }
}
