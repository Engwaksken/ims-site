<?php
declare(strict_types=1);
ob_start();

/*
 * Procurement: purchase requests and asset requests on one page.
 * Staff see their own requests. procurement.manage sees and processes every
 * purchase request; assets.manage sees everyone's asset requests and issues
 * or rejects them. (/my_requests redirects here, tab=assets.)
 */
$page_title = 'Procurement';
require_once 'includes/header.php';
require_once 'includes/process_procurement.php';
require_once 'includes/procurement-import.php';
require_once 'includes/mail-function.php';
require_once 'includes/process_my_requests.php';
require_once 'includes/manage-assets.php';
require_once 'includes/budget-lines.php';

check_role(IMS_STAFF_ROLES);

if (!isset($conn) || !$conn instanceof mysqli) {
    die('Database connection not found.');
}



$currentUserId = (int)($user['user_id'] ?? ($_SESSION['user_id'] ?? 0));
$currentRole   = (string)($user['role']    ?? ($_SESSION['role']    ?? ''));
$currentName   = (string)($user['full_name'] ?? ($_SESSION['full_name'] ?? 'Staff'));
$currentEmail  = (string)($user['email']   ?? ($_SESSION['email']   ?? ''));

$isManager = ims_allowed('procurement.manage', ['Administrator', 'Operations/Admin', 'Accountant', 'Procurement Officer'], 'Review, approve and process all procurement requests');
$canAssets = ims_allowed('assets.manage', ['Administrator', 'Operations/Admin', 'Accountant', 'Procurement Officer'], 'Approve, assign, return and delete assets');

/* -- Fetch procurement officers for email notification ---------------- */
$officers = [];
$res = $conn->query("SELECT full_name, email FROM users
    WHERE role IN ('Procurement Officer','Administrator','Operations/Admin')
    AND email IS NOT NULL AND email != ''
    ORDER BY role DESC, full_name ASC");
if ($res) while ($r = $res->fetch_assoc()) $officers[] = $r;

/* ----------------------------------------------------------------------
   ACTION HANDLERS
   ---------------------------------------------------------------------- */
handleProcurementActions($conn, $currentUserId, $isManager);
handleMyRequestPostActions($conn, $currentUserId);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'process_request') {
    $GLOBALS['ims_asset_return'] = 'manage_procurement?tab=assets';
    processAssetRequest($conn, $currentUserId, $canAssets);
}

/* -- Bulk import from CSV --------------------------------------------- */
if (($_GET['export'] ?? '') === 'procurement_template') {
    procurement_import_template($conn);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import_procurement') {
    procurement_import_handle($conn, $currentUserId, $currentName, $currentEmail, $officers);
}

