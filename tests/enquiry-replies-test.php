<?php
declare(strict_types=1);

/*
| Tests for enquiries and their automatic replies: legacy/includes/enquiries.php and enquiry-replies.php.
| Needs a THROWAWAY, empty database (never the real one; the test creates and fills tables):
|   ENQ_TEST_DB_PORT=33999 php -d extension=mysqli tests/enquiry-replies-test.php
|   (optional ENQ_TEST_DB_HOST, _USER, _PASS, _NAME; default name enqtest)
| Sends no email: sendEmail() is replaced below.
*/

$port = (int)getenv('ENQ_TEST_DB_PORT');
if ($port === 0) {
    exit("Set ENQ_TEST_DB_PORT to a throwaway database server.\n");
}
define('DB_HOST', getenv('ENQ_TEST_DB_HOST') ?: '127.0.0.1');
define('DB_PORT', $port);
define('DB_USER', getenv('ENQ_TEST_DB_USER') ?: 'root');
define('DB_PASS', getenv('ENQ_TEST_DB_PASS') ?: 'x');
define('DB_NAME', getenv('ENQ_TEST_DB_NAME') ?: 'enqtest');

$mails = [];
function sendEmail(string|array $to, string $subject, string $body, ?string $alt = null): bool|string
{
    global $mails;
    $mails[] = ['to' => (array)$to, 'subject' => $subject, 'body' => $body, 'alt' => (string)$alt];
    return true;
}

$root = dirname(__DIR__) . '/legacy/includes/';
require_once $root . 'config.php';
require_once $root . 'enquiries.php';

$fails = 0;
function check(bool $ok, string $label, mixed $got = null): void
{
    global $fails;
    $fails += $ok ? 0 : 1;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . ($ok || $got === null ? '' : ' | got ' . json_encode($got)) . "\n";
}
$at = static fn(string $t): DateTimeImmutable => new DateTimeImmutable($t);

$conn = db_connect();
if ($conn->query("SHOW TABLES LIKE 'users'")->num_rows > 0) {
    exit("This database already has a users table. Use an empty one.\n");
}
foreach ([
    'CREATE TABLE users (user_id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(100), full_name VARCHAR(200), email VARCHAR(150), role VARCHAR(100), is_active TINYINT DEFAULT 1)',
    "INSERT INTO users (username, full_name, email, role) VALUES ('a', 'Admin One', 'admin@example.test', 'Administrator'), ('o', 'Ops Two', 'ops@example.test', 'Operations/Admin'),
        ('c', 'Comms Three', 'comms@example.test', 'Communications Lead'), ('o2', 'Ops Four', 'ops4@example.test', 'Operations/Admin'), ('s', 'Staff Five', 'staff@example.test', 'Staff')",
    'CREATE TABLE hr_leave_holidays (holiday_date DATE PRIMARY KEY, name VARCHAR(120))',
    "INSERT INTO hr_leave_holidays VALUES ('2026-12-25', 'Christmas Day'), ('2027-01-01', 'New Year')",
    'CREATE TABLE hr_leave_requests (request_id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, start_date DATE, end_date DATE, status VARCHAR(12))',
] as $sql) {
    $conn->query($sql);
}
$_SESSION['user_id'] = 1;
$_SESSION['role'] = 'Administrator';

echo "Tables and first wording\n";
check(enq_ensure_schema($conn) && enr_ensure_schema($conn), 'tables');
$replies = enr_replies($conn);
check(array_keys($replies) === array_keys(ENQ_TOPICS) && !array_filter($replies, fn($r) => !(int)$r['enabled']), 'every subject has a reply, switched on');
check(!array_filter($replies, fn($r) => enr_text_error($r['body'], 'reply', 'x')) && !enr_text_error(ENR_DEFAULTS['closed_text'], 'closed', 'x') && !enr_text_error(ENR_DEFAULTS['holiday_text'], 'holiday', 'x'), 'the first wording is valid');

echo "Office hours\n";
$s = enr_settings($conn);
$h = enr_holidays($conn, '2026-12-01', '2027-01-31');
check(enr_state($at('2026-12-28 09:00'), $s, $h) === 'open' && enr_state($at('2026-12-28 17:00'), $s, $h) === 'closed' && enr_state($at('2026-12-27 10:00'), $s, $h) === 'closed' && enr_state($at('2026-12-25 10:00'), $s, $h) === 'holiday', 'open, evening, Sunday and holiday');
check(enr_next_open($at('2026-12-24 18:00'), $s, $h)->format('Y-m-d H:i') === '2026-12-28 08:00' && enr_next_open($at('2026-12-28 06:00'), $s, $h)->format('Y-m-d H:i') === '2026-12-28 08:00', 'opening again skips the holiday and the weekend');
check(enr_work_minutes($at('2026-12-24 16:00'), $at('2026-12-28 09:30'), $s, $h) === 150, 'office minutes over a holiday weekend', enr_work_minutes($at('2026-12-24 16:00'), $at('2026-12-28 09:30'), $s, $h));
check(enr_work_minutes($at('2026-12-28 10:00'), $at('2026-12-28 09:00'), $s, $h) === 0, 'never less than nothing');
check(enr_hours_label($s) === 'Monday to Friday, 8:00 AM to 5:00 PM' && enr_hours_label(['days' => '1,3,6'] + $s) === 'Monday, Wednesday, Saturday, 8:00 AM to 5:00 PM', 'hours in words');

