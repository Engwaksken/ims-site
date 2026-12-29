<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/kpi-privacy.php';
require_once __DIR__ . '/includes/performance.php'; // plan links, supervisor approval

// Check if user is logged in
if (empty($_SESSION['user_id'])) {
    header("Location: login");
    exit();
}

const KPI_REVIEWER_ROLES = ['Administrator', 'Programs Lead', 'MEAL Lead', 'Operations/Admin', 'HR'];
const KPI_QUARTER_STATUSES = ['Not Started', 'In Progress', 'Completed', 'Delayed'];
const KPI_COMMENT_QUARTERS = ['Q1', 'Q2', 'Q3', 'Q4', 'Annual'];
const KPI_COMMENT_TYPES = ['Progress Update', 'Challenge', 'Achievement', 'Feedback', 'Review'];

$current_user_id = (int) $_SESSION['user_id'];
pm_ensure_schema($conn);
$is_kpi_reviewer = ims_allowed('kpis.comment_all', KPI_REVIEWER_ROLES, "Comment on any staff member's KPI");

// Legacy GET links (?action=submit|delete&id=) are still accepted, but only
// with a valid csrf_token query parameter; POST is CSRF-checked globally.
$action = (string) ($_POST['action'] ?? '');
if ($action === '' && isset($_GET['action']) && in_array($_GET['action'], ['submit', 'delete'], true)) {
    csrf_protect(true);
    $action = (string) $_GET['action'];
    $_POST['kpi_id'] = (int) ($_GET['id'] ?? 0);
}
if ($action === 'edit') {
    $action = 'update'; // edit form posts action=edit
}

// ======================
// HELPERS
// ======================

function kpi_fetch(mysqli $conn, int $kpi_id): ?array
{
    $stmt = $conn->prepare("SELECT * FROM kpis WHERE kpi_id = ? LIMIT 1");
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $kpi_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row ?: null;
}

function kpi_redirect(string $location, ?string $message = null, string $type = 'info'): never
{
    if ($message !== null) {
        send_notification($_SESSION['user_id'], $message, $type);
    }
    header("Location: $location");
    exit();
}

function kpi_add_history(mysqli $conn, int $kpi_id, int $reviewer_id, string $type, string $comments): void
{
    $stmt = $conn->prepare("INSERT INTO kpi_review_history (kpi_id, reviewer_id, review_type, review_comments) VALUES (?, ?, ?, ?)");
    if ($stmt) {
        $stmt->bind_param('iiss', $kpi_id, $reviewer_id, $type, $comments);
        $stmt->execute();
        $stmt->close();
    }
}

function kpi_owned_or_redirect(mysqli $conn, int $kpi_id, int $user_id, string $verb): array
{
    $kpi = kpi_fetch($conn, $kpi_id);
    if (!$kpi) {
        kpi_redirect('my-kpis', 'KPI not found', 'danger');
    }
    if ((int) $kpi['user_id'] !== $user_id) {
        kpi_redirect('my-kpis', "You do not have permission to $verb this KPI", 'danger');
    }
    return $kpi;
}

function kpi_review_back(int $kpi_id): string
{
    $list = kpi_is_board_chair() ? 'board-kpis' : (pm_can_backup_kpis() ? 'kpi-management' : 'team-performance');
    $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    return str_contains($referer, 'view-kpi') ? "view-kpi?id=$kpi_id" : $list;
}

/** KPI name for the activity log, which administrators read: the Executive Director's is not written there. */
function kpi_log_title(mysqli $conn, int $owner_id, string $title): string
{
    return kpi_is_private($conn, $owner_id) ? '(private to the Board Chair)' : $title;
}

function calculate_overall_achievement(mysqli $conn, int $kpi_id): void
{
    $kpi = kpi_fetch($conn, $kpi_id);
    if (!$kpi) {
        return;
    }

    $valid_achievements = array_filter(
        [$kpi['q1_achievement'], $kpi['q2_achievement'], $kpi['q3_achievement'], $kpi['q4_achievement']],
        fn($a) => $a !== null
    );
    $reported = count(array_filter([$kpi['q1_actual'], $kpi['q2_actual'], $kpi['q3_actual'], $kpi['q4_actual']], fn($a) => $a !== null));

    if (empty($valid_achievements)) {
        return;
    }

    $overall = round(array_sum(array_map('floatval', $valid_achievements)) / count($valid_achievements), 2);
    // A KPI with weekly results stays open, so the rest of the last quarter can still be reported.
    $done = $reported === 4 && !pm_results($conn, $kpi_id) ? 1 : 0;

    $stmt = $conn->prepare("UPDATE kpis SET overall_achievement = ?, status = IF(? = 1, 'Completed', status) WHERE kpi_id = ?");
    if ($stmt) {
        $stmt->bind_param('dii', $overall, $done, $kpi_id);
        $stmt->execute();
        $stmt->close();
    }
}

