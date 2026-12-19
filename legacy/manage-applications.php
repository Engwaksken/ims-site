<?php
ob_start();

$page_title = 'Manage Applications';
require_once 'includes/header.php';

check_role(['Administrator', 'Programs Lead', 'MEAL Lead']);

/*
|--------------------------------------------------------------------------
| HELPERS
|--------------------------------------------------------------------------
*/
if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

/*
|--------------------------------------------------------------------------
| OPPORTUNITY
|--------------------------------------------------------------------------
*/
$opportunity_id = isset($_GET['opportunity_id']) ? (int)$_GET['opportunity_id'] : 0;
if (!$opportunity_id) {
    $_SESSION['error'] = 'Invalid opportunity ID.';
    header('Location: application-opportunities');
    exit();
}

$opp_stmt = $conn->prepare('SELECT * FROM application_opportunities WHERE opportunity_id = ?');
$opp_stmt->bind_param('i', $opportunity_id);
$opp_stmt->execute();
$opp_result = $opp_stmt->get_result();

if (!$opp_result || $opp_result->num_rows === 0) {
    $_SESSION['error'] = 'Opportunity not found.';
    header('Location: application-opportunities');
    exit();
}
$opportunity = $opp_result->fetch_assoc();
$opp_stmt->close();

/*
|--------------------------------------------------------------------------
| FILTERS & SORT
|--------------------------------------------------------------------------
*/
$filter_status = isset($_GET['status']) ? sanitize_input($_GET['status']) : '';
$filter_stage  = isset($_GET['stage'])  ? sanitize_input($_GET['stage'])  : '';
// A district, or '-' for applications that give none.
$filter_location = is_string($_GET['location'] ?? null) ? trim($_GET['location']) : '';
// 'yes', 'registered', 'no' or 'event-12' (see ATTENDANCE below).
$filter_attendance = is_string($_GET['attendance'] ?? null) && preg_match('/^(yes|registered|no|event-\d+)$/', $_GET['attendance']) ? $_GET['attendance'] : '';
$search        = isset($_GET['search']) ? sanitize_input($_GET['search']) : '';
$sort          = isset($_GET['sort'])   ? sanitize_input($_GET['sort'])   : 'submitted_at';
$order         = isset($_GET['order'])  ? strtoupper(sanitize_input($_GET['order'])) : 'DESC';
$export        = isset($_GET['export']) ? sanitize_input($_GET['export']) : '';

if (!in_array($order, ['ASC', 'DESC'], true)) $order = 'DESC';

$valid_sorts = ['submitted_at', 'startup_name', 'location', 'dob', 'attended', 'status', 'business_stage', 'avg_score', 'review_count'];
if (!in_array($sort, $valid_sorts, true)) $sort = 'submitted_at';

/*
|--------------------------------------------------------------------------
| QUERY
|--------------------------------------------------------------------------
*/
require_once __DIR__ . '/includes/application-statuses.php';
app_status_repair_rejected($conn, $opportunity_id);

$where  = ['a.opportunity_id = ?'];
$types  = 'i';
$params = [$opportunity_id];

if ($filter_status !== '') {
    $where[] = 'a.status = ?';
    $types  .= 's';
    $params[] = $filter_status;
}
if ($filter_stage !== '') {
    $where[] = 'a.business_stage = ?';
    $types  .= 's';
    $params[] = $filter_stage;
}
if ($search !== '') {
    $where[] = '(a.startup_name LIKE ? OR a.contact_person LIKE ? OR a.email LIKE ? OR a.phone LIKE ?)';
    $types  .= 'ssss';
    $like = "%{$search}%";
    array_push($params, $like, $like, $like, $like);
}

$where_sql = 'WHERE ' . implode(' AND ', $where);

$order_sql = match ($sort) {
    'startup_name'   => "a.startup_name $order",
    'status'         => "a.status $order",
    'business_stage' => "a.business_stage $order",
    'avg_score'      => "agg.avg_score $order",
    'review_count'   => "agg.review_count $order",
    default          => "a.submitted_at $order",
};

$sql = "
    SELECT
        a.application_id,
        a.startup_name,
        a.business_stage,
        a.team_size,
        a.status,
        a.submitted_at,
        a.contact_person,
        a.email,
        a.phone,
        a.funding_sought,
        u.full_name AS applicant_name,
        COALESCE(agg.review_count, 0) AS review_count,
        COALESCE(agg.avg_score,    0) AS avg_score
    FROM applications a
    LEFT JOIN users u ON u.user_id = a.submitted_by
    LEFT JOIN (
        SELECT application_id,
               COUNT(*)                       AS review_count,
               ROUND(AVG(overall_score), 1)   AS avg_score
        FROM application_reviews
        GROUP BY application_id
    ) agg ON agg.application_id = a.application_id
    $where_sql
    ORDER BY $order_sql
";

$applications = [];
$stmt = $conn->prepare($sql);
if (!$stmt) die('SQL prepare failed: ' . $conn->error);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) $applications[] = $row;
$stmt->close();

/*
|--------------------------------------------------------------------------
| EXPORTS: columns picked on the page (cols=startup,gender,...; default all)
|--------------------------------------------------------------------------
*/
require_once __DIR__ . '/includes/application-export.php';
$export_columns = apx_columns();
$cols = apx_selected_columns($_GET['cols'] ?? null);

/*
|--------------------------------------------------------------------------
| ATTENDANCE: which applicants came to the events (includes/event-comparison.php)
|--------------------------------------------------------------------------
*/
require_once __DIR__ . '/includes/event-comparison.php';
$attendance = ['linked' => false, 'events' => [], 'applications' => []];
try {
    ev_links_ensure_schema($conn);
    $attendance = evc_application_attendance($conn, $opportunity);
} catch (Throwable $e) {
    error_log('[manage-applications] attendance: ' . $e->getMessage());
}
$attendance_counts = ['yes' => 0, 'registered' => 0, 'no' => 0];
$attendance_events = [];   // event id => applications whose applicant attended it
foreach ($applications as $i => $a) {
    $row = $attendance['applications'][(int)$a['application_id']] ?? null;
    $attended = $row['attended_events'] ?? [];
    $applications[$i]['attendance'] = $row;
    $applications[$i]['attendance_key'] = $attended ? 'yes' : (($row['registered_events'] ?? []) ? 'registered' : 'no');
    $applications[$i]['attended'] = implode('; ', array_map(static fn($id) => $attendance['events'][$id] ?? '', $attended))
        . ($attended && $row['check'] ? ' (check: ' . strtolower($row['match']) . ')' : '');
    $attendance_counts[$applications[$i]['attendance_key']]++;
    foreach ($attended as $id) {
        $attendance_events[$id] = ($attendance_events[$id] ?? 0) + 1;
    }
}
$attendance_labels = ['yes' => 'Attended at least one event', 'registered' => 'Registered, did not attend', 'no' => 'Never registered'];
$filter_event = str_starts_with($filter_attendance, 'event-') ? (int)substr($filter_attendance, 6) : 0;
$attendance_text = $filter_event > 0
    ? 'Attended: ' . ($attendance['events'][$filter_event] ?? 'unknown event')
    : ($attendance_labels[$filter_attendance] ?? '');
if ($filter_attendance !== '') {
    $applications = array_values(array_filter($applications, static fn($a) => $filter_event > 0
        ? in_array($filter_event, $a['attendance']['attended_events'] ?? [], true)
        : $a['attendance_key'] === $filter_attendance));
}
if ($sort === 'attended') {
    $amount = static fn($a) => [count($a['attendance']['attended_events'] ?? []), (int)($a['attendance']['days_attended'] ?? 0)];
    usort($applications, static fn($a, $b) => $order === 'ASC' ? $amount($a) <=> $amount($b) : $amount($b) <=> $amount($a));
}

// The district can be a column or a custom-form answer, so it is filtered here, not in SQL.
$profiles = apx_profiles($conn, $opportunity_id);
$locations = [];
foreach ($applications as $i => $a) {
    $profile = $profiles[(int)$a['application_id']] ?? apx_profile($a);
    $applications[$i]['profile'] = $profile;
    $place = $profile['place'] !== '' ? $profile['place'] : '-';
    $locations[$place] = ($locations[$place] ?? 0) + 1;
}
ksort($locations, SORT_NATURAL | SORT_FLAG_CASE);
if ($filter_location !== '') {
    $locations += [$filter_location => 0]; // keep the choice visible when other filters empty it
    $applications = array_values(array_filter(
        $applications,
        static fn($a) => ($a['profile']['place'] !== '' ? $a['profile']['place'] : '-') === $filter_location
    ));
}
if ($sort === 'location' || $sort === 'dob') {
    $sortKey = $sort === 'dob' ? 'dob' : 'place';
    usort($applications, static function ($a, $b) use ($order, $sortKey) {
        [$x, $y] = [(string)($a['profile'][$sortKey] ?? ''), (string)($b['profile'][$sortKey] ?? '')];
        if ($x === '' || $y === '') {
            return ($x === '') <=> ($y === ''); // not given: always last
        }
        return $order === 'ASC' ? strnatcasecmp($x, $y) : strnatcasecmp($y, $x);
    });
}

/*
|--------------------------------------------------------------------------
| SUMMARY: per-day submissions, rates and pie charts (includes/application-summary.php)
|--------------------------------------------------------------------------
| Follows the filters of the Applications tab; ?aday=Y-m-d narrows to one day.
| Export: ?export=summary&format=pdf|csv.
*/
require_once __DIR__ . '/includes/application-summary.php';
$aps_days = aps_days($applications);
$aps_day = in_array((string)($_GET['aday'] ?? ''), $aps_days, true) ? (string)$_GET['aday'] : '';
$aps_sent = aps_sent($applications, $aps_day);
$aps_totals = aps_figures($aps_sent);
$aps_day_rows = aps_day_rows($applications, $aps_day === '' ? $aps_days : [$aps_day]);
$aps_charts = aps_charts($aps_sent);
$aps_drafts = count(array_filter($applications, 'aps_is_draft'));
$aps_scope = $aps_day === '' ? 'All days' : date('l, j F Y', strtotime($aps_day));
$aps_filters = [];
if ($filter_status !== '') $aps_filters[] = 'Status: ' . $filter_status;
if ($filter_stage  !== '') $aps_filters[] = 'Stage: ' . $filter_stage;
if ($filter_location !== '') $aps_filters[] = 'District / Location: ' . ($filter_location === '-' ? 'Not given' : $filter_location);
if ($attendance_text !== '') $aps_filters[] = $attendance_text;
if ($search !== '') $aps_filters[] = 'Search: "' . $search . '"';
$aps_keep = array_filter([
    'opportunity_id' => $opportunity_id, 'status' => $filter_status, 'stage' => $filter_stage, 'location' => $filter_location,
    'attendance' => $filter_attendance, 'search' => $search,
], static fn($v) => $v !== '' && $v !== 0);
$aps_url = static fn(array $extra): string => 'manage-applications?' . http_build_query($aps_keep + array_filter(['aday' => $aps_day]) + $extra);

