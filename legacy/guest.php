<?php
declare(strict_types=1);

/* /guest: where people without an account start, from the login page and the phone app. */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/guest-bookings.php';
require_once __DIR__ . '/includes/guest-layout.php';

$settings = gb_settings($conn);
$guest = gb_guest($conn);
$open = $settings['enabled'] === '1';

// Only what works now. Earlier guests can still reach their bookings while booking is closed.
$choices = [];
if ($open && gb_spaces($conn, $settings)) {
    $choices[] = ['services', 'fa-door-open', 'Book a space', 'See our spaces and prices, and choose a day and time.'];
}
if ($open || $guest || (gb_ready($conn) && gb_rows($conn, 'SELECT booking_id FROM guest_bookings LIMIT 1'))) {
    $choices[] = ['my-guest-bookings', 'fa-calendar-check', 'My bookings', 'See a booking, how to pay, or send your receipt.'];
}
$choices[] = ['visitor-register', 'fa-id-badge', 'I am visiting today', 'Sign in as a visitor when you arrive.'];

gb_page_start('Welcome', 'guest', $guest);
?>
    <section class="card gb-narrow">
        <img class="gb-form-logo" src="<?= gb_e(ims_brand()['logo']) ?>" alt="<?= gb_e(ims_brand()['name']) ?>" onerror="this.remove()">
        <div class="card-body">
            <h1 class="gb-center">Welcome</h1>
            <p class="gb-lead gb-center">What would you like to do? You do not need an account.</p>
            <?php foreach ($choices as [$href, $icon, $label, $hint]): ?>
                <a class="gb-choice" href="<?= $href ?>">
                    <i class="fas <?= $icon ?>" aria-hidden="true"></i>
                    <span><strong><?= $label ?></strong><small><?= $hint ?></small></span>
                    <i class="fas fa-chevron-right" aria-hidden="true"></i>
                </a>
            <?php endforeach; ?>
            <p class="gb-muted gb-center gb-again">Member or staff? <a href="login">Sign in here</a>.</p>
        </div>
    </section>
<?php
gb_page_end();
