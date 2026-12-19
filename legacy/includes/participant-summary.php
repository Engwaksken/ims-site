<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Participant summary: registrations per day / month, rates and pie charts
|--------------------------------------------------------------------------
| Used by participants.php (?view=summary, and ?export=summary&format=pdf|csv).
| Works on the beneficiaries rows the page already loaded with its filters.
| Charts are drawn by includes/event-summary.php (evs_*).
*/

require_once __DIR__ . '/event-summary.php';

if (!function_exists('pts_period')) {

    /** 'Y-m-d' (per day) or 'Y-m' (per month) a participant was registered, '' when unknown. */
    function pts_period(array $b, string $per = 'day'): string
    {
        $t = strtotime((string)(($b['registration_date'] ?? '') ?: ($b['created_at'] ?? '')));
        return $t ? date($per === 'month' ? 'Y-m' : 'Y-m-d', $t) : '';
    }

    function pts_period_label(string $period): string
    {
        return strlen($period) === 7 ? date('F Y', strtotime($period . '-01')) : date('D j M Y', strtotime($period));
    }

    /** Periods with at least one registration, oldest first. */
    function pts_periods(array $people, string $per = 'day'): array
    {
        $out = array_values(array_unique(array_filter(array_map(static fn($b) => pts_period($b, $per), $people))));
        sort($out);
        return $out;
    }

    /** Age in years from date_of_birth (or the age column), null when unknown. */
    function pts_age(array $b): ?int
    {
        $dob = (string)($b['date_of_birth'] ?? '');
        if ($dob !== '' && ($t = strtotime($dob)) && $t < time()) {
            return (int)(new DateTime(date('Y-m-d', $t)))->diff(new DateTime('today'))->y;
        }
        $age = (int)($b['age'] ?? 0);
        return $age > 0 ? $age : null;
    }

    function pts_age_group(?int $age): string
    {
        return match (true) {
            $age === null => 'Not given',
            $age < 18 => 'Under 18',
            $age <= 24 => '18-24',
            $age <= 35 => '25-35',
            $age <= 45 => '36-45',
            default => '46 and over',
        };
    }

    function pts_gender(array $b): string
    {
        $g = strtolower(trim((string)($b['gender'] ?? '')));
        return $g === 'female' ? 'Female' : ($g === 'male' ? 'Male' : ($g === '' ? 'Not stated' : 'Other / prefer not to say'));
    }

    /** beneficiary_id => 'attended' | 'registered' from event_registrations. */
    function pts_event_status(mysqli $conn): array
    {
        $out = [];
        try {
            $res = $conn->query("SELECT beneficiary_id, MAX(registration_status = 'Attended') AS attended
                FROM event_registrations WHERE beneficiary_id IS NOT NULL AND beneficiary_id > 0
                  AND registration_status <> 'Cancelled' GROUP BY beneficiary_id");
            while ($res && ($r = $res->fetch_assoc())) {
                $out[(int)$r['beneficiary_id']] = (int)$r['attended'] === 1 ? 'attended' : 'registered';
            }
        } catch (Throwable $e) {
            error_log('participant-summary: events: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * Figures for a set of participants. $applied = beneficiary_id => true for
     * those who sent an application; $events = pts_event_status().
     */
    function pts_figures(array $people, array $applied, array $events): array
    {
        $f = ['total' => count($people), 'female' => 0, 'male' => 0, 'pwd' => 0, 'youth' => 0, 'applied' => 0, 'attended' => 0, 'ages' => []];
        foreach ($people as $b) {
            $id = (int)($b['beneficiary_id'] ?? 0);
            $g = pts_gender($b);
            $f['female'] += $g === 'Female' ? 1 : 0;
            $f['male'] += $g === 'Male' ? 1 : 0;
            $f['pwd'] += !empty($b['is_pwd']) ? 1 : 0;
            $age = pts_age($b);
            if ($age !== null) {
                $f['ages'][] = $age;
                $f['youth'] += $age >= 18 && $age <= 35 ? 1 : 0;
            }
            $f['applied'] += isset($applied[$id]) ? 1 : 0;
            $f['attended'] += ($events[$id] ?? '') === 'attended' ? 1 : 0;
        }
        $f['female_pct'] = evs_pct($f['female'], $f['total']);
        $f['pwd_pct'] = evs_pct($f['pwd'], $f['total']);
        $f['youth_pct'] = evs_pct($f['youth'], $f['total']);
        $f['attended_pct'] = evs_pct($f['attended'], $f['total']);
        $f['avg_age'] = $f['ages'] ? round(array_sum($f['ages']) / count($f['ages']), 1) : null;
        unset($f['ages']);
        return $f;
    }

    /** period => pts_figures() for each period. */
    function pts_period_rows(array $people, array $periods, string $per, array $applied, array $events): array
    {
        $rows = [];
        foreach ($periods as $p) {
            $rows[$p] = pts_figures(array_filter($people, static fn($b) => pts_period($b, $per) === $p), $applied, $events);
        }
        return $rows;
    }

    /** Pie charts (evs_charts() shape). */
    function pts_charts(array $people, array $applied, array $events): array
    {
        $n = count($people);
        $note = 'Participants';
        $gender = ['Female' => 0, 'Male' => 0, 'Other / prefer not to say' => 0, 'Not stated' => 0];
        $pwd = ['No disability' => 0, 'With a disability' => 0];
        $ages = ['Under 18' => 0, '18-24' => 0, '25-35' => 0, '36-45' => 0, '46 and over' => 0, 'Not given' => 0];
        $district = [];
        $education = [];
        $source = ['Applied through an opportunity' => 0, 'Registered directly' => 0];
        $attend = ['Attended an event' => 0, 'Registered, did not attend' => 0, 'No event registration' => 0];
        foreach ($people as $b) {
            $id = (int)($b['beneficiary_id'] ?? 0);
            $gender[pts_gender($b)]++;
            $pwd[!empty($b['is_pwd']) ? 'With a disability' : 'No disability']++;
            $ages[pts_age_group(pts_age($b))]++;
            $d = trim((string)($b['district'] ?? '')) ?: 'Not given';
            $district[$d] = ($district[$d] ?? 0) + 1;
            $e = trim((string)($b['education_level'] ?? '')) ?: 'Not given';
            $education[$e] = ($education[$e] ?? 0) + 1;
            $source[isset($applied[$id]) ? 'Applied through an opportunity' : 'Registered directly']++;
            $ev = $events[$id] ?? '';
            $attend[$ev === 'attended' ? 'Attended an event' : ($ev === 'registered' ? 'Registered, did not attend' : 'No event registration')]++;
        }
        $nonZero = static fn(array $c, array $keys): array => array_filter($c, static fn($v, $k) => $v > 0 || !in_array($k, $keys, true), ARRAY_FILTER_USE_BOTH);
        $gender = $nonZero($gender, ['Other / prefer not to say', 'Not stated']);
        $ages = $nonZero($ages, array_keys($ages));
        return [
            'Gender' => ['slices' => evs_slices($gender), 'total' => $n, 'note' => $note],
            'Age group' => ['slices' => evs_slices($ages ?: ['Not given' => 0]), 'total' => $n, 'note' => $note],
            'Disability' => ['slices' => evs_slices($pwd), 'total' => $n, 'note' => $note],
            'District' => ['slices' => evs_slices(evs_top($district, 5)), 'total' => $n, 'note' => $note . ', top 5'],
            'Education level' => ['slices' => evs_slices(evs_top($education, 5)), 'total' => $n, 'note' => $note],
            'How they joined' => ['slices' => evs_slices($source), 'total' => $n, 'note' => $note],
            'Event attendance' => ['slices' => evs_slices($attend), 'total' => $n, 'note' => $note],
        ];
    }
}
