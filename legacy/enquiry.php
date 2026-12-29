<?php
declare(strict_types=1);

/* /enquiry: contact the hub without an account. ?tab=ask|visit|book|programmes opens a tab and
   ?about=space|partnership|other also chooses the subject, for links from the public website. Logic: includes/enquiries.php. */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/enquiries.php';
require_once __DIR__ . '/includes/guest-layout.php';

$guest = gb_guest($conn);
$settings = gb_settings($conn);
$spaces = $settings['enabled'] === '1' ? gb_spaces($conn, $settings) : [];
$tabs = $spaces ? ENQ_TABS : array_diff_key(ENQ_TABS, ['book' => 1]);
$tab = is_string($_REQUEST['tab'] ?? null) ? $_REQUEST['tab'] : '';
$bookClosed = $tab === 'book' && !$spaces;
$error = '';
$old = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_protect();
    $old = $_POST;
    $old['topic'] = ENQ_TABS[$tab][2] ?? $_POST['topic'] ?? '';
    if ($guest) {
        $old = array_intersect_key($guest, array_flip(['full_name', 'email', 'phone', 'organisation'])) + $old;
    }
    if (trim(is_string($_POST['website'] ?? null) ? $_POST['website'] : 'x') !== '') {
        // Only programs fill in the hidden box. Look the same as when it worked.
        gb_flash('success', 'Thank you. We have your question and will answer by email.', 'enquiry' . (isset($tabs[$tab]) ? '?tab=' . $tab : ''));
    }
    [$enquiry, $error] = enq_check($old);
    $error = $enquiry ? enq_create($conn, $enquiry) : $error;
    if (!$error) {
        gb_flash('success', enr_thanks($conn), 'enquiry' . (isset($tabs[$tab]) ? '?tab=' . $tab : ''));
    }
}
$was = static fn(string $k): string => gb_e(is_string($old[$k] ?? null) ? $old[$k] : '');
$topic = is_string($old['topic'] ?? null) ? $old['topic'] : (is_string($_GET['about'] ?? null) ? $_GET['about'] : '');

if (!isset($tabs[$tab])) {
    $tab = ['tour' => 'visit', 'programme' => 'programmes'][$topic] ?? 'ask';
}
$fixed = $tabs[$tab][2] !== null;

