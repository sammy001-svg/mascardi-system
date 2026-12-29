<?php
/**
 * Inventory Ageing: how long every unsold car has stood in stock, what that
 * stock is worth, and what to do about the oldest.
 *
 * A report of its own, in the Inventory portal (Reports › Stock Ageing): no
 * period, because ageing is the state of the stock now.
 *
 *   · the headline figures: cars in stock, their value, the capital tied up in
 *     them (to those who may see costs), their average age, and how many have
 *     stood more than 90 days;
 *   · the age profile, band by band, each band opening the cars in it;
 *   · the stock against the rate of sale: how long the last 90 days' sales took,
 *     how many months the stock would last, and the longest-standing cars;
 *   · the stock by showroom and by make;
 *   · twelve months of cars added against cars sold;
 *   · every car, oldest first, with the action its age calls for.
 *
 * Downloadable as a document on the company letterhead, or as a spreadsheet
 * (inventory_aging_print.php). Data from _aging.php.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_aging.php';
requireLogin();
if (!canAccess('reports')) {
    setFlash('error', 'Reports are not open to your account.');
    redirect(BASE_URL . '/index.php');
}

$db = getDB();
$f  = agFilters($_GET);
$R  = agReport($db, $f);
$K  = $R['kpi'];
$B  = agBands();
$seeCost = $R['seeCost'];
$qs      = agQuery($f);
$docUrl  = 'inventory_aging_print.php' . ($qs !== '' ? '?' . $qs : '');
$csvUrl  = 'inventory_aging_print.php?' . agQuery($f, ['format' => 'csv']);
$filtered = $f['q'] !== '' || (!$f['locked'] && $f['loc']) || $f['make'] !== '' || $f['status'] !== '' || $f['band'] !== '';
// array_column gives a plain list. The bands are keyed by name (fresh,
// healthy...), and spreading a keyed array passes named arguments, which
// max() refuses with a fatal error.
$bandMax  = max(1, ...array_column($R['bands'], 'n'));
$num      = static fn($v, int $d = 0): string => $v === null ? '—' : number_format((float)$v, $d);
$carName  = static fn(array $c): string => trim(($c['year'] ? $c['year'] . ' ' : '') . $c['make'] . ' ' . $c['model']);

$extraJs = '<script src="' . BASE_URL . '/assets/vendor/chartjs/chart.umd.min.js"></script>
<script>
(function () {
    var el = document.getElementById("agFlow");
    if (!el || !window.Chart) return;
    var dark = document.documentElement.getAttribute("data-theme") === "dark";
    Chart.defaults.font.family = "Inter, system-ui, sans-serif";
    Chart.defaults.color = dark ? "#9fb0c8" : "#475569";
    var F = ' . json_encode($R['flow']) . ';
    new Chart(el, {
        type: "bar",
        data: { labels: F.map(function (m) { return m.label; }), datasets: [
            { label: "Added to stock", data: F.map(function (m) { return m.added; }), backgroundColor: dark ? "rgba(96,165,250,.75)" : "rgba(37,99,235,.82)", borderRadius: 6, maxBarThickness: 26 },
            { label: "Sold", data: F.map(function (m) { return m.sold; }), backgroundColor: dark ? "rgba(47,199,156,.75)" : "rgba(18,163,127,.8)", borderRadius: 6, maxBarThickness: 26 }
        ] },
        options: { responsive: true, maintainAspectRatio: false, interaction: { mode: "index", intersect: false },
            plugins: { legend: { display: false } },
            scales: { x: { grid: { display: false } },
                      y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: dark ? "rgba(255,255,255,.06)" : "rgba(15,23,42,.07)" } } } }
    });
}());
</script>';

$pageTitle  = 'Inventory Ageing Report';
$pageStyles = ['leads.css', 'crm_analytics.css', 'inv_aging.css'];
include __DIR__ . '/../../includes/header.php';
?>
<div class="ld ca ag">

<header class="ld-head">
    <div class="ld-title">
        <span class="ld-title-ico"><i class="fa fa-hourglass-half" aria-hidden="true"></i></span>
        <div>
            <h1>Inventory Ageing <span class="ag-snap"><i class="fa fa-camera" aria-hidden="true"></i>As at <?= e(date('j M Y, H:i', strtotime($R['now']))) ?></span></h1>
            <p>How long every unsold car has stood in stock, what it is worth, and what to do about the oldest.</p>
        </div>
    </div>
    <div class="ld-actions">
        <a href="<?= BASE_URL ?>/modules/reports/stock_rotation.php" class="ld-btn"><i class="fa fa-rotate"></i>Stock Rotation</a>
        <a href="<?= BASE_URL ?>/modules/reports/stock_intake.php" class="ld-btn"><i class="fa fa-cart-shopping"></i>Cars Bought</a>
        <a href="<?= e($csvUrl) ?>" class="ld-btn"><i class="fa fa-file-excel"></i>Spreadsheet</a>
        <a href="<?= e($docUrl) ?>" target="_blank" class="ld-btn primary"><i class="fa fa-file-pdf"></i>Download report</a>
    </div>
</header>

<form method="GET" class="ag-bar" role="search">
    <div class="ag-search">
        <i class="fa fa-magnifying-glass" aria-hidden="true"></i>
        <input type="search" name="q" class="form-control" value="<?= e($f['q']) ?>" placeholder="Search make, model, plate, chassis, colour, MSC number…" aria-label="Search">
    </div>
    <?php if (!$f['locked'] && $R['locations']): ?>
    <select name="loc" class="form-select" aria-label="Showroom" onchange="this.form.submit()">
        <option value="">All showrooms</option>
        <?php foreach ($R['locations'] as $l): ?>
        <option value="<?= (int)$l['id'] ?>" <?= $f['loc'] === (int)$l['id'] ? 'selected' : '' ?>><?= e($l['name']) ?></option>
        <?php endforeach; ?>
    </select>
    <?php endif; ?>
    <select name="make" class="form-select" aria-label="Make" onchange="this.form.submit()">
        <option value="">All makes</option>
        <?php foreach ($R['makes'] as $mk): ?>
        <option value="<?= e($mk) ?>" <?= $f['make'] === $mk ? 'selected' : '' ?>><?= e($mk) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="status" class="form-select" aria-label="Stock" onchange="this.form.submit()">
        <?php foreach (agStatusGroups() as $k => $lbl): ?>
        <option value="<?= e($k) ?>" <?= $f['status'] === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="band" class="form-select" aria-label="Age" onchange="this.form.submit()">
        <option value="">Every age</option>
        <?php foreach ($B as $k => $b): ?>
        <option value="<?= e($k) ?>" <?= $f['band'] === $k ? 'selected' : '' ?>><?= e($b[0] . ' · ' . $b[3]) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="ld-btn primary"><i class="fa fa-filter"></i>Apply</button>
    <?php if ($filtered): ?><a href="inventory_aging.php" class="ld-btn"><i class="fa fa-rotate-left"></i>Clear</a><?php endif; ?>
</form>

<section class="ld-stats" aria-label="Summary">
    <div class="ld-stat t-wine"><span class="ic"><i class="fa fa-car-side"></i></span>
        <div><b><?= number_format($K['n']) ?></b><span><?= $K['inTransit'] || $K['reserved'] ? number_format($K['inTransit']) . ' in transit · ' . number_format($K['reserved']) . ' reserved' : 'cars in stock' ?></span></div></div>
    <div class="ld-stat t-sapphire"><span class="ic"><i class="fa fa-tags"></i></span>
        <div><b><?= e(agMoney($K['value'])) ?></b><span>stock value, at offer or asking price</span></div></div>
    <?php if ($seeCost): ?>
    <div class="ld-stat t-gold" title="The landed cost recorded against each car"><span class="ic"><i class="fa fa-sack-dollar"></i></span>
        <div><b><?= $K['costN'] ? e(agMoney($K['cost'])) : '—' ?></b><span>capital tied up · <?= number_format($K['costN']) ?> of <?= number_format($K['n']) ?> costed</span></div></div>
    <?php else: ?>
    <div class="ld-stat t-gold"><span class="ic"><i class="fa fa-scale-balanced"></i></span>
        <div><b><?= $K['priced'] ? e(agMoney($K['value'] / $K['priced'])) : '—' ?></b><span>average price</span></div></div>
    <?php endif; ?>
    <div class="ld-stat t-emerald"><span class="ic"><i class="fa fa-calendar-days"></i></span>
        <div><b><?= $num($K['avg']) ?> <small class="text-muted fw-semibold">days</small></b><span>average age · median <?= $num($K['median']) ?></span></div></div>
    <div class="ld-stat <?= $K['over90'] ? 't-coral' : 't-emerald' ?>"><span class="ic"><i class="fa fa-triangle-exclamation"></i></span>
        <div><b><?= number_format($K['over90']) ?></b><span>over 90 days<?= $K['n'] ? ' · ' . number_format($K['over90'] / $K['n'] * 100) . '% · ' . e(agMoney($K['over90Value'])) : '' ?></span></div></div>
</section>

<?php if (!$K['n']): ?>
<div class="ld-empty">
    <span class="ld-empty-ico"><i class="fa fa-box-open"></i></span>
    <h3><?= $filtered ? 'No car matches' : 'No unsold cars in stock' ?></h3>
    <p><?= $filtered ? 'Try another search, or clear the filters to see all the stock.' : 'Cars added to Mascardi Inventory appear here until they are sold.' ?></p>
    <?php if ($filtered): ?><div class="ld-actions justify-content-center"><a href="inventory_aging.php" class="ld-btn"><i class="fa fa-rotate-left"></i>Clear the filters</a></div><?php endif; ?>
</div>
<?php else: ?>

<p class="mb-3" style="font-size:13.5px;color:var(--text-2);max-width:980px"><?= e(agStory($R)) ?></p>

<div class="ca-row a">
    <!-- The age profile -->
    <section class="ca-panel" style="--t-rgb:37,99,235">
        <div class="ca-panel-h">
            <h2><span class="ic"><i class="fa fa-layer-group"></i></span>Age profile</h2>
            <span class="aside">click a band to list its cars</span>
        </div>
        <div class="ca-panel-b">
            <div class="ag-stack" role="img" aria-label="The stock by age band">
                <?php foreach ($B as $k => $b): if (!$R['bands'][$k]['n']) continue; ?>
                <i style="--c:<?= $b[4] ?>;width:<?= round($R['bands'][$k]['n'] / $K['n'] * 100, 2) ?>%" title="<?= e($b[0] . ': ' . $R['bands'][$k]['n']) ?>"></i>
                <?php endforeach; ?>
            </div>
            <div class="ag-profile">
                <?php foreach ($B as $k => $b): $x = $R['bands'][$k]; ?>
                <a class="ag-prow<?= $f['band'] === $k ? ' on' : '' ?>" style="--c:<?= $b[4] ?>"
                   href="inventory_aging.php?<?= e(agQuery($f, ['band' => $f['band'] === $k ? '' : $k])) ?>#register">
                    <span class="ag-chip"><?= e($b[0]) ?></span>
                    <span class="track"><i style="width:<?= round($x['n'] / $bandMax * 100, 1) ?>%"></i></span>
                    <b><?= number_format($x['n']) ?></b>
                    <em><?= $K['n'] ? number_format($x['n'] / $K['n'] * 100) : 0 ?>%</em>
                    <span class="v"><?= e(agMoney($x['value'])) ?></span>
                </a>
                <?php endforeach; ?>
            </div>
            <div class="ag-key">
                <?php foreach ($B as $b): ?><span style="--c:<?= $b[4] ?>"><i></i><b><?= e($b[3]) ?></b> <?= e($b[5]) ?></span><?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- Against the rate of sale -->
    <section class="ca-panel" style="--t-rgb:18,163,127">
        <div class="ca-panel-h">
            <h2><span class="ic"><i class="fa fa-gauge-high"></i></span>Against the rate of sale</h2>
            <span class="aside">last 90 days</span>
        </div>
        <div class="ca-panel-b">
            <div class="ag-bench">
                <div><b><?= $R['sellDays'] !== null ? number_format($R['sellDays']) : '—' ?></b><span>days a sold car took to sell</span></div>
                <div class="<?= $R['sellDays'] !== null && $K['avg'] > $R['sellDays'] ? 'bad' : '' ?>"><b><?= $num($K['avg']) ?></b><span>days the stock has stood, on average</span></div>
                <div><b><?= number_format($R['sold90']) ?></b><span>sold · <?= number_format($R['perMonth'], 1) ?> a month</span></div>
                <div class="<?= $R['monthsCover'] !== null && $R['monthsCover'] > 6 ? 'bad' : '' ?>"><b><?= $R['monthsCover'] !== null ? number_format($R['monthsCover'], 1) : '—' ?></b><span>months of stock at that rate</span></div>
            </div>
            <h3 class="mt-3 mb-0" style="font-size:12px;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:var(--text-3)">Longest in stock</h3>
            <ul class="ag-oldest">
                <?php foreach ($R['oldest5'] as $c): $bb = $B[$c['band']]; ?>
                <li>
                    <span class="ag-days" style="--c:<?= $bb[4] ?>"><?= number_format($c['days']) ?></span>
                    <a href="<?= BASE_URL ?>/modules/cars/view.php?id=<?= (int)$c['id'] ?>"><?= e($carName($c)) ?></a>
                    <small><?= e($c['location_name'] ?: '—') ?></small>
                </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </section>
</div>

<div class="ca-row b">
    <!-- By showroom -->
    <section class="ca-panel" style="--t-rgb:43,143,214">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-location-dot"></i></span>By showroom</h2></div>
        <div class="ca-panel-b">
            <div class="table-responsive">
            <table class="ag-table">
                <thead><tr><th>Showroom</th><th class="r">Cars</th><th class="r">Avg age</th><th>Ages</th><th class="r">Over 90</th><th class="r">Value</th></tr></thead>
                <tbody>
                <?php foreach ($R['byLoc'] as $l): ?>
                    <tr>
                        <td><b><?= e($l['name']) ?></b></td>
                        <td class="r"><?= number_format($l['n']) ?></td>
                        <td class="r"><?= $num($l['avg']) ?> <small class="d-inline">d</small></td>
                        <td><div class="ag-stack sm"><?php foreach ($B as $k => $b): if (!$l['bands'][$k]) continue; ?><i style="--c:<?= $b[4] ?>;width:<?= round($l['bands'][$k] / $l['n'] * 100, 2) ?>%" title="<?= e($b[0] . ': ' . $l['bands'][$k]) ?>"></i><?php endforeach; ?></div></td>
                        <td class="r"><?= $l['over90'] ? '<b style="color:#dc2626">' . number_format($l['over90']) . '</b>' : '0' ?></td>
                        <td class="r"><?= e(agMoney($l['value'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
    </section>

    <!-- By make -->
    <section class="ca-panel" style="--t-rgb:124,77,219">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-car"></i></span>By make</h2>
            <span class="aside"><?= count($R['byMake']) > 10 ? 'the 10 largest of ' . count($R['byMake']) : count($R['byMake']) . ' make' . (count($R['byMake']) === 1 ? '' : 's') ?></span></div>
        <div class="ca-panel-b">
            <div class="table-responsive">
            <table class="ag-table">
                <thead><tr><th>Make</th><th class="r">Cars</th><th class="r">Avg age</th><th class="r">Oldest</th><th class="r">Over 90</th><th class="r">Value</th></tr></thead>
                <tbody>
                <?php foreach (array_slice($R['byMake'], 0, 10) as $m): ?>
                    <tr>
                        <td><a class="v" href="inventory_aging.php?<?= e(agQuery($f, ['make' => $m['name']])) ?>"><?= e($m['name']) ?></a></td>
                        <td class="r"><?= number_format($m['n']) ?></td>
                        <td class="r"><?= $num($m['avg']) ?> <small class="d-inline">d</small></td>
                        <td class="r"><span class="ag-days" style="--c:<?= $B[agBandOf($m['oldest'])][4] ?>"><?= number_format($m['oldest']) ?></span></td>
                        <td class="r"><?= $m['over90'] ? '<b style="color:#dc2626">' . number_format($m['over90']) . '</b>' : '0' ?></td>
                        <td class="r"><?= e(agMoney($m['value'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
    </section>
</div>

<!-- Twelve months of stock in and out -->
<section class="ca-panel full" style="--t-rgb:37,99,235">
    <div class="ca-panel-h">
        <h2><span class="ic"><i class="fa fa-chart-column"></i></span>Cars added and cars sold</h2>
        <span class="aside">the last 12 months<?= $R['locName'] !== '' ? ', ' . e($R['locName']) : '' ?></span>
    </div>
    <div class="ca-panel-b">
        <div class="ca-key"><span><i style="background:var(--brand)"></i>Added to stock</span><span><i style="background:#12a37f"></i>Sold</span></div>
        <div class="ag-plot"><canvas id="agFlow" role="img" aria-label="Cars added to stock and cars sold, month by month"></canvas></div>
    </div>
</section>

<!-- Every car -->
<section class="ca-panel full" id="register" style="--t-rgb:220,38,38">
    <div class="ca-panel-h">
        <h2><span class="ic"><i class="fa fa-list-ol"></i></span>Every car, oldest first</h2>
        <span class="aside"><?= number_format(count($R['rows'])) ?> car<?= count($R['rows']) === 1 ? '' : 's' ?><?= $f['band'] !== '' ? ' · ' . e($B[$f['band']][0]) : '' ?> · red is over 90 days</span>
    </div>
    <div class="ca-panel-b ag-table-wrap">
        <?php if (!$R['rows']): ?>
        <div class="ca-none">No car in this band.</div>
        <?php else: ?>
        <div class="table-responsive">
        <table class="ag-table datatable">
            <thead><tr>
                <th>Vehicle</th><th>Plate · chassis</th><th>Showroom</th><th>Status</th><th>Added</th>
                <th class="r">Days</th><th>Age</th><th class="r">Price</th><?php if ($seeCost): ?><th class="r">Landed cost</th><?php endif; ?><th>Action</th>
            </tr></thead>
            <tbody>
            <?php foreach ($R['rows'] as $c): $bb = $B[$c['band']]; ?>
                <tr class="<?= $c['days'] > 90 ? 'is-red' : '' ?>">
                    <td><a class="v" href="<?= BASE_URL ?>/modules/cars/view.php?id=<?= (int)$c['id'] ?>"><?= e($carName($c)) ?></a>
                        <small><?= e(implode(' · ', array_filter([(string)($c['product_id'] ?? ''), (string)($c['color'] ?? '')]))) ?: '&nbsp;' ?></small></td>
                    <td><?php if ($c['registration_number']): ?><span class="ag-plate"><?= e(strtoupper($c['registration_number'])) ?></span><?php endif; ?>
                        <small><?= e($c['chassis_number'] ?: '—') ?></small></td>
                    <td><?= e($c['location_name'] ?: '—') ?></td>
                    <td><?= statusBadge((string)($c['status'] ?: 'arrived')) ?></td>
                    <td data-order="<?= e($c['created_at']) ?>"><?= e(date('j M Y', strtotime($c['created_at']))) ?></td>
                    <td class="r" data-order="<?= (int)$c['days'] ?>"><span class="ag-days" style="--c:<?= $bb[4] ?>"><?= number_format($c['days']) ?></span></td>
                    <td><span class="ag-chip" style="--c:<?= $bb[4] ?>"><?= e($bb[3]) ?></span></td>
                    <td class="r" data-order="<?= (float)($c['price'] ?? 0) ?>"><?= $c['price'] ? e(money((float)$c['price'])) : '<span class="text-muted">—</span>' ?></td>
                    <?php if ($seeCost): ?>
                    <td class="r" data-order="<?= (float)($c['cost'] ?? 0) ?>"><?= $c['cost'] ? e(money((float)$c['cost'])) : '<span class="text-muted">Not costed</span>' ?></td>
                    <?php endif; ?>
                    <td class="ag-act"><?= e($bb[5]) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>
</section>

<?php endif; ?>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
