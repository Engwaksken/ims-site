<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Budget vs actual (BvA), per project / program
|--------------------------------------------------------------------------
|   budget-vs-actual                      every budget line, one table per project/program
|   budget-vs-actual?entity=Project-3     one project; &year= fiscal year; &date= report date
|   budget-vs-actual?...&export=xlsx|pdf  the same table as a file
|   budget-vs-actual?line=12              what makes up one line, and its actions
|
| Definitions and calculations: includes/budget-lines.php. Budget lines are
| added and edited on manage-project-program-budgets.
*/

ob_start();
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/budget-lines.php';
require_once __DIR__ . '/includes/finance-approvals.php';
check_login();

if (!bva_can_view()) {
    http_response_code(403);
    exit('You do not have access to budget vs actual.');
}
$canManage = bva_can_manage();
$uid = (int)($_SESSION['user_id'] ?? 0);
$e = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$isDate = static fn(string $v): bool => ($d = DateTimeImmutable::createFromFormat('!Y-m-d', $v)) !== false && $d->format('Y-m-d') === $v;
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
if (!bva_ensure_schema($conn)) {
    http_response_code(500);
    exit('Budget vs actual is not set up. Ask an administrator to run database/migrations/2026_12_24_budget_vs_actual.sql.');
}

/*
|--------------------------------------------------------------------------
| Actions
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(419);
        exit('Your session expired. Go back, refresh the page and try again.');
    }
    if (!$canManage) {
        http_response_code(403);
        exit('Only Finance can change budget figures.');
    }
    $lineId = (int)($_POST['line_id'] ?? 0);
    $today = date('Y-m-d');
    $money = static function (string $name): float {
        $value = str_replace([',', ' '], '', (string)($_POST[$name] ?? ''));
        if (!is_numeric($value) || abs((float)$value) < 0.01 || abs((float)$value) > 9999999999999) {
            throw new InvalidArgumentException('Enter an amount other than zero.');
        }
        return round((float)$value, 2);
    };
    $date = static function (string $name) use ($isDate, $today): string {
        $value = (string)($_POST[$name] ?? '');
        if (!$isDate($value) || $value > $today) {
            throw new InvalidArgumentException('Choose a date that is not in the future.');
        }
        return $value;
    };
    $text = static fn(string $name, int $max): string => mb_substr(trim((string)($_POST[$name] ?? '')), 0, $max);
    $run = static function (string $sql, string $types, mixed ...$values) use ($conn): int {
        $stmt = $conn->prepare($sql);
        if (!$stmt || !$stmt->bind_param($types, ...$values) || !$stmt->execute()) {
            throw new RuntimeException(ims_db_error($conn->error) ?: 'statement failed');
        }
        $changed = $stmt->affected_rows;
        $stmt->close();
        return $changed;
    };

    $inTransaction = false;
    try {
        switch ((string)($_POST['action'] ?? '')) {
            case 'revise':
                $amount = $money('amount');
                $on = $date('revised_on');
                $reason = $text('reason', 500);
                $other = (int)($_POST['other_line_id'] ?? 0);
                if ($reason === '') {
                    throw new InvalidArgumentException('Give the reason for the revision.');
                }
                if ($other === $lineId) {
                    throw new InvalidArgumentException('Choose a different budget line to move the money to or from.');
                }
                $conn->begin_transaction();
                $inTransaction = true;
                // Lock the lines, so two revisions cannot both use the same balance.
                $conn->query("SELECT budget_line_id FROM project_program_budget_lines WHERE budget_line_id IN ($lineId, $other) ORDER BY budget_line_id FOR UPDATE");
                $lines = bva_compute($conn)['lines'];
                $line = $lines[$lineId] ?? null;
                if (!$line || ($other && !isset($lines[$other]))) {
                    throw new InvalidArgumentException('That budget line no longer exists.');
                }
                $to = $other ? $lines[$other] : null;
                if ($to && ($to['entity_type'] !== $line['entity_type'] || (int)$to['entity_id'] !== (int)$line['entity_id'] || $to['currency'] !== $line['currency'])) {
                    throw new InvalidArgumentException('Money can only move between lines of the same project or program and currency.');
                }
                $giver = $amount < 0 ? $line : $to;
                if ($giver && $giver['remaining'] < abs($amount)) {
                    throw new InvalidArgumentException(($giver['budget_code'] ?: $giver['activity_name']) . ' has only ' . $giver['currency'] . ' ' . number_format($giver['remaining'], 2) . ' remaining, so it cannot give up ' . number_format(abs($amount), 2) . '.');
                }
                $sql = 'INSERT INTO budget_line_revisions (budget_line_id, amount, revised_on, reason, other_line_id, created_by) VALUES (?, ?, ?, ?, NULLIF(?, 0), ?)';
                $run($sql, 'idssii', $lineId, $amount, $on, $reason, $other, $uid);
                if ($other) {
                    $run($sql, 'idssii', $other, -$amount, $on, $reason, $lineId, $uid);
                }
                $conn->commit();
                $inTransaction = false;
                log_action($uid, 'Revise Budget Line', 'budget_line_revisions', $lineId, $line['currency'] . ' ' . $amount . ($other ? ' with line ' . $other : '') . ': ' . $reason);
                $_SESSION['success'] = 'Budget revision recorded.';
                break;

            case 'expense':
                $amount = $money('amount');
                $on = $date('posted_on');
                $description = $text('description', 500);
                if ($description === '') {
                    throw new InvalidArgumentException('Describe the expense.');
                }
                $reference = $text('reference', 100);
                $commitment = $text('commitment', 60);
                $data = bva_compute($conn);
                if (!isset($data['lines'][$lineId])) {
                    throw new InvalidArgumentException('That budget line no longer exists.');
                }
                if ($commitment !== '') {
                    $known = array_map('mb_strtoupper', array_column(array_merge($data['orders'], $data['notes']), 'reference'));
                    if (!in_array(mb_strtoupper($commitment), $known, true)) {
                        throw new InvalidArgumentException('"' . $commitment . '" is not an approved LPO or concept note on a budget line. Pick one from the list or leave it empty.');
                    }
                }
                $run("INSERT INTO budget_line_expenses (budget_line_id, amount, posted_on, description, reference, commitment, created_by) VALUES (?, ?, ?, ?, NULLIF(?, ''), NULLIF(?, ''), ?)",
                    'idssssi', $lineId, $amount, $on, $description, $reference, $commitment, $uid);
                log_action($uid, 'Record Budget Expense', 'budget_line_expenses', $lineId, $amount . ': ' . $description);
                $_SESSION['success'] = 'Expense recorded.';
                break;

            case 'close':
            case 'reopen':
                $kind = (string)($_POST['kind'] ?? '');
                $ref = (int)($_POST['ref_id'] ?? 0);
                if (!in_array($kind, ['LPO', 'Concept'], true) || $ref <= 0) {
                    throw new InvalidArgumentException('Unknown commitment.');
                }
                if ($_POST['action'] === 'close') {
                    $run('INSERT IGNORE INTO budget_commitment_closures (kind, ref_id, closed_on, closed_by) VALUES (?, ?, ?, ?)', 'sisi', $kind, $ref, $today, $uid);
                    $_SESSION['success'] = 'Commitment closed. Its unspent balance is back in the remaining budget.';
                } else {
                    $run('DELETE FROM budget_commitment_closures WHERE kind = ? AND ref_id = ?', 'si', $kind, $ref);
                    $_SESSION['success'] = 'Commitment reopened.';
                }
                log_action($uid, ucfirst((string)$_POST['action']) . ' Budget Commitment', 'budget_commitment_closures', $ref, $kind);
                break;

            case 'charge':
                $charge = bva_parse_charge($conn, (string)($_POST['charge_to'] ?? ''));
                $poId = (int)($_POST['po_id'] ?? 0);
                if ($charge === null || $charge === [null, null]) {
                    throw new InvalidArgumentException('Choose what the LPO is charged to.');
                }
                $order = hr_row($conn, 'SELECT po.procurement_id, po.total_amount, q.budget_line_id, q.concept_request_id FROM purchase_orders po JOIN procurement_requests q ON q.procurement_id = po.procurement_id WHERE po.po_id = ?', 'i', [$poId]);
                $problem = $order ? fap_purchase_guard($conn, (int)$order['procurement_id'], (string)$order['total_amount'], $uid) : 'That LPO no longer exists.';
                if ($problem !== '') {
                    throw new InvalidArgumentException($problem);
                }
                $run('UPDATE procurement_requests q JOIN purchase_orders po ON po.procurement_id = q.procurement_id
                      SET q.budget_line_id = ?, q.concept_request_id = ? WHERE po.po_id = ?', 'iii', $charge[0], $charge[1], $poId);
                // Choosing a supplier on the quotations page leaves the order as a draft; only approved orders are commitments.
                $run("UPDATE purchase_orders SET status = 'Approved' WHERE po_id = ? AND status = 'Draft'", 'i', $poId);
                log_action($uid, 'Charge LPO To Budget', 'purchase_orders', $poId, (string)$_POST['charge_to']);
                $_SESSION['success'] = 'LPO charged to the budget.';
                $gate = fap_gate($conn, 'purchase', (int)$order['procurement_id']);
                // Money from another budget than the one authorised needs authorisation again.
                if ($gate && ($order['budget_line_id'] || $order['concept_request_id']) && [(int)$order['budget_line_id'], (int)$order['concept_request_id']] !== [(int)$charge[0], (int)$charge[1]]) {
                    $_SESSION['success'] .= ' ' . fap_purchase_renew($conn, (int)$order['procurement_id'], (string)$gate['authorized_amount'], $uid, 'The budget it is charged to changed.')['message'];
                }
                break;

            case 'category':
                $letter = strtoupper($text('letter', 1));
                $name = $text('category_name', 100);
                if (!preg_match('/^[A-Z]$/', $letter) || $name === '') {
                    throw new InvalidArgumentException('A category needs one letter and a name.');
                }
                $run('INSERT INTO budget_categories (letter, category_name) VALUES (?, ?) ON DUPLICATE KEY UPDATE category_name = VALUES(category_name)', 'ss', $letter, $name);
                $_SESSION['success'] = 'Category ' . $letter . ' saved as ' . $name . '.';
                break;

            default:
                throw new InvalidArgumentException('Unknown action.');
        }
    } catch (Throwable $ex) {
        if ($inTransaction) {
            $conn->rollback();
        }
        if (!$ex instanceof InvalidArgumentException) {
            error_log('[budget-vs-actual] ' . $ex->getMessage());
        }
        $_SESSION['error'] = $ex instanceof InvalidArgumentException ? $ex->getMessage() : 'This could not be saved. Please try again.';
    }
    header('Location: budget-vs-actual' . ($lineId > 0 ? '?line=' . $lineId : ''));
    exit;
}

/*
|--------------------------------------------------------------------------
| Data
|--------------------------------------------------------------------------
*/
$date = (string)($_GET['date'] ?? '');
$date = $isDate($date) && $date < date('Y-m-d') ? $date : date('Y-m-d');
$entity = preg_match('/^(Project|Program)-\d+$/', (string)($_GET['entity'] ?? '')) ? (string)$_GET['entity'] : '';
$year = (int)($_GET['year'] ?? 0);
try {
    $data = bva_compute($conn, $date);
} catch (Throwable $ex) {
    error_log('[budget-vs-actual] ' . $ex->getMessage());
    http_response_code(500);
    exit('The budget figures could not be read. Please try again, or ask an administrator to check the error log.');
}

