<?php
declare(strict_types=1);

/*
| Management Action Tracker (action-tracker.php): decisions, who carries them
| out and by when. Open > In progress > Done, or Cancelled. A deadline is only
| moved by the person who may assign the action, with a reason; the first
| deadline and every step stay in pm_log (subject_type 'action').
*/

require_once __DIR__ . '/performance.php';

const MA_STATUSES = ['Open' => 'badge-secondary', 'In progress' => 'badge-info', 'Done' => 'badge-success', 'Cancelled' => 'badge-secondary'];
const MA_PRIORITIES = ['High', 'Normal', 'Low'];

function ma_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    if (!pm_ensure_schema($conn)) {
        return $ready = false;
    }
    try {
        $conn->query("CREATE TABLE IF NOT EXISTS pm_actions (
            action_id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(300) NOT NULL,
            details TEXT NULL,
            meeting VARCHAR(200) NOT NULL DEFAULT '',
            decided_on DATE NULL,
            owner_id INT NOT NULL,
            due_date DATE NOT NULL,
            first_due_date DATE NOT NULL,
            priority VARCHAR(10) NOT NULL DEFAULT 'Normal',
            plan_item_id INT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'Open',
            latest_note TEXT NULL,
            created_by INT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL,
            closed_at DATETIME NULL,
            KEY idx_pm_action_owner (owner_id, status),
            KEY idx_pm_action_due (status, due_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('ma_ensure_schema: ' . $e->getMessage());
        return $ready = false;
    }
    return $ready = true;
}

/** Sees and assigns every action. */
function ma_can_manage(): bool
{
    return ims_allowed('performance.actions', ['Administrator', 'Executive Director', 'HR', 'Program Director'], 'Record and follow every management action');
}

/** Others assign actions to the people they supervise. */
function ma_can_assign(mysqli $conn, int $ownerId, int $uid): bool
{
    return ma_can_manage() || ($ownerId !== $uid && mr_supervisor_id($conn, $ownerId) === $uid);
}

function ma_can_read(mysqli $conn, array $a, int $uid): bool
{
    return (int)$a['owner_id'] === $uid || (int)$a['created_by'] === $uid || ma_can_assign($conn, (int)$a['owner_id'], $uid);
}

function ma_action(mysqli $conn, int $id): ?array
{
    return hr_row($conn, 'SELECT a.*, o.full_name AS owner_name, c.full_name AS creator_name, i.title AS item_title, i.code AS item_code
        FROM pm_actions a LEFT JOIN users o ON o.user_id = a.owner_id LEFT JOIN users c ON c.user_id = a.created_by
        LEFT JOIN pm_items i ON i.item_id = a.plan_item_id WHERE a.action_id = ?', 'i', [$id]);
}

function ma_is_open(array $a): bool
{
    return in_array($a['status'], ['Open', 'In progress'], true);
}

function ma_is_overdue(array $a): bool
{
    return ma_is_open($a) && $a['due_date'] < date('Y-m-d');
}

/** Actions this person may read. $show: open | overdue | done | all */
function ma_list(mysqli $conn, int $uid, string $show = 'open', bool $mine = false): array
{
    $where = match ($show) {
        'overdue' => "a.status IN ('Open', 'In progress') AND a.due_date < CURDATE()",
        'done' => "a.status IN ('Done', 'Cancelled')",
        'all' => '1 = 1',
        default => "a.status IN ('Open', 'In progress')",
    };
    [$types, $params] = ['', []];
    if ($mine || !ma_can_manage()) {
        $people = $mine ? [] : mr_reports_of($conn, $uid);
        $people[] = $uid;
        $where .= ' AND (a.owner_id IN (' . implode(',', $people) . ')' . ($mine ? '' : ' OR a.created_by = ?') . ')';
        if (!$mine) {
            [$types, $params] = ['i', [$uid]];
        }
    }
    return hr_rows($conn, "SELECT a.*, o.full_name AS owner_name, i.title AS item_title, i.code AS item_code
        FROM pm_actions a LEFT JOIN users o ON o.user_id = a.owner_id LEFT JOIN pm_items i ON i.item_id = a.plan_item_id
        WHERE $where ORDER BY a.status IN ('Open', 'In progress') DESC, a.due_date, FIELD(a.priority, 'High', 'Normal', 'Low'), a.action_id LIMIT 1000", $types, $params);
}

/** Counts for the dashboards. */
function ma_counts(mysqli $conn, int $year): array
{
    $r = hr_row($conn, "SELECT COALESCE(SUM(status IN ('Open', 'In progress')), 0) AS open, COALESCE(SUM(status IN ('Open', 'In progress') AND due_date < CURDATE()), 0) AS overdue,
        COALESCE(SUM(status = 'Done' AND YEAR(closed_at) = ?), 0) AS done, COALESCE(SUM(status = 'Done' AND YEAR(closed_at) = ? AND DATE(closed_at) <= first_due_date), 0) AS on_time FROM pm_actions", 'ii', [$year, $year]);
    return array_map('intval', $r ?? ['open' => 0, 'overdue' => 0, 'done' => 0, 'on_time' => 0]);
}

function ma_save(mysqli $conn, array $post, int $uid): array
{
    $id = (int)($post['action_id'] ?? 0);
    $old = $id ? ma_action($conn, $id) : null;
    if ($id && !$old) {
        return hr_result(false, 'Action not found.');
    }
    $owner = (int)($post['owner_id'] ?? 0);
    if (!ma_can_assign($conn, $owner, $uid) || ($old && !ma_can_assign($conn, (int)$old['owner_id'], $uid))) {
        return hr_result(false, 'You can only assign actions to the people you supervise.');
    }
    if ($old && !ma_is_open($old)) {
        return hr_result(false, 'This action is closed. Reopen it first.');
    }
    $title = pm_text($post['title'] ?? '', 300);
    $due = pm_clean_date($post['due_date'] ?? '');
    $decided = pm_clean_date($post['decided_on'] ?? '');
    $reason = pm_text($post['reason'] ?? '', 1000);
    $item = (int)($post['plan_item_id'] ?? 0);
    if ($title === '' || !$due || $decided === false) {
        return hr_result(false, 'Give the action, its owner and a valid deadline.');
    }
    if (!in_array($owner, array_map('intval', array_column(hr_staff_users($conn), 'user_id')), true)) {
        return hr_result(false, 'Choose a member of staff as owner.');
    }
    if ($item && !hr_row($conn, 'SELECT 1 AS x FROM pm_items WHERE item_id = ? AND removed_at IS NULL', 'i', [$item])) {
        return hr_result(false, 'That work plan line no longer exists.');
    }
    if ($old && $old['due_date'] !== $due && $reason === '') {
        return hr_result(false, 'Say why the deadline is changed.');
    }
    $priority = in_array($post['priority'] ?? '', MA_PRIORITIES, true) ? (string)$post['priority'] : 'Normal';
    $values = [$title, pm_text($post['details'] ?? '', 5000), pm_text($post['meeting'] ?? '', 200), $decided, $owner, $due, $priority, $item];
    if ($old) {
        $ok = hr_exec($conn, "UPDATE pm_actions SET title = ?, details = NULLIF(?, ''), meeting = ?, decided_on = ?, owner_id = ?, due_date = ?, priority = ?, plan_item_id = NULLIF(?, 0), updated_at = NOW() WHERE action_id = ?", 'ssssissii', [...$values, $id]);
    } else {
        $ok = $id = (int)hr_exec($conn, "INSERT INTO pm_actions (title, details, meeting, decided_on, owner_id, due_date, priority, plan_item_id, first_due_date, created_by) VALUES (?, NULLIF(?, ''), ?, ?, ?, ?, ?, NULLIF(?, 0), ?, ?)", 'ssssissisi', [...$values, $due, $uid]);
    }
    if ($ok === false || !$id) {
        return hr_result(false, 'The action could not be saved.');
    }
    $notes = [];
    if ($old) {
        if ($old['due_date'] !== $due) {
            $notes[] = 'Deadline from ' . pm_date($old['due_date']) . ' to ' . pm_date($due) . ": $reason";
        }
        if ((int)$old['owner_id'] !== $owner) {
            $notes[] = 'Owner was ' . $old['owner_name'];
        }
        if ($old['title'] !== $title) {
            $notes[] = 'Action was: ' . $old['title'];
        }
    }
    pm_log($conn, 'action', $id, $old ? 'Changed' : 'Recorded', implode("\n", $notes), $uid);
    if ($owner !== $uid && (!$old || (int)$old['owner_id'] !== $owner || $old['due_date'] !== $due)) {
        notify_user($owner, $old ? 'Management action changed' : 'Management action for you', $title . ', due ' . pm_date($due) . '.', 'info', $id, 'pm_action');
    }
    return hr_result(true, $old ? 'Action saved.' : 'Action recorded.', ['id' => $id]);
}

/** The owner reports on it; whoever may assign it can also cancel or reopen it. */
function ma_progress(mysqli $conn, int $id, string $status, string $note, int $uid): array
{
    $a = ma_action($conn, $id);
    if (!$a || !ma_can_read($conn, $a, $uid)) {
        return hr_result(false, 'Action not found.');
    }
    $assigner = ma_can_assign($conn, (int)$a['owner_id'], $uid);
    if (!$assigner && (int)$a['owner_id'] !== $uid) {
        return hr_result(false, 'Only the owner can report on this action.');
    }
    $note = pm_text($note, 2000);
    if (!isset(MA_STATUSES[$status]) || ($status === 'Cancelled' && !$assigner) || (!ma_is_open($a) && !$assigner)) {
        return hr_result(false, 'You cannot set that status.');
    }
    if ($note === '') {
        return hr_result(false, $status === 'Done' ? 'Say what was done.' : 'Write a short note.');
    }
    $closed = !in_array($status, ['Open', 'In progress'], true);
    hr_exec($conn, 'UPDATE pm_actions SET status = ?, latest_note = ?, updated_at = NOW(), closed_at = ' . ($closed ? 'COALESCE(closed_at, NOW())' : 'NULL') . ' WHERE action_id = ?', 'ssi', [$status, $note, $id]);
    pm_log($conn, 'action', $id, $status === $a['status'] ? 'Note' : ($closed || ma_is_open($a) ? $status : 'Reopened'), $note, $uid);
    foreach (array_unique([(int)$a['created_by'], (int)$a['owner_id']]) as $person) {
        if ($person !== $uid && $status !== $a['status']) {
            notify_user($person, 'Management action: ' . mb_strtolower($status), $a['title'], $status === 'Done' ? 'success' : 'info', $id, 'pm_action');
        }
    }
    return hr_result(true, 'Saved.');
}
