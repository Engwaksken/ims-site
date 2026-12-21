<?php
declare(strict_types=1);

/*
| Web app manifest (linked from every page by ims_pwa_head_tags()).
| Name, colour and icons follow Settings > General, so a rebrand changes the installed app
| the next time the browser re-reads the manifest. Public: browsers fetch it without cookies.
*/

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/pwa.php';

$branding = $GLOBALS['IMS_SITE_BRANDING'] ?? [];
$name = trim((string)($branding['name'] ?? (defined('SITE_NAME') ? SITE_NAME : 'IMS'))) ?: 'IMS';
$theme = ims_pwa_theme_color($branding);

$manifest = [
    'id' => '/',
    'name' => $name,
    'short_name' => ims_pwa_short_name($name),
    'description' => $name . ' - sign in to your workspace, approvals and notifications.',
    // login sends a signed-in person straight to the home page for their role.
    'start_url' => '/login?source=pwa',
    'scope' => '/',
    'display' => 'standalone',
    'orientation' => 'any',
    'background_color' => '#ffffff',
    'theme_color' => $theme,
    'icons' => [
        ['src' => ims_pwa_icon_url($branding, 192), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => ims_pwa_icon_url($branding, 512), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => ims_pwa_icon_url($branding, 512, true), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
    // The phone app (Settings > Mobile App), so browsers know the site has one.
    'related_applications' => [[
        'platform' => 'play',
        'id' => ims_mobile_app_settings($conn ?? null)['package'],
        'url' => ims_mobile_app_settings($conn ?? null)['play_url'],
    ]],
    'prefer_related_applications' => false,
    'shortcuts' => [
        ['name' => 'Dashboard', 'url' => '/dashboard', 'icons' => [['src' => ims_pwa_icon_url($branding, 192), 'sizes' => '192x192']]],
        ['name' => 'Notifications', 'url' => '/notifications', 'icons' => [['src' => ims_pwa_icon_url($branding, 192), 'sizes' => '192x192']]],
    ],
];

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=3600');
echo json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
exit;
