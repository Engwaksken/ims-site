<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Budget vs actual (BvA): budget codes and figures
|--------------------------------------------------------------------------
| Budget code: PREFIX-CATEGORY-Yn-NNN, e.g. YSA-A-Y1-001 (YSAU, personnel,
| project year 1, first line in that category).
|
|   Current budget   = original budget + budget revisions
|   YTD expenses     = items of approved payment vouchers that quote the
|                      budget code + expenses recorded by hand
|   LPOs             = purchase orders charged to the line, not yet paid
|   Concept notes    = approved concept notes of the activity, not yet spent
|   Revised actuals  = YTD expenses + LPOs + concept notes
|   YTD variance %   = revised actuals / current budget x 100
|   Remaining budget = current budget - revised actuals
|
| A commitment goes down as it turns into expenditure, so nothing is counted
| twice: an expense that quotes an LPO number or concept note reference reduces
| that commitment, and an LPO raised under a concept note reduces the note.
| Closing a commitment releases whatever was not spent.
|
| Every page takes its figures from bva_compute(), so they always agree.
*/

require_once __DIR__ . '/currency.php';

const BVA_CODE_PATTERN = '/^[A-Z][A-Z0-9]{1,11}-[A-Z]-Y[1-9][0-9]?-[0-9]{3,4}$/';
const BVA_CURRENCIES = ['UGX', 'USD', 'EUR', 'GBP', 'KES', 'TZS', 'RWF', 'ETB', 'CAD', 'AUD'];
const BVA_FINANCE_ROLES = ['Administrator', 'Finance', 'Accountant'];

/*
|--------------------------------------------------------------------------
| Access
|--------------------------------------------------------------------------
*/
function bva_can_view(): bool
{
    return ims_allowed('budgets.view_bva', ['Administrator', 'Finance', 'Accountant', 'Executive Director'], 'View budget vs actual of projects and programs');
}

function bva_can_manage(): bool
{
    return ims_allowed('budgets.manage_bva', BVA_FINANCE_ROLES, 'Record budget revisions and expenses, link LPOs and close commitments');
}

/*
|--------------------------------------------------------------------------
| Schema (also in database/migrations/2026_12_24_budget_vs_actual.sql)
|--------------------------------------------------------------------------
*/
/** Adds missing tables and columns. Call it before a transaction: DDL commits. */
function bva_ensure_schema(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        $columns = static function (string $table) use ($conn): ?array {
            $res = $conn->query("SHOW COLUMNS FROM `$table`");
            return $res ? array_map(static fn(array $c): string => strtolower((string)$c['Field']), $res->fetch_all(MYSQLI_ASSOC)) : null;
        };
        $lines = $columns('project_program_budget_lines');
        if ($lines === null) {
            return $ready = false;
        }
        if (!in_array('budget_code', $lines, true)
            && !$conn->query('ALTER TABLE project_program_budget_lines ADD COLUMN budget_code VARCHAR(40) NULL AFTER entity_id, ADD UNIQUE KEY uq_budget_code (budget_code)')) {
            throw new RuntimeException(ims_db_error($conn->error));
        }
        // Purchasing may not be installed: the LPO column is then simply 0.
        $requests = $columns('procurement_requests');
        if ($requests !== null) {
            foreach (['budget_line_id', 'concept_request_id'] as $col) {
                if (!in_array($col, $requests, true) && !$conn->query("ALTER TABLE procurement_requests ADD COLUMN $col BIGINT UNSIGNED NULL")) {
                    throw new RuntimeException(ims_db_error($conn->error));
                }
            }
        }
        $end = ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        foreach ([
            "CREATE TABLE IF NOT EXISTS budget_categories (
                letter CHAR(1) NOT NULL PRIMARY KEY, category_name VARCHAR(100) NOT NULL $end",
            "CREATE TABLE IF NOT EXISTS budget_line_revisions (
                revision_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, budget_line_id BIGINT UNSIGNED NOT NULL,
                amount DECIMAL(15,2) NOT NULL, revised_on DATE NOT NULL, reason VARCHAR(500) NOT NULL,
                other_line_id BIGINT UNSIGNED NULL, created_by INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_revision_line (budget_line_id) $end",
            "CREATE TABLE IF NOT EXISTS budget_line_expenses (
                expense_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, budget_line_id BIGINT UNSIGNED NOT NULL,
                amount DECIMAL(15,2) NOT NULL, posted_on DATE NOT NULL, description VARCHAR(500) NOT NULL,
                reference VARCHAR(100) NULL, commitment VARCHAR(60) NULL, created_by INT NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_expense_line (budget_line_id) $end",
            "CREATE TABLE IF NOT EXISTS budget_commitment_closures (
                kind VARCHAR(10) NOT NULL, ref_id BIGINT UNSIGNED NOT NULL, closed_on DATE NOT NULL, closed_by INT NOT NULL,
                PRIMARY KEY (kind, ref_id) $end",
        ] as $sql) {
            if (!$conn->query($sql)) {
                throw new RuntimeException(ims_db_error($conn->error));
            }
        }
        // The two categories Finance has defined; the rest are added on the page.
        $count = $conn->query('SELECT COUNT(*) FROM budget_categories')?->fetch_row();
        if ((int)($count[0] ?? 0) === 0) {
            $conn->query("INSERT IGNORE INTO budget_categories (letter, category_name) VALUES ('A', 'Personnel'), ('C', 'Event Costs')");
        }
        return $ready = true;
    } catch (Throwable $e) {
        error_log('[budget-lines] schema: ' . $e->getMessage());
        return $ready = false;
    }
}

