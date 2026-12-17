<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Departments and KPI categories (lookup lists used across HR and KPIs)
|--------------------------------------------------------------------------
| Both tables existed in the database but nothing in the IMS could add to
| them, so an empty list blocked staff everywhere: the required Department
| on My Employee Profile, and with it My KPIs / Create KPI. Managed on the
| Departments page (legacy/departments.php).
|
| The existing tables are only extended (missing columns added), never
| recreated. Departments are never archived: a department still in use is
| merged into another one before it is deleted, so every existing
| "SELECT * FROM departments" keeps working unchanged.
*/

require_once __DIR__ . '/hr.php';

const DEPT_DEFAULT_KPI_CATEGORIES = [
    ['Programme Delivery', 'PRG', 'Results of the programmes, projects and activities you run.'],
    ['Operations & Administration', 'OPS', 'Processes, systems, procurement, assets and logistics.'],
    ['Finance & Compliance', 'FIN', 'Budgets, spending, reporting deadlines and audit findings.'],
    ['Partnerships & Resource Mobilisation', 'PRT', 'Partners, funders, proposals and funds raised.'],
    ['Monitoring, Evaluation & Learning', 'MEL', 'Data quality, reports, evaluations and learning products.'],
    ['Communications & Visibility', 'COM', 'Content, campaigns, media and audience reach.'],
    ['People & Culture', 'PPL', 'Team management, recruitment, wellbeing and policies.'],
    ['Personal Development', 'DEV', 'Skills, training and certifications you will complete.'],
];

function dept_can_manage(): bool
{
    return ims_allowed('departments.manage', ['Administrator', 'HR'], 'Add, rename, merge and delete departments');
}

function dept_can_manage_categories(): bool
{
    return ims_allowed('kpis.categories', ['Administrator', 'HR', 'MEAL Lead'], 'Add, rename and delete KPI categories');
}

/** Columns of a table (lower-case name => true); empty when it does not exist. */
function dept_columns(mysqli $conn, string $table): array
{
    $cols = [];
    try {
        $res = $conn->query('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`');
        while ($res && ($r = $res->fetch_assoc())) {
            $cols[strtolower((string)$r['Field'])] = true;
        }
    } catch (Throwable $e) {
        return [];
    }
    return $cols;
}

