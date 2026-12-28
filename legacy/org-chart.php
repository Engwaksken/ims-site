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
        . '<span class="oc-text"><strong>' . $e($p['name']) . ($id === $me ? ' (you)' : '') . '</strong><span>' . $e($p['title']) . '</span>'
        . ($p['department'] !== '' ? '<small>' . $e($p['department']) . '</small>' : '') . '</span>'
        . ($n ? '<button type="button" class="oc-toggle" aria-expanded="true" title="Show or hide the team" aria-label="Team of ' . $e($p['name']) . ', ' . $n . '">' . $n . ' <i class="fas fa-chevron-up" aria-hidden="true"></i></button>' : '')
        . '</div>';
};
// The top of the chart and its direct reports run across; teams below run down.
$tree = static function (array $ids, bool $across) use (&$tree, $card, $people, $chart): string {
    $html = '<ul class="' . ($across ? 'oc-row' : 'oc-col') . '">';
    foreach ($ids as $id) {
        $html .= '<li>' . $card($id) . (isset($chart['children'][$id]) ? $tree($chart['children'][$id], $people[$id]['top'] > 0) : '') . '</li>';
    }
    return $html . '</ul>';
};

include 'includes/header.php';
?>
<style>
.oc-tools { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 16px; }
.oc-tools input { flex: 1 1 220px; max-width: 360px; }
.oc-scroll { overflow-x: auto; padding-bottom: 12px; }
.oc { width: max-content; min-width: 100%; }
.oc + .oc { margin-top: 28px; }
.oc ul { list-style: none; margin: 0; padding: 0; }
.oc ul[hidden] { display: none; }
.oc li { position: relative; }
.oc-card { position: relative; display: flex; align-items: center; gap: 10px; width: 230px; padding: 10px 12px; border: 1px solid var(--border); border-radius: var(--radius-md); background: var(--surface-card); box-shadow: var(--shadow-sm); text-align: left; }
.oc-card.is-top { border-color: var(--brand-500); background: var(--brand-50); }
.oc-card.is-me { outline: 2px solid var(--brand-500); }
.oc-card.is-hit { outline: 3px solid var(--blue-fg); }
.oc-face { flex: 0 0 36px; height: 36px; display: grid; place-items: center; border-radius: 50%; background: var(--slate-bg); color: var(--slate-fg); font-size: 13px; font-weight: 700; }
.oc-text { flex: 1; min-width: 0; font-size: 12px; line-height: 1.35; color: var(--ink-400); overflow-wrap: anywhere; }
.oc-text > * { display: block; }
.oc-text strong { font-size: 13.5px; color: var(--ink-900); }
.oc-text small { color: var(--ink-300); }
.oc-toggle { flex: none; min-height: 28px; padding: 2px 7px; border: 1px solid var(--border); border-radius: var(--radius-pill); background: var(--surface-card); color: var(--ink-500); font: inherit; font-size: 12px; cursor: pointer; }
.oc-toggle[aria-expanded="false"] i { transform: rotate(180deg); }

/* Across: a line down from the card, then one along the top of the team. */
.oc-row { display: flex; justify-content: center; }
.oc-row > li { display: flex; flex-direction: column; align-items: center; padding: 0 8px; }
.oc-row .oc-row { position: relative; padding-top: 20px; }
.oc-row .oc-row::before { content: ''; position: absolute; top: 0; left: 50%; height: 20px; border-left: 2px solid var(--ink-100); }
.oc-row .oc-row > li { padding-top: 20px; }
.oc-row .oc-row > li::before, .oc-row .oc-row > li::after { content: ''; position: absolute; top: 0; width: 50%; height: 20px; border-top: 2px solid var(--ink-100); }
.oc-row .oc-row > li::before { right: 50%; }
.oc-row .oc-row > li::after { left: 50%; border-left: 2px solid var(--ink-100); }
.oc-row .oc-row > li:first-child::before, .oc-row .oc-row > li:last-child::after { border-top-color: transparent; }

/* Down: a line beside the team with a tick to each person. */
.oc-col { align-self: flex-start; }
.oc ul.oc-col { margin-left: 20px; padding-top: 10px; }
.oc-col > li { padding: 0 0 10px 18px; }
.oc-col > li::before { content: ''; position: absolute; left: 0; top: -10px; bottom: 0; border-left: 2px solid var(--ink-100); }
.oc-col > li:last-child::before { bottom: auto; height: 40px; }
.oc-col > li::after { content: ''; position: absolute; left: 0; top: 30px; width: 18px; border-top: 2px solid var(--ink-100); }
.oc-unplaced { display: flex; flex-wrap: wrap; gap: 10px; }

@media screen and (max-width: 768px) {
    .oc { width: 100%; }
    .oc ul.oc-row { display: block; }
    .oc-row > li { display: block; padding: 0; }
    .oc-row .oc-row { margin-left: 10px !important; padding-top: 10px; }
    .oc-row .oc-row > li { padding: 0 0 10px 12px; }
    .oc-row .oc-row::before { display: none; }
    .oc-row .oc-row > li::before { left: 0; right: auto; top: -10px; width: 0; height: auto; bottom: 0; border-top: 0; border-left: 2px solid var(--ink-100); }
    .oc-row .oc-row > li:last-child::before { bottom: auto; height: 40px; }
    .oc-row .oc-row > li::after { left: 0; top: 30px; width: 12px; height: 0; border-left: 0; border-top: 2px solid var(--ink-100) !important; }
    .oc ul.oc-col { margin-left: 10px; }
    .oc-col > li { padding-left: 12px; }
    .oc-col > li::after { width: 12px; }
    .oc-card { width: 100%; }
}
@media print {
    @page { size: A3 landscape; }
    .oc-tools, .oc-toggle, .hero-actions { display: none !important; }
    .oc-scroll { overflow: visible; }
}
</style>

<div class="page-stack">
    <div class="page-hero">
        <div>
            <h1><i class="fas fa-sitemap" aria-hidden="true"></i> Org Chart</h1>
            <p>Who reports to whom, taken from the supervisor on each employee profile.</p>
        </div>
        <div class="hero-actions">
            <button type="button" class="btn" onclick="window.print()"><i class="fas fa-print" aria-hidden="true"></i> Print</button>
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
                <?php foreach ($chart['roots'] as $root): ?><div class="oc"><?= $tree([$root], true) ?></div><?php endforeach; ?>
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
    function set(button, open) {
        var team = button.closest('li').querySelector(':scope > ul');
        if (!team) return;
        team.hidden = !open;
        button.setAttribute('aria-expanded', String(open));
    }
    var toggles = Array.from(document.querySelectorAll('.oc-toggle'));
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
    if (find) find.addEventListener('input', function () {
        var q = find.value.trim().toLowerCase(), hits = [];
        document.querySelectorAll('.oc-card').forEach(function (c) {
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
    // A wide chart opens on its top person, not on the left edge.
    var box = document.querySelector('.oc-scroll');
    if (box) box.scrollLeft = (box.scrollWidth - box.clientWidth) / 2;
})();
</script>
<?php include 'includes/footer.php'; ?>
