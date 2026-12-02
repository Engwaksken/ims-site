<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Serve an e-signature document
|--------------------------------------------------------------------------
| esign-file?id=<envelope id>&type=original|final|certificate[&download=1]
|
| Access: the sender, recipients whose turn has come (see esg_can_view), or
| esign.view_all. Opens inline (for the pdf.js viewer) unless download=1.
*/

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/esign.php';

/** @return never */
function esgFileFail(int $status, string $message): void
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: private, no-store');
    echo $message;
    exit;
}

$token = (string)($_GET['t'] ?? '');
if ($token === '' && empty($_SESSION['user_id'])) {
    esgFileFail(401, 'Please log in again.');
}
if (!isset($conn) || !($conn instanceof mysqli) || !esg_ensure_schema($conn)) {
    esgFileFail(500, 'E-signatures are unavailable.');
}

$userId = (int)($_SESSION['user_id'] ?? 0);
$type = (string)($_GET['type'] ?? 'original');

if ($token !== '') {
    // External signer's personal link (see esign-sign.php).
    $found = esg_by_token($conn, $token);
    if (!$found || $found['recipient']['status'] === 'Waiting') {
        esgFileFail(404, 'This link is not valid any more.');
    }
    if (!esg_otp_verified($found['recipient'])) {
        esgFileFail(403, 'Confirm the code we emailed you first: open your signing link again.');
    }
    $envelope = $found['envelope'];
    $envelopeId = (int)$envelope['envelope_id'];
} else {
    $envelopeId = (int)($_GET['id'] ?? 0);
    $envelope = $envelopeId > 0 ? esg_find($conn, $envelopeId) : null;

    if (!$envelope || !esg_can_view($envelope, esg_recipients($conn, $envelopeId), $userId)) {
        if ($envelope) {
            error_log(sprintf('[security] esign file denied: user=%d envelope=%d', $userId, $envelopeId));
        }
        esgFileFail(404, 'Document not found.');
    }
}

$stored = match ($type) {
    'final' => (string)($envelope['final_name'] ?? ''),
    'certificate' => (string)($envelope['certificate_name'] ?? ''),
    default => (string)$envelope['stored_name'],
};
if ($stored === '') {
    esgFileFail(404, 'That file is not available.');
}

$base = realpath(esg_dir($envelopeId));
$path = $base !== false ? realpath($base . '/' . basename($stored)) : false;
if ($path === false || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_file($path)) {
    esgFileFail(404, 'File not found.');
}

$label = preg_replace('/\.pdf$/i', '', (string)$envelope['original_name']) ?: 'document';
$filename = match ($type) {
    'final' => $label . ' - signed.pdf',
    'certificate' => $label . ' - signing certificate.pdf',
    default => $label . '.pdf',
};
$asciiName = trim((string)preg_replace('/[^A-Za-z0-9._ -]/', '_', $filename)) ?: 'document.pdf';
$inline = (string)($_GET['download'] ?? '') !== '1';

if (!$inline && function_exists('log_action')) {
    log_action($userId, 'Download File', 'esign_envelopes', $envelopeId, $filename);
}

while (ob_get_level() > 0) {
    ob_end_clean();
}

header_remove('Content-Security-Policy');
header('Content-Type: application/pdf');
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
header('Content-Length: ' . (string)filesize($path));
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Cache-Control: private, no-store');
readfile($path);
exit;
