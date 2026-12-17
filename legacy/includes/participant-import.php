<?php

/**
 * Participants CSV: the template's columns and the project / program each row
 * belongs to. Shared by the template download, the upload form and the import.
 */

if (!function_exists('pti_columns')) {

    /** Column key => heading, in template order. Headings ending in * are required. */
    function pti_columns(): array
    {
        return [
            'first_name' => 'First Name*',
            'last_name' => 'Last Name*',
            'gender' => 'Gender*',
            'link_type' => 'Project or Program*',
            'link_name' => 'Project/Program Name or Code*',
            'date_of_birth' => 'Date of Birth',
            'phone' => 'Phone',
            'email' => 'Email',
            'district' => 'District',
            'subcounty' => 'Sub-county',
            'village' => 'Village',
            'education_level' => 'Education Level',
            'occupation' => 'Occupation',
            'company' => 'Company',
            'is_pwd' => 'Is PWD',
            'disability_type' => 'Disability Type',
        ];
    }

    /** Sample people printed in the template; the import ignores them if left in. */
    function pti_sample_emails(): array
    {
        return ['john@example.com', 'jane@example.com', 'bob@example.com'];
    }

    function pti_key(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\u{2013}", "\u{2014}", "\u{00A0}"], ['-', '-', ' '], $text);

        return mb_strtolower(trim((string)preg_replace('/\s+/', ' ', $text)), 'UTF-8');
    }

    /** Every project and program a row may name. */
    function pti_targets(mysqli $conn): array
    {
        $targets = [];
        foreach ([
            'project' => 'SELECT project_id AS id, project_code AS code, project_name AS name FROM projects ORDER BY project_name',
            'program' => 'SELECT id, program_code AS code, program_name AS name FROM programs ORDER BY program_name',
        ] as $type => $sql) {
            $result = $conn->query($sql);
            while ($result && ($row = $result->fetch_assoc())) {
                $targets[] = [
                    'type' => $type,
                    'id' => (int)$row['id'],
                    'code' => trim((string)$row['code']),
                    'name' => trim((string)$row['name']),
                ];
            }
        }

        return $targets;
    }

    /**
     * The project or program a row names.
     *
     * @return array{0: ?array, 1: string} the target, or null and what is wrong
     */
    function pti_resolve(array $targets, string $type, string $name): array
    {
        $typeKey = pti_key($type);
        $nameKey = pti_key($name);
        if ($typeKey !== '') {
            if (in_array($typeKey, ['project', 'projects'], true)) {
                $typeKey = 'project';
            } elseif (in_array($typeKey, ['program', 'programs', 'programme', 'programmes'], true)) {
                $typeKey = 'program';
            } else {
                return [null, "'$type' is not valid in the Project or Program column. Write Project or Program"];
            }
        }
        $label = $typeKey !== '' ? $typeKey : 'project or program';
        if ($nameKey === '') {
            return [null, "The $label name or code is required"];
        }

        $pool = array_filter($targets, static fn(array $t): bool => $typeKey === '' || $t['type'] === $typeKey);

        // A code match wins over a name match, as codes are meant to be unique.
        $matchers = [
            static fn(array $t): bool => $t['code'] !== '' && pti_key($t['code']) === $nameKey,
            static fn(array $t): bool => $t['name'] !== '' && pti_key($t['name']) === $nameKey,
            static fn(array $t): bool => $t['code'] !== '' && pti_key($t['code'] . ' - ' . $t['name']) === $nameKey,
        ];
        foreach ($matchers as $matches) {
            $found = array_values(array_filter($pool, $matches));
            if (count($found) === 1) {
                return [$found[0], ''];
            }
            if (count($found) > 1) {
                return [null, $typeKey === ''
                    ? "'$name' matches more than one entry. Fill in the Project or Program column and use the code"
                    : "More than one $label is called '$name'. Use its code instead"];
            }
        }

        return [null, "No $label found with the name or code '$name'"];
    }

    /**
     * Column key => position in this file, read from its heading row, so columns
     * may be in any order. Null when the headings are not recognised.
     */
    function pti_header_map(array $headers): ?array
    {
        $plain = static fn($h): string => (string)preg_replace('/[^a-z]/', '', strtolower((string)$h));
        $known = [];
        foreach (pti_columns() as $key => $heading) {
            $known[$plain($heading)] = $key;
        }
        $known += [
            'type' => 'link_type', 'projectprogram' => 'link_type', 'programproject' => 'link_type',
            'programorproject' => 'link_type', 'programprojectnameorcode' => 'link_name',
            'companyname' => 'company', 'organisation' => 'company', 'organization' => 'company',
            'subcountry' => 'subcounty', 'dob' => 'date_of_birth', 'pwd' => 'is_pwd',
        ];
        $map = [];
        foreach ($headers as $position => $heading) {
            $key = $known[$plain($heading)] ?? null;
            if ($key !== null && !isset($map[$key])) {
                $map[$key] = $position;
            }
        }

        return isset($map['first_name'], $map['last_name'], $map['gender']) ? $map : null;
    }

    /** The optional company column, added the first time it is needed. */
    function pti_company_ready(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready === null) {
            $has = static function () use ($conn): bool {
                $res = $conn->query("SHOW COLUMNS FROM beneficiaries LIKE 'company'");
                return $res && $res->num_rows > 0;
            };
            $ready = $has();
            if (!$ready) {
                try {
                    $conn->query('ALTER TABLE beneficiaries ADD COLUMN company VARCHAR(150) NULL DEFAULT NULL');
                } catch (Throwable $e) {
                    error_log('[participant-import] company column: ' . $e->getMessage());
                }
                $ready = $has();
            }
        }

        return $ready;
    }

    /** Save a participant's company; blank clears it unless $onlyIfEmpty. */
    function pti_save_company(mysqli $conn, int $beneficiaryId, string $company, bool $onlyIfEmpty = false): bool
    {
        $company = mb_substr(trim($company), 0, 150, 'UTF-8');
        if ($company === '' && $onlyIfEmpty) {
            return true;
        }
        if (!pti_company_ready($conn)) {
            return $company === '';
        }
        $stmt = $conn->prepare("UPDATE beneficiaries SET company = NULLIF(?, '') WHERE beneficiary_id = ?"
            . ($onlyIfEmpty ? " AND (company IS NULL OR company = '')" : ''));
        if (!$stmt || !$stmt->bind_param('si', $company, $beneficiaryId) || !$stmt->execute()) {
            error_log('[participant-import] company: ' . ($stmt ? $stmt->error : $conn->error));
            return false;
        }
        $stmt->close();

        return true;
    }

    /** Link a participant: 'linked', 'already' or 'failed'. */
    function pti_link(mysqli $conn, array $target, int $beneficiaryId): string
    {
        [$table, $column] = $target['type'] === 'project'
            ? ['project_beneficiaries', 'project_id']
            : ['programs_beneficiaries', 'program_id'];

        $check = $conn->prepare("SELECT 1 FROM $table WHERE $column = ? AND beneficiary_id = ? LIMIT 1");
        if (!$check) {
            error_log('[participant-import] link check: ' . $conn->error);
            return 'failed';
        }
        $check->bind_param('ii', $target['id'], $beneficiaryId);
        $check->execute();
        $exists = $check->get_result()->num_rows > 0;
        $check->close();
        if ($exists) {
            return 'already';
        }

        $insert = $conn->prepare($target['type'] === 'project'
            ? "INSERT INTO project_beneficiaries (project_id, beneficiary_id, participation_type, status, enrollment_date) VALUES (?, ?, 'Other', 'Active', NOW())"
            : "INSERT INTO programs_beneficiaries (program_id, beneficiary_id, status, enrollment_date) VALUES (?, ?, 'Active', NOW())");
        if (!$insert || !$insert->bind_param('ii', $target['id'], $beneficiaryId) || !$insert->execute()) {
            error_log('[participant-import] link: ' . ($insert ? $insert->error : $conn->error));
            return 'failed';
        }
        $insert->close();

        return 'linked';
    }
}
