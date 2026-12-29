<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Super Admin: delete selected records on any list page
|--------------------------------------------------------------------------
| Many tables already have "Delete selected" through their own delete action
| (public/js/bulk-delete.js). The rest use this one. It ignores the status
| rules of those pages (e.g. "only drafts"), so it is for Super Admins only.
|
|   <table class="table"<?= sd_list('requisition') ?>>
|       <tr<?= sd_row('requisition', $row) ?>>      ($row = the record or its ID)
|
| Both print nothing for anyone else. Pages send the ticked IDs to
| super-delete.php, which deletes only the kinds of record listed here:
|
|   table, one, many   the record, and its name in messages
|   key                ID column in $row, when it is not the primary key's name
|   children           [table, column] rows that only make sense with the record
|   blockers           [table, column, reason] rows that must be deleted first
|   title              columns used to name the record in the audit log
|   files              true: also remove uploaded files the row points to
|   check / after      functions for anything special
*/

function sd_types(): array
{
    return [
        'activity_request' => ['table' => 'activity_event_requests', 'one' => 'request', 'many' => 'requests', 'title' => ['reference_code', 'title'],
            'children' => [['activity_event_request_reviews', 'request_id'], ['activity_event_request_reminders', 'request_id']],
            'after' => static fn(mysqli $c, int $id) => sd_run($c, "DELETE FROM budget_commitment_closures WHERE kind <> 'LPO' AND ref_id = ?", $id)],
        'activity' => ['table' => 'workplan_deliverables', 'key' => 'activity_id', 'one' => 'activity', 'many' => 'activities', 'title' => ['title']],
        'deliverable' => ['table' => 'milestone_deliverables', 'one' => 'deliverable', 'many' => 'deliverables', 'title' => ['deliverable_title']],
        'milestone' => ['table' => 'workplan_milestones', 'key' => 'milestone_id', 'one' => 'milestone', 'many' => 'milestones', 'title' => ['milestone_name'], 'children' => [['workplan_deliverables', 'milestone_id']]],
        'activity_log' => ['table' => 'activity_log', 'one' => 'log entry', 'many' => 'log entries'],
        'application' => ['table' => 'applications', 'one' => 'application', 'many' => 'applications', 'title' => ['startup_name'], 'files' => true,
            'blockers' => [['startup_milestones', 'application_id', 'it has startup milestones'], ['startup_field_visits', 'application_id', 'it has startup field visits'], ['cohort_members', 'application_id', 'it is in a cohort']],
            'children' => [['application_reviews', 'application_id'], ['application_review_scores', 'application_id'], ['review_scores', 'application_id'], ['reviewer_assignments', 'application_id'],
                ['application_status_emails', 'application_id'], ['application_reminder_log', 'application_id'], ['app_comm_recipients', 'application_id']]],
        'opportunity' => ['table' => 'application_opportunities', 'one' => 'opportunity', 'many' => 'opportunities', 'title' => ['opportunity_title'],
            'blockers' => [['applications', 'opportunity_id', 'it has applications'], ['app_comm_batches', 'opportunity_id', 'it has applicant communications']],
            'children' => [['application_forms', 'opportunity_id'], ['app_comm_policies', 'opportunity_id'], ['app_comm_scope_members', 'opportunity_id']]],
        'comm_batch' => ['table' => 'app_comm_batches', 'one' => 'communication', 'many' => 'communications', 'title' => ['outcome_status'],
            'children' => [['app_comm_approvals', 'batch_id'], ['app_comm_recipients', 'batch_id']]],
        'esign' => ['table' => 'esign_envelopes', 'one' => 'document', 'many' => 'documents', 'title' => ['title'],
            'children' => [['esign_fields', 'envelope_id'], ['esign_recipients', 'envelope_id'], ['esign_events', 'envelope_id']],
            'after' => static fn(mysqli $c, int $id) => static fn() => sd_remove_folder('esign/' . $id)],
        'event_invite' => ['table' => 'hub_event_invites', 'one' => 'invitation', 'many' => 'invitations', 'title' => ['full_name', 'email']],
        'space_booking' => ['table' => 'space_bookings', 'one' => 'booking', 'many' => 'bookings', 'title' => ['space_name', 'booking_date'],
            'after' => static function (mysqli $c, int $id) {
                $files = sd_exists($c, 'guest_bookings', 'booking_id') ? array_column(sd_rows($c, 'SELECT receipt_file FROM guest_bookings WHERE booking_id = ?', $id), 'receipt_file') : [];
                sd_run($c, 'DELETE FROM guest_bookings WHERE booking_id = ?', $id);
                return static function () use ($files): void {
                    require_once __DIR__ . '/guest-bookings.php';
                    foreach (array_filter($files) as $file) {
                        @unlink(gb_receipt_dir() . '/' . basename((string)$file));
                    }
                };
            }],
        'guest' => ['table' => 'guest_accounts', 'one' => 'guest', 'many' => 'guests', 'title' => ['full_name'], 'blockers' => [['guest_bookings', 'guest_id', 'the guest has bookings']]],
        'enquiry' => ['table' => 'enquiries', 'one' => 'question', 'many' => 'questions', 'title' => ['full_name'], 'children' => [['enquiry_messages', 'enquiry_id'], ['enquiry_alerts', 'enquiry_id']]],
        'hub_package' => ['table' => 'hub_space_packages', 'one' => 'package', 'many' => 'packages', 'title' => ['name'], 'blockers' => [['members', 'package_id', 'members are on it']]],
        'internet_log' => ['table' => 'internet_connection_logs', 'one' => 'log entry', 'many' => 'log entries'],
        'internet_subscription' => ['table' => 'internet_subscriptions', 'one' => 'subscription', 'many' => 'subscriptions', 'title' => ['receipt_number'], 'files' => true, 'children' => [['internet_connection_logs', 'subscription_id']]],
        'subscription_payment' => ['table' => 'subscription_payments', 'one' => 'payment', 'many' => 'payments', 'title' => ['invoice_number'], 'children' => [['payment_receipts', 'payment_id']]],
        'feedback' => ['table' => 'member_feedback', 'one' => 'feedback entry', 'many' => 'feedback entries', 'title' => ['subject']],
        'it_ticket' => ['table' => 'it_support_tickets', 'one' => 'request', 'many' => 'requests', 'title' => ['subject'], 'files' => true, 'children' => [['it_support_comments', 'ticket_id']]],
        'budget_line' => ['table' => 'project_program_budget_lines', 'one' => 'budget line', 'many' => 'budget lines', 'title' => ['budget_code', 'activity_name'],
            'children' => [['budget_line_expenses', 'budget_line_id'], ['budget_line_revisions', 'budget_line_id']]],
        'quotation_review' => ['table' => 'quotation_reviews', 'one' => 'review', 'many' => 'reviews'],
        'monthly_report' => ['table' => 'staff_monthly_reports', 'one' => 'report', 'many' => 'reports', 'title' => ['period'], 'check' => static fn(mysqli $c, int $id): string => sd_rows($c, "SELECT 1 FROM staff_monthly_reports WHERE report_id = ? AND status = 'Approved'", $id) ? 'it was approved, and approved performance records are kept' : '', 'children' => [['staff_monthly_report_log', 'report_id']]],
        'appraisal' => ['table' => 'performance_appraisals', 'one' => 'appraisal', 'many' => 'appraisals', 'title' => ['full_name', 'period_to'], 'check' => static fn(mysqli $c, int $id): string => sd_rows($c, "SELECT 1 FROM performance_appraisals WHERE appraisal_id = ? AND LOWER(status) IN ('reviewed', 'approved', 'completed')", $id) ? 'it was completed, and completed performance records are kept' : '', 'children' => [['appraisal_kpis', 'appraisal_id'], ['appraisal_kras', 'appraisal_id']]],
        'activity_plan' => ['table' => 'activity_plans', 'one' => 'plan', 'many' => 'plans', 'title' => ['plan_title'], 'children' => [['activity_weekly_entries', 'plan_id'], ['plan_activities', 'plan_id']]],
        'competency' => ['table' => 'bc_submissions', 'one' => 'assessment', 'many' => 'assessments', 'title' => ['full_name', 'period_to'], 'children' => [['bc_ratings', 'submission_id']]],
        'kpi' => ['table' => 'kpis', 'one' => 'KPI', 'many' => 'KPIs', 'title' => ['kpi_title'],
            'check' => static function (mysqli $c, int $id): string {
                require_once __DIR__ . '/kpi-privacy.php';
                $owner = (int)(sd_rows($c, 'SELECT user_id FROM kpis WHERE kpi_id = ?', $id)[0]['user_id'] ?? 0);
                if (kpi_is_private($c, $owner)) {
                    return 'it is private to the Executive Director and the Board Chair';
                }
                $kept = sd_rows($c, "SELECT 1 FROM kpis WHERE kpi_id = ? AND status IN ('Approved', 'Completed')", $id) || (sd_exists($c, 'pm_results', 'kpi_id') && sd_rows($c, 'SELECT 1 FROM pm_results WHERE kpi_id = ? LIMIT 1', $id));
                return $kept ? 'it was approved, and approved performance records are kept' : '';
            }, 'children' => [['kpi_comments', 'kpi_id'], ['kpi_review_history', 'kpi_id']]],
        'leave' => ['table' => 'hr_leave_requests', 'one' => 'leave record', 'many' => 'leave records', 'title' => ['start_date', 'end_date'], 'children' => [['hr_leave_covers', 'request_id']]],
        'followup' => ['table' => 'portfolio_followups', 'one' => 'follow-up', 'many' => 'follow-ups', 'title' => ['title']],
        'job_application' => ['table' => 'job_applications', 'one' => 'applicant', 'many' => 'applicants', 'title' => ['applicant_name'], 'files' => true,
            'children' => [['hr_candidates', 'application_id']], 'after' => static function (mysqli $c, int $id): void {
                foreach (sd_exists($c, 'hr_interviews', 'application_id') ? sd_rows($c, 'SELECT interview_id FROM hr_interviews WHERE application_id = ?', $id) : [] as $row) {
                    sd_children($c, sd_types()['interview'], (int)$row['interview_id']);
                    sd_run($c, 'DELETE FROM hr_interviews WHERE interview_id = ?', (int)$row['interview_id']);
                }
            }],
        'interview' => ['table' => 'hr_interviews', 'one' => 'interview', 'many' => 'interviews', 'title' => ['scheduled_at'], 'children' => [['hr_interview_scores', 'interview_id'], ['hr_interview_panel', 'interview_id']]],
        'policy' => ['table' => 'hr_policies', 'one' => 'policy', 'many' => 'policies', 'title' => ['title'], 'files' => true, 'children' => [['hr_policy_shares', 'policy_id']]],
        'requisition' => ['table' => 'requisitions', 'one' => 'petty cash request', 'many' => 'petty cash requests', 'title' => ['reference_code', 'purpose'], 'children' => [['requisition_items', 'requisition_id'], ['requisition_events', 'requisition_id']]],
        'petty_code' => ['table' => 'petty_cash_codes', 'one' => 'code', 'many' => 'codes', 'title' => ['code']],
        'safeguarding_case' => ['table' => 'sg_cases', 'one' => 'case', 'many' => 'cases', 'title' => ['case_ref'], 'children' => [['sg_case_actions', 'case_id']]],
        'field_visit' => ['table' => 'startup_field_visits', 'one' => 'field visit', 'many' => 'field visits', 'title' => ['visit_code'], 'files' => true],
        'evidence' => ['table' => 'startup_milestone_evidence', 'one' => 'evidence file', 'many' => 'evidence files', 'title' => ['evidence_title'], 'files' => true],
        'appointment' => ['table' => 'staff_appointments', 'one' => 'appointment', 'many' => 'appointments', 'title' => ['title'], 'children' => [['staff_appointment_participants', 'appointment_id']]],
        'notification' => ['table' => 'notifications', 'one' => 'notification', 'many' => 'notifications', 'title' => ['title']],
        'space' => ['table' => 'space_availability', 'key' => 'availability_id', 'one' => 'space', 'many' => 'spaces', 'title' => ['space_name']],
        'voucher' => ['table' => 'payment_vouchers', 'one' => 'voucher', 'many' => 'vouchers', 'title' => ['voucher_no', 'supplier'],
            'check' => static function (mysqli $c, int $id): string {
                require_once __DIR__ . '/quickbooks.php';
                require_once __DIR__ . '/voucher-attachments.php';
                pvf_ensure_schema($c);
                return qbo_voucher_in_books($c, $id) ? 'it was sent to QuickBooks. Delete its bill there, click Check on the QuickBooks page, then delete it here' : '';
            },
            'after' => static function (mysqli $c, int $id): callable {
                require_once __DIR__ . '/voucher-attachments.php';
                $paths = sd_exists($c, 'payment_voucher_attachments', 'voucher_id') ? pvf_remove_all($c, $id) : [];
                $logo = basename((string)(sd_rows($c, 'SELECT logo_filename FROM payment_vouchers WHERE id = ?', $id)[0]['logo_filename'] ?? ''));
                return static function () use ($paths, $id, $logo): void {
                    pvf_unlink_paths($paths);
                    if ($logo !== '') {
                        sd_remove_file('voucher_logos/' . $logo);
                    }
                    @rmdir(pvf_directory($id));
                };
            }],
    ];
}

