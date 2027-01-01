<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Concept notes: workflow
|--------------------------------------------------------------------------
| Page: legacy/activity-event-requests.php. PDF: includes/activity-request-pdf.php.
|
| Flow 3 (from 2027-01-01): flow 2, but the Verifier is the Accountant, the
| Approver the Head of Finance and the Authoriser the Executive Director, as set
| in finance-approvals. Nobody, an Administrator included, can sign for them.
|
| Flow 2 (from 2026-12-11; activity_event_requests.flow = 2): the preparer
| chooses four staff members, who sign in turn:
|
|   Review (Reviewer) -> Verification (Verifier) -> Approval (Approver)
|     -> Authorisation (Authoriser) -> Approved
|
|   stored status:  'Supervisor Review' -> 'Verification' -> 'Director Approval'
|                   -> 'Finance Review' -> 'Approved'
|   The budget line is checked when the Approver signs; from then on the
|   request counts as committed spend (see aer_committed_sql()).
|
| Flow 1 (requests sent before then and not resubmitted since) keeps the old
| order:  Review -> Authorisation -> Approval -> Approved
|
| Stored statuses keep their original names, because finance reports and the
| budget checks read them:  'Supervisor Review' = Review, 'Finance Review' =
| Authorisation, 'Director Approval' = Approval; review rows keep the stage
| keys Supervisor / Finance / Director.
| The activity budget line is checked when the Authoriser signs, as Finance
| did before. Requests created before the chosen-people change have no
| reviewer/authoriser/approver: those still go to the old role groups.
| On final approval Procurement Officers are emailed the concept note PDF.
*/

require_once __DIR__ . '/voucher-approval.php';   // pva_*: staff list, profile signatures, emails
require_once __DIR__ . '/currency.php';
require_once __DIR__ . '/budget-lines.php';       // bva_*: budget line figures
require_once __DIR__ . '/finance-approvals.php';  // fap_*: who is Accountant, Head of Finance and Executive Director

/** Flow 1 (legacy) stages. Use aer_stages($r) / aer_stage($r), never this directly. */
const AER_STAGES = [
    'Supervisor Review' => ['key' => 'Supervisor', 'label' => 'Review', 'role' => 'Reviewer', 'col' => 'reviewer_id', 'next' => 'Finance Review', 'verb' => 'Review', 'done' => 'Reviewed'],
    'Finance Review' => ['key' => 'Finance', 'label' => 'Authorisation', 'role' => 'Authoriser', 'col' => 'authoriser_id', 'next' => 'Director Approval', 'verb' => 'Authorise', 'done' => 'Authorised'],
    'Director Approval' => ['key' => 'Director', 'label' => 'Approval', 'role' => 'Approver', 'col' => 'approver_id', 'next' => 'Approved', 'verb' => 'Approve', 'done' => 'Approved'],
];
/** Flow 2: Reviewer -> Verifier -> Approver -> Authoriser. */
const AER_STAGES_V2 = [
    'Supervisor Review' => ['key' => 'Supervisor', 'label' => 'Review', 'role' => 'Reviewer', 'col' => 'reviewer_id', 'next' => 'Verification', 'verb' => 'Review', 'done' => 'Reviewed'],
    'Verification' => ['key' => 'Verifier', 'label' => 'Verification', 'role' => 'Verifier', 'col' => 'verifier_id', 'next' => 'Director Approval', 'verb' => 'Verify', 'done' => 'Verified'],
    'Director Approval' => ['key' => 'Director', 'label' => 'Approval', 'role' => 'Approver', 'col' => 'approver_id', 'next' => 'Finance Review', 'verb' => 'Approve', 'done' => 'Approved'],
    'Finance Review' => ['key' => 'Finance', 'label' => 'Authorisation', 'role' => 'Authoriser', 'col' => 'authoriser_id', 'next' => 'Approved', 'verb' => 'Authorise', 'done' => 'Authorised'],
];
/**
 * Flow 3 (from 2027-01-01) has the same steps, but the last three belong to a job:
 * Verifier = Accountant, Approver = Head of Finance, Authoriser = Executive Director.
 * status => the matching stage in finance-approvals.php.
 */
const AER_FINANCE_STAGES = ['Verification' => 'Accountant', 'Director Approval' => 'Head', 'Finance Review' => 'Executive'];
/** Every status that is waiting for someone's signature, in either flow. */
const AER_OPEN_STATUSES = ['Supervisor Review', 'Verification', 'Finance Review', 'Director Approval'];
/** Requests without chosen people (created before 2026-12-02) go to these roles. */
const AER_LEGACY_GROUPS = [
    'Supervisor Review' => ['Operations/Admin', 'Chief of Operations'],
    'Finance Review' => ['Finance', 'Accountant'],
    'Director Approval' => ['Executive Director', 'Director', 'CEO'],
];
const AER_SEE_ALL_ROLES = ['Administrator', 'Finance', 'Accountant', 'Operations/Admin', 'Chief of Operations',
    'Procurement Officer', 'Executive Director', 'Director', 'CEO'];
const AER_STATUS_BADGES = [
    'Supervisor Review' => 'badge-warning', 'Procurement Review' => 'badge-warning', 'Verification' => 'badge-info', 'Finance Review' => 'badge-info',
    'Director Approval' => 'badge-info', 'Approved' => 'badge-success', 'Returned' => 'badge-warning', 'Rejected' => 'badge-danger',
];
const AER_EVENT_TYPES = ['Activity', 'Event', 'Training', 'Workshop'];
const AER_CURRENCIES = ['UGX' => 'Ugandan Shilling', 'USD' => 'US Dollar', 'EUR' => 'Euro', 'GBP' => 'British Pound', 'KES' => 'Kenyan Shilling',
    'TZS' => 'Tanzanian Shilling', 'RWF' => 'Rwandan Franc', 'ETB' => 'Ethiopian Birr', 'CAD' => 'Canadian Dollar', 'AUD' => 'Australian Dollar'];

