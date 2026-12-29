<?php
/*
 * Tabs inside one page. Include once, after the markup:
 *
 *   <div class="tab-shell" data-page-tabs="donors">
 *     <div class="tab-nav" role="tablist" aria-label="...">
 *       <button type="button" role="tab" class="tab-btn active" aria-controls="tab-a" aria-selected="true">A</button>
 *     </div>
 *     <div class="tab-panels"><section class="tab-panel active" id="tab-a" role="tabpanel">...</section></div>
 *   </div>
 *
 * The chosen tab is remembered for the browser tab, so saving or filtering
 * (which reloads the page) comes back to it. data-page-tabs-fixed opens the
 * tab the server marked active instead.
 *
 * Shorter: mark the parts of a page and the tabs are made from them. Parts with
 * the same name share a tab; with one name only, nothing changes.
 *
 *   <div class="page-stack" data-tab-group="kpi-12">
 *     <div class="card" data-tab-name="Results">...</div>
 *
 * data-tab-default="Name" is opened when nothing is remembered, and
 * data-tab-open="Name" always. A link to #something opens the tab it is in, an
 * invalid field opens its tab, and printing shows every part.
 */
?>
<style>
.tab-group > .tab-panel.active { display: grid; gap: 20px; grid-template-columns: minmax(0, 1fr); }
.tab-group { display: grid; gap: 20px; grid-template-columns: minmax(0, 1fr); }
.tab-group > .tab-nav { margin: 0; overflow-x: auto; position: relative; }
.tab-group > .tab-nav .tab-btn { white-space: nowrap; flex: 0 0 auto; margin-bottom: 0; }
body .main-content .tab-group > .tab-panel { padding: 0; }
form > .tab-group, .tab-group .tab-group { margin-bottom: 16px; }
@media print {
    .tab-group > .tab-nav { display: none !important; }
    .tab-group, .tab-group > .tab-panel { display: block !important; }
}
</style>
<script>
document.querySelectorAll('[data-tab-group]').forEach(function (group, g) {
    const parts = Array.from(group.querySelectorAll(':scope > [data-tab-name]'));
    const names = Array.from(new Set(parts.map(function (p) { return p.dataset.tabName; })));
    if (names.length < 2) return;
    const shell = document.createElement('div');
    shell.className = 'tab-group';
    shell.dataset.pageTabs = group.dataset.tabGroup;
    const nav = document.createElement('div');
    nav.className = 'tab-nav';
    nav.setAttribute('role', 'tablist');
    shell.append(nav);
    group.insertBefore(shell, parts[0]);
    const first = names.includes(group.dataset.tabOpen) ? group.dataset.tabOpen : names.includes(group.dataset.tabDefault) ? group.dataset.tabDefault : names[0];
    if (first === group.dataset.tabOpen) shell.setAttribute('data-page-tabs-fixed', '');
    names.forEach(function (name, n) {
        const id = 'tabs-' + g + '-' + n;
        const tab = document.createElement('button');
        tab.type = 'button';
        tab.className = 'tab-btn' + (name === first ? ' active' : '');
        tab.id = id + '-tab';
        tab.setAttribute('role', 'tab');
        tab.setAttribute('aria-controls', id);
        tab.textContent = name;
        nav.append(tab);
        const panel = document.createElement('div');
        panel.className = 'tab-panel';
        panel.id = id;
        panel.setAttribute('role', 'tabpanel');
        panel.setAttribute('aria-labelledby', tab.id);
        parts.filter(function (p) { return p.dataset.tabName === name; }).forEach(function (p) { panel.append(p); });
        shell.append(panel);
    });
});
document.querySelectorAll('[data-page-tabs]').forEach(function (shell) {
    const tabs = Array.from(shell.querySelectorAll(':scope > .tab-nav [role="tab"]'));
    const key = 'ims-tab-' + shell.dataset.pageTabs;
    const panelId = function (tab) { return tab.getAttribute('aria-controls'); };
    const show = function (tab) {
        tabs.forEach(function (t) {
            const on = t === tab;
            t.classList.toggle('active', on);
            t.setAttribute('aria-selected', on ? 'true' : 'false');
            t.tabIndex = on ? 0 : -1;
            document.getElementById(panelId(t)).classList.toggle('active', on);
        });
        const bar = tab.parentElement; // on phones the bar scrolls sideways
        bar.scrollLeft = tab.offsetLeft - (bar.clientWidth - tab.offsetWidth) / 2;
        try { sessionStorage.setItem(key, panelId(tab)); } catch (e) { /* storage blocked */ }
    };
    tabs.forEach(function (tab, i) {
        tab.addEventListener('click', function () { show(tab); });
        tab.addEventListener('keydown', function (ev) {
            const step = ev.key === 'ArrowRight' ? 1 : ev.key === 'ArrowLeft' ? -1 : 0;
            if (!step) return;
            ev.preventDefault();
            const next = tabs[(i + step + tabs.length) % tabs.length];
            show(next);
            next.focus();
        });
    });
    let saved = null;
    try { saved = sessionStorage.getItem(key); } catch (e) { /* storage blocked */ }
    const remembered = shell.hasAttribute('data-page-tabs-fixed') ? null : tabs.find(function (t) { return panelId(t) === saved; });
    show(remembered || tabs.find(function (t) { return t.classList.contains('active'); }) || tabs[0]);
});
(function () {
    const reveal = function (el) {
        for (let p = el && el.closest('.tab-panel'); p; p = p.parentElement.closest('.tab-panel')) {
            const tab = document.querySelector('[role="tab"][aria-controls="' + p.id + '"]');
            if (tab && !p.classList.contains('active')) tab.click();
        }
    };
    window.imsRevealTab = reveal; // before focusing a field that may be on a hidden tab
    const fromHash = function () {
        const el = location.hash.length > 1 ? document.getElementById(decodeURIComponent(location.hash.slice(1))) : null;
        if (el && el.closest('.tab-group')) { reveal(el); el.scrollIntoView({ block: 'center' }); }
    };
    // The browser cannot point at a field on a hidden tab.
    document.addEventListener('invalid', function (ev) { reveal(ev.target); }, true);
    window.addEventListener('hashchange', fromHash);
    // Links inside the page are scrolled to by main.js: open the tab before that.
    document.addEventListener('click', function (ev) {
        const link = ev.target.closest('a[href^="#"]');
        const el = link && document.getElementById(link.getAttribute('href').slice(1));
        if (el && el.closest('.tab-group')) reveal(el);
    }, true);
    fromHash();
})();
</script>
