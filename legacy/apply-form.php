<?php
declare(strict_types=1);

/*
| Public application form for an opportunity that has its own custom form
| (built on /opportunity-form-builder). Works like a Google Form: no account
| needed, sections are pages, "show only if" questions appear as answers
| are chosen, progress is kept in the browser until submitted.
| Each response is stored as an `applications` row (form_answers JSON).
| ?preview=1 lets opportunity managers see any form without submitting.
*/

// config.php starts the session with the hardened cookie settings.
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/application-forms.php';

$opportunityId = (int)($_GET['opportunity_id'] ?? $_POST['opportunity_id'] ?? 0);

$isManager = false;
if (!empty($_SESSION['user_id'])) {
    require_once __DIR__ . '/includes/permissions.php';
    $isManager = ims_allowed('opportunities.manage', ['Administrator', 'MEAL Lead', 'Programs Lead', 'Program Manager', 'Program Director'], 'Create, edit, publish, close and delete opportunities');
}
$preview = $isManager && !empty($_GET['preview']);

$stmt = $conn->prepare('SELECT * FROM application_opportunities WHERE opportunity_id = ? LIMIT 1');
$stmt->bind_param('i', $opportunityId);
$stmt->execute();
$opportunity = $stmt->get_result()->fetch_assoc() ?: null;
$stmt->close();

$form = $opportunity ? apf_load_form($conn, $opportunityId) : null;

$isOpen = $opportunity
    && ($opportunity['status'] ?? '') === 'Published'
    && !empty($opportunity['deadline'])
    && (string)$opportunity['deadline'] >= date('Y-m-d');

if (!$opportunity || !$form || (!$preview && (!$isOpen || !$form['is_enabled']))) {
    // No usable custom form: fall back to the standard flow / listing.
    header('Location: ' . ($opportunity && $isOpen ? '/submit-application?opportunity_id=' . $opportunityId : '/apply-embed'));
    exit;
}

$questions = $form['questions'];
$brand = ims_brand();
$brandName = $brand['name'];

$maxApplicants = (int)($opportunity['max_applicants'] ?? 0);
$submittedCount = 0;
if ($maxApplicants > 0) {
    $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM applications WHERE opportunity_id = ? AND status <> 'Draft'");
    $stmt->bind_param('i', $opportunityId);
    $stmt->execute();
    $submittedCount = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
    $stmt->close();
}
$isFull = $maxApplicants > 0 && $submittedCount >= $maxApplicants;

/*
|--------------------------------------------------------------------------
| POST: validate and store the response
|--------------------------------------------------------------------------
*/
$errors = [];
$posted = [];
$postedOther = [];
$done = null;

