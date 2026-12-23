<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Applicants compared with attendance (see includes/event-comparison.php)
|--------------------------------------------------------------------------
| ?scope=project-3 or program-2   applicants of its opportunities against the
|                                 attendance of its events
| ?event= / ?opportunity=         one event / one opportunity (needed for
|                                 those not linked to a project or program)
| ?group= / ?status= / ?q=        narrow the list
| ?export=csv|pdf                 what is on screen, every page of it
*/

ob_start();
$page_title = 'Applicants vs Attendance';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/event-comparison.php';
// Shows applicants' contacts and application status, so by default the roles of /manage-applications.
if (!ims_allowed('events.compare_applicants', ['Administrator', 'Programs Lead', 'MEAL Lead'], 'Compare applicants with event attendance')) {
    $_SESSION['notification'] = ['message' => 'You do not have permission to compare applicants with attendance.', 'type' => 'danger'];
    header('Location: dashboard');
    exit;
}

$esc = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$param = static fn(string $key): string => is_string($_GET[$key] ?? null) ? mb_substr(trim($_GET[$key]), 0, 100) : '';
ev_links_ensure_schema($conn);

/*
|--------------------------------------------------------------------------
| What to compare
|--------------------------------------------------------------------------
*/
$scopes = evc_scopes($conn);
$scope = isset($scopes[$param('scope')]) ? $param('scope') : '';
$eventId = (int)$param('event');
if ($scope === '' && $eventId > 0) {
    // From an event's report: compare within the project or program of that event.
    $row = evc_rows($conn, 'SELECT project_id, program_id FROM hub_events WHERE event_id = ' . $eventId)[0] ?? [];
    foreach (['project' => 'project_id', 'program' => 'program_id'] as $kind => $column) {
        if ($scope === '' && isset($scopes[$kind . '-' . (int)($row[$column] ?? 0)])) {
            $scope = $kind . '-' . (int)$row[$column];
        }
    }
}
$events = evc_events($conn, $scope);
$eventId = isset($events[$eventId]) ? $eventId : 0;
$opportunities = evc_opportunities($conn, $scope);
$opportunityId = isset($opportunities[(int)$param('opportunity')]) ? (int)$param('opportunity') : 0;
$linked = array_filter($opportunities, static fn(array $o): bool => (int)$o['in_scope'] === 1);

$useEvents = $eventId > 0 ? [$eventId] : ($scope !== '' ? array_keys($events) : []);
$useOpportunities = $opportunityId > 0 ? [$opportunityId] : array_keys($linked);
$ready = $useEvents && $useOpportunities;

$groups = evc_groups();
$group = $param('group');
$group = isset($groups[$group]) || in_array($group, ['all', 'check'], true) ? $group : 'summary';
$q = $param('q');

$rows = $ready ? evc_compare(evc_applicants($conn, $useOpportunities), evc_attendees($conn, $useEvents)) : [];
$summary = evc_summary($rows, $useEvents);
$eventTitles = array_map(static fn(array $e): string => (string)$e['event_title'], $events);
$opportunityTitles = array_map(static fn(array $o): string => (string)$o['title'], $opportunities);

$statuses = [];
foreach ($rows as $r) {
    foreach ($r['applications'] as $a) {
        $statuses[$a['status']] = $a['status'];
    }
}
sort($statuses);
$status = in_array($param('status'), $statuses, true) ? $param('status') : '';

$needle = mb_strtolower($q);
$matching = array_values(array_filter($rows, static fn(array $r): bool =>
    ($status === '' || in_array($status, array_column($r['applications'], 'status'), true))
    && ($needle === '' || str_contains(mb_strtolower(implode(' ', [$r['name'], $r['event_name'], $r['email'], $r['phone'], $r['organisation']])), $needle))));
$counts = array_fill_keys(array_keys($groups), 0) + ['all' => count($matching), 'check' => 0];
foreach ($matching as $r) {
    $counts[$r['group']]++;
    $counts['check'] += $r['check'] ? 1 : 0;
}
$list = array_values(array_filter($matching, static fn(array $r): bool => match ($group) {
    'summary', 'all' => true,
    'check' => $r['check'],
    default => $r['group'] === $group,
}));

