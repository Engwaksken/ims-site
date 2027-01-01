<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Staff attendance: summary and graphs (Summary tab of staff-attendance.php)
|--------------------------------------------------------------------------
| Every figure comes from att_compute(), the same source as the staff list.
| The graphs are plain SVG made here, so they also show in the PDF. Attended is
| always blue, to check amber, not attended red; each graph has labels or a
| legend with numbers, so nothing depends on colour alone.
*/

require_once __DIR__ . '/staff-attendance.php';
require_once __DIR__ . '/event-summary.php'; // evs_pie_svg and the chart cards

const ATS_ATTENDED = '#2a78d6';
const ATS_CHECK = '#eda100';
const ATS_MISSED = '#e34948';
const ATS_NONE = '#a3a7ad';

/**
 * @param int[]|null $scope user ids this person may see; null means everybody
 * @return array{people:array,totals:array,states:array,days:array,departments:array,weekdays:array,trend:array,long:array<string,int>,all_departments:array,no_number:int}
 */
function ats_summary(mysqli $conn, ?array $scope, array $period, string $department = ''): array
{
    $staff = att_staff($conn, $scope);
    $names = array_values(array_unique(array_filter(array_column($staff, 'department'))));
    sort($names);
    if ($department !== '') {
        $staff = array_filter($staff, static fn(array $s): bool => $s['department'] === $department);
    }
    $people = att_live($conn, $period, $staff);
    $zero = ['staff' => 0, 'eligible' => 0, 'credited' => 0, 'unresolved' => 0, 'missed' => 0, 'late' => 0, 'minutes' => 0, 'over' => 0, 'leave' => 0];
    $out = ['people' => $people, 'totals' => $zero, 'states' => ['Meets target' => 0, 'Below target' => 0, 'Provisional' => 0, 'N/A' => 0], 'days' => [], 'departments' => [],
        'weekdays' => array_fill(1, 7, ['in' => 0, 'late' => 0]), 'trend' => [], 'long' => [], 'all_departments' => $names, 'no_number' => count(array_diff_key($people, att_clocked($conn)))];
    foreach ($people as $id => $p) {
        $t = $p['total'];
        $name = $staff[$id]['department'] ?: 'No department';
        $out['departments'][$name] ??= $zero;
        foreach (['staff' => 1, 'eligible' => $t['eligible'], 'credited' => $t['credited'], 'unresolved' => $t['unresolved'], 'missed' => $t['absent'] + $t['short'], 'late' => $t['late'], 'minutes' => $t['minutes'], 'over' => $t['over'], 'leave' => $t['leave']] as $k => $n) {
            $out['totals'][$k] += $n;
            $out['departments'][$name][$k] += $n;
        }
        $out['states'][$t['state']]++;
        if ($t['long'] > 0) {
            $out['long'][isset($out['long'][$staff[$id]['name']]) ? $staff[$id]['name'] . " ($id)" : $staff[$id]['name']] = $t['long'];
        }
        foreach ($p['days'] as $date => $d) {
            $part = ['credited' => 'attended', 'unresolved' => 'check', 'absent' => 'missed', 'short' => 'missed'][$d['state']] ?? null;
            if ($part) {
                $out['days'][$date] ??= ['attended' => 0, 'check' => 0, 'missed' => 0];
                $out['days'][$date][$part]++;
            }
            $n = (int)date('N', (int)strtotime($date));
            $out['weekdays'][$n]['in'] += $d['in'] ? 1 : 0;
            $out['weekdays'][$n]['late'] += $d['late'] ? 1 : 0;
        }
    }
    arsort($out['long']);
    ksort($out['days']);
    ksort($out['departments']);
    $out['trend'] = ats_trend($conn, $staff, $period);
    return $out;
}

/** The last 8 weeks or 6 months up to this period. 'percent' is null where there are no clock records. */
function ats_trend(mysqli $conn, array $staff, array $period): array
{
    $parts = [$period];
    for ($i = $period['type'] === 'month' ? 5 : 7; $i > 0; $i--) {
        array_unshift($parts, att_period($conn, $period['type'], date('Y-m-d', (int)strtotime($parts[0]['start'] . ' -1 day'))));
    }
    $all = att_compute($conn, $staff, $parts[0]['start'], $period['end']);
    $trend = [];
    foreach ($parts as $p) {
        $n = ['credited' => 0, 'eligible' => 0, 'unresolved' => 0];
        $seen = false;
        foreach (array_intersect_key($all, att_still_listed($staff, $p['start'])) as $person) {
            foreach ($person['days'] as $date => $d) {
                if ($date < $p['start'] || $date > $p['end']) {
                    continue;
                }
                $seen = $seen || $d['in'] || $d['out'];
                if (in_array($d['state'], ['credited', 'short', 'absent', 'unresolved'], true)) {
                    $n['eligible']++;
                    $n['credited'] += $d['state'] === 'credited' ? 1 : 0;
                    $n['unresolved'] += $d['state'] === 'unresolved' ? 1 : 0;
                }
            }
        }
        $trend[] = $n + ['label' => $p['label'], 'short' => date($period['type'] === 'month' ? 'M Y' : 'j M', (int)strtotime($p['start'])),
            'percent' => $seen && $n['eligible'] > 0 ? (float)att_percent($n['credited'], $n['eligible']) : null];
    }
    return $trend;
}

