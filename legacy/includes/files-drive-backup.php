<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Every uploaded file -> restricted Google Drive folder (one way)
|--------------------------------------------------------------------------
| Voucher attachments, receipts, applications, signed and HR files and the
| rest of the upload folders go to "IMS Files" next to the database backups,
| under the same paths as on the server: with a database backup this is what
| a restore needs. (documents-drive-backup.php is the readable copy of the
| Documents library for staff; it renames files, so it cannot restore them.)
|
|   - Only new / changed files are sent (size and modified time).
|   - Nothing is ever deleted in Drive, and nothing is read back from it.
|   - Folder access: administrators only. It holds IDs, contracts and CVs.
|
| Runs from backup-runner.php (cron) and from the button in Settings.
*/

require_once __DIR__ . '/documents-drive-backup.php';

const FDB_ROOT_NAME = 'IMS Files';

function fdb_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    try {
        $ready = (bool)$conn->query("
            CREATE TABLE IF NOT EXISTS upload_drive_files (
                path_hash CHAR(40) CHARACTER SET ascii NOT NULL PRIMARY KEY,
                path VARCHAR(700) NOT NULL,
                drive_id VARCHAR(128) NULL,
                file_size BIGINT NULL COMMENT 'when last copied',
                file_mtime BIGINT NULL COMMENT 'when last copied',
                backed_up_at DATETIME NULL,
                attempts INT NOT NULL DEFAULT 0,
                last_attempt_at DATETIME NULL,
                last_error VARCHAR(500) NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ") && (bool)$conn->query("
            CREATE TABLE IF NOT EXISTS upload_drive_folders (
                path_hash CHAR(40) CHARACTER SET ascii NOT NULL PRIMARY KEY,
                path VARCHAR(700) NOT NULL COMMENT 'empty = the IMS Files folder',
                drive_id VARCHAR(128) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Throwable $e) {
        error_log('[files-drive] schema: ' . $e->getMessage());
        $ready = false;
    }

    return $ready;
}

function fdb_enabled(mysqli $conn): bool
{
    return backup_setting($conn, 'backup_files_enabled', '0') === '1';
}

/**
 * Upload folders on this server: name in Drive => real path. The same places
 * download-file.php looks in.
 */
function fdb_roots(mysqli $conn): array
{
    $app = dirname(__DIR__, 2);
    $places = ['legacy/uploads' => $app . '/legacy/uploads', 'public/uploads' => $app . '/public/uploads'];

    // Hosting where public/ was copied into the web root. Cron has no web root, so it is remembered.
    $webRoot = backup_setting($conn, 'backup_files_web_root');
    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && !empty($_SERVER['DOCUMENT_ROOT'])) {
        $now = rtrim(str_replace('\\', '/', (string)$_SERVER['DOCUMENT_ROOT']), '/');
        if ($now !== $webRoot && is_dir($now . '/uploads')) {
            backup_setting_save($conn, 'backup_files_web_root', $now);
            $webRoot = $now;
        }
    }
    if ($webRoot !== '') {
        $places['webroot/uploads'] = $webRoot . '/uploads';
    }

    $roots = [];
    foreach ($places as $name => $path) {
        $real = realpath($path);
        if ($real !== false && is_dir($real) && !in_array($real, $roots, true)) {
            $roots[$name] = $real;
        }
    }

    return $roots;
}

/** Every uploaded file: path in Drive => real path. */
function fdb_files(mysqli $conn): array
{
    $files = [];
    foreach (fdb_roots($conn) as $name => $root) {
        $list = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD   // an unreadable folder must not stop the rest
        );
        foreach ($list as $file) {
            // Dot files (.htaccess) come with the code; links are not followed.
            if ($file->isLink() || !$file->isFile() || str_starts_with($file->getFilename(), '.')) {
                continue;
            }
            $files[$name . str_replace('\\', '/', substr($file->getPathname(), strlen($root)))] = $file->getPathname();
        }
    }
    ksort($files);

    return $files;
}

/** Figures and problems for Settings. */
function fdb_status(mysqli $conn): array
{
    $out = ['copied' => 0, 'failed' => []];
    if (!fdb_ensure_schema($conn)) {
        return $out;
    }
    $res = $conn->query('SELECT COUNT(*) FROM upload_drive_files WHERE drive_id IS NOT NULL');
    $out['copied'] = $res ? (int)$res->fetch_row()[0] : 0;
    $res = $conn->query('SELECT path AS name, last_error AS error FROM upload_drive_files WHERE last_error IS NOT NULL ORDER BY last_attempt_at DESC LIMIT 200');
    $out['failed'] = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];

    return $out;
}

