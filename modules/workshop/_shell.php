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
 * So this menu carries those nine things and nothing else. No imports, no
 * payroll, no showroom transfers. Those exist and the people who need them can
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
 * Does this request wear the workshop interface?
 *
 * True for the workshop manager, whose whole working day is the workshop, and
 * on the workshop's own pages whoever is looking — so an administrator opening
 * the dashboard sees the thing as it was designed, without their own menu
 * being rearranged underneath them for the rest of the session.
 */
function wkChromeActive(): bool
{
    static $yes = null;
    if ($yes !== null) return $yes;
    if (function_exists('authRole') && authRole() === 'workshop_manager') return $yes = true;
    return $yes = str_contains((string)($_SERVER['REQUEST_URI'] ?? ''), '/modules/workshop/');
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
        ['key' => '',              'label' => 'Dashboard',       'icon' => 'fa-gauge-high',
         'url' => $b . '/modules/workshop/index.php',       'match' => '/modules/workshop/'],

        ['key' => 'clients',       'label' => 'Clients',          'icon' => 'fa-user-group',
         'url' => $b . '/modules/clients/index.php',        'match' => '/modules/clients/'],

        ['key' => 'service_bookings', 'label' => 'Service Bookings', 'icon' => 'fa-calendar-check',
         'url' => $b . '/modules/service_bookings/index.php', 'match' => '/modules/service_bookings/'],

        /* The four checks the workshop carries out, under the names the floor
           uses for them. Three of the four already existed in the system under
           their long names — the list page calls `arrival` a Vehicle Intake
           Protocol and `client_service` a Client Service Assessment — so these
           are the house's own abbreviations, not new vocabulary. */
        ['key' => 'assessments',   'label' => 'Assessments',      'icon' => 'fa-clipboard-check',
         'url' => $b . '/modules/assessments/index.php',    'match' => '/modules/assessments/',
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
             'url' => $b . '/modules/assessments/index.php?type=client_service', 'match' => ['type=client_service', '/assessments/cs.php']],
         ]],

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

        ['key' => 'reports',       'label' => 'Reports',          'icon' => 'fa-chart-column',
         'url' => $b . '/modules/reports/workshop.php',     'match' => '/modules/reports/'],
    ];
}

/** The four workshop checks: short name => [long name, assessment_type]. */
function wkAssessmentKinds(): array
{
    return [
        'VIP' => ['Vehicle Intake Protocol',    'arrival'],
        'PDI' => ['Pre-Delivery Inspection',    'pre_delivery'],
        'MQC' => ['Mechanical Quality Check',   'workshop'],
        'CS'  => ['Client Service Assessment',  'client_service'],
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
        $on = str_contains($uri, $item['match']);
        /* The dashboard owns /modules/workshop/, so nothing else in the menu
           should light up when a child page of it is open. */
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
        <a class="wk-leave" href="<?= $b ?>/index.php">
            <i class="fa fa-arrow-left-long" aria-hidden="true"></i> Back to the main system
        </a>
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
