<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Org chart: who reports to whom
|--------------------------------------------------------------------------
| Built from the Supervisor on each employee profile (set on Users or HR
| Operations); there is nothing to keep up to date by hand. For someone with
| no supervisor the head of their department is used, and a department head
| with no supervisor goes under the Executive Director. Anyone still without
| a place is listed under the chart instead of being guessed.
*/

require_once __DIR__ . '/hr.php';
require_once __DIR__ . '/departments.php';
require_once __DIR__ . '/kpi-privacy.php';

/** Active staff and the Board Chair: user_id => [id, name, title, department, department_id, supervisor_id, top]. top: 2 chair, 1 Executive Director, 0. */
function org_people(mysqli $conn): array
{
    $roles = hr_staff_roles($conn);
    $ed = array_map('mb_strtolower', kpi_ed_roles($conn));
    $rows = $roles ? hr_rows(
        $conn,
        'SELECT u.user_id, COALESCE(NULLIF(ed.full_name, \'\'), u.full_name) AS name, u.role, ed.job_title, ed.department_id, ed.supervisor_id, d.department_name
           FROM users u
           LEFT JOIN employee_directory ed ON ed.employee_id = (SELECT MAX(e2.employee_id) FROM employee_directory e2 WHERE e2.user_id = u.user_id)
           LEFT JOIN departments d ON d.department_id = ed.department_id
          WHERE u.is_active = 1 AND u.role IN (' . implode(',', array_fill(0, count($roles), '?')) . ')
          ORDER BY name',
        str_repeat('s', count($roles)),
        $roles
    ) : [];

    $people = [];
    foreach ($rows as $r) {
        $id = (int)$r['user_id'];
        $people[$id] = [
            'id' => $id, 'name' => (string)$r['name'], 'title' => trim((string)$r['job_title']) ?: (string)$r['role'],
            'department' => (string)$r['department_name'], 'department_id' => (int)$r['department_id'],
            'supervisor_id' => (int)$r['supervisor_id'], 'top' => in_array(mb_strtolower((string)$r['role']), $ed, true) ? 1 : 0,
        ];
    }
    foreach (board_chairs($conn) as $r) {
        $id = (int)$r['user_id'];
        $people[$id] = ['id' => $id, 'name' => (string)$r['full_name'], 'title' => 'Board Chair', 'department' => '', 'department_id' => 0, 'supervisor_id' => 0, 'top' => 2];
    }
    return $people;
}

/**
 * Place everyone. $heads: department_id => user_id of its head.
 * Returns [children: parent id => ids, roots: ids shown as trees, unplaced: ids].
 */
function org_build(array $people, array $heads): array
{
    $first = static function (int $top) use ($people): int {
        foreach ($people as $id => $p) {
            if ($p['top'] === $top) return $id;
        }
        return 0;
    };
    $chair = $first(2);
    $director = $first(1);

    $parent = [];
    foreach ($people as $id => $p) {
        $sup = $p['supervisor_id'];
        $head = (int)($heads[$p['department_id']] ?? 0);
        $parent[$id] = match (true) {
            $p['top'] === 2 => 0,
            $p['top'] === 1 => $chair,
            $sup !== $id && isset($people[$sup]) => $sup,
            $head !== $id && isset($people[$head]) => $head,
            in_array($id, $heads, true) => $director,
            default => 0,
        };
    }

    // Two people who supervise each other (at any distance): cut the loop.
    foreach (array_keys($people) as $id) {
        $seen = [];
        for ($at = $id; $at !== 0; $at = $parent[$at]) {
            if (isset($seen[$at])) {
                $parent[$at] = 0;
                break;
            }
            $seen[$at] = true;
        }
    }

    $children = [];
    foreach ($parent as $id => $up) {
        if ($up !== 0) $children[$up][] = $id;
    }
    $roots = $unplaced = [];
    foreach ($people as $id => $p) {
        if ($parent[$id] !== 0) continue;
        if ($p['top'] > 0 || isset($children[$id])) $roots[] = $id;
        else $unplaced[] = $id;
    }
    usort($roots, fn($a, $b) => $people[$b]['top'] <=> $people[$a]['top']);

    return ['children' => $children, 'roots' => $roots, 'unplaced' => $unplaced];
}

/*
| The chart as a landscape sheet, the same on screen, on paper and in the PDF: the Board Chair and
| Executive Director at the top, the people reporting to them side by side, and each team listed
| under its lead. Measures are in points at full size; the screen uses the same shape in CSS.
*/
const ORG_CARD_W = 150.0;
const ORG_GAP = 14.0;      // between two columns, and the indent of each level in a team
const ORG_DROP = 24.0;     // from a card at the top down to the next one

/**
 * What goes where. spine: ids one under the other at the top; blocks: [title, linked, ids], each id
 * the head of a column. The first block hangs from the spine when it is linked.
 */
