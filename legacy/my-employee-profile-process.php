<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/employee-profile.php';

if (empty($_SESSION['user_id'])) {
    header("Location: login");
    exit();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header("Location: my-profile");
    exit();
}

$user_id = (int)$_SESSION['user_id'];

/* ---------------------------------------------------------------
   Only process if a form button was actually clicked
--------------------------------------------------------------- */
if (!isset($_POST['save_draft']) && !isset($_POST['submit_profile'])) {
    header("Location: my-profile");
    exit();
}

$is_submit = isset($_POST['submit_profile']);
employee_ensure_contract_types($conn);
// Supervisors are assigned by HR and Administrators only.
$is_hr_manager = ims_allowed('hr.manage', ['Administrator', 'HR'], 'Manage HR operations: employee directory, reminders, policies');

/* ---------------------------------------------------------------
   Fetch existing record (if any) � no edit restriction on status
--------------------------------------------------------------- */
$check  = $conn->query("SELECT * FROM employee_directory WHERE user_id = " . (int)$user_id);
$existing = $check ? $check->fetch_assoc() : null;

/* ---------------------------------------------------------------
   Sanitise all form inputs
--------------------------------------------------------------- */
$full_name               = sanitize_input($_POST['full_name']               ?? '');
$contract_type           = employee_contract_type($_POST['contract_type'] ?? '');
if ($contract_type === '' && !empty($existing['contract_type'])) {
    $contract_type = employee_contract_type($existing['contract_type']) ?: (string)$existing['contract_type'];
}
if ($is_hr_manager) {
    $supervisor_id       = !empty($_POST['supervisor_id'])  ? intval($_POST['supervisor_id'])  : null;
} else {
    // Staff cannot pick their supervisor: keep the one HR assigned.
    $supervisor_id       = !empty($existing['supervisor_id']) ? (int)$existing['supervisor_id'] : null;
}
$start_date              = !empty($_POST['start_date']) ? sanitize_input($_POST['start_date']) : null;
$contract_end_date       = !empty($_POST['contract_end_date'])   ? sanitize_input($_POST['contract_end_date'])   : null;
$job_title               = sanitize_input($_POST['job_title']               ?? '');
$gender                  = sanitize_input($_POST['gender']                  ?? '');
$department_id           = intval($_POST['department_id']                   ?? 0);
$dept_count              = (int)(($r = $conn->query('SELECT COUNT(*) AS n FROM departments')) ? ($r->fetch_assoc()['n'] ?? 0) : 0);
if ($department_id > 0) {
    $dq = $conn->prepare('SELECT department_id FROM departments WHERE department_id = ?');
    $dq->bind_param('i', $department_id);
    $dq->execute();
    $department_id = $dq->get_result()->fetch_assoc() ? $department_id : 0;
    $dq->close();
}
if ($department_id <= 0) {
    // Keep the department already on file (e.g. set by HR) rather than wiping it.
    $department_id = !empty($existing['department_id']) ? (int)$existing['department_id'] : null;
}
$date_of_birth           = !empty($_POST['date_of_birth'])       ? sanitize_input($_POST['date_of_birth'])       : null;
$nationality             = sanitize_input($_POST['nationality']             ?? '');

$personal_email          = sanitize_input($_POST['personal_email']          ?? '');
$company_email           = sanitize_input($_POST['company_email']           ?? '');
$phone                   = sanitize_input($_POST['phone']                   ?? '');
$location                = trim((string)($_POST['location'] ?? ''));
// District: one from the list, or the value already saved (older free-text locations).
if ($location !== '' && !in_array($location, employee_districts(), true) && $location !== trim((string)($existing['location'] ?? ''))) {
    $location = trim((string)($existing['location'] ?? ''));
}
$location                = sanitize_input($location);
$residence_address       = sanitize_input($_POST['residence_address']       ?? '');

$next_of_kin_name         = sanitize_input($_POST['next_of_kin_name']        ?? '');
$next_of_kin_relationship = sanitize_input($_POST['next_of_kin_relationship'] ?? '');
$has_dependants           = sanitize_input($_POST['has_dependants']          ?? 'No');
$number_of_dependants     = $has_dependants === 'Yes' ? intval($_POST['number_of_dependants'] ?? 0) : 0;