/*
|--------------------------------------------------------------------------
| Schema
|--------------------------------------------------------------------------
*/
/** Adds the chosen-people columns; false when the base tables / signature migration are missing. */
function aer_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        if (!$conn->query('SELECT deliverable_id, requester_signature, requester_signature_mime FROM activity_event_requests LIMIT 0')
            || !$conn->query('SELECT signature_data, signature_mime FROM activity_event_request_reviews LIMIT 0')) {
            return $ready = false;
        }
        $existing = [];
        foreach ($conn->query('SHOW COLUMNS FROM activity_event_requests')->fetch_all(MYSQLI_ASSOC) as $col) {
            $existing[strtolower((string)$col['Field'])] = true;
        }
        foreach (['reviewer_id', 'authoriser_id', 'approver_id', 'verifier_id'] as $col) {
            if (!isset($existing[$col]) && !$conn->query("ALTER TABLE activity_event_requests ADD COLUMN `$col` INT NOT NULL DEFAULT 0")) {
                error_log('[activity-requests] could not add ' . $col . ': ' . $conn->error);
                return $ready = false;
            }
        }
        if (!isset($existing['flow']) && !$conn->query('ALTER TABLE activity_event_requests ADD COLUMN `flow` TINYINT NOT NULL DEFAULT 1')) {
            error_log('[activity-requests] could not add flow: ' . $conn->error);
            return $ready = false;
        }
        $conn->query('CREATE TABLE IF NOT EXISTS activity_event_request_reminders (
            reminder_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, request_id BIGINT UNSIGNED NOT NULL, stage VARCHAR(40) NOT NULL,
            sent_by INT NOT NULL, sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (reminder_id),
            KEY idx_aer_reminder_cooldown (request_id, stage, sent_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        // The Verifier's step (flow 2 and 3) is not in the lists of the first migration. Nothing is removed from them.
        foreach ([['activity_event_requests', 'status', 'Verification', " DEFAULT 'Supervisor Review'"], ['activity_event_request_reviews', 'stage', 'Verifier', '']] as [$table, $col, $value, $default]) {
            $type = (string)($conn->query("SHOW COLUMNS FROM $table LIKE '$col'")->fetch_assoc()['Type'] ?? '');
            if (str_starts_with($type, 'enum(') && !str_contains($type, "'$value'") && !$conn->query("ALTER TABLE $table MODIFY COLUMN $col " . substr($type, 0, -1) . ",'$value') NOT NULL$default")) {
                error_log("[activity-requests] could not add $value to $table.$col: " . $conn->error);
                return $ready = false;
            }
        }
        // Procurement no longer reviews (2026-11-21): anything still waiting there goes to Authorisation.
        $conn->query("UPDATE activity_event_requests SET status = 'Finance Review' WHERE status = 'Procurement Review'");
        return $ready = true;
    } catch (Throwable $e) {
        error_log('[activity-requests] schema: ' . $e->getMessage());
        return $ready = false;
    }
}

/*
|--------------------------------------------------------------------------
| Access
|--------------------------------------------------------------------------
*/
function aer_roles(): array
{
    return array_values(array_unique(array_filter([(string)($_SESSION['role'] ?? ''), (string)($_SESSION['role_name'] ?? '')])));
}

function aer_has_role(array $roles): bool
{
    return (bool)array_intersect(aer_roles(), $roles);
}

function aer_can_see_all(): bool
{
    return aer_has_role(AER_SEE_ALL_ROLES);
}

/** Sign any stage on someone else's behalf (Administrators by default). */
function aer_can_act_any(): bool
{
    return function_exists('ims_allowed')
        && ims_allowed('activity_requests.act_any', ['Administrator'], 'Sign concept notes assigned to someone else');
}

/** The stage map for a request's flow. */
function aer_stages(array $r): array
{
    return (int)($r['flow'] ?? 1) >= 2 ? AER_STAGES_V2 : AER_STAGES;
}

/** The stage a request is waiting at, or null when it is not waiting for a signature. */
function aer_stage(array $r): ?array
{
    return aer_stages($r)[(string)($r['status'] ?? '')] ?? null;
}

/**
 * SQL condition (table alias $a): the request counts as committed spend on its
 * budget line. Flow 1: from Director Approval (after Finance authorised it).
 * Flow 2: from Finance Review (after the Approver passed the budget check).
 */
function aer_committed_sql(string $a = 'r'): string
{
    return "($a.status = 'Approved' OR ($a.status = 'Director Approval' AND $a.flow < 2) OR ($a.status = 'Finance Review' AND $a.flow >= 2))";
}

/** The stage this user may sign now, or null. */
function aer_my_stage(array $r, int $uid): ?array
{
    $stage = aer_stage($r);
    if (!$stage || $uid <= 0 || (int)$r['created_by'] === $uid && (int)($r[$stage['col']] ?? 0) !== $uid) {
        return null;
    }
    $assigned = (int)($r[$stage['col']] ?? 0);
    if ((int)($r['flow'] ?? 1) >= 3 && isset(AER_FINANCE_STAGES[$r['status']])) {
        // Nobody signs on behalf of Finance or the Executive Director, administrators included. Someone else
        // with the same job may stand in, unless they have another part in this request.
        $conn = db_connect();
        $others = [(int)$r['reviewer_id'], (int)$r['verifier_id'], (int)$r['approver_id'], (int)$r['authoriser_id']];
        return isset(fap_stage_people($conn, AER_FINANCE_STAGES[$r['status']], (int)$r['created_by'])[$uid])
            && ($assigned === $uid || (!in_array($uid, $others, true) && !aer_signed_by($conn, (int)$r['request_id'], $uid))) ? $stage : null;
    }
    if ($assigned > 0 ? $assigned === $uid : aer_has_role(AER_LEGACY_GROUPS[(string)$r['status']] ?? [])) {
        return $stage;
    }
    return aer_can_act_any() ? $stage : null;
}

function aer_can_view(array $r, int $uid): bool
{
    return $uid > 0 && (
        (int)$r['created_by'] === $uid
        || in_array($uid, [(int)($r['reviewer_id'] ?? 0), (int)($r['verifier_id'] ?? 0), (int)($r['authoriser_id'] ?? 0), (int)($r['approver_id'] ?? 0)], true)
        || aer_can_see_all()
        || fap_is_member(db_connect(), $uid)
    );
}

