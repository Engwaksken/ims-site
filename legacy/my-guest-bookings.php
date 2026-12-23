<?php
declare(strict_types=1);

/* /my-guest-bookings: a guest's own bookings. The logic is in includes/guest-bookings.php. */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/guest-bookings.php';
require_once __DIR__ . '/includes/guest-layout.php';

const GB_HERE = 'my-guest-bookings';
$guest = gb_guest($conn);
$error = '';
$joining = isset($_GET['join']);
if (isset($_GET['other'])) {
    unset($_SESSION['guest_verified']);
}
$verified = gb_verified_email();

if (isset($_GET['receipt'])) {
    gb_send_receipt($guest ? gb_booking($conn, (int)$_GET['receipt'], (int)$guest['guest_id']) : null);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        gb_flash('danger', 'That file is too large. Please attach one of up to 5 MB.', GB_HERE);
    }
    csrf_protect();
    $action = $_POST['action'] ?? '';
    if ($action === 'sign_out') {
        unset($_SESSION['guest_id'], $_SESSION['guest_pending'], $_SESSION['guest_verified']);
        session_regenerate_id(true);
        gb_flash('success', 'You are signed out.', 'services');
    }
    if ($action === 'start_again') {
        unset($_SESSION['guest_pending']);
        header('Location: ' . GB_HERE);
        exit;
    }
    if ($action === 'resend' && !$guest) {
        $p = $_SESSION['guest_pending'] ?? null;
        $error = is_array($p) ? gb_send_code($conn, $p['email'], $p['person'], $p['request']) : 'Please enter your email again.';
        if (!$error) {
            gb_flash('success', 'We are sending a new code. Use the newest one.', GB_HERE);
        }
    }
    if ($action === 'sign_in' && !$guest) {
        $email = mb_strtolower(trim(is_string($_POST['email'] ?? null) ? $_POST['email'] : ''));
        $error = !gb_ready($conn) ? 'Online booking for guests is not open at the moment.'
            : (filter_var($email, FILTER_VALIDATE_EMAIL) ? gb_send_code($conn, $email, null, null) : 'Please enter a valid email address.');
        if (!$error) {
            header('Location: ' . GB_HERE);
            exit;
        }
    }
    if ($action === 'join' && !$guest) {
        $joining = true;
        [$person, $error] = gb_ready($conn) ? gb_check_person(($verified ? ['email' => $verified] : []) + $_POST) : [null, 'Guest accounts are not open at the moment.'];
        if ($person && $verified) {
            $error = gb_open_account($conn, $verified, $person);
            if (!$error) {
                gb_flash('success', 'Your guest account is ready. Next time, sign in with your email and a code.', gb_spaces($conn, gb_settings($conn)) ? 'services' : GB_HERE);
            }
            $verified = gb_verified_email();
        } elseif ($person) {
            $error = gb_send_code($conn, $person['email'], $person, null);
        }
        if (!$error) {
            header('Location: ' . GB_HERE);
            exit;
        }
    }
    if ($action === 'code' && !$guest) {
        $isNew = !empty($_SESSION['guest_pending']['person']);
        [, $error] = gb_use_code($conn, is_string($_POST['code'] ?? null) ? $_POST['code'] : '');
        if (!$error && gb_verified_email()) {
            header('Location: ' . GB_HERE . '?join=1');
            exit;
        }
        if (!$error) {
            $spacesOpen = (bool)gb_spaces($conn, gb_settings($conn));
            gb_flash('success', $isNew ? 'Your guest account is ready. Next time, sign in with your email and a code.' : 'You are signed in.', $isNew && $spacesOpen ? 'services' : GB_HERE);
        }
    }
    if ($guest && in_array($action, ['receipt', 'cancel'], true)) {
        $b = gb_booking($conn, (int)($_POST['booking_id'] ?? 0), (int)$guest['guest_id']);
        if ($action === 'receipt') {
            $error = $b && gb_can_pay($b) ? gb_save_receipt($conn, $b, $_POST, $_FILES['receipt'] ?? null) : 'This booking can no longer be paid. Please contact us.';
            gb_flash($error ? 'danger' : 'success', $error ?: 'Thank you. We will check your payment and email you.', GB_HERE);
        }
        if (!$b || !gb_can_cancel($b)) {
            gb_flash('danger', 'This booking can no longer be cancelled online. Please contact us.', GB_HERE);
        }
        $done = gb_run($conn, "UPDATE space_bookings SET booking_status = 'Cancelled', cancellation_reason = 'Cancelled by guest', cancelled_at = ?
            WHERE booking_id = ? AND booking_status IN ('Pending', 'Confirmed')", 'si', [date('Y-m-d H:i:s'), (int)$b['booking_id']]);
        if ($done > 0) {
            gb_mail($b, 'Booking cancelled', 'You have cancelled this booking.');
            gb_mail_staff($conn, $b, 'Guest booking cancelled', 'A guest has cancelled this booking.' . ($b['payment_status'] === 'Paid' ? ' It was already paid.' : ''), 'guest-bookings');
        }
        gb_flash($done > 0 ? 'success' : 'danger', $done > 0 ? 'Your booking is cancelled.' : 'We could not cancel the booking. Please contact us.', GB_HERE);
    }
}

