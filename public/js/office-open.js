/* Opens a document in Word, Excel or PowerPoint on the computer (includes/office-open.php). */
(function () {
    'use strict';

    // Phones and tablets open a downloaded file in their own app already.
    var ua = navigator.userAgent;
    var supported = /Windows NT|Macintosh/.test(ua) && !(/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);

    function open(id) {
        return fetch('/includes/documents-handler.php?action=office_link&id=' + encodeURIComponent(id), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { throw new Error('The file could not be opened. Refresh the page and try again.'); })
            .then(function (d) {
                if (!d.ok) throw new Error(d.error);
                window.location.href = d.scheme + ':ofv|u|' + window.location.origin + d.path;
                return d.app;
            });
    }

    window.imsOffice = { supported: supported, open: open };

    if (!supported) return;
    document.querySelectorAll('[data-office-open]').forEach(function (btn) {
        btn.hidden = false;
        btn.addEventListener('click', function () {
            open(btn.dataset.officeOpen).catch(function (e) { btn.textContent = e.message; btn.disabled = true; });
        });
    });
})();
