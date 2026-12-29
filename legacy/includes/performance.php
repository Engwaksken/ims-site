<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Planning and performance (plans.php, weekly-plans.php, kpi-milestones.php,
| team-performance.php)
|--------------------------------------------------------------------------
| One chain, each record picking its parent:
|   strategic Goal > Objective > Indicator
|     > organizational Deliverable > departmental Deliverable
|       > KPI (kpis.plan_item_id) > quarter > month > weekly activity
|
| Weekly activities are My Tasks rows (employee_tasks.pm_week_id). When the
| supervisor approves a weekly report, each result is copied to pm_results,
| which is never edited (a reopened week voids its rows). KPI quarter figures
| come from pm_results, and plans are added up from KPIs by pm_figures().
|
| Weekly report: Draft -> Planned -> Submitted -> Approved
|                                       \-> Returned -> Submitted ...
| Plan:          Draft -> Submitted -> Approved | Returned -> Submitted ...
|
| An approved plan item, KPI or monthly milestone is only changed by a request
| (pm_changes) that the approver accepts; old and new values are kept there.
|
| Supervision is employee_directory.supervisor_id, as in Leave, Appraisals and
| Monthly Reports. The Executive Director's KPIs and weeks stay private to
| the Board Chair (kpi-privacy.php) and are never part of pm_figures().
*/

require_once __DIR__ . '/task-reminders.php';
require_once __DIR__ . '/task-schedule.php';
require_once __DIR__ . '/hr.php';
require_once __DIR__ . '/monthly-reports.php'; // mr_supervisor_id, mr_reports_of
require_once __DIR__ . '/kpi-privacy.php';
require_once __DIR__ . '/departments.php';

const PM_PLAN_TYPES = [
    'Strategic'      => 'Strategic Plan',
    'Organizational' => 'Organizational Work Plan',
    'Departmental'   => 'Departmental Work Plan',
];
const PM_STATUS_BADGES = [
    'Draft' => 'badge-secondary', 'Planned' => 'badge-info', 'Submitted' => 'badge-warning', 'Returned' => 'badge-danger',
    'Approved' => 'badge-success', 'Pending' => 'badge-warning', 'Declined' => 'badge-danger',
];
/** How a record counts towards the one above it. */
const PM_LINK_MODES = [
    'add'     => 'Adds to its number (same unit)',
    'percent' => 'Counts by its percentage achieved',
    'support' => 'Supporting work only (not counted)',
];
const PM_MONTHS = [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
/** Weekly deadlines, as times relative to the Monday of the week. */
const PM_PLAN_DUE = '+10 hours';                 // Monday 10:00
const PM_REPORT_DUE = '+4 days +17 hours';       // Friday 17:00
const PM_REVIEW_DUE = '+8 days +17 hours';       // Tuesday 17:00 of the next week
const PM_WEEKS_BACK = 8;                         // how late a week can still be written
const PM_MAX_ACTIVITIES = 40;

/* ======================================================================
 | Schema
 * ==================================================================== */

function pm_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $end = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $tables = [
        "CREATE TABLE IF NOT EXISTS pm_plans (
            plan_id INT AUTO_INCREMENT PRIMARY KEY,
            plan_type VARCHAR(20) NOT NULL,
            slot VARCHAR(60) NOT NULL,
            title VARCHAR(200) NOT NULL,
            start_year SMALLINT NOT NULL,
            end_year SMALLINT NOT NULL,
            department_id INT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'Draft',
            created_by INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            submitted_by INT NULL,
            submitted_at DATETIME NULL,
            reviewed_by INT NULL,
            reviewed_at DATETIME NULL,
            review_comment TEXT NULL,
            UNIQUE KEY uq_pm_plan_slot (slot),
            KEY idx_pm_plan_type (plan_type, start_year)
        )$end",
        "CREATE TABLE IF NOT EXISTS pm_items (
            item_id INT AUTO_INCREMENT PRIMARY KEY,
            plan_id INT NOT NULL,
            parent_id INT NULL,
            kind VARCHAR(20) NOT NULL,
            code VARCHAR(40) NOT NULL DEFAULT '',
            title VARCHAR(300) NOT NULL,
            description TEXT NULL,
            unit VARCHAR(50) NOT NULL DEFAULT '',
            baseline DECIMAL(18,2) NULL,
            target DECIMAL(18,2) NULL,
            start_date DATE NULL,
            due_date DATE NULL,
            budget DECIMAL(18,2) NULL,
            currency CHAR(3) NOT NULL DEFAULT 'UGX',
            responsible_user_id INT NULL,
            department_id INT NULL,
            weight DECIMAL(7,2) NOT NULL DEFAULT 1,
            link_mode VARCHAR(10) NOT NULL DEFAULT 'percent',
            removed_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_pm_item_plan (plan_id, removed_at),
            KEY idx_pm_item_parent (parent_id),
            KEY idx_pm_item_due (due_date, responsible_user_id)
        )$end",
        "CREATE TABLE IF NOT EXISTS pm_item_targets (
            item_id INT NOT NULL,
            year SMALLINT NOT NULL,
            target DECIMAL(18,2) NOT NULL,
            PRIMARY KEY (item_id, year)
        )$end",
        // Progress typed in by the responsible person, for items nothing is linked to. Every entry is kept.
        "CREATE TABLE IF NOT EXISTS pm_item_updates (
            update_id INT AUTO_INCREMENT PRIMARY KEY,
            item_id INT NOT NULL,
            year SMALLINT NOT NULL,
            actual DECIMAL(18,2) NOT NULL,
            note TEXT NULL,
            user_id INT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_pm_update (item_id, year)
        )$end",
        "CREATE TABLE IF NOT EXISTS pm_milestones (
            kpi_id INT NOT NULL,
            month TINYINT NOT NULL,
            target DECIMAL(18,2) NULL,
            deliverable VARCHAR(500) NOT NULL DEFAULT '',
            PRIMARY KEY (kpi_id, month)
        )$end",
        "CREATE TABLE IF NOT EXISTS pm_weeks (
            week_id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            week_start DATE NOT NULL,
            supervisor_id INT NULL,
            department_id INT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'Draft',
            planned_at DATETIME NULL,
            submitted_at DATETIME NULL,
            challenges TEXT NULL,
            solutions TEXT NULL,
            support_needed TEXT NULL,
            reviewed_by INT NULL,
            reviewed_at DATETIME NULL,
            review_comment TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_pm_week (user_id, week_start),
            KEY idx_pm_week_sup (supervisor_id, status),
            KEY idx_pm_week_start (week_start, status)
        )$end",
        "CREATE TABLE IF NOT EXISTS pm_results (
            result_id INT AUTO_INCREMENT PRIMARY KEY,
            kpi_id INT NOT NULL,
            kind VARCHAR(10) NOT NULL DEFAULT 'Weekly',
            week_id INT NULL,
            task_id INT NULL,
            user_id INT NOT NULL,
            department_id INT NULL,
            supervisor_id INT NULL,
            kpi_title VARCHAR(300) NOT NULL,
            activity VARCHAR(300) NOT NULL DEFAULT '',
            result_date DATE NOT NULL,
            value DECIMAL(18,2) NOT NULL,
            note TEXT NULL,
            approved_by INT NULL,
            approved_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            voided_at DATETIME NULL,
            void_reason VARCHAR(500) NULL,
            KEY idx_pm_result_kpi (kpi_id, voided_at, result_date),
            KEY idx_pm_result_week (week_id)
        )$end",
        "CREATE TABLE IF NOT EXISTS pm_evidence (
            evidence_id INT AUTO_INCREMENT PRIMARY KEY,
            week_id INT NOT NULL,
            task_id INT NULL,
            original_name VARCHAR(255) NOT NULL,
            stored_name VARCHAR(120) NOT NULL,
            mime_type VARCHAR(120) NOT NULL,
            file_size INT UNSIGNED NOT NULL DEFAULT 0,
            uploaded_by INT NOT NULL,
            uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_pm_evidence_week (week_id)
        )$end",
        "CREATE TABLE IF NOT EXISTS pm_changes (
            change_id INT AUTO_INCREMENT PRIMARY KEY,
            subject_type VARCHAR(10) NOT NULL,
            subject_id INT NOT NULL,
            plan_id INT NULL,
            owner_id INT NULL,
            action VARCHAR(10) NOT NULL DEFAULT 'edit',
            subject_title VARCHAR(300) NOT NULL,
            changes_json MEDIUMTEXT NOT NULL,
            reason TEXT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'Pending',
            requested_by INT NOT NULL,
            requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            decided_by INT NULL,
            decided_at DATETIME NULL,
            decision_note TEXT NULL,
            KEY idx_pm_change_status (status, subject_type),
            KEY idx_pm_change_subject (subject_type, subject_id)
        )$end",
        "CREATE TABLE IF NOT EXISTS pm_log (
            log_id INT AUTO_INCREMENT PRIMARY KEY,
            subject_type VARCHAR(10) NOT NULL,
            subject_id INT NOT NULL,
            action VARCHAR(60) NOT NULL,
            note TEXT NULL,
            actor_id INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_pm_log (subject_type, subject_id)
        )$end",
        "CREATE TABLE IF NOT EXISTS pm_reminders (
            user_id INT NOT NULL,
            reminder_key VARCHAR(80) NOT NULL,
            sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, reminder_key)
        )$end",
    ];
    $columns = [
        'kpis' => [
            'plan_item_id' => 'INT NULL',
            'link_mode' => "VARCHAR(10) NOT NULL DEFAULT 'percent'",
        ],
        'employee_tasks' => [
            'pm_week_id' => 'INT NULL',
            'planned_hours' => 'DECIMAL(6,2) NULL',
            'actual_hours' => 'DECIMAL(6,2) NULL',
            'expected_deliverable' => 'VARCHAR(500) NULL',
            'result_value' => 'DECIMAL(18,2) NULL',
            'result_note' => 'TEXT NULL',
            'evidence_link' => 'VARCHAR(500) NULL',
            'unplanned' => 'TINYINT(1) NOT NULL DEFAULT 0',
        ],
    ];
    try {
        foreach ($tables as $sql) {
            $conn->query($sql);
        }
        foreach ($columns as $table => $wanted) {
            $have = array_column(hr_rows($conn, 'SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', 's', [$table]), 'c');
            if (!$have) {
                error_log("pm_ensure_schema: table $table is missing");
                return $ready = false;
            }
            foreach (array_diff_key($wanted, array_flip($have)) as $column => $definition) {
                $conn->query("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
            }
            if ($table === 'employee_tasks' && !in_array('pm_week_id', $have, true)) {
                $conn->query('CREATE INDEX idx_employee_tasks_pm_week ON employee_tasks (pm_week_id)');
            }
        }
    } catch (Throwable $e) {
        error_log('pm_ensure_schema: ' . $e->getMessage());
        return $ready = false;
    }
    return $ready = task_dates_ready($conn);
}

/* ======================================================================
 | Small helpers
 * ==================================================================== */

function pm_log(mysqli $conn, string $type, int $id, string $action, string $note, int $actor): void
{
    hr_exec($conn, "INSERT INTO pm_log (subject_type, subject_id, action, note, actor_id) VALUES (?, ?, ?, NULLIF(?, ''), NULLIF(?, 0))", 'sissi', [$type, $id, $action, $note, $actor]);
}

function pm_history(mysqli $conn, string $type, int $id): array
{
    return hr_rows($conn, 'SELECT l.*, u.full_name AS actor_name FROM pm_log l LEFT JOIN users u ON u.user_id = l.actor_id WHERE l.subject_type = ? AND l.subject_id = ? ORDER BY l.log_id DESC', 'si', [$type, $id]);
}

function pm_badge(string $status): string
{
    return '<span class="badge ' . (PM_STATUS_BADGES[$status] ?? 'badge-secondary') . '">' . hr_h($status) . '</span>';
}

/** 1500.00 -> 1,500 and 12.50 -> 12.5; empty -> '-' */
function pm_num(mixed $v): string
{
    if ($v === null || $v === '') {
        return '-';
    }
    $s = number_format((float)$v, 2);
    return rtrim(rtrim($s, '0'), '.');
}

function pm_date(?string $d): string
{
    return $d ? date('j M Y', (int)strtotime($d)) : '-';
}

/** Posted number: null when empty, false when it is not a number. */
function pm_number(mixed $v): float|null|false
{
    $v = str_replace([',', ' '], '', trim(is_scalar($v) ? (string)$v : ''));
    if ($v === '') {
        return null;
    }
    return is_numeric($v) && abs((float)$v) < 1e15 ? round((float)$v, 2) : false;
}

