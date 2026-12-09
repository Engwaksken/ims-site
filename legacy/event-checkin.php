<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';

require_once __DIR__ . '/includes/mail-function.php';
require_once __DIR__ . '/includes/event-links.php';

ev_links_ensure_schema($conn);

if (!function_exists('e')) {
    function e($v): string {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}

$token = trim((string)($_GET['token'] ?? ''));
$registration_id = 0;
$event_id = 0;

$decoded = base64_decode($token, true);

if ($decoded !== false && preg_match('/^rid=(\d+)&eid=(\d+)(?:&sig=([a-f0-9]{32}))?$/', $decoded, $m)) {
    $sig = (string)($m[3] ?? '');
    $expected = ims_event_checkin_signature((int)$m[1], (int)$m[2]);

    // Unsigned (legacy) QR codes are forgeable by changing the ids, so they are
    // rejected unless EVENT_CHECKIN_ALLOW_UNSIGNED=true is set explicitly in
    // .env (a temporary switch for old printed codes); new codes are signed.
    $allowUnsigned = function_exists('ims_env_bool') ? ims_env_bool('EVENT_CHECKIN_ALLOW_UNSIGNED', false) : false;

    if (($sig !== '' && hash_equals($expected, $sig)) || ($sig === '' && $allowUnsigned)) {
        $registration_id = (int)$m[1];
        $event_id = (int)$m[2];
    }
}

if ($registration_id <= 0 || $event_id <= 0) {
    exit('Invalid check-in QR code.');
}

$stmt = $conn->prepare("
    SELECT
        r.*,
        e.event_title,
        e.event_date,
        e.event_days,
        e.start_time,
        e.end_time,
        e.venue,
        e.event_status
        " . (ev_has_column($conn, 'hub_events', 'attendance_confirm') ? ", e.attendance_confirm" : "") . "
    FROM event_registrations r
    INNER JOIN hub_events e ON e.event_id = r.event_id
    WHERE r.registration_id = ?
      AND r.event_id = ?
    LIMIT 1
");
$stmt->bind_param("ii", $registration_id, $event_id);
$stmt->execute();
$reg = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$reg) {
    exit('Registration not found.');
}

$attendanceDate = '';

if (!empty($reg['attendance_date']) && strtotime((string)$reg['attendance_date'])) {
    $attendanceDate = date('Y-m-d', strtotime((string)$reg['attendance_date']));
} elseif (!empty($reg['event_date']) && strtotime((string)$reg['event_date'])) {
    $attendanceDate = date('Y-m-d', strtotime((string)$reg['event_date']));
}

$alreadyCheckedIn = ((string)($reg['attendance_status'] ?? '') === 'Checked In');
$alreadyAttended = ((string)($reg['registration_status'] ?? '') === 'Attended');
$cancelled = ((string)($reg['registration_status'] ?? '') === 'Cancelled')
    || strcasecmp((string)($reg['event_status'] ?? ''), 'Cancelled') === 0;

// Events that confirm attendance ON ENTRY (the default): scanning this QR
// code at the entrance on the event day records the attendance. Events that
// confirm at the END keep the old rule: this code records arrival only and
// the participant scans the event QR code again before leaving.
$confirmAtEntry = ev_attendance_confirm($reg) === 'entry';
$scanState = 'arrived';     // arrived | attended | early | wrong_day | cancelled

if ($cancelled) {
    $scanState = 'cancelled';
} elseif ($confirmAtEntry) {
    [$opensAt, $closesAt] = $attendanceDate !== '' ? ev_confirm_window($reg, $attendanceDate) : [0, 0];
    $now = time();
    if ($attendanceDate !== date('Y-m-d') || $now > $closesAt) {
        $scanState = 'wrong_day';
    } elseif ($now < $opensAt) {
        $scanState = 'early';
    } else {
        if (!$alreadyAttended) {
            ev_confirm_attendance($conn, $registration_id, $event_id, true);
            $reg['registration_status'] = 'Attended';
            $reg['check_in_time'] = $reg['check_in_time'] ?: date('Y-m-d H:i:s');
        }
        $scanState = 'attended';
    }
}

// End-of-event confirmation: the emailed QR code records ARRIVAL only.
// Attendance is confirmed when the participant scans the event QR code again
// at the end of the event (event-register.php), or when staff mark it.
if (!$confirmAtEntry && !$cancelled && !$alreadyCheckedIn) {
    $update = $conn->prepare("
        UPDATE event_registrations
        SET attendance_status = 'Checked In',
            check_in_time = NOW()
        WHERE registration_id = ?
          AND event_id = ?
    ");
    $update->bind_param("ii", $registration_id, $event_id);
    $update->execute();
    $update->close();
    $reg['check_in_time'] = date('Y-m-d H:i:s');
}

$attendanceConfirmed = ((string)($reg['registration_status'] ?? '') === 'Attended');

switch ($scanState) {
    case 'attended':
        $statusText  = $alreadyAttended ? 'Attendance Already Recorded' : 'Welcome! Attendance Recorded';
        $statusIcon  = 'fa-circle-check';
        $statusColor = $alreadyAttended ? '#2563eb' : '#16a34a';
        break;
    case 'early':
        $statusText  = 'Check-in Not Open Yet';
        $statusIcon  = 'fa-hourglass-half';
        $statusColor = '#d97706';
        break;
    case 'wrong_day':
        $statusText  = 'Not Valid Today';
        $statusIcon  = 'fa-calendar-xmark';
        $statusColor = '#d97706';
        break;
    case 'cancelled':
        $statusText  = 'Registration Cancelled';
        $statusIcon  = 'fa-ban';
        $statusColor = '#dc2626';
        break;
    default:
        $statusText  = $alreadyCheckedIn ? 'Already Checked In' : 'Arrival Recorded';
        $statusIcon  = $alreadyCheckedIn ? 'fa-circle-check' : 'fa-check-circle';
        $statusColor = $alreadyCheckedIn ? '#2563eb' : '#16a34a';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Event Check-in - <?= e(ims_brand_name()) ?></title>
<link rel="icon" href="<?= e(ims_brand()['favicon']) ?>">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" integrity="sha384-t1nt8BQoYMLFN5p42tRAtuAAFQaCQODekUVeKKZrEnEyp4H2R0RHFz0KWpmj7i8g" crossorigin="anonymous" referrerpolicy="no-referrer">

<style>
body{
    margin:0;
    font-family:Arial,sans-serif;
    background:#f8fafc;
    padding:30px;
    color:#0f172a;
}
.card{
    max-width:540px;
    margin:auto;
    background:#fff;
    padding:30px;
    border-radius:18px;
    box-shadow:0 12px 35px rgba(15,23,42,.1);
    text-align:center;
}
.icon{
    font-size:58px;
    color:<?= e($statusColor) ?>;
    margin-bottom:12px;
}
h2{
    margin:0 0 18px;
}
.info{
    text-align:left;
    background:#f8fafc;
    border:1px solid #e2e8f0;
    border-radius:14px;
    padding:16px;
    margin-top:20px;
}
.info p{
    margin:10px 0;
    font-size:14px;
}
.badge{
    display:inline-block;
    margin-top:16px;
    padding:8px 14px;
    border-radius:999px;
    background:#dcfce7;
    color:#166534;
    font-weight:700;
    font-size:13px;
}
.badge-next{
    background:#fff7ed;
    color:#9a3412;
    border-radius:12px;
    line-height:1.5;
}
.redirect{
    margin-top:16px;
    font-size:13px;
    color:#64748b;
}
</style>
<script src="js/accessibility.js"></script>
</head>
<body>

<div class="card">
    <div class="icon">
        <i class="fas <?= e($statusIcon) ?>"></i>
    </div>

    <h2><?= e($statusText) ?></h2>

    <p><strong><?= e($reg['attendee_name'] ?? '') ?></strong></p>

    <div class="info">
        <p><i class="fas fa-calendar-check"></i> <strong>Event:</strong> <?= e($reg['event_title'] ?? '') ?></p>

        <?php if ($attendanceDate !== ''): ?>
            <p><i class="fas fa-calendar-day"></i> <strong>Event Day:</strong> <?= e(date('l, d F Y', strtotime($attendanceDate))) ?></p>
        <?php endif; ?>

        <?php if (!empty($reg['venue'])): ?>
            <p><i class="fas fa-location-dot"></i> <strong>Venue:</strong> <?= e($reg['venue']) ?></p>
        <?php endif; ?>

        <p><i class="fas fa-door-open"></i> <strong>Arrived:</strong> <?= !empty($reg['check_in_time']) ? e(date('h:i A', strtotime((string)$reg['check_in_time']))) : '-' ?></p>
    </div>

    <?php if ($scanState === 'early'): ?>
        <div class="badge badge-next">
            <i class="fas fa-clock"></i> Check-in opens at <?= e(date('h:i A', $opensAt)) ?>. Please scan again then.
        </div>
    <?php elseif ($scanState === 'wrong_day'): ?>
        <div class="badge badge-next">
            <i class="fas fa-calendar-day"></i> This QR code is for <?= $attendanceDate !== '' ? e(date('l, d F Y', strtotime($attendanceDate))) : 'another day' ?>. Nothing was recorded.
        </div>
    <?php elseif ($scanState === 'cancelled'): ?>
        <div class="badge badge-next">
            <i class="fas fa-circle-info"></i> Please speak to the organisers at the entrance.
        </div>
    <?php elseif ($attendanceConfirmed): ?>
        <div class="badge">
            <i class="fas fa-check"></i> Attendance confirmed
        </div>
    <?php else: ?>
        <div class="badge badge-next">
            <i class="fas fa-qrcode"></i> At the end of the event, scan the event QR code again to confirm your attendance.
        </div>
    <?php endif; ?>

    <div class="redirect">
        <i class="fas fa-clock"></i> Redirecting in 10 seconds...
    </div>
</div>

<script>
setTimeout(function () {
    window.location.href = <?= json_encode(ims_brand()['website'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) ?>;
}, 10000);
</script>

</body>
</html>