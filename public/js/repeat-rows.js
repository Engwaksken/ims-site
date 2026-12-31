/*
 * "Add another" for forms that save several entries at once.
 *
 *   <div data-repeat data-repeat-max="50">
 *     <div data-repeat-list> ...rows, each data-repeat-row... </div>
 *     <template> one empty row, with __i__ where its number goes </template>
 *     <button type="button" data-repeat-add>Add another</button>
 *   </div>
 *
 * In a row: data-repeat-number shows its position, data-repeat-remove removes
 * it, and fields marked data-repeat-copy start with the previous row's value.
 */
(function () {
    'use strict';
    document.querySelectorAll('[data-repeat]').forEach(function (box) {
        var list = box.querySelector('[data-repeat-list]');
        var template = box.querySelector('template');
        var add = box.querySelector('[data-repeat-add]');
        var max = parseInt(box.dataset.repeatMax, 10) || 50;
        if (!list || !template || !add) return;
        var rows = function () { return Array.prototype.slice.call(list.querySelectorAll('[data-repeat-row]')); };
        var next = rows().length;

        function refresh() {
            var all = rows();
            all.forEach(function (row, i) {
                row.querySelectorAll('[data-repeat-number]').forEach(function (n) { n.textContent = i + 1; });
                row.querySelectorAll('[data-repeat-remove]').forEach(function (b) { b.hidden = all.length < 2; });
            });
            add.disabled = all.length >= max;
            add.title = add.disabled ? 'You can add up to ' + max + ' at a time' : '';
        }

        add.addEventListener('click', function () {
            var last = rows().pop();
            var holder = document.createElement('div');
            holder.innerHTML = template.innerHTML.replace(/__i__/g, String(next++));
            var row = holder.querySelector('[data-repeat-row]');
            if (last) {
                var from = last.querySelectorAll('[data-repeat-copy]');
                row.querySelectorAll('[data-repeat-copy]').forEach(function (field, i) { if (from[i]) field.value = from[i].value; });
            }
            list.appendChild(row);
            refresh();
            row.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            var first = row.querySelector('input, select, textarea');
            if (first) first.focus({ preventScroll: true });
        });

        list.addEventListener('click', function (e) {
            var button = e.target.closest('[data-repeat-remove]');
            if (!button || rows().length < 2) return;
            button.closest('[data-repeat-row]').remove();
            refresh();
            add.focus();
        });

        refresh();
    });
})();