/** Table attributes, or nothing when this user may not delete everything. $use = selector of tick boxes the page already has. */
function sd_list(string $type, string $use = ''): string
{
    if (!function_exists('ims_is_super_admin') || !ims_is_super_admin()) {
        return '';
    }
    $def = sd_types()[$type];
    return ' data-bulk-delete="super-delete" data-bulk-delete-batch data-bulk-delete-fields="' . htmlspecialchars(json_encode(['type' => $type]), ENT_QUOTES)
        . '" data-bulk-delete-label="' . $def['one'] . '|' . $def['many'] . '"' . ($use !== '' ? ' data-bulk-use="' . htmlspecialchars($use, ENT_QUOTES) . '"' : '');
}

function sd_row(string $type, mixed $row): string
{
    if (!function_exists('ims_is_super_admin') || !ims_is_super_admin()) {
        return '';
    }
    if (is_array($row)) {
        $def = sd_types()[$type];
        $row = $row[$def['key'] ?? (sd_key(db_connect(), $def['table']) ?? '')] ?? 0;
    }
    return (int)$row > 0 ? ' data-row-id="' . (int)$row . '"' : '';
}

/** Single-column primary key of a table, or null. */
function sd_key(mysqli $conn, string $table): ?string
{
    static $keys = [];
    if (!array_key_exists($table, $keys)) {
        $res = sd_exists($conn, $table) ? $conn->query("SHOW KEYS FROM `$table` WHERE Key_name = 'PRIMARY'") : false;
        $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
        $keys[$table] = count($rows) === 1 ? $rows[0]['Column_name'] : null;
    }
    return $keys[$table];
}

