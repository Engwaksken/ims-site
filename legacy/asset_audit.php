<?php
declare(strict_types=1);

/*
 * Annual asset audit.
 *   asset_audit                    every audit, and starting a new one
 *   asset_audit?id=3               check the assets of one audit
 *   asset_audit?id=3&export=pdf    its report (also csv: every asset)
 * Rules and report: includes/asset-audit.php
 */

ob_start();
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/asset-audit.php';
require_once __DIR__ . '/includes/event-summary.php'; // evs_stat_card()

check_role(['Administrator', 'Operations/Admin', 'Accountant', 'Procurement Officer']);
if (!ims_allowed('assets.manage', ['Administrator', 'Operations/Admin', 'Accountant', 'Procurement Officer'], 'Approve, assign, return and delete assets')) {
    http_response_code(403);
    exit('You do not have access to asset audits.');
}
if (!aau_ready($conn)) {
    http_response_code(500);
    exit('Asset audits are not set up. Ask an administrator to run database/migrations/2026_12_31_asset_audit.sql.');
}

$auditUser = (int)($_SESSION['user_id'] ?? 0);
$auditAdmin = ($_SESSION['role'] ?? '') === 'Administrator';
$auditId = max(0, (int)($_POST['audit_id'] ?? $_GET['id'] ?? 0));

/** Address of this page with its filters. */
$auditUrl = static function (array $params): string {
    $params = array_filter($params, static fn($v): bool => $v !== '' && $v !== 0 && $v !== null);
    return 'asset_audit' . ($params ? '?' . http_build_query($params) : '');
};
$auditText = static fn(array $from, string $key): string => is_string($from[$key] ?? null) ? trim($from[$key]) : '';

/* ---------- Actions ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals(csrf_token(), $auditText($_POST, 'csrf_token'))) {
        http_response_code(419);
        exit('Your session expired. Go back, refresh the page and try again.');
    }
    $back = $auditUrl(['id' => $auditId]);
    try {
        switch ($auditText($_POST, 'action')) {
            case 'start':
                $year = (int)($_POST['audit_year'] ?? 0);
                $auditId = aau_start($conn, $year, $auditText($_POST, 'notes'), $auditUser);
                log_action($auditUser, 'Start Asset Audit', 'asset_audits', $auditId, "Annual audit $year");
                $_SESSION['success'] = "The $year asset audit has started. Mark each asset as Found or Missing.";
                $back = $auditUrl(['id' => $auditId]);
                break;

            case 'save':
                [$saved, $clashes] = aau_save($conn, $auditId, is_array($_POST['items'] ?? null) ? $_POST['items'] : [], $auditUser);
                $_SESSION['success'] = $saved ? $saved . ' asset' . ($saved === 1 ? '' : 's') . ' saved.' : 'Nothing was changed.';
                if ($clashes) {
                    $_SESSION['error'] = 'Not saved, because someone else checked them after you opened the page: ' . implode(', ', $clashes) . '. Check what they recorded below.';
                    if (!$saved) {
                        unset($_SESSION['success']);
                    }
                }
                $result = $auditText($_POST, 'f_result');
                $back = $auditUrl([
                    'id' => $auditId, 'q' => $auditText($_POST, 'f_q'), 'category' => $auditText($_POST, 'f_category'), 'result' => $result,
                    // Saved assets leave a filtered list, so the next ones are on the first page again.
                    'p' => $result === '' ? max(1, (int)($_POST['f_p'] ?? 1)) : 0,
                ]);
                break;

            case 'add_new':
                $conn->begin_transaction();
                try {
                    aau_lock($conn, $auditId);
                    $added = aau_add_assets($conn, $auditId);
                    $conn->commit();
                } catch (Throwable $ex) {
                    $conn->rollback();
                    throw $ex;
                }
                $_SESSION['success'] = $added . ' asset' . ($added === 1 ? '' : 's') . ' added to this audit.';
                break;

            case 'complete':
                $updateRegister = !empty($_POST['update_register']);
                $updated = aau_complete($conn, $auditId, $updateRegister, $auditUser);
                log_action($auditUser, 'Complete Asset Audit', 'asset_audits', $auditId, "$updated asset records updated");
                $_SESSION['success'] = 'Audit completed.' . ($updateRegister ? " $updated asset record" . ($updated === 1 ? ' was' : 's were') . ' updated with what was found.' : '');
                break;

            case 'reopen':
                if (!$auditAdmin) {
                    throw new AauMessage('Only an Administrator can reopen an audit.');
                }
                aau_reopen($conn, $auditId);
                log_action($auditUser, 'Reopen Asset Audit', 'asset_audits', $auditId, '');
                $_SESSION['success'] = 'Audit reopened.';
                break;

            case 'cancel':
                aau_cancel($conn, $auditId);
                log_action($auditUser, 'Cancel Asset Audit', 'asset_audits', $auditId, '');
                $_SESSION['success'] = 'Audit cancelled.';
                $back = 'asset_audit';
                break;

            default:
                throw new AauMessage('Unknown action.');
        }
    } catch (Throwable $ex) {
        if (!$ex instanceof AauMessage) {
            error_log('[asset_audit] ' . $ex->getMessage());
        }
        $_SESSION['error'] = $ex instanceof AauMessage ? $ex->getMessage() : 'This could not be saved. Please try again.';
    }
    header('Location: ' . $back);
    exit;
}

/* ---------- Data ---------- */
$audit = $auditId ? aau_get($conn, $auditId) : null;
if ($auditId && !$audit) {
    $_SESSION['error'] = 'That audit no longer exists.';
    header('Location: asset_audit');
    exit;
}

