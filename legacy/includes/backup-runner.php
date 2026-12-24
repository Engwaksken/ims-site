<?php
declare(strict_types=1);

/**
 * Automatic backup runner.
 *
 * Recommended cPanel cron:
 * Run this file from cPanel cron every 15 minutes.
 *
 * The runner decides whether a backup is due based on Settings > Backup.
 * New and changed documents and uploaded files go to Google Drive on every run
 * when that is switched on (documents-drive-backup.php, files-drive-backup.php),
 * whatever the database schedule.
 */

/*
 * Access control: this runner was reachable by anyone over the web and
 * writes full database dumps. Allow it only from the CLI (php backup-runner.php)
 * or, for URL-based cron (wget/curl), with ?key=<CRON_SECRET from .env>.
 */
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    require_once __DIR__ . '/security.php';

    $cronSecret = (string) ims_env('CRON_SECRET', '');
    $providedKey = (string) ($_GET['key'] ?? '');

    if ($cronSecret === '' || strlen($cronSecret) < 24 || !hash_equals($cronSecret, $providedKey)) {
        http_response_code(404);
        exit('Not Found');
    }

    header('Content-Type: text/plain; charset=UTF-8');

    if (!defined('STDERR')) {
        define('STDERR', fopen('php://output', 'w'));
    }
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/backup-service.php';
require_once __DIR__ . '/documents-drive-backup.php';
require_once __DIR__ . '/files-drive-backup.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    fwrite(
        STDERR,
        "Database connection not available.\n"
    );

    exit(1);
}

$conn->set_charset('utf8mb4');

$exitCode = 0;

try {
    if (!backup_is_due($conn)) {
        echo "No backup due.\n";
    } else {

        $result = backup_run(
            $conn,
            0,
            'automatic'
        );

        echo
            "Backup completed: "
            . ($result['filename'] ?? 'unknown')
            . "\n";
    }
} catch (Throwable $e) {
    try {
        backup_setting_save(
            $conn,
            'backup_last_run_status',
            'Failed: ' . $e->getMessage(),
            0
        );
    } catch (Throwable $ignored) {
    }

    fwrite(
        STDERR,
        'Backup failed: '
        . $e->getMessage()
        . "\n"
    );

    $exitCode = 1;
}

// Documents library, then uploaded files, to Google Drive. One failing does not
// stop the next. Together they must end before the next run, 15 minutes later.
$driveSeconds = PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg' ? 780 : 60;
$driveStarted = time();
try {
    if (ddb_enabled($conn)) {
        $documents = ddb_run($conn, fdb_enabled($conn) ? intdiv($driveSeconds, 2) : $driveSeconds);
        echo 'Documents to Google Drive: ' . $documents['message'] . "\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Documents backup failed: ' . $e->getMessage() . "\n");
    $exitCode = 1;
}

try {
    if (fdb_enabled($conn)) {
        $files = fdb_run($conn, max(20, $driveSeconds - (time() - $driveStarted)));
        echo 'Uploaded files to Google Drive: ' . $files['message'] . "\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Uploaded files backup failed: ' . $e->getMessage() . "\n");
    $exitCode = 1;
}

exit($exitCode);
