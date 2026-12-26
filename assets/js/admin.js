/* ───────────────────────────────────────────────────────────────────────────
   The admin portal's shell behaviour.

   1. The search palette. Ctrl/⌘+K or the search box opens it. It finds any page
      in the menu by name, and searches leads and service bookings for what was
      typed; both pages already take ?q=, so the results open where they belong.
   2. "Need help?" opens Karl, the assistant, where she is on the page, and
      falls back to the phone link it carries.
   3. The menu's side panels. Each section of the menu is one row; its links
      open in a panel beside the menu (built in header.php, before first paint).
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

    // Every page in the menu, as the menu names it: the plain rows in the
    // sidebar, and the links in the side panels under their section's name.
    var pages = [];
    document.querySelectorAll('.app-sidebar a.nav-item[href], .nav-fly a.nav-item[href]').forEach(function (a) {
        var label = (a.querySelector('span') || a).textContent.trim();
        var icon  = (a.querySelector('i') || {}).className || 'fa fa-circle';
        var panel = a.closest('.nav-fly');
        var group = panel ? (panel.getAttribute('data-group') || '') : '';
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

/* ── The menu's side panels ──────────────────────────────────────────────────
   A pointer that rests on a section opens its panel, and one that leaves closes
   it after a moment, so the panel survives the trip across to it. A click pins
   the panel open until a click elsewhere, Esc, or another section. From the
   keyboard a section opens with Enter, Space or →, the arrows walk the links,
   and Tab leaves the panel for the next row of the menu, as if the links sat in
   the menu itself. On a phone the panel slides over the menu drawer instead,
   with a way back. */
