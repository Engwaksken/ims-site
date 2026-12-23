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
        gb_flash('success', 'Thank you. We have your question and will answer by email.', 'enquiry');
    }
    [$enquiry, $error] = enq_check($old);
    $error = $enquiry ? enq_create($conn, $enquiry) : $error;
    if (!$error) {
        gb_flash('success', 'Thank you. We have your question and will answer by email.', 'enquiry');
    }
}
$was = static fn(string $k): string => gb_e(is_string($old[$k] ?? null) ? $old[$k] : '');
$topic = is_string($old['topic'] ?? null) ? $old['topic'] : (is_string($_GET['about'] ?? null) ? $_GET['about'] : '');

// Shown inside the form, so take it before the page prints it at the top.
$done = (string)($_SESSION['guest_success'] ?? '');
unset($_SESSION['guest_success']);

gb_page_start('Ask us a question', 'guest', $guest);
?>
    <section class="card gb-narrow" id="enq-card">
        <img class="gb-form-logo" src="<?= gb_e(ims_brand()['logo']) ?>" alt="<?= gb_e(ims_brand()['name']) ?>" onerror="this.remove()">
        <div class="card-header"><h2>Ask us a question</h2></div>
        <div class="card-body">
            <p>Tell us what you need and we will answer by email.<?php if ($canBook): ?> To book a boardroom or event space, <a href="services">see the spaces</a>.<?php endif; ?></p>
            <div id="enq-message" tabindex="-1" style="margin-top:14px;outline:0"><?= $error ? auth_alert('danger', $error) : ($done !== '' ? auth_alert('success', $done) : '') ?></div>
            <form method="post" action="enquiry" id="enq-form">
                <?= csrf_field() ?>
                <div class="form-group"><label for="q-topic">What is it about?</label><select class="form-control" id="q-topic" name="topic" required><option value="">Choose a subject</option><?php foreach (ENQ_TOPICS as $k => $label): ?><option value="<?= $k ?>"<?= $topic === $k ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div>
                <div class="form-group" id="q-date-box"><label for="q-date">Day you would like to visit (for a tour, optional)</label><input class="form-control" type="date" id="q-date" name="preferred_date" min="<?= date('Y-m-d') ?>" value="<?= $was('preferred_date') ?>"></div>
                <div class="form-group"><label for="q-message">Your question</label><textarea class="form-control" id="q-message" placeholder="For example: we are a team of four and need desks from January. What does it cost?" name="message" rows="5" maxlength="4000" required><?= $was('message') ?></textarea></div>
                <?php if ($guest): ?>
                    <p>We will answer <strong><?= gb_e($guest['full_name']) ?></strong> at <?= gb_e($guest['email']) ?>.</p>
                <?php else: ?>
                    <div class="form-group"><label for="q-name">Full name</label><input class="form-control" id="q-name" placeholder="For example: Sarah Nakato" name="full_name" autocomplete="name" maxlength="150" required value="<?= $was('full_name') ?>"></div>
                    <div class="form-group"><label for="q-email">Email</label><input class="form-control" type="email" id="q-email" placeholder="For example: sarah@example.com" name="email" autocomplete="email" maxlength="190" required value="<?= $was('email') ?>"></div>
                    <div class="form-group"><label for="q-phone">Phone</label><input class="form-control" type="tel" id="q-phone" placeholder="For example: 0772 123 456" name="phone" autocomplete="tel" maxlength="20" required value="<?= $was('phone') ?>"></div>
                    <div class="form-group"><label for="q-org">Organisation (optional)</label><input class="form-control" id="q-org" placeholder="Company, school or group" name="organisation" autocomplete="organization" maxlength="150" value="<?= $was('organisation') ?>"></div>
                <?php endif; ?>
                <div class="form-group"><label for="q-heard">How did you hear about us? (optional)</label><input class="form-control" id="q-heard" placeholder="For example: a friend or Facebook" name="heard_from" maxlength="150" value="<?= $was('heard_from') ?>"></div>
                <div style="position:absolute;left:-9999px" aria-hidden="true"><label for="q-website">Leave this empty</label><input id="q-website" name="website" tabindex="-1" autocomplete="off"></div>
                <button class="btn btn-primary btn-block" type="submit">Send my question</button>
            </form>
            <p class="gb-muted gb-again">We use your details only to answer you. See our <a href="privacy-policy">privacy policy</a>.</p>
        </div>
    </section>
    <script>
    // Sends without leaving the page. Without this script the form still works as a normal post.
    (function () {
        function card() { return document.getElementById('enq-card'); }
        function showDate() { document.getElementById('q-date-box').hidden = document.getElementById('q-topic').value !== 'tour'; }
        function toMessage() {
            var box = document.getElementById('enq-message');
            box.focus({preventScroll: true});
            box.scrollIntoView({block: 'center'});
        }
        document.addEventListener('change', function (e) { if (e.target.id === 'q-topic') { showDate(); } });
        document.addEventListener('submit', function (e) {
            if (e.target.id !== 'enq-form' || !window.fetch || !window.DOMParser) { return; }
            e.preventDefault();
            var button = e.target.querySelector('button[type=submit]'), text = button.textContent;
            button.disabled = true;
            button.textContent = 'Sending...';
            fetch('enquiry', {method: 'POST', body: new FormData(e.target), credentials: 'same-origin'}).then(function (r) { return r.text(); }).then(function (html) {
                var next = new DOMParser().parseFromString(html, 'text/html').getElementById('enq-card');
                if (!next) { throw new Error('no form'); }
                card().replaceWith(document.importNode(next, true));
                showDate();
                toMessage();
            }).catch(function () {
                button.disabled = false;
                button.textContent = text;
                document.getElementById('enq-message').innerHTML = '<div class="alert alert-danger" role="alert"><i class="fas fa-exclamation-circle" aria-hidden="true"></i> <span>Your question could not be sent. Check your internet, reload this page and try again.</span></div>';
                toMessage();
            });
        });
        showDate();
    })();
    </script>
<?php
gb_page_end();
