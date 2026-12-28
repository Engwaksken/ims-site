<?php
// The Executive Director's KPIs, for the Board Chair only (see includes/kpi-privacy.php).
$page_title = 'Executive Director KPIs';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/kpi-privacy.php';
require_login();

if (!kpi_is_board_chair()) {
    $_SESSION['notification'] = ['message' => "Only the Board Chair can open the Executive Director's KPIs.", 'type' => 'danger'];
    header('Location: dashboard');
    exit;
}

$year = (int)($_GET['year'] ?? date('Y'));
if ($year < 2000 || $year > (int)date('Y') + 5) {
    $year = (int)date('Y');
}

// Drafts stay with the Executive Director until they are submitted.
$roles = kpi_ed_roles($conn);
$stmt = $conn->prepare("SELECT k.*, c.category_name, u.full_name AS owner_name
    FROM kpis k JOIN users u ON u.user_id = k.user_id
    LEFT JOIN kpi_categories c ON c.category_id = k.category_id
    WHERE k.fiscal_year = ? AND k.status <> 'Draft' AND u.role IN (" . implode(',', array_fill(0, count($roles), '?')) . ")
    ORDER BY FIELD(k.status, 'Under Review', 'Submitted') DESC, k.submitted_at DESC");
$stmt->bind_param('i' . str_repeat('s', count($roles)), $year, ...$roles);
$stmt->execute();
$kpis = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$waiting = count(array_filter($kpis, fn($k) => in_array($k['status'], ['Submitted', 'Under Review'], true)));
$approved = count(array_filter($kpis, fn($k) => in_array($k['status'], ['Approved', 'Completed'], true)));
$done = array_filter(array_column($kpis, 'overall_achievement'), fn($v) => $v !== null);
$average = $done ? round(array_sum($done) / count($done), 1) . '%' : '-';
$num = fn($v): string => $v === null || $v === '' ? '-' : preg_replace('/\.0+$|(\.\d*?)0+$/', '$1', number_format((float)$v, 2));
$badge = fn(string $s): string => match ($s) {
    'Approved', 'Completed' => 'success',
    'Submitted' => 'info',
    'Under Review' => 'warning',
    'Rejected' => 'danger',
    default => 'secondary',
};

include 'includes/header.php';
?>
<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-user-shield" aria-hidden="true"></i> Executive Director KPIs</h1>
            <p>Only you and the Executive Director can see these. Open a KPI to approve it or send it back.</p>
        </div>
    </div>

    <div class="stats-grid reports-stats">
        <?php foreach ([
            ['Waiting for you', $waiting, 'bg-blue', 'fa-paper-plane'],
            ['Approved', $approved, 'bg-green', 'fa-check-circle'],
            ['Average achievement', $average, 'bg-purple', 'fa-chart-line'],
        ] as [$label, $value, $color, $icon]): ?>
        <div class="stat-card">
            <div class="stat-icon <?= $color ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i></div>
            <div class="stat-info"><span class="stat-label"><?= $label ?></span><span class="stat-value"><?= $value ?></span></div>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="card">
        <div class="card-header"><h3><i class="fas fa-list" aria-hidden="true"></i> KPIs for <?= $year ?></h3></div>
        <div class="card-body">
            <form method="GET" action="board-kpis" class="filters-bar">
                <div class="form-group">
                    <label for="bkYear">Year</label>
                    <select id="bkYear" name="year" class="form-control" onchange="this.form.submit()">
                        <?php for ($y = (int)date('Y') + 1; $y >= 2020; $y--): ?>
                        <option value="<?= $y ?>"<?= $y === $year ? ' selected' : '' ?>><?= $y ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
            </form>
            <?php if (!$kpis): ?>
            <div class="empty-state">
                <i class="fas fa-bullseye" aria-hidden="true"></i>
                <h4>No KPIs submitted for <?= $year ?></h4>
                <p>You will be notified when the Executive Director submits one.</p>
            </div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>KPI</th><th>Weight</th><th>Target</th><th>Achieved</th><th>Submitted</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($kpis as $k): $id = (int)$k['kpi_id']; $open = in_array($k['status'], ['Submitted', 'Under Review'], true); ?>
                        <tr>
                            <td><a href="view-kpi?id=<?= $id ?>"><strong><?= h($k['kpi_title']) ?></strong></a><div class="cell-muted"><?= h($k['category_name'] ?? 'No category') ?></div></td>
                            <td><?= $num($k['weight_percentage']) ?>%</td>
                            <td><?= h($num($k['target_value']) . ' ' . $k['unit_of_measure']) ?></td>
                            <td><?= $k['overall_achievement'] !== null ? $num($k['overall_achievement']) . '%' : '-' ?></td>
                            <td><?= $k['submitted_at'] ? date('j M Y', strtotime($k['submitted_at'])) : '-' ?></td>
                            <td><span class="badge badge-<?= $badge($k['status']) ?>"><?= h($k['status']) ?></span></td>
                            <td>
                                <a class="btn btn-secondary btn-sm" href="view-kpi?id=<?= $id ?>"><i class="fas fa-eye" aria-hidden="true"></i> <?= $open ? 'Review' : 'View' ?></a>
                                <?php if ($open): ?>
                                <form method="POST" action="kpi-process" data-confirm="Approve &quot;<?= h($k['kpi_title']) ?>&quot;?" data-confirm-title="Approve KPI" data-confirm-ok="Approve">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="approve"><input type="hidden" name="kpi_id" value="<?= $id ?>">
                                    <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-check" aria-hidden="true"></i> Approve</button>
                                </form>
                                <?php endif; ?>
                                <a class="btn btn-secondary btn-sm" href="export-kpi-pdf?id=<?= $id ?>"><i class="fas fa-file-pdf" aria-hidden="true"></i> Export PDF</a>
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
