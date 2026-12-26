<?php
declare(strict_types=1);

/**
 * Fallback when cron is not scheduled: every few minutes, a small batch after
 * the current page has been sent to the browser (same idea as event-reminders).
 * greetings.php is only loaded then, so no page has to carry it.
 */
function greet_dispatch_lazily(): void
{
    static $queued = false;
    if ($queued || (int)date('G') < 7) {
        return;
    }
    $queued = true;
    $stamp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ims-greetings-' . md5(__DIR__) . '.stamp';
    $last = @filemtime($stamp);
    if (($last !== false && time() - $last < 180) || @touch($stamp) === false) {
        return;
    }
    register_shutdown_function(static function (): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();   // do not hold up the person's next page
        }
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        try {
            require_once __DIR__ . '/greetings.php';
            greet_dispatch(db_connect(), 20);
        } catch (Throwable $e) {
            error_log('greet_dispatch_lazily: ' . $e->getMessage());
        }
    });
}
