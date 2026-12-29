<?php
declare(strict_types=1);

/*
| Tests for planning and performance: legacy/includes/performance.php, management-actions.php,
| quarter-appraisals.php and org-dashboards.php.
| Needs a THROWAWAY database (never the real one; the test creates and fills tables):
|   PERF_TEST_DB_PORT=33999 php -d extension=mysqli tests/performance-test.php
|   (optional PERF_TEST_DB_HOST, _USER, _PASS, _NAME; default name perftest)
| Sends no email.
*/

$port = (int)getenv('PERF_TEST_DB_PORT');
if ($port === 0) {
    exit("Set PERF_TEST_DB_PORT to a throwaway database server.\n");
}
define('DB_HOST', getenv('PERF_TEST_DB_HOST') ?: '127.0.0.1');
define('DB_PORT', $port);
define('DB_USER', getenv('PERF_TEST_DB_USER') ?: 'root');
define('DB_PASS', getenv('PERF_TEST_DB_PASS') ?: 'x');
define('DB_NAME', getenv('PERF_TEST_DB_NAME') ?: 'perftest');

$root = dirname(__DIR__) . '/legacy/includes/';
require_once $root . 'config.php';
require_once $root . 'performance.php';
require_once $root . 'org-dashboards.php';

$fails = 0;
function check(bool $ok, string $label, mixed $got = null): void
{
    global $fails;
    $fails += $ok ? 0 : 1;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . ($ok || $got === null ? '' : ' | got ' . json_encode($got)) . "\n";
}
function as_user(int $id): int
{
    global $conn;
    $u = hr_row($conn, 'SELECT * FROM users WHERE user_id = ?', 'i', [$id]);
    $_SESSION['user_id'] = $id;
    $_SESSION['role'] = $u['role'];
    $_SESSION['full_name'] = $u['full_name'];
    ims_perm_ensure_tables($conn);
    ims_perm_role_grants($conn, $u['role'], true); // a new request in real use
    return $id;
}

$conn = db_connect();
if ($conn->query("SHOW TABLES LIKE 'users'")->num_rows > 0) {
    exit("This database already has a users table. Use an empty one.\n");
}
$quarters = '';
foreach ([1, 2, 3, 4] as $n) {
    $quarters .= "q{$n}_target DECIMAL(15,2) DEFAULT 0, q{$n}_actual DECIMAL(15,2) NULL, q{$n}_status ENUM('Not Started','In Progress','Completed','Delayed') DEFAULT 'Not Started', q{$n}_achievement DECIMAL(5,2) NULL, ";
}
$task = file_get_contents(dirname(__DIR__) . '/database/migrations/2026_10_09_my_tasks.sql');
foreach ([
    'CREATE TABLE users (user_id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(100), full_name VARCHAR(200), email VARCHAR(150), password VARCHAR(255), role VARCHAR(100), phone VARCHAR(20), profile_image VARCHAR(200) NULL, is_active TINYINT DEFAULT 1, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, last_login DATETIME NULL)',
    'CREATE TABLE departments (department_id INT AUTO_INCREMENT PRIMARY KEY, department_name VARCHAR(150), head_user_id INT NULL, description TEXT NULL)',
    'CREATE TABLE employee_directory (employee_id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, full_name VARCHAR(200), job_title VARCHAR(100), department_id INT NULL, supervisor_id INT NULL, status VARCHAR(20), start_date DATE NULL, contract_end_date DATE NULL, contract_type VARCHAR(50), company_email VARCHAR(100), phone VARCHAR(30), date_of_birth DATE NULL'
        . implode('', array_map(fn($c) => ", $c VARCHAR(255) NULL", array_keys(HR_DOCS))) . ')',
    "CREATE TABLE kpis (kpi_id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, department_id INT NULL, fiscal_year INT, category_id INT NULL, kpi_title VARCHAR(255), kpi_description TEXT, measurement_criteria TEXT, target_value DECIMAL(15,2), unit_of_measure VARCHAR(50), weight_percentage DECIMAL(5,2), $quarters overall_achievement DECIMAL(5,2) NULL,
        status ENUM('Draft','Submitted','Under Review','Approved','Rejected','Completed') DEFAULT 'Draft', submitted_at DATETIME NULL, reviewed_by INT NULL, reviewed_at DATETIME NULL, approved_by INT NULL, approved_at DATETIME NULL, rejection_reason TEXT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NULL)",
    'CREATE TABLE notifications (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, title VARCHAR(255), message TEXT, type VARCHAR(20), reference_id INT, reference_type VARCHAR(50), is_read TINYINT DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE system_settings (setting_id INT AUTO_INCREMENT PRIMARY KEY, setting_key VARCHAR(100) UNIQUE, setting_value TEXT, description TEXT)',
    'CREATE TABLE audit_log (log_id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, action VARCHAR(100), table_name VARCHAR(100), record_id INT, details TEXT, ip_address VARCHAR(50), created_at DATETIME DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE menu_items (menu_id INT AUTO_INCREMENT PRIMARY KEY, page VARCHAR(150), icon VARCHAR(50), label VARCHAR(100), category VARCHAR(50), sort_order INT DEFAULT 0, is_active TINYINT DEFAULT 1)',
    'CREATE TABLE menu_role_permissions (menu_id INT, role VARCHAR(100), PRIMARY KEY (menu_id, role))',
    'CREATE TABLE menu_relocations_applied (relocation_key VARCHAR(191) PRIMARY KEY, applied_at DATETIME DEFAULT CURRENT_TIMESTAMP)',
    substr($task, strpos($task, 'CREATE TABLE'), strpos($task, ';') - strpos($task, 'CREATE TABLE')),
    'ALTER TABLE employee_tasks ADD COLUMN task_due_at DATETIME NULL, ADD COLUMN is_recurring TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN recurrence_days VARCHAR(30) NULL, ADD COLUMN recurrence_end_date DATE NULL, ADD COLUMN recurrence_parent_id INT UNSIGNED NULL, ADD COLUMN reminder_time TIME NULL, ADD COLUMN reminder_at DATETIME NULL, ADD COLUMN reminder_sent_at DATETIME NULL',
    "INSERT INTO users (user_id, full_name, email, role) VALUES (1,'Admin One','a@example.test','Administrator'),(2,'Ed Two','ed@example.test','Executive Director'),(3,'Head Three','h@example.test','Programs Lead'),(4,'Staff Four','s4@example.test','Staff'),(5,'Staff Five','s5@example.test','Staff'),(6,'Hr Six','hr@example.test','HR'),(7,'Chair Seven','c@example.test','Board Chair'),(8,'Manager Eight','pm@example.test','Program Manager')",
    "INSERT INTO departments (department_id, department_name, head_user_id) VALUES (1,'Programs',3),(2,'Finance',NULL)",
    "INSERT INTO employee_directory (user_id, full_name, department_id, supervisor_id, status) VALUES (3,'Head Three',1,2,'Approved'),(4,'Staff Four',1,3,'Approved'),(5,'Staff Five',1,3,'Approved'),(8,'Manager Eight',2,2,'Approved'),(2,'Ed Two',NULL,NULL,'Approved'),(6,'Hr Six',2,2,'Approved')",
] as $sql) {
    if (!$conn->query($sql)) {
        exit("Setup failed: {$conn->error}\n$sql\n");
    }
}
$_SESSION = [];
ims_custom_roles($conn);
ims_roles_ensure_table($conn);
$conn->query("INSERT INTO ims_roles (role_name, base_role) VALUES ('Board Chair', 'Donor/Partner')");
ims_custom_roles($conn, true);
$ok = static fn(array $r): bool => $r['ok'];