$keep = array_filter(['scope' => $scope, 'event' => $eventId ?: '', 'opportunity' => $opportunityId ?: '', 'status' => $status, 'q' => $q], static fn(mixed $v): bool => $v !== '');
$url = static fn(array $extra = []): string => 'event-comparison?' . http_build_query($extra + $keep);
$scopeText = $scope !== '' ? $scopes[$scope][0] : ($eventTitles[$eventId] ?? '');
$details = [
    ($scope !== '' ? rtrim($scopes[$scope][1], 's') : 'Event') => $scopeText,
    'Events' => $eventId > 0 ? $eventTitles[$eventId] : count($useEvents) . ' events',
    'Opportunities' => implode('; ', array_intersect_key($opportunityTitles, array_flip($useOpportunities))),
    'List' => ['summary' => 'Everyone', 'all' => 'Everyone', 'check' => 'Matches to check'][$group] ?? $groups[$group][0],
    'Filters' => implode(', ', array_filter([$status !== '' ? 'Application status: ' . $status : '', $q !== '' ? 'Search: ' . $q : ''])),
];
$totals = ['Applicants' => $summary['applicants'], 'Attended' => $summary['attended'], 'Applicants who attended' => $summary['rate']];
foreach ($groups as $key => [$label]) {
    $totals[$label] = $summary['groups'][$key];
}

