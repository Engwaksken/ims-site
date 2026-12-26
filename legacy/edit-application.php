<?php
declare(strict_types=1);

/*
| Edit the details on a submitted application (Administrators by default;
| permission "applications.edit" on Role Permissions).
|
| - Own-form responses (apply-form.php): every answer on the form.
| - Standard applications: the applicant and venture details.
| Consents and attached files stay as the applicant gave them. Drafts belong
| to the applicant and are not edited here. Every change is written to the
| application's history.
*/

ob_start();

$page_title = 'Edit Application';
require_once 'includes/header.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/application-statuses.php';
require_once __DIR__ . '/includes/application-forms.php';
require_once __DIR__ . '/includes/application-save.php';
require_once __DIR__ . '/includes/apply-form-fields.php';

if (strtolower((string)($_SESSION['role'] ?? '')) === 'applicant') {
    header('Location: my-applications');
    exit;
}
check_role(IMS_STAFF_ROLES);

$applicationId = (int)($_GET['id'] ?? 0);

$leave = static function (string $message, string $to, string $type = 'danger'): never {
    $_SESSION['notification'] = ['type' => $type, 'message' => $message];
    header('Location: ' . $to);
    exit;
};

if (!apf_can_edit_applications()) {
    $leave('You do not have permission to edit applications.', $applicationId > 0 ? 'view-application?id=' . $applicationId : 'application-opportunities');
}

$stmt = $conn->prepare(
    'SELECT a.*, o.opportunity_title FROM applications a
       LEFT JOIN application_opportunities o ON o.opportunity_id = a.opportunity_id
      WHERE a.application_id = ? LIMIT 1'
);
$stmt->bind_param('i', $applicationId);
$stmt->execute();
$app = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$app) {
    $leave('Application not found.', 'application-opportunities');
}
$viewUrl = 'view-application?id=' . $applicationId;
if ((app_status_canonical((string)$app['status']) ?: 'Draft') === 'Draft') {
    $leave('This application is still a draft. Only the applicant can change it until it is submitted.', $viewUrl);
}

/*
|--------------------------------------------------------------------------
| What can be edited
|--------------------------------------------------------------------------
*/
$snapshot = json_decode((string)($app['form_answers'] ?? ''), true);
$isFormApp = is_array($snapshot) && is_array($snapshot['answers'] ?? null);

