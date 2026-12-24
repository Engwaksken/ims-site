<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Departments (HR / Administrators) and KPI categories
|--------------------------------------------------------------------------
| view=departments  add, rename, set head, merge + delete departments;
|                   see who is in each one.
| view=categories   the KPI categories staff choose from on Create KPI.
| Logic in includes/departments.php.
*/

$page_title = 'Departments';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/departments.php';
check_login();

$canDept = dept_can_manage();
$canCat = dept_can_manage_categories();
if (!$canDept && !$canCat) {
    $_SESSION['notification'] = ['message' => 'You are not authorized to access that page.', 'type' => 'danger'];
    header('Location: ' . dashboard_url());
    exit;
}

$uid = (int)$_SESSION['user_id'];
$e = 'hr_h';

if (!dept_ensure_schema($conn)) {
    include 'includes/header.php';
    echo '<div class="card"><div class="card-body"><div class="alert alert-warning">Departments are unavailable: the departments table could not be read. Please contact the system administrator.</div></div></div>';
    include 'includes/footer.php';
    exit;
}

$views = [];
if ($canDept) {
    $views['departments'] = ['Departments', 'fa-sitemap'];
}
if ($canCat) {
    $views['categories'] = ['KPI categories', 'fa-tags'];
}
$view = array_key_exists((string)($_GET['view'] ?? ''), $views) ? (string)$_GET['view'] : array_key_first($views);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }
    $action = (string)($_POST['action'] ?? '');
    $result = match (true) {
        $action === 'dept_save' && $canDept => dept_save($conn, $_POST, $uid),
        $action === 'dept_delete' && $canDept => dept_delete($conn, (int)($_POST['department_id'] ?? 0), (int)($_POST['merge_into'] ?? 0), $uid),
        $action === 'dept_quick' && $canDept => (function () use ($conn, $uid) {
            $names = array_filter(array_map('trim', preg_split('/\r\n|\r|\n|,/', (string)($_POST['names'] ?? '')) ?: []));
            $added = 0;
            $skipped = [];
            foreach (array_slice(array_unique($names), 0, 50) as $name) {
                $r = dept_save($conn, ['department_name' => $name], $uid);
                $r['ok'] ? $added++ : $skipped[] = $name;
            }
            return hr_result($added > 0, $added . ' department' . ($added === 1 ? '' : 's') . ' added.' . ($skipped ? ' Skipped (already there or invalid): ' . implode(', ', $skipped) . '.' : ''));
        })(),
        $action === 'cat_save' && $canCat => kpi_category_save($conn, $_POST, $uid),
        $action === 'cat_delete' && $canCat => kpi_category_delete($conn, (int)($_POST['category_id'] ?? 0), (int)($_POST['move_to'] ?? 0), $uid),
        default => hr_result(false, 'You cannot do that here.'),
    };
    $_SESSION['notification'] = ['message' => $result['message'], 'type' => $result['ok'] ? 'success' : 'danger'];
    $back = str_starts_with($action, 'cat_') ? 'categories' : 'departments';
    header('Location: departments?view=' . $back, true, 303);
    exit;
}

$departments = $canDept ? dept_list($conn) : [];
$categories = $canCat ? kpi_category_list($conn, true) : [];
$staff = $canDept ? hr_staff_users($conn) : [];
$noDeptStaff = $canDept ? (int)(hr_row($conn, 'SELECT COUNT(*) AS n FROM employee_directory ed LEFT JOIN departments d ON d.department_id = ed.department_id WHERE d.department_id IS NULL')['n'] ?? 0) : 0;
$membersOf = (int)($_GET['members'] ?? 0);
$members = $view === 'departments' && $membersOf > 0 ? dept_members($conn, $membersOf) : [];
$membersDept = $members || $membersOf ? dept_get($conn, $membersOf) : null;

