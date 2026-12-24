<?php
declare(strict_types=1);

/* "Delete selected" for Super Admins on every list page: includes/super-delete.php. Answers with JSON. */

ob_start();
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/pwa.php';   // ims_is_super_admin()
require_once __DIR__ . '/includes/super-delete.php';
check_login();

$answer = static function (int $code, array $body): never {
    ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
if (!ims_is_super_admin()) {
    $answer(403, ['error' => 'Only a Super Admin can delete these records.']);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {   // config.php checks the CSRF token of every POST
    $answer(405, ['error' => 'Use the Delete button on the page.']);
}
$ids = array_slice(explode(',', (string)($_POST['ids'] ?? '')), 0, 100);
try {
    $result = sd_delete($conn, (string)($_POST['type'] ?? ''), $ids, (int)$_SESSION['user_id']);
    $answer(200, ['deleted' => $result['deleted'], 'refused' => (object)$result['refused']]);
} catch (InvalidArgumentException $e) {
    $answer(422, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[super-delete] ' . $e->getMessage());
    $answer(500, ['error' => 'The records could not be deleted.']);
}
