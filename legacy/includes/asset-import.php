<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| BULK ASSET IMPORT (CSV)
|--------------------------------------------------------------------------
| Used by manage_assets.php:
|   - ?export=assets_template  -> asset_import_template()  (download)
|   - ?export=assets_for_import -> the same file filled with the current assets
|   - POST action=import_assets -> importAssets()           (upload)
|
| asset_code decides what a row does: a code already in the register updates
| that asset, any other code registers a new one. Blank cells never erase
| anything. Only the columns below change; the asset keeps its ID, so its
| assignments, maintenance history and audit records stay with it.
|
| Rows whose first cell starts with "#" (the example row and the notes) are
| ignored. Every row is validated first; by default nothing is saved if any
| row fails, or the administrator can choose to leave failed rows out. All
| rows are saved in one transaction.
*/

const ASSET_IMPORT_COLUMNS = [
    'asset_code'       => 'Asset Code (required, decides which asset the row is)',
    'asset_name'       => 'Asset Name (required for new assets)',
    'category'         => 'Category (required for new assets, must exist)',
    'brand'            => 'Brand',
    'model'            => 'Model',
    'serial_number'    => 'Serial Number (laptops, tablets, phones and other devices)',
    'location'         => 'Location',
    'purchase_date'    => 'Purchase Date (YYYY-MM-DD)',
    'purchase_cost'    => 'Purchase Cost',
    'condition_status' => 'Condition',
    'description'      => 'Description',
];

const ASSET_IMPORT_CONDITIONS = ['New', 'Good', 'Fair', 'Damaged', 'Disposed'];
const ASSET_IMPORT_MAX_ROWS   = 2000;
const ASSET_IMPORT_MAX_BYTES  = 2 * 1024 * 1024;

/** Write the CSV template to $out: header, current assets if given, else an example row, then notes. */
function asset_import_write_template($out, array $categories, array $assets = []): void
{
    $names = array_values(array_filter(array_map(
        static fn(array $c): string => (string)$c['category_name'],
        $categories
    )));

    ims_fputcsv($out, array_keys(ASSET_IMPORT_COLUMNS));
    foreach ($assets as $asset) {
        ims_fputcsv($out, array_map(
            static fn(string $column): string => (string)($asset[$column === 'category' ? 'category_name' : $column] ?? ''),
            array_keys(ASSET_IMPORT_COLUMNS)
        ));
    }
    if (!$assets) {
        ims_fputcsv($out, [
            '#LAP-0001', 'Dell Latitude 5440 Laptop', $names[0] ?? 'Laptops', 'Dell', 'Latitude 5440',
            'SN123456789', 'Main office', date('Y-m-d'), '3500000', 'New', 'Example row: delete it or leave the # in front',
        ]);
    }
    ims_fputcsv($out, ['# Rows starting with # are ignored. Fill in one asset per row below the header.']);
    ims_fputcsv($out, ['# An asset_code already in the register updates that asset. A new asset_code registers a new asset.']);
    ims_fputcsv($out, ['# Blank cells keep what is already recorded. New assets need asset_code, asset_name and category.']);
    ims_fputcsv($out, ['# Each asset_code and serial_number can be used by one asset only.']);
    ims_fputcsv($out, ['# category must be one of: ' . ($names ? implode('; ', $names) : 'add categories under Asset Categories first')]);
    ims_fputcsv($out, ['# condition_status: ' . implode(', ', ASSET_IMPORT_CONDITIONS) . ' (blank = Good for new assets)']);
    ims_fputcsv($out, ['# purchase_date: YYYY-MM-DD (also accepts DD/MM/YYYY). purchase_cost: numbers only, no currency.']);
}

/** Stream the CSV template as a download and stop. */
function asset_import_template(array $categories, array $assets = []): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . ($assets ? 'assets_to_update.csv' : 'assets_import_template.csv') . '"');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel keeps accents
    asset_import_write_template($out, $categories, $assets);
    fclose($out);
    exit;
}