/** Create the two lookup tables if missing and add the columns this module uses. */
function dept_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        $conn->query("CREATE TABLE IF NOT EXISTS departments (
            department_id INT NOT NULL AUTO_INCREMENT,
            department_name VARCHAR(150) NOT NULL,
            department_code VARCHAR(20) NULL,
            PRIMARY KEY (department_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $add = [
            'department_code' => 'VARCHAR(20) NULL',
            'description' => 'TEXT NULL',
            'head_user_id' => 'INT NULL',
        ];
        $cols = dept_columns($conn, 'departments');
        foreach ($add as $col => $def) {
            if ($cols && !isset($cols[$col])) {
                $conn->query("ALTER TABLE departments ADD COLUMN $col $def");
            }
        }

        $conn->query("CREATE TABLE IF NOT EXISTS kpi_categories (
            category_id INT NOT NULL AUTO_INCREMENT,
            category_name VARCHAR(150) NOT NULL,
            category_code VARCHAR(20) NULL,
            description TEXT NULL,
            PRIMARY KEY (category_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $cols = dept_columns($conn, 'kpi_categories');
        foreach (['category_code' => 'VARCHAR(20) NULL', 'description' => 'TEXT NULL'] as $col => $def) {
            if ($cols && !isset($cols[$col])) {
                $conn->query("ALTER TABLE kpi_categories ADD COLUMN $col $def");
            }
        }
        return $ready = true;
    } catch (Throwable $e) {
        error_log('dept_ensure_schema failed: ' . $e->getMessage());
        return $ready = false;
    }
}

/* ======================================================================
 | Departments
 * ==================================================================== */

/** Every department with its head, staff count and KPI count. */
function dept_list(mysqli $conn): array
{
    dept_ensure_schema($conn);
    $cols = dept_columns($conn, 'departments');
    $head = isset($cols['head_user_id']) ? 'd.head_user_id, h.full_name AS head_name' : 'NULL AS head_user_id, NULL AS head_name';
    $headJoin = isset($cols['head_user_id']) ? 'LEFT JOIN users h ON h.user_id = d.head_user_id' : '';
    $desc = isset($cols['description']) ? 'd.description' : 'NULL AS description';
    $code = isset($cols['department_code']) ? 'd.department_code' : 'NULL AS department_code';
    return hr_rows(
        $conn,
        "SELECT d.department_id, d.department_name, $code, $desc, $head,
                (SELECT COUNT(*) FROM employee_directory ed WHERE ed.department_id = d.department_id) AS staff_count,
                (SELECT COUNT(*) FROM kpis k WHERE k.department_id = d.department_id) AS kpi_count
           FROM departments d $headJoin
          ORDER BY d.department_name"
    );
}

function dept_get(mysqli $conn, int $id): ?array
{
    return $id > 0 ? hr_row($conn, 'SELECT * FROM departments WHERE department_id = ?', 'i', [$id]) : null;
}

/** The department on a user's employee profile, or 0. */
function dept_of_user(mysqli $conn, int $userId): int
{
    $r = hr_row($conn, 'SELECT department_id FROM employee_directory WHERE user_id = ? ORDER BY employee_id DESC LIMIT 1', 'i', [$userId]);
    return (int)($r['department_id'] ?? 0);
}

/**
 * Set a user's department on their employee profile (0 = none). Someone with
 * no profile yet gets a Draft one, which they complete on My Employee Profile.
 * Returns '' or why it was not saved.
 */
function dept_set_user(mysqli $conn, int $userId, string $fullName, int $departmentId, int $actorId): string
{
    if ($departmentId > 0 && !dept_get($conn, $departmentId)) {
        return 'that department no longer exists.';
    }
    $emp = hr_row($conn, 'SELECT employee_id, department_id FROM employee_directory WHERE user_id = ? ORDER BY employee_id DESC LIMIT 1', 'i', [$userId]);
    $old = (int)($emp['department_id'] ?? 0);
    if ($old === $departmentId) {
        return '';
    }
    $value = $departmentId > 0 ? $departmentId : null;
    try {
        if ($emp) {
            $employeeId = (int)$emp['employee_id'];
            $ok = hr_exec($conn, 'UPDATE employee_directory SET department_id = ? WHERE employee_id = ?', 'ii', [$value, $employeeId]);
        } else {
            $ok = hr_exec($conn, "INSERT INTO employee_directory (user_id, full_name, department_id, status) VALUES (?, ?, ?, 'Draft')", 'isi', [$userId, $fullName, $value]);
            $employeeId = (int)$ok;
        }
    } catch (Throwable $e) {
        error_log('departments: department for user ' . $userId . ': ' . $e->getMessage());
        $ok = false;
    }
    if ($ok === false) {
        return $emp ? 'please try again.' : 'ask them to start My Employee Profile first.';
    }
    if ($employeeId > 0) {
        hr_exec($conn, 'INSERT INTO employee_directory_history (employee_id, field_name, old_value, new_value, changed_by) VALUES (?, ?, ?, ?, ?)',
            'isssi', [$employeeId, 'department_id', (string)($old ?: ''), (string)($departmentId ?: ''), $actorId]);
    }
    return '';
}

/** Staff of one department (for the "who is in it" list). */
function dept_members(mysqli $conn, int $id): array
{
    return hr_rows(
        $conn,
        'SELECT ed.user_id, ed.full_name, ed.job_title, ed.status FROM employee_directory ed WHERE ed.department_id = ? ORDER BY ed.full_name',
        'i',
        [$id]
    );
}

/** Add (id 0) or update a department. */
function dept_save(mysqli $conn, array $post, int $uid): array
{
    $id = (int)($post['department_id'] ?? 0);
    $name = trim(preg_replace('/\s+/', ' ', (string)($post['department_name'] ?? '')));
    $code = strtoupper(trim((string)($post['department_code'] ?? '')));
    $desc = trim((string)($post['description'] ?? ''));
    $head = (int)($post['head_user_id'] ?? 0) ?: null;

    if ($name === '' || mb_strlen($name) > 150) {
        return hr_result(false, 'Enter a department name (up to 150 characters).');
    }
    if ($code !== '' && !preg_match('/^[A-Z0-9&\-]{1,20}$/', $code)) {
        return hr_result(false, 'The short code may use letters, numbers, & and - only (up to 20).');
    }
    $dup = hr_row($conn, 'SELECT department_id FROM departments WHERE LOWER(department_name) = LOWER(?) AND department_id <> ?', 'si', [$name, $id]);
    if ($dup) {
        return hr_result(false, 'A department called "' . $name . '" already exists.');
    }
    if ($id > 0 && !dept_get($conn, $id)) {
        return hr_result(false, 'That department no longer exists.');
    }

    $cols = dept_columns($conn, 'departments');
    $set = ['department_name' => [$name, 's']];
    if (isset($cols['department_code'])) {
        $set['department_code'] = [$code !== '' ? $code : null, 's'];
    }
    if (isset($cols['description'])) {
        $set['description'] = [$desc !== '' ? $desc : null, 's'];
    }
    if (isset($cols['head_user_id'])) {
        $set['head_user_id'] = [$head, 'i'];
    }
    $types = implode('', array_column($set, 1));
    $values = array_column($set, 0);

    if ($id > 0) {
        $ok = hr_exec(
            $conn,
            'UPDATE departments SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($set))) . ' WHERE department_id = ?',
            $types . 'i',
            array_merge($values, [$id])
        );
        $verb = 'updated';
    } else {
        $ok = hr_exec(
            $conn,
            'INSERT INTO departments (' . implode(', ', array_keys($set)) . ') VALUES (' . implode(', ', array_fill(0, count($set), '?')) . ')',
            $types,
            $values
        );
        $id = (int)$ok;
        $verb = 'added';
    }
    if ($ok === false) {
        return hr_result(false, 'The department could not be saved. Please try again.');
    }
    if (function_exists('log_action')) {
        log_action($uid, 'Department ' . $verb, 'departments', $id, $name);
    }
    return hr_result(true, 'Department "' . $name . '" ' . $verb . '.');
}

/**
 * Delete a department. One that still has staff or KPIs is first moved into
 * $mergeInto (required in that case), so nobody is left without one.
 */
function dept_delete(mysqli $conn, int $id, int $mergeInto, int $uid): array
{
    $dept = dept_get($conn, $id);
    if (!$dept) {
        return hr_result(false, 'That department no longer exists.');
    }
    $inUse = (int)(hr_row($conn, 'SELECT (SELECT COUNT(*) FROM employee_directory WHERE department_id = ?) + (SELECT COUNT(*) FROM kpis WHERE department_id = ?) AS n', 'ii', [$id, $id])['n'] ?? 0);
    $target = null;
    if ($inUse > 0) {
        $target = $mergeInto !== $id ? dept_get($conn, $mergeInto) : null;
        if (!$target) {
            return hr_result(false, '"' . $dept['department_name'] . '" still has staff or KPIs. Choose the department to move them to.');
        }
        foreach (['employee_directory', 'kpis'] as $table) {
            hr_exec($conn, "UPDATE $table SET department_id = ? WHERE department_id = ?", 'ii', [$mergeInto, $id]);
        }
        // Other modules that keep a department id (only if the column exists).
        foreach (['activity_plans', 'it_support_tickets', 'requisitions', 'payment_vouchers'] as $table) {
            if (isset(dept_columns($conn, $table)['department_id'])) {
                hr_exec($conn, "UPDATE $table SET department_id = ? WHERE department_id = ?", 'ii', [$mergeInto, $id]);
            }
        }
    }
    if (hr_exec($conn, 'DELETE FROM departments WHERE department_id = ?', 'i', [$id]) === false) {
        return hr_result(false, 'The department could not be deleted. It may still be linked to other records.');
    }
    if (function_exists('log_action')) {
        log_action($uid, 'Department deleted', 'departments', $id, $dept['department_name'] . ($target ? ' (merged into ' . $target['department_name'] . ')' : ''));
    }
    return hr_result(true, $target
        ? '"' . $dept['department_name'] . '" deleted; its staff and KPIs moved to "' . $target['department_name'] . '".'
        : '"' . $dept['department_name'] . '" deleted.');
}

/* ======================================================================
 | KPI categories
 * ==================================================================== */

/** KPI categories, seeding a starter list the first time the table is empty. */
function kpi_category_list(mysqli $conn, bool $withCounts = false): array
{
    dept_ensure_schema($conn);
    $count = $withCounts ? ', (SELECT COUNT(*) FROM kpis k WHERE k.category_id = c.category_id) AS kpi_count' : '';
    $rows = hr_rows($conn, "SELECT c.* $count FROM kpi_categories c ORDER BY c.category_name");
    if (!$rows && !hr_row($conn, 'SELECT 1 AS x FROM kpi_categories LIMIT 1')) {
        $cols = dept_columns($conn, 'kpi_categories');
        foreach (DEPT_DEFAULT_KPI_CATEGORIES as [$name, $code, $desc]) {
            if (isset($cols['category_code'], $cols['description'])) {
                hr_exec($conn, 'INSERT INTO kpi_categories (category_name, category_code, description) VALUES (?, ?, ?)', 'sss', [$name, $code, $desc]);
            } else {
                hr_exec($conn, 'INSERT INTO kpi_categories (category_name) VALUES (?)', 's', [$name]);
            }
        }
        $rows = hr_rows($conn, "SELECT c.* $count FROM kpi_categories c ORDER BY c.category_name");
    }
    return $rows;
}

function kpi_category_save(mysqli $conn, array $post, int $uid): array
{
    $id = (int)($post['category_id'] ?? 0);
    $name = trim(preg_replace('/\s+/', ' ', (string)($post['category_name'] ?? '')));
    $code = strtoupper(trim((string)($post['category_code'] ?? '')));
    $desc = trim((string)($post['description'] ?? ''));
    if ($name === '' || mb_strlen($name) > 150) {
        return hr_result(false, 'Enter a category name (up to 150 characters).');
    }
    if (hr_row($conn, 'SELECT category_id FROM kpi_categories WHERE LOWER(category_name) = LOWER(?) AND category_id <> ?', 'si', [$name, $id])) {
        return hr_result(false, 'A KPI category called "' . $name . '" already exists.');
    }
    $cols = dept_columns($conn, 'kpi_categories');
    $set = ['category_name' => $name];
    if (isset($cols['category_code'])) {
        $set['category_code'] = $code !== '' ? mb_substr($code, 0, 20) : null;
    }
    if (isset($cols['description'])) {
        $set['description'] = $desc !== '' ? $desc : null;
    }
    $types = str_repeat('s', count($set));
    if ($id > 0) {
        $ok = hr_exec($conn, 'UPDATE kpi_categories SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($set))) . ' WHERE category_id = ?', $types . 'i', array_merge(array_values($set), [$id]));
    } else {
        $ok = hr_exec($conn, 'INSERT INTO kpi_categories (' . implode(', ', array_keys($set)) . ') VALUES (' . implode(', ', array_fill(0, count($set), '?')) . ')', $types, array_values($set));
    }
    if ($ok === false) {
        return hr_result(false, 'The category could not be saved. Please try again.');
    }
    if (function_exists('log_action')) {
        log_action($uid, $id > 0 ? 'KPI category updated' : 'KPI category added', 'kpi_categories', $id ?: (int)$ok, $name);
    }
    return hr_result(true, 'KPI category "' . $name . '" ' . ($id > 0 ? 'updated.' : 'added.'));
}

function kpi_category_delete(mysqli $conn, int $id, int $moveTo, int $uid): array
{
    $cat = hr_row($conn, 'SELECT * FROM kpi_categories WHERE category_id = ?', 'i', [$id]);
    if (!$cat) {
        return hr_result(false, 'That category no longer exists.');
    }
    $used = (int)(hr_row($conn, 'SELECT COUNT(*) AS n FROM kpis WHERE category_id = ?', 'i', [$id])['n'] ?? 0);
    if ($used > 0) {
        if ($moveTo === $id || !hr_row($conn, 'SELECT category_id FROM kpi_categories WHERE category_id = ?', 'i', [$moveTo])) {
            return hr_result(false, '"' . $cat['category_name'] . '" is used by ' . $used . ' KPI(s). Choose the category to move them to.');
        }
        hr_exec($conn, 'UPDATE kpis SET category_id = ? WHERE category_id = ?', 'ii', [$moveTo, $id]);
        if (isset(dept_columns($conn, 'activity_plans')['category_id'])) {
            hr_exec($conn, 'UPDATE activity_plans SET category_id = ? WHERE category_id = ?', 'ii', [$moveTo, $id]);
        }
    }
    if (hr_exec($conn, 'DELETE FROM kpi_categories WHERE category_id = ?', 'i', [$id]) === false) {
        return hr_result(false, 'The category could not be deleted. It may still be linked to other records.');
    }
    if (function_exists('log_action')) {
        log_action($uid, 'KPI category deleted', 'kpi_categories', $id, (string)$cat['category_name']);
    }
    return hr_result(true, 'KPI category "' . $cat['category_name'] . '" deleted.');
}
