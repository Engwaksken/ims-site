<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Summary tab of /projects and /programs: set-up and exports
|--------------------------------------------------------------------------
| The page sets, before including this file (after its list is loaded):
|   $prs_kind   'project' | 'program'
|   $prs_items  the rows of the list (already filtered by the page)
|   $donors, $search, $filter_status, $filter_donor  (the page's filters)
| This file handles ?export=summary&format=pdf|csv (and exits), and leaves
| for the page and includes/project-summary-view.php:
|   $prs_view ('list'|'summary'), $prs_keep, $prs_tab_url, $prs_t, $prs_charts,
|   $prs_filters, $prs_head, $prs_cells, $prs_total_cells, $prs_word(s), $prs_page
| The page must start with ob_start() so the export can drop its header.
*/

require_once __DIR__ . '/project-summary.php';

$prs_kind = $prs_kind === 'program' ? 'program' : 'project';
[$prs_id_col, $prs_name_col] = prs_keys($prs_kind);
$prs_word = $prs_kind === 'program' ? 'Program' : 'Project';
$prs_words = $prs_word . 's';
$prs_page = strtolower($prs_words);
$prs_details = strtolower($prs_word) . '-details';
$prs_view = ($_GET['view'] ?? '') === 'summary' ? 'summary' : 'list';
$prs_keep = array_filter(['search' => $search, 'status' => $filter_status, 'donor' => $filter_donor ?: ''], static fn($v) => $v !== '');
$prs_tab_url = static fn(string $view): string => $prs_page . '?' . http_build_query($prs_keep + ($view === 'summary' ? ['view' => 'summary'] : []));

if ($prs_view === 'summary' || ($_GET['export'] ?? '') === 'summary') {
    $prs_data = prs_collect($conn, $prs_kind, $prs_items);
    $prs_t = prs_totals($prs_items, $prs_data);
    $prs_charts = prs_charts($prs_kind, $prs_items, $prs_data);
    $prs_filters = array_values(array_filter([
        $filter_status !== '' ? 'Status: ' . $filter_status : '',
        $filter_donor ? 'Donor: ' . (string)(array_column($donors, 'donor_name', 'donor_id')[$filter_donor] ?? ('#' . $filter_donor)) : '',
        $search !== '' ? 'Search: "' . $search . '"' : '',
    ]));
    $prs_head = [$prs_word, 'Status', 'Donor', 'Budget', 'Participants', 'Female %', 'PWD', 'Events', 'Registered', 'Attended', 'Attendance %', 'Applications'];
    $prs_cells = static function (array $p) use ($prs_data, $prs_id_col, $prs_name_col): array {
        $f = $prs_data[(int)$p[$prs_id_col]] ?? ['participants' => 0, 'female_pct' => 0, 'pwd' => 0, 'events' => 0, 'registered' => 0, 'attended' => 0, 'attended_pct' => 0, 'applications' => 0];
        return [$p[$prs_name_col], $p['status'], ($p['donor_name'] ?? '') ?: '-', (($p['currency'] ?? '') ?: 'UGX') . ' ' . number_format((float)($p['budget'] ?? 0)),
            $f['participants'], $f['female_pct'] . '%', $f['pwd'], $f['events'], $f['registered'], $f['attended'], $f['registered'] ? $f['attended_pct'] . '%' : '-', $f['applications']];
    };
    $prs_total_cells = ['Total (' . $prs_t['items'] . ')', $prs_t['ongoing'] . ' ongoing', '', $prs_t['budget'], $prs_t['participants'], $prs_t['female_pct'] . '%', $prs_t['pwd'],
        $prs_t['events'], $prs_t['registered'], $prs_t['attended'], $prs_t['registered'] ? $prs_t['attended_pct'] . '%' : '-', $prs_t['applications']];
}

if (($_GET['export'] ?? '') === 'summary') {
    while (ob_get_level() > 0) ob_end_clean();
    $prs_file = $prs_page . '-summary';
    log_action($_SESSION['user_id'], 'Export Data', $prs_page, null, $prs_word . ' summary ' . strtoupper((string)($_GET['format'] ?? 'pdf')));
    if (($_GET['format'] ?? '') === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=' . $prs_file . '.csv');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        ims_fputcsv($out, [$prs_words . ' - Summary']);
        if ($prs_filters) ims_fputcsv($out, ['Filters', implode(', ', $prs_filters)]);
        ims_fputcsv($out, []);
        ims_fputcsv($out, $prs_head);
        foreach ($prs_items as $p) ims_fputcsv($out, $prs_cells($p));
        if (count($prs_items) > 1) ims_fputcsv($out, $prs_total_cells);
        foreach ($prs_charts as $title => $c) {
            ims_fputcsv($out, []);
            ims_fputcsv($out, [$title, $c['note']]);
            foreach ($c['slices'] as $s) ims_fputcsv($out, [$s['label'], $s['count'], evs_pct((int)$s['count'], (int)$c['total']) . '%']);
        }
        fclose($out);
        exit();
    }
    require_once __DIR__ . '/../../vendor/autoload.php';
    require_once __DIR__ . '/pdf-branding.php';
    $esc = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $rowsHtml = '';
    foreach ($prs_items as $p) $rowsHtml .= '<tr>' . implode('', array_map(static fn($v) => '<td>' . $esc($v) . '</td>', $prs_cells($p))) . '</tr>';
    if (count($prs_items) > 1) $rowsHtml .= '<tr class="tot">' . implode('', array_map(static fn($v) => '<td>' . $esc($v) . '</td>', $prs_total_cells)) . '</tr>';
    if ($rowsHtml === '') $rowsHtml = '<tr><td colspan="12" style="text-align:center;color:#777">No ' . $prs_page . '.</td></tr>';
    $stat = static fn(string $label, $value): string => '<td><strong>' . $esc($value) . '</strong><br>' . $esc($label) . '</td>';
    $t = $prs_t;
    $html = '<!doctype html><html><head><meta charset="utf-8"><style>
        @page { margin: 66px 26px 34px 26px; }
        body{font-family:"DejaVu Sans",Arial,sans-serif;font-size:9px;color:#222}
        h1{font-size:16px;margin:0 0 2px} h2{font-size:12px;margin:10px 0 5px} .muted{color:#666}
        table.days,table.stats{width:100%;border-collapse:collapse} table.days th,table.days td,table.stats td{border:1px solid #ddd;padding:4px 5px;text-align:left}
        table.days th{background:#f2f2f2} table.stats td{text-align:center} table.stats strong{font-size:13px} tr.tot td{font-weight:bold;background:#fafafa}
        tr{page-break-inside:avoid} table.days thead{display:table-header-group}
        ' . evs_pdf_chart_css() . '
        .footer{margin-top:6px;font-size:8.5px;color:#777;text-align:right}
    </style></head><body>
        <h1>' . $esc($prs_words) . ' summary</h1>
        <div class="muted">' . $esc($t['items']) . ' ' . $esc(strtolower($t['items'] === 1 ? $prs_word : $prs_words)) . ($prs_filters ? ' | ' . $esc(implode(', ', $prs_filters)) : '') . '</div>
        <h2>Overview</h2>
        <table class="stats"><tr>' . $stat($prs_words, $t['items'] . ' (' . $t['ongoing'] . ' ongoing)') . $stat('Budget', $t['budget']) . $stat('Participants', $t['participants'] . ' (' . $t['female_pct'] . '% female)')
            . $stat('With a disability', $t['pwd'] . ' (' . $t['pwd_pct'] . '%)') . $stat('Events', $t['events']) . $stat('Event attendance', $t['registered'] ? $t['attended_pct'] . '%' : '-') . $stat('Applications', $t['applications']) . '</tr></table>
        <h2>Charts</h2>
        ' . evs_pdf_charts($prs_charts, 4) . '
        <h2>Summary per ' . $esc(strtolower($prs_word)) . '</h2>
        <table class="days"><thead><tr>' . implode('', array_map(static fn($x) => '<th>' . $esc($x) . '</th>', $prs_head)) . '</tr></thead><tbody>' . $rowsHtml . '</tbody></table>
        <div class="footer">' . $esc(ims_brand_name()) . ' | Generated ' . $esc(date('j M Y, H:i')) . '</div>
    </body></html>';
    $pdf = new \Dompdf\Dompdf();
    require_once __DIR__ . '/pdf-branding.php';
    ims_pdf_load($pdf, $html);
    $pdf->setPaper('A4', 'landscape');
    $pdf->render();
    ims_brand_pdf($pdf);
    $pdf->stream($prs_file . '.pdf', ['Attachment' => ($_GET['preview'] ?? '') !== '1']);
    exit();
}
