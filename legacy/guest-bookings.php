<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Guest bookings for staff (see includes/guest-bookings.php)
|--------------------------------------------------------------------------
| view=bookings  guest bookings: receipts to check, mark as paid
| view=guests    everyone with a guest account; make a guest a member
| view=settings  open or close guest booking, spaces, payment details, rules
| Requests are approved or rejected on /manage-bookings like any other booking.
*/

ob_start();
$page_title = 'Guest Bookings';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/event-summary.php';
require_once __DIR__ . '/includes/guest-bookings.php';
require_login();

if (!ims_allowed('guest_bookings.view', ['Administrator', 'Operations/Admin', 'Finance', 'Accountant'], 'Open the Guest Bookings page')) {
    $_SESSION['notification'] = ['message' => 'You do not have access to Guest Bookings.', 'type' => 'danger'];
    header('Location: dashboard');
    exit;
}
$canPay = ims_allowed('guest_bookings.payments', ['Administrator', 'Operations/Admin', 'Finance', 'Accountant'], 'Confirm guest booking payments');
$canSettings = ims_allowed('guest_bookings.settings', ['Administrator', 'Operations/Admin'], 'Change guest booking settings');
$canApprove = ims_allowed('bookings.manage', ['Administrator', 'Operations/Admin'], 'Open the Manage Bookings page');

$canMember = ims_allowed('hub_operations.manage', ['Administrator', 'Operations/Admin'], 'Add and edit hub members, subscriptions and receipts');

$go = static function (string $to, string $message, string $type = 'success'): never {
    $_SESSION['notification'] = ['message' => $message, 'type' => $type];
    header('Location: ' . $to, true, 303);
    exit;
};

if (!gb_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="alert alert-warning">Guest booking could not be set up in the database. Please ask IT to run database/migrations/2026_12_23_guest_bookings.sql and check the error log.</div>';
    include 'includes/footer.php';
    exit;
}
gb_expire($conn);

if (isset($_GET['receipt'])) {
    gb_send_receipt(gb_booking($conn, (int)$_GET['receipt']));
}

