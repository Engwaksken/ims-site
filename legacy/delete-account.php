<?php
declare(strict_types=1);

/*
| Close your own account (includes/account-privacy.php). Open to every role, and to signed-out
| people as the public "how to delete your account" page that Google Play links to.
*/

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth-layout.php';
require_once __DIR__ . '/includes/account-privacy.php';

$userId = (int)($_SESSION['user_id'] ?? 0);
$account = null;
if ($userId > 0) {
    $stmt = $conn->prepare('SELECT full_name, email, is_active FROM users WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $account = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$account || (int)$account['is_active'] !== 1) {
        $account = null;
    }
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $account) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = 'Your session expired. Please try again.';
    } elseif (empty($_POST['understand'])) {
        $error = 'Tick the box to confirm that you want to delete your account.';
    } else {
        $error = (string)apv_close_account($conn, $userId, (string)($_POST['current_password'] ?? ''), (string)($_POST['reason'] ?? ''));
    }

    if ($error === '') {
        log_action($userId, 'Request Account Deletion', 'users', $userId, 'Closed own account and asked for it to be deleted');
        foreach (apv_super_admin_ids($conn) as $adminId) {
            notify_user($adminId, 'Account deletion request',
                $account['full_name'] . ' closed their account and asked for it to be deleted. Please finish it within ' . APV_ERASE_DAYS . ' days.',
                'warning', $userId, 'account_deletion');
        }
        require_once __DIR__ . '/includes/mail-function.php';
        $safeName = htmlspecialchars((string)$account['full_name'], ENT_QUOTES, 'UTF-8');
        sendMail((string)$account['email'], (string)$account['full_name'], 'Your account is closed',
            "<p>Dear {$safeName},</p><p>We received your request to delete your account. It is now closed and nobody can sign in with it. "
            . 'Your account details will be erased within ' . APV_ERASE_DAYS . ' days.</p>'
            . '<p>If this was not you, or you changed your mind, reply to this email or contact the administrator as soon as possible.</p>');

        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['account_closed'] = true;
        header('Location: delete-account');
        exit;
    }
}

$closed = !empty($_SESSION['account_closed']);
unset($_SESSION['account_closed']);
$e = static fn (mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

auth_layout_start('Delete Account', 'Delete your account');
?>
            <style>
                .del-list { margin: 0 0 18px; padding-left: 20px; font-size: 14px; line-height: 1.6; }
                .del-check { display: flex; gap: 10px; align-items: flex-start; font-size: 14px; font-weight: 400; }
                .del-check input { margin-top: 3px; }
            </style>
            <?php if ($closed): ?>
                <?= auth_alert('success', 'Your account is closed and you are signed out. Your account details will be erased within ' . APV_ERASE_DAYS . ' days. We have emailed you a confirmation.') ?>
                <p class="auth-intro">Changed your mind? Contact the administrator before then.</p>
                <div class="auth-links"><a href="login">Go to sign in</a></div>
            <?php else: ?>
                <?php if ($error !== ''): ?><?= auth_alert('danger', $error) ?><?php endif; ?>
                <p><strong>What happens</strong></p>
                <ul class="del-list">
                    <li>Your account closes at once and you can no longer sign in, on the website or in the app.</li>
                    <li>Your name, username, email, phone number, saved sign-in keys and notifications are erased from your account within <?= APV_ERASE_DAYS ?> days.</li>
                    <li>Records we must keep for legal, financial or reporting reasons stay, such as payments, approvals, signed documents, applications and programme records. They can still contain your details.</li>
                </ul>
                <?php if ($account): ?>
                    <form method="POST" action="delete-account" id="deleteForm">
                        <?= csrf_field() ?>
                        <p class="auth-intro">You are signed in as <strong><?= $e($account['full_name']) ?></strong> (<?= $e($account['email']) ?>).</p>
                        <div class="form-group">
                            <label for="reason">Why are you leaving? (optional)</label>
                            <textarea id="reason" name="reason" class="form-control" rows="2" maxlength="500"><?= $e($_POST['reason'] ?? '') ?></textarea>
                        </div>
                        <div class="form-group">
                            <label for="current_password">Your password</label>
                            <input type="password" id="current_password" name="current_password" class="form-control" autocomplete="current-password" required>
                        </div>
                        <div class="form-group">
                            <label class="del-check"><input type="checkbox" name="understand" value="1" required> <span>I understand that my account will be closed and deleted.</span></label>
                        </div>
                        <button type="submit" class="btn btn-danger btn-block"><i class="fas fa-user-slash" aria-hidden="true"></i> Delete my account</button>
                    </form>
                    <div class="auth-links"><a href="user-profile">Keep my account</a> &middot; <a href="privacy-policy">Privacy policy</a></div>
                <?php else: ?>
                    <p><strong>How to delete it</strong></p>
                    <p class="auth-intro" style="text-align:left">Sign in, open <strong>My Profile &gt; Account Status</strong> and choose <strong>Delete my account</strong>, or sign in and come back to this page.</p>
                    <a href="login" class="btn btn-primary btn-block"><i class="fas fa-sign-in-alt" aria-hidden="true"></i> Sign in</a>
                    <div class="auth-links"><a href="forgot-password">Forgot your password?</a> &middot; <a href="privacy-policy">Privacy policy</a></div>
                <?php endif; ?>
            <?php endif; ?>
<?php auth_layout_end(); ?>