function sd_exists(mysqli $conn, string $table, string $column = ''): bool
{
    static $columns = [];
    if (!isset($columns[$table])) {
        $res = $conn->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $conn->real_escape_string($table) . "'");
        $columns[$table] = array_column($res ? $res->fetch_all(MYSQLI_NUM) : [], 0);
    }
    return $column === '' ? $columns[$table] !== [] : in_array($column, $columns[$table], true);
}

function sd_rows(mysqli $conn, string $sql, int $id): array
{
    $stmt = $conn->prepare($sql);
    if (!$stmt || !$stmt->bind_param('i', $id) || !$stmt->execute()) {
        throw new RuntimeException(ims_db_error($conn->error), $conn->errno);
    }
    $res = $stmt->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

/** Deletes; a table this installation does not have is skipped. */
function sd_run(mysqli $conn, string $sql, int $id): void
{
    if (preg_match('/FROM `?(\w+)/', $sql, $m) && sd_exists($conn, $m[1])) {
        sd_rows($conn, $sql, $id);
    }
}

function sd_children(mysqli $conn, array $def, int $id): void
{
    foreach ($def['children'] ?? [] as [$table, $column]) {
        if (sd_exists($conn, $table, $column)) {
            sd_run($conn, "DELETE FROM `$table` WHERE `$column` = ?", $id);
        }
    }
}

/** Deletes a file named by a stored upload path; never outside legacy/uploads. */
function sd_remove_file(string $relative): void
{
    $root = realpath(dirname(__DIR__) . '/uploads');
    $path = realpath(dirname(__DIR__) . '/uploads/' . $relative);
    if ($root !== false && $path !== false && str_starts_with($path, $root . DIRECTORY_SEPARATOR) && is_file($path)) {
        @unlink($path);
    }
}

function sd_remove_folder(string $relative): void
{
    foreach (glob(dirname(__DIR__) . '/uploads/' . $relative . '/*') ?: [] as $file) {
        sd_remove_file($relative . '/' . basename($file));
    }
    @rmdir(dirname(__DIR__) . '/uploads/' . $relative);
}

/**
 * Deletes records one by one: one that cannot go does not stop the others.
 * @return array{deleted:list<int>,refused:array<int,string>}
 */
function sd_delete(mysqli $conn, string $type, array $ids, int $userId): array
{
    $def = sd_types()[$type] ?? null;
    $out = ['deleted' => [], 'refused' => []];
    $key = $def ? sd_key($conn, $def['table']) : null;
    if (!$def || $key === null) {
        throw new InvalidArgumentException('These records cannot be deleted here.');
    }
    $names = [];
    foreach (array_unique(array_filter(array_map('intval', $ids))) as $id) {
        // Before the transaction: checks may create a missing table, which would commit it.
        $reason = isset($def['check']) ? $def['check']($conn, $id) : '';
        foreach ($def['blockers'] ?? [] as [$table, $column, $why]) {
            if ($reason === '' && sd_exists($conn, $table, $column) && sd_rows($conn, "SELECT 1 FROM `$table` WHERE `$column` = ? LIMIT 1", $id)) {
                $reason = $why;
            }
        }
        if ($reason !== '') {
            $out['refused'][$id] = $reason;
            continue;
        }
        $conn->begin_transaction();
        try {
            $row = sd_rows($conn, "SELECT * FROM `{$def['table']}` WHERE `$key` = ? FOR UPDATE", $id)[0] ?? null;
            if (!$row) {
                $conn->rollback();
                $out['refused'][$id] = 'it no longer exists';
                continue;
            }
            $cleanup = isset($def['after']) ? $def['after']($conn, $id) : null;
            sd_children($conn, $def, $id);
            sd_rows($conn, "DELETE FROM `{$def['table']}` WHERE `$key` = ?", $id);
            if (!$conn->commit()) {
                throw new RuntimeException(ims_db_error($conn->error), $conn->errno);
            }
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('[super-delete] ' . $type . ' ' . $id . ': ' . $e->getMessage());
            $out['refused'][$id] = $e->getCode() === 1451 ? 'other records still use it' : 'the database refused it';
            continue;
        }
        $out['deleted'][] = $id;
        $names[] = $id . ' ' . mb_substr(implode(' ', array_filter(array_map(static fn(string $c): string => (string)($row[$c] ?? ''), $def['title'] ?? []))), 0, 80);

        // Files last: only after the record is really gone.
        if (is_callable($cleanup)) {
            $cleanup();
        }
        if (!empty($def['files'])) {
            foreach ($row as $value) {
                $file = is_string($value) && strlen($value) < 500 && !str_contains($value, "\n") ? ims_upload_relative($value) : null;
                if ($file !== null) {
                    sd_remove_file($file);
                }
            }
        }
    }
    foreach (array_chunk($names, 25) as $part) {
        log_action($userId, 'Super Admin Delete', $def['table'], count($part) === 1 ? (int)$part[0] : null, count($part) . ' ' . (count($part) === 1 ? $def['one'] : $def['many']) . ': ' . implode('; ', $part));
    }
    return $out;
}
