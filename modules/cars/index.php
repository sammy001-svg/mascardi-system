<?php
/**
 * Vehicles: Mascardi Inventory, Client Cars, Workshop and Trade-In / On Behalf.
 *
 * Shown as glass cards (assets/css/cars.css), four abreast: the car's photo
 * with what it is (new or used, a discount, where it stands), Compare and a
 * heart for one's favourites, then its name and price, year, mileage, gearbox
 * and engine. Up to four cars can be picked and compared side by side. The
 * table this page used to be is still there under List, for sorting by
 * chassis or owner (api/list.php feeds it).
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/images.php';
require_once __DIR__ . '/_slug.php';
requireLogin();
canAccess('cars') || redirect(BASE_URL . '/index.php');
$pageTitle = 'Cars';
$db = getDB();

$section = $_GET['section'] ?? 'inventory';
if (!in_array($section, ['inventory', 'client', 'workshop', 'consignment'])) $section = 'inventory';
if ($section === 'consignment' && !canAccess('trade_in')) $section = 'inventory';

// Cards or the table, remembered for the session.
if (in_array($_GET['view'] ?? '', ['grid', 'list'], true)) $_SESSION['cars_view'] = $_GET['view'];
$view = ($_SESSION['cars_view'] ?? 'grid') === 'list' ? 'list' : 'grid';

// Header cells and the DataTables column config must agree — a mismatch is what
// triggers "Incorrect column count" warnings.
$usesInventoryLayout = ($section === 'inventory');

// ── Delivered-but-still-in-inventory reconciliation ──────────────────────────
// Historically a lead could reach Delivered without its linked vehicle being
// retired (see the stage-sync note in modules/crm/view_lead.php), leaving sold
// stock sitting in the inventory list. New deliveries no longer do this; this
// surfaces and repairs the existing backlog. Deliberately user-initiated rather
// than an automatic bulk update, since it changes vehicle records.
$staleDelivered = 0;
try {
    $staleDelivered = (int)$db->query("
        SELECT COUNT(DISTINCT c.id)
        FROM cars c
        JOIN crm_leads l ON l.pinned_car_id = c.id
        WHERE l.stage = 'delivered'
          AND (c.status IS NULL OR c.status NOT IN ('delivered','sold'))
    ")->fetchColumn();
} catch (\Throwable $_) { $staleDelivered = 0; }

// POST only: verifyCsrf() returns early on GET, so a link would carry no
// protection for what is a bulk state change.
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'reconcile_delivered'
    && $staleDelivered > 0 && isSuperAdmin()) {
    verifyCsrf();
    try {
        $n = $db->exec("
            UPDATE cars c
            JOIN crm_leads l ON l.pinned_car_id = c.id
            SET c.status = 'delivered', c.show_on_website = 0, c.updated_at = NOW()
            WHERE l.stage = 'delivered'
              AND (c.status IS NULL OR c.status NOT IN ('delivered','sold'))
        ");
        logActivity('update', 'cars', 0, "Reconciled {$n} delivered vehicle(s) out of inventory");
        setFlash('success', $n . ' delivered vehicle(s) moved out of inventory. They now appear under Delivered Cars.');
    } catch (\Throwable $e) {
        error_log('cars reconcile_delivered: ' . $e->getMessage());
        setFlash('error', 'Could not reconcile delivered vehicles: ' . $e->getMessage());
    }
    redirect(BASE_URL . '/modules/cars/index.php?section=inventory');
}

// ── Vehicles with an unrecognised car_type ───────────────────────────────────
// Before the ENUM was widened, saving "Sale on Behalf"/"Trade-In" from the car
// edit form stored '' (MySQL coerces unknown ENUM values when strict mode is
// off). Those rows match no tab and are unreachable in the UI. Detect them so
// they can be brought back and re-assigned.
$orphanTypes = 0;
try {
    $orphanTypes = (int)$db->query("
        SELECT COUNT(*) FROM cars
        WHERE car_type IS NULL
           OR car_type NOT IN ('inventory','client','trade_in','sale_on_behalf')
    ")->fetchColumn();
} catch (\Throwable $_) { $orphanTypes = 0; }

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'fix_car_types'
    && $orphanTypes > 0 && isSuperAdmin()) {
    verifyCsrf();
    try {
        // Widen the ENUM first, otherwise the repair itself cannot store a value.
        $__ct = $db->query("SHOW COLUMNS FROM cars LIKE 'car_type'")->fetch(PDO::FETCH_ASSOC);
        if ($__ct && !str_contains(strtolower($__ct['Type']), 'sale_on_behalf')) {
            $db->exec("ALTER TABLE cars MODIFY COLUMN car_type
                       ENUM('inventory','client','trade_in','sale_on_behalf') DEFAULT 'inventory'");
        }
        // The original choice is unrecoverable — the value never reached the
        // database. Return them to Inventory so they are visible and editable,
        // then the correct type can be set again (and will now stick).
        $n = $db->exec("
            UPDATE cars SET car_type = 'inventory', updated_at = NOW()
            WHERE car_type IS NULL
               OR car_type NOT IN ('inventory','client','trade_in','sale_on_behalf')
        ");
        logActivity('update', 'cars', 0, "Restored {$n} vehicle(s) with an invalid car_type back to Inventory");
        setFlash('success', $n . ' vehicle(s) restored to Inventory. Re-set their vehicle type — it will now save correctly.');
    } catch (\Throwable $e) {
        error_log('cars fix_car_types: ' . $e->getMessage());
        setFlash('error', 'Could not restore vehicles: ' . $e->getMessage());
    }
    redirect(BASE_URL . '/modules/cars/index.php?section=inventory');
}

// The columns the cards read, and the favourites table. Silent once in place.
foreach ([
    "ALTER TABLE cars ADD COLUMN asking_price DECIMAL(15,2) NULL DEFAULT NULL",
    "ALTER TABLE cars ADD COLUMN mileage INT UNSIGNED NULL DEFAULT NULL",
    "ALTER TABLE cars ADD COLUMN engine_cc INT UNSIGNED NULL DEFAULT NULL",
    "ALTER TABLE cars ADD COLUMN offer_price DECIMAL(15,2) NULL DEFAULT NULL",
    "CREATE TABLE IF NOT EXISTS car_favourites (
        user_id    INT       NOT NULL,
        car_id     INT       NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, car_id),
        INDEX idx_car (car_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
] as $__mig) {
    try { $db->exec($__mig); } catch (\Throwable $_) {}
}

// Location scope for supervisors
$supLocId  = supervisorLocationId();
$locFilter = $supLocId ? " AND location_id = " . (int)$supLocId : '';

// Tab badge counts — scoped for supervisors
$cntInv  = (int)$db->query("SELECT COUNT(*) FROM cars WHERE car_type='inventory' AND (status IS NULL OR status NOT IN ('delivered','sold'))$locFilter")->fetchColumn();
$cntCli  = (int)$db->query("SELECT COUNT(*) FROM cars WHERE car_type='client'$locFilter")->fetchColumn();
require_once __DIR__ . '/../../includes/workshop_floor.php';
// The Workshop tab: cars on the floor (checked in with a job card under way), as every dashboard counts them.
$cntWork = wsFloorCount($db, $locFilter);
// Consignment vehicles (trade-in / sale on behalf) belong to customers; without
// their own tab they would appear in none of the sections above.
$cntCons = 0;
try {
    $cntCons = (int)$db->query("SELECT COUNT(*) FROM cars WHERE car_type IN ('trade_in','sale_on_behalf')$locFilter")->fetchColumn();
} catch (\Throwable $_) {}

$sections = [
    'inventory'   => ['Mascardi Inventory',   'fa-warehouse',          't-inv', $cntInv,  'Stock for sale, across every showroom.'],
    'client'      => ['Client Cars',          'fa-user-tie',           't-cli', $cntCli,  "Customers' own cars on our books."],
    'workshop'    => ['Workshop',             'fa-screwdriver-wrench', 't-ws',  $cntWork, 'Every car in the workshop right now.'],
    'consignment' => ['Trade-In / On Behalf', 'fa-handshake',          't-con', $cntCons, 'Customer cars we are selling for them.'],
];
if (!canAccess('trade_in')) unset($sections['consignment']);

// Where each section's cars come from (the same rules as api/list.php).
$baseWhere = match ($section) {
    'workshop'    => wsFloorWhere('c'),
    'consignment' => "c.car_type IN ('trade_in','sale_on_behalf')",
    'client'      => "c.car_type = 'client'",
    default       => "c.car_type = 'inventory' AND (c.status IS NULL OR c.status NOT IN ('delivered','sold'))",
};

// ── The cards: filters, one page of cars ─────────────────────────────────────
$q       = trim((string)($_GET['q'] ?? ''));
$fMake   = trim((string)($_GET['make'] ?? ''));
$fLoc    = $supLocId ? 0 : max(0, (int)($_GET['loc'] ?? 0));
$fYear   = (int)($_GET['year'] ?? 0);
if ($fYear < 1900 || $fYear > 2100) $fYear = 0;
$favOnly = !empty($_GET['fav']);
$sort    = in_array($_GET['sort'] ?? '', ['newest', 'price_asc', 'price_desc', 'year_desc', 'km_asc'], true) ? $_GET['sort'] : 'newest';
$perPage = 24;
$uid     = (int)authUser()['id'];

$makes = []; $locations = []; $years = [];
try {
    $makes = $db->query("SELECT DISTINCT c.make FROM cars c WHERE $baseWhere AND c.make <> ''"
                      . ($supLocId ? " AND c.location_id = " . (int)$supLocId : '') . " ORDER BY c.make")->fetchAll(PDO::FETCH_COLUMN);
    // The years the cars in this section were made, newest first.
    $years = array_map('intval', $db->query("SELECT DISTINCT c.year FROM cars c WHERE $baseWhere AND c.year BETWEEN 1900 AND 2100"
                      . ($supLocId ? " AND c.location_id = " . (int)$supLocId : '') . " ORDER BY c.year DESC")->fetchAll(PDO::FETCH_COLUMN));
    if (!$supLocId) {
        $locations = $db->query("SELECT l.id, l.name FROM locations l
                                  JOIN cars c ON c.location_id = l.id AND $baseWhere
                              GROUP BY l.id, l.name ORDER BY l.name")->fetchAll();
    }
} catch (\Throwable $_) {}

$where = [$baseWhere]; $args = [];
if ($supLocId)       { $where[] = 'c.location_id = ?'; $args[] = (int)$supLocId; }
elseif ($fLoc > 0)   { $where[] = 'c.location_id = ?'; $args[] = $fLoc; }
if ($fMake !== '')   { $where[] = 'c.make = ?'; $args[] = $fMake; }
if ($fYear > 0)      { $where[] = 'c.year = ?'; $args[] = $fYear; }
if ($q !== '') {
    $pidNorm = carProductIdNormalize($q);
    $where[] = "(c.product_id LIKE ? OR c.make LIKE ? OR c.model LIKE ? OR CONCAT(c.make, ' ', c.model) LIKE ?
                 OR c.chassis_number LIKE ? OR c.registration_number LIKE ? OR c.owner_name LIKE ? OR c.color LIKE ?"
             . ($pidNorm !== null ? ' OR c.product_id = ?' : '') . ')';
    $like = '%' . $q . '%';
    array_push($args, $like, $like, $like, $like, $like, $like, $like, $like);
    if ($pidNorm !== null) $args[] = $pidNorm;
}
if ($favOnly) { $where[] = 'EXISTS (SELECT 1 FROM car_favourites f WHERE f.car_id = c.id AND f.user_id = ?)'; $args[] = $uid; }
$whereSql = implode(' AND ', $where);
$priceSql = "COALESCE(NULLIF(c.offer_price, 0), c.asking_price)";
$orderSql = match ($sort) {
    'price_asc'  => "$priceSql IS NULL, $priceSql ASC, c.id DESC",
    'price_desc' => "$priceSql IS NULL, $priceSql DESC, c.id DESC",
    'year_desc'  => 'c.year DESC, c.created_at DESC',
    'km_asc'     => 'c.mileage IS NULL, c.mileage ASC, c.id DESC',
    default      => 'c.created_at DESC, c.id DESC',
};

$total = 0; $cars = [];
if ($view === 'grid') {
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM cars c WHERE $whereSql");
        $st->execute($args);
        $total = (int)$st->fetchColumn();
    } catch (\Throwable $e) { error_log('cars grid count: ' . $e->getMessage()); }
}
$pages  = max(1, (int)ceil($total / $perPage));
$page   = min($pages, max(1, (int)($_GET['p'] ?? 1)));
$offset = ($page - 1) * $perPage;

if ($view === 'grid' && $total > 0) {
    try {
        $st = $db->prepare("
            SELECT c.id, c.product_id, c.make, c.model, c.year, c.color, c.registration_number, c.chassis_number,
                   c.car_type, c.status, c.owner_name, c.transmission, c.fuel_type, c.body_type,
                   c.mileage, c.engine_cc, c.asking_price, c.offer_price,
                   l.name AS location_name,
                   (SELECT ci.file_path FROM car_images ci WHERE ci.car_id = c.id
                     ORDER BY ci.is_primary DESC, ci.id ASC LIMIT 1) AS photo
              FROM cars c
              LEFT JOIN locations l ON l.id = c.location_id
             WHERE $whereSql
             ORDER BY $orderSql
             LIMIT $perPage OFFSET $offset");
        $st->execute($args);
        $cars = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        error_log('cars grid: ' . $e->getMessage());
    }
}
$favs = [];
if ($cars) {
    try {
        $in = implode(',', array_map(static fn($c) => (int)$c['id'], $cars));
        $st = $db->prepare("SELECT car_id FROM car_favourites WHERE user_id = ? AND car_id IN ($in)");
        $st->execute([$uid]);
        $favs = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
    } catch (\Throwable $_) {}
}

$canWriteCars = canWrite('cars');
$canDelCars   = canEditDelete();

/** A link to this page with part of the view changed. */
$carLink = static function (array $over = []) use ($section, $q, $fMake, $fLoc, $fYear, $sort, $favOnly): string {
    $p = array_merge(['section' => $section, 'q' => $q, 'make' => $fMake, 'loc' => $fLoc ?: '', 'year' => $fYear ?: '',
                      'sort' => $sort === 'newest' ? '' : $sort, 'fav' => $favOnly ? 1 : ''], $over);
    if ((int)($p['p'] ?? 0) <= 1) unset($p['p']);
    $p = array_filter($p, static fn($v) => $v !== '' && $v !== null && $v !== false);
    return 'index.php?' . http_build_query($p);
};
$kes = static function (float $v): string {
    $trim = static fn(string $s): string => rtrim(rtrim($s, '0'), '.');
    if ($v >= 1e6) return $trim(number_format($v / 1e6, 2)) . 'M';
    if ($v >= 1e4) return number_format($v / 1e3) . 'K';
    return number_format($v);
};
$stateOf = static function (?string $s, string $section): ?array {
    $map = [
        'in_transit'    => ['In transit', 's-transit'],
        'arrived'       => ['Arrived', 's-arrived'],
        'in_assessment' => ['In assessment', 's-assess'],
        'in_workshop'   => ['In workshop', 's-workshop'],
        'completed'     => [$section === 'inventory' ? 'Ready' : 'Completed', 's-done'],
        'reserved'      => ['Reserved', 's-reserved'],
        'sold'          => ['Sold', 's-sold'],
        'delivered'     => ['Delivered', 's-sold'],
    ];
    if (!$s || !isset($map[$s])) return null;
    // Stock that is simply in and ready needs no label; the rest does.
    if ($section === 'inventory' && in_array($s, ['arrived', 'completed'], true)) return null;
    return $map[$s];
};

