<?php
declare(strict_types=1);

/**
 * Keep the names on event registrations in step with the people records.
 *
 * A registration stores its own copy of the attendee's name (and email), as
 * typed on the day. When an admin later corrects a person in Users or
 * Participants (e.g. "Kenneth" -> "Kenneth Wakabala"), the attendance sheet,
 * reports and PDFs must show the corrected name. Two ways in:
 *
 *  - ev_refresh_event_names(): run when an event's attendance or report page
 *    loads, so every sheet picks up the current names (covers edits made
 *    anywhere, including before this code existed).
 *  - ev_sync_user_registrations() / ev_sync_beneficiary_registrations(): run
 *    right after an admin saves a user or participant, so all of that
 *    person's registrations (every event) change at once, email included.
 *
 * Which record a registration follows, most specific last (last one wins):
 *   1. a participant (beneficiaries) with the same email, when the
 *      registration is not linked to anyone
 *   2. a member company team member with the same email
 *   3. a user account with the same email (or staff work email)
 *   4. the user it is linked to (event_registrations.user_id, staff picks)
 *   5. the participant it is linked to (event_registrations.beneficiary_id)
 * Email matches only count when exactly one record has that email.
 * Rows staff corrected on the attendance sheet (details_edited_at set) are
 * left alone by the refresh; a later save of the person record still applies.
 */

require_once __DIR__ . '/event-links.php';