/** Drive folder for a path ('' = the top one), made when missing. Checked with Google once per run. */
function fdb_folder(mysqli $conn, string $path, string $destination, array &$known): string
{
    if (isset($known['verified'][$path])) {
        return $known['verified'][$path];
    }
    $parentPath = str_contains($path, '/') ? substr($path, 0, (int)strrpos($path, '/')) : '';
    $parent = $path === '' ? $destination : fdb_folder($conn, $parentPath, $destination, $known);

    $id = $known['saved'][$path] ?? '';
    if ($id !== '' && !ddb_exists($conn, $id)) {
        // Removed in Drive with everything in it: forget those copies so they are made again.
        $like = ($path === '' ? '' : addcslashes($path, '%_\\') . '/') . '%';
        foreach (['upload_drive_files', 'upload_drive_folders'] as $table) {
            $stmt = $conn->prepare("DELETE FROM $table WHERE path LIKE ? OR path = ?");
            $stmt->bind_param('ss', $like, $path);
            $stmt->execute();
            $stmt->close();
        }
        foreach (array_keys($known['saved']) as $savedPath) {
            if ($path === '' || $savedPath === $path || str_starts_with((string)$savedPath, $path . '/')) {
                unset($known['saved'][$savedPath]);
            }
        }
        $known['lost'] = true;
        $id = '';
    }
    if ($id === '') {
        $name = $path === '' ? FDB_ROOT_NAME : ddb_drive_name(basename($path));
        $id = (string)(ddb_request($conn, 'POST', ddb_files_url(), ['name' => $name, 'mimeType' => DDB_FOLDER_MIME, 'parents' => [$parent]])['body']['id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('Google Drive did not return the new folder.');
        }
        $stmt = $conn->prepare('REPLACE INTO upload_drive_folders (path_hash, path, drive_id) VALUES (?, ?, ?)');
        $hash = sha1($path);
        $label = mb_substr(mb_scrub($path, 'UTF-8'), 0, 700);
        $stmt->bind_param('sss', $hash, $label, $id);
        if (!$stmt->execute()) {
            throw new RuntimeException('Could not record a Drive folder: ' . ims_db_error($stmt->error));
        }
        $stmt->close();
        $known['saved'][$path] = $id;
    }

    return $known['verified'][$path] = $id;
}

function fdb_save(mysqli $conn, string $path, ?string $driveId, int $size, int $mtime, ?string $error): void
{
    $hash = sha1($path);
    $label = mb_substr(mb_scrub($path, 'UTF-8'), 0, 700);
    if ($error === null) {
        $stmt = $conn->prepare('INSERT INTO upload_drive_files (path_hash, path, drive_id, file_size, file_mtime, backed_up_at, last_attempt_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())
            ON DUPLICATE KEY UPDATE drive_id = VALUES(drive_id), file_size = VALUES(file_size), file_mtime = VALUES(file_mtime),
                backed_up_at = NOW(), attempts = 0, last_attempt_at = NOW(), last_error = NULL');
        $stmt->bind_param('sssii', $hash, $label, $driveId, $size, $mtime);
    } else {
        $error = mb_substr($error, 0, 490);
        $stmt = $conn->prepare('INSERT INTO upload_drive_files (path_hash, path, attempts, last_attempt_at, last_error) VALUES (?, ?, 1, NOW(), ?)
            ON DUPLICATE KEY UPDATE attempts = attempts + 1, last_attempt_at = NOW(), last_error = VALUES(last_error)');
        $stmt->bind_param('sss', $hash, $label, $error);
    }
    if (!$stmt->execute() && $error === null) {
        throw new RuntimeException('Copied, but could not be recorded: ' . ims_db_error($stmt->error));
    }
    $stmt->close();
}

/**
 * Copy what is new or changed, for at most $seconds (the rest waits for the
 * next run). $retryNow ignores the growing pause after failures.
 *
 * @return array{copied:int,failed:int,left:int,message:string}
 */
function fdb_run(mysqli $conn, int $seconds, bool $retryNow = false, int $userId = 0): array
{
    if (!fdb_ensure_schema($conn)) {
        throw new RuntimeException('The backup tables could not be created. Run database/migrations/2026_12_24_backup_files_drive.sql.');
    }
    $destination = backup_private_folder($conn);
    if ($destination === '') {
        throw new RuntimeException('Enter the Drive Folder ID under Google Drive Configuration and save first.');
    }
    $lock = $conn->query("SELECT GET_LOCK('ims_files_drive_backup', 0)");
    if (!$lock || (int)($lock->fetch_row()[0] ?? 0) !== 1) {
        return ['copied' => 0, 'failed' => 0, 'left' => 0, 'message' => 'A files backup is already running.'];
    }

    $out = ['copied' => 0, 'failed' => 0, 'left' => 0, 'message' => ''];
    $stopped = null;
    try {
        @set_time_limit(0);
        $conn->query('SET SESSION wait_timeout = 7200');   // a long upload must not cost us the connection
        $until = time() + $seconds;
        ddb_require_separate($conn);
        // Another destination: everything is copied there from the start.
        if (backup_setting($conn, 'backup_files_destination') !== $destination) {
            ddb_test_connection($conn, $destination);
            $conn->query('DELETE FROM upload_drive_files');
            $conn->query('DELETE FROM upload_drive_folders');
            backup_setting_save($conn, 'backup_files_destination', $destination, $userId);
        }

        $res = $conn->query('SELECT path, drive_id FROM upload_drive_folders');
        $known = ['verified' => [], 'lost' => false, 'saved' => $res ? array_column($res->fetch_all(MYSQLI_ASSOC), 'drive_id', 'path') : []];
        try {
            fdb_folder($conn, '', $destination, $known);   // nothing can work without the top folder
        } catch (Throwable $e) {
            $stopped = $e;
        }

        $records = static function () use ($conn): array {
            $res = $conn->query('SELECT path_hash, drive_id, file_size, file_mtime, attempts, UNIX_TIMESTAMP(last_attempt_at) AS tried FROM upload_drive_files');
            return $res ? array_column($res->fetch_all(MYSQLI_ASSOC), null, 'path_hash') : [];
        };
        $known['lost'] = false;
        $copies = $records();

        foreach (fdb_files($conn) as $path => $file) {
            $path = (string)$path;
            clearstatcache(true, $file);
            $size = @filesize($file);
            $mtime = @filemtime($file);
            if ($size === false || $mtime === false) {
                continue;   // deleted in the IMS since the list was made
            }
            $copy = $copies[sha1($path)] ?? null;
            if ($copy && $copy['drive_id'] !== null && (int)$copy['file_size'] === $size && (int)$copy['file_mtime'] === $mtime) {
                continue;
            }
            if ($stopped || time() >= $until) {
                $out['left']++;
                continue;
            }
            // After failures wait 1, 2, ... up to 24 hours before trying that file again.
            if (!$retryNow && $copy && (int)$copy['attempts'] > 0 && (int)$copy['tried'] > time() - 3600 * min(24, (int)$copy['attempts'])) {
                $out['left']++;
                continue;
            }
            try {
                $parent = fdb_folder($conn, substr($path, 0, (int)strrpos($path, '/')), $destination, $known);
                if ($known['lost']) {   // copies were forgotten: this one may be among them
                    $copies = $records();
                    $copy = $copies[sha1($path)] ?? null;
                    $known['lost'] = false;
                }
                $driveId = (string)($copy['drive_id'] ?? '');
                if ($driveId !== '' && !ddb_exists($conn, $driveId)) {
                    $driveId = '';   // removed in Drive: copy it again
                }
                $mime = function_exists('mime_content_type') ? (string)@mime_content_type($file) : '';
                if (!preg_match('~^[\w.+-]+/[\w.+-]+$~', $mime)) {
                    $mime = 'application/octet-stream';
                }
                $driveId = ddb_upload($conn, $file, $mime, ddb_drive_name(basename($path)), $parent, $driveId);
                fdb_save($conn, $path, $driveId, $size, $mtime, null);
                $out['copied']++;
            } catch (Throwable $e) {
                if ($e instanceof DdbDriveError && $e->affectsAll()) {
                    $stopped = $e;
                    $out['left']++;
                    continue;
                }
                $out['failed']++;
                fdb_save($conn, $path, null, 0, 0, $e->getMessage());
            }
        }

        $parts = [$out['copied'] . ' copied'];
        foreach (['failed' => 'failed', 'left' => 'still to copy'] as $key => $label) {
            if ($out[$key] > 0) {
                $parts[] = $out[$key] . ' ' . $label;
            }
        }
        $out['message'] = implode(', ', $parts) . '.';
        backup_setting_save($conn, 'backup_files_last_run_at', date('Y-m-d H:i:s'), $userId);
        backup_setting_save($conn, 'backup_files_last_status', ($stopped ? 'Stopped: ' . mb_substr($stopped->getMessage(), 0, 400) . ' ' : '') . $out['message'], $userId);
        if ($stopped) {
            throw new RuntimeException($stopped->getMessage() . ' (' . $out['message'] . ')');
        }
    } finally {
        $conn->query("SELECT RELEASE_LOCK('ims_files_drive_backup')");
    }

    return $out;
}