if ($isFormApp) {
    $form = apf_load_form($conn, (int)$app['opportunity_id']);
    $state = apf_edit_state($form['questions'] ?? [], $snapshot['answers']);
    if (!$form) {
        // The form was removed: recognise the contact answers by their value.
        $targets = ['contact_person' => 'full_name', 'email' => 'email', 'phone' => 'phone',
            'contact_gender' => 'gender', 'district' => 'district', 'startup_name' => 'organisation'];
        foreach ($state['questions'] as &$q) {
            $answer = isset($state['items'][$q['id']])
                ? apf_answer_text((string)$q['type'], $state['items'][$q['id']]['value'] ?? '') : '';
            foreach ($targets as $column => $target) {
                if ($answer !== '' && $answer === (string)($app[$column] ?? '')) {
                    $q['maps_to'] = $target;
                    unset($targets[$column]);
                    break;
                }
            }
        }
        unset($q);
    }
} else {
    $yesNo = ['options' => ['Yes', 'No']];
    $fields = [
        apf_q('section', 'Applicant', ['id' => 'sec_applicant']),
        apf_q('short_text', 'Contact person', ['id' => 'contact_person', 'required' => true]),
        apf_q('single', 'Gender', ['id' => 'contact_gender', 'options' => ['Female', 'Male', 'Prefer not to say', 'Other']]),
        apf_q('email', 'Email address', ['id' => 'email', 'required' => true]),
        apf_q('phone', 'Phone number', ['id' => 'phone', 'required' => true]),
        apf_q('section', 'Venture', ['id' => 'sec_venture']),
        apf_q('short_text', 'Venture name', ['id' => 'startup_name', 'required' => true]),
        apf_q('dropdown', 'Business stage', ['id' => 'business_stage', 'options' => [
            'Early Revenue – generating initial revenue and validating the business model',
            'Growth Stage – growing customers and revenue with established product-market fit',
            'Scaling Stage – expanding rapidly across markets, segments, or geographies with established systems to support growth',
        ]]),
        apf_q('single', 'Has a physical location?', ['id' => 'has_physical_location'] + $yesNo),
        apf_q('short_text', 'District', ['id' => 'district']),
        apf_q('short_text', 'City / town', ['id' => 'city_town']),
        apf_q('paragraph', 'Physical address', ['id' => 'physical_address']),
        apf_q('short_text', 'Founded (month and year)', ['id' => 'founded_month']),
        apf_q('short_text', 'Website', ['id' => 'website']),
        apf_q('paragraph', 'Social media links', ['id' => 'social_media_links']),
    ];
    $columns = aps_columns($conn);
    $questions = [];
    $stored = [];
    foreach ($fields as $q) {
        $id = $q['id'];
        if ($q['type'] !== 'section') {
            if (!isset($columns[$id])) {
                continue; // older database
            }
            if (isset($q['options']) && strtolower((string)$columns[$id]['DATA_TYPE']) === 'enum'
                && preg_match_all("/'((?:[^']|'')*)'/", (string)$columns[$id]['COLUMN_TYPE'], $enum)) {
                $q['options'] = array_map(static fn(string $v): string => str_replace("''", "'", $v), $enum[1]);
            }
            if (trim((string)($app[$id] ?? '')) !== '') {
                $stored[] = ['id' => $id, 'type' => $q['type'], 'section' => '', 'label' => $q['label'], 'value' => (string)$app[$id]];
            }
        }
        $questions[] = $q;
    }
    $state = apf_edit_state($questions, $stored);
}