// ── The table (List): DataTables, fed by api/list.php ────────────────────────
$invMakes     = [];
$invLocations = [];
$invYears     = [];
if ($view === 'list' && $section === 'inventory') {
    $invMakes = $db->query(
        "SELECT DISTINCT make FROM cars WHERE car_type='inventory' AND make != ''$locFilter ORDER BY make ASC"
    )->fetchAll(PDO::FETCH_COLUMN);
    $invYears = array_map('intval', $db->query(
        "SELECT DISTINCT year FROM cars WHERE car_type='inventory' AND (status IS NULL OR status NOT IN ('delivered','sold'))
            AND year BETWEEN 1900 AND 2100$locFilter ORDER BY year DESC"
    )->fetchAll(PDO::FETCH_COLUMN));
    if (!$supLocId) {
        $invLocations = $db->query(
            "SELECT l.id, l.name FROM locations l
             INNER JOIN cars c ON c.location_id = l.id AND c.car_type = 'inventory'
             GROUP BY l.id, l.name ORDER BY l.name ASC"
        )->fetchAll();
    }
}

// All locations for stock take modal (supervisors only see their own location)
$allLocations = $supLocId
    ? $db->query("SELECT id, name FROM locations WHERE id = " . (int)$supLocId)->fetchAll()
    : $db->query("SELECT id, name FROM locations ORDER BY name ASC")->fetchAll();

