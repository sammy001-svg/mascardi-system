<?php
/**
 * The client portal's shell, top half: the sidebar, the top bar and the page
 * head. Pages set, before including this:
 *   $pageTitle  the page's name          $pageSub  a line under it (optional)
 *   $cpNav      which menu item is lit   (dashboard, garage, purchase, finance,
 *               bookings, history, assessments, billing, quotes, documents,
 *               notices, profile)
 * The look is assets/css/client_portal.css; the data client/includes/portal.php.
 */
require_once __DIR__ . '/portal.php';
requireClientLogin();
$__cl   = clientAuth();
$__cid  = (int)$__cl['id'];
$__db   = getDB();
$__co   = getSetting('company_name', 'Mascardi');
$__nav  = $cpNav ?? '';

// What the menu needs: counts, and which sections this customer has at all.
$__unread   = cpUnreadNotices($__db, $__cid);
$__active   = (int)cpVal($__db, "SELECT COUNT(*) FROM service_bookings WHERE client_id = ? AND status NOT IN ('completed','collected','cancelled')", [$__cid], 0);
$__hasBuy   = (int)cpVal($__db, "SELECT COUNT(*) FROM crm_leads WHERE client_id = ? AND stage IN ('reserved','import_order','delivered')", [$__cid], 0) > 0
           || (int)cpVal($__db, "SELECT COUNT(*) FROM consignments WHERE client_id = ?", [$__cid], 0) > 0;
$__hasCred  = (int)cpVal($__db, "SELECT COUNT(*) FROM credit_agreements WHERE client_id = ? OR lead_id IN (SELECT id FROM crm_leads WHERE client_id = ?)", [$__cid, $__cid], 0) > 0;
$__mgr      = cpManager($__db, $__cid);
$__wa       = cpWhatsApp();

$__groups = [
    'Overview' => [
        ['dashboard', 'Dashboard', 'fa-house', 'indigo', '/client/index.php', 0],
    ],
    'My cars' => array_values(array_filter([
        ['garage', 'My garage', 'fa-car-side', 'sky', '/client/garage.php', 0],
        $__hasBuy  ? ['purchase', 'My purchase', 'fa-key', 'violet', '/client/purchase.php', 0] : null,
        $__hasCred ? ['finance', 'Finance plan', 'fa-hand-holding-dollar', 'teal', '/client/finance.php', 0] : null,
    ])),
    'Service' => [
        ['bookings', 'Bookings', 'fa-calendar-check', 'orange', '/client/bookings.php', $__active],
        ['history', 'Service history', 'fa-screwdriver-wrench', 'sky', '/client/service_history.php', 0],
        ['assessments', 'Inspections', 'fa-clipboard-check', 'teal', '/client/assessments.php', 0],
    ],
    'Money' => [
        ['billing', 'Payments & invoices', 'fa-receipt', 'emerald', '/client/invoices.php', 0],
        ['quotes', 'Quotations', 'fa-file-lines', 'amber', '/client/quotations.php', 0],
    ],
    'Account' => [
        ['documents', 'Documents', 'fa-folder-open', 'pink', '/client/documents.php', 0],
        ['notices', 'Messages', 'fa-envelope', 'rose', '/client/notices.php', $__unread],
        ['profile', 'My profile', 'fa-user', 'slate', '/client/profile.php', 0],
    ],
];
?><!DOCTYPE html>
<html lang="en" data-theme="dark" data-bs-theme="dark">
<head>
<?php /* Dark unless the customer has picked light (the switch in the top bar,
         kept in their browser). Set before anything paints, so a light page
         never flashes on the way to a dark one. */ ?>
<script>
(function () {
    var t = 'dark';
    try { if (localStorage.getItem('mascardiClientTheme') === 'light') t = 'light'; } catch (e) {}
    document.documentElement.setAttribute('data-theme', t);
    document.documentElement.setAttribute('data-bs-theme', t);
}());
</script>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#0b1324">
<meta name="robots" content="noindex,nofollow">
<title><?= isset($pageTitle) ? e($pageTitle) . ' · ' : '' ?><?= e($__co) ?> Client Portal</title>
<link rel="preload" as="font" type="font/woff2" crossorigin href="<?= BASE_URL ?>/assets/vendor/inter/inter-latin.woff2">
<link href="<?= BASE_URL ?>/assets/vendor/inter/inter.css?v=1" rel="stylesheet">
<link href="<?= BASE_URL ?>/assets/vendor/bootstrap/bootstrap.min.css?v=5.3.3" rel="stylesheet">
<link href="<?= BASE_URL ?>/assets/vendor/fontawesome/css/all.min.css?v=6.5.0" rel="stylesheet">
<link href="<?= BASE_URL ?>/assets/css/client_portal.css?v=<?= (int)@filemtime(BASE_PATH . '/assets/css/client_portal.css') ?>" rel="stylesheet">
</head>
<body class="cp-body">
<div class="cp-shell" id="cpShell">