gb_expire($conn);
gb_page_start('My bookings', 'mine', $guest);
if ($error) {
    echo auth_alert('danger', $error);
}

if (!$guest):
    if (is_array($_SESSION['guest_pending'] ?? null)):
        // A code asked for while booking also sends that booking, which /services does.
        gb_code_form($_SESSION['guest_pending']['request'] ? 'services' : GB_HERE, $_SESSION['guest_pending']['email']);
    elseif ($joining && gb_ready($conn)):
        $was = static fn(string $k): string => gb_e(is_string($_POST[$k] ?? null) ? $_POST[$k] : ''); ?>
        <section class="card gb-narrow">
            <img class="gb-form-logo" src="<?= gb_e(ims_brand()['logo']) ?>" alt="<?= gb_e(ims_brand()['name']) ?>" onerror="this.remove()">
            <div class="card-header"><h2><?= $verified ? 'Finish your guest account' : 'Create a guest account' ?></h2></div>
            <div class="card-body">
                <?php if ($verified): ?><p>Your email <strong><?= gb_e($verified) ?></strong> is confirmed. It has no guest account yet, so tell us who you are to finish. <a href="<?= GB_HERE ?>?join=1&amp;other=1">Use another email</a></p>
                <?php else: ?><p>We will email you a code to check your address. You sign in with your email and a new code each time, so there is no password.</p><?php endif; ?>
                <form method="post" action="<?= GB_HERE ?>?join=1">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="join">
                    <div class="form-group"><label for="f-name">Full name</label><input class="form-control" id="f-name" name="full_name" autocomplete="name" maxlength="150" required value="<?= $was('full_name') ?>"></div>
                    <?php if (!$verified): ?><div class="form-group"><label for="f-email">Email</label><input class="form-control" type="email" id="f-email" name="email" autocomplete="email" maxlength="190" required value="<?= $was('email') ?>"></div><?php endif; ?>
                    <div class="form-group"><label for="f-phone">Phone</label><input class="form-control" type="tel" id="f-phone" name="phone" autocomplete="tel" maxlength="20" required value="<?= $was('phone') ?>"></div>
                    <div class="form-group"><label for="f-org">Organisation (optional)</label><input class="form-control" id="f-org" name="organisation" autocomplete="organization" maxlength="150" value="<?= $was('organisation') ?>"></div>
                    <button class="btn btn-primary btn-block" type="submit">Create my account</button>
                </form>
                <p class="gb-muted gb-again">Have a guest account? <a href="<?= GB_HERE ?>">Sign in as a guest</a>. By continuing you agree to our <a href="terms-of-service">terms</a> and <a href="privacy-policy">privacy policy</a>.</p>
            </div>
        </section>
    <?php else: ?>
        <section class="card gb-narrow">
            <img class="gb-form-logo" src="<?= gb_e(ims_brand()['logo']) ?>" alt="<?= gb_e(ims_brand()['name']) ?>" onerror="this.remove()">
            <div class="card-header"><h2>Sign in as a guest</h2></div>
            <div class="card-body">
                <p>Enter your email and we will send you a code. There is no password to remember.</p>
                <form method="post" action="<?= GB_HERE ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="sign_in">
                    <div class="form-group"><label for="f-email">Email</label><input class="form-control" type="email" id="f-email" name="email" autocomplete="email" maxlength="190" required></div>
                    <button class="btn btn-primary btn-block" type="submit">Send me a code</button>
                </form>
                <p class="gb-muted gb-again">First time here? <a href="<?= GB_HERE ?>?join=1">Create a guest account</a>. Member of the hub? <a href="login">Sign in here</a>.</p>
            </div>
        </section>
    <?php endif;
    gb_page_end();
    return;
endif;

