<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| ANNUAL ASSET AUDIT
|--------------------------------------------------------------------------
| One audit per year. Starting it copies every asset still in use into
| asset_audit_items, so the report keeps saying what the register said then.
| Each asset is marked Found or Missing, with where it is, its condition and
| its serial number. The register itself only changes when the audit is
| completed, and only if the person completing it asks for that.
*/

require_once __DIR__ . '/asset-location.php';

const AAU_RESULTS = ['Not checked', 'Found', 'Missing'];
const AAU_CONDITIONS = ['New', 'Good', 'Fair', 'Damaged'];
const AAU_PER_PAGE = 25;

/** A message for the person using the page, as opposed to a technical failure. */
final class AauMessage extends RuntimeException
{
}

/** Run a statement; throws when it fails. */
function aau_run(mysqli $conn, string $sql, string $types = '', array $values = []): mysqli_stmt
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException($conn->error);
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$values);
    }
    if (!$stmt->execute()) {
        throw new RuntimeException($stmt->error);
    }

    return $stmt;
}

function aau_rows(mysqli $conn, string $sql, string $types = '', array $values = []): array
{
    $stmt = aau_run($conn, $sql, $types, $values);
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}

/** Create the tables the first time, from the migration. */
function aau_ready(mysqli $conn): bool
{
    if (!asset_location_ready($conn)) {
        return false;
    }
    $have = $conn->query("SHOW TABLES LIKE 'asset_audit_items'");
    if ($have && $have->num_rows > 0) {
        return true;
    }
    $sql = (string)@file_get_contents(dirname(__DIR__, 2) . '/database/migrations/2026_12_31_asset_audit.sql');
    preg_match_all('/CREATE TABLE.*?;/s', $sql, $found);
    foreach ($found[0] as $create) {
        if (!$conn->query($create)) {
            error_log('Asset audit tables: ' . $conn->error);
            return false;
        }
    }

    return count($found[0]) === 2;
}

