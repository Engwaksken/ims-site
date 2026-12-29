<?php
/*
|--------------------------------------------------------------------------
| Create KPI (also serves edit-kpi?id=N in edit mode)
|--------------------------------------------------------------------------
| One guided page instead of hidden tabs and confirm() pop-ups:
|  1. what you will achieve (category guidance + example KPIs to start from)
|  2. how it is measured (unit suggestions, annual target, weight with the
|     weight still free this year shown live)
|  3. quarterly targets, split automatically (evenly, or the same every
|     quarter for rates/percentages) or set by hand.
| "Save draft" never needs the whole form; "Submit" is checked in full by
| kpi-process.php, which sends the person back here with what they typed.
| Staff whose profile has no department yet choose one here.
*/
$kpi_edit_id = isset($kpi_edit_id) ? (int) $kpi_edit_id : 0;
$page_title = $kpi_edit_id > 0 ? 'Edit KPI' : 'Create KPI';
include_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/departments.php';

$current_user_id = (int) ($_SESSION['user_id'] ?? 0);

// Department and supervisor from the employee profile (either may be missing).
$profile = null;
$stmt = $conn->prepare("SELECT ed.department_id, d.department_name, ed.supervisor_id, s.full_name AS supervisor_name
    FROM employee_directory ed
    LEFT JOIN departments d ON ed.department_id = d.department_id
    LEFT JOIN users s ON s.user_id = ed.supervisor_id
    WHERE ed.user_id = ?
    ORDER BY ed.employee_id DESC
    LIMIT 1");
if ($stmt) {
    $stmt->bind_param('i', $current_user_id);
    $stmt->execute();
    $profile = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}
require_once __DIR__ . '/includes/kpi-privacy.php';
if ($profile && kpi_is_private($conn, $current_user_id)) {
    $profile['supervisor_name'] = '';
}
$has_department = $profile && !empty($profile['department_id']) && !empty($profile['department_name']);

// Edit mode: the owner's own Draft / Rejected KPI only.
$editing_kpi = null;
if ($kpi_edit_id > 0) {
    $stmt = $conn->prepare("SELECT * FROM kpis WHERE kpi_id = ? AND user_id = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param('ii', $kpi_edit_id, $current_user_id);
        $stmt->execute();
        $editing_kpi = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
    if (!$editing_kpi) {
        send_notification($current_user_id, 'KPI not found or you do not have permission to edit it', 'danger');
        header("Location: my-kpis");
        exit();
    }
    if (!in_array($editing_kpi['status'], ['Draft', 'Rejected'], true)) {
        send_notification($current_user_id, 'Only draft or rejected KPIs can be edited', 'warning');
        header("Location: view-kpi?id=" . (int) $editing_kpi['kpi_id']);
        exit();
    }
}

$departments = $has_department ? [] : dept_list($conn);
$categories = kpi_category_list($conn);
$current_year = (int) date('Y');

// Values to show: what was just typed (after a failed save), else the KPI being edited.
$old = $_SESSION['kpi_form_old'] ?? null;
unset($_SESSION['kpi_form_old']);
if (is_array($old) && (int) ($old['kpi_id'] ?? 0) !== $kpi_edit_id) {
    $old = null;
}
$src = $old ?? ($editing_kpi ?: []);
$val = static fn(string $k, $default = '') => (string) ($src[$k] ?? $default);
$num = static function (string $k) use ($src): string {
    if (!isset($src[$k]) || $src[$k] === '' || $src[$k] === null) {
        return '';
    }
    $n = (float) $src[$k];
    return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
};
$sel_year = (int) ($src['fiscal_year'] ?? $current_year);
$years = array_unique([$current_year, $current_year + 1, $sel_year]);
sort($years);

// Guess the quarter mode of an existing KPI so editing shows it the same way.
$quarter_mode = (string) ($src['quarter_mode'] ?? '');
if ($quarter_mode === '') {
    $t = (float) ($src['target_value'] ?? 0);
    $q = array_map(fn($i) => (float) ($src["q{$i}_target"] ?? 0), [1, 2, 3, 4]);
    if ($t <= 0 || !array_filter($q)) {
        $quarter_mode = 'even';
    } elseif (count(array_unique(array_map(fn($x) => round($x, 2), $q))) === 1 && abs($q[0] - $t) < 0.01) {
        $quarter_mode = 'same';
    } elseif (abs(array_sum($q) - $t) < 0.05 && max($q) - min($q) < 0.02) {
        $quarter_mode = 'even';
    } else {
        $quarter_mode = 'custom';
    }
}

// The person's other KPIs per year, for the weight budget.
$others = [];
$stmt = $conn->prepare("SELECT kpi_id, kpi_title, fiscal_year, weight_percentage, status FROM kpis
    WHERE user_id = ? AND kpi_id <> ? AND status <> 'Rejected' AND fiscal_year IN (?, ?, ?) ORDER BY created_at");
if ($stmt) {
    $y0 = $years[0];
    $y1 = $years[1] ?? $years[0];
    $y2 = $years[2] ?? $years[0];
    $stmt->bind_param('iiiii', $current_user_id, $kpi_edit_id, $y0, $y1, $y2);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $others[(int) $r['fiscal_year']][] = [
            'title' => (string) $r['kpi_title'],
            'weight' => (float) $r['weight_percentage'],
            'status' => (string) $r['status'],
        ];
    }
    $stmt->close();
}

$cat_help = [];
foreach ($categories as $c) {
    $cat_help[(int) $c['category_id']] = (string) ($c['description'] ?? '');
}

$examples = [
    ['label' => 'People trained / reached', 'title' => 'Train 200 young people in digital skills', 'measure' => 'Number of participants who complete the full training, counted from the attendance registers and participant records in the IMS.', 'unit' => 'people', 'target' => 200, 'mode' => 'even'],
    ['label' => 'Reports on time', 'title' => 'Submit all donor and management reports on time', 'measure' => 'Share of reports submitted on or before the deadline, checked against the reporting calendar.', 'unit' => '%', 'target' => 100, 'mode' => 'same'],
    ['label' => 'Budget control', 'title' => 'Keep project spending within 10% of the approved budget', 'measure' => 'Budget variance from the quarterly finance report (actual spend compared with budget).', 'unit' => '% variance', 'target' => 10, 'mode' => 'same'],
    ['label' => 'New partners / funding', 'title' => 'Secure 3 new funding partnerships', 'measure' => 'Signed agreements or award letters with new partners, filed in the partner records.', 'unit' => 'partnerships', 'target' => 3, 'mode' => 'custom', 'q' => [0, 1, 1, 1]],
    ['label' => 'Content published', 'title' => 'Publish 48 impact stories across our channels', 'measure' => 'Stories published on the website and social media, counted from the content calendar.', 'unit' => 'stories', 'target' => 48, 'mode' => 'even'],
    ['label' => 'Turnaround time', 'title' => 'Resolve IT support tickets within 2 working days', 'measure' => 'Share of tickets closed within 2 working days, from IT Support in the IMS.', 'unit' => '%', 'target' => 90, 'mode' => 'same'],
    ['label' => 'Personal development', 'title' => 'Complete 2 professional development courses', 'measure' => 'Certificates of completion shared with HR.', 'unit' => 'courses', 'target' => 2, 'mode' => 'custom', 'q' => [0, 1, 0, 1]],
];
// What the KPI can support, for each year on the form (performance.php).
require_once __DIR__ . '/includes/performance.php';
$link_department = (int) ($profile['department_id'] ?? 0) ?: (int) ($src['department_id'] ?? 0);
$links = [];
foreach (pm_ensure_schema($conn) ? $years : [] as $y) {
    foreach (pm_kpi_link_options($conn, $link_department, (int) $y) as $o) {
        $links[$o['item_id']] = $o + ['years' => []];
        $links[$o['item_id']]['years'][] = (int) $y;
    }
}
$json = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>

<style>
.kpi-layout { display: grid; grid-template-columns: minmax(0, 1fr) 320px; gap: 20px; align-items: start; }
.kpi-side { position: sticky; top: 84px; display: grid; gap: 16px; }
.kpi-step { background: var(--surface-card); border: 1px solid var(--border); border-radius: var(--radius-md); padding: 22px; }
.kpi-step h3 { display: flex; align-items: center; gap: 10px; font-size: 17px; margin: 0 0 4px; }
.kpi-step .step-num { display: inline-grid; place-items: center; width: 28px; height: 28px; border-radius: 50%; background: var(--brand-600); color: #fff; font-size: 14px; font-weight: 700; flex: none; }
.kpi-step .step-lead { color: var(--ink-500, #64748b); margin: 0 0 16px 38px; font-size: 14px; }
.kpi-hint { font-size: 13px; color: var(--ink-500, #64748b); margin-top: 5px; }
.kpi-examples { display: flex; flex-wrap: wrap; gap: 8px; margin: 6px 0 4px; }
.kpi-chip { border: 1px solid var(--border); background: var(--surface-hover); border-radius: 999px; padding: 6px 12px; font-size: 13px; cursor: pointer; color: inherit; }
.kpi-chip:hover, .kpi-chip:focus-visible { border-color: var(--brand-600); color: var(--brand-700); }
.kpi-cat-help { margin-top: 6px; padding: 8px 10px; border-radius: var(--radius-sm); background: var(--surface-hover); font-size: 13px; }
.kpi-cat-help:empty { display: none; }
.kpi-modes { display: grid; gap: 8px; margin-bottom: 14px; }
.kpi-mode { display: flex; gap: 10px; align-items: flex-start; padding: 10px 12px; border: 1px solid var(--border); border-radius: var(--radius-sm); cursor: pointer; }
.kpi-mode:has(input:checked) { border-color: var(--brand-600); background: var(--surface-hover); }
.kpi-mode input { margin-top: 3px; }
.kpi-mode small { display: block; color: var(--ink-500, #64748b); }
.kpi-quarters { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
.kpi-quarters label { font-weight: 600; font-size: 13px; }
.kpi-quarters input[readonly] { background: var(--surface-hover); }
.kpi-qcheck { margin-top: 12px; padding: 10px 12px; border-radius: var(--radius-sm); font-size: 14px; background: var(--surface-hover); }
.kpi-qcheck.is-off { background: var(--amber-bg); border: 1px solid var(--amber-border); }
#kpiFormError[hidden] { display: none; }
.kpi-actions { display: flex; flex-wrap: wrap; gap: 10px; justify-content: flex-end; margin-top: 16px; }
.kpi-budget-bar { height: 10px; border-radius: 999px; background: var(--surface-hover); overflow: hidden; display: flex; margin: 8px 0; }
.kpi-budget-bar span { display: block; height: 100%; }
.kpi-budget-bar .used { background: var(--brand-600); }
.kpi-budget-bar .this { background: var(--green-fg, #16a34a); }
.kpi-budget-bar .over { background: var(--red-fg, #dc2626); }
.kpi-budget-list { list-style: none; padding: 0; margin: 8px 0 0; font-size: 13px; display: grid; grid-template-columns: minmax(0, 1fr); gap: 4px; }
.kpi-budget-list li { display: flex; justify-content: space-between; gap: 8px; }
.kpi-budget-list li span:first-child { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.kpi-tips { font-size: 13px; padding-left: 18px; margin: 6px 0 0; display: grid; gap: 4px; }
@media (max-width: 980px) { .kpi-layout { grid-template-columns: 1fr; } .kpi-side { position: static; } }
@media (max-width: 560px) { .kpi-quarters { grid-template-columns: repeat(2, minmax(0, 1fr)); } .kpi-step .step-lead { margin-left: 0; } }
</style>

<div class="page-stack">
<div class="page-hero">
    <div>
        <h1><i class="fas fa-bullseye" aria-hidden="true"></i> <?php echo $editing_kpi ? 'Edit KPI' : 'Set a KPI'; ?></h1>
        <p>Three short steps. You can save a draft at any point and come back later.</p>
    </div>
    <div class="hero-actions">
        <a href="my-kpis" class="btn"><i class="fas fa-arrow-left" aria-hidden="true"></i> My KPIs</a>
    </div>
</div>

<?php if ($editing_kpi && $editing_kpi['status'] === 'Rejected' && !empty($editing_kpi['rejection_reason'])): ?>
<div class="alert alert-warning"><i class="fas fa-comment-dots" aria-hidden="true"></i> <strong>Reviewer feedback:</strong> <?php echo h($editing_kpi['rejection_reason']); ?></div>
<?php endif; ?>

<form method="POST" action="kpi-process" id="kpiForm" novalidate>
    <input type="hidden" name="action" value="<?php echo $editing_kpi ? 'update' : 'create'; ?>">
    <?php if ($editing_kpi): ?><input type="hidden" name="kpi_id" value="<?php echo (int) $editing_kpi['kpi_id']; ?>"><?php endif; ?>

    <div class="kpi-layout">
    <div>
        <div data-tab-group="kpi-form" data-tab-open="1. The result">
        <!-- Step 1 -->
        <section class="kpi-step" data-tab-name="1. The result" aria-labelledby="step1">
            <h3 id="step1"><span class="step-num">1</span> What will you achieve?</h3>
            <p class="step-lead">One clear result you are responsible for this year. Start from an example if you like, then make it yours.</p>

            <?php if (!$editing_kpi): ?>
            <div class="form-group">
                <span class="kpi-hint" id="exLabel">Start from an example:</span>
                <div class="kpi-examples" role="group" aria-labelledby="exLabel">
                    <?php foreach ($examples as $i => $ex): ?>
                        <button type="button" class="kpi-chip" data-example="<?php echo $i; ?>"><?php echo h($ex['label']); ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <div class="form-row">
                <div class="form-group">
                    <label for="fiscal_year" class="required">Year</label>
                    <select id="fiscal_year" name="fiscal_year" class="form-control" required>
                        <?php foreach ($years as $y): ?>
                            <option value="<?php echo $y; ?>"<?php echo $y === $sel_year ? ' selected' : ''; ?>><?php echo $y; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="category_id" class="required">Category</label>
                    <select id="category_id" name="category_id" class="form-control" required>
                        <option value="">Choose a category</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?php echo (int) $cat['category_id']; ?>"<?php echo (int) $val('category_id') === (int) $cat['category_id'] ? ' selected' : ''; ?>><?php echo h($cat['category_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="kpi-cat-help" id="catHelp" aria-live="polite"></div>
                </div>
            </div>

            <?php if (!$has_department): ?>
            <div class="form-group">
                <label for="department_id"<?php echo $departments ? ' class="required"' : ''; ?>>Your department</label>
                <?php if ($departments): ?>
                    <select id="department_id" name="department_id" class="form-control" required>
                        <option value="">Choose your department</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?php echo (int) $d['department_id']; ?>"<?php echo (int) $val('department_id', $editing_kpi['department_id'] ?? 0) === (int) $d['department_id'] ? ' selected' : ''; ?>><?php echo h($d['department_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="kpi-hint">Your employee profile has no department yet, so choose it here. Please also add it to <a href="my-profile">your profile</a>.</div>
                <?php else: ?>
                    <div class="alert alert-warning" style="margin:0">HR has not set up departments yet. You can save drafts now; ask HR to add departments before you submit.</div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <div class="form-group">
                <label for="kpi_title" class="required">KPI</label>
                <input type="text" id="kpi_title" name="kpi_title" class="form-control" maxlength="200" required
                       value="<?php echo h($val('kpi_title')); ?>" placeholder="Start with an action and a number, e.g. Train 200 young people in digital skills">
                <div class="kpi-hint">Good KPIs say what changes and by how much: "Increase ... to ...", "Deliver ...", "Reduce ... by ...".</div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label for="plan_item_id">What it supports</label>
                    <select id="plan_item_id" name="plan_item_id" class="form-control">
                        <option value="">Not linked yet</option>
                        <?php foreach ($links as $o): ?>
                            <option value="<?php echo (int) $o['item_id']; ?>" data-years="<?php echo implode(',', $o['years']); ?>"<?php echo (int) $val('plan_item_id') === (int) $o['item_id'] ? ' selected' : ''; ?>><?php echo h(($o['kind'] === 'Objective' ? 'Strategic objective: ' : '') . pm_item_label($o) . ($o['unit'] !== '' ? ' (' . $o['unit'] . ')' : '')); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="kpi-hint"><?php echo $links ? 'The deliverable of your department\'s work plan, or the strategic objective, that this KPI helps to reach.' : 'Your department has no approved work plan yet. You can link the KPI later.'; ?></div>
                </div>
                <div class="form-group">
                    <label for="link_mode">How it counts there</label>
                    <select id="link_mode" name="link_mode" class="form-control">
                        <?php foreach (PM_LINK_MODES as $m => $label): ?><option value="<?php echo $m; ?>"<?php echo $val('link_mode', 'percent') === $m ? ' selected' : ''; ?>><?php echo h($label); ?></option><?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-group">
                <label for="kpi_description">Why it matters <span class="kpi-hint">(optional)</span></label>
                <textarea id="kpi_description" name="kpi_description" class="form-control" rows="2" placeholder="Which project, programme or goal does this support?"><?php echo h($val('kpi_description')); ?></textarea>
            </div>
            <div class="kpi-actions"><button type="button" class="btn btn-secondary" data-next="step2">Next step <i class="fas fa-arrow-right" aria-hidden="true"></i></button></div>
        </section>

        <!-- Step 2 -->
        <section class="kpi-step" data-tab-name="2. How it is measured" aria-labelledby="step2">
            <h3 id="step2"><span class="step-num">2</span> How will it be measured?</h3>
            <p class="step-lead">Your reviewer needs to be able to check the result at the end of each quarter.</p>

            <div class="form-group">
                <label for="measurement_criteria" class="required">How you will measure it</label>
                <textarea id="measurement_criteria" name="measurement_criteria" class="form-control" rows="2" required
                          placeholder="What will you count, and where does the number come from? e.g. attendance registers, finance report, IMS records"><?php echo h($val('measurement_criteria')); ?></textarea>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label for="target_value" class="required">Target for the year</label>
                    <input type="number" id="target_value" name="target_value" class="form-control" min="0" step="any" inputmode="decimal" required value="<?php echo h($num('target_value')); ?>" placeholder="e.g. 200">
                </div>
                <div class="form-group">
                    <label for="unit_of_measure" class="required">Measured in</label>
                    <input type="text" id="unit_of_measure" name="unit_of_measure" class="form-control" maxlength="50" required list="unitList"
                           value="<?php echo h($val('unit_of_measure')); ?>" placeholder="e.g. people, %, reports">
                    <datalist id="unitList">
                        <option value="%"><option value="people"><option value="participants"><option value="reports"><option value="activities">
                        <option value="partnerships"><option value="UGX"><option value="days"><option value="sessions"><option value="stories">
                    </datalist>
                </div>
                <div class="form-group">
                    <label for="weight_percentage" class="required">Weight (%)</label>
                    <input type="number" id="weight_percentage" name="weight_percentage" class="form-control" min="0" max="100" step="any" inputmode="decimal" required value="<?php echo h($num('weight_percentage')); ?>" placeholder="e.g. 20">
                    <div class="kpi-hint" id="weightHint">How much this KPI counts towards your year. All your KPIs together make 100%.</div>
                </div>
            </div>
            <div class="kpi-actions"><button type="button" class="btn btn-secondary" data-next="step3">Next step <i class="fas fa-arrow-right" aria-hidden="true"></i></button></div>
        </section>

        <!-- Step 3 -->
        <section class="kpi-step" data-tab-name="3. Quarterly targets" aria-labelledby="step3">
            <h3 id="step3"><span class="step-num">3</span> Quarterly targets</h3>
            <p class="step-lead">What you expect to reach each quarter. Choose how to split the year; we fill the numbers in for you.</p>

            <div class="kpi-modes" role="radiogroup" aria-label="How to split the target">
                <label class="kpi-mode"><input type="radio" name="quarter_mode" value="even"<?php echo $quarter_mode === 'even' ? ' checked' : ''; ?>>
                    <span><strong>Split the year evenly</strong><small>For totals that add up, e.g. 200 people = 50 each quarter.</small></span></label>
                <label class="kpi-mode"><input type="radio" name="quarter_mode" value="same"<?php echo $quarter_mode === 'same' ? ' checked' : ''; ?>>
                    <span><strong>Same target every quarter</strong><small>For rates and percentages, e.g. 100% of reports on time, every quarter.</small></span></label>
                <label class="kpi-mode"><input type="radio" name="quarter_mode" value="custom"<?php echo $quarter_mode === 'custom' ? ' checked' : ''; ?>>
                    <span><strong>I will set each quarter</strong><small>When the work is seasonal or starts later in the year.</small></span></label>
            </div>

            <div class="kpi-quarters">
                <?php foreach ([1 => 'Q1 (Jan-Mar)', 2 => 'Q2 (Apr-Jun)', 3 => 'Q3 (Jul-Sep)', 4 => 'Q4 (Oct-Dec)'] as $i => $label): ?>
                    <div class="form-group">
                        <label for="q<?php echo $i; ?>_target"><?php echo $label; ?></label>
                        <input type="number" id="q<?php echo $i; ?>_target" name="q<?php echo $i; ?>_target" class="form-control" min="0" step="any" inputmode="decimal" value="<?php echo h($num("q{$i}_target")); ?>">
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="kpi-qcheck" id="qCheck" aria-live="polite"></div>
        </section>
        </div>
        <div id="kpiFormError" class="alert alert-danger" role="alert" data-persist hidden style="margin-top:14px"></div>
        <div class="kpi-actions">
            <a href="my-kpis" class="btn btn-secondary">Cancel</a>
            <button type="submit" name="save_draft" value="1" class="btn btn-secondary" formnovalidate><i class="fas fa-save" aria-hidden="true"></i> Save draft</button>
            <?php if (!$editing_kpi): ?>
            <button type="submit" name="save_and_new" value="1" class="btn btn-secondary" formnovalidate><i class="fas fa-plus" aria-hidden="true"></i> Save draft &amp; add another</button>
            <?php endif; ?>
            <button type="submit" name="submit_kpi" value="1" class="btn btn-primary"><i class="fas fa-paper-plane" aria-hidden="true"></i> Submit for review</button>
        </div>
    </div>

    <aside class="kpi-side" aria-label="Your KPI plan">
        <div class="card">
            <div class="card-body">
                <strong><i class="fas fa-scale-balanced" aria-hidden="true"></i> Your <span id="budgetYear"><?php echo $sel_year; ?></span> weights</strong>
                <div class="kpi-budget-bar" aria-hidden="true"><span class="used" id="barUsed"></span><span class="this" id="barThis"></span><span class="over" id="barOver"></span></div>
                <div id="budgetText" style="font-size:14px"></div>
                <ul class="kpi-budget-list" id="budgetList"></ul>
            </div>
        </div>
        <div class="card">
            <div class="card-body" style="font-size:14px">
                <strong><i class="fas fa-route" aria-hidden="true"></i> What happens next</strong>
                <ol class="kpi-tips">
                    <li>Submit each KPI for review<?php echo !empty($profile['supervisor_name']) ? ' - <strong>' . h($profile['supervisor_name']) . '</strong> (your supervisor) is notified' : ''; ?>.</li>
                    <li><?php echo kpi_is_private($conn, $current_user_id) ? 'The Board Chair, the only other person who can see it,' : 'Your reviewer'; ?> approves it or sends it back with comments.</li>
                    <li>Each quarter, record your actual result on the KPI.</li>
                </ol>
                <strong style="display:block;margin-top:12px"><i class="fas fa-lightbulb" aria-hidden="true"></i> Tips</strong>
                <ul class="kpi-tips">
                    <li>Most roles need 3 to 6 KPIs.</li>
                    <li>Give your most important KPI the biggest weight.</li>
                    <li>Use a number you can actually find at quarter end.</li>
                </ul>
            </div>
        </div>
    </aside>
    </div>
</form>
</div>

<script>
(function () {
    var form = document.getElementById('kpiForm');
    var $ = function (id) { return document.getElementById(id); };
    var examples = <?php echo json_encode($examples, $json); ?>;
    var others = <?php echo json_encode((object) $others, $json); ?>;
    var catHelp = <?php echo json_encode((object) $cat_help, $json); ?>;
    var q = [1, 2, 3, 4].map(function (i) { return $('q' + i + '_target'); });
    var num = function (el) { var v = parseFloat(el.value); return isFinite(v) ? v : 0; };
    var fmt = function (n) { return (Math.round(n * 100) / 100).toLocaleString(); };
    var mode = function () { var m = form.querySelector('input[name=quarter_mode]:checked'); return m ? m.value : 'custom'; };

    function splitQuarters() {
        var annual = num($('target_value'));
        var m = mode();
        q.forEach(function (el) { el.readOnly = m !== 'custom'; });
        if (m === 'custom' || $('target_value').value === '') { return; }
        if (m === 'same') {
            q.forEach(function (el) { el.value = annual; });
        } else {
            // Even split that still adds up exactly (any remainder goes to Q4).
            var each = Math.floor(annual / 4 * 100) / 100;
            q.forEach(function (el, i) { el.value = i < 3 ? each : Math.round((annual - each * 3) * 100) / 100; });
        }
    }

    function checkQuarters() {
        var box = $('qCheck');
        var annual = num($('target_value'));
        var total = q.reduce(function (s, el) { return s + num(el); }, 0);
        var unit = $('unit_of_measure').value.trim();
        box.classList.remove('is-off');
        if (!annual) { box.textContent = 'Enter the target for the year and the quarters fill in automatically.'; return; }
        if (mode() === 'same') { box.textContent = 'Each quarter aims for ' + fmt(annual) + ' ' + unit + '.'; return; }
        if (Math.abs(total - annual) < 0.01) { box.innerHTML = '<i class="fas fa-check" aria-hidden="true"></i> Quarters add up to the yearly target (' + fmt(annual) + ' ' + unit + ').'; return; }
        box.classList.add('is-off');
        box.textContent = 'Quarters add up to ' + fmt(total) + ' but the yearly target is ' + fmt(annual) + '. That is fine for a rate or percentage; for a total, adjust the quarters.';
    }

    function budget() {
        var year = $('fiscal_year').value;
        var list = others[year] || [];
        var used = list.reduce(function (s, k) { return s + k.weight; }, 0);
        var mine = num($('weight_percentage'));
        var left = 100 - used;
        $('budgetYear').textContent = year;
        $('barUsed').style.width = Math.min(used, 100) + '%';
        $('barThis').style.width = Math.max(Math.min(mine, 100 - used), 0) + '%';
        $('barOver').style.width = Math.max(Math.min(used + mine - 100, 100), 0) + '%';
        var after = used + mine;
        $('budgetText').innerHTML = list.length
            ? 'Other KPIs use <strong>' + fmt(used) + '%</strong>. This one: <strong>' + fmt(mine) + '%</strong>. Total <strong>' + fmt(after) + '%</strong> of 100%.'
            : 'This is your first KPI for ' + year + '. Total so far: <strong>' + fmt(mine) + '%</strong> of 100%.';
        $('budgetList').innerHTML = '';
        list.forEach(function (k) {
            var li = document.createElement('li');
            var a = document.createElement('span'); a.textContent = k.title; a.title = k.title + ' (' + k.status + ')';
            var b = document.createElement('span'); b.textContent = fmt(k.weight) + '%';
            li.append(a, b); $('budgetList').append(li);
        });
        var hint = $('weightHint');
        if (after > 100.01) {
            hint.innerHTML = '<span style="color:var(--red-fg)">Too high: you have ' + fmt(Math.max(left, 0)) + '% left for ' + year + '.</span>';
        } else {
            hint.textContent = left > 0 ? 'You have ' + fmt(left) + '% left for ' + year + '. All your KPIs together make 100%.' : 'All your KPIs together make 100%.';
        }
        if ($('weight_percentage').value === '' && left > 0 && !form.dataset.weightTouched) {
            $('weight_percentage').placeholder = 'up to ' + fmt(left);
        }
    }

    function showCategoryHelp() {
        $('catHelp').textContent = catHelp[$('category_id').value] || '';
    }

    function showError(msg) {
        var box = $('kpiFormError');
        box.textContent = msg;
        box.hidden = false;
        box.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    // The field may be on another step.
    function go(el) { imsRevealTab(el); el.focus({ preventScroll: true }); }

    form.querySelectorAll('[data-next]').forEach(function (btn) {
        btn.addEventListener('click', function () { imsRevealTab($(btn.dataset.next)); form.scrollIntoView({ block: 'start' }); });
    });
    form.querySelectorAll('[data-example]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var ex = examples[btn.dataset.example];
            $('kpi_title').value = ex.title;
            $('measurement_criteria').value = ex.measure;
            $('unit_of_measure').value = ex.unit;
            $('target_value').value = ex.target;
            form.querySelector('input[name=quarter_mode][value=' + ex.mode + ']').checked = true;
            if (ex.q) { q.forEach(function (el, i) { el.value = ex.q[i]; }); }
            splitQuarters(); checkQuarters();
            $('kpi_title').focus();
            $('kpi_title').select();
        });
    });
    form.querySelectorAll('input[name=quarter_mode]').forEach(function (r) { r.addEventListener('change', function () { splitQuarters(); checkQuarters(); }); });
    $('target_value').addEventListener('input', function () { splitQuarters(); checkQuarters(); });
    $('unit_of_measure').addEventListener('input', checkQuarters);
    q.forEach(function (el) { el.addEventListener('input', checkQuarters); });
    $('weight_percentage').addEventListener('input', function () { form.dataset.weightTouched = '1'; budget(); });
    $('fiscal_year').addEventListener('change', budget);
    function planYears() {
        var year = $('fiscal_year').value;
        Array.prototype.forEach.call($('plan_item_id').options, function (o) {
            var off = !!o.value && o.dataset.years.split(',').indexOf(year) < 0;
            o.hidden = o.disabled = off;
            if (off && o.selected) { $('plan_item_id').value = ''; }
        });
    }
    $('fiscal_year').addEventListener('change', planYears);
    planYears();
    $('category_id').addEventListener('change', showCategoryHelp);

    form.addEventListener('submit', function (e) {
        $('kpiFormError').hidden = true;
        var submitter = e.submitter || {};
        if (submitter.formNoValidate) {
            if (!$('kpi_title').value.trim()) { e.preventDefault(); showError('Give the KPI a name before saving the draft.'); go($('kpi_title')); }
            else if (!$('category_id').value) { e.preventDefault(); showError('Choose a category before saving the draft.'); go($('category_id')); }
            return;
        }
        var invalid = Array.prototype.find.call(form.elements, function (f) { return f.willValidate && !f.checkValidity(); });
        if (invalid) { e.preventDefault(); invalid.reportValidity(); invalid.focus(); return; }
        if (num($('target_value')) <= 0) { e.preventDefault(); showError('The target for the year must be more than 0.'); go($('target_value')); return; }
        var list = others[$('fiscal_year').value] || [];
        var after = list.reduce(function (s, k) { return s + k.weight; }, 0) + num($('weight_percentage'));
        if (after > 100.01) { e.preventDefault(); showError('Your KPI weights for ' + $('fiscal_year').value + ' would add up to ' + fmt(after) + '%. Lower this weight (or another KPI\'s) so the total is not more than 100%.'); go($('weight_percentage')); }
    });

    splitQuarters(); checkQuarters(); budget(); showCategoryHelp();
})();
</script>

<?php include 'includes/page-tabs.php'; ?>
<?php include 'includes/footer.php'; ?>
