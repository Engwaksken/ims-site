<?php
declare(strict_types=1);

/* Public privacy policy, written on Settings > Privacy (includes/account-privacy.php). */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth-layout.php';
require_once __DIR__ . '/includes/account-privacy.php';

$policy = apv_policy($conn);
$canPreview = in_array((string)($_SESSION['role'] ?? ''), IMS_ADMIN_ROLES, true);
$show = $policy['published'] || $canPreview;
if (!$show) {
    http_response_code(404);
}

auth_layout_start('Privacy Policy', 'Privacy Policy');
?>
            <style>
                .login-card { max-width: 820px; }
                .policy { color: var(--ink-700, #1f2937); font-size: 15px; line-height: 1.65; overflow-wrap: anywhere; }
                .policy h2 { margin: 26px 0 8px; font-size: 18px; }
                .policy ul { margin: 0 0 14px; padding-left: 22px; }
                .policy li { margin-bottom: 5px; }
                .policy a { color: var(--brand-700); }
            </style>
            <?php if (!$show): ?>
                <?= auth_alert('info', 'Our privacy policy is being prepared. Please check again soon.') ?>
            <?php else: ?>
                <?php if (!$policy['published']): ?>
                    <?= auth_alert('info', 'Draft: only administrators can see this. Publish it on Settings > Privacy.') ?>
                <?php elseif ($policy['updated_at']): ?>
                    <p class="auth-intro">Last updated <?= date('j F Y', strtotime($policy['updated_at'])) ?></p>
                <?php endif; ?>
                <div class="policy"><?= apv_render($policy['body']) ?></div>
            <?php endif; ?>
            <div class="auth-links"><a href="<?= empty($_SESSION['user_id']) ? 'login' : 'user-profile' ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back</a> &middot; <a href="delete-account">Delete account</a></div>
<?php auth_layout_end(); ?>
