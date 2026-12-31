<?php
/**
 * Parts Inventory: the parts on the shelf.
 *
 * Reached from the workshop portal (Parts Inventory, under LPOs) and from the
 * Inventory portal. A banner with what the shelf holds and how healthy it is,
 * then the parts themselves, as a list or as cards, filtered by state,
 * category, brand and make, sorted, a page at a time, and downloadable.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_parts.php';
requireLogin();
canAccess('inventory') || die('Access denied.');
$pageTitle  = 'Parts Inventory';
$pageStyles = ['parts_inventory.css'];
$db = getDB();
piEnsureColumns($db);
// Mechanics see no prices. Asked of the role itself: hasRole('mechanic') is
// true for an administrator too, which used to hide the prices from them.
$showPrices = authRole() !== 'mechanic';
$mayWrite   = canWrite('inventory');
$mayAdjust  = piCanAdjust();
$mayDelete  = piCanDelete();

// ── What is being asked for ────────────────────────────────────────────────
$search   = trim((string)($_GET['q'] ?? ''));
$category = trim((string)($_GET['category'] ?? ''));
$brand    = trim((string)($_GET['brand'] ?? ''));
$make     = trim((string)($_GET['make'] ?? ''));
$filter   = (string)($_GET['filter'] ?? '');
if (!in_array($filter, ['in_stock', 'low_stock', 'out_of_stock'], true)) $filter = '';

$sorts = ['new' => 'Newest first', 'name' => 'Name A–Z', 'stock' => 'Needs ordering first'];
if ($showPrices) $sorts['value'] = 'Highest stock value';
$sort = (string)($_GET['sort'] ?? 'new');
if (!isset($sorts[$sort])) $sort = 'new';

// List or cards, remembered for the next visit.
if (isset($_GET['view']) && in_array($_GET['view'], ['list', 'cards'], true)) {
    $_SESSION['pi_view'] = $_GET['view'];
}
$view = $_SESSION['pi_view'] ?? 'list';
if (!in_array($view, ['list', 'cards'], true)) $view = 'list';

// ── The filters, without the state (so the state chips can count) ────────────
$where  = [];
$params = [];
if ($search !== '') {
    $where[] = '(i.part_name LIKE ? OR i.part_number LIKE ? OR i.category LIKE ? OR i.brand LIKE ?
                 OR i.make LIKE ? OR i.model LIKE ? OR i.code LIKE ? OR s.name LIKE ?)';
    $params  = array_merge($params, array_fill(0, 8, '%' . $search . '%'));
}
if ($category === '__none')  { $where[] = "(i.category IS NULL OR i.category = '')"; }
elseif ($category !== '')    { $where[] = 'i.category = ?'; $params[] = $category; }
if ($brand !== '')           { $where[] = 'i.brand = ?';    $params[] = $brand; }
if ($make !== '')            { $where[] = 'i.make = ?';     $params[] = $make; }

$from = ' FROM inventory i LEFT JOIN suppliers s ON s.id = i.supplier_id';
$base = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$stateSql = [
    'in_stock'     => 'i.quantity > i.reorder_level AND i.quantity > 0',
    'low_stock'    => 'i.quantity <= i.reorder_level AND i.quantity > 0',
    'out_of_stock' => 'i.quantity <= 0',
];
$full = $base;
if ($filter !== '') $full .= ($full ? ' AND ' : ' WHERE ') . $stateSql[$filter];

$orderBy = [
    'new'   => 'i.created_at DESC, i.id DESC',
    'name'  => 'i.part_name ASC, i.id ASC',
    // Out of stock, then running low, then the rest; within each, furthest
    // below its reorder level first.
    'stock' => '(CASE WHEN i.quantity <= 0 THEN 0 WHEN i.quantity <= i.reorder_level THEN 1 ELSE 2 END) ASC,
                (i.quantity - i.reorder_level) ASC, i.part_name ASC',
    'value' => '(CASE WHEN i.quantity > 0 THEN i.quantity ELSE 0 END * i.unit_price) DESC, i.part_name ASC',
][$sort];

// ── A download of exactly what is on screen, every page of it ────────────────
if (($_GET['export'] ?? '') === 'csv') {
    $st = $db->prepare('SELECT i.*, s.name AS supplier_name' . $from . $full . ' ORDER BY ' . $orderBy);
    $st->execute($params);
    $cell = static function ($v): string {
        $v = (string)$v;
        // A spreadsheet runs a cell that starts like a formula; this one is text.
        return ($v !== '' && strpbrk($v[0], '=+-@') !== false) ? "'" . $v : $v;
    };
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="parts-inventory-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $head = ['Part No.', 'Part Name', 'Category', 'Brand', 'Make', 'Model', 'Code', 'Quantity', 'Unit',
             'Reorder At', 'Reorder Qty', 'Status'];
    if ($showPrices) array_push($head, 'Buying Price', 'Selling Price', 'Stock Value (cost)');
    $head[] = 'Supplier';
    fputcsv($out, $head);
    while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
        $qty = (float)$r['quantity'];
        $row = [$r['part_number'], $r['part_name'], $r['category'], $r['brand'], $r['make'], $r['model'], $r['code'],
                piQty($qty), $r['unit'], piQty($r['reorder_level']), piQty($r['reorder_qty'] ?? 0),
                piState($qty, (float)$r['reorder_level'])[1]];
        if ($showPrices) array_push($row, $r['unit_price'], $r['selling_price'], round(max(0, $qty) * (float)$r['unit_price'], 2));
        $row[] = $r['supplier_name'];
        fputcsv($out, array_map($cell, $row));
    }
    fclose($out);
    exit;
}

// ── The page of parts ────────────────────────────────────────────────────────
$st = $db->prepare('SELECT COUNT(*)' . $from . $full);
$st->execute($params);
$total   = (int)$st->fetchColumn();
$perPage = 40;
$pages   = max(1, (int)ceil($total / $perPage));
$page    = min($pages, max(1, (int)($_GET['page'] ?? 1)));

$st = $db->prepare('SELECT i.*, s.name AS supplier_name' . $from . $full
                 . ' ORDER BY ' . $orderBy . ' LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage));
$st->execute($params);
$items = $st->fetchAll();

// When each part on this page last moved in or out, in one query.
$moved = [];
if ($items) {
    $ids = array_map(static fn($r) => (int)$r['id'], $items);
    try {
        $mv = $db->query('SELECT inventory_id, MAX(created_at) FROM inventory_transactions
                           WHERE inventory_id IN (' . implode(',', $ids) . ') GROUP BY inventory_id');
        foreach ($mv->fetchAll(PDO::FETCH_NUM) as [$iid, $at]) $moved[(int)$iid] = $at;
    } catch (\Throwable $e) { $moved = []; }
}

// The state chips, counted within the other filters.
// The column names are n_*: OUT is a reserved word in MySQL, and a column
// labelled plain "out" makes the live database refuse the whole query.
$st = $db->prepare("SELECT COUNT(*) AS n_all,
        SUM(CASE WHEN i.quantity > i.reorder_level AND i.quantity > 0 THEN 1 ELSE 0 END) AS n_ok,
        SUM(CASE WHEN i.quantity <= i.reorder_level AND i.quantity > 0 THEN 1 ELSE 0 END) AS n_low,
        SUM(CASE WHEN i.quantity <= 0 THEN 1 ELSE 0 END) AS n_out" . $from . $base);
$st->execute($params);
$chip = $st->fetch() ?: [];

// The banner: the whole shelf, whatever is filtered.
$all = $db->query("SELECT COUNT(*) AS n_all,
        SUM(CASE WHEN quantity > reorder_level AND quantity > 0 THEN 1 ELSE 0 END) AS n_ok,
        SUM(CASE WHEN quantity <= reorder_level AND quantity > 0 THEN 1 ELSE 0 END) AS n_low,
        SUM(CASE WHEN quantity <= 0 THEN 1 ELSE 0 END) AS n_out,
        COALESCE(SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END), 0) AS units,
        COALESCE(SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END * unit_price), 0) AS cost,
        COALESCE(SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END * selling_price), 0) AS retail,
        COUNT(DISTINCT NULLIF(category, '')) AS cats,
        COUNT(DISTINCT supplier_id) AS sups
    FROM inventory")->fetch() ?: [];
$nAll  = (int)($all['n_all'] ?? 0);
$nOk   = (int)($all['n_ok'] ?? 0);
$nLow  = (int)($all['n_low'] ?? 0);
$nOut  = (int)($all['n_out'] ?? 0);
$cost  = (float)($all['cost'] ?? 0);
$retail = (float)($all['retail'] ?? 0);
$margin = $retail > 0 ? round(($retail - $cost) / $retail * 100) : null;

// The category rail.
$catRows = $db->query("SELECT COALESCE(category, '') AS c, COUNT(*) AS n FROM inventory
                        GROUP BY COALESCE(category, '') ORDER BY n DESC, c ASC")->fetchAll();
$brands = $db->query("SELECT DISTINCT brand FROM inventory WHERE brand IS NOT NULL AND brand <> '' ORDER BY brand")->fetchAll(PDO::FETCH_COLUMN);
$makes  = $db->query("SELECT DISTINCT make  FROM inventory WHERE make  IS NOT NULL AND make  <> '' ORDER BY make")->fetchAll(PDO::FETCH_COLUMN);

/** A link to this page with the current filters, some of them changed. */
$keep = ['q' => $search, 'category' => $category, 'brand' => $brand, 'make' => $make,
         'filter' => $filter, 'sort' => $sort === 'new' ? '' : $sort];
