<?php
declare(strict_types=1);

/* /payment-details: administrators and finance set where people pay. See includes/payment-details.php. */

ob_start();
$page_title = 'Payment Details';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/payment-details.php';
require_login();

if (!pmd_can_edit()) {
    $_SESSION['notification'] = ['message' => 'You do not have access to Payment Details.', 'type' => 'danger'];
    header('Location: dashboard');
    exit;
}
if (!pmd_ensure_schema($conn)) {
    error_log('payment-details schema: ' . $conn->error);
    include 'includes/header.php';
    echo '<div class="alert alert-warning">Payment details could not be set up in the database. Please ask IT to run database/migrations/2026_12_23_payment_details.sql.</div>';
    include 'includes/footer.php';
    exit;
}

$details = pmd_get($conn);
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_protect();
    [$details, $error] = pmd_check($_POST);
    if (!$error && !isset($_POST['checked'])) {
        $error = 'Please tick the box to say you have checked every number.';
    }
    if (!$error) {
        $uid = (int)$_SESSION['user_id'];
        $changed = pmd_save($conn, $details, $uid);
        if ($changed === null) {
            $error = 'The details could not be saved. Please try again.';
        } else {
            if ($changed) {
                log_action($uid, 'Payment Details Changed', 'payment_details', null, 'Changed: ' . implode(', ', $changed));
                pmd_notify($conn, $changed, (string)($_SESSION['full_name'] ?? 'Someone'), $uid);
            }
            $_SESSION['notification'] = ['type' => 'success', 'message' => $changed ? 'Payment details saved. Members and guests see them now.' : 'Nothing was changed.'];
            header('Location: payment-details', true, 303);
            exit;
        }
    }
}
$last = $conn->query('SELECT p.updated_at, u.full_name FROM payment_details p LEFT JOIN users u ON u.user_id = p.updated_by ORDER BY p.updated_at DESC LIMIT 1');
$last = $last ? $last->fetch_assoc() : null;
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

include 'includes/header.php';
?>
<div class="page-stack">
    <div class="page-hero"><div>
        <h1><i class="fas fa-building-columns" aria-hidden="true"></i> Payment Details</h1>
        <p>The bank account and mobile money numbers members and guests are told to pay to.</p>
    </div></div>
    <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= $h($error) ?></div>
    <?php elseif (!pmd_is_set($details)): ?><div class="alert alert-warning"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> <span>Not set yet. Until you save them, members are asked not to pay and to contact you.</span></div><?php endif; ?>
    <form method="post" action="payment-details" class="page-stack">
        <?= csrf_field() ?>
        <?php foreach (['Bank account' => 'fa-building-columns', 'Mobile money' => 'fa-mobile-screen-button', 'Anything else' => 'fa-circle-info'] as $group => $icon): ?>
            <div class="card">
                <div class="card-header"><h3><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $group ?></h3></div>
                <div class="card-body"><div class="form-row">
                    <?php foreach (PMD_FIELDS as $key => [$label, $max, $g, $hint]): if ($g !== $group) { continue; } ?>
                        <div class="form-group"><label for="d-<?= $key ?>"><?= $label ?></label>
                            <?php if ($key === 'note'): ?><textarea class="form-control" id="d-note" name="note" rows="3" maxlength="<?= $max ?>"><?= $h($details[$key]) ?></textarea>
                            <?php else: ?><input class="form-control" id="d-<?= $key ?>" name="<?= $key ?>" maxlength="<?= $max ?>" autocomplete="off" value="<?= $h($details[$key]) ?>"><?php endif; ?>
                            <?php if ($hint): ?><small><?= $hint ?></small><?php endif; ?></div>
                    <?php endforeach; ?>
                </div></div>
            </div>
        <?php endforeach; ?>
        <div class="card"><div class="card-body">
            <div class="check-list"><label><input type="checkbox" name="checked" value="1" required> I have checked every number against our bank and mobile money records</label></div>
            <p><small>Administrators and finance staff are emailed when these details change.<?php if ($last): ?> Last changed <?= date('j F Y, g:i A', strtotime($last['updated_at'])) ?> by <?= $h($last['full_name'] ?: 'someone') ?>.<?php endif; ?></small></p>
            <button class="btn btn-primary" type="submit"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save payment details</button>
        </div></div>
    </form>
</div>
<?php include 'includes/footer.php';