include 'includes/header.php';
?>
<link rel="stylesheet" href="css/hr.css">
<script src="js/hr-ui.js"></script>
<style>
.dept-code{display:inline-block;padding:1px 7px;border-radius:999px;background:var(--surface-hover);border:1px solid var(--border);font-size:12px;font-weight:600;margin-left:6px}
.dept-empty-start{display:grid;gap:12px;max-width:640px}
</style>

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-sitemap" aria-hidden="true"></i> Departments</h1>
            <p>The departments staff belong to and the KPI categories they set targets under. Staff choose these on their employee profile and when they create KPIs.</p>
        </div>
        <div class="hero-actions">
            <?php if (hr_can_manage()): ?><a href="hr-operations" class="btn"><i class="fas fa-people-roof" aria-hidden="true"></i> HR Operations</a><?php endif; ?>
            <?php if ($view === 'departments'): ?>
                <button type="button" class="btn btn-primary" onclick="deptOpen()"><i class="fas fa-plus" aria-hidden="true"></i> Add department</button>
            <?php else: ?>
                <button type="button" class="btn btn-primary" onclick="catOpen()"><i class="fas fa-plus" aria-hidden="true"></i> Add KPI category</button>
            <?php endif; ?>
        </div>
    </div>

    <?php if (count($views) > 1): ?>
    <div class="card hr-tabbar">
        <nav class="tab-nav" aria-label="Department views">
            <?php foreach ($views as $key => [$label, $icon]): ?>
                <a class="tab-btn<?= $view === $key ? ' active' : '' ?>" href="departments?view=<?= $key ?>"<?= $view === $key ? ' aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i> <?= $e($label) ?></a>
            <?php endforeach; ?>
        </nav>
    </div>
    <?php endif; ?>

<?php if ($view === 'departments'): ?>
    <div class="stats-grid reports-stats">
        <div class="stat-card"><div class="stat-icon bg-primary"><i class="fas fa-sitemap" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Departments</span><span class="stat-value"><?= count($departments) ?></span></div></div>
        <div class="stat-card"><div class="stat-icon bg-green"><i class="fas fa-users" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Staff profiles with a department</span><span class="stat-value"><?= array_sum(array_map('intval', array_column($departments, 'staff_count'))) ?></span></div></div>
        <div class="stat-card"<?= $noDeptStaff && hr_can_manage() ? ' data-stat-href="hr-operations?view=employees"' : '' ?>><div class="stat-icon bg-amber"><i class="fas fa-user-slash" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Profiles without a department</span><span class="stat-value"><?= $noDeptStaff ?></span></div></div>
    </div>

    <?php if (!$departments): ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i> Set up your departments</h3></div>
        <div class="card-body">
            <div class="alert alert-warning"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> No departments exist yet. Until you add them, staff cannot submit their employee profile or set KPIs.</div>
            <form method="POST" action="departments" class="dept-empty-start">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="dept_quick">
                <div class="form-group">
                    <label for="deptQuick" class="required">Department names, one per line</label>
                    <textarea id="deptQuick" name="names" class="form-control" rows="7" required>Programs
