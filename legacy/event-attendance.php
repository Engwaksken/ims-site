<?php
$page_title = 'Event Attendance';
include 'includes/header.php';
require_once __DIR__ . '/includes/event-links.php';
require_once __DIR__ . '/includes/event-people-sync.php';

// Same roles as includes/event-attendance-process.php (page had no check).
check_role(['Administrator', 'Programs Lead', 'MEAL Lead', 'Operations/Admin', 'Project Officer']);

// e() is used below but was only defined by the MVC helpers.
if (!function_exists('e')) {
    function e($v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}

$event_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($event_id <= 0) {
    send_notification($_SESSION['user_id'] ?? 0, 'Invalid event ID', 'danger');
    header('Location: events');
    exit();
}

$stmt = $conn->prepare("\n    SELECT e.*, p.project_name, p.project_code, pr.program_name\n    FROM hub_events e\n    LEFT JOIN projects p ON e.project_id = p.project_id\n    LEFT JOIN programs pr ON e.program_id = pr.id\n    WHERE e.event_id = ?\n    LIMIT 1\n");
$stmt->bind_param('i', $event_id);
$stmt->execute();
$event = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$event) {
    send_notification($_SESSION['user_id'] ?? 0, 'Event not found', 'danger');
    header('Location: events');
    exit();
}

$eventDays = [];
if (!empty($event['event_days'])) {
    $decoded = json_decode((string)$event['event_days'], true);
    if (is_array($decoded)) {
        foreach ($decoded as $day) {
            if ($day && strtotime($day)) {
                $eventDays[] = date('Y-m-d', strtotime($day));
            }
        }
    }
}
if (empty($eventDays) && !empty($event['event_date'])) {
    $eventDays[] = date('Y-m-d', strtotime($event['event_date']));
}
$eventDays = array_values(array_unique($eventDays));
sort($eventDays);

$selected_day = trim((string)($_GET['day'] ?? ''));
if ($selected_day === '' || !in_array($selected_day, $eventDays, true)) {
    $selected_day = $eventDays[0] ?? date('Y-m-d');
}

// Show names as they are now on the user / participant records.
ev_links_ensure_schema($conn);
// YSA-Create events also record the company each attendee plans to start.
$eaIsYsa = ev_attendance_layout($event, $conn) === 'ysa';
ev_refresh_event_names($conn, (int)$event_id);

$attendance_records = [];
$stmt = $conn->prepare("\n    SELECT er.*, b.beneficiary_id AS is_beneficiary\n    FROM event_registrations er\n    LEFT JOIN beneficiaries b ON er.beneficiary_id = b.beneficiary_id\n    WHERE er.event_id = ?\n      AND (er.attendance_date = ? OR er.attendance_date IS NULL)\n    ORDER BY er.attendee_name ASC\n");
$stmt->bind_param('is', $event_id, $selected_day);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $attendance_records[] = $row;
}
$stmt->close();

$project_beneficiaries = [];
if (!empty($event['project_id'])) {
    $stmt = $conn->prepare("\n        SELECT DISTINCT b.beneficiary_id, b.first_name, b.last_name, b.phone, b.email\n        FROM beneficiaries b\n        INNER JOIN project_beneficiaries pb ON b.beneficiary_id = pb.beneficiary_id\n        WHERE pb.project_id = ?\n          AND pb.status = 'Active'\n          AND b.beneficiary_id NOT IN (\n              SELECT beneficiary_id\n              FROM event_registrations\n              WHERE event_id = ?\n                AND attendance_date = ?\n                AND beneficiary_id IS NOT NULL\n          )\n        ORDER BY b.first_name, b.last_name\n    ");
    $project_id = (int)$event['project_id'];
    $stmt->bind_param('iis', $project_id, $event_id, $selected_day);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $project_beneficiaries[] = $row;
    }
    $stmt->close();
}

$total_registered = count($attendance_records);
$total_attended = count(array_filter($attendance_records, fn($a) => ($a['registration_status'] ?? '') === 'Attended'));
$total_no_show = count(array_filter($attendance_records, fn($a) => ($a['registration_status'] ?? '') === 'No Show'));
$attendance_rate = $total_registered > 0 ? ($total_attended / $total_registered * 100) : 0;
$feedback_scores = array_filter(array_column($attendance_records, 'feedback_score'));
$avg_feedback = !empty($feedback_scores) ? array_sum($feedback_scores) / count($feedback_scores) : 0;

