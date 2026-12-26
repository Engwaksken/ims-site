<?php
declare(strict_types=1);

/*
| Tests for legacy/includes/greetings.php (birthday and public holiday messages).
| Needs a THROWAWAY database (never the real one; the test creates and fills tables):
|   GREET_TEST_DB_PORT=33999 php -d extension=mysqli tests/greetings-test.php
|   (optional GREET_TEST_DB_HOST, _USER, _PASS, _NAME; default name greettest)
| No real email is sent: emails go to an in-memory fake.
*/

$port = (int)getenv('GREET_TEST_DB_PORT');
if ($port === 0) {
    exit("Set GREET_TEST_DB_PORT to a throwaway database server.\n");
}
define('DB_HOST', getenv('GREET_TEST_DB_HOST') ?: '127.0.0.1');
define('DB_PORT', $port);
define('DB_USER', getenv('GREET_TEST_DB_USER') ?: 'root');
define('DB_PASS', getenv('GREET_TEST_DB_PASS') ?: '');
define('DB_NAME', getenv('GREET_TEST_DB_NAME') ?: 'greettest');

$root = dirname(__DIR__) . '/legacy/includes/';
require_once $root . 'config.php';
require_once $root . 'greetings.php';

$fails = 0;
function check(bool $ok, string $label): void
{
    global $fails;
    $fails += $ok ? 0 : 1;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . "\n";
}

$conn = db_connect();
if ($conn->query("SHOW TABLES LIKE 'users'")->num_rows > 0) {
    exit("This database already has a users table. Use an empty one.\n");
}
$year = (int)date('Y');
$today = "$year-06-15";
$born = static fn(int $age, string $md = '06-15'): string => ($year - $age) . '-' . $md;

foreach ([
    'CREATE TABLE users (user_id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(100), full_name VARCHAR(200), email VARCHAR(150), role VARCHAR(100), phone VARCHAR(20), is_active TINYINT DEFAULT 1, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, last_login DATETIME NULL)',
    'CREATE TABLE employee_directory (employee_id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, date_of_birth DATE NULL)',
    'CREATE TABLE beneficiaries (beneficiary_id INT AUTO_INCREMENT PRIMARY KEY, first_name VARCHAR(100), last_name VARCHAR(100), email VARCHAR(150), date_of_birth DATE NULL)',
    'CREATE TABLE applications (application_id INT AUTO_INCREMENT PRIMARY KEY, submitted_by INT, status VARCHAR(30), form_answers MEDIUMTEXT)',
    'CREATE TABLE notifications (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, title VARCHAR(255), message TEXT, type VARCHAR(20), reference_id INT, reference_type VARCHAR(50), is_read TINYINT DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE menu_role_permissions (menu_id INT, role VARCHAR(100))',
    "INSERT INTO users (user_id, full_name, email, role, is_active) VALUES (1,'Dr. Staff One','s1@example.test','Staff',1),(2,'Member Two','m2@example.test','Member',1),
        (3,'Applicant Three','a3@example.test','Applicant',1),(4,'Closed Four','c4@example.test','Staff',0),(5,'Muted Five','m5@example.test','Member',1),(6,'Stopped Six','x6@example.test','Member',1),
        (7,'Not Today','n7@example.test','Staff',1)",
    "INSERT INTO employee_directory (user_id, date_of_birth) VALUES (1,'{$born(30)}'),(4,'{$born(40)}'),(7,'{$born(30, '06-16')}')",
    "INSERT INTO beneficiaries (first_name, last_name, email, date_of_birth) VALUES ('Part','Icipant','p1@example.test','{$born(25)}'),('Part','Icipant','P1@example.test','{$born(25)}'),
        ('Member','Two','M2@example.test','{$born(28)}'),('Shared','Inbox','p1@example.test','{$born(26, '01-01')}')",
] as $sql) {
    if (!$conn->query($sql)) {
        exit("Setup failed: {$conn->error}\n");
    }
}
$answers = json_encode(['answers' => [['label' => 'Place of birth', 'type' => 'text', 'value' => 'Mbarara'], ['label' => 'Date of Birth', 'type' => 'date', 'value' => $born(24)]]]);
$conn->query("INSERT INTO applications (submitted_by, status, form_answers) VALUES (3, 'Submitted', '" . $conn->real_escape_string($answers) . "')");

