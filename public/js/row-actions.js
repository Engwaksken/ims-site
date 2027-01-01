/*
 * Row actions behind three dots (loaded from includes/footer.php).
 *
 * In every data table the buttons of the Actions column move into one small
 * menu opened by a three-dot button, so the column takes little room. Pages
 * keep writing plain buttons, links and forms in the cell: the same elements
 * are moved, still inside their row, so their handlers, confirmations and
 * permission checks do not change.
 *
 * Which columns: a heading called Action(s), Manage or Options, also when it
 * is only for screen readers; or a last column with no heading that holds
 * buttons. In any other column only small buttons (btn-sm) move, for example
 * View and Download under "Files". Cards and lists take part when the element around their buttons is
 * marked data-row-menu; a value, as in data-row-menu="Export", names the button. Left as they are: cells with a field to fill in, tables
 * marked data-no-row-menu, and browsers without the popover feature.
 *
 * Export and import buttons outside tables go behind three dots in the same way,
 * on every page and without extra markup: see EXCHANGE below. Buttons next to
 * each other share one menu. Mark an element data-no-export-menu to keep its
 * buttons as they are, for example where the download is a step of the page.
 */
(function () {
    'use strict';
    if (!('popover' in HTMLElement.prototype)) return;

    var main = document.querySelector('.main-content') || document.body;
    var serial = 0;
    var ACTION = 'a[href], a[onclick], button, input[type="submit"], input[type="button"], [role="button"]';
    var SKIP = '.modal, dialog, [role="dialog"], template, script, style, .ra-btn, .ra-menu';
    var FIELD = 'select, textarea, input:not([type="hidden"]):not([type="submit"]):not([type="button"])';
    var ICONS = {
        'eye': 'View', 'pen': 'Edit', 'edit': 'Edit', 'pencil': 'Edit', 'pen-to-square': 'Edit', 'trash': 'Delete', 'trash-alt': 'Delete',
        'trash-can': 'Delete', 'print': 'Print', 'download': 'Download', 'file-pdf': 'PDF', 'check': 'Approve', 'times': 'Reject',
        'xmark': 'Reject', 'envelope': 'Email', 'paper-plane': 'Send', 'copy': 'Copy', 'key': 'Reset password'
    };

    /** The separate actions of a cell: links, buttons, whole forms and fold-outs. */
    function collect(node, out) {
        Array.prototype.forEach.call(node.children, function (el) {
            if (el.matches(SKIP) || el.hidden || el.style.display === 'none') return;
            if (el.matches('form, details') || el.matches(ACTION)) out.push(el);
            else collect(el, out);
        });
        return out;
    }

    /** Icon-only buttons need words in a menu. */
    function label(el) {
        var seen = el.cloneNode(true);
        seen.querySelectorAll('.sr-only, .visually-hidden').forEach(function (x) { x.remove(); });
        if (el.tagName === 'INPUT' || seen.textContent.trim() !== '') return;
        var icon = el.querySelector('[class*="fa-"]');
        var known = icon && Array.prototype.map.call(icon.classList, function (c) { return ICONS[c.replace(/^fa-/, '')]; }).filter(Boolean)[0];
        var words = el.getAttribute('title') || el.getAttribute('data-bs-original-title') || el.textContent.trim() || el.getAttribute('aria-label') || known || 'Open';
        var span = document.createElement('span');
        span.className = 'ra-label';
        span.textContent = words;
        el.appendChild(span);
    }

    function dress(unit) {
        var items = unit.matches(ACTION) ? [unit] : Array.prototype.slice.call(unit.querySelectorAll(ACTION));
        items.forEach(function (el) {
            label(el);
            if (/danger|delete/.test(el.className) || el.querySelector('.fa-trash, .fa-trash-alt, .fa-trash-can')) el.classList.add('ra-danger');
        });
    }

    /** Hide what is left of the old button row: empty wrappers and "|" separators. */
    function tidy(cell) {
        Array.prototype.forEach.call(cell.childNodes, function (n) {
            if (n.nodeType === 3 && /^[\s|\/\u00b7-]+$/.test(n.nodeValue)) n.nodeValue = '';
            else if (n.nodeType === 1 && !n.matches(SKIP) && !n.matches('input, img, br')) {
                tidy(n);
                if (!n.textContent.trim() && !n.querySelector('i, img, input, form')) n.classList.add('ra-empty');
            }
        });
    }

    function place(button, menu) {
        var b = button.getBoundingClientRect();
        var w = menu.offsetWidth, h = menu.offsetHeight, vw = document.documentElement.clientWidth, vh = window.innerHeight;
        var top = b.bottom + 4;
        if (top + h > vh - 8 && b.top - h - 4 > 8) top = b.top - h - 4;
        menu.style.top = Math.max(8, Math.min(top, vh - h - 8)) + 'px';
        // Ends under the button, or starts there when it would slide over the sidebar.
        var left = b.right - w < Math.max(8, main.getBoundingClientRect().left) ? b.left : b.right - w;
        menu.style.left = Math.max(8, Math.min(left, vw - w - 8)) + 'px';
    }

    /** One plain link or a fold-out arrow under an empty heading is not an action menu. */
    function lone(unit) {
        return !unit.matches('.btn, button, form, input') || unit.hasAttribute('aria-expanded');
    }

    function convert(cell, named) {
        if (cell.querySelector('.ra-btn')) return true;
        var units = collect(cell, []);
        if (!units.length || (!named && units.length === 1 && lone(units[0]))) return false;
        var field = Array.prototype.some.call(cell.querySelectorAll(FIELD), function (f) { return !f.closest('details, .modal, dialog'); });
        if (field) return false;

        build(cell, units, cell.getAttribute('data-row-menu'));
        return true;
    }

    /** Move the units into a menu in cell, opened by a three-dot button. */
    function build(cell, units, name) {
        var id = 'rowActions' + (++serial);
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'ra-btn';
        button.title = name || 'Actions';
        button.setAttribute('aria-label', name || 'Actions for this row');
        button.setAttribute('popovertarget', id);
        button.innerHTML = '<i class="fas fa-ellipsis-vertical" aria-hidden="true"></i>';

        var menu = document.createElement('div');
        menu.id = id;
        menu.className = 'ra-menu';
        menu.setAttribute('popover', 'auto');
        units.forEach(function (u) { dress(u); menu.appendChild(u); });
        tidy(cell);
        cell.appendChild(button);
        cell.appendChild(menu);

        // Rows that open on click must not open when the dots or the menu's edge are clicked.
        button.addEventListener('click', function (e) { e.stopPropagation(); });
        menu.addEventListener('click', function (e) { if (e.target === menu) e.stopPropagation(); });
        menu.addEventListener('beforetoggle', function (e) {
            if (e.newState === 'open') requestAnimationFrame(function () { place(button, menu); });
        });
        // Close once something is chosen, after its own handler has run.
        menu.addEventListener('click', function (e) {
            if (e.target.closest(ACTION)) setTimeout(function () { if (menu.matches(':popover-open')) menu.hidePopover(); }, 0);
        }, true);
        menu.addEventListener('keydown', function (e) {
            if ((e.key !== 'ArrowDown' && e.key !== 'ArrowUp') || e.target.matches(FIELD)) return;
            var items = Array.prototype.filter.call(menu.querySelectorAll(ACTION), function (x) { return x.offsetParent !== null && !x.disabled; });
            var at = items.indexOf(document.activeElement) + (e.key === 'ArrowDown' ? 1 : -1);
            if (items.length) { e.preventDefault(); items[(at + items.length) % items.length].focus(); }
        });
    }

    /* Words on a button that exports or imports. "Print", "Open PDF", "Signed PDF" and "Save and generate" are something else. */
    var EXCHANGE = /^(?:(?:csv|excel|xlsx|pdf)\b|(?:export|import)\b|summary pdf$|template$|bulk (?:import|upload)\b|(?:download|upload)\b.*\b(?:csv|excel|xlsx|pdf|template)\b)/i;
    var IMPORTS = /\b(?:import|upload|template)\b/i;
    var KEEP = 'table, .modal, dialog, [role="dialog"], [role="menu"], [role="tablist"], nav, .ra-menu, .empty-state, [data-no-export-menu], [data-row-menu]';

    function words(el) { return el.textContent.replace(/\s+/g, ' ').trim(); }

    function exchangeMenus() {
        var groups = [];
        main.querySelectorAll('button, a[class*="btn"], a[class*="button"]').forEach(function (el) {
            var text = words(el);
            if (!EXCHANGE.test(text) || el.closest(KEEP)) return;
            // The button that sends an import form stays in view.
            if (el.form && el.type === 'submit' && IMPORTS.test(text)) return;
            var group = groups.filter(function (g) { return g.parent === el.parentNode; })[0];
            if (!group) groups.push(group = { parent: el.parentNode, units: [] });
            group.units.push(el);
        });
        groups.forEach(function (g) {
            var brings = g.units.some(function (u) { return IMPORTS.test(words(u)); });
            var sends = g.units.some(function (u) { return !IMPORTS.test(words(u)); });
            var box = document.createElement('span');
            box.className = 'export-menu';
            // Last in a row of buttons; anywhere else it stays where the buttons were.
            var last = g.units[g.units.length - 1], after = last.nextElementSibling, row = true;
            for (; after; after = after.nextElementSibling) row = row && after.matches('a, button');
            g.parent.insertBefore(box, row ? null : g.units[0]);
            g.units.forEach(function (u) {
                // "CSV" alone says too little in a menu.
                var short = /^(?:csv|excel|pdf)(?: \(.*\))?$/i.test(words(u)) ? 'Export ' : (/^template$/i.test(words(u)) ? 'Download ' : '');
                if (short) {
                    var walk = document.createTreeWalker(u, NodeFilter.SHOW_TEXT), n;
                    while ((n = walk.nextNode())) {
                        if (n.nodeValue.trim() !== '') { n.nodeValue = ' ' + short + n.nodeValue.trim(); break; }
                    }
                }
            });
            build(box, g.units, brings && sends ? 'Import and export' : (brings ? 'Import' : 'Export'));
            // A red PDF button is not a warning here.
            g.units.forEach(function (u) { u.classList.remove('ra-danger'); });
        });
    }

    /** A cell outside the Actions column whose actions are all small buttons. */
    function buttonsOnly(cell) {
        if (cell.querySelector('.ra-btn, [data-row-menu]')) return false;
        var units = collect(cell, []);
        return units.length > 0 && units.every(function (u) {
            var items = u.matches(ACTION) ? [u] : Array.prototype.slice.call(u.querySelectorAll(ACTION));
            return !u.matches('details') && items.length > 0 && items.every(function (el) {
                return el.classList.contains('btn-sm') && !el.hasAttribute('aria-expanded') && !el.hasAttribute('aria-pressed');
            });
        });
    }

    function run(table) {
        if (table.closest('[data-no-row-menu], .fc') || !table.tHead) return;
        Array.prototype.forEach.call(table.tHead.rows, function (head) {
            Array.prototype.forEach.call(head.cells, function (th, i) {
                var text = th.textContent.replace(/\s+/g, ' ').trim();
                var named = /^(actions?|manage|options)$/i.test(text);
                var blank = text === '' && i > 0 && i === head.cells.length - 1 && !th.children.length;
                if (!named && !blank) return;
                var done = false;
                Array.prototype.forEach.call(table.tBodies, function (body) {
                    Array.prototype.forEach.call(body.rows, function (row) {
                        if (row.cells.length === head.cells.length && row.cells[i].tagName === 'TD') done = convert(row.cells[i], named) || done;
                    });
                });
                if (done) {
                    th.classList.add('ra-col');
                    var col = table.querySelectorAll(':scope > colgroup > col')[i];
                    if (col) col.style.width = '64px';
                }
            });
            Array.prototype.forEach.call(table.tBodies, function (body) {
                Array.prototype.forEach.call(body.rows, function (row) {
                    if (row.cells.length !== head.cells.length) return;
                    Array.prototype.forEach.call(row.cells, function (cell) {
                        if (cell.tagName === 'TD' && buttonsOnly(cell)) convert(cell, true);
                    });
                });
            });
        });
    }

    function runAll() {
        main.querySelectorAll('table').forEach(run);
        main.querySelectorAll('[data-row-menu]').forEach(function (box) { convert(box, true); });
    }
    runAll();
    exchangeMenus();

    // Rows and cards a page adds or redraws later.
    if ('MutationObserver' in window) {
        var queued = false;
        new MutationObserver(function (changes) {
            if (queued || !changes.some(function (c) {
                return Array.prototype.some.call(c.addedNodes, function (n) {
                    return n.nodeType === 1 && !n.matches('.ra-btn, .ra-menu') && (n.closest('table, [data-row-menu]') || n.querySelector('table, [data-row-menu]'));
                });
            })) return;
            queued = true;
            requestAnimationFrame(function () { queued = false; runAll(); });
        }).observe(main, { childList: true, subtree: true });
    }

    // The menu is fixed to the screen, so it closes when the page moves under it.
    function closeOpen(e) {
        var open = document.querySelector('.ra-menu:popover-open');
        if (!open || (e.target.nodeType === 1 && open.contains(e.target)) || open.querySelector(':focus:is(input, textarea, select)')) return;
        open.hidePopover();
    }
    window.addEventListener('scroll', closeOpen, true);
    window.addEventListener('resize', closeOpen);
})();
