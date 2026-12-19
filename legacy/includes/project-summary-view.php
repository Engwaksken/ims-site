<?php
/*
| Tabs (list / Summary) and the Summary panel of /projects and /programs.
| Included by the page after includes/project-summary-page.php; prints the
| tabs always and the Summary panel when $prs_view === 'summary'.
| $prs_list_count: number shown on the list tab.
*/
$prs_e = static fn($v): string => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$prs_lc = strtolower($prs_word);
?>
    <nav class="tab-nav prs-view-tabs" aria-label="<?= $prs_e($prs_words) ?> views">
        <a class="tab-btn<?= $prs_view === 'list' ? ' active' : '' ?>" href="<?= $prs_e($prs_tab_url('list')) ?>"<?= $prs_view === 'list' ? ' aria-current="page"' : '' ?>><i class="fas fa-table" aria-hidden="true"></i> <?= $prs_e($prs_word) ?> list <span class="badge"><?= (int)$prs_list_count ?></span></a>
        <a class="tab-btn<?= $prs_view === 'summary' ? ' active' : '' ?>" href="<?= $prs_e($prs_tab_url('summary')) ?>"<?= $prs_view === 'summary' ? ' aria-current="page"' : '' ?>><i class="fas fa-chart-pie" aria-hidden="true"></i> Summary</a>
    </nav>

<?php if ($prs_view === 'summary'): ?>
    <style><?= evs_page_css() ?>
    .prs-view-tabs{margin-bottom:12px}
    .prs-sum-actions{display:flex;gap:8px;flex-wrap:wrap;margin-left:auto}
    </style>
    <div class="panel">
        <div class="panel-head">
            <h3><i class="fas fa-chart-pie" style="color:var(--brand-500);margin-right:8px;"></i><?= $prs_e($prs_words) ?> summary</h3>
            <span class="prs-sum-actions">
                <?php $prsx = static fn(array $e): string => $prs_page . '?' . http_build_query($prs_keep + ['view' => 'summary', 'export' => 'summary'] + $e); ?>
                <a href="<?= $prs_e($prsx(['format' => 'pdf', 'preview' => '1'])) ?>" class="btn btn-soft btn-sm" target="_blank" rel="noopener"><i class="fas fa-eye" aria-hidden="true"></i> Preview</a>
                <a href="<?= $prs_e($prsx(['format' => 'pdf'])) ?>" class="btn btn-primary btn-sm"><i class="fas fa-file-pdf" aria-hidden="true"></i> Summary PDF</a>
                <a href="<?= $prs_e($prsx(['format' => 'csv'])) ?>" class="btn btn-secondary btn-sm"><i class="fas fa-file-csv" aria-hidden="true"></i> CSV</a>
            </span>
        </div>
        <div class="panel-body" style="padding:16px">
            <?php if ($prs_filters): ?><p class="form-hint">Follows the filters above: <?= $prs_e(implode(', ', $prs_filters)) ?>.</p><?php endif; ?>
            <?php $t = $prs_t; $prsCur = (string)(array_key_first($t['budget_parts']) ?? 'UGX'); $prsOther = array_slice($t['budget_parts'], 1, null, true); ?>
            <div class="stats-grid reports-stats">
                <?= evs_stat_card($prs_kind === 'program' ? 'fa-layer-group' : 'fa-diagram-project', 'blue', $prs_words . ' (' . $t['ongoing'] . ' ongoing)', $t['items']) ?>
                <?= evs_stat_card('fa-coins', 'amber', 'Total budget' . ($prsOther ? ' (+ ' . implode(', ', array_map(static fn($c, $v) => $c . ' ' . number_format($v), array_keys($prsOther), $prsOther)) . ')' : ''), number_format((float)($t['budget_parts'][$prsCur] ?? 0)), '', $prsCur) ?>
                <?= evs_stat_card('fa-users', 'purple', 'Participants', number_format($t['participants']), $t['female_pct'] . '% female') ?>
                <?= evs_stat_card('fa-wheelchair', 'teal', 'With a disability', $t['pwd'], $t['pwd_pct'] . '%') ?>
                <?= evs_stat_card('fa-calendar-days', 'slate', 'Events (' . $t['registered'] . ' registrations)', $t['events']) ?>
                <?= evs_stat_card('fa-user-check', 'green', 'Event attendance (' . $t['attended'] . ' attended)', $t['registered'] ? $t['attended_pct'] . '%' : '-') ?>
                <?= evs_stat_card('fa-file-lines', 'red', 'Applications received', $t['applications']) ?>
            </div>

            <h3 class="evs-h">Charts</h3>
            <?php if ($prs_items): ?>
                <?= evs_charts_html($prs_charts) ?>
                <p class="form-hint">Hover a slice for its figure. A participant in two <?= $prs_e(strtolower($prs_words)) ?> counts once in the gender and disability charts, and once per <?= $prs_e($prs_lc) ?> in "Participants by <?= $prs_e($prs_lc) ?>". Budget share uses the most common currency only.</p>
            <?php else: ?>
                <p class="cell-muted">No <?= $prs_e(strtolower($prs_words)) ?> match.</p>
            <?php endif; ?>

            <h3 class="evs-h">Summary per <?= $prs_e($prs_lc) ?></h3>
            <div class="table-responsive">
                <table class="table table-stack">
                    <thead><tr><?php foreach ($prs_head as $hd): ?><th scope="col"><?= $prs_e($hd) ?></th><?php endforeach; ?></tr></thead>
                    <tbody>
                        <?php foreach ($prs_items as $p): ?>
                            <tr><?php foreach ($prs_cells($p) as $i => $v): ?><td data-label="<?= $prs_e($prs_head[$i]) ?>"><?= $i === 0 ? '<a href="' . $prs_e($prs_details) . '?id=' . (int)$p[$prs_id_col] . '">' . $prs_e($v) . '</a>' : $prs_e($v) ?></td><?php endforeach; ?></tr>
                        <?php endforeach; ?>
                        <?php if (count($prs_items) > 1): ?>
                            <tr class="evs-total"><?php foreach ($prs_total_cells as $i => $v): ?><td data-label="<?= $prs_e($prs_head[$i]) ?>"><?= $prs_e($v) ?></td><?php endforeach; ?></tr>
                        <?php endif; ?>
                        <?php if (!$prs_items): ?><tr><td colspan="12" class="cell-muted">No <?= $prs_e(strtolower($prs_words)) ?> match.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>
