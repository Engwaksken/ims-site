<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Enterprise-Level Data (page: legacy/enterprise-data.php)
|--------------------------------------------------------------------------
| One row per company and reporting period, with the columns of the
| "Enterprise Level Data.xlsx" workbook in the same order. Staff fill it in
| on the page or upload a workbook; the export has the same layout, so a
| file can be downloaded, filled in and uploaded again.
*/

if (!function_exists('ed_fields')) {
    define('ED_TABLE', 'enterprise_level_data');

    /** Year column => the figure it belongs to. */
    define('ED_FIGURES', [
        'revenue_year' => 'revenue_usd',
        'full_time_year' => 'full_time',
        'part_time_year' => 'part_time',
        'finance_year' => 'finance_mobilised',
        'seeking_year' => 'seeking_finance',
    ]);

    /**
     * Columns in workbook order: key => [heading, type, form section].
     * Types: text, choice, year (of the figure after it), start_year, date,
     * money, count.
     */
    function ed_fields(): array
    {
        return [
            'program_name'       => ['Program/Project Name', 'text', 'Company'],
            'company_name'       => ['Company Name', 'text', 'Company'],
            'location'           => ['Location', 'text', 'Company'],
            'region'             => ['Region', 'choice', 'Company'],
            'sector'             => ['Sector', 'choice', 'Company'],
            'business_type'      => ['Existing Business or Idea', 'choice', 'Company'],
            'gender_inclusion'   => ['Gender inclusion', 'choice', 'Company'],
            'startup_year'       => ['Enterprise Start-up Year', 'start_year', 'Company'],
            'date_formalized'    => ['Date formalized (if applicable)', 'date', 'Company'],
            'service_line'       => ['Partner Service Line', 'choice', 'Support received'],
            'intervention_start' => ['Intervention start date', 'date', 'Support received'],
            'intervention_end'   => ['Intervention end date', 'date', 'Support received'],
            'revenue_year'       => ['Year', 'year', 'Yearly figures'],
            'revenue_usd'        => ['Revenues of Enterprises Assisted (USD)', 'money', 'Yearly figures'],
            'full_time_year'     => ['Year', 'year', 'Yearly figures'],
            'full_time'          => ['Enterprise Full-Time Employees', 'count', 'Yearly figures'],
            'part_time_year'     => ['Year', 'year', 'Yearly figures'],
            'part_time'          => ['Enterprise Part-Time Employees', 'count', 'Yearly figures'],
            'finance_year'       => ['Year', 'year', 'Yearly figures'],
            'finance_mobilised'  => ['External Finances Mobilised', 'money', 'Yearly figures'],
            'seeking_year'       => ['Year', 'year', 'Yearly figures'],
            'seeking_finance'    => ['Seeking external finance?', 'choice', 'Yearly figures'],
            'reporting_status'   => ['Reporting status', 'choice', 'General'],
        ];
    }

    /** Lists offered for the choice columns (from the workbook). */
    function ed_choices(): array
    {
        return [
            'region' => ['Central Region', 'Northern Region', 'South Western Region', 'Eastern Region'],
            'sector' => ['Agriculture', 'Agro-processing', 'Manufacturing', 'Construction and real estate',
                'Mining, oil and gas', 'Wholesale and retail trade', 'Transport and logistics',
                'Tourism and hospitality', 'Financial services', 'Education and Training', 'Health',
                'Energy, water and environment', 'Creative and personal services', 'AI- Technology'],
            'business_type' => ['Existing Business', 'Idea'],
            'gender_inclusion' => ['Yes', 'No'],
            'service_line' => ['Ideation stage', 'Early stage', 'Growth Stage', 'Scale Stage', 'Maturity'],
            'seeking_finance' => ['Yes', 'No'],
            'reporting_status' => ['Active', 'In-Active', 'Unknown (did not respond)'],
        ];
    }

    /** The years a figure can be reported for. */
    function ed_years(): array
    {
        return range(2019, max(2030, (int)date('Y') + 1));
    }

    function ed_ensure_schema(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }
        // Keep in step with database/migrations/2026_12_17_enterprise_level_data.sql
        try {
            $ready = (bool)$conn->query(
                "CREATE TABLE IF NOT EXISTS enterprise_level_data (
                    record_id INT AUTO_INCREMENT PRIMARY KEY,
                    program_name VARCHAR(190) NOT NULL,
                    company_name VARCHAR(190) NOT NULL,
                    location VARCHAR(190) NULL,
                    region VARCHAR(50) NULL,
                    sector VARCHAR(50) NULL,
                    business_type VARCHAR(50) NULL,
                    gender_inclusion VARCHAR(50) NULL,
                    startup_year SMALLINT NULL,
                    date_formalized DATE NULL,
                    service_line VARCHAR(50) NULL,
                    intervention_start DATE NULL,
                    intervention_end DATE NULL,
                    revenue_year SMALLINT NULL,
                    revenue_usd DECIMAL(18,2) NULL,
                    full_time_year SMALLINT NULL,
                    full_time INT NULL,
                    part_time_year SMALLINT NULL,
                    part_time INT NULL,
                    finance_year SMALLINT NULL,
                    finance_mobilised DECIMAL(18,2) NULL,
                    seeking_year SMALLINT NULL,
                    seeking_finance VARCHAR(50) NULL,
                    reporting_status VARCHAR(50) NULL,
                    created_by INT NULL,
                    updated_by INT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                    KEY idx_eld_company (company_name),
                    KEY idx_eld_program (program_name)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } catch (Throwable $e) {
            $ready = false;
        }
        if (!$ready) {
            error_log('enterprise-data schema: ' . $conn->error);
        }

        return $ready;
    }

    function ed_can_delete(): bool
    {
        return ims_allowed('enterprise_data.delete', ['Administrator', 'Programs Lead', 'MEAL Lead'], 'Delete enterprise-level data records');
    }

    /** Y-m-d, or null when it is not a date or day and month cannot be told apart. */
    function ed_parse_date(string $value): ?string
    {
        $make = static fn(int $y, int $m, int $d): ?string => $y >= 1900 && $y <= 2100 && checkdate($m, $d, $y)
            ? sprintf('%04d-%02d-%02d', $y, $m, $d) : null;

        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})(?:[T ]00:00(?::00)?)?$/', $value, $p)) {
            return $make((int)$p[1], (int)$p[2], (int)$p[3]);
        }
        if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $value, $p)) {
            [$a, $b, $y] = [(int)$p[1], (int)$p[2], (int)$p[3]];
            if ($a > 12 || $a === $b) {
                return $make($y, $b, $a);
            }
            return $b > 12 ? $make($y, $a, $b) : null;
        }
        if (preg_match('/^(?:(\d{1,2})[\s-]+([a-z]{3,9})|([a-z]{3,9})\.?\s+(\d{1,2}))\.?,?[\s-]+(\d{4})$/i', $value, $p)) {
            $names = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];
            $month = array_search(strtolower(substr($p[2] !== '' ? $p[2] : $p[3], 0, 3)), $names, true);
            return $month === false ? null : $make((int)$p[5], $month + 1, (int)($p[1] !== '' ? $p[1] : $p[4]));
        }

        return null;
    }

    /**
     * Typed or uploaded values => values to store.
     *
     * A choice that is not in its list is kept as written and returned in
     * 'unlisted', because existing workbooks hold values such as "East Africa".
     *
     * @return array{values:array<string,?string>,errors:array<string,string>,unlisted:array<string,string>}
     */
    function ed_clean(array $input): array
    {
        $fields = ed_fields();
        $choices = ed_choices();
        $values = $errors = $unlisted = [];

        foreach ($fields as $key => [$label, $type]) {
            $raw = $input[$key] ?? '';
            $value = is_scalar($raw) ? trim((string)preg_replace('/\s+/u', ' ', (string)$raw)) : '';
            $values[$key] = null;
            if ($value === '') {
                continue;
            }
            if ($type === 'year') {
                $label = 'Year of "' . $fields[ED_FIGURES[$key]][0] . '"';
            }

            switch ($type) {
                case 'choice':
                    foreach ($choices[$key] as $option) {
                        if (strcasecmp($option, $value) === 0) {
                            $values[$key] = $option;
                            break 2;
                        }
                    }
                    $unlisted[$key] = $value;
                    if (mb_strlen($value) > 50) {
                        $errors[$key] = "{$label}: choose a value from the list.";
                    } else {
                        $values[$key] = $value;
                    }
                    break;

                case 'year':
                case 'start_year':
                    $year = preg_match('/^\d{4}(\.0+)?$/', $value) ? (int)$value : 0;
                    [$min, $max] = $type === 'year' ? [min(ed_years()), max(ed_years())] : [1900, (int)date('Y') + 1];
                    if ($year < $min || $year > $max) {
                        $errors[$key] = "{$label}: enter a year from {$min} to {$max}.";
                    } else {
                        $values[$key] = (string)$year;
                    }
                    break;

                case 'date':
                    $values[$key] = ed_parse_date($value);
                    if ($values[$key] === null) {
                        $errors[$key] = "{$label}: \"" . mb_strimwidth($value, 0, 30, '...') . '" is not a clear date. Write it like 2023-10-30 or 30 Oct 2023.';
                    }
                    break;

                case 'money':
                case 'count':
                    $number = (string)preg_replace('/^(usd|us\$|\$)\s*|[,\s]|\s*usd$/i', '', $value);
                    if (!preg_match('/^\d{1,15}(\.\d+)?$/', $number)) {
                        $errors[$key] = "{$label}: enter a number, without words.";
                    } elseif ($type === 'money') {
                        $values[$key] = number_format((float)$number, 2, '.', '');
                    } elseif ((float)$number !== floor((float)$number) || (float)$number > 10000000) {
                        $errors[$key] = "{$label}: enter a whole number of people.";
                    } else {
                        $values[$key] = (string)(int)$number;
                    }
                    break;

                default:
                    if (mb_strlen($value) > 190) {
                        $errors[$key] = "{$label}: use 190 characters or fewer.";
                    } else {
                        $values[$key] = $value;
                    }
            }
        }

        foreach (['program_name', 'company_name'] as $key) {
            if ($values[$key] === null && !isset($errors[$key])) {
                $errors[$key] = $fields[$key][0] . ' is required.';
            }
        }
        foreach (ED_FIGURES as $yearKey => $figureKey) {
            // Seeking finance has no year in the filled rows of the workbook.
            if ($figureKey !== 'seeking_finance' && $values[$figureKey] !== null && $values[$yearKey] === null && !isset($errors[$yearKey])) {
                $errors[$yearKey] = 'Choose the year of "' . $fields[$figureKey][0] . '".';
            }
        }
        if ($values['intervention_start'] !== null && $values['intervention_end'] !== null
            && $values['intervention_end'] < $values['intervention_start']) {
            $errors['intervention_end'] = 'Intervention end date is before the start date.';
        }

        return ['values' => $values, 'errors' => $errors, 'unlisted' => $unlisted];
    }

    function ed_query(mysqli $conn, string $sql, array $params = []): mysqli_stmt
    {
        $stmt = $conn->prepare($sql);
        if (!$stmt
            || ($params && !$stmt->bind_param(str_repeat('s', count($params)), ...$params))
            || !$stmt->execute()) {
            throw new RuntimeException('enterprise data: ' . ($stmt ? ims_db_error($stmt->error) : ims_db_error($conn->error)));
        }

        return $stmt;
    }

    function ed_record(mysqli $conn, int $id): ?array
    {
        return $id > 0
            ? (ed_query($conn, 'SELECT * FROM ' . ED_TABLE . ' WHERE record_id = ?', [(string)$id])->get_result()->fetch_assoc() ?: null)
            : null;
    }

    /**
     * Another record for the same company, project and years, or 0.
     * Several periods for one company are separate records.
     */
    function ed_duplicate(mysqli $conn, array $values, int $exceptId = 0): int
    {
        $keys = ['program_name', 'company_name', ...array_keys(ED_FIGURES)];
        $row = ed_query(
            $conn,
            'SELECT record_id FROM ' . ED_TABLE . ' WHERE ' . implode(' AND ', array_map(static fn(string $k): string => "{$k} <=> ?", $keys))
                . ' AND record_id <> ? ORDER BY record_id LIMIT 1',
            [...array_map(static fn(string $k): ?string => $values[$k], $keys), (string)$exceptId]
        )->get_result()->fetch_row();

        return (int)($row[0] ?? 0);
    }

    /** Insert (id 0) or update the given columns; returns the record id. */
    function ed_save(mysqli $conn, array $values, int $id, int $userId): int
    {
        $values['updated_by'] = (string)$userId;
        if ($id > 0) {
            $set = implode(', ', array_map(static fn(string $k): string => "{$k} = ?", array_keys($values)));
            ed_query($conn, 'UPDATE ' . ED_TABLE . " SET {$set} WHERE record_id = ?", [...array_values($values), (string)$id]);

            return $id;
        }
        $values['created_by'] = (string)$userId;
        $marks = implode(', ', array_fill(0, count($values), '?'));

        return (int)ed_query(
            $conn,
            'INSERT INTO ' . ED_TABLE . ' (' . implode(', ', array_keys($values)) . ") VALUES ({$marks})",
            array_values($values)
        )->insert_id;
    }

    /** @return array{0:string,1:list<string>} WHERE clause and its values */
    function ed_where(array $filters): array
    {
        $where = ['1 = 1'];
        $params = [];
        foreach (['program_name', 'region', 'sector', 'service_line', 'reporting_status'] as $key) {
            if (($filters[$key] ?? '') !== '') {
                $where[] = "{$key} = ?";
                $params[] = $filters[$key];
            }
        }
        if (($filters['q'] ?? '') !== '') {
            $where[] = '(company_name LIKE ? OR program_name LIKE ? OR location LIKE ?)';
            $like = '%' . addcslashes($filters['q'], '%_\\') . '%';
            array_push($params, $like, $like, $like);
        }

        return [implode(' AND ', $where), $params];
    }

    function ed_records(mysqli $conn, array $filters, int $limit = 0, int $offset = 0): array
    {
        [$where, $params] = ed_where($filters);

        return ed_query(
            $conn,
            'SELECT * FROM ' . ED_TABLE . " WHERE {$where} ORDER BY company_name, revenue_year, record_id"
                . ($limit > 0 ? " LIMIT {$limit} OFFSET {$offset}" : ''),
            $params
        )->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    function ed_totals(mysqli $conn, array $filters): array
    {
        [$where, $params] = ed_where($filters);

        return ed_query(
            $conn,
            "SELECT COUNT(*) AS records, COUNT(DISTINCT company_name) AS companies,
                    COUNT(DISTINCT CASE WHEN reporting_status = 'Active' THEN company_name END) AS active,
                    COUNT(DISTINCT CASE WHEN reporting_status IS NULL THEN company_name END) AS no_status
               FROM " . ED_TABLE . " WHERE {$where}",
            $params
        )->get_result()->fetch_assoc();
    }

    /** Project names already used here and, unless $usedOnly, the IMS projects and programs. */
    function ed_program_names(mysqli $conn, bool $usedOnly = false): array
    {
        $queries = ['SELECT DISTINCT program_name FROM ' . ED_TABLE . ' ORDER BY program_name'];
        if (!$usedOnly) {
            array_push($queries, 'SELECT project_name FROM projects ORDER BY project_name', 'SELECT program_name FROM programs ORDER BY program_name');
        }
        $names = [];
        foreach ($queries as $sql) {
            try {
                foreach (ed_query($conn, $sql)->get_result()->fetch_all(MYSQLI_NUM) as [$name]) {
                    $name = trim((string)$name);
                    if ($name !== '') {
                        $names[mb_strtolower($name)] ??= $name;
                    }
                }
            } catch (Throwable $e) {
                error_log('enterprise-data suggestions: ' . $e->getMessage());
            }
        }

        return array_values($names);
    }

    /*
    |----------------------------------------------------------------------
    | Workbook: export, blank template, upload
    |----------------------------------------------------------------------
    */
    function ed_csv_delimiter(string $path): string
    {
        // The library's own guess can pick the space in headings such as "Company Name".
        $start = (string)file_get_contents($path, false, null, 0, 8192);
        $counts = [',' => substr_count($start, ','), ';' => substr_count($start, ';'), "\t" => substr_count($start, "\t")];
        arsort($counts);

        return (string)array_key_first($counts);
    }

    function ed_load_spreadsheet_library(): void
    {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }
        if (!class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class)) {
            throw new RuntimeException('Excel files are not supported on this server.');
        }
    }

    /** The workbook, with drop-down lists on the filled rows and 500 blank ones. */
    function ed_workbook(array $records): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        ed_load_spreadsheet_library();
        $string = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING;
        $number = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC;
        $col = static fn(int $n): string => \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($n);

        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('Enterprise Data');
        $lists = $book->createSheet()->setTitle('Lists');
        $fields = ed_fields();
        $lastCol = $col(count($fields));
        $lastRow = count($records) + 502;

        $sheet->setCellValue('A1', 'Enterprise-Level Data');
        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '1E4B3C']],
        ]);
        $sheet->getStyle("A2:{$lastCol}2")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => '1E4B3C']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'CAE8D3']],
            'alignment' => ['wrapText' => true, 'vertical' => 'center'],
            'borders' => ['allBorders' => ['borderStyle' => 'thin', 'color' => ['rgb' => '9CC7AB']]],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->getRowDimension(2)->setRowHeight(48);
        $sheet->freezePane('C3');

        // Lists live on a hidden sheet: an inline list would split "Mining, oil and gas".
        $ranges = [];
        $n = 0;
        foreach (ed_choices() + ['year' => ed_years()] as $key => $options) {
            $c = $col(++$n);
            $lists->setCellValueExplicit("{$c}1", $fields[$key][0] ?? 'Year', $string);
            foreach ($options as $i => $option) {
                $lists->setCellValueExplicit($c . ($i + 2), $option, $key === 'year' ? $number : $string);
            }
            $ranges[$key] = "Lists!\${$c}\$2:\${$c}\$" . (count($options) + 1);
        }
        $lists->setSheetState(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet::SHEETSTATE_HIDDEN);

        $n = 0;
        foreach ($fields as $key => [$heading, $type]) {
            $c = $col(++$n);
            $area = "{$c}3:{$c}{$lastRow}";
            $sheet->setCellValueExplicit("{$c}2", $heading, $string);
            $sheet->getColumnDimension($c)->setWidth(match (true) {
                $key === 'company_name' => 38,
                $type === 'year' => 9,
                $type === 'text', $key === 'sector' => 28,
                default => 20,
            });
            if ($type === 'date') {
                $sheet->getStyle($area)->getNumberFormat()->setFormatCode('yyyy-mm-dd');
            } elseif ($type === 'money') {
                $sheet->getStyle($area)->getNumberFormat()->setFormatCode('#,##0.00');
            }

            $rule = new \PhpOffice\PhpSpreadsheet\Cell\DataValidation();
            $rule->setAllowBlank(true)->setShowErrorMessage(true)->setErrorTitle('Check this entry');
            switch ($type) {
                case 'choice':
                case 'year':
                    $rule->setType('list')->setFormula1($ranges[$type === 'year' ? 'year' : $key])->setShowDropDown(true)
                        ->setError('Choose a value from the list.');
                    break;
                case 'date':
                    $rule->setType('date')->setOperator('between')->setFormula1('DATE(1900,1,1)')->setFormula2('DATE(2100,12,31)')
                        ->setError('Enter a date, for example 2023-10-30.');
                    break;
                case 'money':
                    $rule->setType('decimal')->setOperator('greaterThanOrEqual')->setFormula1('0')->setError('Enter an amount, numbers only.');
                    break;
                case 'count':
                    $rule->setType('whole')->setOperator('greaterThanOrEqual')->setFormula1('0')->setError('Enter a whole number of people.');
                    break;
                case 'start_year':
                    $rule->setType('whole')->setOperator('between')->setFormula1('1900')->setFormula2((string)((int)date('Y') + 1))
                        ->setError('Enter a four-digit year.');
                    break;
                default:
                    continue 2;
            }
            $sheet->setDataValidation($area, $rule);
        }

        foreach ($records as $i => $record) {
            $n = 0;
            foreach ($fields as $key => [, $type]) {
                $cell = $col(++$n) . ($i + 3);
                $value = $record[$key] ?? null;
                if ($value === null || $value === '') {
                    continue;
                }
                if ($type === 'date') {
                    $value = \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(new DateTime($value . ' 00:00:00'));
                }
                // Explicit text, so "=..." in a name is never a formula.
                $sheet->setCellValueExplicit($cell, $value, in_array($type, ['text', 'choice'], true) ? $string : $number);
            }
        }

        return $book;
    }

    /** Send the workbook as a download and stop. */
    function ed_download(array $records, string $name): never
    {
        $file = (string)tempnam(sys_get_temp_dir(), 'eld');
        try {
            $book = ed_workbook($records); // loads the library the writer needs
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($file);
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $name . '.xlsx"');
            header('Content-Length: ' . filesize($file));
            header('Cache-Control: no-store');
            readfile($file);
        } finally {
            @unlink($file);
        }
        exit;
    }

    /**
     * Column index => field key, from a heading row. A "Year" column (or the
     * one the original workbook left untitled) belongs to the figure after it.
     */
    function ed_map_headings(array $headings): array
    {
        $norm = static fn(mixed $v): string => (string)preg_replace('/[^a-z0-9]+/', '', strtolower((string)$v));
        $byName = [];
        foreach (ed_fields() as $key => [$heading, $type]) {
            if ($type !== 'year') {
                $byName[$norm($heading)] = $key;
            }
        }
        $yearOf = array_flip(ED_FIGURES);

        $map = [];
        $year = null;
        foreach (array_values($headings) as $i => $heading) {
            $name = $norm($heading);
            if ($name === 'year' || $name === '') {
                $year = $i;
                continue;
            }
            $key = $byName[$name] ?? null;
            if ($key !== null && !in_array($key, $map, true)) {
                $map[$i] = $key;
                if ($year !== null && isset($yearOf[$key])) {
                    $map[$year] = $yearOf[$key];
                }
            }
            $year = null;
        }

        return $map;
    }

    /**
     * Rows of an uploaded workbook or CSV: sheet row number => [field => text].
     * @throws RuntimeException with a message for the user
     */
    function ed_read_file(string $path, string $name): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $types = ['xlsx' => 'Xlsx', 'xls' => 'Xls', 'csv' => 'Csv'];
        if (!isset($types[$ext])) {
            throw new RuntimeException('Upload an Excel (.xlsx, .xls) or CSV file.');
        }
        ed_load_spreadsheet_library();

        try {
            $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader($types[$ext]);
            if ($ext === 'csv') {
                $reader->setInputEncoding(\PhpOffice\PhpSpreadsheet\Reader\Csv::guessEncoding($path, 'Windows-1252'));
                $reader->setDelimiter(ed_csv_delimiter($path));
            } elseif (!$reader->canRead($path)) {
                throw new RuntimeException('not a ' . $ext . ' file');
            }
            $sheet = $reader->load($path)->getSheet(0);
        } catch (Throwable $e) {
            error_log('enterprise-data upload: ' . $e->getMessage());
            throw new RuntimeException('The file could not be read. Save it as an Excel workbook (.xlsx) and try again.');
        }

        $last = $sheet->getHighestDataRow();
        $width = min(60, \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn()));
        if ($last > 5002) {
            throw new RuntimeException('The file has more than 5,000 rows. Split it and upload the parts.');
        }
        $read = static function (int $c, int $r) use ($sheet): mixed {
            $cell = $sheet->getCell([$c, $r]);
            $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
            return $value instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText ? $value->getPlainText() : $value;
        };

        $map = [];
        $start = 0;
        for ($r = 1; $r <= min(10, $last) && !$start; $r++) {
            $map = ed_map_headings(array_map(static fn(int $c): mixed => $read($c, $r), range(1, $width)));
            if (in_array('company_name', $map, true) && in_array('program_name', $map, true)) {
                $start = $r + 1;
            }
        }
        if (!$start) {
            throw new RuntimeException('The "Program/Project Name" and "Company Name" headings were not found. Use the template from this page.');
        }

        $fields = ed_fields();
        $rows = [];
        for ($r = $start; $r <= $last; $r++) {
            $row = [];
            foreach ($map as $c => $key) {
                $value = $read($c + 1, $r);
                if ($fields[$key][1] === 'date' && $ext !== 'csv' && is_numeric($value) && $value > 0 && $value < 73415) {
                    $value = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float)$value)->format('Y-m-d');
                } elseif (is_float($value)) {
                    $value = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
                } elseif (is_bool($value)) {
                    $value = $value ? 'Yes' : 'No';
                }
                $row[$key] = trim((string)$value);
            }
            if (implode('', $row) !== '') {
                $rows[$r] = $row;
            }
        }

        return $rows;
    }

    /**
     * Store uploaded rows. Rows with a mistake are left out and reported; the
     * others are saved. A row already in the list (same company, project and
     * years) is skipped, or filled in from the file when $update is set: a
     * blank cell never clears a stored value.
     *
     * @return array{added:int,updated:int,skipped:int,errors:array<int,string>,unlisted:array<string,int>}
     */
    function ed_import(mysqli $conn, array $rows, bool $update, int $userId): array
    {
        $done = ['added' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => [], 'unlisted' => []];
        $conn->begin_transaction();
        try {
            foreach ($rows as $number => $row) {
                $clean = ed_clean($row);
                if ($clean['errors']) {
                    $done['errors'][$number] = implode(' ', $clean['errors']);
                    continue;
                }
                $existing = ed_duplicate($conn, $clean['values']);
                if ($existing > 0 && !$update) {
                    $done['skipped']++;
                    continue;
                }
                $values = $existing > 0
                    ? array_filter($clean['values'], static fn(?string $v): bool => $v !== null)
                    : $clean['values'];
                ed_save($conn, $values, $existing, $userId);
                $done[$existing > 0 ? 'updated' : 'added']++;
                foreach ($clean['unlisted'] as $key => $value) {
                    $what = ed_fields()[$key][0] . ' "' . $value . '"';
                    $done['unlisted'][$what] = ($done['unlisted'][$what] ?? 0) + 1;
                }
            }
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        return $done;
    }
}

