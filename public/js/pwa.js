/* Installable app (see legacy/includes/pwa.php). Registers the service worker and shows
   every <button data-pwa-install hidden> once this browser can install the site as an app.
   Safari on iPhone/iPad has no install prompt, so there the button explains Share > Add to Home Screen. */
(function () {
    'use strict';
    if ('serviceWorker' in navigator && window.isSecureContext) {
        window.addEventListener('load', function () {
            navigator.serviceWorker.register('/push-sw.js', { scope: '/' }).catch(function () { /* stays a normal website */ });
        });
    }

    var standalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
    // Already running as the installed app, or inside the Flutter app (mobile/, adds IMSApp/ to its user agent).
    if (standalone || /IMSApp\//.test(navigator.userAgent || '')) return;

    var ua = navigator.userAgent || '';
    var isIos = /iphone|ipad|ipod/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    var deferred = null;

    function buttons() { return Array.prototype.slice.call(document.querySelectorAll('[data-pwa-install]')); }
    function show(on) { buttons().forEach(function (b) { b.hidden = !on; }); }

    function iosHint(btn) {
        var old = document.getElementById('pwaIosHint');
        if (old) { old.remove(); return; }
        var box = document.createElement('div');
        box.id = 'pwaIosHint';
        box.className = 'pwa-ios-hint';
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-label', 'Install this app');
        box.innerHTML = '<strong>Install this app</strong><span>Tap the <b>Share</b> button '
            + '<i class="fas fa-arrow-up-from-bracket" aria-hidden="true"></i> in Safari, then choose '
            + '<b>Add to Home Screen</b>.</span><button type="button" class="pwa-ios-hint-close" aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button>';
        document.body.appendChild(box);
        box.querySelector('button').addEventListener('click', function () { box.remove(); btn.focus(); });
        box.querySelector('button').focus();
    }

    window.addEventListener('beforeinstallprompt', function (e) {
        e.preventDefault(); // show our own button instead of the browser's mini bar
        deferred = e;
        show(true);
    });
    window.addEventListener('appinstalled', function () { deferred = null; show(false); });

    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('[data-pwa-install]') : null;
        if (!btn) return;
        e.preventDefault();
        if (deferred) {
            var prompt = deferred;
            deferred = null;
            prompt.prompt();
            prompt.userChoice.then(function (choice) { if (choice.outcome === 'accepted') show(false); });
        } else if (isIos) {
            iosHint(btn);
        }
    });

    if (isIos) {
        // Safari never fires beforeinstallprompt; offer the manual steps instead.
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { show(true); });
        else show(true);
    }
})();
