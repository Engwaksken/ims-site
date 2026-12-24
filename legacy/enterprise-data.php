<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Enterprise-Level Data (see includes/enterprise-data.php)
|--------------------------------------------------------------------------
| view=list    companies, filters, Excel download
| view=edit    add a company, edit one (?id=), or add another year for an
|              existing one (?copy=)
| view=upload  blank template and upload of a filled workbook
*/

ob_start();
$page_title = 'Enterprise Data';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/enterprise-data.php';
check_role(['Administrator', 'Executive Director', 'Program Director', 'Programs Lead', 'MEAL Lead', 'Program Manager',
    'Program Officer', 'Project Officer', 'Operations/Admin', 'Staff']);

$uid = (int)$_SESSION['user_id'];
$esc = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$go = static function (string $to, string $message = '', string $type = 'success'): never {
    if ($message !== '') {
        $_SESSION['notification'] = ['message' => $message, 'type' => $type];
    }
    header('Location: ' . $to, true, 303);
    exit;
};

// Applicants whose company name matches what is typed in "Company Name" (JSON).
if (($_GET['ajax'] ?? '') === 'applicants') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $term = is_scalar($_GET['q'] ?? null) ? mb_substr(trim((string)$_GET['q']), 0, 100) : '';
    echo json_encode(['matches' => ed_applicant_matches($conn, $term)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!ed_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="alert alert-warning">Enterprise data is unavailable right now. Please ask IT to check the error log.</div>';
    include 'includes/footer.php';
    exit;
}

$fields = ed_fields();
$choices = ed_choices();
$required = ['program_name', 'company_name'];
$view = in_array($_GET['view'] ?? '', ['edit', 'upload'], true) ? (string)$_GET['view'] : 'list';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$filters = [];
foreach (['q', 'program_name', 'region', 'sector', 'service_line', 'reporting_status'] as $key) {
    $filters[$key] = is_scalar($_GET[$key] ?? null) ? mb_substr(trim((string)$_GET[$key]), 0, 190) : '';
}
$filterQuery = http_build_query(array_filter($filters, static fn(string $v): bool => $v !== ''));

/*
|--------------------------------------------------------------------------
| Actions
|--------------------------------------------------------------------------
*/
$errors = [];
$values = array_fill_keys(array_keys($fields), null);
$recordId = (int)($_GET['id'] ?? 0);
$copiedFrom = (int)($_GET['copy'] ?? 0);
$importResult = null;

if ($isPost) {
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $go('enterprise-data?view=upload', 'That file is larger than the server accepts.', 'danger');
    }
    if (!verify_csrf_token((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save') {
        $view = 'edit';
        $recordId = (int)($_POST['record_id'] ?? 0);
        $copiedFrom = $recordId > 0 ? 0 : (int)($_POST['copied_from'] ?? 0);
        $posted = is_array($_POST['d'] ?? null) ? $_POST['d'] : [];
        $original = ed_record($conn, $recordId ?: $copiedFrom);
        if ($recordId > 0 && !$original) {
            $go('enterprise-data', 'That record no longer exists.', 'danger');
        }
        $clean = ed_clean($posted);
        $errors = $clean['errors'];
        // Only a value the record already holds may be outside the lists.
        foreach ($clean['unlisted'] as $key => $value) {
            if ($value !== (string)($original[$key] ?? '')) {
                $errors[$key] = $fields[$key][0] . ': choose a value from the list.';
            }
        }
        if (!$errors && ed_duplicate($conn, $clean['values'], $recordId) > 0) {
            $errors['company_name'] = 'This company is already listed for the same project and years. Edit that record, or choose different years.';
        }
        if (!$errors) {
            $savedId = 0;
            try {
                $savedId = ed_save($conn, $clean['values'], $recordId, $uid);
            } catch (Throwable $e) {
                error_log($e->getMessage());
                $errors['_'] = 'The record could not be saved. Your entries are still below, so please try again.';
            }
            if ($savedId > 0) {
                if (function_exists('log_action')) {
                    log_action($uid, $recordId > 0 ? 'Edit Enterprise Data' : 'Add Enterprise Data', ED_TABLE, $savedId, (string)$clean['values']['company_name']);
                }
                $go(isset($_POST['add_another']) ? 'enterprise-data?view=edit' : 'enterprise-data', $clean['values']['company_name'] . ' saved.');
            }
        }
        foreach ($fields as $key => $_) {
            $values[$key] = is_scalar($posted[$key] ?? null) ? (string)$posted[$key] : '';
        }
    } elseif ($action === 'delete') {
        if (!ed_can_delete()) {
            $go('enterprise-data', 'You do not have permission to delete records.', 'danger');
        }
        $record = ed_record($conn, (int)($_POST['record_id'] ?? 0));
        if (!$record) {
            $go('enterprise-data', 'That record no longer exists.', 'warning');
        }
        ed_query($conn, 'DELETE FROM ' . ED_TABLE . ' WHERE record_id = ?', [(string)$record['record_id']]);
        if (function_exists('log_action')) {
            log_action($uid, 'Delete Enterprise Data', ED_TABLE, (int)$record['record_id'], (string)$record['company_name']);
        }
        $go('enterprise-data', $record['company_name'] . ' deleted.');
    } elseif ($action === 'upload') {
        $view = 'upload';
        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || is_array($file['name']) || (int)$file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            $errors['_'] = in_array($file['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'That file is larger than the server accepts.' : 'Choose a file to upload.';
        } elseif ((int)$file['size'] > 5 * 1024 * 1024) {
            $errors['_'] = 'The file is larger than 5 MB.';
        } else {
            $rows = [];
            try {
                $rows = ed_read_file($file['tmp_name'], (string)$file['name']);
                if (!$rows) {
                    $errors['_'] = 'The file has no rows below the headings.';
                }
            } catch (RuntimeException $e) {
                $errors['_'] = $e->getMessage();
            }
            if ($rows) {
                try {
                    $importResult = ed_import($conn, $rows, !empty($_POST['update_existing']), $uid);
                    if (function_exists('log_action')) {
                        log_action($uid, 'Upload Enterprise Data', ED_TABLE, 0, "{$importResult['added']} added, {$importResult['updated']} updated, {$importResult['skipped']} already listed, " . count($importResult['errors']) . ' with mistakes');
                    }
                } catch (Throwable $e) {
                    error_log($e->getMessage());
                    $errors['_'] = 'The upload could not be completed. Check the list before you try again.';
                }
            }
        }
    } else {
        $go('enterprise-data');
    }
}

$download = $_GET['download'] ?? '';
if ($download === 'data' || $download === 'template') {
    try {
        ed_download(
            $download === 'data' ? ed_records($conn, $filters) : [],
            $download === 'data' ? 'Enterprise-Level-Data-' . date('Y-m-d') : 'Enterprise-Level-Data-template'
        );
    } catch (Throwable $e) {
        error_log('enterprise-data download: ' . $e->getMessage());
        $go('enterprise-data', 'The Excel file could not be created. Please try again or ask IT.', 'danger');
    }
}

/*
|--------------------------------------------------------------------------
| Page data
|--------------------------------------------------------------------------
*/
if ($view === 'edit') {
    $record = ed_record($conn, $recordId ?: $copiedFrom);
    if (!$record && ($recordId > 0 || $copiedFrom > 0)) {
        $go('enterprise-data', 'That record no longer exists.', 'danger');
    }
    if ($record && !$isPost) {
        foreach ($fields as $key => [, , $section]) {
            // Another year keeps the company and starts with empty figures.
            $values[$key] = $recordId > 0 || $section !== 'Yearly figures' ? $record[$key] : null;
        }
    }
    $programNames = ed_program_names($conn);
} elseif ($view === 'list') {
    $perPage = 50;
    $totals = ed_totals($conn, $filters);
    $pages = max(1, (int)ceil((int)$totals['records'] / $perPage));
    $pageNo = min($pages, max(1, (int)($_GET['page'] ?? 1)));
    $records = ed_records($conn, $filters, $perPage, ($pageNo - 1) * $perPage);
    $canDelete = ed_can_delete();
    $usedPrograms = ed_program_names($conn, true);
}

include 'includes/header.php';
?>
<style>
.ed-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(240px, 100%), 1fr)); gap: 14px 18px; }
.ed-grid .form-group { margin: 0; }
.ed-figures { display: grid; gap: 12px; }
.ed-figure { display: grid; grid-template-columns: minmax(200px, 1.3fr) 130px minmax(160px, 1fr); gap: 12px; align-items: start; }
.ed-figure-name { font-weight: 700; padding-top: 9px; }
.ed-err { color: var(--red-fg, #b91c1c); font-size: 13px; font-weight: 600; margin-top: 4px; }
.ed-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.ed-filters .form-control { width: auto; max-width: 220px; }
.ed-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.ed-actions form { margin: 0; }
.ed-row-actions { flex-wrap: nowrap; }
.ed-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.ed-company { min-width: 170px; }
.form-group .ed-check { text-transform: none; letter-spacing: 0; font-size: 14px; font-weight: 500; }
.ed-steps { margin: 0 0 14px; padding-left: 20px; line-height: 1.7; }
.ed-tabbar { padding: 0; }
.ed-tabbar .tab-nav { border-bottom: 0; }
.ed-form-tabs .tab-btn .ed-tab-err { color: var(--red-fg, #b91c1c); margin-left: 4px; }
.ed-tab-footer { display: flex; justify-content: space-between; gap: 8px; margin-top: 20px; padding-top: 16px; border-top: 1px solid var(--ink-50); }
.ed-company-field { position: relative; }
.ed-suggest { position: absolute; z-index: 30; left: 0; right: 0; top: 100%; margin: 4px 0 0; padding: 4px; list-style: none;
    background: var(--surface-card, #fff); border: 1px solid var(--ink-100, #e5e7eb); border-radius: 8px; box-shadow: var(--shadow-md, 0 6px 18px rgba(0,0,0,.12)); max-height: 300px; overflow-y: auto; }
.ed-suggest[hidden] { display: none; }
.ed-suggest li { padding: 8px 10px; border-radius: 6px; cursor: pointer; line-height: 1.3; }
.ed-suggest li[aria-selected="true"], .ed-suggest li:hover { background: var(--brand-50, #eef2ff); }
.ed-suggest .ed-suggest-src { display: block; font-size: 12px; color: var(--ink-400, #6b7280); }
.ed-suggest .ed-suggest-head { cursor: default; font-size: 12px; font-weight: 700; color: var(--ink-400, #6b7280); background: none !important; }
.ed-filled { font-size: 13px; margin-top: 6px; color: var(--green-fg, #15803d); }
.ed-filled[hidden] { display: none; }
@media (max-width: 700px) {
    .ed-figure { grid-template-columns: 1fr; gap: 6px; }
    .ed-filters .form-control { width: 100%; max-width: none; }
}
</style>

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-building" aria-hidden="true"></i> Enterprise-Level Data</h1>
            <p>Companies supported by our projects: profile, support received, and yearly revenue, jobs and finance.</p>
        </div>
        <div class="hero-actions">
            <?php if ($view === 'list'): ?>
                <a class="btn btn-primary" href="enterprise-data?view=edit"><i class="fas fa-plus" aria-hidden="true"></i> Add company</a>
                <a class="btn" href="enterprise-data?<?= $esc($filterQuery !== '' ? $filterQuery . '&' : '') ?>download=data"><i class="fas fa-file-excel" aria-hidden="true"></i> Download Excel</a>
            <?php else: ?>
                <a class="btn" href="enterprise-data"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to the list</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="card ed-tabbar">
        <nav class="tab-nav" aria-label="Enterprise data views">
            <?php
            $editing = $view === 'edit' && $recordId > 0;
            $viewTabs = [
                'list'   => ['enterprise-data', 'fa-table-list', 'Companies'],
                'edit'   => [$editing ? 'enterprise-data?view=edit&id=' . $recordId : 'enterprise-data?view=edit', $editing ? 'fa-pen' : 'fa-plus', $editing ? 'Edit company' : ($view === 'edit' && $copiedFrom > 0 ? 'Add another year' : 'Add company')],
                'upload' => ['enterprise-data?view=upload', 'fa-upload', 'Upload Excel'],
            ];
            foreach ($viewTabs as $key => [$href, $icon, $label]): ?>
                <a class="tab-btn<?= $view === $key ? ' active' : '' ?>" href="<?= $esc($href) ?>"<?= $view === $key ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $esc($label) ?><?php if ($key === 'list' && $view === 'list'): ?> <span class="badge"><?= number_format((int)$totals['records']) ?></span><?php endif; ?></a>
            <?php endforeach; ?>
        </nav>
    </div>

<?php if (isset($errors['_'])): ?>
    <div class="alert alert-danger" role="alert"><?= $esc($errors['_']) ?></div>
<?php elseif ($errors): ?>
    <div class="alert alert-danger" role="alert">Not saved yet. Please correct the <?= count($errors) === 1 ? 'entry' : count($errors) . ' entries' ?> marked below.</div>
<?php endif; ?>

<?php if ($view === 'edit'):
    $control = static function (string $key) use ($fields, $choices, $required, $values, $errors, $record, $esc): string {
        [$label, $type] = $fields[$key];
        $value = (string)($values[$key] ?? '');
        $attrs = ' id="d_' . $key . '" name="d[' . $key . ']" class="form-control"'
            . (isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="e_' . $key . '"' : '');
        if ($type === 'choice' || $type === 'year') {
            $options = $type === 'year' ? array_map('strval', ed_years()) : $choices[$key];
            $kept = (string)($record[$key] ?? '');
            if ($kept !== '' && !in_array($kept, $options, true)) {
                $options[] = $kept; // came from an uploaded file
            }
            $html = '<select' . $attrs . ($type === 'year' ? ' aria-label="Year of ' . $esc($fields[ED_FIGURES[$key]][0]) . '"' : '') . '>'
                . '<option value="">' . ($type === 'year' ? 'Year' : 'Select...') . '</option>';
            foreach ($options as $option) {
                $html .= '<option value="' . $esc($option) . '"' . ($value === $option ? ' selected' : '') . '>' . $esc($option) . '</option>';
            }
            $html .= '</select>';
        } else {
            if ($type === 'money' && str_ends_with($value, '.00')) {
                $value = substr($value, 0, -3);
            }
            $html = '<input' . $attrs . ' value="' . $esc($value) . '"' . match ($type) {
                'date' => ' type="date" min="1900-01-01" max="2100-12-31"',
                'start_year' => ' type="number" min="1900" max="' . ((int)date('Y') + 1) . '" step="1" placeholder="e.g. 2018"',
                'money' => ' type="text" inputmode="decimal" placeholder="e.g. 12,500"',
                'count' => ' type="number" min="0" step="1" placeholder="e.g. 8"',
                default => ' type="text" maxlength="190"',
            } . (in_array($key, $required, true) ? ' required' : '')
              . ($key === 'program_name' ? ' list="edPrograms" autocomplete="off"' : '') . '>';
        }
        return $html . (isset($errors[$key]) ? '<div class="ed-err" id="e_' . $key . '">' . $esc($errors[$key]) . '</div>' : '');
    };
    $sections = [];
    foreach ($fields as $key => [, , $section]) {
        $sections[$section][] = $key;
    }
    $icons = ['Company' => 'fa-building', 'Support received' => 'fa-handshake', 'Yearly figures' => 'fa-chart-line', 'General' => 'fa-clipboard-check'];
?>
    <form method="POST" action="enterprise-data?view=edit" class="page-stack">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="record_id" value="<?= $recordId ?>">
        <input type="hidden" name="copied_from" value="<?= $copiedFrom ?>">
        <datalist id="edPrograms"><?php foreach ($programNames as $name): ?><option value="<?= $esc($name) ?>"></option><?php endforeach; ?></datalist>

        <?php
        // Open the first tab with a mistake, else the first one.
        $sectionIds = [];
        $openSection = null;
        foreach ($sections as $section => $keys) {
            $sectionIds[$section] = 'ed-sec-' . strtolower((string)preg_replace('/[^a-z]+/i', '-', $section));
            if ($openSection === null && array_intersect_key($errors, array_flip($keys))) {
                $openSection = $section;
            }
        }
        $openSection ??= array_key_first($sections);
        $sectionNames = array_keys($sections);
        ?>
        <div class="tab-shell ed-form-tabs" data-page-tabs="enterprise-data-form" data-page-tabs-fixed>
            <div class="tab-nav" role="tablist" aria-label="Company record">
                <?php foreach ($sections as $section => $keys): $hasError = (bool)array_intersect_key($errors, array_flip($keys)); ?>
                    <button type="button" role="tab" id="<?= $sectionIds[$section] ?>-tab" class="tab-btn<?= $section === $openSection ? ' active' : '' ?>" aria-controls="<?= $sectionIds[$section] ?>" aria-selected="<?= $section === $openSection ? 'true' : 'false' ?>">
                        <i class="fas <?= $icons[$section] ?>" aria-hidden="true"></i> <?= $esc($section) ?><?php if ($hasError): ?><i class="fas fa-circle-exclamation ed-tab-err" aria-hidden="true"></i><span class="sr-only"> (has mistakes)</span><?php endif; ?>
                    </button>
                <?php endforeach; ?>
            </div>
            <div class="tab-panels">
        <?php foreach ($sections as $section => $keys): $sectionNo = array_search($section, $sectionNames, true); ?>
            <section class="tab-panel<?= $section === $openSection ? ' active' : '' ?>" id="<?= $sectionIds[$section] ?>" role="tabpanel" aria-labelledby="<?= $sectionIds[$section] ?>-tab">
                <div>
                    <?php if ($section === 'Yearly figures'): ?>
                        <p class="text-muted" style="margin-bottom:14px">Give the year for each figure. To report another year for the same company, save this one, then use "Add another year" in the list.</p>
                        <div class="ed-figures">
                            <?php foreach (ED_FIGURES as $yearKey => $figureKey): ?>
                                <div class="ed-figure">
                                    <label class="ed-figure-name" for="d_<?= $figureKey ?>"><?= $esc($fields[$figureKey][0]) ?></label>
                                    <div><?= $control($yearKey) ?></div>
                                    <div><?= $control($figureKey) ?></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="ed-grid">
                            <?php foreach ($keys as $key): ?>
                                <div class="form-group<?= $key === 'company_name' ? ' ed-company-field' : '' ?>">
                                    <label for="d_<?= $key ?>"<?= in_array($key, $required, true) ? ' class="required"' : '' ?>><?= $esc($fields[$key][0]) ?></label>
                                    <?= $control($key) ?>
                                    <?php if ($key === 'company_name'): ?>
                                        <ul class="ed-suggest" id="edSuggest" role="listbox" aria-label="Applicants with this name" hidden></ul>
                                        <p class="ed-filled" id="edFilled" role="status" hidden></p>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($section === 'Company'): ?><p class="text-muted" style="margin:12px 0 0">Start typing the company name to pick an applicant: their details fill the empty fields.</p><?php endif; ?>
                    <?php endif; ?>
                </div>
                <div class="ed-tab-footer">
                    <span><?php if ($sectionNo > 0): ?><button type="button" class="btn btn-secondary btn-sm" data-ed-go="<?= $sectionIds[$sectionNames[$sectionNo - 1]] ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> <?= $esc($sectionNames[$sectionNo - 1]) ?></button><?php endif; ?></span>
                    <span><?php if ($sectionNo < count($sectionNames) - 1): ?><button type="button" class="btn btn-secondary btn-sm" data-ed-go="<?= $sectionIds[$sectionNames[$sectionNo + 1]] ?>"><?= $esc($sectionNames[$sectionNo + 1]) ?> <i class="fas fa-arrow-right" aria-hidden="true"></i></button><?php endif; ?></span>
                </div>
            </section>
        <?php endforeach; ?>
            </div>
        </div>

        <div class="ed-actions">
            <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button>
            <?php if ($recordId < 1): ?><button type="submit" name="add_another" value="1" class="btn btn-secondary"><i class="fas fa-plus" aria-hidden="true"></i> Save and add another company</button><?php endif; ?>
            <a class="btn btn-secondary" href="enterprise-data">Cancel</a>
        </div>
    </form>
    <?php include __DIR__ . '/includes/page-tabs.php'; ?>
    <script>
    (function () {
        const form = document.querySelector('form[action="enterprise-data?view=edit"]');
        const openTab = function (panel) {
            const tab = panel && document.querySelector('[aria-controls="' + panel.id + '"]');
            if (tab && !tab.classList.contains('active')) tab.click();
        };
        document.querySelectorAll('[data-ed-go]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                openTab(document.getElementById(btn.dataset.edGo));
                form.scrollIntoView({ behavior: 'smooth', block: 'start' });
            });
        });
        // A required field on a hidden tab would block Save without a message: show its tab.
        form.addEventListener('invalid', function (ev) { openTab(ev.target.closest('.tab-panel')); }, true);
        const firstError = form.querySelector('[aria-invalid="true"]');
        if (firstError) firstError.focus();

        // Company name: suggest applicants and fill the empty fields from the one picked.
        const input = document.getElementById('d_company_name');
        const list = document.getElementById('edSuggest');
        const note = document.getElementById('edFilled');
        if (!input || !list) return;
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-controls', 'edSuggest');
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('autocomplete', 'off');
        let matches = [];
        let active = -1;
        let timer = null;
        let lastTerm = '';
        let request = null;
        const close = function () {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            active = -1;
        };
        const highlight = function (i) {
            const items = list.querySelectorAll('[role="option"]');
            items.forEach(function (li, n) { li.setAttribute('aria-selected', n === i ? 'true' : 'false'); });
            active = i;
            if (items[i]) {
                input.setAttribute('aria-activedescendant', items[i].id);
                items[i].scrollIntoView({ block: 'nearest' });
            }
        };
        const render = function () {
            list.innerHTML = '';
            if (!matches.length) { close(); return; }
            const head = document.createElement('li');
            head.className = 'ed-suggest-head';
            head.setAttribute('role', 'presentation');
            head.textContent = 'Applicants';
            list.appendChild(head);
            matches.forEach(function (m, i) {
                const li = document.createElement('li');
                li.id = 'edSuggest' + i;
                li.setAttribute('role', 'option');
                li.setAttribute('aria-selected', 'false');
                const name = document.createElement('strong');
                name.textContent = m.name;
                li.appendChild(name);
                if (m.source) {
                    const src = document.createElement('span');
                    src.className = 'ed-suggest-src';
                    src.textContent = m.source;
                    li.appendChild(src);
                }
                li.addEventListener('mousedown', function (ev) { ev.preventDefault(); pick(i); });
                list.appendChild(li);
            });
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        };
        const pick = function (i) {
            const m = matches[i];
            if (!m) return;
            input.value = m.name;
            const filled = [];
            Object.keys(m.values).forEach(function (key) {
                const field = document.getElementById('d_' + key);
                if (!field || key === 'company_name' || field.value.trim() !== '') return;
                if (field.tagName === 'SELECT' && !Array.from(field.options).some(function (o) { return o.value === m.values[key]; })) return;
                field.value = m.values[key];
                field.dispatchEvent(new Event('change', { bubbles: true }));
                const label = form.querySelector('label[for="d_' + key + '"]');
                filled.push(label ? label.textContent.trim() : key);
            });
            note.textContent = filled.length
                ? 'Filled from the application: ' + filled.join(', ') + '. Check them before saving.'
                : 'Picked from the applications. The other fields were already filled in.';
            note.hidden = false;
            lastTerm = m.name;
            close();
        };
        input.addEventListener('input', function () {
            note.hidden = true;
            clearTimeout(timer);
            const term = input.value.trim();
            if (term.length < 2) { matches = []; close(); return; }
            timer = setTimeout(function () {
                if (term === lastTerm && matches.length) { render(); return; }
                lastTerm = term;
                if (request) request.abort();
                request = new AbortController();
                fetch('enterprise-data?ajax=applicants&q=' + encodeURIComponent(term), { credentials: 'same-origin', signal: request.signal })
                    .then(function (r) { return r.ok ? r.json() : { matches: [] }; })
                    .then(function (data) {
                        if (input.value.trim() !== term) return;
                        matches = Array.isArray(data.matches) ? data.matches : [];
                        render();
                    })
                    .catch(function () { /* aborted or offline: no suggestions */ });
            }, 250);
        });
        input.addEventListener('keydown', function (ev) {
            if (list.hidden) return;
            if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
                ev.preventDefault();
                const n = matches.length;
                highlight(ev.key === 'ArrowDown' ? (active + 1) % n : (active - 1 + n) % n);
            } else if (ev.key === 'Enter' && active >= 0) {
                ev.preventDefault();
                pick(active);
            } else if (ev.key === 'Escape') {
                close();
            }
        });
        input.addEventListener('blur', function () { setTimeout(close, 120); });
    })();
    </script>

<?php elseif ($view === 'upload'): ?>
    <?php if ($importResult):
        $summary = [$importResult['added'] . ' added'];
        if ($importResult['updated']) {
            $summary[] = $importResult['updated'] . ' updated';
        }
        if ($importResult['skipped']) {
            $summary[] = $importResult['skipped'] . ' skipped because already in the list';
        }
        if ($importResult['errors']) {
            $summary[] = count($importResult['errors']) . ' not saved';
        }
    ?>
        <div class="alert alert-<?= $importResult['errors'] ? 'warning' : 'success' ?>" role="status">
            <span><strong><?= $esc(implode(', ', $summary)) ?>.</strong> <a href="enterprise-data">See the list</a></span>
        </div>
        <?php if ($importResult['errors']): ?>
            <div class="card">
                <div class="card-header"><h3>Rows to correct</h3></div>
                <div class="card-body">
                    <p>Correct these rows in your file and upload it again. Rows already saved are skipped.</p>
                    <div class="table-responsive"><table class="table"><thead><tr><th>Row in the file</th><th>What to correct</th></tr></thead><tbody>
                        <?php foreach (array_slice($importResult['errors'], 0, 200, true) as $number => $message): ?><tr><td><?= (int)$number ?></td><td><?= $esc($message) ?></td></tr><?php endforeach; ?>
                    </tbody></table></div>
                    <?php if (count($importResult['errors']) > 200): ?><p class="text-muted">Showing the first 200 rows.</p><?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
        <?php if ($importResult['unlisted']): ?>
            <div class="alert alert-info"><span>Saved as written, but not in our lists: <?= $esc(implode('; ', array_map(static fn(string $what, int $n): string => "{$what} ({$n})", array_keys($importResult['unlisted']), $importResult['unlisted']))) ?>. Edit those companies if a listed value fits better.</span></div>
        <?php endif; ?>
    <?php endif; ?>

    <div class="card">
        <div class="card-header"><h3><i class="fas fa-upload" aria-hidden="true"></i> Upload a filled workbook</h3></div>
        <div class="card-body">
            <ol class="ed-steps">
                <li>Download the template. It has the same columns as the Enterprise Level Data workbook, with lists to choose from.</li>
                <li>Fill in one row per company. Use another row for another year.</li>
                <li>Upload it here. The original workbook can be uploaded too.</li>
            </ol>
            <p style="margin-bottom:18px"><a class="btn btn-secondary" href="enterprise-data?download=template"><i class="fas fa-download" aria-hidden="true"></i> Download the template</a></p>
            <form method="POST" action="enterprise-data?view=upload" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="upload">
                <div class="form-group">
                    <label class="required" for="edFile">Excel or CSV file (up to 5 MB)</label>
                    <input type="file" id="edFile" name="file" class="form-control" accept=".xlsx,.xls,.csv" required>
                </div>
                <div class="form-group">
                    <label class="ed-check"><input type="checkbox" name="update_existing" value="1"> Update companies already in the list (same company, project and years). Blank cells do not clear what is saved.</label>
                </div>
                <button type="submit" class="btn btn-primary"><i class="fas fa-upload" aria-hidden="true"></i> Upload</button>
            </form>
        </div>
    </div>

<?php else: ?>
    <div class="stats-grid">
        <?php foreach ([['Companies', $totals['companies'], 'fa-building', 'bg-primary'], ['Records', $totals['records'], 'fa-table-list', 'bg-blue'],
            ['Active companies', $totals['active'], 'fa-circle-check', 'bg-green'], ['No reporting status', $totals['no_status'], 'fa-circle-question', 'bg-amber']] as [$label, $count, $icon, $bg]): ?>
            <div class="stat-card" data-stat-filter="none">
                <div class="stat-icon <?= $bg ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i></div>
                <div class="stat-info"><span class="stat-label"><?= $label ?></span><span class="stat-value"><?= number_format((int)$count) ?></span></div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="card">
        <div class="card-body">
            <form method="GET" action="enterprise-data" class="ed-filters">
                <input type="search" name="q" class="form-control" placeholder="Search company or location" aria-label="Search" value="<?= $esc($filters['q']) ?>">
                <select name="program_name" class="form-control" aria-label="Project"><option value="">All projects</option><?php foreach ($usedPrograms as $name): ?><option value="<?= $esc($name) ?>"<?= $filters['program_name'] === $name ? ' selected' : '' ?>><?= $esc($name) ?></option><?php endforeach; ?></select>
                <?php foreach (['region' => 'All regions', 'sector' => 'All sectors', 'service_line' => 'All stages', 'reporting_status' => 'All statuses'] as $key => $all): ?>
                    <select name="<?= $key ?>" class="form-control" aria-label="<?= $esc($fields[$key][0]) ?>"><option value=""><?= $all ?></option><?php foreach ($choices[$key] as $option): ?><option value="<?= $esc($option) ?>"<?= $filters[$key] === $option ? ' selected' : '' ?>><?= $esc($option) ?></option><?php endforeach; ?></select>
                <?php endforeach; ?>
                <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                <?php if ($filterQuery !== ''): ?><a class="btn btn-secondary btn-sm" href="enterprise-data">Clear</a><?php endif; ?>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
        <?php if (!$records): ?>
            <div class="empty-state">
                <i class="fas fa-building" aria-hidden="true"></i>
                <p><?= $filterQuery !== '' ? 'No companies match these filters.' : 'No companies yet. Add one, or upload your workbook.' ?></p>
            </div>
        <?php else:
            $figure = static fn(array $r, string $key, string $yearKey): string => $r[$key] === null ? '-'
                : number_format((float)$r[$key]) . '<div class="cell-muted">' . (int)$r[$yearKey] . '</div>';
            $badges = ['Active' => 'badge-success', 'In-Active' => 'badge-danger'];
        ?>
            <div class="table-responsive">
                <table class="table"<?php if ($canDelete): ?> data-bulk-delete="enterprise-data" data-bulk-delete-fields='{"action":"delete","record_id":"{id}"}' data-bulk-delete-label="record|records"<?php endif; ?>>
                    <thead><tr><th>Company and project</th><th>Region</th><th>Sector</th><th>Stage</th><th class="ed-num">Revenue (USD)</th><th class="ed-num">Full-time</th><th class="ed-num">Part-time</th><th class="ed-num">Finance (USD)</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($records as $r): ?>
                        <tr<?= $canDelete ? ' data-row-id="' . (int)$r['record_id'] . '"' : '' ?>>
                            <td class="ed-company"><a href="enterprise-data?view=edit&amp;id=<?= (int)$r['record_id'] ?>"><strong><?= $esc($r['company_name']) ?></strong></a><div class="cell-muted"><?= $esc($r['program_name'] . ($r['location'] !== null ? ', ' . $r['location'] : '')) ?></div></td>
                            <td><?= $esc($r['region'] ?? '-') ?></td>
                            <td><?= $esc($r['sector'] ?? '-') ?></td>
                            <td><?= $esc($r['service_line'] ?? '-') ?></td>
                            <td class="ed-num"><?= $figure($r, 'revenue_usd', 'revenue_year') ?></td>
                            <td class="ed-num"><?= $figure($r, 'full_time', 'full_time_year') ?></td>
                            <td class="ed-num"><?= $figure($r, 'part_time', 'part_time_year') ?></td>
                            <td class="ed-num"><?= $figure($r, 'finance_mobilised', 'finance_year') ?></td>
                            <td><?php if ($r['reporting_status'] !== null): ?><span class="badge <?= $badges[$r['reporting_status']] ?? 'badge-secondary' ?>"><?= $esc($r['reporting_status']) ?></span><?php else: ?>-<?php endif; ?></td>
                            <td>
                                <div class="ed-actions ed-row-actions">
                                    <a class="btn btn-info btn-sm" href="enterprise-data?view=edit&amp;id=<?= (int)$r['record_id'] ?>" title="Edit" aria-label="Edit <?= $esc($r['company_name']) ?>"><i class="fas fa-pen" aria-hidden="true"></i></a>
                                    <a class="btn btn-secondary btn-sm" href="enterprise-data?view=edit&amp;copy=<?= (int)$r['record_id'] ?>" title="Add another year" aria-label="Add another year for <?= $esc($r['company_name']) ?>"><i class="fas fa-calendar-plus" aria-hidden="true"></i></a>
                                    <?php if ($canDelete): ?>
                                        <form method="POST" action="enterprise-data" onsubmit="return confirm('Delete this record? This cannot be undone.');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete"><input type="hidden" name="record_id" value="<?= (int)$r['record_id'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm" title="Delete" aria-label="Delete <?= $esc($r['company_name']) ?>"><i class="fas fa-trash" aria-hidden="true"></i></button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($pages > 1): $pageLink = static fn(int $n): string => 'enterprise-data?' . ($filterQuery !== '' ? $filterQuery . '&' : '') . 'page=' . $n; ?>
                <div class="ed-actions" style="margin-top:14px">
                    <?php if ($pageNo > 1): ?><a class="btn btn-secondary btn-sm" href="<?= $esc($pageLink($pageNo - 1)) ?>">Previous</a><?php endif; ?>
                    <span>Page <?= $pageNo ?> of <?= $pages ?></span>
                    <?php if ($pageNo < $pages): ?><a class="btn btn-secondary btn-sm" href="<?= $esc($pageLink($pageNo + 1)) ?>">Next</a><?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        </div>
    </div>
<?php endif; ?>
</div>
<?php include 'includes/footer.php'; ?>
