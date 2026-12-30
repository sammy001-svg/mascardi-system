<?php
/**
 * The workshop shell — sidebar, top bar, and the surface everything sits on.
 *
 * The workshop runs on its own screen furniture, deliberately separate from the
 * rest of the system. The reason is not decoration: the menu is the workflow.
 * A job moves client → booking → assessment → job card → parts → quotation →
 * LPO → invoice, in that order, every time, and the menu is that order written
 * down. Somebody standing at the bench can see where a vehicle has got to and
 * what has to happen to it next without being asked to know the software.
 *
 * So this menu carries the workshop's own work and nothing else: those steps,
 * the checks around them (cars arriving from the port, the five assessments,
 * inspections), its faults and its reports. No imports, no payroll, no
 * showroom transfers. Those exist and the people who need them can
 * reach them; they are not the workshop's business and they are not on its wall.
 *
 * It wears the system's own colours and follows the system's own theme — dark
 * by default, light when somebody switches — because a workshop screen is one
 * screen of a system and not a second product. The one thing it does not share
 * is the menu.
 *
 * Every item is still wrapped in its canAccess() test even where the role's
 * permissions already match. The menu is not the permission: somebody will edit
 * one of these lists one day, and a link that appears and then dies on the far
 * side is worse than no link at all.
 */