/*
|--------------------------------------------------------------------------
| Reading
|--------------------------------------------------------------------------
*/
const AER_SELECT = "SELECT r.*, u.full_name AS requester, m.milestone_name,
        CASE WHEN r.entity_type = 'Project' THEN p.project_name ELSE pr.program_name END AS entity_name,
        rv.full_name AS reviewer_name, vf.full_name AS verifier_name, au.full_name AS authoriser_name, ap.full_name AS approver_name,
        (SELECT v.stage FROM activity_event_request_reviews v WHERE v.request_id = r.request_id ORDER BY v.review_id DESC LIMIT 1) AS last_stage,
        (SELECT v.reviewed_at FROM activity_event_request_reviews v WHERE v.request_id = r.request_id ORDER BY v.review_id DESC LIMIT 1) AS last_review_at
    FROM activity_event_requests r
    LEFT JOIN users u ON u.user_id = r.created_by
    LEFT JOIN users rv ON rv.user_id = r.reviewer_id
    LEFT JOIN users vf ON vf.user_id = r.verifier_id
    LEFT JOIN users au ON au.user_id = r.authoriser_id
    LEFT JOIN users ap ON ap.user_id = r.approver_id
    LEFT JOIN milestones m ON m.milestone_id = r.milestone_id
    LEFT JOIN projects p ON r.entity_type = 'Project' AND p.project_id = r.entity_id
    LEFT JOIN programs pr ON r.entity_type = 'Program' AND pr.id = r.entity_id";

