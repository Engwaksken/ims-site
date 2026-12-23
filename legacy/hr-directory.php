<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| HR Directory (People > HR Directory)
|--------------------------------------------------------------------------
| Read-only list of every active staff member with a link to their HR file
| (employee-profile-view: details + documents), contact details, role,
| supervisor, contract and end date, leave status today, and document /
| policy completeness. CSV export.
|
| Access: employees.view_all (same permission and defaults as
| employee-profile-view.php). Supervisors without it see their own team.
*/

$page_title = 'HR Directory';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/leave.php';
check_role(IMS_STAFF_ROLES);
employee_ensure_contract_types($conn); // Staff -> Full time, Temp -> Temporary

$uid = (int)$_SESSION['user_id'];
$e = 'hr_h';

$viewAll = ims_allowed('employees.view_all', ['Administrator', 'Programs Lead', 'MEAL Lead', 'Operations/Admin', 'HR', 'Executive Director'], "View any employee's profile (not just their own)");
$isHr = hr_can_manage();

if (!leave_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="card"><div class="card-body"><div class="alert alert-warning">The HR Directory is unavailable right now. Please try again later.</div></div></div>';
    include 'includes/footer.php';
    exit;
}

$team = $viewAll ? [] : leave_reports_of($conn, $uid);
if (!$viewAll && !$team) {
    $_SESSION['notification'] = ['message' => 'You do not have permission to view the HR Directory.', 'type' => 'danger'];
    header('Location: dashboard');
    exit;
}

$filters = [
    'q' => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100),
    'department' => (int)($_GET['department'] ?? 0),
    'contract' => employee_contract_type($_GET['contract'] ?? ''),
    'show' => in_array($_GET['show'] ?? '', ['on_leave', 'contract_ending', 'incomplete'], true) ? (string)$_GET['show'] : '',
];

$staff = hr_employees($conn, ['q' => $filters['q'], 'department' => $filters['department']]);
if (!$viewAll) {
    $staff = array_values(array_filter($staff, fn($s) => in_array((int)$s['user_id'], $team, true)));
}

$today = date('Y-m-d');
$onLeave = [];
foreach (leave_on_leave($conn, $today) as $r) {
    $onLeave[(int)$r['user_id']] = $r;
}

$staff = array_values(array_filter($staff, function ($s) use ($filters, $onLeave) {
    if ($filters['contract'] !== '' && employee_contract_type($s['contract_type'] ?? '') !== $filters['contract']) return false;
    return match ($filters['show']) {
        'on_leave' => isset($onLeave[(int)$s['user_id']]),
        'contract_ending' => $s['contract_days_left'] !== null && $s['contract_days_left'] <= HR_CONTRACT_NOTICE_DAYS,
        'incomplete' => !$s['compliant'],
        default => true,
    };
}));

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="hr-directory-' . $today . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Name', 'Job title', 'Department', 'Supervisor', 'Work email', 'Phone', 'Contract type', 'Start date', 'Contract end date', 'Profile status', 'Documents', 'Missing documents', 'Policies acknowledged', 'On leave today', 'Back at work']);
    foreach ($staff as $s) {
        $l = $onLeave[(int)$s['user_id']] ?? null;
        fputcsv($out, [
            $s['name'], $s['job_title'], $s['department_name'], $s['supervisor_name'], $s['company_email'] ?: $s['email'], $s['phone'],
            $s['contract_type'], $s['start_date'], $s['contract_end_date'], $s['has_profile'] ? $s['profile_status'] : 'No profile',
            $s['docs_done'] . '/' . $s['docs_total'], implode('; ', $s['missing_docs']), $s['policies_acked'] . '/' . $s['policies_shared'],
            $l ? $l['type_name'] : '', $l ? $l['return_date'] : '',
        ]);
    }
    fclose($out);
    exit;
}