echo "Dates and wording\n";
check(greet_dob('05 Mar 2001') === '2001-03-05' && greet_dob('2001-3-5') === '2001-03-05', 'both date styles are read');
check(greet_dob('2001-02-30') === null && greet_dob('2001') === null && greet_dob(date('Y-m-d')) === null && greet_dob('') === null, 'impossible dates are refused');
check(greet_is_birthday('2000-02-29', '2027-02-28') && !greet_is_birthday('2000-02-29', '2028-02-28') && greet_is_birthday('2000-02-29', '2028-02-29'), '29 February');
check(greet_first_name('Dr. Jane Doe') === 'Jane' && greet_first_name('') === 'friend', 'first names');
$h = greet_uganda_holidays(2027);
check($h['2027-03-26'] === 'Good Friday' && $h['2027-03-29'] === 'Easter Monday' && count($h) === 12, 'Easter 2027');
check(isset(greet_uganda_holidays(2026)['2026-04-06'], greet_uganda_holidays(2038)['2038-04-26']), 'Easter 2026 and 2038');

echo "Set up\n";
check(greet_ensure_schema($conn), 'tables are created');
check(count(greet_messages($conn)) === 3, 'three starting messages');
greet_add_yearly_holidays($conn);
$next = $year + 1;
check(count(greet_holidays($conn, "$next-01-01", "$next-12-31")) === 12 && greet_holidays($conn, "$year-01-01", date('Y-m-d')) === [], 'coming holidays are added, not today or earlier');
$conn->query("DELETE FROM hr_leave_holidays WHERE holiday_date = '$next-01-26'");
greet_add_yearly_holidays($conn);
check(greet_holidays($conn, "$next-01-26", "$next-01-26") === [], 'a deleted holiday is not added again');
$conn->query('DELETE FROM hr_leave_holidays');
$conn->query("INSERT INTO users (user_id, full_name, email, role, date_of_birth) VALUES (8,'Donor Eight','d8@example.test','Donor/Partner','{$born(50)}')");
$conn->query("UPDATE users SET date_of_birth = '{$born(33)}' WHERE user_id IN (2, 5, 6)");
require_once $root . 'notification-prefs.php';
np_save($conn, 5, false, ['greetings' => []] + array_fill_keys(array_keys(NP_GROUPS), ['bell' => 1, 'popup' => 1]));
check(greet_set_optout($conn, ' X6@example.test ', true, 1)['ok'], 'an email address can be stopped');

$mail = [];
$works = true;
$mailer = static function (string $to, string $subject, string $body, bool $account) use (&$mail, &$works): bool {
    $mail[] = [$to, $subject, $body];
    return $works;
};
$to = static function () use (&$mail): array {
    $list = array_column($mail, 0);
    sort($list);
    $mail = [];
    return $list;
};

echo "Birthdays\n";
greet_fill_applicant_dobs($conn);
$dry = greet_dispatch($conn, 0, true, $today, $mailer);
check($dry['sent'] === 4 && $mail === [] && (int)$conn->query('SELECT COUNT(*) FROM greeting_log')->fetch_row()[0] === 0, 'dry run counts and sends nothing');
$r = greet_dispatch($conn, 0, false, $today, $mailer);
check($r['sent'] === 4 && $r['app'] === 4, 'four people greeted by email and notification');
check(!preg_match('/\d/', implode(' ', array_merge(...array_map(static fn($m) => [$m[1], $m[2]], $mail)))), 'no age or year in the messages');
check($mail[0][1] === 'Happy birthday, Staff', 'staff first, name filled in');
check($to() === ['a3@example.test', 'd8@example.test', 'm2@example.test', 's1@example.test'], 'not closed, muted, stopped, other dates or participants');
check(greet_dispatch($conn, 0, false, $today, $mailer)['people'] === 0 && $to() === [], 'a second run sends nothing');
check((int)$conn->query("SELECT COUNT(*) FROM notifications WHERE reference_type = 'greeting'")->fetch_row()[0] === 4, 'notifications are saved');
$save = static fn(array $m, int $id = 0): array => greet_save_message($conn, $id, $m + ['via_app' => 1, 'via_email' => 1, 'is_active' => 1, 'subject' => 'Hello {full_name}', 'body' => 'Text'], 1);
$save(['kind' => 'birthday', 'audiences' => ['participant']]);
check(greet_dispatch($conn, 0, false, $today, $mailer)['sent'] === 1 && $to() === ['p1@example.test'], 'participants once a message includes them, listed twice = one email');

