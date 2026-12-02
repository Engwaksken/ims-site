<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| E-Signatures
|--------------------------------------------------------------------------
| Upload a PDF, choose who signs / approves and in what order, place their
| fields, send. Each person is notified in turn; after the last approval the
| signed document is returned to the sender. Workflow and storage:
| includes/esign.php. Viewer / field editor / signature pad: public/js/esign.js.
|
|   esign                    lists (?view=action|sent|inbox|all)
|   esign?new=1              new document
|   esign?edit=ID            edit a draft's details / recipients / file
|   esign?id=ID              draft: place fields + send; your turn: sign;
|                            otherwise: status, history and downloads
*/

$page_title = 'E-Signatures';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/esign.php';
require_login('login');

$uid = (int)($_SESSION['user_id'] ?? 0);

if (!esg_ensure_schema($conn)) {
    include 'includes/header.php'; ?>
    <div class="card"><div class="card-body"><div class="alert alert-warning">E-Signatures are unavailable: the database tables could not be created. Ask an Administrator to run database/migrations/2026_12_02_esign.sql.</div></div></div>
    <?php include 'includes/footer.php';
    exit;
}

$canSend = esg_can_send();
$canViewAll = esg_can_view_all();

/*
|--------------------------------------------------------------------------
| POST (Post/Redirect/Get)
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }

    $action = (string)($_POST['action'] ?? '');
    $envelopeId = (int)($_POST['envelope_id'] ?? 0);
    $result = match ($action) {
        'save_draft' => esg_save_draft($conn, $uid, $envelopeId, $_POST, $_FILES['document'] ?? null),
        'save_fields', 'send' => esg_save_fields($conn, $uid, $envelopeId, (string)($_POST['fields_json'] ?? '[]')),
        'sign' => esg_sign($conn, $uid, $envelopeId, (string)($_POST['comments'] ?? '')),
        'decline' => esg_decline($conn, $uid, $envelopeId, (string)($_POST['reason'] ?? '')),
        'remind', 'cancel', 'revise', 'delete' => esg_sender_action($conn, $uid, $envelopeId, $action),
        default => ['ok' => false, 'message' => 'Unknown action.', 'id' => 0],
    };

    if ($action === 'send' && $result['ok']) {
        $result = esg_send($conn, $uid, $envelopeId);
    }

    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];

    if ($action === 'save_draft' && !$result['ok']) {
        $target = $envelopeId > 0 ? 'esign?edit=' . $envelopeId : 'esign?new=1';
    } elseif ($action === 'delete' && $result['ok']) {
        $target = 'esign?view=sent';
    } elseif ($action === 'sign' && $result['ok']) {
        $target = 'esign?view=action';
    } else {
        $target = (int)$result['id'] > 0 ? 'esign?id=' . (int)$result['id'] : 'esign';
    }
    header('Location: ' . $target, true, 303);
    exit;
}

/*
|--------------------------------------------------------------------------
| Helpers for the views
|--------------------------------------------------------------------------
*/
$statusClass = static fn(string $s): string => match ($s) {
    'Draft' => 'badge-secondary',
    'In Progress', 'Pending' => 'badge-warning',
    'Completed', 'Signed' => 'badge-success',
    'Declined' => 'badge-danger',
    default => 'badge-secondary',
};
$badge = static fn(string $s, ?string $label = null): string => '<span class="badge ' . $statusClass($s) . '">' . esg_h($label ?? $s) . '</span>';
$when = static fn($v): string => $v ? date('j M Y, H:i', (int)strtotime((string)$v)) : '';
$palette = ['#2563eb', '#d97706', '#059669', '#db2777', '#7c3aed', '#0891b2', '#dc2626', '#65a30d', '#ea580c', '#4f46e5'];

/*
|--------------------------------------------------------------------------
| Which screen
|--------------------------------------------------------------------------
*/
$mode = 'list';
$envelope = null;
$recipients = [];
$fields = [];

if (isset($_GET['new'])) {
    if (!$canSend) {
        $_SESSION['notification'] = ['message' => 'You do not have permission to send documents for signature.', 'type' => 'danger'];
        header('Location: esign', true, 303);
        exit;
    }
    $mode = 'form';
} elseif (isset($_GET['edit']) || isset($_GET['id'])) {
    $envelopeId = (int)($_GET['edit'] ?? $_GET['id']);
    $envelope = esg_find($conn, $envelopeId);
    $recipients = $envelope ? esg_recipients($conn, $envelopeId) : [];
    if (!$envelope || !esg_can_view($envelope, $recipients, $uid)) {
        $_SESSION['notification'] = ['message' => 'Document not found.', 'type' => 'danger'];
        header('Location: esign', true, 303);
        exit;
    }
    $isSender = (int)$envelope['sender_id'] === $uid;
    $current = esg_current($recipients);
    $myTurn = $envelope['status'] === 'In Progress' && $current && (int)$current['user_id'] === $uid;

    if (isset($_GET['edit'])) {
        if (!$isSender || $envelope['status'] !== 'Draft') {
            header('Location: esign?id=' . $envelopeId, true, 303);
            exit;
        }
        $mode = 'form';
    } else {
        $mode = ($isSender && $envelope['status'] === 'Draft') ? 'prepare' : ($myTurn ? 'sign' : 'view');
        $fields = esg_fields($conn, $envelopeId);
    }
}

