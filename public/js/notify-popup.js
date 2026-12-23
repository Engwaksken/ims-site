/* On-screen pop-ups for new notifications while a page is open (also inside the phone app).
   Loaded by includes/header.php on signed-in pages: <script src="/js/notify-popup.js" data-user="ID">.
   What pops up follows My Profile > Notifications (the server only returns allowed ones). */
(function () {
    'use strict';
    var me = document.currentScript;
    var user = me && me.getAttribute('data-user');
    if (!user || !window.fetch) return;

    var KEY = 'ims-notify-last-' + user;
    var EVERY = 45000;
    var timer = null;
    var stack = null;

    function last() { return parseInt(localStorage.getItem(KEY) || '0', 10) || 0; }
    function remember(id) { if (id > last()) localStorage.setItem(KEY, String(id)); }

    function box() {
        if (stack) return stack;
        stack = document.createElement('div');
        stack.className = 'notify-popups';
        stack.setAttribute('role', 'status');
        stack.setAttribute('aria-live', 'polite');
        document.body.appendChild(stack);
        return stack;
    }

    function show(item) {
        var card = document.createElement('div');
        card.className = 'notify-popup';
        var title = document.createElement('strong');
        title.textContent = item.title || 'Notification';
        var text = document.createElement('p');
        text.textContent = item.message || '';
        var open = document.createElement('a');
        open.href = item.url || 'notifications';
        open.className = 'notify-popup-open';
        open.textContent = 'Open';
        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'notify-popup-close';
        close.setAttribute('aria-label', 'Dismiss');
        close.innerHTML = '<i class="fas fa-times" aria-hidden="true"></i>';
        close.addEventListener('click', function () { card.remove(); });
        card.appendChild(title);
        card.appendChild(text);
        card.appendChild(open);
        card.appendChild(close);
        box().appendChild(card);
        // Leave it up longer while the pointer or focus is on it.
        var hide = setTimeout(function () { card.remove(); }, 12000);
        card.addEventListener('mouseenter', function () { clearTimeout(hide); });
        card.addEventListener('focusin', function () { clearTimeout(hide); });
        while (box().children.length > 3) box().firstChild.remove();
    }

    function check() {
        var after = last();
        fetch('/notification-feed' + (after ? '?after=' + after : ''), { credentials: 'include', cache: 'no-store' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (!d || !d.signed_in) return;
                (d.items || []).forEach(function (it) { show(it); remember(it.id); });
                remember(d.latest_id || 0); // the first visit starts from now: no flood of old ones
            })
            .catch(function () { /* offline: try again later */ });
    }

    function start() {
        if (timer) return;
        check();
        timer = setInterval(function () { if (!document.hidden) check(); }, EVERY);
    }
    document.addEventListener('visibilitychange', function () { if (!document.hidden) check(); });
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
