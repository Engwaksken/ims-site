<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Branded QR code image (public, used in emails)
|--------------------------------------------------------------------------
| event-qr?d=<base64url text>&s=<signature>
|
| Emails cannot run the page script that brands the QR code on the events
| page, so this draws the image on the server: the QR code (error
| correction H, 4-module quiet zone) from api.qrserver.com, with the site
| favicon on a white tile in the centre. Only text signed by
| ev_qr_image_url() is drawn, so this is not an open QR or proxy service.
| Images are cached; if anything fails, the plain QR code is served instead.
*/

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/event-links.php';

$data = ev_qr_decode((string)($_GET['d'] ?? ''), (string)($_GET['s'] ?? ''));
if ($data === null) {
    http_response_code(404);
    exit;
}

$plainUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=600x600&ecc=H&qzone=4&margin=0&format=png&data='
    . rawurlencode($data);

$png = ev_qr_branded_png($data, $plainUrl);
if ($png === null) {
    // Fall back to the unbranded code rather than a broken image.
    header('Location: ' . $plainUrl, true, 302);
    exit;
}

header('Content-Type: image/png');
header('Content-Length: ' . (string)strlen($png));
header('Cache-Control: public, max-age=2592000');
header('X-Content-Type-Options: nosniff');
echo $png;
exit;
