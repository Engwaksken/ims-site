<?php
declare(strict_types=1);

/* /enquiries: questions from /enquiry. Managers see all of them; other staff see the ones given to
   them. Logic: includes/enquiries.php. */

ob_start();
$page_title = 'Enquiries';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/event-summary.php';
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
        if ($action === 'reply') {
            [$ok, $message] = enq_reply($conn, $e, $body, $uid, (string)($_SESSION['full_name'] ?? ''));
            $go($here, $message, $ok ? 'success' : 'danger');
        }
        $ok = gb_run($conn, "INSERT INTO enquiry_messages (enquiry_id, kind, body, user_id, created_at) VALUES (?, 'note', ?, ?, ?)", 'isis', [$id, $body, $uid, $now]) > 0;
        $go($here, $ok ? 'Note saved. Only staff see it.' : 'The note could not be saved.', $ok ? 'success' : 'danger');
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

$mine = $canAll ? '1 = 1' : 'e.assigned_to = ' . $uid;
$filters = [
    'open' => ['Open', "e.status IN ('New', 'Replied')"],
    'new' => ['Not answered', "e.status = 'New'"],
    'me' => ['Given to me', 'e.assigned_to = ' . $uid],
    'done' => ['Done', "e.status = 'Done'"],
    'spam' => ['Spam', "e.status = 'Spam'"],
];
$show = isset($filters[$_GET['show'] ?? '']) ? (string)$_GET['show'] : 'open';

include 'includes/header.php';
?>
<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-circle-question" aria-hidden="true"></i> Enquiries</h1>
            <p>Questions sent on the public <a href="enquiry" target="_blank" rel="noopener" style="color:inherit;text-decoration:underline">enquiry form</a>.</p>
        </div>
        <?php if ($e): ?><div class="hero-actions"><a class="btn" href="enquiries"><i class="fas fa-arrow-left" aria-hidden="true"></i> All enquiries</a></div><?php endif; ?>
    </div>
<?php if ($e):
    [$label, $class] = ENQ_STATUSES[$e['status']] ?? [$e['status'], 'status-draft'];
    $thread = gb_rows($conn, 'SELECT m.*, u.full_name FROM enquiry_messages m LEFT JOIN users u ON u.user_id = m.user_id WHERE m.enquiry_id = ? ORDER BY m.message_id', 'i', [$id]);
    $button = static fn(string $status, string $icon, string $text, string $style): string => '<form method="post" action="enquiries" style="display:inline-block;margin:0 6px 6px 0">' . csrf_field()
        . '<input type="hidden" name="action" value="status"><input type="hidden" name="enquiry_id" value="' . $id . '"><input type="hidden" name="status" value="' . $status
        . '"><button class="btn ' . $style . '" type="submit"><i class="fas ' . $icon . '" aria-hidden="true"></i> ' . $text . '</button></form>';
    ?>
    <div class="card">
        <div class="card-header"><h3><?= gb_e(ENQ_TOPICS[$e['topic']] ?? $e['topic']) ?></h3><span class="status-pill <?= $class ?>"><?= gb_e($label) ?></span></div>
        <div class="card-body">
            <p><strong><?= gb_e($e['full_name']) ?></strong><?= $e['organisation'] ? ', ' . gb_e($e['organisation']) : '' ?><br>
                <a href="mailto:<?= gb_e($e['email']) ?>"><?= gb_e($e['email']) ?></a><br><a href="tel:<?= gb_e(preg_replace('/[^+0-9]/', '', $e['phone'])) ?>"><?= gb_e($e['phone']) ?></a></p>
            <p style="white-space:pre-line;overflow-wrap:anywhere"><?= gb_e($e['message']) ?></p>
            <p><small>Sent <?= date('j F Y, g:i A', strtotime($e['created_at'])) ?><?= $e['preferred_date'] ? '. Would like to visit on ' . date('l j F Y', strtotime($e['preferred_date'])) : '' ?><?= $e['heard_from'] ? '. Heard about us from: ' . gb_e($e['heard_from']) : '' ?></small></p>
        </div>
    </div>
    <?php foreach ($thread as $m): $isReply = $m['kind'] === 'reply'; ?>
        <div class="card"><div class="card-body">
            <p><strong><i class="fas <?= $isReply ? 'fa-reply' : 'fa-note-sticky' ?>" aria-hidden="true"></i> <?= $isReply ? 'Answer' : 'Staff note' ?></strong> by <?= gb_e($m['full_name'] ?: 'someone') ?>, <?= date('j M Y, g:i A', strtotime($m['created_at'])) ?><?php if ($isReply && !(int)$m['emailed']): ?> <span class="status-pill status-rejected">Not sent</span><?php endif; ?></p>
            <p style="white-space:pre-line;overflow-wrap:anywhere"><?= gb_e($m['body']) ?></p>
        </div></div>
    <?php endforeach; ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-reply" aria-hidden="true"></i> Answer</h3></div>
        <div class="card-body">
            <form method="post" action="enquiries">
                <?= csrf_field() ?><input type="hidden" name="enquiry_id" value="<?= $id ?>">
                <div class="form-group"><label for="e-body">Your answer or note</label><textarea class="form-control" id="e-body" name="body" rows="6" maxlength="6000" required></textarea><small>An answer is emailed to <?= gb_e($e['email']) ?> with your name. If they write back, it goes to your hub email inbox, not here.</small></div>
                <button class="btn btn-primary" type="submit" name="action" value="reply"><i class="fas fa-paper-plane" aria-hidden="true"></i> Email this answer</button>
                <button class="btn btn-secondary" type="submit" name="action" value="note"><i class="fas fa-note-sticky" aria-hidden="true"></i> Save as a staff note</button>
            </form>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-list-check" aria-hidden="true"></i> Next step</h3></div>
        <div class="card-body">
            <?php if ($canAll): ?>
            <form method="post" action="enquiries" class="filters-bar">
                <?= csrf_field() ?><input type="hidden" name="action" value="assign"><input type="hidden" name="enquiry_id" value="<?= $id ?>">
                <select class="form-control" name="assigned_to" aria-label="Who answers this"><option value="0">Nobody yet</option><?php foreach ($staff as $sid => $name): ?><option value="<?= $sid ?>"<?= (int)$e['assigned_to'] === $sid ? ' selected' : '' ?>><?= gb_e($name) ?></option><?php endforeach; ?></select>
                <button class="btn btn-secondary" type="submit"><i class="fas fa-user-tag" aria-hidden="true"></i> Give to this person</button>
            </form>
            <?php endif; ?>
            <div style="margin-top:14px">
                <?php if (in_array($e['status'], ['Done', 'Spam'], true)): ?><?= $button('New', 'fa-rotate-left', 'Open again', 'btn-secondary') ?>
                <?php else: ?><?= $button('Done', 'fa-check', 'Mark as done', 'btn-success') ?><?= $button('Spam', 'fa-ban', 'This is spam', 'btn-secondary') ?><?php endif; ?>
                <?php if ($canMember && $e['status'] !== 'Spam'): ?><form method="post" action="enquiries" style="display:inline-block"><?= csrf_field() ?><input type="hidden" name="action" value="member"><input type="hidden" name="enquiry_id" value="<?= $id ?>"><button class="btn btn-secondary" type="submit"><i class="fas fa-user-check" aria-hidden="true"></i> Make member</button></form><?php endif; ?>
            </div>
        </div>
    </div>
