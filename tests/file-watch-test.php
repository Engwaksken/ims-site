<?php
declare(strict_types=1);

/*
| Tests for legacy/includes/file-watch.php. Needs a THROWAWAY empty database:
|   FW_TEST_DB_PORT=33999 FW_TEST_DB_NAME=fwtest php -d extension=mysqli tests/file-watch-test.php
| Files are created in a temporary folder; no real email is sent.
*/

$port = (int)getenv('FW_TEST_DB_PORT');
if ($port === 0) {
    exit("Set FW_TEST_DB_PORT to a throwaway database server.\n");
}
define('DB_HOST', '127.0.0.1');
define('DB_PORT', $port);
define('DB_USER', getenv('FW_TEST_DB_USER') ?: 'root');
define('DB_PASS', getenv('FW_TEST_DB_PASS') ?: '');
define('DB_NAME', getenv('FW_TEST_DB_NAME') ?: 'fwtest');
define('FW_TEST_ROOT', sys_get_temp_dir() . '/ims-fw-test-' . bin2hex(random_bytes(4)));

require_once dirname(__DIR__) . '/legacy/includes/config.php';
require_once dirname(__DIR__) . '/legacy/includes/file-watch.php';

$fails = 0;
function check(bool $ok, string $label): void
{
    global $fails;
    $fails += $ok ? 0 : 1;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . "\n";
}
$put = static function (string $path, string $text): void {
    @mkdir(dirname(FW_TEST_ROOT . '/' . $path), 0777, true);
    file_put_contents(FW_TEST_ROOT . '/' . $path, $text);
};

$conn = db_connect();
if ($conn->query("SHOW TABLES LIKE 'users'")->num_rows > 0) {
    exit("This database already has a users table. Use an empty one.\n");
}
$conn->query('CREATE TABLE users (user_id INT PRIMARY KEY, full_name VARCHAR(200), email VARCHAR(150), role VARCHAR(100), is_active TINYINT)');
$conn->query("INSERT INTO users VALUES (1,'Ada','ada@example.test','Administrator',1),(2,'Sam','sam@example.test','Staff',1),(3,'Old','old@example.test','Administrator',0),(4,'Sue','sue@example.test','Super Admin',1)");
$conn->query('CREATE TABLE notifications (notification_id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, title VARCHAR(255), message TEXT, type VARCHAR(20), reference_id INT, reference_type VARCHAR(50), is_read TINYINT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
$conn->query("CREATE TABLE ims_roles (role_name VARCHAR(100) PRIMARY KEY, base_role VARCHAR(100), description TEXT, created_at DATETIME NULL)");
$conn->query("INSERT INTO ims_roles (role_name, base_role) VALUES ('Super Admin','Administrator')");

$mails = [];
$works = true;
$mailer = static function (string $to, string $subject, string $html, string $text) use (&$mails, &$works): bool {
    if ($works) {
        $mails[] = [$to, $subject, $text];
    }
    return $works;
};
$run = static fn(): array => fw_check($conn, true, $mailer);
$paths = static fn(array $list): array => array_column($list, 'kind', 'path');
$bells = static fn(): int => (int)$conn->query('SELECT COUNT(*) c FROM notifications')->fetch_assoc()['c'];

$put('legacy/a.php', '<?php 1;');
$put('legacy/b.php', '<?php 2;');
$put('.htaccess', 'x');
$put('legacy/uploads/.htaccess', 'x');
$put('legacy/uploads/cv.pdf', 'pdf');
$put('node_modules/x.php', 'x');
$put('legacy/uploads/old-shell.php', 'planted before the first check');
$r = $run();
check($r['state'] === 'first' && $r['files'] === 5, 'first check counts scripts and config files only');
check($paths($r['new']) === ['legacy/uploads/old-shell.php' => 'new'], 'first check trusts the files, but not a script in uploads');
check(array_column($mails, 0) === ['ada@example.test', 'sue@example.test'] && str_starts_with($mails[0][1], 'Urgent: '), 'active administrators are emailed, marked urgent');
check($bells() === 2, 'and notified');

$mails = [];
$r = $run();
check($r['new'] === [] && !$mails && $bells() === 2, 'the same change is not announced twice');

$put('legacy/b.php', '<?php hacked;');
$mtime = filemtime(FW_TEST_ROOT . '/legacy/a.php');
$put('legacy/a.php', '<?php 9;');
touch(FW_TEST_ROOT . '/legacy/a.php', $mtime);
$put('public/images/logo.php.jpg', 'x');
$put('legacy/exports/shell.php', 'x');
$put('legacy/exports/export.php', 'x');
unlink(FW_TEST_ROOT . '/.htaccess');
$works = false;
$r = $run();
$k = $paths($r['new']);
ksort($k);
check($k === ['.htaccess' => 'removed', 'legacy/a.php' => 'changed', 'legacy/b.php' => 'changed', 'legacy/exports/export.php' => 'new', 'legacy/exports/shell.php' => 'new', 'public/images/logo.php.jpg' => 'new'],
    'new, changed and removed files are found, even with an old date and same size');
$urgent = array_column(array_filter($r['new'], static fn(array $c): bool => (bool)$c['is_urgent']), 'path');
sort($urgent);
check($urgent === ['legacy/exports/shell.php', 'public/images/logo.php.jpg'], 'scripts in file-only folders are urgent');
$n = $bells();
$works = true;
$r = $run();
check($r['emailed'] === 2 && count($mails) === 2 && $bells() === $n, 'failed emails are tried again without a second notification');

$put('legacy/b.php', '<?php 2;');
$run();
check(!isset($paths(fw_open($conn))['legacy/b.php']), 'a change that was undone is closed');

$seen = array_column(fw_open($conn), 'sha256', 'change_id');
$put('legacy/a.php', '<?php again;');
$run();
$done = fw_accept($conn, $seen, 1);
check(!in_array('legacy/a.php', $done, true) && count($done) === 5, 'accepting leaves a file that changed again');
check($paths(fw_open($conn)) === ['legacy/a.php' => 'changed'], 'it stays on the list');
fw_accept($conn, array_column(fw_open($conn), 'sha256', 'change_id'), 1);
$mails = [];
$r = $run();
check($r['new'] === [] && fw_open($conn) === [] && !$mails, 'accepted files are trusted');

$other = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
$other->query("SELECT GET_LOCK('ims_file_watch', 0)");
check($run()['state'] === 'busy', 'two checks do not run together');
$other->close();

$all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(FW_TEST_ROOT, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($all as $f) {
    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
}
rmdir(FW_TEST_ROOT);
echo $fails === 0 ? "All passed\n" : "$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