if ($audit) {
    $auditItems = aau_items($conn, $auditId);
    if (($_GET['export'] ?? '') === 'pdf') {
        aau_export_pdf($audit, $auditItems);
    }
    if (($_GET['export'] ?? '') === 'csv') {
        aau_export_csv($audit, $auditItems);
    }
    $auditSum = aau_summary($auditItems);
    $auditOpen = $audit['status'] === 'Open';
    $auditNew = $auditOpen ? aau_new_count($conn, $auditId) : 0;

    $fText = $auditText($_GET, 'q');
    $fCategory = $auditText($_GET, 'category');
    $fResult = $auditText($_GET, 'result');
    $shown = array_values(array_filter($auditItems, static function (array $i) use ($fText, $fCategory, $fResult): bool {
        if ($fCategory !== '' && (trim((string)$i['category_name']) ?: 'No category') !== $fCategory) {
            return false;
        }
        if ($fResult === 'attention' ? !aau_issues($i) : ($fResult !== '' && $i['result'] !== $fResult)) {
            return false;
        }
        return $fText === '' || mb_stripos(implode(' ', [$i['asset_code'], $i['asset_name'], $i['serial_number'], $i['found_serial'],
            $i['location'], $i['found_location'], $i['assigned_to']]), $fText) !== false;
    }));
    $auditPages = max(1, (int)ceil(count($shown) / AAU_PER_PAGE));
    $auditPage = min($auditPages, max(1, (int)($_GET['p'] ?? 1)));
    $auditRows = array_slice($shown, ($auditPage - 1) * AAU_PER_PAGE, AAU_PER_PAGE);
    $auditFilters = ['id' => $auditId, 'q' => $fText, 'category' => $fCategory, 'result' => $fResult];
} else {
    $audits = aau_list($conn);
    $auditYears = array_diff(range((int)date('Y') + 1, (int)date('Y') - 5), array_map('intval', array_column($audits, 'audit_year')));
}

$success_msg = $_SESSION['success'] ?? '';
$error_msg = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

