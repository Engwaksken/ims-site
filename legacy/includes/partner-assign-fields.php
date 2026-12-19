<?php
/*
| Partner rows for the project / program add and edit forms (see partner-logos.php).
| Set before including:
|   $plFormId      unique prefix for this form, e.g. 'addProject'
|   $plAssigned    pl_assigned(...) rows ([] for a new project / program)
|   $plAllPartners pl_all_partners($conn)
|   $plLabel       'project' or 'program' (wording only)
| The form must be enctype="multipart/form-data"; saved by pl_save_assignments().
*/
$plEsc = static fn($v): string => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$plFormId = preg_replace('/[^A-Za-z0-9_]/', '', (string)($plFormId ?? 'pl'));
$plAssigned = $plAssigned ?? [];
$plAllPartners = $plAllPartners ?? [];
$plLabel = $plLabel ?? 'project';

$plRow = static function (string $index, array $row) use ($plEsc, $plAllPartners): string {
    $logoUrl = pl_logo_url($row['logo'] ?? '');
    $selected = (int)($row['partner_id'] ?? 0);
    $options = '<option value="">Choose a partner...</option>';
    foreach ($plAllPartners as $p) {
        $options .= '<option value="' . (int)$p['partner_id'] . '" data-logo="' . $plEsc(pl_logo_url($p['logo'] ?? '')) . '"'
            . ((int)$p['partner_id'] === $selected ? ' selected' : '') . '>' . $plEsc($p['partner_name']) . '</option>';
    }
    $options .= '<option value="new">+ New partner...</option>';
    $positions = '';
    foreach (pl_positions() as $key => $label) {
        $positions .= '<option value="' . $plEsc($key) . '"' . (($row['pdf_position'] ?? 'header_right') === $key ? ' selected' : '') . '>' . $plEsc($label) . '</option>';
    }
    return '<tr class="pl-row">'
        . '<td><select name="partners[' . $index . '][partner_id]" class="form-control pl-partner" aria-label="Partner">' . $options . '</select>'
        . '<input type="text" name="partners[' . $index . '][new_name]" class="form-control pl-new-name" maxlength="200" placeholder="New partner name" hidden></td>'
        . '<td><input type="text" name="partners[' . $index . '][role]" class="form-control" maxlength="100" value="' . $plEsc($row['role'] ?? '') . '" placeholder="e.g. Funding partner" aria-label="Role"></td>'
        . '<td class="pl-logo-cell"><img class="pl-thumb" src="' . $plEsc($logoUrl) . '" alt="Logo"' . ($logoUrl === '' ? ' hidden' : '') . '>'
        . '<label class="btn btn-sm btn-secondary pl-upload"><i class="fas fa-upload" aria-hidden="true"></i> <span>' . ($logoUrl === '' ? 'Upload' : 'Replace') . '</span>'
        . '<input type="file" name="partner_logo[' . $index . ']" accept="image/png,image/jpeg,image/webp" hidden></label></td>'
        . '<td><select name="partners[' . $index . '][position]" class="form-control" aria-label="Position on PDFs">' . $positions . '</select></td>'
        . '<td><input type="number" name="partners[' . $index . '][order]" class="form-control pl-order" min="0" max="999" value="' . (int)($row['sort_order'] ?? 0) . '" aria-label="Order"></td>'
        . '<td><button type="button" class="btn btn-sm btn-danger pl-remove" title="Remove partner" aria-label="Remove partner"><i class="fas fa-times"></i></button></td>'
        . '</tr>';
};
?>
<div class="modal-section-label">Partners &amp; logos on PDF reports</div>
<input type="hidden" name="partners_submitted" value="1">
<div class="pl-box" id="<?= $plEsc($plFormId) ?>Partners" data-next="<?= count($plAssigned) ?>">
    <p class="form-hint">Partners of this <?= $plEsc($plLabel) ?> and where their logos appear on its PDF reports (applications, event reports and attendance lists). Logos in the same place show in the order given, lowest first. Our own logo stays top left.</p>
    <div class="table-responsive">
        <table class="table pl-table">
            <thead><tr><th>Partner</th><th>Role</th><th>Logo</th><th>Position on PDFs</th><th class="pl-order-col">Order</th><th></th></tr></thead>
            <tbody>
                <?php foreach (array_values($plAssigned) as $i => $row): echo $plRow((string)$i, $row); endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="pl-empty form-hint"<?= $plAssigned ? ' hidden' : '' ?>>No partners yet.</p>
    <button type="button" class="btn btn-sm btn-secondary pl-add"><i class="fas fa-plus" aria-hidden="true"></i> Add partner</button>
    <template class="pl-template"><?= $plRow('__i__', ['pdf_position' => 'header_right', 'sort_order' => count($plAssigned) + 1]) ?></template>
