<?php
declare(strict_types=1);

/**
 * Event links: meeting links for meeting-type events, public registration
 * links (shared as a URL and QR code) for every other event type, and the
 * PWD / photo-consent fields captured when participants register.
 */

if (!function_exists('ev_is_meeting_type')) {
    /** Any event type containing the word "meeting" (Meeting, Board Meeting, ...). */
    function ev_is_meeting_type(?string $type): bool
    {
        return preg_match('/\bmeetings?\b/i', (string)$type) === 1;
    }

    /** Disability categories offered on the registration form. */
    function ev_pwd_types(): array
    {
        return [
            'Physical',
            'Visual',
            'Hearing',
            'Speech',
            'Intellectual',
            'Psychosocial',
            'Albinism',
            'Multiple disabilities',
            'Other',
        ];
    }

    function ev_has_column(mysqli $conn, string $table, string $column, bool $refresh = false): bool
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (!$refresh && array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        $stmt = $conn->prepare("
            SELECT 1
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = ?
            LIMIT 1
        ");
        if (!$stmt) {
            return $cache[$key] = false;
        }
        $stmt->bind_param('ss', $table, $column);
        $stmt->execute();
        $exists = (bool)$stmt->get_result()->fetch_row();
        $stmt->close();

        return $cache[$key] = $exists;
    }

    /**
     * Add the columns this feature needs if the migration has not been run
     * (database/migrations/2026_11_12_event_links_and_pwd.sql). Returns false
     * when a column is still missing, e.g. the DB user cannot ALTER.
     */
    function ev_links_ensure_schema(mysqli $conn): bool
    {
        static $done = null;
        if ($done !== null) {
            return $done;
        }

        $columns = [
            ['hub_events', 'meeting_link', 'VARCHAR(500) NULL'],
            ['event_registrations', 'is_pwd', 'TINYINT(1) NOT NULL DEFAULT 0'],
            ['event_registrations', 'pwd_type', 'VARCHAR(100) NULL'],
            ['event_registrations', 'photo_consent', 'TINYINT(1) NOT NULL DEFAULT 0'],
            // Hand-drawn participant signature (finger, stylus or mouse).
            ['event_registrations', 'signature_path', 'VARCHAR(255) NULL'],
            ['event_registrations', 'signature_method', 'VARCHAR(20) NULL'],
            ['event_registrations', 'signed_at', 'DATETIME NULL'],
            // Attendance list details.
            ['event_registrations', 'designation', 'VARCHAR(150) NULL'],
            ['event_registrations', 'gender', 'VARCHAR(20) NULL'],
            // 1 = yes, 0 = no, NULL = not asked (registered before this question).
            ['event_registrations', 'is_refugee', 'TINYINT(1) NULL DEFAULT NULL'],
            // Where the attendee lives or works (see ev_add_locations() below).
            ['event_registrations', 'district', 'VARCHAR(100) NULL'],
            // Second scan of the event QR code at the end of the event.
            ['event_registrations', 'attendance_confirmed_at', 'DATETIME NULL'],
            // Registration settings per event (see ev_event_audience() below).
            ['hub_events', 'registration_audience', 'VARCHAR(100) NULL'],
            ['hub_events', 'registration_mode', 'VARCHAR(20) NULL'],
            ['hub_events', 'attendance_confirm', 'VARCHAR(10) NULL'],
            // Staff picked from the search: their name follows the user record
            // (see includes/event-people-sync.php).
            ['event_registrations', 'user_id', 'INT NULL'],
            // Set when staff correct an attendee's details on the attendance
            // sheet; those rows keep the corrected details on page refresh.
            ['event_registrations', 'details_edited_at', 'DATETIME NULL'],
            // Attendance form layout per event (see ev_attendance_layout() below)
            // and the YSA-Create "company you are planning to start" answer.
            ['hub_events', 'attendance_layout', 'VARCHAR(20) NULL'],
            ['event_registrations', 'planned_company', 'VARCHAR(255) NULL'],
        ];

        $done = true;
        foreach ($columns as [$table, $column, $definition]) {
            if (ev_has_column($conn, $table, $column)) {
                continue;
            }
            try {
                $ok = $conn->query("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            } catch (Throwable $e) {
                $ok = false;
                error_log("event-links: could not add {$table}.{$column}: " . $e->getMessage());
            }
            if (!$ok || !ev_has_column($conn, $table, $column, true)) {
                $done = false;
            }
        }

        return $done;
    }

    /** "Yes" / "No" answer => 1 / 0; null when not answered. */
    function ev_yes_no(mixed $value): ?int
    {
        return match (is_scalar($value) ? strtolower(trim((string)$value)) : '') {
            'yes', 'y', '1' => 1,
            'no', 'n', '0' => 0,
            default => null,
        };
    }

    /**
     * Add 'location' (as given) and 'place' (district to filter by, '' when
     * unknown) to registrations: the attendee's own answer, else the district
     * on their participant record (linked, or the only one with their email).
     */
    function ev_add_locations(mysqli $conn, array $rows): array
    {
        require_once __DIR__ . '/application-export.php'; // apx_place()
        $byId = $byEmail = [];
        $missing = array_filter($rows, static fn(array $r): bool => trim((string)($r['district'] ?? '')) === '');
        $ids = array_values(array_unique(array_filter(array_map(static fn(array $r): int => (int)($r['beneficiary_id'] ?? 0), $missing))));
        $emails = array_values(array_unique(array_filter(array_map(static fn(array $r): string => mb_strtolower(trim((string)($r['email'] ?? ''))), $missing))));

        if (($ids || $emails) && ev_has_column($conn, 'beneficiaries', 'district')) {
            foreach ([['beneficiary_id', $ids], ['email', $emails]] as [$column, $keys]) {
                foreach (array_chunk($keys, 500) as $chunk) {
                    $stmt = $conn->prepare("SELECT beneficiary_id, email, district FROM beneficiaries
                        WHERE COALESCE(district, '') <> '' AND {$column} IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')');
                    if (!$stmt) {
                        continue;
                    }
                    $stmt->bind_param(str_repeat('s', count($chunk)), ...$chunk);
                    $stmt->execute();
                    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $b) {
                        $district = trim((string)$b['district']);
                        if ($column === 'email') {
                            $byEmail[mb_strtolower(trim((string)$b['email']))][mb_strtolower($district)] = $district;
                        } else {
                            $byId[(int)$b['beneficiary_id']] = $district;
                        }
                    }
                    $stmt->close();
                }
            }
        }

        foreach ($rows as $i => $r) {
            $known = $byEmail[mb_strtolower(trim((string)($r['email'] ?? '')))] ?? [];
            $location = trim((string)($r['district'] ?? ''))
                ?: ($byId[(int)($r['beneficiary_id'] ?? 0)] ?? '')
                ?: (count($known) === 1 ? (string)reset($known) : ''); // a shared inbox says nothing
            $rows[$i]['location'] = $location;
            $rows[$i]['place'] = apx_place($location);
        }

        return $rows;
    }

    /** Public, shareable registration URL (also encoded in the QR code). */
    function ev_registration_url(int $eventId): string
    {
        $token = base64_encode('eid=' . $eventId);
        return rtrim((string)APP_URL, '/') . '/event-register?token=' . rawurlencode($token);
    }

    /** A ready-to-use video meeting room that needs no account or API. */
    function ev_generate_meeting_link(string $title = ''): string
    {
        $slug = strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', $title), '-'));
        $slug = substr($slug !== '' ? $slug : 'meeting', 0, 40);
        return 'https://meet.jit.si/' . rtrim($slug, '-') . '-' . bin2hex(random_bytes(5));
    }

    /** Accept only http(s) links for a manually entered meeting link. */
    function ev_clean_meeting_link(string $link): string
    {
        $link = trim($link);
        if ($link === '') {
            return '';
        }
        if (!preg_match('#^https?://#i', $link)) {
            $link = 'https://' . $link;
        }
        return filter_var($link, FILTER_VALIDATE_URL) ? substr($link, 0, 500) : '';
    }

    /**
     * The link participants need: the meeting link for meetings, otherwise the
     * public registration link. Null when a meeting has no link yet.
     */
    function ev_participant_link(array $event): ?array
    {
        if (ev_is_meeting_type((string)($event['event_type'] ?? ''))) {
            $link = trim((string)($event['meeting_link'] ?? ''));
            return $link !== '' ? ['kind' => 'meeting', 'label' => 'Join meeting', 'url' => $link] : null;
        }

        $eventId = (int)($event['event_id'] ?? 0);
        return $eventId > 0
            ? ['kind' => 'register', 'label' => 'Register', 'url' => ev_registration_url($eventId)]
            : null;
    }

    /**
     * QR code image for a URL, for emails: the branded image from event-qr
     * (favicon in the centre), or the plain QR service when the server
     * cannot draw images (no GD).
     */
    function ev_qr_image_url(string $url, int $size = 220): string
    {
        if (!function_exists('imagecreatefromstring') || !defined('APP_URL')) {
            return 'https://api.qrserver.com/v1/create-qr-code/?size=' . $size . 'x' . $size
                . '&ecc=H&qzone=4&margin=0&data=' . rawurlencode($url);
        }
        $d = rtrim(strtr(base64_encode($url), '+/', '-_'), '=');
        return rtrim((string)APP_URL, '/') . '/event-qr?d=' . $d . '&s=' . ev_qr_signature($url);
    }

    /** Signature so event-qr only draws text this site asked for. */
    function ev_qr_signature(string $text): string
    {
        $key = function_exists('ims_encryption_key') ? (string)ims_encryption_key() : '';
        if ($key === '') {
            $key = (string)(getenv('APP_KEY') ?: 'ims-qr');
        }
        return substr(hash_hmac('sha256', 'qr|' . $text, $key), 0, 32);
    }

    /** The signed text from an event-qr link, or null. */
    function ev_qr_decode(string $d, string $s): ?string
    {
        if ($d === '' || strlen($d) > 2000 || !preg_match('/^[a-f0-9]{32}$/', $s)) {
            return null;
        }
        $text = base64_decode(strtr($d, '-_', '+/'), true);
        if ($text === false || $text === '' || !hash_equals(ev_qr_signature($text), $s)) {
            return null;
        }
        return $text;
    }

    /** Local file of the site favicon (Settings > General), or null. */
    function ev_qr_favicon_path(): ?string
    {
        $favicon = function_exists('ims_brand') ? (string)(ims_brand()['favicon'] ?? '') : '';
        $root = dirname(__DIR__, 2);
        $candidates = [];
        if (preg_match('#[?&]file=([a-f0-9]{32}\.(?:png|ico|jpe?g|webp))#i', $favicon, $m)) {
            $candidates[] = $root . '/public/uploads/site-branding/' . $m[1];
        } elseif (preg_match('#^/?((?:images|uploads)/[A-Za-z0-9_./-]+\.(?:png|ico|jpe?g|webp))$#i', $favicon, $m)
            && strpos($m[1], '..') === false) {
            $candidates[] = $root . '/public/' . $m[1];
            $candidates[] = dirname(__DIR__) . '/' . $m[1];
        }
        $candidates[] = $root . '/public/images/favicon.png';
        foreach ($candidates as $path) {
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }
        return null;
    }

    /** GD image of a favicon file; reads PNG images stored inside .ico files. */
    function ev_qr_load_icon(string $path)
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            return null;
        }
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'ico') {
            // ICONDIR: reserved(2) type(2) count(2), then 16-byte entries.
            $count = strlen($bytes) >= 6 ? unpack('v', substr($bytes, 4, 2))[1] : 0;
            $best = null;
            for ($i = 0; $i < min($count, 32); $i++) {
                $entry = substr($bytes, 6 + 16 * $i, 16);
                if (strlen($entry) < 16) {
                    break;
                }
                $e = unpack('Cw/Ch/x6/Vsize/Voffset', $entry);
                $width = $e['w'] ?: 256;
                $chunk = substr($bytes, $e['offset'], $e['size']);
                if (strncmp($chunk, "\x89PNG", 4) === 0 && ($best === null || $width > $best[0])) {
                    $best = [$width, $chunk];
                }
            }
            if ($best === null) {
                return null; // older BMP-only .ico: draw the code without a logo
            }
            $bytes = $best[1];
        }
        $img = @imagecreatefromstring($bytes);
        return $img ?: null;
    }

    /**
     * PNG of the QR code for $text with the favicon in the centre, cached on
     * disk; null when the QR service or image drawing is unavailable.
     */
    function ev_qr_branded_png(string $text, string $plainUrl): ?string
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $iconPath = ev_qr_favicon_path();
        $color = function_exists('ims_brand') ? (string)(ims_brand()['theme']['theme_primary_color'] ?? '') : '';
        $cacheDir = rtrim(sys_get_temp_dir(), '/\\') . '/ims-qr-cache';
        $cacheKey = sha1($text . '|' . $iconPath . '|' . ($iconPath ? (string)@filemtime($iconPath) : '') . '|' . $color . '|v1');
        $cacheFile = $cacheDir . '/' . $cacheKey . '.png';
        if (is_file($cacheFile) && ($cached = @file_get_contents($cacheFile)) !== false && $cached !== '') {
            return $cached;
        }

        $raw = false;
        if (function_exists('curl_init')) {
            $ch = curl_init($plainUrl);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_FOLLOWLOCATION => false]);
            $raw = curl_exec($ch);
            $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
            curl_close($ch);
            $raw = $ok ? $raw : false;
        } else {
            $raw = @file_get_contents($plainUrl, false, stream_context_create(['http' => ['timeout' => 8]]));
        }
        if (!is_string($raw) || strncmp($raw, "\x89PNG", 4) !== 0) {
            return null;
        }
        $qr = @imagecreatefromstring($raw);
        if (!$qr) {
            return null;
        }
        imagepalettetotruecolor($qr);
        imagealphablending($qr, true);

        $icon = $iconPath ? ev_qr_load_icon($iconPath) : null;
        if ($icon) {
            $size = imagesx($qr);
            // Error correction H recovers 30%; the tile covers about 5%.
            $tile = (int)round($size * 0.19);
            $x = (int)round(($size - $tile) / 2);
            $r = (int)round($tile * 0.2);
            $white = imagecolorallocate($qr, 255, 255, 255);
            [$br, $bg, $bb] = preg_match('/^#?([0-9a-f]{6})$/i', $color, $hm)
                ? array_map('hexdec', str_split($hm[1], 2))
                : [31, 41, 55];
            $border = imagecolorallocate($qr, $br, $bg, $bb);
            $line = max(3, (int)round($size / 150));

            // Rounded tile: border colour first, then white inset.
            ev_qr_rounded_rect($qr, $x, $x, $tile, $tile, $r, $border);
            ev_qr_rounded_rect($qr, $x + $line, $x + $line, $tile - 2 * $line, $tile - 2 * $line, max(0, $r - $line), $white);

            $pad = (int)round($tile * 0.14);
            $inner = $tile - 2 * $pad;
            $iw = imagesx($icon);
            $ih = imagesy($icon);
            $ratio = min($inner / max(1, $iw), $inner / max(1, $ih));
            $w = max(1, (int)round($iw * $ratio));
            $h = max(1, (int)round($ih * $ratio));
            imagecopyresampled($qr, $icon, $x + (int)round(($tile - $w) / 2), $x + (int)round(($tile - $h) / 2), 0, 0, $w, $h, $iw, $ih);
            imagedestroy($icon);
        }

        ob_start();
        imagepng($qr, null, 6);
        $png = (string)ob_get_clean();
        imagedestroy($qr);

        if ($png !== '' && (is_dir($cacheDir) || @mkdir($cacheDir, 0755, true))) {
            @file_put_contents($cacheFile, $png);
        }
        return $png !== '' ? $png : null;
    }

    /** Filled rectangle with rounded corners. */
    function ev_qr_rounded_rect($img, int $x, int $y, int $w, int $h, int $r, int $color): void
    {
        $r = min($r, (int)floor(min($w, $h) / 2));
        imagefilledrectangle($img, $x + $r, $y, $x + $w - 1 - $r, $y + $h - 1, $color);
        imagefilledrectangle($img, $x, $y + $r, $x + $w - 1, $y + $h - 1 - $r, $color);
        if ($r > 0) {
            foreach ([[$x + $r, $y + $r], [$x + $w - 1 - $r, $y + $r], [$x + $r, $y + $h - 1 - $r], [$x + $w - 1 - $r, $y + $h - 1 - $r]] as [$cx, $cy]) {
                imagefilledellipse($img, $cx, $cy, 2 * $r, 2 * $r, $color);
            }
        }
    }

    /** Plain-text lines for calendar descriptions and notifications. */
    function ev_participant_link_text(array $event): string
    {
        $link = ev_participant_link($event);
        if (!$link) {
            return '';
        }
        if ($link['kind'] === 'meeting') {
            return 'Join the meeting: ' . $link['url'];
        }
        return 'Participant registration: ' . $link['url']
            . "\nRegistration QR code: " . ev_qr_image_url($link['url'], 400);
    }

    /** Email block: a join button, or a register button with the QR code. */
    function ev_participant_link_html(array $event): string
    {
        $link = ev_participant_link($event);
        if (!$link) {
            return '';
        }
        $h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $button = '<a href="' . $h($link['url']) . '" style="display:inline-block;padding:10px 18px;background:#2563eb;color:#ffffff;'
            . 'text-decoration:none;border-radius:6px;font-weight:600;">' . $h($link['label']) . '</a>';

        if ($link['kind'] === 'meeting') {
            return '<div style="margin:18px 0;">'
                . '<p style="margin:0 0 10px;"><strong>Meeting link</strong></p>'
                . '<p style="margin:0 0 10px;">' . $button . '</p>'
                . '<p style="margin:0;font-size:13px;color:#555;word-break:break-all;"><a href="' . $h($link['url']) . '">' . $h($link['url']) . '</a></p>'
                . '</div>';
        }

        return '<div style="margin:18px 0;padding:16px;border:1px solid #e5e7eb;border-radius:10px;text-align:center;">'
            . '<p style="margin:0 0 6px;"><strong>Participant registration</strong></p>'
            . '<p style="margin:0 0 12px;font-size:13px;color:#555;">Share this link or QR code with participants so they can register.</p>'
            . '<img src="' . $h(ev_qr_image_url($link['url'])) . '" width="220" height="220" alt="Registration QR code"'
            . ' style="display:block;margin:0 auto 12px;width:220px;height:220px;border:1px solid #eee;border-radius:8px;">'
            . '<p style="margin:0 0 10px;">' . $button . '</p>'
            . '<p style="margin:0;font-size:13px;color:#555;word-break:break-all;"><a href="' . $h($link['url']) . '">' . $h($link['url']) . '</a></p>'
            . '</div>';
    }

    /*
    |----------------------------------------------------------------------
    | Registration settings per event
    |----------------------------------------------------------------------
    | registration_audience  who may register: a comma list of
    |                        ev_audience_options() keys; empty = everyone.
    | registration_mode      'register' = registering books a place and
    |                        attendance is confirmed by a QR scan;
    |                        'attend'   = registering on the event day marks
    |                        the person Attended at once (sign-in sheet).
    | attendance_confirm     'entry' = the QR scan at the entrance confirms
    |                        attendance; 'exit' = scan again at the end.
    */

    /** Who an event can be opened to, keyed as stored. */
    function ev_audience_options(): array
    {
        return [
            'staff'       => 'Staff',
            'member'      => 'Members',
            'participant' => 'Participants',
            'startup'     => 'Startups',
            'guest'       => 'Guests (public)',
        ];
    }

    /** Registration form "Who are you?" value for each audience key. */
    function ev_audience_record_types(): array
    {
        return [
            'staff'       => 'Staff',
            'member'      => 'Member',
            'participant' => 'Beneficiary',
            'startup'     => 'Startup',
            'guest'       => 'Guest',
        ];
    }

    /** Clean a posted or stored audience list; empty or everything = ''. */
    function ev_clean_audience($value): string
    {
        $items = is_array($value) ? $value : explode(',', (string)$value);
        $valid = array_keys(ev_audience_options());
        $keys = array_values(array_intersect($valid, array_map(static fn($v) => strtolower(trim((string)$v)), $items)));
        return ($keys === [] || count($keys) === count($valid)) ? '' : implode(',', $keys);
    }

    /** Audience keys allowed to register for the event (all when unset). */
    function ev_event_audience(array $event): array
    {
        $clean = ev_clean_audience((string)($event['registration_audience'] ?? ''));
        return $clean === '' ? array_keys(ev_audience_options()) : explode(',', $clean);
    }

    /** "Everyone" or e.g. "Staff and Members". */
    function ev_audience_label(array $event): string
    {
        $keys = ev_event_audience($event);
        if (count($keys) === count(ev_audience_options())) {
            return 'Everyone';
        }
        $names = array_map(static fn($k) => ev_audience_options()[$k], $keys);
        $last = array_pop($names);
        return $names ? implode(', ', $names) . ' and ' . $last : (string)$last;
    }

    function ev_registration_modes(): array
    {
        return [
            'register' => 'Register first, confirm attendance with a QR scan',
            'attend'   => 'Registering on the event day marks the person Attended',
        ];
    }

    function ev_registration_mode(array $event): string
    {
        $mode = (string)($event['registration_mode'] ?? '');
        return array_key_exists($mode, ev_registration_modes()) ? $mode : 'register';
    }

    function ev_attendance_confirm_options(): array
    {
        return [
            'entry' => 'On entry: the QR scan at the entrance confirms attendance',
            'exit'  => 'At the end: scan the event QR code again before leaving',
        ];
    }

    function ev_attendance_confirm(array $event): string
    {
        $when = (string)($event['attendance_confirm'] ?? '');
        return array_key_exists($when, ev_attendance_confirm_options()) ? $when : 'entry';
    }

    /*
    | Attendance form layout. 'ysa' (YSA-Create) asks: Name, Name of your
    | Company/Organisation, Name of the company you are planning to start,
    | Gender, Phone, Email, Disability (Yes/No), Refugee (Yes/No), Signature,
    | and the attendance lists / reports use those columns. '' = automatic:
    | YSA when the event, its project or its program is named YSA.
    */
    function ev_attendance_layouts(): array
    {
        return [
            ''         => 'Automatic (YSA-Create layout for YSA projects / programs)',
            'standard' => 'Standard',
            'ysa'      => 'YSA-Create',
        ];
    }

    function ev_clean_attendance_layout(?string $layout): string
    {
        $layout = (string)$layout;
        return in_array($layout, ['standard', 'ysa'], true) ? $layout : '';
    }

    /** True when a name refers to YSA (e.g. "YSA-Create", "YSA Cohort One"). */
    function ev_is_ysa_name(?string $name): bool
    {
        return (bool)preg_match('/(?<![a-z])ysa(?![a-z])/i', (string)$name);
    }

    /**
     * 'ysa' or 'standard' for an event. Pass project_name / program_name in
     * $event when known; otherwise they are looked up when the setting is automatic.
     */
    function ev_attendance_layout(array $event, ?mysqli $conn = null): string
    {
        $set = ev_clean_attendance_layout($event['attendance_layout'] ?? '');
        if ($set !== '') {
            return $set;
        }
        $names = [(string)($event['event_title'] ?? ''), (string)($event['project_name'] ?? ''), (string)($event['program_name'] ?? '')];
        if ($conn !== null && !array_key_exists('project_name', $event) && !array_key_exists('program_name', $event)) {
            try {
                if (!empty($event['project_id'])) {
                    $names[] = (string)($conn->query('SELECT project_name FROM projects WHERE project_id = ' . (int)$event['project_id'])->fetch_assoc()['project_name'] ?? '');
                }
                if (!empty($event['program_id'])) {
                    $names[] = (string)($conn->query('SELECT program_name FROM programs WHERE id = ' . (int)$event['program_id'])->fetch_assoc()['program_name'] ?? '');
                }
            } catch (Throwable $e) {
                error_log('event-links: layout lookup failed: ' . $e->getMessage());
            }
        }
        foreach ($names as $name) {
            if (ev_is_ysa_name($name)) {
                return 'ysa';
            }
        }
        return 'standard';
    }

    /** Save the registration settings posted with the event form. */
    function ev_save_registration_settings(mysqli $conn, int $eventId, array $post): void
    {
        if (ev_has_column($conn, 'hub_events', 'attendance_layout') && array_key_exists('attendance_layout', $post)) {
            $layout = ev_clean_attendance_layout(is_string($post['attendance_layout']) ? $post['attendance_layout'] : '');
            $layout = $layout === '' ? null : $layout;
            $stmt = $conn->prepare('UPDATE hub_events SET attendance_layout = ? WHERE event_id = ?');
            if ($stmt) {
                $stmt->bind_param('si', $layout, $eventId);
                $stmt->execute();
                $stmt->close();
            }
        }
        if (!ev_has_column($conn, 'hub_events', 'registration_audience')
            || !ev_has_column($conn, 'hub_events', 'registration_mode')
            || !ev_has_column($conn, 'hub_events', 'attendance_confirm')) {
            return;
        }
        $audience = ev_clean_audience($post['registration_audience'] ?? []);
        $audience = $audience === '' ? null : $audience;
        $mode = ev_registration_mode(['registration_mode' => (string)($post['registration_mode'] ?? '')]);
        $confirm = ev_attendance_confirm(['attendance_confirm' => (string)($post['attendance_confirm'] ?? '')]);

        $stmt = $conn->prepare("UPDATE hub_events SET registration_audience = ?, registration_mode = ?, attendance_confirm = ? WHERE event_id = ?");
        if ($stmt) {
            $stmt->bind_param('sssi', $audience, $mode, $confirm, $eventId);
            $stmt->execute();
            $stmt->close();
        }
    }

    function ev_set_meeting_link(mysqli $conn, int $eventId, ?string $link): void
    {
        if (!ev_has_column($conn, 'hub_events', 'meeting_link')) {
            return;
        }
        $link = ($link === null || $link === '') ? null : $link;
        $stmt = $conn->prepare("UPDATE hub_events SET meeting_link = ? WHERE event_id = ?");
        if ($stmt) {
            $stmt->bind_param('si', $link, $eventId);
            $stmt->execute();
            $stmt->close();
        }
    }
}

