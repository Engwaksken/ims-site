<?php
declare(strict_types=1);

ob_start();
session_start();

require_once 'config.php';
require_once __DIR__ . '/reviewer-pool.php';
require_once __DIR__ . '/nsp-integration.php';
require_once __DIR__ . '/web-push.php';
require_once __DIR__ . '/review-criteria-scope.php';

if (!ims_allowed('reviewers.manage', ['Administrator', 'MEAL Lead', 'Programs Lead', 'Program Director'], 'Manage reviewers, review types and assignments')) {
    $_SESSION['error'] = 'Access denied.';
    header('Location: ../manage-reviewers');
    exit();
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    $_SESSION['error'] = 'Database connection not available.';
    header('Location: ../manage-reviewers');
    exit();
}

$conn->set_charset('utf8mb4');

$current_user_id = (int)$_SESSION['user_id'];
$action          = trim((string)($_POST['action'] ?? ''));

/* ────────────────────────────────────────────────────────────────────────── */
/* HELPERS                                                                    */
/* ────────────────────────────────────────────────────────────────────────── */
function redirectTo(string $tab = 'assign', array $params = []): never
{
    // Forms on an application page send return_app so staff land back there.
    $returnApp = (int)($_POST['return_app'] ?? 0);
    if ($returnApp > 0) {
        header('Location: ../view-application?id=' . $returnApp . '#reviews');
        exit();
    }
    // ...and Manage Applications sends return_opportunity.
    $returnOpp = (int)($_POST['return_opportunity'] ?? 0);
    if ($returnOpp > 0) {
        header('Location: ../manage-applications?opportunity_id=' . $returnOpp);
        exit();
    }
    $params = array_merge(['tab' => $tab], $params);

    $clean = [];
    foreach ($params as $key => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $clean[$key] = $value;
    }

    $query = http_build_query($clean);
    header('Location: ../manage-reviewers' . ($query ? '?' . $query : ''));
    exit();
}

function postIntArray(string $key): array
{
    $arr = $_POST[$key] ?? [];
    if (!is_array($arr)) {
        return [];
    }

    $out = [];
    foreach ($arr as $value) {
        $i = (int)$value;
        if ($i > 0) {
            $out[] = $i;
        }
    }

    return array_values(array_unique($out));
}

function clampInt(int $value, int $min, int $max): int
{
    return max($min, min($max, $value));
}

function clampFloat(float $value, float $min, float $max): float
{
    return max($min, min($max, $value));
}

function appBaseUrl(): string
{
    $https = (
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        ((string)($_SERVER['SERVER_PORT'] ?? '') === '443')
    );

    $scheme = $https ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $dir    = str_replace('\\', '/', dirname($script));

    $baseDir = rtrim(dirname($dir), '/\\');
    // Pages are served from /legacy/ internally but publicly live at the site root.
    $baseDir = preg_replace('#/legacy$#', '', $baseDir);
    if ($baseDir === '.' || $baseDir === DIRECTORY_SEPARATOR) {
        $baseDir = '';
    }

    return rtrim($scheme . '://' . $host . $baseDir, '/');
}

function buildLoginUrl(string $fallback = 'dashboard'): string
{
    $base = appBaseUrl();
    return $base . '/' . ltrim($fallback, '/');
}

function buildReviewListUrl(): string
{
    return appBaseUrl() . '/manage-reviewers?tab=status';
}

function sendPlainEmail(string $to, string $subject, string $body): bool
{
    $to = trim($to);
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $from = 'noreply@' . preg_replace('/:\d+$/', '', $host);

    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'From: ' . $from,
        'Reply-To: ' . $from,
        'X-Mailer: PHP/' . phpversion(),
    ];

    return @mail($to, $subject, $body, implode("\r\n", $headers));
}

function criteriaRedirectParams(array $extra = []): array
{
    $params = [];

    $criteria_search = trim((string)($_POST['criteria_search'] ?? $_GET['criteria_search'] ?? ''));
    if ($criteria_search !== '') {
        $params['criteria_search'] = $criteria_search;
    }

    $criteria_review_type_id_raw = (string)($_POST['criteria_review_type_id'] ?? $_GET['criteria_review_type_id'] ?? '');
    if ($criteria_review_type_id_raw !== '' && (int)$criteria_review_type_id_raw > 0) {
        $params['criteria_review_type_id'] = (int)$criteria_review_type_id_raw;
    }

    foreach (['criteria_opp', 'criteria_cohort'] as $fk) {
        $fv = (string)($_POST[$fk] ?? $_GET[$fk] ?? '');
        if ($fv === 'none' || (int)$fv > 0) {
            $params[$fk] = $fv === 'none' ? 'none' : (int)$fv;
        }
    }

    $criteria_page_raw = (string)($_POST['criteria_page'] ?? $_GET['criteria_page'] ?? '');
    if ($criteria_page_raw !== '' && (int)$criteria_page_raw > 0) {
        $params['criteria_page'] = (int)$criteria_page_raw;
    }

    return array_merge($params, $extra);
}

function reviewTypeRedirectParams(array $extra = []): array
{
    $params = [];

    $edit_review_type = (int)($_POST['edit_review_type'] ?? $_GET['edit_review_type'] ?? 0);
    if ($edit_review_type > 0) {
        $params['edit_review_type'] = $edit_review_type;
    }

    return array_merge($params, $extra);
}

function normalizeNullableReviewTypeId(string $fieldName): ?int
{
    $raw = trim((string)($_POST[$fieldName] ?? ''));
    return ($raw !== '' && (int)$raw > 0) ? (int)$raw : null;
}