$link = static function (array $over = []) use ($keep): string {
    $p = array_filter(array_merge($keep, $over), static fn($v) => $v !== '' && $v !== null);
    return 'index.php' . ($p ? '?' . http_build_query($p) : '');
};
$filtered = $search !== '' || $category !== '' || $brand !== '' || $make !== '' || $filter !== '';

include __DIR__ . '/../../includes/header.php';
?>

<div class="pi">

<!-- ── The banner ─────────────────────────────────────────────────────────── -->
<section class="pi-hero">
    <div class="pi-top">
        <div class="pi-intro">
            <span class="pi-kick"><i class="fa fa-boxes-stacked" aria-hidden="true"></i> Parts Inventory</span>
            <h1 class="pi-big"><?= number_format($nAll) ?> <small><?= $nAll === 1 ? 'part' : 'parts' ?> on file</small></h1>
            <p class="pi-sub">
                <?= piQty($all['units'] ?? 0) ?> units on the shelf
                <span class="pi-dot" aria-hidden="true"></span><?= (int)($all['cats'] ?? 0) ?> categories
                <span class="pi-dot" aria-hidden="true"></span><?= (int)($all['sups'] ?? 0) ?> suppliers
            </p>
        </div>
        <div class="pi-acts">
            <a class="pi-btn" href="<?= e($link(['export' => 'csv', 'page' => null])) ?>" data-no-modal>
                <i class="fa fa-file-arrow-down" aria-hidden="true"></i> Export
            </a>
            <a class="pi-btn" href="reorder.php">
                <i class="fa fa-cart-flatbed" aria-hidden="true"></i> Reorder list
                <?php if ($nLow + $nOut > 0): ?><span class="pi-btn-n"><?= $nLow + $nOut ?></span><?php endif; ?>
            </a>
            <?php if ($mayWrite): ?>
            <a class="pi-btn pri" href="add.php"><i class="fa fa-plus" aria-hidden="true"></i> Add part</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="pi-kpis<?= $showPrices ? '' : ' no-price' ?>">
        <a class="pi-kpi good" href="<?= e($link(['filter' => 'in_stock', 'page' => null])) ?>">
            <small><i class="fa fa-circle-check" aria-hidden="true"></i> In stock</small>
            <b><?= number_format($nOk) ?></b>
            <span>above their reorder level</span>
        </a>
        <a class="pi-kpi warn" href="<?= e($link(['filter' => 'low_stock', 'page' => null])) ?>">
            <small><i class="fa fa-triangle-exclamation" aria-hidden="true"></i> Running low</small>
            <b><?= number_format($nLow) ?></b>
            <span>at or below reorder level</span>
        </a>
        <a class="pi-kpi bad" href="<?= e($link(['filter' => 'out_of_stock', 'page' => null])) ?>">
            <small><i class="fa fa-ban" aria-hidden="true"></i> Out of stock</small>
            <b><?= number_format($nOut) ?></b>
            <span>nothing left on the shelf</span>
        </a>
        <?php if ($showPrices): ?>
        <div class="pi-kpi">
            <small><i class="fa fa-coins" aria-hidden="true"></i> Stock value</small>
            <b title="<?= e(money($cost)) ?>"><?= e(piCompact($cost)) ?></b>
            <span>at buying price</span>
        </div>
        <div class="pi-kpi">
            <small><i class="fa fa-tags" aria-hidden="true"></i> Retail value</small>
            <b title="<?= e(money($retail)) ?>"><?= e(piCompact($retail)) ?></b>
            <span><?= $margin === null ? 'at selling price' : e($margin . '% margin on the shelf') ?></span>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($nAll > 0): ?>
    <div class="pi-health">
        <div class="pi-health-h"><span>Stock health</span><span><?= round($nOk / $nAll * 100) ?>% healthy</span></div>
        <div class="pi-bar" role="img" aria-label="<?= e("$nOk in stock, $nLow running low, $nOut out of stock") ?>">
            <?php foreach ([['ok', $nOk], ['low', $nLow], ['out', $nOut]] as [$k, $n]): if ($n < 1) continue; ?>
            <i class="b-<?= $k ?>" style="flex:<?= $n ?>"></i>
            <?php endforeach; ?>
        </div>
        <div class="pi-legend">
            <span><i class="b-ok"></i>In stock <b><?= number_format($nOk) ?></b></span>
            <span><i class="b-low"></i>Running low <b><?= number_format($nLow) ?></b></span>
            <span><i class="b-out"></i>Out of stock <b><?= number_format($nOut) ?></b></span>
        </div>
    </div>
    <?php endif; ?>