<?php else:
    $c = gb_rows($conn, "SELECT SUM(e.status = 'New') AS n, SUM(e.status = 'Replied') AS r, SUM(e.status = 'Done') AS d, SUM(e.status IN ('New', 'Replied') AND e.assigned_to IS NULL) AS u FROM enquiries e WHERE $mine")[0] ?? [];
    $rows = gb_rows($conn, "SELECT e.*, u.full_name AS assigned_name FROM enquiries e LEFT JOIN users u ON u.user_id = e.assigned_to
        WHERE $mine AND {$filters[$show][1]} ORDER BY " . (in_array($show, ['open', 'new'], true) ? "e.status = 'New' DESC, e.created_at" : 'e.created_at DESC') . ' LIMIT 300'); ?>
    <div class="stats-grid">
        <?= evs_stat_card('fa-envelope-open', 'amber', 'Not answered', (int)($c['n'] ?? 0)) ?>
        <?= evs_stat_card('fa-user-slash', 'red', 'Given to nobody', (int)($c['u'] ?? 0)) ?>
        <?= evs_stat_card('fa-reply', 'blue', 'Answered, still open', (int)($c['r'] ?? 0)) ?>
        <?= evs_stat_card('fa-circle-check', 'green', 'Done', (int)($c['d'] ?? 0)) ?>
    </div>
    <div class="card">
        <div class="card-body"><form method="GET" action="enquiries" class="filters-bar">
            <select name="show" class="form-control" aria-label="Show" onchange="this.form.submit()"><?php foreach ($filters as $k => [$text]): ?><option value="<?= $k ?>"<?= $show === $k ? ' selected' : '' ?>><?= $text ?></option><?php endforeach; ?></select>
            <noscript><button class="btn btn-secondary" type="submit">Show</button></noscript>
        </form></div>
        <?php if (!$rows): ?><div class="card-body"><p>No enquiries here.</p></div><?php else: ?>
        <div class="table-responsive"><table class="table data-table">
            <thead><tr><th>From</th><th>About</th><th>Question</th><th>Sent</th><th>With</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody><?php foreach ($rows as $r): [$label, $class] = ENQ_STATUSES[$r['status']] ?? [$r['status'], 'status-draft']; ?>
                <tr>
                    <td><strong><?= gb_e($r['full_name']) ?></strong><?= $r['organisation'] ? '<br><small>' . gb_e($r['organisation']) . '</small>' : '' ?></td>
                    <td><?= gb_e(ENQ_TOPICS[$r['topic']] ?? $r['topic']) ?></td>
                    <td style="overflow-wrap:anywhere"><?= gb_e(mb_strimwidth($r['message'], 0, 90, '...')) ?></td>
                    <td><?= date('j M Y', strtotime($r['created_at'])) ?></td>
                    <td><?= gb_e($r['assigned_name'] ?: 'Nobody yet') ?></td>
                    <td><span class="status-pill <?= $class ?>"><?= gb_e($label) ?></span></td>
                    <td><a class="btn btn-primary btn-sm" href="enquiries?id=<?= (int)$r['enquiry_id'] ?>">Open</a></td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
    </div>
<?php endif; ?>
</div>
<?php include 'includes/footer.php';
