<?php
declare(strict_types=1);

/* /services: spaces a guest can book. The logic is in includes/guest-bookings.php. */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/guest-bookings.php';
require_once __DIR__ . '/includes/guest-layout.php';

$settings = gb_settings($conn);
$spaces = gb_spaces($conn, $settings);
$space = $spaces[(int)($_GET['space'] ?? $_POST['space_id'] ?? 0)] ?? null;

// Photo of a listed space (uploads/ itself needs a login).
if (isset($_GET['photo'])) {
    $file = (string)($spaces[(int)$_GET['photo']]['space_image'] ?? '');
    $path = __DIR__ . '/uploads/spaces/' . basename($file);
    $info = $file !== '' && is_file($path) ? @getimagesize($path) : false;
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    if (!$info || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . $info['mime']);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=3600');
    readfile($path);
    exit;
}

// Taken times for the form (JSON).
if (isset($_GET['busy'])) {
    $date = is_string($_GET['date'] ?? null) ? $_GET['date'] : '';
    header('Content-Type: application/json; charset=utf-8');
    if (!$space || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        http_response_code(404);
        exit('{"busy":[]}');
    }
    gb_expire($conn);
    exit(json_encode(['busy' => gb_busy($conn, (string)$space['space_name'], $date)]));
}

$guest = gb_guest($conn);
$error = '';
$old = $_POST;

/** Saves the checked request, then goes to the bookings page or back to the form. */
$book = static function (array $guest, array $request) use ($conn, $spaces, $settings): never {
    // Checked again: the space or the time may have gone while the guest looked for the code.
    [$b, $problem] = gb_check_request($spaces, $settings, $request);
    if ($b) {
        [$id, $problem] = gb_create($conn, $guest, $spaces[$b['space_id']], $b, $settings);
        if ($id) {
            gb_flash('success', "Your request is sent. The booking number is $id. We will email you when it is approved.", 'my-guest-bookings');
        }
    }
    gb_flash('danger', (string)$problem, 'services?space=' . (int)($request['space_id'] ?? 0));
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_protect();
    $action = $_POST['action'] ?? '';
    if ($action === 'start_again') {
        unset($_SESSION['guest_pending']);
        header('Location: services');
        exit;
    }
    if ($action === 'code') {
        [$request, $error] = gb_use_code($conn, is_string($_POST['code'] ?? null) ? $_POST['code'] : '');
        $guest = gb_guest($conn);
        if (!$error && $guest) {
            $request ? $book($guest, $request) : gb_flash('success', 'You are signed in.', 'my-guest-bookings');
        }
    }
    if ($action === 'book') {
        if (!empty($guest['member_id'])) {
            gb_flash('danger', 'You are a member now. Please sign in as a member to book.', 'my-guest-bookings');
        }
        [$b, $error] = gb_check_request($spaces, $settings, $_POST);
        if ($b && $guest) {
            $book($guest, $b);
        }
        if ($b) {
            [$person, $error] = gb_check_person($_POST);
            if ($person) {
                $error = gb_send_code($conn, $person['email'], $person, $b);
                if (!$error) {
                    header('Location: services');
                    exit;
                }
            }
        }
    }
}

$pending = $guest ? null : ($_SESSION['guest_pending'] ?? null);
$value = static fn(string $k, string $default = ''): string => gb_e(is_string($old[$k] ?? null) ? $old[$k] : $default);

gb_page_start($space ? 'Book ' . $space['space_name'] : 'Spaces to book', 'services', $guest);
if ($error) {
    echo auth_alert('danger', $error);
}

if (is_array($pending) && $pending['request'] && !$space) {
    gb_code_form('services', $pending['email']);
    gb_page_end();
    return;
}

if (!$spaces): ?>
    <h1>Spaces to book</h1>
    <?= auth_alert('info', 'Online booking for guests is not open at the moment. Please contact us to book a space.') ?>
