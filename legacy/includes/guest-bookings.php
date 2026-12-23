<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Guest space bookings (people without an IMS account)
|--------------------------------------------------------------------------
|   /services           public: spaces, prices, free times, booking form
|   /my-guest-bookings  guests: sign in with an emailed code, bookings, receipt upload, cancel
|   /guest-bookings     staff: receipts, mark as paid, settings
|
| A guest is NOT a users row and never gets $_SESSION['user_id'], so no IMS page is open to
| them; their session holds only guest_id. The booking itself is a normal space_bookings row
| (member_id NULL) with a guest_bookings row beside it, so members, staff and guests all check
| the same calendar. Staff approve on /manage-bookings; gb_after_status() then sets the time
| to pay by and emails the guest. gb_expire() cancels bookings not paid in time.
| Tables: database/migrations/2026_12_23_guest_bookings.sql (also created from /guest-bookings).
*/

const GB_DEFAULTS = [
    'enabled' => '0', 'spaces' => '', 'pay_hours' => '24', 'open_from' => '08:00', 'open_to' => '18:00',
    'max_open' => '3', 'days_ahead' => '90', 'payment_details' => '', 'refund_policy' => '',
];
const GB_TYPES = ['hourly' => 'By the hour', 'half_day' => 'Half day (4 hours)', 'full_day' => 'Full day (8 hours)'];
const GB_RATE = ['hourly' => 'hourly_rate', 'half_day' => 'half_day_rate', 'full_day' => 'full_day_rate'];
const GB_METHODS = ['Mobile Money', 'Bank Transfer'];
const GB_CANCEL_HOURS = 24;
const GB_CODE_MINUTES = 15;

