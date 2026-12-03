/*
 * Auto-applying filters (every staff page; loaded by includes/footer.php).
 *
 * GET filter forms (.filters-bar, .filters, role="search") apply themselves:
 *   - dropdowns, checkboxes, radios and dates: as soon as they change
 *   - text / search / number boxes: after a short pause in typing, or Enter
 * The Filter / Apply / Search / Go submit buttons are hidden; Clear, Reset
 * and Export controls stay. After the page reloads, the box being typed in
 * gets focus back with the cursor where it was.
 *
 * Opt out per form with data-no-autofilter. Forms with their own onsubmit
 * handler and POST forms are left alone.
 */
(function () {
    'use strict';

    var DELAY = 650;
    var FOCUS_KEY = 'ims-autofilter-focus';
    var APPLY_LABEL = /^\s*(filter|filters|apply|apply filters?|search|go|show|view|view day|update|refresh)\s*$/i;

    function isFilterForm(form) {
        if (!form || form.hasAttribute('data-no-autofilter') || form.hasAttribute('onsubmit')) return false;
        if ((form.getAttribute('method') || 'get').toLowerCase() !== 'get') return false;
        return form.matches('.filters-bar, .filters, [role="search"], [data-autofilter]');
    }

    function submit(form, field) {
        if (form.dataset.autofilterBusy) return;
        form.dataset.autofilterBusy = '1';

        if (field && (field.type === 'text' || field.type === 'search' || field.type === 'number' || field.tagName === 'TEXTAREA') && field.name) {
            try {
                sessionStorage.setItem(FOCUS_KEY, JSON.stringify({
                    path: location.pathname,
                    name: field.name,
                    pos: typeof field.selectionStart === 'number' ? field.selectionStart : null
                }));
            } catch (e) { /* storage blocked */ }
        }

        // Submit buttons carry no value we need; requestSubmit keeps validation.
        if (typeof form.requestSubmit === 'function') form.requestSubmit(); else form.submit();
    }

    function hideApplyButtons(form) {
        form.querySelectorAll('button, input[type="submit"]').forEach(function (btn) {
            var type = (btn.getAttribute('type') || 'submit').toLowerCase();
            if (type !== 'submit' || btn.name) return; // named buttons (export=csv ...) stay
            var label = btn.tagName === 'INPUT' ? btn.value : btn.textContent;
            if (APPLY_LABEL.test(label || '') || (label || '').trim() === '') {
                btn.hidden = true;
                btn.style.display = 'none';
            }
        });
    }

    function wire(form) {
        if (form.dataset.autofilterWired) return;
        form.dataset.autofilterWired = '1';
        hideApplyButtons(form);

        var timer = null;

        form.addEventListener('change', function (e) {
            var el = e.target;
            if (!el.name || el.closest('[data-no-autofilter]')) return;
            if (el.type === 'text' || el.type === 'search' || el.type === 'number' || el.tagName === 'TEXTAREA') {
                // Typed values are handled by the input timer; change fires on blur.
                return;
            }
            clearTimeout(timer);
            submit(form, el);
        });

        form.addEventListener('input', function (e) {
            var el = e.target;
            if (!el.name || el.closest('[data-no-autofilter]')) return;
            if (!(el.type === 'text' || el.type === 'search' || el.type === 'number' || el.tagName === 'TEXTAREA')) return;
            clearTimeout(timer);
            timer = setTimeout(function () { submit(form, el); }, DELAY);
        });

        form.addEventListener('submit', function () {
            clearTimeout(timer);
        });
    }

    function restoreFocus() {
        var saved;
        try {
            saved = JSON.parse(sessionStorage.getItem(FOCUS_KEY) || 'null');
            sessionStorage.removeItem(FOCUS_KEY);
        } catch (e) { saved = null; }
        if (!saved || saved.path !== location.pathname) return;

        var field = document.querySelector('form [name="' + String(saved.name).replace(/"/g, '\\"') + '"]');
        if (!field || !isFilterForm(field.form)) return;
        field.focus({ preventScroll: true });
        if (saved.pos !== null && typeof field.setSelectionRange === 'function') {
            try { field.setSelectionRange(saved.pos, saved.pos); } catch (e) { /* number inputs */ }
        }
    }

    function init() {
        document.querySelectorAll('form').forEach(function (form) {
            if (isFilterForm(form)) wire(form);
        });
        restoreFocus();
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
