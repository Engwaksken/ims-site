<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Safeguarding: confidential case log + training / policy sign-off records
|--------------------------------------------------------------------------
| Tables (auto-created, see database/migrations/2026_12_18_safeguarding.sql):
|   sg_cases          one concern or incident, with status and follow-up date
|   sg_case_actions   its timeline: notes, status changes, assignments
|   sg_trainings      who completed which training / signed which policy
|
| Permissions (ims_allowed):
|   safeguarding.view          open the page (cases they reported or hold)
|   safeguarding.view_all      see every case
|   safeguarding.manage        assign, update and close cases
|   safeguarding.trainings     add and edit training records
| The roles come from includes/area-roles.php.
*/

const SG_STATUSES = ['Reported', 'Assessing', 'Action taken', 'Referred', 'Closed'];
const SG_OPEN_STATUSES = ['Reported', 'Assessing', 'Action taken', 'Referred'];
const SG_CATEGORIES = ['Abuse or exploitation', 'Sexual exploitation, abuse or harassment', 'Child protection', 'Bullying or harassment',
    'Discrimination', 'Staff or partner misconduct', 'Fraud or corruption', 'Data protection or privacy', 'Health and safety', 'Other'];
const SG_RISKS = ['Low', 'Medium', 'High', 'Critical'];
const SG_TRAINING_TYPES = ['Training', 'Policy sign-off'];

