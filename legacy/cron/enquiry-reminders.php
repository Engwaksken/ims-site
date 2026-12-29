<?php
declare(strict_types=1);

/*
| Reminds staff of enquiries nobody has answered yet (includes/enquiry-replies.php).
| Each enquiry is reminded of once and reported late once, in office hours only,
| so running this often is safe. Cron:
|   0,30 * * * * php /path/to/legacy/cron/enquiry-reminders.php
*/

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(404);
    exit('Not Found');
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/enquiries.php';

$r = enr_remind(db_connect(), new DateTimeImmutable());
printf("[%s] enquiries: %s, reminded=%d late=%d people=%d\n", date('Y-m-d H:i:s'), $r['state'], $r['remind'], $r['late'], $r['people']);
