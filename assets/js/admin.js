/* ───────────────────────────────────────────────────────────────────────────
   The admin portal's shell behaviour.

   1. The search palette. Ctrl/⌘+K or the search box opens it. It finds any page
      in the menu by name, and searches leads and service bookings for what was
      typed; both pages already take ?q=, so the results open where they belong.
   2. "Need help?" opens Karl, the assistant, where she is on the page, and
      falls back to the phone link it carries.
   ─────────────────────────────────────────────────────────────────────────── */
(function () {
    'use strict';
    var BASE = (document.querySelector('link[rel="manifest"]') || {}).href || '';
    BASE = BASE.replace(/\/manifest\.php.*$/, '');

    /* ── Need help? ────────────────────────────────────────────────────────── */
    var help = document.getElementById('admHelp');
    if (help) help.addEventListener('click', function (e) {
        var karl = document.querySelector('.carl-btn');
        if (karl) { e.preventDefault(); karl.click(); }
    });

    /* ── Search palette ────────────────────────────────────────────────────── */
    var opener = document.getElementById('admSearchOpen');
    if (!opener) return;

    // Every page in the menu, as the menu names it.
    var pages = [];
    document.querySelectorAll('.app-sidebar a.nav-item[href]').forEach(function (a) {
        var label = (a.querySelector('span') || a).textContent.trim();
        var icon  = (a.querySelector('i') || {}).className || 'fa fa-circle';
        var group = '';
        var body  = a.closest('.nav-group-body');
        if (body && body.previousElementSibling) group = body.previousElementSibling.textContent.trim();
        if (label && !pages.some(function (p) { return p.href === a.href; })) {
            pages.push({ label: label, href: a.href, icon: icon, group: group });
        }
    });

    var root = document.createElement('div');
    root.className = 'adm-palette';
    root.hidden = true;
    root.setAttribute('role', 'dialog');
    root.setAttribute('aria-modal', 'true');
    root.setAttribute('aria-label', 'Search');
    root.innerHTML =
        '<div class="adm-palette-box">' +
          '<div class="adm-palette-in"><i class="fa fa-magnifying-glass" aria-hidden="true"></i>' +
            '<input type="text" id="admPaletteQ" placeholder="Search pages, leads, bookings…" autocomplete="off" ' +
                   'role="combobox" aria-expanded="true" aria-controls="admPaletteList" aria-autocomplete="list">' +
            '<kbd>Esc</kbd></div>' +
          '<ul class="adm-palette-list" id="admPaletteList" role="listbox"></ul>' +
        '</div>';
    document.body.appendChild(root);
    var input = root.querySelector('input');
    var list  = root.querySelector('ul');
    var items = [], sel = 0, lastFocus = null;

    function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }

    function render() {
        var q = input.value.trim().toLowerCase();
        var hits = pages.filter(function (p) {
            return !q || p.label.toLowerCase().indexOf(q) !== -1 || p.group.toLowerCase().indexOf(q) !== -1;
        }).slice(0, q ? 8 : 10);
        items = [];
        var html = '';
        if (q) {
            html += '<li class="adm-palette-group">Search</li>';
            [['Leads', 'fa fa-user-group', '/modules/crm/leads.php'],
             ['Service bookings', 'fa fa-calendar-check', '/modules/service_bookings/index.php']].forEach(function (s) {
                items.push(BASE + s[2] + '?q=' + encodeURIComponent(input.value.trim()));
                html += '<li class="adm-palette-item" role="option" data-i="' + (items.length - 1) + '">' +
                        '<i class="' + s[1] + '" aria-hidden="true"></i>Search ' + s[0].toLowerCase() + ' for “' + esc(input.value.trim()) + '”' +
                        '<em>' + s[0] + '</em></li>';
            });
        }
        if (hits.length) html += '<li class="adm-palette-group">' + (q ? 'Pages' : 'Go to') + '</li>';
        hits.forEach(function (p) {
            items.push(p.href);
            html += '<li class="adm-palette-item" role="option" data-i="' + (items.length - 1) + '">' +
                    '<i class="' + esc(p.icon) + '" aria-hidden="true"></i>' + esc(p.label) +
                    (p.group ? '<em>' + esc(p.group) + '</em>' : '') + '</li>';
        });
        if (!items.length) html = '<li class="adm-palette-empty">Nothing matches that.</li>';
        list.innerHTML = html;
        sel = 0;
        mark();
    }
    function mark() {
        list.querySelectorAll('.adm-palette-item').forEach(function (li) {
            var on = +li.getAttribute('data-i') === sel;
            li.classList.toggle('on', on);
            li.setAttribute('aria-selected', on ? 'true' : 'false');
            if (on) li.scrollIntoView({ block: 'nearest' });
        });
    }
    function open() {
        lastFocus = document.activeElement;
        root.hidden = false;
        input.value = '';
        render();
        setTimeout(function () { input.focus(); }, 0);
    }
    function close() {
        root.hidden = true;
        if (lastFocus && lastFocus.focus) lastFocus.focus();
    }
    function go(i) { if (items[i]) window.location.href = items[i]; }

    opener.addEventListener('click', open);
    input.addEventListener('input', render);
    input.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown') { e.preventDefault(); sel = Math.min(sel + 1, items.length - 1); mark(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); sel = Math.max(sel - 1, 0); mark(); }
        else if (e.key === 'Enter') { e.preventDefault(); go(sel); }
        else if (e.key === 'Escape') { e.preventDefault(); close(); }
    });
    list.addEventListener('click', function (e) {
        var li = e.target.closest('.adm-palette-item');
        if (li) go(+li.getAttribute('data-i'));
    });
    root.addEventListener('mousedown', function (e) { if (e.target === root) close(); });
    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && (e.key === 'k' || e.key === 'K')) {
            e.preventDefault();
            root.hidden ? open() : close();
        }
    });
    // ⌘ on a Mac, Ctrl everywhere else.
    if (/Mac|iPhone|iPad/.test(navigator.platform || '')) {
        var k = opener.querySelector('kbd');
        if (k) k.textContent = '⌘ K';
    }
}());