// The stock count sheets (SV Inventory Audit, B1 and B3 Keys and Car Count),
// for the Count sheets menu. See _count_sheets.php.
require_once __DIR__ . '/_count_sheets.php';
$scLocs   = scLocations($db);
$scSheets = scLoad($scLocs);
$scSums   = scSummaries($scSheets, $scLocs, scCountsByLocation($db), $supLocId);

$extraJs = '';
if ($view === 'list') {
$extraJs = '<script>
(function () {
    var section = ' . json_encode($section) . ';
    var apiUrl  = ' . json_encode(BASE_URL . '/modules/cars/api/list.php') . ';

    var table = $("#carsTable").DataTable({
        serverSide  : true,
        processing  : true,
        ajax: {
            url  : apiUrl,
            data : function (d) {
                d.section         = section;
                d.filter_make     = $("#filterMake").val()     || "";
                d.filter_year     = $("#filterYear").val()     || "";
                d.filter_location = $("#filterLocation").val() || "";
            },
            error: function () {
                if (typeof window.showToast === "function") {
                    window.showToast("Could not load vehicle data. Please refresh.", "error");
                }
            }
        },
        columns: ' . ($usesInventoryLayout
            ? '[{orderable:true},{orderable:true},{orderable:true},{orderable:true},{orderable:true},{orderable:true},{orderable:true},{orderable:false}]'
            : '[{orderable:true},{orderable:true},{orderable:true},{orderable:true},{orderable:true},{orderable:false}]') . ',
        order      : [[0, "asc"]],
        pageLength : 25,
        dom        : \'<"d-flex justify-content-between align-items-center mb-3"lf>t<"d-flex justify-content-between align-items-center mt-3"ip>\',
        language   : {
            search            : \'\',
            searchPlaceholder : \'Search ID, make, chassis, reg…\',
            emptyTable        : \'No vehicles found.\',
            zeroRecords       : \'No vehicles matched your search.\',
            processing        : \'<div class="text-center py-3 text-muted"><i class="fa fa-spinner fa-spin me-2"></i>Loading…</div>\',
            lengthMenu        : \'Show _MENU_ vehicles\',
            info              : \'Showing _START_–_END_ of _TOTAL_ vehicles\',
            infoEmpty         : \'No vehicles to show\',
            infoFiltered      : \'(filtered from _MAX_ total)\',
        },
    });

    $(document).on("click",  "#filterApply", function () { table.ajax.reload(); });
    $(document).on("click",  "#filterReset", function () {
        $("#filterMake, #filterYear, #filterLocation").val("").trigger("change");
    });
}());
</script>';
}

$pageStyles = ['cars.css'];
include __DIR__ . '/../../includes/header.php';
[$secLabel, $secIcon, , , $secLead] = $sections[$section];
?>
<div class="vc" id="vc">

<header class="vc-head">
    <div class="vc-title">
        <span class="vc-title-ico"><i class="fa <?= e($secIcon) ?>" aria-hidden="true"></i></span>
        <div>
            <h1><?= e($secLabel) ?> <span class="n"><?= number_format((int)$sections[$section][3]) ?></span></h1>
            <p><?= e($secLead) ?></p>
        </div>
    </div>
    <div class="vc-actions">
        <button class="vc-btn" data-bs-toggle="modal" data-bs-target="#stockTakeModal">
            <i class="fa fa-clipboard-check"></i>Stock taking
        </button>
        <div class="dropdown">
            <button type="button" class="vc-btn" data-bs-toggle="dropdown" aria-expanded="false" title="Printable stock count sheets, on the company letterhead">
                <i class="fa fa-file-pdf"></i>Count sheets<i class="fa fa-chevron-down vc-caret" aria-hidden="true"></i>
            </button>
            <ul class="dropdown-menu dropdown-menu-end vc-sc-menu">
                <li><h6 class="dropdown-header">Print or save as PDF</h6></li>
                <?php foreach ($scSheets as $k => $s): $sm = $scSums[$k]; ?>
                <li><a class="dropdown-item" href="<?= BASE_URL ?>/modules/cars/count_sheet.php?sheet=<?= e($k) ?>" target="_blank" rel="noopener">
                    <i class="fa <?= $k === 'sv' ? 'fa-clipboard-check' : 'fa-key' ?>" aria-hidden="true"></i>
                    <span class="t"><b><?= e($s['name']) ?></b><small><?= e($sm['where']) ?></small></span>
                    <span class="n" title="Vehicles on the sheet"><?= number_format($sm['cars']) ?></span>
                </a></li>
                <?php endforeach; ?>
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item" href="<?= BASE_URL ?>/modules/cars/count_sheet.php?sheet=<?= $supLocId ? 'loc-' . (int)$supLocId : e((string)array_key_first($scSheets)) ?>" target="_blank" rel="noopener">
                    <i class="fa fa-location-dot" aria-hidden="true"></i>
                    <span class="t"><b>Any other location</b><small>Pick it at the top of the sheet</small></span>
                </a></li>
                <li><a class="dropdown-item" href="<?= BASE_URL ?>/modules/cars/count_sheets.php">
                    <i class="fa fa-sliders" aria-hidden="true"></i>
                    <span class="t"><b><?= canWrite('cars') ? 'Set up the sheets' : 'What each sheet covers' ?></b><small>Choose the floors on each sheet</small></span>
                </a></li>
            </ul>
        </div>
        <?php if ($section === 'inventory'): ?>
        <button class="vc-btn" id="exportExcelBtn" title="Download inventory as an Excel spreadsheet">
            <i class="fa fa-file-excel"></i>Export
        </button>
        <?php endif; ?>
        <?php if ($canWriteCars): ?>
        <a href="<?= BASE_URL ?>/modules/cars/add.php" class="vc-btn primary"><i class="fa fa-plus"></i>Add car</a>
        <?php endif; ?>
    </div>
</header>

<!-- ── The four sections ────────────────────────────────────────────────── -->
<nav class="vc-tabs" aria-label="Sections">
    <?php foreach ($sections as $k => [$lbl, $icon, $tone, $n]): ?>
    <a href="?section=<?= e($k) ?>" class="vc-tab <?= e($tone) ?><?= $section === $k ? ' on' : '' ?>" <?= $section === $k ? 'aria-current="page"' : '' ?>>
        <span class="ic"><i class="fa <?= e($icon) ?>"></i></span>
        <span><?= e($lbl) ?></span>
        <b><?= number_format((int)$n) ?></b>
    </a>
    <?php endforeach; ?>
</nav>

<?php if ($section === 'consignment'): ?>
<div class="alert alert-info py-2 small d-flex align-items-center justify-content-between flex-wrap gap-2">
    <span>
        <i class="fa fa-circle-info me-1"></i>
        These vehicles belong to customers. Owners, commission and payouts are managed in the dedicated module.
    </span>
    <a href="<?= BASE_URL ?>/modules/trade_in/index.php" class="btn btn-sm btn-info">
        <i class="fa fa-handshake me-1"></i>Open Trade-In &amp; Sale on Behalf
    </a>
</div>
<?php endif; ?>

