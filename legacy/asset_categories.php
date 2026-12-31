<?php
declare(strict_types=1);

ob_start();

require_once 'includes/config.php';
require_once 'includes/asset-categories.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($conn) || !$conn instanceof mysqli) {
    $conn = db_connect();
}

// Authorise BEFORE processing any state-changing POST action.
check_role(['Administrator', 'Operations/Admin', 'Accountant']);

handleCategoryPostActions($conn);

if (!function_exists('e')) {
    function e($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/** Run a query and return its rows. A failure is logged and shown as a short message, never a crash. */
function category_rows(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $rows = category_try_rows($conn, $sql, $types, $params);

    if ($rows === null) {
        http_response_code(500);
        die('<h3>Asset categories could not be loaded</h3><p>' . e(ims_db_error($conn->error ?: 'Query failed')) . '</p>');
    }

    return $rows;
}

function category_try_rows(mysqli $conn, string $sql, string $types = '', array $params = []): ?array
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return null;
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $res = $stmt->execute() ? $stmt->get_result() : false;

    return $res ? $res->fetch_all(MYSQLI_ASSOC) : null;
}

/**
 * Add request_count and asset_count to each category. They are counted one table
 * at a time: joining both multiplies every request by every asset, which the
 * database server can refuse to run. A count that fails is null, shown as "-".
 */
function category_add_counts(mysqli $conn, array $rows): array
{
    foreach (['request_count' => 'asset_requests', 'asset_count' => 'assets'] as $field => $table) {
        $counts = category_try_rows($conn, "SELECT category_id, COUNT(*) AS total FROM $table WHERE category_id IS NOT NULL GROUP BY category_id");
        if ($counts === null) {
            error_log("Asset categories: could not count $table: " . $conn->error);
        } else {
            $counts = array_column($counts, 'total', 'category_id');
        }
        foreach ($rows as &$row) {
            $row[$field] = $counts === null ? null : (int)($counts[$row['category_id']] ?? 0);
        }
        unset($row);
    }

    return $rows;
}

function category_count_text(?int $count): string
{
    return $count === null ? '-' : number_format($count);
}

function category_date(mixed $value): string
{
    $time = strtotime((string)$value);

    return $time !== false && $time > 0 ? date('d M Y H:i', $time) : '-';
}

$search = trim((string)($_GET['search'] ?? ''));
$page   = max(1, (int)($_GET['page'] ?? 1));
$limit  = 10;
$offset = ($page - 1) * $limit;

$where  = "WHERE 1=1";
$params = [];
$types  = "";

if ($search !== '') {
    $where .= "
        AND (
            c.category_name LIKE ?
            OR c.description LIKE ?
        )
    ";

    $like = "%{$search}%";
    $params[] = $like;
    $params[] = $like;
    $types .= "ss";
}

// c.* because created_at is not in every copy of this table.
$listSql = "SELECT c.* FROM asset_categories c $where ORDER BY c.category_name ASC";

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $rows = category_add_counts($conn, category_rows($conn, $listSql, $types, $params));

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=asset_categories.csv');

    $out = fopen('php://output', 'w');
    ims_fputcsv($out, ['ID', 'Category Name', 'Description', 'Asset Requests', 'Assets', 'Created At']);

    foreach ($rows as $row) {
        ims_fputcsv($out, [
            $row['category_id'],
            $row['category_name'],
            $row['description'],
            $row['request_count'],
            $row['asset_count'],
            $row['created_at'] ?? '',
        ]);
    }

    fclose($out);
    exit;
}

