/* Summary tab of the Executive and Board dashboards: copy, present, chart tips. */
(function () {
    const box = document.getElementById('odSummary');
    const present = document.getElementById('odPresent');
    const copy = document.getElementById('odCopy');

    // For browsers that refuse the clipboard API.
    const oldCopy = function (words) {
        const area = document.createElement('textarea');
        area.value = words;
        area.style.cssText = 'position:fixed;opacity:0';
        box.append(area);
        area.select();
        const ok = document.execCommand('copy');
        area.remove();
        return ok;
    };
    copy.addEventListener('click', async function () {
        const words = Array.from(document.querySelectorAll('#odWords h4, #odWords li, #odWords p'))
            .map(function (el) { return el.tagName === 'LI' ? '- ' + el.textContent : el.textContent; }).join('\n');
        let done = true;
        try { await navigator.clipboard.writeText(words); } catch (e) { done = oldCopy(words); }
        copy.lastChild.textContent = done ? ' Copied' : ' Could not copy';
        setTimeout(function () { copy.lastChild.textContent = ' Copy'; }, 2000);
    });

    // Fills the window by itself; real full screen is added where it is allowed.
    const setPresenting = function (on) {
        box.classList.toggle('is-presenting', on);
        document.documentElement.classList.toggle('od-presenting', on);
        present.lastElementChild.textContent = on ? 'Close' : 'Present';
        if (on && box.requestFullscreen) box.requestFullscreen().catch(function () { /* the window is filled anyway */ });
        if (!on && document.fullscreenElement) document.exitFullscreen();
    };
    present.addEventListener('click', function () { setPresenting(!box.classList.contains('is-presenting')); });
    document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape' && box.classList.contains('is-presenting')) setPresenting(false); });
    box.addEventListener('click', function (ev) { if (ev.target.closest('a[href^="#"]') && box.classList.contains('is-presenting')) setPresenting(false); });
    document.addEventListener('fullscreenchange', function () { if (!document.fullscreenElement) setPresenting(false); });

    const tip = document.createElement('div');
    tip.className = 'ch-tip';
    tip.hidden = true;
    box.append(tip); // inside, so it also shows full screen
    const show = function (mark, x, y) {
        tip.textContent = mark.dataset.tip;
        tip.hidden = false;
        tip.style.left = Math.max(8, Math.min(x + 12, innerWidth - tip.offsetWidth - 8)) + 'px';
        tip.style.top = Math.max(8, y - tip.offsetHeight - 10) + 'px';
    };
    box.querySelectorAll('[data-tip]').forEach(function (mark) {
        mark.querySelector('title').remove(); // the browser's own tip would show twice
        mark.setAttribute('aria-label', mark.dataset.tip);
        mark.addEventListener('pointermove', function (ev) { show(mark, ev.clientX, ev.clientY); });
        mark.addEventListener('pointerleave', function () { tip.hidden = true; });
        mark.addEventListener('focus', function () { const r = mark.getBoundingClientRect(); show(mark, r.left + r.width / 2, r.top + r.height / 3); });
        mark.addEventListener('blur', function () { tip.hidden = true; });
    });
})();
