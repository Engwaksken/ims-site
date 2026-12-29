<?php
declare(strict_types=1);

/* /enquiry-settings: automatic replies, saved answers, office hours and response times of Enquiries. Logic: includes/enquiry-replies.php. */

ob_start();
$page_title = 'Enquiry Replies';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/enquiries.php';
require_once __DIR__ . '/includes/mail-function.php';
require_login();

$uid = (int)$_SESSION['user_id'];
$go = static function (string $to, string $message, string $type = 'success'): never {
    $_SESSION['notification'] = ['message' => $message, 'type' => $type];
    header('Location: ' . $to, true, 303);
    exit;
};
if (!enr_can_manage()) {
    $go('dashboard', 'You do not have access to that page.', 'danger');
}
if (!enq_ensure_schema($conn) || !enr_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="alert alert-warning">Enquiry replies could not be set up in the database. Please ask IT to run database/migrations/2026_12_29_enquiry_auto_replies.sql.</div>';
    include 'includes/footer.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_protect();
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (preg_match('/^(preview|test):(\w+)$/', $action, $m) && isset(ENQ_TOPICS[$m[2]])) {
        // Shows, or sends to me, what is in the form now, saved or not.
        [$replies, $texts, $error] = enr_check_replies($conn, $_POST);
        if ($error && $m[1] === 'test') {
            $_SESSION['enr_old'] = $_POST;
            $go('enquiry-settings', $error, 'danger');
        }
        $now = new DateTimeImmutable();
        $s = ($texts ?? []) + enr_settings($conn);
        $holidays = enr_holidays($conn, $now->format('Y-m-d'), $now->modify('+61 days')->format('Y-m-d'));
        $me = gb_rows($conn, 'SELECT full_name, email FROM users WHERE user_id = ?', 'i', [$uid])[0];
        if ($m[1] === 'test') {
            $text = enr_compose($replies[$m[2]]['body'], $s, $holidays, $now, enr_state($now, $s, $holidays));
            $ok = $me['email'] && sendEmail($me['email'], 'Test: we have your question', enr_email($me['full_name'], $text), enr_plain($text)) === true;
            $_SESSION['enr_old'] = $_POST;
            $go('enquiry-settings', $ok ? 'A test was sent to ' . $me['email'] . '. Nothing was saved.' : 'The test could not be sent.', $ok ? 'success' : 'danger');
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Preview</title></head><body style="margin:0;font-family:Arial,sans-serif;background:#f3f4f6">';
        if ($error) {
            exit('<p style="padding:24px">' . gb_e($error) . '</p></body></html>');
        }
        foreach (['open' => 'In office hours', 'closed' => 'Evenings and weekends', 'holiday' => 'On a public holiday'] as $state => $label) {
            // Only what is inside <body> of the finished email.
            $html = enr_email('Sarah Example', enr_compose($replies[$m[2]]['body'], $s, $holidays, $now, $state));
            echo '<h2 style="margin:0;padding:24px 16px 0;text-align:center;font-size:18px">' . $label . '</h2><iframe title="' . $label . '" sandbox srcdoc="' . gb_e($html) . '" style="display:block;width:100%;max-width:760px;height:620px;margin:12px auto;border:0;background:#fff"></iframe>';
        }
        exit('</body></html>');
    }
    if ($action === 'replies') {
        [$ok, $message] = enr_save_replies($conn, $_POST, $uid);
        if (!$ok) {
            $_SESSION['enr_old'] = $_POST;
        }
    } else {
        [$ok, $message] = match ($action) {
            'hours' => enr_save_hours($conn, $_POST, $uid),
            'answer' => enr_save_answer($conn, $_POST, $uid),
            'answer_delete' => enr_delete_answer($conn, (int)($_POST['answer_id'] ?? 0), $uid),
            default => [false, 'Unknown action.'],
        };
        if (!$ok && $action === 'answer') {
            $_SESSION['enr_answer'] = $_POST;
        }
    }
    $go('enquiry-settings', $message, $ok ? 'success' : 'danger');
}

$s = enr_settings($conn);
$replies = enr_replies($conn);
$old = $_SESSION['enr_old'] ?? null;
$oldAnswer = $_SESSION['enr_answer'] ?? null;
unset($_SESSION['enr_old'], $_SESSION['enr_answer']);
if ($old) {
    // What was typed and is not saved.
    foreach ($replies as $topic => &$r) {
        $typed = is_array($old['reply'][$topic] ?? null) ? array_filter($old['reply'][$topic], 'is_string') : [];
        $r = ['enabled' => empty($typed['enabled']) ? 0 : 1, 'body' => $typed['body'] ?? $r['body'], 'assign_to' => $typed['assign_to'] ?? $r['assign_to']] + $r;
    }
    unset($r);
    foreach (['closed_text', 'holiday_text'] as $k) {
        $s[$k] = is_string($old[$k] ?? null) ? $old[$k] : $s[$k];
    }
}
$people = enr_assign_options($conn);
$answers = enr_answers($conn);
$now = new DateTimeImmutable();
$periods = ['30' => 'Last 30 days', '90' => 'Last 90 days', '365' => 'Last 12 months'];
$period = is_string($_GET['period'] ?? null) && isset($periods[$_GET['period']]) ? $_GET['period'] : '30';
$f = enr_figures($conn, $now->modify("-$period days")->format('Y-m-d'), $now->format('Y-m-d'), $now);
$fields = static function (string $place): string {
    $out = [];
    foreach (ENR_FIELDS as $field => [$what, $where]) {
        if (in_array($place, explode(' ', $where), true)) {
            $out[] = '<code>' . $field . '</code> ' . lcfirst($what);
        }
    }
    return implode(', ', $out);
};

include 'includes/header.php';
require_once __DIR__ . '/includes/event-summary.php'; // evs_stat_card()
$pct = static fn(?int $n): string => $n === null ? '-' : $n . '%';
$table = static function (string $first, array $rows) use ($pct): string {
    $html = '';
    foreach ($rows as $name => $r) {
        $html .= '<tr><td data-label="' . $first . '"><strong>' . gb_e($name) . '</strong></td>' . ($first === 'Subject' ? '<td data-label="Received">' . $r['received'] . '</td>' : '')
            . '<td data-label="Answered">' . $r['answered'] . '</td><td data-label="Average time">' . enr_time_label($r['average']) . '</td><td data-label="In time">' . $pct($r['in_time']) . '</td></tr>';
    }
    return '<div class="table-responsive"><table class="table table-stack"><thead><tr><th>' . $first . '</th>' . ($first === 'Subject' ? '<th>Received</th>' : '') . '<th>Answered</th><th>Average time to answer</th><th>In time</th></tr></thead><tbody>' . $html . '</tbody></table></div>';
};
?>
<link rel="stylesheet" href="css/hr.css">
<link rel="stylesheet" href="css/enquiries.css?v=<?= (int)@filemtime(dirname(__DIR__) . '/public/css/enquiries.css') ?>">
<div class="page-stack" data-tab-group="enquiry-settings"<?= $oldAnswer ? ' data-tab-open="Saved answers"' : (isset($_GET['period']) ? ' data-tab-open="Response times"' : ($old ? ' data-tab-open="Automatic replies"' : '')) ?>>
    <div class="page-hero"><div><h1><i class="fas fa-reply-all" aria-hidden="true"></i> Enquiry Replies</h1><p>What people get straight after sending a question, and how quickly we answer.</p></div>
        <div class="hero-actions"><a class="btn" href="enquiries"><i class="fas fa-inbox" aria-hidden="true"></i> Enquiries</a></div></div>

    <div class="card" data-tab-name="Automatic replies"><div class="card-body">
        <p>Each reply is emailed straight away. The enquiry stays under Not answered until a person replies.</p>
        <form method="post" action="enquiry-settings"><?= csrf_field() ?>
            <div data-tab-group="enquiry-subjects">
            <?php foreach ($replies as $topic => $r): $k = "reply[$topic]"; ?>
            <section class="enr-part" data-tab-name="<?= gb_e(ENQ_TOPICS[$topic]) ?>">
                <label class="hr-check"><input type="checkbox" name="<?= $k ?>[enabled]" value="1"<?= (int)$r['enabled'] ? ' checked' : '' ?>> Send this reply</label>
                <div class="form-group"><label for="b-<?= $topic ?>">Text</label><textarea class="form-control" id="b-<?= $topic ?>" name="<?= $k ?>[body]" rows="9" maxlength="4000" required><?= gb_e($r['body']) ?></textarea>
                    <p class="form-hint">The greeting and our name are added. Any web address you write is shown as Click Here. You can use <?= $fields('reply') ?>.</p></div>
                <div class="form-group"><label for="a-<?= $topic ?>">Give the enquiry to</label><select class="form-control" id="a-<?= $topic ?>" name="<?= $k ?>[assign_to]"><option value="">Nobody: managers choose</option><?php foreach ($people as $v => $name): ?><option value="<?= gb_e($v) ?>"<?= $v === $r['assign_to'] ? ' selected' : '' ?>><?= gb_e($name) ?></option><?php endforeach; ?></select>
                    <p class="form-hint">Someone on approved leave is passed over. If a role has several people, the one with the fewest open enquiries gets it.</p></div>
                <div class="actions"><button class="btn" name="action" value="preview:<?= $topic ?>" formtarget="_blank"><i class="fas fa-eye" aria-hidden="true"></i> Preview</button><button class="btn" name="action" value="test:<?= $topic ?>"><i class="fas fa-paper-plane" aria-hidden="true"></i> Send me a test</button></div>
                <?php if ($r['updated_at'] && $r['by_name']): ?><p class="hr-muted">Last changed by <?= gb_e($r['by_name']) ?>, <?= date('j M Y, g:i A', (int)strtotime((string)$r['updated_at'])) ?></p><?php endif; ?>
            </section>
            <?php endforeach; ?>
            <section class="enr-part" data-tab-name="When we are closed">
                <p>This comes first when a question arrives outside office hours.</p>
                <div class="form-group"><label for="closed">Evenings and weekends</label><textarea class="form-control" id="closed" name="closed_text" rows="3" maxlength="1000" required><?= gb_e($s['closed_text']) ?></textarea><p class="form-hint">You can use <?= $fields('closed') ?>.</p></div>
                <div class="form-group"><label for="holiday">Public holidays</label><textarea class="form-control" id="holiday" name="holiday_text" rows="3" maxlength="1000" required><?= gb_e($s['holiday_text']) ?></textarea><p class="form-hint">You can use <?= $fields('holiday') ?>. The holidays come from Leave, Setup.</p></div>
            </section>
            </div>
            <div class="actions"><button class="btn btn-primary" name="action" value="replies"><i class="fas fa-save" aria-hidden="true"></i> Save all replies</button></div>
        </form></div></div>

    <div class="card" data-tab-name="Saved answers"><div class="card-header"><h3><i class="fas fa-bookmark" aria-hidden="true"></i> Saved answers</h3><button type="button" class="btn btn-primary btn-sm" data-answer="{}"><i class="fas fa-plus" aria-hidden="true"></i> Add an answer</button></div><div class="card-body">
        <p>Staff can put these into a reply and change them before sending. Answers marked as shown also help people on the public form before they send a question.</p>
        <?php if (!$answers): ?><div class="empty-state"><i class="fas fa-bookmark" aria-hidden="true"></i><p>No saved answers yet.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table table-stack"><thead><tr><th>Question</th><th>Subject</th><th>On the public form</th><th>Actions</th></tr></thead><tbody>
        <?php foreach ($answers as $a): ?><tr>
            <td data-label="Question"><div><strong><?= gb_e($a['question']) ?></strong><div class="hr-muted"><?= gb_e(mb_strimwidth((string)preg_replace('/\s+/u', ' ', $a['body']), 0, 160, '...')) ?></div></div></td>
            <td data-label="Subject"><?= gb_e(ENQ_TOPICS[$a['topic']] ?? 'Any subject') ?></td>
            <td data-label="On the public form"><span class="badge <?= (int)$a['on_form'] ? 'badge-success' : 'badge-secondary' ?>"><?= (int)$a['on_form'] ? 'Shown' : 'Staff only' ?></span></td>
            <td data-label="Actions"><div class="actions"><button type="button" class="btn btn-sm" data-answer="<?= gb_e(json_encode(array_intersect_key($a, array_flip(['answer_id', 'topic', 'question', 'body', 'on_form'])))) ?>">Edit</button>
                <form method="post" action="enquiry-settings" data-confirm="Remove this saved answer?" data-confirm-title="Remove answer" data-confirm-ok="Remove"><?= csrf_field() ?><input type="hidden" name="action" value="answer_delete"><input type="hidden" name="answer_id" value="<?= (int)$a['answer_id'] ?>"><button class="btn btn-sm">Remove</button></form></div></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>

    <div class="card" data-tab-name="Office hours"><div class="card-body"><form method="post" action="enquiry-settings"><?= csrf_field() ?><input type="hidden" name="action" value="hours">
        <fieldset class="enr-days"><legend>Days we are open</legend><?php foreach (ENR_DAYS as $n => $day): ?><label class="hr-check"><input type="checkbox" name="days[]" value="<?= $n ?>"<?= in_array((string)$n, explode(',', $s['days']), true) ? ' checked' : '' ?>> <?= $day ?></label><?php endforeach; ?></fieldset>
        <div class="hr-form-grid">
            <div class="form-group"><label for="opens">Opens at</label><input class="form-control" type="time" id="opens" name="opens" value="<?= gb_e($s['opens']) ?>" required></div>
            <div class="form-group"><label for="closes">Closes at</label><input class="form-control" type="time" id="closes" name="closes" value="<?= gb_e($s['closes']) ?>" required></div>
            <div class="form-group"><label for="remind">Remind after (office hours)</label><input class="form-control" type="number" id="remind" name="remind_hours" min="1" max="89" value="<?= (int)$s['remind_hours'] ?>" required><p class="form-hint">The person it was given to is reminded. If nobody has it, the managers are.</p></div>
            <div class="form-group"><label for="late">Late after (office hours)</label><input class="form-control" type="number" id="late" name="late_hours" min="2" max="90" value="<?= (int)$s['late_hours'] ?>" required><p class="form-hint">Administrators and Operations are told. From 8 AM to 5 PM, one working day is 9 hours.</p></div>
        </div>
        <label class="hr-check"><input type="checkbox" name="ai_drafts" value="1"<?= $s['ai_drafts'] === '1' ? ' checked' : '' ?>> Let staff ask AI to draft an answer</label>
        <p class="form-hint">Staff always read, correct and send it themselves. The question goes to the AI service set up under AI settings, without the person's name, email or phone number where we can find them. Check that the privacy policy says so before you switch it on.</p>
        <div class="actions"><button class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Save</button></div></form></div></div>

    <div class="card" data-tab-name="Response times"><div class="card-header"><h3><i class="fas fa-stopwatch" aria-hidden="true"></i> Response times</h3>
        <form method="get" action="enquiry-settings"><select class="form-control" name="period" aria-label="Period" onchange="this.form.submit()"><?php foreach ($periods as $k => $label): ?><option value="<?= $k ?>"<?= (string)$k === (string)$period ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></form></div><div class="card-body">
        <div class="stats-grid"><?= evs_stat_card('fa-envelope', 'amber', 'Waiting now', $f['waiting'], '', '', 'enquiries?folder=new') ?><?= evs_stat_card('fa-clock', 'red', 'Late now', $f['late'], '', '', 'enquiries?folder=late') ?><?= evs_stat_card('fa-stopwatch', 'blue', 'Average time to answer', enr_time_label($f['all']['average'])) ?><?= evs_stat_card('fa-check', 'green', 'Answered in time', $pct($f['all']['in_time'])) ?></div>
        <p class="hr-muted"><?= $f['all']['received'] ?> received in this period, <?= $f['all']['answered'] ?> answered by a person<?= $f['closed_without'] ? ', ' . $f['closed_without'] . ' marked done without an email answer' : '' ?>. Times count office hours only (<?= gb_e(enr_hours_label($s)) ?>). In time means within <?= (int)$s['late_hours'] ?> office hours.</p>
        <?php if ($f['topics']): ?><?= $table('Subject', array_combine(array_map(static fn($t) => ENQ_TOPICS[$t] ?? $t, array_keys($f['topics'])), $f['topics'])) ?><?php endif; ?>
        <?php if ($f['staff']): ?><h4 style="margin:20px 0 10px">Who answered</h4><?= $table('Staff', $f['staff']) ?><?php endif; ?>
    </div></div>

    <div id="enrAnswer" class="modal" role="dialog" aria-modal="true" aria-labelledby="enrAnswerTitle" aria-hidden="true"><div class="modal-content">
        <div class="modal-header"><h3 id="enrAnswerTitle">Saved answer</h3><button type="button" class="modal-close" data-close aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="post" action="enquiry-settings" id="enrAnswerForm"><div class="modal-body"><?= csrf_field() ?><input type="hidden" name="action" value="answer"><input type="hidden" name="answer_id" value="0">
            <div class="form-group"><label for="nTopic">Subject</label><select class="form-control" id="nTopic" name="topic"><option value="">Any subject</option><?php foreach (ENQ_TOPICS as $t => $name): ?><option value="<?= $t ?>"><?= gb_e($name) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label for="nQuestion" class="required">Question</label><input class="form-control" id="nQuestion" name="question" maxlength="200" required></div>
            <div class="form-group"><label for="nBody" class="required">Answer</label><textarea class="form-control" id="nBody" name="body" rows="8" maxlength="4000" required></textarea></div>
            <label class="hr-check"><input type="checkbox" name="on_form" value="1"> Show on the public form</label>
        </div><div class="modal-footer"><button type="button" class="btn" data-close>Cancel</button><button class="btn btn-primary">Save</button></div></form></div></div>
</div>
<script>
(function () {
    const form = document.getElementById('enrAnswerForm');
    const open = function (a) {
        form.elements.answer_id.value = a.answer_id || 0;
        ['topic', 'question', 'body'].forEach(function (k) { form.elements[k].value = a[k] || ''; });
        form.elements.on_form.checked = Number(a.on_form || 0) === 1;
        openModal('enrAnswer');
    };
    document.addEventListener('click', function (ev) {
        const b = ev.target.closest('[data-answer]');
        if (b) open(JSON.parse(b.dataset.answer));
        if (ev.target.closest('#enrAnswer [data-close]')) closeModal('enrAnswer');
    });
    <?php if ($oldAnswer): ?>window.addEventListener('load', function () { open(<?= json_encode(array_filter($oldAnswer, 'is_string'), JSON_HEX_TAG | JSON_HEX_AMP) ?>); });<?php endif; ?>
})();
</script>
<?php include 'includes/page-tabs.php'; ?>
<?php include 'includes/footer.php';