<?php if ($orphanTypes > 0): ?>
<div class="alert alert-danger d-flex align-items-center justify-content-between flex-wrap gap-2 py-2">
    <span class="small">
        <i class="fa fa-triangle-exclamation me-1"></i>
        <strong><?= $orphanTypes ?></strong> vehicle<?= $orphanTypes !== 1 ? 's have' : ' has' ?> an unrecognised
        vehicle type and <?= $orphanTypes !== 1 ? 'are' : 'is' ?> not showing under any tab.
        This happened when "Sale on Behalf" / "Trade-In" was saved before the database accepted those values.
    </span>
    <?php if (isSuperAdmin()): ?>
    <form method="POST" action="?section=inventory" class="d-inline"
          onsubmit="return confirm('Restore <?= $orphanTypes ?> vehicle(s) to Inventory?\n\nTheir original type could not be saved, so it cannot be recovered — they will return to Inventory where you can set the correct type again.\n\nNothing is deleted.')">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="fix_car_types">
        <button type="submit" class="btn btn-sm btn-danger">
            <i class="fa fa-rotate-left me-1"></i>Restore them
        </button>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($section === 'inventory' && $staleDelivered > 0): ?>
<div class="alert alert-warning d-flex align-items-center justify-content-between flex-wrap gap-2 py-2">
    <span class="small">
        <i class="fa fa-triangle-exclamation me-1"></i>
        <strong><?= $staleDelivered ?></strong> vehicle<?= $staleDelivered !== 1 ? 's are' : ' is' ?>
        linked to a lead marked <strong>Delivered</strong> but still listed in inventory.
    </span>
    <?php if (isSuperAdmin()): ?>
    <form method="POST" action="?section=inventory" class="d-inline"
          onsubmit="return confirm('Move <?= $staleDelivered ?> delivered vehicle(s) out of inventory?\n\nThey will be set to Delivered, hidden from the website, and listed under \'Sold / Delivered\'.\n\nNo records are deleted.')">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="reconcile_delivered">
        <button type="submit" class="btn btn-sm btn-warning">
            <i class="fa fa-wand-magic-sparkles me-1"></i>Move them out of inventory
        </button>
    </form>
    <?php else: ?>
    <span class="small text-muted">Ask a Super Admin to reconcile these.</span>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($view === 'grid'): ?>
<!-- ── Search and filters ───────────────────────────────────────────────── -->
<form method="GET" class="vc-bar" role="search" id="vcFilters">
    <input type="hidden" name="section" value="<?= e($section) ?>">
    <?php if ($favOnly): ?><input type="hidden" name="fav" value="1"><?php endif; ?>
    <div class="vc-search">
        <i class="fa fa-magnifying-glass" aria-hidden="true"></i>
        <input type="search" name="q" class="form-control" value="<?= e($q) ?>" aria-label="Search vehicles"
               placeholder="Search make, model, plate, chassis, owner, MSC number…">
    </div>
    <?php if ($makes): ?>
    <select name="make" class="form-select" aria-label="Make" data-autosubmit>
        <option value="">All makes</option>
        <?php foreach ($makes as $mk): ?>
        <option value="<?= e($mk) ?>" <?= $fMake === $mk ? 'selected' : '' ?>><?= e($mk) ?></option>
        <?php endforeach; ?>
    </select>
    <?php endif; ?>
    <?php if ($years): ?>
    <select name="year" class="form-select" aria-label="Year" data-autosubmit>
        <option value="">All years</option>
        <?php foreach ($years as $yr): ?>
        <option value="<?= (int)$yr ?>" <?= $fYear === (int)$yr ? 'selected' : '' ?>><?= (int)$yr ?></option>
        <?php endforeach; ?>
    </select>
    <?php endif; ?>
    <?php if ($locations): ?>
    <select name="loc" class="form-select" aria-label="Location" data-autosubmit>
        <option value="">Every showroom</option>
        <?php foreach ($locations as $loc): ?>
        <option value="<?= (int)$loc['id'] ?>" <?= $fLoc === (int)$loc['id'] ? 'selected' : '' ?>><?= e($loc['name']) ?></option>
        <?php endforeach; ?>
    </select>
    <?php endif; ?>
    <select name="sort" class="form-select" aria-label="Order" data-autosubmit>
        <option value="newest"     <?= $sort === 'newest'     ? 'selected' : '' ?>>Newest first</option>
        <option value="price_asc"  <?= $sort === 'price_asc'  ? 'selected' : '' ?>>Price: low to high</option>
        <option value="price_desc" <?= $sort === 'price_desc' ? 'selected' : '' ?>>Price: high to low</option>
        <option value="year_desc"  <?= $sort === 'year_desc'  ? 'selected' : '' ?>>Year: newest</option>
        <option value="km_asc"     <?= $sort === 'km_asc'     ? 'selected' : '' ?>>Mileage: lowest</option>
    </select>
    <a href="<?= e($carLink(['fav' => $favOnly ? '' : 1, 'p' => 1])) ?>" class="vc-btn<?= $favOnly ? ' on' : '' ?>"
       title="<?= $favOnly ? 'Show every car again' : 'Only the cars you have hearted' ?>">
        <i class="fa-<?= $favOnly ? 'solid' : 'regular' ?> fa-heart"></i>Favourites
    </a>
    <button class="vc-btn primary"><i class="fa fa-magnifying-glass"></i>Search</button>
    <?php if ($q !== '' || $fMake !== '' || $fLoc || $fYear || $favOnly || $sort !== 'newest'): ?>
    <a href="?section=<?= e($section) ?>" class="vc-btn"><i class="fa fa-rotate-left"></i>Clear</a>
    <?php endif; ?>
    <span class="vc-view" role="group" aria-label="View">
        <a href="<?= e($carLink(['view' => 'grid'])) ?>" class="on" title="Cards" aria-current="true"><i class="fa fa-grip"></i></a>
        <a href="<?= e($carLink(['view' => 'list'])) ?>" title="List"><i class="fa fa-list"></i></a>
    </span>
</form>

<div class="vc-meta">
    <span>
        <?php if ($total): ?>Showing <b><?= number_format($offset + 1) ?>–<?= number_format($offset + count($cars)) ?></b> of <b><?= number_format($total) ?></b>
        <?php else: ?>No vehicles to show<?php endif; ?>
        <?= $favOnly ? ' · your favourites' : '' ?>
    </span>
    <span class="text-muted small"><i class="fa fa-table-columns me-1"></i>Pick up to four cars with Compare to set them side by side.</span>
</div>

<?php if (!$cars): ?>
<div class="vc-empty">
    <span class="ic"><i class="fa <?= $favOnly ? 'fa-heart' : 'fa-car-side' ?>"></i></span>
    <?php if ($favOnly): ?>
    <h3>No favourites here yet</h3>
    <p>Tap the heart on a car to keep it in sight. Your favourites are yours alone.</p>
    <?php elseif ($q !== '' || $fMake !== '' || $fLoc || $fYear): ?>
    <h3>No car matches</h3>
    <p>Try another search, or clear the filters to see every car in this section.</p>
    <?php else: ?>
    <h3>Nothing in <?= e($secLabel) ?></h3>
    <p><?= $section === 'workshop' ? 'No car is in the workshop right now.' : 'Cars added to this section will appear here.' ?></p>
    <?php endif; ?>
    <div class="vc-actions justify-content-center">
        <?php if ($q !== '' || $fMake !== '' || $fLoc || $fYear || $favOnly): ?>
        <a href="?section=<?= e($section) ?>" class="vc-btn"><i class="fa fa-rotate-left"></i>Clear the filters</a>
        <?php endif; ?>
        <?php if ($canWriteCars && $section !== 'workshop'): ?>
        <a href="<?= BASE_URL ?>/modules/cars/add.php" class="vc-btn primary"><i class="fa fa-plus"></i>Add car</a>
        <?php endif; ?>
    </div>
