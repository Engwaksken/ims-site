<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/mail-function.php';
require_once __DIR__ . '/includes/event-links.php';

$pwdColumns = ev_links_ensure_schema($conn) || ev_has_column($conn, 'event_registrations', 'is_pwd');
$sigColumns = ev_has_column($conn, 'event_registrations', 'signature_path')
    && ev_has_column($conn, 'event_registrations', 'signature_method')
    && ev_has_column($conn, 'event_registrations', 'signed_at');
$dgColumns = ev_has_column($conn, 'event_registrations', 'designation')
    && ev_has_column($conn, 'event_registrations', 'gender');
$refugeeColumn = ev_has_column($conn, 'event_registrations', 'is_refugee');
$districtColumn = ev_has_column($conn, 'event_registrations', 'district');
$userIdColumn = ev_has_column($conn, 'event_registrations', 'user_id');

if (!function_exists('e')) {
    function e($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}

$token = trim((string)($_GET['token'] ?? ''));
$event_id = 0;

if ($token !== '') {
    $decoded = base64_decode($token, true);
    if ($decoded !== false && preg_match('/^eid=(\d+)$/', $decoded, $m)) {
        $event_id = (int)$m[1];
    }
}

if ($event_id <= 0) {
    ims_render_error_page(404, 'This registration link is not valid', 'The link is incomplete or has been changed. Please ask the organiser for a new one.');
    exit;
}

$stmt = $conn->prepare("SELECT * FROM hub_events WHERE event_id = ? LIMIT 1");
$stmt->bind_param("i", $event_id);
$stmt->execute();
$event = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$event) {
    ims_render_error_page(404, 'Event not found', 'This event does not exist or has been removed. Please ask the organiser for a new link.');
    exit;
}

$eventTitle  = trim((string)($event['event_title'] ?? 'Event'));
$eventDate   = trim((string)($event['event_date'] ?? ''));
$startTime   = trim((string)($event['start_time'] ?? ''));
$endTime     = trim((string)($event['end_time'] ?? ''));
$venue       = trim((string)($event['venue'] ?? ''));
$organizer   = trim((string)($event['organizer'] ?? ''));
$eventStatus = trim((string)($event['event_status'] ?? 'Active'));

if (strcasecmp($eventStatus, 'Cancelled') === 0) {
    ims_render_error_page(410, 'This event has been cancelled', 'Registration is closed. Please contact the organiser if you have questions.');
    exit;
}

/* =========================
   Registration settings (set on the event form)
========================= */
$audienceKeys = ev_event_audience($event);
$audienceLabel = ev_audience_label($event);
$audienceRestricted = $audienceLabel !== 'Everyone';
$recordTypeByAudience = ev_audience_record_types();
$allowedRecordTypes = array_values(array_map(static fn($k) => $recordTypeByAudience[$k], $audienceKeys));
$registrationMode = ev_registration_mode($event);    // 'register' | 'attend'
$confirmWhen = ev_attendance_confirm($event);        // 'entry' | 'exit'
// YSA-Create layout: no designation; asks the company they plan to start; phone required.
$isYsa = ev_attendance_layout($event, $conn) === 'ysa';
$plannedColumn = ev_has_column($conn, 'event_registrations', 'planned_company');

/* =========================
   Get Multiple Event Days
========================= */
$eventDays = [];

if (!empty($event['event_days'])) {
    $decodedDays = json_decode((string)$event['event_days'], true);

    if (is_array($decodedDays)) {
        foreach ($decodedDays as $day) {
            $day = trim((string)$day);

            if ($day !== '' && strtotime($day)) {
                $eventDays[] = date('Y-m-d', strtotime($day));
            }
        }
    }
}

if (empty($eventDays) && $eventDate !== '' && strtotime($eventDate)) {
    $eventDays[] = date('Y-m-d', strtotime($eventDate));
}

$eventDays = array_values(array_unique($eventDays));
sort($eventDays);

if (empty($eventDays)) {
    ims_render_error_page(410, 'No event day to register for', 'No valid event day was found for this event. Please contact the organiser.');
    exit;
}

/* =========================
   Smart Auto Registration Date
   Uses today or next upcoming date
========================= */
$today = date('Y-m-d');
$selectedEventDate = '';

foreach ($eventDays as $day) {
    if ($day >= $today) {
        $selectedEventDate = $day;
        break;
    }
}

if ($selectedEventDate === '') {
    ims_render_error_page(410, 'Registration has closed', 'Registration for this event has closed.');
    exit;
}

$success = false;
$error   = '';

/* =========================
   Scan-again attendance confirmation
   Registering is not attendance: at the end of the event the participant
   scans the same QR code again. This device is recognised by a signed
   cookie set at registration; on another device they enter their email.
========================= */
[$confirmOpensAt, $confirmClosesAt] = ev_confirm_window($event, $selectedEventDate);
$now = time();
$confirmOpen = $selectedEventDate === $today && $now >= $confirmOpensAt && $now <= $confirmClosesAt;
$confirmAtEntry = $confirmWhen === 'entry';
// Registering on the day in "attend" mode records attendance at once (from
// the entry window, whatever the confirmation setting).
[$signInOpensAt, $signInClosesAt] = ev_confirm_window(['attendance_confirm' => 'entry'] + $event, $selectedEventDate);
$registerMarksAttended = $registrationMode === 'attend'
    && $selectedEventDate === $today && $now >= $signInOpensAt && $now <= $signInClosesAt;

