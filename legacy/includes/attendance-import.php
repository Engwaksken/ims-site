<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Upload of an attendance list from Excel or CSV (page: event-attendance.php)
|--------------------------------------------------------------------------
| Columns are found by their heading, in any order, below any title rows, so a
| typed-up sign-in sheet and the IMS's own exports work as well as the template.
| People already on the list for the day are updated, not added twice.
*/

require_once __DIR__ . '/event-links.php';
require_once __DIR__ . '/event-comparison.php'; // evc_words(), evc_same_name()
require_once __DIR__ . '/enterprise-data.php';  // ed_load_spreadsheet_library()

if (!function_exists('ati_fields')) {
    /** field => [template heading, longest value, other headings accepted]; the field is its column name. */
    function ati_fields(): array
    {
        return [
            'attendee_name' => ['Attendee Name*', 255, ['name', 'names', 'fullname', 'fullnames', 'attendee', 'participantname', 'participant', 'nameofparticipant', 'nameofattendee']],
            'phone' => ['Phone', 50, ['phonenumber', 'phoneno', 'phonecontact', 'telephone', 'telephonenumber', 'tel', 'telno', 'mobile', 'mobilenumber', 'contact', 'contacts', 'contactnumber']],
            'email' => ['Email', 255, ['emailaddress', 'mail']],
            'organization' => ['Organisation / Company', 255, ['organization', 'organisation', 'company', 'institution', 'organizationcompany', 'companyorganisation', 'companyorganization', 'organisationname', 'organizationname', 'nameoforganisation', 'nameoforganization', 'companyname']],
            'designation' => ['Designation', 150, ['title', 'jobtitle', 'position', 'role', 'occupation']],
            'gender' => ['Gender', 20, ['sex']],
            'district' => ['District / Location', 100, ['district', 'location', 'address', 'residence']],
            'is_refugee' => ['Refugee (Yes/No)', 10, ['areyouarefugee', 'refugeestatus']],
            'is_pwd' => ['PWD (Yes/No)', 10, ['disability', 'personwithdisability', 'personwithadisability']],
            'registration_status' => ['Attendance Status', 30, ['status', 'attendance', 'attended', 'present']],
            'feedback_score' => ['Feedback Score', 10, ['score', 'rating']],
            'feedback_comments' => ['Feedback Comments', 5000, ['feedback', 'comments', 'comment', 'remarks']],
            // Joined into the name; not in the template.
            'first_name' => ['First Name', 120, ['firstnames', 'givenname', 'othernames', 'othername']],
            'last_name' => ['Last Name', 120, ['lastnames', 'surname', 'familyname']],
        ];
    }

    /** Headings => [column position => field], plus the headings that are not used. */
    function ati_map_headings(array $headings): array
    {
        $norm = static fn(string $v): string => (string)preg_replace('/[^a-z0-9]+/', '', strtolower((string)preg_replace('/\(.*?\)/', '', $v)));
        $names = [];
        foreach (ati_fields() as $field => [$heading, , $others]) {
            foreach ([$norm($heading), ...$others] as $name) {
                $names[$name] = $field;
            }
        }
        $map = $ignored = [];
        foreach ($headings as $c => $heading) {
            $field = $names[$norm($heading)] ?? null;
            if ($field !== null && !in_array($field, $map, true)) {
                $map[$c] = $field;
            } elseif (!in_array($norm($heading), ['', 'no', 'sn', 'sno', 'signature', 'signed', 'sign'], true)) {
                $ignored[] = mb_substr($heading, 0, 60);
            }
        }

        return [$map, $ignored];
    }

    /**
     * Rows of the uploaded list: row number in the file => [field => text].
     *
     * @return array{rows:array<int,array<string,string>>,ignored:array<int,string>,sheet:string,other_sheets:array<int,string>}
     * @throws RuntimeException with a message for the user
     */
    function ati_read_file(string $path, string $name): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $types = ['xlsx' => 'Xlsx', 'xls' => 'Xls', 'csv' => 'Csv'];
        if (!isset($types[$ext])) {
            throw new RuntimeException('Upload an Excel (.xlsx, .xls) or CSV file.');
        }
        ed_load_spreadsheet_library();

        // Keep CSV cells as written: "+256..." would otherwise become a number.
        $binder = \PhpOffice\PhpSpreadsheet\Cell\Cell::getValueBinder();
        try {
            $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader($types[$ext]);
            $reader->setReadDataOnly(true);
            if ($ext === 'csv') {
                \PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new \PhpOffice\PhpSpreadsheet\Cell\StringValueBinder());
                $reader->setInputEncoding(\PhpOffice\PhpSpreadsheet\Reader\Csv::guessEncoding($path, 'Windows-1252'));
                $reader->setDelimiter(ed_csv_delimiter($path));
            } elseif (!$reader->canRead($path)) {
                throw new RuntimeException('not a ' . $ext . ' file');
            }
            $book = $reader->load($path);
        } catch (Throwable $e) {
            error_log('attendance upload: ' . $e->getMessage());
            throw new RuntimeException('The file could not be read. Save it as an Excel workbook (.xlsx) and try again.');
        } finally {
            \PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder($binder);
        }

        $found = null;
        $otherSheets = [];
        foreach ($book->getAllSheets() as $sheet) {
            $last = $sheet->getHighestDataRow();
            $width = min(60, \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn()));
            $read = static function (int $c, int $r) use ($sheet): string {
                $cell = $sheet->getCell([$c, $r]);
                $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
                if ($value instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
                    $value = $value->getPlainText();
                } elseif (is_bool($value)) {
                    $value = $value ? 'Yes' : 'No';
                } elseif (is_float($value) && floor($value) === $value) {
                    $value = number_format($value, 0, '.', '');
                }
                return trim((string)preg_replace('/[\s\x{00A0}]+/u', ' ', (string)$value));
            };

            // The heading row is the one near the top with the most known headings.
            $best = [[], [], 0];
            for ($r = 1; $r <= min(20, $last); $r++) {
                [$map, $ignored] = ati_map_headings(array_map(static fn(int $c): string => $read($c, $r), range(1, $width)));
                if (array_intersect($map, ['attendee_name', 'first_name', 'last_name']) && count($map) > count($best[0])) {
                    $best = [$map, $ignored, $r];
                }
            }
            if (!$best[0]) {
                continue;
            }
            if ($found !== null) {
                $otherSheets[] = $sheet->getTitle();
                continue;
            }
            if ($last - $best[2] > 5000) {
                throw new RuntimeException('The list has more than 5,000 rows. Split it and upload the parts.');
            }

            $rows = [];
            for ($r = $best[2] + 1; $r <= $last; $r++) {
                $row = [];
                foreach ($best[0] as $c => $field) {
                    $row[$field] = $read($c + 1, $r);
                }
                $filled = array_filter($row, static fn(string $v): bool => $v !== '');
                // Blank rows, and the notes at the foot of the old CSV template.
                if (!$filled || (count($filled) === 1 && preg_match('/^(-|instructions|delete the|fields marked)/i', (string)reset($filled)))) {
                    continue;
                }
                $rows[$r] = $row;
            }
            $found = ['rows' => $rows, 'ignored' => $best[1], 'sheet' => $sheet->getTitle()];
        }

        if ($found === null) {
            throw new RuntimeException('No heading row with a "Name" column was found. Add one above the list, or use the template.');
        }
        if (!$found['rows']) {
            throw new RuntimeException('The file has headings but no people under them.');
        }

        return $found + ['other_sheets' => $otherSheets];
    }

    /** "Present", "yes", "1"... => a registration status; null when not understood. */
    function ati_status(string $value): ?string
    {
        return match ((string)preg_replace('/[^a-z0-9✓✔]+/u', '', mb_strtolower($value))) {
            'attended', 'present', 'yes', 'y', '1', 'p', '✓', '✔' => 'Attended',
            'noshow', 'absent', 'no', 'n', '0', 'a', 'didnotattend', 'notattended' => 'No Show',
            'registered', 'awaiting' => 'Registered',
            default => null,
        };
    }

    /** Check one row. Returns [values, error, notes]; a value is '' when not given. */
    function ati_clean(array $row, string $defaultStatus): array
    {
        $notes = [];
        $v = [];
        foreach (ati_fields() as $field => [, $length]) {
            $v[$field] = mb_substr(str_replace("\0", '', trim($row[$field] ?? '')), 0, $length);
        }
        if ($v['attendee_name'] === '') {
            $v['attendee_name'] = trim($v['first_name'] . ' ' . $v['last_name']);
        }
        unset($v['first_name'], $v['last_name']);
        if (!evc_words($v['attendee_name'])) {
            return [$v, 'The name is missing.', []];
        }

        // Excel drops the leading 0 or + of a phone number typed as a number.
        if (preg_match('/^[2-7]\d{8}$/', $v['phone'])) {
            $v['phone'] = '0' . $v['phone'];
        } elseif (preg_match('/^256\d{9}$/', $v['phone'])) {
            $v['phone'] = '+' . $v['phone'];
        }
        if ($v['email'] === '' && filter_var($v['phone'], FILTER_VALIDATE_EMAIL)) {
            [$v['email'], $v['phone']] = [$v['phone'], '']; // a "Contact" column with emails in it
        }
        foreach ($v as $field => $value) {
            if (in_array(strtolower($value), ['-', 'n/a', 'none'], true)) {
                $v[$field] = '';
            }
        }
        if ($v['email'] !== '' && !filter_var($v['email'], FILTER_VALIDATE_EMAIL)) {
            $notes[] = 'email "' . $v['email'] . '" is not valid and was left out';
            $v['email'] = '';
        }

        if ($v['gender'] !== '') {
            $gender = ['m' => 'Male', 'male' => 'Male', 'f' => 'Female', 'female' => 'Female', 'other' => 'Other'][strtolower($v['gender'])] ?? '';
            if ($gender === '') {
                $notes[] = 'gender "' . $v['gender'] . '" was not understood and was left out';
            }
            $v['gender'] = $gender;
        }
        foreach (['is_refugee' => 'refugee', 'is_pwd' => 'PWD'] as $field => $label) {
            $answer = ev_yes_no($v[$field]);
            if ($answer === null && $v[$field] !== '') {
                $notes[] = $label . ' "' . $v[$field] . '" is not Yes or No and was left out';
            }
            $v[$field] = $answer === null ? '' : (string)$answer;
        }

        $status = $v['registration_status'] === '' ? $defaultStatus : ati_status($v['registration_status']);
        if ($status === null) {
            return [$v, $v['attendee_name'] . ': the status "' . $v['registration_status'] . '" was not understood. Use Attended, Registered or No Show.', []];
        }
        $v['registration_status'] = $status;

        if ($v['feedback_score'] !== '' && !preg_match('/^[1-5]$/', $v['feedback_score'])) {
            return [$v, $v['attendee_name'] . ': the feedback score must be a whole number from 1 to 5.', []];
        }

        return [$v, '', $notes];
    }

    /** What a person is recognised by. */
    function ati_keys(array $person): array
    {
        return [
            'name' => (string)$person['attendee_name'],
            'words' => evc_words((string)$person['attendee_name']),
            'email' => mb_strtolower(trim((string)($person['email'] ?? ''))),
            'phone' => substr((string)preg_replace('/\D+/', '', (string)($person['phone'] ?? '')), -9),
        ];
    }

    /**
     * Find a person on the day's list: same email and a shared name, same phone
     * and name, or the same full name without different contact details.
     *
     * @param array<int,array> $people ati_keys() of everyone on the list
     * @return array{0:?int,1:string} position (or null) and '', 'several' or 'differs'
     */
    function ati_find(array $me, array $people): array
    {
        $byPhone = null;
        $byName = [];
        $differs = false;
        foreach ($people as $i => $p) {
            $sameEmail = $me['email'] !== '' && $me['email'] === $p['email'];
            $samePhone = strlen($me['phone']) === 9 && $me['phone'] === $p['phone'];
            if ($sameEmail && evc_same_name($p['name'], $me['name'], false)) {
                return [$i, ''];
            }
            if ($samePhone && $byPhone === null && evc_same_name($p['name'], $me['name'], true)) {
                $byPhone = $i;
            }
            if ($me['words'] === $p['words']) {
                if (($me['email'] !== '' && $p['email'] !== '') || ($me['phone'] !== '' && $p['phone'] !== '' && $me['phone'] !== $p['phone'])) {
                    $differs = true;
                } else {
                    $byName[] = $i;
                }
            }
        }
        if ($byPhone !== null) {
            return [$byPhone, ''];
        }
        if (count($byName) > 1) {
            return [null, 'several'];
        }

        return $byName ? [$byName[0], ''] : [null, $differs ? 'differs' : ''];
    }

    /**
     * Save the rows for one event day. Rows with a mistake are left out and
     * reported. For someone already on the list the status is set and empty
     * details are filled in; nothing already recorded is overwritten.
     *
     * @return array{added:int,updated:int,unchanged:int,errors:array<int,string>,notes:array<int,string>}
     */
    function ati_import(mysqli $conn, int $eventId, string $day, array $rows, string $defaultStatus): array
    {
        ev_links_ensure_schema($conn);
        $done = ['added' => 0, 'updated' => 0, 'unchanged' => 0, 'errors' => [], 'notes' => []];
        $run = static function (string $sql, array $params) use ($conn): mysqli_stmt {
            $stmt = $conn->prepare($sql);
            if (!$stmt || !$stmt->bind_param(str_repeat('s', count($params)), ...$params) || !$stmt->execute()) {
                throw new RuntimeException('attendance import: ' . ($stmt ? ims_db_error($stmt->error) : ims_db_error($conn->error)));
            }
            return $stmt;
        };
        $columns = array_values(array_filter(
            array_diff(array_keys(ati_fields()), ['first_name', 'last_name']),
            static fn(string $c): bool => ev_has_column($conn, 'event_registrations', $c)
        ));

        $conn->begin_transaction();
        try {
            $people = $run('SELECT * FROM event_registrations WHERE event_id = ? AND (attendance_date = ? OR attendance_date IS NULL) ORDER BY registration_id', [$eventId, $day])
                ->get_result()->fetch_all(MYSQLI_ASSOC);
            $keys = array_map('ati_keys', $people);
            $seen = []; // position => row number in the file

            foreach ($rows as $number => $row) {
                [$v, $error, $notes] = ati_clean($row, $defaultStatus);
                if ($error !== '') {
                    $done['errors'][$number] = $error;
                    continue;
                }
                $me = ati_keys($v);
                [$i, $why] = ati_find($me, $keys);
                if ($why === 'several') {
                    $done['errors'][$number] = $v['attendee_name'] . ': more than one person on the list has this name. Add a phone number or email, or mark them on the page.';
                    continue;
                }
                if ($i !== null && isset($seen[$i])) {
                    $done['errors'][$number] = $v['attendee_name'] . ': repeats row ' . $seen[$i] . '.';
                    continue;
                }
                if ($why === 'differs') {
                    $notes[] = 'added as a new person, because someone with the same name has a different phone or email. Check it is not the same person';
                }

                $given = array_filter(array_intersect_key($v, array_flip($columns)), static fn(string $x): bool => $x !== '');
                if ($i === null) {
                    $given = ['event_id' => (string)$eventId, 'attendance_date' => $day] + $given;
                    $run('INSERT INTO event_registrations (' . implode(', ', array_keys($given)) . ') VALUES (' . implode(', ', array_fill(0, count($given), '?')) . ')', array_values($given));
                    $i = count($keys);
                    $keys[$i] = $me;
                    $done['added']++;
                } else {
                    $known = $people[$i];
                    $set = [];
                    foreach ($given as $column => $value) {
                        $old = (string)($known[$column] ?? '');
                        if ($column === 'registration_status') {
                            // "Registered" never takes back an attendance already recorded.
                            $change = $old !== $value && !($value === 'Registered' && in_array($old, ['Attended', 'No Show'], true));
                        } else {
                            $change = $old === '' || ($column === 'is_pwd' && $old === '0' && $value === '1');
                        }
                        if ($change) {
                            $set[$column] = $value;
                        }
                    }
                    if ($set && empty($known['attendance_date'])) {
                        $set['attendance_date'] = $day;
                    }
                    if ($set) {
                        $run('UPDATE event_registrations SET ' . implode(', ', array_map(static fn(string $c): string => "{$c} = ?", array_keys($set))) . ' WHERE registration_id = ?', [...array_values($set), $known['registration_id']]);
                        $done['updated']++;
                    } else {
                        $done['unchanged']++;
                    }
                }
                $seen[$i] = $number;
                if ($notes) {
                    $done['notes'][$number] = $v['attendee_name'] . ': ' . implode('; ', $notes) . '.';
                }
            }
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        return $done;
    }

    /** Send the blank Excel template. */
    function ati_download_template(string $name): never
    {
        ed_load_spreadsheet_library();
        $fields = array_diff_key(ati_fields(), ['first_name' => 1, 'last_name' => 1]);
        $col = static fn(int $n): string => \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($n);
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('Attendance');
        $sheet->fromArray(array_column($fields, 0));
        $sheet->getStyle('A1:' . $col(count($fields)) . '1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'C2410C']],
        ]);
        $sheet->freezePane('B2');
        $choices = ['gender' => 'Male,Female,Other', 'is_refugee' => 'Yes,No', 'is_pwd' => 'Yes,No', 'registration_status' => 'Attended,Registered,No Show', 'feedback_score' => '1,2,3,4,5'];
        foreach (array_keys($fields) as $i => $field) {
            $c = $col($i + 1);
            $sheet->getColumnDimension($c)->setWidth(in_array($field, ['attendee_name', 'email', 'organization', 'feedback_comments'], true) ? 30 : 20);
            if ($field === 'phone') {
                $sheet->getStyle("{$c}2:{$c}1001")->getNumberFormat()->setFormatCode('@'); // keeps the first 0 or +
            }
            if (isset($choices[$field])) {
                $rule = new \PhpOffice\PhpSpreadsheet\Cell\DataValidation();
                $rule->setType('list')->setAllowBlank(true)->setShowDropDown(true)->setShowErrorMessage(true)
                    ->setErrorTitle('Not in the list')->setError('Choose a value from the list.')->setFormula1('"' . $choices[$field] . '"');
                $sheet->setDataValidation("{$c}2:{$c}1001", $rule);
            }
        }
        $help = $book->createSheet()->setTitle('How to fill in');
        $help->fromArray(array_map(static fn(string $line): array => [$line], [
            'Write one person per row on the "Attendance" sheet. Only the name is required.',
            'Attendance Status: Attended, Registered or No Show. Blank rows get the status you choose when you upload.',
            'Feedback Score: 1 to 5, or blank.',
            'Upload one day at a time: choose the day on the Event Attendance page first.',
            'People already on the list for that day are updated, not added twice. A phone number or email helps to find them.',
        ]));
        $help->getColumnDimension('A')->setWidth(110);

        $file = (string)tempnam(sys_get_temp_dir(), 'atl');
        try {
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
}
