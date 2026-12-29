<?php
declare(strict_types=1);

/* /enquiries: questions from /enquiry, laid out like an email inbox (css/enquiries.css). Managers see all of them; other staff see the ones given to
   them. Logic: includes/enquiries.php. */

ob_start();
$page_title = 'Enquiries';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/enquiries.php';
require_login();

$uid = (int)$_SESSION['user_id'];
$canAll = enq_can_manage();
$canMember = ims_allowed('hub_operations.manage', ['Administrator', 'Operations/Admin'], 'Add and edit hub members, subscriptions and receipts');
$go = static function (string $to, string $message, string $type = 'success'): never {
    $_SESSION['notification'] = ['message' => $message, 'type' => $type];
    header('Location: ' . $to, true, 303);
    exit;
};

if (!($canAll ? enq_ensure_schema($conn) : enq_ready($conn))) {
    if (!$canAll) {
        $go('dashboard', 'You do not have access to Enquiries.', 'danger');
    }
    include 'includes/header.php';
    echo '<div class="alert alert-warning">Enquiries could not be set up in the database. Please ask IT to run database/migrations/2026_12_23_enquiries.sql.</div>';
    include 'includes/footer.php';
    exit;
}
if (!$canAll && !gb_rows($conn, 'SELECT enquiry_id FROM enquiries WHERE assigned_to = ? LIMIT 1', 'i', [$uid])) {
    $go('dashboard', 'You do not have access to Enquiries.', 'danger');
}

$canReplies = enr_can_manage();
if ($canAll || $canReplies) {
    enr_ensure_schema($conn);
}
$lateIds = array_column(array_filter(enr_waiting($conn, new DateTimeImmutable()), static fn(array $r): bool => $r['late']), 'enquiry_id');
$folders = [
    'inbox' => ['Inbox', 'fa-inbox', "e.status IN ('New', 'Replied')"],
    'new' => ['Not answered', 'fa-envelope', "e.status = 'New'"],
    'late' => ['Late', 'fa-clock', "e.status = 'New' AND e.enquiry_id IN (" . implode(',', array_map('intval', $lateIds ?: [0])) . ')'],
    'me' => ['Given to me', 'fa-user-tag', "e.status IN ('New', 'Replied') AND e.assigned_to = " . $uid],
    'answered' => ['Answered', 'fa-reply', "e.status = 'Replied'"],
    'done' => ['Done', 'fa-circle-check', "e.status = 'Done'"],
    'spam' => ['Spam', 'fa-ban', "e.status = 'Spam'"],
    'all' => ['All', 'fa-layer-group', "e.status <> 'Spam'"],
];
$mine = $canAll ? '1 = 1' : 'e.assigned_to = ' . $uid;
$in = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$folder = is_string($in['folder'] ?? null) && isset($folders[$in['folder']]) ? $in['folder'] : 'inbox';
$kind = is_string($in['kind'] ?? null) && isset(ENQ_KINDS[$in['kind']]) ? $in['kind'] : 'all';
$q = is_string($in['q'] ?? null) ? mb_substr(trim($in['q']), 0, 100) : '';
$listUrl = static fn(array $with = []): string => 'enquiries?' . http_build_query(array_filter($with + ['folder' => $folder, 'kind' => $kind === 'all' ? '' : $kind, 'q' => $q], static fn($v): bool => $v !== '' && $v !== null));

// Ticked rows in the list.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bulk') {
    csrf_protect();
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? []))))), 0, 100);
    $status = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
    if (!$ids || !in_array($status, ['New', 'Done', 'Spam'], true)) {
        $go($listUrl(), 'Tick at least one enquiry first.', 'info');
    }
    // Opening again: one that was answered goes back to Answered.
    $set = $status === 'New' ? "IF(EXISTS (SELECT 1 FROM enquiry_messages m WHERE m.enquiry_id = e.enquiry_id AND m.kind = 'reply' AND m.emailed = 1), 'Replied', 'New')" : "'$status'";
    $n = gb_run($conn, "UPDATE enquiries e SET e.status = $set, e.updated_at = ? WHERE $mine AND e.enquiry_id IN (" . implode(',', $ids) . ')', 's', [date('Y-m-d H:i:s')]);
    log_action($uid, 'Enquiry Status', 'enquiries', null, 'Marked ' . $status . ': ' . implode(', ', $ids));
    $go($listUrl(), max(0, $n) . ($n === 1 ? ' enquiry' : ' enquiries') . ' ' . ['New' => 'moved to the inbox', 'Done' => 'marked as done', 'Spam' => 'marked as spam'][$status] . '.');
}

