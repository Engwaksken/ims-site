<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Finance approvals: Accountant -> Head of Finance -> Executive Director
|--------------------------------------------------------------------------
| One gate (fin_gates) per refund or purchase request, and one line in
| fin_gate_actions for everything that happens to it. Rows there are only ever
| added, never changed or deleted.
|
|   Department (purchases only: the existing Procurement review)
|     -> Accountant -> Head -> Executive -> Authorized
|   Any stage can end as Returned or Rejected, always with a reason.
|
| Concept notes keep their own four signatures (activity-requests.php). From
| flow 3 the Verifier must be an Accountant, the Approver the Head of Finance
| and the Authoriser the Executive Director, using fap_people() below.
|
| Approval is not authorisation: only the Executive Director authorises, and
| nothing is bought or paid before that. Being an Administrator opens the
| settings, not the decisions.
|
| Requests sent before the gate was installed (fin_settings 'gate_from') keep
| the process they started with and are never shown as authorised.
|
| Page: finance-approvals.php. Refunds: staff-refunds.php.
| Migration: 2027_01_01_finance_approvals.sql (tables also create themselves).
*/

require_once __DIR__ . '/hr.php';            // hr_rows, hr_exec, hr_email, hr_users_with_base_role
require_once __DIR__ . '/kpi-privacy.php';   // kpi_ed_roles
require_once __DIR__ . '/procurement-notify.php'; // prn_managers, prn_submitted

/** status => who acts, what the step is called, what comes next. */
const FAP_STAGES = [
    'Accountant' => ['role' => 'accountant', 'label' => 'Accountant review', 'next' => 'Head', 'verb' => 'Recommend', 'done' => 'Recommended'],
    'Head' => ['role' => 'head', 'label' => 'Financial approval', 'next' => 'Executive', 'verb' => 'Approve', 'done' => 'Approved'],
    'Executive' => ['role' => 'ed', 'label' => 'ED authorisation', 'next' => 'Authorized', 'verb' => 'Authorise', 'done' => 'Authorised'],
];
const FAP_ROLES = ['accountant' => 'Accountant', 'head' => 'Head of Finance', 'ed' => 'Executive Director', 'payer' => 'Payment officer'];
const FAP_LABELS = [
    'Department' => 'Procurement review', 'Accountant' => 'Accountant review', 'Head' => 'Awaiting financial approval', 'Executive' => 'Awaiting ED authorisation',
    'Authorized' => 'Authorised by ED', 'Returned' => 'Returned', 'Rejected' => 'Rejected', 'Cancelled' => 'Cancelled',
];
const FAP_BADGES = [
    'Department' => 'badge-warning', 'Accountant' => 'badge-warning', 'Head' => 'badge-info', 'Executive' => 'badge-info',
    'Authorized' => 'badge-success', 'Returned' => 'badge-warning', 'Rejected' => 'badge-danger', 'Cancelled' => 'badge-secondary',
];
const FAP_TYPES = ['refund' => 'Staff refund', 'purchase' => 'Purchase request', 'concept' => 'Concept note'];
const FAP_FILE_TYPES = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];

/* ======================================================================
 | Schema and settings
 * ==================================================================== */

function fap_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $end = ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    try {
        foreach ([
            "CREATE TABLE IF NOT EXISTS fin_settings (
                setting_key VARCHAR(60) NOT NULL PRIMARY KEY, setting_value TEXT NULL, updated_by INT NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP $end",
            "CREATE TABLE IF NOT EXISTS fin_gates (
                gate_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                subject_type VARCHAR(20) NOT NULL, subject_id INT NOT NULL, reference VARCHAR(40) NOT NULL, title VARCHAR(255) NOT NULL,
                requester_id INT NOT NULL, prepared_by INT NULL COMMENT 'who entered it for the requester', currency VARCHAR(3) NOT NULL DEFAULT 'UGX', amount DECIMAL(15,2) NOT NULL DEFAULT 0,
                authorized_amount DECIMAL(15,2) NULL, authorized_by INT NULL, authorized_at DATETIME NULL,
                version INT NOT NULL DEFAULT 1, status VARCHAR(20) NOT NULL, stage_since DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_fin_gate_subject (subject_type, subject_id), KEY idx_fin_gate_status (status, stage_since), KEY idx_fin_gate_requester (requester_id) $end",
            "CREATE TABLE IF NOT EXISTS fin_gate_actions (
                action_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                gate_id INT UNSIGNED NOT NULL, version INT NOT NULL, user_id INT NOT NULL, user_name VARCHAR(200) NOT NULL, acted_as VARCHAR(40) NOT NULL,
                action VARCHAR(40) NOT NULL, from_status VARCHAR(20) NULL, to_status VARCHAR(20) NOT NULL, amount DECIMAL(15,2) NULL,
                comments TEXT NULL, snapshot MEDIUMTEXT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_fin_gate_action (gate_id, action_id),
                CONSTRAINT fk_fin_action_gate FOREIGN KEY (gate_id) REFERENCES fin_gates (gate_id) $end",
            "CREATE TABLE IF NOT EXISTS fin_files (
                file_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                kind VARCHAR(12) NOT NULL, owner_id INT UNSIGNED NOT NULL, original_name VARCHAR(255) NOT NULL, stored_name VARCHAR(80) NOT NULL,
                mime VARCHAR(60) NOT NULL, size INT UNSIGNED NOT NULL, sha256 CHAR(64) NOT NULL, uploaded_by INT NOT NULL,
                uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_fin_file_owner (kind, owner_id), KEY idx_fin_file_hash (sha256) $end",
            "CREATE TABLE IF NOT EXISTS fin_comments (
                comment_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                subject_type VARCHAR(20) NOT NULL, subject_id INT NOT NULL, parent_id INT UNSIGNED NULL, user_id INT NOT NULL,
                body TEXT NOT NULL, mentions VARCHAR(500) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_fin_comment_subject (subject_type, subject_id, comment_id) $end",
            // The moment the gate starts to apply; kept for ever once written.
            "INSERT IGNORE INTO fin_settings (setting_key, setting_value) VALUES ('gate_from', DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s'))",
        ] as $sql) {
            if (!$conn->query($sql)) {
                throw new RuntimeException($conn->error);
            }
        }
        fap_add_prepared_by($conn, 'fin_gates');
        return $ready = true;
    } catch (Throwable $e) {
        error_log('[finance-approvals] schema: ' . $e->getMessage());
        return $ready = false;
    }
}

/** @return array<string,string> */
function fap_settings(mysqli $conn, bool $fresh = false): array
{
    static $cache = null;
    if ($cache === null || $fresh) {
        $cache = array_column(hr_rows($conn, 'SELECT setting_key, setting_value FROM fin_settings'), 'setting_value', 'setting_key')
            + ['people_accountant' => '', 'people_head' => '', 'people_payer' => '', 'ed_alternate' => '', 'ed_assistants' => '', 'payer_separate' => '1', 'ai_receipts' => '0', 'currencies' => 'UGX,USD', 'max_file_mb' => '10', 'gate_from' => ''];
    }
    return $cache;
}

function fap_set(mysqli $conn, string $key, string $value, int $uid): void
{
    $old = fap_settings($conn)[$key] ?? '';
    hr_exec($conn, 'INSERT INTO fin_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)', 'ssi', [$key, $value, $uid]);
    fap_settings($conn, true);
    fap_people($conn, 'accountant', true);
    if ($old !== $value && function_exists('log_action')) {
        log_action($uid, 'Change Finance Setting', 'fin_settings', 0, "$key: \"$old\" to \"$value\"");
    }
}

function fap_can_configure(): bool
{
    return ims_allowed('finance.approval_settings', ['Administrator'], 'Choose who reviews, approves and pays refunds and purchases');
}

/** @return list<string> */
function fap_currencies(mysqli $conn): array
{
    return array_values(array_filter(array_map('trim', explode(',', fap_settings($conn)['currencies'])))) ?: ['UGX'];
}

/* ======================================================================
 | Who is who
 * ==================================================================== */

/**
 * The people who act as accountant, head, ed or payer: the ones chosen in the
 * settings, else everyone with the matching role. The Executive Director always
 * comes from the role, so nobody can be given that step in the settings.
 * @return array<int,array{user_id:int,full_name:string,email:string}>
 */