$entities = $years = $groups = $byCurrency = [];
foreach ($data['lines'] as $id => $line) {
    $key = $line['entity_type'] . '-' . $line['entity_id'];
    $entities[$key] = trim($line['entity_code'] . ' - ' . $line['entity_name'], ' -') ?: $key;
    $years[(int)$line['fiscal_year']] = true;
    if (($entity !== '' && $key !== $entity) || ($year && (int)$line['fiscal_year'] !== $year)) {
        continue;
    }
    // One table per project/program and currency: amounts in two currencies cannot be added up.
    $groups[$key . '|' . $line['currency']][$id] = $line;
    $byCurrency[$line['currency']][$id] = $line;
}
asort($entities);
krsort($years);

const BVA_COLUMNS = ['Budget Code', 'Description', 'Original Budget', 'Budget Revisions', 'Current Budget', 'YTD Expenses', 'LPOs', 'Concept Notes',
    'Revised Actuals', 'YTD Variance %', 'Remaining Budget'];
$amount = static fn(float $v): string => number_format($v, 2);
$percent = static fn(?float $v): string => $v === null ? 'n/a' : number_format($v, 1) . '%';
$tone = static fn(array $f): string => $f['revised'] > $f['current'] ? 'danger' : (($f['variance'] ?? 0) >= 80 ? 'warning' : 'success');
$groupTitle = static fn(array $lines): string => ($first = reset($lines))['entity_type'] . ': ' . $entities[$first['entity_type'] . '-' . $first['entity_id']];
$fileName = 'budget-vs-actual-' . ($entity !== '' ? strtolower($entity) . '-' : '') . $date;

