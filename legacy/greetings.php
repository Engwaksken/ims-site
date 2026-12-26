<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Birthday and public holiday messages (see includes/greetings.php)
|--------------------------------------------------------------------------
| view=messages  the messages, who gets them; write, edit, test, delete
| view=upcoming  tabs: birthdays in the next 30 days, holidays in the next year
|                (add, edit, delete), each with this week, month and year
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

greet_add_yearly_holidays($conn);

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
            case 'holiday_save':
            case 'holiday_delete':
                if (!$canHolidays) {
                    $result = hr_result(false, 'Only people who manage leave can change public holidays.');
                } elseif ($action === 'holiday_save') {
                    $result = greet_save_holiday($conn, (string)($_POST['old_date'] ?? ''), (string)($_POST['date'] ?? ''), (string)($_POST['name'] ?? ''), $uid);
                } else {
                    $result = leave_delete_holiday($conn, (string)($_POST['date'] ?? ''));
                }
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
$periods = greet_periods();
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
    $birthdayCounts = array_map(static fn(array $p): int => count(greet_upcoming_birthdays($people, $p[1], greet_period_days($p[1], $p[2]))), $periods);
    $holidayCounts = array_map(static fn(array $p): int => count(greet_holidays($conn, $p[1], $p[2])), $periods);
    $known = array_fill_keys(array_keys(GREET_AUDIENCES), [0, 0]);
    foreach ($people as $p) {
        $known[$p['audience']][0]++;
        $known[$p['audience']][1] += $p['dob'] ? 1 : 0;
    }
} elseif ($view === 'sent') {
    $q = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '';
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $sent = hr_rows($conn, 'SELECT * FROM greeting_log WHERE recipient_name LIKE ? OR email LIKE ? OR subject LIKE ? ORDER BY log_id DESC LIMIT 300', 'sss', [$like, $like, $like]);
    $totals = array_map(static fn(array $p): array => hr_row($conn, "SELECT COUNT(*) AS messages, SUM(in_app) AS app, SUM(email_status = 'sent') AS emailed, SUM(email_status IN ('failed', 'limit')) AS missed
        FROM greeting_log WHERE created_at >= ?", 's', [$p[1] . ' 00:00:00']) ?? [], $periods);
} else {
    $stopped = array_filter(greet_optouts($conn), static fn(array $r): bool => $r['email'] !== null);
}
$periodIcons = ['week' => ['fa-calendar-week', 'blue'], 'month' => ['fa-calendar-days', 'green'], 'year' => ['fa-calendar', 'purple']];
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
    <div class="tab-shell" data-page-tabs="greetings-upcoming">
        <div class="tab-nav" role="tablist" aria-label="Coming up">
            <button type="button" role="tab" class="tab-btn active" aria-controls="greetBirthdays" aria-selected="true"><i class="fas fa-cake-candles" aria-hidden="true"></i> Birthdays in the next 30 days <span class="badge"><?= count($birthdays) ?></span></button>
            <button type="button" role="tab" class="tab-btn" aria-controls="greetHolidays" aria-selected="false"><i class="fas fa-flag" aria-hidden="true"></i> Public holidays in the next year <span class="badge"><?= count($holidays) ?></span></button>
        </div>
        <div class="tab-panels">
        <section class="tab-panel active" id="greetBirthdays" role="tabpanel">
        <div class="stats-grid reports-stats">
            <?php foreach ($periods as $k => [$label]): ?><?= evs_stat_card($periodIcons[$k][0], $periodIcons[$k][1], 'Birthdays ' . lcfirst($label), number_format($birthdayCounts[$k])) ?><?php endforeach; ?>
        </div>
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
            <p class="cell-muted">Staff set their date of birth on My Employee Profile. Members and applicants set it on My Profile, and it is also taken from applications that ask for it.
                Dates of birth we have: <?php foreach ($known as $k => [$all, $have]): ?><?= $e(mb_strtolower(preg_replace('/ \(.*/', '', GREET_AUDIENCES[$k]))) ?> <?= number_format($have) ?> of <?= number_format($all) ?><?= $k === array_key_last($known) ? '.' : ', ' ?><?php endforeach; ?></p>
        </section>
        <section class="tab-panel" id="greetHolidays" role="tabpanel">
        <div class="stats-grid reports-stats">
            <?php foreach ($periods as $k => [$label]): ?><?= evs_stat_card($periodIcons[$k][0], $periodIcons[$k][1], 'Holidays ' . lcfirst($label), $holidayCounts[$k]) ?><?php endforeach; ?>
        </div>
        <?php if ($canHolidays): ?><p><button type="button" class="btn btn-primary" data-holiday=""><i class="fas fa-plus" aria-hidden="true"></i> Add a holiday</button></p><?php endif; ?>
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
                        <td><div class="table-actions">
                            <?php if ($canHolidays): ?><button type="button" class="btn btn-info btn-sm" data-holiday="<?= $e($date) ?>" data-name="<?= $e($name) ?>"><i class="fas fa-pen" aria-hidden="true"></i> Edit</button><?php endif; ?>
                            <form method="POST" action="greetings?view=upcoming"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $skip ? 'unskip' : 'skip' ?>"><input type="hidden" name="date" value="<?= $e($date) ?>"><button class="btn btn-secondary btn-sm"><?= $skip ? 'Send on this day' : 'Do not send' ?></button></form>
                            <?php if ($canHolidays): ?><form method="POST" action="greetings?view=upcoming" data-confirm="Delete <?= $e($name) ?>? It will count as a working day in new leave requests." data-confirm-danger><?= csrf_field() ?><input type="hidden" name="action" value="holiday_delete"><input type="hidden" name="date" value="<?= $e($date) ?>"><button class="btn btn-danger btn-sm" aria-label="Delete <?= $e($name) ?>"><i class="fas fa-trash" aria-hidden="true"></i></button></form><?php endif; ?>
                        </div></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
        <?php if ($canHolidays): ?>
            <form method="POST" action="greetings?view=upcoming" class="filters-bar"><?= csrf_field() ?><input type="hidden" name="action" value="add_holidays">
                <select name="year" class="form-control" aria-label="Year"><?php foreach ([(int)date('Y'), (int)date('Y') + 1] as $y): ?><option<?= $y > (int)date('Y') && date('n') === '12' ? ' selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select>
                <button class="btn btn-secondary btn-sm">Add any missing Uganda holidays</button>
            </form>
            <p class="cell-muted">Uganda's holidays are added by themselves each year. Leave uses the same list, so these days are not counted as leave. Eid al-Fitr and Eid al-Adha are added by hand when their dates are announced.</p>
        <?php else: ?>
            <p class="cell-muted">HR and administrators add and edit public holidays.</p>
        <?php endif; ?>
        </section>
        </div>
    </div>
    <?php if ($canHolidays): ?>
    <div id="holidayModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="holidayTitle" aria-hidden="true">
        <div class="modal-content">
            <div class="modal-header"><h3 id="holidayTitle"><i class="fas fa-flag" aria-hidden="true"></i> <span>Add a holiday</span></h3><button type="button" class="modal-close" onclick="closeModal('holidayModal')" aria-label="Close">&times;</button></div>
            <form method="POST" action="greetings?view=upcoming" id="holidayForm">
                <div class="modal-body"><?= csrf_field() ?><input type="hidden" name="action" value="holiday_save"><input type="hidden" name="old_date" value="">
                    <div class="form-grid">
                        <div class="form-group"><label class="required" for="hDate">Date</label><input type="date" id="hDate" name="date" class="form-control" required></div>
                        <div class="form-group"><label class="required" for="hName">Name</label><input id="hName" name="name" class="form-control" maxlength="120" required placeholder="e.g. Eid al-Fitr"></div>
                    </div></div>
                <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('holidayModal')">Cancel</button> <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button></div>
            </form>
        </div>
    </div>
    <script>
    document.querySelectorAll('[data-holiday]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var form = document.getElementById('holidayForm');
            form.elements.old_date.value = form.elements.date.value = btn.dataset.holiday;
            form.elements.name.value = btn.dataset.name || '';
            document.querySelector('#holidayTitle span').textContent = btn.dataset.holiday ? 'Edit holiday' : 'Add a holiday';
            openModal('holidayModal');
        });
    });
    </script>
    <?php endif; ?>
    <?php include 'includes/page-tabs.php'; ?>

<?php elseif ($view === 'sent'): ?>
    <div class="stats-grid reports-stats">
        <?php foreach ($totals as $k => $t): ?>
        <?= evs_stat_card($periodIcons[$k][0], $periodIcons[$k][1], 'Sent ' . lcfirst($periods[$k][0]), number_format((int)($t['messages'] ?? 0)),
            number_format((int)($t['app'] ?? 0)) . ' notifications, ' . number_format((int)($t['emailed'] ?? 0)) . ' emails') ?>
        <?php endforeach; ?>
        <?= evs_stat_card('fa-triangle-exclamation', 'red', 'Emails not sent this month', number_format((int)($totals['month']['missed'] ?? 0))) ?>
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
