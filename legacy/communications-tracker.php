<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Communications tracker (see includes/comms-tracker.php)
|--------------------------------------------------------------------------
| view=content  content plan and log (?edit=ID to edit, ?download=csv)
| view=media    media coverage log (?edit=ID, ?download=csv)
| view=summary  one month at a glance (?month=YYYY-MM)
*/

ob_start();
$page_title = 'Communications Tracker';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/menu-defaults.php';
require_once __DIR__ . '/includes/area-roles.php';
require_once __DIR__ . '/includes/comms-tracker.php';
require_login();
ims_apply_area_roles($conn);   // the roles named in the permissions below

if (!ct_can('view')) {
    $_SESSION['notification'] = ['message' => 'You do not have access to the Communications tracker.', 'type' => 'danger'];
    header('Location: dashboard');
    exit;
}

$uid = (int)$_SESSION['user_id'];
$esc = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$go = static function (string $to, string $message = '', string $type = 'success'): never {
    if ($message !== '') {
        $_SESSION['notification'] = ['message' => $message, 'type' => $type];
    }
    header('Location: ' . $to, true, 303);
    exit;
};

if (!ct_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="alert alert-warning">The Communications tracker is unavailable right now. Please ask IT to check the error log.</div>';
    include 'includes/footer.php';
    exit;
}

$canManage = ct_can('manage');
$canDelete = ct_can('delete');
$view = in_array($_GET['view'] ?? '', ['media', 'summary'], true) ? (string)$_GET['view'] : 'content';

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
    $back = 'communications-tracker' . ($view !== 'content' ? '?view=' . $view : '');
    if (!$canManage || (str_ends_with($action, '_delete') && !$canDelete)) {
        $go($back, 'You cannot change these entries.', 'danger');
    }
    try {
        $id = (int)($_POST['id'] ?? 0);
        if ($action === 'content_save') {
            $result = ct_save_content($conn, $id, $_POST, $uid);
            if (isset($result['error'])) {
                $_SESSION['ct_old'] = $_POST;
                $go('communications-tracker' . ($id > 0 ? '?edit=' . $id : '?add=1'), $result['error'], 'danger');
            }
            log_action($uid, $id > 0 ? 'Edit Comms Content' : 'Add Comms Content', 'comms_content', $result['id'], ct_text($_POST, 'title'));
            $go('communications-tracker', '"' . ct_text($_POST, 'title') . '" saved.');
        } elseif ($action === 'media_save') {
            $result = ct_save_media($conn, $id, $_POST, $uid);
            if (isset($result['error'])) {
                $_SESSION['ct_old'] = $_POST;
                $go('communications-tracker?view=media' . ($id > 0 ? '&edit=' . $id : '&add=1'), $result['error'], 'danger');
            }
            log_action($uid, $id > 0 ? 'Edit Media Coverage' : 'Add Media Coverage', 'comms_media', $result['id'], ct_text($_POST, 'outlet'));
            $go('communications-tracker?view=media', 'Coverage saved.');
        } elseif ($action === 'content_delete') {
            ct_exec($conn, 'DELETE FROM comms_content WHERE item_id = ?', 'i', [$id]);
            log_action($uid, 'Delete Comms Content', 'comms_content', $id, '');
            $go('communications-tracker', 'Content deleted.');
        } elseif ($action === 'media_delete') {
            ct_exec($conn, 'DELETE FROM comms_media WHERE media_id = ?', 'i', [$id]);
            log_action($uid, 'Delete Media Coverage', 'comms_media', $id, '');
            $go('communications-tracker?view=media', 'Coverage deleted.');
        }
    } catch (Throwable $e) {
        error_log('[communications-tracker] ' . $e->getMessage());
        $go($back, 'That could not be saved. Please try again.', 'danger');
    }
    $go($back);
}

