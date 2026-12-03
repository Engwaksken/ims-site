<?php
declare(strict_types=1);

/*
| Application form builder: one Google-Forms-style form per opportunity.
| Editor UI: public/js/form-builder.js + public/css/form-builder.css.
| Helpers, templates and storage: includes/application-forms.php.
| Applicants answer the form on /apply-form.
*/

ob_start();

$page_title = 'Application Form Builder';
require_once 'includes/header.php';
require_once __DIR__ . '/includes/application-forms.php';

check_role(['Administrator', 'MEAL Lead', 'Programs Lead', 'Program Manager', 'Program Director']);

if (!function_exists('h')) {
    function h(mixed $value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

function fb_flash(string $type, string $message): void
{
    $_SESSION['notification'] = ['type' => $type === 'error' ? 'danger' : $type, 'message' => $message];
}

$opportunityId = (int)($_GET['id'] ?? $_POST['opportunity_id'] ?? 0);

$stmt = $conn->prepare('SELECT * FROM application_opportunities WHERE opportunity_id = ? LIMIT 1');
$stmt->bind_param('i', $opportunityId);
$stmt->execute();
$opportunity = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$opportunity) {
    fb_flash('error', 'Opportunity not found.');
    header('Location: application-opportunities');
    exit;
}

if (!apf_ensure_schema($conn)) {
    fb_flash('error', 'The application form tables could not be created. Please run database/migrations/2026_12_03_application_forms.sql.');
    header('Location: application-opportunities');
    exit;
}

$self = 'opportunity-form-builder?id=' . $opportunityId;
$userId = (int)($_SESSION['user_id'] ?? 0);

/*
|--------------------------------------------------------------------------
| POST: save / remove the form
|--------------------------------------------------------------------------
*/
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save') {
        $raw = json_decode((string)($_POST['questions_json'] ?? '[]'), true);
        $questions = apf_clean_questions(is_array($raw) ? $raw : []);
        $title = apf_text($_POST['title'] ?? '', 255);
        if ($title === '') {
            $title = (string)$opportunity['opportunity_title'];
        }
        $intro = apf_clean_html((string)($_POST['intro_html'] ?? ''));
        $confirmation = apf_text($_POST['confirmation_message'] ?? '', 2000);
        $enabled = !empty($_POST['is_enabled']);

        $answerable = count(array_filter($questions, static fn($q) => !in_array($q['type'], apf_display_types(), true)));
        $noQuestions = $enabled && $answerable === 0;
        if ($noQuestions) {
            $enabled = false;
        }

        if (apf_save_form($conn, $opportunityId, $title, $intro, $confirmation, $questions, $enabled, $userId)) {
            fb_flash($noQuestions ? 'warning' : 'success', $noQuestions
                ? 'Form saved switched off: it has no questions to answer yet.'
                : ($enabled
                ? 'Form saved. Applicants now use this form for "' . $opportunity['opportunity_title'] . '".'
                : 'Form saved (switched off: applicants still see the standard application form).'));
        } else {
            fb_flash('error', 'The form could not be saved. Please try again.');
        }

        header('Location: ' . $self);
        exit;
    }

    if ($action === 'delete_form') {
        apf_delete_form($conn, $opportunityId);
        fb_flash('success', 'Custom form removed. Applicants will see the standard application form.');
        header('Location: ' . $self);
        exit;
    }

    header('Location: ' . $self);
    exit;
}

$form = apf_load_form($conn, $opportunityId);