function org_plan(array $people, array $chart): array
{
    $children = $chart['children'];
    $roots = $chart['roots'];
    $spine = $blocks = $beside = [];
    if ($roots && ($people[$roots[0]]['top'] > 0 || count($roots) === 1)) {
        $at = array_shift($roots);
        while (true) {
            $spine[] = $at;
            $team = $children[$at] ?? [];
            // The Executive Director stays in the middle whoever else reports to the Board Chair.
            $next = 0;
            foreach ($team as $id) {
                if ($people[$id]['top'] > 0 && ($next === 0 || count($children[$id] ?? []) > count($children[$next] ?? []))) $next = $id;
            }
            if ($next === 0 && count($team) === 1 && isset($children[$team[0]])) $next = $team[0];
            if ($next === 0) break;
            $others = array_values(array_diff($team, [$next]));
            if ($others) $beside[] = ['title' => 'Also reporting to ' . $people[$at]['name'], 'linked' => false, 'ids' => $others];
            $at = $next;
        }
        if ($team) $blocks[] = ['title' => '', 'linked' => true, 'ids' => $team];
        $blocks = array_merge($blocks, $beside);
    }
    if ($roots) $blocks[] = ['title' => $spine ? 'Other reporting lines' : '', 'linked' => false, 'ids' => $roots];

    // Biggest teams first, so that columns next to each other are of similar length.
    foreach ($blocks as &$block) {
        usort($block['ids'], static fn(int $a, int $b): int => count(org_team($children, $b)) <=> count(org_team($children, $a)));
    }
    return ['spine' => $spine, 'blocks' => $blocks];
}

/** Everyone under a person in reading order: [id, level from 1, parent id]. */
function org_team(array $children, int $id, int $level = 1): array
{
    $out = [];
    foreach ($children[$id] ?? [] as $child) {
        $out[] = [$child, $level, $id];
        array_push($out, ...org_team($children, $child, $level + 1));
    }
    return $out;
}

/**
 * Place the cards with $perRow columns side by side. $height(id) gives a card's height.
 * Returns [w, h, cards: [id, x, y, h, kind], lines: [x, y, w, h], titles: [text, y]]; kind is top, lead or member.
 */
function org_layout(array $plan, array $children, callable $height, int $perRow): array
{
    $cards = $lines = $titles = [];
    $width = $y = 0.0;
    $half = ORG_CARD_W / 2;
    $spineY = [];
    foreach ($plan['spine'] as $id) {
        $spineY[] = [$id, $y, $height($id)];
        $y += $height($id) + ORG_DROP;
    }
    $spineX = 0.0;
    foreach ($plan['blocks'] as $block) {
        $rows = array_chunk($block['ids'], max(1, $perRow));
        $trunk = $block['linked'] && count($rows) > 1;
        if (!$block['linked']) {
            if ($block['title'] !== '') {
                $titles[] = [$block['title'], $y];
                $y += 20.0;
            }
        } else {
            $y -= ORG_DROP / 2; // the line across is half way down
        }
        $trunkTop = $y;
        foreach ($rows as $r => $ids) {
            $bus = $y;
            $top = $y + ($block['linked'] ? ORG_DROP / 2 : 0.0);
            $x = $trunk ? ORG_GAP : 0.0;
            $first = $x + $half;
            $bottom = $top;
            foreach ($ids as $lead) {
                $last = $x + $half;
                $cards[] = [$lead, $x, $top, $height($lead), 'lead'];
                if ($block['linked']) $lines[] = [$last, $bus, 0.0, $top - $bus];
                $at = $top + $height($lead);
                $deep = 0;
                $foot = [$lead => $at];
                foreach (org_team($children, $lead) as [$id, $level, $up]) {
                    $at += 6.0;
                    $left = $x + $level * ORG_GAP;
                    $h = $height($id);
                    $cards[] = [$id, $left, $at, $h, 'member'];
                    $lines[] = [$left - ORG_GAP / 2, $foot[$up], 0.0, $at + $h / 2 - $foot[$up]];
                    $lines[] = [$left - ORG_GAP / 2, $at + $h / 2, ORG_GAP / 2, 0.0];
                    $at += $h;
                    $foot[$id] = $at;
                    $deep = max($deep, $level);
                }
                $bottom = max($bottom, $at);
                $x += ORG_CARD_W + $deep * ORG_GAP + ORG_GAP;
            }
            $right = $x - ORG_GAP;
            $width = max($width, $right);
            if ($block['linked']) {
                if ($r === 0) {
                    $spineX = (($trunk ? ORG_GAP : 0.0) + $right) / 2;
                    if (count($ids) === 1) $spineX = $first;
                }
                $from = $trunk ? 0.0 : $first;
                $lines[] = [$from, $bus, $last - $from, 0.0];
                if ($trunk && $r === count($rows) - 1) $lines[] = [0.0, $trunkTop, 0.0, $bus - $trunkTop];
            }
            $y = $bottom + ORG_DROP * .75;
        }
    }
    if ($spineX === 0.0) $spineX = $half;
    foreach ($spineY as $i => [$id, $top, $h]) {
        $cards[] = [$id, $spineX - $half, $top, $h, 'top'];
        if (isset($spineY[$i + 1])) $lines[] = [$spineX, $top + $h, 0.0, ORG_DROP];
        elseif (($plan['blocks'][0]['linked'] ?? false)) $lines[] = [$spineX, $top + $h, 0.0, ORG_DROP / 2];
    }
    $h = 0.0;
    foreach ($cards as $c) $h = max($h, $c[2] + $c[3]);
    return ['w' => max($width, $spineX + $half), 'h' => $h, 'cards' => $cards, 'lines' => $lines, 'titles' => $titles];
}

