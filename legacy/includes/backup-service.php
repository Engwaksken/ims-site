<?php
declare(strict_types=1);

/**
 * IMS Backup Service
 *
 * - Creates compressed MySQL backups (.sql.gz), encrypted (.sql.gz.enc) once a
 *   backup passphrase is saved. How to restore: docs/ops/restore-backup.md
 * - Stores locally
 * - Optionally uploads to Google Drive using a service account
 * - Reads all configuration from system_settings
 */

function backup_setting(
    mysqli $conn,
    string $key,
    string $default = ''
): string {
    $stmt = $conn->prepare("
        SELECT setting_value
        FROM system_settings
        WHERE setting_key = ?
        LIMIT 1
    ");

    if (!$stmt) {
        return $default;
    }

    $stmt->bind_param('s', $key);
    $stmt->execute();

    $row = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    return isset($row['setting_value'])
        ? ims_setting_decode($key, (string)$row['setting_value'])
        : $default;
}

function backup_setting_save(
    mysqli $conn,
    string $key,
    string $value,
    int $userId = 0
): void {
    $value = ims_setting_encode($key, $value); // encrypt secrets at rest
    $stmt = $conn->prepare("
        SELECT setting_id
        FROM system_settings
        WHERE setting_key = ?
        LIMIT 1
    ");

    if (!$stmt) {
        throw new RuntimeException(
            'Could not inspect backup setting.'
        );
    }

    $stmt->bind_param('s', $key);
    $stmt->execute();

    $exists = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    if ($exists) {
        $stmt = $conn->prepare("
            UPDATE system_settings
            SET
                setting_value = ?,
                updated_by = ?
            WHERE setting_key = ?
        ");

        if (!$stmt) {
            throw new RuntimeException(
                'Could not update backup setting.'
            );
        }

        $stmt->bind_param(
            'sis',
            $value,
            $userId,
            $key
        );
    } else {
        $stmt = $conn->prepare("
            INSERT INTO system_settings
            (
                setting_key,
                setting_value,
                updated_by
            )
            VALUES (?, ?, ?)
        ");

        if (!$stmt) {
            throw new RuntimeException(
                'Could not insert backup setting.'
            );
        }

        $stmt->bind_param(
            'ssi',
            $key,
            $value,
            $userId
        );
    }

    if (!$stmt->execute()) {
        $error = ims_db_error($stmt->error);
        $stmt->close();

        throw new RuntimeException(
            'Could not save backup setting: '
            . $error
        );
    }

    $stmt->close();
}

function backup_base64url(string $data): string
{
    return rtrim(
        strtr(
            base64_encode($data),
            '+/',
            '-_'
        ),
        '='
    );
}

function backup_google_access_token(
    array $serviceAccount
): string {
    if (!function_exists('openssl_sign')) {
        throw new RuntimeException(
            'OpenSSL extension is required for Google Drive backup.'
        );
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException(
            'cURL extension is required for Google Drive backup.'
        );
    }

    $clientEmail = trim(
        (string)($serviceAccount['client_email'] ?? '')
    );

    $privateKey = (string)(
        $serviceAccount['private_key']
        ?? ''
    );

    $tokenUri = trim(
        (string)(
            $serviceAccount['token_uri']
            ?? 'https://oauth2.googleapis.com/token'
        )
    );

    if ($clientEmail === '' || $privateKey === '') {
        throw new RuntimeException(
            'Google service account JSON is missing client_email or private_key.'
        );
    }

    $now = time();

    $header = backup_base64url(
        json_encode(
            [
                'alg' => 'RS256',
                'typ' => 'JWT',
            ],
            JSON_UNESCAPED_SLASHES
        )
    );

    $claim = backup_base64url(
        json_encode(
            [
                'iss' => $clientEmail,
                'scope' => 'https://www.googleapis.com/auth/drive.file https://www.googleapis.com/auth/drive',
                'aud' => $tokenUri,
                'iat' => $now,
                'exp' => $now + 3600,
            ],
            JSON_UNESCAPED_SLASHES
        )
    );

    $unsigned = $header . '.' . $claim;

    $signature = '';

    $ok = openssl_sign(
        $unsigned,
        $signature,
        $privateKey,
        OPENSSL_ALGO_SHA256
    );

    if (!$ok) {
        throw new RuntimeException(
            'Could not sign Google service account token.'
        );
    }

    $jwt =
        $unsigned
        . '.'
        . backup_base64url($signature);

    $curl = curl_init($tokenUri);

    curl_setopt_array(
        $curl,
        [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/x-www-form-urlencoded',
            ],
            CURLOPT_POSTFIELDS => http_build_query(
                [
                    'grant_type'
                        => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion'
                        => $jwt,
                ]
            ),
        ]
    );

    $response = curl_exec($curl);
    $httpCode = (int)curl_getinfo(
        $curl,
        CURLINFO_HTTP_CODE
    );

    $curlError = curl_error($curl);

    curl_close($curl);

    if ($response === false || $httpCode < 200 || $httpCode >= 300) {
        throw new RuntimeException(
            'Could not obtain Google access token. '
            . ($curlError !== '' ? $curlError : (string)$response)
        );
    }

    $decoded = json_decode(
        (string)$response,
        true
    );

    $token = trim(
        (string)(
            $decoded['access_token']
            ?? ''
        )
    );

    if ($token === '') {
        throw new RuntimeException(
            'Google token response did not contain an access token.'
        );
    }

    return $token;
}

/** Drive folder or file ID from what an administrator pasted: the ID itself or its link. */
function backup_drive_id(string $value): string
{
    $value = trim($value);
    if (preg_match('~/(?:folders|drives|d)/([\w-]+)~', $value, $m) || preg_match('~[?&]id=([\w-]+)~', $value, $m)) {
        return $m[1];
    }

    return (string)preg_replace('/[^\w-]/', '', $value);
}

/** Restricted Drive location: database backups and IMS Files. Never shared with staff. */
function backup_private_folder(mysqli $conn): string
{
    $folder = trim(backup_setting($conn, 'backup_google_drive_folder_id'));

    return $folder !== '' ? $folder : trim(backup_setting($conn, 'backup_google_shared_drive_id'));
}

/* ---------------------------------------------------------------------
   Encryption, in the format of the openssl command, so a backup can be
   opened on any computer without the IMS:
   openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -md sha256 -in X.enc -out X
   --------------------------------------------------------------------- */

const BACKUP_KDF_ROUNDS = 600000;
const BACKUP_MIN_PASSPHRASE = 14;

/** What is wrong with a new passphrase, or ''. */
function backup_passphrase_problem(string $passphrase, string $again): string
{
    if ($passphrase !== $again) {
        return 'The two passphrases are not the same.';
    }
    if (strlen($passphrase) < BACKUP_MIN_PASSPHRASE || strlen($passphrase) > 200) {
        return 'The backup passphrase must have ' . BACKUP_MIN_PASSPHRASE . ' to 200 characters.';
    }
    // Other characters are typed differently from one computer to the next.
    if (!preg_match('/\A[\x21-\x7E](?:[\x20-\x7E]*[\x21-\x7E])?\z/', $passphrase)) {
        return 'Use only plain letters, numbers, spaces and keyboard symbols in the backup passphrase.';
    }

    return '';
}

/** The saved passphrase, '' when none was set. One that cannot be read stops the backup. */
function backup_passphrase(mysqli $conn): string
{
    $passphrase = backup_setting($conn, 'backup_encryption_passphrase');
    if ($passphrase === '') {
        $res = $conn->query("SELECT 1 FROM system_settings WHERE setting_key = 'backup_encryption_passphrase' AND setting_value <> ''");
        if (!$res || $res->num_rows > 0) {
            throw new RuntimeException('The saved backup passphrase could not be read (was APP_KEY changed?). Enter it again under Settings > Backup.');
        }
    }

    return $passphrase;
}

function backup_encrypt_file(string $source, string $destination, string $passphrase): void
{
    if (!function_exists('openssl_encrypt')) {
        throw new RuntimeException('OpenSSL extension is required to encrypt backups.');
    }
    $salt = random_bytes(8);
    $keys = hash_pbkdf2('sha256', $passphrase, $salt, BACKUP_KDF_ROUNDS, 48, true);
    $key = substr($keys, 0, 32);
    $iv = substr($keys, 32);

    $in = fopen($source, 'rb');
    $out = fopen($destination, 'wb');
    try {
        $ok = $in && $out && fwrite($out, 'Salted__' . $salt) === 16;
        $chunk = $ok ? (string)stream_get_contents($in, 1048576) : '';
        while ($ok) {
            // Only the last piece is padded; each piece continues from the one before.
            $next = stream_get_contents($in, 1048576);
            $ok = $next !== false;
            $last = $next === '' || $next === false;
            $cipher = $ok ? openssl_encrypt($chunk, 'aes-256-cbc', $key, OPENSSL_RAW_DATA | ($last ? 0 : OPENSSL_ZERO_PADDING), $iv) : false;
            $ok = $cipher !== false && fwrite($out, $cipher) === strlen($cipher);
            if ($last || !$ok) {
                break;
            }
            $iv = substr($cipher, -16);
            $chunk = $next;
        }
        $ok = $ok && fflush($out);
    } finally {
        if ($in) {
            fclose($in);
        }
        if ($out) {
            fclose($out);
        }
    }
    if (!$ok) {
        @unlink($destination);
        throw new RuntimeException('Could not encrypt the database backup.');
    }
}

function backup_create_database_dump(
    string $destinationFile
): void {
    $sqlFile =
        preg_replace(
            '/\.gz$/i',
            '',
            $destinationFile
        );

    if ($sqlFile === null || $sqlFile === '') {
        throw new RuntimeException(
            'Invalid backup destination.'
        );
    }

    // The password goes in a private file, not on the command line where other
    // programs on the server can see it; warnings go to their own file, because
    // one inside the SQL would stop a restore.
    $optionsFile = tempnam(sys_get_temp_dir(), 'ims');
    $errorFile = tempnam(sys_get_temp_dir(), 'ims');
    if ($optionsFile === false || $errorFile === false) {
        throw new RuntimeException('Could not create the temporary files for the backup.');
    }
    $returnCode = 1;
    $problem = '';
    try {
        @chmod($optionsFile, 0600);
        $quote = static fn(string $value): string => '"' . addcslashes($value, "\\\"") . '"';
        $options = "[client]\nuser=" . $quote((string)DB_USER) . "\npassword=" . $quote((string)DB_PASS)
            . "\nhost=" . $quote((string)DB_HOST) . "\nport=" . (int)DB_PORT . "\n";
        if (file_put_contents($optionsFile, $options) !== strlen($options)) {
            throw new RuntimeException('Could not write the temporary files for the backup.');
        }
        $command = 'mysqldump --defaults-extra-file=' . escapeshellarg($optionsFile)
            . ' --single-transaction --quick --skip-lock-tables --default-character-set=utf8mb4 '
            . escapeshellarg(DB_NAME)
            . ' > ' . escapeshellarg($sqlFile)
            . ' 2> ' . escapeshellarg($errorFile);
        $output = [];
        exec($command, $output, $returnCode);
        $problem = trim((string)file_get_contents($errorFile));
    } finally {
        @unlink($optionsFile);
        @unlink($errorFile);
    }

    clearstatcache(true, $sqlFile);
    if ($returnCode !== 0 || !is_file($sqlFile) || filesize($sqlFile) < 1) {
        @unlink($sqlFile);
        throw new RuntimeException('mysqldump failed: ' . ($problem !== '' ? mb_substr($problem, 0, 500) : 'no output'));
    }
    @chmod($sqlFile, 0600);

    if (!function_exists('gzopen')) {
        @unlink($sqlFile);

        throw new RuntimeException(
            'PHP zlib extension is required to compress backups.'
        );
    }

    $input = fopen(
        $sqlFile,
        'rb'
    );

    $outputHandle = gzopen(
        $destinationFile,
        'wb6'
    );

    if (!$input || !$outputHandle) {
        if (is_resource($input)) {
            fclose($input);
        }

        if ($outputHandle) {
            gzclose($outputHandle);
        }

        @unlink($sqlFile);
        @unlink($destinationFile);

        throw new RuntimeException(
            'Could not compress database backup.'
        );
    }

    while (!feof($input)) {
        $chunk = fread(
            $input,
            1024 * 1024
        );

        if ($chunk === false) {
            fclose($input);
            gzclose($outputHandle);
            @unlink($sqlFile);
            @unlink($destinationFile);

            throw new RuntimeException(
                'Could not read temporary SQL backup.'
            );
        }

        if ($chunk !== '') {
            if (gzwrite($outputHandle, $chunk) !== strlen($chunk)) {
                fclose($input);
                gzclose($outputHandle);
                @unlink($sqlFile);
                @unlink($destinationFile);

                throw new RuntimeException('Could not write the backup. Is the server disk full?');
            }
        }
    }

    fclose($input);
    gzclose($outputHandle);

    @unlink($sqlFile);

    if (
        !is_file($destinationFile)
        ||
        filesize($destinationFile) < 1
    ) {
        throw new RuntimeException(
            'Compressed backup was not created.'
        );
    }
}

function backup_cleanup_local(
    string $directory,
    int $retentionCount
): void {
    $retentionCount = max(
        1,
        $retentionCount
    );

    $files = array_merge(
        glob(rtrim($directory, '/\\') . '/backup_*.sql.gz') ?: [],
        glob(rtrim($directory, '/\\') . '/backup_*.sql.gz.enc') ?: []
    );

    usort(
        $files,
        static function (
            string $a,
            string $b
        ): int {
            return filemtime($b)
                <=>
                filemtime($a);
        }
    );

    $delete = array_slice(
        $files,
        $retentionCount
    );

    foreach ($delete as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

function backup_run(
    mysqli $conn,
    int $userId = 0,
    string $source = 'manual'
): array {
    $timezone = backup_setting(
        $conn,
        'timezone',
        'Africa/Kampala'
    );

    try {
        date_default_timezone_set(
            $timezone
        );
    } catch (Throwable $e) {
        date_default_timezone_set(
            'Africa/Kampala'
        );
    }

    $exportsDir =
        dirname(__DIR__)
        . '/exports';

    if (
        !is_dir($exportsDir)
        &&
        !mkdir(
            $exportsDir,
            0755,
            true
        )
        &&
        !is_dir($exportsDir)
    ) {
        throw new RuntimeException(
            'Could not create exports directory.'
        );
    }

    $fileName =
        'backup_'
        . date('Y-m-d_H-i-s')
        . '.sql.gz';

    $filePath =
        $exportsDir
        . '/'
        . $fileName;

    $passphrase = backup_passphrase($conn);   // checked first: never fall back to a readable copy

    backup_create_database_dump(
        $filePath
    );

    if ($passphrase !== '') {
        try {
            backup_encrypt_file($filePath, $filePath . '.enc', $passphrase);
        } finally {
            @unlink($filePath);
        }
        $filePath .= '.enc';
        $fileName .= '.enc';
    }

    $storage =
        backup_setting(
            $conn,
            'backup_storage_destination',
            'local'
        );

    $driveResult = null;

    if (
        in_array(
            $storage,
            ['google_drive', 'both'],
            true
        )
    ) {
        require_once __DIR__ . '/documents-drive-backup.php';
        try {
            $folderId = backup_private_folder($conn);
            if ($folderId === '') {
                throw new RuntimeException('Google Drive backup is selected but no Drive Folder ID is set.');
            }
            ddb_require_separate($conn);
            $driveResult = [
                'id' => ddb_upload($conn, $filePath, $passphrase !== '' ? 'application/octet-stream' : 'application/gzip', $fileName, $folderId, ''),
            ];
        } catch (Throwable $e) {
            // Tried again every 15 minutes: keep only the newest attempt here, so
            // copies neither fill the disk nor push out the older local backups.
            $earlier = basename(backup_setting($conn, 'backup_not_uploaded'));
            if (preg_match('/^backup_[\w-]+\.sql\.gz(\.enc)?$/', $earlier) && $earlier !== $fileName) {
                @unlink($exportsDir . '/' . $earlier);
            }
            backup_setting_save($conn, 'backup_not_uploaded', $fileName, $userId);
            throw $e;
        }
        backup_setting_save($conn, 'backup_not_uploaded', '', $userId);
    }

    /*
     * Google Drive-only mode removes local copy after upload.
     */
    if ($storage === 'google_drive') {
        @unlink($filePath);
    }
    backup_cleanup_local(
        $exportsDir,
        max(1, (int)backup_setting($conn, 'backup_retention_count', '14'))
    );

    backup_setting_save(
        $conn,
        'backup_last_run_at',
        date('Y-m-d H:i:s'),
        $userId
    );

    backup_setting_save(
        $conn,
        'backup_last_run_status',
        'Success',
        $userId
    );

    backup_setting_save(
        $conn,
        'backup_last_run_source',
        $source,
        $userId
    );

    backup_setting_save(
        $conn,
        'backup_last_filename',
        $fileName,
        $userId
    );

    if (is_array($driveResult)) {
        backup_setting_save(
            $conn,
            'backup_last_google_file_id',
            (string)($driveResult['id'] ?? ''),
            $userId
        );
    }

    return [
        'success' => true,
        'filename' => $fileName,
        'local_path' => is_file($filePath)
            ? $filePath
            : '',
        'storage' => $storage,
        'google_drive' => $driveResult,
        'encrypted' => $passphrase !== '',
    ];
}

function backup_is_due(
    mysqli $conn
): bool {
    if (
        backup_setting(
            $conn,
            'backup_auto_enabled',
            '0'
        ) !== '1'
    ) {
        return false;
    }

    $timezone = backup_setting(
        $conn,
        'timezone',
        'Africa/Kampala'
    );

    try {
        $tz = new DateTimeZone(
            $timezone
        );
    } catch (Throwable $e) {
        $tz = new DateTimeZone(
            'Africa/Kampala'
        );
    }

    $now = new DateTimeImmutable(
        'now',
        $tz
    );

    $lastRunRaw = backup_setting(
        $conn,
        'backup_last_run_at'
    );

    $lastRun = null;

    if ($lastRunRaw !== '') {
        try {
            $lastRun = new DateTimeImmutable(
                $lastRunRaw,
                $tz
            );
        } catch (Throwable $e) {
            $lastRun = null;
        }
    }

    $frequency =
        backup_setting(
            $conn,
            'backup_frequency',
            'daily'
        );

    $timeValue =
        backup_setting(
            $conn,
            'backup_time',
            '02:00'
        );

    if (
        !preg_match(
            '/^(?:[01]\d|2[0-3]):[0-5]\d$/',
            $timeValue
        )
    ) {
        $timeValue = '02:00';
    }

    [$hour, $minute] = array_map(
        'intval',
        explode(':', $timeValue)
    );

    if ($frequency === 'hourly') {
        if (!$lastRun) {
            return true;
        }

        return (
            $now->getTimestamp()
            -
            $lastRun->getTimestamp()
        ) >= 3600;
    }

    $scheduledToday = $now->setTime(
        $hour,
        $minute,
        0
    );

    if ($frequency === 'daily') {
        if ($now < $scheduledToday) {
            return false;
        }

        return !$lastRun
            ||
            $lastRun < $scheduledToday;
    }

    if ($frequency === 'weekly') {
        $weekday = max(
            1,
            min(
                7,
                (int)backup_setting(
                    $conn,
                    'backup_weekday',
                    '1'
                )
            )
        );

        $todayWeekday =
            (int)$now->format('N');

        $daysBack =
            ($todayWeekday - $weekday + 7) % 7;

        $scheduled =
            $now
                ->modify(
                    '-' . $daysBack . ' days'
                )
                ->setTime(
                    $hour,
                    $minute,
                    0
                );

        if ($now < $scheduled) {
            $scheduled =
                $scheduled->modify(
                    '-7 days'
                );
        }

        return !$lastRun
            ||
            $lastRun < $scheduled;
    }

    if ($frequency === 'monthly') {
        $day = max(
            1,
            min(
                28,
                (int)backup_setting(
                    $conn,
                    'backup_month_day',
                    '1'
                )
            )
        );

        $scheduled =
            $now
                ->setDate(
                    (int)$now->format('Y'),
                    (int)$now->format('m'),
                    $day
                )
                ->setTime(
                    $hour,
                    $minute,
                    0
                );

        if ($now < $scheduled) {
            $scheduled =
                $scheduled
                    ->modify(
                        'first day of previous month'
                    )
                    ->setDate(
                        (int)$scheduled
                            ->modify('first day of previous month')
                            ->format('Y'),
                        (int)$scheduled
                            ->modify('first day of previous month')
                            ->format('m'),
                        $day
                    )
                    ->setTime(
                        $hour,
                        $minute,
                        0
                    );
        }

        return !$lastRun
            ||
            $lastRun < $scheduled;
    }

    return false;
}