/* -- Create new request with multiple items --------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_request_items') {

    $title       = trim($_POST['title']       ?? '');
    $description = trim($_POST['description'] ?? '');
    $category_id   = !empty($_POST['category_id'])   ? (int)$_POST['category_id']   : null;
    $urgency       = $_POST['urgency'] ?? 'Medium';
    $department_id = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
    $needed_by     = trim($_POST['needed_by']   ?? '') ?: null; // optional DATE: '' is invalid in strict mode
    $link_type     = $_POST['link_type']   ?? '';
    $link_project  = !empty($_POST['link_project_id']) ? (int)$_POST['link_project_id'] : null;
    $link_program  = !empty($_POST['link_program_id']) ? (int)$_POST['link_program_id'] : null;

    /* Resolve department name for email / legacy column */
    $dept = '';
    if ($department_id) {
        $dr = $conn->query("SELECT department_name FROM departments WHERE department_id = {$department_id} LIMIT 1")?->fetch_assoc();
        $dept = $dr['department_name'] ?? '';
    }

    /* Clear the unused link */
    if ($link_type !== 'project') $link_project = null;
    if ($link_type !== 'program') $link_program = null;

    /* Collect items */
    $item_names  = $_POST['item_name']  ?? [];
    $item_qtys   = $_POST['item_qty']   ?? [];
    $item_units  = $_POST['item_unit']  ?? [];
    $item_prices = $_POST['item_price'] ?? [];
    $item_specs  = $_POST['item_spec']  ?? [];

    /* Filter out blank item rows */
    $items = [];
    foreach ($item_names as $k => $name) {
        $name = trim($name);
        if ($name === '') continue;
        $items[] = [
            'name'  => $name,
            'qty'   => max(1, (int)($item_qtys[$k] ?? 1)),
            'unit'  => trim($item_units[$k]  ?? 'unit'),
            'price' => (float)($item_prices[$k] ?? 0),
            'spec'  => trim($item_specs[$k]  ?? ''),
        ];
    }

    if ($title === '' || empty($items)) {
        $_SESSION['error'] = 'Please provide a title and at least one item.';
        header('Location: manage_procurement?tab=purchases');
        exit;
    }

    /* Estimated budget = sum of qty x unit price */
    $total_budget = array_sum(array_map(fn($i) => $i['qty'] * $i['price'], $items));

    /* The Assistant Executive may enter a request for the Executive Director; it stays the Executive Director's own. */
    $owner_id = (int)($_POST['for_user'] ?? 0) ?: $currentUserId;
    if ($owner_id !== $currentUserId && (!fap_ensure_schema($conn) || !isset(fap_enters_for($conn, $currentUserId)[$owner_id]))) {
        procurement_flash('error', 'You cannot enter a request for this person. An Administrator sets this under Finance Approvals, Settings.');
        procurement_redirect();
    }

    /* Insert procurement request */
    $stmt = $conn->prepare("INSERT INTO procurement_requests
        (title, description, category_id, estimated_budget, urgency,
         department, department_id, needed_by, project_id, program_id, created_by, status, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Submitted', NOW())");
    $stmt->bind_param('ssidssisiis',
        $title, $description, $category_id, $total_budget,
        $urgency, $dept, $department_id, $needed_by,
        $link_project, $link_program, $owner_id);
    if (!$stmt->execute()) {
        error_log('Procurement request insert failed: ' . $stmt->error);
        $stmt->close();
        procurement_flash('error', 'Failed to save the request. Please try again.');
        procurement_redirect();
    }
    $proc_id = $conn->insert_id;
    $stmt->close();

    /* Budget line the LPO will be charged to (optional; Finance can set it later) */
    $charge_line = (int)($_POST['budget_line_id'] ?? 0);
    if ($charge_line > 0 && ($link_project || $link_program) && bva_ensure_schema($conn)) {
        $charge_type = $link_project ? 'Project' : 'Program';
        $charge_entity = (int)($link_project ?: $link_program);
        $stmt = $conn->prepare('UPDATE procurement_requests q JOIN project_program_budget_lines b ON b.budget_line_id = ? AND b.entity_type = ? AND b.entity_id = ?
            SET q.budget_line_id = b.budget_line_id WHERE q.procurement_id = ?');
        $stmt->bind_param('isii', $charge_line, $charge_type, $charge_entity, $proc_id);
        $stmt->execute();
        $stmt->close();
    }

    /* Insert items */
    if ($proc_id > 0) {
        $stmt = $conn->prepare("INSERT INTO procurement_items
            (procurement_id, item_name, quantity, unit, estimated_unit_price, specifications)
            VALUES (?, ?, ?, ?, ?, ?)");
        foreach ($items as $item) {
            $stmt->bind_param('isisds',
                $proc_id, $item['name'], $item['qty'],
                $item['unit'], $item['price'], $item['spec']);
            $stmt->execute();
        }
        $stmt->close();
        fap_purchase_submitted($conn, (int)$proc_id, $owner_id, $owner_id !== $currentUserId ? $currentUserId : 0);
        prn_submitted($conn, 'purchase_request', (int)$proc_id, $title, $currentUserId, $urgency);

        /* -- Build email body -- */
        $ref        = 'PROC-' . str_pad((string)$proc_id, 5, '0', STR_PAD_LEFT);
        $items_html = '<table border="1" cellpadding="8" cellspacing="0" width="100%"
                             style="border-collapse:collapse;font-family:sans-serif;font-size:13px;">
            <thead style="background:#f3f4f6;">
                <tr>
                    <th style="text-align:left;">#</th>
                    <th style="text-align:left;">Item</th>
                    <th>Qty</th>
                    <th>Unit</th>
                    <th style="text-align:right;">Unit Price (UGX)</th>
                    <th style="text-align:right;">Total (UGX)</th>
                    <th style="text-align:left;">Specifications</th>
                </tr>
            </thead><tbody>';

        foreach ($items as $n => $item) {
            $line = $item['qty'] * $item['price'];
            $items_html .= '<tr>
                <td>' . ($n + 1) . '</td>
                <td>' . e($item['name']) . '</td>
                <td style="text-align:center;">' . $item['qty'] . '</td>
                <td>' . e($item['unit']) . '</td>
                <td style="text-align:right;">' . number_format($item['price'], 2) . '</td>
                <td style="text-align:right;">' . number_format($line, 2) . '</td>
                <td>' . e($item['spec']) . '</td>
            </tr>';
        }

        $items_html .= '<tr style="background:#f9fafb;font-weight:800;">
            <td colspan="5" style="text-align:right;">Estimated Total:</td>
            <td style="text-align:right;">UGX ' . number_format($total_budget, 2) . '</td>
            <td></td>
        </tr></tbody></table>';

        $brand = email_brand();
        $email_body = '
<div style="font-family:sans-serif;max-width:680px;margin:0 auto;color:#374151;">
  <div style="background-color:' . $brand['primary'] . ';background-image:linear-gradient(135deg,' . $brand['primary'] . ',' . $brand['secondary'] . ');color:#fff;padding:24px 28px;border-radius:8px 8px 0 0;">
    <h2 style="margin:0;font-size:20px;">New Procurement Request</h2>
    <p style="margin:6px 0 0;opacity:.8;font-size:13px;">Reference: ' . $ref . '</p>
  </div>
  <div style="background:#ffffff;border:1px solid #e5e7eb;border-top:none;padding:24px 28px;border-radius:0 0 8px 8px;">
    <table style="width:100%;font-size:13px;margin-bottom:20px;">
      <tr><td style="color:#6b7280;padding:4px 0;width:140px;">Requested by</td><td><strong>' . e($currentName) . '</strong></td></tr>
      <tr><td style="color:#6b7280;padding:4px 0;">Title</td><td><strong>' . e($title) . '</strong></td></tr>
      <tr><td style="color:#6b7280;padding:4px 0;">Department</td><td>' . e($dept ?: 'N/A') . '</td></tr>
      <tr><td style="color:#6b7280;padding:4px 0;">Urgency</td><td><strong style="color:' . ($urgency==='High'?'#b91c1c':($urgency==='Medium'?'#b45309':'#374151')) . ';">' . e($urgency) . '</strong></td></tr>
      <tr><td style="color:#6b7280;padding:4px 0;">Needed By</td><td>' . e($needed_by ?: 'Not specified') . '</td></tr>
      <tr><td style="color:#6b7280;padding:4px 0;">Linked To</td><td>' . (function() use ($link_type,$link_project,$link_program,$conn){
          if ($link_type==='project'&&$link_project){$r=$conn->query("SELECT project_code,project_name FROM projects WHERE project_id={$link_project} LIMIT 1")?->fetch_assoc();return $r?'Project: '.htmlspecialchars($r['project_code'].' - '.$r['project_name'],ENT_QUOTES,'UTF-8'):'Project #'.$link_project;}
          if ($link_type==='program'&&$link_program){$r=$conn->query("SELECT program_code,program_name FROM programs WHERE id={$link_program} LIMIT 1")?->fetch_assoc();return $r?'Program: '.htmlspecialchars($r['program_code'].' - '.$r['program_name'],ENT_QUOTES,'UTF-8'):'Program #'.$link_program;}
          return 'N/A';})() . '</td></tr>
      <tr><td style="color:#6b7280;padding:4px 0;">Est. Budget</td><td><strong>UGX ' . number_format($total_budget, 2) . '</strong></td></tr>
    </table>
    ' . (!empty($description) ? '<p style="background:#f9fafb;border-left:4px solid #d1d5db;padding:10px 14px;border-radius:4px;font-size:13px;margin-bottom:20px;">' . nl2br(e($description)) . '</p>' : '') . '
    <h3 style="font-size:14px;margin:0 0 10px;color:#1e2530;">Requested Items</h3>
    ' . $items_html . '
    <div style="margin-top:24px;padding:14px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:6px;font-size:13px;">
      Please log in to the IMS to review and process this request.
    </div>
  </div>
  <p style="font-size:11px;color:#9ca3af;text-align:center;margin-top:12px;">
    Sent by ' . email_h($brand['name']) . ' Procurement Module &nbsp;|&nbsp; ' . date('d M Y H:i') . '
  </p>
</div>';

        /* Send to all procurement officers */
        $subject = "[Procurement] {$ref} - {$title} ({$urgency} Urgency)";
        foreach ($officers as $officer) {
            sendMail(
                $officer['email'],
                $officer['full_name'],
                $subject,
                $email_body
            );
        }

        /* Confirmation to requester */
        if ($currentEmail) {
            sendMail(
                $currentEmail,
                $currentName,
                "[Procurement] Your request {$ref} has been submitted",
                str_replace(
                    'Please log in to the IMS to review and process this request.',
                    'Your request has been submitted and is pending review by the Procurement team. Reference: <strong>' . $ref . '</strong>.',
                    $email_body
                )
            );
        }

        $_SESSION['success'] = "Request {$ref} submitted successfully. " . count($officers) . " officer(s) notified.";
    } else {
        $_SESSION['error'] = 'Failed to save the request. Please try again.';
    }

    header('Location: manage_procurement?tab=purchases');
    exit;
}

/* -- Flash messages --------------------------------------------------- */
$success_msg = $_SESSION['success'] ?? '';
$error_msg   = $_SESSION['error']   ?? '';
unset($_SESSION['success'], $_SESSION['error']);
$import_report = ims_csv_take_report('procurement');

/* -- Data ------------------------------------------------------------- */
$categories = getProcurementCategories($conn);
$requests   = getProcurementRequests($conn, $currentUserId, $isManager);

/* Projects dropdown */
$projects = [];
$res = $conn->query("SELECT project_id, project_code, project_name FROM projects ORDER BY project_name");
if ($res) while ($r = $res->fetch_assoc()) $projects[] = $r;

/* Programs dropdown */
$programs = [];
$res = $conn->query("SELECT id, program_code, program_name FROM programs ORDER BY program_name");
if ($res) while ($r = $res->fetch_assoc()) $programs[] = $r;

/* Departments dropdown */
$departments = [];
$res = $conn->query("SELECT department_id, department_name, department_code FROM departments WHERE is_active=1 ORDER BY sort_order, department_name");
if ($res) while ($r = $res->fetch_assoc()) $departments[] = $r;

/* Current user's department (pre-select if stored on user record) */
$userDeptId   = (int)($user['department_id'] ?? ($_SESSION['department_id'] ?? 0));
$userDeptName = (string)($user['department']   ?? ($_SESSION['department']   ?? ''));

/* Fetch items per request for expanded view */
$request_items = [];
if (!empty($requests)) {
    $ids = implode(',', array_map(fn($r) => (int)$r['procurement_id'], $requests));
    $res = $conn->query("SELECT * FROM procurement_items WHERE procurement_id IN ({$ids}) ORDER BY item_id");
    if ($res) while ($r = $res->fetch_assoc()) $request_items[(int)$r['procurement_id']][] = $r;
}

/* Fetch linked project/program names per request */
$request_links = [];
foreach ($requests as $req) {
    $pid = (int)$req['procurement_id'];
    $link_label = '';
    $link_icon  = '';
    if (!empty($req['project_id'])) {
        $r = $conn->query("SELECT project_code, project_name FROM projects WHERE project_id = " . (int)$req['project_id'] . " LIMIT 1")?->fetch_assoc();
        if ($r) { $link_label = $r['project_code'] . ' - ' . $r['project_name']; $link_icon = 'fa-project-diagram'; }
    } elseif (!empty($req['program_id'])) {
        $r = $conn->query("SELECT program_code, program_name FROM programs WHERE id = " . (int)$req['program_id'] . " LIMIT 1")?->fetch_assoc();
        if ($r) { $link_label = $r['program_code'] . ' - ' . $r['program_name']; $link_icon = 'fa-sitemap'; }
    }
    $request_links[$pid] = ['label' => $link_label, 'icon' => $link_icon];
}

/* Where each request is in the finance approval (none for requests sent before it existed) */
$request_gates = fap_ensure_schema($conn) ? array_column(hr_rows($conn, "SELECT subject_id, status FROM fin_gates WHERE subject_type = 'purchase'"), 'status', 'subject_id') : [];

/* Status ? badge class */
$status_badge = [
    'Draft'        => 'badge-returned',
    'Submitted'    => 'badge-pending',
    'Under Review' => 'badge-pending',
    'Approved'     => 'badge-issued',
    'Rejected'     => 'badge-rejected',
    'RFQ Created'  => 'badge-approved',
    'PO Created'   => 'badge-approved',
    'Completed'    => 'badge-issued',
];

/* -- Asset requests tab ------------------------------------------------ */
$assetData       = getMyRequestsPageData($conn, $currentUserId, $canAssets);
$assetCategories = getMyRequestCategories($conn);
$availableAssets = $canAssets ? getAvailableAssets($conn) : [];

/* Stats: both kinds of request */
$countIn = static fn(array $statuses): int => count(array_filter($requests, static fn($r) => in_array($r['status'], $statuses, true)));
$assetCount = $assetData['counts'];
$purchasesPending = $countIn(['Submitted', 'Under Review']);
$assetsPending = $assetCount['Pending'] ?? 0;
$stats = [
    'total'    => count($requests) + array_sum($assetCount),
    'pending'  => $purchasesPending + $assetsPending,
    'approved' => $countIn(['Approved', 'RFQ Created', 'PO Created']) + ($assetCount['Approved'] ?? 0) + ($assetCount['Issued'] ?? 0),
    'done'     => $countIn(['Completed']) + ($assetCount['Returned'] ?? 0),
];

$seesAll = $isManager || $canAssets;
$tab = in_array($_GET['tab'] ?? '', ['purchases', 'assets'], true) ? $_GET['tab'] : '';
$onAssets = $tab === 'assets';
?>

<link rel="stylesheet" href="css/assets.css">

<div class="assets-wrap">

    <!-- -- Hero --------------------------------------------------------- -->
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-cart-shopping" aria-hidden="true"></i> Procurement</h1>
            <p><?= $seesAll
                ? 'Review and process requests to buy items and requests for assets, and send your own.'
                : 'Ask for items to be bought or for an asset to use, and follow your requests.' ?></p>
        </div>
        <div class="hero-actions">
            <button type="button" class="btn btn-primary" onclick="openModal('requestModal')">
                <i class="fas fa-plus-circle" aria-hidden="true"></i> New purchase request
            </button>
            <button type="button" class="btn" data-asset-new>
                <i class="fas fa-laptop" aria-hidden="true"></i> Request an asset
            </button>
            <button type="button" class="btn" onclick="openModal('importProcurementModal')">
                <i class="fas fa-file-import" aria-hidden="true"></i> Import CSV
            </button>
            <?php if ($isManager): ?>
                <a href="procurement_categories" class="btn"><i class="fas fa-tags" aria-hidden="true"></i> Categories</a>
            <?php endif; ?>
            <?php if ($canAssets): ?>
                <a href="manage_assets" class="btn"><i class="fas fa-boxes-stacked" aria-hidden="true"></i> Assets</a>
            <?php endif; ?>
        </div>
    </div>

    <!-- -- Alerts ------------------------------------------------------- -->
    <?php if ($success_msg): ?>
        <div class="alert alert-success">
            <i class="fas fa-check-circle"></i> <?= e($success_msg) ?>
        </div>
    <?php endif; ?>
    <?php if ($error_msg): ?>
        <div class="alert alert-error">
            <i class="fas fa-exclamation-circle"></i> <?= e($error_msg) ?>
        </div>
    <?php endif; ?>

    <?php if ($import_report && !empty($import_report['errors'])): ?>
        <div class="import-report" role="region" aria-label="Import problems">
            <div class="import-report-head">
                <strong><i class="fas fa-list-check" aria-hidden="true"></i>
                    <?= e($import_report['file']) ?>: <?= count($import_report['errors']) + (int)$import_report['more'] ?> row(s) need fixing
                </strong>
                <button type="button" class="btn btn-sm btn-primary" onclick="openModal('importProcurementModal')">
                    <i class="fas fa-file-import" aria-hidden="true"></i> Upload corrected file
                </button>
            </div>
            <ul>
                <?php foreach ($import_report['errors'] as $importError): ?>
                    <li><?= e($importError) ?></li>
                <?php endforeach; ?>
                <?php if ((int)$import_report['more'] > 0): ?>
                    <li><em>...and <?= (int)$import_report['more'] ?> more.</em></li>
                <?php endif; ?>
            </ul>
        </div>
    <?php endif; ?>

    <!-- -- Stats -------------------------------------------------------- -->
    <div class="stats-grid reports-stats">
        <div class="stat-card">
            <div class="stat-icon bg-blue"><i class="fas fa-layer-group"></i></div>
            <div class="stat-info">
                <div class="stat-label"><?= $seesAll ? 'Total requests' : 'My requests' ?></div>
                <div class="stat-value"><?= $stats['total'] ?></div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon bg-amber"><i class="fas fa-hourglass-half"></i></div>
            <div class="stat-info">
                <div class="stat-label">Awaiting review</div>
                <div class="stat-value"><?= $stats['pending'] ?></div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon bg-green"><i class="fas fa-check-circle"></i></div>
            <div class="stat-info">
                <div class="stat-label">Approved or issued</div>
                <div class="stat-value"><?= $stats['approved'] ?></div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon bg-primary"><i class="fas fa-flag-checkered"></i></div>
            <div class="stat-info">
                <div class="stat-label">Completed or returned</div>
                <div class="stat-value"><?= $stats['done'] ?></div>
            </div>
        </div>
    </div>

    <!-- -- Requests Panel ----------------------------------------------- -->
    <div class="tab-shell" data-page-tabs="procurement"<?= $tab !== '' ? ' data-page-tabs-fixed' : '' ?>>
        <div class="tab-nav" role="tablist" aria-label="Kinds of request">
            <button type="button" role="tab" id="pcPurchases-btn" class="tab-btn<?= $onAssets ? '' : ' active' ?>" aria-controls="pcPurchases" aria-selected="<?= $onAssets ? 'false' : 'true' ?>"><i class="fas fa-cart-shopping" aria-hidden="true"></i> <?= $isManager ? 'Purchase requests' : 'My purchase requests' ?><?php if ($purchasesPending): ?> <span class="badge" title="Awaiting review"><?= $purchasesPending ?></span><?php endif; ?></button>
            <button type="button" role="tab" id="pcAssets-btn" class="tab-btn<?= $onAssets ? ' active' : '' ?>" aria-controls="pcAssets" aria-selected="<?= $onAssets ? 'true' : 'false' ?>"><i class="fas fa-laptop" aria-hidden="true"></i> <?= $canAssets ? 'Asset requests' : 'My asset requests' ?><?php if ($assetsPending): ?> <span class="badge" title="Awaiting review"><?= $assetsPending ?></span><?php endif; ?></button>
        </div>
        <div class="tab-panels">
        <section class="tab-panel<?= $onAssets ? '' : ' active' ?>" id="pcPurchases" role="tabpanel" aria-labelledby="pcPurchases-btn">
        <div class="table-wrap">
            <table class="table" data-bulk-delete="manage_procurement" data-bulk-delete-fields='{"action":"delete_request","procurement_id":"{id}"}' data-bulk-delete-label="procurement request|procurement requests">
                <thead>
                    <tr>
                        <th>Ref</th>
                        <th>Title &amp; Items</th>
                        <th>Dept / Urgency</th>
                        <th>Est. Budget</th>
                        <th>Status</th>
                        <th>By</th>
                        <th>Date</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($requests)): ?>
                        <tr>
                            <td colspan="8" style="text-align:center;padding:40px 16px;color:var(--ink-300);">
                                <i class="fas fa-inbox" style="font-size:28px;display:block;margin-bottom:8px;opacity:.4;"></i>
                                <?= $isManager ? 'No purchase requests yet.' : 'You have not sent any purchase requests yet.' ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($requests as $req):
                            $pid   = (int)$req['procurement_id'];
                            $ref   = 'PROC-' . str_pad((string)$pid, 5, '0', STR_PAD_LEFT);
                            $bCls  = $status_badge[$req['status']] ?? 'badge-pending';
                            $isOwn = ((int)$req['created_by'] === $currentUserId);
                            $items = $request_items[$pid] ?? [];
                            $canDeleteRow = ($isManager && in_array($req['status'],['Draft','Submitted','Rejected'],true))
                                         || ($isOwn   && in_array($req['status'],['Draft','Rejected'],true));
                        ?>
                            <tr id="pr-<?= $pid ?>"<?= $canDeleteRow ? ' data-row-id="' . $pid . '"' : '' ?>>
                                <!-- Ref -->
                                <td>
                                    <span class="mono" style="font-size:11px;"><?= $ref ?></span>
                                </td>

                                <!-- Title + items preview -->
                                <td style="max-width:280px;">
                                    <strong style="color:var(--ink-700);"><?= e($req['title']) ?></strong>
                                    <?php if (!empty($req['description'])): ?>
                                        <div class="note" style="margin-top:2px;"><?= e(mb_strimwidth($req['description'], 0, 80, '...')) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($items)): ?>
                                        <div style="margin-top:5px;display:flex;flex-wrap:wrap;gap:4px;">
                                            <?php foreach (array_slice($items, 0, 4) as $it): ?>
                                                <span style="font-size:10px;background:var(--ink-50);border:1px solid var(--ink-100);border-radius:4px;padding:2px 7px;color:var(--ink-400);">
                                                    <?= e($it['item_name']) ?> x<?= (int)$it['quantity'] ?>
                                                </span>
                                            <?php endforeach; ?>
                                            <?php if (count($items) > 4): ?>
                                                <span style="font-size:10px;color:var(--ink-300);padding:2px 4px;">+<?= count($items)-4 ?> more</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>

                                <!-- Dept / Urgency / Link -->
                                <td>
                                    <?php if (!empty($req['department'])): ?>
                                        <div style="font-size:12px;font-weight:600;color:var(--ink-500);"><?= e($req['department']) ?></div>
                                    <?php endif; ?>
                                    <?php
                                    $uc = match($req['urgency'] ?? '') {
                                        'High'   => 'color:var(--red-fg);',
                                        'Medium' => 'color:var(--amber-fg);',
                                        default  => 'color:var(--slate-fg);',
                                    };
                                    ?>
                                    <span style="font-size:11px;font-weight:700;<?= $uc ?>">
                                        <?= e($req['urgency'] ?? '-') ?>
                                    </span>
                                    <?php if (!empty($request_links[$pid]['label'])): ?>
                                        <div style="margin-top:4px;display:inline-flex;align-items:center;gap:5px;font-size:10px;font-weight:700;background:var(--blue-bg);color:var(--blue-fg);border:1px solid var(--blue-border);border-radius:999px;padding:2px 8px;white-space:nowrap;max-width:180px;overflow:hidden;text-overflow:ellipsis;" title="<?= e($request_links[$pid]['label']) ?>">
                                            <i class="fas <?= $request_links[$pid]['icon'] ?>"></i>
                                            <?= e(mb_strimwidth($request_links[$pid]['label'], 0, 28, '...')) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>

                                <!-- Budget -->
                                <td style="font-weight:700;white-space:nowrap;">
                                    UGX <?= number_format((float)$req['estimated_budget']) ?>
                                </td>

                                <!-- Status -->
                                <td>
                                    <?php $gate = $request_gates[$pid] ?? null; ?>
                                    <?php if (in_array($gate, ['Department', 'Accountant', 'Head', 'Executive'], true) || ($gate === 'Authorized' && $req['status'] === 'Approved')): ?><?= fap_badge($gate) ?>
                                    <?php else: ?><span class="badge <?= $bCls ?>"><?= e($req['status']) ?></span><?php endif; ?>
                                    <?php if ($req['status']==='Rejected' && !empty($req['rejection_reason'])): ?>
                                        <div class="note" style="margin-top:3px;max-width:160px;"><?= e($req['rejection_reason']) ?></div>
                                    <?php endif; ?>
                                </td>

                                <!-- Creator -->
                                <td style="font-size:12px;color:var(--ink-400);"><?= e($req['creator_name'] ?? '-') ?></td>

                                <!-- Date -->
                                <td style="font-size:12px;white-space:nowrap;color:var(--ink-400);">
                                    <?= !empty($req['created_at']) ? date('d M Y', strtotime($req['created_at'])) : '-' ?>
                                </td>

                                <!-- Actions -->
                                <td>
                                    <div class="actions">

                                        <!-- Expand items -->
                                        <?php if (!empty($items)): ?>
                                            <button type="button" class="btn btn-sm btn-gray"
                                                    onclick="toggleItems('items-<?= $pid ?>')" title="View items">
                                                <i class="fas fa-boxes-stacked"></i> <?= count($items) ?>
                                            </button>
                                        <?php endif; ?>

                                        <!-- Approval steps, history and, for Finance, the internal discussion -->
                                        <a class="btn btn-sm btn-gray" href="finance-approvals?type=purchase&amp;id=<?= $pid ?>" title="Approval and history">
                                            <i class="fas fa-route"></i>
                                        </a>

                                        <!-- TOR -->
                                        <a class="btn btn-sm btn-gray" href="manage_tor?procurement_id=<?= $pid ?>">
                                            <i class="fas fa-file-alt"></i>
                                        </a>

                                        <!-- Submit -->
                                        <?php if ($isOwn && in_array($req['status'],['Draft','Rejected'],true)): ?>
                                            <form method="POST" style="display:contents;">
                                                <input type="hidden" name="action" value="submit_request">
                                                <input type="hidden" name="procurement_id" value="<?= $pid ?>">
                                                <button class="btn btn-sm btn-green" title="Submit for review">
                                                    <i class="fas fa-paper-plane"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>

                                        <!-- Approve / Reject -->
                                        <?php if ($isManager && !$isOwn && in_array($req['status'],['Submitted','Under Review'],true) && in_array($gate, [null, 'Department'], true)): ?>
                                            <form method="POST" style="display:contents;">
                                                <input type="hidden" name="action" value="approve_request">
                                                <input type="hidden" name="procurement_id" value="<?= $pid ?>">
                                                <button class="btn btn-sm btn-green" title="<?= $gate ? 'Finish the review and send it to Finance' : 'Approve' ?>">
                                                    <i class="fas fa-check-circle"></i>
                                                </button>
                                            </form>
                                            <button type="button" class="btn btn-sm btn-red" title="Reject"
                                                    onclick='openRejectModal(<?= json_encode(['procurement_id'=>$pid,'title'=>$req['title']], JSON_HEX_TAG|JSON_HEX_QUOT|JSON_HEX_AMP) ?>)'>
                                                <i class="fas fa-times-circle"></i>
                                            </button>
                                        <?php endif; ?>

                                        <!-- RFQ -->
                                        <?php if ($isManager && in_array($req['status'],['Approved','RFQ Created','PO Created'],true)): ?>
                                            <a class="btn btn-sm btn-soft" href="manage_rfq?procurement_id=<?= $pid ?>">
                                                <i class="fas fa-file-signature"></i>
                                            </a>
                                        <?php endif; ?>

                                        <!-- Suppliers / Quotations -->
                                        <?php if ($isManager && !empty($req['rfq_id'])): ?>
                                            <a class="btn btn-sm btn-dark" href="manage_suppliers?rfq_id=<?= (int)$req['rfq_id'] ?>" title="Suppliers">
                                                <i class="fas fa-users"></i>
                                            </a>
                                            <a class="btn btn-sm btn-gray" href="manage_quotations?rfq_id=<?= (int)$req['rfq_id'] ?>" title="Quotations">
                                                <i class="fas fa-scale-balanced"></i>
                                            </a>
                                        <?php endif; ?>

                                        <!-- Delivery -->
                                        <?php if ($isManager && !empty($req['po_id'])): ?>
                                            <a class="btn btn-sm btn-green" href="manage_delivery?po_id=<?= (int)$req['po_id'] ?>" title="Delivery">
                                                <i class="fas fa-truck"></i>
                                            </a>
                                        <?php endif; ?>

                                        <!-- Completed badge -->
                                        <?php if ($req['status']==='Completed'): ?>
                                            <span class="badge badge-issued"><i class="fas fa-lock"></i> Closed</span>
                                        <?php endif; ?>

                                        <!-- Delete -->
                                        <?php if (($isManager && in_array($req['status'],['Draft','Submitted','Rejected'],true))
                                               || ($isOwn   && in_array($req['status'],['Draft','Rejected'],true))): ?>
                                            <form method="POST" style="display:contents;"
                                                  onsubmit="return confirm('Delete this request?');">
                                                <input type="hidden" name="action" value="delete_request">
                                                <input type="hidden" name="procurement_id" value="<?= $pid ?>">
                                                <button class="btn btn-sm btn-red" title="Delete">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>

                                    </div>
                                </td>
                            </tr>

                            <!-- -- Expandable items sub-row -- -->
                            <?php if (!empty($items)): ?>
                                <tr id="items-<?= $pid ?>" style="display:none;background:var(--ink-50);">
                                    <td colspan="8" style="padding:0;">
                                        <div style="padding:14px 20px;">
                                            <div style="font-size:11px;font-weight:800;letter-spacing:.07em;text-transform:uppercase;color:var(--ink-300);margin-bottom:10px;">
                                                Items for <?= $ref ?>
                                            </div>
                                            <table style="width:100%;border-collapse:collapse;font-size:12px;">
                                                <thead>
                                                    <tr style="background:var(--ink-100);">
                                                        <th style="padding:7px 10px;text-align:left;font-weight:700;color:var(--ink-400);font-size:10px;text-transform:uppercase;">#</th>
                                                        <th style="padding:7px 10px;text-align:left;font-weight:700;color:var(--ink-400);font-size:10px;text-transform:uppercase;">Item Name</th>
                                                        <th style="padding:7px 10px;text-align:center;font-weight:700;color:var(--ink-400);font-size:10px;text-transform:uppercase;">Qty</th>
                                                        <th style="padding:7px 10px;text-align:left;font-weight:700;color:var(--ink-400);font-size:10px;text-transform:uppercase;">Unit</th>
                                                        <th style="padding:7px 10px;text-align:right;font-weight:700;color:var(--ink-400);font-size:10px;text-transform:uppercase;">Unit Price</th>
                                                        <th style="padding:7px 10px;text-align:right;font-weight:700;color:var(--ink-400);font-size:10px;text-transform:uppercase;">Line Total</th>
                                                        <th style="padding:7px 10px;text-align:left;font-weight:700;color:var(--ink-400);font-size:10px;text-transform:uppercase;">Specifications</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($items as $n => $it):
                                                        $line = (float)$it['quantity'] * (float)$it['estimated_unit_price'];
                                                    ?>
                                                        <tr style="border-bottom:1px solid var(--ink-100);">
                                                            <td style="padding:7px 10px;color:var(--ink-400);"><?= $n+1 ?></td>
                                                            <td style="padding:7px 10px;font-weight:700;color:var(--ink-700);"><?= e($it['item_name']) ?></td>
                                                            <td style="padding:7px 10px;text-align:center;"><?= (int)$it['quantity'] ?></td>
                                                            <td style="padding:7px 10px;"><?= e($it['unit']) ?></td>
                                                            <td style="padding:7px 10px;text-align:right;"><?= number_format((float)$it['estimated_unit_price'], 2) ?></td>
                                                            <td style="padding:7px 10px;text-align:right;font-weight:700;"><?= number_format($line, 2) ?></td>
                                                            <td style="padding:7px 10px;color:var(--ink-400);"><?= e($it['specifications'] ?? '-') ?></td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                    <tr style="background:var(--surface-card);font-weight:800;">
                                                        <td colspan="5" style="padding:8px 10px;text-align:right;color:var(--ink-500);">Estimated Total:</td>
                                                        <td style="padding:8px 10px;text-align:right;color:var(--ink-700);">
                                                            UGX <?= number_format((float)$req['estimated_budget'], 2) ?>
                                                        </td>
                                                        <td></td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>
                                    </td>
                                </tr>
                            <?php endif; ?>

                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        </section>
        <section class="tab-panel<?= $onAssets ? ' active' : '' ?>" id="pcAssets" role="tabpanel" aria-labelledby="pcAssets-btn">
            <?php require __DIR__ . '/includes/procurement-assets.php'; ?>
        </section>
        </div>
    </div>

