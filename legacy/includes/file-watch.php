<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| File watch: tells administrators about new, changed or removed PHP files
|--------------------------------------------------------------------------
| A planted or edited PHP file is the usual sign of a break-in. The first
| check records every script and server config file (path and SHA-256) in the
| database as trusted. Later checks compare with that list and send a
| notification and an email for each difference, once. An administrator then
| accepts the changes (Settings > Security), normally after an update.
|
| Runs from cron (legacy/cron/file-watch.php), or hourly after a page has been
| sent when cron is not scheduled (file-watch-lazy.php).
|
| Limit: someone who controls the whole server can also switch this off.
*/

const FW_SCRIPT = '/\.(?:php\d?|phtml|phar|pht|phps|inc|cgi|pl|py|sh|asp|aspx|jsp|shtml)$|(?:^|\/)(?:\.htaccess|\.user\.ini|php\.ini)$|\.(?:php\d?|phtml|phar)\./i';
/** Folders that only hold files: a script here is never part of the system. */
const FW_NO_SCRIPTS = '#^(?:legacy/|public/)?(?:uploads|storage|assets|css|js|images|fonts|\.well-known)/#i';
const FW_EXPORT_SCRIPTS = ['export', 'report-programs', 'report-programs-export', 'report-projects-export', 'report-projects-pdf'];
const FW_SKIP_DIRS = ['.git', 'node_modules'];

function fw_root(): string
{
    return str_replace('\\', '/', (string)(defined('FW_TEST_ROOT') ? FW_TEST_ROOT : dirname(__DIR__, 2)));
}

function fw_stamp(): string
{
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ims-file-watch-' . md5(__DIR__) . '.stamp';
}

/** Runs a query; throws when it fails, so a broken check is never taken for "no changes". */
function fw_query(mysqli $conn, string $sql, array $params = []): mysqli_result|int
{
    $stmt = $conn->prepare($sql);
    if (!$stmt || !$stmt->execute($params ?: null)) {
        throw new RuntimeException('File watch: ' . ims_db_error($stmt ? $stmt->error : $conn->error));
    }
    $result = $stmt->get_result();
    return $result instanceof mysqli_result ? $result : (int)$stmt->affected_rows;
}