</div>
<?php else: ?>
<div class="vc-gridwrap">
<div class="vc-grid">
<?php foreach ($cars as $i => $c):
    $id     = (int)$c['id'];
    $name   = trim($c['make'] . ' ' . $c['model']);
    $url    = BASE_URL . '/modules/cars/' . ($section === 'workshop' ? 'workshop.php' : 'view.php') . '?id=' . $id;
    $photo  = (string)($c['photo'] ?? '');
    $set    = $photo !== '' ? imgSrcset('cars', $photo) : '';
    $src    = $photo !== '' ? imgFallbackUrl('cars', $photo, 640) : '';
    $km     = $c['mileage'] !== null && $c['mileage'] !== '' ? (int)$c['mileage'] : null;
    $isNew  = $km !== null && $km < 1000;
    $ask    = (float)($c['asking_price'] ?? 0);
    $offer  = (float)($c['offer_price'] ?? 0);
    $price  = ($offer > 0 && ($ask <= 0 || $offer < $ask)) ? $offer : $ask;
    $cut    = ($offer > 0 && $ask > 0 && $offer < $ask) ? $ask - $offer : 0;
    $trans  = $c['transmission'] ? ($c['transmission'] === 'cvt' ? 'CVT' : ucfirst((string)$c['transmission'])) : '';
    $fuel   = $c['fuel_type'] ? ucfirst((string)$c['fuel_type']) : '';
    $cc     = (int)($c['engine_cc'] ?? 0);
    $engine = $c['fuel_type'] === 'electric' ? 'Electric'
            : trim(($cc > 0 ? number_format($cc / 1000, 1) . 'L ' : '') . $fuel);
    if ($engine === '' && $c['body_type']) $engine = (string)$c['body_type'];
    $plate  = trim((string)$c['registration_number']) !== '' ? strtoupper((string)$c['registration_number']) : '';
    $state  = $stateOf($c['status'] ?? null, $section);
    $isFav  = isset($favs[$id]);
    $owned  = in_array($section, ['client', 'workshop'], true);
    $kind   = $c['car_type'] === 'trade_in' ? 'Trade-in' : ($c['car_type'] === 'sale_on_behalf' ? 'On behalf' : '');
    $sub    = implode(' · ', array_filter([(string)$c['year'], $km !== null ? number_format($km) . ' km' : '', $trans]));
    $cmp    = [
        'id' => $id, 'name' => $name, 'url' => $url, 'img' => $src,
        'price' => $price > 0 ? $price : null, 'priceText' => $price > 0 ? 'KES ' . number_format($price) : '—',
        'year' => (int)$c['year'] ?: null, 'km' => $km, 'kmText' => $km !== null ? number_format($km) . ' km' : '—',
        'trans' => $trans ?: '—', 'engine' => $engine ?: '—', 'fuel' => $fuel ?: '—',
        'body' => $c['body_type'] ?: '—', 'color' => $c['color'] ? ucfirst((string)$c['color']) : '—',
        'plate' => $plate ?: 'Unregistered', 'where' => $c['location_name'] ?: '—',
        'state' => $state[0] ?? ($c['status'] ? ucwords(str_replace('_', ' ', (string)$c['status'])) : '—'),
    ];
?>
    <article class="vc-card" style="--i:<?= $i ?>" data-id="<?= $id ?>"
             data-car="<?= e(json_encode($cmp, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>">
        <a class="vc-media" href="<?= e($url) ?>" tabindex="-1" aria-label="Open <?= e($name) ?>">
            <?php if ($photo !== ''): ?>
            <img src="<?= e($src) ?>" alt="<?= e(trim($c['year'] . ' ' . $name)) ?>" loading="lazy" decoding="async"
                 <?php if ($set): ?>srcset="<?= e($set) ?>" sizes="(max-width: 600px) 92vw, 360px"<?php endif; ?>>
            <?php else: ?>
            <span class="vc-none"><i class="fa fa-car-side" aria-hidden="true"></i><em>No photo yet</em></span>
            <?php endif; ?>
            <?php if (!$owned && $c['location_name']): ?>
            <span class="vc-where"><i class="fa fa-location-dot"></i><?= e($c['location_name']) ?></span>
            <?php endif; ?>
        </a>

        <div class="vc-top">
            <div class="vc-chips">
                <?php if (!$owned): ?>
                <span class="vc-chip<?= $isNew ? ' new' : '' ?>"><?php if ($isNew): ?><i class="dot"></i><?php endif; ?><?= $isNew ? 'New' : 'Used' ?></span>
                <?php endif; ?>
                <?php if ($kind !== ''): ?><span class="vc-chip"><?= e($kind) ?></span><?php endif; ?>
                <?php if ($cut > 0): ?>
                <span class="vc-chip deal" title="Was KES <?= e(number_format($ask)) ?>"><i class="dot"></i>−KES <?= e($kes($cut)) ?></span>
                <?php endif; ?>
                <?php if ($state): ?><span class="vc-chip state <?= e($state[1]) ?>"><?= e($state[0]) ?></span><?php endif; ?>
            </div>
            <div class="vc-tools">
                <button type="button" class="vc-cmp" data-cmp="<?= $id ?>" aria-pressed="false" title="Compare">
                    <i class="fa fa-table-columns"></i><span>Compare</span>
                </button>
                <button type="button" class="vc-ico vc-fav<?= $isFav ? ' on' : '' ?>" data-fav="<?= $id ?>"
                        aria-pressed="<?= $isFav ? 'true' : 'false' ?>" aria-label="Favourite <?= e($name) ?>"
                        title="<?= $isFav ? 'In your favourites: click to remove' : 'Add to your favourites' ?>">
                    <i class="fa-<?= $isFav ? 'solid' : 'regular' ?> fa-heart"></i>
                </button>
                <div class="dropdown">
                    <button type="button" class="vc-ico" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More for <?= e($name) ?>">
                        <i class="fa fa-ellipsis"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><a class="dropdown-item" href="<?= BASE_URL ?>/modules/cars/view.php?id=<?= $id ?>"><i class="fa fa-eye"></i>Open the car</a></li>
                        <?php if ($c['status'] === 'in_workshop'): ?>
                        <li><a class="dropdown-item" href="<?= BASE_URL ?>/modules/cars/workshop.php?id=<?= $id ?>"><i class="fa fa-screwdriver-wrench"></i>Workshop progress</a></li>
                        <?php endif; ?>
                        <?php if ($canWriteCars): ?>
                        <li><a class="dropdown-item" href="<?= BASE_URL ?>/modules/cars/edit.php?id=<?= $id ?>"><i class="fa fa-pen"></i>Edit details</a></li>
                        <li><a class="dropdown-item" href="<?= BASE_URL ?>/modules/cars/media.php?id=<?= $id ?>"><i class="fa fa-images"></i>Photos</a></li>
                        <?php endif; ?>
                        <?php if ($canDelCars): ?>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item text-danger confirm-delete" href="<?= BASE_URL ?>/modules/cars/delete.php?id=<?= $id ?>"><i class="fa fa-trash"></i>Delete</a></li>
                        <?php endif; ?>
                    </ul>
                </div>
            </div>
        </div>

        <div class="vc-body">
            <div class="vc-line">
                <a class="vc-name" href="<?= e($url) ?>" title="<?= e($name . ($c['product_id'] ? ' · ' . $c['product_id'] : '')) ?>"><?= e($name) ?></a>
                <?php if ($owned): ?>
                    <?php if ($plate !== ''): ?><span class="vc-plate"><?= e($plate) ?></span><?php else: ?><span class="vc-price muted">No plate</span><?php endif; ?>
                <?php elseif ($price > 0): ?>
                    <span class="vc-price" title="KES <?= e(number_format($price)) ?>"><small>KES</small><?= e($kes($price)) ?></span>
                <?php else: ?>
                    <span class="vc-price muted">Price on request</span>
                <?php endif; ?>
            </div>
            <div class="vc-line">
                <span class="vc-sub"><?= e($sub !== '' ? $sub : 'Year not recorded') ?></span>
                <?php if ($owned): ?>
                <span class="vc-sub r" title="Owner"><i class="fa fa-user me-1"></i><?= e($c['owner_name'] ?: ($c['car_type'] === 'inventory' ? 'Our stock' : 'Owner not recorded')) ?></span>
                <?php elseif ($engine !== ''): ?>
                <span class="vc-sub r"><?= e($engine) ?></span>
                <?php endif; ?>
            </div>
        </div>
    </article>
<?php endforeach; ?>
</div>
</div>

<?php if ($pages > 1):
    $win = array_unique(array_merge([1, $pages], range(max(1, $page - 2), min($pages, $page + 2))));
    sort($win);