if (!function_exists('wkNav')) {

/**
 * Is the workshop this person's whole system?
 *
 * For the workshop manager it is not somewhere they visit; it is where they
 * work. They have no main system to go back to, so they are never "in" or "out"
 * of the workshop. They are always in it.
 */
function wkIsHome(): bool
{
    return function_exists('authRole') && authRole() === 'workshop_manager';
}

/**
 * Has this person stepped into the workshop and not yet stepped out?
 *
 * Anybody else who can reach the workshop (an administrator, the general
 * manager) works in it the way the workshop manager does, once they have
 * opened it. It used to hold only while the address read /modules/workshop/,
 * so the first click on the workshop's own menu (Clients, Job Cards, anything)
 * dropped them back into the office interface halfway through a job. The
 * workshop manager never saw this, which is why it only showed up when
 * somebody other than the workshop manager signed in.
 *
 * It is remembered in the session against the person who stepped in, not
 * just as a switch. A session can change hands, and only impersonation does
 * that, so the person whose account is opened never inherits the workshop
 * from the administrator who opened it. It also lapses the moment the
 * workshop stops being open to them, so nobody is held inside a screen they
 * are no longer allowed to see.
 */
function wkInWorkspace(): bool
{
    $me = function_exists('authUser') ? authUser() : null;
    if (!$me) return false;
    $ws = $_SESSION['workspace'] ?? null;
    return is_array($ws)
        && ($ws['name'] ?? '') === 'workshop'
        && (int)($ws['user'] ?? 0) === (int)$me['id']
        && canAccess('jobs');
}

/** Steps into the workshop. Called by the dashboard, once its gate has passed. */
function wkEnterWorkspace(): void
{
    $me = authUser();
    if (!$me || wkIsHome()) return;
    $_SESSION['workspace'] = ['name' => 'workshop', 'user' => (int)$me['id']];
}

/** Steps back out into the rest of the system. */
function wkLeaveWorkspace(): void
{
    unset($_SESSION['workspace']);
}

/**
 * Does this request wear the workshop interface?
 *
 * For the workshop manager, on every page. For anybody else, on every page
 * from the moment they open the workshop until they choose to leave it, and
 * on the dashboard itself whoever is looking.
 */
function wkChromeActive(): bool
{
    static $yes = null;
    if ($yes !== null) return $yes;
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
    if (str_contains($uri, '/modules/finance/')) return $yes = false;
    if (wkIsHome() || wkInWorkspace()) return $yes = true;
    return $yes = str_contains($uri, '/modules/workshop/');
}

/** The menu, in workflow order.
 *
 * @return array<int, array{key:string, label:string, icon:string, url:string,
 *                          match:string, children?:array}>
 */
function wkNav(): array
{
    $b = BASE_URL;
    return [
        /* Matched on its own file, not the folder: the workshop's reports live
           in the same folder, and the dashboard must not light up for them. */
        ['key' => '',              'label' => 'Dashboard',       'icon' => 'fa-gauge-high',
         'url' => $b . '/modules/workshop/index.php',       'match' => '/modules/workshop/index.php'],

        ['key' => 'clients',       'label' => 'Clients',          'icon' => 'fa-user-group',
         'url' => $b . '/modules/clients/index.php',        'match' => '/modules/clients/'],

        ['key' => 'service_bookings', 'label' => 'Service Bookings', 'icon' => 'fa-calendar-check',
         'url' => $b . '/modules/service_bookings/index.php', 'match' => '/modules/service_bookings/'],

        /* Imported cars arriving from the port, before their first check. The
           admin portal's Operations menu used to carry this and the two checks
           below; they are the workshop's, so they live here now. */
        ['key' => 'intake',        'label' => 'Mombasa Intake',   'icon' => 'fa-anchor',
         'url' => $b . '/modules/intake/index.php',         'match' => '/modules/intake/'],

        /* The four checks the workshop carries out, under the names the floor
           uses for them. Three of the four already existed in the system under
           their long names — the list page calls `arrival` a Vehicle Intake
           Protocol and `client_service` a Client Service Assessment — so these
           are the house's own abbreviations, not new vocabulary. */
        ['key' => 'assessments',   'label' => 'Assessments',      'icon' => 'fa-clipboard-check',
         'url' => $b . '/modules/assessments/index.php',    'match' => '/modules/assessments/',
         'match_also' => ['/modules/quick_assessments/'],
         /* 'gloss' is what fits in a 236px menu; 'title' is the whole name,
            which the tooltip carries. A gloss cut off mid-word explains less
            than a shorter one that finishes. */
         'children' => [
            ['label' => 'VIP', 'gloss' => 'Vehicle Intake',   'title' => 'Vehicle Intake Protocol',
             'url' => $b . '/modules/assessments/index.php?type=arrival',        'match' => ['type=arrival', '/assessments/vip.php']],
            ['label' => 'PDI', 'gloss' => 'Pre-Delivery',     'title' => 'Pre-Delivery Inspection',
             'url' => $b . '/modules/assessments/index.php?type=pre_delivery',   'match' => ['type=pre_delivery', '/assessments/pdi.php']],
            ['label' => 'MQC', 'gloss' => 'Mechanical Check', 'title' => 'Mechanical Quality Check',
             'url' => $b . '/modules/assessments/index.php?type=workshop',       'match' => ['type=workshop', '/assessments/mqc.php']],
            ['label' => 'CS',  'gloss' => 'Client Service',   'title' => 'Client Service Assessment',
             'url' => $b . '/modules/assessments/index.php?type=client_service', 'match' => ['type=client_service', '/assessments/cs.php', '/modules/quick_assessments/']],
            ['label' => 'Insurance', 'gloss' => 'Assessment', 'title' => 'Insurance Assessment',
             'url' => $b . '/modules/assessments/index.php?type=insurance',      'match' => ['type=insurance', '/assessments/insurance.php']],
         ]],

        /* No Quick Assessment here: its form is the CS (Assessments › CS), and
           a CS record opens on the quick assessment pages, so they light up
           Assessments rather than an item of their own. */

        ['key' => 'inspections',   'label' => 'Inspections',      'icon' => 'fa-clipboard-list',
         'url' => $b . '/modules/inspections/index.php',    'match' => '/modules/inspections/'],

        ['key' => 'jobs',          'label' => 'Job Cards',        'icon' => 'fa-screwdriver-wrench',
         'url' => $b . '/modules/jobs/index.php',           'match' => '/modules/jobs/'],

        ['key' => 'parts_requests','label' => 'Parts Needed',     'icon' => 'fa-gears',
         'url' => $b . '/modules/parts_requests/index.php', 'match' => '/modules/parts_requests/'],

        ['key' => 'quotations',    'label' => 'Quotations',       'icon' => 'fa-file-invoice',
         'url' => $b . '/modules/quotations/index.php',     'match' => '/modules/quotations/'],

        ['key' => 'lpo',           'label' => 'LPOs',             'icon' => 'fa-truck-ramp-box',
         'url' => $b . '/modules/lpo/index.php',            'match' => '/modules/lpo/'],

        ['key' => 'invoices',      'label' => 'Invoices',         'icon' => 'fa-receipt',
         'url' => $b . '/modules/invoices/index.php',       'match' => '/modules/invoices/'],

        /* Faults raised against a vehicle. Not a step of the workflow, but the
           workshop's to clear, and since the admin portal now reaches the
           workshop only through this menu, its one way in. */
        ['key' => 'issues',        'label' => 'Issues',           'icon' => 'fa-triangle-exclamation',
         'url' => $b . '/modules/issues/index.php',         'match' => '/modules/issues/'],

        /* The workshop's own reports: the four checks and its income, each
           downloadable. Not the company's report suite, which is the office's. */
        ['key' => 'reports',       'label' => 'Reports',          'icon' => 'fa-chart-column',
         'url' => $b . '/modules/workshop/reports.php',     'match' => '/modules/workshop/report',
         'match_also' => ['/modules/workshop/vehicle_summary'],
         /* Step 9 and 10 of the rail: every CS car's summary, each opening its
            own (vehicle_summary.php). Only for those who may see the money. */
         'children' => canAccess('invoices') ? [
            ['label' => 'Vehicle Summaries', 'gloss' => 'Every CS car', 'title' => 'What each CS car cost and earned',
             'url' => $b . '/modules/workshop/reports.php?report=vehicles', 'match' => ['report=vehicles', '/workshop/vehicle_summary']],
         ] : []],
    ];
}

/** The five workshop checks: short name => [long name, assessment_type]. */
function wkAssessmentKinds(): array
{
    return [
        'VIP'       => ['Vehicle Intake Protocol',    'arrival'],
        'PDI'       => ['Pre-Delivery Inspection',    'pre_delivery'],
        'MQC'       => ['Mechanical Quality Check',   'workshop'],
        'CS'        => ['Client Service Assessment',  'client_service'],
        'Insurance' => ['Insurance Assessment',       'insurance'],
    ];
}

/**
 * The workshop sidebar, on its own.
 *
 * Pulled out of wkHead() so the shared chrome in includes/header.php can render
 * exactly the same menu. One menu, one place it is written down — otherwise the
 * two drift and the workshop ends up with two different answers to "what is in
 * the workshop".
 */
function wkSidebar(): void
{
    $company = getSetting('company_name', 'Mascardi');
    $support = getSetting('company_phone', '');
    $uri     = $_SERVER['REQUEST_URI'] ?? '';
    $b       = BASE_URL;
    ?>
  <!-- ── Sidebar ─────────────────────────────────────────── -->
  <div class="wk-scrim" id="wkScrim" hidden></div>
  <aside class="wk-side" id="wkSide">
    <a class="wk-brand" href="<?= $b ?>/modules/workshop/index.php">
        <span class="wk-brand-mark"><i class="fa fa-screwdriver-wrench" aria-hidden="true"></i></span>
        <span class="wk-brand-text">
            <strong><?= e($company) ?></strong>
            <span>Workshop</span>
        </span>
    </a>

    <nav class="wk-nav" aria-label="Workshop">
    <?php foreach (wkNav() as $item):
        if ($item['key'] !== '' && !canAccess($item['key'])) continue;
        $on = str_contains($uri, $item['match'])
           || array_filter((array)($item['match_also'] ?? []), static fn($m) => str_contains($uri, $m))
           // The dashboard is also /modules/workshop/ with no file named.
           || ($item['key'] === '' && preg_match('~/modules/workshop/(\?|$)~', $uri));
    ?>
        <a class="wk-nav-item<?= $on ? ' on' : '' ?>" href="<?= e($item['url']) ?>"<?= $on ? ' aria-current="page"' : '' ?>>
            <i class="fa <?= e($item['icon']) ?>" aria-hidden="true"></i>
            <span><?= e($item['label']) ?></span>
        </a>
        <?php /* The four checks stay on show rather than unfolding only once you
                 are already inside Assessments — they are how the floor refers to
                 the work, and a menu that hides them until you have found them
                 is no use to the person looking for them. */
        if (!empty($item['children'])): ?>
        <div class="wk-sub">
            <?php foreach ($item['children'] as $c):
                $con = false;
                foreach ((array)$c['match'] as $m) {
                    if (str_contains($uri, $m)) { $con = true; break; }
                }
            ?>
            <a class="wk-sub-item<?= $con ? ' on' : '' ?>" href="<?= e($c['url']) ?>" title="<?= e($c['title']) ?>">
                <span class="wk-sub-dot" aria-hidden="true"></span><?= e($c['label']) ?>
                <em><?= e($c['gloss'] ?? $c['title']) ?></em>
            </a>
            <?php endforeach; ?>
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
        <?php /* Only for somebody who has a main system to go back to. For the
                 workshop manager this link led to the front door, which sent
                 them straight back to where they already were. */
        if (!wkIsHome()): ?>
        <a class="wk-leave" href="<?= $b ?>/modules/workshop/leave.php">
            <i class="fa fa-arrow-left-long" aria-hidden="true"></i> Back to the main system
        </a>
        <?php endif; ?>
        <svg class="wk-side-art" viewBox="0 0 240 40" preserveAspectRatio="none" aria-hidden="true" focusable="false">
            <path d="M0 24 H52 l7 -16 l8 30 l7 -22 l6 8 H132 l7 -12 l8 24 l6 -14 H240"
                  fill="none" stroke="currentColor" stroke-width="2"
                  stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
    </div>
  </aside>
    <?php
}

/**
 * What makes the menu a drawer on a small screen.
 *
 * Shared for the same reason the sidebar is: the markup and the behaviour that
 * drives it have to stay in step, and they only do that if they live together.
 */
function wkDrawerJs(): void
{
    ?>
<script>
(function () {
    'use strict';
    /* The menu is a drawer below 1100px. The scrim is what closes it — a tap
       anywhere off the menu, which is what a thumb does without being told. */
    var side = document.getElementById('wkSide');
    var scrim = document.getElementById('wkScrim');
    if (!side || !scrim) return;
    /* Two buttons can open this menu: the workshop's own, and the one the
       shared chrome already puts in its top bar. Whichever the page has. */
    var burgers = ['wkBurger', 'sidebarToggle']
        .map(function (id) { return document.getElementById(id); })
        .filter(Boolean);
    function open(yes) {
        side.classList.toggle('open', yes);
        scrim.hidden = !yes;
        burgers.forEach(function (b) { b.setAttribute('aria-expanded', yes ? 'true' : 'false'); });
        document.body.classList.toggle('wk-locked', yes);
    }
    burgers.forEach(function (b) {
        b.addEventListener('click', function () { open(!side.classList.contains('open')); });
    });
    scrim.addEventListener('click', function () { open(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') open(false); });
}());
</script>
    <?php
}

/* wkHead() and wkFoot() used to live here: a second, standalone document for
   the dashboard alone. They are gone. The dashboard goes through
   includes/header.php like every other page, and the two pieces that make the
   workshop look like the workshop — wkSidebar() and wkDrawerJs() above — are
   called from there. One set of furniture, one place it is written down. */

} // function_exists
