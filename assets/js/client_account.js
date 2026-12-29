/* A client's account (modules/clients/view.php): the tabs, the payments
   chart, and the message composer. Data from the page is in window.ACX. */
(function () {
    'use strict';
    var ACX = window.ACX || {};

    /* ── Tabs: remembered in the address, reachable from anywhere ──────── */
    function tabBtn(key) { return document.querySelector('.acx-tabs [data-acx-tab="' + key + '"]'); }
    function show(key, scroll) {
        var b = tabBtn(key);
        if (!b || !window.bootstrap) return false;
        bootstrap.Tab.getOrCreateInstance(b).show();
        if (scroll) {
            var bar = document.querySelector('.acx-tabs');
            if (bar) window.scrollTo({ top: Math.max(0, bar.getBoundingClientRect().top + window.scrollY - 70), behavior: 'smooth' });
        }
        return true;
    }
    document.querySelectorAll('.acx-tabs [data-acx-tab]').forEach(function (b) {
        b.addEventListener('shown.bs.tab', function () {
            var key = b.getAttribute('data-acx-tab');
            try { history.replaceState(null, '', key === 'overview' ? location.pathname + location.search : '#' + key); } catch (e) {}
            b.scrollIntoView({ block: 'nearest', inline: 'nearest' });
            if (key === 'overview' && chart) chart.resize();
        });
    });
    document.addEventListener('click', function (ev) {
        var a = ev.target.closest('[data-acx-go]');
        if (!a) return;
        if (show(a.getAttribute('data-acx-go'), true)) {
            ev.preventDefault();
            var t = a.getAttribute('data-tpl-go');
            if (t) applyTpl(t);
        }
    });
    var start = (location.hash || '').replace('#', '');
    if (start === 'portal-access') start = 'portal';
    if (start) show(start, false);

    /* ── Payments by month ─────────────────────────────────────────────── */
    var chart = null;
    var cv = document.getElementById('acxChart');
    if (cv && window.Chart && ACX.chart) {
        var dark = document.documentElement.getAttribute('data-theme') === 'dark';
        var ctx = cv.getContext('2d');
        var g = ctx.createLinearGradient(0, 0, 0, 220);
        g.addColorStop(0, 'rgba(16,185,129,.95)');
        g.addColorStop(1, 'rgba(16,185,129,.25)');
        var fmt = function (v) { return 'KES ' + Math.round(v).toLocaleString('en-KE'); };
        chart = new Chart(cv, {
            type: 'bar',
            data: { labels: ACX.chart.labels, datasets: [{ data: ACX.chart.paid, backgroundColor: g, hoverBackgroundColor: '#059669', borderRadius: 8, borderSkipped: false, maxBarThickness: 34 }] },
            options: {
                responsive: true, maintainAspectRatio: false, animation: { duration: 700 },
                plugins: { legend: { display: false }, tooltip: { callbacks: { label: function (c) { return fmt(c.parsed.y); } }, padding: 10, cornerRadius: 10, displayColors: false } },
                scales: {
                    x: { grid: { display: false }, border: { display: false }, ticks: { color: dark ? '#94a3b8' : '#64748b', font: { size: 11, weight: 600 } } },
                    y: { beginAtZero: true, border: { display: false }, grid: { color: dark ? 'rgba(148,163,184,.12)' : 'rgba(15,23,42,.06)' },
                         ticks: { color: dark ? '#94a3b8' : '#94a3b8', font: { size: 11 }, maxTicksLimit: 5,
                                  callback: function (v) { return v >= 1e6 ? (v / 1e6).toFixed(1).replace(/\.0$/, '') + 'M' : v >= 1e3 ? Math.round(v / 1e3) + 'k' : v; } } }
                }
            }
        });
    }

    /* ── The composer ──────────────────────────────────────────────────── */
    var form = document.getElementById('acxCompose');
    var subj = document.getElementById('acxSubj');
    var msg  = document.getElementById('acxMsg');
    var cnt  = document.getElementById('acxCnt');
    var prev = document.getElementById('acxPrev');
    var bub  = document.getElementById('acxPrevBub');

    function applyTpl(key) {
        var t = (ACX.templates || {})[key];
        if (!t || !subj || !msg) return;
        if ((subj.value || msg.value) && (subj.value !== t.s) && !confirm('Replace what you have written with this template?')) return;
        subj.value = t.s; msg.value = t.m;
        document.querySelectorAll('.acx-tpls button').forEach(function (b) { b.classList.toggle('on', b.getAttribute('data-tpl') === key); });
        refresh();
        msg.focus();
    }
    document.querySelectorAll('.acx-tpls [data-tpl]').forEach(function (b) {
        b.addEventListener('click', function () { applyTpl(b.getAttribute('data-tpl')); });
    });

    function checked(ch) { var i = form && form.querySelector('input[data-ch="' + ch + '"]'); return !!(i && i.checked); }
    function esc(s) { return s.replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
    function refresh() {
        if (!msg) return;
        var n = msg.value.length;
        var sms = checked('sms');
        var text = n.toLocaleString() + ' characters';
        if (sms) {
            var full = (subj.value ? subj.value + ': ' : '') + msg.value;
            var parts = full.length <= 160 ? 1 : Math.ceil(full.length / 153);
            text += ' · ' + parts + ' SMS' + (full.length > 600 ? ' (SMS is cut at 600 characters)' : '');
            cnt.classList.toggle('over', full.length > 600);
        } else cnt.classList.remove('over');
        cnt.textContent = n ? text : '';
        var phone = checked('whatsapp') || sms;
        if (prev) {
            prev.style.display = phone && (subj.value || msg.value) ? 'block' : 'none';
            bub.innerHTML = (subj.value ? '<b>' + esc(subj.value) + '</b>\n\n' : '') + esc(msg.value);
        }
    }
    if (form) {
        form.addEventListener('input', refresh);
        form.addEventListener('change', refresh);
        form.addEventListener('submit', function (ev) {
            if (!form.querySelector('input[name="channels[]"]:checked')) {
                ev.preventDefault(); alert('Tick at least one way to send it.'); return;
            }
            var b = form.querySelector('button.pri, button:not([type])');
            if (b) { b.disabled = true; b.innerHTML = '<i class="fa fa-spinner fa-spin"></i>Sending…'; }
        });
        refresh();
    }
})();