$update_attendee = null;
if (isset($_GET['update'])) {
    $registration_id = (int)$_GET['update'];
    $stmt = $conn->prepare("SELECT * FROM event_registrations WHERE registration_id = ? AND event_id = ? LIMIT 1");
    $stmt->bind_param('ii', $registration_id, $event_id);
    $stmt->execute();
    $update_attendee = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

$status_badges = [
    'Registered' => 'warning',
    'Attended'   => 'success',
    'No Show'    => 'danger'
];
// Rows to correct after an upload (includes/event-attendance-process.php).
$upload_result = $_SESSION['attendance_upload'] ?? null;
unset($_SESSION['attendance_upload']);
if (!is_array($upload_result) || (int)$upload_result['event_id'] !== $event_id
    || !($upload_result['errors'] || $upload_result['notes'] || $upload_result['ignored'] || $upload_result['other_sheets'])) {
    $upload_result = null;
}
$process_url = 'includes/event-attendance-process.php?id=' . (int)$event_id . '&day=' . urlencode($selected_day);
?>

<style>
/* Event attendance: event facts grid, action rows and modal pick-list. */
.ea-info-title { margin: 0; }
.ea-info-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(200px, 100%), 1fr)); gap: var(--space-5); margin-top: var(--space-5); }
.ea-day-bar { margin-bottom: 0; }
.ea-day-field { min-width: 260px; }
.ea-actions { display: flex; gap: var(--space-2); flex-wrap: wrap; }
.ea-bulk-actions { margin-bottom: var(--space-4); }
.ea-tag-sm { font-size: 10px; }
.ea-signature { display: block; max-width: 140px; max-height: 48px; margin-top: 4px; background: #fff; border: 1px solid var(--border); border-radius: var(--radius-sm); padding: 2px 4px; }
.ea-modal-md { max-width: 600px; }
.ea-modal-lg { max-width: 700px; }
.ea-pick-list { max-height: 400px; overflow-y: auto; border: 1px solid var(--border); border-radius: var(--radius-sm); padding: var(--space-4); }
.ea-pick-all { display: flex; align-items: center; gap: var(--space-2); margin-bottom: var(--space-4); }
.ea-pick-item { padding: var(--space-2) var(--space-3); margin-bottom: var(--space-2); background: var(--surface-hover); border-radius: var(--radius-sm); }
.ea-pick-item label { display: flex; gap: var(--space-2); cursor: pointer; }
.ea-modal-footer-gap { margin-top: var(--space-5); }
.ea-edit-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(220px, 100%), 1fr)); gap: 0 var(--space-4); }
.ea-edit-section { margin: var(--space-4) 0 var(--space-3); font-size: 13px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; color: var(--text-muted); }
.ea-edit-note { font-size: 12px; color: var(--text-muted); margin: 0 0 var(--space-3); }
.ea-check { display: flex; align-items: center; gap: var(--space-2); font-weight: normal; }
.ea-attendee-box { margin-bottom: var(--space-5); padding: var(--space-4); background: var(--surface-hover); border-radius: var(--radius-sm); }
</style>

