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
require_once __DIR__ . '/includes/application-save.php';
require_once __DIR__ . '/includes/opportunity-guide.php';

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
| Who is applying, and which draft is open
|--------------------------------------------------------------------------
| Same rules as the standard form: drafts belong to an Applicant account.
| Guests give an email; a new Applicant account is made for it (temporary
| password shown on /draft-saved and emailed). An email that already has an
| account must log in first. Signed-in staff (e.g. registering people at an
| outreach event) submit without linking or creating accounts.
*/
$sessionUserId = (int)($_SESSION['user_id'] ?? 0);
$sessionRole = strtolower((string)($_SESSION['role'] ?? ''));
$isApplicant = $sessionUserId > 0 && $sessionRole === 'applicant';
$isGuest = $sessionUserId < 1;
$canDraft = !$preview && ($isGuest || $isApplicant);

// The applicant's email and phone are always required: the account, its
// login details and updates go there.
$questions = apf_require_contacts($questions);

$draftId = (int)($_GET['draft_id'] ?? $_POST['draft_id'] ?? 0);
$draft = null;
if ($draftId > 0) {
    $draft = $isApplicant ? apf_load_draft($conn, $draftId, $opportunityId, $sessionUserId) : null;
    if (!$draft) {
        $_SESSION['apf_notice'] = $isGuest
            ? 'Please log in to continue your saved draft.'
            : 'That draft could not be opened. It may already have been submitted.';
        header('Location: ' . ($isGuest ? '/login' : '/apply-form?opportunity_id=' . $opportunityId));
        exit;
    }
} elseif ($isApplicant && empty($_GET['done']) && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' && empty($_GET['new'])) {
    // Reopen the applicant's own draft instead of starting again.
    $latest = apf_latest_draft_id($conn, $opportunityId, $sessionUserId);
    if ($latest > 0) {
        header('Location: /apply-form?opportunity_id=' . $opportunityId . '&draft_id=' . $latest);
        exit;
    }
}
$draftFiles = $draft['files'] ?? [];

/*
|--------------------------------------------------------------------------
| POST: save a draft or submit
|--------------------------------------------------------------------------
*/
$errors = [];
$posted = $draft['raw'] ?? [];
$postedOther = $draft['other'] ?? [];
$done = null;
$notice = (string)($_SESSION['apf_notice'] ?? '');
unset($_SESSION['apf_notice']);

if (!empty($_GET['done']) && isset($_SESSION['apf_done'][$opportunityId])) {
    $done = $_SESSION['apf_done'][$opportunityId];
}

