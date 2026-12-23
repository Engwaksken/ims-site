<?php
declare(strict_types=1);

/*
| Checks shared by every page that books a space (members, staff, guests).
|   sbg_lock()        one booking at a time per space and date, so two people cannot both pass
|                     the "is it free" check. Released when the request ends.
|   sbg_type_error()  half day covers up to 4 hours and full day up to 8, as they are priced.
*/

const SBG_TYPE_HOURS = ['half_day' => 4, 'full_day' => 8];

if (!function_exists('sbg_lock')) {
    function sbg_lock(mysqli $conn, string $spaceName, string $date): bool
    {
        // Free the times held by unpaid guest bookings first (includes/guest-bookings.php).
        require_once __DIR__ . '/guest-bookings.php';
        gb_expire($conn);

        $key = 'ims_space_' . md5(mb_strtolower(trim($spaceName)) . '|' . date('Y-m-d', (int)strtotime($date)));
        $result = $conn->query("SELECT GET_LOCK('" . $key . "', 10) AS ok");
        return $result && (int)($result->fetch_assoc()['ok'] ?? 0) === 1;
    }

    function sbg_type_error(string $type, float $hours): ?string
    {
        if (!isset(SBG_TYPE_HOURS[$type]) || $hours <= SBG_TYPE_HOURS[$type]) {
            return null;
        }
        return ($type === 'half_day' ? 'A half day is up to 4 hours.' : 'A full day is up to 8 hours.')
            . ' Please change the times or the booking type.';
    }
}