/** The two pie charts, in the shape evs_charts_html() and evs_pdf_charts() take. */
function ats_pies(array $s): array
{
    $slice = static fn(string $label, int $count, string $color): array => ['label' => $label, 'count' => $count, 'color' => $color];
    return [
        'Working days' => ['slices' => [$slice('Attended', $s['totals']['credited'], ATS_ATTENDED), $slice('To be checked', $s['totals']['unresolved'], ATS_CHECK), $slice('Absent or too short', $s['totals']['missed'], ATS_MISSED)], 'total' => $s['totals']['eligible'], 'note' => 'Days that count, without leave, travel and holidays'],
        'Staff' => ['slices' => [$slice('Meets target', $s['states']['Meets target'], ATS_ATTENDED), $slice('Not final yet', $s['states']['Provisional'], ATS_CHECK), $slice('Below target', $s['states']['Below target'], ATS_MISSED), $slice('No days that count', $s['states']['N/A'], ATS_NONE)], 'total' => $s['totals']['staff'], 'note' => 'People by result'],
    ];
}

/** Opening of an SVG graph with its horizontal lines. $ticks: value => label. */
function ats_frame(string $label, array $ticks, float $max, int $w, int $h): string
{
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . hr_h($label) . '" font-family="DejaVu Sans, Segoe UI, Arial, sans-serif" font-size="13">';
    foreach ($ticks as $v => $text) {
        $y = ats_y((float)$v, $max, $h);
        $svg .= '<line x1="44" y1="' . $y . '" x2="' . ($w - 12) . '" y2="' . $y . '" stroke="' . ((float)$v === 0.0 ? '#9ca3af' : '#e5e7eb') . '" stroke-width="1"/><text x="38" y="' . ($y + 4) . '" text-anchor="end" fill="#6b7280">' . hr_h((string)$text) . '</text>';
    }
    return $svg;
}

function ats_y(float $v, float $max, int $h): float
{
    return round(18 + ($h - 52) * (1 - $v / $max), 1);
}

/** Attendance per week or month as a line, with the target. An open circle: days are still to be checked. */
function ats_trend_svg(array $trend, int $target, int $w = 480, int $h = 230): string
{
    $svg = ats_frame('Attendance over time', [0 => '0%', 25 => '25%', 50 => '50%', 75 => '75%', 100 => '100%'], 100, $w, $h);
    $ty = ats_y((float)$target, 100, $h);
    $svg .= '<line x1="44" y1="' . $ty . '" x2="' . ($w - 12) . '" y2="' . $ty . '" stroke="#374151" stroke-width="1" stroke-dasharray="5 4"/><line x1="44" y1="6" x2="66" y2="6" stroke="#374151" stroke-width="1" stroke-dasharray="5 4"/><text x="72" y="10" fill="#374151">Target ' . $target . '%</text>';
    $step = ($w - 110) / max(1, count($trend) - 1);
    $at = [];
    foreach ($trend as $i => $t) {
        $x = round(74 + $i * $step, 1);
        $svg .= '<text x="' . $x . '" y="' . ($h - 12) . '" text-anchor="middle" fill="#6b7280">' . hr_h($t['short']) . '</text>';
        $at[$i] = $t['percent'] === null ? null : [$x, ats_y($t['percent'], 100, $h)];
    }
    foreach ($at as $i => $p) {
        if ($p && !empty($at[$i + 1])) {
            $svg .= '<line x1="' . $p[0] . '" y1="' . $p[1] . '" x2="' . $at[$i + 1][0] . '" y2="' . $at[$i + 1][1] . '" stroke="' . ATS_ATTENDED . '" stroke-width="2"/>';
        }
    }
    $last = array_key_last(array_filter($at)) ?? -1;
    foreach (array_filter($at) as $i => [$x, $y]) {
        $t = $trend[$i];
        $tip = $t['label'] . ': ' . $t['percent'] . '%, ' . $t['credited'] . ' of ' . $t['eligible'] . ' days' . ($t['unresolved'] ? ', ' . $t['unresolved'] . ' still to check' : '');
        $svg .= '<g><circle cx="' . $x . '" cy="' . $y . '" r="16" fill="#ffffff" fill-opacity="0"/><circle cx="' . $x . '" cy="' . $y . '" r="5" fill="' . ($t['unresolved'] ? '#ffffff' : ATS_ATTENDED) . '" stroke="' . ($t['unresolved'] ? ATS_ATTENDED : '#ffffff') . '" stroke-width="2"/><title>' . hr_h($tip) . '</title></g>';
        if ($i === $last) {
            $svg .= '<text x="' . $x . '" y="' . ($y < 40 ? $y + 22 : $y - 12) . '" text-anchor="middle" font-weight="bold" fill="#1e2530">' . $t['percent'] . '%</text>';
        }
    }
    return $svg . '</svg>';
}

