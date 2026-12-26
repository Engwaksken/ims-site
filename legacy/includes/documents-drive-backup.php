<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Documents library -> Google Drive backup (one way)
|--------------------------------------------------------------------------
| Copies the current file of every live document to "IMS Documents" inside the
| documents folder set under Settings > Backup, with the same folders and
| names, so staff can open them while the IMS is down. Until that folder is set
| they go to the restricted folder used for database backups.
|
|   - Only new / changed documents are sent: document_drive_files remembers
|     what was copied (the stored file_path changes with every new version).
|   - A new version updates the same Drive file; Drive keeps the earlier one.
|   - Renames and moves in the IMS are repeated in Drive.
|   - Nothing is ever deleted in Drive, and nothing is read back from it.
|
| Uses the service account saved for database backups. Runs from
| backup-runner.php (cron) and from the button in Settings.
*/

require_once __DIR__ . '/backup-service.php';

const DDB_FOLDER_MIME = 'application/vnd.google-apps.folder';
const DDB_ROOT_NAME = 'IMS Documents';

/** Google answered with an error. $code is the HTTP status (0 = no answer). */
final class DdbDriveError extends RuntimeException
{
    /** Trying the other files would fail the same way (sign-in, access, full, limits, offline). */
    public function affectsAll(): bool
    {
        return in_array($this->getCode(), [0, 401, 403, 429], true) || $this->getCode() >= 500;
    }
}