function normalizeBoolFlag(string $fieldName, int $default = 1): int
{
    $value = (int)($_POST[$fieldName] ?? $default);
    return in_array($value, [0, 1], true) ? $value : $default;
}

function isValidReviewType(mysqli $conn, ?int $review_type_id, bool $mustBeActive = false): bool
{
    if ($review_type_id === null || $review_type_id <= 0) {
        return true;
    }

    $sql = "
        SELECT 1
        FROM review_types
        WHERE review_type_id = ?
    ";
    if ($mustBeActive) {
        $sql .= " AND is_active = 1 ";
    }
    $sql .= " LIMIT 1 ";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Prepare failed (review type check): ' . ims_db_error($conn->error));
    }

    $stmt->bind_param('i', $review_type_id);
    $stmt->execute();
    $stmt->store_result();
    $valid = $stmt->num_rows > 0;
    $stmt->close();

    return $valid;
}

function cleanText(?string $value): string
{
    return trim((string)$value);
}

try {
    /* ────────────────────────────────────────────────────────────────────── */
    /* 0) REVIEWERS LIST (add / remove users)                                */
    /* ────────────────────────────────────────────────────────────────────── */
    if ($action === 'add_pool_reviewers' || $action === 'remove_pool_reviewer') {
        if (!ims_reviewer_pool_can_manage()) {
            $_SESSION['error'] = 'Only Administrators and Program Directors can change the Reviewers list.';
            redirectTo('reviewers');
        }
        if (!ims_reviewer_pool_ensure($conn)) {
            throw new RuntimeException('reviewer_pool table unavailable');
        }
    }

    if ($action === 'add_pool_reviewers') {
        $user_ids = postIntArray('user_ids');
        if (empty($user_ids)) {
            $_SESSION['error'] = 'Select at least one user to add.';
            redirectTo('reviewers');
        }

        // Members, visitors, event attendees and applicants are refused.
        $blocked = [];
        $ids = implode(',', array_map('intval', $user_ids));
        $res = $conn->query("SELECT user_id, full_name, role FROM users WHERE user_id IN ($ids)");
        $allowed_ids = [];
        while ($res && ($row = $res->fetch_assoc())) {
            if (ims_reviewer_role_allowed($row['role'])) {
                $allowed_ids[] = (int)$row['user_id'];
            } else {
                $blocked[] = $row['full_name'] . ' (' . $row['role'] . ')';
            }
        }

        $added = 0;
        foreach ($allowed_ids as $uid) {
            if (ims_reviewer_pool_add($conn, $uid, $current_user_id)) {
                $added++;
            }
        }

        if ($blocked) {
            $_SESSION['error'] = 'Members, visitors, event attendees and applicants cannot be reviewers. Not added: ' . implode(', ', $blocked) . '.';
        }
        if ($added > 0 || !$blocked) {
            $_SESSION['success'] = $added === 1 ? '1 user added as a reviewer.' : $added . ' users added as reviewers.';
        }
        redirectTo('reviewers');
    }

    if ($action === 'remove_pool_reviewer') {
        $user_ids = postIntArray('user_ids');
        $single   = (int)($_POST['user_id'] ?? 0);
        if ($single > 0) {
            $user_ids[] = $single;
        }
        $user_ids = array_values(array_unique($user_ids));
        if (empty($user_ids)) {
            $_SESSION['error'] = 'Select at least one reviewer to remove.';
            redirectTo('reviewers');
        }

        $removed = 0;
        foreach ($user_ids as $uid) {
            if (ims_reviewer_pool_remove($conn, $uid, $current_user_id)) {
                $removed++;
            }
        }

        if ($removed > 0) {
            $_SESSION['success'] = ($removed === 1 ? '1 reviewer' : $removed . ' reviewers')
                . ' removed from the list. Their existing assignments were kept.';
        } else {
            $_SESSION['error'] = 'None of the selected users were on the Reviewers list.';
        }
        redirectTo('reviewers');
    }

    /* ────────────────────────────────────────────────────────────────────── */
    /* 1) ASSIGN REVIEWERS                                                   */
    /* ────────────────────────────────────────────────────────────────────── */
    if ($action === 'assign_reviewers') {
        $reviewer_ids    = postIntArray('reviewer_ids');
        $application_ids = postIntArray('application_ids');

        if (empty($reviewer_ids) || empty($application_ids)) {
            $_SESSION['error'] = 'Please select at least one reviewer and one application.';
            redirectTo('assign');
        }

        // Only people on the Reviewers list can be assigned.
        $reviewer_ids = array_values(array_filter(
            $reviewer_ids,
            fn(int $id) => ims_is_designated_reviewer($conn, $id)
        ));
        if (empty($reviewer_ids)) {
            $_SESSION['error'] = 'The selected users are not on the Reviewers list.';
            redirectTo('assign');
        }

        $review_type_id = (int)($_POST['review_type_id'] ?? 0);
        if ($review_type_id <= 0 || !isValidReviewType($conn, $review_type_id, true)) {
            $_SESSION['error'] = 'Please choose an active review type.';
            redirectTo('assign');
        }

        // Keep only Pending/Shortlisted applications in the chosen cohort
        // (cohort 0 = applications with no cohort). 'any' = the applications
        // were picked from one opportunity's list, so no cohort check.
        $cohort_raw = trim((string)($_POST['cohort_id'] ?? ''));
        if ($cohort_raw !== 'any' && ($cohort_raw === '' || !ctype_digit($cohort_raw))) {
            $_SESSION['error'] = 'Please choose a cohort.';
            redirectTo('assign');
        }
        $cohort_id = (int)$cohort_raw;
        $cohort_sql = $cohort_raw === 'any' ? '' : "AND COALESCE(a.cohort_id, ao.cohort_id, 0) = {$cohort_id}";
        $picked_count = count($application_ids);
        $ids = implode(',', array_map('intval', $application_ids));
        $res = $conn->query("
            SELECT a.application_id
            FROM applications a
            INNER JOIN application_opportunities ao ON ao.opportunity_id = a.opportunity_id
            WHERE a.application_id IN ($ids)
              AND a.status IN ('Submitted','Under Review','Pending','Shortlisted')
              {$cohort_sql}
        ");
        $application_ids = [];
        while ($res && ($row = $res->fetch_assoc())) {
            $application_ids[] = (int)$row['application_id'];
        }
        if (empty($application_ids)) {
            $_SESSION['error'] = $cohort_raw === 'any'
                ? 'None of the selected applications can take reviewers (only Submitted, Under Review and Shortlisted can).'
                : 'None of the selected applicants belong to that cohort.';
            redirectTo('assign');
        }

        // Same reviewer + application + review type already assigned -> skip.
        $exists = $conn->prepare("
            SELECT assignment_id, review_type_id
            FROM reviewer_assignments
            WHERE application_id = ? AND reviewer_id = ?
              AND (review_type_id = ? OR review_type_id IS NULL)
            ORDER BY review_type_id IS NULL ASC
            LIMIT 1
        ");
        // Older assignments were saved without a review type; give them this one.
        $backfill = $conn->prepare("UPDATE reviewer_assignments SET review_type_id = ? WHERE assignment_id = ? AND review_type_id IS NULL");
        $insert = $conn->prepare("
            INSERT IGNORE INTO reviewer_assignments
                (application_id, reviewer_id, review_type_id, assigned_by, assigned_at, status, reminder_count)
            VALUES (?, ?, ?, ?, NOW(), 'Pending', 0)
        ");
        if (!$insert || !$exists || !$backfill) {
            throw new RuntimeException('Prepare failed (assign): ' . ims_db_error($conn->error));
        }

        $reviewerInfo = [];
        if (!empty($reviewer_ids)) {
            $ids = implode(',', array_map('intval', $reviewer_ids));
            $sql = "
                SELECT user_id, full_name, email
                FROM users
                WHERE user_id IN ($ids)
            ";
            $res = $conn->query($sql);
            if ($res) {
                while ($row = $res->fetch_assoc()) {
                    $reviewerInfo[(int)$row['user_id']] = $row;
                }
                $res->free();
            }
        }

        $applicationInfo = [];
        if (!empty($application_ids)) {
            $ids = implode(',', array_map('intval', $application_ids));
            $sql = "
                SELECT
                    a.application_id,
                    a.startup_name,
                    ao.opportunity_title
                FROM applications a
                INNER JOIN application_opportunities ao
                    ON ao.opportunity_id = a.opportunity_id
                WHERE a.application_id IN ($ids)
            ";
            $res = $conn->query($sql);
            if ($res) {
                while ($row = $res->fetch_assoc()) {
                    $applicationInfo[(int)$row['application_id']] = $row;
                }
                $res->free();
            }
        }

        $assigned = 0;
        $skipped  = 0;
        $appsWithNewAssignment = [];
        $newAssignmentsByReviewer = [];

        foreach ($application_ids as $app_id) {
            foreach ($reviewer_ids as $rev_id) {
                $exists->bind_param('iii', $app_id, $rev_id, $review_type_id);
                $exists->execute();
                $found = $exists->get_result()->fetch_assoc();
                if ($found) {
                    if ($found['review_type_id'] === null) {
                        $aid = (int)$found['assignment_id'];
                        $backfill->bind_param('ii', $review_type_id, $aid);
                        $backfill->execute();
                    }
                    $skipped++;
                    continue;
                }

                $insert->bind_param('iiii', $app_id, $rev_id, $review_type_id, $current_user_id);
                if (!$insert->execute()) {
                    throw new RuntimeException('Execute failed (assign insert): ' . ims_db_error($insert->error));
                }

                if ($insert->affected_rows > 0) {
                    $assigned++;
                    $appsWithNewAssignment[$app_id] = true;
                    if (isset($applicationInfo[$app_id])) {
                        $newAssignmentsByReviewer[$rev_id][] = $applicationInfo[$app_id];
                    }
                } else {
                    $skipped++;
                }
            }
        }
        $insert->close();
        $exists->close();
        $backfill->close();

        // A reviewer is now on it: Submitted/Pending applications move to Under Review.
        $movedToReview = 0;
        if ($appsWithNewAssignment) {
            $ids = implode(',', array_map('intval', array_keys($appsWithNewAssignment)));
            $res = $conn->query("SELECT application_id, status FROM applications WHERE application_id IN ($ids) AND status IN ('Submitted','Pending')");
            $toMove = [];
            while ($res && ($row = $res->fetch_assoc())) {
                $toMove[(int)$row['application_id']] = (string)$row['status'];
            }
            if ($toMove) {
                $up   = $conn->prepare("UPDATE applications SET status = 'Under Review' WHERE application_id = ? AND status = ?");
                $hist = $conn->prepare("INSERT INTO application_status_history (application_id, old_status, new_status, changed_by, comments) VALUES (?, ?, 'Under Review', ?, 'Reviewer assigned')");
                foreach ($toMove as $aid => $old) {
                    if (!$up) break;
                    $up->bind_param('is', $aid, $old);
                    $up->execute();
                    if ($up->affected_rows > 0) {
                        $movedToReview++;
                        if ($hist) {
                            $hist->bind_param('isi', $aid, $old, $current_user_id);
                            $hist->execute();
                        }
                        if (function_exists('nsp_on_application_status_change')) {
                            nsp_on_application_status_change($conn, $aid, 'Under Review');
                        }
                    }
                }
                if ($up) $up->close();
                if ($hist) $hist->close();
            }
        }

        $loginUrl  = buildLoginUrl('dashboard');
        $reviewUrl = buildReviewListUrl();

        $emailsSent = 0;
        $emailsFail = 0;

        foreach ($newAssignmentsByReviewer as $rev_id => $apps) {
            // Bell notification (and push, where the reviewer turned it on).
            $names = implode(', ', array_map(static fn($r) => (string)($r['startup_name'] ?? 'an application'), $apps));
            $firstApp = (int)($apps[0]['application_id'] ?? 0);
            if (function_exists('notify_user')) {
                notify_user((int)$rev_id, 'New application to review', 'You were assigned: ' . $names . '.', 'info', $firstApp, 'application_review', false);
            }
            if (function_exists('wp_push_user') && (!function_exists('np_popup_allowed') || np_popup_allowed($conn, (int)$rev_id, 'application_review'))) {
                wp_push_user($conn, (int)$rev_id, 'New application to review', 'You were assigned: ' . $names . '.', 'review-applicant?id=' . $firstApp);
            }

            $reviewer = $reviewerInfo[$rev_id] ?? null;
            if (!$reviewer) {
                $emailsFail++;
                continue;
            }

            $toEmail = trim((string)($reviewer['email'] ?? ''));
            if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
                $emailsFail++;
                continue;
            }

            $reviewerName = trim((string)($reviewer['full_name'] ?? 'Reviewer'));
            $subject = 'New application review assignment';

            $body = "Dear {$reviewerName},\n\n";
            $body .= "You have been assigned application(s) to review.\n\n";
            $body .= "Assigned applications:\n";

            foreach ($apps as $appRow) {
                $startup = (string)($appRow['startup_name'] ?? 'Unknown Startup');
                $program = (string)($appRow['opportunity_title'] ?? 'Unknown Program');
                $body .= "- {$startup} ({$program})\n";
            }

            $body .= "\nPlease log in using the link below to review your assigned applications:\n";
            $body .= $loginUrl . "\n\n";
            $body .= "Reviewer status page:\n";
            $body .= $reviewUrl . "\n\n";
            $body .= "Thank you,\n";
            $body .= "The Review Team";

            if (sendPlainEmail($toEmail, $subject, $body)) {
                $emailsSent++;
            } else {
                $emailsFail++;
            }
        }

        $_SESSION['success'] =
            $assigned . ' assignment(s) created.'
            . ($skipped ? ' ' . $skipped . ' duplicate(s) skipped.' : '')
            . ($assigned ? ' ' . $emailsSent . ' notification email(s) sent.' : '')
            . ($emailsFail ? ' ' . $emailsFail . ' email(s) failed.' : '')
            . ($movedToReview ? ' ' . $movedToReview . ' application(s) moved to Under Review.' : '')
            . ($picked_count > count($application_ids)
                ? ' ' . ($picked_count - count($application_ids)) . ' selected application(s) left out: not Submitted, Under Review or Shortlisted.' : '');

        redirectTo('assign');
    }

    /* ────────────────────────────────────────────────────────────────────── */
    /* 2) SEND REMINDERS                                                     */
    /* ────────────────────────────────────────────────────────────────────── */
    if ($action === 'send_reminders') {
        $assignment_ids = postIntArray('assignment_ids');

        if (empty($assignment_ids)) {
            $_SESSION['error'] = 'No assignments selected for reminder.';
            redirectTo('status');
        }

        $fetch = $conn->prepare("
            SELECT
                ra.assignment_id,
                u.full_name AS reviewer_name,
                u.email AS reviewer_email,
                ap.startup_name,
                ao.opportunity_title
            FROM reviewer_assignments ra
            INNER JOIN users u
                ON u.user_id = ra.reviewer_id
            INNER JOIN applications ap
                ON ap.application_id = ra.application_id
            INNER JOIN application_opportunities ao
                ON ao.opportunity_id = ap.opportunity_id
            LEFT JOIN application_reviews ar
                ON ar.application_id = ra.application_id
               AND ar.reviewer_id = ra.reviewer_id
            WHERE ra.assignment_id = ?
              AND ar.review_id IS NULL
            LIMIT 1
        ");
        if (!$fetch) {
            throw new RuntimeException('Prepare failed (fetch reminder): ' . ims_db_error($conn->error));
        }

        $upd = $conn->prepare("
            UPDATE reviewer_assignments
            SET reminder_sent_at = NOW(),
                reminder_count = reminder_count + 1
            WHERE assignment_id = ?
        ");
        if (!$upd) {
            throw new RuntimeException('Prepare failed (update reminder): ' . ims_db_error($conn->error));
        }

        $sent = 0;
        $fail = 0;

        $loginUrl  = buildLoginUrl('dashboard');
        $reviewUrl = buildReviewListUrl();

        foreach ($assignment_ids as $aid) {
            $fetch->bind_param('i', $aid);
            $fetch->execute();
            $result = $fetch->get_result();
            $row = $result ? $result->fetch_assoc() : null;
            if ($result) {
                $result->free();
            }

            if (!$row) {
                continue;
            }

            $subject = 'Reminder: Please review assigned application';
            $body  = "Dear {$row['reviewer_name']},\n\n";
            $body .= "This is a reminder that you have a pending application review.\n\n";
            $body .= "Startup: {$row['startup_name']}\n";
            $body .= "Program: {$row['opportunity_title']}\n\n";
            $body .= "Please log in using the link below to review your assigned applications:\n";
            $body .= $loginUrl . "\n\n";
            $body .= "Reviewer status page:\n";
            $body .= $reviewUrl . "\n\n";
            $body .= "Thank you,\n";
            $body .= "The Review Team";

            $ok = sendPlainEmail((string)$row['reviewer_email'], $subject, $body);

            $upd->bind_param('i', $aid);
            $upd->execute();

            if ($ok) {
                $sent++;
            } else {
                $fail++;
            }
        }

        $fetch->close();
        $upd->close();

        $_SESSION['success'] = 'Reminder(s) dispatched to ' . $sent . ' reviewer(s).'
            . ($fail ? ' ' . $fail . ' email(s) failed.' : '');

        redirectTo('status');
    }

    /* ────────────────────────────────────────────────────────────────────── */
    /* 3) REMOVE ASSIGNMENT                                                  */
    /* ────────────────────────────────────────────────────────────────────── */
    if ($action === 'remove_assignment') {
        $assignment_id = (int)($_POST['assignment_id'] ?? 0);

        if ($assignment_id <= 0) {
            $_SESSION['error'] = 'Invalid assignment ID.';
            redirectTo('status');
        }

        $chk = $conn->prepare("
            SELECT 1
            FROM reviewer_assignments ra
            INNER JOIN application_reviews ar
                ON ar.application_id = ra.application_id
               AND ar.reviewer_id = ra.reviewer_id
            WHERE ra.assignment_id = ?
            LIMIT 1
        ");
        if (!$chk) {
            throw new RuntimeException('Prepare failed (check remove): ' . ims_db_error($conn->error));
        }

        $chk->bind_param('i', $assignment_id);
        $chk->execute();
        $res = $chk->get_result();
        $hasReview = $res ? (bool)$res->fetch_row() : false;
        if ($res) {
            $res->free();
        }
        $chk->close();

        if ($hasReview) {
            $_SESSION['error'] = 'Cannot remove: a review has already been submitted for this assignment.';
            redirectTo('status');
        }

        $del = $conn->prepare('DELETE FROM reviewer_assignments WHERE assignment_id = ? LIMIT 1');
        if (!$del) {
            throw new RuntimeException('Prepare failed (delete assignment): ' . ims_db_error($conn->error));
        }

        $del->bind_param('i', $assignment_id);
        $del->execute();
        $del->close();

        $_SESSION['success'] = 'Reviewer assignment removed.';
        redirectTo('status');
    }

    /* ────────────────────────────────────────────────────────────────────── */
    /* 4) SAVE SINGLE CRITERION                                              */
    /* ────────────────────────────────────────────────────────────────────── */
    if ($action === 'save_criteria') {
        $criteria_id       = (int)($_POST['criteria_id'] ?? 0);
        $criteriaRedirect  = criteriaRedirectParams();
        $category          = cleanText($_POST['category'] ?? '');
        $question          = cleanText($_POST['question'] ?? '');
        $description       = cleanText($_POST['description'] ?? '');
        $max_score         = clampFloat((float)($_POST['max_score'] ?? 10), 0, 100000);
        $weight            = clampFloat((float)($_POST['weight'] ?? 1), 0.1, 100);
        $is_active         = normalizeBoolFlag('is_active', 1);
        $review_type_id    = normalizeNullableReviewTypeId('review_type_id');
        rcs_ensure_schema($conn);
        [$scope_opp, $scope_cohort] = rcs_pair_from($_POST, 'scope_opportunity_id', 'scope_cohort_id');

        if ($category === '' || $question === '') {
            $_SESSION['error'] = 'Category and Question are required.';
            redirectTo('criteria', $criteriaRedirect + ($criteria_id > 0 ? ['edit_criteria' => $criteria_id] : []));
        }

        if (!isValidReviewType($conn, $review_type_id, false)) {
            $_SESSION['error'] = 'Selected review type does not exist.';
            redirectTo('criteria', $criteriaRedirect + ($criteria_id > 0 ? ['edit_criteria' => $criteria_id] : []));
        }

        if ($criteria_id > 0) {
            $stmt = $conn->prepare("
                UPDATE review_criteria
                SET category = ?,
                    question = ?,
                    description = ?,
                    max_score = ?,
                    weight = ?,
                    is_active = ?,
                    review_type_id = ?,
                    opportunity_id = ?,
                    cohort_id = ?,
                    updated_at = NOW()
                WHERE criteria_id = ?
                LIMIT 1
            ");
            if (!$stmt) {
                throw new RuntimeException('Prepare failed (criteria update): ' . ims_db_error($conn->error));
            }

            $stmt->bind_param(
                'sssddiiiii',
                $category,
                $question,
                $description,
                $max_score,
                $weight,
                $is_active,
                $review_type_id,
                $scope_opp,
                $scope_cohort,
                $criteria_id
            );
            $stmt->execute();
            $stmt->close();

            $_SESSION['success'] = 'Scoring criterion updated.';
        } else {
            $stmt = $conn->prepare("
                INSERT INTO review_criteria
                    (review_type_id, opportunity_id, cohort_id, category, question, description, max_score, weight, is_active, created_by, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
            ");
            if (!$stmt) {
                throw new RuntimeException('Prepare failed (criteria insert): ' . ims_db_error($conn->error));
            }

            $stmt->bind_param(
                'iiisssddii',
                $review_type_id,
                $scope_opp,
                $scope_cohort,
                $category,
                $question,
                $description,
                $max_score,
                $weight,
                $is_active,
                $current_user_id
            );
            $stmt->execute();
            $stmt->close();

            $_SESSION['success'] = 'New scoring criterion added.';
        }

        redirectTo('criteria', $criteriaRedirect);
    }

    /* ────────────────────────────────────────────────────────────────────── */
    /* 5) SAVE CRITERIA BUNDLE                                               */
    /* ────────────────────────────────────────────────────────────────────── */
    if ($action === 'save_criteria_bundle') {
        $criteriaRedirect      = criteriaRedirectParams();
        $bundle_review_type_id = normalizeNullableReviewTypeId('bundle_review_type_id');
        $bundle_is_active      = normalizeBoolFlag('bundle_is_active', 1);
        $categories            = $_POST['categories'] ?? [];
        rcs_ensure_schema($conn);
        [$bundle_opp, $bundle_cohort] = rcs_pair_from($_POST, 'bundle_opportunity_id', 'bundle_cohort_id');

        if (!is_array($categories) || empty($categories)) {
            $_SESSION['error'] = 'Please add at least one category with one question.';
            redirectTo('criteria', $criteriaRedirect);
        }

        if (!isValidReviewType($conn, $bundle_review_type_id, false)) {
            $_SESSION['error'] = 'Selected review type does not exist.';
            redirectTo('criteria', $criteriaRedirect);
        }

        $conn->begin_transaction();

        try {
            $insert = $conn->prepare("
                INSERT INTO review_criteria
                    (review_type_id, opportunity_id, cohort_id, category, question, description, max_score, weight, is_active, created_by, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
            ");
            if (!$insert) {
                throw new RuntimeException('Prepare failed (criteria bundle insert): ' . ims_db_error($conn->error));
            }

            $savedCount   = 0;
            $skippedCount = 0;

            foreach ($categories as $categoryBlock) {
                if (!is_array($categoryBlock)) {
                    $skippedCount++;
                    continue;
                }

                $categoryName = cleanText($categoryBlock['category'] ?? '');
                $questions    = $categoryBlock['questions'] ?? [];

                if ($categoryName === '' || !is_array($questions) || empty($questions)) {
                    $skippedCount++;
                    continue;
                }

                foreach ($questions as $questionRow) {
                    if (!is_array($questionRow)) {
                        $skippedCount++;
                        continue;
                    }

                    $question    = cleanText($questionRow['question'] ?? '');
                    $description = cleanText($questionRow['description'] ?? '');
                    $max_score   = clampFloat((float)($questionRow['max_score'] ?? 0), 0, 100000);
                    $weight      = clampFloat((float)($questionRow['weight'] ?? 1), 0.1, 100);

                    if ($question === '') {
                        $skippedCount++;
                        continue;
                    }

                    $insert->bind_param(
                        'iiisssddii',
                        $bundle_review_type_id,
                        $bundle_opp,
                        $bundle_cohort,
                        $categoryName,
                        $question,
                        $description,
                        $max_score,
                        $weight,
                        $bundle_is_active,
                        $current_user_id
                    );

                    if (!$insert->execute()) {
                        throw new RuntimeException('Execute failed (criteria bundle insert): ' . ims_db_error($insert->error));
                    }

                    $savedCount++;
                }
            }

            $insert->close();

            if ($savedCount <= 0) {
                throw new RuntimeException('No valid category questions were submitted.');
            }

            $conn->commit();

            $_SESSION['success'] = $savedCount . ' question(s) saved successfully.'
                . ($skippedCount > 0 ? ' ' . $skippedCount . ' row(s) skipped.' : '');
        } catch (Throwable $bundleError) {
            $conn->rollback();
            throw $bundleError;
        }

        redirectTo('criteria', $criteriaRedirect);
    }

    /* ────────────────────────────────────────────────────────────────────── */
    /* 5b) COPY A CRITERIA SET TO ANOTHER OPPORTUNITY / COHORT               */
    /* ────────────────────────────────────────────────────────────────────── */
    if ($action === 'copy_criteria') {
        $criteriaRedirect = criteriaRedirectParams();
        $rt = (int)($_POST['copy_review_type_id'] ?? 0);
        [$fromOpp, $fromCohort] = rcs_pair_from($_POST, 'from_opportunity_id', 'from_cohort_id');
        [$toOpp, $toCohort] = rcs_pair_from($_POST, 'to_opportunity_id', 'to_cohort_id');
        if ($rt <= 0 || !isValidReviewType($conn, $rt, false)) {
            $_SESSION['error'] = 'Choose the review type to copy.';
            redirectTo('criteria', $criteriaRedirect);
        }
        if ([$toOpp, $toCohort] === [$fromOpp, $fromCohort]) {
            $_SESSION['error'] = 'Choose where to copy the criteria to (different from the source).';
            redirectTo('criteria', $criteriaRedirect);
        }
        rcs_ensure_schema($conn);
        [$tw, $tt, $tp] = rcs_exact_where($toOpp, $toCohort);
        $chk = $conn->prepare("SELECT COUNT(*) n FROM review_criteria WHERE review_type_id = ? AND {$tw}");
        $chk->bind_param('i' . $tt, ...array_merge([$rt], $tp));
        $chk->execute();
        if ((int)($chk->get_result()->fetch_assoc()['n'] ?? 0) > 0) {
            $chk->close();
            $_SESSION['error'] = 'The destination already has criteria for this review type. Edit those instead, or delete them first.';
            redirectTo('criteria', $criteriaRedirect);
        }
        $chk->close();
        [$fw, $ft, $fp] = rcs_exact_where($fromOpp, $fromCohort);
        $ins = $conn->prepare("INSERT INTO review_criteria
                (review_type_id, opportunity_id, cohort_id, category, question, description, max_score, weight, is_active, created_by, created_at, updated_at)
            SELECT review_type_id, ?, ?, category, question, description, max_score, weight, is_active, ?, NOW(), NOW()
            FROM review_criteria WHERE review_type_id = ? AND {$fw} ORDER BY criteria_id");
        if (!$ins) {
            throw new RuntimeException('Prepare failed (copy criteria): ' . ims_db_error($conn->error));
        }
        $ins->bind_param('iiii' . $ft, ...array_merge([$toOpp, $toCohort, $current_user_id, $rt], $fp));
        $ins->execute();
        $copied = $ins->affected_rows;
        $ins->close();
        $_SESSION[$copied > 0 ? 'success' : 'error'] = $copied > 0
            ? $copied . ' criteria copied. Edit them to fit this programme.'
            : 'The source has no criteria for this review type.';
        redirectTo('criteria', ['criteria_review_type_id' => $rt, 'criteria_opp' => $toOpp ?? 'none', 'criteria_cohort' => $toCohort ?? 'none']);
    }

    /* ────────────────────────────────────────────────────────────────────── */
    /* 6) SAVE MULTIPLE CRITERIA (LEGACY MODE)                               */
    /* ────────────────────────────────────────────────────────────────────── */
    if ($action === 'save_multiple_criteria') {
        $rows                 = $_POST['criteria_rows'] ?? [];
        $criteriaRedirect     = criteriaRedirectParams();
        $default_review_type_id = normalizeNullableReviewTypeId('default_review_type_id');
        $default_is_active      = normalizeBoolFlag('default_is_active', 1);

        if (!is_array($rows) || empty($rows)) {
            $_SESSION['error'] = 'Please add at least one criterion.';
            redirectTo('criteria', $criteriaRedirect);
        }

        if (!isValidReviewType($conn, $default_review_type_id, false)) {
            $_SESSION['error'] = 'Selected default review type does not exist.';
            redirectTo('criteria', $criteriaRedirect);
        }

        $stmt = $conn->prepare("
            INSERT INTO review_criteria
                (review_type_id, category, question, description, max_score, weight, is_active, created_by, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
        ");
        if (!$stmt) {
            throw new RuntimeException('Prepare failed (bulk criteria insert): ' . ims_db_error($conn->error));
        }

        $saved   = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            if (!is_array($row)) {
                $skipped++;
                continue;
            }

            $category    = cleanText($row['category'] ?? '');
            $question    = cleanText($row['question'] ?? '');
            $description = cleanText($row['description'] ?? '');
            $max_score   = clampFloat((float)($row['max_score'] ?? 10), 0, 100000);
            $weight      = clampFloat((float)($row['weight'] ?? 1), 0.1, 100);

            $row_status_raw = isset($row['is_active']) ? (int)$row['is_active'] : $default_is_active;
            $is_active = in_array($row_status_raw, [0, 1], true) ? $row_status_raw : $default_is_active;

            $row_rt_raw = isset($row['review_type_id']) ? trim((string)$row['review_type_id']) : '';
            $review_type_id = ($row_rt_raw !== '' && (int)$row_rt_raw > 0)
                ? (int)$row_rt_raw
                : $default_review_type_id;

            if ($category === '' || $question === '') {
                $skipped++;
                continue;
            }

            if (!isValidReviewType($conn, $review_type_id, false)) {
                $skipped++;
                continue;
            }

            $stmt->bind_param(
                'isssddii',
                $review_type_id,
                $category,
                $question,
                $description,
                $max_score,
                $weight,
                $is_active,
                $current_user_id
            );

            if ($stmt->execute()) {
                $saved++;
            } else {
                $skipped++;
            }
        }

        $stmt->close();

        if ($saved > 0) {
            $_SESSION['success'] = $saved . ' criteria saved successfully.'
                . ($skipped > 0 ? ' ' . $skipped . ' row(s) skipped.' : '');
        } else {
            $_SESSION['error'] = 'No valid criteria were submitted.';
        }

        redirectTo('criteria', $criteriaRedirect);
    }

    /* ────────────────────────────────────────────────────────────────────── */
    /* 7) DELETE CRITERION                                                   */
    /* ────────────────────────────────────────────────────────────────────── */
    if ($action === 'delete_criteria') {
        $criteria_id      = (int)($_POST['criteria_id'] ?? 0);
        $criteriaRedirect = criteriaRedirectParams();

        if ($criteria_id <= 0) {
            $_SESSION['error'] = 'Invalid criterion ID.';
            redirectTo('criteria', $criteriaRedirect);
        }

        $stmt = $conn->prepare('DELETE FROM review_criteria WHERE criteria_id = ? LIMIT 1');
        if (!$stmt) {
            throw new RuntimeException('Prepare failed (delete criteria): ' . ims_db_error($conn->error));
        }

        $stmt->bind_param('i', $criteria_id);
        $stmt->execute();
        $stmt->close();

        $_SESSION['success'] = 'Criterion deleted.';
        redirectTo('criteria', $criteriaRedirect);
    }

    /* ────────────────────────────────────────────────────────────────────── */
    /* 8) SAVE REVIEW TYPE                                                   */
    /* ────────────────────────────────────────────────────────────────────── */
    if ($action === 'save_review_type') {
        $review_type_id       = (int)($_POST['review_type_id'] ?? 0);
        $name                 = cleanText($_POST['name'] ?? '');
        $description          = cleanText($_POST['description'] ?? '');
        $sort_order           = clampInt((int)($_POST['sort_order'] ?? 0), 0, 9999);
        $is_active            = normalizeBoolFlag('is_active', 1);
        $reviewTypeRedirect   = reviewTypeRedirectParams();

        if ($name === '') {
            $_SESSION['error'] = 'Review type name is required.';
            redirectTo('review_types', $reviewTypeRedirect + ($review_type_id > 0 ? ['edit_review_type' => $review_type_id] : []));
        }

        $chk = $conn->prepare("
            SELECT review_type_id
            FROM review_types
            WHERE name = ?
              AND review_type_id != ?
            LIMIT 1
        ");
        if (!$chk) {
            throw new RuntimeException('Prepare failed (duplicate review type): ' . ims_db_error($conn->error));
        }

        $chk->bind_param('si', $name, $review_type_id);
        $chk->execute();
        $chk->store_result();
        $duplicate = $chk->num_rows > 0;
        $chk->close();

        if ($duplicate) {
            $_SESSION['error'] = 'A review type named "' . $name . '" already exists.';
            redirectTo('review_types', $reviewTypeRedirect + ($review_type_id > 0 ? ['edit_review_type' => $review_type_id] : []));
        }

        if ($review_type_id > 0) {
            $stmt = $conn->prepare("
                UPDATE review_types
                SET name = ?,
                    description = ?,
                    sort_order = ?,
                    is_active = ?,
                    updated_at = NOW()
                WHERE review_type_id = ?
                LIMIT 1
            ");
            if (!$stmt) {
                throw new RuntimeException('Prepare failed (update review type): ' . ims_db_error($conn->error));
            }

            $stmt->bind_param('ssiii', $name, $description, $sort_order, $is_active, $review_type_id);
            $stmt->execute();
            $stmt->close();

            $_SESSION['success'] = 'Review type "' . $name . '" updated.';
        } else {
            $stmt = $conn->prepare("
                INSERT INTO review_types
                    (name, description, sort_order, is_active, created_by, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, NOW(), NOW())
            ");
            if (!$stmt) {
                throw new RuntimeException('Prepare failed (insert review type): ' . ims_db_error($conn->error));
            }

            $stmt->bind_param('ssiii', $name, $description, $sort_order, $is_active, $current_user_id);
            $stmt->execute();
            $stmt->close();

            $_SESSION['success'] = 'Review type "' . $name . '" added.';
        }

        redirectTo('review_types');
    }

    /* ────────────────────────────────────────────────────────────────────── */
    /* 9) TOGGLE REVIEW TYPE                                                 */
    /* ────────────────────────────────────────────────────────────────────── */
    if ($action === 'toggle_review_type') {
        $review_type_id = (int)($_POST['review_type_id'] ?? 0);

        if ($review_type_id <= 0) {
            $_SESSION['error'] = 'Invalid review type ID.';
            redirectTo('review_types');
        }

        $stmt = $conn->prepare("
            UPDATE review_types
            SET is_active = NOT is_active,
                updated_at = NOW()
            WHERE review_type_id = ?
            LIMIT 1
        ");
        if (!$stmt) {
            throw new RuntimeException('Prepare failed (toggle review type): ' . ims_db_error($conn->error));
        }

        $stmt->bind_param('i', $review_type_id);
        $stmt->execute();
        $stmt->close();

        $_SESSION['success'] = 'Review type status updated.';
        redirectTo('review_types');
    }

    /* ────────────────────────────────────────────────────────────────────── */
    /* 10) DELETE REVIEW TYPE                                                */
    /* ────────────────────────────────────────────────────────────────────── */
    if ($action === 'delete_review_type') {
        $review_type_id = (int)($_POST['review_type_id'] ?? 0);

        if ($review_type_id <= 0) {
            $_SESSION['error'] = 'Invalid review type ID.';
            redirectTo('review_types');
        }

        $chk = $conn->prepare("
            SELECT COUNT(*)
            FROM application_reviews
            WHERE review_type_id = ?
        ");
        if (!$chk) {
            throw new RuntimeException('Prepare failed (check review type use): ' . ims_db_error($conn->error));
        }

        $chk->bind_param('i', $review_type_id);
        $chk->execute();
        $chk->bind_result($use_count);
        $chk->fetch();
        $chk->close();

        if ((int)$use_count > 0) {
            $_SESSION['error'] = 'Cannot delete: this review type is referenced by ' . (int)$use_count . ' review(s). Deactivate it instead.';
            redirectTo('review_types');
        }

        $stmt = $conn->prepare('DELETE FROM review_types WHERE review_type_id = ? LIMIT 1');
        if (!$stmt) {
            throw new RuntimeException('Prepare failed (delete review type): ' . ims_db_error($conn->error));
        }

        $stmt->bind_param('i', $review_type_id);
        $stmt->execute();
        $stmt->close();

        $_SESSION['success'] = 'Review type deleted.';
        redirectTo('review_types');
    }

    $_SESSION['error'] = 'Unknown action "' . $action . '".';
    redirectTo('assign');

} catch (Throwable $e) {
    error_log('process_manage_reviewers error [' . $action . ']: ' . $e->getMessage());

    $_SESSION['error'] = 'Action failed. Please try again.';

    if (in_array($action, ['save_criteria', 'save_criteria_bundle', 'save_multiple_criteria', 'delete_criteria'], true)) {
        redirectTo('criteria', criteriaRedirectParams());
    }

    if (in_array($action, ['save_review_type', 'toggle_review_type', 'delete_review_type'], true)) {
        redirectTo('review_types', reviewTypeRedirectParams());
    }

    if (in_array($action, ['send_reminders', 'remove_assignment'], true)) {
        redirectTo('status');
    }

    if (in_array($action, ['add_pool_reviewers', 'remove_pool_reviewer'], true)) {
        redirectTo('reviewers');
    }

    redirectTo('assign');
}