/*
|--------------------------------------------------------------------------
| LIST DATA
|--------------------------------------------------------------------------
*/
$views = ['action' => 'Waiting for me', 'inbox' => 'Shared with me'];
if ($canSend) {
    $views['sent'] = 'Sent by me';
}
if ($canViewAll) {
    $views['all'] = 'All documents';
}
$view = array_key_exists((string)($_GET['view'] ?? ''), $views) ? (string)$_GET['view'] : 'action';
$rows = [];
$counts = ['action' => 0, 'progress' => 0, 'completed' => 0, 'returned' => 0];

if ($mode === 'list') {
    $stmt = $conn->prepare(
        "SELECT
            (SELECT COUNT(*) FROM esign_recipients r JOIN esign_envelopes e ON e.envelope_id = r.envelope_id
              WHERE r.user_id = ? AND r.status = 'Pending' AND e.status = 'In Progress') AS action,
            (SELECT COUNT(*) FROM esign_envelopes WHERE sender_id = ? AND status = 'In Progress') AS progress,
            (SELECT COUNT(*) FROM esign_envelopes WHERE sender_id = ? AND status = 'Completed') AS completed,
            (SELECT COUNT(*) FROM esign_envelopes WHERE sender_id = ? AND status = 'Declined') AS returned"
    );
    $stmt->bind_param('iiii', $uid, $uid, $uid, $uid);
    $stmt->execute();
    $counts = array_map('intval', $stmt->get_result()->fetch_assoc() ?: $counts);
    $stmt->close();

    $q = esg_clean($_GET['q'] ?? '', 100);
    $select = "SELECT e.envelope_id, e.title, e.status, e.original_name, e.created_at, e.sent_at, e.completed_at, e.updated_at, e.due_date,
                      s.full_name AS sender_name,
                      (SELECT COUNT(*) FROM esign_recipients x WHERE x.envelope_id = e.envelope_id) AS total,
                      (SELECT COUNT(*) FROM esign_recipients x WHERE x.envelope_id = e.envelope_id AND x.status = 'Signed') AS signed,
                      (SELECT COALESCE(u2.full_name, x.external_name) FROM esign_recipients x LEFT JOIN users u2 ON u2.user_id = x.user_id AND x.user_id > 0
                        WHERE x.envelope_id = e.envelope_id AND x.status IN ('Pending','Declined') ORDER BY x.sign_order LIMIT 1) AS waiting_on
               FROM esign_envelopes e
               LEFT JOIN users s ON s.user_id = e.sender_id";
    [$where, $types, $params] = match ($view) {
        'action' => ["EXISTS (SELECT 1 FROM esign_recipients r WHERE r.envelope_id = e.envelope_id AND r.user_id = ? AND r.status = 'Pending') AND e.status = 'In Progress'", 'i', [$uid]],
        'inbox' => ["e.status <> 'Draft' AND EXISTS (SELECT 1 FROM esign_recipients r WHERE r.envelope_id = e.envelope_id AND r.user_id = ? AND (r.status <> 'Waiting' OR e.status = 'Completed'))", 'i', [$uid]],
        'sent' => ['e.sender_id = ?', 'i', [$uid]],
        default => ['1 = 1', '', []],
    };
    if ($q !== '') {
        $where .= ' AND (e.title LIKE ? OR e.original_name LIKE ? OR s.full_name LIKE ?)';
        $like = '%' . $q . '%';
        $types .= 'sss';
        array_push($params, $like, $like, $like);
    }
    $stmt = $conn->prepare($select . ' WHERE ' . $where . " ORDER BY FIELD(e.status, 'Declined', 'In Progress', 'Draft', 'Completed', 'Cancelled'), COALESCE(e.updated_at, e.created_at) DESC LIMIT 300");
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}

