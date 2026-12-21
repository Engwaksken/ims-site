<?php
declare(strict_types=1);

/*
| Settings for the phone app (mobile/lib/config.dart), set on Settings > Mobile App.
| Public: the app reads it at start-up, before anyone signs in. Holds nothing secret.
*/

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/pwa.php';

$app = ims_mobile_app_settings($conn ?? null);
$branding = $GLOBALS['IMS_SITE_BRANDING'] ?? [];

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=300');
header('Access-Control-Allow-Origin: *');
echo json_encode([
    'api_base_url' => $app['api_url'],
    'android_package' => $app['package'],
    'play_store_url' => $app['play_url'],
    'app_name' => (string)($branding['name'] ?? (defined('SITE_NAME') ? SITE_NAME : 'IMS')),
    'theme_color' => ims_pwa_theme_color($branding),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
exit;
