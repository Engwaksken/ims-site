<?php
declare(strict_types=1);

/*
| Excel import, Excel export and PDF of a plan (plans.php). The exported
| sheet has the columns the import reads, so a plan can be downloaded,
| completed in Excel and uploaded again. Import only adds to a draft plan.
*/

require_once __DIR__ . '/performance.php';
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as SheetDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

const PMX_MAX_ROWS = 500;

/** Column headings the import understands, in order. */
function pmx_columns(array $plan): array
{
    if ($plan['plan_type'] === 'Strategic') {
        $cols = ['Type', 'Code', 'Belongs to code', 'Title', 'Description', 'Measured in', 'Baseline'];
        for ($y = (int)$plan['start_year']; $y <= (int)$plan['end_year']; $y++) {
            $cols[] = "Target $y";
        }
        return array_merge($cols, ['Deadline', 'Responsible email', 'Weight']);
    }
    return ['Code', 'Supports code', 'Title', 'Description', 'Measured in', 'Baseline', 'Target', 'How it counts', 'Start', 'Deadline', 'Budget', 'Currency', 'Responsible email', 'Department', 'Weight'];
}

function pmx_send(Spreadsheet $book, string $name): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_-]+/', '-', $name) . '.xlsx"');
    header('Cache-Control: private, no-store');
    IOFactory::createWriter($book, 'Xlsx')->save('php://output');
    exit;
}

/** The plan as Excel: the import columns, then progress. With no items it is the template. */
function pmx_excel(mysqli $conn, array $plan, array $items, array $figures, bool $template): never
{
    $columns = pmx_columns($plan);
    $head = $template ? $columns : array_merge($columns, ['Result so far', 'Progress %', 'Counted from']);
    $book = new Spreadsheet();
    $sheet = $book->getActiveSheet()->setTitle('Plan');
    $put = static function (int $col, int $row, mixed $v) use ($sheet): void {
        if ($v === null || $v === '') {
            return;
        }
        $cell = Coordinate::stringFromColumnIndex($col) . $row;
        // Text stays text, so nothing typed by people runs as a formula.
        is_float($v) || is_int($v) ? $sheet->setCellValue($cell, $v) : $sheet->setCellValueExplicit($cell, (string)$v, DataType::TYPE_STRING);
    };
    foreach ($head as $c => $label) {
        $put($c + 1, 1, $label);
    }
    $emails = array_column(hr_staff_users($conn), 'email', 'user_id');
    $n = static fn(mixed $v): ?float => $v === null || $v === '' ? null : (float)$v;
    $row = 2;
    foreach ($template ? [] : $items as $id => $i) {
        $f = $figures[$id] ?? ['actual' => null, 'pct' => null, 'source' => ''];
        $email = $emails[(int)$i['responsible_user_id']] ?? '';
        if ($plan['plan_type'] === 'Strategic') {
            $values = [$i['kind'], $i['code'], $i['parent_code'], $i['title'], $i['description'], $i['unit'], $n($i['baseline'])];
            for ($y = (int)$plan['start_year']; $y <= (int)$plan['end_year']; $y++) {
                $values[] = $i['year_targets'][$y] ?? null;
            }
            array_push($values, $i['due_date'], $email, (float)$i['weight']);
        } else {
            $values = [$i['code'], $i['parent_code'], $i['title'], $i['description'], $i['unit'], $n($i['baseline']), $n($i['target']), $i['link_mode'], $i['start_date'], $i['due_date'], $n($i['budget']), $i['currency'], $email, $i['department_name'], (float)$i['weight']];
        }
        array_push($values, $f['actual'], $f['pct'], ['linked' => 'Linked work', 'typed' => 'Typed in', '' => ''][$f['source']]);
        foreach ($values as $c => $v) {
            $put($c + 1, $row, $v);
        }
        $row++;
    }
    $last = Coordinate::stringFromColumnIndex(count($head));
    $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
    $sheet->freezePane('A2');
    foreach (range(1, count($head)) as $c) {
        $sheet->getColumnDimensionByColumn($c)->setWidth(in_array($head[$c - 1], ['Title', 'Description'], true) ? 45 : 17);
    }
    $notes = $book->createSheet()->setTitle('How to fill this in');
    $lines = $plan['plan_type'] === 'Strategic'
        ? ['Type is Goal, Objective or Indicator.', 'Give every line a code. An objective names its goal in "Belongs to code", an indicator names its objective.', 'Yearly targets are for indicators.']
        : ['"Supports code" is the code of the ' . ($plan['plan_type'] === 'Organizational' ? 'strategic objective or indicator' : 'organizational deliverable') . ' this work supports.', '"How it counts" is add (same unit, added to its number), percent (by percentage achieved) or support (not counted).', 'Leave Target empty when the work is only reported as a percentage.'];
    foreach (array_merge($lines, ['Dates are written as 2027-03-31.', 'The responsible person is named by their work email in the IMS.', 'Upload the file on the plan while the plan is a draft. Uploading adds lines, it does not replace them.']) as $r => $line) {
        $notes->setCellValue('A' . ($r + 1), $line);
    }
    $notes->getColumnDimension('A')->setWidth(110);
    pmx_send($book, $plan['title'] . ($template ? ' template' : ''));
}