$common = enr_answers($conn, '', true);
$programmes = gb_rows($conn, "SELECT opportunity_id, opportunity_title, description, deadline FROM application_opportunities
    WHERE status = 'Published' AND deadline >= CURDATE() ORDER BY is_featured DESC, deadline LIMIT 12");

// Shown inside the form, so take it before the page prints it at the top.
$done = (string)($_SESSION['guest_success'] ?? '');
unset($_SESSION['guest_success']);

// Per tab: heading, first line, label of the text box, example, button.
$words = [
    'ask' => ['Ask us a question', 'Tell us what you need and we will answer by email.', 'Your question', 'For example: we are a team of four and need desks from January. What does it cost?', 'Send my question'],
    'visit' => ['Visit us', 'Come and see the hub. Tell us when suits you and we will confirm by email.', 'Anything else? (optional)', 'For example: there are three of us. We can come at 2 PM.', 'Ask for a visit'],
    'programmes' => ['Ask about our programmes', 'Tell us about your idea or business and what you are looking for.', 'Your question', 'For example: when does the next accelerator open, and who can apply?', 'Send my question'],
];
$w = $words[$tab] ?? $words['ask'];

gb_page_start($tabs[$tab][0], 'guest', $guest);
?>
<div id="enq-card" class="enq-tabs" data-tab="<?= $tab ?>">
    <nav class="gb-tabs" aria-label="How can we help?">
        <?php foreach ($tabs as $k => [$text, $icon]): ?><a href="enquiry?tab=<?= $k ?>" data-tab="<?= $k ?>"<?= $k === $tab ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $text ?></a><?php endforeach; ?>
    </nav>
    <?php if ($spaces): ?>
    <div data-for="book">
        <h1>Book a space</h1>
        <p class="gb-lead">Choose a boardroom or event space, pick a free time and send your request.</p>
        <?php gb_space_cards($spaces); ?>
    </div>
    <?php endif; ?>
    <div data-for="programmes" class="gb-narrow gb-programmes">
        <h1>Programmes</h1>
        <?php if (!$programmes): ?><p class="gb-lead">No programme is open for applications right now. Ask us below and we will tell you about the next one.</p>
        <?php else: ?><p class="gb-lead">Open for applications now:</p><?php endif; ?>
        <?php foreach ($programmes as $o):
            $about = trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string)$o['description']), ENT_QUOTES))); ?>
            <a class="gb-choice" href="submit-application?opportunity_id=<?= (int)$o['opportunity_id'] ?>"><i class="fas fa-rocket" aria-hidden="true"></i><span><strong><?= gb_e(html_entity_decode((string)$o['opportunity_title'], ENT_QUOTES)) ?></strong><small><?= gb_e(mb_strimwidth($about, 0, 130, '...')) ?></small><small>Apply by <?= date('j F Y', strtotime((string)$o['deadline'])) ?></small></span><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
        <?php endforeach; ?>
    </div>
    <section class="card gb-narrow" data-for="ask visit programmes">
        <img class="gb-form-logo" src="<?= gb_e(ims_brand()['logo']) ?>" alt="<?= gb_e(ims_brand()['name']) ?>" onerror="this.remove()">
        <div class="card-header"><h2 id="q-title"><?= $w[0] ?></h2></div>
        <div class="card-body">
            <p id="q-lead"><?= $w[1] ?></p>
            <div id="enq-message" tabindex="-1" style="margin-top:14px;outline:0"><?= $error ? auth_alert('danger', $error) : ($done !== '' ? auth_alert('success', $done) : ($bookClosed ? auth_alert('info', 'Online booking is not open at the moment. Tell us what you need and we will help you by email.') : '')) ?></div>
            <form method="post" action="enquiry" id="enq-form" data-words="<?= gb_e(json_encode($words)) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="tab" value="<?= $tab ?>">
                <div class="form-group" id="q-topic-box"<?= $fixed ? ' hidden' : '' ?>><label for="q-topic">What is it about?</label><select class="form-control" id="q-topic" name="topic" required<?= $fixed ? ' disabled' : '' ?>><option value="">Choose a subject</option><?php foreach (array_diff_key(ENQ_TOPICS, ['tour' => 1, 'programme' => 1]) as $k => $label): ?><option value="<?= $k ?>"<?= $topic === $k ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div>
                <?php if ($common): $about = $fixed ? ENQ_TABS[$tab][2] : $topic; ?>
                <div id="enq-common" class="enq-common" aria-live="polite"><p>These may already answer your question:</p>
                    <?php foreach ($common as $a): ?><details data-topic="<?= gb_e($a['topic']) ?>"<?= $a['topic'] === $about && $about !== '' ? '' : ' hidden' ?>><summary><?= gb_e($a['question']) ?></summary><div><?= enr_html($a['body']) ?></div></details>
                    <?php endforeach; ?></div>
                <?php endif; ?>
                <div class="form-group" data-for="visit"><label for="q-date">Day you would like to visit (optional)</label><input class="form-control" type="date" id="q-date" name="preferred_date" min="<?= date('Y-m-d') ?>" value="<?= $was('preferred_date') ?>"></div>
                <div data-for="visit">
                    <fieldset class="enq-picks"><legend>Time (tours run Monday to Friday)</legend>
                        <?php foreach (ENQ_TOUR_TIMES as $t): ?><label><input type="radio" name="tour_time" value="<?= $t ?>"<?= ($old['tour_time'] ?? '') === $t ? ' checked' : '' ?>> <?= $t ?></label><?php endforeach; ?>
                    </fieldset>
                    <fieldset class="enq-picks"><legend>What are you interested in? (optional)</legend>
                        <?php foreach (ENQ_TOUR_INTERESTS as $t): ?><label><input type="checkbox" name="interests[]" value="<?= $t ?>"<?= in_array($t, (array)($old['interests'] ?? []), true) ? ' checked' : '' ?>> <?= $t ?></label><?php endforeach; ?>
                    </fieldset>
                </div>
                <div class="form-group"><label for="q-message" id="q-label"><?= $w[2] ?></label><textarea class="form-control" id="q-message" placeholder="<?= $w[3] ?>" name="message" rows="5" maxlength="4000"<?= $tab === 'visit' ? '' : ' required' ?>><?= $was('message') ?></textarea></div>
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
                <button class="btn btn-primary btn-block" type="submit" id="q-send"><?= $w[4] ?></button>
            </form>
            <p class="gb-muted gb-again">We use your details only to answer you. See our <a href="privacy-policy">privacy policy</a>.</p>
        </div>
    </section>