(function () {
    'use strict';
    var side  = document.getElementById('sidebar');
    var layer = document.querySelector('.nav-fly-layer');
    if (!side || !layer) return;

    var heads  = [].slice.call(side.querySelectorAll('.nav-fly-head'));
    var finePtr = window.matchMedia('(hover: hover) and (pointer: fine)');
    var narrow  = window.matchMedia('(max-width: 768px)');
    var current = null, pinned = false, openT = null, closeT = null;

    function panelOf(h) { return document.getElementById(h.getAttribute('aria-controls')); }
    function linksOf(p) { return [].slice.call(p.querySelectorAll('a.nav-item[href]')); }
    // The rows of the menu, in order: Dashboard and the other plain links, and the sections.
    function rows() {
        return [].slice.call(side.querySelectorAll('.sidebar-nav > a.nav-item, .sidebar-nav > .nav-fly-head'))
                 .filter(function (el) { return el.offsetParent !== null; });
    }

    function place(h, p) {
        var sr = side.getBoundingClientRect();
        if (narrow.matches) {
            p.classList.add('sheet');
            p.style.left = sr.left + 'px'; p.style.top = '0px'; p.style.width = sr.width + 'px';
            p.style.removeProperty('--fly-y');
            return;
        }
        p.classList.remove('sheet');
        p.style.width = '';
        var hr = h.getBoundingClientRect(), ph = p.offsetHeight, vh = window.innerHeight;
        var top = Math.max(12, Math.min(hr.top - 12, vh - ph - 12));
        p.style.left = Math.round(sr.right + 12) + 'px';
        p.style.top  = Math.round(top) + 'px';
        // The little pointer on the panel's edge stays level with its row.
        p.style.setProperty('--fly-y', Math.round(Math.max(20, Math.min(ph - 20, hr.top + hr.height / 2 - top))) + 'px');
    }

    function open(h, how) {
        clearTimeout(openT); clearTimeout(closeT);
        if (current && current !== h) shut();
        var p = panelOf(h);
        if (!p) return;
        place(h, p);
        p.classList.add('open');
        h.setAttribute('aria-expanded', 'true');
        current = h;
        if (how && how.pin) pinned = true;
        if (how && how.focus) { var l = linksOf(p); if (l.length) l[how.focus === 'last' ? l.length - 1 : 0].focus(); }
    }
    function shut(focusHead) {
        clearTimeout(openT); clearTimeout(closeT);
        if (!current) return;
        var h = current, p = panelOf(h);
        if (p) p.classList.remove('open');
        h.setAttribute('aria-expanded', 'false');
        current = null; pinned = false;
        if (focusHead) h.focus();
    }
    function later(fn, ms) { clearTimeout(closeT); closeT = setTimeout(fn, ms); }

    heads.forEach(function (h) {
        var p = panelOf(h);
        if (!p) return;

        h.addEventListener('mouseenter', function () {
            if (!finePtr.matches) return;
            clearTimeout(closeT); clearTimeout(openT);
            if (current === h) return;
            // A moment's grace before switching, so a pointer cutting across
            // other rows on its way into an open panel does not swap it.
            openT = setTimeout(function () { open(h); }, current ? 150 : 70);
        });
        h.addEventListener('mouseleave', function () {
            clearTimeout(openT);
            if (!pinned) later(function () { if (!pinned) shut(); }, 260);
        });
        p.addEventListener('mouseenter', function () { clearTimeout(closeT); clearTimeout(openT); });
        p.addEventListener('mouseleave', function () {
            if (finePtr.matches && !pinned) later(function () { if (!pinned) shut(); }, 260);
        });

        h.addEventListener('click', function (e) {
            var byKey = e.detail === 0;                // Enter or Space
            if (current === h && (pinned || !finePtr.matches) && !byKey) { shut(); return; }
            open(h, { pin: true, focus: byKey ? 'first' : null });
        });
        h.addEventListener('keydown', function (e) {
            var r = rows(), i = r.indexOf(h);
            if (e.key === 'ArrowRight') { e.preventDefault(); open(h, { pin: true, focus: 'first' }); }
            else if (e.key === 'ArrowDown' && i < r.length - 1) { e.preventDefault(); shut(); r[i + 1].focus(); }
            else if (e.key === 'ArrowUp' && i > 0) { e.preventDefault(); shut(); r[i - 1].focus(); }
            else if (e.key === 'Escape' && current) { e.preventDefault(); shut(true); }
        });

        p.addEventListener('keydown', function (e) {
            var l = linksOf(p), i = l.indexOf(document.activeElement);
            if (e.key === 'ArrowDown') { e.preventDefault(); if (l.length) l[(i + 1) % l.length].focus(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); if (l.length) l[(i - 1 + l.length) % l.length].focus(); }
            else if (e.key === 'Home') { e.preventDefault(); if (l.length) l[0].focus(); }
            else if (e.key === 'End') { e.preventDefault(); if (l.length) l[l.length - 1].focus(); }
            else if (e.key === 'Escape' || (e.key === 'ArrowLeft' && !narrow.matches)) { e.preventDefault(); shut(true); }
            else if (e.key === 'Tab') {
                // Back into the menu, where the links would have been.
                var first = l[0], last = l[l.length - 1];
                if (e.shiftKey && document.activeElement === first) { e.preventDefault(); shut(true); }
                else if (!e.shiftKey && document.activeElement === last) {
                    e.preventDefault();
                    var r = rows(), at = r.indexOf(h);
                    shut();
                    (r[at + 1] || h).focus();
                }
            }
        });
        var back = p.querySelector('.nav-fly-back');
        if (back) back.addEventListener('click', function () { shut(true); });
    });

    // A click anywhere else puts the panel away; so does Esc from anywhere.
    document.addEventListener('mousedown', function (e) {
        if (!current) return;
        if (e.target.closest('.nav-fly') || e.target.closest('.nav-fly-head') === current) return;
        shut();
    });
    document.addEventListener('focusin', function (e) {
        if (!current) return;
        if (e.target.closest('.nav-fly') || e.target === current) return;
        shut();
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && current) shut(true); });
    // Kept beside its row as the menu scrolls or the window changes.
    function replace() { if (current) place(current, panelOf(current)); }
    side.addEventListener('scroll', replace, { passive: true });
    window.addEventListener('resize', replace);

    /* A section carries the sum of the counts on its links (unread chat,
       reservations waiting), so a number is not lost inside a closed panel.
       The counts are updated by their own pollers; this follows them. */
    heads.forEach(function (h) {
        var p = panelOf(h), out = h.querySelector('.nav-fly-count');
        if (!p || !out) return;
        function sum() {
            var n = 0;
            p.querySelectorAll('.nav-badge, [id$="NavBadge"]').forEach(function (b) {
                if (b.style.display === 'none' || b.hidden) return;
                var v = parseInt((b.textContent || '').replace(/[^\d]/g, ''), 10);
                if (v > 0) n += v;
            });
            out.hidden = n === 0;
            out.textContent = n === 0 ? '' : (n > 99 ? '99+' : String(n));
        }
        sum();
        if (window.MutationObserver) {
            new MutationObserver(sum).observe(p, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['style', 'hidden'] });
        }
    });
}());
