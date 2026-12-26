<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Applicants are participants
|--------------------------------------------------------------------------
| Every applicant (any application that has been sent, so not drafts) gets a
| row in `beneficiaries`, the table behind /participants and its reports.
|
| applicant_participants records which participant each application belongs
| to, so each application is handled once:
|   - someone who applies several times is one participant
|   - someone already registered (same email and surname or first name, or
|     same name and phone) is matched, and what staff recorded is left alone
|   - an applicant whose participant record is deleted is not added again
| Runs when the participants pages open; only new applications cost anything.
*/

require_once __DIR__ . '/application-export.php';

if (!function_exists('apt_sync')) {
    function apt_ensure_schema(mysqli $conn): bool
    {
        static $ready = null;

        return $ready ??= (bool)$conn->query(
            'CREATE TABLE IF NOT EXISTS applicant_participants (
                application_id INT NOT NULL PRIMARY KEY,
                beneficiary_id INT NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_apt_beneficiary (beneficiary_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    /** SHOW COLUMNS rows keyed by column name. */
    function apt_columns(mysqli $conn, string $table): array
    {
        $out = [];
        $res = $conn->query('SHOW COLUMNS FROM `' . $table . '`');
        while ($res && ($col = $res->fetch_assoc())) {
            $out[$col['Field']] = $col;
        }

        return $out;
    }

    /** Lower case, single spaces: "Jane  DOE" and "jane doe" are the same. */
    function apt_key(string $text): string
    {
        return mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $text)), 'UTF-8');
    }

    /** Last nine digits, so 0772..., 772... and +256772... match. */
    function apt_phone_key(string $phone): string
    {
        $digits = (string)preg_replace('/\D+/', '', $phone);

        return strlen($digits) >= 9 ? substr($digits, -9) : '';
    }

    /** One application => the participant fields it can tell us. */
    function apt_person(array $a): array
    {
        $text = static fn(string $key): string => trim((string)($a[$key] ?? ''));
        $profile = apx_profile($a);
        $answers = apx_form_answers($text('form_answers'), []);
        $founders = array_values(array_filter(apx_json_list($text('founders')), 'is_array'));
        $team = array_values(array_filter(apx_json_list($text('other_team_members')), 'is_array'));
        // The account is the applicant's own, or the staff member's who imported a CSV.
        $ownAccount = $text('user_role') === 'Applicant';

        $name = $text('contact_person')
            ?: trim((string)($founders[0]['name'] ?? ''))
            ?: trim((preg_split('/[,;\n]/', $text('founder_names')) ?: [''])[0])
            ?: ($ownAccount ? $text('user_name') : '')
            ?: $text('startup_name')
            ?: 'Applicant';
        $parts = preg_split('/\s+/u', $name, 2) ?: [$name];

        // The team rows describe several people: use only the applicant's own.
        $own = [];
        foreach (array_merge($founders, $team) as $row) {
            if (apt_key((string)($row['name'] ?? '')) === apt_key($name)) {
                $own = $row;
                break;
            }
        }

        $gender = null;
        foreach ([(string)($own['gender'] ?? ''), $profile['gender']] as $value) {
            $gender ??= match (apt_key($value)) {
                'male', 'm', 'man' => 'Male',
                'female', 'f', 'woman' => 'Female',
                'other', 'non-binary', 'nonbinary' => 'Other',
                default => null,
            };
        }

        $isPwd = str_starts_with(apx_pwd($answers, $own ? [$own] : []), 'Yes');
        $pwdType = trim((string)($own['pwd_type'] ?? ''));

        return [
            'first_name' => $parts[0],
            'last_name' => $parts[1] ?? '',
            'gender' => $gender,
            'phone' => $text('phone'),
            'email' => $text('email') ?: ($ownAccount ? $text('user_email') : ''),
            'district' => $text('district') ?: apx_find_answer($answers, '/\bdistrict\b/i'),
            'is_pwd' => $isPwd ? 1 : 0,
            'pwd_type' => $isPwd && apx_yes_no($pwdType) === null ? $pwdType : '',
        ];
    }

    /**
     * The participant this person already is, or 0.
     * A shared inbox (info@startup) must not merge two different people, so
     * the email only counts when the names have a word in common.
     */
    function apt_match(array $p, array $byEmail, array $byPhone): int
    {
        $name = apt_key($p['first_name'] . ' ' . $p['last_name']);
        $email = apt_key((string)$p['email']);
        foreach ($email !== '' ? ($byEmail[$email] ?? []) : [] as $id => $known) {
            if (array_intersect(explode(' ', $name), explode(' ', $known))) {
                return (int)$id;
            }
        }
        $phone = apt_phone_key((string)$p['phone']);

        return $phone !== '' ? (int)($byPhone[$phone . '|' . $name] ?? 0) : 0;
    }

    /**
     * Add every applicant who is not a participant yet.
     * @return array{added:int,failed:int}
     */
    function apt_sync(mysqli $conn): array
    {
        $done = ['added' => 0, 'failed' => 0];
        if (!apt_ensure_schema($conn)) {
            error_log('[applicant-participants] schema: ' . $conn->error);

            return $done;
        }

        $pending = "FROM applications a
               LEFT JOIN applicant_participants x ON x.application_id = a.application_id
               LEFT JOIN users u ON u.user_id = a.submitted_by
              WHERE x.application_id IS NULL AND a.status <> 'Draft'";
        $check = $conn->query("SELECT 1 $pending LIMIT 1");
        if (!$check || !$check->fetch_row()) {
            return $done;
        }
        // Two people opening the page together must not add anyone twice.
        $lock = $conn->query("SELECT GET_LOCK(CONCAT(LEFT(DATABASE(), 40), '.applicant_sync'), 0)");
        if (!$lock || (int)($lock->fetch_row()[0] ?? 0) !== 1) {
            return $done;
        }

        try {
            $columns = apt_columns($conn, 'beneficiaries');
            // Not every form asks for gender, so "not given" has to be storable.
            if (($columns['gender']['Null'] ?? 'YES') === 'NO'
                && $conn->query('ALTER TABLE beneficiaries MODIFY gender ' . $columns['gender']['Type'] . ' NULL DEFAULT NULL')) {
                $columns['gender']['Null'] = 'YES';
            }

            $byEmail = [];
            $byPhone = [];
            $remember = static function (int $id, array $p) use (&$byEmail, &$byPhone): void {
                $name = apt_key($p['first_name'] . ' ' . $p['last_name']);
                if (($email = apt_key((string)$p['email'])) !== '') {
                    $byEmail[$email][$id] = $name;
                }
                if (($phone = apt_phone_key((string)$p['phone'])) !== '') {
                    $byPhone[$phone . '|' . $name] ??= $id;
                }
            };
            $res = $conn->query('SELECT beneficiary_id, first_name, last_name, phone, email FROM beneficiaries ORDER BY beneficiary_id');
            if (!$res) {
                throw new RuntimeException(ims_db_error($conn->error));
            }
            while ($row = $res->fetch_assoc()) {
                $remember((int)$row['beneficiary_id'], $row);
            }

            // Older databases lack some of these columns.
            $wanted = array_intersect(
                ['startup_name', 'contact_person', 'founder_names', 'email', 'phone', 'district',
                 'contact_gender', 'founder_gender', 'founders', 'other_team_members', 'form_answers'],
                array_keys(apt_columns($conn, 'applications'))
            );
            $batch = $conn->prepare(
                'SELECT a.application_id, a.`' . implode('`, a.`', $wanted) . '`,
                        u.full_name AS user_name, u.email AS user_email, u.role AS user_role '
                . $pending . ' AND a.application_id > ? ORDER BY a.application_id LIMIT 500'
            );
            $link = $conn->prepare('INSERT INTO applicant_participants (application_id, beneficiary_id) VALUES (?, ?)');
            if (!$batch || !$link) {
                throw new RuntimeException(ims_db_error($conn->error));
            }

            $last = 0;
            do {
                $batch->bind_param('i', $last);
                if (!$batch->execute()) {
                    throw new RuntimeException(ims_db_error($batch->error));
                }
                $rows = $batch->get_result()->fetch_all(MYSQLI_ASSOC);
                foreach ($rows as $a) {
                    $last = (int)$a['application_id'];
                    $person = apt_person($a);
                    $id = apt_match($person, $byEmail, $byPhone);
                    $isNew = $id === 0;

                    $conn->begin_transaction();
                    if ($isNew) {
                        $id = apt_insert($conn, $person, $columns);
                    }
                    $link->bind_param('ii', $last, $id);
                    if ($id === 0 || !$link->execute()) {
                        $conn->rollback();
                        $done['failed']++;
                        continue;
                    }
                    $conn->commit();
                    if ($isNew) {
                        $remember($id, $person);
                        $done['added']++;
                    }
                }
            } while (count($rows) === 500);
        } catch (Throwable $e) {
            error_log('[applicant-participants] ' . $e->getMessage());
            $done['failed'] = max(1, $done['failed']);
        } finally {
            $conn->query("SELECT RELEASE_LOCK(CONCAT(LEFT(DATABASE(), 40), '.applicant_sync'))");
        }

        return $done;
    }

    /**
     * The company an application names, or ''. Forms without a company question
     * store the applicant's own name as the startup name, which is not one.
     */
    function apt_company(string $startup, array $personNames): string
    {
        $startup = trim((string)preg_replace('/\s+/u', ' ', $startup));
        $key = apt_key($startup);
        $words = static function (string $name): string {
            $parts = array_filter(explode(' ', apt_key($name)), static fn(string $w): bool => $w !== '');
            sort($parts);

            return implode(' ', $parts);
        };
        if (!preg_match('/[\p{L}\p{N}]/u', $key) || in_array($key, ['n/a', 'na', 'none', 'nil', 'null', 'no', 'not applicable', 'applicant'], true)) {
            return '';
        }
        foreach ($personNames as $name) {
            if ($words((string)$name) === $words($startup)) {
                return '';
            }
        }

        return $startup;
    }

    /**
     * Fill blank participant companies from the startup name on applications,
     * newest first. Each application is used once, so what staff type, or
     * clear, afterwards is kept.
     */
    function apt_fill_companies(mysqli $conn): int
    {
        require_once __DIR__ . '/participant-import.php';
        $filled = 0;
        try {
            if (!apt_ensure_schema($conn) || !pti_company_ready($conn)) {
                return 0;
            }
            if (!isset(apt_columns($conn, 'applicant_participants')['company_checked'])
                && !$conn->query('ALTER TABLE applicant_participants ADD COLUMN company_checked TINYINT(1) NOT NULL DEFAULT 0')) {
                throw new RuntimeException(ims_db_error($conn->error));
            }
            $hasContact = isset(apt_columns($conn, 'applications')['contact_person']);
            $res = $conn->query(
                'SELECT x.application_id, x.beneficiary_id, a.startup_name,
                        ' . ($hasContact ? 'a.contact_person' : "''") . " AS contact_person,
                        b.first_name, b.last_name, u.full_name AS user_name
                   FROM applicant_participants x
                   JOIN applications a ON a.application_id = x.application_id
                   JOIN beneficiaries b ON b.beneficiary_id = x.beneficiary_id
                   LEFT JOIN users u ON u.user_id = a.submitted_by
                  WHERE x.company_checked = 0
                  ORDER BY x.application_id DESC"
            );
            $mark = $conn->prepare('UPDATE applicant_participants SET company_checked = 1 WHERE application_id = ?');
            if (!$res || !$mark) {
                throw new RuntimeException(ims_db_error($conn->error));
            }
            foreach ($res->fetch_all(MYSQLI_ASSOC) as $row) {
                $company = apt_company((string)$row['startup_name'], [
                    $row['first_name'] . ' ' . $row['last_name'], $row['contact_person'], $row['user_name'],
                ]);
                if ($company !== '') {
                    if (!pti_save_company($conn, (int)$row['beneficiary_id'], $company, true)) {
                        continue; // tried again next time
                    }
                    $filled++;
                }
                $applicationId = (int)$row['application_id'];
                $mark->bind_param('i', $applicationId);
                $mark->execute();
            }
        } catch (Throwable $e) {
            error_log('[applicant-participants] companies: ' . $e->getMessage());
        }

        return $filled;
    }

    /**
     * Opportunities participants applied to, with the project or program each
     * belongs to. Id => title, project_id, program_id, applicants.
     */
    function apt_opportunities(mysqli $conn): array
    {
        $columns = apt_columns($conn, 'application_opportunities');
        if (!$columns || !apt_ensure_schema($conn)) {
            return [];
        }
        $res = $conn->query(
            'SELECT o.opportunity_id, o.opportunity_title AS title,
                    ' . (isset($columns['project_id']) ? 'o.project_id' : 'NULL') . ' AS project_id,
                    ' . (isset($columns['program_id']) ? 'o.program_id' : 'NULL') . ' AS program_id,
                    n.applicants
               FROM application_opportunities o
               JOIN (SELECT a.opportunity_id, COUNT(DISTINCT x.beneficiary_id) AS applicants
                       FROM applicant_participants x
                       JOIN applications a ON a.application_id = x.application_id
                       JOIN beneficiaries b ON b.beneficiary_id = x.beneficiary_id
                      GROUP BY a.opportunity_id) n ON n.opportunity_id = o.opportunity_id
              ORDER BY o.opportunity_title'
        );
        if (!$res) {
            error_log('[applicant-participants] opportunities: ' . $conn->error);
        }
        $out = [];
        while ($res && ($row = $res->fetch_assoc())) {
            $out[(int)$row['opportunity_id']] = [
                'title' => trim((string)$row['title']),
                'project_id' => (int)$row['project_id'],
                'program_id' => (int)$row['program_id'],
                'applicants' => (int)$row['applicants'],
            ];
        }

        return $out;
    }

    /** SQL: participant `b` applied to one of these opportunities. */
    function apt_applied_sql(array $opportunityIds): string
    {
        $ids = implode(',', array_map('intval', $opportunityIds));

        return $ids === '' ? '0=1'
            : "b.beneficiary_id IN (SELECT x.beneficiary_id FROM applicant_participants x
                  JOIN applications a ON a.application_id = x.application_id
                 WHERE a.opportunity_id IN ($ids))";
    }

    /**
     * What each participant is in and what they applied to.
     * @return array{projects:array,programs:array,opportunities:array} participant id => ids
     */
    function apt_memberships(mysqli $conn, bool $hasApplicants): array
    {
        $out = ['projects' => [], 'programs' => [], 'opportunities' => []];
        $queries = [
            'projects' => 'SELECT DISTINCT beneficiary_id, project_id FROM project_beneficiaries',
            'programs' => 'SELECT DISTINCT beneficiary_id, program_id FROM programs_beneficiaries',
        ];
        if ($hasApplicants) {
            $queries['opportunities'] = 'SELECT DISTINCT x.beneficiary_id, a.opportunity_id
                FROM applicant_participants x JOIN applications a ON a.application_id = x.application_id';
        }
        foreach ($queries as $kind => $sql) {
            $res = $conn->query($sql);
            while ($res && ($row = $res->fetch_row())) {
                $out[$kind][(int)$row[0]][] = (int)$row[1];
            }
        }

        return $out;
    }

    /** Insert one participant, fitted to the live columns; 0 on failure. */
    function apt_insert(mysqli $conn, array $person, array $columns): int
    {
        $fields = [];
        foreach ($person as $name => $value) {
            if (!isset($columns[$name])) {
                continue;
            }
            if (is_string($value) && preg_match('/^(?:var)?char\((\d+)\)/i', (string)$columns[$name]['Type'], $m)) {
                $value = mb_substr($value, 0, (int)$m[1]);
            }
            $fields[$name] = $value === '' && $columns[$name]['Null'] === 'YES' ? null : $value;
        }

        $values = array_values($fields);
        $stmt = $conn->prepare(
            'INSERT INTO beneficiaries (`' . implode('`, `', array_keys($fields)) . '`) VALUES ('
            . implode(', ', array_fill(0, count($fields), '?')) . ')'
        );
        if (!$stmt || !$stmt->bind_param(str_repeat('s', count($values)), ...$values) || !$stmt->execute()) {
            error_log('[applicant-participants] insert: ' . ($stmt ? $stmt->error : $conn->error));

            return 0;
        }
        $id = (int)$stmt->insert_id;
        $stmt->close();

        return $id;
    }
}
