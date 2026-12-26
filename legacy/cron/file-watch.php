<?php
declare(strict_types=1);

/*
| Alerts administrators about new, changed or removed PHP files (includes/file-watch.php). Cron:
|   0,30 * * * * php /path/to/legacy/cron/file-watch.php
| When updating the system:
|   php legacy/cron/file-watch.php            before, so earlier changes are not mixed in
|   php legacy/cron/file-watch.php --accept   after, to trust the files the update changed
| --accept leaves changes found earlier, and scripts in upload or asset folders, for review.
*/

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(404);
    exit('Not Found');
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/file-watch.php';

try {
    $conn = db_connect();
    $accept = in_array('--accept', $argv ?? [], true);
    $r = fw_check($conn, !$accept);
    $accepted = 0;
    if ($accept) {
        $mine = array_filter($r['new'], static fn(array $c): bool => !$c['is_urgent']);
        $accepted = count(fw_accept($conn, array_column($mine, 'sha256', 'change_id'), 0));
        fw_announce($conn, null);
    }
    $open = fw_open($conn);
    printf("[%s] file watch: %s, files=%d new changes=%d accepted=%d waiting for review=%d\n", date('Y-m-d H:i:s'), $r['state'], $r['files'], count($r['new']), $accepted, count($open));
    if ($accept) {
        foreach ($open as $c) {
            echo "  still to review: {$c['kind']} {$c['path']}\n";
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