$page_title = $audit ? 'Asset Audit ' . $audit['audit_year'] : 'Annual Asset Audit';
require_once __DIR__ . '/includes/header.php';
$auditDate = static fn(?string $v): string => $v ? date('d M Y', (int)strtotime($v)) : '-';
?>
<link rel="stylesheet" href="css/assets.css?v=<?= (int)@filemtime(dirname(__DIR__) . '/public/css/assets.css') ?>">
<style>
.audit-table td { vertical-align: top; }
.audit-table .form-control { min-width: 130px; }
.audit-table .audit-remarks { min-width: 170px; }
.audit-table select[name$="[result]"] { min-width: 155px; }
.audit-save { position: sticky; bottom: 0; display: flex; gap: 10px; align-items: center; justify-content: flex-end; flex-wrap: wrap; padding: 12px 0; background: var(--surface-card, #fff); }
.audit-option { display: flex; gap: 10px; align-items: flex-start; margin: 14px 0; }
.audit-option input { width: 18px; height: 18px; flex: none; margin-top: 2px; }
</style>

<div class="assets-wrap">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-clipboard-check" aria-hidden="true"></i> <?= $audit ? 'Asset Audit ' . (int)$audit['audit_year'] : 'Annual Asset Audit' ?></h1>
            <p><?php if (!$audit): ?>Check every asset once a year and print the audit report.<?php elseif ($auditOpen): ?>In progress. Started <?= e($auditDate($audit['started_at'])) ?> by <?= e($audit['started_name'] ?: '-') ?>.<?php else: ?>Completed <?= e($auditDate($audit['completed_at'])) ?> by <?= e($audit['completed_name'] ?: '-') ?>.<?php endif; ?></p>
        </div>
        <div class="hero-actions">
            <?php if ($audit): ?>
                <a href="<?= e($auditUrl(['id' => $auditId, 'export' => 'pdf'])) ?>" class="btn btn-primary"><i class="fas fa-file-pdf" aria-hidden="true"></i> Audit Report</a>
                <a href="<?= e($auditUrl(['id' => $auditId, 'export' => 'csv'])) ?>" class="btn"><i class="fas fa-file-csv" aria-hidden="true"></i> CSV</a>
                <a href="asset_audit" class="btn"><i class="fas fa-list" aria-hidden="true"></i> All Audits</a>
            <?php elseif ($auditYears): ?>
                <button type="button" class="btn btn-primary" onclick="auditModal('startAuditModal', true)"><i class="fas fa-plus-circle" aria-hidden="true"></i> Start Annual Audit</button>
            <?php endif; ?>
            <a href="manage_assets" class="btn"><i class="fas fa-boxes-stacked" aria-hidden="true"></i> Manage Assets</a>
        </div>
    </div>

    <?php if ($success_msg): ?><div class="alert alert-success" role="status"><i class="fas fa-check-circle" aria-hidden="true"></i> <?= e($success_msg) ?></div><?php endif; ?>
    <?php if ($error_msg): ?><div class="alert alert-error" role="alert"><i class="fas fa-exclamation-circle" aria-hidden="true"></i> <?= e($error_msg) ?></div><?php endif; ?>

<?php if (!$audit): ?>
    <div class="panel">
        <div class="panel-head"><h3><i class="fas fa-list" aria-hidden="true"></i> Audits</h3></div>
        <div class="panel-body table-wrap">
            <table class="table">
                <thead><tr><th>Year</th><th>Status</th><th>Assets</th><th>Found</th><th>Missing</th><th>Not Checked</th><th>Started</th><th>Completed</th><th>Actions</th></tr></thead>
                <tbody>
                <?php if (!$audits): ?><tr><td colspan="9">No audits yet. Start the first one with "Start Annual Audit".</td></tr><?php endif; ?>
                <?php foreach ($audits as $row): ?>
                    <tr>
                        <td><a href="<?= e($auditUrl(['id' => (int)$row['audit_id']])) ?>"><strong><?= (int)$row['audit_year'] ?></strong></a></td>
                        <td><span class="badge <?= $row['status'] === 'Open' ? 'badge-pending' : 'badge-available' ?>"><?= $row['status'] === 'Open' ? 'In progress' : 'Completed' ?></span></td>
                        <td><?= number_format((int)$row['total']) ?></td>
                        <td><?= number_format((int)$row['found']) ?></td>
                        <td><?= number_format((int)$row['missing']) ?></td>
                        <td><?= number_format((int)$row['unchecked']) ?></td>
                        <td><?= e($auditDate($row['started_at'])) ?><br><span class="note"><?= e($row['started_name'] ?: '-') ?></span></td>
                        <td><?= e($auditDate($row['completed_at'])) ?><?php if ($row['completed_name']): ?><br><span class="note"><?= e($row['completed_name']) ?></span><?php endif; ?></td>
                        <td>
                            <div class="actions">
                                <a class="btn btn-sm btn-gray" href="<?= e($auditUrl(['id' => (int)$row['audit_id']])) ?>"><i class="fas fa-eye" aria-hidden="true"></i> <?= $row['status'] === 'Open' ? 'Continue' : 'View' ?></a>
                                <a class="btn btn-sm btn-red" href="<?= e($auditUrl(['id' => (int)$row['audit_id'], 'export' => 'pdf'])) ?>"><i class="fas fa-file-pdf" aria-hidden="true"></i> Audit Report</a>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="modal" id="startAuditModal" role="dialog" aria-modal="true" aria-labelledby="startAuditTitle">
    <div class="modal-card modal-sm">
        <div class="modal-head">
            <h3 id="startAuditTitle">Start Annual Audit</h3>
            <button type="button" class="modal-close" aria-label="Close" onclick="auditModal('startAuditModal', false)"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST" action="asset_audit">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="start">
                <p class="note">Every asset still in use is added to the audit. Offloaded and disposed assets are left out.</p>
                <div class="form-group full">
                    <label class="form-label" for="audit_year">Audit Year *</label>
                    <select name="audit_year" id="audit_year" class="form-control" required>
                        <?php foreach ($auditYears as $year): ?><option<?= $year === (int)date('Y') ? ' selected' : '' ?>><?= $year ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group full">
                    <label class="form-label" for="audit_notes">Notes for the report (optional)</label>
                    <textarea name="notes" id="audit_notes" class="form-control" maxlength="2000" placeholder="For example who is on the audit team"></textarea>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-gray" onclick="auditModal('startAuditModal', false)">Cancel</button>
                    <button type="submit" class="btn btn-dark"><i class="fas fa-clipboard-check" aria-hidden="true"></i> Start Audit</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php else: ?>
    <div class="stats-grid reports-stats">
        <?php $s = $auditSum['all']; ?>
        <?= evs_stat_card('fa-boxes-stacked', 'blue', 'Assets', number_format($s['total']), $s['checked_percent'] . '% checked') ?>
        <?= evs_stat_card('fa-check', 'green', 'Found', number_format($s['found'])) ?>
        <?= evs_stat_card('fa-circle-question', 'red', 'Missing', number_format($s['missing'])) ?>
        <?= evs_stat_card('fa-clock', 'slate', 'Not Checked', number_format($s['unchecked'])) ?>
        <?= evs_stat_card('fa-triangle-exclamation', 'amber', 'Need Attention', number_format($s['attention'])) ?>
    </div>

    <?php if ($auditNew > 0): ?>
        <div class="alert alert-warning">
            <form method="POST" action="asset_audit">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_new"><input type="hidden" name="audit_id" value="<?= $auditId ?>">
                <i class="fas fa-circle-info" aria-hidden="true"></i> <?= $auditNew ?> asset<?= $auditNew === 1 ? ' was' : 's were' ?> registered since this audit started.
                <button type="submit" class="btn btn-sm btn-dark">Add to this audit</button>
            </form>
        </div>
    <?php endif; ?>

    <div class="panel">
        <div class="panel-body">
            <form method="GET" action="asset_audit" class="filters-bar" role="search">
                <input type="hidden" name="id" value="<?= $auditId ?>">
                <div class="form-group filters-grow">
                    <label class="form-label" for="audit_q">Search</label>
                    <input type="search" name="q" id="audit_q" class="form-control" value="<?= e($fText) ?>" placeholder="Asset, number, serial, location or person">
                </div>
                <div class="form-group">
                    <label class="form-label" for="audit_category">Category</label>
                    <select name="category" id="audit_category" class="form-control">
                        <option value="">All categories</option>
                        <?php foreach (array_keys($auditSum['categories']) as $name): ?><option value="<?= e($name) ?>"<?= (string)$name === $fCategory ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="audit_result">Result</label>
                    <select name="result" id="audit_result" class="form-control">
                        <option value="">All results</option>
                        <?php foreach (AAU_RESULTS as $name): ?><option<?= $name === $fResult ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
                        <option value="attention"<?= $fResult === 'attention' ? ' selected' : '' ?>>Need attention</option>
                    </select>
                </div>
                <div class="filters-actions">
                    <button type="submit" class="btn btn-dark"><i class="fas fa-search" aria-hidden="true"></i> Search</button>
                    <a href="<?= e($auditUrl(['id' => $auditId])) ?>" class="btn btn-gray">Reset</a>
                </div>
            </form>

            <form method="POST" action="asset_audit" id="auditForm">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save"><input type="hidden" name="audit_id" value="<?= $auditId ?>">
                <input type="hidden" name="f_q" value="<?= e($fText) ?>"><input type="hidden" name="f_category" value="<?= e($fCategory) ?>">
                <input type="hidden" name="f_result" value="<?= e($fResult) ?>"><input type="hidden" name="f_p" value="<?= $auditPage ?>">
                <div class="table-wrap">
                    <table class="table audit-table" data-no-paginate data-no-row-menu>
                        <thead><tr><th>Asset</th><th>Register Says</th><th>Result</th><th>Location Found</th><th>Condition</th><th>Serial Number</th><th>Remarks</th></tr></thead>
                        <tbody>
                        <?php if (!$auditRows): ?><tr><td colspan="7">No assets match.</td></tr><?php endif; ?>
                        <?php foreach ($auditRows as $row):
                            $v = aau_form_values($row);
                            $n = 'items[' . (int)$row['item_id'] . ']';
                            $label = $row['asset_name'] . ' ' . $row['asset_code'];
                            $issues = aau_issues($row); ?>
                            <tr>
                                <td><strong><?= e($row['asset_name']) ?></strong><br><span class="note"><?= e($row['asset_code']) ?>, <?= e($row['category_name'] ?: 'No category') ?></span>
                                    <?php foreach ($issues as $issue): ?><br><span class="badge badge-rejected"><?= e($issue) ?></span><?php endforeach; ?></td>
                                <td>Location: <?= e($row['location'] ?: '-') ?><br>Serial: <?= e($row['serial_number'] ?: '-') ?><br>With: <?= e($row['assigned_to'] ?: '-') ?></td>
                                <?php if ($auditOpen): ?>
                                    <td><input type="hidden" name="<?= $n ?>[was]" value="<?= aau_stamp($v) ?>">
                                        <select name="<?= $n ?>[result]" class="form-control" aria-label="Result for <?= e($label) ?>">
                                            <?php foreach (AAU_RESULTS as $name): ?><option<?= $name === $v['result'] ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
                                        </select>
                                        <?php if ($row['checked_name']): ?><span class="note"><?= e($row['checked_name']) ?>, <?= e($auditDate($row['checked_at'])) ?></span><?php endif; ?></td>
                                    <td><input name="<?= $n ?>[location]" class="form-control" maxlength="150" list="auditLocations" placeholder="Where it is now" value="<?= e($v['location']) ?>" aria-label="Location of <?= e($label) ?>"></td>
                                    <td><select name="<?= $n ?>[condition]" class="form-control" aria-label="Condition of <?= e($label) ?>">
                                            <?php foreach (AAU_CONDITIONS as $name): ?><option<?= $name === $v['condition'] ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
                                        </select></td>
                                    <td><input name="<?= $n ?>[serial]" class="form-control" maxlength="100" value="<?= e($v['serial']) ?>" aria-label="Serial number of <?= e($label) ?>"<?= asset_needs_serial($row['category_name'], $row['asset_name']) ? ' placeholder="On the device label"' : ' placeholder="If it has one"' ?>></td>
                                    <td><input name="<?= $n ?>[remarks]" class="form-control audit-remarks" maxlength="500" placeholder="Anything to note" value="<?= e($v['remarks']) ?>" aria-label="Remarks on <?= e($label) ?>"></td>
                                <?php else: ?>
                                    <td><span class="badge <?= ['Found' => 'badge-available', 'Missing' => 'badge-rejected'][$row['result']] ?? 'badge-pending' ?>"><?= e($row['result']) ?></span>
                                        <?php if ($row['checked_name']): ?><br><span class="note"><?= e($row['checked_name']) ?>, <?= e($auditDate($row['checked_at'])) ?></span><?php endif; ?></td>
                                    <td><?= e($row['found_location'] ?: '-') ?></td><td><?= e($row['found_condition'] ?: '-') ?></td>
                                    <td><?= e($row['found_serial'] ?: '-') ?></td><td><?= e($row['remarks'] ?: '-') ?></td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="audit-save">
                    <?php if ($auditPage > 1): ?><a class="btn btn-gray" href="<?= e($auditUrl($auditFilters + ['p' => $auditPage - 1])) ?>">Previous</a><?php endif; ?>
                    <span class="note">Page <?= $auditPage ?> of <?= $auditPages ?>, <?= number_format(count($shown)) ?> asset<?= count($shown) === 1 ? '' : 's' ?></span>
                    <?php if ($auditPage < $auditPages): ?><a class="btn btn-gray" href="<?= e($auditUrl($auditFilters + ['p' => $auditPage + 1])) ?>">Next</a><?php endif; ?>
                    <?php if ($auditOpen && $auditRows): ?><button type="submit" class="btn btn-dark"><i class="fas fa-save" aria-hidden="true"></i> Save This Page</button><?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head"><h3><?= $auditOpen ? 'Finish This Audit' : 'Audit Completed' ?></h3></div>
        <div class="panel-body">
        <?php if ($auditOpen): ?>
            <form method="POST" action="asset_audit" data-audit-finish onsubmit="return confirm('Complete this audit? <?= (int)$s['unchecked'] ?> of <?= (int)$s['total'] ?> assets are not checked yet.');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="complete"><input type="hidden" name="audit_id" value="<?= $auditId ?>">
                <p>Completing locks the checks above. Assets not checked are reported as not checked.</p>
                <label class="audit-option"><input type="checkbox" name="update_register" value="1" checked>
                    <span>Update the asset register with the locations, conditions and serial numbers found. Missing assets are not removed from the register.</span></label>
                <button type="submit" class="btn btn-green"><i class="fas fa-check-circle" aria-hidden="true"></i> Complete Audit</button>
            </form>
            <?php if ($s['unchecked'] === $s['total']): ?>
                <form method="POST" action="asset_audit" style="margin-top:12px" onsubmit="return confirm('Cancel this audit? It is removed from the list.');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="cancel"><input type="hidden" name="audit_id" value="<?= $auditId ?>">
                    <button type="submit" class="btn btn-gray">Cancel this audit (started by mistake)</button>
                </form>
            <?php endif; ?>
        <?php else: ?>
            <p>The checks are locked. Use "Audit Report" above to download the report with places to sign.</p>
            <?php if ($auditAdmin): ?>
                <form method="POST" action="asset_audit" onsubmit="return confirm('Reopen this audit so checks can be changed?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="reopen"><input type="hidden" name="audit_id" value="<?= $auditId ?>">
                    <button type="submit" class="btn btn-gray"><i class="fas fa-rotate-left" aria-hidden="true"></i> Reopen Audit</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
        </div>
    </div>
</div>
<datalist id="auditLocations"><?php foreach (asset_known_locations($conn) as $place): ?><option value="<?= e($place) ?>"></option><?php endforeach; ?></datalist>
<?php endif; ?>

<script>
function auditModal(id, open) { document.getElementById(id).classList.toggle('show', open); }
(function () {
    // Warn before leaving with checks that are not saved.
    var form = document.getElementById('auditForm');
    if (!form) { return; }
    var changed = false;
    form.addEventListener('input', function () { changed = true; });
    form.addEventListener('submit', function () { changed = false; });
    window.addEventListener('beforeunload', function (e) { if (changed) { e.preventDefault(); e.returnValue = ''; } });
})();
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