/*
|--------------------------------------------------------------------------
| FORM DATA (new / edit draft)
|--------------------------------------------------------------------------
*/
$people = $mode === 'form' ? esg_people($conn) : [];
$formRecipients = [];
if ($mode === 'form') {
    foreach ($recipients as $r) {
        $formRecipients[] = [
            'user_id' => (int)$r['user_id'],
            'role' => (string)$r['role'],
            'name' => (string)($r['external_name'] ?? ''),
            'email' => (string)($r['external_email'] ?? ''),
        ];
    }
}

/*
|--------------------------------------------------------------------------
| VIEWER CONFIG (prepare / sign / view)
|--------------------------------------------------------------------------
*/
$viewer = null;
$mySignatureUri = '';
if (in_array($mode, ['prepare', 'sign', 'view'], true)) {
    $rcp = [];
    $signatures = [];
    foreach ($recipients as $i => $r) {
        $rid = (int)$r['recipient_id'];
        $rcp[] = [
            'id' => $rid,
            'name' => (string)$r['full_name'],
            'role' => (string)$r['role'],
            'order' => (int)$r['sign_order'],
            'status' => (string)$r['status'],
            'color' => $palette[$i % count($palette)],
            'date' => $r['signed_at'] && $r['status'] === 'Signed' ? date('j M Y', (int)strtotime((string)$r['signed_at'])) : '',
        ];
        if ($r['status'] === 'Signed') {
            $signatures[$rid] = pva_data_uri($r['signature'] ?? null, $r['signature_mime'] ?? null);
        }
    }
    $showFinal = $mode === 'view' && !empty($envelope['final_name']);
    $viewer = [
        'mode' => $mode,
        'pdfUrl' => 'esign-file?id=' . (int)$envelope['envelope_id'] . '&type=' . ($showFinal ? 'final' : 'original'),
        'overlay' => !$showFinal,   // the final PDF already carries the signatures
        'recipients' => $rcp,
        'fields' => array_map(static fn($f) => [
            'recipient_id' => (int)$f['recipient_id'],
            'page' => (int)$f['page'],
            'kind' => (string)$f['kind'],
            'x' => (float)$f['pos_x'],
            'y' => (float)$f['pos_y'],
            'w' => (float)$f['width'],
            'h' => (float)$f['height'],
        ], $fields),
        'signatures' => (object)$signatures,
        'me' => $mode === 'sign' ? (int)$current['recipient_id'] : 0,
        'myName' => $mode === 'sign' ? (string)$current['full_name'] : '',
        'today' => date('j M Y'),
    ];
    if ($mode === 'sign') {
        $profile = pva_profile_signature($conn, $uid);
        $mySignatureUri = $profile ? pva_data_uri($profile['data'], $profile['mime']) : '';
    }
}

$cssVersion = @filemtime(dirname(__DIR__) . '/public/css/esign.css') ?: 1;
$jsVersion = @filemtime(dirname(__DIR__) . '/public/js/esign.js') ?: 1;

include 'includes/header.php';
?>
<link rel="stylesheet" href="css/esign.css?v=<?= (int)$cssVersion ?>">

<div class="page-stack esg-page">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-file-signature" aria-hidden="true"></i> E-Signatures</h1>
            <p><?php if ($mode === 'sign'): ?>Review the document, then sign where your fields are highlighted.
               <?php elseif ($mode === 'prepare'): ?>Place where each person signs, then send. They are asked one after another, in order.
               <?php else: ?>Send PDFs to colleagues to sign or approve in order. Each person is notified in turn and the signed document comes back to you.<?php endif; ?></p>
        </div>
        <div class="hero-actions">
            <?php if ($mode !== 'list'): ?>
                <a href="esign" class="btn"><i class="fas fa-arrow-left" aria-hidden="true"></i> All documents</a>
            <?php endif; ?>
            <?php if ($canSend && $mode === 'list'): ?>
                <a href="esign?new=1" class="btn btn-primary"><i class="fas fa-plus" aria-hidden="true"></i> Request signatures</a>
            <?php endif; ?>
        </div>
    </div>

