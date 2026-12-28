<?php
// Org chart: reporting lines of active staff (see includes/org-chart.php).
$page_title = 'Org Chart';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/org-chart.php';
check_role(ORG_CHART_ROLES);

$people = org_people($conn);
$heads = [];
foreach (dept_list($conn) as $d) {
    if ((int)$d['head_user_id'] > 0) $heads[(int)$d['department_id']] = (int)$d['head_user_id'];
}
$chart = org_build($people, $heads);
$me = (int)$_SESSION['user_id'];
$canEdit = hr_can_manage();
$e = 'hr_h';

$branding = (array)($GLOBALS['IMS_SITE_BRANDING'] ?? []);

if (($_GET['export'] ?? '') === 'pdf' && $chart['roots']) {
    $autoload = dirname(__DIR__) . '/vendor/autoload.php';
    if (is_file($autoload)) require_once $autoload;
    if (!class_exists('Dompdf\\Dompdf')) {
        $_SESSION['notification'] = ['type' => 'danger', 'message' => 'PDF export is unavailable: the Dompdf library is not installed.'];
        header('Location: org-chart');
        exit;
    }
    @set_time_limit(120);
    $pdf = org_pdf($people, $chart, $branding);
    while (ob_get_level() > 0) ob_end_clean();
    $pdf->stream('organisational-chart-' . date('Y-m-d') . '.pdf', ['Attachment' => true]);
    exit;
}

$card = static function (int $id, string $kind = 'member') use ($people, $chart, $me, $e): string {
    $p = $people[$id];
    $n = $kind === 'top' ? 0 : count($chart['children'][$id] ?? []);
    return '<div class="oc-card is-' . $kind . ($id === $me ? ' is-me' : '') . '" data-oc="' . $e(mb_strtolower($p['name'] . ' ' . $p['title'] . ' ' . $p['department'])) . '">'
        . '<span class="oc-text"><strong>' . $e($p['name']) . ($id === $me ? ' <span class="oc-you">(you)</span>' : '') . '</strong><span>' . $e($p['title']) . '</span>'
        . ($p['department'] !== '' ? '<small>' . $e($p['department']) . '</small>' : '') . '</span>'
        . ($n ? '<button type="button" class="oc-toggle" aria-expanded="true" title="Show or hide the team" aria-label="Team of ' . $e($p['name']) . ', ' . $n . '">' . $n . ' <i class="fas fa-chevron-up" aria-hidden="true"></i></button>' : '')
        . '</div>';
};
// A person with the team listed underneath.
$branch = static function (int $id, string $kind) use (&$branch, $card, $chart): string {
    $html = $card($id, $kind);
    if (isset($chart['children'][$id])) {
        $html .= '<ul>';
        foreach ($chart['children'][$id] as $child) $html .= '<li>' . $branch($child, 'member') . '</li>';
        $html .= '</ul>';
    }
    return $html;
};
// As many columns side by side as suit a landscape page (card heights estimated from the text).
$plan = org_plan($people, $chart);
$heights = array_map(static fn(array $p): float => org_card_height(org_card_lines($p, static fn(string $t, float $size, bool $bold): float => mb_strlen($t) * $size * ($bold ? .66 : .58))), $people);
$perRow = $chart['roots'] ? org_fit($plan, $chart['children'], static fn(int $id): float => $heights[$id], 786.0, 450.0)[0] : 1;
$missing = count($chart['unplaced']);

include 'includes/header.php';
?>
<style>
.oc-tools { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 16px; }
.oc-tools input { flex: 1 1 220px; max-width: 360px; }
.oc-scroll { overflow-x: auto; padding: 4px; }