<aside class="cp-side" aria-label="Portal menu">
    <a class="cp-brand" href="<?= BASE_URL ?>/client/index.php">
        <span class="cp-brand-mark"><i class="fa fa-car-side"></i></span>
        <span class="nm"><b><?= e($__co) ?></b><small>Client portal</small></span>
    </a>
    <nav class="cp-nav">
        <?php foreach ($__groups as $__g => $__items): ?>
        <div class="cp-nav-h"><?= e($__g) ?></div>
        <?php foreach ($__items as [$__k, $__lbl, $__ic, $__tone, $__href, $__n]): ?>
        <a href="<?= BASE_URL . $__href ?>" class="t-<?= $__tone ?><?= $__nav === $__k ? ' on' : '' ?>"<?= $__nav === $__k ? ' aria-current="page"' : '' ?>>
            <span class="ic"><i class="fa <?= $__ic ?>"></i></span><?= e($__lbl) ?>
            <?php if ($__n > 0): ?><span class="n"><?= $__n > 99 ? '99+' : $__n ?></span><?php endif; ?>
        </a>
        <?php endforeach; ?>
        <?php endforeach; ?>
    </nav>
    <div class="cp-side-foot">
        <div class="cp-help">
            <small><?= $__mgr ? 'Your account manager' : 'Need a hand?' ?></small>
            <b><?= e($__mgr ? $__mgr['name'] : 'We are here to help') ?></b>
            <?php if ($__wa !== ''): ?>
            <a class="cp-btn wa sm" target="_blank" rel="noopener"
               href="https://wa.me/<?= e($__wa) ?>?text=<?= rawurlencode('Hello ' . $__co . ', this is ' . $__cl['name'] . ' from the client portal.') ?>">
                <i class="fab fa-whatsapp"></i>Chat on WhatsApp</a>
            <?php endif; ?>
        </div>
        <a href="<?= BASE_URL ?>/client/logout.php" class="cp-signout"><i class="fa fa-right-from-bracket"></i>Sign out</a>
    </div>
</aside>
<div class="cp-scrim" id="cpScrim"></div>

<main class="cp-main">
    <header class="cp-top">
        <button type="button" class="cp-icon-btn cp-burger" id="cpBurger" aria-label="Open the menu"><i class="fa fa-bars"></i></button>
        <div style="min-width:0">
            <h1><?= e($pageTitle ?? 'Client portal') ?></h1>
            <?php if (!empty($pageSub)): ?><div class="sub"><?= e($pageSub) ?></div><?php endif; ?>
        </div>
        <div class="cp-top-acts">
            <a href="<?= BASE_URL ?>/client/bookings.php?new=1#book" class="cp-btn primary sm d-none d-md-inline-flex"><i class="fa fa-calendar-plus"></i>Book a service</a>
            <button type="button" class="cp-icon-btn cp-theme" id="cpTheme" aria-label="Switch between dark and light" title="Dark or light">
                <i class="fa fa-moon"></i><i class="fa fa-sun"></i>
            </button>
            <a href="<?= BASE_URL ?>/client/notices.php" class="cp-icon-btn" aria-label="Messages">
                <i class="fa fa-bell"></i><?php if ($__unread): ?><span class="dot"><?= $__unread > 9 ? '9+' : $__unread ?></span><?php endif; ?>
            </a>
            <div class="dropdown">
                <a class="cp-me" data-bs-toggle="dropdown" aria-expanded="false" role="button">
                    <span class="av"><?= e(cpInitials((string)$__cl['name'])) ?></span><b><?= e(cpFirstName((string)$__cl['name'])) ?></b>
                    <i class="fa fa-chevron-down chev"></i>
                </a>
                <ul class="dropdown-menu dropdown-menu-end cp-menu">
                    <li><a class="dropdown-item" href="<?= BASE_URL ?>/client/profile.php"><i class="fa fa-user me-2"></i>My profile</a></li>
                    <li><a class="dropdown-item" href="<?= BASE_URL ?>/client/documents.php"><i class="fa fa-folder-open me-2"></i>Documents</a></li>
                    <li><hr class="dropdown-divider"></li>
                    <li><a class="dropdown-item text-danger" href="<?= BASE_URL ?>/client/logout.php"><i class="fa fa-right-from-bracket me-2"></i>Sign out</a></li>
                </ul>
            </div>
        </div>
    </header>

    <?php $__f = getFlash(); if ($__f):
        $__fc = match ($__f['type']) { 'success' => 'ok', 'warning' => 'warn', 'info' => 'ok', default => 'bad' }; ?>
    <div class="cp-flash <?= $__fc ?>" role="status">
        <i class="fa <?= $__fc === 'ok' ? 'fa-circle-check' : ($__fc === 'warn' ? 'fa-triangle-exclamation' : 'fa-circle-exclamation') ?>" style="margin-top:2px"></i>
        <div><?= e($__f['message']) ?></div>
    </div>
    <?php endif; ?>
