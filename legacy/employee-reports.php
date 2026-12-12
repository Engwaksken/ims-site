<?php
/*
|--------------------------------------------------------------------------
| Employee Reports (HR > Employee Reports)
|--------------------------------------------------------------------------
| Workforce figures in tabs: Overview, Departments, Tenure & joiners,
| Contracts (expired + ending within 90 days) and Profiles (approval status
| and missing details). The department filter applies to every tab; the year
| only changes the joiners chart. Printing shows every tab.
*/
$page_title = 'Employee Reports';
include 'includes/header.php';

check_role(['Administrator', 'Programs Lead', 'HR']);

require_once __DIR__ . '/includes/employee-profile.php';

if (!function_exists('h')) {
    function h($v): string {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}

// -- Filters -------------------------------------------------------------------
$this_year         = (int)date('Y');
$filter_department = max(0, (int)($_GET['department'] ?? 0));
$filter_year       = (int)($_GET['year'] ?? $this_year);
if ($filter_year < 2000 || $filter_year > $this_year) $filter_year = $this_year;

$employees = employee_report_rows($conn, $filter_department);

$departments = [];
$result = $conn->query('SELECT department_id, department_name FROM departments ORDER BY department_name');
while ($result && ($row = $result->fetch_assoc())) {
    $departments[(int)$row['department_id']] = $row['department_name'];
}

// -- Helpers -------------------------------------------------------------------
$total  = count($employees);
$pct    = static fn(int $n, int $of): float => $of > 0 ? round($n / $of * 100, 1) : 0.0;
$plural = static fn(int $n, string $word): string => $n . ' ' . $word . ($n === 1 ? '' : 's');
$date   = static fn(?string $v): string => ($ts = strtotime((string)$v)) ? date('d M Y', $ts) : '-';

/** Employee name, linked to the HR file. */
$person = static fn(array $e): string => '<a class="er-name" href="employee-profile-view?id=' . (int)$e['employee_id'] . '">'
    . h($e['full_name'] ?: 'Unnamed employee') . '</a>';

/** Horizontal bars, one row per label: the value is always written out. */
$bars = static function (array $rows, int $of) use ($pct): string {
    $max  = max([1, ...array_values($rows)]);
    $html = '<ul class="er-bars">';
    foreach ($rows as $label => $n) {
        $share = $pct($n, $of);
        $html .= '<li title="' . h($label . ': ' . $n . ' (' . $share . '%)') . '"><span class="er-bar-label">' . h($label) . '</span>'
            . '<span class="er-bar-track" aria-hidden="true">' . ($n ? '<span class="er-bar-fill" style="width:' . round($n / $max * 100, 1) . '%"></span>' : '') . '</span>'
            . '<span class="er-bar-value"><strong>' . $n . '</strong> <small>' . $share . '%</small></span></li>';
    }
    return $html . '</ul>';
};

// -- Figures -------------------------------------------------------------------
$today    = date('Y-m-d');
$required = [
    'full_name' => 'Full name', 'job_title' => 'Job title', 'department_id' => 'Department',
    'contract_type' => 'Contract type', 'start_date' => 'Start date', 'gender' => 'Gender',
    'company_email' => 'Work email', 'phone' => 'Phone', 'signature_path' => 'Signature',
];

$gender       = ['Female' => 0, 'Male' => 0, 'Other / not recorded' => 0];
$contracts    = array_fill_keys(EMPLOYEE_CONTRACT_TYPES, 0) + ['Not recorded' => 0];
$statuses     = ['Approved' => 0, 'Submitted' => 0, 'Draft' => 0, 'Rejected' => 0];
$tenure       = ['Under 6 months' => 0, '6 - 12 months' => 0, '1 - 3 years' => 0, '3 - 5 years' => 0, '5 years and over' => 0, 'Not started yet' => 0, 'Start date not recorded' => 0];
$months       = array_fill(1, 12, 0);
$dept_rows    = [];
$joiners      = [];
$expiring     = [];
$expired      = [];
$incomplete   = [];
$service_days = [];

foreach ($employees as $emp) {
    $g    = in_array($emp['gender'] ?? '', ['Female', 'Male'], true) ? $emp['gender'] : 'Other / not recorded';
    $type = employee_contract_type($emp['contract_type'] ?? '') ?: 'Not recorded';
    $gender[$g]++;
    $contracts[$type]++;

    $status = (string)($emp['status'] ?? '') ?: 'Draft';
    $statuses[$status] = ($statuses[$status] ?? 0) + 1;

    $dept = $emp['department_name'] ?: 'No department';
    $dept_rows[$dept] ??= ['total' => 0, 'female' => 0, 'male' => 0, 'full_time' => 0, 'incomplete' => 0];
    $dept_rows[$dept]['total']++;
    if ($g === 'Female') $dept_rows[$dept]['female']++;
    if ($g === 'Male')   $dept_rows[$dept]['male']++;
    if ($type === 'Full time') $dept_rows[$dept]['full_time']++;

    // Tenure and joiners. Zero dates ("0000-00-00") count as not recorded.
    $start_ts = strtotime((string)($emp['start_date'] ?? ''));
    $start    = $start_ts && $start_ts > 0 ? date('Y-m-d', $start_ts) : '';
    if ($start === '') {
        $tenure['Start date not recorded']++;
    } else {
        if ($start > $today) {
            $tenure['Not started yet']++;
        } else {
            $diff = (new DateTime($start))->diff(new DateTime($today));
            $service_days[] = (int)$diff->days;
            $m = $diff->y * 12 + $diff->m;
            $tenure[match (true) {
                $m < 6  => 'Under 6 months',
                $m < 12 => '6 - 12 months',
                $m < 36 => '1 - 3 years',
                $m < 60 => '3 - 5 years',
                default => '5 years and over',
            }]++;
        }
        if ((int)substr($start, 0, 4) === $filter_year) {
            $months[(int)substr($start, 5, 2)]++;
            $joiners[] = $emp + ['start' => $start];
        }
    }

    // Contracts: ending within 90 days, and already past for active accounts.
    $end_ts = strtotime((string)($emp['contract_end_date'] ?? ''));
    if ($end_ts && $end_ts > 0) {
        $days = (int)(new DateTime($today))->diff(new DateTime(date('Y-m-d', $end_ts)))->format('%r%a');
        if ($days >= 0 && $days <= 90) {
            $expiring[] = $emp + ['days' => $days];
        } elseif ($days < 0 && (int)($emp['user_active'] ?? 1) === 1) {
            $expired[] = $emp + ['days' => -$days];
        }
    }

    $missing = [];
    foreach ($required as $field => $label) {
        if (empty($emp[$field])) $missing[] = $label;
    }
    if ($missing) {
        $incomplete[] = $emp + ['missing' => $missing];
        $dept_rows[$dept]['incomplete']++;
    }
}

uasort($dept_rows, static fn($a, $b) => $b['total'] <=> $a['total']);
usort($joiners, static fn($a, $b) => strcmp($b['start'], $a['start']));
usort($expiring, static fn($a, $b) => $a['days'] <=> $b['days']);
usort($expired, static fn($a, $b) => $b['days'] <=> $a['days']);
usort($incomplete, static fn($a, $b) => count($b['missing']) <=> count($a['missing']));
$contracts = array_filter($contracts);
arsort($contracts);
foreach (['Not started yet', 'Start date not recorded'] as $optional) {
    if (!$tenure[$optional]) unset($tenure[$optional]);
}

$complete    = $total - count($incomplete);
$avg_service = $service_days ? round(array_sum($service_days) / count($service_days) / 365.25, 1) : 0;
$month_max   = max([1, ...array_values($months)]);
$missing_counts = array_count_values(array_merge([], ...array_column($incomplete, 'missing')));
arsort($missing_counts);
$status_badges = ['Approved' => 'badge-success', 'Submitted' => 'badge-info', 'Draft' => 'badge-secondary', 'Rejected' => 'badge-danger'];

// -- Tabs ----------------------------------------------------------------------
$tabs = [
    'overview'    => ['fa-chart-pie', 'Overview', null],
    'departments' => ['fa-building', 'Departments', count($dept_rows)],
    'tenure'      => ['fa-calendar-alt', 'Tenure & joiners', null],
    'contracts'   => ['fa-file-contract', 'Contracts', count($expiring) + count($expired)],
    'profiles'    => ['fa-id-card', 'Profiles', count($incomplete)],
];
$tab = is_string($_GET['tab'] ?? null) && isset($tabs[$_GET['tab']]) ? $_GET['tab'] : 'overview';
$scope = $departments[$filter_department] ?? 'All departments';
$export_qs = http_build_query(['department' => $filter_department, 'year' => $filter_year]);

/** Opening tag of one tab panel. */
$panel = static fn(string $key): string => '<section class="tab-panel' . ($tab === $key ? ' active' : '') . '" id="er-tab-' . $key
    . '" role="tabpanel" aria-labelledby="er-btn-' . $key . '"><h2 class="er-print-title">' . h($tabs[$key][1]) . '</h2>';
?>

<style>
/* Employee reports (er-) */
.er-filter-card .filters-bar { margin: 0; padding: 0; }
.er-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 28px 40px; }
.er-block { min-width: 0; }
.er-block-gap { margin-top: 28px; }
.er-block > h3 { margin: 0 0 4px; font-size: 15px; font-weight: 700; color: var(--ink-700); }
.er-block > .er-sub { margin: 0 0 14px; font-size: 13px; color: var(--ink-300); }
.er-print-title { display: none; }
.er-name { font-weight: 700; color: var(--ink-700); text-decoration: none; }
.er-name:hover { color: var(--brand-600); text-decoration: underline; }
.er-tabs .table th.er-num, .er-tabs .table td.er-num { text-align: right; font-variant-numeric: tabular-nums; }

