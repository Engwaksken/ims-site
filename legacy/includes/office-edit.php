<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Edit a document in Word, Excel or PowerPoint and save straight back
|--------------------------------------------------------------------------
| Office saves over the web with WebDAV and has no IMS sign-in, so it gets a
| secret address for one document (office-file.php). Only a hash of the secret
| is stored. Every request checks the account, its password and its edit
| permission again.
|
| While the file is open it is checked out to the person. The first save makes
| a new version; later saves replace that version until the file is closed.
| A save is refused when somebody else changed the file in the meantime.
*/

require_once __DIR__ . '/office-open.php';

/** Office renews its lock well before this. A crash releases the file after it. */
const OFE_LOCK_SECONDS = 600;
/** The address works this long before the file is opened and after it is closed. */
const OFE_IDLE_SECONDS = 600;
/** While open: long enough for a computer that sleeps over a working day. */
const OFE_OPEN_SECONDS = 43200;
const OFE_MAX_BYTES = 25 * 1024 * 1024;
const OFE_TYPES = ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv'];

function ofe_ready(mysqli $conn): bool
{
    static $ready = null;
    return $ready ??= doc_lib_ready($conn) && (bool)$conn->query("
        CREATE TABLE IF NOT EXISTS document_office_edits (
            edit_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            token_hash CHAR(64) NOT NULL,
            document_id INT NOT NULL,
            user_id INT NOT NULL,
            password_mark CHAR(64) NOT NULL,
            file_name VARCHAR(120) NOT NULL,
            base_version INT NOT NULL,
            saved_version INT NULL,
            lock_token VARCHAR(80) NULL,
            lock_until DATETIME NULL,
            made_checkout TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at DATETIME NOT NULL,
            PRIMARY KEY (edit_id),
            UNIQUE KEY uq_office_edit_token (token_hash),
            KEY idx_office_edit_document (document_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

/** 'Word', 'Excel', 'PowerPoint', or '' when the file cannot be edited in Office. */
function ofe_app(mysqli $conn, array $doc): string
{
    $ext = doc_lib_file_kind($doc)['ext'] ?? '';
    return in_array($ext, OFE_TYPES, true) && ofe_ready($conn) ? OFO_APPS[$ext][0] : '';
}

function ofe_password_mark(array $user): string
{
    return hash('sha256', (string)($user['password_hash'] ?? ''));
}

/** Name of another person who has the file checked out, or null. Applies to administrators too. */
function ofe_other_holder(mysqli $conn, array $doc, int $userId): ?string
{
    $holder = (int)($doc['checked_out_by'] ?? 0);
    if ($holder < 1 || $holder === $userId) {
        return null;
    }
    return (string)(doc_lib_rows($conn, 'SELECT full_name FROM users WHERE user_id = ?', 'i', [$holder])[0]['full_name'] ?? 'another user');
}

/** Makes an address for editing: ['scheme', 'app', 'path'] or ['error' => why not]. */
function ofe_link(mysqli $conn, array $doc, int $userId): array
{
    if (($app = ofe_app($conn, $doc)) === '') {
        return ['error' => 'This file cannot be edited in Office. Download it and upload a new version.'];
    }
    ofe_release_stale($conn);
    $id = (int)$doc['document_id'];
    $doc = doc_lib_document_row($conn, $id) ?? $doc;
    if (($holder = ofe_other_holder($conn, $doc, $userId)) !== null) {
        return ['error' => 'This file is checked out to ' . $holder . '.'];
    }
    if (doc_lib_rows($conn, 'SELECT edit_id FROM document_office_edits WHERE document_id = ? AND lock_until > NOW()', 'i', [$id])) {
        return ['error' => 'You already have this file open in ' . $app . '. Close it there first. If ' . $app . ' closed unexpectedly, use Check in, then try again.'];
    }
    $user = doc_lib_rows($conn, 'SELECT password_hash FROM users WHERE user_id = ?', 'i', [$userId])[0] ?? [];

    $ext = doc_lib_file_kind($doc)['ext'];
    $token = bin2hex(random_bytes(20));
    // Short, because Excel accepts at most 216 characters for the whole address.
    $name = substr(ofo_file_title($doc, $ext), 0, 60) . '.' . $ext;
    $made = doc_lib_exec(
        $conn,
        'INSERT INTO document_office_edits (token_hash, document_id, user_id, password_mark, file_name, base_version, expires_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW() + INTERVAL ' . OFE_IDLE_SECONDS . ' SECOND)',
        'siissi',
        [hash('sha256', $token), $id, $userId, ofe_password_mark($user), $name, max(1, (int)($doc['version_number'] ?? 1))]
    );
    if ($made < 1) {
        return ['error' => 'The file could not be prepared for editing. Try again.'];
    }
    return ['scheme' => OFO_APPS[$ext][1], 'app' => $app, 'path' => '/office-file/e' . $token . '/' . rawurlencode($name)];
}

/** Lets go of files whose lock ran out (Office crashed, or the computer is off), and drops old addresses. */
function ofe_release_stale(mysqli $conn): void
{
    if (!ofe_ready($conn)) {
        return;
    }
    foreach (doc_lib_rows($conn, 'SELECT * FROM document_office_edits WHERE made_checkout = 1 AND (lock_until IS NULL OR lock_until <= NOW())') as $edit) {
        ofe_release_checkout($conn, $edit);
    }
    doc_lib_exec($conn, 'DELETE FROM document_office_edits WHERE expires_at < NOW() AND made_checkout = 0');
}

function ofe_release_checkout(mysqli $conn, array $edit): void
{
    if (doc_lib_exec($conn, 'UPDATE document_office_edits SET made_checkout = 0 WHERE edit_id = ? AND made_checkout = 1', 'i', [(int)$edit['edit_id']]) < 1) {
        return;
    }
    if (doc_lib_exec($conn, 'UPDATE documents SET checked_out_by = NULL, checked_out_at = NULL WHERE document_id = ? AND checked_out_by = ?',
        'ii', [(int)$edit['document_id'], (int)$edit['user_id']]) > 0) {
        doc_lib_log($conn, 'document', (int)$edit['document_id'], (int)$edit['user_id'], 'checkin', 'Closed in Office');
    }
}

/** Check in on the page: Office can no longer save to the file. */
function ofe_end_all(mysqli $conn, int $documentId): void
{
    if (ofe_ready($conn)) {
        doc_lib_exec($conn, 'DELETE FROM document_office_edits WHERE document_id = ?', 'i', [$documentId]);
    }
}

/**
 * The editing session behind a request: ['edit' => row, 'doc' => row, 'file' => bool], or null.
 * 'file' is false for the folder part of the address. Acts as the person for permission checks,
 * in memory only: the caller must have closed the web session first.
 */
function ofe_session(mysqli $conn, string $path): ?array
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        throw new LogicException('Close the web session before opening an Office session.');
    }
    if (!preg_match('#^/office-file/e([a-f0-9]{40})(?:/([^/]*))?$#', $path, $m) || !ofe_ready($conn)) {
        return null;
    }
    $edit = doc_lib_rows($conn, 'SELECT * FROM document_office_edits WHERE token_hash = ? AND expires_at > NOW()', 's', [hash('sha256', $m[1])])[0] ?? null;
    $name = $m[2] ?? '';
    // Office also asks for helper files such as "~$Name.docx": they must never reach the document.
    if (!$edit || ($name !== '' && $name !== $edit['file_name'])) {
        return null;
    }
    $user = doc_lib_rows($conn, 'SELECT user_id, role, password_hash FROM users WHERE user_id = ? AND is_active = 1', 'i', [(int)$edit['user_id']])[0] ?? null;
    $doc = doc_lib_document_row($conn, (int)$edit['document_id']);
    if (!$user || !hash_equals((string)$edit['password_mark'], ofe_password_mark($user)) || !$doc || !empty($doc['deleted_at'])) {
        return null;
    }
    require_once __DIR__ . '/roles.php';
    $_SESSION = ['user_id' => (int)$user['user_id']];
    ims_set_session_role($conn, (string)$user['role']);
    foreach (['edit', 'download'] as $right) {
        if (!doc_can($conn, 'document', (int)$doc['document_id'], (int)$user['user_id'], (string)$_SESSION['role'], $right)) {
            return null;
        }
    }
    return ['edit' => $edit, 'doc' => $doc, 'file' => $name !== ''];
}

/** Stops two requests for one document from overlapping. Released when the request ends. */
function ofe_serialize(mysqli $conn, int $documentId): bool
{
    return (int)(doc_lib_rows($conn, 'SELECT GET_LOCK(?, 20) AS got', 's', ['ims_office_' . $documentId])[0]['got'] ?? 0) === 1;
}

/** Can this session write now? 0 = yes, otherwise the HTTP status to answer. */
function ofe_conflict(mysqli $conn, array $edit, array $doc): int
{
    if (ofe_other_holder($conn, $doc, (int)$edit['user_id']) !== null
        || doc_lib_rows($conn, 'SELECT edit_id FROM document_office_edits WHERE document_id = ? AND edit_id <> ? AND lock_until > NOW()',
            'ii', [(int)$edit['document_id'], (int)$edit['edit_id']])) {
        return 423;
    }
    return max(1, (int)($doc['version_number'] ?? 1)) === (int)$edit['base_version'] ? 0 : 412;
}

/** Takes or renews the lock. $renew is the lock token Office sent, '' for a new lock. Returns [status, token]. */
function ofe_lock(mysqli $conn, array $edit, array $doc, string $renew): array
{
    if ($renew !== '') {
        if ($renew !== (string)$edit['lock_token']) {
            return [412, ''];
        }
        if ($status = ofe_conflict($conn, $edit, $doc)) {
            return [$status, ''];
        }
        $token = $renew;
        $base = (int)$edit['base_version'];
    } else {
        // Opening the file: Office reads it again, so the current version is the one it edits.
        $base = max(1, (int)($doc['version_number'] ?? 1));
        if (ofe_conflict($conn, ['base_version' => $base] + $edit, $doc)) {
            return [423, ''];
        }
        $token = 'opaquelocktoken:' . vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
    }

    $holder = (int)($doc['checked_out_by'] ?? 0);
    if ($holder < 1) {
        if (doc_lib_exec($conn, 'UPDATE documents SET checked_out_by = ?, checked_out_at = NOW() WHERE document_id = ? AND checked_out_by IS NULL',
            'ii', [(int)$edit['user_id'], (int)$edit['document_id']]) < 1) {
            return [423, ''];
        }
        doc_lib_log($conn, 'document', (int)$edit['document_id'], (int)$edit['user_id'], 'checkout', 'Editing in ' . ofe_app($conn, $doc));
    }
    $saved = doc_lib_exec(
        $conn,
        'UPDATE document_office_edits SET lock_token = ?, base_version = ?, saved_version = ' . ($renew === '' ? 'NULL' : 'saved_version') . ',
            made_checkout = GREATEST(made_checkout, ?), lock_until = NOW() + INTERVAL ' . OFE_LOCK_SECONDS . ' SECOND,
            expires_at = NOW() + INTERVAL ' . OFE_OPEN_SECONDS . ' SECOND
         WHERE edit_id = ?',
        'siii',
        [$token, $base, $holder < 1 ? 1 : 0, (int)$edit['edit_id']]
    );
    return $saved < 0 ? [500, ''] : [200, $token];
}

/** The file was closed. */
function ofe_unlock(mysqli $conn, array $edit): void
{
    doc_lib_exec($conn, 'UPDATE document_office_edits SET lock_token = NULL, lock_until = NULL, saved_version = NULL,
        expires_at = NOW() + INTERVAL ' . OFE_IDLE_SECONDS . ' SECOND WHERE edit_id = ?', 'i', [(int)$edit['edit_id']]);
    ofe_release_checkout($conn, $edit);
}

/** Saves the received file ($tmp). Returns the HTTP status. */
function ofe_save(mysqli $conn, array $edit, array $doc, string $tmp): int
{
    if ($status = ofe_conflict($conn, $edit, $doc)) {
        return $status;
    }
    $id = (int)$edit['document_id'];
    $userId = (int)$edit['user_id'];
    $ext = doc_lib_file_kind($doc)['ext'];
    $size = (int)filesize($tmp);

    // A cut-off transfer or an error page must not replace a document. Password protected
    // Office files use the older container (second signature).
    if ($size < 1 || (in_array($ext, ['docx', 'xlsx', 'pptx'], true)
        && !in_array((string)file_get_contents($tmp, false, null, 0, 4), ["PK\x03\x04", "\xD0\xCF\x11\xE0"], true))) {
        return 422;
    }

    @chmod($tmp, 0644); // temporary files are private; the backup job must be able to read this one
    $name = trim((string)($doc['original_filename'] ?? '')) ?: (string)$edit['file_name'];
    $version = (int)$edit['base_version'];
    $sameSession = $edit['saved_version'] !== null && (int)$edit['saved_version'] === $version;
    $app = ofe_app($conn, $doc);
    $result = doc_lib_add_version(
        $conn, $id, ['name' => $name, 'tmp_name' => $tmp, 'size' => $size, 'error' => UPLOAD_ERR_OK],
        $userId, 'Replaced by a save from ' . $app, received: true, replaceCurrent: $sameSession
    );
    if (empty($result['success'])) {
        error_log('office save, document ' . $id . ': ' . ($result['error'] ?? 'failed'));
        return 500;
    }
    doc_lib_exec($conn, 'UPDATE document_office_edits SET base_version = ?, saved_version = ? WHERE edit_id = ?',
        'iii', [(int)$result['version'], (int)$result['version'], (int)$edit['edit_id']]);
    if (!$sameSession) {
        doc_lib_log($conn, 'document', $id, $userId, 'version', 'Version ' . (int)$result['version'] . '.0: saved from ' . $app);
    }
    return 204;
}

function ofe_etag(array $doc): string
{
    return '"' . substr(hash('sha256', $doc['document_id'] . '|' . $doc['file_path']), 0, 32) . '"';
}

function ofe_modified(array $doc): int
{
    return strtotime((string)($doc['modified_at'] ?? $doc['upload_date'] ?? '')) ?: time();
}

function ofe_lock_xml(string $token): string
{
    return '<D:activelock><D:locktype><D:write/></D:locktype><D:lockscope><D:exclusive/></D:lockscope><D:depth>0</D:depth>'
        . '<D:timeout>Second-' . OFE_LOCK_SECONDS . '</D:timeout><D:locktoken><D:href>' . $token . '</D:href></D:locktoken></D:activelock>';
}

/** One PROPFIND answer for the file, or for the folder part of the address. */
function ofe_propfind_xml(array $edit, array $doc, string $folder, bool $file): string
{
    $props = $file
        ? '<D:resourcetype/><D:getcontentlength>' . (int)($doc['original_file_size'] ?: $doc['file_size']) . '</D:getcontentlength>'
            . '<D:getetag>' . htmlspecialchars(ofe_etag($doc), ENT_XML1) . '</D:getetag><D:getcontenttype>'
            . htmlspecialchars((string)($doc['original_mime_type'] ?? '') ?: 'application/octet-stream', ENT_XML1) . '</D:getcontenttype>'
            . '<D:supportedlock><D:lockentry><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype></D:lockentry></D:supportedlock>'
            . '<D:lockdiscovery>' . ($edit['lock_until'] !== null && strtotime((string)$edit['lock_until']) > time() ? ofe_lock_xml((string)$edit['lock_token']) : '') . '</D:lockdiscovery>'
        : '<D:resourcetype><D:collection/></D:resourcetype>';
    return '<D:response><D:href>' . $folder . '/' . ($file ? rawurlencode((string)$edit['file_name']) : '') . '</D:href><D:propstat><D:prop>' . $props
        . '<D:creationdate>' . gmdate('Y-m-d\TH:i:s\Z', strtotime((string)($doc['upload_date'] ?? '')) ?: time()) . '</D:creationdate>'
        . '<D:getlastmodified>' . gmdate('D, d M Y H:i:s', ofe_modified($doc)) . ' GMT</D:getlastmodified>'
        . '</D:prop><D:status>HTTP/1.1 200 OK</D:status></D:propstat></D:response>';
}

/** Office stores Windows file dates as properties. They are accepted and not kept. */
function ofe_proppatch_xml(string $href, string $body): string
{
    $names = '';
    $xml = new DOMDocument();
    if ($body !== '' && stripos($body, '<!DOCTYPE') === false && @$xml->loadXML($body, LIBXML_NONET)) {
        foreach ($xml->getElementsByTagNameNS('DAV:', 'prop') as $prop) {
            foreach ($prop->childNodes as $node) {
                if ($node instanceof DOMElement) {
                    $names .= '<P:' . $node->localName . ' xmlns:P="' . htmlspecialchars((string)$node->namespaceURI, ENT_XML1 | ENT_QUOTES) . '"/>';
                }
            }
        }
    }
    return '<D:response><D:href>' . $href . '</D:href><D:propstat><D:prop>' . $names . '</D:prop><D:status>HTTP/1.1 200 OK</D:status></D:propstat></D:response>';
}

/** Answers one Office request for an editing address. $send streams the file for GET and HEAD. */
function ofe_handle(mysqli $conn, string $path, string $method, callable $send): never
{
    $stop = static function (int $status, string $xml = ''): never {
        http_response_code($status);
        if ($xml !== '') {
            header('Content-Type: application/xml; charset="utf-8"');
            $xml = '<?xml version="1.0" encoding="utf-8"?>' . $xml;
        }
        header('Content-Length: ' . strlen($xml));
        exit($xml);
    };

    $session = ofe_session($conn, $path);
    if (!$session) {
        $stop(404);
    }
    header('DAV: 1, 2');
    header('MS-Author-Via: DAV');
    if ($method === 'OPTIONS') {
        header('Allow: OPTIONS, GET, HEAD, PROPFIND, PROPPATCH, LOCK, UNLOCK, PUT');
        $stop(200);
    }
    ['edit' => $edit, 'doc' => $doc, 'file' => $isFile] = $session;
    $folder = implode('/', array_slice(explode('/', $path), 0, 3));

    if ($method === 'PROPFIND') {
        $list = ofe_propfind_xml($edit, $doc, $folder, $isFile);
        if (!$isFile && trim((string)($_SERVER['HTTP_DEPTH'] ?? '1')) !== '0') {
            $list .= ofe_propfind_xml($edit, $doc, $folder, true);
        }
        $stop(207, '<D:multistatus xmlns:D="DAV:">' . $list . '</D:multistatus>');
    }
    if (!$isFile) {
        $stop($method === 'HEAD' || $method === 'GET' ? 200 : 405);
    }
    if ($method === 'GET' || $method === 'HEAD') {
        header('ETag: ' . ofe_etag($doc));
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', ofe_modified($doc)) . ' GMT');
        $send($doc);
        exit;
    }
    if ($method === 'PROPPATCH') {
        $body = (string)file_get_contents('php://input', false, null, 0, 65536);
        $stop(207, '<D:multistatus xmlns:D="DAV:">' . ofe_proppatch_xml($folder . '/' . rawurlencode((string)$edit['file_name']), $body) . '</D:multistatus>');
    }
    if (!in_array($method, ['LOCK', 'UNLOCK', 'PUT'], true)) {
        $stop(405);
    }

    // Receive the whole file before holding up anybody else.
    $tmp = '';
    if ($method === 'PUT') {
        if (isset($_SERVER['HTTP_CONTENT_RANGE']) || !in_array(strtolower((string)($_SERVER['HTTP_CONTENT_ENCODING'] ?? '')), ['', 'identity'], true)) {
            $stop(415);
        }
        $tmp = (string)tempnam(sys_get_temp_dir(), 'ims');
        register_shutdown_function(static fn() => is_file($tmp) && @unlink($tmp));
        $in = fopen('php://input', 'rb');
        $out = $tmp !== '' ? fopen($tmp, 'wb') : false;
        $bytes = $in && $out ? stream_copy_to_stream($in, $out, OFE_MAX_BYTES + 1) : false;
        if ($bytes === false || !fclose($out)) {
            $stop(500);
        }
        if ($bytes > OFE_MAX_BYTES) {
            $stop(413);
        }
        $said = (string)($_SERVER['CONTENT_LENGTH'] ?? '');
        if ($said !== '' && (int)$said !== $bytes) {
            $stop(400);
        }
    }

    if (!ofe_serialize($conn, (int)$edit['document_id'])) {
        $stop(503);
    }
    ofe_release_stale($conn);
    // Read again: another request may have finished while this one waited.
    $session = ofe_session($conn, $path);
    if (!$session) {
        $stop(404);
    }
    ['edit' => $edit, 'doc' => $doc] = $session;
    $sent = preg_match('/opaquelocktoken:[0-9a-f-]+/i', (string)($_SERVER['HTTP_IF'] ?? ''), $m) ? strtolower($m[0]) : '';

    if ($method === 'LOCK') {
        [$status, $token] = ofe_lock($conn, $edit, $doc, $sent);
        if ($status !== 200) {
            $stop($status);
        }
        header('Lock-Token: <' . $token . '>');
        $stop(200, '<D:prop xmlns:D="DAV:"><D:lockdiscovery>' . ofe_lock_xml($token) . '</D:lockdiscovery></D:prop>');
    }
    if ($method === 'UNLOCK') {
        // A late goodbye from an earlier window must not close the current one.
        $lock = strtolower(trim((string)($_SERVER['HTTP_LOCK_TOKEN'] ?? ''), " \t<>"));
        if ($lock === '' || $lock !== (string)$edit['lock_token']) {
            $stop(409);
        }
        ofe_unlock($conn, $edit);
        $stop(204);
    }
    // No token at all is accepted: the secret address already says who is saving.
    if ($sent !== '' && $sent !== (string)$edit['lock_token']) {
        $stop(412);
    }
    $status = ofe_save($conn, $edit, $doc, $tmp);
    if ($status === 204) {
        header('ETag: ' . ofe_etag(doc_lib_document_row($conn, (int)$doc['document_id']) ?? $doc));
    }
    $stop($status);
}
