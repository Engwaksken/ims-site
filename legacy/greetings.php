<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Birthday and public holiday messages (see includes/greetings.php)
|--------------------------------------------------------------------------
| view=messages  the messages, who gets them; write, edit, test, delete
| view=upcoming  birthdays in the next 30 days, holidays in the next year
| view=sent      what went out (?q=)
| view=settings  on/off, daily email limit, people who asked not to get them
| HR, Communications Lead and Administrator. Birthdays show day and month only.
*/

ob_start();
$page_title = 'Birthday & Holiday Messages';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/area-roles.php';
require_once __DIR__ . '/includes/event-summary.php';
require_once __DIR__ . '/includes/leave.php';
require_once __DIR__ . '/includes/greetings.php';
require_login();
ims_apply_area_roles($conn);   // creates the Communications Lead role named in the permission

if (!greet_can_manage()) {
    $_SESSION['notification'] = ['message' => 'You do not have access to birthday and holiday messages.', 'type' => 'danger'];
    header('Location: dashboard');
    exit;
}
if (!greet_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="alert alert-warning">Birthday and holiday messages are unavailable right now. Please ask IT to check the error log.</div>';
    include 'includes/footer.php';
    exit;
}

$uid = (int)$_SESSION['user_id'];
$canHolidays = leave_can_manage();   // public holidays also change leave days, so only leave managers add them
$views = ['messages' => ['fa-envelope-open-text', 'Messages'], 'upcoming' => ['fa-calendar-days', 'Coming up'], 'sent' => ['fa-paper-plane', 'Sent'], 'settings' => ['fa-gear', 'Settings']];
$view = isset($views[$_GET['view'] ?? '']) ? (string)$_GET['view'] : 'messages';
$link = static fn(string $v): string => 'greetings' . ($v === 'messages' ? '' : '?view=' . $v);

/*
|--------------------------------------------------------------------------
| Actions
|--------------------------------------------------------------------------
*/
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!verify_csrf_token((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    $to = $link($view);
    try {
        switch ($action) {
            case 'save':
                $result = greet_save_message($conn, $id, $_POST, $uid);
                if (!$result['ok']) {
                    $_SESSION['greet_old'] = $_POST;
                    $to = 'greetings' . ($id > 0 ? '?edit=' . $id : '?add=1');
                }
                break;
            case 'delete':
                $gone = greet_message($conn, $id);
                $result = $gone && hr_exec($conn, 'DELETE FROM greeting_messages WHERE message_id = ?', 'i', [$id])
                    ? hr_result(true, 'Message deleted.') : hr_result(false, 'That message no longer exists.');
                break;
            case 'test':
                $m = greet_message($conn, $id);
                $me = hr_users_by_ids($conn, [$uid])[0] ?? null;
                if (!$m || !$me) {
                    $result = hr_result(false, 'That message no longer exists.');
                    break;
                }
                $day = date('Y-m-d');
                $holiday = $m['kind'] === 'holiday' ? ($m['holiday_name'] ?? 'Independence Day') : '';
                $sent = greet_email((string)$me['email'], 'Test: ' . greet_render($m['subject'], $me['full_name'], $day, $holiday),
                    greet_render($m['body'], $me['full_name'], $day, $holiday), true);
                $result = $sent ? hr_result(true, 'Test sent to ' . $me['email'] . '.')
                    : hr_result(false, 'The test email could not be sent. Check the email settings.');
                break;
            case 'skip':
            case 'unskip':
                $result = greet_skip_holiday($conn, (string)($_POST['date'] ?? ''), $action === 'skip', $uid);
                break;
            case 'add_holidays':
                $result = $canHolidays ? greet_add_uganda_holidays($conn, (int)($_POST['year'] ?? 0))
                    : hr_result(false, 'Only people who manage leave can add public holidays.');
                break;
            case 'settings':
                $result = greet_save_settings($conn, $_POST, $uid);
                break;
            case 'stop':
            case 'allow':
                $result = greet_set_optout($conn, (string)($_POST['email'] ?? ''), $action === 'stop', $uid);
                break;
            default:
                $result = hr_result(false, 'Unknown action.');
        }
        if ($result['ok'] && $action !== 'test') {
            log_action($uid, 'Birthday & Holiday Messages: ' . $action, 'greeting_messages', $result['id'] ?? $id, mb_substr((string)($_POST['subject'] ?? $_POST['date'] ?? ''), 0, 190));
        }
    } catch (Throwable $e) {
        error_log('[greetings] ' . $e->getMessage());
        $result = hr_result(false, 'That could not be saved. Please try again.');
    }
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];
    header('Location: ' . $to, true, 303);
    exit;
}