/** SQL for a line's current budget (table alias $b); the original amount if the schema is not ready. */
function bva_current_sql(mysqli $conn, string $b = 'b'): string
{
    return bva_ensure_schema($conn)
        ? "($b.allocated_amount + COALESCE((SELECT SUM(rev.amount) FROM budget_line_revisions rev WHERE rev.budget_line_id = $b.budget_line_id), 0))"
        : "$b.allocated_amount";
}

/*
|--------------------------------------------------------------------------
| Codes and categories
|--------------------------------------------------------------------------
*/
/** @return array<string,string> letter => name */
function bva_categories(mysqli $conn): array
{
    $res = $conn->query('SELECT letter, category_name FROM budget_categories ORDER BY letter');
    return $res ? array_column($res->fetch_all(MYSQLI_ASSOC), 'category_name', 'letter') : [];
}

function bva_clean_code(string $code): string
{
    return strtoupper((string)preg_replace('/\s+/', '', $code));
}

/** "YSA-A-Y1-001" => ['YSA', 'A', 1, 1]; null when it is not a budget code. */
function bva_code_parts(string $code): ?array
{
    if (!preg_match(BVA_CODE_PATTERN, $code)) {
        return null;
    }
    [$prefix, $letter, $year, $number] = explode('-', $code);
    return [$prefix, $letter, (int)substr($year, 1), (int)$number];
}

/** The next unused code for this prefix, category and project year. */
function bva_next_code(mysqli $conn, string $prefix, string $letter, int $projectYear): string
{
    $start = "$prefix-$letter-Y$projectYear-";
    $stmt = $conn->prepare('SELECT COALESCE(MAX(CAST(SUBSTRING(budget_code, ?) AS UNSIGNED)), 0) FROM project_program_budget_lines WHERE LEFT(budget_code, ?) = ?');
    $length = strlen($start);
    $from = $length + 1;
    $stmt->bind_param('iis', $from, $length, $start);
    $stmt->execute();
    $last = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
    $stmt->close();
    return $start . str_pad((string)($last + 1), 3, '0', STR_PAD_LEFT);
}

/*
|--------------------------------------------------------------------------
| Figures
|--------------------------------------------------------------------------
*/
/** UGX <-> USD at the voucher's own rate when it has one, else the System Settings rate. */
function bva_voucher_amount(float $amount, array $voucher, string $to, float $rate): ?float
{
    $own = (float)($voucher['exchange_rate'] ?? 0);
    // "Exchange rate" is free text on the form: only a figure that can be UGX per USD is used.
    return ims_convert_amount($amount, (string)$voucher['currency'], $to, $own >= 500 && $own <= 20000 ? $own : $rate);
}

