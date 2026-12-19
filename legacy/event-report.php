<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Event registration & attendance report
|--------------------------------------------------------------------------
| One event across all its days: who registered, who attended (QR check-in,
| self-confirmation from the reminders, or marked by staff), who said they
| could not come, and who never answered. Same filters drive the page, the
| CSV export (?export=csv) and the PDF export (?export=pdf).
*/

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/event-reminders.php';
require_once __DIR__ . '/includes/event-links.php';
require_once __DIR__ . '/includes/event-people-sync.php';
require_once __DIR__ . '/includes/event-summary.php';

const EVENT_REPORT_ROLES = ['Administrator', 'Programs Lead', 'MEAL Lead', 'Operations/Admin', 'Project Officer', 'Program Director', 'Program Manager', 'Program Officer'];
check_role(EVENT_REPORT_ROLES);

$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

ev_links_ensure_schema($conn);
evr_ensure_schema($conn);

$eventId = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare(
    'SELECT e.*, p.project_name, pr.program_name
     FROM hub_events e
     LEFT JOIN projects p ON p.project_id = e.project_id
     LEFT JOIN programs pr ON pr.id = e.program_id
     WHERE e.event_id = ? LIMIT 1'
);
$stmt->bind_param('i', $eventId);
$stmt->execute();
$event = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$event) {
    $_SESSION['notification'] = ['message' => 'Event not found.', 'type' => 'danger'];
    header('Location: events');
    exit;
}

/*
|--------------------------------------------------------------------------
| Event days and filters
|--------------------------------------------------------------------------
*/
$days = [];
foreach ((array)json_decode((string)($event['event_days'] ?? ''), true) as $day) {
    if (is_string($day) && strtotime($day)) {
        $days[] = date('Y-m-d', strtotime($day));
    }
}
if (!$days && !empty($event['event_date'])) {
    $days[] = date('Y-m-d', strtotime((string)$event['event_date']));
}

$statuses = ['Registered', 'Attended', 'No Show', 'Cancelled'];
$responses = ['yes' => 'Said attending', 'no' => 'Said not attending', 'none' => 'No answer'];
$filters = [
    'day' => (string)($_GET['day'] ?? ''),
    'status' => in_array((string)($_GET['status'] ?? ''), $statuses, true) ? (string)$_GET['status'] : '',
    'response' => array_key_exists((string)($_GET['response'] ?? ''), $responses) ? (string)$_GET['response'] : '',
    // A district, or '-' for people whose district is not known.
    'location' => is_string($_GET['location'] ?? null) ? mb_substr(trim($_GET['location']), 0, 100) : '',
    'q' => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100),
];

