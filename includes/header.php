<?php
ob_start();
/* The workshop wears its own interface — a light surface and the workshop's
   own menu — and it wears it on ordinary module pages too, not only on its
   dashboard. wkChromeActive() decides; everything below just asks. */
require_once __DIR__ . '/../modules/workshop/_shell.php';
require_once __DIR__ . '/../modules/finance/_shell.php';
require_once __DIR__ . '/../modules/crm/_shell.php';
require_once __DIR__ . '/../modules/inventory/_shell.php';
require_once __DIR__ . '/../modules/hr/_shell.php';
$__wk          = wkChromeActive();
$__fin         = !$__wk && finChromeActive();
/* Sales & CRM: Customer Relations always, an administrator once stepped in. */
$__crm         = !$__wk && !$__fin && crmChromeActive();
/* Inventory: an administrator once stepped in. */
$__ivp         = !$__wk && !$__fin && !$__crm && ivpChromeActive();
/* HR: the HR manager always, an administrator once stepped in. */
$__hrp         = !$__wk && !$__fin && !$__crm && !$__ivp && hrpChromeActive();
$__portalShell = $__wk || $__fin || $__crm || $__ivp || $__hrp;
/* The Inventory dashboard keeps its look when opened outside the portal. */
$__ivpCss      = $__ivp || !empty($ivpLookOutsidePortal);
/* So does the HR dashboard. */
$__hrpCss      = $__hrp || !empty($hrpLookOutsidePortal);
/* A page can ask for the Sales & CRM look outside the portal too: the CRM
   dashboard does, for the sales roles who open it from their own menu. */
$__crmCss      = $__crm || !empty($crmLookOutsidePortal);
/* The administration tier wears the admin portal (assets/css/admin.css): the
   same pages in the house's maroon, gold and cream. Not inside the workshop or
   finance portals, which keep their own interface; and impersonating somebody
   shows their screens, not ours, because authRole() is then theirs. */
$__adm         = !$__portalShell && function_exists('authRole') && in_array(authRole(), ['admin', 'super_admin'], true);
/* Pop-up mode. Forms open in a pop-up over the page they were opened from
   (assets/js/modal-forms.js loads them in a frame). A page shown that way is
   drawn without the sidebar, the top bar and the pollers: just the page. It is
   recognised by ?modal=1, or by the browser saying the page is being loaded
   into a frame, which also holds after a form posts and redirects inside it.
   No page in the system frames another for any other reason (the only other
   frames show e-mail bodies and a video). */
$__modal       = (($_GET['modal'] ?? '') === '1')
              || strtolower((string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '')) === 'iframe';
/* The glass interface and the picture behind it (Settings › Appearance; see
   includes/appearance.php and assets/css/glass.css). Not inside a pop-up: a
   form there sits on the pop-up's own frosted pane and reads best solid. */
require_once __DIR__ . '/appearance.php';
$__ui    = uiAppearance();
$__glass = $__ui['glass'] && !$__modal;
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title><?= isset($pageTitle) ? e($pageTitle) . ' — ' : '' ?><?= e(getSetting('company_name', APP_NAME)) ?></title>

<!-- Theme — applied before first paint. Dark is the default;
     light only when the user explicitly switched to it. The workshop follows
     the same switch as everything else. -->
<script>
(function () {
    try {
        if (localStorage.getItem('mascardiTheme') !== 'light') {
            document.documentElement.setAttribute('data-theme', 'dark');
        }
    } catch (e) {
        document.documentElement.setAttribute('data-theme', 'dark');
    }
}());
</script>

<!-- PWA — Web App Manifest -->
<link rel="manifest" href="<?= BASE_URL ?>/manifest.php">

<!-- PWA — Theme & status bar (dark is the app default) -->
<meta name="theme-color" content="#0a0f1e">
<meta name="color-scheme" content="dark light">
<meta name="mobile-web-app-capable" content="yes">
<meta name="application-name" content="<?= e(getSetting('company_name', APP_NAME)) ?>">

<!-- PWA — Apple / iOS / iPadOS -->
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="<?= e(getSetting('company_name', APP_NAME)) ?>">
<?php /* MUST be a PNG. This pointed at icon.svg, which iOS and iPadOS silently
         ignore for apple-touch-icon — "Add to Home Screen" on an iPad produced a
         blank tile or a screenshot of the page instead of the app icon. Safari
         does not read the manifest icons for this, so the PNG has to be declared
         here explicitly. */ ?>
<?php $__iconV = (int) @filemtime(BASE_PATH . '/assets/images/icons/favicon.ico'); ?>
<link rel="apple-touch-icon" sizes="180x180" href="<?= BASE_URL ?>/assets/images/icons/apple-touch-icon.png?v=<?= $__iconV ?>">
<link rel="apple-touch-icon" sizes="192x192" href="<?= BASE_URL ?>/assets/images/icons/icon-192.png?v=<?= $__iconV ?>">
<link rel="apple-touch-icon" sizes="512x512" href="<?= BASE_URL ?>/assets/images/icons/icon-512.png?v=<?= $__iconV ?>">
<link rel="apple-touch-icon" href="<?= BASE_URL ?>/assets/images/icons/apple-touch-icon.png?v=<?= $__iconV ?>">

<!-- PWA — Microsoft (Edge/Windows) -->
<meta name="msapplication-TileColor" content="#2563eb">
<meta name="msapplication-tap-highlight" content="no">

<!-- SEO / sharing -->
<meta name="description" content="Showroom Management — fleet, workshop, sales and finance.">
<?php /* The house mark, not the generic car SVG that used to sit here. Chrome
         prefers an SVG over every other icon offered, so while that file was
         listed it was the only thing that ever reached a tab. */ ?>
<link rel="icon" href="<?= BASE_URL ?>/assets/images/icons/favicon.ico?v=<?= $__iconV ?>" sizes="any">
<link rel="icon" type="image/png" sizes="16x16" href="<?= BASE_URL ?>/assets/images/icons/icon-16.png?v=<?= $__iconV ?>">
<link rel="icon" type="image/png" sizes="32x32" href="<?= BASE_URL ?>/assets/images/icons/icon-32.png?v=<?= $__iconV ?>">
<link rel="icon" type="image/png" sizes="48x48" href="<?= BASE_URL ?>/assets/images/icons/icon-48.png?v=<?= $__iconV ?>">

<!-- Fonts -->