</section>

<!-- ── Categories ─────────────────────────────────────────────────────────── -->
<?php if ($catRows): ?>
<nav class="pi-cats" aria-label="Categories">
    <a class="pi-cat<?= $category === '' ? ' on' : '' ?>" href="<?= e($link(['category' => null, 'page' => null])) ?>">
        <i class="fa fa-layer-group" aria-hidden="true"></i> All <span class="n"><?= number_format($nAll) ?></span>
    </a>
    <?php foreach ($catRows as $c):
        $val = $c['c'] === '' ? '__none' : $c['c']; ?>
    <a class="pi-cat<?= $category === $val ? ' on' : '' ?>" href="<?= e($link(['category' => $val, 'page' => null])) ?>">
        <i class="fa <?= e(piCatIcon($c['c'])) ?>" aria-hidden="true"></i>
        <?= e($c['c'] === '' ? 'Uncategorised' : $c['c']) ?> <span class="n"><?= number_format((int)$c['n']) ?></span>
    </a>
    <?php endforeach; ?>
</nav>
<?php endif; ?>

<!-- ── The controls ───────────────────────────────────────────────────────── -->
<div class="pi-tools">
    <div class="pi-chips" role="group" aria-label="Stock state">
        <?php foreach (['' => ['All', 'n_all', ''], 'in_stock' => ['In stock', 'n_ok', 'ok'], 'low_stock' => ['Running low', 'n_low', 'low'],
                        'out_of_stock' => ['Out of stock', 'n_out', 'out']] as $fv => [$lbl, $key, $tone]): ?>
        <a class="pi-chip<?= $filter === $fv ? ' on' : '' ?><?= $tone ? ' t-' . $tone : '' ?>"
           href="<?= e($link(['filter' => $fv, 'page' => null])) ?>">
            <?= e($lbl) ?> <span class="n"><?= number_format((int)($chip[$key] ?? 0)) ?></span>
        </a>
        <?php endforeach; ?>
    </div>

    <form class="pi-find" method="get" action="index.php">
        <?php foreach (['category' => $category, 'filter' => $filter] as $hk => $hv): if ($hv === '') continue; ?>
        <input type="hidden" name="<?= $hk ?>" value="<?= e($hv) ?>">
        <?php endforeach; ?>
        <label class="pi-search">
            <i class="fa fa-magnifying-glass" aria-hidden="true"></i>
            <input type="search" name="q" class="form-control" value="<?= e($search) ?>"
                   placeholder="Name, part no., code…" aria-label="Search parts">
        </label>
        <?php if ($brands): ?>
        <select name="brand" class="form-select" aria-label="Brand" onchange="this.form.submit()">
            <option value="">All brands</option>
            <?php foreach ($brands as $bv): ?>
            <option value="<?= e($bv) ?>"<?= $brand === $bv ? ' selected' : '' ?>><?= e($bv) ?></option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <?php if ($makes): ?>
        <select name="make" class="form-select" aria-label="Make" onchange="this.form.submit()">
            <option value="">All makes</option>
            <?php foreach ($makes as $mv): ?>
            <option value="<?= e($mv) ?>"<?= $make === $mv ? ' selected' : '' ?>><?= e($mv) ?></option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <select name="sort" class="form-select" aria-label="Sort" onchange="this.form.submit()">
            <?php foreach ($sorts as $sv => $sl): ?>
            <option value="<?= $sv ?>"<?= $sort === $sv ? ' selected' : '' ?>><?= e($sl) ?></option>
            <?php endforeach; ?>
        </select>
        <div class="pi-seg" role="group" aria-label="View">
            <a href="<?= e($link(['view' => 'list'])) ?>" class="<?= $view === 'list' ? 'on' : '' ?>" title="List" aria-label="Show as a list"<?= $view === 'list' ? ' aria-current="true"' : '' ?>><i class="fa fa-list" aria-hidden="true"></i></a>
            <a href="<?= e($link(['view' => 'cards'])) ?>" class="<?= $view === 'cards' ? 'on' : '' ?>" title="Cards" aria-label="Show as cards"<?= $view === 'cards' ? ' aria-current="true"' : '' ?>><i class="fa fa-grip" aria-hidden="true"></i></a>
        </div>
        <?php if ($filtered): ?>
        <a class="pi-clear" href="index.php" title="Clear every filter"><i class="fa fa-xmark" aria-hidden="true"></i> Clear</a>
        <?php endif; ?>
    </form>