/* The sheet: sizes are in em so that the whole chart scales with one font size. */
.oc-sheet { box-sizing: border-box; width: max-content; min-width: 100%; padding: 1.5em; border: 1px solid var(--border); border-radius: var(--radius-md); background: #fff; font-size: 16px; }
.oc-head { display: flex; align-items: flex-end; justify-content: space-between; gap: 2em; padding-bottom: .75em; margin-bottom: 1.5em; border-bottom: 3px solid var(--brand-600); }
.oc-head img { display: block; height: 3.5em; width: auto; max-width: 14em; object-fit: contain; object-position: left; }
.oc-head h2 { margin: .4em 0 0; font-size: 1.5em; line-height: 1.2; color: var(--ink-900); }
.oc-head p, .oc-foot { margin: 0; font-size: .8em; color: var(--ink-400); }
.oc-foot { display: flex; justify-content: space-between; gap: 2em; margin-top: 2em; padding-top: .75em; border-top: 1px solid var(--brand-600); }
.oc-main { position: relative; width: max-content; margin: 0 auto; }
.oc-main.has-trunk { padding-left: 1.25em; }
.oc-first { width: max-content; }
.oc-spine { display: flex; flex-direction: column; align-items: center; }
.oc-other { margin: 1em 0 .75em; font-size: 1em; color: var(--brand-700); }

.oc-card { position: relative; box-sizing: border-box; display: flex; align-items: center; gap: .4em; width: 13em; padding: .5em .6em; border: 1px solid var(--border); border-left: .25em solid var(--brand-600); border-radius: .35em; background: #fff; text-align: left; }
.oc-card.is-lead { border-color: var(--brand-200); border-left-color: var(--brand-600); background: var(--brand-50); }
.oc-card.is-top { border-color: var(--brand-700); background: var(--brand-700); }
.oc-card.is-me { outline: 2px solid var(--brand-500); outline-offset: 1px; }
.oc-card.is-hit { outline: 3px solid var(--blue-fg); }
.oc-text { flex: 1; min-width: 0; font-size: .75em; line-height: 1.35; color: var(--ink-500); overflow-wrap: anywhere; }
.oc-text > * { display: block; }
.oc-text strong { font-size: 1.125em; color: var(--ink-900); }
.oc-text .oc-you { display: inline; }
.oc-text small { font-size: .95em; color: var(--ink-400); }
.oc-card.is-top .oc-text, .oc-card.is-top .oc-text * { color: #fff; }
.oc-toggle { flex: none; min-height: 28px; padding: 2px 7px; border: 1px solid var(--border); border-radius: var(--radius-pill); background: #fff; color: var(--ink-500); font: inherit; font-size: 12px; cursor: pointer; }
.oc-toggle[aria-expanded="false"] i { transform: rotate(180deg); }

/* Lines at the top: down from the lead, across the row, down to each column (6.5em is the middle of a card).
   A second row of columns is joined by a line down the left side. */
.oc-sheet { --oc-line: 2px solid var(--brand-400); }
.oc-spine .oc-card + .oc-card { margin-top: 1.75em; }
.oc-spine .oc-card + .oc-card::before, .oc-spine.has-team .oc-card:last-child::after { content: ''; position: absolute; left: 50%; border-left: var(--oc-line); }
.oc-spine .oc-card + .oc-card::before { bottom: 100%; height: 1.75em; }
.oc-spine.has-team { padding-bottom: 1em; }
.oc-spine.has-team .oc-card:last-child::after { top: 100%; height: 1em; }
.oc-row { position: relative; display: flex; align-items: flex-start; padding-bottom: 1.5em; }
.oc-col { position: relative; flex: none; padding-right: 1.25em; }
.oc-col:last-child { padding-right: 0; }
.oc-row.is-linked .oc-col { padding-top: 1em; }
.oc-row.is-linked .oc-col::before { content: ''; position: absolute; top: 0; left: 0; right: 0; border-top: var(--oc-line); }
.oc-row.is-linked .oc-col:first-child::before { left: 6.5em; }
.oc-row.is-linked .oc-col:last-child::before { right: auto; width: calc(6.5em + 2px); }
.oc-row.is-linked .oc-col:only-child::before { display: none; }
.oc-row.is-linked .oc-col::after { content: ''; position: absolute; top: 0; left: 6.5em; height: 1em; border-left: var(--oc-line); }
.has-trunk .oc-row .oc-col:first-child::before { display: block; left: -1.25em; }
.has-trunk .oc-row .oc-col:only-child::before { right: auto; width: calc(7.75em + 2px); }
.has-trunk .oc-row:not(.is-last)::before { content: ''; position: absolute; left: -1.25em; top: 0; bottom: 0; border-left: var(--oc-line); }

/* Lines in a team: down the side, then in to each person. */
.oc-col ul { list-style: none; margin: 0; padding: 0 0 0 1.25em; }
.oc-col ul[hidden] { display: none; }
.oc-col li { position: relative; padding-top: .5em; }
.oc-col li::before { content: ''; position: absolute; left: -.65em; top: 1.75em; width: .65em; border-top: var(--oc-line); }
.oc-col li::after { content: ''; position: absolute; left: -.65em; top: 0; bottom: 0; border-left: var(--oc-line); }
.oc-col li:last-child::after { bottom: auto; height: 1.75em; }
.oc-unplaced { display: flex; flex-wrap: wrap; gap: 10px; font-size: 16px; }

@media screen and (max-width: 768px) {
    .oc-sheet, .oc-unplaced { font-size: 14px; }
}

/* Printing: only the copy of the sheet in #ocPrint, scaled to the paper. */
#ocPrint { display: none; }
@media print {
    @page { size: A4 landscape; margin: 10mm; }
    html:has(> .oc-printing), .oc-printing { height: auto !important; min-height: 0 !important; margin: 0 !important; padding: 0 !important; background: #fff !important; overflow: visible !important; }
    .oc-printing > *:not(#ocPrint) { display: none !important; }
    .oc-printing > #ocPrint { display: block; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    #ocPrint .oc-sheet { padding: 0; border: 0; font-size: min(20px, calc(100vw * var(--oc-w)), calc(100vh * var(--oc-h))); }
    #ocPrint .oc-you { display: none; }
    #ocPrint .oc-card { break-inside: avoid; }
}
</style>

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-sitemap" aria-hidden="true"></i> Org Chart</h1>
            <p>Who reports to whom, taken from the supervisor on each employee profile.</p>
        </div>
        <div class="hero-actions">
            <?php if ($chart['roots']): ?>
            <a class="btn" href="org-chart?export=pdf"><i class="fas fa-file-pdf" aria-hidden="true"></i> Export PDF</a>
            <button type="button" class="btn" id="ocPrintBtn"><i class="fas fa-print" aria-hidden="true"></i> Print chart</button>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <?php if (!$chart['roots']): ?>
            <div class="empty-state">
                <i class="fas fa-sitemap" aria-hidden="true"></i>
                <h4>No reporting lines yet</h4>
                <p>The chart appears once staff have a supervisor on their employee profile.</p>
            </div>
            <?php else: ?>
            <div class="oc-tools">
                <label class="sr-only" for="ocFind">Find a person</label>
                <input type="search" id="ocFind" class="form-control" placeholder="Find a name, job title or department">
                <button type="button" class="btn btn-secondary" data-oc-all="true">Expand all</button>
                <button type="button" class="btn btn-secondary" data-oc-all="false">Collapse teams</button>
                <span class="sr-only" id="ocCount" aria-live="polite"></span>
            </div>
            <div class="oc-scroll" tabindex="0" role="region" aria-label="Org chart">
                <div class="oc-sheet">
                    <div class="oc-head">
                        <div>
                            <img src="<?= $e((string)($branding['logo'] ?? '/images/logo.png')) ?>" alt="<?= $e((string)($branding['name'] ?? '')) ?>">
                            <h2>Organisational Chart</h2>
                        </div>
                        <p><?= count($people) - $missing ?> people | <?= date('j F Y') ?></p>
                    </div>
                    <?php
                    $spine = '';
                    foreach ($plan['spine'] as $id) $spine .= $card($id, 'top');
                    if ($spine !== '' && !($plan['blocks'][0]['linked'] ?? false)) echo '<div class="oc-main"><div class="oc-spine">' . $spine . '</div></div>';
                    foreach ($plan['blocks'] as $block) {
                        $rows = array_chunk($block['ids'], $perRow);
                        if ($block['title'] !== '') echo '<h3 class="oc-other">' . $e($block['title']) . '</h3>';
                        echo '<div class="' . ($block['linked'] ? 'oc-main' . (count($rows) > 1 ? ' has-trunk' : '') : 'oc-loose') . '">';
                        foreach ($rows as $i => $ids) {
                            if ($block['linked'] && $i === 0) echo '<div class="oc-first"><div class="oc-spine has-team">' . $spine . '</div>';
                            echo '<div class="oc-row' . ($block['linked'] ? ' is-linked' : '') . ($i === count($rows) - 1 ? ' is-last' : '') . '">';
                            foreach ($ids as $id) echo '<div class="oc-col">' . $branch($id, 'lead') . '</div>';
                            echo '</div>';
                            if ($block['linked'] && $i === 0) echo '</div>';
                        }
                        echo '</div>';
                    }
                    ?>
                    <div class="oc-foot">
                        <span><strong><?= $e((string)($branding['name'] ?? '')) ?></strong> <?= $e(org_contact($branding)) ?></span>
                        <?php if ($missing): ?><span><?= $missing ?> <?= $missing === 1 ? 'person' : 'people' ?> with no supervisor set not shown</span><?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($chart['unplaced']): ?>
    <div class="card">
        <div class="card-header"><h3><i class="fas fa-user-clock" aria-hidden="true"></i> No supervisor set (<?= count($chart['unplaced']) ?>)</h3></div>
        <div class="card-body">
            <p>These people join the chart when their supervisor is set<?= $canEdit ? ' in <a href="hr-operations?view=employees">HR Operations</a>' : ' by HR' ?>.</p>
            <div class="oc-unplaced"><?php foreach ($chart['unplaced'] as $id) echo $card($id); ?></div>
        </div>
    </div>
    <?php endif; ?>
</div>

<script>
(function () {
    var box = document.querySelector('.oc-scroll');
    if (!box) return;
    function set(button, open) {
        var team = button.closest('li, .oc-col').querySelector(':scope > ul');
        if (!team) return;
        team.hidden = !open;
        button.setAttribute('aria-expanded', String(open));
    }
    var toggles = Array.from(box.querySelectorAll('.oc-toggle'));
    toggles.forEach(function (b) {
        b.addEventListener('click', function () { set(b, b.getAttribute('aria-expanded') !== 'true'); });
    });
    document.querySelectorAll('[data-oc-all]').forEach(function (b) {
        b.addEventListener('click', function () {
            var open = b.dataset.ocAll === 'true';
            toggles.forEach(function (t) { set(t, open); });
        });
    });
    var find = document.getElementById('ocFind');
    find.addEventListener('input', function () {
        var q = find.value.trim().toLowerCase(), hits = [];
        box.querySelectorAll('.oc-card').forEach(function (c) {
            var hit = q.length > 1 && c.dataset.oc.indexOf(q) > -1;
            c.classList.toggle('is-hit', hit);
            if (hit) hits.push(c);
        });
        hits.forEach(function (c) {
            for (var li = c.closest('li'); li; li = li.parentElement.closest('li')) {
                var t = li.parentElement.closest('li, .oc-col').querySelector(':scope > .oc-card .oc-toggle');
                if (t) set(t, true);
            }
        });
        if (hits[0]) hits[0].scrollIntoView({ block: 'nearest', inline: 'center' });
        document.getElementById('ocCount').textContent = q.length > 1 ? hits.length + ' found' : '';
    });

    // Shrink the sheet a little when that brings all of it into view; beyond that it scrolls sideways.
    var paper = box.querySelector('.oc-sheet');
    // Width and height in em of the sheet at its own size, not stretched to the page.
    function measure() {
        var em = parseFloat(getComputedStyle(paper).fontSize);
        paper.style.minWidth = '0';
        var size = { w: paper.offsetWidth / em, h: paper.offsetHeight / em };
        paper.style.minWidth = '';
        return size;
    }
    function fit() {
        paper.style.fontSize = '';
        var most = parseFloat(getComputedStyle(paper).fontSize), room = box.clientWidth - 8;
        paper.style.fontSize = Math.max(Math.min(13, most), Math.min(most, room / measure().w)) + 'px';
    }
    fit();
    // Where the chart is wider than the screen, start at the top of the organisation, not at the left edge.
    var first = box.querySelector('.oc-spine .oc-card');
    if (first) box.scrollLeft += first.getBoundingClientRect().left + first.offsetWidth / 2 - box.getBoundingClientRect().left - box.clientWidth / 2;
    window.addEventListener('resize', fit);

    // Print the sheet as it is on screen (closed teams stay closed) and nothing else of the page.
    var sheet = document.createElement('div');
    sheet.id = 'ocPrint';
    document.body.appendChild(sheet);
    document.body.classList.add('oc-printing');
    function prepare() {
        var size = measure(), copy = paper.cloneNode(true);
        copy.style.fontSize = '';
        sheet.textContent = '';
        sheet.appendChild(copy);
        sheet.querySelectorAll('.oc-toggle').forEach(function (b) { b.remove(); });
        sheet.querySelectorAll('.oc-card').forEach(function (c) { c.classList.remove('is-hit', 'is-me'); });
        // Font size at which the sheet fits one page of the chosen paper (2% spare).
        sheet.style.setProperty('--oc-w', String(.98 / size.w));
        sheet.style.setProperty('--oc-h', String(.98 / size.h));
    }
    prepare(); // ready also where the print event is not sent
    window.addEventListener('beforeprint', prepare);
    document.getElementById('ocPrintBtn').addEventListener('click', function () { prepare(); window.print(); });
})();
</script>
<?php include 'includes/footer.php'; ?>
