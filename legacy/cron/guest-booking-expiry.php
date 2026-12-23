<?php
declare(strict_types=1);

/*
 * Cancels guest space bookings not paid in time (includes/guest-bookings.php). Booking pages do
 * this too when someone opens them; this sends the emails on time when nobody does, e.g.
 *   0 * * * * php /path/to/legacy/cron/guest-booking-expiry.php
 */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(404);
    exit('Not Found');
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/guest-bookings.php';

printf("[%s] guest bookings cancelled: %d\n", date('Y-m-d H:i:s'), gb_expire(db_connect()));
