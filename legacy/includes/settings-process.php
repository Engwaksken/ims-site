<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/backup-service.php';
require_once __DIR__ . '/documents-drive-backup.php';
require_once __DIR__ . '/files-drive-backup.php';
require_once __DIR__ . '/quickbooks.php';
require_once __DIR__ . '/pwa.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

check_role(IMS_ADMIN_ROLES); // same roles as settings.php, so everyone who can open the page can save it

if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    exit('Database connection not available.');
}

$conn->set_charset('utf8mb4');

$userId = (int)($_SESSION['user_id'] ?? 0);

function settings_redirect(string $tab): never
{
    header('Location: ../settings?tab=' . rawurlencode($tab));
    exit;
}

function settings_post(string $key, string $default = ''): string
{
    return trim((string)($_POST[$key] ?? $default));
}

function settings_bool(string $key): string
{
    return isset($_POST[$key]) ? '1' : '0';
}

/** "1 USD = ? UGX": a positive number up to 100,000 (finance reports, approvals). */
function settings_rate(string $value): string
{
    $rate = filter_var(str_replace(',', '', $value), FILTER_VALIDATE_FLOAT);
    if ($rate === false || $rate <= 0 || $rate > 100000) {
        throw new InvalidArgumentException('Exchange rate must be a number between 1 and 100,000 UGX per USD.');
    }

    return rtrim(rtrim(number_format((float)$rate, 4, '.', ''), '0'), '.');
}