if (!empty($_GET['done']) && isset($_SESSION['apf_done'][$opportunityId])) {
    $done = $_SESSION['apf_done'][$opportunityId];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $posted = is_array($_POST['f'] ?? null) ? $_POST['f'] : [];
    $postedOther = is_array($_POST['f_other'] ?? null) ? $_POST['f_other'] : [];

    $token = (string)($_POST['csrf_token'] ?? '');
    $nonce = (string)($_POST['apf_nonce'] ?? '');
    $expectedNonce = (string)($_SESSION['apf_nonce'][$opportunityId] ?? '');

    if ($preview) {
        $errors['_'] = 'This is a preview: responses are not saved.';
    } elseif ($token === '' || !hash_equals(csrf_token(), $token)) {
        $errors['_'] = 'Your session expired. Please submit again.';
    } elseif ($expectedNonce === '' || !hash_equals($expectedNonce, $nonce)) {
        // Second click / resubmitted page after a successful save.
        if (isset($_SESSION['apf_done'][$opportunityId])) {
            header('Location: /apply-form?opportunity_id=' . $opportunityId . '&done=1');
            exit;
        }
        $errors['_'] = 'This form was already submitted or has expired. Please reload the page and try again.';
    } elseif ($isFull) {
        $errors['_'] = 'This opportunity has reached the maximum number of applicants.';
    } elseif (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $errors['_'] = 'The files you attached are larger than the server accepts in one submission (' . app_upload_format_bytes(app_upload_post_limit_bytes()) . '). Please attach smaller files.';
    } else {
        $result = apf_collect($questions, $_POST, $_FILES);
        $errors = $result['errors'];

        if (!$errors) {
            $upload = apf_store_files($questions, $result['visible'], $_FILES, $opportunityId);
            if ($upload['error'] !== null) {
                $errors['_'] = $upload['error'];
            } else {
                $answers = $result['answers'] + $upload['files'];
                // Keep form order.
                $ordered = [];
                foreach ($questions as $q) {
                    if (array_key_exists($q['id'], $answers)) {
                        $ordered[$q['id']] = $answers[$q['id']];
                    }
                }

                $columns = apf_mapped_columns($questions, $ordered);
                $snapshot = apf_json(apf_snapshot($form, $ordered));
                $now = date('Y-m-d H:i:s');
                // Responses link to the account only for a signed-in applicant
                // (staff registering people at outreach events stay unlinked).
                $role = strtolower((string)($_SESSION['role'] ?? ''));
                $submittedBy = !empty($_SESSION['user_id']) && $role === 'applicant' ? (int)$_SESSION['user_id'] : null;

                $fields = array_merge([
                    'opportunity_id' => $opportunityId,
                    'submitted_by'   => $submittedBy,
                    'form_id'        => (int)$form['form_id'],
                    'form_answers'   => $snapshot,
                    'status'         => 'Submitted',
                    'submitted_at'   => $now,
                    'last_saved_at'  => $now,
                ], $columns);

                try {
                    $conn->begin_transaction();

                    $cols = array_keys($fields);
                    $sql = 'INSERT INTO applications (`' . implode('`, `', $cols) . '`) VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')';
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new RuntimeException('prepare: ' . $conn->error);
                    }
                    $values = array_values($fields);
                    $refs = [str_repeat('s', count($values))];
                    foreach ($values as $i => $v) {
                        $values[$i] = $v === null ? null : (string)$v;
                        $refs[] = &$values[$i];
                    }
                    call_user_func_array([$stmt, 'bind_param'], $refs);
                    if (!$stmt->execute()) {
                        throw new RuntimeException('insert: ' . $stmt->error);
                    }
                    $applicationId = (int)$stmt->insert_id;
                    $stmt->close();

                    $reference = 'APP-' . str_pad((string)$applicationId, 6, '0', STR_PAD_LEFT);
                    $stmt = $conn->prepare('UPDATE applications SET reference_number = ? WHERE application_id = ? LIMIT 1');
                    $stmt->bind_param('si', $reference, $applicationId);
                    $stmt->execute();
                    $stmt->close();

                    $stmt = $conn->prepare(
                        "INSERT INTO application_status_history (application_id, old_status, new_status, changed_by, comments)
                         VALUES (?, NULL, 'Submitted', ?, 'Submitted through the application form')"
                    );
                    if ($stmt) {
                        $stmt->bind_param('ii', $applicationId, $submittedBy);
                        $stmt->execute();
                        $stmt->close();
                    }

                    $conn->commit();
                } catch (Throwable $e) {
                    $conn->rollback();
                    foreach ($upload['stored'] as $path) {
                        app_upload_delete_file($path);
                    }
                    error_log('apply-form save failed. Opportunity=' . $opportunityId . ' Error=' . $e->getMessage());
                    $errors['_'] = 'We could not save your application. Please try again.';
                }

                if (!$errors) {
                    $email = (string)($columns['email'] ?? '');
                    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        try {
                            require_once __DIR__ . '/includes/mail-function.php';
                            if (function_exists('send_application_confirmation')) {
                                send_application_confirmation($email, (string)($columns['startup_name'] ?? 'Your application'), $applicationId);
                            }
                        } catch (Throwable $e) {
                            error_log('apply-form confirmation email failed: ' . $e->getMessage());
                        }
                    }

                    unset($_SESSION['apf_nonce'][$opportunityId]);
                    $_SESSION['apf_done'][$opportunityId] = [
                        'reference' => $reference,
                        'name' => (string)($columns['contact_person'] ?? ''),
                        'at' => $now,
                    ];
                    header('Location: /apply-form?opportunity_id=' . $opportunityId . '&done=1');
                    exit;
                }
            }
        }
    }
}