$settings = gb_settings($conn);
$view = $canSettings && ($_GET['view'] ?? '') === 'settings' ? 'settings' : (($_GET['view'] ?? '') === 'guests' ? 'guests' : 'bookings');
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_protect();
    $action = $_POST['action'] ?? '';
    $uid = (int)$_SESSION['user_id'];

    if ($action === 'make_member' && $canMember) {
        [$ok, $message] = gb_make_member($conn, (int)($_POST['guest_id'] ?? 0), $_POST, $uid);
        $go('guest-bookings?view=guests' . ($ok ? '' : '&make=' . (int)($_POST['guest_id'] ?? 0)), $message, $ok ? 'success' : 'danger');
    }

    if (in_array($action, ['paid', 'refuse_receipt'], true) && $canPay) {
        $b = gb_booking($conn, (int)($_POST['booking_id'] ?? 0));
        if (!$b || $b['booking_status'] !== 'Confirmed' || $b['payment_status'] === 'Paid') {
            $go('guest-bookings', 'This booking is no longer waiting for payment.', 'danger');
        }
        $id = (int)$b['booking_id'];
        if ($action === 'paid') {
            if (gb_run($conn, "UPDATE space_bookings SET payment_status = 'Paid' WHERE booking_id = ? AND booking_status = 'Confirmed'", 'i', [$id]) < 1) {
                $go('guest-bookings', 'The payment could not be saved. Please try again.', 'danger');
            }
            gb_run($conn, 'UPDATE guest_bookings SET paid_by = ?, paid_at = ? WHERE booking_id = ?', 'isi', [$uid, date('Y-m-d H:i:s'), $id]);
            log_action($uid, 'Guest Booking Paid', 'space_bookings', $id, "Marked guest booking $id as paid");
            gb_mail($b, 'Payment received: booking confirmed', 'Thank you. We have received your payment and your booking is confirmed. When you arrive, sign in on the visitor page: choose "I have a booking", then enter booking number ' . $id . ' and your phone number.');
            $go('guest-bookings', "Booking $id is marked as paid. The guest has been emailed.");
        }
        $note = gb_clean($_POST['note'] ?? '', 500);
        if (empty($b['receipt_file']) || $note === '') {
            $go('guest-bookings', 'Please say what is wrong with the receipt.', 'danger');
        }
        $payBy = gb_pay_by($b, $settings);
        if (gb_run($conn, 'UPDATE guest_bookings SET receipt_file = NULL, receipt_note = ?, pay_by = ? WHERE booking_id = ? AND receipt_file = ?', 'ssis', [$note, $payBy, $id, $b['receipt_file']]) < 1) {
            $go('guest-bookings', 'The receipt has changed. Please look at it again.', 'danger');
        }
        @unlink(gb_receipt_dir() . '/' . basename((string)$b['receipt_file']));
        log_action($uid, 'Guest Receipt Refused', 'space_bookings', $id, "Refused the receipt of guest booking $id: $note");
        gb_mail($b, 'Please send your receipt again', 'We could not accept your receipt: ' . $note . ' Please upload a correct one by ' . gb_when($payBy) . '.', $settings['payment_details']);
        $go('guest-bookings', 'The guest has been asked for a new receipt.');
    }

    if ($action === 'settings' && $canSettings) {
        $text = static fn(string $k): string => trim(str_replace("\r\n", "\n", is_string($_POST[$k] ?? null) ? $_POST[$k] : ''));
        $settings = array_merge($settings, [
            'enabled' => isset($_POST['enabled']) ? '1' : '0',
            'spaces' => implode(',', array_filter(array_map('intval', (array)($_POST['spaces'] ?? [])))),
            'pay_hours' => (string)max(1, min(168, (int)$text('pay_hours'))),
            'max_open' => (string)max(1, min(20, (int)$text('max_open'))),
            'days_ahead' => (string)max(1, min(365, (int)$text('days_ahead'))),
            'open_from' => $text('open_from'), 'open_to' => $text('open_to'),
            'refund_policy' => mb_substr($text('refund_policy'), 0, 2000),
        ]);
        $time = '/^([01]\d|2[0-3]):(00|30)$/';
        if (!preg_match($time, $settings['open_from']) || !preg_match($time, $settings['open_to']) || $settings['open_from'] >= $settings['open_to']) {
            $error = 'Opening and closing times must be on the hour or half hour, with closing after opening.';
        } elseif ($settings['enabled'] === '1' && $settings['payment_details'] === '') {
            $error = 'Please set the payment details before opening guest booking.';
        } elseif ($settings['enabled'] === '1' && $settings['spaces'] === '') {
            $error = 'Please choose at least one space before opening guest booking.';
        } elseif (!gb_save_settings($conn, array_diff_key($settings, ['payment_details' => 1]))) {
            $error = 'The settings could not be saved. Please try again.';
        } else {
            log_action($uid, 'Guest Booking Settings', 'guest_booking_settings', null, 'Guest booking ' . ($settings['enabled'] === '1' ? 'open' : 'closed') . ', spaces: ' . $settings['spaces']);
            $go('guest-bookings?view=settings', $settings['enabled'] === '1' ? 'Saved. Guest booking is open.' : 'Saved. Guest booking is closed.');
        }
        $view = 'settings';
    }
}