$ura_tin_number          = sanitize_input($_POST['ura_tin_number']          ?? '');
$nssf_number             = sanitize_input($_POST['nssf_number']             ?? '');
$bank_details            = sanitize_input($_POST['bank_details']            ?? '');
$nin                     = sanitize_input($_POST['nin']                     ?? '');
$form_completion_date    = !empty($_POST['form_completion_date']) ? sanitize_input($_POST['form_completion_date']) : date('Y-m-d');
// Empty dates go in as NULL: '' is rejected by a DATE column in strict SQL mode.
foreach (['start_date', 'contract_end_date', 'date_of_birth', 'form_completion_date'] as $date_field) {
    if ($$date_field !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$$date_field)) {
        $$date_field = null;
    }
}
$form_completion_date = $form_completion_date ?? date('Y-m-d');
if ($contract_end_date !== null && $start_date !== null && $contract_end_date < $start_date) {
    send_notification($user_id, 'The contract end date was before your start date, so it was not saved. Check both dates.', 'warning');
    $contract_end_date = $existing['contract_end_date'] ?? null;
}

/* ---------------------------------------------------------------
   Validate supervisor: never yourself, and must be an existing active user
   (the supervisor approves this employee's appraisals).
--------------------------------------------------------------- */
if ($is_hr_manager && $supervisor_id !== null) {
    $supOk = false;
    $supStmt = $conn->prepare("SELECT user_id FROM users WHERE user_id = ? AND is_active = 1 LIMIT 1");
    if ($supStmt) {
        $supStmt->bind_param('i', $supervisor_id);
        if ($supStmt->execute()) {
            $supRes = $supStmt->get_result();
            $supOk  = $supRes && $supRes->fetch_assoc() !== null;
        }
        $supStmt->close();
    }
    if ($supervisor_id <= 0 || $supervisor_id === $user_id || !$supOk) {
        send_notification($user_id, $supervisor_id === $user_id
            ? 'You cannot be your own supervisor. Please choose your supervisor again.'
            : 'The selected supervisor is no longer an active user. Please choose your supervisor again.', 'warning');
        $supervisor_id = !empty($existing['supervisor_id']) && (int)$existing['supervisor_id'] !== $user_id ? (int)$existing['supervisor_id'] : null;
    }
}

/* ---------------------------------------------------------------
   Prepare upload directory
--------------------------------------------------------------- */
$upload_dir = 'uploads/employees/' . $user_id . '/';
if (!is_dir($upload_dir)) {
    mkdir($upload_dir, 0755, true);
}

/* ---------------------------------------------------------------
   Handle file uploads
   � New file  ? validate, move, store new path
   � No upload ? preserve the previously stored path
--------------------------------------------------------------- */
$file_fields = [
    'academic_documents' => 'academic_documents_path',
    'national_id'        => 'national_id_path',
    'cv'                 => 'cv_path',
    'cover_letter'       => 'cover_letter_path',
    'good_conduct_cert'  => 'good_conduct_cert_path',
    'signed_policies'    => 'signed_policies_path',
    'residence_map'      => 'residence_map_path',
    'signed_contract'    => 'signed_contract_path',
];

$allowed_ext = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png'];
$max_size    = 10 * 1024 * 1024; // 10 MB

$uploaded_files  = [];
$upload_failures = [];