function pm_clean_date(mixed $v): string|null|false
{
    $v = trim(is_scalar($v) ? (string)$v : '');
    if ($v === '') {
        return null;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : false;
}

function pm_text(mixed $v, int $max): string
{
    return mb_substr(trim(str_replace("\0", '', is_scalar($v) ? (string)$v : '')), 0, $max);
}

/** Progress bar with its figure, or "No results yet" (a missing figure is never shown as 0). */
function pm_meter(?float $pct): string
{
    if ($pct === null) {
        return '<span class="cell-muted">No results yet</span>';
    }
    // Against the whole year, so a low figure early on is not marked as bad.
    $tone = $pct >= 100 ? ' tone-green' : '';
    return '<strong>' . pm_num(round($pct, 1)) . '%</strong><div class="meter" aria-hidden="true"><div class="meter-fill' . $tone . '" style="width:' . max(0, min(100, $pct)) . '%"></div></div>';
}

/* ======================================================================
 | People and access
 * ==================================================================== */

/** Departments this person heads. */
function pm_headed(mysqli $conn, int $uid): array
{
    static $cache = [];
    if (!isset($cache[$uid])) {
        dept_ensure_schema($conn);
        $cache[$uid] = array_map('intval', array_column(hr_rows($conn, 'SELECT department_id FROM departments WHERE head_user_id = ?', 'i', [$uid]), 'department_id'));
    }
    return $cache[$uid];
}

/** HR administers the whole process. */
function pm_can_manage(): bool
{
    return ims_allowed('performance.manage', ['Administrator', 'HR'], 'Administer planning and performance for all staff');
}

/** Sees every plan and its progress, without staff names, reports or approvals (PM / Team Lead). */
function pm_can_monitor(): bool
{
    return pm_can_manage() || ims_allowed('performance.monitor', ['Executive Director', 'Program Director', 'Program Manager'], 'Monitor all work plans (no staff reports or approvals)');
}

function pm_can_edit_plan(mysqli $conn, array $plan, int $uid): bool
{
    return match ($plan['plan_type']) {
        'Strategic' => ims_allowed('performance.strategic_edit', ['Administrator', 'Executive Director'], 'Write the strategic plan'),
        'Organizational' => ims_allowed('performance.org_edit', ['Administrator', 'Executive Director', 'HR'], 'Write the organizational work plan'),
        default => pm_can_manage() || in_array((int)$plan['department_id'], pm_headed($conn, $uid), true),
    };
}

/** Strategic plan: Board Chair. Work plans: Executive Director. */
function pm_can_approve_plan(string $type): bool
{
    return $type === 'Strategic'
        ? kpi_is_board_chair() || ims_allowed('performance.approve_strategic', [BOARD_CHAIR_ROLE], 'Approve the strategic plan and changes to it')
        : ims_allowed('performance.approve_plans', ['Executive Director'], 'Approve organizational and departmental work plans and changes to them');
}

function pm_can_view_plan(mysqli $conn, array $plan, int $uid): bool
{
    if (pm_can_edit_plan($conn, $plan, $uid) || pm_can_approve_plan((string)$plan['plan_type']) || pm_can_monitor()) {
        return true;
    }
    return $plan['status'] === 'Approved' && !kpi_is_board_chair()
        && ($plan['plan_type'] !== 'Departmental' || dept_of_user($conn, $uid) === (int)$plan['department_id']);
}

/** People told that a plan or a change to it is waiting. */
function pm_plan_approvers(mysqli $conn, string $type): array
{
    return $type === 'Strategic' ? board_chairs($conn) : hr_users_with_base_role($conn, 'Executive Director');
}

/** Who decides on this person's KPIs: their supervisor, with HR as backup; the Board Chair for the Executive Director. */
function pm_can_approve_kpi(mysqli $conn, int $ownerId, int $uid): bool
{
    if ($ownerId === $uid) {
        return ims_allowed('kpis.approve_own', ['Administrator'], 'Approve or reject their own KPI') && !kpi_is_private($conn, $ownerId);
    }
    if (kpi_is_private($conn, $ownerId)) {
        return kpi_is_board_chair();
    }
    return mr_supervisor_id($conn, $ownerId) === $uid || pm_can_backup_kpis();
}

function pm_can_backup_kpis(): bool
{
    return ims_allowed('kpis.approve_backup', ['Administrator', 'HR'], 'Approve or reject any KPI in place of the supervisor');
}

/** May read this person's KPIs and weekly reports. */
function pm_can_read_person(mysqli $conn, int $ownerId, int $uid): bool
{
    if ($ownerId === $uid) {
        return true;
    }
    if (kpi_is_private($conn, $ownerId)) {
        return kpi_is_board_chair();
    }
    return mr_supervisor_id($conn, $ownerId) === $uid || pm_can_manage();
}

/** People to ask for a decision on this person's work. */
function pm_reviewers_of(mysqli $conn, int $ownerId): array
{
    if (kpi_is_private($conn, $ownerId)) {
        return array_map('intval', array_column(board_chairs($conn), 'user_id'));
    }
    $supervisor = mr_supervisor_id($conn, $ownerId);
    return $supervisor > 0 && $supervisor !== $ownerId
        ? [$supervisor]
        : array_map('intval', array_column(hr_users_with_base_role($conn, 'HR'), 'user_id'));
}

/* ======================================================================
 | Plans
 * ==================================================================== */

function pm_plan(mysqli $conn, int $id): ?array
{
    return $id > 0 ? hr_row($conn, 'SELECT p.*, d.department_name, u.full_name AS submitted_name, r.full_name AS reviewer_name
        FROM pm_plans p LEFT JOIN departments d ON d.department_id = p.department_id
        LEFT JOIN users u ON u.user_id = p.submitted_by LEFT JOIN users r ON r.user_id = p.reviewed_by WHERE p.plan_id = ?', 'i', [$id]) : null;
}

function pm_plans(mysqli $conn, string $type, ?int $year = null): array
{
    return hr_rows($conn, 'SELECT p.*, d.department_name, (SELECT COUNT(*) FROM pm_items i WHERE i.plan_id = p.plan_id AND i.removed_at IS NULL) AS item_count
        FROM pm_plans p LEFT JOIN departments d ON d.department_id = p.department_id
        WHERE p.plan_type = ? AND (? = 0 OR ? BETWEEN p.start_year AND p.end_year) ORDER BY p.start_year DESC, d.department_name', 'sii', [$type, (int)$year, (int)$year]);
}

function pm_item(mysqli $conn, int $id): ?array
{
    return $id > 0 ? hr_row($conn, 'SELECT * FROM pm_items WHERE item_id = ?', 'i', [$id]) : null;
}

function pm_items(mysqli $conn, int $planId): array
{
    $rows = hr_rows($conn, 'SELECT i.*, u.full_name AS responsible_name, d.department_name, pi.title AS parent_title, pi.code AS parent_code, pi.unit AS parent_unit
        FROM pm_items i LEFT JOIN users u ON u.user_id = i.responsible_user_id LEFT JOIN departments d ON d.department_id = i.department_id
        LEFT JOIN pm_items pi ON pi.item_id = i.parent_id
        WHERE i.plan_id = ? AND i.removed_at IS NULL ORDER BY i.code = \'\', LENGTH(i.code), i.code, i.item_id', 'i', [$planId]);
    $targets = [];
    foreach (hr_rows($conn, 'SELECT t.* FROM pm_item_targets t JOIN pm_items i ON i.item_id = t.item_id WHERE i.plan_id = ? ORDER BY t.year', 'i', [$planId]) as $t) {
        $targets[(int)$t['item_id']][(int)$t['year']] = (float)$t['target'];
    }
    $out = [];
    foreach ($rows as $r) {
        $r['year_targets'] = $targets[(int)$r['item_id']] ?? [];
        $out[(int)$r['item_id']] = $r;
    }
    return $out;
}

/** Items in reading order (strategic: goal, its objectives, their indicators), each with 'depth'. */
function pm_ordered(array $items): array
{
    $children = [];
    foreach ($items as $id => $i) {
        $parent = isset($items[(int)$i['parent_id']]) ? (int)$i['parent_id'] : 0;
        $children[$parent][] = $id;
    }
    $out = [];
    $walk = static function (int $parent, int $depth) use (&$walk, &$out, $children, $items): void {
        foreach ($children[$parent] ?? [] as $id) {
            if (!isset($out[$id])) {
                $out[$id] = $items[$id] + ['depth' => $depth];
                $walk($id, $depth + 1);
            }
        }
    };
    $walk(0, 0);
    return $out;
}

/** Items a deliverable of $plan may support: item_id => row. Only approved plans. */
function pm_parent_options(mysqli $conn, array $plan): array
{
    [$type, $kinds] = $plan['plan_type'] === 'Organizational' ? ['Strategic', "'Objective','Indicator'"] : ['Organizational', "'Deliverable'"];
    if ($plan['plan_type'] === 'Strategic') {
        return [];
    }
    $out = [];
    foreach (hr_rows($conn, "SELECT i.*, p.title AS plan_title FROM pm_items i JOIN pm_plans p ON p.plan_id = i.plan_id
        WHERE p.plan_type = ? AND p.status = 'Approved' AND ? BETWEEN p.start_year AND p.end_year AND i.removed_at IS NULL AND i.kind IN ($kinds)
        ORDER BY LENGTH(i.code), i.code, i.item_id", 'si', [$type, (int)$plan['start_year']]) as $r) {
        $out[(int)$r['item_id']] = $r;
    }
    return $out;
}

/** What a KPI may support in $year: approved deliverables of the department, then strategic objectives. */
function pm_kpi_link_options(mysqli $conn, int $departmentId, int $year): array
{
    $out = [];
    foreach (hr_rows($conn, "SELECT i.item_id, i.code, i.title, i.unit, i.kind FROM pm_items i JOIN pm_plans p ON p.plan_id = i.plan_id
        WHERE p.status = 'Approved' AND i.removed_at IS NULL AND ? BETWEEN p.start_year AND p.end_year
          AND ((p.plan_type = 'Departmental' AND p.department_id = ?) OR (p.plan_type = 'Strategic' AND i.kind = 'Objective'))
        ORDER BY p.plan_type, LENGTH(i.code), i.code, i.item_id", 'ii', [$year, $departmentId]) as $r) {
        $out[(int)$r['item_id']] = $r;
    }
    return $out;
}

function pm_item_label(array $i): string
{
    return trim(($i['code'] !== '' ? $i['code'] . ' ' : '') . $i['title']);
}

/** From an item up to its strategic goal: [['level' => 'Departmental Work Plan', 'label' => ...], ...], nearest first. */
function pm_chain(mysqli $conn, ?int $itemId): array
{
    $out = [];
    for ($n = 0; $itemId && $n < 8; $n++) {
        $i = hr_row($conn, 'SELECT i.item_id, i.parent_id, i.kind, i.code, i.title, p.plan_type FROM pm_items i JOIN pm_plans p ON p.plan_id = i.plan_id WHERE i.item_id = ?', 'i', [$itemId]);
        if (!$i) {
            break;
        }
        $out[] = ['level' => $i['plan_type'] === 'Strategic' ? 'Strategic ' . strtolower($i['kind']) : PM_PLAN_TYPES[$i['plan_type']], 'label' => pm_item_label($i)];
        $itemId = (int)$i['parent_id'];
    }
    return $out;
}

function pm_create_plan(mysqli $conn, array $post, int $uid): array
{
    $type = (string)($post['plan_type'] ?? '');
    $start = (int)($post['start_year'] ?? 0);
    $end = $type === 'Strategic' ? (int)($post['end_year'] ?? 0) : $start;
    $dept = $type === 'Departmental' ? (int)($post['department_id'] ?? 0) : 0;
    if (!isset(PM_PLAN_TYPES[$type]) || $start < 2020 || $start > (int)date('Y') + 5 || $end < $start || $end > $start + 9) {
        return hr_result(false, 'Choose valid years for the plan.');
    }
    $deptName = $dept > 0 ? (string)(dept_get($conn, $dept)['department_name'] ?? '') : '';
    if ($type === 'Departmental' && $deptName === '') {
        return hr_result(false, 'Choose the department.');
    }
    if (!pm_can_edit_plan($conn, ['plan_type' => $type, 'department_id' => $dept], $uid)) {
        return hr_result(false, 'You cannot write this plan.');
    }
    if ($type === 'Strategic' && hr_row($conn, "SELECT 1 AS x FROM pm_plans WHERE plan_type = 'Strategic' AND start_year <= ? AND end_year >= ?", 'ii', [$end, $start])) {
        return hr_result(false, 'There is already a strategic plan for some of these years.');
    }
    $slot = strtolower($type) . ':' . $dept . ':' . $start;
    $old = hr_row($conn, 'SELECT plan_id FROM pm_plans WHERE slot = ?', 's', [$slot]);
    if ($old) {
        return hr_result(true, 'This plan already exists.', ['id' => (int)$old['plan_id']]);
    }
    $title = pm_text($post['title'] ?? '', 200) ?: ($type === 'Strategic' ? "Strategic Plan $start to $end" : ($type === 'Organizational' ? "Organizational Work Plan $start" : "$deptName Work Plan $start"));
    $id = hr_exec($conn, 'INSERT INTO pm_plans (plan_type, slot, title, start_year, end_year, department_id, created_by) VALUES (?, ?, ?, ?, ?, NULLIF(?, 0), ?)', 'sssiiii', [$type, $slot, $title, $start, $end, $dept, $uid]);
    if (!$id) {
        return hr_result(false, 'The plan could not be created.');
    }
    pm_log($conn, 'plan', $id, 'Created', '', $uid);
    return hr_result(true, 'Plan created. Now add its content.', ['id' => $id]);
}

/** Fields of an item that people edit: column => label. */
const PM_ITEM_FIELDS = [
    'code' => 'Code', 'title' => 'Title', 'description' => 'Description', 'parent_id' => 'Supports', 'unit' => 'Measured in', 'baseline' => 'Baseline',
    'target' => 'Target', 'start_date' => 'Start', 'due_date' => 'Deadline', 'budget' => 'Budget', 'currency' => 'Currency',
    'responsible_user_id' => 'Responsible person', 'department_id' => 'Responsible department', 'weight' => 'Weight', 'link_mode' => 'How it counts',
];

/** Validates a posted item. Returns [values, year targets, errors]. */
function pm_item_input(mysqli $conn, array $plan, array $post, int $itemId): array
{
    $strategic = $plan['plan_type'] === 'Strategic';
    $kind = $strategic ? (string)($post['kind'] ?? '') : 'Deliverable';
    $errors = [];
    if ($strategic && !in_array($kind, ['Goal', 'Objective', 'Indicator'], true)) {
        $errors[] = 'choose goal, objective or indicator';
    }
    $v = [
        'code' => pm_text($post['code'] ?? '', 40),
        'title' => pm_text($post['title'] ?? '', 300),
        'description' => pm_text($post['description'] ?? '', 5000),
        'parent_id' => (int)($post['parent_id'] ?? 0) ?: null,
        'unit' => pm_text($post['unit'] ?? '', 50),
        'start_date' => pm_clean_date($post['start_date'] ?? ''),
        'due_date' => pm_clean_date($post['due_date'] ?? ''),
        'currency' => preg_match('/^[A-Z]{3}$/', (string)($post['currency'] ?? '')) ? (string)$post['currency'] : 'UGX',
        'responsible_user_id' => (int)($post['responsible_user_id'] ?? 0) ?: null,
        'department_id' => $plan['plan_type'] === 'Departmental' ? (int)$plan['department_id'] : ((int)($post['department_id'] ?? 0) ?: null),
        'link_mode' => isset(PM_LINK_MODES[$post['link_mode'] ?? '']) && !in_array($kind, ['Goal', 'Objective', 'Indicator'], true) ? (string)$post['link_mode'] : 'percent',
    ];
    foreach (['baseline' => 'the baseline', 'target' => 'the target', 'budget' => 'the budget', 'weight' => 'the weight'] as $f => $label) {
        $v[$f] = pm_number($post[$f] ?? '');
        if ($v[$f] === false || ($v[$f] !== null && $v[$f] < 0)) {
            $errors[] = $label . ' must be a number, 0 or more';
        }
    }
    $v['weight'] = $v['weight'] === null || $v['weight'] === false ? 1.0 : $v['weight'];
    if ($v['weight'] > 1000) {
        $errors[] = 'the weight is too large';
    }
    if ($v['title'] === '') {
        $errors[] = 'enter a title';
    }
    if ($v['start_date'] === false || $v['due_date'] === false) {
        $errors[] = 'use valid dates';
    } elseif ($v['start_date'] && $v['due_date'] && $v['due_date'] < $v['start_date']) {
        $errors[] = 'the deadline is before the start';
    }
    if ($v['responsible_user_id'] && !in_array($v['responsible_user_id'], array_map('intval', array_column(hr_staff_users($conn), 'user_id')), true)) {
        $errors[] = 'choose an active staff member as responsible person';
    }
    if ($v['department_id'] && !dept_get($conn, $v['department_id'])) {
        $errors[] = 'choose an existing department';
    }

    $parent = $v['parent_id'] ? pm_item($conn, $v['parent_id']) : null;
    if ($strategic) {
        $needs = ['Goal' => null, 'Objective' => 'Goal', 'Indicator' => 'Objective'][$kind] ?? null;
        if ($needs === null) {
            $v['parent_id'] = null;
        } elseif (!$parent || $parent['kind'] !== $needs || (int)$parent['plan_id'] !== (int)$plan['plan_id'] || $parent['removed_at']) {
            $errors[] = 'choose the ' . strtolower($needs) . ' it belongs to';
        }
    } elseif ($v['parent_id'] && !isset(pm_parent_options($conn, $plan)[$v['parent_id']])) {
        $errors[] = 'choose what it supports from the list';
    }
    if ($v['link_mode'] === 'add') {
        if (!$v['parent_id'] || !$parent) {
            $errors[] = 'choose what it supports before adding to its number';
        } elseif ($v['unit'] === '' || mb_strtolower($v['unit']) !== mb_strtolower((string)$parent['unit'])) {
            $errors[] = 'it can only add to a number measured in the same unit (' . ($parent['unit'] !== '' ? $parent['unit'] : 'none set') . '); use its percentage instead';
        }
    }

    $years = [];
    if ($kind === 'Indicator') {
        for ($y = (int)$plan['start_year']; $y <= (int)$plan['end_year']; $y++) {
            $t = pm_number(((array)($post['year_target'] ?? []))[$y] ?? '');
            if ($t === false || ($t !== null && $t < 0)) {
                $errors[] = "the $y target must be a number";
            } elseif ($t !== null) {
                $years[$y] = $t;
            }
        }
    }
    $v['kind'] = $kind;
    return [$v, $years, $errors];
}

function pm_store_item(mysqli $conn, int $planId, int $itemId, array $v, ?array $years): int
{
    if ($itemId > 0) {
        $set = array_intersect_key($v, PM_ITEM_FIELDS);
        if ($set) {
            hr_exec($conn, 'UPDATE pm_items SET ' . implode(', ', array_map(fn($c) => "`$c` = ?", array_keys($set))) . ' WHERE item_id = ?', str_repeat('s', count($set)) . 'i', array_merge(array_values($set), [$itemId]));
        }
    } else {
        $set = array_intersect_key($v, PM_ITEM_FIELDS + ['kind' => 1]) + ['plan_id' => $planId];
        $itemId = (int)hr_exec($conn, 'INSERT INTO pm_items (`' . implode('`, `', array_keys($set)) . '`) VALUES (' . implode(', ', array_fill(0, count($set), '?')) . ')', str_repeat('s', count($set)), array_values($set));
    }
    if ($years !== null && $itemId > 0) {
        hr_exec($conn, 'DELETE FROM pm_item_targets WHERE item_id = ?', 'i', [$itemId]);
        foreach ($years as $y => $t) {
            hr_exec($conn, 'INSERT INTO pm_item_targets (item_id, year, target) VALUES (?, ?, ?)', 'iid', [$itemId, $y, $t]);
        }
    }
    return $itemId;
}

/** Add or change an item. In an approved plan this files a change request instead. */
function pm_save_item(mysqli $conn, array $post, int $uid): array
{
    $plan = pm_plan($conn, (int)($post['plan_id'] ?? 0));
    $itemId = (int)($post['item_id'] ?? 0);
    $item = $itemId > 0 ? pm_item($conn, $itemId) : null;
    if (!$plan || !pm_can_edit_plan($conn, $plan, $uid) || ($itemId > 0 && (!$item || (int)$item['plan_id'] !== (int)$plan['plan_id'] || $item['removed_at']))) {
        return hr_result(false, 'You cannot change this plan.');
    }
    if ($plan['status'] === 'Submitted') {
        return hr_result(false, 'This plan is waiting for approval and cannot be changed now.');
    }
    if ($item) {
        $post['kind'] = $item['kind'];
    }
    [$v, $years, $errors] = pm_item_input($conn, $plan, $post, $itemId);
    if ($errors) {
        return hr_result(false, 'Not saved: ' . implode('; ', array_unique($errors)) . '.');
    }
    if ($plan['status'] !== 'Approved') {
        return pm_store_item($conn, (int)$plan['plan_id'], $itemId, $v, $v['kind'] === 'Indicator' ? $years : null) > 0
            ? hr_result(true, $item ? 'Saved.' : $v['kind'] . ' added.') : hr_result(false, 'It could not be saved.');
    }

    // Approved plan: ask for the change.
    $reason = pm_text($post['reason'] ?? '', 2000);
    if ($reason === '') {
        return hr_result(false, 'This plan is approved, so say why it needs to change.');
    }
    $changes = [];
    if ($item) {
        foreach (PM_ITEM_FIELDS as $f => $label) {
            $old = $item[$f];
            $same = is_float($v[$f]) || in_array($f, ['baseline', 'target', 'budget', 'weight'], true)
                ? ($old === null ? $v[$f] === null : $v[$f] !== null && abs((float)$old - (float)$v[$f]) < 0.005)
                : (string)$old === (string)$v[$f];
            if (!$same) {
                $changes[$f] = ['old' => $old, 'new' => $v[$f]];
            }
        }
        if ($item['kind'] === 'Indicator') {
            $oldYears = [];
            foreach (hr_rows($conn, 'SELECT year, target FROM pm_item_targets WHERE item_id = ? ORDER BY year', 'i', [$itemId]) as $r) {
                $oldYears[(int)$r['year']] = (float)$r['target'];
            }
            if ($oldYears != $years) {
                $changes['years'] = ['old' => $oldYears, 'new' => $years];
            }
        }
        if (!$changes) {
            return hr_result(false, 'Nothing was changed.');
        }
    } else {
        foreach ($v as $f => $value) {
            $changes[$f] = ['old' => null, 'new' => $value];
        }
        $changes['years'] = ['old' => [], 'new' => $years];
    }
    return pm_request_change($conn, 'item', $itemId, $item ? 'edit' : 'add', $item ? pm_item_label($item) : $v['title'], $changes, $reason, $uid, $plan);
}

function pm_remove_item(mysqli $conn, array $post, int $uid): array
{
    $item = pm_item($conn, (int)($post['item_id'] ?? 0));
    $plan = $item ? pm_plan($conn, (int)$item['plan_id']) : null;
    if (!$plan || $item['removed_at'] || !pm_can_edit_plan($conn, $plan, $uid) || $plan['status'] === 'Submitted') {
        return hr_result(false, 'You cannot remove this.');
    }
    $block = pm_item_in_use($conn, (int)$item['item_id']);
    if ($block !== '') {
        return hr_result(false, 'It cannot be removed: ' . $block . '. Move them first.');
    }
    if ($plan['status'] !== 'Approved') {
        hr_exec($conn, 'UPDATE pm_items SET removed_at = NOW() WHERE item_id = ?', 'i', [(int)$item['item_id']]);
        pm_log($conn, 'plan', (int)$plan['plan_id'], 'Removed', pm_item_label($item), $uid);
        return hr_result(true, 'Removed.');
    }
    $reason = pm_text($post['reason'] ?? '', 2000);
    if ($reason === '') {
        return hr_result(false, 'This plan is approved, so say why it should be removed.');
    }
    return pm_request_change($conn, 'item', (int)$item['item_id'], 'remove', pm_item_label($item), ['removed' => ['old' => 'In the plan', 'new' => 'Removed']], $reason, $uid, $plan);
}

function pm_item_in_use(mysqli $conn, int $itemId): string
{
    if (hr_row($conn, 'SELECT 1 AS x FROM pm_items WHERE parent_id = ? AND removed_at IS NULL LIMIT 1', 'i', [$itemId])) {
        return 'other plan items support it';
    }
    return hr_row($conn, "SELECT 1 AS x FROM kpis WHERE plan_item_id = ? AND status <> 'Rejected' LIMIT 1", 'i', [$itemId]) ? 'staff KPIs support it' : '';
}

function pm_submit_plan(mysqli $conn, int $planId, int $uid): array
{
    $plan = pm_plan($conn, $planId);
    if (!$plan || !pm_can_edit_plan($conn, $plan, $uid) || !in_array($plan['status'], ['Draft', 'Returned'], true)) {
        return hr_result(false, 'This plan cannot be submitted.');
    }
    $items = pm_items($conn, $planId);
    if (!$items) {
        return hr_result(false, 'Add the content of the plan before submitting it.');
    }
    if ($plan['plan_type'] !== 'Strategic') {
        $options = pm_parent_options($conn, $plan);
        $open = array_filter($items, fn($i) => !isset($options[(int)$i['parent_id']]));
        if ($open) {
            return hr_result(false, count($open) . ' of ' . count($items) . ' deliverables are not linked to an approved ' . ($plan['plan_type'] === 'Organizational' ? 'strategic objective or indicator' : 'organizational deliverable') . ': ' . implode(', ', array_map(fn($i) => $i['title'], array_slice($open, 0, 3))) . (count($open) > 3 ? ' and others' : '') . '.');
        }
    }
    hr_exec($conn, "UPDATE pm_plans SET status = 'Submitted', submitted_by = ?, submitted_at = NOW() WHERE plan_id = ? AND status IN ('Draft', 'Returned')", 'ii', [$uid, $planId]);
    pm_log($conn, 'plan', $planId, 'Submitted', '', $uid);
    $approvers = pm_plan_approvers($conn, (string)$plan['plan_type']);
    foreach ($approvers as $a) {
        if ((int)$a['user_id'] !== $uid) {
            notify_user((int)$a['user_id'], 'Plan to approve', $plan['title'] . ' is waiting for your approval.', 'info', $planId, 'pm_plan');
        }
    }
    return hr_result(true, 'Submitted for approval' . ($approvers ? ' to ' . implode(', ', array_column($approvers, 'full_name')) . '.' : '. Nobody has the approving role yet: ask an administrator to assign it.'));
}

function pm_decide_plan(mysqli $conn, int $planId, string $decision, string $comment, int $uid): array
{
    $plan = pm_plan($conn, $planId);
    if (!$plan || $plan['status'] !== 'Submitted' || !pm_can_approve_plan((string)$plan['plan_type']) || !in_array($decision, ['Approved', 'Returned'], true)) {
        return hr_result(false, 'This plan is not waiting for your decision.');
    }
    $comment = pm_text($comment, 5000);
    if ($decision === 'Returned' && $comment === '') {
        return hr_result(false, 'Say what needs to change.');
    }
    hr_exec($conn, "UPDATE pm_plans SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_comment = NULLIF(?, '') WHERE plan_id = ? AND status = 'Submitted'", 'sisi', [$decision, $uid, $comment, $planId]);
    pm_log($conn, 'plan', $planId, $decision, $comment, $uid);
    log_action($uid, "Plan $decision", 'pm_plans', $planId, $plan['title']);
    if ((int)$plan['submitted_by'] !== $uid) {
        notify_user((int)$plan['submitted_by'], $decision === 'Approved' ? 'Plan approved' : 'Plan returned', $plan['title'] . ($decision === 'Approved' ? ' was approved.' : ' was returned: ' . mb_strimwidth($comment, 0, 200, '...')), $decision === 'Approved' ? 'success' : 'warning', $planId, 'pm_plan');
    }
    return hr_result(true, $decision === 'Approved' ? 'Plan approved.' : 'Plan returned for changes.');
}

/** Progress typed in for an item that has nothing counted under it. */
function pm_save_update(mysqli $conn, array $post, int $uid): array
{
    $item = pm_item($conn, (int)($post['item_id'] ?? 0));
    $plan = $item ? pm_plan($conn, (int)$item['plan_id']) : null;
    $year = $plan && $plan['plan_type'] === 'Strategic' ? (int)($post['year'] ?? 0) : (int)($plan['start_year'] ?? 0);
    if (!$plan || $item['removed_at'] || $plan['status'] !== 'Approved' || $year < (int)$plan['start_year'] || $year > (int)$plan['end_year']
        || !((int)$item['responsible_user_id'] === $uid || pm_can_edit_plan($conn, $plan, $uid))) {
        return hr_result(false, 'You cannot record progress on this.');
    }
    $actual = pm_number($post['actual'] ?? '');
    if (!is_float($actual) || $actual < 0) {
        return hr_result(false, 'Enter the result as a number.');
    }
    if ((pm_figures($conn, $year)[(int)$item['item_id']]['source'] ?? '') === 'linked') {
        return hr_result(false, 'This figure is added up from the work linked to it, so it is not typed in.');
    }
    hr_exec($conn, "INSERT INTO pm_item_updates (item_id, year, actual, note, user_id) VALUES (?, ?, ?, NULLIF(?, ''), ?)", 'iidsi', [(int)$item['item_id'], $year, $actual, pm_text($post['note'] ?? '', 2000), $uid]);
    return hr_result(true, 'Progress recorded.');
}

/* ======================================================================
 | Figures
 * ==================================================================== */

/** 'latest' for a rate that aims for the same figure each quarter (e.g. 90% on time), 'sum' for a total. */
function pm_measure_mode(array $kpi): string
{
    $q = array_map(fn($i) => round((float)($kpi["q{$i}_target"] ?? 0), 2), [1, 2, 3, 4]);
    return count(array_unique($q)) === 1 && $q[0] > 0 && abs($q[0] - (float)$kpi['target_value']) < 0.01 ? 'latest' : 'sum';
}

/** Year to date: ['actual' => ?float, 'pct' => ?float] against the yearly target. */
function pm_kpi_progress(array $kpi): array
{
    $values = array_filter(array_map(fn($i) => $kpi["q{$i}_actual"] ?? null, [1, 2, 3, 4]), fn($v) => $v !== null);
    if (!$values) {
        return ['actual' => null, 'pct' => null];
    }
    $actual = (float)(pm_measure_mode($kpi) === 'latest' ? end($values) : array_sum($values));
    $target = (float)$kpi['target_value'];
    return ['actual' => $actual, 'pct' => $target > 0 ? round($actual / $target * 100, 1) : null];
}

/**
 * Progress of every item of the approved plans that cover $year:
 * item_id => [actual, target, pct, source ('linked'|'typed'|''), linked, note].
 *
 * Linked work marked "add" is summed against the item's target. Otherwise work
 * marked "percent" gives a weighted average, in which work without results
 * counts as 0 once any of it has started, so one early result does not make
 * the whole item look finished. More than 100% counts as 100% in averages.
 */
function pm_figures(mysqli $conn, int $year): array
{
    static $cache = [];
    if (isset($cache[$year])) {
        return $cache[$year];
    }
    $items = [];
    $children = [];
    foreach (hr_rows($conn, "SELECT i.*, t.target AS year_target FROM pm_items i JOIN pm_plans p ON p.plan_id = i.plan_id
        LEFT JOIN pm_item_targets t ON t.item_id = i.item_id AND t.year = ?
        WHERE p.status = 'Approved' AND i.removed_at IS NULL AND ? BETWEEN p.start_year AND p.end_year", 'ii', [$year, $year]) as $i) {
        $items[(int)$i['item_id']] = $i;
        if ($i['parent_id']) {
            $children[(int)$i['parent_id']][] = (int)$i['item_id'];
        }
    }
    $edRoles = kpi_ed_roles($conn); // left out for everyone, the Executive Director included
    $kpis = [];
    foreach (hr_rows($conn, "SELECT k.* FROM kpis k JOIN users u ON u.user_id = k.user_id WHERE k.fiscal_year = ? AND k.plan_item_id IS NOT NULL AND k.status IN ('Approved', 'Completed')
        AND u.role NOT IN (" . implode(',', array_fill(0, count($edRoles), '?')) . ')', 'i' . str_repeat('s', count($edRoles)), array_merge([$year], $edRoles)) as $k) {
        $kpis[(int)$k['plan_item_id']][] = $k;
    }
    $typed = [];
    foreach (hr_rows($conn, 'SELECT u.item_id, u.actual, u.note FROM pm_item_updates u JOIN (SELECT item_id, MAX(update_id) AS id FROM pm_item_updates WHERE year = ? GROUP BY item_id) m ON m.id = u.update_id', 'i', [$year]) as $u) {
        $typed[(int)$u['item_id']] = $u;
    }

    $out = [];
    $busy = [];
    $figure = static function (int $id) use (&$figure, &$out, &$busy, $items, $children, $kpis, $typed): array {
        if (isset($out[$id])) {
            return $out[$id];
        }
        $i = $items[$id];
        $target = $i['kind'] === 'Indicator' ? $i['year_target'] : $i['target'];
        $target = $target === null ? null : (float)$target;
        $empty = ['actual' => null, 'target' => $target, 'pct' => null, 'source' => '', 'linked' => 0, 'note' => ''];
        if (isset($busy[$id])) {
            return $empty;
        }
        $busy[$id] = true;

        $work = [];
        foreach ($children[$id] ?? [] as $child) {
            $f = $figure($child);
            $work[] = [$items[$child]['link_mode'], $f['actual'], $f['pct'], (float)$items[$child]['weight']];
        }
        foreach ($kpis[$id] ?? [] as $k) {
            $f = pm_kpi_progress($k);
            $work[] = [$k['link_mode'], $f['actual'], $f['pct'], max(0.01, (float)$k['weight_percentage'])];
        }
        $r = ['linked' => count($work)] + $empty;
        $adds = array_filter($work, fn($w) => $w[0] === 'add');
        $percents = array_filter($work, fn($w) => $w[0] === 'percent' && $w[3] > 0);
        if ($adds && $target > 0) {
            $r['source'] = 'linked';
            $known = array_filter(array_column($adds, 1), fn($v) => $v !== null);
            if ($known) {
                $r['actual'] = round(array_sum($known), 2);
                $r['pct'] = round($r['actual'] / $target * 100, 1);
            }
        } elseif ($percents) {
            $r['source'] = 'linked';
            if (array_filter($percents, fn($w) => $w[2] !== null)) {
                $sum = array_sum(array_map(fn($w) => min(100.0, (float)$w[2]) * $w[3], $percents));
                $r['pct'] = round($sum / array_sum(array_column($percents, 3)), 1);
            }
        } elseif (isset($typed[$id])) {
            $r['source'] = 'typed';
            $r['actual'] = (float)$typed[$id]['actual'];
            $r['note'] = (string)$typed[$id]['note'];
            // With no target the entry is itself a percentage.
            $r['pct'] = $target > 0 ? round($r['actual'] / $target * 100, 1) : ($target === null ? min(100.0, $r['actual']) : null);
        }
        unset($busy[$id]);
        return $out[$id] = $r;
    };
    foreach (array_keys($items) as $id) {
        $figure($id);
    }
    return $cache[$year] = $out;
}

/** Average progress of the top items of a plan, or null. */
function pm_plan_pct(array $items, array $figures): ?float
{
    $top = array_filter($items, fn($i) => !isset($items[(int)$i['parent_id']]));
    $known = array_filter($top, fn($i) => ($figures[(int)$i['item_id']]['pct'] ?? null) !== null);
    if (!$known) {
        return null;
    }
    $weights = array_sum(array_column($top, 'weight'));
    return $weights > 0 ? round(array_sum(array_map(fn($i) => min(100.0, (float)($figures[(int)$i['item_id']]['pct'] ?? 0)) * (float)$i['weight'], $top)) / $weights, 1) : null;
}

/** Above a list that shows only part of what it holds. */
function pm_showing(string $what, int $n, string $all): string
{
    return '<p class="pm-showing"><span>Showing ' . hr_h($what) . ': <strong>' . $n . '</strong></span><a href="' . hr_h($all) . '">Show all</a></p>';
}

function pm_is_overdue(array $item, ?float $pct): bool
{
    return $item['due_date'] && $item['due_date'] < date('Y-m-d') && ($pct ?? 0) < 100;
}

/* ======================================================================
 | KPI results
 * ==================================================================== */

function pm_kpi(mysqli $conn, int $id): ?array
{
    return $id > 0 ? hr_row($conn, 'SELECT k.*, u.full_name AS owner_name, d.department_name FROM kpis k JOIN users u ON u.user_id = k.user_id LEFT JOIN departments d ON d.department_id = k.department_id WHERE k.kpi_id = ?', 'i', [$id]) : null;
}

/** Approved KPIs a person can report on in $year. */
function pm_open_kpis(mysqli $conn, int $userId, int $year): array
{
    $out = [];
    foreach (hr_rows($conn, "SELECT * FROM kpis WHERE user_id = ? AND fiscal_year = ? AND status = 'Approved' ORDER BY weight_percentage DESC, kpi_title", 'ii', [$userId, $year]) as $k) {
        $out[(int)$k['kpi_id']] = $k;
    }
    return $out;
}

function pm_results(mysqli $conn, int $kpiId, bool $withVoided = false): array
{
    return hr_rows($conn, 'SELECT r.*, u.full_name AS approver_name FROM pm_results r LEFT JOIN users u ON u.user_id = r.approved_by WHERE r.kpi_id = ?' . ($withVoided ? '' : ' AND r.voided_at IS NULL') . ' ORDER BY r.result_date, r.result_id', 'i', [$kpiId]);
}

function pm_quarter_has_results(mysqli $conn, int $kpiId, int $year, int $quarter): bool
{
    return hr_row($conn, 'SELECT 1 AS x FROM pm_results WHERE kpi_id = ? AND voided_at IS NULL AND YEAR(result_date) = ? AND QUARTER(result_date) = ? LIMIT 1', 'iii', [$kpiId, $year, $quarter]) !== null;
}

/** Quarter figures and overall achievement of a KPI from its approved results. */
function pm_recalc_kpi(mysqli $conn, int $kpiId): void
{
    $k = pm_kpi($conn, $kpiId);
    if (!$k) {
        return;
    }
    $mode = pm_measure_mode($k);
    $byQuarter = [];
    foreach (pm_results($conn, $kpiId, true) as $r) {
        $q = (int)ceil((int)date('n', (int)strtotime((string)$r['result_date'])) / 3);
        $byQuarter[$q] ??= [];
        if (!$r['voided_at']) {
            $byQuarter[$q][] = (float)$r['value'];
        }
    }
    $achieved = [];
    $set = [];
    $values = [];
    foreach ([1, 2, 3, 4] as $q) {
        $actual = $k["q{$q}_actual"] === null ? null : (float)$k["q{$q}_actual"];
        if (isset($byQuarter[$q])) {
            $actual = $byQuarter[$q] ? ($mode === 'latest' ? end($byQuarter[$q]) : round(array_sum($byQuarter[$q]), 2)) : null;
        }
        $target = (float)$k["q{$q}_target"];
        // A quarter without a target has no percentage of its own.
        $pct = $actual !== null && $target > 0 ? min(999.99, round($actual / $target * 100, 2)) : null;
        if ($pct !== null) {
            $achieved[] = $pct;
        }
        $status = !isset($byQuarter[$q]) ? (string)$k["q{$q}_status"] : ($actual === null ? 'Not Started' : ($pct !== null && $pct >= 100 ? 'Completed' : 'In Progress'));
        array_push($set, "q{$q}_actual = ?", "q{$q}_achievement = ?", "q{$q}_status = ?");
        array_push($values, $actual, $pct, $status);
    }
    $set[] = 'overall_achievement = ?';
    $values[] = $achieved ? round(array_sum($achieved) / count($achieved), 2) : null;
    $values[] = $kpiId;
    hr_exec($conn, 'UPDATE kpis SET ' . implode(', ', $set) . ', updated_at = NOW() WHERE kpi_id = ?', str_repeat('dds', 4) . 'di', $values);
}

/** Adds one approved result. A figure typed for the quarter before weekly reporting began is kept as its opening value. */
function pm_add_result(mysqli $conn, array $kpi, array $week, array $task, int $uid): void
{
    $date = date('Y-m-d', (int)strtotime($week['week_start'] . ' +4 days'));
    $quarter = (int)ceil((int)date('n', (int)strtotime($date)) / 3);
    $insert = "INSERT INTO pm_results (kpi_id, kind, week_id, task_id, user_id, department_id, supervisor_id, kpi_title, activity, result_date, value, note, approved_by)
        VALUES (?, ?, NULLIF(?, 0), NULLIF(?, 0), ?, ?, ?, ?, ?, ?, ?, NULLIF(?, ''), ?)";
    $types = 'isiiiiisssdsi';
    $base = [(int)$kpi['user_id'], $week['department_id'], $week['supervisor_id'], mb_substr((string)$kpi['kpi_title'], 0, 300)];
    $id = (int)$kpi['kpi_id'];
    if ($kpi["q{$quarter}_actual"] !== null && !pm_quarter_has_results($conn, $id, (int)$kpi['fiscal_year'], $quarter)) {
        $start = sprintf('%d-%02d-01', (int)$kpi['fiscal_year'], $quarter * 3 - 2);
        hr_exec($conn, $insert, $types, array_merge([$id, 'Opening', 0, 0], $base, ['Recorded before weekly reporting', $start, (float)$kpi["q{$quarter}_actual"], '', $uid]));
    }
    hr_exec($conn, $insert, $types, array_merge([$id, 'Weekly', (int)$week['week_id'], (int)$task['task_id']], $base, [mb_substr((string)$task['title'], 0, 300), $date, (float)$task['result_value'], (string)$task['result_note'], $uid]));
}

/* ======================================================================
 | Monthly milestones
 * ==================================================================== */

function pm_milestones(mysqli $conn, int $kpiId): array
{
    $out = [];
    foreach (hr_rows($conn, 'SELECT * FROM pm_milestones WHERE kpi_id = ?', 'i', [$kpiId]) as $m) {
        $out[(int)$m['month']] = $m;
    }
    return $out;
}

/**
 * Save the monthly breakdown. Months not set before are saved at once; on an
 * approved KPI, changing a month already set files a change request.
 */
function pm_save_milestones(mysqli $conn, array $post, int $uid): array
{
    $kpi = pm_kpi($conn, (int)($post['kpi_id'] ?? 0));
    if (!$kpi || (int)$kpi['user_id'] !== $uid || $kpi['status'] === 'Completed') {
        return hr_result(false, 'You can only plan the months of your own open KPIs.');
    }
    $old = pm_milestones($conn, (int)$kpi['kpi_id']);
    $new = [];
    foreach (PM_MONTHS as $m => $name) {
        $t = pm_number(((array)($post['target'] ?? []))[$m] ?? '');
        if ($t === false || ($t !== null && $t < 0)) {
            return hr_result(false, "The $name target must be a number, 0 or more.");
        }
        $new[$m] = ['target' => $t, 'deliverable' => pm_text(((array)($post['deliverable'] ?? []))[$m] ?? '', 500)];
    }
    if (pm_measure_mode($kpi) === 'sum') {
        foreach ([1, 2, 3, 4] as $q) {
            $months = array_column(array_slice($new, $q * 3 - 3, 3), 'target');
            $total = array_sum($months);
            $want = (float)$kpi["q{$q}_target"];
            if (!in_array(null, $months, true) && abs($total - $want) > 0.01) {
                return hr_result(false, "The Q$q months add up to " . pm_num($total) . ' but the quarter target is ' . pm_num($want) . '.');
            }
            if ($total > $want + 0.01) {
                return hr_result(false, "The Q$q months add up to more than the quarter target of " . pm_num($want) . '.');
            }
        }
    }
    $locked = $kpi['status'] === 'Approved';
    $changes = [];
    $saved = 0;
    foreach ($new as $m => $v) {
        $had = $old[$m] ?? null;
        $hadTarget = $had && $had['target'] !== null ? (float)$had['target'] : null;
        if ($had && $hadTarget === $v['target'] && $had['deliverable'] === $v['deliverable']) {
            continue;
        }
        if (!$had && $v['target'] === null && $v['deliverable'] === '') {
            continue;
        }
        if ($locked && $had) {
            $changes["month_$m"] = ['old' => ['target' => $hadTarget, 'deliverable' => $had['deliverable']], 'new' => $v];
            continue;
        }
        pm_store_milestone($conn, (int)$kpi['kpi_id'], $m, $v);
        $saved++;
    }
    if (!$changes) {
        return hr_result(true, $saved ? 'Monthly milestones saved.' : 'Nothing was changed.');
    }
    $reason = pm_text($post['reason'] ?? '', 2000);
    if ($reason === '') {
        return hr_result(false, ($saved ? 'New months were saved. ' : '') . 'To change months already set, say why: your supervisor approves the change.');
    }
    return pm_request_change($conn, 'kpi', (int)$kpi['kpi_id'], 'edit', (string)$kpi['kpi_title'], $changes, $reason, $uid, null, $kpi);
}

function pm_store_milestone(mysqli $conn, int $kpiId, int $month, array $v): void
{
    if ($v['target'] === null && $v['deliverable'] === '') {
        hr_exec($conn, 'DELETE FROM pm_milestones WHERE kpi_id = ? AND month = ?', 'ii', [$kpiId, $month]);
        return;
    }
    hr_exec($conn, 'INSERT INTO pm_milestones (kpi_id, month, target, deliverable) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE target = VALUES(target), deliverable = VALUES(deliverable)', 'iids', [$kpiId, $month, $v['target'], $v['deliverable']]);
}

/* ======================================================================
 | Changes to approved records
 * ==================================================================== */

const PM_KPI_FIELDS = [
    'kpi_title' => 'KPI', 'measurement_criteria' => 'How it is measured', 'target_value' => 'Target for the year', 'unit_of_measure' => 'Measured in', 'weight_percentage' => 'Weight (%)',
    'q1_target' => 'Q1 target', 'q2_target' => 'Q2 target', 'q3_target' => 'Q3 target', 'q4_target' => 'Q4 target',
    'plan_item_id' => 'Supports', 'link_mode' => 'How it counts',
];

/** A person's request to change their own approved KPI. */
function pm_change_kpi(mysqli $conn, array $post, int $uid): array
{
    $kpi = pm_kpi($conn, (int)($post['kpi_id'] ?? 0));
    if (!$kpi || (int)$kpi['user_id'] !== $uid || $kpi['status'] !== 'Approved') {
        return hr_result(false, 'You can only ask for changes to your own approved KPIs.');
    }
    $changes = [];
    foreach (PM_KPI_FIELDS as $f => $label) {
        if (!array_key_exists($f, $post)) {
            continue;
        }
        if (in_array($f, ['target_value', 'weight_percentage', 'q1_target', 'q2_target', 'q3_target', 'q4_target'], true)) {
            $new = pm_number($post[$f]);
            if (!is_float($new) || $new < 0 || ($f === 'target_value' && $new <= 0) || ($f === 'weight_percentage' && ($new <= 0 || $new > 100))) {
                return hr_result(false, "$label is not a valid number.");
            }
            if (abs($new - (float)$kpi[$f]) < 0.005) {
                continue;
            }
        } elseif ($f === 'plan_item_id') {
            $new = (int)$post[$f] ?: null;
            if ((int)$new === (int)$kpi[$f]) {
                continue;
            }
        } else {
            $new = pm_text($post[$f], $f === 'measurement_criteria' ? 5000 : ($f === 'unit_of_measure' ? 50 : 200));
            if ($new === '') {
                return hr_result(false, "$label cannot be empty.");
            }
            if ($new === (string)$kpi[$f]) {
                continue;
            }
        }
        $changes[$f] = ['old' => $kpi[$f], 'new' => $new];
    }
    if (!$changes) {
        return hr_result(false, 'Nothing was changed.');
    }
    $error = pm_check_kpi_link($conn, array_merge($kpi, array_map(fn($c) => $c['new'], $changes)));
    if ($error !== '') {
        return hr_result(false, $error);
    }
    $reason = pm_text($post['reason'] ?? '', 2000);
    if ($reason === '') {
        return hr_result(false, 'Say why the KPI needs to change.');
    }
    return pm_request_change($conn, 'kpi', (int)$kpi['kpi_id'], 'edit', (string)$kpi['kpi_title'], $changes, $reason, $uid, null, $kpi);
}

/** '' or why this KPI cannot be linked as chosen. */
function pm_check_kpi_link(mysqli $conn, array $kpi): string
{
    $id = (int)($kpi['plan_item_id'] ?? 0);
    if (!isset(PM_LINK_MODES[$kpi['link_mode'] ?? ''])) {
        return 'Choose how the KPI counts.';
    }
    if ($id <= 0) {
        return $kpi['link_mode'] === 'add' ? 'Choose what the KPI supports before adding to its number.' : '';
    }
    $options = pm_kpi_link_options($conn, (int)$kpi['department_id'], (int)$kpi['fiscal_year']);
    if (!isset($options[$id])) {
        return 'Choose what the KPI supports from the list.';
    }
    if ($kpi['link_mode'] === 'add' && mb_strtolower(trim((string)$kpi['unit_of_measure'])) !== mb_strtolower($options[$id]['unit'])) {
        return 'The KPI can only add to a number measured in the same unit (' . ($options[$id]['unit'] ?: 'none set') . '). Use its percentage instead.';
    }
    return '';
}

function pm_request_change(mysqli $conn, string $type, int $id, string $action, string $title, array $changes, string $reason, int $uid, ?array $plan, ?array $kpi = null): array
{
    if ($id > 0 && hr_row($conn, "SELECT 1 AS x FROM pm_changes WHERE subject_type = ? AND subject_id = ? AND status = 'Pending'", 'si', [$type, $id])) {
        return hr_result(false, 'A change to this is already waiting for a decision.');
    }
    $change = hr_exec($conn, 'INSERT INTO pm_changes (subject_type, subject_id, plan_id, owner_id, action, subject_title, changes_json, reason, requested_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', 'siiissssi',
        [$type, $id, $plan['plan_id'] ?? null, $kpi['user_id'] ?? null, $action, mb_substr($title, 0, 300), json_encode($changes, JSON_UNESCAPED_UNICODE), $reason, $uid]);
    if (!$change) {
        return hr_result(false, 'The request could not be saved.');
    }
    $to = $plan ? array_map('intval', array_column(pm_plan_approvers($conn, (string)$plan['plan_type']), 'user_id')) : pm_reviewers_of($conn, (int)$kpi['user_id']);
    foreach (array_unique($to) as $person) {
        if ($person !== $uid) {
            notify_user($person, 'Change to approve', 'A change to "' . mb_strimwidth($title, 0, 120, '...') . '" is waiting for your decision.', 'info', $change, 'pm_change');
        }
    }
    return hr_result(true, 'The change was sent for approval. The approved version stays in use until then.');
}

function pm_change(mysqli $conn, int $id): ?array
{
    return $id > 0 ? hr_row($conn, 'SELECT c.*, u.full_name AS requester_name, d.full_name AS decider_name, p.title AS plan_title, p.plan_type FROM pm_changes c
        LEFT JOIN users u ON u.user_id = c.requested_by LEFT JOIN users d ON d.user_id = c.decided_by LEFT JOIN pm_plans p ON p.plan_id = c.plan_id WHERE c.change_id = ?', 'i', [$id]) : null;
}

function pm_can_decide_change(mysqli $conn, array $c, int $uid): bool
{
    return $c['subject_type'] === 'kpi' ? pm_can_approve_kpi($conn, (int)$c['owner_id'], $uid) : pm_can_approve_plan((string)$c['plan_type']);
}

function pm_can_read_change(mysqli $conn, array $c, int $uid): bool
{
    if ((int)$c['requested_by'] === $uid || pm_can_decide_change($conn, $c, $uid)) {
        return true;
    }
    if ($c['subject_type'] === 'kpi') {
        return pm_can_read_person($conn, (int)$c['owner_id'], $uid);
    }
    $plan = pm_plan($conn, (int)$c['plan_id']);
    return $plan && pm_can_view_plan($conn, $plan, $uid);
}

/** Change requests this person may read, newest first. */
function pm_changes(mysqli $conn, int $uid, bool $pendingForMe = false): array
{
    $rows = hr_rows($conn, 'SELECT c.*, u.full_name AS requester_name, d.full_name AS decider_name, p.title AS plan_title, p.plan_type FROM pm_changes c
        LEFT JOIN users u ON u.user_id = c.requested_by LEFT JOIN users d ON d.user_id = c.decided_by LEFT JOIN pm_plans p ON p.plan_id = c.plan_id'
        . ($pendingForMe ? " WHERE c.status = 'Pending'" : '') . ' ORDER BY c.status = \'Pending\' DESC, c.change_id DESC LIMIT 500');
    return array_values(array_filter($rows, fn($c) => $pendingForMe ? pm_can_decide_change($conn, $c, $uid) : pm_can_read_change($conn, $c, $uid)));
}

/** [label, old text, new text] for each changed field. */
function pm_change_lines(mysqli $conn, array $c): array
{
    $show = static function (string $f, mixed $v) use ($conn): string {
        if (is_array($v)) {
            if (array_key_exists('deliverable', $v)) {
                return trim(pm_num($v['target']) . ($v['deliverable'] !== '' ? ', ' . $v['deliverable'] : ''));
            }
            return $v ? implode(', ', array_map(fn($y, $t) => "$y: " . pm_num($t), array_keys($v), $v)) : '-';
        }
        if ($v === null || $v === '') {
            return '-';
        }
        return match ($f) {
            'parent_id', 'plan_item_id' => ($i = pm_item($conn, (int)$v)) ? pm_item_label($i) : '-',
            'responsible_user_id' => (string)(hr_users_by_ids($conn, [(int)$v])[0]['full_name'] ?? '-'),
            'department_id' => (string)(dept_get($conn, (int)$v)['department_name'] ?? '-'),
            'start_date', 'due_date' => pm_date((string)$v),
            'link_mode' => PM_LINK_MODES[$v] ?? (string)$v,
            'baseline', 'target', 'budget', 'weight', 'target_value', 'weight_percentage', 'q1_target', 'q2_target', 'q3_target', 'q4_target' => pm_num($v),
            default => (string)$v,
        };
    };
    $out = [];
    foreach ((array)json_decode((string)$c['changes_json'], true) as $f => $v) {
        $old = $show($f, $v['old']);
        $new = $show($f, $v['new']);
        if ($c['action'] === 'add' && $new === '-') {
            continue;
        }
        $label = PM_ITEM_FIELDS[$f] ?? PM_KPI_FIELDS[$f] ?? ['years' => 'Yearly targets', 'kind' => 'Type', 'removed' => 'Status'][$f] ?? (preg_match('/^month_(\d+)$/', $f, $m) ? PM_MONTHS[(int)$m[1]] : $f);
        $out[] = [$label, $old, $new];
    }
    return $out;
}

function pm_decide_change(mysqli $conn, int $id, string $decision, string $note, int $uid): array
{
    $c = pm_change($conn, $id);
    if (!$c || $c['status'] !== 'Pending' || !pm_can_decide_change($conn, $c, $uid) || !in_array($decision, ['Approved', 'Declined'], true)) {
        return hr_result(false, 'This change is not waiting for your decision.');
    }
    $note = pm_text($note, 2000);
    if ($decision === 'Declined' && $note === '') {
        return hr_result(false, 'Say why the change is declined.');
    }
    $conn->begin_transaction();
    try {
        // Only one decision counts when two people answer at once.
        $won = hr_exec($conn, "UPDATE pm_changes SET status = ?, decided_by = ?, decided_at = NOW(), decision_note = NULLIF(?, '') WHERE change_id = ? AND status = 'Pending'", 'sisi', [$decision, $uid, $note, $id]);
        $error = $won === 1 ? '' : 'Someone else has already decided on this change.';
        if ($error === '' && $decision === 'Approved') {
            $error = pm_apply_change($conn, $c);
        }
        if ($error !== '') {
            $conn->rollback();
            return hr_result(false, $error);
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('pm_decide_change: ' . $e->getMessage());
        return hr_result(false, 'The decision could not be saved.');
    }
    $subject = $c['subject_type'] === 'kpi' ? 'kpi' : 'plan';
    pm_log($conn, $subject, $subject === 'kpi' ? (int)$c['subject_id'] : (int)$c['plan_id'], "Change $decision", $c['subject_title'] . ($note !== '' ? ': ' . $note : ''), $uid);
    if ((int)$c['requested_by'] !== $uid) {
        notify_user((int)$c['requested_by'], "Change " . strtolower($decision), 'Your change to "' . mb_strimwidth((string)$c['subject_title'], 0, 120, '...') . '" was ' . strtolower($decision) . '.' . ($note !== '' ? ' ' . mb_strimwidth($note, 0, 200, '...') : ''), $decision === 'Approved' ? 'success' : 'warning', $id, 'pm_change');
    }
    return hr_result(true, "Change " . strtolower($decision) . '.');
}

/** Writes an approved change. Returns '' or why it can no longer be made. */
function pm_apply_change(mysqli $conn, array $c): string
{
    $changes = (array)json_decode((string)$c['changes_json'], true);
    $id = (int)$c['subject_id'];
    $new = array_map(fn($v) => $v['new'], $changes);

    if ($c['subject_type'] === 'item') {
        $plan = pm_plan($conn, (int)$c['plan_id']);
        $item = $id > 0 ? pm_item($conn, $id) : null;
        if (!$plan || ($c['action'] !== 'add' && (!$item || $item['removed_at']))) {
            return 'This item is no longer in the plan. Decline the change.';
        }
        if ($c['action'] === 'remove') {
            $block = pm_item_in_use($conn, $id);
            if ($block !== '') {
                return 'It cannot be removed: ' . $block . '.';
            }
            hr_exec($conn, 'UPDATE pm_items SET removed_at = NOW() WHERE item_id = ?', 'i', [$id]);
            return '';
        }
        $parent = (int)($new['parent_id'] ?? 0);
        if ($parent > 0 && (pm_item($conn, $parent)['removed_at'] ?? 'gone') !== null) {
            return 'What it supports was removed since. Decline the change and ask for a new one.';
        }
        $years = $changes['years']['new'] ?? null;
        return pm_store_item($conn, (int)$plan['plan_id'], $id, $new, is_array($years) ? $years : null) > 0 ? '' : 'The change could not be saved.';
    }

    $kpi = pm_kpi($conn, $id);
    if (!$kpi || $kpi['status'] !== 'Approved') {
        return 'This KPI is no longer an approved KPI. Decline the change.';
    }
    $set = array_intersect_key($new, PM_KPI_FIELDS);
    if ($set) {
        $error = pm_check_kpi_link($conn, array_merge($kpi, $set));
        if ($error !== '') {
            return $error;
        }
        if (isset($set['weight_percentage'])) {
            $other = (float)(hr_row($conn, "SELECT COALESCE(SUM(weight_percentage), 0) AS w FROM kpis WHERE user_id = ? AND fiscal_year = ? AND kpi_id <> ? AND status <> 'Rejected'", 'iii', [(int)$kpi['user_id'], (int)$kpi['fiscal_year'], $id])['w'] ?? 0);
            if ($other + (float)$set['weight_percentage'] > 100.01) {
                return 'The KPI weights would add up to ' . pm_num($other + (float)$set['weight_percentage']) . '%.';
            }
        }
        hr_exec($conn, 'UPDATE kpis SET ' . implode(', ', array_map(fn($f) => "`$f` = ?", array_keys($set))) . ' WHERE kpi_id = ?', str_repeat('s', count($set)) . 'i', array_merge(array_values($set), [$id]));
        pm_recalc_kpi($conn, $id); // new targets change the percentages
    }
    foreach ($new as $f => $v) {
        if (preg_match('/^month_(\d+)$/', (string)$f, $m)) {
            pm_store_milestone($conn, $id, (int)$m[1], $v);
        }
    }
    return '';
}

/* ======================================================================
 | Weekly plans and reports
 * ==================================================================== */

/** Monday of the week that holds $date (default: today), as Y-m-d. */
function pm_monday(string $date = 'today'): string
{
    return (new DateTimeImmutable($date))->modify('monday this week')->format('Y-m-d');
}

function pm_valid_week(string $monday): bool
{
    return pm_clean_date($monday) === $monday && $monday !== '' && pm_monday($monday) === $monday
        && $monday >= pm_monday('-' . PM_WEEKS_BACK . ' weeks') && $monday <= pm_monday('+2 weeks');
}

/** The year a week belongs to: that of its Friday, the day its results count on. */
function pm_week_year(string $monday): int
{
    return (int)date('Y', (int)strtotime($monday . ' +4 days'));
}

function pm_week_label(string $monday): string
{
    $a = (int)strtotime($monday);
    $b = (int)strtotime($monday . ' +4 days');
    return date(date('Y-m', $a) === date('Y-m', $b) ? 'j' : 'j M', $a) . ' to ' . date('j M Y', $b);
}

const PM_WEEK_SELECT = 'SELECT w.*, u.full_name AS user_name, s.full_name AS supervisor_name, r.full_name AS reviewer_name, d.department_name
    FROM pm_weeks w JOIN users u ON u.user_id = w.user_id LEFT JOIN users s ON s.user_id = w.supervisor_id
    LEFT JOIN users r ON r.user_id = w.reviewed_by LEFT JOIN departments d ON d.department_id = w.department_id';

function pm_week(mysqli $conn, int $id): ?array
{
    return $id > 0 ? hr_row($conn, PM_WEEK_SELECT . ' WHERE w.week_id = ?', 'i', [$id]) : null;
}

function pm_week_of(mysqli $conn, int $userId, string $monday): ?array
{
    return hr_row($conn, PM_WEEK_SELECT . ' WHERE w.user_id = ? AND w.week_start = ?', 'is', [$userId, $monday]);
}

function pm_week_tasks(mysqli $conn, int $weekId): array
{
    $out = [];
    foreach (hr_rows($conn, "SELECT t.*, IF(t.kpi_source = 'employee', k.kpi_title, NULL) AS kpi_title, IF(t.kpi_source = 'employee', k.unit_of_measure, NULL) AS kpi_unit
        FROM employee_tasks t LEFT JOIN kpis k ON k.kpi_id = t.kpi_id WHERE t.pm_week_id = ? AND t.status <> 'Cancelled' ORDER BY t.unplanned, t.task_date, t.task_id", 'i', [$weekId]) as $t) {
        $out[(int)$t['task_id']] = $t;
    }
    // How far the repeating tasks behind some of them are this week.
    $rules = array_filter(array_map('intval', array_column($out, 'part_of')));
    if ($rules) {
        $days = [];
        foreach (hr_rows($conn, 'SELECT r.*, w.week_start FROM employee_tasks r JOIN pm_weeks w ON w.week_id = ? WHERE r.is_recurring = 1 AND r.task_id IN (' . implode(',', $rules) . ')', 'i', [$weekId]) as $r) {
            $done = hr_row($conn, "SELECT COUNT(*) AS n FROM employee_tasks WHERE recurrence_parent_id = ? AND status = 'Completed' AND task_date BETWEEN ? AND DATE_ADD(?, INTERVAL 6 DAY)", 'iss', [(int)$r['task_id'], $r['week_start'], $r['week_start']]);
            $days[(int)$r['task_id']] = [(int)$done['n'], count(pm_rule_days($r, (string)$r['week_start']))];
        }
        foreach ($out as &$t) {
            $t['repeat_done'] = $days[(int)$t['part_of']] ?? null;
        }
        unset($t);
    }
    return $out;
}

/** ", done on 2 of 5 days" for the weekly share of a repeating task, else ''. */
function pm_repeat_note(array $t): string
{
    return empty($t['repeat_done']) ? '' : ', done on ' . $t['repeat_done'][0] . ' of ' . $t['repeat_done'][1] . ($t['repeat_done'][1] === 1 ? ' day' : ' days');
}

/** The days of the week starting $monday on which a repeating task falls. */
function pm_rule_days(array $rule, string $monday): array
{
    $out = [];
    for ($i = 0; $i < 7; $i++) {
        $day = new DateTimeImmutable("$monday +$i days");
        if (task_rule_occurs_on(['status' => 'Pending'] + $rule, $day)) {
            $out[] = $day->format('Y-m-d');
        }
    }
    return $out;
}

/**
 * What My Tasks offers for that week, as [task_id => row + how, note, from, to]:
 * 'task' fits in the week and joins the plan itself; 'part' is longer or repeats,
 * so the plan gets its share of this week; 'carry' was not finished in an earlier
 * weekly report and starts again here.
 */
function pm_loose_tasks(mysqli $conn, int $userId, string $monday): array
{
    $sunday = date('Y-m-d', (int)strtotime("$monday +6 days"));
    $out = [];
    foreach (hr_rows($conn, "SELECT t.* FROM employee_tasks t WHERE t.assigned_to = ? AND t.pm_week_id IS NULL AND t.part_of IS NULL AND t.recurrence_parent_id IS NULL
        AND ((t.is_recurring = 0 AND t.status <> 'Cancelled' AND COALESCE(t.start_date, t.task_date) <= ? AND t.task_date >= ? AND (t.status <> 'Completed' OR t.completed_at IS NULL OR t.completed_at >= ?))
          OR (t.is_recurring = 1 AND t.status = 'Pending' AND t.task_date <= ? AND (t.recurrence_end_date IS NULL OR t.recurrence_end_date >= ?)))
        AND NOT EXISTS (SELECT 1 FROM employee_tasks p JOIN pm_weeks w ON w.week_id = p.pm_week_id WHERE p.part_of = t.task_id AND w.week_start = ?)
        ORDER BY t.is_recurring, t.task_date, t.task_id LIMIT 100", 'issssss', [$userId, $sunday, $monday, $monday, $sunday, $monday, $monday]) as $t) {
        if ((int)$t['is_recurring'] === 1) {
            $days = pm_rule_days($t, $monday);
            if (!$days) {
                continue;
            }
            $t += ['how' => 'part', 'from' => $days[0], 'to' => end($days), 'note' => 'repeats, ' . count($days) . (count($days) === 1 ? ' day' : ' days') . ' this week'];
        } else {
            $start = (string)($t['start_date'] ?: $t['task_date']);
            $whole = $start >= $monday && $t['task_date'] <= $sunday;
            $t += ['how' => $whole ? 'task' : 'part', 'from' => max($start, $monday), 'to' => min((string)$t['task_date'], $sunday), 'note' => task_dates_label($t)];
        }
        $out[(int)$t['task_id']] = $t;
    }
    // Unfinished in a report of the last four weeks, and not taken up again since.
    foreach (hr_rows($conn, "SELECT t.* FROM employee_tasks t JOIN pm_weeks w ON w.week_id = t.pm_week_id WHERE t.assigned_to = ? AND t.part_of IS NULL AND t.status IN ('Pending', 'In Progress')
        AND w.status IN ('Submitted', 'Approved') AND w.week_start < ? AND w.week_start >= DATE_SUB(?, INTERVAL 28 DAY)
        AND NOT EXISTS (SELECT 1 FROM employee_tasks n JOIN pm_weeks nw ON nw.week_id = n.pm_week_id WHERE n.assigned_to = t.assigned_to AND n.title = t.title AND nw.week_start > w.week_start)
        ORDER BY t.task_date, t.task_id LIMIT 50", 'iss', [$userId, $monday, $monday]) as $t) {
        $out[(int)$t['task_id']] = $t + ['how' => 'carry', 'from' => $monday, 'to' => date('Y-m-d', (int)strtotime("$monday +4 days")), 'note' => 'not finished, was for ' . date('j M', (int)strtotime((string)$t['task_date']))];
    }
    return $out;
}

function pm_can_read_week(mysqli $conn, array $w, int $uid): bool
{
    return (int)$w['user_id'] === $uid || ($w['status'] !== 'Draft'
        && (((int)$w['supervisor_id'] === $uid && !kpi_is_private($conn, (int)$w['user_id'])) || pm_can_read_person($conn, (int)$w['user_id'], $uid)));
}

/** The current supervisor (or HR in their place); the Board Chair for the Executive Director. */
function pm_can_review_week(mysqli $conn, array $w, int $uid): bool
{
    return (int)$w['user_id'] !== $uid && pm_can_read_person($conn, (int)$w['user_id'], $uid);
}

/**
 * Why My Tasks may not make this change ('' when it may). A task in a weekly
 * plan is changed on Weekly Plans; in a report that was sent it is not changed.
 */
function pm_task_lock(mysqli $conn, int $taskId, string $change): string
{
    if ($change === 'invite' || !pm_ensure_schema($conn)) {
        return '';
    }
    $w = hr_row($conn, 'SELECT w.status FROM employee_tasks t JOIN pm_weeks w ON w.week_id = t.pm_week_id WHERE t.task_id = ?', 'i', [$taskId]);
    if (!$w || (!in_array($w['status'], ['Submitted', 'Approved'], true) && ($change === 'status' || ($change === 'delete' && $w['status'] === 'Draft')))) {
        return '';
    }
    return in_array($w['status'], ['Submitted', 'Approved'], true)
        ? 'This task is in a weekly report that was already sent, so it cannot be changed.'
        : 'This task is part of a weekly plan. Change it under Weekly Plans & Reports.';
}

/** Finds or starts the week. */
function pm_open_week(mysqli $conn, int $uid, string $monday): ?array
{
    $w = pm_week_of($conn, $uid, $monday);
    if (!$w) {
        hr_exec($conn, 'INSERT IGNORE INTO pm_weeks (user_id, week_start, supervisor_id, department_id) VALUES (?, ?, NULLIF(?, 0), NULLIF(?, 0))', 'isii', [$uid, $monday, mr_supervisor_id($conn, $uid), dept_of_user($conn, $uid)]);
        $w = pm_week_of($conn, $uid, $monday);
    }
    return $w;
}

/**
 * Saves the weekly plan ($mode 'plan') or report ($mode 'report'); $send sends it.
 * Rows: activity[n] = [task_id, title, kpi_id, day, planned_hours, expected_deliverable]
 * and for a report [actual_hours, result_value, result_note, evidence_link, status].
 */
function pm_save_week(mysqli $conn, array $post, int $uid, string $mode, bool $send): array
{
    $monday = (string)($post['week'] ?? '');
    if (!pm_valid_week($monday)) {
        return hr_result(false, 'Choose a week from the last ' . PM_WEEKS_BACK . ' weeks or the next two.');
    }
    $report = $mode === 'report';
    if ($report && $monday > date('Y-m-d')) {
        return hr_result(false, 'This week has not started yet.');
    }
    $w = pm_open_week($conn, $uid, $monday);
    if (!$w || !in_array($w['status'], $report ? ['Draft', 'Planned', 'Returned'] : ['Draft'], true)) {
        return hr_result(false, $report ? 'This report was already sent.' : 'This plan was already sent. Add other work as unplanned activities in the report.');
    }
    $weekId = (int)$w['week_id'];
    $existing = pm_week_tasks($conn, $weekId);
    $kpis = pm_open_kpis($conn, $uid, pm_week_year($monday));
    $planLocked = $w['status'] !== 'Draft';   // the plan was sent: planned rows only take results

    $rows = [];
    $errors = [];
    foreach (array_slice(array_values(array_filter((array)($post['activity'] ?? []), 'is_array')), 0, PM_MAX_ACTIVITIES) as $n => $a) {
        $taskId = (int)($a['task_id'] ?? 0);
        $old = $existing[$taskId] ?? null;
        $title = pm_text($a['title'] ?? '', 240);
        $line = 'Activity ' . ($n + 1);
        if ($old && $planLocked && !$old['unplanned']) {
            $row = ['title' => $old['title'], 'kpi_id' => $old['kpi_id'] === null ? null : (int)$old['kpi_id'], 'source' => $old['kpi_source'], 'start_date' => $old['start_date'], 'task_date' => $old['task_date'], 'planned_hours' => $old['planned_hours'], 'expected_deliverable' => $old['expected_deliverable']];
        } else {
            if ($title === '') {
                continue;
            }
            $kpiId = (int)($a['kpi_id'] ?? 0);
            if ($kpiId > 0 && !isset($kpis[$kpiId])) {
                $errors[] = "$line: choose one of your approved KPIs";
            }
            $day = pm_clean_date($a['day'] ?? '') ?: $monday;
            if ($day < $monday || $day > date('Y-m-d', (int)strtotime($monday . ' +6 days'))) {
                $errors[] = "$line: choose an end date in this week";
            }
            $from = pm_clean_date($a['start'] ?? '') ?: $day;
            if ($from < $monday || $from > $day) {
                $errors[] = "$line: the start date must be in this week, and not after the end date";
            }
            $hours = pm_number($a['planned_hours'] ?? '');
            if ($hours === false || ($hours !== null && ($hours < 0 || $hours > 80))) {
                $errors[] = "$line: planned hours must be between 0 and 80";
            }
            $row = ['title' => $title, 'kpi_id' => $kpiId ?: null, 'source' => $kpiId ? 'employee' : null, 'start_date' => $from < $day ? $from : null, 'task_date' => $day, 'planned_hours' => $hours, 'expected_deliverable' => pm_text($a['expected_deliverable'] ?? '', 500)];
            if ($send && !$planLocked && !$report && ($hours === null || $row['expected_deliverable'] === '')) {
                $errors[] = "$line: add the estimated hours and expected deliverable";
            }
        }
        if ($report) {
            $actualHours = pm_number($a['actual_hours'] ?? '');
            $value = pm_number($a['result_value'] ?? '');
            $link = pm_text($a['evidence_link'] ?? '', 500);
            if ($actualHours === false || ($actualHours !== null && ($actualHours < 0 || $actualHours > 80))) {
                $errors[] = "$line: actual hours must be between 0 and 80";
            }
            if ($value === false || ($value !== null && $value < 0)) {
                $errors[] = "$line: the KPI result must be a number, 0 or more";
            }
            if ($link !== '' && !preg_match('#^https?://#i', $link)) {
                $errors[] = "$line: the evidence link must start with http:// or https://";
            }
            $row += [
                'actual_hours' => $actualHours, 'result_value' => $row['kpi_id'] && $row['source'] === 'employee' ? $value : null, 'result_note' => pm_text($a['result_note'] ?? '', 5000), 'evidence_link' => $link,
                'status' => in_array($a['status'] ?? '', ['Pending', 'In Progress', 'Completed'], true) ? $a['status'] : 'Pending',
            ];
            if ($send && !in_array($a['status'] ?? '', ['Pending', 'In Progress', 'Completed'], true)) {
                $errors[] = "$line: choose the status";
            }
            if ($send && $row['result_note'] === '') {
                $errors[] = "$line: say what was achieved, or why it was not done";
            }
        }
        $rows[] = [$old ? $taskId : 0, $row, $old];
    }
    if ($send && !$rows && empty($post['include'])) {
        $errors[] = 'Add at least one activity';
    }
    if ($send && $report && !pm_reviewers_of($conn, $uid)) {
        $errors[] = 'You have no supervisor yet: ask HR to assign one';
    }
    if ($errors) {
        // Keep what was typed: the page fills the form from here once.
        $_SESSION['pm_week_old'] = ['week' => $monday, 'mode' => $mode, 'post' => array_intersect_key($post, array_flip(['activity', 'challenges', 'solutions', 'support_needed']))];
        return hr_result(false, 'Not saved yet. ' . implode('; ', array_slice(array_unique($errors), 0, 5)) . '.');
    }

    $conn->begin_transaction();
    try {
        $keep = [];
        foreach ($rows as [$taskId, $row, $old]) {
            $set = ['title' => $row['title'], 'kpi_source' => $row['source'], 'kpi_id' => $row['kpi_id'], 'start_date' => $row['start_date'], 'task_date' => $row['task_date'], 'planned_hours' => $row['planned_hours'], 'expected_deliverable' => $row['expected_deliverable']];
            if ($report) {
                $set += array_intersect_key($row, array_flip(['actual_hours', 'result_value', 'result_note', 'evidence_link', 'status']));
            }
            if ($taskId > 0) {
                if ($row['source'] !== 'appraisal') {
                    $set['kra_id'] = null;
                }
                $sql = 'UPDATE employee_tasks SET ' . implode(', ', array_map(fn($c) => "`$c` = ?", array_keys($set))) . ($report ? ", completed_at = IF(status = 'Completed', COALESCE(completed_at, NOW()), NULL)" : '') . ' WHERE task_id = ? AND pm_week_id = ?';
                hr_exec($conn, $sql, str_repeat('s', count($set)) . 'ii', array_merge(array_values($set), [$taskId, $weekId]));
            } else {
                $set += ['assigned_to' => $uid, 'created_by' => $uid, 'task_frequency' => 'Weekly', 'pm_week_id' => $weekId, 'unplanned' => $planLocked ? 1 : 0];
                $taskId = (int)hr_exec($conn, 'INSERT INTO employee_tasks (`' . implode('`, `', array_keys($set)) . '`) VALUES (' . implode(', ', array_fill(0, count($set), '?')) . ')', str_repeat('s', count($set)), array_values($set));
                if ($report && $row['status'] === 'Completed') {
                    hr_exec($conn, 'UPDATE employee_tasks SET completed_at = NOW() WHERE task_id = ?', 'i', [$taskId]);
                }
            }
            $keep[$taskId] = true;
            if ($report && !empty($old['part_of']) && $row['status'] !== 'Pending') {
                // A longer task moves on with its weekly share; a repeating one is ticked day by day on My Tasks.
                hr_exec($conn, "UPDATE employee_tasks SET status = ?, completed_at = IF(? = 'Completed', COALESCE(completed_at, NOW()), NULL) WHERE task_id = ? AND assigned_to = ? AND is_recurring = 0 AND status <> 'Cancelled'",
                    'ssii', [$row['status'], $row['status'], (int)$old['part_of'], $uid]);
            }
        }
        // Rows taken off the form leave the week; the task itself stays on My Tasks.
        foreach ($existing as $taskId => $t) {
            if (!isset($keep[$taskId]) && (!$planLocked || $t['unplanned'])) {
                hr_exec($conn, $t['part_of'] ? 'DELETE FROM employee_tasks WHERE task_id = ?' : 'UPDATE employee_tasks SET pm_week_id = NULL, unplanned = 0 WHERE task_id = ?', 'i', [$taskId]);
            }
        }
        $offered = !empty($post['include']) ? pm_loose_tasks($conn, $uid, $monday) : [];
        foreach (array_slice(array_unique(array_map('intval', (array)($post['include'] ?? []))), 0, PM_MAX_ACTIVITIES) as $taskId) {
            $t = $offered[$taskId] ?? null;
            if (!$t) {
                continue;
            }
            if ($t['how'] === 'task') {
                hr_exec($conn, 'UPDATE employee_tasks SET pm_week_id = ?, unplanned = ? WHERE task_id = ? AND assigned_to = ? AND pm_week_id IS NULL', 'iiii', [$weekId, $planLocked ? 1 : 0, $taskId, $uid]);
                continue;
            }
            hr_exec($conn, "INSERT INTO employee_tasks (title, details, assigned_to, created_by, kpi_source, kpi_id, kra_id, expected_deliverable, task_frequency, start_date, task_date, pm_week_id, unplanned, part_of)
                SELECT title, details, assigned_to, created_by, kpi_source, kpi_id, kra_id, expected_deliverable, 'Weekly', NULLIF(?, ?), ?, ?, ?, NULLIF(?, 0) FROM employee_tasks WHERE task_id = ?",
                'sssiiii', [$t['from'], $t['to'], $t['to'], $weekId, $planLocked ? 1 : 0, $t['how'] === 'part' ? $taskId : 0, $taskId]);
        }
        $status = $send ? ($report ? 'Submitted' : 'Planned') : $w['status'];
        // The supervisor and department at the time are kept with the record.
        hr_exec($conn, 'UPDATE pm_weeks SET status = ?, supervisor_id = NULLIF(?, 0), department_id = NULLIF(?, 0)'
            . ($send && !$report ? ', planned_at = NOW()' : '') . ($send && $report ? ', submitted_at = NOW()' : '')
            . ($report ? ", challenges = NULLIF(?, ''), solutions = NULLIF(?, ''), support_needed = NULLIF(?, '')" : '') . ' WHERE week_id = ?',
            'sii' . ($report ? 'sss' : '') . 'i',
            array_merge([$status, mr_supervisor_id($conn, $uid), dept_of_user($conn, $uid)], $report ? [pm_text($post['challenges'] ?? '', 5000), pm_text($post['solutions'] ?? '', 5000), pm_text($post['support_needed'] ?? '', 5000)] : [], [$weekId]));
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('pm_save_week: ' . $e->getMessage());
        return hr_result(false, 'The week could not be saved. Please try again.');
    }

    $message = 'Saved.';
    $ok = true;
    if ($report) {
        try {
            pm_store_evidence($conn, $weekId, $uid);
        } catch (InvalidArgumentException $e) {
            $ok = false;
            $message = 'Saved, but a file was not added: ' . $e->getMessage();
            if ($send) {
                hr_exec($conn, 'UPDATE pm_weeks SET status = ?, submitted_at = ? WHERE week_id = ?', 'ssi', [$w['status'], $w['submitted_at'], $weekId]);
                $send = false;
                $message .= ' The report was not sent.';
            }
        }
    }
    if ($send) {
        $label = pm_week_label($monday);
        pm_log($conn, 'week', $weekId, $report ? 'Report sent' : 'Plan sent', '', $uid);
        foreach (pm_reviewers_of($conn, $uid) as $person) {
            notify_user($person, $report ? 'Weekly report to review' : 'Weekly plan', $w['user_name'] . ($report ? ' sent the report for ' : ' sent the plan for ') . $label . '.', 'info', $weekId, 'pm_week');
        }
        $message = $report ? 'Report sent for review.' : 'Plan sent to your supervisor.';
    }
    return hr_result($ok, $message, ['id' => $weekId]);
}

/** Approve (adds the results to the KPIs) or return a weekly report. */
function pm_review_week(mysqli $conn, int $weekId, string $decision, string $comment, int $uid): array
{
    $w = pm_week($conn, $weekId);
    if (!$w || $w['status'] !== 'Submitted' || !pm_can_review_week($conn, $w, $uid) || !in_array($decision, ['Approved', 'Returned'], true)) {
        return hr_result(false, 'This report is not waiting for your review.');
    }
    $comment = pm_text($comment, 5000);
    if ($decision === 'Returned' && $comment === '') {
        return hr_result(false, 'Say what needs to change.');
    }
    $counted = 0;
    $conn->begin_transaction();
    try {
        $won = hr_exec($conn, "UPDATE pm_weeks SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_comment = NULLIF(?, '') WHERE week_id = ? AND status = 'Submitted'", 'sisi', [$decision, $uid, $comment, $weekId]);
        if ($won !== 1) {
            $conn->rollback();
            return hr_result(false, 'Someone else has already reviewed this report.');
        }
        if ($decision === 'Approved') {
            $touched = [];
            foreach (pm_week_tasks($conn, $weekId) as $t) {
                if ($t['kpi_source'] !== 'employee' || $t['result_value'] === null) {
                    continue;
                }
                $kpi = pm_kpi($conn, (int)$t['kpi_id']);
                if ($kpi && (int)$kpi['user_id'] === (int)$w['user_id'] && in_array($kpi['status'], ['Approved', 'Completed'], true) && (int)$kpi['fiscal_year'] === pm_week_year((string)$w['week_start'])) {
                    pm_add_result($conn, $kpi, $w, $t, $uid);
                    $touched[(int)$kpi['kpi_id']] = true;
                    $counted++;
                }
            }
            foreach (array_keys($touched) as $kpiId) {
                pm_recalc_kpi($conn, $kpiId);
            }
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('pm_review_week: ' . $e->getMessage());
        return hr_result(false, 'The review could not be saved.');
    }
    pm_log($conn, 'week', $weekId, $decision, $comment, $uid);
    $label = pm_week_label((string)$w['week_start']);
    notify_user((int)$w['user_id'], $decision === 'Approved' ? 'Weekly report approved' : 'Weekly report returned', "Your report for $label was " . strtolower($decision) . ($comment !== '' ? ': ' . mb_strimwidth($comment, 0, 200, '...') : '.'), $decision === 'Approved' ? 'success' : 'warning', $weekId, 'pm_week');
    return hr_result(true, $decision === 'Approved' ? 'Report approved. ' . $counted . ($counted === 1 ? ' result was' : ' results were') . ' added to the KPIs.' : 'Report returned.');
}

/** Take back an approval: the results stop counting (they are kept, marked void) and the person can correct the report. */
function pm_reopen_week(mysqli $conn, int $weekId, string $reason, int $uid): array
{
    $w = pm_week($conn, $weekId);
    $reason = pm_text($reason, 500);
    if (!$w || $w['status'] !== 'Approved' || !pm_can_review_week($conn, $w, $uid)) {
        return hr_result(false, 'You cannot reopen this report.');
    }
    if ($reason === '') {
        return hr_result(false, 'Say why the report is reopened.');
    }
    $conn->begin_transaction();
    try {
        $kpis = array_column(hr_rows($conn, 'SELECT DISTINCT kpi_id FROM pm_results WHERE week_id = ? AND voided_at IS NULL', 'i', [$weekId]), 'kpi_id');
        hr_exec($conn, 'UPDATE pm_results SET voided_at = NOW(), void_reason = ? WHERE week_id = ? AND voided_at IS NULL', 'si', [$reason, $weekId]);
        hr_exec($conn, "UPDATE pm_weeks SET status = 'Returned', reviewed_by = ?, reviewed_at = NOW(), review_comment = ? WHERE week_id = ?", 'isi', [$uid, $reason, $weekId]);
        foreach ($kpis as $kpiId) {
            pm_recalc_kpi($conn, (int)$kpiId);
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('pm_reopen_week: ' . $e->getMessage());
        return hr_result(false, 'The report could not be reopened.');
    }
    pm_log($conn, 'week', $weekId, 'Reopened', $reason, $uid);
    notify_user((int)$w['user_id'], 'Weekly report reopened', 'Your report for ' . pm_week_label((string)$w['week_start']) . ' was reopened: ' . $reason, 'warning', $weekId, 'pm_week');
    return hr_result(true, 'Report reopened. Its results no longer count until it is approved again.');
}

function pm_comment_week(mysqli $conn, int $weekId, string $comment, int $uid): array
{
    $w = pm_week($conn, $weekId);
    $comment = pm_text($comment, 2000);
    if (!$w || $comment === '' || !pm_can_read_week($conn, $w, $uid)) {
        return hr_result(false, 'Write a comment first.');
    }
    pm_log($conn, 'week', $weekId, 'Comment', $comment, $uid);
    foreach ((int)$w['user_id'] === $uid ? pm_reviewers_of($conn, $uid) : [(int)$w['user_id']] as $person) {
        notify_user($person, 'Comment on a weekly plan', mb_strimwidth($comment, 0, 200, '...'), 'info', $weekId, 'pm_week');
    }
    return hr_result(true, 'Comment added.');
}

/** Weekly reports waiting for this person: their team's, the Executive Director's (Board Chair), and for HR those of staff without a supervisor. */
function pm_weeks_waiting(mysqli $conn, int $uid): array
{
    $rows = hr_rows($conn, PM_WEEK_SELECT . " WHERE w.status = 'Submitted' AND w.user_id <> ? ORDER BY w.submitted_at", 'i', [$uid]);
    return array_values(array_filter($rows, function ($w) use ($conn, $uid) {
        $owner = (int)$w['user_id'];
        if (kpi_is_private($conn, $owner)) {
            return kpi_is_board_chair();
        }
        $supervisor = mr_supervisor_id($conn, $owner);
        return $supervisor === $uid || ($supervisor <= 0 && pm_can_manage());
    }));
}

/* ---- Evidence files ------------------------------------------------- */

function pm_evidence_dir(int $weekId): string
{
    return dirname(__DIR__) . '/uploads/performance_evidence/' . $weekId;
}

function pm_evidence(mysqli $conn, int $weekId): array
{
    return hr_rows($conn, 'SELECT * FROM pm_evidence WHERE week_id = ? ORDER BY evidence_id', 'i', [$weekId]);
}

/** Stores $_FILES['evidence'] with the week. @throws InvalidArgumentException */
function pm_store_evidence(mysqli $conn, int $weekId, int $uid): void
{
    require_once __DIR__ . '/voucher-attachments.php'; // the same checks as other uploads
    $files = pvf_incoming('evidence');
    if (!$files) {
        return;
    }
    if (count(pm_evidence($conn, $weekId)) + count($files) > PVF_MAX_FILES) {
        throw new InvalidArgumentException('a week can have ' . PVF_MAX_FILES . ' files at most.');
    }
    $dir = pm_evidence_dir($weekId);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new InvalidArgumentException('the file could not be stored.');
    }
    foreach ($files as $f) {
        $stored = bin2hex(random_bytes(16)) . '.' . $f['ext'];
        if (!move_uploaded_file($f['tmp'], $dir . '/' . $stored)) {
            throw new InvalidArgumentException($f['name'] . ' could not be stored.');
        }
        hr_exec($conn, 'INSERT INTO pm_evidence (week_id, original_name, stored_name, mime_type, file_size, uploaded_by) VALUES (?, ?, ?, ?, ?, ?)', 'isssii', [$weekId, mb_substr($f['name'], 0, 255), $stored, $f['mime'], $f['size'], $uid]);
    }
}

function pm_remove_evidence(mysqli $conn, int $evidenceId, int $uid): array
{
    $f = hr_row($conn, "SELECT e.*, w.user_id, w.status FROM pm_evidence e JOIN pm_weeks w ON w.week_id = e.week_id WHERE e.evidence_id = ?", 'i', [$evidenceId]);
    if (!$f || (int)$f['user_id'] !== $uid || !in_array($f['status'], ['Draft', 'Planned', 'Returned'], true)) {
        return hr_result(false, 'This file cannot be removed.');
    }
    hr_exec($conn, 'DELETE FROM pm_evidence WHERE evidence_id = ?', 'i', [$evidenceId]);
    @unlink(pm_evidence_dir((int)$f['week_id']) . '/' . basename((string)$f['stored_name']));
    return hr_result(true, 'File removed.');
}

/* ---- Text for the monthly report ------------------------------------ */

/** What the month's weekly reports already say, for a new monthly report: section => text. */
function pm_month_text(mysqli $conn, int $userId, string $period): array
{
    $out = ['achievements' => [], 'activities' => [], 'challenges' => [], 'support_needed' => []];
    foreach (hr_rows($conn, "SELECT * FROM pm_weeks WHERE user_id = ? AND status IN ('Submitted', 'Approved') AND DATE_FORMAT(DATE_ADD(week_start, INTERVAL 4 DAY), '%Y-%m') = ? ORDER BY week_start", 'is', [$userId, $period]) as $w) {
        foreach (pm_week_tasks($conn, (int)$w['week_id']) as $t) {
            $kpi = $t['kpi_title'] ? html_entity_decode((string)$t['kpi_title'], ENT_QUOTES) : '';
            if ($t['status'] === 'Completed' || $t['result_value'] !== null) {
                $out['achievements'][] = '- ' . trim((string)$t['result_note']) . ($kpi !== '' ? ' (KPI: ' . $kpi . ($t['result_value'] !== null ? ', ' . pm_num($t['result_value']) . ' ' . $t['kpi_unit'] : '') . ')' : '');
            }
            $out['activities'][] = '- ' . task_dates_label($t) . ': ' . $t['title'];
        }
        if (trim((string)$w['challenges']) !== '') {
            $out['challenges'][] = '- ' . trim((string)$w['challenges']) . (trim((string)$w['solutions']) !== '' ? ' Solution: ' . trim((string)$w['solutions']) : '');
        }
        if (trim((string)$w['support_needed']) !== '') {
            $out['support_needed'][] = '- ' . trim((string)$w['support_needed']);
        }
    }
    return array_filter(array_map(fn($lines) => implode("\n", $lines), $out));
}

/* ---- Who has to report weekly --------------------------------------- */

/** 'all', or the department ids where weekly reporting has started (HR sets this on Team Performance). */
function pm_weekly_scope(mysqli $conn): string|array
{
    $v = trim((string)(hr_row($conn, "SELECT setting_value FROM system_settings WHERE setting_key = 'pm_weekly_departments'")['setting_value'] ?? ''));
    return $v === 'all' ? 'all' : array_values(array_filter(array_map('intval', explode(',', $v))));
}

function pm_save_weekly_scope(mysqli $conn, array $post, int $uid): array
{
    if (!pm_can_manage()) {
        return hr_result(false, 'Only HR can change this.');
    }
    $value = ($post['scope'] ?? '') === 'all' ? 'all' : implode(',', array_filter(array_map('intval', (array)($post['departments'] ?? []))));
    $exists = hr_row($conn, "SELECT 1 AS x FROM system_settings WHERE setting_key = 'pm_weekly_departments'");
    $ok = $exists
        ? hr_exec($conn, "UPDATE system_settings SET setting_value = ? WHERE setting_key = 'pm_weekly_departments'", 's', [$value])
        : hr_exec($conn, "INSERT INTO system_settings (setting_key, setting_value, description) VALUES ('pm_weekly_departments', ?, 'Departments that report weekly (all, or ids)')", 's', [$value]);
    log_action($uid, 'Weekly reporting scope', 'system_settings', 0, $value === '' ? 'none' : $value);
    return $ok === false ? hr_result(false, 'It could not be saved.') : hr_result(true, 'Saved. Reminders go to the staff chosen here.');
}

/** hr_employees(), with the HR tables it reads made sure of. */
function pm_staff(mysqli $conn, array $filters = []): array
{
    return hr_ensure_schema($conn) ? hr_employees($conn, $filters) : [];
}

/** Staff expected to report weekly (hr_employees rows); the Executive Director is not chased. */
function pm_weekly_staff(mysqli $conn): array
{
    $scope = pm_weekly_scope($conn);
    return array_values(array_filter(pm_staff($conn), fn($p) => ($scope === 'all' || in_array((int)($p['department_id'] ?? 0), $scope, true)) && !kpi_is_private($conn, (int)$p['user_id'])));
}