<?php if ($mode === 'list'): ?>
    <div class="stats-grid reports-stats">
        <div class="stat-card"><div class="stat-icon bg-amber"><i class="fas fa-pen-nib" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Waiting for me</span><span class="stat-value"><?= $counts['action'] ?></span></div></div>
        <?php if ($canSend): ?>
            <div class="stat-card"><div class="stat-icon bg-blue"><i class="fas fa-paper-plane" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Out for signature</span><span class="stat-value"><?= $counts['progress'] ?></span></div></div>
            <div class="stat-card"><div class="stat-icon bg-red"><i class="fas fa-rotate-left" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Returned to me</span><span class="stat-value"><?= $counts['returned'] ?></span></div></div>
            <div class="stat-card"><div class="stat-icon bg-green"><i class="fas fa-circle-check" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Completed</span><span class="stat-value"><?= $counts['completed'] ?></span></div></div>
        <?php endif; ?>
    </div>

    <div class="card">
        <nav class="tab-nav" aria-label="E-signature views">
            <?php foreach ($views as $key => $label): ?>
                <a class="tab-btn<?= $view === $key ? ' active' : '' ?>" href="esign?view=<?= $key ?>"<?= $view === $key ? ' aria-current="page"' : '' ?>><?= esg_h($label) ?><?php if ($key === 'action' && $counts['action']): ?> <span class="badge"><?= $counts['action'] ?></span><?php endif; ?></a>
            <?php endforeach; ?>
        </nav>
        <form method="GET" action="esign" class="filters-bar card-body">
            <input type="hidden" name="view" value="<?= esg_h($view) ?>">
            <label class="sr-only" for="esgQ">Search</label>
            <input id="esgQ" type="search" name="q" class="form-control" value="<?= esg_h($q) ?>" placeholder="Search title, file or sender">
            <button type="submit" class="btn btn-secondary"><i class="fas fa-magnifying-glass" aria-hidden="true"></i> Search</button>
            <?php if ($q !== ''): ?><a class="btn btn-soft" href="esign?view=<?= esg_h($view) ?>">Clear</a><?php endif; ?>
        </form>
        <div class="card-body">
            <?php if (!$rows): ?>
                <div class="empty-state">
                    <i class="fas fa-file-signature" aria-hidden="true"></i>
                    <p><?= match ($view) {
                        'action' => 'Nothing is waiting for your signature.',
                        'sent' => 'You have not sent any documents for signature yet.',
                        default => 'No documents yet.',
                    } ?></p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-stack">
                        <thead>
                            <tr>
                                <th scope="col">Document</th>
                                <th scope="col">Status</th>
                                <th scope="col">Progress</th>
                                <th scope="col">From</th>
                                <th scope="col">Updated</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $r):
                            $total = (int)$r['total'];
                            $signed = (int)$r['signed'];
                            $pct = $total > 0 ? (int)round($signed / $total * 100) : 0;
                        ?>
                            <tr>
                                <td data-label="Document">
                                    <a class="esg-title" href="esign?id=<?= (int)$r['envelope_id'] ?>"><?= esg_h($r['title']) ?></a>
                                    <div class="cell-muted"><?= esg_h(esg_ref((int)$r['envelope_id'])) ?> · <?= esg_h($r['original_name']) ?><?php if ($r['due_date'] && $r['status'] === 'In Progress'): ?> · due <?= esg_h(date('j M Y', (int)strtotime((string)$r['due_date']))) ?><?php endif; ?></div>
                                </td>
                                <td data-label="Status">
                                    <?= $badge((string)$r['status'], $r['status'] === 'Declined' ? 'Returned' : null) ?>
                                    <?php if ($r['waiting_on'] && in_array($r['status'], ['In Progress', 'Declined'], true)): ?>
                                        <div class="cell-muted"><?= $r['status'] === 'Declined' ? 'Declined by ' : 'With ' ?><?= esg_h($r['waiting_on']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Progress">
                                    <div class="esg-progress" title="<?= $signed ?> of <?= $total ?> signed"><span style="width:<?= $pct ?>%"></span></div>
                                    <span class="cell-muted"><?= $signed ?> / <?= $total ?></span>
                                </td>
                                <td data-label="From"><?= esg_h($r['sender_name']) ?></td>
                                <td data-label="Updated"><?= esg_h($when($r['updated_at'] ?: $r['created_at'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

<?php elseif ($mode === 'form'): ?>
    <form method="POST" action="esign" enctype="multipart/form-data" class="card" id="esgDraftForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_draft">
        <input type="hidden" name="envelope_id" value="<?= (int)($envelope['envelope_id'] ?? 0) ?>">
        <input type="hidden" name="page_count" value="<?= (int)($envelope['page_count'] ?? 0) ?>" id="esgPageCount">
        <div class="card-header"><h3><i class="fas fa-file-arrow-up" aria-hidden="true"></i> <?= $envelope ? 'Edit draft' : 'Request signatures' ?></h3></div>
        <div class="card-body esg-form-grid">
            <div class="esg-form-col">
                <div class="form-group">
                    <label for="esgFile">Document (PDF)<?= $envelope ? '' : ' *' ?></label>
                    <?php if ($envelope): ?>
                        <p class="form-hint">Current file: <strong><?= esg_h($envelope['original_name']) ?></strong>. Choose a new PDF only to replace it (placed fields will be cleared).</p>
                    <?php endif; ?>
                    <input id="esgFile" type="file" name="document" class="form-control" accept="application/pdf,.pdf" <?= $envelope ? '' : 'required' ?>>
                    <p class="form-hint">PDF up to <?= esg_h(round(esg_max_upload() / 1048576, 1)) ?> MB. Save Word or Excel files as PDF first.</p>
                    <p class="form-hint" id="esgFileInfo" aria-live="polite"></p>
                </div>
                <div class="form-group">
                    <label for="esgTitle">Title *</label>
                    <input id="esgTitle" type="text" name="title" class="form-control" maxlength="200" required value="<?= esg_h($envelope['title'] ?? '') ?>" placeholder="e.g. Consultancy agreement - J. Doe">
                </div>
                <div class="form-group">
                    <label for="esgMessage">Message to signers</label>
                    <textarea id="esgMessage" name="message" class="form-control" rows="4" maxlength="2000" placeholder="Optional. Included in every notification and email."><?= esg_h($envelope['message'] ?? '') ?></textarea>
                </div>
                <div class="form-group">
                    <label for="esgDue">Complete by</label>
                    <input id="esgDue" type="date" name="due_date" class="form-control" value="<?= esg_h($envelope['due_date'] ?? '') ?>" min="<?= date('Y-m-d') ?>">
                </div>
            </div>
            <div class="esg-form-col">
                <fieldset class="form-group">
                    <legend class="esg-legend">Signing order *</legend>
                    <p class="form-hint">People are asked one at a time, top to bottom. When the last person signs or approves, the completed document is returned to you.</p>
                    <ol class="esg-recipients" id="esgRecipients"></ol>
                    <div class="esg-add-row">
                        <label class="sr-only" for="esgPersonSearch">Find a person</label>
                        <input type="search" id="esgPersonSearch" class="form-control" placeholder="Type to filter people…" autocomplete="off">
                        <label class="sr-only" for="esgPersonPick">Person</label>
                        <select id="esgPersonPick" class="form-control">
                            <option value="">Choose a person…</option>
                            <?php foreach ($people as $p): ?>
                                <option value="<?= (int)$p['user_id'] ?>" data-name="<?= esg_h($p['full_name']) ?>" data-meta="<?= esg_h(trim($p['role'] . ($p['department'] !== '' ? ' · ' . $p['department'] : ''))) ?>"><?= esg_h($p['full_name']) ?><?= (int)$p['user_id'] === $uid ? ' (me)' : '' ?> — <?= esg_h($p['role']) ?><?= $p['department'] !== '' ? ' · ' . esg_h($p['department']) : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="button" class="btn btn-secondary" id="esgAddPerson"><i class="fas fa-user-plus" aria-hidden="true"></i> Add</button>
                    </div>
                    <details class="esg-external" id="esgExternal">
                        <summary><i class="fas fa-envelope" aria-hidden="true"></i> Add someone outside the IMS (by email)</summary>
                        <div class="esg-add-row">
                            <label class="sr-only" for="esgExtName">Full name</label>
                            <input type="text" id="esgExtName" class="form-control" maxlength="150" placeholder="Full name" autocomplete="off">
                            <label class="sr-only" for="esgExtEmail">Email address</label>
                            <input type="email" id="esgExtEmail" class="form-control" maxlength="190" placeholder="name@example.com" autocomplete="off">
                            <button type="button" class="btn btn-secondary" id="esgAddExternal"><i class="fas fa-user-plus" aria-hidden="true"></i> Add</button>
                        </div>
                        <p class="form-hint">They get an email with a personal link to view and sign, no account needed. The link works only for them, expires after <?= ESG_TOKEN_DAYS ?> days and is replaced when you send a reminder.</p>
                    </details>
                </fieldset>
            </div>
        </div>
        <div class="card-body esg-actions">
            <a href="<?= $envelope ? 'esign?id=' . (int)$envelope['envelope_id'] : 'esign' ?>" class="btn btn-secondary">Cancel</a>
            <button type="submit" class="btn btn-primary" id="esgDraftSubmit"><i class="fas fa-arrow-right" aria-hidden="true"></i> Next: place fields</button>
        </div>
    </form>
    <script>window.ESIGN_FORM = <?= json_encode(['recipients' => $formRecipients], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
    <script src="https://cdn.jsdelivr.net/npm/pdf-lib@1.17.1/dist/pdf-lib.min.js" integrity="sha384-weMABwrltA6jWR8DDe9Jp5blk+tZQh7ugpCsF3JwSA53WZM9/14PjS5LAJNHNjAI" crossorigin="anonymous" referrerpolicy="no-referrer"></script>

<?php else:
    $eid = (int)$envelope['envelope_id'];
    $status = (string)$envelope['status'];
?>
    <div class="esg-layout">
        <div class="esg-main">
            <?php if ($mode === 'prepare'): ?>
                <div class="card esg-toolbar" id="esgToolbar">
                    <div class="esg-toolbar-row">
                        <label for="esgFieldFor" class="esg-toolbar-label">Fields for</label>
                        <select id="esgFieldFor" class="form-control">
                            <?php foreach ($viewer['recipients'] as $r): ?>
                                <option value="<?= $r['id'] ?>" data-color="<?= esg_h($r['color']) ?>"><?= $r['order'] ?>. <?= esg_h($r['name']) ?> (<?= esg_h($r['role']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                        <div class="esg-kinds" role="radiogroup" aria-label="Field type">
                            <button type="button" class="btn btn-sm is-active" data-kind="signature" aria-pressed="true"><i class="fas fa-signature" aria-hidden="true"></i> Signature</button>
                            <button type="button" class="btn btn-sm" data-kind="name" aria-pressed="false"><i class="fas fa-font" aria-hidden="true"></i> Name</button>
                            <button type="button" class="btn btn-sm" data-kind="date" aria-pressed="false"><i class="fas fa-calendar-day" aria-hidden="true"></i> Date signed</button>
                        </div>
                    </div>
                    <p class="form-hint">Click on a page to drop the field. Drag to move, drag the corner to resize, × to remove. People without a field sign on the signing certificate only.</p>
                </div>
            <?php endif; ?>
            <div class="esg-pages" id="esgPages" aria-live="polite">
                <div class="esg-loading"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Loading document…</div>
            </div>
        </div>

        <aside class="esg-side">
            <div class="card">
                <div class="card-header"><h3><i class="fas fa-file-pdf" aria-hidden="true"></i> <?= esg_h($envelope['title']) ?></h3></div>
                <div class="card-body">
                    <p><?= $badge($status, $status === 'Declined' ? 'Returned to sender' : null) ?> <span class="cell-muted"><?= esg_h(esg_ref($eid)) ?></span></p>
                    <dl class="detail-grid">
                        <div class="detail-item is-wide"><dt class="detail-label">From</dt><dd class="detail-value"><?= esg_h($envelope['sender_name']) ?></dd></div>
                        <div class="detail-item is-wide"><dt class="detail-label">File</dt><dd class="detail-value"><?= esg_h($envelope['original_name']) ?></dd></div>
                        <?php if ($envelope['sent_at']): ?><div class="detail-item"><dt class="detail-label">Sent</dt><dd class="detail-value"><?= esg_h($when($envelope['sent_at'])) ?></dd></div><?php endif; ?>
                        <?php if ($envelope['due_date']): ?><div class="detail-item"><dt class="detail-label">Complete by</dt><dd class="detail-value"><?= esg_h(date('j M Y', (int)strtotime((string)$envelope['due_date']))) ?></dd></div><?php endif; ?>
                        <?php if ($envelope['completed_at']): ?><div class="detail-item"><dt class="detail-label">Completed</dt><dd class="detail-value"><?= esg_h($when($envelope['completed_at'])) ?></dd></div><?php endif; ?>
                    </dl>
                    <?php if (trim((string)$envelope['message']) !== ''): ?>
                        <div class="esg-message"><?= nl2br(esg_h($envelope['message'])) ?></div>
                    <?php endif; ?>
                    <div class="esg-actions">
                        <?php if ($envelope['final_name']): ?>
                            <a class="btn btn-primary btn-sm" href="esign-file?id=<?= $eid ?>&amp;type=final&amp;download=1"><i class="fas fa-download" aria-hidden="true"></i> Signed PDF</a>
                        <?php endif; ?>
                        <a class="btn btn-secondary btn-sm" href="esign-file?id=<?= $eid ?>&amp;type=original&amp;download=1"><i class="fas fa-file-arrow-down" aria-hidden="true"></i> Original</a>
                        <?php if ($envelope['certificate_name']): ?>
                            <a class="btn btn-secondary btn-sm" href="esign-file?id=<?= $eid ?>&amp;type=certificate&amp;download=1"><i class="fas fa-certificate" aria-hidden="true"></i> Certificate</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h3><i class="fas fa-list-ol" aria-hidden="true"></i> Signing order</h3></div>
                <div class="card-body">
                    <ol class="esg-steps">
                        <?php foreach ($recipients as $i => $r): ?>
                            <li class="esg-step is-<?= esg_h(strtolower($r['status'])) ?>">
                                <span class="esg-dot" style="--c:<?= esg_h($palette[$i % count($palette)]) ?>"><?= (int)$r['sign_order'] ?></span>
                                <div>
                                    <strong><?= esg_h($r['full_name']) ?></strong> <span class="cell-muted"><?= esg_h($r['role']) ?></span>
                                    <?php if ((int)$r['user_id'] === 0): ?><br><span class="cell-muted"><i class="fas fa-envelope" aria-hidden="true"></i> <?= esg_h($r['email']) ?> · outside signer</span><?php endif; ?><br>
                                    <?php if ($status === 'Draft'): ?>
                                        <span class="cell-muted">Not sent yet</span>
                                    <?php else: ?>
                                        <?= $badge((string)$r['status'], match ($r['status']) { 'Signed' => $r['role'] === 'Approver' ? 'Approved' : 'Signed', 'Pending' => 'Their turn', default => null }) ?>
                                        <?php if ($r['signed_at']): ?><span class="cell-muted"><?= esg_h($when($r['signed_at'])) ?></span><?php endif; ?>
                                    <?php endif; ?>
                                    <?php if (trim((string)$r['comments']) !== ''): ?>
                                        <div class="esg-comment"><?= nl2br(esg_h($r['comments'])) ?></div>
                                    <?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                        <li class="esg-step is-return">
                            <span class="esg-dot"><i class="fas fa-reply" aria-hidden="true"></i></span>
                            <div><strong>Returned to <?= esg_h($envelope['sender_name']) ?></strong><br><span class="cell-muted"><?= $status === 'Completed' ? 'Done' : 'After the last signature' ?></span></div>
                        </li>
                    </ol>
                </div>
            </div>

            <?php if ($mode === 'prepare'): ?>
                <div class="card">
                    <div class="card-body">
                        <form method="POST" action="esign" id="esgFieldsForm">
                            <?= csrf_field() ?>
                            <input type="hidden" name="envelope_id" value="<?= $eid ?>">
                            <input type="hidden" name="fields_json" id="esgFieldsJson" value="[]">
                            <p class="form-hint" id="esgFieldSummary"></p>
                            <div class="esg-actions">
                                <button type="submit" name="action" value="save_fields" class="btn btn-secondary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save draft</button>
                                <button type="submit" name="action" value="send" class="btn btn-primary" id="esgSendBtn"><i class="fas fa-paper-plane" aria-hidden="true"></i> Send for signature</button>
                            </div>
                        </form>
                        <div class="esg-actions esg-actions-minor">
                            <a href="esign?edit=<?= $eid ?>" class="btn btn-soft btn-sm"><i class="fas fa-pen" aria-hidden="true"></i> Edit details / people</a>
                            <form method="POST" action="esign" onsubmit="return confirm('Delete this draft?')">
                                <?= csrf_field() ?>
                                <input type="hidden" name="envelope_id" value="<?= $eid ?>">
                                <button type="submit" name="action" value="delete" class="btn btn-soft btn-sm"><i class="fas fa-trash" aria-hidden="true"></i> Delete</button>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($mode === 'sign'): ?>
                <div class="card esg-sign-card" id="esgSignCard">
                    <div class="card-header"><h3><i class="fas fa-pen-nib" aria-hidden="true"></i> Your <?= $current['role'] === 'Approver' ? 'approval' : 'signature' ?></h3></div>
                    <div class="card-body">
                        <form method="POST" action="esign" enctype="multipart/form-data" id="esgSignForm">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="sign">
                            <input type="hidden" name="envelope_id" value="<?= $eid ?>">
                            <div class="esg-sign-box" data-sign-box data-profile="<?= esg_h($mySignatureUri) ?>">
                                <img class="esg-signed-img" data-sign-preview alt="Your signature" style="display:none">
                                <canvas class="esg-sign-canvas" width="440" height="130" data-sign-canvas aria-label="Draw your signature" style="display:none"></canvas>
                                <input type="hidden" name="signature_data" data-sign-value>
                                <input type="hidden" name="use_profile_signature" value="0" data-sign-use-profile>
                                <div class="esg-sign-tools">
                                    <button type="button" class="btn btn-sm btn-secondary" data-sign-profile <?= $mySignatureUri === '' ? 'disabled' : '' ?>><i class="fas fa-id-card" aria-hidden="true"></i> Profile signature</button>
                                    <button type="button" class="btn btn-sm btn-secondary" data-sign-draw><i class="fas fa-pen" aria-hidden="true"></i> Draw</button>
                                    <button type="button" class="btn btn-sm btn-secondary" data-sign-clear><i class="fas fa-eraser" aria-hidden="true"></i> Clear</button>
                                </div>
                                <input type="file" class="form-control form-control-sm" name="signature_file" accept="image/png,image/jpeg" data-sign-file aria-label="Upload signature image">
                                <span class="form-hint" data-sign-hint></span>
                            </div>
                            <div class="form-group">
                                <label for="esgComments">Comment (optional)</label>
                                <textarea id="esgComments" name="comments" class="form-control" rows="2" maxlength="1000"></textarea>
                            </div>
                            <label class="esg-consent">
                                <input type="checkbox" name="consent" value="1" required>
                                <span>I agree that my electronic signature is the legal equivalent of my handwritten signature on this document.</span>
                            </label>
                            <p class="form-hint" id="esgSignStatus" aria-live="polite"></p>
                            <button type="submit" class="btn btn-primary btn-block"><i class="fas fa-check" aria-hidden="true"></i> <?= $current['role'] === 'Approver' ? 'Approve and sign' : 'Sign' ?> &amp; send on</button>
                        </form>
                        <details class="esg-decline">
                            <summary>Decline and return to sender</summary>
                            <form method="POST" action="esign">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="decline">
                                <input type="hidden" name="envelope_id" value="<?= $eid ?>">
                                <label for="esgReason" class="sr-only">Reason</label>
                                <textarea id="esgReason" name="reason" class="form-control" rows="3" maxlength="1000" required placeholder="What needs to change?"></textarea>
                                <button type="submit" class="btn btn-danger btn-sm"><i class="fas fa-rotate-left" aria-hidden="true"></i> Decline &amp; return</button>
                            </form>
                        </details>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($mode === 'view' && $isSender && in_array($status, ['In Progress', 'Declined', 'Cancelled'], true)): ?>
                <div class="card">
                    <div class="card-header"><h3><i class="fas fa-sliders" aria-hidden="true"></i> Manage</h3></div>
                    <div class="card-body esg-actions">
                        <?php if ($status === 'In Progress'): ?>
                            <form method="POST" action="esign"><?= csrf_field() ?><input type="hidden" name="envelope_id" value="<?= $eid ?>">
                                <button type="submit" name="action" value="remind" class="btn btn-secondary btn-sm"><i class="fas fa-bell" aria-hidden="true"></i> Remind <?= esg_h($current['full_name'] ?? '') ?></button></form>
                        <?php endif; ?>
                        <?php if (in_array($status, ['Declined', 'Cancelled'], true)): ?>
                            <form method="POST" action="esign"><?= csrf_field() ?><input type="hidden" name="envelope_id" value="<?= $eid ?>">
                                <button type="submit" name="action" value="revise" class="btn btn-primary btn-sm"><i class="fas fa-pen-to-square" aria-hidden="true"></i> Correct &amp; resend</button></form>
                        <?php endif; ?>
                        <?php if (in_array($status, ['In Progress', 'Declined'], true)): ?>
                            <form method="POST" action="esign" onsubmit="return confirm('Cancel this signing request?')"><?= csrf_field() ?><input type="hidden" name="envelope_id" value="<?= $eid ?>">
                                <button type="submit" name="action" value="cancel" class="btn btn-soft btn-sm"><i class="fas fa-ban" aria-hidden="true"></i> Cancel request</button></form>
                        <?php endif; ?>
                        <?php if ($status === 'Cancelled'): ?>
                            <form method="POST" action="esign" onsubmit="return confirm('Delete this document and its history?')"><?= csrf_field() ?><input type="hidden" name="envelope_id" value="<?= $eid ?>">
                                <button type="submit" name="action" value="delete" class="btn btn-soft btn-sm"><i class="fas fa-trash" aria-hidden="true"></i> Delete</button></form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($mode !== 'sign'): ?>
                <details class="card esg-history">
                    <summary class="card-header"><h3><i class="fas fa-clock-rotate-left" aria-hidden="true"></i> History</h3></summary>
                    <div class="card-body">
                        <ul class="esg-events">
                            <?php foreach (esg_events($conn, $eid) as $ev): ?>
                                <li><strong><?= esg_h($ev['event']) ?></strong> <span class="cell-muted"><?= esg_h($ev['full_name'] ?? 'System') ?> · <?= esg_h($when($ev['created_at'])) ?></span>
                                    <?php if (trim((string)$ev['detail']) !== ''): ?><div class="cell-muted"><?= esg_h($ev['detail']) ?></div><?php endif; ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </details>
            <?php endif; ?>
        </aside>
    </div>

    <script>window.ESIGN = <?= json_encode($viewer, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js" integrity="sha384-/1qUCSGwTur9vjf/z9lmu/eCUYbpOTgSjmpbMQZ1/CtX2v/WcAIKqRv+U1DUCG6e" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<?php endif; ?>
</div>

<script src="js/esign.js?v=<?= (int)$jsVersion ?>"></script>
<?php include 'includes/footer.php'; ?>
