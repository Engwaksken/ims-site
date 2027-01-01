<?php
declare(strict_types=1);

/*
| Reads waiting refund receipts with the AI service chosen in Finance Approvals > Settings. Does nothing while that
| is off. The figures are suggestions: the Accountant confirms every receipt. Cron, every 5 minutes:
|   0,5,10,15,20,25,30,35,40,45,50,55 * * * * php /path/to/legacy/cron/receipt-reader.php
*/

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(404);
    exit('Not Found');
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/staff-refunds.php';

$conn = db_connect();
if (!$conn instanceof mysqli || !rfd_ensure_schema($conn)) {
    fwrite(STDERR, "Refund tables unavailable.\n");
    exit(1);
}
echo json_encode(rfd_ai_run($conn, 10)), "\n";
