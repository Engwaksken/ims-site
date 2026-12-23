<?php
require_once 'includes/config.php';
require_once 'helpers/auth_redirect.php';
require_once 'includes/pwa.php';
//session_start();

// Redirect if already logged in (role-based)
redirect_if_logged_in();

// Fetch and clear login error
$error = $_SESSION['login_error'] ?? '';
$success = $_SESSION['login_success'] ?? '';
unset($_SESSION['login_error'], $_SESSION['login_success']);
$siteBranding = $GLOBALS['IMS_SITE_BRANDING'] ?? ['name' => (string)SITE_NAME, 'logo' => '/images/logo.png', 'favicon' => '/images/favicon.png'];
$globalSiteName = (string)($siteBranding['name'] ?? SITE_NAME);
$faviconQuery = [];
parse_str((string)(parse_url((string)$siteBranding['favicon'], PHP_URL_QUERY) ?? ''), $faviconQuery);
$faviconFile = (string)($faviconQuery['file'] ?? $siteBranding['favicon']);
$faviconType = strtolower(pathinfo($faviconFile, PATHINFO_EXTENSION)) === 'ico' ? 'image/x-icon' : 'image/png';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - <?= htmlspecialchars($globalSiteName, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="icon" href="<?= htmlspecialchars((string)$siteBranding['favicon'], ENT_QUOTES, 'UTF-8') ?>" type="<?= $faviconType ?>">
    <?php echo ims_pwa_head_tags($siteBranding); ?>
    <link rel="stylesheet" href="css/style.css">
    <?php echo ims_theme_style_tag((array)($siteBranding['theme'] ?? [])); ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" integrity="sha384-t1nt8BQoYMLFN5p42tRAtuAAFQaCQODekUVeKKZrEnEyp4H2R0RHFz0KWpmj7i8g" crossorigin="anonymous" referrerpolicy="no-referrer">
<script src="js/accessibility.js"></script>
    <style>
        /* Compact, so the whole form fits a phone screen without scrolling. */
        .login-page .login-card { padding: 24px 28px 18px; }
        .login-page .login-header { margin-bottom: 14px; }
        .login-page .login-header h1 { margin: 0; line-height: 1; }
        .login-page .login-header h1 img { display: block; height: 60px; width: auto; max-width: 70%; object-fit: contain; margin: 0 auto; }
        .login-page .login-header p { margin: 0; }
        .login-page .alert { margin-bottom: 14px; padding: 10px 12px; }
        .login-page .form-group { margin-bottom: 14px; }
        .login-page .form-group label { margin-bottom: 5px; }
        .login-row { display: flex; align-items: baseline; justify-content: space-between; gap: 10px; }
        .login-row a { font-size: 13px; }
        .login-page a { color: var(--brand-700, #c2410c); }
        .login-page .btn-block { font-family: inherit; font-size: 15px; font-weight: 600; min-height: 44px; margin: 0; padding-top: 9px; padding-bottom: 9px; }
        .login-hint { margin: 8px 0 0; font-size: 13px; color: #4b5563; text-align: center; }
        .login-or { display: flex; align-items: center; gap: 10px; margin: 12px 0; color: #6b7280; font-size: 13px; }
        .login-or::before, .login-or::after { content: ""; flex: 1; border-top: 1px solid #e5e7eb; }
        .login-page .login-passkey { margin: 0; }
        .login-passkey[hidden] { display: none; }
        .login-passkey-status { margin: 6px 0 0; font-size: 13px; color: #4b5563; text-align: center; }
        .login-passkey-status:empty { display: none; }
        .login-passkey-status.passkey-error { color: #b91c1c; }
        .login-guest { margin: 12px 0 0; font-size: 14px; color: #4b5563; text-align: center; }
        .login-guest a { display: inline-block; padding: 6px 2px; font-weight: 500; }
        .login-links { margin: 4px 0 0; font-size: 12px; text-align: center; color: #4b5563; }
        .login-links a { display: inline-block; padding: 6px 2px; }
        .login-page .login-install { margin-top: 4px; }
        @media (max-width: 480px) {
            .login-page .login-container { padding: 12px 14px; }
            .login-page .login-card { padding: 20px 18px 14px; }
        }
    </style>
</head>
<body class="login-page">
    <div class="login-container">
        <div class="login-card">
            <div class="login-header">
                <h1>
                    <img src="<?= htmlspecialchars((string)$siteBranding['logo'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($globalSiteName, ENT_QUOTES, 'UTF-8') ?> Logo" onerror="this.style.display='none';document.getElementById('siteName').style.display=''">
                </h1>
                <?php /* The name shows only when there is no logo, or it does not load. */ ?>
                <p id="siteName"<?= trim((string)$siteBranding['logo']) !== '' ? ' style="display:none"' : '' ?>><?= htmlspecialchars($globalSiteName, ENT_QUOTES, 'UTF-8') ?></p>
            </div>
            
            <?php if ($error): ?>
                <div class="alert alert-danger" id="errorAlert">
                    <i class="fas fa-exclamation-circle"></i>
                    <span><?php echo htmlspecialchars($error); ?></span>
                </div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="alert alert-success" role="status">
                    <i class="fas fa-check-circle"></i>
                    <span><?php echo htmlspecialchars($success); ?></span>
                </div>
            <?php endif; ?>
            
            <form method="POST" action="includes/login-process.php" id="loginForm">
                <div class="form-group">
                    <label for="username">Username or Email</label>
                    <input type="text" 
                           id="username" 
                           name="username" 
                           class="form-control" 
                           placeholder="Enter your username or email"
                           required 
                           autofocus>
                </div>
                
                <div class="form-group">
                    <div class="login-row"><label for="password">Password</label><a href="forgot-password">Forgot your password?</a></div>
                    <div class="password-input-wrapper">
                        <input type="password" 
                               id="password" 
                               name="password" 
                               class="form-control" 
                               placeholder="Enter your password"
                               required>
                        <button type="button" 
                                class="password-toggle" 
                                onclick="togglePassword()"
                                title="Show/Hide Password"
                                aria-label="Toggle password visibility">
                            <i class="fas fa-eye" id="toggleIcon"></i>
                        </button>
                    </div>
                </div>
                
                <button type="submit" class="btn btn-primary btn-block" id="loginBtn">
                    <i class="fas fa-sign-in-alt"></i> Login
                </button>
                <p class="login-hint">We will email you a code to finish signing in.</p>
            </form>

            <!-- Fingerprint sign-in on computers with Windows Hello / Touch ID (js/passkey.js) -->
            <div class="login-passkey" data-passkey-only hidden>
                <div class="login-or"><span>or</span></div>
                <button type="button" class="btn btn-secondary btn-block" data-passkey-login>
                    <i class="fas fa-fingerprint" aria-hidden="true"></i> Sign in with fingerprint
                </button>
                <p class="login-passkey-status" data-passkey-status role="status" aria-live="polite"></p>
            </div>
            <script src="/js/passkey.js" defer></script>
            <p class="login-guest">No account? <a href="guest">Continue as a guest</a></p>

            <p class="login-links"><a href="privacy-policy">Privacy policy</a> | <a href="terms-of-service">Terms</a> | <a href="delete-account">Delete account</a></p>

            <div class="login-install">
                <button type="button" class="btn btn-secondary btn-sm" data-pwa-install hidden>
                    <i class="fas fa-mobile-screen-button" aria-hidden="true"></i> Install the app on this device
                </button>
            </div>
        </div>
    </div>
    
    <script>
        // Toggle Password Visibility
        function togglePassword() {
            const passwordInput = document.getElementById('password');
            const toggleIcon = document.getElementById('toggleIcon');
            
            if (passwordInput.type === 'password') {
                passwordInput.type = 'text';
                toggleIcon.classList.remove('fa-eye');
                toggleIcon.classList.add('fa-eye-slash');
            } else {
                passwordInput.type = 'password';
                toggleIcon.classList.remove('fa-eye-slash');
                toggleIcon.classList.add('fa-eye');
            }
        }
        
        // Keyboard support for toggle button
        document.querySelector('.password-toggle').addEventListener('keypress', function(e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                togglePassword();
            }
        });
        
        // Form submission with loading state
        document.getElementById('loginForm').addEventListener('submit', function() {
            const loginBtn = document.getElementById('loginBtn');
            loginBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending verification code...';
            loginBtn.classList.add('btn-loading');
            loginBtn.disabled = true;
        });
        
        // Auto-dismiss error alert after 5 seconds
        const errorAlert = document.getElementById('errorAlert');
        if (errorAlert) {
            setTimeout(function() {
                errorAlert.style.opacity = '0';
                errorAlert.style.transition = 'opacity 0.3s';
                setTimeout(function() {
                    errorAlert.remove();
                }, 300);
            }, 5000);
        }
        
        // Prevent multiple form submissions
        let formSubmitted = false;
        document.getElementById('loginForm').addEventListener('submit', function(e) {
            if (formSubmitted) {
                e.preventDefault();
                return false;
            }
            formSubmitted = true;
        });
    </script>
</body>
</html>
