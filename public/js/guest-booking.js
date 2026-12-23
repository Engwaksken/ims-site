/* Price, end time and taken times on the guest booking form. The server checks everything again. */
(function () {
    var form = document.getElementById('gb-form');
    if (!form) { return; }
    var prices = JSON.parse(form.dataset.prices), fixed = JSON.parse(form.dataset.hours);
    var type = form.booking_type, date = form.booking_date, start = form.start_time, end = form.end_time;
    var note = document.getElementById('gb-busy'), amount = document.getElementById('gb-amount');
    var span = document.getElementById('gb-span'), send = document.getElementById('gb-send');
    var busy = [], asked = 0;

    function mins(t) { var p = t.split(':'); return p[0] * 60 + +p[1]; }
    function clock(t) { var m = mins(t), h = Math.floor(m / 60); return (h % 12 || 12) + ':' + ('0' + m % 60).slice(-2) + (h < 12 ? ' AM' : ' PM'); }
    function hhmm(m) { return ('0' + Math.floor(m / 60)).slice(-2) + ':' + ('0' + m % 60).slice(-2); }

    function update() {
        var hours = fixed[type.value] || 0;
        document.getElementById('f-end-box').hidden = hours > 0;
        end.required = !hours;
        var from = start.value, to = hours && from ? hhmm(mins(from) + hours * 60) : (hours ? '' : end.value);
        var text = '', problem = '';
        if (from && to) {
            if (to <= from) { problem = 'The end time must be after the start time.'; }
            else if (to > form.dataset.close) { problem = 'This would end after we close at ' + clock(form.dataset.close) + '.'; }
            else if (busy.some(function (b) { return b.start < to && b.end > from; })) { problem = 'Part of that time is already taken. Please choose another.'; }
            text = clock(from) + ' to ' + clock(to);
        }
        var price = hours ? prices[type.value] : (from && to > from ? prices.hourly * (mins(to) - mins(from)) / 60 : 0);
        amount.textContent = price ? 'UGX ' + Math.round(price).toLocaleString('en') : '-';
        span.textContent = text || 'Total';
        send.disabled = !!problem;
        note.classList.toggle('text-danger', !!problem);
        note.textContent = problem || (!date.value ? 'Choose a date to see which times are taken.'
            : busy.length ? 'Already taken: ' + busy.map(function (b) { return clock(b.start) + ' to ' + clock(b.end); }).join(', ') : 'The space is free all day.');
    }

    function load() {
        var mine = ++asked;
        busy = [];
        if (!date.value) { update(); return; }
        fetch('services?busy=1&space=' + form.space_id.value + '&date=' + encodeURIComponent(date.value))
            .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.json(); })
            .then(function (d) { if (mine === asked) { busy = d.busy; update(); } })
            .catch(function () { if (mine === asked) { note.textContent = 'We could not load the taken times. You can still send your request.'; } });
    }

    [type, start, end].forEach(function (el) { el.addEventListener('change', update); });
    date.addEventListener('change', load);
    form.addEventListener('submit', function () { setTimeout(function () { send.disabled = true; }, 0); });
    window.addEventListener('pageshow', load);
})();