/*
|--------------------------------------------------------------------------
| GET export=csv: every response to this opportunity's custom form
|--------------------------------------------------------------------------
*/
if (($_GET['export'] ?? '') === 'csv') {
    $columns = [];
    foreach (($form['questions'] ?? []) as $q) {
        if (!in_array($q['type'], apf_display_types(), true)) {
            $columns[$q['id']] = $q['label'];
        }
    }

    $rows = [];
    $stmt = $conn->prepare(
        "SELECT application_id, reference_number, status, submitted_at, form_answers
           FROM applications
          WHERE opportunity_id = ? AND form_answers IS NOT NULL AND status <> 'Draft'
          ORDER BY submitted_at, application_id"
    );
    $stmt->bind_param('i', $opportunityId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $snapshot = json_decode((string)$row['form_answers'], true);
        $values = [];
        foreach ((array)($snapshot['answers'] ?? []) as $item) {
            if (!is_array($item) || empty($item['id'])) {
                continue;
            }
            // Questions deleted since this response keep their own column.
            if (!isset($columns[$item['id']])) {
                $columns[$item['id']] = (string)($item['label'] ?? $item['id']);
            }
            $values[$item['id']] = apf_answer_text((string)($item['type'] ?? ''), $item['value'] ?? '');
        }
        $row['values'] = $values;
        $rows[] = $row;
    }
    $stmt->close();

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $slug = trim(preg_replace('/[^a-z0-9]+/i', '-', (string)$opportunity['opportunity_title']) ?? '', '-') ?: 'form';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="responses-' . strtolower($slug) . '-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    ims_fputcsv($out, array_merge(['Application ID', 'Reference', 'Status', 'Submitted'], array_values($columns)));
    foreach ($rows as $row) {
        $line = [$row['application_id'], $row['reference_number'], $row['status'], $row['submitted_at']];
        foreach (array_keys($columns) as $id) {
            $line[] = $row['values'][$id] ?? '';
        }
        ims_fputcsv($out, $line);
    }
    fclose($out);
    exit;
}

/*
|--------------------------------------------------------------------------
| Page data
|--------------------------------------------------------------------------
*/
$responseCount = 0;
$stmt = $conn->prepare("SELECT COUNT(*) AS n FROM applications WHERE opportunity_id = ? AND form_answers IS NOT NULL AND status <> 'Draft'");
$stmt->bind_param('i', $opportunityId);
$stmt->execute();
$responseCount = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
$stmt->close();

$templates = [];
foreach (apf_templates() as $key => $template) {
    $built = apf_template($key);
    $templates[] = ['key' => $key, 'label' => $template['label']] + $built;
}

// Other opportunities' forms, so a form can be copied and adapted.
$copySources = [];
$res = $conn->query(
    'SELECT f.opportunity_id, f.title, f.intro_html, f.confirmation_message, f.questions, o.opportunity_title
       FROM application_forms f
       JOIN application_opportunities o ON o.opportunity_id = f.opportunity_id
      WHERE f.opportunity_id <> ' . $opportunityId . '
      ORDER BY f.updated_at DESC
      LIMIT 60'
);
if ($res) {
    while ($row = $res->fetch_assoc()) {
        $questions = json_decode((string)$row['questions'], true);
        $copySources[] = [
            'key' => 'opp' . (int)$row['opportunity_id'],
            'label' => (string)$row['opportunity_title'],
            'title' => (string)$row['title'],
            'intro' => (string)$row['intro_html'],
            'confirmation' => (string)$row['confirmation_message'],
            'questions' => is_array($questions) ? $questions : [],
        ];
    }
}

$link = '';
$lists = apf_projects_and_programs($conn);
if (!empty($opportunity['project_id']) && isset($lists['projects'][(int)$opportunity['project_id']])) {
    $link = 'Project: ' . $lists['projects'][(int)$opportunity['project_id']];
} elseif (!empty($opportunity['program_id']) && isset($lists['programs'][(int)$opportunity['program_id']])) {
    $link = 'Programme: ' . $lists['programs'][(int)$opportunity['program_id']];
}

$builderData = [
    'questions' => $form['questions'] ?? [],
    'types' => apf_types(),
    'maps' => apf_map_targets(),
    'templates' => $templates,
    'copies' => $copySources,
    'isNew' => $form === null,
];

$formTitle = $form['title'] ?? (string)$opportunity['opportunity_title'];
$formEnabled = $form ? (bool)$form['is_enabled'] : true;
$cssVersion = @filemtime(dirname(__DIR__) . '/public/css/form-builder.css') ?: 1;
$jsVersion = @filemtime(dirname(__DIR__) . '/public/js/form-builder.js') ?: 1;
$status = (string)($opportunity['status'] ?? 'Draft');
$applyUrl = 'apply-form?opportunity_id=' . $opportunityId;
?>
<link rel="stylesheet" href="css/form-builder.css?v=<?= (int)$cssVersion ?>">

