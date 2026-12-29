<?php
declare(strict_types=1);

/* Opens a file attached to a weekly report, for the same people who may read the report. */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/performance.php';
require_once __DIR__ . '/includes/voucher-attachments.php'; // file types
check_login();

$uid = (int)$_SESSION['user_id'];
$file = pm_ensure_schema($conn) ? hr_row($conn, 'SELECT * FROM pm_evidence WHERE evidence_id = ?', 'i', [(int)($_GET['id'] ?? 0)]) : null;
$week = $file ? pm_week($conn, (int)$file['week_id']) : null;
if (!$week || !pm_can_read_week($conn, $week, $uid)) {
    http_response_code(404);
    exit('File not found.');
}
$base = realpath(pm_evidence_dir((int)$file['week_id']));
$path = $base !== false ? realpath($base . '/' . basename((string)$file['stored_name'])) : false;
if ($path === false || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_file($path)) {
    http_response_code(404);
    exit('File not found.');
}
$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$mime = PVF_TYPES[$ext] ?? 'application/octet-stream';
$name = (string)$file['original_name'];

while (ob_get_level() > 0) {
    ob_end_clean();
}
header_remove('Content-Security-Policy');
header('Content-Type: ' . ($mime === 'text/plain' ? 'text/plain; charset=UTF-8' : $mime));
header('Content-Disposition: ' . (in_array($mime, PVF_INLINE_TYPES, true) ? 'inline' : 'attachment') . '; filename="' . preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) . '"; filename*=UTF-8\'\'' . rawurlencode($name));
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
if ($mime !== 'application/pdf') {
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
}
readfile($path);