$filters = [
    'action' => ['Needs action', "(b.booking_status = 'Pending' OR (b.booking_status = 'Confirmed' AND b.payment_status <> 'Paid'))"],
    'receipts' => ['Receipts to check', "(b.booking_status = 'Confirmed' AND b.payment_status <> 'Paid' AND g.receipt_file IS NOT NULL)"],
    'coming' => ['Paid, still to come', "(b.booking_status = 'Confirmed' AND b.payment_status = 'Paid' AND b.booking_date >= CURDATE())"],
    'all' => ['All guest bookings', '1 = 1'],
];
$show = isset($filters[$_GET['show'] ?? '']) ? (string)$_GET['show'] : 'action';
$counts = gb_rows($conn, "SELECT COUNT(*) AS total, SUM(b.booking_status = 'Pending') AS pending, SUM({$filters['receipts'][1]}) AS receipts,
    SUM(b.booking_status = 'Confirmed' AND b.payment_status <> 'Paid' AND g.receipt_file IS NULL) AS unpaid, SUM({$filters['coming'][1]}) AS coming
    FROM guest_bookings g JOIN space_bookings b ON b.booking_id = g.booking_id")[0] ?? [];
$bookings = $view === 'bookings' ? gb_rows($conn, "SELECT b.*, g.pay_by, g.receipt_file, g.arrived_at, g.payment_method AS guest_payment_method, g.payment_reference AS guest_payment_reference,
    a.full_name AS guest_name, a.email AS guest_email, a.phone AS guest_phone, a.organisation
    FROM guest_bookings g JOIN space_bookings b ON b.booking_id = g.booking_id JOIN guest_accounts a ON a.guest_id = g.guest_id
    WHERE {$filters[$show][1]} ORDER BY b.booking_date " . ($show === 'all' ? 'DESC' : 'ASC') . ', b.start_time LIMIT 300') : [];

include 'includes/header.php';
?>
<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-user-clock" aria-hidden="true"></i> Guest Bookings</h1>
            <p>Space bookings from people who are not members. Guest booking is <strong><?= $settings['enabled'] === '1' && !$error ? 'open' : 'closed' ?></strong>.</p>
        </div>
        <div class="hero-actions">
            <a class="btn btn-secondary" href="services" target="_blank" rel="noopener"><i class="fas fa-up-right-from-square" aria-hidden="true"></i> See the guest page</a>
            <?php if ($canApprove): ?><a class="btn btn-primary" href="manage-bookings?status=Pending"><i class="fas fa-calendar-check" aria-hidden="true"></i> Approve requests</a><?php endif; ?>
        </div>
    </div>
    <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= gb_e($error) ?></div><?php endif; ?>

    <div class="tab-shell"><nav class="tab-nav" aria-label="Guest booking views">
        <a class="tab-btn<?= $view === 'bookings' ? ' active' : '' ?>" href="guest-bookings"<?= $view === 'bookings' ? ' aria-current="page"' : '' ?>><i class="fas fa-calendar-check" aria-hidden="true"></i> Bookings</a>
        <a class="tab-btn<?= $view === 'guests' ? ' active' : '' ?>" href="guest-bookings?view=guests"<?= $view === 'guests' ? ' aria-current="page"' : '' ?>><i class="fas fa-users" aria-hidden="true"></i> Guests</a>
        <?php if ($canSettings): ?><a class="tab-btn<?= $view === 'settings' ? ' active' : '' ?>" href="guest-bookings?view=settings"<?= $view === 'settings' ? ' aria-current="page"' : '' ?>><i class="fas fa-gear" aria-hidden="true"></i> Settings</a><?php endif; ?>
    </nav></div>

<?php if ($view === 'bookings'): ?>
    <div class="stats-grid">
        <?= evs_stat_card('fa-hourglass-half', 'amber', 'Waiting for approval', (int)($counts['pending'] ?? 0)) ?>
        <?= evs_stat_card('fa-receipt', 'blue', 'Receipts to check', (int)($counts['receipts'] ?? 0)) ?>
        <?= evs_stat_card('fa-clock', 'red', 'Waiting for payment', (int)($counts['unpaid'] ?? 0)) ?>
        <?= evs_stat_card('fa-circle-check', 'green', 'Paid, still to come', (int)($counts['coming'] ?? 0)) ?>
    </div>
    <div class="card">
        <div class="card-body">
            <form method="GET" action="guest-bookings" class="filters-bar">
                <select name="show" class="form-control" aria-label="Show" onchange="this.form.submit()"><?php foreach ($filters as $key => [$label]): ?><option value="<?= $key ?>"<?= $show === $key ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select>
                <noscript><button class="btn btn-secondary" type="submit">Show</button></noscript>
            </form>
        </div>
        <?php if (!$bookings): ?><div class="card-body"><p>No guest bookings here.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table data-table"<?= sd_list('space_booking') ?>>
            <thead><tr><th>Booking</th><th>Guest</th><th>Space</th><th>Date and time</th><th>Status and payment</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($bookings as $b): $id = (int)$b['booking_id']; [$label, $class] = gb_status($b); $due = $b['booking_status'] === 'Confirmed' && $b['payment_status'] !== 'Paid'; ?>
                <tr<?= sd_row('space_booking', $b) ?>>
                    <td><?= $id ?></td>
                    <td><strong><?= gb_e($b['guest_name']) ?></strong><?= $b['organisation'] ? '<br>' . gb_e($b['organisation']) : '' ?><br><small><?= gb_e($b['guest_phone']) ?><br><?= gb_e($b['guest_email']) ?></small></td>
                    <td><?= gb_e(html_entity_decode((string)$b['space_name'], ENT_QUOTES)) ?><br><small><?= gb_e($b['purpose']) ?></small></td>
                    <td><?= date('D j M Y', strtotime($b['booking_date'])) ?><br><small><?= gb_time($b['start_time']) ?> to <?= gb_time($b['end_time']) ?></small></td>
                    <td><span class="status-pill <?= $class ?>"><?= $label ?></span><br><strong><?= gb_money($b['booking_amount']) ?></strong><br><?php if ($b['receipt_file']): ?><a href="guest-bookings?receipt=<?= $id ?>" target="_blank" rel="noopener"><i class="fas fa-receipt" aria-hidden="true"></i> Receipt</a><br><small><?= gb_e($b['guest_payment_method']) ?>, <?= gb_e($b['guest_payment_reference']) ?></small><?php elseif ($due && $b['pay_by']): ?><small>Pay by <?= date('j M, g:i A', strtotime($b['pay_by'])) ?></small><?php endif; ?><?php if ($b['arrived_at']): ?><br><small><i class="fas fa-person-walking" aria-hidden="true"></i> Arrived <?= date('j M, g:i A', strtotime($b['arrived_at'])) ?></small><?php endif; ?></td>
                    <td>
                        <?php if ($due && $canPay): ?>
                            <form method="post" action="guest-bookings" onsubmit="return confirm('Mark booking <?= $id ?> as paid? The guest will be emailed.')"><?= csrf_field() ?><input type="hidden" name="action" value="paid"><input type="hidden" name="booking_id" value="<?= $id ?>"><button class="btn btn-success btn-sm" type="submit"><i class="fas fa-check" aria-hidden="true"></i> Mark as paid</button></form>
                            <?php if ($b['receipt_file']): ?><details><summary>Receipt is wrong</summary><form method="post" action="guest-bookings"><?= csrf_field() ?><input type="hidden" name="action" value="refuse_receipt"><input type="hidden" name="booking_id" value="<?= $id ?>"><input class="form-control" name="note" maxlength="500" required aria-label="What is wrong with the receipt" placeholder="What is wrong?"><button class="btn btn-danger btn-sm" type="submit">Ask for a new one</button></form></details><?php endif; ?>
                        <?php elseif ($b['booking_status'] === 'Pending' && $canApprove): ?><a class="btn btn-primary btn-sm" href="manage-bookings?status=Pending">Approve or reject</a>
                        <?php else: ?>-<?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </div>
<?php elseif ($view === 'guests'):
    require_once __DIR__ . '/includes/hub-member-create.php';
    $guests = gb_rows($conn, 'SELECT a.*, m.membership_number, (SELECT COUNT(*) FROM guest_bookings g WHERE g.guest_id = a.guest_id) AS bookings
        FROM guest_accounts a LEFT JOIN members m ON m.member_id = a.member_id ORDER BY a.created_at DESC, a.guest_id DESC LIMIT 500'); ?>
    <?php $a = $canMember ? (gb_rows($conn, 'SELECT * FROM guest_accounts WHERE guest_id = ?', 'i', [(int)($_GET['make'] ?? 0)])[0] ?? null) : null;
    if ($a && empty($a['member_id'])): ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-user-check" aria-hidden="true"></i> Make <?= gb_e($a['full_name']) ?> a member</h3></div>
        <div class="card-body">
            <p>A login is made for <strong><?= gb_e($a['email']) ?></strong> and emailed to them. If that email is already a member here, the guest account is linked to it instead.</p>
            <form method="post" action="guest-bookings?view=guests">
                <?= csrf_field() ?><input type="hidden" name="action" value="make_member"><input type="hidden" name="guest_id" value="<?= (int)$a['guest_id'] ?>">
                <div class="form-row">
                    <div class="form-group"><label for="m-type">Type</label><select class="form-control" id="m-type" name="member_type" required><?php foreach (HUBMEM_TYPES as $t): ?><option<?= $t === ($a['organisation'] ? 'Startup' : 'Individual') ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label for="m-co">Company</label><input class="form-control" id="m-co" name="company_name" maxlength="190" value="<?= gb_e($a['organisation'] ?? '') ?>"><small>Needed for a startup or corporate</small></div>
                    <div class="form-group"><label for="m-plan">Plan</label><select class="form-control" id="m-plan" name="subscription_plan" required><?php foreach (HUBMEM_PLANS as $t): ?><option<?= $t === 'Monthly' ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label for="m-start">Start date</label><input class="form-control" type="date" id="m-start" name="subscription_start_date" required value="<?= date('Y-m-d') ?>"></div>
                    <div class="form-group"><label for="m-end">End date</label><input class="form-control" type="date" id="m-end" name="subscription_end_date" required value="<?= date('Y-m-d', strtotime('+1 month')) ?>"></div>
                </div>
                <button class="btn btn-primary" type="submit"><i class="fas fa-user-check" aria-hidden="true"></i> Make member</button>
                <a class="btn btn-secondary" href="guest-bookings?view=guests">Cancel</a>
            </form>
        </div>
    </div>
    <?php endif; ?>
    <div class="card">
        <div class="card-body"><p>People who created a guest account, newest first. When someone joins the community, make them a member: they get their own login by email, and you can manage them in Hub Operations.</p></div>
        <?php if (!$guests): ?><div class="card-body"><p>No guests yet.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table data-table"<?= sd_list('guest') ?>>
            <thead><tr><th>Guest</th><th>Contact</th><th>Joined</th><th>Last sign-in</th><th>Bookings</th><th>Member</th></tr></thead>
            <tbody>
            <?php foreach ($guests as $a): $gid = (int)$a['guest_id']; ?>
                <tr<?= sd_row('guest', $a) ?>>
                    <td><strong><?= gb_e($a['full_name']) ?></strong><?= $a['organisation'] ? '<br>' . gb_e($a['organisation']) : '' ?></td>
                    <td><?= gb_e($a['email']) ?><br><small><?= gb_e($a['phone']) ?></small></td>
                    <td><?= date('j M Y', strtotime($a['created_at'])) ?></td>
                    <td><?= $a['last_login_at'] ? date('j M Y', strtotime($a['last_login_at'])) : '-' ?></td>
                    <td><?= (int)$a['bookings'] ?></td>
                    <td>
                        <?php if ($a['member_id']): ?><span class="status-pill status-completed">Member <?= gb_e($a['membership_number'] ?? '') ?></span>
                        <?php elseif ($canMember): ?>
                            <span data-row-menu><a class="btn btn-secondary btn-sm" href="guest-bookings?view=guests&amp;make=<?= $gid ?>"><i class="fas fa-user-check" aria-hidden="true"></i> Make member</a></span>
                        <?php else: ?>-<?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </div>
<?php else:
    $all = gb_rows($conn, 'SELECT * FROM space_availability ORDER BY space_type, space_name');
    // First visit: suggest the rooms people book for a few hours, not offices and desks.
    $ticked = gb_space_ids($settings);
    $suggest = !$ticked && $settings['enabled'] !== '1' && $_SERVER['REQUEST_METHOD'] !== 'POST';
    $times = [];
    for ($m = 0; $m < 1440; $m += 30) {
        $times[] = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
    }
    ?>
    <div class="card"><div class="card-body">
        <form method="post" action="guest-bookings?view=settings" class="page-stack">
            <?= csrf_field() ?><input type="hidden" name="action" value="settings">
            <div class="check-list"><label><input type="checkbox" name="enabled" value="1"<?= $settings['enabled'] === '1' ? ' checked' : '' ?>> Guest booking is open: anyone can see the chosen spaces and ask to book</label></div>
            <fieldset style="border:0;padding:0;margin:0"><legend><strong>Spaces guests can book</strong></legend>
                <div class="check-list"><?php foreach ($all as $s): $sid = (int)$s['availability_id']; $priced = (bool)gb_types($s); ?>
                    <label><input type="checkbox" name="spaces[]" value="<?= $sid ?>"<?= in_array($sid, $ticked, true) || ($suggest && $priced && in_array($s['space_type'], ['Boardroom', 'Meeting Room', 'Event Space'], true)) ? ' checked' : '' ?>> <?= gb_e(html_entity_decode((string)$s['space_name'], ENT_QUOTES)) ?> (<?= gb_e($s['space_type']) ?><?= $priced ? '' : ', no price set, so not shown' ?><?= (int)$s['is_available'] === 1 ? '' : ', marked not available' ?>)</label>
                <?php endforeach; ?></div>
                <?php if (!$all): ?><p>There are no spaces yet. <a href="manage-space">Add a space</a>.</p><?php endif; ?>
            </fieldset>
            <div><strong>How guests pay</strong>
                <?php if ($settings['payment_details'] !== ''): ?><p style="white-space:pre-line"><?= gb_e($settings['payment_details']) ?></p><?php else: ?><p>Not set yet. Guest booking cannot open without it.</p><?php endif; ?>
                <?php if (pmd_can_edit()): ?><a class="btn btn-secondary btn-sm" href="payment-details"><i class="fas fa-pen" aria-hidden="true"></i> Set payment details</a><?php else: ?><small>An administrator or finance can change this on Payment Details.</small><?php endif; ?>
            </div>
            <div class="form-group"><label for="s-ref">Cancellation and refund rules (optional)</label><textarea class="form-control" id="s-ref" name="refund_policy" rows="4" maxlength="2000"><?= gb_e($settings['refund_policy']) ?></textarea><small>Shown before guests book and when they cancel. Guests can cancel an approved booking online until <?= GB_CANCEL_HOURS ?> hours before it starts.</small></div>
            <div class="form-row">
                <?php foreach (['open_from' => 'Earliest start', 'open_to' => 'Latest end'] as $k => $label): ?><div class="form-group"><label for="s-<?= $k ?>"><?= $label ?></label><select class="form-control" id="s-<?= $k ?>" name="<?= $k ?>"><?php foreach ($times as $t): ?><option value="<?= $t ?>"<?= $settings[$k] === $t ? ' selected' : '' ?>><?= gb_time($t) ?></option><?php endforeach; ?></select></div><?php endforeach; ?>
                <?php foreach (['pay_hours' => ['Hours to pay after approval', 168], 'max_open' => ['Unfinished bookings per guest', 20], 'days_ahead' => ['Days ahead guests can book', 365]] as $k => [$label, $max]): ?><div class="form-group"><label for="s-<?= $k ?>"><?= $label ?></label><input class="form-control" type="number" id="s-<?= $k ?>" name="<?= $k ?>" min="1" max="<?= $max ?>" required value="<?= (int)$settings[$k] ?>"></div><?php endforeach; ?>
            </div>
            <div><button class="btn btn-primary" type="submit"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save settings</button></div>
        </form>
    </div></div>
<?php endif; ?>
</div>
<?php include 'includes/footer.php';
