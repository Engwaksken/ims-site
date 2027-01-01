<?php
declare(strict_types=1);

/*
| Tests for finance approvals, staff refunds, concept note authorisation and staff attendance:
| legacy/includes/finance-approvals.php, staff-refunds.php, activity-requests.php, staff-attendance.php.
| Needs a THROWAWAY database (never the real one; the test creates and fills tables):
|   PERF_TEST_DB_PORT=33999 php -d extension=mysqli tests/refunds-attendance-test.php
|   (optional PERF_TEST_DB_HOST, _USER, _PASS, _NAME; default name finatttest; SETUP_ONLY=1 only makes the tables)
| Sends no email: no mail server is set up in the test database.
*/

$port = (int)getenv('PERF_TEST_DB_PORT');
if ($port === 0) {
    exit("Set PERF_TEST_DB_PORT to a throwaway database server.\n");
}
define('DB_HOST', getenv('PERF_TEST_DB_HOST') ?: '127.0.0.1');
define('DB_PORT', $port);
define('DB_USER', getenv('PERF_TEST_DB_USER') ?: 'root');
define('DB_PASS', getenv('PERF_TEST_DB_PASS') ?: 'x');
define('DB_NAME', getenv('PERF_TEST_DB_NAME') ?: 'finatttest');

$root = dirname(__DIR__) . '/legacy/includes/';
require_once $root . 'config.php';
require_once $root . 'staff-refunds.php';
require_once $root . 'activity-requests.php';
require_once $root . 'staff-attendance.php';

