<?php
declare(strict_types=1);

/*
| Square app icon from the uploaded site favicon: app-icon?size=192|512|180[&purpose=maskable].
| The mark is centred on white (maskable: smaller, inside the 80% safe circle Android crops to).
| Made once with GD and kept in storage/cache/app-icons; without an uploaded PNG favicon or GD
| the bundled icons in public/images/app-icons are sent instead.
*/

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/pwa.php';

$size = (int)($_GET['size'] ?? 192);
$size = in_array($size, IMS_PWA_ICON_SIZES, true) ? $size : 192;
$maskable = ($_GET['purpose'] ?? '') === 'maskable';

$sendFile = static function (string $path): never {
    header('Content-Type: image/png');
    header('Content-Length: ' . (string)filesize($path));
    header('Cache-Control: public, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
};

$branding = $GLOBALS['IMS_SITE_BRANDING'] ?? [];
$source = ims_pwa_custom_favicon($branding);
$bundled = dirname(__DIR__) . '/public' . ($maskable
    ? '/images/app-icons/maskable-512.png'
    : ($size === 180 ? '/images/app-icons/apple-touch-icon.png' : '/images/app-icons/icon-' . ($size === 512 ? 512 : 192) . '.png'));

if ($source === null || !extension_loaded('gd')) {
    $sendFile($bundled);
}

$cacheDir = dirname(__DIR__) . '/storage/cache/app-icons';
$cacheFile = $cacheDir . '/' . md5($source . '|' . (int)filemtime($source) . '|' . $size . '|' . ($maskable ? 'm' : 'a')) . '.png';
if (is_file($cacheFile)) {
    $sendFile($cacheFile);
}

$mark = @imagecreatefrompng($source);
if (!$mark) {
    $sendFile($bundled);
}
$w = imagesx($mark);
$h = imagesy($mark);
$fill = $maskable ? 0.60 : ($size === 180 ? 0.78 : 0.80);
$scale = ($size * $fill) / max($w, $h);
$dw = max(1, (int)round($w * $scale));
$dh = max(1, (int)round($h * $scale));

$canvas = imagecreatetruecolor($size, $size);
imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
imagealphablending($canvas, true);
imagecopyresampled($canvas, $mark, intdiv($size - $dw, 2), intdiv($size - $dh, 2), 0, 0, $dw, $dh, $w, $h);
imagedestroy($mark);

if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0775, true);
}
if (is_dir($cacheDir) && @imagepng($canvas, $cacheFile, 9)) {
    imagedestroy($canvas);
    $sendFile($cacheFile);
}
// Cache folder not writable: send it straight from memory.
header('Content-Type: image/png');
header('Cache-Control: public, max-age=86400');
imagepng($canvas, null, 9);
imagedestroy($canvas);
exit;