/** Adds the lines of an uploaded file to a draft plan. Nothing is saved when any line has a mistake. */
function pmx_import(mysqli $conn, array $plan, int $uid): array
{
    if (!pm_can_edit_plan($conn, $plan, $uid) || !in_array($plan['status'], ['Draft', 'Returned'], true)) {
        return hr_result(false, 'Lines can only be uploaded while the plan is a draft.');
    }
    $file = $_FILES['plan_file'] ?? null;
    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) || !in_array($ext, ['xlsx', 'xls', 'csv'], true) || $file['size'] > 5 * 1024 * 1024) {
        return hr_result(false, 'Choose an Excel or CSV file of up to 5 MB.');
    }
    try {
        $reader = IOFactory::createReader(ucfirst($ext));
        $reader->setReadDataOnly(true);
        $sheet = $reader->load($file['tmp_name'])->getSheet(0);
        $rows = $sheet->rangeToArray('A1:' . Coordinate::stringFromColumnIndex(min(40, Coordinate::columnIndexFromString($sheet->getHighestDataColumn()))) . min(PMX_MAX_ROWS + 1, $sheet->getHighestDataRow()), null, true, false);
    } catch (Throwable $e) {
        error_log('pmx_import: ' . $e->getMessage());
        return hr_result(false, 'The file could not be read. Use the template.');
    }
    $strategic = $plan['plan_type'] === 'Strategic';
    $key = static fn(mixed $v): string => mb_strtolower(trim((string)$v));
    $at = array_flip(array_map($key, array_shift($rows) ?? []));
    foreach ($strategic ? ['type', 'code', 'title'] : ['title'] as $needed) {
        if (!isset($at[$needed])) {
            return hr_result(false, 'The column "' . ucfirst($needed) . '" is missing. Use the template.');
        }
    }
    $staff = [];
    foreach (hr_staff_users($conn) as $s) {
        $staff[$key($s['email'])] = (int)$s['user_id'];
    }
    $departments = [];
    foreach (dept_list($conn) as $d) {
        $departments[$key($d['department_name'])] = (int)$d['department_id'];
    }
    $parents = [];
    foreach ($strategic ? pm_items($conn, (int)$plan['plan_id']) : pm_parent_options($conn, $plan) as $id => $p) {
        if ($p['code'] !== '') {
            $parents[$key($p['code'])] = $id;
        }
    }
    $date = static function (mixed $v): string {
        return is_int($v) || is_float($v) ? SheetDate::excelToDateTimeObject($v)->format('Y-m-d') : trim((string)$v);
    };

    $errors = [];
    $added = 0;
    $conn->begin_transaction();
    try {
        // Goals first, then objectives, then indicators, whatever the order in the file.
        foreach ($strategic ? ['goal', 'objective', 'indicator'] : [''] as $pass) {
            foreach ($rows as $n => $cells) {
                $get = static fn(string $c): mixed => isset($at[$c]) ? ($cells[$at[$c]] ?? '') : '';
                if (trim((string)$get('title')) === '' && trim((string)$get('code')) === '') {
                    continue;
                }
                $type = $key($get('type'));
                if ($strategic && $type !== $pass) {
                    if ($pass === 'goal' && !in_array($type, ['goal', 'objective', 'indicator'], true)) {
                        $errors[] = 'line ' . ($n + 2) . ': Type must be Goal, Objective or Indicator';
                    }
                    continue;
                }
                $parentCode = $key($get($strategic ? 'belongs to code' : 'supports code'));
                $email = $key($get('responsible email'));
                $dept = $key($get('department'));
                $problems = [];
                if ($parentCode !== '' && !isset($parents[$parentCode])) {
                    $problems[] = 'no line with code "' . $parentCode . '"';
                }
                if ($email !== '' && !isset($staff[$email])) {
                    $problems[] = 'no active staff member with email ' . $email;
                }
                if ($dept !== '' && !isset($departments[$dept])) {
                    $problems[] = 'no department called "' . $dept . '"';
                }
                $years = [];
                for ($y = (int)$plan['start_year']; $y <= (int)$plan['end_year']; $y++) {
                    $years[$y] = $get("target $y");
                }
                [$v, $targets, $wrong] = pm_item_input($conn, $plan, [
                    'kind' => ucfirst($type), 'code' => $get('code'), 'title' => $get('title'), 'description' => $get('description'), 'parent_id' => $parents[$parentCode] ?? 0,
                    'unit' => $get('measured in'), 'baseline' => $get('baseline'), 'target' => $get('target'), 'start_date' => $date($get('start')), 'due_date' => $date($get('deadline')),
                    'budget' => $get('budget'), 'currency' => strtoupper(trim((string)$get('currency'))), 'responsible_user_id' => $staff[$email] ?? 0, 'department_id' => $departments[$dept] ?? 0,
                    'weight' => $get('weight'), 'link_mode' => $key($get('how it counts')), 'year_target' => $years,
                ], 0);
                $problems = array_merge($problems, $problems ? [] : $wrong);
                if ($problems) {
                    $errors[] = 'line ' . ($n + 2) . ': ' . implode(', ', $problems);
                    continue;
                }
                $id = pm_store_item($conn, (int)$plan['plan_id'], 0, $v, $v['kind'] === 'Indicator' ? $targets : null);
                if ($strategic && $v['code'] !== '') {
                    $parents[$key($v['code'])] = $id;
                }
                $added++;
            }
        }
        if ($errors || !$added) {
            $conn->rollback();
            return hr_result(false, $errors ? 'Nothing was added. Correct ' . implode('; ', array_slice($errors, 0, 6)) . (count($errors) > 6 ? '; and ' . (count($errors) - 6) . ' more' : '') . '.' : 'The file has no lines to add.');
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('pmx_import: ' . $e->getMessage());
        return hr_result(false, 'The file could not be added.');
    }
    pm_log($conn, 'plan', (int)$plan['plan_id'], 'Uploaded from Excel', "$added lines", $uid);
    return hr_result(true, $added . ($added === 1 ? ' line' : ' lines') . ' added.');
}