<div class="page-stack">
<div class="page-hero">
    <div>
        <h1><i class="fas fa-calendar-check" aria-hidden="true"></i> Event Attendance</h1>
        <p>Register attendees, mark attendance day by day and record feedback for this event.</p>
    </div>
    <div class="hero-actions">
        <a href="events" class="btn"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to Events</a>
        <a href="event-report?id=<?= (int)$event_id ?>" class="btn btn-primary"><i class="fas fa-chart-column" aria-hidden="true"></i> Full report</a>
        <a href="event-report?id=<?= (int)$event_id ?>&amp;export=xlsx" class="btn" title="One Excel file with a separate sheet for each day"><i class="fas fa-file-excel" aria-hidden="true"></i> Export Excel (sheet per day)</a>
        <a href="<?= e($process_url) ?>&export=pdf" class="btn" target="_blank"><i class="fas fa-file-pdf" aria-hidden="true"></i> Export PDF</a>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h3><i class="fas fa-circle-info" aria-hidden="true"></i> Event Information</h3>
        <span class="badge badge-<?= $event['event_status'] === 'Completed' ? 'success' : ($event['event_status'] === 'Ongoing' ? 'info' : 'warning') ?>"><?= e($event['event_status']) ?></span>
    </div>
    <div class="card-body">
        <h2 class="ea-info-title"><?= e($event['event_title']) ?></h2>
        <div class="ea-info-grid">
            <div><div class="cell-muted">Event Type</div><strong><?= e($event['event_type']) ?></strong></div>
            <div><div class="cell-muted">Selected Day</div><strong><?= e(date('d M Y', strtotime($selected_day))) ?></strong></div>
            <div><div class="cell-muted">Time</div><strong><?= !empty($event['start_time']) ? e(date('h:i A', strtotime($event['start_time']))) : 'TBA' ?><?= !empty($event['end_time']) ? ' - ' . e(date('h:i A', strtotime($event['end_time']))) : '' ?></strong></div>
            <div><div class="cell-muted">Venue</div><strong><?= e($event['venue'] ?? 'TBA') ?></strong></div>
            <div><div class="cell-muted">Organizer</div><strong><?= e($event['organizer'] ?? 'N/A') ?></strong></div>
            <?php if (!empty($event['project_name'])): ?>
                <div><div class="cell-muted">Project</div><strong><?= e(($event['project_code'] ?? '') . ' - ' . $event['project_name']) ?></strong></div>
            <?php elseif (!empty($event['program_name'])): ?>
                <div><div class="cell-muted">Program</div><strong><?= e($event['program_name']) ?></strong></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <form method="GET" class="filters-bar ea-day-bar" aria-label="Attendance day">
            <input type="hidden" name="id" value="<?= (int)$event_id ?>">
            <div class="form-group ea-day-field">
                <label class="form-label">Attendance Day</label>
                <select name="day" class="form-control" onchange="this.form.submit()">
                    <?php foreach ($eventDays as $day): ?>
                        <option value="<?= e($day) ?>" <?= $selected_day === $day ? 'selected' : '' ?>><?= e(date('l, d M Y', strtotime($day))) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button class="btn btn-primary" type="submit"><i class="fas fa-filter"></i> View Day</button>
            <a class="btn btn-secondary" href="<?= e('event-report?' . http_build_query(['id' => (int)$event_id, 'export' => 'daily', 'day' => $selected_day, 'who' => 'attended', 'format' => 'pdf'])) ?>" title="People marked Attended on this day"><i class="fas fa-file-pdf"></i> Download attendance list</a>
            <a class="btn btn-secondary" href="<?= e('event-report?' . http_build_query(['id' => (int)$event_id, 'export' => 'daily', 'day' => $selected_day, 'who' => 'attended', 'format' => 'pdf', 'preview' => '1'])) ?>" target="_blank" rel="noopener" title="Preview the attendance list in a new tab"><i class="fas fa-eye"></i> Preview</a>
            <a class="btn btn-secondary" href="<?= e('event-report?' . http_build_query(['id' => (int)$event_id, 'export' => 'daily', 'day' => $selected_day, 'who' => 'attended', 'format' => 'csv'])) ?>" title="Attendance list as CSV"><i class="fas fa-file-csv"></i> CSV</a>
            <a class="btn btn-secondary" href="<?= e('event-report?' . http_build_query(['id' => (int)$event_id, 'export' => 'daily', 'day' => $selected_day, 'who' => 'all', 'format' => 'pdf'])) ?>" title="Everyone registered for this day, e.g. to print as a sign-in sheet"><i class="fas fa-list-check"></i> Sign-in sheet</a>
        </form>
    </div>
</div>

