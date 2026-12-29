/* plans.php: item, remove and progress dialogs. */
(function () {
    const form = document.getElementById('pmItemForm');

    function applyKind() {
        const kind = form.elements.kind;
        if (!kind) return;
        const needs = { Objective: 'Goal', Indicator: 'Objective' }[kind.value];
        form.querySelectorAll('[data-for="parent"]').forEach(el => { el.hidden = !needs; });
        form.querySelectorAll('[data-for="measure"]').forEach(el => { el.hidden = kind.value !== 'Indicator'; });
        Array.from(form.elements.parent_id.options).forEach(o => {
            const off = !!o.value && o.dataset.kind !== needs;
            o.hidden = o.disabled = off;
            if (off && o.selected) form.elements.parent_id.value = '';
        });
    }

    function openItem(data, title) {
        form.reset();
        form.elements.item_id.value = data.item_id || 0;
        Object.keys(data).forEach(name => {
            const field = form.elements[name];
            if (field && name !== 'item_id' && !(field instanceof RadioNodeList)) field.value = data[name] === null ? '' : data[name];
        });
        const years = data.year_targets || data.year_target || {};
        Object.keys(years).forEach(y => { const f = form.elements['year_target[' + y + ']']; if (f) f.value = years[y]; });
        if (form.elements.kind) {
            // The type of an existing line stays as it is.
            Array.from(form.elements.kind.options).forEach(o => { o.disabled = Number(data.item_id) > 0 && o.value !== data.kind; });
        }
        applyKind();
        document.getElementById('pmItemTitle').textContent = title;
        openModal('pmItem');
    }

    if (form) {
        if (form.elements.kind) form.elements.kind.addEventListener('change', applyKind);
        const add = document.querySelector('[data-item-new]');
        if (add) add.addEventListener('click', () => openItem({}, 'Add to the plan'));
        if (window.PM_ITEM_OLD) openItem(window.PM_ITEM_OLD, 'Correct and save again');
    }

    // Row buttons can be moved into the three-dot menu, so listen on the document.
    document.addEventListener('click', ev => {
        const close = ev.target.closest('[data-close]');
        if (close) closeModal(close.closest('.modal'));
        const item = ev.target.closest('[data-item]');
        const remove = ev.target.closest('[data-remove]');
        const progress = ev.target.closest('[data-progress]');
        if (item && form) openItem(JSON.parse(item.dataset.item), 'Edit');
        if (remove) {
            const box = document.getElementById('pmRemove');
            box.querySelector('[name=item_id]').value = remove.dataset.remove;
            box.querySelector('[data-name]').textContent = remove.dataset.title;
            openModal('pmRemove');
        }
        if (progress) {
            const box = document.getElementById('pmProgress');
            box.querySelector('[name=item_id]').value = progress.dataset.progress;
            box.querySelector('[name=actual]').value = progress.dataset.actual;
            box.querySelector('[data-name]').textContent = progress.dataset.title;
            box.querySelector('[data-unit]').textContent = progress.dataset.unit || 'number';
            openModal('pmProgress');
        }
    });
})();