/** One column per day: attended, to check, absent or too short. */
function ats_days_svg(array $days, int $w = 480, int $h = 230): string
{
    $top = max([1, ...array_map('array_sum', $days)]);
    $unit = (int)(10 ** floor(log10(max(1, $top / 4))));
    $step = $unit;
    foreach ([1, 2, 5, 10] as $f) {
        if ($unit * $f * 5 >= $top) {
            $step = $unit * $f;
            break;
        }
    }
    $max = $step * (int)ceil($top / $step);
    $ticks = range(0, $max, $step);
    $svg = ats_frame('Staff per day', array_combine($ticks, $ticks), (float)$max, $w, $h);
    $slot = ($w - 62) / max(1, count($days));
    $bar = min(24.0, $slot * 0.7);
    $every = (int)ceil(count($days) * 52 / ($w - 62));
    $i = 0;
    foreach ($days as $date => $d) {
        $x = round(50 + $slot * $i + ($slot - $bar) / 2, 1);
        $when = date('D j M', (int)strtotime((string)$date));
        $svg .= '<g><title>' . hr_h("$when: {$d['attended']} attended, {$d['check']} to check, {$d['missed']} absent or too short") . '</title><rect x="' . round(50 + $slot * $i, 1) . '" y="18" width="' . round($slot, 1) . '" height="' . ($h - 52) . '" fill="#ffffff" fill-opacity="0"/>';
        $sum = 0;
        foreach (['attended' => ATS_ATTENDED, 'check' => ATS_CHECK, 'missed' => ATS_MISSED] as $k => $color) {
            if ($d[$k] > 0) {
                $y2 = ats_y((float)$sum, (float)$max, $h);
                $sum += $d[$k];
                $y1 = ats_y((float)$sum, (float)$max, $h);
                $svg .= '<rect x="' . $x . '" y="' . $y1 . '" width="' . round($bar, 1) . '" height="' . max(1, round($y2 - $y1 - 2, 1)) . '" fill="' . $color . '"/>';
            }
        }
        $svg .= '</g>';
        if ($i % $every === 0) {
            $svg .= '<text x="' . round($x + $bar / 2, 1) . '" y="' . ($h - 12) . '" text-anchor="middle" fill="#6b7280">' . date(count($days) > 7 ? 'j M' : 'D j', (int)strtotime((string)$date)) . '</text>';
        }
        $i++;
    }
    return $svg . '</svg>';
}

/** Horizontal bars in plain HTML, so names stay readable on a phone. $rows: [name, value 0-100, text at the end]. $mark: the target. */
function ats_bars(array $rows, ?int $mark = null): string
{
    $html = '<div class="ats-bars">';
    foreach ($rows as [$name, $value, $text]) {
        $html .= '<div class="ats-row"><span>' . hr_h($name) . '</span><span class="ats-track" title="' . hr_h("$name: $text") . '"><i style="width:' . max(0, min(100, $value)) . '%"></i>' . ($mark !== null ? '<b style="left:' . $mark . '%"></b>' : '') . '</span><strong>' . hr_h($text) . '</strong></div>';
    }
    return $html . '</div>';
}

/** Legend of the daily graph. */
function ats_legend(): string
{
    $html = '';
    foreach (['Attended' => ATS_ATTENDED, 'To be checked' => ATS_CHECK, 'Absent or too short' => ATS_MISSED] as $label => $color) {
        $html .= '<span><span style="display:inline-block;width:10px;height:10px;background:' . $color . '"></span> ' . $label . '</span> &nbsp; ';
    }
    return '<div class="ats-legend">' . $html . '</div>';
}

/** The department table, also used for the files. @return array{0:list<string>,1:list<list<mixed>>} */
function ats_table(array $s): array
{
    $row = static fn(string $name, array $d): array => [$name, $d['staff'], $d['eligible'], $d['credited'], $d['unresolved'], $d['missed'], $d['late'], round($d['minutes'] / 60, 2), round($d['over'] / 60, 2), $d['leave'], att_percent($d['credited'], $d['eligible'])];
    $rows = array_map($row, array_map('strval', array_keys($s['departments'])), $s['departments']);
    return [['Department', 'Staff', 'Days that count', 'Attended', 'To be checked', 'Absent or too short', 'Late arrivals', 'Hours', 'Extra hours', 'Days on leave', 'Attendance %'], [...$rows, $row('All', $s['totals'])]];
}

/** The graphs for the PDF. */
function ats_pdf_intro(array $s, int $target): string
{
    $img = static fn(string $title, string $svg): string => '<td class="chart"><div class="ct">' . hr_h($title) . '</div><img src="' . evs_svg_uri($svg) . '" width="350" height="168" alt=""></td>';
    return '<style>' . evs_pdf_chart_css() . '.ats-legend{text-align:center;margin:2px 0 8px}</style>' . evs_pdf_charts(ats_pies($s), 2)
        . '<table class="charts"><tr>' . $img('Attendance over time', ats_trend_svg($s['trend'], $target, 580, 278)) . $img('Staff per day', ats_days_svg($s['days'], 580, 278)) . '</tr></table>' . ats_legend();
}