function settings_get(mysqli $conn, string $key, string $default = ''): string
{
    $stmt = $conn->prepare("
        SELECT setting_value
        FROM system_settings
        WHERE setting_key = ?
        LIMIT 1
    ");

    if (!$stmt) {
        return $default;
    }

    $stmt->bind_param('s', $key);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return isset($row['setting_value'])
        ? ims_setting_decode($key, (string)$row['setting_value'])
        : $default;
}

function settings_upsert(
    mysqli $conn,
    string $key,
    string $value,
    int $userId
): void {
    $value = ims_setting_encode($key, $value); // encrypt secrets at rest
    $check = $conn->prepare("
        SELECT setting_id
        FROM system_settings
        WHERE setting_key = ?
        LIMIT 1
    ");

    if (!$check) {
        throw new RuntimeException('Could not check system setting.');
    }

    $check->bind_param('s', $key);
    $check->execute();
    $exists = $check->get_result()->fetch_assoc();
    $check->close();

    if ($exists) {
        $stmt = $conn->prepare("
            UPDATE system_settings
            SET setting_value = ?,
                updated_by = ?
            WHERE setting_key = ?
        ");

        if (!$stmt) {
            throw new RuntimeException('Could not prepare setting update.');
        }

        $stmt->bind_param(
            'sis',
            $value,
            $userId,
            $key
        );
    } else {
        $stmt = $conn->prepare("
            INSERT INTO system_settings
            (
                setting_key,
                setting_value,
                updated_by
            )
            VALUES (?, ?, ?)
        ");

        if (!$stmt) {
            throw new RuntimeException('Could not prepare setting insert.');
        }

        $stmt->bind_param(
            'ssi',
            $key,
            $value,
            $userId
        );
    }

    if (!$stmt->execute()) {
        $error = ims_db_error($stmt->error);
        $stmt->close();

        throw new RuntimeException(
            'Could not save system setting: ' . $error
        );
    }

    $stmt->close();
}

function settings_upsert_many(
    mysqli $conn,
    array $settings,
    int $userId
): void {
    foreach ($settings as $key => $value) {
        settings_upsert(
            $conn,
            (string)$key,
            (string)$value,
            $userId
        );
    }
}

function settings_store_brand_image(string $field, string $kind): ?string
{
    if (!isset($_FILES[$field]) || (int)($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    $file = $_FILES[$field];
    $maxBytes = $kind === 'logo' ? 3 * 1024 * 1024 : 512 * 1024;
    if ((int)$file['error'] !== UPLOAD_ERR_OK || (int)$file['size'] < 1 || (int)$file['size'] > $maxBytes) {
        throw new InvalidArgumentException($kind === 'logo' ? 'Site logo upload must be no larger than 3 MB.' : 'Favicon upload must be no larger than 512 KB.');
    }

    $image = @getimagesize((string)$file['tmp_name']);
    $mime = is_array($image) ? (string)($image['mime'] ?? '') : '';
    $allowed = $kind === 'logo'
        ? ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp']
        : ['image/png' => 'png', 'image/x-icon' => 'ico', 'image/vnd.microsoft.icon' => 'ico'];
    if (!isset($allowed[$mime]) || empty($image[0]) || empty($image[1]) || $image[0] > 4096 || $image[1] > 4096) {
        throw new InvalidArgumentException($kind === 'logo' ? 'Site logo must be a valid PNG, JPEG, or WebP image.' : 'Favicon must be a valid PNG or ICO image.');
    }

    $directory = dirname(__DIR__, 2) . '/public/uploads/site-branding';
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new RuntimeException('Could not create the site branding upload directory.');
    }

    @chmod($directory, 0755);
    $name = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    $storedFile = $directory . '/' . $name;
    if (!move_uploaded_file((string)$file['tmp_name'], $storedFile)) {
        throw new RuntimeException('Could not store the uploaded ' . $kind . '.');
    }
    @chmod($storedFile, 0644);

    return 'uploads/site-branding/' . $name;
}

function settings_remove_old_brand_image(string $relativePath): void
{
    if (!preg_match('#^uploads/site-branding/[a-f0-9]{32}\.(?:png|jpe?g|webp|ico)$#i', $relativePath)) {
        return;
    }
    $path = dirname(__DIR__, 2) . '/public/' . $relativePath;
    if (is_file($path)) {
        @unlink($path);
    }
}

function powerbi_upsert(
    mysqli $conn,
    string $key,
    string $value
): void {
    $check = $conn->prepare("
        SELECT setting_id
        FROM powerbi_settings
        WHERE setting_key = ?
        LIMIT 1
    ");

    if (!$check) {
        throw new RuntimeException('Could not check Power BI setting.');
    }

    $check->bind_param('s', $key);
    $check->execute();
    $exists = $check->get_result()->fetch_assoc();
    $check->close();

    if ($exists) {
        $stmt = $conn->prepare("
            UPDATE powerbi_settings
            SET setting_value = ?
            WHERE setting_key = ?
        ");

        if (!$stmt) {
            throw new RuntimeException('Could not prepare Power BI update.');
        }

        $stmt->bind_param('ss', $value, $key);
    } else {
        $stmt = $conn->prepare("
            INSERT INTO powerbi_settings
            (
                setting_key,
                setting_value
            )
            VALUES (?, ?)
        ");

        if (!$stmt) {
            throw new RuntimeException('Could not prepare Power BI insert.');
        }

        $stmt->bind_param('ss', $key, $value);
    }

    if (!$stmt->execute()) {
        $error = ims_db_error($stmt->error);
        $stmt->close();

        throw new RuntimeException(
            'Could not save Power BI setting: ' . $error
        );
    }

    $stmt->close();
}

function settings_success(
    int $userId,
    string $message,
    string $tab,
    string $action,
    string $table = 'system_settings'
): never {
    log_action(
        $userId,
        $action,
        $table,
        null,
        $message
    );

    send_notification(
        $userId,
        $message,
        'success'
    );

    settings_redirect($tab);
}

function settings_error(
    int $userId,
    string $message,
    string $tab
): never {
    send_notification(
        $userId,
        $message,
        'danger'
    );

    settings_redirect($tab);
}

/*
|--------------------------------------------------------------------------
| GENERAL SETTINGS
|--------------------------------------------------------------------------
*/

if (isset($_POST['update_settings'])) {
    $newBrandFiles = [];
    $settingsCommitted = false;
    try {
        $oldLogo = settings_get($conn, 'site_logo_path');
        $oldFavicon = settings_get($conn, 'site_favicon_path');
        $newLogo = settings_store_brand_image('site_logo', 'logo');
        if ($newLogo !== null) $newBrandFiles[] = $newLogo;
        $newFavicon = settings_store_brand_image('site_favicon', 'favicon');
        if ($newFavicon !== null) $newBrandFiles[] = $newFavicon;
        $systemName = settings_post('site_name');
        $systemNameLength = function_exists('mb_strlen') ? mb_strlen($systemName, 'UTF-8') : strlen($systemName);
        if ($systemName === '' || $systemNameLength > 120) {
            throw new InvalidArgumentException('System name is required and must be 120 characters or fewer.');
        }
        $siteEmail = settings_post('site_email');
        if ($siteEmail !== '' && !filter_var($siteEmail, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Organization email must be a valid email address.');
        }
        $siteWebsite = settings_post('site_website');
        if ($siteWebsite !== '' && (strlen($siteWebsite) > 255 || !preg_match('#\Ahttps?://[^\s<>"\']+\z#i', $siteWebsite) || !filter_var($siteWebsite, FILTER_VALIDATE_URL))) {
            throw new InvalidArgumentException('Organization website must be a full address starting with https:// or http://.');
        }

        $generalSettings = [
                'site_name' => sanitize_input($systemName),
                'site_email' => sanitize_input($siteEmail),
                'site_website' => $siteWebsite,
                'site_phone' => sanitize_input(settings_post('site_phone')),
                'site_address' => sanitize_input(settings_post('site_address')),
                'timezone' => sanitize_input(settings_post('timezone', 'Africa/Kampala')),
                'date_format' => sanitize_input(settings_post('date_format', 'd M Y')),
                'currency' => sanitize_input(settings_post('currency', 'UGX')),
                'items_per_page' => (string)max(10, min(100, (int)($_POST['items_per_page'] ?? 25))),
                'usd_ugx_rate' => settings_rate(settings_post('usd_ugx_rate', '3700')),
        ];
        $generalSettings += isset($_POST['theme_reset']) ? IMS_THEME_DEFAULTS : ims_theme_validate($_POST);
        if ($newLogo !== null) $generalSettings['site_logo_path'] = $newLogo;
        if ($newFavicon !== null) $generalSettings['site_favicon_path'] = $newFavicon;

        $conn->begin_transaction();
        settings_upsert_many(
            $conn,
            $generalSettings,
            $userId
        );
        $conn->commit();
        $settingsCommitted = true;

        if ($newLogo !== null) settings_remove_old_brand_image($oldLogo);
        if ($newFavicon !== null) settings_remove_old_brand_image($oldFavicon);

        settings_success(
            $userId,
            'System settings updated successfully.',
            'general',
            'Update Settings'
        );
    } catch (Throwable $e) {
        @$conn->rollback();
        if (!$settingsCommitted) {
            foreach ($newBrandFiles as $newBrandFile) settings_remove_old_brand_image($newBrandFile);
        }
        error_log('Settings update failed: ' . $e->getMessage());

        settings_error(
            $userId,
            $e instanceof InvalidArgumentException ? $e->getMessage() : 'Could not update system settings.',
            'general'
        );
    }
}

/*
|--------------------------------------------------------------------------
| POWER BI SETTINGS
|--------------------------------------------------------------------------
*/

/*
|--------------------------------------------------------------------------
| SECURITY: changed program files (Super Admin only, includes/file-watch.php)
|--------------------------------------------------------------------------
*/

if (isset($_POST['file_watch_check']) || isset($_POST['file_watch_accept'])) {
    if (!ims_is_super_admin()) {
        settings_error($userId, 'Only a Super Admin can review program files.', 'general');
    }
    require_once __DIR__ . '/file-watch.php';
    try {
        if (isset($_POST['file_watch_accept'])) {
            $seen = json_decode((string)($_POST['seen'] ?? ''), true);
            $seen = is_array($seen) ? array_filter($seen, 'is_string') : [];
            $done = count(fw_accept($conn, $seen, $userId));
            $message = $done . ' file change' . ($done === 1 ? '' : 's') . ' accepted.'
                . ($done < count($seen) ? ' The rest changed again or were already dealt with.' : '');
        } else {
            $check = fw_check($conn);
            $message = match (true) {
                $check['state'] === 'busy' => 'A check is already running. Look again in a minute.',
                $check['new'] !== []       => count($check['new']) . ' new change' . (count($check['new']) === 1 ? '' : 's') . ' found.',
                default                    => 'Checked ' . number_format($check['files']) . ' files. Nothing new.',
            };
        }
    } catch (Throwable $e) {
        error_log('File watch settings: ' . $e->getMessage());
        settings_error($userId, 'The program files could not be checked. The error log has the details.', 'security');
    }
    settings_success($userId, $message, 'security', isset($_POST['file_watch_accept']) ? 'Review File Changes' : 'Check Program Files', 'file_watch_changes');
}

/*
|--------------------------------------------------------------------------
| MOBILE APP (Super Admin only)
|--------------------------------------------------------------------------
*/

if (isset($_POST['update_mobile_app'])) {
    if (!ims_is_super_admin()) {
        settings_error($userId, 'Only a Super Admin can change the mobile app settings.', 'general');
    }
    $apiInput = settings_post('app_api_url');
    $packageInput = settings_post('app_android_package');
    $playInput = settings_post('app_play_store_url');
    $play = $playInput === '' ? '' : ims_app_clean_play_url($playInput);
    $api = $apiInput === '' ? '' : ims_app_clean_api_url($apiInput);
    $package = $packageInput === '' ? '' : ims_app_clean_package($packageInput);
    if ($api === null) {
        settings_error($userId, 'App API URL must be https:// and an address only, such as https://ims.example.org.', 'mobile');
    }
    if ($package === null) {
        settings_error($userId, 'Android package name must look like org.example.app: letters, numbers and _ in two or more parts.', 'mobile');
    }
    if ($play === null) {
        settings_error($userId, 'Play Store link must be a Google Play address such as https://play.google.com/store/apps/details?id=org.example.app.', 'mobile');
    }
    try {
        settings_upsert_many($conn, ['app_api_url' => $api, 'app_android_package' => $package, 'app_play_store_url' => $play], $userId);
        settings_success($userId, 'Mobile app settings updated.', 'mobile', 'Update Mobile App Settings');
    } catch (Throwable $e) {
        error_log('Mobile app settings update failed: ' . $e->getMessage());
        settings_error($userId, 'Could not update the mobile app settings.', 'mobile');
    }
}

if (isset($_POST['save_site_page'])) {
    require_once __DIR__ . '/account-privacy.php';
    $pageKey = settings_post('page_key');
    if (!isset(APV_PAGES[$pageKey])) {
        settings_error($userId, 'Unknown page.', 'privacy');
    }
    $pageTitle = APV_PAGES[$pageKey][0];
    $policyBody = settings_post('policy_body');
    $publish = $_POST['save_site_page'] === 'publish';
    $policyError = apv_page_error($policyBody, $publish);
    if ($policyError === null) {
        try {
            apv_save_page($conn, $pageKey, $policyBody, $publish, $userId);
        } catch (Throwable $e) {
            error_log($pageTitle . ' save failed: ' . $e->getMessage());
            $policyError = 'Could not save the text.';
        }
    }
    if ($policyError !== null) {
        $_SESSION['policy_draft'] = [$pageKey => mb_substr($policyBody, 0, APV_MAX_POLICY)];
        settings_error($userId, $pageTitle . ': ' . $policyError, 'privacy');
    }
    settings_success($userId, $pageTitle . ($publish ? ' published.' : ' saved as a draft.'), 'privacy', 'Update ' . $pageTitle, 'site_pages');
}

if (isset($_POST['account_deletion'])) {
    if (!ims_is_super_admin()) {
        settings_error($userId, 'Only a Super Admin can handle account deletion requests.', 'privacy');
    }
    require_once __DIR__ . '/account-privacy.php';
    $erase = $_POST['account_deletion'] === 'erase';
    try {
        $person = apv_decide($conn, (int)settings_post('request_id'), $erase, $userId);
    } catch (Throwable $e) {
        error_log('Account deletion request failed: ' . $e->getMessage());
        settings_error($userId, 'Could not update the account. Nothing was changed.', 'privacy');
    }
    if ($person === null) {
        settings_error($userId, 'That request is no longer waiting, or the account is in use again.', 'privacy');
    }
    require_once __DIR__ . '/mail-function.php';
    $personName = htmlspecialchars($person['name'], ENT_QUOTES, 'UTF-8');
    sendMail($person['email'], $person['name'], $erase ? 'Your account has been deleted' : 'Your account is open again',
        "<p>Dear {$personName},</p><p>" . ($erase
            ? 'Your account has been deleted and your account details erased, as you asked.'
            : 'Your account is open again and you can sign in as before.') . '</p>');
    settings_success($userId, $erase ? 'Account #' . $person['user_id'] . ' erased.' : 'Account restored.', 'privacy',
        $erase ? 'Erase Account' : 'Restore Account', 'users');
}

if (isset($_POST['update_app_review'])) {
    if (!ims_is_super_admin()) {
        settings_error($userId, 'Only a Super Admin can change the app review account.', 'general');
    }
    require_once __DIR__ . '/app-review-login.php';
    $reviewOn = settings_bool('app_review_enabled');
    if ($reviewOn === '0') {
        // Off also forgets the code, so an old one can never come back to life.
        settings_upsert_many($conn, ['app_review_enabled' => '0', 'app_review_code_hash' => ''], $userId);
        settings_success($userId, 'App review sign-in is off.', 'mobile', 'Turn Off App Review Sign-in');
    }
    $reviewName = settings_post('app_review_username');
    $reviewCode = settings_post('app_review_code');
    $current = arl_settings($conn);
    $stmt = $conn->prepare('SELECT user_id, role FROM users WHERE username = ? AND is_active = 1 LIMIT 1');
    $stmt->bind_param('s', $reviewName);
    $stmt->execute();
    $reviewUser = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$reviewUser) {
        settings_error($userId, 'No active account has that username.', 'mobile');
    }
    if (!in_array((string)$reviewUser['role'], ARL_ROLES, true)) {
        settings_error($userId, 'That account has the role ' . $reviewUser['role'] . '. Use an account with the role ' . implode(', ', ARL_ROLES) . '.', 'mobile');
    }
    $sameAccount = $current['enabled'] && $current['hash'] !== '' && $current['user_id'] === (int)$reviewUser['user_id'];
    if ($reviewCode !== '' || !$sameAccount) {
        $codeError = arl_code_error($reviewCode);
        if ($codeError !== null) {
            settings_error($userId, $codeError, 'mobile');
        }
    }
    try {
        $values = ['app_review_user_id' => (string)(int)$reviewUser['user_id'], 'app_review_enabled' => '1'];
        if ($reviewCode !== '') {
            $values = ['app_review_code_hash' => password_hash($reviewCode, PASSWORD_DEFAULT)] + $values;
        }
        settings_upsert_many($conn, $values, $userId);
    } catch (Throwable $e) {
        error_log('App review settings failed: ' . $e->getMessage());
        settings_error($userId, 'Could not save the app review account.', 'mobile');
    }
    settings_success($userId, 'App review sign-in is on for ' . $reviewName . '.', 'mobile', 'Update App Review Sign-in');
}

if (isset($_POST['update_powerbi'])) {
    try {
        $powerbiData = [
            'embed_url' => sanitize_input(settings_post('embed_url')),
            'workspace_id' => sanitize_input(settings_post('workspace_id')),
            'report_id' => sanitize_input(settings_post('report_id')),
            'client_id' => sanitize_input(settings_post('client_id')),
            'enabled' => settings_bool('powerbi_enabled'),
        ];

        foreach ($powerbiData as $key => $value) {
            powerbi_upsert(
                $conn,
                $key,
                (string)$value
            );
        }

        settings_success(
            $userId,
            'Power BI settings updated successfully.',
            'powerbi',
            'Update Power BI Settings',
            'powerbi_settings'
        );
    } catch (Throwable $e) {
        error_log('Power BI update failed: ' . $e->getMessage());

        settings_error(
            $userId,
            'Could not update Power BI settings.',
            'powerbi'
        );
    }
}

/*
|--------------------------------------------------------------------------
| EMAIL SETTINGS
|--------------------------------------------------------------------------
*/

if (isset($_POST['update_email'])) {
    try {
        $smtpPassword = settings_post('smtp_pass');

        $emailData = [
            'smtp_host' => sanitize_input(settings_post('smtp_host')),
            'smtp_port' => (string)max(
                1,
                min(65535, (int)($_POST['smtp_port'] ?? 587))
            ),
            'smtp_user' => sanitize_input(settings_post('smtp_user')),
            'smtp_encryption' => sanitize_input(
                settings_post('smtp_encryption', 'tls')
            ),
            'from_name' => sanitize_input(settings_post('from_name')),
            'from_email' => sanitize_input(settings_post('from_email')),
            'email_enabled' => settings_bool('email_enabled'),
        ];

        /*
         * Blank password means preserve the existing stored password.
         */
        if ($smtpPassword !== '') {
            $emailData['smtp_pass'] = $smtpPassword;
        }

        settings_upsert_many(
            $conn,
            $emailData,
            $userId
        );

        settings_success(
            $userId,
            'Email settings updated successfully.',
            'email',
            'Update Email Settings'
        );
    } catch (Throwable $e) {
        error_log('Email settings update failed: ' . $e->getMessage());

        settings_error(
            $userId,
            'Could not update email settings.',
            'email'
        );
    }
}

/*
|--------------------------------------------------------------------------
| GOOGLE CALENDAR SETTINGS
|--------------------------------------------------------------------------
|
| Database-backed configuration. No .env values are required.
|
*/

if (isset($_POST['update_google_calendar'])) {
    try {
        $clientSecret = settings_post(
            'google_client_secret'
        );

        $syncMode = settings_post(
            'google_calendar_sync_mode',
            'two_way'
        );

        if (
            !in_array(
                $syncMode,
                [
                    'ims_to_google',
                    'google_to_ims',
                    'two_way',
                ],
                true
            )
        ) {
            $syncMode = 'two_way';
        }

        $googleData = [
            'google_calendar_enabled' => settings_bool(
                'google_calendar_enabled'
            ),
            'google_client_id' => sanitize_input(
                settings_post('google_client_id')
            ),
            'google_calendar_id' => sanitize_input(
                settings_post('google_calendar_id')
            ),
            'google_calendar_name' => sanitize_input(
                settings_post(
                    'google_calendar_name',
                    ims_brand_name() . ' Events'
                )
            ),
            'google_redirect_uri' => sanitize_input(
                settings_post('google_redirect_uri')
            ),
            'google_workspace_domain' => strtolower(
                sanitize_input(
                    settings_post('google_workspace_domain')
                )
            ),
            'google_workspace_admin_email' => strtolower(
                sanitize_input(
                    settings_post('google_workspace_admin_email')
                )
            ),
            'google_impersonation_email' => strtolower(
                sanitize_input(
                    settings_post('google_impersonation_email')
                )
            ),
            'google_calendar_timezone' => sanitize_input(
                settings_post(
                    'google_calendar_timezone',
                    'Africa/Kampala'
                )
            ),
            'google_calendar_sync_mode' => $syncMode,
            'google_sync_interval_minutes' => (string)max(
                5,
                min(
                    1440,
                    (int)(
                        $_POST['google_sync_interval_minutes']
                        ?? 15
                    )
                )
            ),
            'google_create_meet' => settings_bool(
                'google_create_meet'
            ),
            'google_send_invitations' => settings_bool(
                'google_send_invitations'
            ),
        ];

        /*
         * Leave the saved secret untouched when the field is blank.
         */
        if ($clientSecret !== '') {
            $googleData[
                'google_client_secret'
            ] = $clientSecret;
        }

        settings_upsert_many(
            $conn,
            $googleData,
            $userId
        );

        settings_upsert_many(
            $conn,
            [
                'google_calendar_configuration_status'
                    => 'Pending Confirmation',
                'google_calendar_confirmed_by'
                    => '',
                'google_calendar_confirmed_at'
                    => '',
            ],
            $userId
        );

        settings_success(
            $userId,
            'Google Calendar configuration saved. Confirm it before enabling calendar synchronisation.',
            'google',
            'Update Google Calendar Settings'
        );
    } catch (Throwable $e) {
        error_log(
            'Google Calendar settings update failed: '
            . $e->getMessage()
        );

        settings_error(
            $userId,
            'Could not save Google Calendar settings.',
            'google'
        );
    }
}

/*
|--------------------------------------------------------------------------
| ADMIN CONFIRM GOOGLE CALENDAR CONFIGURATION
|--------------------------------------------------------------------------
|
| This confirms that the required organisation-level settings exist.
| Actual Google OAuth/API authorisation is handled separately.
|
*/

if (isset($_POST['confirm_google_calendar'])) {
    $errors = [];

    if (
        settings_get(
            $conn,
            'google_calendar_enabled',
            '0'
        ) !== '1'
    ) {
        $errors[] =
            'Enable Google Calendar integration first.';
    }

    if (
        settings_get(
            $conn,
            'google_client_id'
        ) === ''
    ) {
        $errors[] =
            'Google OAuth Client ID is required.';
    }

    if (
        settings_get(
            $conn,
            'google_client_secret'
        ) === ''
    ) {
        $errors[] =
            'Google OAuth Client Secret is required.';
    }

    if (
        settings_get(
            $conn,
            'google_calendar_id'
        ) === ''
    ) {
        $errors[] =
            'Shared Google Calendar ID is required.';
    }

    $redirectUri = settings_get(
        $conn,
        'google_redirect_uri'
    );

    if (
        $redirectUri === ''
        ||
        !filter_var(
            $redirectUri,
            FILTER_VALIDATE_URL
        )
    ) {
        $errors[] =
            'A valid Google OAuth redirect URI is required.';
    }

    if (
        settings_get(
            $conn,
            'google_workspace_domain'
        ) === ''
    ) {
        $errors[] =
            'Google Workspace domain is required.';
    }

    $workspaceAdmin = settings_get(
        $conn,
        'google_workspace_admin_email'
    );

    if (
        $workspaceAdmin === ''
        ||
        !filter_var(
            $workspaceAdmin,
            FILTER_VALIDATE_EMAIL
        )
    ) {
        $errors[] =
            'A valid Workspace administrator email is required.';
    }

    if ($errors) {
        settings_error(
            $userId,
            implode(' ', $errors),
            'google'
        );
    }

    try {
        settings_upsert_many(
            $conn,
            [
                'google_calendar_configuration_status'
                    => 'Confirmed',
                'google_calendar_confirmed_by'
                    => (string)$userId,
                'google_calendar_confirmed_at'
                    => date('Y-m-d H:i:s'),
            ],
            $userId
        );

        settings_success(
            $userId,
            'Google Calendar configuration confirmed by the administrator.',
            'google',
            'Confirm Google Calendar Configuration'
        );
    } catch (Throwable $e) {
        error_log(
            'Google Calendar confirmation failed: '
            . $e->getMessage()
        );

        settings_error(
            $userId,
            'Could not confirm Google Calendar configuration.',
            'google'
        );
    }
}

/*
|--------------------------------------------------------------------------
| GOOGLE WORKSPACE GMAIL SETTINGS
|--------------------------------------------------------------------------
*/

if (isset($_POST['update_google_workspace'])) {
    try {
        $adminEmail = strtolower(
            sanitize_input(
                settings_post(
                    'workspace_gmail_admin_email'
                )
            )
        );

        $senderEmail = strtolower(
            sanitize_input(
                settings_post(
                    'workspace_gmail_sender_email'
                )
            )
        );

        if (
            $adminEmail !== ''
            &&
            !filter_var(
                $adminEmail,
                FILTER_VALIDATE_EMAIL
            )
        ) {
            settings_error(
                $userId,
                'Enter a valid Google Workspace administrator email.',
                'workspace'
            );
        }

        if (
            $senderEmail !== ''
            &&
            !filter_var(
                $senderEmail,
                FILTER_VALIDATE_EMAIL
            )
        ) {
            settings_error(
                $userId,
                'Enter a valid Workspace sender email.',
                'workspace'
            );
        }

        settings_upsert_many(
            $conn,
            [
                'workspace_gmail_enabled'
                    => settings_bool(
                        'workspace_gmail_enabled'
                    ),
                'workspace_gmail_domain'
                    => strtolower(
                        sanitize_input(
                            settings_post(
                                'workspace_gmail_domain'
                            )
                        )
                    ),
                'workspace_gmail_admin_email'
                    => $adminEmail,
                'workspace_gmail_sender_email'
                    => $senderEmail,
                'workspace_gmail_sender_name'
                    => sanitize_input(
                        settings_post(
                            'workspace_gmail_sender_name',
                            ims_brand_name()
                        )
                    ),
                'workspace_gmail_use_for_notifications'
                    => settings_bool(
                        'workspace_gmail_use_for_notifications'
                    ),
                'workspace_gmail_monday_digest_enabled'
                    => settings_bool(
                        'workspace_gmail_monday_digest_enabled'
                    ),
                'workspace_gmail_public_event_alerts'
                    => settings_bool(
                        'workspace_gmail_public_event_alerts'
                    ),
                'workspace_gmail_change_alerts'
                    => settings_bool(
                        'workspace_gmail_change_alerts'
                    ),
            ],
            $userId
        );

        settings_success(
            $userId,
            'Google Workspace Gmail configuration updated successfully.',
            'workspace',
            'Update Google Workspace Gmail Settings'
        );
    } catch (Throwable $e) {
        error_log(
            'Google Workspace Gmail update failed: '
            . $e->getMessage()
        );

        settings_error(
            $userId,
            'Could not update Google Workspace Gmail settings.',
            'workspace'
        );
    }
}

/*
|--------------------------------------------------------------------------
| AUTOMATIC BACKUP / GOOGLE DRIVE STORAGE SETTINGS
|--------------------------------------------------------------------------
*/

if (isset($_POST['update_backup_settings'])) {
    try {
        $frequency = settings_post(
            'backup_frequency',
            'daily'
        );

        if (
            !in_array(
                $frequency,
                [
                    'hourly',
                    'daily',
                    'weekly',
                    'monthly',
                ],
                true
            )
        ) {
            $frequency = 'daily';
        }

        $storage = settings_post(
            'backup_storage_destination',
            'local'
        );

        if (
            !in_array(
                $storage,
                [
                    'local',
                    'google_drive',
                    'both',
                ],
                true
            )
        ) {
            $storage = 'local';
        }

        $backupTime = settings_post(
            'backup_time',
            '02:00'
        );

        if (
            !preg_match(
                '/^(?:[01]\d|2[0-3]):[0-5]\d$/',
                $backupTime
            )
        ) {
            $backupTime = '02:00';
        }

        $serviceAccountJson =
            trim(
                (string)(
                    $_POST[
                        'backup_google_service_account_json'
                    ]
                    ?? ''
                )
            );

        $backupData = [
            'backup_auto_enabled'
                => settings_bool(
                    'backup_auto_enabled'
                ),
            'backup_frequency'
                => $frequency,
            'backup_time'
                => $backupTime,
            'backup_weekday'
                => (string)max(
                    1,
                    min(
                        7,
                        (int)(
                            $_POST[
                                'backup_weekday'
                            ]
                            ?? 1
                        )
                    )
                ),
            'backup_month_day'
                => (string)max(
                    1,
                    min(
                        28,
                        (int)(
                            $_POST[
                                'backup_month_day'
                            ]
                            ?? 1
                        )
                    )
                ),
            'backup_retention_count'
                => (string)max(
                    1,
                    min(
                        365,
                        (int)(
                            $_POST[
                                'backup_retention_count'
                            ]
                            ?? 14
                        )
                    )
                ),
            'backup_storage_destination'
                => $storage,
            'backup_google_drive_folder_id'
                => backup_drive_id(
                    settings_post(
                        'backup_google_drive_folder_id'
                    )
                ),
            'backup_google_shared_drive_id'
                => backup_drive_id(
                    settings_post(
                        'backup_google_shared_drive_id'
                    )
                ),
            'backup_google_service_account_email'
                => strtolower(
                    sanitize_input(
                        settings_post(
                            'backup_google_service_account_email'
                        )
                    )
                ),
        ];

        /*
         * Blank passphrase keeps the saved one. Read as typed: trimming it
         * would leave a backup its owner cannot open.
         */
        $passphrase = (string)($_POST['backup_passphrase'] ?? '');
        $passphraseAgain = (string)($_POST['backup_passphrase_again'] ?? '');
        if ($passphrase !== '' || $passphraseAgain !== '') {
            $problem = backup_passphrase_problem($passphrase, $passphraseAgain);
            if ($problem !== '') {
                settings_error($userId, $problem . ' Nothing was saved.', 'backup');
            }
            $backupData['backup_encryption_passphrase'] = $passphrase;
        }

        /*
         * Blank JSON keeps the existing service account secret.
         */
        if ($serviceAccountJson !== '') {
            $decoded = json_decode(
                $serviceAccountJson,
                true
            );

            if (!is_array($decoded)) {
                settings_error(
                    $userId,
                    'Google service account JSON is invalid.',
                    'backup'
                );
            }

            $backupData[
                'backup_google_service_account_json'
            ] = $serviceAccountJson;

            if (
                empty(
                    $backupData[
                        'backup_google_service_account_email'
                    ]
                )
                &&
                !empty(
                    $decoded['client_email']
                )
            ) {
                $backupData[
                    'backup_google_service_account_email'
                ] = strtolower(
                    (string)$decoded[
                        'client_email'
                    ]
                );
            }
        }

        settings_upsert_many(
            $conn,
            $backupData,
            $userId
        );

        settings_success(
            $userId,
            'Automatic backup and Google Drive storage settings updated successfully.',
            'backup',
            'Update Backup Settings'
        );
    } catch (Throwable $e) {
        error_log(
            'Backup settings update failed: '
            . $e->getMessage()
        );

        settings_error(
            $userId,
            'Could not update backup settings.',
            'backup'
        );
    }
}


/*
|--------------------------------------------------------------------------
| DATABASE BACKUP
|--------------------------------------------------------------------------
*/

if (isset($_POST['create_backup'])) {
    try {
        $result = backup_run(
            $conn,
            $userId,
            'manual'
        );

        $message =
            'Database backup created successfully.';

        if (
            ($result['storage'] ?? 'local')
            ===
            'google_drive'
        ) {
            $message =
                'Database backup created and uploaded to Google Drive successfully.';
        } elseif (
            ($result['storage'] ?? 'local')
            ===
            'both'
        ) {
            $message =
                'Database backup created locally and uploaded to Google Drive successfully.';
        }

        $message .= !empty($result['encrypted'])
            ? ' It is encrypted with the backup passphrase.'
            : ' It is not encrypted: set a backup passphrase.';

        settings_success(
            $userId,
            $message,
            'backup',
            'Create Backup',
            'system'
        );
    } catch (Throwable $e) {
        error_log(
            'Backup failed: '
            . $e->getMessage()
        );

        try {
            backup_setting_save(
                $conn,
                'backup_last_run_status',
                'Failed: ' . $e->getMessage(),
                $userId
            );
        } catch (Throwable $ignored) {
        }

        settings_error(
            $userId,
            'Backup failed: ' . $e->getMessage(),
            'backup'
        );
    }
}

/*
|--------------------------------------------------------------------------
| DOCUMENTS LIBRARY TO GOOGLE DRIVE
|--------------------------------------------------------------------------
*/

if (isset($_POST['documents_drive'])) {
    $documentsAction = (string)$_POST['documents_drive'];
    try {
        if ($documentsAction === 'save') {
            $on = settings_bool('backup_documents_enabled');
            $documentsFolder = backup_drive_id(settings_post('backup_documents_folder_id'));
            if ($on === '1') {
                // Never switch on something that cannot work, or that shares the database backups.
                ddb_require_separate($conn, $documentsFolder);
                ddb_test_connection($conn, $documentsFolder !== '' ? $documentsFolder : backup_private_folder($conn));
            }
            settings_upsert_many($conn, ['backup_documents_enabled' => $on, 'backup_documents_folder_id' => $documentsFolder], $userId);
            $documentsMessage = $on === '1'
                ? 'Documents are now backed up to Google Drive each time the backup task runs.'
                : 'Automatic documents backup is switched off. Files already in Google Drive stay there.';
        } elseif ($documentsAction === 'test') {
            ddb_require_separate($conn);
            $documentsMessage = 'Connection works: files can be added to "' . ddb_test_connection($conn) . '".';
        } else {
            ddb_test_connection($conn);
            session_write_close();   // keep the rest of the site usable for this user meanwhile
            try {
                $documentsRun = ddb_run($conn, 40, true, $userId);
            } finally {
                session_start();
            }
            $documentsMessage = 'Documents backup: ' . $documentsRun['message']
                . ($documentsRun['left'] > 0 ? ' Click again to continue, or leave the rest to the automatic backup.' : '');
        }
    } catch (Throwable $e) {
        error_log('Documents backup: ' . $e->getMessage());
        settings_error($userId, 'Documents backup: ' . $e->getMessage(), 'backup');
    }
    settings_success($userId, $documentsMessage, 'backup', 'Documents Google Drive Backup', 'system');
}

/*
|--------------------------------------------------------------------------
| UPLOADED FILES TO GOOGLE DRIVE
|--------------------------------------------------------------------------
*/

if (isset($_POST['files_drive'])) {
    $filesAction = (string)$_POST['files_drive'];
    try {
        $filesOn = settings_bool('backup_files_enabled');
        if ($filesAction !== 'save' || $filesOn === '1') {
            ddb_require_separate($conn);
            ddb_test_connection($conn, backup_private_folder($conn));
        }
        if ($filesAction === 'save') {
            fdb_roots($conn);   // remembers the web root for cron
            settings_upsert_many($conn, ['backup_files_enabled' => $filesOn], $userId);
            $filesMessage = $filesOn === '1'
                ? 'Uploaded files are now backed up to Google Drive each time the backup task runs.'
                : 'Automatic backup of uploaded files is switched off. Files already in Google Drive stay there.';
        } else {
            session_write_close();   // keep the rest of the site usable for this user meanwhile
            try {
                $filesRun = fdb_run($conn, 40, true, $userId);
            } finally {
                session_start();
            }
            $filesMessage = 'Uploaded files backup: ' . $filesRun['message']
                . ($filesRun['left'] > 0 ? ' Click again to continue, or leave the rest to the automatic backup.' : '');
        }
    } catch (Throwable $e) {
        error_log('Uploaded files backup: ' . $e->getMessage());
        settings_error($userId, 'Uploaded files backup: ' . $e->getMessage(), 'backup');
    }
    settings_success($userId, $filesMessage, 'backup', 'Uploaded Files Google Drive Backup', 'system');
}

/*
|--------------------------------------------------------------------------
| QUICKBOOKS ONLINE CONNECTION
|--------------------------------------------------------------------------
*/

if (isset($_POST['quickbooks'])) {
    $quickbooksMessage = '';
    try {
        if ((string)$_POST['quickbooks'] === 'disconnect') {
            $quickbooksMessage = qbo_disconnect($conn, $userId)
                ? 'QuickBooks is disconnected. What was already sent stays there.'
                : 'QuickBooks is disconnected here, but Intuit did not confirm. Also remove the app inside QuickBooks, under Apps.';
        } else {
            $quickbooksId = settings_post('qbo_client_id');
            $quickbooksSecret = settings_post('qbo_client_secret');
            $quickbooksMode = settings_post('qbo_environment') === 'production' ? 'production' : 'sandbox';
            $quickbooksChanged = $quickbooksId !== qbo_setting($conn, 'client_id') || $quickbooksMode !== qbo_setting($conn, 'environment', 'sandbox');
            if (!preg_match('/\A[A-Za-z0-9_-]{10,100}\z/', $quickbooksId) || ($quickbooksSecret !== '' && !preg_match('/\A[\x21-\x7E]{10,200}\z/', $quickbooksSecret))) {
                throw new InvalidArgumentException('Copy the Client ID and Client Secret exactly as Intuit shows them.');
            }
            if ($quickbooksChanged && qbo_realm($conn) !== '') {
                throw new InvalidArgumentException('Disconnect QuickBooks before changing the Client ID or the company type.');
            }
            if ($quickbooksChanged && $quickbooksSecret === '') {
                throw new InvalidArgumentException('Enter the Client Secret that belongs to this Client ID.');
            }
            if (ims_encryption_key() === null) {
                throw new InvalidArgumentException('Set APP_KEY in the .env file first: without it the QuickBooks keys cannot be stored safely.');
            }
            qbo_save($conn, ['client_id' => $quickbooksId, 'environment' => $quickbooksMode] + ($quickbooksSecret !== '' ? ['client_secret' => $quickbooksSecret] : []), $userId);
            $quickbooksMessage = 'QuickBooks settings saved.' . (qbo_realm($conn) === '' ? ' Now click Connect to QuickBooks.' : '');
        }
    } catch (Throwable $e) {
        error_log('QuickBooks settings: ' . $e->getMessage());
        settings_error($userId, $e->getMessage(), 'quickbooks');
    }
    settings_success($userId, $quickbooksMessage, 'quickbooks', 'QuickBooks Connection', 'system');
}

settings_redirect('general');