echo "Set up\n";
check(pm_ensure_schema($conn), 'tables are created');
$monday = pm_monday();
$year = pm_week_year($monday);
$kpi = static function (int $user, string $title, float $target, array $q, string $unit, float $weight, string $status = 'Approved') use ($conn, $year): int {
    return (int)hr_exec($conn, 'INSERT INTO kpis (user_id, department_id, fiscal_year, kpi_title, target_value, unit_of_measure, weight_percentage, q1_target, q2_target, q3_target, q4_target, measurement_criteria, status) VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        'iisdsdddddss', [$user, $year, $title, $target, $unit, $weight, $q[0], $q[1], $q[2], $q[3], 'count', $status]);
};

echo "Plans\n";
as_user(4);
check(!$ok(pm_create_plan($conn, ['plan_type' => 'Strategic', 'start_year' => $year, 'end_year' => $year + 2], 4)), 'staff cannot start the strategic plan');
as_user(2);
$s = pm_create_plan($conn, ['plan_type' => 'Strategic', 'start_year' => $year, 'end_year' => $year + 2], 2);
check($ok($s), 'the Executive Director starts it', $s);
$sid = $s['id'];
check(!$ok(pm_create_plan($conn, ['plan_type' => 'Strategic', 'start_year' => $year + 1, 'end_year' => $year + 3], 2)), 'overlapping strategic plans are refused');
check($ok(pm_save_item($conn, ['plan_id' => $sid, 'kind' => 'Goal', 'code' => '1', 'title' => 'Goal one'], 2)), 'goal');
$goal = (int)$conn->query('SELECT MAX(item_id) FROM pm_items')->fetch_row()[0];
check(!$ok(pm_save_item($conn, ['plan_id' => $sid, 'kind' => 'Objective', 'title' => 'No goal'], 2)), 'an objective needs its goal');
pm_save_item($conn, ['plan_id' => $sid, 'kind' => 'Objective', 'code' => '1.1', 'title' => 'Objective', 'parent_id' => $goal], 2);
$objective = (int)$conn->query('SELECT MAX(item_id) FROM pm_items')->fetch_row()[0];
$r = pm_save_item($conn, ['plan_id' => $sid, 'kind' => 'Indicator', 'code' => '1.1.1', 'title' => 'People trained', 'parent_id' => $objective, 'unit' => 'people', 'year_target' => [$year => '1,000']], 2);
check($ok($r), 'indicator with a yearly target', $r);
$indicator = (int)$conn->query('SELECT MAX(item_id) FROM pm_items')->fetch_row()[0];
check($ok(pm_submit_plan($conn, $sid, 2)), 'submitted');
check((int)$conn->query("SELECT COUNT(*) FROM notifications WHERE user_id = 7 AND reference_type = 'pm_plan'")->fetch_row()[0] === 1, 'the Board Chair is told');
check(!$ok(pm_decide_plan($conn, $sid, 'Approved', '', 2)), 'the Executive Director cannot approve the strategic plan');
as_user(7);
check(!$ok(pm_decide_plan($conn, $sid, 'Returned', '', 7)), 'returning needs a comment');
check($ok(pm_decide_plan($conn, $sid, 'Approved', '', 7)), 'the Board Chair approves it');
as_user(6);
$oid = pm_create_plan($conn, ['plan_type' => 'Organizational', 'start_year' => $year], 6)['id'];
check($ok(pm_save_item($conn, ['plan_id' => $oid, 'code' => 'OP1', 'title' => 'Train people', 'unit' => 'people', 'target' => 400, 'budget' => '5,000,000'], 6)), 'organizational deliverable');
$orgItem = (int)$conn->query('SELECT MAX(item_id) FROM pm_items')->fetch_row()[0];
check(!$ok(pm_submit_plan($conn, $oid, 6)), 'a plan with unlinked lines cannot be submitted');
check(!$ok(pm_save_item($conn, ['plan_id' => $oid, 'item_id' => $orgItem, 'title' => 'Train people', 'unit' => 'reports', 'target' => 400, 'parent_id' => $indicator, 'link_mode' => 'add'], 6)), 'different units cannot be added together');
check($ok(pm_save_item($conn, ['plan_id' => $oid, 'item_id' => $orgItem, 'code' => 'OP1', 'title' => 'Train people', 'unit' => 'people', 'target' => 400, 'parent_id' => $indicator, 'link_mode' => 'add'], 6)), 'linked to the indicator');
pm_submit_plan($conn, $oid, 6);
as_user(2);
check($ok(pm_decide_plan($conn, $oid, 'Approved', '', 2)), 'the Executive Director approves the work plan');
as_user(3);
check(!$ok(pm_create_plan($conn, ['plan_type' => 'Departmental', 'start_year' => $year, 'department_id' => 2], 3)), "a head cannot write another department's plan");
$did = pm_create_plan($conn, ['plan_type' => 'Departmental', 'start_year' => $year, 'department_id' => 1], 3)['id'];
pm_save_item($conn, ['plan_id' => $did, 'code' => 'P1', 'title' => 'Run trainings', 'unit' => 'people', 'target' => 200, 'parent_id' => $orgItem, 'link_mode' => 'add', 'due_date' => "$year-12-31", 'responsible_user_id' => 4], 3);
$deptItem = (int)$conn->query('SELECT MAX(item_id) FROM pm_items')->fetch_row()[0];
pm_submit_plan($conn, $did, 3);
as_user(2);
pm_decide_plan($conn, $did, 'Approved', '', 2);
as_user(8);
check(pm_can_view_plan($conn, pm_plan($conn, $did), 8), 'a program manager may monitor any plan');
as_user(4);
check(pm_can_view_plan($conn, pm_plan($conn, $did), 4) && !pm_can_edit_plan($conn, pm_plan($conn, $did), 4), 'staff read their own department plan only');

echo "KPIs and monthly milestones\n";
$k1 = $kpi(4, 'Train 100', 100, [25, 25, 25, 25], 'people', 50);
$k2 = $kpi(4, 'Reports on time', 90, [90, 90, 90, 90], '%', 50);
check(pm_can_approve_kpi($conn, 4, as_user(3)) && !pm_can_approve_kpi($conn, 4, as_user(5)) && !pm_can_approve_kpi($conn, 3, as_user(3)), 'the supervisor approves, a colleague or the owner does not');
check(pm_can_approve_kpi($conn, 4, as_user(6)), 'HR is the backup');
check(!pm_can_approve_kpi($conn, 2, as_user(6)) && pm_can_approve_kpi($conn, 2, as_user(7)), "only the Board Chair decides on the Executive Director's KPIs");
as_user(4);
check(!$ok(pm_change_kpi($conn, ['kpi_id' => $k1, 'plan_item_id' => $deptItem, 'link_mode' => 'add'], 4)), 'a change needs a reason');
$r = pm_change_kpi($conn, ['kpi_id' => $k1, 'plan_item_id' => $deptItem, 'link_mode' => 'add', 'reason' => 'Link to the plan'], 4);
check($ok($r), 'linking an approved KPI is a change request', $r);
check(pm_kpi($conn, $k1)['plan_item_id'] === null, 'nothing changes before it is approved');
$c = (int)$conn->query('SELECT MAX(change_id) FROM pm_changes')->fetch_row()[0];
check(!$ok(pm_decide_change($conn, $c, 'Approved', '', as_user(5))), 'a colleague cannot decide');
check(count(pm_changes($conn, as_user(3), true)) === 1 && count(pm_changes($conn, as_user(5))) === 0, 'only the right people see it');
check($ok(pm_decide_change($conn, $c, 'Approved', '', as_user(3))) && (int)pm_kpi($conn, $k1)['plan_item_id'] === $deptItem, 'the supervisor approves it and the link is made');
check(array_column(pm_chain($conn, $deptItem), 'level') === ['Departmental Work Plan', 'Organizational Work Plan', 'Strategic indicator', 'Strategic objective', 'Strategic goal'], 'the whole chain is known');
as_user(4);
check(!$ok(pm_save_milestones($conn, ['kpi_id' => $k1, 'target' => [1 => 10, 2 => 10, 3 => 10]], 4)), 'months must match the quarter target');
check($ok(pm_save_milestones($conn, ['kpi_id' => $k1, 'target' => [1 => 5, 2 => 10, 3 => 10]], 4)) && count(pm_milestones($conn, $k1)) === 3, 'months are saved');
check(!$ok(pm_save_milestones($conn, ['kpi_id' => $k1, 'target' => [1 => 10, 2 => 5, 3 => 10]], 4)), 'changing a set month needs a reason');
pm_save_milestones($conn, ['kpi_id' => $k1, 'target' => [1 => 10, 2 => 5, 3 => 10], 'reason' => 'Moved'], 4);
check((float)pm_milestones($conn, $k1)[1]['target'] === 5.0, 'and approval');
pm_decide_change($conn, (int)$conn->query('SELECT MAX(change_id) FROM pm_changes')->fetch_row()[0], 'Approved', '', as_user(3));
check((float)pm_milestones($conn, $k1)[1]['target'] === 10.0, 'then it changes');

echo "Weekly plan and report\n";
as_user(4);
$quarter = (int)ceil((int)date('n', strtotime("$monday +4 days")) / 3);
$conn->query("UPDATE kpis SET q{$quarter}_actual = 3, q{$quarter}_achievement = 12 WHERE kpi_id = $k1");
$conn->query("INSERT INTO employee_tasks (title, assigned_to, created_by, task_date) VALUES ('Already on my list', 4, 4, '$monday')");
$loose = (int)$conn->insert_id;
check(!$ok(pm_save_week($conn, ['week' => $monday, 'activity' => [['title' => 'Train', 'kpi_id' => $k1, 'day' => $monday]]], 4, 'plan', true)), 'hours and deliverable are needed to send a plan');
check(!$ok(pm_save_week($conn, ['week' => $monday, 'activity' => [['title' => 'Train', 'kpi_id' => 999]]], 4, 'plan', false)), "someone else's KPI is refused");
check(!$ok(pm_save_week($conn, ['week' => date('Y-m-d', strtotime("$monday +1 day"))], 4, 'plan', false)), 'a week starts on Monday');
$r = pm_save_week($conn, ['week' => $monday, 'include' => [$loose], 'activity' => [['title' => 'Train group A', 'kpi_id' => $k1, 'day' => $monday, 'planned_hours' => 8, 'expected_deliverable' => 'Register'], ['title' => 'Send report', 'kpi_id' => $k2, 'day' => $monday, 'planned_hours' => 2, 'expected_deliverable' => 'Report']]], 4, 'plan', true);
check($ok($r), 'plan sent', $r);
$wid = $r['id'];
check(count(pm_week_tasks($conn, $wid)) === 3 && pm_week($conn, $wid)['status'] === 'Planned', 'with the task that was already on the list');
$tasks = pm_week_tasks($conn, $wid);
$row = static fn(int $id, array $x): array => $x + ['task_id' => $id, 'title' => 'Changed title', 'status' => 'Completed', 'result_note' => 'Done', 'actual_hours' => 7];
$report = static function (float $people) use ($tasks, $row): array {
    $out = [];
    foreach ($tasks as $id => $t) {
        $out[] = $row($id, ['result_value' => $t['title'] === 'Train group A' ? $people : ($t['title'] === 'Send report' ? 80 : '')]);
    }
    return array_merge($out, [['title' => 'Urgent visit', 'day' => pm_monday(), 'status' => 'Completed', 'result_note' => 'Visited']]);
};
check(pm_task_lock($conn, $loose, 'delete') !== '' && pm_task_lock($conn, $loose, 'status') === '', 'planned tasks keep their plan, their status may change');
check(!$ok(pm_save_week($conn, ['week' => $monday, 'activity' => [['title' => 'x', 'result_value' => 'many']]], 4, 'report', false)), 'a result must be a number');
$r = pm_save_week($conn, ['week' => $monday, 'activity' => $report(10), 'challenges' => 'Rain'], 4, 'report', true);
check($ok($r), 'report sent', $r);
$tasks2 = pm_week_tasks($conn, $wid);
check(count($tasks2) === 4 && !in_array('Changed title', array_column($tasks2, 'title'), true), 'the plan stays as sent; other work is unplanned');
check(pm_task_lock($conn, $loose, 'status') !== '', 'a sent report is locked');
check(!$ok(pm_save_week($conn, ['week' => $monday, 'activity' => $report(99)], 4, 'report', true)), 'it cannot be changed while under review');
check((float)pm_kpi($conn, $k1)["q{$quarter}_actual"] === 3.0, 'nothing counts before approval');
check(!pm_can_read_week($conn, pm_week($conn, $wid), as_user(5)) && !pm_can_read_week($conn, pm_week($conn, $wid), as_user(8)), 'colleagues and monitors cannot read it');
check(!$ok(pm_review_week($conn, $wid, 'Approved', '', as_user(4))), 'nobody approves their own');
check(count(pm_weeks_waiting($conn, as_user(3))) === 1 && count(pm_weeks_waiting($conn, as_user(6))) === 0, 'it waits for the supervisor only');
$r = pm_review_week($conn, $wid, 'Approved', 'Good', as_user(3));
check($ok($r), 'approved', $r);
check(!$ok(pm_review_week($conn, $wid, 'Approved', '', 3)), 'only once');
$k = pm_kpi($conn, $k1);
check((float)$k["q{$quarter}_actual"] === 13.0 && (float)$k["q{$quarter}_achievement"] === 52.0, 'the earlier figure is kept and the result added', $k["q{$quarter}_actual"]);
check((float)pm_kpi($conn, $k2)["q{$quarter}_actual"] === 80.0 && pm_kpi_progress(pm_kpi($conn, $k2))['pct'] === 88.9, 'a rate takes the latest figure');
check($k['status'] === 'Approved', 'the KPI stays open');

echo "My Tasks and the weekly plan\n";
as_user(5);
$next = date('Y-m-d', strtotime("$monday +7 days"));
$d = static fn(string $from, int $n): string => date('Y-m-d', strtotime("$from +$n days"));
$add = static function (string $columns, string $values) use ($conn): int {
    $conn->query("INSERT INTO employee_tasks (title, assigned_to, created_by, $columns) VALUES ($values)");
    return (int)$conn->insert_id;
};
$one = $add('task_date', "'One day', 5, 5, '{$d($monday, 2)}'");
$long = $add('start_date, task_date', "'Two weeks', 5, 5, '{$d($monday, 1)}', '{$d($next, 3)}'");
$rule = $add('task_date, is_recurring, recurrence_days, recurrence_end_date', "'Daily check', 5, 5, '$monday', 1, '1,2,3,4,5', '{$d($next, 1)}'");
$conn->query("INSERT INTO employee_tasks (title, assigned_to, created_by, task_date, recurrence_parent_id, status) VALUES ('Daily check', 5, 5, '$monday', $rule, 'Completed')");
$other = $add('task_date', "'Not mine', 4, 4, '$monday'");
$conn->query("UPDATE employee_tasks SET assigned_to = 3 WHERE task_id = $other");
$o = pm_loose_tasks($conn, 5, $monday);
check(array_keys($o) === [$one, $long, $rule] && array_column($o, 'how') === ['task', 'part', 'part'], 'a repeating task is offered once, a longer one as its share', array_column($o, 'note', 'title'));
$r = pm_save_week($conn, ['week' => $monday, 'include' => [$one, $long, $rule, $other]], 5, 'plan', false);
$rows = array_column(pm_week_tasks($conn, $r['id']), null, 'title');
check(count($rows) === 3 && (int)$rows['One day']['task_id'] === $one && $rows['Two weeks']['start_date'] === $d($monday, 1) && $rows['Two weeks']['task_date'] === $d($monday, 6), "the week gets its share; nobody else's task", $rows);
check($rows['Daily check']['repeat_done'] === [1, 5] && pm_repeat_note($rows['Daily check']) === ', done on 1 of 5 days', 'with the days done so far');
check(pm_loose_tasks($conn, 5, $monday) === [], 'nothing is offered twice');
$form = array_map(static fn($t) => ['task_id' => $t['task_id'], 'title' => $t['title'], 'start' => $t['start_date'] ?: $t['task_date'], 'day' => $t['task_date'], 'planned_hours' => 3, 'expected_deliverable' => 'x'], array_values($rows));
check(!$ok(pm_save_week($conn, ['week' => $monday, 'activity' => [['title' => 'Backwards', 'start' => $d($monday, 3), 'day' => $monday]]], 5, 'plan', false)), 'an end before the start is refused');
unset($_SESSION['pm_week_old']);
$r = pm_save_week($conn, ['week' => $monday, 'activity' => array_slice($form, 0, 2)], 5, 'plan', false);
check((int)$conn->query("SELECT COUNT(*) FROM employee_tasks WHERE task_id = $long OR part_of = $long")->fetch_row()[0] === 1 && count(pm_week_tasks($conn, $r['id'])) === 2, 'a share taken off the plan goes away, its task stays');
$status = static fn(int $id): string => (string)$conn->query("SELECT status FROM employee_tasks WHERE task_id = $id")->fetch_row()[0];
$r = pm_save_week($conn, ['week' => $monday, 'include' => array_keys(pm_loose_tasks($conn, 5, $monday)), 'activity' => array_slice($form, 0, 2)], 5, 'plan', false);
$rows = pm_week_tasks($conn, $r['id']);
check(count($rows) === 3, 'and can be added again');
$done = array_map(static fn($t) => ['task_id' => $t['task_id'], 'title' => $t['title'], 'day' => $t['task_date'], 'start' => $t['start_date'], 'status' => $t['title'] === 'One day' ? 'Pending' : 'In Progress', 'result_note' => 'n'], array_values($rows));
$r = pm_save_week($conn, ['week' => $monday, 'activity' => $done], 5, 'report', true);
check($ok($r) && $status($long) === 'In Progress' && $status($rule) === 'Pending', 'a longer task moves on with its share, a repeating rule does not', $r);
$o = pm_loose_tasks($conn, 5, $next);
check(array_column($o, 'how', 'title') === ['Two weeks' => 'part', 'Daily check' => 'part', 'One day' => 'carry'], 'next week offers the rest and what was not finished', array_column($o, 'how', 'title'));
$r = pm_save_week($conn, ['week' => $next, 'include' => array_keys($o)], 5, 'plan', false);
$rows = array_column(pm_week_tasks($conn, $r['id']), null, 'title');
check(count($rows) === 3 && $rows['Two weeks']['task_date'] === $d($next, 3) && $rows['One day']['part_of'] === null && (int)$rows['One day']['task_id'] !== $one && pm_loose_tasks($conn, 5, $next) === [], 'each once');
$conn->query("DELETE FROM employee_tasks WHERE assigned_to = 5 OR task_id = $other");
$conn->query('DELETE FROM pm_log WHERE subject_type = "week" AND subject_id IN (SELECT week_id FROM pm_weeks WHERE user_id = 5)');
$conn->query('DELETE FROM pm_weeks WHERE user_id = 5');

echo "Leave calendar\n";
require_once $root . 'leave.php';
leave_ensure_schema($conn);
$sick = (int)$conn->query("SELECT type_id FROM hr_leave_types WHERE name = 'Sick leave'")->fetch_row()[0];
$conn->query("INSERT INTO hr_leave_requests (user_id, type_id, start_date, end_date, days, status) VALUES
    (4, $sick, '2027-03-03', '2027-03-09', 5, 'Approved'), (5, $sick, '2027-03-08', '2027-03-08', 1, 'Approved'),
    (5, $sick, '2027-03-10', '2027-03-10', 1, 'Pending'), (5, $sick, '2027-03-11', '2027-03-11', 1, 'Rejected')");
$seen = static fn(int $who, string $from = '2027-03-01', string $to = '2027-03-31'): array => leave_calendar($conn, $from, $to, as_user($who));
check(array_map('intval', array_column($seen(5), 'user_id')) === [4, 5], 'only approved leave shows', $seen(5));
check(array_column($seen(5), 'type_name') === ['', 'Sick leave'], "a colleague's kind of leave is private");
check(array_column($seen(3), 'type_name') === ['Sick leave', 'Sick leave'] && array_column($seen(6), 'type_name') === ['Sick leave', 'Sick leave'], 'the supervisor and HR see it');
$bars = array_map(static fn($b) => array_slice($b, 1), leave_calendar_bars($seen(6), '2027-03-08'));
check($bars === [[1, 2, 0, false, true], [1, 1, 1, true, true]], 'a long leave runs on into the next week, overlaps sit below each other', $bars);
$conn->query('DELETE FROM hr_leave_requests');

echo "Adding up\n";
$edKpi = $kpi(2, 'Private KPI', 100, [25, 25, 25, 25], 'people', 100);
$conn->query("UPDATE kpis SET plan_item_id = $deptItem, link_mode = 'add', q1_actual = 5000 WHERE kpi_id = $edKpi");
$f = pm_figures($conn, $year);
check($f[$deptItem]['actual'] === 13.0 && $f[$deptItem]['pct'] === 6.5, "department: 13 of 200, without the Executive Director's KPI", $f[$deptItem]);
check($f[$orgItem]['actual'] === 13.0 && $f[$indicator]['pct'] === 1.3 && $f[$objective]['pct'] === 1.3 && $f[$goal]['pct'] === 1.3, 'organization, indicator, objective and goal', [$f[$orgItem], $f[$indicator]]);
check(!$ok(pm_save_update($conn, ['item_id' => $deptItem, 'actual' => 100], as_user(4))), 'an added-up figure is not typed');

echo "Corrections\n";
check(!$ok(pm_reopen_week($conn, $wid, '', as_user(3))) && $ok(pm_reopen_week($conn, $wid, 'Wrong number', 3)), 'reopening needs a reason');
check((float)pm_kpi($conn, $k1)["q{$quarter}_actual"] === 3.0 && pm_kpi($conn, $k2)["q{$quarter}_actual"] === null, 'its results stop counting', pm_kpi($conn, $k1)["q{$quarter}_actual"]);
check(count(pm_results($conn, $k1, true)) === 2, 'but stay on record');
as_user(4);
$fixed = $report(12);
unset($fixed[3]);
foreach (pm_week_tasks($conn, $wid) as $id => $t) {
    if ($t['unplanned']) {
        $fixed[] = $row($id, ['title' => 'Urgent visit']);
    }
}
check($ok(pm_save_week($conn, ['week' => $monday, 'activity' => $fixed], 4, 'report', true)) && $ok(pm_review_week($conn, $wid, 'Approved', '', as_user(3))), 'corrected and approved again');
check((float)pm_kpi($conn, $k1)["q{$quarter}_actual"] === 15.0 && count(pm_results($conn, $k1)) === 2, 'counted once, with one opening figure', pm_kpi($conn, $k1)["q{$quarter}_actual"]);
$text = pm_month_text($conn, 4, date('Y-m', strtotime("$monday +4 days")));
check(str_contains($text['achievements'] ?? '', '12 people') && isset($text['activities']), 'the monthly report starts from the week', $text);

echo "Private to the Executive Director and the Board Chair\n";
as_user(2);
$r = pm_save_week($conn, ['week' => $monday, 'activity' => [['title' => 'Board paper', 'day' => $monday, 'status' => 'Completed', 'result_note' => 'Done']]], 2, 'report', true);
$ed = pm_week($conn, $r['id']);
check(!pm_can_read_week($conn, $ed, as_user(1)) && !pm_can_read_week($conn, $ed, as_user(6)) && pm_can_read_week($conn, $ed, as_user(7)), 'administrators and HR cannot read the week, the Board Chair can');
check(count(pm_weeks_waiting($conn, 7)) === 1, 'it waits for the Board Chair');

echo "Approved plans\n";
as_user(3);
check(!$ok(pm_remove_item($conn, ['item_id' => $deptItem, 'reason' => 'x'], 3)), 'a line with KPIs cannot be removed');
check(!$ok(pm_save_item($conn, ['plan_id' => $did, 'item_id' => $deptItem, 'code' => 'P1', 'title' => 'Run trainings', 'unit' => 'people', 'target' => 300, 'parent_id' => $orgItem, 'link_mode' => 'add', 'due_date' => "$year-12-31", 'responsible_user_id' => 4], 3)), 'a change needs a reason');
$r = pm_save_item($conn, ['plan_id' => $did, 'item_id' => $deptItem, 'code' => 'P1', 'title' => 'Run trainings', 'unit' => 'people', 'target' => 300, 'parent_id' => $orgItem, 'link_mode' => 'add', 'due_date' => "$year-12-31", 'responsible_user_id' => 4, 'reason' => 'More demand'], 3);
$change = pm_change($conn, (int)$conn->query('SELECT MAX(change_id) FROM pm_changes')->fetch_row()[0]);
check($ok($r) && pm_change_lines($conn, $change) === [['Target', '200', '300']], 'only the target is listed as changed', pm_change_lines($conn, $change));
check(!$ok(pm_decide_change($conn, (int)$change['change_id'], 'Approved', '', 3)) && $ok(pm_decide_change($conn, (int)$change['change_id'], 'Approved', '', as_user(2))) && (float)pm_item($conn, $deptItem)['target'] === 300.0, 'the Executive Director approves it');

echo "Who reports weekly\n";
check(pm_weekly_staff($conn) === [], 'nobody is reminded until HR chooses');
as_user(6);
pm_save_weekly_scope($conn, ['departments' => [1]], 6);
$chosen = array_map('intval', array_column(pm_weekly_staff($conn), 'user_id'));
sort($chosen);
check($chosen === [3, 4, 5], 'the chosen department', $chosen);
pm_save_weekly_scope($conn, ['scope' => 'all'], 6);
check(count(pm_weekly_staff($conn)) === 6 && !in_array(2, array_map('intval', array_column(pm_weekly_staff($conn), 'user_id')), true), 'the Executive Director is not chased');

echo "Management actions\n";
ma_ensure_schema($conn);
$yesterday = date('Y-m-d', strtotime('-1 day'));
$next = date('Y-m-d', strtotime('+20 days'));
as_user(3);
check(!$ok(ma_save($conn, ['title' => 'X', 'owner_id' => 6, 'due_date' => $next], 3)), 'a supervisor cannot assign to somebody else\'s staff');
$r = ma_save($conn, ['title' => 'Update the asset list', 'owner_id' => 4, 'due_date' => $yesterday, 'meeting' => 'Management meeting'], 3);
$action = (int)$r['id'];
check($ok($r) && ma_is_overdue(ma_action($conn, $action)), 'a supervisor assigns to a direct report; a past deadline is overdue');
check(!$ok(ma_save($conn, ['action_id' => $action, 'title' => 'Update the asset list', 'owner_id' => 4, 'due_date' => $next], 3)), 'a deadline is not moved without a reason');
check($ok(ma_save($conn, ['action_id' => $action, 'title' => 'Update the asset list', 'owner_id' => 4, 'due_date' => $next, 'reason' => 'Auditor delayed'], 3)) && ma_action($conn, $action)['first_due_date'] === $yesterday && str_contains(pm_history($conn, 'action', $action)[0]['note'], 'Auditor delayed'), 'the first deadline and the reason are kept');
as_user(5);
check(!ma_can_read($conn, ma_action($conn, $action), 5) && !$ok(ma_progress($conn, $action, 'Done', 'x', 5)) && ma_list($conn, 5, 'all') === [], 'a colleague neither sees nor changes it');
as_user(4);
check(!$ok(ma_progress($conn, $action, 'Done', '', 4)) && !$ok(ma_progress($conn, $action, 'Cancelled', 'no', 4)) && $ok(ma_progress($conn, $action, 'Done', 'List sent', 4)), 'the owner closes it with a note, but cannot cancel it');
check(!$ok(ma_progress($conn, $action, 'Open', 'again', 4)) && $ok(ma_progress($conn, $action, 'Open', 'Two items missing', as_user(3))), 'only the assigner opens it again');

echo "Quarterly appraisals\n";
foreach (["CREATE TABLE performance_appraisals (appraisal_id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, supervisor_id INT NULL, full_name VARCHAR(150), department VARCHAR(150), job_title VARCHAR(150), supervisor_name VARCHAR(150), period_from DATE, period_to DATE, discussion_date DATE NULL, status ENUM('draft','submitted','pending_review','under_review','reviewed','approved','completed','rejected') NOT NULL DEFAULT 'draft', mgr_overall_comment TEXT, submitted_at DATETIME, reviewed_at DATETIME, created_at DATETIME, updated_at DATETIME)",
    'CREATE TABLE appraisal_kras (kra_id INT AUTO_INCREMENT PRIMARY KEY, appraisal_id INT NOT NULL, sort_order INT, title VARCHAR(255), weight DECIMAL(5,2), kra_rating DECIMAL(4,2), agreed_rating INT, emp_comments TEXT, mgr_comments TEXT, created_at DATETIME)',
    'CREATE TABLE appraisal_kpis (kpi_id INT AUTO_INCREMENT PRIMARY KEY, kra_id INT NOT NULL, appraisal_id INT NOT NULL, sort_order INT, title VARCHAR(500), weight DECIMAL(5,2), emp_rating INT, mgr_rating INT, agreed_rating INT, created_at DATETIME)'] as $sql) {
    $conn->query($sql);
}
check(qa_ensure_schema($conn), 'tables and columns');
as_user(4);
check(!$ok(qa_open_round($conn, ['year' => 2026, 'quarter' => 4, 'due_date' => $next], 4)), 'only HR opens a round');
as_user(6);
check(!$ok(qa_open_round($conn, ['year' => (int)date('Y') + 1, 'quarter' => 4, 'due_date' => $next], 6)), 'a quarter that has not started cannot be opened');
// The KPIs above are for 2027: a round for them, whatever today's date is.
$roundId = hr_exec($conn, "INSERT INTO pm_rounds (year, quarter, due_date) VALUES (2027, 1, ?)", 's', [$next]);
$round = qa_round($conn, $roundId);
$wanted = qa_kpis($conn, 4, $round);
check(count($wanted) > 0, 'approved KPIs are found', $wanted);
as_user(4);
$r = qa_start($conn, 4, $round);
$appraisal = (int)$r['id'];
$lines = array_merge(...array_map(fn($k) => array_values($k['kpis']), array_values(qa_lines($conn, $appraisal))));
check($ok($r) && count($lines) === count($wanted) && array_sum(array_column($lines, 'weight')) == array_sum(array_column($wanted, 'weight')), 'the draft holds every approved KPI with its weight');
foreach ($lines as $l) {
    $w = $wanted[(int)$l['source_kpi_id']];
    check(($l['actual_value'] === null ? null : (float)$l['actual_value']) === $w['actual'] && ($l['target_value'] === null ? null : (float)$l['target_value']) === $w['target'], 'target and result copied: ' . $l['title']);
}
$ids = array_column($lines, 'source_kpi_id');
$post = ['round_id' => $roundId, 'rating' => [$ids[0] => 4], 'comment' => [$ids[0] => 'Went well']];
check(count($ids) < 2 || !$ok(qa_save($conn, $post, 4, true)), 'every KPI needs a rating before sending');
check((int)qa_start($conn, 4, $round)['id'] === $appraisal && array_values(qa_lines($conn, $appraisal))[0]['emp_comments'] === 'Went well', 'opening it again makes no second one and keeps comments');
$post['rating'] = array_fill_keys($ids, 4);
check($ok(qa_save($conn, $post, 4, true)) && (int)qa_of($conn, 4, $roundId)['supervisor_id'] === 3 && !$ok(qa_save($conn, $post, 4, false)), 'it is sent to the supervisor and is then locked');
check(qa_score($conn, $appraisal) === null, 'no score before the agreed ratings');
$conn->query("UPDATE appraisal_kpis SET agreed_rating = 3 WHERE appraisal_id = $appraisal");
check(qa_score($conn, $appraisal) === 3.0, 'weighted score');
as_user(6);
$states = array_column(qa_progress($conn, $round), 'state', 'user_id');
check($states[4] === 'With supervisor' && !isset($states[2]), 'HR sees where everybody is, without the Executive Director', $states);
qa_set_round($conn, $roundId, false, '', 6);
as_user(5);
check(!$ok(qa_start($conn, 5, qa_round($conn, $roundId))), 'a closed round takes no new appraisal');

echo "Organization figures and dashboards\n";
check(od_ensure_schema($conn), 'tables');
check(!$ok(od_save($conn, 'finance', ['period' => '2026-01', 'income' => '1', 'spending' => '1'], 5)), 'staff cannot enter figures');
as_user(1);
check(!od_can_edit('finance') && !od_can_edit('funding') && od_can_edit('risks') && !od_can_check('risks') && !od_can_check('finance') && od_can_view('finance') && !$ok(od_save($conn, 'finance', ['period' => '2026-01', 'income' => '1', 'spending' => '1'], 1)), 'an administrator enters risks, but only looks at money and checks nothing');
$conn->query("INSERT INTO users (user_id, full_name, email, role) VALUES (31,'Fin Lead','f31@example.test','Finance'),(32,'Acc Ountant','f32@example.test','Accountant'),(33,'Prog Director','f33@example.test','Program Director'),(34,'Ops Admin','f34@example.test','Operations/Admin')");
hr_exec($conn, "INSERT INTO system_settings (setting_key, setting_value) VALUES ('usd_ugx_rate', '3800') ON DUPLICATE KEY UPDATE setting_value = setting_value");
$y = (int)date('Y');
as_user(32);
check($ok(od_save($conn, 'finance', ['period' => "$y-01", 'income' => '10,000,000', 'spending' => '4000000', 'reserves' => '12000000'], 32)) && $ok(od_save($conn, 'finance', ['period' => "$y-02", 'income' => '2000000', 'spending' => '8000000', 'reserves' => ''], 32)) || date('n') < 2, 'monthly figures are saved');
check(!$ok(od_save($conn, 'finance', ['period' => "$y-01", 'income' => '1', 'spending' => '1'], 32)), 'a month is entered once');
as_user(33);
check(!od_can_view('funding'), 'the Program Director no longer keeps fundraising');
as_user(32);
check($ok(od_save($conn, 'funding', ['funder' => 'Example Fund', 'title' => 'Skills', 'amount' => '5000000', 'stage' => 'Applied'], 32)) && !$ok(od_save($conn, 'funding', ['funder' => 'F', 'title' => 'T', 'amount' => '5', 'stage' => 'Won'], 32)), 'a won grant needs its date');
as_user(34);
check($ok(od_save($conn, 'risks', ['title' => 'Late grant income', 'area' => 'Financial', 'likelihood' => 4, 'impact' => 4, 'mitigation' => 'Keep reserves'], 34)), 'a risk is saved');
$check_of = fn(string $tab, int $i = 0) => array_values(od_checks($conn, $tab))[$i];
$decide = fn(string $tab, int $i, bool $yes, int $uid, string $note = '') => od_decide($conn, $tab, (int)$check_of($tab, $i)['ref_id'], (int)$check_of($tab, $i)['version'], $yes, $note, $uid);
$f = od_figures($conn, $y, false);
check($f['finance']['income'] === null && $f['risks'] === [] && $f['funding']['Applied']['count'] === 0, 'nothing counts before a second person checks it', $f['finance']);
check(!$ok($decide('risks', 0, true, 34)), 'the person who entered it cannot check it');
as_user(2);
check(od_can_check('risks') && !od_can_edit('risks') && count(od_waiting($conn, 'risks')) === 1 && !$ok(od_decide($conn, 'risks', (int)$check_of('risks')['ref_id'], 0, true, '', 2)), 'an old version is not approved unseen');
check($ok($decide('risks', 0, true, 2)) && $ok($decide('funding', 0, true, 2)), 'the Executive Director checks risks and fundraising');
as_user(31);
foreach (array_keys(array_values(od_checks($conn, 'finance'))) as $i) {
    check($ok($decide('finance', $i, true, 31)), 'Finance checks what the Accountant entered');
}
$line = (int)$check_of('finance')['ref_id'];
$held = hr_row($conn, 'SELECT * FROM pm_finance WHERE finance_id = ?', 'i', [$line]);
$change = ['id' => $line, 'period' => $held['period'], 'income' => '99000000', 'spending' => $held['spending'], 'reserves' => (string)$held['reserves']];
$before = od_figures($conn, $y, false)['finance'];
check($ok(od_save($conn, 'finance', $change, 31)) && od_figures($conn, $y, false)['finance'] === $before && !$ok($decide('finance', 0, true, 31)), 'a change to a checked line does not count yet, and its author cannot check it');
as_user(2);
check(!$ok($decide('finance', 0, false, 2)) && $ok($decide('finance', 0, false, 2, 'Wrong total')) && $check_of('finance')['state'] === 'Returned' && od_figures($conn, $y, false)['finance'] === $before, 'it can be sent back, with a reason');
as_user(32);
check($ok(od_save($conn, 'finance', ['income' => (string)$held['income']] + $change, 32)) && !$ok(od_save($conn, 'finance', ['period' => "$y-12"] + $change, 32)) || date('n') < 12, 'the author corrects it; the month of a checked line stays');
check($ok(od_remove($conn, 'finance', $line, 32)) && od_figures($conn, $y, false)['finance'] === $before, 'removing a checked line waits as well');
as_user(2);
check($ok($decide('finance', 0, false, 2, 'Keep it')) && $check_of('finance')['state'] === 'Checked' && od_figures($conn, $y, false)['finance'] === $before, 'a refused removal leaves the line');
as_user(32);
od_remove($conn, 'finance', $line, 32);
as_user(31);
check($ok($decide('finance', 0, true, 31)) && od_figures($conn, $y, false)['finance'] !== $before, 'an agreed removal takes it away');
as_user(32);
$ok(od_save($conn, 'finance', array_diff_key(['income' => (string)$held['income']] + $change, ['id' => 1]), 32));
as_user(31);
check($ok($decide('finance', count(od_checks($conn, 'finance')) - 1, true, 31)) && od_figures($conn, $y, false)['finance'] === $before, 'the month can be entered again');
as_user(1);
$f = od_figures($conn, $y, true);
if (date('n') >= 2) {
    check($f['finance']['income'] === 12000000.0 && $f['finance']['spending'] === 12000000.0 && $f['finance']['reserves'] === 12000000.0 && $f['finance']['cover'] === 2.0, 'finance totals and months covered', $f['finance']);
}
check($f['funding']['Applied'] === ['count' => 1, 'amount' => 5000000.0] && $f['risks'][0]['level'] === 'High' && $f['actions']['open'] === 1, 'fundraising, risks and actions');
pm_figures($conn, 2027);
$board = od_figures($conn, 2027, false);
$text = json_encode([$board, od_lines($board), od_summary($board), od_charts($board), od_charts($board, true)]);
$words = implode(' ', array_merge(...array_values(od_summary($f))));
check(str_contains($words, '1 high risk is open: Late grant income') && str_contains($words, 'Still being raised: 1 request, worth UGX 5,000,000'), 'the summary matches the figures', $words);
$pie = ch_pie([['A', 1, CH_GOOD], ['B', 299, CH_BAD]], 'x', true);
check(str_contains($pie, '>1%<') && str_contains($pie, '>99%<') && str_contains(ch_pie([['A', 3, CH_GOOD], ['B', 0, CH_BAD]], 'x'), '<circle') && ch_pie([['A', 0, CH_GOOD]], 'x') === '', 'pies with a tiny, a whole and no share');
$names = array_filter(['Head Three', 'Staff Four', 'Staff Five', 'Hr Six', 'Manager Eight', 'Ed Two', 'Programs Work Plan'], fn($n) => str_contains($text, $n));
check(!isset($board['executive']) && !$names && $board['goals'] !== [], 'the Board gets the goals, but no staff names or departments', $names);
check(!array_filter(od_links($board), fn($l) => $l[0] !== '#') && !str_contains(implode('', array_column(od_charts($board, true), 1)), 'href'), 'Board figures stay on the dashboard, and the PDF has no links');
$links = od_links($f);
check($links['project.Needs attention'] === 'portfolio?health=Needs+attention' && $links['risk.High'] === 'organization-figures?tab=risks&level=High' && str_starts_with($links['kpi.waiting'], 'team-performance?scope=all'), 'figures lead to their lists', $links);
as_user(2);
check(od_links($f)['kpi.waiting'] === '#od-staff' && od_links($f)['actions.overdue'] === 'action-tracker?show=overdue', 'a page the reader cannot open is not linked');
as_user(4);
check(!od_can_see_executive() && !od_can_see_board(), 'staff open neither dashboard');

echo $fails ? "\n$fails FAILED\n" : "\nAll passed.\n";
exit($fails ? 1 : 0);
