<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Default error page
|--------------------------------------------------------------------------
| Shown instead of a blank page or the browser's "HTTP ERROR 500" when a
| page crashes. Loaded first by config.php, so it must not need anything
| else: the database, the settings or the session may be what failed.
| The visitor sees a reference; the details go to the server error log
| under that same reference.
*/

if (!function_exists('ims_render_error_page')) {
    function ims_render_error_page(int $status, string $title, string $message, string $reference = ''): void
    {
        while (ob_get_level() > 0 && @ob_end_clean()) {
            // Drop whatever the page had printed so far.
        }

        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        $wantsJson = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
            || (str_contains($accept, 'application/json') && !str_contains($accept, 'text/html'));

        if (!headers_sent()) {
            http_response_code($status);
            header_remove('Location');
            header_remove('Content-Disposition');
            header_remove('Content-Length');
            header('Cache-Control: no-store');
            header('Content-Type: ' . ($wantsJson ? 'application/json' : 'text/html') . '; charset=UTF-8');
        }

        if ($wantsJson) {
            echo json_encode([
                'success' => false,
                'message' => $message . ($reference !== '' ? ' Reference: ' . $reference : ''),
            ]);
            return;
        }

        $h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $name = 'Information Management System';
        $logo = '';
        $email = '';
        $primary = '#ea580c';
        try {
            if (function_exists('ims_brand')) {
                $brand = ims_brand();
                $name = (string)$brand['name'];
                $logo = (string)$brand['logo'];
                $email = (string)$brand['email'];
                $primary = (string)$brand['primary'];
            }
        } catch (Throwable) {
            // Plain page.
        }

        // Back to the page they came from, but only within this site.
        $back = '';
        $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
        $host = (string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($host !== '' && strcasecmp((string)parse_url($referer, PHP_URL_HOST), $host) === 0) {
            $back = $referer;
        }
        $home = !empty($_SESSION['user_id']) ? '/dashboard' : '/';
        ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">
<title><?= $h($title) ?> - <?= $h($name) ?></title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background:#f6f7f9;color:#1e2530;font:16px/1.6 'DM Sans',system-ui,-apple-system,'Segoe UI',sans-serif}
main{width:100%;max-width:560px;padding:40px 36px;background:#fff;border-radius:16px;border-top:5px solid <?= $h($primary) ?>;box-shadow:0 8px 30px rgba(13,17,23,.08)}
img{max-height:52px;max-width:200px;margin-bottom:24px}
h1{margin:0 0 12px;font-size:26px;line-height:1.25}
p{margin:0 0 14px;color:#374151}
.ref{padding:10px 14px;background:#f3f4f6;border-radius:8px;font-size:14px}
.actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:24px}
a.btn{padding:11px 20px;border-radius:8px;border:1px solid #d1d5db;color:#1e2530;font-weight:600;text-decoration:none}
a.btn.main{background:<?= $h($primary) ?>;border-color:<?= $h($primary) ?>;color:#fff}
a:focus-visible{outline:3px solid #1d4ed8;outline-offset:2px}
</style>
</head>
<body>
<main role="alert">
    <?php if ($logo !== ''): ?><img src="<?= $h($logo) ?>" alt="<?= $h($name) ?>"><?php endif; ?>
    <h1><?= $h($title) ?></h1>
    <p><?= $h($message) ?></p>
    <?php if ($reference !== ''): ?><p class="ref">Reference: <strong><?= $h($reference) ?></strong></p><?php endif; ?>
    <?php if ($email !== ''): ?><p>If it keeps happening, email <a href="mailto:<?= $h($email) ?>"><?= $h($email) ?></a><?= $reference !== '' ? ' and include the reference above' : '' ?>.</p><?php endif; ?>
    <div class="actions">
        <?php if ($back !== ''): ?><a class="btn main" href="<?= $h($back) ?>">Go back and try again</a><?php endif; ?>
        <a class="btn<?= $back === '' ? ' main' : '' ?>" href="<?= $h($home) ?>">Go to the home page</a>
    </div>
</main>
</body>
</html>
<?php
    }

    /** Log a crash under a short reference and show the error page for it. */
    function ims_show_crash(string $details): void
    {
        $reference = strtoupper(bin2hex(random_bytes(4)));
        error_log('[crash ' . $reference . '] ' . ($_SERVER['REQUEST_METHOD'] ?? '') . ' '
            . strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?') . ' ' . $details);
        ims_render_error_page(500, 'Something went wrong',
            'The system could not finish what you asked for. We have recorded the problem. Please go back and try again.', $reference);
    }

    /** Catch uncaught exceptions and fatal errors for the rest of the request. */
    function ims_register_error_page(): void
    {
        static $registered = false;
        if ($registered || PHP_SAPI === 'cli') {
            return;
        }
        $registered = true;

        set_exception_handler(static function (Throwable $e): void {
            ims_show_crash($e->__toString());
        });
        register_shutdown_function(static function (): void {
            $error = error_get_last();
            if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                ims_show_crash($error['message'] . ' in ' . $error['file'] . ':' . $error['line']);
            }
        });
    }
}