</div>

<?php
/** The buttons on one part. */
$actions = static function (array $it) use ($mayWrite, $mayAdjust, $mayDelete): void {
    $id = (int)$it['id']; ?>
    <div class="pi-do">
        <?php if ($mayWrite): ?>
        <a href="edit.php?id=<?= $id ?>" title="Edit" aria-label="Edit <?= e($it['part_name']) ?>"><i class="fa fa-pen" aria-hidden="true"></i></a>
        <?php endif; ?>
        <?php if ($mayAdjust): ?>
        <a href="adjust.php?id=<?= $id ?>" title="Stock in / out" aria-label="Stock in or out for <?= e($it['part_name']) ?>"><i class="fa fa-right-left" aria-hidden="true"></i></a>
        <?php endif; ?>
        <?php if ($mayDelete): ?>
        <form method="post" action="delete.php" onsubmit="return confirm('Delete this part? This cannot be undone.');">
            <?= csrfField() ?>
            <input type="hidden" name="id" value="<?= $id ?>">
            <button type="submit" class="del" title="Delete" aria-label="Delete <?= e($it['part_name']) ?>"><i class="fa fa-trash" aria-hidden="true"></i></button>
        </form>
        <?php endif; ?>
    </div>
<?php };
?>

<?php if (!$items): ?>
<!-- ── Nothing to show ────────────────────────────────────────────────────── -->
<div class="pi-empty">
    <span class="pi-empty-ico"><i class="fa fa-box-open" aria-hidden="true"></i></span>
    <?php if ($filtered): ?>
    <h2>No parts match</h2>
    <p>Nothing on file fits those filters. Try fewer words, or clear the filters to see every part.</p>
    <a class="pi-btn-solid" href="index.php"><i class="fa fa-xmark" aria-hidden="true"></i> Clear filters</a>
    <?php else: ?>
    <h2>The shelf is empty</h2>
    <p>Add the parts you hold, with what they cost and when to order more, and the workshop can see what is on hand.</p>
    <?php if ($mayWrite): ?><a class="pi-btn-solid" href="add.php"><i class="fa fa-plus" aria-hidden="true"></i> Add the first part</a><?php endif; ?>
    <?php endif; ?>