<?php if ($upload_result): ?>
<div class="card" id="uploadResult">
    <div class="card-header"><h3><i class="fas fa-file-excel" aria-hidden="true"></i> Upload results to check</h3></div>
    <div class="card-body">
        <?php foreach (['errors' => 'These rows were not uploaded. Correct them in your file and upload it again; people already on the list are not added twice.', 'notes' => 'These rows were uploaded, but need a check:'] as $part => $intro): ?>
            <?php if ($upload_result[$part]): ?>
                <p><?= e($intro) ?></p>
                <ul>
                    <?php foreach ($upload_result[$part] as $number => $text): ?><li><strong>Row <?= (int)$number ?>:</strong> <?= e($text) ?></li><?php endforeach; ?>
                    <?php if ($part === 'errors' && $upload_result['more'] > 0): ?><li>and <?= (int)$upload_result['more'] ?> more.</li><?php endif; ?>
                </ul>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if ($upload_result['ignored']): ?><p>Columns not used: <?= e(implode(', ', $upload_result['ignored'])) ?>.</p><?php endif; ?>
        <?php if ($upload_result['other_sheets']): ?><p>Only the sheet "<?= e($upload_result['sheet']) ?>" was read. Not read: <?= e(implode(', ', $upload_result['other_sheets'])) ?>. Upload each day's list separately.</p><?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div class="stats-grid reports-stats">
    <div class="stat-card">
        <div class="stat-icon bg-blue"><i class="fas fa-users" aria-hidden="true"></i></div>
        <div class="stat-info">
            <span class="stat-label">Registered Today</span>
            <span class="stat-value"><?= $total_registered ?></span>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon bg-green"><i class="fas fa-user-check" aria-hidden="true"></i></div>
        <div class="stat-info">
            <span class="stat-label">Attended Today</span>
            <span class="stat-value"><?= $total_attended ?></span>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon bg-primary"><i class="fas fa-user-times" aria-hidden="true"></i></div>
        <div class="stat-info">
            <span class="stat-label">No Show Today</span>
            <span class="stat-value"><?= $total_no_show ?></span>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon bg-purple"><i class="fas fa-percentage" aria-hidden="true"></i></div>
        <div class="stat-info">
            <span class="stat-label">Attendance Rate</span>
            <span class="stat-value"><?= number_format($attendance_rate, 1) ?>%</span>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon bg-amber"><i class="fas fa-star" aria-hidden="true"></i></div>
        <div class="stat-info">
            <span class="stat-label">Average Feedback</span>
            <span class="stat-value"><?= $avg_feedback > 0 ? number_format($avg_feedback, 1) : 'N/A' ?></span>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h3><i class="fas fa-list-check"></i> Attendance List - <?= e(date('d M Y', strtotime($selected_day))) ?></h3>
        <div class="ea-actions">
            <button onclick="openModal('addAttendeeModal')" class="btn btn-primary" type="button"><i class="fas fa-user-plus"></i> Add Attendee</button>
            <?php if (!empty($project_beneficiaries)): ?>
                <button onclick="openModal('bulkRegisterModal')" class="btn btn-secondary" type="button"><i class="fas fa-users"></i> Bulk Register</button>
            <?php endif; ?>
            <button onclick="window.location.href='download-attendance-template?event_id=<?= (int)$event_id ?>&day=<?= e($selected_day) ?>'" class="btn btn-info" type="button"><i class="fas fa-download"></i> Excel Template</button>
            <button onclick="openModal('uploadListModal')" class="btn btn-info" type="button"><i class="fas fa-file-excel"></i> Upload Excel List</button>
            <button onclick="window.print()" class="btn btn-secondary" type="button"><i class="fas fa-print"></i> Print</button>
        </div>
    </div>

    <div class="card-body">
        <?php if (empty($attendance_records)): ?>
            <div class="empty-state">
                <i class="fas fa-users" aria-hidden="true"></i>
                <h4>No Attendees Registered for This Day</h4>
                <p>Add attendees to start tracking attendance for <?= e(date('d M Y', strtotime($selected_day))) ?>.</p>
            </div>
        <?php else: ?>
            <form method="POST" action="<?= e($process_url) ?>" id="attendanceBulkForm">
                <input type="hidden" name="event_id" value="<?= (int)$event_id ?>">
                <input type="hidden" name="attendance_date" value="<?= e($selected_day) ?>">
                <div class="ea-actions ea-bulk-actions">
                    <button type="submit" name="bulk_mark_selected_attended" class="btn btn-primary" onclick="return ensureSelectedAttendees();"><i class="fas fa-user-check"></i> Mark Selected Attended</button>
                    <button type="submit" name="bulk_mark_all_attended" class="btn btn-warning" onclick="return confirm('Mark all attendees for this day as Attended?');"><i class="fas fa-check-double"></i> Mark All Attended</button>
                </div>
                <?php $canBulkDeleteAttendance = ims_allowed('event_attendance.delete', ['Administrator', 'Operations/Admin'], 'Delete event attendance records'); ?>
                <div class="table-responsive">
                    <table class="table"<?php if ($canBulkDeleteAttendance): ?> data-bulk-delete="<?= e($process_url) ?>" data-bulk-delete-method="GET" data-bulk-delete-fields='{"delete":"{id}"}' data-bulk-delete-label="attendee|attendees"<?php endif; ?>>
                        <thead>
                        <tr>
                            <th><input type="checkbox" id="selectAllAttendance" onclick="toggleAttendanceSelectAll()"></th>
                            <th>#</th><th>Name</th><th>Day</th><th>Contact</th><th>Organisation</th><th>Refugee</th><th>Status</th><th>Feedback</th><th>Actions</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php $count = 1; foreach ($attendance_records as $record): $badge = $status_badges[$record['registration_status']] ?? 'secondary'; ?>
                            <tr<?= $canBulkDeleteAttendance ? ' data-row-id="' . (int)$record['registration_id'] . '"' : '' ?>>
                                <td><input type="checkbox" name="registration_ids[]" value="<?= (int)$record['registration_id'] ?>" class="attendance-checkbox"></td>
                                <td><?= $count++ ?></td>
                                <td><strong><?= e($record['attendee_name']) ?></strong><?php if (!empty($record['is_beneficiary'])): ?><br><span class="badge badge-info ea-tag-sm">Participant</span><?php endif; ?><?php if (!empty($record['is_pwd'])): ?><br><span class="badge badge-warning ea-tag-sm" title="Person with a disability"><i class="fas fa-wheelchair" aria-hidden="true"></i> PWD<?= !empty($record['pwd_type']) ? ': ' . e($record['pwd_type']) : '' ?></span><?php endif; ?><?php if (array_key_exists('photo_consent', $record)): ?><br><span class="badge <?= !empty($record['photo_consent']) ? 'badge-success' : 'badge-secondary' ?> ea-tag-sm"><i class="fas fa-camera" aria-hidden="true"></i> <?= !empty($record['photo_consent']) ? 'Photo consent' : 'No photo consent' ?></span><?php endif; ?><?php if (!empty($record['signature_path'])): ?><br><a href="<?= e(ims_upload_url($record['signature_path'])) ?>" target="_blank" rel="noopener" class="badge badge-primary ea-tag-sm" title="<?= e(ev_signature_method_label($record['signature_method'] ?? '') . (!empty($record['signed_at']) ? ' | ' . date('d M Y H:i', strtotime((string)$record['signed_at'])) : '')) ?>"><i class="fas fa-signature" aria-hidden="true"></i> Signed</a><br><img src="<?= e(ims_upload_url($record['signature_path'])) ?>" alt="Signature of <?= e($record['attendee_name']) ?>" class="ea-signature" loading="lazy"><?php endif; ?></td>
                                <td><?= e(date('d M Y', strtotime($record['attendance_date'] ?: $selected_day))) ?></td>
                                <td>
                                    <?php if (!empty($record['phone'])): ?><i class="fas fa-phone"></i> <?= e($record['phone']) ?><br><?php endif; ?>
                                    <?php if (!empty($record['email'])): ?><i class="fas fa-envelope"></i> <?= e($record['email']) ?><?php endif; ?>
                                    <?php if (empty($record['phone']) && empty($record['email'])): ?><span class="cell-muted">-</span><?php endif; ?>
                                </td>
                                <td><?= e(($record['organization'] ?? '') !== '' ? $record['organization'] : '-') ?><?php if (trim((string)($record['planned_company'] ?? '')) !== ''): ?><br><small class="cell-muted" title="Company they plan to start">Planning: <?= e($record['planned_company']) ?></small><?php endif; ?></td>
                                <td><?= isset($record['is_refugee']) ? ((int)$record['is_refugee'] === 1 ? 'Yes' : 'No') : '<span class="cell-muted" title="Not asked or not answered">-</span>' ?></td>
                                <td><span class="badge badge-<?= e($badge) ?>"><?= e($record['registration_status']) ?></span><?php if (($record['attendance_status'] ?? '') === 'Checked In' && !empty($record['check_in_time'])): ?><br><span class="badge badge-info ea-tag-sm" title="Checked in with the emailed QR code (arrival only)"><i class="fas fa-door-open" aria-hidden="true"></i> Arrived <?= e(date('H:i', strtotime((string)$record['check_in_time']))) ?></span><?php endif; ?><?php if (!empty($record['attendance_confirmed_at'])): ?><br><span class="badge badge-success ea-tag-sm" title="Confirmed by scanning the event QR code again"><i class="fas fa-qrcode" aria-hidden="true"></i> Confirmed <?= e(date('H:i', strtotime((string)$record['attendance_confirmed_at']))) ?></span><?php endif; ?></td>
                                <td>
                                    <?php if (!empty($record['feedback_score'])): ?>
                                        <?= (int)$record['feedback_score'] ?>/5<?php if (!empty($record['feedback_comments'])): ?><br><small><i class="fas fa-comment"></i> Has feedback</small><?php endif; ?>
                                    <?php else: ?><span class="cell-muted">-</span><?php endif; ?>
                                </td>
                                <td>
                                    <div class="table-actions">
                                        <a href="?id=<?= (int)$event_id ?>&day=<?= e($selected_day) ?>&update=<?= (int)$record['registration_id'] ?>" class="btn btn-info btn-sm" title="Edit attendee details and attendance" aria-label="Edit attendee"><i class="fas fa-edit"></i></a>
                                        <?php if (ims_allowed('event_attendance.delete', ['Administrator', 'Operations/Admin'], 'Delete event attendance records')): ?>
                                            <a href="javascript:void(0)" onclick="confirmDelete(<?= htmlspecialchars(json_encode((string)($record['attendee_name'])), ENT_QUOTES, 'UTF-8') ?>, '<?= e($process_url) ?>&delete=<?= (int)$record['registration_id'] ?>&csrf_token=<?= e(urlencode(csrf_token())) ?>')" class="btn btn-danger btn-sm"><i class="fas fa-trash"></i></a>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>
