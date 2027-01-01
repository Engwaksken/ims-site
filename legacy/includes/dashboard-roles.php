<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Dashboard by role: statistics cards and Overview panels
|--------------------------------------------------------------------------
| Each area (finance, HR, procurement...) is a named permission, so the Role
| Permissions page decides who sees it; the roles below are the defaults.
| Someone with several areas sees them one after the other. Someone with none
| gets figures about their own work.
|
| A figure that cannot be read (module or table missing) is left out instead
| of showing a misleading 0.
*/

require_once __DIR__ . '/waiting-for-me.php'; // wfm_rows(), wfm_tables()
require_once __DIR__ . '/currency.php';

/** @return list<string> areas the signed-in person sees, or ['personal'] */
function dsr_areas(): array
{
    $areas = array_keys(array_filter([
        'finance'     => ims_allowed('dashboard.area_finance', ['Finance', 'Accountant'], 'Dashboard cards: Finance (budgets, vouchers, petty cash)'),
        'hr'          => ims_allowed('dashboard.area_hr', ['HR'], 'Dashboard cards: HR (staff, leave, contracts, recruitment)'),
        'procurement' => ims_allowed('dashboard.area_procurement', ['Procurement Officer', 'Operations/Admin'], 'Dashboard cards: Procurement and assets'),
        'operations'  => ims_allowed('dashboard.area_operations', ['Operations/Admin'], 'Dashboard cards: Hub operations (bookings, visitors, members)'),
        'it'          => ims_allowed('dashboard.area_it', ['IT Officer'], 'Dashboard cards: IT support'),
        'meal'        => ims_allowed('dashboard.area_meal', ['MEAL Lead'], 'Dashboard cards: MEAL (indicators, participants)'),
        'executive'   => ims_allowed('dashboard.area_executive', ['Executive Director', 'Program Director'], 'Dashboard cards: Leadership summary'),
        'programmes'  => ims_allowed('dashboard.area_programmes', ['Administrator', 'Programs Lead', 'Program Manager', 'Program Officer', 'Project Officer'], 'Dashboard cards: Programmes and projects'),
        'reviews'     => ims_allowed('dashboard.area_reviews', ['Reviewer'], 'Dashboard cards: Application reviews assigned to them'),
    ]));

    return $areas ?: ['personal'];
}

/** 1250000 => "1.25M", 48200 => "48.2K"; the full amount goes in the tooltip. */
function dsr_money(float $amount, string $currency): string
{
    $abs = abs($amount);
    [$n, $unit] = match (true) {
        $abs >= 1e9 => [$amount / 1e9, 'B'],
        $abs >= 1e6 => [$amount / 1e6, 'M'],
        $abs >= 1e4 => [$amount / 1e3, 'K'],
        default => [$amount, ''],
    };
    $text = number_format($n, $unit === '' ? 0 : 2);
    if ($unit !== '') {
        $text = rtrim(rtrim($text, '0'), '.');
    }

    return $currency . ' ' . $text . $unit;
}

/**
 * Budget lines of a year per project / program, in USD. Committed = approved
 * activity requests, the same rule as finance-reports.php. Lines in other
 * currencies than USD and UGX cannot be converted and are counted separately.
 */
