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

/*
| Phone app settings (Settings > Mobile App, Super Admin only). Served to the app by /app-config.
|   app_api_url          server the app talks to (https://host, no path); the app moves to it after
|                        checking that it answers /app-config
|   app_android_package  the Android package name (applicationId) of the published app
|   app_play_store_url   the app's Google Play page; blank = built from the package name
*/

const IMS_APP_DEFAULT_PACKAGE = 'com.hivecolab.ims_mobile';

/** True for a Super Admin: the built-in Administrator role or a role added on top of it. */
function ims_is_super_admin(): bool
{
    return (string)($_SESSION['role'] ?? '') === 'Administrator';
}

/** Valid API URL ("https://host[:port]", trailing slash removed), or null. */
function ims_app_clean_api_url(string $url): ?string
{
    $url = rtrim(trim($url), '/');
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        || (($parts['path'] ?? '') !== '')
        || !preg_match('/\A[a-z0-9.-]+\z/i', (string)$parts['host'])) {
        return null;
    }
    return 'https://' . strtolower((string)$parts['host']) . (isset($parts['port']) ? ':' . (int)$parts['port'] : '');
}

/** Valid Android package name such as com.example.app, or null. */
function ims_app_clean_package(string $package): ?string
{
    $package = trim($package);
    return strlen($package) <= 150 && preg_match('/\A[a-zA-Z][a-zA-Z0-9_]*(\.[a-zA-Z][a-zA-Z0-9_]*)+\z/', $package)
        ? $package : null;
}

/** Valid Google Play link (https://play.google.com/store/apps/...), or null. */
function ims_app_clean_play_url(string $url): ?string
{
    $url = trim($url);
    $parts = parse_url($url);
    if (strlen($url) > 500 || !is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || strtolower((string)($parts['host'] ?? '')) !== 'play.google.com' || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['port']) || !str_starts_with((string)($parts['path'] ?? ''), '/store/apps/')
        || preg_match('~[\s"<>\\\\]~', $url)) {
        return null;
    }
    return 'https://play.google.com' . $parts['path'] . (isset($parts['query']) ? '?' . $parts['query'] : '');
}

/** ['api_url' => ..., 'package' => ..., 'play_url' => ...] with defaults for unset values. */
function ims_mobile_app_settings(?mysqli $conn = null): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $conn = $conn ?? (($GLOBALS['conn'] ?? null) instanceof mysqli ? $GLOBALS['conn'] : null);
    $stored = [];
    if ($conn instanceof mysqli) {
        try {
            $res = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('app_api_url','app_android_package','app_play_store_url')");
            while ($res && ($row = $res->fetch_assoc())) {
                $stored[(string)$row['setting_key']] = trim((string)$row['setting_value']);
            }
        } catch (Throwable $e) {
            $stored = [];
        }
    }
    $fallbackUrl = ims_app_clean_api_url(defined('APP_URL') ? (string)APP_URL : '') ?? '';
    $api = ims_app_clean_api_url($stored['app_api_url'] ?? '') ?? $fallbackUrl;
    $package = ims_app_clean_package($stored['app_android_package'] ?? '') ?? IMS_APP_DEFAULT_PACKAGE;
    $play = ims_app_clean_play_url($stored['app_play_store_url'] ?? '');
    return $cache = [
        'api_url' => $api,
        'package' => $package,
        'play_url' => $play ?? 'https://play.google.com/store/apps/details?id=' . rawurlencode($package),
        // Set by a Super Admin: the app is published, so pages may show a "Get the app" link.
        'play_url_set' => $play !== null,
        'api_url_set' => isset($stored['app_api_url']) && $stored['app_api_url'] !== '',
        'package_set' => isset($stored['app_android_package']) && $stored['app_android_package'] !== '',
    ];
}