/*
|--------------------------------------------------------------------------
| Exports
|--------------------------------------------------------------------------
*/
$export = $param('export');
if ($ready && in_array($export, ['csv', 'pdf'], true)) {
    $fileName = 'applicants-vs-attendance-' . (trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', $scopeText), '-') ?: 'events') . '-' . date('Y-m-d');
    if (function_exists('log_action')) {
        log_action((int)($_SESSION['user_id'] ?? 0), 'Export Applicants vs Attendance', 'hub_events', $eventId, strtoupper($export) . ' | ' . $scopeText . ' | ' . $details['List']);
    }

    if ($export === 'csv') {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $fileName . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel
        $put = static fn(array $fields) => function_exists('ims_fputcsv') ? ims_fputcsv($out, $fields) : fputcsv($out, $fields);
        $put(['Applicants compared with attendance']);
        foreach (array_filter($details) as $label => $value) {
            $put([$label, $value]);
        }
        $put(['Generated', date('j M Y, H:i')]);
        $put([]);
        $put(array_keys($totals));
        $put(array_values($totals));
        $put([]);
        $put(['Event', 'Date', 'Registered', 'Attended', 'Attended and applied', 'Attended, did not apply']);
        foreach ($summary['events'] as $id => $s) {
            $put([$eventTitles[$id], $events[$id]['event_date'], $s['registered'], $s['attended'], $s['applied'], $s['not_applied']]);
        }
        $put([]);
        $put(['Gender', 'Applicants', 'Applied and attended', '% of applicants', 'Attended, did not apply']);
        foreach ($summary['genders'] as $gender => $s) {
            $put([$gender, $s['applicants'], $s['both'], evc_rate($s['both'], $s['applicants']), $s['not_applied']]);
        }
        $put([]);
        $put(['#', ...array_keys(evc_export_row(evc_row(null, null, ['', false]), [], []))]);
        foreach ($list as $i => $r) {
            $put([$i + 1, ...array_values(evc_export_row($r, $eventTitles, $opportunityTitles))]);
        }
        fclose($out);
        exit;
    }

    $autoload = dirname(__DIR__) . '/vendor/autoload.php';
    if (is_file($autoload)) {
        require_once $autoload;
    }
    if (!class_exists('Dompdf\\Dompdf') || count($list) > 1500) {
        $_SESSION['notification'] = ['type' => 'danger', 'message' => count($list) > 1500
            ? 'This list is too long for a PDF (' . number_format(count($list)) . ' people). Filter it, or use the CSV.'
            : 'PDF export is unavailable: the Dompdf library is not installed.'];
        header('Location: ' . $url(['group' => $group]));
        exit;
    }
    @set_time_limit(180);

    $cells = static fn(array $values, string $tag = 'td'): string => '<tr>' . implode('', array_map(static fn(mixed $v): string => "<{$tag}>" . ($esc($v) !== '' ? $esc($v) : '-') . "</{$tag}>", $values)) . '</tr>';
    $meta = $eventRows = $genderRows = $listRows = '';
    foreach (array_filter($details) as $label => $value) {
        $meta .= '<tr><td class="k">' . $esc($label) . ':</td><td>' . $esc($value) . '</td></tr>';
    }
    foreach ($summary['events'] as $id => $s) {
        $eventRows .= $cells([$eventTitles[$id], $events[$id]['event_date'], $s['registered'], $s['attended'], $s['applied'], $s['not_applied']]);
    }
    foreach ($summary['genders'] as $gender => $s) {
        $genderRows .= $cells([$gender, $s['applicants'], $s['both'], evc_rate($s['both'], $s['applicants']), $s['not_applied']]);
    }
    foreach ($list as $i => $r) {
        $x = evc_export_row($r, $eventTitles, $opportunityTitles);
        $listRows .= $cells([$i + 1, $x['Name'], $x['Result'], $x['Gender'], trim($x['Phone'] . ' ' . $x['Email']), $x['Organisation / Startup'],
            $x['Application status'], $x['Events attended'], $x['Days attended'] ?: '', $x['Matched by']]);
    }
    $stats = '';
    foreach ($totals as $label => $value) {
        $stats .= '<td><strong>' . $esc($value) . '</strong><br>' . $esc($label) . '</td>';
    }
    $html = '<!doctype html><html><head><meta charset="utf-8"><style>
        body{font-family:"DejaVu Sans",Arial,sans-serif;font-size:9px;color:#222;margin:0} @page{margin:58pt 36pt 32pt}
        h1{font-size:16px;margin:0 0 4px} h2{font-size:12px;margin:14px 0 6px}
        table{width:100%;border-collapse:collapse} th,td{border:1px solid #ccc;padding:4px 5px;text-align:left;vertical-align:top} th{background:#f2f2f2}
        .meta{width:auto;margin:6px 0 10px} .meta td{border:none;padding:1px 10px 1px 0} .meta .k{font-weight:bold;white-space:nowrap}
        .stats td{text-align:center} .stats strong{font-size:13px} .footer{margin-top:10px;font-size:8px;color:#777;text-align:right}
    </style></head><body><h1>Applicants compared with attendance</h1><table class="meta">' . $meta . '</table>
        <table class="stats"><tr>' . $stats . '</tr></table>
        <h2>By event</h2><table><thead>' . $cells(['Event', 'Date', 'Registered', 'Attended', 'Attended and applied', 'Attended, did not apply'], 'th') . '</thead><tbody>' . $eventRows . '</tbody></table>
        <h2>By gender</h2><table><thead>' . $cells(['Gender', 'Applicants', 'Applied and attended', '% of applicants', 'Attended, did not apply'], 'th') . '</thead><tbody>' . $genderRows . '</tbody></table>
        <h2>' . $esc($details['List']) . ' (' . count($list) . ')</h2>
        <table><thead>' . $cells(['#', 'Name', 'Result', 'Gender', 'Contact', 'Organisation / Startup', 'Application status', 'Events attended', 'Days', 'Matched by'], 'th') . '</thead><tbody>'
            . ($listRows ?: '<tr><td colspan="10">Nobody in this list.</td></tr>') . '</tbody></table>
        <div class="footer">Generated ' . $esc(date('j M Y, H:i')) . '</div></body></html>';

    $options = new Dompdf\Options();
    $options->set('defaultFont', 'DejaVu Sans');
    $dompdf = new Dompdf\Dompdf($options);
    require_once __DIR__ . '/includes/pdf-branding.php';
    ims_pdf_load($dompdf, $html);
    $dompdf->setPaper('A4', 'landscape');
    $dompdf->render();
    require_once __DIR__ . '/includes/pdf-branding.php';
    require_once __DIR__ . '/includes/partner-logos.php';
    // Partner logos of the project / program compared (or of the single event's).
    $plScope = $scope !== '' ? explode('-', $scope, 2) : [];
    if (!$plScope && $eventId > 0) {
        $plEvent = evc_rows($conn, 'SELECT project_id, program_id FROM hub_events WHERE event_id = ' . $eventId)[0] ?? [];
    }
    ims_brand_pdf($dompdf, pl_pdf_logos(
        $conn,
        $plScope ? ($plScope[0] === 'project' ? (int)$plScope[1] : 0) : (int)($plEvent['project_id'] ?? 0),
        $plScope ? ($plScope[0] === 'program' ? (int)$plScope[1] : 0) : (int)($plEvent['program_id'] ?? 0)
    ));
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $dompdf->stream($fileName . '.pdf', ['Attachment' => true]);
    exit;
}

$perPage = 100;
$pages = max(1, (int)ceil(count($list) / $perPage));
$pageNo = min($pages, max(1, (int)$param('page')));
$shown = array_slice($list, ($pageNo - 1) * $perPage, $perPage);

include 'includes/header.php';
?>
<style>
.evc-filters { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(220px, 100%), 1fr)); gap: 12px 14px; align-items: end; }
.evc-filters .form-group { margin: 0; min-width: 0; }
.evc-filters .form-control { width: 100%; }
.evc-tabs { flex-wrap: wrap; }
.table .evc-num { text-align: right; font-variant-numeric: tabular-nums; }
.evc-tables { display: grid; gap: 22px; }
.evc-pager { display: flex; gap: 8px; align-items: center; margin-top: 14px; }
.evc-check { color: var(--amber-fg, #92400e); font-weight: 600; }
</style>

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-people-arrows" aria-hidden="true"></i> Applicants vs Attendance</h1>
            <p>See which applicants of a project or program came to its events, who did not, and who attended without applying.</p>
        </div>
        <div class="hero-actions">
            <a class="btn" href="events"><i class="fas fa-arrow-left" aria-hidden="true"></i> Events</a>
            <?php if ($ready): ?>
                <a class="btn btn-secondary" href="<?= $esc($url(['group' => $group, 'export' => 'csv'])) ?>"><i class="fas fa-file-csv" aria-hidden="true"></i> CSV</a>
                <a class="btn btn-primary" href="<?= $esc($url(['group' => $group, 'export' => 'pdf'])) ?>"><i class="fas fa-file-pdf" aria-hidden="true"></i> PDF</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <form method="GET" action="event-comparison" class="evc-filters" data-no-autofilter id="evcForm">
                <input type="hidden" name="group" value="<?= $esc($group) ?>">
                <div class="form-group">
                    <label for="evcScope">Project or program</label>
                    <select id="evcScope" name="scope" class="form-control">
                        <option value="">Not linked / choose</option>
                        <?php foreach (['Projects', 'Programs'] as $kind): ?>
                            <optgroup label="<?= $kind ?>">
                                <?php foreach ($scopes as $key => [$label, $of]): if ($of === $kind): ?><option value="<?= $esc($key) ?>"<?= $scope === $key ? ' selected' : '' ?>><?= $esc($label) ?></option><?php endif; endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="evcOpportunity">Applicants of</label>
                    <select id="evcOpportunity" name="opportunity" class="form-control">
                        <option value=""><?= $linked ? 'All its opportunities (' . count($linked) . ')' : 'Choose an opportunity' ?></option>
                        <?php foreach ([1 => 'Linked to this project or program', 0 => $scope !== '' ? 'Other opportunities' : 'Opportunities'] as $in => $label):
                            $options = array_filter($opportunities, static fn(array $o): bool => (int)$o['in_scope'] === $in);
                            if ($options): ?>
                            <optgroup label="<?= $esc($label) ?>">
                                <?php foreach ($options as $id => $o): ?><option value="<?= (int)$id ?>"<?= $opportunityId === $id ? ' selected' : '' ?>><?= $esc($o['title']) ?> (<?= (int)$o['applications'] ?>)</option><?php endforeach; ?>
                            </optgroup>
                        <?php endif; endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="evcEvent">Attendance at</label>
                    <select id="evcEvent" name="event" class="form-control">
                        <option value=""><?= $scope !== '' ? 'All its events (' . count($events) . ')' : 'Choose an event' ?></option>
                        <?php foreach ($events as $id => $e): ?><option value="<?= (int)$id ?>"<?= $eventId === $id ? ' selected' : '' ?>><?= $esc($e['event_title']) ?><?= !empty($e['event_date']) ? ' (' . $esc(date('j M Y', strtotime((string)$e['event_date']))) . ')' : '' ?></option><?php endforeach; ?>
                    </select>
                </div>
                <?php if ($ready): ?>
                    <div class="form-group">
                        <label for="evcStatus">Application status</label>
                        <select id="evcStatus" name="status" class="form-control">
                            <option value="">Any, or no application</option>
                            <?php foreach ($statuses as $s): ?><option value="<?= $esc($s) ?>"<?= $status === $s ? ' selected' : '' ?>><?= $esc($s) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="evcQ">Search</label>
                        <input id="evcQ" type="search" name="q" class="form-control" value="<?= $esc($q) ?>" placeholder="Name, email, phone, organisation">
                    </div>
                <?php endif; ?>
                <div class="form-group"><button type="submit" class="btn btn-primary"><i class="fas fa-code-compare" aria-hidden="true"></i> Compare</button></div>
            </form>
        </div>
    </div>

<?php if (!$ready): ?>
    <div class="card"><div class="card-body"><div class="empty-state">
        <i class="fas fa-people-arrows" aria-hidden="true"></i>
        <p><?php if ($scope === '' && $eventId < 1): ?>Choose a project or program to compare its applicants with the attendance at its events.
        <?php elseif (!$useEvents): ?>No events are linked to <?= $esc($scopeText) ?> yet. Link them from Events, with Edit.
        <?php else: ?>No opportunity with applications is linked to <?= $esc($scopeText) ?>. Choose one under "Applicants of".<?php endif; ?></p>
    </div></div></div>
<?php else: ?>
    <div class="stats-grid reports-stats">
        <?php foreach ([['Applicants', $summary['applicants'], 'fa-file-signature', 'bg-blue'], ['Applied and attended (' . $summary['rate'] . ')', $summary['groups']['both'], 'fa-user-check', 'bg-green'],
            ['Applicants who did not attend', $summary['applicants'] - $summary['groups']['both'], 'fa-user-xmark', 'bg-red'], ['Attended without applying', $summary['groups']['not_applied'], 'fa-user-plus', 'bg-amber']] as [$label, $n, $icon, $bg]): ?>
            <div class="stat-card" data-stat-filter="none"><div class="stat-icon <?= $bg ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label"><?= $esc($label) ?></span><span class="stat-value"><?= number_format($n) ?></span></div></div>
        <?php endforeach; ?>
    </div>

    <div class="card">
        <nav class="tab-nav evc-tabs" aria-label="Comparison lists">
            <?php
            $tabs = ['summary' => ['Summary', null], 'all' => ['Everyone', $counts['all']]];
            foreach ($groups as $key => [$label]) {
                $tabs[$key] = [$label, $counts[$key]];
            }
            if ($summary['check'] > 0) {
                $tabs['check'] = ['Matches to check', $counts['check']];
            }
            foreach ($tabs as $key => [$label, $n]): ?>
                <a class="tab-btn<?= $group === $key ? ' active' : '' ?>" href="<?= $esc($url(['group' => $key])) ?>"<?= $group === $key ? ' aria-current="page"' : '' ?>><?= $esc($label) ?><?php if ($n !== null): ?> <span class="badge"><?= $n ?></span><?php endif; ?></a>
            <?php endforeach; ?>
        </nav>
        <div class="card-body">
        <?php if ($group === 'summary'): ?>
            <div class="evc-tables">
                <div>
                    <h3>By event</h3>
                    <div class="table-responsive"><table class="table table-stack">
                        <thead><tr><th>Event</th><th>Date</th><th class="evc-num">Registered</th><th class="evc-num">Attended</th><th class="evc-num">Attended and applied</th><th class="evc-num">Attended, did not apply</th></tr></thead>
                        <tbody><?php foreach ($summary['events'] as $id => $s): ?>
                            <tr><td data-label="Event"><a href="event-report?id=<?= (int)$id ?>"><?= $esc($eventTitles[$id]) ?></a></td><td data-label="Date"><?= !empty($events[$id]['event_date']) ? $esc(date('j M Y', strtotime((string)$events[$id]['event_date']))) : '-' ?></td><td data-label="Registered" class="evc-num"><?= $s['registered'] ?></td><td data-label="Attended" class="evc-num"><?= $s['attended'] ?></td><td data-label="Attended and applied" class="evc-num"><?= $s['applied'] ?></td><td data-label="Attended, did not apply" class="evc-num"><?= $s['not_applied'] ?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                </div>
                <div>
                    <h3>By gender</h3>
                    <div class="table-responsive"><table class="table table-stack">
                        <thead><tr><th>Gender</th><th class="evc-num">Applicants</th><th class="evc-num">Applied and attended</th><th class="evc-num">% of applicants</th><th class="evc-num">Attended, did not apply</th></tr></thead>
                        <tbody><?php foreach ($summary['genders'] as $gender => $s): ?>
                            <tr><td data-label="Gender"><?= $esc($gender) ?></td><td data-label="Applicants" class="evc-num"><?= $s['applicants'] ?></td><td data-label="Applied and attended" class="evc-num"><?= $s['both'] ?></td><td data-label="% of applicants" class="evc-num"><?= evc_rate($s['both'], $s['applicants']) ?></td><td data-label="Attended, did not apply" class="evc-num"><?= $s['not_applied'] ?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                </div>
            </div>
            <p class="form-hint">Each person counts once, even with several applications or event days. The summary covers everyone; status and search only narrow the lists.</p>
        <?php else: ?>
            <p class="text-muted" style="margin-bottom:12px"><?= $esc(['all' => 'Everyone who applied or registered for an event.', 'check' => 'Matched by name alone, or by an email used with another name. Check that each is the same person.'][$group] ?? $groups[$group][1]) ?></p>
            <?php if (!$shown): ?>
                <div class="empty-state"><i class="fas fa-user-slash" aria-hidden="true"></i><p>Nobody in this list.</p></div>
            <?php else: ?>
            <div class="table-responsive"><table class="table table-stack">
                <thead><tr><th>#</th><th>Name</th><th>Contact</th><th>Result</th><th>Application</th><th>Events attended</th><th class="evc-num">Days</th><th>Matched by</th></tr></thead>
                <tbody><?php foreach ($shown as $i => $r): $x = evc_export_row($r, $eventTitles, $opportunityTitles); ?>
                    <tr>
                        <td data-label="#"><?= ($pageNo - 1) * $perPage + $i + 1 ?></td>
                        <td data-label="Name"><strong><?= $esc($r['name']) ?></strong><div class="cell-muted"><?= $esc(implode(' | ', array_filter([$r['gender'], $r['organisation'], $r['type']]))) ?></div></td>
                        <td data-label="Contact"><?= $esc($r['phone'] ?: '-') ?><?php if ($r['email'] !== ''): ?><div class="cell-muted"><?= $esc($r['email']) ?></div><?php endif; ?></td>
                        <td data-label="Result"><span class="badge <?= $groups[$r['group']][2] ?>"><?= $esc($groups[$r['group']][0]) ?></span></td>
                        <td data-label="Application"><?php if ($r['applications']): ?><?= $esc($x['Application status']) ?><div class="cell-muted"><?= $esc($x['Applied to']) ?></div><?php else: ?>-<?php endif; ?></td>
                        <td data-label="Events attended"><?= $esc($x['Events attended'] ?: '-') ?></td>
                        <td data-label="Days" class="evc-num"><?= $r['days_attended'] ?: '-' ?></td>
                        <td data-label="Matched by"><?php if ($r['match'] === ''): ?>-<?php else: ?><span<?= $r['check'] ? ' class="evc-check"' : '' ?>><?= $esc($r['match']) ?></span><?php if ($r['event_name'] !== ''): ?><div class="cell-muted">Attendance: <?= $esc($r['event_name']) ?></div><?php endif; ?><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <?php if ($pages > 1): ?>
                <div class="evc-pager">
                    <?php if ($pageNo > 1): ?><a class="btn btn-secondary btn-sm" href="<?= $esc($url(['group' => $group, 'page' => $pageNo - 1])) ?>">Previous</a><?php endif; ?>
                    <span>Page <?= $pageNo ?> of <?= $pages ?></span>
                    <?php if ($pageNo < $pages): ?><a class="btn btn-secondary btn-sm" href="<?= $esc($url(['group' => $group, 'page' => $pageNo + 1])) ?>">Next</a><?php endif; ?>
                </div>
            <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
        </div>
    </div>
<?php endif; ?>
</div>
<script>
(function () {
    const form = document.getElementById('evcForm');
    form.querySelectorAll('select').forEach(function (select) {
        select.addEventListener('change', function () {
            if (select.name === 'scope') { // the other choices belong to the previous project
                ['opportunity', 'event', 'status'].forEach(function (name) {
                    if (form.elements[name]) form.elements[name].value = '';
                });
            }
            form.submit();
        });
    });
})();
</script>
<?php include 'includes/footer.php'; ?>