$fails = $passes = 0;
function check(bool $ok, string $label, mixed $got = null): void
{
    global $fails, $passes;
    $ok ? $passes++ : $fails++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . ($ok || $got === null ? '' : ' | got ' . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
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
function one(string $sql): mixed
{
    global $conn;
    return $conn->query($sql)->fetch_row()[0] ?? null;
}

$conn = db_connect();
if ($conn->query("SHOW TABLES LIKE 'users'")->num_rows > 0) {
    exit("This database already has a users table. Use an empty one.\n");
}
foreach ([
    'CREATE TABLE users (user_id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(100), full_name VARCHAR(200), email VARCHAR(150), password VARCHAR(255), role VARCHAR(100), phone VARCHAR(20), profile_image VARCHAR(200) NULL, is_active TINYINT DEFAULT 1, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, last_login DATETIME NULL)',
    'CREATE TABLE departments (department_id INT AUTO_INCREMENT PRIMARY KEY, department_name VARCHAR(150), head_user_id INT NULL, description TEXT NULL)',
    'CREATE TABLE employee_directory (employee_id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, full_name VARCHAR(200), job_title VARCHAR(100), department_id INT NULL, supervisor_id INT NULL, status VARCHAR(20), start_date DATE NULL, contract_end_date DATE NULL, contract_type VARCHAR(50), company_email VARCHAR(100), phone VARCHAR(30), date_of_birth DATE NULL'
        . implode('', array_map(static fn($c) => ", $c VARCHAR(255) NULL", array_keys(HR_DOCS))) . ')',
    'CREATE TABLE notifications (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, title VARCHAR(255), message TEXT, type VARCHAR(20), reference_id INT, reference_type VARCHAR(50), is_read TINYINT DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE system_settings (setting_id INT AUTO_INCREMENT PRIMARY KEY, setting_key VARCHAR(100) UNIQUE, setting_value TEXT, description TEXT)',
    'CREATE TABLE audit_log (log_id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, action VARCHAR(100), table_name VARCHAR(100), record_id INT, details TEXT, ip_address VARCHAR(50), created_at DATETIME DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE menu_items (menu_id INT AUTO_INCREMENT PRIMARY KEY, page VARCHAR(150), icon VARCHAR(50), label VARCHAR(100), category VARCHAR(50), sort_order INT DEFAULT 0, is_active TINYINT DEFAULT 1)',
    'CREATE TABLE menu_role_permissions (menu_id INT, role VARCHAR(100), PRIMARY KEY (menu_id, role))',
    'CREATE TABLE menu_relocations_applied (relocation_key VARCHAR(191) PRIMARY KEY, applied_at DATETIME DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE projects (project_id INT AUTO_INCREMENT PRIMARY KEY, project_name VARCHAR(200), project_code VARCHAR(40) NULL, status VARCHAR(30) DEFAULT \'Ongoing\', program_id INT NULL, start_date DATE NULL, end_date DATE NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE programs (id INT AUTO_INCREMENT PRIMARY KEY, program_name VARCHAR(200), program_code VARCHAR(40) NULL, status VARCHAR(30) DEFAULT \'Active\', created_at DATETIME DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE milestones (milestone_id INT AUTO_INCREMENT PRIMARY KEY, entity_type VARCHAR(20), entity_id INT, milestone_title VARCHAR(200), milestone_name VARCHAR(200), status VARCHAR(30), due_date DATE NULL)',
    'CREATE TABLE milestone_deliverables (deliverable_id INT AUTO_INCREMENT PRIMARY KEY, milestone_id INT, deliverable_title VARCHAR(255), status VARCHAR(30), due_date DATE NULL)',
    "CREATE TABLE procurement_requests (procurement_id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(255), description TEXT, category_id INT NULL, estimated_budget DECIMAL(15,2), urgency VARCHAR(20), department VARCHAR(150), department_id INT NULL, needed_by DATE NULL, project_id INT NULL, program_id INT NULL,
        status ENUM('Draft','Submitted','Under Review','Approved','Rejected','Ordered','Completed') DEFAULT 'Draft', created_by INT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NULL, approved_by INT NULL, approved_at DATETIME NULL, rejection_reason TEXT NULL)",
    'CREATE TABLE procurement_categories (category_id INT AUTO_INCREMENT PRIMARY KEY, category_name VARCHAR(100), description TEXT)',
    'CREATE TABLE procurement_items (item_id INT AUTO_INCREMENT PRIMARY KEY, procurement_id INT, item_name VARCHAR(255), quantity INT, unit VARCHAR(50), estimated_unit_price DECIMAL(15,2), specifications TEXT)',
    'CREATE TABLE purchase_orders (po_id INT AUTO_INCREMENT PRIMARY KEY, procurement_id INT, supplier_id INT, po_number VARCHAR(60), total_amount DECIMAL(15,2), status VARCHAR(30), created_at DATETIME DEFAULT CURRENT_TIMESTAMP)',
    "CREATE TABLE payment_vouchers (id INT AUTO_INCREMENT PRIMARY KEY, voucher_no VARCHAR(50), voucher_date DATE, supplier VARCHAR(200), currency VARCHAR(10), total_amount DECIMAL(15,2), exchange_rate DECIMAL(15,4) NULL, items_json LONGTEXT, created_by INT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)",
    "CREATE TABLE ai_api (ai_api_id INT AUTO_INCREMENT PRIMARY KEY, provider_name VARCHAR(100), model_name VARCHAR(100), api_endpoint VARCHAR(255), api_key TEXT, is_active TINYINT DEFAULT 1)",
    "INSERT INTO users (user_id, full_name, email, role) VALUES (1,'Admin One','a@example.test','Administrator'),(2,'Ed Two','ed@example.test','Executive Director'),(3,'Acc Three','acc@example.test','Accountant'),(4,'Head Four','fin@example.test','Finance'),(5,'Staff Five','s5@example.test','Staff'),
        (6,'Hr Six','hr@example.test','HR'),(7,'Staff Seven','s7@example.test','Staff'),(8,'Boss Eight','b8@example.test','Program Manager'),(9,'Buyer Nine','p9@example.test','Procurement Officer'),(10,'It Ten','it@example.test','IT Officer'),(11,'Hr Eleven','hr11@example.test','HR')",
    "INSERT INTO departments (department_id, department_name) VALUES (1,'Programs'),(2,'Finance')",
    "INSERT INTO employee_directory (user_id, full_name, department_id, supervisor_id, status, start_date) VALUES (5,'Staff Five',1,8,'Approved','2020-01-01'),(7,'Staff Seven',1,8,'Approved','2020-01-01'),(3,'Acc Three',2,4,'Approved','2020-01-01'),(8,'Boss Eight',1,2,'Approved','2020-01-01'),(6,'Hr Six',2,2,'Approved','2020-01-01')",
    "INSERT INTO projects (project_id, project_name) VALUES (1,'Project One')",
    "INSERT INTO programs (id, program_name) VALUES (1,'Program One')",
    "INSERT INTO milestones (milestone_id, entity_type, entity_id, milestone_title, milestone_name) VALUES (1,'Project',1,'M1','M1')",
    "INSERT INTO milestone_deliverables (deliverable_id, milestone_id, deliverable_title) VALUES (1,1,'Training')",
] as $sql) {
    if (!$conn->query($sql)) {
        exit("Setup failed: {$conn->error}\n$sql\n");
    }
}
foreach (['2026_10_24_activity_event_requests', '2026_10_24_activity_request_deliverable_link', '2026_10_24_activity_request_reminders', '2026_10_24_activity_request_signatures', '2026_11_21_activity_requests_procurement_notified', '2026_12_02_activity_request_signers', '2026_12_11_concept_note_verifier', '2026_11_19_voucher_approvals'] as $file) {
    try {
        $conn->multi_query((string)file_get_contents(dirname(__DIR__) . "/database/migrations/$file.sql"));
        while ($conn->more_results()) {
            $conn->next_result();
        }
    } catch (Throwable $e) {
        echo "  note: $file: {$e->getMessage()}\n";
        while ($conn->more_results()) {
            try { $conn->next_result(); } catch (Throwable) { break; }
        }
    }
}
$conn->query('INSERT INTO project_program_budget_lines (entity_type, entity_id, activity_name, fiscal_year, currency, allocated_amount, updated_by) VALUES (\'Project\', 1, \'Training\', ' . date('Y') . ', \'UGX\', 10000000, 1)');
$_SESSION = [];
ims_custom_roles($conn);
$ok = static fn(array $r): bool => $r['ok'];

echo "Tables\n";
check(rfd_ensure_schema($conn), 'finance tables are created');
check(aer_ensure_schema($conn), 'concept note tables are ready');
check(att_ensure_schema($conn), 'attendance tables are created');
if (getenv('SETUP_ONLY')) {
    exit;
}

/* ====================================================================== */
echo "Amounts\n";
check(fap_cents('1,234.50') === 123450 && fap_cents('0.1') === 10 && fap_cents('12.345') === null && fap_cents('-5') === null && fap_cents('abc') === null, 'amounts are read exactly or refused');
check(fap_cents('0.10') + fap_cents('0.20') === fap_cents('0.30'), 'no floating point error');

echo "Who does what\n";
require_once $root . 'notification-links.php';
foreach (['refund' => 'staff-refunds?id=7', 'purchase' => 'finance-approvals?type=purchase&id=7', 'concept' => 'activity-event-requests?id=7'] as $type => $url) {
    check(fap_url($type, 7) === $url && ims_notification_link("fin_$type", 7)[0] === $url && ims_notification_link("fin_{$type}_talk", 7)[0] === "$url#discussion", "$type links open the request itself", fap_url($type, 7));
}
check(array_keys(fap_people($conn, 'accountant')) === [3] && array_keys(fap_people($conn, 'head')) === [4] && array_keys(fap_people($conn, 'ed')) === [2], 'people come from the roles');
check(fap_route_problem($conn, 5) === '', 'staff have a complete route');
check(fap_route_problem($conn, 3) !== '', 'the only Accountant cannot send a refund nobody else can review');
check(fap_route_problem($conn, 2) !== '', 'the Executive Director needs an alternate first');

/* A refund with receipts put straight into the tables (uploads need a real web request). */
$claim = static function (int $user, array $amounts, array $more = []) use ($conn): array {
    as_user($user);
    $items = [];
    foreach ($amounts as $n => $a) {
        $items[$n] = ['description' => "Expense $n", 'category' => RFD_CATEGORIES[0], 'supplier' => 'Shop', 'expense_date' => date('Y-m-d', strtotime('-3 days')), 'amount' => $a];
    }
    $post = $more + ['currency' => 'UGX', 'purpose' => 'Field trip', 'cost_centre' => 'Programs', 'declare' => '1', 'items' => $items];
    $id = (int)rfd_save($conn, $user, 0, $post, false)['id'];
    foreach (rfd_items($conn, $id) as $n => $i) {
        $post['items'][$n]['item_id'] = (string)$i['item_id'];
        $file = hr_exec($conn, "INSERT INTO fin_files (kind, owner_id, original_name, stored_name, mime, size, sha256, uploaded_by) VALUES ('receipt', ?, 'r.png', ?, 'image/png', 10, ?, ?)", 'issi', [$id, bin2hex(random_bytes(8)) . '.png', hash('sha256', random_bytes(8)), $user]);
        $receipt = hr_exec($conn, 'INSERT INTO fin_receipts (refund_id, file_id) VALUES (?, ?)', 'ii', [$id, $file]);
        hr_exec($conn, 'INSERT INTO fin_receipt_items (receipt_id, item_id) VALUES (?, ?)', 'ii', [$receipt, (int)$i['item_id']]);
    }
    return [$id, $post];
};
$version = static fn(string $type, int $id): array => [(int)fap_gate($conn, $type, $id)['version'], (string)fap_gate($conn, $type, $id)['status']];
$decide = static function (int $user, string $type, int $id, string $decision, string $comment = '') use ($conn, $version): array {
    as_user($user);
    return fap_decide($conn, $user, $type, $id, ...[...$version($type, $id), $decision, $comment]);
};
$receipt = static fn(int $id, int $n = 0): int => (int)rfd_receipts($conn, $id)[$n]['receipt_id'];
$figures = static fn(string $paid, string $counts, array $more = []): array => $more + ['merchant' => 'Shop', 'receipt_no' => 'R' . random_int(100000, 999999), 'receipt_date' => date('Y-m-d', strtotime('-3 days')), 'currency' => 'UGX', 'paid_total' => $paid, 'tax' => '', 'eligible' => $counts];

echo "Refunds\n";
[$id, $post] = $claim(5, ['10000.10', '5000.20']);
check($id > 0 && rfd_find($conn, $id)['status'] === 'Draft' && rfd_find($conn, $id)['total_spent'] === '15000.30', 'a draft adds up exactly', rfd_find($conn, $id)['total_spent'] ?? null);
check(!$ok(rfd_save($conn, 5, $id, ['amount_requested' => '20000'] + $post, true)), 'asking for more than was spent is refused');
check(!$ok(rfd_save($conn, 5, $id, ['amount_requested' => '10000'] + $post, true)), 'asking for less needs a reason');
check(!$ok(rfd_save($conn, 5, $id, ['declare' => ''] + $post, true)), 'the declaration is needed');
check(!$ok(rfd_save($conn, 7, $id, $post, true)), 'nobody else can edit it');
$r = rfd_save($conn, 5, $id, $post, true);
check($ok($r), 'sent', $r);
check(fap_gate($conn, 'refund', $id)['status'] === 'Accountant', 'it waits for the Accountant');
check((int)one("SELECT COUNT(*) FROM notifications WHERE user_id = 3 AND reference_type = 'fin_refund'") === 1, 'the Accountant is told once');
check(!rfd_can_view($conn, rfd_find($conn, $id), 7) && rfd_can_view($conn, rfd_find($conn, $id), 4) && !rfd_can_view($conn, rfd_find($conn, $id), 1), 'other staff and Administrators cannot see it, Finance can');
check(!$ok(rfd_save($conn, 5, $id, $post, true)), 'it cannot be changed while under review');
foreach ([5 => 'the requester', 4 => 'the Head of Finance', 2 => 'the Executive Director', 1 => 'an Administrator'] as $u => $who) {
    check(!$ok($decide($u, 'refund', $id, 'accept')), "$who cannot act for the Accountant");
}
check(!$ok($decide(3, 'refund', $id, 'accept')), 'not before the receipts are checked');
check(!$ok(rfd_check_receipt($conn, 4, $receipt($id), $figures('10000.10', '10000.10'))), 'only the Accountant checks receipts');
check($ok($r = rfd_check_receipt($conn, 3, $receipt($id), $figures('10000.10', '10000.10'))), 'first receipt checked', $r);
check(!$ok(rfd_check_receipt($conn, 3, $receipt($id, 1), $figures('5000.20', '4000'))), 'counting a part needs a reason');
check(!$ok(rfd_check_receipt($conn, 3, $receipt($id, 1), $figures('5', '5', ['currency' => 'USD']))), 'another currency is not converted');
rfd_check_receipt($conn, 3, $receipt($id, 1), $figures('5000.20', '4000', ['reason' => 'Private item']));
$v = rfd_verification($conn, rfd_find($conn, $id), rfd_receipts($conn, $id));
check($v['status'] === 'Discrepancy' && (string)$v['verified'] === '14000.10', 'the difference is a discrepancy', $v);
check(!$ok($decide(3, 'refund', $id, 'accept')), 'a discrepancy needs an explanation');
check($ok($decide(3, 'refund', $id, 'return', 'Take the private item out')), 'returned with a reason');
check(rfd_find($conn, $id)['status'] === 'Returned', 'the requester can change it');
as_user(5);
$post['items'][1]['amount'] = '4000';
check($ok($r = rfd_save($conn, 5, $id, $post, true)), 'sent again', $r);
check((int)fap_gate($conn, 'refund', $id)['version'] === 2, 'as version 2');
$old = $version('refund', $id);
as_user(3);
check(!$ok(fap_decide($conn, 3, 'refund', $id, 1, 'Accountant', 'accept', 'x')), 'a page opened before the change is refused');
$r = $decide(3, 'refund', $id, 'accept');
check($ok($r) || $ok($decide(3, 'refund', $id, 'accept', 'Checked')), 'the Accountant recommends', $r);
check(!$ok($decide(3, 'refund', $id, 'accept')), 'and cannot also approve');
check(!$ok(rfd_pay($conn, 3, $id, ['amount' => '100', 'paid_on' => date('Y-m-d'), 'method' => RFD_METHODS[0], 'reference' => 'ABC1'])), 'no payment before authorisation');
check($ok($decide(4, 'refund', $id, 'accept')), 'the Head of Finance approves');
check(rfd_find($conn, $id)['status'] === 'In Review', 'still not payable');
check(!$ok($decide(4, 'refund', $id, 'accept')), 'the Head of Finance cannot authorise');
check($ok($decide(2, 'refund', $id, 'accept')), 'the Executive Director authorises');
$r = rfd_find($conn, $id);
check($r['status'] === 'Authorized' && fap_gate($conn, 'refund', $id)['authorized_amount'] === '14000.10', 'authorised for the amount', [$r['status'], fap_gate($conn, 'refund', $id)['authorized_amount']]);
check(!$ok($decide(2, 'refund', $id, 'accept')), 'a second click does nothing');
check((int)one("SELECT COUNT(*) FROM fin_gate_actions a JOIN fin_gates g ON g.gate_id = a.gate_id WHERE g.subject_type = 'refund' AND g.subject_id = $id AND a.version = 2") === 4, 'every step is in the history');
as_user(4);
check(!$ok(rfd_pay($conn, 4, $id, ['amount' => '20000', 'paid_on' => date('Y-m-d'), 'method' => RFD_METHODS[0], 'reference' => 'ABC1'])), 'paying more than authorised is refused');
$r = rfd_pay($conn, 4, $id, ['amount' => '100', 'paid_on' => date('Y-m-d'), 'method' => RFD_METHODS[0], 'reference' => 'ABC1']);
check(!$ok($r) && str_contains($r['message'], 'proof'), 'a payment needs proof', $r);
check(!rfd_can_pay($conn, rfd_find($conn, $id), fap_gate($conn, 'refund', $id), 5), 'the requester cannot pay themselves');

$g = fap_gate($conn, 'refund', $id);
check(!rfd_can_pay($conn, rfd_find($conn, $id), $g, 3) && rfd_pay_conflict($conn, $g, 3) && rfd_can_pay($conn, rfd_find($conn, $id), $g, 4), 'the Accountant who recommended it cannot pay it, the Head of Finance can');
check((int)one("SELECT COUNT(*) FROM notifications WHERE user_id = 3 AND title LIKE 'Refund ready to pay%'") === 0 && (int)one("SELECT COUNT(*) FROM notifications WHERE user_id = 4 AND title LIKE 'Refund ready to pay%'") > 0, 'only those who may pay it are told it is ready');
fap_set($conn, 'payer_separate', '0', 1);
fap_settings($conn, true);
check(rfd_can_pay($conn, rfd_find($conn, $id), $g, 3), 'unless the settings allow it');
fap_set($conn, 'payer_separate', '1', 1);
fap_settings($conn, true);

echo "Refunds in Budget vs Actual\n";
$line = (int)one('SELECT MIN(budget_line_id) FROM project_program_budget_lines');
$old = one("SELECT budget_line_id FROM fin_refunds WHERE refund_id = $id");
$conn->query("UPDATE fin_refunds SET budget_line_id = $line WHERE refund_id = $id");
$ytd = static fn(): float => (float)bva_compute($conn)['lines'][$line]['ytd'];
$unit = (float)ims_convert_amount(1000.0, (string)rfd_find($conn, $id)['currency'], (string)bva_compute($conn)['lines'][$line]['currency'], ims_usd_ugx_rate($conn));
$before = $ytd();
$conn->query("INSERT INTO fin_refund_payments (refund_id, amount, paid_on, method, reference, reference_key, note, created_by) VALUES ($id, 1000, CURDATE(), 'Cash', 'BVA1', 'bva1', '', 4)");
check($unit > 0 && abs($ytd() - $before - $unit) < 0.01, 'a paid refund counts on its budget line', [$before, $ytd(), $unit]);
$ref = rfd_find($conn, $id)['ref_no'];
$conn->query("INSERT INTO budget_line_expenses (budget_line_id, amount, posted_on, description, reference, created_by) VALUES ($line, 1, CURDATE(), 'Typed again', '$ref', 4)");
check((bool)preg_grep('/A recorded expense names ' . $ref . '/', bva_compute($conn)['warnings']), 'the same refund typed in by hand gives a warning');
$conn->query("DELETE FROM budget_line_expenses WHERE reference = '$ref'");
$conn->query("INSERT INTO fin_refund_payments (refund_id, kind, amount, paid_on, method, reference, reference_key, note, created_by) VALUES ($id, 'reversal', -1000, CURDATE(), 'Cash', 'Reversal of BVA1', 'reversal:bva1', 'x', 4)");
check(abs($ytd() - $before) < 0.01, 'a reversal takes it off again');
$conn->query("DELETE FROM fin_refund_payments WHERE reference_key IN ('bva1', 'reversal:bva1')");
$conn->query('UPDATE fin_refunds SET budget_line_id = ' . ($old === null ? 'NULL' : (int)$old) . " WHERE refund_id = $id");

echo "Duplicates and AI reading\n";
[$id1, $p1] = $claim(5, ['7000']);
rfd_save($conn, 5, $id1, $p1, true);
[$id2, $p2] = $claim(7, ['7000']);
rfd_save($conn, 7, $id2, $p2, true);
as_user(3);
$same = $figures('7000', '7000', ['receipt_no' => 'INV-77']);
rfd_check_receipt($conn, 3, $receipt($id1), $same);
rfd_check_receipt($conn, 3, $receipt($id2), $same);
$v = rfd_verification($conn, rfd_find($conn, $id2), rfd_receipts($conn, $id2));
check($v['status'] === 'Duplicate Suspected', 'the same receipt in two refunds is flagged', $v['status']);
check(!$ok($decide(3, 'refund', $id2, 'accept')), 'and blocks a silent approval');
[$id3, $p3] = $claim(7, ['900', '100']);
rfd_save($conn, 7, $id3, $p3, true);
$out = rfd_ai_run($conn, 50, static fn(string $prompt, array $file): array => ['readable' => true, 'paid_total' => 1]);
check($out['read'] === 0, 'receipts whose files are missing are never read', $out);
check(rfd_ai($conn) === null, 'AI reading is off until someone names a service');
$clean = rfd_ai_clean(['readable' => true, 'receipts_found' => 1, 'merchant' => "Shop\x07<b>", 'final_paid_total' => '5,000', 'currency' => 'ugx', 'date' => '2026-13-45', 'confidence' => 300]);
check($clean['paid_total'] === '5000.00' && $clean['receipt_date'] === null, 'an AI answer is cleaned and bad dates dropped', $clean);

echo "Internal discussion\n";
as_user(3);
check($ok($r = fap_add_comment($conn, 3, 'refund', $id1, ['body' => 'Is this the right budget? <script>alert(1)</script>', 'mentions' => ['4']])), 'Finance can write', $r);
check((int)one("SELECT COUNT(*) FROM notifications WHERE user_id = 4 AND reference_type = 'fin_refund_talk'") >= 1, 'a mentioned person is told');
check((int)one("SELECT COUNT(*) FROM notifications WHERE user_id = 5 AND reference_type = 'fin_refund_talk'") === 0, 'the requester is not');
foreach ([5 => 'the requester', 7 => 'other staff', 1 => 'an Administrator', 9 => 'Procurement'] as $u => $who) {
    as_user($u);
    check(!fap_can_discuss($conn, 'refund', $id1, $u) && !$ok(fap_add_comment($conn, $u, 'refund', $id1, ['body' => 'x'])), "$who cannot read or write it");
}
require_once $root . 'finance-discussion.php';
as_user(4);
check(!str_contains(fap_discussion_html($conn, 'refund', $id1, 4, 'x'), '<script>alert'), 'text is shown as text');

echo "Purchases\n";
$buy = static function (float $budget, string $created = '') use ($conn): int {
    $id = (int)hr_exec($conn, "INSERT INTO procurement_requests (title, estimated_budget, status, created_by) VALUES ('Laptops', ?, 'Submitted', 5)", 'd', [$budget]);
    hr_exec($conn, "INSERT INTO procurement_items (procurement_id, item_name, quantity, unit, estimated_unit_price) VALUES (?, 'Laptop', 2, 'piece', ?)", 'id', [$id, $budget / 2]);
    if ($created !== '') {
        $conn->query("UPDATE procurement_requests SET created_at = '$created' WHERE procurement_id = $id");
    } else {
        fap_purchase_submitted($conn, $id, 5);
    }
    return $id;
};
$early = $buy(1000, '2026-01-01 00:00:00');
check(fap_purchase_block($conn, $early) === '', 'a purchase from before the change keeps its process');
$pid = $buy(5000000);
as_user(9);
check(fap_purchase_block($conn, $pid) !== '', 'a new purchase cannot be ordered yet');
check(!$ok(fap_purchase_forward($conn, $pid, 5)), 'the requester cannot pass their own request');
check($ok($r = fap_purchase_forward($conn, $pid, 9)), 'Procurement passes it on', $r);
check(!$ok($decide(9, 'purchase', $pid, 'accept')), 'Procurement cannot approve for Finance');
check($ok($decide(3, 'purchase', $pid, 'accept')) && $ok($decide(4, 'purchase', $pid, 'accept')), 'Accountant and Head of Finance');
check(one("SELECT status FROM procurement_requests WHERE procurement_id = $pid") === 'Under Review' && fap_purchase_block($conn, $pid) !== '', 'not approved without the Executive Director');
check($ok($decide(2, 'purchase', $pid, 'accept')) && one("SELECT status FROM procurement_requests WHERE procurement_id = $pid") === 'Approved', 'the Executive Director authorises');
check(fap_purchase_guard($conn, $pid, '5000000.00', 9) === '', 'an order for that amount is allowed');
$message = fap_purchase_guard($conn, $pid, '5000000.01', 9);
check($message !== '' && fap_gate($conn, 'purchase', $pid)['status'] === 'Accountant', 'one cent more goes back for authorisation', $message);
check(fap_purchase_guard($conn, $pid, '100', 9) !== '', 'and nothing can be ordered meanwhile');
hr_exec($conn, "INSERT INTO purchase_orders (procurement_id, po_number, total_amount, status) VALUES (?, 'PO-1', 100, 'Draft')", 'i', [$pid]);
$voucher = (int)hr_exec($conn, "INSERT INTO payment_vouchers (voucher_no, items_json) VALUES ('V1', '[{\"commitment\":\"PO-1\"}]')");
check(fap_voucher_problem($conn, $voucher) !== '', 'its voucher cannot be approved either');
$decide(3, 'purchase', $pid, 'accept');
$decide(4, 'purchase', $pid, 'accept');
check($ok($decide(2, 'purchase', $pid, 'reject', 'Too expensive')), 'the increase is refused');
check(fap_purchase_guard($conn, $pid, '5000000', 9) === '' && fap_voucher_problem($conn, $voucher) === '', 'the first authorisation still holds');
$pid2 = $buy(200);
fap_purchase_forward($conn, $pid2, 9);
$decide(3, 'purchase', $pid2, 'return', 'Add the model');
as_user(5);
$fix = ['title' => 'Laptops', 'items' => [['name' => 'Laptop X', 'qty' => '3', 'unit' => 'piece', 'price' => '100.50', 'spec' => 'X']]];
check(!$ok(fap_purchase_revise($conn, 7, $pid2, $fix)), 'someone else cannot correct it');
check($ok($r = fap_purchase_revise($conn, 5, $pid2, $fix)), 'the requester corrects and sends it again', $r);
check(fap_gate($conn, 'purchase', $pid2)['amount'] === '301.50' && fap_gate($conn, 'purchase', $pid2)['status'] === 'Department' && (int)fap_gate($conn, 'purchase', $pid2)['version'] === 2, 'with the new total', fap_gate($conn, 'purchase', $pid2));
check(!$ok(fap_purchase_revise($conn, 5, $pid2, $fix)), 'not while it is being reviewed');

echo "Concept notes\n";
$png = 'data:image/png;base64,' . base64_encode((static function (): string {
    if (!function_exists('imagecreatetruecolor')) {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    }
    $i = imagecreatetruecolor(200, 60);
    imageline($i, 5, 5, 190, 50, 0xFFFFFF);
    ob_start();
    imagepng($i);
    return (string)ob_get_clean();
})());
$_POST['signature_data'] = $png;
$note = ['title' => 'Training day', 'event_type' => 'Activity', 'start_date' => date('Y') . '-06-01', 'end_date' => '', 'participants' => '20', 'currency' => 'UGX', 'concept' => 'B', 'goal' => 'G', 'objectives' => 'O', 'expected_outcomes' => 'E',
    'budget_item' => ['Lunch'], 'budget_quantity' => ['20'], 'budget_unit_cost' => ['10000'], 'entity_type' => 'Project', 'entity_id' => 1, 'milestone_id' => 1, 'deliverable_id' => 1, 'reviewer_id' => 8, 'verifier_id' => 3, 'approver_id' => 4, 'authoriser_id' => 2];
as_user(5);
check(!$ok(aer_submit($conn, 5, ['authoriser_id' => 7] + $note)), 'only the Executive Director can be chosen to authorise');
check(!$ok(aer_submit($conn, 5, ['verifier_id' => 7] + $note)), 'only an Accountant can be chosen to verify');
$c = aer_submit($conn, 5, $note);
check($ok($c), 'sent', $c);
$cid = (int)$c['id'];
as_user(1);
check(!$ok(aer_decide($conn, 1, $cid, 'Approved', '')) || aer_find($conn, $cid)['status'] === 'Verification', 'Administrator at the department review');
if (aer_find($conn, $cid)['status'] === 'Supervisor Review') {
    as_user(8);
    check($ok($r = aer_decide($conn, 8, $cid, 'Approved', '')), 'the supervisor reviews', $r);
}
as_user(1);
check(!$ok(aer_decide($conn, 1, $cid, 'Approved', '')), 'an Administrator cannot sign for the Accountant');
foreach ([3 => 'Accountant', 4 => 'Head of Finance'] as $u => $who) {
    as_user($u);
    check($ok($r = aer_decide($conn, $u, $cid, 'Approved', '')), "the $who signs", $r);
}
check(aer_find($conn, $cid)['status'] === 'Finance Review', 'it waits for the Executive Director', aer_find($conn, $cid)['status']);
as_user(4);
check(!$ok(aer_decide($conn, 4, $cid, 'Approved', '')), 'nobody signs for the Executive Director');
$reference = aer_find($conn, $cid)['reference_code'];
$voucher = (int)hr_exec($conn, 'INSERT INTO payment_vouchers (voucher_no, items_json) VALUES (?, ?)', 'ss', ['V2', json_encode([['commitment' => $reference]])]);
check(fap_voucher_problem($conn, $voucher) !== '', 'a voucher for it is blocked');
$keep = one("SELECT items_json FROM payment_vouchers WHERE id = $voucher");
hr_exec($conn, 'UPDATE payment_vouchers SET items_json = ? WHERE id = ?', 'si', ['[{"item":"Refund","commitment":"rfd-2027-00001"}]', $voucher]);
check(str_contains(fap_voucher_problem($conn, $voucher), 'Staff Refunds page'), 'a voucher cannot pay a staff refund again');
hr_exec($conn, 'UPDATE payment_vouchers SET items_json = ? WHERE id = ?', 'si', [$keep, $voucher]);
as_user(2);
check($ok($r = aer_decide($conn, 2, $cid, 'Approved', '')) && fap_voucher_problem($conn, $voucher) === '', 'until the Executive Director authorises', $r);

echo "Lists\n";
require_once $root . 'waiting-for-me.php';
as_user(3);
check(in_array('finance-approvals?type=purchase&id=' . $pid2, array_column(wfm_items($conn, 3), 'url'), true) === false && count(array_filter(wfm_items($conn, 3), static fn(array $i): bool => preg_match('/^staff-refunds\?id=\d+$/', $i['url']) === 1)) === count(array_filter(fap_waiting($conn, 3), static fn(array $g): bool => $g['subject_type'] === 'refund')), 'the dashboard lists what waits for the Accountant, with working links');
$all = fap_pipeline($conn);
check(count(array_unique(array_column($all, 'type'))) === 3, 'refunds, purchases and concept notes are in one list');
check(count(array_filter($all, static fn(array $r): bool => $r['state'] === 'Earlier')) === 1, 'the earlier purchase is not called authorised');
check(count(fap_pipeline($conn, ['type' => 'refund', 'state' => 'unpaid'])) === 1, 'one refund to pay');
check(count(fap_pipeline($conn, ['min' => '5000000', 'type' => 'purchase'])) === 1, 'filter by amount');
check(count(fap_pipeline($conn, ['project' => 'Project One'])) === 1, 'filter by project');

/* ====================================================================== */
echo "Attendance files\n";
$dir = sys_get_temp_dir() . '/att-test-' . getmypid();
mkdir($dir);
$read = static function (string $text, string $enc = 'auto') use ($dir): array {
    file_put_contents("$dir/f.csv", $text);
    return att_read_file("$dir/f.csv", $enc);
};
$ng = "AC-No.,Name,Time,State,Device,Fingerprint Template\r\n";
$file = $read("\xEF\xBB\xBF" . $ng . "1001,Anne,05/06/2026 08:00,C/In,Gate,AAAA\r\n");
check($file['head'] === ['AC-No.', 'Name', 'Time', 'State', 'Device', 'Fingerprint Template'], 'comma and UTF-8 mark', $file['head']);
check($read(mb_convert_encoding("No.;Name;Date;Time\r\n1;Zoë;05/06/2026;08:00\r\n", 'Windows-1252', 'UTF-8'))['rows'][2][1] === 'Zoë', 'semicolon and Windows letters');
check($read("\xFF\xFE" . mb_convert_encoding("No.\tName\tDate/Time\r\n1\tZoë\t05/06/2026 08:00\r\n", 'UTF-16LE', 'UTF-8'))['rows'][2][1] === 'Zoë', 'tab and UTF-16');
check($read("PK\x03\x04zip")['error'] !== '' && $read('')['error'] !== '', 'Excel and empty files are refused');
check(att_guess(['User ID', 'Name', 'Date/Time', 'Status', 'Location']) === ['device_user' => 0, 'name' => 1, 'timestamp' => 2, 'type' => 3, 'device' => 4], 'columns are guessed', att_guess(['User ID', 'Name', 'Date/Time', 'Status', 'Location']));
check(att_guess(['Employee ID', 'Name', 'Date', 'First In', 'Last Out']) === ['device_user' => 0, 'name' => 1, 'date' => 2, 'first_in' => 3, 'last_out' => 4], 'daily file too', att_guess(['Employee ID', 'Name', 'Date', 'First In', 'Last Out']));
check(!in_array(5, att_mapping(['map' => ['device_user' => '0', 'timestamp' => '2', 'name' => '5']], $file['head'])[0], true), 'a fingerprint column can never be chosen');
check(att_mapping(['map' => ['name' => '1']], $file['head'])[1] !== '', 'the number column is needed');
check(att_parse_time('31/01/2027 8:05', 'd/m/Y', 'Africa/Kampala') === '2027-01-31 08:05:00' && att_parse_time('31/02/2027 08:05', 'd/m/Y', 'Africa/Kampala') === null, 'impossible dates are refused');
check(att_parse_time('01/31/2027 5:05 PM', 'm/d/Y', 'Africa/Kampala') === '2027-01-31 17:05:00', 'AM and PM');
check(att_parse_time('2026-06-05T05:00:00Z', 'Y-m-d', 'Africa/Kampala') === '2026-06-05 08:00:00', 'a time with its own zone is moved');
check(att_parse_time('31 Oct 2026 08:05', 'd M Y', 'Africa/Kampala') === '2026-10-31 08:05:00', 'month names');
check(count(att_fitting_formats($file, ['device_user' => 0, 'timestamp' => 2], 'Africa/Kampala')) >= 2, 'day first or month first is reported as unclear');
check(att_event_type('C/In') === 'in' && att_event_type('Check-out') === 'out' && att_event_type('OverTime In') === 'in' && att_event_type('0') === 'in' && att_event_type('Fingerprint') === '', 'in and out');

$card = static fn(string $who, string $days): string => "Pay Period,,,06/01/2026-06/07/2026,,,\r\nEmployee,,,$who,,,\r\nDate,,IN,OUT,Work Time, Daily Total, Note\r\n{$days}Total Hours,,,,,9.00,\r\n,,,,,,\r\n";
$tc = $read(",,,,Timecard Report,,\r\n" . $card('Test Anne (41)', "MON,06/01/2026,8:00 am,5:00 pm,9.00,9.00,\r\nTUE,06/02/2026,7:56 am,,,,Missing OUT\r\n,,,6:43 pm,,,Missing IN\r\nWED,06/03/2026,8:12 am,,,,Missing OUT\r\n,,5:11 pm,,,,Missing OUT\r\nTHU,06/04/2026,,,,,\r\n")
    . $card('Test (Ben) Two (42)', "FRI,06/05/2026,12:02 pm,,,,Missing OUT\r\n") . $card('No Number', "SAT,06/06/2026,8:00 am,,,,Missing OUT\r\n"));
$tm = att_guess($tc['head']);
check($tc['error'] === '' && count($tc['rows']) === 7 && $tc['rows'][7] === ['41', 'Test Anne', '2026-06-02', '', '6:43 pm'], 'NGTeco timecard: a line without a date belongs to the day above', $tc['rows']);
check(att_fitting_formats($tc, $tm, 'Africa/Kampala') === ['Y-m-d'], 'its dates are settled by the weekday, even in a short week');
$tr = att_parse($tc, $tm, 'Y-m-d', 'Africa/Kampala');
$te = array_merge([], ...array_column($tr, 'events'));
check(array_column($te, 'at') === ['2026-06-01 08:00:00', '2026-06-01 17:00:00', '2026-06-02 07:56:00', '2026-06-02 18:43:00', '2026-06-03 08:12:00', '2026-06-03 17:11:00', '2026-06-05 12:02:00'] && $te[6]['name'] === 'Test (Ben) Two' && $te[6]['device_user'] === '42', 'its times and numbers', $te);
check(end($tr)['state'] === 'bad' && end($tr)['message'] === 'No staff number.', 'a person without a number is reported, not dropped');
$tp = static fn(int $a, int $n): array => att_pair(array_slice($te, $a, $n), 'first_last', 2);
check($tp(2, 2)['seconds'] === 38820 && $tp(2, 2)['problem'] === '', 'a long day the clock split in two is one day', $tp(2, 2));
check($tp(4, 2)['out'] === null && $tp(4, 2)['problem'] === 'In was pressed again at 17:11 and Out was not. That is probably the clock out, HR has to confirm it', 'two clock ins are for HR to settle', $tp(4, 2));
check($read(",,,,Timecard Report,,\r\n" . $card('A (1)', "MON,06/02/2026,8:00 am,,,,\r\n"))['error'] !== '', 'dates that do not match their weekday are refused');
check($read(",,,,Timecard Report,,\r\n" . $card('A (1)', "MON,06/01/2026,,,,,\r\n"))['error'] !== '', 'a timecard without times says so');

as_user(10);
check(att_can_import() && !att_can_manage() && !att_can_view_all(), 'IT can import, and not correct or see everybody');
$rows = [];
/* June 2026: Monday is the 1st. Staff 5 = number 1001, staff 7 = 1002. */
$punch = static function (string $no, string $name, string $at, string $state = '') use (&$rows): void {
    $rows[] = "$no,$name," . date('d/m/Y H:i:s', (int)strtotime($at)) . ",$state,Gate,SECRET";
};
foreach (['01', '02', '03', '04', '05', '08', '09', '10', '11', '12', '15', '16', '17', '18', '19', '22', '23', '24', '25', '26', '29', '30'] as $d) {
    if ($d !== '05') {
        $punch('1001', 'Same Name', "2026-06-$d 08:00:00", 'C/In');
        $punch('1001', 'Same Name', "2026-06-$d 17:00:00", 'C/Out');
    }
    if ($d !== '04' && $d !== '05') {
        $punch('1002', 'Same Name', "2026-06-$d 08:30:00", 'C/In');
        $d !== '03' && $punch('1002', 'Same Name', "2026-06-$d 16:00:00", 'C/Out');
    }
}
$punch('1001', 'Same Name', '2026-06-01 08:01:00', 'C/In'); // repeated
$rows[] = '1001,Same Name,99/99/2026 08:00,C/In,Gate,SECRET';
$rows[] = ',Nobody,01/06/2026 08:00,C/In,Gate,SECRET';
$rows[] = '=cmd|x,Bad,01/06/2026 08:00,C/In,Gate,SECRET';
$rows[] = '1003,Visitor,01/01/2099 08:00,C/In,Gate,SECRET';
$file = $read($ng . implode("\r\n", $rows));
$mapping = ['map' => att_guess($file['head']), 'format' => 'd/m/Y', 'timezone' => 'Africa/Kampala'];
check($mapping['map'] == ['device_user' => 0, 'name' => 1, 'timestamp' => 2, 'type' => 3, 'device' => 4], 'NGTeco columns', $mapping['map']);
$parsed = att_parse($file, $mapping['map'], 'd/m/Y', 'Africa/Kampala');
$sum = att_preview($conn, $file, $parsed);
check($sum['bad'] === 4 && $sum['known'] === 0 && count($sum['unknown']) === 2, 'the preview counts problems and unknown numbers', $sum);
check((int)one('SELECT COUNT(*) FROM att_events') === 0, 'the preview saves nothing');
$r = att_commit($conn, 10, 'june.csv', $file, $parsed, $mapping);
check($ok($r) && (int)one('SELECT COUNT(*) FROM att_events') === $sum['new'], 'saved', $r);
check((int)one("SELECT COUNT(*) FROM att_raw WHERE raw_values LIKE '%SECRET%'") === 0, 'the fingerprint column is not stored anywhere');
check((int)one("SELECT COUNT(*) FROM att_raw WHERE state = 'bad'") === 4, 'problem rows are kept with the import');
$n = (int)one('SELECT COUNT(*) FROM att_events');
att_commit($conn, 10, 'june.csv', $file, $parsed, $mapping);
check((int)one('SELECT COUNT(*) FROM att_events') === $n && att_preview($conn, $file, $parsed)['new'] === 0, 'the same file again adds nothing');
check((int)one('SELECT COUNT(*) FROM att_people WHERE user_id IS NOT NULL') === 0, 'names are never matched by themselves');
check(!$ok(att_map_person($conn, 10, '1001', 999)) && $ok(att_map_person($conn, 10, '1001', 5)) && $ok(att_map_person($conn, 10, '1002', 7)), 'numbers are matched by a person');
$daily = $read("Employee ID,Name,Date,First In,Last Out\n9,X,05/06/2026,08:00,17:00\n9,X,06/06/2026,08:00,\n9,X,07/06/2026,,\n9,X,08/06/2026,20:00,05:00\n");
$d = att_parse($daily, att_guess($daily['head']), 'd/m/Y', 'Africa/Kampala');
check(count($d[0]['events']) === 2 && count($d[1]['events']) === 1 && $d[2]['state'] === 'bad' && $d[3]['events'][1]['at'] === '2026-06-09 05:00:00', 'a daily file, with a night shift', $d);

echo "Attendance figures\n";
as_user(6);
$june = static fn(int $u, string $a = '2026-06-01', string $b = '2026-06-30'): array => att_compute($conn, att_staff($conn, [$u]), $a, $b, '2026-07-05')[$u];
$w = $june(5, '2026-06-01', '2026-06-07');
check($w['total']['scheduled'] === 5 && $w['total']['credited'] === 4 && $w['total']['unresolved'] === 1 && $w['total']['state'] === 'Provisional', 'a day without punches is to be checked, not an absence', $w['total']);
check($w['days']['2026-06-01']['repeated'] === 1 && $w['days']['2026-06-01']['minutes'] === 480, 'a repeated punch is ignored and the break taken off', $w['days']['2026-06-01']);
$w = $june(7, '2026-06-01', '2026-06-07');
check($w['days']['2026-06-03']['state'] === 'unresolved' && $w['days']['2026-06-03']['out'] === null && $w['total']['missing'] === 1, 'a missing clock out is flagged and not invented');
check($w['total']['late'] === 3 && $w['days']['2026-06-01']['early'] === true, 'late and early', $w['total']);
check($ok($r = att_correct($conn, 6, ['user_id' => 5, 'work_date' => '2026-06-05', 'kind' => 'day', 'day_kind' => 'Absent', 'reason' => 'Asked'])), 'HR confirms an absence', $r);
$w = $june(5, '2026-06-01', '2026-06-07')['total'];
check($w['credited'] === 4 && $w['eligible'] === 5 && $w['state'] === 'Meets target', 'exactly 80% passes', $w);
check(att_state(['unresolved' => 0, 'coming' => 0, 'eligible' => 10000, 'credited' => 7999], 80) === 'Below target' && att_percent(7999, 10000) === '79.99', '79.99% does not');
check(att_percent(79999, 100000) === '79.99' && att_state(['unresolved' => 0, 'coming' => 0, 'eligible' => 100000, 'credited' => 79999], 80) === 'Below target', '79.999% is not rounded up to 80');
check(att_percent(0, 0) === 'N/A' && att_state(['unresolved' => 0, 'coming' => 0, 'eligible' => 0, 'credited' => 0], 80) === 'N/A', 'no days is N/A, not 0%');
$m = $june(5)['total'];
check($m['scheduled'] === 22 && $m['credited'] === 21 && att_percent($m['credited'], $m['eligible']) === '95.45', 'the month counts its own days and is no average of weeks', $m);
hr_exec($conn, "INSERT INTO hr_leave_requests (user_id, type_id, start_date, end_date, days, status) VALUES (7, 1, '2026-06-04', '2026-06-05', 2, 'Approved')");
$w = $june(7, '2026-06-01', '2026-06-07')['total'];
check($w['excused'] === 2 && $w['eligible'] === 3, 'approved leave is left out', $w);
$d = $june(7, '2026-06-01', '2026-06-07')['days'];
check($w['leave'] === 2 && $d['2026-06-04']['leave'] !== '' && $d['2026-06-03']['leave'] === '', 'and shown as leave, by its name', $d['2026-06-04']);
$full = (int)one('SELECT min_minutes FROM att_schedules WHERE is_default = 1');
check($full === 480 && $june(5)['days']['2026-06-01']['state'] === 'credited' && $june(5)['days']['2026-06-01']['over'] === 0, '08:00 to 17:00 is a full day of 8 hours, without extra hours', $full);
$conn->query('UPDATE att_schedules SET min_minutes = 495 WHERE is_default = 1');
$d = $june(5)['days']['2026-06-01'];
check($d['state'] === 'credited' && $d['over'] === 0 && $d['note'] === '0h 15m less than the 8h 15m needed, within the 15 minutes allowed', '15 minutes less still counts, and says so', $d);
$conn->query('UPDATE att_schedules SET min_minutes = 496 WHERE is_default = 1');
$d = $june(5)['days']['2026-06-01'];
check($d['state'] === 'short' && $d['note'] === '0h 16m less than the 8h 16m needed', '16 minutes less is too short', $d);
$conn->query('UPDATE att_schedules SET min_minutes = 400 WHERE is_default = 1');
$w = $june(5, '2026-06-01', '2026-06-01');
check($w['days']['2026-06-01']['over'] === 80 && $w['total']['over'] === 80 && $w['total']['credited'] === 1, 'time above the full day is extra hours', $w['total']);
$conn->query('UPDATE att_schedules SET min_minutes = 240 WHERE is_default = 1');
att_full_day($conn);
check((int)one('SELECT min_minutes FROM att_schedules WHERE is_default = 1') === 240, 'a later choice of HR is not overwritten');
$conn->query("DELETE FROM att_settings WHERE setting_key = 'full_day_minutes'");
$conn->query("INSERT INTO att_schedules (name, start_time, end_time, break_minutes, min_minutes) VALUES ('Mornings', '08:00', '12:00', 0, 240)");
$sql = (string)file_get_contents(__DIR__ . '/../database/migrations/2027_01_02_attendance_eight_hours.sql') . (string)file_get_contents(__DIR__ . '/../database/migrations/2027_01_03_attendance_nine_hours.sql') . (string)file_get_contents(__DIR__ . '/../database/migrations/2027_01_04_attendance_back_to_eight_hours.sql');
foreach ([1, 2] as $run) {
    $conn->multi_query($sql);
    while ($conn->more_results() && $conn->next_result()) {
    }
}
check($conn->error === '' && (int)one('SELECT min_minutes FROM att_schedules WHERE is_default = 1') === 480 && (int)one("SELECT min_minutes FROM att_schedules WHERE name = 'Mornings'") === 240, 'the migrations move 4 hours to 8, but not for a short working day', $conn->error);
$conn->query("DELETE FROM att_schedules WHERE name = 'Mornings'");
foreach ([[0, 240], [540, 540]] as [$mark, $from]) {
    $conn->query("UPDATE att_schedules SET min_minutes = $from WHERE is_default = 1");
    $conn->query($mark ? "UPDATE att_settings SET setting_value = '540' WHERE setting_key = 'full_day_minutes'" : "DELETE FROM att_settings WHERE setting_key = 'full_day_minutes'");
    att_full_day($conn);
    check((int)one('SELECT min_minutes FROM att_schedules WHERE is_default = 1') === 480, "the page moves $from minutes to 8 hours by itself");
}
hr_exec($conn, "INSERT INTO hr_leave_requests (user_id, type_id, start_date, end_date, days, half_day, status) VALUES (5, 1, '2026-06-02', '2026-06-02', 0.5, 1, 'Approved')");
$conn->query("UPDATE att_events SET event_at = '2026-06-02 12:00:00' WHERE device_user = '1001' AND event_at = '2026-06-02 17:00:00'");
$d = $june(5)['days']['2026-06-02'];
check($d['state'] === 'credited' && $d['minutes'] === 240 && $d['over'] === 0, 'half a day on leave needs 4 hours', $d);
$conn->query("UPDATE att_events SET event_at = '2026-06-02 17:00:00' WHERE device_user = '1001' AND event_at = '2026-06-02 12:00:00'");
$conn->query("DELETE FROM hr_leave_requests WHERE user_id = 5 AND half_day = 1 AND start_date = '2026-06-02'");
$keep = att_settings($conn);
att_save_settings($conn, 6, ['count_break' => '1'] + $keep);
$d = $june(5)['days']['2026-06-01'];
check($d['minutes'] === 540 && $d['over'] === 60, 'the lunch break can be counted instead', $d);
foreach (['0' => 480, '1' => 540] as $count => $minutes) {
    att_save_settings($conn, 6, ['count_break' => (string)$count, 'pairing' => 'pairs'] + $keep);
    foreach (['12:30' => 'out', '13:30' => 'in'] as $at => $type) {
        $conn->query("INSERT IGNORE INTO att_events (device_user, event_at, event_type, event_key) VALUES ('1001', '2026-06-01 $at:00', '$type', SHA2('lunch$at', 256))");
    }
    $d = $june(5)['days']['2026-06-01'];
    check($d['minutes'] === $minutes, "clocking out for lunch, break " . ($count ? 'counted' : 'not counted'), $d);
}
$conn->query("DELETE FROM att_events WHERE event_key IN (SHA2('lunch12:30', 256), SHA2('lunch13:30', 256))");
att_save_settings($conn, 6, $keep);
// Staff 7 works 6.5 hours a day. The checks below are about corrections and messages, so that is enough here.
$conn->query('UPDATE att_schedules SET min_minutes = 240 WHERE is_default = 1');
hr_exec($conn, "INSERT INTO hr_leave_holidays (holiday_date, name) VALUES ('2026-06-09', 'Heroes Day')");
check($june(7, '2026-06-08', '2026-06-14')['total']['scheduled'] === 4, 'a public holiday is not a working day');
$conn->query("UPDATE employee_directory SET start_date = '2026-06-10' WHERE user_id = 7");
check($june(7, '2026-06-08', '2026-06-14')['total']['scheduled'] === 3, 'days before someone joined do not count');
$conn->query("UPDATE employee_directory SET start_date = '2020-01-01', contract_end_date = '2026-06-10' WHERE user_id = 7");
$w = $june(7, '2026-06-08', '2026-06-14');
check($w['days']['2026-06-11']['state'] === 'unresolved', 'punches after the contract date are flagged');
$conn->query('UPDATE employee_directory SET contract_end_date = NULL WHERE user_id = 7');
check(att_compute($conn, att_staff($conn, [5]), '2026-07-01', '2026-07-31', '2026-07-02')[5]['total']['state'] === 'Provisional', 'a period that is not over is provisional');
$night = ['schedule_id' => 0, 'name' => 'Night', 'workdays' => ['1', '2', '3', '4', '5'], 'start_time' => '20:00', 'end_time' => '05:00', 'break_minutes' => 0, 'grace_minutes' => 15, 'min_minutes' => 240];
check($ok($r = att_save_schedule($conn, 6, $night)), 'a night schedule', $r);
att_assign($conn, 6, ['schedule_id' => (int)one("SELECT schedule_id FROM att_schedules WHERE name = 'Night'"), 'from_date' => '2026-06-01', 'users' => [8]]);
foreach ([['2026-06-01 19:55:00', 'in'], ['2026-06-02 05:05:00', 'out'], ['2026-06-02 20:00:00', 'in'], ['2026-06-03 05:00:00', 'out']] as [$at, $type]) {
    hr_exec($conn, 'INSERT INTO att_events (user_id, event_at, event_type, event_key) VALUES (8, ?, ?, ?)', 'sss', [$at, $type, hash('sha256', "8|$at")]);
}
$w = $june(8, '2026-06-01', '2026-06-02');
check($w['total']['credited'] === 2 && $w['days']['2026-06-01']['minutes'] === 550, 'a night shift belongs to the day it started', $w['total']);
$pairs = [['at' => '2026-06-01 08:00:00', 'type' => 'in'], ['at' => '2026-06-01 12:00:00', 'type' => 'out'], ['at' => '2026-06-01 13:00:00', 'type' => 'in'], ['at' => '2026-06-01 17:00:00', 'type' => 'out']];
check(att_pair($pairs, 'pairs', 2)['seconds'] === 8 * 3600 && att_pair(array_slice($pairs, 0, 3), 'pairs', 2)['problem'] !== '', 'several shifts a day');

echo "Corrections\n";
as_user(7);
$ask = ['work_date' => '2026-12-28', 'kind' => 'out', 'time' => '17:00', 'reason' => 'Device was off'];
$recent = date('Y-m-d', strtotime('-3 days'));
check(!$ok(att_request($conn, 7, ['reason' => ''] + $ask)), 'a reason is needed');
check($ok($r = att_request($conn, 7, ['work_date' => $recent] + $ask)), 'staff ask for a correction', $r);
check(!$ok(att_request($conn, 7, ['work_date' => $recent] + $ask)), 'not twice');
$cid = (int)one('SELECT MAX(correction_id) FROM att_corrections');
hr_exec($conn, 'UPDATE att_corrections SET work_date = ? WHERE correction_id = ?', 'si', ['2026-06-03', $cid]);
check((int)one("SELECT COUNT(*) FROM notifications WHERE reference_type = 'attendance_correction' AND user_id IN (6, 11)") === 2, 'HR is told');
as_user(6);
$events = (int)one('SELECT COUNT(*) FROM att_events');
check($ok(att_decide($conn, 6, $cid, true, '')), 'HR accepts');
check(!$ok(att_decide($conn, 6, $cid, true, '')), 'once');
$w = $june(7, '2026-06-01', '2026-06-07');
check($w['days']['2026-06-03']['state'] === 'credited' && (int)one('SELECT COUNT(*) FROM att_events') === $events + 1, 'the day is complete and the device records are unchanged', $w['days']['2026-06-03']['state']);
check(!$ok(att_correct($conn, 6, ['user_id' => 6, 'work_date' => '2026-06-03', 'kind' => 'in', 'time' => '08:00', 'reason' => 'x'])), 'HR cannot correct their own attendance');
$event = (int)one("SELECT event_id FROM att_events WHERE device_user = '1001' AND event_at = '2026-06-01 08:01:00'");
check(!$ok(att_correct($conn, 6, ['user_id' => 7, 'work_date' => '2026-06-01', 'kind' => 'remove', 'event_id' => $event, 'reason' => 'x'])), "a punch of someone else cannot be taken out");
check($ok(att_correct($conn, 6, ['user_id' => 5, 'work_date' => '2026-06-01', 'kind' => 'remove', 'event_id' => $event, 'reason' => 'Wrong'])) && one("SELECT voided_at FROM att_events WHERE event_id = $event") !== null, 'a wrong punch is marked and kept');

check(att_last_day($conn, [7]) === '2026-06-30' && att_last_day($conn, null) === '2026-06-30' && att_last_day($conn, [3]) === null && att_last_day($conn, []) === null, 'the list opens on the latest clock records', [att_last_day($conn, [7]), att_last_day($conn, null)]);

echo "Who sees what\n";
check(att_scope($conn, as_user(8)) === [5, 7] && att_can_view($conn, 8, 5) && !att_can_view($conn, 8, 3), 'a supervisor sees their own team only', att_scope($conn, 8));
check(att_scope($conn, as_user(5)) === [] && !att_can_view($conn, 5, 7) && att_can_view($conn, 5, 5), 'staff see themselves only');
check(att_scope($conn, as_user(2)) === null && !att_can_manage() && !att_can_import(), 'the Executive Director sees all and changes nothing');

echo "Reports and advisories\n";
as_user(6);
check(!$ok(att_verify($conn, 6, 'week', '2026-06-01', '')), 'not before HR confirms the policy');
$off = ['name' => 'Does not clock in', 'no_clock' => '1', 'start_time' => '08:00', 'end_time' => '17:00'];
check(!$ok(att_save_schedule($conn, 6, $off + ['is_default' => '1'])), 'nobody can excuse everyone from clocking by accident');
check($ok($r = att_save_schedule($conn, 6, $off)), 'a schedule for people who do not clock in', $r);
att_assign($conn, 6, ['schedule_id' => (int)one("SELECT schedule_id FROM att_schedules WHERE name = 'Does not clock in'"), 'from_date' => '2026-01-01', 'users' => ['2']]);
$t = att_compute($conn, att_staff($conn, [2]), '2026-06-15', '2026-06-21')[2];
check(att_state($t['total'] ?? $t, 80) === 'N/A', 'they are N/A, with nothing to check', array_diff_key($t, ['days' => 1]));
check($ok(att_save_settings($conn, 6, ['target' => '80', 'timezone' => 'Africa/Kampala', 'send_email' => '', 'confirm' => '1'])) && att_settings($conn)['policy_confirmed'] !== '', 'policy confirmed');
check(!$ok(att_verify($conn, 6, 'month', date('Y-m-d'), '')), 'not for a period that is not over');
// Staff 7 was absent on two days in week 15 June: 3 of 5 = 60%.
$conn->query("UPDATE att_events SET voided_at = NOW() WHERE device_user = '1002' AND DATE(event_at) IN ('2026-06-18', '2026-06-19')");
$r = att_verify($conn, 6, 'week', '2026-06-17', '');
check($ok($r), 'verified', $r);
$rid = (int)$r['id'];
$row = att_report_rows($conn, $rid)[7];
check($row['state'] === 'Provisional', 'days to check keep it provisional', $row);
check($ok(att_release($conn, 6, $rid)) && (int)one('SELECT COUNT(*) FROM att_advisories') === 0, 'so nobody gets a message');
check(!$ok(att_confirm_absent($conn, 6, 'week', '2026-06-15', [3], 'x')), 'someone without a clock number is never marked absent in bulk');
check($ok($r = att_confirm_absent($conn, 6, 'week', '2026-06-15', [7], 'Asked the supervisor')) && str_starts_with($r['message'], '2 '), 'HR confirms two absences', $r);
check(!$ok(att_verify($conn, 6, 'week', '2026-06-15', '')), 'a revision needs a reason');
$r = att_verify($conn, 6, 'week', '2026-06-15', 'Absences confirmed');
check($ok($r) && (int)one("SELECT MAX(version) FROM att_reports") === 2 && att_report_rows($conn, $rid)[7]['state'] === 'Provisional', 'version 2, and version 1 is unchanged');
check(!$ok(att_verify($conn, 6, 'week', '2026-06-15', 'Again')), 'no new version without a change');
check(!$ok(att_release($conn, 6, $rid)), 'an older version cannot be released');
$rid2 = (int)$r['id'];
check($ok($r = att_release($conn, 6, $rid2)), 'released', $r);
$a = hr_row($conn, 'SELECT * FROM att_advisories WHERE user_id = 7');
check($a && $a['kind'] === 'Advice' && str_contains($a['body'], 'was 60%, below the minimum target of 80%') && str_contains($a['body'], 'Dear Staff Seven'), 'the message states the verified figure', $a['body'] ?? null);
check((int)one('SELECT COUNT(*) FROM att_advisories WHERE user_id = 5') === 0, 'nobody on target gets one');
check($a['bell_state'] === 'Sent' && $a['email_state'] === 'Off', 'delivery is recorded', [$a['bell_state'] ?? null, $a['email_state'] ?? null]);
check(!$ok(att_release($conn, 6, $rid2)) && (int)one('SELECT COUNT(*) FROM att_advisories WHERE user_id = 7') === 1, 'a second click sends nothing');
att_deliver($conn, $rid2);
check((int)one("SELECT COUNT(*) FROM notifications WHERE user_id = 7 AND reference_type = 'attendance_advice'") === 1, 'nor does sending again');
check(!str_contains((string)one("SELECT message FROM notifications WHERE user_id = 7 AND reference_type = 'attendance_advice'"), '%'), 'the bell text does not show the figure');
att_correct($conn, 6, ['user_id' => 7, 'work_date' => '2026-06-18', 'kind' => 'day', 'day_kind' => 'Fieldwork', 'reason' => 'Was in the field']);
$r = att_verify($conn, 6, 'week', '2026-06-15', 'Fieldwork found');
att_release($conn, 6, (int)$r['id']);
$b = hr_row($conn, 'SELECT * FROM att_advisories WHERE user_id = 7 ORDER BY advisory_id DESC LIMIT 1');
check($b['kind'] === 'Correction' && (int)$b['previous_id'] === (int)$a['advisory_id'] && str_contains($b['body'], '75%'), 'a revised figure gives a correction linked to the first message', $b['body']);
att_correct($conn, 6, ['user_id' => 7, 'work_date' => '2026-06-19', 'kind' => 'day', 'day_kind' => 'Device problem, worked', 'reason' => 'Supervisor confirmed']);
$r = att_verify($conn, 6, 'week', '2026-06-15', 'Device problem');
att_release($conn, 6, (int)$r['id']);
$c = hr_row($conn, 'SELECT * FROM att_advisories WHERE user_id = 7 ORDER BY advisory_id DESC LIMIT 1');
check($c['kind'] === 'Withdrawal' && str_contains($c['body'], 'Please ignore'), 'and on target it is withdrawn', $c['body']);
check((int)one('SELECT COUNT(*) FROM att_log') > 10, 'everything is in the audit log');

echo "Columns found by themselves, and files taken back\n";
check((att_auto_mapping($tc, 'Africa/Kampala')['format'] ?? '') === 'Y-m-d', 'the NGTeco timecard needs no questions');
check(att_auto_mapping($read($ng . "1001,Anne,05/06/2026 08:00,C/In,Gate,AAAA\r\n"), 'Africa/Kampala') === null, 'an unclear date format is still asked');
check((att_auto_mapping($read($ng . "1001,Anne,25/06/2026 08:00,C/In,Gate,AAAA\r\n"), 'Africa/Kampala')['map'] ?? []) == ['device_user' => 0, 'name' => 1, 'timestamp' => 2, 'type' => 3, 'device' => 4], 'a clear one is not');
check(att_auto_mapping($read("Who,When\r\n1001,25/06/2026 08:00\r\n"), 'Africa/Kampala') === null, 'nor are unknown headings guessed');
$put = static function (int $by, string $name, array $lines) use ($read, $ng, $conn): array {
    $f = $read($ng . implode("\r\n", $lines) . "\r\n");
    $m = ['map' => att_guess($f['head']), 'format' => 'd/m/Y', 'timezone' => 'Africa/Kampala'];
    return att_commit($conn, $by, $name, $f, att_parse($f, $m['map'], $m['format'], $m['timezone']), $m);
};
$at = static fn(string $when): ?array => hr_row($conn, "SELECT * FROM att_events WHERE device_user = '1001' AND event_at = ?", 's', [$when]);
$linesA = ['1001,Five,06/07/2026 08:00,C/In,Gate,x', '1001,Five,06/07/2026 17:00,C/Out,Gate,x', '1001,Five,07/07/2026 08:00,C/In,Gate,x', '1001,Five,07/07/2026 17:00,C/Out,Gate,x', '1001,Five,07/07/2026 18:00,C/Out,Gate,x', '1009,Stranger,06/07/2026 08:00,C/In,Gate,x'];
$before = (int)one('SELECT COUNT(*) FROM att_events');
as_user(10);
$A = (int)$put(10, 'a.csv', $linesA)['id'];
$B = (int)$put(10, 'b.csv', ['1001,Five,07/07/2026 08:00,C/In,Gate,x', '1001,Five,07/07/2026 17:00,C/Out,Gate,x', '1001,Five,07/07/2026 18:00,C/Out,Gate,x', '1001,Five,08/07/2026 08:00,C/In,Gate,x'])['id'];
check((int)one("SELECT events_known FROM att_imports WHERE import_id = $B") === 3, 'two files share three punches');
as_user(6);
att_correct($conn, 6, ['user_id' => 5, 'work_date' => '2026-07-07', 'kind' => 'remove', 'event_id' => (int)$at('2026-07-07 18:00:00')['event_id'], 'reason' => 'Not them']);
as_user(5);
check(!$ok(att_remove_import($conn, 5, $A, 'x')) && $at('2026-07-06 08:00:00') !== null, 'staff cannot remove a file');
as_user(10);
check(!$ok(att_remove_import($conn, 10, $A, '  ')), 'a reason is needed');
check($ok($r = att_remove_import($conn, 10, $A, 'Wrong month')) && $r['removed'] === 3 && $r['moved'] === 2, 'who uploaded it can take it back', $r);
check($at('2026-07-06 08:00:00') === null && (int)$at('2026-07-07 08:00:00')['import_id'] === $B, 'its punches go, and those another file holds stay with that file');
check($at('2026-07-07 18:00:00')['voided_at'] !== null, 'a punch HR left out stays left out');
check((int)one("SELECT COUNT(*) FROM att_people WHERE device_user = '1009'") === 0 && (int)one("SELECT user_id FROM att_people WHERE device_user = '1001'") === 5, 'an unmatched number that came with it goes, a matched one stays');
check(one("SELECT CONCAT(removed_by, removed_reason) FROM att_imports WHERE import_id = $A") === '10Wrong month' && (int)one("SELECT COUNT(*) FROM att_raw WHERE import_id = $A") === 6 && (int)one("SELECT COUNT(*) FROM att_log WHERE action = 'File removed'") === 1, 'the upload, its rows and who removed it are kept');
check(!$ok(att_remove_import($conn, 10, $A, 'Again')), 'once');
check((int)one("SELECT events_new FROM att_imports WHERE import_id = $B") === 3, 'the other file now counts what it holds');
$A2 = $put(10, 'a.csv', $linesA);
check($ok($A2) && $at('2026-07-06 08:00:00') !== null && $at('2026-07-07 18:00:00')['voided_at'] !== null, 'the same file can be uploaded again', $A2);
as_user(6);
att_save_settings($conn, 6, ['target' => '80', 'timezone' => 'Africa/Kampala', 'send_email' => '', 'confirm' => '1']);
$v = att_verify($conn, 6, 'week', '2026-07-06', '');
check($ok($v), 'the week is verified', $v);
$week = att_period($conn, 'week', '2026-07-06');
as_user(10);
check(!$ok(att_remove_import($conn, 10, (int)$A2['id'], 'x')), 'after HR verified the dates only HR can remove the file');
as_user(6);
$r = att_remove_import($conn, 6, (int)$A2['id'], 'Wrong clock');
check($ok($r) && str_contains($r['message'], $week['label']), 'HR can, and is told which periods to check again', $r);
check(att_changed(att_report_rows($conn, (int)$v['id']), att_live($conn, $week)) && count(att_report_rows($conn, (int)$v['id'])) > 0, 'the verified report stays and shows as changed');
check(!$ok(att_release($conn, 6, (int)$v['id'])) && one('SELECT released_at FROM att_reports WHERE report_id = ' . (int)$v['id']) === null, 'old figures cannot be released');
$v = att_verify($conn, 6, 'week', '2026-07-06', 'File removed');
check($ok($v) && $ok(att_release($conn, 6, (int)$v['id'])), 'the new version can');
check($ok(att_remove_import($conn, 6, $B, 'Clean')) && (int)one('SELECT COUNT(*) FROM att_events') === $before + 1, 'nothing else was touched');

echo "Summary\n";
require_once dirname(__DIR__) . '/legacy/includes/attendance-summary.php';
as_user(6);
$juneAll = att_period($conn, 'month', '2026-06-01');
$sum = ats_summary($conn, null, $juneAll);
$live = att_live($conn, $juneAll);
$add = static fn(string $k): int => array_sum(array_map(static fn(array $l): int => (int)$l['total'][$k], $live));
check($sum['totals']['staff'] === count($live) && $sum['totals']['eligible'] === $add('eligible') && $sum['totals']['credited'] === $add('credited') && $sum['totals']['credited'] + $sum['totals']['unresolved'] + $sum['totals']['missed'] === $sum['totals']['eligible'], 'the summary adds up to the staff list', $sum['totals']);
check(array_sum(array_map('array_sum', $sum['days'])) === $sum['totals']['eligible'] && array_sum(array_column($sum['departments'], 'eligible')) === $sum['totals']['eligible'] && array_sum($sum['states']) === count($live), 'so do the days, the departments and the pie of staff');
$trend = $sum['trend'];
check(count($trend) === 6 && end($trend)['eligible'] === $sum['totals']['eligible'] && end($trend)['credited'] === $sum['totals']['credited'] && $trend[0]['percent'] === null, 'the trend ends with this month, and a month without records has no figure', $trend);
$own = ats_summary($conn, [5, 7], $juneAll);
check(array_keys($own['people']) === array_values(array_intersect(array_keys($own['people']), [5, 7])) && $own['totals']['staff'] === 2, 'a supervisor gets only the team');
check(ats_summary($conn, null, $juneAll, 'Programs')['totals']['staff'] < $sum['totals']['staff'], 'one department');
$bad = 0;
foreach ([ats_trend_svg($trend, 80), ats_days_svg($sum['days']), ats_trend_svg(ats_summary($conn, [], $juneAll)['trend'], 80), ats_days_svg([]), evs_pie_svg(ats_pies($sum)['Staff']['slices'])] as $svg) {
    $bad += @simplexml_load_string($svg) === false || str_contains($svg, 'NAN') || str_contains($svg, 'INF') ? 1 : 0;
}
check($bad === 0, 'the graphs are valid, also without data');

echo "Long days\n";
$s0 = ['workdays' => '1,2,3,4,5', 'start_time' => '08:00:00', 'end_time' => '17:00:00', 'is_flexible' => 0];
$pr = static fn(string $a, string $b, string $tb = 'out'): array => att_pair([['at' => "2026-06-10 $a", 'type' => 'in', 'id' => 1], ['at' => "2026-06-10 $b", 'type' => $tb, 'id' => 2]], 'first_last', 2);
$d = $pr('06:00:00', '23:00:00');
check($d['seconds'] === 17 * 3600 && $d['problem'] === '' && att_hours_comment('2026-06-10', $d, $s0, 960, true) === 'Long day, 16h 00m. Came 2h 00m before working hours. Left 6h 00m after working hours', 'six in the morning until eleven at night is one day, with a comment', att_hours_comment('2026-06-10', $d, $s0, 960, true));
check(att_hours_comment('2026-06-10', $pr('07:50:00', '17:30:00'), $s0, 520, false) === '', 'an ordinary day has no comment');
check($pr('06:00:00', '23:00:00', 'in')['likely_out'] === '23:00', 'the second In is offered as the clock out');
check(!isset($pr('08:00:00', '08:10:00', 'in')['likely_out']), 'but not ten minutes after the first');

echo "Staff who left\n";
as_user(6);
$june7 = static fn(): array => att_live($conn, att_period($conn, 'month', '2026-06-01'))[7]['total'] ?? [];
$was = $june7();
$people7 = att_live($conn, att_period($conn, 'month', '2026-07-01'));
check(isset($people7[7]) && !$ok(att_set_exit($conn, 6, 7, '2026-06-30', '')) && !$ok(att_set_exit($conn, 6, 6, '2026-06-30', 'x')) && !$ok(att_set_exit($conn, 6, 7, '2019-01-01', 'x')) && !$ok(att_set_exit($conn, 6, 7, '', 'x')), 'a reason and a real last day are needed, and not for yourself');
check($ok($r = att_set_exit($conn, 6, 7, '2026-06-30', 'Contract ended')), 'someone who left is removed', $r);
$r = att_set_exit($conn, 6, 7, '2026-06-20', 'Contract ended');
check(str_contains($r['message'], 'later punches') && !isset(att_live($conn, att_period($conn, 'week', '2026-06-22'))[7]), 'punches after the last day are reported, and they are off the list', $r);
att_set_exit($conn, 6, 7, '2026-06-30', 'Contract ended');
check(!isset(att_live($conn, att_period($conn, 'month', '2026-07-01'))[7]) && $june7() === $was, 'they leave the list after the last day, and earlier attendance is the same');
$conn->query('UPDATE users SET is_active = 0 WHERE user_id = 7');
check($june7() === $was && att_map_person($conn, 6, '1002', 7)['ok'] && (int)one("SELECT user_id FROM att_people WHERE device_user = '1002'") === 7, 'also when their account is closed, and their clock number stays theirs');
$conn->query('DELETE FROM att_exits WHERE user_id = 7');
check($june7() !== [] && !isset(att_live($conn, att_period($conn, 'month', '2026-07-01'))[7]), 'a closed account without a last day ends at the last punch');
$conn->query('UPDATE users SET is_active = 1 WHERE user_id = 7');
att_set_exit($conn, 6, 7, '2026-06-30', 'Contract ended');
check($ok(att_set_exit($conn, 6, 7, '', '')) && isset(att_live($conn, att_period($conn, 'month', '2026-07-01'))[7]) && (int)one("SELECT COUNT(*) FROM att_log WHERE action IN ('Taken off the list', 'Put back on the list')") === 5, 'they can be put back, and the log shows it');

echo "The Assistant Executive enters requests for the Executive Director\n";
$for = ['for_user' => '2'];
as_user(7);
check(fap_enters_for($conn, 7) === [] && !$ok(rfd_save($conn, 7, 0, $for + ['currency' => 'UGX', 'items' => []], false)), 'nobody can before an Administrator names them');
fap_set($conn, 'ed_assistants', '7', 1);
fap_settings($conn, true);
check(array_keys(fap_enters_for($conn, 7)) === [2] && fap_enters_for($conn, 5) === [], 'only the person named, and only for the Executive Director');
check(!$ok(rfd_save($conn, 7, 0, ['for_user' => '5', 'currency' => 'UGX', 'items' => []], false)), 'not for other staff');
[$eid, $ep] = $claim(7, ['3000'], $for);
$r = rfd_find($conn, $eid);
check((int)$r['requester_id'] === 2 && (int)$r['prepared_by'] === 7 && $r['staff_name'] === 'Ed Two', 'it is the Executive Director\'s refund', $r);
check(array_keys(fap_stage_people($conn, 'Executive', 2, 7)) === [2] && !isset(fap_stage_people($conn, 'Executive', 2)[2]), 'the Executive Director authorises what the assistant enters, not what they send personally');
check(!$ok(rfd_save($conn, 2, $eid, $ep, true)), 'the Executive Director cannot send it themselves');
check($ok($r = rfd_save($conn, 7, $eid, $ep, true)), 'sent', $r);
check((int)one("SELECT COUNT(*) FROM notifications WHERE user_id = 2 AND title LIKE 'Sent in your name%'") === 1, 'the Executive Director is told');
check(fap_actions($conn, (int)fap_gate($conn, 'refund', $eid)['gate_id'])[0]['acted_as'] === 'For the requester', 'the history says who entered it');
check(in_array($eid, array_map('intval', array_column(rfd_list($conn, 7, true), 'refund_id')), true) && in_array($eid, array_map('intval', array_column(rfd_list($conn, 2, true), 'refund_id')), true) && !in_array($eid, array_map('intval', array_column(rfd_list($conn, 2, false), 'refund_id')), true), 'both find it under their own refunds');
check(!fap_can_discuss($conn, 'refund', $eid, 7) && !fap_can_discuss($conn, 'refund', $eid, 2), 'neither reads the internal discussion');
as_user(3);
rfd_check_receipt($conn, 3, $receipt($eid), $figures('3000', '3000'));
check($ok($decide(3, 'refund', $eid, 'return', 'Which trip?')) && (int)one("SELECT COUNT(*) FROM notifications WHERE user_id = 7 AND title LIKE '%returned for changes'") > 0, 'a returned one goes back to the assistant too');
as_user(7);
check($ok($r = rfd_save($conn, 7, $eid, ['for_user' => '7'] + $ep, true)) && (int)fap_gate($conn, 'refund', $eid)['requester_id'] === 2 && (int)fap_gate($conn, 'refund', $eid)['prepared_by'] === 7, 'the assistant corrects it, and cannot make it their own', $r);
as_user(3);
check(!$ok($decide(2, 'refund', $eid, 'accept')), 'not before Finance has agreed');
$r = $decide(3, 'refund', $eid, 'accept', 'Checked');
check($ok($r) && !$ok($decide(2, 'refund', $eid, 'accept')) && $ok($decide(4, 'refund', $eid, 'accept')), 'Finance agrees', $r);
check(!$ok($decide(7, 'refund', $eid, 'accept')) && !$ok($decide(6, 'refund', $eid, 'accept')), 'the assistant cannot authorise it, nor anyone else');
check($ok($decide(2, 'refund', $eid, 'accept')) && (int)fap_gate($conn, 'refund', $eid)['authorized_by'] === 2, 'the Executive Director does');
fap_set($conn, 'people_payer', '4,7', 1);
fap_settings($conn, true);
fap_people($conn, 'payer', true);
check(fap_is($conn, 7, 'payer') && !rfd_can_pay($conn, rfd_find($conn, $eid), fap_gate($conn, 'refund', $eid), 7) && rfd_can_pay($conn, rfd_find($conn, $eid), fap_gate($conn, 'refund', $eid), 4), 'the assistant cannot pay it, even as a payment officer');
fap_set($conn, 'people_payer', '', 1);
fap_settings($conn, true);
fap_people($conn, 'payer', true);

as_user(7);
$conn->query("INSERT INTO procurement_requests (title, estimated_budget, created_by, status, created_at) VALUES ('ED chair', 500000, 2, 'Submitted', NOW())");
$epid = (int)$conn->insert_id;
fap_purchase_submitted($conn, $epid, 2, 7);
$g = fap_gate($conn, 'purchase', $epid);
check((int)$g['requester_id'] === 2 && (int)$g['prepared_by'] === 7 && fap_can_view_purchase($conn, fap_purchase($conn, $epid), 7) && !fap_can_view_purchase($conn, fap_purchase($conn, $epid), 5), 'a purchase works the same way', $g);
check(!$ok(fap_purchase_forward($conn, $epid, 7)), 'the assistant cannot review it for Procurement');
as_user(9);
check($ok(fap_purchase_forward($conn, $epid, 9)) && $ok($decide(3, 'purchase', $epid, 'accept')) && $ok($decide(4, 'purchase', $epid, 'return', 'Too dear')), 'Procurement and Finance act on it');
as_user(7);
$fix = ['title' => 'ED chair', 'items' => [['name' => 'Chair', 'qty' => '1', 'unit' => 'piece', 'price' => '400000']]];
check(!$ok(fap_purchase_revise($conn, 2, $epid, $fix)) && !$ok(fap_purchase_revise($conn, 5, $epid, $fix)) && $ok($r = fap_purchase_revise($conn, 7, $epid, $fix)) && (int)fap_purchase($conn, $epid)['created_by'] === 2, 'the assistant corrects it, the Executive Director and other staff cannot', $r ?? null);
fap_purchase_forward($conn, $epid, 9);
$decide(3, 'purchase', $epid, 'accept');
$decide(4, 'purchase', $epid, 'accept');
check(!$ok($decide(7, 'purchase', $epid, 'accept')) && $ok($decide(2, 'purchase', $epid, 'accept')) && fap_purchase_guard($conn, $epid, '400000', 9) === '', 'authorised by the Executive Director, not by the assistant');
$conn->query("INSERT INTO procurement_requests (title, estimated_budget, created_by, status, created_at) VALUES ('ED own', 100000, 2, 'Submitted', NOW())");
$own = (int)$conn->insert_id;
fap_purchase_submitted($conn, $own, 2);
check(!$ok(fap_purchase_forward($conn, $own, 9)), 'what they send personally waits until somebody is named to authorise it');
fap_set($conn, 'ed_alternate', '6', 1);
fap_settings($conn, true);
fap_purchase_forward($conn, $own, 9);
$decide(3, 'purchase', $own, 'accept');
$decide(4, 'purchase', $own, 'accept');
check(!$ok($decide(2, 'purchase', $own, 'accept')), 'the Executive Director cannot authorise what they sent personally');
check($ok($decide(6, 'purchase', $own, 'accept')), 'the person named in the settings does');
fap_set($conn, 'ed_assistants', '', 1);
fap_settings($conn, true);
[$eid2] = [(int)$conn->query("INSERT INTO fin_refunds (requester_id, prepared_by, staff_name) VALUES (2, 7, 'Ed Two')") ? (int)$conn->insert_id : 0];
check(!$ok(rfd_save($conn, 7, $eid2, $ep, false)), 'someone who is no longer the assistant cannot change it any more');
$conn->query('ALTER TABLE fin_gates DROP COLUMN prepared_by');
fap_add_prepared_by($conn, 'fin_gates');
check((bool)$conn->query("SHOW COLUMNS FROM fin_gates LIKE 'prepared_by'")->fetch_row(), 'tables made by the earlier version get the new column');

array_map('unlink', glob("$dir/*") ?: []);
rmdir($dir);
echo "\n$passes passed, $fails failed\n";
exit($fails ? 1 : 0);
