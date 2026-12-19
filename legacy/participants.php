<?php
ob_start(); // lets the summary export drop the page header (see SUMMARY below)
$page_title = 'Participants Management';
include 'includes/header.php';

check_role(['Administrator', 'Programs Lead', 'MEAL Lead', 'Project Officer']);

// Everyone who has sent an application is a participant: add any new ones now.
require_once __DIR__ . '/includes/applicant-participants.php';
require_once __DIR__ . '/includes/participant-import.php';
$has_company = pti_company_ready($conn);
$applicant_sync = apt_sync($conn);
apt_fill_companies($conn);
$has_applicants = apt_ensure_schema($conn);

// The Project / Program filter sends scope=project-3 or scope=program-2; links
// from other pages use project=3 or program=2.
if (isset($_GET['scope'])) {
    unset($_GET['project'], $_GET['program']);
    if (is_string($_GET['scope']) && preg_match('/^(project|program)-(\d+)$/', $_GET['scope'], $scope_match)) {
        $_GET[$scope_match[1]] = $scope_match[2];
    }
}

// Check if filtering by project or program
$filter_project_id = isset($_GET['project']) ? intval($_GET['project']) : 0;
$filter_program_id = isset($_GET['program']) ? intval($_GET['program']) : 0;
$project_info = null;
$program_info = null;
$context_type = null;

if ($filter_project_id) {
    $project_result = $conn->query("SELECT project_id, project_name, project_code FROM projects WHERE project_id = $filter_project_id");
    if ($project_result->num_rows > 0) {
        $project_info = $project_result->fetch_assoc();
        $context_type = 'project';
        $page_title = 'Participants for ' . $project_info['project_code'];
    } else {
        send_notification($_SESSION['user_id'], 'Project not found', 'danger');
        header("Location: participants");
        exit();
    }
} elseif ($filter_program_id) {
    $program_result = $conn->query("SELECT id, program_name, program_code FROM programs WHERE id = $filter_program_id");
    if ($program_result->num_rows > 0) {
        $program_info = $program_result->fetch_assoc();
        $context_type = 'program';
        $page_title = 'Participants for ' . $program_info['program_code'];
    } else {
        send_notification($_SESSION['user_id'], 'Program not found', 'danger');
        header("Location: participants");
        exit();
    }
}

// Fetch all projects for dropdown
$projects = [];
$projects_result = $conn->query("SELECT project_id, project_name, project_code FROM projects ORDER BY project_name ASC");
while ($row = $projects_result->fetch_assoc()) {
    $projects[] = $row;
}

// Fetch all programs for dropdown
$programs = [];
$programs_result = $conn->query("SELECT id, program_name, program_code FROM programs ORDER BY program_name ASC");
while ($row = $programs_result->fetch_assoc()) {
    $programs[] = $row;
}

// Get beneficiary for editing
$edit_beneficiary = null;
$edit_linked_projects = [];
$edit_linked_programs = [];
if (isset($_GET['edit'])) {
    $beneficiary_id = intval($_GET['edit']);
    $result = $conn->query("SELECT * FROM beneficiaries WHERE beneficiary_id = $beneficiary_id");
    $edit_beneficiary = $result->fetch_assoc();
    if ($edit_beneficiary) {
        // Applicants may have details missing: show blanks.
        $edit_beneficiary = array_map(static fn($v) => $v ?? '', $edit_beneficiary);
    }
    
    // Get linked projects
    $linked_projects_result = $conn->query("SELECT project_id FROM project_beneficiaries WHERE beneficiary_id = $beneficiary_id");
    while ($row = $linked_projects_result->fetch_assoc()) {
        $edit_linked_projects[] = $row['project_id'];
    }
    
    // Get linked programs
    $linked_programs_result = $conn->query("SELECT program_id FROM programs_beneficiaries WHERE beneficiary_id = $beneficiary_id");
    while ($row = $linked_programs_result->fetch_assoc()) {
        $edit_linked_programs[] = $row['program_id'];
    }
}

// Fetch beneficiaries with filters
$where = "1=1";
$filter_gender = isset($_GET['gender']) ? sanitize_input($_GET['gender']) : '';
$filter_district = isset($_GET['district']) ? sanitize_input($_GET['district']) : '';
$search = isset($_GET['search']) ? sanitize_input($_GET['search']) : '';
$in_scope = $filter_project_id || $filter_program_id;
$filter_source = in_array($_GET['source'] ?? '', $in_scope ? ['applicants', 'other', 'registered'] : ['applicants', 'other'], true) ? $_GET['source'] : '';

// Opportunities people applied to, and those of the chosen project or program
$opportunities = $has_applicants ? apt_opportunities($conn) : [];
$filter_opportunity_id = isset($opportunities[(int)($_GET['opportunity'] ?? 0)]) ? (int)$_GET['opportunity'] : 0;
$scope_opportunities = array_filter(
    $opportunities,
    static fn(array $o): bool => $filter_project_id ? $o['project_id'] === $filter_project_id : $o['program_id'] === $filter_program_id
);

if ($in_scope) {
    // In the project or program, or applied to one of its opportunities.
    $registered = $filter_project_id
        ? "b.beneficiary_id IN (SELECT beneficiary_id FROM project_beneficiaries WHERE project_id = $filter_project_id)"
        : "b.beneficiary_id IN (SELECT beneficiary_id FROM programs_beneficiaries WHERE program_id = $filter_program_id)";
    $applied = apt_applied_sql(array_keys($scope_opportunities));
    $where .= ' AND ' . match ($filter_source) {
        'registered' => $registered,
        'applicants' => $applied,
        'other' => "$registered AND NOT ($applied)",
        default => "($registered OR $applied)",
    };
} elseif ($filter_source && $has_applicants) {
    $where .= ' AND ' . ($filter_source === 'other' ? 'NOT ' : '') . 'EXISTS (SELECT 1 FROM applicant_participants ap WHERE ap.beneficiary_id = b.beneficiary_id)';
}
if ($filter_opportunity_id) {
    $where .= ' AND ' . apt_applied_sql([$filter_opportunity_id]);
}
if ($filter_gender === 'none') {
    $where .= " AND (b.gender IS NULL OR b.gender = '')";
} elseif ($filter_gender) {
    $where .= " AND b.gender = '" . $conn->real_escape_string($filter_gender) . "'";
}
if ($filter_district) {
    $where .= " AND b.district = '" . $conn->real_escape_string($filter_district) . "'";
}
if ($search) {
    $search_like = $conn->real_escape_string(addcslashes($search, '%_'));
    $where .= " AND (b.first_name LIKE '%$search_like%' OR b.last_name LIKE '%$search_like%' OR b.phone LIKE '%$search_like%' OR b.email LIKE '%$search_like%'" . ($has_company ? " OR b.company LIKE '%$search_like%'" : '') . ')';
}

$beneficiaries = [];
$query = "SELECT b.*
    FROM beneficiaries b 
    WHERE $where
    ORDER BY b.created_at DESC";
$result = $conn->query($query);
while ($row = $result->fetch_assoc()) {
    $beneficiaries[] = $row;
}

// Projects and programs by id, and what each participant is in or applied to
$memberships = apt_memberships($conn, $has_applicants);
$project_names = [];
foreach ($projects as $p) {
    $project_names[(int)$p['project_id']] = ['code' => (string)($p['project_code'] ?: $p['project_name']), 'name' => (string)$p['project_name']];
}
$program_names = [];
foreach ($programs as $p) {
    $program_names[(int)$p['id']] = ['code' => (string)($p['program_code'] ?: $p['program_name']), 'name' => (string)$p['program_name']];
}

/** Badges for the Programs / Projects column: those they are in, then those only applied to. */
$membership_badges = static function (int $id, string $kind, string $opportunity_key, array $names) use ($memberships, $opportunities): string {
    $in = $memberships[$kind][$id] ?? [];
    $applied = [];
    foreach ($memberships['opportunities'][$id] ?? [] as $opportunity_id) {
        $applied[] = $opportunities[$opportunity_id][$opportunity_key] ?? 0;
    }
    $html = [];
    foreach (array_unique($in) as $target) {
        if (isset($names[$target])) {
            $html[] = '<span class="badge badge-info" title="' . htmlspecialchars($names[$target]['name']) . '">' . htmlspecialchars($names[$target]['code']) . '</span>';
        }
    }
    foreach (array_diff(array_unique($applied), $in) as $target) {
        if (isset($names[$target])) {
            $html[] = '<span class="badge badge-secondary" title="Applied to: ' . htmlspecialchars($names[$target]['name']) . '">' . htmlspecialchars($names[$target]['code']) . ' (applied)</span>';
        }
    }

    return $html ? '<div class="pt-tags">' . implode(' ', $html) . '</div>' : '-';
};

