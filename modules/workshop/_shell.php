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
 * It is light where the rest of the system is dark, again for a reason. This is
 * a floor screen as much as a desk screen — often a wall-mounted panel under
 * workshop lighting, where a dark interface goes to mirror and glare.
 *
 * Every item is still wrapped in its canAccess() test even where the role's
 * permissions already match. The menu is not the permission: somebody will edit
 * one of these lists one day, and a link that appears and then dies on the far
 * side is worse than no link at all.
 */

if (!function_exists('wkNav')) {

/**
 * The menu, in workflow order.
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
             'url' => $b . '/modules/assessments/index.php?type=arrival',        'match' => 'type=arrival'],
            ['label' => 'PDI', 'gloss' => 'Pre-Delivery',     'title' => 'Pre-Delivery Inspection',
             'url' => $b . '/modules/assessments/index.php?type=pre_delivery',   'match' => 'type=pre_delivery'],
            ['label' => 'MQC', 'gloss' => 'Mechanical Check', 'title' => 'Mechanical Quality Check',
             'url' => $b . '/modules/assessments/index.php?type=workshop',       'match' => 'type=workshop'],
            ['label' => 'CS',  'gloss' => 'Client Service',   'title' => 'Client Service Assessment',
             'url' => $b . '/modules/assessments/index.php?type=client_service', 'match' => 'type=client_service'],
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

/** Initials for the avatar, from however much of a name there is. */
function wkInitials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $parts = array_values(array_filter($parts));
    if (!$parts) return '?';
    $first = mb_substr($parts[0], 0, 1);
    $last  = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';
    return mb_strtoupper($first . $last);
}

/**
 * Opens the document and everything above the page content.
 *
 * @param string $title what goes in the tab and the top bar
 */
function wkHead(string $title): void
{
    $user    = authUser() ?? ['name' => '', 'role' => ''];
    $company = getSetting('company_name', 'Mascardi');
    $uri     = $_SERVER['REQUEST_URI'] ?? '';
    $support = getSetting('company_phone', '');
    $v       = (int)@filemtime(BASE_PATH . '/assets/css/workshop.css');
    $b       = BASE_URL;
    ?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= e($title) ?> — <?= e($company) ?> Workshop</title>
<meta name="csrf-token" content="<?= csrfToken() ?>">
<meta name="theme-color" content="#2563eb">
<meta name="color-scheme" content="light">
<link rel="icon" href="<?= $b ?>/assets/images/icons/favicon.ico" sizes="any">
<?php /* The same files the rest of the system serves, from this site rather
         than a CDN — a floor panel on a workshop connection should not wait on
         three strangers before it can paint. */ ?>
<link rel="preload" as="font" type="font/woff2" crossorigin href="<?= $b ?>/assets/vendor/inter/inter-latin.woff2">
<link href="<?= $b ?>/assets/vendor/inter/inter.css?v=1" rel="stylesheet">
<link href="<?= $b ?>/assets/vendor/bootstrap/bootstrap.min.css?v=5.3.3" rel="stylesheet">
<link href="<?= $b ?>/assets/vendor/fontawesome/css/all.min.css?v=6.5.0" rel="stylesheet">
<link href="<?= $b ?>/assets/css/workshop.css?v=<?= $v ?>" rel="stylesheet">
</head>
<body class="wk">

<a class="wk-skip" href="#wkMain">Skip to content</a>

<div class="wk-shell">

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
            <?php foreach ($item['children'] as $c): $con = str_contains($uri, $c['match']); ?>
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

  <!-- ── Main ────────────────────────────────────────────── -->
  <div class="wk-main">
    <header class="wk-top">
        <button class="wk-burger" id="wkBurger" type="button" aria-label="Open the menu" aria-expanded="false" aria-controls="wkSide">
            <i class="fa fa-bars" aria-hidden="true"></i>
        </button>

        <form class="wk-search" role="search" action="<?= $b ?>/modules/jobs/index.php" method="get">
            <i class="fa fa-magnifying-glass" aria-hidden="true"></i>
            <input type="search" name="q" placeholder="Search job cards, vehicles, registrations…"
                   aria-label="Search job cards" value="<?= e((string)($_GET['q'] ?? '')) ?>">
        </form>

        <div class="wk-top-right">
            <a class="wk-bell" href="<?= $b ?>/modules/notifications/index.php" aria-label="Notifications">
                <i class="fa fa-bell" aria-hidden="true"></i>
                <?php
                $unread = 0;
                try {
                    $st = getDB()->prepare("SELECT COUNT(*) FROM notifications
                                            WHERE user_id = ? AND is_read = 0");
                    $st->execute([(int)($user['id'] ?? 0)]);
                    $unread = (int)$st->fetchColumn();
                } catch (\Throwable $e) { $unread = 0; }
                if ($unread > 0): ?>
                <span class="wk-bell-dot"><?= $unread > 9 ? '9+' : (int)$unread ?></span>
                <?php endif; ?>
            </a>
            <a class="wk-who" href="<?= $b ?>/profile.php">
                <span class="wk-avatar"><?= e(wkInitials((string)($user['name'] ?? ''))) ?></span>
                <span class="wk-who-text">
                    <strong><?= e($user['name'] ?? '') ?></strong>
                    <span><?= e(ucwords(str_replace('_', ' ', (string)($user['role'] ?? '')))) ?></span>
                </span>
            </a>
        </div>
    </header>

    <main class="wk-body" id="wkMain">
    <?php $flash = getFlash(); if ($flash): ?>
        <div class="wk-flash wk-flash-<?= e($flash['type'] === 'error' ? 'danger' : $flash['type']) ?>">
            <i class="fa fa-<?= $flash['type'] === 'success' ? 'circle-check' : 'circle-exclamation' ?>" aria-hidden="true"></i>
            <?= e($flash['message']) ?>
        </div>
    <?php endif; ?>
<?php
}

/** Closes everything wkHead opened. */
function wkFoot(string $extraJs = ''): void
{
    $b = BASE_URL;
    ?>
    </main>
  </div>
</div>

<script>
(function () {
    'use strict';
    /* The menu is a drawer below 1100px. The scrim is what closes it — a tap
       anywhere off the menu, which is what a thumb does without being told. */
    var side = document.getElementById('wkSide');
    var burger = document.getElementById('wkBurger');
    var scrim = document.getElementById('wkScrim');
    function open(yes) {
        side.classList.toggle('open', yes);
        scrim.hidden = !yes;
        burger.setAttribute('aria-expanded', yes ? 'true' : 'false');
        document.body.classList.toggle('wk-locked', yes);
    }
    burger && burger.addEventListener('click', function () { open(!side.classList.contains('open')); });
    scrim && scrim.addEventListener('click', function () { open(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') open(false); });
}());
</script>
<script src="<?= $b ?>/assets/vendor/chartjs/chart.umd.min.js?v=4.4.0"></script>
<?= $extraJs ?>
</body>
</html>
<?php
}

} // function_exists
