<?php
declare(strict_types=1);

/** When cron has not checked the program files for an hour, do it after this page has been sent. */
function fw_check_lazily(): void
{
    static $queued = false;
    if ($queued) {
        return;
    }
    $queued = true;
    $stamp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ims-file-watch-' . md5(__DIR__) . '.stamp';   // fw_stamp()
    $last = @filemtime($stamp);
    if (($last !== false && time() - $last < 3600) || @touch($stamp) === false) {
        return;
    }
    register_shutdown_function(static function (): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            @litespeed_finish_request();
        }
        try {
            require_once __DIR__ . '/file-watch.php';
            fw_check(db_connect());
        } catch (Throwable $e) {
            error_log('fw_check_lazily: ' . $e->getMessage());
        }
    });
}
