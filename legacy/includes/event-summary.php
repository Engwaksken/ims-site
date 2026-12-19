<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Event summary: per-day figures, attendance percentage and pie charts
|--------------------------------------------------------------------------
| Used by event-report.php (Summary tab, Summary PDF, and the summary block
| of the report PDF). Pie charts are plain SVG built here, so the same chart
| shows on the page and inside Dompdf PDFs (as a data-URI image), with no
| JavaScript library. Every chart has a legend with counts and percentages,
| so no reading depends on colour alone.
*/

if (!function_exists('evs_colors')) {

    /** Categorical slots in fixed order (validated palette, light surface). */
    function evs_colors(): array
    {
        return ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#6a4ce2', '#ec4647'];
    }

    /**
     * Pie chart as an SVG string. $slices = [['label' => .., 'count' => .., 'color' => ..], ...].
     * Slices are polygons (no arc commands, which Dompdf's SVG renderer handles poorly),
     * separated by a 2px white gap. $title gives each slice a hover tooltip on the page.
     */
    function evs_pie_svg(array $slices, int $size = 170, bool $tooltips = true): string
    {
        $total = array_sum(array_map(static fn($s) => (int)$s['count'], $slices));
        $c = $size / 2;
        $r = $c - 3;
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size . '" viewBox="0 0 ' . $size . ' ' . $size . '" role="img">';
        if ($total <= 0) {
            return $svg . '<circle cx="' . $c . '" cy="' . $c . '" r="' . $r . '" fill="#efefef"/></svg>';
        }
        $esc = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $angle = -M_PI / 2; // start at 12 o'clock
        foreach ($slices as $s) {
            $count = (int)$s['count'];
            if ($count <= 0) {
                continue;
            }
            $tip = $tooltips ? '<title>' . $esc($s['label'] . ': ' . $count . ' (' . evs_pct($count, $total) . '%)') . '</title>' : '';
            if ($count === $total) {
                $svg .= '<circle cx="' . $c . '" cy="' . $c . '" r="' . $r . '" fill="' . $esc($s['color']) . '">' . $tip . '</circle>';
                break;
            }
            $sweep = 2 * M_PI * $count / $total;
            $steps = max(2, (int)ceil($sweep / (M_PI / 60)));
            $points = [round($c, 2) . ',' . round($c, 2)];
            for ($i = 0; $i <= $steps; $i++) {
                $a = $angle + $sweep * $i / $steps;
                $points[] = round($c + $r * cos($a), 2) . ',' . round($c + $r * sin($a), 2);
            }
            $svg .= '<polygon points="' . implode(' ', $points) . '" fill="' . $esc($s['color']) . '" stroke="#ffffff" stroke-width="2" stroke-linejoin="round">' . $tip . '</polygon>';
            $angle += $sweep;
        }
        return $svg . '</svg>';
    }

    /** SVG as a data URI, for <img> in Dompdf. */
    function evs_svg_uri(string $svg): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    function evs_pct(int $part, int $whole): float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : 0.0;
    }

    /** Give slices their colours in fixed order (by position in the chart definition). */
    function evs_slices(array $counts): array
    {
        $colors = evs_colors();
        $out = [];
        $i = 0;
        foreach ($counts as $label => $count) {
            $out[] = ['label' => (string)$label, 'count' => (int)$count, 'color' => $colors[$i % count($colors)]];
            $i++;
        }
        return $out;
    }

    /**
     * The charts for a set of registrations (cancelled ones are ignored).
     * 'Attendance' counts everyone registered; the others count the people
     * in $base: 'attended' (default) or 'registered'.
     * Returns [title => ['slices' => [...], 'total' => n, 'note' => '']].
     */
    function evs_charts(array $regs, callable $genderOf, string $base = 'attended'): array
    {
        $registered = array_values(array_filter($regs, static fn($r) => ($r['registration_status'] ?? '') !== 'Cancelled'));
        $people = $base === 'registered'
            ? $registered
            : array_values(array_filter($registered, static fn($r) => ($r['registration_status'] ?? '') === 'Attended'));

        $outcome = ['Attended' => 0, 'No show' => 0, 'Awaiting outcome' => 0];
        foreach ($registered as $r) {
            $s = (string)($r['registration_status'] ?? '');
            $outcome[$s === 'Attended' ? 'Attended' : ($s === 'No Show' ? 'No show' : 'Awaiting outcome')]++;
        }
        $gender = ['Female' => 0, 'Male' => 0, 'Other / not stated' => 0];
        $pwd = ['No disability' => 0, 'With a disability' => 0];
        $refugee = ['Not a refugee' => 0, 'Refugee' => 0, 'Not asked' => 0];
        $type = ['Participant' => 0, 'Member' => 0, 'Guest / other' => 0];
        foreach ($people as $r) {
            $g = strtolower(trim((string)$genderOf($r)));
            $gender[$g === 'female' ? 'Female' : ($g === 'male' ? 'Male' : 'Other / not stated')]++;
            $pwd[!empty($r['is_pwd']) ? 'With a disability' : 'No disability']++;
            $refugee[!isset($r['is_refugee']) ? 'Not asked' : ((int)$r['is_refugee'] === 1 ? 'Refugee' : 'Not a refugee')]++;
            $type[!empty($r['beneficiary_id']) ? 'Participant' : (!empty($r['member_id']) ? 'Member' : 'Guest / other')]++;
        }
        // Leave out empty trailing categories that were never asked about.
        if ($refugee['Not asked'] === 0) {
            unset($refugee['Not asked']);
        }
        if ($gender['Other / not stated'] === 0) {
            unset($gender['Other / not stated']);
        }
        $who = $base === 'registered' ? 'registered' : 'attended';
        $n = count($people);
        return [
            'Attendance' => ['slices' => evs_slices($outcome), 'total' => count($registered), 'note' => 'Everyone registered'],
            'Gender' => ['slices' => evs_slices($gender), 'total' => $n, 'note' => 'People who ' . $who],
            'Disability' => ['slices' => evs_slices($pwd), 'total' => $n, 'note' => 'People who ' . $who],
            'Refugee status' => ['slices' => evs_slices($refugee), 'total' => $n, 'note' => 'People who ' . $who],
            'Attendee type' => ['slices' => evs_slices($type), 'total' => $n, 'note' => 'People who ' . $who],
        ];
    }

    /** Per-day summary rows: day => figures (attended breakdowns count attendees). */
    function evs_day_rows(array $regs, array $days, callable $genderOf): array
    {
        $rows = [];
        foreach ($days as $day) {
            $set = array_filter($regs, static fn($r) => substr((string)($r['attendance_date'] ?? ''), 0, 10) === $day
                && ($r['registration_status'] ?? '') !== 'Cancelled');
            $row = ['registered' => count($set), 'attended' => 0, 'no_show' => 0, 'female' => 0, 'male' => 0, 'pwd' => 0, 'refugee' => 0];
            foreach ($set as $r) {
                $status = (string)($r['registration_status'] ?? '');
                if ($status === 'No Show') {
                    $row['no_show']++;
                }
                if ($status !== 'Attended') {
                    continue;
                }
                $row['attended']++;
                $g = strtolower(trim((string)$genderOf($r)));
                $row['female'] += $g === 'female' ? 1 : 0;
                $row['male'] += $g === 'male' ? 1 : 0;
                $row['pwd'] += !empty($r['is_pwd']) ? 1 : 0;
                $row['refugee'] += !empty($r['is_refugee']) ? 1 : 0;
            }
            $row['rate'] = evs_pct($row['attended'], $row['registered']);
            $rows[$day] = $row;
        }
        return $rows;
    }

    /** Totals of evs_day_rows(). */
    function evs_day_totals(array $dayRows): array
    {
        $t = ['registered' => 0, 'attended' => 0, 'no_show' => 0, 'female' => 0, 'male' => 0, 'pwd' => 0, 'refugee' => 0];
        foreach ($dayRows as $row) {
            foreach ($t as $k => $_) {
                $t[$k] += $row[$k];
            }
        }
        $t['rate'] = evs_pct($t['attended'], $t['registered']);
        return $t;
    }

    /** Legend table: swatch, label, count, percentage. */
    function evs_legend_html(array $slices, int $total, string $class = 'evs-legend'): string
    {
        $esc = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $rows = '';
        foreach ($slices as $s) {
            $rows .= '<tr><td class="sw"><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:' . $esc($s['color']) . '"></span></td>'
                . '<td>' . $esc($s['label']) . '</td><td class="n">' . (int)$s['count'] . '</td><td class="n">' . evs_pct((int)$s['count'], $total) . '%</td></tr>';
        }
        return '<table class="' . $esc($class) . '">' . $rows . '</table>';
    }
}