$settings = gb_settings($conn);
$bookings = gb_rows($conn, 'SELECT b.*, g.pay_by, g.receipt_file, g.receipt_note FROM guest_bookings g JOIN space_bookings b ON b.booking_id = g.booking_id
    WHERE g.guest_id = ? ORDER BY b.booking_date DESC, b.start_time DESC LIMIT 100', 'i', [(int)$guest['guest_id']]);
?>
    <h1>My bookings</h1>
    <p class="gb-lead">Signed in as <?= gb_e($guest['full_name']) ?>, <?= gb_e($guest['email']) ?>. <a href="services">Book a space</a></p>
    <?php if (!empty($guest['member_id'])): ?><div class="alert alert-info" role="status"><i class="fas fa-circle-info" aria-hidden="true"></i> <span>You are a member now. Your earlier guest bookings stay here. For new bookings, <a href="login">sign in as a member</a>.</span></div><?php endif; ?>
    <?php if (!$bookings): ?><?= auth_alert('info', 'You have no bookings yet.') ?><?php endif; ?>
    <?php foreach ($bookings as $b): $id = (int)$b['booking_id']; [$label, $class] = gb_status($b); ?>
        <article class="card gb-booking">
            <div class="card-header"><h2><?= gb_e(html_entity_decode((string)$b['space_name'], ENT_QUOTES)) ?></h2><span class="status-pill <?= $class ?>"><?= $label ?></span></div>
            <div class="card-body">
                <p><strong><?= date('l j F Y', strtotime($b['booking_date'])) ?></strong>, <?= gb_time($b['start_time']) ?> to <?= gb_time($b['end_time']) ?><br>
                    Booking <?= $id ?>, <?= (int)$b['number_of_attendees'] ?> people, <strong><?= gb_money($b['booking_amount']) ?></strong></p>
                <?php if ($b['booking_status'] === 'Cancelled' && !empty($b['cancellation_reason'])): ?><p class="gb-muted"><?= gb_e(html_entity_decode((string)$b['cancellation_reason'], ENT_QUOTES)) ?></p><?php endif; ?>
                <?php if ($b['booking_status'] === 'Rejected' && !empty($b['rejection_reason'])): ?><p class="gb-muted"><?= gb_e($b['rejection_reason']) ?></p><?php endif; ?>
                <?php if (!empty($b['receipt_file'])): ?><p class="gb-muted"><a href="<?= GB_HERE ?>?receipt=<?= $id ?>" target="_blank" rel="noopener"><i class="fas fa-receipt" aria-hidden="true"></i> Your receipt</a></p><?php endif; ?>
                <?php if (gb_can_pay($b)): ?>
                    <div class="gb-pay">
                        <?php if (empty($b['receipt_file'])): ?>
                            <?php if (!empty($b['receipt_note'])): ?><?= auth_alert('danger', 'We could not accept your last receipt: ' . $b['receipt_note']) ?><?php endif; ?>
                            <?php if (!empty($b['pay_by'])): ?><p><strong>Pay by <?= gb_when($b['pay_by']) ?></strong>, or the booking will be cancelled.</p><?php endif; ?>
                            <p class="gb-text"><?= gb_e($settings['payment_details']) ?></p>
                            <p>Use <strong>Booking <?= $id ?></strong> as the payment reference.</p>
                        <?php endif; ?>
                        <details<?= empty($b['receipt_file']) ? ' open' : '' ?>>
                            <summary><?= empty($b['receipt_file']) ? 'Upload your receipt' : 'Send a different receipt' ?></summary>
                            <form method="post" action="<?= GB_HERE ?>" enctype="multipart/form-data">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="receipt"><input type="hidden" name="booking_id" value="<?= $id ?>">
                                <div class="gb-pair">
                                    <div class="form-group"><label for="m-<?= $id ?>">How did you pay?</label><select class="form-control" id="m-<?= $id ?>" name="payment_method" required><option value="">Choose</option><?php foreach (GB_METHODS as $m): ?><option><?= $m ?></option><?php endforeach; ?></select></div>
                                    <div class="form-group"><label for="r-<?= $id ?>">Transaction ID or reference</label><input class="form-control" id="r-<?= $id ?>" name="payment_reference" maxlength="150" required></div>
                                </div>
                                <div class="form-group"><label for="u-<?= $id ?>">Receipt (PDF, JPG or PNG, up to 5 MB)</label><input class="form-control" type="file" id="u-<?= $id ?>" name="receipt" accept=".pdf,.jpg,.jpeg,.png" required></div>
                                <button class="btn btn-primary" type="submit"><i class="fas fa-upload" aria-hidden="true"></i> Send receipt</button>
                            </form>
                        </details>
                    </div>
                <?php endif; ?>
                <?php if (gb_can_cancel($b)): ?>
                    <details class="gb-pay"><summary>Cancel this booking</summary>
                        <?php if (trim($settings['refund_policy']) !== ''): ?><p class="gb-muted gb-text"><?= gb_e($settings['refund_policy']) ?></p><?php endif; ?>
                        <form method="post" action="<?= GB_HERE ?>"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="booking_id" value="<?= $id ?>"><button class="btn btn-danger" type="submit">Yes, cancel it</button></form>
                    </details>
                <?php endif; ?>
            </div>
        </article>
    <?php endforeach;
gb_page_end();