if (!function_exists('sg_ensure_schema')) {
    function sg_ensure_schema(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }
        try {
            $ready = $conn->query(
                "CREATE TABLE IF NOT EXISTS sg_cases (
                    case_id INT AUTO_INCREMENT PRIMARY KEY,
                    case_ref VARCHAR(20) NULL,
                    category VARCHAR(80) NOT NULL,
                    risk_level VARCHAR(20) NOT NULL DEFAULT 'Medium',
                    status VARCHAR(20) NOT NULL DEFAULT 'Reported',
                    incident_date DATE NULL,
                    location VARCHAR(190) NULL,
                    project_name VARCHAR(190) NULL,
                    people_involved TEXT NULL,
                    description TEXT NOT NULL,
                    reported_by_name VARCHAR(190) NULL,
                    reported_by INT NULL,
                    assigned_to INT NULL,
                    referred_to VARCHAR(190) NULL,
                    next_followup DATE NULL,
                    outcome TEXT NULL,
                    closed_at DATETIME NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
                    KEY idx_sg_status (status),
                    KEY idx_sg_assigned (assigned_to),
                    KEY idx_sg_reported (reported_by)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            ) && $conn->query(
                "CREATE TABLE IF NOT EXISTS sg_case_actions (
                    action_id INT AUTO_INCREMENT PRIMARY KEY,
                    case_id INT NOT NULL,
                    user_id INT NULL,
                    action_date DATE NOT NULL,
                    note TEXT NOT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_sg_action_case (case_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            ) && $conn->query(
                "CREATE TABLE IF NOT EXISTS sg_trainings (
                    record_id INT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    item_type VARCHAR(30) NOT NULL DEFAULT 'Training',
                    title VARCHAR(190) NOT NULL,
                    provider VARCHAR(190) NULL,
                    completed_on DATE NOT NULL,
                    expires_on DATE NULL,
                    notes TEXT NULL,
                    created_by INT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
                    KEY idx_sg_training_user (user_id),
                    KEY idx_sg_training_expiry (expires_on)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            // Added 2026-12-18: anonymous reports with a tracking code, messages to the reporter.
            $ready = $ready && sg_add_columns($conn, 'sg_cases', [
                'is_anonymous'  => 'TINYINT(1) NOT NULL DEFAULT 0',
                'tracking_hash' => 'CHAR(64) NULL',
                'reporter_contact' => 'VARCHAR(190) NULL',
            ]) && sg_add_columns($conn, 'sg_case_actions', [
                'shared_with_reporter' => 'TINYINT(1) NOT NULL DEFAULT 0',
                'from_reporter' => 'TINYINT(1) NOT NULL DEFAULT 0',
            ]);
        } catch (Throwable $e) {
            error_log('safeguarding schema: ' . $e->getMessage());
            $ready = false;
        }

        return (bool)$ready;
    }

    /** Adds the columns a table is missing. */
    function sg_add_columns(mysqli $conn, string $table, array $columns): bool
    {
        $have = [];
        $res = $conn->query("SHOW COLUMNS FROM `{$table}`");
        while ($res && ($c = $res->fetch_assoc())) {
            $have[$c['Field']] = true;
        }
        foreach ($columns as $name => $definition) {
            if (!isset($have[$name]) && !$conn->query("ALTER TABLE `{$table}` ADD COLUMN `{$name}` {$definition}")) {
                return false;
            }
        }
        if ($table === 'sg_cases' && !isset($have['tracking_hash'])) {
            $conn->query('ALTER TABLE sg_cases ADD UNIQUE KEY uq_sg_tracking (tracking_hash)');
        }
        return true;
    }

    function sg_roles(string $what): array
    {
        $leads = ['Administrator', 'Safeguarding Lead', 'Safeguarding Officer'];
        return match ($what) {
            'view'      => array_merge($leads, ['Safeguarding Focal Person', 'Executive Director']),
            'view_all'  => array_merge($leads, ['Executive Director']),
            'manage'    => $leads,
            'trainings' => array_merge($leads, ['HR']),
            default     => ['Administrator'],
        };
    }

    function sg_can(string $what): bool
    {
        $labels = [
            'view'      => 'Open Safeguarding (cases they reported or hold, training records)',
            'view_all'  => 'See every safeguarding case',
            'manage'    => 'Assign, update and close safeguarding cases',
            'trainings' => 'Add and edit safeguarding training and policy sign-off records',
        ];
        return function_exists('ims_allowed') && ims_allowed('safeguarding.' . $what, sg_roles($what), $labels[$what] ?? '');
    }

    function sg_query(mysqli $conn, string $sql, string $types = '', array $params = []): mysqli_stmt
    {
        $stmt = $conn->prepare($sql);
        if (!$stmt || ($types !== '' && !$stmt->bind_param($types, ...$params)) || !$stmt->execute()) {
            throw new RuntimeException('safeguarding: ' . ($stmt ? ims_db_error($stmt->error) : ims_db_error($conn->error)));
        }
        return $stmt;
    }

    function sg_rows(mysqli $conn, string $sql, string $types = '', array $params = []): array
    {
        $stmt = sg_query($conn, $sql, $types, $params);
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    /** Active staff (not members, applicants, donors or reviewers): user_id => full name. */
    function sg_staff(mysqli $conn): array
    {
        $outside = ['Member', 'Applicant', 'Donor/Partner', 'Reviewer'];
        $out = [];
        try {
            foreach (sg_rows($conn, 'SELECT user_id, full_name, role FROM users WHERE is_active = 1 ORDER BY full_name') as $u) {
                $role = (string)$u['role'];
                $base = function_exists('ims_effective_role') ? ims_effective_role($conn, $role) : $role;
                if (!in_array($role, $outside, true) && !in_array($base, $outside, true)) {
                    $out[(int)$u['user_id']] = trim((string)$u['full_name']) ?: 'User #' . (int)$u['user_id'];
                }
            }
        } catch (Throwable $e) {
            error_log('safeguarding staff: ' . $e->getMessage());
        }
        return $out;
    }

    /** People who can be given a case: holders of safeguarding.manage, else all staff. */
    function sg_case_handlers(mysqli $conn): array
    {
        $staff = sg_staff($conn);
        try {
            $roles = array_column(sg_rows($conn, "SELECT role_name FROM ims_role_permissions WHERE perm_key = 'action:safeguarding.manage'"), 'role_name');
        } catch (Throwable $e) {
            $roles = [];
        }
        $roles = $roles ?: sg_roles('manage');
        $marks = implode(',', array_fill(0, count($roles), '?'));
        try {
            $ids = array_map('intval', array_column(sg_rows($conn, "SELECT user_id FROM users WHERE is_active = 1 AND role IN ($marks)", str_repeat('s', count($roles)), $roles), 'user_id'));
        } catch (Throwable $e) {
            $ids = [];
        }
        $handlers = array_intersect_key($staff, array_flip($ids));

        return $handlers ?: $staff;
    }

    function sg_ref(int $id, string $createdAt = ''): string
    {
        return 'SG-' . ($createdAt !== '' ? date('Y', strtotime($createdAt)) : date('Y')) . '-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
    }

    /** Cases this user may see, newest first; filters: status (open|closed|<status>), risk, q, mine. */
    function sg_cases(mysqli $conn, int $uid, bool $all, array $filters = []): array
    {
        $where = [];
        $types = '';
        $params = [];
        if (!$all) {
            $where[] = '(c.reported_by = ? OR c.assigned_to = ?)';
            $types .= 'ii';
            array_push($params, $uid, $uid);
        }
        $status = (string)($filters['status'] ?? 'open');
        if ($status === 'open') {
            $where[] = "c.status <> 'Closed'";
        } elseif ($status === 'high') {
            $where[] = "c.status <> 'Closed' AND c.risk_level IN ('High', 'Critical')";
        } elseif ($status === 'overdue') {
            $where[] = "c.status <> 'Closed' AND c.next_followup < CURDATE()";
        } elseif (in_array($status, SG_STATUSES, true)) {
            $where[] = 'c.status = ?';
            $types .= 's';
            $params[] = $status;
        }
        if (in_array($filters['risk'] ?? '', SG_RISKS, true)) {
            $where[] = 'c.risk_level = ?';
            $types .= 's';
            $params[] = $filters['risk'];
        }
        if (!empty($filters['mine'])) {
            $where[] = 'c.assigned_to = ?';
            $types .= 'i';
            $params[] = $uid;
        }
        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(c.case_ref LIKE ? OR c.category LIKE ? OR c.location LIKE ? OR c.project_name LIKE ?)';
            $like = '%' . $q . '%';
            $types .= 'ssss';
            array_push($params, $like, $like, $like, $like);
        }

        return sg_rows($conn,
            "SELECT c.*, a.full_name AS assigned_name, r.full_name AS reporter_name
               FROM sg_cases c
               LEFT JOIN users a ON a.user_id = c.assigned_to
               LEFT JOIN users r ON r.user_id = c.reported_by"
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . " ORDER BY (c.status = 'Closed'), FIELD(c.risk_level, 'Critical', 'High', 'Medium', 'Low'), c.case_id DESC LIMIT 500",
            $types, $params);
    }

    function sg_case(mysqli $conn, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $rows = sg_rows($conn,
            'SELECT c.*, a.full_name AS assigned_name, r.full_name AS reporter_name
               FROM sg_cases c LEFT JOIN users a ON a.user_id = c.assigned_to LEFT JOIN users r ON r.user_id = c.reported_by
              WHERE c.case_id = ?', 'i', [$id]);
        return $rows[0] ?? null;
    }

    function sg_can_see(array $case, int $uid, bool $all): bool
    {
        return $all || (int)$case['reported_by'] === $uid || (int)$case['assigned_to'] === $uid;
    }

    function sg_actions(mysqli $conn, int $caseId): array
    {
        return sg_rows($conn,
            'SELECT a.*, u.full_name FROM sg_case_actions a LEFT JOIN users u ON u.user_id = a.user_id
              WHERE a.case_id = ? ORDER BY a.action_date DESC, a.action_id DESC', 'i', [$caseId]);
    }

    /**
     * A timeline entry. $shared: the reporter sees it when tracking the case.
     * $fromReporter: written by the reporter (no user is stored when anonymous).
     */
    function sg_add_action(mysqli $conn, int $caseId, ?int $uid, string $note, string $date = '', bool $shared = false, bool $fromReporter = false): void
    {
        $date = sg_date($date) ?? date('Y-m-d');
        $sharedFlag = $shared || $fromReporter ? 1 : 0;
        $fromFlag = $fromReporter ? 1 : 0;
        sg_query($conn, 'INSERT INTO sg_case_actions (case_id, user_id, action_date, note, shared_with_reporter, from_reporter) VALUES (?, ?, ?, ?, ?, ?)',
            'iissii', [$caseId, $uid ?: null, $date, mb_substr($note, 0, 5000), $sharedFlag, $fromFlag])->close();
    }

    /** "K7Q4-M2XP-9WTR": 12 characters without look-alikes (0/O, 1/I/L). */
    function sg_new_tracking_code(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 12; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return implode('-', str_split($code, 4));
    }

    function sg_tracking_hash(string $code): string
    {
        $clean = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $code));
        return hash('sha256', 'sg-track|' . $clean);
    }

    /** The case a tracking code belongs to, or null. */
    function sg_case_by_code(mysqli $conn, string $code): ?array
    {
        $clean = (string)preg_replace('/[^A-Za-z0-9]/', '', $code);
        if (strlen($clean) !== 12) {
            return null;
        }
        $rows = sg_rows($conn, 'SELECT * FROM sg_cases WHERE tracking_hash = ?', 's', [sg_tracking_hash($clean)]);
        return $rows[0] ?? null;
    }

    /** Timeline entries the reporter may see, oldest first. */
    function sg_reporter_updates(mysqli $conn, int $caseId): array
    {
        return sg_rows($conn,
            'SELECT action_date, note, from_reporter, created_at FROM sg_case_actions
              WHERE case_id = ? AND shared_with_reporter = 1 ORDER BY action_id', 'i', [$caseId]);
    }

    /** What each status means, in words for the person who reported. */
    function sg_status_explained(string $status): string
    {
        return match ($status) {
            'Reported'     => 'Received. The safeguarding team will look at it soon.',
            'Assessing'    => 'The safeguarding team is looking into what happened.',
            'Action taken' => 'The team has acted on your report and is following it up.',
            'Referred'     => 'The case has been passed to the right authority or service.',
            'Closed'       => 'The case is closed. Thank you for speaking up.',
            default        => $status,
        };
    }

    /** Cases a signed-in person reported under their own name. */
    function sg_my_reports(mysqli $conn, int $uid): array
    {
        return sg_rows($conn, 'SELECT case_id, case_ref, category, status, created_at, updated_at FROM sg_cases WHERE reported_by = ? ORDER BY case_id DESC', 'i', [$uid]);
    }

    /** "Y-m-d" or null. */
    function sg_date(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string)$value) : '';
        $d = $value !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        return $d && $d->format('Y-m-d') === $value ? $value : null;
    }

    function sg_text(array $in, string $key, int $max = 190): string
    {
        return mb_substr(trim((string)(is_scalar($in[$key] ?? null) ? $in[$key] : '')), 0, $max);
    }

    /** New case from the report form. ['id' => int] or ['errors' => [field => message]]. */
    /**
     * $anonymous: who reported is not stored (only the tracking code's hash).
     * $withCode: give the reporter a tracking code to follow the case.
     */
    function sg_report(mysqli $conn, array $in, int $uid, bool $canManage, bool $anonymous = false, bool $withCode = false): array
    {
        $errors = [];
        $category = sg_text($in, 'category', 80);
        $risk = sg_text($in, 'risk_level', 20);
        $description = sg_text($in, 'description', 10000);
        $incident = sg_text($in, 'incident_date', 10);
        if (!in_array($category, SG_CATEGORIES, true)) {
            $errors['category'] = 'Choose what kind of concern this is.';
        }
        if (!in_array($risk, SG_RISKS, true)) {
            $errors['risk_level'] = 'Choose the risk level.';
        }
        if (mb_strlen($description) < 10) {
            $errors['description'] = 'Describe what happened (at least a sentence).';
        }
        if ($incident !== '' && (sg_date($incident) === null || $incident > date('Y-m-d'))) {
            $errors['incident_date'] = 'Give the date it happened (not in the future).';
        }
        $assigned = $canManage ? (int)($in['assigned_to'] ?? 0) : 0;
        if ($assigned > 0 && !isset(sg_staff($conn)[$assigned])) {
            $errors['assigned_to'] = 'Choose a member of staff.';
        }
        $followup = sg_date($in['next_followup'] ?? '');
        if ($errors) {
            return ['errors' => $errors];
        }

        $location = sg_text($in, 'location');
        $project = sg_text($in, 'project_name');
        $people = sg_text($in, 'people_involved', 5000);
        $reporterName = sg_text($in, 'reported_by_name');
        $incidentDate = $incident !== '' ? $incident : null;
        $assignedTo = $assigned > 0 ? $assigned : null;
        $reportedBy = $anonymous ? null : $uid;
        $contact = $anonymous ? '' : sg_text($in, 'reporter_contact');   // never keep contact details with an anonymous report
        $code = $withCode || $anonymous ? sg_new_tracking_code() : '';
        $hash = $code !== '' ? sg_tracking_hash($code) : null;
        $anonFlag = $anonymous ? 1 : 0;
        $stmt = sg_query($conn,
            'INSERT INTO sg_cases (category, risk_level, status, incident_date, location, project_name, people_involved, description,
                                   reported_by_name, reported_by, assigned_to, next_followup, is_anonymous, tracking_hash, reporter_contact)
             VALUES (?, ?, \'Reported\', ?, NULLIF(?, \'\'), NULLIF(?, \'\'), NULLIF(?, \'\'), ?, NULLIF(?, \'\'), ?, ?, ?, ?, ?, NULLIF(?, \'\'))',
            'ssssssssiisiss', [$category, $risk, $incidentDate, $location, $project, $people, $description, $reporterName, $reportedBy, $assignedTo, $followup, $anonFlag, $hash, $contact]);
        $id = (int)$stmt->insert_id;
        $stmt->close();
        $ref = sg_ref($id);
        sg_query($conn, 'UPDATE sg_cases SET case_ref = ? WHERE case_id = ?', 'si', [$ref, $id])->close();
        sg_add_action($conn, $id, $reportedBy,
            ($anonymous ? 'Reported anonymously' : 'Case reported') . ($reporterName !== '' ? ' (received from ' . $reporterName . ')' : '') . '.', '', true);

        // Tell the safeguarding team (never the details, only that a case is waiting).
        $notify = $assignedTo ? [$assignedTo] : array_keys(sg_case_handlers($conn));
        foreach (array_diff($notify, [$uid]) as $to) {
            sg_notify((int)$to, 'Safeguarding case ' . $ref, ($assignedTo ? 'A case was assigned to you' : 'A new case was reported') . " ({$risk} risk). Open Safeguarding to see it.", $id, $risk);
        }

        return ['id' => $id, 'ref' => $ref, 'code' => $code];
    }

    /** Status, risk, assignment, follow-up, referral, outcome and a timeline note. */
    function sg_update(mysqli $conn, int $id, array $in, int $uid): array
    {
        $case = sg_case($conn, $id);
        if (!$case) {
            return ['error' => 'That case no longer exists.'];
        }
        $status = sg_text($in, 'status', 20);
        $risk = sg_text($in, 'risk_level', 20);
        if (!in_array($status, SG_STATUSES, true) || !in_array($risk, SG_RISKS, true)) {
            return ['error' => 'Choose a status and risk level from the lists.'];
        }
        $assigned = (int)($in['assigned_to'] ?? 0);
        if ($assigned > 0 && !isset(sg_staff($conn)[$assigned])) {
            return ['error' => 'Choose a member of staff to hold the case.'];
        }
        $followup = sg_date($in['next_followup'] ?? '');
        $referred = sg_text($in, 'referred_to');
        $outcome = sg_text($in, 'outcome', 5000);
        $note = sg_text($in, 'note', 5000);
        if ($status === 'Referred' && $referred === '') {
            return ['error' => 'Say who the case was referred to.'];
        }
        if ($status === 'Closed' && $outcome === '') {
            return ['error' => 'Write the outcome before closing the case.'];
        }

        $changes = [];
        if ($status !== $case['status']) {
            $changes[] = "Status: {$case['status']} -> {$status}";
        }
        if ($risk !== $case['risk_level']) {
            $changes[] = "Risk: {$case['risk_level']} -> {$risk}";
        }
        if ($assigned !== (int)$case['assigned_to']) {
            $changes[] = 'Assigned to ' . ($assigned > 0 ? (sg_staff($conn)[$assigned] ?? 'staff') : 'nobody');
        }
        if ($followup !== $case['next_followup']) {
            $changes[] = 'Next follow-up: ' . ($followup !== null ? date('d M Y', strtotime($followup)) : 'none');
        }
        if ($referred !== (string)$case['referred_to'] && $referred !== '') {
            $changes[] = 'Referred to ' . $referred;
        }

        $assignedTo = $assigned > 0 ? $assigned : null;
        $closedAt = $status === 'Closed' ? ($case['closed_at'] ?: date('Y-m-d H:i:s')) : null;
        sg_query($conn,
            'UPDATE sg_cases SET status = ?, risk_level = ?, assigned_to = ?, next_followup = ?, referred_to = NULLIF(?, \'\'),
                    outcome = NULLIF(?, \'\'), closed_at = ? WHERE case_id = ?',
            'ssissssi', [$status, $risk, $assignedTo, $status === 'Closed' ? null : $followup, $referred, $outcome, $closedAt, $id])->close();

        $share = !empty($in['share_note']) && $note !== '';
        // The team's full record; the reporter only ever sees the new status and notes shared on purpose.
        $text = trim(implode('. ', $changes) . ($changes && $note !== '' && !$share ? '. ' : '') . ($share ? '' : $note));
        if ($text !== '') {
            sg_add_action($conn, $id, $uid, $text, (string)($in['action_date'] ?? ''));
        }
        if ($status !== $case['status'] && $case['tracking_hash']) {
            sg_add_action($conn, $id, $uid, 'Status: ' . $status . '. ' . sg_status_explained($status), '', true);
        }
        if ($share) {
            sg_add_action($conn, $id, $uid, $note, (string)($in['action_date'] ?? ''), true);
        }
        if ($assignedTo && $assignedTo !== (int)$case['assigned_to'] && $assignedTo !== $uid) {
            sg_notify($assignedTo, 'Safeguarding case ' . $case['case_ref'], "A case was assigned to you ({$risk} risk). Open Safeguarding to see it.", $id, $risk);
        }

        return ['ok' => true];
    }

    function sg_notify(int $userId, string $title, string $message, int $caseId, string $risk): void
    {
        if (function_exists('notify_user')) {
            try {
                notify_user($userId, $title, $message, in_array($risk, ['High', 'Critical'], true) ? 'danger' : 'warning', $caseId, 'safeguarding_case');
            } catch (Throwable $e) {
                error_log('safeguarding notify: ' . $e->getMessage());
            }
        }
    }

    /** Counts for the stat cards. */
    function sg_case_totals(mysqli $conn, int $uid, bool $all): array
    {
        $scope = $all ? '1=1' : '(reported_by = ? OR assigned_to = ?)';
        $rows = sg_rows($conn,
            "SELECT SUM(status <> 'Closed') AS open_cases,
                    SUM(status <> 'Closed' AND risk_level IN ('High', 'Critical')) AS high_risk,
                    SUM(status <> 'Closed' AND next_followup < CURDATE()) AS overdue,
                    SUM(status = 'Closed' AND YEAR(closed_at) = YEAR(CURDATE())) AS closed_year
               FROM sg_cases WHERE $scope", $all ? '' : 'ii', $all ? [] : [$uid, $uid]);
        return array_map('intval', $rows[0] ?? []);
    }

    /*
    | Training and policy sign-off records
    */

    /** Records with their state: 'expired', 'expiring' (within 30 days) or 'valid'. */
    function sg_trainings(mysqli $conn, array $filters = [], ?int $onlyUser = null): array
    {
        $where = [];
        $types = '';
        $params = [];
        if ($onlyUser !== null) {
            $where[] = 't.user_id = ?';
            $types .= 'i';
            $params[] = $onlyUser;
        }
        if (in_array($filters['type'] ?? '', SG_TRAINING_TYPES, true)) {
            $where[] = 't.item_type = ?';
            $types .= 's';
            $params[] = $filters['type'];
        }
        $state = (string)($filters['state'] ?? '');
        if ($state === 'expired') {
            $where[] = 't.expires_on < CURDATE()';
        } elseif ($state === 'expiring') {
            $where[] = 't.expires_on BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)';
        }
        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(t.title LIKE ? OR u.full_name LIKE ? OR t.provider LIKE ?)';
            $like = '%' . $q . '%';
            $types .= 'sss';
            array_push($params, $like, $like, $like);
        }
        $rows = sg_rows($conn,
            'SELECT t.*, u.full_name FROM sg_trainings t LEFT JOIN users u ON u.user_id = t.user_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY (t.expires_on IS NULL), t.expires_on, u.full_name, t.completed_on DESC LIMIT 1000', $types, $params);
        $today = date('Y-m-d');
        $soon = date('Y-m-d', strtotime('+30 days'));
        foreach ($rows as &$r) {
            $exp = (string)($r['expires_on'] ?? '');
            $r['state'] = $exp === '' ? 'valid' : ($exp < $today ? 'expired' : ($exp <= $soon ? 'expiring' : 'valid'));
        }
        unset($r);

        return $rows;
    }

    function sg_training_totals(mysqli $conn): array
    {
        $rows = sg_rows($conn,
            'SELECT COUNT(DISTINCT user_id) AS people,
                    SUM(expires_on < CURDATE()) AS expired,
                    SUM(expires_on BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)) AS expiring
               FROM sg_trainings');
        return array_map('intval', $rows[0] ?? []);
    }

    /** Active staff with no record of a title containing $title (e.g. "Safeguarding"). */
    function sg_staff_without(mysqli $conn, string $title = 'safeguarding'): array
    {
        $done = array_flip(array_map('intval', array_column(sg_rows($conn,
            'SELECT DISTINCT user_id FROM sg_trainings WHERE title LIKE ? AND (expires_on IS NULL OR expires_on >= CURDATE())',
            's', ['%' . $title . '%']), 'user_id')));
        return array_diff_key(sg_staff($conn), $done);
    }

    /** Save one record (new when $id = 0). ['ok'] or ['error']. */
    function sg_save_training(mysqli $conn, int $id, array $in, int $uid): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', (array)($in['user_ids'] ?? [$in['user_id'] ?? 0])))));
        $type = sg_text($in, 'item_type', 30);
        $title = sg_text($in, 'title');
        $completed = sg_date($in['completed_on'] ?? '');
        $expires = sg_date($in['expires_on'] ?? '');
        $staff = sg_staff($conn);
        if (!$userIds || array_diff($userIds, array_keys($staff))) {
            return ['error' => 'Choose the staff member(s).'];
        }
        if (!in_array($type, SG_TRAINING_TYPES, true) || $title === '') {
            return ['error' => 'Give the type and the name of the training or policy.'];
        }
        if ($completed === null || $completed > date('Y-m-d')) {
            return ['error' => 'Give the date it was completed or signed (not in the future).'];
        }
        if ($expires !== null && $expires <= $completed) {
            return ['error' => 'The expiry date must be after the completion date.'];
        }
        $provider = sg_text($in, 'provider');
        $notes = sg_text($in, 'notes', 2000);
        if ($id > 0) {
            sg_query($conn,
                'UPDATE sg_trainings SET user_id = ?, item_type = ?, title = ?, provider = NULLIF(?, \'\'), completed_on = ?, expires_on = ?, notes = NULLIF(?, \'\') WHERE record_id = ?',
                'issssssi', [$userIds[0], $type, $title, $provider, $completed, $expires, $notes, $id])->close();
            return ['ok' => true, 'count' => 1];
        }
        foreach ($userIds as $userId) {
            sg_query($conn,
                'INSERT INTO sg_trainings (user_id, item_type, title, provider, completed_on, expires_on, notes, created_by) VALUES (?, ?, ?, NULLIF(?, \'\'), ?, ?, NULLIF(?, \'\'), ?)',
                'issssssi', [$userId, $type, $title, $provider, $completed, $expires, $notes, $uid])->close();
        }

        return ['ok' => true, 'count' => count($userIds)];
    }
}