/** When and how to confirm attendance, for the messages below. */
$confirmHowText = static function () use ($confirmAtEntry, $confirmOpensAt, $startTime, $endTime): string {
    if ($confirmAtEntry) {
        return 'When you arrive on the event day, scan this event QR code again at the entrance'
            . ' (or show the QR code from your confirmation email) to confirm your attendance'
            . ($startTime !== '' ? ' (from ' . date('h:i A', $confirmOpensAt) . ')' : '') . '.';
    }
    return 'At the end of the event, scan the same QR code again to confirm that you attended'
        . ($endTime !== '' ? ' (from ' . date('h:i A', $confirmOpensAt) . ')' : '') . '.';
};
$confirmReg = null;          // registration shown on the confirmation card
$confirmDone = false;        // attendance recorded by this request
$confirmNotice = '';
$confirmLookupError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_attendance'])) {
    $lookupEmail = trim((string)($_POST['lookup_email'] ?? ''));
    $cookieRid = $lookupEmail === '' ? ev_confirm_cookie_registration($event_id) : 0;
    $found = ev_find_day_registration($conn, $event_id, $selectedEventDate, $cookieRid, $lookupEmail);

    if (!$found || ($found['registration_status'] ?? '') === 'Cancelled') {
        $confirmLookupError = $lookupEmail !== ''
            ? 'We could not find a registration with that email for ' . date('l, d F Y', strtotime($selectedEventDate)) . '. If you have not registered yet, please register below.'
            : 'We could not find your registration on this device. Enter the email you registered with.';
    } else {
        $confirmReg = $found;
        ev_set_confirm_cookie((int)$found['registration_id'], $event_id);

        if (!ev_attendance_recorded($found) && $confirmOpen) {
            if (ev_confirm_attendance($conn, (int)$found['registration_id'], $event_id, $confirmAtEntry)) {
                $confirmDone = true;
                $confirmReg = ev_find_day_registration($conn, $event_id, $selectedEventDate, (int)$found['registration_id']) ?: $found;
            } else {
                $confirmNotice = 'Your attendance could not be saved. Please try again or ask the organisers.';
            }
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] !== 'POST' && !isset($_GET['new'])) {
    // Second scan on the same device: show the confirmation card.
    $cookieRid = ev_confirm_cookie_registration($event_id);
    if ($cookieRid > 0) {
        $found = ev_find_day_registration($conn, $event_id, $selectedEventDate, $cookieRid);
        if ($found && ($found['registration_status'] ?? '') !== 'Cancelled') {
            $confirmReg = $found;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register'])) {
    $record_type = trim((string)($_POST['record_type'] ?? 'Guest'));

    $member_id = null;
    $beneficiary_id = null;

    $member_team_id = 0;
    if ($record_type === 'Member') {
        $tmp = (int)($_POST['member_id'] ?? 0);
        $member_id = $tmp > 0 ? $tmp : null;
        $member_team_id = $member_id ? max(0, (int)($_POST['member_team_id'] ?? 0)) : 0;
    }

    if ($record_type === 'Beneficiary') {
        $tmp = (int)($_POST['beneficiary_id'] ?? 0);
        $beneficiary_id = $tmp > 0 ? $tmp : null;
    }

    $staff_user_id = $record_type === 'Staff' ? (int)($_POST['staff_user_id'] ?? 0) : 0;

    /*
      Do not trust posted date blindly.
      Force attendance date to the smart selected date.
    */
    $attendanceDate = $selectedEventDate;

    $attendee_name = trim((string)($_POST['attendee_name'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $phone = trim((string)($_POST['phone'] ?? ''));
    $organization = trim((string)($_POST['organization'] ?? ''));
    $planned_company = $isYsa && $plannedColumn ? mb_substr(trim((string)($_POST['planned_company'] ?? '')), 0, 255) : '';
    $special_requirements = trim((string)($_POST['special_requirements'] ?? ''));
    $designation = mb_substr(trim((string)($_POST['designation'] ?? '')), 0, 150);
    $gender = trim((string)($_POST['gender'] ?? ''));
    if (!in_array($gender, ev_genders(), true)) {
        $gender = '';
    }

    // Disability (PWD) status and photo consent.
    $is_pwd = !empty($_POST['is_pwd']) ? 1 : 0;
    $pwd_type = $is_pwd ? trim((string)($_POST['pwd_type'] ?? '')) : '';
    if (!in_array($pwd_type, ev_pwd_types(), true)) {
        $pwd_type = '';
    }
    if ($pwd_type === 'Other') {
        $pwd_other = trim((string)($_POST['pwd_type_other'] ?? ''));
        if ($pwd_other !== '') {
            $pwd_type = substr('Other: ' . $pwd_other, 0, 100);
        }
    }
    $photo_consent = !empty($_POST['photo_consent']) ? 1 : 0;
    $is_refugee = ev_yes_no($_POST['is_refugee'] ?? '');
    $district = is_string($_POST['district'] ?? null) ? mb_substr(trim($_POST['district']), 0, 100) : '';

    // Required hand-drawn signature (finger, stylus or mouse on the pad).
    $signature_data = $sigColumns ? (string)($_POST['signature_data'] ?? '') : '';
    $signature_method = (string)($_POST['signature_method'] ?? '');
    if (!array_key_exists($signature_method, ev_signature_methods())) {
        $signature_method = '';
    }
    $signature_path = '';

    // Staff picked from the lookup: fill anything left blank from their HR
    // profile / account (the browser only ever sees masked email and phone).
    if ($staff_user_id > 0) {
        $staffProfile = ev_staff_profile($conn, $staff_user_id);
        if ($staffProfile) {
            if ($attendee_name === '') $attendee_name = $staffProfile['name'];
            if ($email === '') $email = $staffProfile['email'];
            if ($phone === '') $phone = $staffProfile['phone'];
            if ($designation === '') $designation = mb_substr($staffProfile['designation'], 0, 150);
            if ($gender === '') $gender = $staffProfile['gender'];
            if ($organization === '') $organization = ims_brand_name();
        } else {
            $staff_user_id = 0;
        }
    }

    // Member (account holder or team member) picked from the lookup: fill
    // anything left blank from their record (the browser only sees masked
    // email and phone).
    if ($member_id) {
        $memberPerson = ev_member_people($conn, '', (int)$member_id, $member_team_id)[0] ?? null;
        if ($memberPerson) {
            if ($attendee_name === '') $attendee_name = $memberPerson['name'];
            if ($email === '') $email = $memberPerson['email'];
            if ($phone === '') $phone = $memberPerson['phone'];
            if ($designation === '') $designation = mb_substr($memberPerson['designation'], 0, 150);
            if ($organization === '') $organization = $memberPerson['organization'];
        } else {
            $member_id = null;
        }
    }

    // Participant picked from the lookup: fill anything left blank from
    // their record (the browser only sees masked email and phone).
    if ($beneficiary_id) {
        $participant = ev_participant_people($conn, '', (int)$beneficiary_id)[0] ?? null;
        if ($participant) {
            if ($attendee_name === '') $attendee_name = $participant['name'];
            if ($email === '') $email = $participant['email'];
            if ($phone === '') $phone = $participant['phone'];
            if ($designation === '') $designation = mb_substr($participant['designation'], 0, 150);
            if ($gender === '') $gender = $participant['gender'];
            if ($district === '') $district = mb_substr($participant['district'], 0, 100);
        } else {
            $beneficiary_id = null;
        }
    }

    /*
      Who may register (event setting). When guests are not allowed, staff
      and members must match an IMS record: the one picked from the search,
      or the email they entered.
    */
    $audienceError = '';
    $guestsAllowed = in_array('Guest', $allowedRecordTypes, true);
    if (!in_array($record_type, $allowedRecordTypes, true)) {
        $audienceError = 'Registration for this event is open to ' . $audienceLabel . ' only.';
    } elseif (!$guestsAllowed && $record_type === 'Staff') {
        $staffMatch = $staff_user_id > 0 || ($email !== '' && ev_staff_profiles($conn, $email));
        if (!$staffMatch) {
            $audienceError = 'This event is for ' . $audienceLabel . ' only. Pick your name from the staff search, or use your work email.';
        }
    } elseif (!$guestsAllowed && $record_type === 'Member') {
        // The person picked from the search, or an exact email match (a
        // name/company match on the typed email does not count).
        $memberMatch = $member_id ? [(int)$member_id] : [];
        if (!$memberMatch && $email !== '') {
            foreach (ev_member_people($conn, $email) as $candidate) {
                if (strcasecmp($candidate['email'], $email) === 0) {
                    $memberMatch = [$candidate['member_id']];
                    break;
                }
            }
        }
        if (!$memberMatch) {
            $audienceError = 'This event is for ' . $audienceLabel . ' only. Search your name and pick it, or use the email on your membership.';
        } else {
            $member_id = (int)$memberMatch[0];
        }
    }

    $registration_status = 'Registered';
    $attendance_status = 'Pending';
    $payment_status = 'Pending';
    $payment_reference = '';

    if ($attendanceDate === '' || !in_array($attendanceDate, $eventDays, true)) {
        $error = 'Invalid event day.';
    } elseif ($audienceError !== '') {
        $error = $audienceError;
    } elseif ($attendee_name === '') {
        $error = 'Full name is required.';
    } elseif ($email === '') {
        $error = 'Email address is required.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif ($dgColumns && $gender === '') {
        $error = 'Please select your gender.';
    } elseif ($is_pwd && $pwd_type === '') {
        $error = 'Please select the type of disability.';
    }

    if ($error === '') {
        $dup = $conn->prepare("
            SELECT *
            FROM event_registrations
            WHERE event_id = ?
              AND email = ?
              AND attendance_date = ?
            LIMIT 1
        ");
        $dup->bind_param("iss", $event_id, $email, $attendanceDate);
        $dup->execute();
        $exists = $dup->get_result()->fetch_assoc();
        $dup->close();

        if ($exists) {
            $error = 'You already registered for this event day using this email.';
            // Scanning again to register = coming back to confirm attendance.
            if (($exists['registration_status'] ?? '') !== 'Cancelled') {
                $confirmReg = $exists;
                $confirmNotice = 'You are already registered for this day.';
                ev_set_confirm_cookie((int)$exists['registration_id'], $event_id);
            }
        }
    }

    // Checked after the lookup above, so someone already registered who comes
    // back to confirm attendance is not asked for these again.
    if ($error === '') {
        if ($organization === '') {
            $error = $isYsa
                ? 'Name of your company / organisation is required. If you have none, write "None".'
                : 'Organisation / company is required. If you have none, write "Individual".';
        } elseif ($isYsa && $plannedColumn && $planned_company === '') {
            $error = 'Please give the name of the company you are planning to start. If you have not decided yet, write "Not decided".';
        } elseif ($isYsa && $phone === '') {
            $error = 'Phone number is required.';
        } elseif ($refugeeColumn && $is_refugee === null) {
            $error = 'Please tell us whether you are a refugee.';
        } elseif ($sigColumns && trim($signature_data) === '') {
            $error = 'Your signature is required. Please sign in the box before you submit.';
        }
    }

    // Store the signature only once everything else is valid.
    if ($error === '' && trim($signature_data) !== '') {
        $saved = ev_save_signature($signature_data, $event_id);
        if ($saved === null) {
            $error = 'Your signature could not be saved. Please clear it and sign again.';
        } else {
            $signature_path = $saved;
        }
    }

    if ($error === '') {
        $ins = $conn->prepare("
            INSERT INTO event_registrations (
                event_id,
                attendance_date,
                beneficiary_id,
                member_id,
                attendance_status,
                attendee_name,
                email,
                organization,
                phone,
                registration_status,
                payment_status,
                payment_reference,
                special_requirements,
                " . ($pwdColumns ? "is_pwd, pwd_type, photo_consent," : "") . "
                " . ($sigColumns ? "signature_path, signature_method, signed_at," : "") . "
                " . ($dgColumns ? "designation, gender," : "") . "
                " . ($refugeeColumn ? "is_refugee," : "") . "
                " . ($districtColumn ? "district," : "") . "
                " . ($userIdColumn ? "user_id," : "") . "
                " . ($plannedColumn ? "planned_company," : "") . "
                registered_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "
                . ($pwdColumns ? "?, NULLIF(?, ''), ?, " : "")
                . ($sigColumns ? "NULLIF(?, ''), NULLIF(?, ''), IF(? = '', NULL, NOW()), " : "")
                . ($dgColumns ? "NULLIF(?, ''), NULLIF(?, ''), " : "")
                . ($refugeeColumn ? "?, " : "")
                . ($districtColumn ? "NULLIF(?, ''), " : "")
                . ($userIdColumn ? "NULLIF(?, 0), " : "")
                . ($plannedColumn ? "NULLIF(?, ''), " : "")
                . "NOW())
        ");

        if (!$ins) {
            $error = 'Registration failed: could not prepare registration.';
        } else {
            $params = [
                $event_id,
                $attendanceDate,
                $beneficiary_id,
                $member_id,
                $attendance_status,
                $attendee_name,
                $email,
                $organization,
                $phone,
                $registration_status,
                $payment_status,
                $payment_reference,
                $special_requirements,
            ];
            $types = "isiisssssssss";
            if ($pwdColumns) {
                array_push($params, $is_pwd, $pwd_type, $photo_consent);
                $types .= "isi";
            }
            if ($sigColumns) {
                $signature_method_db = $signature_path !== '' ? ($signature_method ?: 'mouse') : '';
                array_push($params, $signature_path, $signature_method_db, $signature_path);
                $types .= "sss";
            }
            if ($dgColumns) {
                array_push($params, $designation, $gender);
                $types .= "ss";
            }
            if ($refugeeColumn) {
                $params[] = $is_refugee;
                $types .= "i";
            }
            if ($districtColumn) {
                $params[] = $district;
                $types .= "s";
            }
            if ($userIdColumn) {
                $params[] = $staff_user_id;
                $types .= "i";
            }
            if ($plannedColumn) {
                $params[] = $planned_company;
                $types .= "s";
            }
            $ins->bind_param($types, ...$params);

            if ($ins->execute()) {
                $registration_id = (int)$ins->insert_id;

                // Sign-in on the day: registering is the attendance.
                $registeredAttended = $registerMarksAttended
                    && ev_confirm_attendance($conn, $registration_id, $event_id, true);

                send_event_registration_confirmation([
                    'attended'        => $registeredAttended,
                    'attendance_confirm' => $confirmWhen,
                    'registration_id' => $registration_id,
                    'event_id'        => $event_id,
                    'event_title'     => $eventTitle,
                    'event_date'      => $attendanceDate,
                    'start_time'      => $startTime,
                    'end_time'        => $endTime,
                    'venue'           => $venue,
                    'attendee_name'   => $attendee_name,
                    'email'           => $email
                ]);

                ev_set_confirm_cookie($registration_id, $event_id);

                $selectedEventDate = $attendanceDate;
                $success = true;
            } else {
                $error = 'Registration failed: ' . ims_db_error($ins->error);
                if ($signature_path !== '') {
                    @unlink(__DIR__ . '/' . $signature_path);
                }
            }

            $ins->close();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="icon" type="image/png" href="<?= e(ims_brand()['favicon']) ?>">
<title>Register - <?= e($eventTitle) ?> - <?= e(ims_brand_name()) ?></title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" integrity="sha384-t1nt8BQoYMLFN5p42tRAtuAAFQaCQODekUVeKKZrEnEyp4H2R0RHFz0KWpmj7i8g" crossorigin="anonymous" referrerpolicy="no-referrer">

<link rel="stylesheet" href="css/events.css">
<link rel="stylesheet" href="css/event-register.css">
<?= ims_theme_style_tag((array)($GLOBALS['IMS_SITE_BRANDING']['theme'] ?? [])) ?>
<script src="js/accessibility.js"></script>
</head>
<body>

<?php if ($success): ?>

<div class="reg-wrap">
    <div class="reg-success">
        <div class="success-icon"><i class="fas fa-check"></i></div>
        <h2>Registration Successful!</h2>

        <p>
            Thank you for registering for
            <strong><?= e($eventTitle) ?></strong>.
        </p>

        <p style="margin-top:8px;">
            <i class="fas fa-calendar-day"></i>
            <?= e(date('l, d F Y', strtotime($selectedEventDate))) ?>
        </p>

        <?php if (!empty($registeredAttended)): ?>
        <div class="scan-again is-done">
            <i class="fas fa-circle-check" aria-hidden="true"></i>
            <div>
                <strong>You are signed in.</strong>
                Your attendance has been recorded at <?= e(date('h:i A')) ?>.
            </div>
        </div>
        <?php else: ?>
        <div class="scan-again">
            <i class="fas fa-qrcode" aria-hidden="true"></i>
            <div>
                <strong>Registration is not attendance yet.</strong>
                <?= e($confirmHowText()) ?>
            </div>
        </div>
        <?php endif; ?>

        <a href="<?= e(ims_brand()['website']) ?>" class="btn btn-primary" style="margin-top:15px;display:inline-block;">
            Done
        </a>
    </div>
</div>

<?php else: ?>

<div class="reg-wrap">
    <div class="reg-hero">
        <div class="reg-hero-label">
            <?php if ($confirmReg !== null): ?>
                <i class="fas fa-user-check"></i> Confirm Attendance
            <?php else: ?>
                <i class="fas fa-calendar-alt"></i> Event Registration
            <?php endif; ?>
        </div>

        <h1><?= e($eventTitle) ?></h1>

        <div class="reg-meta">
            <span>
                <i class="fas fa-calendar-days"></i>
                <?= count($eventDays) > 1 ? count($eventDays) . ' Event Days' : e(date('l, d F Y', strtotime($eventDays[0]))) ?>
            </span>

            <?php if ($startTime !== ''): ?>
                <span>
                    <i class="fas fa-clock"></i>
                    <?= e(date('h:i A', strtotime($startTime))) ?>
                    <?= $endTime !== '' ? ' - ' . e(date('h:i A', strtotime($endTime))) : '' ?>
                </span>
            <?php endif; ?>

            <?php if ($venue !== ''): ?>
                <span><i class="fas fa-location-dot"></i> <?= e($venue) ?></span>
            <?php endif; ?>

            <?php if ($organizer !== ''): ?>
                <span><i class="fas fa-user-tie"></i> <?= e($organizer) ?></span>
            <?php endif; ?>
        </div>
    </div>

    <div class="reg-body">
        <?php if ($confirmReg !== null):
            $recorded = ev_attendance_recorded($confirmReg);
            $recordedAt = (string)(($confirmReg['attendance_confirmed_at'] ?? '') ?: ($confirmReg['check_in_time'] ?? ''));
            $isToday = $selectedEventDate === $today;
        ?>
            <div class="confirm-card">
                <?php if ($confirmNotice !== '' && !$recorded): ?>
                    <div class="info-box"><i class="fas fa-circle-info"></i> <?= e($confirmNotice) ?></div>
                <?php endif; ?>

                <div class="confirm-person">
                    <div class="confirm-avatar"><?= e(mb_strtoupper(mb_substr(trim((string)$confirmReg['attendee_name']), 0, 1)) ?: '?') ?></div>
                    <div>
                        <strong><?= e($confirmReg['attendee_name']) ?></strong>
                        <small><i class="fas fa-calendar-day"></i> <?= e(date('l, d F Y', strtotime($selectedEventDate))) ?></small>
                    </div>
                </div>

                <?php if ($recorded): ?>
                    <div class="confirm-state is-done">
                        <i class="fas fa-circle-check"></i>
                        <h2><?= $confirmDone ? 'Attendance confirmed' : 'Attendance already confirmed' ?></h2>
                        <p>Thank you for attending<?= $recordedAt !== '' && strtotime($recordedAt) ? ' | recorded at ' . e(date('h:i A', strtotime($recordedAt))) : '' ?>.</p>
                    </div>
                <?php elseif ($confirmOpen): ?>
                    <div class="confirm-state">
                        <i class="fas fa-qrcode"></i>
                        <h2><?= $confirmAtEntry ? 'Welcome! Confirm you are here' : 'Confirm your attendance' ?></h2>
                        <p><?= $confirmAtEntry
                            ? 'You registered for this event. Tap below to record your attendance.'
                            : 'You registered for this event. Tap below to confirm that you attended.' ?></p>
                    </div>
                    <form method="POST">
                        <input type="hidden" name="confirm_attendance" value="1">
                        <button type="submit" class="submit-btn"><i class="fas fa-user-check"></i> Confirm my attendance</button>
                    </form>
                <?php else: ?>
                    <div class="confirm-state is-wait">
                        <i class="fas fa-hourglass-half"></i>
                        <h2>You are registered</h2>
                        <p>
                            <?php if ($isToday && $now < $confirmOpensAt): ?>
                                Attendance confirmation opens at <strong><?= e(date('h:i A', $confirmOpensAt)) ?></strong>.
                                <?= $confirmAtEntry
                                    ? 'Scan this QR code again when you arrive at the entrance.'
                                    : 'Scan this QR code again at the end of the event to confirm that you attended.' ?>
                            <?php else: ?>
                                <?= $confirmAtEntry ? 'When you arrive on' : 'At the end of the event on' ?>
                                <strong><?= e(date('l, d F Y', strtotime($selectedEventDate))) ?></strong>,
                                scan this QR code again <?= $confirmAtEntry ? 'at the entrance' : '' ?> to confirm your attendance.
                            <?php endif; ?>
                        </p>
                    </div>
                <?php endif; ?>

                <a class="confirm-switch" href="?token=<?= e(rawurlencode($token)) ?>&amp;new=1">
                    Not <?= e($confirmReg['attendee_name']) ?>? Register someone else
                </a>
            </div>
        <?php else: ?>
        <details class="already-box"<?= $confirmLookupError !== '' ? ' open' : '' ?>>
            <summary><i class="fas fa-user-check"></i> Already registered? Confirm your attendance</summary>
            <?php if ($confirmLookupError !== ''): ?>
                <div class="err-box"><i class="fas fa-circle-exclamation"></i> <?= e($confirmLookupError) ?></div>
            <?php endif; ?>
            <form method="POST" class="already-form">
                <input type="hidden" name="confirm_attendance" value="1">
                <label class="form-label" for="lookup_email">Email you registered with</label>
                <div class="already-row">
                    <input type="email" id="lookup_email" name="lookup_email" class="form-control" required
                        placeholder="you@example.com" value="<?= e($_POST['lookup_email'] ?? '') ?>">
                    <button type="submit" class="sig-btn already-btn">Continue</button>
                </div>
                <small class="field-hint">
                    <?php if ($confirmAtEntry): ?>
                        <?= $startTime !== '' ? 'Confirmation opens at ' . e(date('h:i A', $confirmOpensAt)) . ' on the event day.' : 'Confirm when you arrive on the event day.' ?>
                    <?php else: ?>
                        <?= $endTime !== '' ? 'Confirmation opens at ' . e(date('h:i A', $confirmOpensAt)) . ' on the event day.' : 'Confirm at the end of the event.' ?>
                    <?php endif; ?>
                </small>
            </form>
        </details>

        <?php if ($error !== ''): ?>
            <div class="err-box">
                <i class="fas fa-circle-exclamation"></i>
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST" id="regForm" novalidate>
            <input type="hidden" name="register" value="1">
            <input type="hidden" name="member_id" id="member_id" value="">
            <input type="hidden" name="member_team_id" id="member_team_id" value="">
            <input type="hidden" name="beneficiary_id" id="beneficiary_id" value="">
            <input type="hidden" name="staff_user_id" id="staff_user_id" value="">
            <input type="hidden" name="attendance_date" value="<?= e($selectedEventDate) ?>">

            <div class="form-section">Event day</div>

            <div class="event-day-display">
                <i class="fas fa-calendar-day"></i>
                <div>
                    <small>Registration Date</small>
                    <strong><?= e(date('l, d F Y', strtotime($selectedEventDate))) ?></strong>
                </div>
            </div>

            <?php if ($registerMarksAttended): ?>
                <div class="info-box"><i class="fas fa-user-check"></i> Registering today signs you in: your attendance is recorded as soon as you submit.</div>
            <?php endif; ?>

            <div class="form-section">Who are you?</div>

            <?php if ($audienceRestricted): ?>
                <p class="field-hint audience-note"><i class="fas fa-users"></i> This event is open to <strong><?= e($audienceLabel) ?></strong> only.</p>
            <?php endif; ?>

            <?php
            $typeChoices = [
                'Member'      => ['type_member', 'fa-id-card', 'Member'],
                'Beneficiary' => ['type_participant', 'fa-people-group', 'Participant'],
                'Startup'     => ['type_startup', 'fa-building-user', 'Startup'],
                'Staff'       => ['type_staff', 'fa-user-tie', 'Staff'],
                'Guest'       => ['type_guest', 'fa-user', 'Guest'],
            ];
            $postedType = (string)($_POST['record_type'] ?? '');
            $checkedType = in_array($postedType, $allowedRecordTypes, true)
                ? $postedType
                : (in_array('Guest', $allowedRecordTypes, true) ? 'Guest' : ($allowedRecordTypes[0] ?? 'Guest'));
            ?>
            <div class="type-toggle" role="group" aria-label="Registration type">
                <?php foreach ($typeChoices as $typeValue => [$typeId, $typeIcon, $typeText]):
                    if (!in_array($typeValue, $allowedRecordTypes, true)) continue; ?>
                <span>
                    <input type="radio" name="record_type" id="<?= e($typeId) ?>" value="<?= e($typeValue) ?>" class="type-opt"
                        <?= $checkedType === $typeValue ? 'checked' : '' ?>>
                    <label for="<?= e($typeId) ?>" class="type-label">
                        <i class="fas <?= e($typeIcon) ?>"></i> <?= e($typeText) ?>
                    </label>
                </span>
                <?php endforeach; ?>
            </div>

            <div id="lookupSection" style="display:none;margin-top:16px;">
                <div class="form-section">Find your record</div>

                <div class="form-group lookup-box">
                    <label class="form-label" for="lookupInput" id="lookupLabel">Search by name, email, or organization</label>
                    <input
                        type="search"
                        id="lookupInput"
                        class="form-control"
                        placeholder="Start typing..."
                        autocomplete="off"
                    >
                    <div class="lookup-results" id="lookupResults"></div>
                </div>

                <div id="prefilledNote" style="display:none;font-size:12px;color:#15803d;margin:-8px 0 12px;padding-left:2px;">
                    <i class="fas fa-circle-check"></i> Details filled from your record
                    <span class="prefilled-badge"><i class="fas fa-lock"></i> Auto-filled</span>
                </div>
            </div>

            <div class="form-section" style="margin-top:16px;">Your details</div>

            <div class="form-group">
                <label class="form-label" for="attendee_name">
                    Full Name <sup style="color:#b91c1c">*</sup>
                </label>
                <input
                    type="text"
                    id="attendee_name"
                    name="attendee_name"
                    class="form-control"
                    value="<?= e($_POST['attendee_name'] ?? '') ?>"
                    required
                    placeholder="Enter full name"
                >
            </div>

            <?php if ($dgColumns): ?>
            <div class="form-row-2">
                <?php if (!$isYsa): ?>
                <div class="form-group">
                    <label class="form-label" for="designation">Designation / Position</label>
                    <input
                        type="text"
                        id="designation"
                        name="designation"
                        class="form-control"
                        maxlength="150"
                        value="<?= e($_POST['designation'] ?? '') ?>"
                        placeholder="e.g. Founder, Programme Officer"
                    >
                </div>
                <?php endif; ?>

                <div class="form-group">
                    <label class="form-label" for="gender">
                        Gender <sup style="color:#b91c1c">*</sup>
                    </label>
                    <?php $postedGender = (string)($_POST['gender'] ?? ''); ?>
                    <select id="gender" name="gender" class="form-control" required>
                        <option value="">Select gender...</option>
                        <?php foreach (ev_genders() as $genderOption): ?>
                            <option value="<?= e($genderOption) ?>" <?= $postedGender === $genderOption ? 'selected' : '' ?>><?= e($genderOption) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <?php endif; ?>

            <div class="form-row-2">
                <div class="form-group">
                    <label class="form-label" for="email">
                        <?= $isYsa ? 'Email Address' : 'Email' ?> <sup style="color:#b91c1c">*</sup>
                    </label>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        class="form-control"
                        value="<?= e($_POST['email'] ?? '') ?>"
                        required
                        placeholder="you@example.com"
                    >
                </div>

                <div class="form-group">
                    <label class="form-label" for="phone"><?= $isYsa ? 'Phone Number <sup style="color:#b91c1c">*</sup>' : 'Phone' ?></label>
                    <input
                        type="tel"
                        id="phone"
                        name="phone"
                        class="form-control"
                        value="<?= e($_POST['phone'] ?? '') ?>"
                        placeholder="+256 ..."
                        <?= $isYsa ? 'required' : '' ?>
                    >
                </div>
            </div>

            <div class="form-group">
                <label class="form-label" for="organization"><?= $isYsa ? 'Name of your Company/Organisation' : 'Organisation / Company' ?> <sup style="color:#b91c1c">*</sup></label>
                <input
                    type="text"
                    id="organization"
                    name="organization"
                    class="form-control"
                    maxlength="255"
                    required
                    value="<?= e($_POST['organization'] ?? '') ?>"
                    placeholder="Where you work, study or represent"
                >
                <small class="field-hint"><?= $isYsa ? 'If you have none, write "None".' : 'If you have none, write "Individual".' ?></small>
            </div>

            <?php if ($isYsa && $plannedColumn): ?>
            <div class="form-group">
                <label class="form-label" for="planned_company">Name of your Company that you are planning to start <sup style="color:#b91c1c">*</sup></label>
                <input
                    type="text"
                    id="planned_company"
                    name="planned_company"
                    class="form-control"
                    maxlength="255"
                    required
                    value="<?= e($_POST['planned_company'] ?? '') ?>"
                    placeholder="The business you plan to start"
                >
                <small class="field-hint">If you have not decided on a name yet, write "Not decided".</small>
            </div>
            <?php endif; ?>

            <div class="form-section">Additional information</div>

            <?php if ($districtColumn): require_once __DIR__ . '/includes/application-forms.php'; ?>
            <div class="form-group">
                <label class="form-label" for="district">District / Location</label>
                <input type="text" id="district" name="district" class="form-control" maxlength="100" list="districtList" autocomplete="off"
                       value="<?= e(is_string($_POST['district'] ?? null) ? $_POST['district'] : '') ?>" placeholder="Type to choose your district">
                <datalist id="districtList"><?php foreach (apf_uganda_districts() as $d): ?><option value="<?= e($d) ?>"></option><?php endforeach; ?></datalist>
            </div>
            <?php endif; ?>

            <?php if ($refugeeColumn): $postedRefugee = ev_yes_no($_POST['is_refugee'] ?? ''); ?>
            <div class="form-group">
                <label class="form-label" for="is_refugee">Are you a refugee? <sup style="color:#b91c1c">*</sup></label>
                <select id="is_refugee" name="is_refugee" class="form-control" required>
                    <option value="">Select...</option>
                    <option value="Yes" <?= $postedRefugee === 1 ? 'selected' : '' ?>>Yes</option>
                    <option value="No" <?= $postedRefugee === 0 ? 'selected' : '' ?>>No</option>
                </select>
            </div>
            <?php endif; ?>

            <div class="form-group">
                <label class="check-row" for="is_pwd">
                    <input type="checkbox" name="is_pwd" id="is_pwd" value="1" <?= !empty($_POST['is_pwd']) ? 'checked' : '' ?>>
                    <span>I am a person with a disability (PWD)</span>
                </label>
            </div>

            <div class="form-group" id="pwdTypeGroup" <?= !empty($_POST['is_pwd']) ? '' : 'hidden' ?>>
                <label class="form-label" for="pwd_type">
                    Type of disability <sup style="color:#b91c1c">*</sup>
                </label>
                <select name="pwd_type" id="pwd_type" class="form-control">
                    <option value="">Select type...</option>
                    <?php $postedPwd = (string)($_POST['pwd_type'] ?? ''); ?>
                    <?php foreach (ev_pwd_types() as $pwdOption): ?>
                        <option value="<?= e($pwdOption) ?>" <?= $postedPwd === $pwdOption ? 'selected' : '' ?>><?= e($pwdOption) ?></option>
                    <?php endforeach; ?>
                </select>
                <input
                    type="text"
                    name="pwd_type_other"
                    id="pwd_type_other"
                    class="form-control"
                    style="margin-top:8px;"
                    maxlength="90"
                    placeholder="Please specify"
                    value="<?= e($_POST['pwd_type_other'] ?? '') ?>"
                    <?= $postedPwd === 'Other' ? '' : 'hidden' ?>
                >
                <small class="field-hint">This helps us arrange accessibility support. Add any specific needs under Special Requirements.</small>
            </div>

            <div class="form-group">
                <label class="check-row" for="photo_consent">
                    <input type="checkbox" name="photo_consent" id="photo_consent" value="1" <?= !empty($_POST['photo_consent']) ? 'checked' : '' ?>>
                    <span>I consent to being photographed or filmed at this event, and to those images being used in the organisation's reports and communications.</span>
                </label>
            </div>

            <div class="form-group">
                <label class="form-label" for="special_requirements">Special Requirements</label>
                <textarea
                    id="special_requirements"
                    name="special_requirements"
                    class="form-control"
                    style="min-height:80px;resize:vertical;"
                    placeholder="Dietary needs, accessibility needs, questions..."
                ><?= e($_POST['special_requirements'] ?? '') ?></textarea>
            </div>

            <?php if ($sigColumns): ?>
            <div class="form-section">Signature</div>

            <div class="form-group sig-group">
                <div class="sig-head">
                    <label class="form-label" for="sigCanvas" id="sigLabel">Sign below <sup style="color:#b91c1c">*</sup></label>
                    <span class="sig-method" id="sigMethod" hidden>
                        <i class="fas fa-hand-pointer" aria-hidden="true"></i> <span></span>
                    </span>
                </div>

                <div class="sig-pad" id="sigPad">
                    <canvas id="sigCanvas" aria-labelledby="sigLabel" aria-describedby="sigHint"></canvas>
                    <div class="sig-baseline" aria-hidden="true"><span><i class="fas fa-times" aria-hidden="true"></i></span></div>
                    <div class="sig-placeholder" id="sigPlaceholder" aria-hidden="true">
                        <i class="fas fa-signature"></i>
                        Use your finger, a stylus pen or the mouse
                    </div>
                </div>

                <div class="sig-tools">
                    <small class="field-hint" id="sigHint">By signing, you confirm the details above are correct.</small>
                    <div class="sig-buttons">
                        <button type="button" class="sig-btn" id="sigUndo" disabled><i class="fas fa-rotate-left"></i> Undo</button>
                        <button type="button" class="sig-btn" id="sigClear" disabled><i class="fas fa-eraser"></i> Clear</button>
                    </div>
                </div>

                <div class="sig-error" id="sigError" role="alert" hidden></div>
                <noscript><div class="sig-error">Turn on JavaScript in your browser to sign and register.</div></noscript>

                <?php $postedSig = (string)($_POST['signature_data'] ?? ''); ?>
                <input type="hidden" name="signature_data" id="signature_data" value="<?= strncmp($postedSig, 'data:image/png;base64,', 22) === 0 && strlen($postedSig) < 1500000 ? e($postedSig) : '' ?>">
                <input type="hidden" name="signature_method" id="signature_method" value="<?= array_key_exists((string)($_POST['signature_method'] ?? ''), ev_signature_methods()) ? e($_POST['signature_method']) : '' ?>">
            </div>
            <?php endif; ?>

            <button type="submit" class="submit-btn">
                <?php if ($registerMarksAttended): ?>
                    <i class="fas fa-user-check"></i> Register and Sign In
                <?php else: ?>
                    <i class="fas fa-paper-plane"></i> Complete Registration
                <?php endif; ?>
            </button>
        </form>
        <?php endif; ?>

        <div class="reg-footer">
            Your information is used only for event registration and attendance tracking.
        </div>
    </div>
</div>

<?php endif; ?>

<?php if (!$success && $sigColumns): ?>
<?php /* Own copy: signing is required, so it must not depend on another site. */ ?>
<script src="js/signature_pad.umd.min.js"></script>
<script>
(function () {
    const canvas = document.getElementById('sigCanvas');
    const form = document.getElementById('regForm');
    const dataInput = document.getElementById('signature_data');
    const methodInput = document.getElementById('signature_method');
    const placeholder = document.getElementById('sigPlaceholder');
    const methodBadge = document.getElementById('sigMethod');
    const undoBtn = document.getElementById('sigUndo');
    const clearBtn = document.getElementById('sigClear');
    const sigError = document.getElementById('sigError');
    function showSigError(message) {
        if (!sigError) return;
        sigError.textContent = message;
        sigError.hidden = message === '';
    }
    if (!canvas || !form || typeof SignaturePad === 'undefined') {
        showSigError('The signature box did not load. Refresh the page to sign and register.');
        return;
    }

    const labels = { touch: 'Signed with finger', pen: 'Signed with pen', mouse: 'Signed with mouse' };
    // Fingers are blunt, so draw a thicker line; a stylus gets a finer nib.
    const nibs = {
        touch: { minWidth: 1.2, maxWidth: 3.6 },
        pen:   { minWidth: 0.6, maxWidth: 2.4 },
        mouse: { minWidth: 0.8, maxWidth: 2.8 }
    };

    const pad = new SignaturePad(canvas, {
        penColor: '#0f172a',
        backgroundColor: 'rgba(255,255,255,0)',
        throttle: 8,
        minDistance: 2
    });

    let method = methodInput.value || '';

    // Pick the nib before SignaturePad starts the stroke.
    canvas.addEventListener('pointerdown', function (ev) {
        const type = ev.pointerType === 'touch' || ev.pointerType === 'pen' ? ev.pointerType : 'mouse';
        const nib = nibs[type];
        pad.minWidth = nib.minWidth;
        pad.maxWidth = nib.maxWidth;
        if (!method || type !== 'mouse') method = type;
    }, true);

    function sync() {
        const empty = pad.isEmpty();
        placeholder.hidden = !empty;
        undoBtn.disabled = empty;
        clearBtn.disabled = empty;
        canvas.parentElement.classList.toggle('has-ink', !empty);
        if (!empty) showSigError('');
        if (empty) {
            method = '';
            methodBadge.hidden = true;
        } else if (method) {
            methodBadge.hidden = false;
            methodBadge.querySelector('span').textContent = labels[method] || 'Signed';
        }
    }

    pad.addEventListener('endStroke', sync);

    // Keep the drawing crisp on high-density screens and across rotations.
    let lastSize = '';
    function resize() {
        const ratio = Math.max(window.devicePixelRatio || 1, 1);
        const size = canvas.offsetWidth + 'x' + canvas.offsetHeight + '@' + ratio;
        if (size === lastSize) return; // e.g. mobile address bar showing/hiding
        lastSize = size;
        const strokes = pad.toData();
        canvas.width = canvas.offsetWidth * ratio;
        canvas.height = canvas.offsetHeight * ratio;
        canvas.getContext('2d').scale(ratio, ratio);
        pad.clear();
        if (strokes.length) pad.fromData(strokes);
        sync();
    }

    let resizeTimer = null;
    window.addEventListener('resize', function () {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(resize, 150);
    });
    resize();

    // Signature kept from a submission that failed validation.
    if (dataInput.value) {
        const kept = new Image();
        kept.onload = function () {
            const ratio = Math.max(window.devicePixelRatio || 1, 1);
            const scale = Math.min(1, canvas.offsetWidth / (kept.width / ratio), canvas.offsetHeight / (kept.height / ratio));
            const w = kept.width / ratio * scale, h = kept.height / ratio * scale;
            pad.fromDataURL(dataInput.value, {
                width: w,
                height: h,
                xOffset: (canvas.offsetWidth - w) / 2,
                yOffset: (canvas.offsetHeight - h) / 2
            }).then(function () {
                method = methodInput.value || method;
                sync();
            }).catch(function () { dataInput.value = ''; });
        };
        kept.src = dataInput.value;
    }

    undoBtn.addEventListener('click', function () {
        const strokes = pad.toData();
        strokes.pop();
        pad.clear();
        pad.fromData(strokes);
        sync();
    });

    clearBtn.addEventListener('click', function () {
        pad.clear();
        dataInput.value = '';
        sync();
    });

    form.addEventListener('submit', function (ev) {
        if (pad.isEmpty()) {
            dataInput.value = '';
            methodInput.value = '';
            // With every other answer in place, ask for the signature here; an
            // email alone still goes through, to find an earlier registration.
            if (form.checkValidity()) {
                ev.preventDefault();
                showSigError('Your signature is required. Please sign in the box.');
                canvas.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            return;
        }
        dataInput.value = trimmedPng();
        methodInput.value = method || 'mouse';
    });

    // Crop to the ink (plus a margin) so stored images stay small.
    function trimmedPng() {
        const ctx = canvas.getContext('2d');
        const w = canvas.width, h = canvas.height;
        const px = ctx.getImageData(0, 0, w, h).data;
        let top = h, left = w, right = -1, bottom = -1;
        for (let y = 0; y < h; y++) {
            for (let x = 0; x < w; x++) {
                if (px[(y * w + x) * 4 + 3] > 0) {
                    if (x < left) left = x;
                    if (x > right) right = x;
                    if (y < top) top = y;
                    if (y > bottom) bottom = y;
                }
            }
        }
        if (right < 0) return pad.toDataURL('image/png');
        const pad8 = 12;
        left = Math.max(0, left - pad8); top = Math.max(0, top - pad8);
        right = Math.min(w - 1, right + pad8); bottom = Math.min(h - 1, bottom + pad8);
        const out = document.createElement('canvas');
        out.width = right - left + 1;
        out.height = bottom - top + 1;
        out.getContext('2d').drawImage(canvas, left, top, out.width, out.height, 0, 0, out.width, out.height);
        return out.toDataURL('image/png');
    }
})();
</script>
<?php endif; ?>

<script>
(function () {
    const pwdBox = document.getElementById('is_pwd');
    const pwdGroup = document.getElementById('pwdTypeGroup');
    const pwdType = document.getElementById('pwd_type');
    const pwdOther = document.getElementById('pwd_type_other');
    if (!pwdBox || !pwdGroup || !pwdType) return;

    function syncPwd() {
        pwdGroup.hidden = !pwdBox.checked;
        pwdType.required = pwdBox.checked;
        if (pwdOther) pwdOther.hidden = !(pwdBox.checked && pwdType.value === 'Other');
    }

    pwdBox.addEventListener('change', syncPwd);
    pwdType.addEventListener('change', syncPwd);
    syncPwd();
})();

const typeInputs = document.querySelectorAll('input[name="record_type"]');
const lookupSection = document.getElementById('lookupSection');
const lookupInput = document.getElementById('lookupInput');
const lookupResults = document.getElementById('lookupResults');
const memberIdInput = document.getElementById('member_id');
const memberTeamInput = document.getElementById('member_team_id');
const beneficiaryIdInput = document.getElementById('beneficiary_id');
const staffIdInput = document.getElementById('staff_user_id');
const prefilledNote = document.getElementById('prefilledNote');

let lookupTimer = null;

function selectedType() {
    return document.querySelector('input[name="record_type"]:checked')?.value || 'Guest';
}

function updateTypeUI() {
    const type = selectedType();

    clearLinkedRecord();

    if (lookupSection) {
        lookupSection.style.display = (type === 'Member' || type === 'Beneficiary' || type === 'Startup' || type === 'Staff')
            ? 'block'
            : 'none';
    }

    if (lookupInput) {
        lookupInput.value = '';
        lookupInput.placeholder = (type === 'Staff' || type === 'Member' || type === 'Beneficiary') ? 'Type your name...' : 'Start typing...';
    }

    const lookupLabel = document.getElementById('lookupLabel');
    if (lookupLabel) {
        lookupLabel.textContent = type === 'Staff'
            ? 'Search your name and pick it to fill in your details'
            : (type === 'Member'
                ? 'Search your name or company and pick it to fill in your details'
                : (type === 'Beneficiary'
                    ? 'Search your name and pick it to fill in your details'
                    : 'Search by name, email, or organization'));
    }

    closeResults();
}

typeInputs.forEach(input => {
    input.addEventListener('change', updateTypeUI);
});

updateTypeUI();

if (lookupInput) {
    lookupInput.addEventListener('input', function () {
        clearTimeout(lookupTimer);

        // Typing again un-links the record picked earlier.
        if ((memberIdInput && memberIdInput.value) || (beneficiaryIdInput && beneficiaryIdInput.value) || (staffIdInput && staffIdInput.value)) {
            clearLinkedRecord();
        }

        const q = lookupInput.value.trim();

        if (q.length < 2) {
            closeResults();
            return;
        }

        lookupTimer = setTimeout(function () {
            const type = selectedType();

            fetch(`includes/event-register-process.php?action=lookup&type=${encodeURIComponent(type)}&q=${encodeURIComponent(q)}`)
                .then(response => response.json())
                .then(data => {
                    renderResults(Array.isArray(data) ? data : []);
                })
                .catch(() => {
                    closeResults();
                });
        }, 300);
    });

    document.addEventListener('click', function (event) {
        if (
            lookupInput &&
            lookupResults &&
            !lookupInput.contains(event.target) &&
            !lookupResults.contains(event.target)
        ) {
            closeResults();
        }
    });
}

function renderResults(data) {
    if (!lookupResults) return;

    lookupResults.innerHTML = '';

    if (!data.length) {
        const empty = document.createElement('div');
        empty.className = 'lookup-item no-result';
        empty.textContent = 'No records found - you can fill in your details manually.';
        lookupResults.appendChild(empty);
    } else {
        data.forEach(item => {
            const row = document.createElement('div');
            row.className = 'lookup-item';

            row.innerHTML = `
                <strong>${escHtml(item.attendee_name || '')}</strong>
                <span>${escHtml(item.sub_label || '')}</span>
            `;

            row.addEventListener('click', function () {
                prefillFromRecord(item);
            });

            lookupResults.appendChild(row);
        });
    }

    lookupResults.classList.add('open');
}

function prefillFromRecord(item) {
    const type = item.record_type || selectedType();

    const attendeeInput = document.getElementById('attendee_name');
    const emailInput = document.getElementById('email');
    const phoneInput = document.getElementById('phone');
    const organizationInput = document.getElementById('organization');

    if (attendeeInput) attendeeInput.value = item.attendee_name || '';
    if (organizationInput) organizationInput.value = item.organization || '';

    // Staff and members: designation (job title) and gender from their record.
    const designationInput = document.getElementById('designation');
    const genderInput = document.getElementById('gender');
    if (type === 'Staff' || type === 'Member' || type === 'Beneficiary') {
        if (designationInput) designationInput.value = item.designation || '';
        if (genderInput && item.gender) genderInput.value = item.gender;
        const districtInput = document.getElementById('district');
        if (districtInput && item.district) districtInput.value = item.district;
    }

    // Contact details are not sent to the browser; for linked records the
    // server uses the email/phone on file when these are left blank.
    const onFile = type === 'Member' || type === 'Beneficiary' || type === 'Staff';
    if (emailInput) {
        emailInput.required = !onFile;
        emailInput.value = '';
        emailInput.placeholder = item.email_hint
            ? 'On file: ' + item.email_hint + ' (leave blank to use it)'
            : (onFile ? 'Leave blank to use the email on file' : 'you@example.com');
    }
    if (phoneInput && onFile) {
        phoneInput.value = '';
        phoneInput.placeholder = item.phone_hint
            ? 'On file: ' + item.phone_hint + ' (leave blank to use it)'
            : 'Leave blank to use the phone on file';
    }

    if (memberIdInput) {
        memberIdInput.value = type === 'Member' ? (item.id || '') : '';
    }
    if (memberTeamInput) {
        memberTeamInput.value = type === 'Member' ? (item.team_id || '') : '';
    }

    if (beneficiaryIdInput) {
        beneficiaryIdInput.value = type === 'Beneficiary' ? (item.id || '') : '';
    }

    if (staffIdInput) {
        staffIdInput.value = type === 'Staff' ? (item.id || '') : '';
    }

    if (lookupInput) {
        lookupInput.value = item.attendee_name || '';
    }

    closeResults();

    if (prefilledNote) {
        prefilledNote.style.display = 'block';
    }
}

function clearLinkedRecord() {
    if (memberIdInput) memberIdInput.value = '';
    if (memberTeamInput) memberTeamInput.value = '';
    if (beneficiaryIdInput) beneficiaryIdInput.value = '';
    if (staffIdInput) staffIdInput.value = '';

    const emailInput = document.getElementById('email');
    if (emailInput) {
        emailInput.required = true;
        emailInput.placeholder = 'you@example.com';
    }
    const phoneInput = document.getElementById('phone');
    if (phoneInput) phoneInput.placeholder = '+256 ...';

    if (prefilledNote) {
        prefilledNote.style.display = 'none';
    }
}

function closeResults() {
    if (lookupResults) {
        lookupResults.classList.remove('open');
    }
}

function escHtml(value) {
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}
</script>

</body>
</html>