/*
|--------------------------------------------------------------------------
| Exports
|--------------------------------------------------------------------------
*/
$export = (string)($_GET['export'] ?? '');
if ($export === 'xlsx' || $export === 'pdf') {
    if (is_file($autoload = dirname(__DIR__) . '/vendor/autoload.php')) {
        require_once $autoload;
    }
}
if ($export === 'xlsx') {
    if (!class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class)) {
        http_response_code(500);
        exit('Excel export is unavailable: PhpSpreadsheet is not installed.');
    }
    $string = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING;
    $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $book->removeSheetByIndex(0);
    $n = 0;
    foreach ($groups ?: [[]] as $lines) {
        $n++;
        $first = reset($lines) ?: null;
        $name = $first ? ($first['entity_code'] ?: $first['entity_type'] . ' ' . $first['entity_id']) . ' ' . $first['currency'] : 'BvA';
        $sheet = $book->createSheet();
        $sheet->setTitle($n . ' ' . mb_substr((string)preg_replace('/[\\\\\/?*\[\]:\']/', ' ', $name), 0, 27));
        $sheet->setCellValueExplicit('A1', 'Budget vs Actual', $string);
        $sheet->setCellValueExplicit('A2', $first ? $groupTitle($lines) : 'No budget lines', $string);
        $sheet->setCellValueExplicit('A3', 'Fiscal year: ' . ($year ?: 'All') . ' | Report date: ' . $date . ($first ? ' | Currency: ' . $first['currency'] : ''), $string);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A2')->getFont()->setBold(true);
        $sheet->fromArray(BVA_COLUMNS, null, 'A5');
        $row = 5;
        foreach ($lines as $line) {
            $row++;
            $sheet->setCellValueExplicit("A$row", (string)$line['budget_code'], $string);
            $sheet->setCellValueExplicit("B$row", (string)$line['activity_name'], $string);
            foreach (['C' => 'original', 'D' => 'revisions', 'F' => 'ytd', 'G' => 'lpos', 'H' => 'concepts'] as $col => $field) {
                $sheet->setCellValue($col . $row, round($line[$field], 2));
            }
        }
        $last = $row;
        if ($lines) {
            $row++;
            $sheet->setCellValue("B$row", 'Total');
            foreach (['C', 'D', 'F', 'G', 'H'] as $col) {
                $sheet->setCellValue($col . $row, "=SUM({$col}6:{$col}{$last})");
            }
            $sheet->getStyle("A$row:K$row")->getFont()->setBold(true);
        }
        // Calculated columns stay formulas, so the file keeps working when figures are edited.
        for ($r = 6; $r <= $row; $r++) {
            $sheet->setCellValue("E$r", "=C$r+D$r");
            $sheet->setCellValue("I$r", "=F$r+G$r+H$r");
            $sheet->setCellValue("J$r", "=IF(E$r>0,I$r/E$r,\"n/a\")");
            $sheet->setCellValue("K$r", "=E$r-I$r");
        }
        $sheet->getStyle("C6:K$row")->getNumberFormat()->setFormatCode('#,##0.00;[Red]-#,##0.00');
        $sheet->getStyle("J6:J$row")->getNumberFormat()->setFormatCode('0.0%');
        $sheet->getStyle("J6:J$row")->getAlignment()->setHorizontal('right');
        $sheet->getStyle('A5:K5')->applyFromArray(['font' => ['bold' => true], 'alignment' => ['wrapText' => true, 'vertical' => 'center'],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'FFF4ED']]]);
        $sheet->getStyle("A5:K$row")->getBorders()->getAllBorders()->setBorderStyle('thin')->getColor()->setRGB('D1D5DB');
        $sheet->getStyle("B6:B$row")->getAlignment()->setWrapText(true);
        foreach (['A' => 16, 'B' => 42, 'J' => 13] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
        foreach (['C', 'D', 'E', 'F', 'G', 'H', 'I', 'K'] as $col) {
            $sheet->getColumnDimension($col)->setWidth(18);
        }
        $sheet->freezePane('C6');
        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);
    }
    $book->setActiveSheetIndex(0);
    $tmp = tempnam(sys_get_temp_dir(), 'bva');
    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($tmp);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $fileName . '.xlsx"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    unlink($tmp);
    exit;
}

