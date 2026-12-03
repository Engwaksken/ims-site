/*
 * Application form builder (legacy/opportunity-form-builder.php).
 * Keeps the question list in memory, renders one card per question and
 * posts the list as JSON on save. The server cleans everything again
 * (apf_clean_questions in legacy/includes/application-forms.php).
 */
(function () {
    'use strict';

    var dataEl = document.getElementById('fbData');
    var list = document.getElementById('fbQuestions');
    var form = document.getElementById('fbForm');
    if (!dataEl || !list || !form) return;

    var DATA = JSON.parse(dataEl.textContent || '{}');
    var TYPES = DATA.types || {};
    var MAPS = DATA.maps || {};
    var questions = Array.isArray(DATA.questions) ? DATA.questions : [];
    var expanded = {};
    var dirty = false;

    var CHOICE = ['single', 'multi', 'dropdown'];
    var PLACEHOLDER = ['short_text', 'paragraph', 'email', 'phone', 'number', 'dropdown', 'group'];
    var PLACEHOLDER_DEFAULT = {
        short_text: 'Your answer', paragraph: 'Your answer', email: 'name@example.com', phone: 'e.g. 0772 123 456',
        number: 'e.g. 100', dropdown: 'Choose', group: 'Your answer'
    };
    var DISPLAY = ['section', 'info'];
    var FORMATS = {
        short_text: { nin: 'Uganda NIN (14 characters)' },
        number: { year: 'Year (dropdown)', number: 'Any number' },
        date: { dob: 'Date of birth (day, month, year)', date: 'Date picker' },
        dropdown: { region: 'Uganda district, by region', plain: 'Plain list' }
    };
    var ICONS = {
        short_text: 'fa-grip-lines', paragraph: 'fa-align-left', single: 'fa-circle-dot', multi: 'fa-square-check',
        dropdown: 'fa-caret-square-down', email: 'fa-at', phone: 'fa-phone', number: 'fa-hashtag', date: 'fa-calendar',
        scale: 'fa-sliders', group: 'fa-table-list', file: 'fa-paperclip', consent: 'fa-file-signature',
        info: 'fa-circle-info', section: 'fa-bookmark'
    };

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function newId() {
        var s = 'q';
        for (var i = 0; i < 10; i++) s += '0123456789abcdefghijklmnopqrstuvwxyz'[Math.floor(Math.random() * 36)];
        return s;
    }

    function clone(o) { return JSON.parse(JSON.stringify(o)); }

    function markDirty() {
        dirty = true;
        var d = document.getElementById('fbDirty');
        if (d) d.hidden = false;
    }

    function blank(type) {
        var q = { id: newId(), type: type, label: '', help: '', required: false };
        if (CHOICE.indexOf(type) !== -1) { q.options = ['Option 1']; q.other = false; }
        if (type === 'group') q.rows = ['Row 1'];
        if (type === 'scale') { q.scale_max = 5; q.scale_min_label = ''; q.scale_max_label = ''; }
        if (type === 'consent') q.body = '<p>I agree to the above terms</p>';
        if (type === 'info') q.body = '';
        return q;
    }

    /* Switching type keeps the label, help and anything still meaningful. */
    function convert(q, type) {
        var n = blank(type);
        n.id = q.id;
        n.label = q.label;
        n.help = q.help;
        n.required = DISPLAY.indexOf(type) === -1 ? !!q.required : false;
        if (q.options && n.options) { n.options = q.options.slice(); n.other = !!q.other; }
        if (q.body && 'body' in n) n.body = q.body;
        if (q.show_if) n.show_if = q.show_if;
        if (q.maps_to && DISPLAY.indexOf(type) === -1 && type !== 'file') n.maps_to = q.maps_to;
        if (q.max_words) n.max_words = q.max_words;
        if (q.format && FORMATS[type] && FORMATS[type][q.format]) n.format = q.format;
        if (q.width && type !== 'section' && type !== 'info') n.width = q.width;
        if (q.placeholder && PLACEHOLDER.indexOf(type) !== -1) n.placeholder = q.placeholder;
        return n;
    }

    /* Earlier questions that can drive a "show only if" condition. */
    function conditionSources(index) {
        var out = [];
        for (var i = 0; i < index; i++) {
            var q = questions[i];
            if (CHOICE.indexOf(q.type) !== -1 || q.type === 'consent') out.push(q);
        }
        return out;
    }

    function sourceValues(q) {
        if (!q) return [];
        if (q.type === 'consent') return ['Agreed'];
        return (q.options || []).slice();
    }

    function questionNumber(index) {
        var n = 0;
        for (var i = 0; i <= index; i++) {
            if (DISPLAY.indexOf(questions[i].type) === -1) n++;
        }
        return n;
    }

    function typeOptions(current) {
        return Object.keys(TYPES).map(function (k) {
            return '<option value="' + k + '"' + (k === current ? ' selected' : '') + '>' + esc(TYPES[k]) + '</option>';
        }).join('');
    }

    function field(label, html, cls) {
        return '<div class="fb-field ' + (cls || '') + '"><label class="form-label">' + label + '</label>' + html + '</div>';
    }

    function cardBody(q, index) {
        var t = q.type;
        var h = '';

        h += '<div class="fb-row">';
        h += field(t === 'section' ? 'Section title' : (t === 'info' ? 'Heading (optional)' : 'Question'),
            '<input type="text" class="form-control" data-k="label" value="' + esc(q.label) + '" maxlength="500">', 'fb-grow');
        h += field('Type', '<select class="form-control" data-k="type">' + typeOptions(t) + '</select>', 'fb-type');
        h += '</div>';

        if (t !== 'info') {
            h += field(t === 'section' ? 'Section description' : 'Description / hint',
                '<textarea class="form-control" rows="2" data-k="help">' + esc(q.help) + '</textarea>');
        }

        if (PLACEHOLDER.indexOf(t) !== -1) {
            h += field('Placeholder <small>(hint shown inside the empty box)</small>',
                '<input type="text" class="form-control" data-k="placeholder" maxlength="150" value="' + esc(q.placeholder) + '" placeholder="Default: ' + esc(PLACEHOLDER_DEFAULT[t] || '') + '">');
        }

        if (t === 'info' || t === 'consent') {
            h += field(t === 'info' ? 'Text (basic HTML allowed)' : 'Statement the applicant ticks to agree',
                '<textarea class="form-control" rows="' + (t === 'info' ? 6 : 2) + '" data-k="body">' + esc(q.body) + '</textarea>');
        }

        if (CHOICE.indexOf(t) !== -1) {
            h += field('Options <small>(one per line)</small>',
                '<textarea class="form-control fb-options" rows="' + Math.min(10, Math.max(3, (q.options || []).length + 1)) + '" data-k="options">' + esc((q.options || []).join('\n')) + '</textarea>');
            h += '<label class="form-check fb-inline"><input type="checkbox" data-k="other"' + (q.other ? ' checked' : '') + '> Add an "Other" option with a text box</label>';
        }

        if (t === 'group') {
            h += field('Lines <small>(one per line, each gets its own box)</small>',
                '<textarea class="form-control" rows="3" data-k="rows">' + esc((q.rows || []).join('\n')) + '</textarea>');
        }

        if (t === 'scale') {
            h += '<div class="fb-row">';
            h += field('From 1 to', '<select class="form-control" data-k="scale_max">' + [2, 3, 4, 5, 6, 7, 8, 9, 10].map(function (n) {
                return '<option' + (Number(q.scale_max || 5) === n ? ' selected' : '') + '>' + n + '</option>';
            }).join('') + '</select>', 'fb-narrow');
            h += field('Label for 1', '<input type="text" class="form-control" data-k="scale_min_label" value="' + esc(q.scale_min_label) + '">', 'fb-grow');
            h += field('Label for highest', '<input type="text" class="form-control" data-k="scale_max_label" value="' + esc(q.scale_max_label) + '">', 'fb-grow');
            h += '</div>';
        }

        var extras = '';
        if (t === 'paragraph' || t === 'short_text') {
            extras += field('Word limit', '<input type="number" min="0" class="form-control" data-k="max_words" value="' + (q.max_words || '') + '" placeholder="None">', 'fb-narrow');
        }
        if (t === 'short_text') {
            extras += field('Character limit', '<input type="number" min="0" max="500" class="form-control" data-k="max_length" value="' + (q.max_length || '') + '" placeholder="None">', 'fb-narrow');
        }
        if (FORMATS[t]) {
            // Same list as apf_formats() in application-forms.php; "Auto" goes by the question wording.
            extras += field('Answer format', '<select class="form-control" data-k="format">'
                + '<option value=""' + (!q.format ? ' selected' : '') + '>' + (t === 'short_text' ? 'Any text' : 'Auto (from the question)') + '</option>'
                + Object.keys(FORMATS[t]).map(function (k) {
                    return '<option value="' + k + '"' + (q.format === k ? ' selected' : '') + '>' + esc(FORMATS[t][k]) + '</option>';
                }).join('') + '</select>', 'fb-narrow');
        }
        if (DISPLAY.indexOf(t) === -1 && t !== 'file') {
            extras += field('Width', '<select class="form-control" data-k="width">'
                + '<option value=""' + (!q.width ? ' selected' : '') + '>Auto</option>'
                + '<option value="half"' + (q.width === 'half' ? ' selected' : '') + '>Half (two per row)</option>'
                + '<option value="full"' + (q.width === 'full' ? ' selected' : '') + '>Full row</option></select>', 'fb-narrow');
            extras += field('Save answer as', '<select class="form-control" data-k="maps_to">' + Object.keys(MAPS).map(function (k) {
                return '<option value="' + k + '"' + ((q.maps_to || '') === k ? ' selected' : '') + '>' + esc(MAPS[k]) + '</option>';
            }).join('') + '</select>', 'fb-grow');
        }
        if (extras) h += '<div class="fb-row">' + extras + '</div>';

        // Condition
        var sources = conditionSources(index);
        if (sources.length) {
            var cond = q.show_if || {};
            var src = null;
            sources.forEach(function (s) { if (s.id === cond.q) src = s; });
            h += '<div class="fb-condition">';
            h += '<span class="fb-condition-label"><i class="fas fa-code-branch" aria-hidden="true"></i> Show ' + (t === 'section' ? 'this section' : 'only') + ' if</span>';
            h += '<select class="form-control" data-k="cond_q"><option value="">Always shown</option>' + sources.map(function (s) {
                return '<option value="' + s.id + '" data-qref="' + s.id + '"' + (s.id === cond.q ? ' selected' : '') + '>' + esc(s.label || 'Untitled question') + '</option>';
            }).join('') + '</select>';
            if (src) {
                h += '<span>is</span><select class="form-control" data-k="cond_value">' + sourceValues(src).map(function (v) {
                    return '<option' + (v === cond.value ? ' selected' : '') + '>' + esc(v) + '</option>';
                }).join('') + '</select>';
            }
            h += '</div>';
        }

        // Footer
        h += '<div class="fb-card-foot">';
        h += '<button type="button" class="btn btn-soft btn-sm" data-act="up" aria-label="Move up"' + (index === 0 ? ' disabled' : '') + '><i class="fas fa-arrow-up" aria-hidden="true"></i></button>';
        h += '<button type="button" class="btn btn-soft btn-sm" data-act="down" aria-label="Move down"' + (index === questions.length - 1 ? ' disabled' : '') + '><i class="fas fa-arrow-down" aria-hidden="true"></i></button>';
        h += '<button type="button" class="btn btn-soft btn-sm" data-act="dup"><i class="fas fa-clone" aria-hidden="true"></i> Duplicate</button>';
        h += '<button type="button" class="btn btn-soft btn-sm" data-act="insert"><i class="fas fa-plus" aria-hidden="true"></i> Question below</button>';
        h += '<button type="button" class="btn btn-danger btn-sm" data-act="del" aria-label="Delete"><i class="fas fa-trash" aria-hidden="true"></i></button>';
        h += '<span class="fb-spacer"></span>';
        if (DISPLAY.indexOf(t) === -1) {
            // Applicant email / phone are always required (same rule as apf_require_contacts).
            var contactLock = (q.type === 'email' || q.type === 'phone') && q.maps_to === q.type;
            if (contactLock) q.required = true;
            h += '<label class="form-check fb-required"' + (contactLock ? ' title="The applicant ' + q.type + ' is always required."' : '') + '><input type="checkbox" data-k="required"'
                + (q.required ? ' checked' : '') + (contactLock ? ' disabled' : '') + '> Required</label>';
        }
        h += '</div>';

        return h;
    }

    function summary(q, index) {
        var t = q.type;
        var bits = [];
        if (q.required) bits.push('<span class="fb-req">Required</span>');
        if (q.show_if) bits.push('<span class="fb-tag"><i class="fas fa-code-branch" aria-hidden="true"></i> conditional</span>');
        if (q.maps_to) bits.push('<span class="fb-tag">' + esc(MAPS[q.maps_to] || q.maps_to) + '</span>');
        if (CHOICE.indexOf(t) !== -1) bits.push('<span class="fb-tag">' + (q.options || []).length + ' options</span>');

        var num = DISPLAY.indexOf(t) === -1 ? '<span class="fb-num">' + questionNumber(index) + '.</span>' : '';
        var title = q.label || (t === 'info' ? 'Text block' : (t === 'section' ? 'Untitled section' : 'Untitled question'));

        return '<button type="button" class="fb-card-head" data-act="toggle" aria-expanded="' + (expanded[q.id] ? 'true' : 'false') + '">'
            + '<i class="fas ' + (ICONS[t] || 'fa-question') + ' fb-type-icon" aria-hidden="true"></i>'
            + num + '<span class="fb-card-title">' + esc(title) + '</span>'
            + '<span class="fb-card-meta">' + esc(TYPES[t] || t) + ' ' + bits.join(' ') + '</span>'
            + '<i class="fas fa-chevron-down fb-chevron" aria-hidden="true"></i></button>';
    }

    function renderCard(index) {
        var q = questions[index];
        var cls = 'fb-card fb-card--' + q.type + (expanded[q.id] ? ' is-open' : '');
        return '<div class="' + cls + '" data-index="' + index + '" data-id="' + q.id + '">'
            + summary(q, index)
            + (expanded[q.id] ? '<div class="fb-card-body">' + cardBody(q, index) + '</div>' : '')
            + '</div>';
    }

    function render() {
        list.innerHTML = questions.map(function (q, i) { return renderCard(i); }).join('');
        var empty = document.getElementById('fbEmpty');
        if (empty) empty.hidden = questions.length > 0;
        var n = questions.filter(function (q) { return DISPLAY.indexOf(q.type) === -1; }).length;
        var s = questions.filter(function (q) { return q.type === 'section'; }).length;
        var count = document.getElementById('fbCount');
        if (count) count.textContent = n + ' question' + (n === 1 ? '' : 's') + ' · ' + s + ' section' + (s === 1 ? '' : 's');
    }

    function rerenderCard(index) {
        var el = list.querySelector('.fb-card[data-index="' + index + '"]');
        if (!el) { render(); return; }
        var tmp = document.createElement('div');
        tmp.innerHTML = renderCard(index);
        el.replaceWith(tmp.firstChild);
    }

    function lines(v) {
        return String(v).split(/\r?\n/).map(function (s) { return s.trim(); }).filter(function (s, i, a) {
            return s !== '' && a.indexOf(s) === i;
        });
    }

    /* Typing: update the model without re-rendering (keeps focus). */
    list.addEventListener('input', function (e) {
        var el = e.target;
        var k = el.getAttribute('data-k');
        var card = el.closest('.fb-card');
        if (!k || !card) return;
        var q = questions[Number(card.getAttribute('data-index'))];
        if (!q) return;

        if (k === 'label' || k === 'help' || k === 'body' || k === 'placeholder' || k === 'scale_min_label' || k === 'scale_max_label') {
            q[k] = el.value;
            if (k === 'label') {
                var t = card.querySelector('.fb-card-title');
                if (t) t.textContent = el.value || 'Untitled';
                list.querySelectorAll('option[data-qref="' + q.id + '"]').forEach(function (o) { o.textContent = el.value || 'Untitled question'; });
            }
        } else if (k === 'options' || k === 'rows') {
            q[k] = lines(el.value);
        } else if (k === 'max_words' || k === 'max_length') {
            q[k] = Math.max(0, parseInt(el.value, 10) || 0);
        } else {
            return;
        }
        markDirty();
    });

    /* Structural changes: update and re-render the card. */
    list.addEventListener('change', function (e) {
        var el = e.target;
        var k = el.getAttribute('data-k');
        var card = el.closest('.fb-card');
        if (!k || !card) return;
        var index = Number(card.getAttribute('data-index'));
        var q = questions[index];
        if (!q) return;

        if (k === 'type') {
            questions[index] = convert(q, el.value);
            render();
        } else if (k === 'required' || k === 'other') {
            q[k] = el.checked;
            rerenderCard(index);
        } else if (k === 'format' || k === 'width') {
            q[k] = el.value;
            markDirty();
        } else if (k === 'maps_to' || k === 'scale_max') {
            q[k] = k === 'scale_max' ? Number(el.value) : el.value;
            if (k === 'maps_to' && (q.type === 'email' || q.type === 'phone') && q.maps_to === q.type) q.required = true;
            rerenderCard(index);
        } else if (k === 'cond_q') {
            if (!el.value) {
                delete q.show_if;
            } else {
                var src = questions.filter(function (s) { return s.id === el.value; })[0];
                q.show_if = { q: el.value, value: sourceValues(src)[0] || '' };
            }
            rerenderCard(index);
        } else if (k === 'cond_value') {
            if (q.show_if) q.show_if.value = el.value;
        } else if (k === 'options') {
            // Options changed: conditions that use this question need the new values.
            questions.forEach(function (o, i) {
                if (o.show_if && o.show_if.q === q.id) rerenderCard(i);
            });
        }
        markDirty();
    });

    list.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-act]');
        if (!btn) return;
        var card = btn.closest('.fb-card');
        var index = Number(card.getAttribute('data-index'));
        var q = questions[index];
        var act = btn.getAttribute('data-act');

        if (act === 'toggle') {
            expanded[q.id] = !expanded[q.id];
            rerenderCard(index);
            return;
        }
        if (act === 'up' && index > 0) {
            questions.splice(index - 1, 0, questions.splice(index, 1)[0]);
        } else if (act === 'down' && index < questions.length - 1) {
            questions.splice(index + 1, 0, questions.splice(index, 1)[0]);
        } else if (act === 'dup') {
            var copy = clone(q);
            copy.id = newId();
            copy.label = q.label ? q.label + ' (copy)' : '';
            questions.splice(index + 1, 0, copy);
            expanded[copy.id] = true;
        } else if (act === 'insert') {
            var n = blank('short_text');
            questions.splice(index + 1, 0, n);
            expanded[n.id] = true;
        } else if (act === 'del') {
            if (!confirm('Delete "' + (q.label || 'this item') + '"?')) return;
            questions.splice(index, 1);
            // Conditions pointing at the deleted question no longer apply.
            questions.forEach(function (o) { if (o.show_if && o.show_if.q === q.id) delete o.show_if; });
        } else {
            return;
        }
        // Moving can put a condition above its source: drop those.
        var seen = {};
        questions.forEach(function (o) {
            if (o.show_if && !seen[o.show_if.q]) delete o.show_if;
            seen[o.id] = true;
        });
        markDirty();
        render();
    });

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-fb]');
        if (!btn) return;
        var what = btn.getAttribute('data-fb');

        if (what === 'add') {
            var q = blank(btn.getAttribute('data-type'));
            questions.push(q);
            expanded[q.id] = true;
            markDirty();
            render();
            var el = list.querySelector('.fb-card[data-id="' + q.id + '"] input[data-k="label"]');
            if (el) { el.scrollIntoView({ behavior: 'smooth', block: 'center' }); el.focus({ preventScroll: true }); }
        } else if (what === 'collapse-all' || what === 'expand-all') {
            questions.forEach(function (o) { expanded[o.id] = what === 'expand-all'; });
            render();
        } else if (what === 'load') {
            loadSource(btn.getAttribute('data-mode'));
        } else if (what === 'copy-link') {
            var input = document.getElementById('fbLink');
            if (input) {
                input.select();
                if (navigator.clipboard) navigator.clipboard.writeText(input.value);
                btn.innerHTML = '<i class="fas fa-check" aria-hidden="true"></i>';
            }
        }
    });

    function loadSource(mode) {
        var key = (document.getElementById('fbSource') || {}).value;
        if (!key) { alert('Choose a template or opportunity first.'); return; }
        var src = (DATA.templates || []).concat(DATA.copies || []).filter(function (s) { return s.key === key; })[0];
        if (!src) return;

        if (mode === 'replace' && questions.length && !confirm('Replace the current ' + questions.length + ' items with "' + src.label + '"?')) return;

        // Fresh ids, with conditions re-pointed to the new ids.
        var map = {};
        var incoming = clone(src.questions || []).map(function (q) {
            var id = newId();
            map[q.id] = id;
            q.id = id;
            return q;
        });
        incoming.forEach(function (q) {
            if (q.show_if) {
                if (map[q.show_if.q]) q.show_if.q = map[q.show_if.q]; else delete q.show_if;
            }
        });

        if (mode === 'replace') {
            questions = incoming;
            var title = form.querySelector('[name="title"]');
            var intro = form.querySelector('[name="intro_html"]');
            var conf = form.querySelector('[name="confirmation_message"]');
            if (title && src.title) title.value = src.title;
            if (intro && !intro.value.trim() && src.intro) intro.value = src.intro;
            if (conf && !conf.value.trim() && src.confirmation) conf.value = src.confirmation;
        } else {
            questions = questions.concat(incoming);
        }
        expanded = {};
        markDirty();
        render();
    }

    form.addEventListener('input', function (e) {
        if (!list.contains(e.target)) markDirty();
    });

    form.addEventListener('submit', function () {
        document.getElementById('fbQuestionsJson').value = JSON.stringify(questions);
        dirty = false;
    });

    window.addEventListener('beforeunload', function (e) {
        if (dirty) { e.preventDefault(); e.returnValue = ''; }
    });

    // A new form opens fully expanded when short; long forms start collapsed.
    if (questions.length <= 6) questions.forEach(function (q) { expanded[q.id] = true; });
    render();
})();