function aer_find(mysqli $conn, int $id): ?array
{
    $stmt = $conn->prepare(AER_SELECT . ' WHERE r.request_id = ? LIMIT 1');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function aer_reviews(mysqli $conn, int $id): array
{
    $stmt = $conn->prepare('SELECT v.*, u.full_name AS reviewer FROM activity_event_request_reviews v
        LEFT JOIN users u ON u.user_id = v.reviewed_by WHERE v.request_id = ? ORDER BY v.reviewed_at, v.review_id');
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** SQL condition: requests waiting for this user's signature (assigned, or legacy role group). */
function aer_waiting_sql(int $uid): string
{
    $parts = [];
    foreach (AER_STAGES as $status => $stage) {
        $legacy = aer_has_role(AER_LEGACY_GROUPS[$status]) ? " OR (r.{$stage['col']} = 0 AND r.created_by <> $uid)" : '';
        $parts[] = "(r.flow < 2 AND r.status = '$status' AND (r.{$stage['col']} = $uid$legacy))";
    }
    foreach (AER_STAGES_V2 as $status => $stage) {
        $parts[] = "(r.flow >= 2 AND r.status = '$status' AND r.{$stage['col']} = $uid)";
    }
    return '(' . implode(' OR ', $parts) . ')';
}

/**
 * Lists. $view: action | mine | involved | all.
 * @return list<array<string,mixed>>
 */
function aer_list(mysqli $conn, int $uid, string $view, string $q = '', string $status = ''): array
{
    $where = [];
    $types = '';
    $params = [];
    switch ($view) {
        case 'action':
            $where[] = aer_waiting_sql($uid);
            break;
        case 'involved':
            $where[] = '(r.reviewer_id = ? OR r.verifier_id = ? OR r.authoriser_id = ? OR r.approver_id = ? OR EXISTS (SELECT 1 FROM activity_event_request_reviews v WHERE v.request_id = r.request_id AND v.reviewed_by = ?))';
            $types .= 'iiiii';
            array_push($params, $uid, $uid, $uid, $uid, $uid);
            break;
        case 'all':
            break;
        default:
            $where[] = 'r.created_by = ?';
            $types .= 'i';
            $params[] = $uid;
    }
    if ($status === 'open') {
        $where[] = "r.status IN ('Supervisor Review', 'Verification', 'Finance Review', 'Director Approval')";
    } elseif ($status !== '' && isset(AER_STATUS_BADGES[$status])) {
        $where[] = 'r.status = ?';
        $types .= 's';
        $params[] = $status;
    }
    if ($q !== '') {
        $where[] = '(r.reference_code LIKE ? OR r.title LIKE ? OR r.activity_name LIKE ? OR u.full_name LIKE ? OR p.project_name LIKE ? OR pr.program_name LIKE ?)';
        $like = '%' . $q . '%';
        $types .= 'ssssss';
        array_push($params, $like, $like, $like, $like, $like, $like);
    }
    $sql = AER_SELECT . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY r.updated_at DESC, r.request_id DESC LIMIT 300';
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

/** @return array<string,int> */
function aer_stats(mysqli $conn, int $uid, bool $all): array
{
    $out = ['waiting' => 0, 'mine_open' => 0, 'mine_returned' => 0, 'approved' => 0, 'all_open' => 0];
    try {
        $waiting = aer_waiting_sql($uid);
        $sql = "SELECT
                COALESCE(SUM($waiting), 0) AS waiting,
                COALESCE(SUM(r.created_by = $uid AND r.status IN ('Supervisor Review','Verification','Finance Review','Director Approval')), 0) AS mine_open,
                COALESCE(SUM(r.created_by = $uid AND r.status = 'Returned'), 0) AS mine_returned,
                COALESCE(SUM(r.status = 'Approved' AND (" . ($all ? '1' : "r.created_by = $uid") . ")), 0) AS approved,
                COALESCE(SUM(r.status IN ('Supervisor Review','Verification','Finance Review','Director Approval')), 0) AS all_open
            FROM activity_event_requests r";
        $row = $conn->query($sql)->fetch_assoc() ?: [];
        foreach ($out as $k => $v) {
            $out[$k] = (int)($row[$k] ?? 0);
        }
    } catch (Throwable $e) {
        error_log('[activity-requests] stats: ' . $e->getMessage());
    }
    return $out;
}

function aer_waiting_count(mysqli $conn, int $uid): int
{
    if (!aer_ensure_schema($conn)) {   // flow / verifier_id columns are read below
        return 0;
    }
    try {
        $row = $conn->query('SELECT COUNT(*) FROM activity_event_requests r WHERE ' . aer_waiting_sql($uid))->fetch_row();
        return (int)($row[0] ?? 0);
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Progress for the tracker: Prepared, then one step per stage of the request's
 * flow (flow 2: Reviewed -> Verified -> Approved -> Authorised).
 * @return array{steps:list<array{label:string,state:string,who:string,key:string}>,holder:string,since:?string,note:string}
 */
function aer_track(array $r): array
{
    $status = (string)$r['status'];
    $stages = aer_stages($r);
    $labels = ['Prepared'];
    $who = [(string)($r['requester'] ?? '')];
    $keys = [''];
    $order = [];
    $stopKeys = ['Procurement' => 2];
    $n = 1;
    foreach ($stages as $st => $stage) {
        $labels[] = $stage['done'];
        $who[] = (string)($r[strtolower($stage['role']) . '_name'] ?? '');
        $keys[] = $stage['key'];
        $order[$st] = $n;
        $stopKeys[$stage['key']] = $n;
        $n++;
    }
    $order['Approved'] = $n;

    $current = $order[$status] ?? null;
    $stopAt = $status === 'Rejected' ? ($stopKeys[(string)($r['last_stage'] ?? '')] ?? 1) : null;
    $steps = [];
    foreach ($labels as $i => $label) {
        if ($status === 'Returned') {
            $state = $i === 0 ? 'now' : 'todo';
        } elseif ($stopAt !== null) {
            $state = $i < $stopAt ? 'done' : ($i === $stopAt ? 'bad' : 'todo');
        } else {
            $state = $i < $current ? 'done' : ($i === $current ? ($status === 'Approved' ? 'done' : 'now') : 'todo');
        }
        $steps[] = ['label' => $label, 'state' => $state, 'who' => $who[$i], 'key' => $keys[$i]];
    }

    $since = $r['last_review_at'] ?? null ?: ($r['created_at'] ?? null);
    $stage = $stages[$status] ?? null;
    if ($stage) {
        $holder = (string)($r[strtolower($stage['role']) . '_name'] ?? '');
        $note = 'Waiting for ' . strtolower($stage['label']);
        if ($holder === '') {
            $holder = implode(' / ', AER_LEGACY_GROUPS[$status] ?? []);
        }
    } else {
        $holder = $status === 'Returned' ? (string)($r['requester'] ?? '') : '';
        $note = $status === 'Returned' ? 'Returned for changes' : $status;
    }
    return ['steps' => $steps, 'holder' => $holder, 'since' => $since, 'note' => $note];
}

function aer_age(?string $since): string
{
    if (!$since || ($t = strtotime($since)) === false) {
        return '';
    }
    $s = max(0, time() - $t);
    return match (true) {
        $s < 120 => 'just now',
        $s < 3600 => intdiv($s, 60) . ' min',
        $s < 86400 => intdiv($s, 3600) . ' h',
        default => intdiv($s, 86400) . ' day' . (intdiv($s, 86400) === 1 ? '' : 's'),
    };
}

/*
|--------------------------------------------------------------------------
| Concept note text (stored as one text column with numbered sections)
|--------------------------------------------------------------------------
*/
/** Reads the posted budget rows. Returns [items, total, error message]. */
function aer_read_budget_items(array $post): array
{
    $items = [];
    $total = 0.0;
    $names = $post['budget_item'] ?? [];
    $quantities = $post['budget_quantity'] ?? [];
    $unitCosts = $post['budget_unit_cost'] ?? [];
    if (!is_array($names) || !is_array($quantities) || !is_array($unitCosts) || count($names) > 100) {
        return [[], 0.0, 'Enter a valid budget breakdown with no more than 100 items.'];
    }
    foreach ($names as $index => $rawName) {
        $name = trim((string)$rawName);
        $qty = filter_var(str_replace(',', '', (string)($quantities[$index] ?? '')), FILTER_VALIDATE_FLOAT);
        $unit = filter_var(str_replace(',', '', (string)($unitCosts[$index] ?? '')), FILTER_VALIDATE_FLOAT);
        if ($name === '' && ($qty === false || $unit === false || $qty <= 0 || $unit <= 0)) {
            continue;   // blank row
        }
        if ($name === '' || $qty === false || $qty <= 0 || $unit === false || $unit < 0) {
            return [[], 0.0, 'Complete each budget item with a description, quantity and valid unit cost.'];
        }
        $line = round((float)$qty * (float)$unit, 2);
        $total += $line;
        $items[] = ['name' => mb_substr($name, 0, 255), 'quantity' => (float)$qty, 'unit_cost' => (float)$unit, 'total' => $line];
    }
    return $items ? [$items, round($total, 2), ''] : [[], 0.0, 'Add at least one budget item.'];
}

function aer_compose_concept(string $background, string $goal, string $objectives, string $outcomes, array $items): string
{
    return trim($background . "\n\n2. Goal and Objectives\nGoal: " . $goal . "\nObjectives: " . $objectives
        . "\n\n4. Expected Outcomes\n" . $outcomes . "\n\n5. Budget Lines\n"
        . implode("\n", array_map(static fn($i) => $i['name'] . ' — ' . $i['quantity'] . ' × ' . number_format($i['unit_cost'], 2) . ' = ' . number_format($i['total'], 2), $items)));
}

/** Splits a stored concept note into its sections; older free text goes into the background. */
function aer_parse_concept(string $concept): array
{
    $parts = ['background' => $concept, 'goal' => '', 'objectives' => '', 'outcomes' => '', 'items' => []];
    if (!preg_match('/^(.*?)\n\n2\. Goal and Objectives\nGoal: (.*?)\nObjectives: (.*?)\n\n4\. Expected Outcomes\n(.*?)\n\n5\. Budget Lines\n?(.*)$/su', $concept, $m)) {
        return $parts;
    }
    $parts = ['background' => trim($m[1]), 'goal' => trim($m[2]), 'objectives' => trim($m[3]), 'outcomes' => trim($m[4]), 'items' => []];
    foreach (preg_split('/\R/u', trim($m[5])) ?: [] as $line) {
        if (preg_match('/^(.+) — ([\d.]+) × ([\d,]+(?:\.\d+)?) = [\d,]+(?:\.\d+)?$/u', trim($line), $item)) {
            $parts['items'][] = ['name' => $item[1], 'quantity' => (float)$item[2], 'unit_cost' => (float)str_replace(',', '', $item[3])];
        }
    }
    return $parts;
}

/*
|--------------------------------------------------------------------------
| Writing
|--------------------------------------------------------------------------
*/
/** @return array{data:string,mime:string} @throws InvalidArgumentException */
function aer_signature_input(mysqli $conn, int $uid): array
{
    $signature = pva_read_signature_input('signature_data', 'signature_file') ?? pva_profile_signature($conn, $uid);
    if ($signature === null) {
        throw new InvalidArgumentException('Please sign: draw your signature or upload an image (or save one on your profile).');
    }
    return $signature;
}

/**
 * Reads and checks the chosen Reviewer / Verifier / Approver / Authoriser.
 * @return array{0:array{reviewer_id:int,verifier_id:int,approver_id:int,authoriser_id:int},1:string}
 */
function aer_read_people(mysqli $conn, int $uid, array $post): array
{
    $people = ['reviewer_id' => (int)($post['reviewer_id'] ?? 0), 'verifier_id' => (int)($post['verifier_id'] ?? 0),
        'approver_id' => (int)($post['approver_id'] ?? 0), 'authoriser_id' => (int)($post['authoriser_id'] ?? 0)];
    if (in_array(0, $people, true)) {
        return [$people, 'Choose a reviewer, a verifier, an approver and an authoriser.'];
    }
    if (count(array_unique($people)) !== 4) {
        return [$people, 'The reviewer, verifier, approver and authoriser must be four different people.'];
    }
    foreach (['verifier_id' => ['Accountant', 'The verifier must be an Accountant.'], 'approver_id' => ['Head', 'The approver must be the Head of Finance.'], 'authoriser_id' => ['Executive', 'The authoriser must be the Executive Director.']] as $col => [$stage, $error]) {
        if (!isset(fap_stage_people($conn, $stage, $uid)[$people[$col]])) {
            return [$people, $error];
        }
    }
    $allowed = array_column(pva_approvers($conn, $uid), 'user_id');
    foreach ($people as $id) {
        if (!in_array($id, $allowed, true)) {
            return [$people, 'Choose the reviewer, verifier, approver and authoriser from the staff list.'];
        }
    }
    return [$people, ''];
}

/** Shared field checks for submit and resubmit. Returns [fields, error]. */
function aer_read_fields(array $post): array
{
    $f = [
        'title' => mb_substr(trim((string)($post['title'] ?? '')), 0, 255),
        'event_type' => in_array($post['event_type'] ?? '', AER_EVENT_TYPES, true) ? (string)$post['event_type'] : 'Activity',
        'start_date' => (string)($post['start_date'] ?? ''),
        'end_date' => (string)($post['end_date'] ?? ''),
        'location' => mb_substr(trim((string)($post['location'] ?? '')), 0, 255),
        'participants' => filter_var($post['participants'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]),
        'currency' => strtoupper(trim((string)($post['currency'] ?? 'UGX'))),
        'background' => trim((string)($post['concept'] ?? '')),
        'goal' => trim((string)($post['goal'] ?? '')),
        'objectives' => trim((string)($post['objectives'] ?? '')),
        'outcomes' => trim((string)($post['expected_outcomes'] ?? '')),
    ];
    [$f['items'], $f['amount'], $budgetError] = aer_read_budget_items($post);
    if ($f['title'] === '') {
        return [$f, 'Give the request a title.'];
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['start_date']) || ($f['end_date'] !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['end_date']) || $f['end_date'] < $f['start_date']))) {
        return [$f, 'Check the start and end dates.'];
    }
    if ($f['participants'] === false) {
        return [$f, 'Enter a valid number of participants.'];
    }
    if (!isset(AER_CURRENCIES[$f['currency']])) {
        return [$f, 'Choose a currency.'];
    }
    if ($budgetError !== '') {
        return [$f, $budgetError];
    }
    if ($f['background'] === '' || $f['goal'] === '' || $f['objectives'] === '' || $f['outcomes'] === '') {
        return [$f, 'Complete the concept: background, goal, objectives and expected outcomes.'];
    }
    $f['concept'] = aer_compose_concept($f['background'], $f['goal'], $f['objectives'], $f['outcomes'], $f['items']);
    return [$f, ''];
}

/** @return array{ok:bool,message:string,id:int} */
function aer_submit(mysqli $conn, int $uid, array $post): array
{
    [$f, $error] = aer_read_fields($post);
    if ($error !== '') {
        return ['ok' => false, 'message' => $error, 'id' => 0];
    }
    [$people, $error] = aer_read_people($conn, $uid, $post);
    if ($error !== '') {
        return ['ok' => false, 'message' => $error, 'id' => 0];
    }

    $entity = (string)($post['entity_type'] ?? '');
    $entityId = (int)($post['entity_id'] ?? 0);
    $milestone = (int)($post['milestone_id'] ?? 0);
    $deliverable = (int)($post['deliverable_id'] ?? 0);
    if (!in_array($entity, ['Project', 'Program'], true) || $entityId < 1 || $milestone < 1 || $deliverable < 1) {
        return ['ok' => false, 'message' => 'Choose the project/program, workplan milestone and activity.', 'id' => 0];
    }
    $table = $entity === 'Project' ? 'projects' : 'programs';
    $key = $entity === 'Project' ? 'project_id' : 'id';
    $check = $conn->prepare("SELECT 1 FROM {$table} WHERE {$key} = ?");
    $check->bind_param('i', $entityId);
    $check->execute();
    $exists = (bool)$check->get_result()->fetch_row();
    $check->close();
    $check = $conn->prepare('SELECT 1 FROM milestones WHERE milestone_id = ? AND entity_type = ? AND entity_id = ?');
    $check->bind_param('isi', $milestone, $entity, $entityId);
    $check->execute();
    $milestoneOk = (bool)$check->get_result()->fetch_row();
    $check->close();
    $check = $conn->prepare('SELECT deliverable_title FROM milestone_deliverables WHERE deliverable_id = ? AND milestone_id = ?');
    $check->bind_param('ii', $deliverable, $milestone);
    $check->execute();
    $activity = (string)($check->get_result()->fetch_assoc()['deliverable_title'] ?? '');
    $check->close();
    if (!$exists || !$milestoneOk || $activity === '') {
        return ['ok' => false, 'message' => 'Choose a valid project/program, milestone, and an activity from that milestone.', 'id' => 0];
    }

    try {
        $signature = aer_signature_input($conn, $uid);
    } catch (InvalidArgumentException $e) {
        return ['ok' => false, 'message' => $e->getMessage(), 'id' => 0];
    }

    $ref = 'ACT-' . strtoupper(bin2hex(random_bytes(4)));
    $stmt = $conn->prepare("INSERT INTO activity_event_requests (reference_code, title, concept, event_type, entity_type, entity_id, milestone_id,
            deliverable_id, activity_name, start_date, end_date, location, participants, requested_amount, currency, created_by,
            requester_signature, requester_signature_mime, reviewer_id, authoriser_id, approver_id, verifier_id, flow, status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULLIF(?, ''), NULLIF(?, ''), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 3, 'Supervisor Review')");
    if (!$stmt) {
        error_log('[activity-requests] insert prepare: ' . $conn->error);
        return ['ok' => false, 'message' => 'The request could not be saved. Ask an administrator to check the activity request migrations.', 'id' => 0];
    }
    $blob = null;
    $stmt->bind_param('sssssiiissssidsibsiiii', $ref, $f['title'], $f['concept'], $f['event_type'], $entity, $entityId, $milestone, $deliverable,
        $activity, $f['start_date'], $f['end_date'], $f['location'], $f['participants'], $f['amount'], $f['currency'], $uid, $blob,
        $signature['mime'], $people['reviewer_id'], $people['authoriser_id'], $people['approver_id'], $people['verifier_id']);
    $stmt->send_long_data(16, $signature['data']);
    if (!$stmt->execute()) {
        error_log('[activity-requests] insert: ' . $stmt->error);
        $stmt->close();
        return ['ok' => false, 'message' => 'The request could not be saved. Please try again.', 'id' => 0];
    }
    $id = (int)$conn->insert_id;
    $stmt->close();

    $r = aer_find($conn, $id);
    if ($r) {
        aer_notify_stage($conn, $r, $uid);
    }
    return ['ok' => true, 'message' => 'Request ' . $ref . ' signed and sent to ' . ($r['reviewer_name'] ?? 'the reviewer') . ' for review.', 'id' => $id];
}

/** @return array{ok:bool,message:string,id:int} */
function aer_resubmit(mysqli $conn, int $uid, int $id, array $post): array
{
    $r = aer_find($conn, $id);
    if (!$r || (int)$r['created_by'] !== $uid || $r['status'] !== 'Returned') {
        return ['ok' => false, 'message' => 'Only the requester can resubmit a returned request.', 'id' => $id];
    }
    [$f, $error] = aer_read_fields($post);
    if ($error === '') {
        [$people, $error] = aer_read_people($conn, $uid, $post);
    }
    if ($error !== '') {
        return ['ok' => false, 'message' => $error, 'id' => $id];
    }
    try {
        $signature = aer_signature_input($conn, $uid);
    } catch (InvalidArgumentException $e) {
        return ['ok' => false, 'message' => $e->getMessage(), 'id' => $id];
    }
    $stmt = $conn->prepare("UPDATE activity_event_requests SET title = ?, concept = ?, event_type = ?, start_date = ?, end_date = NULLIF(?, ''),
            location = ?, participants = ?, requested_amount = ?, currency = ?, requester_signature = ?, requester_signature_mime = ?,
            reviewer_id = ?, authoriser_id = ?, approver_id = ?, verifier_id = ?, flow = 3, status = 'Supervisor Review'
        WHERE request_id = ? AND created_by = ? AND status = 'Returned'");
    if (!$stmt) {
        return ['ok' => false, 'message' => 'The request could not be saved. Please try again.', 'id' => $id];
    }
    $blob = null;
    $stmt->bind_param('ssssssidsbsiiiiii', $f['title'], $f['concept'], $f['event_type'], $f['start_date'], $f['end_date'], $f['location'],
        $f['participants'], $f['amount'], $f['currency'], $blob, $signature['mime'], $people['reviewer_id'], $people['authoriser_id'],
        $people['approver_id'], $people['verifier_id'], $id, $uid);
    $stmt->send_long_data(9, $signature['data']);
    $stmt->execute();
    $changed = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$changed) {
        return ['ok' => false, 'message' => 'This request is no longer waiting for your changes. Refresh to see its status.', 'id' => $id];
    }
    $r = aer_find($conn, $id);
    if ($r) {
        aer_notify_stage($conn, $r, $uid);
    }
    return ['ok' => true, 'message' => 'Request resubmitted to ' . ($r['reviewer_name'] ?? 'the reviewer') . ' for review.', 'id' => $id];
}

/**
 * Reviewer / Verifier / Approver / Authoriser decision: Approved | Returned | Rejected.
 * @return array{ok:bool,message:string,id:int}
 */
function aer_decide(mysqli $conn, int $uid, int $id, string $decision, string $comments): array
{
    $r = aer_find($conn, $id);
    $stage = $r ? aer_my_stage($r, $uid) : null;
    if (!$r || !$stage) {
        return ['ok' => false, 'message' => 'This request is not waiting for your signature.', 'id' => $id];
    }
    $comments = mb_substr(trim($comments), 0, 4000);
    if (!in_array($decision, ['Approved', 'Returned', 'Rejected'], true)) {
        return ['ok' => false, 'message' => 'Unknown decision.', 'id' => $id];
    }
    if ($decision !== 'Approved' && $comments === '') {
        return ['ok' => false, 'message' => 'Give a reason so the requester knows what to change.', 'id' => $id];
    }
    try {
        $signature = aer_signature_input($conn, $uid);
    } catch (InvalidArgumentException $e) {
        return ['ok' => false, 'message' => $e->getMessage(), 'id' => $id];
    }
    $from = (string)$r['status'];
    $newStatus = $decision === 'Approved' ? $stage['next'] : $decision;

    bva_ensure_schema($conn);   // before the transaction: DDL would commit it
    $conn->begin_transaction();
    try {
        // The activity must fit its budget line for the year when the request
        // becomes committed spend: flow 1 at Authorisation, flow 2 at Approval.
        $budgetStage = (int)($r['flow'] ?? 1) >= 2 ? 'Director Approval' : 'Finance Review';
        if ($from === $budgetStage && $decision === 'Approved') {
            $budgetError = aer_budget_check($conn, $r);
            if ($budgetError !== '') {
                $conn->rollback();
                return ['ok' => false, 'message' => $budgetError, 'id' => $id];
            }
        }
        $stmt = $conn->prepare('INSERT INTO activity_event_request_reviews (request_id, stage, action, comments, reviewed_by, signature_data, signature_mime) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $blob = null;
        $stmt->bind_param('isssibs', $id, $stage['key'], $decision, $comments, $uid, $blob, $signature['mime']);
        $stmt->send_long_data(5, $signature['data']);
        $stmt->execute();
        $stmt->close();
        $stmt = $conn->prepare('UPDATE activity_event_requests SET status = ? WHERE request_id = ? AND status = ?');
        $stmt->bind_param('sis', $newStatus, $id, $from);
        $stmt->execute();
        $changed = $stmt->affected_rows === 1;
        $stmt->close();
        if (!$changed) {
            $conn->rollback();
            return ['ok' => false, 'message' => 'This request changed meanwhile. Refresh and try again.', 'id' => $id];
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('[activity-requests] decide #' . $id . ': ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Your decision could not be recorded. Please try again.', 'id' => $id];
    }

    $actor = pva_user_name($conn, $uid) ?: 'The ' . strtolower($stage['role']);
    $ref = (string)$r['reference_code'];
    $after = aer_find($conn, $id) ?? $r;
    $note = $comments !== '' ? "\n\nComments: " . $comments : '';

    if ($newStatus === 'Approved') {
        $word = (int)$r['flow'] >= 3 ? 'authorised by the Executive Director' : 'approved';
        aer_notify($conn, (int)$r['created_by'], 'Concept note ' . $word . ': ' . $ref,
            $actor . ' ' . strtolower($stage['done']) . ' ' . $ref . ' (' . $r['title'] . '), the final signature. Download the approved concept note (PDF) from the request.' . $note, 'success', $id);
        foreach (['reviewer_id', 'verifier_id', 'approver_id', 'authoriser_id'] as $col) {
            if ((int)($r[$col] ?? 0) > 0 && (int)$r[$col] !== $uid) {
                aer_notify($conn, (int)$r[$col], 'Concept note approved: ' . $ref, $ref . ' (' . $r['title'] . ') that you signed has been ' . strtolower($stage['done']) . ' by ' . $actor . ' and is now fully approved.', 'success', $id);
            }
        }
        $message = $ref . ' ' . $word . '. ' . ($r['requester'] ?? 'The requester') . ' has been notified.';
        try {
            require_once __DIR__ . '/activity-request-pdf.php';
            $mailed = aer_notify_procurement($conn, $id, $uid);
            $message .= ' Procurement has been notified' . ($mailed > 0 ? ' and sent the concept note PDF.' : '.');
        } catch (Throwable $e) {
            error_log('[activity-requests] procurement notice #' . $id . ': ' . $e->getMessage());
        }
        return ['ok' => true, 'message' => $message, 'id' => $id];
    }
    if ($decision === 'Approved') {
        aer_notify_stage($conn, $after, $uid);
        aer_notify($conn, (int)$r['created_by'], 'Concept note ' . strtolower($stage['done']) . ': ' . $ref,
            $actor . ' ' . strtolower($stage['done']) . ' ' . $ref . '. It is now waiting for ' . strtolower(aer_stages($r)[$newStatus]['label']) . '.' . $note, 'info', $id, false);
        $next = aer_stages($r)[$newStatus];
        $nextName = (string)($after[strtolower($next['role']) . '_name'] ?? '') ?: 'the ' . strtolower($next['role']);
        return ['ok' => true, 'message' => 'Signed. ' . $ref . ' has been sent to ' . $nextName . ' for ' . strtolower($next['label']) . '.', 'id' => $id];
    }

    $verb = $decision === 'Returned' ? 'returned' : 'rejected';
    aer_notify($conn, (int)$r['created_by'], 'Concept note ' . $verb . ': ' . $ref,
        $actor . ' ' . $verb . ' ' . $ref . ' (' . $r['title'] . ').' . "\n\nReason: " . $comments . ($decision === 'Returned' ? "\n\nEdit it and resubmit." : ''),
        $decision === 'Returned' ? 'warning' : 'danger', $id);
    foreach (['reviewer_id', 'verifier_id', 'approver_id', 'authoriser_id'] as $col) {
        $person = (int)($r[$col] ?? 0);
        if ($person > 0 && $person !== $uid && aer_signed_by($conn, $id, $person)) {
            aer_notify($conn, $person, 'Concept note ' . $verb . ': ' . $ref, $ref . ' that you signed was ' . $verb . ' by ' . $actor . ".\n\nReason: " . $comments, 'info', $id, false);
        }
    }
    return ['ok' => true, 'message' => $ref . ' ' . $verb . '. ' . ($r['requester'] ?? 'The requester') . ' has been notified.', 'id' => $id];
}

function aer_signed_by(mysqli $conn, int $id, int $userId): bool
{
    $stmt = $conn->prepare("SELECT 1 FROM activity_event_request_reviews WHERE request_id = ? AND reviewed_by = ? AND action = 'Approved' LIMIT 1");
    $stmt->bind_param('ii', $id, $userId);
    $stmt->execute();
    $found = (bool)$stmt->get_result()->fetch_row();
    $stmt->close();
    return $found;
}

/** '' when the request fits its activity budget line, else the reason. Runs inside the decision transaction. */
function aer_budget_check(mysqli $conn, array $r): string
{
    $id = (int)$r['request_id'];
    $year = (int)substr((string)$r['start_date'], 0, 4);
    $stmt = $conn->prepare('SELECT budget_line_id, currency FROM project_program_budget_lines WHERE entity_type = ? AND entity_id = ? AND activity_name = ? AND fiscal_year = ? FOR UPDATE');
    $stmt->bind_param('sisi', $r['entity_type'], $r['entity_id'], $r['activity_name'], $year);
    $stmt->execute();
    $line = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$line) {
        return 'No finance budget line exists for this project/program activity in ' . $year . '. Ask Finance to add one, or return the request.';
    }
    // UGX requests are converted into a USD budget line (and back) at the System Settings rate.
    $rate = ims_usd_ugx_rate($conn);
    $lineCurrency = strtoupper((string)$line['currency']);
    $inLine = ims_convert_amount((float)$r['requested_amount'], (string)$r['currency'], $lineCurrency, $rate);
    if ($inLine === null || !preg_match('/^[A-Z]{3,10}$/', $lineCurrency)) {
        return 'The request currency cannot be converted to the budget line currency (only UGX and USD are converted).';
    }
    // Remaining budget after expenses, LPOs and approved concept notes (budget vs actual)...
    $bva = bva_compute($conn)['lines'][(int)$line['budget_line_id']] ?? null;
    if (!$bva) {
        return 'The budget line could not be read. Please try again.';
    }
    // ...less other requests that passed this check and wait for their final signature.
    $stmt = $conn->prepare("SELECT COALESCE(SUM(" . ims_fx_sql('requested_amount', 'currency', "'" . $lineCurrency . "'", $rate) . "), 0) AS committed
        FROM activity_event_requests WHERE entity_type = ? AND entity_id = ? AND activity_name = ? AND YEAR(start_date) = ?
          AND " . aer_committed_sql('activity_event_requests') . " AND status <> 'Approved' AND request_id <> ?");
    $stmt->bind_param('sisii', $r['entity_type'], $r['entity_id'], $r['activity_name'], $year, $id);
    $stmt->execute();
    $available = $bva['remaining'] - (float)($stmt->get_result()->fetch_assoc()['committed'] ?? 0);
    $stmt->close();
    if (round($inLine, 2) > round($available, 2)) {
        return 'Insufficient budget: ' . $lineCurrency . ' ' . number_format(max(0, $available), 2)
            . ' is left on this activity line. Ask Finance to revise the budget, or return the request.';
    }
    return '';
}

/** Requester: remind whoever has to sign (at most once an hour per stage). */
function aer_remind(mysqli $conn, int $uid, int $id): array
{
    $r = aer_find($conn, $id);
    if (!$r || !aer_stage($r) || ((int)$r['created_by'] !== $uid && !aer_can_see_all())) {
        return ['ok' => false, 'message' => 'You cannot send a reminder for this request.', 'id' => $id];
    }
    $stage = (string)$r['status'];
    $stmt = $conn->prepare('SELECT COUNT(*) FROM activity_event_request_reminders WHERE request_id = ? AND stage = ? AND sent_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)');
    $stmt->bind_param('is', $id, $stage);
    $stmt->execute();
    $recent = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
    $stmt->close();
    if ($recent > 0) {
        return ['ok' => false, 'message' => 'A reminder was already sent for this stage within the last hour.', 'id' => $id];
    }
    $stmt = $conn->prepare('INSERT INTO activity_event_request_reminders (request_id, stage, sent_by) VALUES (?, ?, ?)');
    $stmt->bind_param('isi', $id, $stage, $uid);
    $stmt->execute();
    $stmt->close();
    aer_notify_stage($conn, $r, $uid, true);
    return ['ok' => true, 'message' => 'Reminder sent for ' . strtolower(aer_stage($r)['label']) . '.', 'id' => $id];
}

/*
|--------------------------------------------------------------------------
| Notifications: in-app + email (email failures are logged, never fatal)
|--------------------------------------------------------------------------
*/
function aer_notify(mysqli $conn, int $userId, string $title, string $message, string $type, int $id, bool $email = true): void
{
    if ($userId <= 0) {
        return;
    }
    if (function_exists('notify_user')) {
        notify_user($userId, $title, $message, $type, $id, 'activity_event_request');
    }
    if (!$email || ($address = pva_user_email($conn, $userId)) === '') {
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
    $link = $host !== '' ? $scheme . '://' . $host . '/activity-event-requests?id=' . $id : '';
    $safe = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $body = '<h3>' . $safe($title) . '</h3><p>' . nl2br($safe($message)) . '</p>'
        . ($link !== '' ? '<p><a href="' . $safe($link) . '" class="btn">Open the request</a></p>' : '');
    if (function_exists('email_wrapper')) {
        $body = email_wrapper($body);
    }
    try {
        $result = sendEmail($address, $title, $body, $message . ($link !== '' ? "\n\n" . $link : ''));
        if ($result !== true) {
            error_log('[activity-requests] email to user ' . $userId . ' failed: ' . (is_string($result) ? $result : 'unknown'));
        }
    } catch (Throwable $e) {
        error_log('[activity-requests] email to user ' . $userId . ' failed: ' . $e->getMessage());
    }
}

/** Tells whoever must sign next: the chosen person, or the old role group for older requests. */
function aer_notify_stage(mysqli $conn, array $r, int $actorUid, bool $reminder = false): void
{
    $status = (string)$r['status'];
    $stage = aer_stage($r);
    if (!$stage) {
        return;
    }
    $id = (int)$r['request_id'];
    $title = ($reminder ? 'Reminder: ' : '') . 'Concept note to ' . strtolower($stage['verb']) . ': ' . $r['reference_code'];
    $message = ($r['requester'] ?? 'A colleague') . "'s request \"" . $r['title'] . '" (' . $r['currency'] . ' '
        . number_format((float)$r['requested_amount'], 2) . ') is waiting for your ' . strtolower($stage['label']) . ' and signature.';
    $assigned = (int)($r[$stage['col']] ?? 0);
    if ($assigned > 0) {
        aer_notify($conn, $assigned, $title, $message, 'warning', $id);
        return;
    }
    $notified = [];
    foreach (AER_LEGACY_GROUPS[$status] ?? [] as $group) {
        $stmt = $conn->prepare('SELECT user_id FROM users WHERE role = ? AND is_active = 1');
        if (!$stmt) {
            continue;
        }
        $stmt->bind_param('s', $group);
        $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $person = (int)$row['user_id'];
            if ($person !== $actorUid && !isset($notified[$person])) {
                $notified[$person] = true;
                aer_notify($conn, $person, $title, $message, 'warning', $id, false);
            }
        }
        $stmt->close();
    }
}
