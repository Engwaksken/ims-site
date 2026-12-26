<?php
$page_title = 'System Settings';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/google-calendar-service.php';

//check_role(['Administrator']);
check_role(IMS_ADMIN_ROLES);

// Fetch Current Settings
$settings = [];
$result = $conn->query("SELECT setting_key, setting_value FROM system_settings");
while ($row = $result->fetch_assoc()) {
    $settings[$row['setting_key']] = $row['setting_value'];
}

// Fetch Power BI Settings
$powerbi_settings = [];
$result = $conn->query("SELECT setting_key, setting_value FROM powerbi_settings");
while ($row = $result->fetch_assoc()) {
    $powerbi_settings[$row['setting_key']] = $row['setting_value'];
}


// Fetch Google Calendar / Google Workspace configuration
$google_settings = [];

$result = $conn->query("
    SELECT setting_key, setting_value
    FROM system_settings
    WHERE setting_key LIKE 'google_%'
       OR setting_key LIKE 'workspace_gmail_%'
");

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $google_settings[$row['setting_key']] = $row['setting_value'];
    }
}

$google_calendar_status =
    $google_settings['google_calendar_configuration_status']
    ?? 'Not Confirmed';

$google_calendar_enabled =
    ($google_settings['google_calendar_enabled'] ?? '0') === '1';

$workspace_gmail_enabled =
    ($google_settings['workspace_gmail_enabled'] ?? '0') === '1';

$google_calendar_connected =
    gcal_is_connected($conn);

$google_connection_status =
    gcal_setting(
        $conn,
        'google_calendar_connection_status',
        $google_calendar_connected
            ? 'Connected'
            : 'Not Connected'
    );

$google_connected_at =
    gcal_setting(
        $conn,
        'google_calendar_connected_at',
        ''
    );


$google_status_class = match ($google_calendar_status) {
    'Confirmed' => 'success',
    'Pending Confirmation' => 'warning',
    default => 'secondary',
};


// Fetch automatic backup / Google Drive configuration
$backup_settings = [];

$result = $conn->query("
    SELECT setting_key, setting_value
    FROM system_settings
    WHERE setting_key LIKE 'backup_%'
");

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $backup_settings[
            $row['setting_key']
        ] = $row['setting_value'];
    }
}

$backup_auto_enabled =
    ($backup_settings['backup_auto_enabled'] ?? '0') === '1';

$backup_frequency =
    $backup_settings['backup_frequency']
    ?? 'daily';

$backup_storage_destination =
    $backup_settings['backup_storage_destination']
    ?? 'local';

$backup_last_run_at =
    $backup_settings['backup_last_run_at']
    ?? 'Never';

$backup_last_run_status =
    $backup_settings['backup_last_run_status']
    ?? 'Not run yet';

// Fetch System Info
$system_info = [
    'php_version' => phpversion(),
    'mysql_version' => $conn->server_info,
    'server_software' => $_SERVER['SERVER_SOFTWARE'],
    'max_upload' => ini_get('upload_max_filesize'),
    'max_post' => ini_get('post_max_size'),
    'memory_limit' => ini_get('memory_limit'),
    'max_execution_time' => ini_get('max_execution_time')
];