/** Turn a header cell into a column key: "Purchase Date" -> "purchase_date". */
function asset_import_header_key(string $cell): string
{
    $cell = preg_replace('/^\xEF\xBB\xBF/', '', $cell) ?? $cell;
    $key = strtolower(trim($cell));
    $key = preg_replace('/\s*\(.*\)\s*$/', '', $key) ?? $key; // "Asset Code (required)" -> "asset code"
    $key = preg_replace('/[^a-z0-9]+/', '_', $key) ?? $key;
    $key = trim($key, '_');

    $aliases = [
        'code' => 'asset_code', 'name' => 'asset_name', 'category_name' => 'category',
        'asset_location' => 'location', 'serial' => 'serial_number', 'serial_no' => 'serial_number', 'date' => 'purchase_date',
        'cost' => 'purchase_cost', 'price' => 'purchase_cost', 'condition' => 'condition_status',
        'status' => 'condition_status', 'notes' => 'description',
    ];

    return $aliases[$key] ?? $key;
}

/** Normalise a cell: UTF-8, trimmed, export-safety apostrophe removed. */
function asset_import_cell(?string $value): string
{
    $value = (string)$value;
    if ($value !== '' && !mb_check_encoding($value, 'UTF-8')) {
        $value = mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }
    $value = trim($value);

    // Our CSV exports prefix "'" to cells starting with = + - @; undo that.
    if (preg_match("/^'[=+\\-@]/", $value)) {
        $value = substr($value, 1);
    }

    return $value;
}

