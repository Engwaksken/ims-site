/*
 * E-Signatures (legacy/esign.php)
 *  - Draft form: ordered recipient list, PDF normalisation with pdf-lib
 *    (re-saved without object streams so the server-side stamper can read it).
 *  - Viewer: renders the PDF with pdf.js and overlays fields.
 *      prepare: click to place Signature / Name / Date fields per recipient,
 *               drag to move, corner to resize, x to remove.
 *      sign:    your fields are highlighted and preview your signature.
 *      view:    signed fields show signatures (or the stamped final PDF).
 *  - Signature pad: profile signature, draw, or upload.
 */
(function () {
    'use strict';

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text != null) node.textContent = text;
        return node;
    }

    /* ------------------------------------------------------------------
     * Draft form
     * ---------------------------------------------------------------- */
    function initDraftForm(form) {
        var list = document.getElementById('esgRecipients');
        var pick = document.getElementById('esgPersonPick');
        var search = document.getElementById('esgPersonSearch');
        var addBtn = document.getElementById('esgAddPerson');
        var fileInput = document.getElementById('esgFile');
        var fileInfo = document.getElementById('esgFileInfo');
        var pageCount = document.getElementById('esgPageCount');
        var titleInput = document.getElementById('esgTitle');
        var submit = document.getElementById('esgDraftSubmit');
        var people = {};
        var processing = false;

        Array.prototype.forEach.call(pick.options, function (o) {
            if (o.value) people[o.value] = { name: o.dataset.name, meta: o.dataset.meta, group: o.dataset.group || 'staff' };
        });

        function renumber() {
            Array.prototype.forEach.call(list.children, function (li, i) {
                li.querySelector('.esg-rec-num').textContent = String(i + 1);
                li.querySelector('[data-up]').disabled = i === 0;
                li.querySelector('[data-down]').disabled = i === list.children.length - 1;
            });
            if (!list.children.length) {
                var empty = el('li', 'esg-rec-empty', 'Nobody added yet. Choose a person below.');
                list.appendChild(empty);
            }
        }

        // entry: {user_id, role} for an IMS user, or {user_id: 0, name, email, role} for an outside signer.
        // Every row posts all four arrays so they stay aligned by index.
        function add(entry) {
            var userId = String(entry.user_id || 0);
            var external = userId === '0';
            var role = entry.role || 'Signer';
            var name = external ? entry.name : (people[userId] && people[userId].name);
            if (!name) return;
            var key = external ? 'e:' + String(entry.email).toLowerCase() : 'u:' + userId;
            var exists = Array.prototype.some.call(list.querySelectorAll('.esg-rec'), function (li) { return li.dataset.key === key; });
            if (exists) {
                alertInline('That person is already in the signing order.');
                return;
            }
            var empty = list.querySelector('.esg-rec-empty');
            if (empty) empty.remove();

            var li = el('li', 'esg-rec' + (external ? ' is-external' : ''));
            li.dataset.key = key;
            li.appendChild(el('span', 'esg-rec-num'));
            var who = el('div', 'esg-rec-who');
            var whoName = el('strong', '', name);
            who.appendChild(whoName);
            if (!external && people[userId].group === 'member') {
                whoName.appendChild(document.createTextNode(' '));
                whoName.appendChild(el('span', 'esg-tag is-member', 'Member'));
            }
            who.appendChild(el('span', 'cell-muted', external ? entry.email + ' | outside signer (email link)' : (people[userId].meta || '')));
            li.appendChild(who);

            [['recipient_user[]', external ? 'ext' : userId], ['recipient_name[]', external ? name : ''], ['recipient_email[]', external ? entry.email : '']].forEach(function (pair) {
                var hidden = el('input');
                hidden.type = 'hidden';
                hidden.name = pair[0];
                hidden.value = pair[1];
                li.appendChild(hidden);
            });

            var select = el('select', 'form-control esg-rec-role');
            select.name = 'recipient_role[]';
            select.setAttribute('aria-label', 'Role of ' + name);
            ['Signer', 'Approver'].forEach(function (r) {
                var o = el('option', '', r === 'Signer' ? 'Needs to sign' : 'Needs to approve');
                o.value = r;
                if (r === role) o.selected = true;
                select.appendChild(o);
            });
            li.appendChild(select);

            var tools = el('div', 'esg-rec-tools');
            [['up', 'fa-arrow-up', 'Move up'], ['down', 'fa-arrow-down', 'Move down'], ['remove', 'fa-xmark', 'Remove']].forEach(function (t) {
                var b = el('button', 'btn btn-sm btn-soft');
                b.type = 'button';
                b.setAttribute('data-' + t[0], '');
                b.setAttribute('aria-label', t[2] + ' ' + name);
                b.innerHTML = '<i class="fas ' + t[1] + '" aria-hidden="true"></i>';
                tools.appendChild(b);
            });
            li.appendChild(tools);
            list.appendChild(li);
            renumber();
        }

        var inlineMsg = null;
        function alertInline(text) {
            if (!inlineMsg) {
                inlineMsg = el('p', 'form-hint esg-error');
                inlineMsg.setAttribute('role', 'alert');
                list.parentNode.appendChild(inlineMsg);
            }
            inlineMsg.textContent = text;
        }

        list.addEventListener('click', function (e) {
            var btn = e.target.closest('button');
            if (!btn) return;
            var li = btn.closest('li');
            if (btn.hasAttribute('data-remove')) li.remove();
            else if (btn.hasAttribute('data-up') && li.previousElementSibling) list.insertBefore(li, li.previousElementSibling);
            else if (btn.hasAttribute('data-down') && li.nextElementSibling) list.insertBefore(li.nextElementSibling, li);
            renumber();
        });

        addBtn.addEventListener('click', function () {
            if (!pick.value) {
                alertInline('Choose a person first.');
                return;
            }
            add({ user_id: pick.value, role: 'Signer' });
            pick.value = '';
            search.value = '';
            filter();
        });

        /* Staff / Members switch: the list and the search only cover the chosen group. */
        var groupRadios = document.querySelectorAll('[data-people-group]');
        function currentGroup() {
            var on = document.querySelector('[data-people-group]:checked');
            return on ? on.value : 'staff';
        }
        var searchHints = { staff: 'Type to filter staff...', member: 'Type to filter members...' };
        function filter() {
            var term = search.value.trim().toLowerCase();
            var group = currentGroup();
            var first = null;
            Array.prototype.forEach.call(pick.options, function (o) {
                if (!o.value) return;
                var show = (o.dataset.group || 'staff') === group && (!term || o.textContent.toLowerCase().indexOf(term) !== -1);
                o.hidden = !show;
                o.disabled = !show;
                if (show && !first) first = o;
            });
            Array.prototype.forEach.call(pick.querySelectorAll('optgroup'), function (g) {
                var show = g.dataset.group === group;
                g.hidden = !show;
                g.disabled = !show;
            });
            var selected = pick.options[pick.selectedIndex];
            if (selected && selected.value && selected.disabled) pick.value = '';
            if (term && first) pick.value = first.value;
            search.placeholder = searchHints[group] || 'Type to filter people...';
            pick.options[0].textContent = group === 'member' ? 'Choose a member...' : 'Choose a staff member...';
        }
        Array.prototype.forEach.call(groupRadios, function (r) {
            r.addEventListener('change', function () {
                pick.value = '';
                filter();
                search.focus();
            });
        });
        filter();
        search.addEventListener('input', filter);
        search.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                addBtn.click();
            }
        });

        var extName = document.getElementById('esgExtName');
        var extEmail = document.getElementById('esgExtEmail');
        document.getElementById('esgAddExternal').addEventListener('click', function () {
            var name = extName.value.trim();
            var email = extEmail.value.trim();
            if (!name || !extEmail.checkValidity() || !email) {
                alertInline('Enter the full name and a valid email address of the outside signer.');
                return;
            }
            add({ user_id: 0, name: name, email: email, role: 'Signer' });
            extName.value = '';
            extEmail.value = '';
        });
        [extName, extEmail].forEach(function (input) {
            input.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    document.getElementById('esgAddExternal').click();
                }
            });
        });

        (window.ESIGN_FORM && window.ESIGN_FORM.recipients || []).forEach(add);
        renumber();

        // Normalise the PDF in the browser (keeps the content, rewrites the
        // file structure) and count its pages.
        fileInput.addEventListener('change', function () {
            var file = fileInput.files[0];
            fileInfo.textContent = '';
            if (!file) return;
            if (!/\.pdf$/i.test(file.name) && file.type !== 'application/pdf') {
                fileInfo.textContent = 'Only PDF files can be signed. Save the document as PDF first.';
                fileInput.value = '';
                return;
            }
            if (titleInput && !titleInput.value.trim()) {
                titleInput.value = file.name.replace(/\.pdf$/i, '').replace(/[_-]+/g, ' ').trim();
            }
            if (!window.PDFLib || typeof DataTransfer === 'undefined') return;
            processing = true;
            submit.disabled = true;
            fileInfo.textContent = 'Checking the PDF...';
            file.arrayBuffer().then(function (bytes) {
                return PDFLib.PDFDocument.load(bytes).then(function (doc) {
                    pageCount.value = String(doc.getPageCount());
                    return doc.save({ useObjectStreams: false }).then(function (out) {
                        var dt = new DataTransfer();
                        dt.items.add(new File([out], file.name, { type: 'application/pdf' }));
                        fileInput.files = dt.files;
                        fileInfo.textContent = doc.getPageCount() + ' page(s) ready.';
                    });
                });
            }).catch(function (err) {
                pageCount.value = '0';
                var encrypted = err && /encrypt/i.test(String(err.message || err));
                fileInfo.textContent = encrypted
                    ? 'This PDF is password-protected or encrypted. It can still be sent, but signatures will appear on the signing certificate rather than on the pages. Remove the protection for best results.'
                    : 'This PDF could not be checked in the browser; it will be uploaded as is.';
            }).then(function () {
                processing = false;
                submit.disabled = false;
            });
        });

        form.addEventListener('submit', function (e) {
            if (processing) {
                e.preventDefault();
                return;
            }
            if (!list.querySelector('.esg-rec')) {
                e.preventDefault();
                alertInline('Add at least one person to sign or approve.');
            }
        });
    }

    /* ------------------------------------------------------------------
     * Signature pad (same behaviour as the payment voucher pad)
     * ---------------------------------------------------------------- */
    function initSignBox(box, onChange) {
        var canvas = box.querySelector('[data-sign-canvas]');
        var preview = box.querySelector('[data-sign-preview]');
        var value = box.querySelector('[data-sign-value]');
        var useProfileInput = box.querySelector('[data-sign-use-profile]');
        var file = box.querySelector('[data-sign-file]');
        var hint = box.querySelector('[data-sign-hint]');
        var profile = box.dataset.profile || '';
        var context = canvas.getContext('2d');
        var drawing = false;
        var drawn = false;
        var current = '';

        context.lineWidth = 2.5;
        context.lineCap = 'round';
        context.strokeStyle = '#111827';

        function changed(src) {
            current = src || '';
            if (onChange) onChange(current);
        }

        function point(event) {
            var rect = canvas.getBoundingClientRect();
            return { x: (event.clientX - rect.left) * canvas.width / rect.width, y: (event.clientY - rect.top) * canvas.height / rect.height };
        }

        canvas.addEventListener('pointerdown', function (event) {
            drawing = true;
            canvas.setPointerCapture(event.pointerId);
            var p = point(event);
            context.beginPath();
            context.moveTo(p.x, p.y);
        });
        canvas.addEventListener('pointermove', function (event) {
            if (!drawing) return;
            var p = point(event);
            context.lineTo(p.x, p.y);
            context.stroke();
            drawn = true;
        });
        function endStroke() {
            if (!drawing) return;
            drawing = false;
            if (drawn) {
                value.value = canvas.toDataURL('image/png');
                useProfileInput.value = '0';
                changed(value.value);
            }
        }
        canvas.addEventListener('pointerup', endStroke);
        canvas.addEventListener('pointercancel', endStroke);

        function showImage(src, text) {
            preview.src = src || '';
            preview.style.display = src ? '' : 'none';
            canvas.style.display = 'none';
            hint.textContent = text;
        }

        function startDrawing() {
            context.clearRect(0, 0, canvas.width, canvas.height);
            drawn = false;
            value.value = '';
            useProfileInput.value = '0';
            file.value = '';
            preview.style.display = 'none';
            canvas.style.display = 'block';
            hint.textContent = 'Draw your signature in the box, or upload a PNG/JPEG image (max 2 MB).';
            changed('');
        }

        function useProfile() {
            if (!profile) {
                startDrawing();
                hint.textContent = 'No signature on your profile yet (My Profile > Certification). Draw or upload one.';
                return;
            }
            value.value = profile;
            useProfileInput.value = '1';
            file.value = '';
            showImage(profile, 'Your profile signature will be used. Draw or upload to use a different one.');
            changed(profile);
        }

        box.querySelector('[data-sign-profile]').addEventListener('click', useProfile);
        box.querySelector('[data-sign-draw]').addEventListener('click', startDrawing);
        box.querySelector('[data-sign-clear]').addEventListener('click', startDrawing);
        file.addEventListener('change', function () {
            if (!file.files.length) return;
            value.value = '';
            useProfileInput.value = '0';
            var url = URL.createObjectURL(file.files[0]);
            showImage(url, 'The uploaded image will be used as your signature.');
            changed(url);
        });

        useProfile();
        return {
            has: function () { return value.value !== '' || file.files.length > 0; },
            src: function () { return current; }
        };
    }

    /* ------------------------------------------------------------------
     * Viewer / field editor
     * ---------------------------------------------------------------- */
    function initViewer(cfg) {
        var pagesBox = document.getElementById('esgPages');
        var recipients = {};
        cfg.recipients.forEach(function (r) { recipients[r.id] = r; });
        var fields = cfg.fields.slice();
        var mode = cfg.mode;
        var pageEls = [];
        var mySignature = '';
        var defaults = { signature: [0.24, 0.055], name: [0.24, 0.03], date: [0.16, 0.03] };
        var labels = { signature: 'Signature', name: 'Name', date: 'Date signed' };

        if (!window.pdfjsLib) {
            pagesBox.innerHTML = '';
            pagesBox.appendChild(el('div', 'alert alert-warning', 'The PDF viewer could not load (no internet access to the viewer library?). Use the download buttons to open the document.'));
            return;
        }
        pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';

        function fieldText(f) {
            var r = recipients[f.recipient_id] || {};
            var signed = r.status === 'Signed';
            var mine = mode === 'sign' && f.recipient_id === cfg.me;
            if (f.kind === 'name') return (signed || mine) ? (mine ? cfg.myName : r.name) : '';
            if (f.kind === 'date') return signed ? r.date : (mine ? cfg.today : '');
            return '';
        }

        function drawField(f) {
            var host = pageEls[f.page - 1];
            if (!host) return;
            var r = recipients[f.recipient_id] || { color: '#64748b', name: '?' };
            var box = el('div', 'esg-field esg-field-' + f.kind);
            box.style.left = (f.x * 100) + '%';
            box.style.top = (f.y * 100) + '%';
            box.style.width = (f.w * 100) + '%';
            box.style.height = (f.h * 100) + '%';
            box.style.setProperty('--c', r.color);
            f.node = box;

            var signed = r.status === 'Signed';
            var mine = mode === 'sign' && f.recipient_id === cfg.me;
            var img = null;

            if (f.kind === 'signature' && (signed || mine)) {
                img = el('img');
                img.alt = 'Signature of ' + r.name;
                if (signed && cfg.signatures[f.recipient_id]) img.src = cfg.signatures[f.recipient_id];
                box.appendChild(img);
            }
            var text = fieldText(f);
            if (text) {
                var span = el('span', 'esg-field-text', text);
                box.appendChild(span);
            }

            if (mode === 'prepare') {
                box.classList.add('is-edit');
                box.appendChild(el('span', 'esg-field-label', labels[f.kind] + ' | ' + r.name));
                var del = el('button', 'esg-field-del', '');
                del.innerHTML = '<i class="fas fa-times" aria-hidden="true"></i>';
                del.type = 'button';
                del.setAttribute('aria-label', 'Remove field');
                box.appendChild(del);
                box.appendChild(el('span', 'esg-field-resize'));
                makeEditable(box, f, del);
            } else if (mine) {
                box.classList.add('is-mine');
                if (f.kind === 'signature') {
                    box.appendChild(el('span', 'esg-field-label', 'Sign here'));
                    box.tabIndex = 0;
                    box.addEventListener('click', function () {
                        document.getElementById('esgSignCard').scrollIntoView({ behavior: 'smooth', block: 'start' });
                    });
                }
            } else if (signed) {
                box.classList.add('is-signed');
            } else {
                box.classList.add('is-other');
                box.appendChild(el('span', 'esg-field-label', labels[f.kind] + ' | ' + r.name));
            }
            if (mine && f.kind === 'signature') f.img = img;
            host.overlay.appendChild(box);
        }

        function refreshMine() {
            fields.forEach(function (f) {
                if (f.img) {
                    f.img.src = mySignature || '';
                    f.img.style.display = mySignature ? '' : 'none';
                    f.node.classList.toggle('is-done', !!mySignature);
                }
            });
        }

        function makeEditable(box, f, del) {
            del.addEventListener('click', function (e) {
                e.stopPropagation();
                fields.splice(fields.indexOf(f), 1);
                box.remove();
                syncForm();
            });
            box.addEventListener('pointerdown', function (e) {
                if (e.target === del) return;
                e.preventDefault();
                e.stopPropagation();
                var resizing = e.target.classList.contains('esg-field-resize');
                var rect = box.parentNode.getBoundingClientRect();
                var start = { x: e.clientX, y: e.clientY, fx: f.x, fy: f.y, fw: f.w, fh: f.h };
                box.setPointerCapture(e.pointerId);
                box.classList.add('is-dragging');
                function move(ev) {
                    var dx = (ev.clientX - start.x) / rect.width;
                    var dy = (ev.clientY - start.y) / rect.height;
                    if (resizing) {
                        f.w = Math.min(1 - f.x, Math.max(0.03, start.fw + dx));
                        f.h = Math.min(1 - f.y, Math.max(0.015, start.fh + dy));
                    } else {
                        f.x = Math.min(1 - f.w, Math.max(0, start.fx + dx));
                        f.y = Math.min(1 - f.h, Math.max(0, start.fy + dy));
                    }
                    box.style.left = (f.x * 100) + '%';
                    box.style.top = (f.y * 100) + '%';
                    box.style.width = (f.w * 100) + '%';
                    box.style.height = (f.h * 100) + '%';
                }
                function up() {
                    box.classList.remove('is-dragging');
                    box.removeEventListener('pointermove', move);
                    box.removeEventListener('pointerup', up);
                    box.removeEventListener('pointercancel', up);
                    syncForm();
                }
                box.addEventListener('pointermove', move);
                box.addEventListener('pointerup', up);
                box.addEventListener('pointercancel', up);
            });
        }

        /* prepare: toolbar + form sync */
        var forSelect = document.getElementById('esgFieldFor');
        var kind = 'signature';
        function syncForm() {
            var input = document.getElementById('esgFieldsJson');
            if (!input) return;
            input.value = JSON.stringify(fields.map(function (f) {
                return { recipient_id: f.recipient_id, page: f.page, kind: f.kind,
                    x: +f.x.toFixed(5), y: +f.y.toFixed(5), w: +f.w.toFixed(5), h: +f.h.toFixed(5) };
            }));
            var missing = cfg.recipients.filter(function (r) {
                return !fields.some(function (f) { return f.recipient_id === r.id && f.kind === 'signature'; });
            }).map(function (r) { return r.name; });
            var summary = document.getElementById('esgFieldSummary');
            summary.textContent = fields.length + ' field(s) placed.' + (missing.length
                ? ' No signature field yet for: ' + missing.join(', ') + ' (they will sign on the certificate only).'
                : ' Everyone has a signature field.');
            var tally = document.getElementById('esgFieldTally');
            if (tally) {
                tally.textContent = fields.length + (fields.length === 1 ? ' field' : ' fields');
                tally.classList.toggle('is-warn', missing.length > 0);
                tally.title = missing.length ? 'No signature field yet for: ' + missing.join(', ') : 'Everyone has a signature field';
            }
            return missing;
        }
        if (mode === 'prepare') {
            document.querySelectorAll('[data-kind]').forEach(function (b) {
                b.addEventListener('click', function () {
                    kind = b.dataset.kind;
                    document.querySelectorAll('[data-kind]').forEach(function (o) {
                        o.classList.toggle('is-active', o === b);
                        o.setAttribute('aria-pressed', o === b ? 'true' : 'false');
                    });
                });
            });
            function colorSelect() {
                var opt = forSelect.options[forSelect.selectedIndex];
                forSelect.style.borderLeft = '6px solid ' + (opt ? opt.dataset.color : '#cbd5e1');
            }
            forSelect.addEventListener('change', colorSelect);
            colorSelect();
            var fieldsForm = document.getElementById('esgFieldsForm');
            fieldsForm.addEventListener('submit', function (e) {
                var missing = syncForm();
                var btn = e.submitter;
                if (!btn || btn.value !== 'send' || fieldsForm.dataset.confirmed === '1') {
                    delete fieldsForm.dataset.confirmed;
                    return;
                }
                e.preventDefault();
                var order = cfg.recipients.slice().sort(function (a, b) { return a.order - b.order; })
                    .map(function (r) { return r.name + (r.role === 'Approver' ? ' (approves)' : ' (signs)'); });
                esgConfirm({
                    title: 'Send for signature?',
                    icon: 'fa-paper-plane',
                    message: 'The first person is notified now, and each next person when the one before them signs:',
                    items: order,
                    warning: missing.length ? 'No signature field placed for ' + missing.join(', ') + '. They will sign on the signing certificate only.' : '',
                    ok: 'Send now',
                    cancel: 'Keep editing'
                }).then(function (yes) {
                    if (!yes) return;
                    fieldsForm.dataset.confirmed = '1';
                    submitWith(fieldsForm, btn);
                });
            });
            document.querySelectorAll('[data-submit-fields]').forEach(function (b) {
                b.addEventListener('click', function () {
                    var target = fieldsForm.querySelector('button[value="' + b.dataset.submitFields + '"]');
                    if (target) submitWith(fieldsForm, target);
                });
            });
        }

        function addFieldAt(pageNo, overlay, event) {
            var rect = overlay.getBoundingClientRect();
            var size = defaults[kind];
            var f = {
                recipient_id: parseInt(forSelect.value, 10),
                page: pageNo,
                kind: kind,
                w: size[0],
                h: size[1]
            };
            f.x = Math.min(1 - f.w, Math.max(0, (event.clientX - rect.left) / rect.width - f.w / 2));
            f.y = Math.min(1 - f.h, Math.max(0, (event.clientY - rect.top) / rect.height - f.h / 2));
            fields.push(f);
            drawField(f);
            syncForm();
        }

        /* sign: signature pad + checks */
        if (mode === 'sign') {
            var pad = initSignBox(document.querySelector('[data-sign-box]'), function (src) {
                mySignature = src;
                refreshMine();
            });
            document.getElementById('esgSignForm').addEventListener('submit', function (e) {
                if (!pad.has()) {
                    e.preventDefault();
                    document.getElementById('esgSignStatus').textContent = 'Add your signature first: use your profile signature, draw, or upload one.';
                }
            });
        }

        /* render */
        pdfjsLib.getDocument({ url: cfg.pdfUrl, withCredentials: true }).promise.then(function (pdf) {
            pagesBox.innerHTML = '';
            var chain = Promise.resolve();
            for (var n = 1; n <= pdf.numPages; n++) {
                (function (pageNo) {
                    chain = chain.then(function () {
                        return pdf.getPage(pageNo).then(function (page) {
                            var width = Math.min(pagesBox.clientWidth || 800, 1000);
                            var base = page.getViewport({ scale: 1 });
                            var scale = width / base.width;
                            var ratio = window.devicePixelRatio || 1;
                            var viewport = page.getViewport({ scale: scale * ratio });

                            var wrap = el('div', 'esg-page');
                            wrap.style.aspectRatio = base.width + ' / ' + base.height;
                            var canvas = el('canvas');
                            canvas.width = Math.floor(viewport.width);
                            canvas.height = Math.floor(viewport.height);
                            canvas.setAttribute('aria-label', 'Page ' + pageNo);
                            wrap.appendChild(canvas);
                            var overlay = el('div', 'esg-overlay');
                            wrap.appendChild(overlay);
                            wrap.appendChild(el('span', 'esg-page-no', 'Page ' + pageNo + ' of ' + pdf.numPages));
                            pagesBox.appendChild(wrap);
                            wrap.overlay = overlay;
                            pageEls[pageNo - 1] = wrap;

                            if (mode === 'prepare') {
                                overlay.classList.add('is-placing');
                                overlay.addEventListener('click', function (e) {
                                    if (e.target === overlay) addFieldAt(pageNo, overlay, e);
                                });
                            }
                            return page.render({ canvasContext: canvas.getContext('2d'), viewport: viewport }).promise;
                        });
                    });
                })(n);
            }
            return chain.then(function () {
                // Fields beyond the last page (should not happen) are dropped.
                fields = fields.filter(function (f) { return f.page <= pdf.numPages; });
                if (cfg.overlay !== false) fields.forEach(drawField);
                refreshMine();
                if (mode === 'prepare') syncForm();
                watchCurrentPage(pageEls, pdf.numPages);
                if (mode === 'sign') {
                    var first = fields.filter(function (f) { return f.recipient_id === cfg.me; })[0];
                    if (first && first.node) first.node.scrollIntoView({ block: 'center' });
                }
            });
        }).catch(function (err) {
            pagesBox.innerHTML = '';
            pagesBox.appendChild(el('div', 'alert alert-warning', 'The document could not be displayed (' + (err && err.message ? err.message : 'unknown error') + '). Use the download buttons to open it.'));
        });
    }

    /* ------------------------------------------------------------------
     * Custom confirmation dialog (replaces window.confirm)
     *   esgConfirm({title, message, items[], warning, ok, cancel, tone, icon})
     *   -> Promise<boolean>
     * Forms opt in with data-confirm (message), data-confirm-title,
     * data-confirm-ok, data-confirm-cancel, data-confirm-tone="danger",
     * data-confirm-icon. Validation listeners on the form run first; a
     * prevented submit never opens the dialog.
     * ---------------------------------------------------------------- */
    var dialogSeq = 0;
    function esgConfirm(opts) {
        return new Promise(function (resolve) {
            var id = 'esgDlg' + (++dialogSeq);
            var danger = opts.tone === 'danger';
            var previous = document.activeElement;
            var backdrop = el('div', 'esg-modal-backdrop');
            var box = el('div', 'esg-modal' + (danger ? ' is-danger' : ''));
            box.setAttribute('role', 'alertdialog');
            box.setAttribute('aria-modal', 'true');
            box.setAttribute('aria-labelledby', id + 't');
            box.setAttribute('aria-describedby', id + 'm');

            var icon = el('span', 'esg-modal-icon');
            var iconName = /^fa-[a-z0-9-]+$/.test(opts.icon || '') ? opts.icon : (danger ? 'fa-triangle-exclamation' : 'fa-circle-question');
            icon.innerHTML = '<i class="fas ' + iconName + '" aria-hidden="true"></i>';
            box.appendChild(icon);
            var title = el('h2', 'esg-modal-title', opts.title || 'Are you sure?');
            title.id = id + 't';
            box.appendChild(title);
            var body = el('div', 'esg-modal-body');
            body.id = id + 'm';
            if (opts.message) body.appendChild(el('p', '', opts.message));
            if (opts.items && opts.items.length) {
                var list = el('ol', 'esg-modal-list');
                opts.items.forEach(function (t) { list.appendChild(el('li', '', t)); });
                body.appendChild(list);
            }
            if (opts.warning) {
                var warn = el('p', 'esg-modal-warning');
                warn.innerHTML = '<i class="fas fa-circle-exclamation" aria-hidden="true"></i> ';
                warn.appendChild(document.createTextNode(opts.warning));
                body.appendChild(warn);
            }
            box.appendChild(body);

            var actions = el('div', 'esg-modal-actions');
            var cancel = el('button', 'btn btn-secondary', opts.cancel || 'Cancel');
            cancel.type = 'button';
            var ok = el('button', 'btn ' + (danger ? 'btn-danger' : 'btn-primary'), opts.ok || 'Continue');
            ok.type = 'button';
            actions.appendChild(cancel);
            actions.appendChild(ok);
            box.appendChild(actions);
            backdrop.appendChild(box);

            var done = false;
            function close(result) {
                if (done) return;
                done = true;
                document.removeEventListener('keydown', onKey, true);
                backdrop.classList.remove('is-open');
                document.body.classList.remove('esg-modal-lock');
                setTimeout(function () { backdrop.remove(); }, 160);
                if (previous && previous.focus) previous.focus();
                resolve(result);
            }
            function onKey(e) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    close(false);
                } else if (e.key === 'Tab') {
                    if (e.shiftKey && document.activeElement === cancel) { e.preventDefault(); ok.focus(); }
                    else if (!e.shiftKey && document.activeElement === ok) { e.preventDefault(); cancel.focus(); }
                    else if (document.activeElement !== cancel && document.activeElement !== ok) { e.preventDefault(); cancel.focus(); }
                }
            }
            cancel.addEventListener('click', function () { close(false); });
            ok.addEventListener('click', function () { close(true); });
            backdrop.addEventListener('mousedown', function (e) { if (e.target === backdrop) close(false); });
            document.addEventListener('keydown', onKey, true);

            document.body.appendChild(backdrop);
            document.body.classList.add('esg-modal-lock');
            requestAnimationFrame(function () { backdrop.classList.add('is-open'); });
            (danger ? cancel : ok).focus();
        });
    }
    window.esgConfirm = esgConfirm;

    function submitWith(form, button) {
        if (form.requestSubmit) {
            form.requestSubmit(button || undefined);
            return;
        }
        if (button && button.name) {
            var hidden = el('input');
            hidden.type = 'hidden';
            hidden.name = button.name;
            hidden.value = button.value;
            form.appendChild(hidden);
        }
        form.submit();
    }

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (e.defaultPrevented || !form.matches || !form.matches('[data-confirm], [data-confirm-title]')) return;
        if (form.dataset.confirmed === '1') {
            delete form.dataset.confirmed;
            return;
        }
        e.preventDefault();
        var submitter = e.submitter;
        esgConfirm({
            title: form.dataset.confirmTitle,
            message: form.dataset.confirm,
            ok: form.dataset.confirmOk,
            cancel: form.dataset.confirmCancel,
            tone: form.dataset.confirmTone,
            icon: form.dataset.confirmIcon
        }).then(function (yes) {
            if (!yes) return;
            form.dataset.confirmed = '1';
            submitWith(form, submitter);
        });
    });

    /* ------------------------------------------------------------------
     * Sticky toolbar: sits just under the site's sticky header, shows a
     * shadow once stuck; the page counter follows the page in view.
     * ---------------------------------------------------------------- */
    function stickyOffset() {
        var header = document.querySelector('.main-header');
        var top = 0;
        if (header && /sticky|fixed/.test(getComputedStyle(header).position)) top = header.getBoundingClientRect().height;
        document.documentElement.style.setProperty('--esg-sticky-top', Math.round(top) + 'px');
        return top;
    }
    if (document.getElementById('esgPages')) {
        stickyOffset();
        window.addEventListener('resize', stickyOffset);
    }
    var toolbar = document.getElementById('esgToolbar');
    if (toolbar) {
        var onScroll = function () {
            var top = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--esg-sticky-top')) || 0;
            toolbar.classList.toggle('is-stuck', window.scrollY > 0 && toolbar.getBoundingClientRect().top <= top + 1);
        };
        window.addEventListener('scroll', onScroll, { passive: true });
        onScroll();
    }

    function watchCurrentPage(pages, total) {
        var label = document.getElementById('esgPageNow');
        if (!label) return;
        if (!('IntersectionObserver' in window)) {
            label.textContent = total + (total === 1 ? ' page' : ' pages');
            return;
        }
        var ratios = {};
        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) { ratios[en.target.dataset.page] = en.intersectionRatio; });
            var best = 1, bestRatio = -1;
            Object.keys(ratios).forEach(function (k) {
                if (ratios[k] > bestRatio) { bestRatio = ratios[k]; best = +k; }
            });
            label.textContent = 'Page ' + best + ' of ' + total;
        }, { threshold: [0, 0.25, 0.5, 0.75, 1] });
        pages.forEach(function (p, i) {
            if (!p) return;
            p.dataset.page = String(i + 1);
            observer.observe(p);
        });
        label.textContent = 'Page 1 of ' + total;
    }

    /* ------------------------------------------------------------------
     * Detail page tabs (ARIA tabs, arrow keys, remembered in the URL hash)
     * and "Expand all / Collapse all" for <details> lists.
     * ---------------------------------------------------------------- */
    function initTabs(root) {
        var tabs = Array.prototype.slice.call(root.querySelectorAll('[role="tab"]'));
        if (!tabs.length) return;

        function select(tab, focus) {
            tabs.forEach(function (t) {
                var on = t === tab;
                t.setAttribute('aria-selected', on ? 'true' : 'false');
                t.tabIndex = on ? 0 : -1;
                var panel = document.getElementById(t.getAttribute('aria-controls'));
                if (panel) panel.hidden = !on;
            });
            if (focus) tab.focus();
            var hash = '#' + tab.dataset.tab;
            if (history.replaceState && location.hash !== hash) {
                history.replaceState(null, '', tab.dataset.tab === 'document' ? location.pathname + location.search : hash);
            }
        }

        tabs.forEach(function (tab, i) {
            tab.addEventListener('click', function () { select(tab, false); });
            tab.addEventListener('keydown', function (e) {
                var next = null;
                if (e.key === 'ArrowRight') next = tabs[(i + 1) % tabs.length];
                else if (e.key === 'ArrowLeft') next = tabs[(i - 1 + tabs.length) % tabs.length];
                else if (e.key === 'Home') next = tabs[0];
                else if (e.key === 'End') next = tabs[tabs.length - 1];
                if (next) {
                    e.preventDefault();
                    select(next, true);
                }
            });
        });

        var wanted = location.hash.replace('#', '');
        var initial = tabs.filter(function (t) { return t.dataset.tab === wanted; })[0];
        if (initial) select(initial, false);
    }

    document.querySelectorAll('[data-esg-tabs]').forEach(initTabs);

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-expand]');
        if (!btn) return;
        var scope = document.getElementById(btn.closest('[data-expand-scope]').dataset.expandScope);
        if (!scope) return;
        var open = btn.dataset.expand === 'open';
        scope.querySelectorAll('details').forEach(function (d) { d.open = open; });
    });

    var draft = document.getElementById('esgDraftForm');
    if (draft) initDraftForm(draft);
    if (window.ESIGN) initViewer(window.ESIGN);
})();