if (isset($_GET['export']) && $_GET['export'] === 'pdf') {
    foreach ([__DIR__ . '/vendor/autoload.php', dirname(__DIR__) . '/vendor/autoload.php'] as $ims_autoload) { if (is_file($ims_autoload)) { require_once $ims_autoload; break; } }

    $rows = category_add_counts($conn, category_rows($conn, $listSql, $types, $params));

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $html = '
    <style>
        body{font-family:DejaVu Sans,sans-serif;font-size:11px;color:#222}
        h2{color:#ff5722;margin-bottom:4px}
        .muted{color:#666;font-size:10px;margin-bottom:14px}
        table{width:100%;border-collapse:collapse}
        th{background:#ff5722;color:#fff;padding:7px;text-align:left}
        td{border:1px solid #ddd;padding:6px;vertical-align:top}
    </style>

    <h2>Asset Categories</h2>
    <div class="muted">Generated on ' . date('d M Y, h:i A') . '</div>

    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>Category</th>
                <th>Description</th>
                <th>Requests</th>
                <th>Assets</th>
                <th>Created</th>
            </tr>
        </thead>
        <tbody>';

    if (empty($rows)) {
        $html .= '<tr><td colspan="6">No categories found.</td></tr>';
    }

    foreach ($rows as $row) {
        $html .= '
            <tr>
                <td>CAT-' . str_pad((string)$row['category_id'], 4, '0', STR_PAD_LEFT) . '</td>
                <td>' . htmlspecialchars((string)$row['category_name'], ENT_QUOTES, 'UTF-8') . '</td>
                <td>' . nl2br(htmlspecialchars((string)($row['description'] ?: '-'), ENT_QUOTES, 'UTF-8')) . '</td>
                <td>' . category_count_text($row['request_count']) . '</td>
                <td>' . category_count_text($row['asset_count']) . '</td>
                <td>' . category_date($row['created_at'] ?? '') . '</td>
            </tr>';
    }

    $html .= '</tbody></table>';

    $options = new Dompdf\Options();
    $options->set('isRemoteEnabled', true);
    $options->set('defaultFont', 'DejaVu Sans');

    $dompdf = new Dompdf\Dompdf($options);
    require_once __DIR__ . '/includes/pdf-branding.php';
    ims_pdf_load($dompdf, $html);
    $dompdf->setPaper('A4', 'landscape');
    $dompdf->render();
require_once __DIR__ . '/includes/pdf-branding.php';
ims_brand_pdf($dompdf);
    $dompdf->stream('asset_categories.pdf', ['Attachment' => true]);
    exit;
}

$totalRows = (int)(category_rows($conn, "SELECT COUNT(*) AS total FROM asset_categories c $where", $types, $params)[0]['total'] ?? 0);
$totalPages = max(1, (int)ceil($totalRows / $limit));

$categories = category_add_counts($conn, category_rows($conn, "$listSql LIMIT $limit OFFSET $offset", $types, $params));

$page_title = 'Asset Categories';

require_once 'includes/header.php';

if (function_exists('check_role')) {
    check_role(['Administrator', 'Operations/Admin', 'Accountant']);
}

$success_msg = $_SESSION['success'] ?? '';
$error_msg   = $_SESSION['error'] ?? '';

// Entries that could not be saved come back in the form.
$add_again = $_SESSION['category_add_rows'] ?? [];
unset($_SESSION['success'], $_SESSION['error'], $_SESSION['category_add_rows']);

/** One category in the Add Categories form; $i is its number in the posted list. */
function category_add_row(string $i, array $row = []): void
{
    ?>
    <div class="repeat-row" data-repeat-row>
        <div class="repeat-head">
            <strong>Category <span data-repeat-number>1</span></strong>
            <button type="button" class="btn btn-sm btn-gray" data-repeat-remove hidden><i class="fas fa-trash" aria-hidden="true"></i> Remove</button>
        </div>
        <div class="form-group full">
            <label class="form-label" for="add_category_name_<?= $i ?>">Category Name *</label>
            <input type="text" name="items[<?= $i ?>][category_name]" id="add_category_name_<?= $i ?>" class="form-control" value="<?= e($row['category_name'] ?? '') ?>" placeholder="For example Laptops, Tablets or Furniture" required>
        </div>
        <div class="form-group full">
            <label class="form-label" for="add_category_description_<?= $i ?>">Description</label>
            <textarea name="items[<?= $i ?>][description]" id="add_category_description_<?= $i ?>" class="form-control" placeholder="What belongs in this category, for example all staff and training laptops"><?= e($row['description'] ?? '') ?></textarea>
        </div>
    </div>
    <?php
}
?>

<link rel="stylesheet" href="css/assets.css?v=<?= (int)@filemtime(dirname(__DIR__) . '/public/css/assets.css') ?>">

<div class="assets-wrap">

    <div class="page-hero">
        <div>
            <h1><i class="fas fa-tags"></i> Asset Categories</h1>
            <p>Create, search, export, and manage asset request categories.</p>
        </div>

        <div class="hero-actions">
            <a href="manage_assets" class="btn">
                <i class="fas fa-boxes-stacked"></i> Manage Assets
            </a>

            <button type="button" class="btn btn-primary" onclick="openModal('addCategoryModal')">
                <i class="fas fa-plus-circle"></i> Add Categories
            </button>
        </div>
    </div>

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

    <div class="panel">
        <div class="panel-head">
            <h3><i class="fas fa-filter"></i> Search & Export</h3>
        </div>

        <div class="panel-body">
            <form method="GET" class="filters-bar" role="search">
                <div class="form-group filters-grow">
                    <label class="form-label">Search</label>
                    <input
                        type="text"
                        name="search"
                        class="form-control"
                        placeholder="Search category or description..."
                        value="<?= e($search) ?>"
                    >
                </div>

                <div class="filters-actions">
                    <div class="actions">
                        <button type="submit" class="btn btn-dark">
                            <i class="fas fa-search"></i> Search
                        </button>

                        <a href="asset_categories" class="btn btn-gray">
                            <i class="fas fa-rotate-left"></i> Reset
                        </a>

                        <a href="asset_categories?search=<?= urlencode($search) ?>&export=csv" class="btn btn-green">
                            <i class="fas fa-file-csv"></i> CSV
                        </a>

                        <a href="asset_categories?search=<?= urlencode($search) ?>&export=pdf" class="btn btn-red">
                            <i class="fas fa-file-pdf"></i> PDF
                        </a>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">
            <h3><i class="fas fa-list"></i> Categories</h3>
            <span class="note"><?= number_format($totalRows) ?> category(s)</span>
        </div>

        <div class="panel-body">
            <div class="table-wrap">
                <table class="table" data-bulk-delete="asset_categories.php" data-bulk-delete-fields='{"action":"delete_category","category_id":"{id}"}' data-bulk-delete-label="category|categories">
                    <thead>
                    <tr>
                        <th>Category</th>
                        <th>Description</th>
                        <th>Requests</th>
                        <th>Assets</th>
                        <th>Created</th>
                        <th>Actions</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($categories)): ?>
                        <tr>
                            <td colspan="6">No categories found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($categories as $category): ?>
                        <tr data-row-id="<?= (int)$category['category_id'] ?>">
                            <td>
                                <strong><?= e($category['category_name']) ?></strong><br>
                                <span class="note">CAT-<?= str_pad((string)$category['category_id'], 4, '0', STR_PAD_LEFT) ?></span>
                            </td>

                            <td><?= nl2br(e($category['description'] ?: '-')) ?></td>

                            <td>
                                <span class="badge badge-approved">
                                    <?= category_count_text($category['request_count']) ?> requests
                                </span>
                            </td>

                            <td>
                                <span class="badge badge-assigned">
                                    <?= category_count_text($category['asset_count']) ?> assets
                                </span>
                            </td>

                            <td>
                                <?= category_date($category['created_at'] ?? '') ?>
                            </td>

                            <td>
                                <div class="actions">
                                    <button
                                        type="button"
                                        class="btn btn-sm btn-gray"
                                        onclick='openEditCategoryModal(<?= json_encode($category, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                                    >
                                        <i class="fas fa-edit"></i>
                                    </button>

                                    <form method="POST" onsubmit="return confirm('Delete this category?');">
                                        <input type="hidden" name="action" value="delete_category">
                                        <input type="hidden" name="category_id" value="<?= (int)$category['category_id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-red">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>

                </table>
            </div>

            <?php if ($totalPages > 1): ?>
                <div class="modal-actions" style="justify-content:center;">
                    <?php if ($page > 1): ?>
                        <a class="btn btn-gray" href="?search=<?= urlencode($search) ?>&page=<?= $page - 1 ?>">
                            <i class="fas fa-chevron-left"></i> Previous
                        </a>
                    <?php endif; ?>

                    <span class="btn btn-soft">
                        Page <?= number_format($page) ?> of <?= number_format($totalPages) ?>
                    </span>

                    <?php if ($page < $totalPages): ?>
                        <a class="btn btn-gray" href="?search=<?= urlencode($search) ?>&page=<?= $page + 1 ?>">
                            Next <i class="fas fa-chevron-right"></i>
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

        </div>
    </div>

</div>

<div class="modal<?= $add_again ? ' show' : '' ?>" id="addCategoryModal">
    <div class="modal-card modal-sm">
        <div class="modal-head">
            <h3>Add Categories</h3>
            <button aria-label="Close" type="button" class="modal-close" onclick="closeModal('addCategoryModal')"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>

        <div class="modal-body">
            <?php if ($add_again && $error_msg): ?>
                <div class="alert alert-error" role="alert"><i class="fas fa-exclamation-circle" aria-hidden="true"></i> <?= e($error_msg) ?></div>
            <?php endif; ?>
            <form method="POST">
                <input type="hidden" name="action" value="add_category">

                <div data-repeat data-repeat-max="<?= CATEGORY_ADD_MAX ?>">
                    <div data-repeat-list>
                        <?php foreach (array_values($add_again ?: [[]]) as $i => $row) { category_add_row((string)$i, $row); } ?>
                    </div>
                    <template><?php category_add_row('__i__'); ?></template>
                    <button type="button" class="btn btn-gray" data-repeat-add>
                        <i class="fas fa-plus" aria-hidden="true"></i> Add another category
                    </button>
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn btn-gray" onclick="closeModal('addCategoryModal')">Cancel</button>
                    <button type="submit" class="btn btn-dark">
                        <i class="fas fa-save"></i> Save
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal" id="editCategoryModal">
    <div class="modal-card modal-sm">
        <div class="modal-head">
            <h3>Edit Category</h3>
            <button aria-label="Close" type="button" class="modal-close" onclick="closeModal('editCategoryModal')"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>

        <div class="modal-body">
            <form method="POST">
                <input type="hidden" name="action" value="update_category">
                <input type="hidden" name="category_id" id="edit_category_id">

                <div class="form-group full">
                    <label class="form-label">Category Name *</label>
                    <input type="text" name="category_name" id="edit_category_name" class="form-control" placeholder="For example Laptops, Tablets or Furniture" required>
                </div>

                <div class="form-group full">
                    <label class="form-label">Description</label>
                    <textarea name="description" id="edit_description" class="form-control" placeholder="What belongs in this category, for example all staff and training laptops"></textarea>
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn btn-gray" onclick="closeModal('editCategoryModal')">Cancel</button>
                    <button type="submit" class="btn btn-dark">
                        <i class="fas fa-save"></i> Update Category
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function openModal(id) {
    const modal = document.getElementById(id);
    if (modal) modal.classList.add('show');
}

function closeModal(id) {
    const modal = document.getElementById(id);
    if (modal) modal.classList.remove('show');
}

window.addEventListener('click', function (e) {
    document.querySelectorAll('.modal.show').forEach(function (modal) {
        if (e.target === modal) {
            modal.classList.remove('show');
        }
    });
});

function openEditCategoryModal(data) {
    document.getElementById('edit_category_id').value = data.category_id || '';
    document.getElementById('edit_category_name').value = data.category_name || '';
    document.getElementById('edit_description').value = data.description || '';

    openModal('editCategoryModal');
}
</script>

<script src="js/repeat-rows.js?v=<?= (int)@filemtime(dirname(__DIR__) . '/public/js/repeat-rows.js') ?>"></script>
<?php require_once 'includes/footer.php'; ?>