</div><!-- /.page-stack -->

<div id="addAttendeeModal" class="modal">
    <div class="modal-content">
        <div class="modal-header"><h3>Add Attendee</h3><span class="close" onclick="closeModal('addAttendeeModal')"><i class="fas fa-times" aria-hidden="true"></i></span></div>
        <div class="modal-body">
            <form method="POST" action="<?= e($process_url) ?>">
                <input type="hidden" name="event_id" value="<?= (int)$event_id ?>">
                <input type="hidden" name="attendance_date" value="<?= e($selected_day) ?>">
                <div class="form-group"><label class="required">Attendance Day</label><input type="date" class="form-control" value="<?= e($selected_day) ?>" disabled></div>
                <div class="form-group"><label class="required">Attendee Name</label><input type="text" name="attendee_name" class="form-control" required></div>
                <div class="form-row"><div class="form-group"><label>Phone</label><input type="tel" name="phone" class="form-control"></div><div class="form-group"><label>Email</label><input type="email" name="email" class="form-control"></div></div>
                <div class="form-row"><div class="form-group"><label class="required">Organisation / Company</label><input type="text" name="organization" class="form-control" maxlength="255" required placeholder="Write &quot;Individual&quot; if none"></div><div class="form-group"><label>Refugee</label><select name="is_refugee" class="form-control"><option value="">Not given</option><option value="Yes">Yes</option><option value="No">No</option></select></div></div>
                <div class="form-group"><label class="required">Status</label><select name="registration_status" class="form-control" required><option value="Registered">Registered</option><option value="Attended">Attended</option><option value="No Show">No Show</option></select></div>
                <input type="hidden" name="beneficiary_id" value="">
                <div class="modal-footer"><button type="button" onclick="closeModal('addAttendeeModal')" class="btn btn-secondary">Cancel</button><button type="submit" name="add_attendee" class="btn btn-primary"><i class="fas fa-save"></i> Add Attendee</button></div>
            </form>
        </div>
    </div>