function ddb_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    try {
        $ready = (bool)$conn->query("
            CREATE TABLE IF NOT EXISTS document_drive_files (
                document_id INT NOT NULL PRIMARY KEY,
                drive_id VARCHAR(128) NULL,
                file_path VARCHAR(500) NULL COMMENT 'stored file last copied',
                drive_name VARCHAR(255) NULL,
                drive_parent VARCHAR(128) NULL,
                backed_up_at DATETIME NULL,
                attempts INT NOT NULL DEFAULT 0,
                last_attempt_at DATETIME NULL,
                last_error VARCHAR(500) NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ") && (bool)$conn->query("
            CREATE TABLE IF NOT EXISTS document_drive_folders (
                folder_id INT NOT NULL PRIMARY KEY COMMENT '0 = the IMS Documents folder',
                drive_id VARCHAR(128) NOT NULL,
                drive_name VARCHAR(255) NOT NULL,
                drive_parent VARCHAR(128) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Throwable $e) {
        error_log('[documents-drive] schema: ' . $e->getMessage());
        $ready = false;
    }

    return $ready;
}

function ddb_enabled(mysqli $conn): bool
{
    return backup_setting($conn, 'backup_documents_enabled', '0') === '1';
}

/** Drive folder for documents: their own folder, else the restricted one used for database backups. */
function ddb_destination(mysqli $conn): string
{
    $folder = trim(backup_setting($conn, 'backup_documents_folder_id'));

    return $folder !== '' ? $folder : backup_private_folder($conn);
}

/**
 * Stops when people given the documents folder could also open the database
 * backups: the same folder, or the restricted one somewhere inside it.
 */
function ddb_require_separate(mysqli $conn, ?string $documents = null, ?string $private = null): void
{
    $documents ??= trim(backup_setting($conn, 'backup_documents_folder_id'));
    $private ??= backup_private_folder($conn);
    if ($documents === '' || $private === '') {
        return;
    }
    $id = $private;
    for ($level = 0; $id !== '' && $level < 30; $level++) {
        if ($id === $documents) {
            throw new RuntimeException($level === 0
                ? 'The documents folder is also the folder for database backups. Use a different folder, so staff cannot open the backups.'
                : 'The folder for database backups is inside the documents folder, so staff could open the backups. Move one of them.');
        }
        try {
            $id = (string)(ddb_request($conn, 'GET', ddb_files_url($id, ['fields' => 'id,parents']))['body']['parents'][0] ?? '');
        } catch (DdbDriveError $e) {
            if ($e->getCode() === 404) {
                return;   // above what the service account can see, so above the documents folder too
            }
            throw $e;
        }
    }
}

/* ---------------------------------------------------------------------
   Google Drive
   --------------------------------------------------------------------- */

function ddb_api(): string
{
    return defined('DDB_API_BASE') ? (string)DDB_API_BASE : 'https://www.googleapis.com';
}

/** Access token, renewed before the hour it lasts is over. */
function ddb_token(mysqli $conn): string
{
    static $token = '', $since = 0;
    if ($token !== '' && time() - $since < 2700) {
        return $token;
    }

    $account = json_decode(backup_setting($conn, 'backup_google_service_account_json'), true);
    if (!is_array($account)) {
        throw new DdbDriveError('The Google service account is not set up. Add it under Google Drive Configuration and save.', 401);
    }
    try {
        $token = backup_google_access_token($account);
    } catch (Throwable $e) {
        throw new DdbDriveError($e->getMessage(), 401);
    }
    $since = time();

    return $token;
}

/**
 * One request, tried again when Google is busy.
 * @return array{status:int,body:array,headers:array<string,string>}
 */
function ddb_request(mysqli $conn, string $method, string $url, ?array $json = null, array $headers = [], ?string $uploadFile = null): array
{
    for ($try = 1; ; $try++) {
        $out = [];
        $curl = curl_init($url);
        $send = array_merge(['Authorization: Bearer ' . ddb_token($conn)], $headers);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$out): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $out[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ];
        $handle = null;
        if ($uploadFile !== null) {
            $handle = fopen($uploadFile, 'rb');
            if (!$handle) {
                throw new RuntimeException('The stored file could not be read.');
            }
            // Streamed from disk, so size does not matter for memory.
            $options[CURLOPT_UPLOAD] = true;
            $options[CURLOPT_INFILE] = $handle;
            $options[CURLOPT_INFILESIZE] = (int)filesize($uploadFile);
            $options[CURLOPT_TIMEOUT] = 1800;
            $options[CURLOPT_LOW_SPEED_LIMIT] = 1024;
            $options[CURLOPT_LOW_SPEED_TIME] = 60;
        } elseif ($json !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $send[] = 'Content-Type: application/json; charset=UTF-8';
        }
        $options[CURLOPT_HTTPHEADER] = $send;
        curl_setopt_array($curl, $options);
        $raw = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $problem = curl_error($curl);
        curl_close($curl);
        if (is_resource($handle)) {
            fclose($handle);
        }

        $body = json_decode((string)$raw, true);
        $body = is_array($body) ? $body : [];
        if ($raw !== false && $status >= 200 && $status < 300) {
            return ['status' => $status, 'body' => $body, 'headers' => $out];
        }

        $reason = (string)($body['error']['errors'][0]['reason'] ?? '');
        $limited = $status === 429 || str_contains($reason, 'ateLimitExceeded');
        // An upload is not repeated here: its address may already hold the file. The next run does it.
        if ($try < 3 && $uploadFile === null && ($limited || $status >= 500)) {
            sleep($try * 2);
            continue;
        }

        $text = trim((string)($body['error']['message'] ?? '')) ?: ($problem !== '' ? $problem : 'HTTP ' . $status);
        $hint = match (true) {
            $reason === 'storageQuotaExceeded' => ' Use a folder in a Shared Drive: service accounts have no storage of their own.',
            $limited => ' Google is limiting requests; the next run continues.',
            $status === 403 => ' Check that the Drive API is on and the service account is a Content manager of the Shared Drive.',
            default => '',
        };
        throw new DdbDriveError('Google Drive: ' . rtrim($text, '. ') . '.' . $hint, $status);
    }
}

function ddb_files_url(string $id = '', array $query = []): string
{
    return ddb_api() . '/drive/v3/files' . ($id !== '' ? '/' . rawurlencode($id) : '') . '?'
        . http_build_query($query + ['supportsAllDrives' => 'true', 'fields' => 'id,name,trashed']);
}

/** Name of the destination folder; throws when the service account cannot add files to it. */
function ddb_test_connection(mysqli $conn, ?string $id = null): string
{
    $id ??= ddb_destination($conn);
    if ($id === '') {
        throw new RuntimeException('Enter the Drive Folder ID under Google Drive Configuration and save first.');
    }
    $found = ddb_request($conn, 'GET', ddb_files_url($id, ['fields' => 'id,name,mimeType,driveId,capabilities(canAddChildren)']))['body'];
    if (($found['mimeType'] ?? '') !== DDB_FOLDER_MIME) {
        throw new RuntimeException('That ID is not a Google Drive folder.');
    }
    if (empty($found['capabilities']['canAddChildren'])) {
        throw new RuntimeException('The service account can see "' . ($found['name'] ?? '') . '" but cannot add files. Make it a Content manager.');
    }
    if (empty($found['driveId'])) {
        throw new RuntimeException('"' . ($found['name'] ?? '') . '" is in someone\'s My Drive. Use a folder in a Shared Drive: service accounts have no storage of their own.');
    }

    return (string)($found['name'] ?? 'the folder');
}

/** Still there and not in the trash? */
function ddb_exists(mysqli $conn, string $id): bool
{
    try {
        return empty(ddb_request($conn, 'GET', ddb_files_url($id))['body']['trashed']);
    } catch (DdbDriveError $e) {
        if ($e->getCode() === 404) {
            return false;
        }
        throw $e;
    }
}

/* ---------------------------------------------------------------------
   What needs copying
   --------------------------------------------------------------------- */

function ddb_drive_name(string $name): string
{
    $name = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub($name, 'UTF-8')));

    return $name !== '' ? mb_substr($name, 0, 250) : 'Untitled';
}

