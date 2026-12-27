/* ───────────────────────────────────────────────────────────────────────────
   Forms open in a pop-up.

   Any link to a form page ("New lead", "Add vehicle", "Edit"...) opens that
   page in a pop-up over the page you are on, rather than taking you away from
   it. The form page is the same page as ever, loaded into a frame; the header
   draws it without the menu and the top bar when it is in one ($__modal in
   includes/header.php). So every form in the system works this way without a
   single form being rewritten, including its checks, its uploads and its
   errors.

   When the form is done it sends you on, as it always has (usually to the
   record it saved). The pop-up sees the frame leave the form, closes, and
   takes this page there, carrying the "saved" message across as a toast.
   Cancel and Back inside the pop-up simply close it.

   A form page is a page named for what it does: add, edit, new, create,
   upload, adjust, record, convert, compose, confirm or top up, as in add.php,
   edit.php, add_lead.php, keys_add.php, record_payment.php, convert_lead.php,
   compose.php or confirm_arrival.php. A link can opt in with data-modal, or out
   with data-no-modal. Ctrl/Cmd-click, a middle click or target="_blank" still
   opens a normal page, as people expect.
   ─────────────────────────────────────────────────────────────────────────── */
(function () {
    'use strict';

    var FORM_PAGE = /\/(?:add|edit|new|create|upload|adjust|record|convert|compose|confirm|topup)(?:[_-][\w-]+)?\.php$|\/[\w-]+[_-](?:add|edit|new|create)\.php$/i;
    var inFrame = window.self !== window.top;
    var inModal = document.body && document.body.classList.contains('in-modal');

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /* ── Inside a pop-up ─────────────────────────────────────────────────── */
    if (inFrame) {
        if (!inModal) return;
        var parentApi = function () { try { return window.parent.MSC_MODAL || null; } catch (e) { return null; } };
        document.addEventListener('click', function (e) {
            var a = e.target.closest && e.target.closest('a[href]');
            if (!a || a.target === '_blank' || a.hasAttribute('download')) return;
            var label = (a.textContent || '').replace(/\s+/g, ' ').trim().toLowerCase();
            var closes = a.hasAttribute('data-modal-close')
                      || /^(cancel|back|close|go back|discard)$/.test(label)
                      || /^back to\b/.test(label);
            if (closes && parentApi()) { e.preventDefault(); parentApi().close(); }
        }, true);
        // Keep the pop-up the height of the form as it grows and shrinks.
        var fit = function () { var p = parentApi(); if (p) p.fit(); };
        if (window.ResizeObserver) new ResizeObserver(fit).observe(document.body);
        window.addEventListener('load', fit);
        return;
    }

    /* ── A message the pop-up carried across ─────────────────────────────── */
    try {
        var carried = JSON.parse(sessionStorage.getItem('msc_flash') || 'null');
        if (carried && carried.msg) {
            sessionStorage.removeItem('msc_flash');
            setTimeout(function () {
                if (window.showToast) window.showToast(esc(carried.msg), carried.type || 'success', 5000);
            }, 250);
        }
    } catch (e) {}

    if (!window.bootstrap || !window.bootstrap.Modal) return;

    /* ── The pop-up ──────────────────────────────────────────────────────── */
    var root = document.createElement('div');
    root.className = 'modal fade msc-modal';
    root.id = 'mscFormModal';
    root.tabIndex = -1;
    root.setAttribute('aria-hidden', 'true');
    root.setAttribute('aria-labelledby', 'mscFormTitle');
    root.innerHTML =
        '<div class="modal-dialog modal-xl modal-dialog-centered modal-fullscreen-md-down">' +
          '<div class="modal-content">' +
            '<div class="modal-header">' +
              '<span class="msc-modal-ico" aria-hidden="true"><i class="fa fa-pen-to-square"></i></span>' +
              '<h5 class="modal-title" id="mscFormTitle">Loading…</h5>' +
              '<a class="msc-modal-full" href="#" title="Open as a full page" aria-label="Open as a full page"><i class="fa fa-up-right-and-down-left-from-center"></i></a>' +
              '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>' +
            '</div>' +
            '<div class="modal-body">' +
              '<div class="msc-modal-load" aria-live="polite"><span class="msc-spin" aria-hidden="true"></span><span>Opening the form…</span></div>' +
              '<iframe class="msc-modal-frame" title="Form" hidden></iframe>' +
            '</div>' +
          '</div>' +
        '</div>';
    document.body.appendChild(root);

    var modal   = window.bootstrap.Modal.getOrCreateInstance(root, { backdrop: 'static', keyboard: true });
    var frame   = root.querySelector('iframe');
    var title   = root.querySelector('.modal-title');
    var loading = root.querySelector('.msc-modal-load');
    var full    = root.querySelector('.msc-modal-full');
    var startPath = '';
    var leaving = false;

    function withModal(href) {
        var u = new URL(href, location.href);
        u.searchParams.set('modal', '1');
        return u.toString();
    }
    function withoutModal(href) {
        var u = new URL(href, location.href);
        u.searchParams.delete('modal');
        return u.toString();
    }
    function cleanTitle(t) {
        return String(t || 'Form').split(/\s[—–-]\s/)[0].trim() || 'Form';
    }
    function fit() {
        try {
            var doc = frame.contentWindow.document;
            var h = Math.max(doc.documentElement.scrollHeight, doc.body ? doc.body.scrollHeight : 0);
            var max = window.innerHeight - (window.innerWidth < 768 ? 64 : 150);
            frame.style.height = Math.max(260, Math.min(h, max)) + 'px';
        } catch (e) {}
    }

    function open(href) {
        startPath = new URL(href, location.href).pathname;
        leaving = false;
        title.textContent = 'Loading…';
        loading.hidden = false;
        frame.hidden = true;
        full.href = withoutModal(href);
        frame.src = withModal(href);
        modal.show();
    }
    function close() { modal.hide(); }

    frame.addEventListener('load', function () {
        if (leaving) return;
        var w = frame.contentWindow, loc, doc;
        try { loc = w.location; doc = w.document; } catch (e) { close(); return; }
        if (!loc || loc.href === 'about:blank') return;

        var path = loc.pathname;
        // The form sent us on: close, and take this page where it went.
        if (path !== startPath && !FORM_PAGE.test(path)) {
            leaving = true;
            var alert = doc.querySelector('.msc-flash');
            if (alert) {
                var cls = alert.className;
                var type = /alert-(danger|error)/.test(cls) ? 'error' : /alert-warning/.test(cls) ? 'warning' : /alert-info/.test(cls) ? 'info' : 'success';
                try { sessionStorage.setItem('msc_flash', JSON.stringify({ msg: alert.textContent.replace(/\s+/g, ' ').trim(), type: type })); } catch (e) {}
            }
            loading.hidden = false;
            frame.hidden = true;
            location.href = withoutModal(loc.href);
            return;
        }
        // Still the form (first open, a step, or its own errors): show it.
        title.textContent = cleanTitle(doc.title);
        full.href = withoutModal(loc.href);
        loading.hidden = true;
        frame.hidden = false;
        fit();
        try {
            var first = doc.querySelector('.page-body input:not([type=hidden]):not([disabled]), .page-body select, .page-body textarea');
            if (first && !doc.querySelector('.alert-danger, .is-invalid')) first.focus({ preventScroll: true });
        } catch (e) {}
    });
    root.addEventListener('hidden.bs.modal', function () {
        if (leaving) return;
        frame.src = 'about:blank';
        frame.hidden = true;
    });
    window.addEventListener('resize', function () { if (!frame.hidden) fit(); });

    window.MSC_MODAL = { open: open, close: close, fit: fit };

    /* ── Which clicks open it ────────────────────────────────────────────── */
    document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
        var a = e.target.closest && e.target.closest('a[href]');
        if (!a) return;
        if (a.hasAttribute('data-no-modal') || a.hasAttribute('download') || a.hasAttribute('data-bs-toggle')) return;
        if (a.target && a.target !== '_self') return;
        var raw = a.getAttribute('href') || '';
        if (raw === '' || raw.charAt(0) === '#' || /^(javascript|mailto|tel|sms|whatsapp):/i.test(raw)) return;
        var u;
        try { u = new URL(a.href, location.href); } catch (err) { return; }
        if (u.origin !== location.origin) return;
        if (!a.hasAttribute('data-modal') && !FORM_PAGE.test(u.pathname)) return;
        e.preventDefault();
        open(u.toString());
    });
}());