</div><!-- /.assets-wrap -->


<!-- ------------------------------------------------------------------
     NEW REQUEST MODAL - multi-item form
     ------------------------------------------------------------------ -->
<!-- ------------------------------------------------------------------
     IMPORT REQUESTS MODAL - bulk upload from CSV
     ------------------------------------------------------------------ -->
<div class="modal" id="importProcurementModal" role="dialog" aria-modal="true" aria-labelledby="importProcurementTitle">
    <div class="modal-card" style="max-width:680px;">
        <div class="modal-head">
            <h3 id="importProcurementTitle"><i class="fas fa-file-import" style="color:var(--brand-500);margin-right:8px;" aria-hidden="true"></i>Import Requests from CSV</h3>
            <button type="button" class="modal-close" onclick="closeModal('importProcurementModal')" aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <div class="modal-body">
            <ol class="import-steps">
                <li>
                    <div class="import-step-text">
                        <strong>Download the template</strong>
                        <span>One row per item, the same fields as the New Request form. Notes list your categories and departments.</span>
                    </div>
                    <a href="?export=procurement_template" class="btn btn-dark">
                        <i class="fas fa-download" aria-hidden="true"></i> Download template
                    </a>
                </li>
                <li>
                    <div class="import-step-text">
                        <strong>Fill in your requests</strong>
                        <span>
                            Rows with the same <code>request_title</code> become one request. Required: <code>request_title</code>, <code>item_name</code>.
                            Request details only need filling on its first row. In Excel, save as <em>CSV UTF-8 (Comma delimited)</em>.
                        </span>
                    </div>
                </li>
                <li>
                    <div class="import-step-text">
                        <strong>Upload the file</strong>
                        <span>Every row is checked first; nothing is saved until all rows are valid. Requests are submitted in your name and officers get one summary email.</span>
                    </div>
                </li>
            </ol>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="import_procurement">
                <div class="form-group">
                    <label class="form-label" for="procurement_file">CSV file *</label>
                    <input type="file" name="procurement_file" id="procurement_file" class="form-control" accept=".csv,text/csv" required>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn btn-gray" onclick="closeModal('importProcurementModal')">Cancel</button>
                    <button type="submit" class="btn btn-dark"><i class="fas fa-upload" aria-hidden="true"></i> Import requests</button>
                </div>
            </form>
        </div>
    </div>
