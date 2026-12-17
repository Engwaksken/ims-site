<?php
// Blank Excel attendance list, to fill in and upload on /event-attendance.
require_once 'includes/config.php';

check_role(['Administrator', 'Programs Lead', 'MEAL Lead', 'Project Officer', 'Operations/Admin']);

require_once __DIR__ . '/includes/attendance-import.php';

ati_download_template('event_attendance_template_' . date('Y-m-d'));
