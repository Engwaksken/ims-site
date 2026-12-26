<?php
declare(strict_types=1);

/*
| A document for Word, Excel or PowerPoint: /office-file/<token>/<name>
| No sign-in: the token names one document and expires. Signed tokens are for reading
| (includes/office-open.php); tokens that start with "e" are for editing (includes/office-edit.php).
*/

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/documents-process.php';
require_once __DIR__ . '/includes/office-edit.php';

// The web session plays no part here: not read, not saved, no cookie.
session_abort();
$_SESSION = [];
header_remove('Set-Cookie');

while (ob_get_level() > 0) {
    ob_end_clean();
}
// Not "no-store" or "no-cache": Office can fail to open such files over https.
header('Cache-Control: private, max-age=0');
header_remove('Pragma');
header_remove('Expires');
header('X-Robots-Tag: noindex, nofollow');

$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = rawurldecode((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));

$send = static function (?array $doc) use ($method): void {
    $stored = (string)($doc['file_path'] ?? '');
    $file = __DIR__ . '/' . ltrim($stored, '/');
    if (!$doc || $stored === '' || str_contains($stored, '..') || !is_file($file)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('This link has expired. Open the document again from the Documents page.');
    }

    $content = null;
    if (!empty($doc['is_compressed']) || str_ends_with(strtolower($file), '.gz')) {
        // Uploads are at most 25 MB. Office needs the real length.
        $content = tmpfile();
        $gz = gzopen($file, 'rb');
        if (!$content || !$gz || stream_copy_to_stream($gz, $content) === false) {
            http_response_code(500);
            exit;
        }
        gzclose($gz);
        $length = (int)ftell($content);
        rewind($content);
    } else {
        $length = (int)filesize($file);
    }

    header('Content-Type: ' . (trim((string)($doc['original_mime_type'] ?? '')) ?: 'application/octet-stream'));
    header('Content-Disposition: attachment');
    header('Content-Length: ' . $length);
    if ($method === 'GET') {
        $content ? fpassthru($content) : readfile($file);
    }
};

if (str_starts_with($path, '/office-file/e')) {
    ofe_handle($conn, $path, $method, $send);
}

if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD, OPTIONS');
    http_response_code($method === 'OPTIONS' ? 200 : 405);
    exit;
}

$send(ofo_document($conn, $path));
