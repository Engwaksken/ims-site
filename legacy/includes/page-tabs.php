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
 */
?>
<script>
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
</script>
