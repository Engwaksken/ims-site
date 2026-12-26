<?php
declare(strict_types=1);

/*
| Birthday, public holiday and dated messages (includes/greetings.php).
| Everyone gets each message once, so running this more often is safe; later
| runs retry emails that failed. Nothing is sent before 07:00. Cron:
|   0 7,9,11 * * * php /path/to/legacy/cron/greetings.php
| See who would get something today, without sending:
|   php legacy/cron/greetings.php --dry-run
*/

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(404);
    exit('Not Found');
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/greetings.php';

$dryRun = in_array('--dry-run', $argv ?? [], true);
if (!$dryRun && (int)date('G') < GREET_FROM_HOUR) {
    echo '[' . date('Y-m-d H:i:s') . "] greetings: too early, nothing sent\n";
    exit;
}

$r = greet_dispatch(db_connect(), 0, $dryRun);
if ($r['state'] === 'unavailable') {
    fwrite(STDERR, "Greeting tables unavailable.\n");
    exit(1);
}
echo sprintf(
    "[%s] greetings%s: %s, people=%d notifications=%d emails=%d failed=%d over the daily email limit=%d\n",
    date('Y-m-d H:i:s'),
    $dryRun ? ' (dry run, nothing sent)' : '',
    $r['state'],
    $r['people'],
    $r['app'],
    $r['sent'],
    $r['failed'],
    $r['over_limit']
);