foreach ($file_fields as $field => $db_field) {
    if (isset($_FILES[$field]) && $_FILES[$field]['error'] === UPLOAD_ERR_OK) {
        $file     = $_FILES[$field];
        $check    = ims_validate_upload($file, $allowed_ext, $max_size);

        if (!$check['ok']) {
            send_notification($user_id, "\"$field\": " . $check['error'] . " Allowed: PDF, DOC, DOCX, JPG, PNG (max 10 MB).", 'danger');
            $upload_failures[] = $field;
            if ($existing && !empty($existing[$db_field])) {
                $uploaded_files[$db_field] = $existing[$db_field];
            }
            continue;
        }

        $new_filename = $field . '_' . $user_id . '_' . $check['safe_name'];
        $dest         = $upload_dir . $new_filename;

        if (move_uploaded_file($file['tmp_name'], $dest)) {
            /* Delete old file to avoid orphans */
            if ($existing && !empty($existing[$db_field]) && file_exists($existing[$db_field])) {
                @unlink($existing[$db_field]);
            }
            $uploaded_files[$db_field] = $dest;
        } else {
            send_notification($user_id, "Failed to save file for \"$field\".", 'danger');
        }

    } elseif (isset($_FILES[$field]) && $_FILES[$field]['error'] !== UPLOAD_ERR_NO_FILE) {
        $upload_failures[] = $field;
        $why = in_array($_FILES[$field]['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'is larger than the server accepts (' . ini_get('upload_max_filesize') . ')'
            : 'could not be uploaded (error ' . (int)$_FILES[$field]['error'] . ')';
        send_notification($user_id, "\"$field\" $why. Your other changes were kept.", 'danger');
        if ($existing && !empty($existing[$db_field])) {
            $uploaded_files[$db_field] = $existing[$db_field];
        }
    } elseif ($existing && !empty($existing[$db_field])) {
        /* Keep the existing path */
        $uploaded_files[$db_field] = $existing[$db_field];
    }
}

/* ---------------------------------------------------------------
   Handle signature: an uploaded image (PNG/JPG), else the
   base-64 PNG drawn on the canvas, else the saved one.
--------------------------------------------------------------- */
$sig_upload = $_FILES['signature_upload'] ?? null;
$sig_upload_error = is_array($sig_upload) ? (int)($sig_upload['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
if ($sig_upload_error === UPLOAD_ERR_OK) {
    $sig_check = ims_validate_upload($sig_upload, ['png', 'jpg', 'jpeg'], 2 * 1024 * 1024);
    $sig_info  = $sig_check['ok'] ? @getimagesize($sig_upload['tmp_name']) : false;
    if ($sig_check['ok'] && $sig_info !== false && in_array($sig_info[2] ?? 0, [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
        $sig_file = $upload_dir . 'signature_' . $user_id . '_' . time() . ($sig_info[2] === IMAGETYPE_PNG ? '.png' : '.jpg');
        if (move_uploaded_file($sig_upload['tmp_name'], $sig_file)) {
            if ($existing && !empty($existing['signature_path']) && file_exists($existing['signature_path'])) {
                @unlink($existing['signature_path']);
            }
            $uploaded_files['signature_path'] = $sig_file;
        } else {
            send_notification($user_id, 'Your signature image could not be saved. Please try again.', 'danger');
            $upload_failures[] = 'signature image';
        }
    } else {
        send_notification($user_id, 'The signature image was not accepted: ' . ($sig_check['ok'] ? 'it is not a valid PNG or JPG image.' : $sig_check['error']) . ' Use a PNG or JPG of at most 2 MB.', 'danger');
        $upload_failures[] = 'signature image';
    }
    if (empty($uploaded_files['signature_path']) && $existing && !empty($existing['signature_path'])) {
        $uploaded_files['signature_path'] = $existing['signature_path'];
    }
} elseif ($sig_upload_error !== UPLOAD_ERR_NO_FILE) {
    send_notification($user_id, 'Your signature image could not be uploaded' . (in_array($sig_upload_error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? ' (it is too large)' : '') . '. Use a PNG or JPG of at most 2 MB.', 'danger');
    $upload_failures[] = 'signature image';
    if ($existing && !empty($existing['signature_path'])) {
        $uploaded_files['signature_path'] = $existing['signature_path'];
    }
} elseif (!empty($_POST['signature_data'])) {
    $raw      = str_replace(['data:image/png;base64,', ' '], ['', '+'], (string)$_POST['signature_data']);
    $decoded  = base64_decode($raw, true);

    // Only accept a real PNG image of reasonable size (no arbitrary file write).
    if (
        $decoded !== false
        && strlen($decoded) <= 2 * 1024 * 1024
        && substr($decoded, 0, 8) === "\x89PNG\r\n\x1a\n"
        && @getimagesizefromstring($decoded) !== false
    ) {
        /* Remove old signature file */
        if ($existing && !empty($existing['signature_path']) && file_exists($existing['signature_path'])) {
            @unlink($existing['signature_path']);
        }
        $sig_file = $upload_dir . 'signature_' . $user_id . '_' . time() . '.png';
        file_put_contents($sig_file, $decoded);
        $uploaded_files['signature_path'] = $sig_file;
    }
} elseif ($existing && !empty($existing['signature_path'])) {
    $uploaded_files['signature_path'] = $existing['signature_path'];
}

/* ---------------------------------------------------------------
   Validate required fields when submitting.
   An incomplete submit is still saved, as a draft, so nothing the
   person typed or uploaded is lost; the message lists what is missing.
--------------------------------------------------------------- */
$submit_errors = [];
if ($is_submit) {
    if (empty($full_name))     $submit_errors[] = 'full name';
    if (empty($contract_type)) $submit_errors[] = 'contract type';
    // Staff cannot set a supervisor (HR assigns it), so only HR's own profile requires one.
    if (empty($supervisor_id) && $is_hr_manager) $submit_errors[] = 'supervisor';
    if (empty($start_date))    $submit_errors[] = 'start date';
    if (empty($job_title))     $submit_errors[] = 'job title';
    if (empty($gender))        $submit_errors[] = 'gender';
    if (empty($department_id) && $dept_count > 0) $submit_errors[] = 'department';
    if (empty($company_email)) $submit_errors[] = 'company email';
    if (empty($phone))         $submit_errors[] = 'phone';
    if (empty($uploaded_files['signature_path'])) $submit_errors[] = 'signature';
    foreach ($upload_failures as $label) {
        $submit_errors[] = $label . ' (upload failed)';
    }
    if ($submit_errors) {
        $is_submit = false;
    }
}

/* ---------------------------------------------------------------
   Determine new status
   � Approved profiles that are re-submitted go back to Submitted
   � Save Draft always forces Draft
--------------------------------------------------------------- */
if ($is_submit) {
    $status = 'Submitted';
} else {
    /* Keep current status for drafts that were previously approved,
       so a plain "Save Draft" on an approved profile doesn't
       accidentally reset it � use 'Draft' only when it was already
       Draft / Rejected / new. */
    $prev_status = $existing['status'] ?? '';
    $status = in_array($prev_status, ['Approved', 'Submitted']) ? $prev_status : 'Draft';
}

/* ---------------------------------------------------------------
   Re-approval of changed Approved profiles (business rule)
   � Any change to an Approved profile - "Submit" or "Save Draft" -
     sends it back to HR: status becomes Submitted, which is the
     status the HR approve/reject actions in employees-list.php act on.
   � Saves with no field differences keep the profile Approved.
   � Each changed field is recorded in employee_directory_history.
--------------------------------------------------------------- */
$profile_changes = [];

if ($existing) {
    $new_values = [
        'full_name' => $full_name, 'contract_type' => $contract_type, 'supervisor_id' => $supervisor_id,
        'start_date' => $start_date, 'contract_end_date' => $contract_end_date, 'job_title' => $job_title,
        'gender' => $gender, 'department_id' => $department_id, 'date_of_birth' => $date_of_birth,
        'nationality' => $nationality, 'personal_email' => $personal_email, 'company_email' => $company_email,
        'phone' => $phone, 'location' => $location, 'residence_address' => $residence_address,
        'next_of_kin_name' => $next_of_kin_name, 'next_of_kin_relationship' => $next_of_kin_relationship,
        'has_dependants' => $has_dependants, 'number_of_dependants' => $number_of_dependants,
        'ura_tin_number' => $ura_tin_number, 'nssf_number' => $nssf_number, 'bank_details' => $bank_details,
        'nin' => $nin, 'form_completion_date' => $form_completion_date,
    ] + $uploaded_files;

    $normalise = static function (mixed $value): string {
        $value = trim((string)($value ?? ''));
        // Treat empty ids / zero ids and empty dates as "no value".
        return in_array($value, ['0', '0000-00-00'], true) ? '' : $value;
    };

    foreach ($new_values as $column => $new_value) {
        if (!array_key_exists($column, $existing)) {
            continue;
        }

        $old_value = $existing[$column];

        // form_completion_date defaults to "today" on every save; not a profile change by itself.
        if ($column === 'form_completion_date') {
            continue;
        }

        if ($normalise($old_value) !== $normalise($new_value)) {
            $profile_changes[$column] = [$old_value, $new_value];
        }
    }
}

$prev_status       = (string)($existing['status'] ?? '');
$needs_reapproval  = false;

if ($prev_status === 'Approved') {
    if ($profile_changes) {
        $status = 'Submitted';
        $needs_reapproval = true;
    } else {
        $status = 'Approved'; // unchanged save: nothing for HR to review
    }
}

$mark_submitted = $status === 'Submitted' && ($is_submit || $needs_reapproval);

/* ---------------------------------------------------------------
   Build and execute SQL
--------------------------------------------------------------- */
try {
if ($existing) {

    /* -- UPDATE ----------------------------------------------- */
    $stmt = $conn->prepare("
        UPDATE employee_directory SET
            full_name               = ?,
            contract_type           = ?,
            supervisor_id           = ?,
            start_date              = ?,
            contract_end_date       = ?,
            job_title               = ?,
            gender                  = ?,
            department_id           = ?,
            date_of_birth           = ?,
            nationality             = ?,
            personal_email          = ?,
            company_email           = ?,
            phone                   = ?,
            location                = ?,
            residence_address       = ?,
            next_of_kin_name        = ?,
            next_of_kin_relationship= ?,
            has_dependants          = ?,
            number_of_dependants    = ?,
            ura_tin_number          = ?,
            nssf_number             = ?,
            bank_details            = ?,
            nin                     = ?,
            form_completion_date    = ?,
            status                  = ?,
            submitted_at            = IF(? = 1, NOW(), submitted_at),
            updated_at              = NOW()
        WHERE employee_id = ?
    ");

    $submit_flag = $mark_submitted ? 1 : 0;
    $stmt->bind_param(
        "ssissssissssssssssissssssii",
        $full_name, $contract_type, $supervisor_id, $start_date,
        $contract_end_date, $job_title, $gender, $department_id,
        $date_of_birth, $nationality, $personal_email, $company_email,
        $phone, $location, $residence_address,
        $next_of_kin_name, $next_of_kin_relationship,
        $has_dependants, $number_of_dependants,
        $ura_tin_number, $nssf_number, $bank_details, $nin,
        $form_completion_date, $status,
        $submit_flag,
        $existing['employee_id']
    );
    $stmt->execute();
    $stmt->close();

    /* Update file paths separately (variable number of fields) */
    if (!empty($uploaded_files)) {
        $set_parts = [];
        $params    = [];
        $types     = '';
        foreach ($uploaded_files as $col => $path) {
            $set_parts[] = "$col = ?";
            $params[]    = $path;
            $types      .= 's';
        }
        $params[] = $existing['employee_id'];
        $types   .= 'i';
        $upd = $conn->prepare("UPDATE employee_directory SET " . implode(', ', $set_parts) . " WHERE employee_id = ?");
        $upd->bind_param($types, ...$params);
        $upd->execute();
        $upd->close();
    }

    $record_id = $existing['employee_id'];

} else {

    /* -- INSERT ----------------------------------------------- */
    $file_cols = array_keys($uploaded_files);
    $file_vals = array_values($uploaded_files);

    $base_cols = [
        'user_id','full_name','contract_type','supervisor_id',
        'start_date','contract_end_date','job_title','gender','department_id',
        'date_of_birth','nationality','personal_email','company_email',
        'phone','location','residence_address','next_of_kin_name',
        'next_of_kin_relationship','has_dependants','number_of_dependants',
        'ura_tin_number','nssf_number','bank_details','nin',
        'form_completion_date','status',
    ];
    if ($is_submit) $base_cols[] = 'submitted_at';

    $all_cols   = array_merge($base_cols, $file_cols);
    $placeholders = implode(',', array_fill(0, count($all_cols), '?'));

    $base_vals = [
        $user_id, $full_name, $contract_type, $supervisor_id,
        $start_date, $contract_end_date, $job_title, $gender, $department_id,
        $date_of_birth, $nationality, $personal_email, $company_email,
        $phone, $location, $residence_address, $next_of_kin_name,
        $next_of_kin_relationship, $has_dependants, $number_of_dependants,
        $ura_tin_number, $nssf_number, $bank_details, $nin,
        $form_completion_date, $status,
    ];
    if ($is_submit) $base_vals[] = date('Y-m-d H:i:s'); // submitted_at (was missing: first submit crashed)

    /* Build type string dynamically */
    $type_map = [
        'user_id'              => 'i', 'supervisor_id'       => 'i',
        'department_id'        => 'i', 'number_of_dependants'=> 'i',
    ];
    $types = '';
    foreach ($base_cols as $c) $types .= ($type_map[$c] ?? 's');
    foreach ($file_cols  as $c) $types .= 's';

    $all_vals = array_merge($base_vals, $file_vals);

    $ins = $conn->prepare(
        "INSERT INTO employee_directory (" . implode(',', $all_cols) . ")
         VALUES ($placeholders)"
    );
    $ins->bind_param($types, ...$all_vals);
    $ins->execute();
    $record_id = $conn->insert_id;
    $ins->close();
}
} catch (Throwable $exception) {
    error_log('Employee profile save failed for user ' . $user_id . ': ' . $exception->getMessage());
    // Keep what they typed: my-profile shows it again instead of the stored profile.
    $_SESSION['profile_form_old'] = array_intersect_key($_POST, array_flip(['full_name', 'contract_type', 'supervisor_id', 'start_date', 'contract_end_date', 'job_title', 'gender', 'department_id', 'date_of_birth', 'nationality', 'personal_email', 'company_email', 'phone', 'location', 'residence_address', 'next_of_kin_name', 'next_of_kin_relationship', 'has_dependants', 'number_of_dependants', 'ura_tin_number', 'nssf_number', 'bank_details', 'nin']));
    send_notification($user_id, 'Your profile could not be saved because of a system error. What you typed is still in the form (attach any files again), so try saving once more. Contact HR or IT if it keeps happening.', 'danger');
    header("Location: my-profile");
    exit();
}

/* ---------------------------------------------------------------
   Log action & notify
--------------------------------------------------------------- */
/* Field-level change history for an approved profile going back to HR */
if ($needs_reapproval && $existing) {
    try {
        $hist = $conn->prepare(
            "INSERT INTO employee_directory_history (employee_id, field_name, old_value, new_value, changed_by)
             VALUES (?, ?, ?, ?, ?)"
        );

        if ($hist) {
            $history_rows = $profile_changes + ['status' => ['Approved', 'Submitted']];

            foreach ($history_rows as $column => [$old_value, $new_value]) {
                $field_name = (string)$column;
                $old_text   = $old_value === null ? null : (string)$old_value;
                $new_text   = $new_value === null ? null : (string)$new_value;
                $employee_pk = (int)$existing['employee_id'];
                $hist->bind_param('isssi', $employee_pk, $field_name, $old_text, $new_text, $user_id);
                $hist->execute();
            }

            $hist->close();
        }
    } catch (Throwable $exception) {
        error_log('employee_directory_history insert failed: ' . $exception->getMessage());
    }
}

if ($needs_reapproval) {
    $action_label = 'Employee Profile Changed (Re-approval Required)';
    $status_msg   = 'updated and sent back to HR for approval';
} elseif ($is_submit && $status === 'Approved') {
    $action_label = 'Submit Employee Profile';
    $status_msg   = 'saved (no changes - it remains approved)';
} else {
    $action_label = $is_submit ? 'Submit Employee Profile' : 'Save Employee Profile Draft';
    $status_msg   = $is_submit ? 'submitted for approval' : 'saved as draft';
}

log_action(
    $user_id,
    $action_label,
    'employee_directory',
    $record_id,
    "Employee profile $status_msg"
);

/* Notify HR when a profile is (re-)submitted */
if ($mark_submitted) {
    $hr_title = $needs_reapproval ? 'Approved employee profile changed' : 'Employee profile submitted';
    $hr_text  = $needs_reapproval
        ? "The approved employee profile of " . ($_SESSION['full_name'] ?? "User #$user_id") . " was changed ("
            . implode(', ', array_keys($profile_changes)) . ") and needs re-approval."
        : "Employee profile " . ($_SESSION['full_name'] ?? "User #$user_id") . " has been submitted for approval.";

    $hr_result = $conn->query("SELECT user_id FROM users WHERE role IN ('Administrator','HR') LIMIT 10");
    while ($hr_result && ($hr = $hr_result->fetch_assoc())) {
        if ((int)$hr['user_id'] === $user_id) {
            continue;
        }

        notify_user(
            (int)$hr['user_id'],
            $hr_title,
            $hr_text,
            $needs_reapproval ? 'warning' : 'info',
            (int)$record_id,
            'employee_directory'
        );
    }
}

$_SESSION['profile_saved_at'] = time(); // lets the form drop its browser backup
if ($submit_errors) {
    send_notification($user_id, 'Your changes were saved as a draft but NOT submitted yet. Still needed: ' . implode(', ', $submit_errors) . '. Complete these and click Submit for Approval again.', 'warning');
} else {
    send_notification($user_id, "Profile $status_msg successfully.", 'success');
}
header("Location: my-profile");
exit();