/*
|--------------------------------------------------------------------------
| Page data and downloads
|--------------------------------------------------------------------------
*/
$str = static fn(string $k, int $max = 100): string => is_string($_GET[$k] ?? null) ? mb_substr(trim($_GET[$k]), 0, $max) : '';
$filters = ['status' => $str('status') ?: 'open', 'type' => $str('type'), 'channel' => $str('channel'), 'owner' => (int)$str('owner'),
    'month' => $str('month', 7), 'q' => $str('q'), 'tone' => $str('tone'), 'mtype' => $str('mtype')];
$months = ct_months();
$people = ct_people($conn);
$old = $_SESSION['ct_old'] ?? [];
unset($_SESSION['ct_old']);
$fmt = static fn(?string $d): string => $d ? date('d M Y', strtotime($d)) : '-';
$num = static fn($n): string => $n === null || $n === '' ? '-' : number_format((int)$n);

if ($view === 'content') {
    $items = ct_content($conn, $filters);
    if (($_GET['download'] ?? '') === 'csv') {
        ct_csv('communications-content', ['Title', 'Type', 'Channels', 'Status', 'Owner', 'Project / program', 'Due', 'Published', 'Link', 'Reach', 'Engagements', 'Notes'],
            array_map(static fn($r) => [$r['title'], $r['content_type'], str_replace(',', ', ', (string)$r['channels']), $r['status'], $r['owner_name'], $r['project_name'],
                $r['due_date'], $r['published_on'], $r['link'], $r['reach'], $r['engagements'], $r['notes']], $items));
    }
    $editing = $canManage ? ct_item($conn, (int)($_GET['edit'] ?? 0)) : null;
    $form = $old ?: ($editing ?? []);
    if (isset($form['channels']) && is_string($form['channels'])) {
        $form['channels'] = array_filter(explode(',', $form['channels']));
    }
    $showForm = $canManage && ($editing || $old || isset($_GET['add']));
} elseif ($view === 'media') {
    $media = ct_media($conn, $filters);
    if (($_GET['download'] ?? '') === 'csv') {
        ct_csv('media-coverage', ['Date', 'Outlet', 'Media type', 'Headline', 'Tone', 'Project / program', 'Link', 'Notes'],
            array_map(static fn($r) => [$r['coverage_date'], $r['outlet'], $r['media_type'], $r['headline'], $r['tone'], $r['project_name'], $r['link'], $r['notes']], $media));
    }
    $editing = $canManage ? ct_media_item($conn, (int)($_GET['edit'] ?? 0)) : null;
    $form = $old ?: ($editing ?? []);
    $showForm = $canManage && ($editing || $old || isset($_GET['add']));
} else {
    $month = isset($months[$filters['month']]) ? $filters['month'] : array_key_first($months);
    $summary = ct_summary($conn, $month);
}
$statusBadge = ['Idea' => 'badge-secondary', 'Drafting' => 'badge-info', 'In review' => 'badge-warning', 'Scheduled' => 'badge-purple', 'Published' => 'badge-success', 'Cancelled' => 'badge-secondary'];
$toneBadge = ['Positive' => 'badge-success', 'Neutral' => 'badge-secondary', 'Negative' => 'badge-danger'];
$query = static fn(array $extra = []): string => http_build_query(array_filter(array_merge(array_intersect_key($_GET, array_flip(['view', 'status', 'type', 'channel', 'owner', 'month', 'q', 'tone', 'mtype'])), $extra), static fn($v) => $v !== '' && $v !== null));