function fw_ensure_schema(mysqli $conn): void
{
    foreach ([
        'CREATE TABLE IF NOT EXISTS file_watch_files (
            path_hash CHAR(64) NOT NULL PRIMARY KEY,
            path VARCHAR(1000) NOT NULL,
            sha256 VARCHAR(64) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        // sha256 is empty for a removed file; status: open, accepted, restored.
        'CREATE TABLE IF NOT EXISTS file_watch_changes (
            change_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            path_hash CHAR(64) NOT NULL,
            path VARCHAR(1000) NOT NULL,
            kind VARCHAR(10) NOT NULL,
            sha256 VARCHAR(64) NOT NULL,
            is_urgent TINYINT(1) NOT NULL DEFAULT 0,
            file_time DATETIME NULL,
            found_at DATETIME NOT NULL,
            notified_at DATETIME NULL,
            emailed_at DATETIME NULL,
            status VARCHAR(10) NOT NULL DEFAULT \'open\',
            reviewed_by INT NULL,
            reviewed_at DATETIME NULL,
            KEY idx_fw_status (status),
            KEY idx_fw_path (path_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS file_watch_state (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            trusted_at DATETIME NOT NULL,
            checked_at DATETIME NOT NULL,
            files INT UNSIGNED NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ] as $sql) {
        fw_query($conn, $sql);
    }
}

function fw_is_urgent(string $path): bool
{
    return (bool)preg_match(FW_NO_SCRIPTS, $path)
        || (preg_match('#^legacy/exports/(.+)$#i', $path, $m) && !in_array($m[1], array_map(static fn(string $n): string => $n . '.php', FW_EXPORT_SCRIPTS), true)
            && $m[1] !== '.htaccess');
}

/** Scripts and server config files on disk: path => [sha256, modified time]. */
function fw_disk_files(): array
{
    $root = fw_root();
    $places = ['' => $root];
    // A web folder kept outside the project, comma separated in .env.
    foreach (array_filter(array_map('trim', explode(',', (string)ims_env('FILE_WATCH_EXTRA_PATHS', '')))) as $extra) {
        $extra = rtrim(str_replace('\\', '/', $extra), '/');
        if (!is_dir($extra)) {
            error_log('File watch: folder not found: ' . $extra);
            continue;
        }
        $places[$extra . '/'] = $extra;
    }

    $files = [];
    foreach ($places as $prefix => $dir) {
        $all = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                static fn(SplFileInfo $f): bool => !($f->isDir() && in_array($f->getFilename(), FW_SKIP_DIRS, true))
            ),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($all as $f) {
            $path = $prefix . ltrim(substr(str_replace('\\', '/', $f->getPathname()), strlen($dir)), '/');
            if (preg_match(FW_SCRIPT, $path) && !$f->isDir()) {
                $files[$path] = [@hash_file('sha256', $f->getPathname()) ?: 'unreadable', (int)@$f->getMTime()];
            }
        }
    }
    return $files;
}

/** The files that come with the system and belong in a no-scripts folder. */
function fw_ships_with_system(string $path): bool
{
    return in_array($path, ['legacy/uploads/.htaccess', 'public/uploads/.htaccess', 'storage/.htaccess'], true);
}

/**
 * Compare the disk with the trusted list, record and announce differences.
 * $mailer(string $email, string $subject, string $html, string $text): bool is for tests.
 * Returns state (busy, first, checked), files, new (changes found by this check), emailed.
 */
function fw_check(mysqli $conn, bool $announce = true, ?callable $mailer = null): array
{
    fw_ensure_schema($conn);
    if ((int)(fw_query($conn, "SELECT GET_LOCK('ims_file_watch', 0) AS l")->fetch_assoc()['l'] ?? 0) !== 1) {
        return ['state' => 'busy', 'files' => 0, 'new' => [], 'emailed' => 0];
    }
    try {
        @touch(fw_stamp());
        @set_time_limit(300);
        $disk = fw_disk_files();
        if ($disk === []) {
            throw new RuntimeException('File watch: no files could be read.');
        }
        $now = date('Y-m-d H:i:s');
        $first = fw_query($conn, 'SELECT 1 FROM file_watch_state WHERE id = 1')->num_rows === 0;

        $conn->begin_transaction();
        try {
            if ($first) {
                fw_query($conn, 'DELETE FROM file_watch_files');
                // Scripts already sitting in an upload or asset folder are reported, not trusted.
                $trusted = array_filter($disk, static fn(string $p): bool => !fw_is_urgent($p) || fw_ships_with_system($p), ARRAY_FILTER_USE_KEY);
                foreach (array_chunk($trusted, 300, true) as $chunk) {
                    $values = [];
                    foreach ($chunk as $path => [$hash]) {
                        array_push($values, hash('sha256', $path), $path, $hash);
                    }
                    fw_query($conn, 'INSERT INTO file_watch_files (path_hash, path, sha256) VALUES ' . implode(',', array_fill(0, count($chunk), '(?,?,?)')), $values);
                }
            }
            $new = fw_record($conn, $disk, $now);
            fw_query($conn, 'INSERT INTO file_watch_state (id, trusted_at, checked_at, files) VALUES (1, ?, ?, ?)
                ON DUPLICATE KEY UPDATE checked_at = VALUES(checked_at), files = VALUES(files)', [$now, $now, count($disk)]);
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }
        foreach ($new as $c) {
            error_log("[file-watch] {$c['kind']}: {$c['path']}");
        }
        return ['state' => $first ? 'first' : 'checked', 'files' => count($disk), 'new' => $new, 'emailed' => $announce ? fw_announce($conn, $mailer) : 0];
    } finally {
        $conn->query("SELECT RELEASE_LOCK('ims_file_watch')");
    }
}

/** Store differences that are not waiting already; close those that were undone. Returns the new ones. */
function fw_record(mysqli $conn, array $disk, string $now): array
{
    $trusted = array_column(fw_query($conn, 'SELECT path, sha256 FROM file_watch_files')->fetch_all(MYSQLI_ASSOC), 'sha256', 'path');
    $diff = [];
    foreach ($disk as $path => [$hash, $time]) {
        if (!isset($trusted[$path])) {
            $diff[$path] = ['new', $hash, $time];
        } elseif ($trusted[$path] !== $hash) {
            $diff[$path] = ['changed', $hash, $time];
        }
    }
    foreach (array_diff_key($trusted, $disk) as $path => $_) {
        $diff[$path] = ['removed', '', 0];
    }

    foreach (fw_open($conn) as $c) {
        $same = isset($diff[$c['path']]) && $diff[$c['path']][1] === $c['sha256'];
        if ($same) {
            unset($diff[$c['path']]);
        } else {
            fw_query($conn, "UPDATE file_watch_changes SET status = 'restored', reviewed_at = ? WHERE change_id = ?", [$now, $c['change_id']]);
        }
    }

    $new = [];
    foreach ($diff as $path => [$kind, $hash, $time]) {
        $urgent = $kind !== 'removed' && fw_is_urgent((string)$path) ? 1 : 0;
        fw_query($conn, 'INSERT INTO file_watch_changes (path_hash, path, kind, sha256, is_urgent, file_time, found_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [hash('sha256', (string)$path), $path, $kind, $hash, $urgent, $time > 0 ? date('Y-m-d H:i:s', $time) : null, $now]);
        $new[] = ['change_id' => $conn->insert_id, 'path' => (string)$path, 'kind' => $kind, 'sha256' => $hash, 'is_urgent' => $urgent];
    }
    return $new;
}

/** Changes waiting for an administrator, urgent first. */
function fw_open(mysqli $conn): array
{
    return fw_query($conn, "SELECT * FROM file_watch_changes WHERE status = 'open' ORDER BY is_urgent DESC, path")->fetch_all(MYSQLI_ASSOC);
}

/** Active users whose role is, or works like, Administrator. */
function fw_admins(mysqli $conn): array
{
    require_once __DIR__ . '/roles.php';
    return array_values(array_filter(
        fw_query($conn, 'SELECT user_id, full_name, email, role FROM users WHERE is_active = 1')->fetch_all(MYSQLI_ASSOC),
        static fn(array $u): bool => ims_effective_role($conn, (string)$u['role']) === 'Administrator'
    ));
}

/** One notification and one email per administrator for everything not announced yet; failed emails are tried at the next check. */
function fw_announce(mysqli $conn, ?callable $mailer): int
{
    $open = fw_open($conn);
    $notify = array_filter($open, static fn(array $c): bool => $c['notified_at'] === null);
    $email = array_values(array_filter($open, static fn(array $c): bool => $c['emailed_at'] === null));
    if (!$notify && !$email) {
        return 0;
    }
    $admins = fw_admins($conn);
    $now = date('Y-m-d H:i:s');
    $count = static fn(array $list): string => count($list) . ' program file' . (count($list) === 1 ? '' : 's') . ' changed on the server';
    $mark = static function (string $column, array $list) use ($conn, $now): void {
        foreach (array_chunk(array_column($list, 'change_id'), 500) as $ids) {
            fw_query($conn, "UPDATE file_watch_changes SET $column = ? WHERE change_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', [$now, ...$ids]);
        }
    };

    if ($notify) {
        $urgent = count(array_filter($notify, static fn(array $c): bool => (bool)$c['is_urgent']));
        $text = $urgent > 0
            ? "$urgent of them in a folder that should never hold programs. Check this now."
            : 'If the system was just updated this is expected. Otherwise check it now.';
        foreach ($admins as $a) {
            notify_user((int)$a['user_id'], $count($notify), $text, 'danger', 0, 'file_watch');
        }
        $mark('notified_at', $notify);
    }

    $sent = 0;
    if ($email) {
        [$subject, $html, $plain] = fw_email($email, $count($email));
        $mailer ??= static function (string $to, string $subject, string $html, string $plain): bool {
            require_once __DIR__ . '/mail-function.php';
            return sendEmail($to, $subject, email_wrapper($html, 'Security alert'), $plain) === true;
        };
        foreach ($admins as $a) {
            try {
                if (filter_var((string)$a['email'], FILTER_VALIDATE_EMAIL) && $mailer((string)$a['email'], $subject, $html, $plain)) {
                    $sent++;
                }
            } catch (Throwable $e) {
                error_log('File watch email: ' . $e->getMessage());
            }
        }
        if ($sent > 0) {
            $mark('emailed_at', $email);
        }
    }
    return $sent;
}

/** [subject, html, plain text] */
function fw_email(array $changes, string $headline): array
{
    $h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $url = rtrim((string)APP_URL, '/') . '/settings?tab=security';
    $urgent = (bool)$changes[0]['is_urgent'];
    $lines = array_map(static fn(array $c): string => ucfirst($c['kind']) . ': ' . $c['path'] . ($c['is_urgent'] ? ' (should not be there)' : ''), array_slice($changes, 0, 30));
    if (count($changes) > 30) {
        $lines[] = 'and ' . (count($changes) - 30) . ' more';
    }
    $what = $urgent
        ? 'At least one is in a folder that should never hold programs, which is a common sign of a break-in.'
        : 'If you or your developer just updated the system, this is expected: open the page and accept the changes.';
    $do = 'If nobody can explain a file, do not open it in a browser. Ask your developer or hosting company to check it, and change the administrator passwords.';
    return [
        ($urgent ? 'Urgent: ' : 'Security alert: ') . $headline,
        '<p><strong>' . $h($headline) . '.</strong></p><p>' . $h($what) . '</p><ul><li>' . implode('</li><li>', array_map($h, $lines)) . '</li></ul><p>'
            . $h($do) . '</p><p><a href="' . $h($url) . '">Review the changes</a></p>',
        "$headline.\n\n$what\n\n" . implode("\n", $lines) . "\n\n$do\n\nReview the changes: $url\n",
    ];
}

/**
 * Trust changes: [change_id => sha256 as the person saw it]. A file that
 * changed again since then stays on the list. Returns the paths accepted.
 */
function fw_accept(mysqli $conn, array $seen, int $userId): array
{
    $done = [];
    $now = date('Y-m-d H:i:s');
    $conn->begin_transaction();
    try {
        foreach (fw_open($conn) as $c) {
            if (!isset($seen[$c['change_id']]) || !hash_equals($c['sha256'], (string)$seen[$c['change_id']])) {
                continue;
            }
            if ($c['kind'] === 'removed') {
                fw_query($conn, 'DELETE FROM file_watch_files WHERE path_hash = ?', [$c['path_hash']]);
            } else {
                fw_query($conn, 'INSERT INTO file_watch_files (path_hash, path, sha256) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE sha256 = VALUES(sha256)',
                    [$c['path_hash'], $c['path'], $c['sha256']]);
            }
            fw_query($conn, "UPDATE file_watch_changes SET status = 'accepted', reviewed_by = ?, reviewed_at = ? WHERE change_id = ?", [$userId ?: null, $now, $c['change_id']]);
            $done[] = $c['path'];
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    if ($done && function_exists('log_action')) {
        log_action($userId ?: null, 'Accept File Changes', 'file_watch_changes', null, count($done) . ' accepted: ' . mb_substr(implode(', ', $done), 0, 400));
    }
    return $done;
}
