<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Waiting for your response (dashboard)
|--------------------------------------------------------------------------
| One list of everything that needs an answer from the signed-in user, each
| with a link that opens it ready to respond. Uses the same conditions and
| permissions as the pages themselves. A module whose tables do not exist
| (yet) is skipped, so one missing module never breaks the dashboard.
*/

const WFM_LIMIT = 50; // per kind

/** Rows of a query, or [] when it cannot run. */
function wfm_rows(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    try {
        $stmt = $conn->prepare($sql . ' LIMIT ' . WFM_LIMIT);
        if (!$stmt) {
            error_log('[waiting-for-me] ' . $conn->error);
            return [];
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
        $stmt->close();

        return $rows;
    } catch (Throwable $e) {
        error_log('[waiting-for-me] ' . $e->getMessage());
        return [];
    }
}

/** Names of the tables that exist, so missing modules are skipped quietly. */
function wfm_tables(mysqli $conn): array
{
    try {
        $res = $conn->query('SHOW TABLES');
        return $res ? array_fill_keys(array_map('strtolower', array_column($res->fetch_all(MYSQLI_NUM), 0)), true) : [];
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * @return list<array{kind:string,icon:string,title:string,meta:list<string>,since:?int,due:?int,url:string,go:string}>
 *         overdue first, then by due date, then longest waiting
 */
function wfm_items(mysqli $conn, int $uid): array
{
    if ($uid <= 0) {
        return [];
    }

    $tables = wfm_tables($conn);
    $items = [];
    $time = static fn($v): ?int => ($v && ($t = strtotime((string)$v)) && $t > 0) ? $t : null;
    $add = static function (string $kind, string $icon, string $title, array $meta, $since, $due, string $url, string $go) use (&$items, $time): void {
        $items[] = [
            'kind' => $kind, 'icon' => $icon, 'title' => trim($title) !== '' ? trim($title) : $kind,
            'meta' => array_values(array_filter(array_map('trim', $meta), static fn(string $m): bool => $m !== '')),
            'since' => $time($since), 'due' => $time($due), 'url' => $url, 'go' => $go,
        ];
    };
    $from = static fn($name): string => trim((string)$name) !== '' ? 'From ' . trim((string)$name) : '';
    $money = static fn($amount, $currency = 'UGX'): string => (float)$amount > 0 ? $currency . ' ' . number_format((float)$amount) : '';
    $short = static fn($text): string => mb_strimwidth(trim((string)preg_replace('/\s+/u', ' ', (string)$text)), 0, 110, '...', 'UTF-8');

    // E-Signatures: my turn to sign or approve.
    if (isset($tables['esign_recipients'])) {
        try {
            require_once __DIR__ . '/esign.php';
            foreach (esg_waiting_for($conn, $uid, WFM_LIMIT) as $r) {
                $approver = $r['role'] === 'Approver';
                $add('E-signature', $approver ? 'fa-stamp' : 'fa-pen-nib', (string)$r['title'],
                    [esg_ref((int)$r['envelope_id']), $from($r['sender_name']), (int)$r['signed'] . ' of ' . (int)$r['total'] . ' signed'],
                    $r['waiting_since'], $r['due_date'], 'esign?id=' . (int)$r['envelope_id'], $approver ? 'Review & approve' : 'Review & sign');
            }
        } catch (Throwable $e) {
            error_log('[waiting-for-me] e-sign: ' . $e->getMessage());
        }
    }

    // Requisitions: my review / approval, and my own returned for changes.
    if (isset($tables['requisitions'])) {
        $rows = wfm_rows($conn,
            "SELECT r.requisition_id, r.req_no, r.description, r.currency, r.total_amount, r.status, u.full_name,
                    COALESCE(CASE WHEN r.status = 'Pending Approval' THEN r.reviewed_at END, r.submitted_at, r.updated_at) AS since
               FROM requisitions r LEFT JOIN users u ON u.user_id = r.requester_id
              WHERE (r.status = 'Pending Review' AND r.reviewer_id = ?) OR (r.status = 'Pending Approval' AND r.approver_id = ?)
                 OR (r.status = 'Returned' AND r.requester_id = ?) ORDER BY since", 'iii', [$uid, $uid, $uid]);
        foreach ($rows as $r) {
            $id = (int)$r['requisition_id'];
            $returned = $r['status'] === 'Returned';
            $add('Requisition', $returned ? 'fa-rotate-left' : 'fa-file-invoice', $short($r['description']),
                [(string)($r['req_no'] ?: 'REQ-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT)), $returned ? 'Returned to you for changes' : $from($r['full_name']), $money($r['total_amount'], (string)$r['currency'])],
                $r['since'], null, 'requisitions?id=' . $id . ($returned ? '' : '&decide=1'),
                $returned ? 'Open & fix' : ($r['status'] === 'Pending Review' ? 'Review' : 'Approve'));
        }
    }

    // Activity / event requests: my signature, and my own returned for changes.
    if (isset($tables['activity_event_requests'])) {
        try {
            require_once __DIR__ . '/activity-requests.php';
            if (aer_ensure_schema($conn)) {
                $rows = wfm_rows($conn,
                    "SELECT r.request_id, r.reference_code, COALESCE(NULLIF(r.title, ''), r.activity_name) AS title, r.status, r.updated_at, u.full_name
                       FROM activity_event_requests r LEFT JOIN users u ON u.user_id = r.created_by
                      WHERE " . aer_waiting_sql($uid) . " OR (r.status = 'Returned' AND r.created_by = $uid) ORDER BY r.updated_at");
                foreach ($rows as $r) {
                    $returned = $r['status'] === 'Returned';
                    $add('Activity request', $returned ? 'fa-rotate-left' : 'fa-calendar-check', (string)$r['title'],
                        [(string)$r['reference_code'], $returned ? 'Returned to you for changes' : $from($r['full_name'])],
                        $r['updated_at'], null, 'activity-event-requests?id=' . (int)$r['request_id'] . ($returned ? '' : '&decide=1'),
                        $returned ? 'Open & fix' : 'Review & sign');
                }
            }
        } catch (Throwable $e) {
            error_log('[waiting-for-me] activity: ' . $e->getMessage());
        }
    }

    // Refunds and purchases in finance approval, and my own refunds sent back to me.
    if (isset($tables['fin_gates'])) {
        try {
            require_once __DIR__ . '/finance-approvals.php';
            foreach (array_slice(fap_waiting($conn, $uid), 0, WFM_LIMIT) as $g) {
                $add(FAP_TYPES[$g['subject_type']], 'fa-stamp', $short($g['title']), [(string)$g['reference'], $from($g['requester']), $money($g['amount'], (string)$g['currency'])],
                    $g['stage_since'], null, fap_url((string)$g['subject_type'], (int)$g['subject_id']), FAP_LABELS[$g['status']] ?? 'Review');
            }
            if (isset($tables['fin_refunds'])) {
                foreach (wfm_rows($conn, "SELECT refund_id, ref_no, purpose, currency, amount_requested, updated_at FROM fin_refunds WHERE COALESCE(prepared_by, requester_id) = ? AND status = 'Returned'", 'i', [$uid]) as $r) {
                    $add('Refund', 'fa-rotate-left', $short($r['purpose']), [(string)$r['ref_no'], 'Returned to you for changes', $money($r['amount_requested'], (string)$r['currency'])], $r['updated_at'], null, 'staff-refunds?id=' . (int)$r['refund_id'], 'Open & fix');
                }
            }
        } catch (Throwable $e) {
            error_log('[waiting-for-me] finance: ' . $e->getMessage());
        }
    }

    // Attendance corrections for HR to decide (never their own).
    if (isset($tables['att_corrections'])) {
        require_once __DIR__ . '/staff-attendance.php';
        if (att_can_manage()) {
            foreach (wfm_rows($conn, "SELECT c.work_date, c.reason, c.requested_at, u.full_name FROM att_corrections c LEFT JOIN users u ON u.user_id = c.user_id WHERE c.status = 'Pending' AND c.user_id <> ? ORDER BY c.requested_at", 'i', [$uid]) as $r) {
                $add('Attendance correction', 'fa-user-clock', $short($r['reason']), [$from($r['full_name']), date('j M Y', (int)strtotime((string)$r['work_date']))], $r['requested_at'], null, 'staff-attendance?view=corrections', 'Decide');
            }
        }
    }

    // Payment vouchers assigned to me.
    if (isset($tables['payment_vouchers'])) {
        require_once __DIR__ . '/voucher-approval.php';
        if (pva_ensure_schema($conn)) {
            foreach (wfm_rows($conn, "SELECT id, voucher_no, supplier, currency, total_amount, submitted_at FROM payment_vouchers
                WHERE approval_status = 'Pending Approval' AND approver_id = ? ORDER BY submitted_at", 'i', [$uid]) as $r) {
                $add('Payment voucher', 'fa-money-check', 'Payment to ' . $r['supplier'], [(string)$r['voucher_no'], $money($r['total_amount'], (string)$r['currency'])],
                    $r['submitted_at'], null, 'payment-voucher?approve=' . (int)$r['id'], 'Review & sign');
            }
        }
    }

    // Purchase requests (not my own: the page does not let anyone approve theirs).
    if (isset($tables['procurement_requests']) && ims_allowed('procurement.manage', ['Administrator', 'Operations/Admin', 'Accountant', 'Procurement Officer'], 'Review, approve and process all procurement requests')) {
        foreach (wfm_rows($conn, "SELECT p.procurement_id, p.title, p.estimated_budget, p.urgency, p.needed_by, p.updated_at, p.created_at, u.full_name
               FROM procurement_requests p LEFT JOIN users u ON u.user_id = p.created_by
              WHERE p.status IN ('Submitted', 'Under Review') AND p.created_by <> ? ORDER BY p.created_at", 'i', [$uid]) as $r) {
            $add('Purchase request', 'fa-cart-shopping', (string)$r['title'], [$from($r['full_name']), $money($r['estimated_budget']), $r['urgency'] . ' urgency'],
                $r['updated_at'] ?: $r['created_at'], $r['needed_by'], 'manage_procurement?tab=purchases#pr-' . (int)$r['procurement_id'], 'Review');
        }
    }

    // Asset requests.
    if (isset($tables['asset_requests']) && ims_allowed('assets.manage', ['Administrator', 'Operations/Admin', 'Accountant', 'Procurement Officer'], 'Approve, assign, return and delete assets')) {
        foreach (wfm_rows($conn, "SELECT a.request_id, a.asset_name, a.urgency_level, a.requested_at, u.full_name
               FROM asset_requests a LEFT JOIN users u ON u.user_id = a.staff_id
              WHERE a.status = 'Pending' ORDER BY a.requested_at") as $r) {
            $add('Asset request', 'fa-laptop', (string)$r['asset_name'], ['REQ-' . str_pad((string)$r['request_id'], 5, '0', STR_PAD_LEFT), $from($r['full_name']), $r['urgency_level'] . ' urgency'],
                $r['requested_at'], null, 'manage_procurement?tab=assets&review=' . (int)$r['request_id'], 'Review');
        }
    }

    // Monthly reports sent to me as supervisor, and my own returned reports.
    if (isset($tables['staff_monthly_reports'])) {
        $month = static fn($p): string => ($t = strtotime((string)$p . '-01')) ? date('F Y', $t) : (string)$p;
        foreach (wfm_rows($conn, "SELECT r.report_id, r.period, r.submitted_at, u.full_name
               FROM staff_monthly_reports r JOIN users u ON u.user_id = r.user_id
              WHERE r.status = 'Submitted' AND r.supervisor_id = ? AND r.user_id <> ? ORDER BY r.submitted_at", 'ii', [$uid, $uid]) as $r) {
            $add('Monthly report', 'fa-file-pen', $r['full_name'] . ' - ' . $month($r['period']), [$from($r['full_name'])],
                $r['submitted_at'], null, 'monthly-reports?view=report&id=' . (int)$r['report_id'], 'Approve or return');
        }
        foreach (wfm_rows($conn, "SELECT r.report_id, r.period, r.reviewed_at, r.review_comment, rv.full_name
               FROM staff_monthly_reports r LEFT JOIN users rv ON rv.user_id = r.reviewed_by
              WHERE r.status = 'Returned' AND r.user_id = ? ORDER BY r.reviewed_at", 'i', [$uid]) as $r) {
            $add('Monthly report returned', 'fa-rotate-left', 'Your ' . $month($r['period']) . ' report', [$from($r['full_name']), $short($r['review_comment'])],
                $r['reviewed_at'], null, 'monthly-reports?view=write&id=' . (int)$r['report_id'], 'Revise and resubmit');
        }
    }

    // Leave I decide (HR: everyone's).
    if (isset($tables['hr_leave_requests'], $tables['hr_leave_types'])) {
        $all = ims_allowed('leave.manage', ['Administrator', 'HR'], 'Manage leave: types, holidays, balances, decide any request') ? 1 : 0;
        foreach (wfm_rows($conn, "SELECT r.start_date, r.end_date, r.days, r.created_at, t.name, u.full_name
               FROM hr_leave_requests r JOIN hr_leave_types t ON t.type_id = r.type_id LEFT JOIN users u ON u.user_id = r.user_id
              WHERE r.status = 'Pending' AND r.user_id <> ? AND (r.approver_id = ? OR ? = 1) ORDER BY r.start_date", 'iii', [$uid, $uid, $all]) as $r) {
            $add('Leave request', 'fa-umbrella-beach', $r['full_name'] . ' - ' . $r['name'],
                [date('j M', strtotime((string)$r['start_date'])) . ' to ' . date('j M Y', strtotime((string)$r['end_date'])), (float)$r['days'] . ((float)$r['days'] === 1.0 ? ' day' : ' days')],
                $r['created_at'], $r['start_date'], 'leave?view=approvals', 'Approve or decline');
        }
    }

    // Appointment invitations.
    if (isset($tables['staff_appointments'], $tables['staff_appointment_participants'])) {
        foreach (wfm_rows($conn, "SELECT a.title, a.start_at, u.full_name
               FROM staff_appointments a
               JOIN staff_appointment_participants me ON me.appointment_id = a.appointment_id AND me.user_id = ?
               LEFT JOIN users u ON u.user_id = a.requester_id
              WHERE me.response = 'Pending' AND a.status IN ('Pending', 'Accepted') AND a.start_at > ? ORDER BY a.start_at", 'is', [$uid, date('Y-m-d H:i:s')]) as $r) {
            $add('Appointment', 'fa-calendar-plus', (string)$r['title'], [$from($r['full_name']), date('j M Y, H:i', strtotime((string)$r['start_at']))],
                null, $r['start_at'], 'appointments?view=requests', 'Accept or decline');
        }
    }

    // Appraisals of people I supervise.
    if (isset($tables['performance_appraisals'])) {
        foreach (wfm_rows($conn, "SELECT p.appraisal_id, p.submitted_at, u.full_name
               FROM performance_appraisals p LEFT JOIN users u ON u.user_id = p.user_id
              WHERE p.status = 'pending_review' AND p.supervisor_id = ? ORDER BY p.submitted_at", 'i', [$uid]) as $r) {
            $add('Appraisal', 'fa-clipboard-check', 'Appraisal of ' . $r['full_name'], [], $r['submitted_at'], null, 'view-appraisal?id=' . (int)$r['appraisal_id'], 'Review');
        }
    }

    // Management actions I own that are due within a week, or late.
    if (isset($tables['pm_actions'])) {
        foreach (wfm_rows($conn, "SELECT action_id, title, meeting, created_at, due_date FROM pm_actions WHERE owner_id = ? AND status IN ('Open', 'In progress') AND due_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY) ORDER BY due_date", 'i', [$uid]) as $r) {
            $add('Management action', 'fa-list-check', $short($r['title']), [(string)$r['meeting']], $r['created_at'], $r['due_date'], 'action-tracker?id=' . (int)$r['action_id'], 'Report');
        }
    }

    // My own quarterly appraisal while the round is open.
    if (isset($tables['pm_rounds'], $tables['performance_appraisals'], $tables['kpis'])) {
        foreach (wfm_rows($conn, "SELECT r.*, a.status AS mine FROM pm_rounds r LEFT JOIN performance_appraisals a ON a.round_id = r.round_id AND a.user_id = ?
              WHERE r.status = 'Open' AND (a.appraisal_id IS NULL OR a.status = 'draft') ORDER BY r.due_date", 'i', [$uid]) as $r) {
            require_once __DIR__ . '/quarter-appraisals.php';
            if ($r['mine'] === 'draft' || qa_kpis($conn, $uid, $r)) {
                $add('Appraisal', 'fa-clipboard-check', 'My appraisal for ' . qa_label($r), [], $r['opened_at'], $r['due_date'], 'quarterly-appraisals' . ($r['mine'] === 'draft' ? '?round=' . (int)$r['round_id'] : ''), $r['mine'] === 'draft' ? 'Continue' : 'Start');
            }
        }
    }

    // The Executive Director's KPIs go to the Board Chair and nobody else.
    require_once __DIR__ . '/kpi-privacy.php';
    if (isset($tables['kpis']) && kpi_is_board_chair()) {
        $edRoles = kpi_ed_roles($conn);
        foreach (wfm_rows($conn, "SELECT k.kpi_id, k.kpi_title, k.submitted_at, u.full_name
               FROM kpis k JOIN users u ON u.user_id = k.user_id
              WHERE k.status IN ('Submitted', 'Under Review') AND u.role IN (" . implode(',', array_fill(0, count($edRoles), '?')) . ") ORDER BY k.submitted_at", str_repeat('s', count($edRoles)), $edRoles) as $r) {
            $add('KPI', 'fa-bullseye', (string)$r['kpi_title'], [$from($r['full_name'])], $r['submitted_at'], null, 'view-kpi?id=' . (int)$r['kpi_id'], 'Review');
        }
    }

    // KPIs to approve: my direct reports' ones, and for HR those of staff without a supervisor.
    if (isset($tables['kpis'])) {
        require_once __DIR__ . '/performance.php';
        $backup = pm_can_backup_kpis();
        foreach (wfm_rows($conn, "SELECT k.kpi_id, k.user_id, k.kpi_title, k.submitted_at, u.full_name
               FROM kpis k LEFT JOIN users u ON u.user_id = k.user_id
              WHERE k.status IN ('Submitted', 'Under Review') AND k.user_id <> ? AND " . kpi_private_sql($conn) . ' ORDER BY k.submitted_at', 'i', [$uid]) as $r) {
            $supervisor = mr_supervisor_id($conn, (int)$r['user_id']);
            if ($supervisor !== $uid && !($backup && $supervisor <= 0)) {
                continue;
            }
            $add('KPI', 'fa-bullseye', (string)$r['kpi_title'], [$from($r['full_name'])], $r['submitted_at'], null, 'view-kpi?id=' . (int)$r['kpi_id'], 'Review');
        }
    }

    // Weekly reports, plans and changes to approved plans and KPIs (performance.php).
    if (isset($tables['pm_weeks'])) {
        try {
            require_once __DIR__ . '/performance.php';
            foreach (pm_weeks_waiting($conn, $uid) as $r) {
                $add('Weekly report', 'fa-calendar-week', 'Report for ' . pm_week_label((string)$r['week_start']), [$from($r['user_name'])], $r['submitted_at'], $r['week_start'] . ' ' . PM_REVIEW_DUE, 'weekly-plans?view=read&id=' . (int)$r['week_id'], 'Review');
            }
            foreach (wfm_rows($conn, "SELECT week_id, week_start, reviewed_at FROM pm_weeks WHERE user_id = ? AND status = 'Returned' ORDER BY week_start", 'i', [$uid]) as $r) {
                if (pm_valid_week((string)$r['week_start'])) {
                    $add('Weekly report', 'fa-rotate-left', 'Report for ' . pm_week_label((string)$r['week_start']), ['Returned to you for changes'], $r['reviewed_at'], null, 'weekly-plans?view=week&week=' . $r['week_start'], 'Open & fix');
                }
            }
            foreach (wfm_rows($conn, "SELECT p.plan_id, p.plan_type, p.title, p.submitted_at, u.full_name FROM pm_plans p LEFT JOIN users u ON u.user_id = p.submitted_by WHERE p.status = 'Submitted' ORDER BY p.submitted_at") as $r) {
                if (pm_can_approve_plan((string)$r['plan_type'])) {
                    $add('Plan', 'fa-compass', (string)$r['title'], [$from($r['full_name'])], $r['submitted_at'], null, 'plans?plan=' . (int)$r['plan_id'], 'Review');
                }
            }
            foreach (pm_changes($conn, $uid, true) as $r) {
                if ((int)$r['requested_by'] !== $uid) {
                    $add('Change', 'fa-code-compare', $short($r['subject_title']), [(string)($r['plan_title'] ?: 'KPI'), $from($r['requester_name'])], $r['requested_at'], null, 'plans?view=changes#change-' . (int)$r['change_id'], 'Review');
                }
            }
        } catch (Throwable $e) {
            error_log('[waiting-for-me] performance: ' . $e->getMessage());
        }
    }

    // Staff profiles to approve.
    if (isset($tables['employee_directory']) && ims_allowed('employees.approve', ['Administrator'], 'Approve or reject employee profiles')) {
        foreach (wfm_rows($conn, "SELECT full_name FROM employee_directory WHERE status = 'Submitted' ORDER BY full_name") as $r) {
            $add('Staff profile', 'fa-id-card', 'Profile of ' . $r['full_name'], [], null, null,
                'hr-operations?' . http_build_query(['view' => 'employees', 'compliance' => 'pending_approval', 'q' => $r['full_name']]), 'Review');
        }
    }

    // Space bookings still to come.
    if (isset($tables['space_bookings'], $tables['members']) && ims_allowed('bookings.approve', ['Administrator', 'Operations/Admin'], 'Approve bookings')) {
        require_once __DIR__ . '/guest-bookings.php';
        foreach (gb_fill_names($conn, wfm_rows($conn, "SELECT b.booking_id, b.member_id, b.booking_date, b.start_time, u.full_name
               FROM space_bookings b LEFT JOIN members m ON m.member_id = b.member_id LEFT JOIN users u ON u.user_id = m.user_id
              WHERE b.booking_status = 'Pending' AND b.booking_date >= ? ORDER BY b.booking_date, b.start_time", 's', [date('Y-m-d')]), 'full_name') as $r) {
            $add('Space booking', 'fa-door-open', 'Booking by ' . ($r['full_name'] ?: 'a member'), [date('j M Y', strtotime((string)$r['booking_date'])) . ', ' . substr((string)$r['start_time'], 0, 5)],
                null, $r['booking_date'], 'manage-bookings?status=Pending', 'Approve or reject');
        }
    }

    // Payment receipts from guests.
    if (isset($tables['space_bookings'], $tables['guest_bookings'], $tables['guest_accounts'])
        && ims_allowed('guest_bookings.payments', ['Administrator', 'Operations/Admin', 'Finance', 'Accountant'], 'Confirm guest booking payments')) {
        foreach (wfm_rows($conn, "SELECT b.booking_date, g.receipt_at, a.full_name FROM guest_bookings g
               JOIN space_bookings b ON b.booking_id = g.booking_id JOIN guest_accounts a ON a.guest_id = g.guest_id
              WHERE b.booking_status = 'Confirmed' AND b.payment_status <> 'Paid' AND g.receipt_file IS NOT NULL ORDER BY b.booking_date") as $r) {
            $add('Guest payment', 'fa-receipt', 'Receipt from ' . $r['full_name'], ['Booking on ' . date('j M Y', strtotime((string)$r['booking_date']))],
                $r['receipt_at'], $r['booking_date'], 'guest-bookings?show=receipts', 'Check');
        }
    }

    // Enquiries: mine, and for managers the ones nobody has yet.
    if (isset($tables['enquiries'])) {
        require_once __DIR__ . '/enquiries.php';
        foreach (wfm_rows($conn, "SELECT enquiry_id, topic, full_name, created_at FROM enquiries
              WHERE status = 'New' AND (assigned_to = ?" . (enq_can_manage() ? ' OR assigned_to IS NULL' : '') . ') ORDER BY created_at', 'i', [$uid]) as $r) {
            $add('Enquiry', 'fa-circle-question', 'Question from ' . $r['full_name'], [ENQ_TOPICS[$r['topic']] ?? 'Question'], $r['created_at'], null, 'enquiries?id=' . (int)$r['enquiry_id'], 'Answer');
        }
    }

    // Organization figures that need a second person.
    if (isset($tables['pm_figure_checks']) && wfm_rows($conn, "SELECT 1 FROM pm_figure_checks WHERE state = 'Waiting'")) {
        require_once __DIR__ . '/org-dashboards.php';
        foreach (OD_TABS as $tab => [$label, $icon]) {
            foreach (od_can_check($tab) ? array_slice(od_waiting($conn, $tab), 0, WFM_LIMIT) : [] as $r) {
                if ((int)$r['entered_by'] !== $uid) {
                    $add('Organization figures', $icon, "$label entry to check", [$from($r['entered_name'])], $r['entered_at'], null, "organization-figures?tab=$tab", 'Check');
                }
            }
        }
    }

    // Applicant decision communications: approvals, release, returned drafts.
    if (isset($tables['app_comm_batches'])) {
        try {
            require_once __DIR__ . '/application-comms.php';
            $can = array_map('acg_can', array_combine(array_keys(ACG_PERMS), array_keys(ACG_PERMS)));
            foreach (array_slice(acg_waiting_for($conn, $uid, $can), 0, WFM_LIMIT) as $b) {
                $returned = $b['status'] === 'returned';
                $add('Applicant communication', $returned ? 'fa-rotate-left' : 'fa-envelope-open-text',
                    (acg_is_general($b) ? 'General message' : $b['outcome_status'] . ' outcome') . ': ' . $b['opportunity_title'],
                    [$b['needs'], 'Revision ' . (int)$b['revision']],
                    $b['updated_at'], null, 'application-communications?batch_id=' . (int)$b['batch_id'] . '#batch',
                    $returned ? 'Open & fix' : ($b['status'] === 'approved' ? 'Release' : 'Review'));
            }
        } catch (Throwable $e) {
            error_log('[waiting-for-me] application comms: ' . $e->getMessage());
        }
    }

    // Safeguarding cases I hold that are still open (no details: they are confidential).
    if (isset($tables['sg_cases'])) {
        foreach (wfm_rows($conn, "SELECT case_id, case_ref, risk_level, status, next_followup, COALESCE(updated_at, created_at) AS since
               FROM sg_cases WHERE assigned_to = ? AND status <> 'Closed' ORDER BY next_followup IS NULL, next_followup", 'i', [$uid]) as $r) {
            $add('Safeguarding case', 'fa-shield-heart', (string)($r['case_ref'] ?: 'Case #' . (int)$r['case_id']),
                [$r['risk_level'] . ' risk', $r['status'], $r['next_followup'] ? 'Follow up ' . date('j M Y', strtotime((string)$r['next_followup'])) : 'No follow-up date'],
                $r['since'], $r['next_followup'], 'safeguarding?view=case&id=' . (int)$r['case_id'], 'Open case');
        }
    }

    // Communications content I own that is due within a week or overdue.
    if (isset($tables['comms_content'])) {
        foreach (wfm_rows($conn, "SELECT item_id, title, content_type, status, due_date, created_at
               FROM comms_content WHERE owner_id = ? AND status NOT IN ('Published', 'Cancelled')
                AND due_date IS NOT NULL AND due_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY) ORDER BY due_date", 'i', [$uid]) as $r) {
            $add('Communications', 'fa-bullhorn', (string)$r['title'], [$r['content_type'], $r['status']],
                $r['created_at'], $r['due_date'], 'communications-tracker?edit=' . (int)$r['item_id'], 'Update');
        }
    }

    usort($items, static fn(array $a, array $b): int => [$a['due'] ?? PHP_INT_MAX, $a['since'] ?? PHP_INT_MAX] <=> [$b['due'] ?? PHP_INT_MAX, $b['since'] ?? PHP_INT_MAX]);

    return $items;
}