function dsr_budgets(mysqli $conn, int $year): ?array
{
    require_once __DIR__ . '/activity-requests.php';
    aer_ensure_schema($conn);
    $rate = ims_usd_ugx_rate($conn);
    $allocated = ims_fx_sql(bva_current_sql($conn, 'b'), 'b.currency', "'USD'", $rate);
    $requested = ims_fx_sql('r.requested_amount', 'r.currency', "'USD'", $rate);

    try {
        $stmt = $conn->prepare(
            "SELECT x.entity_type, x.entity_id, MAX(x.code) AS code, MAX(x.name) AS name,
                    SUM(x.allocated) AS allocated, SUM(x.committed) AS committed, SUM(x.is_other) AS other_lines
               FROM (
                 SELECT b.entity_type, b.entity_id,
                        CASE WHEN b.entity_type = 'Project' THEN p.project_code ELSE pr.program_code END AS code,
                        CASE WHEN b.entity_type = 'Project' THEN p.project_name ELSE pr.program_name END AS name,
                        $allocated AS allocated,
                        CASE WHEN UPPER(b.currency) IN ('USD', 'UGX') THEN COALESCE((SELECT SUM($requested) FROM activity_event_requests r
                             WHERE r.entity_type = b.entity_type AND r.entity_id = b.entity_id AND r.activity_name = b.activity_name
                               AND YEAR(r.start_date) = b.fiscal_year
                               AND (r.status = 'Approved' OR (r.status = 'Director Approval' AND r.flow < 2) OR (r.status = 'Finance Review' AND r.flow >= 2))), 0) ELSE 0 END AS committed,
                        UPPER(b.currency) NOT IN ('USD', 'UGX') AS is_other
                   FROM project_program_budget_lines b
                   LEFT JOIN projects p ON b.entity_type = 'Project' AND p.project_id = b.entity_id
                   LEFT JOIN programs pr ON b.entity_type = 'Program' AND pr.id = b.entity_id
                  WHERE b.fiscal_year = ?
               ) x
              GROUP BY x.entity_type, x.entity_id"
        );
        if (!$stmt) {
            throw new RuntimeException(ims_db_error($conn->error));
        }
        $stmt->bind_param('i', $year);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (Throwable $e) {
        error_log('[dashboard-roles] budgets: ' . $e->getMessage());
        return null;
    }

    return [
        'rows' => $rows,
        'allocated' => (float)array_sum(array_map('floatval', array_column($rows, 'allocated'))),
        'committed' => (float)array_sum(array_map('floatval', array_column($rows, 'committed'))),
        'other_lines' => (int)array_sum(array_map('intval', array_column($rows, 'other_lines'))),
    ];
}

/** Collects cards and panels; the first card with a label wins. */
final class DsrBoard
{
    public array $cards = [];
    public array $panels = [];
    private array $tables;

    public function __construct(public mysqli $conn, public int $uid, public array $shared)
    {
        $this->tables = wfm_tables($conn);
    }

    public function has(string ...$names): bool
    {
        foreach ($names as $name) {
            if (!isset($this->tables[$name])) {
                return false;
            }
        }
        return true;
    }

    public function rows(string $sql, string $types = '', array $params = []): array
    {
        return wfm_rows($this->conn, $sql, $types, $params);
    }

    /** First row, or null when the query cannot run. */
    public function row(string $sql, string $types = '', array $params = []): ?array
    {
        return $this->rows($sql, $types, $params)[0] ?? null;
    }

    public function count(string $sql, string $types = '', array $params = []): ?int
    {
        return self::int($this->row($sql, $types, $params), 'n');
    }

    public static function int(?array $row, string $key): ?int
    {
        return $row === null ? null : (int)($row[$key] ?? 0);
    }

    public function stat(string $key): ?int
    {
        return isset($this->shared['stats'][$key]) ? (int)$this->shared['stats'][$key] : null;
    }

    public function card(string $label, string|int|null $value, string $icon, string $bg, string $url = '', string $sub = '', string $title = ''): void
    {
        if ($value === null) {
            return;
        }
        $this->cards[$label] ??= [
            'label' => $label, 'value' => is_int($value) ? number_format($value) : $value,
            'icon' => $icon, 'bg' => $bg, 'url' => $url, 'sub' => $sub, 'title' => $title,
        ];
    }

    public function money(string $label, float $amount, string $currency, string $icon, string $bg, string $url, string $sub = ''): void
    {
        $this->card($label, dsr_money($amount, $currency), $icon, $bg, $url, $sub, $currency . ' ' . number_format($amount, 2));
    }

    /** @param list<array{title:string,url:string,meta:array,badge:string,tone:string}> $rows */
    public function panel(string $key, string $title, string $icon, string $url, string $empty, array $rows): void
    {
        $this->panels[$key] ??= ['key' => $key, 'title' => $title, 'icon' => $icon, 'url' => $url, 'empty' => $empty, 'rows' => array_slice($rows, 0, 6)];
    }
}

function dsr_date(mixed $value): string
{
    $t = $value ? strtotime((string)$value) : false;
    return $t && $t > 0 ? date('j M Y', $t) : '';
}

function dsr_plural(int $n, string $one, string $many): string
{
    return number_format($n) . ' ' . ($n === 1 ? $one : $many);
}

/** @return array{title:string,url:string,meta:array,badge:string,tone:string} */
function dsr_item(mixed $title, string $url, array $meta, mixed $badge, string $tone = 'badge-pending'): array
{
    return ['title' => trim((string)$title) ?: 'Untitled', 'url' => $url, 'meta' => $meta, 'badge' => (string)$badge, 'tone' => $tone];
}

/* ======================================================================
 | Areas
 * ==================================================================== */

function dsr_fin_cards(DsrBoard $d): void
{
    if (!$d->has('fin_gates', 'fin_refunds')) {
        return;
    }
    $r = $d->row("SELECT SUM(status = 'Accountant') AS a, SUM(status = 'Head') AS h, SUM(status = 'Executive') AS e FROM fin_gates");
    $d->card('Accountant Review', DsrBoard::int($r, 'a'), 'fa-calculator', 'bg-amber', 'finance-approvals?view=pipeline&state=Accountant', 'refunds and purchases');
    $d->card('Finance Approval', DsrBoard::int($r, 'h'), 'fa-stamp', 'bg-blue', 'finance-approvals?view=pipeline&state=Head', 'refunds and purchases');
    $d->card('ED Authorisation', DsrBoard::int($r, 'e'), 'fa-signature', 'bg-purple', 'finance-approvals?view=pipeline&state=Executive', 'refunds and purchases');
    $d->card('Refunds to Pay', $d->count("SELECT COUNT(*) AS n FROM fin_refunds WHERE status IN ('Authorized', 'Part Paid')"), 'fa-wallet', 'bg-green', 'finance-approvals?view=pipeline&type=refund&state=unpaid');
}

/** The latest clock import and what HR or IT still has to do with it. */
function dsr_attendance_cards(DsrBoard $d, bool $hr): void
{
    if (!$d->has('att_imports', 'att_people', 'att_corrections')) {
        return;
    }
    $last = array_values(array_filter($d->rows('SELECT * FROM att_imports ORDER BY import_id DESC LIMIT 50'), static fn(array $i): bool => empty($i['removed_at'])))[0] ?? null;
    $d->card('Last Clock Import', $last ? dsr_date($last['uploaded_at']) : 'Never', 'fa-file-arrow-up', 'bg-blue', 'staff-attendance?view=import', $last && $last['rows_bad'] ? (int)$last['rows_bad'] . ' rows with a problem' : '');
    $d->card('Clock Numbers to Match', $d->count('SELECT COUNT(*) AS n FROM att_people WHERE user_id IS NULL AND is_ignored = 0'), 'fa-id-badge', 'bg-amber', 'staff-attendance?view=people');
    if ($hr) {
        $d->card('Attendance Corrections', $d->count("SELECT COUNT(*) AS n FROM att_corrections WHERE status = 'Pending'"), 'fa-user-clock', 'bg-purple', 'staff-attendance?view=corrections', 'waiting for HR');
    }
}

function dsr_finance(DsrBoard $d): void
{
    dsr_fin_cards($d);
    $rate = ims_usd_ugx_rate($d->conn);
    $ugx = ims_fx_sql('total_amount', 'currency', "'UGX'", $rate);
    $year = (int)date('Y');
    $month = date('Y-m-01');

    if ($d->has('project_program_budget_lines', 'activity_event_requests') && ($b = dsr_budgets($d->conn, $year)) !== null) {
        $over = $b['committed'] > $b['allocated'];
        $burn = $b['allocated'] > 0 ? round($b['committed'] / $b['allocated'] * 100, 1) : 0;
        $other = $b['other_lines'] ? dsr_plural($b['other_lines'], 'line', 'lines') . ' in other currencies not included' : '';
        $d->money($year . ' Budget', $b['allocated'], 'USD', 'fa-coins', 'bg-primary', 'finance-reports', $other);
        $d->money('Committed Spend', $b['committed'], 'USD', 'fa-hand-holding-dollar', $over ? 'bg-red' : 'bg-amber', 'finance-reports', $burn . '% of budget');
        $d->money('Budget Remaining', $b['allocated'] - $b['committed'], 'USD', 'fa-wallet', $over ? 'bg-red' : 'bg-green', 'finance-reports');

        $used = static fn(array $r): float => (float)$r['allocated'] > 0 ? round((float)$r['committed'] / (float)$r['allocated'] * 100, 1) : 0.0;
        usort($b['rows'], static fn(array $x, array $y): int => $used($y) <=> $used($x));
        $rows = [];
        foreach ($b['rows'] as $r) {
            $pct = $used($r);
            $rows[] = dsr_item($r['code'] . ' ' . $r['name'], 'finance-reports',
                ['USD ' . number_format((float)$r['committed']) . ' of ' . number_format((float)$r['allocated'])],
                $pct . '% used', $pct > 100 ? 'badge-rejected' : ($pct >= 80 ? 'badge-pending' : 'badge-approved'));
        }
        $d->panel('finance-budgets', 'Budget Use by Project', 'fa-coins', 'finance-reports', 'No budget lines for ' . $year . ' yet.', $rows);
    }

    if ($d->has('payment_vouchers')) {
        require_once __DIR__ . '/voucher-approval.php';
        if (pva_ensure_schema($d->conn)) {
            $v = $d->row(
                "SELECT SUM(approval_status = 'Pending Approval') AS pending,
                        SUM(CASE WHEN approval_status = 'Pending Approval' THEN $ugx ELSE 0 END) AS pending_ugx,
                        SUM(approval_status = 'Pending Approval' AND UPPER(currency) NOT IN ('UGX', 'USD')) AS pending_other,
                        SUM(approval_status = 'Approved' AND approved_at >= ?) AS approved,
                        SUM(CASE WHEN approval_status = 'Approved' AND approved_at >= ? THEN $ugx ELSE 0 END) AS approved_ugx,
                        SUM(approval_status = 'Approved' AND approved_at >= ? AND UPPER(currency) NOT IN ('UGX', 'USD')) AS approved_other
                   FROM payment_vouchers", 'sss', [$month, $month, $month]);
            if ($v !== null) {
                $note = static fn(string $key): string => (int)$v[$key] > 0 ? ', plus ' . (int)$v[$key] . ' in other currencies' : '';
                $d->card('Vouchers Pending Approval', (int)$v['pending'], 'fa-file-invoice-dollar', 'bg-amber', 'payment-voucher',
                    dsr_money((float)$v['pending_ugx'], 'UGX') . $note('pending_other'), 'UGX ' . number_format((float)$v['pending_ugx'], 2));
                $d->money('Vouchers Approved This Month', (float)$v['approved_ugx'], 'UGX', 'fa-money-check-dollar', 'bg-green', 'payment-voucher',
                    dsr_plural((int)$v['approved'], 'voucher', 'vouchers') . ((int)$v['approved_other'] > 0 ? ', ' . (int)$v['approved_other'] . ' in other currencies not added' : ''));
            }
            $rows = [];
            foreach ($d->rows('SELECT voucher_no, voucher_date, supplier, currency, total_amount, approval_status FROM payment_vouchers ORDER BY voucher_date DESC, id DESC') as $r) {
                $rows[] = dsr_item($r['supplier'] ?: $r['voucher_no'], 'payment-voucher?q=' . rawurlencode((string)$r['voucher_no']),
                    [$r['voucher_no'], $r['currency'] . ' ' . number_format((float)$r['total_amount']), dsr_date($r['voucher_date'])], $r['approval_status'],
                    ['Approved' => 'badge-approved', 'Pending Approval' => 'badge-pending', 'Returned' => 'badge-rejected'][$r['approval_status']] ?? 'badge-light');
            }
            $d->panel('finance-vouchers', 'Recent Payment Vouchers', 'fa-money-check-dollar', 'payment-voucher', 'No payment vouchers yet.', $rows);
        }
    }

    if ($d->has('requisitions') && ims_allowed('requisitions.view_all', ['Administrator', 'Finance'], 'View every staff requisition')) {
        $r = $d->row("SELECT COUNT(*) AS n, SUM($ugx) AS ugx FROM requisitions WHERE status IN ('Pending Review', 'Pending Approval')");
        $d->card('Petty Cash in Progress', DsrBoard::int($r, 'n'), 'fa-receipt', 'bg-purple', 'requisitions?view=all', $r ? dsr_money((float)$r['ugx'], 'UGX') : '');
    }
    if ($d->has('payment_receipts')) {
        $d->card('Receipts to Verify', $d->count("SELECT COUNT(*) AS n FROM payment_receipts WHERE verification_status = 'Pending'"), 'fa-clipboard-check', 'bg-red', 'hub-operations');
    }
    if ($d->has('subscription_payments')) {
        $r = $d->row("SELECT SUM(amount) AS total, COUNT(*) AS n FROM subscription_payments WHERE payment_status = 'Paid' AND created_at >= ?", 's', [$month]);
        if ($r !== null) {
            $d->money('Member Payments This Month', (float)$r['total'], 'UGX', 'fa-id-card', 'bg-blue', 'hub-operations', dsr_plural((int)$r['n'], 'payment', 'payments'));
        }
    }
}

function dsr_hr(DsrBoard $d): void
{
    require_once __DIR__ . '/leave.php'; // also hr.php
    $today = date('Y-m-d');
    $hr = hr_overview_stats($d->conn);
    $d->card('Staff', $hr['staff'], 'fa-users', 'bg-primary', 'hr-operations?view=employees', $hr['compliant'] . ' with complete files');

    if ($d->has('hr_leave_requests', 'hr_leave_types')) {
        $off = leave_on_leave($d->conn, $today);
        $d->card('On Leave Today', count($off), 'fa-umbrella-beach', 'bg-blue', 'leave?view=dashboard');
        $d->card('Leave Requests Pending', leave_pending_count($d->conn), 'fa-hourglass-half', 'bg-amber', 'leave?view=approvals');

        $rows = [];
        foreach (array_merge($off, leave_upcoming($d->conn, $today, 14)) as $r) {
            $rows[] = dsr_item($r['user_name'] ?? 'Staff member', 'leave?view=dashboard', [dsr_date($r['start_date']) . ' to ' . dsr_date($r['end_date'])],
                $r['start_date'] <= $today ? 'On leave' : $r['status'], $r['status'] === 'Pending' ? 'badge-pending' : 'badge-approved');
        }
        $d->panel('hr-leave', 'Leave: Now and Next 14 Days', 'fa-umbrella-beach', 'leave?view=dashboard', 'Nobody is on leave.', $rows);
    }

    dsr_attendance_cards($d, true);
    $d->card('Profiles to Approve', $hr['pending_approval'], 'fa-id-card', 'bg-purple', 'hr-operations?view=employees&compliance=pending_approval');
    $d->card('Contracts Ending Soon', $hr['contracts_ending'], 'fa-file-signature', 'bg-red', 'hr-operations?view=employees&compliance=contract_ending',
        $hr['contracts_expired'] ? $hr['contracts_expired'] . ' already expired' : 'Within ' . HR_CONTRACT_NOTICE_DAYS . ' days');
    $d->card('Missing Documents', $hr['missing_docs'], 'fa-folder-open', 'bg-amber', 'hr-operations?view=employees&compliance=missing_docs', 'staff files');
    $d->card('Open Jobs', $hr['open_jobs'], 'fa-briefcase', 'bg-green', 'recruitment', dsr_plural($hr['applications_month'], 'application', 'applications') . ' this month');
    $d->card('Upcoming Interviews', $hr['upcoming_interviews'], 'fa-comments', 'bg-blue', 'recruitment',
        $hr['scorecards_due'] ? dsr_plural($hr['scorecards_due'], 'scorecard', 'scorecards') . ' due' : '');

    $rows = [];
    foreach (hr_contracts($d->conn) as $r) {
        $left = (int)$r['contract_days_left'];
        $rows[] = dsr_item($r['name'], 'hr-operations?view=employees&compliance=' . ($left < 0 ? 'contract_expired' : 'contract_ending'),
            [$r['job_title'] ?? '', 'Ends ' . dsr_date($r['contract_end_date'])],
            $left < 0 ? 'Expired' : dsr_plural($left, 'day', 'days') . ' left', $left < 0 ? 'badge-rejected' : 'badge-pending');
    }
    $d->panel('hr-contracts', 'Contracts Ending', 'fa-file-signature', 'hr-operations', 'No contracts ending soon.', $rows);
}

function dsr_procurement(DsrBoard $d): void
{
    if ($d->has('procurement_requests')) {
        $r = $d->row("SELECT SUM(status IN ('Submitted', 'Under Review')) AS pending,
                             SUM(CASE WHEN status IN ('Submitted', 'Under Review') THEN estimated_budget ELSE 0 END) AS value,
                             SUM(status = 'Approved' AND updated_at >= ?) AS approved FROM procurement_requests", 's', [date('Y-m-01')]);
        $d->card('Purchase Requests to Review', DsrBoard::int($r, 'pending'), 'fa-cart-shopping', 'bg-amber', 'manage_procurement?tab=purchases', $r ? dsr_money((float)$r['value'], 'UGX') : '');
        $d->card('Purchases Approved This Month', DsrBoard::int($r, 'approved'), 'fa-circle-check', 'bg-green', 'manage_procurement?tab=purchases');

        $rows = [];
        foreach ($d->rows("SELECT p.procurement_id, p.title, p.estimated_budget, p.urgency, p.needed_by, u.full_name FROM procurement_requests p
                 LEFT JOIN users u ON u.user_id = p.created_by WHERE p.status IN ('Submitted', 'Under Review')
                 ORDER BY p.needed_by IS NULL, p.needed_by, p.created_at") as $p) {
            $rows[] = dsr_item($p['title'], 'manage_procurement?tab=purchases#pr-' . (int)$p['procurement_id'],
                [$p['full_name'], 'UGX ' . number_format((float)$p['estimated_budget']), $p['needed_by'] ? 'Needed by ' . dsr_date($p['needed_by']) : ''],
                $p['urgency'] . ' urgency', in_array($p['urgency'], ['High', 'Critical', 'Urgent'], true) ? 'badge-rejected' : 'badge-pending');
        }
        $d->panel('procurement-requests', 'Purchase Requests to Review', 'fa-cart-shopping', 'manage_procurement?tab=purchases', 'No purchase requests waiting.', $rows);
    }

    if ($d->has('asset_requests')) {
        $d->card('Asset Requests Pending', $d->count("SELECT COUNT(*) AS n FROM asset_requests WHERE status = 'Pending'"), 'fa-laptop', 'bg-purple', 'manage_procurement?tab=assets');
        $rows = [];
        foreach ($d->rows("SELECT a.request_id, a.asset_name, a.urgency_level, a.requested_at, u.full_name FROM asset_requests a
                 LEFT JOIN users u ON u.user_id = a.staff_id WHERE a.status = 'Pending' ORDER BY a.requested_at") as $a) {
            $rows[] = dsr_item($a['asset_name'], 'manage_procurement?tab=assets&review=' . (int)$a['request_id'],
                [$a['full_name'], dsr_date($a['requested_at'])], $a['urgency_level'] . ' urgency');
        }
        $d->panel('asset-requests', 'Asset Requests Pending', 'fa-laptop', 'manage_procurement?tab=assets', 'No asset requests waiting.', $rows);
    }

    if ($d->has('assets')) {
        $r = $d->row("SELECT SUM(availability_status <> 'Disposed') AS total, SUM(availability_status = 'Available') AS available, SUM(availability_status = 'Under Repair') AS repair FROM assets");
        $d->card('Assets', DsrBoard::int($r, 'total'), 'fa-boxes-stacked', 'bg-primary', 'manage_assets', $r ? number_format((int)$r['available']) . ' available' : '');
        $d->card('Assets Under Repair', DsrBoard::int($r, 'repair'), 'fa-screwdriver-wrench', 'bg-red', 'asset_maintenance');
    }
}

function dsr_operations(DsrBoard $d): void
{
    if ($d->has('space_bookings')) {
        $r = $d->row("SELECT SUM(booking_date = CURDATE() AND booking_status <> 'Cancelled') AS today, SUM(booking_status = 'Pending' AND booking_date >= CURDATE()) AS pending FROM space_bookings");
        $d->card('Bookings Today', DsrBoard::int($r, 'today'), 'fa-door-open', 'bg-blue', 'manage-bookings', $r ? (int)$r['pending'] . ' to approve' : '');
    }
    if ($d->has('hub_visitors')) {
        $d->card('Visitors Today', $d->count('SELECT COUNT(*) AS n FROM hub_visitors WHERE visit_date = CURDATE()'), 'fa-person-walking', 'bg-green', 'hub-visitors');
    }
    $expiring = $d->count("SELECT COUNT(*) AS n FROM members WHERE membership_status = 'Active' AND subscription_end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)");
    $d->card('Active Members', $d->stat('active_memberships'), 'fa-id-badge', 'bg-primary', 'hub-operations', $expiring !== null ? $expiring . ' expiring in 30 days' : '');
}

function dsr_it(DsrBoard $d): void
{
    dsr_attendance_cards($d, false);
    if ($d->has('it_support_tickets')) {
        $r = $d->row("SELECT SUM(status IN ('Open', 'In Progress', 'On Hold')) AS queue,
                             SUM(status IN ('Open', 'In Progress', 'On Hold') AND assigned_to = ?) AS mine,
                             SUM(status IN ('Open', 'In Progress', 'On Hold') AND assigned_to IS NULL) AS unassigned,
                             SUM(status IN ('Open', 'In Progress', 'On Hold') AND priority IN ('High', 'Critical')) AS urgent,
                             SUM(status IN ('Resolved', 'Closed') AND resolved_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)) AS done
                        FROM it_support_tickets", 'i', [$d->uid]);
        $d->card('Open IT Requests', DsrBoard::int($r, 'queue'), 'fa-headset', 'bg-primary', 'it-support');
        $d->card('Assigned to Me', DsrBoard::int($r, 'mine'), 'fa-user-gear', 'bg-blue', 'it-support?view=mine');
        $d->card('Unassigned', DsrBoard::int($r, 'unassigned'), 'fa-inbox', 'bg-amber', 'it-support?view=unassigned');
        $d->card('High or Critical', DsrBoard::int($r, 'urgent'), 'fa-triangle-exclamation', 'bg-red', 'it-support');
        $d->card('Resolved in 7 Days', DsrBoard::int($r, 'done'), 'fa-circle-check', 'bg-green', 'it-support?view=done');

        $rows = [];
        foreach ($d->rows("SELECT t.ticket_id, t.subject, t.priority, t.status, t.created_at, u.full_name FROM it_support_tickets t LEFT JOIN users u ON u.user_id = t.requester_id
                 WHERE t.status IN ('Open', 'In Progress', 'On Hold') ORDER BY FIELD(t.priority, 'Critical', 'High', 'Medium', 'Low'), t.created_at") as $t) {
            $rows[] = dsr_item($t['subject'], 'it-support?id=' . (int)$t['ticket_id'], [$t['full_name'], $t['status'], dsr_date($t['created_at'])],
                $t['priority'], in_array($t['priority'], ['High', 'Critical'], true) ? 'badge-rejected' : 'badge-pending');
        }
        $d->panel('it-queue', 'IT Requests to Handle', 'fa-headset', 'it-support', 'No open IT requests.', $rows);
    }

    if ($d->has('hub_network_devices')) {
        $r = $d->row("SELECT COUNT(*) AS total, SUM(pf_state = 'connected') AS connected FROM hub_network_devices");
        $d->card('Network Devices', DsrBoard::int($r, 'total'), 'fa-wifi', 'bg-purple', 'hub-team', $r ? (int)$r['connected'] . ' connected' : '');
    }

    if ($d->has('asset_maintenance')) {
        $d->card('Maintenance in Progress', $d->count("SELECT COUNT(*) AS n FROM asset_maintenance WHERE status IN ('Pending', 'In Progress')"), 'fa-screwdriver-wrench', 'bg-amber', 'asset_maintenance');
        $rows = [];
        foreach ($d->rows("SELECT m.issue_title, m.status, m.maintenance_type, a.asset_code FROM asset_maintenance m LEFT JOIN assets a ON a.asset_id = m.asset_id
                 WHERE m.status IN ('Pending', 'In Progress') ORDER BY m.maintenance_id DESC") as $m) {
            $rows[] = dsr_item($m['issue_title'], 'asset_maintenance', [$m['asset_code'], $m['maintenance_type']], $m['status']);
        }
        $d->panel('it-maintenance', 'Asset Maintenance', 'fa-screwdriver-wrench', 'asset_maintenance', 'No assets in maintenance.', $rows);
    }
}

function dsr_participants(DsrBoard $d): void
{
    $total = (int)($d->shared['pwd']['total_count'] ?? 0);
    $pwd = (int)($d->shared['pwd']['pwd_count'] ?? 0);
    $d->card('Active Participants', $d->stat('total_participants'), 'fa-users', 'bg-green');
    $d->card('PWD Participants', $pwd, 'fa-wheelchair', 'bg-amber', '', $total > 0 ? round($pwd / $total * 100, 1) . '% of participants' : '');
}

function dsr_overdue_activities(DsrBoard $d): void
{
    if ($d->has('workplan_deliverables')) {
        $d->card('Overdue Activities', $d->count("SELECT COUNT(*) AS n FROM workplan_deliverables WHERE status NOT IN ('Completed', 'Cancelled') AND (status = 'Delayed' OR end_date < CURDATE())"),
            'fa-calendar-xmark', 'bg-red', 'portfolio', 'in workplans');
    }
}

function dsr_meal(DsrBoard $d): void
{
    $i = $d->shared['indicators'] ?? [];
    $d->card('Indicators', $d->stat('total_indicators'), 'fa-chart-line', 'bg-purple', 'indicators');
    $d->card('Targets Achieved', $i['achieved'] ?? null, 'fa-trophy', 'bg-green', 'indicators');
    $d->card('On Track', $i['on_track'] ?? null, 'fa-gauge', 'bg-blue', 'indicators', '50 to 99% of target');
    $d->card('Below Target', $i['below_target'] ?? null, 'fa-triangle-exclamation', 'bg-red', 'indicators', 'under 50% of target');
    dsr_participants($d);
    $d->card('Ongoing Projects', $d->stat('ongoing_projects'), 'fa-project-diagram', 'bg-primary', 'projects', 'of ' . $d->stat('total_projects'));
    $d->card('Active Programs', $d->stat('active_programs'), 'fa-sitemap', 'bg-primary', 'programs', 'of ' . $d->stat('total_programs'));
}

function dsr_executive(DsrBoard $d): void
{
    dsr_fin_cards($d);
    $d->card('Active Programs', $d->stat('active_programs'), 'fa-sitemap', 'bg-primary', 'programs', 'of ' . $d->stat('total_programs'));
    $d->card('Ongoing Projects', $d->stat('ongoing_projects'), 'fa-project-diagram', 'bg-blue', 'portfolio', 'of ' . $d->stat('total_projects'));
    dsr_participants($d);
    dsr_overdue_activities($d);
    $d->card('Indicators Below Target', $d->shared['indicators']['below_target'] ?? null, 'fa-triangle-exclamation', 'bg-purple', 'management-report', 'under 50% of target');
    $d->card('Events This Month', $d->stat('events_this_month'), 'fa-calendar', 'bg-amber');

    require_once __DIR__ . '/leave.php';
    $d->card('Staff', count(hr_employees($d->conn)), 'fa-people-group', 'bg-green', 'hr-directory',
        $d->has('hr_leave_requests', 'hr_leave_types') ? count(leave_on_leave($d->conn, date('Y-m-d'))) . ' on leave today' : '');
}

function dsr_programmes(DsrBoard $d): void
{
    $d->card('Active Programs', $d->stat('active_programs'), 'fa-sitemap', 'bg-primary', 'programs', 'of ' . $d->stat('total_programs'));
    $d->card('Ongoing Projects', $d->stat('ongoing_projects'), 'fa-project-diagram', 'bg-blue', 'portfolio', 'of ' . $d->stat('total_projects'));
    dsr_participants($d);
    $d->card('Indicators', $d->stat('total_indicators'), 'fa-chart-line', 'bg-purple');
    dsr_overdue_activities($d);
    $d->card('Applications in Review', $d->count("SELECT COUNT(*) AS n FROM applications WHERE status IN ('Submitted', 'Under Review')"), 'fa-file-lines', 'bg-green');
    $d->card('Events This Month', $d->stat('events_this_month'), 'fa-calendar', 'bg-amber');
}

function dsr_reviews(DsrBoard $d): void
{
    if (!$d->has('reviewer_assignments')) {
        return;
    }
    $r = $d->row("SELECT COUNT(*) AS total, SUM(COALESCE(status, 'Pending') NOT IN ('In Progress', 'Completed')) AS pending, SUM(status = 'In Progress') AS started, SUM(status = 'Completed') AS done
                    FROM reviewer_assignments WHERE reviewer_id = ?", 'i', [$d->uid]);
    $d->card('Applications Assigned to Me', DsrBoard::int($r, 'total'), 'fa-clipboard-list', 'bg-primary');
    $d->card('Reviews Not Started', DsrBoard::int($r, 'pending'), 'fa-hourglass-half', 'bg-amber');
    $d->card('Reviews in Progress', DsrBoard::int($r, 'started'), 'fa-pen-to-square', 'bg-blue');
    $d->card('Reviews Completed', DsrBoard::int($r, 'done'), 'fa-circle-check', 'bg-green');

    $rows = [];
    foreach ($d->rows("SELECT ra.application_id, ra.status, ra.assigned_at, a.startup_name, o.opportunity_title, rt.name AS review_type
             FROM reviewer_assignments ra JOIN applications a ON a.application_id = ra.application_id
             JOIN application_opportunities o ON o.opportunity_id = a.opportunity_id LEFT JOIN review_types rt ON rt.review_type_id = ra.review_type_id
            WHERE ra.reviewer_id = ? AND COALESCE(ra.status, 'Pending') <> 'Completed' ORDER BY ra.assigned_at", 'i', [$d->uid]) as $a) {
        $rows[] = dsr_item($a['startup_name'], 'review-applicant?id=' . (int)$a['application_id'],
            [$a['opportunity_title'], $a['review_type'], 'Assigned ' . dsr_date($a['assigned_at'])], $a['status'] ?: 'Pending');
    }
    $d->panel('my-reviews', 'Applications to Review', 'fa-clipboard-list', '', 'No applications waiting for your review.', $rows);
}

function dsr_personal(DsrBoard $d): void
{
    $uid = $d->uid;
    if (($t = $d->shared['tasks'] ?? null) !== null) {
        $d->card('Tasks Today', count($t['open']), 'fa-list-check', 'bg-primary', 'my-tasks?view=today', count($t['done']) . ' done');
        $d->card('Overdue Tasks', (int)$t['overdue_total'], 'fa-triangle-exclamation', 'bg-red', 'my-tasks?view=overdue');
    }

    $r = $d->row("SELECT COUNT(*) AS n, AVG(overall_achievement) AS avg_done FROM kpis WHERE user_id = ? AND fiscal_year = YEAR(CURDATE()) AND status <> 'Rejected'", 'i', [$uid]);
    $d->card('My KPIs', DsrBoard::int($r, 'n'), 'fa-bullseye', 'bg-purple', 'my-kpis', $r && $r['avg_done'] !== null ? round((float)$r['avg_done'], 1) . '% average achievement' : '');
    $rows = [];
    foreach ($d->rows('SELECT kpi_title, status, overall_achievement FROM kpis WHERE user_id = ? AND fiscal_year = YEAR(CURDATE()) ORDER BY kpi_id DESC', 'i', [$uid]) as $k) {
        $rows[] = dsr_item($k['kpi_title'], 'my-kpis', [$k['overall_achievement'] !== null ? round((float)$k['overall_achievement'], 1) . '% achieved' : 'No progress recorded'],
            $k['status'], ['Approved' => 'badge-approved', 'Completed' => 'badge-approved', 'Rejected' => 'badge-rejected'][$k['status']] ?? 'badge-pending');
    }
    $d->panel('my-kpis', 'My KPIs', 'fa-bullseye', 'my-kpis', 'You have no KPIs for this year.', $rows);

    if ($d->has('hr_leave_requests', 'hr_leave_types', 'hr_leave_adjustments')) {
        require_once __DIR__ . '/leave.php';
        if (leave_no_leave_reason($d->conn, $uid) === null) {
            $balances = leave_balances($d->conn, (int)date('Y'), [$uid])[$uid] ?? [];
            foreach (leave_types($d->conn) as $type) {
                if (stripos((string)$type['name'], 'annual') !== false && isset($balances[(int)$type['type_id']])) {
                    $d->card('Annual Leave Left', leave_fmt_days($balances[(int)$type['type_id']]['remaining']), 'fa-umbrella-beach', 'bg-green', 'leave');
                    break;
                }
            }
        }
    }

    if ($d->has('staff_appointments', 'staff_appointment_participants')) {
        $appointments = $d->rows("SELECT a.title, a.start_at, a.location, me.response FROM staff_appointments a
            JOIN staff_appointment_participants me ON me.appointment_id = a.appointment_id AND me.user_id = ?
            WHERE a.status IN ('Pending', 'Accepted') AND me.response <> 'Declined' AND a.start_at >= ? AND a.start_at < ? ORDER BY a.start_at",
            'iss', [$uid, date('Y-m-d H:i:s'), date('Y-m-d H:i:s', strtotime('+7 days'))]);
        $rows = [];
        foreach ($appointments as $a) {
            $rows[] = dsr_item($a['title'], 'appointments', [date('D j M, H:i', strtotime((string)$a['start_at'])), $a['location']],
                $a['response'], $a['response'] === 'Accepted' ? 'badge-approved' : 'badge-pending');
        }
        $d->card('Appointments, Next 7 Days', count($appointments), 'fa-calendar-check', 'bg-blue', 'appointments');
        $d->panel('my-appointments', 'My Appointments, Next 7 Days', 'fa-calendar-check', 'appointments', 'No appointments in the next 7 days.', $rows);
    }

    if ($d->has('fin_refunds')) {
        $d->card('My Refunds in Progress', $d->count("SELECT COUNT(*) AS n FROM fin_refunds WHERE requester_id = ? AND status IN ('In Review', 'Returned', 'Authorized', 'Part Paid')", 'i', [$uid]), 'fa-hand-holding-dollar', 'bg-blue', 'staff-refunds');
    }
    if ($d->has('requisitions')) {
        $d->card('My Petty Cash in Progress', $d->count("SELECT COUNT(*) AS n FROM requisitions WHERE requester_id = ? AND status IN ('Pending Review', 'Pending Approval')", 'i', [$uid]),
            'fa-receipt', 'bg-amber', 'requisitions?view=mine');
    }
    $d->card('Events This Month', $d->stat('events_this_month'), 'fa-calendar', 'bg-amber');
}

/**
 * @param list<string> $areas from dsr_areas()
 * @param array $shared figures dashboard.php already has: stats, pwd, indicators, tasks
 * @return array{cards:list<array>,panels:list<array>}
 */
function dsr_build(mysqli $conn, int $uid, array $areas, array $shared): array
{
    $board = new DsrBoard($conn, $uid, $shared);
    $builders = [
        'finance' => 'dsr_finance', 'hr' => 'dsr_hr', 'procurement' => 'dsr_procurement', 'operations' => 'dsr_operations', 'it' => 'dsr_it',
        'meal' => 'dsr_meal', 'executive' => 'dsr_executive', 'programmes' => 'dsr_programmes', 'reviews' => 'dsr_reviews', 'personal' => 'dsr_personal',
    ];

    // One area failing must not take the others with it.
    $run = static function (string $area) use ($builders, $board): void {
        try {
            $builders[$area]($board);
        } catch (Throwable $e) {
            error_log('[dashboard-roles] ' . $area . ': ' . $e->getMessage());
        }
    };
    foreach ($areas as $area) {
        $run($area);
    }
    if (!$board->cards) {
        $run('personal');
    }

    return ['cards' => array_values($board->cards), 'panels' => array_values($board->panels)];
}
