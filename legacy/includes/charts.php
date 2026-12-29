<?php
declare(strict_types=1);

/*
| Small charts drawn on the server, so a page and its PDF show the same ones.
| Pies and columns are SVG; bars are a table, so long names wrap. Every chart
| also writes its figures as text: colour is never the only sign.
| With nothing to show, a chart is an empty string.
| With $pdf the SVG goes in as an image, which is what Dompdf reads.
| A slice, bar or month with a link opens the list behind its figure.
*/

const CH_BLUE = '#2a78d6';
const CH_ORANGE = '#ea580c';
const CH_GOOD = '#15803d';
const CH_WARN = '#d98a00';
const CH_BAD = '#dc2626';
const CH_GREY = '#9ca3af';

function ch_h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ch_link(string $html, string $url, bool $again = false): string
{
    return $url === '' ? $html : '<a class="ch-link" href="' . ch_h($url) . '"' . ($again ? ' tabindex="-1"' : '') . '>' . $html . '</a>';
}

function ch_svg(int $w, int $h, string $body, string $label, bool $pdf, float $pdfWidth = 0): string
{
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . "$w $h" . '" width="' . $w . '" height="' . $h . '" role="' . (str_contains($body, '<a ') ? 'group' : 'img') . '" aria-label="' . ch_h($label) . '" font-family="' . ($pdf ? 'Helvetica' : 'inherit') . '">' . $body . '</svg>';
    return $pdf ? '<img src="data:image/svg+xml;base64,' . base64_encode($svg) . '" style="width:' . ($pdfWidth ?: $w) . 'px" alt="">' : $svg;
}

/** 1500000 as "1.5M". */
function ch_short(float $v): string
{
    foreach ([1e9 => 'B', 1e6 => 'M', 1e3 => 'K'] as $size => $unit) {
        if (abs($v) >= $size) {
            return rtrim(rtrim(number_format($v / $size, 1), '0'), '.') . $unit;
        }
    }
    return number_format($v);
}

/** @param array<int, array{0:string,1:int,2:string,3?:string}> $slices [label, count, colour, link] */
function ch_pie(array $slices, string $label, bool $pdf = false): string
{
    $total = array_sum(array_column($slices, 1));
    if ($total <= 0) {
        return '';
    }
    $body = '';
    $rows = '';
    $at = -M_PI / 2;
    foreach ($slices as $slice) {
        [$name, $n, $colour] = $slice;
        $url = $slice[3] ?? '';
        $share = $n / $total;
        // A share is never rounded to "all" or "none" when it is not.
        $pct = $n > 0 && $share < 1 ? max(1, min(99, (int)round($share * 100))) : (int)round($share * 100);
        $tip = ch_h("$name: $n of $total ($pct%)");
        if ($n > 0) {
            if ($share >= 1) {
                $shape = '<circle cx="90" cy="90" r="84" fill="' . $colour . '"';
                $close = '</circle>';
            } else {
                $to = $at + $share * 2 * M_PI;
                // Short straight steps: the PDF library drops some arcs.
                $points = ['90 90'];
                $steps = max(1, (int)ceil($share * 120));
                for ($k = 0; $k <= $steps; $k++) {
                    $a = $at + ($to - $at) * $k / $steps;
                    $points[] = sprintf('%.2F %.2F', 90 + 84 * cos($a), 90 + 84 * sin($a));
                }
                $shape = '<path d="M' . implode(' L', $points) . ' Z" fill="' . $colour . '" stroke="#ffffff" stroke-width="2"';
                $close = '</path>';
                $at = $to;
            }
            $body .= match (true) {
                $pdf => $shape . '/>',
                $url !== '' => '<a href="' . ch_h($url) . '" data-tip="' . $tip . '"><title>' . $tip . '</title>' . $shape . '>' . $close . '</a>',
                default => $shape . ' tabindex="0" data-tip="' . $tip . '"><title>' . $tip . '</title>' . $close,
            };
        }
        $rows .= '<tr><td class="ch-key"><span style="background:' . $colour . '"></span></td><td>' . ch_link(ch_h($name), $url) . '</td><td class="ch-n">' . ch_link((string)$n, $url, true) . '</td><td class="ch-n">' . ch_link($pct . '%', $url, true) . '</td></tr>';
    }
    return '<table class="ch-pie"><tr><td class="ch-pie-pic">' . ch_svg(180, 180, $body, $label, $pdf, 120) . '</td><td><table class="ch-legend">' . $rows . '</table></td></tr></table>';
}