<div class="page-stack">

<div class="page-hero">
    <div>
        <h1><i class="fas fa-list-check" aria-hidden="true"></i> Application Form</h1>
        <p>
            <?= h($opportunity['opportunity_title']) ?>
            <?php if ($link !== ''): ?>&middot; <?= h($link) ?><?php endif; ?>
            &middot; <span class="badge <?= $status === 'Published' ? 'badge-available' : 'badge-pending' ?>"><?= h($status) ?></span>
            <?php if ($form): ?>
                &middot; <span class="badge <?= $form['is_enabled'] ? 'badge-available' : 'badge-returned' ?>"><?= $form['is_enabled'] ? 'Form on' : 'Form off' ?></span>
            <?php endif; ?>
        </p>
    </div>
    <div class="hero-actions">
        <a href="application-opportunities" class="btn"><i class="fas fa-arrow-left" aria-hidden="true"></i> Opportunities</a>
        <?php if ($form): ?>
            <a href="<?= h($applyUrl) ?>&amp;preview=1" target="_blank" rel="noopener" class="btn"><i class="fas fa-eye" aria-hidden="true"></i> Preview</a>
        <?php endif; ?>
        <a href="manage-applications?opportunity_id=<?= $opportunityId ?>" class="btn"><i class="fas fa-inbox" aria-hidden="true"></i> Responses (<?= $responseCount ?>)</a>
        <?php if ($responseCount > 0): ?>
            <a href="<?= h($self) ?>&amp;export=csv" class="btn"><i class="fas fa-file-csv" aria-hidden="true"></i> Export CSV</a>
        <?php endif; ?>
    </div>
</div>

<?php if ($responseCount > 0): ?>
<div class="alert alert-info">
    <i class="fas fa-circle-info" aria-hidden="true"></i>
    <span>This form already has <?= $responseCount ?> response<?= $responseCount === 1 ? '' : 's' ?>. Each response keeps the questions as they were when it was submitted, so editing is safe.</span>
</div>
<?php endif; ?>