if (empty($_SESSION['apf_nonce'][$opportunityId])) {
    $_SESSION['apf_nonce'][$opportunityId] = bin2hex(random_bytes(16));
}
$nonce = $_SESSION['apf_nonce'][$opportunityId];

/*
|--------------------------------------------------------------------------
| Rendering helpers
|--------------------------------------------------------------------------
*/
function af_e(mixed $v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function af_value(string $id): mixed
{
    global $posted;
    return $posted[$id] ?? null;
}

function af_input(array $q): string
{
    global $postedOther;

    $id = $q['id'];
    $name = 'f[' . $id . ']';
    $req = !empty($q['required']) ? ' required' : '';
    $val = af_value($id);
    $scalar = is_array($val) ? '' : (string)$val;
    $describedBy = ($q['help'] ?? '') !== '' ? ' aria-describedby="h_' . $id . '"' : '';
    $otherVal = af_e($postedOther[$id] ?? '');

    switch ($q['type']) {
        case 'short_text':
            $max = !empty($q['max_length']) ? ' maxlength="' . (int)$q['max_length'] . '"' : '';
            $words = !empty($q['max_words']) ? ' data-max-words="' . (int)$q['max_words'] . '"' : '';
            return '<input type="text" class="af-input" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '"' . $req . $max . $words . $describedBy . '>'
                . (!empty($q['max_words']) ? '<div class="af-words" data-for="i_' . $id . '"></div>' : '');

        case 'paragraph':
            $words = !empty($q['max_words']) ? ' data-max-words="' . (int)$q['max_words'] . '"' : '';
            return '<textarea class="af-input" rows="4" id="i_' . $id . '" name="' . $name . '"' . $req . $words . $describedBy . '>' . af_e($scalar) . '</textarea>'
                . (!empty($q['max_words']) ? '<div class="af-words" data-for="i_' . $id . '"></div>' : '');

        case 'email':
            return '<input type="email" class="af-input" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '" autocomplete="email"' . $req . $describedBy . '>';

        case 'phone':
            return '<input type="tel" class="af-input" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '" autocomplete="tel" pattern="[0-9+ ().-]{9,20}"' . $req . $describedBy . '>';

        case 'number':
            return '<input type="text" inputmode="decimal" class="af-input af-input--short" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '" pattern="-?[0-9][0-9,]*(\.[0-9]+)?"' . $req . $describedBy . '>';

        case 'date':
            return '<input type="date" class="af-input af-input--short" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '"' . $req . $describedBy . '>';

        case 'dropdown':
            $h = '<select class="af-input" id="i_' . $id . '" name="' . $name . '"' . $req . $describedBy . ' data-has-other="' . (!empty($q['other']) ? '1' : '0') . '"><option value="">Choose</option>';
            foreach ($q['options'] ?? [] as $opt) {
                $h .= '<option' . ($scalar === $opt ? ' selected' : '') . '>' . af_e($opt) . '</option>';
            }
            if (!empty($q['other'])) {
                $h .= '<option value="__other__"' . ($scalar === '__other__' ? ' selected' : '') . '>Other</option>';
            }
            $h .= '</select>';
            if (!empty($q['other'])) {
                $h .= '<input type="text" class="af-input af-other" name="f_other[' . $id . ']" value="' . $otherVal . '" placeholder="Please specify" aria-label="Other, please specify">';
            }
            return $h;

        case 'single':
        case 'multi':
            $multi = $q['type'] === 'multi';
            $chosen = $multi ? (is_array($val) ? array_map('strval', $val) : []) : [$scalar];
            $h = '<div class="af-choices' . (count($q['options'] ?? []) > 6 ? ' af-choices--cols' : '') . '" role="' . ($multi ? 'group' : 'radiogroup') . '" aria-labelledby="l_' . $id . '">';
            $inputName = $multi ? $name . '[]' : $name;
            $type = $multi ? 'checkbox' : 'radio';
            foreach ($q['options'] ?? [] as $opt) {
                $h .= '<label class="af-choice"><input type="' . $type . '" name="' . $inputName . '" value="' . af_e($opt) . '"'
                    . (in_array($opt, $chosen, true) ? ' checked' : '') . (!$multi ? $req : '') . '> <span>' . af_e($opt) . '</span></label>';
            }
            if (!empty($q['other'])) {
                $h .= '<label class="af-choice af-choice--other"><input type="' . $type . '" name="' . $inputName . '" value="__other__"'
                    . (in_array('__other__', $chosen, true) ? ' checked' : '') . (!$multi ? $req : '') . '> <span>Other:</span>'
                    . '<input type="text" class="af-input af-other" name="f_other[' . $id . ']" value="' . $otherVal . '" aria-label="Other, please specify"></label>';
            }
            return $h . '</div>';

        case 'scale':
            $max = (int)($q['scale_max'] ?? 5);
            $h = '<div class="af-scale" role="radiogroup" aria-labelledby="l_' . $id . '">';
            $h .= '<span class="af-scale-label">' . af_e($q['scale_min_label'] ?? '') . '</span>';
            for ($i = 1; $i <= $max; $i++) {
                $h .= '<label class="af-scale-point"><span>' . $i . '</span><input type="radio" name="' . $name . '" value="' . $i . '"' . ($scalar === (string)$i ? ' checked' : '') . $req . '></label>';
            }
            return $h . '<span class="af-scale-label">' . af_e($q['scale_max_label'] ?? '') . '</span></div>';

        case 'group':
            $h = '<div class="af-group">';
            foreach (($q['rows'] ?? []) as $i => $row) {
                $rowVal = is_array($val) ? (string)($val[$i] ?? '') : '';
                $h .= '<label class="af-group-row"><span>' . af_e($row) . '</span><input type="text" class="af-input" name="' . $name . '[' . $i . ']" value="' . af_e($rowVal) . '"' . $req . '></label>';
            }
            return $h . '</div>';

        case 'file':
            return '<input type="file" class="af-input" id="i_' . $id . '" name="file_' . $id . '"' . $req . $describedBy . '>'
                . '<div class="af-hint">Max ' . af_e(app_upload_format_bytes(app_upload_limit_bytes())) . '. If the page shows an error, attach the file again.</div>';

        case 'consent':
            return '<div class="af-consent">' . ($q['body'] ?? '') . '</div>'
                . '<label class="af-choice af-choice--consent"><input type="checkbox" name="' . $name . '" value="1"' . ($scalar !== '' ? ' checked' : '') . $req . '> <span>I agree</span></label>';
    }

    return '';
}

/* Split into pages at each section. */
$pages = [];
$current = ['section' => null, 'items' => []];
foreach ($questions as $q) {
    if ($q['type'] === 'section') {
        if ($current['section'] !== null || $current['items']) {
            $pages[] = $current;
        }
        $current = ['section' => $q, 'items' => []];
        continue;
    }
    $current['items'][] = $q;
}
$pages[] = $current;

// After a failed submit, open the first page that has an error.
$errorPage = 0;
if ($errors) {
    foreach ($pages as $pi => $page) {
        foreach ($page['items'] as $q) {
            if (isset($errors[$q['id']])) {
                $errorPage = $pi;
                break 2;
            }
        }
    }
}

$questionNumber = 0;
$pageTitle = ($form['title'] ?: $opportunity['opportunity_title']) . ' - ' . $brandName;
$cssVersion = @filemtime(dirname(__DIR__) . '/public/css/apply-form.css') ?: 1;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= af_e($pageTitle) ?></title>
<link rel="icon" type="image/png" href="<?= af_e($brand['favicon']) ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" integrity="sha384-t1nt8BQoYMLFN5p42tRAtuAAFQaCQODekUVeKKZrEnEyp4H2R0RHFz0KWpmj7i8g" crossorigin="anonymous" referrerpolicy="no-referrer">
<?= ims_theme_style_tag((array)($GLOBALS['IMS_SITE_BRANDING']['theme'] ?? [])) ?>
<link rel="stylesheet" href="css/apply-form.css?v=<?= (int)$cssVersion ?>">
</head>
<body>

<header class="af-topbar">
    <a href="./" class="af-brand" aria-label="<?= af_e($brandName) ?> home"><img src="<?= af_e($brand['logo']) ?>" alt="<?= af_e($brandName) ?>"></a>
    <span class="af-deadline"><i class="fas fa-clock" aria-hidden="true"></i> Closes <?= af_e(date('d M Y', strtotime((string)$opportunity['deadline']))) ?></span>
</header>

<main class="af-shell">

<?php if ($preview): ?>
    <div class="af-banner af-banner--preview"><i class="fas fa-eye" aria-hidden="true"></i> Preview<?= !$form['is_enabled'] ? ' (form is switched off)' : '' ?><?= !$isOpen ? ' (opportunity is not open)' : '' ?>. Responses are not saved. <a href="/opportunity-form-builder?id=<?= $opportunityId ?>">Back to the builder</a></div>
<?php endif; ?>

<section class="af-card af-card--head">
    <h1><?= af_e($form['title'] ?: $opportunity['opportunity_title']) ?></h1>
    <?php if ((string)$form['title'] !== (string)$opportunity['opportunity_title']): ?>
        <p class="af-sub"><?= af_e($opportunity['opportunity_title']) ?></p>
    <?php endif; ?>
    <?php if (!$done && !empty($form['intro_html'])): ?>
        <div class="af-rich"><?= $form['intro_html'] /* cleaned on save by apf_clean_html */ ?></div>
    <?php endif; ?>
    <?php if (!$done && (trim(strip_tags((string)($opportunity['description'] ?? ''))) !== '' || trim(strip_tags((string)($opportunity['eligibility_description_html'] ?? ''))) !== '')): ?>
        <details class="af-about">
            <summary>About this opportunity</summary>
            <div class="af-rich">
                <?= (string)($opportunity['description'] ?? '') /* sanitised on save by opportunity-process.php */ ?>
                <?php if (trim(strip_tags((string)($opportunity['eligibility_description_html'] ?? ''))) !== ''): ?>
                    <h4><?= af_e($opportunity['eligibility_heading'] ?: 'Eligibility') ?></h4>
                    <?= (string)$opportunity['eligibility_description_html'] ?>
                <?php endif; ?>
            </div>
        </details>
    <?php endif; ?>
    <?php if (!$done): ?><p class="af-required-note"><span class="af-req">*</span> Indicates required question</p><?php endif; ?>
</section>

<?php if ($done): ?>
    <section class="af-card af-done">
        <i class="fas fa-circle-check" aria-hidden="true"></i>
        <h2>Response submitted</h2>
        <p><?= nl2br(af_e($form['confirmation_message'] ?: 'Thank you. Your application has been received.')) ?></p>
        <p class="af-ref">Reference: <strong><?= af_e($done['reference'] ?? '') ?></strong></p>
        <a class="af-btn af-btn--ghost" href="/apply-form?opportunity_id=<?= $opportunityId ?>" data-new-response>Submit another response</a>
    </section>
    <script>try { localStorage.removeItem('apf_<?= $opportunityId ?>'); } catch (e) {}</script>
<?php elseif ($isFull && !$preview): ?>
    <section class="af-card af-done af-done--closed">
        <i class="fas fa-lock" aria-hidden="true"></i>
        <h2>Applications are full</h2>
        <p>This opportunity has reached the maximum number of applicants.</p>
    </section>
<?php else: ?>

    <?php if ($errors): ?>
        <div class="af-banner af-banner--error" role="alert">
            <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
            <div>
                <?php if (isset($errors['_'])): ?><strong><?= af_e($errors['_']) ?></strong><?php else: ?><strong>Please check the highlighted answers.</strong><?php endif; ?>
                <?php $listed = array_diff_key($errors, ['_' => 1]); if ($listed): ?>
                    <ul><?php foreach ($listed as $msg): ?><li><?= af_e($msg) ?></li><?php endforeach; ?></ul>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <form method="POST" action="/apply-form?opportunity_id=<?= $opportunityId ?><?= $preview ? '&amp;preview=1' : '' ?>" enctype="multipart/form-data" id="afForm" novalidate data-key="apf_<?= $opportunityId ?>" data-start-page="<?= $errorPage ?>" data-restore="<?= $errors ? '0' : '1' ?>">
        <input type="hidden" name="csrf_token" value="<?= af_e(csrf_token()) ?>">
        <input type="hidden" name="apf_nonce" value="<?= af_e($nonce) ?>">
        <input type="hidden" name="opportunity_id" value="<?= $opportunityId ?>">

        <?php foreach ($pages as $pi => $page):
            $sec = $page['section'];
            $cond = $sec['show_if'] ?? null;
        ?>
        <div class="af-page" data-page="<?= $pi ?>"<?= $cond ? ' data-show-q="' . af_e($cond['q']) . '" data-show-v="' . af_e($cond['value']) . '"' : '' ?>>
            <?php if ($sec): ?>
                <div class="af-card af-card--section">
                    <h2><?= af_e($sec['label']) ?></h2>
                    <?php if (($sec['help'] ?? '') !== ''): ?><p><?= nl2br(af_e($sec['help'])) ?></p><?php endif; ?>
                </div>
            <?php endif; ?>

            <?php foreach ($page['items'] as $q):
                $qid = $q['id'];
                $qcond = $q['show_if'] ?? null;
                $condAttr = $qcond ? ' data-show-q="' . af_e($qcond['q']) . '" data-show-v="' . af_e($qcond['value']) . '"' : '';
            ?>
                <?php if ($q['type'] === 'info'): ?>
                    <div class="af-card af-card--info" data-qid="<?= af_e($qid) ?>"<?= $condAttr ?>>
                        <?php if ($q['label'] !== ''): ?><h3><?= af_e($q['label']) ?></h3><?php endif; ?>
                        <div class="af-rich"><?= $q['body'] ?? '' /* cleaned on save */ ?></div>
                    </div>
                <?php else: $questionNumber++; ?>
                    <div class="af-card af-q<?= isset($errors[$qid]) ? ' has-error' : '' ?>" data-qid="<?= af_e($qid) ?>" data-type="<?= af_e($q['type']) ?>"<?= $condAttr ?>>
                        <label class="af-label" id="l_<?= af_e($qid) ?>" for="i_<?= af_e($qid) ?>">
                            <?= af_e($q['label']) ?><?php if (!empty($q['required'])): ?> <span class="af-req" aria-label="required">*</span><?php endif; ?>
                        </label>
                        <?php if (($q['help'] ?? '') !== ''): ?><div class="af-help" id="h_<?= af_e($qid) ?>"><?= nl2br(af_e($q['help'])) ?></div><?php endif; ?>
                        <?= af_input($q) ?>
                        <div class="af-error" role="alert"><?= isset($errors[$qid]) ? '<i class="fas fa-circle-exclamation" aria-hidden="true"></i> ' . af_e($errors[$qid]) : '' ?></div>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>

            <div class="af-nav">
                <button type="button" class="af-btn af-btn--ghost" data-nav="back"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back</button>
                <button type="button" class="af-btn" data-nav="next">Next <i class="fas fa-arrow-right" aria-hidden="true"></i></button>
                <button type="submit" class="af-btn af-btn--submit" data-nav="submit"><i class="fas fa-paper-plane" aria-hidden="true"></i> Submit</button>
                <span class="af-progress" aria-live="polite"></span>
                <button type="button" class="af-link" data-nav="clear">Clear form</button>
            </div>
        </div>
        <?php endforeach; ?>
    </form>
<?php endif; ?>

<p class="af-foot">Your answers are kept on this device until you submit. &middot; <?= af_e($brandName) ?></p>
</main>

<script src="js/apply-form.js?v=<?= (int)(@filemtime(dirname(__DIR__) . '/public/js/apply-form.js') ?: 1) ?>"></script>
</body>
</html>
