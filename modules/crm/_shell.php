<?php
/**
 * The Sales & CRM shell: its own menu, its own front door, the workshop's
 * furniture.
 *
 * Built the way the workshop and finance portals are built (see
 * modules/workshop/_shell.php), so the three behave alike:
 *
 *   Customer Relations live here. For them it is not a place they visit; it
 *   is the whole system, on every page, with no "main system" to go back to.
 *
 *   The administration tier steps in from the admin portal (the Sales & CRM
 *   Dashboard in its menu) and stays in until they choose "Back to the main
 *   system". Nobody else is taken in: the sales roles keep the office
 *   interface they already work in.
 *
 * The menu is grouped the way the work goes (pipeline, customers, stock,
 * conversations, performance), and every item is still behind its own
 * permission test: the menu is not the permission, and a link that appears and
 * then refuses on the far side is worse than no link.
 */

if (!function_exists('crmNav')) {

/** Is the Sales & CRM portal this person's whole system? */
function crmIsHome(): bool
{
    return function_exists('authRole') && authRole() === 'customer_relations';
}

/**
 * May this person step into the portal from somewhere else?
 *
 * The administration tier only, as asked: the portal is offered on the admin
 * portal. authRole() rather than hasRole(), because hasRole() says yes to every
 * role for an administrator, which is right for granting and wrong here.
 */
function crmCanEnter(): bool
{
    return function_exists('authRole')
        && in_array(authRole(), ['admin', 'super_admin'], true)
        && canAccess('crm');
}

/**
 * Has this person stepped in and not yet stepped out?
 *
 * Remembered against the person who stepped in, as the workshop does, so an
 * impersonated account never inherits the portal from the administrator who
 * opened it, and it lapses the moment the portal stops being open to them.
 */
function crmInWorkspace(): bool
{
    $me = function_exists('authUser') ? authUser() : null;
    if (!$me) return false;
    $ws = $_SESSION['workspace'] ?? null;
    return is_array($ws)
        && ($ws['name'] ?? '') === 'crm'
        && (int)($ws['user'] ?? 0) === (int)$me['id']
        && crmCanEnter();
}

/** Steps in. Called by the dashboard, once its gate has passed. */
function crmEnterWorkspace(): void
{
    $me = function_exists('authUser') ? authUser() : null;
    if (!$me || crmIsHome() || !crmCanEnter()) return;
    $_SESSION['workspace'] = ['name' => 'crm', 'user' => (int)$me['id']];
}

/** Steps back out into the rest of the system. */
function crmLeaveWorkspace(): void
{
    if (($_SESSION['workspace']['name'] ?? '') === 'crm') {
        unset($_SESSION['workspace']);
    }
}

/**
 * Does this request wear the Sales & CRM interface?
 *
 * Never on a workshop or finance page (those portals answer first), always for
 * Customer Relations, and for an administrator from the moment they step in
 * until they leave.
 */
function crmChromeActive(): bool
{
    static $yes = null;
    if ($yes !== null) return $yes;
    if (function_exists('wkChromeActive') && wkChromeActive()) return $yes = false;
    if (function_exists('finChromeActive') && finChromeActive()) return $yes = false;
    return $yes = (crmIsHome() || crmInWorkspace());
}

/** One count for a menu badge, or 0 when the table is not there yet. */
function crmBadge(string $sql, array $args = []): int
{
    try {
        $st = getDB()->prepare($sql);
        $st->execute($args);
        return (int)$st->fetchColumn();
    } catch (\Throwable $e) {
        return 0;
    }
}

/**
 * The menu, in groups.
 *
 * Each item: label, icon, url, match (substrings of the address that light it
 * up), and optionally key (canAccess), allow (any other test), badge / tone,
 * badge_id (a count filled in by a poller in the page) and children.
 *
 * A Customer Relations agent's counts are their own leads; an administrator's
 * are everybody's, which is what each page behind them lists.
 */
function crmNav(): array
{
    $b    = BASE_URL;
    $uid  = (int)(authUser()['id'] ?? 0);
    $home = crmIsHome();
    $mine = $home ? ' AND assigned_to = ' . $uid : '';
    $mgr  = !$home && hasRole(['general_manager', 'sales_manager']);

    $openLeads = crmBadge("SELECT COUNT(*) FROM crm_leads WHERE stage NOT IN ('lost','delivered')" . $mine);
    $overdue   = crmBadge("SELECT COUNT(*) FROM crm_leads WHERE follow_up_date < CURDATE() AND stage NOT IN ('lost','delivered')" . $mine);
    $tdToday   = crmBadge("SELECT COUNT(*) FROM crm_test_drives td JOIN crm_leads l ON l.id = td.lead_id
                            WHERE td.scheduled_date = CURDATE() AND td.status = 'scheduled'"
                            . ($home ? ' AND l.assigned_to = ' . $uid : ''));
    $resNow = 0;
    try {
        require_once BASE_PATH . '/modules/reservations/_bootstrap.php';
        $resNow = reservationsCount(getDB(), $home ? $uid : null);
    } catch (\Throwable $e) { $resNow = 0; }
    $inquiries = crmBadge("SELECT COUNT(*) FROM showroom_inquiries WHERE status = 'new'");
    $messages  = crmBadge("SELECT COUNT(*) FROM contact_messages WHERE status = 'new'");
    $transfers = canAccess('showroom_transfers') ? crmBadge("SELECT COUNT(*) FROM showroom_transfers WHERE status = 'pending'") : 0;
    $importsLate = crmBadge("SELECT COUNT(*) FROM crm_leads WHERE stage = 'import_order'
                              AND expected_arrival_date IS NOT NULL AND expected_arrival_date < CURDATE()");
    $deliverables = crmBadge("SELECT COUNT(*) FROM meeting_actions WHERE assigned_to = ? AND status IN ('pending','in_progress','blocked')", [$uid]);

    return [
        ['group' => '', 'items' => [
            ['label' => 'Dashboard', 'icon' => 'fa-gauge-high', 'url' => $b . '/modules/crm/my_dashboard.php',
             'match' => '/modules/crm/my_dashboard'],
        ]],

        ['group' => 'Pipeline', 'icon' => 'fa-filter', 'items' => [
            ['label' => $home ? 'My Leads' : 'Leads', 'icon' => 'fa-user-plus', 'key' => 'crm',
             'url' => $b . '/modules/crm/leads.php',
             'match' => ['/modules/crm/leads', '/modules/crm/view_lead', '/modules/crm/add_lead', '/modules/crm/convert_lead'],
             'badge' => $openLeads, 'tone' => 'info'],
            ['label' => 'Sales Pipeline', 'icon' => 'fa-layer-group', 'key' => 'crm',
             'url' => $b . '/modules/crm/index.php', 'match' => '/modules/crm/index',
             'badge' => $overdue, 'tone' => 'bad', 'title' => 'Overdue follow-ups'],
            ['label' => 'Follow-ups & Tasks', 'icon' => 'fa-list-check', 'key' => 'crm',
             'url' => $b . '/modules/crm/my_tasks.php', 'match' => '/modules/crm/my_tasks',
             'badge_id' => 'tasksNavBadge'],
            ['label' => 'Test Drives', 'icon' => 'fa-car-side', 'key' => 'crm',
             'url' => $b . '/modules/crm/test_drives.php', 'match' => ['/modules/crm/test_drive'],
             'badge' => $tdToday, 'tone' => 'info', 'title' => 'Scheduled today'],
            ['label' => 'Reservations', 'icon' => 'fa-bookmark', 'key' => 'crm',
             'url' => $b . '/modules/reservations/index.php', 'match' => '/modules/reservations/',
             'badge' => $resNow, 'tone' => 'info'],
            // Where new enquiries come in: the website, its messages, the visitor book.
            ['label' => 'Website Inquiries', 'icon' => 'fa-inbox',
             'allow' => canAccess('showroom') || hasRole(['general_manager', 'sales_manager', 'customer_relations']),
             'url' => $b . '/modules/showroom/index.php', 'match' => '/modules/showroom/index',
             'badge' => $inquiries, 'tone' => 'bad'],
            ['label' => 'Messages', 'icon' => 'fa-envelope-open-text',
             'allow' => !$home && (canAccess('showroom') || hasRole(['general_manager', 'sales_manager'])),
             'url' => $b . '/modules/showroom/messages.php', 'match' => '/modules/showroom/messages',
             'badge' => $messages, 'tone' => 'bad'],
            ['label' => 'Visitors', 'icon' => 'fa-book-open-reader', 'key' => 'visitors',
             'url' => $b . '/modules/visitors/index.php', 'match' => '/modules/visitors/'],
            ['label' => 'Import Leads', 'icon' => 'fa-file-import', 'allow' => canWrite('crm'),
             'url' => $b . '/modules/crm/import_leads.php', 'match' => '/modules/crm/import_leads'],
        ]],

        ['group' => 'Customers', 'icon' => 'fa-user-group', 'items' => [
            ['label' => 'Clients', 'icon' => 'fa-user-group', 'key' => 'clients',
             'url' => $b . '/modules/clients/index.php', 'match' => ['/modules/clients/', '/modules/crm/client_history']],
            ['label' => 'Delivered Cars', 'icon' => 'fa-truck-ramp-box', 'key' => 'crm',
             'url' => $b . '/modules/delivered_cars/index.php', 'match' => '/modules/delivered_cars/index',
             'children' => [
                ['label' => 'Monthly Report', 'url' => $b . '/modules/delivered_cars/report.php', 'match' => '/modules/delivered_cars/report'],
             ]],
        ]],

        ['group' => 'Stock', 'icon' => 'fa-car', 'items' => [
            ['label' => 'Vehicle Stock', 'icon' => 'fa-car', 'key' => 'cars',
             'url' => $b . '/modules/cars/index.php', 'match' => '/modules/cars/'],
            ['label' => 'Trade-In / On Behalf', 'icon' => 'fa-handshake', 'key' => 'trade_in',
             'url' => $b . '/modules/trade_in/index.php', 'match' => '/modules/trade_in/'],
            // The public website, as customers see it. Opens in its own tab.
            ['label' => 'Public Showroom', 'icon' => 'fa-store', 'external' => true,
             'allow' => hasRole(['general_manager', 'sales_manager', 'sales_officer', 'sales_person', 'customer_relations', 'receptionist']),
             'url' => $b . '/showroom/', 'match' => ''],
            ['label' => 'Showroom Transfers', 'icon' => 'fa-right-left', 'key' => 'showroom_transfers',
             'url' => $b . '/modules/showroom_transfers/index.php', 'match' => '/modules/showroom_transfers/',
             'badge' => $transfers, 'tone' => 'info'],
            // Shown to whoever sees Trade-In, as the old Customer Relations menu
            // did: agents sell import orders through their leads.
            ['label' => 'Import Orders', 'icon' => 'fa-ship', 'allow' => canAccess('trade_in'),
             'url' => $b . '/modules/import_orders/index.php', 'match' => '/modules/import_orders/',
             'badge' => $importsLate, 'tone' => 'bad', 'title' => 'Past their expected arrival',
             'children' => [
                ['label' => 'Import Pipeline', 'url' => $b . '/modules/imports/index.php', 'match' => ['/modules/imports/index.php', '/modules/imports/?'], 'not' => 'view=shipments'],
                ['label' => 'Shipments', 'url' => $b . '/modules/imports/index.php?view=shipments', 'match' => ['view=shipments', '/modules/imports/shipment']],
             ]],
        ]],

        ['group' => 'Conversations', 'icon' => 'fa-comments', 'items' => [
            ['label' => 'WhatsApp', 'icon' => 'fab fa-whatsapp', 'key' => 'whatsapp',
             'url' => $b . '/modules/whatsapp/index.php', 'match' => '/modules/whatsapp/',
             'badge_id' => 'waNavBadgeCrm',
             'children' => [
                ['label' => 'Message Templates', 'url' => $b . '/modules/crm/wa_templates.php', 'match' => '/modules/crm/wa_templates'],
             ]],
            // Karl's welcome and fortnightly check-in to every lead. See _automsg.php.
            ['label' => 'Automatic Messages', 'icon' => 'fa-robot', 'allow' => $mgr,
             'url' => $b . '/modules/crm/auto_messages.php', 'match' => '/modules/crm/auto_messages'],
            ['label' => 'Call Centre', 'icon' => 'fa-headset', 'key' => 'callcenter',
             'url' => $b . '/modules/callcenter/index.php', 'match' => '/modules/callcenter/index',
             'children' => [
                ['label' => 'Dialer', 'url' => $b . '/modules/callcenter/dialer.php', 'match' => '/modules/callcenter/dialer'],
             ]],
            ['label' => 'Mail', 'icon' => 'fa-envelope', 'url' => $b . '/modules/mail/index.php',
             'match' => '/modules/mail/', 'badge_class' => 'mailNavBadge'],
            ['label' => 'Team Chat', 'icon' => 'fa-comments', 'url' => $b . '/modules/chat/index.php',
             'match' => '/modules/chat/', 'badge_id' => 'chatNavBadge'],
            ['label' => 'Meetings', 'icon' => 'fa-handshake-angle', 'key' => 'meetings',
             'url' => $b . '/modules/meetings/index.php', 'match' => '/modules/meetings/index',
             'children' => [
                ['label' => 'My Deliverables', 'url' => $b . '/modules/meetings/actions.php', 'match' => '/modules/meetings/actions',
                 'count' => $deliverables],
             ]],
        ]],

        ['group' => 'Performance', 'icon' => 'fa-chart-line', 'items' => [
            ['label' => $home ? 'My Reports' : 'CRM Reports', 'icon' => 'fa-chart-line', 'key' => 'crm',
             'url' => $b . '/modules/crm/reports.php', 'match' => '/modules/crm/reports'],
            // One agent at a time: activity, follow-ups, leads per week, time on the system. See _agent_report.php.
            ['label' => $home ? 'My CR Report' : 'CR Reports', 'icon' => 'fa-id-card', 'key' => 'crm', 'allow' => $home || $mgr,
             'url' => $b . '/modules/crm/agent_reports.php', 'match' => '/modules/crm/agent_report'],
            ['label' => 'Team Performance', 'icon' => 'fa-chart-column', 'allow' => $mgr,
             'url' => $b . '/modules/crm/team_performance.php', 'match' => '/modules/crm/team_performance'],
            ['label' => 'Targets', 'icon' => 'fa-bullseye', 'allow' => $mgr,
             'url' => $b . '/modules/crm/targets.php', 'match' => '/modules/crm/targets'],
            // Who is entering leads and working them; the red list. See _compliance.php.
            ['label' => 'CR Compliance', 'icon' => 'fa-user-check', 'allow' => $mgr,
             'url' => $b . '/modules/crm/compliance.php', 'match' => '/modules/crm/compliance'],
            ['label' => 'My Settings', 'icon' => 'fa-user-gear', 'key' => 'crm',
             'url' => $b . '/modules/crm/settings.php', 'match' => '/modules/crm/settings'],
        ]],
    ];
}

/** Does the current address light up this item (or one of its children)? */
function crmNavOn(array $item, string $uri): bool
{
    if (!empty($item['not']) && str_contains($uri, $item['not'])) return false;
    foreach ((array)$item['match'] as $m) {
        if ($m !== '' && str_contains($uri, $m)) return true;
    }
    return false;
}

/** May this person see this item? */
function crmNavAllowed(array $item): bool
{
    if (array_key_exists('allow', $item) && !$item['allow']) return false;
    if (!empty($item['key']) && !canAccess($item['key'])) return false;
    return true;
}

/**
 * The Sales & CRM sidebar.
 *
 * Its groups fold, because this portal carries more than the workshop's nine
 * steps and a long menu is a menu nobody reads. The group holding the page you
 * are on always opens; the rest open and close as you leave them (remembered
 * in this browser). A folded group still shows the sum of its counts, so a
 * number is never lost inside it.
 */
function crmSidebar(): void
{
    $company = getSetting('company_name', 'Mascardi');
    $support = getSetting('company_phone', '');
    $uri     = (string)($_SERVER['REQUEST_URI'] ?? '');
    $b       = BASE_URL;
    $gi      = 0;
    ?>
  <!-- ── Sales & CRM sidebar (the workshop's furniture) ─────────────────── -->
  <div class="wk-scrim" id="wkScrim" hidden></div>
  <aside class="wk-side crm-side" id="wkSide">
    <a class="wk-brand" href="<?= $b ?>/modules/crm/my_dashboard.php">
        <span class="wk-brand-mark"><i class="fa fa-handshake" aria-hidden="true"></i></span>
        <span class="wk-brand-text">
            <strong><?= e($company) ?></strong>
            <span>Sales &amp; CRM</span>
        </span>
    </a>

    <nav class="wk-nav crm-nav" aria-label="Sales and CRM">
    <?php foreach (crmNav() as $group):
        $items = array_values(array_filter($group['items'], 'crmNavAllowed'));
        if (!$items) continue;
        $hasOn = false;
        foreach ($items as $it) {
            if (crmNavOn($it, $uri)) { $hasOn = true; break; }
            foreach ($it['children'] ?? [] as $c) { if (crmNavOn($c, $uri)) { $hasOn = true; break 2; } }
        }
        $gid = 'crmGrp' . (++$gi);
        if ($group['group'] !== ''): ?>
        <div class="crm-group<?= $hasOn ? ' has-on' : '' ?>" data-group="<?= e($group['group']) ?>">
            <button type="button" class="crm-group-head" aria-expanded="true" aria-controls="<?= $gid ?>">
                <span class="lbl"><?= e($group['group']) ?></span>
                <span class="crm-group-sum" hidden></span>
                <i class="fa fa-chevron-down chev" aria-hidden="true"></i>
            </button>
            <div class="crm-group-body" id="<?= $gid ?>"><div class="crm-group-inner">
        <?php endif; ?>
        <?php foreach ($items as $item):
            $on    = crmNavOn($item, $uri);
            $badge = (int)($item['badge'] ?? 0);
            $tone  = ($item['tone'] ?? 'info') === 'bad' ? 'bad' : 'info';
        ?>
            <a class="wk-nav-item<?= $on ? ' on' : '' ?>" href="<?= e($item['url']) ?>"<?= $on ? ' aria-current="page"' : '' ?><?= !empty($item['external']) ? ' target="_blank" rel="noopener"' : '' ?>>
                <i class="<?= str_starts_with($item['icon'], 'fab ') ? e($item['icon']) : 'fa ' . e($item['icon']) ?>" aria-hidden="true"></i>
                <span><?= e($item['label']) ?></span>
                <?php if (!empty($item['external'])): ?>
                <i class="fa fa-arrow-up-right-from-square crm-ext" aria-hidden="true" title="Opens in a new tab"></i>
                <?php endif; ?>
                <?php if ($badge > 0): ?>
                <span class="wk-nav-badge wk-nav-badge-<?= $tone ?>"<?= !empty($item['title']) ? ' title="' . e($item['title']) . '"' : '' ?>><?= $badge > 99 ? '99+' : $badge ?></span>
                <?php elseif (!empty($item['badge_id'])): ?>
                <span class="wk-nav-badge wk-nav-badge-info" id="<?= e($item['badge_id']) ?>" style="display:none"></span>
                <?php elseif (!empty($item['badge_class'])): ?>
                <span class="wk-nav-badge wk-nav-badge-info <?= e($item['badge_class']) ?>" style="display:none"></span>
                <?php endif; ?>
            </a>
            <?php if (!empty($item['children'])): ?>
            <div class="wk-sub crm-sub">
                <?php foreach ($item['children'] as $c): $con = crmNavOn($c, $uri); $cn = (int)($c['count'] ?? 0); ?>
                <a class="wk-sub-item<?= $con ? ' on' : '' ?>" href="<?= e($c['url']) ?>"<?= $con ? ' aria-current="page"' : '' ?>>
                    <span class="wk-sub-dot" aria-hidden="true"></span><?= e($c['label']) ?>
                    <?php if ($cn > 0): ?><span class="wk-nav-badge wk-nav-badge-info crm-sub-n"><?= $cn > 99 ? '99+' : $cn ?></span><?php endif; ?>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if ($group['group'] !== ''): ?>
            </div></div>
        </div>
        <?php endif; ?>
    <?php endforeach; ?>
    </nav>

    <div class="wk-side-foot">
        <?php if ($support !== ''): ?>
        <div class="wk-support">
            <span class="wk-support-ico"><i class="fa fa-headset" aria-hidden="true"></i></span>
            <div>
                <strong>Support</strong>
                <a href="tel:<?= e(preg_replace('/\s+/', '', $support)) ?>"><?= e($support) ?></a>
            </div>
        </div>
        <?php endif; ?>
        <?php if (!crmIsHome()): ?>
        <a class="wk-leave" href="<?= $b ?>/modules/crm/leave.php">
            <i class="fa fa-arrow-left-long" aria-hidden="true"></i> Back to the main system
        </a>
        <?php endif; ?>
        <svg class="wk-side-art" viewBox="0 0 240 40" preserveAspectRatio="none" aria-hidden="true" focusable="false">
            <path d="M0 34 L34 30 L62 32 L96 22 L128 25 L160 14 L196 16 L240 5"
                  fill="none" stroke="currentColor" stroke-width="2"
                  stroke-linecap="round" stroke-linejoin="round"/>
            <circle cx="240" cy="5" r="3" fill="currentColor"/>
        </svg>
    </div>
  </aside>
<script>
/* The groups fold. Run here, straight after the menu, so a folded group never
   shows itself open first. The group holding this page is always open; the
   others remember how they were left, in this browser. Pipeline and Customers
   start open, the rest folded, until somebody says otherwise. */
(function () {
    'use strict';
    var KEY = 'crm_nav_groups', state = {};
    try { state = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { state = {}; }
    var OPEN_BY_DEFAULT = { 'Pipeline': 1, 'Customers': 1 };
    [].forEach.call(document.querySelectorAll('#wkSide .crm-group'), function (g) {
        var name = g.getAttribute('data-group');
        var head = g.querySelector('.crm-group-head');
        var sum  = g.querySelector('.crm-group-sum');
        function count() {
            var n = 0;
            [].forEach.call(g.querySelectorAll('.wk-nav-badge'), function (b) {
                if (b.style.display === 'none' || b.hidden) return;
                var v = parseInt((b.textContent || '').replace(/[^\d]/g, ''), 10);
                if (v > 0) n += v;
            });
            sum.textContent = n > 99 ? '99+' : (n ? String(n) : '');
            sum.hidden = !n || !g.classList.contains('folded');
        }
        function set(folded, save) {
            g.classList.toggle('folded', folded);
            head.setAttribute('aria-expanded', folded ? 'false' : 'true');
            count();
            if (save) {
                state[name] = folded ? 0 : 1;
                try { localStorage.setItem(KEY, JSON.stringify(state)); } catch (e) {}
            }
        }
        var open = g.classList.contains('has-on') || (name in state ? state[name] === 1 : !!OPEN_BY_DEFAULT[name]);
        set(!open, false);
        head.addEventListener('click', function () { set(!g.classList.contains('folded'), true); });
        // The counts filled in later by their pollers are followed too.
        if (window.MutationObserver) {
            new MutationObserver(count).observe(g.querySelector('.crm-group-body'),
                { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['style', 'hidden'] });
        }
    });
    // Folding animates from here on, never on the way in.
    var side = document.getElementById('wkSide');
    if (side) requestAnimationFrame(function () { requestAnimationFrame(function () { side.classList.add('crm-nav-ready'); }); });
}());
</script>
    <?php
}

/**
 * The pollers behind the live counts in the menu: unread chat, WhatsApp and
 * mail, and follow-ups due. The same endpoints the office menu asks, on the
 * same timings.
 */
function crmSidebarPollers(): void
{
    $b = BASE_URL;
    ?>
<script>
(function () {
    'use strict';
    function poll(url, every, paint) {
        function go() {
            fetch(url, { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(paint)
                .catch(function () {});
        }
        go();
        setInterval(go, every);
    }
    function show(el, n, bad) {
        if (!el) return;
        if (n > 0) {
            el.textContent = n > 99 ? '99+' : String(n);
            el.style.display = '';
            el.classList.toggle('wk-nav-badge-bad', !!bad);
            el.classList.toggle('wk-nav-badge-info', !bad);
        } else {
            el.style.display = 'none';
        }
    }
    var tasks = document.getElementById('tasksNavBadge');
    if (tasks) poll('<?= $b ?>/modules/crm/api/check_followups.php', 120000, function (d) {
        show(tasks, d.count || 0, (d.overdue || 0) > 0);
    });
    var chat = document.getElementById('chatNavBadge');
    if (chat) poll('<?= $b ?>/modules/chat/api/unread.php', 15000, function (d) { show(chat, d.count || 0); });
    var wa = document.getElementById('waNavBadgeCrm');
    if (wa) poll('<?= $b ?>/modules/whatsapp/api/unread.php', 20000, function (d) { show(wa, d.count || 0); });
    var mail = document.querySelectorAll('.mailNavBadge');
    if (mail.length) poll('<?= $b ?>/modules/mail/api/unread.php', 120000, function (d) {
        [].forEach.call(mail, function (m) { show(m, d.unread || 0); });
    });
}());
</script>
    <?php
}

} // function_exists('crmNav')
