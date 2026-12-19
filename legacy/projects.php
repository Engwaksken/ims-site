<?php
ob_start(); // lets the summary export drop the page header (see SUMMARY below)
$page_title = 'Projects Management';
include 'includes/header.php';

check_role(['Administrator', 'Programs Lead', 'MEAL Lead', 'Project Officer', 'Program Director','Program Manager']);

function h(mixed $v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }

/* -- Edit pre-load ---------------------------------------------------- */
$edit_project = null;
if (isset($_GET['edit'])) {
    $pid    = (int) $_GET['edit'];
    $result = $conn->query("SELECT * FROM projects WHERE project_id = $pid");
    $edit_project = $result->fetch_assoc();
}

/* -- Filters ---------------------------------------------------------- */
$filter_status = isset($_GET['status']) ? sanitize_input($_GET['status']) : '';
$filter_donor  = isset($_GET['donor'])  ? (int) $_GET['donor']           : 0;
$search        = isset($_GET['search']) ? sanitize_input($_GET['search']) : '';

$where = "1=1";
if ($filter_status) $where .= " AND p.status = '" . $conn->real_escape_string($filter_status) . "'";
if ($filter_donor)  $where .= " AND p.donor_id = $filter_donor";
if ($search)        $where .= " AND (p.project_name LIKE '%" . $conn->real_escape_string($search) . "%' OR p.project_code LIKE '%" . $conn->real_escape_string($search) . "%')";