/*
|--------------------------------------------------------------------------
| "Add company": suggestions from applications
|--------------------------------------------------------------------------
| Typing a company name lists matching applicants (applications.startup_name).
| Choosing one fills the form's empty fields from that application: project
| or programme of the call, location, region, sector, stage, start year.
*/
if (!function_exists('ed_applicant_matches')) {
    /** Up to $limit applications whose startup name contains $term, one per name (latest submitted first). */
    function ed_applicant_matches(mysqli $conn, string $term, int $limit = 8): array
    {
        $term = trim($term);
        if (mb_strlen($term) < 2) {
            return [];
        }
        require_once __DIR__ . '/application-export.php';

        $cols = [];
        foreach (['application_opportunities', 'applications'] as $table) {
            try {
                $res = $conn->query("SHOW COLUMNS FROM `{$table}`");
                while ($res && ($c = $res->fetch_assoc())) {
                    $cols[$table][(string)$c['Field']] = true;
                }
            } catch (Throwable $e) {
                return [];
            }
        }
        $oppLinks = isset($cols['application_opportunities']['project_id'], $cols['application_opportunities']['program_id']);
        $wanted = ['district', 'city_town', 'physical_address', 'contact_gender', 'founder_gender', 'founders',
            'other_team_members', 'business_stage', 'product_stage', 'sector_focus', 'sector', 'form_answers', 'founded_month'];
        $select = ['a.application_id', 'a.startup_name', 'o.opportunity_title'];
        foreach ($wanted as $col) {
            if (isset($cols['applications'][$col])) {
                $select[] = 'a.`' . $col . '`';
            }
        }
        $join = '';
        if ($oppLinks) {
            $select[] = 'p.project_name';
            $select[] = 'g.program_name';
            $join = ' LEFT JOIN projects p ON p.project_id = o.project_id LEFT JOIN programs g ON g.program_id = o.program_id';
        }
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
        $sql = 'SELECT ' . implode(', ', $select) . ' FROM applications a'
            . ' LEFT JOIN application_opportunities o ON o.opportunity_id = a.opportunity_id' . $join
            . " WHERE a.startup_name LIKE ? AND TRIM(a.startup_name) <> ''"
            // Names that start with the term first; a submitted application over a draft.
            . " ORDER BY (a.startup_name LIKE ?) DESC, (a.status = 'Draft') ASC, a.application_id DESC LIMIT 60";

        try {
            $prefix = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
            $rows = ed_query($conn, $sql, [$like, $prefix])->get_result()->fetch_all(MYSQLI_ASSOC);
        } catch (Throwable $e) {
            // projects / programs tables missing: try without the project names.
            if (!$oppLinks) {
                error_log('enterprise-data applicants: ' . $e->getMessage());
                return [];
            }
            try {
                $sql = str_replace([', p.project_name, g.program_name', $join], '', $sql);
                $rows = ed_query($conn, $sql, [$like, $prefix])->get_result()->fetch_all(MYSQLI_ASSOC);
            } catch (Throwable $e) {
                error_log('enterprise-data applicants: ' . $e->getMessage());
                return [];
            }
        }

        $out = [];
        foreach ($rows as $row) {
            $name = trim((string)$row['startup_name']);
            $key = mb_strtolower($name);
            if (isset($out[$key])) {
                continue;
            }
            $out[$key] = ed_applicant_values($row);
            if (count($out) >= $limit) {
                break;
            }
        }

        return array_values($out);
    }

    /** One application row => ['name', 'source', 'values' => [ed field => value]]. */
    function ed_applicant_values(array $row): array
    {
        $profile = apx_profile($row);
        $answers = apx_form_answers(trim((string)($row['form_answers'] ?? '')), []);
        $choices = ed_choices();

        $values = [
            'company_name' => trim((string)$row['startup_name']),
            'program_name' => trim((string)($row['project_name'] ?? '')) ?: trim((string)($row['program_name'] ?? '')),
            'location'     => mb_substr($profile['location'], 0, 190),
        ];

        $region = $profile['place'] !== '' ? apf_district_region($profile['place']) : '';
        $values['region'] = match ($region) {
            'Central'  => 'Central Region',
            'Eastern'  => 'Eastern Region',
            'Northern' => 'Northern Region',
            'Western'  => 'South Western Region',
            default    => '',
        };

        $values['sector'] = ed_match_choice($profile['sector'], $choices['sector'], [
            'Agro-processing' => '/agro.?process|food process|value addition/i',
            'Agriculture' => '/agri|farm|livestock|fish|crop/i',
            'AI- Technology' => '/\bai\b|artificial|tech|ict|software|digital|fintech|edtech|healthtech|agritech/i',
            'Education and Training' => '/educat|learn|school|training|skill/i',
            'Health' => '/health|medic|clinic|pharm/i',
            'Energy, water and environment' => '/energy|solar|water|environment|climate|clean|waste|recycl/i',
            'Financial services' => '/financ|bank|insur|saving|credit|payment/i',
            'Manufacturing' => '/manufactur|factory|production/i',
            'Wholesale and retail trade' => '/retail|wholesale|trade|commerce|shop/i',
            'Transport and logistics' => '/transport|logistic|delivery|mobility/i',
            'Tourism and hospitality' => '/touris|hospitality|hotel|travel/i',
            'Creative and personal services' => '/creative|art|music|fashion|media|beauty|design/i',
            'Construction and real estate' => '/construct|real estate|housing|property/i',
            'Mining, oil and gas' => '/mining|oil|gas|mineral/i',
        ]);

        $stage = $profile['stage'];
        $values['service_line'] = ed_match_choice($stage, $choices['service_line'], [
            'Ideation stage' => '/idea/i',
            'Early stage' => '/early|start.?up|prototype|mvp|pre.?revenue|seed/i',
            'Growth Stage' => '/growth|growing|revenue/i',
            'Scale Stage' => '/scal|expan/i',
            'Maturity' => '/matur|established/i',
        ]);
        $values['business_type'] = $stage === '' ? '' : (preg_match('/idea/i', $stage) ? 'Idea' : 'Existing Business');

        $year = (string)($row['founded_month'] ?? '');
        if (!preg_match('/\b(19|20)\d{2}\b/', $year)) {
            $year = apx_find_answer($answers, '/\byear\b.*\b(establish|found|start|registr|incorporat)|\b(established|founded|started)\b/i');
        }
        $values['startup_year'] = preg_match('/\b((?:19|20)\d{2})\b/', $year, $m) ? $m[1] : '';

        return [
            'name'   => $values['company_name'],
            'source' => trim(implode(' | ', array_filter([(string)($row['opportunity_title'] ?? ''), $profile['place']]))),
            'values' => array_filter($values, static fn(string $v): bool => $v !== ''),
        ];
    }

    /** The listed choice equal to $text, else the first whose pattern matches; '' when none. */
    function ed_match_choice(string $text, array $choices, array $patterns): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        foreach ($choices as $choice) {
            if (strcasecmp($choice, $text) === 0) {
                return $choice;
            }
        }
        foreach ($patterns as $choice => $pattern) {
            if (preg_match($pattern, $text)) {
                return $choice;
            }
        }

        return '';
    }
}