</div>
<?php if (empty($GLOBALS['pl_assets_done'])): $GLOBALS['pl_assets_done'] = true; ?>
<style>
.pl-table td { vertical-align: middle; }
.pl-table .form-control { min-width: 0; }
.pl-table td:first-child { min-width: 170px; }
.pl-new-name { margin-top: 6px; }
.pl-logo-cell { white-space: nowrap; }
.pl-thumb { height: 30px; max-width: 80px; object-fit: contain; vertical-align: middle; margin-right: 6px; background: #fff; border: 1px solid var(--border, #e5e7eb); border-radius: 4px; padding: 2px; }
.pl-order, .pl-order-col { width: 70px; }
.pl-upload { cursor: pointer; margin: 0; }
.pl-box .pl-add { margin-top: 4px; }
</style>
<script>
(function () {
    function wire(box) {
        if (!box || box.dataset.wired) return;
        box.dataset.wired = '1';
        var body = box.querySelector('tbody');
        var empty = box.querySelector('.pl-empty');
        function refresh() { empty.hidden = body.children.length > 0; }
        function wireRow(tr) {
            var sel = tr.querySelector('.pl-partner');
            var name = tr.querySelector('.pl-new-name');
            var img = tr.querySelector('.pl-thumb');
            var file = tr.querySelector('input[type=file]');
            var label = tr.querySelector('.pl-upload span');
            sel.addEventListener('change', function () {
                name.hidden = sel.value !== 'new';
                name.required = sel.value === 'new';
                if (sel.value === 'new') { name.focus(); }
                if (!file.files.length) {
                    var logo = sel.selectedOptions[0] ? sel.selectedOptions[0].getAttribute('data-logo') : '';
                    img.src = logo || '';
                    img.hidden = !logo;
                    label.textContent = logo ? 'Replace' : 'Upload';
                }
            });
            file.addEventListener('change', function () {
                if (!file.files.length) return;
                img.src = URL.createObjectURL(file.files[0]);
                img.hidden = false;
                label.textContent = 'Replace';
            });
            tr.querySelector('.pl-remove').addEventListener('click', function () { tr.remove(); refresh(); });
        }
        Array.prototype.forEach.call(body.children, wireRow);
        box.querySelector('.pl-add').addEventListener('click', function () {
            var i = parseInt(box.dataset.next || '0', 10);
            box.dataset.next = String(i + 1);
            var html = box.querySelector('.pl-template').innerHTML.replace(/__i__/g, 'n' + i);
            var holder = document.createElement('tbody');
            holder.innerHTML = html;
            var tr = holder.firstElementChild;
            tr.querySelector('.pl-order').value = String(body.children.length + 1);
            body.appendChild(tr);
            wireRow(tr);
            refresh();
        });
    }
    window.plWirePartners = function () { document.querySelectorAll('.pl-box').forEach(wire); };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', window.plWirePartners);
    else window.plWirePartners();
})();
</script>
<?php endif; ?>
<script>window.plWirePartners && window.plWirePartners();</script>
