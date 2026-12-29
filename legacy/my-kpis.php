<?php
// Frontend - My KPIs (Employee View)
$page_title = 'My KPIs';
include 'includes/header.php';

require_once __DIR__ . '/includes/kpi-privacy.php';

$current_user_id = (int) ($_SESSION['user_id'] ?? 0);

// Get current user's department
$user_dept = null;
$stmt = $conn->prepare("SELECT ed.department_id, d.department_name
    FROM employee_directory ed
    LEFT JOIN departments d ON ed.department_id = d.department_id
    WHERE ed.user_id = ?
    LIMIT 1");
if ($stmt) {
    $stmt->bind_param('i', $current_user_id);
    $stmt->execute();
    $user_dept = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

// No department on the profile yet: still show the page (Create KPI lets
// them pick one) instead of a dead end.
$no_department = !$user_dept || empty($user_dept['department_id']);

// Get filter parameters (whitelisted)
$allowed_kpi_statuses = ['Draft', 'Submitted', 'Under Review', 'Approved', 'Rejected', 'Completed'];
$filter_year = isset($_GET['year']) ? (int) $_GET['year'] : (int) date('Y');
if ($filter_year < 2000 || $filter_year > (int) date('Y') + 5) {
    $filter_year = (int) date('Y');
}
$filter_status = isset($_GET['status']) ? sanitize_input($_GET['status']) : '';
if (!in_array($filter_status, $allowed_kpi_statuses, true)) {
    $filter_status = '';
}

// Build WHERE clause (prepared)
$where = "k.user_id = ? AND k.fiscal_year = ?";
$types = 'ii';
$params = [$current_user_id, $filter_year];
if ($filter_status !== '') {
    $where .= " AND k.status = ?";
    $types .= 's';
    $params[] = $filter_status;
}

// Fetch user's KPIs
$kpis = [];
$query = "SELECT k.*, c.category_name, c.category_code
    FROM kpis k
    LEFT JOIN kpi_categories c ON k.category_id = c.category_id
    WHERE $where
    ORDER BY k.created_at DESC";
$stmt = $conn->prepare($query);
if ($stmt) {
    $stmt->bind_param($types, ...$params);
    if ($stmt->execute()) {
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $kpis[] = $row;
        }
    }
    $stmt->close();
} else {
    error_log('my-kpis query failed: ' . $conn->error);
}

// Calculate statistics
$total_kpis = count($kpis);
$draft = count(array_filter($kpis, fn($k) => $k['status'] == 'Draft'));
$submitted = count(array_filter($kpis, fn($k) => $k['status'] == 'Submitted'));
$approved = count(array_filter($kpis, fn($k) => in_array($k['status'], ['Approved', 'Completed'], true)));
$rejected = count(array_filter($kpis, fn($k) => $k['status'] == 'Rejected'));

// Calculate average achievement
$completed_kpis = array_filter($kpis, fn($k) => $k['overall_achievement'] !== null);
$avg_achievement = !empty($completed_kpis) ? 
    round(array_sum(array_column($completed_kpis, 'overall_achievement')) / count($completed_kpis), 1) : 0;

// Weight used this year (rejected KPIs do not count until resubmitted).
$weight_used = 0.0;
$ws = $conn->prepare("SELECT COALESCE(SUM(weight_percentage), 0) AS w FROM kpis WHERE user_id = ? AND fiscal_year = ? AND status <> 'Rejected'");
if ($ws) {
    $ws->bind_param('ii', $current_user_id, $filter_year);
    $ws->execute();
    $weight_used = (float) ($ws->get_result()->fetch_assoc()['w'] ?? 0);
    $ws->close();
}
$weight_left = round(100 - $weight_used, 2);

// Comments and review history for the details modals, grouped by KPI.
$kpi_comments = $kpi_history = $kpi_people = [];
if ($kpis) {
    $ids = implode(',', array_map(fn($k) => (int) $k['kpi_id'], $kpis));
    $res = $conn->query("SELECT c.kpi_id, c.quarter, c.comment_type, c.comment_text, c.created_at, u.full_name
        FROM kpi_comments c LEFT JOIN users u ON c.user_id = u.user_id
        WHERE c.kpi_id IN ($ids) ORDER BY c.created_at DESC");
    while ($res && ($row = $res->fetch_assoc())) {
        $kpi_comments[(int) $row['kpi_id']][] = $row;
    }
    $res = $conn->query("SELECT r.kpi_id, r.review_type, r.review_comments, r.reviewed_at, u.full_name
        FROM kpi_review_history r LEFT JOIN users u ON r.reviewer_id = u.user_id
        WHERE r.kpi_id IN ($ids) ORDER BY r.reviewed_at DESC");
    while ($res && ($row = $res->fetch_assoc())) {
        $kpi_history[(int) $row['kpi_id']][] = $row;
    }
    $res = $conn->query("SELECT k.kpi_id, rv.full_name AS reviewer_name, ap.full_name AS approver_name
        FROM kpis k LEFT JOIN users rv ON k.reviewed_by = rv.user_id LEFT JOIN users ap ON k.approved_by = ap.user_id
        WHERE k.kpi_id IN ($ids)");
    while ($res && ($row = $res->fetch_assoc())) {
        $kpi_people[(int) $row['kpi_id']] = $row;
    }
}

$quarters = ['Q1' => 'Jan - Mar', 'Q2' => 'Apr - Jun', 'Q3' => 'Jul - Sep', 'Q4' => 'Oct - Dec'];
$current_quarter = 'Q' . (int) ceil((int) date('n') / 3);
$status_badge = fn(string $s): string => match ($s) {
    'Approved', 'Completed' => 'success',
    'Submitted' => 'info',
    'Under Review' => 'warning',
    'Rejected' => 'danger',
    default => 'secondary',
};
$quarter_badge = fn(string $s): string => match ($s) {
    'Completed' => 'success',
    'In Progress' => 'info',
    'Delayed' => 'danger',
    default => 'secondary',
};
// 1500.00 -> 1,500 and 12.50 -> 12.5
$num = fn($v): string => $v === null || $v === '' ? '-' : (is_numeric($v) ? preg_replace('/\.?0+$/', '', number_format((float) $v, 2)) : (string) $v);
$pct = fn($v): string => $num(round((float) $v, 1)) . '%';
$tone = fn($v): string => (float) $v >= 80 ? 'green' : ((float) $v >= 60 ? 'amber' : 'red');
$when = fn($v): string => $v ? date('d M Y', (int) strtotime((string) $v)) : '-';

// What the progress modal needs to know about each KPI that can be updated.
$progress_data = [];
foreach ($kpis as $k) {
    if ($k['status'] !== 'Approved') {
        continue;
    }
    $row = ['title' => $k['kpi_title'], 'unit' => (string) ($k['unit_of_measure'] ?? ''), 'quarters' => []];
    foreach (array_keys($quarters) as $q) {
        $c = strtolower($q);
        $row['quarters'][$q] = [
            'target' => $k["{$c}_target"] === null ? null : (float) $k["{$c}_target"],
            'actual' => $k["{$c}_actual"] === null ? null : (float) $k["{$c}_actual"],
            'status' => (string) ($k["{$c}_status"] ?? ''),
        ];
    }
    $progress_data[(int) $k['kpi_id']] = $row;
}
?>

<style>
.mk-table th, .mk-table td { padding-left: 7px; padding-right: 7px; }
.mk-table td { vertical-align: middle; }
.mk-table th.num, .mk-table td.num { text-align: right; white-space: nowrap; }
.mk-name { min-width: 150px; }
.mk-name button { display: block; padding: 0; border: 0; background: none; font: inherit; font-weight: 600; text-align: left; color: var(--ink-900); cursor: pointer; overflow-wrap: anywhere; }
.mk-name button:hover { color: var(--brand-600); text-decoration: underline; }
.mk-table th.mk-q, .mk-table td.mk-q { text-align: center; white-space: nowrap; }
.mk-q strong { display: block; color: var(--ink-900); }
.mk-overall { min-width: 78px; }
.mk-overall .meter { margin-top: 5px; }
.mk-actions { display: flex; gap: 6px; justify-content: flex-end; }
.mk-actions form { margin: 0; }

.mk-modal .modal-content { max-width: 780px; margin: 4vh auto; }
.mk-modal .modal-body { max-height: 68vh; overflow: auto; }
.mk-modal .modal-header { gap: 12px; }
.mk-modal .modal-header h3 { min-width: 0; overflow-wrap: anywhere; }
.mk-modal .modal-footer { display: flex; flex-wrap: wrap; gap: 8px; justify-content: flex-end; }
.mk-delete { margin: 0; }
.mk-modal .close { border: 0; background: none; line-height: 1; }
.mk-modal h4 { margin: 24px 0 10px; font-size: 14px; color: var(--ink-900); }
.mk-modal .table td .badge { white-space: nowrap; }
.mk-notes { list-style: none; margin: 0; padding: 0; }
.mk-notes li { padding: 10px 0; border-bottom: 1px solid var(--border); }
.mk-notes li:last-child { border-bottom: 0; }
.mk-notes p { margin: 4px 0 0; color: var(--ink-700); overflow-wrap: anywhere; }
.mk-text { margin: 0; color: var(--ink-700); overflow-wrap: anywhere; }
.mk-comment-form { margin-top: 12px; padding: 14px; border: 1px solid var(--border); border-radius: var(--radius-sm); }
.mk-comment-row { display: grid; grid-template-columns: 1fr 1fr; gap: 0 12px; }

#progressModal .modal-content { max-width: 560px; }
.mk-quarters { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; margin: 0 0 18px; padding: 0; border: 0; }
.mk-quarters legend { margin-bottom: 8px; font-weight: 600; }
.mk-quarters label { position: relative; display: block; margin: 0; padding: 10px 6px; border: 1px solid var(--border); border-radius: var(--radius-sm); text-align: center; text-transform: none; letter-spacing: normal; cursor: pointer; }
.mk-quarters label:hover { border-color: var(--brand-500); }
.mk-quarters label:has(input:checked) { border-color: var(--brand-600); background: var(--brand-50); }
.mk-quarters label:has(input:focus-visible) { outline: 2px solid var(--brand-500); outline-offset: 2px; }
.mk-quarters input { position: absolute; opacity: 0; width: 1px; height: 1px; }
.mk-quarters strong, .mk-quarters small { display: block; }
.mk-quarters strong { color: var(--ink-900); }
.mk-quarters small { color: var(--ink-400); font-weight: 400; }
.mk-result { min-height: 46px; margin-bottom: 16px; }
.mk-result .meter { margin-top: 6px; }

@media (max-width: 768px) {
    .mk-actions { flex-wrap: wrap; }
    .mk-table td.mk-q, .mk-table td.num, .mk-table td > div { text-align: right; }
    .mk-name button { margin-left: auto; text-align: right; }
    .mk-q strong { display: inline; }
    .mk-comment-row { grid-template-columns: 1fr; }
}
</style>

<div class="page-stack">
<div class="page-hero">
    <div>
        <h1><i class="fas fa-bullseye" aria-hidden="true"></i> My KPIs</h1>
        <p>Set, submit and track your key performance indicators for <?php echo h($user_dept['department_name'] ?? 'your department'); ?>.</p>
    </div>
    <div class="hero-actions">
        <a href="create-kpi" class="btn btn-primary">
            <i class="fas fa-plus" aria-hidden="true"></i> Create New KPI
        </a>
    </div>
</div>

<?php if (kpi_is_private($conn, $current_user_id)): $chairs = board_chairs($conn); ?>
<div class="alert <?php echo $chairs ? 'alert-info' : 'alert-warning'; ?>" data-persist><i class="fas fa-user-shield" aria-hidden="true"></i> <span>Your KPIs are private. Only you and the Board Chair<?php echo $chairs ? ' (' . h(implode(', ', array_column($chairs, 'full_name'))) . ')' : ''; ?> can see them, and only the Board Chair approves them.<?php if (!$chairs): ?> Nobody has the Board Chair role yet: ask an administrator to add the Board Chair on the Users page.<?php endif; ?></span></div>
<?php endif; ?>
<?php if ($no_department): ?>
<div class="alert alert-info"><i class="fas fa-circle-info" aria-hidden="true"></i> <span>Your employee profile does not have a department yet. You can still create KPIs: you will be asked to choose your department on the form. <a href="my-profile">Update my profile</a></span></div>
<?php endif; ?>
<?php if ($weight_used > 0 && abs($weight_left) > 0.01): ?>
<div class="alert <?php echo $weight_left < 0 ? 'alert-danger' : 'alert-warning'; ?>"><i class="fas fa-scale-balanced" aria-hidden="true"></i>
    <span>Your <?php echo $filter_year; ?> KPI weights add up to <strong><?php echo $num($weight_used); ?>%</strong>.
    <?php echo $weight_left < 0 ? 'Reduce some weights so the total is 100%.' : 'You have ' . $num($weight_left) . '% left to give to more KPIs (the total should be 100%).'; ?></span>
</div>
<?php endif; ?>

<!-- Statistics -->
<div class="stats-grid reports-stats">
    <?php foreach ([
        ['Total KPIs (' . $filter_year . ')', $total_kpis, 'bg-primary', 'fa-bullseye'],
        ['Draft KPIs', $draft, 'bg-slate', 'fa-edit'],
        ['Submitted', $submitted, 'bg-blue', 'fa-paper-plane'],
        ['Approved', $approved, 'bg-green', 'fa-check-circle'],
        ['Avg Achievement', $avg_achievement . '%', 'bg-purple', 'fa-chart-line'],
    ] as [$label, $value, $color, $icon]): ?>
    <div class="stat-card">
        <div class="stat-icon <?php echo $color; ?>"><i class="fas <?php echo $icon; ?>" aria-hidden="true"></i></div>
        <div class="stat-info">
            <span class="stat-label"><?php echo $label; ?></span>
            <span class="stat-value"><?php echo $value; ?></span>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<div class="card">
    <div class="card-header">
        <h3><i class="fas fa-list" aria-hidden="true"></i> My <?php echo $filter_year; ?> KPIs</h3>
    </div>

    <div class="card-body">
        <!-- Filters -->
        <form method="GET" action="" class="filters-bar" aria-label="Filter KPIs">
            <div class="form-group">
                <label for="kpiYear">Fiscal Year</label>
                <select id="kpiYear" name="year" class="form-control">
                    <?php for ($y = date('Y') + 1; $y >= 2020; $y--): ?>
                        <option value="<?php echo $y; ?>" <?php echo $filter_year == $y ? 'selected' : ''; ?>><?php echo $y; ?></option>
                    <?php endfor; ?>
                </select>
            </div>

            <div class="form-group">
                <label for="kpiStatus">Status</label>
                <select id="kpiStatus" name="status" class="form-control">
                    <option value="">All Statuses</option>
                    <?php foreach ($allowed_kpi_statuses as $s): ?>
                        <option value="<?php echo $s; ?>" <?php echo $filter_status === $s ? 'selected' : ''; ?>><?php echo $s; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="filters-actions">
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-filter" aria-hidden="true"></i> Filter
                </button>
                <a href="my-kpis" class="btn btn-secondary">
                    <i class="fas fa-times" aria-hidden="true"></i> Clear
                </a>
            </div>
        </form>

        <?php if (empty($kpis)): ?>
            <div class="empty-state">
                <i class="fas fa-bullseye" aria-hidden="true"></i>
                <?php if ($filter_status !== ''): ?>
                    <h4>No <?php echo strtolower($filter_status); ?> KPIs in <?php echo $filter_year; ?></h4>
                    <p>Choose another status or year to see your other KPIs.</p>
                <?php else: ?>
                    <h4>No KPIs Found</h4>
                    <p>Most roles need 3 to 6 KPIs whose weights add up to 100%. The form walks you through each one and suggests examples.</p>
                    <a href="create-kpi" class="btn btn-primary">
                        <i class="fas fa-plus" aria-hidden="true"></i> Create Your First KPI
                    </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-stack mk-table">
                    <thead>
                        <tr>
                            <th scope="col">KPI</th>
                            <th scope="col" class="num">Weight</th>
                            <th scope="col" class="num">Target</th>
                            <?php foreach ($quarters as $q => $period): ?>
                                <th scope="col" class="mk-q" title="<?php echo $period; ?>: actual of target"><?php echo $q; ?></th>
                            <?php endforeach; ?>
                            <th scope="col">Overall</th>
                            <th scope="col">Status</th>
                            <th scope="col"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($kpis as $kpi): $kid = (int) $kpi['kpi_id']; ?>
                        <tr>
                            <td data-label="KPI" class="mk-name"><div>
                                <button type="button" onclick="openModal('kpiModal<?php echo $kid; ?>')"><?php echo h($kpi['kpi_title']); ?></button>
                                <span class="cell-muted"><?php echo h($kpi['category_name'] ?? 'No category'); ?></span></div>
                            </td>
                            <td data-label="Weight" class="num"><?php echo $num($kpi['weight_percentage']); ?>%</td>
                            <td data-label="Target" class="num"><div><?php echo h($num($kpi['target_value'])); ?> <span class="cell-muted"><?php echo h($kpi['unit_of_measure'] ?? ''); ?></span></div></td>
                            <?php foreach (array_keys($quarters) as $q): $c = strtolower($q); ?>
                                <td data-label="<?php echo $q; ?>" class="mk-q"><div>
                                    <?php if ($kpi["{$c}_actual"] !== null): ?><strong><?php echo h($num($kpi["{$c}_actual"])); ?></strong><?php endif; ?>
                                    <span class="cell-muted">of <?php echo h($num($kpi["{$c}_target"])); ?></span></div>
                                </td>
                            <?php endforeach; ?>
                            <td data-label="Overall" class="mk-overall"><div>
                                <?php if ($kpi['overall_achievement'] !== null): $o = (float) $kpi['overall_achievement']; ?>
                                    <strong><?php echo $pct($o); ?></strong>
                                    <div class="meter" aria-hidden="true"><div class="meter-fill tone-<?php echo $tone($o); ?>" style="width: <?php echo max(0, min($o, 100)); ?>%"></div></div>
                                <?php else: ?><span class="cell-muted">Not started</span><?php endif; ?></div>
                            </td>
                            <td data-label="Status"><span class="badge badge-<?php echo $status_badge($kpi['status']); ?>"><?php echo h($kpi['status']); ?></span></td>
                            <td data-label="Actions">
                                <div class="mk-actions">
                                    <?php if ($kpi['status'] === 'Approved'): ?>
                                        <button type="button" class="btn btn-primary btn-sm" data-progress="<?php echo $kid; ?>"><i class="fas fa-chart-line" aria-hidden="true"></i> Update</button>
                                    <?php elseif (in_array($kpi['status'], ['Draft', 'Rejected'], true)): ?>
                                        <form method="POST" action="kpi-process" data-confirm="Submit &quot;<?php echo h($kpi['kpi_title']); ?>&quot; for review? You cannot edit it while it is being reviewed." data-confirm-title="Submit KPI" data-confirm-ok="Submit">
                                            <?php echo csrf_field(); ?><input type="hidden" name="action" value="submit"><input type="hidden" name="kpi_id" value="<?php echo $kid; ?>">
                                            <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-paper-plane" aria-hidden="true"></i> Submit</button>
                                        </form>
                                        <a href="edit-kpi?id=<?php echo $kid; ?>" class="btn btn-secondary btn-sm" title="Edit" aria-label="Edit <?php echo h($kpi['kpi_title']); ?>"><i class="fas fa-edit" aria-hidden="true"></i></a>
                                    <?php endif; ?>
                                    <a href="kpi-milestones?id=<?php echo $kid; ?>" class="btn btn-secondary btn-sm" title="Milestones and results" aria-label="Milestones and results of <?php echo h($kpi['kpi_title']); ?>"><i class="fas fa-calendar-days" aria-hidden="true"></i></a>
                                    <button type="button" class="btn btn-secondary btn-sm" title="View details" aria-label="View details of <?php echo h($kpi['kpi_title']); ?>" onclick="openModal('kpiModal<?php echo $kid; ?>')"><i class="fas fa-eye" aria-hidden="true"></i></button>
                                    <?php if (in_array($kpi['status'], ['Draft', 'Rejected'], true)): ?>
                                        <form method="POST" action="kpi-process" data-confirm="Delete &quot;<?php echo h($kpi['kpi_title']); ?>&quot;? This cannot be undone." data-confirm-title="Delete KPI" data-confirm-ok="Delete" data-confirm-danger>
                                            <?php echo csrf_field(); ?><input type="hidden" name="action" value="delete"><input type="hidden" name="kpi_id" value="<?php echo $kid; ?>">
                                            <button type="submit" class="btn btn-secondary btn-sm" title="Delete" aria-label="Delete <?php echo h($kpi['kpi_title']); ?>"><i class="fas fa-trash" aria-hidden="true"></i></button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="form-hint">Each quarter shows what you achieved, then its target.</p>
        <?php endif; ?>
    </div>
</div>
</div>

<!-- Details: one modal per KPI -->
<?php foreach ($kpis as $kpi):
    $kid = (int) $kpi['kpi_id'];
    $people = $kpi_people[$kid] ?? [];
    $unit = (string) ($kpi['unit_of_measure'] ?? ''); ?>
<div id="kpiModal<?php echo $kid; ?>" class="modal mk-modal" role="dialog" aria-modal="true" aria-labelledby="kpiTitle<?php echo $kid; ?>" aria-hidden="true">
    <div class="modal-content">
        <div class="modal-header">
            <h3 id="kpiTitle<?php echo $kid; ?>"><?php echo h($kpi['kpi_title']); ?></h3>
            <button type="button" class="close modal-close" aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <div class="modal-body">
            <?php if ($kpi['status'] === 'Rejected' && $kpi['rejection_reason']): ?>
                <div class="alert alert-danger" data-persist><div><strong>Sent back<?php echo !empty($people['reviewer_name']) ? ' by ' . h($people['reviewer_name']) : ''; ?>:</strong> <?php echo nl2br(h($kpi['rejection_reason'])); ?></div></div>
            <?php endif; ?>
            <dl class="detail-grid">
                <div class="detail-item"><dt class="detail-label">Status</dt><dd class="detail-value"><span class="badge badge-<?php echo $status_badge($kpi['status']); ?>"><?php echo h($kpi['status']); ?></span></dd></div>
                <div class="detail-item"><dt class="detail-label">Category</dt><dd class="detail-value"><?php echo h($kpi['category_name'] ?? '-'); ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Annual target</dt><dd class="detail-value"><?php echo h(trim($num($kpi['target_value']) . ' ' . $unit)); ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Weight</dt><dd class="detail-value"><?php echo $num($kpi['weight_percentage']); ?>%</dd></div>
                <div class="detail-item"><dt class="detail-label">Overall achievement</dt><dd class="detail-value"><?php echo $kpi['overall_achievement'] !== null ? $pct($kpi['overall_achievement']) : 'Not started'; ?></dd></div>
                <div class="detail-item"><dt class="detail-label">Submitted</dt><dd class="detail-value"><?php echo $when($kpi['submitted_at'] ?? null); ?></dd></div>
                <?php if (!empty($kpi['approved_at'])): ?>
                <div class="detail-item"><dt class="detail-label">Approved</dt><dd class="detail-value"><?php echo $when($kpi['approved_at']); ?><?php echo !empty($people['approver_name']) ? ' by ' . h($people['approver_name']) : ''; ?></dd></div>
                <?php endif; ?>
            </dl>

            <?php if (trim((string) $kpi['kpi_description']) !== ''): ?>
                <h4>Description</h4>
                <p class="mk-text"><?php echo nl2br(h($kpi['kpi_description'])); ?></p>
            <?php endif; ?>
            <?php if (trim((string) ($kpi['measurement_criteria'] ?? '')) !== ''): ?>
                <h4>How it is measured</h4>
                <p class="mk-text"><?php echo nl2br(h($kpi['measurement_criteria'])); ?></p>
            <?php endif; ?>

            <h4>Quarterly progress</h4>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th scope="col">Quarter</th><th scope="col">Target</th><th scope="col">Actual</th><th scope="col">Achieved</th><th scope="col">Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($quarters as $q => $period): $c = strtolower($q); $s = (string) ($kpi["{$c}_status"] ?? ''); ?>
                        <tr>
                            <td><strong><?php echo $q; ?></strong> <span class="cell-muted"><?php echo $period; ?></span></td>
                            <td><?php echo h($num($kpi["{$c}_target"])); ?></td>
                            <td><?php echo h($num($kpi["{$c}_actual"])); ?></td>
                            <td><?php echo $kpi["{$c}_achievement"] !== null ? $pct($kpi["{$c}_achievement"]) : '-'; ?></td>
                            <td><?php if ($s !== ''): ?><span class="badge badge-<?php echo $quarter_badge($s); ?>"><?php echo h($s); ?></span><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <h4>Comments and notes</h4>
            <?php if (empty($kpi_comments[$kid])): ?>
                <p class="cell-muted">No comments yet.</p>
            <?php else: ?>
                <ul class="mk-notes">
                <?php foreach ($kpi_comments[$kid] as $cm): ?>
                    <li><strong><?php echo h($cm['full_name'] ?? 'Someone'); ?></strong> <span class="cell-muted"><?php echo h($cm['quarter']); ?> | <?php echo h($cm['comment_type']); ?> | <?php echo $when($cm['created_at']); ?></span>
                        <p><?php echo nl2br(h($cm['comment_text'])); ?></p></li>
                <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <details<?php echo (int) ($_GET['view'] ?? 0) === $kid ? ' open' : ''; ?>>
                <summary>Add a comment</summary>
                <form method="POST" action="kpi-process" class="mk-comment-form">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="add_comment">
                    <input type="hidden" name="return" value="my-kpis">
                    <input type="hidden" name="kpi_id" value="<?php echo $kid; ?>">
                    <div class="mk-comment-row">
                        <div class="form-group">
                            <label for="cq<?php echo $kid; ?>">Quarter</label>
                            <select id="cq<?php echo $kid; ?>" name="quarter" class="form-control">
                                <?php foreach ([...array_keys($quarters), 'Annual'] as $q): ?><option<?php echo $q === $current_quarter ? ' selected' : ''; ?>><?php echo $q; ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="ct<?php echo $kid; ?>">Type</label>
                            <select id="ct<?php echo $kid; ?>" name="comment_type" class="form-control">
                                <?php foreach (['Progress Update', 'Challenge', 'Achievement', 'Feedback'] as $t): ?><option><?php echo $t; ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="cc<?php echo $kid; ?>" class="required">Comment</label>
                        <textarea id="cc<?php echo $kid; ?>" name="comment_text" class="form-control" rows="3" required></textarea>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">Add comment</button>
                </form>
            </details>

            <?php if (!empty($kpi_history[$kid])): ?>
                <h4>Review history</h4>
                <ul class="mk-notes">
                <?php foreach ($kpi_history[$kid] as $hs): ?>
                    <li><strong><?php echo h($hs['review_type']); ?></strong> <span class="cell-muted">by <?php echo h($hs['full_name'] ?? 'someone'); ?> | <?php echo $when($hs['reviewed_at']); ?></span>
                        <?php if (trim((string) $hs['review_comments']) !== ''): ?><p><?php echo nl2br(h($hs['review_comments'])); ?></p><?php endif; ?></li>
                <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeModal('kpiModal<?php echo $kid; ?>')">Close</button>
            <a class="btn btn-secondary" href="export-kpi-pdf?id=<?php echo $kid; ?>"><i class="fas fa-file-pdf" aria-hidden="true"></i> Export PDF</a>
            <?php if (in_array($kpi['status'], ['Draft', 'Rejected'], true)): ?>
                <form method="POST" action="kpi-process" data-confirm="Delete &quot;<?php echo h($kpi['kpi_title']); ?>&quot;? This cannot be undone." data-confirm-title="Delete KPI" data-confirm-ok="Delete" data-confirm-danger class="mk-delete">
                    <?php echo csrf_field(); ?><input type="hidden" name="action" value="delete"><input type="hidden" name="kpi_id" value="<?php echo $kid; ?>">
                    <button type="submit" class="btn btn-secondary"><i class="fas fa-trash" aria-hidden="true"></i> Delete</button>
                </form>
                <a class="btn btn-primary" href="edit-kpi?id=<?php echo $kid; ?>"><i class="fas fa-edit" aria-hidden="true"></i> Edit KPI</a>
            <?php elseif ($kpi['status'] === 'Approved'): ?>
                <button type="button" class="btn btn-primary" data-progress="<?php echo $kid; ?>"><i class="fas fa-chart-line" aria-hidden="true"></i> Update progress</button>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endforeach; ?>

<?php if ($progress_data): ?>
<!-- Update progress: one modal, filled for the chosen KPI -->
<div id="progressModal" class="modal mk-modal" role="dialog" aria-modal="true" aria-labelledby="progressTitle" aria-hidden="true">
    <div class="modal-content">
        <div class="modal-header">
            <h3 id="progressTitle">Update progress</h3>
            <button type="button" class="close modal-close" aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <form method="POST" action="kpi-process" id="progressForm">
            <div class="modal-body">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="update_progress">
                <input type="hidden" name="return" value="my-kpis">
                <input type="hidden" name="kpi_id" id="progressKpi" value="">
                <fieldset class="mk-quarters">
                    <legend>Quarter</legend>
                    <?php foreach ($quarters as $q => $period): ?>
                        <label><input type="radio" name="quarter" value="<?php echo $q; ?>" required><strong><?php echo $q; ?></strong><small><?php echo $period; ?></small><small data-q-state="<?php echo $q; ?>"></small></label>
                    <?php endforeach; ?>
                </fieldset>
                <div class="form-group">
                    <label for="progressActual" class="required">Actual value achieved</label>
                    <input type="number" id="progressActual" name="actual" class="form-control" step="0.01" min="0" required aria-describedby="progressTarget">
                    <p class="form-hint" id="progressTarget"></p>
                </div>
                <div class="mk-result" id="progressResult" aria-live="polite"></div>
                <div class="form-group">
                    <label for="progressStatus" class="required">Status</label>
                    <select id="progressStatus" name="status" class="form-control" required>
                        <?php foreach (['Not Started', 'In Progress', 'Completed', 'Delayed'] as $s): ?><option><?php echo $s; ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="progressComment">Notes (optional)</label>
                    <textarea id="progressComment" name="comment" class="form-control" rows="3" placeholder="What helped, what got in the way, what comes next"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('progressModal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Save progress</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php include 'includes/footer.php'; ?>

<script>
(function () {
    const kpis = <?php echo json_encode((object) $progress_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
    const form = document.getElementById('progressForm');
    let kpi = null;

    if (form) {
        const actual = document.getElementById('progressActual');
        const result = document.getElementById('progressResult');
        const quarter = function () { return kpi.quarters[form.elements.quarter.value]; };
        const fmt = function (n) { return n.toLocaleString(undefined, { maximumFractionDigits: 2 }); };

        const preview = function () {
            const target = quarter().target;
            const value = parseFloat(actual.value);
            result.textContent = '';
            if (!target || !isFinite(value)) return;
            const pct = Math.round(value / target * 100);
            const tone = pct >= 80 ? 'green' : (pct >= 60 ? 'amber' : 'red');
            const text = pct > 100 ? 'above target' : pct === 100 ? 'on target' : pct >= 80 ? 'nearly there' : 'below target';
            result.innerHTML = '<strong>' + pct + '%</strong> of the quarter\'s target, ' + text
                + '<div class="meter" aria-hidden="true"><div class="meter-fill tone-' + tone + '" style="width:' + Math.max(0, Math.min(pct, 100)) + '%"></div></div>';
        };
        const showQuarter = function () {
            const q = quarter();
            actual.value = q.actual === null ? '' : q.actual;
            document.getElementById('progressStatus').value = q.actual === null || !q.status ? 'In Progress' : q.status;
            document.getElementById('progressTarget').textContent = q.target
                ? 'Target for this quarter: ' + fmt(q.target) + ' ' + kpi.unit
                : 'No target was set for this quarter.' + (kpi.unit ? ' Unit: ' + kpi.unit : '');
            preview();
        };
        const openProgress = function (id) {
            kpi = kpis[id];
            if (!kpi) return;
            document.querySelectorAll('.mk-modal.show').forEach(function (m) { closeModal(m); });
            form.reset();
            document.getElementById('progressKpi').value = id;
            document.getElementById('progressTitle').textContent = 'Update progress: ' + kpi.title;
            form.querySelectorAll('[data-q-state]').forEach(function (el) {
                const q = kpi.quarters[el.dataset.qState];
                el.textContent = q.actual === null ? 'Not recorded' : fmt(q.actual) + ' recorded';
            });
            form.elements.quarter.value = <?php echo json_encode($current_quarter); ?>;
            showQuarter();
            openModal('progressModal');
        };

        actual.addEventListener('input', preview);
        form.querySelectorAll('[name="quarter"]').forEach(function (r) { r.addEventListener('change', showQuarter); });
        document.querySelectorAll('[data-progress]').forEach(function (btn) {
            btn.addEventListener('click', function () { openProgress(btn.dataset.progress); });
        });
        window.addEventListener('load', function () { openProgress(<?php echo (int) ($_GET['progress'] ?? 0); ?>); });
    }
    window.addEventListener('load', function () {
        const details = <?php echo json_encode('kpiModal' . (int) ($_GET['view'] ?? 0)); ?>;
        if (document.getElementById(details)) openModal(details);
    });
})();
</script>