if (!function_exists('ev_refresh_event_names')) {
    /** Collation-safe, case-insensitive email key for cross-table joins. */
    function ev_people_email_key(string $expr): string
    {
        return "CONVERT(LOWER(TRIM({$expr})) USING utf8mb4) COLLATE utf8mb4_unicode_ci";
    }

    function ev_people_table_exists(mysqli $conn, string $table): bool
    {
        static $cache = [];
        if (!array_key_exists($table, $cache)) {
            try {
                $res = $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($table) . "'");
                $cache[$table] = $res && $res->num_rows > 0;
            } catch (Throwable $e) {
                $cache[$table] = false;
            }
        }
        return $cache[$table];
    }

    /** Run one sync statement; a failure is logged, never shown to the user. */
    function ev_people_exec(mysqli $conn, string $sql, string $types = '', array $params = []): int
    {
        try {
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                error_log('event-people-sync: prepare failed: ' . $conn->error);
                return 0;
            }
            if ($types !== '') {
                $stmt->bind_param($types, ...$params);
            }
            $stmt->execute();
            $n = max(0, (int)$stmt->affected_rows);
            $stmt->close();
            return $n;
        } catch (Throwable $e) {
            error_log('event-people-sync: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Refresh attendee names on one event's registrations from the people
     * records. Returns the number of rows changed.
     */
    function ev_refresh_event_names(mysqli $conn, int $eventId): int
    {
        if ($eventId <= 0) {
            return 0;
        }
        $hasUserId = ev_has_column($conn, 'event_registrations', 'user_id');
        // Rows staff corrected on the attendance sheet keep their details.
        $manual = ev_has_column($conn, 'event_registrations', 'details_edited_at')
            ? ' AND er.details_edited_at IS NULL' : '';
        $erKey = ev_people_email_key('er.email');
        $unlinked = 'er.beneficiary_id IS NULL' . ($hasUserId ? ' AND er.user_id IS NULL' : '');
        // Only write when the name really changed (BINARY: case fixes count too).
        $changed = static fn(string $new): string =>
            "TRIM({$new}) <> ''{$manual} AND NOT (BINARY COALESCE(er.attendee_name, '') <=> BINARY TRIM({$new}))";
        $n = 0;

        // 1. Participant with the same email.
        $n += ev_people_exec($conn, "
            UPDATE event_registrations er
            JOIN (SELECT " . ev_people_email_key('email') . " AS em,
                         MAX(TRIM(CONCAT_WS(' ', first_name, last_name))) AS nm
                    FROM beneficiaries
                   WHERE email IS NOT NULL AND TRIM(email) <> ''
                   GROUP BY em HAVING COUNT(*) = 1) x ON x.em = {$erKey}
               SET er.attendee_name = TRIM(x.nm)
             WHERE er.event_id = ? AND {$unlinked} AND " . $changed('x.nm'), 'i', [$eventId]);

        // 2. Member company team member with the same email.
        if (ev_people_table_exists($conn, 'hub_team_members')) {
            $n += ev_people_exec($conn, "
                UPDATE event_registrations er
                JOIN (SELECT " . ev_people_email_key('email') . " AS em, MAX(TRIM(full_name)) AS nm
                        FROM hub_team_members
                       WHERE email IS NOT NULL AND TRIM(email) <> ''
                       GROUP BY em HAVING COUNT(*) = 1) x ON x.em = {$erKey}
                   SET er.attendee_name = TRIM(x.nm)
                 WHERE er.event_id = ? AND {$unlinked} AND " . $changed('x.nm'), 'i', [$eventId]);
        }

        // 3. User account with the same email, or a staff work email.
        $n += ev_people_exec($conn, "
            UPDATE event_registrations er
            JOIN (SELECT " . ev_people_email_key('email') . " AS em, MAX(TRIM(full_name)) AS nm
                    FROM users
                   WHERE email IS NOT NULL AND TRIM(email) <> ''
                   GROUP BY em HAVING COUNT(*) = 1) x ON x.em = {$erKey}
               SET er.attendee_name = TRIM(x.nm)
             WHERE er.event_id = ? AND {$unlinked} AND " . $changed('x.nm'), 'i', [$eventId]);
        if (ev_people_table_exists($conn, 'employee_directory')
            && ev_has_column($conn, 'employee_directory', 'company_email')
            && ev_has_column($conn, 'employee_directory', 'user_id')) {
            $n += ev_people_exec($conn, "
                UPDATE event_registrations er
                JOIN (SELECT " . ev_people_email_key('ed.company_email') . " AS em, MAX(TRIM(u.full_name)) AS nm
                        FROM employee_directory ed
                        JOIN users u ON u.user_id = ed.user_id
                       WHERE ed.company_email IS NOT NULL AND TRIM(ed.company_email) <> ''
                       GROUP BY em HAVING COUNT(DISTINCT u.user_id) = 1) x ON x.em = {$erKey}
                   SET er.attendee_name = TRIM(x.nm)
                 WHERE er.event_id = ? AND {$unlinked} AND " . $changed('x.nm'), 'i', [$eventId]);
        }

        // 4. The user the registration is linked to.
        if ($hasUserId) {
            $n += ev_people_exec($conn, "
                UPDATE event_registrations er
                JOIN users u ON u.user_id = er.user_id
                   SET er.attendee_name = TRIM(u.full_name)
                 WHERE er.event_id = ? AND er.beneficiary_id IS NULL AND " . $changed('u.full_name'), 'i', [$eventId]);
        }

        // 5. The participant the registration is linked to.
        $n += ev_people_exec($conn, "
            UPDATE event_registrations er
            JOIN beneficiaries b ON b.beneficiary_id = er.beneficiary_id
               SET er.attendee_name = TRIM(CONCAT_WS(' ', b.first_name, b.last_name))
             WHERE er.event_id = ? AND " . $changed("CONCAT_WS(' ', b.first_name, b.last_name)"), 'i', [$eventId]);

        return $n;
    }

    /** A person's email before an edit, to find registrations made with it. */
    function ev_people_current_email(mysqli $conn, string $table, string $idColumn, int $id): string
    {
        try {
            $stmt = $conn->prepare("SELECT email FROM `{$table}` WHERE `{$idColumn}` = ? LIMIT 1");
            if (!$stmt) {
                return '';
            }
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return trim((string)($row['email'] ?? ''));
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * After an admin saves a user: put the user's current name (and new
     * email, if it changed) on every registration that belongs to them.
     * $oldEmail = the email before the save.
     */
    function ev_sync_user_registrations(mysqli $conn, int $userId, string $oldEmail = ''): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $stmt = $conn->prepare('SELECT full_name, email FROM users WHERE user_id = ? LIMIT 1');
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $name = trim((string)($user['full_name'] ?? ''));
        if ($name === '') {
            return 0;
        }
        $email = trim((string)($user['email'] ?? ''));
        $oldEmail = trim($oldEmail) !== '' ? trim($oldEmail) : $email;

        $hasUserId = ev_has_column($conn, 'event_registrations', 'user_id');
        $where = '(er.beneficiary_id IS NULL AND ' . ev_people_email_key('er.email') . ' = ' . ev_people_email_key('?')
            . ($hasUserId ? ' AND (er.user_id IS NULL OR er.user_id = ?)) OR (er.beneficiary_id IS NULL AND er.user_id = ?)' : ')');
        $types = 's' . ($hasUserId ? 'ii' : '');
        $params = $hasUserId ? [$oldEmail, $userId, $userId] : [$oldEmail];

        return ev_people_exec($conn, "
            UPDATE event_registrations er
               SET er.attendee_name = ?,
                   er.email = IF(? <> '', ?, er.email)
             WHERE {$where}", 'sss' . $types, array_merge([$name, $email, $email], $params));
    }

    /**
     * After an admin saves a participant: put their current name (and new
     * email) on their registrations. $oldEmail = the email before the save.
     */
    function ev_sync_beneficiary_registrations(mysqli $conn, int $beneficiaryId, string $oldEmail = ''): int
    {
        if ($beneficiaryId <= 0) {
            return 0;
        }
        $stmt = $conn->prepare("SELECT TRIM(CONCAT_WS(' ', first_name, last_name)) AS full_name, email, gender
                                  FROM beneficiaries WHERE beneficiary_id = ? LIMIT 1");
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('i', $beneficiaryId);
        $stmt->execute();
        $person = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $name = trim((string)($person['full_name'] ?? ''));
        if ($name === '') {
            return 0;
        }
        $email = trim((string)($person['email'] ?? ''));
        $gender = trim((string)($person['gender'] ?? ''));
        $gender = in_array($gender, ev_genders(), true) ? $gender : '';
        $oldEmail = trim($oldEmail) !== '' ? trim($oldEmail) : $email;

        $hasUserId = ev_has_column($conn, 'event_registrations', 'user_id');
        $hasGender = ev_has_column($conn, 'event_registrations', 'gender');
        $where = 'er.beneficiary_id = ?';
        if ($oldEmail !== '') {
            $where .= ' OR (er.beneficiary_id IS NULL' . ($hasUserId ? ' AND er.user_id IS NULL' : '')
                . ' AND ' . ev_people_email_key('er.email') . ' = ' . ev_people_email_key('?') . ')';
        }
        $sql = "UPDATE event_registrations er
                   SET er.attendee_name = ?,
                       er.email = IF(? <> '', ?, er.email)"
            . ($hasGender ? ", er.gender = IF(? <> '', ?, er.gender)" : '')
            . " WHERE {$where}";
        $types = 'sss' . ($hasGender ? 'ss' : '') . 'i' . ($oldEmail !== '' ? 's' : '');
        $params = [$name, $email, $email];
        if ($hasGender) {
            array_push($params, $gender, $gender);
        }
        $params[] = $beneficiaryId;
        if ($oldEmail !== '') {
            $params[] = $oldEmail;
        }
        return ev_people_exec($conn, $sql, $types, $params);
    }
}