include 'includes/header.php';
?>
<style>
.ct-tabbar { padding: 0; }
.ct-tabbar .tab-nav { border-bottom: 0; }
.ct-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.ct-filters .form-control { width: auto; max-width: 200px; }
.ct-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 14px 18px; }
.ct-grid .form-group { margin: 0; }
.ct-wide { grid-column: 1 / -1; }
.ct-channels { display: flex; flex-wrap: wrap; gap: 6px 16px; }
.ct-channels label { display: inline-flex; align-items: center; gap: 6px; font-weight: 500; text-transform: none; letter-spacing: 0; font-size: 14px; }
.ct-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.ct-overdue { color: var(--red-fg, #b91c1c); font-weight: 700; }
.ct-row-actions { display: flex; gap: 6px; flex-wrap: nowrap; }
.ct-row-actions form { margin: 0; }
.ct-bars { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
.ct-bars li { display: grid; grid-template-columns: 160px 1fr 40px; gap: 10px; align-items: center; }
.ct-bar { height: 10px; border-radius: 999px; background: var(--brand-500, #4f46e5); min-width: 4px; }
.ct-two { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px; align-items: start; }
@media (max-width: 600px) { .ct-filters .form-control { width: 100%; max-width: none; } .ct-bars li { grid-template-columns: 110px 1fr 34px; } }
</style>

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-bullhorn" aria-hidden="true"></i> Communications Tracker</h1>
            <p>Plan and log our communications, record media coverage, and see each month's results.</p>
        </div>
        <div class="hero-actions">
            <?php if ($canManage && $view === 'content'): ?><a class="btn btn-primary" href="communications-tracker?add=1"><i class="fas fa-plus" aria-hidden="true"></i> Add content</a><?php endif; ?>
            <?php if ($canManage && $view === 'media'): ?><a class="btn btn-primary" href="communications-tracker?view=media&amp;add=1"><i class="fas fa-plus" aria-hidden="true"></i> Add coverage</a><?php endif; ?>
            <?php if ($view !== 'summary'): ?><a class="btn" href="communications-tracker?<?= $esc($query(['download' => 'csv'])) ?>"><i class="fas fa-file-csv" aria-hidden="true"></i> Download CSV</a><?php endif; ?>
        </div>
    </div>

    <div class="card ct-tabbar">
        <nav class="tab-nav" aria-label="Communications tracker views">
            <?php foreach (['content' => ['fa-pen-nib', 'Content'], 'media' => ['fa-newspaper', 'Media coverage'], 'summary' => ['fa-chart-simple', 'Monthly summary']] as $key => [$icon, $label]): ?>
                <a class="tab-btn<?= $view === $key ? ' active' : '' ?>" href="communications-tracker<?= $key === 'content' ? '' : '?view=' . $key ?>"<?= $view === $key ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $label ?></a>
            <?php endforeach; ?>
        </nav>
    </div>

<?php if ($view === 'content'): ?>
    <?php if ($showForm): $val = static fn(string $k): string => $esc($form[$k] ?? ''); ?>
    <form method="POST" action="communications-tracker" class="card">
        <div class="card-header"><h3><i class="fas <?= $editing ? 'fa-pen' : 'fa-plus' ?>" aria-hidden="true"></i> <?= $editing ? 'Edit content' : 'Add content' ?></h3></div>
        <div class="card-body">
            <?= csrf_field() ?><input type="hidden" name="action" value="content_save"><input type="hidden" name="id" value="<?= (int)($editing['item_id'] ?? 0) ?>">
            <div class="ct-grid">
                <div class="form-group ct-wide"><label class="required" for="ctTitle">Title</label><input id="ctTitle" name="title" class="form-control" maxlength="190" required value="<?= $val('title') ?>" placeholder="e.g. Demo Day highlights video"></div>
                <div class="form-group"><label class="required" for="ctType">Type</label><select id="ctType" name="content_type" class="form-control" required><?php foreach (CT_TYPES as $t): ?><option<?= ($form['content_type'] ?? '') === $t ? ' selected' : '' ?>><?= $esc($t) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label class="required" for="ctStatus">Status</label><select id="ctStatus" name="status" class="form-control"><?php foreach (CT_STATUSES as $s): ?><option<?= ($form['status'] ?? 'Idea') === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label for="ctOwner">Owner</label><select id="ctOwner" name="owner_id" class="form-control"><option value="0">Nobody yet</option><?php foreach ($people as $id => $name): ?><option value="<?= (int)$id ?>"<?= (int)(array_key_exists('owner_id', $form) ? $form['owner_id'] : $uid) === $id ? ' selected' : '' ?>><?= $esc($name) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label for="ctProject">Project / program</label><input id="ctProject" name="project_name" class="form-control" maxlength="190" value="<?= $val('project_name') ?>"></div>
                <div class="form-group"><label for="ctDue">Due / planned date</label><input type="date" id="ctDue" name="due_date" class="form-control" value="<?= $val('due_date') ?>"></div>
                <div class="form-group"><label for="ctPub">Published on</label><input type="date" id="ctPub" name="published_on" class="form-control" max="<?= date('Y-m-d') ?>" value="<?= $val('published_on') ?>"></div>
                <fieldset class="form-group ct-wide"><legend style="font-size:inherit;font-weight:600">Channels</legend><div class="ct-channels">
                    <?php foreach (CT_CHANNELS as $c): ?><label><input type="checkbox" name="channels[]" value="<?= $esc($c) ?>"<?= in_array($c, (array)($form['channels'] ?? []), true) ? ' checked' : '' ?>> <?= $esc($c) ?></label><?php endforeach; ?>
                </div></fieldset>
                <div class="form-group ct-wide"><label for="ctLink">Link</label><input id="ctLink" name="link" class="form-control" maxlength="500" value="<?= $val('link') ?>" placeholder="https://..."></div>
                <div class="form-group"><label for="ctReach">Reach (people who saw it)</label><input id="ctReach" name="reach" class="form-control" inputmode="numeric" value="<?= $val('reach') ?>" placeholder="e.g. 4,500"></div>
                <div class="form-group"><label for="ctEng">Engagements (likes, shares, comments, clicks)</label><input id="ctEng" name="engagements" class="form-control" inputmode="numeric" value="<?= $val('engagements') ?>"></div>
                <div class="form-group ct-wide"><label for="ctNotes">Notes</label><textarea id="ctNotes" name="notes" class="form-control" rows="2" maxlength="5000"><?= $val('notes') ?></textarea></div>
            </div>
            <div class="ct-row-actions" style="margin-top:16px">
                <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button>
                <a class="btn btn-secondary" href="communications-tracker">Cancel</a>
            </div>
        </div>
    </form>
    <?php endif; ?>

    <div class="card">
        <div class="card-body">
            <form method="GET" action="communications-tracker" class="ct-filters">
                <input type="search" name="q" class="form-control" placeholder="Search title, project or notes" aria-label="Search content" value="<?= $esc($filters['q']) ?>">
                <select name="status" class="form-control" aria-label="Status"><?php foreach (['open' => 'Not yet published', 'overdue' => 'Overdue', 'all' => 'All content'] + array_combine(CT_STATUSES, CT_STATUSES) as $v => $l): ?><option value="<?= $esc($v) ?>"<?= $filters['status'] === $v ? ' selected' : '' ?>><?= $esc($l) ?></option><?php endforeach; ?></select>
                <select name="type" class="form-control" aria-label="Type"><option value="">All types</option><?php foreach (CT_TYPES as $t): ?><option<?= $filters['type'] === $t ? ' selected' : '' ?>><?= $esc($t) ?></option><?php endforeach; ?></select>
                <select name="channel" class="form-control" aria-label="Channel"><option value="">All channels</option><?php foreach (CT_CHANNELS as $c): ?><option<?= $filters['channel'] === $c ? ' selected' : '' ?>><?= $esc($c) ?></option><?php endforeach; ?></select>
                <select name="owner" class="form-control" aria-label="Owner"><option value="">Any owner</option><?php foreach ($people as $id => $name): ?><option value="<?= (int)$id ?>"<?= $filters['owner'] === $id ? ' selected' : '' ?>><?= $esc($name) ?></option><?php endforeach; ?></select>
                <select name="month" class="form-control" aria-label="Month"><option value="">Any month</option><?php foreach ($months as $m => $l): ?><option value="<?= $m ?>"<?= $filters['month'] === $m ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
                <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                <a class="btn btn-secondary btn-sm" href="communications-tracker">Clear</a>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
        <?php if (!$items): ?>
            <div class="empty-state"><i class="fas fa-pen-nib" aria-hidden="true"></i><p>No content matches. <?= $canManage ? 'Add the first item with "Add content".' : '' ?></p></div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Content</th><th>Status</th><th>Owner</th><th>Due</th><th>Published</th><th class="ct-num">Reach</th><th class="ct-num">Engagements</th><?php if ($canManage): ?><th>Actions</th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php foreach ($items as $r): $late = !in_array($r['status'], ['Published', 'Cancelled'], true) && $r['due_date'] && $r['due_date'] < date('Y-m-d'); ?>
                        <tr>
                            <td><strong><?php if ($r['link']): ?><a href="<?= $esc($r['link']) ?>" target="_blank" rel="noopener noreferrer"><?= $esc($r['title']) ?> <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i></a><?php else: ?><?= $esc($r['title']) ?><?php endif; ?></strong>
                                <div class="cell-muted"><?= $esc(implode(' - ', array_filter([$r['content_type'], str_replace(',', ', ', (string)$r['channels']), $r['project_name']]))) ?></div></td>
                            <td><span class="badge <?= $statusBadge[$r['status']] ?? 'badge-secondary' ?>"><?= $esc($r['status']) ?></span></td>
                            <td><?= $esc($r['owner_name'] ?: '-') ?></td>
                            <td class="<?= $late ? 'ct-overdue' : '' ?>"><?= $fmt($r['due_date']) ?><?= $late ? ' (overdue)' : '' ?></td>
                            <td><?= $fmt($r['published_on']) ?></td>
                            <td class="ct-num"><?= $num($r['reach']) ?></td>
                            <td class="ct-num"><?= $num($r['engagements']) ?></td>
                            <?php if ($canManage): ?>
                            <td><div class="ct-row-actions">
                                <a class="btn btn-info btn-sm" href="communications-tracker?edit=<?= (int)$r['item_id'] ?>" aria-label="Edit <?= $esc($r['title']) ?>"><i class="fas fa-pen" aria-hidden="true"></i></a>
                                <?php if ($canDelete): ?><form method="POST" action="communications-tracker" onsubmit="return confirm('Delete this item?');"><?= csrf_field() ?><input type="hidden" name="action" value="content_delete"><input type="hidden" name="id" value="<?= (int)$r['item_id'] ?>"><button type="submit" class="btn btn-danger btn-sm" aria-label="Delete <?= $esc($r['title']) ?>"><i class="fas fa-trash" aria-hidden="true"></i></button></form><?php endif; ?>
                            </div></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        </div>
    </div>

<?php elseif ($view === 'media'): ?>
    <?php if ($showForm): $val = static fn(string $k): string => $esc($form[$k] ?? ''); ?>
    <form method="POST" action="communications-tracker?view=media" class="card">
        <div class="card-header"><h3><i class="fas <?= $editing ? 'fa-pen' : 'fa-plus' ?>" aria-hidden="true"></i> <?= $editing ? 'Edit coverage' : 'Add coverage' ?></h3></div>
        <div class="card-body">
            <?= csrf_field() ?><input type="hidden" name="action" value="media_save"><input type="hidden" name="id" value="<?= (int)($editing['media_id'] ?? 0) ?>">
            <div class="ct-grid">
                <div class="form-group"><label class="required" for="mOutlet">Outlet</label><input id="mOutlet" name="outlet" class="form-control" maxlength="190" required value="<?= $val('outlet') ?>" placeholder="e.g. Daily Monitor"></div>
                <div class="form-group"><label class="required" for="mType">Media type</label><select id="mType" name="media_type" class="form-control"><?php foreach (CT_MEDIA_TYPES as $t): ?><option<?= ($form['media_type'] ?? '') === $t ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label class="required" for="mDate">Date</label><input type="date" id="mDate" name="coverage_date" class="form-control" max="<?= date('Y-m-d') ?>" required value="<?= $val('coverage_date') ?: date('Y-m-d') ?>"></div>
                <div class="form-group"><label class="required" for="mTone">Tone</label><select id="mTone" name="tone" class="form-control"><?php foreach (CT_TONES as $t): ?><option<?= ($form['tone'] ?? 'Positive') === $t ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></div>
                <div class="form-group ct-wide"><label class="required" for="mHead">Headline</label><input id="mHead" name="headline" class="form-control" maxlength="255" required value="<?= $val('headline') ?>"></div>
                <div class="form-group"><label for="mProj">Project / program</label><input id="mProj" name="project_name" class="form-control" maxlength="190" value="<?= $val('project_name') ?>"></div>
                <div class="form-group"><label for="mLink">Link</label><input id="mLink" name="link" class="form-control" maxlength="500" value="<?= $val('link') ?>" placeholder="https://..."></div>
                <div class="form-group ct-wide"><label for="mNotes">Notes</label><textarea id="mNotes" name="notes" class="form-control" rows="2" maxlength="5000"><?= $val('notes') ?></textarea></div>
            </div>
            <div class="ct-row-actions" style="margin-top:16px">
                <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button>
                <a class="btn btn-secondary" href="communications-tracker?view=media">Cancel</a>
            </div>
        </div>
    </form>
    <?php endif; ?>

    <div class="card">
        <div class="card-body">
            <form method="GET" action="communications-tracker" class="ct-filters">
                <input type="hidden" name="view" value="media">
                <input type="search" name="q" class="form-control" placeholder="Search outlet, headline or project" aria-label="Search coverage" value="<?= $esc($filters['q']) ?>">
                <select name="mtype" class="form-control" aria-label="Media type"><option value="">All media</option><?php foreach (CT_MEDIA_TYPES as $t): ?><option<?= $filters['mtype'] === $t ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select>
                <select name="tone" class="form-control" aria-label="Tone"><option value="">Any tone</option><?php foreach (CT_TONES as $t): ?><option<?= $filters['tone'] === $t ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select>
                <select name="month" class="form-control" aria-label="Month"><option value="">Any month</option><?php foreach ($months as $m => $l): ?><option value="<?= $m ?>"<?= $filters['month'] === $m ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
                <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                <a class="btn btn-secondary btn-sm" href="communications-tracker?view=media">Clear</a>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
        <?php if (!$media): ?>
            <div class="empty-state"><i class="fas fa-newspaper" aria-hidden="true"></i><p>No coverage recorded<?= $filters['q'] || $filters['tone'] || $filters['mtype'] || $filters['month'] ? ' for these filters' : ' yet' ?>.</p></div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Date</th><th>Outlet</th><th>Headline</th><th>Tone</th><th>Project / program</th><?php if ($canManage): ?><th>Actions</th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php foreach ($media as $m): ?>
                        <tr>
                            <td><?= $fmt($m['coverage_date']) ?></td>
                            <td><strong><?= $esc($m['outlet']) ?></strong><div class="cell-muted"><?= $esc($m['media_type']) ?></div></td>
                            <td><?php if ($m['link']): ?><a href="<?= $esc($m['link']) ?>" target="_blank" rel="noopener noreferrer"><?= $esc($m['headline']) ?> <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i></a><?php else: ?><?= $esc($m['headline']) ?><?php endif; ?></td>
                            <td><span class="badge <?= $toneBadge[$m['tone']] ?? 'badge-secondary' ?>"><?= $esc($m['tone']) ?></span></td>
                            <td><?= $esc($m['project_name'] ?: '-') ?></td>
                            <?php if ($canManage): ?>
                            <td><div class="ct-row-actions">
                                <a class="btn btn-info btn-sm" href="communications-tracker?view=media&amp;edit=<?= (int)$m['media_id'] ?>" aria-label="Edit coverage in <?= $esc($m['outlet']) ?>"><i class="fas fa-pen" aria-hidden="true"></i></a>
                                <?php if ($canDelete): ?><form method="POST" action="communications-tracker?view=media" onsubmit="return confirm('Delete this coverage?');"><?= csrf_field() ?><input type="hidden" name="action" value="media_delete"><input type="hidden" name="id" value="<?= (int)$m['media_id'] ?>"><button type="submit" class="btn btn-danger btn-sm" aria-label="Delete coverage in <?= $esc($m['outlet']) ?>"><i class="fas fa-trash" aria-hidden="true"></i></button></form><?php endif; ?>
                            </div></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        </div>
    </div>

<?php else: ?>
    <div class="card">
        <div class="card-body">
            <form method="GET" action="communications-tracker" class="ct-filters">
                <input type="hidden" name="view" value="summary">
                <label for="ctMonth">Month</label>
                <select id="ctMonth" name="month" class="form-control" onchange="this.form.submit()"><?php foreach ($months as $m => $l): ?><option value="<?= $m ?>"<?= $month === $m ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
                <noscript><button type="submit" class="btn btn-primary btn-sm">Show</button></noscript>
            </form>
        </div>
    </div>

    <div class="stats-grid">
        <?php foreach ([['Published', $summary['published'], 'fa-paper-plane', 'bg-primary', 'communications-tracker?status=Published&month=' . $month],
            ['Reach', $summary['reach'], 'fa-eye', 'bg-blue', ''], ['Engagements', $summary['engagements'], 'fa-heart', 'bg-green', ''],
            ['Media mentions', $summary['media'], 'fa-newspaper', 'bg-amber', 'communications-tracker?view=media&month=' . $month]] as [$label, $count, $icon, $bg, $href]): ?>
            <<?= $href ? 'a href="' . $esc($href) . '"' : 'div' ?> class="stat-card" data-stat-filter="none">
                <div class="stat-icon <?= $bg ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i></div>
                <div class="stat-info"><span class="stat-label"><?= $label ?></span><span class="stat-value"><?= number_format((int)$count) ?></span></div>
            </<?= $href ? 'a' : 'div' ?>>
        <?php endforeach; ?>
    </div>

    <div class="ct-two">
        <?php foreach (['Published by type' => $summary['by_type'], 'Published by channel' => $summary['by_channel']] as $heading => $counts): $max = max([1] + array_values($counts)); ?>
            <div class="card">
                <div class="card-header"><h3><?= $heading ?></h3></div>
                <div class="card-body">
                    <?php if (!$counts): ?><p class="text-muted">Nothing published in <?= $esc($months[$month]) ?>.</p><?php else: ?>
                    <ul class="ct-bars"><?php foreach ($counts as $name => $n): ?><li><span><?= $esc($name) ?></span><span class="ct-bar" style="width:<?= round($n / $max * 100) ?>%" aria-hidden="true"></span><strong class="ct-num"><?= (int)$n ?></strong></li><?php endforeach; ?></ul>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <div class="card">
            <div class="card-header"><h3>Media coverage by tone</h3></div>
            <div class="card-body">
                <?php foreach ($summary['tones'] as $tone => $n): ?><p style="margin:0 0 6px"><span class="badge <?= $toneBadge[$tone] ?>"><?= $tone ?></span> <strong><?= (int)$n ?></strong></p><?php endforeach; ?>
            </div>
        </div>
        <div class="card">
            <div class="card-header"><h3>Work in progress (today)</h3></div>
            <div class="card-body">
                <p style="margin:0 0 6px"><a href="communications-tracker?status=open"><strong><?= (int)$summary['open'] ?></strong> items not yet published</a></p>
                <p style="margin:0"><a href="communications-tracker?status=overdue" class="<?= $summary['overdue'] ? 'ct-overdue' : '' ?>"><strong><?= (int)$summary['overdue'] ?></strong> past their due date</a></p>
            </div>
        </div>
    </div>
<?php endif; ?>
</div>
<?php include 'includes/footer.php'; ?>
