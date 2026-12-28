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

<div class="page-stack esg-screen">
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
                    <table class="table table-stack"<?= sd_list('esign') ?>>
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
                            <tr<?= sd_row('esign', $r) ?>>
                                <td data-label="Document">
                                    <a class="esg-title" href="esign?id=<?= (int)$r['envelope_id'] ?>"><?= esg_h($r['title']) ?></a>
                                    <div class="cell-muted"><?= esg_h(esg_ref((int)$r['envelope_id'])) ?> | <?= esg_h($r['original_name']) ?><?php if ($r['due_date'] && $r['status'] === 'In Progress'): ?> | due <?= esg_h(date('j M Y', (int)strtotime((string)$r['due_date']))) ?><?php endif; ?></div>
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
                    <?php
                        $peopleBy = ['staff' => [], 'member' => []];
                        foreach ($people as $p) {
                            $peopleBy[$p['group']][] = $p;
                        }
                        $groupLabels = ['staff' => 'Staff', 'member' => 'Members'];
                    ?>
                    <div class="esg-seg" role="radiogroup" aria-label="Show people from">
                        <?php foreach ($groupLabels as $gKey => $gLabel): ?>
                            <label class="esg-seg-opt">
                                <input type="radio" name="esg_people_group" value="<?= $gKey ?>"<?= $gKey === 'staff' ? ' checked' : '' ?> data-people-group>
                                <span><i class="fas <?= $gKey === 'staff' ? 'fa-user-tie' : 'fa-id-card' ?>" aria-hidden="true"></i> <?= $gLabel ?> <span class="esg-seg-count"><?= count($peopleBy[$gKey]) ?></span></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="esg-add-row">
                        <label class="sr-only" for="esgPersonSearch">Find a person</label>
                        <input type="search" id="esgPersonSearch" class="form-control" placeholder="Type to filter people..." autocomplete="off">
                        <label class="sr-only" for="esgPersonPick">Person</label>
                        <select id="esgPersonPick" class="form-control">
                            <option value="">Choose a person...</option>
                            <?php foreach ($groupLabels as $gKey => $gLabel): if (!$peopleBy[$gKey]) continue; ?>
                                <optgroup label="<?= $gLabel ?>" data-group="<?= $gKey ?>">
                                    <?php foreach ($peopleBy[$gKey] as $p): ?>
                                        <option value="<?= (int)$p['user_id'] ?>" data-group="<?= $gKey ?>" data-name="<?= esg_h($p['full_name']) ?>" data-meta="<?= esg_h(trim($p['role'] . ($p['department'] !== '' ? ' | ' . $p['department'] : ''))) ?>"><?= esg_h($p['full_name']) ?><?= (int)$p['user_id'] === $uid ? ' (me)' : '' ?> - <?= esg_h($p['role']) ?><?= $p['department'] !== '' ? ' | ' . esg_h($p['department']) : '' ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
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
    $events = esg_events($conn, $eid);
    $seeAudit = $isSender || $canViewAll;
    $total = count($recipients);
    $done = count(array_filter($recipients, static fn($r) => $r['status'] === 'Signed'));
    $pct = $total > 0 ? (int)round($done / $total * 100) : 0;
    $fieldCount = [];
    foreach ($fields as $f) {
        $fieldCount[(int)$f['recipient_id']][$f['kind']] = ($fieldCount[(int)$f['recipient_id']][$f['kind']] ?? 0) + 1;
    }
    $stepLabel = static fn(array $r): string => match ($r['status']) {
        'Signed' => $r['role'] === 'Approver' ? 'Approved' : 'Signed',
        'Pending' => 'Their turn',
        'Declined' => 'Declined',
        default => 'Waiting',
    };
    $eventIcon = static fn(string $e): string => match (true) {
        str_starts_with($e, 'Signed'), str_starts_with($e, 'Approved') => 'fa-signature',
        str_starts_with($e, 'Declined') => 'fa-rotate-left',
        str_starts_with($e, 'Sent') => 'fa-paper-plane',
        str_starts_with($e, 'Completed') => 'fa-circle-check',
        str_starts_with($e, 'Reminder') => 'fa-bell',
        str_starts_with($e, 'Cancelled') => 'fa-ban',
        default => 'fa-pen',
    };
    $eventsByDay = [];
    foreach (array_reverse($events) as $ev) {
        $eventsByDay[date('Y-m-d', (int)strtotime((string)$ev['created_at']))][] = $ev;
    }
    $statusText = match ($status) {
        'Draft' => 'Draft: place the fields, then send.',
        'In Progress' => $current ? 'Waiting for ' . $current['full_name'] . ' to ' . ($current['role'] === 'Approver' ? 'approve' : 'sign') . '.' : 'In progress.',
        'Completed' => 'Completed and returned to ' . $envelope['sender_name'] . '.',
        'Declined' => 'Declined and returned to ' . $envelope['sender_name'] . '.',
        default => 'Cancelled by the sender.',
    };
    $tabs = [
        'document' => ['Document', 'fa-file-pdf', null],
        'signers' => ['Signers', 'fa-users', $total],
        'activity' => ['Activity', 'fa-clock-rotate-left', count($events)],
        'details' => ['Details', 'fa-circle-info', null],
    ];
    $hiddenInput = '<input type="hidden" name="envelope_id" value="' . $eid . '">';
