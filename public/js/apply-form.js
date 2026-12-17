/*
 * Public custom application form (legacy/apply-form.php):
 * section pages, "show only if" questions, required checks per page,
 * word counters, "Other" boxes, region -> district lists, and answers
 * saved in localStorage as they are typed (kept through errors, refreshes
 * and closed tabs until the form is submitted).
 * The server validates everything again.
 */
(function () {
    'use strict';

    var form = document.getElementById('afForm');
    if (!form) return;

    var pages = Array.prototype.slice.call(form.querySelectorAll('.af-page'));
    var key = form.getAttribute('data-key');
    var base = form.getAttribute('data-base') || '';
    var statusBox = document.getElementById('afAutosave');
    // Staff edit page: all sections at once, checked on the server only.
    var single = form.getAttribute('data-single') === '1';
    var current = Number(form.getAttribute('data-start-page') || 0);

    /* ---------- answers & conditions ---------- */

    /* The control that holds a question's answer (the district, not the region). */
    function mainInput(box) {
        return box.querySelector('[data-answer]') || box.querySelector('input:not(.af-other), select, textarea');
    }

    function answerOf(qid) {
        var box = form.querySelector('[data-qid="' + qid + '"]');
        if (!box || box.classList.contains('is-hidden')) return null;
        var page = box.closest('.af-page');
        if (page && page.getAttribute('data-cond-hidden') === '1') return null;
        var type = box.getAttribute('data-type');
        if (type === 'multi') {
            return Array.prototype.map.call(box.querySelectorAll('input[type=checkbox]:checked'), function (i) { return i.value; });
        }
        if (type === 'consent') {
            var c = box.querySelector('input[type=checkbox]');
            return c && c.checked ? 'Agreed' : '';
        }
        if (type === 'single') {
            var r = box.querySelector('input[type=radio]:checked');
            return r ? r.value : '';
        }
        var s = mainInput(box);
        return s ? s.value : '';
    }

    function matches(answer, expected) {
        if (answer == null) return false;
        return Array.isArray(answer) ? answer.indexOf(expected) !== -1 : answer === expected;
    }

    /* ---------- region first, then that region's districts ---------- */

    var districtLists = [];
    form.querySelectorAll('select[data-region-select]').forEach(function (sel) {
        var region = form.querySelector('select[data-region-for="' + sel.id + '"]');
        if (!region) return;
        var map = {};
        sel.querySelectorAll('optgroup').forEach(function (g) {
            map[g.label] = Array.prototype.map.call(g.querySelectorAll('option'), function (o) { return o.value; });
        });
        districtLists.push({
            sel: sel,
            region: region,
            map: map,
            other: !!sel.querySelector('option[value="__other__"]'),
            placeholder: sel.options[0] ? sel.options[0].textContent : 'Choose',
            shown: null
        });
    });

    function addOption(sel, value, text) {
        var o = document.createElement('option');
        o.value = value;
        o.textContent = text;
        sel.appendChild(o);
    }

    function syncDistricts() {
        districtLists.forEach(function (d) {
            var r = d.region.value;
            if (d.shown === r) return;
            var keep = d.sel.value;
            var list = r ? (d.map[r] || []) : [];
            d.sel.innerHTML = '';
            addOption(d.sel, '', r ? d.placeholder : 'Select a region first');
            list.forEach(function (v) { addOption(d.sel, v, v); });
            if (d.other) addOption(d.sel, '__other__', 'Other');
            d.sel.value = (list.indexOf(keep) !== -1 || (keep === '__other__' && d.other)) ? keep : '';
            d.shown = r;
        });
    }

    function applyConditions() {
        syncDistricts();
        // Pages first (a hidden section hides its questions), then questions in order.
        form.querySelectorAll('[data-show-q]').forEach(function (el) {
            var show = matches(answerOf(el.getAttribute('data-show-q')), el.getAttribute('data-show-v'));
            if (el.classList.contains('af-page')) {
                el.setAttribute('data-cond-hidden', show ? '0' : '1');
            } else {
                el.classList.toggle('is-hidden', !show);
                el.querySelectorAll('input, select, textarea').forEach(function (i) { i.disabled = !show; });
            }
        });
        // "Other" text boxes only when Other is chosen.
        form.querySelectorAll('.af-other').forEach(function (other) {
            var box = other.closest('.af-q');
            var on = false;
            var sel = box.querySelector('select[data-has-other="1"]');
            if (sel) on = sel.value === '__other__';
            var opt = box.querySelector('input[value="__other__"]');
            if (opt) on = opt.checked;
            other.classList.toggle('is-off', !on);
            if (sel) other.hidden = !on;
        });
        pairHalves();
        updateNav();
    }

    /* Two per row: pair consecutive visible half-width questions on each page. */
    function pairHalves() {
        pages.forEach(function (page) {
            var waiting = null;
            Array.prototype.forEach.call(page.children, function (el) {
                if (!el.classList.contains('af-card') || el.classList.contains('is-hidden')) return;
                el.classList.remove('is-half');
                if (el.getAttribute('data-half') === '1') {
                    if (waiting) {
                        waiting.classList.add('is-half');
                        el.classList.add('is-half');
                        waiting = null;
                    } else {
                        waiting = el;
                    }
                } else {
                    waiting = null;
                }
            });
        });
    }

    function pageUsable(i) {
        return pages[i] && pages[i].getAttribute('data-cond-hidden') !== '1';
    }

    function nextUsable(from, step) {
        for (var i = from + step; i >= 0 && i < pages.length; i += step) {
            if (pageUsable(i)) return i;
        }
        return -1;
    }

    /* ---------- pages ---------- */

    function show(i) {
        current = i;
        if (!single) pages.forEach(function (p, idx) { p.hidden = idx !== i; });
        updateNav();
    }

    function updateNav() {
        if (single) {
            pages.forEach(function (p, i) { p.hidden = !pageUsable(i); });
            return;
        }
        var page = pages[current];
        if (!page) return;
        var prev = nextUsable(current, -1);
        var next = nextUsable(current, 1);
        var usable = pages.filter(function (p, i) { return pageUsable(i); });
        var pos = usable.indexOf(page) + 1;
        page.querySelector('[data-nav="back"]').hidden = prev === -1;
        page.querySelector('[data-nav="next"]').hidden = next === -1;
        page.querySelector('[data-nav="submit"]').hidden = next !== -1;
        var prog = page.querySelector('.af-progress');
        if (prog) prog.textContent = usable.length > 1 ? 'Page ' + pos + ' of ' + usable.length : '';
    }

    /* ---------- validation ---------- */

    function words(v) {
        var m = String(v).trim().match(/\S+/g);
        return m ? m.length : 0;
    }

    function setError(box, msg) {
        box.classList.toggle('has-error', !!msg);
        var e = box.querySelector('.af-error');
        if (e) e.innerHTML = msg ? '<i class="fas fa-circle-exclamation" aria-hidden="true"></i> ' + msg.replace(/</g, '&lt;') : '';
    }

    /* Same rules as apf_nin_problem / apf_phone_problem in application-forms.php. */
    function ninProblem(v) {
        var nin = v.replace(/[\s-]+/g, '').toUpperCase();
        if (!/^[A-Z0-9]*$/.test(nin)) return 'The NIN has letters and numbers only.';
        if (nin.length !== 14) return 'The NIN must be exactly 14 characters (you entered ' + nin.length + ').';
        if (!/^[A-Z]{2}/.test(nin)) return 'The NIN starts with two letters, e.g. CM or CF.';
        return '';
    }

    function phoneProblem(v) {
        v = v.trim();
        if (!/^\+?[0-9\s().-]+$/.test(v)) return 'Use numbers only, e.g. 0772 123 456.';
        var digits = v.replace(/\D+/g, '');
        var n = digits.length;
        if (digits.indexOf('256') === 0) return n === 12 ? '' : 'A number with 256 must have 12 digits (you entered ' + n + '), e.g. +256 772 123 456.';
        if (v.charAt(0) === '+') return n >= 8 && n <= 15 ? '' : 'An international number has 8 to 15 digits (you entered ' + n + ').';
        if (digits.charAt(0) === '0') return n === 10 ? '' : 'The phone number must have 10 digits (you entered ' + n + '), e.g. 0772 123 456.';
        return 'Start with 0 (e.g. 0772 123 456) or +256.';
    }

    function dobProblem(box, required) {
        var sels = box.querySelectorAll('.af-dob select');
        var d = Number(sels[0].value), m = Number(sels[1].value), y = Number(sels[2].value);
        var filled = (d ? 1 : 0) + (m ? 1 : 0) + (y ? 1 : 0);
        if (!filled) return required ? 'This is a required question.' : '';
        if (filled < 3) return 'Choose the day, month and year.';
        var date = new Date(y, m - 1, d);
        if (date.getMonth() !== m - 1) return 'That date does not exist. Check the day and month.';
        if (date > new Date()) return 'The date of birth cannot be in the future.';
        return '';
    }

    function checkQuestion(box) {
        if (box.classList.contains('is-hidden')) { setError(box, ''); return true; }
        var type = box.getAttribute('data-type');
        var required = !!box.querySelector('[required]');
        var msg = '';

        if (box.querySelector('.af-dob')) {
            msg = dobProblem(box, required);
        } else if (type === 'multi') {
            var picked = box.querySelectorAll('input[type=checkbox]:checked').length;
            if (required && !picked) msg = 'Choose at least one option.';
        } else if (type === 'single' || type === 'scale') {
            if (required && !box.querySelector('input[type=radio]:checked')) msg = 'This is a required question.';
        } else if (type === 'consent') {
            if (required && !box.querySelector('input[type=checkbox]').checked) msg = 'You must agree to continue.';
        } else if (type === 'group') {
            if (required) {
                box.querySelectorAll('input').forEach(function (i) { if (!i.value.trim()) msg = 'Please answer every line.'; });
            }
        } else {
            var input = mainInput(box);
            if (input) {
                var v = input.type === 'file' ? input.value : input.value.trim();
                var regionSel = input.id ? box.querySelector('select[data-region-for="' + input.id + '"]') : null;
                if (required && !v) msg = regionSel && !regionSel.value ? 'Choose your region, then your district.' : 'This is a required question.';
                else if (v && input.validity && !input.validity.valid) {
                    msg = input.type === 'email' ? 'Enter a valid email address.'
                        : input.type === 'tel' ? 'Enter a valid phone number.'
                        : input.getAttribute('inputmode') === 'decimal' ? 'Enter a number.'
                        : 'Please check this answer.';
                }
                if (!msg && v && input.getAttribute('data-check') === 'nin') msg = ninProblem(v);
                if (!msg && v && input.getAttribute('data-check') === 'phone') msg = phoneProblem(v);
                var max = Number(input.getAttribute('data-max-words') || 0);
                if (!msg && max && words(v) > max) msg = 'Use at most ' + max + ' words.';
            }
        }

        // "Other" chosen but left empty
        var other = box.querySelector('.af-other:not(.is-off)');
        if (!msg && other && !other.hidden && !other.value.trim()) msg = 'Please describe "Other".';

        setError(box, msg);
        return !msg;
    }

    function checkPage(page) {
        var first = null;
        page.querySelectorAll('.af-q').forEach(function (box) {
            if (!checkQuestion(box) && !first) first = box;
        });
        if (first) {
            first.scrollIntoView({ behavior: 'smooth', block: 'center' });
            var f = first.querySelector('input:not([disabled]), select, textarea');
            if (f) f.focus({ preventScroll: true });
        }
        return !first;
    }

    /* ---------- word counters ---------- */

    function updateCounter(input) {
        var max = Number(input.getAttribute('data-max-words') || 0);
        var out = form.querySelector('.af-words[data-for="' + input.id + '"]');
        if (!max || !out) return;
        var n = words(input.value);
        out.textContent = n + ' / ' + max + ' words';
        out.classList.toggle('over', n > max);
    }

    /* ---------- saving progress in the browser ---------- */

    function pad(n) { return n < 10 ? '0' + n : String(n); }

    function setStatus(text) {
        if (!statusBox) return;
        var span = statusBox.querySelector('span');
        if (span) span.textContent = text;
        statusBox.classList.add('is-active');
    }

    var lastSave = 0;
    function save() {
        if (!key || !window.localStorage || submitting) return;
        var data = {};
        Array.prototype.forEach.call(form.elements, function (el) {
            if (!el.name || el.type === 'file' || el.type === 'hidden' || el.type === 'submit' || el.type === 'button') return;
            if (el.type === 'checkbox' || el.type === 'radio') {
                if (!data[el.name]) data[el.name] = [];
                if (el.checked) data[el.name].push(el.value);
            } else {
                data[el.name] = el.value;
            }
        });
        try {
            localStorage.setItem(key, JSON.stringify({ at: Date.now(), base: base, page: current, data: data }));
            var now = new Date();
            if (Date.now() - lastSave > 1000) setStatus('Saved on this device at ' + pad(now.getHours()) + ':' + pad(now.getMinutes()) + '. A refresh or an error will not lose your answers.');
            lastSave = Date.now();
        } catch (e) {}
    }

    function restore() {
        if (!key || !window.localStorage || form.getAttribute('data-restore') !== '1') return false;
        var saved;
        try { saved = JSON.parse(localStorage.getItem(key) || 'null'); } catch (e) { saved = null; }
        // Only answers typed on top of this same page state: a draft saved
        // since then (new base) wins over older answers on this device.
        if (!saved || !saved.data || (saved.base || '') !== base) return false;
        Array.prototype.forEach.call(form.elements, function (el) {
            if (!el.name || !(el.name in saved.data) || el.type === 'file' || el.type === 'hidden') return;
            var v = saved.data[el.name];
            if (el.type === 'checkbox' || el.type === 'radio') el.checked = Array.isArray(v) && v.indexOf(el.value) !== -1;
            else el.value = v;
        });
        var any = Object.keys(saved.data).some(function (k) {
            var v = saved.data[k];
            return Array.isArray(v) ? v.length > 0 : String(v).trim() !== '';
        });
        if (any) setStatus('We brought back the answers you entered earlier on this device. Keep going where you left off.');
        return typeof saved.page === 'number' ? saved.page : 0;
    }

    /* ---------- events ---------- */

    form.addEventListener('change', function (e) {
        applyConditions();
        var box = e.target.closest('.af-q');
        if (box && box.classList.contains('has-error')) checkQuestion(box);
        save();
    });

    form.addEventListener('input', function (e) {
        if (e.target.getAttribute('data-check') === 'nin') {
            // Letters and numbers only, upper case, at most 14.
            var clean = e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 14);
            if (clean !== e.target.value) e.target.value = clean;
        }
        if (e.target.hasAttribute('data-max-words')) updateCounter(e.target);
        if (e.target.classList.contains('af-other')) {
            // Typing in "Other" selects it.
            var opt = e.target.closest('.af-q').querySelector('input[value="__other__"]');
            if (opt && e.target.value.trim() && !opt.checked) { opt.checked = true; applyConditions(); }
        }
        save();
    });

    form.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-nav]');
        if (!btn) return;
        var what = btn.getAttribute('data-nav');
        if (what === 'next') {
            if (!checkPage(pages[current])) return;
            var n = nextUsable(current, 1);
            if (n !== -1) { show(n); save(); window.scrollTo({ top: 0, behavior: 'smooth' }); }
        } else if (what === 'back') {
            var p = nextUsable(current, -1);
            if (p !== -1) { show(p); save(); window.scrollTo({ top: 0, behavior: 'smooth' }); }
        } else if (what === 'draft') {
            startDraft();
        } else if (what === 'draft-confirm') {
            confirmDraft();
        } else if (what === 'draft-cancel') {
            var box = document.getElementById('afDraftBox');
            if (box) box.hidden = true;
        } else if (what === 'clear') {
            if (!confirm('Clear all your answers on this form?')) return;
            try { localStorage.removeItem(key); } catch (err) {}
            form.reset();
            form.querySelectorAll('.af-q').forEach(function (b) { setError(b, ''); });
            applyConditions();
            show(nextUsable(-1, 1));
        }
    });

    /* ---------- save draft ---------- */

    var actionInput = document.getElementById('afAction');
    var EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

    function sendDraft() {
        if (submitting) return;
        if (actionInput) actionInput.value = 'draft';
        save();
        submitting = true;
        form.querySelectorAll('[data-nav="draft"], [data-nav="draft-confirm"]').forEach(function (b) {
            b.disabled = true;
            b.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Saving...';
        });
        // Answers on hidden pages and conditions are kept in a draft.
        form.querySelectorAll('input:disabled, select:disabled, textarea:disabled').forEach(function (el) { el.disabled = false; });
        form.submit();
    }

    function mappedEmail() {
        var box = form.querySelector('.af-q[data-maps="email"] input[type="email"]');
        return box ? box.value.trim() : '';
    }

    function startDraft() {
        if (form.getAttribute('data-guest') !== '1') { sendDraft(); return; }
        var email = mappedEmail();
        var box = document.getElementById('afDraftBox');
        var input = document.getElementById('afDraftEmail');
        if (EMAIL_RE.test(email) || !box) {
            if (input) input.value = email;
            sendDraft();
            return;
        }
        box.hidden = false;
        if (input) { if (!input.value) input.value = email; input.focus(); }
    }

    function confirmDraft() {
        var input = document.getElementById('afDraftEmail');
        var err = document.getElementById('afDraftError');
        if (!input || !EMAIL_RE.test(input.value.trim())) {
            if (err) err.textContent = 'Enter a valid email address.';
            if (input) input.focus();
            return;
        }
        if (err) err.textContent = '';
        sendDraft();
    }

    var draftEmail = document.getElementById('afDraftEmail');
    if (draftEmail) {
        draftEmail.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); confirmDraft(); }
        });
    }

    var submitting = false;
    form.addEventListener('submit', function (e) {
        if (submitting) { e.preventDefault(); return; }
        if (actionInput) actionInput.value = 'submit';
        // Every visible page must pass before sending.
        for (var i = 0; i < pages.length && !single; i++) {
            if (!pageUsable(i)) continue;
            var ok = true;
            pages[i].querySelectorAll('.af-q').forEach(function (b) { if (!checkQuestion(b)) ok = false; });
            if (!ok) {
                e.preventDefault();
                show(i);
                checkPage(pages[i]);
                return;
            }
        }
        // Questions on skipped pages are not sent.
        pages.forEach(function (p, idx) {
            if (!pageUsable(idx)) p.querySelectorAll('input, select, textarea').forEach(function (el) { el.disabled = true; });
        });
        save();
        submitting = true;
        var btn = pages[current].querySelector('[data-nav="submit"]');
        if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Submitting...'; }
    });

    // Save when leaving or hiding the page too (mobile browsers may not
    // fire input events for autofill).
    window.addEventListener('pagehide', save);
    document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') save(); });

    var restoredPage = restore();
    applyConditions();

    if (form.getAttribute('data-restore') !== '1') {
        // Error page: the server put the posted answers back. Keep them on
        // this device and make a refresh load the form again (GET) instead of
        // re-sending the POST, so the answers come back from storage.
        save();
        var url = form.getAttribute('data-url');
        if (url && window.history && history.replaceState) {
            try { history.replaceState(null, '', url); } catch (e) {}
        }
    }
    form.querySelectorAll('[data-max-words]').forEach(updateCounter);
    var start = form.getAttribute('data-restore') === '1' && restoredPage !== false ? restoredPage : current;
    if (!pageUsable(start)) start = nextUsable(-1, 1);
    show(Math.max(0, start));
})();