// Get distinct districts for filter
$districts = [];
$result = $conn->query("SELECT DISTINCT district FROM beneficiaries WHERE district IS NOT NULL AND district != '' ORDER BY district");
while ($row = $result->fetch_assoc()) {
    $districts[] = $row['district'];
}

// Statistics
$stats = [
    'total' => count($beneficiaries),
    'male' => count(array_filter($beneficiaries, function($b) { return $b['gender'] == 'Male'; })),
    'female' => count(array_filter($beneficiaries, function($b) { return $b['gender'] == 'Female'; })),
    'pwd' => count(array_filter($beneficiaries, function($b) { return $b['is_pwd'] == 1; }))
];

// Uganda districts
$uganda_districts = ['Abim', 'Adjumani', 'Agago', 'Alebtong', 'Amolatar', 'Amudat', 'Amuria', 'Amuru', 'Apac', 'Arua', 'Budaka', 'Bududa', 'Bugiri', 'Buhweju', 'Buikwe', 'Bukedea', 'Bukomansimbi', 'Bukwo', 'Bulambuli', 'Buliisa', 'Bundibugyo', 'Bunyangabu', 'Bushenyi', 'Busia', 'Butaleja', 'Butambala', 'Butebo', 'Buvuma', 'Buyende', 'Dokolo', 'Gomba', 'Gulu', 'Hoima', 'Ibanda', 'Iganga', 'Isingiro', 'Jinja', 'Kaabong', 'Kabale', 'Kabarole', 'Kaberamaido', 'Kagadi', 'Kakumiro', 'Kalangala', 'Kaliro', 'Kalungu', 'Kampala', 'Kamuli', 'Kamwenge', 'Kanungu', 'Kapchorwa', 'Kasese', 'Katakwi', 'Kayunga', 'Kibaale', 'Kiboga', 'Kibuku', 'Kiruhura', 'Kiryandongo', 'Kisoro', 'Kitgum', 'Koboko', 'Kole', 'Kotido', 'Kumi', 'Kween', 'Kyankwanzi', 'Kyegegwa', 'Kyenjojo', 'Kyotera', 'Lamwo', 'Lira', 'Luuka', 'Luwero', 'Lwengo', 'Lyantonde', 'Manafwa', 'Maracha', 'Masaka', 'Masindi', 'Mayuge', 'Mbale', 'Mbarara', 'Mitooma', 'Mityana', 'Moroto', 'Moyo', 'Mpigi', 'Mubende', 'Mukono', 'Nakapiripirit', 'Nakaseke', 'Nakasongola', 'Namayingo', 'Namisindwa', 'Namutumba', 'Napak', 'Nebbi', 'Ngora', 'Ntoroko', 'Ntungamo', 'Nwoya', 'Omoro', 'Otuke', 'Oyam', 'Pader', 'Pakwach', 'Pallisa', 'Rakai', 'Rubanda', 'Rubirizi', 'Rukiga', 'Rukungiri', 'Sembabule', 'Serere', 'Sheema', 'Sironko', 'Soroti', 'Tororo', 'Wakiso', 'Yumbe', 'Zombo'];

// Build context query string for navigation
$context_query = '';
if ($project_info) {
    $context_query = "project=$filter_project_id";
} elseif ($program_info) {
    $context_query = "program=$filter_program_id";
}

/*
| SUMMARY (?view=summary): registrations per day or month, rates and pie
| charts for the participants matching the filters above
| (includes/participant-summary.php). Export: ?export=summary&format=pdf|csv.
*/
require_once __DIR__ . '/includes/participant-summary.php';
$pt_view = ($_GET['view'] ?? '') === 'summary' ? 'summary' : 'list';
$pts_per = ($_GET['per'] ?? '') === 'month' ? 'month' : 'day';
$pts_applied = array_fill_keys(array_keys($memberships['opportunities'] ?? []), true);
$pts_events = pts_event_status($conn);
$pts_periods = pts_periods($beneficiaries, $pts_per);
$pts_period = in_array((string)($_GET['period'] ?? ''), $pts_periods, true) ? (string)$_GET['period'] : '';
$pts_people = $pts_period === '' ? $beneficiaries : array_values(array_filter($beneficiaries, static fn($x) => pts_period($x, $pts_per) === $pts_period));
$pts_totals = pts_figures($pts_people, $pts_applied, $pts_events);
$pts_rows = pts_period_rows($beneficiaries, $pts_period === '' ? $pts_periods : [$pts_period], $pts_per, $pts_applied, $pts_events);
$pts_charts = pts_charts($pts_people, $pts_applied, $pts_events);
$pts_scope = $pts_period === '' ? ($pts_per === 'month' ? 'All months' : 'All days') : pts_period_label($pts_period);
$pts_keep = array_filter([
    'search' => $search, 'project' => $filter_project_id ?: '', 'program' => $filter_program_id ?: '', 'source' => $filter_source,
    'opportunity' => $filter_opportunity_id ?: '', 'gender' => $filter_gender, 'district' => $filter_district,
], static fn($v) => $v !== '' && $v !== null);
$pts_url = static fn(array $extra): string => 'participants?' . http_build_query($pts_keep + ['view' => 'summary', 'per' => $pts_per] + array_filter(['period' => $pts_period]) + $extra);
$pts_filters = [];
if ($project_info) $pts_filters[] = 'Project: ' . $project_info['project_name'];
if ($program_info) $pts_filters[] = 'Program: ' . $program_info['program_name'];
if ($filter_source !== '') $pts_filters[] = 'Source: ' . $filter_source;
if ($filter_opportunity_id) $pts_filters[] = 'Applied to: ' . (string)($opportunities[$filter_opportunity_id]['title'] ?? ('#' . $filter_opportunity_id));
if ($filter_gender !== '') $pts_filters[] = 'Gender: ' . ($filter_gender === 'none' ? 'Not stated' : $filter_gender);
if ($filter_district !== '') $pts_filters[] = 'District: ' . $filter_district;
if ($search !== '') $pts_filters[] = 'Search: "' . $search . '"';
$pts_head = ['Registered', 'Female', 'Male', 'Female %', 'PWD', 'Youth 18-35', 'Average age', 'Applied', 'Attended an event', 'Attended %'];
$pts_cells = static fn(array $r): array => [$r['total'], $r['female'], $r['male'], $r['female_pct'] . '%', $r['pwd'], $r['youth'], $r['avg_age'] ?? '-', $r['applied'], $r['attended'], $r['attended_pct'] . '%'];