function fap_people(mysqli $conn, string $role, bool $fresh = false): array
{
    static $cache = [];
    if ($fresh) {
        $cache = [];
    }
    if (isset($cache[$role])) {
        return $cache[$role];
    }
    $edRoles = kpi_ed_roles($conn);
    $eds = hr_rows($conn, 'SELECT user_id, full_name, email FROM users WHERE is_active = 1 AND role IN (' . implode(',', array_fill(0, count($edRoles), '?')) . ') ORDER BY full_name', str_repeat('s', count($edRoles)), $edRoles);
    if ($role === 'ed') {
        $rows = $eds;
    } else {
        $chosen = array_filter(array_map('intval', explode(',', fap_settings($conn)['people_' . $role] ?? '')));
        $rows = $chosen ? hr_rows($conn, 'SELECT user_id, full_name, email FROM users WHERE is_active = 1 AND user_id IN (' . implode(',', $chosen) . ') ORDER BY full_name') : match ($role) {
            'accountant' => hr_users_with_base_role($conn, 'Accountant'),
            'head' => hr_users_with_base_role($conn, 'Finance'),
            'payer' => array_merge(hr_users_with_base_role($conn, 'Accountant'), hr_users_with_base_role($conn, 'Finance')),
            default => [],
        };
        // The Executive Director authorises, so never does the steps before.
        $rows = array_filter($rows, static fn(array $r): bool => !in_array($r['user_id'], array_column($eds, 'user_id'), false));
    }
    $out = [];
    foreach ($rows as $r) {
        $out[(int)$r['user_id']] = ['user_id' => (int)$r['user_id'], 'full_name' => (string)$r['full_name'], 'email' => (string)$r['email']];
    }
    return $cache[$role] = $out;
}

function fap_is(mysqli $conn, int $uid, string $role): bool
{
    return $uid > 0 && isset(fap_people($conn, $role)[$uid]);
}

/** Finance team and Executive Director: see every request and take part in internal discussions. */
function fap_is_member(mysqli $conn, int $uid): bool
{
    foreach (array_keys(FAP_ROLES) as $role) {
        if (fap_is($conn, $uid, $role)) {
            return true;
        }
    }
    return false;
}

/** @return array<int,array{user_id:int,full_name:string,email:string}> */
function fap_members(mysqli $conn): array
{
    $all = [];
    foreach (array_keys(FAP_ROLES) as $role) {
        $all += fap_people($conn, $role);
    }
    return $all;
}

/** Tables made before requests could be entered for the Executive Director lack this column. */
function fap_add_prepared_by(mysqli $conn, string $table): void
{
    if (!$conn->query("SHOW COLUMNS FROM `$table` LIKE 'prepared_by'")?->fetch_row()
        && !$conn->query("ALTER TABLE `$table` ADD COLUMN prepared_by INT NULL COMMENT 'who entered it for the requester' AFTER requester_id")) {
        throw new RuntimeException($conn->error);
    }
}

/** The Executive Directors this person may enter requests for: user_id => name. Empty for everyone not named in the settings. */
function fap_enters_for(mysqli $conn, int $uid): array
{
    if ($uid <= 0 || !in_array((string)$uid, explode(',', fap_settings($conn)['ed_assistants']), true)) {
        return [];
    }
    return array_diff_key(array_column(fap_people($conn, 'ed'), 'full_name', 'user_id'), [$uid => 1]);
}

/** Is this the requester, or the person who entered the request for them? $r: a request or a gate. */
function fap_is_own(array $r, int $uid): bool
{
    return $uid > 0 && in_array($uid, [(int)($r['requester_id'] ?? 0), (int)($r['prepared_by'] ?? 0)], true);
}

/** Who changes and sends a request: whoever entered it, so that nobody both sends and authorises. $r: a request or a gate. */
function fap_may_send(?array $r, int $uid): bool
{
    return empty($r['prepared_by']) || (int)$r['prepared_by'] === $uid;
}

/** Tell the requester what was sent in their name. */
function fap_notify_entered(mysqli $conn, ?array $gate, int $uid): void
{
    if ($gate && (int)$gate['prepared_by'] === $uid) {
        fap_notify($conn, [(int)$gate['requester_id']], 'Sent in your name: ' . $gate['reference'], fap_user_name($conn, $uid) . " sent \"{$gate['title']}\" (" . fap_money($gate['amount'], (string)$gate['currency']) . ') in your name. Finance checks it first, then it comes to you to authorise.', 'info', (string)$gate['subject_type'], (int)$gate['subject_id']);
    }
}

/**
 * People who could act at this stage, leaving out the requester and whoever entered it for them.
 * One exception, decided by management: a request the Assistant Executive entered for the Executive Director is
 * authorised by the Executive Director, after Finance agreed. What they enter themselves goes to the person in the settings.
 */
function fap_stage_people(mysqli $conn, string $stage, int $requesterId, int $preparedBy = 0): array
{
    if (!isset(FAP_STAGES[$stage])) {
        return [];
    }
    $people = fap_people($conn, FAP_STAGES[$stage]['role']);
    if ($stage === 'Executive' && $preparedBy > 0 && $preparedBy !== $requesterId && isset($people[$requesterId])) {
        unset($people[$preparedBy]);
        return $people;
    }
    if ($stage === 'Executive' && isset($people[$requesterId])) {
        // The Executive Director's own request goes to the person named in the settings.
        $alternate = (int)fap_settings($conn)['ed_alternate'];
        foreach ($alternate > 0 ? hr_rows($conn, 'SELECT user_id, full_name, email FROM users WHERE is_active = 1 AND user_id = ?', 'i', [$alternate]) : [] as $r) {
            $people[(int)$r['user_id']] = ['user_id' => (int)$r['user_id'], 'full_name' => (string)$r['full_name'], 'email' => (string)$r['email']];
        }
    }
    unset($people[$requesterId], $people[$preparedBy]);
    return $people;
}

/** '' when three different people can take the three steps for this requester, else what is missing. */
function fap_route_problem(mysqli $conn, int $requesterId, int $preparedBy = 0): string
{
    $sets = [];
    foreach (FAP_STAGES as $stage => $s) {
        $sets[$stage] = array_keys(fap_stage_people($conn, $stage, $requesterId, $preparedBy));
        if (!$sets[$stage]) {
            return 'Nobody else can act as ' . FAP_ROLES[$s['role']] . ' for this request. Ask an administrator to set this under Finance Approvals, Settings.';
        }
    }
    foreach ($sets['Accountant'] as $a) {
        foreach ($sets['Head'] as $h) {
            foreach ($sets['Executive'] as $x) {
                if ($a !== $h && $x !== $a && $x !== $h) {
                    return '';
                }
            }
        }
    }
    return 'The Accountant, Head of Finance and Executive Director must be three different people. Ask an administrator to check Finance Approvals, Settings.';
}

/* ======================================================================
 | The gate
 * ==================================================================== */

function fap_gate(mysqli $conn, string $type, int $id, bool $lock = false): ?array
{
    return hr_row($conn, 'SELECT * FROM fin_gates WHERE subject_type = ? AND subject_id = ?' . ($lock ? ' FOR UPDATE' : ''), 'si', [$type, $id]);
}

function fap_actions(mysqli $conn, int $gateId): array
{
    return hr_rows($conn, 'SELECT action_id, version, user_id, user_name, acted_as, action, from_status, to_status, amount, comments, created_at FROM fin_gate_actions WHERE gate_id = ? ORDER BY action_id', 'i', [$gateId]);
}

function fap_user_name(mysqli $conn, int $uid): string
{
    return (string)(hr_row($conn, 'SELECT full_name FROM users WHERE user_id = ?', 'i', [$uid])['full_name'] ?? 'Someone');
}

/** Adds to the history. A failure throws, so the change it describes is undone with it. */
function fap_log(mysqli $conn, array $gate, int $uid, string $actedAs, string $action, string $to, string $comments = '', ?string $snapshot = null): void
{
    $ok = hr_exec($conn, 'INSERT INTO fin_gate_actions (gate_id, version, user_id, user_name, acted_as, action, from_status, to_status, amount, comments, snapshot) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULLIF(?, \'\'), ?)',
        'iiissssssss', [(int)$gate['gate_id'], (int)$gate['version'], $uid, fap_user_name($conn, $uid), $actedAs, $action, $gate['status'] ?? null, $to, (string)$gate['amount'], $comments, $snapshot]);
    if ($ok === false) {
        throw new RuntimeException('history not written');
    }
}

