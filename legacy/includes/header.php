<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/pwa.php';
require_once __DIR__ . '/super-delete.php';   // sd_list(), sd_row()
check_login();
require_once __DIR__ . '/usage-log.php';
if (isset($conn) && $conn instanceof mysqli) {
    ul_track($conn); // Activity Log > Web users, Mobile app
}

$user_name = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User';
$role = $_SESSION['role_name'] ?? $_SESSION['role'] ?? ''; // role_name: an admin-added role's own name
$page_title = $page_title ?? 'Dashboard';

// Presentation-only helpers for the layout chrome.
$hdr_title   = htmlspecialchars((string)$page_title, ENT_QUOTES, 'UTF-8');
$hdr_branding = $GLOBALS['IMS_SITE_BRANDING'] ?? ['name' => (string)SITE_NAME, 'logo' => '/images/logo.png', 'favicon' => '/images/favicon.png'];
$hdr_site    = htmlspecialchars((string)($hdr_branding['name'] ?? SITE_NAME), ENT_QUOTES, 'UTF-8');
$hdr_logo    = htmlspecialchars((string)($hdr_branding['logo'] ?? '/images/logo.png'), ENT_QUOTES, 'UTF-8');
$hdr_favicon = htmlspecialchars((string)($hdr_branding['favicon'] ?? '/images/favicon.png'), ENT_QUOTES, 'UTF-8');
$hdr_favicon_query = [];
parse_str((string)(parse_url($hdr_favicon, PHP_URL_QUERY) ?? ''), $hdr_favicon_query);
$hdr_favicon_file = (string)($hdr_favicon_query['file'] ?? $hdr_favicon);
$hdr_favicon_type = strtolower(pathinfo($hdr_favicon_file, PATHINFO_EXTENSION)) === 'ico' ? 'image/x-icon' : 'image/png';
$hdr_initial = function_exists('mb_substr')
    ? mb_strtoupper(mb_substr((string)$user_name, 0, 1, 'UTF-8'), 'UTF-8')
    : strtoupper(substr((string)$user_name, 0, 1));

// Unread in-app notifications (written by notify_user() in security.php).
// Read-only; any failure (no connection, table missing) just hides the badge.
$hdr_unread = 0;
if (!empty($_SESSION['user_id']) && isset($conn) && $conn instanceof mysqli) {
    try {
        $hdr_stmt = $conn->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
        if ($hdr_stmt) {
            $hdr_uid = (int)$_SESSION['user_id'];
            $hdr_stmt->bind_param('i', $hdr_uid);
            if ($hdr_stmt->execute()) {
                $hdr_stmt->bind_result($hdr_unread);
                $hdr_stmt->fetch();
            }
            $hdr_stmt->close();
        }
    } catch (Throwable $e) {
        $hdr_unread = 0;
    }
}
$hdr_unread = (int)$hdr_unread;