/* -- Fetch projects --------------------------------------------------- */
$projects = [];
$result = $conn->query("
    SELECT p.*, d.donor_name,
        (SELECT COUNT(*) FROM project_beneficiaries pb WHERE pb.project_id = p.project_id) AS beneficiary_count,
        (SELECT COUNT(*) FROM indicators i WHERE i.project_id = p.project_id)              AS indicator_count
    FROM projects p
    LEFT JOIN donors d ON p.donor_id = d.donor_id
    WHERE $where
    ORDER BY p.created_at DESC
");
while ($row = $result->fetch_assoc()) { $projects[] = $row; }

/* -- Fetch donors ----------------------------------------------------- */
$donors = [];
$result = $conn->query("SELECT * FROM donors ORDER BY donor_name");
while ($row = $result->fetch_assoc()) { $donors[] = $row; }

/* -- Partners (assigned per project, logos on its PDF reports) ------- */
require_once __DIR__ . '/includes/partner-logos.php';
$plAllPartners = pl_all_partners($conn);
$plEditAssigned = $edit_project ? pl_assigned($conn, 'project', (int)$edit_project['project_id']) : [];

/* -- Stats ------------------------------------------------------------ */
$stats = [
    'total'     => count($projects),
    'ongoing'   => count(array_filter($projects, fn($p) => $p['status'] === 'Ongoing')),
    'pending'   => count(array_filter($projects, fn($p) => $p['status'] === 'Pending')),
    'completed' => count(array_filter($projects, fn($p) => $p['status'] === 'Completed')),
];

/*
| SUMMARY (?view=summary): figures per project, rates and pie charts for the
| projects matching the filters (includes/project-summary.php).
| Export: ?export=summary&format=pdf|csv.
*/
require_once __DIR__ . '/includes/project-summary.php';
$pj_view = ($_GET['view'] ?? '') === 'summary' ? 'summary' : 'list';
$pj_keep = array_filter(['search' => $search, 'status' => $filter_status, 'donor' => $filter_donor ?: ''], static fn($v) => $v !== '');
$pj_tab_url = static fn(string $view): string => 'projects?' . http_build_query($pj_keep + ($view === 'summary' ? ['view' => 'summary'] : []));
if ($pj_view === 'summary' || ($_GET['export'] ?? '') === 'summary') {
    $prs_data = prs_collect($conn, 'project', $projects);
    $prs_t = prs_totals($projects, $prs_data);
    $prs_charts = prs_charts('project', $projects, $prs_data);
    $prs_filters = array_filter([
        $filter_status !== '' ? 'Status: ' . $filter_status : '',
        $filter_donor ? 'Donor: ' . (string)(array_column($donors, 'donor_name', 'donor_id')[$filter_donor] ?? ('#' . $filter_donor)) : '',
        $search !== '' ? 'Search: "' . $search . '"' : '',
    ]);
    $prs_head = ['Project', 'Status', 'Donor', 'Budget', 'Participants', 'Female %', 'PWD', 'Events', 'Registered', 'Attended', 'Attendance %', 'Applications'];
    $prs_cells = static function (array $p) use ($prs_data): array {
        $f = $prs_data[(int)$p['project_id']] ?? ['participants' => 0, 'female_pct' => 0, 'pwd' => 0, 'events' => 0, 'registered' => 0, 'attended' => 0, 'attended_pct' => 0, 'applications' => 0];
        return [$p['project_name'], $p['status'], $p['donor_name'] ?: '-', ($p['currency'] ?: 'UGX') . ' ' . number_format((float)$p['budget']),
            $f['participants'], $f['female_pct'] . '%', $f['pwd'], $f['events'], $f['registered'], $f['attended'], $f['registered'] ? $f['attended_pct'] . '%' : '-', $f['applications']];
    };
    $prs_total_cells = ['Total (' . $prs_t['items'] . ')', $prs_t['ongoing'] . ' ongoing', '', $prs_t['budget'], $prs_t['participants'], $prs_t['female_pct'] . '%', $prs_t['pwd'],
        $prs_t['events'], $prs_t['registered'], $prs_t['attended'], $prs_t['registered'] ? $prs_t['attended_pct'] . '%' : '-', $prs_t['applications']];
}

if (($_GET['export'] ?? '') === 'summary') {
    while (ob_get_level() > 0) ob_end_clean();
    log_action($_SESSION['user_id'], 'Export Data', 'projects', null, 'Project summary ' . strtoupper((string)($_GET['format'] ?? 'pdf')));
    if (($_GET['format'] ?? '') === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=projects-summary.csv');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        ims_fputcsv($out, ['Projects - Summary']);
        if ($prs_filters) ims_fputcsv($out, ['Filters', implode(', ', $prs_filters)]);
        ims_fputcsv($out, []);
        ims_fputcsv($out, $prs_head);
        foreach ($projects as $p) ims_fputcsv($out, $prs_cells($p));
        if (count($projects) > 1) ims_fputcsv($out, $prs_total_cells);
        foreach ($prs_charts as $title => $c) {
            ims_fputcsv($out, []);
            ims_fputcsv($out, [$title, $c['note']]);
            foreach ($c['slices'] as $s) ims_fputcsv($out, [$s['label'], $s['count'], evs_pct((int)$s['count'], (int)$c['total']) . '%']);
        }
        fclose($out);
        exit();
    }
    require_once __DIR__ . '/../vendor/autoload.php';
    require_once __DIR__ . '/includes/pdf-branding.php';
    $rowsHtml = '';
    foreach ($projects as $p) $rowsHtml .= '<tr>' . implode('', array_map(static fn($v) => '<td>' . h($v) . '</td>', $prs_cells($p))) . '</tr>';
    if (count($projects) > 1) $rowsHtml .= '<tr class="tot">' . implode('', array_map(static fn($v) => '<td>' . h($v) . '</td>', $prs_total_cells)) . '</tr>';
    if ($rowsHtml === '') $rowsHtml = '<tr><td colspan="12" style="text-align:center;color:#777">No projects.</td></tr>';
    $stat = static fn(string $label, $value): string => '<td><strong>' . h($value) . '</strong><br>' . h($label) . '</td>';
    $t = $prs_t;
    $html = '<!doctype html><html><head><meta charset="utf-8"><style>
        @page { margin: 70px 26px 40px 26px; }
        body{font-family:"DejaVu Sans",Arial,sans-serif;font-size:9px;color:#222}
        h1{font-size:16px;margin:0 0 2px} h2{font-size:12px;margin:14px 0 6px} .muted{color:#666}
        table.days,table.stats{width:100%;border-collapse:collapse} table.days th,table.days td,table.stats td{border:1px solid #ddd;padding:4px 5px;text-align:left}
        table.days th{background:#f2f2f2} table.stats td{text-align:center} table.stats strong{font-size:13px} tr.tot td{font-weight:bold;background:#fafafa}
        tr{page-break-inside:avoid} table.days thead{display:table-header-group}
        ' . evs_pdf_chart_css() . '
        .footer{margin-top:10px;font-size:8.5px;color:#777;text-align:right}
    </style></head><body>
        <h1>Projects summary</h1>
        <div class="muted">' . h($t['items']) . ' project' . ($t['items'] === 1 ? '' : 's') . ($prs_filters ? ' &middot; ' . h(implode(', ', $prs_filters)) : '') . '</div>
        <h2>Overview</h2>
        <table class="stats"><tr>' . $stat('Projects', $t['items'] . ' (' . $t['ongoing'] . ' ongoing)') . $stat('Budget', $t['budget']) . $stat('Participants', $t['participants'] . ' (' . $t['female_pct'] . '% female)')
            . $stat('With a disability', $t['pwd'] . ' (' . $t['pwd_pct'] . '%)') . $stat('Events', $t['events']) . $stat('Event attendance', $t['registered'] ? $t['attended_pct'] . '%' : '-') . $stat('Applications', $t['applications']) . '</tr></table>
        <h2>Charts</h2>
        ' . evs_pdf_charts($prs_charts, 4) . '
        <h2>Summary per project</h2>
        <table class="days"><thead><tr>' . implode('', array_map(static fn($x) => '<th>' . h($x) . '</th>', $prs_head)) . '</tr></thead><tbody>' . $rowsHtml . '</tbody></table>
        <div class="footer">' . h(ims_brand_name()) . ' &middot; Generated ' . h(date('j M Y, H:i')) . '</div>
    </body></html>';
    $pdf = new \Dompdf\Dompdf();
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('A4', 'landscape');
    $pdf->render();
    ims_brand_pdf($pdf);
    $pdf->stream('projects-summary.pdf', ['Attachment' => ($_GET['preview'] ?? '') !== '1']);
    exit();
}

/* -- Status ? badge class map ----------------------------------------- */
$status_badge = [
    'Ongoing'   => 'badge badge-in-progress',
    'Completed' => 'badge badge-completed',
    'Pending'   => 'badge badge-pending',
    'Cancelled' => 'badge badge-cancelled',
];
?>

<link rel="stylesheet" href="css/assets.css">
<link rel="stylesheet" href="css/projects.css">

<div class="page-stack">

    <!-- -- Hero --------------------------------------------------------- -->
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-project-diagram" aria-hidden="true"></i> Projects</h1>
            <p>Manage your organisation's projects, budgets, donors, and timelines.</p>
        </div>
        <div class="hero-actions">
            <button type="button" class="btn btn-primary" onclick="openModal('addProjectModal')">
                <i class="fas fa-plus"></i> Add Project
            </button>
        </div>
    </div>

    <!-- -- Stats -------------------------------------------------------- -->
    <div class="stats-grid reports-stats">
        <div class="stat-card">
            <div class="stat-icon bg-blue"><i class="fas fa-project-diagram"></i></div>
            <div class="stat-info">
                <div class="stat-label">Total Projects</div>
                <div class="stat-value"><?= $stats['total'] ?></div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon bg-green"><i class="fas fa-play-circle"></i></div>
            <div class="stat-info">
                <div class="stat-label">Ongoing</div>
                <div class="stat-value"><?= $stats['ongoing'] ?></div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon bg-amber"><i class="fas fa-clock"></i></div>
            <div class="stat-info">
                <div class="stat-label">Pending</div>
                <div class="stat-value"><?= $stats['pending'] ?></div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon bg-primary"><i class="fas fa-check-circle"></i></div>
            <div class="stat-info">
                <div class="stat-label">Completed</div>
                <div class="stat-value"><?= $stats['completed'] ?></div>
            </div>
        </div>
    </div>

    <!-- -- Filter Bar --------------------------------------------------- -->
    <form method="GET" action="" class="controls-bar filters-bar">
        <?php if ($pj_view === 'summary'): ?><input type="hidden" name="view" value="summary"><?php endif; ?>

        <div class="form-group search-group filters-grow">
            <label class="form-label">Search</label>
            <div class="search-input-wrap">
                <i class="fas fa-search"></i>
                <input
                    type="text"
                    name="search"
                    class="form-control"
                    placeholder="Project name or code..."
                    value="<?= h($search) ?>">
            </div>
        </div>

        <div class="form-group">
            <label class="form-label">Status</label>
            <select name="status" class="form-control">
                <option value="">All Statuses</option>
                <?php foreach (['Pending','Ongoing','Completed','Cancelled'] as $s): ?>
                    <option value="<?= $s ?>" <?= $filter_status === $s ? 'selected' : '' ?>><?= $s ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group">
            <label class="form-label">Donor</label>
            <select name="donor" class="form-control">
                <option value="">All Donors</option>
                <?php foreach ($donors as $d): ?>
                    <option value="<?= (int)$d['donor_id'] ?>" <?= $filter_donor === (int)$d['donor_id'] ? 'selected' : '' ?>>
                        <?= h($d['donor_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="filter-actions">
            <button type="submit" class="btn btn-primary">
                <i class="fas fa-filter"></i> Filter
            </button>
            <a href="projects" class="btn btn-secondary">
                <i class="fas fa-times"></i> Clear
            </a>
        </div>

    </form>

    <nav class="tab-nav pj-view-tabs" aria-label="Projects views">
        <a class="tab-btn<?= $pj_view === 'list' ? ' active' : '' ?>" href="<?= h($pj_tab_url('list')) ?>"<?= $pj_view === 'list' ? ' aria-current="page"' : '' ?>><i class="fas fa-table" aria-hidden="true"></i> Project list <span class="badge"><?= $stats['total'] ?></span></a>
        <a class="tab-btn<?= $pj_view === 'summary' ? ' active' : '' ?>" href="<?= h($pj_tab_url('summary')) ?>"<?= $pj_view === 'summary' ? ' aria-current="page"' : '' ?>><i class="fas fa-chart-pie" aria-hidden="true"></i> Summary</a>
    </nav>

    <?php if ($pj_view === 'summary'): ?>
    <style><?= evs_page_css() ?>
    .pj-view-tabs{margin-bottom:12px}
    .pj-sum-actions{display:flex;gap:8px;flex-wrap:wrap;margin-left:auto}
    </style>
    <div class="panel">
        <div class="panel-head">
            <h3><i class="fas fa-chart-pie" style="color:var(--brand-500);margin-right:8px;"></i>Projects summary</h3>
            <span class="pj-sum-actions">
                <?php $pjx = static fn(array $e): string => 'projects?' . http_build_query($pj_keep + ['view' => 'summary', 'export' => 'summary'] + $e); ?>
                <a href="<?= h($pjx(['format' => 'pdf', 'preview' => '1'])) ?>" class="btn btn-soft btn-sm" target="_blank" rel="noopener"><i class="fas fa-eye" aria-hidden="true"></i> Preview</a>
                <a href="<?= h($pjx(['format' => 'pdf'])) ?>" class="btn btn-primary btn-sm"><i class="fas fa-file-pdf" aria-hidden="true"></i> Summary PDF</a>
                <a href="<?= h($pjx(['format' => 'csv'])) ?>" class="btn btn-secondary btn-sm"><i class="fas fa-file-csv" aria-hidden="true"></i> CSV</a>
            </span>
        </div>
        <div class="panel-body" style="padding:16px">
            <?php if ($prs_filters): ?><p class="form-hint">Follows the filters above: <?= h(implode(', ', $prs_filters)) ?>.</p><?php endif; ?>
            <?php $t = $prs_t; ?>
            <div class="stats-grid reports-stats">
                <?= evs_stat_card('fa-diagram-project', 'blue', 'Projects (' . $t['ongoing'] . ' ongoing)', $t['items']) ?>
                <?php $pjCur = (string)(array_key_first($t['budget_parts']) ?? 'UGX'); $pjOther = array_slice($t['budget_parts'], 1, null, true); ?>
                <?= evs_stat_card('fa-coins', 'amber', 'Total budget' . ($pjOther ? ' (+ ' . implode(', ', array_map(static fn($c, $v) => $c . ' ' . number_format($v), array_keys($pjOther), $pjOther)) . ')' : ''), number_format((float)($t['budget_parts'][$pjCur] ?? 0)), '', $pjCur) ?>
                <?= evs_stat_card('fa-users', 'purple', 'Participants', number_format($t['participants']), $t['female_pct'] . '% female') ?>
                <?= evs_stat_card('fa-wheelchair', 'teal', 'With a disability', $t['pwd'], $t['pwd_pct'] . '%') ?>
                <?= evs_stat_card('fa-calendar-days', 'slate', 'Events (' . $t['registered'] . ' registrations)', $t['events']) ?>
                <?= evs_stat_card('fa-user-check', 'green', 'Event attendance (' . $t['attended'] . ' attended)', $t['registered'] ? $t['attended_pct'] . '%' : '-') ?>
                <?= evs_stat_card('fa-file-lines', 'red', 'Applications received', $t['applications']) ?>
            </div>

            <h3 class="evs-h">Charts</h3>
            <?php if ($projects): ?>
                <?= evs_charts_html($prs_charts) ?>
                <p class="form-hint">Hover a slice for its figure. A participant in two projects counts once in the gender and disability charts, and once per project in "Participants by project". Budget share uses the most common currency only.</p>
            <?php else: ?>
                <p class="cell-muted">No projects match.</p>
            <?php endif; ?>

            <h3 class="evs-h">Summary per project</h3>
            <div class="table-responsive">
                <table class="table table-stack">
                    <thead><tr><?php foreach ($prs_head as $hd): ?><th scope="col"><?= h($hd) ?></th><?php endforeach; ?></tr></thead>
                    <tbody>
                        <?php foreach ($projects as $p): ?>
                            <tr><?php foreach ($prs_cells($p) as $i => $v): ?><td data-label="<?= h($prs_head[$i]) ?>"><?= $i === 0 ? '<a href="project-details?id=' . (int)$p['project_id'] . '">' . h($v) . '</a>' : h($v) ?></td><?php endforeach; ?></tr>
                        <?php endforeach; ?>
                        <?php if (count($projects) > 1): ?>
                            <tr class="evs-total"><?php foreach ($prs_total_cells as $i => $v): ?><td data-label="<?= h($prs_head[$i]) ?>"><?= h($v) ?></td><?php endforeach; ?></tr>
                        <?php endif; ?>
                        <?php if (!$projects): ?><tr><td colspan="12" class="cell-muted">No projects match.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php else: ?>

    <!-- -- Projects Table ----------------------------------------------- -->
    <div class="panel">
        <div class="panel-head">
            <h3><i class="fas fa-table" style="color:var(--brand-500);margin-right:8px;"></i>Project List</h3>
            <span class="badge <?= $stats['total'] > 0 ? 'badge-available' : 'badge-pending' ?>">
                <?= $stats['total'] ?> project<?= $stats['total'] !== 1 ? 's' : '' ?>
            </span>
        </div>

        <?php $canBulkDelete = ims_allowed('projects.delete', ['Administrator'], 'Delete projects'); ?>
        <div class="table-responsive">
            <table class="table"<?php if ($canBulkDelete): ?> data-bulk-delete="includes/projects-process.php" data-bulk-delete-fields='{"project_id":"{id}","delete_project":""}' data-bulk-delete-label="project|projects"<?php endif; ?>>
                <thead>
                    <tr>
                        <th>Project</th>
                        <th>Donor</th>
                        <th>Duration</th>
                        <th>Budget</th>
                        <th class="text-center">Participants</th>
                        <th class="text-center">Indicators</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($projects)): ?>
                        <tr>
                            <td colspan="8">
                                <div class="empty-state">
                                    <i class="fas fa-folder-open" aria-hidden="true"></i>
                                    <p>No projects found. Try adjusting your filters.</p>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($projects as $p): ?>
                            <tr<?= $canBulkDelete ? ' data-row-id="' . (int)$p['project_id'] . '"' : '' ?>>
                                <!-- Project name + code -->
                                <td>
                                    <div class="project-name-cell">
                                        <span class="name"><?= h($p['project_name']) ?></span>
                                        <span class="project-code"><?= h($p['project_code']) ?></span>
                                    </div>
                                </td>

                                <!-- Donor -->
                                <td>
                                    <div class="donor-chip">
                                        <i class="fas fa-building"></i>
                                        <?= h($p['donor_name'] ?? 'N/A') ?>
                                    </div>
                                </td>

                                <!-- Duration -->
                                <td>
                                    <div class="duration-cell">
                                        <span class="range">
                                            <?= date('M Y', strtotime($p['start_date'])) ?>
                                            &rarr;
                                            <?= date('M Y', strtotime($p['end_date'])) ?>
                                        </span>
                                    </div>
                                </td>

                                <!-- Budget -->
                                <td>
                                    <div class="budget-cell">
                                        <?= format_currency($p['budget']) ?>
                                        <span class="currency"><?= h($p['currency'] ?? '') ?></span>
                                    </div>
                                </td>

                                <!-- Participants -->
                                <td class="text-center">
                                    <span class="count-badge participants"><?= (int)$p['beneficiary_count'] ?></span>
                                </td>

                                <!-- Indicators -->
                                <td class="text-center">
                                    <span class="count-badge indicators"><?= (int)$p['indicator_count'] ?></span>
                                </td>

                                <!-- Status -->
                                <td>
                                    <span class="<?= $status_badge[$p['status']] ?? 'badge badge-returned' ?>">
                                        <?= h($p['status']) ?>
                                    </span>
                                </td>

                                <!-- Actions -->
                                <td>
                                    <div class="actions">
                                        <a href="project-details?id=<?= (int)$p['project_id'] ?>"
                                           class="btn btn-sm btn-soft" title="View details">
                                            <i class="fas fa-eye"></i>
                                        </a>
                                        <a href="?edit=<?= (int)$p['project_id'] ?>"
                                           class="btn btn-sm btn-secondary" title="Edit">
                                            <i class="fas fa-edit"></i>
                                        </a>
                                        <?php if (ims_allowed('projects.delete', ['Administrator'], 'Delete projects')): ?>
                                            <button
                                                class="btn btn-sm btn-danger"
                                                title="Delete"
                                                onclick="openDeleteModal(<?= (int)$p['project_id'] ?>, <?= h(json_encode((string)$p['project_name'])) ?>)">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div><!-- /.table-responsive -->
    </div><!-- /.panel -->
    <?php endif; ?>

</div><!-- /.page-stack -->


<!-- ------------------------------------------------------------------
     ADD PROJECT MODAL
     ------------------------------------------------------------------ -->
<div class="modal" id="addProjectModal">
    <div class="modal-card">
        <div class="modal-head">
            <h3><i class="fas fa-plus-circle" style="color:var(--brand-500);margin-right:8px;"></i>Add New Project</h3>
            <button class="modal-close" onclick="closeModal('addProjectModal')" aria-label="Close">&times;</button>
        </div>
        <div class="modal-body">
            <form method="POST" action="includes/projects-process.php" enctype="multipart/form-data">

                <div class="modal-section-label">Identity</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="project_code">
                            Project Code <span class="required-mark">*</span>
                        </label>
                        <input type="text" id="project_code" name="project_code" class="form-control" placeholder="e.g. PRJ-2024-01" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="project_name">
                            Project Name <span class="required-mark">*</span>
                        </label>
                        <input type="text" id="project_name" name="project_name" class="form-control" required>
                    </div>
                </div>

                <div class="modal-section-label">Linkage &amp; Status</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="donor_id">
                            Donor <span class="required-mark">*</span>
                        </label>
                        <select id="donor_id" name="donor_id" class="form-control" required>
                            <option value="">Select Donor </option>
                            <?php foreach ($donors as $d): ?>
                                <option value="<?= (int)$d['donor_id'] ?>"><?= h($d['donor_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="status">
                            Status <span class="required-mark">*</span>
                        </label>
                        <select id="status" name="status" class="form-control" required>
                            <option value="Pending">Pending</option>
                            <option value="Ongoing" selected>Ongoing</option>
                            <option value="Completed">Completed</option>
                            <option value="Cancelled">Cancelled</option>
                        </select>
                    </div>
                </div>

                <div class="modal-section-label">Timeline</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="start_date">
                            Start Date <span class="required-mark">*</span>
                        </label>
                        <input type="date" id="start_date" name="start_date" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="end_date">
                            End Date <span class="required-mark">*</span>
                        </label>
                        <input type="date" id="end_date" name="end_date" class="form-control" required>
                    </div>
                </div>

                <div class="modal-section-label">Budget</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="budget">
                            Amount <span class="required-mark">*</span>
                        </label>
                        <input type="number" id="budget" name="budget" class="form-control" step="0.01" min="0" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="currency">
                            Currency <span class="required-mark">*</span>
                        </label>
                        <select id="currency" name="currency" class="form-control" required>
                            <option value="UGX" selected>UGX - Ugandan Shilling</option>
                            <option value="USD">USD - US Dollar</option>
                            <option value="EUR">EUR - Euro</option>
                            <option value="GBP">GBP - British Pound</option>
                        </select>
                    </div>
                </div>

                <div class="modal-section-label">Details</div>
                <div class="form-group full pj-field-gap">
                    <label class="form-label" for="objectives">Objectives</label>
                    <textarea id="objectives" name="objectives" class="form-control" placeholder="Key objectives of this project..."></textarea>
                </div>
                <div class="form-group full">
                    <label class="form-label" for="description">Description</label>
                    <textarea id="description" name="description" class="form-control" placeholder="Optional background or context..."></textarea>
                </div>

                <?php $plFormId = 'addProject'; $plAssigned = []; $plLabel = 'project'; include __DIR__ . '/includes/partner-assign-fields.php'; ?>

                <div class="modal-actions">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('addProjectModal')">Cancel</button>
                    <button type="submit" name="add_project" class="btn btn-primary">
                        <i class="fas fa-save"></i> Add Project
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>


<!-- ------------------------------------------------------------------
     EDIT PROJECT MODAL
     ------------------------------------------------------------------ -->
<div class="modal" id="editProjectModal">
    <div class="modal-card">
        <div class="modal-head">
            <h3><i class="fas fa-edit" style="color:var(--brand-500);margin-right:8px;"></i>Edit Project</h3>
            <button class="modal-close" onclick="closeModal('editProjectModal')" aria-label="Close">&times;</button>
        </div>
        <div class="modal-body">
            <?php if ($edit_project): ?>
                <form method="POST" action="includes/projects-process.php" enctype="multipart/form-data">
                    <input type="hidden" name="project_id" value="<?= (int)$edit_project['project_id'] ?>">

                    <div class="modal-section-label">Identity</div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label class="form-label" for="e_code">Project Code <span class="required-mark">*</span></label>
                            <input type="text" id="e_code" name="project_code" class="form-control"
                                   value="<?= h($edit_project['project_code']) ?>" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="e_name">Project Name <span class="required-mark">*</span></label>
                            <input type="text" id="e_name" name="project_name" class="form-control"
                                   value="<?= h($edit_project['project_name']) ?>" required>
                        </div>
                    </div>

                    <div class="modal-section-label">Linkage &amp; Status</div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label class="form-label" for="e_donor">Donor <span class="required-mark">*</span></label>
                            <select id="e_donor" name="donor_id" class="form-control" required>
                                <option value="">- Select Donor -</option>
                                <?php foreach ($donors as $d): ?>
                                    <option value="<?= (int)$d['donor_id'] ?>"
                                            <?= (int)$edit_project['donor_id'] === (int)$d['donor_id'] ? 'selected' : '' ?>>
                                        <?= h($d['donor_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="e_status">Status <span class="required-mark">*</span></label>
                            <select id="e_status" name="status" class="form-control" required>
                                <?php foreach (['Pending','Ongoing','Completed','Cancelled'] as $s): ?>
                                    <option value="<?= $s ?>" <?= $edit_project['status'] === $s ? 'selected' : '' ?>><?= $s ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="modal-section-label">Timeline</div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label class="form-label" for="e_start">Start Date <span class="required-mark">*</span></label>
                            <input type="date" id="e_start" name="start_date" class="form-control"
                                   value="<?= h($edit_project['start_date']) ?>" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="e_end">End Date <span class="required-mark">*</span></label>
                            <input type="date" id="e_end" name="end_date" class="form-control"
                                   value="<?= h($edit_project['end_date']) ?>" required>
                        </div>
                    </div>

                    <div class="modal-section-label">Budget</div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label class="form-label" for="e_budget">Amount <span class="required-mark">*</span></label>
                            <input type="number" id="e_budget" name="budget" class="form-control" step="0.01" min="0"
                                   value="<?= h($edit_project['budget']) ?>" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="e_currency">Currency <span class="required-mark">*</span></label>
                            <select id="e_currency" name="currency" class="form-control" required>
                                <?php foreach (['UGX'=>'Ugandan Shilling','USD'=>'US Dollar','EUR'=>'Euro','GBP'=>'British Pound'] as $code => $label): ?>
                                    <option value="<?= $code ?>" <?= ($edit_project['currency'] ?? '') === $code ? 'selected' : '' ?>>
                                        <?= $code ?> - <?= $label ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="modal-section-label">Details</div>
                    <div class="form-group full pj-field-gap">
                        <label class="form-label" for="e_obj">Objectives</label>
                        <textarea id="e_obj" name="objectives" class="form-control"><?= h($edit_project['objectives'] ?? '') ?></textarea>
                    </div>
                    <div class="form-group full">
                        <label class="form-label" for="e_desc">Description</label>
                        <textarea id="e_desc" name="description" class="form-control"><?= h($edit_project['description'] ?? '') ?></textarea>
                    </div>

                    <?php $plFormId = 'editProject'; $plAssigned = $plEditAssigned; $plLabel = 'project'; include __DIR__ . '/includes/partner-assign-fields.php'; ?>

                    <div class="modal-actions">
                        <button type="button" class="btn btn-secondary" onclick="closeModal('editProjectModal')">Cancel</button>
                        <button type="submit" name="edit_project" class="btn btn-primary">
                            <i class="fas fa-save"></i> Update Project
                        </button>
                    </div>
                </form>
            <?php else: ?>
                <p class="note pj-note">No project selected for editing.</p>
            <?php endif; ?>
        </div>
    </div>
</div>


<!-- ------------------------------------------------------------------
     DELETE CONFIRMATION MODAL
     ------------------------------------------------------------------ -->
<div class="modal" id="deleteModal">
    <div class="modal-card modal-sm">
        <div class="modal-head">
            <h3><i class="fas fa-trash" style="color:var(--red-fg);margin-right:8px;"></i>Delete Project</h3>
            <button class="modal-close" onclick="closeModal('deleteModal')" aria-label="Close">&times;</button>
        </div>
        <div class="modal-body">
            <form method="POST" action="includes/projects-process.php">
                <input type="hidden" name="project_id" id="deleteProjectId">

                <div class="alert alert-danger">
                    <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                    <p>
                        You are about to permanently delete
                        <strong id="deleteProjectName"></strong>.
                        This action cannot be undone.
                    </p>
                </div>

                <div class="alert alert-warning">
                    <i class="fas fa-info-circle" aria-hidden="true"></i>
                    <span>The project must have no linked participants or indicators before it can be deleted.</span>
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('deleteModal')">Cancel</button>
                    <button type="submit" name="delete_project" class="btn btn-danger">
                        <i class="fas fa-trash"></i> Yes, Delete
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>


<!-- -- Modal JS --------------------------------------------------------- -->
<script>
(function () {
    'use strict';

    window.openModal = function (id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.add('show');
        document.body.style.overflow = 'hidden';
    };

    window.closeModal = function (id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.remove('show');
        document.body.style.overflow = '';
    };

    /* Backdrop click closes modal */
    document.querySelectorAll('.modal').forEach(function (m) {
        m.addEventListener('click', function (e) {
            if (e.target === m) window.closeModal(m.id);
        });
    });

    /* Escape key */
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        document.querySelectorAll('.modal.show').forEach(function (m) {
            window.closeModal(m.id);
        });
    });

    /* Delete modal helper */
    window.openDeleteModal = function (id, name) {
        document.getElementById('deleteProjectId').value = id;
        document.getElementById('deleteProjectName').textContent = '"' + name + '"';
        window.openModal('deleteModal');
    };

    /* Auto-open edit modal when ?edit= is present */
    <?php if ($edit_project): ?>
    document.addEventListener('DOMContentLoaded', function () {
        window.openModal('editProjectModal');
    });
    <?php endif; ?>
})();
</script>

<?php include 'includes/footer.php'; ?>