/** Tell the person's supervisor that a KPI is waiting for review. */
function kpi_notify_supervisor(mysqli $conn, int $user_id, int $kpi_id, string $title): void
{
    if (kpi_is_private($conn, $user_id)) {
        foreach (board_chairs($conn) as $chair) {
            notify_user((int) $chair['user_id'], 'KPI to review', "The Executive Director submitted the KPI '$title' for your approval.", 'info', $kpi_id, 'kpi');
        }
        return;
    }
    $name = (string) (hr_users_by_ids($conn, [$user_id])[0]['full_name'] ?? 'A team member');
    foreach (pm_reviewers_of($conn, $user_id) as $reviewer) {   // the supervisor, or HR when there is none
        if ($reviewer !== $user_id) {
            notify_user($reviewer, 'KPI to review', "$name submitted the KPI '$title' for review.", 'info', $kpi_id, 'kpi');
        }
    }
}

// Get user's department (authoritative - never trust department_id from the form)
$user_dept = null;
$stmt = $conn->prepare("SELECT department_id FROM employee_directory WHERE user_id = ? LIMIT 1");
if ($stmt) {
    $stmt->bind_param('i', $current_user_id);
    $stmt->execute();
    $user_dept = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

// ======================
// CREATE / UPDATE KPI
// ======================
// Shared by both actions. "Save draft" only needs a title and category, so staff can stop
// part-way; "Submit" is checked in full. A failed save sends the person back
// to the form with everything they typed (session kpi_form_old).
if ($action === 'create' || $action === 'update') {
    $is_update = $action === 'update';
    $kpi_id = $is_update ? (int) ($_POST['kpi_id'] ?? 0) : 0;
    $kpi_data = null;
    if ($is_update) {
        $kpi_data = kpi_owned_or_redirect($conn, $kpi_id, $current_user_id, 'edit');
        if (!in_array($kpi_data['status'], ['Draft', 'Rejected'], true)) {
            kpi_redirect("view-kpi?id=$kpi_id", 'Only draft or rejected KPIs can be edited', 'danger');
        }
    }
    $form_url = $is_update ? "edit-kpi?id=$kpi_id" : 'create-kpi';
    $submitting = isset($_POST['submit_kpi']);

    $num = static function (string $key): float {
        $v = str_replace([',', ' '], '', (string) ($_POST[$key] ?? ''));
        return is_numeric($v) ? (float) $v : 0.0;
    };
    $fiscal_year = (int) ($_POST['fiscal_year'] ?? date('Y'));
    $category_id = (int) ($_POST['category_id'] ?? 0);
    $kpi_title = sanitize_input($_POST['kpi_title'] ?? '');
    $kpi_description = sanitize_input($_POST['kpi_description'] ?? '');
    $measurement_criteria = sanitize_input($_POST['measurement_criteria'] ?? '');
    $target_value = $num('target_value');
    $unit_of_measure = mb_substr(sanitize_input($_POST['unit_of_measure'] ?? ''), 0, 50);
    $weight_percentage = $num('weight_percentage');
    $quarter_mode = in_array($_POST['quarter_mode'] ?? '', ['even', 'same', 'custom'], true) ? $_POST['quarter_mode'] : 'custom';
    $q = [$num('q1_target'), $num('q2_target'), $num('q3_target'), $num('q4_target')];

    // Quarters left empty: fill them from the yearly target (the old form
    // made people type all four by hand).
    if ($target_value > 0 && array_sum($q) <= 0) {
        if ($quarter_mode === 'same') {
            $q = array_fill(0, 4, $target_value);
        } else {
            $each = floor($target_value / 4 * 100) / 100;
            $q = [$each, $each, $each, round($target_value - $each * 3, 2)];
        }
    }
    [$q1_target, $q2_target, $q3_target, $q4_target] = $q;

    // Department: the profile's, else the one chosen on the form.
    $department_id = (int) ($user_dept['department_id'] ?? 0);
    if ($department_id <= 0) {
        $picked = (int) ($_POST['department_id'] ?? 0);
        if ($picked > 0) {
            $d = $conn->prepare('SELECT department_id FROM departments WHERE department_id = ?');
            $d->bind_param('i', $picked);
            $d->execute();
            $department_id = $d->get_result()->fetch_assoc() ? $picked : 0;
            $d->close();
        }
        if ($department_id <= 0 && $is_update) {
            $department_id = (int) ($kpi_data['department_id'] ?? 0);
        }
    }

    $errors = [];
    if ($kpi_title === '') {
        $errors[] = 'give the KPI a name';
    }
    if ($fiscal_year < 2000 || $fiscal_year > (int) date('Y') + 5) {
        $errors[] = 'choose a valid year';
    }
    if ($weight_percentage < 0 || $weight_percentage > 100) {
        $errors[] = 'the weight must be between 0 and 100';
    }
    if ($target_value < 0 || min($q) < 0) {
        $errors[] = 'targets cannot be negative';
    }
    if ($category_id > 0) {
        $c = $conn->prepare('SELECT category_id FROM kpi_categories WHERE category_id = ?');
        $c->bind_param('i', $category_id);
        $c->execute();
        $category_id = $c->get_result()->fetch_assoc() ? $category_id : 0;
        $c->close();
    }
    if ($category_id <= 0) {
        $errors[] = 'choose a category';
    }
    if ($submitting) {
        if ($measurement_criteria === '') {
            $errors[] = 'say how it will be measured';
        }
        if ($target_value <= 0) {
            $errors[] = 'enter a target for the year above 0';
        }
        if ($unit_of_measure === '') {
            $errors[] = 'say what the target is measured in';
        }
        if ($weight_percentage <= 0) {
            $errors[] = 'give the KPI a weight';
        }
        if ($department_id <= 0) {
            $errors[] = 'choose your department (or ask HR to add departments)';
        }
        // All of the person's KPIs for the year may not weigh more than 100%.
        $w = $conn->prepare("SELECT COALESCE(SUM(weight_percentage), 0) AS w FROM kpis WHERE user_id = ? AND fiscal_year = ? AND kpi_id <> ? AND status <> 'Rejected'");
        $w->bind_param('iii', $current_user_id, $fiscal_year, $kpi_id);
        $w->execute();
        $other_weight = (float) ($w->get_result()->fetch_assoc()['w'] ?? 0);
        $w->close();
        if ($other_weight + $weight_percentage > 100.01) {
            $errors[] = sprintf('your %d KPI weights would total %s%% - you have %s%% left', $fiscal_year, rtrim(rtrim(number_format($other_weight + $weight_percentage, 2), '0'), '.'), rtrim(rtrim(number_format(max(0, 100 - $other_weight), 2), '0'), '.'));
        }
    }
    $plan_item_id = (int) ($_POST['plan_item_id'] ?? 0);
    $link_mode = (string) ($_POST['link_mode'] ?? 'percent');
    $link_error = pm_check_kpi_link($conn, ['plan_item_id' => $plan_item_id, 'link_mode' => $link_mode, 'department_id' => $department_id, 'fiscal_year' => $fiscal_year, 'unit_of_measure' => $unit_of_measure]);
    if ($link_error !== '') {
        if ($submitting) {
            $errors[] = 'correct step 1: ' . lcfirst(rtrim($link_error, '.'));
        } else {
            [$plan_item_id, $link_mode] = [0, 'percent'];   // a draft is saved without the link
        }
    }
    if ($errors) {
        $_SESSION['kpi_form_old'] = array_intersect_key($_POST, array_flip([
            'fiscal_year', 'category_id', 'department_id', 'kpi_title', 'kpi_description', 'measurement_criteria', 'target_value',
            'unit_of_measure', 'weight_percentage', 'quarter_mode', 'q1_target', 'q2_target', 'q3_target', 'q4_target', 'plan_item_id', 'link_mode',
        ])) + ['kpi_id' => $kpi_id];
        kpi_redirect($form_url, 'Not saved yet - please ' . implode('; ', $errors) . '.', 'danger');
    }

    $status = $submitting ? 'Submitted' : 'Draft';
    $category_param = $category_id > 0 ? $category_id : null;
    $department_param = $department_id > 0 ? $department_id : null;

    try {
        if ($is_update) {
            $submitted_sql = $submitting ? ", submitted_at = NOW(), rejection_reason = NULL" : "";
            $dept_sql = $department_param !== null ? ', department_id = ' . (int) $department_param : '';
            $stmt = $conn->prepare("UPDATE kpis SET
                category_id = ?, fiscal_year = ?, kpi_title = ?, kpi_description = ?, measurement_criteria = ?,
                target_value = ?, unit_of_measure = ?, weight_percentage = ?,
                q1_target = ?, q2_target = ?, q3_target = ?, q4_target = ?,
                status = ?, updated_at = NOW()
                $submitted_sql $dept_sql
                WHERE kpi_id = ? AND user_id = ?");
            $stmt->bind_param("iisssdsdddddsii",
                $category_param, $fiscal_year, $kpi_title, $kpi_description, $measurement_criteria,
                $target_value, $unit_of_measure, $weight_percentage,
                $q1_target, $q2_target, $q3_target, $q4_target,
                $status, $kpi_id, $current_user_id
            );
            $stmt->execute();
            $stmt->close();
            log_action($current_user_id, 'Update KPI', 'kpis', $kpi_id, 'Updated KPI: ' . kpi_log_title($conn, $current_user_id, $kpi_title));
        } else {
            $submitted_at = $submitting ? date('Y-m-d H:i:s') : null;
            $stmt = $conn->prepare("INSERT INTO kpis (
                user_id, department_id, fiscal_year, category_id,
                kpi_title, kpi_description, measurement_criteria,
                target_value, unit_of_measure, weight_percentage,
                q1_target, q2_target, q3_target, q4_target,
                status, submitted_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("iiiisssdsdddddss",
                $current_user_id, $department_param, $fiscal_year, $category_param,
                $kpi_title, $kpi_description, $measurement_criteria,
                $target_value, $unit_of_measure, $weight_percentage,
                $q1_target, $q2_target, $q3_target, $q4_target,
                $status, $submitted_at
            );
            $stmt->execute();
            $kpi_id = (int) $conn->insert_id;
            $stmt->close();
            log_action($current_user_id, 'Create KPI', 'kpis', $kpi_id, ($submitting ? 'Created and submitted KPI: ' : 'Created draft KPI: ') . kpi_log_title($conn, $current_user_id, $kpi_title) . " for $fiscal_year");
        }
        hr_exec($conn, 'UPDATE kpis SET plan_item_id = NULLIF(?, 0), link_mode = ? WHERE kpi_id = ? AND user_id = ?', 'isii', [$plan_item_id, $link_mode, $kpi_id, $current_user_id]);
    } catch (Throwable $e) {
        error_log(($is_update ? 'Update' : 'Create') . ' KPI failed: ' . $e->getMessage());
        $_SESSION['kpi_form_old'] = $_POST + ['kpi_id' => $is_update ? $kpi_id : 0];
        kpi_redirect($form_url, 'The KPI could not be saved because of a system error. Your entries are still in the form; please try again.', 'danger');
    }

    if ($submitting) {
        kpi_add_history($conn, $kpi_id, $current_user_id, 'Submitted', $is_update ? 'KPI resubmitted for review' : 'KPI submitted for review');
        kpi_notify_supervisor($conn, $current_user_id, $kpi_id, $kpi_title);
    }

    if (isset($_POST['save_and_new'])) {
        kpi_redirect('create-kpi', 'Draft saved: "' . $kpi_title . '". Now add your next KPI.', 'success');
    }
    kpi_redirect("view-kpi?id=$kpi_id", $submitting
        ? 'KPI submitted for review.' . ($plan_item_id > 0 ? '' : ' It is not linked to a work plan yet.') . ($link_error !== '' && !$submitting ? ' ' . $link_error : '')
        : 'Draft saved. Submit it for review when it is ready.', 'success');
}

// Progress and comments can be sent from the My KPIs modals (return=my-kpis) or
// from the KPI page. $modal reopens that modal on My KPIs.
function kpi_owner_back(array $kpi, string $modal = ''): string
{
    $id = (int) $kpi['kpi_id'];
    if (($_POST['return'] ?? '') !== 'my-kpis') {
        return "view-kpi?id=$id";
    }
    return 'my-kpis?year=' . (int) $kpi['fiscal_year'] . ($modal !== '' ? "&$modal=$id" : '');
}

// ======================
// UPDATE PROGRESS
// ======================
if ($action === 'update_progress') {
    $kpi_id = (int) ($_POST['kpi_id'] ?? 0);
    $quarter = strtoupper(sanitize_input($_POST['quarter'] ?? ''));

    $kpi_data = kpi_owned_or_redirect($conn, $kpi_id, $current_user_id, 'update');

    if ($kpi_data['status'] !== 'Approved') {
        kpi_redirect(kpi_owner_back($kpi_data), 'Only approved KPIs can be updated', 'danger');
    }

    // Quarter is used as a column prefix: strict whitelist (was SQL injectable).
    $quarter_columns = ['Q1' => 'q1', 'Q2' => 'q2', 'Q3' => 'q3', 'Q4' => 'q4'];
    if (!isset($quarter_columns[$quarter])) {
        kpi_redirect(kpi_owner_back($kpi_data, 'progress'), 'Invalid quarter selected', 'danger');
    }
    if (!is_numeric($_POST['actual'] ?? null)) {
        kpi_redirect(kpi_owner_back($kpi_data, 'progress'), 'Enter the actual value as a number', 'danger');
    }
    $q_lower = $quarter_columns[$quarter];
    if (pm_quarter_has_results($conn, $kpi_id, (int) $kpi_data['fiscal_year'], (int) substr($quarter, 1))) {
        kpi_redirect(kpi_owner_back($kpi_data), "$quarter is added up from your approved weekly reports. Report further results there.", 'warning');
    }

    $actual = (float) ($_POST['actual'] ?? 0);
    $status = sanitize_input($_POST['status'] ?? '');
    if (!in_array($status, KPI_QUARTER_STATUSES, true)) {
        $status = 'In Progress';
    }
    $comment = sanitize_input($_POST['comment'] ?? '');

    $target = (float) ($kpi_data["{$q_lower}_target"] ?? 0);
    // A quarter with no target has no percentage; decimal(5,2) column.
    $achievement = $target > 0 ? max(-999.99, min(round(($actual / $target) * 100, 2), 999.99)) : null;

    $stmt = $conn->prepare("UPDATE kpis SET
        {$q_lower}_actual = ?,
        {$q_lower}_status = ?,
        {$q_lower}_achievement = ?,
        updated_at = NOW()
        WHERE kpi_id = ?");
    $stmt->bind_param("dsdi", $actual, $status, $achievement, $kpi_id);

    if ($stmt->execute()) {
        if ($comment !== '') {
            $stmt2 = $conn->prepare("INSERT INTO kpi_comments (kpi_id, user_id, quarter, comment_type, comment_text)
                                    VALUES (?, ?, ?, 'Progress Update', ?)");
            $stmt2->bind_param("iiss", $kpi_id, $current_user_id, $quarter, $comment);
            $stmt2->execute();
            $stmt2->close();
        }

        calculate_overall_achievement($conn, $kpi_id);

        log_action($current_user_id, 'Update KPI Progress', 'kpis', $kpi_id,
                   "Updated $quarter progress for: " . kpi_log_title($conn, $current_user_id, (string) $kpi_data['kpi_title']));
        send_notification($current_user_id, "$quarter progress updated successfully", 'success');
    } else {
        error_log('Update KPI progress failed: ' . $stmt->error);
        send_notification($current_user_id, 'Error updating progress. Please try again.', 'danger');
    }
    $stmt->close();

    kpi_redirect(kpi_owner_back($kpi_data));
}

// ======================
// SUBMIT KPI (from list)
// ======================
if ($action === 'submit') {
    $kpi_id = (int) ($_POST['kpi_id'] ?? 0);
    $kpi_data = kpi_owned_or_redirect($conn, $kpi_id, $current_user_id, 'submit');

    if (!in_array($kpi_data['status'], ['Draft', 'Rejected'], true)) {
        kpi_redirect('my-kpis', 'This KPI has already been submitted', 'warning');
    }
    // A draft can be saved half-finished; open it to complete before submitting.
    $missing = [];
    if ((int) $kpi_data['category_id'] <= 0) $missing[] = 'category';
    if (trim((string) $kpi_data['measurement_criteria']) === '') $missing[] = 'how it is measured';
    if ((float) $kpi_data['target_value'] <= 0) $missing[] = 'target';
    if (trim((string) $kpi_data['unit_of_measure']) === '') $missing[] = 'unit';
    if ((float) $kpi_data['weight_percentage'] <= 0) $missing[] = 'weight';
    if ($missing) {
        kpi_redirect("edit-kpi?id=$kpi_id", 'Finish this KPI before submitting it - still needed: ' . implode(', ', $missing) . '.', 'warning');
    }

    $stmt = $conn->prepare("UPDATE kpis SET status = 'Submitted', submitted_at = NOW(), rejection_reason = NULL WHERE kpi_id = ? AND user_id = ?");
    $stmt->bind_param("ii", $kpi_id, $current_user_id);

    if ($stmt->execute()) {
        kpi_add_history($conn, $kpi_id, $current_user_id, 'Submitted', 'KPI submitted for review');
        kpi_notify_supervisor($conn, $current_user_id, $kpi_id, (string) $kpi_data['kpi_title']);
        log_action($current_user_id, 'Submit KPI', 'kpis', $kpi_id, 'Submitted KPI: ' . kpi_log_title($conn, $current_user_id, (string) $kpi_data['kpi_title']));
        send_notification($current_user_id, 'KPI submitted for review successfully', 'success');
    } else {
        error_log('Submit KPI failed: ' . $stmt->error);
        send_notification($current_user_id, 'Error submitting KPI. Please try again.', 'danger');
    }
    $stmt->close();

    kpi_redirect('my-kpis');
}

// ======================
// DELETE KPI
// ======================
if ($action === 'delete') {
    $kpi_id = (int) ($_POST['kpi_id'] ?? 0);
    $kpi_data = kpi_owned_or_redirect($conn, $kpi_id, $current_user_id, 'delete');

    // Draft and rejected KPIs can be deleted (the list shows Delete for both)
    if (!in_array($kpi_data['status'], ['Draft', 'Rejected'], true)) {
        kpi_redirect('my-kpis', 'Only draft or rejected KPIs can be deleted', 'danger');
    }

    $stmt = $conn->prepare("DELETE FROM kpis WHERE kpi_id = ? AND user_id = ?");
    $stmt->bind_param("ii", $kpi_id, $current_user_id);

    if ($stmt->execute()) {
        log_action($current_user_id, 'Delete KPI', 'kpis', $kpi_id, 'Deleted KPI: ' . kpi_log_title($conn, $current_user_id, (string) $kpi_data['kpi_title']));
        send_notification($current_user_id, 'KPI deleted successfully', 'success');
    } else {
        error_log('Delete KPI failed: ' . $stmt->error);
        send_notification($current_user_id, 'Error deleting KPI. Please try again.', 'danger');
    }
    $stmt->close();

    kpi_redirect('my-kpis');
}

// ======================
// HR: APPROVE / REJECT KPI
// ======================
if ($action === 'approve' || $action === 'reject') {
    // The person's supervisor decides, with HR as backup. The Executive
    // Director's KPIs are reviewed by the Board Chair only.
    $kpi_id = (int) ($_POST['kpi_id'] ?? 0);
    $back = kpi_review_back($kpi_id);
    $kpi_data = kpi_fetch($conn, $kpi_id);
    if (!$kpi_data || !pm_can_approve_kpi($conn, (int) $kpi_data['user_id'], $current_user_id)) {
        kpi_redirect('my-kpis', "Only the person's supervisor, or HR, can review this KPI", 'danger');
    }
    if (!in_array($kpi_data['status'], ['Submitted', 'Under Review'], true)) {
        kpi_redirect($back, 'Only submitted KPIs can be reviewed', 'warning');
    }

    if ($action === 'approve') {
        $review_comments = sanitize_input($_POST['review_comments'] ?? '');

        $stmt = $conn->prepare("UPDATE kpis SET
            status = 'Approved', reviewed_by = ?, reviewed_at = NOW(),
            approved_by = ?, approved_at = NOW(), rejection_reason = NULL
            WHERE kpi_id = ?");
        $stmt->bind_param("iii", $current_user_id, $current_user_id, $kpi_id);
        $ok = $stmt->execute();
        $stmt->close();

        if ($ok) {
            kpi_add_history($conn, $kpi_id, $current_user_id, 'Approved', $review_comments);
            notify_user((int) $kpi_data['user_id'], 'KPI approved', "Your KPI '{$kpi_data['kpi_title']}' has been approved", 'success', $kpi_id, 'kpi');
            log_action($current_user_id, 'Approve KPI', 'kpis', $kpi_id, 'Approved KPI: ' . kpi_log_title($conn, (int) $kpi_data['user_id'], (string) $kpi_data['kpi_title']));
            kpi_redirect($back, 'KPI approved successfully', 'success');
        }

        kpi_redirect($back, 'Error approving KPI. Please try again.', 'danger');
    }

    $rejection_reason = sanitize_input($_POST['rejection_reason'] ?? '');
    if ($rejection_reason === '') {
        kpi_redirect($back, 'Please provide a reason for rejection', 'danger');
    }

    $stmt = $conn->prepare("UPDATE kpis SET
        status = 'Rejected', reviewed_by = ?, reviewed_at = NOW(), rejection_reason = ?
        WHERE kpi_id = ?");
    $stmt->bind_param("isi", $current_user_id, $rejection_reason, $kpi_id);
    $ok = $stmt->execute();
    $stmt->close();

    if ($ok) {
        kpi_add_history($conn, $kpi_id, $current_user_id, 'Rejected', $rejection_reason);
        notify_user((int) $kpi_data['user_id'], 'KPI needs changes', "Your KPI '{$kpi_data['kpi_title']}' has been rejected. Please review feedback and resubmit.", 'warning', $kpi_id, 'kpi');
        log_action($current_user_id, 'Reject KPI', 'kpis', $kpi_id, 'Rejected KPI: ' . kpi_log_title($conn, (int) $kpi_data['user_id'], (string) $kpi_data['kpi_title']));
        kpi_redirect($back, 'KPI rejected successfully', 'success');
    }

    kpi_redirect($back, 'Error rejecting KPI. Please try again.', 'danger');
}

// ======================
// ADD COMMENT
// ======================
if ($action === 'add_comment') {
    $kpi_id = (int) ($_POST['kpi_id'] ?? 0);
    $quarter = sanitize_input($_POST['quarter'] ?? 'Annual');
    $comment_type = sanitize_input($_POST['comment_type'] ?? 'Progress Update');
    $comment_text = sanitize_input($_POST['comment_text'] ?? '');

    $kpi_data = kpi_fetch($conn, $kpi_id);
    if (!$kpi_data) {
        kpi_redirect('my-kpis', 'KPI not found', 'danger');
    }

    // IDOR fix: only the owner or a KPI reviewer may comment.
    if ((int) $kpi_data['user_id'] !== $current_user_id && !(kpi_is_private($conn, (int) $kpi_data['user_id']) ? kpi_is_board_chair() && $kpi_data['status'] !== 'Draft' : $is_kpi_reviewer || ($kpi_data['status'] !== 'Draft' && pm_can_read_person($conn, (int) $kpi_data['user_id'], $current_user_id)))) {
        kpi_redirect('my-kpis', 'You do not have permission to comment on this KPI', 'danger');
    }

    if (!in_array($quarter, KPI_COMMENT_QUARTERS, true)) {
        $quarter = 'Annual';
    }
    if (!in_array($comment_type, KPI_COMMENT_TYPES, true)) {
        $comment_type = 'Progress Update';
    }
    if ($comment_text === '') {
        kpi_redirect(kpi_owner_back($kpi_data, 'view'), 'Comment cannot be empty', 'danger');
    }

    $stmt = $conn->prepare("INSERT INTO kpi_comments (kpi_id, user_id, quarter, comment_type, comment_text)
                           VALUES (?, ?, ?, ?, ?)");
    $stmt->bind_param("iisss", $kpi_id, $current_user_id, $quarter, $comment_type, $comment_text);

    if ($stmt->execute()) {
        log_action($current_user_id, 'Add KPI Comment', 'kpis', $kpi_id, "Added comment to KPI");
        send_notification($current_user_id, 'Comment added successfully', 'success');
    } else {
        error_log('Add KPI comment failed: ' . $stmt->error);
        send_notification($current_user_id, 'Error adding comment. Please try again.', 'danger');
    }
    $stmt->close();

    kpi_redirect(kpi_owner_back($kpi_data, 'view'));
}

// If no valid action, redirect
header("Location: my-kpis");
exit();
