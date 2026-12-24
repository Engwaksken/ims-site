<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Communications tracker (see includes/comms-tracker.php)
|--------------------------------------------------------------------------
| view=content  content plan and log (?edit=ID to edit, ?download=csv)
| view=media    media coverage log (?edit=ID, ?download=csv)
| view=stats    channel figures for a week or month (?ptype=week|month&period=Y-m-d)
| view=report   weekly / monthly report (?ptype=&period=, ?download=csv, print)
|               (view=summary, the older monthly summary, opens the report)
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
$view = (string)($_GET['view'] ?? '');
$view = $view === 'summary' ? 'report' : (in_array($view, ['media', 'stats', 'report'], true) ? $view : 'content');
// Week or month, and the period start (Monday / 1st) for the stats and report views.
$ptype = ($_GET['ptype'] ?? $_POST['ptype'] ?? '') === 'week' ? 'week' : 'month';
if ($view === 'stats' && !isset($_GET['ptype']) && !isset($_POST['ptype'])) {
    $ptype = 'week';
}
$periods = ct_periods($ptype);
$requestedPeriod = (string)($_GET['period'] ?? $_POST['period'] ?? '');
if ($requestedPeriod === '' && preg_match('/^\d{4}-\d{2}$/', (string)($_GET['month'] ?? ''))) {
    $requestedPeriod = $_GET['month'] . '-01';   // links from the older monthly summary
}
$period = isset($periods[$requestedPeriod]) ? $requestedPeriod : (string)array_key_first($periods);
if ($view === 'report' && $requestedPeriod === '' && $ptype === 'week') {
    $period = ct_period_previous('week', $period);   // a weekly report is usually about last week
}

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
    if ($view === 'stats') {
        $back .= '&ptype=' . $ptype . '&period=' . $period;
    }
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
        } elseif ($action === 'metrics_save') {
            $result = ct_save_metrics($conn, $ptype, $period, is_array($_POST['m'] ?? null) ? $_POST['m'] : [], $uid);
            log_action($uid, 'Save Channel Figures', 'comms_metrics', 0, ct_period_label($ptype, $period));
            $to = 'communications-tracker?view=stats&ptype=' . $ptype . '&period=' . $period;
            if ($result['errors']) {
                $go($to, 'Saved the rest, but check: ' . implode(' ', array_slice($result['errors'], 0, 4)), 'warning');
            }
            $go($to, 'Figures for ' . ct_period_label($ptype, $period) . ' saved (' . $result['saved'] . ' channel' . ($result['saved'] === 1 ? '' : 's') . ').');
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
// A row as the edit modal's form fields (its id under "id").
$rowData = static function (array $r, string $idKey): array {
    $out = ['id' => (int)$r[$idKey]];
    foreach (['title', 'content_type', 'status', 'owner_id', 'project_name', 'due_date', 'published_on', 'channels', 'link', 'reach', 'views', 'likes', 'comments', 'shares', 'clicks', 'engagements', 'notes',
        'outlet', 'media_type', 'coverage_date', 'tone', 'headline'] as $k) {
        if (array_key_exists($k, $r)) {
            $out[$k] = $r[$k];
        }
    }
    return $out;
};
// "320 likes, 12 comments" for a content row's engagement tooltip.
$breakdown = static function (array $r): string {
    $parts = [];
    foreach (['likes', 'comments', 'shares', 'clicks'] as $k) {
        if (($r[$k] ?? null) !== null) {
            $parts[] = number_format((int)$r[$k]) . ' ' . $k;
        }
    }
    return implode(', ', $parts);
};

if ($view === 'content') {
    $items = ct_content($conn, $filters);
    $cTotals = ct_content_totals($conn);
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
    $mTotals = ct_media_totals($conn);
    if (($_GET['download'] ?? '') === 'csv') {
        ct_csv('media-coverage', ['Date', 'Outlet', 'Media type', 'Headline', 'Tone', 'Project / program', 'Link', 'Notes'],
            array_map(static fn($r) => [$r['coverage_date'], $r['outlet'], $r['media_type'], $r['headline'], $r['tone'], $r['project_name'], $r['link'], $r['notes']], $media));
    }
    $editing = $canManage ? ct_media_item($conn, (int)($_GET['edit'] ?? 0)) : null;
    $form = $old ?: ($editing ?? []);
    $showForm = $canManage && ($editing || $old || isset($_GET['add']));
} elseif ($view === 'stats') {
    $saved = ct_metrics_for($conn, $ptype, $period);
    $previous = ct_metrics_for($conn, $ptype, ct_period_previous($ptype, $period));
} else {
    $report = ct_report($conn, $ptype, $period);
    if (($_GET['download'] ?? '') === 'csv') {
        $rows = [['Report', $report['label']], [], ['Channel', 'Followers', 'New followers', 'Posts', 'Reach', 'Impressions', 'Views', 'Likes', 'Comments', 'Shares', 'Clicks', 'Engagements',
            'Users', 'New users', 'Sessions', 'Page views', 'Avg engagement (s)', 'Engagement rate %', 'Notes']];
        foreach ($report['channels'] as $channel => $r) {
            $rows[] = [$channel . (!empty($r['from_weeks']) ? ' (sum of ' . $r['from_weeks'] . ' week' . ($r['from_weeks'] > 1 ? 's' : '') . ')' : ''), $r['followers'], $r['new_followers'], $r['posts'], $r['reach'], $r['impressions'], $r['views'],
                $r['likes'], $r['comments'], $r['shares'], $r['clicks'], ct_engagements($r), $r['website_users'], $r['new_users'], $r['sessions'], $r['pageviews'],
                $r['avg_engagement_sec'], $r['engagement_rate'], $r['notes'] ?? ''];
        }
        $rows[] = [];
        $rows[] = ['Content published', 'Type', 'Channels', 'Published', 'Reach', 'Views', 'Likes', 'Comments', 'Shares', 'Clicks', 'Engagements', 'Link'];
        foreach ($report['content'] as $c) {
            $rows[] = [$c['title'], $c['content_type'], str_replace(',', ', ', (string)$c['channels']), $c['published_on'], $c['reach'], $c['views'], $c['likes'], $c['comments'], $c['shares'], $c['clicks'], $c['engagements'], $c['link']];
        }
        $rows[] = [];
        $rows[] = ['Media coverage', 'Outlet', 'Type', 'Tone', 'Link'];
        foreach ($report['media'] as $m) {
            $rows[] = [$m['headline'], $m['outlet'], $m['media_type'], $m['tone'], $m['link']];
        }
        ct_csv('communications-report-' . $ptype . '-' . $period, array_shift($rows), $rows);
    }
}
$statusBadge = ['Idea' => 'badge-secondary', 'Drafting' => 'badge-info', 'In review' => 'badge-warning', 'Scheduled' => 'badge-purple', 'Published' => 'badge-success', 'Cancelled' => 'badge-secondary'];
$toneBadge = ['Positive' => 'badge-success', 'Neutral' => 'badge-secondary', 'Negative' => 'badge-danger'];
$query = static fn(array $extra = []): string => http_build_query(array_filter(array_merge(array_intersect_key($_GET, array_flip(['view', 'status', 'type', 'channel', 'owner', 'month', 'q', 'tone', 'mtype'])), $extra), static fn($v) => $v !== '' && $v !== null));

include 'includes/header.php';
?>
<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-bullhorn" aria-hidden="true"></i> Communications Tracker</h1>
            <p>Plan and log our communications, record media coverage, and see each month's results.</p>
        </div>
        <div class="hero-actions">
            <?php if ($canManage && $view === 'content'): ?><button type="button" class="btn btn-primary" data-ct-add="ctContentModal"><i class="fas fa-plus" aria-hidden="true"></i> Add content</button><?php endif; ?>
            <?php if ($canManage && $view === 'media'): ?><button type="button" class="btn btn-primary" data-ct-add="ctMediaModal"><i class="fas fa-plus" aria-hidden="true"></i> Add coverage</button><?php endif; ?>
            <?php if ($view === 'content' || $view === 'media'): ?><a class="btn" href="communications-tracker?<?= $esc($query(['download' => 'csv'])) ?>"><i class="fas fa-file-csv" aria-hidden="true"></i> Download CSV</a><?php endif; ?>
            <?php if ($view === 'report'): ?>
                <a class="btn" href="communications-tracker?view=report&amp;ptype=<?= $ptype ?>&amp;period=<?= $period ?>&amp;download=csv"><i class="fas fa-file-csv" aria-hidden="true"></i> Download CSV</a>
                <button type="button" class="btn" onclick="window.print()"><i class="fas fa-print" aria-hidden="true"></i> Print / save as PDF</button>
            <?php endif; ?>
        </div>
    </div>

    <div class="tab-shell no-print">
        <nav class="tab-nav" aria-label="Communications tracker views">
            <?php foreach (['content' => ['fa-pen-nib', 'Content'], 'media' => ['fa-newspaper', 'Media coverage'], 'stats' => ['fa-chart-line', 'Channel stats'], 'report' => ['fa-file-lines', 'Weekly & monthly reports']] as $key => [$icon, $label]): ?>
                <a class="tab-btn<?= $view === $key ? ' active' : '' ?>" href="communications-tracker<?= $key === 'content' ? '' : '?view=' . $key ?>"<?= $view === $key ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $label ?></a>
            <?php endforeach; ?>
        </nav>
    </div>

<?php if ($view === 'content'): ?>
    <div class="stats-grid reports-stats">
        <?php foreach ([
            ['Not yet published', $cTotals['open_items'] ?? 0, 'fa-pen-nib', 'bg-primary', 'open'],
            ['Overdue', $cTotals['overdue'] ?? 0, 'fa-clock', 'bg-red', 'overdue'],
            ['Due in the next 7 days', $cTotals['due_week'] ?? 0, 'fa-calendar-day', 'bg-amber', null],
            ['Published this month', $cTotals['published_month'] ?? 0, 'fa-paper-plane', 'bg-green', 'Published'],
            ['Reach this month', $cTotals['reach_month'] ?? 0, 'fa-eye', 'bg-blue', null],
            ['Engagements this month', $cTotals['engagements_month'] ?? 0, 'fa-heart', 'bg-purple', null],
        ] as [$label, $count, $icon, $bg, $status]): ?>
            <<?= $status ? 'a href="communications-tracker?status=' . urlencode($status) . '"' : 'div' ?> class="stat-card" data-stat-filter="none">
                <div class="stat-icon <?= $bg ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i></div>
                <div class="stat-info"><span class="stat-label"><?= $label ?></span><span class="stat-value"><?= number_format((int)$count) ?></span></div>
            </<?= $status ? 'a' : 'div' ?>>
        <?php endforeach; ?>
    </div>

    <div class="card">
        <div class="card-body">
            <form method="GET" action="communications-tracker" class="filters-bar">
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
                <table class="table"<?php if ($canDelete): ?> data-bulk-delete="communications-tracker" data-bulk-delete-fields='{"action":"content_delete","id":"{id}"}' data-bulk-delete-label="content item|content items"<?php endif; ?>>
                    <thead><tr><th>Content</th><th>Status</th><th>Owner</th><th>Due</th><th>Published</th><th class="text-right text-nowrap">Reach</th><th class="text-right text-nowrap">Views</th><th class="text-right text-nowrap">Engagements</th><?php if ($canManage): ?><th>Actions</th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php foreach ($items as $r): $late = !in_array($r['status'], ['Published', 'Cancelled'], true) && $r['due_date'] && $r['due_date'] < date('Y-m-d'); ?>
                        <tr<?= $canDelete ? ' data-row-id="' . (int)$r['item_id'] . '"' : '' ?>>
                            <td><strong><?php if ($r['link']): ?><a href="<?= $esc($r['link']) ?>" target="_blank" rel="noopener noreferrer"><?= $esc($r['title']) ?> <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i></a><?php else: ?><?= $esc($r['title']) ?><?php endif; ?></strong>
                                <div class="cell-muted"><?= $esc(implode(' - ', array_filter([$r['content_type'], str_replace(',', ', ', (string)$r['channels']), $r['project_name']]))) ?></div></td>
                            <td><span class="badge <?= $statusBadge[$r['status']] ?? 'badge-secondary' ?>"><?= $esc($r['status']) ?></span></td>
                            <td><?= $esc($r['owner_name'] ?: '-') ?></td>
                            <td class="<?= $late ? 'text-danger-strong' : '' ?>"><?= $fmt($r['due_date']) ?><?= $late ? ' (overdue)' : '' ?></td>
                            <td><?= $fmt($r['published_on']) ?></td>
                            <td class="text-right text-nowrap"><?= $num($r['reach']) ?></td>
                            <td class="text-right text-nowrap"><?= $num($r['views'] ?? null) ?></td>
                            <td class="text-right text-nowrap" title="<?= $esc($breakdown($r)) ?>"><?= $num($r['engagements']) ?></td>
                            <?php if ($canManage): ?>
                            <td><div class="table-actions">
                                <a class="btn btn-info btn-sm" href="communications-tracker?edit=<?= (int)$r['item_id'] ?>" data-ct-edit="ctContentModal" data-row="<?= $esc(json_encode($rowData($r, 'item_id'))) ?>" aria-label="Edit <?= $esc($r['title']) ?>"><i class="fas fa-pen" aria-hidden="true"></i></a>
                                <?php if ($canDelete): ?><button type="button" class="btn btn-danger btn-sm" data-ct-delete="content_delete" data-id="<?= (int)$r['item_id'] ?>" data-label="<?= $esc($r['title']) ?>" aria-label="Delete <?= $esc($r['title']) ?>"><i class="fas fa-trash" aria-hidden="true"></i></button><?php endif; ?>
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

<?php if ($canManage): $val = static fn(string $k): string => $esc($form[$k] ?? ''); ?>
<div id="ctContentModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="ctContentModalTitle" aria-hidden="true" data-open="<?= $showForm ? '1' : '' ?>">
    <div class="modal-content">
        <div class="modal-header"><h3 id="ctContentModalTitle"><i class="fas fa-pen" aria-hidden="true"></i> <span data-add="Add content" data-edit="Edit content"><?= $editing ? 'Edit content' : 'Add content' ?></span></h3><button type="button" class="close" aria-label="Close" onclick="closeModal('ctContentModal')"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="communications-tracker" data-ct-form>
            <div class="modal-body">
            <?= csrf_field() ?><input type="hidden" name="action" value="content_save"><input type="hidden" name="id" value="<?= (int)($editing['item_id'] ?? 0) ?>">
            <div class="form-grid">
                <div class="form-group full"><label class="required" for="ctTitle">Title</label><input id="ctTitle" name="title" class="form-control" maxlength="190" required value="<?= $val('title') ?>" placeholder="e.g. Demo Day highlights video"></div>
                <div class="form-group"><label class="required" for="ctType">Type</label><select id="ctType" name="content_type" class="form-control" required><?php foreach (CT_TYPES as $t): ?><option<?= ($form['content_type'] ?? '') === $t ? ' selected' : '' ?>><?= $esc($t) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label class="required" for="ctStatus">Status</label><select id="ctStatus" name="status" class="form-control"><?php foreach (CT_STATUSES as $s): ?><option<?= ($form['status'] ?? 'Idea') === $s ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label for="ctOwner">Owner</label><select id="ctOwner" name="owner_id" class="form-control"><option value="0">Nobody yet</option><?php foreach ($people as $id => $name): ?><option value="<?= (int)$id ?>"<?= (int)(array_key_exists('owner_id', $form) ? $form['owner_id'] : $uid) === $id ? ' selected' : '' ?>><?= $esc($name) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label for="ctProject">Project / program</label><input id="ctProject" name="project_name" class="form-control" maxlength="190" value="<?= $val('project_name') ?>"></div>
                <div class="form-group"><label for="ctDue">Due / planned date</label><input type="date" id="ctDue" name="due_date" class="form-control" value="<?= $val('due_date') ?>"></div>
                <div class="form-group"><label for="ctPub">Published on</label><input type="date" id="ctPub" name="published_on" class="form-control" max="<?= date('Y-m-d') ?>" value="<?= $val('published_on') ?>"></div>
                <fieldset class="form-group full"><legend>Channels</legend><div class="check-list">
                    <?php foreach (CT_CHANNELS as $c): ?><label><input type="checkbox" name="channels[]" value="<?= $esc($c) ?>"<?= in_array($c, (array)($form['channels'] ?? []), true) ? ' checked' : '' ?>> <?= $esc($c) ?></label><?php endforeach; ?>
                </div></fieldset>
                <div class="form-group full"><label for="ctLink">Link</label><input id="ctLink" name="link" class="form-control" maxlength="500" value="<?= $val('link') ?>" placeholder="https://..."></div>
                <div class="form-group full"><p class="cell-muted" style="margin:0">Figures from the post's insights. Update them as they grow (e.g. after 7 days); engagements are worked out from likes, comments, shares and clicks.</p></div>
                <div class="form-group"><label for="ctReach">Reach (people who saw it)</label><input id="ctReach" name="reach" class="form-control" inputmode="numeric" value="<?= $val('reach') ?>" placeholder="e.g. 4,500"></div>
                <div class="form-group"><label for="ctViews">Views</label><input id="ctViews" name="views" class="form-control" inputmode="numeric" value="<?= $val('views') ?>"></div>
                <div class="form-group"><label for="ctLikes">Likes / reactions</label><input id="ctLikes" name="likes" class="form-control" inputmode="numeric" value="<?= $val('likes') ?>"></div>
                <div class="form-group"><label for="ctComments">Comments</label><input id="ctComments" name="comments" class="form-control" inputmode="numeric" value="<?= $val('comments') ?>"></div>
                <div class="form-group"><label for="ctShares">Shares / reposts</label><input id="ctShares" name="shares" class="form-control" inputmode="numeric" value="<?= $val('shares') ?>"></div>
                <div class="form-group"><label for="ctClicks">Link clicks</label><input id="ctClicks" name="clicks" class="form-control" inputmode="numeric" value="<?= $val('clicks') ?>"></div>
                <div class="form-group"><label for="ctEng">Engagements (only if you have just a total)</label><input id="ctEng" name="engagements" class="form-control" inputmode="numeric" value="<?= $val('engagements') ?>"></div>
                <div class="form-group full"><label for="ctNotes">Notes</label><textarea id="ctNotes" name="notes" class="form-control" rows="2" maxlength="5000"><?= $val('notes') ?></textarea></div>
            </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('ctContentModal')">Cancel</button> <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button></div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php elseif ($view === 'media'): ?>
    <div class="stats-grid reports-stats">
        <?php foreach ([
            ['Coverage this month', $mTotals['month'] ?? 0, 'fa-newspaper', 'bg-primary', ['month' => date('Y-m')]],
            ['Coverage this year', $mTotals['year'] ?? 0, 'fa-calendar', 'bg-blue', null],
            ['Positive this year', $mTotals['positive_year'] ?? 0, 'fa-face-smile', 'bg-green', ['tone' => 'Positive']],
            ['Negative this year', $mTotals['negative_year'] ?? 0, 'fa-face-frown', 'bg-red', ['tone' => 'Negative']],
            ['Outlets this year', $mTotals['outlets_year'] ?? 0, 'fa-tower-broadcast', 'bg-purple', null],
        ] as [$label, $count, $icon, $bg, $link]): ?>
            <<?= $link ? 'a href="communications-tracker?' . $esc(http_build_query(['view' => 'media'] + $link)) . '"' : 'div' ?> class="stat-card" data-stat-filter="none">
                <div class="stat-icon <?= $bg ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i></div>
                <div class="stat-info"><span class="stat-label"><?= $label ?></span><span class="stat-value"><?= number_format((int)$count) ?></span></div>
            </<?= $link ? 'a' : 'div' ?>>
        <?php endforeach; ?>
    </div>

    <div class="card">
        <div class="card-body">
            <form method="GET" action="communications-tracker" class="filters-bar">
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
                <table class="table"<?php if ($canDelete): ?> data-bulk-delete="communications-tracker?view=media" data-bulk-delete-fields='{"action":"media_delete","id":"{id}"}' data-bulk-delete-label="coverage entry|coverage entries"<?php endif; ?>>
                    <thead><tr><th>Date</th><th>Outlet</th><th>Headline</th><th>Tone</th><th>Project / program</th><?php if ($canManage): ?><th>Actions</th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php foreach ($media as $m): ?>
                        <tr<?= $canDelete ? ' data-row-id="' . (int)$m['media_id'] . '"' : '' ?>>
                            <td><?= $fmt($m['coverage_date']) ?></td>
                            <td><strong><?= $esc($m['outlet']) ?></strong><div class="cell-muted"><?= $esc($m['media_type']) ?></div></td>
                            <td><?php if ($m['link']): ?><a href="<?= $esc($m['link']) ?>" target="_blank" rel="noopener noreferrer"><?= $esc($m['headline']) ?> <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i></a><?php else: ?><?= $esc($m['headline']) ?><?php endif; ?></td>
                            <td><span class="badge <?= $toneBadge[$m['tone']] ?? 'badge-secondary' ?>"><?= $esc($m['tone']) ?></span></td>
                            <td><?= $esc($m['project_name'] ?: '-') ?></td>
                            <?php if ($canManage): ?>
                            <td><div class="table-actions">
                                <a class="btn btn-info btn-sm" href="communications-tracker?view=media&amp;edit=<?= (int)$m['media_id'] ?>" data-ct-edit="ctMediaModal" data-row="<?= $esc(json_encode($rowData($m, 'media_id'))) ?>" aria-label="Edit coverage in <?= $esc($m['outlet']) ?>"><i class="fas fa-pen" aria-hidden="true"></i></a>
                                <?php if ($canDelete): ?><button type="button" class="btn btn-danger btn-sm" data-ct-delete="media_delete" data-id="<?= (int)$m['media_id'] ?>" data-label="<?= $esc($m['headline'] . ' (' . $m['outlet'] . ')') ?>" aria-label="Delete coverage in <?= $esc($m['outlet']) ?>"><i class="fas fa-trash" aria-hidden="true"></i></button><?php endif; ?>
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

<?php if ($canManage): $val = static fn(string $k): string => $esc($form[$k] ?? ''); ?>
<div id="ctMediaModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="ctMediaModalTitle" aria-hidden="true" data-open="<?= $showForm ? '1' : '' ?>">
    <div class="modal-content">
        <div class="modal-header"><h3 id="ctMediaModalTitle"><i class="fas fa-pen" aria-hidden="true"></i> <span data-add="Add coverage" data-edit="Edit coverage"><?= $editing ? 'Edit coverage' : 'Add coverage' ?></span></h3><button type="button" class="close" aria-label="Close" onclick="closeModal('ctMediaModal')"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="communications-tracker?view=media" data-ct-form>
            <div class="modal-body">
            <?= csrf_field() ?><input type="hidden" name="action" value="media_save"><input type="hidden" name="id" value="<?= (int)($editing['media_id'] ?? 0) ?>">
            <div class="form-grid">
                <div class="form-group"><label class="required" for="mOutlet">Outlet</label><input id="mOutlet" name="outlet" class="form-control" maxlength="190" required value="<?= $val('outlet') ?>" placeholder="e.g. Daily Monitor"></div>
                <div class="form-group"><label class="required" for="mType">Media type</label><select id="mType" name="media_type" class="form-control"><?php foreach (CT_MEDIA_TYPES as $t): ?><option<?= ($form['media_type'] ?? '') === $t ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label class="required" for="mDate">Date</label><input type="date" id="mDate" name="coverage_date" class="form-control" max="<?= date('Y-m-d') ?>" required value="<?= $val('coverage_date') ?: date('Y-m-d') ?>"></div>
                <div class="form-group"><label class="required" for="mTone">Tone</label><select id="mTone" name="tone" class="form-control"><?php foreach (CT_TONES as $t): ?><option<?= ($form['tone'] ?? 'Positive') === $t ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></div>
                <div class="form-group full"><label class="required" for="mHead">Headline</label><input id="mHead" name="headline" class="form-control" maxlength="255" required value="<?= $val('headline') ?>"></div>
                <div class="form-group"><label for="mProj">Project / program</label><input id="mProj" name="project_name" class="form-control" maxlength="190" value="<?= $val('project_name') ?>"></div>
                <div class="form-group"><label for="mLink">Link</label><input id="mLink" name="link" class="form-control" maxlength="500" value="<?= $val('link') ?>" placeholder="https://..."></div>
                <div class="form-group full"><label for="mNotes">Notes</label><textarea id="mNotes" name="notes" class="form-control" rows="2" maxlength="5000"><?= $val('notes') ?></textarea></div>
            </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('ctMediaModal')">Cancel</button> <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button></div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php elseif ($view === 'stats'):
    $sum = static function (array $rows, string $field, string $kind = 'social'): ?int {
        $vals = [];
        foreach ($rows as $ch => $row) {
            if ((ct_metric_channels()[$ch][0] ?? '') === $kind && ($row[$field] ?? null) !== null) {
                $vals[] = (int)$row[$field];
            }
        }
        return $vals ? array_sum($vals) : null;
    };
    $socialEng = static function (array $rows): ?int {
        $vals = [];
        foreach ($rows as $ch => $row) {
            if ((ct_metric_channels()[$ch][0] ?? '') === 'social' && ($e = ct_engagements($row)) !== null) {
                $vals[] = $e;
            }
        }
        return $vals ? array_sum($vals) : null;
    };
    $trend = static function (?int $now, ?int $before) use ($ptype): string {
        $c = ct_change($now, $before);
        if ($c === null) {
            return '';
        }
        return '<span class="trend ' . ($c == 0.0 ? 'trend-flat' : ($c > 0 ? 'trend-up' : 'trend-down')) . '">' . ($c >= 0 ? '<i class="fas fa-caret-up" aria-hidden="true"></i> ' : '<i class="fas fa-caret-down" aria-hidden="true"></i> ') . abs($c) . '% vs last ' . $ptype . '</span>';
    };
?>
    <div class="stats-grid reports-stats">
        <?php foreach ([
            ['Channels filled in', count($saved) . ' of ' . count(ct_metric_channels()), null, 'fa-list-check', 'bg-primary'],
            ['Social followers', $sum($saved, 'followers'), $sum($previous, 'followers'), 'fa-users', 'bg-blue'],
            ['Social reach', $sum($saved, 'reach'), $sum($previous, 'reach'), 'fa-eye', 'bg-teal'],
            ['Social engagements', $socialEng($saved), $socialEng($previous), 'fa-heart', 'bg-green'],
            ['Website users', $sum($saved, 'website_users', 'website'), $sum($previous, 'website_users', 'website'), 'fa-globe', 'bg-amber'],
            ['Email subscribers', $sum($saved, 'followers', 'email'), $sum($previous, 'followers', 'email'), 'fa-envelope', 'bg-purple'],
        ] as [$label, $value, $before, $icon, $bg]): ?>
            <div class="stat-card" data-stat-filter="none">
                <div class="stat-icon <?= $bg ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i></div>
                <div class="stat-info"><span class="stat-label"><?= $label ?></span><span class="stat-value"><?= is_string($value) ? $esc($value) : ($value === null ? '-' : number_format($value)) ?></span><?= is_int($value) ? $trend($value, $before) : '' ?></div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="card no-print">
        <div class="card-body">
            <form method="GET" action="communications-tracker" class="filters-bar">
                <input type="hidden" name="view" value="stats">
                <label for="ctPtype">Figures for</label>
                <select id="ctPtype" name="ptype" class="form-control" onchange="this.form.period.value=''; this.form.submit()"><option value="week"<?= $ptype === 'week' ? ' selected' : '' ?>>A week</option><option value="month"<?= $ptype === 'month' ? ' selected' : '' ?>>A month</option></select>
                <select name="period" class="form-control" aria-label="Period" onchange="this.form.submit()"><?php foreach ($periods as $p => $l): ?><option value="<?= $p ?>"<?= $period === $p ? ' selected' : '' ?>><?= $esc($l) ?></option><?php endforeach; ?></select>
                <noscript><button type="submit" class="btn btn-primary btn-sm">Show</button></noscript>
                <a class="btn btn-secondary btn-sm" href="communications-tracker?view=report&amp;ptype=<?= $ptype ?>&amp;period=<?= $period ?>"><i class="fas fa-file-lines" aria-hidden="true"></i> See this report</a>
            </form>
            <p class="form-hint" style="margin:0">Copy each channel's figures for <?= $esc(ct_period_label($ptype, $period)) ?> from its insights page. Leave a channel blank if you do not use it. Monthly reports add up the weeks when no monthly figures are entered.</p>
        </div>
    </div>

    <form method="POST" action="communications-tracker?view=stats">
        <?= csrf_field() ?><input type="hidden" name="action" value="metrics_save"><input type="hidden" name="ptype" value="<?= $ptype ?>"><input type="hidden" name="period" value="<?= $period ?>">
        <div class="report-grid">
            <?php foreach (ct_metric_channels() as $channel => [$kind, $icon, $where]): $row = $saved[$channel] ?? []; $prev = $previous[$channel] ?? []; ?>
                <fieldset class="card"<?= $canManage ? '' : ' disabled' ?>>
                    <legend class="sr-only"><?= $esc($channel) ?></legend>
                    <div class="card-header"><h3><i class="<?= $icon ?>" aria-hidden="true"></i> <?= $esc($channel === 'Website' ? 'Website (Google Analytics)' : ($channel === 'Email' ? 'Email newsletter' : $channel)) ?></h3><?php if ($row): ?><span class="badge badge-success">Saved</span><?php endif; ?></div>
                    <div class="card-body">
                        <p class="cell-muted" style="margin:0 0 10px"><i class="fas fa-circle-info" aria-hidden="true"></i> <?= $esc($where) ?></p>
                        <div class="form-grid">
                            <?php foreach (ct_metric_fields($kind, $channel) as $field => $label): $id = 'm_' . md5($channel . $field); ?>
                                <div class="form-group">
                                    <label for="<?= $id ?>"><?= $esc($label) ?></label>
                                    <input id="<?= $id ?>" name="m[<?= $esc($channel) ?>][<?= $field ?>]" class="form-control" inputmode="<?= $field === 'engagement_rate' ? 'decimal' : 'numeric' ?>" value="<?= $esc($row[$field] ?? '') ?>"<?= isset($prev[$field]) && $prev[$field] !== null ? ' placeholder="last: ' . $esc(str_contains((string)$prev[$field], '.') ? rtrim(rtrim((string)$prev[$field], '0'), '.') : (string)$prev[$field]) . '"' : '' ?>>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="form-group" style="margin:10px 0 0"><label for="<?= 'n_' . md5($channel) ?>"><?= $kind === 'website' ? 'Top pages, sources or campaigns' : 'Highlights / notes' ?></label><input id="<?= 'n_' . md5($channel) ?>" name="m[<?= $esc($channel) ?>][notes]" class="form-control" maxlength="2000" value="<?= $esc($row['notes'] ?? '') ?>"></div>
                    </div>
                </fieldset>
            <?php endforeach; ?>
        </div>
        <?php if ($canManage): ?><div class="save-bar"><button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save figures for <?= $esc(ct_period_label($ptype, $period)) ?></button></div><?php endif; ?>
    </form>

<?php else:
    $r = $report;
    $pct = static function (?float $change, bool $badIsUp = false): string {
        if ($change === null) {
            return '';
        }
        $up = $change >= 0;
        $cls = $change == 0.0 ? 'trend-flat' : (($up xor $badIsUp) ? 'trend-up' : 'trend-down');
        return ' <span class="trend ' . $cls . '">' . ($up ? '<i class="fas fa-caret-up" aria-hidden="true"></i> ' : '<i class="fas fa-caret-down" aria-hidden="true"></i> ') . abs($change) . '%</span>';
    };
    $n = static fn($v): string => $v === null || $v === '' ? '-' : number_format((float)$v, fmod((float)$v, 1.0) == 0.0 ? 0 : 1);
    $web = $r['channels']['Website'] ?? null; $webBefore = $r['before']['Website'] ?? null;
    $mail = $r['channels']['Email'] ?? null; $mailBefore = $r['before']['Email'] ?? null;
?>
    <div class="card no-print">
        <div class="card-body">
            <form method="GET" action="communications-tracker" class="filters-bar">
                <input type="hidden" name="view" value="report">
                <label for="ctRptype">Report</label>
                <select id="ctRptype" name="ptype" class="form-control" onchange="this.form.period.value=''; this.form.submit()"><option value="week"<?= $ptype === 'week' ? ' selected' : '' ?>>Weekly</option><option value="month"<?= $ptype === 'month' ? ' selected' : '' ?>>Monthly</option></select>
                <select name="period" class="form-control" aria-label="Period" onchange="this.form.submit()"><?php foreach ($periods as $p => $l): ?><option value="<?= $p ?>"<?= $period === $p ? ' selected' : '' ?>><?= $esc($l) ?></option><?php endforeach; ?></select>
                <noscript><button type="submit" class="btn btn-primary btn-sm">Show</button></noscript>
                <?php if ($canManage): ?><a class="btn btn-secondary btn-sm" href="communications-tracker?view=stats&amp;ptype=<?= $ptype ?>&amp;period=<?= $period ?>"><i class="fas fa-pen" aria-hidden="true"></i> Enter figures for this <?= $ptype ?></a><?php endif; ?>
            </form>
        </div>
    </div>

    <div class="page-stack">
        <div>
        <h2 class="section-title">Communications report: <?= $esc($r['label']) ?></h2>
        <p class="cell-muted" style="margin:2px 0 0"><?= date('j M Y', strtotime($r['start'])) ?> to <?= date('j M Y', strtotime($r['end'])) ?> | changes compared with <?= $esc($r['previous_label']) ?></p>
        </div>

        <div class="stats-grid reports-stats">
            <?php foreach ([
                ['Social reach', $r['social']['reach'], $r['social_before']['reach'], 'fa-eye', 'bg-primary'],
                ['Social engagements', $r['social']['engagements'], $r['social_before']['engagements'], 'fa-heart', 'bg-green'],
                ['New followers', $r['social']['new_followers'], $r['social_before']['new_followers'], 'fa-user-plus', 'bg-blue'],
                ['Website users', $web['website_users'] ?? null, $webBefore['website_users'] ?? null, 'fa-globe', 'bg-amber'],
                ['Content published', count($r['content']), null, 'fa-paper-plane', 'bg-primary'],
                ['Media mentions', count($r['media']), null, 'fa-newspaper', 'bg-blue'],
            ] as [$label, $value, $before, $icon, $bg]): ?>
                <div class="stat-card" data-stat-filter="none">
                    <div class="stat-icon <?= $bg ?>"><i class="fas <?= $icon ?>" aria-hidden="true"></i></div>
                    <div class="stat-info"><span class="stat-label"><?= $label ?></span><span class="stat-value"><?= $n($value) ?></span><?php if ($before !== null && $value !== null): ?><?= $pct(ct_change($value, $before)) ?><?php endif; ?></div>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="card">
            <div class="card-header"><h3><i class="fas fa-share-nodes" aria-hidden="true"></i> Social media by channel</h3></div>
            <div class="card-body">
            <?php $socialRows = array_filter($r['channels'], static fn($row, $ch) => (ct_metric_channels()[$ch][0] ?? '') === 'social', ARRAY_FILTER_USE_BOTH); ?>
            <?php if (!$socialRows): ?>
                <p class="text-muted" style="margin:0">No social media figures for this <?= $ptype ?> yet.<?php if ($canManage): ?> <a href="communications-tracker?view=stats&amp;ptype=<?= $ptype ?>&amp;period=<?= $period ?>">Enter them</a>.<?php endif; ?></p>
            <?php else: ?>
                <div class="table-responsive"><table class="table">
                    <thead><tr><th>Channel</th><th class="text-right text-nowrap">Followers</th><th class="text-right text-nowrap">New</th><th class="text-right text-nowrap">Posts</th><th class="text-right text-nowrap">Reach</th><th class="text-right text-nowrap">Impressions</th><th class="text-right text-nowrap">Views</th><th class="text-right text-nowrap">Likes</th><th class="text-right text-nowrap">Comments</th><th class="text-right text-nowrap">Shares</th><th class="text-right text-nowrap">Clicks</th><th class="text-right text-nowrap">Engagements</th></tr></thead>
                    <tbody>
                    <?php foreach ($socialRows as $ch => $row): $prev = $r['before'][$ch] ?? []; ?>
                        <tr>
                            <td><strong><?= $esc($ch) ?></strong><?php if (!empty($row['from_weeks'])): ?><div class="cell-muted">sum of <?= (int)$row['from_weeks'] ?> week<?= $row['from_weeks'] > 1 ? 's' : '' ?></div><?php endif; ?><?php if (!empty($row['notes'])): ?><div class="cell-muted"><?= $esc($row['notes']) ?></div><?php endif; ?></td>
                            <td class="text-right text-nowrap"><?= $n($row['followers']) ?></td>
                            <td class="text-right text-nowrap"><?= $n($row['new_followers']) ?></td>
                            <td class="text-right text-nowrap"><?= $n($row['posts']) ?></td>
                            <td class="text-right text-nowrap"><?= $n($row['reach']) ?><?= $pct(ct_change($row['reach'], $prev['reach'] ?? null)) ?></td>
                            <td class="text-right text-nowrap"><?= $n($row['impressions']) ?></td>
                            <td class="text-right text-nowrap"><?= $n($row['views']) ?></td>
                            <td class="text-right text-nowrap"><?= $n($row['likes']) ?></td>
                            <td class="text-right text-nowrap"><?= $n($row['comments']) ?></td>
                            <td class="text-right text-nowrap"><?= $n($row['shares']) ?></td>
                            <td class="text-right text-nowrap"><?= $n($row['clicks']) ?></td>
                            <td class="text-right text-nowrap"><strong><?= $n(ct_engagements($row)) ?></strong><?= $pct(ct_change(ct_engagements($row), $prev ? ct_engagements($prev) : null)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><th>All social</th><th class="text-right text-nowrap"><?= $n($r['social']['followers']) ?></th><th class="text-right text-nowrap"><?= $n($r['social']['new_followers']) ?></th><th class="text-right text-nowrap"><?= $n($r['social']['posts']) ?></th><th class="text-right text-nowrap"><?= $n($r['social']['reach']) ?></th><th class="text-right text-nowrap"><?= $n($r['social']['impressions']) ?></th><th class="text-right text-nowrap"><?= $n($r['social']['views']) ?></th><th colspan="4"></th><th class="text-right text-nowrap"><?= $n($r['social']['engagements']) ?></th></tr></tfoot>
                </table></div>
            <?php endif; ?>
            </div>
        </div>

        <div class="report-grid">
            <div class="card">
                <div class="card-header"><h3><i class="fas fa-globe" aria-hidden="true"></i> Website (Google Analytics)</h3></div>
                <div class="card-body">
                <?php if (!$web): ?><p class="text-muted" style="margin:0">No website figures for this <?= $ptype ?>.</p><?php else: ?>
                    <div>
                        <?php foreach (ct_metric_fields('website') as $f => $label): ?>
                            <div class="breakdown-row"><span class="breakdown-label"><?= $esc($label) ?></span><span class="breakdown-value"><?= $n($web[$f]) ?><?= $f === 'engagement_rate' && $web[$f] !== null ? '%' : '' ?><?= $pct(ct_change($web[$f], $webBefore[$f] ?? null)) ?></span></div>
                        <?php endforeach; ?>
                    </div>
                    <?php if (!empty($web['notes'])): ?><p style="margin:10px 0 0"><strong>Top pages / sources:</strong> <?= $esc($web['notes']) ?></p><?php endif; ?>
                    <?php if (!empty($web['from_weeks'])): ?><p class="cell-muted" style="margin:6px 0 0">Added up from <?= (int)$web['from_weeks'] ?> weeks: users and new users may count the same person more than once.</p><?php endif; ?>
                <?php endif; ?>
                </div>
            </div>
            <div class="card">
                <div class="card-header"><h3><i class="fas fa-envelope" aria-hidden="true"></i> Email newsletter</h3></div>
                <div class="card-body">
                <?php if (!$mail): ?><p class="text-muted" style="margin:0">No email figures for this <?= $ptype ?>.</p><?php else: ?>
                    <div>
                        <?php foreach (ct_metric_fields('email') as $f => $label): ?><div class="breakdown-row"><span class="breakdown-label"><?= $esc($label) ?></span><span class="breakdown-value"><?= $n($mail[$f]) ?><?= $pct(ct_change($mail[$f], $mailBefore[$f] ?? null)) ?></span></div><?php endforeach; ?>
                        <?php if ($mail['posts'] && $mail['followers'] && $mail['views'] !== null): ?><div class="breakdown-row"><span class="breakdown-label">Open rate</span><span class="breakdown-value"><?= round($mail['views'] / max(1, $mail['followers'] * $mail['posts']) * 100, 1) ?>%</span></div><?php endif; ?>
                    </div>
                <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h3><i class="fas fa-trophy" aria-hidden="true"></i> Content published (<?= count($r['content']) ?>)<?php if ($r['by_type']): ?> <span class="cell-muted" style="font-weight:500"><?= $esc(implode(', ', array_map(static fn($t, $c) => "{$c} {$t}", array_keys($r['by_type']), $r['by_type']))) ?></span><?php endif; ?></h3></div>
            <div class="card-body">
            <?php if (!$r['content']): ?><p class="text-muted" style="margin:0">Nothing marked as published in this period.</p><?php else: ?>
                <div class="table-responsive"><table class="table">
                    <thead><tr><th>Content</th><th>Published</th><th class="text-right text-nowrap">Reach</th><th class="text-right text-nowrap">Views</th><th class="text-right text-nowrap">Likes</th><th class="text-right text-nowrap">Comments</th><th class="text-right text-nowrap">Shares</th><th class="text-right text-nowrap">Clicks</th><th class="text-right text-nowrap">Engagements</th></tr></thead>
                    <tbody><?php foreach ($r['content'] as $i => $c): ?>
                        <tr>
                            <td><?= $i < 3 && $c['engagements'] ? '<i class="fas fa-star trend-flat" title="Top ' . ($i + 1) . '" aria-label="Top ' . ($i + 1) . '"></i> ' : '' ?><strong><?php if ($c['link']): ?><a href="<?= $esc($c['link']) ?>" target="_blank" rel="noopener noreferrer"><?= $esc($c['title']) ?></a><?php else: ?><?= $esc($c['title']) ?><?php endif; ?></strong><div class="cell-muted"><?= $esc(implode(' - ', array_filter([$c['content_type'], str_replace(',', ', ', (string)$c['channels']), $c['owner_name']]))) ?></div></td>
                            <td><?= $fmt($c['published_on']) ?></td>
                            <?php foreach (['reach', 'views', 'likes', 'comments', 'shares', 'clicks'] as $f): ?><td class="text-right text-nowrap"><?= $n($c[$f] ?? null) ?></td><?php endforeach; ?>
                            <td class="text-right text-nowrap"><strong><?= $n($c['engagements']) ?></strong></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
            </div>
        </div>

        <div class="report-grid">
            <div class="card">
                <div class="card-header"><h3><i class="fas fa-newspaper" aria-hidden="true"></i> Media coverage (<?= count($r['media']) ?>)</h3></div>
                <div class="card-body">
                    <p style="margin:0 0 8px"><?php foreach ($r['tones'] as $tone => $count): ?><span class="badge <?= $toneBadge[$tone] ?>"><?= $tone ?> <?= (int)$count ?></span> <?php endforeach; ?></p>
                    <?php if ($r['media']): ?><ul style="margin:0;padding-left:18px"><?php foreach ($r['media'] as $m): ?><li><?= $fmt($m['coverage_date']) ?>, <strong><?= $esc($m['outlet']) ?></strong>: <?php if ($m['link']): ?><a href="<?= $esc($m['link']) ?>" target="_blank" rel="noopener noreferrer"><?= $esc($m['headline']) ?></a><?php else: ?><?= $esc($m['headline']) ?><?php endif; ?></li><?php endforeach; ?></ul><?php else: ?><p class="text-muted" style="margin:0">No coverage recorded.</p><?php endif; ?>
                </div>
            </div>
            <div class="card">
                <div class="card-header"><h3><i class="fas fa-list-check" aria-hidden="true"></i> Work in progress</h3></div>
                <div class="card-body">
                    <div class="breakdown-row"><span class="breakdown-label">Due in this period, not yet published</span><span class="breakdown-value"><?= (int)$r['due_in_period'] ?></span></div>
                    <div class="breakdown-row"><span class="breakdown-label">Not yet published (today)</span><span class="breakdown-value"><?= (int)$r['open'] ?></span></div>
                    <div class="breakdown-row"><span class="breakdown-label">Past their due date</span><span class="breakdown-value<?= $r['overdue'] ? ' text-danger-strong' : '' ?>"><?= (int)$r['overdue'] ?></span></div>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>
</div>

<?php if ($canDelete && ($view === 'content' || $view === 'media')): ?>
<div id="ctDeleteModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="ctDeleteTitle" aria-hidden="true">
    <div class="modal-content" style="max-width:460px">
        <div class="modal-header"><h3 id="ctDeleteTitle"><i class="fas fa-trash" aria-hidden="true"></i> Delete</h3><button type="button" class="close" aria-label="Close" onclick="closeModal('ctDeleteModal')"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="communications-tracker<?= $view === 'media' ? '?view=media' : '' ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value=""><input type="hidden" name="id" value="0">
            <div class="modal-body"><p style="margin:0">Delete <strong data-delete-label></strong>? This cannot be undone.</p></div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('ctDeleteModal')">Cancel</button> <button type="submit" class="btn btn-danger"><i class="fas fa-trash" aria-hidden="true"></i> Delete</button></div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php if ($canManage && ($view === 'content' || $view === 'media')): ?>
<script>
(function () {
    // Fill a modal form from a row (edit) or from its blank values (add).
    function fill(form, data) {
        Array.prototype.forEach.call(form.elements, function (el) {
            if (!el.name || el.name === 'csrf_token' || el.name === 'action') { return; }
            var key = el.name.replace(/\[\]$/, '');
            var v = Object.prototype.hasOwnProperty.call(data, key) ? data[key] : '';
            if (el.type === 'checkbox') {
                var list = Array.isArray(v) ? v : String(v || '').split(',');
                el.checked = list.map(String).indexOf(el.value) !== -1;
            } else if (el.tagName === 'SELECT' && (v === '' || v === null)) {
                el.selectedIndex = 0;
            } else {
                el.value = v === null ? '' : String(v);
            }
        });
    }
    function open(id, data, editing) {
        var modal = document.getElementById(id);
        var title = modal.querySelector('[data-add]');
        title.textContent = title.getAttribute(editing ? 'data-edit' : 'data-add');
        fill(modal.querySelector('form'), data);
        openModal(id);
    }
    var blanks = <?= json_encode(['ctContentModal' => ['id' => 0, 'status' => 'Idea', 'owner_id' => $uid, 'content_type' => CT_TYPES[0]], 'ctMediaModal' => ['id' => 0, 'tone' => 'Positive', 'media_type' => CT_MEDIA_TYPES[0], 'coverage_date' => date('Y-m-d')]]) ?>;
    document.querySelectorAll('[data-ct-add]').forEach(function (btn) {
        btn.addEventListener('click', function () { var id = btn.getAttribute('data-ct-add'); open(id, blanks[id], false); });
    });
    document.querySelectorAll('[data-ct-edit]').forEach(function (link) {
        link.addEventListener('click', function (e) {
            e.preventDefault();
            open(link.getAttribute('data-ct-edit'), JSON.parse(link.getAttribute('data-row')), true);
        });
    });
    document.querySelectorAll('[data-ct-delete]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var modal = document.getElementById('ctDeleteModal');
            modal.querySelector('input[name="action"]').value = btn.getAttribute('data-ct-delete');
            modal.querySelector('input[name="id"]').value = btn.getAttribute('data-id');
            modal.querySelector('[data-delete-label]').textContent = btn.getAttribute('data-label');
            openModal('ctDeleteModal');
        });
    });
    // Opened by ?add=1 / ?edit= links, or after a save that needs correcting.
    document.querySelectorAll('.modal[data-open="1"]').forEach(function (m) { openModal(m.id); });
})();
</script>
<?php endif; ?>
<?php include 'includes/footer.php'; ?>