/** Change a gate that the caller has locked. */
function fap_move(mysqli $conn, array $gate, string $to): void
{
    $extra = $to === 'Authorized' ? ', authorized_amount = amount, authorized_at = NOW()' : '';
    if (hr_exec($conn, "UPDATE fin_gates SET status = ?, stage_since = NOW()$extra WHERE gate_id = ? AND status = ? AND version = ?", 'sisi', [$to, (int)$gate['gate_id'], $gate['status'], (int)$gate['version']]) !== 1) {
        throw new RuntimeException('gate changed meanwhile');
    }
}

/**
 * Start, or start again, the approval of a request. Starting again raises the
 * version, so decisions taken on the earlier version no longer count.
 * Runs inside the caller's transaction.
 * @param array{reference:string,title:string,requester_id:int,currency:string,amount:string} $data
 */
function fap_start(mysqli $conn, string $type, int $id, array $data, string $status, int $uid, string $action, string $comments = '', ?string $snapshot = null): array
{
    $old = fap_gate($conn, $type, $id, true);
    $title = mb_substr($data['title'], 0, 255);
    if ($old) {
        $ok = hr_exec($conn, 'UPDATE fin_gates SET reference = ?, title = ?, currency = ?, amount = ?, version = version + 1, status = ?, stage_since = NOW() WHERE gate_id = ?',
            'sssssi', [$data['reference'], $title, $data['currency'], $data['amount'], $status, (int)$old['gate_id']]);
    } else {
        $ok = hr_exec($conn, 'INSERT INTO fin_gates (subject_type, subject_id, reference, title, requester_id, prepared_by, currency, amount, status) VALUES (?, ?, ?, ?, ?, NULLIF(?, 0), ?, ?, ?)',
            'sissiisss', [$type, $id, $data['reference'], $title, $data['requester_id'], (int)($data['prepared_by'] ?? 0), $data['currency'], $data['amount'], $status]);
    }
    $gate = $ok === false ? null : fap_gate($conn, $type, $id, true);
    if (!$gate) {
        throw new RuntimeException('gate not saved');
    }
    fap_log($conn, ['status' => $old['status'] ?? null] + $gate, $uid, (int)$gate['prepared_by'] === $uid ? 'For the requester' : 'Requester', $action, $status, $comments, $snapshot);
    return $gate;
}

/** The stage this person may decide now, or null. */
function fap_my_stage(mysqli $conn, ?array $gate, int $uid): ?array
{
    $stage = $gate ? FAP_STAGES[$gate['status']] ?? null : null;
    if (!$stage || $uid <= 0 || !isset(fap_stage_people($conn, (string)$gate['status'], (int)$gate['requester_id'], (int)$gate['prepared_by'])[$uid])) {
        return null;
    }
    // The Executive Director authorises their own request only when the assistant sent this version, never one they sent.
    if ((int)$gate['requester_id'] === $uid && !hr_row($conn, "SELECT 1 AS x FROM fin_gate_actions WHERE gate_id = ? AND version = ? AND user_id = ? AND acted_as = 'For the requester' LIMIT 1", 'iii', [(int)$gate['gate_id'], (int)$gate['version'], (int)$gate['prepared_by']])) {
        return null;
    }
    // One person, one step: whoever decided an earlier step of this version cannot take the next.
    $acted = hr_row($conn, "SELECT 1 AS x FROM fin_gate_actions WHERE gate_id = ? AND version = ? AND user_id = ? AND from_status IN ('Accountant', 'Head', 'Executive') AND action IN ('Recommended', 'Approved', 'Authorised') LIMIT 1",
        'iii', [(int)$gate['gate_id'], (int)$gate['version'], $uid]);
    return $acted ? null : $stage;
}

/**
 * Decide the current stage: accept | return | reject. $version and $status are
 * what the person saw; a request that moved on meanwhile is refused.
 */
function fap_decide(mysqli $conn, int $uid, string $type, int $id, int $version, string $status, string $decision, string $comments): array
{
    $comments = mb_substr(trim($comments), 0, 4000);
    if (!in_array($decision, ['accept', 'return', 'reject'], true)) {
        return hr_result(false, 'Unknown decision.');
    }
    if ($decision !== 'accept' && $comments === '') {
        return hr_result(false, 'Give a reason so the requester knows what to do.');
    }
    $conn->begin_transaction();
    try {
        $gate = fap_gate($conn, $type, $id, true);
        $stage = fap_my_stage($conn, $gate, $uid);
        if (!$stage) {
            $conn->rollback();
            return hr_result(false, 'This request is not waiting for your decision.');
        }
        if ((int)$gate['version'] !== $version || $gate['status'] !== $status) {
            $conn->rollback();
            return hr_result(false, 'This request changed since you opened it. Check it again, then decide.');
        }
        $to = ['accept' => $stage['next'], 'return' => 'Returned', 'reject' => 'Rejected'][$decision];
        if ($decision === 'accept' && $type === 'refund') {
            require_once __DIR__ . '/staff-refunds.php';
            $problem = rfd_gate_problem($conn, $id, $gate, $comments);
            if ($problem !== '') {
                $conn->rollback();
                return hr_result(false, $problem);
            }
        }
        fap_log($conn, $gate, $uid, FAP_ROLES[$stage['role']], $decision === 'accept' ? $stage['done'] : $to, $to, $comments);
        fap_move($conn, $gate, $to);
        if ($to === 'Authorized') {
            hr_exec($conn, 'UPDATE fin_gates SET authorized_by = ? WHERE gate_id = ?', 'ii', [$uid, (int)$gate['gate_id']]);
        }
        if ($type === 'refund') {
            rfd_on_gate($conn, $id, $to);
        } else {
            fap_purchase_on_gate($conn, $gate, $to, $comments, $uid);
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log("[finance-approvals] decide $type #$id: " . $e->getMessage());
        return hr_result(false, 'Your decision could not be recorded. Please try again.');
    }

    $after = fap_gate($conn, $type, $id);
    $ref = (string)$gate['reference'];
    if (isset(FAP_STAGES[$to])) {
        fap_notify_stage($conn, $after, $uid);
        return hr_result(true, $ref . ' ' . strtolower($stage['done']) . '. Next: ' . strtolower(FAP_STAGES[$to]['label']) . '.');
    }
    $word = ['Authorized' => 'authorised by the Executive Director', 'Returned' => 'returned for changes', 'Rejected' => 'rejected'][$to];
    fap_notify($conn, [(int)$gate['requester_id'], (int)$gate['prepared_by']], "$ref " . $word, "Your request \"{$gate['title']}\" ($ref) was $word." . ($decision !== 'accept' ? "\n\nReason: $comments" : ''), $to === 'Authorized' ? 'success' : 'warning', $type, $id);
    if ($to === 'Authorized') {
        $next = $type === 'refund' ? array_filter(array_keys(fap_people($conn, 'payer')), static fn(int $u): bool => !rfd_pay_conflict($conn, $after, $u)) : prn_managers($conn, 'procurement.manage');
        fap_notify($conn, array_diff($next, [$uid, (int)$gate['requester_id'], (int)$gate['prepared_by']]), $type === 'refund' ? "Refund ready to pay: $ref" : "Purchase authorised: $ref",
            $type === 'refund' ? "$ref is authorised and can be paid." : "$ref (\"{$gate['title']}\") is authorised. Procurement can go ahead.", 'info', $type, $id);
    }
    return hr_result(true, $ref . ' ' . ($to === 'Authorized' ? 'authorised' : strtolower($to)) . '. The requester has been told.');
}

/* ======================================================================
 | Notifications
 * ==================================================================== */

function fap_url(string $type, int $id): string
{
    return (['refund' => 'staff-refunds?id=', 'concept' => 'activity-event-requests?id='][$type] ?? 'finance-approvals?type=purchase&id=') . $id;
}

/** Bell and email. $userIds gets one message each, however often a person is listed. */
function fap_notify(mysqli $conn, array $userIds, string $title, string $message, string $tone, string $type, int $id, string $suffix = ''): void
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
    $people = $ids ? hr_rows($conn, 'SELECT user_id, full_name, email FROM users WHERE is_active = 1 AND user_id IN (' . implode(',', $ids) . ')') : [];
    foreach ($people as $p) {
        notify_user((int)$p['user_id'], $title, $message, $tone, $id, 'fin_' . $type . $suffix);
        hr_email((string)$p['email'], (string)$p['full_name'], $title, hr_text_html($message) . '<p><a href="' . hr_h(hr_app_url(fap_url($type, $id) . ($suffix !== '' ? '#discussion' : ''))) . '">Open it in the IMS</a></p>');
    }
}