// The bell lists the newest unread ones; each stays until it is opened or marked as read.
$hdr_notes = [];
if ($hdr_unread > 0) {
    require_once __DIR__ . '/notification-links.php';
    try {
        $hdr_stmt = $conn->prepare('SELECT id, title, message, created_at, reference_type, reference_id FROM notifications WHERE user_id = ? AND is_read = 0 ORDER BY created_at DESC, id DESC LIMIT 8');
        if ($hdr_stmt) {
            $hdr_stmt->bind_param('i', $hdr_uid);
            $hdr_stmt->execute();
            $hdr_notes = $hdr_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $hdr_stmt->close();
        }
    } catch (Throwable $e) {
        $hdr_notes = [];
    }
}
$hdr_csrf = function_exists('csrf_field') ? csrf_field() : '';
$hdr_unread_label = $hdr_unread > 99 ? '99+' : (string)$hdr_unread;
$hdr_bell_label = $hdr_unread > 0
    ? 'Notifications: ' . $hdr_unread . ' unread'
    : 'Notifications: none unread';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $hdr_title; ?> | <?php echo $hdr_site; ?></title>

    <!-- Favicon -->
    <link rel="icon" type="<?php echo $hdr_favicon_type; ?>" href="<?php echo $hdr_favicon; ?>">
    <?php echo ims_pwa_head_tags($hdr_branding); ?>
    <?php if (!empty($_SESSION['user_id'])): ?>
    <!-- On-screen pop-ups for new notifications (My Profile > Notifications) -->
    <script src="/js/notify-popup.js?v=<?php echo (int)@filemtime(dirname(__DIR__, 2) . '/public/js/notify-popup.js'); ?>" data-user="<?php echo (int)$_SESSION['user_id']; ?>" defer></script>
    <?php endif; ?>

    <!-- Fonts (DM Sans is requested by reports.css; preconnect speeds it up) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <!-- Styles: global tokens/components first, then the shared design language.
         Per-page stylesheets are linked by each page after this header. -->
    <link rel="stylesheet" href="../css/style.css?v=<?php echo (int)@filemtime(dirname(__DIR__, 2) . '/public/css/style.css'); ?>">
    <link rel="stylesheet" href="../css/reports.css?v=<?php echo (int)@filemtime(dirname(__DIR__, 2) . '/public/css/reports.css'); ?>">
    <link rel="stylesheet" href="../css/mobile.css?v=<?php echo (int)@filemtime(dirname(__DIR__, 2) . '/public/css/mobile.css'); ?>">
    <?php echo ims_theme_style_tag((array)($hdr_branding['theme'] ?? [])); ?>
    <!-- Accessibility widget (bottom-right): applies saved settings before paint, loads its own CSS. -->
    <script src="../js/accessibility.js"></script>
    <!-- Font Awesome: the one copy for the whole app (pages must not load their own). -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" integrity="sha384-t1nt8BQoYMLFN5p42tRAtuAAFQaCQODekUVeKKZrEnEyp4H2R0RHFz0KWpmj7i8g" crossorigin="anonymous" referrerpolicy="no-referrer">
<?php if (!empty($load_chartjs)): ?>
    <!-- Chart.js for pages that draw charts in inline scripts (set $load_chartjs = true
         before including this header). Loaded here, not in footer.php, so it exists
         before the page's inline <script> runs; footer.php then skips its copy. -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js" integrity="sha384-jb8JQMbMoBUzgWatfe6COACi2ljcDdZQ2OxczGA3bGNeWe+6DChMTBJemed7ZnvJ" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<?php endif; ?>