</div>

<?php elseif ($view === 'cards'): ?>
<!-- ── As cards ───────────────────────────────────────────────────────────── -->
<div class="pi-cards">
    <?php foreach ($items as $it):
        $qty = (float)$it['quantity']; $rl = (float)$it['reorder_level'];
        [$sk, $sl] = piState($qty, $rl);
        $fits = trim(($it['make'] ?? '') . ' ' . ($it['model'] ?? ''));
        $sell = (float)$it['selling_price']; $buy = (float)$it['unit_price'];
        $mPct = ($sell > 0 && $buy > 0) ? round(($sell - $buy) / $sell * 100) : null;
        $mTxt = $mPct === null ? '' : ' · <span class="' . ($mPct < 0 ? 'neg" title="Selling below cost' : 'pct') . '">' . $mPct . '%</span>'; ?>
    <article class="pi-card s-<?= $sk ?>">
        <div class="pi-card-top">
            <span class="pi-tile" title="<?= e($it['category'] ?: 'Uncategorised') ?>"><i class="fa <?= e(piCatIcon($it['category'])) ?>" aria-hidden="true"></i></span>
            <span class="pi-pill <?= $sk ?>"><?= e($sl) ?></span>
        </div>
        <h3 class="pi-card-name"><?= e($it['part_name']) ?></h3>
        <div class="pi-mono">
            <?= e($it['part_number'] ?: 'No part no.') ?><?php if (!empty($it['code'])): ?> · <?= e($it['code']) ?><?php endif; ?>
        </div>
        <div class="pi-card-fits">
            <i class="fa fa-car" aria-hidden="true"></i>
            <?= e($fits !== '' ? $fits : 'Any vehicle') ?><?php if (!empty($it['brand'])): ?> <span>· <?= e($it['brand']) ?></span><?php endif; ?>
        </div>
        <div class="pi-card-stock">
            <b><?= piQty($qty) ?></b><span><?= e(piUnitLabel($it['unit'], $qty)) ?></span>
            <small>Reorder at <?= piQty($rl) ?></small>
        </div>
        <div class="pi-meter" aria-hidden="true"><i style="width:<?= piFill($qty, $rl) ?>%"></i><em></em></div>
        <div class="pi-card-foot">
            <?php if ($showPrices): ?>
            <div class="pi-card-price">
                <?php if ($sell > 0): ?><b><?= e(piMoney($sell)) ?></b><?php else: ?><b class="none">Not priced</b><?php endif; ?>
                <span>Cost <?= e(piMoney($buy)) ?><?= $mTxt ?></span>
            </div>
            <?php else: ?>
            <div class="pi-card-price"><span><?= e($it['supplier_name'] ?? 'No supplier') ?></span></div>
            <?php endif; ?>
            <?php $actions($it); ?>
        </div>
        <div class="pi-card-meta">
            <span><i class="fa fa-truck" aria-hidden="true"></i> <?= e($it['supplier_name'] ?? 'No supplier') ?></span>
            <span><i class="fa fa-clock-rotate-left" aria-hidden="true"></i> <?= isset($moved[(int)$it['id']]) ? 'Moved ' . e(fmtDate($moved[(int)$it['id']], 'd M Y')) : 'No movements yet' ?></span>
        </div>
    </article>
    <?php endforeach; ?>
