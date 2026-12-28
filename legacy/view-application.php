<?php
declare(strict_types=1);

ob_start();

$page_title = 'Application Details';
require_once 'includes/header.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/application-statuses.php';
check_role(IMS_STAFF_ROLES); // was IMS_ALL_ROLES: applicants/members could read any application by id


/*
|--------------------------------------------------------------------------
| HELPERS
|--------------------------------------------------------------------------
*/
if (!function_exists('h')) {
    function h(mixed $value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

function va_timestamp(mixed $value): ?int
{
    if ($value === null || trim((string)$value) === '') {
        return null;
    }

    $ts = strtotime((string)$value);

    return $ts === false ? null : $ts;
}

function va_date(
    mixed $value,
    string $format = 'd M Y',
    string $fallback = 'Not recorded'
): string {
    $ts = va_timestamp($value);

    return $ts === null ? $fallback : date($format, $ts);
}

function va_json_array(mixed $value): array
{
    if (is_array($value)) {
        return $value;
    }

    if ($value === null || trim((string)$value) === '') {
        return [];
    }

    $decoded = json_decode((string)$value, true);

    return is_array($decoded) ? $decoded : [];
}

function va_list(array $items): string
{
    $clean = [];

    foreach ($items as $item) {
        if (is_scalar($item) && trim((string)$item) !== '') {
            $clean[] = trim((string)$item);
        }
    }

    return implode(', ', $clean);
}

function va_status_badge(string $status): string
{
    return match ($status) {
        'Accepted', 'Approved', 'Selected' => 'badge-success',
        'Rejected' => 'badge-danger',
        'Shortlisted' => 'badge-warning',
        'Under Review' => 'badge-info',
        'Waitlisted' => 'badge-secondary',
        'Submitted' => 'badge-info',
        'Draft' => 'badge-secondary',
        'Withdrawn' => 'badge-secondary',
        default => 'badge-secondary',
    };
}

function va_status_icon(string $status): string
{
    return match ($status) {
        'Accepted', 'Approved', 'Selected' => 'check-circle',
        'Rejected' => 'times-circle',
        'Shortlisted' => 'star',
        'Under Review' => 'search',
        'Waitlisted' => 'hourglass-half',
        'Submitted' => 'paper-plane',
        'Draft' => 'edit',
        'Withdrawn' => 'undo',
        default => 'file-alt',
    };
}

/*
|--------------------------------------------------------------------------
| APPLICATION ID
|--------------------------------------------------------------------------
*/
$application_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;

if ($application_id < 1) {
    $_SESSION['error'] = 'Invalid application ID.';
    header('Location: application-opportunities');
    exit;
}

/*
|--------------------------------------------------------------------------
| LOAD APPLICATION
|--------------------------------------------------------------------------
*/
$sql = "
    SELECT
        a.*,
        o.opportunity_title,
        o.opportunity_type,
        o.deadline,
        o.start_date,
        o.description AS opportunity_description,
        o.eligibility_criteria,
        o.required_documents,
        o.sectors_allowed,
        o.available_slots,
        o.is_featured,
        u.full_name AS applicant_name,
        u.email AS account_email,
        COALESCE(agg.review_count, 0) AS review_count,
        COALESCE(agg.avg_score, 0) AS avg_score
    FROM applications a
    LEFT JOIN application_opportunities o
        ON a.opportunity_id = o.opportunity_id
    LEFT JOIN users u
        ON a.submitted_by = u.user_id
    LEFT JOIN (
        SELECT
            application_id,
            COUNT(*) AS review_count,
            ROUND(AVG(overall_score), 1) AS avg_score
        FROM application_reviews
        GROUP BY application_id
    ) agg
        ON agg.application_id = a.application_id
    WHERE a.application_id = ?
    LIMIT 1
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    error_log('view-application prepare failed: ' . $conn->error);
    $_SESSION['error'] = 'Unable to load this application.';
    header('Location: application-opportunities');
    exit;
}

$stmt->bind_param('i', $application_id);
$stmt->execute();

$result = $stmt->get_result();
$app = $result ? $result->fetch_assoc() : null;

$stmt->close();

if (!$app) {
    $_SESSION['error'] = 'Application not found.';
    header('Location: application-opportunities');
    exit;
}

$reference = !empty($app['reference_number'])
    ? (string)$app['reference_number']
    : 'APP-' . str_pad((string)$application_id, 6, '0', STR_PAD_LEFT);

/*
|--------------------------------------------------------------------------
| REVIEWS
|--------------------------------------------------------------------------
*/
$reviews = [];

$stmt = $conn->prepare("
    SELECT
        r.*,
        u.full_name AS reviewer_name
    FROM application_reviews r
    LEFT JOIN users u
        ON r.reviewer_id = u.user_id
    WHERE r.application_id = ?
    ORDER BY r.created_at DESC
");

if ($stmt) {
    $stmt->bind_param('i', $application_id);
    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $reviews[] = $row;
    }

    $stmt->close();
}

/*
|--------------------------------------------------------------------------
| STATUS HISTORY
|--------------------------------------------------------------------------
*/
$status_history = [];

$stmt = $conn->prepare("
    SELECT
        h.*,
        u.full_name AS changed_by_name
    FROM application_status_history h
    LEFT JOIN users u
        ON h.changed_by = u.user_id
    WHERE h.application_id = ?
    ORDER BY h.changed_at DESC
");

if ($stmt) {
    $stmt->bind_param('i', $application_id);
    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $status_history[] = $row;
    }

    $stmt->close();
}

/*
|--------------------------------------------------------------------------
| NEW APPLICATION DATA
|--------------------------------------------------------------------------
*/
$sector_focus = va_json_array($app['sector_focus'] ?? null);
$heard_about = va_json_array($app['heard_about'] ?? null);
$regions_served = va_json_array($app['regions_served'] ?? null);
$revenue_models = va_json_array($app['revenue_models'] ?? null);
$data_uses = va_json_array($app['data_uses'] ?? null);
$founders = va_json_array($app['founders'] ?? null);
$other_team_members = va_json_array($app['other_team_members'] ?? null);
$incubation_programmes = va_json_array($app['incubation_programmes'] ?? null);
$external_funding_details = va_json_array($app['external_funding_details'] ?? null);

// Standard spelling: the database may hold 'shortlisted', 'under review', ...
$status = app_status_canonical((string)($app['status'] ?? 'Draft')) ?: 'Draft';
$badgeClass = va_status_badge($status);
$statusIcon = va_status_icon($status);

$reviewCount = (int)($app['review_count'] ?? 0);
$avgScore = (float)($app['avg_score'] ?? 0);

$doc_fields = [
    'legal_docs_path' => ['Legal / Registration Documents', 'fa-file-alt', 'doc'],
    'safeguarding_policy_path' => ['Safeguarding Policy', 'fa-shield-alt', 'doc'],
    'business_plan_path' => ['Business Plan', 'fa-file-pdf', 'pdf'],
    'pitch_deck_path' => ['Pitch Deck', 'fa-file-powerpoint', 'pptx'],
    'financial_projections_path' => ['Financial Projections', 'fa-file-excel', 'xls'],
    'registration_certificate_path' => ['Registration Certificate', 'fa-file-alt', 'doc'],
    'other_documents_path' => ['Other Documents', 'fa-file', 'doc'],
];

// Demo videos / extra files uploaded with the application (application_attachments).
require_once __DIR__ . '/includes/application-uploads.php';
foreach (app_attachments_for($conn, (int)$application_id) as $attachmentIndex => $attachment) {
    $attachmentKey = '__attachment_' . $attachmentIndex;
    $app[$attachmentKey] = $attachment['file_path'];
    $doc_fields[$attachmentKey] = [
        $attachment['document_type'] . ': ' . $attachment['document_name'],
        app_upload_icon($attachment['document_name']),
        'doc',
    ];
}

// Responses made with an opportunity's own form (apply-form.php).
require_once __DIR__ . '/includes/application-forms.php';
$formSnapshot = null;
if (!empty($app['form_answers'])) {
    $decodedForm = json_decode((string)$app['form_answers'], true);
    if (is_array($decodedForm) && is_array($decodedForm['answers'] ?? null)) {
        $formSnapshot = $decodedForm;
    }
}
$isFormApp = $formSnapshot !== null;

$hasDocuments = false;

foreach ($doc_fields as $field => $meta) {
    if (!empty($app[$field])) {
        $hasDocuments = true;
        break;
    }
}

/*
|--------------------------------------------------------------------------
| REVIEW ACTION AVAILABILITY
|--------------------------------------------------------------------------
*/
$reviewableStatuses = APP_STATUSES_UNDECIDED;
$canReview    = in_array($status, $reviewableStatuses, true);
$canShortlist = app_status_can('shortlist', (string)$status);
$canWaitlist  = app_status_can('waitlist', (string)$status);
$canSelect    = app_status_can('accept', (string)$status);   // "Accept" button
$canReject    = app_status_can('reject', (string)$status);

// Skip / Next: move on without changing anything on this application.
$va_next_id = 0;
$va_opp_id = (int)($app['opportunity_id'] ?? 0);
if ($va_opp_id > 0) {
    $va_next = $conn->prepare("SELECT application_id FROM applications
        WHERE opportunity_id = ? AND application_id > ? AND status <> 'Draft'
        ORDER BY application_id ASC LIMIT 1");
    if ($va_next) {
        $va_next->bind_param('ii', $va_opp_id, $application_id);
        $va_next->execute();
        $va_next_id = (int)($va_next->get_result()->fetch_assoc()['application_id'] ?? 0);
        $va_next->close();
    }
}

// Whether the applicant has been told this outcome (application-comms.php).
require_once __DIR__ . '/includes/application-comms.php';
$va_delivered = acg_delivered_statuses($conn, [$application_id])[$application_id] ?? null;
$va_internal_only = acg_is_decision_status((string)$status) && app_status_canonical((string)$va_delivered) !== (string)$status;

// Reviewers card: who is assigned, whether they reviewed, assign more.
require_once __DIR__ . '/includes/reviewer-pool.php';
$va_can_assign = ims_allowed('reviewers.manage', ['Administrator', 'MEAL Lead', 'Programs Lead', 'Program Director'], 'Manage reviewers, review types and assignments');
$va_assignable = in_array(strtolower(trim((string)$status)), ['submitted', 'under review', 'pending', 'shortlisted'], true);
$va_assignments = [];
$va_pool = [];
$va_review_types = [];
$va_cohort = 0;
try {
    $st = $conn->prepare("
        SELECT ra.assignment_id, ra.reviewer_id, ra.assigned_at, u.full_name, rt.name AS review_type,
               ab.full_name AS assigned_by_name,
               (SELECT MAX(ar.review_id) FROM application_reviews ar
                 WHERE ar.application_id = ra.application_id AND ar.reviewer_id = ra.reviewer_id) AS review_id
        FROM reviewer_assignments ra
        INNER JOIN users u ON u.user_id = ra.reviewer_id
        LEFT JOIN users ab ON ab.user_id = ra.assigned_by
        LEFT JOIN review_types rt ON rt.review_type_id = ra.review_type_id
        WHERE ra.application_id = ?
        ORDER BY ra.assigned_at ASC");
    if ($st) {
        $st->bind_param('i', $application_id);
        $st->execute();
        $va_assignments = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
    }
    if ($va_can_assign) {
        $assignedIds = array_map(static fn($r) => (int)$r['reviewer_id'], $va_assignments);
        foreach (ims_reviewer_pool_list($conn) as $r) {
            if (!empty($r['in_pool']) || ($r['role'] ?? '') === 'Reviewer') {
                $r['already'] = in_array((int)$r['user_id'], $assignedIds, true);
                $va_pool[] = $r;
            }
        }
        $res = $conn->query('SELECT review_type_id, name FROM review_types WHERE is_active = 1 ORDER BY sort_order ASC, name ASC');
        while ($res && ($row = $res->fetch_assoc())) {
            $va_review_types[] = $row;
        }
        $st = $conn->prepare('SELECT COALESCE(a.cohort_id, o.cohort_id, 0) AS c FROM applications a
            INNER JOIN application_opportunities o ON o.opportunity_id = a.opportunity_id WHERE a.application_id = ?');
        if ($st) {
            $st->bind_param('i', $application_id);
            $st->execute();
            $va_cohort = (int)($st->get_result()->fetch_assoc()['c'] ?? 0);
            $st->close();
        }
    }
} catch (Throwable $e) {
    error_log('[view-application] reviewers: ' . $e->getMessage());
}
?>

<style>
/* view-application.php: page-only layout. */
.va-hero-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 14px; }
.va-hero-meta i { margin-right: 4px; }
.va-status-bar { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.va-status-actions { margin-left: auto; display: flex; gap: 8px; flex-wrap: wrap; }
.va-badge-lg { font-size: var(--fs-sm); padding: 7px 16px; }
.va-badge-note { opacity: .72; font-weight: 600; text-transform: none; letter-spacing: 0; }
.va-tab-count { display: inline-flex; align-items: center; justify-content: center; min-width: 20px; height: 20px; padding: 0 6px; font-size: 10px; font-weight: 700; background: var(--ink-100); color: var(--ink-400); border-radius: var(--radius-pill); }
.tab-btn.active .va-tab-count { background: var(--brand-500); color: var(--ink-0); }
.va-head-actions { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.card-header h3 > i { color: var(--brand-500); }
.va-two-col { display: grid; grid-template-columns: minmax(0, 1fr) 320px; gap: 20px; align-items: start; }
.va-side-col { display: flex; flex-direction: column; gap: 20px; }
.va-detail-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(200px, 100%), 1fr)); gap: 12px; }
.va-detail-grid + * { margin-top: var(--space-5); }
.va-detail-item { background: var(--ink-50); border-radius: var(--radius-md); padding: 12px 14px; border-left: 3px solid var(--brand-400); }
.va-detail-item.full { grid-column: 1 / -1; }
.va-form-section { margin: 18px 0 8px; font-size: 13px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: var(--brand-600); }
.va-form-section:first-child { margin-top: 0; }
.va-form-item { padding: 12px 0; border-bottom: 1px solid var(--ink-100); }
.va-form-item:last-child { border-bottom: 0; }
.va-form-q { font-weight: 700; color: var(--ink-700); margin-bottom: 4px; }
.va-form-a { color: var(--ink-900); }
.apf-chip { display: inline-block; margin: 2px 6px 2px 0; padding: 3px 10px; border-radius: 999px; background: var(--ink-50); border: 1px solid var(--ink-100); font-size: 13px; }
.apf-answer-table th { text-align: left; padding: 2px 14px 2px 0; font-weight: 600; color: var(--ink-500); }
.va-detail-label { font-size: 10px; font-weight: 800; letter-spacing: .09em; text-transform: uppercase; color: var(--ink-300); margin-bottom: 4px; }
.va-detail-value { font-size: 13.5px; font-weight: 600; color: var(--ink-700); word-break: break-word; line-height: 1.5; }
.va-prose-block { margin-bottom: 20px; }
.va-prose-label { font-size: 11px; font-weight: 800; letter-spacing: .07em; text-transform: uppercase; color: var(--brand-600); margin-bottom: 6px; }
.va-prose { font-size: 13.5px; color: var(--ink-400); line-height: 1.8; white-space: pre-wrap; background: var(--ink-50); border-radius: var(--radius-md); padding: 14px 16px; margin: 0; }
.va-table-block { margin-bottom: var(--space-5); }
.va-doc-list { display: flex; flex-direction: column; gap: 10px; }
.va-doc-item { display: flex; align-items: center; justify-content: space-between; gap: 14px; background: var(--ink-50); border-radius: var(--radius-md); padding: 12px 15px; border: 1px solid var(--ink-100); }
.va-doc-left { display: flex; align-items: center; gap: 12px; min-width: 0; }
.va-doc-name { font-size: var(--fs-sm); font-weight: 700; color: var(--ink-700); }
.va-doc-file { font-size: 11px; margin-top: 2px; overflow-wrap: anywhere; }
.va-doc-icon { width: 40px; height: 40px; border-radius: var(--radius-sm); display: grid; place-items: center; font-size: 18px; flex-shrink: 0; }
.va-doc-icon.pdf { background: var(--red-bg); color: var(--red-fg); }
.va-doc-icon.pptx { background: var(--brand-50); color: var(--brand-700); }
.va-doc-icon.xls { background: var(--green-bg); color: var(--green-fg); }
.va-doc-icon.doc { background: var(--blue-bg); color: var(--blue-fg); }
.va-timeline { position: relative; padding-left: 28px; }
.va-timeline::before { content: ''; position: absolute; left: 8px; top: 8px; bottom: 8px; width: 2px; background: var(--ink-100); }
.va-tl-item { position: relative; background: var(--ink-50); border-radius: var(--radius-md); padding: 12px 14px; margin-bottom: 10px; }
.va-tl-item::before { content: ''; position: absolute; left: -22px; top: 15px; width: 12px; height: 12px; border-radius: 50%; background: var(--brand-500); border: 3px solid var(--surface-card); box-shadow: 0 0 0 2px var(--brand-400); }
.va-tl-row { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; }
.va-tl-badges { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
.va-tl-arrow { font-size: 10px; color: var(--ink-300); }
.va-tl-by { font-size: 11.5px; margin-top: 4px; }
.va-tl-comment { font-size: var(--fs-sm); color: var(--ink-400); margin-top: 6px; }
.va-tl-date { font-size: 11px; }
.va-quick-actions { display: flex; flex-direction: column; gap: 8px; }

/* Expandable list card grids */
.va-card-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; align-items: start; }
.va-list-card { min-width: 0; background: var(--surface-card); border: 1px solid var(--ink-100); border-radius: var(--radius-lg); overflow: hidden; box-shadow: var(--shadow-sm); align-self: start; }
.va-list-card:hover { border-color: var(--brand-200); }
.va-list-card.open { grid-column: span 2; }
.va-list-head { width: 100%; appearance: none; border: 0; background: var(--surface-card); padding: 13px 14px; display: flex; align-items: center; justify-content: space-between; gap: 10px; text-align: left; cursor: pointer; font: inherit; }
.va-list-head:hover { background: var(--ink-50); }
.va-list-head-main { min-width: 0; }
.va-list-title { min-width: 0; display: flex; align-items: center; gap: 8px; color: var(--ink-700); font-size: 12.5px; font-weight: 800; line-height: 1.35; }
.va-list-title i { color: var(--brand-500); width: 18px; text-align: center; flex-shrink: 0; }
.va-list-chevron { color: var(--ink-300); font-size: 11px; flex-shrink: 0; transition: transform .2s ease; }
.va-list-card.open .va-list-chevron { transform: rotate(180deg); }
.va-list-body { display: none; padding: 12px 14px 14px; border-top: 1px solid var(--ink-100); }
.va-list-card.open .va-list-body { display: block; }
.va-list-text { margin: 0; color: var(--ink-400); font-size: var(--fs-sm); line-height: 1.75; white-space: pre-wrap; overflow-wrap: anywhere; }
.va-list-meta { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; margin-top: 7px; }
.va-list-section { margin-top: 14px; }
.va-list-section + .va-list-section { margin-top: 12px; }
.va-reviewer-small { display: block; color: var(--ink-700); font-size: 12.5px; font-weight: 800; }
.va-reviewer-small i { color: var(--brand-500); margin-right: 5px; }
.va-review-date-small { display: block; margin-top: 3px; color: var(--ink-300); font-size: 10.5px; }
.va-mini-score-list { display: flex; flex-direction: column; gap: 9px; }
.va-mini-score-row { display: flex; align-items: center; gap: 8px; font-size: 11.5px; }
.va-mini-score-label { width: 115px; flex-shrink: 0; color: var(--ink-400); font-weight: 600; }
.va-mini-score-track { flex: 1; height: 7px; background: var(--ink-100); border-radius: var(--radius-pill); overflow: hidden; }
.va-mini-score-fill { height: 100%; border-radius: var(--radius-pill); background: var(--brand-500); }
.va-mini-score-value { width: 42px; flex-shrink: 0; text-align: right; color: var(--ink-700); font-size: 11px; font-weight: 800; }

/* Modals */
.va-modal-md { max-width: 680px; }
.va-modal-sm { max-width: 500px; }
.modal-head h3 > i { color: var(--brand-500); }
.modal-head h3 > i.va-icon-danger { color: var(--red-fg); }

@media (max-width: 1200px) {
    .va-card-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .va-list-card.open { grid-column: span 2; }
}
@media (max-width: 1024px) {
    .va-two-col { grid-template-columns: 1fr; }
}
@media (max-width: 640px) {
    .va-card-grid { grid-template-columns: 1fr; }
    .va-list-card.open { grid-column: span 1; }
    .va-mini-score-label { width: 95px; }
    .va-detail-grid { grid-template-columns: 1fr; }
    .va-status-actions { margin-left: 0; }
    .va-doc-item { flex-wrap: wrap; }
}
</style>

<div class="page-stack">

<!-- Hero -->
<div class="page-hero">
    <div>
        <h1><i class="fas fa-file-alt" aria-hidden="true"></i> <?= h(($app['startup_name'] ?? '') !== '' ? $app['startup_name'] : 'Unnamed Venture') ?></h1>

        <p class="va-hero-meta">
            <span><?= h($app['opportunity_type'] ?? 'Application') ?></span>

            <span><i class="fas fa-hashtag" aria-hidden="true"></i><?= h($reference) ?></span>

            <?php if (!empty($app['opportunity_title'])): ?>
                <span><i class="fas fa-tag" aria-hidden="true"></i><?= h($app['opportunity_title']) ?></span>
            <?php endif; ?>

            <?php if (!empty($app['applicant_name'])): ?>
                <span><i class="fas fa-user" aria-hidden="true"></i><?= h($app['applicant_name']) ?></span>
            <?php endif; ?>

            <span>
                <i class="fas fa-calendar" aria-hidden="true"></i><?= $status === 'Draft' ? 'Last saved' : 'Submitted' ?>
                <?= h(
                    va_date(
                        $app['submitted_at']
                        ?? $app['last_saved_at']
                        ?? $app['created_at']
                        ?? null
                    )
                ) ?>
            </span>
        </p>
    </div>

    <div class="hero-actions">
        <a
            href="manage-applications?opportunity_id=<?= (int)($app['opportunity_id'] ?? 0) ?>"
            class="btn"
        >
            <i class="fas fa-arrow-left" aria-hidden="true"></i> Back
        </a>

        <?php if ($status !== 'Draft' && apf_can_edit_applications()): ?>
            <a href="edit-application?id=<?= $application_id ?>" class="btn">
                <i class="fas fa-pen" aria-hidden="true"></i> Edit details
            </a>
        <?php endif; ?>

        <?php $contactEmail = trim((string)($app['email'] ?? $app['account_email'] ?? '')); ?>
        <?php if ($contactEmail !== ''): ?>
            <a href="mailto:<?= h($contactEmail) ?>" class="btn">
                <i class="fas fa-envelope" aria-hidden="true"></i> Email
            </a>
        <?php endif; ?>

        <button type="button" onclick="window.print()" class="btn">
            <i class="fas fa-print" aria-hidden="true"></i> Print
        </button>
    </div>
</div>

<!-- Stats -->
<?php
    $va_waiting = count(array_filter($va_assignments, static fn($a) => empty($a['review_id'])));
    $va_since = $app['submitted_at'] ?? null;
    $va_days = $va_since ? max(0, (int)floor((time() - strtotime((string)$va_since)) / 86400)) : null;
    $va_open_reviews = "document.querySelector('.va-tab-btn[data-tab=\\'reviews\\']').click(); document.querySelector('.detail-tabs').scrollIntoView({behavior:'smooth'});";
?>
<div class="stats-grid reports-stats">
    <div class="stat-card" data-stat-filter="none">
        <div class="stat-icon <?= $va_internal_only ? 'bg-slate' : 'bg-primary' ?>"><i class="fas fa-<?= h($statusIcon) ?>" aria-hidden="true"></i></div>
        <div class="stat-info">
            <span class="stat-label">Status</span>
            <span class="stat-value" style="font-size:1.15rem"><?= h(ucwords(strtolower((string)$status))) ?></span>
            <?php if ($va_internal_only): ?>
                <span class="stat-sub" title="Internal recommendation. The applicant sees: <?= h(acg_public_status((string)$status, $va_delivered)) ?>"><i class="fas fa-lock" aria-hidden="true"></i> Internal, not communicated</span>
            <?php elseif ($va_delivered !== null): ?>
                <span class="stat-sub">Communicated to the applicant</span>
            <?php endif; ?>
        </div>
    </div>
    <div class="stat-card" data-stat-filter="none" onclick="<?= h($va_open_reviews) ?>">
        <div class="stat-icon bg-green"><i class="fas fa-chart-line" aria-hidden="true"></i></div>
        <div class="stat-info">
            <span class="stat-label">Average score</span>
            <span class="stat-value"><?= $reviewCount > 0 ? number_format($avgScore, 1) : '-' ?></span>
            <span class="stat-sub">out of 100</span>
        </div>
    </div>
    <div class="stat-card" data-stat-filter="none" onclick="<?= h($va_open_reviews) ?>">
        <div class="stat-icon bg-purple"><i class="fas fa-star" aria-hidden="true"></i></div>
        <div class="stat-info">
            <span class="stat-label">Reviews</span>
            <span class="stat-value"><?= (int)$reviewCount ?></span>
            <span class="stat-sub"><?= count($va_assignments) ?> reviewer<?= count($va_assignments) === 1 ? '' : 's' ?> assigned</span>
        </div>
    </div>
    <div class="stat-card" data-stat-filter="none" onclick="<?= h($va_open_reviews) ?>">
        <div class="stat-icon <?= $va_waiting ? 'bg-amber' : 'bg-teal' ?>"><i class="fas fa-hourglass-half" aria-hidden="true"></i></div>
        <div class="stat-info">
            <span class="stat-label">Reviews waiting</span>
            <span class="stat-value"><?= (int)$va_waiting ?></span>
        </div>
    </div>
    <div class="stat-card" data-stat-filter="none">
        <div class="stat-icon bg-blue"><i class="fas fa-calendar" aria-hidden="true"></i></div>
        <div class="stat-info">
            <span class="stat-label">Days since submitted</span>
            <span class="stat-value"><?= $va_days === null ? '-' : (int)$va_days ?></span>
        </div>
    </div>
</div>

<!-- Actions -->
<?php if ($va_next_id > 0 || $canReview || $canShortlist || $canWaitlist || $canSelect || $canReject): ?>
<div class="card">
    <div class="card-body va-status-bar">
        <div class="va-status-actions">
            <?php if ($va_next_id > 0): ?>
                <a href="view-application?id=<?= $va_next_id ?>" class="btn btn-secondary btn-sm" title="Go to the next application without changing this one">
                    <i class="fas fa-forward" aria-hidden="true"></i> Skip / Next
                </a>
            <?php endif; ?>
            <?php if ($canReview): ?>
                <button type="button" onclick="openModal('reviewModal')" class="btn btn-primary btn-sm">
                    <i class="fas fa-star" aria-hidden="true"></i> Add Review
                </button>
            <?php endif; ?>

            <div data-row-menu><?php if ($canShortlist): ?>
                <button type="button" onclick="changeStatus('Shortlisted')" class="btn btn-warning btn-sm">
                    <i class="fas fa-star" aria-hidden="true"></i> Shortlist
                </button>
            <?php endif; ?>

            <?php if ($canWaitlist): ?>
                <button type="button" onclick="changeStatus('Waitlisted')" class="btn btn-secondary btn-sm">
                    <i class="fas fa-hourglass-half" aria-hidden="true"></i> Waitlist
                </button>
            <?php endif; ?>

            <?php if ($canSelect): ?>
                <button type="button" onclick="changeStatus('Accepted')" class="btn btn-success btn-sm">
                    <i class="fas fa-check-circle" aria-hidden="true"></i> Accept
                </button>
            <?php endif; ?>

            <?php if ($canReject): ?>
                <button type="button" onclick="openModal('rejectModal')" class="btn btn-danger btn-sm" title="Internal recommendation only: the applicant is not notified">
                    <i class="fas fa-times-circle" aria-hidden="true"></i> Not recommended
                </button>
            <?php endif; ?></div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Tabs -->
<div class="detail-tabs">
<div class="tab-nav">
    <?php if ($isFormApp): ?>
    <button type="button" class="tab-btn va-tab-btn active" data-tab="responses"><i class="fas fa-list-check" aria-hidden="true"></i> Form Responses <span class="va-tab-count"><?= count($formSnapshot['answers']) ?></span></button>
    <button type="button" class="tab-btn va-tab-btn" data-tab="venture"><i class="fas fa-address-book" aria-hidden="true"></i> Overview</button>
    <?php else: ?>
    <button type="button" class="tab-btn va-tab-btn active" data-tab="venture"><i class="fas fa-rocket" aria-hidden="true"></i> Venture</button>
    <button type="button" class="tab-btn va-tab-btn" data-tab="team"><i class="fas fa-users" aria-hidden="true"></i> Team</button>
    <button type="button" class="tab-btn va-tab-btn" data-tab="solution"><i class="fas fa-lightbulb" aria-hidden="true"></i> Problem & Solution</button>
    <button type="button" class="tab-btn va-tab-btn" data-tab="traction"><i class="fas fa-chart-line" aria-hidden="true"></i> Traction</button>
    <button type="button" class="tab-btn va-tab-btn" data-tab="business"><i class="fas fa-briefcase" aria-hidden="true"></i> Business & Funding</button>
    <button type="button" class="tab-btn va-tab-btn" data-tab="safeguarding"><i class="fas fa-shield-alt" aria-hidden="true"></i> Safeguarding</button>
    <button type="button" class="tab-btn va-tab-btn" data-tab="mel"><i class="fas fa-chart-bar" aria-hidden="true"></i> MEL</button>
    <?php endif; ?>

    <?php if ($hasDocuments): ?>
        <button type="button" class="tab-btn va-tab-btn" data-tab="documents"><i class="fas fa-paperclip" aria-hidden="true"></i> Documents</button>
    <?php endif; ?>

    <button type="button" class="tab-btn va-tab-btn" data-tab="reviews">
        <i class="fas fa-star" aria-hidden="true"></i> Reviews
        <span class="va-tab-count"><?= $reviewCount ?></span>
    </button>

    <button type="button" class="tab-btn va-tab-btn" data-tab="history">
        <i class="fas fa-history" aria-hidden="true"></i> History
        <span class="va-tab-count"><?= count($status_history) ?></span>
    </button>
</div>
</div>

<?php if ($isFormApp): ?>
<!-- Own-form responses -->
<div class="tab-panel va-tab-panel active" id="tab-responses">
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-list-check" aria-hidden="true"></i> <?= h($formSnapshot['form_title'] ?? 'Form Responses') ?></h3>
        </div>
        <div class="card-body">
            <?php if (!$formSnapshot['answers']): ?>
                <p class="text-muted">No answers were recorded.</p>
            <?php endif; ?>
            <?php $lastSection = null; foreach ($formSnapshot['answers'] as $item): if (!is_array($item)) continue; ?>
                <?php if (($item['section'] ?? '') !== '' && $item['section'] !== $lastSection): $lastSection = $item['section']; ?>
                    <div class="va-form-section"><?= h($item['section']) ?></div>
                <?php endif; ?>
                <div class="va-form-item">
                    <div class="va-form-q"><?= h($item['label'] ?? '') ?></div>
                    <div class="va-form-a"><?= apf_answer_html($item) ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Venture -->
<div class="tab-panel va-tab-panel<?= $isFormApp ? '' : ' active' ?>" id="tab-venture">
    <div class="va-two-col">
        <div class="card">
            <div class="card-header">
                <h3><i class="fas fa-rocket" aria-hidden="true"></i> Venture Information</h3>
            </div>

            <div class="card-body">
                <div class="va-detail-grid">
                    <?php foreach ([
                        'startup_name' => 'Startup Name',
                        'business_stage' => 'Business Stage',
                        'has_physical_location' => 'Physical Location',
                        'district' => 'District',
                        'city_town' => 'City / Town',
                        'founded_month' => 'Founded',
                        'formally_registered' => 'Formally Registered',
                        'legal_status' => 'Legal Status',
                        'registration_authority' => 'Registration Authority',
                        'website' => 'Website',
                        'incubation_participated' => 'Incubation Participated',
                    ] as $field => $label):
                        $value = $app[$field] ?? null;
                        if ($value === null || trim((string)$value) === '') continue;
                    ?>
                        <div class="va-detail-item">
                            <div class="va-detail-label"><?= h($label) ?></div>
                            <div class="va-detail-value"><?= h($value) ?></div>
                        </div>
                    <?php endforeach; ?>

                    <?php if (!empty($app['physical_address'])): ?>
                        <div class="va-detail-item full">
                            <div class="va-detail-label">Physical Address</div>
                            <div class="va-detail-value"><?= nl2br(h($app['physical_address'])) ?></div>
                        </div>
                    <?php endif; ?>

                    <?php if ($sector_focus): ?>
                        <div class="va-detail-item full">
                            <div class="va-detail-label">Sector Focus</div>
                            <div class="va-detail-value"><?= h(va_list($sector_focus)) ?></div>
                        </div>
                    <?php elseif (!empty($app['sector'])): ?>
                        <div class="va-detail-item full">
                            <div class="va-detail-label">Sector</div>
                            <div class="va-detail-value"><?= h($app['sector']) ?></div>
                        </div>
                    <?php endif; ?>

                    <?php if ($heard_about): ?>
                        <div class="va-detail-item full">
                            <div class="va-detail-label">How They Heard About the Opportunity</div>
                            <div class="va-detail-value"><?= h(va_list($heard_about)) ?></div>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($incubation_programmes): ?>
                    <div>
                        <div class="va-prose-label">Incubation / Accelerator Programmes</div>
                        <div class="table-responsive">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>Programme</th>
                                        <th>Organisation</th>
                                        <th>Year</th>
                                        <th>Outcomes</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($incubation_programmes as $row): ?>
                                    <tr>
                                        <td><?= h($row['programme'] ?? '-') ?></td>
                                        <td><?= h($row['organisation'] ?? '-') ?></td>
                                        <td><?= h($row['year'] ?? '-') ?></td>
                                        <td><?= h($row['outcomes'] ?? '-') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="va-side-col">
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-address-book" aria-hidden="true"></i> Applicant Contact</h3>
                </div>

                <div class="card-body">
                    <div class="va-detail-grid">
                        <?php foreach ([
                            'contact_person' => 'Contact Person',
                            'email' => 'Email',
                            'phone' => 'Phone',
                            'contact_gender' => 'Gender',
                        ] as $field => $label):
                            $value = $app[$field] ?? null;
                            if ($value === null || trim((string)$value) === '') continue;
                        ?>
                            <div class="va-detail-item">
                                <div class="va-detail-label"><?= h($label) ?></div>
                                <div class="va-detail-value"><?= h($value) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <?php if ($canReview || $canShortlist || $canWaitlist || $canSelect || $canReject): ?>
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-bolt" aria-hidden="true"></i> Quick Actions</h3>
                    </div>

                    <div class="card-body">
                        <div class="va-quick-actions">
                            <?php if ($canReview): ?>
                                <button type="button" onclick="openModal('reviewModal')" class="btn btn-primary">
                                    <i class="fas fa-star" aria-hidden="true"></i> Add Review
                                </button>
                            <?php endif; ?>

                            <div data-row-menu><?php if ($canShortlist): ?>
                                <button type="button" onclick="changeStatus('Shortlisted')" class="btn btn-warning">
                                    <i class="fas fa-star" aria-hidden="true"></i> Shortlist
                                </button>
                            <?php endif; ?>

                            <?php if ($canWaitlist): ?>
                                <button type="button" onclick="changeStatus('Waitlisted')" class="btn btn-secondary">
                                    <i class="fas fa-hourglass-half" aria-hidden="true"></i> Waitlist
                                </button>
                            <?php endif; ?>

                            <?php if ($canSelect): ?>
                                <button type="button" onclick="changeStatus('Accepted')" class="btn btn-success">
                                    <i class="fas fa-check-circle" aria-hidden="true"></i> Accept
                                </button>
                            <?php endif; ?>

                            <?php if ($canReject): ?>
                                <button type="button" onclick="openModal('rejectModal')" class="btn btn-danger" title="Internal recommendation only: the applicant is not notified">
                                    <i class="fas fa-times-circle" aria-hidden="true"></i> Not recommended
                                </button>
                            <?php endif; ?></div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <!--<?php if ($reviewCount > 0): ?>
                <div class="opp-panel">
                    <div class="opp-panel-head">
                        <h3><i class="fas fa-chart-bar" style="color:var(--brand-500);"></i> Score Summary</h3>
                    </div>

                    <div class="opp-panel-body" style="text-align:center;">
                        <div style="font-size:48px;font-weight:800;color:var(--green-fg);line-height:1;">
                            <?= number_format($avgScore, 1) ?>
                        </div>
                        <div style="font-size:11px;color:var(--ink-300);margin-top:5px;text-transform:uppercase;font-weight:700;">
                            Average score / 100
                        </div>
                        <div style="font-size:12px;color:var(--ink-300);margin-top:8px;">
                            <?= $reviewCount ?> review<?= $reviewCount === 1 ? '' : 's' ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?> -->
        </div>
    </div>
</div>

<!-- Team -->
<div class="tab-panel va-tab-panel" id="tab-team">
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-users" aria-hidden="true"></i> Team Information</h3>
        </div>

        <div class="card-body">
            <div class="va-detail-grid">
                <?php foreach ([
                    'full_time_staff' => 'Full-Time Staff',
                    'part_time_staff' => 'Part-Time Staff',
                    'team_positioning' => 'Team Positioning',
                ] as $field => $label):
                    $value = $app[$field] ?? null;
                    if ($value === null || trim((string)$value) === '') continue;
                ?>
                    <div class="va-detail-item <?= $field === 'team_positioning' ? 'full' : '' ?>">
                        <div class="va-detail-label"><?= h($label) ?></div>
                        <div class="va-detail-value"><?= h($value) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php if ($founders): ?>
                <div class="va-table-block">
                <div class="va-prose-label">Founders</div>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Role</th>
                                <th>Age</th>
                                <th>Gender</th>
                                <th>Shareholding</th>
                                <th>Full Time</th>
                                <th>PWD</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($founders as $row): ?>
                            <tr>
                                <td><?= h($row['name'] ?? '-') ?></td>
                                <td><?= h($row['role'] ?? '-') ?></td>
                                <td><?= h($row['age'] ?? '-') ?></td>
                                <td><?= h($row['gender'] ?? '-') ?></td>
                                <td><?= h($row['shareholding'] ?? '-') ?></td>
                                <td><?= h($row['full_time'] ?? '-') ?></td>
                                <td><?= h($row['pwd_status'] ?? '-') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                </div>
            <?php endif; ?>

            <?php if ($other_team_members): ?>
                <div class="va-prose-label">Other Team Members</div>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Role</th>
                                <th>Age</th>
                                <th>Gender</th>
                                <th>PWD</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($other_team_members as $row): ?>
                            <tr>
                                <td><?= h($row['name'] ?? '-') ?></td>
                                <td><?= h($row['role'] ?? '-') ?></td>
                                <td><?= h($row['age'] ?? '-') ?></td>
                                <td><?= h($row['gender'] ?? '-') ?></td>
                                <td><?= h($row['pwd_status'] ?? '-') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if (!$founders && !$other_team_members): ?>
                <div class="empty-state">
                    <i class="fas fa-users" aria-hidden="true"></i>
                    <p>No team details were provided.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Problem & Solution -->
<div class="tab-panel va-tab-panel" id="tab-solution">
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-lightbulb" aria-hidden="true"></i> Problem &amp; Solution</h3>
            <span class="cell-muted">click to expand</span>
        </div>

        <div class="card-body">
            <?php
            $solutionCards = [];

            foreach ([
                'problem_solution' => ['Problem & Solution', 'fa-lightbulb'],
                'problem_statement' => ['Problem Statement', 'fa-exclamation-circle'],
                'affected_population' => ['Affected Population', 'fa-users'],
                'problem_evidence' => ['Problem Evidence', 'fa-clipboard-check'],
                'solution_description' => ['Solution Description', 'fa-puzzle-piece'],
                'uniqueness' => ['Uniqueness', 'fa-fingerprint'],
                'theory_of_change' => ['Theory of Change', 'fa-project-diagram'],
                'primary_users' => ['Primary Users', 'fa-user-group'],
                'solution_languages' => ['Solution Languages', 'fa-language'],
                'platforms_devices' => ['Platforms / Devices', 'fa-mobile-screen'],
                'works_offline' => ['Works Offline', 'fa-wifi'],
                'refugee_settlements_specify' => ['Refugee Settlements', 'fa-location-dot'],
                'regions_other' => ['Other Regions', 'fa-map'],
                'demo_link' => ['Demo Link', 'fa-link'],
                'video_link' => ['Video Link', 'fa-video'],
            ] as $field => [$label, $icon]) {
                if (!empty($app[$field])) {
                    $solutionCards[] = [
                        'label' => $label,
                        'icon' => $icon,
                        'value' => (string)$app[$field],
                    ];
                }
            }

            if ($regions_served) {
                $solutionCards[] = [
                    'label' => 'Regions Served',
                    'icon' => 'fa-map-location-dot',
                    'value' => va_list($regions_served),
                ];
            }
            ?>

            <?php if ($solutionCards): ?>
                <div class="va-card-grid" data-expand-group="solution">
                    <?php foreach ($solutionCards as $card): ?>
                        <article class="va-list-card">
                            <button type="button" class="va-list-head" aria-expanded="false">
                                <span class="va-list-title">
                                    <i class="fas <?= h($card['icon']) ?>" aria-hidden="true"></i>
                                    <?= h($card['label']) ?>
                                </span>
                                <i class="fas fa-chevron-down va-list-chevron" aria-hidden="true"></i>
                            </button>

                            <div class="va-list-body">
                                <p class="va-list-text"><?= h($card['value']) ?></p>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <i class="fas fa-lightbulb" aria-hidden="true"></i>
                    <p>No problem and solution information was provided.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Traction -->
<div class="tab-panel va-tab-panel" id="tab-traction">
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-chart-line" aria-hidden="true"></i> Traction</h3>
        </div>

        <div class="card-body">
            <div class="va-detail-grid">
                <?php foreach ([
                    'total_users_reached' => 'Total Users Reached',
                    'total_learners' => 'Total Learners',
                    'active_learners' => 'Active Learners',
                    'paying_customers' => 'Paying Customers',
                    'partner_organisations' => 'Partner Organisations',
                    'revenue_last_12_months' => 'Revenue - Last 12 Months',
                    'customers' => 'Customers',
                    'growth_rate' => 'Growth Rate',
                ] as $field => $label):
                    $value = $app[$field] ?? null;
                    if ($value === null || trim((string)$value) === '') continue;
                ?>
                    <div class="va-detail-item">
                        <div class="va-detail-label"><?= h($label) ?></div>
                        <div class="va-detail-value"><?= h($value) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php if (!empty($app['other_traction_metrics'])): ?>
                <div class="va-prose-block">
                    <div class="va-prose-label">Other Traction Metrics</div>
                    <p class="va-prose"><?= h($app['other_traction_metrics']) ?></p>
                </div>
            <?php elseif (!empty($app['traction'])): ?>
                <div class="va-prose-block">
                    <div class="va-prose-label">Traction</div>
                    <p class="va-prose"><?= h($app['traction']) ?></p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Business & Funding -->
<div class="tab-panel va-tab-panel" id="tab-business">
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-briefcase" aria-hidden="true"></i> Business & Funding</h3>
        </div>

        <div class="card-body">
            <?php if ($revenue_models): ?>
                <div class="va-prose-block">
                    <div class="va-prose-label">Revenue Models</div>
                    <p class="va-prose"><?= h(va_list($revenue_models)) ?></p>
                </div>
            <?php endif; ?>

            <?php foreach ([
                'who_pays' => 'Who Pays',
                'revenue_model_other' => 'Other Revenue Model',
                'revenue_streams' => 'Revenue Streams',
                'raised_external_funding' => 'Raised External Funding',
                'fellowship_grant_use' => 'Planned Fellowship Grant Use',
                'fellowship_growth_value' => 'How the Fellowship Will Support Growth',
                'funding_use' => 'Funding Use',
            ] as $field => $label):
                if (empty($app[$field])) continue;
            ?>
                <div class="va-prose-block">
                    <div class="va-prose-label"><?= h($label) ?></div>
                    <p class="va-prose"><?= h($app[$field]) ?></p>
                </div>
            <?php endforeach; ?>

            <?php if ($external_funding_details): ?>
                <div class="va-prose-label">External Funding Details</div>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Funder</th>
                                <th>Type</th>
                                <th>Amount</th>
                                <th>Currency</th>
                                <th>Year</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($external_funding_details as $row): ?>
                            <tr>
                                <td><?= h($row['funder'] ?? '-') ?></td>
                                <td><?= h($row['type'] ?? '-') ?></td>
                                <td><?= h($row['amount'] ?? '-') ?></td>
                                <td><?= h($row['currency'] ?? '-') ?></td>
                                <td><?= h($row['year'] ?? '-') ?></td>
                                <td><?= h($row['status'] ?? '-') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Safeguarding -->
<div class="tab-panel va-tab-panel" id="tab-safeguarding">
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-shield-alt" aria-hidden="true"></i> Safeguarding & Inclusion</h3>
        </div>

        <div class="card-body">
            <?php
            $safeguardingFields = [
                'has_safeguarding_policy' => 'Has Safeguarding Policy',
                'safeguarding_measures' => 'Safeguarding Measures',
                'has_reporting_procedures' => 'Has Reporting Procedures',
                'reporting_procedures_description' => 'Reporting Procedures',
                'users_include_minors' => 'Users Include Minors',
                'parental_consent_process' => 'Parental Consent Process',
                'safeguarding_focal_name' => 'Safeguarding Focal Person',
                'safeguarding_focal_role' => 'Safeguarding Focal Role',
                'safeguarding_focal_contact' => 'Safeguarding Focal Contact',
                'accessibility_inclusion' => 'Accessibility & Inclusion',
            ];

            $hasSafeguarding = false;

            foreach ($safeguardingFields as $field => $label):
                if (empty($app[$field])) continue;
                $hasSafeguarding = true;
            ?>
                <div class="va-prose-block">
                    <div class="va-prose-label"><?= h($label) ?></div>
                    <p class="va-prose"><?= h($app[$field]) ?></p>
                </div>
            <?php endforeach; ?>

            <?php if (!$hasSafeguarding): ?>
                <div class="empty-state">
                    <i class="fas fa-shield-alt" aria-hidden="true"></i>
                    <p>No safeguarding information was provided.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- MEL -->
<div class="tab-panel va-tab-panel" id="tab-mel">
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-chart-bar" aria-hidden="true"></i> Monitoring, Evaluation & Learning</h3>
        </div>

        <div class="card-body">
            <?php
            $melFields = [
                'impact_measurement' => 'Impact Measurement',
                'data_collection_frequency' => 'Data Collection Frequency',
                'data_use_other' => 'Other Data Use',
                'has_mel_framework' => 'Has MEL Framework',
                'data_tools' => 'Data Tools',
                'learning_outcomes_evidence' => 'Learning Outcomes Evidence',
                'pdpo_status' => 'PDPO Status',
            ];

            $hasMel = false;

            foreach ($melFields as $field => $label):
                if (empty($app[$field])) continue;
                $hasMel = true;
            ?>
                <div class="va-prose-block">
                    <div class="va-prose-label"><?= h($label) ?></div>
                    <p class="va-prose"><?= h($app[$field]) ?></p>
                </div>
            <?php endforeach; ?>

            <?php if ($data_uses): $hasMel = true; ?>
                <div class="va-prose-block">
                    <div class="va-prose-label">How Data Is Used</div>
                    <p class="va-prose"><?= h(va_list($data_uses)) ?></p>
                </div>
            <?php endif; ?>

            <?php if (!$hasMel): ?>
                <div class="empty-state">
                    <i class="fas fa-chart-bar" aria-hidden="true"></i>
                    <p>No MEL information was provided.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Documents -->
<?php if ($hasDocuments): ?>
<div class="tab-panel va-tab-panel" id="tab-documents">
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-paperclip" aria-hidden="true"></i> Supporting Documents</h3>
        </div>

        <div class="card-body">
            <div class="va-doc-list">
                <?php foreach ($doc_fields as $field => [$label, $icon, $type]):
                    if (empty($app[$field])) continue;
                    $path = (string)$app[$field];
                ?>
                    <div class="va-doc-item">
                        <div class="va-doc-left">
                            <div class="va-doc-icon <?= h($type) ?>">
                                <i class="fas <?= h($icon) ?>" aria-hidden="true"></i>
                            </div>

                            <div>
                                <div class="va-doc-name">
                                    <?= h($label) ?>
                                </div>
                                <div class="va-doc-file cell-muted">
                                    <?= h(basename($path)) ?>
                                </div>
                            </div>
                        </div>

                        <a
                            href="<?= h(ims_upload_url($path)) ?>"
                            target="_blank"
                            rel="noopener"
                            class="btn btn-primary btn-sm"
                        >
                            <i class="fas fa-eye" aria-hidden="true"></i> Open
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Reviews -->
<div class="tab-panel va-tab-panel" id="tab-reviews">
    <div class="card" id="reviewers">
        <div class="card-header">
            <h3><i class="fas fa-user-check" aria-hidden="true"></i> Reviewers</h3>
            <?php if ($va_can_assign): ?>
                <div class="va-head-actions"><a class="btn btn-secondary btn-sm" href="manage-reviewers?tab=assign">Assign many at once</a></div>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <?php if (!$va_assignments): ?>
                <p class="text-muted">No reviewer assigned yet.</p>
            <?php else: ?>
                <div class="table-responsive"><table class="table">
                    <thead><tr><th>Reviewer</th><th>Review type</th><th>Assigned</th><th>Status</th><?php if ($va_can_assign): ?><th></th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php foreach ($va_assignments as $as): ?>
                        <tr>
                            <td><?= h($as['full_name']) ?></td>
                            <td><?= h($as['review_type'] ?: '-') ?></td>
                            <td><?= h(date('M j, Y', strtotime((string)$as['assigned_at']))) ?><?= $as['assigned_by_name'] ? ' by ' . h($as['assigned_by_name']) : '' ?></td>
                            <td><?= $as['review_id'] ? '<span class="badge badge-success">Reviewed</span>' : '<span class="badge badge-warning">Waiting</span>' ?></td>
                            <?php if ($va_can_assign): ?>
                                <td>
                                    <?php if (!$as['review_id']): ?>
                                        <form method="POST" action="includes/process_manage_reviewers.php" onsubmit="return confirm('Remove this reviewer from the application?');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="remove_assignment">
                                            <input type="hidden" name="assignment_id" value="<?= (int)$as['assignment_id'] ?>">
                                            <input type="hidden" name="return_app" value="<?= (int)$application_id ?>">
                                            <button class="btn btn-secondary btn-sm">Remove</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php endif; ?>

            <?php if ($va_can_assign && !$va_assignable): ?>
                <p class="text-muted">Reviewers can be assigned while the application is Submitted, Pending, Under Review or Shortlisted.</p>
            <?php elseif ($va_can_assign && !$va_pool): ?>
                <p class="text-muted">Nobody is on the Reviewers list yet. <a href="manage-reviewers?tab=reviewers">Add reviewers</a> first.</p>
            <?php elseif ($va_can_assign && !$va_review_types): ?>
                <p class="text-muted">There is no active review type. <a href="manage-reviewers?tab=review_types">Create one</a> first.</p>
            <?php elseif ($va_can_assign): ?>
                <form method="POST" action="includes/process_manage_reviewers.php" style="margin-top:12px">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="assign_reviewers">
                    <input type="hidden" name="application_ids[]" value="<?= (int)$application_id ?>">
                    <input type="hidden" name="cohort_id" value="<?= (int)$va_cohort ?>">
                    <input type="hidden" name="return_app" value="<?= (int)$application_id ?>">
                    <div class="form-group">
                        <label class="form-label" for="va_rt">Review type</label>
                        <select id="va_rt" class="form-control" name="review_type_id" required>
                            <?php foreach ($va_review_types as $rt): ?>
                                <option value="<?= (int)$rt['review_type_id'] ?>"><?= h($rt['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <span class="form-label">Reviewers</span>
                        <div style="max-height:220px;overflow:auto;border:1px solid var(--ink-100,#e2e8f0);border-radius:8px;padding:8px">
                            <?php foreach ($va_pool as $rv): ?>
                                <label style="display:block;font-weight:normal">
                                    <input type="checkbox" name="reviewer_ids[]" value="<?= (int)$rv['user_id'] ?>">
                                    <?= h($rv['full_name']) ?><?= $rv['already'] ? ' <em class="text-muted">(already assigned)</em>' : '' ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <button class="btn btn-primary btn-sm"><i class="fas fa-user-plus" aria-hidden="true"></i> Assign</button>
                    <p class="text-muted" style="margin-top:6px">Each reviewer gets an email and a bell notification. A Submitted or Pending application moves to Under Review.</p>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-star" aria-hidden="true"></i> Reviews &amp; Evaluations</h3>

            <div class="va-head-actions">
                <?php if ($reviewCount > 0): ?>
                    <span class="badge badge-success">
                        <i class="fas fa-chart-line" aria-hidden="true"></i>
                        Avg <?= number_format($avgScore, 1) ?>/10
                    </span>
                <?php endif; ?>

                <?php if ($canReview): ?>
                    <button type="button" onclick="openModal('reviewModal')" class="btn btn-primary btn-sm">
                        <i class="fas fa-plus" aria-hidden="true"></i> Add Review
                    </button>
                <?php endif; ?>
            </div>
        </div>

        <div class="card-body">
            <?php if (!$reviews): ?>
                <div class="empty-state">
                    <i class="fas fa-star-half-alt" aria-hidden="true"></i>
                    <p>No reviews have been added yet.</p>
                </div>
            <?php else: ?>
                <div class="va-card-grid" data-expand-group="reviews">
                    <?php foreach ($reviews as $review):
                        $overallScore = (
                            isset($review['overall_score'])
                            && $review['overall_score'] !== null
                            && $review['overall_score'] !== ''
                        ) ? (float)$review['overall_score'] : null;

                        $recommendation = trim((string)($review['recommendation'] ?? ''));
                    ?>
                        <article class="va-list-card">
                            <button type="button" class="va-list-head" aria-expanded="false">
                                <span class="va-list-head-main">
                                    <span class="va-reviewer-small">
                                        <i class="fas fa-user-check" aria-hidden="true"></i>
                                        <?= h($review['reviewer_name'] ?? 'Reviewer') ?>
                                    </span>

                                    <span class="va-review-date-small">
                                        <?= h(va_date($review['created_at'] ?? null, 'd M Y, g:i A')) ?>
                                    </span>

                                    <span class="va-list-meta">
                                        <?php if ($overallScore !== null): ?>
                                            <span class="badge badge-success">
                                                <?= number_format($overallScore, 1) ?>/10
                                            </span>
                                        <?php endif; ?>

                                        <?php if ($recommendation !== ''): ?>
                                            <span class="badge badge-info"><?= h($recommendation) ?></span>
                                        <?php endif; ?>
                                    </span>
                                </span>

                                <i class="fas fa-chevron-down va-list-chevron" aria-hidden="true"></i>
                            </button>

                            <div class="va-list-body">
                                <div class="va-mini-score-list">
                                    <?php foreach ([
                                        'Innovation' => 'innovation_score',
                                        'Market Potential' => 'market_potential_score',
                                        'Team' => 'team_score',
                                        'Financial Viability' => 'financial_viability_score',
                                    ] as $label => $field):
                                        $score = (float)($review[$field] ?? 0);
                                        if ($score <= 0) continue;
                                        $percentage = max(0, min(100, ($score / 10) * 100));
                                    ?>
                                        <div class="va-mini-score-row">
                                            <span class="va-mini-score-label"><?= h($label) ?></span>
                                            <div class="va-mini-score-track">
                                                <div class="va-mini-score-fill" style="width:<?= $percentage ?>%;"></div>
                                            </div>
                                            <span class="va-mini-score-value"><?= number_format($score, 1) ?>/10</span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <?php if (!empty($review['comments'])): ?>
                                    <div class="va-list-section">
                                        <div class="va-detail-label">Reviewer Comments</div>
                                        <p class="va-list-text"><?= h($review['comments']) ?></p>
                                    </div>
                                <?php endif; ?>

                                <?php if ($recommendation !== ''): ?>
                                    <div class="va-list-section">
                                        <div class="va-detail-label">Recommendation</div>
                                        <span class="badge badge-info"><?= h($recommendation) ?></span>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- History -->
<div class="tab-panel va-tab-panel" id="tab-history">
    <div class="card">
        <div class="card-header">
            <h3><i class="fas fa-history" aria-hidden="true"></i> Application History</h3>
        </div>

        <div class="card-body">
            <div class="va-timeline">
                <?php if (!empty($app['created_at'])): ?>
                    <div class="va-tl-item">
                        <div class="va-tl-row">
                            <div>
                                <strong>Application Started</strong>
                            </div>
                            <div><?= h(va_date($app['created_at'], 'd M Y, g:i A')) ?></div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (!empty($app['last_saved_at'])): ?>
                    <div class="va-tl-item">
                        <div class="va-tl-row">
                            <div>
                                <strong>Draft Last Saved</strong>
                            </div>
                            <div><?= h(va_date($app['last_saved_at'], 'd M Y, g:i A')) ?></div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (!empty($app['submitted_at'])): ?>
                    <div class="va-tl-item">
                        <div class="va-tl-row">
                            <div>
                                <strong>Application Submitted</strong>
                            </div>
                            <div><?= h(va_date($app['submitted_at'], 'd M Y, g:i A')) ?></div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php foreach ($status_history as $history): ?>
                    <div class="va-tl-item">
                        <div class="va-tl-row">
                            <div>
                                <div class="va-tl-badges">
                                    <?php if (!empty($history['old_status'])): ?>
                                        <span class="badge badge-secondary"><?= h($history['old_status']) ?></span>
                                        <i class="fas fa-arrow-right va-tl-arrow" aria-hidden="true"></i>
                                    <?php endif; ?>

                                    <span class="badge <?= h(va_status_badge((string)($history['new_status'] ?? ''))) ?>">
                                        <?= h($history['new_status'] ?? '') ?>
                                    </span>
                                </div>

                                <div class="va-tl-by cell-muted">
                                    By <?= h($history['changed_by_name'] ?? 'System') ?>
                                </div>

                                <?php if (!empty($history['comments'])): ?>
                                    <div class="va-tl-comment">
                                        <?= nl2br(h($history['comments'])) ?>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <div class="va-tl-date cell-muted">
                                <?= h(va_date($history['changed_at'] ?? null, 'd M Y, g:i A')) ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

</div><!-- /.page-stack -->

<!-- Review Modal -->
<div id="reviewModal" class="modal">
    <div class="modal-card va-modal-md">
        <div class="modal-head">
            <h3><i class="fas fa-star" aria-hidden="true"></i> Add Review</h3>
            <button type="button" class="modal-close" onclick="closeModal('reviewModal')" aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>

        <form method="POST" action="review-application-process">
            <input type="hidden" name="action" value="add_review">
            <input type="hidden" name="application_id" value="<?= $application_id ?>">

            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-group full">
                        <label class="form-label required" for="review_type">Review Type</label>
                        <select id="review_type" name="review_type" class="form-control" required>
                            <option value="Initial Review">Initial Review</option>
                            <option value="Technical Review">Technical Review</option>
                            <option value="Final Review">Final Review</option>
                            <option value="Comment">Comment</option>
                        </select>
                    </div>

                    <?php foreach ([
                        'innovation_score' => 'Innovation',
                        'market_potential_score' => 'Market Potential',
                        'team_score' => 'Team',
                        'financial_viability_score' => 'Financial Viability',
                    ] as $field => $label): ?>
                        <div class="form-group">
                            <label class="form-label" for="<?= h($field) ?>"><?= h($label) ?> (1-10)</label>
                            <input
                                type="number"
                                id="<?= h($field) ?>"
                                name="<?= h($field) ?>"
                                class="form-control"
                                min="1"
                                max="10"
                                step="0.1"
                            >
                        </div>
                    <?php endforeach; ?>

                    <div class="form-group full">
                        <label class="form-label" for="comments">Comments</label>
                        <textarea id="comments" name="comments" class="form-control" rows="4"></textarea>
                    </div>

                    <div class="form-group full">
                        <label class="form-label" for="recommendation">Recommendation</label>
                        <select id="recommendation" name="recommendation" class="form-control">
                            <option value="">Select recommendation...</option>
                            <option value="Accept">Accept</option>
                            <option value="Reject">Reject</option>
                            <option value="Needs More Info">Needs More Info</option>
                            <option value="Shortlist">Shortlist</option>
                            <option value="Hold">Hold</option>
                        </select>
                    </div>
                </div>

                <div class="modal-actions">
                    <button type="button" onclick="closeModal('reviewModal')" class="btn btn-secondary">Cancel</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save" aria-hidden="true"></i> Submit Review
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Reject Modal -->
<div id="rejectModal" class="modal">
    <div class="modal-card va-modal-sm">
        <div class="modal-head">
            <h3><i class="fas fa-times-circle va-icon-danger" aria-hidden="true"></i> Mark as not recommended</h3>
            <button type="button" class="modal-close" onclick="closeModal('rejectModal')" aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>

        <form method="POST" action="review-application-process">
            <input type="hidden" name="action" value="reject">
            <input type="hidden" name="application_id" value="<?= $application_id ?>">

            <div class="modal-body">
                <div class="alert alert-info">
                    <i class="fas fa-lock" aria-hidden="true"></i>
                    This is an internal screening record. <strong>No notification will be sent to the applicant</strong>,
                    and they will keep seeing "Under Review". The outcome is only communicated after the deadline,
                    once screening is confirmed finished, approved and released from Application Communications.
                    The reason below stays internal.
                </div>
                <div class="form-group">
                    <label class="form-label required" for="rejection_reason">Internal reason (not shared with the applicant)</label>
                    <textarea
                        id="rejection_reason"
                        name="rejection_reason"
                        class="form-control"
                        rows="4"
                        required
                        placeholder="Why is this application not recommended?"
                    ></textarea>
                </div>

                <div class="modal-actions">
                    <button type="button" onclick="closeModal('rejectModal')" class="btn btn-secondary">Cancel</button>
                    <button type="submit" class="btn btn-danger">
                        <i class="fas fa-times-circle" aria-hidden="true"></i> Record as not recommended
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>

<?php
include 'includes/footer.php';
ob_end_flush();
?>

<script>
(function () {
    'use strict';

    window.switchTab = function (name) {
        document.querySelectorAll('.va-tab-btn').forEach(function (button) {
            button.classList.toggle('active', button.dataset.tab === name);
        });

        document.querySelectorAll('.va-tab-panel').forEach(function (panel) {
            panel.classList.toggle('active', panel.id === 'tab-' + name);
        });

        const activeButton = document.querySelector(
            '.va-tab-btn[data-tab="' + name + '"]'
        );

        if (activeButton) {
            activeButton.scrollIntoView({
                inline: 'nearest',
                behavior: 'smooth'
            });
        }

        history.replaceState(null, '', '#' + name);
    };

    document.querySelectorAll('.va-tab-btn').forEach(function (button) {
        button.addEventListener('click', function () {
            switchTab(button.dataset.tab || 'venture');
        });
    });

    const hash = window.location.hash.replace('#', '');

    if (hash && document.getElementById('tab-' + hash)) {
        switchTab(hash);
    }


    /*
    |--------------------------------------------------------------------------
    | EXPANDABLE LIST CARDS
    |--------------------------------------------------------------------------
    | Only one card in each group stays open at a time.
    |--------------------------------------------------------------------------
    */
    document.querySelectorAll('[data-expand-group]').forEach(function (group) {
        const cards = Array.from(group.querySelectorAll('.va-list-card'));

        cards.forEach(function (card) {
            const header = card.querySelector('.va-list-head');

            if (!header) return;

            header.addEventListener('click', function () {
                const opening = !card.classList.contains('open');

                cards.forEach(function (otherCard) {
                    otherCard.classList.remove('open');

                    const otherHeader = otherCard.querySelector('.va-list-head');

                    if (otherHeader) {
                        otherHeader.setAttribute('aria-expanded', 'false');
                    }
                });

                if (opening) {
                    card.classList.add('open');
                    header.setAttribute('aria-expanded', 'true');
                }
            });
        });
    });

    window.changeStatus = function (status) {
        var emails = ['Shortlisted', 'Waitlisted', 'Accepted', 'Rejected'].indexOf(status) !== -1;
        if (!window.confirm('Change application status to "' + status + '"?'
                + (emails ? '\n\nInternal recommendation only: the applicant is not notified and keeps seeing "Under Review" until an approved communication is released.' : ''))) {
            return;
        }

        window.location.href =
            'review-application-process?action=change_status&csrf_token=<?= h(csrf_token()) ?>'
            + '&application_id=<?= $application_id ?>'
            + '&status=' + encodeURIComponent(status);
    };

    // Arriving from the Reject button on Manage Applications: open the reject form.
    <?php if ($canReject): ?>
    window.addEventListener('load', function () {
        if (window.location.hash === '#reject' && typeof window.openModal === 'function') {
            window.openModal('rejectModal');
        }
    });
    <?php endif; ?>
})();
</script>