/** The figure cells of one row, columns 3 to 11. */
$cells = static function (array $f, int $decimals = 2) use ($percent): string {
    $num = static fn(float $v): string => '<td class="num' . ($v < 0 ? ' text-danger-strong' : '') . '">' . number_format($v, $decimals) . '</td>';
    return $num($f['original']) . $num($f['revisions']) . $num($f['current']) . $num($f['ytd']) . $num($f['lpos']) . $num($f['concepts'])
        . $num($f['revised']) . '<td class="num">' . $percent($f['variance']) . '</td>' . $num($f['remaining']);
};

if ($export === 'pdf') {
    if (!class_exists(\Dompdf\Dompdf::class)) {
        http_response_code(500);
        exit('PDF export is unavailable: Dompdf is not installed.');
    }
    $html = '<!doctype html><html><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;color:#0d1117;font-size:7.5px}h1{color:#c2410c;font-size:18px;margin:0 0 4px}'
        . 'h2{font-size:11px;margin:14px 0 5px}.meta{color:#4b5563}table{width:100%;border-collapse:collapse}th,td{padding:4px 5px;border:1px solid #d1d5db;text-align:left}'
        . 'th{background:#fff4ed}.num{text-align:right;white-space:nowrap}.text-danger-strong{color:#b42318}.total td{font-weight:bold;background:#f3f4f6}thead{display:table-header-group}tr{page-break-inside:avoid}</style></head><body>'
        . '<h1>Budget vs Actual</h1><div class="meta">Fiscal year: ' . ($year ?: 'All') . ' | Report date: ' . $e($date) . '</div>';
    foreach ($groups as $lines) {
        $html .= '<h2>' . $e($groupTitle($lines)) . ' (' . $e(reset($lines)['currency']) . ')</h2><table><thead><tr>';
        foreach (BVA_COLUMNS as $i => $heading) {
            $html .= '<th' . ($i > 1 ? ' class="num" style="white-space:normal"' : '') . '>' . $heading . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($lines as $line) {
            $html .= '<tr><td style="white-space:nowrap">' . $e($line['budget_code']) . '</td><td>' . $e($line['activity_name']) . '</td>' . $cells($line) . '</tr>';
        }
        $html .= '<tr class="total"><td></td><td>Total</td>' . $cells(bva_total($lines)) . '</tr></tbody></table>';
    }
    $html .= ($groups ? '' : '<p>No budget lines match these filters.</p>') . '</body></html>';
    $options = new \Dompdf\Options();
    $options->set('isRemoteEnabled', false);
    $pdf = new \Dompdf\Dompdf($options);
    $pdf->setPaper('A4', 'landscape');
    require_once __DIR__ . '/includes/pdf-branding.php';
    ims_pdf_load($pdf, $html);
    $pdf->render();
    ims_brand_pdf($pdf);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $pdf->stream($fileName . '.pdf', ['Attachment' => true]);
    exit;
}

/*
|--------------------------------------------------------------------------
| Page
|--------------------------------------------------------------------------
*/
$lineId = (int)($_GET['line'] ?? 0);
$one = $data['lines'][$lineId] ?? null;
$success = (string)($_SESSION['success'] ?? '');
$error = (string)($_SESSION['error'] ?? '');
unset($_SESSION['success'], $_SESSION['error']);
if ($lineId && !$one) {
    $error = $error ?: 'That budget line was not found.';
}

// LPOs that no budget line carries yet (and draft orders, which are not commitments).
$loose = [];
if ($canManage && !$one) {
    $res = $conn->query("SELECT po.po_id, po.po_number, po.total_amount, po.status, q.title, q.project_id, q.program_id, s.name AS supplier
        FROM purchase_orders po JOIN procurement_requests q ON q.procurement_id = po.procurement_id LEFT JOIN suppliers s ON s.supplier_id = po.supplier_id
        WHERE po.status NOT IN ('Rejected', 'Cancelled') AND ((q.budget_line_id IS NULL AND q.concept_request_id IS NULL) OR po.status = 'Draft') ORDER BY po.po_id DESC LIMIT 200");
    foreach ($res ? $res->fetch_all(MYSQLI_ASSOC) : [] as $po) {
        $of = $po['project_id'] ? 'Project-' . $po['project_id'] : ($po['program_id'] ? 'Program-' . $po['program_id'] : '');
        if ($entity === '' || $of === '' || $of === $entity) {
            $loose[] = $po + ['entity' => $of];
        }
    }
}
$token = '<input type="hidden" name="csrf_token" value="' . $e($_SESSION['csrf_token']) . '">';
$query = http_build_query(array_filter(['entity' => $entity, 'year' => $year ?: null, 'date' => $date === date('Y-m-d') ? null : $date]));

$page_title = 'Budget vs Actual';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/event-summary.php';   // evs_stat_card()
?>
<style>
.bva .num{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
.bva .bva-table th{white-space:normal;vertical-align:bottom;letter-spacing:0}
@media(min-width:701px){.bva .bva-table th,.bva .bva-table td{padding:10px 6px;font-size:12px}.bva .bva-table th{font-size:10.5px}.bva .bva-table td:nth-child(2){min-width:110px}}
.bva .bva-total td{font-weight:700;background:var(--surface-hover)}
.bva .bva-code{white-space:nowrap;font-weight:600}
.bva .bva-filter{display:flex;flex-wrap:wrap;gap:12px;align-items:end}
.bva .bva-filter .form-group{margin:0;flex:1 1 180px}
.bva .bva-inline{display:flex;gap:8px;align-items:center}
.bva .bva-inline select{min-width:200px}
</style>
<div class="page-stack bva">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-scale-balanced" aria-hidden="true"></i> <?= $one ? $e($one['budget_code'] ?: 'Budget line') : 'Budget vs Actual' ?></h1>
            <p><?= $one ? $e($one['activity_name'] . ', ' . $groupTitle([$one]) . ', ' . $one['fiscal_year']) : 'Budget, expenses and commitments for each project and program.' ?></p>
        </div>
        <div class="hero-actions">
            <?php if ($one): ?>
                <a class="btn" href="budget-vs-actual?entity=<?= $e($one['entity_type'] . '-' . $one['entity_id']) ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> All lines</a>
                <?php if ($canManage): ?>
                    <button type="button" class="btn" data-bva-open="bvaRevise"><i class="fas fa-right-left" aria-hidden="true"></i> Revise budget</button>
                    <button type="button" class="btn btn-primary" data-bva-open="bvaExpense"><i class="fas fa-plus" aria-hidden="true"></i> Record expense</button>
                <?php endif; ?>
            <?php else: ?>
                <?php if (in_array((string)($_SESSION['role_name'] ?? $_SESSION['role'] ?? ''), BVA_FINANCE_ROLES, true)): ?><a class="btn" href="manage-project-program-budgets"><i class="fas fa-pen" aria-hidden="true"></i> Budget lines</a><?php endif; ?>
                <?php if ($canManage): ?><button type="button" class="btn" data-bva-open="bvaCategories"><i class="fas fa-tags" aria-hidden="true"></i> Categories</button><?php endif; ?>
                <a class="btn" href="budget-vs-actual?<?= $e($query . ($query ? '&' : '') . 'export=pdf') ?>"><i class="fas fa-file-pdf" aria-hidden="true"></i> PDF</a>
                <a class="btn btn-primary" href="budget-vs-actual?<?= $e($query . ($query ? '&' : '') . 'export=xlsx') ?>"><i class="fas fa-file-excel" aria-hidden="true"></i> Excel</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($success !== ''): ?><div class="alert alert-success" role="status"><?= $e($success) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= $e($error) ?></div><?php endif; ?>

<?php if ($one): ?>
    <?php $cur = $one['currency']; ?>
    <div class="stats-grid reports-stats">
        <?= evs_stat_card('fa-coins', 'blue', 'Current Budget', number_format($one['current']), '', $cur) ?>
        <?= evs_stat_card('fa-receipt', 'amber', 'YTD Expenses', number_format($one['ytd']), '', $cur) ?>
        <?= evs_stat_card('fa-file-contract', 'purple', 'LPOs + Concept Notes', number_format($one['lpos'] + $one['concepts']), '', $cur) ?>
        <?= evs_stat_card('fa-wallet', $one['remaining'] < 0 ? 'red' : 'green', 'Remaining, % used', number_format($one['remaining']), ($one['variance'] === null ? '' : round($one['variance']) . '%'), $cur) ?>
    </div>

    <div class="card">
        <div class="card-header"><h3><i class="fas fa-file-contract" aria-hidden="true"></i> Commitments</h3></div>
        <div class="card-body"><div class="table-responsive"><table class="table">
            <thead><tr><th>Reference</th><th>Title</th><th>Approved</th><th class="num">Amount</th><th class="num">Spent</th><th class="num">On LPOs</th><th class="num">Still committed</th><?php if ($canManage): ?><th></th><?php endif; ?></tr></thead>
            <tbody>
            <?php $commitments = array_filter(array_merge($data['notes'], $data['orders']), static fn(array $c): bool => $c['line_id'] === $lineId); ?>
            <?php foreach ($commitments as $c): ?>
                <tr>
                    <td><?= $c['kind'] === 'LPO' ? 'LPO' : 'Concept note' ?> <strong><?= $e($c['reference']) ?></strong></td>
                    <td><?= $e($c['title']) ?><?php if (!empty($c['note_id'])): ?><div class="cell-muted">Under <?= $e($data['notes'][$c['note_id']]['reference']) ?></div><?php endif; ?></td>
                    <td><?= $e($c['date']) ?></td>
                    <td class="num"><?= $amount($c['amount']) ?></td>
                    <td class="num"><?= $amount($c['paid']) ?></td>
                    <td class="num"><?= $c['kind'] === 'LPO' ? '-' : $amount($c['ordered']) ?></td>
                    <td class="num"><strong><?= $amount($c['open']) ?></strong><?php if ($c['closed']): ?> <span class="badge badge-secondary">Closed</span><?php endif; ?></td>
                    <?php if ($canManage): ?><td><?php if ($c['closed'] || $c['open'] > 0): ?>
                        <form method="post"<?= $c['closed'] ? '' : ' onsubmit="return confirm(\'Close this commitment and release its unspent balance?\')"' ?>><?= $token ?>
                            <input type="hidden" name="line_id" value="<?= $lineId ?>"><input type="hidden" name="kind" value="<?= $e($c['kind']) ?>"><input type="hidden" name="ref_id" value="<?= $c['id'] ?>">
                            <button class="btn btn-sm btn-soft" name="action" value="<?= $c['closed'] ? 'reopen' : 'close' ?>"><?= $c['closed'] ? 'Reopen' : 'Close' ?></button>
                        </form><?php endif; ?></td><?php endif; ?>
                </tr>
            <?php endforeach; ?>
            <?php if (!$commitments): ?><tr><td colspan="8" class="cell-muted">No approved LPOs or concept notes on this line.</td></tr><?php endif; ?>
            </tbody>
        </table></div></div>
    </div>

    <div class="card">
        <div class="card-header"><h3><i class="fas fa-receipt" aria-hidden="true"></i> Expenses</h3></div>
        <div class="card-body"><div class="table-responsive"><table class="table">
            <thead><tr><th>Date</th><th>Reference</th><th>Description</th><th>Paid against</th><th class="num">Amount (<?= $e($cur) ?>)</th></tr></thead>
            <tbody>
            <?php foreach ($one['entries']['expenses'] as $x): ?>
                <tr><td><?= $e($x['date']) ?></td><td><?= $e($x['reference']) ?><?php if ($x['source'] === 'Recorded'): ?> <span class="badge badge-secondary">Recorded by hand</span><?php endif; ?></td>
                    <td><?= $e($x['description']) ?></td><td><?= $e($x['commitment'] ?: '-') ?></td><td class="num"><?= $amount($x['amount']) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$one['entries']['expenses']): ?><tr><td colspan="5" class="cell-muted">No expenses yet. Items of approved payment vouchers appear here when they quote <?= $e($one['budget_code'] ?: 'the budget code (this line has none yet)') ?>.</td></tr><?php endif; ?>
            </tbody>
        </table></div></div>
    </div>

    <div class="card">
        <div class="card-header"><h3><i class="fas fa-right-left" aria-hidden="true"></i> Budget revisions</h3></div>
        <div class="card-body"><div class="table-responsive"><table class="table">
            <thead><tr><th>Date</th><th>Reason</th><th>Moved to or from</th><th>Recorded by</th><th class="num">Amount (<?= $e($cur) ?>)</th></tr></thead>
            <tbody>
            <tr><td></td><td>Original budget</td><td>-</td><td>-</td><td class="num"><?= $amount($one['original']) ?></td></tr>
            <?php foreach ($one['entries']['revisions'] as $x): $other = $data['lines'][(int)$x['other_line_id']] ?? null; ?>
                <tr><td><?= $e($x['revised_on']) ?></td><td><?= $e($x['reason']) ?></td><td><?= $other ? $e(trim($other['budget_code'] . ' ' . $other['activity_name'])) : '-' ?></td>
                    <td><?= $e($x['full_name'] ?? '-') ?></td><td class="num"><?= $amount((float)$x['amount']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div></div>
    </div>

    <?php if ($canManage): ?>
    <div class="modal" id="bvaRevise" role="dialog" aria-modal="true" aria-labelledby="bvaReviseTitle"><div class="modal-content">
        <div class="modal-header"><h3 id="bvaReviseTitle">Revise budget</h3><button type="button" class="modal-close" data-bva-close aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="post"><div class="modal-body"><?= $token ?><input type="hidden" name="action" value="revise"><input type="hidden" name="line_id" value="<?= $lineId ?>">
            <div class="form-grid">
                <div class="form-group"><label for="bvaRevAmount">Amount (<?= $e($cur) ?>)</label><input class="form-control" id="bvaRevAmount" name="amount" inputmode="decimal" required placeholder="e.g. 500000 or -500000"><p class="form-hint">Use a minus sign to reduce this line.</p></div>
                <div class="form-group"><label for="bvaRevDate">Date</label><input class="form-control" id="bvaRevDate" type="date" name="revised_on" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></div>
                <div class="form-group full"><label for="bvaRevOther">Moved from or to another line</label><select class="form-control" id="bvaRevOther" name="other_line_id"><option value="0">No other line</option>
                    <?php foreach ($data['lines'] as $id => $l): if ($id !== $lineId && $l['entity_type'] === $one['entity_type'] && (int)$l['entity_id'] === (int)$one['entity_id'] && $l['currency'] === $cur): ?>
                        <option value="<?= $id ?>"><?= $e(trim($l['budget_code'] . ' ' . $l['activity_name']) . ' (' . $amount($l['remaining']) . ' remaining)') ?></option>
                    <?php endif; endforeach; ?></select><p class="form-hint">The other line changes by the opposite amount.</p></div>
                <div class="form-group full"><label for="bvaRevReason">Reason</label><textarea class="form-control" id="bvaRevReason" name="reason" maxlength="500" rows="2" required></textarea></div>
            </div></div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bva-close>Cancel</button><button class="btn btn-primary">Save revision</button></div></form>
    </div></div>

    <div class="modal" id="bvaExpense" role="dialog" aria-modal="true" aria-labelledby="bvaExpenseTitle"><div class="modal-content">
        <div class="modal-header"><h3 id="bvaExpenseTitle">Record expense</h3><button type="button" class="modal-close" data-bva-close aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="post"><div class="modal-body"><?= $token ?><input type="hidden" name="action" value="expense"><input type="hidden" name="line_id" value="<?= $lineId ?>">
            <p class="form-hint">Only for spending that has no payment voucher here, such as payroll or expenses from before budget codes were used.</p>
            <div class="form-grid">
                <div class="form-group"><label for="bvaExpAmount">Amount (<?= $e($cur) ?>)</label><input class="form-control" id="bvaExpAmount" name="amount" inputmode="decimal" required><p class="form-hint">Use a minus sign to correct an earlier entry.</p></div>
                <div class="form-group"><label for="bvaExpDate">Date</label><input class="form-control" id="bvaExpDate" type="date" name="posted_on" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></div>
                <div class="form-group full"><label for="bvaExpText">Description</label><input class="form-control" id="bvaExpText" name="description" maxlength="500" required></div>
                <div class="form-group"><label for="bvaExpRef">Reference</label><input class="form-control" id="bvaExpRef" name="reference" maxlength="100" placeholder="e.g. JNL-0123"></div>
                <div class="form-group"><label for="bvaExpFor">Paid against</label><select class="form-control" id="bvaExpFor" name="commitment"><option value="">No LPO or concept note</option>
                    <?php foreach ($commitments as $c): if ($c['open'] > 0): ?><option value="<?= $e($c['reference']) ?>"><?= $e($c['reference'] . ' ' . $c['title']) ?></option><?php endif; endforeach; ?></select></div>
            </div></div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bva-close>Cancel</button><button class="btn btn-primary">Save expense</button></div></form>
    </div></div>
    <?php endif; ?>

<?php else: ?>
    <div class="card"><div class="card-body">
        <form method="get" class="bva-filter">
            <div class="form-group"><label for="bvaEntity">Project or program</label><select class="form-control" id="bvaEntity" name="entity"><option value="">All</option>
                <?php foreach ($entities as $key => $label): ?><option value="<?= $e($key) ?>"<?= $key === $entity ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label for="bvaYear">Fiscal year</label><select class="form-control" id="bvaYear" name="year"><option value="">All</option>
                <?php foreach (array_keys($years) as $y): ?><option<?= $y === $year ? ' selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label for="bvaDate">Report date</label><input class="form-control" id="bvaDate" type="date" name="date" value="<?= $e($date) ?>" max="<?= date('Y-m-d') ?>"></div>
            <button class="btn btn-primary">Show</button>
        </form>
    </div></div>

    <?php if ($canManage && $data['warnings']): ?>
        <div class="alert alert-warning alert-stack" data-persist><div><strong>Not included in the figures</strong>
            <ul style="margin:6px 0 0;padding-left:20px"><?php foreach (array_slice($data['warnings'], 0, 10) as $w): ?><li><?= $e($w) ?></li><?php endforeach; ?><?php if (count($data['warnings']) > 10): ?><li>and <?= count($data['warnings']) - 10 ?> more</li><?php endif; ?></ul></div></div>
    <?php endif; ?>

    <?php foreach ($byCurrency as $cur => $lines): $t = bva_total($lines); ?>
        <div class="stats-grid reports-stats">
            <?= evs_stat_card('fa-coins', 'blue', 'Current Budget', number_format($t['current']), '', $cur) ?>
            <?= evs_stat_card('fa-receipt', 'amber', 'YTD Expenses', number_format($t['ytd']), '', $cur) ?>
            <?= evs_stat_card('fa-file-contract', 'purple', 'LPOs + Concept Notes', number_format($t['lpos'] + $t['concepts']), '', $cur) ?>
            <?= evs_stat_card('fa-wallet', $t['remaining'] < 0 ? 'red' : 'green', 'Remaining, % used', number_format($t['remaining']), ($t['variance'] === null ? '' : round($t['variance']) . '%'), $cur) ?>
        </div>
    <?php endforeach; ?>

    <?php foreach ($groups as $lines): ?>
        <?php // Whole amounts are shown without ".00", so all eleven columns fit a laptop screen.
        $decimals = 0;
        foreach ($lines as $line) {
            foreach (['original', 'revisions', 'ytd', 'lpos', 'concepts'] as $field) {
                $decimals = fmod(round($line[$field] * 100), 100) != 0.0 ? 2 : $decimals;
            }
        } ?>
        <div class="card">
            <div class="card-header"><h3><?= $e($groupTitle($lines)) ?></h3><span class="cell-muted">Amounts in <?= $e(reset($lines)['currency']) ?></span></div>
            <div class="card-body"><div class="table-responsive"><table class="table bva-table" data-no-paginate>
                <thead><tr><?php foreach (BVA_COLUMNS as $i => $heading): ?><th<?= $i > 1 ? ' class="num"' : '' ?>><?= $heading ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($lines as $id => $line): ?>
                    <tr><td class="bva-code"><a href="budget-vs-actual?line=<?= $id ?>"><?= $e($line['budget_code'] ?: 'No code') ?></a></td><td><?= $e($line['activity_name']) ?></td>
                        <?= str_replace('<td class="num">' . $percent($line['variance']) . '</td>', '<td class="num"><span class="badge badge-' . $tone($line) . '">' . $percent($line['variance']) . '</span></td>', $cells($line, $decimals)) ?></tr>
                <?php endforeach; ?>
                <tr class="bva-total"><td></td><td>Total</td><?= $cells(bva_total($lines), $decimals) ?></tr>
                </tbody>
            </table></div></div>
        </div>
    <?php endforeach; ?>
    <?php if (!$groups): ?><div class="card"><div class="card-body"><div class="empty-state"><i class="fas fa-scale-balanced" aria-hidden="true"></i><p>No budget lines match. Finance adds them under Manage Project/Program Budgets.</p></div></div></div><?php endif; ?>

    <?php if ($loose): ?>
        <div class="card">
            <div class="card-header"><h3><i class="fas fa-file-contract" aria-hidden="true"></i> LPOs not charged to a budget line</h3></div>
            <div class="card-body">
                <p class="form-hint">These are not in the figures above. If the LPO is part of an approved concept note, choose the concept note, so the amount is not counted twice. Charging a draft LPO also approves it.</p>
                <div class="table-responsive"><table class="table">
                    <thead><tr><th>LPO</th><th>Request</th><th>Supplier</th><th class="num">Amount (UGX)</th><th>Charge to</th></tr></thead>
                    <tbody><?php foreach ($loose as $po): ?>
                        <tr><td><strong><?= $e($po['po_number']) ?></strong><?php if ($po['status'] === 'Draft'): ?> <span class="badge badge-warning">Draft</span><?php endif; ?></td>
                            <td><?= $e($po['title']) ?><div class="cell-muted"><?= $e($entities[$po['entity']] ?? 'No project or program') ?></div></td><td><?= $e($po['supplier'] ?? '-') ?></td>
                            <td class="num"><?= $amount((float)$po['total_amount']) ?></td>
                            <td><form method="post" class="bva-inline"><?= $token ?><input type="hidden" name="action" value="charge"><input type="hidden" name="po_id" value="<?= (int)$po['po_id'] ?>">
                                <select class="form-control" name="charge_to" required aria-label="Charge <?= $e($po['po_number']) ?> to"><option value="">Choose...</option>
                                    <optgroup label="Budget lines"><?php foreach ($data['lines'] as $id => $l): if ($po['entity'] === '' || $po['entity'] === $l['entity_type'] . '-' . $l['entity_id']): ?>
                                        <option value="line:<?= $id ?>"><?= $e(trim($l['budget_code'] . ' ' . $l['activity_name']) . ' (' . $l['fiscal_year'] . ')') ?></option><?php endif; endforeach; ?></optgroup>
                                    <optgroup label="Concept notes"><?php foreach ($data['notes'] as $n): $l = $data['lines'][$n['line_id']]; if (!$n['closed'] && ($po['entity'] === '' || $po['entity'] === $l['entity_type'] . '-' . $l['entity_id'])): ?>
                                        <option value="note:<?= $n['id'] ?>"><?= $e($n['reference'] . ' ' . $n['title']) ?></option><?php endif; endforeach; ?></optgroup>
                                </select><button class="btn btn-sm btn-primary">Save</button></form></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($canManage): ?>
    <div class="modal" id="bvaCategories" role="dialog" aria-modal="true" aria-labelledby="bvaCategoriesTitle"><div class="modal-content">
        <div class="modal-header"><h3 id="bvaCategoriesTitle">Budget categories</h3><button type="button" class="modal-close" data-bva-close aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button></div>
        <form method="post"><div class="modal-body"><?= $token ?><input type="hidden" name="action" value="category">
            <p class="form-hint">The letter is the second part of the budget code: YSA-<strong>A</strong>-Y1-001. Saving an existing letter renames it.</p>
            <table class="table"><thead><tr><th>Letter</th><th>Category</th></tr></thead><tbody><?php foreach (bva_categories($conn) as $letter => $name): ?><tr><td><strong><?= $e($letter) ?></strong></td><td><?= $e($name) ?></td></tr><?php endforeach; ?></tbody></table>
            <div class="form-grid">
                <div class="form-group"><label for="bvaCatLetter">Letter</label><input class="form-control" id="bvaCatLetter" name="letter" maxlength="1" pattern="[A-Za-z]" required></div>
                <div class="form-group"><label for="bvaCatName">Category</label><input class="form-control" id="bvaCatName" name="category_name" maxlength="100" required></div>
            </div></div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bva-close>Close</button><button class="btn btn-primary">Save category</button></div></form>
    </div></div>
    <?php endif; ?>
<?php endif; ?>
</div>
<script>
document.querySelectorAll('[data-bva-open]').forEach(function (b) {
    b.addEventListener('click', function () {
        const modal = document.getElementById(b.dataset.bvaOpen);
        modal.classList.add('show');
        modal.querySelector('input:not([type=hidden])')?.focus();
    });
});
document.querySelectorAll('[data-bva-close]').forEach(function (b) {
    b.addEventListener('click', function () { b.closest('.modal').classList.remove('show'); });
});
document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape') document.querySelectorAll('.bva .modal.show').forEach(function (m) { m.classList.remove('show'); });
});
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
