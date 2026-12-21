<?php
declare(strict_types=1);

/*
| Installable web app (PWA).
|   - app-manifest  (legacy/app-manifest.php)  the web app manifest, built from Settings > General branding
|   - app-icon      (legacy/app-icon.php)      square icons made from the site favicon
|   - /push-sw.js   the one service worker: push alerts + offline page + static asset cache
|   - /js/pwa.js    registers the worker and drives every [data-pwa-install] button
| Pages call ims_pwa_head_tags() inside <head>.
*/

const IMS_PWA_ICON_SIZES = [180, 192, 512];

/** The uploaded favicon file (PNG only: GD cannot read .ico), or null for the bundled one. */
function ims_pwa_custom_favicon(array $branding): ?string
{
    $query = [];
    parse_str((string)(parse_url((string)($branding['favicon'] ?? ''), PHP_URL_QUERY) ?? ''), $query);
    $file = (string)($query['file'] ?? '');
    if (!preg_match('/\A[a-f0-9]{32}\.png\z/i', $file)) {
        return null;
    }
    $path = dirname(__DIR__, 2) . '/public/uploads/site-branding/' . $file;
    return is_file($path) ? $path : null;
}

/** URL of a square app icon: the bundled files unless a custom PNG favicon was uploaded. */
function ims_pwa_icon_url(array $branding, int $size, bool $maskable = false): string
{
    if (ims_pwa_custom_favicon($branding) !== null && extension_loaded('gd')) {
        return '/app-icon?size=' . $size . ($maskable ? '&purpose=maskable' : '');
    }
    if ($maskable) {
        return '/images/app-icons/maskable-512.png';
    }
    return $size === 180 ? '/images/app-icons/apple-touch-icon.png' : '/images/app-icons/icon-' . ($size >= 512 ? 512 : 192) . '.png';
}

function ims_pwa_theme_color(array $branding): string
{
    $color = (string)($branding['theme']['theme_primary_color'] ?? '');
    return preg_match('/\A#[0-9a-f]{6}\z/i', $color) ? $color : '#ea580c';
}

/** <head> tags: manifest, colours, iOS home-screen icon, and the worker/install script. */
function ims_pwa_head_tags(?array $branding = null): string
{
    $branding = $branding ?? ($GLOBALS['IMS_SITE_BRANDING'] ?? []);
    $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $name = (string)($branding['name'] ?? (defined('SITE_NAME') ? SITE_NAME : 'IMS'));
    $js = dirname(__DIR__, 2) . '/public/js/pwa.js';

    return "\n    <!-- Installable app (see includes/pwa.php) -->\n"
        . '    <link rel="manifest" href="/app-manifest">' . "\n"
        . '    <meta name="theme-color" content="' . $h(ims_pwa_theme_color($branding)) . '">' . "\n"
        . '    <meta name="mobile-web-app-capable" content="yes">' . "\n"
        . '    <meta name="apple-mobile-web-app-capable" content="yes">' . "\n"
        . '    <meta name="apple-mobile-web-app-status-bar-style" content="default">' . "\n"
        . '    <meta name="apple-mobile-web-app-title" content="' . $h(ims_pwa_short_name($name)) . '">' . "\n"
        . '    <link rel="apple-touch-icon" href="' . $h(ims_pwa_icon_url($branding, 180)) . '">' . "\n"
        . '    <script src="/js/pwa.js?v=' . (int)@filemtime($js) . '" defer></script>' . "\n";
}

/** Home-screen label: the site name if it fits (about 12 characters), else its first word. */
function ims_pwa_short_name(string $name): string
{
    $name = trim($name) !== '' ? trim($name) : 'IMS';
    if (mb_strlen($name, 'UTF-8') <= 12) {
        return $name;
    }
    $first = (string)preg_split('/\s+/u', $name)[0];
    return mb_substr($first, 0, 12, 'UTF-8');
}