<!-- CDN preconnect — eliminates DNS + TCP round-trip latency on first visit -->
<link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
<link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
<link rel="preconnect" href="https://cdn.datatables.net" crossorigin>
<link rel="preconnect" href="https://code.jquery.com" crossorigin>
<link rel="dns-prefetch" href="https://cdn.jsdelivr.net">
<link rel="dns-prefetch" href="https://cdnjs.cloudflare.com">
<link rel="dns-prefetch" href="https://cdn.datatables.net">
<link rel="dns-prefetch" href="https://code.jquery.com">

<!-- Bootstrap 5 — render-critical, load synchronously -->
<?php /* Served from this site rather than a CDN. Two third-party origins each
         cost a DNS lookup, a TLS handshake and a fetch before the browser is
         allowed to paint anything at all -- which is why the page sat blank
         and then appeared all at once. From here they are compressed and
         cached for a year by the rules in .htaccess. */ ?>
<link href="<?= BASE_URL ?>/assets/vendor/bootstrap/bootstrap.min.css?v=5.3.3" rel="stylesheet">
<!-- Font Awesome 6 — render-critical (icons visible on initial paint), load synchronously -->
<link href="<?= BASE_URL ?>/assets/vendor/fontawesome/css/all.min.css?v=6.5.0" rel="stylesheet">
<!-- DataTables CSS — deferred; only needed for sort arrows & pagination chrome -->
<link rel="preload" href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css" as="style" onload="this.onload=null;this.rel='stylesheet'">
<noscript><link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css"></noscript>
<!-- Select2 CSS — deferred; only needed once user opens a styled dropdown -->
<link rel="preload" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" as="style" onload="this.onload=null;this.rel='stylesheet'">
<link rel="preload" href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" as="style" onload="this.onload=null;this.rel='stylesheet'">
<noscript>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css">
</noscript>
<!-- Custom — cache-busted so changes always load -->
<?php /* The typeface, from this site. style.css used to @import it from
         Google, which is a blocking round trip the browser cannot even
         begin until style.css itself has arrived. */ ?>
<link rel="preload" as="font" type="font/woff2" crossorigin
      href="<?= BASE_URL ?>/assets/vendor/inter/inter-latin.woff2">
<link href="<?= BASE_URL ?>/assets/vendor/inter/inter.css?v=1" rel="stylesheet">
<link href="<?= BASE_URL ?>/assets/css/style.css?v=<?= @filemtime(BASE_PATH . '/assets/css/style.css') ?: time() ?>" rel="stylesheet">
<?php if ($__portalShell || $__crmCss || $__ivpCss || $__hrpCss): ?>
<link href="<?= BASE_URL ?>/assets/css/workshop.css?v=<?= (int) @filemtime(BASE_PATH . '/assets/css/workshop.css') ?>" rel="stylesheet">
<?php endif; ?>
<?php if ($__ivpCss): ?>
<link href="<?= BASE_URL ?>/assets/css/inventory.css?v=<?= (int) @filemtime(BASE_PATH . '/assets/css/inventory.css') ?>" rel="stylesheet">
<?php endif; ?>
<?php if ($__hrpCss): ?>
<link href="<?= BASE_URL ?>/assets/css/hr.css?v=<?= (int) @filemtime(BASE_PATH . '/assets/css/hr.css') ?>" rel="stylesheet">
<?php endif; ?>
<?php if ($__crmCss): ?>
<link href="<?= BASE_URL ?>/assets/css/crm.css?v=<?= (int) @filemtime(BASE_PATH . '/assets/css/crm.css') ?>" rel="stylesheet">
<?php endif; ?>
<?php if ($__adm): ?>
<link href="<?= BASE_URL ?>/assets/css/admin.css?v=<?= (int) @filemtime(BASE_PATH . '/assets/css/admin.css') ?>" rel="stylesheet">
<script src="<?= BASE_URL ?>/assets/js/admin.js?v=<?= (int) @filemtime(BASE_PATH . '/assets/js/admin.js') ?>" defer></script>
<?php endif; ?>
<?php /* A page's own stylesheet, when it has one: $pageStyles = ['leads.css']. */
foreach ((array)($pageStyles ?? []) as $__ps):
    if (!preg_match('/^[\w.-]+\.css$/', (string)$__ps)) continue; ?>
<link href="<?= BASE_URL ?>/assets/css/<?= e($__ps) ?>?v=<?= (int) @filemtime(BASE_PATH . '/assets/css/' . $__ps) ?>" rel="stylesheet">
<?php endforeach; ?>
<?php /* Last of all: the few tokens the newer pages need, the neon on the
         cards and the pop-up forms. The colours themselves are the system's
         own (style.css and the portal sheets). See the top of theme.css. */ ?>
<link href="<?= BASE_URL ?>/assets/css/theme.css?v=<?= (int) @filemtime(BASE_PATH . '/assets/css/theme.css') ?>" rel="stylesheet">
<?php /* Always loaded, inert without body.glass, so Settings › Appearance can
         preview glass being switched on without a reload. */ ?>
<link href="<?= BASE_URL ?>/assets/css/glass.css?v=<?= (int) @filemtime(BASE_PATH . '/assets/css/glass.css') ?>" rel="stylesheet">
<?php if ($__glass && $__ui['scene'] === 'photo' && $__ui['photo'] !== ''): ?>
<link rel="preload" as="image" href="<?= e($__ui['photo']) ?>">
<?php endif; ?>
<meta name="csrf-token" content="<?= csrfToken() ?>">

<!-- PWA — capture install prompt BEFORE any other scripts load -->
<script>
window.__pwaBeforeInstall = null;
window.addEventListener('beforeinstallprompt', function(e) {
    // Do NOT call e.preventDefault() — without it Chrome shows its own
    // native install UI (address-bar icon / Android mini-infobar) automatically.
    // We also store the event so our custom banner can call .prompt() too.
    window.__pwaBeforeInstall = e;
    console.log('[PWA] beforeinstallprompt fired ✓');
});
</script>
</head>
<?php
$__bodyClass = $__portalShell
    ? 'wk wk-embed' . ($__crm ? ' crm-portal crm-tone' : '') . ($__ivp ? ' ivp-portal ivp-tone' : '')
                    . ($__hrp ? ' hrp-portal hrp-tone' : '')
    : ($__adm ? 'adm' : '');
if ($__modal) $__bodyClass = trim($__bodyClass . ' in-modal');
if ($__glass) $__bodyClass = trim($__bodyClass . ' glass');
?>
<body<?= $__bodyClass !== '' ? ' class="' . $__bodyClass . '"' : '' ?> data-bg="<?= e($__ui['scene']) ?>" style="<?= e(uiAppearanceStyle($__ui)) ?>">
<div class="glass-bg" aria-hidden="true"></div>
<?php requireLogin(); $__user = authUser(); ?>

