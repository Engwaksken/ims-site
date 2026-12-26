<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/roles.php';
require_once __DIR__ . '/mail-function.php';

check_role(['Administrator']);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    $_SESSION['error'] = 'Database connection not available.';
    header('Location: ../users');
    exit();
}

$conn->set_charset('utf8mb4');

function redirect_users(string $message, string $type = 'success', string $location = '../users'): never
{
    if (function_exists('send_notification') && !empty($_SESSION['user_id'])) {
        send_notification((int)$_SESSION['user_id'], $message, $type);
    } else {
        if ($type === 'success') {
            $_SESSION['success'] = $message;
        } else {
            $_SESSION['error'] = $message;
        }
    }

    header('Location: ' . $location);
    exit();
}

function clean_input(?string $value): string
{
    $value = (string)$value;
    if (function_exists('sanitize_input')) {
        return trim((string)sanitize_input($value));
    }
    return trim($value);
}

function valid_email(string $email): bool
{
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

function app_login_url(): string
{
    if (function_exists('get_setting')) {
        $baseUrl = rtrim((string)get_setting('site_url', ''), '/');
        if ($baseUrl !== '') {
            return $baseUrl . '/login';
        }
    }

    if (!empty($_SERVER['HTTP_HOST'])) {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        return $scheme . '://' . $_SERVER['HTTP_HOST'] . '/login';
    }

    return email_app_url() . 'login';
}

function send_new_user_credentials_email(
    string $email,
    string $fullName,
    string $username,
    string $plainPassword,
    string $role
): string|bool {
    $loginUrl = app_login_url();
    $safeName = htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8');
    $safeUsername = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
    $safePassword = htmlspecialchars($plainPassword, ENT_QUOTES, 'UTF-8');
    $safeRole = htmlspecialchars($role, ENT_QUOTES, 'UTF-8');
    $safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');

    $orgName = email_brand()['name'];
    $safeOrg = email_h($orgName);

    $subject = 'Your ' . $orgName . ' Account Has Been Created';

    $content = "
        <h3>Welcome to {$safeOrg}</h3>
        <p>Hi {$safeName},</p>
        <p>An account has been created for you on the {$safeOrg} system.</p>

        <div class='info-box'>
            <div><strong>Full Name:</strong> {$safeName}</div>
            <div><strong>Email:</strong> {$safeEmail}</div>
            <div><strong>Username:</strong> {$safeUsername}</div>
            <div><strong>Role:</strong> {$safeRole}</div>
            <div><strong>Created:</strong> " . date('d M Y, h:i A') . "</div>
        </div>

        <div class='cred-box'>
            <h4>Your Login Credentials</h4>
            <p style='margin:0 0 8px;font-size:14px;'>
                <strong>Username:</strong><br>{$safeUsername}
            </p>
            <p style='margin:0 0 8px;font-size:14px;'>
                <strong>Email:</strong><br>{$safeEmail}
            </p>
            <p style='margin:8px 0 4px;font-size:14px;'><strong>Temporary Password:</strong></p>
            <div class='password'>{$safePassword}</div>
            <div class='warning'>
                <strong>Important:</strong> Please save this password and change it after your first login.
            </div>
        </div>

        <a href='{$loginUrl}' class='btn'>Log In Now</a>

        <p>If the button above does not work, use this link:</p>
        <p><a href='{$loginUrl}'>{$loginUrl}</a></p>

        " . email_signoff() . "
    ";

    $altBody = "Welcome to {$orgName}\n"
        . "Your account has been created.\n\n"
        . "Full Name: {$fullName}\n"
        . "Email: {$email}\n"
        . "Username: {$username}\n"
        . "Role: {$role}\n"
        . "Temporary Password: {$plainPassword}\n\n"
        . "Login here: {$loginUrl}\n"
        . "Please change your password after logging in.";

    return sendEmail($email, $subject, email_wrapper($content), $altBody);
}

/* ============================================================
   HANDLE ADD USER
============================================================ */
if (isset($_POST['add_user'])) {
    $username  = clean_input($_POST['username'] ?? '');
    $full_name = clean_input($_POST['full_name'] ?? '');
    $email     = clean_input($_POST['email'] ?? '');
    $role      = clean_input($_POST['role'] ?? '');
    $phone     = clean_input($_POST['phone'] ?? '');
    $password  = (string)($_POST['password'] ?? '');
    $is_active = isset($_POST['is_active']) ? 1 : 0;

    if ($username === '' || $full_name === '' || $email === '' || $role === '' || $password === '') {
        redirect_users('All required fields must be filled.', 'danger');
    }

    if (!valid_email($email)) {
        redirect_users('Please enter a valid email address.', 'danger');
    }

    if (!in_array($role, ims_all_roles($conn), true)) {
        redirect_users('Please select a valid role.', 'danger');
    }

    if (strlen($password) < 8) {
        redirect_users('Password must be at least 8 characters.', 'danger');
    }

    $checkUsername = $conn->prepare("SELECT user_id FROM users WHERE username = ? LIMIT 1");
    if (!$checkUsername) {
        redirect_users('Error preparing username check: ' . ims_db_error($conn->error), 'danger');
    }
    $checkUsername->bind_param('s', $username);
    $checkUsername->execute();
    $usernameResult = $checkUsername->get_result();
    if ($usernameResult && $usernameResult->num_rows > 0) {
        $checkUsername->close();
        redirect_users('Username already exists. Please choose a different username.', 'danger');
    }
    $checkUsername->close();

    $checkEmail = $conn->prepare("SELECT user_id FROM users WHERE email = ? LIMIT 1");
    if (!$checkEmail) {
        redirect_users('Error preparing email check: ' . ims_db_error($conn->error), 'danger');
    }
    $checkEmail->bind_param('s', $email);
    $checkEmail->execute();
    $emailResult = $checkEmail->get_result();
    if ($emailResult && $emailResult->num_rows > 0) {
        $checkEmail->close();
        redirect_users('Email already exists. Please use a different email.', 'danger');
    }
    $checkEmail->close();

    $hashed_password = password_hash($password, PASSWORD_DEFAULT);

    $stmt = $conn->prepare("
        INSERT INTO users (
            username,
            full_name,
            email,
            role,
            phone,
            password_hash,
            is_active
        ) VALUES (?, ?, ?, ?, ?, ?, ?)
    ");

    if (!$stmt) {
        redirect_users('Error preparing user insert: ' . ims_db_error($conn->error), 'danger');
    }

    $stmt->bind_param(
        'ssssssi',
        $username,
        $full_name,
        $email,
        $role,
        $phone,
        $hashed_password,
        $is_active
    );

    if (!$stmt->execute()) {
        $error = ims_db_error($stmt->error ?: $conn->error);
        $stmt->close();
        redirect_users('Error adding user: ' . $error, 'danger');
    }

    $new_user_id = (int)$stmt->insert_id;
    $stmt->close();
    ims_save_user_gender($conn, $new_user_id, (string)($_POST['gender'] ?? ''));

    // Department chosen on the form (staff roles only; saved on the employee profile).
    $department_note = '';
    $department_id = (int)($_POST['department_id'] ?? 0);
    if ($department_id > 0) {
        require_once __DIR__ . '/departments.php';
        if (in_array($role, hr_staff_roles($conn), true)) {
            $problem = dept_set_user($conn, $new_user_id, $full_name, $department_id, (int)($_SESSION['user_id'] ?? 0));
            $department_note = $problem === '' ? '' : ' Department not set: ' . $problem;
        }
    }

    // Supervisor chosen on the form (staff roles only; saved on the employee profile).
    $supervisor_note = '';
    $supervisor_id = (int)($_POST['supervisor_id'] ?? 0);
    if ($supervisor_id > 0) {
        require_once __DIR__ . '/monthly-reports.php';
        if (in_array($role, hr_staff_roles($conn), true)) {
            $supervisor_result = mr_assign_supervisor($conn, [$new_user_id], $supervisor_id, (int)($_SESSION['user_id'] ?? 0));
            $supervisor_note = $supervisor_result['ok'] ? '' : ' Supervisor not set: ' . $supervisor_result['message'];
        }
    }

    $profile_note = $department_note . $supervisor_note;

    if (function_exists('log_action') && !empty($_SESSION['user_id'])) {
        log_action(
            (int)$_SESSION['user_id'],
            'Add User',
            'users',
            $new_user_id,
            "Added user: {$username}"
        );
    }

    $emailResult = send_new_user_credentials_email(
        $email,
        $full_name,
        $username,
        $password,
        $role
    );

    if ($emailResult === true) {
        redirect_users('User added successfully and credentials email sent.' . $profile_note, $profile_note === '' ? 'success' : 'warning');
    }

    $mailError = is_string($emailResult) ? $emailResult : 'Unknown mail error';
    redirect_users('User added successfully, but email could not be sent: ' . $mailError . $profile_note, 'danger');
}

/* ============================================================
   HANDLE EDIT USER
============================================================ */
if (isset($_POST['edit_user'])) {
    $user_id    = (int)($_POST['user_id'] ?? 0);
    $username   = clean_input($_POST['username'] ?? '');
    $full_name  = clean_input($_POST['full_name'] ?? '');
    $email      = clean_input($_POST['email'] ?? '');
    $role       = clean_input($_POST['role'] ?? '');
    $phone      = clean_input($_POST['phone'] ?? '');
    $password   = (string)($_POST['password'] ?? '');
    $is_active  = isset($_POST['is_active']) ? 1 : 0;

    if ($user_id <= 0) {
        redirect_users('Invalid user selected.', 'danger');
    }

    if ($username === '' || $full_name === '' || $email === '' || $role === '') {
        redirect_users('All required fields must be filled.', 'danger', "../users?edit={$user_id}");
    }

    if (!valid_email($email)) {
        redirect_users('Please enter a valid email address.', 'danger', "../users?edit={$user_id}");
    }

    if (!in_array($role, ims_all_roles($conn), true)) {
        redirect_users('Please select a valid role.', 'danger', "../users?edit={$user_id}");
    }

    if ($user_id === (int)($_SESSION['user_id'] ?? 0) && ($is_active === 0 || $role !== 'Administrator')) {
        redirect_users('You cannot deactivate or demote your own account.', 'danger', "../users?edit={$user_id}");
    }

    $checkUsername = $conn->prepare("SELECT user_id FROM users WHERE username = ? AND user_id != ? LIMIT 1");
    if (!$checkUsername) {
        redirect_users('Error preparing username check: ' . ims_db_error($conn->error), 'danger', "../users?edit={$user_id}");
    }
    $checkUsername->bind_param('si', $username, $user_id);
    $checkUsername->execute();
    $usernameResult = $checkUsername->get_result();
    if ($usernameResult && $usernameResult->num_rows > 0) {
        $checkUsername->close();
        redirect_users('Username already exists. Please choose a different username.', 'danger', "../users?edit={$user_id}");
    }
    $checkUsername->close();

    $checkEmail = $conn->prepare("SELECT user_id FROM users WHERE email = ? AND user_id != ? LIMIT 1");
    if (!$checkEmail) {
        redirect_users('Error preparing email check: ' . ims_db_error($conn->error), 'danger', "../users?edit={$user_id}");
    }
    $checkEmail->bind_param('si', $email, $user_id);
    $checkEmail->execute();
    $emailResult = $checkEmail->get_result();
    if ($emailResult && $emailResult->num_rows > 0) {
        $checkEmail->close();
        redirect_users('Email already exists. Please use a different email.', 'danger', "../users?edit={$user_id}");
    }
    $checkEmail->close();

    require_once __DIR__ . '/event-people-sync.php';
    $previous_email = ev_people_current_email($conn, 'users', 'user_id', $user_id);

    if ($password !== '') {
        if (strlen($password) < 8) {
            redirect_users('Password must be at least 8 characters.', 'danger', "../users?edit={$user_id}");
        }

        $hashed_password = password_hash($password, PASSWORD_DEFAULT);

        $stmt = $conn->prepare("
            UPDATE users
            SET username = ?, full_name = ?, email = ?, role = ?, phone = ?, password_hash = ?, is_active = ?
            WHERE user_id = ?
        ");

        if (!$stmt) {
            redirect_users('Error preparing user update: ' . ims_db_error($conn->error), 'danger', "../users?edit={$user_id}");
        }

        $stmt->bind_param(
            'ssssssii',
            $username,
            $full_name,
            $email,
            $role,
            $phone,
            $hashed_password,
            $is_active,
            $user_id
        );
    } else {
        $stmt = $conn->prepare("
            UPDATE users
            SET username = ?, full_name = ?, email = ?, role = ?, phone = ?, is_active = ?
            WHERE user_id = ?
        ");

        if (!$stmt) {
            redirect_users('Error preparing user update: ' . ims_db_error($conn->error), 'danger', "../users?edit={$user_id}");
        }

        $stmt->bind_param(
            'sssssii',
            $username,
            $full_name,
            $email,
            $role,
            $phone,
            $is_active,
            $user_id
        );
    }

    if (!$stmt->execute()) {
        $error = ims_db_error($stmt->error ?: $conn->error);
        $stmt->close();
        redirect_users('Error updating user: ' . $error, 'danger', "../users?edit={$user_id}");
    }
    ims_save_user_gender($conn, $user_id, (string)($_POST['gender'] ?? ''));

    $stmt->close();

    // Event attendance sheets show the corrected name / email too.
    ev_sync_user_registrations($conn, $user_id, $previous_email);

    // Department (only sent for staff roles; saved on the employee profile).
    $department_note = '';
    if (isset($_POST['department_id'])) {
        require_once __DIR__ . '/departments.php';
        if (in_array($role, hr_staff_roles($conn), true)) {
            $problem = dept_set_user($conn, $user_id, $full_name, (int)$_POST['department_id'], (int)($_SESSION['user_id'] ?? 0));
            $department_note = $problem === '' ? '' : ' Department not changed: ' . $problem;
        }
    }

    // Supervisor (only sent for staff roles; saved on the employee profile).
    $supervisor_note = '';
    if (isset($_POST['supervisor_id'])) {
        require_once __DIR__ . '/monthly-reports.php';
        $supervisor_id = (int)$_POST['supervisor_id'];
        if (in_array($role, hr_staff_roles($conn), true) && $supervisor_id !== mr_supervisor_id($conn, $user_id)) {
            $supervisor_result = mr_assign_supervisor($conn, [$user_id], $supervisor_id, (int)($_SESSION['user_id'] ?? 0));
            $supervisor_note = $supervisor_result['ok'] ? '' : ' Supervisor not changed: ' . $supervisor_result['message'];
        }
    }

    $profile_note = $department_note . $supervisor_note;

    if (function_exists('log_action') && !empty($_SESSION['user_id'])) {
        log_action(
            (int)$_SESSION['user_id'],
            'Edit User',
            'users',
            $user_id,
            "Updated user: {$username}"
        );
    }

    redirect_users('User updated successfully.' . $profile_note, $profile_note === '' ? 'success' : 'warning');
}

/* ============================================================
   HANDLE DELETE USER
============================================================ */
if (isset($_POST['delete_user'])) {
    $user_id = (int)($_POST['user_id'] ?? 0);

    if ($user_id <= 0) {
        redirect_users('Invalid user selected.', 'danger');
    }

    if (!empty($_SESSION['user_id']) && $user_id === (int)$_SESSION['user_id']) {
        redirect_users('Cannot delete your own account.', 'danger');
    }

    $userStmt = $conn->prepare("SELECT username FROM users WHERE user_id = ? LIMIT 1");
    if (!$userStmt) {
        redirect_users('Error preparing user lookup: ' . ims_db_error($conn->error), 'danger');
    }
    $userStmt->bind_param('i', $user_id);
    $userStmt->execute();
    $userResult = $userStmt->get_result();
    $userData = $userResult ? $userResult->fetch_assoc() : null;
    $userStmt->close();

    $username = $userData['username'] ?? 'Unknown';

    $deleteStmt = $conn->prepare("DELETE FROM users WHERE user_id = ? LIMIT 1");
    if (!$deleteStmt) {
        redirect_users('Error preparing delete: ' . ims_db_error($conn->error), 'danger');
    }
    $deleteStmt->bind_param('i', $user_id);

    if (!$deleteStmt->execute()) {
        $error = ims_db_error($deleteStmt->error ?: $conn->error);
        $deleteStmt->close();
        redirect_users('Error deleting user: ' . $error, 'danger');
    }

    $deleteStmt->close();

    if (function_exists('log_action') && !empty($_SESSION['user_id'])) {
        log_action(
            (int)$_SESSION['user_id'],
            'Delete User',
            'users',
            $user_id,
            "Deleted user: {$username}"
        );
    }

    redirect_users('User deleted successfully.', 'success');
}

/* ============================================================
   FALLBACK
============================================================ */
header('Location: ../users');
exit();