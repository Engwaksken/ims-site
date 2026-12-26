<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Custom application forms (Google-Forms style), one per opportunity
|--------------------------------------------------------------------------
| Staff build a form for each opportunity on /opportunity-form-builder. When
| an opportunity has an enabled form, /submit-application sends applicants
| to /apply-form, which renders that form instead of the standard fixed one.
|
| Storage
|   application_forms            one row per opportunity: title, intro,
|                                confirmation text, questions (JSON)
|   applications.form_id         the form a response was made with
|   applications.form_answers    JSON snapshot: every answer with the
|                                question label as it was when submitted
|   application_opportunities.project_id / program_id
|                                the project or programme the call is for
|
| Responses are ordinary `applications` rows, so manage-applications,
| reviews, scoring and status changes keep working. Questions can be mapped
| to the standard columns (contact name, email, phone, organisation, ...)
| so lists and searches show something useful.
|
| A form question is an array:
|   id, type, label, help, required, options[], other, max_words,
|   max_length, rows[], scale_max, scale_min_label, scale_max_label,
|   body (rich HTML for info/consent), maps_to, show_if {q, value}
*/

require_once __DIR__ . '/application-uploads.php';

if (!function_exists('apf_types')) {
    /** Question types offered in the builder. */
    function apf_types(): array
    {
        return [
            'short_text' => 'Short answer',
            'paragraph'  => 'Paragraph',
            'single'     => 'Multiple choice',
            'multi'      => 'Checkboxes',
            'dropdown'   => 'Dropdown',
            'email'      => 'Email',
            'phone'      => 'Phone number',
            'number'     => 'Number',
            'date'       => 'Date',
            'scale'      => 'Linear scale',
            'group'      => 'Group of short answers',
            'file'       => 'File upload',
            'consent'    => 'Consent / agreement',
            'info'       => 'Text block (no answer)',
            'section'    => 'Section (new page)',
        ];
    }

    /** Standard application columns a question can fill. */
    function apf_map_targets(): array
    {
        return [
            ''             => 'Not mapped',
            'full_name'    => 'Applicant full name',
            'given_name'   => 'Applicant given / first name',
            'surname'      => 'Applicant surname',
            'email'        => 'Applicant email',
            'phone'        => 'Applicant phone',
            'gender'       => 'Applicant gender',
            'organisation' => 'Business / organisation name',
            'district'     => 'District',
        ];
    }

    /**
     * Can this question sit half a row wide (two per row)? width "half" /
     * "full" from the builder; otherwise short answers do automatically.
     */
    function apf_is_half(array $q): bool
    {
        $width = (string)($q['width'] ?? '');
        if ($width !== '') {
            return $width === 'half';
        }
        // Long questions read badly in half a row.
        if (mb_strlen((string)($q['label'] ?? '')) > 70) {
            return false;
        }
        // Region + district side by side need the whole row.
        if (apf_is_region_district($q)) {
            return false;
        }

        switch ($q['type'] ?? '') {
            case 'email':
            case 'phone':
            case 'number':
            case 'date':
            case 'dropdown':
                return true;
            case 'short_text':
                return empty($q['max_words']);
            case 'single':
                $options = $q['options'] ?? [];
                if (count($options) > 3 || !empty($q['other'])) {
                    return false;
                }
                foreach ($options as $option) {
                    if (mb_strlen((string)$option) > 20) {
                        return false;
                    }
                }
                return $options !== [];
            default:
                return false;
        }
    }

    /** Types whose box can show placeholder text. */
    function apf_placeholder_types(): array
    {
        return ['short_text', 'paragraph', 'email', 'phone', 'number', 'dropdown', 'group'];
    }

    /** Placeholder shown in a question's box: its own, or a sensible default. */
    function apf_placeholder(array $q): string
    {
        $own = trim((string)($q['placeholder'] ?? ''));
        if ($own !== '') {
            return $own;
        }

        return match ($q['type'] ?? '') {
            'short_text' => 'Your answer',
            'paragraph'  => !empty($q['max_words']) ? 'Your answer (max ' . (int)$q['max_words'] . ' words)' : 'Your answer',
            'email'      => 'name@example.com',
            'phone'      => 'e.g. 0772 123 456',
            'number'     => 'e.g. 100',
            'dropdown'   => 'Choose',
            'group'      => 'Your answer',
            default      => '',
        };
    }

    /*
    | Answer checks: Uganda National ID Number (NIN) and phone numbers.
    | public/js/apply-form.js repeats the same rules in the browser.
    */

    /**
     * Answer formats the builder offers per question type. An empty format
     * means "auto": worked out from the question's wording (apf_is_* below).
     */
    function apf_formats(): array
    {
        return [
            'short_text' => ['nin' => 'Uganda NIN (14 characters)'],
            'number'     => ['year' => 'Year (dropdown)', 'number' => 'Any number'],
            'date'       => ['dob' => 'Date of birth (day, month, year dropdowns)', 'date' => 'Date picker'],
            'dropdown'   => ['region' => 'Uganda district, chosen by region', 'plain' => 'Plain list'],
        ];
    }

    /** A year (e.g. "In what year was the business established?"): a year dropdown. */
    function apf_is_year(array $q): bool
    {
        if (($q['type'] ?? '') !== 'number') {
            return false;
        }
        $format = (string)($q['format'] ?? '');
        if ($format !== '') {
            return $format === 'year';
        }

        return (bool)preg_match('/\b(what|which)\s+year\b|\byear\s+(of\s+)?(establish|found|start|incorporat|registr)|\byear\s+(established|founded|started|registered)\b/i', (string)($q['label'] ?? ''));
    }

    /** Oldest year offered in year dropdowns. */
    function apf_year_min(): int
    {
        return 1900;
    }

    /** A date of birth: three dropdowns (day, month, year). */
    function apf_is_dob(array $q): bool
    {
        if (($q['type'] ?? '') !== 'date') {
            return false;
        }
        $format = (string)($q['format'] ?? '');
        if ($format !== '') {
            return $format === 'dob';
        }

        return (bool)preg_match('/\bbirth|\bD\.?O\.?B\b/i', (string)($q['label'] ?? ''));
    }

    /**
     * Day/month/year dropdowns post f_date[id][d|m|y]; fold them into f[id]
     * as "Y-m-d". Blanks are kept ("2001--05") so a half-filled answer is
     * shown again and reported, not silently dropped.
     */
    function apf_merge_date_parts(array $f, mixed $parts): array
    {
        if (!is_array($parts)) {
            return $f;
        }
        foreach ($parts as $id => $p) {
            if (!is_string($id) || !preg_match('/^q[a-z0-9]{4,20}$/', $id) || !is_array($p)) {
                continue;
            }
            $d = preg_replace('/\D+/', '', (string)($p['d'] ?? '')) ?? '';
            $m = preg_replace('/\D+/', '', (string)($p['m'] ?? '')) ?? '';
            $y = preg_replace('/\D+/', '', (string)($p['y'] ?? '')) ?? '';
            if ($d === '' && $m === '' && $y === '') {
                $f[$id] = '';
                continue;
            }
            $f[$id] = substr($y, 0, 4) . '-' . ($m !== '' ? str_pad(substr($m, 0, 2), 2, '0', STR_PAD_LEFT) : '')
                . '-' . ($d !== '' ? str_pad(substr($d, 0, 2), 2, '0', STR_PAD_LEFT) : '');
        }

        return $f;
    }

    /** Uganda districts by region (2024 list). */
    function apf_uganda_regions(): array
    {
        return [
            'Central' => [
                'Buikwe', 'Bukomansimbi', 'Butambala', 'Buvuma', 'Gomba', 'Kalangala', 'Kalungu', 'Kampala',
                'Kasanda', 'Kayunga', 'Kiboga', 'Kyankwanzi', 'Kyotera', 'Luwero', 'Lwengo', 'Lyantonde', 'Masaka',
                'Mityana', 'Mpigi', 'Mubende', 'Mukono', 'Nakaseke', 'Nakasongola', 'Rakai', 'Sembabule', 'Wakiso',
            ],
            'Eastern' => [
                'Amuria', 'Budaka', 'Bududa', 'Bugiri', 'Bugweri', 'Bukedea', 'Bukwo', 'Bulambuli', 'Busia',
                'Butaleja', 'Butebo', 'Buyende', 'Iganga', 'Jinja', 'Kaberamaido', 'Kalaki', 'Kaliro', 'Kamuli',
                'Kapchorwa', 'Kapelebyong', 'Katakwi', 'Kibuku', 'Kumi', 'Kween', 'Luuka', 'Manafwa', 'Mayuge',
                'Mbale', 'Namayingo', 'Namisindwa', 'Namutumba', 'Ngora', 'Pallisa', 'Serere', 'Sironko', 'Soroti',
                'Tororo',
            ],
            'Northern' => [
                'Abim', 'Adjumani', 'Agago', 'Alebtong', 'Amolatar', 'Amudat', 'Amuru', 'Apac', 'Arua', 'Dokolo',
                'Gulu', 'Kaabong', 'Karenga', 'Kitgum', 'Koboko', 'Kole', 'Kotido', 'Kwania', 'Lamwo', 'Lira',
                'Madi-Okollo', 'Maracha', 'Moroto', 'Moyo', 'Nabilatuk', 'Nakapiripirit', 'Napak', 'Nebbi', 'Nwoya',
                'Obongi', 'Omoro', 'Otuke', 'Oyam', 'Pader', 'Pakwach', 'Terego', 'Yumbe', 'Zombo',
            ],
            'Western' => [
                'Buhweju', 'Buliisa', 'Bundibugyo', 'Bunyangabu', 'Bushenyi', 'Hoima', 'Ibanda', 'Isingiro', 'Kabale',
                'Kabarole', 'Kagadi', 'Kakumiro', 'Kamwenge', 'Kanungu', 'Kasese', 'Kazo', 'Kibaale', 'Kikuube',
                'Kiruhura', 'Kiryandongo', 'Kisoro', 'Kitagwenda', 'Kyegegwa', 'Kyenjojo', 'Masindi', 'Mbarara',
                'Mitooma', 'Ntoroko', 'Ntungamo', 'Rubanda', 'Rubirizi', 'Rukiga', 'Rukungiri', 'Rwampara', 'Sheema',
            ],
        ];
    }

    /** Region of a district ('' when unknown). */
    function apf_district_region(string $district): string
    {
        $district = mb_strtolower(trim($district));
        foreach (apf_uganda_regions() as $region => $districts) {
            foreach ($districts as $d) {
                if (mb_strtolower($d) === $district) {
                    return $region;
                }
            }
        }

        return '';
    }

    /**
     * A district dropdown shown as Region first, then that region's
     * districts. Set in the builder, or auto for a district question whose
     * options are mostly Ugandan districts.
     */
    function apf_is_region_district(array $q): bool
    {
        if (($q['type'] ?? '') !== 'dropdown') {
            return false;
        }
        $format = (string)($q['format'] ?? '');
        if ($format !== '') {
            return $format === 'region';
        }
        if (($q['maps_to'] ?? '') !== 'district' && !preg_match('/\bdistrict\b/i', (string)($q['label'] ?? ''))) {
            return false;
        }
        $options = $q['options'] ?? [];
        if (count($options) < 4) {
            return false;
        }
        $known = 0;
        foreach ($options as $option) {
            if (apf_district_region((string)$option) !== '') {
                $known++;
            }
        }

        return $known * 2 >= count($options);
    }

    /**
     * The applicant's email and phone questions are always required (the
     * account, login details and updates go there): for each, the question
     * saved as "Applicant email" / "Applicant phone", or else the form's
     * first Email / Phone question. Applies to forms saved before this rule.
     */
    function apf_require_contacts(array $questions): array
    {
        $helps = [
            'email' => 'We send your login details and application updates to this email.',
            'phone' => 'We may call or text you about your application on this number.',
        ];
        foreach ($helps as $kind => $help) {
            $target = null;
            foreach ($questions as $i => $q) {
                if (($q['type'] ?? '') === $kind && ($q['maps_to'] ?? '') === $kind) {
                    $target = $i;
                    break;
                }
            }
            if ($target === null) {
                foreach ($questions as $i => $q) {
                    if (($q['type'] ?? '') === $kind) {
                        $target = $i;
                        break;
                    }
                }
            }
            if ($target !== null && empty($questions[$target]['required'])) {
                $questions[$target]['required'] = true;
                if (preg_match('/if you have one/i', (string)($questions[$target]['help'] ?? ''))) {
                    $questions[$target]['help'] = $help;
                }
            }
        }

        return $questions;
    }

    /** Is this short-text question a NIN? Set in the builder, or named so. */
    function apf_is_nin(array $q): bool
    {
        if (($q['type'] ?? '') !== 'short_text') {
            return false;
        }
        if (($q['format'] ?? '') === 'nin') {
            return true;
        }

        return (bool)preg_match('/\bNIN\b|national\s+id(entification)?\s+(number|no\b)/i', (string)($q['label'] ?? ''));
    }

    function apf_nin_normalise(string $value): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', $value) ?? '');
    }

    /** Problem with a (normalised) NIN, or null when it looks right. */
    function apf_nin_problem(string $nin): ?string
    {
        $length = strlen($nin);
        if (!preg_match('/^[A-Z0-9]*$/', $nin)) {
            return 'the NIN has letters and numbers only.';
        }
        if ($length !== 14) {
            return "the NIN must be exactly 14 characters (you entered {$length}).";
        }
        if (!preg_match('/^[A-Z]{2}/', $nin)) {
            return 'the NIN starts with two letters, e.g. CM or CF.';
        }

        return null;
    }

    /**
     * Problem with a phone number, or null. Ugandan numbers: 10 digits from 0
     * (0772 123 456) or 12 digits with 256 (+256 772 123 456); other countries
     * with + and 8 to 15 digits.
     */
    function apf_phone_problem(string $value): ?string
    {
        $value = trim($value);
        if (!preg_match('/^\+?[0-9\s().-]+$/', $value)) {
            return 'use numbers only, e.g. 0772 123 456.';
        }
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        $n = strlen($digits);

        if (str_starts_with($digits, '256')) {
            return $n === 12 ? null : "a number with 256 must have 12 digits (you entered {$n}), e.g. +256 772 123 456.";
        }
        if (str_starts_with($value, '+')) {
            return $n >= 8 && $n <= 15 ? null : "an international number has 8 to 15 digits (you entered {$n}).";
        }
        if (str_starts_with($digits, '0')) {
            return $n === 10 ? null : "the phone number must have 10 digits (you entered {$n}), e.g. 0772 123 456.";
        }

        return 'start with 0 (e.g. 0772 123 456) or +256.';
    }

    function apf_choice_types(): array
    {
        return ['single', 'multi', 'dropdown'];
    }

    /** Types that hold no answer. */
    function apf_display_types(): array
    {
        return ['section', 'info'];
    }

    function apf_json(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        ) ?: '[]';
    }

    function apf_new_id(): string
    {
        return 'q' . bin2hex(random_bytes(5));
    }

    /** Rich text allowed in intros, text blocks and consent statements. */
    function apf_clean_html(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }

        $html = strip_tags($html, '<p><br><strong><b><em><i><u><ul><ol><li><a><h3><h4><blockquote>');
        $html = preg_replace('/\son\w+\s*=\s*(["\']).*?\1/isu', '', $html) ?? $html;
        $html = preg_replace('/\son\w+\s*=\s*[^\s>]+/isu', '', $html) ?? $html;
        $html = preg_replace('/\sstyle\s*=\s*(["\']).*?\1/isu', '', $html) ?? $html;
        $html = preg_replace('/(?:java|vb)script\s*:/iu', '', $html) ?? $html;
        $html = preg_replace('/data\s*:/iu', '', $html) ?? $html;

        return $html;
    }

    /** Plain text cut to a length, multibyte safe. */
    function apf_text(mixed $value, int $max = 500): string
    {
        if (is_array($value) || is_object($value)) {
            return '';
        }

        $value = trim(str_replace("\r\n", "\n", (string)$value));
        return mb_substr($value, 0, $max);
    }

    function apf_word_count(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }

        preg_match_all('/\S+/u', $value, $m);
        return count($m[0] ?? []);
    }

    /*
    |----------------------------------------------------------------------
    | Schema (self-provisioning; see migration 2026_12_03_application_forms.sql)
    |----------------------------------------------------------------------
    */
    function apf_column_exists(mysqli $conn, string $table, string $column): bool
    {
        $stmt = $conn->prepare(
            'SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        if (!$stmt) {
            return false;
        }

        $stmt->bind_param('ss', $table, $column);
        $stmt->execute();
        $n = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
        $stmt->close();

        return $n > 0;
    }

    function apf_ensure_schema(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }

        try {
            $conn->query(
                "CREATE TABLE IF NOT EXISTS `application_forms` (
                    `form_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `opportunity_id` INT NOT NULL,
                    `title` VARCHAR(255) NOT NULL DEFAULT '',
                    `intro_html` MEDIUMTEXT NULL,
                    `confirmation_message` TEXT NULL,
                    `questions` LONGTEXT NOT NULL,
                    `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
                    `updated_by` INT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`form_id`),
                    UNIQUE KEY `uq_application_forms_opportunity` (`opportunity_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            $adds = [
                ['application_opportunities', 'project_id', 'INT NULL DEFAULT NULL'],
                ['application_opportunities', 'program_id', 'INT NULL DEFAULT NULL'],
                ['applications', 'form_id', 'INT UNSIGNED NULL DEFAULT NULL'],
                ['applications', 'form_answers', 'LONGTEXT NULL'],
                ['application_forms', 'questions_rev', 'TINYINT NOT NULL DEFAULT 0'],
            ];

            foreach ($adds as [$table, $column, $definition]) {
                if (!apf_column_exists($conn, $table, $column)) {
                    if ($conn->query("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}") === false) {
                        error_log("application forms: could not add {$table}.{$column}: " . $conn->error);
                    }
                }
            }

            // Form responses may come from people without an account (like a
            // Google Form), so applications.submitted_by must accept NULL.
            $stmt = $conn->prepare(
                "SELECT COLUMN_TYPE, IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'applications' AND COLUMN_NAME = 'submitted_by'"
            );
            if ($stmt) {
                $stmt->execute();
                $col = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if ($col && strtoupper((string)$col['IS_NULLABLE']) === 'NO'
                    && preg_match('/^[a-z]+(\(\d+\))?( unsigned)?$/i', (string)$col['COLUMN_TYPE'])) {
                    if ($conn->query('ALTER TABLE `applications` MODIFY `submitted_by` ' . $col['COLUMN_TYPE'] . ' NULL DEFAULT NULL') === false) {
                        error_log('application forms: could not make applications.submitted_by nullable: ' . $conn->error);
                    }
                }
            }

            return $ready = apf_column_exists($conn, 'applications', 'form_answers');
        } catch (Throwable $e) {
            error_log('application forms schema: ' . $e->getMessage());
            return $ready = false;
        }
    }

    /*
    |----------------------------------------------------------------------
    | Cleaning a question list posted by the builder
    |----------------------------------------------------------------------
    */
    function apf_clean_lines(mixed $value, int $maxItems = 300, int $maxLen = 300): array
    {
        if (is_string($value)) {
            $value = preg_split('/\r\n|\r|\n/', $value) ?: [];
        }
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $line) {
            $line = apf_text($line, $maxLen);
            if ($line !== '' && !in_array($line, $out, true)) {
                $out[] = $line;
            }
            if (count($out) >= $maxItems) {
                break;
            }
        }

        return $out;
    }

    function apf_clean_questions(array $raw): array
    {
        $types = apf_types();
        $targets = apf_map_targets();
        $clean = [];
        $seen = [];

        foreach (array_slice($raw, 0, 400) as $q) {
            if (!is_array($q)) {
                continue;
            }

            $type = (string)($q['type'] ?? '');
            if (!isset($types[$type])) {
                continue;
            }

            $id = (string)($q['id'] ?? '');
            if (!preg_match('/^q[a-z0-9]{4,20}$/', $id) || isset($seen[$id])) {
                $id = apf_new_id();
            }
            $seen[$id] = true;

            $item = [
                'id'       => $id,
                'type'     => $type,
                'label'    => apf_text($q['label'] ?? '', 500),
                'help'     => apf_text($q['help'] ?? '', 1000),
                'required' => !empty($q['required']) && !in_array($type, apf_display_types(), true),
            ];

            if (in_array($type, apf_choice_types(), true)) {
                $item['options'] = apf_clean_lines($q['options'] ?? []);
                $item['other'] = !empty($q['other']);
            }
            if ($type === 'paragraph' || $type === 'short_text') {
                $item['max_words'] = max(0, min(5000, (int)($q['max_words'] ?? 0)));
            }
            if ($type === 'short_text') {
                $item['max_length'] = max(0, min(500, (int)($q['max_length'] ?? 0)));
            }
            $formats = apf_formats()[$type] ?? [];
            if ($formats) {
                $format = (string)($q['format'] ?? '');
                $item['format'] = isset($formats[$format]) ? $format : '';
            }
            if ($type === 'group') {
                $item['rows'] = apf_clean_lines($q['rows'] ?? [], 30, 200);
            }
            if (!in_array($type, ['section', 'info'], true)) {
                $item['width'] = in_array($q['width'] ?? '', ['half', 'full'], true) ? (string)$q['width'] : '';
            }
            if (in_array($type, apf_placeholder_types(), true)) {
                $item['placeholder'] = apf_text($q['placeholder'] ?? '', 150);
            }
            if ($type === 'scale') {
                $item['scale_max'] = max(2, min(10, (int)($q['scale_max'] ?? 5)));
                $item['scale_min_label'] = apf_text($q['scale_min_label'] ?? '', 60);
                $item['scale_max_label'] = apf_text($q['scale_max_label'] ?? '', 60);
            }
            if ($type === 'info' || $type === 'consent') {
                $item['body'] = apf_clean_html((string)($q['body'] ?? ''));
            }
            if (!in_array($type, apf_display_types(), true) && $type !== 'file') {
                $map = (string)($q['maps_to'] ?? '');
                $item['maps_to'] = isset($targets[$map]) ? $map : '';
            }

            $show = $q['show_if'] ?? null;
            if (is_array($show) && ($show['q'] ?? '') !== '' && apf_text($show['value'] ?? '', 300) !== '') {
                $item['show_if'] = ['q' => (string)$show['q'], 'value' => apf_text($show['value'], 300)];
            }

            // Applicant email and phone: always required.
            if (($type === 'email' || $type === 'phone') && ($item['maps_to'] ?? '') === $type) {
                $item['required'] = true;
            }

            if ($item['label'] === '' && !in_array($type, ['info', 'section'], true)) {
                $item['label'] = 'Untitled question';
            }

            $clean[] = $item;
        }

        // Conditions may only point at an earlier choice question.
        $earlier = [];
        foreach ($clean as &$item) {
            if (isset($item['show_if']) && !isset($earlier[$item['show_if']['q']])) {
                unset($item['show_if']);
            }
            if (in_array($item['type'], array_merge(apf_choice_types(), ['consent']), true)) {
                $earlier[$item['id']] = true;
            }
        }
        unset($item);

        return $clean;
    }

    /*
    |----------------------------------------------------------------------
    | Load / save
    |----------------------------------------------------------------------
    */
    function apf_load_form(mysqli $conn, int $opportunityId): ?array
    {
        if ($opportunityId < 1 || !apf_ensure_schema($conn)) {
            return null;
        }

        $stmt = $conn->prepare('SELECT * FROM application_forms WHERE opportunity_id = ? LIMIT 1');
        if (!$stmt) {
            return null;
        }

        $stmt->bind_param('i', $opportunityId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return null;
        }

        $questions = json_decode((string)$row['questions'], true);
        $row['questions'] = is_array($questions) ? $questions : [];
        $row['form_id'] = (int)$row['form_id'];
        $row['is_enabled'] = (int)$row['is_enabled'];

        if (isset($row['questions_rev']) && (int)$row['questions_rev'] < 1 && $row['questions']) {
            $row['questions'] = apf_upgrade_questions($row['questions'], (string)$row['title']);
            $json = apf_json($row['questions']);
            $stmt = $conn->prepare('UPDATE application_forms SET questions = ?, questions_rev = 1, updated_at = updated_at WHERE form_id = ? AND questions_rev = 0');
            if (!$stmt || !$stmt->bind_param('si', $json, $row['form_id']) || !$stmt->execute()) {
                error_log('application form upgrade: ' . ($stmt ? $stmt->error : $conn->error));
            }
        }

        return $row;
    }

    /** Enabled form with at least one answerable question, or null. */
    function apf_active_form(mysqli $conn, int $opportunityId): ?array
    {
        $form = apf_load_form($conn, $opportunityId);
        if (!$form || !$form['is_enabled']) {
            return null;
        }

        foreach ($form['questions'] as $q) {
            if (!in_array($q['type'] ?? '', apf_display_types(), true)) {
                return $form;
            }
        }

        return null;
    }

    function apf_save_form(
        mysqli $conn,
        int $opportunityId,
        string $title,
        string $intro,
        string $confirmation,
        array $questions,
        bool $enabled,
        int $userId
    ): bool {
        if (!apf_ensure_schema($conn)) {
            return false;
        }

        $json = apf_json(array_values($questions));
        $enabledInt = $enabled ? 1 : 0;

        $stmt = $conn->prepare(
            'INSERT INTO application_forms
                (opportunity_id, title, intro_html, confirmation_message, questions, is_enabled, updated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                title = VALUES(title),
                intro_html = VALUES(intro_html),
                confirmation_message = VALUES(confirmation_message),
                questions = VALUES(questions),
                is_enabled = VALUES(is_enabled),
                updated_by = VALUES(updated_by)'
        );
        if (!$stmt) {
            error_log('application form save prepare: ' . $conn->error);
            return false;
        }

        $stmt->bind_param('issssii', $opportunityId, $title, $intro, $confirmation, $json, $enabledInt, $userId);
        $ok = $stmt->execute();
        if (!$ok) {
            error_log('application form save: ' . $stmt->error);
        }
        $stmt->close();

        return $ok;
    }

    function apf_delete_form(mysqli $conn, int $opportunityId): void
    {
        if (!apf_ensure_schema($conn)) {
            return;
        }

        $stmt = $conn->prepare('DELETE FROM application_forms WHERE opportunity_id = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('i', $opportunityId);
            $stmt->execute();
            $stmt->close();
        }
    }

    /*
    |----------------------------------------------------------------------
    | Visibility (sections and "show if" conditions)
    |----------------------------------------------------------------------
    */
    function apf_matches(mixed $answer, string $expected): bool
    {
        if (is_array($answer)) {
            if (array_key_exists('choices', $answer)) {
                return in_array($expected, (array)$answer['choices'], true);
            }
            return in_array($expected, $answer, true);
        }

        return (string)$answer === $expected;
    }

    /**
     * Which questions are shown for these answers. A hidden section hides
     * everything up to the next section.
     *
     * @param array<string,mixed> $values question id => answer
     * @return array<string,bool>
     */
    function apf_visibility(array $questions, array $values): array
    {
        $visible = [];
        $sectionVisible = true;

        foreach ($questions as $q) {
            $own = true;
            if (isset($q['show_if'])) {
                $src = $q['show_if']['q'];
                $own = ($visible[$src] ?? false) && apf_matches($values[$src] ?? null, (string)$q['show_if']['value']);
            }

            if (($q['type'] ?? '') === 'section') {
                $sectionVisible = $own;
                $visible[$q['id']] = $own;
                continue;
            }

            $visible[$q['id']] = $sectionVisible && $own;
        }

        return $visible;
    }

    /*
    |----------------------------------------------------------------------
    | Reading a submitted response
    |----------------------------------------------------------------------
    | Returns ['answers' => [id => value], 'errors' => [id => message]].
    | File questions are validated here but stored by apf_store_files().
    */
    function apf_collect(array $questions, array $post, array $files, array $existingFiles = []): array
    {
        $in = is_array($post['f'] ?? null) ? $post['f'] : [];
        $otherIn = is_array($post['f_other'] ?? null) ? $post['f_other'] : [];
        $values = [];
        $errors = [];

        // First pass: raw values, so conditions can be evaluated.
        foreach ($questions as $q) {
            $id = $q['id'];
            $type = $q['type'];
            if (in_array($type, apf_display_types(), true) || $type === 'file') {
                continue;
            }

            $raw = $in[$id] ?? null;

            switch ($type) {
                case 'multi':
                    $choices = [];
                    foreach ((array)($raw ?? []) as $choice) {
                        $choice = apf_text($choice, 300);
                        if ($choice !== '' && !in_array($choice, $choices, true)) {
                            $choices[] = $choice;
                        }
                    }
                    $values[$id] = $choices;
                    break;

                case 'group':
                    $rows = [];
                    foreach (($q['rows'] ?? []) as $i => $rowLabel) {
                        $rows[$rowLabel] = apf_text(is_array($raw) ? ($raw[$i] ?? '') : '', 500);
                    }
                    $values[$id] = $rows;
                    break;

                case 'consent':
                    $values[$id] = $raw !== null && !is_array($raw) && (string)$raw !== '' ? 'Agreed' : '';
                    break;

                default:
                    $values[$id] = apf_text($raw, $type === 'paragraph' ? 20000 : 1000);
            }
        }

        $visible = apf_visibility($questions, $values);
        $answers = [];

        foreach ($questions as $q) {
            $id = $q['id'];
            $type = $q['type'];
            $label = $q['label'] !== '' ? $q['label'] : 'This question';

            if (in_array($type, apf_display_types(), true) || empty($visible[$id])) {
                continue;
            }

            if ($type === 'file') {
                $file = $files['file_' . $id] ?? null;
                $has = is_array($file) && !is_array($file['name'] ?? null)
                    && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
                if (!$has && empty($existingFiles[$id]) && !empty($q['required'])) {
                    $errors[$id] = "{$label}: please attach a file.";
                }
                continue;
            }

            $value = $values[$id] ?? '';

            if ($type === 'multi') {
                $other = '';
                $allowed = $q['options'] ?? [];
                $choices = [];
                foreach ($value as $choice) {
                    if (in_array($choice, $allowed, true)) {
                        $choices[] = $choice;
                    } elseif ($choice === '__other__' && !empty($q['other'])) {
                        $other = apf_text($otherIn[$id] ?? '', 300);
                        if ($other === '') {
                            $errors[$id] = "{$label}: please describe \"Other\".";
                        }
                    }
                }
                if ($choices === [] && $other === '' && !empty($q['required']) && !isset($errors[$id])) {
                    $errors[$id] = "{$label}: please choose at least one option.";
                }
                if ($choices !== [] || $other !== '') {
                    $answers[$id] = $other !== '' ? ['choices' => $choices, 'other' => $other] : $choices;
                }
                continue;
            }

            if ($type === 'group') {
                $filled = array_filter($value, static fn($v) => $v !== '');
                if (!empty($q['required']) && count($filled) < count($value)) {
                    $errors[$id] = "{$label}: please answer every line.";
                }
                if ($filled) {
                    $answers[$id] = $value;
                }
                continue;
            }

            if ($value === '') {
                if (!empty($q['required'])) {
                    $errors[$id] = $type === 'consent'
                        ? "{$label}: you must agree to continue."
                        : "{$label} is required.";
                }
                continue;
            }

            switch ($type) {
                case 'single':
                case 'dropdown':
                    if ($value === '__other__' && !empty($q['other'])) {
                        $other = apf_text($otherIn[$id] ?? '', 300);
                        if ($other === '') {
                            $errors[$id] = "{$label}: please describe \"Other\".";
                            continue 2;
                        }
                        $value = 'Other: ' . $other;
                    } elseif (!in_array($value, $q['options'] ?? [], true)) {
                        $errors[$id] = "{$label}: please choose one of the listed options.";
                        continue 2;
                    }
                    break;

                case 'email':
                    if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                        $errors[$id] = "{$label}: please enter a valid email address.";
                        continue 2;
                    }
                    break;

                case 'phone':
                    $problem = apf_phone_problem($value);
                    if ($problem !== null) {
                        $errors[$id] = "{$label}: {$problem}";
                        continue 2;
                    }
                    break;

                case 'number':
                    if (apf_is_year($q)) {
                        $year = (int)$value;
                        if (!preg_match('/^\d{4}$/', $value) || $year < apf_year_min() || $year > (int)date('Y')) {
                            $errors[$id] = "{$label}: please choose a year from the list.";
                            continue 2;
                        }
                        break;
                    }
                    if (!is_numeric(str_replace(',', '', $value))) {
                        $errors[$id] = "{$label}: please enter a number.";
                        continue 2;
                    }
                    break;

                case 'date':
                    if (preg_match('/^\d{0,4}-\d{0,2}-\d{0,2}$/', $value) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                        $errors[$id] = "{$label}: please choose the day, month and year.";
                        continue 2;
                    }
                    $d = DateTime::createFromFormat('!Y-m-d', $value);
                    if (!$d || $d->format('Y-m-d') !== $value) {
                        $errors[$id] = "{$label}: please enter a valid date (check the day and month).";
                        continue 2;
                    }
                    if (apf_is_dob($q) && $d > new DateTime('today')) {
                        $errors[$id] = "{$label}: the date of birth cannot be in the future.";
                        continue 2;
                    }
                    break;

                case 'scale':
                    $n = (int)$value;
                    if ((string)$n !== $value || $n < 1 || $n > (int)($q['scale_max'] ?? 5)) {
                        $errors[$id] = "{$label}: please choose a value on the scale.";
                        continue 2;
                    }
                    break;

                case 'short_text':
                    if (apf_is_nin($q)) {
                        $value = apf_nin_normalise($value);
                        $problem = apf_nin_problem($value);
                        if ($problem !== null) {
                            $errors[$id] = "{$label}: {$problem}";
                            continue 2;
                        }
                        break;
                    }
                    if (!empty($q['max_length']) && mb_strlen($value) > (int)$q['max_length']) {
                        $errors[$id] = "{$label} must be at most {$q['max_length']} characters.";
                        continue 2;
                    }
                    break;
            }

            if (!empty($q['max_words']) && apf_word_count($value) > (int)$q['max_words']) {
                $errors[$id] = "{$label} must not exceed {$q['max_words']} words.";
                continue;
            }

            $answers[$id] = $value;
        }

        return ['answers' => $answers, 'errors' => $errors, 'visible' => $visible];
    }

    /**
     * Store the uploaded files of visible file questions.
     *
     * @return array{files: array<string,array>, stored: list<string>, error: ?string}
     */
    function apf_store_files(array $questions, array $visible, array $files, int $opportunityId): array
    {
        $out = [];
        $stored = [];

        foreach ($questions as $q) {
            if ($q['type'] !== 'file' || empty($visible[$q['id']])) {
                continue;
            }

            $file = $files['file_' . $q['id']] ?? null;
            if (!is_array($file) || is_array($file['name'] ?? null)
                || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            $label = $q['label'] !== '' ? $q['label'] : 'The file';
            $result = app_upload_store($file, $opportunityId, 'form', $label);

            if (empty($result['success'])) {
                foreach ($stored as $path) {
                    app_upload_delete_file($path);
                }
                return ['files' => [], 'stored' => [], 'error' => (string)($result['error'] ?? 'Upload failed.')];
            }

            $stored[] = $result['path'];
            $out[$q['id']] = ['path' => $result['path'], 'name' => $result['name'], 'size' => (int)$result['size']];
        }

        return ['files' => $out, 'stored' => $stored, 'error' => null];
    }

    /** Ordered snapshot saved in applications.form_answers. */
    function apf_snapshot(array $form, array $answers): array
    {
        $items = [];
        $section = '';

        foreach ($form['questions'] as $q) {
            if ($q['type'] === 'section') {
                $section = $q['label'];
                continue;
            }
            if (!array_key_exists($q['id'], $answers)) {
                continue;
            }

            $items[] = [
                'id'      => $q['id'],
                'type'    => $q['type'],
                'section' => $section,
                'label'   => $q['label'],
                'value'   => $answers[$q['id']],
            ];
        }

        return [
            'form_id'      => (int)$form['form_id'],
            'form_title'   => (string)$form['title'],
            'submitted_at' => date('Y-m-d H:i:s'),
            'answers'      => $items,
        ];
    }

    /** Values for the standard applications columns, from mapped questions. */
    function apf_mapped_columns(array $questions, array $answers): array
    {
        $m = [];
        foreach ($questions as $q) {
            $target = $q['maps_to'] ?? '';
            if ($target === '' || !isset($answers[$q['id']]) || isset($m[$target])) {
                continue;
            }
            $m[$target] = apf_answer_text($q['type'], $answers[$q['id']]);
        }

        $name = $m['full_name'] ?? trim(($m['given_name'] ?? '') . ' ' . ($m['surname'] ?? ''));

        $columns = [];
        if ($name !== '') {
            $columns['contact_person'] = mb_substr($name, 0, 255);
        }
        foreach (['email' => 'email', 'phone' => 'phone', 'gender' => 'contact_gender', 'district' => 'district'] as $key => $column) {
            if (($m[$key] ?? '') !== '') {
                $columns[$column] = mb_substr($m[$key], 0, 255);
            }
        }
        $org = $m['organisation'] ?? '';
        $columns['startup_name'] = mb_substr($org !== '' ? $org : $name, 0, 255);

        return $columns;
    }

    /*
    |----------------------------------------------------------------------
    | Showing answers
    |----------------------------------------------------------------------
    */
    function apf_answer_text(string $type, mixed $value): string
    {
        if ($type === 'file' && is_array($value)) {
            return (string)($value['name'] ?? basename((string)($value['path'] ?? '')));
        }
        if ($type === 'group' && is_array($value)) {
            $parts = [];
            foreach ($value as $k => $v) {
                if ((string)$v !== '') {
                    $parts[] = $k . ': ' . $v;
                }
            }
            return implode('; ', $parts);
        }
        if (is_array($value)) {
            $choices = array_key_exists('choices', $value) ? (array)$value['choices'] : $value;
            if (!empty($value['other'])) {
                $choices[] = 'Other: ' . $value['other'];
            }
            return implode(', ', array_map('strval', array_filter($choices, 'is_scalar')));
        }
        if ($type === 'date' && $value !== '' && ($ts = strtotime((string)$value))) {
            return date('d M Y', $ts);
        }

        return (string)$value;
    }

    /** Escaped HTML for one stored answer (view pages). */
    function apf_answer_html(array $item): string
    {
        $type = (string)($item['type'] ?? '');
        $value = $item['value'] ?? '';
        $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

        if ($type === 'file' && is_array($value) && !empty($value['path'])) {
            $url = function_exists('ims_upload_url') ? ims_upload_url((string)$value['path']) : (string)$value['path'];
            return '<a href="' . $esc($url) . '" target="_blank" rel="noopener"><i class="fas fa-paperclip" aria-hidden="true"></i> '
                . $esc((string)($value['name'] ?? 'Open file')) . '</a>';
        }
        if ($type === 'group' && is_array($value)) {
            $rows = '';
            foreach ($value as $k => $v) {
                $rows .= '<tr><th>' . $esc((string)$k) . '</th><td>' . ($v === '' ? '-' : $esc((string)$v)) . '</td></tr>';
            }
            return '<table class="apf-answer-table">' . $rows . '</table>';
        }
        if ($type === 'multi' && is_array($value)) {
            $choices = array_key_exists('choices', $value) ? (array)$value['choices'] : $value;
            $html = '';
            foreach ($choices as $c) {
                $html .= '<span class="apf-chip">' . $esc((string)$c) . '</span>';
            }
            if (!empty($value['other'])) {
                $html .= '<span class="apf-chip">Other: ' . $esc((string)$value['other']) . '</span>';
            }
            return $html;
        }

        return nl2br($esc(apf_answer_text($type, $value)));
    }

    /*
    |----------------------------------------------------------------------
    | Editing a submitted response (staff, edit-application.php)
    |----------------------------------------------------------------------
    */
    function apf_can_edit_applications(): bool
    {
        return ims_allowed('applications.edit', ['Administrator'], 'Edit applicant details on submitted applications');
    }

    /** A question for a stored answer whose question is no longer on the form. */
    function apf_question_from_item(array $item): array
    {
        $type = isset(apf_types()[$item['type'] ?? '']) ? (string)$item['type'] : 'short_text';
        $value = $item['value'] ?? '';
        $q = apf_q($type, (string)($item['label'] ?? ''), ['id' => (string)$item['id']]);
        if ($type === 'group') {
            $q['rows'] = array_map('strval', array_keys((array)$value));
        } elseif ($type === 'scale') {
            $q['scale_max'] = max(5, (int)(is_scalar($value) ? $value : 0));
        } elseif (in_array($type, apf_choice_types(), true)) {
            $q['options'] = in_array($value, ['Yes', 'No'], true) ? ['Yes', 'No'] : [];
            $q['other'] = $q['options'] === [];
        }

        return $q;
    }

    /**
     * Questions and raw values to edit stored answers with.
     *
     * The stored answers always fit: wording is kept as answered, choices since
     * removed are added back, and questions no longer on the form are listed
     * last. Only answers that were given stay required, so an old response can
     * be corrected without answering questions added later.
     *
     * @return array{questions:array,raw:array,other:array,items:array<string,array>}
     */
    function apf_edit_state(array $questions, array $storedItems): array
    {
        $items = [];
        foreach ($storedItems as $item) {
            if (is_array($item) && is_scalar($item['id'] ?? null) && (string)$item['id'] !== '') {
                $items[(string)$item['id']] = $item;
            }
        }

        $family = static fn(string $type): string => match ($type) {
            'dropdown' => 'single',
            'paragraph' => 'short_text',
            default => $type,
        };
        $onForm = array_column($questions, 'id', 'id');
        foreach ($questions as &$q) {
            $item = $items[$q['id']] ?? null;
            if ($item) {
                if ($family((string)($item['type'] ?? '')) !== $family($q['type'])) {
                    $q = array_merge(apf_question_from_item($item), array_intersect_key($q, ['maps_to' => 1, 'show_if' => 1]));
                }
                $q['label'] = (string)($item['label'] ?? $q['label']);
            }
            $q['required'] = !empty($q['required']) && $item !== null;
        }
        unset($q);

        $section = null;
        foreach ($items as $id => $item) {
            if (isset($onForm[$id])) {
                continue;
            }
            $heading = $onForm ? 'Answers to earlier questions' : (string)($item['section'] ?? '');
            if ($heading !== $section && $heading !== '') {
                $questions[] = apf_q('section', $heading, ['id' => 'qearlier' . count($questions)]);
            }
            $section = $heading;
            $questions[] = apf_question_from_item($item);
        }

        // An answer that is stored must not be hidden by a condition added later.
        $values = array_map(static fn(array $item): mixed => $item['value'] ?? '', $items);
        $sectionAt = null;
        foreach ($questions as $i => $q) {
            if ($q['type'] === 'section') {
                $sectionAt = $i;
            } elseif (isset($items[$q['id']]) && empty(apf_visibility($questions, $values)[$q['id']])) {
                unset($questions[$i]['show_if']);
                if ($sectionAt !== null && empty(apf_visibility($questions, $values)[$q['id']])) {
                    unset($questions[$sectionAt]['show_if']);
                }
            }
        }

        $raw = [];
        $other = [];
        foreach ($questions as &$q) {
            $id = $q['id'];
            if (!isset($items[$id])) {
                continue;
            }
            $value = $items[$id]['value'] ?? '';
            switch ($q['type']) {
                case 'file':
                    break;

                case 'consent':
                    $raw[$id] = (string)$value !== '' ? '1' : '';
                    break;

                case 'group':
                    $value = (array)$value;
                    $q['rows'] = array_values(array_unique(array_merge($q['rows'] ?? [], array_map('strval', array_keys($value)))));
                    $raw[$id] = array_map(static fn(string $row): string => (string)($value[$row] ?? ''), $q['rows']);
                    break;

                case 'multi':
                    $value = (array)$value;
                    $choices = array_key_exists('choices', $value) ? (array)$value['choices'] : $value;
                    $raw[$id] = array_values(array_map('strval', array_filter($choices, 'is_scalar')));
                    $q['options'] = array_values(array_unique(array_merge($q['options'] ?? [], $raw[$id])));
                    if (array_key_exists('choices', $value) && (string)($value['other'] ?? '') !== '') {
                        $q['other'] = true;
                        $other[$id] = (string)$value['other'];
                        $raw[$id][] = '__other__';
                    }
                    break;

                case 'single':
                case 'dropdown':
                    $value = (string)$value;
                    if (!empty($q['other']) && str_starts_with($value, 'Other: ')) {
                        $raw[$id] = '__other__';
                        $other[$id] = substr($value, 7);
                    } else {
                        $raw[$id] = $value;
                        if ($value !== '' && !in_array($value, $q['options'] ?? [], true)) {
                            $q['options'][] = $value;
                        }
                    }
                    break;

                default:
                    $raw[$id] = is_array($value) ? apf_answer_text($q['type'], $value) : (string)$value;
                    // Year and birth-date lists cannot show a value outside their range.
                    if ($q['type'] === 'number' && apf_is_year($q)
                        && (!preg_match('/^\d{4}$/', $raw[$id]) || (int)$raw[$id] < apf_year_min() || (int)$raw[$id] > (int)date('Y'))) {
                        $q['format'] = 'number';
                    }
                    if ($q['type'] === 'date' && apf_is_dob($q) && (int)$raw[$id] < (int)date('Y') - 100) {
                        $q['format'] = 'date';
                    }
            }
        }
        unset($q);

        return ['questions' => $questions, 'raw' => $raw, 'other' => $other, 'items' => $items];
    }

    /**
     * Check edited values against apf_edit_state().
     *
     * Consents and files are kept as the applicant gave them, and an answer
     * that was not touched is never an error.
     *
     * @return array{items:list<array>,errors:array,changes:list<array{label:string,from:string,to:string}>}
     */
    function apf_edit_apply(array $state, array $raw, array $other): array
    {
        $questions = $state['questions'];
        $items = $state['items'];
        foreach ($questions as $q) {
            if ($q['type'] === 'consent') {
                $raw[$q['id']] = $state['raw'][$q['id']] ?? null;
            }
        }
        $result = apf_collect($questions, ['f' => $raw, 'f_other' => $other], []);

        // Newlines come back from a textarea as CRLF.
        $norm = static fn(mixed $v): mixed => is_array($v) ? array_values($v) : str_replace("\r\n", "\n", trim((string)($v ?? '')));
        $same = static fn(string $id): bool => $norm($raw[$id] ?? '') === $norm($state['raw'][$id] ?? '')
            && trim((string)($other[$id] ?? '')) === trim((string)($state['other'][$id] ?? ''));

        $errors = $result['errors'];
        $out = [];
        $changes = [];
        $section = '';
        foreach ($questions as $q) {
            $id = $q['id'];
            $old = $items[$id] ?? null;
            if ($q['type'] === 'section') {
                $section = $q['label'];
                continue;
            }
            if ($q['type'] === 'info') {
                continue;
            }
            if (in_array($q['type'], ['consent', 'file'], true)) {
                if ($old) {
                    $out[] = $old;
                }
                continue;
            }

            $visible = !empty($result['visible'][$id]);
            if ($old && $visible && $same($id)) {
                unset($errors[$id]);
                $out[] = $old; // untouched: keep it exactly as stored
                continue;
            }
            if (isset($errors[$id])) {
                continue;
            }
            $has = $visible && array_key_exists($id, $result['answers']);
            $item = $has
                ? array_merge($old ?? ['id' => $id, 'type' => $q['type'], 'section' => $section, 'label' => $q['label']], ['value' => $result['answers'][$id]])
                : null;
            if ($item) {
                $out[] = $item;
            }
            $from = $old ? apf_answer_text((string)($old['type'] ?? ''), $old['value'] ?? '') : '';
            $to = $item ? apf_answer_text((string)$item['type'], $item['value']) : '';
            if ($from !== $to) {
                $changes[] = ['id' => $id, 'label' => (string)($old['label'] ?? $q['label']), 'from' => $from, 'to' => $to];
            }
        }

        return ['items' => $out, 'errors' => $errors, 'changes' => $changes];
    }

    /*
    |----------------------------------------------------------------------
    | Templates
    |----------------------------------------------------------------------
    */
    function apf_uganda_districts(): array
    {
        $all = array_merge(...array_values(apf_uganda_regions()));
        sort($all, SORT_STRING | SORT_FLAG_CASE);

        return $all;
    }

    /** Short builder for template questions. */
    function apf_q(string $type, string $label, array $extra = []): array
    {
        return array_merge(['type' => $type, 'label' => $label, 'help' => '', 'required' => false], $extra);
    }

    /** Refugee and IDP status, asked separately so refugees can be counted. */
    function apf_refugee_questions(): array
    {
        return [
            apf_q('single', 'Are you a refugee?', ['id' => 'qrefugee01', 'required' => true, 'options' => ['Yes', 'No']]),
            apf_q('single', 'Are you an internally displaced person (IDP)?', ['id' => 'qdisplaced01', 'required' => true, 'options' => ['Yes', 'No']]),
        ];
    }

    /**
     * Forms saved before 2026-12-17: the combined "refugee or internally
     * displaced" question becomes two, and a CREATE Craft Sector form without
     * any refugee question gets them. Runs once per form (questions_rev), so
     * later changes made in the builder are kept.
     */
    function apf_upgrade_questions(array $questions, string $title): array
    {
        $new = apf_clean_questions(apf_refugee_questions());
        $combined = null;
        $asks = false;
        $after = null;
        $pwd = '';
        foreach ($questions as $i => $q) {
            $label = (string)($q['label'] ?? '');
            $isQuestion = !in_array($q['type'] ?? '', apf_display_types(), true);
            if ($isQuestion && preg_match('/^are you a refugee or an internally displaced person\s*\??$/i', trim($label))) {
                $combined = $i;
            } elseif ($isQuestion && stripos($label, 'refugee') !== false) {
                $asks = true;
            }
            if ($isQuestion && stripos($label, 'person with disability') !== false) {
                $pwd = (string)$q['id'];
                $after = $i;
            } elseif ($pwd !== '' && ($q['show_if']['q'] ?? '') === $pwd) {
                $after = $i;
            }
        }

        if ($combined !== null) {
            $old = $questions[$combined];
            foreach ($new as &$q) {
                $q['required'] = !empty($old['required']);
                if (isset($old['show_if'])) {
                    $q['show_if'] = $old['show_if'];
                }
            }
            unset($q);
            array_splice($questions, $combined, 1, $new);
            // Questions that depended on the old one follow the refugee answer.
            foreach ($questions as &$q) {
                if (($q['show_if']['q'] ?? '') === $old['id']) {
                    $q['show_if']['q'] = $new[0]['id'];
                }
            }
            unset($q);
        } elseif (!$asks && stripos($title, 'CREATE Craft Sector') !== false) {
            array_splice($questions, $after === null ? count($questions) : $after + 1, 0, $new);
        }

        return array_values($questions);
    }

    /** "YSA Cohort One" / CREATE Craft Sector registration form. */
    function apf_template_ysa_cohort_one(): array
    {
        $yesNo = ['Yes', 'No'];
        $q = [];

        $q[] = apf_q('info', 'Important: Consistency of Personal Information', ['body' =>
            '<p>Throughout this programme, you will be asked to complete several forms at different stages, from initial outreach registration through to your application, team application, and post-event follow-up survey. It is essential that you use <strong>exactly the same full name and date of birth</strong> on every single form.</p>'
            . '<h4>Why does this matter?</h4>'
            . '<p>Our system uses your name and date of birth to identify you across all stages of the programme. If the information you provide does not match from one form to the next, the system will not be able to link your records correctly. This could affect your eligibility, delay your application, or result in your progress not being recognised.</p>'
            . '<p>Consistent data entry is also required for the validity of the programme records and to ensure that all participants are accurately tracked and accounted for.</p>'
            . '<h4>What you must do:</h4>'
            . '<ul><li>Use your full legal name exactly as you first registered it. Do not use nicknames, abbreviations, or alternative spellings.</li>'
            . '<li>Enter your date of birth in the same format on every form.</li>'
            . '<li>If you have already registered at a previous outreach session, please make sure you remember and use the same name and date of birth you provided at that time.</li>'
            . '<li>This applies to all stages: outreach registration, application form, team application and follow-up / post-event survey.</li></ul>'
            . '<p>If you are unsure which name or date of birth you used previously, please speak to a member of the registration team before completing your form.</p>',
        ]);

        $q[] = apf_q('section', 'Section 1 - Informed Consent');
        $q[] = apf_q('short_text', 'Given Name', ['placeholder' => 'e.g. Sarah', 'required' => true, 'help' => 'Use same name as on your National ID', 'maps_to' => 'given_name']);
        $q[] = apf_q('short_text', 'Surname', ['placeholder' => 'e.g. Nakato', 'required' => true, 'help' => 'Use same name as on your National ID, if available', 'maps_to' => 'surname']);
        $q[] = apf_q('date', 'Date of Birth', ['required' => true, 'format' => 'dob']);
        $q[] = apf_q('info', 'Application Consent Statement', ['body' =>
            '<p>By submitting this application, I confirm that the information provided is true and accurate. I grant the Organisation (ITC and Bayimba) permission to review and verify my details solely for the purpose of assessing my eligibility and selecting participants for the Uganda Creatives program.</p>'
            . '<p>I understand that if I am selected, I will be asked to provide a more detailed consent regarding the long-term use of my data for program tracking and impact evaluation.</p>'
            . '<h4>Ye! Community</h4>'
            . '<p>I hereby confirm that I wish to become a member of the Ye! Community free of charge. The Ye! Community is ITC&#39;s platform connecting young entrepreneurs across its different youth-focused activities and providing access to relevant opportunities, events, resources and support. Training recordings and additional materials may also be made available through the platform. I agree that a profile may be created using the information provided in this form.</p>',
        ]);
        $q[] = apf_q('consent', 'Application Consent Agreement', ['required' => true, 'body' => '<p>I agree to the above terms</p>']);

        $q[] = apf_q('section', 'Section 2 - Basic Information');
        $q[] = apf_q('single', 'Gender', ['required' => true, 'options' => ['Female', 'Male'], 'maps_to' => 'gender']);
        $q[] = apf_q('short_text', 'National ID Number - NIN', ['placeholder' => 'e.g. CF12345678ABCD', 'help' => 'Enter your NIN: 14 characters, letters and numbers, as on your National ID', 'max_length' => 14, 'format' => 'nin']);
        $q[] = apf_q('phone', 'Phone Number', ['placeholder' => '0772 123 456', 'required' => true, 'maps_to' => 'phone',
            'help' => "Please enter a valid Ugandan phone number. If you don't have your own number, use that of your parent or guardian. Format: 0772 123 456 (10 digits)."]);
        $q[] = apf_q('email', 'Email address', ['placeholder' => 'name@example.com', 'required' => true, 'help' => 'We send your login details and application updates to this email.', 'maps_to' => 'email']);
        $q[] = apf_q('dropdown', 'In which district do you live?', ['placeholder' => 'Select your district', 'required' => true, 'help' => 'Choose your region first, then your district',
            'options' => apf_uganda_districts(), 'maps_to' => 'district', 'format' => 'region']);
        $q[] = apf_q('single', 'Where would you prefer to attend the Cohort 1 Bootcamp from?', [
            'options' => ['Central Region', 'Eastern Region', 'Western Region', 'Northern Region']]);

        $q[] = apf_q('section', 'Section 3 - About you');
        $pwd = apf_q('single', 'Do you identify as a Person with Disability (PwD)?', ['required' => true,
            'help' => 'A Person with Disability (PwD) is generally defined as someone with a long-term physical, mental, intellectual, or sensory impairment that, when interacting with various societal or environmental barriers, hinders their full and effective participation in society on an equal basis with others.',
            'options' => ['Yes', 'No', 'Prefer not to say']]);
        $pwd['id'] = 'qysapwd01';
        $q[] = $pwd;
        $q[] = apf_q('multi', 'Which of the following apply to you?', ['show_if' => ['q' => 'qysapwd01', 'value' => 'Yes'], 'other' => true,
            'options' => ['Physical/mobility difficulties', 'Vision impairment', 'Hearing or speech difficulties', 'Chronic pain', 'Mental health conditions (e.g. depression, anxiety)']]);
        array_push($q, ...apf_refugee_questions());
        $q[] = apf_q('single', 'Do you have one or more children that need daycare while you attend a program activity?', ['required' => true, 'options' => $yesNo]);
        $q[] = apf_q('single', 'How did you hear about this activity?', ['required' => true, 'other' => true, 'options' => [
            'University/Education Establishment', 'SMS or Text message', 'Radio Broadcast', 'Television advertisement and news',
            'Local community Event or meeting', 'Flyers, posters or billboards', 'Email', 'Word of mouth', 'WhatsApp',
            'Instagram', 'Facebook', 'LinkedIn', 'X (Formerly Twitter)', 'TikTok']]);
        $q[] = apf_q('single', 'Select your Professional Category (What best describes you?)', ['required' => true, 'other' => true, 'options' => [
            'Business Owner', 'Senior Level Employee', 'Mid Level / Junior Employee', 'Self Employed / Freelancer',
            'Farmer', 'Artisan / craftsperson', 'Student / Intern', 'Unemployed']]);
        $q[] = apf_q('short_text', 'What is your position, title or role?', ['placeholder' => 'e.g. Weaver, Tailor, Creative Lead', 
            'help' => 'We would like to know the kind of work you do (e.g. Director, Producer, Scriptwriter, Editor, Creative Lead, Weaver, Beader, Tailor, Sculptor, Potter, Carver, Recycler, etc.)']);

        $q[] = apf_q('section', 'Section 4 - Business Information');
        $q[] = apf_q('single', 'Type of entity', ['required' => true, 'other' => true, 'options' => [
            'Business', 'Government or a government agency', 'Business support organisation', 'International Organisation',
            'Non profit organisation', 'Cooperative', 'Academia and training or research', 'Independent']]);
        $q[] = apf_q('short_text', 'What is the name of the business, organisation or entity?', ['placeholder' => 'e.g. Nakato Crafts Ltd', 'required' => true, 'maps_to' => 'organisation']);
        $q[] = apf_q('number', 'In what year was the business, organisation or entity established?', ['required' => true, 'format' => 'year']);
        $q[] = apf_q('single', 'Is your business registered with URSB?', ['required' => true, 'options' => ['Yes', 'In progress (Name reserved)', 'No']]);
        $q[] = apf_q('single', 'Business Stage?', ['required' => true, 'options' => ['Early stage (0-2 years)', 'Growth stage (3-5 years)', 'Established (6+ years)']]);
        $q[] = apf_q('paragraph', 'What is the Business Address (of the business, organisation or entity)?', ['placeholder' => 'Street name & number, postal code, city, country', 'required' => true,
            'help' => 'Please provide your full business address (street name & number, postal code, city, country)']);
        $q[] = apf_q('single', 'Is this a youth-led business, organisation or entity?', ['required' => true, 'options' => ['Yes', 'No', "Don't Know"]]);
        $q[] = apf_q('single', 'What percentage of your business, organisation or entity is owned by one or more women?', ['required' => true,
            'options' => ['0-24%', '25-50%', '51-100%', "Don't Know"]]);
        $q[] = apf_q('single', 'Who usually signs the official business and financial documents?', ['required' => true,
            'options' => ['Woman', 'Man', 'Not Applicable', 'Prefer Not to say']]);
        $q[] = apf_q('single', 'How many employees does the business, organisation or entity have?', ['required' => true,
            'options' => ['Self employed', '1-4', '5-19', '20-99', '100-249', '250 and more']]);
        $q[] = apf_q('group', 'What was your approximate turnover/income over the last 3 years?', ['placeholder' => 'Amount in UGX, e.g. 5,000,000', 'required' => true,
            'help' => 'Amount in UGX for each year.', 'rows' => ['2025', '2024', '2023']]);
        $inv = apf_q('single', 'Have you raised any investment yet?', ['options' => $yesNo]);
        $inv['id'] = 'qysainv001';
        $q[] = $inv;
        $q[] = apf_q('multi', 'If yes, kindly specify the forms', ['required' => true, 'show_if' => ['q' => 'qysainv001', 'value' => 'Yes'],
            'options' => ['Loan or Debt', 'Grants', 'Donations', 'Equity', 'Family & Others']]);
        $q[] = apf_q('paragraph', 'Business, organisation or entity website(s) and social media handles', ['placeholder' => "https://example.com
@yourbusiness", 
            'help' => 'Optional - List URLs and/or relevant handles, one on each line']);
        $q[] = apf_q('paragraph', 'Provide an overview of the business, organisation or entity', ['placeholder' => 'What you do, who you serve and where (max 100 words)', 'required' => true, 'max_words' => 100, 'help' => 'Max 100 words']);

        $q[] = apf_q('section', 'Section 5 - Application');
        $q[] = apf_q('multi', 'In which creative sectors does your business, organisation or entity operate?', ['required' => true, 'other' => true, 'options' => [
            'Film', 'Fashion', 'Poetry', 'Literature', 'Theatre', 'Audio', 'Crafts (textiles, decor, beadwork, glassware, beauty, jewellery)']]);
        $q[] = apf_q('paragraph', 'What products and/ or services does your business, organisation or entity offer?', ['placeholder' => 'e.g. Handwoven baskets, beaded jewellery, tailoring services', 'required' => true]);
        $q[] = apf_q('paragraph', 'Who are your current clients?', ['placeholder' => 'e.g. Hotels, gift shops, tourists, local retailers', 'required' => true, 'help' => '(we do not need their names, just the sector and type of company)']);
        $q[] = apf_q('single', 'Do you currently export your goods or services?', ['required' => true, 'options' => $yesNo]);
        $q[] = apf_q('multi', 'What skills do you expect to gain?', ['required' => true, 'other' => true, 'options' => ['Creative', 'Business', 'Financial']]);
        $q[] = apf_q('paragraph', 'Feedback, remarks, comments?', ['placeholder' => 'Any comments (optional)', 'help' => 'Use this space for any comments (optional)']);

        return [
            'title' => 'CREATE Craft Sector: Participant Registration Form',
            'intro' => '<p><strong>CREATE: Enhancing Skills and Enabling Financial Inclusion for Young Women in the Creative Economy</strong></p>'
                . '<p>Register your interest to access Craft Sector opportunities under CREATE.</p>',
            'confirmation' => 'Thank you for registering. Please keep your reference number and use the same name and date of birth on every future form.',
            'questions' => apf_clean_questions($q),
        ];
    }

    /** Simple starting point. */
    function apf_template_basic(): array
    {
        return [
            'title' => 'Application Form',
            'intro' => '',
            'confirmation' => 'Thank you. Your application has been received.',
            'questions' => apf_clean_questions([
                apf_q('section', 'About you'),
                apf_q('short_text', 'Full name', ['placeholder' => 'e.g. Sarah Nakato', 'required' => true, 'maps_to' => 'full_name']),
                apf_q('email', 'Email address', ['placeholder' => 'name@example.com', 'required' => true, 'maps_to' => 'email']),
                apf_q('phone', 'Phone number', ['required' => true, 'maps_to' => 'phone']),
                apf_q('single', 'Gender', ['options' => ['Female', 'Male', 'Prefer not to say'], 'maps_to' => 'gender']),
                apf_q('section', 'Your application'),
                apf_q('short_text', 'Business / organisation name', ['placeholder' => 'e.g. Nakato Crafts Ltd', 'maps_to' => 'organisation']),
                apf_q('paragraph', 'Why are you applying?', ['required' => true, 'max_words' => 250]),
            ]),
        ];
    }

    function apf_templates(): array
    {
        return [
            'basic'           => ['label' => 'Basic application', 'build' => 'apf_template_basic'],
            'ysa_cohort_one'  => ['label' => 'YSA Cohort One: CREATE Craft Sector registration', 'build' => 'apf_template_ysa_cohort_one'],
        ];
    }

    function apf_template(string $key): ?array
    {
        $templates = apf_templates();
        if (!isset($templates[$key])) {
            return null;
        }

        return ($templates[$key]['build'])();
    }

    /*
    |----------------------------------------------------------------------
    | Drafts and applicant accounts (same flow as the standard form)
    |----------------------------------------------------------------------
    */

    /** Posted f[] / f_other[] kept as typed, for a draft to reopen. */
    function apf_clean_raw(mixed $value, int $depth = 0): mixed
    {
        if (is_array($value)) {
            if ($depth > 2) {
                return [];
            }
            $out = [];
            foreach (array_slice($value, 0, 400, true) as $k => $v) {
                if (is_string($k) && !preg_match('/^[a-z0-9_]{1,40}$/i', $k)) {
                    continue;
                }
                $out[$k] = apf_clean_raw($v, $depth + 1);
            }
            return $out;
        }

        return mb_substr(trim((string)$value), 0, 20000);
    }

    /** Does any user account already use this email? */
    function apf_account_exists(mysqli $conn, string $email): bool
    {
        $stmt = $conn->prepare('SELECT 1 FROM users WHERE email = ? LIMIT 1');
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $found = (bool)$stmt->get_result()->fetch_row();
        $stmt->close();

        return $found;
    }

    /**
     * The applicant account for an email (role Applicant), created if needed.
     * Mirrors get_or_create_user() in submit-application-process.php.
     *
     * @return array{user_id:int,is_new:bool,temp_password:?string}
     */
    function apf_get_or_create_user(mysqli $conn, string $email, string $fullName): array
    {
        $stmt = $conn->prepare('SELECT user_id FROM users WHERE email = ? LIMIT 1');
        if (!$stmt) {
            throw new RuntimeException('Unable to check applicant account.');
        }
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($existing) {
            return ['user_id' => (int)$existing['user_id'], 'is_new' => false, 'temp_password' => null];
        }

        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789!@#';
        $temp = '';
        for ($i = 0; $i < 12; $i++) {
            $temp .= $chars[random_int(0, strlen($chars) - 1)];
        }
        $hash = password_hash($temp, PASSWORD_DEFAULT);

        $stmt = $conn->prepare("INSERT INTO users (username, email, password_hash, full_name, role, is_active) VALUES (?, ?, ?, ?, 'Applicant', 1)");
        if (!$stmt) {
            throw new RuntimeException('Unable to create applicant account.');
        }
        $stmt->bind_param('ssss', $email, $email, $hash, $fullName);
        if (!$stmt->execute()) {
            $error = ims_db_error($stmt->error);
            $stmt->close();
            throw new RuntimeException($error);
        }
        $userId = (int)$stmt->insert_id;
        $stmt->close();

        return ['user_id' => $userId, 'is_new' => true, 'temp_password' => $temp];
    }

    /** Insert an applications row, or update a draft; returns the id. */
    function apf_write_application(mysqli $conn, array $fields, int $draftId = 0): int
    {
        require_once __DIR__ . '/application-save.php';
        // form_answers keeps every answer in full, so the summary columns may be fitted.
        $fields = aps_fit($conn, $fields, $draftId < 1, true);
        $values = [];
        if ($draftId > 0) {
            $set = [];
            foreach ($fields as $column => $value) {
                $set[] = '`' . $column . '` = ?';
                $values[] = $value;
            }
            $values[] = $draftId;
            $sql = 'UPDATE applications SET ' . implode(', ', $set) . " WHERE application_id = ? AND status = 'Draft' LIMIT 1";
        } else {
            $values = array_values($fields);
            $sql = 'INSERT INTO applications (`' . implode('`, `', array_keys($fields)) . '`) VALUES ('
                . implode(', ', array_fill(0, count($fields), '?')) . ')';
        }

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('prepare: ' . ims_db_error($conn->error));
        }
        $refs = [str_repeat('s', count($values))];
        foreach ($values as $i => $v) {
            $values[$i] = $v === null ? null : (string)$v;
            $refs[] = &$values[$i];
        }
        call_user_func_array([$stmt, 'bind_param'], $refs);
        if (!$stmt->execute()) {
            $error = ims_db_error($stmt->error);
            $stmt->close();
            throw new RuntimeException('write: ' . $error);
        }
        $id = $draftId > 0 ? $draftId : (int)$stmt->insert_id;
        $stmt->close();

        return $id;
    }

    /** A custom-form draft owned by $userId, or null. */
    function apf_load_draft(mysqli $conn, int $draftId, int $opportunityId, int $userId): ?array
    {
        if ($draftId < 1 || $userId < 1) {
            return null;
        }
        $stmt = $conn->prepare(
            "SELECT application_id, form_answers FROM applications
              WHERE application_id = ? AND opportunity_id = ? AND submitted_by = ?
                AND status = 'Draft' AND form_id IS NOT NULL LIMIT 1"
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('iii', $draftId, $opportunityId, $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            return null;
        }

        $data = json_decode((string)$row['form_answers'], true);
        $data = is_array($data) ? $data : [];

        return [
            'application_id' => (int)$row['application_id'],
            'raw'      => is_array($data['raw']['f'] ?? null) ? $data['raw']['f'] : [],
            'other'    => is_array($data['raw']['f_other'] ?? null) ? $data['raw']['f_other'] : [],
            'files'    => is_array($data['files'] ?? null) ? $data['files'] : [],
            'saved_at' => (string)($data['saved_at'] ?? ''),
        ];
    }

    /** Latest custom-form draft of a user for an opportunity (id or 0). */
    function apf_latest_draft_id(mysqli $conn, int $opportunityId, int $userId): int
    {
        if ($userId < 1) {
            return 0;
        }
        $stmt = $conn->prepare(
            "SELECT application_id FROM applications
              WHERE opportunity_id = ? AND submitted_by = ? AND status = 'Draft' AND form_id IS NOT NULL
              ORDER BY last_saved_at DESC, application_id DESC LIMIT 1"
        );
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('ii', $opportunityId, $userId);
        $stmt->execute();
        $id = (int)($stmt->get_result()->fetch_assoc()['application_id'] ?? 0);
        $stmt->close();

        return $id;
    }

    /** Is this application a draft made with a custom form? */
    function apf_is_form_draft(mysqli $conn, int $applicationId, int $opportunityId): bool
    {
        if ($applicationId < 1 || !apf_ensure_schema($conn)) {
            return false;
        }
        $stmt = $conn->prepare('SELECT form_id FROM applications WHERE application_id = ? AND opportunity_id = ? LIMIT 1');
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('ii', $applicationId, $opportunityId);
        $stmt->execute();
        $formId = $stmt->get_result()->fetch_assoc()['form_id'] ?? null;
        $stmt->close();

        return $formId !== null;
    }

    /*
    |----------------------------------------------------------------------
    | Projects / programmes an opportunity can be linked to
    |----------------------------------------------------------------------
    */
    function apf_projects_and_programs(mysqli $conn): array
    {
        $out = ['projects' => [], 'programs' => []];

        try {
            if ($r = $conn->query('SELECT project_id AS id, project_name AS name FROM projects ORDER BY project_name')) {
                while ($row = $r->fetch_assoc()) {
                    $out['projects'][(int)$row['id']] = (string)$row['name'];
                }
            }
        } catch (Throwable $e) {
            error_log('apf projects: ' . $e->getMessage());
        }

        try {
            if ($r = $conn->query('SELECT id, program_name AS name FROM programs ORDER BY program_name')) {
                while ($row = $r->fetch_assoc()) {
                    $out['programs'][(int)$row['id']] = (string)$row['name'];
                }
            }
        } catch (Throwable $e) {
            error_log('apf programs: ' . $e->getMessage());
        }

        return $out;
    }

    /** "project:5" / "program:3" select value => [project_id, program_id]. */
    function apf_parse_link(string $value): array
    {
        if (preg_match('/^(project|program):(\d+)$/', $value, $m)) {
            return $m[1] === 'project' ? [(int)$m[2], null] : [null, (int)$m[2]];
        }

        return [null, null];
    }

    function apf_link_value(array $opportunity): string
    {
        if (!empty($opportunity['project_id'])) {
            return 'project:' . (int)$opportunity['project_id'];
        }
        if (!empty($opportunity['program_id'])) {
            return 'program:' . (int)$opportunity['program_id'];
        }

        return '';
    }

    /** <option>s for the project / programme picker. */
    function apf_link_options(array $lists, string $selected): string
    {
        $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $html = '<option value="">Not linked</option>';

        foreach (['projects' => ['project', 'Projects'], 'programs' => ['program', 'Programmes']] as $key => [$prefix, $label]) {
            if (!$lists[$key]) {
                continue;
            }
            $html .= '<optgroup label="' . $label . '">';
            foreach ($lists[$key] as $id => $name) {
                $value = $prefix . ':' . $id;
                $html .= '<option value="' . $value . '"' . ($value === $selected ? ' selected' : '') . '>' . $esc($name) . '</option>';
            }
            $html .= '</optgroup>';
        }

        return $html;
    }

    function apf_save_link(mysqli $conn, int $opportunityId, ?int $projectId, ?int $programId): void
    {
        if (!apf_ensure_schema($conn)) {
            return;
        }

        $stmt = $conn->prepare('UPDATE application_opportunities SET project_id = ?, program_id = ? WHERE opportunity_id = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('iii', $projectId, $programId, $opportunityId);
            $stmt->execute();
            $stmt->close();
        }
    }

    /** Opportunity id => ['enabled' => bool, 'questions' => int] for list pages. */
    function apf_form_summary(mysqli $conn): array
    {
        $out = [];
        if (!apf_ensure_schema($conn)) {
            return $out;
        }

        if ($r = $conn->query('SELECT opportunity_id, is_enabled, questions FROM application_forms')) {
            while ($row = $r->fetch_assoc()) {
                $questions = json_decode((string)$row['questions'], true);
                $count = 0;
                foreach ((array)$questions as $q) {
                    if (is_array($q) && !in_array($q['type'] ?? '', apf_display_types(), true)) {
                        $count++;
                    }
                }
                $out[(int)$row['opportunity_id']] = ['enabled' => (bool)$row['is_enabled'], 'questions' => $count];
            }
        }

        return $out;
    }
}