$id = (int)($_POST['enquiry_id'] ?? $_GET['id'] ?? 0);
$e = $id > 0 ? enq_get($conn, $id) : null;
if ($id > 0 && (!$e || (!$canAll && (int)$e['assigned_to'] !== $uid))) {
    $go('enquiries', 'Enquiry not found.', 'danger');
}
$staff = $e && $canAll ? enq_staff($conn) : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_protect();
    $action = $_POST['action'] ?? '';
    $here = 'enquiries?id=' . $id;
    $now = date('Y-m-d H:i:s');
    if (!$e) {
        $go('enquiries', 'Enquiry not found.', 'danger');
    }
    if ($action === 'reply' || $action === 'note') {
        $body = enq_text($_POST['body'] ?? '', 6000);
        if ($body === '') {
            $go($here, 'Please write something first.', 'danger');
        }
        if ($action === 'reply' && stripos($body, '[CHECK') !== false) {
            $_SESSION['enq_typed'] = [$id, $body];
            $go($here, 'Fill in the parts marked [CHECK] first, then send.', 'danger');
        }
        if ($action === 'reply') {
            [$ok, $message] = enq_reply($conn, $e, $body, $uid, (string)($_SESSION['full_name'] ?? ''));
            $go($here, $message, $ok ? 'success' : 'danger');
        }
        $ok = gb_run($conn, "INSERT INTO enquiry_messages (enquiry_id, kind, body, user_id, created_at) VALUES (?, 'note', ?, ?, ?)", 'isis', [$id, $body, $uid, $now]) > 0;
        $go($here, $ok ? 'Note saved. Only staff see it.' : 'The note could not be saved.', $ok ? 'success' : 'danger');
    }
    if ($action === 'draft') {
        [$ok, $text] = enr_draft($conn, $e, $uid);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/json');
        exit(json_encode([$ok ? 'draft' : 'error' => $text], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
    if ($action === 'status' && isset(ENQ_STATUSES[$_POST['status'] ?? ''])) {
        gb_run($conn, 'UPDATE enquiries SET status = ?, updated_at = ? WHERE enquiry_id = ?', 'ssi', [$_POST['status'], $now, $id]);
        log_action($uid, 'Enquiry Status', 'enquiries', $id, 'Marked ' . $_POST['status']);
        $go(in_array($_POST['status'], ['Done', 'Spam'], true) ? 'enquiries' : $here, 'Marked as ' . strtolower(ENQ_STATUSES[$_POST['status']][0]) . '.');
    }
    if ($action === 'assign' && $canAll) {
        $to = (int)($_POST['assigned_to'] ?? 0);
        if ($to !== 0 && !isset($staff[$to])) {
            $go($here, 'Please choose someone from the list.', 'danger');
        }
        gb_run($conn, 'UPDATE enquiries SET assigned_to = NULLIF(?, 0), updated_at = ? WHERE enquiry_id = ?', 'isi', [$to, $now, $id]);
        log_action($uid, 'Enquiry Assigned', 'enquiries', $id, $to ? 'Given to ' . $staff[$to] : 'Given to nobody');
        if ($to && $to !== $uid && $to !== (int)$e['assigned_to']) {
            notify_user($to, 'Enquiry for you to answer', $e['full_name'] . ' asked about: ' . (ENQ_TOPICS[$e['topic']] ?? 'a question'), 'info', $id, 'enquiry');
        }
        $go($here, $to ? 'Given to ' . $staff[$to] . '.' : 'Nobody has this enquiry now.');
    }
    if ($action === 'member' && $canMember) {
        if (!gb_ensure_schema($conn)) {
            $go($here, 'Guest accounts are not set up.', 'danger');
        }
        gb_run($conn, 'INSERT IGNORE INTO guest_accounts (email, full_name, phone, organisation, created_at) VALUES (?, ?, ?, ?, ?)', 'sssss',
            [$e['email'], $e['full_name'], $e['phone'], $e['organisation'], $now]);
        $g = gb_rows($conn, 'SELECT guest_id, member_id FROM guest_accounts WHERE email = ?', 's', [$e['email']])[0] ?? null;
        if (!$g || !empty($g['member_id'])) {
            $go($here, $g ? $e['full_name'] . ' is already a member.' : 'The guest account could not be made.', $g ? 'info' : 'danger');
        }
        $go('guest-bookings?view=guests&make=' . (int)$g['guest_id'], 'Check the details, then make ' . $e['full_name'] . ' a member.', 'info');
    }
    $go($here, 'Nothing was changed.', 'info');
}

$counts = gb_rows($conn, 'SELECT ' . implode(', ', array_map(static fn(string $k): string => "SUM({$folders[$k][2]}) AS `$k`", array_keys($folders))) . " FROM enquiries e WHERE $mine AND " . ENQ_KINDS[$kind][2])[0] ?? [];
$tabCounts = gb_rows($conn, 'SELECT ' . implode(', ', array_map(static fn(string $k): string => 'SUM(' . ENQ_KINDS[$k][2] . ") AS `$k`", array_keys(ENQ_KINDS)))
    . " FROM enquiries e WHERE $mine AND {$folders[$folder][2]}")[0] ?? [];
$canBookings = ims_allowed('guest_bookings.view', ['Administrator', 'Operations/Admin', 'Finance', 'Accountant'], 'Open the Guest Bookings page');
/** Time for today, day and month this year, else the full date. */
$when = static function (string $at): string {
    $t = strtotime($at);
    return date('Y-m-d', $t) === date('Y-m-d') ? date('g:i A', $t) : date(date('Y', $t) === date('Y') ? 'j M' : 'j M Y', $t);
};
$face = static fn(string $name, string $class = ''): string => '<span class="enq-face ' . $class . '" aria-hidden="true">' . gb_e(mb_strtoupper(mb_substr(trim($name) ?: '?', 0, 1))) . '</span>';

include 'includes/header.php';
?>
<link rel="stylesheet" href="css/enquiries.css?v=<?= (int)@filemtime(dirname(__DIR__) . '/public/css/enquiries.css') ?>">
<div class="enq">
    <nav class="enq-folders" aria-label="Folders">
        <?php foreach ($folders as $k => [$text, $icon]): $c = (int)($counts[$k] ?? 0); ?>
            <a href="<?= gb_e($listUrl(['folder' => $k, 'q' => ''])) ?>"<?= $k === $folder && !$e ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <span><?= $text ?></span><?php if ($c && !in_array($k, ['done', 'all'], true)): ?> <b><?= $c ?></b><?php endif; ?></a>
        <?php endforeach; ?>
        <a class="enq-form-link" href="enquiry" target="_blank" rel="noopener"><i class="fas fa-up-right-from-square" aria-hidden="true"></i> <span>Public form</span></a>
        <?php if ($canReplies): ?><a href="enquiry-settings"><i class="fas fa-reply-all" aria-hidden="true"></i> <span>Replies and hours</span></a><?php endif; ?>
    </nav>
    <section class="enq-main">
<?php if ($e):
    [$label, $class] = ENQ_STATUSES[$e['status']] ?? [$e['status'], 'status-draft'];
    $closed = in_array($e['status'], ['Done', 'Spam'], true);
    $thread = gb_rows($conn, 'SELECT m.*, u.full_name FROM enquiry_messages m LEFT JOIN users u ON u.user_id = m.user_id WHERE m.enquiry_id = ? ORDER BY m.message_id', 'i', [$id]);
    $button = static fn(string $action, string $status, string $icon, string $text): string => '<form method="post" action="enquiries">' . csrf_field()
        . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="enquiry_id" value="' . $id . '"><input type="hidden" name="status" value="' . $status
        . '"><button class="enq-tool" type="submit"><i class="fas ' . $icon . '" aria-hidden="true"></i> <span>' . $text . '</span></button></form>';
    ?>
        <div class="enq-bar">
            <a class="enq-tool" href="<?= gb_e($listUrl()) ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> <span>Back</span></a>
            <?= $closed ? $button('status', 'New', 'fa-inbox', 'Move to inbox') : $button('status', 'Done', 'fa-check', 'Done') . $button('status', 'Spam', 'fa-ban', 'Spam') ?>
            <?= $canMember && $e['status'] !== 'Spam' ? $button('member', '', 'fa-user-check', 'Make member') : '' ?>
        </div>
        <div class="enq-subject">
            <h2><?= gb_e(ENQ_TOPICS[$e['topic']] ?? $e['topic']) ?></h2>
            <span class="status-pill <?= $class ?>"><?= gb_e($label) ?></span>
        </div>
        <?php if ($canAll): ?>
        <form method="post" action="enquiries" class="enq-assign">
            <?= csrf_field() ?><input type="hidden" name="action" value="assign"><input type="hidden" name="enquiry_id" value="<?= $id ?>">
            <label for="e-who">Given to</label>
            <select class="form-control" id="e-who" name="assigned_to"><option value="0">Nobody yet</option><?php foreach ($staff as $sid => $name): ?><option value="<?= $sid ?>"<?= (int)$e['assigned_to'] === (int)$sid ? ' selected' : '' ?>><?= gb_e($name) ?></option><?php endforeach; ?></select>
            <button class="btn btn-secondary btn-sm" type="submit">Save</button>
        </form>
        <?php endif; ?>
        <article class="enq-msg">
            <?= $face($e['full_name']) ?>
            <div>
                <header><strong><?= gb_e($e['full_name']) ?></strong><?= $e['organisation'] ? ' <span>' . gb_e($e['organisation']) . '</span>' : '' ?><time><?= date('j M Y, g:i A', strtotime($e['created_at'])) ?></time></header>
                <p class="enq-to"><a href="mailto:<?= gb_e($e['email']) ?>"><?= gb_e($e['email']) ?></a> <a href="tel:<?= gb_e(preg_replace('/[^+0-9]/', '', $e['phone'])) ?>"><?= gb_e($e['phone']) ?></a></p>
                <div class="enq-text"><?= gb_e($e['message']) ?></div>
                <?php if ($e['preferred_date'] || $e['heard_from']): ?><p class="enq-to"><?= $e['preferred_date'] ? 'Would like to visit on ' . date('l j F Y', strtotime($e['preferred_date'])) . '. ' : '' ?><?= $e['heard_from'] ? 'Heard about us from: ' . gb_e($e['heard_from']) : '' ?></p><?php endif; ?>
            </div>
        </article>
        <?php foreach ($thread as $m): $isAuto = $m['kind'] === 'auto'; $isReply = $isAuto || $m['kind'] === 'reply'; $by = $isAuto ? 'Automatic reply' : ($m['full_name'] ?: 'Someone'); ?>
        <article class="enq-msg<?= $isReply ? '' : ' is-note' ?>">
            <?= $face($by, 'is-staff') ?>
            <div>
                <header><strong><?= gb_e($by) ?></strong><?php if ($isReply && !(int)$m['emailed']): ?> <span class="status-pill status-rejected">Not sent</span><?php endif; ?><time><?= date('j M Y, g:i A', strtotime($m['created_at'])) ?></time></header>
                <p class="enq-to"><?= $isReply ? 'to ' . gb_e($e['full_name']) : '<i class="fas fa-lock" aria-hidden="true"></i> Staff note, not emailed' ?></p>
                <div class="enq-text"><?= $isReply ? enr_links($m['body']) : gb_e($m['body']) ?></div>
            </div>
        </article>
        <?php endforeach; ?>
        <?php $saved = enr_answers($conn, (string)$e['topic']); $typed = ($_SESSION['enq_typed'][0] ?? 0) === $id ? $_SESSION['enq_typed'][1] : ''; unset($_SESSION['enq_typed']); $aiDrafts = enr_settings($conn)['ai_drafts'] === '1'; ?>
        <div class="enq-compose">
            <?php foreach (['reply' => ['fa-reply', 'Reply', 'Write your answer', 'Send', 'fa-paper-plane'], 'note' => ['fa-note-sticky', 'Staff note', 'Only staff will see this', 'Save note', 'fa-lock']] as $k => [$icon, $text, $hint, $send, $sendIcon]): ?>
            <details name="enq-compose"<?= $k === 'reply' && $typed !== '' ? ' open' : '' ?>>
                <summary><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $text ?></summary>
                <form method="post" action="enquiries">
                    <?= csrf_field() ?><input type="hidden" name="enquiry_id" value="<?= $id ?>"><input type="hidden" name="action" value="<?= $k ?>">
                    <?php if ($k === 'reply'): ?><p class="enq-to">To: <?= gb_e($e['full_name']) ?>, <?= gb_e($e['email']) ?></p>
                    <?php if ($saved || $aiDrafts): ?><div class="enq-help">
                        <?php if ($saved): ?><select class="form-control" id="enq-saved" aria-label="Use a saved answer"><option value="">Use a saved answer</option><?php foreach ($saved as $a): ?><option value="<?= gb_e($a['body']) ?>"><?= gb_e($a['question']) ?></option><?php endforeach; ?></select><?php endif; ?>
                        <?php if ($aiDrafts): ?><button type="button" class="btn btn-secondary btn-sm" id="enq-draft"><i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i> <span>Draft with AI</span></button><?php endif; ?>
                        <span id="enq-help-note" role="status"></span></div><?php endif; ?><?php endif; ?>
                    <textarea class="form-control" name="body" rows="7" maxlength="6000" required aria-label="<?= $hint ?>" placeholder="<?= $hint ?>"><?= $k === 'reply' ? gb_e($typed) : '' ?></textarea>
                    <button class="btn btn-primary" type="submit"><i class="fas <?= $sendIcon ?>" aria-hidden="true"></i> <?= $send ?></button>
                    <?php if ($k === 'reply'): ?><small>The greeting and your name are added for you. If they write back, it goes to the hub email inbox, not here.</small><?php endif; ?>
                </form>
            </details>
            <?php endforeach; ?>
        </div>
<?php else:
    $where = "$mine AND {$folders[$folder][2]} AND " . ENQ_KINDS[$kind][2];
    $types = '';
    $params = [];
    if ($q !== '') {
        $where .= " AND CONCAT_WS(' ', e.full_name, e.email, e.phone, e.organisation, e.message) LIKE ?";
        $types = 's';
        $params = ['%' . addcslashes($q, '%_\\') . '%'];
    }
    $total = (int)(gb_rows($conn, "SELECT COUNT(*) AS n FROM enquiries e WHERE $where", $types, $params)[0]['n'] ?? 0);
    $size = 50;
    $page = max(1, min((int)($_GET['page'] ?? 1), (int)ceil($total / $size)));
    $from = ($page - 1) * $size;
    $rows = gb_rows($conn, "SELECT e.*, u.full_name AS assigned_name FROM enquiries e LEFT JOIN users u ON u.user_id = e.assigned_to
        WHERE $where ORDER BY e.created_at DESC, e.enquiry_id DESC LIMIT $from, $size", $types, $params);
    $back = in_array($folder, ['done', 'spam'], true); ?>
        <nav class="enq-kinds" aria-label="Kind of enquiry">
            <?php foreach (ENQ_KINDS as $k => [$text, $icon]): ?><a href="<?= gb_e($listUrl(['kind' => $k === 'all' ? '' : $k])) ?>"<?= $k === $kind ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $text ?><?php if ((int)($tabCounts[$k] ?? 0)): ?> <b><?= (int)$tabCounts[$k] ?></b><?php endif; ?></a><?php endforeach; ?>
            <?php if ($canBookings): ?><a href="guest-bookings"><i class="fas fa-door-open" aria-hidden="true"></i> Bookings</a><?php endif; ?>
        </nav>
        <form class="enq-search" method="get" action="enquiries" role="search">
            <input type="hidden" name="folder" value="<?= $folder ?>"><input type="hidden" name="kind" value="<?= $kind ?>">
            <i class="fas fa-search" aria-hidden="true"></i>
            <input type="search" name="q" value="<?= gb_e($q) ?>" placeholder="Search <?= strtolower($folders[$folder][0]) ?>" aria-label="Search enquiries" maxlength="100">
        </form>
        <form method="post" action="enquiries" id="enq-list">
            <?= csrf_field() ?><input type="hidden" name="action" value="bulk"><input type="hidden" name="folder" value="<?= $folder ?>"><input type="hidden" name="kind" value="<?= $kind ?>"><input type="hidden" name="q" value="<?= gb_e($q) ?>">
            <div class="enq-bar">
                <?php if ($rows): ?>
                <label class="enq-tick"><input type="checkbox" id="enq-all" aria-label="Tick all"></label>
                <?php if ($back): ?><button class="enq-tool" type="submit" name="status" value="New"><i class="fas fa-inbox" aria-hidden="true"></i> <span>Move to inbox</span></button>
                <?php else: ?><button class="enq-tool" type="submit" name="status" value="Done"><i class="fas fa-check" aria-hidden="true"></i> <span>Done</span></button><button class="enq-tool" type="submit" name="status" value="Spam"><i class="fas fa-ban" aria-hidden="true"></i> <span>Spam</span></button><?php endif; ?>
                <?php endif; ?>
                <span class="enq-pages"><?= $total ? ($from + 1) . ' to ' . ($from + count($rows)) . ' of ' . $total : '' ?>
                    <?php if ($page > 1): ?><a class="enq-tool" href="<?= gb_e($listUrl(['page' => $page - 1])) ?>" aria-label="Newer"><i class="fas fa-chevron-left" aria-hidden="true"></i></a><?php endif; ?>
                    <?php if ($from + $size < $total): ?><a class="enq-tool" href="<?= gb_e($listUrl(['page' => $page + 1])) ?>" aria-label="Older"><i class="fas fa-chevron-right" aria-hidden="true"></i></a><?php endif; ?></span>
            </div>
            <?php if (!$rows): ?><p class="enq-empty"><i class="fas <?= $folders[$folder][1] ?>" aria-hidden="true"></i><br><?= $q !== '' ? 'Nothing found for "' . gb_e($q) . '".' : 'Nothing in ' . $folders[$folder][0] . ($kind === 'all' ? '' : ' under ' . ENQ_KINDS[$kind][0]) . '.' ?></p><?php endif; ?>
            <ul class="enq-rows"<?= sd_list('enquiry', 'input[name=\'ids[]\']') ?>>
            <?php foreach ($rows as $r): ?>
                <li<?= sd_row('enquiry', $r) ?><?= $r['status'] === 'New' ? ' class="is-new"' : '' ?>>
                    <label class="enq-tick"><input type="checkbox" name="ids[]" value="<?= (int)$r['enquiry_id'] ?>" aria-label="Tick the question from <?= gb_e($r['full_name']) ?>"></label>
                    <a href="<?= gb_e($listUrl(['id' => (int)$r['enquiry_id']])) ?>">
                        <?= $face($r['full_name']) ?>
                        <span class="enq-from"><?php if ($r['status'] === 'Replied'): ?><i class="fas fa-reply" aria-label="Answered" role="img"></i> <?php endif; ?><?= gb_e($r['full_name']) ?></span>
                        <span class="enq-line"><span class="enq-topic"><?= gb_e(ENQ_TOPICS[$r['topic']] ?? $r['topic']) ?></span> <span class="enq-snip"><?= gb_e(mb_strimwidth((string)preg_replace('/\s+/u', ' ', $r['message']), 0, 160, '...')) ?></span></span>
                        <span class="enq-who"><?= $r['assigned_name'] ? '<i class="fas fa-user" aria-hidden="true"></i> ' . gb_e($r['assigned_name']) : '' ?></span>
                        <time><?= $when($r['created_at']) ?></time>
                    </a>
                </li>
            <?php endforeach; ?>
            </ul>
        </form>
<?php endif; ?>
    </section>
</div>
<script>
(function () {
    var all = document.getElementById('enq-all');
    if (all) {
        all.addEventListener('change', function () {
            document.querySelectorAll('#enq-list input[name="ids[]"]').forEach(function (box) { box.checked = all.checked; });
        });
    }
    var saved = document.getElementById('enq-saved'), draft = document.getElementById('enq-draft'), note = document.getElementById('enq-help-note');
    function put(text) {
        var box = document.querySelector('.enq-compose textarea');
        box.value = box.value.trim() ? box.value.trim() + '\n\n' + text : text;
        box.focus();
    }
    if (saved) {
        saved.addEventListener('change', function () {
            if (saved.value) { put(saved.value); note.textContent = 'Read it and change what does not fit.'; }
            saved.selectedIndex = 0;
        });
    }
    if (draft) {
        draft.addEventListener('click', function () {
            var data = new FormData(draft.form);
            data.set('action', 'draft');
            data.delete('body');
            draft.disabled = true;
            note.textContent = 'Writing a draft...';
            fetch('enquiries', {method: 'POST', body: data, credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (r) {
                if (r.draft) { put(r.draft); }
                note.textContent = r.draft ? 'AI wrote this. Check every fact before you send it.' : r.error;
            }).catch(function () { note.textContent = 'No draft came back. Please write the answer yourself.'; }).finally(function () { draft.disabled = false; });
        });
    }
    document.querySelectorAll('.enq-compose details').forEach(function (d) {
        d.addEventListener('toggle', function () {
            if (!d.open) { return; }
            // Browsers that do not know <details name> keep both open.
            document.querySelectorAll('.enq-compose details').forEach(function (o) { if (o !== d) { o.open = false; } });
            d.querySelector('textarea').focus();
        });
    });
})();
</script>
<?php include 'includes/footer.php';