echo "The reply\n";
$open = enr_reply_now($conn, 'tour', $at('2026-12-28 09:00'));
$closed = enr_reply_now($conn, 'tour', $at('2026-12-28 20:00'));
$holiday = enr_reply_now($conn, 'tour', $at('2026-12-25 10:00'));
check(!str_contains((string)$open, 'closed') && str_starts_with((string)$closed, 'Our office is closed at the moment. We open again on Tuesday 29 December at 8:00 AM.') && str_starts_with((string)$holiday, 'Our office is closed today for Christmas Day. We open again on Monday 28 December'), 'by the time it arrives', [$open, $closed, $holiday]);
check(!preg_match('/\{\w+\}/', implode('', array_map(fn($t) => enr_reply_now($conn, $t, $at('2026-12-25 10:00')), array_keys(ENQ_TOPICS)))), 'no field is left unfilled');
check(enr_html('See https://a.test/x?y=1&z=2. <b>') === 'See <a href="https://a.test/x?y=1&amp;z=2" target="_blank" rel="noopener">Click Here</a>. &lt;b&gt;' && enr_plain('See https://a.test/x.') === 'See Click Here (https://a.test/x).', 'links are shown as Click Here and the rest is plain text', enr_html('See https://a.test/x?y=1&z=2. <b>'));

echo "Saving\n";
$post = ['closed_text' => $s['closed_text'], 'holiday_text' => $s['holiday_text'], 'reply' => array_map(fn($r) => ['enabled' => '1', 'body' => $r['body'], 'assign_to' => $r['assign_to']], $replies)];
check(enr_save_replies($conn, $post, 1) === [true, 'Nothing was changed.'], 'nothing changed');
$bad = $post;
$bad['reply']['space']['body'] = 'We open on {back} again';
check(!enr_save_replies($conn, $bad, 1)[0], 'a field in the wrong place is refused');
$bad['reply']['space']['body'] = 'Hello there {firstname}';
check(!enr_save_replies($conn, $bad, 1)[0], 'an unknown field is refused');
$bad = $post;
$bad['reply']['space']['assign_to'] = 'user:999';
check(!enr_save_replies($conn, $bad, 1)[0], 'an unknown person is refused');
unset($post['reply']['programme']['enabled']);
check(enr_save_replies($conn, $post, 1)[0] && enr_reply_now($conn, 'programme') === null && enr_reply_now($conn, 'other') !== null, 'one subject can be switched off');
check(!enr_save_hours($conn, ['days' => ['1'], 'opens' => '17:00', 'closes' => '08:00', 'remind_hours' => 4, 'late_hours' => 9], 1)[0] && !enr_save_hours($conn, ['days' => [], 'opens' => '08:00', 'closes' => '17:00', 'remind_hours' => 4, 'late_hours' => 9], 1)[0], 'wrong hours are refused');

echo "A new enquiry\n";
$new = fn(string $topic, string $email): array => ['topic' => $topic, 'full_name' => 'Client ' . $topic, 'email' => $email, 'phone' => '0700000000', 'organisation' => '', 'message' => "Question about $topic from $email", 'preferred_date' => null, 'heard_from' => ''];
$mails = [];
$run = bin2hex(random_bytes(4)); // the hourly limit is kept in files
$_SERVER['REMOTE_ADDR'] = '10.' . random_int(1, 250) . '.' . random_int(1, 250) . '.' . random_int(1, 250);
check(enq_create($conn, $new('partnership', "p$run@example.test")) === null, 'saved');
$e = gb_rows($conn, 'SELECT * FROM enquiries ORDER BY enquiry_id DESC LIMIT 1')[0];
$m = gb_rows($conn, 'SELECT * FROM enquiry_messages WHERE enquiry_id = ?', 'i', [(int)$e['enquiry_id']]);
check($e['status'] === 'New' && (int)$e['assigned_to'] === 3 && count($m) === 1 && $m[0]['kind'] === 'auto' && (int)$m[0]['emailed'] === 1, 'the reply is kept, the enquiry stays New and goes to communications', [$e, $m]);
check(count($mails) === 2 && $mails[0]['to'] === ["p$run@example.test"] && str_contains($mails[0]['alt'], 'answer within 1 working day') && !str_contains($mails[0]['body'], 'Question about') && $mails[1]['to'] === ['comms@example.test'], 'one email to the client without their words, one to the person who has it', array_map(fn($x) => [$x['to'], $x['alt']], $mails));
$conn->query("INSERT INTO hr_leave_requests (user_id, start_date, end_date, status) VALUES (2, CURDATE(), CURDATE(), 'Approved')");
enq_create($conn, $new('space', "s$run@example.test"));
check((int)gb_rows($conn, 'SELECT assigned_to FROM enquiries ORDER BY enquiry_id DESC LIMIT 1')[0]['assigned_to'] === 4, 'someone on leave is passed over');
$conn->query('DELETE FROM hr_leave_requests');
enq_create($conn, $new('tour', "t$run@example.test"));
check((int)gb_rows($conn, 'SELECT assigned_to FROM enquiries ORDER BY enquiry_id DESC LIMIT 1')[0]['assigned_to'] === 2, 'the one with the fewest open enquiries gets it');
$mails = [];
enq_create($conn, $new('programme', "g$run@example.test"));
$last = gb_rows($conn, 'SELECT * FROM enquiries ORDER BY enquiry_id DESC LIMIT 1')[0];
check($last['assigned_to'] === null && str_contains($mails[0]['alt'], 'will answer by email') && count($mails[1]['to']) === 3 && !gb_rows($conn, 'SELECT 1 FROM enquiry_messages WHERE enquiry_id = ?', 'i', [(int)$last['enquiry_id']]), 'switched off: the short confirmation, and every manager is told', $mails);