function fap_notify_stage(mysqli $conn, ?array $gate, int $byUid): void
{
    if (!$gate || !isset(FAP_STAGES[$gate['status']])) {
        return;
    }
    $people = array_keys(fap_stage_people($conn, (string)$gate['status'], (int)$gate['requester_id'], (int)$gate['prepared_by']));
    fap_notify($conn, array_diff($people, [$byUid]), FAP_STAGES[$gate['status']]['label'] . ': ' . $gate['reference'],
        fap_user_name($conn, (int)$gate['requester_id']) . "'s request \"{$gate['title']}\" (" . fap_money($gate['amount'], (string)$gate['currency']) . ') is waiting for you.', 'warning', (string)$gate['subject_type'], (int)$gate['subject_id']);
}

/* ======================================================================
 | Purchase requests
 * ==================================================================== */

function fap_purchase(mysqli $conn, int $id): ?array
{
    return hr_row($conn, "SELECT p.*, u.full_name AS creator_name, COALESCE(pj.project_name, pg.program_name, '') AS entity_name
        FROM procurement_requests p LEFT JOIN users u ON u.user_id = p.created_by LEFT JOIN projects pj ON pj.project_id = p.project_id LEFT JOIN programs pg ON pg.id = p.program_id
        WHERE p.procurement_id = ?", 'i', [$id]);
}

/** Does this purchase need finance approval and ED authorisation? */
function fap_purchase_gated(mysqli $conn, int $id): bool
{
    return fap_ensure_schema($conn) && hr_row($conn, "SELECT 1 AS x FROM procurement_requests p WHERE p.procurement_id = ?
        AND (p.created_at >= (SELECT setting_value FROM fin_settings WHERE setting_key = 'gate_from') OR EXISTS (SELECT 1 FROM fin_gates g WHERE g.subject_type = 'purchase' AND g.subject_id = p.procurement_id))", 'i', [$id]) !== null;
}

function fap_purchase_data(array $p): array
{
    return ['reference' => 'PROC-' . str_pad((string)$p['procurement_id'], 5, '0', STR_PAD_LEFT), 'title' => (string)$p['title'],
        'requester_id' => (int)$p['created_by'], 'currency' => 'UGX', 'amount' => number_format((float)$p['estimated_budget'], 2, '.', '')];
}

/** The request was sent: it waits for the Procurement review first, as before. */
function fap_purchase_submitted(mysqli $conn, int $id, int $uid, int $preparedBy = 0): void
{
    if (!fap_ensure_schema($conn) || !($p = fap_purchase($conn, $id))) {
        return;
    }
    $conn->begin_transaction();
    try {
        $gate = fap_start($conn, 'purchase', $id, ['prepared_by' => $preparedBy] + fap_purchase_data($p), 'Department', $preparedBy ?: $uid, 'Submitted');
        $conn->commit();
        fap_notify_entered($conn, $gate, $preparedBy);
    } catch (Throwable $e) {
        $conn->rollback();
        error_log("[finance-approvals] purchase #$id: " . $e->getMessage()); // fap_purchase_gated() still covers it by date
    }
}

/** Procurement finished its review: on to the Accountant. */
function fap_purchase_forward(mysqli $conn, int $id, int $uid): array
{
    $p = fap_purchase($conn, $id);
    if (!$p || !in_array($p['status'], ['Submitted', 'Under Review'], true) || (int)$p['created_by'] === $uid) {
        return hr_result(false, 'Request could not be approved (wrong status, not found, or it is your own request).');
    }
    $preparedBy = (int)(fap_gate($conn, 'purchase', $id)['prepared_by'] ?? 0);
    if ($preparedBy === $uid) {
        return hr_result(false, 'You entered this request, so somebody else has to review it.');
    }
    if (($problem = fap_route_problem($conn, (int)$p['created_by'], $preparedBy)) !== '') {
        return hr_result(false, $problem);
    }
    $conn->begin_transaction();
    try {
        $gate = fap_gate($conn, 'purchase', $id, true) ?? fap_start($conn, 'purchase', $id, fap_purchase_data($p), 'Department', (int)$p['created_by'], 'Submitted');
        if ($gate['status'] !== 'Department') {
            $conn->rollback();
            return hr_result(false, 'This request is already with Finance: ' . strtolower(FAP_LABELS[$gate['status']] ?? $gate['status']) . '.');
        }
        fap_log($conn, $gate, $uid, 'Procurement', 'Reviewed', 'Accountant');
        fap_move($conn, $gate, 'Accountant');
        hr_exec($conn, "UPDATE procurement_requests SET status = 'Under Review', updated_at = NOW() WHERE procurement_id = ?", 'i', [$id]);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log("[finance-approvals] forward #$id: " . $e->getMessage());
        return hr_result(false, 'The review could not be recorded. Please try again.');
    }
    fap_notify_stage($conn, fap_gate($conn, 'purchase', $id), $uid);
    return hr_result(true, 'Reviewed. The request now goes to the Accountant, the Head of Finance and the Executive Director.');
}

/** Procurement rejected it before Finance saw it. */
function fap_purchase_rejected(mysqli $conn, int $id, int $uid, string $reason): void
{
    $conn->begin_transaction();
    try {
        $gate = fap_gate($conn, 'purchase', $id, true);
        if ($gate && $gate['status'] === 'Department') {
            fap_log($conn, $gate, $uid, 'Procurement', 'Rejected', 'Rejected', $reason);
            fap_move($conn, $gate, 'Rejected');
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log("[finance-approvals] reject #$id: " . $e->getMessage());
    }
}

/** Carry a decision over to the purchase request itself. */
function fap_purchase_on_gate(mysqli $conn, array $gate, string $to, string $comments, int $uid): void
{
    $id = (int)$gate['subject_id'];
    if ($to === 'Authorized') {
        $conn->query("UPDATE procurement_requests SET status = 'Approved', approved_by = $uid, approved_at = NOW(), rejection_reason = NULL, updated_at = NOW() WHERE procurement_id = $id AND status IN ('Submitted', 'Under Review')");
    } elseif (in_array($to, ['Returned', 'Rejected'], true)) {
        // A renewed authorisation that is refused leaves the earlier one, for its amount, in force.
        hr_exec($conn, "UPDATE procurement_requests SET status = 'Rejected', approved_by = ?, approved_at = NOW(), rejection_reason = ?, updated_at = NOW() WHERE procurement_id = ? AND status IN ('Submitted', 'Under Review')", 'isi', [$uid, $comments, $id]);
    }
}

/**
 * '' when money may be committed for this purchase, else the reason. $amount:
 * the order about to be placed, which must fit what was authorised.
 */
function fap_purchase_block(mysqli $conn, int $id, ?string $amount = null): string
{
    if (!fap_ensure_schema($conn)) {
        return 'The authorisation of this purchase cannot be checked right now. Please try again.';
    }
    if (!fap_purchase_gated($conn, $id)) {
        return '';
    }
    $gate = fap_gate($conn, 'purchase', $id);
    if (!$gate || $gate['authorized_amount'] === null) {
        return 'The Executive Director has not authorised this purchase yet' . ($gate ? ' (' . strtolower(FAP_LABELS[$gate['status']]) . ')' : '') . '.';
    }
    if (in_array($gate['status'], ['Department', 'Accountant', 'Head', 'Executive'], true)) {
        return 'This purchase changed and waits for renewed authorisation (' . strtolower(FAP_LABELS[$gate['status']]) . ').';
    }
    if ($amount !== null && (fap_cents($amount) ?? PHP_INT_MAX) > fap_cents($gate['authorized_amount'])) {
        return 'over';
    }
    return '';
}

/** The same, as a message for the person ordering. An order above the authorised amount is sent for renewed authorisation. */
function fap_purchase_guard(mysqli $conn, int $id, ?string $amount, int $uid): string
{
    $problem = fap_purchase_block($conn, $id, $amount);
    if ($problem !== 'over') {
        return $problem;
    }
    $was = fap_money(fap_gate($conn, 'purchase', $id)['authorized_amount'], 'UGX');
    $now = fap_money($amount, 'UGX');
    return "Not ordered: $now is more than the $was the Executive Director authorised. " . fap_purchase_renew($conn, $id, (string)$amount, $uid, "The order is $now; $was was authorised.")['message'];
}

/** '' when every LPO, purchase request and concept note quoted on a voucher is authorised, else the reason. */
function fap_voucher_problem(mysqli $conn, int $voucherId): string
{
    $items = json_decode((string)(hr_row($conn, 'SELECT items_json FROM payment_vouchers WHERE id = ?', 'i', [$voucherId])['items_json'] ?? ''), true);
    foreach (array_unique(array_filter(array_map(static fn($i): string => trim((string)(is_array($i) ? $i['commitment'] ?? '' : '')), is_array($items) ? $items : []))) as $ref) {
        if (preg_match('/^RFD-\d{4}-\d+$/i', $ref)) {
            return "$ref is a staff refund. Record its payment on the Staff Refunds page, so that it is not paid twice.";
        }
        $orders = hr_rows($conn, 'SELECT procurement_id, total_amount FROM purchase_orders WHERE po_number = ?', 's', [$ref]);
        if (preg_match('/^PROC-0*(\d{1,9})$/i', $ref, $m)) {
            $orders[] = ['procurement_id' => $m[1], 'total_amount' => null];
        }
        foreach ($orders as $o) {
            $problem = fap_purchase_block($conn, (int)$o['procurement_id'], $o['total_amount']);
            if ($problem !== '') {
                return "$ref cannot be paid: " . ($problem === 'over' ? 'the order is more than the Executive Director authorised.' : lcfirst($problem));
            }
        }
        $note = hr_row($conn, 'SELECT status FROM activity_event_requests WHERE reference_code = ? AND flow >= 3', 's', [$ref]);
        if ($note && $note['status'] !== 'Approved') {
            return "$ref cannot be paid: the Executive Director has not authorised this concept note yet.";
        }
    }
    return '';
}

/** "1,250.50" => 125050 (hundredths), worked out on the text so nothing is lost to rounding; null when it is not an amount. */
function fap_cents(mixed $amount): ?int
{
    $text = str_replace([',', ' '], '', trim((string)$amount));
    if (!preg_match('/^(\d{1,13})(?:\.(\d{1,2}))?$/', $text, $m)) {
        return null;
    }
    return (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
}

/** 125050 => "1250.50", ready for a DECIMAL column. */
function fap_decimal(int $cents): string
{
    return ($cents < 0 ? '-' : '') . intdiv(abs($cents), 100) . '.' . str_pad((string)(abs($cents) % 100), 2, '0', STR_PAD_LEFT);
}

/** "UGX 1,250,000"; cents are shown when there are any, and always outside UGX. */
function fap_money(mixed $amount, string $currency): string
{
    $cents = (int)round((float)$amount * 100);
    return $currency . ' ' . number_format($cents / 100, $currency === 'UGX' && $cents % 100 === 0 ? 0 : 2);
}

/** The terms changed after authorisation: ask for it again, starting with the Accountant. */
function fap_purchase_renew(mysqli $conn, int $id, string $amount, int $uid, string $reason): array
{
    $p = fap_purchase($conn, $id);
    if (!$p) {
        return hr_result(false, 'Purchase request not found.');
    }
    $conn->begin_transaction();
    try {
        $gate = fap_start($conn, 'purchase', $id, ['amount' => $amount] + fap_purchase_data($p), 'Accountant', $uid, 'Changed', $reason);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log("[finance-approvals] renew #$id: " . $e->getMessage());
        return hr_result(false, 'The change could not be sent for authorisation. Please try again.');
    }
    fap_notify_stage($conn, $gate, $uid);
    return hr_result(true, 'Sent for renewed authorisation: ' . $reason);
}

/** The requester corrects a returned purchase (or finishes a draft) and sends it again. */
function fap_purchase_revise(mysqli $conn, int $uid, int $id, array $post): array
{
    $title = mb_substr(trim((string)($post['title'] ?? '')), 0, 255);
    $items = [];
    $total = 0;
    foreach (array_slice((array)($post['items'] ?? []), 0, 100) as $raw) {
        $i = array_map(static fn($v): string => trim(is_string($v) ? $v : ''), (array)$raw + ['name' => '', 'qty' => '', 'unit' => '', 'price' => '', 'spec' => '']);
        if ($i['name'] === '') {
            continue;
        }
        $price = fap_cents($i['price']);
        if ($price === null || !ctype_digit($i['qty']) || (int)$i['qty'] < 1 || (int)$i['qty'] > 1000000) {
            return hr_result(false, $i['name'] . ': enter a whole quantity and a price with at most two decimals.');
        }
        $items[] = [mb_substr($i['name'], 0, 255), (int)$i['qty'], mb_substr($i['unit'] ?: 'unit', 0, 50), fap_decimal($price), $i['spec']];
        $total += (int)$i['qty'] * $price;
    }
    if ($title === '' || !$items) {
        return hr_result(false, 'Give a title and at least one item.');
    }
    $entered = fap_gate($conn, 'purchase', $id);
    $mine = (int)(fap_purchase($conn, $id)['created_by'] ?? 0);
    if (!fap_may_send($entered, $uid)) {
        return hr_result(false, 'The person who entered this request for you has to change it and send it.');
    }
    $owner = (int)($entered['prepared_by'] ?? 0) === $uid && isset(fap_enters_for($conn, $uid)[$mine]) ? $mine : $uid;
    $conn->begin_transaction();
    try {
        $gate = fap_gate($conn, 'purchase', $id, true);
        $ok = hr_exec($conn, "UPDATE procurement_requests SET title = ?, description = ?, estimated_budget = ?, status = 'Submitted', updated_at = NOW() WHERE procurement_id = ? AND created_by = ? AND status IN ('Draft', 'Rejected')",
            'sssii', [$title, trim((string)($post['description'] ?? '')), fap_decimal($total), $id, $owner]);
        if ($ok !== 1 || ($gate && !in_array($gate['status'], ['Returned', 'Rejected', 'Department'], true))) {
            $conn->rollback();
            return hr_result(false, 'Only your own draft or returned request can be changed.');
        }
        hr_exec($conn, 'DELETE FROM procurement_items WHERE procurement_id = ?', 'i', [$id]);
        foreach ($items as $i) {
            if (hr_exec($conn, 'INSERT INTO procurement_items (procurement_id, item_name, quantity, unit, estimated_unit_price, specifications) VALUES (?, ?, ?, ?, ?, ?)', 'isisss', [$id, ...$i]) === false) {
                throw new RuntimeException('item not saved');
            }
        }
        $gate = fap_start($conn, 'purchase', $id, fap_purchase_data(fap_purchase($conn, $id)), 'Department', $uid, $gate ? 'Sent again' : 'Submitted', mb_substr(trim((string)($post['reply'] ?? '')), 0, 1000), json_encode($items, JSON_UNESCAPED_UNICODE) ?: null);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log("[finance-approvals] revise #$id: " . $e->getMessage());
        return hr_result(false, 'The request could not be saved. Please try again.');
    }
    fap_notify_entered($conn, $gate, $uid);
    prn_submitted($conn, 'purchase_request', $id, $title, $uid);
    return hr_result(true, 'Sent to Procurement for review.');
}

/** May this person open the purchase page? */
function fap_can_view_purchase(mysqli $conn, array $p, int $uid): bool
{
    return (int)$p['created_by'] === $uid || (int)(fap_gate($conn, 'purchase', (int)$p['procurement_id'])['prepared_by'] ?? 0) === $uid || fap_is_member($conn, $uid) || isset(fap_stage_people($conn, 'Executive', (int)$p['created_by'])[$uid])
        || ims_allowed('procurement.manage', ['Administrator', 'Operations/Admin', 'Accountant', 'Procurement Officer'], 'Review, approve and process all procurement requests');
}

/* ======================================================================
 | Private files: receipts, proof of payment, discussion attachments
 * ==================================================================== */

function fap_file_dir(): string
{
    return dirname(__DIR__) . '/uploads/finance';
}

/**
 * Check uploads without moving them. Accepts one file or a list under $field.
 * @return list<array{tmp:string,name:string,ext:string}> @throws InvalidArgumentException
 */
function fap_incoming(mysqli $conn, string $field): array
{
    $raw = $_FILES[$field] ?? null;
    if (!is_array($raw) || !isset($raw['name'])) {
        return [];
    }
    $max = max(1, (int)fap_settings($conn)['max_file_mb']);
    $out = [];
    foreach ((array)$raw['name'] as $i => $name) {
        $file = ['name' => (string)$name];
        foreach (['tmp_name', 'error', 'size'] as $k) {
            $file[$k] = ((array)$raw[$k])[$i] ?? null;
        }
        if ((int)$file['error'] === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if (in_array((int)$file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new InvalidArgumentException("$name is too large. Files can be up to $max MB.");
        }
        $check = ims_validate_upload($file, array_keys(FAP_FILE_TYPES), $max * 1048576);
        if (!$check['ok']) {
            throw new InvalidArgumentException("$name: " . $check['error'] . " Use a PDF, JPG or PNG of up to $max MB.");
        }
        if ($check['extension'] !== 'pdf' && @getimagesize((string)$file['tmp_name']) === false) {
            throw new InvalidArgumentException("$name is not a readable image.");
        }
        $clean = (string)preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '_', basename(str_replace('\\', '/', (string)$name)));
        $out[] = ['tmp' => (string)$file['tmp_name'], 'name' => mb_substr($clean !== '' ? $clean : 'file.' . $check['extension'], -200), 'ext' => $check['extension']];
    }
    return $out;
}

/** Store one checked file. Returns its id; the path is added to $moved so a failed save can remove it. */
function fap_store(mysqli $conn, array $file, string $kind, int $ownerId, int $uid, array &$moved): int
{
    $dir = fap_file_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('finance upload folder cannot be created');
    }
    $stored = bin2hex(random_bytes(20)) . '.' . $file['ext'];
    $hash = (string)hash_file('sha256', $file['tmp']);
    $size = (int)filesize($file['tmp']);
    if (!(PHP_SAPI === 'cli' ? copy($file['tmp'], "$dir/$stored") : move_uploaded_file($file['tmp'], "$dir/$stored"))) {
        throw new RuntimeException('file could not be stored');
    }
    $moved[] = "$dir/$stored";
    $id = hr_exec($conn, 'INSERT INTO fin_files (kind, owner_id, original_name, stored_name, mime, size, sha256, uploaded_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        'sisssisi', [$kind, $ownerId, $file['name'], $stored, FAP_FILE_TYPES[$file['ext']], $size, $hash, $uid]);
    if (!$id) {
        throw new RuntimeException('file not recorded');
    }
    return $id;
}

/** Absolute path of a stored file, or null. */
function fap_path(array $file): ?string
{
    $path = fap_file_dir() . '/' . basename((string)$file['stored_name']);
    return is_file($path) ? $path : null;
}

/* ======================================================================
 | Internal discussion (Finance team and Executive Director only)
 * ==================================================================== */

/** What is being discussed, or null when it does not exist (or is still a draft). */
function fap_subject(mysqli $conn, string $type, int $id): ?array
{
    return match ($type) {
        'refund' => hr_row($conn, "SELECT ref_no AS reference, requester_id, prepared_by FROM fin_refunds WHERE refund_id = ? AND submitted_at IS NOT NULL", 'i', [$id]),
        'purchase' => hr_row($conn, "SELECT CONCAT('PROC-', LPAD(procurement_id, 5, '0')) AS reference, created_by AS requester_id, (SELECT g.prepared_by FROM fin_gates g WHERE g.subject_type = 'purchase' AND g.subject_id = procurement_id) AS prepared_by FROM procurement_requests WHERE procurement_id = ? AND status <> 'Draft'", 'i', [$id]),
        'concept' => hr_row($conn, 'SELECT reference_code AS reference, created_by AS requester_id FROM activity_event_requests WHERE request_id = ?', 'i', [$id]),
        default => null,
    };
}

/** Finance team and ED, but never about a person's own request. */
function fap_can_discuss(mysqli $conn, string $type, int $id, int $uid): bool
{
    $s = fap_ensure_schema($conn) && fap_is_member($conn, $uid) ? fap_subject($conn, $type, $id) : null;
    return $s !== null && !fap_is_own($s, $uid);
}

/** @return list<array> comments in order, each with its files and mentioned names */
function fap_comments(mysqli $conn, string $type, int $id): array
{
    $rows = hr_rows($conn, 'SELECT c.*, u.full_name FROM fin_comments c LEFT JOIN users u ON u.user_id = c.user_id WHERE c.subject_type = ? AND c.subject_id = ? ORDER BY c.comment_id', 'si', [$type, $id]);
    if (!$rows) {
        return [];
    }
    $files = [];
    foreach (hr_rows($conn, "SELECT file_id, owner_id, original_name FROM fin_files WHERE kind = 'discussion' AND owner_id IN (" . implode(',', array_map('intval', array_column($rows, 'comment_id'))) . ')') as $f) {
        $files[(int)$f['owner_id']][] = $f;
    }
    $names = array_column(hr_rows($conn, 'SELECT user_id, full_name FROM users WHERE user_id IN (' . (implode(',', array_filter(array_map('intval', explode(',', implode(',', array_column($rows, 'mentions')))))) ?: '0') . ')'), 'full_name', 'user_id');
    foreach ($rows as &$r) {
        $r['files'] = $files[(int)$r['comment_id']] ?? [];
        $r['mentioned'] = array_values(array_filter(array_map(static fn($m) => $names[(int)$m] ?? '', explode(',', (string)$r['mentions']))));
    }
    return $rows;
}

function fap_add_comment(mysqli $conn, int $uid, string $type, int $id, array $post): array
{
    if (!fap_can_discuss($conn, $type, $id, $uid)) {
        return hr_result(false, 'You cannot take part in this discussion.');
    }
    $body = mb_substr(trim((string)($post['body'] ?? '')), 0, 5000);
    if ($body === '') {
        return hr_result(false, 'Write a message first.');
    }
    $subject = fap_subject($conn, $type, $id);
    $members = fap_members($conn);
    unset($members[$uid], $members[(int)$subject['requester_id']], $members[(int)($subject['prepared_by'] ?? 0)]);
    $mentions = array_values(array_filter(array_unique(array_map('intval', (array)($post['mentions'] ?? []))), static fn(int $m): bool => isset($members[$m])));
    $parent = (int)($post['parent_id'] ?? 0);
    if ($parent > 0 && !hr_row($conn, 'SELECT 1 AS x FROM fin_comments WHERE comment_id = ? AND subject_type = ? AND subject_id = ?', 'isi', [$parent, $type, $id])) {
        $parent = 0;
    }
    $moved = [];
    $conn->begin_transaction();
    try {
        $incoming = array_slice(fap_incoming($conn, 'files'), 0, 10);
        $comment = hr_exec($conn, 'INSERT INTO fin_comments (subject_type, subject_id, parent_id, user_id, body, mentions) VALUES (?, ?, NULLIF(?, 0), ?, ?, NULLIF(?, \'\'))', 'siiiss', [$type, $id, $parent, $uid, $body, implode(',', $mentions)]);
        if (!$comment) {
            throw new RuntimeException('comment not saved');
        }
        foreach ($incoming as $f) {
            fap_store($conn, $f, 'discussion', $comment, $uid, $moved);
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        array_map('unlink', $moved);
        if ($e instanceof InvalidArgumentException) {
            return hr_result(false, $e->getMessage());
        }
        error_log('[finance-approvals] comment: ' . $e->getMessage());
        return hr_result(false, 'The message could not be saved. Please try again.');
    }
    // People named, else everyone who has written here and whoever decides next. Never what was said.
    $tell = $mentions;
    if (!$tell) {
        $tell = array_column(hr_rows($conn, 'SELECT DISTINCT user_id FROM fin_comments WHERE subject_type = ? AND subject_id = ?', 'si', [$type, $id]), 'user_id');
        $gate = $type === 'concept' ? null : fap_gate($conn, $type, $id);
        $tell = array_merge($tell, $gate ? array_keys(fap_stage_people($conn, (string)$gate['status'], (int)$gate['requester_id'], (int)$gate['prepared_by'])) : []);
    }
    fap_notify($conn, array_intersect(array_map('intval', $tell), array_keys($members)), 'New internal message: ' . $subject['reference'], 'There is a new message in the internal discussion of ' . $subject['reference'] . '. Open it in the IMS to read it.', 'info', $type, $id, '_talk');
    return hr_result(true, 'Message added.');
}

/* ======================================================================
 | Lists for the Finance and ED pages
 * ==================================================================== */

/** One shape for the three kinds of request. Older purchases and concept notes carry state 'Earlier'. */
function fap_pipeline(mysqli $conn, array $f = []): array
{
    $tables = array_map('strtolower', array_column(($conn->query('SHOW TABLES'))->fetch_all(MYSQLI_NUM), 0));
    $type = (string)($f['type'] ?? '');
    $out = [];
    $dept = 'LEFT JOIN employee_directory ed ON ed.employee_id = (SELECT MAX(e2.employee_id) FROM employee_directory e2 WHERE e2.user_id = %s) LEFT JOIN departments d ON d.department_id = ed.department_id';
    $line = in_array('project_program_budget_lines', $tables, true);
    $lineName = $line ? "COALESCE(CONCAT_WS(' ', NULLIF(b.budget_code, ''), b.activity_name), '')" : "''";
    if ($line) {
        require_once __DIR__ . '/budget-lines.php';
        bva_ensure_schema($conn); // budget_code, procurement_requests.budget_line_id
    }
    if (($type === '' || $type === 'refund') && in_array('fin_refunds', $tables, true)) {
        foreach (hr_rows($conn, "SELECT r.refund_id AS id, r.ref_no AS ref, r.purpose AS title, u.full_name AS requester, r.department AS department, COALESCE(pj.project_name, pg.program_name, '') AS project,
                    CONCAT_WS(' ', NULLIF($lineName, ''), NULLIF(r.cost_centre, '')) AS budget_line, r.currency, r.amount_requested AS amount, r.status, g.status AS stage, g.stage_since AS since, r.submitted_at AS sent, r.amount_paid
                FROM fin_refunds r JOIN fin_gates g ON g.subject_type = 'refund' AND g.subject_id = r.refund_id LEFT JOIN users u ON u.user_id = r.requester_id
                LEFT JOIN projects pj ON r.entity_type = 'Project' AND pj.project_id = r.entity_id LEFT JOIN programs pg ON r.entity_type = 'Program' AND pg.id = r.entity_id
                " . ($line ? 'LEFT JOIN project_program_budget_lines b ON b.budget_line_id = r.budget_line_id' : '') . ' ORDER BY r.submitted_at DESC LIMIT 2000') as $r) {
            $state = in_array($r['status'], ['Part Paid', 'Paid', 'Cancelled'], true) ? $r['status'] : $r['stage'];
            $out[] = ['type' => 'refund', 'state' => $state, 'label' => FAP_LABELS[$state] ?? $state] + $r;
        }
    }
    if (($type === '' || $type === 'purchase') && in_array('procurement_requests', $tables, true)) {
        foreach (hr_rows($conn, "SELECT p.procurement_id AS id, CONCAT('PROC-', LPAD(p.procurement_id, 5, '0')) AS ref, p.title, u.full_name AS requester, COALESCE(p.department, '') AS department, COALESCE(pj.project_name, pg.program_name, '') AS project,
                    " . ($line ? $lineName : "''") . " AS budget_line, 'UGX' AS currency, COALESCE(g.amount, p.estimated_budget) AS amount, p.status, g.status AS stage, COALESCE(g.stage_since, p.updated_at, p.created_at) AS since, p.created_at AS sent
                FROM procurement_requests p LEFT JOIN fin_gates g ON g.subject_type = 'purchase' AND g.subject_id = p.procurement_id LEFT JOIN users u ON u.user_id = p.created_by
                LEFT JOIN projects pj ON pj.project_id = p.project_id LEFT JOIN programs pg ON pg.id = p.program_id " . ($line ? 'LEFT JOIN project_program_budget_lines b ON b.budget_line_id = p.budget_line_id' : '') . "
                WHERE p.status <> 'Draft' ORDER BY p.created_at DESC LIMIT 2000") as $r) {
            $state = $r['stage'] ?? 'Earlier';
            $out[] = ['type' => 'purchase', 'state' => $state, 'label' => $r['stage'] !== null ? FAP_LABELS[$state] : 'Earlier process: ' . $r['status']] + $r;
        }
    }
    if (($type === '' || $type === 'concept') && in_array('activity_event_requests', $tables, true)) {
        require_once __DIR__ . '/activity-requests.php';
        $map = ['Supervisor Review' => 'Department', 'Verification' => 'Accountant', 'Director Approval' => 'Head', 'Finance Review' => 'Executive', 'Approved' => 'Authorized', 'Returned' => 'Returned', 'Rejected' => 'Rejected'];
        foreach (aer_ensure_schema($conn) ? hr_rows($conn, "SELECT r.request_id AS id, r.reference_code AS ref, r.title, u.full_name AS requester, COALESCE(d.department_name, '') AS department, COALESCE(pj.project_name, pg.program_name, '') AS project,
                    r.activity_name AS budget_line, r.currency, r.requested_amount AS amount, r.status, r.flow, r.updated_at AS since, r.created_at AS sent
                FROM activity_event_requests r LEFT JOIN users u ON u.user_id = r.created_by " . sprintf($dept, 'r.created_by') . "
                LEFT JOIN projects pj ON r.entity_type = 'Project' AND pj.project_id = r.entity_id LEFT JOIN programs pg ON r.entity_type = 'Program' AND pg.id = r.entity_id
                ORDER BY r.created_at DESC LIMIT 2000") : [] as $r) {
            $state = (int)$r['flow'] >= 3 ? $map[$r['status']] ?? 'Earlier' : 'Earlier';
            $label = $state === 'Earlier' ? 'Earlier process: ' . $r['status'] : ($state === 'Department' ? 'Department review' : FAP_LABELS[$state]);
            $out[] = ['type' => 'concept', 'state' => $state, 'label' => $label] + $r;
        }
    }
    $q = mb_strtolower(trim((string)($f['q'] ?? '')));
    $has = static fn(string $key, array $r): bool => ($f[$key] ?? '') === '' || mb_stripos((string)$r[$key], (string)$f[$key]) !== false;
    $out = array_values(array_filter($out, static fn(array $r): bool => $has('department', $r) && $has('project', $r) && $has('budget_line', $r)
        && (($f['state'] ?? '') === '' || $r['state'] === $f['state'] || ($f['state'] === 'open' && in_array($r['state'], ['Department', 'Accountant', 'Head', 'Executive'], true)) || ($f['state'] === 'unpaid' && $r['type'] === 'refund' && in_array($r['state'], ['Authorized', 'Part Paid'], true)))
        && (($f['from'] ?? '') === '' || substr((string)$r['sent'], 0, 10) >= $f['from']) && (($f['to'] ?? '') === '' || substr((string)$r['sent'], 0, 10) <= $f['to'])
        && (($f['min'] ?? '') === '' || (float)$r['amount'] >= (float)$f['min']) && (($f['max'] ?? '') === '' || (float)$r['amount'] <= (float)$f['max'])
        && ($q === '' || str_contains(mb_strtolower($r['ref'] . ' ' . $r['title'] . ' ' . $r['requester']), $q))));
    usort($out, static fn(array $a, array $b): int => strcmp((string)$b['sent'], (string)$a['sent']));
    return $out;
}

/** Refunds and purchases this person can decide now (concept notes have their own list). */
function fap_waiting(mysqli $conn, int $uid): array
{
    if (!fap_ensure_schema($conn)) {
        return [];
    }
    $rows = hr_rows($conn, "SELECT g.*, u.full_name AS requester FROM fin_gates g LEFT JOIN users u ON u.user_id = g.requester_id WHERE g.status IN ('Accountant', 'Head', 'Executive') ORDER BY g.stage_since LIMIT 500");
    return array_values(array_filter($rows, static fn(array $g): bool => fap_my_stage($conn, $g, $uid) !== null));
}

/** Totals per currency: "UGX 1,200,000 | USD 50.00". Currencies are never added together. */
function fap_sum(array $rows, string $key = 'amount'): string
{
    $sum = [];
    foreach ($rows as $r) {
        $sum[$r['currency']] = ($sum[$r['currency']] ?? 0) + (fap_cents($r[$key]) ?? 0);
    }
    return implode(' | ', array_map(static fn(string $c, int $v): string => fap_money(fap_decimal($v), $c), array_keys($sum), $sum));
}

/** Steps for the progress line: list of [label, done|now|todo|bad, who, when]. */
function fap_track(array $gate, array $actions): array
{
    $steps = [];
    $current = array_filter($actions, static fn(array $a): bool => (int)$a['version'] === (int)$gate['version']);
    $stopped = in_array($gate['status'], ['Returned', 'Rejected'], true) ? (string)(end($current)['from_status'] ?? '') : '';
    foreach (($gate['subject_type'] === 'purchase' ? ['Department' => ['label' => 'Procurement review']] : []) + FAP_STAGES as $key => $s) {
        $did = null;
        foreach ($current as $a) {
            if ($a['from_status'] === $key && !in_array($a['to_status'], ['Returned', 'Rejected'], true)) {
                $did = $a;
            }
        }
        $steps[] = [$s['label'], $did ? 'done' : ($gate['status'] === $key ? 'now' : ($stopped === $key ? 'bad' : 'todo')), $did['user_name'] ?? '', $did['created_at'] ?? ''];
    }
    return $steps;
}

/* ======================================================================
 | Shared pieces of the pages
 * ==================================================================== */

function fap_badge(string $status): string
{
    return '<span class="badge ' . (FAP_BADGES[$status] ?? 'badge-secondary') . '">' . hr_h(FAP_LABELS[$status] ?? $status) . '</span>';
}

/** The steps as a line of cards. */
function fap_track_html(array $gate, array $actions): string
{
    $word = ['done' => ['Done', '#16a34a', 'fa-circle-check'], 'now' => ['Waiting', '#d97706', 'fa-hourglass-half'], 'bad' => ['Stopped here', '#dc2626', 'fa-circle-xmark'], 'todo' => ['Not yet', '#94a3b8', 'fa-circle']];
    $html = '<ol style="list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(auto-fit,minmax(min(170px,100%),1fr));gap:10px">';
    foreach (fap_track($gate, $actions) as [$label, $state, $who, $when]) {
        $html .= '<li style="border:1px solid var(--border,#e2e8f0);border-top:3px solid ' . $word[$state][1] . ';border-radius:8px;padding:10px 12px"><span class="detail-label">' . hr_h($label) . '</span><br><i class="fas ' . $word[$state][2] . '" style="color:' . $word[$state][1] . '" aria-hidden="true"></i> ' . $word[$state][0]
            . ($who !== '' ? '<div class="cell-muted">' . hr_h($who) . '<br>' . date('j M Y, H:i', (int)strtotime((string)$when)) . '</div>' : '') . '</li>';
    }
    return $html . '</ol>';
}

/** Everything that happened, newest first. Approval and authorisation keep their own words. */
function fap_history_html(array $actions): string
{
    $html = '<div class="table-responsive"><table class="table table-stack"><thead><tr><th>When</th><th>Who</th><th>Acted as</th><th>Action</th><th>Now</th><th>Comment</th></tr></thead><tbody>';
    foreach (array_reverse($actions) as $a) {
        $html .= '<tr><td data-label="When">' . date('j M Y, H:i', (int)strtotime((string)$a['created_at'])) . '</td><td data-label="Who">' . hr_h($a['user_name']) . '</td><td data-label="Acted as">' . hr_h($a['acted_as']) . '</td><td data-label="Action"><strong>' . hr_h($a['action']) . '</strong>'
            . ((int)$a['version'] > 1 ? '<div class="cell-muted">Version ' . (int)$a['version'] . '</div>' : '') . '</td><td data-label="Now">' . hr_h(FAP_LABELS[$a['to_status']] ?? $a['to_status']) . '</td><td data-label="Comment" style="white-space:pre-wrap">' . hr_h($a['comments'] ?? '') . '</td></tr>';
    }
    return $html . '</tbody></table></div>';
}

/** Accept, return or reject. $page receives the post with action=decide. */
function fap_decide_html(array $gate, array $stage, string $page): string
{
    $money = fap_money($gate['amount'], (string)$gate['currency']);
    return '<form method="POST" action="' . hr_h($page) . '">' . csrf_field()
        . '<input type="hidden" name="action" value="decide"><input type="hidden" name="type" value="' . hr_h($gate['subject_type']) . '"><input type="hidden" name="id" value="' . (int)$gate['subject_id'] . '">'
        . '<input type="hidden" name="version" value="' . (int)$gate['version'] . '"><input type="hidden" name="status" value="' . hr_h($gate['status']) . '">'
        . '<p>You are acting as <strong>' . hr_h(FAP_ROLES[$stage['role']]) . '</strong> for ' . hr_h($money) . '.' . ($gate['status'] === 'Executive' ? ' Your authorisation is the last step before money is spent.' : '') . '</p>'
        . '<div class="form-group"><label for="finDecideText">Comment the requester can read</label><textarea class="form-control" id="finDecideText" name="comments" rows="3" maxlength="4000" placeholder="Needed when you return or reject. For example: The taxi receipt of 3 March is missing."></textarea></div>'
        . '<div style="display:flex;flex-wrap:wrap;gap:8px"><button class="btn btn-primary" name="decision" value="accept"><i class="fas fa-check" aria-hidden="true"></i> ' . $stage['verb'] . '</button>'
        . '<button class="btn btn-secondary" name="decision" value="return"><i class="fas fa-rotate-left" aria-hidden="true"></i> Return for changes</button>'
        . '<button class="btn btn-danger" name="decision" value="reject"><i class="fas fa-ban" aria-hidden="true"></i> Reject</button></div></form>';
}

/** Send a list as csv, xlsx or pdf. Text cells can never run as a formula. */
function fap_export(string $format, string $title, string $sub, array $head, array $rows, string $file): never
{
    if ($format === 'pdf') {
        require_once __DIR__ . '/performance-export.php';
        pmx_pdf($title, $sub, $head, array_map(static fn(array $r): array => array_map('strval', $r), $rows), $file);
    }
    if ($format === 'xlsx') {
        require_once __DIR__ . '/performance-export.php';
        $book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $book->getActiveSheet();
        foreach (array_merge([$head], $rows) as $y => $row) {
            foreach (array_values($row) as $x => $v) {
                $cell = PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($x + 1) . ($y + 1);
                is_int($v) || is_float($v) ? $sheet->setCellValue($cell, $v) : $sheet->setCellValueExplicit($cell, (string)$v, PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
        }
        $sheet->getStyle('1:1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        foreach (array_keys($head) as $x) {
            $sheet->getColumnDimension(PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($x + 1))->setAutoSize(true);
        }
        pmx_send($book, $file);
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_-]+/', '-', $file) . '.csv"');
    header('Cache-Control: private, no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    foreach (array_merge([$head], $rows) as $row) {
        ims_fputcsv($out, array_values($row));
    }
    exit;
}

/** The three file types behind three dots (row-actions.js), keeping the filters of the page. Without JavaScript they stay plain links. */
function fap_export_links(string $page, array $query): string
{
    $html = '';
    foreach (['csv' => ['CSV', 'fa-file-csv'], 'xlsx' => ['Excel', 'fa-file-excel'], 'pdf' => ['PDF', 'fa-file-pdf']] as $f => [$label, $icon]) {
        $html .= '<a class="btn btn-secondary btn-sm" href="' . hr_h($page . '?' . http_build_query(['export' => $f] + array_filter($query, static fn($v): bool => $v !== ''))) . '"><i class="fas ' . $icon . '" aria-hidden="true"></i> Export ' . $label . '</a> ';
    }
    return '<span data-row-menu="Export">' . $html . '</span>';
}