/** The document's name with its real extension. */
function ddb_document_name(array $doc): string
{
    $extension = strtolower(trim((string)($doc['original_extension'] ?? ''), ". \t"));
    if ($extension === '') {
        $extension = strtolower(pathinfo((string)preg_replace('/\.gz$/i', '', (string)$doc['file_path']), PATHINFO_EXTENSION));
    }
    $name = mb_substr(ddb_drive_name((string)$doc['document_name']), 0, 230);

    return $extension === '' || str_ends_with(strtolower($name), '.' . $extension) ? $name : $name . '.' . $extension;
}

/** Live documents with what is known about their copy. */
function ddb_documents(mysqli $conn): array
{
    require_once __DIR__ . '/documents-library.php';
    $res = $conn->query('SELECT d.*, b.drive_id, b.file_path AS copied_path, b.drive_name, b.drive_parent, b.backed_up_at,
            COALESCE(b.attempts, 0) AS attempts, b.last_attempt_at, b.last_error
        FROM documents d LEFT JOIN document_drive_files b ON b.document_id = d.document_id
        WHERE 1 = 1' . doc_live_sql($conn, 'd') . ' ORDER BY attempts, d.document_id');
    if (!$res) {
        throw new RuntimeException('The documents could not be listed: ' . ims_db_error($conn->error));
    }

    return $res->fetch_all(MYSQLI_ASSOC);
}

function ddb_folders(mysqli $conn): array
{
    $res = $conn->query('SELECT folder_id, folder_name, parent_folder_id FROM document_folders');

    return $res ? array_column($res->fetch_all(MYSQLI_ASSOC), null, 'folder_id') : [];
}

/** Figures and problems for Settings. */
function ddb_status(mysqli $conn): array
{
    $out = ['total' => 0, 'copied' => 0, 'waiting' => 0, 'failed' => []];
    if (!ddb_ensure_schema($conn)) {
        return $out;
    }
    foreach (ddb_documents($conn) as $doc) {
        $out['total']++;
        if ($doc['drive_id'] !== null && $doc['copied_path'] === $doc['file_path']) {
            $out['copied']++;
        } else {
            $out['waiting']++;
        }
        if ((string)$doc['last_error'] !== '') {
            $out['failed'][] = ['name' => (string)$doc['document_name'], 'error' => (string)$doc['last_error']];
        }
    }

    return $out;
}

/* ---------------------------------------------------------------------
   Copying
   --------------------------------------------------------------------- */

function ddb_save_folder(mysqli $conn, int $folderId, string $driveId, string $name, string $parent): void
{
    $stmt = $conn->prepare('REPLACE INTO document_drive_folders (folder_id, drive_id, drive_name, drive_parent) VALUES (?, ?, ?, ?)');
    $stmt->bind_param('isss', $folderId, $driveId, $name, $parent);
    if (!$stmt->execute()) {
        throw new RuntimeException('Could not record a Drive folder: ' . ims_db_error($stmt->error));
    }
    $stmt->close();
}

/**
 * Drive folder for an IMS folder (0 = the top one), created, renamed or moved
 * as needed. $verify also asks Google whether it is still there; without it,
 * folders that did not change cost no request.
 */
function ddb_folder(mysqli $conn, int $folderId, array $folders, string $destination, array &$known, bool $verify, array $path = []): string
{
    if (isset($known['verified'][$folderId])) {
        return $known['verified'][$folderId];
    }
    if ($folderId > 0 && (!isset($folders[$folderId]) || isset($path[$folderId]))) {
        return ddb_folder($conn, 0, $folders, $destination, $known, $verify);   // unknown folder or a loop: top level
    }

    if ($folderId === 0) {
        $parent = $destination;
        $name = DDB_ROOT_NAME;
    } else {
        $parent = ddb_folder($conn, (int)$folders[$folderId]['parent_folder_id'], $folders, $destination, $known, $verify, $path + [$folderId => true]);
        $name = ddb_drive_name((string)$folders[$folderId]['folder_name']);
    }

    $saved = $known['saved'][$folderId] ?? null;
    if ($saved && $verify && !ddb_exists($conn, $saved['drive_id'])) {
        $saved = null;   // removed in Drive: make it again
    }
    if (!$saved) {
        $id = (string)(ddb_request($conn, 'POST', ddb_files_url(), ['name' => $name, 'mimeType' => DDB_FOLDER_MIME, 'parents' => [$parent]])['body']['id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('Google Drive did not return the new folder.');
        }
        ddb_save_folder($conn, $folderId, $id, $name, $parent);
        $known['saved'][$folderId] = ['drive_id' => $id, 'drive_name' => $name, 'drive_parent' => $parent];
        $verify = true;
    } else {
        $id = $saved['drive_id'];
        if ($saved['drive_name'] !== $name || $saved['drive_parent'] !== $parent) {
            ddb_relabel($conn, $id, $name, $saved['drive_parent'], $parent);
            ddb_save_folder($conn, $folderId, $id, $name, $parent);
            $known['saved'][$folderId] = ['drive_id' => $id, 'drive_name' => $name, 'drive_parent' => $parent];
        }
    }
    if ($verify) {
        $known['verified'][$folderId] = $id;
    }

    return $id;
}

/** Rename and / or move something in Drive. */
function ddb_relabel(mysqli $conn, string $driveId, string $name, string $oldParent, string $newParent): void
{
    $query = $oldParent !== $newParent ? ['addParents' => $newParent] + ($oldParent !== '' ? ['removeParents' => $oldParent] : []) : [];
    ddb_request($conn, 'PATCH', ddb_files_url($driveId, $query), ['name' => $name]);
}

/** Absolute path of a stored document; refuses anything outside uploads/. */
function ddb_local_file(string $filePath): string
{
    $base = realpath(dirname(__DIR__) . '/uploads');
    $real = realpath(dirname(__DIR__) . '/' . ltrim(str_replace('\\', '/', $filePath), '/'));
    if ($base === false || $real === false || !is_file($real) || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('The stored file is missing on the server.');
    }

    return $real;
}

/** Plain copy of a compressed upload, so the file in Drive opens normally. */
function ddb_unzip(string $file): string
{
    $temp = tempnam(sys_get_temp_dir(), 'ddb');
    $in = gzopen($file, 'rb');
    $out = $temp !== false ? fopen($temp, 'wb') : false;
    $ok = $in && $out;
    while ($ok && !gzeof($in)) {
        $chunk = gzread($in, 1048576);
        $ok = $chunk !== false && fwrite($out, $chunk) === strlen($chunk);
    }
    if ($in) {
        gzclose($in);
    }
    if ($out) {
        fclose($out);
    }
    if (!$ok) {
        if ($temp !== false) {
            @unlink($temp);
        }
        throw new RuntimeException('The stored file could not be unpacked.');
    }

    return $temp;
}

/** Send a file's content: new when $driveId is '', else a new version of that file. Returns the Drive id. */
function ddb_upload(mysqli $conn, string $file, string $mime, string $name, string $parent, string $driveId): string
{
    $url = ddb_api() . '/upload/drive/v3/files' . ($driveId !== '' ? '/' . rawurlencode($driveId) : '') . '?'
        . http_build_query(['uploadType' => 'resumable', 'supportsAllDrives' => 'true', 'keepRevisionForever' => 'true', 'fields' => 'id']);
    $start = ddb_request($conn, $driveId !== '' ? 'PATCH' : 'POST', $url,
        ['name' => $name] + ($driveId === '' ? ['parents' => [$parent]] : []),
        ['X-Upload-Content-Type: ' . $mime, 'X-Upload-Content-Length: ' . filesize($file)]);
    $session = (string)($start['headers']['location'] ?? '');
    if ($session === '') {
        throw new RuntimeException('Google Drive did not accept the upload.');
    }
    $id = (string)(ddb_request($conn, 'PUT', $session, null, ['Content-Type: ' . $mime], $file)['body']['id'] ?? '');
    if ($id === '') {
        throw new RuntimeException('Google Drive did not confirm the upload.');
    }

    return $id;
}

function ddb_is_current(array $doc, string $parent): bool
{
    return (string)($doc['drive_id'] ?? '') !== '' && $doc['copied_path'] === $doc['file_path']
        && $doc['drive_name'] === ddb_document_name($doc) && $doc['drive_parent'] === $parent;
}

/** Bring one document's copy up to date. Returns 'moved' or 'copied'. */
function ddb_copy_document(mysqli $conn, array $doc, string $parent): string
{
    $name = ddb_document_name($doc);
    $driveId = (string)($doc['drive_id'] ?? '');
    $sameFile = $driveId !== '' && $doc['copied_path'] === $doc['file_path'];
    $samePlace = $doc['drive_name'] === $name && $doc['drive_parent'] === $parent;

    $done = 'moved';
    if ($driveId !== '') {
        if (!ddb_exists($conn, $driveId)) {
            $driveId = '';   // removed in Drive: copy it again
            $sameFile = false;
        } elseif (!$samePlace) {
            ddb_relabel($conn, $driveId, $name, (string)$doc['drive_parent'], $parent);
            $done = 'moved';
            // Recorded at once: the content upload below may still fail.
            $stmt = $conn->prepare('UPDATE document_drive_files SET drive_name = ?, drive_parent = ? WHERE document_id = ?');
            $documentId = (int)$doc['document_id'];
            $stmt->bind_param('ssi', $name, $parent, $documentId);
            $stmt->execute();
            $stmt->close();
        }
    }
    if (!$sameFile) {
        $file = ddb_local_file((string)$doc['file_path']);
        $temp = !empty($doc['is_compressed']) || str_ends_with(strtolower((string)$doc['file_path']), '.gz') && strtolower((string)($doc['original_extension'] ?? '')) !== 'gz'
            ? ddb_unzip($file) : null;
        $mime = (string)($doc['original_mime_type'] ?? '');
        if (!preg_match('~^[\w.+-]+/[\w.+-]+$~', $mime)) {
            $mime = 'application/octet-stream';
        }
        try {
            $driveId = ddb_upload($conn, $temp ?? $file, $mime, $name, $parent, $driveId);
        } finally {
            if ($temp !== null) {
                @unlink($temp);
            }
        }
        $done = 'copied';
    }

    $stmt = $conn->prepare('INSERT INTO document_drive_files (document_id, drive_id, file_path, drive_name, drive_parent, backed_up_at, attempts, last_attempt_at, last_error)
        VALUES (?, ?, ?, ?, ?, NOW(), 0, NOW(), NULL)
        ON DUPLICATE KEY UPDATE drive_id = VALUES(drive_id), file_path = VALUES(file_path), drive_name = VALUES(drive_name), drive_parent = VALUES(drive_parent),
            backed_up_at = NOW(), attempts = 0, last_attempt_at = NOW(), last_error = NULL');
    $id = (int)$doc['document_id'];
    $path = (string)$doc['file_path'];
    $stmt->bind_param('issss', $id, $driveId, $path, $name, $parent);
    if (!$stmt->execute()) {
        throw new RuntimeException('Copied, but could not be recorded: ' . ims_db_error($stmt->error));
    }
    $stmt->close();

    return $done;
}

function ddb_save_failure(mysqli $conn, int $documentId, string $error): void
{
    $error = mb_substr($error, 0, 490);
    $stmt = $conn->prepare('INSERT INTO document_drive_files (document_id, attempts, last_attempt_at, last_error) VALUES (?, 1, NOW(), ?)
        ON DUPLICATE KEY UPDATE attempts = attempts + 1, last_attempt_at = NOW(), last_error = VALUES(last_error)');
    if ($stmt) {
        $stmt->bind_param('is', $documentId, $error);
        $stmt->execute();
        $stmt->close();
    }
}

/**
 * Copy what is new or changed, for at most $seconds (the rest waits for the
 * next run). $retryNow ignores the growing pause after failures.
 *
 * @return array{copied:int,moved:int,failed:int,left:int,message:string}
 */
function ddb_run(mysqli $conn, int $seconds, bool $retryNow = false, int $userId = 0): array
{
    if (!ddb_ensure_schema($conn)) {
        throw new RuntimeException('The backup tables could not be created. Run database/migrations/2026_12_12_documents_drive_backup.sql.');
    }
    $destination = ddb_destination($conn);
    if ($destination === '') {
        throw new RuntimeException('Enter the Drive Folder ID under Google Drive Configuration and save first.');
    }
    $lock = $conn->query("SELECT GET_LOCK('ims_documents_drive_backup', 0)");
    if (!$lock || (int)($lock->fetch_row()[0] ?? 0) !== 1) {
        return ['copied' => 0, 'moved' => 0, 'failed' => 0, 'left' => 0, 'message' => 'A documents backup is already running.'];
    }

    $out = ['copied' => 0, 'moved' => 0, 'failed' => 0, 'left' => 0, 'message' => ''];
    $stopped = null;
    try {
        @set_time_limit(0);
        $conn->query('SET SESSION wait_timeout = 7200');   // a long upload must not cost us the connection
        ddb_require_separate($conn);
        // Another destination: everything is copied there from the start (checked
        // first, so a mistyped folder ID does not throw away what is known).
        if (backup_setting($conn, 'backup_documents_destination') !== $destination) {
            ddb_test_connection($conn);
            $conn->query('DELETE FROM document_drive_files');
            $conn->query('DELETE FROM document_drive_folders');
            backup_setting_save($conn, 'backup_documents_destination', $destination, $userId);
        }

        $until = time() + $seconds;
        $folders = ddb_folders($conn);
        $saved = $conn->query('SELECT * FROM document_drive_folders');
        $known = ['verified' => [], 'saved' => $saved ? array_column($saved->fetch_all(MYSQLI_ASSOC), null, 'folder_id') : []];

        // Nothing can work without the top folder, so a problem there ends the run.
        try {
            ddb_folder($conn, 0, $folders, $destination, $known, true);
        } catch (Throwable $e) {
            $stopped = $e;
        }

        foreach (ddb_documents($conn) as $doc) {
            if ($stopped || time() >= $until) {
                $out['left'] += $doc['drive_id'] === null || $doc['copied_path'] !== $doc['file_path'] ? 1 : 0;
                continue;
            }
            // After failures wait 1, 2, ... up to 24 hours before trying that file again.
            if (!$retryNow && (int)$doc['attempts'] > 0 && strtotime((string)$doc['last_attempt_at']) > time() - 3600 * min(24, (int)$doc['attempts'])) {
                continue;
            }
            try {
                $folderId = (int)($doc['folder_id'] ?? 0);
                if (ddb_is_current($doc, ddb_folder($conn, $folderId, $folders, $destination, $known, false))) {
                    continue;
                }
                $out[ddb_copy_document($conn, $doc, ddb_folder($conn, $folderId, $folders, $destination, $known, true))]++;
            } catch (DdbDriveError $e) {
                if ($e->affectsAll()) {
                    $stopped = $e;
                    $out['left']++;
                    continue;
                }
                $out['failed']++;
                ddb_save_failure($conn, (int)$doc['document_id'], $e->getMessage());
            } catch (Throwable $e) {
                $out['failed']++;
                ddb_save_failure($conn, (int)$doc['document_id'], $e->getMessage());
            }
        }

        $parts = [$out['copied'] . ' copied'];
        foreach (['moved' => 'renamed or moved', 'failed' => 'failed', 'left' => 'still to copy'] as $key => $label) {
            if ($out[$key] > 0) {
                $parts[] = $out[$key] . ' ' . $label;
            }
        }
        $out['message'] = implode(', ', $parts) . '.';
        backup_setting_save($conn, 'backup_documents_last_run_at', date('Y-m-d H:i:s'), $userId);
        backup_setting_save($conn, 'backup_documents_last_status', ($stopped ? 'Stopped: ' . mb_substr($stopped->getMessage(), 0, 400) . ' ' : '') . $out['message'], $userId);
        if ($stopped) {
            throw new RuntimeException($stopped->getMessage() . ' (' . $out['message'] . ')');
        }
    } finally {
        $conn->query("SELECT RELEASE_LOCK('ims_documents_drive_backup')");
    }

    return $out;
}
