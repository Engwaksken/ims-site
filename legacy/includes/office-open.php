<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Open a document in Word, Excel or PowerPoint on the computer (read only)
|--------------------------------------------------------------------------
| Office fetches the file itself and has no IMS sign-in, so it gets a signed
| address for that one document (office-file.php). Download permission is
| checked when the address is made; the address stops working after a few
| minutes, or at once when the account is deactivated or the file is deleted.
*/

const OFO_MINUTES = 10;

/** Extension => [name people know, Office address scheme]. */
const OFO_APPS = [
    'doc' => ['Word', 'ms-word'], 'docx' => ['Word', 'ms-word'], 'odt' => ['Word', 'ms-word'], 'rtf' => ['Word', 'ms-word'],
    'xls' => ['Excel', 'ms-excel'], 'xlsx' => ['Excel', 'ms-excel'], 'ods' => ['Excel', 'ms-excel'], 'csv' => ['Excel', 'ms-excel'],
    'ppt' => ['PowerPoint', 'ms-powerpoint'], 'pptx' => ['PowerPoint', 'ms-powerpoint'], 'odp' => ['PowerPoint', 'ms-powerpoint'],
];

/** 'Word', 'Excel', 'PowerPoint', or '' when Office cannot open it or links cannot be signed. */
function ofo_app(array $doc): string
{
    return ims_encryption_key() === null ? '' : (OFO_APPS[doc_lib_file_kind($doc)['ext'] ?? ''][0] ?? '');
}

function ofo_signature(int $documentId, int $userId, int $expires): string
{
    $key = ims_encryption_key();
    if ($key === null) {
        throw new RuntimeException('APP_KEY is not set, so Office links cannot be signed.');
    }
    return hash_hmac('sha256', "office-file|$documentId|$userId|$expires", $key);
}

/** The document's name in an Office address, without the ending. Office shows it as the title. */
function ofo_file_title(array $doc, string $ext): string
{
    $name = (string)preg_replace('/\.' . preg_quote($ext, '/') . '$/i', '', trim((string)$doc['document_name']));
    return trim((string)preg_replace('/[^A-Za-z0-9_-]+/', ' ', $name)) ?: 'Document';
}

/** ['scheme' => 'ms-word', 'path' => '/office-file/<token>/Name.docx', 'app' => 'Word'] or null. */
function ofo_link(array $doc, int $userId): ?array
{
    $ext = doc_lib_file_kind($doc)['ext'] ?? '';
    if (ofo_app($doc) === '') {
        return null;
    }
    $expires = time() + OFO_MINUTES * 60;
    $id = (int)$doc['document_id'];
    return [
        'scheme' => OFO_APPS[$ext][1],
        'app' => OFO_APPS[$ext][0],
        'path' => "/office-file/$id.$userId.$expires." . ofo_signature($id, $userId, $expires) . '/' . rawurlencode(substr(ofo_file_title($doc, $ext), 0, 80)) . '.' . $ext,
    ];
}

/** The document a request address may read, or null. */
function ofo_document(mysqli $conn, string $path): ?array
{
    if (!preg_match('#^/office-file/(\d{1,10})\.(\d{1,10})\.(\d{10})\.([a-f0-9]{64})/[^/]+$#', $path, $m) || (int)$m[3] < time() || ims_encryption_key() === null
        || !hash_equals(ofo_signature((int)$m[1], (int)$m[2], (int)$m[3]), $m[4])) {
        return null;
    }
    if (!doc_lib_rows($conn, 'SELECT user_id FROM users WHERE user_id = ? AND is_active = 1', 'i', [(int)$m[2]])) {
        return null;
    }
    $doc = doc_lib_document_row($conn, (int)$m[1]);
    return $doc && empty($doc['deleted_at']) && ofo_app($doc) !== '' ? $doc : null;
}