$accountExists = '';
$accountEmail = '';
if ($isApplicant) {
    $stmt = $conn->prepare('SELECT email FROM users WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $sessionUserId);
    $stmt->execute();
    $accountEmail = (string)($stmt->get_result()->fetch_assoc()['email'] ?? '');
    $stmt->close();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    // Date-of-birth dropdowns arrive as f_date[id][d|m|y].
    $posted = apf_clean_raw(apf_merge_date_parts(is_array($_POST['f'] ?? null) ? $_POST['f'] : [], $_POST['f_date'] ?? null));
    $postedOther = apf_clean_raw(is_array($_POST['f_other'] ?? null) ? $_POST['f_other'] : []);
    $isDraftSave = ($_POST['form_action'] ?? '') === 'draft';

    $token = (string)($_POST['csrf_token'] ?? '');
    $nonce = (string)($_POST['apf_nonce'] ?? '');
    $expectedNonce = (string)($_SESSION['apf_nonce'][$opportunityId] ?? '');

    if ($preview) {
        $errors['_'] = 'This is a preview: responses are not saved.';
    } elseif ($token === '' || !hash_equals(csrf_token(), $token)) {
        $errors['_'] = 'Your session expired. Please try again.';
    } elseif ($expectedNonce === '' || !hash_equals($expectedNonce, $nonce)) {
        // Second click / resubmitted page after a successful submit.
        if (isset($_SESSION['apf_done'][$opportunityId])) {
            header('Location: /apply-form?opportunity_id=' . $opportunityId . '&done=1');
            exit;
        }
        $errors['_'] = 'This form was already submitted or has expired. Please reload the page and try again.';
    } elseif ($isDraftSave && !$canDraft) {
        $errors['_'] = 'Drafts can be saved by applicants only.';
    } elseif (!$isDraftSave && $isFull) {
        $errors['_'] = 'This opportunity has reached the maximum number of applicants.';
    } elseif (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $errors['_'] = 'The files you attached are larger than the server accepts in one submission (' . app_upload_format_bytes(app_upload_post_limit_bytes()) . '). Please attach smaller files.';
    } else {
        $result = apf_collect($questions, ['f' => $posted, 'f_other' => $postedOther], $_FILES, $draftFiles);
        // A draft keeps whatever was typed; only a submission must be complete and valid.
        $errors = $isDraftSave ? [] : $result['errors'];
        $columns = apf_mapped_columns($questions, $result['answers']);

        // Email that identifies the applicant account.
        $email = '';
        if ($isApplicant) {
            $email = $accountEmail;
        } elseif ($isGuest) {
            $email = trim((string)($columns['email'] ?? ''));
            if ($email === '' && $isDraftSave) {
                $email = trim((string)($_POST['draft_email'] ?? ''));
            }
        }
        if ($isGuest && $isDraftSave && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['_'] = 'Enter a valid email address to save your draft. We create your applicant account with it so you can come back and finish later.';
        }

        // An email that already has an account: the applicant logs in and
        // applies from their dashboard (checked first, before other errors).
        $userInfo = ['user_id' => $isApplicant ? $sessionUserId : 0, 'is_new' => false, 'temp_password' => null];
        if ($isGuest && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && apf_account_exists($conn, $email)) {
            $accountExists = $email;
            $errors = ['_' => 'An account already exists for ' . $email . '. Please log in and apply through your dashboard.'];
        }

        // Account: create for a new email, never attach to someone else's.
        if (!$errors && $isGuest && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            try {
                $userInfo = apf_get_or_create_user($conn, $email, (string)($columns['contact_person'] ?? '') ?: 'Applicant');
                if (!$userInfo['is_new']) {
                    $accountExists = $email;
                    $errors['_'] = 'An account already exists for ' . $email . '. Please log in and apply through your dashboard.';
                }
            } catch (Throwable $e) {
                error_log('apply-form account: ' . $e->getMessage());
                $errors['_'] = 'We could not create your applicant account. Please try again.';
            }
        }

        if (!$errors) {
            $upload = apf_store_files($questions, $result['visible'], $_FILES, $opportunityId);
            if ($upload['error'] !== null) {
                $errors['_'] = $upload['error'];
                // Not saved: let them try again with the same email.
                aps_remove_new_account($conn, $userInfo['is_new'] ? (int)$userInfo['user_id'] : 0);
            }
        }

        if (!$errors) {
            // Files: newly uploaded ones replace the draft's; others are kept.
            $files = [];
            $replaced = [];
            foreach ($questions as $q) {
                $id = $q['id'];
                if ($q['type'] !== 'file') {
                    continue;
                }
                if (isset($upload['files'][$id])) {
                    $files[$id] = $upload['files'][$id];
                    if (!empty($draftFiles[$id]['path'])) {
                        $replaced[] = $draftFiles[$id]['path'];
                    }
                } elseif (!empty($draftFiles[$id]) && (!empty($result['visible'][$id]) || $isDraftSave)) {
                    $files[$id] = $draftFiles[$id];
                }
            }

            $submittedBy = $userInfo['user_id'] > 0 ? (int)$userInfo['user_id'] : null;
            $now = date('Y-m-d H:i:s');

            if ($isDraftSave) {
                $payload = [
                    'draft'    => true,
                    'form_id'  => (int)$form['form_id'],
                    'saved_at' => $now,
                    'raw'      => ['f' => $posted, 'f_other' => $postedOther],
                    'files'    => $files,
                ];
                $status = 'Draft';
            } else {
                $answers = $result['answers'];
                foreach ($files as $id => $file) {
                    if (!empty($result['visible'][$id])) {
                        $answers[$id] = $file;
                    }
                }
                $ordered = [];
                foreach ($questions as $q) {
                    if (array_key_exists($q['id'], $answers)) {
                        $ordered[$q['id']] = $answers[$q['id']];
                    }
                }
                $payload = apf_snapshot($form, $ordered);
                $status = 'Submitted';
            }

            $fields = array_merge([
                'opportunity_id' => $opportunityId,
                'submitted_by'   => $submittedBy,
                'form_id'        => (int)$form['form_id'],
                'form_answers'   => apf_json($payload),
                'status'         => $status,
                'last_saved_at'  => $now,
            ], $columns);
            if (!$isDraftSave) {
                $fields['submitted_at'] = $now;
            }
            if ($draft) {
                unset($fields['opportunity_id']);
            }

            try {
                $conn->begin_transaction();

                $applicationId = apf_write_application($conn, $fields, $draft ? (int)$draft['application_id'] : 0);

                $reference = '';
                if (!$isDraftSave) {
                    $reference = 'APP-' . str_pad((string)$applicationId, 6, '0', STR_PAD_LEFT);
                    $stmt = $conn->prepare('UPDATE applications SET reference_number = ? WHERE application_id = ? LIMIT 1');
                    $stmt->bind_param('si', $reference, $applicationId);
                    $stmt->execute();
                    $stmt->close();
                }

                $oldStatus = $draft ? 'Draft' : null;
                $comment = $isDraftSave ? 'Draft saved' : 'Submitted through the application form';
                $stmt = $conn->prepare(
                    'INSERT INTO application_status_history (application_id, old_status, new_status, changed_by, comments)
                     VALUES (?, ?, ?, ?, ?)'
                );
                if ($stmt) {
                    $stmt->bind_param('issis', $applicationId, $oldStatus, $status, $submittedBy, $comment);
                    $stmt->execute();
                    $stmt->close();
                }

                $conn->commit();

                foreach ($replaced as $path) {
                    app_upload_delete_file($path);
                }
            } catch (Throwable $e) {
                $conn->rollback();
                foreach ($upload['stored'] as $path) {
                    app_upload_delete_file($path);
                }
                error_log('apply-form save failed. Opportunity=' . $opportunityId . ' Error=' . $e->getMessage());
                aps_remove_new_account($conn, $userInfo['is_new'] ? (int)$userInfo['user_id'] : 0);
                $errors['_'] = 'We could not save your application. Your answers are still on the form. Please try again.';
            }

            if (!$errors) {
                require_once __DIR__ . '/includes/mail-function.php';
                $name = (string)($columns['contact_person'] ?? '') ?: 'Applicant';
                $title = (string)($columns['startup_name'] ?? '') ?: (string)$opportunity['opportunity_title'];

                // Emails go out after the browser has moved on (aps_redirect_then_continue).
                if ($isDraftSave) {
                    if ($isGuest) {
                        // Same confirmation page as the standard form (account details).
                        $_SESSION['draft_saved'] = true;
                        $_SESSION['draft_id'] = $applicationId;
                        $_SESSION['draft_startup'] = $title;
                        $_SESSION['draft_email'] = $email;
                        $_SESSION['draft_is_new_user'] = $userInfo['is_new'];
                        $_SESSION['draft_temp_pass'] = $userInfo['temp_password'];
                        aps_redirect_then_continue('/draft-saved');
                    } else {
                        $_SESSION['apf_notice'] = 'Draft saved at ' . date('H:i') . '. You can come back to it any time from My Applications.';
                        aps_redirect_then_continue('/apply-form?opportunity_id=' . $opportunityId . '&draft_id=' . $applicationId);
                    }

                    try {
                        if ($email !== '') {
                            if ($userInfo['is_new']) {
                                send_draft_saved_email($email, $name, $title, $applicationId, (string)$userInfo['temp_password']);
                            } elseif (!$draft) {
                                send_draft_updated_email($email, $name, $title, $applicationId);
                            }
                        }
                    } catch (Throwable $e) {
                        error_log('apply-form draft email failed: ' . $e->getMessage());
                    }
                    exit;
                }

                // New account made at submission: they are emailed the login details
                // with a temporary password (same as a saved draft).
                $sendAccount = $userInfo['is_new'] && $email !== '' && (string)$userInfo['temp_password'] !== '';

                unset($_SESSION['apf_nonce'][$opportunityId]);
                $_SESSION['apf_done'][$opportunityId] = [
                    'reference' => $reference,
                    'name' => (string)($columns['contact_person'] ?? ''),
                    'at' => $now,
                    'account_email' => $userInfo['is_new'] ? $email : '',
                    'account_emailed' => $sendAccount,
                    // Shown once on the confirmation page, then forgotten.
                    'temp_password' => $userInfo['is_new'] ? (string)$userInfo['temp_password'] : '',
                    'has_account' => $submittedBy !== null,
                ];
                aps_redirect_then_continue('/apply-form?opportunity_id=' . $opportunityId . '&done=1');

                $confirmTo = (string)($columns['email'] ?? '') ?: $email;
                if ($confirmTo !== '' && filter_var($confirmTo, FILTER_VALIDATE_EMAIL)) {
                    try {
                        send_application_confirmation($confirmTo, $title, $applicationId);
                    } catch (Throwable $e) {
                        error_log('apply-form confirmation email failed: ' . $e->getMessage());
                    }
                }
                if ($sendAccount) {
                    try {
                        send_application_account_email($email, $name, $title, $reference, (string)$userInfo['temp_password']);
                    } catch (Throwable $e) {
                        error_log('apply-form account email failed: ' . $e->getMessage());
                    }
                }
                exit;
            }
        }
    }
}

if (empty($_SESSION['apf_nonce'][$opportunityId])) {
    $_SESSION['apf_nonce'][$opportunityId] = bin2hex(random_bytes(16));
}
$nonce = $_SESSION['apf_nonce'][$opportunityId];

// A signed-in applicant's email fills the mapped email question when empty.
if ($accountEmail !== '' && !$errors) {
    foreach ($questions as $q) {
        if (($q['maps_to'] ?? '') === 'email' && trim((string)($posted[$q['id']] ?? '')) === '') {
            $posted[$q['id']] = $accountEmail;
            break;
        }
    }
}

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
    global $postedOther, $draftFiles;

    $id = $q['id'];
    $ph = ' placeholder="' . af_e(apf_placeholder($q)) . '"';
    $name = 'f[' . $id . ']';
    $req = !empty($q['required']) ? ' required' : '';
    $val = af_value($id);
    $scalar = is_array($val) ? '' : (string)$val;
    $describedBy = ($q['help'] ?? '') !== '' ? ' aria-describedby="h_' . $id . '"' : '';
    $otherVal = af_e($postedOther[$id] ?? '');

    switch ($q['type']) {
        case 'short_text':
            if (apf_is_nin($q)) {
                return '<input type="text" class="af-input af-input--short af-input--nin" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '"'
                    . $ph . ' maxlength="14" autocapitalize="characters" autocomplete="off" spellcheck="false" data-check="nin"' . $req . $describedBy . '>';
            }
            $max = !empty($q['max_length']) ? ' maxlength="' . (int)$q['max_length'] . '"' : '';
            $words = !empty($q['max_words']) ? ' data-max-words="' . (int)$q['max_words'] . '"' : '';
            return '<input type="text" class="af-input" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '"' . $ph . $req . $max . $words . $describedBy . '>'
                . (!empty($q['max_words']) ? '<div class="af-words" data-for="i_' . $id . '"></div>' : '');

        case 'paragraph':
            $words = !empty($q['max_words']) ? ' data-max-words="' . (int)$q['max_words'] . '"' : '';
            return '<textarea class="af-input" rows="4" id="i_' . $id . '" name="' . $name . '"' . $ph . $req . $words . $describedBy . '>' . af_e($scalar) . '</textarea>'
                . (!empty($q['max_words']) ? '<div class="af-words" data-for="i_' . $id . '"></div>' : '');

        case 'email':
            return '<input type="email" class="af-input" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '" autocomplete="email"' . $ph . $req . $describedBy . '>';

        case 'phone':
            return '<input type="tel" class="af-input" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '" autocomplete="tel" inputmode="tel" maxlength="20" data-check="phone"' . $ph . $req . $describedBy . '>';

        case 'number':
            if (apf_is_year($q)) {
                $h = '<select class="af-input af-input--short" id="i_' . $id . '" name="' . $name . '"' . $req . $describedBy . '><option value="">Select year</option>';
                for ($y = (int)date('Y'); $y >= apf_year_min(); $y--) {
                    $h .= '<option' . ($scalar === (string)$y ? ' selected' : '') . '>' . $y . '</option>';
                }
                return $h . '</select>';
            }
            return '<input type="text" inputmode="decimal" class="af-input af-input--short" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '" pattern="-?[0-9][0-9,]*(\.[0-9]+)?"' . $ph . $req . $describedBy . '>';

        case 'date':
            if (apf_is_dob($q)) {
                // Day / month / year dropdowns (posted as f_date[id][...]).
                [$y, $m, $d] = array_pad(explode('-', $scalar, 3), 3, '');
                $base = 'f_date[' . $id . ']';
                $h = '<div class="af-dob" role="group" aria-labelledby="l_' . $id . '">';
                $h .= '<select class="af-input" id="i_' . $id . '" name="' . $base . '[d]" aria-label="Day"' . $req . $describedBy . '><option value="">Day</option>';
                for ($i = 1; $i <= 31; $i++) {
                    $h .= '<option value="' . $i . '"' . ((int)$d === $i ? ' selected' : '') . '>' . $i . '</option>';
                }
                $h .= '</select><select class="af-input" name="' . $base . '[m]" aria-label="Month"' . $req . '><option value="">Month</option>';
                for ($i = 1; $i <= 12; $i++) {
                    $h .= '<option value="' . $i . '"' . ((int)$m === $i ? ' selected' : '') . '>' . date('F', mktime(0, 0, 0, $i, 1)) . '</option>';
                }
                $h .= '</select><select class="af-input" name="' . $base . '[y]" aria-label="Year"' . $req . '><option value="">Year</option>';
                $thisYear = (int)date('Y');
                for ($i = $thisYear; $i >= $thisYear - 100; $i--) {
                    $h .= '<option value="' . $i . '"' . ((int)$y === $i ? ' selected' : '') . '>' . $i . '</option>';
                }
                return $h . '</select></div>';
            }
            return '<input type="date" class="af-input af-input--short" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '"' . $req . $describedBy . '>';

        case 'dropdown':
            if (apf_is_region_district($q)) {
                return af_region_district($q, $scalar, $req, $describedBy, $otherVal);
            }
            $h = '<select class="af-input" id="i_' . $id . '" name="' . $name . '"' . $req . $describedBy . ' data-has-other="' . (!empty($q['other']) ? '1' : '0') . '"><option value="">' . af_e(apf_placeholder($q)) . '</option>';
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
                $h .= '<label class="af-group-row"><span>' . af_e($row) . '</span><input type="text" class="af-input" name="' . $name . '[' . $i . ']" value="' . af_e($rowVal) . '"' . $ph . $req . '></label>';
            }
            return $h . '</div>';

        case 'file':
            $kept = $draftFiles[$id] ?? null;
            $keptHtml = '';
            if (is_array($kept) && !empty($kept['path'])) {
                $keptHtml = '<div class="af-kept"><i class="fas fa-paperclip" aria-hidden="true"></i> Saved: <a href="' . af_e(ims_upload_url((string)$kept['path'])) . '" target="_blank" rel="noopener">'
                    . af_e((string)($kept['name'] ?? 'file')) . '</a> <span>(choose a new file to replace it)</span></div>';
                $req = ''; // already provided
            }
            return $keptHtml . '<input type="file" class="af-input" id="i_' . $id . '" name="file_' . $id . '"' . $req . $describedBy . '>'
                . '<div class="af-hint">Max ' . af_e(app_upload_format_bytes(app_upload_limit_bytes())) . '. If the page shows an error, attach the file again.</div>';

        case 'consent':
            return '<div class="af-consent">' . ($q['body'] ?? '') . '</div>'
                . '<label class="af-choice af-choice--consent"><input type="checkbox" name="' . $name . '" value="1"' . ($scalar !== '' ? ' checked' : '') . $req . '> <span>I agree</span></label>';
    }

    return '';
}

