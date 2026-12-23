<?php
declare(strict_types=1);

/* /enquiry: ask the hub a question without an account. ?about=space|tour|partnership|programme|other
   chooses the subject, for links from the public website. Logic: includes/enquiries.php. */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/enquiries.php';
require_once __DIR__ . '/includes/guest-layout.php';

$guest = gb_guest($conn);
$settings = gb_settings($conn);
$canBook = $settings['enabled'] === '1' && gb_spaces($conn, $settings);
$error = '';
$old = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_protect();
    $old = $_POST;
    if ($guest) {
        $old = array_intersect_key($guest, array_flip(['full_name', 'email', 'phone', 'organisation'])) + $old;
    }
    if (trim(is_string($_POST['website'] ?? null) ? $_POST['website'] : 'x') !== '') {
        // Only programs fill in the hidden box. Look the same as when it worked.
        gb_flash('success', 'Thank you. We have your question and will answer by email.', 'enquiry?sent=1');
    }
    [$enquiry, $error] = enq_check($old);
    $error = $enquiry ? enq_create($conn, $enquiry) : $error;
    if (!$error) {
        gb_flash('success', 'Thank you. We have your question and will answer by email.', 'enquiry?sent=1');
    }
}
$was = static fn(string $k): string => gb_e(is_string($old[$k] ?? null) ? $old[$k] : '');
$topic = is_string($old['topic'] ?? null) ? $old['topic'] : (is_string($_GET['about'] ?? null) ? $_GET['about'] : '');

gb_page_start('Ask us a question', 'guest', $guest);
if ($error) {
    echo auth_alert('danger', $error);
}
if (isset($_GET['sent']) && !$error): ?>
    <p><a class="btn btn-primary" href="guest">Back to the start</a></p>
<?php else: ?>
    <section class="card gb-narrow">
        <img class="gb-form-logo" src="<?= gb_e(ims_brand()['logo']) ?>" alt="<?= gb_e(ims_brand()['name']) ?>" onerror="this.remove()">
        <div class="card-header"><h2>Ask us a question</h2></div>
        <div class="card-body">
            <p>Tell us what you need and we will answer by email.<?php if ($canBook): ?> To book a boardroom or event space, <a href="services">see the spaces</a>.<?php endif; ?></p>
            <form method="post" action="enquiry" id="enq-form">
                <?= csrf_field() ?>
                <div class="form-group"><label for="q-topic">What is it about?</label><select class="form-control" id="q-topic" name="topic" required><option value="">Choose</option><?php foreach (ENQ_TOPICS as $k => $label): ?><option value="<?= $k ?>"<?= $topic === $k ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div>
                <div class="form-group" id="q-date-box"><label for="q-date">Day you would like to visit (for a tour, optional)</label><input class="form-control" type="date" id="q-date" name="preferred_date" min="<?= date('Y-m-d') ?>" value="<?= $was('preferred_date') ?>"></div>
                <div class="form-group"><label for="q-message">Your question</label><textarea class="form-control" id="q-message" name="message" rows="5" maxlength="4000" required><?= $was('message') ?></textarea></div>
                <?php if ($guest): ?>
                    <p>We will answer <strong><?= gb_e($guest['full_name']) ?></strong> at <?= gb_e($guest['email']) ?>.</p>
                <?php else: ?>
                    <div class="form-group"><label for="q-name">Full name</label><input class="form-control" id="q-name" name="full_name" autocomplete="name" maxlength="150" required value="<?= $was('full_name') ?>"></div>
                    <div class="form-group"><label for="q-email">Email</label><input class="form-control" type="email" id="q-email" name="email" autocomplete="email" maxlength="190" required value="<?= $was('email') ?>"></div>
                    <div class="form-group"><label for="q-phone">Phone</label><input class="form-control" type="tel" id="q-phone" name="phone" autocomplete="tel" maxlength="20" required value="<?= $was('phone') ?>"></div>
                    <div class="form-group"><label for="q-org">Organisation (optional)</label><input class="form-control" id="q-org" name="organisation" autocomplete="organization" maxlength="150" value="<?= $was('organisation') ?>"></div>
                <?php endif; ?>
                <div class="form-group"><label for="q-heard">How did you hear about us? (optional)</label><input class="form-control" id="q-heard" name="heard_from" maxlength="150" value="<?= $was('heard_from') ?>"></div>
                <div style="position:absolute;left:-9999px" aria-hidden="true"><label for="q-website">Leave this empty</label><input id="q-website" name="website" tabindex="-1" autocomplete="off"></div>
                <button class="btn btn-primary btn-block" type="submit">Send my question</button>
            </form>
            <p class="gb-muted gb-again">We use your details only to answer you. See our <a href="privacy-policy">privacy policy</a>.</p>
        </div>
    </section>
    <script>
    (function () {
        var topic = document.getElementById('q-topic'), box = document.getElementById('q-date-box');
        function show() { box.hidden = topic.value !== 'tour'; }
        topic.addEventListener('change', show);
        show();
    })();
    </script>
<?php endif;
gb_page_end();
