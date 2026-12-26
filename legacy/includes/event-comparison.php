<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Applicants compared with event attendance (page: legacy/event-comparison.php)
|--------------------------------------------------------------------------
| Applicants come from the opportunities of a project or program, attendance
| from its events. Nothing links the two, so people are matched, strongest
| evidence first:
|   1. the same participant record
|   2. the same email, with a word of the name in common
|   3. the same phone number and name
|   4. the same full name, when only one person on each side has it
|   5. the same email with a different name
| 4 and 5 are marked "check": they are likely, not certain. Someone who signed
| in with an email one day and only a phone number another day is joined through
| their application, so nobody is counted twice.
*/

require_once __DIR__ . '/applicant-participants.php';
require_once __DIR__ . '/event-links.php';

if (!function_exists('evc_compare')) {
    /** Result groups: key => [label, explanation, badge]. */
    function evc_groups(): array
    {
        return [
            'both' => ['Applied and attended', 'Applicants with attendance recorded.', 'badge-success'],
            'no_attendance' => ['Registered, not attended', 'Applicants who registered for an event but have no attendance recorded.', 'badge-warning'],
            'not_registered' => ['Applied, never registered', 'Applicants who are not on any attendance sheet.', 'badge-danger'],
            'not_applied' => ['Attended, did not apply', 'People with attendance recorded who have no application.', 'badge-info'],
            'registered_only' => ['Registered, did not apply', 'Registered for an event, no attendance recorded and no application.', 'badge-secondary'],
        ];
    }

    function evc_rows(mysqli $conn, string $sql): array
    {
        $res = $conn->query($sql);
        if (!$res) {
            throw new RuntimeException('event comparison: ' . ims_db_error($conn->error));
        }

        return $res->fetch_all(MYSQLI_ASSOC);
    }

    /** "project-3" => [label, kind] for every project and program. */
    function evc_scopes(mysqli $conn): array
    {
        $out = [];
        foreach (evc_rows($conn, 'SELECT project_id, project_name FROM projects ORDER BY project_name') as $r) {
            $out['project-' . (int)$r['project_id']] = [trim((string)$r['project_name']), 'Projects'];
        }
        foreach (evc_rows($conn, 'SELECT id, program_name FROM programs ORDER BY program_name') as $r) {
            $out['program-' . (int)$r['id']] = [trim((string)$r['program_name']), 'Programs'];
        }

        return $out;
    }

    /** SQL condition on project_id / program_id for a valid scope. */
    function evc_scope_sql(string $scope): string
    {
        [$kind, $id] = explode('-', $scope) + [1 => '0'];

        return ($kind === 'program' ? 'program_id' : 'project_id') . ' = ' . (int)$id;
    }

    /** Events of the scope (all events without one), newest first; id => row. */
    function evc_events(mysqli $conn, string $scope): array
    {
        return array_column(evc_rows(
            $conn,
            "SELECT event_id, event_title, event_date, project_id, program_id FROM hub_events
              WHERE COALESCE(event_status, '') <> 'Cancelled'" . ($scope !== '' ? ' AND ' . evc_scope_sql($scope) : '')
                . ' ORDER BY event_date DESC, event_id DESC' . ($scope !== '' ? '' : ' LIMIT 300')
        ), null, 'event_id');
    }

    /** Opportunities with sent applications; id => row, 'in_scope' when linked to the scope. */
    function evc_opportunities(mysqli $conn, string $scope): array
    {
        $columns = apt_columns($conn, 'application_opportunities');
        $needed = str_starts_with($scope, 'program-') ? 'program_id' : 'project_id';
        $inScope = $scope !== '' && isset($columns[$needed]) ? '(o.' . evc_scope_sql($scope) . ')' : '0';

        return array_column(evc_rows(
            $conn,
            "SELECT o.opportunity_id, o.opportunity_title AS title, COALESCE({$inScope}, 0) AS in_scope, n.applications
               FROM application_opportunities o
               JOIN (SELECT opportunity_id, COUNT(*) AS applications FROM applications WHERE status <> 'Draft' GROUP BY opportunity_id) n
                 ON n.opportunity_id = o.opportunity_id
              ORDER BY o.opportunity_title"
        ), null, 'opportunity_id');
    }

    /** Words of a name in a fixed order, so "Okello Jane" equals "Jane OKELLO". */
    function evc_words(string $name): array
    {
        $words = array_unique(preg_split('/[^\p{L}\p{N}]+/u', apt_key($name), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        sort($words, SORT_STRING);

        return $words;
    }

    /**
     * Do two names belong together? Loose: one word in common (enough with the
     * same email). Strict: two, or the whole of a one-word name, because
     * relatives often share a phone and a surname.
     */
    function evc_same_name(string $a, string $b, bool $strict): bool
    {
        [$a, $b] = [evc_words($a), evc_words($b)];
        $common = count(array_intersect($a, $b));

        return $common >= ($strict ? max(1, min(2, count($a), count($b))) : 1);
    }

    /** Add an entry's keys to a lookup of list positions. */
    function evc_index(array &$index, int $i, array $p): void
    {
        foreach ($p['ids'] as $id) {
            $index['id'][$id][$i] = $i;
        }
        foreach ($p['emails'] as $email) {
            $index['email'][$email][$i] = $i;
        }
        foreach ($p['phones'] as $phone) {
            $index['phone'][$phone][$i] = $i;
        }
        foreach ($p['names'] as $name) {
            if (count($words = evc_words($name)) >= 2) {
                $index['name'][implode(' ', $words)][$i] = $i;
            }
        }
    }

    /** Position of the person an index holds for this evidence, or null. $used positions are skipped. */
    function evc_find(array $p, array $people, array $index, string $by, array $used = []): ?int
    {
        $keys = ['id' => $p['ids'], 'email' => $p['emails'], 'email_strict' => $p['emails'], 'email_only' => $p['emails'], 'phone' => $p['phones'],
            'name' => array_map(static fn(string $n): string => implode(' ', evc_words($n)), $p['names'])][$by];
        foreach ($keys as $key) {
            $found = array_diff($index[str_starts_with($by, 'email') ? 'email' : $by][$key] ?? [], $used);
            if ($by === 'name') {
                if (count($found) === 1) {
                    return (int)reset($found);
                }
                continue;
            }
            foreach ($found as $i) {
                if ($by === 'id' || $by === 'email_only') {
                    return $i;
                }
                foreach ($p['names'] as $name) {
                    foreach ($people[$i]['names'] as $known) {
                        if (evc_same_name($name, $known, $by !== 'email')) {
                            return $i;
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * Join entries that are the same person (several days, events or
     * applications). 'items' of joined entries are put together.
     */
    function evc_people(array $entries): array
    {
        $people = [];
        $index = ['id' => [], 'email' => [], 'phone' => [], 'name' => []];
        foreach ($entries as $entry) {
            $at = evc_find($entry, $people, $index, 'id')
                ?? evc_find($entry, $people, $index, 'email')
                ?? evc_find($entry, $people, $index, 'phone');
            if ($at === null && ($same = evc_find($entry, $people, $index, 'name')) !== null) {
                // The name alone only joins entries when one of them has no contact at all.
                $bare = static fn(array $p): bool => !$p['emails'] && !$p['phones'];
                $at = $bare($entry) || $bare($people[$same]) ? $same : null;
            }
            if ($at === null) {
                $at = count($people);
                $people[] = $entry;
            } else {
                foreach (['ids', 'emails', 'phones', 'names'] as $list) {
                    $people[$at][$list] = array_values(array_unique([...$people[$at][$list], ...$entry[$list]]));
                }
                $people[$at]['items'] = [...$people[$at]['items'], ...$entry['items']];
                foreach (['gender', 'email', 'phone', 'district', 'organisation', 'refugee', 'type'] as $field) {
                    $people[$at][$field] = $people[$at][$field] !== '' ? $people[$at][$field] : $entry[$field];
                }
            }
            evc_index($index, $at, $entry);
        }

        return $people;
    }

    function evc_entry(string $name, string $email, string $phone, array $ids, array $item, array $more): array
    {
        $name = trim($name);

        return $more + [
            'names' => $name !== '' ? [$name] : [],
            'emails' => ($e = apt_key($email)) !== '' ? [$e] : [],
            'phones' => ($p = apt_phone_key($phone)) !== '' ? [$p] : [],
            'ids' => $ids,
            'items' => [$item],
            'email' => trim($email),
            'phone' => trim($phone),
            'gender' => '', 'district' => '', 'organisation' => '', 'refugee' => '', 'type' => '',
        ];
    }

    /** Everyone who sent an application to one of the opportunities. */
    function evc_applicants(mysqli $conn, array $opportunityIds): array
    {
        $ids = implode(',', array_map('intval', $opportunityIds));
        if ($ids === '') {
            return [];
        }
        // Older databases lack some of these columns.
        $wanted = array_intersect(
            ['startup_name', 'contact_person', 'founder_names', 'email', 'phone', 'district', 'contact_gender',
             'founder_gender', 'founders', 'other_team_members', 'form_answers', 'submitted_at'],
            array_keys(apt_columns($conn, 'applications'))
        );
        $linked = apt_ensure_schema($conn);
        $res = $conn->query(
            'SELECT a.application_id, a.opportunity_id, a.status, a.`' . implode('`, a.`', $wanted) . '`,
                    u.full_name AS user_name, u.email AS user_email, u.role AS user_role, ' . ($linked ? 'x.beneficiary_id' : 'NULL AS beneficiary_id') . '
               FROM applications a
               LEFT JOIN users u ON u.user_id = a.submitted_by
               ' . ($linked ? 'LEFT JOIN applicant_participants x ON x.application_id = a.application_id' : '') . "
              WHERE a.status <> 'Draft' AND a.opportunity_id IN ({$ids})
              ORDER BY a.application_id"
        );
        if (!$res) {
            throw new RuntimeException('event comparison applicants: ' . ims_db_error($conn->error));
        }

        $entries = [];
        while ($a = $res->fetch_assoc()) {
            $person = apt_person($a);
            $entries[] = evc_entry(
                $person['first_name'] . ' ' . $person['last_name'],
                (string)$person['email'],
                (string)$person['phone'],
                (int)$a['beneficiary_id'] > 0 ? ['b' . (int)$a['beneficiary_id']] : [],
                [
                    'application_id' => (int)$a['application_id'],
                    'opportunity_id' => (int)$a['opportunity_id'],
                    // Live data holds "shortlisted" as well as "Shortlisted".
                    'status' => ucwords(strtolower(trim((string)$a['status']))),
                    'submitted' => substr((string)($a['submitted_at'] ?? ''), 0, 10),
                ],
                [
                    'gender' => (string)$person['gender'],
                    'district' => (string)$person['district'],
                    'organisation' => trim((string)($a['startup_name'] ?? '')),
                    'refugee' => apx_refugee(apx_form_answers((string)($a['form_answers'] ?? ''), [])),
                    'type' => 'Applicant',
                ]
            );
        }

        return evc_people($entries);
    }

    /** Everyone registered for one of the events (cancelled registrations left out). */
    function evc_attendees(mysqli $conn, array $eventIds): array
    {
        $ids = implode(',', array_map('intval', $eventIds));
        if ($ids === '') {
            return [];
        }
        $rows = evc_rows(
            $conn,
            "SELECT er.*, b.gender AS beneficiary_gender
               FROM event_registrations er
               LEFT JOIN beneficiaries b ON b.beneficiary_id = er.beneficiary_id
              WHERE er.event_id IN ({$ids}) AND COALESCE(er.registration_status, '') <> 'Cancelled'
              ORDER BY er.attendance_date, er.registration_id"
        );
        $entries = [];
        foreach ($rows as $r) {
            $recordIds = [];
            foreach (['b' => 'beneficiary_id', 'm' => 'member_id', 'u' => 'user_id'] as $prefix => $column) {
                if ((int)($r[$column] ?? 0) > 0) {
                    $recordIds[] = $prefix . (int)$r[$column];
                }
            }
            $entries[] = evc_entry(
                (string)$r['attendee_name'],
                (string)($r['email'] ?? ''),
                (string)($r['phone'] ?? ''),
                $recordIds,
                [
                    'event_id' => (int)$r['event_id'],
                    'day' => substr((string)($r['attendance_date'] ?? ''), 0, 10),
                    'attended' => ev_attendance_recorded($r),
                ],
                [
                    'gender' => trim((string)(($r['gender'] ?? '') ?: ($r['beneficiary_gender'] ?? ''))),
                    'district' => trim((string)($r['district'] ?? '')),
                    'organisation' => trim((string)($r['organization'] ?? '')),
                    'refugee' => isset($r['is_refugee']) ? ((int)$r['is_refugee'] === 1 ? 'Yes' : 'No') : '',
                    'type' => match (true) {
                        !empty($r['user_id']) => 'Staff',
                        !empty($r['member_id']) => 'Member',
                        !empty($r['beneficiary_id']) => 'Participant',
                        default => 'Guest',
                    },
                ]
            );
        }

        return evc_people($entries);
    }

    /** One row per person, sorted by name; see evc_groups() for 'group'. */
    function evc_compare(array $applicants, array $attendees): array
    {
        $index = ['id' => [], 'email' => [], 'phone' => [], 'name' => []];
        foreach ($attendees as $i => $p) {
            evc_index($index, $i, $p);
        }
        // "Only one person has this name" must hold among the applicants too.
        $applicantNames = ['id' => [], 'email' => [], 'phone' => [], 'name' => []];
        foreach ($applicants as $i => $p) {
            evc_index($applicantNames, $i, $p);
        }

        $evidence = [
            'id' => ['Participant record', false], 'email' => ['Email', false], 'phone' => ['Phone', false],
            'name' => ['Name only', true], 'email_only' => ['Email only, name differs', true],
        ];
        $pairs = $used = [];
        foreach ($evidence as $by => $_) {
            if ($by === 'name') {
                // Other attendance records of people found so far, before any guessing.
                foreach ($pairs as $a => [$at]) {
                    foreach (['id', 'email_strict', 'phone'] as $strong) {
                        while (($more = evc_find($applicants[$a], $attendees, $index, $strong, $used)) !== null) {
                            $used[$more] = $more;
                            $attendees[$at]['items'] = [...$attendees[$at]['items'], ...$attendees[$more]['items']];
                        }
                    }
                }
            }
            foreach ($applicants as $a => $p) {
                if (isset($pairs[$a]) || ($by === 'name' && evc_find($p, $applicants, $applicantNames, 'name') !== $a)) {
                    continue;
                }
                $at = evc_find($p, $attendees, $index, $by, $used);
                if ($at !== null) {
                    $pairs[$a] = [$at, $by];
                    $used[$at] = $at;
                }
            }
        }

        $rows = [];
        foreach ($applicants as $a => $p) {
            [$at, $by] = $pairs[$a] ?? [null, null];
            $rows[] = evc_row($p, $at === null ? null : $attendees[$at], $by === null ? ['', false] : $evidence[$by]);
        }
        foreach ($attendees as $i => $p) {
            if (!isset($used[$i])) {
                $rows[] = evc_row(null, $p, ['', false]);
            }
        }
        usort($rows, static fn(array $x, array $y): int => strcasecmp($x['name'], $y['name']));

        return $rows;
    }

    function evc_row(?array $applicant, ?array $attendee, array $match): array
    {
        $main = $applicant ?? $attendee;
        $registrations = $attendee['items'] ?? [];
        $attended = array_values(array_filter($registrations, static fn(array $r): bool => $r['attended']));
        $either = static fn(string $field): string => ($applicant[$field] ?? '') !== '' ? $applicant[$field] : ($attendee[$field] ?? '');
        $name = $main['names'][0] ?? '(no name)';
        $eventName = $applicant && $attendee ? ($attendee['names'][0] ?? '') : '';

        return [
            'group' => $applicant
                ? ($attended ? 'both' : ($registrations ? 'no_attendance' : 'not_registered'))
                : ($attended ? 'not_applied' : 'registered_only'),
            'name' => $name,
            'event_name' => evc_words($eventName) !== evc_words($name) ? $eventName : '',
            'gender' => ucfirst(strtolower($either('gender'))),
            'phone' => $either('phone'),
            'email' => $either('email'),
            'district' => $either('district'),
            'organisation' => $either('organisation'),
            'refugee' => $either('refugee'),
            'type' => $attendee['type'] ?? '',
            'applications' => $applicant['items'] ?? [],
            'registered_events' => array_values(array_unique(array_column($registrations, 'event_id'))),
            'attended_events' => array_values(array_unique(array_column($attended, 'event_id'))),
            'days_attended' => count(array_unique(array_map(static fn(array $r): string => $r['event_id'] . '|' . $r['day'], $attended))),
            'last_attended' => $attended ? max(array_column($attended, 'day')) : '',
            'match' => $match[0],
            'check' => $match[1],
        ];
    }

    /**
     * Event attendance of one opportunity's applicants, at the events of its
     * project and program, or at any event when it has neither.
     *
     * @return array{linked:bool,events:array<int,string>,applications:array<int,array>} events id => title;
     *         application id => a row of evc_compare()
     */
    function evc_application_attendance(mysqli $conn, array $opportunity): array
    {
        $events = [];
        foreach (['project' => 'project_id', 'program' => 'program_id'] as $kind => $column) {
            if ((int)($opportunity[$column] ?? 0) > 0) {
                $events += evc_events($conn, $kind . '-' . (int)$opportunity[$column]);
            }
        }
        $linked = $events !== [];
        $events = $events ?: evc_events($conn, '');

        $out = [];
        $rows = $events
            ? evc_compare(evc_applicants($conn, [(int)$opportunity['opportunity_id']]), evc_attendees($conn, array_keys($events)))
            : [];
        foreach ($rows as $row) {
            foreach ($row['applications'] as $application) {
                $out[$application['application_id']] = $row;
            }
        }

        return [
            'linked' => $linked,
            'events' => array_map(static fn(array $e): string => (string)$e['event_title'], $events),
            'applications' => $out,
        ];
    }

    /** Totals, plus the same comparison by event and by gender. */
    function evc_summary(array $rows, array $eventIds): array
    {
        $total = array_fill_keys(array_keys(evc_groups()), 0);
        $byEvent = array_fill_keys($eventIds, ['registered' => 0, 'attended' => 0, 'applied' => 0, 'not_applied' => 0]);
        $byGender = [];
        $check = 0;
        foreach ($rows as $r) {
            $total[$r['group']]++;
            $check += $r['check'] ? 1 : 0;
            $applied = $r['applications'] !== [];
            foreach ($r['registered_events'] as $id) {
                $byEvent[$id]['registered']++;
            }
            foreach ($r['attended_events'] as $id) {
                $byEvent[$id]['attended']++;
                $byEvent[$id][$applied ? 'applied' : 'not_applied']++;
            }
            $gender = in_array($r['gender'], ['Male', 'Female'], true) ? $r['gender'] : 'Other or not given';
            $byGender[$gender] ??= ['applicants' => 0, 'both' => 0, 'not_applied' => 0];
            $byGender[$gender]['applicants'] += $applied ? 1 : 0;
            $byGender[$gender]['both'] += $r['group'] === 'both' ? 1 : 0;
            $byGender[$gender]['not_applied'] += $r['group'] === 'not_applied' ? 1 : 0;
        }
        ksort($byGender);
        $applicants = $total['both'] + $total['no_attendance'] + $total['not_registered'];

        return [
            'applicants' => $applicants,
            'attended' => $total['both'] + $total['not_applied'],
            'rate' => evc_rate($total['both'], $applicants),
            'check' => $check,
            'groups' => $total,
            'events' => $byEvent,
            'genders' => $byGender,
        ];
    }

    function evc_rate(int $part, int $whole): string
    {
        return $whole > 0 ? round($part / $whole * 100, 1) . '%' : '-';
    }

    /** Export columns: heading => value of a row. */
    function evc_export_row(array $r, array $eventTitles, array $opportunityTitles): array
    {
        $titles = static fn(array $ids, array $names): string => implode('; ', array_map(static fn(int $id): string => $names[$id] ?? '#' . $id, $ids));

        return [
            'Name' => $r['name'],
            'Result' => evc_groups()[$r['group']][0],
            'Gender' => $r['gender'],
            'Refugee' => $r['refugee'],
            'Phone' => $r['phone'],
            'Email' => $r['email'],
            'District' => $r['district'],
            'Organisation / Startup' => $r['organisation'],
            'Applied to' => $titles(array_values(array_unique(array_column($r['applications'], 'opportunity_id'))), $opportunityTitles),
            'Application status' => implode('; ', array_unique(array_column($r['applications'], 'status'))),
            'Applied on' => implode('; ', array_unique(array_filter(array_column($r['applications'], 'submitted')))),
            'Events registered' => $titles($r['registered_events'], $eventTitles),
            'Events attended' => $titles($r['attended_events'], $eventTitles),
            'Days attended' => $r['days_attended'],
            'Last attended' => $r['last_attended'],
            'Attendee type' => $r['type'],
            'Matched by' => $r['match'] . ($r['check'] ? ' (please check)' : ''),
            'Name on attendance' => $r['event_name'],
        ];
    }
}