/* Horizontal bars */
.er-bars { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; }
.er-bars li { display: grid; grid-template-columns: minmax(110px, 34%) 1fr 84px; align-items: center; gap: 12px; font-size: 13px; }
.er-bar-label { color: var(--ink-500); overflow-wrap: anywhere; }
.er-bar-track { display: block; height: 14px; }
.er-bar-fill { display: block; height: 100%; min-width: 2px; background: var(--blue-fg); border-radius: 0 4px 4px 0; }
.er-bars li:hover .er-bar-fill { opacity: .8; }
.er-bar-value { color: var(--ink-700); font-variant-numeric: tabular-nums; white-space: nowrap; }
.er-bar-value small { color: var(--ink-300); font-size: 12px; }

/* Gender split */
.er-split { display: flex; gap: 2px; height: 22px; border-radius: 4px; overflow: hidden; }
.er-split span { min-width: 3px; }
.er-c-female { background: var(--brand-500); }
.er-c-male { background: var(--blue-fg); }
.er-c-other { background: var(--ink-200); }
.er-legend { list-style: none; margin: 14px 0 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px 22px; font-size: 13px; color: var(--ink-500); }
.er-legend li { display: flex; align-items: center; gap: 8px; }
.er-legend i { width: 12px; height: 12px; border-radius: 3px; flex: none; }
.er-legend strong { color: var(--ink-700); }

