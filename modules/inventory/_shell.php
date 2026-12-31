<?php
/**
 * The Inventory shell: its own menu, its own front door, the workshop's
 * furniture.
 *
 * Built like the Workshop, Finance and Sales & CRM portals, so all four behave
 * alike. Inventory is everything the company holds: the vehicles in the yard
 * and the parts on the shelf, with the people and paperwork that go with them.
 *
 * Nobody lives here: the stock spans vehicles and parts, and no one role's
 * permissions cover both. The administration tier steps in from the admin
 * portal (the Inventory Dashboard in its menu) and stays in until they choose
 * "Back to the main system".
 *
 * Every item is still behind its own permission test: the menu is not the
 * permission.
 */

if (!function_exists('ivpNav')) {

/** May this person step into the Inventory portal? The administration tier. */
function ivpCanEnter(): bool
{
    return function_exists('authRole')
        && in_array(authRole(), ['admin', 'super_admin'], true)
        && (canAccess('cars') || canAccess('inventory'));
}

/**
 * Has this person stepped in and not yet stepped out? Remembered against the
 * person, as the other portals do, so an impersonated account never inherits
 * it, and it lapses as soon as the portal stops being open to them.
 */
function ivpInWorkspace(): bool
{
    $me = function_exists('authUser') ? authUser() : null;
    if (!$me) return false;
    $ws = $_SESSION['workspace'] ?? null;
    return is_array($ws)
        && ($ws['name'] ?? '') === 'inventory'
        && (int)($ws['user'] ?? 0) === (int)$me['id']
        && ivpCanEnter();
}

/** Steps in. Called by the dashboard, once its gate has passed. */
function ivpEnterWorkspace(): void
{
    $me = function_exists('authUser') ? authUser() : null;
    if (!$me || !ivpCanEnter()) return;
    $_SESSION['workspace'] = ['name' => 'inventory', 'user' => (int)$me['id']];
}

/** Steps back out into the rest of the system. */
function ivpLeaveWorkspace(): void
{
    if (($_SESSION['workspace']['name'] ?? '') === 'inventory') {
        unset($_SESSION['workspace']);
    }
}

/**
 * Does this request wear the Inventory interface? Only once somebody has
 * stepped in, and never where another portal answers first.
 */
function ivpChromeActive(): bool
{
    static $yes = null;
    if ($yes !== null) return $yes;
    if (function_exists('wkChromeActive')  && wkChromeActive())  return $yes = false;
    if (function_exists('finChromeActive') && finChromeActive()) return $yes = false;
    if (function_exists('crmChromeActive') && crmChromeActive()) return $yes = false;
    return $yes = ivpInWorkspace();
}

/** One count for a menu badge, or 0 when the table is not there yet. */
function ivpBadge(string $sql): int
{
    try { return (int)getDB()->query($sql)->fetchColumn(); }
    catch (\Throwable $e) { return 0; }
}

/**
 * The menu, in groups: the vehicles, the imports on their way in, the parts
 * and who supplies them, the people who move the stock, and the reports. Items
 * carry label, icon, url, match, and optionally key (canAccess), badge / tone /
 * title and children.
 */
function ivpNav(): array
{
    $b = BASE_URL;
    $inStock = canAccess('cars') ? ivpBadge("SELECT COUNT(*) FROM cars WHERE car_type = 'inventory'
                                             AND (status IS NULL OR status NOT IN ('delivered','sold'))") : 0;
    $reserved = 0;
    if (canAccess('crm')) {
        try {
            require_once BASE_PATH . '/modules/reservations/_bootstrap.php';
            $reserved = reservationsCount(getDB());
        } catch (\Throwable $e) { $reserved = 0; }
    }
    $consign  = canAccess('trade_in') ? ivpBadge("SELECT COUNT(*) FROM consignments WHERE status = 'active'") : 0;
    // Only paperwork on cars still with us: a sold car's lapsed insurance is
    // the buyer's business, and counting it would keep this badge lit forever.
    $docsDue  = canAccess('car_documents') ? ivpBadge("SELECT COUNT(*) FROM car_documents d JOIN cars c ON c.id = d.car_id
                                                        WHERE d.expiry_date IS NOT NULL AND d.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
                                                          AND (c.status IS NULL OR c.status NOT IN ('delivered','sold'))") : 0;
    $lowParts = canAccess('inventory') ? ivpBadge("SELECT COUNT(*) FROM inventory WHERE quantity <= reorder_level") : 0;

    // Imports: the cars on their way in, which is stock before it is stock.
    // The admin portal's menu used to carry these as a section of their own;
    // they live here now, with the rest of what the company holds.
    $imports = [];
    if (canAccess('imports')) {
        if (canAccess('crm')) {
            $lateOrders = ivpBadge("SELECT COUNT(*) FROM crm_leads
                                     WHERE stage = 'import_order'
                                       AND expected_arrival_date IS NOT NULL
                                       AND expected_arrival_date < CURDATE()");
            $imports[] = ['label' => 'Import Orders', 'icon' => 'fa-file-signature', 'key' => 'imports',
                          'url' => $b . '/modules/import_orders/index.php', 'match' => '/modules/import_orders/',
                          'badge' => $lateOrders, 'tone' => 'bad', 'title' => 'Past their expected arrival'];
        }
        $inPipeline = ivpBadge("SELECT COUNT(*) FROM car_imports WHERE stage NOT IN ('completed')");
        $imports[] = ['label' => 'Import Pipeline', 'icon' => 'fa-ship', 'key' => 'imports',
                      'url' => $b . '/modules/imports/index.php', 'match' => '/modules/imports/',
                      'badge' => $inPipeline, 'tone' => 'info', 'title' => 'Imports not yet completed',
                      'children' => [
                          ['label' => 'Shipments', 'url' => $b . '/modules/imports/index.php?view=shipments',
                           'match' => ['view=shipments', '/modules/imports/shipment']],
                      ]];
    }

    return [
        ['group' => '', 'items' => [
            ['label' => 'Dashboard', 'icon' => 'fa-gauge-high', 'url' => $b . '/modules/inventory/dashboard.php',
             'match' => '/modules/inventory/dashboard'],
        ]],
        ['group' => 'Vehicles', 'items' => [
            ['label' => 'Vehicle Stock', 'icon' => 'fa-car', 'key' => 'cars',
             'url' => $b . '/modules/cars/index.php', 'match' => '/modules/cars/',
             'badge' => $inStock, 'tone' => 'info', 'title' => 'In stock now',
             'children' => [
                // The printable count sheets: SV Inventory Audit, B1 and B3
                // Keys and Car Count. See modules/cars/_count_sheets.php.
                ['label' => 'Count Sheets', 'url' => $b . '/modules/cars/count_sheets.php', 'match' => '/modules/cars/count_sheet'],
             ]],
            ['label' => 'Reservations', 'icon' => 'fa-bookmark', 'key' => 'crm',
             'url' => $b . '/modules/reservations/index.php', 'match' => '/modules/reservations/',
             'badge' => $reserved, 'tone' => 'info'],
            ['label' => 'Delivered Cars', 'icon' => 'fa-truck-ramp-box', 'key' => 'crm',
             'url' => $b . '/modules/delivered_cars/index.php', 'match' => '/modules/delivered_cars/index',
             'children' => [
                ['label' => 'Monthly Report', 'url' => $b . '/modules/delivered_cars/report.php', 'match' => '/modules/delivered_cars/report'],
             ]],
            ['label' => 'Trade-In & Sale on Behalf', 'icon' => 'fa-handshake', 'key' => 'trade_in',
             'url' => $b . '/modules/trade_in/index.php', 'match' => '/modules/trade_in/',
             'badge' => $consign, 'tone' => 'info', 'title' => 'Active consignments'],
            ['label' => 'Car Documents', 'icon' => 'fa-folder-open', 'key' => 'car_documents',
             'url' => $b . '/modules/car_documents/index.php', 'match' => '/modules/car_documents/',
             'badge' => $docsDue, 'tone' => 'bad', 'title' => 'Expired or expiring within 30 days'],
        ]],
        ['group' => 'Imports', 'items' => $imports],
        ['group' => 'Parts & Supply', 'items' => [
            ['label' => 'Parts Inventory', 'icon' => 'fa-boxes-stacked', 'key' => 'inventory',
             'url' => $b . '/modules/inventory/index.php',
             'match' => ['/modules/inventory/index', '/modules/inventory/add', '/modules/inventory/edit', '/modules/inventory/adjust',
                         '/modules/inventory/?']],
            ['label' => 'Reorder & Procurement', 'icon' => 'fa-cart-flatbed', 'key' => 'inventory',
             'url' => $b . '/modules/inventory/reorder.php', 'match' => '/modules/inventory/reorder',
             'badge' => $lowParts, 'tone' => 'bad', 'title' => 'At or below the reorder level'],
            ['label' => 'Suppliers', 'icon' => 'fa-truck', 'key' => 'suppliers',
             'url' => $b . '/modules/suppliers/index.php', 'match' => '/modules/suppliers/'],
        ]],
        ['group' => 'Team', 'items' => [
            ['label' => 'Mechanics', 'icon' => 'fa-screwdriver-wrench', 'key' => 'mechanics',
             'url' => $b . '/modules/mechanics/index.php', 'match' => '/modules/mechanics/'],
            ['label' => 'Drivers', 'icon' => 'fa-id-card', 'key' => 'drivers',
             'url' => $b . '/modules/drivers/index.php', 'match' => '/modules/drivers/'],
        ]],
        // The stock reports, as the other portals carry theirs: how long the
        // stock has stood, and how it is moving between showrooms.
        ['group' => 'Reports', 'items' => [
            ['label' => 'Stock Ageing', 'icon' => 'fa-chart-column', 'key' => 'reports',
             'url' => $b . '/modules/reports/inventory_aging.php', 'match' => '/modules/reports/inventory_aging',
             'children' => [
                ['label' => 'Stock Rotation', 'url' => $b . '/modules/reports/stock_rotation.php', 'match' => '/modules/reports/stock_rotation'],
             ]],
            // How many cars are bought into stock each month (new entries;
            // trade-ins and sale on behalf left out). See reports/_intake.php.
            ['label' => 'Cars Bought', 'icon' => 'fa-cart-shopping', 'key' => 'reports',
             'url' => $b . '/modules/reports/stock_intake.php', 'match' => '/modules/reports/stock_intake'],
        ]],
    ];
}

function ivpNavOn(array $item, string $uri): bool
{
    foreach ((array)$item['match'] as $m) {
        if ($m !== '' && str_contains($uri, $m)) return true;
    }
    return false;
}

/** The Inventory sidebar. */
function ivpSidebar(): void
{
    $company = getSetting('company_name', 'Mascardi');
    $support = getSetting('company_phone', '');
    $uri     = (string)($_SERVER['REQUEST_URI'] ?? '');
    $b       = BASE_URL;
    ?>
  <!-- ── Inventory sidebar (the workshop's furniture) ───────────────────── -->
  <div class="wk-scrim" id="wkScrim" hidden></div>
  <aside class="wk-side ivp-side" id="wkSide">
    <a class="wk-brand" href="<?= $b ?>/modules/inventory/dashboard.php">
        <span class="wk-brand-mark"><i class="fa fa-warehouse" aria-hidden="true"></i></span>
        <span class="wk-brand-text">
            <strong><?= e($company) ?></strong>
            <span>Inventory</span>
        </span>
    </a>

    <nav class="wk-nav ivp-nav" aria-label="Inventory">
    <?php foreach (ivpNav() as $group):
        $items = array_values(array_filter($group['items'], fn($it) => empty($it['key']) || canAccess($it['key'])));
        if (!$items) continue;
        if ($group['group'] !== ''): ?>
        <div class="ivp-nav-label"><?= e($group['group']) ?></div>
        <?php endif;
        foreach ($items as $item):
            $on    = ivpNavOn($item, $uri);
            $badge = (int)($item['badge'] ?? 0);
            $tone  = ($item['tone'] ?? 'info') === 'bad' ? 'bad' : 'info';
        ?>
        <a class="wk-nav-item<?= $on ? ' on' : '' ?>" href="<?= e($item['url']) ?>"<?= $on ? ' aria-current="page"' : '' ?>>
            <i class="fa <?= e($item['icon']) ?>" aria-hidden="true"></i>
            <span><?= e($item['label']) ?></span>
            <?php if ($badge > 0): ?>
            <span class="wk-nav-badge wk-nav-badge-<?= $tone ?>"<?= !empty($item['title']) ? ' title="' . e($item['title']) . '"' : '' ?>><?= $badge > 999 ? '999+' : $badge ?></span>
            <?php endif; ?>
        </a>
        <?php if (!empty($item['children'])): ?>
        <div class="wk-sub">
            <?php foreach ($item['children'] as $c): $con = ivpNavOn($c, $uri); ?>
            <a class="wk-sub-item<?= $con ? ' on' : '' ?>" href="<?= e($c['url']) ?>"<?= $con ? ' aria-current="page"' : '' ?>>
                <span class="wk-sub-dot" aria-hidden="true"></span><?= e($c['label']) ?>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php endforeach; ?>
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
        <a class="wk-leave" href="<?= $b ?>/modules/inventory/leave.php">
            <i class="fa fa-arrow-left-long" aria-hidden="true"></i> Back to the main system
        </a>
        <svg class="wk-side-art" viewBox="0 0 240 40" preserveAspectRatio="none" aria-hidden="true" focusable="false">
            <path d="M2 36 H238 M14 36 V22 H58 V36 M70 36 V12 H114 V36 M126 36 V18 H170 V36 M182 36 V8 H226 V36"
                  fill="none" stroke="currentColor" stroke-width="2"
                  stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
    </div>
  </aside>
    <?php
}

} // function_exists('ivpNav')
