/* Opens a document in Word, Excel or PowerPoint on the computer, to read (includes/office-open.php)
   or to edit and save straight back (includes/office-edit.php). */
(function () {
    'use strict';

    // Phones and tablets open a downloaded file in their own app already.
    var ua = navigator.userAgent;
    var supported = /Windows NT|Macintosh/.test(ua) && !(/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);

    function start(id, action, command) {
        return fetch('/includes/documents-handler.php?action=' + action + '&id=' + encodeURIComponent(id), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { throw new Error('The file could not be opened. Refresh the page and try again.'); })
            .then(function (d) {
                if (!d.ok) throw new Error(d.error);
                window.location.href = d.scheme + ':' + command + '|u|' + window.location.origin + d.path;
                return d.app;
            });
    }

    function open(id) { return start(id, 'office_link', 'ofv'); }
    function edit(id) { return start(id, 'office_edit_link', 'ofe'); }

    window.imsOffice = { supported: supported, open: open, edit: edit };

    if (!supported) return;
    document.querySelectorAll('[data-office-open], [data-office-edit]').forEach(function (btn) {
        btn.hidden = false;
        btn.addEventListener('click', function () {
            (btn.dataset.officeEdit ? edit(btn.dataset.officeEdit) : open(btn.dataset.officeOpen)).catch(function (e) { btn.textContent = e.message; btn.disabled = true; });
        });
    });
})();