/**
 * Every budget line with its BvA figures up to and including $asOf (Y-m-d).
 *
 * lines[id]: the table row + original, revisions, current, ytd, lpos, concepts,
 *            revised, variance (null without a budget), remaining, and entries
 *            (what makes up the figures).
 * notes / orders: commitments by id, with line_id, amount, paid, open, closed.
 * warnings: things left out of the figures, for Finance to correct.
 *
 * @return array{lines:array<int,array>,notes:array<int,array>,orders:array<int,array>,warnings:list<string>}
 */
function bva_compute(mysqli $conn, ?string $asOf = null): array
{
    $asOf ??= date('Y-m-d');
    $rate = ims_usd_ugx_rate($conn);
    $out = ['lines' => [], 'notes' => [], 'orders' => [], 'warnings' => []];
    if (!bva_ensure_schema($conn)) {
        $out['warnings'][] = 'The budget tables are not set up. Ask an administrator to run the budget vs actual migration.';
        return $out;
    }
    // A figure that cannot be read must not look like a real 0.
    $rows = static function (string $sql) use ($conn): array {
        $res = $conn->query($sql);
        if (!$res) {
            throw new RuntimeException('Budget figures could not be read: ' . ims_db_error($conn->error));
        }
        return $res->fetch_all(MYSQLI_ASSOC);
    };
    $exists = static fn(string $table): bool => (bool)$conn->query("SHOW TABLES LIKE '$table'")?->fetch_row();
    $key = static fn(mixed $text): string => mb_strtoupper(trim((string)$text), 'UTF-8');

    // Lines
    $byCode = $byActivity = [];
    foreach ($rows("SELECT b.*, CASE WHEN b.entity_type = 'Project' THEN p.project_code ELSE pr.program_code END AS entity_code,
                CASE WHEN b.entity_type = 'Project' THEN p.project_name ELSE pr.program_name END AS entity_name
            FROM project_program_budget_lines b
            LEFT JOIN projects p ON b.entity_type = 'Project' AND p.project_id = b.entity_id
            LEFT JOIN programs pr ON b.entity_type = 'Program' AND pr.id = b.entity_id
            ORDER BY b.entity_type, entity_name, b.entity_id, (b.budget_code IS NULL), b.budget_code, b.fiscal_year, b.activity_name") as $line) {
        $id = (int)$line['budget_line_id'];
        $line['currency'] = strtoupper((string)$line['currency']);
        $out['lines'][$id] = $line + ['original' => (float)$line['allocated_amount'], 'revisions' => 0.0, 'ytd' => 0.0, 'lpos' => 0.0, 'concepts' => 0.0,
            'entries' => ['revisions' => [], 'expenses' => []]];
        if ((string)$line['budget_code'] !== '') {
            $byCode[$key($line['budget_code'])] = $id;
        }
        $byActivity[$line['entity_type'] . '|' . $line['entity_id'] . '|' . $line['fiscal_year'] . '|' . $key($line['activity_name'])] = $id;
    }

    $day = $conn->real_escape_string($asOf);
    foreach ($rows("SELECT r.*, u.full_name FROM budget_line_revisions r LEFT JOIN users u ON u.user_id = r.created_by
            WHERE r.revised_on <= '$day' ORDER BY r.revised_on, r.revision_id") as $r) {
        if (isset($out['lines'][$id = (int)$r['budget_line_id']])) {
            $out['lines'][$id]['revisions'] += (float)$r['amount'];
            $out['lines'][$id]['entries']['revisions'][] = $r;
        }
    }

    $closed = [];
    foreach ($rows("SELECT kind, ref_id FROM budget_commitment_closures WHERE closed_on <= '$day'") as $c) {
        $closed[$c['kind'] . $c['ref_id']] = true;
    }

    // Commitments: concept notes, then the LPOs (some of them raised under a note).
    // One approved after $asOf ('later') is kept, because an earlier expense may quote it, but has nothing open yet.
    $byReference = [];
    if ($exists('activity_event_requests')) {
        foreach ($rows("SELECT r.request_id, r.reference_code, r.title, r.entity_type, r.entity_id, r.activity_name, YEAR(r.start_date) AS note_year,
                    r.requested_amount, r.currency, r.created_by,
                    DATE(COALESCE((SELECT MAX(v.reviewed_at) FROM activity_event_request_reviews v WHERE v.request_id = r.request_id AND v.action = 'Approved'), r.updated_at)) AS approved_on
                FROM activity_event_requests r WHERE r.status = 'Approved' ORDER BY approved_on, r.request_id") as $n) {
            $lineId = $byActivity[$n['entity_type'] . '|' . $n['entity_id'] . '|' . $n['note_year'] . '|' . $key($n['activity_name'])] ?? 0;
            if (!$lineId) {
                continue;   // no budget line for this activity and year
            }
            $amount = ims_convert_amount((float)$n['requested_amount'], (string)$n['currency'], $out['lines'][$lineId]['currency'], $rate);
            if ($amount === null) {
                $out['warnings'][] = 'Concept note ' . $n['reference_code'] . ' is in ' . $n['currency'] . ' and cannot be converted to ' . $out['lines'][$lineId]['currency'] . '.';
                continue;
            }
            $nid = (int)$n['request_id'];
            $out['notes'][$nid] = ['id' => $nid, 'kind' => 'Concept', 'reference' => (string)$n['reference_code'], 'title' => (string)$n['title'], 'date' => $n['approved_on'],
                'created_by' => (int)$n['created_by'], 'line_id' => $lineId, 'amount' => $amount, 'paid' => 0.0, 'ordered' => 0.0, 'closed' => isset($closed['Concept' . $nid]), 'later' => (string)$n['approved_on'] > $asOf, 'open' => 0.0];
            $byReference[$key($n['reference_code'])] = ['notes', $nid];
        }
    }
    if ($exists('purchase_orders') && $exists('procurement_requests')) {
        foreach ($rows("SELECT po.*, q.title AS request_title, q.budget_line_id AS charge_line, q.concept_request_id AS charge_note, q.approved_at AS request_approved_at
                FROM purchase_orders po JOIN procurement_requests q ON q.procurement_id = po.procurement_id
                WHERE po.status NOT IN ('Draft', 'Rejected', 'Cancelled') AND (q.budget_line_id IS NOT NULL OR q.concept_request_id IS NOT NULL) ORDER BY po.po_id") as $o) {
            $orderedOn = substr((string)($o['created_at'] ?? $o['order_date'] ?? $o['request_approved_at'] ?? ''), 0, 10);
            $noteId = isset($out['notes'][(int)$o['charge_note']]) ? (int)$o['charge_note'] : 0;
            $lineId = $noteId ? $out['notes'][$noteId]['line_id'] : (int)$o['charge_line'];
            if (!isset($out['lines'][$lineId])) {
                continue;
            }
            // Purchasing works in UGX throughout.
            $amount = ims_convert_amount((float)$o['total_amount'], 'UGX', $out['lines'][$lineId]['currency'], $rate);
            if ($amount === null) {
                $out['warnings'][] = 'LPO ' . $o['po_number'] . ' is in UGX and cannot be converted to ' . $out['lines'][$lineId]['currency'] . '.';
                continue;
            }
            $oid = (int)$o['po_id'];
            $out['orders'][$oid] = ['id' => $oid, 'kind' => 'LPO', 'reference' => (string)$o['po_number'], 'title' => (string)$o['request_title'], 'date' => $orderedOn,
                'line_id' => $lineId, 'note_id' => $noteId, 'amount' => $amount, 'paid' => 0.0, 'closed' => isset($closed['LPO' . $oid]), 'later' => $orderedOn > $asOf, 'open' => 0.0];
            $byReference[$key($o['po_number'])] = ['orders', $oid];
        }
    }

    // Expenses. $convert turns the amount into a given line's currency (null = cannot).
    $post = static function (array $entry, int $lineId, string $commitment, callable $convert) use (&$out, $byReference, $key): void {
        $target = $byReference[$key($commitment)] ?? null;
        $committed = $target ? $out[$target[0]][$target[1]] : null;
        if (!$committed && trim($commitment) !== '') {
            $out['warnings'][] = $entry['reference'] . ' quotes "' . $commitment . '", which is not an approved LPO or concept note on a budget line.';
        }
        $lineId = $lineId ?: (int)($committed['line_id'] ?? 0);
        if (!$lineId) {
            return;
        }
        $amount = $convert($out['lines'][$lineId]['currency']);
        if ($amount === null) {
            $out['warnings'][] = $entry['reference'] . ' cannot be converted to ' . $out['lines'][$lineId]['currency'] . ', so it is not in the YTD expenses.';
            return;
        }
        $out['lines'][$lineId]['ytd'] += $amount;
        $out['lines'][$lineId]['entries']['expenses'][] = $entry + ['amount' => $amount, 'commitment' => $commitment];
        if ($committed) {
            $out[$target[0]][$target[1]]['paid'] += $convert($out['lines'][$committed['line_id']]['currency']) ?? 0.0;
        }
    };

    // Staff refunds count when they are paid. A voucher or expense for the same refund would count it twice.
    $refunds = [];
    if ($exists('fin_refund_payments') && $exists('fin_refunds')) {
        foreach ($rows("SELECT p.payment_id, p.kind, p.amount, p.paid_on, r.ref_no, r.currency, r.budget_line_id FROM fin_refund_payments p JOIN fin_refunds r ON r.refund_id = p.refund_id
                WHERE r.budget_line_id IS NOT NULL AND p.paid_on <= '$day' ORDER BY p.paid_on, p.payment_id") as $p) {
            if (isset($out['lines'][(int)$p['budget_line_id']])) {
                $refunds[strtoupper($p['ref_no'])] = true;
                $post(['source' => 'Refund', 'id' => (int)$p['payment_id'], 'date' => $p['paid_on'], 'reference' => (string)$p['ref_no'], 'description' => $p['kind'] === 'reversal' ? 'Staff refund, payment reversed' : 'Staff refund'],
                    (int)$p['budget_line_id'], '', static fn(string $to): ?float => ims_convert_amount((float)$p['amount'], (string)$p['currency'], $to, $rate));
            }
        }
    }
    $twice = static function (string $text, string $where) use ($refunds, &$out): void {
        if (preg_match('/RFD-\d{4}-\d+/i', $text, $m) && isset($refunds[strtoupper($m[0])])) {
            $out['warnings'][] = "$where names " . strtoupper($m[0]) . ', a staff refund that is already counted. Check that it is not counted twice.';
        }
    };

    if ($exists('payment_vouchers')) {
        require_once __DIR__ . '/voucher-approval.php';
        if (pva_ensure_schema($conn)) {
            foreach ($rows("SELECT id, voucher_no, voucher_date, supplier, currency, exchange_rate, items_json FROM payment_vouchers
                    WHERE approval_status = 'Approved' AND voucher_date <= '$day' ORDER BY voucher_date, id") as $v) {
                foreach ((array)json_decode((string)$v['items_json'], true) as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $code = $key(bva_clean_code((string)($item['budget_line'] ?? '')));
                    if ($code !== '' && !isset($byCode[$code]) && preg_match(BVA_CODE_PATTERN, $code)) {
                        $out['warnings'][] = 'Voucher ' . $v['voucher_no'] . ' quotes budget code ' . $code . ', which does not exist.';
                    }
                    $twice(($item['item'] ?? '') . ' ' . ($item['commitment'] ?? ''), 'Voucher ' . $v['voucher_no']);
                    $amount = (float)($item['total_price'] ?? 0);
                    $post(['source' => 'Voucher', 'id' => (int)$v['id'], 'date' => $v['voucher_date'], 'reference' => 'Voucher ' . $v['voucher_no'],
                        'description' => trim($v['supplier'] . ': ' . ($item['item'] ?? ''), ': ')],
                        $byCode[$code] ?? 0, (string)($item['commitment'] ?? ''),
                        static fn(string $to): ?float => bva_voucher_amount($amount, $v, $to, $rate));
                }
            }
        }
    }
    foreach ($rows("SELECT * FROM budget_line_expenses WHERE posted_on <= '$day' ORDER BY posted_on, expense_id") as $x) {
        $lineId = (int)$x['budget_line_id'];
        if (isset($out['lines'][$lineId])) {
            $from = $out['lines'][$lineId]['currency'];
            $twice($x['reference'] . ' ' . $x['description'] . ' ' . $x['commitment'], 'A recorded expense');
            $post(['source' => 'Recorded', 'id' => (int)$x['expense_id'], 'date' => $x['posted_on'], 'reference' => (string)($x['reference'] ?: 'Expense ' . $x['expense_id']),
                'description' => (string)$x['description']], $lineId, (string)$x['commitment'],
                static fn(string $to): ?float => ims_convert_amount((float)$x['amount'], $from, $to, $rate));
        }
    }

    // What is still open on each commitment
    foreach ($out['orders'] as &$o) {
        $o['open'] = $o['closed'] || $o['later'] ? 0.0 : max(0.0, $o['amount'] - $o['paid']);
        $out['lines'][$o['line_id']]['lpos'] += $o['open'];
        if ($o['note_id']) {
            $out['notes'][$o['note_id']]['ordered'] += $o['paid'] + $o['open'];
        }
    }
    unset($o);
    foreach ($out['notes'] as &$n) {
        $n['open'] = $n['closed'] || $n['later'] ? 0.0 : max(0.0, $n['amount'] - $n['paid'] - $n['ordered']);
        $out['lines'][$n['line_id']]['concepts'] += $n['open'];
    }
    unset($n);

    foreach ($out['lines'] as &$line) {
        $line = array_merge($line, bva_figures($line));
    }
    unset($line);
    $out['warnings'] = array_values(array_unique($out['warnings']));
    return $out;
}

/** The calculated columns, from original, revisions, ytd, lpos and concepts. */
function bva_figures(array $f): array
{
    $current = round($f['original'] + $f['revisions'], 2);
    $revised = round($f['ytd'] + $f['lpos'] + $f['concepts'], 2);
    return ['current' => $current, 'revised' => $revised, 'variance' => $current > 0 ? $revised / $current * 100 : null, 'remaining' => round($current - $revised, 2)];
}

/** Column totals of lines that share one currency. */
function bva_total(array $lines): array
{
    $sum = [];
    foreach (['original', 'revisions', 'ytd', 'lpos', 'concepts'] as $col) {
        $sum[$col] = (float)array_sum(array_column($lines, $col));
    }
    return $sum + bva_figures($sum);
}

/*
|--------------------------------------------------------------------------
| Choices for other forms (payment vouchers, purchase requests)
|--------------------------------------------------------------------------
*/
/** @return list<array{value:string,label:string}> budget codes with their description */
function bva_code_options(mysqli $conn): array
{
    if (!bva_ensure_schema($conn)) {
        return [];
    }
    $res = $conn->query("SELECT budget_code AS value, CONCAT(activity_name, ' (', fiscal_year, ')') AS label FROM project_program_budget_lines WHERE budget_code IS NOT NULL ORDER BY budget_code");
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

/** @return list<array{value:string,label:string}> LPOs and concept notes with an unpaid balance */
function bva_open_commitments(mysqli $conn): array
{
    try {
        $data = bva_compute($conn);
    } catch (Throwable $e) {
        error_log('[budget-lines] ' . $e->getMessage());
        return [];
    }
    $list = [];
    foreach (array_merge($data['orders'], $data['notes']) as $c) {
        if ($c['open'] > 0) {
            $line = $data['lines'][$c['line_id']];
            $list[] = ['value' => $c['reference'], 'label' => ($c['kind'] === 'LPO' ? 'LPO: ' : 'Concept note: ') . $c['title'] . ', ' . $line['currency'] . ' ' . number_format($c['open'], 2) . ' open'];
        }
    }
    return $list;
}

/**
 * Validates "line:12" / "note:34" from a "Charge to" list.
 * @return array{0:?int,1:?int}|null [budget_line_id, concept_request_id], null when it does not exist
 */
function bva_parse_charge(mysqli $conn, string $value): ?array
{
    if ($value === '') {
        return [null, null];
    }
    if (!preg_match('/^(line|note):(\d+)$/', $value, $m)) {
        return null;
    }
    $id = (int)$m[2];
    $found = $conn->query($m[1] === 'line'
        ? "SELECT 1 FROM project_program_budget_lines WHERE budget_line_id = $id"
        : "SELECT 1 FROM activity_event_requests WHERE request_id = $id AND status = 'Approved'");
    if (!$found || !$found->fetch_row()) {
        return null;
    }
    return $m[1] === 'line' ? [$id, null] : [null, $id];
}
