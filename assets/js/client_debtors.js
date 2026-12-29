/* Debtors & collections (modules/clients/debtors.php): picking clients and
   sending them reminders or statements in one go. */
(function () {
    'use strict';
    var form = document.getElementById('acxBulk');
    if (!form) return;
    var all   = document.getElementById('acxAll');
    var picks = Array.prototype.slice.call(form.querySelectorAll('.acx-pick'));
    var bar   = document.getElementById('acxBulkBar');
    var act   = document.getElementById('acxBulkAction');

    function count() { return picks.filter(function (p) { return p.checked; }).length; }
    function refresh() {
        var n = count();
        if (bar) bar.hidden = n === 0;
        var sel = document.getElementById('acxSel');
        if (sel) sel.textContent = n;
        document.querySelectorAll('.acx-selcount').forEach(function (el) { el.textContent = n; });
        if (all) { all.checked = n > 0 && n === picks.length; all.indeterminate = n > 0 && n < picks.length; }
        picks.forEach(function (p) { var tr = p.closest('tr'); if (tr) tr.classList.toggle('picked', p.checked); });
    }
    if (all) all.addEventListener('change', function () { picks.forEach(function (p) { p.checked = all.checked; }); refresh(); });
    picks.forEach(function (p) { p.addEventListener('change', refresh); });
    var clr = document.getElementById('acxClear');
    if (clr) clr.addEventListener('click', function () { picks.forEach(function (p) { p.checked = false; }); refresh(); });

    // Which button sent the form decides what is sent.
    form.querySelectorAll('[data-bulk]').forEach(function (b) {
        b.addEventListener('click', function (ev) {
            var n = count();
            if (!n) { ev.preventDefault(); alert('Tick at least one client first.'); return; }
            if (b.getAttribute('data-bulk') === 'reminder' && !form.querySelector('input[name="channels[]"]:checked')) {
                ev.preventDefault(); alert('Pick at least one way to send the reminder.'); return;
            }
            if (n > 100 && !confirm('Only the first 100 of the ' + n + ' clients ticked will be sent this round. Continue?')) { ev.preventDefault(); return; }
            act.value = b.getAttribute('data-bulk');
        });
    });
    form.addEventListener('submit', function () {
        form.querySelectorAll('[data-bulk]').forEach(function (b) { b.disabled = true; b.innerHTML = '<i class="fa fa-spinner fa-spin"></i>Sending…'; });
    });
    refresh();
})();