</head>
<body>
    <a class="skip-link" href="#main-content">Skip to main content</a>

    <!-- Sidebar Overlay for Mobile -->
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleMobileMenu()" aria-hidden="true"></div>

    <script>
    /* Fallback for the few pages that never include footer.php (and so never
       load main.js). main.js replaces this with the full version. */
    if (typeof window.toggleMobileMenu !== 'function') {
        window.toggleMobileMenu = function () {
            var s = document.querySelector('.sidebar'),
                o = document.getElementById('sidebarOverlay'),
                t = document.getElementById('menuToggle');
            if (!s) return;
            var open = !s.classList.contains('active');
            s.classList.toggle('active', open);
            if (o) o.classList.toggle('active', open);
            document.body.classList.toggle('sidebar-open', open);
            if (t) t.setAttribute('aria-expanded', open ? 'true' : 'false');
        };
    }
    </script>

    <!-- Sidebar (included separately) -->
    <?php include __DIR__ . '/sidebar.php'; ?>

    <!-- Main Header -->
    <header class="main-header">
        <div class="top-bar">
            <div class="top-bar-left">
                <!-- Mobile Menu Toggle -->
                <button type="button" class="menu-toggle" id="menuToggle" onclick="toggleMobileMenu()"
                        title="Toggle menu" aria-label="Toggle navigation menu"
                        aria-controls="appSidebar" aria-expanded="false">
                    <i class="fas fa-bars" aria-hidden="true"></i>
                </button>

                <!-- Page Title -->
                <h2 class="page-title">
                    <i class="fas fa-tachometer-alt" aria-hidden="true"></i>
                    <span class="page-title-text"><?php echo $hdr_title; ?></span>
                </h2>
            </div>

            <div class="top-bar-right">
                <!-- Install as an app: js/pwa.js shows it only where the browser can install -->
                <button type="button" class="btn-icon" data-pwa-install hidden title="Install app on this device" aria-label="Install app on this device">
                    <i class="fas fa-download" aria-hidden="true"></i>
                </button>

                <!-- Notifications -->
                <div class="notifications">
                    <a href="notifications" class="btn-icon" id="hdrBell" aria-haspopup="true" aria-expanded="false" aria-controls="hdrNotes" title="<?php echo $hdr_bell_label; ?>" aria-label="<?php echo $hdr_bell_label; ?>">
                        <i class="fas fa-bell" aria-hidden="true"></i>
                        <?php if ($hdr_unread > 0): ?>
                        <span class="badge-notification" aria-hidden="true"><?php echo $hdr_unread_label; ?></span>
                        <?php endif; ?>
                    </a>
                    <!-- Unread list: opens from the bell (without JavaScript the bell opens the page) -->
                    <div class="hdr-notes" id="hdrNotes" role="region" aria-label="Unread notifications" hidden>
                        <div class="hdr-notes-head">
                            <strong>Unread notifications</strong>
                            <?php if ($hdr_unread > 0): ?>
                            <form method="post" action="notifications">
                                <?php echo $hdr_csrf; ?>
                                <input type="hidden" name="action" value="mark_all_read">
                                <button type="submit">Mark all as read</button>
                            </form>
                            <?php endif; ?>
                        </div>
                        <?php if (!$hdr_notes): ?>
                        <p class="hdr-notes-empty"><?php echo $hdr_unread > 0 ? 'Open the notifications page to read them.' : 'Nothing unread.'; ?></p>
                        <?php endif; ?>
                        <?php foreach ($hdr_notes as $hdr_note):
                            $hdr_link = ims_notification_link($hdr_note['reference_type'], (int)$hdr_note['reference_id']); ?>
                        <form method="post" action="notifications" class="hdr-note">
                            <?php echo $hdr_csrf; ?>
                            <input type="hidden" name="id" value="<?php echo (int)$hdr_note['id']; ?>">
                            <div class="hdr-note-text">
                                <strong><?php echo htmlspecialchars((string)$hdr_note['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong>
                                <span><?php echo htmlspecialchars(mb_strimwidth(trim((string)$hdr_note['message']), 0, 160, '...', 'UTF-8'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span>
                                <small><?php echo htmlspecialchars(date('d M Y, H:i', (int)strtotime((string)$hdr_note['created_at'])), ENT_QUOTES, 'UTF-8'); ?></small>
                            </div>
                            <div class="hdr-note-actions">
                                <?php if ($hdr_link): ?><button type="submit" name="action" value="open"><?php echo htmlspecialchars($hdr_link[1], ENT_QUOTES, 'UTF-8'); ?></button><?php endif; ?>
                                <button type="submit" name="action" value="mark_read">Mark as read</button>
                            </div>
                        </form>
                        <?php endforeach; ?>
                        <a class="hdr-notes-all" href="notifications">See all notifications</a>
                    </div>
                    <script>
                    (function () {
                        var bell = document.getElementById('hdrBell'), box = document.getElementById('hdrNotes');
                        function show(open) { box.hidden = !open; bell.setAttribute('aria-expanded', open ? 'true' : 'false'); }
                        bell.addEventListener('click', function (ev) {
                            if (ev.ctrlKey || ev.metaKey || ev.shiftKey) return;   // new tab: the full page
                            ev.preventDefault();
                            show(box.hidden);
                        });
                        document.addEventListener('click', function (ev) {
                            if (!box.hidden && !ev.composedPath().includes(box) && !bell.contains(ev.target)) show(false);
                        });
                        document.addEventListener('keydown', function (ev) {
                            if (ev.key === 'Escape' && !box.hidden) { show(false); bell.focus(); }
                        });
                        /* "Mark as read" without leaving the page; "Open ..." submits normally. */
                        var unread = <?php echo $hdr_unread; ?>;
                        box.addEventListener('submit', function (ev) {
                            var form = ev.target, btn = ev.submitter, data = new FormData(form);
                            if (btn && btn.name) data.set(btn.name, btn.value);
                            if (data.get('action') === 'open' || !window.fetch) return;
                            ev.preventDefault();
                            if (form.dataset.busy) return;
                            form.dataset.busy = '1';
                            fetch('notifications', { method: 'POST', body: data, credentials: 'same-origin' }).then(function (res) {
                                if (!res.ok) throw new Error('HTTP ' + res.status);
                                if (data.get('action') === 'mark_all_read') {
                                    unread = 0;
                                    box.querySelectorAll('.hdr-note').forEach(function (f) { f.remove(); });
                                    form.remove();
                                } else {
                                    unread = Math.max(0, unread - 1);
                                    form.remove();
                                }
                                var badge = bell.querySelector('.badge-notification');
                                if (badge) { if (unread > 0) badge.textContent = unread > 99 ? '99+' : unread; else badge.remove(); }
                                bell.title = 'Notifications: ' + (unread > 0 ? unread : 'none') + ' unread';
                                bell.setAttribute('aria-label', bell.title);
                                if (!box.querySelector('.hdr-note')) {
                                    var all = box.querySelector('.hdr-notes-head form');
                                    if (all && unread === 0) all.remove();
                                    var p = document.createElement('p');
                                    p.className = 'hdr-notes-empty';
                                    p.textContent = unread > 0 ? unread + ' more on the notifications page.' : 'Nothing unread.';
                                    box.insertBefore(p, box.querySelector('.hdr-notes-all'));
                                }
                                bell.focus();
                            }).catch(function () { window.location.href = 'notifications'; });
                        });
                    })();
                    </script>
                </div>

                <!-- User Info -->
                <div class="user-info">
                    <div class="user-avatar" aria-hidden="true">
                        <?php echo htmlspecialchars($hdr_initial, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <div class="user-details">
                        <span class="user-name"><?php echo htmlspecialchars($user_name); ?></span>
                        <span class="user-role"><?php echo htmlspecialchars($role); ?></span>
                    </div>
                    <a href="logout" class="btn btn-danger btn-sm" title="Logout" aria-label="Logout">
                        <i class="fas fa-sign-out-alt" aria-hidden="true"></i>
                        <span class="logout-text">Logout</span>
                    </a>
                </div>
            </div>
        </div>
    </header>

    <!-- Main Content -->
    <main class="main-content" id="main-content" tabindex="-1">
        <!-- Notifications Display -->
        <?php if (isset($_SESSION['notification'])): ?>
            <?php
            $hdr_note_type = (string)($_SESSION['notification']['type'] ?? 'info');
            if ($hdr_note_type === 'error') {
                $hdr_note_type = 'danger'; // set_notification() allows 'error'; there is no .alert-error style
            }
            if (!in_array($hdr_note_type, ['success', 'danger', 'warning', 'info'], true)) {
                $hdr_note_type = 'info';
            }
            ?>
            <div class="alert alert-<?php echo $hdr_note_type; ?> alert-flash" data-autohide="true"
                 role="<?php echo $hdr_note_type === 'danger' ? 'alert' : 'status'; ?>" style="margin-bottom: 20px;">
                <i class="fas fa-<?php echo $hdr_note_type == 'success' ? 'check-circle' : 'exclamation-circle'; ?>" aria-hidden="true"></i>
                <?php
                // Escape flash text (it can contain user/CSV data); keep only intentional <br> line breaks.
                echo str_ireplace(
                    ['&lt;br&gt;', '&lt;br/&gt;', '&lt;br /&gt;'],
                    '<br>',
                    nl2br(htmlspecialchars((string)($_SESSION['notification']['message'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))
                );
                ?>
                <button type="button" class="alert-close" onclick="this.parentElement.remove()" aria-label="Dismiss notification">
                    <i class="fas fa-times" aria-hidden="true"></i>
                </button>
            </div>
            <?php unset($_SESSION['notification']); ?>
        <?php endif; ?>