</div>

<?php else: ?>
<!-- ── As a list ──────────────────────────────────────────────────────────── -->
<div class="pi-list<?= $showPrices ? '' : ' no-price' ?>">
    <div class="pi-row head" aria-hidden="true">
        <span></span><span>Part</span><span>Fits</span><span>Stock</span>
        <?php if ($showPrices): ?><span>Price</span><?php endif; ?>
        <span>Supplier</span><span>State</span><span class="r">Actions</span>
    </div>
    <?php foreach ($items as $it):
        $qty = (float)$it['quantity']; $rl = (float)$it['reorder_level'];
        [$sk, $sl] = piState($qty, $rl);
        $fits = trim(($it['make'] ?? '') . ' ' . ($it['model'] ?? ''));
        $sell = (float)$it['selling_price']; $buy = (float)$it['unit_price'];
        $mPct = ($sell > 0 && $buy > 0) ? round(($sell - $buy) / $sell * 100) : null;
        $mTxt = $mPct === null ? '' : ' · <span class="' . ($mPct < 0 ? 'neg" title="Selling below cost' : 'pct') . '">' . $mPct . '%</span>'; ?>
    <div class="pi-row s-<?= $sk ?>">
        <span class="pi-tile" title="<?= e($it['category'] ?: 'Uncategorised') ?>"><i class="fa <?= e(piCatIcon($it['category'])) ?>" aria-hidden="true"></i></span>
        <div class="pi-part">
            <?php if ($mayWrite): ?>
            <a href="edit.php?id=<?= (int)$it['id'] ?>"><?= e($it['part_name']) ?></a>
            <?php else: ?>
            <b><?= e($it['part_name']) ?></b>
            <?php endif; ?>
            <span class="pi-mono"><?= e($it['part_number'] ?: 'No part no.') ?><?php if (!empty($it['code'])): ?> · <?= e($it['code']) ?><?php endif; ?></span>
        </div>
        <div class="pi-fits">
            <b><?= e($fits !== '' ? $fits : 'Any vehicle') ?></b>
            <span><?= e($it['brand'] ?: ($it['category'] ?: '—')) ?></span>
        </div>
        <div class="pi-stock">
            <small><b><?= piQty($qty) ?></b> <?= e(piUnitLabel($it['unit'], $qty)) ?><em>reorder at <?= piQty($rl) ?></em></small>
            <div class="pi-meter" aria-hidden="true"><i style="width:<?= piFill($qty, $rl) ?>%"></i><em></em></div>
        </div>
        <?php if ($showPrices): ?>
        <div class="pi-price">
            <?php if ($sell > 0): ?><b><?= e(piMoney($sell)) ?></b><?php else: ?><b class="none">Not priced</b><?php endif; ?>
            <span>Cost <?= e(piMoney($buy)) ?><?= $mTxt ?></span>
        </div>
        <?php endif; ?>
        <div class="pi-sup">
            <b><?= e($it['supplier_name'] ?? '—') ?></b>
            <span><?= isset($moved[(int)$it['id']]) ? 'Moved ' . e(fmtDate($moved[(int)$it['id']], 'd M Y')) : 'No movements yet' ?></span>
        </div>
        <span class="pi-st"><span class="pi-pill <?= $sk ?>"><?= e($sl) ?></span></span>
        <?php $actions($it); ?>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($items): ?>