/** A branded PDF of a table. $rows: lists of cells (text). */
function pmx_pdf(string $title, string $sub, array $head, array $rows, string $file, string $intro = ''): never
{
    require_once __DIR__ . '/pdf-branding.php';
    $e = 'hr_h';
    $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:9px;color:#222}h1{font-size:16px;margin:0 0 4px}p{margin:0 0 10px;color:#555}'
        . 'table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:4px 5px;text-align:left;vertical-align:top}th{background:#eee}tr{page-break-inside:avoid}</style></head><body>'
        . '<h1>' . $e($title) . '</h1><p>' . $e($sub) . '</p>' . $intro . '<table><thead><tr>' . implode('', array_map(fn($h) => '<th>' . $e($h) . '</th>', $head)) . '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $html .= '<tr>' . implode('', array_map(fn($c) => '<td>' . nl2br($e($c)) . '</td>', $r)) . '</tr>';
    }
    $html .= '</tbody></table></body></html>';
    $pdf = new Dompdf\Dompdf(['isRemoteEnabled' => false]);
    $pdf->setPaper('A4', 'landscape');
    ims_pdf_load($pdf, $html);
    $pdf->render();
    ims_brand_pdf($pdf);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $pdf->stream(preg_replace('/[^A-Za-z0-9_-]+/', '-', $file) . '.pdf', ['Attachment' => true]);
    exit;
}
