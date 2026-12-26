<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Applicant profile columns for the Manage Applications exports
|--------------------------------------------------------------------------
| District / location, gender, PWD, refugee, stage and sector live in different
| places depending on how the application came in:
|   standard form   district, city_town, contact_gender, business_stage,
|                   sector_focus (JSON), founders / other_team_members (JSON
|                   rows with gender and pwd_status)
|   custom form     form_answers JSON (matched on the question label)
|   CSV import      physical_address, founder_gender, business_stage
| A blank value means the applicant was not asked or did not answer.
*/

require_once __DIR__ . '/application-forms.php';

if (!function_exists('apx_profiles')) {
    /**
     * Profiles of every application of one opportunity, keyed by
     * application_id: location, gender, pwd, refugee, stage, sector.
     */
    function apx_profiles(mysqli $conn, int $opportunityId): array
    {
        // Older databases lack some of these columns: select only what exists.
        $wanted = [
            'district', 'city_town', 'physical_address', 'contact_gender', 'founder_gender',
            'founders', 'other_team_members', 'business_stage', 'product_stage',
            'sector_focus', 'sector', 'form_answers',
        ];
        $existing = [];
        $res = $conn->query('SHOW COLUMNS FROM `applications`');
        while ($res && ($col = $res->fetch_assoc())) {
            $existing[] = $col['Field'];
        }
        $columns = array_merge(['application_id'], array_values(array_intersect($wanted, $existing)));

        $stmt = $conn->prepare(
            'SELECT `' . implode('`, `', $columns) . '` FROM applications WHERE opportunity_id = ?'
        );
        if (!$stmt) {
            throw new RuntimeException('Could not load the applicant profiles: ' . ims_db_error($conn->error));
        }
        $stmt->bind_param('i', $opportunityId);
        $stmt->execute();
        $res = $stmt->get_result();

        $form = apf_load_form($conn, $opportunityId);
        $questions = $form['questions'] ?? [];

        $profiles = [];
        while ($row = $res->fetch_assoc()) {
            $profiles[(int)$row['application_id']] = apx_profile($row, $questions);
        }
        $stmt->close();

        return $profiles;
    }

    /** One application row => location, gender, pwd, refugee, stage, sector. */
    function apx_profile(array $row, array $questions = []): array
    {
        $text = static fn(string $key): string => trim((string)($row[$key] ?? ''));
        $answers = apx_form_answers($text('form_answers'), $questions);
        $founders = apx_json_list($text('founders'));
        $people = array_merge($founders, apx_json_list($text('other_team_members')));

        // District, then town when it adds something.
        $district = $text('district') ?: apx_find_answer($answers, '/\bdistrict\b/i');
        $location = $district;
        $town = $text('city_town');
        if ($town !== '' && strcasecmp($town, $location) !== 0) {
            $location = $location === '' ? $town : $location . ', ' . $town;
        }
        $location = $location
            ?: $text('physical_address')
            ?: apx_find_answer($answers, '/\b(location|address|where (do you live|are you (based|located)|is your .*(based|located)))\b/i', '/e-?mail/i');

        // Main contact first, then the founders.
        $gender = $text('contact_gender')
            ?: apx_find_answer($answers, '/^\W*((your|applicant\S*|contact\S*( person\S*)?|founder\S*) )?(gender|sex)\b|\bwhat is your (gender|sex)\b/i')
            ?: $text('founder_gender')
            ?: implode(', ', apx_unique(array_column(array_filter($founders, 'is_array'), 'gender')));

        $sectors = apx_unique(apx_json_list($text('sector_focus')));
        $sector = implode(', ', $sectors)
            ?: $text('sector')
            ?: apx_find_answer($answers, '/\b(sectors?|industry|industries|focus areas?)\b/i');

        return [
            'location' => $location,
            'place'    => apx_place($district ?: $town ?: $location),
            'gender'   => $gender,
            'pwd'      => apx_pwd($answers, $people),
            'refugee'  => apx_refugee($answers),
            'stage'    => $text('business_stage') ?: apx_find_answer($answers, '/\bstage\b/i') ?: $text('product_stage'),
            'sector'   => $sector,
            'dob'      => apx_dob(apx_find_answer($answers, '/\bbirth|\bD\.?O\.?B\b/i')),
        ];
    }

    /**
     * A date of birth as "Y-m-d" (sorts and opens in Excel as a date); the
     * applicant's own text when it is not a full date ("2001--05" drafts).
     */
    function apx_dob(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $value, $m)) {
            return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) : $value;
        }
        $ts = $value !== '' && preg_match('/\d{4}/', $value) ? strtotime($value) : false;

        return $ts ? date('Y-m-d', $ts) : $value;
    }

    /** "05 Mar 2001 (25)" for the list; the stored text when it is not a date. */
    function apx_dob_label(string $dob): string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob)) {
            return $dob;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dob);
        if (!$date) {
            return $dob;
        }
        $age = $date->diff(new DateTimeImmutable('today'))->y;

        return $date->format('d M Y') . ($date < new DateTimeImmutable('today') ? ' (' . $age . ')' : '');
    }

    /*
    | Every application question, for the CSV: each question of the
    | opportunity's custom form (plus questions since removed that someone
    | answered), then the standard-form fields that at least one exported
    | application filled in. Columns already in apx_columns() are left out.
    */

    /**
     * ['headings' => [key => heading], 'values' => [application_id => [key => text]]]
     * for the given applications of one opportunity.
     */
    function apx_question_columns(mysqli $conn, int $opportunityId, array $applicationIds): array
    {
        $wanted = array_flip(array_map('intval', $applicationIds));
        $headings = [];
        $values = [];
        if (!$wanted) {
            return ['headings' => [], 'values' => []];
        }

        $form = apf_load_form($conn, $opportunityId);
        $questions = (array)($form['questions'] ?? []);
        $labels = [];
        foreach ($questions as $q) {
            if (!in_array($q['type'] ?? '', apf_display_types(), true) && ($q['id'] ?? '') !== '') {
                $labels['q:' . $q['id']] = trim((string)($q['label'] ?? '')) ?: 'Question';
            }
        }

        $stmt = $conn->prepare('SELECT * FROM applications WHERE opportunity_id = ?');
        if (!$stmt) {
            throw new RuntimeException('Could not load the application answers: ' . ims_db_error($conn->error));
        }
        $stmt->bind_param('i', $opportunityId);
        $stmt->execute();
        $res = $stmt->get_result();

        $standard = [];   // column => heading, in table order
        while ($row = $res->fetch_assoc()) {
            $id = (int)$row['application_id'];
            if (!isset($wanted[$id])) {
                continue;
            }
            $cells = [];
            foreach (apx_answers_by_id((string)($row['form_answers'] ?? ''), $questions) as $qid => [$label, $text]) {
                $key = 'q:' . $qid;
                $labels[$key] ??= $label !== '' ? $label : 'Question';
                $cells[$key] = $text;
            }
            foreach ($row as $column => $value) {
                if (apx_internal_column((string)$column)) {
                    continue;
                }
                $text = apx_field_text($value);
                if ($text !== '') {
                    $standard[$column] ??= apx_column_heading((string)$column);
                    $cells['s:' . $column] = $text;
                }
            }
            $values[$id] = $cells;
        }
        $stmt->close();

        foreach ($labels as $key => $label) {
            $headings[$key] = $label;
        }
        foreach ($standard as $column => $heading) {
            $headings['s:' . $column] = $heading;
        }

        // Two questions worded the same: number them so Excel shows both.
        $seen = [];
        foreach ($headings as $key => $heading) {
            $n = $seen[strtolower($heading)] = ($seen[strtolower($heading)] ?? 0) + 1;
            if ($n > 1) {
                $headings[$key] = $heading . ' (' . $n . ')';
            }
        }

        return ['headings' => $headings, 'values' => $values];
    }

    /** [question id => [label, text]] of a custom-form response; drafts use the live questions. */
    function apx_answers_by_id(string $json, array $questions): array
    {
        $data = $json !== '' ? json_decode($json, true) : null;
        if (!is_array($data)) {
            return [];
        }

        $out = [];
        foreach ((array)($data['answers'] ?? []) as $item) {
            if (is_array($item) && (string)($item['id'] ?? '') !== '') {
                $text = trim(apf_answer_text((string)($item['type'] ?? ''), $item['value'] ?? ''));
                if ($text !== '') {
                    $out[(string)$item['id']] = [(string)($item['label'] ?? ''), $text];
                }
            }
        }

        $raw = (array)($data['raw']['f'] ?? []);
        $rawOther = (array)($data['raw']['f_other'] ?? []);
        foreach ($raw ? $questions : [] as $q) {
            $id = (string)($q['id'] ?? '');
            if ($id === '' || isset($out[$id]) || !isset($raw[$id]) || in_array($q['type'] ?? '', apf_display_types(), true)) {
                continue;
            }
            $parts = [];
            foreach ((array)$raw[$id] as $sub => $value) {
                if ($value === '__other__') {
                    $value = is_scalar($rawOther[$id] ?? null) ? $rawOther[$id] : '';
                }
                if (is_scalar($value) && trim((string)$value) !== '') {
                    $parts[] = (($q['type'] ?? '') === 'group' && is_string($sub) ? $sub . ': ' : '') . trim((string)$value);
                }
            }
            if (($q['type'] ?? '') === 'date' && count($parts) === 1) {
                $parts = [apf_answer_text('date', $parts[0])];   // "05 Mar 2001", as on submitted answers
            }
            if ($parts) {
                $out[$id] = [(string)($q['label'] ?? ''), implode(($q['type'] ?? '') === 'group' ? '; ' : ', ', $parts)];
            }
        }

        return $out;
    }

    /** Applications columns that are not answers, or are exported already. */
    function apx_internal_column(string $column): bool
    {
        static $skip = [
            'application_id', 'opportunity_id', 'form_answers', 'submitted_by', 'startup_name',
            'contact_person', 'email', 'phone', 'funding_sought', 'team_size', 'status',
            'submitted_at', 'created_at', 'updated_at', 'deleted_at', 'business_stage',
            'registry_startup_uuid', 'rejection_reason', 'questions_rev', 'company_checked', 'verified',
        ];

        return in_array($column, $skip, true)
            || (bool)preg_match('/(^|_)id$|_ids?$|_uuid$|token|password|hash|secret|^ai_|^nsp_|_json$|_by$|_at$/i', $column);
    }

    /** "problem_statement" => "Problem Statement". */
    function apx_column_heading(string $column): string
    {
        $heading = ucwords(str_replace('_', ' ', (string)preg_replace('/_path$/', '', $column)));

        return (string)preg_replace(['/\bPwd\b/', '/\bMel\b/', '/\bPdpo\b/', '/\bUrl\b/'], ['PWD', 'MEL', 'PDPO', 'URL'], $heading);
    }

    /**
     * A stored field as text: JSON lists ("Health, Education") and rows of
     * people ("name: Jane, role: CEO; name: ...") are flattened.
     */
    function apx_field_text(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $text = trim((string)$value);
        if ($text === '' || ($text[0] !== '[' && $text[0] !== '{')) {
            return $text;
        }
        $data = json_decode($text, true);
        if (!is_array($data)) {
            return $text;
        }
        $flat = static function (mixed $item) use (&$flat): string {
            if (!is_array($item)) {
                return is_scalar($item) ? trim((string)$item) : '';
            }
            $parts = [];
            foreach ($item as $k => $v) {
                $v = $flat($v);
                if ($v !== '') {
                    $parts[] = is_string($k) ? str_replace('_', ' ', $k) . ': ' . $v : $v;
                }
            }
            return implode(array_is_list($item) && !array_filter($item, 'is_array') ? ', ' : (array_is_list($item) ? '; ' : ', '), $parts);
        };

        return $flat($data);
    }

    /**
     * District to filter by: "KAMPALA", "kampala district" and the address
     * "Plot 45, Ntinda, Kampala" are all "Kampala"; '' when not given.
     */
    function apx_place(string $text): string
    {
        $parts = array_values(array_filter(
            array_map(static fn(string $part): string => trim($part, " \t\r\n.-"), preg_split('/[,;\n]+/', $text) ?: []),
            static fn(string $part): bool => $part !== '' && strcasecmp($part, 'Uganda') !== 0
        ));
        $place = (string)preg_replace('/\s+/u', ' ', (string)end($parts));
        $place = (string)preg_replace('/^district( of)? | district$/i', '', $place);

        return mb_convert_case($place, MB_CASE_TITLE, 'UTF-8');
    }

    /**
     * "Yes", "No", the applicant's own answer ("Prefer not to say") or ''.
     * The standard form asks per founder / team member, so "Yes (2)" is the
     * number of people with a disability in the team.
     */
    function apx_pwd(array $answers, array $people): string
    {
        // Only questions about the applicant, not "does your product serve PWDs?".
        $answer = apx_find_answer(
            $answers,
            '/\b(are you|do you (identify|have|live|consider))\b.*(disabilit|disabled|\bpwds?\b)|^\W*(pwds?|disability|person with (a )?disabilit\w+)( status)?\W*$/i'
        );
        if ($answer !== '') {
            return apx_yes_no($answer) ?? $answer;
        }

        $yes = 0;
        $no = 0;
        foreach ($people as $person) {
            if (!is_array($person)) {
                continue;
            }
            $status = trim((string)($person['pwd_status'] ?? ''));
            $type = trim((string)($person['pwd_type'] ?? ''));
            $known = apx_yes_no($status);
            if ($known === 'Yes' || ($status === '' && $type !== '' && apx_yes_no($type) !== 'No')) {
                $yes++;
            } elseif ($known === 'No') {
                $no++;
            }
        }

        return $yes > 0 ? 'Yes (' . $yes . ')' : ($no > 0 ? 'No' : '');
    }

    /**
     * "Yes", "No", the applicant's own answer or ''. Older forms asked one
     * question for refugees and displaced people: its "Yes" does not say which.
     */
    function apx_refugee(array $answers): string
    {
        $combined = '/refugee.*displaced|displaced.*refugee/i';
        $about = '/\b(are you|do you (identify|consider))\b.*\brefugee\b|^\W*refugee( status)?\W*$/i';
        $answer = apx_find_answer($answers, $about, $combined);
        if ($answer !== '') {
            return apx_yes_no($answer) ?? $answer;
        }
        $answer = apx_find_answer($answers, $combined);

        return apx_yes_no($answer) === 'Yes' ? 'Yes (refugee or IDP)' : (apx_yes_no($answer) ?? $answer);
    }

    /** Typed "Y", "yes", "N/A", "none"... => Yes / No; null when unclear. */
    function apx_yes_no(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('/^(y|yes|true|1|pwd)\b/i', $value)) {
            return 'Yes';
        }
        if (preg_match('/^(n|no|none|nil|false|0|n\/a|not applicable)\b/i', $value)) {
            return 'No';
        }

        return null;
    }

    /** [label => text] of a custom-form response; drafts use the live questions. */
    function apx_form_answers(string $json, array $questions): array
    {
        $data = $json !== '' ? json_decode($json, true) : null;
        if (!is_array($data)) {
            return [];
        }

        $out = [];
        foreach ((array)($data['answers'] ?? []) as $item) {
            if (is_array($item)) {
                $out[] = [
                    (string)($item['label'] ?? ''),
                    trim(apf_answer_text((string)($item['type'] ?? ''), $item['value'] ?? '')),
                ];
            }
        }

        $raw = (array)($data['raw']['f'] ?? []);
        $rawOther = (array)($data['raw']['f_other'] ?? []);
        foreach ($raw ? $questions : [] as $q) {
            $id = (string)($q['id'] ?? '');
            if (!isset($raw[$id]) || ($q['type'] ?? '') === 'group') {
                continue;
            }
            $values = [];
            foreach ((array)$raw[$id] as $value) {
                if ($value === '__other__') {
                    $value = is_scalar($rawOther[$id] ?? null) ? $rawOther[$id] : '';
                }
                if (is_scalar($value) && trim((string)$value) !== '') {
                    $values[] = trim((string)$value);
                }
            }
            $out[] = [(string)($q['label'] ?? ''), implode(', ', $values)];
        }

        return array_values(array_filter($out, static fn(array $a): bool => $a[1] !== ''));
    }

    /** First answer whose question label matches. */
    function apx_find_answer(array $answers, string $pattern, string $except = ''): string
    {
        foreach ($answers as [$label, $value]) {
            if (preg_match($pattern, $label) && ($except === '' || !preg_match($except, $label))) {
                return $value;
            }
        }

        return '';
    }

    function apx_json_list(string $json): array
    {
        $data = $json !== '' ? json_decode($json, true) : null;

        return is_array($data) ? array_values($data) : [];
    }

    /** Trimmed, non-empty, de-duplicated text values. */
    function apx_unique(array $values): array
    {
        $values = array_map(static fn($v): string => trim((string)$v), array_filter($values, 'is_scalar'));

        return array_values(array_unique(array_filter($values, static fn(string $v): bool => $v !== '')));
    }

    /**
     * Columns staff can pick for the export, in output order:
     * key => [heading, group in the column picker, relative width in the PDF].
     */
    function apx_columns(): array
    {
        return [
            'id'        => ['ID', 'Application', 4],
            'startup'   => ['Startup', 'Application', 12],
            'contact'   => ['Contact', 'Contact', 9],
            'applicant' => ['Applicant', 'Contact', 9],
            'email'     => ['Email', 'Contact', 18],
            'phone'     => ['Phone', 'Contact', 9],
            'location'  => ['District / Location', 'Profile', 10],
            'gender'    => ['Gender', 'Profile', 7],
            'dob'       => ['Date of Birth', 'Profile', 8],
            'pwd'       => ['PWDs', 'Profile', 6],
            'refugee'   => ['Refugee', 'Profile', 7],
            'stage'     => ['Stage', 'Business', 9],
            'sector'    => ['Sector', 'Business', 14],
            'team_size' => ['Team Size', 'Business', 5],
            'funding'   => ['Funding Sought', 'Business', 8],
            'attended'  => ['Events Attended', 'Application', 10],
            'status'    => ['Status', 'Application', 8],
            'submitted' => ['Submitted', 'Application', 8],
            // CSV only: one column per application question (apx_question_columns()).
            'questions' => ['All application questions (CSV only)', 'Answers', 0],
        ];
    }

    /** "startup,gender" from the URL => valid column keys; all when none are valid. */
    function apx_selected_columns(mixed $requested): array
    {
        $all = array_keys(apx_columns());
        $picked = is_string($requested) ? array_intersect($all, explode(',', $requested)) : [];

        return $picked ? array_values($picked) : $all;
    }

    /** One cell of an application row that already carries its 'profile'. */
    function apx_cell(string $key, array $a): mixed
    {
        return match ($key) {
            'id'        => $a['application_id'],
            'startup'   => $a['startup_name'],
            'contact'   => $a['contact_person'],
            'applicant' => $a['applicant_name'],
            'funding'   => $a['funding_sought'],
            'submitted' => $a['submitted_at'],
            'location', 'gender', 'pwd', 'refugee', 'stage', 'sector', 'dob' => $a['profile'][$key] ?? '',
            default     => $a[$key] ?? '',
        };
    }
}