<!-- ── App Shell ────────────────────────────────────────── -->
<div id="appShell" style="display:flex;min-height:100vh">

<?php if (!$__modal): /* in a pop-up: no menu, no top bar, no pollers (see $__modal above) */ ?>
<?php include __DIR__ . '/sidebar.php'; ?>
<script>
/* ── Collapsible sidebar groups ────────────────────────────────────────────
   Turns each section heading (Fleet, Workshop, Finance, …) into an accordion
   so a long menu stays scannable instead of needing constant scrolling.

   Built by walking the DOM rather than restructuring the sidebar PHP: every
   item there sits behind its own canAccess() check and sections end implicitly
   at the next heading, so hand-wrapping 13 sections in markup would be a lot of
   nested-conditional surgery for no extra benefit. This adapts automatically as
   sections are added or permissions hide them.

   Runs inline immediately after the sidebar markup (before the scroll-restore
   below) so collapsing happens before first paint — no flash of a fully
   expanded menu, and the scroll offset is restored against the final height. */
(function () {
    var KEY = 'msc_sidebar_groups';
    var nav = document.querySelector('.app-sidebar .sidebar-nav');
    if (!nav) return;
    // A sidebar can opt out (see sidebar_admin.php) — short menus are worse off
    // grouped, and one whose every link sits under a heading renders empty.
    if (nav.getAttribute('data-accordion') === 'off') return;

    var state = {};
    try { state = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { state = {}; }

    var heads = Array.prototype.slice.call(nav.querySelectorAll('.nav-section'));
    if (!heads.length) return;

    /* The admin portal reads the menu differently: each section is one slim row,
       and its links open in a panel beside the menu, on hover or on a click,
       rather than unfolding underneath and pushing the rest of the menu down.

       The panels are built here, before first paint, so the menu never shows
       itself unfolded first. They are lifted out of the sidebar into a layer of
       their own at the end of <body>: inside the sidebar they would be clipped
       by its scrolling and caught by the entrance animation of its rows.
       admin.js opens and closes them. */
    if (document.body && document.body.classList.contains('adm')) {
        var ICONS = {
            'fleet': 'fa-car-side', 'imports': 'fa-ship', 'dispatch & team': 'fa-truck-fast',
            'team': 'fa-people-group', 'operations': 'fa-gears', 'workshop': 'fa-screwdriver-wrench',
            'inventory': 'fa-warehouse', 'sales & crm': 'fa-handshake', 'finance': 'fa-coins',
            'finance / mfs': 'fa-coins',
            'human resources': 'fa-user-tie', 'analytics': 'fa-chart-line',
            'communication': 'fa-comments', 'administration': 'fa-shield-halved'
        };
        /* The order the sections stand in on the admin portal. The sidebar's
           markup is shared with every other role and keeps its own order; this
           one is the admin portal's. A section not named here goes before
           Administration, which stays last. */
        var ORDER = ['inventory', 'sales & crm', 'operations', 'finance / mfs', 'workshop',
                     'human resources', 'communication', 'administration'];
        var rank = function (label) {
            var i = ORDER.indexOf(label);
            return i === -1 ? ORDER.length - 1.5 : i;
        };
        var built = [];
        var layer = document.createElement('div');
        layer.className = 'nav-fly-layer';
        heads.forEach(function (head, i) {
            var members = [], n = head.nextElementSibling;
            while (n && !n.classList.contains('nav-section')) {
                if (n.tagName !== 'SCRIPT') members.push(n);
                n = n.nextElementSibling;
            }
            if (!members.length) { head.parentNode.removeChild(head); return; }

            var label = (head.textContent || '').trim();
            var icon  = ICONS[label.toLowerCase()];
            if (!icon) {   // a section added later: borrow its first link's icon
                var fi = members[0].querySelector && members[0].querySelector('i.fa, i[class*="fa-"]');
                var m = fi && /\bfa-(?!solid|regular|fw)[\w-]+/.exec(fi.className);
                icon = m ? m[0] : 'fa-folder-open';
            }
            var id = 'navFly' + i;

            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'nav-fly-head';
            btn.id = id + 'Head';
            btn.setAttribute('aria-haspopup', 'true');
            btn.setAttribute('aria-expanded', 'false');
            btn.setAttribute('aria-controls', id);
            btn.innerHTML = '<i class="fa ' + icon + ' gi" aria-hidden="true"></i><span class="lbl"></span>'
                          + '<span class="nav-fly-count" hidden></span>'
                          + '<i class="fa fa-chevron-right chev" aria-hidden="true"></i>';
            btn.querySelector('.lbl').textContent = label;

            var panel = document.createElement('div');
            panel.className = 'nav-fly';
            panel.id = id;
            panel.setAttribute('role', 'group');
            panel.setAttribute('aria-labelledby', id + 'Title');
            panel.setAttribute('data-group', label);
            panel.innerHTML = '<div class="nav-fly-top">'
                            +   '<button type="button" class="nav-fly-back" aria-label="Back to the menu"><i class="fa fa-arrow-left" aria-hidden="true"></i></button>'
                            +   '<span class="gi" aria-hidden="true"><i class="fa ' + icon + '"></i></span>'
                            +   '<span class="nav-fly-title"><b id="' + id + 'Title"></b><em></em></span>'
                            + '</div><div class="nav-fly-list"></div>';
            panel.querySelector('b').textContent = label;
            var list = panel.querySelector('.nav-fly-list');
            members.forEach(function (el) { list.appendChild(el); });
            var count = list.querySelectorAll('a.nav-item').length;
            panel.querySelector('em').textContent = count + (count === 1 ? ' module' : ' modules');
            if (count > 8) panel.classList.add('wide');   // two columns rather than a tower
            if (list.querySelector('.nav-item.active')) btn.classList.add('has-active');

            head.parentNode.replaceChild(btn, head);
            layer.appendChild(panel);
            built.push({ btn: btn, rank: rank(label.toLowerCase()), at: built.length });
        });
        // Put the section rows in that order, where the first of them stood
        // (just after the Dashboard link).
        if (built.length) {
            var mark = document.createComment('sections');
            built[0].btn.parentNode.insertBefore(mark, built[0].btn);
            built.sort(function (a, b) { return a.rank - b.rank || a.at - b.at; });
            var ref = mark;
            built.forEach(function (s) { ref.parentNode.insertBefore(s.btn, ref.nextSibling); ref = s.btn; });
            mark.parentNode.removeChild(mark);
        }
        document.body.appendChild(layer);
        return;
    }

    // Is there any link that is NOT inside a collapsible group?
    //
    // The full staff sidebar opens with a "Dashboard" link before the first
    // heading, so collapsing every group still leaves something to click. The
    // super-admin sidebar (sidebar_admin.php) starts with a heading instead, so
    // every one of its links lives inside a group — collapsing all of them by
    // default left that panel looking completely empty, which is exactly how it
    // was reported. Groups still default to closed as intended; this only
    // guarantees the menu is never blank.
    var firstHead = nav.querySelector('.nav-section');
    var hasUngrouped = false;
    for (var p = nav.firstElementChild; p && p !== firstHead; p = p.nextElementSibling) {
        if (p.classList && p.classList.contains('nav-item')) { hasUngrouped = true; break; }
    }

    var groups = [];   // filled below, then used to guarantee something is open

    heads.forEach(function (head) {
        // Collect everything up to the next section heading. <script> siblings
        // (the chat / WhatsApp badge pollers) are deliberately left where they
        // are — they have already executed and there is nothing to gain from
        // relocating them inside a collapsible container.
        var members = [], n = head.nextElementSibling;
        while (n && !n.classList.contains('nav-section')) {
            if (n.tagName !== 'SCRIPT') members.push(n);
            n = n.nextElementSibling;
        }
        if (!members.length) { head.style.display = 'none'; return; }  // permissions emptied it

        var label = (head.textContent || '').trim();
        var body  = document.createElement('div');
        var inner = document.createElement('div');
        body.className  = 'nav-group-body';
        inner.className = 'nav-group-inner';
        body.appendChild(inner);
        head.parentNode.insertBefore(body, head.nextSibling);
        members.forEach(function (m) { inner.appendChild(m); });

        head.classList.add('nav-group-head');
        head.setAttribute('role', 'button');
        head.setAttribute('tabindex', '0');
        head.innerHTML = '<span>' + label + '</span>'
                       + '<span class="nav-group-dot" aria-hidden="true"></span>'
                       + '<i class="fa fa-chevron-down nav-caret" aria-hidden="true"></i>';

        // Closed by default. Only an explicit user action opens a group — the
        // system never expands one on its own, including the group holding the
        // current page (a dot on the heading marks that instead). A group the
        // user opened stays open as they navigate, until they close it again.
        var hasActive = !!inner.querySelector('.nav-item.active');
        var collapsed = state[label] !== 1;

        function apply(isCollapsed, save) {
            head.classList.toggle('is-collapsed', isCollapsed);
            body.classList.toggle('is-collapsed', isCollapsed);
            head.setAttribute('aria-expanded', String(!isCollapsed));
            head.classList.toggle('has-active-hidden', isCollapsed && hasActive);
            if (save) {
                state[label] = isCollapsed ? 0 : 1;
                try { localStorage.setItem(KEY, JSON.stringify(state)); } catch (e) {}
            }
        }
        apply(collapsed, false);

        function toggle() { apply(!body.classList.contains('is-collapsed'), true); }
        head.addEventListener('click', toggle);
        head.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); }
        });

        groups.push({ head: head, body: body, apply: apply, hasActive: hasActive });
    });

    // Safety net: when nothing sits outside a group, never render a menu with
    // no links showing. Opens the group holding the current page, falling back
    // to the first one. Saved so it survives navigation, and so a user who then
    // closes it keeps their choice — this only ever fires when the menu would
    // otherwise be empty.
    if (!hasUngrouped && groups.length) {
        var anyOpen = groups.some(function (g) { return !g.body.classList.contains('is-collapsed'); });
        if (!anyOpen) {
            var target = null;
            for (var i = 0; i < groups.length; i++) {
                if (groups[i].hasActive) { target = groups[i]; break; }
            }
            (target || groups[0]).apply(false, true);
        }
    }
}());
</script>
<script>
/* Keep the sidebar where the user left it.
   Every page here is a full server render, so the sidebar rebuilt scrolled to
   the top on each navigation — click a module near the bottom of a long menu
   and the next page threw you back to the top to find your place again.
   This restores the previous scroll offset.

   Deliberately inline and placed immediately after the sidebar markup rather
   than in main.js: at this point the menu is parsed and stylesheets (in <head>)
   have applied, so the offset is set before the first paint and there is no
   visible jump. Running it on DOMContentLoaded would flash at the top first.

   sessionStorage, not localStorage — the position should follow the current
   working session per tab, not persist for days. */