?>
    <!-- Summary -->
    <section class="card esg-summary" aria-labelledby="esgDocTitle">
        <div class="esg-summary-main">
            <span class="esg-summary-icon" aria-hidden="true"><i class="fas fa-file-signature"></i></span>
            <div class="esg-summary-text">
                <div class="esg-summary-kicker"><?= esg_h(esg_ref($eid)) ?> | <?= $badge($status, $status === 'Declined' ? 'Returned to sender' : null) ?></div>
                <h2 id="esgDocTitle"><?= esg_h($envelope['title']) ?></h2>
                <p class="esg-summary-status"><?= esg_h($statusText) ?></p>
                <ul class="esg-meta">
                    <li><i class="fas fa-user" aria-hidden="true"></i> From <strong><?= esg_h($envelope['sender_name']) ?></strong></li>
                    <?php if ($envelope['sent_at']): ?><li><i class="fas fa-paper-plane" aria-hidden="true"></i> Sent <?= esg_h($when($envelope['sent_at'])) ?></li><?php endif; ?>
                    <?php if ($envelope['due_date']): ?><li class="<?= $status === 'In Progress' && strtotime((string)$envelope['due_date']) < strtotime('today') ? 'is-late' : '' ?>"><i class="fas fa-calendar-day" aria-hidden="true"></i> Due <?= esg_h(date('j M Y', (int)strtotime((string)$envelope['due_date']))) ?></li><?php endif; ?>
                    <?php if ($envelope['completed_at']): ?><li><i class="fas fa-circle-check" aria-hidden="true"></i> Completed <?= esg_h($when($envelope['completed_at'])) ?></li><?php endif; ?>
                </ul>
            </div>
            <div class="esg-summary-progress" aria-label="<?= $done ?> of <?= $total ?> signed">
                <div class="esg-ring" style="--p:<?= $pct ?>"><span><?= $done ?>/<?= $total ?></span></div>
                <span class="cell-muted"><?= $status === 'Draft' ? 'not sent' : 'signed' ?></span>
            </div>
        </div>
        <div class="esg-summary-actions">
            <div class="esg-actions">
                <?php if ($envelope['final_name']): ?>
                    <a class="btn btn-primary btn-sm" href="esign-file?id=<?= $eid ?>&amp;type=final&amp;download=1"><i class="fas fa-download" aria-hidden="true"></i> Signed PDF</a>
                <?php endif; ?>
                <a class="btn btn-secondary btn-sm" href="esign-file?id=<?= $eid ?>&amp;type=original&amp;download=1"><i class="fas fa-file-arrow-down" aria-hidden="true"></i> Original</a>
                <?php if ($envelope['certificate_name']): ?>
                    <a class="btn btn-secondary btn-sm" href="esign-file?id=<?= $eid ?>&amp;type=certificate&amp;download=1"><i class="fas fa-certificate" aria-hidden="true"></i> Certificate</a>
                <?php endif; ?>
            </div>
            <?php if ($isSender): ?>
                <div class="esg-actions" data-row-menu>
                    <?php if ($status === 'Draft'): ?>
                        <a href="esign?edit=<?= $eid ?>" class="btn btn-soft btn-sm"><i class="fas fa-pen" aria-hidden="true"></i> Edit details &amp; people</a>
                    <?php endif; ?>
                    <?php if ($status === 'In Progress' && $current): ?>
                        <form method="POST" action="esign"><?= csrf_field() ?><?= $hiddenInput ?>
                            <button type="submit" name="action" value="remind" class="btn btn-secondary btn-sm"><i class="fas fa-bell" aria-hidden="true"></i> Remind <?= esg_h($current['full_name']) ?></button></form>
                    <?php endif; ?>
                    <?php if (in_array($status, ['Declined', 'Cancelled'], true)): ?>
                        <form method="POST" action="esign"><?= csrf_field() ?><?= $hiddenInput ?>
                            <button type="submit" name="action" value="revise" class="btn btn-primary btn-sm"><i class="fas fa-pen-to-square" aria-hidden="true"></i> Correct &amp; resend</button></form>
                    <?php endif; ?>
                    <?php if (in_array($status, ['In Progress', 'Declined'], true)): ?>
                        <form method="POST" action="esign" data-confirm="The person whose turn it is will be told they no longer need to sign. You can correct and resend it later." data-confirm-title="Cancel this signing request?" data-confirm-ok="Cancel request" data-confirm-cancel="Keep it" data-confirm-tone="danger"><?= csrf_field() ?><?= $hiddenInput ?>
                            <button type="submit" name="action" value="cancel" class="btn btn-soft btn-sm"><i class="fas fa-ban" aria-hidden="true"></i> Cancel request</button></form>
                    <?php endif; ?>
                    <?php if (in_array($status, ['Draft', 'Cancelled'], true)): ?>
                        <form method="POST" action="esign" data-confirm="The document, its fields and its history are removed for good. This cannot be undone." data-confirm-title="Delete this document?" data-confirm-ok="Delete" data-confirm-tone="danger"><?= csrf_field() ?><?= $hiddenInput ?>
                            <button type="submit" name="action" value="delete" class="btn btn-soft btn-sm esg-danger-text"><i class="fas fa-trash" aria-hidden="true"></i> Delete</button></form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($status !== 'Draft'): ?>
            <ol class="esg-track" aria-label="Signing progress">
                <?php foreach ($recipients as $i => $r): ?>
                    <li class="is-<?= esg_h(strtolower($r['status'])) ?>" style="--c:<?= esg_h($palette[$i % count($palette)]) ?>" title="<?= esg_h($r['full_name'] . ' | ' . $stepLabel($r)) ?>">
                        <span class="esg-track-dot"><?php if ($r['status'] === 'Signed'): ?><i class="fas fa-check" aria-hidden="true"></i><?php elseif ($r['status'] === 'Declined'): ?><i class="fas fa-xmark" aria-hidden="true"></i><?php else: ?><?= (int)$r['sign_order'] ?><?php endif; ?></span>
                        <span class="esg-track-name"><?= esg_h($r['full_name']) ?></span>
                        <span class="esg-track-state"><?= esg_h($stepLabel($r)) ?></span>
                    </li>
                <?php endforeach; ?>
                <li class="is-return<?= $status === 'Completed' ? ' is-signed' : '' ?>">
                    <span class="esg-track-dot"><i class="fas fa-reply" aria-hidden="true"></i></span>
                    <span class="esg-track-name">Back to sender</span>
                    <span class="esg-track-state"><?= $status === 'Completed' ? 'Returned' : 'At the end' ?></span>
                </li>
            </ol>
        <?php endif; ?>
    </section>

    <!-- Tabs -->
    <div class="card esg-tabs" data-esg-tabs>
        <div class="esg-tablist" role="tablist" aria-label="Document sections">
            <?php foreach ($tabs as $key => [$label, $icon, $count]): ?>
                <button type="button" role="tab" id="esgTab-<?= $key ?>" aria-controls="esgPanel-<?= $key ?>" data-tab="<?= $key ?>"
                        aria-selected="<?= $key === 'document' ? 'true' : 'false' ?>" tabindex="<?= $key === 'document' ? '0' : '-1' ?>">
                    <i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= esg_h($label) ?><?php if ($count): ?> <span class="esg-tab-count"><?= (int)$count ?></span><?php endif; ?>
                </button>
            <?php endforeach; ?>
        </div>

        <!-- Document -->
        <div class="esg-panel" role="tabpanel" id="esgPanel-document" aria-labelledby="esgTab-document">
            <div class="esg-layout<?= $mode === 'view' ? ' is-wide' : '' ?>">
                <div class="esg-main">
                    <?php if ($mode === 'prepare'): ?>
                        <div class="esg-toolbar" id="esgToolbar">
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
                                <div class="esg-toolbar-end">
                                    <span class="esg-toolbar-stat" id="esgPageNow" aria-live="polite">Page 1</span>
                                    <span class="esg-toolbar-stat" id="esgFieldTally">0 fields</span>
                                    <button type="button" class="btn btn-secondary btn-sm" data-submit-fields="save_fields"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button>
                                    <button type="button" class="btn btn-primary btn-sm" data-submit-fields="send"><i class="fas fa-paper-plane" aria-hidden="true"></i> Send</button>
                                </div>
                            </div>
                            <p class="form-hint">Click on a page to drop the field. Drag to move, drag the corner to resize, or use the X button to remove.</p>
                        </div>
                    <?php endif; ?>
                    <div class="esg-pages" id="esgPages" aria-live="polite">
                        <div class="esg-loading"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Loading document...</div>
                    </div>
                </div>

                <?php if ($mode === 'prepare'): ?>
                    <aside class="esg-side">
                        <section class="esg-box">
                            <h3><i class="fas fa-paper-plane" aria-hidden="true"></i> Ready to send?</h3>
                            <form method="POST" action="esign" id="esgFieldsForm">
                                <?= csrf_field() ?><?= $hiddenInput ?>
                                <input type="hidden" name="fields_json" id="esgFieldsJson" value="[]">
                                <p class="form-hint" id="esgFieldSummary"></p>
                                <div class="esg-actions">
                                    <button type="submit" name="action" value="save_fields" class="btn btn-secondary btn-sm"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save draft</button>
                                    <button type="submit" name="action" value="send" class="btn btn-primary btn-sm" id="esgSendBtn"><i class="fas fa-paper-plane" aria-hidden="true"></i> Send for signature</button>
                                </div>
                            </form>
                        </section>
                        <section class="esg-box">
                            <h3><i class="fas fa-palette" aria-hidden="true"></i> Colour key</h3>
                            <ul class="esg-legend-list">
                                <?php foreach ($viewer['recipients'] as $r): ?>
                                    <li><span class="esg-swatch" style="--c:<?= esg_h($r['color']) ?>"></span><?= $r['order'] ?>. <?= esg_h($r['name']) ?> <span class="cell-muted"><?= esg_h($r['role']) ?></span></li>
                                <?php endforeach; ?>
                            </ul>
                        </section>
                    </aside>
                <?php elseif ($mode === 'sign'): ?>
                    <aside class="esg-side">
                        <section class="esg-box esg-sign-card" id="esgSignCard">
                            <h3><i class="fas fa-pen-nib" aria-hidden="true"></i> Your <?= $current['role'] === 'Approver' ? 'approval' : 'signature' ?></h3>
                            <?php if (trim((string)$envelope['message']) !== ''): ?>
                                <div class="esg-message"><?= nl2br(esg_h($envelope['message'])) ?></div>
                            <?php endif; ?>
                            <?php
                                $nextUp = null;
                                foreach ($recipients as $r) {
                                    if ((int)$r['sign_order'] > (int)$current['sign_order'] && $r['status'] === 'Waiting') { $nextUp = $r; break; }
                                }
                                $myFieldCount = count(array_filter($fields, static fn($f) => (int)$f['recipient_id'] === (int)$current['recipient_id']));
                            ?>
                            <form method="POST" action="esign" enctype="multipart/form-data" id="esgSignForm"
                                  data-confirm-title="<?= $current['role'] === 'Approver' ? 'Approve and sign' : 'Sign' ?> &quot;<?= esg_h($envelope['title']) ?>&quot;?"
                                  data-confirm="<?= esg_h(($myFieldCount > 0 ? 'Your signature will be placed in ' . $myFieldCount . ' field(s) on the document' : 'Your signature will be recorded on the signing certificate') . ($nextUp ? ', then it goes to ' . $nextUp['full_name'] . '.' : '. You are the last person, so it will be completed and returned to ' . $envelope['sender_name'] . '.')) ?>"
                                  data-confirm-ok="<?= $current['role'] === 'Approver' ? 'Approve and sign' : 'Sign' ?>" data-confirm-icon="fa-signature">
                                <?= csrf_field() ?><?= $hiddenInput ?>
                                <input type="hidden" name="action" value="sign">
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
                                <details class="esg-collapse">
                                    <summary>Add a comment <span class="cell-muted">(optional)</span></summary>
                                    <label for="esgComments" class="sr-only">Comment</label>
                                    <textarea id="esgComments" name="comments" class="form-control" rows="2" maxlength="1000"></textarea>
                                </details>
                                <label class="esg-consent">
                                    <input type="checkbox" name="consent" value="1" required>
                                    <span>I agree that my electronic signature is the legal equivalent of my handwritten signature on this document.</span>
                                </label>
                                <p class="form-hint" id="esgSignStatus" aria-live="polite"></p>
                                <button type="submit" class="btn btn-primary btn-block"><i class="fas fa-check" aria-hidden="true"></i> <?= $current['role'] === 'Approver' ? 'Approve and sign' : 'Sign' ?> &amp; send on</button>
                            </form>
                            <details class="esg-collapse esg-decline">
                                <summary>Decline and return to sender</summary>
                                <form method="POST" action="esign" data-confirm-title="Decline and return to <?= esg_h($envelope['sender_name']) ?>?" data-confirm="The signing stops here and <?= esg_h($envelope['sender_name']) ?> gets your reason so they can correct it." data-confirm-ok="Decline &amp; return" data-confirm-tone="danger">
                                    <?= csrf_field() ?><?= $hiddenInput ?>
                                    <input type="hidden" name="action" value="decline">
                                    <label for="esgReason" class="sr-only">Reason</label>
                                    <textarea id="esgReason" name="reason" class="form-control" rows="3" maxlength="1000" required placeholder="What needs to change?"></textarea>
                                    <button type="submit" class="btn btn-danger btn-sm"><i class="fas fa-rotate-left" aria-hidden="true"></i> Decline &amp; return</button>
                                </form>
                            </details>
                        </section>
                    </aside>
                <?php endif; ?>
            </div>
        </div>

        <!-- Signers -->
        <div class="esg-panel" role="tabpanel" id="esgPanel-signers" aria-labelledby="esgTab-signers" hidden>
            <div class="esg-panel-head">
                <p class="cell-muted">People sign one at a time, top to bottom. The completed document then goes back to <?= esg_h($envelope['sender_name']) ?>.</p>
                <div class="esg-expand-tools" data-expand-scope="esgSignerList">
                    <button type="button" class="btn btn-soft btn-sm" data-expand="open"><i class="fas fa-angles-down" aria-hidden="true"></i> Expand all</button>
                    <button type="button" class="btn btn-soft btn-sm" data-expand="close"><i class="fas fa-angles-up" aria-hidden="true"></i> Collapse all</button>
                </div>
            </div>
            <ol class="esg-signers" id="esgSignerList">
                <?php foreach ($recipients as $i => $r):
                    $rid = (int)$r['recipient_id'];
                    $isExternal = (int)$r['user_id'] === 0;
                    $counts = $fieldCount[$rid] ?? [];
                ?>
                    <li class="esg-signer is-<?= esg_h(strtolower($r['status'])) ?>" style="--c:<?= esg_h($palette[$i % count($palette)]) ?>">
                        <details<?= $r['status'] === 'Pending' || ($current === null && $r['status'] === 'Declined') ? ' open' : '' ?>>
                            <summary>
                                <span class="esg-dot"><?= (int)$r['sign_order'] ?></span>
                                <span class="esg-signer-who">
                                    <strong><?= esg_h($r['full_name']) ?></strong>
                                    <span class="cell-muted"><?= $r['role'] === 'Approver' ? 'Needs to approve' : 'Needs to sign' ?><?= $isExternal ? ' | outside signer' : '' ?></span>
                                </span>
                                <span class="esg-signer-state">
                                    <?= $status === 'Draft' ? '<span class="badge badge-secondary">Not sent</span>' : $badge((string)$r['status'], $stepLabel($r)) ?>
                                    <?php if ($r['signed_at']): ?><span class="cell-muted"><?= esg_h($when($r['signed_at'])) ?></span><?php endif; ?>
                                </span>
                                <i class="fas fa-chevron-down esg-chevron" aria-hidden="true"></i>
                            </summary>
                            <div class="esg-signer-body">
                                <dl class="esg-kv">
                                    <div><dt>Email</dt><dd><?= esg_h($r['email'] ?: '-') ?></dd></div>
                                    <div><dt>Signs through</dt><dd><?= $isExternal ? 'Personal email link (no account)' : 'IMS account' . ($r['user_role'] ? ' | ' . esg_h($r['user_role']) : '') ?></dd></div>
                                    <div><dt>Fields on the document</dt><dd><?= $counts ? esg_h(implode(', ', array_map(static fn($k, $n) => $n . ' ' . ($k === 'date' ? 'date' : $k), array_keys($counts), $counts))) : 'None (signs on the certificate only)' ?></dd></div>
                                    <?php if ($r['notified_at']): ?><div><dt>Notified</dt><dd><?= esg_h($when($r['notified_at'])) ?></dd></div><?php endif; ?>
                                    <?php if ($r['reminded_at']): ?><div><dt>Last reminder</dt><dd><?= esg_h($when($r['reminded_at'])) ?></dd></div><?php endif; ?>
                                    <?php if ($r['signed_at']): ?><div><dt><?= $r['status'] === 'Declined' ? 'Declined' : 'Signed' ?></dt><dd><?= esg_h($when($r['signed_at'])) ?></dd></div><?php endif; ?>
                                    <?php if ($seeAudit && !empty($r['ip_address'])): ?><div><dt>IP address</dt><dd><?= esg_h($r['ip_address']) ?></dd></div><?php endif; ?>
                                </dl>
                                <?php if ($r['status'] === 'Signed' && !empty($viewer['signatures']->{$rid} ?? null)): ?>
                                    <figure class="esg-signer-sig"><img src="<?= esg_h($viewer['signatures']->{$rid}) ?>" alt="Signature of <?= esg_h($r['full_name']) ?>"><figcaption><?= esg_h($r['full_name']) ?></figcaption></figure>
                                <?php endif; ?>
                                <?php if (trim((string)$r['comments']) !== ''): ?>
                                    <div class="esg-comment"><strong><?= $r['status'] === 'Declined' ? 'Reason' : 'Comment' ?>:</strong> <?= nl2br(esg_h($r['comments'])) ?></div>
                                <?php endif; ?>
                            </div>
                        </details>
                    </li>
                <?php endforeach; ?>
                <li class="esg-signer is-return">
                    <div class="esg-signer-static">
                        <span class="esg-dot"><i class="fas fa-reply" aria-hidden="true"></i></span>
                        <span class="esg-signer-who"><strong>Returned to <?= esg_h($envelope['sender_name']) ?></strong><span class="cell-muted">Signed PDF and certificate emailed</span></span>
                        <span class="esg-signer-state"><?= $status === 'Completed' ? $badge('Completed', 'Returned') : '<span class="badge badge-secondary">At the end</span>' ?></span>
                    </div>
                </li>
            </ol>
        </div>

        <!-- Activity -->
        <div class="esg-panel" role="tabpanel" id="esgPanel-activity" aria-labelledby="esgTab-activity" hidden>
            <div class="esg-panel-head">
                <p class="cell-muted">Every step is recorded and printed on the signing certificate. Newest first.</p>
                <div class="esg-expand-tools" data-expand-scope="esgActivityList">
                    <button type="button" class="btn btn-soft btn-sm" data-expand="open"><i class="fas fa-angles-down" aria-hidden="true"></i> Expand all</button>
                    <button type="button" class="btn btn-soft btn-sm" data-expand="close"><i class="fas fa-angles-up" aria-hidden="true"></i> Collapse all</button>
                </div>
            </div>
            <div id="esgActivityList" class="esg-days">
                <?php if (!$eventsByDay): ?>
                    <div class="empty-state"><i class="fas fa-clock" aria-hidden="true"></i><p>No activity yet.</p></div>
                <?php endif; ?>
                <?php $first = true; foreach ($eventsByDay as $day => $dayEvents): ?>
                    <details class="esg-day"<?= $first ? ' open' : '' ?>>
                        <summary>
                            <span><?= esg_h($day === date('Y-m-d') ? 'Today' : ($day === date('Y-m-d', strtotime('-1 day')) ? 'Yesterday' : date('l, j M Y', (int)strtotime($day)))) ?></span>
                            <span class="esg-tab-count"><?= count($dayEvents) ?></span>
                            <i class="fas fa-chevron-down esg-chevron" aria-hidden="true"></i>
                        </summary>
                        <ul class="esg-timeline">
                            <?php foreach ($dayEvents as $ev): ?>
                                <li>
                                    <span class="esg-tl-icon"><i class="fas <?= $eventIcon((string)$ev['event']) ?>" aria-hidden="true"></i></span>
                                    <div>
                                        <div><strong><?= esg_h($ev['event']) ?></strong> <span class="cell-muted">by <?= esg_h($ev['full_name'] ?? 'System') ?> | <?= esg_h(date('H:i', (int)strtotime((string)$ev['created_at']))) ?></span></div>
                                        <?php if (trim((string)$ev['detail']) !== ''): ?><div class="esg-tl-detail"><?= esg_h($ev['detail']) ?></div><?php endif; ?>
                                        <?php if ($seeAudit && !empty($ev['ip_address'])): ?><div class="cell-muted esg-tl-ip">IP <?= esg_h($ev['ip_address']) ?></div><?php endif; ?>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </details>
                <?php $first = false; endforeach; ?>
            </div>
        </div>

        <!-- Details -->
        <div class="esg-panel" role="tabpanel" id="esgPanel-details" aria-labelledby="esgTab-details" hidden>
            <div class="esg-sections">
                <details class="esg-section" open>
                    <summary><i class="fas fa-message" aria-hidden="true"></i> Message to signers <i class="fas fa-chevron-down esg-chevron" aria-hidden="true"></i></summary>
                    <div class="esg-section-body">
                        <?php if (trim((string)$envelope['message']) !== ''): ?>
                            <div class="esg-message"><?= nl2br(esg_h($envelope['message'])) ?></div>
                        <?php else: ?>
                            <p class="cell-muted">No message was added.</p>
                        <?php endif; ?>
                    </div>
                </details>
                <details class="esg-section" open>
                    <summary><i class="fas fa-file-pdf" aria-hidden="true"></i> File <i class="fas fa-chevron-down esg-chevron" aria-hidden="true"></i></summary>
                    <div class="esg-section-body">
                        <dl class="esg-kv">
                            <div><dt>File name</dt><dd><?= esg_h($envelope['original_name']) ?></dd></div>
                            <div><dt>Size</dt><dd><?= esg_h(number_format((int)$envelope['file_size'] / 1048576, 2)) ?> MB<?= (int)$envelope['page_count'] > 0 ? ' | ' . (int)$envelope['page_count'] . ' page(s)' : '' ?></dd></div>
                            <div><dt>Fields placed</dt><dd><?= count($fields) ?></dd></div>
                            <div><dt>Signed copy</dt><dd><?= $envelope['final_name'] ? 'Signatures stamped on the pages, certificate appended' : ($status === 'Completed' ? 'Original plus separate signing certificate' : 'Produced when everyone has signed') ?></dd></div>
                        </dl>
                    </div>
                </details>
                <details class="esg-section">
                    <summary><i class="fas fa-fingerprint" aria-hidden="true"></i> Integrity <i class="fas fa-chevron-down esg-chevron" aria-hidden="true"></i></summary>
                    <div class="esg-section-body">
                        <dl class="esg-kv">
                            <div><dt>Original SHA-256</dt><dd><code class="esg-hash"><?= esg_h($envelope['original_sha256']) ?></code></dd></div>
                            <?php if ($envelope['final_sha256']): ?><div><dt>Signed copy SHA-256</dt><dd><code class="esg-hash"><?= esg_h($envelope['final_sha256']) ?></code></dd></div><?php endif; ?>
                        </dl>
                        <p class="form-hint">The fingerprint identifies the exact file that was sent. Any change to the file gives a different value.</p>
                    </div>
                </details>
                <details class="esg-section">
                    <summary><i class="fas fa-calendar" aria-hidden="true"></i> Dates <i class="fas fa-chevron-down esg-chevron" aria-hidden="true"></i></summary>
                    <div class="esg-section-body">
                        <dl class="esg-kv">
                            <div><dt>Created</dt><dd><?= esg_h($when($envelope['created_at'])) ?></dd></div>
                            <?php if ($envelope['sent_at']): ?><div><dt>Sent</dt><dd><?= esg_h($when($envelope['sent_at'])) ?></dd></div><?php endif; ?>
                            <?php if ($envelope['due_date']): ?><div><dt>Complete by</dt><dd><?= esg_h(date('j M Y', (int)strtotime((string)$envelope['due_date']))) ?></dd></div><?php endif; ?>
                            <?php if ($envelope['completed_at']): ?><div><dt>Completed</dt><dd><?= esg_h($when($envelope['completed_at'])) ?></dd></div><?php endif; ?>
                            <?php if ($envelope['updated_at']): ?><div><dt>Last change</dt><dd><?= esg_h($when($envelope['updated_at'])) ?></dd></div><?php endif; ?>
                        </dl>
                    </div>
                </details>
            </div>
        </div>
    </div>

    <script>window.ESIGN = <?= json_encode($viewer, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js" integrity="sha384-/1qUCSGwTur9vjf/z9lmu/eCUYbpOTgSjmpbMQZ1/CtX2v/WcAIKqRv+U1DUCG6e" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<?php endif; ?>
</div>

<script src="js/esign.js?v=<?= (int)$jsVersion ?>"></script>
<?php include 'includes/footer.php'; ?>