/** @param array<int, array{0:string,1:?float,2:string,3?:string}> $rows [label, value or null, figure as text, link] */
function ch_bars(array $rows, float $max = 0): string
{
    if (!$rows) {
        return '';
    }
    $max = $max ?: max(array_map(fn($r) => (float)$r[1], $rows));
    $html = '';
    foreach ($rows as $row) {
        [$name, $value, $text] = $row;
        $url = $row[3] ?? '';
        $w = $max > 0 ? round(max(0, min(100, (float)$value / $max * 100)), 1) : 0;
        $html .= '<tr><td class="ch-name">' . ch_link(ch_h($name), $url) . '</td><td class="ch-track"><div><div style="width:' . $w . '%"></div></div></td><td class="ch-n">' . ch_link(ch_h($text), $url, true) . '</td></tr>';
    }
    return '<table class="ch-bars">' . $html . '</table>';
}

/**
 * Two or more series side by side per group, on one axis from 0.
 * @param array<string, array<int, ?float>> $groups group name to one value per series
 * @param array<int, array{0:string,1:string}> $series [name, colour]
 * @param string $url where a group leads
 */
function ch_columns(array $groups, array $series, string $label, bool $pdf = false, string $url = ''): string
{
    $values = array_filter(array_merge(...array_values($groups)), fn($v) => $v !== null);
    if (!$values) {
        return '';
    }
    $top = max(1.0, max($values));
    $power = 10 ** floor(log10($top / 4));
    $step = 10 * $power;
    foreach ([1, 2, 2.5, 5] as $m) {
        if ($m * $power * 4 >= $top) {
            $step = $m * $power;
            break;
        }
    }
    [$w, $h, $left, $base] = [560, 230, 46, 200];
    $right = $w - 8;
    $scale = ($base - 14) / ($step * 4);
    $body = '';
    for ($i = 0; $i <= 4; $i++) {
        $y = $base - $i * $step * $scale;
        $body .= sprintf('<line x1="%d" y1="%.1F" x2="%d" y2="%.1F" stroke="%s" stroke-width="1"/><text x="%d" y="%.1F" text-anchor="end" font-size="12" fill="#4b5563">%s</text>', $left, $y, $right, $y, $i ? '#e5e7eb' : '#9ca3af', $left - 6, $y + 4, ch_short($i * $step));
    }
    $band = ($right - $left) / count($groups);
    $bar = min(24, ($band * 0.7 - 2 * (count($series) - 1)) / count($series));
    $x = (float)$left;
    foreach ($groups as $name => $vals) {
        $start = $x + ($band - $bar * count($series) - 2 * (count($series) - 1)) / 2;
        $tip = [];
        $marks = '';
        foreach ($series as $i => [$sName, $colour]) {
            $v = $vals[$i] ?? null;
            $tip[] = $sName . ' ' . ($v === null ? '-' : number_format($v));
            $height = (float)$v * $scale;
            if ($height > 0) {
                $r = min(4, $height, $bar / 2);
                $l = $start + $i * ($bar + 2);
                $marks .= sprintf('<path d="M%.1F %d L%.1F %.1F Q%.1F %.1F %.1F %.1F L%.1F %.1F Q%.1F %.1F %.1F %.1F L%.1F %d Z" fill="%s"/>', $l, $base, $l, $base - $height + $r, $l, $base - $height, $l + $r, $base - $height, $l + $bar - $r, $base - $height, $l + $bar, $base - $height, $l + $bar, $base - $height + $r, $l + $bar, $base, $colour);
            }
        }
        $known = array_filter($vals, fn($v) => $v !== null);
        $t = ch_h($name . ': ' . ($known ? implode(', ', $tip) : 'no figures'));
        [$open, $shut] = $url === '' ? ['<g tabindex="0"', '</g>'] : ['<a href="' . ch_h($url) . '"', '</a>'];
        $body .= $pdf ? $marks : $open . ' data-tip="' . $t . '"><title>' . $t . '</title>' . sprintf('<rect x="%.1F" y="0" width="%.1F" height="%d" fill="transparent"/>', $x, $band, $h) . $marks . $shut;
        $body .= sprintf('<text x="%.1F" y="%d" text-anchor="middle" font-size="12" fill="#4b5563">%s</text>', $x + $band / 2, $base + 18, ch_h((string)$name));
        $x += $band;
    }
    $keys = implode('', array_map(fn($s) => '<span class="ch-item"><span class="ch-box" style="background:' . $s[1] . '">&nbsp;</span> ' . ch_h($s[0]) . '</span> ', $series));
    return '<p class="ch-keys">' . $keys . '</p><div class="ch-scroll">' . ch_svg($w, $h, $body, $label, $pdf, 330) . '</div>';
}