Finance
Operations &amp; Administration
Human Resources
Monitoring, Evaluation &amp; Learning
Communications
Executive Office</textarea>
                    <span class="form-hint">Edit this starter list to match your organisation, then add them all at once. You can rename, merge or delete them later.</span>
                </div>
                <div><button class="btn btn-primary"><i class="fas fa-plus" aria-hidden="true"></i> Add these departments</button></div>
            </form>
        </div>
    </div>
    <?php else: ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-list" aria-hidden="true"></i> All departments</h3></div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-stack hr-table"<?php if ($canDept): ?> data-bulk-delete="departments" data-bulk-delete-fields='{"action":"dept_delete","department_id":"{id}"}' data-bulk-delete-label="department|departments"<?php endif; ?>>
                    <thead><tr><th>Department</th><th>Head</th><th>Staff</th><th>KPIs</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($departments as $d): ?>
                        <tr<?= $canDept ? ' data-row-id="' . (int)$d['department_id'] . '"' : '' ?>>
                            <td data-label="Department"><strong><?= $e($d['department_name']) ?></strong><?php if (!empty($d['department_code'])): ?><span class="dept-code"><?= $e($d['department_code']) ?></span><?php endif; ?>
                                <?php if (!empty($d['description'])): ?><div class="hr-muted"><?= $e($d['description']) ?></div><?php endif; ?></td>
                            <td data-label="Head"><?= $e($d['head_name'] ?: '-') ?></td>
                            <td data-label="Staff"><a href="departments?view=departments&amp;members=<?= (int)$d['department_id'] ?>#members"><?= (int)$d['staff_count'] ?></a></td>
                            <td data-label="KPIs"><?= (int)$d['kpi_count'] ?></td>
                            <td data-label="Actions">
                                <div class="hr-inline">
                                    <button type="button" class="btn btn-sm btn-secondary" onclick='deptOpen(<?= json_encode([
                                        'department_id' => (int)$d['department_id'], 'department_name' => (string)$d['department_name'],
                                        'department_code' => (string)($d['department_code'] ?? ''), 'description' => (string)($d['description'] ?? ''),
                                        'head_user_id' => (int)($d['head_user_id'] ?? 0),
                                    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'><i class="fas fa-pen" aria-hidden="true"></i> Edit</button>
                                    <button type="button" class="btn btn-sm btn-danger" onclick='deptDelete(<?= (int)$d['department_id'] ?>, <?= json_encode((string)$d['department_name'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>, <?= (int)$d['staff_count'] + (int)$d['kpi_count'] ?>)'><i class="fas fa-trash" aria-hidden="true"></i> Delete</button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <?php if ($membersDept): ?>
    <div class="card" id="members">
        <div class="card-header"><h3><i class="fas fa-users" aria-hidden="true"></i> Staff in <?= $e($membersDept['department_name']) ?></h3></div>
        <div class="card-body">
            <?php if (!$members): ?>
                <div class="empty-state"><i class="fas fa-user-slash" aria-hidden="true"></i><p>Nobody is in this department yet. Staff choose their department on My Employee Profile; HR can also set it in HR Operations &rsaquo; Employees.</p></div>
            <?php else: ?>
                <div class="table-responsive"><table class="table table-stack hr-table">
                    <thead><tr><th>Name</th><th>Job title</th><th>Profile</th></tr></thead>
                    <tbody><?php foreach ($members as $m): ?>
                        <tr><td data-label="Name"><?= $e($m['full_name']) ?></td><td data-label="Job title"><?= $e($m['job_title'] ?: '-') ?></td><td data-label="Profile"><?= $e($m['status'] ?: '-') ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
    <?php endif; ?>

<?php else: ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-tags" aria-hidden="true"></i> KPI categories</h3></div>
        <div class="card-body">
            <p class="hr-muted">Staff pick one of these for every KPI. Keep the list short and clear; the description is shown to staff as guidance.</p>
            <div class="table-responsive">
                <table class="table table-stack hr-table"<?php if ($canCat): ?> data-bulk-delete="departments?view=categories" data-bulk-delete-fields='{"action":"cat_delete","category_id":"{id}"}' data-bulk-delete-label="category|categories"<?php endif; ?>>
                    <thead><tr><th>Category</th><th>Guidance for staff</th><th>KPIs</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($categories as $c): ?>
                        <tr<?= $canCat ? ' data-row-id="' . (int)$c['category_id'] . '"' : '' ?>>
                            <td data-label="Category"><strong><?= $e($c['category_name']) ?></strong><?php if (!empty($c['category_code'])): ?><span class="dept-code"><?= $e($c['category_code']) ?></span><?php endif; ?></td>
                            <td data-label="Guidance"><?= $e($c['description'] ?? '') ?: '<span class="hr-muted">-</span>' ?></td>
                            <td data-label="KPIs"><?= (int)($c['kpi_count'] ?? 0) ?></td>
                            <td data-label="Actions">
                                <div class="hr-inline">
                                    <button type="button" class="btn btn-sm btn-secondary" onclick='catOpen(<?= json_encode([
                                        'category_id' => (int)$c['category_id'], 'category_name' => (string)$c['category_name'],
                                        'category_code' => (string)($c['category_code'] ?? ''), 'description' => (string)($c['description'] ?? ''),
                                    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'><i class="fas fa-pen" aria-hidden="true"></i> Edit</button>
                                    <button type="button" class="btn btn-sm btn-danger" onclick='catDelete(<?= (int)$c['category_id'] ?>, <?= json_encode((string)$c['category_name'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>, <?= (int)($c['kpi_count'] ?? 0) ?>)'><i class="fas fa-trash" aria-hidden="true"></i> Delete</button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>