</div>
    <script>
    // Tabs and sending without leaving the page. Without this script the tabs are links and the form is a normal post.
    (function () {
        function card() { return document.getElementById('enq-card'); }
        function show(tab) {
            var form = document.getElementById('enq-form'), words = JSON.parse(form.dataset.words)[tab], topic = document.getElementById('q-topic');
            card().dataset.tab = tab;
            card().querySelectorAll('.gb-tabs a').forEach(function (a) {
                if (a.dataset.tab === tab) { a.setAttribute('aria-current', 'page'); a.scrollIntoView({block: 'nearest', inline: 'nearest'}); } else { a.removeAttribute('aria-current'); }
            });
            if (!words) { return; }
            form.elements.tab.value = tab;
            topic.disabled = tab !== 'ask';
            document.getElementById('q-topic-box').hidden = tab !== 'ask';
            ['q-title', 'q-lead', 'q-label'].forEach(function (id, i) { document.getElementById(id).textContent = words[i]; });
            document.getElementById('q-message').placeholder = words[3];
            document.getElementById('q-message').required = tab !== 'visit';
            document.getElementById('q-send').textContent = words[4];
            document.getElementById('enq-message').textContent = '';
            suggest();
        }
        // Up to three common questions: those that share words with what is typed, then those of the subject.
        function words(text) {
            return (text.toLowerCase().match(/[\p{L}\d]{4,}/gu) || []).map(function (w) { return w.replace(/(ies|es|s|ing|ed)$/, ''); })
                .filter(function (w) { return ['what', 'when', 'where', 'with', 'from', 'have', 'your', 'that', 'this', 'would', 'like', 'about', 'please', 'thank', 'hello', 'could', 'need', 'want'].indexOf(w) < 0; });
        }
        function suggest() {
            var box = document.getElementById('enq-common'), form = document.getElementById('enq-form');
            if (!box) { return; }
            var tab = card().dataset.tab, topic = tab === 'visit' ? 'tour' : (tab === 'programmes' ? 'programme' : form.elements.topic.value), typed = words(form.elements.message.value);
            var all = Array.from(box.querySelectorAll('details')).map(function (d) {
                var own = words(d.textContent), same = typed.filter(function (w, i) { return typed.indexOf(w) === i && own.indexOf(w) >= 0; }).length;
                return {d: d, score: (same > 1 ? same * 2 : same) + (topic && d.dataset.topic === topic ? 2 : 0)};
            }).sort(function (a, b) { return b.score - a.score; });
            all.forEach(function (x, i) { x.d.hidden = i > 2 || x.score < 2; box.append(x.d); });
            box.hidden = !box.querySelector('details:not([hidden])');
        }
        var waitTyping;
        document.addEventListener('input', function (e) { if (e.target.closest('#enq-form')) { clearTimeout(waitTyping); waitTyping = setTimeout(suggest, 300); } });
        suggest();
        function toMessage() {
            var box = document.getElementById('enq-message');
            box.focus({preventScroll: true});
            box.scrollIntoView({block: 'center'});
        }
        document.addEventListener('click', function (e) {
            var a = e.target.closest('.gb-tabs a');
            if (!a || e.ctrlKey || e.metaKey || e.shiftKey) { return; }
            e.preventDefault();
            show(a.dataset.tab);
            history.replaceState(null, '', a.getAttribute('href'));
        });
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
                suggest();
                toMessage();
            }).catch(function () {
                button.disabled = false;
                button.textContent = text;
                document.getElementById('enq-message').innerHTML = '<div class="alert alert-danger" role="alert"><i class="fas fa-exclamation-circle" aria-hidden="true"></i> <span>Your question could not be sent. Check your internet, reload this page and try again.</span></div>';
                toMessage();
            });
        });
    })();
    </script>
<?php
gb_page_end();
