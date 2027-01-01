<?php
declare(strict_types=1);

/*
| Opens one private finance file: finance-file?id=ID (&download=1 to save).
|   receipt, proof   the requester, Finance and the ED (rfd_can_view)
|   discussion       only people in that internal discussion (fap_can_discuss)
| Anyone else gets the same "not found" as for a file that does not exist.
*/

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/staff-refunds.php';
require_login('login');

$uid = (int)($_SESSION['user_id'] ?? 0);
$file = rfd_ensure_schema($conn) ? hr_row($conn, 'SELECT * FROM fin_files WHERE file_id = ?', 'i', [(int)($_GET['id'] ?? 0)]) : null;
$allowed = false;
if ($file) {
    if ($file['kind'] === 'discussion') {
        $c = hr_row($conn, 'SELECT subject_type, subject_id FROM fin_comments WHERE comment_id = ?', 'i', [(int)$file['owner_id']]);
        $allowed = $c && fap_can_discuss($conn, (string)$c['subject_type'], (int)$c['subject_id'], $uid);
    } else {
        $r = rfd_find($conn, (int)$file['owner_id']);
        $allowed = $r && rfd_can_view($conn, $r, $uid);
    }
}
$path = $allowed ? fap_path($file) : null;
while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
if ($path === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('File not found.');
}
header('Content-Type: ' . $file['mime']);
header('Content-Length: ' . filesize($path));
header('X-Frame-Options: SAMEORIGIN');
header_remove('Content-Security-Policy'); // the browser's PDF viewer does not open under the site's own policy
if ($file['mime'] !== 'application/pdf') {
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; frame-ancestors 'self'");
}
header('Content-Disposition: ' . (empty($_GET['download']) ? 'inline' : 'attachment') . '; filename="file.' . pathinfo($path, PATHINFO_EXTENSION) . "\"; filename*=UTF-8''" . rawurlencode((string)$file['original_name']));
readfile($path);
exit;