/* Joiners per month */
.er-months { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); }
.er-months li { text-align: center; font-size: 12px; color: var(--ink-300); }
.er-month-plot { height: 150px; display: flex; flex-direction: column; justify-content: flex-end; align-items: center; border-bottom: 1px solid var(--ink-100); margin-bottom: 6px; }
.er-month-plot strong { color: var(--ink-700); font-size: 12px; margin-bottom: 4px; }
.er-month-plot span { width: 70%; max-width: 26px; background: var(--blue-fg); border-radius: 4px 4px 0 0; }

@media (max-width: 900px) { .er-grid { grid-template-columns: minmax(0, 1fr); } }
@media (max-width: 640px) {
    .er-bars li { grid-template-columns: 1fr auto; gap: 4px 12px; }
    .er-bar-track { grid-column: 1 / -1; grid-row: 2; height: 10px; }
    .er-months li { font-size: 10px; }
}
/* Print the whole report, not just the open tab. */
@media print {
    .er-filter-card, .er-tabs .tab-nav { display: none !important; }
    .er-tabs { overflow: visible; box-shadow: none; border: 0; }
    .er-tabs .tab-panels { padding: 0; }
    .er-tabs .tab-panel { display: block !important; padding: 0; margin-bottom: 28px; }
    .er-print-title { display: block; margin: 0 0 14px; padding-bottom: 6px; border-bottom: 2px solid var(--ink-100); font-size: 18px; break-after: avoid; }
    .er-bars li, .er-months, .er-tabs tr { break-inside: avoid; }
    .er-bar-fill, .er-split span, .er-month-plot span, .er-legend i { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
}
</style>

<div class="page-stack">

    <div class="page-hero">
        <div>
            <h1><i class="fas fa-chart-bar" aria-hidden="true"></i> Employee Reports</h1>
            <p><?= h($scope) ?> &middot; <?= $plural($total, 'employee') ?> &middot; as at <?= date('d M Y') ?></p>
        </div>
        <div class="hero-actions">
            <a href="hr-directory" class="btn"><i class="fas fa-address-book" aria-hidden="true"></i> HR Directory</a>
            <a href="export?type=employee_report&amp;<?= h($export_qs) ?>" class="btn"><i class="fas fa-file-csv" aria-hidden="true"></i> CSV</a>
            <a href="export-employee-report-pdf?<?= h($export_qs) ?>" class="btn"><i class="fas fa-file-pdf" aria-hidden="true"></i> PDF</a>
            <button type="button" onclick="window.print()" class="btn"><i class="fas fa-print" aria-hidden="true"></i> Print</button>
        </div>
    </div>

    <div class="stats-grid reports-stats">
        <?php foreach ([
            ['bg-primary', 'fa-users', 'Employees', $total],
            ['bg-teal', 'fa-business-time', 'Average service', $service_days ? $avg_service . ' yrs' : '-'],
            ['bg-amber', 'fa-hourglass-half', 'Ending in 90 days', count($expiring)],
            ['bg-green', 'fa-clipboard-check', 'Complete profiles', $pct($complete, $total) . '%'],
        ] as [$bg, $icon, $label, $value]): ?>
        <div class="stat-card">
            <div class="stat-icon <?= $bg ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i></div>
            <div class="stat-info">
                <span class="stat-label"><?= h($label) ?></span>
                <span class="stat-value"><?= h($value) ?></span>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="card er-filter-card">
        <div class="card-body">
            <form method="GET" action="" class="filters-bar" aria-label="Report filters">
                <input type="hidden" name="tab" id="erTabField" value="<?= h($tab) ?>">
                <div class="form-group">
                    <label class="form-label" for="fDept">Department</label>
                    <select name="department" id="fDept" class="form-control">
                        <option value="">All departments</option>
                        <?php foreach ($departments as $id => $name): ?>
                            <option value="<?= $id ?>" <?= $filter_department === $id ? 'selected' : '' ?>><?= h($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="fYear">Joiners in</label>
                    <select name="year" id="fYear" class="form-control">
                        <?php for ($y = $this_year; $y >= min(2020, $filter_year); $y--): ?>
                            <option value="<?= $y ?>" <?= $filter_year === $y ? 'selected' : '' ?>><?= $y ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="filters-actions">
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-filter" aria-hidden="true"></i> Apply</button>
                    <?php if ($filter_department || $filter_year !== $this_year): ?>
                        <a href="employee-reports" class="btn btn-secondary btn-sm"><i class="fas fa-times" aria-hidden="true"></i> Clear</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <?php if (!$total): ?>
    <div class="card"><div class="card-body">
        <div class="empty-state"><i class="fas fa-users" aria-hidden="true"></i><p>No employee profiles found for <?= h($scope) ?>.</p></div>
    </div></div>
    <?php else: ?>

    <div class="tab-shell er-tabs">
        <div class="tab-nav" role="tablist" aria-label="Employee report sections">
            <?php foreach ($tabs as $key => [$icon, $label, $count]): $on = $tab === $key; ?>
            <button type="button" class="tab-btn<?= $on ? ' active' : '' ?>" role="tab" id="er-btn-<?= $key ?>" data-er-tab="<?= $key ?>"
                    aria-controls="er-tab-<?= $key ?>" aria-selected="<?= $on ? 'true' : 'false' ?>" tabindex="<?= $on ? '0' : '-1' ?>">
                <i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= h($label) ?>
                <?php if ($count !== null): ?><span class="badge"><?= (int)$count ?></span><?php endif; ?>
            </button>
            <?php endforeach; ?>
        </div>

        <div class="tab-panels">

            <!-- Overview -->
            <?= $panel('overview') ?>
                <div class="er-grid">
                    <div class="er-block">
                        <h3>Contract types</h3>
                        <p class="er-sub">Employees by type of contract</p>
                        <?= $bars($contracts, $total) ?>
                    </div>
                    <div class="er-block">
                        <h3>Gender</h3>
                        <p class="er-sub">Share of all employees</p>
                        <?php $gender_class = ['Female' => 'er-c-female', 'Male' => 'er-c-male', 'Other / not recorded' => 'er-c-other']; ?>
                        <div class="er-split" aria-hidden="true">
                            <?php foreach (array_filter($gender) as $label => $n): ?>
                            <span class="<?= $gender_class[$label] ?>" style="flex:<?= $n ?>" title="<?= h($label . ': ' . $n . ' (' . $pct($n, $total) . '%)') ?>"></span>
                            <?php endforeach; ?>
                        </div>
                        <ul class="er-legend">
                            <?php foreach ($gender as $label => $n): if (!$n && $label === 'Other / not recorded') continue; ?>
                            <li><i class="<?= $gender_class[$label] ?>" aria-hidden="true"></i><span><?= h($label) ?> <strong><?= $n ?></strong> (<?= $pct($n, $total) ?>%)</span></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            </section>

            <!-- Departments -->
            <?= $panel('departments') ?>
                <div class="table-responsive">
                    <table class="table table-stack">
                        <thead><tr>
                            <th>Department</th><th class="er-num">Employees</th><th class="er-num">Share</th><th class="er-num">Female</th>
                            <th class="er-num">Male</th><th class="er-num">Full time</th><th class="er-num">Incomplete profiles</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($dept_rows as $name => $d): ?>
                            <tr>
                                <td data-label="Department"><strong><?= h($name) ?></strong></td>
                                <td class="er-num" data-label="Employees"><?= $d['total'] ?></td>
                                <td class="er-num" data-label="Share"><?= $pct($d['total'], $total) ?>%</td>
                                <td class="er-num" data-label="Female"><?= $d['female'] ?></td>
                                <td class="er-num" data-label="Male"><?= $d['male'] ?></td>
                                <td class="er-num" data-label="Full time"><?= $d['full_time'] ?></td>
                                <td class="er-num" data-label="Incomplete profiles"><?= $d['incomplete'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Tenure & joiners -->
            <?= $panel('tenure') ?>
                <div class="er-grid">
                    <div class="er-block">
                        <h3>Length of service</h3>
                        <p class="er-sub">Time since each employee's start date</p>
                        <?= $bars($tenure, $total) ?>
                    </div>
                    <div class="er-block">
                        <h3>Joiners in <?= $filter_year ?></h3>
                        <p class="er-sub"><?= $plural(count($joiners), 'employee') ?> with a start date in <?= $filter_year ?></p>
                        <ul class="er-months">
                            <?php foreach ($months as $m => $n): $name = date('M', mktime(0, 0, 0, $m, 1)); ?>
                            <li title="<?= h($name . ' ' . $filter_year . ': ' . $n) ?>">
                                <div class="er-month-plot"><?php if ($n): ?><strong><?= $n ?></strong><span style="height:<?= round($n / $month_max * 120) ?>px"></span><?php endif; ?></div>
                                <?= $name ?>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
                <?php if ($joiners): ?>
                <div class="er-block er-block-gap">
                    <h3>Who joined in <?= $filter_year ?></h3>
                    <div class="table-responsive">
                        <table class="table table-stack">
                            <thead><tr><th>Employee</th><th>Job title</th><th>Department</th><th>Contract</th><th>Start date</th></tr></thead>
                            <tbody>
                            <?php foreach ($joiners as $j): ?>
                                <tr>
                                    <td data-label="Employee"><?= $person($j) ?></td>
                                    <td data-label="Job title"><?= h($j['job_title'] ?: '-') ?></td>
                                    <td data-label="Department"><?= h($j['department_name'] ?: '-') ?></td>
                                    <td data-label="Contract"><?= h(employee_contract_type($j['contract_type'] ?? '') ?: '-') ?></td>
                                    <td data-label="Start date"><?= $date($j['start']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <?php endif; ?>
            </section>

            <!-- Contracts -->
            <?= $panel('contracts') ?>
                <?php foreach ([
                    ['Ending in the next 90 days', 'Soonest first', $expiring, 'No contracts end in the next 90 days.', false],
                    ['Already expired', 'The end date has passed but the staff account is still active. Renew the contract or update the record.', $expired, 'No active staff have an expired contract.', true],
                ] as $i => [$title, $sub, $list, $none, $is_past]): $when = $is_past ? 'Overdue' : 'Time left'; ?>
                <div class="er-block<?= $i ? ' er-block-gap' : '' ?>">
                    <h3><?= h($title) ?> (<?= count($list) ?>)</h3>
                    <p class="er-sub"><?= h($sub) ?></p>
                    <?php if (!$list): ?>
                    <div class="empty-state"><i class="fas fa-check-circle" aria-hidden="true"></i><p><?= h($none) ?></p></div>
                    <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-stack">
                            <thead><tr><th>Employee</th><th>Job title</th><th>Department</th><th>Contract</th><th>End date</th><th><?= $when ?></th></tr></thead>
                            <tbody>
                            <?php foreach ($list as $c):
                                $badge = $is_past || $c['days'] <= 30 ? 'badge-danger' : ($c['days'] <= 60 ? 'badge-warning' : 'badge-info'); ?>
                                <tr>
                                    <td data-label="Employee"><?= $person($c) ?></td>
                                    <td data-label="Job title"><?= h($c['job_title'] ?: '-') ?></td>
                                    <td data-label="Department"><?= h($c['department_name'] ?: '-') ?></td>
                                    <td data-label="Contract"><?= h(employee_contract_type($c['contract_type'] ?? '') ?: '-') ?></td>
                                    <td data-label="End date"><?= $date($c['contract_end_date']) ?></td>
                                    <td data-label="<?= $when ?>"><span class="badge <?= $badge ?>"><?= !$is_past && $c['days'] === 0 ? 'Ends today' : $plural($c['days'], 'day') ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </section>

            <!-- Profiles -->
            <?= $panel('profiles') ?>
                <div class="er-grid">
                    <div class="er-block">
                        <h3>Approval status</h3>
                        <p class="er-sub">Where each profile is in the HR review</p>
                        <?= $bars($statuses, $total) ?>
                    </div>
                    <div class="er-block">
                        <h3>Missing details</h3>
                        <p class="er-sub"><?= $complete ?> of <?= $plural($total, 'profile') ?> complete. Employees missing each detail:</p>
                        <?php if ($missing_counts): ?><?= $bars($missing_counts, $total) ?>
                        <?php else: ?><div class="empty-state"><i class="fas fa-check-circle" aria-hidden="true"></i><p>Every profile is complete.</p></div><?php endif; ?>
                    </div>
                </div>
                <?php if ($incomplete): ?>
                <div class="er-block er-block-gap">
                    <h3>Profiles to complete (<?= count($incomplete) ?>)</h3>
                    <div class="table-responsive">
                        <table class="table table-stack">
                            <thead><tr><th>Employee</th><th>Department</th><th>Status</th><th>Missing</th></tr></thead>
                            <tbody>
                            <?php foreach ($incomplete as $p): $st = (string)($p['status'] ?? '') ?: 'Draft'; ?>
                                <tr>
                                    <td data-label="Employee"><?= $person($p) ?></td>
                                    <td data-label="Department"><?= h($p['department_name'] ?: '-') ?></td>
                                    <td data-label="Status"><span class="badge <?= $status_badges[$st] ?? 'badge-secondary' ?>"><?= h($st) ?></span></td>
                                    <td data-label="Missing"><?= h(implode(', ', $p['missing'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <?php endif; ?>
            </section>

        </div>
    </div>
    <?php endif; ?>

</div><!-- /.page-stack -->

<script>
(function () {
    'use strict';
    const buttons = Array.from(document.querySelectorAll('[data-er-tab]'));
    if (!buttons.length) return;

    function show(btn) {
        buttons.forEach(b => {
            const on = b === btn;
            b.classList.toggle('active', on);
            b.setAttribute('aria-selected', on ? 'true' : 'false');
            b.tabIndex = on ? 0 : -1;
            document.getElementById('er-tab-' + b.dataset.erTab).classList.toggle('active', on);
        });
        btn.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        // Keep the tab when the filters reload the page or the link is shared.
        document.getElementById('erTabField').value = btn.dataset.erTab;
        const url = new URL(window.location.href);
        url.searchParams.set('tab', btn.dataset.erTab);
        history.replaceState(null, '', url);
    }

    buttons.forEach((b, i) => {
        b.addEventListener('click', () => show(b));
        b.addEventListener('keydown', e => {
            const to = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: buttons.length - 1 }[e.key];
            if (to === undefined) return;
            e.preventDefault();
            const next = buttons[(to + buttons.length) % buttons.length];
            show(next);
            next.focus();
        });
    });
}());
</script>

<?php include 'includes/footer.php'; ?>