$departments = hr_departments($conn);
$all = $viewAll ? hr_employees($conn) : $staff;
$counts = [
    'staff' => count($all),
    'on_leave' => count(array_filter($all, fn($s) => isset($onLeave[(int)$s['user_id']]))),
    'contract_ending' => count(array_filter($all, fn($s) => $s['contract_days_left'] !== null && $s['contract_days_left'] <= HR_CONTRACT_NOTICE_DAYS)),
    'incomplete' => count(array_filter($all, fn($s) => !$s['compliant'])),
];
$qs = http_build_query(array_filter($filters, fn($v) => $v !== '' && $v !== 0));

include 'includes/header.php';
?>
<link rel="stylesheet" href="css/hr.css">

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-address-book" aria-hidden="true"></i> HR Directory</h1>
            <p><?= $viewAll ? 'Every member of staff and their HR file: role, contact details, contract, leave and documents.' : 'Your team and their HR files.' ?></p>
        </div>
        <div class="hero-actions">
            <a href="hr-directory?<?= $e($qs . ($qs ? '&' : '') . 'export=csv') ?>" class="btn"><i class="fas fa-file-csv" aria-hidden="true"></i> Export CSV</a>
<?php if ($viewAll): ?><a href="employee-reports" class="btn"><i class="fas fa-chart-pie" aria-hidden="true"></i> Staff reports</a><?php endif; ?>
                        <a href="leave?view=dashboard" class="btn"><i class="fas fa-umbrella-beach" aria-hidden="true"></i> Leave</a>
            <?php if ($isHr): ?><a href="hr-operations?view=employees" class="btn btn-primary"><i class="fas fa-people-roof" aria-hidden="true"></i> HR Operations</a><?php endif; ?>
        </div>
    </div>

    <div class="stats-grid reports-stats">
        <div class="stat-card" data-stat-href="hr-directory"><div class="stat-icon bg-primary"><i class="fas fa-users" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label"><?= $viewAll ? 'Active staff' : 'In your team' ?></span><span class="stat-value"><?= $counts['staff'] ?></span></div></div>
        <div class="stat-card" data-stat-href="hr-directory?show=on_leave"><div class="stat-icon bg-blue"><i class="fas fa-umbrella-beach" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">On leave today</span><span class="stat-value"><?= $counts['on_leave'] ?></span></div></div>
        <div class="stat-card" data-stat-href="hr-directory?show=contract_ending"><div class="stat-icon bg-red"><i class="fas fa-file-contract" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Contracts ending within <?= HR_CONTRACT_NOTICE_DAYS ?> days</span><span class="stat-value"><?= $counts['contract_ending'] ?></span></div></div>
        <div class="stat-card" data-stat-href="hr-directory?show=incomplete"><div class="stat-icon bg-amber"><i class="fas fa-folder-minus" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">HR file incomplete</span><span class="stat-value"><?= $counts['incomplete'] ?></span></div></div>
    </div>

    <div class="card">
        <div class="card-body">
            <form method="GET" action="hr-directory" class="hr-toolbar">
                <div class="hr-inline">
                    <label class="sr-only" for="hdQ">Search</label><input id="hdQ" name="q" class="form-control" placeholder="Search name, email, job title, department" value="<?= $e($filters['q']) ?>">
                    <label class="sr-only" for="hdDept">Department</label>
                    <select id="hdDept" name="department" class="form-control"><option value="0">All departments</option><?php foreach ($departments as $d): ?><option value="<?= (int)$d['department_id'] ?>"<?= $filters['department'] === (int)$d['department_id'] ? ' selected' : '' ?>><?= $e($d['department_name']) ?></option><?php endforeach; ?></select>
                    <label class="sr-only" for="hdCon">Contract</label>
                    <select id="hdCon" name="contract" class="form-control"><option value="">Any contract</option><?php foreach (EMPLOYEE_CONTRACT_TYPES as $c): ?><option<?= $filters['contract'] === $c ? ' selected' : '' ?>><?= $c ?></option><?php endforeach; ?></select>
                    <label class="sr-only" for="hdShow">Show</label>
                    <select id="hdShow" name="show" class="form-control"><option value="">Everyone</option><option value="on_leave"<?= $filters['show'] === 'on_leave' ? ' selected' : '' ?>>On leave today</option><option value="contract_ending"<?= $filters['show'] === 'contract_ending' ? ' selected' : '' ?>>Contract ending soon / ended</option><option value="incomplete"<?= $filters['show'] === 'incomplete' ? ' selected' : '' ?>>HR file incomplete</option></select>
                    <button class="btn btn-secondary">Filter</button>
                    <?php if ($qs !== ''): ?><a href="hr-directory" class="btn btn-link">Clear</a><?php endif; ?>
                </div>
                <span class="hr-muted"><?= count($staff) ?> shown</span>
            </form>

            <?php if (!$staff): ?>
                <div class="empty-state"><i class="fas fa-address-book" aria-hidden="true"></i><p>No staff match these filters.</p></div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-stack hr-table">
                    <thead><tr><th>Staff</th><th>Department &amp; supervisor</th><th>Contact</th><th>Contract</th><th>Leave</th><th>HR file</th></tr></thead>
                    <tbody>
                    <?php foreach ($staff as $s): $l = $onLeave[(int)$s['user_id']] ?? null; $cl = $s['contract_days_left']; ?>
                        <tr>
                            <td data-label="Staff">
                                <?php if ($s['has_profile']): ?><a class="hr-name" href="employee-profile-view?id=<?= (int)$s['employee_id'] ?>"><?= $e($s['name']) ?></a><?php else: ?><strong><?= $e($s['name']) ?></strong><?php endif; ?>
                                <div class="hr-muted"><?= $e($s['job_title'] ?: $s['role']) ?></div>
                            </td>
                            <td data-label="Department &amp; supervisor"><?= $e($s['department_name'] ?: '-') ?><?php if ($s['supervisor_name']): ?><div class="hr-muted">Reports to <?= $e($s['supervisor_name']) ?></div><?php endif; ?></td>
                            <td data-label="Contact">
                                <?php $mail = $s['company_email'] ?: $s['email']; if ($mail): ?><a href="mailto:<?= $e($mail) ?>"><?= $e($mail) ?></a><?php endif; ?>
                                <?php if ($s['phone']): ?><div class="hr-muted"><a href="tel:<?= $e(preg_replace('/[^0-9+]/', '', (string)$s['phone'])) ?>"><?= $e($s['phone']) ?></a></div><?php endif; ?>
                            </td>
                            <td data-label="Contract">
                                <?= $e($s['contract_type'] ?: '-') ?>
                                <?php if ($s['start_date']): ?><div class="hr-muted">Since <?= $e(date('j M Y', strtotime((string)$s['start_date']))) ?></div><?php endif; ?>
                                <?php if ($cl !== null): ?><span class="badge <?= $cl < 0 || $cl <= HR_CONTRACT_FOLLOWUP_DAYS ? 'badge-danger' : ($cl <= HR_CONTRACT_NOTICE_DAYS ? 'badge-warning' : 'badge-secondary') ?>"><?= $cl < 0 ? 'Ended' : 'Ends' ?> <?= $e(date('j M Y', strtotime((string)$s['contract_end_date']))) ?></span><?php endif; ?>
                            </td>
                            <td data-label="Leave"><?= $l ? '<span class="badge badge-info">' . $e($l['type_name']) . '</span><div class="hr-muted">Back ' . $e(date('D j M', strtotime((string)$l['return_date']))) . '</div>' : '<span class="hr-muted">At work</span>' ?></td>
                            <td data-label="HR file">
                                <?php if ($s['has_profile']): ?>
                                    <a class="btn btn-sm btn-soft" href="employee-profile-view?id=<?= (int)$s['employee_id'] ?>"><i class="fas fa-folder-open" aria-hidden="true"></i> Open</a>
                                    <div class="hr-muted<?= $s['missing_docs'] ? ' text-warning' : '' ?>" title="<?= $s['missing_docs'] ? 'Missing: ' . $e(implode(', ', $s['missing_docs'])) : 'All required documents uploaded' ?>"><?= (int)$s['docs_done'] ?>/<?= (int)$s['docs_total'] ?> documents<?= (int)$s['policies_shared'] ? ' | ' . (int)$s['policies_acked'] . '/' . (int)$s['policies_shared'] . ' policies' : '' ?></div>
                                <?php else: ?><span class="hr-muted">No profile yet</span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>