/*
|--------------------------------------------------------------------------
| Data: every registration for the event (filtered in PHP; events are small)
|--------------------------------------------------------------------------
*/
ev_links_ensure_schema($conn);
// Names as they are now on the user / participant records (admins fix them there).
ev_refresh_event_names($conn, $eventId);
// Beneficiary gender fills the gap for registrations made before gender was asked.
$stmt = $conn->prepare('
    SELECT er.*, b.gender AS beneficiary_gender
    FROM event_registrations er
    LEFT JOIN beneficiaries b ON b.beneficiary_id = er.beneficiary_id
    WHERE er.event_id = ?
    ORDER BY er.attendance_date, er.attendee_name
');
$stmt->bind_param('i', $eventId);
$stmt->execute();
$all = ev_add_locations($conn, $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
$stmt->close();
$placeOf = static fn(array $r): string => $r['place'] !== '' ? $r['place'] : '-';
$locations = array_count_values(array_map($placeOf, $all));
ksort($locations, SORT_NATURAL | SORT_FLAG_CASE);

foreach ($all as $r) {
    $day = substr((string)($r['attendance_date'] ?? ''), 0, 10);
    if ($day !== '' && !in_array($day, $days, true)) {
        $days[] = $day;
    }
}
sort($days);
if ($filters['day'] !== '' && !in_array($filters['day'], $days, true)) {
    $filters['day'] = '';
}

$typeOf = static fn(array $r): string => !empty($r['member_id']) ? 'Member' : (!empty($r['beneficiary_id']) ? 'Participant' : 'Guest');
$fmt = static fn($dt, string $format = 'j M Y, H:i'): string => !empty($dt) && strtotime((string)$dt) ? date($format, strtotime((string)$dt)) : '';
$genderOf = static fn(array $r): string => trim((string)(($r['gender'] ?? '') ?: ($r['beneficiary_gender'] ?? '')));
$refYn = static fn(array $r): string => isset($r['is_refugee']) ? ((int)$r['is_refugee'] === 1 ? 'Y' : 'N') : ''; // '' = not asked
$pwdYn = static fn(array $r): string => !empty($r['is_pwd']) ? 'Y' : 'N';
// YSA-Create events list: Name, Company/Organisation, Company planning to start,
// Gender, Phone, Email, Disability (Yes/No), Refugee (Yes/No), Signature.
$isYsa = ev_attendance_layout($event) === 'ysa';
$yesNo = static fn(string $yn): string => $yn === 'Y' ? 'Yes' : ($yn === 'N' ? 'No' : '');
$ysaHead = ['#', 'Name', 'Name of Company/Organisation', 'Company planning to start', 'Gender', 'Phone Number', 'Email Address', 'Disability (Yes/No)', 'Refugee (Yes/No)'];
$ysaCells = static function (array $r) use ($genderOf, $pwdYn, $refYn, $yesNo): array {
    return [
        (string)($r['attendee_name'] ?? ''), (string)($r['organization'] ?? ''), (string)($r['planned_company'] ?? ''),
        $genderOf($r), (string)($r['phone'] ?? ''), (string)($r['email'] ?? ''), $yesNo($pwdYn($r)), $yesNo($refYn($r)),
    ];
};
/** One YSA attendance-list table row for the PDFs. */
$ysaPdfRow = static function (int $n, array $r) use ($ysaCells, $h): string {
    $c = $ysaCells($r);
    $sigUri = ev_signature_data_uri($r['signature_path'] ?? '');
    $row = '<tr><td class="num">' . $n . '</td><td><strong>' . $h($c[0]) . '</strong></td>';
    foreach ([1, 2, 3, 4, 5] as $k) {
        $row .= '<td>' . ($h($c[$k]) ?: '-') . '</td>';
    }
    return $row . '<td class="yn">' . ($h($c[6]) ?: '-') . '</td><td class="yn">' . ($h($c[7]) ?: '-') . '</td>'
        . '<td class="sig">' . ($sigUri !== '' ? '<img src="' . $sigUri . '" alt="Signature">' : '') . '</td></tr>';
};
$ysaPdfHead = '<tr>' . implode('', array_map(static fn($t) => '<th>' . htmlspecialchars($t, ENT_QUOTES, 'UTF-8') . '</th>', $ysaHead)) . '<th>Signature</th></tr>';

/** How the attendance outcome was recorded. */
$howRecorded = static function (array $r) use ($fmt): string {
    $arrived = ($r['attendance_status'] ?? '') === 'Checked In' ? $fmt($r['check_in_time'] ?? '', 'H:i') : '';
    if (!empty($r['attendance_confirmed_at'])) {
        return 'Scanned to confirm' . (($t = $fmt($r['attendance_confirmed_at'], 'H:i')) !== '' ? ' at ' . $t : '')
            . ($arrived !== '' ? ' (arrived ' . $arrived . ')' : '');
    }
    if (($r['attendance_status'] ?? '') === 'Checked In') {
        // Email QR check-in = arrival only (older records also set Attended).
        return ($r['registration_status'] ?? '') === 'Attended'
            ? 'QR check-in' . ($arrived !== '' ? ' at ' . $arrived : '')
            : 'Arrived' . ($arrived !== '' ? ' ' . $arrived : '') . ', not yet confirmed';
    }
    if (!empty($r['confirmation_response'])) {
        return 'Self: ' . ($r['confirmation_response'] === 'Attended' ? 'attending' : 'not attending')
            . (($t = $fmt($r['confirmed_at'] ?? '', 'j M, H:i')) !== '' ? ' (' . $t . ')' : '');
    }
    if (in_array($r['registration_status'] ?? '', ['Attended', 'No Show'], true)) {
        return 'Marked by staff';
    }

    return '';
};

$rows = array_values(array_filter($all, static function (array $r) use ($filters, $placeOf): bool {
    if ($filters['location'] !== '' && $placeOf($r) !== $filters['location']) {
        return false;
    }
    if ($filters['day'] !== '' && substr((string)($r['attendance_date'] ?? ''), 0, 10) !== $filters['day']) {
        return false;
    }
    if ($filters['status'] !== '' && ($r['registration_status'] ?? '') !== $filters['status']) {
        return false;
    }
    $response = (string)($r['confirmation_response'] ?? '');
    if ($filters['response'] === 'yes' && $response !== 'Attended') return false;
    if ($filters['response'] === 'no' && $response !== 'Not Attending') return false;
    if ($filters['response'] === 'none' && $response !== '') return false;
    if ($filters['q'] !== '') {
        $hay = mb_strtolower(($r['attendee_name'] ?? '') . ' ' . ($r['email'] ?? '') . ' ' . ($r['phone'] ?? '') . ' ' . ($r['organization'] ?? ''));
        if (!str_contains($hay, mb_strtolower($filters['q']))) return false;
    }
    return true;
}));

/** Totals for a set of registrations. */
$summarise = static function (array $set): array {
    $s = ['registered' => 0, 'attended' => 0, 'no_show' => 0, 'pending' => 0, 'cancelled' => 0, 'checked_in' => 0, 'said_yes' => 0, 'said_no' => 0, 'no_answer' => 0, 'pwd' => 0, 'refugee' => 0, 'photo_consent' => 0];
    foreach ($set as $r) {
        $status = (string)($r['registration_status'] ?? '');
        if ($status === 'Cancelled') {
            $s['cancelled']++;
            continue;
        }
        $s['registered']++;
        if ($status === 'Attended') $s['attended']++;
        elseif ($status === 'No Show') $s['no_show']++;
        else $s['pending']++;
        if (($r['attendance_status'] ?? '') === 'Checked In') $s['checked_in']++;
        $response = (string)($r['confirmation_response'] ?? '');
        if ($response === 'Attended') $s['said_yes']++;
        elseif ($response === 'Not Attending') $s['said_no']++;
        else $s['no_answer']++;
        if (!empty($r['is_pwd'])) $s['pwd']++;
        if (!empty($r['is_refugee'])) $s['refugee']++;
        if (!empty($r['photo_consent'])) $s['photo_consent']++;
    }
    $s['rate'] = $s['registered'] > 0 ? round($s['attended'] / $s['registered'] * 100, 1) : 0.0;

    return $s;
};

$totals = $summarise($rows);
$byDay = [];
foreach ($days as $day) {
    if ($filters['day'] === '' || $filters['day'] === $day) {
        $byDay[$day] = $summarise(array_filter($rows, static fn($r) => substr((string)($r['attendance_date'] ?? ''), 0, 10) === $day));
    }
}

$filterText = implode(' · ', array_filter([
    $filters['day'] !== '' ? 'Day: ' . date('j M Y', strtotime($filters['day'])) : 'All days',
    $filters['status'] !== '' ? 'Status: ' . $filters['status'] : '',
    $filters['response'] !== '' ? $responses[$filters['response']] : '',
    $filters['location'] !== '' ? 'District / Location: ' . ($filters['location'] === '-' ? 'Not given' : $filters['location']) : '',
    $filters['q'] !== '' ? 'Search: "' . $filters['q'] . '"' : '',
]));
$daysText = $days ? implode(', ', array_map(static fn($d) => date('j M Y', strtotime($d)), $days)) : '-';
$timeText = trim(substr((string)($event['start_time'] ?? ''), 0, 5) . (!empty($event['end_time']) ? ' – ' . substr((string)$event['end_time'], 0, 5) : ''));
$projectText = trim((string)(($event['project_name'] ?? '') ?: ($event['program_name'] ?? '')));
/** PDF event details listed vertically, one "Label: value" per line (empty values skipped). */
$metaTable = static function (array $pairs) use ($h): string {
    $rows = '';
    foreach ($pairs as $label => $value) {
        if (trim((string)$value) !== '') {
            $rows .= '<tr><td class="k">' . $h($label) . ':</td><td>' . $h($value) . '</td></tr>';
        }
    }
    return '<table class="meta">' . $rows . '</table>';
};
$baseName = trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', (string)$event['event_title']), '-') ?: 'event';
$fileName = $baseName . '-attendance-report-' . date('Y-m-d');

/*
|--------------------------------------------------------------------------
| Daily attendance list (?export=daily&day=Y-m-d&who=attended|all&format=pdf|csv)
|--------------------------------------------------------------------------
| One event day, columns #, Name, Designation, Organisation, Gender,
| PWD (Y/N), Refugee (Y/N), Contact, Signature. "attended" lists people marked Attended
| (scan-again, QR check-in or staff); "all" lists everyone registered for
| the day (not cancelled), e.g. to print as a sign-in sheet.
*/
$dailyListUrl = static fn(string $day, string $who = 'attended', string $format = 'pdf'): string
    => 'event-report?' . http_build_query(['id' => $eventId, 'export' => 'daily', 'day' => $day, 'who' => $who, 'format' => $format]);

$export = (string)($_GET['export'] ?? '');
// ?preview=1 shows a PDF in the browser (preview modal / new tab) instead of downloading it.
$pdfInline = (string)($_GET['preview'] ?? '') === '1';
if ($export === 'daily') {
    $listDay = (string)($_GET['day'] ?? '');
    $who = ($_GET['who'] ?? '') === 'all' ? 'all' : 'attended';
    $format = ($_GET['format'] ?? '') === 'csv' ? 'csv' : 'pdf';
    if (!in_array($listDay, $days, true)) {
        $_SESSION['notification'] = ['message' => 'Choose an event day to download its attendance list.', 'type' => 'danger'];
        header('Location: event-report?id=' . $eventId);
        exit;
    }

    $list = array_values(array_filter($all, static function (array $r) use ($listDay, $who): bool {
        if (substr((string)($r['attendance_date'] ?? ''), 0, 10) !== $listDay) return false;
        $status = (string)($r['registration_status'] ?? '');
        return $who === 'all' ? $status !== 'Cancelled' : $status === 'Attended';
    }));
    usort($list, static fn($a, $b) => strcasecmp((string)($a['attendee_name'] ?? ''), (string)($b['attendee_name'] ?? '')));

    $listTitle = $who === 'all' ? 'Registered participants' : 'Attendance list';
    $listFile = $baseName . '-' . ($who === 'all' ? 'registered' : 'attendance') . '-' . $listDay;
    $dayLabel = date('l, j F Y', strtotime($listDay));
    if (function_exists('log_action')) {
        log_action((int)($_SESSION['user_id'] ?? 0), 'Export Event Report', 'hub_events', $eventId, strtoupper($format) . ' · daily ' . $who . ' · ' . $listDay);
    }

    if ($format === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $listFile . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        $put = static fn(array $fields) => function_exists('ims_fputcsv') ? ims_fputcsv($out, $fields) : fputcsv($out, $fields);
        $put([$event['event_title'] . ' - ' . $listTitle]);
        $put(['Day', $dayLabel]);
        $put(['Venue', (string)($event['venue'] ?? '')]);
        $put([]);
        if ($isYsa) {
            $put(array_merge($ysaHead, ['Signed']));
            foreach ($list as $i => $r) {
                $put(array_merge([$i + 1], $ysaCells($r), [!empty($r['signature_path']) ? 'Yes' : 'No']));
            }
            fclose($out);
            exit;
        }
        $put(['#', 'Name', 'Designation', 'Organisation', 'Gender', 'PWD (Y/N)', 'Refugee (Y/N)', 'Phone', 'Email', 'Signed']);
        foreach ($list as $i => $r) {
            $put([$i + 1, $r['attendee_name'] ?? '', $r['designation'] ?? '', $r['organization'] ?? '', $genderOf($r), $pwdYn($r), $refYn($r),
                $r['phone'] ?? '', $r['email'] ?? '', !empty($r['signature_path']) ? 'Yes' : 'No']);
        }
        fclose($out);
        exit;
    }

    foreach ([__DIR__ . '/vendor/autoload.php', dirname(__DIR__) . '/vendor/autoload.php'] as $autoload) {
        if (is_file($autoload)) {
            require_once $autoload;
            break;
        }
    }
    if (!class_exists('Dompdf\\Dompdf')) {
        $_SESSION['notification'] = ['message' => 'PDF export is unavailable: the Dompdf library is not installed.', 'type' => 'danger'];
        header('Location: event-report?id=' . $eventId);
        exit;
    }

    $male = $female = $pwd = $refugees = 0;
    $listRows = '';
    foreach ($list as $i => $r) {
        $g = strtolower($genderOf($r));
        $male += $g === 'male' ? 1 : 0;
        $female += $g === 'female' ? 1 : 0;
        $pwd += !empty($r['is_pwd']) ? 1 : 0;
        $refugees += !empty($r['is_refugee']) ? 1 : 0;
        if ($isYsa) {
            $listRows .= $ysaPdfRow($i + 1, $r);
            continue;
        }
        $contact = array_filter([trim((string)($r['phone'] ?? '')), trim((string)($r['email'] ?? ''))], 'strlen');
        $sigUri = ev_signature_data_uri($r['signature_path'] ?? '');
        $listRows .= '<tr>'
            . '<td class="num">' . ($i + 1) . '</td>'
            . '<td><strong>' . $h($r['attendee_name'] ?? '') . '</strong></td>'
            . '<td>' . ($h($r['designation'] ?? '') ?: '-') . '</td>'
            . '<td>' . ($h($r['organization'] ?? '') ?: '-') . '</td>'
            . '<td>' . ($h($genderOf($r)) ?: '-') . '</td>'
            . '<td class="yn">' . $pwdYn($r) . '</td>'
            . '<td class="yn">' . ($refYn($r) ?: '-') . '</td>'
            . '<td>' . ($contact ? implode('<br>', array_map($h, $contact)) : '-') . '</td>'
            . '<td class="sig">' . ($sigUri !== '' ? '<img src="' . $sigUri . '" alt="Signature">' : '') . '</td>'
            . '</tr>';
    }
    if ($listRows === '') {
        $listRows = '<tr><td colspan="' . ($isYsa ? 10 : 9) . '" style="text-align:center;color:#777;padding:18px">'
            . ($who === 'all' ? 'Nobody is registered for this day.' : 'No attendance has been recorded for this day yet.') . '</td></tr>';
    }

    $html = '<!doctype html><html><head><meta charset="utf-8"><style>
        body{font-family:"DejaVu Sans",Arial,sans-serif;font-size:10px;color:#222;margin:20px}
        h1{font-size:16px;margin:0 0 2px} h2{font-size:12px;margin:0 0 10px;color:#444;font-weight:normal}
        .meta{width:auto;margin:8px 0 12px;border-collapse:collapse} .meta td{border:none;padding:1px 10px 1px 0;line-height:1.5} .meta td.k{font-weight:bold;white-space:nowrap}
        table{width:100%;border-collapse:collapse} th,td{border:1px solid #ccc;padding:5px 6px;text-align:left;vertical-align:middle}
        th{background:#f2f2f2} .num,.yn{text-align:center;width:26px} .sig{width:120px;height:34px;text-align:center}
        .sig img{max-width:112px;max-height:30px} .totals{margin-top:8px}
        .footer{margin-top:12px;font-size:8.5px;color:#777;text-align:right}
    </style></head><body>
        <h1>' . $h($event['event_title']) . '</h1>
        <h2>' . $h($listTitle) . ' &middot; ' . $h($dayLabel) . '</h2>
        ' . $metaTable([
            'Venue' => ($event['venue'] ?? '') ?: '-',
            'Time' => $timeText,
            'Organiser' => ($event['organizer'] ?? '') ?: '-',
            'Project/Program' => $projectText,
        ]) . '
        <table><thead>' . ($isYsa ? $ysaPdfHead : '<tr><th>#</th><th>Name</th><th>Designation</th><th>Organisation</th><th>Gender</th><th>PWD (Y/N)</th><th>Refugee (Y/N)</th><th>Contact</th><th>Signature</th></tr>') . '</thead>
        <tbody>' . $listRows . '</tbody></table>
        <div class="totals"><strong>Total: ' . count($list) . '</strong> &nbsp; Male: ' . $male . ' &nbsp; Female: ' . $female
            . ' &nbsp; Other/not stated: ' . (count($list) - $male - $female) . ' &nbsp; ' . ($isYsa ? 'With a disability' : 'PWD') . ': ' . $pwd . ' &nbsp; Refugees: ' . $refugees . '</div>
        <div class="footer">Generated ' . $h(date('j M Y, H:i')) . '</div>
    </body></html>';

    $options = new Dompdf\Options();
    $options->set('isRemoteEnabled', true);
    $options->set('defaultFont', 'DejaVu Sans');
    $dompdf = new Dompdf\Dompdf($options);
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->setPaper('A4', 'landscape');
    $dompdf->render();
    if (is_file(__DIR__ . '/includes/pdf-branding.php')) {
        require_once __DIR__ . '/includes/pdf-branding.php';
        if (function_exists('ims_brand_pdf')) {
            require_once __DIR__ . '/includes/partner-logos.php';
            ims_brand_pdf($dompdf, pl_pdf_logos($conn, (int)($event['project_id'] ?? 0), (int)($event['program_id'] ?? 0)));
        }
    }
    $dompdf->stream($listFile . '.pdf', ['Attachment' => !$pdfInline]);
    exit;
}

/*
|--------------------------------------------------------------------------
| Summary (?export=summary&sday=Y-m-d|''&base=attended|registered&format=pdf|csv)
|--------------------------------------------------------------------------
| Per-day figures with attendance percentage, plus pie charts (attendance
| outcome, gender, disability, refugee status, attendee type) for all days
| or one day. Covers every registration (the Registrations filters do not apply).
*/
$sumDay = in_array((string)($_GET['sday'] ?? ''), $days, true) ? (string)$_GET['sday'] : '';
$sumBase = ($_GET['base'] ?? '') === 'registered' ? 'registered' : 'attended';
$sumSet = $sumDay === '' ? $all : array_values(array_filter($all, static fn($r) => substr((string)($r['attendance_date'] ?? ''), 0, 10) === $sumDay));
$sumDayRows = evs_day_rows($all, $sumDay === '' ? $days : [$sumDay], $genderOf);
$sumTotals = evs_day_totals($sumDayRows);
$sumCharts = evs_charts($sumSet, $genderOf, $sumBase);
$sumScope = $sumDay === '' ? 'All days' : date('l, j F Y', strtotime($sumDay));
$sumUrl = static fn(string $format, bool $preview = false): string => 'event-report?' . http_build_query(array_filter([
    'id' => $eventId, 'export' => 'summary', 'sday' => $sumDay, 'base' => $sumBase === 'registered' ? 'registered' : '',
    'format' => $format, 'preview' => $preview ? '1' : '',
], static fn($v) => $v !== '' && $v !== null));

/** PDF block of pie charts, $perRow per row. */
$pdfCharts = static function (array $charts, int $perRow = 3) use ($h): string {
    $cells = [];
    foreach ($charts as $title => $c) {
        $cells[] = '<td class="chart"><div class="ct">' . $h($title) . '</div><div class="cn">' . $h($c['note']) . ' (' . (int)$c['total'] . ')</div>'
            . '<img src="' . evs_svg_uri(evs_pie_svg($c['slices'], 150, false)) . '" width="100" height="100" alt="">'
            . evs_legend_html($c['slices'], (int)$c['total'], 'lg') . '</td>';
    }
    $rows = '';
    foreach (array_chunk($cells, $perRow) as $chunk) {
        $rows .= '<tr>' . implode('', $chunk) . str_repeat('<td class="chart"></td>', $perRow - count($chunk)) . '</tr>';
    }
    return '<table class="charts">' . $rows . '</table>';
};
$pdfChartCss = '.charts{width:100%;border-collapse:collapse;margin:6px 0 4px} .charts td.chart{border:1px solid #e5e5e5;vertical-align:top;padding:8px;text-align:center}
    .charts .ct{font-weight:bold;font-size:11px} .charts .cn{color:#666;font-size:8.5px;margin-bottom:4px}
    .lg{margin:6px auto 0;border-collapse:collapse;width:auto} .lg td{border:none;padding:1px 4px;font-size:9px;text-align:left} .lg td.n{text-align:right} .lg td.sw{width:12px}';

if ($export === 'summary') {
    if (function_exists('log_action')) {
        log_action((int)($_SESSION['user_id'] ?? 0), 'Export Event Report', 'hub_events', $eventId, 'Summary ' . strtoupper((string)($_GET['format'] ?? 'pdf')) . ' · ' . $sumScope);
    }
    $sumFile = $baseName . '-summary-' . ($sumDay !== '' ? $sumDay : 'all-days');
    if (($_GET['format'] ?? '') === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $sumFile . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        $put = static fn(array $fields) => function_exists('ims_fputcsv') ? ims_fputcsv($out, $fields) : fputcsv($out, $fields);
        $put([$event['event_title'] . ' - Summary']);
        $put(['Days', $sumScope]);
        $put([]);
        $put(['Day', 'Registered', 'Attended', 'Attendance %', 'No show', 'Female attended', 'Male attended', 'PWD attended', 'Refugees attended']);
        foreach ($sumDayRows as $day => $r) {
            $put([$day, $r['registered'], $r['attended'], $r['rate'], $r['no_show'], $r['female'], $r['male'], $r['pwd'], $r['refugee']]);
        }
        if (count($sumDayRows) > 1) {
            $put(['Total', $sumTotals['registered'], $sumTotals['attended'], $sumTotals['rate'], $sumTotals['no_show'], $sumTotals['female'], $sumTotals['male'], $sumTotals['pwd'], $sumTotals['refugee']]);
        }
        foreach ($sumCharts as $title => $c) {
            $put([]);
            $put([$title, $c['note']]);
            foreach ($c['slices'] as $s) {
                $put([$s['label'], $s['count'], evs_pct((int)$s['count'], (int)$c['total']) . '%']);
            }
        }
        fclose($out);
        exit;
    }

    foreach ([__DIR__ . '/vendor/autoload.php', dirname(__DIR__) . '/vendor/autoload.php'] as $autoload) {
        if (is_file($autoload)) {
            require_once $autoload;
            break;
        }
    }
    if (!class_exists('Dompdf\\Dompdf')) {
        $_SESSION['notification'] = ['message' => 'PDF export is unavailable: the Dompdf library is not installed.', 'type' => 'danger'];
        header('Location: event-report?id=' . $eventId);
        exit;
    }
    $dayRowsHtml = '';
    foreach ($sumDayRows as $day => $r) {
        $dayRowsHtml .= '<tr><td>' . $h(date('D j M Y', strtotime($day))) . '</td><td>' . $r['registered'] . '</td><td>' . $r['attended'] . '</td><td><strong>' . $r['rate'] . '%</strong></td><td>' . $r['no_show']
            . '</td><td>' . $r['female'] . '</td><td>' . $r['male'] . '</td><td>' . $r['pwd'] . '</td><td>' . $r['refugee'] . '</td></tr>';
    }
    if (count($sumDayRows) > 1) {
        $t = $sumTotals;
        $dayRowsHtml .= '<tr class="tot"><td>Total</td><td>' . $t['registered'] . '</td><td>' . $t['attended'] . '</td><td>' . $t['rate'] . '%</td><td>' . $t['no_show']
            . '</td><td>' . $t['female'] . '</td><td>' . $t['male'] . '</td><td>' . $t['pwd'] . '</td><td>' . $t['refugee'] . '</td></tr>';
    }
    if ($dayRowsHtml === '') {
        $dayRowsHtml = '<tr><td colspan="9" style="text-align:center;color:#777">No event days.</td></tr>';
    }
    $stat = static fn(string $label, $value): string => '<td><strong>' . $h($value) . '</strong><br>' . $h($label) . '</td>';
    $html = '<!doctype html><html><head><meta charset="utf-8"><style>
        body{font-family:"DejaVu Sans",Arial,sans-serif;font-size:10px;color:#222;margin:20px}
        h1{font-size:17px;margin:0 0 2px} h2{font-size:12px;margin:14px 0 6px}
        .muted{color:#666} .meta{width:auto;margin:8px 0 10px;border-collapse:collapse} .meta td{border:none;padding:1px 10px 1px 0} .meta td.k{font-weight:bold;white-space:nowrap}
        table.days,table.stats{width:100%;border-collapse:collapse} table.days th,table.days td,table.stats td{border:1px solid #ddd;padding:5px 6px;text-align:left}
        table.days th{background:#f2f2f2} table.stats td{text-align:center} table.stats strong{font-size:14px} tr.tot td{font-weight:bold;background:#fafafa}
        ' . $pdfChartCss . '
        .footer{margin-top:10px;font-size:8.5px;color:#777;text-align:right}
    </style></head><body>
        <h1>' . $h($event['event_title']) . '</h1>
        <div class="muted">Attendance summary &middot; ' . $h($sumScope) . '</div>
        ' . $metaTable([
            'Venue' => ($event['venue'] ?? '') ?: '-',
            'Time' => $timeText,
            'Organiser' => ($event['organizer'] ?? '') ?: '-',
            'Project/Program' => $projectText,
        ]) . '
        <table class="stats"><tr>' . $stat('Registered', $sumTotals['registered']) . $stat('Attended', $sumTotals['attended'])
            . $stat('Attendance rate', $sumTotals['rate'] . '%') . $stat('No show', $sumTotals['no_show'])
            . $stat('With a disability (attended)', $sumTotals['pwd']) . $stat('Refugees (attended)', $sumTotals['refugee']) . '</tr></table>
        <h2>Summary per day</h2>
        <table class="days"><thead><tr><th>Day</th><th>Registered</th><th>Attended</th><th>Attendance %</th><th>No show</th><th>Female (attended)</th><th>Male (attended)</th><th>PWD (attended)</th><th>Refugees (attended)</th></tr></thead><tbody>' . $dayRowsHtml . '</tbody></table>
        <h2>Charts</h2>
        ' . $pdfCharts($sumCharts) . '
        <div class="footer">Generated ' . $h(date('j M Y, H:i')) . '</div>
    </body></html>';

    $options = new Dompdf\Options();
    $options->set('isRemoteEnabled', true);
    $options->set('defaultFont', 'DejaVu Sans');
    $dompdf = new Dompdf\Dompdf($options);
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();
    if (is_file(__DIR__ . '/includes/pdf-branding.php')) {
        require_once __DIR__ . '/includes/pdf-branding.php';
        require_once __DIR__ . '/includes/partner-logos.php';
        ims_brand_pdf($dompdf, pl_pdf_logos($conn, (int)($event['project_id'] ?? 0), (int)($event['program_id'] ?? 0)));
    }
    $dompdf->stream($sumFile . '.pdf', ['Attachment' => !$pdfInline]);
    exit;
}

/*
|--------------------------------------------------------------------------
| CSV export
|--------------------------------------------------------------------------
*/
if ($export === 'csv') {
    if (function_exists('log_action')) {
        log_action((int)($_SESSION['user_id'] ?? 0), 'Export Event Report', 'hub_events', $eventId, 'CSV · ' . $filterText);
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fileName . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel
    $put = static fn(array $fields) => function_exists('ims_fputcsv') ? ims_fputcsv($out, $fields) : fputcsv($out, $fields);

    $put(['Event', $event['event_title']]);
    $put(['Type', $event['event_type'] ?? '']);
    $put(['Days', $daysText]);
    $put(['Time', $timeText]);
    $put(['Venue', $event['venue'] ?? '']);
    $put(['Filters', $filterText]);
    $put(['Generated', date('j M Y, H:i')]);
    $put([]);
    $put(['Summary']);
    $put(['Registered', 'Attended', 'No show', 'Awaiting outcome', 'Cancelled', 'Attendance rate %', 'Arrived (QR check-in)', 'Said attending', 'Said not attending', 'No answer', 'PWD', 'Refugees', 'Photo consent']);
    $put([$totals['registered'], $totals['attended'], $totals['no_show'], $totals['pending'], $totals['cancelled'], $totals['rate'], $totals['checked_in'], $totals['said_yes'], $totals['said_no'], $totals['no_answer'], $totals['pwd'], $totals['refugee'], $totals['photo_consent']]);
    $put([]);
    $put(['By day']);
    $put(['Day', 'Registered', 'Attended', 'No show', 'Awaiting outcome', 'Cancelled', 'Attendance rate %']);
    foreach ($byDay as $day => $s) {
        $put([date('Y-m-d', strtotime($day)), $s['registered'], $s['attended'], $s['no_show'], $s['pending'], $s['cancelled'], $s['rate']]);
    }
    $put([]);
    $put(['Registrations']);
    $put(['#', 'Name', 'Designation', 'Organisation', ...($isYsa ? ['Company planning to start'] : []), 'Gender', 'PWD (Y/N)', 'Refugee (Y/N)', 'District / Location', 'Phone', 'Email', 'Signed', 'Type', 'Event day', 'Registered at', 'Status', 'How recorded', 'Check-in time', 'Self-confirmation', 'Confirmed at', 'Reminders sent', 'Disability type', 'Photo consent', 'Signed with', 'Signed at', 'Feedback score']);
    foreach ($rows as $i => $r) {
        $put([
            $i + 1,
            $r['attendee_name'] ?? '',
            $r['designation'] ?? '',
            $r['organization'] ?? '',
            ...($isYsa ? [(string)($r['planned_company'] ?? '')] : []),
            $genderOf($r),
            $pwdYn($r),
            $refYn($r),
            $r['location'],
            $r['phone'] ?? '',
            $r['email'] ?? '',
            !empty($r['signature_path']) ? 'Yes' : 'No',
            $typeOf($r),
            substr((string)($r['attendance_date'] ?? ''), 0, 10),
            $fmt($r['registered_at'] ?? '', 'Y-m-d H:i'),
            $r['registration_status'] ?? '',
            $howRecorded($r),
            $fmt($r['check_in_time'] ?? '', 'Y-m-d H:i'),
            ($r['confirmation_response'] ?? '') === 'Attended' ? 'Attending' : (($r['confirmation_response'] ?? '') === 'Not Attending' ? 'Not attending' : ''),
            $fmt($r['confirmed_at'] ?? '', 'Y-m-d H:i'),
            (int)($r['reminder_stage'] ?? 0) . '/' . count(EVR_OFFSETS),
            $r['pwd_type'] ?? '',
            !empty($r['photo_consent']) ? 'Yes' : 'No',
            !empty($r['signature_path']) ? ev_signature_method_label($r['signature_method'] ?? '') : '',
            $fmt($r['signed_at'] ?? '', 'Y-m-d H:i'),
            $r['feedback_score'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

/*
|--------------------------------------------------------------------------
| PDF export
|--------------------------------------------------------------------------
*/
if ($export === 'pdf') {
    foreach ([__DIR__ . '/vendor/autoload.php', dirname(__DIR__) . '/vendor/autoload.php'] as $autoload) {
        if (is_file($autoload)) {
            require_once $autoload;
            break;
        }
    }
    if (!class_exists('Dompdf\\Dompdf')) {
        $_SESSION['notification'] = ['message' => 'PDF export is unavailable: the Dompdf library is not installed.', 'type' => 'danger'];
        header('Location: event-report?' . http_build_query(['id' => $eventId] + array_filter($filters)));
        exit;
    }
    if (function_exists('log_action')) {
        log_action((int)($_SESSION['user_id'] ?? 0), 'Export Event Report', 'hub_events', $eventId, 'PDF · ' . $filterText);
    }

    $stat = static fn(string $label, $value): string => '<td><strong>' . $h($value) . '</strong><br>' . $h($label) . '</td>';
    $dayRows = '';
    foreach ($byDay as $day => $s) {
        $dayRows .= '<tr><td>' . $h(date('D j M Y', strtotime($day))) . '</td><td>' . $s['registered'] . '</td><td>' . $s['attended'] . '</td><td>' . $s['no_show'] . '</td><td>' . $s['pending'] . '</td><td>' . $s['cancelled'] . '</td><td>' . $s['rate'] . '%</td></tr>';
    }
    $listRows = '';
    foreach ($rows as $i => $r) {
        if ($isYsa) {
            $listRows .= $ysaPdfRow($i + 1, $r);
            continue;
        }
        $contact = array_filter([trim((string)($r['phone'] ?? '')), trim((string)($r['email'] ?? ''))], 'strlen');
        $sigUri = ev_signature_data_uri($r['signature_path'] ?? '');
        $listRows .= '<tr>'
            . '<td class="num">' . ($i + 1) . '</td>'
            . '<td><strong>' . $h($r['attendee_name'] ?? '') . '</strong></td>'
            . '<td>' . ($h($r['designation'] ?? '') ?: '-') . '</td>'
            . '<td>' . ($h($r['organization'] ?? '') ?: '-') . '</td>'
            . '<td>' . ($h($genderOf($r)) ?: '-') . '</td>'
            . '<td class="yn">' . $pwdYn($r) . '</td>'
            . '<td class="yn">' . ($refYn($r) ?: '-') . '</td>'
            . '<td>' . ($h($r['location']) ?: '-') . '</td>'
            . '<td>' . ($contact ? implode('<br>', array_map($h, $contact)) : '-') . '</td>'
            . '<td class="sig">' . ($sigUri !== '' ? '<img src="' . $sigUri . '" alt="Signature">' : '') . '</td>'
            . '</tr>';
    }
    if ($listRows === '') {
        $listRows = '<tr><td colspan="10" style="text-align:center;color:#777;padding:18px">No registrations match these filters.</td></tr>';
    }

    $html = '<!doctype html><html><head><meta charset="utf-8"><style>
        body{font-family:"DejaVu Sans",Arial,sans-serif;font-size:10.5px;color:#222;margin:22px}
        h1{font-size:18px;margin:0 0 4px} h2{font-size:13px;margin:16px 0 6px}
        .muted{color:#666} .meta{width:auto;margin:8px 0 12px;border-collapse:collapse} .meta td{border:none;padding:1px 10px 1px 0;line-height:1.5} .meta td.k{font-weight:bold;white-space:nowrap}
        table{width:100%;border-collapse:collapse} th,td{border:1px solid #ddd;padding:5px 6px;vertical-align:top;text-align:left}
        th{background:#f2f2f2} .stats td{text-align:center}
        .att td{vertical-align:middle} .att .num,.att .yn{text-align:center;width:28px}
        .att .sig{width:130px;height:40px;text-align:center} .att .sig img{max-width:120px;max-height:36px} .footer{margin-top:14px;font-size:9px;color:#777;text-align:right}
        ' . $pdfChartCss . '
    </style></head><body>
        <h1>' . $h($event['event_title']) . '</h1>
        <div class="muted">Registration &amp; attendance report · ' . $h($filterText) . '</div>
        ' . $metaTable([
            'Type' => ($event['event_type'] ?? '') ?: '-',
            'Days' => $daysText,
            'Venue' => ($event['venue'] ?? '') ?: '-',
            'Time' => $timeText,
            'Organiser' => ($event['organizer'] ?? '') ?: '-',
            'Project/Program' => $projectText ?: '-',
        ]) . '
        <table class="stats"><tr>'
            . $stat('Registered', $totals['registered']) . $stat('Attended', $totals['attended']) . $stat('No show', $totals['no_show'])
            . $stat('Awaiting outcome', $totals['pending']) . $stat('Cancelled', $totals['cancelled']) . $stat('Attendance rate', $totals['rate'] . '%')
        . '</tr><tr>'
            . $stat('Arrived (QR check-in)', $totals['checked_in']) . $stat('Said attending', $totals['said_yes']) . $stat('Said not attending', $totals['said_no'])
            . $stat('No answer', $totals['no_answer']) . $stat('PWD', $totals['pwd']) . $stat('Refugees', $totals['refugee']) . $stat('Photo consent', $totals['photo_consent'])
        . '</tr></table>
        <h2>Charts</h2>
        ' . $pdfCharts(evs_charts($rows, $genderOf), 5) . '
        <h2>By day</h2>
        <table><thead><tr><th>Day</th><th>Registered</th><th>Attended</th><th>No show</th><th>Awaiting</th><th>Cancelled</th><th>Rate</th></tr></thead><tbody>' . $dayRows . '</tbody></table>
        <h2>Attendance list (' . count($rows) . ')</h2>
        <table class="att"><thead>' . ($isYsa ? $ysaPdfHead : '<tr><th>#</th><th>Name</th><th>Designation</th><th>Organisation</th><th>Gender</th><th>PWD (Y/N)</th><th>Refugee (Y/N)</th><th>District / Location</th><th>Contact</th><th>Signature</th></tr>') . '</thead><tbody>' . $listRows . '</tbody></table>
        <div class="footer">Generated ' . $h(date('j M Y, H:i')) . '</div>
    </body></html>';

    $options = new Dompdf\Options();
    $options->set('isRemoteEnabled', true);
    $options->set('defaultFont', 'DejaVu Sans');
    $dompdf = new Dompdf\Dompdf($options);
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->setPaper('A4', 'landscape');
    $dompdf->render();
    if (is_file(__DIR__ . '/includes/pdf-branding.php')) {
        require_once __DIR__ . '/includes/pdf-branding.php';
        if (function_exists('ims_brand_pdf')) {
            require_once __DIR__ . '/includes/partner-logos.php';
            ims_brand_pdf($dompdf, pl_pdf_logos($conn, (int)($event['project_id'] ?? 0), (int)($event['program_id'] ?? 0)));
        }
    }
    $dompdf->stream($fileName . '.pdf', ['Attachment' => !$pdfInline]);
    exit;
}

/*
|--------------------------------------------------------------------------
| Page
|--------------------------------------------------------------------------
*/
$page_title = 'Event Report';
$canCompare = ims_allowed('events.compare_applicants', ['Administrator', 'Programs Lead', 'MEAL Lead'], 'Compare applicants with event attendance');
$query = static fn(array $extra = []): string => 'event-report?' . http_build_query(['id' => $eventId] + array_filter($filters, static fn($v) => $v !== '') + $extra);

// Tabs: "By day" (every day, all registrations) and "Registrations" (filtered list).
// A filtered link (e.g. ?status=Registered) opens the Registrations tab.
$tab = (string)($_GET['tab'] ?? '');
if (!in_array($tab, ['summary', 'days', 'registrations'], true)) {
    $tab = array_filter($filters, static fn($v) => $v !== '') ? 'registrations' : 'summary';
}
$byDayAll = [];
foreach ($days as $day) {
    $byDayAll[$day] = $summarise(array_filter($all, static fn($r) => substr((string)($r['attendance_date'] ?? ''), 0, 10) === $day));
}
$statusClass = ['Registered' => 'badge-warning', 'Attended' => 'badge-success', 'No Show' => 'badge-danger', 'Cancelled' => 'badge-secondary'];
include 'includes/header.php';
?>

<style>
.er-tone-good{color:var(--green-fg)} .er-tone-bad{color:var(--red-fg)}
.er-filters{display:flex;flex-wrap:wrap;gap:10px;align-items:center}
.er-filters .form-control{width:auto;min-width:150px;flex:1 1 150px}
.er-reminders{font-variant-numeric:tabular-nums}
.er-daily{flex-wrap:wrap;gap:4px}
.er-pdf-modal{max-width:min(1100px,96vw);width:100%}
.er-pdf-body{position:relative;padding:0;height:min(78vh,900px);background:#525659}
.er-pdf-body iframe{display:block;width:100%;height:100%;border:0}
.er-pdf-loading{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;gap:8px;color:#fff;font-size:14px}
.er-pdf-loading[hidden]{display:none}
.er-sum-bar{margin-bottom:16px}
.er-sum-bar .form-label{margin:0;font-weight:600}
.er-sum-bar .form-control{flex:0 1 220px}
.er-sum-actions{display:flex;gap:8px;flex-wrap:wrap;margin-left:auto}
.er-sum-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:18px}
.er-sum-stats>div{border:1px solid var(--border,#e5e7eb);border-radius:10px;padding:12px 14px;display:flex;flex-direction:column;gap:2px}
.er-sum-v{font-size:22px;font-weight:700;font-variant-numeric:tabular-nums;color:var(--text-primary,#191919)}
.er-sum-l{font-size:13px;color:var(--text-secondary,#666)}
.er-sum-rate .meter{margin-top:6px}
.er-sum-h{font-size:16px;margin:18px 0 10px}
.er-sum-total td{font-weight:700}
.er-charts{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:14px}
.er-chart{margin:0;border:1px solid var(--border,#e5e7eb);border-radius:10px;padding:14px}
.er-chart figcaption{display:flex;flex-direction:column;margin-bottom:10px}
.er-chart figcaption span{font-size:12px;color:var(--text-secondary,#666)}
.er-chart-body{display:flex;align-items:center;gap:14px;flex-wrap:wrap}
.er-chart-body svg{flex:0 0 auto;max-width:150px;height:auto}
.er-chart-body svg polygon:hover,.er-chart-body svg circle:hover{opacity:.85}
.evs-legend{border-collapse:collapse;font-size:13px}
.evs-legend td{padding:3px 6px;border:none}
.evs-legend td.n{text-align:right;font-variant-numeric:tabular-nums;color:var(--text-secondary,#666)}
.evs-legend td.sw{padding-right:0}
</style>

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-chart-column" aria-hidden="true"></i> <?= $h($event['event_title']) ?></h1>
            <p>Registration &amp; attendance report · <?= $h($daysText) ?><?= $timeText !== '' ? ' · ' . $h($timeText) : '' ?><?= !empty($event['venue']) ? ' · ' . $h($event['venue']) : '' ?></p>
        </div>
        <div class="hero-actions">
            <a href="events" class="btn"><i class="fas fa-arrow-left" aria-hidden="true"></i> Events</a>
            <a href="event-attendance?id=<?= $eventId ?>" class="btn btn-secondary"><i class="fas fa-user-check" aria-hidden="true"></i> Mark attendance</a>
            <a href="event-outreach?id=<?= $eventId ?>" class="btn btn-secondary"><i class="fas fa-envelope-open-text" aria-hidden="true"></i> Invite &amp; thank</a>
            <?php if ($canCompare): ?><a href="event-comparison?event=<?= $eventId ?>" class="btn btn-secondary"><i class="fas fa-people-arrows" aria-hidden="true"></i> Compare with applicants</a><?php endif; ?>
            <a href="<?= $h($query(['export' => 'csv'])) ?>" class="btn btn-secondary"><i class="fas fa-file-csv" aria-hidden="true"></i> CSV</a>
            <button type="button" class="btn btn-secondary" data-pdf-preview="<?= $h($query(['export' => 'pdf'])) ?>" data-pdf-title="Event report"><i class="fas fa-eye" aria-hidden="true"></i> Preview</button>
            <a href="<?= $h($query(['export' => 'pdf'])) ?>" class="btn btn-primary"><i class="fas fa-file-pdf" aria-hidden="true"></i> PDF</a>
        </div>
    </div>

    <div class="stats-grid reports-stats">
        <div class="stat-card"><div class="stat-icon bg-blue"><i class="fas fa-users" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Registered</span><span class="stat-value"><?= $totals['registered'] ?></span></div></div>
        <div class="stat-card"><div class="stat-icon bg-green"><i class="fas fa-user-check" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Attended (<?= $totals['rate'] ?>%)</span><span class="stat-value"><?= $totals['attended'] ?></span></div></div>
        <div class="stat-card"><div class="stat-icon bg-red"><i class="fas fa-user-xmark" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">No show</span><span class="stat-value"><?= $totals['no_show'] ?></span></div></div>
        <div class="stat-card"><div class="stat-icon bg-amber"><i class="fas fa-hourglass-half" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Awaiting outcome</span><span class="stat-value"><?= $totals['pending'] ?></span></div></div>
        <div class="stat-card"><div class="stat-icon bg-purple"><i class="fas fa-reply" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Answered reminders (yes / no)</span><span class="stat-value"><?= $totals['said_yes'] ?> / <?= $totals['said_no'] ?></span></div></div>
        <div class="stat-card"><div class="stat-icon bg-slate"><i class="fas fa-qrcode" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Arrived (QR check-in)</span><span class="stat-value"><?= $totals['checked_in'] ?></span></div></div>
    </div>

    <div class="card">
        <nav class="tab-nav" aria-label="Report sections">
            <a class="tab-btn<?= $tab === 'summary' ? ' active' : '' ?>" href="<?= $h($query(['tab' => 'summary'])) ?>"<?= $tab === 'summary' ? ' aria-current="page"' : '' ?>><i class="fas fa-chart-pie" aria-hidden="true"></i> Summary</a>
            <a class="tab-btn<?= $tab === 'days' ? ' active' : '' ?>" href="<?= $h($query(['tab' => 'days'])) ?>"<?= $tab === 'days' ? ' aria-current="page"' : '' ?>><i class="fas fa-calendar-days" aria-hidden="true"></i> By day <span class="badge"><?= count($byDayAll) ?></span></a>
            <a class="tab-btn<?= $tab === 'registrations' ? ' active' : '' ?>" href="<?= $h($query(['tab' => 'registrations'])) ?>"<?= $tab === 'registrations' ? ' aria-current="page"' : '' ?>><i class="fas fa-list" aria-hidden="true"></i> Registrations <span class="badge"><?= count($rows) ?></span></a>
        </nav>

    <?php if ($tab === 'summary'): ?>
        <div class="card-body">
            <form method="GET" action="event-report" class="er-filters er-sum-bar" data-no-autofilter>
                <input type="hidden" name="id" value="<?= $eventId ?>">
                <input type="hidden" name="tab" value="summary">
                <label class="form-label" for="erSumDay">Show</label>
                <select id="erSumDay" name="sday" class="form-control" onchange="this.form.submit()">
                    <option value="">All days (<?= count($days) ?>)</option>
                    <?php foreach ($days as $day): ?><option value="<?= $h($day) ?>"<?= $sumDay === $day ? ' selected' : '' ?>><?= $h(date('D j M Y', strtotime($day))) ?></option><?php endforeach; ?>
                </select>
                <label class="form-label" for="erSumBase">Charts count</label>
                <select id="erSumBase" name="base" class="form-control" onchange="this.form.submit()">
                    <option value="attended"<?= $sumBase === 'attended' ? ' selected' : '' ?>>People who attended</option>
                    <option value="registered"<?= $sumBase === 'registered' ? ' selected' : '' ?>>Everyone registered</option>
                </select>
                <noscript><button type="submit" class="btn btn-secondary">Show</button></noscript>
                <span class="er-sum-actions">
                    <button type="button" class="btn btn-soft" data-pdf-preview="<?= $h($sumUrl('pdf', true)) ?>" data-pdf-title="<?= $h('Summary · ' . $sumScope) ?>"><i class="fas fa-eye" aria-hidden="true"></i> Preview</button>
                    <a href="<?= $h($sumUrl('pdf')) ?>" class="btn btn-primary"><i class="fas fa-file-pdf" aria-hidden="true"></i> Summary PDF</a>
                    <a href="<?= $h($sumUrl('csv')) ?>" class="btn btn-secondary"><i class="fas fa-file-csv" aria-hidden="true"></i> CSV</a>
                </span>
            </form>

            <div class="er-sum-stats">
                <div><span class="er-sum-v"><?= $sumTotals['registered'] ?></span><span class="er-sum-l">Registered</span></div>
                <div><span class="er-sum-v"><?= $sumTotals['attended'] ?></span><span class="er-sum-l">Attended</span></div>
                <div class="er-sum-rate">
                    <span class="er-sum-v"><?= $sumTotals['rate'] ?>%</span><span class="er-sum-l">Attendance rate</span>
                    <div class="meter" role="img" aria-label="<?= $sumTotals['rate'] ?>% attended"><div class="meter-fill tone-<?= $sumTotals['rate'] >= 70 ? 'green' : ($sumTotals['rate'] >= 40 ? 'amber' : 'red') ?>" style="width:<?= min(100, $sumTotals['rate']) ?>%"></div></div>
                </div>
                <div><span class="er-sum-v"><?= $sumTotals['no_show'] ?></span><span class="er-sum-l">No show</span></div>
                <div><span class="er-sum-v"><?= $sumTotals['female'] ?> / <?= $sumTotals['male'] ?></span><span class="er-sum-l">Female / male attended</span></div>
                <div><span class="er-sum-v"><?= $sumTotals['pwd'] ?> · <?= $sumTotals['refugee'] ?></span><span class="er-sum-l">PWD · refugees attended</span></div>
            </div>

            <h3 class="er-sum-h">Summary per day</h3>
            <div class="table-responsive">
                <table class="table table-stack">
                    <thead><tr><th scope="col">Day</th><th scope="col">Registered</th><th scope="col">Attended</th><th scope="col">Attendance</th><th scope="col">No show</th><th scope="col">Female</th><th scope="col">Male</th><th scope="col">PWD</th><th scope="col">Refugees</th></tr></thead>
                    <tbody>
                        <?php foreach ($sumDayRows as $day => $r): ?>
                            <tr>
                                <td data-label="Day"><a href="<?= $h('event-report?' . http_build_query(['id' => $eventId, 'tab' => 'summary', 'sday' => $day])) ?>" title="Summary for this day"><?= $h(date('D j M Y', strtotime($day))) ?></a></td>
                                <td data-label="Registered"><?= $r['registered'] ?></td>
                                <td data-label="Attended"><?= $r['attended'] ?></td>
                                <td data-label="Attendance" style="min-width:140px">
                                    <div class="meter" role="img" aria-label="<?= $r['rate'] ?>% attended"><div class="meter-fill tone-<?= $r['rate'] >= 70 ? 'green' : ($r['rate'] >= 40 ? 'amber' : 'red') ?>" style="width:<?= min(100, $r['rate']) ?>%"></div></div>
                                    <span class="cell-muted"><?= $r['rate'] ?>%</span>
                                </td>
                                <td data-label="No show"><?= $r['no_show'] ?></td>
                                <td data-label="Female"><?= $r['female'] ?></td>
                                <td data-label="Male"><?= $r['male'] ?></td>
                                <td data-label="PWD"><?= $r['pwd'] ?></td>
                                <td data-label="Refugees"><?= $r['refugee'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (count($sumDayRows) > 1): ?>
                            <tr class="er-sum-total">
                                <td data-label="Day">Total</td><td data-label="Registered"><?= $sumTotals['registered'] ?></td><td data-label="Attended"><?= $sumTotals['attended'] ?></td>
                                <td data-label="Attendance"><?= $sumTotals['rate'] ?>%</td><td data-label="No show"><?= $sumTotals['no_show'] ?></td>
                                <td data-label="Female"><?= $sumTotals['female'] ?></td><td data-label="Male"><?= $sumTotals['male'] ?></td><td data-label="PWD"><?= $sumTotals['pwd'] ?></td><td data-label="Refugees"><?= $sumTotals['refugee'] ?></td>
                            </tr>
                        <?php endif; ?>
                        <?php if (!$sumDayRows): ?><tr><td colspan="9" class="cell-muted">No event days.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <p class="form-hint">Female, male, PWD and refugee figures count people who attended. Cancelled registrations are left out.</p>

            <h3 class="er-sum-h">Charts &middot; <?= $h($sumScope) ?></h3>
            <div class="er-charts">
                <?php foreach ($sumCharts as $title => $c): ?>
                    <figure class="er-chart">
                        <figcaption><strong><?= $h($title) ?></strong><span><?= $h($c['note']) ?> (<?= (int)$c['total'] ?>)</span></figcaption>
                        <div class="er-chart-body">
                            <?= evs_pie_svg($c['slices'], 150) ?>
                            <?= evs_legend_html($c['slices'], (int)$c['total']) ?>
                        </div>
                    </figure>
                <?php endforeach; ?>
            </div>
            <p class="form-hint">Hover a slice for its figure. The same charts are in the Summary PDF and the report PDF.</p>
        </div>

    <?php elseif ($tab === 'days'): ?>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-stack">
                    <thead><tr><th scope="col">Day</th><th scope="col">Registered</th><th scope="col">Attended</th><th scope="col">No show</th><th scope="col">Awaiting</th><th scope="col">Cancelled</th><th scope="col">Attendance</th><th scope="col">Daily list</th></tr></thead>
                    <tbody>
                        <?php foreach ($byDayAll as $day => $s): ?>
                            <tr>
                                <td data-label="Day"><a href="<?= $h('event-report?' . http_build_query(['id' => $eventId, 'tab' => 'registrations', 'day' => $day])) ?>" title="Show this day's registrations"><?= $h(date('D j M Y', strtotime($day))) ?></a></td>
                                <td data-label="Registered"><?= $s['registered'] ?></td>
                                <td data-label="Attended"><?= $s['attended'] ?></td>
                                <td data-label="No show"><?= $s['no_show'] ?></td>
                                <td data-label="Awaiting"><?= $s['pending'] ?></td>
                                <td data-label="Cancelled"><?= $s['cancelled'] ?></td>
                                <td data-label="Attendance" style="min-width:140px">
                                    <div class="meter" role="img" aria-label="<?= $s['rate'] ?>% attended"><div class="meter-fill tone-<?= $s['rate'] >= 70 ? 'green' : ($s['rate'] >= 40 ? 'amber' : 'red') ?>" style="width:<?= min(100, $s['rate']) ?>%"></div></div>
                                    <span class="cell-muted"><?= $s['rate'] ?>%</span>
                                </td>
                                <td data-label="Daily list">
                                    <div class="table-actions er-daily">
                                        <button type="button" class="btn btn-sm btn-soft" data-pdf-preview="<?= $h($dailyListUrl($day)) ?>" data-pdf-title="<?= $h('Attendance list · ' . date('D j M Y', strtotime($day))) ?>" title="Preview attendance list"><i class="fas fa-eye" aria-hidden="true"></i><span class="sr-only"> Preview attendance list</span></button>
                                        <a href="<?= $h($dailyListUrl($day)) ?>" class="btn btn-sm btn-primary" title="Attendance list (attended) as PDF"><i class="fas fa-file-pdf" aria-hidden="true"></i> Attended</a>
                                        <a href="<?= $h($dailyListUrl($day, 'attended', 'csv')) ?>" class="btn btn-sm btn-secondary" title="Attendance list (attended) as CSV"><i class="fas fa-file-csv" aria-hidden="true"></i></a>
                                        <a href="<?= $h($dailyListUrl($day, 'all')) ?>" class="btn btn-sm btn-secondary" title="Everyone registered for the day (sign-in sheet) as PDF"><i class="fas fa-list-check" aria-hidden="true"></i> All registered</a>
                                        <button type="button" class="btn btn-sm btn-soft" data-pdf-preview="<?= $h($dailyListUrl($day, 'all')) ?>" data-pdf-title="<?= $h('Sign-in sheet · ' . date('D j M Y', strtotime($day))) ?>" title="Preview sign-in sheet"><i class="fas fa-eye" aria-hidden="true"></i><span class="sr-only"> Preview sign-in sheet</span></button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$byDayAll): ?><tr><td colspan="8" class="cell-muted">No event days.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <p class="form-hint">Counts cover every registration for each day. Click a day to see its registrations, or download its attendance list.</p>
        </div>

    <?php else: ?>
        <form method="GET" action="event-report" class="filters-bar card-body er-filters">
            <input type="hidden" name="id" value="<?= $eventId ?>">
            <input type="hidden" name="tab" value="registrations">
            <label class="sr-only" for="erQ">Search</label>
            <input id="erQ" type="search" name="q" class="form-control" value="<?= $h($filters['q']) ?>" placeholder="Search name, email, phone, organisation">
            <label class="sr-only" for="erDay">Day</label>
            <select id="erDay" name="day" class="form-control" onchange="this.form.submit()">
                <option value="">All days</option>
                <?php foreach ($days as $day): ?><option value="<?= $h($day) ?>"<?= $filters['day'] === $day ? ' selected' : '' ?>><?= $h(date('D j M Y', strtotime($day))) ?></option><?php endforeach; ?>
            </select>
            <label class="sr-only" for="erStatus">Status</label>
            <select id="erStatus" name="status" class="form-control" onchange="this.form.submit()">
                <option value="">All statuses</option>
                <?php foreach ($statuses as $s): ?><option value="<?= $h($s) ?>"<?= $filters['status'] === $s ? ' selected' : '' ?>><?= $h($s) ?></option><?php endforeach; ?>
            </select>
            <label class="sr-only" for="erLocation">District or location</label>
            <select id="erLocation" name="location" class="form-control" onchange="this.form.submit()">
                <option value="">All districts / locations</option>
                <?php foreach ($locations + ($filters['location'] !== '' ? [$filters['location'] => 0] : []) as $place => $count): ?><option value="<?= $h($place) ?>"<?= $filters['location'] === (string)$place ? ' selected' : '' ?>><?= $h($place === '-' ? 'Not given' : $place) ?> (<?= $count ?>)</option><?php endforeach; ?>
            </select>
            <label class="sr-only" for="erResponse">Reminder answer</label>
            <select id="erResponse" name="response" class="form-control" onchange="this.form.submit()">
                <option value="">Any reminder answer</option>
                <?php foreach ($responses as $key => $label): ?><option value="<?= $h($key) ?>"<?= $filters['response'] === $key ? ' selected' : '' ?>><?= $h($label) ?></option><?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-secondary"><i class="fas fa-filter" aria-hidden="true"></i> Filter</button>
            <?php if (array_filter($filters)): ?><a href="event-report?id=<?= $eventId ?>&amp;tab=registrations" class="btn btn-soft">Clear</a><?php endif; ?>
        </form>
        <div class="card-body">
            <?php if (!$rows): ?>
                <div class="empty-state"><i class="fas fa-user-slash" aria-hidden="true"></i><p><?= $all ? 'No registrations match these filters.' : 'Nobody has registered for this event yet.' ?></p></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-stack">
                        <thead>
                            <tr>
                                <th scope="col">#</th>
                                <th scope="col">Name</th>
                                <th scope="col">Contact</th>
                                <th scope="col">District / Location</th>
                                <th scope="col">Refugee</th>
                                <th scope="col">Day</th>
                                <th scope="col">Registered</th>
                                <th scope="col">Status</th>
                                <th scope="col">How recorded</th>
                                <th scope="col">Reminders</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $i => $r): $status = (string)($r['registration_status'] ?? ''); ?>
                                <tr>
                                    <td data-label="#" class="cell-muted"><?= $i + 1 ?></td>
                                    <td data-label="Name">
                                        <strong><?= $h($r['attendee_name'] ?? '') ?></strong>
                                        <div class="cell-muted"><?= $h($typeOf($r)) ?><?= !empty($r['organization']) ? ' · ' . $h($r['organization']) : '' ?><?= !empty($r['is_pwd']) ? ' · <i class="fas fa-wheelchair" aria-hidden="true"></i> PWD' . (!empty($r['pwd_type']) ? ' (' . $h($r['pwd_type']) . ')' : '') : '' ?></div>
                                    </td>
                                    <td data-label="Contact"><?= $h($r['email'] ?? '') ?><?php if (!empty($r['phone'])): ?><div class="cell-muted"><?= $h($r['phone']) ?></div><?php endif; ?></td>
                                    <td data-label="District / Location"><?= $h($r['location']) ?: '<span class="cell-muted">-</span>' ?></td>
                                    <td data-label="Refugee"><?= ['Y' => 'Yes', 'N' => 'No'][$refYn($r)] ?? '<span class="cell-muted">-</span>' ?></td>
                                    <td data-label="Day"><?= $h($fmt($r['attendance_date'] ?? '', 'j M Y')) ?></td>
                                    <td data-label="Registered" class="cell-muted"><?= $h($fmt($r['registered_at'] ?? '')) ?: '-' ?></td>
                                    <td data-label="Status"><span class="badge <?= $statusClass[$status] ?? 'badge-secondary' ?>"><?= $h($status ?: '-') ?></span></td>
                                    <td data-label="How recorded"><?= $h($howRecorded($r)) ?: '<span class="cell-muted">-</span>' ?></td>
                                    <td data-label="Reminders" class="er-reminders"><span title="Reminders sent: 30, 20, 10 minutes before and at the start"><?= (int)($r['reminder_stage'] ?? 0) ?>/<?= count(EVR_OFFSETS) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <p class="form-hint">Registrants get reminders 30, 20 and 10 minutes before each event day starts and at the start, asking whether they are coming (Confirmed or No Show). The emailed QR code records arrival; attendance is recorded when they scan the event QR code again at the end, and you can still correct it on the attendance page.</p>
        </div>
    <?php endif; ?>
    </div>
</div>

<div id="erPdfModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="erPdfTitle" aria-hidden="true">
    <div class="modal-content er-pdf-modal">
        <div class="modal-header">
            <h3 id="erPdfTitle"><i class="fas fa-file-pdf" aria-hidden="true"></i> <span>PDF preview</span></h3>
            <button type="button" class="close" aria-label="Close" data-pdf-close>&times;</button>
        </div>
        <div class="modal-body er-pdf-body">
            <div class="er-pdf-loading" id="erPdfLoading"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Building the PDF&hellip;</div>
            <iframe id="erPdfFrame" title="PDF preview" src="about:blank"></iframe>
        </div>
        <div class="modal-footer">
            <a id="erPdfOpen" href="#" target="_blank" rel="noopener" class="btn btn-soft"><i class="fas fa-up-right-from-square" aria-hidden="true"></i> Open in new tab</a>
            <a id="erPdfDownload" href="#" class="btn btn-primary"><i class="fas fa-download" aria-hidden="true"></i> Download</a>
            <button type="button" class="btn btn-secondary" data-pdf-close>Close</button>
        </div>
    </div>
</div>

<script>
(function () {
    const modal = document.getElementById('erPdfModal');
    const frame = document.getElementById('erPdfFrame');
    const loading = document.getElementById('erPdfLoading');
    const title = modal.querySelector('#erPdfTitle span');
    const openLink = document.getElementById('erPdfOpen');
    const download = document.getElementById('erPdfDownload');
    const previewUrl = (url) => url + (url.indexOf('?') === -1 ? '?' : '&') + 'preview=1';

    document.querySelectorAll('[data-pdf-preview]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const url = btn.getAttribute('data-pdf-preview');
            title.textContent = btn.getAttribute('data-pdf-title') || 'PDF preview';
            download.href = url;
            openLink.href = previewUrl(url);
            loading.hidden = false;
            frame.src = previewUrl(url);
            window.setTimeout(function () { loading.hidden = true; }, 15000); // some viewers never fire load
            openModal('erPdfModal');
        });
    });
    frame.addEventListener('load', function () { loading.hidden = true; });

    function close() {
        closeModal(modal);
        frame.src = 'about:blank';
    }
    modal.querySelectorAll('[data-pdf-close]').forEach((b) => b.addEventListener('click', close));
    modal.addEventListener('click', (e) => { if (e.target === modal) close(); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && modal.classList.contains('show')) close(); });
})();
</script>

<?php include 'includes/footer.php'; ?>