</div>

<?php if ($canDept): ?>
<!-- Add / edit department -->
<div id="deptModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="deptTitle" aria-hidden="true">
    <div class="modal-content">
        <div class="modal-header"><h3 id="deptTitle"><i class="fas fa-sitemap" aria-hidden="true"></i> <span>Add department</span></h3><button type="button" class="close" aria-label="Close" onclick="closeModal('deptModal')"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="departments" id="deptForm">
            <div class="modal-body">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="dept_save">
                <input type="hidden" name="department_id" value="0">
                <div class="hr-form-grid">
                    <div class="form-group is-wide"><label for="dName" class="required">Department name</label><input id="dName" name="department_name" class="form-control" maxlength="150" required></div>
                    <div class="form-group"><label for="dCode">Short code</label><input id="dCode" name="department_code" class="form-control" maxlength="20" placeholder="e.g. FIN"></div>
                    <div class="form-group"><label for="dHead">Head of department</label><select id="dHead" name="head_user_id" class="form-control"><option value="0">-</option><?php foreach ($staff as $s): ?><option value="<?= (int)$s['user_id'] ?>"><?= $e($s['full_name']) ?></option><?php endforeach; ?></select></div>
                    <div class="form-group is-wide"><label for="dDesc">What the department does</label><textarea id="dDesc" name="description" class="form-control" rows="2"></textarea></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('deptModal')">Cancel</button><button class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Save</button></div>
        </form>
    </div>
</div>

<!-- Delete (and merge) department -->
<div id="deptDelModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="deptDelTitle" aria-hidden="true">
    <div class="modal-content">
        <div class="modal-header"><h3 id="deptDelTitle"><i class="fas fa-trash" aria-hidden="true"></i> <span>Delete department</span></h3><button type="button" class="close" aria-label="Close" onclick="closeModal('deptDelModal')"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="departments">
            <div class="modal-body">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="dept_delete">
                <input type="hidden" name="department_id" value="0">
                <p id="deptDelText"></p>
                <div class="form-group" id="deptMergeGroup">
                    <label for="dMerge" class="required">Move its staff and KPIs to</label>
                    <select id="dMerge" name="merge_into" class="form-control"><option value="">Choose a department</option><?php foreach ($departments as $d): ?><option value="<?= (int)$d['department_id'] ?>"><?= $e($d['department_name']) ?></option><?php endforeach; ?></select>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('deptDelModal')">Cancel</button><button class="btn btn-danger"><i class="fas fa-trash" aria-hidden="true"></i> Delete</button></div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($canCat): ?>