</div>

<?php if (!empty($project_beneficiaries)): ?>
<div id="bulkRegisterModal" class="modal">
    <div class="modal-content ea-modal-lg">
        <div class="modal-header"><h3>Bulk Register Project Participants</h3><span class="close" onclick="closeModal('bulkRegisterModal')"><i class="fas fa-times" aria-hidden="true"></i></span></div>
        <div class="modal-body">
            <form method="POST" action="<?= e($process_url) ?>">
                <input type="hidden" name="event_id" value="<?= (int)$event_id ?>">
                <input type="hidden" name="attendance_date" value="<?= e($selected_day) ?>">
                <div class="alert alert-info"><i class="fas fa-info-circle"></i> Register selected participants for <?= e(date('d M Y', strtotime($selected_day))) ?>.</div>
                <div class="ea-pick-list">
                    <label class="ea-pick-all"><input type="checkbox" id="selectAllBeneficiaries" onclick="toggleBeneficiarySelectAll()"><strong>Select All (<?= count($project_beneficiaries) ?> participants)</strong></label>
                    <?php foreach ($project_beneficiaries as $beneficiary): ?>
                        <div class="ea-pick-item">
                            <label>
                                <input type="checkbox" name="beneficiaries[]" value="<?= (int)$beneficiary['beneficiary_id'] ?>" class="beneficiary-checkbox">
                                <div><strong><?= e(($beneficiary['first_name'] ?? '') . ' ' . ($beneficiary['last_name'] ?? '')) ?></strong><br><small><?= !empty($beneficiary['phone']) ? '<i class="fas fa-phone"></i> ' . e($beneficiary['phone']) : '' ?><?= !empty($beneficiary['email']) ? ' <i class="fas fa-envelope"></i> ' . e($beneficiary['email']) : '' ?></small></div>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="modal-footer ea-modal-footer-gap"><button type="button" onclick="closeModal('bulkRegisterModal')" class="btn btn-secondary">Cancel</button><button type="submit" name="bulk_register" class="btn btn-primary"><i class="fas fa-users"></i> Register Selected</button></div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<div id="uploadListModal" class="modal">
    <div class="modal-content ea-modal-md">
        <div class="modal-header"><h3><i class="fas fa-file-excel" aria-hidden="true"></i> Upload Attendance List</h3><span class="close" onclick="closeModal('uploadListModal')"><i class="fas fa-times" aria-hidden="true"></i></span></div>
        <div class="modal-body">
            <form method="POST" action="<?= e($process_url) ?>" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <input type="hidden" name="event_id" value="<?= (int)$event_id ?>">
                <input type="hidden" name="attendance_date" value="<?= e($selected_day) ?>">
                <p>The list is saved for <strong><?= e(date('l, d M Y', strtotime($selected_day))) ?></strong>. To use another day, close this window and change the attendance day first.</p>
                <div class="form-group">
                    <label class="required" for="attendanceFile">Excel or CSV file</label>
                    <input type="file" id="attendanceFile" name="attendance_file" class="form-control" accept=".xlsx,.xls,.csv" required>
                    <p class="form-hint">Use the <a href="download-attendance-template">Excel template</a> or your own sheet with a "Name" heading. Largest file: <?= e((string)ini_get('upload_max_filesize')) ?>.</p>
                </div>
                <div class="form-group">
                    <label for="defaultStatus">People without a status in the file are</label>
                    <select id="defaultStatus" name="default_status" class="form-control">
                        <option value="Attended">Attended</option>
                        <option value="Registered">Registered</option>
                        <option value="No Show">No Show</option>
                    </select>
                </div>
                <p class="form-hint">People already on this day's list are updated, not added twice. Details already recorded are kept.</p>
                <div class="modal-footer"><button type="button" onclick="closeModal('uploadListModal')" class="btn btn-secondary">Cancel</button><button type="submit" name="upload_attendance" value="1" class="btn btn-primary"><i class="fas fa-upload" aria-hidden="true"></i> Upload List</button></div>
            </form>
        </div>
    </div>