echo "Reminders\n";
$conn->query("UPDATE enquiries SET created_at = '2026-12-28 08:00:00'");
$conn->query("UPDATE enquiries SET created_at = '2026-10-01 08:00:00' WHERE topic = 'tour'");
$mails = [];
check(enr_remind($conn, $at('2026-12-28 20:00'))['state'] === 'closed' && enr_remind($conn, $at('2026-12-28 11:59'))['remind'] === 0 && !$mails, 'not in the evening, and not too early');
$r = enr_remind($conn, $at('2026-12-28 12:00'));
$to = array_merge(...array_column($mails, 'to'));
sort($to);
check($r['remind'] === 3 && $r['late'] === 0 && $to === ['admin@example.test', 'comms@example.test', 'ops4@example.test', 'ops@example.test'], 'the person who has it, and managers when nobody does; old ones are left', [$r, $to]);
check(enr_remind($conn, $at('2026-12-28 12:30'))['people'] === 0, 'only once');
$mails = [];
$r = enr_remind($conn, $at('2026-12-29 08:00'));
check($r['late'] === 3 && $r['remind'] === 0 && count($mails) === 3 && str_starts_with($mails[0]['subject'], '3 enquiries are waiting, 3 late'), 'managers get one message about all the late ones', [$r, array_column($mails, 'subject')]);

echo "Response times\n";
$e = enq_get($conn, 1);
$mails = [];
check(enq_reply($conn, $e, 'Here is the answer https://a.test/p', 3, 'Comms Three')[0] && str_contains($mails[0]['body'], '>Click Here</a>'), 'a person answers, with the link hidden');
$conn->query("UPDATE enquiry_messages SET created_at = '2026-12-28 09:30:00' WHERE kind = 'reply'");
$f = enr_figures($conn, '2026-12-28', '2026-12-28', $at('2026-12-29 10:00'));
check($f['all'] === ['received' => 3, 'answered' => 1, 'average' => 90, 'in_time' => 100] && $f['waiting'] === 3 && $f['late'] === 3 && isset($f['staff']['Comms Three']), 'automatic replies are not counted as answers', $f);

echo "Saved answers and drafts\n";
check(!enr_save_answer($conn, ['question' => 'x', 'body' => 'y'], 1)[0] && enr_save_answer($conn, ['question' => 'What are the prices?', 'body' => 'From UGX 1 a day.', 'topic' => 'space', 'on_form' => '1'], 1)[0], 'an answer is saved');
check(enr_answers($conn, 'space')[0]['topic'] === 'space' && count(enr_answers($conn, '', true)) === 2, 'the right subject comes first; only marked ones are public');
$private = ['message' => 'I am Sarah Nakato, call 0772 123 456 or sarah@example.com. What does a desk cost?', 'full_name' => 'Sarah Nakato', 'topic' => 'space', 'enquiry_id' => 1];
$prompt = enr_draft_prompt($conn, $private);
check(!preg_match('/Sarah|Nakato|0772|sarah@/i', $prompt) && str_contains($prompt, 'What does a desk cost?') && str_contains($prompt, 'From UGX 1 a day.'), 'the AI gets the question and our facts, not who asked', $prompt);
check(!enr_draft($conn, $private, 1, fn() => ['answer' => 'x'])[0], 'drafts are off until switched on');
enr_save_hours($conn, ['days' => ['1', '2'], 'opens' => '08:00', 'closes' => '17:00', 'remind_hours' => 4, 'late_hours' => 9, 'ai_drafts' => '1'], 1);
check(enr_draft($conn, $private, 1, fn() => ['answer' => 'A desk is [CHECK: price].']) === [true, 'A desk is [CHECK: price].'] && !enr_draft($conn, $private, 1, fn() => throw new RuntimeException('no key'))[0], 'a draft comes back, or a clear message');

echo $fails ? "\n$fails FAILED\n" : "\nAll passed.\n";
exit($fails ? 1 : 0);