<?php elseif (!$space): ?>
    <h1>Book a space</h1>
    <p class="gb-lead">Choose a space, pick a free time and send your request. No account is needed to look around. Members can <a href="login">sign in</a> to book as a member.</p>
    <div class="gb-grid">
        <?php foreach ($spaces as $id => $s): ?>
            <article class="card gb-space">
                <div class="gb-photo"><?php if (!empty($s['space_image'])): ?><img src="services?photo=<?= $id ?>" alt="" loading="lazy" onerror="this.remove()"><?php else: ?><i class="fas fa-door-open" aria-hidden="true"></i><?php endif; ?></div>
                <div class="card-body">
                    <h2><?= gb_e(html_entity_decode((string)$s['space_name'], ENT_QUOTES)) ?></h2>
                    <p class="gb-muted"><?= gb_e($s['space_type']) ?>, up to <?= (int)$s['capacity'] ?> people</p>
                    <?php if (trim((string)($s['amenities'] ?? '')) !== ''): ?><p class="gb-muted"><?= gb_e(html_entity_decode((string)$s['amenities'], ENT_QUOTES)) ?></p><?php endif; ?>
                    <ul class="gb-prices"><?php foreach (gb_types($s) as $t => $price): ?><li><span><?= GB_TYPES[$t] ?></span><strong><?= gb_money($price) ?></strong></li><?php endforeach; ?></ul>
                    <a class="btn btn-primary btn-block" href="services?space=<?= $id ?>">Check times and book</a>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php else:
    $types = gb_types($space);
    $times = [];
    for ($t = strtotime($settings['open_from']); $t <= strtotime($settings['open_to']); $t += 1800) {
        $times[] = date('H:i', $t);
    }
    $options = static function (string $name, string $selected) use ($times): string {
        $html = '<option value="">Choose</option>';
        foreach ($name === 'start_time' ? array_slice($times, 0, -1) : array_slice($times, 1) as $t) {
            $html .= '<option value="' . $t . '"' . ($t === $selected ? ' selected' : '') . '>' . gb_time($t) . '</option>';
        }
        return $html;
    };
    ?>
    <h1><?= gb_e(html_entity_decode((string)$space['space_name'], ENT_QUOTES)) ?></h1>
    <p class="gb-lead"><?= gb_e($space['space_type']) ?>, up to <?= (int)$space['capacity'] ?> people. <a href="services">See all spaces</a></p>
    <form method="post" action="services?space=<?= (int)$space['availability_id'] ?>" id="gb-form" class="gb-two"
          data-prices="<?= gb_e(json_encode($types)) ?>" data-hours="<?= gb_e(json_encode(SBG_TYPE_HOURS)) ?>" data-close="<?= gb_e($settings['open_to']) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="book">
        <input type="hidden" name="space_id" value="<?= (int)$space['availability_id'] ?>">
        <section class="card">
            <div class="card-header"><h2>When do you need it?</h2></div>
            <div class="card-body">
                <div class="gb-pair">
                    <div class="form-group"><label for="f-type">How long</label><select class="form-control" id="f-type" name="booking_type" required><?php foreach ($types as $t => $price): ?><option value="<?= $t ?>"<?= $value('booking_type') === $t ? ' selected' : '' ?>><?= GB_TYPES[$t] ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label for="f-date">Date</label><input class="form-control" type="date" id="f-date" name="booking_date" required min="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d', strtotime('+' . (int)$settings['days_ahead'] . ' days')) ?>" value="<?= $value('booking_date') ?>"></div>
                    <div class="form-group"><label for="f-start">Start</label><select class="form-control" id="f-start" name="start_time" required><?= $options('start_time', $value('start_time')) ?></select></div>
                    <div class="form-group" id="f-end-box"><label for="f-end">End</label><select class="form-control" id="f-end" name="end_time"><?= $options('end_time', $value('end_time')) ?></select></div>
                </div>
                <p class="gb-muted" id="gb-busy" role="status" aria-live="polite">Choose a date to see which times are taken.</p>
                <div class="gb-total"><span id="gb-span">Total</span><strong id="gb-amount">-</strong></div>
                <div class="gb-pair">
                    <div class="form-group"><label for="f-people">Number of people</label><input class="form-control" type="number" id="f-people" name="attendees" min="1" max="<?= (int)$space['capacity'] ?>" required value="<?= $value('attendees') ?>"></div>
                    <div class="form-group"><label for="f-purpose">What is it for?</label><input class="form-control" id="f-purpose" name="purpose" maxlength="250" required value="<?= $value('purpose') ?>"></div>
                </div>
                <div class="form-group"><label for="f-notes">Anything else we should know? (optional)</label><textarea class="form-control" id="f-notes" name="notes" rows="2" maxlength="500"><?= $value('notes') ?></textarea></div>
            </div>
        </section>
        <section class="card">
            <div class="card-header"><h2>Your details</h2></div>
            <div class="card-body">
                <?php if ($guest): ?>
                    <p>Booking as <strong><?= gb_e($guest['full_name']) ?></strong><br><?= gb_e($guest['email']) ?><br><?= gb_e($guest['phone']) ?></p>
                <?php else: ?>
                    <div class="form-group"><label for="f-name">Full name</label><input class="form-control" id="f-name" name="full_name" autocomplete="name" maxlength="150" required value="<?= $value('full_name') ?>"></div>
                    <div class="form-group"><label for="f-email">Email</label><input class="form-control" type="email" id="f-email" name="email" autocomplete="email" maxlength="190" required value="<?= $value('email') ?>"></div>
                    <div class="form-group"><label for="f-phone">Phone</label><input class="form-control" type="tel" id="f-phone" name="phone" autocomplete="tel" maxlength="20" required value="<?= $value('phone') ?>"></div>
                    <div class="form-group"><label for="f-org">Organisation (optional)</label><input class="form-control" id="f-org" name="organisation" autocomplete="organization" maxlength="150" value="<?= $value('organisation') ?>"></div>
                <?php endif; ?>
                <p class="gb-muted">Do not pay yet. We check your request first, then email you how to pay. You will have <?= (int)$settings['pay_hours'] ?> hours to pay, or until the booking starts if that is sooner.</p>
                <?php if (trim($settings['refund_policy']) !== ''): ?><p class="gb-muted gb-text"><strong>Cancelling:</strong> <?= gb_e($settings['refund_policy']) ?></p><?php endif; ?>
                <br><button class="btn btn-primary btn-block" type="submit" id="gb-send"><?= $guest ? 'Send booking request' : 'Continue' ?></button>
            </div>
        </section>
    </form>
    <script src="js/guest-booking.js"></script>
<?php endif;
gb_page_end();