</div>

<div id="updateStatusModal" class="modal">
    <div class="modal-content ea-modal-lg">
        <div class="modal-header"><h3>Edit Attendee</h3><span class="close" onclick="closeModal('updateStatusModal')"><i class="fas fa-times" aria-hidden="true"></i></span></div>
        <div class="modal-body">
            <?php if ($update_attendee):
                $ua = $update_attendee;
                $uaHasDg = array_key_exists('designation', $ua) && array_key_exists('gender', $ua);
                $uaHasPwd = array_key_exists('is_pwd', $ua);
                $uaGender = (string)($ua['gender'] ?? '');
            ?>
                <form method="POST" action="<?= e($process_url) ?>">
                    <input type="hidden" name="event_id" value="<?= (int)$event_id ?>">
                    <input type="hidden" name="registration_id" value="<?= (int)$ua['registration_id'] ?>">
                    <input type="hidden" name="attendance_date" value="<?= e($selected_day) ?>">
                    <div class="ea-attendee-box"><h4><?= e($ua['attendee_name']) ?></h4><p><i class="fas fa-calendar-day"></i> <?= e(date('d M Y', strtotime($selected_day))) ?><?= !empty($ua['registered_at']) ? ' | registered ' . e(date('d M Y H:i', strtotime((string)$ua['registered_at']))) : '' ?></p></div>

                    <div class="ea-edit-section">Attendee details</div>
                    <p class="ea-edit-note">Correct mistakes the attendee made when registering. These corrections stay on this sheet, the report and the PDFs, and are not overwritten from the user or participant record.<?php if (!empty($ua['beneficiary_id'])): ?> To change the participant's own record, edit them in Participants.<?php endif; ?></p>
                    <div class="ea-edit-grid">
                        <div class="form-group"><label class="required" for="ua_name">Full name</label><input type="text" id="ua_name" name="attendee_name" class="form-control" maxlength="255" required value="<?= e($ua['attendee_name'] ?? '') ?>"></div>
                        <div class="form-group"><label for="ua_email">Email</label><input type="email" id="ua_email" name="email" class="form-control" maxlength="255" value="<?= e($ua['email'] ?? '') ?>"></div>
                        <div class="form-group"><label for="ua_phone">Phone</label><input type="text" id="ua_phone" name="phone" class="form-control" maxlength="50" value="<?= e($ua['phone'] ?? '') ?>"></div>
                        <div class="form-group"><label for="ua_org">Organisation</label><input type="text" id="ua_org" name="organization" class="form-control" maxlength="255" value="<?= e($ua['organization'] ?? '') ?>"></div>
                        <?php if (array_key_exists('planned_company', $ua) && ($eaIsYsa || trim((string)($ua['planned_company'] ?? '')) !== '')): ?>
                            <div class="form-group"><label for="ua_planned">Company planning to start</label><input type="text" id="ua_planned" name="planned_company" class="form-control" maxlength="255" value="<?= e($ua['planned_company'] ?? '') ?>"></div>
                        <?php endif; ?>
                        <?php if ($uaHasDg): ?>
                            <div class="form-group"><label for="ua_designation">Designation</label><input type="text" id="ua_designation" name="designation" class="form-control" maxlength="150" value="<?= e($ua['designation'] ?? '') ?>"></div>
                            <div class="form-group"><label for="ua_gender">Gender</label><select id="ua_gender" name="gender" class="form-control"><option value="">Not given</option><?php foreach (ev_genders() as $g): ?><option value="<?= e($g) ?>" <?= strcasecmp($uaGender, $g) === 0 ? 'selected' : '' ?>><?= e($g) ?></option><?php endforeach; ?></select></div>
                        <?php endif; ?>
                    </div>
                    <?php if (array_key_exists('district', $ua)): require_once __DIR__ . '/includes/application-forms.php'; ?>
                        <div class="ea-edit-grid">
                            <div class="form-group"><label for="ua_district">District / Location</label><input type="text" id="ua_district" name="district" class="form-control" maxlength="100" list="uaDistricts" autocomplete="off" value="<?= e($ua['district'] ?? '') ?>"><datalist id="uaDistricts"><?php foreach (apf_uganda_districts() as $d): ?><option value="<?= e($d) ?>"></option><?php endforeach; ?></datalist></div>
                        </div>
                    <?php endif; ?>
                    <?php if (array_key_exists('is_refugee', $ua)): $uaRefugee = ev_yes_no($ua['is_refugee']); ?>
                        <div class="ea-edit-grid">
                            <div class="form-group"><label for="ua_refugee">Refugee</label><select id="ua_refugee" name="is_refugee" class="form-control"><option value="">Not given</option><option value="Yes" <?= $uaRefugee === 1 ? 'selected' : '' ?>>Yes</option><option value="No" <?= $uaRefugee === 0 ? 'selected' : '' ?>>No</option></select></div>
                        </div>
                    <?php endif; ?>
                    <?php if ($uaHasPwd): ?>
                        <div class="ea-edit-grid">
                            <div class="form-group"><label class="ea-check"><input type="checkbox" name="is_pwd" value="1" id="ua_is_pwd" <?= !empty($ua['is_pwd']) ? 'checked' : '' ?>> Person with a disability</label></div>
                            <div class="form-group" id="ua_pwd_type_wrap"><label for="ua_pwd_type">Type of disability</label><select id="ua_pwd_type" name="pwd_type" class="form-control"><option value="">Select type</option><?php foreach (ev_pwd_types() as $t): ?><option value="<?= e($t) ?>" <?= ($ua['pwd_type'] ?? '') === $t ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></div>
                        </div>
                        <?php if (array_key_exists('photo_consent', $ua)): ?>
                            <div class="form-group"><label class="ea-check"><input type="checkbox" name="photo_consent" value="1" <?= !empty($ua['photo_consent']) ? 'checked' : '' ?>> Agrees to be photographed</label></div>
                        <?php endif; ?>
                    <?php endif; ?>

                    <div class="ea-edit-section">Attendance</div>
                    <div class="ea-edit-grid">
                        <div class="form-group"><label class="required">Attendance Status</label><select name="registration_status" class="form-control" required><?php foreach (['Registered','Attended','No Show'] as $status): ?><option value="<?= e($status) ?>" <?= ($ua['registration_status'] ?? '') === $status ? 'selected' : '' ?>><?= e($status) ?></option><?php endforeach; ?></select></div>
                        <div class="form-group"><label>Feedback Score</label><select name="feedback_score" class="form-control"><option value="">Not rated</option><?php for ($i = 5; $i >= 1; $i--): ?><option value="<?= $i ?>" <?= (int)($ua['feedback_score'] ?? 0) === $i ? 'selected' : '' ?>><?= $i ?>/5</option><?php endfor; ?></select></div>
                    </div>
                    <div class="form-group"><label>Feedback Comments</label><textarea name="feedback_comments" class="form-control" rows="3"><?= e($ua['feedback_comments'] ?? '') ?></textarea></div>
                    <div class="modal-footer"><button type="button" onclick="closeModal('updateStatusModal')" class="btn btn-secondary">Cancel</button><button type="submit" name="update_status" class="btn btn-primary"><i class="fas fa-save"></i> Save Changes</button></div>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
