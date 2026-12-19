<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Application summary: per-day submissions, rates and pie charts
|--------------------------------------------------------------------------
| Used by manage-applications.php (Summary tab, Summary PDF / CSV, and the
| charts in the applications PDF). Works on the application rows the page
| already loaded, each with 'profile' (apx_profile: gender, pwd, refugee,
| place, stage, sector) and 'attendance_key' (yes / registered / no).
| Drafts are counted apart: "received" means sent applications.
| Charts are drawn by includes/event-summary.php (evs_*).
*/

require_once __DIR__ . '/event-summary.php';

if (!function_exists('aps_is_draft')) {

    function aps_is_draft(array $a): bool
    {
        return strcasecmp(trim((string)($a['status'] ?? '')), 'Draft') === 0;
    }

    /** Free-text gender answer => Female / Male / Mixed team / Not stated. */
    function aps_gender(string $value): string
    {
        $v = strtolower($value);
        $female = (bool)preg_match('/\b(f|female|woman|women|girl)\b/', $v);
        $male = (bool)preg_match('/\b(m|male|man|men|boy)\b/', $v);
        return $female && $male ? 'Mixed team' : ($female ? 'Female' : ($male ? 'Male' : 'Not stated'));
    }

    /** apx Yes / No / "Yes (2)" / free text => Yes / No / Not stated. */
    function aps_yes_no(string $value): string
    {
        $v = trim($value);
        if ($v === '') {
            return 'Not stated';
        }
        if (stripos($v, 'yes') === 0) {
            return 'Yes';
        }
        return stripos($v, 'no') === 0 ? 'No' : 'Not stated';
    }

    /** Day (Y-m-d) an application was sent, '' when unknown. */
    function aps_day(array $a): string
    {
        $t = strtotime((string)($a['submitted_at'] ?? ''));
        return $t ? date('Y-m-d', $t) : '';
    }

    /** Sent applications, optionally of one day. */
    function aps_sent(array $apps, string $day = ''): array
    {
        return array_values(array_filter($apps, static fn($a) => !aps_is_draft($a) && ($day === '' || aps_day($a) === $day)));
    }

    /** Days with at least one sent application, oldest first. */
    function aps_days(array $apps): array
    {
        $days = array_values(array_unique(array_filter(array_map('aps_day', aps_sent($apps)))));
        sort($days);
        return $days;
    }

    /** Figures for a set of sent applications. */
    function aps_figures(array $sent): array
    {
        $f = ['received' => count($sent), 'female' => 0, 'male' => 0, 'pwd' => 0, 'refugee' => 0, 'attended' => 0,
              'shortlisted' => 0, 'accepted' => 0, 'rejected' => 0, 'pending' => 0];
        foreach ($sent as $a) {
            $p = $a['profile'] ?? [];
            $g = aps_gender((string)($p['gender'] ?? ''));
            $f['female'] += $g === 'Female' ? 1 : 0;
            $f['male'] += $g === 'Male' ? 1 : 0;
            $f['pwd'] += aps_yes_no((string)($p['pwd'] ?? '')) === 'Yes' ? 1 : 0;
            $f['refugee'] += aps_yes_no((string)($p['refugee'] ?? '')) === 'Yes' ? 1 : 0;
            $f['attended'] += ($a['attendance_key'] ?? '') === 'yes' ? 1 : 0;
            $st = strtolower(trim((string)($a['status'] ?? '')));
            if ($st === 'shortlisted') {
                $f['shortlisted']++;
            } elseif ($st === 'accepted' || $st === 'approved') {
                $f['accepted']++;
            } elseif ($st === 'rejected') {
                $f['rejected']++;
            } elseif (in_array($st, ['submitted', 'under review', 'waitlisted'], true)) {
                $f['pending']++;
            }
        }
        $f['female_pct'] = evs_pct($f['female'], $f['received']);
        $f['attended_pct'] = evs_pct($f['attended'], $f['received']);
        $f['accepted_pct'] = evs_pct($f['accepted'], $f['received']);
        return $f;
    }

    /** day => aps_figures() for each day. */
    function aps_day_rows(array $apps, array $days): array
    {
        $rows = [];
        foreach ($days as $day) {
            $rows[$day] = aps_figures(aps_sent($apps, $day));
        }
        return $rows;
    }

    /** Pie charts for a set of sent applications (evs_charts() shape). */
    function aps_charts(array $sent, bool $withAttendance = true): array
    {
        $n = count($sent);
        $note = 'Applications received';
        $status = [];
        $gender = ['Female' => 0, 'Male' => 0, 'Mixed team' => 0, 'Not stated' => 0];
        $pwd = ['No' => 0, 'Yes' => 0, 'Not stated' => 0];
        $refugee = ['No' => 0, 'Yes' => 0, 'Not stated' => 0];
        $place = [];
        $stage = [];
        $attend = ['Attended an event' => 0, 'Registered, did not attend' => 0, 'Never registered' => 0];
        foreach ($sent as $a) {
            $p = $a['profile'] ?? [];
            $st = trim((string)($a['status'] ?? '')) ?: 'Submitted';
            $status[$st] = ($status[$st] ?? 0) + 1;
            $gender[aps_gender((string)($p['gender'] ?? ''))]++;
            $pwd[aps_yes_no((string)($p['pwd'] ?? ''))]++;
            $refugee[aps_yes_no((string)($p['refugee'] ?? ''))]++;
            $pl = trim((string)($p['place'] ?? '')) ?: 'Not given';
            $place[$pl] = ($place[$pl] ?? 0) + 1;
            $sg = trim((string)($p['stage'] ?? '')) ?: 'Not given';
            $stage[$sg] = ($stage[$sg] ?? 0) + 1;
            $key = (string)($a['attendance_key'] ?? 'no');
            $attend[$key === 'yes' ? 'Attended an event' : ($key === 'registered' ? 'Registered, did not attend' : 'Never registered')]++;
        }
        // Status in workflow order, then anything else.
        $order = ['Submitted', 'Under Review', 'Shortlisted', 'Waitlisted', 'Accepted', 'Approved', 'Rejected', 'Withdrawn'];
        uksort($status, static function ($x, $y) use ($order) {
            $ix = array_search($x, $order, true);
            $iy = array_search($y, $order, true);
            return ($ix === false ? 99 : $ix) <=> ($iy === false ? 99 : $iy) ?: strcmp($x, $y);
        });
        $drop = static fn(array $c, string $k): array => ($c[$k] ?? 1) === 0 ? array_diff_key($c, [$k => 0]) : $c;
        $gender = $drop($drop($gender, 'Mixed team'), 'Not stated');
        $pwd = $drop($pwd, 'Not stated');
        $refugee = $drop($refugee, 'Not stated');

        $charts = [
            'Status' => ['slices' => evs_slices(evs_top($status, 7)), 'total' => $n, 'note' => $note],
            'Gender' => ['slices' => evs_slices($gender), 'total' => $n, 'note' => $note],
            'Disability' => ['slices' => evs_slices(['No disability' => $pwd['No'], 'With a disability' => $pwd['Yes']] + (isset($pwd['Not stated']) ? ['Not stated' => $pwd['Not stated']] : [])), 'total' => $n, 'note' => $note],
            'Refugee status' => ['slices' => evs_slices(['Not a refugee' => $refugee['No'], 'Refugee' => $refugee['Yes']] + (isset($refugee['Not stated']) ? ['Not stated' => $refugee['Not stated']] : [])), 'total' => $n, 'note' => $note],
            'District / location' => ['slices' => evs_slices(evs_top($place, 5)), 'total' => $n, 'note' => $note . ', top 5'],
            'Business stage' => ['slices' => evs_slices(evs_top($stage, 5)), 'total' => $n, 'note' => $note],
        ];
        if ($withAttendance) {
            $charts['Event attendance'] = ['slices' => evs_slices($attend), 'total' => $n, 'note' => $note];
        }
        return $charts;
    }
}
