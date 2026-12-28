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

$card = static function (int $id) use ($people, $chart, $me, $e): string {
    $p = $people[$id];
    $words = preg_split('/\s+/u', trim($p['name'])) ?: [];
    $initials = mb_strtoupper(mb_substr($words[0] ?? '', 0, 1) . (count($words) > 1 ? mb_substr((string)end($words), 0, 1) : ''));
    $n = count($chart['children'][$id] ?? []);
    return '<div class="oc-card' . ($p['top'] ? ' is-top' : '') . ($id === $me ? ' is-me' : '') . '" data-oc="' . $e(mb_strtolower($p['name'] . ' ' . $p['title'] . ' ' . $p['department'])) . '">'
        . '<span class="oc-face" aria-hidden="true">' . $e($initials) . '</span>'
        . '<span class="oc-text"><strong>' . $e($p['name']) . ($id === $me ? ' <span class="oc-you">(you)</span>' : '') . '</strong><span>' . $e($p['title']) . '</span>'
        . ($p['department'] !== '' ? '<small>' . $e($p['department']) . '</small>' : '') . '</span>'
        . ($n ? '<button type="button" class="oc-toggle" aria-expanded="true" title="Show or hide the team" aria-label="Team of ' . $e($p['name']) . ', ' . $n . '">' . $n . ' <i class="fas fa-chevron-left" aria-hidden="true"></i></button>' : '')
        . '</div>';
};
// Runs from left to right: each team is listed beside the person it reports to.
$tree = static function (array $ids) use (&$tree, $card, $chart): string {
    $html = '<ul>';
    foreach ($ids as $id) {
        $html .= '<li>' . $card($id) . (isset($chart['children'][$id]) ? $tree($chart['children'][$id]) : '') . '</li>';
    }
    return $html . '</ul>';
};

include 'includes/header.php';
?>
<style>
.oc-tools { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 16px; }
.oc-tools input { flex: 1 1 220px; max-width: 360px; }
.oc-scroll { overflow-x: auto; padding: 4px 4px 12px; }

/* Sizes are in em so that printing can scale the whole chart with one font size. */
.oc { width: max-content; font-size: 16px; }
.oc + .oc { margin-top: 1.75em; }
.oc ul { display: flex; flex-direction: column; list-style: none; margin: 0; padding: 0; }
.oc ul[hidden] { display: none; }
.oc li { position: relative; display: flex; align-items: flex-start; padding: .35em 0; }
.oc-card { position: relative; flex: none; box-sizing: border-box; display: flex; align-items: center; gap: .6em; width: 14.5em; padding: .6em .7em; border: 1px solid var(--border); border-radius: var(--radius-md); background: var(--surface-card); box-shadow: var(--shadow-sm); text-align: left; }
.oc-card.is-top { border-color: var(--brand-500); background: var(--brand-50); }
.oc-card.is-me { outline: 2px solid var(--brand-500); }
.oc-card.is-hit { outline: 3px solid var(--blue-fg); }
.oc-face { flex: none; width: 2.75em; height: 2.75em; display: grid; place-items: center; border-radius: 50%; background: var(--slate-bg); color: var(--slate-fg); font-size: .8em; font-weight: 700; }
.oc-text { flex: 1; min-width: 0; font-size: .75em; line-height: 1.35; color: var(--ink-400); overflow-wrap: anywhere; }
.oc-text > * { display: block; }
.oc-text strong { font-size: 1.125em; color: var(--ink-900); }
.oc-text .oc-you { display: inline; }
.oc-text small { font-size: .9em; color: var(--ink-300); }
.oc-toggle { flex: none; min-height: 28px; padding: 2px 7px; border: 1px solid var(--border); border-radius: var(--radius-pill); background: var(--surface-card); color: var(--ink-500); font: inherit; font-size: 12px; cursor: pointer; }
.oc-toggle[aria-expanded="false"] i { transform: rotate(180deg); }

/* Lines: out of the manager, down the side of the team, then in to each person.
   A manager sits level with the first person of the team, 2.05em being the middle of a card. */