function toggleBeneficiarySelectAll() {
    const selectAll = document.getElementById('selectAllBeneficiaries');
    document.querySelectorAll('.beneficiary-checkbox').forEach(cb => cb.checked = selectAll.checked);
}
function toggleAttendanceSelectAll() {
    const selectAll = document.getElementById('selectAllAttendance');
    document.querySelectorAll('.attendance-checkbox').forEach(cb => cb.checked = selectAll.checked);
}
function ensureSelectedAttendees() {
    const selected = document.querySelectorAll('.attendance-checkbox:checked').length;
    if (selected === 0) {
        alert('Please select at least one attendee to mark as attended.');
        return false;
    }
    return confirm('Mark selected attendee(s) as Attended?');
}
<?php if ($update_attendee): ?>
window.addEventListener('DOMContentLoaded', function() {
    openModal('updateStatusModal');
    const pwd = document.getElementById('ua_is_pwd');
    const wrap = document.getElementById('ua_pwd_type_wrap');
    if (pwd && wrap) {
        const sync = () => {
            wrap.style.display = pwd.checked ? '' : 'none';
            document.getElementById('ua_pwd_type').required = pwd.checked;
        };
        pwd.addEventListener('change', sync);
        sync();
    }
});
<?php endif; ?>
</script>

<?php include 'includes/footer.php'; ?>