/** The number of columns side by side at which the chart comes out largest in a space: [columns, scale, layout]. */
function org_fit(array $plan, array $children, callable $height, float $w, float $h): array
{
    $most = max([1, ...array_map(static fn(array $b): int => count($b['ids']), $plan['blocks'])]);
    $best = [1, 0.0, []];
    for ($n = $most; $n >= 1; $n--) {
        $layout = org_layout($plan, $children, $height, $n);
        $scale = min(1.2, $w / $layout['w'], $h / $layout['h']);
        if ($scale > $best[1] + .001) $best = [$n, $scale, $layout];
    }
    return $best;
}

/** Break text into lines no wider than $width; $measure(text) gives a width. */
function org_wrap(string $text, float $width, callable $measure): array
{
    $lines = [];
    $line = '';
    foreach (preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
        if ($line !== '' && $measure($line . ' ' . $word) <= $width) {
            $line .= ' ' . $word;
            continue;
        }
        if ($line !== '') $lines[] = $line;
        while (mb_strlen($word) > 1 && $measure($word) > $width) {
            $cut = mb_strlen($word) - 1;
            while ($cut > 1 && $measure(mb_substr($word, 0, $cut)) > $width) $cut--;
            $lines[] = mb_substr($word, 0, $cut);
            $word = mb_substr($word, $cut);
        }
        $line = $word;
    }
    if ($line !== '') $lines[] = $line;
    return $lines;
}

/** The lines of a card: [text, size, bold]. $measure(text, size, bold) gives a width in points. */
function org_card_lines(array $person, callable $measure): array
{
    $out = [];
    foreach ([[$person['name'], 8.5, true], [$person['title'], 7.0, false], [$person['department'], 6.5, false]] as [$text, $size, $bold]) {
        foreach (org_wrap($text, ORG_CARD_W - 18.0, static fn(string $t): float => $measure($t, $size, $bold)) as $line) {
            $out[] = [$line, $size, $bold];
        }
    }
    return $out;
}

function org_card_height(array $lines): float
{
    return 11.0 + array_sum(array_map(static fn(array $l): float => $l[1] * 1.3, $lines));
}

/** Contact line of the organisation from Settings. */
function org_contact(array $branding): string
{
    return implode('  |  ', array_filter(array_map(
        static fn(string $key): string => trim((string)preg_replace('/\s+/u', ' ', (string)($branding[$key] ?? ''))),
        ['address', 'phone', 'email', 'website']
    )));
}