if (!function_exists('ev_genders')) {
    /** Gender options on the registration form. */
    function ev_genders(): array
    {
        return ['Male', 'Female', 'Other'];
    }
}

if (!function_exists('ev_signature_methods')) {
    /** How a participant drew their signature (from the browser's pointer type). */
    function ev_signature_methods(): array
    {
        return ['touch' => 'Finger', 'pen' => 'Pen / stylus', 'mouse' => 'Mouse'];
    }

    function ev_signature_method_label(?string $method): string
    {
        return ev_signature_methods()[(string)$method] ?? 'Drawn';
    }

    /**
     * Validate a canvas PNG data URL and store it under
     * uploads/event_signatures/{eventId}/. Staff-only through download-file.php.
     *
     * Returns the stored path ("uploads/event_signatures/12/sig_....png"),
     * '' when nothing was drawn, or null when the data is not a valid PNG
     * or could not be written.
     */
    function ev_save_signature(string $dataUrl, int $eventId): ?string
    {
        $dataUrl = trim($dataUrl);
        if ($dataUrl === '') {
            return '';
        }
        if (!preg_match('#^data:image/png;base64,([A-Za-z0-9+/=\s]+)$#', $dataUrl, $m)) {
            return null;
        }

        $png = base64_decode(str_replace([' ', "\r", "\n"], ['+', '', ''], $m[1]), true);
        if (
            $png === false
            || strlen($png) > 1024 * 1024
            || substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n"
        ) {
            return null;
        }
        $size = @getimagesizefromstring($png);
        if ($size === false || ($size[2] ?? 0) !== IMAGETYPE_PNG || $size[0] > 4000 || $size[1] > 2000) {
            return null;
        }

        $relativeDir = 'uploads/event_signatures/' . max(0, $eventId) . '/';
        $absoluteDir = dirname(__DIR__) . '/' . $relativeDir;
        if (!is_dir($absoluteDir) && !@mkdir($absoluteDir, 0755, true) && !is_dir($absoluteDir)) {
            error_log('event-links: cannot create ' . $absoluteDir);
            return null;
        }

        $name = 'sig_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.png';
        if (@file_put_contents($absoluteDir . $name, $png) === false) {
            error_log('event-links: cannot write signature ' . $absoluteDir . $name);
            return null;
        }

        return $relativeDir . $name;
    }

    /** Inline data URI of a stored signature (for PDFs); '' if missing. */
    function ev_signature_data_uri(?string $stored): string
    {
        $relative = function_exists('ims_upload_relative') ? ims_upload_relative((string)$stored) : null;
        if ($relative === null || strpos($relative, 'event_signatures/') !== 0) {
            return '';
        }
        $base = realpath(dirname(__DIR__) . '/uploads');
        $path = $base !== false ? realpath($base . '/' . $relative) : false;
        if ($path === false || strpos($path, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) {
            return '';
        }
        $png = @file_get_contents($path);
        return $png === false ? '' : 'data:image/png;base64,' . base64_encode($png);
    }
}

/*
|--------------------------------------------------------------------------
| Scan-again attendance confirmation
|--------------------------------------------------------------------------
| Registering through the event QR code is not attendance. At the end of the
| event the participant scans the same QR code again: the registration page
| recognises them (a signed cookie set when they registered, or the email
| they registered with) and records the attendance.
*/
if (!function_exists('ev_confirm_window')) {
    /** Minutes before the end time at which "scan again" confirmation opens. */
    if (!defined('EV_CONFIRM_OPENS_BEFORE_END')) {
        define('EV_CONFIRM_OPENS_BEFORE_END', 30);
    }

    /** Minutes before the start time at which entry confirmation opens. */
    if (!defined('EV_CONFIRM_OPENS_BEFORE_START')) {
        define('EV_CONFIRM_OPENS_BEFORE_START', 60);
    }

    /**
     * [opensAt, closesAt] timestamps for confirming attendance on $day.
     * On entry (the default): from 60 minutes before the start time (from
     * midnight when no start time is set) until the day ends.
     * At the end: from 30 minutes before the end time (or from the start time
     * when no end time is set, or from midnight when neither is).
     */
    function ev_confirm_window(array $event, string $day): array
    {
        $end = trim((string)($event['end_time'] ?? ''));
        $start = trim((string)($event['start_time'] ?? ''));
        $dayStart = (int)strtotime($day . ' 00:00:00');
        $opensAt = $dayStart;

        if (ev_attendance_confirm($event) === 'entry') {
            if ($start !== '' && ($s = strtotime($day . ' ' . $start)) !== false) {
                $opensAt = max($dayStart, $s - EV_CONFIRM_OPENS_BEFORE_START * 60);
            }
            return [$opensAt, $dayStart + 86399];
        }

        if ($end !== '' && ($t = strtotime($day . ' ' . $end)) !== false) {
            $opensAt = $t - EV_CONFIRM_OPENS_BEFORE_END * 60;
            if ($start !== '' && ($s = strtotime($day . ' ' . $start)) !== false) {
                $opensAt = max($opensAt, $s); // short events: never before the start
            }
        } elseif ($start !== '' && ($t = strtotime($day . ' ' . $start)) !== false) {
            $opensAt = $t;
        }

        return [$opensAt, $dayStart + 86399];
    }

    function ev_confirm_cookie_name(int $eventId): string
    {
        return 'ims_evreg_' . $eventId;
    }

    /** Remember on this device who registered, so a second scan can confirm. */
    function ev_set_confirm_cookie(int $registrationId, int $eventId): void
    {
        if (headers_sent() || !function_exists('ims_event_checkin_signature')) {
            return;
        }
        $value = $registrationId . '.' . $eventId . '.' . ims_event_checkin_signature($registrationId, $eventId);
        setcookie(ev_confirm_cookie_name($eventId), $value, [
            'expires' => time() + 14 * 86400,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[ev_confirm_cookie_name($eventId)] = $value;
    }

    /** Registration id from this device's cookie for the event, or 0. */
    function ev_confirm_cookie_registration(int $eventId): int
    {
        $raw = (string)($_COOKIE[ev_confirm_cookie_name($eventId)] ?? '');
        if (!function_exists('ims_event_checkin_signature')
            || !preg_match('/^(\d+)\.(\d+)\.([a-f0-9]{32})$/', $raw, $m)
            || (int)$m[2] !== $eventId
            || !hash_equals(ims_event_checkin_signature((int)$m[1], $eventId), $m[3])) {
            return 0;
        }
        return (int)$m[1];
    }

    /** One registration for the event day, by id or by email. */
    function ev_find_day_registration(mysqli $conn, int $eventId, string $day, int $registrationId = 0, string $email = ''): ?array
    {
        if ($registrationId > 0) {
            $stmt = $conn->prepare("SELECT * FROM event_registrations WHERE registration_id = ? AND event_id = ? AND attendance_date = ? LIMIT 1");
            $stmt->bind_param('iis', $registrationId, $eventId, $day);
        } elseif ($email !== '') {
            $stmt = $conn->prepare("SELECT * FROM event_registrations WHERE event_id = ? AND attendance_date = ? AND email = ? ORDER BY registration_id DESC LIMIT 1");
            $stmt->bind_param('iss', $eventId, $day, $email);
        } else {
            return null;
        }
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        return $row;
    }

    /** True once the attendance has been recorded (scan, check-in or staff). */
    function ev_attendance_recorded(array $reg): bool
    {
        // A check-in with the emailed QR code is arrival only, not attendance.
        return !empty($reg['attendance_confirmed_at'])
            || ($reg['registration_status'] ?? '') === 'Attended';
    }

    /**
     * Record attendance (QR scan, or registering in "attend" mode) and
     * refresh the event count. $arrived also records the arrival time, for
     * confirmations made at the entrance.
     */
    function ev_confirm_attendance(mysqli $conn, int $registrationId, int $eventId, bool $arrived = false): bool
    {
        $hasCol = ev_has_column($conn, 'event_registrations', 'attendance_confirmed_at');
        $stmt = $conn->prepare("
            UPDATE event_registrations
            SET registration_status = 'Attended'"
                . ($hasCol ? ", attendance_confirmed_at = COALESCE(attendance_confirmed_at, NOW())" : "")
                . ($arrived ? ", attendance_status = 'Checked In', check_in_time = COALESCE(check_in_time, NOW())" : "") . "
            WHERE registration_id = ? AND event_id = ? AND registration_status <> 'Cancelled'
        ");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('ii', $registrationId, $eventId);
        $ok = $stmt->execute() && $stmt->affected_rows >= 0;
        $stmt->close();

        $count = $conn->prepare("
            UPDATE hub_events
            SET actual_participants = (SELECT COUNT(*) FROM event_registrations WHERE event_id = ? AND registration_status = 'Attended')
            WHERE event_id = ?
        ");
        if ($count) {
            $count->bind_param('ii', $eventId, $eventId);
            $count->execute();
            $count->close();
        }

        return $ok;
    }
}

if (!function_exists('ev_staff_profile')) {
    /** Roles that are never staff on the event registration form. */
    function ev_non_staff_roles(): array
    {
        return ['Member', 'Applicant', 'Donor/Partner', 'Reviewer'];
    }

    /**
     * An active staff member's details for event registration: name, email,
     * phone, designation and gender. The HR profile (employee_directory) is
     * preferred, falling back to the user account. Null when not staff.
     */
    function ev_staff_profile(mysqli $conn, int $userId): ?array
    {
        $rows = ev_staff_profiles($conn, '', $userId);
        return $rows[0] ?? null;
    }

    /**
     * Active staff matching a name (partial) or email (exact), or one user
     * when $userId is given. Max 10 rows.
     */
    function ev_staff_profiles(mysqli $conn, string $q, int $userId = 0): array
    {
        static $hasDirectory = null;
        if ($hasDirectory === null) {
            try {
                $res = $conn->query("SHOW TABLES LIKE 'employee_directory'");
                $hasDirectory = $res && $res->num_rows > 0;
            } catch (Throwable $e) {
                $hasDirectory = false;
            }
        }

        $roles = ev_non_staff_roles();
        $rolePh = implode(',', array_fill(0, count($roles), '?'));
        $select = $hasDirectory
            ? "u.user_id, u.full_name, u.role, COALESCE(u.email, '') AS user_email, COALESCE(u.phone, '') AS user_phone,
               COALESCE(ed.company_email, '') AS work_email, COALESCE(ed.phone, '') AS work_phone,
               COALESCE(ed.job_title, '') AS job_title, COALESCE(ed.gender, '') AS gender"
            : "u.user_id, u.full_name, u.role, COALESCE(u.email, '') AS user_email, COALESCE(u.phone, '') AS user_phone,
               '' AS work_email, '' AS work_phone, '' AS job_title, '' AS gender";
        $join = $hasDirectory
            ? 'LEFT JOIN employee_directory ed ON ed.employee_id = (SELECT MAX(e2.employee_id) FROM employee_directory e2 WHERE e2.user_id = u.user_id)'
            : '';

        $where = "u.is_active = 1 AND u.role NOT IN ({$rolePh})";
        $types = str_repeat('s', count($roles));
        $params = $roles;
        if ($userId > 0) {
            $where .= ' AND u.user_id = ?';
            $types .= 'i';
            $params[] = $userId;
        } else {
            $like = '%' . addcslashes($q, '%_') . '%';
            $where .= $hasDirectory
                ? ' AND (u.full_name LIKE ? OR ed.full_name LIKE ? OR u.email = ? OR ed.company_email = ?)'
                : ' AND (u.full_name LIKE ? OR u.full_name LIKE ? OR u.email = ? OR u.email = ?)';
            $types .= 'ssss';
            array_push($params, $like, $like, $q, $q);
        }

        $stmt = $conn->prepare("SELECT {$select} FROM users u {$join} WHERE {$where} ORDER BY u.full_name ASC LIMIT 10");
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $out = [];
        foreach ($rows as $r) {
            $gender = ucfirst(strtolower(trim((string)$r['gender'])));
            $out[] = [
                'user_id'     => (int)$r['user_id'],
                'name'        => trim((string)$r['full_name']),
                'role'        => trim((string)$r['role']),
                'email'       => trim((string)($r['work_email'] !== '' ? $r['work_email'] : $r['user_email'])),
                'phone'       => trim((string)($r['work_phone'] !== '' ? $r['work_phone'] : $r['user_phone'])),
                'designation' => trim((string)($r['job_title'] !== '' ? $r['job_title'] : $r['role'])),
                'gender'      => in_array($gender, ev_genders(), true) ? $gender : '',
            ];
        }
        return $out;
    }

    /** "jo***@witu.org": enough to recognise, not enough to harvest. */
    function ev_mask_email(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false || $at < 1) {
            return '';
        }
        return mb_substr($email, 0, min(2, $at)) . '***' . substr($email, $at);
    }

    /** "*** *** 790": last three digits only. */
    function ev_mask_phone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone);
        return strlen((string)$digits) >= 3 ? '*** *** ' . substr((string)$digits, -3) : '';
    }
}

if (!function_exists('ev_member_people')) {
    /**
     * People who can register as Members: each member's own account holder
     * (team_id 0) and, when the hub team table exists, that member company's
     * active team members. Matches a person or company name (partial) or a
     * membership number / email (exact). Or one person when $memberId (and
     * $teamId) are given. Rows: member_id, team_id, name, organization,
     * email, phone, designation, member_type, membership_number. Max 10.
     */
    function ev_member_people(mysqli $conn, string $q, int $memberId = 0, int $teamId = 0): array
    {
        static $hasTeams = null;
        if ($hasTeams === null) {
            try {
                $res = $conn->query("SHOW TABLES LIKE 'hub_team_members'");
                $hasTeams = $res && $res->num_rows > 0;
            } catch (Throwable $e) {
                $hasTeams = false;
            }
        }

        $one = $memberId > 0;
        $like = '%' . addcslashes($q, '%_') . '%';
        $out = [];

        // Account holders (the member themselves).
        if (!$one || $teamId <= 0) {
            $sql = "SELECT m.member_id, COALESCE(u.full_name, '') AS full_name, COALESCE(m.company_name, '') AS company_name,
                           COALESCE(u.email, '') AS email, COALESCE(NULLIF(u.phone, ''), m.emergency_contact, '') AS phone,
                           COALESCE(m.member_type, '') AS member_type, COALESCE(m.membership_number, '') AS membership_number
                      FROM members m
                      LEFT JOIN users u ON u.user_id = m.user_id
                     WHERE " . ($one
                        ? 'm.member_id = ?'
                        : '(u.full_name LIKE ? OR m.company_name LIKE ? OR m.membership_number = ? OR u.email = ?)')
                . ' ORDER BY u.full_name ASC, m.company_name ASC LIMIT 10';
            $stmt = $conn->prepare($sql);
            if ($stmt) {
                if ($one) {
                    $stmt->bind_param('i', $memberId);
                } else {
                    $stmt->bind_param('ssss', $like, $like, $q, $q);
                }
                $stmt->execute();
                foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
                    $name = trim((string)$r['full_name']);
                    $company = trim((string)$r['company_name']);
                    $out[] = [
                        'member_id'         => (int)$r['member_id'],
                        'team_id'           => 0,
                        'name'              => $name !== '' ? $name : $company,
                        'organization'      => $company,
                        'email'             => trim((string)$r['email']),
                        'phone'             => trim((string)$r['phone']),
                        'designation'       => '',
                        'member_type'       => trim((string)$r['member_type']),
                        'membership_number' => trim((string)$r['membership_number']),
                    ];
                }
                $stmt->close();
            }
        }

        // Team members of member companies.
        if ($hasTeams && (!$one || $teamId > 0) && count($out) < 10) {
            $sql = "SELECT t.team_member_id, m.member_id, t.full_name, COALESCE(m.company_name, '') AS company_name,
                           COALESCE(t.email, '') AS email, COALESCE(t.phone, '') AS phone, COALESCE(t.job_title, '') AS job_title,
                           COALESCE(m.member_type, '') AS member_type, COALESCE(m.membership_number, '') AS membership_number
                      FROM hub_team_members t
                      JOIN members m ON m.member_id = t.member_id
                     WHERE t.status = 'Active' AND " . ($one
                        ? 't.team_member_id = ? AND t.member_id = ?'
                        : '(t.full_name LIKE ? OR m.company_name LIKE ? OR m.membership_number = ? OR t.email = ?)')
                . ' ORDER BY t.full_name ASC LIMIT ' . (10 - count($out));
            $stmt = $conn->prepare($sql);
            if ($stmt) {
                if ($one) {
                    $stmt->bind_param('ii', $teamId, $memberId);
                } else {
                    $stmt->bind_param('ssss', $like, $like, $q, $q);
                }
                $stmt->execute();
                foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
                    $out[] = [
                        'member_id'         => (int)$r['member_id'],
                        'team_id'           => (int)$r['team_member_id'],
                        'name'              => trim((string)$r['full_name']),
                        'organization'      => trim((string)$r['company_name']),
                        'email'             => trim((string)$r['email']),
                        'phone'             => trim((string)$r['phone']),
                        'designation'       => trim((string)$r['job_title']),
                        'member_type'       => trim((string)$r['member_type']),
                        'membership_number' => trim((string)$r['membership_number']),
                    ];
                }
                $stmt->close();
            }
        }

        return $out;
    }
}