<!-- ── Pages ──────────────────────────────────────────────────────────────── -->
<div class="pi-foot">
    <span>Showing <b><?= number_format(($page - 1) * $perPage + 1) ?>–<?= number_format(min($total, $page * $perPage)) ?></b>
          of <b><?= number_format($total) ?></b> <?= $total === 1 ? 'part' : 'parts' ?></span>
    <?php if ($pages > 1): ?>
    <nav class="pi-pager" aria-label="Pages">
        <a class="<?= $page <= 1 ? 'off' : '' ?>" href="<?= e($link(['page' => max(1, $page - 1)])) ?>" aria-label="Previous page"><i class="fa fa-chevron-left" aria-hidden="true"></i></a>
        <?php
        $shown = array_unique(array_filter([1, $page - 1, $page, $page + 1, $pages], static fn($p) => $p >= 1 && $p <= $pages));
        sort($shown);
        $prev = 0;
        foreach ($shown as $p):
            if ($p - $prev > 1): ?><span class="gap">…</span><?php endif; ?>
        <a class="<?= $p === $page ? 'on' : '' ?>" href="<?= e($link(['page' => $p])) ?>"<?= $p === $page ? ' aria-current="page"' : '' ?>><?= $p ?></a>
        <?php $prev = $p; endforeach; ?>
        <a class="<?= $page >= $pages ? 'off' : '' ?>" href="<?= e($link(['page' => min($pages, $page + 1)])) ?>" aria-label="Next page"><i class="fa fa-chevron-right" aria-hidden="true"></i></a>
    </nav>
    <?php endif; ?>
</div>
<?php endif; ?>

</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