// Get database size
$result = $conn->query("SELECT 
    ROUND(SUM(data_length + index_length) / 1024 / 1024, 2) AS size_mb 
    FROM information_schema.TABLES 
    WHERE table_schema = '" . DB_NAME . "'");
$db_size = $result->fetch_assoc()['size_mb'];

// Get record counts
$counts = [];
$tables = ['users', 'projects', 'beneficiaries', 'indicators', 'hub_events', 'documents'];
foreach ($tables as $table) {
    $result = $conn->query("SELECT COUNT(*) as count FROM $table");
    $counts[$table] = (int)($result->fetch_assoc()['count'] ?? 0);
}

// Get recent backups
$backups = [];
if (is_dir('exports')) {
    $files = glob('exports/backup_*.{sql,sql.gz,sql.gz.enc}', GLOB_BRACE) ?: [];
    rsort($files);
    foreach (array_slice($files, 0, 5) as $file) {
        $backups[] = [
            'filename' => basename($file),
            'size' => filesize($file),
            'date' => date('Y-m-d H:i:s', filemtime($file))
        ];
    }
}

$active_tab = isset($_GET['tab'])
    ? sanitize_input((string)$_GET['tab'])
    : 'general';

$allowed_tabs = [
    'general',
    'powerbi',
    'email',
    'google',
    'workspace',
    'backup',
    'quickbooks',
    'privacy',
    'system',
];
// Mobile App and Security: Super Admin only (Administrator or a role added on top of it).
if (ims_is_super_admin()) {
    $allowed_tabs[] = 'mobile';
    $allowed_tabs[] = 'security';
}

if (!in_array($active_tab, $allowed_tabs, true)) {
    $active_tab = 'general';
}
?>

<style>
    /* System Settings: page-only layout (settings- prefix) */
    .settings-tabs { margin-bottom: 0; }

    .settings-stats { margin-bottom: 18px; }
    .settings-branding-preview { display:block; width:min(100%,280px); height:72px; margin:8px 0; padding:8px; object-fit:contain; border:1px solid var(--border); border-radius:var(--radius-md); background:var(--surface-card); }
    .settings-favicon-preview { display:block; width:48px; height:48px; margin:8px 0; padding:5px; object-fit:contain; border:1px solid var(--border); border-radius:var(--radius-md); background:var(--surface-card); }
    .settings-stats .stat-value.settings-stat-text { font-size: var(--fs-md); word-break: break-word; }
    .settings-stats .stat-value.settings-stat-small { font-size: var(--fs-xs); }
    .settings-stats.google-grid { grid-template-columns: repeat(4, minmax(0, 1fr)); }

    .settings-info-box {
        margin-bottom: 18px;
        padding: 14px;
        border: 1px solid var(--ink-100);
        border-radius: var(--radius-md);
        background: var(--surface-hover);
    }
    .settings-info-box h4 {
        display: flex; align-items: center; gap: 7px;
        margin: 0 0 10px;
        color: var(--ink-500);
        font-size: var(--fs-sm); font-weight: 800;
    }
    .settings-info-box ol { margin: 10px 0; padding-left: 20px; }
    .settings-info-box p { font-size: var(--fs-xs); color: var(--ink-300); margin: 0; }
    .settings-info-row {
        display: flex; justify-content: space-between; gap: 15px;
        padding: 8px 0;
        border-bottom: 1px solid var(--ink-100);
        font-size: var(--fs-xs);
    }
    .settings-info-row:last-child { border-bottom: none; }
    .settings-info-row strong { text-align: right; word-break: break-word; }
    .settings-two-col { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; }
    .settings-two-col .settings-info-box { margin-bottom: 0; }
    .settings-space-top { margin-top: 24px; }

    .settings-ok { color: var(--green-fg); }
    .settings-bad { color: var(--red-fg); }
    .settings-appearance { margin: 8px 0 20px; padding: 16px; border: 1px solid var(--border); border-radius: var(--radius-md); }
    .settings-appearance legend { padding: 0 6px; font-weight: 600; color: var(--ink-700); }
    .settings-color-input { height: 42px; padding: 4px; max-width: 120px; cursor: pointer; }
    .settings-subLabel { display: block; margin-top: 10px; font-size: var(--fs-xs); font-weight: 600; }
    .settings-checkbox { display: inline-flex; align-items: center; gap: 8px; font-weight: 400; }
    .settings-hint { display: block; margin-top: 4px; color: var(--ink-300); font-size: var(--fs-xs); }
    .form-group > label.settings-toggle-label { display: flex; align-items: center; gap: 10px; }
    .settings-alert-tight { margin-bottom: 12px; }
    .settings-alert-flush { margin: 14px 0 0; }
    .settings-alert-top { margin-top: 14px; }

    .settings-check-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-top: 5px; }
    .settings-check {
        display: flex; align-items: flex-start; gap: 10px;
        min-height: 56px; padding: 11px 12px;
        border: 1px solid var(--ink-100); border-radius: var(--radius-sm);
        background: var(--surface-hover);
    }
    .settings-check input { margin-top: 2px; }
    .settings-check strong { display: block; color: var(--ink-500); font-size: var(--fs-xs); }
    .settings-check small { display: block; margin-top: 2px; color: var(--ink-300); font-size: 11px; line-height: 1.4; }

    .settings-secret-wrap { position: relative; }
    .settings-secret-wrap .form-control { padding-right: 44px; }
    .settings-secret-toggle {
        position: absolute; right: 8px; top: 50%; transform: translateY(-50%);
        width: 32px; height: 32px; display: grid; place-items: center;
        border: 0; border-radius: var(--radius-sm);
        background: transparent; color: var(--ink-300); cursor: pointer;
    }
    .settings-secret-toggle:hover { background: var(--ink-50); color: var(--ink-700); }

    .settings-actions { display: flex; align-items: center; justify-content: flex-end; gap: 9px; flex-wrap: wrap; margin-top: 22px; }
    .settings-actions.settings-actions-tight { margin-top: 12px; }
    .settings-actions.settings-actions-flush { margin-top: 0; }

    .settings-confirm-box {
        margin-top: 18px; padding: 15px;
        border: 1px solid var(--ink-100); border-radius: var(--radius-md);
        background: var(--surface-hover);
    }
    .settings-confirm-box h4 { margin-top: 0; }

    .backup-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; margin-bottom: 18px; }
    .backup-grid.backup-grid-spaced { margin-top: 18px; }
    .backup-card { padding: 15px; border: 1px solid var(--ink-100); border-radius: var(--radius-md); background: var(--surface-hover); }
    .backup-card h4 { display: flex; align-items: center; gap: 7px; margin: 0 0 12px; font-size: var(--fs-sm); font-weight: 800; }
    .backup-card p { color: var(--ink-300); font-size: var(--fs-xs); line-height: 1.6; }
    .backup-full-btn { width: 100%; }
    .backup-cron { font-size: 11px; overflow-wrap: anywhere; }
    .backup-card .alert > div { min-width: 0; }
    .backup-stack { display: grid; gap: 14px; align-content: start; min-width: 0; }
    .backup-storage-options { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 9px; }
    .backup-storage-option {
        display: flex; align-items: flex-start; gap: 8px; padding: 11px;
        border: 1px solid var(--ink-100); border-radius: var(--radius-sm);
        background: var(--surface-card); cursor: pointer;
    }
    .backup-storage-option strong { display: block; font-size: var(--fs-xs); color: var(--ink-500); }
    .backup-storage-option small { display: block; margin-top: 2px; color: var(--ink-300); font-size: 11px; line-height: 1.4; }
    .backup-google-box {
        margin-top: 14px; padding: 14px;
        border: 1px solid var(--blue-border); border-left: 4px solid var(--blue-fg);
        border-radius: var(--radius-md); background: var(--blue-bg);
    }
    .backup-google-box h4 { margin-top: 0; }
    .backup-secret-area { min-height: 130px; font-size: 11px; }
    .backup-list-title { display: flex; align-items: center; gap: 7px; margin: 26px 0 14px; }

    .google-connect-panel {
        margin-top: 18px; padding: 16px;
        border: 1px solid var(--ink-100); border-left: 4px solid var(--blue-fg);
        border-radius: var(--radius-md); background: var(--surface-hover);
    }
    .google-connect-panel.connected { border-left-color: var(--green-fg); background: var(--green-bg); }
    .google-connect-panel h4 { display: flex; align-items: center; gap: 8px; margin: 0 0 10px; color: var(--ink-700); font-size: var(--fs-sm); font-weight: 800; }
    .google-connect-meta { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px 18px; margin: 13px 0; }
    .google-connect-meta div { min-width: 0; }
    .google-connect-meta span { color: var(--ink-300); font-size: 11px; font-weight: 700; text-transform: uppercase; }
    .google-connect-meta strong { display: block; margin-top: 3px; color: var(--ink-700); font-size: var(--fs-xs); word-break: break-word; }

    @media (max-width: 1050px) {
        .settings-stats.google-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (max-width: 950px) {
        .settings-check-grid, .settings-two-col { grid-template-columns: 1fr; }
    }
    @media (max-width: 850px) {
        .backup-grid, .backup-storage-options { grid-template-columns: 1fr; }
    }
    @media (max-width: 700px) {
        .settings-actions .btn { width: 100%; justify-content: center; }
        .settings-stats.google-grid, .google-connect-meta { grid-template-columns: 1fr; }
    }
</style>

<div class="page-stack settings-shell">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-sliders-h" aria-hidden="true"></i> System Settings</h1>
            <p>Manage IMS configuration, integrations, email, backups and system information.</p>
        </div>

        <div class="hero-actions">
            <span class="badge badge-<?= htmlspecialchars($google_status_class) ?>">
                <i class="fab fa-google" aria-hidden="true"></i>
                Google Calendar:
                <?= htmlspecialchars($google_calendar_status) ?>
            </span>

            <span class="badge <?= $workspace_gmail_enabled ? 'badge-success' : 'badge-secondary' ?>">
                <i class="fas fa-envelope" aria-hidden="true"></i>
                Workspace Gmail:
                <?= $workspace_gmail_enabled ? 'Enabled' : 'Disabled' ?>
            </span>
        </div>
    </div>

<!-- Settings Navigation -->
<nav class="tab-nav settings-tabs" role="tablist">
    <a href="settings?tab=general" class="tab-btn <?php echo $active_tab == 'general' ? 'active' : ''; ?>">
        <i class="fas fa-cog" aria-hidden="true"></i> General
    </a>
    <a href="settings?tab=powerbi" class="tab-btn <?php echo $active_tab == 'powerbi' ? 'active' : ''; ?>">
        <i class="fas fa-chart-line" aria-hidden="true"></i> Power BI
    </a>
    <a href="settings?tab=email" class="tab-btn <?php echo $active_tab == 'email' ? 'active' : ''; ?>">
        <i class="fas fa-envelope" aria-hidden="true"></i> Email
    </a>
    <a href="settings?tab=google" class="tab-btn <?php echo $active_tab == 'google' ? 'active' : ''; ?>">
        <i class="fab fa-google" aria-hidden="true"></i> Google Calendar
    </a>
    <a href="settings?tab=workspace" class="tab-btn <?php echo $active_tab == 'workspace' ? 'active' : ''; ?>">
        <i class="fas fa-building" aria-hidden="true"></i> Workspace Gmail
    </a>
    <a href="settings?tab=backup" class="tab-btn <?php echo $active_tab == 'backup' ? 'active' : ''; ?>">
        <i class="fas fa-database" aria-hidden="true"></i> Backup
    </a>
    <a href="settings?tab=quickbooks" class="tab-btn <?php echo $active_tab == 'quickbooks' ? 'active' : ''; ?>">
        <i class="fas fa-file-invoice-dollar" aria-hidden="true"></i> QuickBooks
    </a>
    <a href="settings?tab=privacy" class="tab-btn <?php echo $active_tab == 'privacy' ? 'active' : ''; ?>">
        <i class="fas fa-user-shield" aria-hidden="true"></i> Privacy &amp; Terms
    </a>
    <?php if (ims_is_super_admin()): ?>
    <a href="settings?tab=mobile" class="tab-btn <?php echo $active_tab == 'mobile' ? 'active' : ''; ?>">
        <i class="fas fa-mobile-screen-button" aria-hidden="true"></i> Mobile App
    </a>
    <a href="settings?tab=security" class="tab-btn <?php echo $active_tab == 'security' ? 'active' : ''; ?>">
        <i class="fas fa-shield-halved" aria-hidden="true"></i> Security
    </a>
    <?php endif; ?>
    <a href="settings?tab=system" class="tab-btn <?php echo $active_tab == 'system' ? 'active' : ''; ?>">
        <i class="fas fa-server" aria-hidden="true"></i> System Info
    </a>
</nav>

<!-- General Settings -->
<?php if ($active_tab == 'general'): ?>
<div class="card">
    <div class="card-header"><h3><i class="fas fa-cog" aria-hidden="true"></i> General Settings</h3></div>
    <div class="card-body">
    
    <form method="POST" action="includes/settings-process.php" enctype="multipart/form-data">
        <div class="form-row">
            <div class="form-group">
                <label for="site_name" class="required">System Name</label>
                <input type="text" id="site_name" name="site_name" class="form-control" maxlength="120"
                       value="<?php echo htmlspecialchars($settings['site_name'] ?? (string)SITE_NAME); ?>" required>
                <small class="settings-hint">Shown in page titles, the login screens, emails and public pages.</small>
            </div>

            <div class="form-group">
                <label for="site_email">Organization Email</label>
                <input type="email" id="site_email" name="site_email" class="form-control"
                       value="<?php echo htmlspecialchars($settings['site_email'] ?? ''); ?>">
                <small class="settings-hint">Public contact address shown on public pages and in emails.</small>
            </div>

            <div class="form-group">
                <label for="site_website">Organization Website</label>
                <input type="url" id="site_website" name="site_website" class="form-control" maxlength="255" placeholder="https://www.example.org"
                       value="<?php echo htmlspecialchars($settings['site_website'] ?? ''); ?>">
                <small class="settings-hint">Where "Back to website" links on public pages go.</small>
            </div>
        </div>

        <?php $settingsBranding = $GLOBALS['IMS_SITE_BRANDING'] ?? ['logo' => '/images/logo.png', 'favicon' => '/images/favicon.png']; ?>
        <div class="form-row settings-branding-row">
            <div class="form-group">
                <label for="site_logo">Site Logo</label>
                <img class="settings-branding-preview" src="<?= htmlspecialchars((string)$settingsBranding['logo'], ENT_QUOTES, 'UTF-8') ?>" alt="Current site logo">
                <input type="file" id="site_logo" name="site_logo" class="form-control" accept="image/png,image/jpeg,image/webp">
                <small class="settings-hint">PNG, JPEG, or WebP; maximum 3 MB. Used in the global navigation and PDF reports.</small>
            </div>
            <div class="form-group">
                <label for="site_favicon">Favicon</label>
                <img class="settings-favicon-preview" src="<?= htmlspecialchars((string)$settingsBranding['favicon'], ENT_QUOTES, 'UTF-8') ?>" alt="Current site favicon">
                <input type="file" id="site_favicon" name="site_favicon" class="form-control" accept="image/png,image/x-icon,.ico">
                <small class="settings-hint">PNG or ICO; maximum 512 KB. Appears in the browser tab.</small>
            </div>
        </div>

        <?php $settingsTheme = ims_theme_resolve((array)($settingsBranding['theme'] ?? [])); ?>
        <fieldset class="settings-appearance">
            <legend>Appearance</legend>
            <div class="form-row">
                <div class="form-group">
                    <label for="theme_primary_color">Primary Colour</label>
                    <input type="color" id="theme_primary_color" name="theme_primary_color" class="form-control settings-color-input"
                           value="<?= htmlspecialchars($settingsTheme['theme_primary_color'], ENT_QUOTES, 'UTF-8') ?>">
                    <small class="settings-hint">Buttons, links, active tabs and highlights, on every page, the login screens and emails. Very light colours are rejected so white text stays visible.</small>
                </div>
                <div class="form-group">
                    <label for="theme_secondary_color">Secondary Colour</label>
                    <input type="color" id="theme_secondary_color" name="theme_secondary_color" class="form-control settings-color-input"
                           value="<?= htmlspecialchars(ims_theme_secondary_hex($settingsTheme), ENT_QUOTES, 'UTF-8') ?>"
                           <?= $settingsTheme['theme_secondary_color'] === '' ? 'disabled' : '' ?>>
                    <label class="settings-checkbox">
                        <input type="checkbox" id="theme_secondary_custom" name="theme_secondary_custom" value="1" <?= $settingsTheme['theme_secondary_color'] !== '' ? 'checked' : '' ?>>
                        Use a custom secondary colour
                    </label>
                    <small class="settings-hint">Accents and the second colour of gradients (login screen, email headers and buttons, application forms). When unticked, a lighter shade of the primary colour is used.</small>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label for="theme_sidebar_color">Sidebar Colour</label>
                    <input type="color" id="theme_sidebar_color" name="theme_sidebar_color" class="form-control settings-color-input"
                           value="<?= htmlspecialchars($settingsTheme['theme_sidebar_color'], ENT_QUOTES, 'UTF-8') ?>">
                    <small class="settings-hint">Background of the main navigation. Very light colours are rejected so white text stays visible.</small>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label for="theme_font_family">Font Family</label>
                    <select id="theme_font_family" name="theme_font_family" class="form-control">
                        <?php foreach (ims_theme_font_families() as $fontKey => [$fontLabel]): ?>
                        <option value="<?= htmlspecialchars($fontKey, ENT_QUOTES, 'UTF-8') ?>" <?= $settingsTheme['theme_font_family'] === $fontKey ? 'selected' : '' ?>><?= htmlspecialchars($fontLabel, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div id="themeFontCustomGroup" <?= $settingsTheme['theme_font_family'] === 'custom' ? '' : 'hidden' ?>>
                        <label for="theme_font_custom" class="settings-subLabel">Custom font name(s)</label>
                        <input type="text" id="theme_font_custom" name="theme_font_custom" class="form-control" maxlength="200"
                               placeholder="e.g. Open Sans, Arial"
                               value="<?= htmlspecialchars($settingsTheme['theme_font_custom'], ENT_QUOTES, 'UTF-8') ?>">
                        <small class="settings-hint">Up to 4 names, separated by commas; letters, numbers, spaces and hyphens only. The font is not downloaded, so it must be installed on users' devices; otherwise the next name in the list (or a standard sans-serif) is used.</small>
                    </div>
                </div>
                <div class="form-group">
                    <label for="theme_font_scale">Text Size</label>
                    <select id="theme_font_scale" name="theme_font_scale" class="form-control">
                        <?php foreach (ims_theme_font_scales() as $scaleKey => $scaleLabel): ?>
                        <option value="<?= htmlspecialchars((string)$scaleKey, ENT_QUOTES, 'UTF-8') ?>" <?= $settingsTheme['theme_font_scale'] === (string)$scaleKey ? 'selected' : '' ?>><?= htmlspecialchars($scaleLabel, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="settings-hint">Scales the whole interface for every user. Individuals can still adjust it with the accessibility button.</small>
                </div>
            </div>
            <script>
            (function () {
                var toggle = document.getElementById('theme_secondary_custom');
                var colour = document.getElementById('theme_secondary_color');
                if (toggle && colour) {
                    toggle.addEventListener('change', function () { colour.disabled = !toggle.checked; });
                }
            })();
            (function () {
                var select = document.getElementById('theme_font_family');
                var group = document.getElementById('themeFontCustomGroup');
                if (!select || !group) return;
                select.addEventListener('change', function () {
                    group.hidden = select.value !== 'custom';
                    if (!group.hidden) document.getElementById('theme_font_custom').focus();
                });
            })();
            </script>
            <label class="settings-checkbox">
                <input type="checkbox" name="theme_reset" value="1"> Reset appearance to the default theme (ignores the colour, font and size choices above)
            </label>
        </fieldset>
        
        <div class="form-row">
            <div class="form-group">
                <label for="site_phone">Organization Phone</label>
                <input type="tel" id="site_phone" name="site_phone" class="form-control" 
                       value="<?php echo htmlspecialchars($settings['site_phone'] ?? ''); ?>">
            </div>
            
            <div class="form-group">
                <label for="timezone">Timezone</label>
                <select id="timezone" name="timezone" class="form-control">
                    <option value="Africa/Kampala" <?php echo ($settings['timezone'] ?? 'Africa/Kampala') == 'Africa/Kampala' ? 'selected' : ''; ?>>Africa/Kampala (EAT)</option>
                    <option value="UTC" <?php echo ($settings['timezone'] ?? '') == 'UTC' ? 'selected' : ''; ?>>UTC</option>
                    <option value="America/New_York" <?php echo ($settings['timezone'] ?? '') == 'America/New_York' ? 'selected' : ''; ?>>America/New York (EST)</option>
                    <option value="Europe/London" <?php echo ($settings['timezone'] ?? '') == 'Europe/London' ? 'selected' : ''; ?>>Europe/London (GMT)</option>
                </select>
            </div>
        </div>
        
        <div class="form-group">
            <label for="site_address">Organization Address</label>
            <textarea id="site_address" name="site_address" class="form-control" rows="3"><?php echo htmlspecialchars($settings['site_address'] ?? ''); ?></textarea>
        </div>
        
        <div class="form-row">
            <div class="form-group">
                <label for="date_format">Date Format</label>
                <select id="date_format" name="date_format" class="form-control">
                    <option value="d M Y" <?php echo ($settings['date_format'] ?? 'd M Y') == 'd M Y' ? 'selected' : ''; ?>>01 Jan 2024</option>
                    <option value="m/d/Y" <?php echo ($settings['date_format'] ?? '') == 'm/d/Y' ? 'selected' : ''; ?>>01/31/2024</option>
                    <option value="d-m-Y" <?php echo ($settings['date_format'] ?? '') == 'd-m-Y' ? 'selected' : ''; ?>>31-01-2024</option>
                    <option value="Y-m-d" <?php echo ($settings['date_format'] ?? '') == 'Y-m-d' ? 'selected' : ''; ?>>2024-01-31</option>
                </select>
            </div>
            
            <div class="form-group">
                <label for="currency">Default Currency</label>
                <select id="currency" name="currency" class="form-control">
                    <option value="UGX" <?php echo ($settings['currency'] ?? 'UGX') == 'UGX' ? 'selected' : ''; ?>>UGX (Uganda Shillings)</option>
                    <option value="USD" <?php echo ($settings['currency'] ?? '') == 'USD' ? 'selected' : ''; ?>>USD (US Dollars)</option>
                    <option value="EUR" <?php echo ($settings['currency'] ?? '') == 'EUR' ? 'selected' : ''; ?>>EUR (Euros)</option>
                    <option value="GBP" <?php echo ($settings['currency'] ?? '') == 'GBP' ? 'selected' : ''; ?>>GBP (British Pounds)</option>
                </select>
            </div>
            
            <div class="form-group">
                <label for="usd_ugx_rate">Exchange Rate (1 USD = ? UGX)</label>
                <input type="number" id="usd_ugx_rate" name="usd_ugx_rate" class="form-control" min="1" max="100000" step="0.01"
                       value="<?php echo htmlspecialchars((string)($settings['usd_ugx_rate'] ?? '3700')); ?>">
                <small class="settings-hint">Converts UGX concept notes into USD budget lines in finance reports and approvals.</small>
            </div>

            <div class="form-group">
                <label for="items_per_page">Items Per Page</label>
                <input type="number" id="items_per_page" name="items_per_page" class="form-control" 
                       value="<?php echo intval($settings['items_per_page'] ?? 25); ?>" min="10" max="100">
            </div>
        </div>
        
        <div class="settings-actions">
            <button type="submit" name="update_settings" class="btn btn-primary">
                <i class="fas fa-save"></i> Save Settings
            </button>
        </div>
    </form>
    </div>
</div>
<?php endif; ?>

<!-- Power BI Settings -->
<?php if ($active_tab == 'powerbi'): ?>
<div class="card">
    <div class="card-header"><h3><i class="fas fa-chart-line" aria-hidden="true"></i> Power BI Integration</h3></div>
    <div class="card-body">
    
    <!--<div class="alert alert-info">
        <i class="fas fa-info-circle"></i>
        <strong>Note:</strong> Configure your Power BI workspace and report details here. You'll need to set up an Azure AD application and obtain the necessary credentials.
    </div> -->
    
    <form method="POST" action="includes/settings-process.php">
        <div class="form-group">
            <label class="settings-toggle-label">
                <input type="checkbox" name="powerbi_enabled" <?php echo ($powerbi_settings['enabled'] ?? '0') == '1' ? 'checked' : ''; ?>>
                <strong>Enable Power BI Integration</strong>
            </label>
        </div>
        
        <div class="form-group">
            <label for="embed_url">Power BI Embed URL</label>
            <input type="url" id="embed_url" name="embed_url" class="form-control" 
                   value="<?php echo htmlspecialchars($powerbi_settings['embed_url'] ?? ''); ?>"
                   placeholder="https://app.powerbi.com/reportEmbed?reportId=...">
            <small class="settings-hint">Copy the embed URL from your Power BI report's "Embed" option</small>
        </div>
        
        <div class="form-row">
            <div class="form-group">
                <label for="workspace_id">Workspace ID</label>
                <input type="text" id="workspace_id" name="workspace_id" class="form-control" 
                       value="<?php echo htmlspecialchars($powerbi_settings['workspace_id'] ?? ''); ?>">
            </div>
            
            <div class="form-group">
                <label for="report_id">Report ID</label>
                <input type="text" id="report_id" name="report_id" class="form-control" 
                       value="<?php echo htmlspecialchars($powerbi_settings['report_id'] ?? ''); ?>">
            </div>
        </div>
        
        <div class="form-group">
            <label for="client_id">Azure AD Application (Client) ID</label>
            <input type="text" id="client_id" name="client_id" class="form-control" 
                   value="<?php echo htmlspecialchars($powerbi_settings['client_id'] ?? ''); ?>">
        </div>
        
        <div class="settings-info-box">
            <h4><i class="fas fa-book"></i> Setup Instructions</h4>
            <ol>
                <li>Create a Power BI workspace</li>
                <li>Upload your reports to the workspace</li>
                <li>Register an Azure AD application</li>
                <li>Grant the app permissions to Power BI Service API</li>
                <li>Get the embed URL from your report's "Embed" option</li>
                <li>Enter the credentials above and save</li>
            </ol>
            <a href="https://docs.microsoft.com/en-us/power-bi/developer/embedded/embed-sample-for-customers" target="_blank">
                <i class="fas fa-external-link-alt"></i> View Power BI Documentation
            </a>
        </div>
        
        <div class="settings-actions">
            <button type="submit" name="update_powerbi" class="btn btn-primary">
                <i class="fas fa-save"></i> Save Power BI Settings
            </button>
        </div>
    </form>
    </div>
</div>
<?php endif; ?>

<!-- Email Settings -->
<?php if ($active_tab == 'email'): ?>
<div class="card">
    <div class="card-header"><h3><i class="fas fa-envelope" aria-hidden="true"></i> Email Configuration</h3></div>
    <div class="card-body">
    
    <!--<div class="alert alert-warning">
        <i class="fas fa-exclamation-triangle"></i>
        <strong>Optional:</strong> Configure SMTP settings to enable email notifications. If not configured, the system will work without email features.
    </div> -->
    
    <form method="POST" action="includes/settings-process.php">
        <div class="form-group">
            <label class="settings-toggle-label">
                <input type="checkbox" name="email_enabled" <?php echo ($settings['email_enabled'] ?? '0') == '1' ? 'checked' : ''; ?>>
                <strong>Enable Email Notifications</strong>
            </label>
        </div>
        
        <div class="form-row">
            <div class="form-group">
                <label for="smtp_host">SMTP Host</label>
                <input type="text" id="smtp_host" name="smtp_host" class="form-control" 
                       value="<?php echo htmlspecialchars($settings['smtp_host'] ?? ''); ?>"
                       placeholder="smtp.gmail.com">
            </div>
            
            <div class="form-group">
                <label for="smtp_port">SMTP Port</label>
                <input type="number" id="smtp_port" name="smtp_port" class="form-control" 
                       value="<?php echo intval($settings['smtp_port'] ?? 587); ?>">
            </div>
            
            <div class="form-group">
                <label for="smtp_encryption">Encryption</label>
                <select id="smtp_encryption" name="smtp_encryption" class="form-control">
                    <option value="tls" <?php echo ($settings['smtp_encryption'] ?? 'tls') == 'tls' ? 'selected' : ''; ?>>TLS</option>
                    <option value="ssl" <?php echo ($settings['smtp_encryption'] ?? '') == 'ssl' ? 'selected' : ''; ?>>SSL</option>
                    <option value="none" <?php echo ($settings['smtp_encryption'] ?? '') == 'none' ? 'selected' : ''; ?>>None</option>
                </select>
            </div>
        </div>
        
        <div class="form-row">
            <div class="form-group">
                <label for="smtp_user">SMTP Username</label>
                <input type="text" id="smtp_user" name="smtp_user" class="form-control" 
                       value="<?php echo htmlspecialchars($settings['smtp_user'] ?? ''); ?>">
            </div>
            
            <div class="form-group">
                <label for="smtp_pass">SMTP Password</label>
                <input type="password" id="smtp_pass" name="smtp_pass" class="form-control" 
                       value="" autocomplete="new-password"
                       placeholder="Enter password to change">
            </div>
        </div>
        
        <div class="form-row">
            <div class="form-group">
                <label for="from_name">From Name</label>
                <input type="text" id="from_name" name="from_name" class="form-control" 
                       value="<?php echo htmlspecialchars($settings['from_name'] ?? ims_brand_name()); ?>">
            </div>
            
            <div class="form-group">
                <label for="from_email">From Email</label>
                <input type="email" id="from_email" name="from_email" class="form-control" 
                       value="<?php echo htmlspecialchars($settings['from_email'] ?? ''); ?>">
            </div>
        </div>
        
        <div class="settings-info-box">
            <h4><i class="fas fa-lightbulb"></i> Common SMTP Settings</h4>
            <div class="settings-info-row">
                <span><strong>Gmail:</strong></span>
                <span>smtp.gmail.com, Port 587 (TLS)</span>
            </div>
            <div class="settings-info-row">
                <span><strong>Outlook/Office365:</strong></span>
                <span>smtp.office365.com, Port 587 (TLS)</span>
            </div>
            <div class="settings-info-row">
                <span><strong>Yahoo:</strong></span>
                <span>smtp.mail.yahoo.com, Port 587 (TLS)</span>
            </div>
        </div>
        
        <div class="settings-actions">
            <button type="submit" name="update_email" class="btn btn-primary">
                <i class="fas fa-save"></i> Save Email Settings
            </button>
        </div>
    </form>
    </div>
</div>
<?php endif; ?>


<!-- Google Calendar Settings -->
<?php if ($active_tab == 'google'): ?>
<div class="card">
    <div class="card-header"><h3><i class="fab fa-google" aria-hidden="true"></i> Google Calendar Integration</h3></div>
    <div class="card-body">

    <div class="stats-grid reports-stats settings-stats google-grid">
        <div class="stat-card">
            <div class="stat-icon <?= $google_calendar_enabled ? 'bg-green' : 'bg-slate' ?>"><i class="fas fa-plug" aria-hidden="true"></i></div>
            <div class="stat-info">
                <div class="stat-label">Integration</div>
                <div class="stat-value settings-stat-text">
                <?= $google_calendar_enabled ? 'Enabled' : 'Disabled' ?>
            </div>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon <?= $google_calendar_status === 'Confirmed' ? 'bg-green' : 'bg-amber' ?>"><i class="fas fa-clipboard-check" aria-hidden="true"></i></div>
            <div class="stat-info">
                <div class="stat-label">Configuration</div>
                <div class="stat-value settings-stat-text">
                <?= htmlspecialchars($google_calendar_status) ?>
            </div>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon bg-slate"><i class="fas fa-calendar" aria-hidden="true"></i></div>
            <div class="stat-info">
                <div class="stat-label">Shared Calendar</div>
                <div class="stat-value settings-stat-text">
                <?= htmlspecialchars($google_settings['google_calendar_name'] ?? ims_brand_name() . ' Events') ?>
            </div>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon <?= $google_calendar_connected ? 'bg-green' : 'bg-amber' ?>"><i class="fas fa-link" aria-hidden="true"></i></div>
            <div class="stat-info">
                <div class="stat-label">API Connection</div>
                <div class="stat-value settings-stat-text">
                <?= $google_calendar_connected ? 'Connected' : 'Not Connected' ?>
            </div>
            </div>
        </div>
    </div>

    <div class="alert alert-info">
        <i class="fas fa-circle-info"></i>

        <div>
            IMS remains the main event record. Google Calendar should carry the
            essential event details, attendee invitations, reminders and Google Meet link.
        </div>
    </div>

    <form method="POST" action="includes/settings-process.php">
        <div class="form-group">
            <label class="settings-toggle-label">
                <input
                    type="checkbox"
                    name="google_calendar_enabled"
                    <?= $google_calendar_enabled ? 'checked' : '' ?>
                >
                <strong>Enable Google Calendar Integration</strong>
            </label>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="google_client_id">OAuth Client ID</label>
                <input
                    type="text"
                    id="google_client_id"
                    name="google_client_id"
                    class="form-control"
                    value="<?= htmlspecialchars($google_settings['google_client_id'] ?? '') ?>"
                    autocomplete="off"
                >
            </div>

            <div class="form-group">
                <label for="google_client_secret">OAuth Client Secret</label>

                <div class="settings-secret-wrap">
                    <input
                        type="password"
                        id="google_client_secret"
                        name="google_client_secret"
                        class="form-control"
                        value=""
                        placeholder="<?= !empty($google_settings['google_client_secret']) ? 'Saved. Leave blank to keep current secret' : 'Enter Google Client Secret' ?>"
                        autocomplete="new-password"
                    >

                    <button
                        type="button"
                        class="settings-secret-toggle"
                        onclick="toggleSecret('google_client_secret', this)"
                        aria-label="Show or hide Google client secret"
                    >
                        <i class="fas fa-eye"></i>
                    </button>
                </div>
            </div>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="google_calendar_id">Shared Calendar ID</label>
                <input
                    type="text"
                    id="google_calendar_id"
                    name="google_calendar_id"
                    class="form-control"
                    value="<?= htmlspecialchars($google_settings['google_calendar_id'] ?? '') ?>"
                    placeholder="primary or calendar-id@group.calendar.google.com"
                >
            </div>

            <div class="form-group">
                <label for="google_calendar_name">Calendar Name</label>
                <input
                    type="text"
                    id="google_calendar_name"
                    name="google_calendar_name"
                    class="form-control"
                    value="<?= htmlspecialchars($google_settings['google_calendar_name'] ?? ims_brand_name() . ' Events') ?>"
                >
            </div>
        </div>

        <div class="form-group">
            <label for="google_redirect_uri">OAuth Redirect URI</label>
            <input
                type="url"
                id="google_redirect_uri"
                name="google_redirect_uri"
                class="form-control"
                value="<?= htmlspecialchars($google_settings['google_redirect_uri'] ?? '') ?>"
                placeholder="<?= htmlspecialchars(rtrim(defined('APP_URL') ? (string)APP_URL : '', '/') . '/includes/google-calendar-callback.php') ?>"
            >
            <small class="settings-hint">
                This must exactly match the authorised redirect URI in Google Cloud.
            </small>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="google_workspace_domain">Workspace Domain</label>
                <input
                    type="text"
                    id="google_workspace_domain"
                    name="google_workspace_domain"
                    class="form-control"
                    value="<?= htmlspecialchars($google_settings['google_workspace_domain'] ?? '') ?>"
                    placeholder="example.org"
                >
            </div>

            <div class="form-group">
                <label for="google_workspace_admin_email">Workspace Administrator Email</label>
                <input
                    type="email"
                    id="google_workspace_admin_email"
                    name="google_workspace_admin_email"
                    class="form-control"
                    value="<?= htmlspecialchars($google_settings['google_workspace_admin_email'] ?? '') ?>"
                >
            </div>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="google_impersonation_email">Calendar Owner / Impersonation Email</label>
                <input
                    type="email"
                    id="google_impersonation_email"
                    name="google_impersonation_email"
                    class="form-control"
                    value="<?= htmlspecialchars($google_settings['google_impersonation_email'] ?? '') ?>"
                >
            </div>

            <div class="form-group">
                <label for="google_calendar_timezone">Calendar Timezone</label>
                <input
                    type="text"
                    id="google_calendar_timezone"
                    name="google_calendar_timezone"
                    class="form-control"
                    value="<?= htmlspecialchars($google_settings['google_calendar_timezone'] ?? 'Africa/Kampala') ?>"
                >
            </div>
        </div>

        <div class="form-row">
            <div class="form-group">
                <?php $syncMode = $google_settings['google_calendar_sync_mode'] ?? 'two_way'; ?>

                <label for="google_calendar_sync_mode">Sync Direction</label>
                <select
                    id="google_calendar_sync_mode"
                    name="google_calendar_sync_mode"
                    class="form-control"
                >
                    <option value="ims_to_google" <?= $syncMode === 'ims_to_google' ? 'selected' : '' ?>>
                        IMS to Google Calendar
                    </option>
                    <option value="google_to_ims" <?= $syncMode === 'google_to_ims' ? 'selected' : '' ?>>
                        Google Calendar to IMS
                    </option>
                    <option value="two_way" <?= $syncMode === 'two_way' ? 'selected' : '' ?>>
                        Two-way Sync
                    </option>
                </select>
            </div>

            <div class="form-group">
                <label for="google_sync_interval_minutes">Sync Interval (minutes)</label>
                <input
                    type="number"
                    id="google_sync_interval_minutes"
                    name="google_sync_interval_minutes"
                    class="form-control"
                    min="5"
                    max="1440"
                    value="<?= (int)($google_settings['google_sync_interval_minutes'] ?? 15) ?>"
                >
            </div>
        </div>

        <div class="settings-check-grid">
            <label class="settings-check">
                <input
                    type="checkbox"
                    name="google_create_meet"
                    <?= ($google_settings['google_create_meet'] ?? '1') === '1' ? 'checked' : '' ?>
                >
                <span>
                    <strong>Create Google Meet links</strong>
                    <small>Automatically generate Meet links for online events.</small>
                </span>
            </label>

            <label class="settings-check">
                <input
                    type="checkbox"
                    name="google_send_invitations"
                    <?= ($google_settings['google_send_invitations'] ?? '1') === '1' ? 'checked' : '' ?>
                >
                <span>
                    <strong>Send attendee invitations</strong>
                    <small>Use Google Calendar invitations for internal and external attendees.</small>
                </span>
            </label>
        </div>

        <div class="settings-actions">
            <button
                type="submit"
                name="update_google_calendar"
                class="btn btn-primary"
            >
                <i class="fas fa-save"></i>
                Save Google Calendar Settings
            </button>
        </div>
    </form>

    <div class="google-connect-panel <?= $google_calendar_connected ? 'connected' : '' ?>">
        <h4>
            <i class="fab fa-google"></i>
            Google Calendar API Connection
        </h4>

        <?php if ($google_calendar_connected): ?>
            <div class="alert alert-success settings-alert-tight">
                <i class="fas fa-circle-check"></i>

                <div>
                    Google Calendar is connected. Events and Workplan Activities can now
                    synchronise with
                    <strong>
                        <?= htmlspecialchars($google_settings['google_calendar_name'] ?? ims_brand_name() . ' Events') ?>
                    </strong>.
                </div>
            </div>
        <?php else: ?>
            <div class="alert alert-warning settings-alert-tight">
                <i class="fas fa-triangle-exclamation"></i>

                <div>
                    Your Calendar configuration is saved and confirmed, but OAuth
                    authorisation has not been completed. Click
                    <strong>Connect Google Calendar</strong> once to authorise IMS.
                </div>
            </div>
        <?php endif; ?>

        <div class="google-connect-meta">
            <div>
                <span>Connection Status</span>
                <strong><?= htmlspecialchars($google_connection_status) ?></strong>
            </div>

            <div>
                <span>Connected At</span>
                <strong>
                    <?= $google_connected_at !== ''
                        ? htmlspecialchars($google_connected_at)
                        : '-' ?>
                </strong>
            </div>

            <div>
                <span>Redirect URI</span>
                <strong>
                    <?= htmlspecialchars($google_settings['google_redirect_uri'] ?? '') ?>
                </strong>
            </div>

            <div>
                <span>Shared Calendar ID</span>
                <strong>
                    <?= htmlspecialchars($google_settings['google_calendar_id'] ?? '') ?>
                </strong>
            </div>
        </div>

        <div class="settings-actions settings-actions-tight">
            <?php if ($google_calendar_connected): ?>
                <a
                    href="includes/google-calendar-disconnect.php"
                    class="btn btn-danger"
                >
                    <i class="fas fa-unlink"></i>
                    Disconnect Google Calendar
                </a>
            <?php else: ?>
                <?php if ($google_calendar_enabled && $google_calendar_status === 'Confirmed'): ?>
                    <a
                        href="includes/google-calendar-auth.php"
                        class="btn btn-primary"
                    >
                        <i class="fab fa-google"></i>
                        Connect Google Calendar
                    </a>
                <?php else: ?>
                    <button
                        type="button"
                        class="btn btn-secondary"
                        disabled
                        title="Enable and confirm the Calendar configuration first"
                    >
                        <i class="fab fa-google"></i>
                        Connect Google Calendar
                    </button>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="settings-confirm-box">
        <h4>
            <i class="fas fa-user-shield"></i>
            Administrator Confirmation
        </h4>

        <div class="settings-info-row">
            <span>Configuration Status</span>
            <strong><?= htmlspecialchars($google_calendar_status) ?></strong>
        </div>

        <div class="settings-info-row">
            <span>Confirmed By User ID</span>
            <strong>
                <?= htmlspecialchars($google_settings['google_calendar_confirmed_by'] ?? '-') ?>
            </strong>
        </div>

        <div class="settings-info-row">
            <span>Confirmed At</span>
            <strong>
                <?= htmlspecialchars($google_settings['google_calendar_confirmed_at'] ?? '-') ?>
            </strong>
        </div>

        <div class="alert alert-warning settings-alert-tight settings-alert-top">
            <i class="fas fa-triangle-exclamation"></i>
            <div>
                Confirmation verifies that the required configuration has been entered.
                Live OAuth/API authorisation should still be completed by the Google callback
                and sync service.
            </div>
        </div>

        <form method="POST" action="includes/settings-process.php">
            <div class="settings-actions settings-actions-flush">
                <button
                    type="submit"
                    name="confirm_google_calendar"
                    class="btn btn-primary"
                >
                    <i class="fas fa-check-circle"></i>
                    Confirm Google Calendar Configuration
                </button>
            </div>
        </form>
    </div>
    </div>
</div>
<?php endif; ?>


<!-- Workspace Gmail Settings -->
<?php if ($active_tab == 'workspace'): ?>
<div class="card">
    <div class="card-header"><h3><i class="fas fa-envelope-open-text" aria-hidden="true"></i> Google Workspace Gmail</h3></div>
    <div class="card-body">

    <div class="stats-grid reports-stats settings-stats">
        <div class="stat-card">
            <div class="stat-icon <?= $workspace_gmail_enabled ? 'bg-green' : 'bg-slate' ?>"><i class="fas fa-envelope" aria-hidden="true"></i></div>
            <div class="stat-info">
                <div class="stat-label">Workspace Gmail</div>
                <div class="stat-value settings-stat-text">
                <?= $workspace_gmail_enabled ? 'Enabled' : 'Disabled' ?>
            </div>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon bg-slate"><i class="fas fa-globe" aria-hidden="true"></i></div>
            <div class="stat-info">
                <div class="stat-label">Domain</div>
                <div class="stat-value settings-stat-text">
                <?= htmlspecialchars($google_settings['workspace_gmail_domain'] ?? 'Not configured') ?>
            </div>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon bg-slate"><i class="fas fa-paper-plane" aria-hidden="true"></i></div>
            <div class="stat-info">
                <div class="stat-label">Sender</div>
                <div class="stat-value settings-stat-text">
                <?= htmlspecialchars($google_settings['workspace_gmail_sender_email'] ?? 'Not configured') ?>
            </div>
            </div>
        </div>
    </div>

    <div class="alert alert-info">
        <i class="fas fa-circle-info"></i>
        <div>
            Configure the organisation Gmail account used for IMS event notifications,
            weekly digest messages and event change/cancellation alerts.
        </div>
    </div>

    <form method="POST" action="includes/settings-process.php">
        <div class="form-group">
            <label class="settings-toggle-label">
                <input
                    type="checkbox"
                    name="workspace_gmail_enabled"
                    <?= $workspace_gmail_enabled ? 'checked' : '' ?>
                >
                <strong>Enable Google Workspace Gmail</strong>
            </label>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="workspace_gmail_domain">Workspace Domain</label>
                <input
                    type="text"
                    id="workspace_gmail_domain"
                    name="workspace_gmail_domain"
                    class="form-control"
                    value="<?= htmlspecialchars($google_settings['workspace_gmail_domain'] ?? '') ?>"
                    placeholder="example.org"
                >
            </div>

            <div class="form-group">
                <label for="workspace_gmail_admin_email">Workspace Administrator Email</label>
                <input
                    type="email"
                    id="workspace_gmail_admin_email"
                    name="workspace_gmail_admin_email"
                    class="form-control"
                    value="<?= htmlspecialchars($google_settings['workspace_gmail_admin_email'] ?? '') ?>"
                >
            </div>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="workspace_gmail_sender_email">Notification Sender Email</label>
                <input
                    type="email"
                    id="workspace_gmail_sender_email"
                    name="workspace_gmail_sender_email"
                    class="form-control"
                    value="<?= htmlspecialchars($google_settings['workspace_gmail_sender_email'] ?? '') ?>"
                >
            </div>

            <div class="form-group">
                <label for="workspace_gmail_sender_name">Notification Sender Name</label>
                <input
                    type="text"
                    id="workspace_gmail_sender_name"
                    name="workspace_gmail_sender_name"
                    class="form-control"
                    value="<?= htmlspecialchars($google_settings['workspace_gmail_sender_name'] ?? ims_brand_name()) ?>"
                >
            </div>
        </div>

        <div class="settings-check-grid">
            <label class="settings-check">
                <input
                    type="checkbox"
                    name="workspace_gmail_use_for_notifications"
                    <?= ($google_settings['workspace_gmail_use_for_notifications'] ?? '1') === '1' ? 'checked' : '' ?>
                >
                <span>
                    <strong>Use Gmail for IMS notifications</strong>
                    <small>Use the Workspace sender for event workflow notifications.</small>
                </span>
            </label>

            <label class="settings-check">
                <input
                    type="checkbox"
                    name="workspace_gmail_monday_digest_enabled"
                    <?= ($google_settings['workspace_gmail_monday_digest_enabled'] ?? '1') === '1' ? 'checked' : '' ?>
                >
                <span>
                    <strong>Monday events digest</strong>
                    <small>Send the organisation-wide weekly events summary.</small>
                </span>
            </label>

            <label class="settings-check">
                <input
                    type="checkbox"
                    name="workspace_gmail_public_event_alerts"
                    <?= ($google_settings['workspace_gmail_public_event_alerts'] ?? '1') === '1' ? 'checked' : '' ?>
                >
                <span>
                    <strong>Public event alerts</strong>
                    <small>Notify Communications when a public-facing event is created.</small>
                </span>
            </label>

            <label class="settings-check">
                <input
                    type="checkbox"
                    name="workspace_gmail_change_alerts"
                    <?= ($google_settings['workspace_gmail_change_alerts'] ?? '1') === '1' ? 'checked' : '' ?>
                >
                <span>
                    <strong>Event change alerts</strong>
                    <small>Notify listed attendees when an event changes or is cancelled.</small>
                </span>
            </label>
        </div>

        <div class="settings-actions">
            <button
                type="submit"
                name="update_google_workspace"
                class="btn btn-primary"
            >
                <i class="fas fa-save"></i>
                Save Workspace Gmail Settings
            </button>
        </div>
    </form>
    </div>
</div>
<?php endif; ?>


<!-- Backup & Restore -->
<?php if ($active_tab == 'backup'): ?>
<div class="card">
    <div class="card-header"><h3><i class="fas fa-database" aria-hidden="true"></i> Backup & Google Storage</h3></div>
    <div class="card-body">

    <div class="stats-grid reports-stats settings-stats">
        <div class="stat-card">
            <div class="stat-icon <?= $backup_auto_enabled ? 'bg-green' : 'bg-slate' ?>"><i class="fas fa-rotate" aria-hidden="true"></i></div>
            <div class="stat-info">
                <div class="stat-label">Automatic Backup</div>
                <div class="stat-value settings-stat-text">
                <?= $backup_auto_enabled ? 'Enabled' : 'Disabled' ?>
            </div>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon bg-slate"><i class="fas fa-clock" aria-hidden="true"></i></div>
            <div class="stat-info">
                <div class="stat-label">Backup Period</div>
                <div class="stat-value settings-stat-text">
                <?= htmlspecialchars(ucfirst($backup_frequency)) ?>
            </div>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon <?= stripos($backup_last_run_status, 'success') !== false ? 'bg-green' : 'bg-amber' ?>"><i class="fas fa-clock-rotate-left" aria-hidden="true"></i></div>
            <div class="stat-info">
                <div class="stat-label">Last Backup</div>
                <div class="stat-value settings-stat-small">
                <?= htmlspecialchars($backup_last_run_at) ?>
            </div>
            </div>
        </div>
    </div>

    <div class="alert alert-info">
        <i class="fas fa-circle-info"></i>
        <div>
            Database backups are compressed (<strong>.sql.gz</strong>), and encrypted
            (<strong>.sql.gz.enc</strong>) once a backup passphrase is saved.
            The administrator can keep them locally, upload them to Google Drive,
            or store them in both locations.
        </div>
    </div>

    <form method="POST" action="includes/settings-process.php">
        <div class="backup-grid">
            <div class="backup-stack">
            <div class="backup-card">
                <h4>
                    <i class="fas fa-clock"></i>
                    Automatic Backup Period
                </h4>

                <div class="form-group">
                    <label class="settings-toggle-label">
                        <input
                            type="checkbox"
                            name="backup_auto_enabled"
                            <?= $backup_auto_enabled ? 'checked' : '' ?>
                        >
                        <strong>Enable automatic backups</strong>
                    </label>
                </div>

                <div class="form-group">
                    <label for="backup_frequency">Backup Frequency</label>

                    <select
                        id="backup_frequency"
                        name="backup_frequency"
                        class="form-control"
                        onchange="updateBackupPeriodFields()"
                    >
                        <option value="hourly" <?= $backup_frequency === 'hourly' ? 'selected' : '' ?>>Hourly</option>
                        <option value="daily" <?= $backup_frequency === 'daily' ? 'selected' : '' ?>>Daily</option>
                        <option value="weekly" <?= $backup_frequency === 'weekly' ? 'selected' : '' ?>>Weekly</option>
                        <option value="monthly" <?= $backup_frequency === 'monthly' ? 'selected' : '' ?>>Monthly</option>
                    </select>
                </div>

                <div
                    class="form-group"
                    id="backupTimeGroup"
                >
                    <label for="backup_time">Backup Time</label>

                    <input
                        type="time"
                        id="backup_time"
                        name="backup_time"
                        class="form-control"
                        value="<?= htmlspecialchars($backup_settings['backup_time'] ?? '02:00') ?>"
                    >
                </div>

                <div
                    class="form-group"
                    id="backupWeekdayGroup"
                    style="display:none;"
                >
                    <label for="backup_weekday">Day of Week</label>

                    <?php $backupWeekday = (int)($backup_settings['backup_weekday'] ?? 1); ?>

                    <select
                        id="backup_weekday"
                        name="backup_weekday"
                        class="form-control"
                    >
                        <option value="1" <?= $backupWeekday === 1 ? 'selected' : '' ?>>Monday</option>
                        <option value="2" <?= $backupWeekday === 2 ? 'selected' : '' ?>>Tuesday</option>
                        <option value="3" <?= $backupWeekday === 3 ? 'selected' : '' ?>>Wednesday</option>
                        <option value="4" <?= $backupWeekday === 4 ? 'selected' : '' ?>>Thursday</option>
                        <option value="5" <?= $backupWeekday === 5 ? 'selected' : '' ?>>Friday</option>
                        <option value="6" <?= $backupWeekday === 6 ? 'selected' : '' ?>>Saturday</option>
                        <option value="7" <?= $backupWeekday === 7 ? 'selected' : '' ?>>Sunday</option>
                    </select>
                </div>

                <div
                    class="form-group"
                    id="backupMonthDayGroup"
                    style="display:none;"
                >
                    <label for="backup_month_day">Day of Month</label>

                    <input
                        type="number"
                        id="backup_month_day"
                        name="backup_month_day"
                        class="form-control"
                        min="1"
                        max="28"
                        value="<?= (int)($backup_settings['backup_month_day'] ?? 1) ?>"
                    >
                </div>

                <div class="form-group">
                    <label for="backup_retention_count">
                        Keep Recent Local Backups
                    </label>

                    <input
                        type="number"
                        id="backup_retention_count"
                        name="backup_retention_count"
                        class="form-control"
                        min="1"
                        max="365"
                        value="<?= (int)($backup_settings['backup_retention_count'] ?? 14) ?>"
                    >

                    <small class="settings-hint">
                        Older local backup files are automatically removed.
                    </small>
                </div>
            </div>

            <div class="backup-card">
                <h4><i class="fas fa-lock" aria-hidden="true"></i> Encrypt Database Backups</h4>
                <?php $backup_encrypted = !empty($backup_settings['backup_encryption_passphrase']); ?>
                <?php if (!$backup_encrypted): ?>
                    <div class="alert alert-warning settings-alert-flush" data-persist>
                        <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
                        <div>Database backups are not encrypted. Anyone who gets a backup file can read every record in the IMS.</div>
                    </div>
                <?php endif; ?>
                <div class="form-group">
                    <label for="backup_passphrase"><?= $backup_encrypted ? 'New backup passphrase' : 'Backup passphrase' ?></label>
                    <input type="password" id="backup_passphrase" name="backup_passphrase" class="form-control" autocomplete="new-password" minlength="14" maxlength="200"
                           placeholder="<?= $backup_encrypted ? 'Saved. Leave blank to keep it' : 'At least 14 characters' ?>">
                </div>
                <div class="form-group">
                    <label for="backup_passphrase_again">Type it again</label>
                    <input type="password" id="backup_passphrase_again" name="backup_passphrase_again" class="form-control" autocomplete="new-password" maxlength="200">
                </div>
                <small class="settings-hint">
                    <strong>Keep the passphrase somewhere outside the IMS</strong>, such as a password manager two people can open.
                    Without it an encrypted backup cannot be opened by anyone. After a change, older backups still need the older passphrase.
                </small>
            </div>
            </div>

            <div class="backup-card">
                <h4>
                    <i class="fas fa-hard-drive"></i>
                    Backup Storage
                </h4>

                <div class="backup-storage-options">
                    <label class="backup-storage-option">
                        <input
                            type="radio"
                            name="backup_storage_destination"
                            value="local"
                            <?= $backup_storage_destination === 'local' ? 'checked' : '' ?>
                            onchange="toggleGoogleBackupConfig()"
                        >
                        <span>
                            <strong>Local Server</strong>
                            <small>Keep backups in IMS exports folder.</small>
                        </span>
                    </label>

                    <label class="backup-storage-option">
                        <input
                            type="radio"
                            name="backup_storage_destination"
                            value="google_drive"
                            <?= $backup_storage_destination === 'google_drive' ? 'checked' : '' ?>
                            onchange="toggleGoogleBackupConfig()"
                        >
                        <span>
                            <strong>Google Drive</strong>
                            <small>Upload backups to Drive and remove local copy.</small>
                        </span>
                    </label>

                    <label class="backup-storage-option">
                        <input
                            type="radio"
                            name="backup_storage_destination"
                            value="both"
                            <?= $backup_storage_destination === 'both' ? 'checked' : '' ?>
                            onchange="toggleGoogleBackupConfig()"
                        >
                        <span>
                            <strong>Both</strong>
                            <small>Keep a local copy and upload to Google Drive.</small>
                        </span>
                    </label>
                </div>

                <div
                    class="backup-google-box"
                    id="googleBackupConfig"
                >
                    <h4>
                        <i class="fab fa-google-drive"></i>
                        Google Drive Configuration
                    </h4>

                    <div class="form-group">
                        <label for="backup_google_drive_folder_id">
                            Drive Folder ID (administrators only)
                        </label>

                        <input
                            type="text"
                            id="backup_google_drive_folder_id"
                            name="backup_google_drive_folder_id"
                            class="form-control"
                            value="<?= htmlspecialchars($backup_settings['backup_google_drive_folder_id'] ?? '') ?>"
                            placeholder="1AbCdEfGh..."
                        >

                        <small class="settings-hint">
                            Paste the folder link or ID. Holds the database backups and all uploaded files, so share it only
                            with the service account below and one or two administrators.
                        </small>
                    </div>

                    <div class="form-group">
                        <label for="backup_google_shared_drive_id">
                            Shared Drive ID
                        </label>

                        <input
                            type="text"
                            id="backup_google_shared_drive_id"
                            name="backup_google_shared_drive_id"
                            class="form-control"
                            value="<?= htmlspecialchars($backup_settings['backup_google_shared_drive_id'] ?? '') ?>"
                            placeholder="Optional"
                        >
                    </div>

                    <div class="form-group">
                        <label for="backup_google_service_account_email">
                            Service Account Email
                        </label>

                        <input
                            type="email"
                            id="backup_google_service_account_email"
                            name="backup_google_service_account_email"
                            class="form-control"
                            value="<?= htmlspecialchars($backup_settings['backup_google_service_account_email'] ?? '') ?>"
                            placeholder="ims-backup@project.iam.gserviceaccount.com"
                        >
                    </div>

                    <div class="form-group">
                        <label for="backup_google_service_account_json">
                            Service Account JSON
                        </label>

                        <textarea
                            id="backup_google_service_account_json"
                            name="backup_google_service_account_json"
                            class="form-control backup-secret-area"
                            rows="7"
                            placeholder="<?= !empty($backup_settings['backup_google_service_account_json']) ? 'Service account JSON saved. Leave blank to keep it' : 'Paste Google service account JSON here' ?>"
                        ></textarea>

                        <small class="settings-hint">
                            For security, the saved JSON is not displayed again.
                        </small>
                    </div>
                </div>
            </div>
        </div>

        <div class="settings-actions">
            <button
                type="submit"
                name="update_backup_settings"
                class="btn btn-primary"
            >
                <i class="fas fa-save"></i>
                Save Backup Settings
            </button>
        </div>
    </form>

    <div class="backup-grid backup-grid-spaced">
        <div class="backup-card">
            <h4>
                <i class="fas fa-database"></i>
                Database Information
            </h4>

            <div class="settings-info-row">
                <span>Database Size</span>
                <strong><?= htmlspecialchars((string)$db_size) ?> MB</strong>
            </div>

            <div class="settings-info-row">
                <span>Users</span>
                <strong><?= (int)$counts['users'] ?></strong>
            </div>

            <div class="settings-info-row">
                <span>Projects</span>
                <strong><?= (int)$counts['projects'] ?></strong>
            </div>

            <div class="settings-info-row">
                <span>Documents</span>
                <strong><?= (int)$counts['documents'] ?></strong>
            </div>

            <div class="settings-info-row">
                <span>Last Backup Status</span>
                <strong><?= htmlspecialchars($backup_last_run_status) ?></strong>
            </div>
        </div>

        <div class="backup-card">
            <h4>
                <i class="fas fa-bolt"></i>
                Backup Now
            </h4>

            <p>
                Create a compressed backup immediately using the storage
                destination configured above.
            </p>

            <form
                method="POST"
                action="includes/settings-process.php"
            >
                <button
                    type="submit"
                    name="create_backup"
                    class="btn btn-primary backup-full-btn"
                >
                    <i class="fas fa-cloud-arrow-up"></i>
                    Create Backup Now
                </button>
            </form>

            <div class="alert alert-warning settings-alert-flush">
                <i class="fas fa-terminal"></i>
                <div>
                    Configure cPanel cron to run:
                    <br>
                    <code class="backup-cron">
                        */15 * * * * php <?= htmlspecialchars(__DIR__) ?>/includes/backup-runner.php
                    </code>
                    <br>
                    The runner checks the period selected above and only creates
                    a backup when it is due.
                </div>
            </div>
        </div>
    </div>

    <?php
    require_once __DIR__ . '/includes/documents-drive-backup.php';
    $drive_docs = ['total' => 0, 'copied' => 0, 'waiting' => 0, 'failed' => []];
    try {
        $drive_docs = ddb_status($conn);
    } catch (Throwable $e) {
        error_log('Documents backup status: ' . $e->getMessage());
    }
    ?>
    <h4 class="backup-list-title" id="documentsBackup">
        <i class="fab fa-google-drive" aria-hidden="true"></i>
        Documents Library to Google Drive
    </h4>
    <div class="backup-grid">
        <div class="backup-card">
            <p>
                Copies every file in Documents to a folder called "IMS Documents", with the same folders and names, so staff can open them while the IMS is down.
                It only goes one way: nothing done in Google Drive changes the IMS, and deleting a document here leaves its copy in Drive.
            </p>
            <form method="POST" action="includes/settings-process.php">
                <div class="form-group">
                    <label class="settings-toggle-label">
                        <input type="checkbox" name="backup_documents_enabled" <?= ($backup_settings['backup_documents_enabled'] ?? '0') === '1' ? 'checked' : '' ?>>
                        <strong>Back up documents automatically</strong>
                    </label>
                    <small class="settings-help">New and changed files are copied each time the backup task runs (see Backup Now). Uses the service account saved above.</small>
                </div>
                <div class="form-group">
                    <label for="backup_documents_folder_id">Documents Drive folder</label>
                    <input type="text" id="backup_documents_folder_id" name="backup_documents_folder_id" class="form-control"
                           value="<?= htmlspecialchars($backup_settings['backup_documents_folder_id'] ?? '') ?>" placeholder="Paste the folder link or ID">
                    <small class="settings-hint">
                        Use a separate Shared Drive with the service account as Content manager and staff as Viewers.
                        Changing the folder copies everything again to the new one; the old copies stay where they are.
                    </small>
                </div>
                <div class="settings-actions">
                    <button type="submit" name="documents_drive" value="save" class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Save</button>
                    <button type="submit" name="documents_drive" value="test" class="btn btn-secondary"><i class="fas fa-plug" aria-hidden="true"></i> Test connection</button>
                </div>
            </form>
            <div class="alert alert-warning settings-alert-flush" data-persist>
                <i class="fas fa-user-shield" aria-hidden="true"></i>
                <?php if (trim($backup_settings['backup_documents_folder_id'] ?? '') === ''): ?>
                    <div>Documents go to the same folder as the database backups. Do not share it with staff: set a separate documents folder first.</div>
                <?php else: ?>
                    <div>Document permissions do not carry over: anyone who can open the documents folder can read every file in it, including restricted ones.</div>
                <?php endif; ?>
            </div>
        </div>
        <div class="backup-card">
            <div class="settings-info-row"><span>Documents</span><strong><?= (int)$drive_docs['total'] ?></strong></div>
            <div class="settings-info-row"><span>In Google Drive</span><strong><?= (int)$drive_docs['copied'] ?></strong></div>
            <div class="settings-info-row"><span>Still to copy</span><strong><?= (int)$drive_docs['waiting'] ?></strong></div>
            <div class="settings-info-row"><span>Last run</span><strong><?= htmlspecialchars($backup_settings['backup_documents_last_run_at'] ?? 'Never') ?></strong></div>
            <?php if (!empty($backup_settings['backup_documents_last_status'])): ?>
                <p><?= htmlspecialchars($backup_settings['backup_documents_last_status']) ?></p>
            <?php endif; ?>
            <?php if ($drive_docs['failed']): ?>
                <details>
                    <summary><?= count($drive_docs['failed']) ?> could not be copied</summary>
                    <ul>
                        <?php foreach (array_slice($drive_docs['failed'], 0, 20) as $failed): ?>
                            <li><strong><?= htmlspecialchars($failed['name'], ENT_QUOTES | ENT_SUBSTITUTE) ?></strong>: <?= htmlspecialchars($failed['error'], ENT_QUOTES | ENT_SUBSTITUTE) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            <?php endif; ?>
            <form method="POST" action="includes/settings-process.php">
                <button type="submit" name="documents_drive" value="run" class="btn btn-primary backup-full-btn"><i class="fas fa-cloud-arrow-up" aria-hidden="true"></i> Back Up Documents Now</button>
            </form>
        </div>
    </div>

    <?php
    require_once __DIR__ . '/includes/files-drive-backup.php';
    $drive_files = ['copied' => 0, 'failed' => []];
    try {
        $drive_files = fdb_status($conn);
    } catch (Throwable $e) {
        error_log('Uploaded files backup status: ' . $e->getMessage());
    }
    ?>
    <h4 class="backup-list-title" id="filesBackup">
        <i class="fas fa-folder-tree" aria-hidden="true"></i>
        All Uploaded Files to Google Drive
    </h4>
    <div class="backup-grid">
        <div class="backup-card">
            <p>
                Copies every uploaded file (voucher attachments, receipts, applications, signed and HR files, documents) to a folder called "IMS Files",
                in the administrators only folder above. Together with a database backup, this is what is needed to rebuild the IMS.
            </p>
            <form method="POST" action="includes/settings-process.php">
                <div class="form-group">
                    <label class="settings-toggle-label">
                        <input type="checkbox" name="backup_files_enabled" <?= ($backup_settings['backup_files_enabled'] ?? '0') === '1' ? 'checked' : '' ?>>
                        <strong>Back up uploaded files automatically</strong>
                    </label>
                    <small class="settings-help">New and changed files are copied each time the backup task runs. Files deleted in the IMS stay in Google Drive.</small>
                </div>
                <div class="settings-actions">
                    <button type="submit" name="files_drive" value="save" class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Save</button>
                </div>
            </form>
            <div class="alert alert-warning settings-alert-flush" data-persist>
                <i class="fas fa-user-shield" aria-hidden="true"></i>
                <div>These files are not encrypted and include IDs, CVs and contracts. Never share this folder with all staff.</div>
            </div>
        </div>
        <div class="backup-card">
            <div class="settings-info-row"><span>Files in Google Drive</span><strong><?= number_format((int)$drive_files['copied']) ?></strong></div>
            <div class="settings-info-row"><span>Last run</span><strong><?= htmlspecialchars($backup_settings['backup_files_last_run_at'] ?? 'Never') ?></strong></div>
            <?php if (!empty($backup_settings['backup_files_last_status'])): ?>
                <p><?= htmlspecialchars($backup_settings['backup_files_last_status']) ?></p>
            <?php endif; ?>
            <?php if ($drive_files['failed']): ?>
                <details>
                    <summary><?= count($drive_files['failed']) ?> could not be copied</summary>
                    <ul>
                        <?php foreach (array_slice($drive_files['failed'], 0, 20) as $failed): ?>
                            <li><strong><?= htmlspecialchars($failed['name'], ENT_QUOTES | ENT_SUBSTITUTE) ?></strong>: <?= htmlspecialchars($failed['error'], ENT_QUOTES | ENT_SUBSTITUTE) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            <?php endif; ?>
            <form method="POST" action="includes/settings-process.php">
                <button type="submit" name="files_drive" value="run" class="btn btn-primary backup-full-btn"><i class="fas fa-cloud-arrow-up" aria-hidden="true"></i> Back Up Files Now</button>
            </form>
        </div>
    </div>

    <h4 class="backup-list-title">
        <i class="fas fa-history"></i>
        Recent Local Backups
    </h4>

    <?php if (empty($backups)): ?>
        <div class="empty-state">
            <i class="fas fa-box-archive" aria-hidden="true"></i>
            <p>No local backups found yet.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Backup File</th>
                        <th>Size</th>
                        <th>Created</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>
                    <?php foreach ($backups as $backup): ?>
                        <tr>
                            <td>
                                <i class="fas fa-file-archive"></i>
                                <strong><?= htmlspecialchars($backup['filename']) ?></strong>
                            </td>

                            <td>
                                <?= number_format($backup['size'] / 1024 / 1024, 2) ?> MB
                            </td>

                            <td>
                                <?= htmlspecialchars($backup['date']) ?>
                            </td>

                            <td>
                                <a
                                    href="download-export.php?file=<?= rawurlencode($backup['filename']) ?>"
                                    class="btn btn-info btn-sm"
                                    download
                                >
                                    <i class="fas fa-download"></i>
                                    Download
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <div class="settings-info-box settings-space-top">
        <h4>
            <i class="fas fa-redo"></i>
            Restore
        </h4>

        <p>
            Download the required backup. If its name ends in <strong>.enc</strong>, open it first with the backup passphrase, on any
            computer with OpenSSL (Git Bash on Windows has it):
        </p>
        <code class="backup-cron">openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -md sha256 -in BACKUP.sql.gz.enc -out BACKUP.sql.gz</code>
        <p>
            Then decompress the <strong>.sql.gz</strong> file, import the SQL file through phpMyAdmin or the MySQL command line,
            and put the "IMS Files" folders back in the same places on the server. Keep a copy of the server's
            <strong>.env</strong> file with the passphrase: it is not in any backup, and saved keys cannot be read without it.
        </p>
    </div>
    </div>
</div>
<?php endif; ?>

<!-- System Information -->
<?php if ($active_tab == 'mobile' && ims_is_super_admin()):
    $mobile_app = ims_mobile_app_settings($conn); ?>
<div class="card">
    <div class="card-header"><h3><i class="fas fa-mobile-screen-button" aria-hidden="true"></i> Mobile App</h3></div>
    <div class="card-body">
    <p class="settings-hint">Settings for the Android/iPhone app. Only Super Admins can see and change them.</p>

    <form method="POST" action="includes/settings-process.php">
        <div class="form-group">
            <label for="app_api_url">App API URL</label>
            <input type="url" id="app_api_url" name="app_api_url" class="form-control" inputmode="url"
                   value="<?php echo htmlspecialchars($mobile_app['api_url_set'] ? $mobile_app['api_url'] : ''); ?>"
                   placeholder="<?php echo htmlspecialchars($mobile_app['api_url'] !== '' ? $mobile_app['api_url'] : 'https://ims.example.org'); ?>">
            <small class="settings-hint">
                The server the app signs in to and loads pages from: <code>https://</code> and the address only, no path.
                Installed apps pick up a change the next time they open, but only once the new address answers
                <code>/app-config</code>, so move the site there first. Leave blank to use this site's address
                (<?php echo htmlspecialchars($mobile_app['api_url'] !== '' && !$mobile_app['api_url_set'] ? $mobile_app['api_url'] : 'APP_URL'); ?>).
            </small>
        </div>

        <div class="form-group">
            <label for="app_android_package">Android package name</label>
            <input type="text" id="app_android_package" name="app_android_package" class="form-control"
                   autocapitalize="off" spellcheck="false" pattern="[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+"
                   value="<?php echo htmlspecialchars($mobile_app['package_set'] ? $mobile_app['package'] : ''); ?>"
                   placeholder="<?php echo htmlspecialchars(IMS_APP_DEFAULT_PACKAGE); ?>">
            <small class="settings-hint">
                The app's ID on Google Play, for example <code>org.example.ims</code>. Used for the Play Store link and so
                browsers know the website has an app. It must match the ID the app was built with
                (<code>applicationId</code> in <code>mobile/android/app/build.gradle.kts</code>); changing it here does not
                rename an app that is already built. Leave blank for <code><?php echo htmlspecialchars(IMS_APP_DEFAULT_PACKAGE); ?></code>.
            </small>
        </div>

        <div class="form-group">
            <label for="app_play_store_url">Play Store link</label>
            <input type="url" id="app_play_store_url" name="app_play_store_url" class="form-control" inputmode="url"
                   autocapitalize="off" spellcheck="false"
                   value="<?php echo htmlspecialchars($mobile_app['play_url_set'] ? $mobile_app['play_url'] : ''); ?>"
                   placeholder="https://play.google.com/store/apps/details?id=<?php echo htmlspecialchars($mobile_app['package']); ?>">
            <small class="settings-hint">
                The app's page on Google Play, from the Play Console once the app is published. When set, people see a
                "Get the app" link on My Profile &gt; Fingerprint, and phones are told the app exists. Leave blank until the
                app is published; the link is then built from the package name.
                Current link: <a href="<?php echo htmlspecialchars($mobile_app['play_url']); ?>" target="_blank" rel="noopener"><?php echo htmlspecialchars($mobile_app['play_url']); ?></a>
                | What the app reads: <a href="app-config" target="_blank" rel="noopener">/app-config</a>
            </small>
        </div>

        <div class="settings-actions">
            <button type="submit" name="update_mobile_app" class="btn btn-primary">
                <i class="fas fa-save" aria-hidden="true"></i> Save Mobile App Settings
            </button>
        </div>
    </form>
    </div>
</div>

<?php require_once __DIR__ . '/includes/app-review-login.php';
    $review = arl_settings($conn);
    $review_user = null;
    if ($review['user_id'] > 0) {
        $stmt = $conn->prepare('SELECT username FROM users WHERE user_id = ?');
        $stmt->bind_param('i', $review['user_id']);
        $stmt->execute();
        $review_user = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
    $review_works = arl_hash_for($conn, $review['user_id']) !== ''; ?>
<div class="card">
    <div class="card-header"><h3><i class="fas fa-user-check" aria-hidden="true"></i> App Review Sign-in</h3></div>
    <div class="card-body">
    <p class="settings-hint">
        <?php if ($review_works): ?><span class="badge badge-success">On</span>
        <?php elseif ($review['enabled']): ?><span class="badge badge-warning">Not working</span> The account is closed or its role is no longer allowed.
        <?php else: ?><span class="badge badge-secondary">Off</span><?php endif; ?>
        Google's reviewers cannot read the sign-in code we email. This lets <strong>one demo account</strong> use a fixed code instead; its password is still needed.
        Create a new account with sample data only, never a real person's. Applicant or Member is safest, because Staff can see internal pages.
    </p>
    <form method="POST" action="includes/settings-process.php" autocomplete="off">
        <?php echo csrf_field(); ?>
        <div class="form-group">
            <label><input type="checkbox" name="app_review_enabled" value="1" <?php echo $review['enabled'] ? 'checked' : ''; ?>> Allow a fixed code for the demo account</label>
        </div>
        <div class="form-group">
            <label for="app_review_username">Demo account username</label>
            <input type="text" id="app_review_username" name="app_review_username" class="form-control" autocapitalize="off" spellcheck="false"
                   value="<?php echo htmlspecialchars((string)($review_user['username'] ?? '')); ?>">
            <small class="settings-hint">Role must be <?php echo implode(', ', ARL_ROLES); ?>.</small>
        </div>
        <div class="form-group">
            <label for="app_review_code">Fixed code (6 digits)</label>
            <input type="text" id="app_review_code" name="app_review_code" class="form-control" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" autocomplete="off"
                   placeholder="<?php echo $review['hash'] !== '' ? 'Saved. Leave blank to keep it' : ''; ?>">
            <small class="settings-hint">Write it down for the Play Console: it is stored scrambled and cannot be shown again. Turning this off deletes the code.</small>
        </div>
        <div class="settings-actions">
            <button type="submit" name="update_app_review" class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Save App Review Sign-in</button>
        </div>
    </form>
    </div>
</div>
<?php endif; ?>

<!-- Privacy policy, terms of service + account deletion requests (includes/account-privacy.php) -->
<?php if ($active_tab == 'quickbooks'):
    require_once __DIR__ . '/includes/quickbooks.php';
    $qbo_connected = qbo_realm($conn) !== '';
    $qbo_mode = qbo_setting($conn, 'environment', 'sandbox');
    $qbo_expires = (int)qbo_setting($conn, 'refresh_expires', '0');
    $qbo_h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
<div class="card">
    <div class="card-header"><h3><i class="fas fa-file-invoice-dollar" aria-hidden="true"></i> QuickBooks Online</h3>
        <span class="badge badge-<?= $qbo_connected ? 'success' : 'secondary' ?>"><?= $qbo_connected ? 'Connected' : 'Not connected' ?></span></div>
    <div class="card-body">
    <p class="settings-hint">
        Lets Finance send approved payment vouchers to QuickBooks as unpaid bills, from the <a href="quickbooks">QuickBooks page</a>.
        The IMS never makes payments there, and never changes or deletes anything.
    </p>
    <?php if (qbo_setting($conn, 'problem') !== ''): ?>
        <div class="alert alert-danger" data-persist><i class="fas fa-triangle-exclamation" aria-hidden="true"></i><div><?= $qbo_h(qbo_setting($conn, 'problem')) ?></div></div>
    <?php endif; ?>

    <?php if ($qbo_connected): ?>
        <div class="settings-info-row"><span>Company</span><strong><?= $qbo_h(qbo_setting($conn, 'company_name')) ?><?= $qbo_mode === 'production' ? '' : ' (practice company)' ?></strong></div>
        <div class="settings-info-row"><span>Home currency</span><strong><?= $qbo_h(qbo_setting($conn, 'home_currency')) ?>, multicurrency <?= qbo_setting($conn, 'multicurrency') === '1' ? 'on' : 'off' ?></strong></div>
        <div class="settings-info-row"><span>Connected on</span><strong><?= $qbo_h(qbo_setting($conn, 'connected_at')) ?></strong></div>
        <?php if ($qbo_expires > 0): ?>
            <div class="settings-info-row"><span>Connect again if it is not used before</span><strong><?= date('Y-m-d', $qbo_expires) ?></strong></div>
        <?php endif; ?>
    <?php endif; ?>

    <form method="POST" action="includes/settings-process.php" class="settings-space-top">
        <div class="form-group">
            <label for="qbo_redirect">Redirect URI</label>
            <input type="text" id="qbo_redirect" class="form-control" readonly value="<?= $qbo_h(qbo_redirect_uri()) ?>">
            <small class="settings-hint">Add this address to the app at developer.intuit.com, under Keys and credentials.</small>
        </div>
        <div class="form-group">
            <label for="qbo_environment">Company type</label>
            <select id="qbo_environment" name="qbo_environment" class="form-control">
                <option value="sandbox" <?= $qbo_mode === 'sandbox' ? 'selected' : '' ?>>Practice company (development keys)</option>
                <option value="production" <?= $qbo_mode === 'production' ? 'selected' : '' ?>>Real company (production keys)</option>
            </select>
            <small class="settings-hint">Start with the practice company. What is sent there is kept apart from the real one.</small>
        </div>
        <div class="form-group">
            <label for="qbo_client_id">Client ID</label>
            <input type="text" id="qbo_client_id" name="qbo_client_id" class="form-control" autocomplete="off" spellcheck="false" required value="<?= $qbo_h(qbo_setting($conn, 'client_id')) ?>">
        </div>
        <div class="form-group">
            <label for="qbo_client_secret">Client Secret</label>
            <input type="password" id="qbo_client_secret" name="qbo_client_secret" class="form-control" autocomplete="new-password"
                   placeholder="<?= qbo_setting($conn, 'client_secret') !== '' ? 'Saved. Leave blank to keep it' : '' ?>">
            <small class="settings-hint">Stored encrypted and never shown again.</small>
        </div>
        <div class="settings-actions">
            <button type="submit" name="quickbooks" value="save" class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Save</button>
            <?php if (qbo_setting($conn, 'client_secret') !== ''): ?>
                <a href="quickbooks-callback?start=1" class="btn btn-secondary"><i class="fas fa-plug" aria-hidden="true"></i> <?= $qbo_connected ? 'Connect again' : 'Connect to QuickBooks' ?></a>
            <?php endif; ?>
        </div>
    </form>
    <?php if ($qbo_connected): ?>
        <form method="POST" action="includes/settings-process.php" class="settings-space-top">
            <button type="submit" name="quickbooks" value="disconnect" class="btn btn-danger"><i class="fas fa-link-slash" aria-hidden="true"></i> Disconnect</button>
        </form>
    <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php if ($active_tab == 'privacy'):
    require_once __DIR__ . '/includes/account-privacy.php';
    $unsaved = is_array($_SESSION['policy_draft'] ?? null) ? $_SESSION['policy_draft'] : []; // refused text, so nothing typed is lost
    unset($_SESSION['policy_draft']);
    foreach (APV_PAGES as $page_key => [$page_name, $page_url]):
        $policy = apv_page($conn, $page_key);
        $policy['body'] = (string)($unsaved[$page_key] ?? $policy['body']); ?>
<div class="card">
    <div class="card-header"><h3><i class="fas <?php echo $page_key === 'privacy_policy' ? 'fa-user-shield' : 'fa-file-contract'; ?>" aria-hidden="true"></i> <?php echo $page_name; ?></h3></div>
    <div class="card-body">
    <p class="settings-hint">
        <?php if ($policy['published']): ?>
            <span class="badge badge-success">Published</span> Last updated <?php echo date('d M Y H:i', strtotime($policy['updated_at'])); ?>.
        <?php else: ?>
            <span class="badge badge-warning">Draft</span> Only administrators can see it. Check every statement and fill in the parts in [brackets] before publishing.
        <?php endif; ?>
        <a href="<?php echo $page_url; ?>" target="_blank" rel="noopener">View the page</a>
    </p>
    <form method="POST" action="includes/settings-process.php">
        <?php echo csrf_field(); ?>
        <div class="form-group">
            <input type="hidden" name="page_key" value="<?php echo $page_key; ?>">
            <label for="body_<?php echo $page_key; ?>">Text</label>
            <textarea id="body_<?php echo $page_key; ?>" name="policy_body" class="form-control" rows="24" maxlength="<?php echo APV_MAX_POLICY; ?>" required><?php echo htmlspecialchars($policy['body']); ?></textarea>
            <small class="settings-hint">Start a line with <code>##</code> and a space for a heading, or <code>-</code> and a space for a list item. Leave an empty line between paragraphs. Web and email addresses become links.</small>
        </div>
        <div class="settings-actions">
            <button type="submit" name="save_site_page" value="publish" class="btn btn-primary"><i class="fas fa-globe" aria-hidden="true"></i> Save &amp; Publish</button>
            <button type="submit" name="save_site_page" value="draft" class="btn btn-secondary"><i class="fas fa-save" aria-hidden="true"></i> <?php echo $policy['published'] ? 'Unpublish &amp; save as draft' : 'Save draft'; ?></button>
        </div>
    </form>
    </div>
</div>
<?php endforeach; ?>

<?php if (ims_is_super_admin()): $deletions = apv_pending($conn); ?>
<div class="card">
    <div class="card-header"><h3><i class="fas fa-user-slash" aria-hidden="true"></i> Account Deletion Requests (<?php echo count($deletions); ?>)</h3></div>
    <div class="card-body">
    <p class="settings-hint">
        These people closed their own account. <strong>Erase</strong> removes the name, username, email, phone, sign-in keys and notifications for good, within <?php echo APV_ERASE_DAYS; ?> days of the request.
        Applications, HR, finance and programme records are not changed; remove personal details there yourself if you no longer need to keep them.
        Public page for Google Play: <a href="delete-account" target="_blank" rel="noopener">/delete-account</a>
    </p>
    <?php if (!$deletions): ?>
        <p class="cell-muted">No requests waiting.</p>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th>Person</th><th>Role</th><th>Asked on</th><th>Erase by</th><th>Reason</th><th>Action</th></tr></thead>
            <tbody>
            <?php foreach ($deletions as $d): $askedAt = strtotime($d['requested_at']); $eraseBy = $askedAt + APV_ERASE_DAYS * 86400; ?>
                <tr>
                    <td><?php echo htmlspecialchars((string)$d['full_name']); ?><br><small class="cell-muted"><?php echo htmlspecialchars((string)$d['email']); ?></small></td>
                    <td><?php echo htmlspecialchars((string)$d['role']); ?></td>
                    <td><?php echo date('d M Y', $askedAt); ?></td>
                    <td><?php echo date('d M Y', $eraseBy); ?><?php if ($eraseBy < time()): ?> <span class="badge badge-danger">Overdue</span><?php endif; ?></td>
                    <td><?php echo htmlspecialchars((string)($d['reason'] ?? '')); ?></td>
                    <td>
                        <form method="POST" action="includes/settings-process.php">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="request_id" value="<?php echo (int)$d['request_id']; ?>">
                            <?php if ((int)$d['is_active'] === 1): ?>
                                <small class="cell-muted">Switched back on from Users.</small>
                            <?php else: ?>
                                <button type="submit" name="account_deletion" value="erase" class="btn btn-sm btn-danger" onclick="return confirm('Erase this account for good? This cannot be undone.');">Erase</button>
                            <?php endif; ?>
                            <button type="submit" name="account_deletion" value="restore" class="btn btn-sm btn-secondary"><?php echo (int)$d['is_active'] === 1 ? 'Close request' : 'Restore'; ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>

<!-- Changed program files (includes/file-watch.php) -->
<?php if ($active_tab == 'security' && ims_is_super_admin()):
    require_once __DIR__ . '/includes/file-watch.php';
    require_once __DIR__ . '/includes/event-summary.php';
    $fw_h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $fw_date = static fn(?string $d): string => $d ? date('d M Y H:i', (int)strtotime($d)) : '';
    try {
        fw_ensure_schema($conn);
        $fw_state = fw_query($conn, 'SELECT * FROM file_watch_state WHERE id = 1')->fetch_assoc();
        $fw_open = fw_open($conn);
        $fw_past = fw_query($conn, "SELECT c.*, u.full_name FROM file_watch_changes c LEFT JOIN users u ON u.user_id = c.reviewed_by
            WHERE c.status <> 'open' ORDER BY c.reviewed_at DESC, c.change_id DESC LIMIT 30")->fetch_all(MYSQLI_ASSOC);
        $fw_error = false;
    } catch (Throwable $e) {
        error_log('File watch page: ' . $e->getMessage());
        [$fw_state, $fw_open, $fw_past, $fw_error] = [null, [], [], true];
    }
    $fw_urgent = count(array_filter($fw_open, static fn(array $c): bool => (bool)$c['is_urgent']));
    $fw_kinds = ['new' => ['New', 'warning'], 'changed' => ['Changed', 'info'], 'removed' => ['Removed', 'secondary']]; ?>
<div class="card">
    <div class="card-header"><h3><i class="fas fa-shield-halved" aria-hidden="true"></i> Program file changes</h3>
        <form method="POST" action="includes/settings-process.php"><?= csrf_field() ?><button type="submit" name="file_watch_check" value="1" class="btn btn-secondary btn-sm"><i class="fas fa-rotate" aria-hidden="true"></i> Check now</button></form></div>
    <div class="card-body">
    <p class="settings-hint">
        Hackers often add or edit PHP files. Administrators get a notification and an email when a program file is added, changed or removed.
        After a system update, accept the changes here.
    </p>
    <?php if ($fw_error): ?>
        <div class="alert alert-danger" data-persist>The file check is unavailable. The error log has the details.</div>
    <?php elseif (!$fw_state): ?>
        <div class="alert alert-info" data-persist>No check has run yet. "Check now" records today's files as trusted, so do it when you know the system is clean.</div>
    <?php else: ?>
        <div class="stats-grid reports-stats">
            <?= evs_stat_card('fa-triangle-exclamation', $fw_open ? 'red' : 'green', 'Waiting for review', number_format(count($fw_open))) ?>
            <?= evs_stat_card('fa-file-code', 'blue', 'Files watched', number_format((int)$fw_state['files'])) ?>
            <?= evs_stat_card('fa-clock', strtotime($fw_state['checked_at']) < time() - 86400 ? 'amber' : 'slate', 'Last check', date('H:i', (int)strtotime($fw_state['checked_at'])), date('d M Y', (int)strtotime($fw_state['checked_at']))) ?>
        </div>
        <?php if (strtotime($fw_state['checked_at']) < time() - 86400): ?>
            <div class="alert alert-warning" data-persist>No check has run for more than a day. Ask your developer or hosting company to add the cron job for legacy/cron/file-watch.php.</div>
        <?php endif; ?>
        <?php if ($fw_urgent): ?>
            <div class="alert alert-danger" data-persist><i class="fas fa-triangle-exclamation" aria-hidden="true"></i><div>
                <?= $fw_urgent ?> <?= $fw_urgent === 1 ? 'file is' : 'files are' ?> in a folder that should never hold programs. Do not open <?= $fw_urgent === 1 ? 'it' : 'them' ?> in a browser. Ask your developer or hosting company to check now.</div></div>
        <?php endif; ?>
        <?php if (!$fw_open): ?>
            <div class="empty-state"><i class="fas fa-circle-check" aria-hidden="true"></i><p>No changes waiting. Files are compared with the trusted list started on <?= $fw_date($fw_state['trusted_at']) ?>.</p></div>
        <?php else: ?>
            <form method="POST" action="includes/settings-process.php" data-confirm="Accept all <?= count($fw_open) ?> changes? Only do this if you know who made them."<?= $fw_urgent ? ' data-confirm-danger' : '' ?>>
                <?= csrf_field() ?><input type="hidden" name="file_watch_accept" value="1">
                <input type="hidden" name="seen" value="<?= $fw_h(json_encode(array_column($fw_open, 'sha256', 'change_id'), JSON_FORCE_OBJECT)) ?>">
                <p><button type="submit" class="btn btn-primary"><i class="fas fa-check-double" aria-hidden="true"></i> Accept all <?= count($fw_open) ?></button></p>
            </form>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>File</th><th>Change</th><th>File date</th><th>Found</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach (array_slice($fw_open, 0, 200) as $c): ?>
                    <tr><td style="overflow-wrap:anywhere"><?= $fw_h($c['path']) ?></td>
                        <td><span class="badge badge-<?= $fw_kinds[$c['kind']][1] ?>"><?= $fw_kinds[$c['kind']][0] ?></span><?php if ($c['is_urgent']): ?> <span class="badge badge-danger">Should not be there</span><?php endif; ?></td>
                        <td><?= $fw_date($c['file_time']) ?></td><td><?= $fw_date($c['found_at']) ?></td>
                        <td><form method="POST" action="includes/settings-process.php" data-confirm="Accept this change to <?= $fw_h($c['path']) ?>?"><?= csrf_field() ?><input type="hidden" name="file_watch_accept" value="1">
                            <input type="hidden" name="seen" value="<?= $fw_h(json_encode([$c['change_id'] => $c['sha256']], JSON_FORCE_OBJECT)) ?>"><button type="submit" class="btn btn-secondary btn-sm">Accept</button></form></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if (count($fw_open) > 200): ?><p class="settings-hint">Showing the first 200 of <?= count($fw_open) ?>.</p><?php endif; ?>
        <?php endif; ?>
        <?php if ($fw_past): ?>
            <h4>Recently closed</h4>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>File</th><th>Change</th><th>Result</th><th>Date</th></tr></thead>
                <tbody>
                <?php foreach ($fw_past as $c): ?>
                    <tr><td style="overflow-wrap:anywhere"><?= $fw_h($c['path']) ?></td><td><?= $fw_kinds[$c['kind']][0] ?></td>
                        <td><?= $c['status'] === 'accepted' ? 'Accepted by ' . $fw_h($c['full_name'] ?? 'the update command') : 'Undone or changed again' ?></td>
                        <td><?= $fw_date($c['reviewed_at']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php if ($active_tab == 'system'): ?>
<div class="card">
    <div class="card-header"><h3><i class="fas fa-server" aria-hidden="true"></i> System Information</h3></div>
    <div class="card-body">
    
    <div class="settings-two-col">
        <div class="settings-info-box">
            <h4><i class="fas fa-code"></i> Server Environment</h4>
            <div class="settings-info-row">
                <span>PHP Version:</span>
                <strong><?php echo $system_info['php_version']; ?></strong>
            </div>
            <div class="settings-info-row">
                <span>MySQL Version:</span>
                <strong><?php echo $system_info['mysql_version']; ?></strong>
            </div>
            <div class="settings-info-row">
                <span>Server Software:</span>
                <strong><?php echo $system_info['server_software']; ?></strong>
            </div>
            <div class="settings-info-row">
                <span>Operating System:</span>
                <strong><?php echo PHP_OS; ?></strong>
            </div>
        </div>
        
        <div class="settings-info-box">
            <h4><i class="fas fa-sliders-h"></i> PHP Configuration</h4>
            <div class="settings-info-row">
                <span>Max Upload Size:</span>
                <strong><?php echo $system_info['max_upload']; ?></strong>
            </div>
            <div class="settings-info-row">
                <span>Max Post Size:</span>
                <strong><?php echo $system_info['max_post']; ?></strong>
            </div>
            <div class="settings-info-row">
                <span>Memory Limit:</span>
                <strong><?php echo $system_info['memory_limit']; ?></strong>
            </div>
            <div class="settings-info-row">
                <span>Max Execution Time:</span>
                <strong><?php echo $system_info['max_execution_time']; ?>s</strong>
            </div>
        </div>
    </div>
    
    <div class="settings-info-box settings-space-top">
        <h4><i class="fas fa-folder"></i> Directory Permissions</h4>
        <?php
        $dirs = ['uploads', 'exports'];
        foreach ($dirs as $dir):
            $writable = is_writable($dir);
        ?>
            <div class="settings-info-row">
                <span><?php echo $dir; ?>/</span>
                <span>
                    <?php if ($writable): ?>
                        <span class="settings-ok"><i class="fas fa-check-circle" aria-hidden="true"></i> Writable</span>
                    <?php else: ?>
                        <span class="settings-bad"><i class="fas fa-times-circle" aria-hidden="true"></i> Not Writable</span>
                    <?php endif; ?>
                </span>
            </div>
        <?php endforeach; ?>
    </div>
    
    <div class="settings-info-box settings-space-top">
        <h4><i class="fas fa-info-circle"></i> Application Information</h4>
        <div class="settings-info-row">
            <span>Application Name:</span>
            <strong><?= htmlspecialchars(ims_brand_name()) ?></strong>
        </div>
        <div class="settings-info-row">
            <span>Version:</span>
            <strong>1.0.0</strong>
        </div>
        <div class="settings-info-row">
            <span>Database:</span>
            <strong><?php echo DB_NAME; ?></strong>
        </div>
        <div class="settings-info-row">
            <span>Database Size:</span>
            <strong><?php echo $db_size; ?> MB</strong>
        </div>
        <div class="settings-info-row">
            <span>Installation Path:</span>
            <strong><?php echo __DIR__; ?></strong>
        </div>
    </div>
    </div>
</div>
<?php endif; ?>


<script>
function updateBackupPeriodFields() {
    const frequency =
        document.getElementById('backup_frequency')?.value
        || 'daily';

    const timeGroup =
        document.getElementById('backupTimeGroup');

    const weekdayGroup =
        document.getElementById('backupWeekdayGroup');

    const monthDayGroup =
        document.getElementById('backupMonthDayGroup');

    if (timeGroup) {
        timeGroup.style.display =
            frequency === 'hourly'
                ? 'none'
                : 'block';
    }

    if (weekdayGroup) {
        weekdayGroup.style.display =
            frequency === 'weekly'
                ? 'block'
                : 'none';
    }

    if (monthDayGroup) {
        monthDayGroup.style.display =
            frequency === 'monthly'
                ? 'block'
                : 'none';
    }
}

function toggleGoogleBackupConfig() {
    const selected =
        document.querySelector(
            'input[name="backup_storage_destination"]:checked'
        )?.value
        || 'local';

    const box =
        document.getElementById(
            'googleBackupConfig'
        );

    if (!box) return;

    box.style.display =
        selected === 'local'
            ? 'none'
            : 'block';
}

document.addEventListener(
    'DOMContentLoaded',
    function () {
        updateBackupPeriodFields();
        toggleGoogleBackupConfig();
    }
);

function toggleSecret(inputId, button) {
    const input = document.getElementById(inputId);

    if (!input) return;

    const show = input.type === 'password';

    input.type = show
        ? 'text'
        : 'password';

    const icon = button?.querySelector('i');

    if (icon) {
        icon.classList.toggle('fa-eye', !show);
        icon.classList.toggle('fa-eye-slash', show);
    }
}
</script>

</div><!-- /.page-stack -->

<?php include 'includes/footer.php'; ?>