/*
|--------------------------------------------------------------------------
| Data
|--------------------------------------------------------------------------
*/
$e = 'hr_h';
$today = date('Y-m-d');
$settings = greet_settings($conn);
$messages = greet_messages($conn);
$groupNames = static fn(array $keys): string => implode(', ', array_map(static fn(string $k): string => GREET_AUDIENCES[$k], $keys));
$when = static fn(array $m): string => match ($m['kind']) {
    'birthday' => 'On their birthday',
    'holiday' => $m['holiday_name'] ?? 'Any public holiday',
    default => date('j M Y', (int)strtotime((string)$m['send_date'])),
};

if ($view === 'messages') {
    $old = $_SESSION['greet_old'] ?? null;
    unset($_SESSION['greet_old']);
    $editing = greet_message($conn, (int)($_GET['edit'] ?? 0));
    $blank = ['id' => 0, 'kind' => 'custom', 'holiday_name' => '', 'send_date' => '', 'audiences' => ['staff'], 'subject' => '', 'body' => '', 'via_app' => 1, 'via_email' => 1, 'is_active' => 1];
    $formOf = static fn(array $m): array => ['id' => (int)$m['message_id']] + array_intersect_key($m, $blank);
    $form = is_array($old) ? ['id' => (int)($old['id'] ?? 0)] + $old + ['audiences' => [], 'via_app' => 0, 'via_email' => 0, 'is_active' => 0] + $blank : ($editing ? $formOf($editing) : $blank);
    $showForm = is_array($old) || $editing || isset($_GET['add']);
    $holidayNames = array_unique(array_merge(
        array_values(greet_holidays($conn, date('Y-01-01'), date('Y-12-31', strtotime('+1 year')))),
        array_filter(array_column($messages, 'holiday_name')),
        array_values(greet_uganda_holidays((int)date('Y'))),
        ['Eid al-Fitr', 'Eid al-Adha']
    ));
    sort($holidayNames);
} elseif ($view === 'upcoming') {
    greet_fill_applicant_dobs($conn);
    $people = greet_people($conn);
    $optouts = greet_optouts($conn);
    $birthdays = greet_upcoming_birthdays($people, $today, 30);
    $holidays = greet_holidays($conn, $today, date('Y-m-d', strtotime('+1 year')));
    $known = array_fill_keys(array_keys(GREET_AUDIENCES), [0, 0]);
    foreach ($people as $p) {
        $known[$p['audience']][0]++;
        $known[$p['audience']][1] += $p['dob'] ? 1 : 0;
    }
} elseif ($view === 'sent') {
    $q = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '';
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $sent = hr_rows($conn, 'SELECT * FROM greeting_log WHERE recipient_name LIKE ? OR email LIKE ? OR subject LIKE ? ORDER BY log_id DESC LIMIT 300', 'sss', [$like, $like, $like]);
    $totals = hr_row($conn, "SELECT COUNT(*) AS people, SUM(in_app) AS app, SUM(email_status = 'sent') AS emailed, SUM(email_status IN ('failed', 'limit')) AS missed
        FROM greeting_log WHERE created_at >= ?", 's', [date('Y-m-01')]) ?? [];
} else {
    $stopped = array_filter(greet_optouts($conn), static fn(array $r): bool => $r['email'] !== null);
}
$emailStatus = ['none' => ['No email', 'badge-secondary'], 'pending' => ['Not confirmed', 'badge-warning'], 'sent' => ['Sent', 'badge-success'], 'failed' => ['Failed', 'badge-danger'], 'limit' => ['Over daily limit', 'badge-warning']];

include 'includes/header.php';
?>
<style>#greetForm [data-kind][hidden] { display: none; }</style>
<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-cake-candles" aria-hidden="true"></i> Birthday &amp; Holiday Messages</h1>
            <p>Sent automatically as a notification, an email or both. Sending is <strong><?= $settings['enabled'] ? 'on' : 'paused' ?></strong>.</p>
        </div>
        <?php if ($view === 'messages'): ?>
        <div class="hero-actions"><a class="btn btn-primary" href="greetings?add=1" data-greet-add><i class="fas fa-plus" aria-hidden="true"></i> Write a message</a></div>
        <?php endif; ?>
    </div>

    <div class="tab-shell"><nav class="tab-nav" aria-label="Birthday and holiday message views">
        <?php foreach ($views as $key => [$icon, $label]): ?>
        <a class="tab-btn<?= $view === $key ? ' active' : '' ?>" href="<?= $link($key) ?>"<?= $view === $key ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $label ?></a>
        <?php endforeach; ?>
    </nav></div>

<?php if ($view === 'messages'): ?>
    <div class="card">
        <div class="card-body">
        <?php if (!$messages): ?>
            <div class="empty-state"><i class="fas fa-envelope-open-text" aria-hidden="true"></i><p>No messages, so nothing is sent. Start with "Write a message".</p></div>
        <?php else: ?>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>Message</th><th>When</th><th>Who gets it</th><th>How</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($messages as $m): $past = $m['kind'] === 'custom' && $m['send_date'] < $today; ?>
                    <tr>
                        <td><strong><?= $e($m['subject']) ?></strong><div class="cell-muted"><?= $e(mb_strimwidth((string)preg_replace('/\s+/u', ' ', $m['body']), 0, 140, '...')) ?></div></td>
                        <td><?= $e($when($m)) ?></td>
                        <td><?= $e($groupNames($m['audiences'])) ?></td>
                        <td><?= ucfirst(implode(' and ', array_filter([$m['via_app'] ? 'Notification' : '', $m['via_email'] ? 'email' : '']))) ?></td>
                        <td><span class="badge <?= $past || !$m['is_active'] ? 'badge-secondary' : 'badge-success' ?>"><?= $past ? 'Date passed' : ($m['is_active'] ? 'On' : 'Off') ?></span>
                            <?php if ($m['updated_by_name']): ?><div class="cell-muted">Changed by <?= $e($m['updated_by_name']) ?></div><?php endif; ?></td>
                        <td><div class="table-actions">
                            <a class="btn btn-info btn-sm" href="greetings?edit=<?= (int)$m['message_id'] ?>" data-greet-edit="<?= $e(json_encode($formOf($m))) ?>"><i class="fas fa-pen" aria-hidden="true"></i> Edit</a>
                            <form method="POST" action="greetings"><?= csrf_field() ?><input type="hidden" name="action" value="test"><input type="hidden" name="id" value="<?= (int)$m['message_id'] ?>"><button class="btn btn-secondary btn-sm">Email me a test</button></form>
                            <form method="POST" action="greetings" data-confirm="Delete this message? It will not be sent any more." data-confirm-danger><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$m['message_id'] ?>"><button class="btn btn-danger btn-sm" aria-label="Delete <?= $e($m['subject']) ?>"><i class="fas fa-trash" aria-hidden="true"></i></button></form>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <p class="cell-muted">Each person gets one birthday message and one message per holiday. When several fit, one written for that holiday is used first, then the one for the fewest groups.</p>
        <?php endif; ?>
        </div>
    </div>

    <div id="greetModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="greetModalTitle" aria-hidden="true" data-open="<?= $showForm ? '1' : '' ?>">
        <div class="modal-content">
            <div class="modal-header"><h3 id="greetModalTitle"><i class="fas fa-pen" aria-hidden="true"></i> <span><?= (int)$form['id'] > 0 ? 'Edit message' : 'Write a message' ?></span></h3><button type="button" class="modal-close" onclick="closeModal('greetModal')" aria-label="Close">&times;</button></div>
            <form method="POST" action="greetings" id="greetForm">
                <div class="modal-body">
                    <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
                    <div class="form-grid">
                        <div class="form-group"><label class="required" for="gKind">When it is sent</label>
                            <select id="gKind" name="kind" class="form-control" required><?php foreach (['birthday' => 'On each person\'s birthday', 'holiday' => 'On public holidays', 'custom' => 'Once, on a date I choose'] as $k => $l): ?><option value="<?= $k ?>"<?= $form['kind'] === $k ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?></select></div>
                        <div class="form-group" data-kind="holiday"><label for="gHoliday">Which holiday</label>
                            <select id="gHoliday" name="holiday_name" class="form-control"><option value="">Any public holiday</option><?php foreach ($holidayNames as $n): ?><option<?= $form['holiday_name'] === $n ? ' selected' : '' ?>><?= $e($n) ?></option><?php endforeach; ?></select></div>
                        <div class="form-group" data-kind="custom"><label for="gDate">Date</label><input type="date" id="gDate" name="send_date" class="form-control" value="<?= $e($form['send_date']) ?>"></div>
                        <fieldset class="form-group full"><legend>Who gets it</legend><div class="check-list">
                            <?php foreach (GREET_AUDIENCES as $k => $l): ?><label><input type="checkbox" name="audiences[]" value="<?= $k ?>"<?= in_array($k, (array)$form['audiences'], true) ? ' checked' : '' ?>> <?= $e($l) ?></label><?php endforeach; ?>
                        </div></fieldset>
                        <fieldset class="form-group full"><legend>How it is sent</legend><div class="check-list">
                            <label><input type="checkbox" name="via_app" value="1"<?= $form['via_app'] ? ' checked' : '' ?>> Notification in the system</label>
                            <label><input type="checkbox" name="via_email" value="1"<?= $form['via_email'] ? ' checked' : '' ?>> Email</label>
                        </div></fieldset>
                        <div class="form-group full"><label class="required" for="gSubject">Subject</label><input id="gSubject" name="subject" class="form-control" maxlength="190" required value="<?= $e($form['subject']) ?>"></div>
                        <div class="form-group full"><label class="required" for="gBody">Message</label><textarea id="gBody" name="body" class="form-control" rows="9" maxlength="<?= GREET_MAX_BODY ?>" required><?= $e($form['body']) ?></textarea>
                            <p class="form-hint">Filled in for each person: <?php foreach (GREET_PLACEHOLDERS as $k => $l): ?><code><?= $k ?></code> <?= $e(mb_strtolower($l)) ?><?= $k === array_key_last(GREET_PLACEHOLDERS) ? '.' : ', ' ?><?php endforeach; ?></p></div>
                        <div class="form-group full"><label><input type="checkbox" name="is_active" value="1"<?= $form['is_active'] ? ' checked' : '' ?>> Send this message</label></div>
                    </div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('greetModal')">Cancel</button> <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button></div>
            </form>
        </div>
    </div>
    <script>
    (function () {
        var form = document.getElementById('greetForm');
        var title = document.querySelector('#greetModalTitle span');
        var blank = <?= json_encode($blank, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
        function showKind() {
            form.querySelectorAll('[data-kind]').forEach(function (box) { box.hidden = box.dataset.kind !== form.elements.kind.value; });
            form.elements.send_date.required = form.elements.kind.value === 'custom';
        }
        function fill(data) {
            ['id', 'kind', 'holiday_name', 'send_date', 'subject', 'body'].forEach(function (k) { form.elements[k].value = data[k] === null ? '' : data[k]; });
            ['via_app', 'via_email', 'is_active'].forEach(function (k) { form.elements[k].checked = Number(data[k]) === 1; });
            form.querySelectorAll('[name="audiences[]"]').forEach(function (box) { box.checked = data.audiences.indexOf(box.value) !== -1; });
            title.textContent = data.id ? 'Edit message' : 'Write a message';
            showKind();
            openModal('greetModal');
        }
        form.elements.kind.addEventListener('change', showKind);
        showKind();
        document.querySelectorAll('[data-greet-add]').forEach(function (a) { a.addEventListener('click', function (ev) { ev.preventDefault(); fill(blank); }); });
        document.querySelectorAll('[data-greet-edit]').forEach(function (a) { a.addEventListener('click', function (ev) { ev.preventDefault(); fill(JSON.parse(a.dataset.greetEdit)); }); });
        document.addEventListener('DOMContentLoaded', function () { if (document.getElementById('greetModal').dataset.open === '1') { openModal('greetModal'); } });
    })();
    </script>

<?php elseif ($view === 'upcoming'): ?>
    <div class="stats-grid reports-stats">
        <?= evs_stat_card('fa-cake-candles', 'primary', 'Birthdays in 30 days', count($birthdays)) ?>
        <?php foreach (['staff' => ['fa-id-badge', 'blue'], 'member' => ['fa-id-card', 'green'], 'applicant' => ['fa-user-graduate', 'purple']] as $k => [$icon, $tone]): ?>
        <?= evs_stat_card($icon, $tone, GREET_AUDIENCES[$k] . ' with a date of birth', $known[$k][1] . ' of ' . $known[$k][0]) ?>
        <?php endforeach; ?>
    </div>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-cake-candles" aria-hidden="true"></i> Birthdays in the next 30 days</h3></div>
        <div class="card-body">
        <?php if (!$birthdays): ?>
            <div class="empty-state"><i class="fas fa-cake-candles" aria-hidden="true"></i><p>No birthdays in the next 30 days.</p></div>
        <?php else: ?>
            <div class="table-responsive"><table class="table data-table">
                <thead><tr><th>Birthday</th><th>Name</th><th>Group</th><th>Message</th></tr></thead>
                <tbody>
                <?php foreach ($birthdays as $p): $m = greet_pick($messages, 'birthday', $p['audience']); $off = $p['email'] !== '' && isset($optouts[greet_hash($p['email'])]); ?>
                    <tr><td><?= $p['day'] === $today ? 'Today' : date('j F', (int)strtotime($p['day'])) ?></td><td><?= $e($p['name']) ?></td><td><?= $e(GREET_AUDIENCES[$p['audience']]) ?></td>
                        <td><?= $off ? 'Asked not to get messages' : ($m ? $e($m['subject']) : '<span class="cell-muted">None for this group</span>') ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
            <p class="cell-muted">Staff set their date of birth on My Employee Profile. Members and applicants set it on My Profile, and it is also taken from applications that ask for it.</p>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-flag" aria-hidden="true"></i> Public holidays in the next year</h3>
            <?php if ($canHolidays): ?><a class="btn btn-secondary btn-sm" href="leave?view=setup">Add or remove a holiday</a><?php endif; ?></div>
        <div class="card-body">
        <?php if (!$holidays): ?>
            <div class="empty-state"><i class="fas fa-flag" aria-hidden="true"></i><p>No public holidays have been added, so no holiday messages are sent.</p></div>
        <?php else: ?>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>Date</th><th>Holiday</th><th>Messages</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($holidays as $date => $name):
                    $skip = in_array($date, $settings['skip_dates'], true);
                    $used = [];
                    foreach (GREET_AUDIENCES as $k => $_) {
                        $m = greet_pick($messages, 'holiday', $k, $name);
                        if ($m) {
                            $used[(int)$m['message_id']] = greet_render($m['subject'], '', $date, $name);
                        }
                    } ?>
                    <tr><td><?= date('D j M Y', (int)strtotime($date)) ?></td><td><?= $e($name) ?></td>
                        <td><?= $skip ? '<span class="badge badge-secondary">Not sending</span>' : ($used ? $e(implode('; ', $used)) : '<span class="cell-muted">None</span>') ?></td>
                        <td><form method="POST" action="greetings?view=upcoming"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $skip ? 'unskip' : 'skip' ?>"><input type="hidden" name="date" value="<?= $e($date) ?>"><button class="btn btn-secondary btn-sm"><?= $skip ? 'Send on this day' : 'Do not send' ?></button></form></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
        <?php if ($canHolidays): ?>
            <form method="POST" action="greetings?view=upcoming" class="filters-bar"><?= csrf_field() ?><input type="hidden" name="action" value="add_holidays">
                <select name="year" class="form-control" aria-label="Year"><?php foreach ([(int)date('Y'), (int)date('Y') + 1] as $y): ?><option<?= $y > (int)date('Y') && date('n') === '12' ? ' selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select>
                <button class="btn btn-primary btn-sm">Add Uganda's public holidays</button>
            </form>
            <p class="cell-muted">These are the same holidays Leave uses, so they are not counted as leave days. Eid al-Fitr and Eid al-Adha are added by hand when their dates are announced.</p>
        <?php else: ?>
            <p class="cell-muted">HR adds public holidays under Leave, Setup.</p>
        <?php endif; ?>
        </div>
    </div>

<?php elseif ($view === 'sent'): ?>
    <div class="stats-grid reports-stats">
        <?= evs_stat_card('fa-users', 'primary', 'People this month', number_format((int)($totals['people'] ?? 0))) ?>
        <?= evs_stat_card('fa-bell', 'blue', 'Notifications', number_format((int)($totals['app'] ?? 0))) ?>
        <?= evs_stat_card('fa-envelope', 'green', 'Emails sent', number_format((int)($totals['emailed'] ?? 0))) ?>
        <?= evs_stat_card('fa-triangle-exclamation', 'red', 'Emails not sent', number_format((int)($totals['missed'] ?? 0))) ?>
    </div>
    <div class="card"><div class="card-body">
        <form method="GET" action="greetings" class="filters-bar"><input type="hidden" name="view" value="sent">
            <input type="search" name="q" class="form-control" placeholder="Search name, email or subject" aria-label="Search sent messages" value="<?= $e($q) ?>"><button class="btn btn-primary btn-sm">Search</button></form>
        <?php if (!$sent): ?>
            <div class="empty-state"><i class="fas fa-paper-plane" aria-hidden="true"></i><p><?= $q !== '' ? 'Nothing matches.' : 'Nothing has been sent yet.' ?></p></div>
        <?php else: ?>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>Date</th><th>Name</th><th>Group</th><th>Message</th><th>Notification</th><th>Email</th></tr></thead>
                <tbody>
                <?php foreach ($sent as $r): [$label, $class] = $emailStatus[$r['email_status']] ?? [$r['email_status'], 'badge-secondary']; ?>
                    <tr><td><?= date('j M Y H:i', (int)strtotime($r['created_at'])) ?></td><td><?= $e($r['recipient_name']) ?><div class="cell-muted"><?= $e($r['email']) ?></div></td>
                        <td><?= $e(GREET_AUDIENCES[$r['audience']] ?? $r['audience']) ?></td><td><?= $e($r['subject']) ?></td><td><?= $r['in_app'] ? 'Yes' : 'No' ?></td><td><span class="badge <?= $class ?>"><?= $e($label) ?></span></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if (count($sent) === 300): ?><p class="cell-muted">The newest 300 are shown. Search to find older ones.</p><?php endif; ?>
        <?php endif; ?>
    </div></div>

<?php else: ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-gear" aria-hidden="true"></i> Automatic sending</h3></div>
        <div class="card-body">
            <form method="POST" action="greetings?view=settings">
                <?= csrf_field() ?><input type="hidden" name="action" value="settings">
                <div class="form-group"><label><input type="checkbox" name="enabled" value="1"<?= $settings['enabled'] ? ' checked' : '' ?>> Send messages automatically</label></div>
                <div class="form-group"><label for="gLimit">Most emails a day</label><input type="number" id="gLimit" name="email_daily_limit" class="form-control" min="0" max="100000" value="<?= $settings['email_daily_limit'] ?>">
                    <p class="form-hint">Keeps room in the mailbox's own daily limit for sign-in codes and other emails. Staff are emailed first, then members, then applicants. People over the limit still get the notification. 0 = no emails.</p></div>
                <button class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button>
            </form>
            <p class="cell-muted"><?= $settings['last_run_at'] ? 'Last checked ' . date('j M Y H:i', (int)strtotime($settings['last_run_at'])) . '.' : 'Not checked yet.' ?> Messages go out from <?= GREET_FROM_HOUR ?>:00 in the morning.</p>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-ban" aria-hidden="true"></i> People who asked not to get these messages</h3></div>
        <div class="card-body">
            <p class="cell-muted">Anyone with an account can also turn them off on My Profile, Notifications.</p>
            <form method="POST" action="greetings?view=settings" class="filters-bar"><?= csrf_field() ?><input type="hidden" name="action" value="stop">
                <input type="email" name="email" class="form-control" placeholder="Email address" aria-label="Email address" maxlength="190" required><button class="btn btn-secondary btn-sm">Stop messages</button></form>
            <?php if ($stopped): ?>
            <div class="table-responsive"><table class="table"><thead><tr><th>Email</th><th>Since</th><th>Actions</th></tr></thead><tbody>
                <?php foreach ($stopped as $r): ?>
                <tr><td><?= $e($r['email']) ?></td><td><?= date('j M Y', (int)strtotime($r['created_at'])) ?></td>
                    <td><form method="POST" action="greetings?view=settings"><?= csrf_field() ?><input type="hidden" name="action" value="allow"><input type="hidden" name="email" value="<?= $e($r['email']) ?>"><button class="btn btn-secondary btn-sm">Allow again</button></form></td></tr>
                <?php endforeach; ?>
            </tbody></table></div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>
</div>
<?php include 'includes/footer.php'; ?>