(function () {
    var KEY = 'msc_sidebar_scroll';
    var el  = document.querySelector('.app-sidebar');
    if (!el) return;

    try {
        var y = parseInt(sessionStorage.getItem(KEY) || '0', 10);
        // Browsers clamp an over-large value, so a shorter menu on the next
        // page (e.g. a different role's sidebar) is handled automatically.
        if (y > 0) el.scrollTop = y;
    } catch (e) { /* private mode / storage disabled — just start at the top */ }

    // Throttle writes to one per frame; the scroll event fires very rapidly.
    var queued = false;
    el.addEventListener('scroll', function () {
        if (queued) return;
        queued = true;
        requestAnimationFrame(function () {
            queued = false;
            try { sessionStorage.setItem(KEY, String(el.scrollTop)); } catch (e) {}
        });
    }, { passive: true });
}());
</script>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<?php endif; // the menu ?>

<div class="main-wrap" style="flex:1;min-width:0;display:flex;flex-direction:column">

<?php if (!$__modal): ?>
<!-- ── Top Navbar ─────────────────────────────────────── -->
<?php if (impersonating()): $__real = realUser(); $__as = authUser(); ?>
<?php /* The single most likely way this feature goes wrong is somebody
         forgetting they are inside another account and then wondering why the
         system is behaving oddly -- or worse, not wondering. So it says so on
         every page, in a colour nothing else on the screen uses, above
         everything, and the way out is right there in it. */ ?>
<div class="imp-band" role="status">
    <div class="imp-band-in">
        <span class="imp-band-txt">
            <i class="fa fa-user-secret me-2"></i>
            You are <strong><?= e((string)($__real['name'] ?? 'an administrator')) ?></strong>,
            acting as <strong><?= e((string)($__as['name'] ?? '')) ?></strong>
            <span class="imp-band-dim">(<?= e((string)($__as['username'] ?? '')) ?>
            &middot; <?= e(str_replace('_', ' ', (string)($__as['role'] ?? ''))) ?>)</span>.
            <span class="imp-band-dim">Everything you do is recorded under your own name.</span>
        </span>
        <form method="POST" action="<?= BASE_URL ?>/modules/users/impersonate.php" class="m-0">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="stop">
            <button class="imp-band-out" type="submit">
                <i class="fa fa-arrow-right-from-bracket me-1"></i>Return to my account
            </button>
        </form>
    </div>