echo "Holidays and dated messages\n";
$day = "$year-06-09";
check(greet_add_uganda_holidays($conn, $year)['ok'] && greet_holidays($conn, $day, $day) === [$day => "National Heroes' Day"], 'holidays are added to Leave');
$save(['kind' => 'holiday', 'holiday_name' => "National Heroes' Day", 'audiences' => ['staff'], 'subject' => 'Heroes {holiday}']);
greet_skip_holiday($conn, $day, true, 1);
check(greet_dispatch($conn, 0, false, $day, $mailer)['people'] === 0, 'a skipped holiday sends nothing');
greet_skip_holiday($conn, $day, false, 1);
check(greet_dispatch($conn, 2, false, $day, $mailer)['state'] === 'more' && count($mail) === 2, 'a small batch stops at its size');
greet_dispatch($conn, 0, false, $day, $mailer);
check($mail[0][1] === "Heroes National Heroes' Day", 'the message for that holiday wins for staff');
check($to() === ['a3@example.test', 'm2@example.test', 'n7@example.test', 's1@example.test'], 'the rest follow, nobody twice');
greet_skip_holiday($conn, "$next-06-09", true, 1);
greet_save_holiday($conn, '', "$next-06-09", 'Heroes', 1);
check(!greet_save_holiday($conn, '', "$next-06-09", 'Other', 1)['ok'], 'two holidays cannot share a date');
check(greet_save_holiday($conn, "$next-06-09", "$next-06-10", 'Heroes Two', 1)['ok'] && greet_holidays($conn, "$next-06-09", "$next-06-10") === ["$next-06-10" => 'Heroes Two']
    && greet_settings($conn)['skip_dates'] === ["$next-06-10"], 'a holiday is moved and renamed, with its "do not send"');
greet_save_holiday($conn, $day, $day, 'Heroes Day', 1);
check(greet_pick(greet_messages($conn), 'holiday', 'staff', 'Heroes Day')['subject'] === 'Heroes {holiday}', 'its message follows a new name');
$p = greet_periods('2027-01-01');
check($p['week'][1] === '2026-12-28' && $p['week'][2] === '2027-01-03' && $p['month'][2] === '2027-01-31' && greet_period_days($p['year'][1], $p['year'][2]) === 365, 'week, month and year');
$future = date('Y-m-d', strtotime('+10 days'));
$id = $save(['kind' => 'custom', 'send_date' => $future, 'audiences' => ['staff', 'participant']])['id'];
$works = false;
check(greet_dispatch($conn, 0, false, $future, $mailer)['failed'] === 3, 'failed emails are counted');
$works = true;
$to();
$again = greet_dispatch($conn, 0, false, $future, $mailer);
check($again['sent'] === 3 && $again['app'] === 0 && count($to()) === 3, 'failed emails are tried again, without a second notification');

echo "Limits and settings\n";
greet_save_settings($conn, ['enabled' => 1, 'email_daily_limit' => 0], 1);
$save(['kind' => 'custom', 'send_date' => $future, 'audiences' => ['member']]);
$r = greet_dispatch($conn, 0, false, $future, $mailer);
check($r['over_limit'] === 1 && $r['app'] === 1 && $mail === [], 'over the email limit: notification only');
greet_save_settings($conn, ['email_daily_limit' => 300], 1);
check(greet_dispatch($conn, 0, false, "$year-10-09", $mailer)['state'] === 'paused', 'paused sends nothing');

echo "Checks on what is written\n";
check(!$save(['kind' => 'birthday', 'audiences' => []])['ok'], 'nobody chosen');
check(!$save(['kind' => 'birthday', 'audiences' => ['staff'], 'body' => 'You are {age}'])['ok'], 'unknown placeholder');
check(!$save(['kind' => 'custom', 'audiences' => ['staff'], 'send_date' => '2020-01-01'])['ok'], 'date in the past');
check(!$save(['kind' => 'birthday', 'audiences' => ['staff'], 'via_app' => 0, 'via_email' => 0])['ok'], 'no way to send');
check($save(['kind' => 'birthday', 'audiences' => ['staff'], 'subject' => "Changed\nline"], $id)['ok'] && greet_message($conn, $id)['subject'] === 'Changed line', 'edit, one-line subject');
check(greet_pick(greet_messages($conn), 'birthday', 'staff')['subject'] === 'Changed line', 'the newest of two equal messages wins');

echo "Coming up\n";
$list = greet_upcoming_birthdays(greet_people($conn), "$year-06-14", 30);
check($list[0]['day'] === "$year-06-15" && end($list)['name'] === 'Not Today', 'sorted by day');

echo $fails === 0 ? "All passed\n" : "$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