/*
 * District dropdown with a Region dropdown before it. The district list is
 * grouped by region; apply-form.js shows only the chosen region's districts
 * (without JavaScript the grouped list still works).
 */
function af_region_district(array $q, string $value, string $req, string $describedBy, string $otherVal): string
{
    $id = $q['id'];
    $groups = [];
    foreach ($q['options'] ?? [] as $opt) {
        $region = apf_district_region((string)$opt);
        $groups[$region !== '' ? $region : 'Other districts'][] = (string)$opt;
    }
    $ordered = [];
    foreach (array_merge(array_keys(apf_uganda_regions()), ['Other districts']) as $region) {
        if (!empty($groups[$region])) {
            $ordered[$region] = $groups[$region];
        }
    }
    $chosen = '';
    foreach ($ordered as $region => $list) {
        if (in_array($value, $list, true)) {
            $chosen = $region;
        }
    }

    $h = '<div class="af-region-district">';
    $h .= '<label class="af-sub"><span>Region</span><select class="af-input" name="f_region[' . $id . ']" data-region-for="i_' . $id . '"><option value="">Select region</option>';
    foreach (array_keys($ordered) as $region) {
        $h .= '<option value="' . af_e($region) . '"' . ($region === $chosen ? ' selected' : '') . '>' . af_e($region) . ($region === 'Other districts' ? '' : ' Region') . '</option>';
    }
    $h .= '</select></label>';
    $h .= '<label class="af-sub"><span>District</span><select class="af-input" id="i_' . $id . '" name="f[' . $id . ']" data-answer="1" data-region-select="1"'
        . $req . $describedBy . ' data-has-other="' . (!empty($q['other']) ? '1' : '0') . '"><option value="">' . af_e(apf_placeholder($q)) . '</option>';
    foreach ($ordered as $region => $list) {
        $h .= '<optgroup label="' . af_e($region) . '">';
        foreach ($list as $opt) {
            $h .= '<option' . ($value === $opt ? ' selected' : '') . '>' . af_e($opt) . '</option>';
        }
        $h .= '</optgroup>';
    }
    if (!empty($q['other'])) {
        $h .= '<option value="__other__"' . ($value === '__other__' ? ' selected' : '') . '>Other</option>';
    }
    $h .= '</select></label></div>';
    if (!empty($q['other'])) {
        $h .= '<input type="text" class="af-input af-other" name="f_other[' . $id . ']" value="' . $otherVal . '" placeholder="Please specify" aria-label="Other, please specify">';
    }

    return $h;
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

// Two per row: consecutive half-width questions are paired (a lone one stays
// full width). apply-form.js redoes this when conditions hide questions.
$halfIds = [];
$pairedIds = [];
foreach ($pages as $page) {
    $waiting = null;
    foreach ($page['items'] as $q) {
        if ($q['type'] !== 'info' && apf_is_half($q)) {
            $halfIds[$q['id']] = true;
            if ($waiting === null) {
                $waiting = $q['id'];
            } else {
                $pairedIds[$waiting] = $pairedIds[$q['id']] = true;
                $waiting = null;
            }
        } else {
            $waiting = null;
        }
    }
}

$hasFileQuestion = false;
foreach ($questions as $q) {
    if ($q['type'] === 'file') {
        $hasFileQuestion = true;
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
    <?php if (!$done && ($guideHtml = opp_guide_html($opportunity)) !== ''): ?>
        <details class="af-about" id="application-guide">
            <summary><?= af_e(opp_guide_heading($opportunity)) ?></summary>
            <div class="af-rich"><?= $guideHtml ?></div>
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
        <?php if (!empty($done['account_email'])): ?>
            <div class="af-account-note">
                <p><i class="fas fa-user-check" aria-hidden="true"></i> We created an applicant account for you so you can follow your application in My Applications<?= !empty($done['account_emailed']) ? ' and emailed your login details to <strong>' . af_e($done['account_email']) . '</strong>' : '' ?>.</p>
                <?php if (($done['temp_password'] ?? '') !== ''): ?>
                    <div class="af-cred">
                        <div><span>Email / Username</span><strong><?= af_e($done['account_email']) ?></strong></div>
                        <div><span>Temporary password</span><strong class="af-cred-pass"><?= af_e($done['temp_password']) ?></strong></div>
                    </div>
                    <p class="af-cred-note">Save this password now: it is shown only once. Change it after you <a href="/login">log in</a>.</p>
                    <?php unset($_SESSION['apf_done'][$opportunityId]['temp_password']); ?>
                <?php endif; ?>
            </div>
        <?php elseif (!empty($done['has_account'])): ?>
            <p><a class="af-btn af-btn--ghost" href="/my-applications"><i class="fas fa-folder-open" aria-hidden="true"></i> My Applications</a></p>
        <?php endif; ?>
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

    <?php if ($notice !== ''): ?>
        <div class="af-banner af-banner--ok" role="status"><i class="fas fa-circle-check" aria-hidden="true"></i> <span><?= af_e($notice) ?></span></div>
    <?php endif; ?>

    <?php if ($draft): ?>
        <div class="af-banner af-banner--draft"><i class="fas fa-file-pen" aria-hidden="true"></i>
            <span>You are continuing your saved draft<?= $draft['saved_at'] !== '' ? ' (last saved ' . af_e(date('d M Y, H:i', strtotime($draft['saved_at']))) . ')' : '' ?>. Save again any time, and submit when you are ready.</span>
        </div>
    <?php elseif ($isGuest && $canDraft): ?>
        <div class="af-banner af-banner--info"><i class="fas fa-circle-info" aria-hidden="true"></i>
            <span>Need more time? Use <strong>Save draft</strong>: we create an applicant account with your email so you can finish later. Already have an account? <a href="/login">Log in</a> and apply through your dashboard.</span>
        </div>
    <?php endif; ?>

    <?php if ($accountExists !== ''): ?>
        <div class="af-banner af-banner--account" role="alert">
            <i class="fas fa-user-lock" aria-hidden="true"></i>
            <div>
                <strong>You already have an applicant account</strong>
                <p>An account already exists for <strong><?= af_e($accountExists) ?></strong>. Please log in and apply through your dashboard: open <em>Available opportunities</em> and choose this opportunity. Any draft you saved is under <em>My Applications</em>.</p>
                <div class="af-banner-actions">
                    <a class="af-btn" href="/login"><i class="fas fa-right-to-bracket" aria-hidden="true"></i> Log in to my dashboard</a>
                    <a class="af-btn af-btn--ghost" href="/forgot-password"><i class="fas fa-key" aria-hidden="true"></i> Forgot password?</a>
                </div>
            </div>
        </div>
    <?php elseif ($errors): ?>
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

    <div class="af-autosave" id="afAutosave" role="status" aria-live="polite"><i class="fas fa-cloud-arrow-up" aria-hidden="true"></i> <span>Your answers are saved on this device as you type, so a refresh or an error will not lose them<?= $hasFileQuestion ? ' (attached files must be chosen again)' : '' ?>.</span></div>

    <form method="POST" action="/apply-form?opportunity_id=<?= $opportunityId ?><?= $preview ? '&amp;preview=1' : '' ?>" enctype="multipart/form-data" id="afForm" novalidate data-key="apf_<?= $opportunityId ?>" data-start-page="<?= $errorPage ?>" data-restore="<?= $errors ? '0' : '1' ?>" data-base="<?= $draft ? af_e('d' . (int)$draft['application_id'] . '@' . $draft['saved_at']) : '' ?>" data-url="/apply-form?opportunity_id=<?= $opportunityId ?><?= $draft ? '&amp;draft_id=' . (int)$draft['application_id'] : '' ?><?= $preview ? '&amp;preview=1' : '' ?>" data-guest="<?= $isGuest ? '1' : '0' ?>">
        <input type="hidden" name="csrf_token" value="<?= af_e(csrf_token()) ?>">
        <input type="hidden" name="apf_nonce" value="<?= af_e($nonce) ?>">
        <input type="hidden" name="opportunity_id" value="<?= $opportunityId ?>">
        <input type="hidden" name="form_action" value="submit" id="afAction">
        <?php if ($draft): ?><input type="hidden" name="draft_id" value="<?= (int)$draft['application_id'] ?>"><?php endif; ?>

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
                    <div class="af-card af-q<?= isset($errors[$qid]) ? ' has-error' : '' ?><?= isset($pairedIds[$qid]) ? ' is-half' : '' ?>"<?= isset($halfIds[$qid]) ? ' data-half="1"' : '' ?> data-qid="<?= af_e($qid) ?>" data-type="<?= af_e($q['type']) ?>" data-maps="<?= af_e($q['maps_to'] ?? '') ?>"<?= $condAttr ?>>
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
                <?php if ($canDraft): ?><button type="button" class="af-btn af-btn--ghost" data-nav="draft"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save draft</button><?php endif; ?>
                <span class="af-progress" aria-live="polite"></span>
                <button type="button" class="af-link" data-nav="clear">Clear form</button>
            </div>
        </div>
        <?php endforeach; ?>

        <?php if ($canDraft && $isGuest): ?>
        <div class="af-draft-box" id="afDraftBox" hidden>
            <div class="af-draft-box__inner" role="dialog" aria-modal="true" aria-labelledby="afDraftTitle">
                <h3 id="afDraftTitle"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save your draft</h3>
                <p>Enter your email address. We create your applicant account with it and show your login details on the next page, so you can come back and submit later.</p>
                <label class="af-label" for="afDraftEmail">Email address <span class="af-req">*</span></label>
                <input type="email" class="af-input" id="afDraftEmail" name="draft_email" placeholder="name@example.com" autocomplete="email" value="<?= af_e($_POST['draft_email'] ?? '') ?>">
                <div class="af-error" id="afDraftError" role="alert"></div>
                <div class="af-nav">
                    <button type="button" class="af-btn af-btn--ghost" data-nav="draft-cancel">Cancel</button>
                    <button type="button" class="af-btn" data-nav="draft-confirm"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save draft</button>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </form>
<?php endif; ?>

<p class="af-foot"><?= $canDraft ? 'Use Save draft to keep your answers in your applicant account.' : 'Your answers are kept on this device until you submit.' ?> &middot; <?= af_e($brandName) ?></p>
</main>

<script src="js/apply-form.js?v=<?= (int)(@filemtime(dirname(__DIR__) . '/public/js/apply-form.js') ?: 1) ?>"></script>
</body>
</html>
