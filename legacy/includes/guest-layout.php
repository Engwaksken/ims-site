<?php
declare(strict_types=1);

/* Shared shell of the public guest booking pages (/guest, /services, /my-guest-bookings). */

require_once __DIR__ . '/auth-layout.php';

function gb_page_start(string $title, string $active, ?array $guest): void
{
    $brand = ims_brand();
    header('Cache-Control: private, no-store');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= gb_e($title) ?> - <?= gb_e($brand['name']) ?></title>
    <link rel="icon" href="<?= gb_e($brand['favicon']) ?>">
    <link rel="stylesheet" href="css/style.css?v=<?= (int)@filemtime(dirname(__DIR__, 2) . '/public/css/style.css') ?>">
    <?= ims_theme_style_tag($brand['theme']) ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" integrity="sha384-t1nt8BQoYMLFN5p42tRAtuAAFQaCQODekUVeKKZrEnEyp4H2R0RHFz0KWpmj7i8g" crossorigin="anonymous" referrerpolicy="no-referrer">
    <script src="js/accessibility.js"></script>
    <link rel="stylesheet" href="css/guest-bookings.css?v=<?= (int)@filemtime(dirname(__DIR__, 2) . '/public/css/guest-bookings.css') ?>">
</head>
<body class="gb-body">
    <header class="gb-top">
        <div class="gb-wrap">
            <a class="gb-brand" href="guest"><img src="<?= gb_e($brand['logo']) ?>" alt="<?= gb_e($brand['name']) ?>" onerror="this.replaceWith(this.alt)"></a>
            <nav aria-label="Main">
                <?php if ($active !== 'guest'): // that page has these as its choices ?>
                <a href="services"<?= $active === 'services' ? ' aria-current="page"' : '' ?>><i class="fas fa-door-open" aria-hidden="true"></i> Spaces</a>
                <a href="my-guest-bookings"<?= $active === 'mine' ? ' aria-current="page"' : '' ?>><i class="fas fa-calendar-check" aria-hidden="true"></i> My bookings</a>
                <?php endif; ?>
                <?php if ($guest): ?>
                    <form method="post" action="my-guest-bookings"><?= csrf_field() ?><input type="hidden" name="action" value="sign_out"><button type="submit"><i class="fas fa-right-from-bracket" aria-hidden="true"></i> Sign out</button></form>
                <?php else: ?>
                    <a href="login"><i class="fas fa-user" aria-hidden="true"></i> Member sign in</a>
                <?php endif; ?>
            </nav>
        </div>
    </header>
    <main class="gb-wrap gb-main">
    <?php
    foreach (['success', 'danger'] as $type) {
        if (!empty($_SESSION['guest_' . $type])) {
            echo auth_alert($type, (string)$_SESSION['guest_' . $type]);
            unset($_SESSION['guest_' . $type]);
        }
    }
}

function gb_page_end(): void
{
    ?>
    </main>
    <footer class="gb-wrap gb-foot"><a href="privacy-policy">Privacy policy</a> | <a href="terms-of-service">Terms</a></footer>
</body>
</html>
    <?php
}

/** The spaces guests can book, with prices. Used by /services and /enquiry. */
function gb_space_cards(array $spaces): void
{
    ?>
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
    <?php
}

/** The box for the emailed code; $action is the page that handles it. */
function gb_code_form(string $action, string $email): void
{
    ?>
    <section class="card gb-narrow">
        <img class="gb-form-logo" src="<?= gb_e(ims_brand()['logo']) ?>" alt="<?= gb_e(ims_brand()['name']) ?>" onerror="this.remove()">
        <div class="card-header"><h2>Enter your code</h2></div>
        <div class="card-body">
            <p>We are emailing a code to <strong><?= gb_e($email) ?></strong>. It works for <?= GB_CODE_MINUTES ?> minutes. If you do not see it after a minute, check your spam folder and that the address is right.</p>
            <form method="post" action="<?= gb_e($action) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="code">
                <div class="form-group">
                    <label for="gb-code">6-digit code</label>
                    <input class="form-control gb-code" id="gb-code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,8}" maxlength="8" required autofocus>
                </div>
                <button class="btn btn-primary btn-block" type="submit">Continue</button>
            </form>
            <form method="post" action="my-guest-bookings" class="gb-again">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="resend">
                <button class="btn btn-secondary btn-block" type="submit">Send a new code</button>
            </form>
            <form method="post" action="<?= gb_e($action) ?>" class="gb-again">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="start_again">
                <button class="btn btn-secondary btn-block" type="submit">Use another email or start again</button>
            </form>
        </div>
    </section>
    <?php
}

function gb_flash(string $type, string $message, string $to): never
{
    $_SESSION['guest_' . $type] = $message;
    header('Location: ' . $to);
    exit;
}