?>
<nav class="vc-pager" aria-label="Pages">
    <span>Page <?= $page ?> of <?= $pages ?></span>
    <div class="vc-pages">
        <?php if ($page > 1): ?><a href="<?= e($carLink(['p' => $page - 1])) ?>" aria-label="Previous page"><i class="fa fa-chevron-left"></i></a>
        <?php else: ?><span class="off" aria-hidden="true"><i class="fa fa-chevron-left"></i></span><?php endif; ?>
        <?php $prev = 0; foreach ($win as $n): ?>
            <?php if ($prev && $n > $prev + 1): ?><span class="gap">…</span><?php endif; ?>
            <?php if ($n === $page): ?><span class="on" aria-current="page"><?= $n ?></span>
            <?php else: ?><a href="<?= e($carLink(['p' => $n])) ?>"><?= $n ?></a><?php endif; ?>
        <?php $prev = $n; endforeach; ?>
        <?php if ($page < $pages): ?><a href="<?= e($carLink(['p' => $page + 1])) ?>" aria-label="Next page"><i class="fa fa-chevron-right"></i></a>
        <?php else: ?><span class="off" aria-hidden="true"><i class="fa fa-chevron-right"></i></span><?php endif; ?>
    </div>
</nav>
<?php endif; ?>
<?php endif; ?>

<?php else: /* ── List ── */ ?>
<div class="d-flex justify-content-end mb-2">
    <span class="vc-view" role="group" aria-label="View">
        <a href="<?= e($carLink(['view' => 'grid'])) ?>" title="Cards"><i class="fa fa-grip"></i></a>
        <a href="<?= e($carLink(['view' => 'list'])) ?>" class="on" title="List" aria-current="true"><i class="fa fa-list"></i></a>
    </span>