if (($_GET['export'] ?? '') === 'summary') {
    while (ob_get_level() > 0) ob_end_clean();
    $pts_file = 'participants-summary-' . ($pts_period !== '' ? $pts_period : ($pts_per === 'month' ? 'all-months' : 'all-days'));
    log_action($_SESSION['user_id'], 'Export Data', 'beneficiaries', null, 'Participant summary ' . strtoupper((string)($_GET['format'] ?? 'pdf')) . ' · ' . $pts_scope);
    if (($_GET['format'] ?? '') === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=' . $pts_file . '.csv');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        ims_fputcsv($out, ['Participants - Summary']);
        ims_fputcsv($out, [$pts_per === 'month' ? 'Months' : 'Days', $pts_scope]);
        if ($pts_filters) ims_fputcsv($out, ['Filters', implode(', ', $pts_filters)]);
        ims_fputcsv($out, []);
        ims_fputcsv($out, array_merge([$pts_per === 'month' ? 'Month' : 'Day'], $pts_head));
        foreach ($pts_rows as $period => $r) ims_fputcsv($out, array_merge([$period], $pts_cells($r)));
        if (count($pts_rows) > 1) ims_fputcsv($out, array_merge(['Total'], $pts_cells($pts_totals)));
        foreach ($pts_charts as $title => $c) {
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
    $esc = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $rowsHtml = '';
    foreach ($pts_rows as $period => $r) {
        $rowsHtml .= '<tr><td>' . $esc(pts_period_label($period)) . '</td>' . implode('', array_map(static fn($v) => '<td>' . $esc($v) . '</td>', $pts_cells($r))) . '</tr>';
    }
    if (count($pts_rows) > 1) {
        $rowsHtml .= '<tr class="tot"><td>Total</td>' . implode('', array_map(static fn($v) => '<td>' . $esc($v) . '</td>', $pts_cells($pts_totals))) . '</tr>';
    }
    if ($rowsHtml === '') {
        $rowsHtml = '<tr><td colspan="11" style="text-align:center;color:#777">No participants.</td></tr>';
    }
    $stat = static fn(string $label, $value): string => '<td><strong>' . $esc($value) . '</strong><br>' . $esc($label) . '</td>';
    $t = $pts_totals;
    $html = '<!doctype html><html><head><meta charset="utf-8"><style>
        @page { margin: 70px 28px 40px 28px; }
        body{font-family:"DejaVu Sans",Arial,sans-serif;font-size:9.5px;color:#222}
        h1{font-size:16px;margin:0 0 2px} h2{font-size:12px;margin:14px 0 6px} .muted{color:#666}
        table.days,table.stats{width:100%;border-collapse:collapse} table.days th,table.days td,table.stats td{border:1px solid #ddd;padding:4px 5px;text-align:left}
        table.days th{background:#f2f2f2} table.stats td{text-align:center} table.stats strong{font-size:14px} tr.tot td{font-weight:bold;background:#fafafa}
        tr{page-break-inside:avoid} table.days thead{display:table-header-group}
        ' . evs_pdf_chart_css() . '
        .footer{margin-top:10px;font-size:8.5px;color:#777;text-align:right}
    </style></head><body>
        <h1>Participants' . ($project_info ? ': ' . $esc($project_info['project_name']) : ($program_info ? ': ' . $esc($program_info['program_name']) : '')) . '</h1>
        <div class="muted">Participant summary &middot; ' . $esc($pts_scope) . ($pts_filters ? ' &middot; ' . $esc(implode(', ', $pts_filters)) : '') . '</div>
        <h2>Overview</h2>
        <table class="stats"><tr>' . $stat('Participants', $t['total']) . $stat('Female', $t['female'] . ' (' . $t['female_pct'] . '%)') . $stat('With a disability', $t['pwd'] . ' (' . $t['pwd_pct'] . '%)')
            . $stat('Youth 18-35', $t['youth'] . ' (' . $t['youth_pct'] . '%)') . $stat('Average age', $t['avg_age'] ?? '-') . $stat('Attended an event', $t['attended_pct'] . '%') . '</tr></table>
        <h2>Charts</h2>
        ' . evs_pdf_charts($pts_charts, 3) . '
        <h2>Summary per ' . ($pts_per === 'month' ? 'month' : 'day') . ' of registration</h2>
        <table class="days"><thead><tr><th>' . ($pts_per === 'month' ? 'Month' : 'Day') . '</th>' . implode('', array_map(static fn($h) => '<th>' . $esc($h) . '</th>', $pts_head)) . '</tr></thead><tbody>' . $rowsHtml . '</tbody></table>
        <div class="footer">' . $esc(ims_brand_name()) . ' &middot; Generated ' . $esc(date('j M Y, H:i')) . '</div>
    </body></html>';
    $pdf = new \Dompdf\Dompdf();
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('A4', 'portrait');
    $pdf->render();
    ims_brand_pdf($pdf, pl_pdf_logos($conn, $filter_project_id, $filter_program_id));
    $pdf->stream($pts_file . '.pdf', ['Attachment' => ($_GET['preview'] ?? '') !== '1']);
    exit();
}
?>

<!-- Page header -->
<div class="page-stack">

<div class="page-hero">
    <div>
        <?php if ($project_info || $program_info): ?>
            <h1>
                <i class="fas <?php echo $program_info ? 'fa-sitemap' : 'fa-project-diagram'; ?>" aria-hidden="true"></i>
                <?php echo htmlspecialchars($project_info ? $project_info['project_code'] : $program_info['program_code']); ?> Participants
            </h1>
            <p>
                <?php echo $program_info ? 'Program' : 'Project'; ?>:
                <?php echo htmlspecialchars($project_info ? $project_info['project_name'] : $program_info['program_name']); ?>
            </p>
        <?php else: ?>
            <h1><i class="fas fa-users" aria-hidden="true"></i> Participants</h1>
            <p>Register, import and manage participants across programs and projects. Everyone who sends an application is added here automatically.</p>
        <?php endif; ?>
    </div>
    <div class="hero-actions">
        <?php if ($project_info): ?>
            <a href="project-details?id=<?php echo $filter_project_id; ?>" class="btn">
                <i class="fas fa-arrow-left" aria-hidden="true"></i> Back to Project
            </a>
        <?php elseif ($program_info): ?>
            <a href="program-details?id=<?php echo $filter_program_id; ?>" class="btn">
                <i class="fas fa-arrow-left" aria-hidden="true"></i> Back to Program
            </a>
        <?php endif; ?>
        <?php if ($project_info || $program_info): ?>
            <a href="participants" class="btn">
                <i class="fas fa-users" aria-hidden="true"></i> View All Participants
            </a>
        <?php endif; ?>
        <button type="button" onclick="window.location.href='download-participants-template<?php echo $context_query ? "?$context_query" : ""; ?>'" class="btn">
            <i class="fas fa-download" aria-hidden="true"></i> Download Template
        </button>
        <button type="button" onclick="openModal('uploadCsvModal')" class="btn">
            <i class="fas fa-upload" aria-hidden="true"></i> Upload CSV
        </button>
        <button type="button" onclick="exportToCSV('beneficiariesTable', 'participants')" class="btn">
            <i class="fas fa-file-export" aria-hidden="true"></i> Export
        </button>
        <button type="button" onclick="openModal('addBeneficiaryModal')" class="btn btn-primary">
            <i class="fas fa-user-plus" aria-hidden="true"></i> Add Participant
        </button>
    </div>
</div>

<?php if ($applicant_sync['failed'] > 0): ?>
<div class="alert alert-warning"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> <span>Some applicants could not be added to this list. The reason is in the server error log.</span></div>
<?php endif; ?>

<!-- Statistics -->
<?php
$malePct   = $stats['total'] > 0 ? round(($stats['male'] / $stats['total']) * 100, 1) : 0;
$femalePct = $stats['total'] > 0 ? round(($stats['female'] / $stats['total']) * 100, 1) : 0;
?>
<div class="stats-grid reports-stats">
    <div class="stat-card">
        <div class="stat-icon bg-blue"><i class="fas fa-users" aria-hidden="true"></i></div>
        <div class="stat-info">
            <div class="stat-label"><?php echo ($project_info || $program_info) ? 'Participants' : 'Total Participants'; ?></div>
            <div class="stat-value"><?php echo number_format((int)$stats['total']); ?></div>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-icon bg-green"><i class="fas fa-male" aria-hidden="true"></i></div>
        <div class="stat-info">
            <div class="stat-label">Male</div>
            <div class="stat-value"><?php echo number_format((int)$stats['male']); ?><span class="stat-sub"><?php echo $malePct; ?>%</span></div>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-icon bg-purple"><i class="fas fa-female" aria-hidden="true"></i></div>
        <div class="stat-info">
            <div class="stat-label">Female</div>
            <div class="stat-value"><?php echo number_format((int)$stats['female']); ?><span class="stat-sub"><?php echo $femalePct; ?>%</span></div>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-icon bg-amber"><i class="fas fa-wheelchair" aria-hidden="true"></i></div>
        <div class="stat-info">
            <div class="stat-label" title="Persons with Disabilities">Persons with Disabilities</div>
            <div class="stat-value"><?php echo number_format((int)$stats['pwd']); ?></div>
        </div>
    </div>
</div>

<?php $pt_tab_url = static fn(string $view): string => 'participants?' . http_build_query($pts_keep + ($view === 'summary' ? ['view' => 'summary'] : [])); ?>
<nav class="tab-nav pt-view-tabs" aria-label="Participants views">
    <a class="tab-btn<?= $pt_view === 'list' ? ' active' : '' ?>" href="<?= htmlspecialchars($pt_tab_url('list')) ?>"<?= $pt_view === 'list' ? ' aria-current="page"' : '' ?>><i class="fas fa-list" aria-hidden="true"></i> Participants <span class="badge"><?= count($beneficiaries) ?></span></a>
    <a class="tab-btn<?= $pt_view === 'summary' ? ' active' : '' ?>" href="<?= htmlspecialchars($pt_tab_url('summary')) ?>"<?= $pt_view === 'summary' ? ' aria-current="page"' : '' ?>><i class="fas fa-chart-pie" aria-hidden="true"></i> Summary</a>
</nav>

<div class="card">
    <div class="card-header">
        <h3><i class="fas <?= $pt_view === 'summary' ? 'fa-chart-pie' : 'fa-users' ?>" aria-hidden="true"></i> <?= $pt_view === 'summary' ? 'Participant summary' : 'Participants Management' ?></h3>
    </div>
    
    <div class="card-body">
        <!-- Filters -->
        <form method="GET" action="" class="filters-bar" role="search" aria-label="Filter participants">
            <?php if ($pt_view === 'summary'): ?><input type="hidden" name="view" value="summary"><input type="hidden" name="per" value="<?= htmlspecialchars($pts_per) ?>"><?php endif; ?>
            <div class="form-group filters-grow">
                <input type="text" name="search" class="form-control" placeholder="Search by name, phone, email or company..." value="<?php echo htmlspecialchars($search); ?>">
            </div>
            
            <div class="form-group">
                <select name="scope" class="form-control pt-filter-wide" aria-label="Project or program">
                    <option value="">All Projects &amp; Programs</option>
                    <?php foreach (['project' => ['Projects', $project_names, $filter_project_id], 'program' => ['Programs', $program_names, $filter_program_id]] as $scope_type => [$scope_label, $scope_names, $scope_id]): ?>
                        <?php if ($scope_names): ?>
                        <optgroup label="<?php echo $scope_label; ?>">
                            <?php foreach ($scope_names as $id => $n): ?>
                                <option value="<?php echo "$scope_type-$id"; ?>" <?php echo $scope_id === $id ? 'selected' : ''; ?>><?php echo htmlspecialchars($n['code'] === $n['name'] ? $n['name'] : $n['code'] . ' - ' . $n['name']); ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </div>

            <?php if ($opportunities): ?>
            <div class="form-group">
                <select name="opportunity" class="form-control pt-filter-wide" aria-label="Opportunity applied to">
                    <option value="">Any Opportunity</option>
                    <?php foreach ($in_scope ? $scope_opportunities + array_intersect_key($opportunities, [$filter_opportunity_id => 1]) : $opportunities as $id => $o):
                        $o_target = $project_names[$o['project_id']] ?? $program_names[$o['program_id']] ?? null; ?>
                        <option value="<?php echo $id; ?>" <?php echo $filter_opportunity_id === $id ? 'selected' : ''; ?>><?php echo htmlspecialchars($o['title'] . ($o_target && !$in_scope ? ' [' . $o_target['code'] . ']' : '') . ' (' . $o['applicants'] . ')'); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>

            <div class="form-group">
                <select name="gender" class="form-control">
                    <option value="">All Genders</option>
                    <option value="Male" <?php echo $filter_gender == 'Male' ? 'selected' : ''; ?>>Male</option>
                    <option value="Female" <?php echo $filter_gender == 'Female' ? 'selected' : ''; ?>>Female</option>
                    <option value="Other" <?php echo $filter_gender == 'Other' ? 'selected' : ''; ?>>Other</option>
                    <option value="none" <?php echo $filter_gender == 'none' ? 'selected' : ''; ?>>Not given</option>
                </select>
            </div>

            <div class="form-group">
                <select name="source" class="form-control" aria-label="Applicants">
                    <option value="">All Participants</option>
                    <?php if ($in_scope): $scope_word = $filter_project_id ? 'project' : 'program'; ?>
                        <option value="registered" <?php echo $filter_source == 'registered' ? 'selected' : ''; ?>>Registered in this <?php echo $scope_word; ?></option>
                        <option value="applicants" <?php echo $filter_source == 'applicants' ? 'selected' : ''; ?>>Applied to this <?php echo $scope_word; ?></option>
                        <option value="other" <?php echo $filter_source == 'other' ? 'selected' : ''; ?>>Registered without applying</option>
                    <?php else: ?>
                        <option value="applicants" <?php echo $filter_source == 'applicants' ? 'selected' : ''; ?>>Applicants</option>
                        <option value="other" <?php echo $filter_source == 'other' ? 'selected' : ''; ?>>Not applicants</option>
                    <?php endif; ?>
                </select>
            </div>
            
            <div class="form-group">
                <select name="district" class="form-control">
                    <option value="">All Districts</option>
                    <?php foreach ($districts as $district): ?>
                        <option value="<?php echo htmlspecialchars($district); ?>" <?php echo $filter_district == $district ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($district); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            
            <div class="filter-actions">
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-filter"></i> Filter
                </button>
                <a href="participants" class="btn btn-secondary">
                    <i class="fas fa-times"></i> Clear
                </a>
            </div>
        </form>

        <?php if ($pt_view === 'summary'): ?>
        <form method="GET" action="participants" class="pt-sum-bar" data-no-autofilter>
            <?php foreach ($pts_keep as $k => $v): ?><input type="hidden" name="<?= htmlspecialchars($k) ?>" value="<?= htmlspecialchars((string)$v) ?>"><?php endforeach; ?>
            <input type="hidden" name="view" value="summary">
            <label class="form-label" for="ptPer">Group by</label>
            <select id="ptPer" name="per" class="form-control" onchange="this.form.period.value='';this.form.submit()">
                <option value="day"<?= $pts_per === 'day' ? ' selected' : '' ?>>Day registered</option>
                <option value="month"<?= $pts_per === 'month' ? ' selected' : '' ?>>Month registered</option>
            </select>
            <label class="form-label" for="ptPeriod">Show</label>
            <select id="ptPeriod" name="period" class="form-control" onchange="this.form.submit()">
                <option value=""><?= $pts_per === 'month' ? 'All months' : 'All days' ?> (<?= count($pts_periods) ?>)</option>
                <?php foreach (array_reverse($pts_periods) as $pp): ?><option value="<?= htmlspecialchars($pp) ?>"<?= $pts_period === $pp ? ' selected' : '' ?>><?= htmlspecialchars(pts_period_label($pp)) ?></option><?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="btn btn-secondary">Show</button></noscript>
            <span class="pt-sum-actions">
                <a href="<?= htmlspecialchars($pts_url(['export' => 'summary', 'format' => 'pdf', 'preview' => '1'])) ?>" class="btn btn-soft" target="_blank" rel="noopener"><i class="fas fa-eye" aria-hidden="true"></i> Preview</a>
                <a href="<?= htmlspecialchars($pts_url(['export' => 'summary', 'format' => 'pdf'])) ?>" class="btn btn-primary"><i class="fas fa-file-pdf" aria-hidden="true"></i> Summary PDF</a>
                <a href="<?= htmlspecialchars($pts_url(['export' => 'summary', 'format' => 'csv'])) ?>" class="btn btn-secondary"><i class="fas fa-file-csv" aria-hidden="true"></i> CSV</a>
            </span>
        </form>
        <?php if ($pts_filters): ?><p class="form-hint">Follows the filters above: <?= htmlspecialchars(implode(', ', $pts_filters)) ?>.</p><?php endif; ?>

        <?php $t = $pts_totals; ?>
        <div class="evs-stats">
            <div><span class="evs-v"><?= number_format($t['total']) ?></span><span class="evs-l">Participants</span></div>
            <div><span class="evs-v"><?= $t['female'] ?> / <?= $t['male'] ?></span><span class="evs-l">Female / male (<?= $t['female_pct'] ?>% female)</span></div>
            <div><span class="evs-v"><?= $t['pwd'] ?></span><span class="evs-l">With a disability (<?= $t['pwd_pct'] ?>%)</span></div>
            <div><span class="evs-v"><?= $t['youth'] ?></span><span class="evs-l">Youth 18-35 (<?= $t['youth_pct'] ?>%)<?= $t['avg_age'] !== null ? ' · average age ' . $t['avg_age'] : '' ?></span></div>
            <div><span class="evs-v"><?= $t['applied'] ?></span><span class="evs-l">Applied through an opportunity</span></div>
            <div>
                <span class="evs-v"><?= $t['attended_pct'] ?>%</span><span class="evs-l">Attended an event (<?= $t['attended'] ?>)</span>
                <div class="meter" role="img" aria-label="<?= $t['attended_pct'] ?>% attended an event"><div class="meter-fill tone-<?= $t['attended_pct'] >= 70 ? 'green' : ($t['attended_pct'] >= 40 ? 'amber' : 'red') ?>" style="width:<?= min(100, $t['attended_pct']) ?>%"></div></div>
            </div>
        </div>

        <h3 class="evs-h">Charts &middot; <?= htmlspecialchars($pts_scope) ?></h3>
        <?php if ($pts_people): ?>
            <?= evs_charts_html($pts_charts) ?>
            <p class="form-hint">Hover a slice for its figure. Youth means aged 18-35; age comes from the date of birth.</p>
        <?php else: ?>
            <p class="cell-muted">No participants match.</p>
        <?php endif; ?>

        <h3 class="evs-h">Summary per <?= $pts_per === 'month' ? 'month' : 'day' ?> of registration</h3>
        <div class="table-responsive">
            <table class="table table-stack">
                <thead><tr><th scope="col"><?= $pts_per === 'month' ? 'Month' : 'Day' ?></th><?php foreach ($pts_head as $hd): ?><th scope="col"><?= htmlspecialchars($hd) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                    <?php foreach ($pts_rows as $pp => $r): ?>
                        <tr>
                            <td data-label="<?= $pts_per === 'month' ? 'Month' : 'Day' ?>"><a href="<?= htmlspecialchars('participants?' . http_build_query($pts_keep + ['view' => 'summary', 'per' => $pts_per, 'period' => $pp])) ?>"><?= htmlspecialchars(pts_period_label($pp)) ?></a></td>
                            <?php foreach ($pts_cells($r) as $i => $v): ?><td data-label="<?= htmlspecialchars($pts_head[$i]) ?>"><?= htmlspecialchars((string)$v) ?></td><?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (count($pts_rows) > 1): ?>
                        <tr class="evs-total"><td data-label="Total">Total</td><?php foreach ($pts_cells($pts_totals) as $i => $v): ?><td data-label="<?= htmlspecialchars($pts_head[$i]) ?>"><?= htmlspecialchars((string)$v) ?></td><?php endforeach; ?></tr>
                    <?php endif; ?>
                    <?php if (!$pts_rows): ?><tr><td colspan="11" class="cell-muted">No participants match.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>

        <!-- Beneficiaries Table -->
        <div class="table-responsive">
            <?php
            $canBulkDelete = ims_allowed('participants.delete', ['Administrator'], 'Delete participants');
            $bulkDeleteFields = ['beneficiary_id' => '{id}'];
            if ($filter_project_id) { $bulkDeleteFields['context_return_project'] = (string)$filter_project_id; }
            elseif ($filter_program_id) { $bulkDeleteFields['context_return_program'] = (string)$filter_program_id; }
            $bulkDeleteFields['delete_beneficiary'] = '';
            ?>
            <table class="table data-table" id="beneficiariesTable"<?php if ($canBulkDelete): ?> data-bulk-delete="includes/participants-process.php" data-bulk-delete-fields='<?= htmlspecialchars(json_encode($bulkDeleteFields), ENT_QUOTES, 'UTF-8') ?>' data-bulk-delete-label="participant|participants"<?php endif; ?>>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Name</th>
                        <th>Applicant</th>
                        <th>Gender</th>
                        <th>Age</th>
                        <th>Phone</th>
                        <th>Company</th>
                        <th>District</th>
                        <th>PWD</th>
                        <th>Programs</th>
                        <th>Projects</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($beneficiaries)): ?>
                        <tr>
                            <td colspan="12">
                                <div class="empty-state">
                                <?php if ($project_info || $program_info): ?>
                                    <i class="fas fa-users" aria-hidden="true"></i>
                                    <p>No participants found for this <?php echo $project_info ? 'project' : 'program'; ?>. Start adding participants to this <?php echo $project_info ? 'project' : 'program'; ?>.</p>
                                    <div class="actions">
                                        <button type="button" onclick="openModal('addBeneficiaryModal')" class="btn btn-primary">
                                            <i class="fas fa-user-plus"></i> Add First Participant
                                        </button>
                                        <button type="button" onclick="window.location.href='download-participants-template?<?php echo $context_query; ?>'" class="btn btn-secondary">
                                            <i class="fas fa-download"></i> Download CSV Template
                                        </button>
                                    </div>
                                <?php else: ?>
                                    <i class="fas fa-users" aria-hidden="true"></i>
                                    <p>No participants found. Start by adding participants individually or import from CSV.</p>
                                    <div class="actions">
                                        <button type="button" onclick="openModal('addBeneficiaryModal')" class="btn btn-primary">
                                            <i class="fas fa-user-plus"></i> Add Participant
                                        </button>
                                        <button type="button" onclick="window.location.href='download-participants-template'" class="btn btn-secondary">
                                            <i class="fas fa-download"></i> Download CSV Template
                                        </button>
                                    </div>
                                <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($beneficiaries as $beneficiary): ?>
                            <tr<?= $canBulkDelete ? ' data-row-id="' . (int)$beneficiary['beneficiary_id'] . '"' : '' ?>>
                                <td><?php echo $beneficiary['beneficiary_id']; ?></td>
                                <td>
                                    <strong><?php echo htmlspecialchars($beneficiary['first_name'] . ' ' . $beneficiary['last_name']); ?></strong>
                                </td>
                                <td>
                                    <?php if ($applied_to = $memberships['opportunities'][(int)$beneficiary['beneficiary_id']] ?? []): ?>
                                        <span class="badge badge-primary" title="<?php echo htmlspecialchars('Applied to: ' . implode('; ', array_filter(array_map(static fn(int $o): string => $opportunities[$o]['title'] ?? '', $applied_to)))); ?>">Yes</span>
                                    <?php else: ?>
                                        <span class="badge badge-secondary">No</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($beneficiary['gender'] == 'Male'): ?>
                                        <i class="fas fa-male pt-c-male" aria-hidden="true"></i> Male
                                    <?php elseif ($beneficiary['gender'] == 'Female'): ?>
                                        <i class="fas fa-female pt-c-female" aria-hidden="true"></i> Female
                                    <?php else: ?>
                                        <?php echo htmlspecialchars($beneficiary['gender'] ?: 'Not given'); ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php 
                                    if ($beneficiary['date_of_birth']) {
                                        $dob = new DateTime($beneficiary['date_of_birth']);
                                        $now = new DateTime();
                                        $age = $now->diff($dob)->y;
                                        echo $age;
                                    } else {
                                        echo 'N/A';
                                    }
                                    ?>
                                </td>
                                <td><?php echo htmlspecialchars($beneficiary['phone'] ?? 'N/A'); ?></td>
                                <td><?php echo htmlspecialchars(($beneficiary['company'] ?? '') ?: 'N/A'); ?></td>
                                <td><?php echo htmlspecialchars($beneficiary['district'] ?? 'N/A'); ?></td>
                                <td>
                                    <?php if ($beneficiary['is_pwd']): ?>
                                        <span class="badge badge-warning">
                                            <i class="fas fa-wheelchair"></i> Yes
                                        </span>
                                    <?php else: ?>
                                        <span class="badge badge-secondary">No</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo $membership_badges((int)$beneficiary['beneficiary_id'], 'programs', 'program_id', $program_names); ?></td>
                                <td><?php echo $membership_badges((int)$beneficiary['beneficiary_id'], 'projects', 'project_id', $project_names); ?></td>
                                <td>
                                    <div class="table-actions">
                                        <a href="participant-details?id=<?php echo $beneficiary['beneficiary_id']; ?><?php echo $context_query ? "&$context_query" : ''; ?>" 
                                           class="btn btn-info btn-sm" title="View Details">
                                            <i class="fas fa-eye"></i>
                                        </a>
                                        
                                        <a href="?<?php echo $context_query ? "$context_query&" : ''; ?>edit=<?php echo $beneficiary['beneficiary_id']; ?>" 
                                           class="btn btn-warning btn-sm" title="Edit">
                                            <i class="fas fa-edit"></i>
                                        </a>
                                        
                                        <?php if (ims_allowed('participants.delete', ['Administrator'], 'Delete participants')): ?>
                                            <button onclick="openDeleteModal(<?php echo $beneficiary['beneficiary_id']; ?>, <?= htmlspecialchars(json_encode((string)($beneficiary['first_name'] . ' ' . $beneficiary['last_name'])), ENT_QUOTES, 'UTF-8') ?>)" 
                                                    class="btn btn-danger btn-sm" title="Delete">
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
        </div>
        <?php endif; ?>
    </div>
</div>

</div><!-- /.page-stack -->

<!-- Upload CSV Modal -->
<div id="uploadCsvModal" class="modal">
    <div class="modal-content pt-modal-md">
        <div class="modal-header">
            <h3><i class="fas fa-upload"></i> Upload Participants CSV</h3>
            <span class="close" onclick="closeModal('uploadCsvModal')">&times;</span>
        </div>
        <div class="modal-body">
            <?php if ($project_info): ?>
                <div class="alert alert-success">
                    <i class="fas fa-check-circle"></i>
                    <strong>Project Linking:</strong> Rows with no project or program filled in are linked to <strong><?php echo htmlspecialchars($project_info['project_code']); ?></strong>. Rows that name another one go there.
                </div>
            <?php elseif ($program_info): ?>
                <div class="alert alert-success">
                    <i class="fas fa-check-circle"></i>
                    <strong>Program Linking:</strong> Rows with no project or program filled in are linked to <strong><?php echo htmlspecialchars($program_info['program_code']); ?></strong>. Rows that name another one go there.
                </div>
            <?php endif; ?>
            
            <div class="alert alert-info">
                <i class="fas fa-info-circle"></i>
                <strong>Instructions:</strong>
                <ol class="pt-list">
                    <li>Download the CSV template using the "Download Template" button</li>
                    <li>Fill in the participants information in the CSV file</li>
                    <li>On each row, write <strong>Project</strong> or <strong>Program</strong>, then its <strong>name or code</strong></li>
                    <li>Replace the sample rows with your participants</li>
                    <li>Upload the completed CSV file below</li>
                </ol>
            </div>
            
            <div class="alert alert-warning">
                <i class="fas fa-exclamation-triangle"></i>
                <strong>CSV Format Requirements:</strong>
                <ul class="pt-list">
                    <li><strong>Required fields:</strong> First Name, Last Name, Gender<?php echo $context_type ? '' : ', Project or Program, Project/Program Name or Code'; ?></li>
                    <li><strong>Already registered?</strong> A person with the same name and phone is linked to the project or program, not added twice</li>
                    <li><strong>Valid Gender Values:</strong> Male, Female, Other</li>
                    <li><strong>Date Format:</strong> YYYY-MM-DD (e.g., 1990-05-15)</li>
                    <li><strong>Education Levels:</strong> None, Primary, Secondary, Tertiary, University</li>
                    <li><strong>PWD Values:</strong> Yes or No</li>
                </ul>
            </div>
            
            <form method="POST" action="includes/participants-process.php" enctype="multipart/form-data">
                <?php if ($filter_project_id): ?>
                    <input type="hidden" name="project_id" value="<?php echo $filter_project_id; ?>">
                <?php elseif ($filter_program_id): ?>
                    <input type="hidden" name="program_id" value="<?php echo $filter_program_id; ?>">
                <?php endif; ?>
                
                <div class="form-group">
                    <label for="csv_file" class="required">Select CSV File</label>
                    <input type="file" id="csv_file" name="csv_file" class="form-control" accept=".csv" required>
                    <small class="pt-hint">Only CSV files are allowed</small>
                </div>
                
                <div class="pt-columns">
                    <h4>CSV Template Columns:</h4>
                    <div class="pt-columns-list">
                        1. First Name* (required)<br>
                        2. Last Name* (required)<br>
                        3. Gender* (Male/Female/Other - required)<br>
                        4. Project or Program* (write Project or Program)<br>
                        5. Project/Program Name or Code* (as in the list below)<br>
                        6. Date of Birth (YYYY-MM-DD)<br>
                        7. Phone (+256700000000)<br>
                        8. Email<br>
                        9. District<br>
                        10. Sub-county<br>
                        11. Village<br>
                        12. Education Level (None/Primary/Secondary/Tertiary/University)<br>
                        13. Occupation<br>
                        14. Company (optional)<br>
                        15. Is PWD (Yes/No)<br>
                        16. Disability Type (if PWD is Yes)
                    </div>
                    <details class="pt-codes">
                        <summary>Project and program names and codes</summary>
                        <div class="pt-codes-list">
                            <table>
                                <thead><tr><th>Type</th><th>Code</th><th>Name</th></tr></thead>
                                <tbody>
                                <?php foreach ($projects as $p): ?>
                                    <tr><td>Project</td><td><?php echo htmlspecialchars((string)$p['project_code']); ?></td><td><?php echo htmlspecialchars((string)$p['project_name']); ?></td></tr>
                                <?php endforeach; ?>
                                <?php foreach ($programs as $p): ?>
                                    <tr><td>Program</td><td><?php echo htmlspecialchars((string)$p['program_code']); ?></td><td><?php echo htmlspecialchars((string)$p['program_name']); ?></td></tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </details>
                </div>
                
                <div class="modal-footer">
                    <button type="button" onclick="closeModal('uploadCsvModal')" class="btn btn-secondary">Cancel</button>
                    <button type="submit" name="upload_csv" class="btn btn-primary">
                        <i class="fas fa-upload"></i> Upload CSV
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Add Beneficiary Modal -->
<div id="addBeneficiaryModal" class="modal">
    <div class="modal-content pt-modal-lg">
        <div class="modal-header">
            <h3><i class="fas fa-user-plus"></i> Add New Participant</h3>
            <span class="close" onclick="closeModal('addBeneficiaryModal')">&times;</span>
        </div>
        <div class="modal-body">
            <form method="POST" action="includes/participants-process.php" id="addBeneficiaryForm">
                <?php if ($filter_project_id): ?>
                    <input type="hidden" name="context_return_project" value="<?php echo $filter_project_id; ?>">
                <?php elseif ($filter_program_id): ?>
                    <input type="hidden" name="context_return_program" value="<?php echo $filter_program_id; ?>">
                <?php endif; ?>
                
                <!-- Link to Project or Program Section -->
                <div class="pt-box">
                    <h4 class="pt-box-title">
                        <i class="fas fa-link"></i> Link to Project or Program (Optional)
                    </h4>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label for="link_project_id">
                                <i class="fas fa-project-diagram"></i> Select Project
                            </label>
                            <select id="link_project_id" name="link_project_id" class="form-control" onchange="handleProjectSelection()">
                                <option value="">-- None --</option>
                                <?php foreach ($projects as $proj): ?>
                                    <option value="<?php echo $proj['project_id']; ?>" 
                                            <?php echo ($filter_project_id == $proj['project_id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($proj['project_code'] . ' - ' . $proj['project_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label for="link_program_id">
                                <i class="fas fa-sitemap"></i> Select Program
                            </label>
                            <select id="link_program_id" name="link_program_id" class="form-control" onchange="handleProgramSelection()">
                                <option value="">-- None --</option>
                                <?php foreach ($programs as $prog): ?>
                                    <option value="<?php echo $prog['id']; ?>"
                                            <?php echo ($filter_program_id == $prog['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($prog['program_code'] . ' - ' . $prog['program_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle"></i>
                        <small>You can select either a project OR a program, not both. Leave both empty if you don't want to link this participant yet.</small>
                    </div>
                </div>
                
                <!-- Personal Information -->
                <h4 class="pt-section-title">
                    <i class="fas fa-user"></i> Personal Information
                </h4>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="first_name" class="required">First Name</label>
                        <input type="text" id="first_name" name="first_name" class="form-control" required>
                    </div>
                    
                    <div class="form-group">
                        <label for="last_name" class="required">Last Name</label>
                        <input type="text" id="last_name" name="last_name" class="form-control" required>
                    </div>
                </div>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="gender" class="required">Gender</label>
                        <select id="gender" name="gender" class="form-control" required>
                            <option value="">Select Gender</option>
                            <option value="Male">Male</option>
                            <option value="Female">Female</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label for="date_of_birth">Date of Birth</label>
                        <input type="date" id="date_of_birth" name="date_of_birth" class="form-control">
                    </div>
                </div>
                
                <!-- Contact Information -->
                <h4 class="pt-section-title">
                    <i class="fas fa-address-book"></i> Contact Information
                </h4>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="phone">Phone Number</label>
                        <input type="tel" id="phone" name="phone" class="form-control" placeholder="+256...">
                    </div>
                    
                    <div class="form-group">
                        <label for="email">Email</label>
                        <input type="email" id="email" name="email" class="form-control">
                    </div>
                </div>
                
                <!-- Location Information -->
                <h4 class="pt-section-title">
                    <i class="fas fa-map-marker-alt"></i> Location Information
                </h4>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="district">District</label>
                        <select id="district" name="district" class="form-control">
                            <option value="">Select District</option>
                            <?php foreach ($uganda_districts as $dist): ?>
                                <option value="<?php echo $dist; ?>"><?php echo $dist; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label for="subcounty">Sub-county</label>
                        <input type="text" id="subcounty" name="subcounty" class="form-control">
                    </div>
                    
                    <div class="form-group">
                        <label for="village">Village</label>
                        <input type="text" id="village" name="village" class="form-control">
                    </div>
                </div>
                
                <!-- Education & Occupation -->
                <h4 class="pt-section-title">
                    <i class="fas fa-graduation-cap"></i> Education & Occupation
                </h4>
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="education_level">Education Level</label>
                        <select id="education_level" name="education_level" class="form-control">
                            <option value="">Select Level</option>
                            <option value="None">None</option>
                            <option value="Primary">Primary</option>
                            <option value="Secondary">Secondary</option>
                            <option value="Tertiary">Tertiary</option>
                            <option value="University">University</option>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label for="occupation">Occupation</label>
                        <input type="text" id="occupation" name="occupation" class="form-control">
                    </div>
                </div>
                <div class="form-group">
                    <label for="company">Company (optional)</label>
                    <input type="text" id="company" name="company" class="form-control" maxlength="150" placeholder="Where they work, or the business they own">
                </div>
                
                <!-- Disability Information -->
                <h4 class="pt-section-title">
                    <i class="fas fa-wheelchair"></i> Disability Information
                </h4>
                
                <div class="form-group">
                    <label class="pt-check">
                        <input type="checkbox" id="is_pwd" name="is_pwd" onchange="toggleDisabilityType()">
                        <span>Person with Disability (PWD)</span>
                    </label>
                </div>
                
                <div class="form-group" id="disability_type_group" style="display: none;">
                    <label for="disability_type">Disability Type</label>
                    <input type="text" id="disability_type" name="disability_type" class="form-control" placeholder="e.g., Visual, Physical, Hearing">
                </div>
                
                <div class="modal-footer">
                    <button type="button" onclick="closeModal('addBeneficiaryModal')" class="btn btn-secondary">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button type="submit" name="add_participant" class="btn btn-primary">
                        <i class="fas fa-save"></i> Add Participant
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Beneficiary Modal -->
<div id="editBeneficiaryModal" class="modal">
    <div class="modal-content pt-modal-lg">
        <div class="modal-header">
            <h3><i class="fas fa-edit"></i> Edit Participant</h3>
            <span class="close" onclick="closeModal('editBeneficiaryModal')">&times;</span>
        </div>
        <div class="modal-body">
            <?php if ($edit_beneficiary): ?>
                <form method="POST" action="includes/participants-process.php">
                    <input type="hidden" name="beneficiary_id" value="<?php echo $edit_beneficiary['beneficiary_id']; ?>">
                    <?php if ($filter_project_id): ?>
                        <input type="hidden" name="context_return_project" value="<?php echo $filter_project_id; ?>">
                    <?php elseif ($filter_program_id): ?>
                        <input type="hidden" name="context_return_program" value="<?php echo $filter_program_id; ?>">
                    <?php endif; ?>
                    
                    <!-- Current Linkages -->
                    <div class="pt-box">
                        <h4 class="pt-box-title tight">
                            <i class="fas fa-link"></i> Current Linkages
                        </h4>
                        <div class="pt-linkages">
                            <div>
                                <strong>Projects:</strong> 
                                <span class="badge badge-info"><?php echo count($edit_linked_projects); ?></span>
                            </div>
                            <div>
                                <strong>Programs:</strong>
                                <span class="badge badge-warning"><?php echo count($edit_linked_programs); ?></span>
                            </div>
                        </div>
                        <small class="pt-hint block">
                            <i class="fas fa-info-circle"></i> To modify linkages, please use the participant details page after saving.
                        </small>
                    </div>
                    
                    <!-- Personal Information -->
                    <h4 class="pt-section-title">
                        <i class="fas fa-user"></i> Personal Information
                    </h4>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label for="edit_first_name" class="required">First Name</label>
                            <input type="text" id="edit_first_name" name="first_name" class="form-control" 
                                   value="<?php echo htmlspecialchars($edit_beneficiary['first_name']); ?>" required>
                        </div>
                        
                        <div class="form-group">
                            <label for="edit_last_name" class="required">Last Name</label>
                            <input type="text" id="edit_last_name" name="last_name" class="form-control" 
                                   value="<?php echo htmlspecialchars($edit_beneficiary['last_name']); ?>" required>
                        </div>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label for="edit_gender" class="required">Gender</label>
                            <select id="edit_gender" name="gender" class="form-control" required>
                                <option value="">Select gender</option>
                                <option value="Male" <?php echo $edit_beneficiary['gender'] == 'Male' ? 'selected' : ''; ?>>Male</option>
                                <option value="Female" <?php echo $edit_beneficiary['gender'] == 'Female' ? 'selected' : ''; ?>>Female</option>
                                <option value="Other" <?php echo $edit_beneficiary['gender'] == 'Other' ? 'selected' : ''; ?>>Other</option>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label for="edit_date_of_birth">Date of Birth</label>
                            <input type="date" id="edit_date_of_birth" name="date_of_birth" class="form-control" 
                                   value="<?php echo $edit_beneficiary['date_of_birth']; ?>">
                        </div>
                    </div>
                    
                    <!-- Contact Information -->
                    <h4 class="pt-section-title">
                        <i class="fas fa-address-book"></i> Contact Information
                    </h4>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label for="edit_phone">Phone Number</label>
                            <input type="tel" id="edit_phone" name="phone" class="form-control" 
                                   value="<?php echo htmlspecialchars($edit_beneficiary['phone']); ?>">
                        </div>
                        
                        <div class="form-group">
                            <label for="edit_email">Email</label>
                            <input type="email" id="edit_email" name="email" class="form-control" 
                                   value="<?php echo htmlspecialchars($edit_beneficiary['email']); ?>">
                        </div>
                    </div>
                    
                    <!-- Location Information -->
                    <h4 class="pt-section-title">
                        <i class="fas fa-map-marker-alt"></i> Location Information
                    </h4>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label for="edit_district">District</label>
                            <select id="edit_district" name="district" class="form-control">
                                <option value="">Select District</option>
                                <?php foreach ($uganda_districts as $dist): ?>
                                    <option value="<?php echo $dist; ?>" <?php echo $edit_beneficiary['district'] == $dist ? 'selected' : ''; ?>>
                                        <?php echo $dist; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label for="edit_subcounty">Sub-county</label>
                            <input type="text" id="edit_subcounty" name="subcounty" class="form-control" 
                                   value="<?php echo htmlspecialchars($edit_beneficiary['subcounty']); ?>">
                        </div>
                        
                        <div class="form-group">
                            <label for="edit_village">Village</label>
                            <input type="text" id="edit_village" name="village" class="form-control" 
                                   value="<?php echo htmlspecialchars($edit_beneficiary['village']); ?>">
                        </div>
                    </div>
                    
                    <!-- Education & Occupation -->
                    <h4 class="pt-section-title">
                        <i class="fas fa-graduation-cap"></i> Education & Occupation
                    </h4>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label for="edit_education_level">Education Level</label>
                            <select id="edit_education_level" name="education_level" class="form-control">
                                <option value="">Select Level</option>
                                <option value="None" <?php echo $edit_beneficiary['education_level'] == 'None' ? 'selected' : ''; ?>>None</option>
                                <option value="Primary" <?php echo $edit_beneficiary['education_level'] == 'Primary' ? 'selected' : ''; ?>>Primary</option>
                                <option value="Secondary" <?php echo $edit_beneficiary['education_level'] == 'Secondary' ? 'selected' : ''; ?>>Secondary</option>
                                <option value="Tertiary" <?php echo $edit_beneficiary['education_level'] == 'Tertiary' ? 'selected' : ''; ?>>Tertiary</option>
                                <option value="University" <?php echo $edit_beneficiary['education_level'] == 'University' ? 'selected' : ''; ?>>University</option>
                            </select>
                        </div>
                        
                        <div class="form-group">
                            <label for="edit_occupation">Occupation</label>
                            <input type="text" id="edit_occupation" name="occupation" class="form-control" 
                                   value="<?php echo htmlspecialchars($edit_beneficiary['occupation']); ?>">
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="edit_company">Company (optional)</label>
                        <input type="text" id="edit_company" name="company" class="form-control" maxlength="150" placeholder="Where they work, or the business they own"
                               value="<?php echo htmlspecialchars($edit_beneficiary['company'] ?? ''); ?>">
                    </div>
                    
                    <!-- Disability Information -->
                    <h4 class="pt-section-title">
                        <i class="fas fa-wheelchair"></i> Disability Information
                    </h4>
                    
                    <div class="form-group">
                        <label class="pt-check">
                            <input type="checkbox" id="edit_is_pwd" name="is_pwd" 
                                   <?php echo $edit_beneficiary['is_pwd'] ? 'checked' : ''; ?> 
                                   onchange="toggleEditDisabilityType()">
                            <span>Person with Disability (PWD)</span>
                        </label>
                    </div>
                    
                    <div class="form-group" id="edit_disability_type_group" style="display: <?php echo $edit_beneficiary['is_pwd'] ? 'block' : 'none'; ?>;">
                        <label for="edit_disability_type">Disability Type</label>
                        <input type="text" id="edit_disability_type" name="disability_type" class="form-control" 
                               value="<?php echo htmlspecialchars($edit_beneficiary['pwd_type']); ?>">
                    </div>
                    
                    <div class="modal-footer">
                        <button type="button" onclick="closeModal('editBeneficiaryModal')" class="btn btn-secondary">
                            <i class="fas fa-times"></i> Cancel
                        </button>
                        <button type="submit" name="edit_beneficiary" class="btn btn-primary">
                            <i class="fas fa-save"></i> Update Participant
                        </button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div id="deleteModal" class="modal">
    <div class="modal-content pt-modal-sm">
        <div class="modal-header">
            <h3 class="pt-danger-title"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i> Confirm Deletion</h3>
            <span class="close" onclick="closeModal('deleteModal')">&times;</span>
        </div>
        <div class="modal-body">
            <p class="pt-lead">
                Are you sure you want to delete <strong id="deleteBeneficiaryName"></strong>?
            </p>
            <div class="alert alert-warning">
                <i class="fas fa-info-circle"></i>
                This action cannot be undone. The participant must not be linked to any projects or programs.
            </div>
            
            <form method="POST" action="includes/participants-process.php">
                <input type="hidden" name="beneficiary_id" id="deleteBeneficiaryId">
                <?php if ($filter_project_id): ?>
                    <input type="hidden" name="context_return_project" value="<?php echo $filter_project_id; ?>">
                <?php elseif ($filter_program_id): ?>
                    <input type="hidden" name="context_return_program" value="<?php echo $filter_program_id; ?>">
                <?php endif; ?>
                <div class="modal-footer">
                    <button type="button" onclick="closeModal('deleteModal')" class="btn btn-secondary">Cancel</button>
                    <button type="submit" name="delete_beneficiary" class="btn btn-danger">
                        <i class="fas fa-trash"></i> Yes, Delete
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
// Toggle disability type input based on PWD checkbox
function toggleDisabilityType() {
    const isPwd = document.getElementById('is_pwd').checked;
    document.getElementById('disability_type_group').style.display = isPwd ? 'block' : 'none';
}

function toggleEditDisabilityType() {
    const isPwd = document.getElementById('edit_is_pwd').checked;
    document.getElementById('edit_disability_type_group').style.display = isPwd ? 'block' : 'none';
}

// Handle project/program selection mutual exclusivity
function handleProjectSelection() {
    const projectSelect = document.getElementById('link_project_id');
    const programSelect = document.getElementById('link_program_id');
    
    if (projectSelect.value) {
        programSelect.value = '';
        programSelect.disabled = true;
        programSelect.style.opacity = '0.5';
    } else {
        programSelect.disabled = false;
        programSelect.style.opacity = '1';
    }
}

function handleProgramSelection() {
    const projectSelect = document.getElementById('link_project_id');
    const programSelect = document.getElementById('link_program_id');
    
    if (programSelect.value) {
        projectSelect.value = '';
        projectSelect.disabled = true;
        projectSelect.style.opacity = '0.5';
    } else {
        projectSelect.disabled = false;
        projectSelect.style.opacity = '1';
    }
}

// Initialize on page load
document.addEventListener('DOMContentLoaded', function() {
    handleProjectSelection();
    handleProgramSelection();
});

function openDeleteModal(beneficiaryId, beneficiaryName) {
    document.getElementById('deleteBeneficiaryId').value = beneficiaryId;
    document.getElementById('deleteBeneficiaryName').textContent = beneficiaryName;
    openModal('deleteModal');
}

// Auto-open edit modal if editing
<?php if ($edit_beneficiary): ?>
    window.addEventListener('DOMContentLoaded', function() {
        openModal('editBeneficiaryModal');
    });
<?php endif; ?>
</script>

<style>
/* Participants page: page-only helpers (pt- prefix). Header, cards, stat
   cards, badges, buttons, tables, alerts and modals are global. */
.pt-section-title {
    margin: 20px 0 15px;
    padding-bottom: 8px;
    border-bottom: 2px solid var(--brand-500);
    color: var(--ink-700);
    font-size: var(--fs-md);
}
.pt-section-title i,
.pt-box-title i { margin-right: 8px; color: var(--brand-500); }

.pt-box { margin-bottom: 20px; padding: 15px; border-radius: var(--radius-sm); background: var(--ink-50); }
.pt-box-title { margin: 0 0 15px; color: var(--ink-700); font-size: var(--fs-md); }
.pt-box-title.tight { margin-bottom: 10px; }
.pt-box .alert { margin: 10px 0 0; }
.pt-linkages { display: flex; gap: 20px; flex-wrap: wrap; }
.pt-hint { color: var(--ink-300); }
.pt-hint.block { display: block; margin-top: 10px; }
.pt-list { margin: 10px 0 0; padding-left: 20px; }
.pt-columns { margin-top: 15px; padding: 15px; border-radius: var(--radius-sm); background: var(--ink-50); }
.pt-columns h4 { margin: 0 0 10px; font-size: var(--fs-base); }
.pt-columns-list { color: var(--ink-500); font-size: var(--fs-xs); line-height: 1.8; }
.pt-tags { display: flex; flex-wrap: wrap; gap: 4px; }
.pt-filter-wide { max-width: 240px; text-overflow: ellipsis; }
.pt-codes { margin-top: 12px; font-size: var(--fs-xs); }
.pt-codes summary { cursor: pointer; font-weight: 600; color: var(--brand-700); }
.pt-codes-list { max-height: 220px; margin-top: 8px; overflow: auto; background: var(--ink-0); border-radius: var(--radius-sm); }
.pt-codes-list table { width: 100%; border-collapse: collapse; }
.pt-codes-list th, .pt-codes-list td { padding: 6px 10px; border-bottom: 1px solid var(--ink-50); text-align: left; }
.pt-check { display: flex; align-items: center; gap: 10px; }
.pt-modal-md { max-width: 700px; }
.pt-modal-lg { max-width: 900px; max-height: 90vh; overflow-y: auto; }
.pt-modal-sm { max-width: 500px; }
.pt-danger-title { color: var(--red-fg); }
.pt-lead { margin-bottom: 20px; font-size: var(--fs-md); }
.pt-c-male { color: var(--blue-fg); }
.pt-c-female { color: var(--purple-fg); }
<?= evs_page_css() ?>
.pt-view-tabs{margin-bottom:12px}
.pt-sum-bar{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin:4px 0 16px}
.pt-sum-bar .form-label{margin:0;font-weight:600}
.pt-sum-bar .form-control{flex:0 1 200px;width:auto}
.pt-sum-actions{display:flex;gap:8px;flex-wrap:wrap;margin-left:auto}
</style>

<?php include 'includes/footer.php'; ?>