<!-- Add / edit KPI category -->
<div id="catModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="catTitle" aria-hidden="true">
    <div class="modal-content">
        <div class="modal-header"><h3 id="catTitle"><i class="fas fa-tags" aria-hidden="true"></i> <span>Add KPI category</span></h3><button type="button" class="close" aria-label="Close" onclick="closeModal('catModal')"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="departments" id="catForm">
            <div class="modal-body">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="cat_save">
                <input type="hidden" name="category_id" value="0">
                <div class="hr-form-grid">
                    <div class="form-group is-wide"><label for="cName" class="required">Category name</label><input id="cName" name="category_name" class="form-control" maxlength="150" required></div>
                    <div class="form-group"><label for="cCode">Short code</label><input id="cCode" name="category_code" class="form-control" maxlength="20"></div>
                    <div class="form-group is-wide"><label for="cDesc">Guidance for staff</label><textarea id="cDesc" name="description" class="form-control" rows="2" placeholder="Which KPIs belong here?"></textarea></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('catModal')">Cancel</button><button class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Save</button></div>
        </form>
    </div>
</div>

<div id="catDelModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="catDelTitle" aria-hidden="true">
    <div class="modal-content">
        <div class="modal-header"><h3 id="catDelTitle"><i class="fas fa-trash" aria-hidden="true"></i> <span>Delete KPI category</span></h3><button type="button" class="close" aria-label="Close" onclick="closeModal('catDelModal')"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="POST" action="departments">
            <div class="modal-body">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="cat_delete">
                <input type="hidden" name="category_id" value="0">
                <p id="catDelText"></p>
                <div class="form-group" id="catMoveGroup">
                    <label for="cMove" class="required">Move its KPIs to</label>
                    <select id="cMove" name="move_to" class="form-control"><option value="">Choose a category</option><?php foreach ($categories as $c): ?><option value="<?= (int)$c['category_id'] ?>"><?= $e($c['category_name']) ?></option><?php endforeach; ?></select>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" onclick="closeModal('catDelModal')">Cancel</button><button class="btn btn-danger"><i class="fas fa-trash" aria-hidden="true"></i> Delete</button></div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    function fill(form, data) {
        Object.keys(data).forEach(function (k) { if (form.elements[k]) { form.elements[k].value = data[k]; } });
    }
    function prepDelete(modalId, idName, id, text, used, selectId, groupId) {
        var modal = document.getElementById(modalId);
        var form = modal.querySelector('form');
        form.elements[idName].value = id;
        document.getElementById(modalId === 'deptDelModal' ? 'deptDelText' : 'catDelText').textContent = text;
        var select = document.getElementById(selectId);
        Array.from(select.options).forEach(function (o) { o.hidden = o.value === String(id); });
        select.value = '';
        select.required = used > 0;
        document.getElementById(groupId).hidden = used === 0;
        openModal(modalId);
    }
    window.deptOpen = function (d) {
        var form = document.getElementById('deptForm');
        form.reset();
        fill(form, d || { department_id: 0, head_user_id: 0 });
        document.querySelector('#deptTitle span').textContent = d ? 'Edit department' : 'Add department';
        openModal('deptModal');
        setTimeout(function () { form.elements.department_name.focus(); }, 50);
    };
    window.deptDelete = function (id, name, used) {
        prepDelete('deptDelModal', 'department_id', id,
            used > 0 ? '"' + name + '" still has staff or KPIs. Choose where to move them, then it will be deleted.' : 'Delete "' + name + '"? Nobody is in it.',
            used, 'dMerge', 'deptMergeGroup');
    };
    window.catOpen = function (c) {
        var form = document.getElementById('catForm');
        form.reset();
        fill(form, c || { category_id: 0 });
        document.querySelector('#catTitle span').textContent = c ? 'Edit KPI category' : 'Add KPI category';
        openModal('catModal');
        setTimeout(function () { form.elements.category_name.focus(); }, 50);
    };
    window.catDelete = function (id, name, used) {
        prepDelete('catDelModal', 'category_id', id,
            used > 0 ? '"' + name + '" is used by ' + used + ' KPI(s). Choose the category to move them to.' : 'Delete "' + name + '"? No KPI uses it.',
            used, 'cMove', 'catMoveGroup');
    };
})();
</script>
<?php include 'includes/footer.php'; ?>