if ($export === 'summary') {
    while (ob_get_level() > 0) ob_end_clean();
    $aps_file = 'applications_' . $opportunity_id . '_summary_' . ($aps_day !== '' ? $aps_day : 'all-days');
    log_action($_SESSION['user_id'], 'Export Data', 'applications', $opportunity_id, 'Application summary ' . strtoupper((string)($_GET['format'] ?? 'pdf')) . ' · ' . $aps_scope);
    if (($_GET['format'] ?? '') === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=' . $aps_file . '.csv');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        ims_fputcsv($out, ['Applications: ' . ($opportunity['opportunity_title'] ?? '') . ' - Summary']);
        ims_fputcsv($out, ['Days', $aps_scope]);
        if ($aps_filters) ims_fputcsv($out, ['Filters', implode(', ', $aps_filters)]);
        ims_fputcsv($out, ['Drafts not sent', $aps_drafts]);
        ims_fputcsv($out, []);
        ims_fputcsv($out, ['Day', 'Received', 'Female', 'Male', 'Female %', 'PWD', 'Refugees', 'Attended an event', 'Attended %', 'Shortlisted', 'Accepted', 'Rejected']);
        $line = static fn(string $label, array $r): array => [$label, $r['received'], $r['female'], $r['male'], $r['female_pct'], $r['pwd'], $r['refugee'], $r['attended'], $r['attended_pct'], $r['shortlisted'], $r['accepted'], $r['rejected']];
        foreach ($aps_day_rows as $day => $r) ims_fputcsv($out, $line($day, $r));
        if (count($aps_day_rows) > 1) ims_fputcsv($out, $line('Total', $aps_totals));
        foreach ($aps_charts as $title => $c) {
            ims_fputcsv($out, []);
            ims_fputcsv($out, [$title, $c['note']]);
            foreach ($c['slices'] as $s) ims_fputcsv($out, [$s['label'], $s['count'], evs_pct((int)$s['count'], (int)$c['total']) . '%']);
        }
        fclose($out);
        exit();
    }

    require_once __DIR__ . '/../vendor/autoload.php';
    require_once __DIR__ . '/includes/pdf-branding.php';
    require_once __DIR__ . '/includes/partner-logos.php';
    $cell = static fn($v): string => '<td>' . h($v) . '</td>';
    $dayRowsHtml = '';
    foreach ($aps_day_rows as $day => $r) {
        $dayRowsHtml .= '<tr><td>' . h(date('D j M Y', strtotime($day))) . '</td>' . $cell($r['received']) . $cell($r['female']) . $cell($r['male'])
            . $cell($r['pwd']) . $cell($r['refugee']) . $cell($r['attended'] . ' (' . $r['attended_pct'] . '%)') . $cell($r['shortlisted']) . $cell($r['accepted']) . $cell($r['rejected']) . '</tr>';
    }
    if (count($aps_day_rows) > 1) {
        $t = $aps_totals;
        $dayRowsHtml .= '<tr class="tot"><td>Total</td>' . $cell($t['received']) . $cell($t['female']) . $cell($t['male']) . $cell($t['pwd']) . $cell($t['refugee'])
            . $cell($t['attended'] . ' (' . $t['attended_pct'] . '%)') . $cell($t['shortlisted']) . $cell($t['accepted']) . $cell($t['rejected']) . '</tr>';
    }
    if ($dayRowsHtml === '') {
        $dayRowsHtml = '<tr><td colspan="10" style="text-align:center;color:#777">No applications received.</td></tr>';
    }
    $stat = static fn(string $label, $value): string => '<td><strong>' . h($value) . '</strong><br>' . h($label) . '</td>';
    $html = '<!doctype html><html><head><meta charset="utf-8"><style>
        @page { margin: 70px 28px 40px 28px; }
        body{font-family:"DejaVu Sans",Arial,sans-serif;font-size:10px;color:#222}
        h1{font-size:16px;margin:0 0 2px} h2{font-size:12px;margin:14px 0 6px} .muted{color:#666}
        table.days,table.stats{width:100%;border-collapse:collapse} table.days th,table.days td,table.stats td{border:1px solid #ddd;padding:5px 6px;text-align:left}
        table.days th{background:#f2f2f2} table.stats td{text-align:center} table.stats strong{font-size:14px} tr.tot td{font-weight:bold;background:#fafafa}
        tr{page-break-inside:avoid}
        ' . evs_pdf_chart_css() . '
        .footer{margin-top:10px;font-size:8.5px;color:#777;text-align:right}
    </style></head><body>
        <h1>Applications: ' . h($opportunity['opportunity_title'] ?? '') . '</h1>
        <div class="muted">Application summary &middot; ' . h($aps_scope) . ($aps_filters ? ' &middot; ' . h(implode(', ', $aps_filters)) : '') . '</div>
        <h2>Overview</h2>
        <table class="stats"><tr>' . $stat('Received', $aps_totals['received']) . $stat('Female', $aps_totals['female'] . ' (' . $aps_totals['female_pct'] . '%)')
            . $stat('Attended an event', $aps_totals['attended_pct'] . '%') . $stat('Shortlisted', $aps_totals['shortlisted'])
            . $stat('Accepted', $aps_totals['accepted'] . ' (' . $aps_totals['accepted_pct'] . '%)') . $stat('Drafts not sent', $aps_drafts) . '</tr></table>
        <h2>Summary per day</h2>
        <table class="days"><thead><tr><th>Day</th><th>Received</th><th>Female</th><th>Male</th><th>PWD</th><th>Refugees</th><th>Attended an event</th><th>Shortlisted</th><th>Accepted</th><th>Rejected</th></tr></thead><tbody>' . $dayRowsHtml . '</tbody></table>
        <h2>Charts</h2>
        ' . evs_pdf_charts($aps_charts, 3) . '
        <div class="footer">' . h(ims_brand_name()) . ' &middot; Generated ' . h(date('j M Y, H:i')) . '</div>
    </body></html>';
    $pdf = new \Dompdf\Dompdf();
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('A4', 'portrait');
    $pdf->render();
    ims_brand_pdf($pdf, pl_pdf_logos($conn, (int)($opportunity['project_id'] ?? 0), (int)($opportunity['program_id'] ?? 0)));
    $pdf->stream($aps_file . '.pdf', ['Attachment' => ($_GET['preview'] ?? '') !== '1']);
    exit();
}

/*
|--------------------------------------------------------------------------
| CSV EXPORT
|--------------------------------------------------------------------------
*/
if ($export === 'csv') {
    // Drop the page header HTML buffered by ob_start() so only the CSV is sent.
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=applications_' . $opportunity_id . '_' . date('Ymd_His') . '.csv');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // lets Excel read the file as UTF-8
    // "All application questions": one column per question, after the picked columns.
    $questionCols = ['headings' => [], 'values' => []];
    if (in_array('questions', $cols, true)) {
        try {
            $questionCols = apx_question_columns($conn, $opportunity_id, array_column($applications, 'application_id'));
        } catch (Throwable $e) {
            error_log('[manage-applications] question columns: ' . $e->getMessage());
        }
    }
    $csvCols = array_values(array_diff($cols, ['questions']));
    ims_fputcsv($out, array_merge(
        array_map(static fn($key) => $export_columns[$key][0], $csvCols),
        array_values($questionCols['headings'])
    ));
    foreach ($applications as $a) {
        $answers = $questionCols['values'][(int)$a['application_id']] ?? [];
        ims_fputcsv($out, array_merge(
            array_map(static fn($key) => apx_cell($key, $a), $csvCols),
            array_map(static fn($key) => $answers[$key] ?? '', array_keys($questionCols['headings']))
        ));
    }
    fclose($out);
    exit();
}

/*
|--------------------------------------------------------------------------
| STATS
|--------------------------------------------------------------------------
*/
$stats = ['total'=>count($applications),'submitted'=>0,'under_review'=>0,'shortlisted'=>0,'waitlisted'=>0,'accepted'=>0,'rejected'=>0];
foreach ($applications as $a) {
    $st = strtoupper(trim($a['status'] ?? ''));
    if ($st === 'SUBMITTED')    $stats['submitted']++;
    if ($st === 'UNDER REVIEW') $stats['under_review']++;
    if ($st === 'SHORTLISTED')  $stats['shortlisted']++;
    if ($st === 'WAITLISTED')   $stats['waitlisted']++;
    if ($st === 'ACCEPTED')     $stats['accepted']++;
    if ($st === 'REJECTED')     $stats['rejected']++;
}

/*
|--------------------------------------------------------------------------
| PDF EXPORT (same filters and sort as the list on screen)
|--------------------------------------------------------------------------
*/
if ($export === 'pdf') {
    require_once __DIR__ . '/../vendor/autoload.php';
    require_once __DIR__ . '/includes/pdf-branding.php';

    $filters = [];
    if ($filter_status !== '') $filters[] = 'Status: ' . $filter_status;
    if ($filter_stage  !== '') $filters[] = 'Stage: ' . $filter_stage;
    if ($filter_location !== '') $filters[] = 'District / Location: ' . ($filter_location === '-' ? 'Not given' : $filter_location);
    if ($attendance_text !== '') $filters[] = $attendance_text;
    if ($search        !== '') $filters[] = 'Search: "' . $search . '"';

    $summary = [
        'Total' => $stats['total'], 'Submitted' => $stats['submitted'], 'Under Review' => $stats['under_review'],
        'Shortlisted' => $stats['shortlisted'], 'Waitlisted' => $stats['waitlisted'],
        'Accepted' => $stats['accepted'], 'Rejected' => $stats['rejected'],
    ];

    // Email and phone share one column when both are picked.
    $pdfCols = [];
    $pdfKeys = array_diff($cols, ['questions']) ?: array_diff(array_keys($export_columns), ['questions']);
    foreach ($pdfKeys as $key) {   // the question columns are too wide for a PDF
        $pdfCols[$key] = [$export_columns[$key][0], $export_columns[$key][2]];
    }
    $joinPhone = isset($pdfCols['email'], $pdfCols['phone']);
    if ($joinPhone) {
        $pdfCols['email'][0] = 'Email / Phone';
        unset($pdfCols['phone']);
    }

    $widthTotal = array_sum(array_column($pdfCols, 1));
    $headHtml = '<th class="num" style="width:3%">#</th>';
    foreach ($pdfCols as [$heading, $weight]) {
        $headHtml .= '<th style="width:' . round($weight * 97 / $widthTotal, 2) . '%">' . h($heading) . '</th>';
    }
    $listFont = count($pdfCols) > 11 ? 7 : 8;

    $rows = '';
    foreach ($applications as $i => $a) {
        $rows .= '<tr><td class="num">' . ($i + 1) . '</td>';
        foreach (array_keys($pdfCols) as $key) {
            $value = trim((string)apx_cell($key, $a));
            if ($key === 'contact' && $value === '') {
                $value = trim((string)($a['applicant_name'] ?? ''));
            } elseif ($key === 'stage') {
                // Stage options read "Growth Stage - long description": the name is enough here.
                $value = trim((string)preg_split('/\s+[\x{2013}\x{2014}-]\s+/u', $value, 2)[0]);
            } elseif ($key === 'submitted' && $value !== '') {
                $value = date('d M Y', strtotime($value));
            } elseif ($key === 'dob') {
                $value = apx_dob_label($value);
            } elseif ($key === 'funding' && is_numeric($value)) {
                $value = number_format((float)$value);
            }

            $cell = h($value);
            if ($key === 'email' && $joinPhone) {
                $cell = implode('<br>', array_filter([$cell, h(trim((string)$a['phone']))], static fn($v) => $v !== ''));
            }
            if ($cell === '') {
                $cell = '-';
            }
            $rows .= '<td>' . ($key === 'startup' ? '<strong>' . $cell . '</strong>' : $cell) . '</td>';
        }
        $rows .= '</tr>';
    }
    if ($rows === '') {
        $rows = '<tr><td colspan="' . (count($pdfCols) + 1) . '" class="empty">No applications match the current filters.</td></tr>';
    }

    $summaryHtml = '';
    foreach ($summary as $label => $count) {
        $summaryHtml .= '<td><span class="lbl">' . h($label) . '</span><br><span class="val">' . (int)$count . '</span></td>';
    }

    $html = '<!doctype html><html><head><meta charset="utf-8"><style>
        @page { margin: 70px 28px 40px 28px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #1f2937; }
        h1 { font-size: 15px; margin: 0 0 2px; }
        .meta { color: #6b7280; margin: 0 0 10px; }
        table.sum { border-collapse: collapse; margin-bottom: 12px; }
        table.sum td { border: 1px solid #e5e7eb; padding: 4px 10px; text-align: center; }
        .lbl { color: #6b7280; font-size: 8px; } .val { font-size: 12px; font-weight: bold; }
        table.list { width: 100%; border-collapse: collapse; table-layout: fixed; font-size: ' . $listFont . 'px; }
        table.list th { background: #f3f4f6; text-align: left; padding: 5px 4px; border-bottom: 1px solid #d1d5db; }
        table.list td { padding: 4px; border-bottom: 1px solid #e5e7eb; vertical-align: top; word-wrap: break-word; }
        table.list thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        .num { text-align: right; } .empty { text-align: center; color: #6b7280; padding: 12px; }
        ' . evs_pdf_chart_css() . ' .charts-wrap { margin-bottom: 12px; }
    </style></head><body>'
        . '<h1>Applications: ' . h($opportunity['opportunity_title'] ?? '') . '</h1>'
        . '<p class="meta">' . h(ims_brand_name()) . ' &middot; Generated ' . h(date('d M Y H:i'))
        . ($filters ? ' &middot; ' . h(implode(', ', $filters)) : '') . '</p>'
        . '<table class="sum"><tr>' . $summaryHtml . '</tr></table>'
        . (aps_sent($applications) ? '<div class="charts-wrap">' . evs_pdf_charts(aps_charts(aps_sent($applications)), 4) . '</div>' : '')
        . '<table class="list"><thead><tr>' . $headHtml . '</tr></thead>'
        . '<tbody>' . $rows . '</tbody></table></body></html>';

    $pdf = new \Dompdf\Dompdf();
    $pdf->loadHtml($html);
    $pdf->setPaper('A4', 'landscape');
    $pdf->render();
    require_once __DIR__ . '/includes/partner-logos.php';
    ims_brand_pdf($pdf, pl_pdf_logos($conn, (int)($opportunity['project_id'] ?? 0), (int)($opportunity['program_id'] ?? 0)));

    // Drop the page header HTML buffered by ob_start() so only the PDF is sent.
    while (ob_get_level() > 0) ob_end_clean();
    $pdf->stream('applications_' . $opportunity_id . '_' . date('Ymd_His') . '.pdf', ['Attachment' => 1]);
    exit();
}

$stages = array_values(array_filter(array_unique(array_map(fn($x) => $x['business_stage'] ?? '', $applications))));
sort($stages);

$scored = array_filter($applications, fn($a) => (float)($a['avg_score'] ?? 0) > 0);
$avg_score = !empty($scored)
    ? round(array_sum(array_map(fn($a) => (float)$a['avg_score'], $scored)) / count($scored), 1)
    : 0;

$status_options = ['Draft','Submitted','Under Review','Approved','Rejected','Waitlisted','Shortlisted','Accepted'];

/*
|--------------------------------------------------------------------------
| DRAFT REMINDERS
|--------------------------------------------------------------------------
*/
require_once __DIR__ . '/includes/application-reminders.php';
require_once __DIR__ . '/includes/application-statuses.php';
$rem_ready     = apprem_ensure_schema($conn);
$rem_settings  = $rem_ready ? apprem_settings($conn) : ['enabled' => false, 'days_before' => [], 'updated_at' => null];
$rem_last      = $rem_ready ? apprem_last_reminded($conn, $opportunity_id) : [];
$rem_open      = $rem_ready ? apprem_fetch_drafts($conn, $opportunity_id) : [];
$rem_open_ids  = array_fill_keys(array_map(fn($d) => (int)$d['application_id'], $rem_open), true);
$rem_no_email  = count(array_filter($rem_open, fn($d) => !filter_var(trim((string)($d['email'] ?? '')), FILTER_VALIDATE_EMAIL)));
$rem_deadline  = (string)($opportunity['deadline'] ?? '');
$rem_opp_open  = ($opportunity['status'] ?? '') === 'Published' && $rem_deadline !== '' && substr($rem_deadline, 0, 10) >= date('Y-m-d');
$rem_days_left = $rem_opp_open ? apprem_days_left($rem_deadline) : null;
$rem_is_admin  = ($_SESSION['role'] ?? '') === 'Administrator';
$rem_recent    = $rem_ready ? apprem_recent_ids($conn, $opportunity_id, 3600) : [];
$rem_scope_all = $rem_is_admin && (($_GET['rem_scope'] ?? '') === 'all');
$rem_stats     = $rem_ready ? apprem_stats($conn, $rem_scope_all ? 0 : $opportunity_id) : null;

// Assign reviewers to the ticked applications (same rules as Manage Reviewers).
require_once __DIR__ . '/includes/reviewer-pool.php';
$ma_can_assign = ims_allowed('reviewers.manage', ['Administrator', 'MEAL Lead', 'Programs Lead', 'Program Director'], 'Manage reviewers, review types and assignments');
$ma_pool = [];
$ma_review_types = [];
if ($ma_can_assign) {
    try {
        foreach (ims_reviewer_pool_list($conn) as $r) {
            if (!empty($r['in_pool']) || ($r['role'] ?? '') === 'Reviewer') {
                $ma_pool[] = $r;
            }
        }
        $res = $conn->query('SELECT review_type_id, name FROM review_types WHERE is_active = 1 ORDER BY sort_order ASC, name ASC');
        while ($res && ($row = $res->fetch_assoc())) {
            $ma_review_types[] = $row;
        }
    } catch (Throwable $e) {
        error_log('[manage-applications] reviewers: ' . $e->getMessage());
    }
}

// Outcomes are internal until released through Application Communications.
require_once __DIR__ . '/includes/application-comms.php';
$acg_ready  = acg_ensure_schema($conn);
$se_pending = $acg_ready ? appstatus_pending($conn, $opportunity_id) : [];
$se_counts  = [];
foreach ($se_pending as $se_row) {
    $se_counts[$se_row['status']] = ($se_counts[$se_row['status']] ?? 0) + 1;
}
$acg_lock = $acg_ready ? acg_scope_lock($conn, $opportunity_id) : ['Communication tables are unavailable.'];
$rem_dt        = fn($v) => $v ? date('d M Y, H:i', strtotime((string)$v)) : '-';
$rem_modal_data = [];
foreach ($rem_open as $d) {
    $did = (int)$d['application_id'];
    $rem_modal_data[] = [
        'id'       => $did,
        'startup'  => (string)($d['startup_name'] ?? ''),
        'contact'  => (string)($d['contact_name'] ?? ''),
        'email'    => (string)($d['email'] ?? ''),
        'hasEmail' => (bool)filter_var(trim((string)($d['email'] ?? '')), FILTER_VALIDATE_EMAIL),
        'recent'   => isset($rem_recent[$did]),
        'last'     => isset($rem_last[$did]) ? date('d M Y, H:i', strtotime($rem_last[$did]['sent_at'])) : '',
        'count'    => (int)($rem_last[$did]['count'] ?? 0),
    ];
}
$rem_days_text = $rem_settings['days_before']
    ? implode(', ', array_map(fn($d) => $d === 0 ? 'on the deadline day' : $d . ' day' . ($d === 1 ? '' : 's'), $rem_settings['days_before']))
    : 'no days set';
?>

<style>
/* -- manage-applications page-specific layout -- */

/* Sortable column headers */
.ma-table th.sortable { cursor: pointer; user-select: none; transition: color .12s, background .12s; }
.ma-table th.sortable:hover,
.ma-table th.sort-active { color: var(--brand-600); background: var(--brand-50); }
.ma-table th .sort-icon { margin-left: 4px; font-size: 10px; opacity: .6; }
.ma-table th.ma-col-check { width: 44px; }
.ma-table th.ma-col-actions { width: 130px; }

.ma-check { width: 15px; height: 15px; accent-color: var(--brand-500); }

/* Startup name cell */
.ma-startup-name { font-size: 13.5px; font-weight: 700; color: var(--ink-700); margin-bottom: 3px; }
.ma-startup-sub { font-size: 11.5px; color: var(--ink-300); display: flex; gap: 10px; flex-wrap: wrap; }
.ma-startup-sub i { color: var(--brand-400); }
.ma-cell-sm { font-size: 12px; }
.ma-nowrap { white-space: nowrap; }
.ma-att-check { margin-top: 4px; font-size: 11.5px; font-weight: 600; color: var(--amber-fg, #92400e); }

/* Score circle */
.ma-score {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 44px;
    height: 44px;
    border-radius: 50%;
    font-weight: 800;
    font-size: 13px;
    flex-shrink: 0;
}
.ma-score.high   { background: var(--green-bg); color: var(--green-fg); border: 2px solid var(--green-border); }
.ma-score.medium { background: var(--amber-bg); color: var(--amber-fg); border: 2px solid var(--amber-border); }
.ma-score.low    { background: var(--red-bg);   color: var(--red-fg);   border: 2px solid var(--red-border); }
.ma-score.none   { color: var(--ink-200); font-size: 18px; }

.ma-actions { display: flex; gap: 5px; align-items: center; }

/* Utility buttons under the filters */
.ma-utility-row { display: flex; gap: 8px; flex-wrap: wrap; padding-top: 10px; border-top: 1px solid var(--ink-50); }
.ma-filters { margin-bottom: 12px; }
.ma-export-cols { margin-top: 12px; border: 1px solid var(--ink-50); border-radius: 8px; }
.ma-export-cols summary { display: flex; align-items: center; gap: 8px; padding: 10px 12px; cursor: pointer; font-weight: 600; list-style: none; }
.ma-export-cols summary::-webkit-details-marker { display: none; }
.ma-export-cols summary .fa-chevron-down { margin-left: auto; transition: transform .15s; }
.ma-export-cols[open] summary .fa-chevron-down { transform: rotate(180deg); }
.ma-export-body { padding: 12px; border-top: 1px solid var(--ink-50); }
.ma-export-groups { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; }
.ma-export-groups fieldset { border: 0; margin: 0; padding: 0; min-width: 0; }
.ma-export-groups legend { font-weight: 600; margin-bottom: 4px; }
.ma-export-groups label { display: flex; align-items: center; gap: 8px; padding: 3px 0; cursor: pointer; }
.ma-export-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }

/* Bulk actions bar */
.ma-bulk-bar {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    padding: 12px 16px;
    background: var(--brand-50);
    border-bottom: 1px solid var(--brand-100);
    font-size: 13px;
}
.ma-bulk-label { display: flex; align-items: center; gap: 7px; font-weight: 700; color: var(--ink-700); cursor: pointer; margin: 0; }
.ma-bulk-divider { width: 1px; height: 20px; background: var(--brand-200); flex-shrink: 0; }
.ma-selected-count { font-weight: 700; color: var(--brand-600); white-space: nowrap; }
.ma-bulk-bar .form-control { width: auto; min-width: 200px; margin: 0; }

.ma-status-emails { border-left: 4px solid var(--brand-500, #2563eb); }
.ma-status-emails .card-body { display: flex; flex-direction: column; gap: 10px; }
.ma-se-head { display: flex; gap: 10px; align-items: flex-start; }
.ma-se-head h3 { margin: 0 0 2px; font-size: 15px; }
.ma-se-head p { margin: 0; font-size: 13px; color: var(--ink-500, #64748b); }
.ma-se-form { display: flex; gap: 14px; align-items: center; flex-wrap: wrap; }
.ma-se-form label { display: flex; align-items: center; gap: 6px; font-weight: 600; font-size: 13px; margin: 0; cursor: pointer; }
.ma-se-list { font-size: 13px; }
.ma-se-list ul { margin: 6px 0 0; padding-left: 18px; columns: 2; }
.ma-se-reasons { margin: 6px 0; padding-left: 18px; font-size: 13px; color: var(--ink-700, #334155); }
.ma-status-emails .card-body > .btn { margin-top: 10px; }

/* Tabs */
.ma-tabs { margin-bottom: 0; }
.ma-tab-panel.active { display: flex; flex-direction: column; gap: 20px; }

.ma-reminded { display: block; font-size: 11px; color: var(--ink-300); margin-top: 4px; white-space: nowrap; }
.ma-rem-body { display: grid; gap: 14px; }
.ma-rem-summary { margin: 0; font-size: 13.5px; color: var(--ink-600); }
.ma-rem-forms { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 16px; }
.ma-rem-box { border: 1px solid var(--ink-50); border-radius: 10px; padding: 14px; }
.ma-rem-box h4 { margin: 0 0 8px; font-size: 13.5px; }
.ma-rem-box .form-group { margin-bottom: 10px; }
.ma-rem-intro { margin: 0 0 12px; font-size: 13.5px; }
.ma-rev-list { padding: 4px; }
.ma-rev-item { display: flex; align-items: center; gap: 8px; padding: 6px 8px; border-radius: 6px; cursor: pointer; font-weight: normal; margin: 0; }
.ma-rev-item:hover { background: var(--ink-50, #f3f4f6); }
.ma-rem-list { max-height: 260px; overflow-y: auto; border: 1px solid var(--ink-50); border-radius: 8px; margin-bottom: 14px; }
.ma-rem-list table { width: 100%; margin: 0; font-size: 12.5px; }
.ma-rs-meta { margin: 0; font-size: 12.5px; color: var(--ink-400); }
.ma-rs-section { border: 1px solid var(--ink-50); border-radius: 10px; }
.ma-rs-section > summary { cursor: pointer; padding: 10px 14px; font-weight: 600; font-size: 13.5px; }
.ma-rs-section .table-responsive { max-height: 360px; overflow: auto; }
.ma-rs-section table { width: 100%; margin: 0; font-size: 12.5px; }
.ma-rs-err { color: var(--red-fg, #c0392b); font-size: 11.5px; overflow-wrap: anywhere; }
.ma-rs-scope { font-size: 12.5px; font-weight: 400; }
.ma-rem-list th { position: sticky; top: 0; background: var(--surface, #fff); }
.ma-rem-list td, .ma-rem-list th { padding: 7px 10px; vertical-align: top; }
.ma-rem-list tr.is-skipped td { color: var(--ink-300); }
.ma-rem-sub { display: block; font-size: 11.5px; color: var(--ink-300); }
.ma-rem-flag { display: inline-block; font-size: 11px; font-weight: 700; }
.ma-rem-flag.ok { color: var(--green-fg); }
.ma-rem-flag.skip { color: var(--amber-fg); }

@media (max-width: 640px) {
    .ma-bulk-bar { flex-direction: column; align-items: stretch; }
    .ma-bulk-bar .form-control { min-width: 0; width: 100%; }
}
<?= evs_page_css() ?>
.ma-sum-bar{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:16px}
.ma-sum-bar .form-label{margin:0;font-weight:600}
.ma-sum-bar .form-control{flex:0 1 220px;width:auto}
.ma-sum-actions{display:flex;gap:8px;flex-wrap:wrap;margin-left:auto}
</style>

<div class="page-stack">

<!-- -- Hero -------------------------------------------------- -->
<div class="page-hero">
    <div>
        <h1><i class="fas fa-file-alt" aria-hidden="true"></i> Manage Applications</h1>
        <p><?= h($opportunity['opportunity_type'] ?? 'Opportunity') ?>: <?= h($opportunity['opportunity_title']) ?></p>
    </div>
    <div class="hero-actions">
        <span class="badge <?= $acg_lock ? 'badge-danger' : 'badge-success' ?>" title="Decision communication">
            <i class="fas <?= $acg_lock ? 'fa-lock' : 'fa-lock-open' ?>" aria-hidden="true"></i>
            <?= $acg_lock ? 'Outcomes locked' : 'Outcomes can be released' ?>
        </span>
        <a href="application-opportunities" class="btn">
            <i class="fas fa-arrow-left" aria-hidden="true"></i> Back
        </a>
        <a href="view-opportunity?id=<?= $opportunity_id ?>" class="btn btn-primary">
            <i class="fas fa-eye" aria-hidden="true"></i> View Opportunity
        </a>
    </div>
</div>

<!-- -- Stats -------------------------------------------------- -->
<div class="stats-grid reports-stats">
    <div class="stat-card">
        <div class="stat-icon bg-primary"><i class="fas fa-file-alt"></i></div>
        <div class="stat-info">
            <span class="stat-label">Total</span>
            <span class="stat-value"><?= (int)$stats['total'] ?></span>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon bg-blue">
            <i class="fas fa-paper-plane"></i>
        </div>
        <div class="stat-info">
            <span class="stat-label">Submitted</span>
            <span class="stat-value"><?= (int)$stats['submitted'] ?></span>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon bg-amber"><i class="fas fa-eye"></i></div>
        <div class="stat-info">
            <span class="stat-label">Reviewing</span>
            <span class="stat-value"><?= (int)$stats['under_review'] ?></span>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon bg-purple"><i class="fas fa-star"></i></div>
        <div class="stat-info">
            <span class="stat-label">Shortlisted</span>
            <span class="stat-value"><?= (int)$stats['shortlisted'] ?></span>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon bg-slate"><i class="fas fa-hourglass-half"></i></div>
        <div class="stat-info">
            <span class="stat-label">Waitlisted</span>
            <span class="stat-value"><?= (int)$stats['waitlisted'] ?></span>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon bg-green"><i class="fas fa-check-circle"></i></div>
        <div class="stat-info">
            <span class="stat-label">Accepted</span>
            <span class="stat-value"><?= (int)$stats['accepted'] ?></span>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon bg-red"><i class="fas fa-times-circle"></i></div>
        <div class="stat-info">
            <span class="stat-label">Rejected</span>
            <span class="stat-value"><?= (int)$stats['rejected'] ?></span>
        </div>
    </div>
    <div class="stat-card" data-stat-href="manage-applications?opportunity_id=<?= (int)$opportunity_id ?>&amp;tab=communication">
        <div class="stat-icon <?= $se_pending ? 'bg-amber' : 'bg-slate' ?>"><i class="fas fa-envelope" aria-hidden="true"></i></div>
        <div class="stat-info">
            <span class="stat-label">Not yet communicated</span>
            <span class="stat-value"><?= count($se_pending) ?></span>
            <span class="stat-sub"><?= $acg_lock ? 'Locked' : 'Can be released' ?></span>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-icon bg-teal">
            <i class="fas fa-chart-line"></i>
        </div>
        <div class="stat-info">
            <span class="stat-label">Avg Score</span>
            <span class="stat-value"><?= number_format($avg_score, 1) ?></span>
        </div>
    </div>
</div>

<!-- -- Tabs ---------------------------------------------------- -->
<?php
$ma_tabs = ['applications' => ['fa-list', 'Applications', (int)$stats['total']],
            'summary' => ['fa-chart-pie', 'Summary', count(aps_sent($applications))],
            'communication' => ['fa-envelope-open-text', 'Decision communication', count($se_pending)]];
if ($rem_ready) {
    $ma_tabs['reminders'] = ['fa-bell', 'Draft reminders', count($rem_open)];
    if ($rem_stats !== null) {
        $ma_tabs['stats'] = ['fa-chart-bar', 'Reminder statistics', (int)$rem_stats['totals']['attempts']];
    }
}
$ma_tab = (string)($_GET['tab'] ?? 'applications');
if (!isset($ma_tabs[$ma_tab])) $ma_tab = 'applications';
?>
<div class="tab-shell ma-tabs">
<nav class="tab-nav" role="tablist" aria-label="Manage applications sections">
    <?php foreach ($ma_tabs as $key => [$ico, $lbl, $cnt]): ?>
    <button class="tab-btn<?= $ma_tab === $key ? ' active' : '' ?>" type="button" role="tab"
            id="ma-tabbtn-<?= h($key) ?>" aria-controls="ma-tab-<?= h($key) ?>"
            aria-selected="<?= $ma_tab === $key ? 'true' : 'false' ?>" data-ma-tab="<?= h($key) ?>">
        <i class="fas <?= h($ico) ?>" aria-hidden="true"></i> <?= h($lbl) ?>
        <span class="badge badge-secondary"><?= (int)$cnt ?></span>
    </button>
    <?php endforeach; ?>
</nav>
</div>

<div id="ma-tab-applications" class="tab-panel ma-tab-panel<?= $ma_tab === 'applications' ? ' active' : '' ?>" role="tabpanel" aria-labelledby="ma-tabbtn-applications">
<!-- -- Filter bar ---------------------------------------------- -->
<div class="card">
    <div class="card-body">
        <form method="GET" action="">
            <input type="hidden" name="opportunity_id" value="<?= $opportunity_id ?>">

            <div class="filters-bar ma-filters" role="search" aria-label="Filter applications">

                <!-- Search -->
                <div class="search-input-wrap filters-grow">
                    <i class="fas fa-search" aria-hidden="true"></i>
                    <input type="text" name="search" class="form-control"
                           placeholder="Startup, contact, email, phone..."
                           value="<?= h($search) ?>">
                </div>

                <!-- Status -->
                <select name="status" class="form-control">
                    <option value="">All Statuses</option>
                    <?php foreach ($status_options as $opt): ?>
                        <option value="<?= h($opt) ?>" <?= $filter_status === $opt ? 'selected' : '' ?>><?= h($opt) ?></option>
                    <?php endforeach; ?>
                </select>

                <!-- Stage -->
                <?php if (!empty($stages)): ?>
                <select name="stage" class="form-control">
                    <option value="">All Stages</option>
                    <?php foreach ($stages as $stage): ?>
                        <option value="<?= h($stage) ?>" <?= $filter_stage === $stage ? 'selected' : '' ?>><?= h($stage) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php endif; ?>

                <!-- Event attendance -->
                <select name="attendance" class="form-control" aria-label="Event attendance">
                    <option value="">Any Attendance</option>
                    <?php foreach ($attendance_labels as $key => $label): ?>
                        <option value="<?= $key ?>" <?= $filter_attendance === $key ? 'selected' : '' ?>><?= h($label) ?> (<?= (int)$attendance_counts[$key] ?>)</option>
                    <?php endforeach; ?>
                    <?php if ($attendance_events || $filter_event > 0): ?>
                    <optgroup label="Attended this event">
                        <?php foreach ($attendance_events + ($filter_event > 0 ? [$filter_event => 0] : []) as $id => $count): ?>
                            <option value="event-<?= (int)$id ?>" <?= $filter_event === (int)$id ? 'selected' : '' ?>><?= h($attendance['events'][$id] ?? 'Unknown event') ?> (<?= (int)$count ?>)</option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endif; ?>
                </select>

                <!-- District / location -->
                <?php if ($filter_location !== '' || array_diff_key($locations, ['-' => 0])): ?>
                <select name="location" class="form-control" aria-label="District or location">
                    <option value="">All Districts / Locations</option>
                    <?php foreach ($locations as $place => $count): $place = (string)$place; if ($place === '-') continue; ?>
                        <option value="<?= h($place) ?>" <?= $filter_location === $place ? 'selected' : '' ?>><?= h($place) ?> (<?= (int)$count ?>)</option>
                    <?php endforeach; ?>
                    <?php if (isset($locations['-'])): ?>
                        <option value="-" <?= $filter_location === '-' ? 'selected' : '' ?>>Not given (<?= (int)$locations['-'] ?>)</option>
                    <?php endif; ?>
                </select>
                <?php endif; ?>

                <button type="submit" class="btn btn-primary btn-sm">
                    <i class="fas fa-filter"></i> Filter
                </button>
                <?php if ($filter_status !== '' || $filter_stage !== '' || $filter_location !== '' || $filter_attendance !== '' || $search !== ''): ?>
                    <a href="manage-applications?opportunity_id=<?= $opportunity_id ?>" class="btn btn-secondary btn-sm">
                        <i class="fas fa-times"></i> Clear
                    </a>
                <?php endif; ?>
            </div>

            <p class="form-hint">Attendance counts <?= $attendance['linked'] ? 'events of this opportunity\'s project or program' : 'any event, because no events are linked to this opportunity\'s project or program' ?>. To shortlist or accept people who attended, filter by attendance, select them and change their status below.</p>

            <!-- Utility buttons row -->
            <div class="ma-utility-row">
                <button type="button" data-export-btn onclick="exportApplications()" class="btn btn-success btn-sm">
                    <i class="fas fa-download"></i> Export CSV
                </button>
                <button type="button" data-export-btn onclick="exportApplications('pdf')" class="btn btn-danger btn-sm">
                    <i class="fas fa-file-pdf"></i> Export PDF
                </button>
                <a href="application-csv-import?opportunity_id=<?= $opportunity_id ?>" class="btn btn-secondary btn-sm">
                    <i class="fas fa-file-csv"></i> CSV Import
                </a>
            </div>
        </form>

        <!-- Export column picker (outside the filter form, which submits itself on change) -->
        <details class="ma-export-cols" id="exportColumns">
            <summary>
                <i class="fas fa-columns" aria-hidden="true"></i> Columns to export
                <span class="badge badge-secondary" id="exportColumnCount" aria-live="polite"><?= count($export_columns) ?> of <?= count($export_columns) ?></span>
                <i class="fas fa-chevron-down" aria-hidden="true"></i>
            </summary>
            <div class="ma-export-body">
                <div class="ma-export-groups">
                    <?php foreach (array_unique(array_column($export_columns, 1)) as $group): ?>
                    <fieldset>
                        <legend><?= h($group) ?></legend>
                        <?php foreach ($export_columns as $key => [$heading, $columnGroup]): if ($columnGroup !== $group) continue; ?>
                        <label><input type="checkbox" class="ma-check" value="<?= h($key) ?>" checked> <?= h($heading) ?></label>
                        <?php endforeach; ?>
                    </fieldset>
                    <?php endforeach; ?>
                </div>
                <div class="ma-export-actions">
                    <button type="button" class="btn btn-secondary btn-sm" data-export-all="1">Select all</button>
                    <button type="button" class="btn btn-secondary btn-sm" data-export-all="0">Clear all</button>
                </div>
            </div>
        </details>
    </div>
</div>

<!-- -- Applications table (or empty state) --------------------- -->
<?php if (!empty($applications)): ?>

<form method="POST" action="review-application-process" id="bulkForm">
    <input type="hidden" name="action" value="bulk_status_change">
    <input type="hidden" name="opportunity_id" value="<?= $opportunity_id ?>">

    <div class="card">

        <!-- Bulk actions bar -->
        <div class="ma-bulk-bar">
            <label class="ma-bulk-label">
                <input type="checkbox" id="selectAll" onchange="toggleSelectAll(this)" class="ma-check">
                Select All
            </label>
            <div class="ma-bulk-divider"></div>
            <span id="selectedCount" class="ma-selected-count">0 selected</span>
            <div class="ma-bulk-divider"></div>
            <select name="new_status" class="form-control" required>
                <option value="">Change status to...</option>
                <option value="Under Review">Under Review</option>
                <option value="Shortlisted">Shortlisted</option>
                <option value="Waitlisted">Waitlisted</option>
                <option value="Accepted">Accepted</option>
                <option value="Rejected">Not recommended (Rejected)</option>
            </select>
            <button type="submit" class="btn btn-primary btn-sm" onclick="return confirmBulkAction()">
                <i class="fas fa-check"></i> Apply
            </button>
            <?php if ($ma_can_assign): ?>
                <button type="button" class="btn btn-secondary btn-sm" onclick="openAssignModal()">
                    <i class="fas fa-user-plus" aria-hidden="true"></i> Assign reviewers
                </button>
            <?php endif; ?>
            <?php if ($rem_ready && $rem_opp_open && $rem_open): ?>
                <button type="button" class="btn btn-secondary btn-sm" onclick="openRemindModal('selected')">
                    <i class="fas fa-bell" aria-hidden="true"></i> Remind selected drafts
                </button>
            <?php endif; ?>
            <?php if (($_SESSION['role'] ?? '') === 'Administrator'): ?>
                <button type="submit" name="action" value="bulk_delete_applications" formnovalidate class="btn btn-danger btn-sm" onclick="return confirmBulkDelete()">
                    <i class="fas fa-trash" aria-hidden="true"></i> Delete selected
                </button>
            <?php endif; ?>
        </div>

        <!-- Table -->
        <div class="table-responsive">
            <table class="table ma-table">
                <thead>
                    <tr>
                        <th class="ma-col-check">
                            <input type="checkbox" id="selectAllHeader" onchange="toggleSelectAll(this)" class="ma-check">
                        </th>

                        <?php
                        $cols = [
                            'startup_name'   => 'Startup',
                            'location'       => 'District / Location',
                            'dob'            => 'Date of Birth',
                            'attended'       => 'Attendance',
                            'business_stage' => 'Stage',
                            'avg_score'      => 'Score',
                            'review_count'   => 'Reviews',
                            'status'         => 'Status',
                            'submitted_at'   => 'Submitted',
                        ];
                        foreach ($cols as $col => $label):
                            $isActive = ($sort === $col);
                            $nextOrder = ($isActive && $order === 'ASC') ? 'DESC' : 'ASC';
                            $icon = $isActive ? ($order === 'ASC' ? 'fa-sort-up' : 'fa-sort-down') : 'fa-sort';
                        ?>
                        <th class="sortable <?= $isActive ? 'sort-active' : '' ?>"
                            onclick="sortBy('<?= $col ?>')">
                            <?= $label ?>
                            <i class="fas <?= $icon ?> sort-icon"></i>
                        </th>
                        <?php endforeach; ?>

                        <th class="ma-col-actions">Actions</th>
                    </tr>
                </thead>

                <tbody>
                    <?php foreach ($applications as $app):
                        $st    = (string)($app['status'] ?? 'Draft');
                        $score = (float)($app['avg_score'] ?? 0);
                        $scoreClass = $score >= 7 ? 'high' : ($score >= 5 ? 'medium' : 'low');

                        $appBadge = match(true) {
                            $st === 'Accepted'    => 'badge-success',
                            $st === 'Rejected'    => 'badge-danger',
                            $st === 'Shortlisted' => 'badge-warning',
                            $st === 'Under Review'=> 'badge-info',
                            $st === 'Waitlisted'  => 'badge-purple',
                            default               => 'badge-secondary',
                        };
                    ?>
                    <tr>
                        <td>
                            <input type="checkbox"
                                   name="selected_applications[]"
                                   value="<?= (int)$app['application_id'] ?>"
                                   class="app-checkbox ma-check"
                                   onchange="updateSelectedCount()">
                        </td>

                        <td>
                            <div class="ma-startup-name"><?= h($app['startup_name']) ?></div>
                            <div class="ma-startup-sub">
                                <span><i class="fas fa-user"></i> <?= h($app['contact_person']) ?></span>
                                <span><i class="fas fa-envelope"></i> <?= h($app['email']) ?></span>
                            </div>
                        </td>

                        <td class="ma-cell-sm">
                            <?= h($app['profile']['location'] !== '' ? $app['profile']['location'] : '-') ?>
                        </td>

                        <td class="ma-cell-sm ma-nowrap">
                            <?= h(($app['profile']['dob'] ?? '') !== '' ? apx_dob_label($app['profile']['dob']) : '-') ?>
                        </td>

                        <td class="ma-cell-sm">
                            <?php $att = $app['attendance']; if ($app['attendance_key'] === 'yes'): $n = count($att['attended_events']); ?>
                                <span class="badge badge-success" title="<?= h($app['attended']) ?>"><?= $n ?> event<?= $n === 1 ? '' : 's' ?></span>
                                <?php if ($att['days_attended'] > $n): ?><div class="ma-startup-sub"><?= (int)$att['days_attended'] ?> days</div><?php endif; ?>
                                <?php if ($att['check']): ?><div class="ma-att-check" title="Matched by <?= h(strtolower($att['match'])) ?><?= $att['event_name'] !== '' ? '; signed in as ' . h($att['event_name']) : '' ?>">Check it is the same person</div><?php endif; ?>
                            <?php elseif ($app['attendance_key'] === 'registered'): ?>
                                Registered only
                            <?php else: ?>
                                -
                            <?php endif; ?>
                        </td>

                        <td class="ma-cell-sm">
                            <?= h($app['business_stage'] ?? '-') ?>
                        </td>

                        <td>
                            <?php if ((int)$app['review_count'] > 0): ?>
                                <div class="ma-score <?= $scoreClass ?>">
                                    <?= number_format($score, 1) ?>
                                </div>
                            <?php else: ?>
                                <div class="ma-score none"><i class="fas fa-minus"></i></div>
                            <?php endif; ?>
                        </td>

                        <td>
                            <span class="badge badge-secondary"><?= (int)$app['review_count'] ?></span>
                        </td>

                        <td>
                            <span class="badge <?= $appBadge ?>"><?= h($st) ?></span>
                            <?php if ($st === 'Draft' && isset($rem_last[(int)$app['application_id']])):
                                $rl = $rem_last[(int)$app['application_id']]; ?>
                                <span class="ma-reminded" title="<?= (int)$rl['count'] ?> reminder(s) sent">
                                    <i class="fas fa-bell" aria-hidden="true"></i> Reminded <?= h(date('d M', strtotime($rl['sent_at']))) ?>
                                </span>
                            <?php endif; ?>
                        </td>

                        <td class="cell-muted ma-cell-sm text-nowrap">
                            <?= !empty($app['submitted_at'])
                                ? h(date('d M Y', strtotime($app['submitted_at'])))
                                : '-' ?>
                        </td>

                        <td>
                            <div class="ma-actions">
                                <a href="view-application?id=<?= (int)$app['application_id'] ?>"
                                   class="btn btn-secondary btn-sm" title="View">
                                    <i class="fas fa-eye"></i>
                                </a>

                                <?php if ($st !== 'Draft' && apf_can_edit_applications()): ?>
                                    <a href="edit-application?id=<?= (int)$app['application_id'] ?>"
                                       class="btn btn-secondary btn-sm" title="Edit applicant details" aria-label="Edit applicant details">
                                        <i class="fas fa-pen" aria-hidden="true"></i>
                                    </a>
                                <?php endif; ?>

                                <?php if ($st === 'Draft' && isset($rem_open_ids[(int)$app['application_id']])): ?>
                                    <button type="button"
                                            onclick="openRemindModal('one', <?= (int)$app['application_id'] ?>)"
                                            class="btn btn-secondary btn-sm" title="Email a reminder to finish this draft">
                                        <i class="fas fa-bell" aria-hidden="true"></i>
                                    </button>
                                <?php endif; ?>
                                <?php $aid = (int)$app['application_id']; ?>
                                <?php if (app_status_can('shortlist', $st)): ?>
                                    <button type="button" onclick="quickStatus(<?= $aid ?>, 'Shortlisted')"
                                            class="btn btn-warning btn-sm" title="Shortlist" aria-label="Shortlist">
                                        <i class="fas fa-star" aria-hidden="true"></i>
                                    </button>
                                <?php endif; ?>
                                <?php if (app_status_can('waitlist', $st)): ?>
                                    <button type="button" onclick="quickStatus(<?= $aid ?>, 'Waitlisted')"
                                            class="btn btn-secondary btn-sm" title="Waitlist" aria-label="Waitlist">
                                        <i class="fas fa-hourglass-half" aria-hidden="true"></i>
                                    </button>
                                <?php endif; ?>
                                <?php if (app_status_can('accept', $st)): ?>
                                    <button type="button" onclick="quickStatus(<?= $aid ?>, 'Accepted')"
                                            class="btn btn-success btn-sm" title="Accept" aria-label="Accept">
                                        <i class="fas fa-check" aria-hidden="true"></i>
                                    </button>
                                <?php endif; ?>
                                <?php if (app_status_can('reject', $st)): ?>
                                    <a href="view-application?id=<?= $aid ?>#reject"
                                       class="btn btn-danger btn-sm" title="Not recommended (internal; opens the application to record a reason; the applicant is not notified)" aria-label="Not recommended">
                                        <i class="fas fa-times" aria-hidden="true"></i>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div><!-- /.table-responsive -->

    </div><!-- /.card -->
</form>

<?php else: ?>

<div class="card">
    <div class="card-body">
        <div class="empty-state">
            <i class="fas fa-inbox" aria-hidden="true"></i>
            <p>
                <?php if ($filter_status !== '' || $filter_stage !== '' || $filter_location !== '' || $filter_attendance !== '' || $search !== ''): ?>
                    No applications match your current filters. Try adjusting or clearing them.
                <?php else: ?>
                    This opportunity hasn't received any applications yet.
                <?php endif; ?>
            </p>
            <?php if ($filter_status !== '' || $filter_stage !== '' || $filter_location !== '' || $filter_attendance !== '' || $search !== ''): ?>
                <a href="manage-applications?opportunity_id=<?= $opportunity_id ?>" class="btn btn-secondary btn-sm">
                    <i class="fas fa-times"></i> Clear Filters
                </a>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php endif; ?>

</div><!-- /#ma-tab-applications -->

<div id="ma-tab-summary" class="tab-panel ma-tab-panel<?= $ma_tab === 'summary' ? ' active' : '' ?>" role="tabpanel" aria-labelledby="ma-tabbtn-summary">
<div class="card"><div class="card-body">
    <form method="GET" action="manage-applications" class="ma-sum-bar" data-no-autofilter>
        <?php foreach ($aps_keep as $k => $v): ?><input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>"><?php endforeach; ?>
        <input type="hidden" name="tab" value="summary">
        <label class="form-label" for="maSumDay">Show</label>
        <select id="maSumDay" name="aday" class="form-control" onchange="this.form.submit()">
            <option value="">All days (<?= count($aps_days) ?>)</option>
            <?php foreach (array_reverse($aps_days) as $d): ?><option value="<?= h($d) ?>"<?= $aps_day === $d ? ' selected' : '' ?>><?= h(date('D j M Y', strtotime($d))) ?></option><?php endforeach; ?>
        </select>
        <noscript><button type="submit" class="btn btn-secondary">Show</button></noscript>
        <span class="ma-sum-actions">
            <a href="<?= h($aps_url(['export' => 'summary', 'format' => 'pdf', 'preview' => '1'])) ?>" class="btn btn-soft" target="_blank" rel="noopener"><i class="fas fa-eye" aria-hidden="true"></i> Preview</a>
            <a href="<?= h($aps_url(['export' => 'summary', 'format' => 'pdf'])) ?>" class="btn btn-primary"><i class="fas fa-file-pdf" aria-hidden="true"></i> Summary PDF</a>
            <a href="<?= h($aps_url(['export' => 'summary', 'format' => 'csv'])) ?>" class="btn btn-secondary"><i class="fas fa-file-csv" aria-hidden="true"></i> CSV</a>
        </span>
    </form>
    <?php if ($aps_filters): ?>
        <p class="form-hint">Follows the filters set on the Applications tab: <?= h(implode(', ', $aps_filters)) ?>. <a href="manage-applications?opportunity_id=<?= (int)$opportunity_id ?>&amp;tab=summary">Clear filters</a></p>
    <?php endif; ?>

    <div class="evs-stats">
        <div><span class="evs-v"><?= $aps_totals['received'] ?></span><span class="evs-l">Applications received</span></div>
        <div><span class="evs-v"><?= $aps_totals['female'] ?> / <?= $aps_totals['male'] ?></span><span class="evs-l">Female / male (<?= $aps_totals['female_pct'] ?>% female)</span></div>
        <div><span class="evs-v"><?= $aps_totals['pwd'] ?> · <?= $aps_totals['refugee'] ?></span><span class="evs-l">PWD · refugees</span></div>
        <div>
            <span class="evs-v"><?= $aps_totals['attended_pct'] ?>%</span><span class="evs-l">Attended an event (<?= $aps_totals['attended'] ?>)</span>
            <div class="meter" role="img" aria-label="<?= $aps_totals['attended_pct'] ?>% attended an event"><div class="meter-fill tone-<?= $aps_totals['attended_pct'] >= 70 ? 'green' : ($aps_totals['attended_pct'] >= 40 ? 'amber' : 'red') ?>" style="width:<?= min(100, $aps_totals['attended_pct']) ?>%"></div></div>
        </div>
        <div><span class="evs-v"><?= $aps_totals['shortlisted'] ?> · <?= $aps_totals['accepted'] ?></span><span class="evs-l">Shortlisted · accepted (<?= $aps_totals['accepted_pct'] ?>%)</span></div>
        <div><span class="evs-v"><?= $aps_drafts ?></span><span class="evs-l">Drafts not sent</span></div>
    </div>

    <h3 class="evs-h">Summary per day</h3>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead><tr><th scope="col">Day</th><th scope="col">Received</th><th scope="col">Female</th><th scope="col">Male</th><th scope="col">PWD</th><th scope="col">Refugees</th><th scope="col">Attended an event</th><th scope="col">Shortlisted</th><th scope="col">Accepted</th><th scope="col">Rejected</th></tr></thead>
            <tbody>
                <?php foreach ($aps_day_rows as $d => $r): ?>
                    <tr>
                        <td data-label="Day"><a href="<?= h('manage-applications?' . http_build_query($aps_keep + ['tab' => 'summary', 'aday' => $d])) ?>"><?= h(date('D j M Y', strtotime($d))) ?></a></td>
                        <td data-label="Received"><?= $r['received'] ?></td>
                        <td data-label="Female"><?= $r['female'] ?></td>
                        <td data-label="Male"><?= $r['male'] ?></td>
                        <td data-label="PWD"><?= $r['pwd'] ?></td>
                        <td data-label="Refugees"><?= $r['refugee'] ?></td>
                        <td data-label="Attended an event"><?= $r['attended'] ?> <span class="cell-muted">(<?= $r['attended_pct'] ?>%)</span></td>
                        <td data-label="Shortlisted"><?= $r['shortlisted'] ?></td>
                        <td data-label="Accepted"><?= $r['accepted'] ?></td>
                        <td data-label="Rejected"><?= $r['rejected'] ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (count($aps_day_rows) > 1): $t = $aps_totals; ?>
                    <tr class="evs-total">
                        <td data-label="Day">Total</td><td data-label="Received"><?= $t['received'] ?></td><td data-label="Female"><?= $t['female'] ?></td><td data-label="Male"><?= $t['male'] ?></td>
                        <td data-label="PWD"><?= $t['pwd'] ?></td><td data-label="Refugees"><?= $t['refugee'] ?></td><td data-label="Attended an event"><?= $t['attended'] ?> (<?= $t['attended_pct'] ?>%)</td>
                        <td data-label="Shortlisted"><?= $t['shortlisted'] ?></td><td data-label="Accepted"><?= $t['accepted'] ?></td><td data-label="Rejected"><?= $t['rejected'] ?></td>
                    </tr>
                <?php endif; ?>
                <?php if (!$aps_day_rows): ?><tr><td colspan="10" class="cell-muted">No applications received yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <p class="form-hint">Days are when applications were sent; drafts are not counted. Gender, disability and refugee status come from the applicants' answers; "Not stated" means the form did not ask or they left it blank.</p>

    <h3 class="evs-h">Charts &middot; <?= h($aps_scope) ?></h3>
    <?php if ($aps_sent): ?>
        <?= evs_charts_html($aps_charts) ?>
        <p class="form-hint">Hover a slice for its figure. The same charts are in the Summary PDF and the applications PDF.</p>
    <?php else: ?>
        <p class="cell-muted">No applications received<?= $aps_day !== '' ? ' on this day' : '' ?>.</p>
    <?php endif; ?>
</div></div>
</div><!-- /#ma-tab-summary -->

<div id="ma-tab-communication" class="tab-panel ma-tab-panel<?= $ma_tab === 'communication' ? ' active' : '' ?>" role="tabpanel" aria-labelledby="ma-tabbtn-communication">
<!-- -- Decision communication lock ------------------------- -->
<div class="card ma-status-emails">
    <div class="card-body">
        <div class="ma-se-head">
            <i class="fas <?= $acg_lock ? 'fa-lock' : 'fa-lock-open' ?>" aria-hidden="true"></i>
            <div>
                <h3>
                    Decision communication <?= $acg_lock ? 'locked' : 'can be released' ?>
                    <?php if ($se_pending): ?>
                        &middot; <?= count($se_pending) ?> outcome<?= count($se_pending) === 1 ? '' : 's' ?> not yet communicated
                    <?php endif; ?>
                </h3>
                <p>Status changes here are internal recommendations. Applicants are not notified and keep seeing "Under Review"
                   until an approved communication is released.</p>
                <?php if ($acg_lock): ?>
                    <ul class="ma-se-reasons">
                        <?php foreach ($acg_lock as $reason): ?><li><?= h($reason) ?></li><?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($se_counts): ?>
                    <p>
                    <?php foreach ($se_counts as $se_status => $se_n): ?>
                        <span class="badge badge-secondary"><?= h($se_status) ?>: <?= (int)$se_n ?></span>
                    <?php endforeach; ?>
                    </p>
                <?php endif; ?>
            </div>
        </div>
        <a class="btn btn-primary btn-sm" href="application-communications?opportunity_id=<?= $opportunity_id ?>">
            <i class="fas fa-envelope-open-text" aria-hidden="true"></i> Application Communications
        </a>
    </div>
</div>
</div><!-- /#ma-tab-communication -->

<?php if ($rem_ready): ?>
<div id="ma-tab-reminders" class="tab-panel ma-tab-panel<?= $ma_tab === 'reminders' ? ' active' : '' ?>" role="tabpanel" aria-labelledby="ma-tabbtn-reminders">
<!-- -- Draft reminders ---------------------------------------- -->
<div class="card" id="draft-reminders">
    <div class="card-header">
        <h3><i class="fas fa-bell" aria-hidden="true"></i> Draft reminders</h3>
    </div>
    <div class="card-body ma-rem-body">
        <p class="ma-rem-summary">
            <?php if ($rem_opp_open): ?>
                <strong><?= count($rem_open) ?></strong> unsubmitted draft<?= count($rem_open) === 1 ? '' : 's' ?>.
                The deadline is <?= h(date('d M Y', strtotime($rem_deadline))) ?>
                (<?= $rem_days_left === 0 ? 'today' : ($rem_days_left === 1 ? 'tomorrow' : 'in ' . (int)$rem_days_left . ' days') ?>).
                <?php if ($rem_no_email > 0): ?><?= (int)$rem_no_email ?> draft<?= $rem_no_email === 1 ? ' has' : 's have' ?> no valid email address and can't be reminded.<?php endif; ?>
            <?php else: ?>
                Reminders are only sent while the opportunity is Published and its deadline has not passed.
            <?php endif; ?>
            Automatic reminders are <strong><?= $rem_settings['enabled'] ? 'on' : 'off' ?></strong><?php if ($rem_settings['enabled']): ?>: <?= h($rem_days_text) ?> before the deadline<?php endif; ?> (all opportunities).
        </p>

        <div class="ma-rem-forms">
            <div class="ma-rem-box">
                <h4>Remind now</h4>
                <p class="form-hint">Email every unsubmitted draft for this opportunity, with an optional personal note. You'll see the full list before anything is sent.</p>
                <button type="button" class="btn btn-primary btn-sm" onclick="openRemindModal('all')" <?= ($rem_opp_open && $rem_open) ? '' : 'disabled' ?>>
                    <i class="fas fa-paper-plane" aria-hidden="true"></i> Remind all drafts (<?= count($rem_open) ?>)
                </button>
                <p class="form-hint">To remind only some, tick them in the table and use <em>Remind selected drafts</em>, or use the <i class="fas fa-bell" aria-hidden="true"></i> button on a row.</p>
            </div>

            <?php if ($rem_is_admin): ?>
            <form method="POST" action="review-application-process" class="ma-rem-box">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_draft_reminder_settings">
                <input type="hidden" name="opportunity_id" value="<?= $opportunity_id ?>">
                <h4>Automatic reminders</h4>
                <div class="form-group">
                    <label class="hr-check"><input type="checkbox" name="enabled" value="1" <?= $rem_settings['enabled'] ? 'checked' : '' ?>> Email draft applicants automatically</label>
                </div>
                <div class="form-group">
                    <label for="rem_days">Days before the deadline</label>
                    <input id="rem_days" type="text" name="days_before" class="form-control" required
                           pattern="\s*\d{1,2}(\s*,\s*\d{1,2})*\s*"
                           value="<?= h(implode(',', $rem_settings['days_before'])) ?>">
                    <p class="form-hint">Comma-separated, e.g. 7,3,1. Use 0 for the deadline day. Applies to every published opportunity and needs the daily <code>cron/application-draft-reminders.php</code> job.</p>
                </div>
                <button type="submit" class="btn btn-secondary btn-sm"><i class="fas fa-save" aria-hidden="true"></i> Save</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
</div>

</div><!-- /#ma-tab-reminders -->

<?php if ($rem_stats !== null): ?>
<div id="ma-tab-stats" class="tab-panel ma-tab-panel<?= $ma_tab === 'stats' ? ' active' : '' ?>" role="tabpanel" aria-labelledby="ma-tabbtn-stats">
<?php if ($rem_stats !== null):
    $rt = $rem_stats['totals'];
    $rate = $rt['attempts'] > 0 ? round($rt['sent'] / $rt['attempts'] * 100) : 0;
?>
<div class="card" id="reminder-stats">
    <div class="card-header">
        <h3><i class="fas fa-chart-bar" aria-hidden="true"></i> Reminder statistics</h3>
        <?php if ($rem_is_admin): ?>
            <span class="ma-rs-scope">
                <?php if ($rem_scope_all): ?>
                    All opportunities &middot; <a href="manage-applications?opportunity_id=<?= $opportunity_id ?>&amp;tab=stats">This opportunity only</a>
                <?php else: ?>
                    This opportunity &middot; <a href="manage-applications?opportunity_id=<?= $opportunity_id ?>&amp;rem_scope=all&amp;tab=stats">All opportunities</a>
                <?php endif; ?>
            </span>
        <?php endif; ?>
    </div>
    <div class="card-body ma-rem-body">
        <div class="stats-grid reports-stats">
            <?php foreach ([
                ['bg-primary', 'fa-envelope',        'Attempts',           (string)(int)$rt['attempts']],
                ['bg-green',   'fa-check-circle',    'Sent',               (string)(int)$rt['sent']],
                ['bg-red',     'fa-circle-xmark',    'Failed',             (string)(int)$rt['failed']],
                ['bg-teal',    'fa-percent',         'Success Rate',       $rate . '%'],
                ['bg-purple',  'fa-user-check',      'Applicants Reached', (string)(int)$rt['applicants']],
                ['bg-blue',    'fa-clock',            'Automatic',          (string)(int)$rt['auto']],
                ['bg-amber',   'fa-hand-pointer',    'Manual',             (string)(int)$rt['manual']],
            ] as [$bg, $ico, $lbl, $val]): ?>
            <div class="stat-card">
                <div class="stat-icon <?= $bg ?>"><i class="fas <?= $ico ?>" aria-hidden="true"></i></div>
                <div class="stat-info">
                    <span class="stat-label"><?= h($lbl) ?></span>
                    <span class="stat-value"><?= h($val) ?></span>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <p class="ma-rs-meta">
            <?php if ($rt['attempts'] > 0): ?>
                First reminder <?= h($rem_dt($rt['first_at'])) ?> &middot; last reminder <?= h($rem_dt($rt['last_at'])) ?>.
            <?php else: ?>
                No reminders have been sent yet.
            <?php endif; ?>
        </p>

        <?php if ($rem_stats['senders']): ?>
        <details class="ma-rs-section" open>
            <summary>Who sent them (<?= count($rem_stats['senders']) ?>)</summary>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Sent by</th><th>Attempts</th><th>Sent</th><th>Failed</th><th>Last sent</th></tr></thead>
                    <tbody>
                    <?php foreach ($rem_stats['senders'] as $sr): ?>
                        <tr>
                            <td><strong><?= h($sr['name']) ?></strong><?php if (!empty($sr['role'])): ?><div class="form-hint"><?= h($sr['role']) ?></div><?php endif; ?></td>
                            <td><?= (int)$sr['attempts'] ?></td>
                            <td><span class="badge badge-success"><?= (int)$sr['sent'] ?></span></td>
                            <td><?php if ((int)$sr['failed'] > 0): ?><span class="badge badge-danger"><?= (int)$sr['failed'] ?></span><?php else: ?>0<?php endif; ?></td>
                            <td><?= h($rem_dt($sr['last_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>

        <?php if ($rem_stats['applicants']): ?>
        <details class="ma-rs-section">
            <summary>Per applicant (<?= count($rem_stats['applicants']) ?>)</summary>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Applicant</th><th>Status</th><th>Times reminded</th><th>Sent</th><th>Failed</th><th>Auto / manual</th><th>Last attempt</th></tr></thead>
                    <tbody>
                    <?php foreach ($rem_stats['applicants'] as $ar): ?>
                        <tr>
                            <td>
                                <strong><?= h($ar['startup_name'] ?: ('#' . (int)$ar['application_id'])) ?></strong>
                                <div class="form-hint"><?= h($ar['contact']) ?><?= !empty($ar['email']) ? ' &middot; ' . h($ar['email']) : '' ?></div>
                                <?php if (!empty($ar['last_error'])): ?><div class="ma-rs-err"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i> <?= h($ar['last_error']) ?></div><?php endif; ?>
                            </td>
                            <td><?= h($ar['status'] ?? '-') ?></td>
                            <td><?= (int)$ar['attempts'] ?></td>
                            <td><span class="badge badge-success"><?= (int)$ar['sent'] ?></span></td>
                            <td><?php if ((int)$ar['failed'] > 0): ?><span class="badge badge-danger"><?= (int)$ar['failed'] ?></span><?php else: ?>0<?php endif; ?></td>
                            <td><?= (int)$ar['auto'] ?> / <?= (int)$ar['manual'] ?></td>
                            <td><?= h($rem_dt($ar['last_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>

        <?php if ($rem_stats['recent']): ?>
        <details class="ma-rs-section">
            <summary>Recent activity (last <?= count($rem_stats['recent']) ?>)</summary>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>When</th><th>Applicant</th><th>Email</th><th>Type</th><th>Sent by</th><th>Result</th></tr></thead>
                    <tbody>
                    <?php foreach ($rem_stats['recent'] as $lr): ?>
                        <tr>
                            <td><?= h($rem_dt($lr['sent_at'])) ?></td>
                            <td><?= h($lr['startup_name'] ?: ('#' . (int)$lr['application_id'])) ?></td>
                            <td><?= h($lr['email'] ?: '-') ?></td>
                            <td><?= $lr['kind'] === 'auto' ? 'Automatic' : 'Manual' ?></td>
                            <td><?= h($lr['sent_by_name']) ?></td>
                            <td>
                                <?php if ((int)$lr['emailed'] === 1): ?>
                                    <span class="badge badge-success">Sent</span>
                                <?php else: ?>
                                    <span class="badge badge-danger">Failed</span>
                                    <?php if (!empty($lr['error'])): ?><div class="ma-rs-err"><?= h($lr['error']) ?></div><?php endif; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

</div><!-- /#ma-tab-stats -->

<?php endif; ?>

<!-- Reminder modal lives outside the panels so it opens from any tab. -->
<div id="remindDraftsModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="remindDraftsTitle" aria-hidden="true">
    <div class="modal-content">
        <div class="modal-header">
            <h3 id="remindDraftsTitle"><i class="fas fa-bell" aria-hidden="true"></i> Send draft reminder</h3>
            <button type="button" class="modal-close" onclick="closeModal('remindDraftsModal')" aria-label="Close">&times;</button>
        </div>

        <form method="POST" action="review-application-process" id="remindDraftsForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="remind_drafts">
            <input type="hidden" name="opportunity_id" value="<?= $opportunity_id ?>">
            <input type="hidden" name="remind_scope" id="remindScope" value="">
            <div id="remindIds"></div>

            <div class="modal-body">
                <p class="ma-rem-intro" id="remindIntro"></p>

                <div class="ma-rem-list">
                    <table class="table">
                        <thead><tr><th>Applicant</th><th>Email</th><th>Last reminded</th><th></th></tr></thead>
                        <tbody id="remindRows"></tbody>
                    </table>
                </div>

                <div class="form-group">
                    <label for="rem_note">Personal note (optional)</label>
                    <textarea id="rem_note" name="reminder_note" class="form-control" rows="3" maxlength="1000"
                              placeholder="e.g. Remember to upload your pitch deck before submitting."></textarea>
                    <p class="form-hint">Added to the standard reminder, which states the deadline<?= $rem_deadline !== '' ? ' (' . h(date('d M Y', strtotime($rem_deadline))) . ')' : '' ?>, the draft reference and a link to My Applications.</p>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" onclick="closeModal('remindDraftsModal')" class="btn btn-secondary"><i class="fas fa-times" aria-hidden="true"></i> Cancel</button>
                <button type="submit" class="btn btn-primary" id="remindSubmit"><i class="fas fa-paper-plane" aria-hidden="true"></i> <span>Send reminder</span></button>
            </div>
        </form>
    </div>
</div>
<script type="application/json" id="remindDraftsData"><?= json_encode($rem_modal_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<?php endif; ?>

<?php if ($ma_can_assign): ?>
<div id="assignRevModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="assignRevTitle" aria-hidden="true">
    <div class="modal-content">
        <div class="modal-header">
            <h3 id="assignRevTitle"><i class="fas fa-user-plus" aria-hidden="true"></i> Assign reviewers</h3>
            <button type="button" class="modal-close" onclick="closeModal('assignRevModal')" aria-label="Close">&times;</button>
        </div>
        <form method="POST" action="includes/process_manage_reviewers.php" id="assignRevForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="assign_reviewers">
            <input type="hidden" name="cohort_id" value="any">
            <input type="hidden" name="return_opportunity" value="<?= (int)$opportunity_id ?>">
            <div id="assignRevIds"></div>
            <div class="modal-body">
                <p class="ma-rem-intro" id="assignRevIntro"></p>
                <?php if (!$ma_pool): ?>
                    <p class="text-muted">Nobody is on the Reviewers list yet. <a href="manage-reviewers?tab=reviewers">Add reviewers</a> first.</p>
                <?php elseif (!$ma_review_types): ?>
                    <p class="text-muted">There is no active review type. <a href="manage-reviewers?tab=review_types">Create one</a> first.</p>
                <?php else: ?>
                    <div class="form-group">
                        <label class="form-label" for="ma_rt">Review type</label>
                        <select id="ma_rt" class="form-control" name="review_type_id" required>
                            <?php foreach ($ma_review_types as $rt): ?>
                                <option value="<?= (int)$rt['review_type_id'] ?>"><?= h($rt['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <span class="form-label">Reviewers <span class="badge badge-secondary" id="assignRevCount">0</span></span>
                        <input type="search" class="form-control" id="assignRevSearch" placeholder="Search names or emails" aria-label="Search reviewers" style="margin-bottom:8px">
                        <div class="ma-rem-list ma-rev-list">
                            <?php foreach ($ma_pool as $rv): ?>
                                <label class="ma-rev-item" data-text="<?= h(mb_strtolower($rv['full_name'] . ' ' . ($rv['email'] ?? '') . ' ' . ($rv['role'] ?? ''), 'UTF-8')) ?>">
                                    <input type="checkbox" class="ma-check" name="reviewer_ids[]" value="<?= (int)$rv['user_id'] ?>">
                                    <span><?= h($rv['full_name']) ?> <small class="text-muted"><?= h($rv['role'] ?? '') ?></small></span>
                                </label>
                            <?php endforeach; ?>
                            <p class="text-muted" id="assignRevNone" hidden style="padding:6px 10px">No matches.</p>
                        </div>
                        <p class="form-hint">Only Submitted, Under Review and Shortlisted applications take reviewers. Reviewers already assigned
                            with this review type are skipped. Each reviewer gets an email, a bell and a push alert.</p>
                    </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer">
                <button type="button" onclick="closeModal('assignRevModal')" class="btn btn-secondary"><i class="fas fa-times" aria-hidden="true"></i> Cancel</button>
                <?php if ($ma_pool && $ma_review_types): ?>
                    <button type="submit" class="btn btn-primary" id="assignRevSubmit"><i class="fas fa-user-plus" aria-hidden="true"></i> Assign</button>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

</div><!-- /.page-stack -->

<?php include 'includes/footer.php'; ?>

<script>
/* -- Assign reviewers to the ticked applications ----------------- */
function openAssignModal() {
    const ids = Array.from(document.querySelectorAll('#bulkForm .app-checkbox:checked')).map(c => c.value);
    if (!ids.length) { alert('Tick the applications to assign reviewers to first.'); return; }
    document.getElementById('assignRevIds').innerHTML =
        ids.map(id => '<input type="hidden" name="application_ids[]" value="' + parseInt(id, 10) + '">').join('');
    document.getElementById('assignRevIntro').textContent =
        ids.length + ' application' + (ids.length === 1 ? '' : 's') + ' selected. Tick the reviewers to assign.';
    openModal('assignRevModal');
}
(function () {
    const form = document.getElementById('assignRevForm');
    if (!form) return;
    const items = Array.from(form.querySelectorAll('.ma-rev-item'));
    const count = document.getElementById('assignRevCount');
    const none  = document.getElementById('assignRevNone');
    const recount = () => { if (count) count.textContent = form.querySelectorAll('input[name="reviewer_ids[]"]:checked').length; };
    form.addEventListener('change', recount);
    const search = document.getElementById('assignRevSearch');
    if (search) search.addEventListener('input', () => {
        const q = search.value.trim().toLowerCase(); let shown = 0;
        items.forEach(it => { const ok = !q || it.dataset.text.includes(q); it.hidden = !ok; if (ok) shown++; });
        none.hidden = shown > 0;
    });
    form.addEventListener('submit', e => {
        if (!form.querySelector('input[name="reviewer_ids[]"]:checked')) { e.preventDefault(); alert('Tick at least one reviewer.'); }
    });
})();

/* -- Tabs: Applications / Draft reminders / Reminder statistics -- */
(function () {
    const buttons = Array.from(document.querySelectorAll('[data-ma-tab]'));
    if (!buttons.length) return;

    function show(key, updateUrl) {
        const btn = buttons.find(b => b.dataset.maTab === key);
        if (!btn) return;
        buttons.forEach(b => {
            const on = b === btn;
            b.classList.toggle('active', on);
            b.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        document.querySelectorAll('.ma-tab-panel').forEach(p => p.classList.toggle('active', p.id === 'ma-tab-' + key));
        if (updateUrl) {
            const url = new URL(window.location.href);
            url.searchParams.set('tab', key);
            url.hash = '';
            history.replaceState(null, '', url);
        }
    }

    buttons.forEach(b => b.addEventListener('click', () => show(b.dataset.maTab, true)));

    // Arrow keys move between tabs.
    document.querySelector('.ma-tabs .tab-nav')?.addEventListener('keydown', e => {
        if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
        const i = buttons.findIndex(b => b.classList.contains('active'));
        const next = buttons[(i + (e.key === 'ArrowRight' ? 1 : buttons.length - 1)) % buttons.length];
        show(next.dataset.maTab, true);
        next.focus();
    });

    // Old links such as #draft-reminders / #reminder-stats open the right tab.
    const hashTabs = { '#draft-reminders': 'reminders', '#reminder-stats': 'stats' };
    if (hashTabs[window.location.hash]) show(hashTabs[window.location.hash], false);

    window.maShowTab = show;
})();

function toggleSelectAll(checkbox) {
    document.querySelectorAll('.app-checkbox').forEach(cb => cb.checked = checkbox.checked);
    const a = document.getElementById('selectAll');
    const b = document.getElementById('selectAllHeader');
    if (a) a.checked = checkbox.checked;
    if (b) b.checked = checkbox.checked;
    updateSelectedCount();
}

function updateSelectedCount() {
    const checked = document.querySelectorAll('.app-checkbox:checked').length;
    const total   = document.querySelectorAll('.app-checkbox').length;
    const el = document.getElementById('selectedCount');
    if (el) el.textContent = checked + ' selected';
    const allChecked = (checked === total && total > 0);
    const a = document.getElementById('selectAll');
    const b = document.getElementById('selectAllHeader');
    if (a) a.checked = allChecked;
    if (b) b.checked = allChecked;
}

function confirmBulkAction() {
    const checked = document.querySelectorAll('.app-checkbox:checked').length;
    const status  = document.querySelector('select[name="new_status"]').value;
    if (checked === 0) { alert('Please select at least one application.'); return false; }
    if (!status)       { alert('Please choose a target status.');           return false; }
    const emails  = ['Shortlisted', 'Waitlisted', 'Accepted', 'Rejected'].includes(status);
    const note    = emails ? '\n\nInternal recommendation only: applicants are not notified and keep seeing "Under Review" until an approved communication is released from Application Communications.' : '';
    return confirm(`Change status of ${checked} application(s) to "${status}"?${note}`);
}

function confirmBulkDelete() {
    const checked = document.querySelectorAll('.app-checkbox:checked').length;
    if (checked === 0) { alert('Please select at least one application.'); return false; }
    return confirm(`Permanently delete selected Draft or Submitted application(s) for this opportunity? Other statuses will be kept.`);
}

const remindDrafts = (() => {
    try { return JSON.parse(document.getElementById('remindDraftsData')?.textContent || '[]'); }
    catch (e) { return []; }
})();

function remindEsc(v) {
    const d = document.createElement('div');
    d.textContent = v == null ? '' : String(v);
    return d.innerHTML;
}

/* mode: 'all' | 'selected' | 'one' (with id). */
function openRemindModal(mode, id) {
    let list = remindDrafts;
    if (mode === 'one') {
        list = remindDrafts.filter(d => d.id === id);
    } else if (mode === 'selected') {
        const picked = new Set([...document.querySelectorAll('.app-checkbox:checked')].map(cb => parseInt(cb.value, 10)));
        if (picked.size === 0) { alert('Please select at least one draft application.'); return; }
        list = remindDrafts.filter(d => picked.has(d.id));
        if (list.length === 0) { alert('None of the selected applications is an unsubmitted draft.'); return; }
    }
    if (list.length === 0) return;

    const sendable = list.filter(d => d.hasEmail && !d.recent);
    const skipped = list.length - sendable.length;

    document.getElementById('remindScope').value = mode === 'all' ? '' : 'selected';
    document.getElementById('remindIds').innerHTML = mode === 'all' ? '' :
        list.map(d => `<input type="hidden" name="selected_applications[]" value="${d.id}">`).join('');

    const who = mode === 'one' ? 'this applicant' : (mode === 'all' ? 'all draft applicants' : 'the selected draft applicants');
    document.getElementById('remindIntro').innerHTML =
        `Email ${who} a reminder to finish and submit their application. ` +
        `<strong>${sendable.length}</strong> will be emailed` +
        (skipped ? `, <strong>${skipped}</strong> skipped.` : '.');

    document.getElementById('remindRows').innerHTML = list.map(d => {
        const flag = !d.hasEmail ? '<span class="ma-rem-flag skip">No email &middot; skipped</span>'
                   : d.recent   ? '<span class="ma-rem-flag skip">Reminded &lt;1h ago &middot; skipped</span>'
                   : '<span class="ma-rem-flag ok">Will send</span>';
        const skip = !d.hasEmail || d.recent;
        return `<tr class="${skip ? 'is-skipped' : ''}">
            <td>${remindEsc(d.startup || '-')}<span class="ma-rem-sub">${remindEsc(d.contact)}</span></td>
            <td>${remindEsc(d.email || '-')}</td>
            <td>${d.last ? remindEsc(d.last) + (d.count > 1 ? `<span class="ma-rem-sub">${d.count} sent</span>` : '') : 'Never'}</td>
            <td>${flag}</td>
        </tr>`;
    }).join('');

    const btn = document.getElementById('remindSubmit');
    btn.disabled = sendable.length === 0;
    btn.querySelector('span').textContent = sendable.length === 1 ? 'Send 1 reminder' : `Send ${sendable.length} reminders`;

    openModal('remindDraftsModal');
}

document.getElementById('remindDraftsForm')?.addEventListener('submit', function () {
    const btn = document.getElementById('remindSubmit');
    btn.disabled = true;
    btn.querySelector('span').textContent = 'Sending...';
});

function sortBy(column) {
    const currentSort  = '<?= $sort ?>';
    const currentOrder = '<?= $order ?>';
    const newOrder = (column === currentSort && currentOrder === 'ASC') ? 'DESC' : 'ASC';
    const url = new URL(window.location.href);
    url.searchParams.set('sort', column);
    url.searchParams.set('order', newOrder);
    window.location.href = url.toString();
}

function quickStatus(id, status) {
    const verb = { Shortlisted: 'Shortlist', Waitlisted: 'Waitlist', Accepted: 'Accept' }[status] || 'Change';
    if (!confirm(`${verb} this application?\n\nThe applicant will be emailed about their new status.`)) return;
    window.location.href = 'review-application-process?action=change_status&csrf_token=<?= h(csrf_token()) ?>'
        + '&application_id=' + encodeURIComponent(id) + '&status=' + encodeURIComponent(status);
}
// Older links/bookmarklets may still call these.
function quickShortlist(id) { quickStatus(id, 'Shortlisted'); }
function quickAccept(id)    { quickStatus(id, 'Accepted'); }

// Export column picker: the choice is remembered in this browser.
const exportBoxes = Array.from(document.querySelectorAll('#exportColumns input[type="checkbox"]'));
const EXPORT_COLS_KEY = 'ims-application-export-hidden';

function updateExportColumns(save) {
    const hidden = exportBoxes.filter(box => !box.checked).map(box => box.value);
    document.getElementById('exportColumnCount').textContent =
        (exportBoxes.length - hidden.length) + ' of ' + exportBoxes.length;
    document.querySelectorAll('[data-export-btn]').forEach(btn => {
        btn.disabled = hidden.length === exportBoxes.length;
        btn.title = btn.disabled ? 'Select at least one column to export' : '';
    });
    if (save) {
        try { localStorage.setItem(EXPORT_COLS_KEY, JSON.stringify(hidden)); } catch (e) { /* storage blocked */ }
    }
}

(function () {
    let hidden = [];
    try { hidden = JSON.parse(localStorage.getItem(EXPORT_COLS_KEY) || '[]'); } catch (e) { /* storage blocked */ }
    if (!Array.isArray(hidden)) hidden = [];
    exportBoxes.forEach(box => {
        box.checked = !hidden.includes(box.value);
        box.addEventListener('change', () => updateExportColumns(true));
    });
    document.querySelectorAll('[data-export-all]').forEach(btn => btn.addEventListener('click', () => {
        exportBoxes.forEach(box => { box.checked = btn.dataset.exportAll === '1'; });
        updateExportColumns(true);
    }));
    updateExportColumns(false);
})();

function exportApplications(format) {
    const cols = exportBoxes.filter(box => box.checked).map(box => box.value);
    if (!cols.length) return;
    const url = new URL(window.location.href);
    url.searchParams.set('export', format === 'pdf' ? 'pdf' : 'csv');
    if (cols.length < exportBoxes.length) url.searchParams.set('cols', cols.join(','));
    else url.searchParams.delete('cols');
    window.location.href = url.toString();
}

document.addEventListener('DOMContentLoaded', updateSelectedCount);
</script>
