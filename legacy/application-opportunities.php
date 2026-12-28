<?php
declare(strict_types=1);

$page_title = 'Application Opportunities';
require_once 'includes/header.php';
require_once __DIR__ . '/includes/auth.php';

check_role(IMS_ALL_ROLES);

require_once __DIR__ . '/includes/application-forms.php';
apf_ensure_schema($conn); // adds project_id / program_id used below
$linkLists = apf_projects_and_programs($conn);
$formSummary = apf_form_summary($conn);
$canManage = ims_allowed('opportunities.manage', ['Administrator', 'MEAL Lead', 'Programs Lead', 'Program Manager', 'Program Director'], 'Create, edit, publish, close and delete opportunities');

if (!function_exists('h')) {
    function h(mixed $value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

function strip_html_preview(?string $html, int $limit = 220): string
{
    $text = trim(preg_replace('/\s+/', ' ', strip_tags((string)$html)));
    if ($text === '') return '';
    if (mb_strlen($text) <= $limit) return $text;
    return rtrim(mb_substr($text, 0, $limit)) . '...';
}

function valid_filter_value(string $value, array $allowed): bool
{
    return in_array($value, $allowed, true);
}

$cohorts = [];
$cohortResult = $conn->query("
    SELECT
        id AS cohort_id,
        name AS cohort_name,
        slug,
        start_date,
        end_date,
        application_status,
        status,
        sort_order
    FROM cohorts
    ORDER BY
        CASE WHEN status = 'Active' THEN 0 ELSE 1 END,
        sort_order ASC,
        start_date DESC,
        id DESC
");

if ($cohortResult) {
    while ($row = $cohortResult->fetch_assoc()) {
        $row['cohort_id'] = (int)($row['cohort_id'] ?? 0);
        $cohorts[] = $row;
    }
} else {
    error_log('Failed to fetch cohorts: ' . $conn->error);
}

$allowed_statuses = ['Draft', 'Published', 'Closed', 'Completed'];
$allowed_types    = ['Incubation', 'Acceleration', 'Funding', 'Mentorship', 'Training', 'Other'];

$filter_status = trim((string)($_GET['status'] ?? ''));
$filter_type   = trim((string)($_GET['type'] ?? ''));
$filter_cohort = (int)($_GET['cohort_id'] ?? 0);
$filter_link   = trim((string)($_GET['link'] ?? ''));
[$filter_project, $filter_program] = apf_parse_link($filter_link);
if ($filter_project === null && $filter_program === null) $filter_link = '';

if ($filter_status !== '' && !valid_filter_value($filter_status, $allowed_statuses)) $filter_status = '';
if ($filter_type !== '' && !valid_filter_value($filter_type, $allowed_types)) $filter_type = '';

$sql = "
    SELECT
        o.*,
        u.full_name AS created_by_name,
        c.name AS cohort_name,
        (SELECT COUNT(*) FROM applications a WHERE a.opportunity_id = o.opportunity_id) AS total_applications,
        (SELECT COUNT(*) FROM applications a2 WHERE a2.opportunity_id = o.opportunity_id AND a2.status = 'Submitted') AS pending_review
    FROM application_opportunities o
    LEFT JOIN users u ON o.created_by = u.user_id
    LEFT JOIN cohorts c ON c.id = o.cohort_id
    WHERE 1=1
";

$types = '';
$params = [];

if ($filter_status !== '') {
    $sql .= " AND o.status = ?";
    $types .= 's';
    $params[] = $filter_status;
}
if ($filter_type !== '') {
    $sql .= " AND o.opportunity_type = ?";
    $types .= 's';
    $params[] = $filter_type;
}
if ($filter_cohort > 0) {
    $sql .= " AND o.cohort_id = ?";
    $types .= 'i';
    $params[] = $filter_cohort;
}
if ($filter_project !== null) {
    $sql .= " AND o.project_id = ?";
    $types .= 'i';
    $params[] = $filter_project;
}
if ($filter_program !== null) {
    $sql .= " AND o.program_id = ?";
    $types .= 'i';
    $params[] = $filter_program;
}

$sql .= " ORDER BY o.is_featured DESC, o.created_at DESC, o.opportunity_id DESC";

$opportunities = [];
$stmt = $conn->prepare($sql);
if ($stmt) {
    if ($types !== '') $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $row['total_applications'] = (int)($row['total_applications'] ?? 0);
        $row['pending_review'] = (int)($row['pending_review'] ?? 0);
        $row['is_featured'] = (int)($row['is_featured'] ?? 0);
        $opportunities[] = $row;
    }
    $stmt->close();
}

$total_opportunities = count($opportunities);
$published = count(array_filter($opportunities, fn($o) => ($o['status'] ?? '') === 'Published'));
$draft = count(array_filter($opportunities, fn($o) => ($o['status'] ?? '') === 'Draft'));
$total_apps = array_sum(array_map(fn($o) => (int)$o['total_applications'], $opportunities));
$own_forms = count(array_filter($opportunities, fn($o) => !empty($formSummary[(int)$o['opportunity_id']]['enabled'])));

/** "Project: X" / "Programme: Y" label for an opportunity, or ''. */
function opp_link_label(array $opp, array $lists): string
{
    if (!empty($opp['project_id']) && isset($lists['projects'][(int)$opp['project_id']])) {
        return $lists['projects'][(int)$opp['project_id']];
    }
    if (!empty($opp['program_id']) && isset($lists['programs'][(int)$opp['program_id']])) {
        return $lists['programs'][(int)$opp['program_id']];
    }
    return '';
}
?>

<link rel="stylesheet" href="css/opportunities.css">
<style>
/* Application opportunities: filters in the card header, HTML helper toolbar
   and the repeatable section / bullet rows of the create form. */
.ao-filters { flex: 0 1 auto; min-width: 0; margin: 0 0 0 auto; }
.ao-filters .ao-cohort-select { min-width: 170px; }
.ao-modal-wide { max-width: 1000px; }
.html-toolbar { display: flex; gap: 6px; flex-wrap: wrap; margin: 0 0 7px; }
.content-repeater { display: flex; flex-direction: column; gap: 14px; margin-top: 12px; }
.content-row { border: 1px solid var(--ink-100); border-radius: var(--radius-md); padding: 14px; background: var(--surface-hover); }
.content-row-head { display: flex; justify-content: space-between; gap: 12px; align-items: center; margin-bottom: 10px; }
.content-row-head strong { font-size: 13px; color: var(--ink-500); }
.bullet-list { display: flex; flex-direction: column; gap: 8px; margin-top: 10px; }
.bullet-row { display: flex; gap: 8px; padding: 8px; border: 1px solid var(--ink-100); border-radius: var(--radius-md); background: var(--surface-card); }
.bullet-row input { flex: 1; }
.ao-add-btn { margin-top: 10px; }
.ao-form-choice { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
.ao-form-option { display: flex; gap: 10px; align-items: flex-start; padding: 12px; border: 1px solid var(--ink-100); border-radius: var(--radius-md); cursor: pointer; background: var(--surface-card); }
.ao-form-option:has(input:checked) { border-color: var(--brand-500); background: var(--brand-50, #fff8f1); }
.ao-form-option input { margin-top: 3px; }
.ao-form-option small { display: block; color: var(--ink-500); font-weight: 400; margin-top: 2px; }
.ao-icon { width: 20px; text-align: center; color: var(--brand-500); flex: 0 0 auto; }
.ao-list-tools { display: flex; align-items: center; gap: 8px; margin-bottom: 10px; }
.ao-list-count { flex: 1; font-size: 13px; font-weight: 600; color: var(--ink-500); }
.ao-list { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; align-items: start; }
.ao-item { border: 1px solid var(--ink-100); border-left: 4px solid var(--ink-200); border-radius: var(--radius-md); background: var(--surface-card); }
.ao-item[data-status="Published"] { border-left-color: var(--green-fg, #15803d); }
.ao-item[data-status="Draft"] { border-left-color: var(--amber-fg, #b45309); }
.ao-item[data-status="Completed"] { border-left-color: var(--purple-fg, #7c3aed); }
.ao-item[open] { box-shadow: 0 4px 14px rgba(15, 23, 42, .06); }
.ao-summary { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; padding: 12px 14px; cursor: pointer; list-style: none; }
.ao-summary::-webkit-details-marker { display: none; }
.ao-summary:hover { background: var(--surface-hover); }
.ao-title { flex: 1 1 auto; min-width: 0; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ao-sum-metas { flex: 1 1 100%; display: flex; flex-wrap: wrap; align-items: center; gap: 4px 12px; padding-left: 30px; }
.ao-sum-meta { font-size: 12px; color: var(--ink-500); }
.ao-sum-meta:empty { display: none; }
.ao-summary .ao-title { white-space: normal; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
.ao-chevron { width: 8px; height: 8px; border-right: 2px solid var(--ink-400); border-bottom: 2px solid var(--ink-400); transform: rotate(45deg); transition: transform .15s; margin: 0 4px 4px; flex: 0 0 auto; }
.ao-item[open] .ao-chevron { transform: rotate(-135deg); margin-bottom: 0; }
.ao-body { padding: 4px 14px 14px; border-top: 1px solid var(--ink-100); }
.ao-desc { margin: 10px 0; color: var(--ink-600); font-size: 14px; }
.ao-facts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px 16px; margin: 10px 0 12px; }
.ao-facts dt { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--ink-400); }
.ao-facts dd { margin: 2px 0 0; font-size: 14px; }
.ao-actions { display: flex; flex-wrap: wrap; gap: 6px; }
@media (max-width: 1200px) { .ao-list { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 760px) { .ao-list { grid-template-columns: minmax(0, 1fr); } }
@media (max-width: 760px) { .ao-form-choice { grid-template-columns: 1fr; } }
</style>

<div class="page-stack">

<div class="page-hero">
    <div>
        <h1><i class="fas fa-bullhorn" aria-hidden="true"></i> Application Opportunities</h1>
        <p>Create a call for each project or programme, give it its own application form (like a Google Form) and publish it.</p>
    </div>
    <?php if ($canManage): ?>
    <div class="hero-actions">
        <button type="button" onclick="openModal('createOpportunityModal')" class="btn btn-primary">
            Create Opportunity
        </button>
    </div>
    <?php endif; ?>
</div>

<div class="stats-grid reports-stats">
    <div class="stat-card"><div class="stat-icon bg-primary"><i class="fas fa-bullhorn" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Total</span><span class="stat-value"><?= $total_opportunities ?></span></div></div>
    <div class="stat-card"><div class="stat-icon bg-green"><i class="fas fa-check-circle" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Published</span><span class="stat-value"><?= $published ?></span></div></div>
    <div class="stat-card"><div class="stat-icon bg-amber"><i class="fas fa-edit" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Drafts</span><span class="stat-value"><?= $draft ?></span></div></div>
    <div class="stat-card"><div class="stat-icon bg-blue"><i class="fas fa-list-check" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Own forms</span><span class="stat-value"><?= $own_forms ?></span></div></div>
    <div class="stat-card"><div class="stat-icon bg-purple"><i class="fas fa-file-alt" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Applications</span><span class="stat-value"><?= $total_apps ?></span></div></div>
</div>

<div class="card">
    <div class="card-header">
        <h3><i class="fas fa-bullhorn" aria-hidden="true"></i> Opportunities</h3>
        <form method="GET" class="filters-bar ao-filters" role="search" aria-label="Filter opportunities">
            <select name="cohort_id" class="form-control ao-cohort-select">
                <option value="">All Cohorts</option>
                <?php foreach ($cohorts as $cohort): ?>
                    <option value="<?= (int)$cohort['cohort_id'] ?>" <?= $filter_cohort === (int)$cohort['cohort_id'] ? 'selected' : '' ?>>
                        <?= h($cohort['cohort_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if ($linkLists['projects'] || $linkLists['programs']): ?>
                <select name="link" class="form-control ao-cohort-select" aria-label="Project or programme">
                    <?= str_replace('>Not linked<', '>All projects &amp; programmes<', apf_link_options($linkLists, $filter_link)) ?>
                </select>
            <?php endif; ?>
            <select name="type" class="form-control"><option value="">All Types</option><?php foreach($allowed_types as $type): ?><option value="<?= h($type) ?>" <?= $filter_type===$type?'selected':'' ?>><?= h($type) ?></option><?php endforeach; ?></select>
            <select name="status" class="form-control"><option value="">All Statuses</option><?php foreach($allowed_statuses as $status): ?><option value="<?= h($status) ?>" <?= $filter_status===$status?'selected':'' ?>><?= h($status) ?></option><?php endforeach; ?></select>
            <button class="btn btn-primary btn-sm"><i class="fas fa-filter" aria-hidden="true"></i> Filter</button>
            <?php if ($filter_status !== '' || $filter_type !== '' || $filter_cohort > 0 || $filter_link !== ''): ?><a href="application-opportunities" class="btn btn-secondary btn-sm">Clear</a><?php endif; ?>
        </form>
    </div>

    <div class="card-body">
        <?php if (!$opportunities): ?>
            <div class="empty-state">
                <i class="fas fa-bullhorn" aria-hidden="true"></i>
                <h4>No Opportunities Found</h4>
                <p>Create your first opportunity or change the filters.</p>
            </div>
        <?php else: ?>
            <div class="ao-list-tools">
                <span class="ao-list-count"><?= $total_opportunities ?> opportunit<?= $total_opportunities === 1 ? 'y' : 'ies' ?></span>
                <button type="button" class="btn btn-soft btn-sm" data-ao-toggle="open"><i class="fas fa-expand" aria-hidden="true"></i> Expand all</button>
                <button type="button" class="btn btn-soft btn-sm" data-ao-toggle="close"><i class="fas fa-compress" aria-hidden="true"></i> Collapse all</button>
            </div>
            <div class="ao-list"<?= sd_list('opportunity') ?>>
            <?php foreach($opportunities as $i => $opp):
                $status = (string)($opp['status'] ?? 'Draft');
                $badgeMap = ['Published'=>'badge-available','Draft'=>'badge-pending','Closed'=>'badge-returned','Completed'=>'badge-purple'];
                $oid = (int)$opp['opportunity_id'];
                $linkLabel = opp_link_label($opp, $linkLists);
                $formInfo = $formSummary[$oid] ?? null;
                $deadlineText = !empty($opp['deadline']) ? date('d M Y', strtotime((string)$opp['deadline'])) : 'No deadline';
                $preview = strip_html_preview($opp['description'] ?? '', 260);
                $csrf = h(csrf_token());
            ?>
                <details<?= sd_row('opportunity', $oid) ?> class="ao-item" data-status="<?= h($status) ?>" id="opp-<?= $oid ?>">
                    <summary class="ao-summary">
                        <span class="ao-icon"><i class="fas fa-bullhorn" aria-hidden="true"></i></span>
                        <span class="ao-title" title="<?= h($opp['opportunity_title']) ?>"><?= h($opp['opportunity_title']) ?></span>
                        <span class="badge <?= $badgeMap[$status] ?? 'badge-returned' ?>"><?= h($status) ?></span>
                        <span class="ao-chevron" aria-hidden="true"></span>
                        <span class="ao-sum-metas">
                            <?php if (!empty($opp['is_featured'])): ?><span class="badge badge-pending"><i class="fas fa-star" aria-hidden="true"></i> Featured</span><?php endif; ?>
                            <span class="ao-sum-meta"><?= h($linkLabel !== '' ? $linkLabel : ($opp['cohort_name'] ?? '')) ?></span>
                            <span class="ao-sum-meta">Closes <?= h($deadlineText) ?></span>
                            <span class="ao-sum-meta"><?= (int)$opp['total_applications'] ?> application<?= (int)$opp['total_applications'] === 1 ? '' : 's' ?></span>
                        </span>
                    </summary>
                    <div class="ao-body">
                        <?php if ($preview !== ''): ?><p class="ao-desc"><?= h($preview) ?></p><?php endif; ?>
                        <dl class="ao-facts">
                            <?php if ($linkLabel !== ''): ?><div><dt>Project / Programme</dt><dd><?= h($linkLabel) ?></dd></div><?php endif; ?>
                            <div><dt>Cohort</dt><dd><?= h($opp['cohort_name'] ?? 'No cohort') ?></dd></div>
                            <div><dt>Type</dt><dd><?= h($opp['opportunity_type']) ?></dd></div>
                            <div><dt>Deadline</dt><dd><?= h($deadlineText) ?></dd></div>
                            <div><dt>Applications</dt><dd><?= (int)$opp['total_applications'] ?><?= (int)$opp['pending_review'] > 0 ? ' (' . (int)$opp['pending_review'] . ' to review)' : '' ?></dd></div>
                            <div><dt>Application form</dt><dd>
                                <?php if ($formInfo && $formInfo['enabled']): ?>Own form, <?= (int)$formInfo['questions'] ?> questions
                                <?php elseif ($formInfo): ?>Own form (switched off)
                                <?php else: ?>Standard form<?php endif; ?>
                            </dd></div>
                        </dl>
                        <div class="ao-actions" data-row-menu>
                            <a href="view-opportunity?id=<?= $oid ?>" class="btn btn-secondary btn-sm"><i class="fas fa-eye" aria-hidden="true"></i> View</a>
                            <?php if ($canManage): ?><a href="opportunity-form-builder?id=<?= $oid ?>" class="btn btn-primary btn-sm"><i class="fas fa-list-check" aria-hidden="true"></i> <?= $formInfo ? 'Edit Form' : 'Create Form' ?></a><?php endif; ?>
                            <?php if ($formInfo): ?><a href="apply-form?opportunity_id=<?= $oid ?>&amp;preview=1" target="_blank" rel="noopener" class="btn btn-secondary btn-sm"><i class="fas fa-eye" aria-hidden="true"></i> Preview Form</a><?php endif; ?>
                            <a href="manage-applications?opportunity_id=<?= $oid ?>" class="btn btn-info btn-sm"><i class="fas fa-file-alt" aria-hidden="true"></i> Applications</a>
                            <?php if($status==='Draft'): ?><button type="button" onclick="publishOpportunity(<?= $oid ?>)" class="btn btn-primary btn-sm"><i class="fas fa-check" aria-hidden="true"></i> Publish</button><?php endif; ?>
                            <?php if($status==='Published'): ?><button type="button" onclick="closeOpportunity(<?= $oid ?>)" class="btn btn-warning btn-sm"><i class="fas fa-lock" aria-hidden="true"></i> Close</button><?php endif; ?>
                            <?php if($status==='Closed'): ?><a href="includes/opportunity-process.php?action=reopen&amp;id=<?= $oid ?>&amp;csrf_token=<?= $csrf ?>" class="btn btn-primary btn-sm" onclick="return confirm('Reopen this opportunity?')"><i class="fas fa-unlock" aria-hidden="true"></i> Reopen</a><?php endif; ?>
                            <?php if($status!=='Completed'): ?><a href="includes/opportunity-process.php?action=complete&amp;id=<?= $oid ?>&amp;csrf_token=<?= $csrf ?>" class="btn btn-dark btn-sm" onclick="return confirm('Mark as completed?')"><i class="fas fa-flag-checkered" aria-hidden="true"></i> Complete</a><?php endif; ?>
                            <a href="edit-opportunity?id=<?= $oid ?>" class="btn btn-secondary btn-sm"><i class="fas fa-edit" aria-hidden="true"></i> Edit</a>
                            <a href="includes/opportunity-process.php?action=toggle_featured&amp;id=<?= $oid ?>&amp;csrf_token=<?= $csrf ?>" class="btn btn-soft btn-sm"><i class="fas fa-star" aria-hidden="true"></i> <?= !empty($opp['is_featured'])?'Unfeature':'Feature' ?></a>
                            <?php if($status==='Draft'): ?><a href="includes/opportunity-process.php?action=delete&amp;id=<?= $oid ?>&amp;csrf_token=<?= $csrf ?>" class="btn btn-danger btn-sm" onclick="return confirm('Delete this draft opportunity?')"><i class="fas fa-trash" aria-hidden="true"></i> Delete</a><?php endif; ?>
                        </div>
                    </div>
                </details>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

</div><!-- /.page-stack -->

<div id="createOpportunityModal" class="modal">
    <div class="modal-content ao-modal-wide">
        <div class="modal-header">
            <h3><i class="fas fa-plus-circle" aria-hidden="true"></i> Create Application Opportunity</h3>
            <button aria-label="Close" type="button" class="modal-close" onclick="closeModal('createOpportunityModal')"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>

        <form method="POST" action="includes/opportunity-process.php" id="opportunityForm" data-form-tabs="label-sections">
            <input type="hidden" name="action" value="create">

            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-section-label">Basic Information</div>

                    <div class="form-group full">
                        <label class="form-label required">Opportunity Title</label>
                        <input type="text" name="opportunity_title" class="form-control" required>
                    </div>

                    <div class="form-group">
                        <label class="form-label required">Cohort</label>
                        <?php if (!$cohorts): ?>
                            <div class="alert alert-warning">
                                
                                <span>No cohorts were found in the <strong>cohorts</strong> table.</span>
                            </div>
                        <?php endif; ?>
                        <select name="cohort_id" class="form-control" required <?= !$cohorts ? 'disabled' : '' ?>>
                            <option value="">Select cohort...</option>
                            <?php foreach($cohorts as $cohort): ?>
                                <option value="<?= (int)$cohort['cohort_id'] ?>">
                                    <?= h($cohort['cohort_name']) ?>
                                    <?php if (!empty($cohort['start_date'])): ?>
                                        - <?= date('M Y', strtotime((string)$cohort['start_date'])) ?>
                                    <?php endif; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group full">
                        <label class="form-label">Project / Programme</label>
                        <select name="project_link" class="form-control">
                            <?= apf_link_options($linkLists, '') ?>
                        </select>
                        <div class="form-hint">The project or programme this call is for. Each one can have its own application form.</div>
                    </div>

                    <div class="form-group">
                        <label class="form-label required">Type</label>
                        <select name="opportunity_type" class="form-control" required>
                            <option value="">Select type...</option>
                            <?php foreach($allowed_types as $type): ?><option value="<?= h($type) ?>"><?= h($type) ?></option><?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group full">
                        <label class="form-label required">Short Description</label>
                        <div class="html-toolbar">
                            <button type="button" class="btn btn-soft btn-sm" onclick="wrapHtml('description','<strong>','</strong>')"><b>B</b></button>
                            <button type="button" class="btn btn-soft btn-sm" onclick="wrapHtml('description','<p>','</p>')">P</button>
                            <button type="button" class="btn btn-soft btn-sm" onclick="wrapHtml('description','<ul><li>','</li></ul>')"><i class="fas fa-list-ul" aria-hidden="true"></i> List</button>
                        </div>
                        <textarea id="description" name="description" class="form-control" required placeholder="<p>Short introduction...</p>"></textarea>
                        <div class="form-hint">Allowed HTML: &lt;p&gt;, &lt;br&gt;, &lt;strong&gt;, &lt;b&gt;, &lt;em&gt;, &lt;i&gt;, &lt;ul&gt;, &lt;ol&gt;, &lt;li&gt;, &lt;a&gt;, &lt;h2&gt;, &lt;h3&gt;, &lt;h4&gt;.</div>
                    </div>

                    <div class="form-section-label">Application Form</div>
                    <div class="form-group full">
                        <div class="ao-form-choice" role="radiogroup" aria-label="Application form">
                            <label class="ao-form-option"><input type="radio" name="form_choice" value="standard" checked><span><strong>Standard form</strong><small>The built-in venture application form.</small></span></label>
                            <?php foreach (apf_templates() as $tplKey => $tpl): ?>
                                <label class="ao-form-option"><input type="radio" name="form_choice" value="<?= h($tplKey) ?>"><span><strong>Own form: <?= h($tpl['label']) ?></strong><small>Opens the form builder after saving so you can edit every question.</small></span></label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="form-section-label">Application Details Sections</div>
                    <div class="form-group full">
                        <div class="alert alert-info">Add as many headings as required. Each section can contain formatted HTML descriptions and bullet points.</div>
                        <div id="contentSections" class="content-repeater"></div>
                        <button type="button" class="btn btn-secondary btn-sm ao-add-btn" onclick="addContentSection()"><i class="fas fa-plus" aria-hidden="true"></i> Add Heading &amp; Description</button>
                    </div>

                    <div class="form-section-label">Eligibility Criteria</div>

                    <div class="form-group full">
                        <label class="form-label">Eligibility Heading</label>
                        <input type="text" name="eligibility_heading" class="form-control" value="Eligibility Criteria">
                    </div>

                    <div class="form-group full">
                        <label class="form-label">Eligibility Description</label>
                        <div class="html-toolbar">
                            <button type="button" class="btn btn-soft btn-sm" onclick="wrapHtml('eligibility_description_html','<strong>','</strong>')"><b>B</b></button>
                            <button type="button" class="btn btn-soft btn-sm" onclick="wrapHtml('eligibility_description_html','<p>','</p>')">P</button>
                            <button type="button" class="btn btn-soft btn-sm" onclick="wrapHtml('eligibility_description_html','<h3>','</h3>')">H3</button>
                        </div>
                        <textarea id="eligibility_description_html" name="eligibility_description_html" class="form-control" placeholder="<p>Applicants should meet the following conditions...</p>"></textarea>
                    </div>

                    <div class="form-group full">
                        <label class="form-label">Eligibility Bullets</label>
                        <div id="eligibilityBullets" class="bullet-list"></div>
                        <button type="button" class="btn btn-secondary btn-sm ao-add-btn" onclick="addEligibilityBullet()"><i class="fas fa-plus" aria-hidden="true"></i> Add Bullet</button>
                        <div class="form-hint">You may use &lt;strong&gt; inside bullets, e.g. &lt;strong&gt;Registered venture:&lt;/strong&gt; Must be legally registered.</div>
                    </div>

                    <div class="form-section-label">Required Documents</div>
                    <div class="form-group full">
                        <label class="form-label">Heading</label>
                        <input type="text" name="documents_heading" class="form-control" value="Required Documents">
                    </div>
                    <div class="form-group full">
                        <label class="form-label">Description</label>
                        <textarea name="required_documents" class="form-control" placeholder="<p>Prepare the following documents...</p>"></textarea>
                    </div>

                    <div class="form-section-label">Guide</div>
                    <div class="form-group full">
                        <label class="form-label" for="guide_heading">Heading</label>
                        <input type="text" id="guide_heading" name="guide_heading" class="form-control" maxlength="255" value="Application Guide">
                    </div>
                    <div class="form-group full">
                        <label class="form-label" for="guide_url">Guide Link</label>
                        <input type="text" id="guide_url" name="guide_url" class="form-control" pattern="\s*(https?://.+|[^\s:]+\.[^\s]+|<iframe.+)" title="Enter a full web address starting with https://, or paste an iframe embed code" placeholder="https://...">
                        <div class="form-hint">Shown inside the Details step of the application form, after Required Documents. Paste a link to a PDF, YouTube / Vimeo video, Google Doc, Slides or Drive file, Canva design or web page, or a full &lt;iframe&gt; embed code. Google files must be shared as &quot;Anyone with the link&quot;. Some websites do not allow embedding; applicants can always open the guide in a new tab.</div>
                    </div>

                    <div class="form-section-label">Dates &amp; Capacity</div>

                    <div class="form-group"><label class="form-label required">Start Date</label><input type="date" name="start_date" class="form-control" required></div>
                    <div class="form-group"><label class="form-label required">Application Deadline</label><input type="date" name="deadline" class="form-control" required></div>
                    <div class="form-group"><label class="form-label">Winner Announcement Date</label><input type="date" name="announcement_date" class="form-control"></div>
                    <div class="form-group"><label class="form-label">Maximum Applicants</label><input type="number" name="max_applicants" min="1" class="form-control"></div>
                    <div class="form-group"><label class="form-label">Available Slots</label><input type="number" name="available_slots" min="1" class="form-control"></div>
                    <div class="form-group"><label class="form-label">Minimum Team Size</label><input type="number" name="min_team_size" value="1" min="1" class="form-control"></div>
                    <div class="form-group"><label class="form-label">Maximum Team Size</label><input type="number" name="max_team_size" min="1" class="form-control"></div>

                    <div class="form-group full"><label class="form-label">Allowed Sectors</label><input type="text" name="sectors_allowed" class="form-control" placeholder="EdTech, FinTech, HealthTech"></div>
                    <div class="form-group full"><label class="form-check"><input type="checkbox" name="is_featured" value="1"> Mark as Featured Opportunity</label></div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" onclick="closeModal('createOpportunityModal')" class="btn btn-secondary"><i class="fas fa-times" aria-hidden="true"></i> Cancel</button>
                <button type="submit" name="save_draft" class="btn btn-warning"><i class="fas fa-save" aria-hidden="true"></i> Save as Draft</button>
                <button type="submit" name="publish" class="btn btn-primary"><i class="fas fa-check" aria-hidden="true"></i> Publish Now</button>
            </div>
        </form>
    </div>
</div>

<template id="contentSectionTemplate">
    <div class="content-row">
        <div class="content-row-head"><strong>Application Detail Section</strong><button type="button" class="btn btn-danger btn-sm" aria-label="Remove section" onclick="this.closest('.content-row').remove()"><i class="fas fa-trash" aria-hidden="true"></i></button></div>
        <div class="form-group"><label class="form-label">Heading</label><input type="text" data-field="heading" class="form-control" placeholder="e.g. About the Fellowship"></div>
        <div class="form-group">
            <label class="form-label">Description</label>
            <textarea data-field="description_html" class="form-control" placeholder="<p>Description with <strong>important text</strong>.</p>"></textarea>
        </div>
        <div><label class="form-label">Bullets</label><div class="bullet-list section-bullets"></div><button type="button" class="btn btn-secondary btn-sm ao-add-btn" onclick="addSectionBullet(this)"><i class="fas fa-plus" aria-hidden="true"></i> Add Bullet</button></div>
    </div>
</template>


<script>
let contentIndex = 0;
let eligibilityBulletIndex = 0;

function wrapHtml(id, before, after) {
    const field = document.getElementById(id);
    if (!field) return;
    const start = field.selectionStart ?? field.value.length;
    const end = field.selectionEnd ?? field.value.length;
    const selected = field.value.substring(start, end);
    field.setRangeText(before + selected + after, start, end, 'end');
    field.focus();
}

function renumberSections() {
    document.querySelectorAll('#contentSections .content-row').forEach((row, index) => {
        row.querySelectorAll('[data-field]').forEach(el => {
            el.name = `content_sections[${index}][${el.dataset.field}]`;
        });
        row.querySelectorAll('.section-bullets input').forEach((el, bIndex) => {
            el.name = `content_sections[${index}][bullets][${bIndex}]`;
        });
    });
}

function addContentSection() {
    const node = document.getElementById('contentSectionTemplate').content.cloneNode(true);
    document.getElementById('contentSections').appendChild(node);
    renumberSections();
}

function addSectionBullet(btn) {
    const list = btn.parentElement.querySelector('.section-bullets');
    const row = document.createElement('div');
    row.className = 'bullet-row';
    row.innerHTML = '<input type="text" class="form-control" placeholder="<strong>Label:</strong> bullet text"><button type="button" class="btn btn-danger btn-sm" aria-label="Remove bullet" onclick="this.parentElement.remove();renumberSections()"><i class="fas fa-trash" aria-hidden="true"></i></button>';
    list.appendChild(row);
    renumberSections();
}

function addEligibilityBullet() {
    const row = document.createElement('div');
    row.className = 'bullet-row';
    row.innerHTML = `<input type="text" name="eligibility_bullets[${eligibilityBulletIndex++}]" class="form-control" placeholder="<strong>Requirement:</strong> Details"><button type="button" class="btn btn-danger btn-sm" aria-label="Remove bullet" onclick="this.parentElement.remove()"><i class="fas fa-trash" aria-hidden="true"></i></button>`;
    document.getElementById('eligibilityBullets').appendChild(row);
}

function publishOpportunity(id){if(confirm('Publish this opportunity?')) location.href='includes/opportunity-process.php?action=publish&id='+id + '&csrf_token=<?= h(csrf_token()) ?>'}
function closeOpportunity(id){if(confirm('Close this opportunity?')) location.href='includes/opportunity-process.php?action=close&id='+id + '&csrf_token=<?= h(csrf_token()) ?>'}

addContentSection();
addEligibilityBullet();

// Expand / collapse all opportunities; a #opp-ID link opens that one.
document.querySelectorAll('[data-ao-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var open = btn.getAttribute('data-ao-toggle') === 'open';
        document.querySelectorAll('.ao-item').forEach(function (d) { d.open = open; });
    });
});
if (location.hash.indexOf('#opp-') === 0) {
    var target = document.querySelector(location.hash);
    if (target) { target.open = true; target.scrollIntoView({ block: 'center' }); }
}
</script>

<?php include 'includes/footer.php'; ?>