// Two administrators editing at once: the second is told instead of overwriting.
$version = sha1(json_encode([$state['items'], $app['contact_person'] ?? '', $app['email'] ?? '', $app['phone'] ?? ''], JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '');

/*
|--------------------------------------------------------------------------
| POST: save
|--------------------------------------------------------------------------
*/
$errors = [];
$raw = $state['raw'];
$other = $state['other'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $raw = apf_clean_raw(apf_merge_date_parts(is_array($_POST['f'] ?? null) ? $_POST['f'] : [], $_POST['f_date'] ?? null));
    $other = apf_clean_raw(is_array($_POST['f_other'] ?? null) ? $_POST['f_other'] : []);
    $result = apf_edit_apply($state, $raw, $other);
    $errors = $result['errors'];
    $changes = $result['changes'];

    if (!$isFormApp) {
        foreach ($changes as $change) {
            if ($change['id'] === 'website' && $change['to'] !== '' && filter_var($change['to'], FILTER_VALIDATE_URL) === false) {
                $errors['website'] = 'Website: enter the full address, starting with https://';
            }
        }
    }

    if (!verify_csrf_token((string)($_POST['csrf_token'] ?? ''))) {
        $errors['_'] = 'Your session expired. Please save again.';
    } elseif (!hash_equals($version, (string)($_POST['version'] ?? ''))) {
        $errors['_'] = 'Someone else changed this application while you were editing. Reload the page to see their changes, then make yours again.';
    }

    if (!$errors && !$changes) {
        $leave('Nothing was changed.', $viewUrl, 'info');
    }

    if (!$errors) {
        $now = date('Y-m-d H:i:s');
        $userId = (int)$_SESSION['user_id'];

        $update = [];
        if ($isFormApp) {
            // Summary columns (lists, exports, emails) follow the mapped answers.
            $values = static fn(array $items): array => array_column($items, 'value', 'id');
            $before = apf_mapped_columns($state['questions'], $values(array_values($state['items'])));
            $after = apf_mapped_columns($state['questions'], $values($result['items']));
            foreach ($before + $after as $column => $_) {
                if (($before[$column] ?? '') !== ($after[$column] ?? '')) {
                    $update[$column] = ($after[$column] ?? '') !== '' ? $after[$column] : null;
                }
            }
            // Without a business question the startup name is the applicant's name.
            $hasOrganisation = in_array('organisation', array_column($state['questions'], 'maps_to'), true);
            if (!$hasOrganisation && (string)($app['startup_name'] ?? '') !== ($before['startup_name'] ?? '')) {
                unset($update['startup_name']);
            }

            $snapshot['answers'] = $result['items'];
            $snapshot['edits'][] = ['at' => $now, 'by' => $userId, 'changes' => $changes];
            $update['form_answers'] = apf_json($snapshot);
        } else {
            foreach ($changes as $change) {
                $update[$change['id']] = null;
                foreach ($result['items'] as $item) {
                    if ($item['id'] === $change['id']) {
                        $update[$change['id']] = $item['value'];
                    }
                }
            }
        }

        $comment = 'Details edited: ' . implode('; ', array_map(
            static fn(array $c): string => mb_strimwidth($c['label'], 0, 60, '...') . ' (was: ' . mb_strimwidth($c['from'] !== '' ? $c['from'] : 'blank', 0, 60, '...') . ')',
            $changes
        ));
        $comment = mb_strimwidth($comment, 0, 250, '...');

        $inTransaction = false;
        try {
            $update = aps_fit($conn, $update, false, $isFormApp, array_column($state['questions'], 'label', 'id'));
            $inTransaction = $conn->begin_transaction();
            aps_update_submitted($conn, $applicationId, $update);

            $status = (string)$app['status'];
            $stmt = $conn->prepare(
                'INSERT INTO application_status_history (application_id, old_status, new_status, changed_by, comments)
                 VALUES (?, ?, ?, ?, ?)'
            );
            if (!$stmt || !$stmt->bind_param('issis', $applicationId, $status, $status, $userId, $comment) || !$stmt->execute()) {
                throw new RuntimeException('history: ' . ($stmt ? ims_db_error($stmt->error) : ims_db_error($conn->error)));
            }
            $stmt->close();
            $conn->commit();
        } catch (ApplicationAnswerException $e) {
            $errors['_'] = $e->getMessage();
        } catch (Throwable $e) {
            if ($inTransaction) {
                $conn->rollback();
            }
            error_log('edit-application ' . $applicationId . ': ' . $e->getMessage());
            $errors['_'] = 'The changes could not be saved. They are still on this page, so please try again.';
        }

        if (!$errors) {
            $n = count($changes);
            $leave($n . ' ' . ($n === 1 ? 'detail' : 'details') . ' updated.', $viewUrl, 'success');
        }
    }
}

/*
|--------------------------------------------------------------------------
| Page
|--------------------------------------------------------------------------
*/
$pages = [];
foreach ($state['questions'] as $q) {
    if ($q['type'] === 'section') {
        $pages[] = ['section' => $q, 'items' => []];
        continue;
    }
    if ($q['type'] === 'info') {
        continue;
    }
    if (!$pages) {
        $pages[] = ['section' => null, 'items' => []];
    }
    $pages[array_key_last($pages)]['items'][] = $q;
}
$pages = array_values(array_filter($pages, static fn(array $p): bool => (bool)$p['items']));

$reference = (string)($app['reference_number'] ?? '') ?: 'APP-' . str_pad((string)$applicationId, 6, '0', STR_PAD_LEFT);
$public = dirname(__DIR__) . '/public';
?>
<link rel="stylesheet" href="css/apply-form.css?v=<?= (int)(@filemtime($public . '/css/apply-form.css') ?: 1) ?>">

<div class="page-stack">

<div class="page-hero">
    <div>
        <h1><i class="fas fa-pen" aria-hidden="true"></i> Edit application details</h1>
        <p><?= af_e($reference) ?> | <?= af_e(($app['contact_person'] ?? '') ?: ($app['startup_name'] ?? '')) ?> | <?= af_e($app['opportunity_title'] ?? '') ?></p>
    </div>
    <div class="hero-actions">
        <a href="<?= af_e($viewUrl) ?>" class="btn"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to application</a>
    </div>
</div>

<div class="af-edit">
    <?php if ($errors): ?>
        <div class="af-banner af-banner--error" role="alert">
            <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
            <div>
                <strong><?= af_e($errors['_'] ?? 'Nothing was saved yet. Please check these answers.') ?></strong>
                <?php if ($listed = array_diff_key($errors, ['_' => 1])): ?>
                    <ul><?php foreach ($listed as $message): ?><li><?= af_e($message) ?></li><?php endforeach; ?></ul>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <div class="af-banner af-banner--info"><i class="fas fa-circle-info" aria-hidden="true"></i>
        <span>Changes are recorded in the application's history. The applicant is not notified, and the email they log in with stays the same.</span>
    </div>

    <form method="POST" action="edit-application?id=<?= $applicationId ?>" id="afForm" novalidate data-single="1">
        <?= csrf_field() ?>
        <input type="hidden" name="version" value="<?= af_e($version) ?>">

        <?php foreach ($pages as $i => $page): $sec = $page['section']; $cond = $sec['show_if'] ?? null; ?>
        <div class="af-page" data-page="<?= $i ?>"<?= $cond ? ' data-show-q="' . af_e($cond['q']) . '" data-show-v="' . af_e($cond['value']) . '"' : '' ?>>
            <?php if ($sec): ?><div class="af-card af-card--section"><h2><?= af_e($sec['label']) ?></h2></div><?php endif; ?>

            <?php foreach ($page['items'] as $q):
                $qid = $q['id'];
                $qcond = $q['show_if'] ?? null;
            ?>
            <div class="af-card af-q<?= isset($errors[$qid]) ? ' has-error' : '' ?>"<?= apf_is_half($q) ? ' data-half="1"' : '' ?> data-qid="<?= af_e($qid) ?>" data-type="<?= af_e($q['type']) ?>"<?= $qcond ? ' data-show-q="' . af_e($qcond['q']) . '" data-show-v="' . af_e($qcond['value']) . '"' : '' ?>>
                <label class="af-label" id="l_<?= af_e($qid) ?>" for="i_<?= af_e($qid) ?>"><?= af_e($q['label']) ?><?php if ($q['required']): ?> <span class="af-req" aria-label="required">*</span><?php endif; ?></label>
                <?php if ($q['type'] === 'consent'): ?>
                    <input type="checkbox" disabled hidden<?= isset($state['items'][$qid]) ? ' checked' : '' ?>>
                    <div class="af-locked"><?= isset($state['items'][$qid]) ? 'Agreed' : 'Not agreed' ?>. Only the applicant can give consent.</div>
                <?php elseif ($q['type'] === 'file'): ?>
                    <div class="af-locked"><?= isset($state['items'][$qid]) ? apf_answer_html($state['items'][$qid]) : 'No file attached' ?>. Files cannot be changed here.</div>
                <?php else: ?>
                    <?= af_input($q, $raw, $other) ?>
                <?php endif; ?>
                <div class="af-error" role="alert"><?= isset($errors[$qid]) ? af_e($errors[$qid]) : '' ?></div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>

        <div class="af-save">
            <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save changes</button>
            <a href="<?= af_e($viewUrl) ?>" class="btn btn-secondary">Cancel</a>
        </div>
    </form>
</div>

</div>

<script src="js/apply-form.js?v=<?= (int)(@filemtime($public . '/js/apply-form.js') ?: 1) ?>"></script>
<?php require_once 'includes/footer.php'; ?>