</div>

<style>
.import-steps { list-style: none; counter-reset: step; margin: 0 0 18px; padding: 0; display: grid; gap: 10px; }
.import-steps li { counter-increment: step; display: flex; align-items: center; gap: 14px; padding: 12px 14px; border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-md, 12px); background: var(--surface-hover, #f9fafb); }
.import-steps li::before { content: counter(step); flex: none; width: 28px; height: 28px; border-radius: 50%; display: grid; place-items: center; background: var(--brand-600, #ea580c); color: #fff; font-weight: 700; font-size: 13px; }
.import-step-text { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; font-size: 13px; }
.import-step-text span { color: var(--ink-400, #4b5563); }
.import-step-text code { font-size: 12px; padding: 1px 5px; border-radius: 4px; background: var(--ink-50, #f3f4f6); }
.import-steps .btn { flex: none; }
.import-report { margin: 0 0 16px; padding: 14px 16px; border: 1px solid var(--amber-border, #fde68a); border-left: 4px solid var(--amber-fg, #b45309); border-radius: var(--radius-md, 12px); background: var(--amber-bg, #fffbeb); color: var(--ink-600, #2f3744); font-size: 13px; }
.import-report-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 8px; }
.import-report ul { margin: 0; padding-left: 20px; max-height: 220px; overflow-y: auto; }
.import-report li + li { margin-top: 3px; }
@media (max-width: 640px) {
    .import-steps li { flex-wrap: wrap; }
    .import-steps .btn { width: 100%; justify-content: center; }
}
</style>

<div class="modal" id="requestModal">
    <div class="modal-card" style="max-width:860px;">
        <div class="modal-head">
            <h3><i class="fas fa-plus-circle" style="color:var(--brand-500);margin-right:8px;"></i>New purchase request</h3>
            <button aria-label="Close" type="button" class="modal-close" onclick="closeModal('requestModal')"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST" id="requestForm">
                <input type="hidden" name="action" value="create_request_items">

                <!-- Section: Request details -->
                <div style="font-size:10px;font-weight:800;letter-spacing:.09em;text-transform:uppercase;color:var(--ink-300);margin-bottom:10px;padding-bottom:6px;border-bottom:1px solid var(--ink-50);">
                    Request Details
                </div>

                <div class="form-grid" style="margin-bottom:14px;">
                    <?php if ($entersFor = fap_ensure_schema($conn) ? fap_enters_for($conn, $currentUserId) : []): ?>
                    <div class="form-group full">
                        <label class="form-label" for="prFor">This request is for</label>
                        <select name="for_user" id="prFor" class="form-control"><option value="0">Myself</option><?php foreach ($entersFor as $forId => $forName): ?><option value="<?= (int)$forId ?>"><?= htmlspecialchars((string)$forName, ENT_QUOTES, 'UTF-8') ?> (Executive Director)</option><?php endforeach; ?></select>
                    </div>
                    <?php endif; ?>
                    <div class="form-group full">
                        <label class="form-label">Title <span style="color:var(--red-fg);">*</span></label>
                        <input type="text" name="title" class="form-control"
                               placeholder="e.g. Office Supplies for Q2 2026" required>
                    </div>
                    <div class="form-group full">
                        <label class="form-label">Description / Justification</label>
                        <textarea name="description" class="form-control" style="min-height:72px;"
                                  placeholder="Why is this procurement needed?"></textarea>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Category</label>
                        <select name="category_id" class="form-control">
                            <option value="">Select category </option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= (int)$cat['category_id'] ?>"><?= e($cat['category_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Department / Team</label>
                        <select name="department_id" class="form-control">
                            <option value="">Select Department </option>
                            <?php foreach ($departments as $dept_opt):
                                $sel = ($userDeptId && $userDeptId === (int)$dept_opt['department_id']) ? 'selected' : '';
                                // Also match by name if no ID stored
                                if (!$sel && $userDeptName && stripos($dept_opt['department_name'], $userDeptName) !== false) $sel = 'selected';
                            ?>
                                <option value="<?= (int)$dept_opt['department_id'] ?>" <?= $sel ?>>
                                    <?= e($dept_opt['department_name']) ?>
                                    <?php if ($dept_opt['department_code']): ?>
                                        (<?= e($dept_opt['department_code']) ?>)
                                    <?php endif; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Needed By (Date)</label>
                        <input type="date" name="needed_by" class="form-control"
                               min="<?= date('Y-m-d') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Urgency</label>
                        <select name="urgency" class="form-control">
                            <option value="Low">Low</option>
                            <option value="Medium" selected>Medium</option>
                            <option value="High">High</option>
                        </select>
                    </div>

                    <!-- Link to project or program -->
                    <div class="form-group full">
                        <label class="form-label">Link to Project / Program <span style="color:var(--ink-300);font-weight:400;text-transform:none;letter-spacing:0;">- optional</span></label>
                        <div style="display:grid;grid-template-columns:1fr 2fr;gap:10px;align-items:start;">
                            <select name="link_type" id="link_type" class="form-control" onchange="toggleLinkSelect()">
                                <option value=""> None </option>
                                <option value="project">Project</option>
                                <?php if (!empty($programs)): ?>
                                    <option value="program">Program</option>
                                <?php endif; ?>
                            </select>

                            <!-- Project picker -->
                            <div id="link_project_wrap" style="display:none;">
                                <select name="link_project_id" id="link_project_id" class="form-control">
                                    <option value="">Select Project </option>
                                    <?php foreach ($projects as $pr): ?>
                                        <option value="<?= (int)$pr['project_id'] ?>">
                                            <?= e($pr['project_code'] . ' - ' . $pr['project_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <!-- Program picker -->
                            <div id="link_program_wrap" style="display:none;">
                                <select name="link_program_id" id="link_program_id" class="form-control">
                                    <option value="">Select Program </option>
                                    <?php foreach ($programs as $pg): ?>
                                        <option value="<?= (int)$pg['id'] ?>">
                                            <?= e($pg['program_code'] . ' - ' . $pg['program_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div id="link_none_wrap" style="padding:10px 0;">
                                <span class="note">No project or program link.</span>
                            </div>
                        </div>
                    </div>
                    <div class="form-group full" id="budget_line_wrap" style="display:none;">
                        <label class="form-label" for="budget_line_id">Budget line <span style="color:var(--ink-300);font-weight:400;text-transform:none;letter-spacing:0;">- optional</span></label>
                        <select name="budget_line_id" id="budget_line_id" class="form-control">
                            <option value="">Not sure, Finance will choose</option>
                            <?php $budgetLines = bva_ensure_schema($conn) ? $conn->query('SELECT budget_line_id, entity_type, entity_id, budget_code, activity_name, fiscal_year FROM project_program_budget_lines ORDER BY budget_code, activity_name') : false; ?>
                            <?php foreach ($budgetLines ? $budgetLines->fetch_all(MYSQLI_ASSOC) : [] as $bl): ?>
                                <option value="<?= (int)$bl['budget_line_id'] ?>" data-entity="<?= e(strtolower($bl['entity_type']) . '-' . $bl['entity_id']) ?>"><?= e(trim($bl['budget_code'] . ' ' . $bl['activity_name']) . ' (' . $bl['fiscal_year'] . ')') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- Section: Items -->
                <div style="font-size:10px;font-weight:800;letter-spacing:.09em;text-transform:uppercase;color:var(--ink-300);margin:18px 0 10px;padding-bottom:6px;border-bottom:1px solid var(--ink-50);">
                    Requested Items <span style="color:var(--red-fg);">*</span>
                </div>

                <div id="items-container">
                    <!-- Item row template (first row, not removable) -->
                    <div class="item-row" style="display:grid;grid-template-columns:3fr 1fr 1fr 2fr 3fr auto;gap:8px;align-items:end;margin-bottom:10px;background:var(--ink-50);padding:12px;border-radius:var(--radius-lg);border:1px solid var(--ink-100);">
                        <div class="form-group" style="margin:0;">
                            <label class="form-label">Item Name *</label>
                            <input type="text" name="item_name[]" class="form-control" required placeholder="e.g. A4 Printing Paper">
                        </div>
                        <div class="form-group" style="margin:0;">
                            <label class="form-label">Qty *</label>
                            <input type="number" name="item_qty[]" class="form-control" min="1" value="1" required>
                        </div>
                        <div class="form-group" style="margin:0;">
                            <label class="form-label">Unit</label>
                            <input type="text" name="item_unit[]" class="form-control" value="unit" placeholder="pcs, box...">
                        </div>
                        <div class="form-group" style="margin:0;">
                            <label class="form-label">Est. Unit Price (UGX)</label>
                            <input type="number" name="item_price[]" class="form-control" min="0" step="0.01" value="0"
                                   oninput="calcTotal()">
                        </div>
                        <div class="form-group" style="margin:0;">
                            <label class="form-label">Specifications / Notes</label>
                            <input type="text" name="item_spec[]" class="form-control" placeholder="Brand, colour, size...">
                        </div>
                        <div style="padding-bottom:2px;">
                            <button type="button" class="btn btn-sm" style="background:var(--ink-100);color:var(--ink-300);cursor:default;" disabled title="First row cannot be removed">
                                <i class="fas fa-minus"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Add item button + estimated total -->
                <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-top:6px;">
                    <button type="button" class="btn btn-sm btn-gray" onclick="addItemRow()">
                        <i class="fas fa-plus"></i> Add Another Item
                    </button>
                    <div style="font-size:14px;font-weight:800;color:var(--ink-700);">
                        Estimated Total: <span id="estimated-total" style="color:var(--brand-600);">UGX 0</span>
                    </div>
                </div>

                <div class="modal-actions" style="margin-top:20px;">
                    <button type="button" class="btn btn-gray" onclick="closeModal('requestModal')">Cancel</button>
                    <button type="submit" class="btn btn-dark">
                        <i class="fas fa-paper-plane"></i> Submit Request
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>


<!-- ------------------------------------------------------------------
     REJECT MODAL
     ------------------------------------------------------------------ -->
<div class="modal" id="rejectModal">
    <div class="modal-card modal-sm">
        <div class="modal-head">
            <h3><i class="fas fa-times-circle" style="color:var(--red-fg);margin-right:8px;"></i>Reject Request</h3>
            <button aria-label="Close" type="button" class="modal-close" onclick="closeModal('rejectModal')"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <div class="modal-body">
            <form method="POST">
                <input type="hidden" name="action" value="reject_request">
                <input type="hidden" name="procurement_id" id="reject_procurement_id">

                <p style="font-size:13px;color:var(--ink-400);margin-bottom:14px;">
                    Rejecting: <strong id="reject_title" style="color:var(--ink-700);"></strong>
                </p>

                <div class="form-group">
                    <label class="form-label">Reason for Rejection <span style="color:var(--red-fg);">*</span></label>
                    <textarea name="rejection_reason" class="form-control" required
                              placeholder="Explain why this request is being rejected..."></textarea>
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn btn-gray" onclick="closeModal('rejectModal')">Cancel</button>
                    <button type="submit" class="btn btn-red">
                        <i class="fas fa-times-circle"></i> Confirm Reject
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
/* -- Link type toggle -- */
function toggleLinkSelect() {
    const val  = document.getElementById('link_type').value;
    const proj = document.getElementById('link_project_wrap');
    const prog = document.getElementById('link_program_wrap');
    const none = document.getElementById('link_none_wrap');

    proj.style.display = val === 'project' ? 'block' : 'none';
    prog.style.display = val === 'program' ? 'block' : 'none';
    none.style.display = val === ''        ? 'block' : 'none';

    /* Clear the hidden one */
    if (val !== 'project') document.getElementById('link_project_id').value = '';
    if (val !== 'program') document.getElementById('link_program_id').value = '';
    filterBudgetLines();
}

/* Only the budget lines of the chosen project or program */
function filterBudgetLines() {
    const type = document.getElementById('link_type').value;
    const id = type ? document.getElementById('link_' + type + '_id').value : '';
    const select = document.getElementById('budget_line_id');
    let count = 0;
    select.querySelectorAll('option[data-entity]').forEach(function (o) {
        const match = id !== '' && o.dataset.entity === type + '-' + id;
        o.hidden = o.disabled = !match;
        if (match) count++;
        else if (o.selected) select.value = '';
    });
    document.getElementById('budget_line_wrap').style.display = count ? '' : 'none';
}
['link_project_id', 'link_program_id'].forEach(function (id) { document.getElementById(id).addEventListener('change', filterBudgetLines); });

/* -- Modal helpers -- */
function openModal(id)  { document.getElementById(id)?.classList.add('show');    document.body.style.overflow='hidden'; }
function closeModal(id) { document.getElementById(id)?.classList.remove('show'); document.body.style.overflow=''; }

window.addEventListener('click', function(e) {
    document.querySelectorAll('.modal.show').forEach(function(m) {
        if (e.target === m) { m.classList.remove('show'); document.body.style.overflow=''; }
    });
});
document.addEventListener('keydown', function(e) {
    if (e.key !== 'Escape') return;
    document.querySelectorAll('.modal.show').forEach(function(m) { m.classList.remove('show'); document.body.style.overflow=''; });
});

/* -- Reject modal -- */
function openRejectModal(data) {
    document.getElementById('reject_procurement_id').value = data.procurement_id || '';
    document.getElementById('reject_title').textContent    = data.title || '';
    openModal('rejectModal');
}

/* -- Expand / collapse items sub-row -- */
function toggleItems(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.style.display = el.style.display === 'none' ? 'table-row' : 'none';
}

/* -- Add item row -- */
function addItemRow() {
    const container = document.getElementById('items-container');
    const row = document.createElement('div');
    row.className = 'item-row';
    row.style.cssText = 'display:grid;grid-template-columns:3fr 1fr 1fr 2fr 3fr auto;gap:8px;align-items:end;margin-bottom:10px;background:var(--ink-50);padding:12px;border-radius:16px;border:1px solid var(--ink-100);';
    row.innerHTML = `
        <div class="form-group" style="margin:0;">
            <label class="form-label">Item Name *</label>
            <input type="text" name="item_name[]" class="form-control" required placeholder="e.g. Whiteboard Markers">
        </div>
        <div class="form-group" style="margin:0;">
            <label class="form-label">Qty *</label>
            <input type="number" name="item_qty[]" class="form-control" min="1" value="1" required>
        </div>
        <div class="form-group" style="margin:0;">
            <label class="form-label">Unit</label>
            <input type="text" name="item_unit[]" class="form-control" value="unit" placeholder="pcs, box...">
        </div>
        <div class="form-group" style="margin:0;">
            <label class="form-label">Est. Unit Price (UGX)</label>
            <input type="number" name="item_price[]" class="form-control" min="0" step="0.01" value="0" oninput="calcTotal()">
        </div>
        <div class="form-group" style="margin:0;">
            <label class="form-label">Specifications / Notes</label>
            <input type="text" name="item_spec[]" class="form-control" placeholder="Brand, colour, size...">
        </div>
        <div style="padding-bottom:2px;">
            <button type="button" class="btn btn-sm btn-red" onclick="removeRow(this)" title="Remove item">
                <i class="fas fa-minus"></i>
            </button>
        </div>
    `;
    container.appendChild(row);
    row.querySelector('input[name="item_name[]"]').focus();
}

function removeRow(btn) {
    btn.closest('.item-row')?.remove();
    calcTotal();
}

/* -- Calculate estimated total -- */
function calcTotal() {
    let total = 0;
    document.querySelectorAll('#items-container .item-row').forEach(function(row) {
        const qty   = parseFloat(row.querySelector('input[name="item_qty[]"]')?.value  || 0);
        const price = parseFloat(row.querySelector('input[name="item_price[]"]')?.value || 0);
        total += qty * price;
    });
    document.getElementById('estimated-total').textContent =
        'UGX ' + total.toLocaleString('en-UG', { minimumFractionDigits: 0, maximumFractionDigits: 0 });
}

/* Recalculate when qty changes too */
document.addEventListener('input', function(e) {
    if (e.target.name === 'item_qty[]') calcTotal();
});
</script>

<?php
ob_end_flush();
require 'includes/page-tabs.php';
require_once 'includes/footer.php';
?>