if (!function_exists('gb_e')) {

    function gb_e($v): string
    {
        return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Rows of a prepared SELECT; [] when it cannot run. */
    function gb_rows(mysqli $conn, string $sql, string $types = '', array $params = []): array
    {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log('guest-bookings: ' . $conn->error);
            return [];
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        if (!$stmt->execute()) {
            error_log('guest-bookings: ' . $stmt->error);
            return [];
        }
        $result = $stmt->get_result();
        $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
        $stmt->close();
        return $rows;
    }

    /** Runs a write; the number of rows changed, or -1 when it failed. */
    function gb_run(mysqli $conn, string $sql, string $types = '', array $params = []): int
    {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log('guest-bookings: ' . $conn->error);
            return -1;
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        if (!$stmt->execute()) {
            error_log('guest-bookings: ' . $stmt->error);
            return -1;
        }
        $changed = $stmt->affected_rows;
        $stmt->close();
        return $changed;
    }

    /* ---- Tables and settings ---------------------------------------------- */

    /** Creates the tables and lets a booking have no member. Called from the staff page only. */
    function gb_ensure_schema(mysqli $conn): bool
    {
        $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $ok = $conn->query('CREATE TABLE IF NOT EXISTS guest_accounts (
                guest_id INT AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(190) NOT NULL,
                full_name VARCHAR(150) NOT NULL,
                phone VARCHAR(40) NOT NULL,
                organisation VARCHAR(150) NULL,
                is_blocked TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                last_login_at DATETIME NULL,
                UNIQUE KEY uq_guest_email (email)
            )' . $tail)
            && $conn->query('CREATE TABLE IF NOT EXISTS guest_bookings (
                booking_id INT NOT NULL PRIMARY KEY,
                guest_id INT NOT NULL,
                pay_by DATETIME NULL,
                receipt_file VARCHAR(190) NULL,
                receipt_name VARCHAR(190) NULL,
                payment_method VARCHAR(40) NULL,
                payment_reference VARCHAR(150) NULL,
                receipt_at DATETIME NULL,
                receipt_note VARCHAR(500) NULL,
                paid_by INT NULL,
                paid_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                KEY idx_gb_guest (guest_id),
                KEY idx_gb_pay_by (pay_by)
            )' . $tail)
            && $conn->query('CREATE TABLE IF NOT EXISTS guest_booking_settings (
                setting_key VARCHAR(50) NOT NULL PRIMARY KEY,
                setting_value TEXT NOT NULL
            )' . $tail);
        if (!$ok) {
            error_log('guest-bookings schema: ' . $conn->error);
            return false;
        }
        $result = $conn->query("SHOW COLUMNS FROM space_bookings LIKE 'member_id'");
        $column = $result ? $result->fetch_assoc() : null;
        if (!$column) {
            return false;
        }
        if (strtoupper((string)$column['Null']) !== 'YES'
            && !$conn->query('ALTER TABLE space_bookings MODIFY member_id ' . $column['Type'] . ' NULL')) {
            error_log('guest-bookings: space_bookings.member_id could not be made optional: ' . $conn->error);
            return false;
        }
        // Added 2026-12-23: when the guest signed in at the door (/visitor-register).
        $arrived = $conn->query("SHOW COLUMNS FROM guest_bookings LIKE 'arrived_at'");
        if (!$arrived || ($arrived->num_rows === 0 && !$conn->query('ALTER TABLE guest_bookings ADD COLUMN arrived_at DATETIME NULL'))) {
            return false;
        }
        // Added 2026-12-23: the hub member this guest became (Guest Bookings > Guests).
        $member = $conn->query("SHOW COLUMNS FROM guest_accounts LIKE 'member_id'");
        return $member && ($member->num_rows > 0 || $conn->query('ALTER TABLE guest_accounts ADD COLUMN member_id INT NULL'));
    }

    /** Have the tables been created? Never creates them, so public pages stay read only. */
    function gb_ready(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready !== true) {
            $r = $conn->query("SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = DATABASE()
                AND table_name IN ('guest_accounts', 'guest_bookings', 'guest_booking_settings')");
            $ready = $r && (int)$r->fetch_assoc()['n'] === 3;
        }
        return $ready;
    }

    function gb_settings(mysqli $conn): array
    {
        $settings = GB_DEFAULTS;
        if (gb_ready($conn)) {
            foreach (gb_rows($conn, 'SELECT setting_key, setting_value FROM guest_booking_settings') as $r) {
                if (isset($settings[$r['setting_key']])) {
                    $settings[$r['setting_key']] = (string)$r['setting_value'];
                }
            }
        }
        // Set on /payment-details; text saved here by the first version still counts until then.
        require_once __DIR__ . '/payment-details.php';
        $settings['payment_details'] = pmd_text(pmd_get($conn)) ?: $settings['payment_details'];
        return $settings;
    }

    function gb_save_settings(mysqli $conn, array $values): bool
    {
        foreach (array_intersect_key($values, GB_DEFAULTS) as $key => $value) {
            if (gb_run($conn, 'INSERT INTO guest_booking_settings (setting_key, setting_value) VALUES (?, ?)
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)', 'ss', [$key, (string)$value]) < 0) {
                return false;
            }
        }
        return true;
    }

    /** Ids of the spaces staff opened to guests. */
    function gb_space_ids(array $settings): array
    {
        return array_values(array_filter(array_map('intval', explode(',', $settings['spaces']))));
    }

    /** Spaces guests can book now, keyed by id: opened to guests, available, and with a price. */
    function gb_spaces(mysqli $conn, array $settings): array
    {
        $ids = gb_space_ids($settings);
        if ($settings['enabled'] !== '1' || !$ids) {
            return [];
        }
        $spaces = [];
        foreach (gb_rows($conn, 'SELECT * FROM space_availability WHERE is_available = 1 AND availability_id IN ('
                . implode(',', $ids) . ') ORDER BY space_type, space_name') as $s) {
            if (gb_types($s)) {
                $spaces[(int)$s['availability_id']] = $s;
            }
        }
        return $spaces;
    }

    /** Booking types a space has a price for: ['hourly' => 50000.0, ...]. */
    function gb_types(array $space): array
    {
        $types = [];
        foreach (GB_RATE as $type => $column) {
            if ((float)($space[$column] ?? 0) > 0) {
                $types[$type] = (float)$space[$column];
            }
        }
        return $types;
    }

    /* ---- Booking ------------------------------------------------------------ */

    /** One line of guest text: no markup or quote characters, as older pages print bookings raw. */
    function gb_clean($value, int $max): string
    {
        $value = is_string($value) ? $value : '';
        $value = str_replace(['<', '>', '"', '`', '\\'], '', strip_tags($value));
        return mb_substr(trim((string)preg_replace('/\s+/u', ' ', $value)), 0, $max);
    }

    /** Checks a request. Returns [booking, null] or [null, message]. */
    function gb_check_request(array $spaces, array $settings, array $in): array
    {
        $space = $spaces[(int)($in['space_id'] ?? 0)] ?? null;
        if (!$space) {
            return [null, 'Please choose a space.'];
        }
        $type = is_string($in['booking_type'] ?? null) ? $in['booking_type'] : '';
        if (!isset(gb_types($space)[$type])) {
            return [null, 'Please choose how long you need the space.'];
        }
        $date = is_string($in['booking_date'] ?? null) ? $in['booking_date'] : '';
        $d = DateTime::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            return [null, 'Please choose a date.'];
        }
        if ($date > date('Y-m-d', strtotime('+' . (int)$settings['days_ahead'] . ' days'))) {
            return [null, 'You can book up to ' . (int)$settings['days_ahead'] . ' days ahead.'];
        }
        $time = '/^([01]\d|2[0-3]):(00|30)$/';
        $start = is_string($in['start_time'] ?? null) ? $in['start_time'] : '';
        $end = is_string($in['end_time'] ?? null) ? $in['end_time'] : '';
        if (!preg_match($time, $start)) {
            return [null, 'Please choose a start time.'];
        }
        if (isset(SBG_TYPE_HOURS[$type])) {
            $minutes = (int)substr($start, 0, 2) * 60 + (int)substr($start, 3) + SBG_TYPE_HOURS[$type] * 60;
            $end = $minutes < 1440 ? sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60) : '';
        }
        if ($end !== '' && (!preg_match($time, $end) || $end <= $start)) {
            return [null, 'The end time must be after the start time.'];
        }
        if ($end === '' || $start < $settings['open_from'] || $end > $settings['open_to']) {
            return [null, 'Bookings must be between ' . gb_time($settings['open_from']) . ' and ' . gb_time($settings['open_to']) . '.'];
        }
        if (strtotime("$date $start") <= time()) {
            return [null, 'That time has already passed. Please choose a later one.'];
        }
        $people = (int)($in['attendees'] ?? 0);
        if ($people < 1 || $people > (int)$space['capacity']) {
            return [null, $space['space_name'] . ' holds up to ' . (int)$space['capacity'] . ' people.'];
        }
        $purpose = gb_clean($in['purpose'] ?? '', 250);
        if ($purpose === '') {
            return [null, 'Please say what the booking is for.'];
        }
        return [[
            'space_id' => (int)$space['availability_id'], 'booking_type' => $type, 'booking_date' => $date,
            'start_time' => $start, 'end_time' => $end, 'attendees' => $people, 'purpose' => $purpose,
            'notes' => gb_clean($in['notes'] ?? '', 500),
        ], null];
    }

    /** Taken times of a space on a date. Times only: guests never see who booked. */
    function gb_busy(mysqli $conn, string $spaceName, string $date): array
    {
        return array_map(
            static fn(array $r): array => ['start' => substr((string)$r['start_time'], 0, 5), 'end' => substr((string)$r['end_time'], 0, 5)],
            gb_rows($conn, "SELECT start_time, end_time FROM space_bookings WHERE space_name = ? AND booking_date = ?
                AND booking_status NOT IN ('Cancelled', 'Rejected', 'No Show') ORDER BY start_time", 'ss', [$spaceName, $date])
        );
    }

    /** Saves a checked request. Returns [booking_id, null] or [0, message]. */
    function gb_create(mysqli $conn, array $guest, array $space, array $b, array $settings): array
    {
        require_once __DIR__ . '/pricing.php';
        $failed = [0, 'We could not save your booking. Please try again.'];
        if (!sbg_lock($conn, (string)$space['space_name'], $b['booking_date'])) {
            return $failed;
        }
        $open = gb_rows($conn, "SELECT COUNT(*) AS n FROM guest_bookings g JOIN space_bookings b ON b.booking_id = g.booking_id
            WHERE g.guest_id = ? AND (b.booking_status = 'Pending' OR (b.booking_status = 'Confirmed' AND b.payment_status <> 'Paid'))
              AND b.booking_date >= CURDATE()", 'i', [(int)$guest['guest_id']]);
        if ((int)($open[0]['n'] ?? 0) >= (int)$settings['max_open']) {
            return [0, 'You already have ' . (int)$settings['max_open'] . ' bookings waiting for approval or payment. Please finish or cancel one first.'];
        }
        foreach (gb_busy($conn, (string)$space['space_name'], $b['booking_date']) as $slot) {
            if ($slot['start'] < $b['end_time'] && $slot['end'] > $b['start_time']) {
                return [0, 'Sorry, that time has just been taken. Please choose another one.'];
            }
        }
        $hours = (strtotime($b['end_time']) - strtotime($b['start_time'])) / 3600;
        // Member 0 = nobody, so the standard price without member offers.
        $amount = (float)calculate_booking_amount($conn, 0, $space, $b['booking_type'], (float)$hours, $b['booking_date'])['amount'];

        $conn->begin_transaction();
        $saved = gb_run($conn, "INSERT INTO space_bookings (member_id, space_type, space_name, booking_date, start_time, end_time,
                duration_hours, number_of_attendees, purpose, special_requests, booking_amount, payment_status, booking_status)
            VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', 'Pending')", 'sssssdissd', [
            (string)$space['space_type'], (string)$space['space_name'], $b['booking_date'], $b['start_time'], $b['end_time'],
            (float)$hours, $b['attendees'], $b['purpose'], $b['notes'], $amount,
        ]);
        $id = (int)$conn->insert_id;
        if ($saved !== 1 || $id < 1 || gb_run($conn, 'INSERT INTO guest_bookings (booking_id, guest_id, created_at) VALUES (?, ?, ?)',
                'iis', [$id, (int)$guest['guest_id'], date('Y-m-d H:i:s')]) !== 1) {
            $conn->rollback();
            return $failed;
        }
        $conn->commit();

        $booking = gb_booking($conn, $id);
        gb_mail($booking, 'Booking request received', 'We have received your request. Our team will check it and email you. Please do not pay yet.');
        gb_mail_staff($conn, $booking, 'New guest booking request', 'A guest has asked to book a space. Please approve or reject it.', 'manage-bookings?status=Pending');
        return [$id, null];
    }

    /** A guest booking with its guest, or null when the booking is not a guest's. */
    function gb_booking(mysqli $conn, int $bookingId, int $guestId = 0): ?array
    {
        if (!gb_ready($conn)) {
            return null;
        }
        $sql = 'SELECT b.*, g.guest_id, g.pay_by, g.receipt_file, g.receipt_name, g.payment_method AS guest_payment_method,
                g.payment_reference AS guest_payment_reference, g.receipt_at, g.receipt_note, g.paid_at,
                a.full_name AS guest_name, a.email AS guest_email, a.phone AS guest_phone, a.organisation
            FROM guest_bookings g JOIN space_bookings b ON b.booking_id = g.booking_id JOIN guest_accounts a ON a.guest_id = g.guest_id
            WHERE g.booking_id = ?';
        $rows = $guestId > 0 ? gb_rows($conn, $sql . ' AND g.guest_id = ?', 'ii', [$bookingId, $guestId]) : gb_rows($conn, $sql, 'i', [$bookingId]);
        if (!$rows) {
            return null;
        }
        // Space names are stored with HTML entities (Founder&#039;s Room); this row is for reading only.
        $rows[0]['space_name'] = html_entity_decode((string)$rows[0]['space_name'], ENT_QUOTES);
        return $rows[0];
    }

    /**
     * Puts the guest's name and contacts where staff screens show the member's, on rows of
     * space_bookings without a member. $nameKey is the column the screen reads the name from.
     */
    function gb_fill_names(mysqli $conn, array $rows, string $nameKey = 'member_name'): array
    {
        $ids = [];
        foreach ($rows as $r) {
            if (empty($r['member_id']) && !empty($r['booking_id'])) {
                $ids[] = (int)$r['booking_id'];
            }
        }
        if (!$ids || !gb_ready($conn)) {
            return $rows;
        }
        $guests = array_column(gb_rows($conn, 'SELECT g.booking_id, a.full_name, a.email, a.phone FROM guest_bookings g
            JOIN guest_accounts a ON a.guest_id = g.guest_id WHERE g.booking_id IN (' . implode(',', $ids) . ')'), null, 'booking_id');
        foreach ($rows as &$r) {
            $g = empty($r['member_id']) ? ($guests[$r['booking_id'] ?? 0] ?? null) : null;
            if ($g) {
                $r = array_merge($r, [$nameKey => $g['full_name'], 'member_email' => $g['email'], 'member_phone' => $g['phone'], 'membership_number' => 'Guest']);
            }
        }
        return $rows;
    }

    /** Time to pay by, counted from now but never after the booking starts. */
    function gb_pay_by(array $booking, array $settings): string
    {
        return date('Y-m-d H:i:s', min(time() + (int)$settings['pay_hours'] * 3600, (int)strtotime($booking['booking_date'] . ' ' . $booking['start_time'])));
    }

    /**
     * Call after staff changed a booking. Does nothing and returns false when it is not a
     * guest's. $event: approved, rejected or cancelled.
     */
    function gb_after_status(mysqli $conn, int $bookingId, string $event, string $reason = ''): bool
    {
        $booking = gb_booking($conn, $bookingId);
        if (!$booking) {
            return false;
        }
        if ($event === 'approved') {
            $settings = gb_settings($conn);
            $booking['pay_by'] = gb_pay_by($booking, $settings);
            gb_run($conn, 'UPDATE guest_bookings SET pay_by = ? WHERE booking_id = ?', 'si', [$booking['pay_by'], $bookingId]);
            gb_mail($booking, 'Booking approved: please pay', 'Your booking is approved. Please pay by '
                . gb_when($booking['pay_by']) . ' and upload your receipt, or the booking will be cancelled.', $settings['payment_details']);
        } else {
            gb_mail($booking, $event === 'rejected' ? 'Booking request not approved' : 'Booking cancelled',
                ($event === 'rejected' ? 'Sorry, we could not approve your booking.' : 'Your booking has been cancelled by our team.')
                . ($reason !== '' ? ' Reason: ' . $reason : ''));
        }
        return true;
    }

    /** Cancels guest bookings not paid in time, and requests nobody answered before they started. */
    function gb_expire(mysqli $conn): int
    {
        static $done = false;
        if ($done || !gb_ready($conn)) {
            return 0;
        }
        $done = true;
        $now = date('Y-m-d H:i:s');
        $late = "(b.booking_status = 'Confirmed' AND b.payment_status <> 'Paid' AND g.receipt_file IS NULL AND g.pay_by IS NOT NULL AND g.pay_by < ?)";
        $unanswered = "(b.booking_status = 'Pending' AND TIMESTAMP(b.booking_date, b.start_time) < ?)";
        $count = 0;
        foreach (gb_rows($conn, "SELECT b.booking_id, b.booking_status FROM guest_bookings g JOIN space_bookings b ON b.booking_id = g.booking_id
                WHERE $late OR $unanswered LIMIT 20", 'ss', [$now, $now]) as $r) {
            $unpaid = $r['booking_status'] === 'Confirmed';
            $reason = $unpaid ? 'Payment was not received in time' : 'Not approved before the start time';
            // The same condition again, so a receipt uploaded a moment ago wins and only one request sends the email.
            if (gb_run($conn, "UPDATE space_bookings b JOIN guest_bookings g ON g.booking_id = b.booking_id
                    SET b.booking_status = 'Cancelled', b.cancellation_reason = ?, b.cancelled_at = ?
                    WHERE b.booking_id = ? AND ($late OR $unanswered)", 'ssiss', [$reason, $now, (int)$r['booking_id'], $now, $now]) > 0) {
                $count++;
                gb_mail(gb_booking($conn, (int)$r['booking_id']), 'Booking cancelled', $unpaid
                    ? 'We did not receive your payment in time, so this booking has been cancelled. You are welcome to book again.'
                    : 'Sorry, this request was not approved before its start time, so it has been cancelled. You are welcome to book again.');
            }
        }
        return $count;
    }

    /**
     * Today's approved booking for its number and the phone it was made with, for the visitor
     * page. Returns [booking, null] or [null, message]; the message never says which part is wrong.
     */
    function gb_find_today(mysqli $conn, $number, $phone): array
    {
        $id = (int)preg_replace('/\D/', '', is_string($number) ? $number : '');
        $digits = static fn($v): string => substr((string)preg_replace('/\D/', '', is_string($v) ? $v : ''), -9);
        // The hub's visitors share one internet address, so the tighter limit is per booking.
        $keys = ['guest-arrival:' . $id => 5, 'guest-arrival-ip:' . ims_client_ip() => 40];
        foreach ($keys as $key => $max) {
            if (ims_rate_limit_too_many($key, $max, 3600)) {
                return [null, 'Too many tries. Please sign in below or ask at reception.'];
            }
        }
        $b = $id > 0 ? gb_booking($conn, $id) : null;
        if (!$b || $b['booking_status'] !== 'Confirmed' || $b['booking_date'] !== date('Y-m-d')
            || strlen($digits($phone)) < 9 || !hash_equals($digits($b['guest_phone']), $digits($phone))) {
            foreach ($keys as $key => $max) {
                ims_rate_limit_hit($key, 3600);
            }
            return [null, 'We could not find an approved booking for today with that number and phone. Please check them, or sign in below without a booking.'];
        }
        return [$b, null];
    }

    /** Can the guest still cancel? A request any time before it starts, an approved booking until 24 hours before. */
    function gb_can_cancel(array $b): bool
    {
        $starts = (int)strtotime($b['booking_date'] . ' ' . $b['start_time']);
        return ($b['booking_status'] === 'Pending' && $starts > time())
            || ($b['booking_status'] === 'Confirmed' && $starts - time() >= GB_CANCEL_HOURS * 3600);
    }

    /** Can the guest send a receipt? */
    function gb_can_pay(array $b): bool
    {
        return $b['booking_status'] === 'Confirmed' && $b['payment_status'] !== 'Paid'
            && strtotime($b['booking_date'] . ' ' . $b['end_time']) > time();
    }

    /** [label, status-pill class] of a booking as the guest and staff see it. */
    function gb_status(array $b): array
    {
        return match (true) {
            $b['booking_status'] === 'Pending' => ['Waiting for approval', 'status-pending'],
            $b['booking_status'] === 'Confirmed' && $b['payment_status'] === 'Paid' => ['Confirmed and paid', 'status-approved'],
            $b['booking_status'] === 'Confirmed' && !empty($b['receipt_file']) => ['Checking your payment', 'status-pending'],
            $b['booking_status'] === 'Confirmed' => ['Approved: please pay', 'status-due-soon'],
            $b['booking_status'] === 'Completed' => ['Completed', 'status-completed'],
            $b['booking_status'] === 'Rejected' || str_starts_with((string)($b['cancellation_reason'] ?? ''), 'Rejected') => ['Not approved', 'status-rejected'],
            default => ['Cancelled', 'status-cancelled'],
        };
    }

    function gb_time(string $time): string
    {
        return date('g:i A', (int)strtotime($time));
    }

    function gb_when(string $dateTime): string
    {
        return date('l j F Y, g:i A', (int)strtotime($dateTime));
    }

    function gb_money($amount): string
    {
        return 'UGX ' . number_format((float)$amount);
    }

    /* ---- Receipts ------------------------------------------------------------ */

    /** uploads/ is never served directly; receipts go out through gb_send_receipt(). */
    function gb_receipt_dir(): string
    {
        return dirname(__DIR__) . '/uploads/guest-receipts';
    }

    /** Saves a receipt; null, or the message to show. */
    function gb_save_receipt(mysqli $conn, array $b, array $post, ?array $file): ?string
    {
        $method = is_string($post['payment_method'] ?? null) ? $post['payment_method'] : '';
        $reference = gb_clean($post['payment_reference'] ?? '', 150);
        if (!in_array($method, GB_METHODS, true)) {
            return 'Please choose how you paid.';
        }
        if ($reference === '') {
            return 'Please enter the transaction ID or reference.';
        }
        $check = ims_validate_upload($file ?? [], ['pdf', 'jpg', 'jpeg', 'png'], 5 * 1024 * 1024);
        if (!$check['ok']) {
            return 'Please attach your receipt as a PDF, JPG or PNG of up to 5 MB.';
        }
        $dir = gb_receipt_dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            error_log('guest-bookings: receipt folder cannot be created');
            return 'We could not save the file. Please try again.';
        }
        $stored = (int)$b['booking_id'] . '-' . bin2hex(random_bytes(12)) . '.' . $check['extension'];
        if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $stored)) {
            return 'We could not save the file. Please try again.';
        }
        $changed = gb_run($conn, "UPDATE guest_bookings g JOIN space_bookings b ON b.booking_id = g.booking_id
            SET g.receipt_file = ?, g.receipt_name = ?, g.payment_method = ?, g.payment_reference = ?, g.receipt_at = ?, g.receipt_note = NULL
            WHERE g.booking_id = ? AND b.booking_status = 'Confirmed' AND b.payment_status <> 'Paid'", 'sssssi',
            [$stored, mb_substr(gb_clean($file['name'] ?? '', 190), 0, 190), $method, $reference, date('Y-m-d H:i:s'), (int)$b['booking_id']]);
        if ($changed < 1) {
            @unlink($dir . '/' . $stored);
            return 'This booking can no longer be paid. Please contact us.';
        }
        if (!empty($b['receipt_file'])) {
            @unlink($dir . '/' . basename((string)$b['receipt_file']));
        }
        gb_mail_staff($conn, $b, 'Guest payment receipt to check', 'A guest has uploaded a payment receipt. Please check it and mark the booking as paid.', 'guest-bookings');
        return null;
    }

    /** Sends the receipt file and ends the request. The caller has already checked access. */
    function gb_send_receipt(?array $b): never
    {
        $path = gb_receipt_dir() . '/' . basename((string)($b['receipt_file'] ?? ''));
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        if (!$b || empty($b['receipt_file']) || !is_file($path)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=UTF-8');
            exit('Receipt not found.');
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        header('Content-Type: ' . (['pdf' => 'application/pdf', 'png' => 'image/png'][$ext] ?? 'image/jpeg'));
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: inline; filename="receipt-' . (int)$b['booking_id'] . '.' . $ext . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
    }

    /* ---- Guest accounts and emailed codes ------------------------------------ */

    function gb_guest(mysqli $conn): ?array
    {
        $id = (int)($_SESSION['guest_id'] ?? 0);
        if ($id < 1 || !gb_ready($conn)) {
            return null;
        }
        $guest = gb_rows($conn, 'SELECT * FROM guest_accounts WHERE guest_id = ? AND is_blocked = 0', 'i', [$id])[0] ?? null;
        if (!$guest) {
            unset($_SESSION['guest_id']);
        }
        return $guest;
    }

    /** Checks name, email and phone. Returns [person, null] or [null, message]. */
    function gb_check_person(array $in): array
    {
        $person = [
            'full_name' => gb_clean($in['full_name'] ?? '', 150),
            'email' => mb_strtolower(trim(is_string($in['email'] ?? null) ? $in['email'] : '')),
            'phone' => gb_clean($in['phone'] ?? '', 40),
            'organisation' => gb_clean($in['organisation'] ?? '', 150),
        ];
        if (mb_strlen($person['full_name']) < 2) {
            return [null, 'Please enter your name.'];
        }
        if (strlen($person['email']) > 190 || !filter_var($person['email'], FILTER_VALIDATE_EMAIL)) {
            return [null, 'Please enter a valid email address.'];
        }
        if (!preg_match('/^\+?[0-9 ()\-]{9,20}$/', $person['phone'])) {
            return [null, 'Please enter a valid phone number.'];
        }
        return [$person, null];
    }

    /**
     * Emails a sign-in code and remembers what it is for. $person is null when only the address was
     * given. Every address gets a code, except a blocked guest's, which the page does not reveal.
     */
    function gb_send_code(mysqli $conn, string $email, ?array $person, ?array $request): ?string
    {
        $emailKey = 'guest-code:' . $email;
        $ipKey = 'guest-code-ip:' . ims_client_ip();
        if (ims_rate_limit_too_many($emailKey, 5, 3600) || ims_rate_limit_too_many($ipKey, 30, 3600)) {
            return 'Too many codes have been asked for. Please try again in an hour.';
        }
        ims_rate_limit_hit($emailKey, 3600);
        ims_rate_limit_hit($ipKey, 3600);

        $known = gb_rows($conn, 'SELECT is_blocked FROM guest_accounts WHERE email = ?', 's', [$email])[0] ?? null;
        $code = (string)random_int(100000, 999999);
        $_SESSION['guest_pending'] = [
            'email' => $email, 'person' => $person, 'request' => $request, 'hash' => password_hash($code, PASSWORD_DEFAULT),
            'expires' => time() + GB_CODE_MINUTES * 60, 'tries' => 0,
        ];
        if ($known && (int)$known['is_blocked'] === 1) {
            return null;
        }
        require_once __DIR__ . '/mail-function.php';
        $sent = sendEmail($email, 'Your booking code: ' . $code, email_wrapper('<h3>Your code</h3><p>Enter this code to continue:</p>'
            . '<p style="font-size:28px;font-weight:bold;letter-spacing:6px">' . $code . '</p><p>It works for ' . GB_CODE_MINUTES
            . ' minutes. If you did not ask for it, you can ignore this email.</p>' . email_signoff()),
            "Your code: $code\nIt works for " . GB_CODE_MINUTES . ' minutes.');
        if ($sent !== true) {
            unset($_SESSION['guest_pending']);
            error_log('guest-bookings: a sign-in code could not be emailed: ' . (string)$sent);
            return 'We could not send the email. Please check the address and try again. If it keeps happening, contact us.';
        }
        return null;
    }

    /** Checks the code and signs the guest in. Returns [request or null, null] or [null, message]. */
    function gb_use_code(mysqli $conn, string $code): array
    {
        $pending = $_SESSION['guest_pending'] ?? null;
        if (!is_array($pending) || time() > (int)$pending['expires'] || (int)$pending['tries'] >= 5) {
            unset($_SESSION['guest_pending']);
            return [null, 'This code no longer works. Please ask for a new one.'];
        }
        // Counted per address as well, so opening a new session does not give more tries.
        $key = 'guest-code-try:' . $pending['email'];
        if (ims_rate_limit_too_many($key, 15, 3600)) {
            return [null, 'Too many wrong codes. Please try again in an hour.'];
        }
        if (!password_verify((string)preg_replace('/\D/', '', $code), (string)$pending['hash'])) {
            $_SESSION['guest_pending']['tries']++;
            ims_rate_limit_hit($key, 3600);
            return [null, 'That code is not right. Please check the email and try again.'];
        }
        unset($_SESSION['guest_pending']);
        ims_rate_limit_clear($key);
        if (!$pending['person'] && !gb_rows($conn, 'SELECT guest_id FROM guest_accounts WHERE email = ?', 's', [$pending['email']])) {
            // A real address without an account yet: my-guest-bookings asks for their name and phone.
            $_SESSION['guest_verified'] = ['email' => $pending['email'], 'until' => time() + 1800];
            return [null, null];
        }
        $error = gb_open_account($conn, $pending['email'], $pending['person']);
        return [$error ? null : $pending['request'], $error];
    }

    /** The address confirmed by a code that has no guest account yet, or null. */
    function gb_verified_email(): ?string
    {
        $v = $_SESSION['guest_verified'] ?? null;
        return is_array($v) && time() < (int)$v['until'] ? (string)$v['email'] : null;
    }

    /** Signs a confirmed address in, saving $person first when given. Returns null or a message. */
    function gb_open_account(mysqli $conn, string $email, ?array $person): ?string
    {
        $now = date('Y-m-d H:i:s');
        if ($person) {
            gb_run($conn, 'INSERT INTO guest_accounts (email, full_name, phone, organisation, created_at, last_login_at) VALUES (?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), phone = VALUES(phone), organisation = VALUES(organisation), last_login_at = VALUES(last_login_at)',
                'ssssss', [$email, $person['full_name'], $person['phone'], $person['organisation'], $now, $now]);
        } else {
            gb_run($conn, 'UPDATE guest_accounts SET last_login_at = ? WHERE email = ?', 'ss', [$now, $email]);
        }
        $guest = gb_rows($conn, 'SELECT guest_id FROM guest_accounts WHERE email = ? AND is_blocked = 0', 's', [$email])[0] ?? null;
        unset($_SESSION['guest_verified']);
        if (!$guest) {
            return 'We could not sign you in. Please contact us.';
        }
        session_regenerate_id(true);
        $_SESSION['guest_id'] = (int)$guest['guest_id'];
        return null;
    }

    /**
     * Turns a guest into a hub member with their own login (see hub-member-create.php).
     * Returns [ok, message]. The guest keeps their earlier bookings.
     */
    function gb_make_member(mysqli $conn, int $guestId, array $in, int $staffId): array
    {
        $guest = gb_rows($conn, 'SELECT * FROM guest_accounts WHERE guest_id = ?', 'i', [$guestId])[0] ?? null;
        if (!$guest) {
            return [false, 'Guest not found.'];
        }
        if (!empty($guest['member_id'])) {
            return [false, $guest['full_name'] . ' is already a member.'];
        }
        $user = gb_rows($conn, 'SELECT u.role, m.member_id, m.membership_number FROM users u LEFT JOIN members m ON m.user_id = u.user_id
            WHERE u.email = ? ORDER BY m.member_id DESC LIMIT 1', 's', [$guest['email']])[0] ?? null;
        if ($user && !$user['member_id']) {
            return [false, $guest['email'] . ' already has an account here (' . $user['role'] . '), so a member login cannot be made for it.'];
        }
        if ($user) {
            $memberId = (int)$user['member_id'];
            $message = $guest['full_name'] . ' was already member ' . $user['membership_number'] . '. The guest account is now linked to it.';
        } else {
            require_once __DIR__ . '/hub-member-create.php';
            $text = static fn(string $k): string => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
            if (!in_array($text('member_type'), HUBMEM_TYPES, true)) {
                return [false, 'Choose the member type.'];
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $text('subscription_end_date'))) {
                return [false, 'Choose the end date.'];
            }
            $made = hubmem_create($conn, [
                'full_name' => $guest['full_name'], 'email' => $guest['email'], 'phone' => $guest['phone'], 'company_name' => $text('company_name'),
                'member_type' => $text('member_type'), 'subscription_plan' => $text('subscription_plan'),
                'subscription_start_date' => $text('subscription_start_date'), 'subscription_end_date' => $text('subscription_end_date'),
            ], $staffId);
            if (!$made['ok']) {
                return [false, $made['message']];
            }
            $memberId = (int)$made['member_id'];
            $message = $made['message'] . ' Set their subscription amount in Hub Operations.';
        }
        if (gb_run($conn, 'UPDATE guest_accounts SET member_id = ? WHERE guest_id = ?', 'ii', [$memberId, $guestId]) < 0) {
            $message .= ' The guest account could not be marked as a member.';
        }
        log_action($staffId, 'Guest Made Member', 'guest_accounts', $guestId, $guest['full_name'] . ' became member ' . $memberId);
        return [true, $message];
    }

    /* ---- Emails ---------------------------------------------------------------- */

    /** Booking email to the guest. Never throws: the booking is already saved. */
    function gb_mail(?array $b, string $title, string $message, string $payment = ''): void
    {
        if (!$b || empty($b['guest_email'])) {
            return;
        }
        try {
            require_once __DIR__ . '/mail-function.php';
            $link = email_app_url() . 'my-guest-bookings';
            $amount = gb_money($b['booking_amount']);
            sendEmail($b['guest_email'], $title . ' - ' . $b['space_name'], email_wrapper('<h3>' . gb_e($title) . '</h3><p>Dear ' . gb_e($b['guest_name'])
                . ',</p><p>' . gb_e($message) . '</p>' . _booking_info_box($b) . "<div class='info-box'><div><strong>Amount:</strong> $amount</div></div>"
                . ($payment !== '' ? "<div class='info-box'><strong>How to pay</strong><br>" . nl2br(gb_e($payment)) . '<br>Reference: Booking ' . (int)$b['booking_id'] . '</div>' : '')
                . "<a href='" . $link . "' class='btn'>View my booking</a>" . email_signoff()),
                "$title\n\n$message\n\nBooking: " . (int)$b['booking_id'] . "\nSpace: {$b['space_name']}\nDate: {$b['booking_date']}\nTime: "
                . gb_time($b['start_time']) . ' to ' . gb_time($b['end_time']) . "\nAmount: $amount"
                . ($payment !== '' ? "\n\nHow to pay\n$payment" : '') . "\n\nView my booking: $link");
        } catch (Throwable $e) {
            error_log('guest-bookings email: ' . $e->getMessage());
        }
    }

    function gb_mail_staff(mysqli $conn, array $b, string $title, string $message, string $page): void
    {
        try {
            require_once __DIR__ . '/mail-function.php';
            $to = array_column(gb_rows($conn, "SELECT email FROM users WHERE role IN ('Administrator', 'Operations/Admin') AND is_active = 1 AND email <> ''"), 'email');
            if ($to) {
                sendEmail($to, $title . ' - ' . $b['space_name'], email_wrapper('<h3>' . gb_e($title) . '</h3><p>' . gb_e($message) . '</p>' . _booking_info_box($b)
                    . "<div class='info-box'><div><strong>Guest:</strong> " . gb_e($b['guest_name']) . ', ' . gb_e($b['guest_phone']) . '</div><div><strong>Purpose:</strong> '
                    . gb_e($b['purpose']) . '</div><div><strong>Amount:</strong> ' . gb_money($b['booking_amount']) . "</div></div><a href='" . email_app_url() . $page
                    . "' class='btn'>Open</a>"), "$title\n$message\nGuest: {$b['guest_name']}\nOpen: " . email_app_url() . $page);
            }
        } catch (Throwable $e) {
            error_log('guest-bookings staff email: ' . $e->getMessage());
        }
    }
}

require_once __DIR__ . '/space-booking-guard.php';