/** Parse YYYY-MM-DD or DD/MM/YYYY (also DD-MM-YYYY, DD.MM.YYYY, YYYY/MM/DD). Returns Y-m-d or null. */
function asset_import_date(string $value): ?string
{
    foreach (['!Y-m-d', '!d/m/Y', '!d-m-Y', '!d.m.Y', '!Y/m/d'] as $format) {
        $date = DateTimeImmutable::createFromFormat($format, $value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date && (!$errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
            $year = (int)$date->format('Y');
            return ($year >= 1950 && $year <= (int)date('Y') + 1) ? $date->format('Y-m-d') : null;
        }
    }

    return null;
}

/** Parse "1,250,000", "UGX 1 250 000.50" etc. Returns float or null when not a number. */
function asset_import_cost(string $value): ?float
{
    $clean = preg_replace('/[^0-9.\-]/', '', str_replace(',', '', $value)) ?? '';
    if ($clean === '' || !is_numeric($clean)) {
        return null;
    }

    return (float)$clean;
}

/** Store the summary shown under the page header after the redirect. */
function asset_import_report(string $fileName, array $result, bool $saved): void
{
    $lists = [];
    foreach (['updated' => array_column($result['update'], 'note'), 'skipped' => $result['skipped'], 'failed' => $result['errors']] as $name => $lines) {
        $lists[$name] = ['lines' => array_slice($lines, 0, 50), 'more' => max(0, count($lines) - 50)];
    }
    $_SESSION['asset_import_report'] = [
        'file'    => $fileName,
        'saved'   => $saved,
        'created' => $saved ? count($result['create']) : 0,
        'updated' => $saved ? count($result['update']) : 0,
        'skipped' => count($result['skipped']),
        'failed'  => count($result['errors']),
        'waiting' => $saved ? 0 : count($result['create']) + count($result['update']),
        'lists'   => $lists,
    ];
}

/** People write these when a device has no serial number; they are not serial numbers. */
function asset_import_serial(string $value): string
{
    return preg_match('/^(n\/?a|none|nil|null|no serial|unknown|-+)\.?$/i', $value) ? '' : $value;
}

/** The register as the import compares it: assets by code, and who has each serial number. */
function asset_import_register(mysqli $conn): array
{
    $location = asset_location_ready($conn) ? 'location' : "'' AS location";
    $res = $conn->query("SELECT asset_id, asset_code, asset_name, category_id, brand, model, serial_number, $location,
        purchase_date, purchase_cost, condition_status, description, offload_status FROM assets");
    if (!$res) {
        throw new RuntimeException('The asset register could not be read: ' . ims_db_error($conn->error));
    }
    $byCode = $bySerial = [];
    while ($row = $res->fetch_assoc()) {
        $byCode[mb_strtolower(trim((string)$row['asset_code']), 'UTF-8')][] = $row;
        $serial = asset_import_serial(trim((string)$row['serial_number']));
        if ($serial !== '') {
            $bySerial[mb_strtolower($serial, 'UTF-8')][] = ['id' => (int)$row['asset_id'], 'code' => (string)$row['asset_code']];
        }
    }

    // How much text each column takes, so a long value is a row error and not a failed import.
    $lengths = [];
    $res = $conn->query('SHOW COLUMNS FROM assets');
    while ($res && ($column = $res->fetch_assoc())) {
        if (preg_match('/^(?:var)?char\((\d+)\)/i', (string)$column['Type'], $m)) {
            $lengths[$column['Field']] = (int)$m[1];
        }
    }

    return ['codes' => $byCode, 'serials' => $bySerial, 'lengths' => $lengths];
}

/**
 * Read and validate an import file. Returns
 * ['fatal' => ?string, 'create' => rows to add, 'update' => [id, set, note] per changed asset,
 *  'skipped' => per-line messages, 'errors' => per-line messages].
 */
function asset_import_parse(mysqli $conn, string $path): array
{
    $result = ['fatal' => null, 'create' => [], 'update' => [], 'skipped' => [], 'errors' => []];
    $fail = static fn(string $message): array => ['fatal' => $message] + $result;

    $handle = fopen($path, 'rb');
    if (!$handle) {
        return $fail('The uploaded file could not be read.');
    }

    // Excel in some regions saves with ";" instead of ",".
    $firstLine = (string)fgets($handle);
    $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
    rewind($handle);

    $categories = $categoryNames = [];
    foreach (getAssetCategories($conn) as $category) {
        $categories[mb_strtolower(trim((string)$category['category_name']), 'UTF-8')] = (int)$category['category_id'];
        $categoryNames[(int)$category['category_id']] = (string)$category['category_name'];
    }
    $register = asset_import_register($conn);

    $columns = null;
    $lineNo = 0;
    $seenCodes = [];
    $seenSerials = [];
    $dataRows = 0;

    while (($cells = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
        $lineNo++;
        $cells = array_map('asset_import_cell', $cells);

        if (!array_filter($cells, static fn($c) => $c !== '')) {
            continue; // blank line
        }
        if (str_starts_with($cells[0] ?? '', '#')) {
            continue; // example row / notes
        }

        // First non-comment row is the header.
        if ($columns === null) {
            $columns = array_map('asset_import_header_key', $cells);
            if (!in_array('asset_code', $columns, true)) {
                fclose($handle);
                return $fail('The file has no asset_code column. Download the template and keep its header row.');
            }
            continue;
        }

        if (++$dataRows > ASSET_IMPORT_MAX_ROWS) {
            fclose($handle);
            return $fail('The file has more than ' . ASSET_IMPORT_MAX_ROWS . ' assets. Split it into smaller files.');
        }

        $row = array_fill_keys(array_keys(ASSET_IMPORT_COLUMNS), '');
        foreach ($columns as $i => $key) {
            if (isset($row[$key]) && $row[$key] === '') {
                $row[$key] = $cells[$i] ?? '';
            }
        }
        $row['serial_number'] = asset_import_serial($row['serial_number']);

        $rowErrors = [];
        $code = $row['asset_code'];
        $codeKey = mb_strtolower($code, 'UTF-8');
        $matches = $code === '' ? [] : ($register['codes'][$codeKey] ?? []);
        $current = $matches[0] ?? null;

        if ($code === '') {
            $rowErrors[] = 'asset_code is empty';
        } elseif (isset($seenCodes[$codeKey])) {
            $rowErrors[] = "asset code \"{$code}\" is repeated (also on line {$seenCodes[$codeKey]})";
        } else {
            $seenCodes[$codeKey] = $lineNo;
            if (count($matches) > 1) {
                $rowErrors[] = 'the register has ' . count($matches) . " assets with code \"{$code}\"; give each its own code first";
            }
        }

        if (!$current) {
            if ($row['asset_name'] === '') {
                $rowErrors[] = 'asset_name is empty (required for a new asset)';
            }
            if ($row['category'] === '') {
                $rowErrors[] = 'category is empty (required for a new asset)';
            }
        }

        $categoryId = $categories[mb_strtolower($row['category'], 'UTF-8')] ?? 0;
        if ($row['category'] !== '' && $categoryId === 0) {
            $rowErrors[] = "category \"{$row['category']}\" does not exist";
        }

        foreach (['asset_code' => 100, 'asset_name' => 255, 'brand' => 255, 'model' => 255, 'serial_number' => 255, 'location' => 150] as $field => $max) {
            $max = min($max, $register['lengths'][$field] ?? $max);
            if (mb_strlen($row[$field]) > $max) {
                $rowErrors[] = "{$field} is longer than {$max} characters";
            }
        }

        // One serial number belongs to one asset, in the register and in this file.
        if ($row['serial_number'] !== '') {
            $serialKey = mb_strtolower($row['serial_number'], 'UTF-8');
            $own = $current && $serialKey === mb_strtolower(asset_import_serial(trim((string)$current['serial_number'])), 'UTF-8');
            $others = array_filter($register['serials'][$serialKey] ?? [], static fn(array $a): bool => !$current || $a['id'] !== (int)$current['asset_id']);
            if (isset($seenSerials[$serialKey])) {
                $rowErrors[] = "serial number \"{$row['serial_number']}\" is repeated (also on line {$seenSerials[$serialKey]})";
            } elseif ($others && !$own) {
                $rowErrors[] = "serial number \"{$row['serial_number']}\" already belongs to asset " . reset($others)['code'];
            }
            $seenSerials[$serialKey] ??= $lineNo;
        }

        $condition = '';
        if ($row['condition_status'] !== '') {
            $match = array_values(array_filter(
                ASSET_IMPORT_CONDITIONS,
                static fn($c) => strcasecmp($c, $row['condition_status']) === 0
            ));
            if ($match) {
                $condition = $match[0];
            } else {
                $rowErrors[] = "condition \"{$row['condition_status']}\" must be one of " . implode(', ', ASSET_IMPORT_CONDITIONS);
            }
        }

        $purchaseDate = null;
        if ($row['purchase_date'] !== '') {
            $purchaseDate = asset_import_date($row['purchase_date']);
            if ($purchaseDate === null) {
                $rowErrors[] = "purchase_date \"{$row['purchase_date']}\" is not a valid date (use YYYY-MM-DD)";
            }
        }

        $cost = null;
        if ($row['purchase_cost'] !== '') {
            $cost = asset_import_cost($row['purchase_cost']);
            if ($cost === null || $cost < 0) {
                $rowErrors[] = "purchase_cost \"{$row['purchase_cost']}\" is not a valid amount";
            }
        }

        $label = 'Line ' . $lineNo . ($code !== '' ? " ({$code})" : '') . ': ';
        if ($rowErrors) {
            $result['errors'][] = $label . implode('; ', $rowErrors) . '.';
            continue;
        }

        if (!$current) {
            $result['create'][] = [
                'category_id'      => $categoryId,
                'purchase_date'    => $purchaseDate,
                'purchase_cost'    => $cost ?? 0.0,
                'condition_status' => $condition ?: 'Good',
            ] + $row;
            continue;
        }

        if (($current['offload_status'] ?? '') === 'Offloaded') {
            $result['skipped'][] = $label . 'this asset has been offloaded, so it was not changed.';
            continue;
        }

        // Only what the file fills in and the register does not already say.
        $set = $changes = [];
        foreach (['asset_name', 'brand', 'model', 'serial_number', 'location', 'description'] as $field) {
            if ($row[$field] !== '' && $row[$field] !== trim((string)$current[$field])) {
                $set[$field] = $row[$field];
                $changes[] = str_replace('_', ' ', $field);
            }
        }
        if ($categoryId > 0 && $categoryId !== (int)$current['category_id']) {
            $set['category_id'] = $categoryId;
            $changes[] = 'category to ' . $categoryNames[$categoryId];
        }
        if ($condition !== '' && $condition !== (string)$current['condition_status']) {
            $set['condition_status'] = $condition;
            $changes[] = 'condition to ' . $condition;
        }
        if ($purchaseDate !== null && $purchaseDate !== substr((string)$current['purchase_date'], 0, 10)) {
            $set['purchase_date'] = $purchaseDate;
            $changes[] = 'purchase date';
        }
        if ($cost !== null && ($current['purchase_cost'] === null || abs($cost - (float)$current['purchase_cost']) >= 0.005)) {
            $set['purchase_cost'] = $cost;
            $changes[] = 'purchase cost';
        }

        if ($set) {
            $result['update'][] = ['id' => (int)$current['asset_id'], 'code' => $code, 'set' => $set, 'note' => $code . ': ' . implode(', ', $changes) . '.'];
        } else {
            $result['skipped'][] = $label . 'nothing to change.';
        }
    }
    fclose($handle);

    if ($columns === null) {
        return $fail('The file is empty. Download the template, add your assets below the header row and upload it again.');
    }
    if ($dataRows === 0) {
        return $fail('No assets found in the file. Add one asset per row below the header row.');
    }

    return $result;
}

/** Add validated rows and update existing assets in one transaction (all or nothing). Throws on failure. */
function asset_import_save(mysqli $conn, array $create, array $update, int $currentUserId): void
{
    $now = asset_now();
    if (!asset_location_ready($conn)) { // may add the column, which must not happen inside the transaction
        foreach ([...$create, ...array_column($update, 'set')] as $a) {
            if (($a['location'] ?? '') !== '') {
                throw new RuntimeException('Locations cannot be saved yet. Ask an administrator to run database/migrations/2026_12_31_asset_audit.sql.');
            }
        }
    }

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("
            INSERT INTO assets
                (asset_code, asset_name, category_id, brand, model, serial_number,
                 purchase_date, purchase_cost, condition_status, availability_status,
                 description, created_by, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Available', ?, ?, ?)
        ");
        if (!$stmt) {
            throw new RuntimeException('Failed to prepare the new assets: ' . ims_db_error($conn->error));
        }
        foreach ($create as $a) {
            $stmt->bind_param(
                'ssissssdssis',
                $a['asset_code'],
                $a['asset_name'],
                $a['category_id'],
                $a['brand'],
                $a['model'],
                $a['serial_number'],
                $a['purchase_date'],
                $a['purchase_cost'],
                $a['condition_status'],
                $a['description'],
                $currentUserId,
                $now
            );
            if (!$stmt->execute()) {
                throw new RuntimeException("Could not save asset {$a['asset_code']}: " . ims_db_error($stmt->error));
            }
            if (asset_save_location($conn, (int)$stmt->insert_id, $a['location']) !== '') {
                throw new RuntimeException("Could not save the location of asset {$a['asset_code']}.");
            }
        }
        $stmt->close();

        foreach ($update as $a) {
            // Column names come from asset_import_parse(), never from the file.
            $values = array_values($a['set']);
            $types = implode('', array_map(static fn($v): string => is_int($v) ? 'i' : (is_float($v) ? 'd' : 's'), $values));
            $stmt = $conn->prepare('UPDATE assets SET ' . implode(' = ?, ', array_keys($a['set'])) . ' = ?, updated_at = ? WHERE asset_id = ?');
            if (!$stmt) {
                throw new RuntimeException("Could not update asset {$a['code']}: " . ims_db_error($conn->error));
            }
            $stmt->bind_param($types . 'si', ...[...$values, $now, $a['id']]);
            if (!$stmt->execute()) {
                throw new RuntimeException("Could not update asset {$a['code']}: " . ims_db_error($stmt->error));
            }
            $stmt->close();
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/* ----------------------------------------------
   IMPORT HANDLER (POST action=import_assets)
---------------------------------------------- */

function importAssets(mysqli $conn, int $currentUserId, bool $isAssetManager): never
{
    if (!$isAssetManager) {
        asset_flash('error', 'Access denied.');
        redirect_to_assets();
    }

    $file = $_FILES['assets_file'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
        $code = is_array($file) ? (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        asset_flash('error', $code === UPLOAD_ERR_NO_FILE
            ? 'Choose a CSV file to import.'
            : 'The file could not be uploaded (error ' . $code . '). Try again or use a smaller file.');
        redirect_to_assets();
    }

    $fileName = basename((string)($file['name'] ?? 'assets.csv'));
    if (strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== 'csv') {
        asset_flash('error', 'Upload a .csv file. In Excel use File > Save As > CSV UTF-8 (Comma delimited).');
        redirect_to_assets();
    }
    if ((int)$file['size'] > ASSET_IMPORT_MAX_BYTES) {
        asset_flash('error', 'The file is larger than 2 MB. Split it into smaller files.');
        redirect_to_assets();
    }

    // One import at a time, so two people cannot both register the same new code.
    $lock = $conn->query("SELECT GET_LOCK('ims_asset_import', 10)");
    if (!$lock || (int)($lock->fetch_row()[0] ?? 0) !== 1) {
        asset_flash('error', 'Another import is running. Try again in a minute.');
        redirect_to_assets();
    }

    try {
        $result = asset_import_parse($conn, (string)$file['tmp_name']);
    } catch (Throwable $e) {
        asset_flash('error', 'Nothing was imported. ' . $e->getMessage());
        redirect_to_assets();
    }
    if ($result['fatal'] !== null) {
        asset_flash('error', $result['fatal']);
        redirect_to_assets();
    }

    $failed = count($result['errors']);
    if ($failed && empty($_POST['skip_invalid'])) {
        asset_import_report($fileName, $result, false);
        asset_flash('error', 'Nothing was imported: ' . $failed . ' row(s) need fixing. Correct them and upload again, or tick "Leave out rows with errors".');
        redirect_to_assets();
    }

    if ($result['create'] || $result['update']) {
        try {
            asset_import_save($conn, $result['create'], $result['update'], $currentUserId);
        } catch (Throwable $e) {
            asset_flash('error', 'Import cancelled, nothing was saved. ' . $e->getMessage());
            redirect_to_assets();
        }
    }
    $conn->query("SELECT RELEASE_LOCK('ims_asset_import')");

    $summary = count($result['create']) . ' created, ' . count($result['update']) . ' updated, ' . count($result['skipped']) . ' skipped, ' . $failed . ' failed';
    if (function_exists('log_action')) {
        $codes = implode(', ', array_column($result['update'], 'code'));
        log_action($currentUserId, 'Import Assets', 'assets', 0, "$fileName: $summary" . ($codes !== '' ? '. Updated: ' . mb_strimwidth($codes, 0, 1000, '...') : ''));
    }

    asset_import_report($fileName, $result, true);
    $done = $result['create'] || $result['update'];
    asset_flash($done || !$failed ? 'success' : 'error', $done ? "Import finished: $summary." : "Nothing was changed: $summary.");
    redirect_to_assets();
}