/** The branded PDF: one landscape page, A4, or A3 when the names would be too small on A4. */
function org_pdf(array $people, array $chart, array $branding): Dompdf\Dompdf
{
    require_once __DIR__ . '/pdf-branding.php';
    require_once __DIR__ . '/site-theme.php';
    $options = new Dompdf\Options();
    $options->set('defaultFont', 'DejaVu Sans');
    $pdf = new Dompdf\Dompdf($options);
    $metrics = $pdf->getFontMetrics();
    $fonts = [false => $metrics->getFont('DejaVu Sans', 'normal'), true => $metrics->getFont('DejaVu Sans', 'bold')];
    $measure = static fn(string $t, float $size, bool $bold): float => (float)$metrics->getTextWidth($t, $fonts[$bold], $size);

    $text = array_map(static fn(array $p): array => org_card_lines($p, $measure), $people);
    $height = static fn(int $id): float => org_card_height($text[$id]);
    $plan = org_plan($people, $chart);
    $side = 28.0;
    $head = 106.0; // logo and title
    $foot = 40.0;
    foreach (['A4' => [841.89, 595.28], 'A3' => [1190.55, 841.89]] as $paper => [$pageW, $pageH]) {
        $roomW = $pageW - 2 * $side;
        [, $scale, $layout] = org_fit($plan, $chart['children'], $height, $roomW, $pageH - $head - $foot);
        if ($scale >= .75) break;
    }

    $e = 'hr_h';
    $theme = ims_theme_resolve((array)($branding['theme'] ?? []));
    $brand = $theme['theme_primary_color'];
    $dark = ims_theme_mix($brand, -.18);
    $n = static fn(float $v): string => number_format($v, 2, '.', '') . 'pt';
    $box = static fn(float $x, float $y, float $w, float $h): string => 'left:' . $n($x) . ';top:' . $n($y) . ';width:' . $n($w) . ';height:' . $n($h);
    // Positions are from the top left of the page's text area, which starts 60pt down.
    $left = max(0.0, ($roomW - $layout['w'] * $scale) / 2);
    $top = $head - 60.0;

    $html = '';
    foreach ($layout['lines'] as [$x, $y, $w, $h]) {
        $html .= '<div class="line" style="' . $box($left + $x * $scale - .5, $top + $y * $scale - .5, $w * $scale + 1, $h * $scale + 1) . '"></div>';
    }
    foreach ($layout['titles'] as [$title, $y]) {
        $html .= '<div class="t section" style="' . $box($left, $top + $y * $scale, $roomW - $left, 14 * $scale) . ';font-size:' . $n(9 * $scale) . '">' . $e($title) . '</div>';
    }
    foreach ($layout['cards'] as [$id, $x, $y, $h, $kind]) {
        $x = $left + $x * $scale;
        $y = $top + $y * $scale;
        $html .= '<div class="card ' . $kind . '" style="' . $box($x, $y, ORG_CARD_W * $scale, $h * $scale) . '"></div>';
        if ($kind !== 'top') $html .= '<div class="bar" style="' . $box($x, $y, 3 * $scale, $h * $scale) . '"></div>';
        $at = $y + 3.5 * $scale; // the font sits low in its line
        foreach ($text[$id] as [$line, $size, $bold]) {
            $step = $size * 1.3 * $scale;
            $html .= '<div class="t ' . $kind . '-t' . ($bold ? ' b' : '') . '" style="' . $box($x + 9 * $scale, $at, (ORG_CARD_W - 9) * $scale, $step) . ';font-size:' . $n($size * $scale) . ';line-height:' . $n($step) . '">' . $e($line) . '</div>';
            $at += $step;
        }
    }
    $shown = count($layout['cards']);
    $missing = count($chart['unplaced']);
    $note = $missing ? $missing . ($missing === 1 ? ' person' : ' people') . ' with no supervisor set not shown' : '';
    $footY = $pageH - 60.0 - 30.0;

    $html = '<!doctype html><html><head><meta charset="utf-8"><title>Organisational Chart</title><style>
        @page{margin:60pt ' . $side . 'pt 0} body{margin:0;font-family:"DejaVu Sans",sans-serif;color:#1e2530}
        div{position:absolute} .t{white-space:nowrap;line-height:1.3} .b{font-weight:bold;color:#0d1117}
        .line{background:' . ims_theme_mix($brand, .35) . '}
        .card{background:#fff;border:.6pt solid #d1d5db;box-sizing:border-box} .bar{background:' . $brand . '}
        .lead{background:' . ims_theme_mix($brand, .9) . ';border-color:' . ims_theme_mix($brand, .5) . '} .top{background:' . $dark . ';border-color:' . $dark . '}
        .top-t{color:#fff} .member-t,.lead-t{color:#374151} .member-t.b,.lead-t.b{color:#0d1117} .section{font-weight:bold;color:' . $dark . '}
        .h1{font-size:16pt;font-weight:bold;color:#0d1117} .meta{font-size:8pt;color:#4b5563;text-align:right}
        .rule{background:' . $brand . '} .foot{font-size:7pt;color:#4b5563}
    </style></head><body>
        <div class="t h1" style="' . $box(0, 0, $roomW * .6, 22) . '">Organisational Chart</div>
        <div class="t meta" style="' . $box($roomW * .5, 7, $roomW * .5, 12) . '">' . $e($shown . ($shown === 1 ? ' person' : ' people') . '  |  ' . date('j F Y')) . '</div>
        <div class="rule" style="' . $box(0, 28, $roomW, 2) . '"></div>'
        . $html .
        '<div class="rule" style="' . $box(0, $footY, $roomW, .75) . '"></div>
        <div class="t foot" style="' . $box(0, $footY + 5, $roomW * .75, 10) . '"><strong>' . $e((string)($branding['name'] ?? '')) . '</strong>  ' . $e(org_contact($branding)) . '</div>
        <div class="t foot" style="' . $box($roomW * .7, $footY + 5, $roomW * .3, 10) . ';text-align:right">' . $e($note) . '</div>
    </body></html>';

    ims_pdf_load($pdf, $html);
    $pdf->setPaper($paper, 'landscape');
    $pdf->render();
    ims_brand_pdf($pdf);
    return $pdf;
}