<form method="POST" id="fbForm" class="fb-layout">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="opportunity_id" value="<?= $opportunityId ?>">
    <input type="hidden" name="questions_json" id="fbQuestionsJson" value="">

    <div class="fb-main">
        <div class="card fb-head-card">
            <div class="card-body">
                <input type="text" name="title" class="fb-title-input" value="<?= h($formTitle) ?>" placeholder="Form title" aria-label="Form title" maxlength="255">
                <label class="form-label" for="fbIntro">Introduction shown above the form</label>
                <textarea id="fbIntro" name="intro_html" class="form-control" rows="4" placeholder="<p>Who can apply, what to prepare...</p>"><?= h($form['intro_html'] ?? '') ?></textarea>
                <div class="form-hint">Basic HTML allowed: &lt;p&gt;, &lt;strong&gt;, &lt;em&gt;, &lt;ul&gt;/&lt;li&gt;, &lt;a&gt;, &lt;h3&gt;, &lt;h4&gt;. The opportunity's own description and eligibility are shown too.</div>
            </div>
        </div>

        <div class="fb-toolbar">
            <span class="fb-count" id="fbCount"></span>
            <button type="button" class="btn btn-soft btn-sm" data-fb="collapse-all"><i class="fas fa-compress" aria-hidden="true"></i> Collapse all</button>
            <button type="button" class="btn btn-soft btn-sm" data-fb="expand-all"><i class="fas fa-expand" aria-hidden="true"></i> Expand all</button>
        </div>

        <div id="fbQuestions" class="fb-questions" aria-live="polite"></div>

        <div class="fb-empty" id="fbEmpty" hidden>
            <i class="fas fa-clipboard-list" aria-hidden="true"></i>
            <p>No questions yet. Add one below, or start from a template on the right.</p>
        </div>

        <div class="fb-addbar">
            <button type="button" class="btn btn-primary btn-sm" data-fb="add" data-type="short_text"><i class="fas fa-plus" aria-hidden="true"></i> Question</button>
            <button type="button" class="btn btn-secondary btn-sm" data-fb="add" data-type="section"><i class="fas fa-grip-lines" aria-hidden="true"></i> Section</button>
            <button type="button" class="btn btn-secondary btn-sm" data-fb="add" data-type="info"><i class="fas fa-align-left" aria-hidden="true"></i> Text block</button>
        </div>
    </div>

    <aside class="fb-side">
        <div class="card">
            <div class="card-header"><h3><i class="fas fa-sliders" aria-hidden="true"></i> Settings</h3></div>
            <div class="card-body">
                <label class="form-check fb-switch">
                    <input type="checkbox" name="is_enabled" value="1" <?= $formEnabled ? 'checked' : '' ?>>
                    <span><strong>Use this form for applications</strong><br><small>When off, applicants get the standard application form.</small></span>
                </label>
                <div class="form-group">
                    <label class="form-label" for="fbConfirm">Message after submitting</label>
                    <textarea id="fbConfirm" name="confirmation_message" class="form-control" rows="3" placeholder="Thank you. Your application has been received."><?= h($form['confirmation_message'] ?? '') ?></textarea>
                </div>
                <button type="submit" class="btn btn-primary fb-save"><i class="fas fa-save" aria-hidden="true"></i> Save form</button>
                <div class="fb-dirty" id="fbDirty" hidden><i class="fas fa-circle" aria-hidden="true"></i> Unsaved changes</div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h3><i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i> Start from</h3></div>
            <div class="card-body">
                <label class="form-label" for="fbSource">Template or another opportunity's form</label>
                <select id="fbSource" class="form-control">
                    <option value="">Choose...</option>
                    <optgroup label="Templates">
                        <?php foreach ($templates as $t): ?>
                            <option value="<?= h($t['key']) ?>"><?= h($t['label']) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php if ($copySources): ?>
                        <optgroup label="Copy from opportunity">
                            <?php foreach ($copySources as $c): ?>
                                <option value="<?= h($c['key']) ?>"><?= h($c['label']) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endif; ?>
                </select>
                <div class="fb-source-actions">
                    <button type="button" class="btn btn-secondary btn-sm" data-fb="load" data-mode="replace"><i class="fas fa-rotate" aria-hidden="true"></i> Replace</button>
                    <button type="button" class="btn btn-soft btn-sm" data-fb="load" data-mode="append"><i class="fas fa-plus" aria-hidden="true"></i> Add to end</button>
                </div>
                <div class="form-hint">Nothing changes until you press <strong>Save form</strong>.</div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h3><i class="fas fa-share-nodes" aria-hidden="true"></i> Share</h3></div>
            <div class="card-body">
                <?php if ($status === 'Published' && $form && $form['is_enabled']): ?>
                    <p class="fb-side-note">Applicants open the form from the opportunity's <strong>Apply</strong> button, or directly:</p>
                    <div class="fb-copy-row">
                        <input type="text" class="form-control" id="fbLink" readonly value="<?= h(rtrim((string)(defined('SITE_URL') ? SITE_URL : ''), '/') . '/' . $applyUrl) ?>">
                        <button type="button" class="btn btn-soft btn-sm" data-fb="copy-link" aria-label="Copy link"><i class="fas fa-copy" aria-hidden="true"></i></button>
                    </div>
                <?php else: ?>
                    <p class="fb-side-note">The link works once the opportunity is <strong>Published</strong> and the form is switched on and saved.</p>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($form): ?>
        <div class="card">
            <div class="card-body">
                <button type="submit" form="fbDeleteForm" class="btn btn-danger btn-sm" onclick="return confirm('Remove this custom form? Applicants will get the standard application form again. Existing responses are kept.')"><i class="fas fa-trash" aria-hidden="true"></i> Remove custom form</button>
            </div>
        </div>
        <?php endif; ?>
    </aside>
</form>

<form method="POST" id="fbDeleteForm" hidden>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="delete_form">
    <input type="hidden" name="opportunity_id" value="<?= $opportunityId ?>">
</form>

</div><!-- /.page-stack -->

<script type="application/json" id="fbData"><?= json_encode($builderData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script src="js/form-builder.js?v=<?= (int)$jsVersion ?>"></script>

<?php include 'includes/footer.php'; ?>