.oc ul ul { position: relative; margin-top: -.35em; padding-left: 1.25em; }
.oc ul ul::before, .oc ul ul > li::before { content: ''; position: absolute; left: 0; top: 2.05em; width: 1.25em; border-top: 2px solid var(--ink-100); }
.oc ul ul > li { padding-left: 1.25em; }
.oc ul ul > li::after { content: ''; position: absolute; left: 0; top: 0; bottom: 0; border-left: 2px solid var(--ink-100); }
.oc ul ul > li:first-child::after { top: 2.05em; }
.oc ul ul > li:last-child::after { bottom: auto; height: calc(2.05em + 2px); }
.oc ul ul > li:only-child::after { display: none; }
.oc-unplaced { display: flex; flex-wrap: wrap; gap: 10px; font-size: 16px; }

@media screen and (max-width: 768px) {
    .oc, .oc-unplaced { font-size: 14px; }
}

/* Printing: only the copy of the chart in #ocPrint, scaled to the paper. */
#ocPrint { display: none; }
@media print {
    @page { size: A4 landscape; margin: 10mm; }
    html:has(> .oc-printing), .oc-printing { height: auto !important; min-height: 0 !important; margin: 0 !important; padding: 0 !important; background: #fff !important; overflow: visible !important; }
    .oc-printing > *:not(#ocPrint) { display: none !important; }
    .oc-printing > #ocPrint { display: block; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    #ocPrint .oc { font-size: min(16px, calc(100vw * var(--oc-w))); }
    #ocPrint.is-one-page .oc { font-size: min(16px, calc(100vw * var(--oc-w)), calc(100vh * var(--oc-h))); }
    #ocPrint .oc-you { display: none; }
    #ocPrint .oc-card { box-shadow: none; break-inside: avoid; }
}
</style>

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-sitemap" aria-hidden="true"></i> Org Chart</h1>
            <p>Who reports to whom, taken from the supervisor on each employee profile.</p>
        </div>
        <div class="hero-actions">
            <?php if ($chart['roots']): ?><button type="button" class="btn" id="ocPrintBtn"><i class="fas fa-print" aria-hidden="true"></i> Print chart</button><?php endif; ?>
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
                <?php foreach ($chart['roots'] as $root): ?><div class="oc"><?= $tree([$root]) ?></div><?php endforeach; ?>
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
        var team = button.closest('li').querySelector(':scope > ul');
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
            // Collapsing keeps the top of the chart and its direct reports in view.
            toggles.forEach(function (t) { set(t, open || !!t.closest('.oc-card.is-top')); });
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
                var up = li.parentElement.closest('li');
                var t = up && up.querySelector(':scope > .oc-card .oc-toggle');
                if (t) set(t, true);
            }
        });
        if (hits[0]) hits[0].scrollIntoView({ block: 'nearest', inline: 'center' });
        document.getElementById('ocCount').textContent = q.length > 1 ? hits.length + ' found' : '';
    });

    // Print the chart as it is on screen (closed teams stay closed) and nothing else of the page.
    var sheet = document.createElement('div');
    sheet.id = 'ocPrint';
    document.body.appendChild(sheet);
    document.body.classList.add('oc-printing');
    function prepare() {
        var wide = 0, tall = 0;
        sheet.textContent = '';
        box.querySelectorAll('.oc').forEach(function (chart) {
            var em = parseFloat(getComputedStyle(chart).fontSize), size = chart.getBoundingClientRect();
            wide = Math.max(wide, size.width / em);
            tall += size.height / em + 1.75;
            sheet.appendChild(chart.cloneNode(true));
        });
        sheet.querySelectorAll('.oc-toggle').forEach(function (b) { b.remove(); });
        sheet.querySelectorAll('.oc-card').forEach(function (c) { c.classList.remove('is-hit', 'is-me'); });
        // Font size at which the chart fills the paper: page width / width in em (2% spare).
        sheet.style.setProperty('--oc-w', String(.98 / wide));
        sheet.style.setProperty('--oc-h', String(.98 / tall));
        // One page while the text stays readable (A4 landscape is about 718px high); otherwise it runs on.
        sheet.classList.toggle('is-one-page', 718 / tall >= 8);
    }
    prepare(); // ready also where the print event is not sent
    window.addEventListener('beforeprint', prepare);
    document.getElementById('ocPrintBtn').addEventListener('click', function () { prepare(); window.print(); });
})();
</script>
<?php include 'includes/footer.php'; ?>