/** Every audit, newest year first, with its counts. */
function aau_list(mysqli $conn): array
{
    return aau_rows($conn, "
        SELECT a.*, s.full_name AS started_name, c.full_name AS completed_name,
               COUNT(i.item_id) AS total,
               COALESCE(SUM(i.result = 'Found'), 0) AS found,
               COALESCE(SUM(i.result = 'Missing'), 0) AS missing,
               COALESCE(SUM(i.result = 'Not checked'), 0) AS unchecked
          FROM asset_audits a
          LEFT JOIN asset_audit_items i ON i.audit_id = a.audit_id
          LEFT JOIN users s ON s.user_id = a.started_by
          LEFT JOIN users c ON c.user_id = a.completed_by
         GROUP BY a.audit_id, s.full_name, c.full_name
         ORDER BY a.audit_year DESC");
}

function aau_get(mysqli $conn, int $auditId): ?array
{
    return aau_rows($conn, '
        SELECT a.*, s.full_name AS started_name, c.full_name AS completed_name
          FROM asset_audits a
          LEFT JOIN users s ON s.user_id = a.started_by
          LEFT JOIN users c ON c.user_id = a.completed_by
         WHERE a.audit_id = ?', 'i', [$auditId])[0] ?? null;
}

/** The assets of an audit in report order. */
function aau_items(mysqli $conn, int $auditId): array
{
    $items = aau_rows($conn, "
        SELECT i.*, u.full_name AS checked_name
          FROM asset_audit_items i
          LEFT JOIN users u ON u.user_id = i.checked_by
         WHERE i.audit_id = ?", 'i', [$auditId]);
    // Chair 2 before Chair 10.
    $key = static fn(array $i): string => $i['category_name'] . "\x1f" . $i['asset_name'] . "\x1f" . $i['asset_code'];
    usort($items, static fn(array $a, array $b): int => strnatcasecmp($key($a), $key($b)) ?: $a['item_id'] <=> $b['item_id']);

    return $items;
}

/** Copy assets in use that this audit does not have yet. Returns how many were added. */
function aau_add_assets(mysqli $conn, int $auditId): int
{
    $stmt = aau_run($conn, "
        INSERT IGNORE INTO asset_audit_items
            (audit_id, asset_id, asset_code, asset_name, category_name, serial_number, location,
             condition_status, assigned_to, purchase_cost)
        SELECT ?, a.asset_id, a.asset_code, a.asset_name, c.category_name, a.serial_number, a.location,
               a.condition_status,
               (SELECT u.full_name FROM asset_assignments s JOIN users u ON u.user_id = s.staff_id
                 WHERE s.asset_id = a.asset_id AND s.status = 'Assigned' ORDER BY s.assignment_id DESC LIMIT 1),
               COALESCE(a.purchase_cost, 0)
          FROM assets a
          LEFT JOIN asset_categories c ON c.category_id = a.category_id
         WHERE " . aau_in_use(), 'i', [$auditId]);
    $added = $stmt->affected_rows;
    $stmt->close();

    return $added;
}

/** Offloaded and disposed assets are not audited. */
function aau_in_use(): string
{
    return "COALESCE(a.offload_status, '') <> 'Offloaded' AND COALESCE(a.availability_status, '') <> 'Disposed'";
}

/** Assets registered since the audit started. */
function aau_new_count(mysqli $conn, int $auditId): int
{
    return (int)aau_rows($conn, '
        SELECT COUNT(*) AS n FROM assets a
         WHERE ' . aau_in_use() . '
           AND NOT EXISTS (SELECT 1 FROM asset_audit_items i WHERE i.audit_id = ? AND i.asset_id = a.asset_id)', 'i', [$auditId])[0]['n'];
}

/** Start the audit of a year. Returns its ID. */
function aau_start(mysqli $conn, int $year, string $notes, int $userId): int
{
    if ($year < 2000 || $year > (int)date('Y') + 1) {
        throw new AauMessage('Choose a valid year.');
    }
    if (aau_rows($conn, 'SELECT audit_id FROM asset_audits WHERE audit_year = ?', 'i', [$year])) {
        throw new AauMessage("The $year audit already exists. Open it from the list.");
    }

    $conn->begin_transaction();
    try {
        $stmt = aau_run($conn, "INSERT INTO asset_audits (audit_year, notes, started_by, started_at) VALUES (?, NULLIF(?, ''), ?, ?)",
            'isis', [$year, mb_substr($notes, 0, 2000), $userId, date('Y-m-d H:i:s')]);
        $auditId = (int)$stmt->insert_id;
        $stmt->close();
        if (aau_add_assets($conn, $auditId) < 1) {
            throw new AauMessage('There are no assets in use to audit yet.');
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    return $auditId;
}

/** Lock an audit for a change; it must have the given status. Call inside a transaction. */
function aau_lock(mysqli $conn, int $auditId, string $status = 'Open'): array
{
    $audit = aau_rows($conn, 'SELECT * FROM asset_audits WHERE audit_id = ? FOR UPDATE', 'i', [$auditId])[0] ?? null;
    if (!$audit) {
        throw new AauMessage('That audit no longer exists.');
    }
    if ($audit['status'] !== $status) {
        throw new AauMessage($status === 'Open' ? 'This audit is completed and can no longer be changed.' : 'This audit is still open.');
    }

    return $audit;
}

/** What the form shows for an asset: what was found, or the register's details before it is checked. */
function aau_form_values(array $item): array
{
    $found = $item['result'] === 'Found';

    return [
        'result'    => (string)$item['result'],
        'location'  => (string)($found ? $item['found_location'] : $item['location']),
        'condition' => (string)($found ? $item['found_condition'] : (in_array($item['condition_status'], AAU_CONDITIONS, true) ? $item['condition_status'] : 'Good')),
        'serial'    => (string)($found ? $item['found_serial'] : $item['serial_number']),
        'remarks'   => (string)$item['remarks'],
    ];
}

/** Marks what a row showed when the page was opened, so an old page never undoes someone else's check. */
function aau_stamp(array $values): string
{
    return md5(implode("\x1f", $values));
}

/**
 * Save one page of checks. Only rows changed on the form are written.
 * Returns [saved, asset codes someone else changed in the meantime].
 */
function aau_save(mysqli $conn, int $auditId, array $posted, int $userId): array
{
    $saved = 0;
    $clashes = [];
    $conn->begin_transaction();
    try {
        aau_lock($conn, $auditId);
        foreach (array_slice($posted, 0, 200, true) as $itemId => $row) {
            $item = is_array($row) ? (aau_rows($conn, 'SELECT * FROM asset_audit_items WHERE item_id = ? AND audit_id = ?', 'ii', [(int)$itemId, $auditId])[0] ?? null) : null;
            if (!$item) {
                continue;
            }
            $text = static fn(string $name, int $max): string => mb_substr(trim((string)(is_scalar($row[$name] ?? '') ? ($row[$name] ?? '') : '')), 0, $max);
            $new = [
                'result'    => in_array($row['result'] ?? '', AAU_RESULTS, true) ? $row['result'] : 'Not checked',
                'location'  => $text('location', 150),
                'condition' => in_array($row['condition'] ?? '', AAU_CONDITIONS, true) ? $row['condition'] : 'Good',
                'serial'    => $text('serial', 100),
                'remarks'   => $text('remarks', 500),
            ];
            $was = $text('was', 32);
            if (aau_stamp($new) === $was) {
                continue; // not touched on this form
            }
            $now = aau_form_values($item);
            if ($new === $now) {
                continue;
            }
            if (aau_stamp($now) !== $was) {
                $clashes[] = (string)($item['asset_code'] ?: $item['asset_name']);
                continue;
            }
            // Typing a location or serial number without choosing a result means it was found.
            if ($new['result'] === 'Not checked' && $now['result'] === 'Not checked'
                && [$new['location'], $new['condition'], $new['serial']] !== [$now['location'], $now['condition'], $now['serial']]) {
                $new['result'] = 'Found';
            }
            $found = $new['result'] === 'Found';
            $checked = $new['result'] !== 'Not checked';
            aau_run($conn, "
                UPDATE asset_audit_items
                   SET result = ?, found_location = NULLIF(?, ''), found_condition = NULLIF(?, ''), found_serial = NULLIF(?, ''),
                       remarks = NULLIF(?, ''), checked_by = ?, checked_at = ?
                 WHERE item_id = ?", 'sssssisi', [
                $new['result'], $found ? $new['location'] : '', $found ? $new['condition'] : '', $found ? $new['serial'] : '',
                $new['remarks'], $checked ? $userId : null, $checked ? date('Y-m-d H:i:s') : null, (int)$item['item_id'],
            ])->close();
            $saved++;
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    return [$saved, $clashes];
}

/** Close an audit; optionally copy what was found into the asset register. Returns assets updated. */
function aau_complete(mysqli $conn, int $auditId, bool $updateRegister, int $userId): int
{
    $updated = 0;
    $now = date('Y-m-d H:i:s');
    $conn->begin_transaction();
    try {
        aau_lock($conn, $auditId);
        if ($updateRegister) {
            foreach (aau_items($conn, $auditId) as $item) {
                if ($item['result'] !== 'Found') {
                    continue;
                }
                $set = $values = [];
                // Only what the audit found to be different, so later edits to other details stay.
                foreach (['location' => 'found_location', 'serial_number' => 'found_serial', 'condition_status' => 'found_condition'] as $column => $foundColumn) {
                    $value = trim((string)$item[$foundColumn]);
                    if ($value !== '' && $value !== trim((string)$item[$column])) {
                        $set[] = "$column = ?";
                        $values[] = $value;
                    }
                }
                if ($set) {
                    $stmt = aau_run($conn, 'UPDATE assets SET ' . implode(', ', $set) . ', updated_at = ? WHERE asset_id = ?',
                        str_repeat('s', count($values)) . 'si', [...$values, $now, (int)$item['asset_id']]);
                    $updated += $stmt->affected_rows;
                    $stmt->close();
                }
            }
        }
        aau_run($conn, "UPDATE asset_audits SET status = 'Completed', completed_by = ?, completed_at = ? WHERE audit_id = ?", 'isi', [$userId, $now, $auditId])->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    return $updated;
}

function aau_reopen(mysqli $conn, int $auditId): void
{
    $conn->begin_transaction();
    try {
        aau_lock($conn, $auditId, 'Completed');
        aau_run($conn, "UPDATE asset_audits SET status = 'Open', completed_by = NULL, completed_at = NULL WHERE audit_id = ?", 'i', [$auditId])->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/** Remove an audit started by mistake: only while nothing has been checked. */
function aau_cancel(mysqli $conn, int $auditId): void
{
    $conn->begin_transaction();
    try {
        aau_lock($conn, $auditId);
        if (aau_rows($conn, "SELECT item_id FROM asset_audit_items WHERE audit_id = ? AND (result <> 'Not checked' OR remarks IS NOT NULL) LIMIT 1", 'i', [$auditId])) {
            throw new AauMessage('This audit has checks recorded, so it cannot be cancelled.');
        }
        aau_run($conn, 'DELETE FROM asset_audit_items WHERE audit_id = ?', 'i', [$auditId])->close();
        aau_run($conn, 'DELETE FROM asset_audits WHERE audit_id = ?', 'i', [$auditId])->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/** What needs attention about one checked asset, in words. */
function aau_issues(array $item): array
{
    if ($item['result'] === 'Missing') {
        return ['Missing'];
    }
    if ($item['result'] !== 'Found') {
        return [];
    }
    $same = static fn(mixed $a, mixed $b): bool => strcasecmp(trim((string)$a), trim((string)$b)) === 0;
    $issues = [];
    if ($item['found_condition'] === 'Damaged') {
        $issues[] = 'Damaged';
    }
    if (trim((string)$item['location']) !== '' && !$same($item['location'], $item['found_location'])) {
        $issues[] = trim((string)$item['found_location']) === '' ? 'Location not confirmed' : 'Different location';
    }
    if (trim((string)$item['serial_number']) !== '' && !$same($item['serial_number'], $item['found_serial'])) {
        $issues[] = 'Different serial number';
    }
    if (trim((string)$item['found_serial']) === '' && trim((string)$item['serial_number']) === '' && asset_needs_serial($item['category_name'], $item['asset_name'])) {
        $issues[] = 'No serial number';
    }

    return $issues;
}

/** Totals of an audit, overall and by category. */
function aau_summary(array $items): array
{
    $blank = ['total' => 0, 'found' => 0, 'missing' => 0, 'unchecked' => 0, 'damaged' => 0, 'cost' => 0.0, 'missing_cost' => 0.0];
    $all = $blank + ['attention' => 0];
    $categories = [];
    foreach ($items as $item) {
        $name = trim((string)$item['category_name']) ?: 'No category';
        $categories[$name] ??= $blank;
        $key = ['Found' => 'found', 'Missing' => 'missing'][$item['result']] ?? 'unchecked';
        foreach ([&$all, &$categories[$name]] as &$sum) {
            $sum['total']++;
            $sum[$key]++;
            $sum['damaged'] += $item['result'] === 'Found' && $item['found_condition'] === 'Damaged' ? 1 : 0;
            $sum['cost'] += (float)$item['purchase_cost'];
            $sum['missing_cost'] += $key === 'missing' ? (float)$item['purchase_cost'] : 0;
        }
        unset($sum);
        $all['attention'] += aau_issues($item) ? 1 : 0;
    }
    $all['checked_percent'] = $all['total'] ? (int)floor(100 * ($all['total'] - $all['unchecked']) / $all['total']) : 0;

    return ['all' => $all, 'categories' => $categories];
}

/** Every asset of the audit as a CSV download. */
function aau_export_csv(array $audit, array $items): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="asset_audit_' . (int)$audit['audit_year'] . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    ims_fputcsv($out, ['Asset Number', 'Asset', 'Category', 'Assigned To', 'Cost (UGX)', 'Result', 'Registered Location', 'Location Found',
        'Registered Serial Number', 'Serial Number Found', 'Registered Condition', 'Condition Found', 'Needs Attention', 'Remarks', 'Checked By', 'Checked On']);
    foreach ($items as $i) {
        ims_fputcsv($out, [$i['asset_code'], $i['asset_name'], $i['category_name'], $i['assigned_to'], $i['purchase_cost'], $i['result'], $i['location'], $i['found_location'],
            $i['serial_number'], $i['found_serial'], $i['condition_status'], $i['found_condition'], implode('; ', aau_issues($i)), $i['remarks'], $i['checked_name'], $i['checked_at']]);
    }
    fclose($out);
    exit;
}

/** The audit report as a branded PDF. */
function aau_export_pdf(array $audit, array $items): never
{
    foreach ([dirname(__DIR__) . '/vendor/autoload.php', dirname(__DIR__, 2) . '/vendor/autoload.php'] as $autoload) {
        if (is_file($autoload)) {
            require_once $autoload;
            break;
        }
    }
    require_once __DIR__ . '/pdf-branding.php';

    $h = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $or = static fn(mixed $v): string => trim((string)$v) !== '' ? $h($v) : '-';
    $day = static fn(mixed $v): string => $v ? date('d M Y', (int)strtotime((string)$v)) : '-';
    $table = static function (array $heads, array $rows, string $empty = 'None.'): string {
        if (!$rows) {
            return '<p class="muted">' . $empty . '</p>';
        }
        return '<table><thead><tr><th>' . implode('</th><th>', $heads) . '</th></tr></thead><tbody><tr>'
            . implode('</tr><tr>', array_map(static fn(array $r): string => '<td>' . implode('</td><td>', $r) . '</td>', $rows)) . '</tr></tbody></table>';
    };
    $done = $audit['status'] === 'Completed';
    $sum = aau_summary($items);
    $all = $sum['all'];
    $money = static fn(float $v): string => number_format($v, 2);

    $categoryRows = [];
    foreach ($sum['categories'] as $name => $c) {
        $categoryRows[] = [$h($name), $c['total'], $c['found'], $c['missing'], $c['unchecked'], $c['damaged'], $money($c['cost']), $money($c['missing_cost'])];
    }
    $categoryRows[] = array_map(static fn($v): string => "<strong>$v</strong>",
        ['Total', $all['total'], $all['found'], $all['missing'], $all['unchecked'], $all['damaged'], $money($all['cost']), $money($all['missing_cost'])]);

    $attention = $list = [];
    foreach ($items as $i) {
        if ($issues = aau_issues($i)) {
            $attention[] = [$or($i['asset_code']), $or($i['asset_name']), $h(implode(', ', $issues)), $or($i['location']), $or($i['found_location']),
                $or($i['serial_number']), $or($i['found_serial']), $or($i['assigned_to']), $or($i['remarks'])];
        }
        $list[] = [$or($i['asset_code']), $or($i['asset_name']), $or($i['category_name']), $or($i['found_serial'] ?: $i['serial_number']),
            $or($i['found_location'] ?: $i['location']), $or($i['assigned_to']), $or($i['found_condition'] ?: $i['condition_status']), $h($i['result']), $or($i['checked_name'])];
    }

    $html = '<html><head><meta charset="UTF-8"><style>
        body{font-family:DejaVu Sans,sans-serif;font-size:9px;color:#222}
        h2{color:#ff5722;margin:0 0 4px;font-size:17px} h3{font-size:12px;margin:16px 0 6px}
        .muted{color:#555;font-size:9px;margin:0 0 6px} .draft{color:#b91c1c;font-weight:bold}
        table{width:100%;border-collapse:collapse} th{background:#ff5722;color:#fff;padding:4px;text-align:left}
        td{border:1px solid #ddd;padding:4px;vertical-align:top;word-wrap:break-word} tr{page-break-inside:avoid}
        .sign{margin-top:26px;page-break-inside:avoid} .sign td{border:none;width:33%;padding-top:26px}
        </style></head><body>
        <h2>Annual Asset Audit Report ' . (int)$audit['audit_year'] . '</h2>
        <p class="muted">' . ($done ? 'Completed ' . $day($audit['completed_at']) . ' by ' . $or($audit['completed_name'])
            : '<span class="draft">DRAFT: this audit is still in progress</span>')
        . '. Started ' . $day($audit['started_at']) . ' by ' . $or($audit['started_name']) . '. Printed ' . date('d M Y, h:i A') . '.</p>'
        . (trim((string)$audit['notes']) !== '' ? '<p>' . nl2br($h($audit['notes'])) . '</p>' : '')
        . '<h3>Summary</h3><p>' . number_format($all['total']) . ' assets were listed for this audit and ' . $all['checked_percent'] . '% have been checked: '
        . number_format($all['found']) . ' found, ' . number_format($all['missing']) . ' missing and ' . number_format($all['unchecked']) . ' not checked. '
        . number_format($all['attention']) . ' need attention. Costs are the recorded purchase costs in UGX.</p>'
        . $table(['Category', 'Assets', 'Found', 'Missing', 'Not checked', 'Damaged', 'Cost', 'Cost of missing'], $categoryRows)
        . '<h3>Assets that need attention</h3>'
        . $table(['Asset No.', 'Asset', 'Issue', 'Registered location', 'Location found', 'Registered serial', 'Serial found', 'Assigned to', 'Remarks'], $attention)
        . '<h3>All assets</h3>'
        . $table(['Asset No.', 'Asset', 'Category', 'Serial number', 'Location', 'Assigned to', 'Condition', 'Result', 'Checked by'], $list)
        . '<table class="sign"><tr><td>Prepared by: ______________________<br><br>Date: ______________</td><td>Reviewed by: ______________________<br><br>Date: ______________</td>
        <td>Approved by: ______________________<br><br>Date: ______________</td></tr></table></body></html>';

    $options = new Dompdf\Options();
    $options->set('defaultFont', 'DejaVu Sans');
    $pdf = new Dompdf\Dompdf($options);
    ims_pdf_load($pdf, $html);
    $pdf->setPaper('A4', 'landscape');
    $pdf->render();
    ims_brand_pdf($pdf);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $pdf->stream('asset_audit_report_' . (int)$audit['audit_year'] . '.pdf', ['Attachment' => true]);
    exit;
}