</div>
<?php if ($section === 'inventory' && ($invMakes || $invLocations || $invYears)): ?>
<div class="card mb-3">
    <div class="card-body py-2">
        <div class="row g-2 align-items-end">
            <div class="col-md-3 col-sm-6">
                <label class="form-label small text-muted mb-1">Make</label>
                <select id="filterMake" class="form-select form-select-sm">
                    <option value="">All Makes</option>
                    <?php foreach ($invMakes as $mk): ?>
                    <option value="<?= e($mk) ?>"><?= e($mk) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 col-sm-6">
                <label class="form-label small text-muted mb-1">Year</label>
                <select id="filterYear" class="form-select form-select-sm">
                    <option value="">All Years</option>
                    <?php foreach ($invYears as $yr): ?>
                    <option value="<?= (int)$yr ?>"><?= (int)$yr ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3 col-sm-6">
                <label class="form-label small text-muted mb-1">Location</label>
                <select id="filterLocation" class="form-select form-select-sm">
                    <option value="">All Locations</option>
                    <?php foreach ($invLocations as $loc): ?>
                    <option value="<?= (int)$loc['id'] ?>"><?= e($loc['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-auto d-flex gap-2">
                <button id="filterApply" class="btn btn-sm btn-primary"><i class="fa fa-filter me-1"></i>Filter</button>
                <button id="filterReset" class="btn btn-sm btn-outline-secondary"><i class="fa fa-xmark me-1"></i>Reset</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-body p-0">
        <table id="carsTable" class="table table-hover mb-0" style="width:100%">
            <thead>
                <tr>
                    <th class="ps-3">Vehicle</th>
                    <th>Chassis</th>
                    <?php if ($usesInventoryLayout): ?>
                    <th>Mileage</th>
                    <th>Location</th>
                    <th>Price</th>
                    <th>Offer / Sale Price</th>
                    <?php else: ?>
                    <th>Owner</th>
                    <th>Owner's Number</th>
                    <?php endif; ?>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody></tbody>
        </table>
    </div>
</div>
<?php endif; ?>

</div><!-- /.vc -->

<?php
// Captured here and echoed by footer.php as direct children of <body>, outside
// .page-body, so the pop-ups and the compare tray sit above everything.
ob_start(); ?>
<?php if ($view === 'grid'): ?>
<div class="vc vc-tray" id="vcTray" role="region" aria-label="Cars to compare">
    <div class="vc-tray-t"><span id="vcTrayN">0</span> of 4 picked<small>Pick at least two to compare</small></div>
    <div class="vc-slots" id="vcSlots"></div>
    <button type="button" class="go" id="vcCompareGo" disabled><i class="fa fa-table-columns"></i>Compare</button>
    <button type="button" class="x" id="vcCompareClear" title="Clear the comparison" aria-label="Clear the comparison"><i class="fa fa-xmark"></i></button>
</div>
<div class="modal fade vc vc-cmp-modal" id="vcCmpModal" tabindex="-1" aria-labelledby="vcCmpTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable modal-fullscreen-lg-down">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="vcCmpTitle"><i class="fa fa-table-columns me-2 text-primary"></i>Side by side</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0"><div class="vc-cmp-grid" id="vcCmpBody"></div></div>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="modal fade" id="stockTakeModal" tabindex="-1" aria-labelledby="stockTakeModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">

            <div class="modal-header border-0 pb-0" style="background:#1e293b;border-radius:8px 8px 0 0">
                <div class="d-flex align-items-center gap-2">
                    <div style="width:36px;height:36px;background:rgba(37,99,235,.25);border-radius:8px;display:flex;align-items:center;justify-content:center">
                        <i class="fa fa-clipboard-check text-white" style="font-size:15px"></i>
                    </div>
                    <div>
                        <h5 class="modal-title text-white mb-0 fw-bold" id="stockTakeModalLabel">Stock Taking</h5>
                        <div style="font-size:11px;color:#94a3b8">Physical vehicle count &amp; verification</div>
                    </div>
                </div>
                <button type="button" class="btn-close btn-close-white ms-auto" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body p-0">

                <!-- ── Form controls ──────────────────────────────────────── -->
                <div class="p-4 border-bottom" style="background:#f8fafc">
                    <div class="row g-3">
                        <div class="col-md-3 col-sm-6">
                            <label class="form-label small fw-semibold text-secondary mb-1">
                                <i class="fa fa-calendar me-1"></i>Date of Stock Take
                            </label>
                            <input type="date" id="stDate" class="form-control form-control-sm shadow-none"
                                   value="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="col-md-2 col-sm-6">
                            <label class="form-label small fw-semibold text-secondary mb-1">
                                <i class="fa fa-clock me-1"></i>Time
                            </label>
                            <input type="time" id="stTime" class="form-control form-control-sm shadow-none"
                                   value="<?= date('H:i') ?>">
                        </div>
                        <div class="col-md-4 col-sm-6">
                            <label class="form-label small fw-semibold text-secondary mb-1">
                                <i class="fa fa-location-dot me-1"></i>Location
                            </label>
                            <select id="stLocation" class="form-select form-select-sm shadow-none">
                                <option value="">— Select location —</option>
                                <?php foreach ($allLocations as $loc): ?>
                                <option value="<?= (int)$loc['id'] ?>"><?= e($loc['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3 col-sm-6">
                            <label class="form-label small fw-semibold text-secondary mb-1">
                                <i class="fa fa-note-sticky me-1"></i>Notes <span class="fw-normal text-muted">(optional)</span>
                            </label>
                            <input type="text" id="stNotes" class="form-control form-control-sm shadow-none"
                                   placeholder="Any remarks…">
                        </div>
                    </div>
                </div>

                <!-- ── Summary bar ────────────────────────────────────────── -->
                <div id="stSummary" class="d-none px-4 py-2 border-bottom d-flex align-items-center justify-content-between flex-wrap gap-2"
                     style="background:#eff6ff">
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-primary rounded-pill" style="font-size:12px" id="stTotalCount">0</span>
                        <span class="fw-semibold" id="stLocName"></span>
                        <span class="text-muted small">— vehicles in system</span>
                    </div>
                    <div class="d-flex align-items-center gap-3">
                        <span class="text-success fw-semibold small">
                            <i class="fa fa-check-circle me-1"></i><span id="stCheckedCount">0 confirmed</span>
                        </span>
                        <span class="text-danger small" id="stMissingWrap" style="display:none">
                            <i class="fa fa-circle-xmark me-1"></i><span id="stMissingCount">0 unconfirmed</span>
                        </span>
                    </div>
                </div>

                <!-- ── Car checklist ──────────────────────────────────────── -->
                <div id="stCarList" style="min-height:220px;max-height:55vh;overflow-y:auto">
                    <div class="text-center py-5 text-muted">
                        <i class="fa fa-location-dot fa-2x mb-3 d-block" style="color:#2563eb;opacity:.35"></i>
                        <div class="fw-semibold">Select a location to begin</div>
                        <div class="small mt-1">The vehicle list will load automatically</div>
                    </div>
                </div>

            </div><!-- /modal-body -->

            <div class="modal-footer border-top d-flex justify-content-between align-items-center"
                 style="background:#f8fafc">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">
                    <i class="fa fa-xmark me-1"></i>Cancel
                </button>
                <button type="button" id="stSaveBtn" class="btn btn-primary px-4">
                    <i class="fa fa-save me-1"></i>Save &amp; Print
                </button>
            </div>

        </div>
    </div>
</div>

<script>
/* Stock Take JS — runs here, AFTER the modal HTML above is in the DOM */
(function () {
    var stApiUrl  = '<?= BASE_URL ?>/modules/cars/api/stocktake.php';
    var printUrl  = '<?= BASE_URL ?>/modules/cars/stocktake_print.php';
    var _savedId  = null;

    function esc(s) {
        return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }
    function updateCounts() {
        var total = $('.st-car-check').length;
        var chk   = $('.st-car-check:checked').length;
        $('#stCheckedCount').text(chk + ' confirmed');
        $('#stMissingCount').text((total - chk) + ' unconfirmed');
        $('#stMissingWrap').toggle(total - chk > 0);
        $('#stSelectAll').prop('indeterminate', chk > 0 && chk < total)
                         .prop('checked', chk === total && total > 0);
    }

    function renderCarList(cars, total, location) {
        if (!cars.length) {
            $('#stCarList').html('<div class="alert alert-info m-3"><i class="fa fa-info-circle me-2"></i>No vehicles on record at this location.</div>');
            $('#stSummary').addClass('d-none');
            return;
        }
        $('#stTotalCount').text(total);
        $('#stLocName').text(location ? location.name : '');
        $('#stSummary').removeClass('d-none');

        var statusLabel = {in_transit:'In Transit',arrived:'Arrived',in_assessment:'In Assessment',in_workshop:'In Workshop',completed:'Completed',sold:'Sold',delivered:'Delivered',reserved:'Reserved'};
        var statusColor = {arrived:'success',in_transit:'secondary',in_assessment:'warning',in_workshop:'warning',completed:'info',sold:'dark',delivered:'dark',reserved:'purple'};

        var rows = '';
        cars.forEach(function(car, i) {
            var sc = statusColor[car.status] || 'secondary';
            var sl = statusLabel[car.status] || car.status;
            rows += '<tr>' +
                '<td class="text-center" style="width:44px"><input type="checkbox" class="form-check-input st-car-check" value="' + car.id + '"></td>' +
                '<td class="text-muted" style="width:36px">' + (i+1) + '</td>' +
                '<td><strong>' + esc(car.make + ' ' + car.model) + '</strong> <span class="text-muted small">' + esc(car.year||'') + '</span></td>' +
                '<td><code style="font-size:11px">' + esc(car.chassis_number||'—') + '</code></td>' +
                '<td>' + esc(car.registration_number||'—') + '</td>' +
                '<td>' + esc(car.color||'—') + '</td>' +
                '<td><span class="badge bg-' + sc + '">' + esc(sl) + '</span></td>' +
                '</tr>';
        });

        $('#stCarList').html(
            '<div class="table-responsive">' +
            '<table class="table table-sm table-hover align-middle mb-0" style="font-size:13px">' +
            '<thead style="background:#f8fafc;position:sticky;top:0;z-index:1"><tr>' +
            '<th style="width:44px" class="text-center"><input type="checkbox" id="stSelectAll" class="form-check-input" title="Select all"></th>' +
            '<th style="width:36px">#</th><th>Vehicle</th><th>Chassis</th><th>Reg. No.</th><th>Color</th><th>Status</th>' +
            '</tr></thead><tbody>' + rows + '</tbody></table></div>'
        );
        updateCounts();

        $('#stCarList').off('change').on('change', '#stSelectAll', function () {
            $('.st-car-check').prop('checked', $(this).is(':checked'));
            updateCounts();
        }).on('change', '.st-car-check', function () {
            updateCounts();
        });
    }

    var EMPTY = '<div class="text-center py-5 text-muted"><i class="fa fa-location-dot fa-2x mb-3 d-block" style="color:#2563eb;opacity:.35"></i><div class="fw-semibold">Select a location to begin</div><div class="small mt-1">The vehicle list will load automatically</div></div>';

    // Location change — reload car list
    $(document).on('change', '#stLocation', function () {
        var locId = $(this).val();
        _savedId = null;
        resetSaveBtn();
        if (!locId) {
            $('#stCarList').html(EMPTY);
            $('#stSummary').addClass('d-none');
            return;
        }
        $('#stCarList').html('<div class="text-center py-5 text-muted"><i class="fa fa-spinner fa-spin fa-2x mb-3 d-block text-primary"></i>Loading vehicles…</div>');
        $('#stSummary').addClass('d-none');

        fetch(stApiUrl + '?location_id=' + encodeURIComponent(locId))
            .then(function(r){ return r.json(); })
            .then(function(d){ renderCarList(d.cars||[], d.total||0, d.location); })
            .catch(function(){ $('#stCarList').html('<div class="alert alert-danger m-3">Failed to load vehicles. Please try again.</div>'); });
    });

    // Reset modal on close
    $(document).on('hidden.bs.modal', '#stockTakeModal', function () {
        _savedId = null;
        resetSaveBtn();
        $('#stLocation').val('');
        $('#stNotes').val('');
        $('#stSummary').addClass('d-none');
        $('#stCarList').html(EMPTY);
    });

    function resetSaveBtn() {
        $('#stSaveBtn').off('click').prop('disabled', false)
            .html('<i class="fa fa-save me-1"></i>Save &amp; Print')
            .on('click', doSaveAndPrint);
    }

    function doSaveAndPrint() {
        if (_savedId) { window.open(printUrl + '?id=' + _savedId, '_blank'); return; }
        var locId = $('#stLocation').val();
        var date  = $('#stDate').val();
        var time  = $('#stTime').val();
        if (!locId) { alert('Please select a location.'); return; }
        if (!date)  { alert('Please enter the date.'); return; }
        if (!time)  { alert('Please enter the time.'); return; }

        var ids = [];
        $('.st-car-check:checked').each(function(){ ids.push(parseInt(this.value, 10)); });

        var btn = $('#stSaveBtn');
        btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin me-1"></i>Saving…');

        /* The token travels in the body as well as the header footer.php adds.
           Either alone is enough; both means a page that somehow loads without
           that patch still saves rather than failing for a reason nobody can
           see from here. */
        var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

        fetch(stApiUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type':'application/json', 'Accept':'application/json',
                      'X-CSRF-Token': csrf},
            body: JSON.stringify({ location_id: parseInt(locId, 10), date: date, time: time,
                                   confirmed_ids: ids, notes: $('#stNotes').val().trim(),
                                   csrf_token: csrf })
        })
        /* Read it as text and parse it here, rather than calling .json() and
           letting it throw. When the server answers with something that is not
           JSON -- a session page, a PHP error, a refusal -- .json() throws
           "unexpected token <", every branch below is skipped, and the catch
           says "Failed to save. Please try again." The reason was on the wire
           the whole time and was being thrown away. */
        .then(function(r){
            return r.text().then(function(txt){
                var data = null;
                try { data = JSON.parse(txt); } catch (e) {}
                return { ok: r.ok, status: r.status, data: data, text: txt };
            });
        })
        .then(function(res) {
            function stop(msg) {
                alert(msg);
                btn.prop('disabled', false).html('<i class="fa fa-save me-1"></i>Save &amp; Print');
            }
            if (res.data && res.data.error) { stop('Could not save: ' + res.data.error); return; }
            if (!res.ok || !res.data) {
                // Say which answer came back, so the next person to see this
                // has somewhere to start.
                var hint = res.status === 403 ? 'The server refused the request.'
                         : res.status === 0   ? 'The server could not be reached.'
                         : 'The server answered ' + res.status + ' and not in the expected format.';
                stop('Could not save the stock take. ' + hint
                     + '\n\nReload the page and sign in again if it keeps happening.');
                return;
            }
            _savedId = res.data.id;
            window.open(printUrl + '?id=' + res.data.id, '_blank');
            btn.prop('disabled', false).html('<i class="fa fa-print me-1"></i>Print Again');
        })
        .catch(function(err) {
            alert('Could not reach the server to save the stock take.\n\n'
                  + (err && err.message ? err.message : 'Check the connection and try again.'));
            btn.prop('disabled', false).html('<i class="fa fa-save me-1"></i>Save &amp; Print');
        });
    }

    resetSaveBtn();

    // ── Export to Excel ──────────────────────────────────────────────────────
    $(document).on('click', '#exportExcelBtn', function () {
        var base = <?= json_encode(BASE_URL . '/modules/cars/api/export_excel.php') ?>;
        var make = $('#filterMake').val() || <?= json_encode($view === 'grid' ? $fMake : '') ?>;
        var loc  = $('#filterLocation').val() || <?= json_encode($view === 'grid' && $fLoc ? (string)$fLoc : '') ?>;
        var year = $('#filterYear').val() || <?= json_encode($view === 'grid' && $fYear ? (string)$fYear : '') ?>;
        var url = base, sep = '?';
        if (make) { url += sep + 'filter_make=' + encodeURIComponent(make); sep = '&'; }
        if (year) { url += sep + 'filter_year=' + encodeURIComponent(year); sep = '&'; }
        if (loc)  { url += sep + 'filter_location=' + encodeURIComponent(loc); }
        window.location.href = url;
    });
}());
</script>

<?php if ($view === 'grid'): ?>
<script>
/* The cards: favourites, and comparing up to four cars side by side. */
(function () {
    var root = document.getElementById('vc');
    if (!root) return;
    var FAV_URL = <?= json_encode(BASE_URL . '/modules/cars/api/favourite.php') ?>;
    var FAV_ONLY = <?= $favOnly ? 'true' : 'false' ?>;
    var KEY = 'msc_compare_cars', MAX = 4;

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function toast(m, t) { if (window.showToast) window.showToast(esc(m), t || 'info'); else alert(m); }

    /* A box changed is a search */
    var filters = document.getElementById('vcFilters');
    if (filters) filters.querySelectorAll('[data-autosubmit]').forEach(function (s) {
        s.addEventListener('change', function () { filters.submit(); });
    });

    /* ── Favourites ─────────────────────────────────────────────────── */
    root.addEventListener('click', function (e) {
        var b = e.target.closest('[data-fav]');
        if (!b) return;
        e.preventDefault();
        if (b.classList.contains('busy')) return;
        b.classList.add('busy');
        var fd = new FormData();
        fd.append('car_id', b.getAttribute('data-fav'));
        fetch(FAV_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server sent an answer this page could not read.' }; }); })
            .then(function (d) {
                if (!d || !d.ok) { toast((d && d.error) || 'The favourite could not be saved.', 'danger'); return; }
                var on = !!d.favourite;
                b.classList.toggle('on', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
                b.title = on ? 'In your favourites: click to remove' : 'Add to your favourites';
                b.querySelector('i').className = (on ? 'fa-solid' : 'fa-regular') + ' fa-heart';
                if (!on && FAV_ONLY) {
                    var card = b.closest('.vc-card');
                    if (card) { card.style.transition = 'opacity .3s, transform .3s'; card.style.opacity = '0'; card.style.transform = 'scale(.96)';
                                setTimeout(function () { card.remove(); }, 320); }
                }
            })
            .catch(function () { toast('No connection: the favourite was not saved.', 'danger'); })
            .then(function () { b.classList.remove('busy'); });
    });

    /* ── Compare ────────────────────────────────────────────────────── */
    function load() { try { return JSON.parse(localStorage.getItem(KEY) || '[]') || []; } catch (e) { return []; } }
    function save(list) { try { localStorage.setItem(KEY, JSON.stringify(list)); } catch (e) {} }
    var picked = load();

    function paint() {
        var ids = picked.map(function (c) { return String(c.id); });
        root.querySelectorAll('[data-cmp]').forEach(function (b) {
            var on = ids.indexOf(b.getAttribute('data-cmp')) !== -1;
            b.classList.toggle('on', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
            b.querySelector('span').textContent = on ? 'Comparing' : 'Compare';
            b.querySelector('i').className = 'fa ' + (on ? 'fa-check' : 'fa-table-columns');
            var card = b.closest('.vc-card');
            if (card) card.classList.toggle('is-cmp', on);
        });
        var tray = document.getElementById('vcTray');
        if (!tray) return;
        document.getElementById('vcTrayN').textContent = picked.length;
        var slots = '';
        for (var i = 0; i < MAX; i++) {
            var c = picked[i];
            slots += c
                ? '<div class="vc-slot filled" title="' + esc(c.name) + '" style="background-image:' + (c.img ? "url('" + esc(c.img) + "')" : 'none') + '">'
                  + '<button type="button" data-unpick="' + esc(c.id) + '" aria-label="Remove ' + esc(c.name) + '"><i class="fa fa-xmark"></i></button></div>'
                : '<div class="vc-slot"></div>';
        }
        document.getElementById('vcSlots').innerHTML = slots;
        document.getElementById('vcCompareGo').disabled = picked.length < 2;
        tray.classList.toggle('show', picked.length > 0);
        document.body.classList.toggle('vc-tray-on', picked.length > 0);
    }

    root.addEventListener('click', function (e) {
        var b = e.target.closest('[data-cmp]');
        if (!b) return;
        e.preventDefault();
        var card = b.closest('.vc-card');
        var data; try { data = JSON.parse(card.getAttribute('data-car')); } catch (err) { return; }
        var at = picked.findIndex(function (c) { return String(c.id) === String(data.id); });
        if (at !== -1) picked.splice(at, 1);
        else if (picked.length >= MAX) { toast('Compare takes up to four cars. Remove one first.', 'warning'); return; }
        else picked.push(data);
        save(picked); paint();
    });
    document.addEventListener('click', function (e) {
        var u = e.target.closest('[data-unpick]');
        if (u) {
            picked = picked.filter(function (c) { return String(c.id) !== u.getAttribute('data-unpick'); });
            save(picked); paint();
        }
    });
    var clearBtn = document.getElementById('vcCompareClear');
    if (clearBtn) clearBtn.addEventListener('click', function () { picked = []; save(picked); paint(); });

    var go = document.getElementById('vcCompareGo');
    if (go) go.addEventListener('click', function () {
        if (picked.length < 2 || !window.bootstrap) return;
        var rows = [
            ['Price', 'priceText', 'price', 'min'], ['Year', 'year', 'year', 'max'], ['Mileage', 'kmText', 'km', 'min'],
            ['Gearbox', 'trans'], ['Engine', 'engine'], ['Fuel', 'fuel'], ['Body', 'body'], ['Colour', 'color'],
            ['Plate', 'plate'], ['Showroom', 'where'], ['Status', 'state']
        ];
        var html = '<div class="k hd"></div>';
        picked.forEach(function (c) {
            html += '<div class="hd"><div class="ph" style="background-image:' + (c.img ? "url('" + esc(c.img) + "')" : 'none') + '">'
                  + (c.img ? '' : '<i class="fa fa-car-side"></i>') + '</div>'
                  + '<b>' + esc(c.name) + '</b><a href="' + esc(c.url) + '">Open the car <i class="fa fa-arrow-right"></i></a></div>';
        });
        rows.forEach(function (r) {
            var best = null;
            if (r[2]) {
                var vals = picked.map(function (c) { return c[r[2]]; }).filter(function (v) { return v !== null && v !== undefined && v !== ''; });
                if (vals.length > 1) best = r[3] === 'min' ? Math.min.apply(null, vals) : Math.max.apply(null, vals);
            }
            html += '<div class="k">' + esc(r[0]) + '</div>';
            picked.forEach(function (c) {
                var isBest = best !== null && c[r[2]] === best;
                html += '<div' + (isBest ? ' class="best"' : '') + '>' + esc(c[r[1]] == null ? '—' : c[r[1]]) + '</div>';
            });
        });
        var grid = document.getElementById('vcCmpBody');
        grid.style.setProperty('--n', picked.length);
        grid.innerHTML = html;
        window.bootstrap.Modal.getOrCreateInstance(document.getElementById('vcCmpModal')).show();
    });

    paint();
}());
</script>
<?php endif; ?>
<?php $extraModal = ob_get_clean(); ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