</div>
<style>
.imp-band {
    position: sticky; top: 0; z-index: 1080;
    background: repeating-linear-gradient(135deg, #7c2d12 0 14px, #9a3412 14px 28px);
    color: #fff; box-shadow: 0 2px 10px rgba(0,0,0,.35);
}
.imp-band-in {
    display: flex; align-items: center; justify-content: space-between; gap: 14px;
    flex-wrap: wrap; padding: 9px 18px; font-size: 13px; line-height: 1.5;
}
.imp-band-txt  { min-width: 0; }
.imp-band-dim  { opacity: .78; }
.imp-band-out {
    flex-shrink: 0; border: 1px solid rgba(255,255,255,.55); background: rgba(0,0,0,.22);
    color: #fff; border-radius: 7px; padding: 5px 13px; font-size: 12.5px; font-weight: 600;
    cursor: pointer; white-space: nowrap;
}
.imp-band-out:hover { background: #fff; color: #7c2d12; border-color: #fff; }
@media (max-width: 575px) { .imp-band-in { font-size: 12px; padding: 8px 12px; } }
@media print { .imp-band { display: none; } }
</style>
<?php endif; ?>

<header class="app-topbar">
    <div class="topbar-left">
        <button class="toggle-btn" id="sidebarToggle" title="Toggle menu">
            <i class="fa fa-bars"></i>
        </button>
        <?php if ($__adm): ?>
        <div class="adm-titles">
            <h1 class="topbar-title m-0"><?= isset($pageTitle) ? e($pageTitle) : 'Dashboard' ?></h1>
            <?php if (!empty($pageSubtitle)): ?><span class="adm-subtitle"><?= e($pageSubtitle) ?></span><?php endif; ?>
        </div>
        <?php /* Opens the search palette (assets/js/admin.js): every page in the
                 menu, and a search of leads and service bookings. */ ?>
        <button type="button" class="adm-search" id="admSearchOpen" aria-haspopup="dialog" aria-label="Search">
            <i class="fa fa-magnifying-glass" aria-hidden="true"></i>
            <span>Search leads, bookings, pages…</span>
            <kbd>Ctrl K</kbd>
        </button>
        <?php else: ?>
        <span class="topbar-title"><?= isset($pageTitle) ? e($pageTitle) : 'Dashboard' ?></span>
        <?php endif; ?>
        <?php if ($__wk): ?>
        <form class="wk-top-search" role="search" action="<?= BASE_URL ?>/modules/jobs/index.php" method="get">
            <i class="fa fa-magnifying-glass" aria-hidden="true"></i>
            <input type="search" name="q" placeholder="Search job cards, vehicles, registrations…"
                   aria-label="Search job cards" value="<?= e((string)($_GET['q'] ?? '')) ?>">
        </form>
        <?php elseif ($__fin): ?>
        <form class="wk-top-search" role="search" action="<?= BASE_URL ?>/modules/finance/receivables.php" method="get">
            <i class="fa fa-magnifying-glass" aria-hidden="true"></i>
            <input type="hidden" name="year" value="<?= e((string)($_GET['year'] ?? 'all')) ?>">
            <input type="search" name="q" placeholder="Search credit accounts, buyers, registrations…"
                   aria-label="Search credit accounts" value="<?= e((string)($_GET['q'] ?? '')) ?>">
        </form>
        <?php elseif ($__crm): ?>
        <?php /* The leads list reads ?q= against name, phone, email, the car
                 asked about and the campaign; an agent's search stays inside
                 their own leads, as the list itself does. */ ?>
        <form class="wk-top-search" role="search" action="<?= BASE_URL ?>/modules/crm/leads.php" method="get">
            <i class="fa fa-magnifying-glass" aria-hidden="true"></i>
            <input type="search" name="q" placeholder="Search leads by name, phone or car…"
                   aria-label="Search leads" value="<?= str_contains((string)($_SERVER['REQUEST_URI'] ?? ''), '/modules/crm/leads') ? e((string)($_GET['q'] ?? '')) : '' ?>">
        </form>
        <?php elseif ($__ivp && canAccess('inventory')): ?>
        <?php /* The parts list reads ?q= against name and part number; the
                 vehicle list filters as you type on its own page. */ ?>
        <form class="wk-top-search" role="search" action="<?= BASE_URL ?>/modules/inventory/index.php" method="get">
            <i class="fa fa-magnifying-glass" aria-hidden="true"></i>
            <input type="search" name="q" placeholder="Search parts by name or part number…"
                   aria-label="Search parts" value="<?= str_contains((string)($_SERVER['REQUEST_URI'] ?? ''), '/modules/inventory/index') ? e((string)($_GET['q'] ?? '')) : '' ?>">
        </form>
        <?php elseif ($__hrp && canAccess('hr')): ?>
        <?php /* The employee register reads ?q= against name, phone, employee
                 number, job title and department. */ ?>
        <form class="wk-top-search" role="search" action="<?= BASE_URL ?>/modules/hr/employees.php" method="get">
            <i class="fa fa-magnifying-glass" aria-hidden="true"></i>
            <input type="search" name="q" placeholder="Search employees by name, number or job…"
                   aria-label="Search employees" value="<?= str_contains((string)($_SERVER['REQUEST_URI'] ?? ''), '/modules/hr/employees') ? e((string)($_GET['q'] ?? '')) : '' ?>">
        </form>
        <?php endif; ?>
    </div>

    <div class="topbar-right">
        <?php
        require_once __DIR__ . '/notifications.php';
        $__notifCount = getUnreadNotificationCount((int)$__user['id']);
        try { $__ls = getDashboardStats()['low_stock']; } catch (Exception $e) { $__ls = 0; }
        if ($__ls > 0): ?>
        <a href="<?= BASE_URL ?>/modules/inventory/reorder.php"
           class="topbar-alert d-none d-md-flex">
            <i class="fa fa-triangle-exclamation"></i> <?= $__ls ?> low stock
        </a>
        <?php endif; ?>

        <?php if ($__adm):
            /* The database's date, not PHP's: PHP runs UTC here, so after
               midnight in Nairobi date() still shows yesterday. */
            try { $__today = new DateTimeImmutable((string)getDB()->query('SELECT CURDATE()')->fetchColumn()); }
            catch (\Throwable $e) { $__today = new DateTimeImmutable('today'); } ?>
        <span class="adm-date d-none d-lg-inline-flex"><i class="fa fa-calendar" aria-hidden="true"></i><?= e($__today->format('D, M j, Y')) ?></span>
        <?php else: ?>
        <span class="topbar-date d-none d-lg-inline"><?= date('d M Y') ?></span>
        <?php endif; ?>

        <?php /* Karl — sits immediately before the bell. Loaded here rather than
                 in the footer so she is present in the navbar itself; the file
                 returns early for the public visitors-book account. */ ?>
        <?php
        try {
            require_once __DIR__ . '/../modules/carl/_skills.php';
            carlMigrate(getDB());
            include __DIR__ . '/carl_widget.php';
        } catch (\Throwable $__carlErr) {
            error_log('carl widget: ' . $__carlErr->getMessage());
        }
        ?>

        <!-- Notifications bell -->
        <div class="dropdown">
            <button type="button" class="topbar-icon-btn position-relative" id="notifBell"
                    data-bs-toggle="dropdown" aria-expanded="false" title="Notifications">
                <i class="fa fa-bell"></i>
                <span class="notif-badge" id="notifBadge"
                      style="<?= $__notifCount > 0 ? '' : 'display:none' ?>">
                    <?= $__notifCount > 99 ? '99+' : $__notifCount ?>
                </span>
            </button>
            <div class="dropdown-menu dropdown-menu-end notif-panel p-0"
                 aria-labelledby="notifBell" style="width:360px;max-height:500px;overflow-y:auto">
                <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom sticky-top" style="background:inherit">
                    <span class="fw-semibold" style="font-size:13px">Notifications</span>
                    <button class="btn btn-xs btn-outline-secondary" id="markAllRead">Mark all read</button>
                </div>
                <div id="notifList">
                    <div class="notif-empty"><i class="fa fa-bell-slash fa-lg mb-2 d-block"></i>No notifications yet</div>
                </div>
                <div class="sticky-bottom border-top text-center py-2" style="background:inherit">
                    <a href="<?= BASE_URL ?>/modules/notifications/index.php"
                       class="text-primary small fw-medium text-decoration-none">
                        View all notifications <i class="fa fa-arrow-right ms-1" style="font-size:10px"></i>
                    </a>
                </div>
            </div>
        </div>

        <!-- Install App button (hidden until installable or on iOS) -->
        <button id="pwaInstallTopbarBtn" class="topbar-icon-btn d-none" title="Install App"
                style="color:#2563eb" aria-label="Install App">
            <i class="fa fa-download"></i>
        </button>

        <!-- Network status indicator -->
        <span id="networkStatusDot" class="network-dot network-online" title="Online"></span>

        <!-- Dark mode toggle -->
        <button class="topbar-icon-btn" id="themeToggle" title="Toggle dark mode">
            <i class="fa fa-moon" id="themeIcon"></i>
        </button>

        <?php
        // Fetch profile image for topbar (add column silently if missing)
        try { $__profileImg = $__user['profile_image'] ?? null; } catch (\Throwable $_) { $__profileImg = null; }
        if (!isset($__profileImg)) {
            try {
                $__pRow = getDB()->prepare("SELECT profile_image FROM users WHERE id=?");
                $__pRow->execute([$__user['id']]);
                $__profileImg = $__pRow->fetchColumn() ?: null;
            } catch (\Throwable $_) { $__profileImg = null; }
        }
        ?>
        <!-- User dropdown -->
        <div class="dropdown">
            <button type="button" class="topbar-user dropdown-toggle"
                    id="userDropdown" data-bs-toggle="dropdown" aria-expanded="false">
                <?php if ($__profileImg): ?>
                <img src="<?= BASE_URL ?>/uploads/profiles/<?= e($__profileImg) ?>"
                     class="topbar-avatar rounded-circle" style="object-fit:cover;padding:0"
                     loading="eager" decoding="async">
                <?php else: ?>
                <div class="topbar-avatar"><?= strtoupper(substr($__user['name'], 0, 1)) ?></div>
                <?php endif; ?>
                <div class="d-none d-md-block">
                    <div class="topbar-username"><?= e($__user['name']) ?></div>
                    <div class="topbar-userrole"><?= ucwords(str_replace('_',' ',e($__user['role']))) ?></div>
                </div>
                <i class="fa fa-chevron-down topbar-chevron d-none d-md-inline ms-1"></i>
            </button>
            <ul class="dropdown-menu dropdown-menu-end topbar-dropdown" aria-labelledby="userDropdown">
                <li>
                    <div class="dd-user-info">
                        <?php if ($__profileImg): ?>
                        <img src="<?= BASE_URL ?>/uploads/profiles/<?= e($__profileImg) ?>"
                             class="rounded-circle border mb-2" loading="eager" decoding="async"
                             style="width:48px;height:48px;object-fit:cover;display:block;margin:0 auto 8px">
                        <?php endif; ?>
                        <div class="dd-user-name"><?= e($__user['name']) ?></div>
                        <div class="dd-user-role"><?= ucwords(str_replace('_',' ',e($__user['role']))) ?></div>
                    </div>
                </li>
                <li><a class="dropdown-item" href="<?= BASE_URL ?>/profile.php">
                    <i class="fa fa-user-circle"></i>My Profile
                </a></li>
                <?php /* The workshop holds you until you leave it, so the way out is
                         in the account menu as well as at the foot of the
                         workshop's own menu, where a drawer on a phone hides it.
                         Not offered to the workshop manager, who has nowhere
                         else to go. */
                if ($__wk && !wkIsHome()): ?>
                <li><a class="dropdown-item" href="<?= BASE_URL ?>/modules/workshop/leave.php">
                    <i class="fa fa-arrow-left-long"></i>Back to the main system
                </a></li>
                <?php elseif ($__fin && !finIsHome()): ?>
                <li><a class="dropdown-item" href="<?= BASE_URL ?>/modules/finance/leave.php">
                    <i class="fa fa-arrow-left-long"></i>Back to the main system
                </a></li>
                <?php elseif ($__crm && !crmIsHome()): ?>
                <li><a class="dropdown-item" href="<?= BASE_URL ?>/modules/crm/leave.php">
                    <i class="fa fa-arrow-left-long"></i>Back to the main system
                </a></li>
                <?php elseif ($__ivp): ?>
                <li><a class="dropdown-item" href="<?= BASE_URL ?>/modules/inventory/leave.php">
                    <i class="fa fa-arrow-left-long"></i>Back to the main system
                </a></li>
                <?php elseif ($__hrp && !hrpIsHome()): ?>
                <li><a class="dropdown-item" href="<?= BASE_URL ?>/modules/hr/exit.php">
                    <i class="fa fa-arrow-left-long"></i>Back to the main system
                </a></li>
                <?php endif; ?>
                <?php if (hasRole('admin')): ?>
                <li><a class="dropdown-item" href="<?= BASE_URL ?>/modules/settings/index.php">
                    <i class="fa fa-gear"></i>System Settings
                </a></li>
                <?php endif; ?>
                <?php /* A findable way to install. The banner auto-hides after 12
                         seconds and then stays away for weeks, and on iPad no
                         banner appears at all — so without this there is no route
                         to installing the app on the device the request was about.
                         install-prompt.js unhides it only where install is
                         actually possible and the app is not already installed. */ ?>
                <li id="pwaInstallMenuItem" style="display:none">
                    <a class="dropdown-item" href="#" id="pwaInstallMenuLink">
                        <i class="fa fa-mobile-screen-button"></i>Install App
                    </a>
                </li>
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item item-danger" href="<?= BASE_URL ?>/logout.php">
                    <i class="fa fa-right-from-bracket"></i>Sign Out
                </a></li>
            </ul>
        </div>
    </div>
</header>

<!-- ── Notification JS ──────────────────────────────── -->
<script>
(function () {
    var apiUrl   = '<?= BASE_URL ?>/modules/notifications/api.php';
    var pollInt  = null;

    var typeColors = {
        booking:   '#2563eb', payment: '#16a34a', low_stock: '#d97706',
        issue:     '#dc2626', lpo:     '#0284c7', job:       '#9333ea',
        sale:      '#0f172a', info:    '#64748b',
        alert:     '#dc2626', warning: '#d97706',
        reservation: '#7c3aed', deposit: '#16a34a', quotation: '#0891b2',
        invoice:     '#6366f1', delivery: '#0f766e', lead:    '#2563eb',
        workshop:    '#9333ea', chat:     '#25d366'
    };
    var typeIcons = {
        booking: 'fa-calendar-check', payment: 'fa-money-bill-wave',
        low_stock: 'fa-boxes-stacked', issue: 'fa-triangle-exclamation',
        lpo: 'fa-truck', job: 'fa-toolbox', sale: 'fa-tag', info: 'fa-info-circle',
        alert: 'fa-bell', warning: 'fa-triangle-exclamation',
        reservation: 'fa-bookmark', deposit: 'fa-money-bill-wave',
        quotation:   'fa-file-invoice', invoice: 'fa-file-invoice-dollar',
        delivery:    'fa-truck-ramp-box', lead: 'fa-user-plus',
        workshop:    'fa-toolbox', chat: 'fa-comments'
    };

    function setBadge(n) {
        var badge = document.getElementById('notifBadge');
        if (!badge) return;
        if (n > 0) {
            badge.textContent = n > 99 ? '99+' : n;
            badge.style.display = '';
        } else {
            badge.style.display = 'none';
        }
    }

    function renderList(notifications, unread) {
        var list = document.getElementById('notifList');
        if (!list) return;
        if (!notifications || !notifications.length) {
            list.innerHTML = '<div class="notif-empty"><i class="fa fa-bell-slash fa-lg mb-2 d-block"></i>No notifications yet</div>';
            return;
        }
        var html = '';
        notifications.forEach(function (n) {
            var icon  = typeIcons[n.type]   || 'fa-info-circle';
            var color = typeColors[n.type]  || '#64748b';
            var href  = n.link ? n.link : '#';
            html += '<a class="notif-item' + (n.is_read == 0 ? ' unread' : '') + '"'
                  + ' href="' + href + '"'
                  + ' data-id="' + n.id + '">'
                  + '<div class="notif-icon" style="color:' + color + ';background:' + color + '18">'
                  + '<i class="fa ' + icon + '"></i></div>'
                  + '<div class="notif-body">'
                  + '<div class="notif-title">' + escHtml(n.title) + '</div>'
                  + (n.message ? '<div class="notif-msg">' + escHtml(n.message) + '</div>' : '')
                  + '</div>'
                  + '<div class="notif-ago">' + (n.ago || '') + '</div>'
                  + '</a>';
        });
        list.innerHTML = html;
        setBadge(unread);
    }

    function escHtml(s) {
        return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    function fetchNotifs() {
        fetch(apiUrl + '?action=list')
            .then(function(r){ return r.json(); })
            .then(function(d){ if (d.notifications) renderList(d.notifications, d.count); })
            .catch(function(){});
    }

    /* ── Global alerting: ring + popup for new notifications AND new chat
       messages, on EVERY page of the app — not just Team Chat. ───────── */
    var chatApi    = '<?= BASE_URL ?>/modules/chat/api/unread.php';
    var chatUrl    = '<?= BASE_URL ?>/modules/chat/index.php';
    var onChatPage = location.pathname.indexOf('/modules/chat/') !== -1;
    var LS_N = 'msc_seen_notif', LS_C = 'msc_seen_chat';

    // Audio must be unlocked by a user gesture (browser autoplay policy);
    // the same first gesture also asks for browser-notification permission.
    var actx = null;
    function unlockAlerts() {
        if (!actx) {
            var AC = window.AudioContext || window.webkitAudioContext;
            if (AC) { try { actx = new AC(); } catch (e) {} }
        }
        if (actx && actx.state === 'suspended') { try { actx.resume(); } catch (e) {} }
        if ('Notification' in window && Notification.permission === 'default') {
            try { Notification.requestPermission(); } catch (e) {}
        }
    }
    ['pointerdown','keydown'].forEach(function (ev) {
        window.addEventListener(ev, unlockAlerts, { passive: true });
    });

    // Classic two-tone triple ring, synthesized — no audio file needed
    function ring() {
        if (!actx || actx.state !== 'running') return;
        try {
            var t = actx.currentTime;
            for (var p = 0; p < 3; p++) {
                var t0 = t + p * 0.38;
                [880, 1174].forEach(function (f) {
                    var o = actx.createOscillator(), g = actx.createGain();
                    o.type = 'sine'; o.frequency.value = f;
                    g.gain.setValueAtTime(0.0001, t0);
                    g.gain.exponentialRampToValueAtTime(0.13, t0 + 0.02);
                    g.gain.exponentialRampToValueAtTime(0.0001, t0 + 0.3);
                    o.connect(g); g.connect(actx.destination);
                    o.start(t0); o.stop(t0 + 0.32);
                });
            }
        } catch (e) {}
    }

    // System popup when permitted, plus an in-page toast that always shows
    function popupAlert(title, body, link) {
        if ('Notification' in window && Notification.permission === 'granted' && document.hidden) {
            try {
                var n = new Notification(title, { body: body || '', icon: '<?= BASE_URL ?>/assets/images/icons/icon-192.png', tag: 'msc-' + title });
                n.onclick = function () { window.focus(); if (link) location.href = link; n.close(); };
            } catch (e) {}
        }
        try {
            var tEl = document.createElement('a');
            tEl.href = link || '#';
            tEl.style.cssText = 'position:fixed;top:76px;right:20px;z-index:99999;background:#0f172a;color:#fff;'
                + 'padding:14px 18px;border-radius:12px;box-shadow:0 12px 32px rgba(0,0,0,.35);max-width:320px;'
                + 'text-decoration:none;font-size:13.5px;display:block;opacity:0;transform:translateY(-8px);'
                + 'transition:opacity .3s ease,transform .3s ease';
            tEl.innerHTML = '<div style="font-weight:700;margin-bottom:2px"><i class="fa fa-bell me-2"></i>'
                + escHtml(title) + '</div>'
                + (body ? '<div style="opacity:.75">' + escHtml(body) + '</div>' : '');
            document.body.appendChild(tEl);
            requestAnimationFrame(function () { tEl.style.opacity = '1'; tEl.style.transform = 'none'; });
            setTimeout(function () {
                tEl.style.opacity = '0';
                setTimeout(function () { tEl.remove(); }, 350);
            }, 6000);
        } catch (e) {}
    }

    function seen(k)     { return parseInt(localStorage.getItem(k) || '0', 10); }
    function setSeen(k,v){ try { localStorage.setItem(k, String(v)); } catch (e) {} }

    function updateCount() {
        // System notifications → bell badge + ring/popup on increase
        fetch(apiUrl + '?action=count')
            .then(function(r){ return r.json(); })
            .then(function(d){
                if (typeof d.count === 'undefined') return;
                setBadge(d.count);
                var c = parseInt(d.count, 10) || 0;
                if (c > seen(LS_N)) {
                    ring();
                    popupAlert('New notification', 'You have ' + c + ' unread notification' + (c > 1 ? 's' : ''),
                        '<?= BASE_URL ?>/modules/notifications/index.php');
                }
                setSeen(LS_N, c);
            })
            .catch(function(){});

        // Team chat unread is fetched by the shared poller below, not here —
        // the header, the sidebar badge and the floating button all used to
        // fetch the identical endpoint on their own timers (12s / 15s / 20s),
        // so every page made three requests for one number.
    }

    // Load list when dropdown opens
    document.getElementById('notifBell') && document.getElementById('notifBell').addEventListener('show.bs.dropdown', fetchNotifs);

    // Mark individual read on click
    document.addEventListener('click', function(e) {
        var item = e.target.closest && e.target.closest('.notif-item');
        if (!item || !item.dataset.id) return;
        var id = item.dataset.id;
        fetch(apiUrl + '?action=mark_read', { method:'POST', keepalive:true, headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:'id='+id })
            .then(function(r){ return r.json(); })
            .then(function(d){ item.classList.remove('unread'); setBadge(d.count); })
            .catch(function(){});
    });

    // Mark all read
    document.getElementById('markAllRead') && document.getElementById('markAllRead').addEventListener('click', function(e) {
        e.preventDefault(); e.stopPropagation();
        fetch(apiUrl + '?action=mark_all_read', { method:'POST' })
            .then(function(r){ return r.json(); })
            .then(function(d){
                document.querySelectorAll('.notif-item.unread').forEach(function(el){ el.classList.remove('unread'); });
                setBadge(0);
            })
            .catch(function(){});
    });

    // Poll every 12 s for new notifications, starting now
    updateCount();
    pollInt = setInterval(updateCount, 12000);

    /* ── Shared team-chat unread ────────────────────────────────────────────
       One fetch, many badges. Anything that shows an unread count subscribes
       here instead of polling on its own timer. Two further savings:
         • hidden tabs are skipped entirely, with a refresh on return;
         • the chat page pushes the number it already has from its own poll
           (window.mscSetChatBadge), so having chat open costs no extra request. */
    window.mscChatUnread = (function () {
        var subs = [], last = null, timer = null;

        function apply(n) {
            n = parseInt(n || 0, 10);
            if (n === last) return;
            last = n;
            subs.forEach(function (fn) { try { fn(n); } catch (e) {} });

            // Ring once when it climbs, except on the chat page which alerts itself.
            if (!onChatPage && n > seen(LS_C)) {
                ring();
                popupAlert('New team chat message',
                    n + ' unread message' + (n > 1 ? 's' : '') + ' — click to open chat', chatUrl);
            }
            setSeen(LS_C, n);
        }

        function poll() {
            if (document.hidden) return;
            fetch(chatApi)
                .then(function (r) { return r.json(); })
                .then(function (d) { apply(d.count || 0); })
                .catch(function () {});
        }

        function start() {
            if (timer) return;
            poll();
            timer = setInterval(poll, 15000);
        }

        document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); });
        start();

        return {
            subscribe: function (fn) { subs.push(fn); if (last !== null) fn(last); },
            refresh: poll,
            set: apply
        };
    }());

    // Lets the chat page publish the count it already fetched.
    window.mscSetChatBadge = function (n) {
        if (window.mscChatUnread) window.mscChatUnread.set(n);
    };
}());
</script>
<?php endif; // the top bar and its pollers ?>

<!-- ── Flash ─────────────────────────────────────────── -->
<?php $__flash = getFlash(); if ($__flash): ?>
<div class="alert alert-<?= $__flash['type'] === 'error' ? 'danger' : $__flash['type'] ?> alert-dismissible fade show mx-4 mt-3 mb-0 msc-flash" role="alert" style="border-radius:10px;border:none">
    <i class="fa fa-<?= $__flash['type'] === 'success' ? 'check-circle' : 'exclamation-circle' ?> me-2"></i>
    <?= e($__flash['message']) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<?php /* A Customer Relations agent who is behind on the weekly lead target, or
         has leads gone quiet, sees it on every page of the portal, and gets a
         pop-up to acknowledge on the first page of a day they have a warning.
         See modules/crm/_compliance_banner.php. */
if (!$__modal && $__crm && authRole() === 'customer_relations') {
    require_once BASE_PATH . '/modules/crm/_compliance_banner.php';
    crmcBanner();
} ?>

<!-- ── Page Content ───────────────────────────────────── -->
<div class="page-body">