if (!function_exists('ev_participant_people')) {
    /**
     * Participants (beneficiaries) matching a name (partial) or email / phone
     * (exact), or one by $beneficiaryId. Rows: beneficiary_id, name, email,
     * phone, designation (occupation), gender, district. Max 10.
     */
    function ev_participant_people(mysqli $conn, string $q, int $beneficiaryId = 0): array
    {
        $one = $beneficiaryId > 0;
        $like = '%' . addcslashes($q, '%_') . '%';
        $stmt = $conn->prepare(
            "SELECT beneficiary_id, CONCAT_WS(' ', first_name, last_name) AS full_name,
                    COALESCE(email, '') AS email, COALESCE(phone, '') AS phone,
                    COALESCE(occupation, '') AS occupation, COALESCE(gender, '') AS gender,
                    COALESCE(district, '') AS district
               FROM beneficiaries
              WHERE " . ($one
                ? 'beneficiary_id = ?'
                : "(CONCAT_WS(' ', first_name, last_name) LIKE ? OR CONCAT_WS(' ', last_name, first_name) LIKE ? OR email = ? OR phone = ?)")
            . ' ORDER BY first_name ASC, last_name ASC LIMIT 10'
        );
        if (!$stmt) {
            return [];
        }
        if ($one) {
            $stmt->bind_param('i', $beneficiaryId);
        } else {
            $stmt->bind_param('ssss', $like, $like, $q, $q);
        }
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $out = [];
        foreach ($rows as $r) {
            $gender = trim((string)$r['gender']);
            $out[] = [
                'beneficiary_id' => (int)$r['beneficiary_id'],
                'name'           => trim((string)$r['full_name']),
                'email'          => trim((string)$r['email']),
                'phone'          => trim((string)$r['phone']),
                'designation'    => trim((string)$r['occupation']),
                'gender'         => in_array($gender, ev_genders(), true) ? $gender : '',
                'district'       => trim((string)$r['district']),
            ];
        }
        return $out;
    }
}
