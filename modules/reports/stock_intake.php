<?php
/**
 * Cars Bought: how many cars are added to Mascardi's own stock each month.
 *
 * A report of its own, in the Inventory portal (Reports › Cars Bought). One
 * month at a time, this month by default:
 *
 *   · the headline figures: cars bought in the month, the change on the month
 *     before, the year so far, what they cost (to those who may see costs) and
 *     how many have already sold;
 *   · twelve months of cars bought, to the chosen month;
 *   · where the month's cars came from (Imports, customer orders, added
 *     directly) and what has become of them;
 *   · month by month, in figures;
 *   · every car bought in the month, in the order it was entered, with who
 *     entered it;
 *   · the month's cars by make and by showroom.
 *
 * Counted from new entries: a car is bought in the month it was entered into
 * the system. Trade-ins, sale-on-behalf cars and client cars are left out.
 * Downloadable as a document on the company letterhead, or as a spreadsheet
 * (stock_intake_print.php). Data from _intake.php.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_intake.php';
requireLogin();
if (!canAccess('reports')) {
    setFlash('error', 'Reports are not open to your account.');
    redirect(BASE_URL . '/index.php');
}

$db = getDB();
[$now, $today] = inClock($db);
$f  = inFilters($_GET, $today);
$R  = inReport($db, $f, $now);
$K  = $R['kpi'];
$S  = inSources();
$T  = inStates();
$seeCost  = $R['seeCost'];
$mon      = inMonthLabel($f['month']);
$isNow    = $f['month'] === $f['now'];
$docUrl   = 'stock_intake_print.php?' . inQuery($f);
$csvUrl   = 'stock_intake_print.php?' . inQuery($f, ['format' => 'csv']);
$filtered = (!$f['locked'] && $f['loc']) || $f['make'] !== '' || $f['source'] !== '';
$prevUrl  = 'stock_intake.php?' . inQuery($f, ['month' => inShift($f['month'], -1)]);
$nextUrl  = $isNow ? '' : 'stock_intake.php?' . inQuery($f, ['month' => inShift($f['month'], 1)]);
$trendMax = max(array_merge([1], array_column($R['trend'], 'n')));
$delta    = $K['prev'] !== null ? $K['n'] - $K['prev'] : null;
$share    = static fn(int $n): string => $K['n'] ? number_format($n / $K['n'] * 100) . '%' : '0%';

$chart = array_map(static fn($m) => [
    'l'  => $m['short'], 'n' => $m['n'], 'on' => $m['ym'] === $f['month'],
    'u'  => 'stock_intake.php?' . inQuery($f, ['month' => $m['ym']]),
], $R['trend']);

$extraJs = '<script src="' . BASE_URL . '/assets/vendor/chartjs/chart.umd.min.js"></script>
<script>
(function () {
    var el = document.getElementById("siTrend");
    if (!el || !window.Chart) return;
    var dark = document.documentElement.getAttribute("data-theme") === "dark";
    Chart.defaults.font.family = "Inter, system-ui, sans-serif";
    Chart.defaults.color = dark ? "#9fb0c8" : "#475569";
    var M = ' . json_encode($chart) . ';
    var on  = dark ? "rgba(96,165,250,.95)" : "rgba(37,99,235,.92)";
    var off = dark ? "rgba(96,165,250,.38)" : "rgba(37,99,235,.32)";
    new Chart(el, {
        type: "bar",
        data: { labels: M.map(function (m) { return m.l; }), datasets: [
            { label: "Cars bought", data: M.map(function (m) { return m.n; }),
              backgroundColor: M.map(function (m) { return m.on ? on : off; }), borderRadius: 6, maxBarThickness: 34 }
        ] },
        options: { responsive: true, maintainAspectRatio: false,
            onClick: function (e, items) { if (items.length) location.href = M[items[0].index].u; },
            onHover: function (e, items) { e.native.target.style.cursor = items.length ? "pointer" : "default"; },
            plugins: { legend: { display: false },
                       tooltip: { callbacks: { label: function (c) { return " " + c.parsed.y + " car" + (c.parsed.y === 1 ? "" : "s") + " bought"; } } } },
            scales: { x: { grid: { display: false } },
                      y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: dark ? "rgba(255,255,255,.06)" : "rgba(15,23,42,.07)" } } } }
    });
}());
</script>';

$pageTitle  = 'Cars Bought';
$pageStyles = ['leads.css', 'crm_analytics.css', 'inv_aging.css', 'stock_intake.css'];
include __DIR__ . '/../../includes/header.php';
?>
<div class="ld ca ag si">

<header class="ld-head">
    <div class="ld-title">
        <span class="ld-title-ico"><i class="fa fa-cart-shopping" aria-hidden="true"></i></span>
        <div>
            <h1>Cars Bought <span class="ag-snap"><i class="fa fa-calendar" aria-hidden="true"></i><?= e($mon) ?><?= $isNow ? ' · so far' : '' ?></span></h1>
            <p>How many cars are added to our own stock each month. Trade-ins, sale on behalf and client cars are not counted.</p>
        </div>
    </div>
    <div class="ld-actions">
        <a href="<?= BASE_URL ?>/modules/reports/inventory_aging.php" class="ld-btn"><i class="fa fa-hourglass-half"></i>Stock Ageing</a>
        <a href="<?= e($csvUrl) ?>" class="ld-btn"><i class="fa fa-file-excel"></i>Spreadsheet</a>
        <a href="<?= e($docUrl) ?>" target="_blank" class="ld-btn primary"><i class="fa fa-file-pdf"></i>Download report</a>
    </div>
</header>

<form method="GET" class="ag-bar si-bar" role="search">
    <a href="<?= e($prevUrl) ?>" class="ld-btn si-step" title="<?= e(inMonthLabel(inShift($f['month'], -1))) ?>" aria-label="The month before"><i class="fa fa-chevron-left"></i></a>
    <select name="month" class="form-select si-month" aria-label="Month" onchange="this.form.submit()">
        <?php foreach ($R['picker'] as $ym => $n): ?>
        <option value="<?= e($ym) ?>" <?= $ym === $f['month'] ? 'selected' : '' ?>><?= e(inMonthLabel($ym)) ?> — <?= number_format($n) ?> car<?= $n === 1 ? '' : 's' ?></option>
        <?php endforeach; ?>
    </select>
    <?php if ($nextUrl !== ''): ?>
    <a href="<?= e($nextUrl) ?>" class="ld-btn si-step" title="<?= e(inMonthLabel(inShift($f['month'], 1))) ?>" aria-label="The month after"><i class="fa fa-chevron-right"></i></a>
    <?php else: ?>
    <span class="ld-btn si-step off" aria-hidden="true"><i class="fa fa-chevron-right"></i></span>
    <?php endif; ?>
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
        <option value="<?= e($mk) ?>" <?= strcasecmp($f['make'], $mk) === 0 ? 'selected' : '' ?>><?= e($mk) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="source" class="form-select" aria-label="Source" onchange="this.form.submit()">
        <option value="">Every source</option>
        <?php foreach ($S as $k => $s): ?>
        <option value="<?= e($k) ?>" <?= $f['source'] === $k ? 'selected' : '' ?>><?= e($s[0]) ?></option>
        <?php endforeach; ?>
    </select>
    <?php if ($filtered): ?><a href="stock_intake.php?<?= e(http_build_query(['month' => $f['month']])) ?>" class="ld-btn"><i class="fa fa-rotate-left"></i>Clear</a><?php endif; ?>
</form>

<section class="ld-stats" aria-label="Summary">
    <div class="ld-stat t-wine"><span class="ic"><i class="fa fa-cart-shopping"></i></span>
        <div><b><?= number_format($K['n']) ?></b><span>cars bought in <?= e($mon) ?><?= $isNow ? ' so far' : '' ?></span></div></div>
    <div class="ld-stat <?= $delta === null || $delta === 0 ? 't-sapphire' : ($delta > 0 ? 't-emerald' : 't-coral') ?>"><span class="ic"><i class="fa fa-<?= $delta !== null && $delta < 0 ? 'arrow-trend-down' : 'arrow-trend-up' ?>"></i></span>
        <div><b><?= $delta === null ? '—' : ($delta > 0 ? '+' : '') . number_format($delta) ?></b><span><?= $K['prev'] !== null ? 'on ' . e($K['prevLabel']) . ' (' . number_format($K['prev']) . ')' : 'on the month before' ?></span></div></div>
    <div class="ld-stat t-sapphire"><span class="ic"><i class="fa fa-calendar-days"></i></span>
        <div><b><?= number_format($K['ytd']) ?></b><span>in <?= e($K['year']) ?> to <?= e(date('M', strtotime($f['month'] . '-01'))) ?> · <?= number_format($K['ytd'] / max(1, $K['ytdMonths']), 1) ?> a month</span></div></div>
    <?php if ($seeCost): ?>
    <div class="ld-stat t-gold" title="The landed cost recorded against each car"><span class="ic"><i class="fa fa-sack-dollar"></i></span>
        <div><b><?= $K['costN'] ? e(inMoney($K['cost'])) : '—' ?></b><span>landed cost · <?= number_format($K['costN']) ?> of <?= number_format($K['n']) ?> costed</span></div></div>
    <?php else: ?>
    <div class="ld-stat t-gold"><span class="ic"><i class="fa fa-tags"></i></span>
        <div><b><?= $K['priced'] ? e(inMoney($K['value'])) : '—' ?></b><span>asking price · <?= number_format($K['priced']) ?> of <?= number_format($K['n']) ?> priced</span></div></div>
    <?php endif; ?>
    <div class="ld-stat t-emerald"><span class="ic"><i class="fa fa-handshake"></i></span>
        <div><b><?= number_format($R['states']['sold']) ?></b><span>already sold · <?= number_format($K['n'] - $R['states']['sold']) ?> still with us</span></div></div>
</section>

<p class="mb-3" style="font-size:13.5px;color:var(--text-2);max-width:980px"><?= e(inStory($R)) ?></p>

<div class="ca-row a">
    <!-- Twelve months -->
    <section class="ca-panel" style="--t-rgb:37,99,235">
        <div class="ca-panel-h">
            <h2><span class="ic"><i class="fa fa-chart-column"></i></span>Cars bought, month by month</h2>
            <span class="aside">12 months to <?= e($mon) ?> · <?= number_format($K['t12']) ?> cars · <?= number_format($K['avg12'], 1) ?> a month · click a bar to open its month</span>
        </div>
        <div class="ca-panel-b">
            <div class="ag-plot"><canvas id="siTrend" role="img" aria-label="Cars bought into stock, month by month, for the 12 months to <?= e($mon) ?>"></canvas></div>
        </div>
    </section>

    <!-- The mix -->
    <section class="ca-panel" style="--t-rgb:18,163,127">
        <div class="ca-panel-h">
            <h2><span class="ic"><i class="fa fa-route"></i></span>Where they came from</h2>
            <span class="aside"><?= e($mon) ?></span>
        </div>
        <div class="ca-panel-b">
            <div class="si-mix">
                <?php foreach ($S as $k => $s): $on = $f['source'] === $k; ?>
                <a class="si-row<?= $on ? ' on' : '' ?>" style="--c:<?= $s[2] ?>" title="<?= e($s[3]) ?>"
                   href="stock_intake.php?<?= e(inQuery($f, ['source' => $on ? '' : $k])) ?>#register">
                    <span class="si-src"><i class="fa <?= $s[1] ?>"></i><?= e($s[0]) ?></span>
                    <span class="track"><i style="width:<?= $K['n'] ? round($K[$k] / $K['n'] * 100, 1) : 0 ?>%"></i></span>
                    <b><?= number_format($K[$k]) ?></b>
                    <em><?= $share($K[$k]) ?></em>
                </a>
                <?php endforeach; ?>
            </div>
            <h3 class="si-sub">What has become of them</h3>
            <div class="si-mix">
                <?php foreach ($T as $k => $t): $n = $R['states'][$k]; ?>
                <div class="si-row" style="--c:<?= $t[1] ?>">
                    <span class="si-src"><?= e($t[0]) ?></span>
                    <span class="track"><i style="width:<?= $K['n'] ? round($n / $K['n'] * 100, 1) : 0 ?>%"></i></span>
                    <b><?= number_format($n) ?></b>
                    <em><?= $share($n) ?></em>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
</div>

<!-- Month by month, in figures -->
<section class="ca-panel full" style="--t-rgb:53,99,217">
    <div class="ca-panel-h">
        <h2><span class="ic"><i class="fa fa-table-list"></i></span>Month by month</h2>
        <span class="aside">newest first<?= $R['locName'] !== '' ? ' · ' . e($R['locName']) : '' ?></span>
    </div>
    <div class="ca-panel-b">
        <div class="table-responsive">
        <table class="ag-table">
            <thead><tr>
                <th>Month</th><th class="r">Cars bought</th><th class="r">Change</th>
                <?php foreach ($S as $s): ?><th class="r"><?= e($s[0]) ?></th><?php endforeach; ?>
                <?php if ($seeCost): ?><th class="r">Landed cost</th><?php endif; ?>
                <th class="r">Sold since</th>
            </tr></thead>
            <tbody>
            <?php $tr = array_reverse($R['trend']); foreach ($tr as $i => $m):
                // The change on the month before; for the oldest row that is
                // the month a year before the chosen one, which is read too.
                $before = $tr[$i + 1]['n'] ?? $K['ago'];
                $d = $before !== null ? $m['n'] - $before : null; ?>
                <tr class="<?= $m['ym'] === $f['month'] ? 'si-on' : '' ?>">
                    <td><a class="si-m" href="stock_intake.php?<?= e(inQuery($f, ['month' => $m['ym']])) ?>"><?= e($m['label']) ?></a><?= $m['ym'] === $f['now'] ? ' <small class="d-inline">(so far)</small>' : '' ?></td>
                    <td class="r"><b><?= number_format($m['n']) ?></b><span class="si-mini"><i style="width:<?= round($m['n'] / $trendMax * 100, 1) ?>%"></i></span></td>
                    <td class="r"><?php if ($d === null): ?><span class="si-zero">—</span><?php else: ?><span class="si-delta <?= $d > 0 ? 'up' : ($d < 0 ? 'down' : 'flat') ?>"><?= $d > 0 ? '+' : '' ?><?= number_format($d) ?></span><?php endif; ?></td>
                    <?php foreach ($S as $k => $s): ?><td class="r<?= $m[$k] ? '' : ' si-zero' ?>"><?= number_format($m[$k]) ?></td><?php endforeach; ?>
                    <?php if ($seeCost): ?><td class="r"><?= $m['costN'] ? e(money($m['cost'])) : '<span class="si-zero">—</span>' ?></td><?php endif; ?>
                    <td class="r<?= $m['sold'] ? '' : ' si-zero' ?>"><?= number_format($m['sold']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr>
                <td>12 months</td>
                <td class="r"><?= number_format($K['t12']) ?></td>
                <td class="r"><small class="d-inline"><?= number_format($K['avg12'], 1) ?>/month</small></td>
                <?php foreach ($S as $k => $s): ?><td class="r"><?= number_format(array_sum(array_column($R['trend'], $k))) ?></td><?php endforeach; ?>
                <?php if ($seeCost): ?><td class="r"><?= e(money(array_sum(array_column($R['trend'], 'cost')))) ?></td><?php endif; ?>
                <td class="r"><?= number_format(array_sum(array_column($R['trend'], 'sold'))) ?></td>
            </tr></tfoot>
        </table>
        </div>
    </div>
</section>

<!-- Every car bought in the month -->
<section class="ca-panel full" id="register" style="--t-rgb:var(--brand-rgb)">
    <div class="ca-panel-h">
        <h2><span class="ic"><i class="fa fa-list-ol"></i></span>Every car bought in <?= e($mon) ?></h2>
        <span class="aside"><?= number_format(count($R['rows'])) ?> car<?= count($R['rows']) === 1 ? '' : 's' ?><?= $f['source'] !== '' ? ' · ' . e($S[$f['source']][0]) : '' ?> · in the order they were entered</span>
    </div>
    <div class="ca-panel-b ag-table-wrap">
        <?php if (!$R['rows']): ?>
        <div class="ca-none"><?= $filtered ? 'No car bought in ' . e($mon) . ' matches these filters.' : 'No car was bought into stock in ' . e($mon) . ($isNow ? ' yet' : '') . '.' ?></div>
        <?php else: ?>
        <div class="table-responsive">
        <table class="ag-table datatable">
            <thead><tr>
                <th>#</th><th>Entered</th><th>Vehicle</th><th>Plate · chassis</th><th>Source</th><th>Showroom</th><th>Status now</th><th>Entered by</th>
                <th class="r">Asking price</th><?php if ($seeCost): ?><th class="r">Landed cost</th><?php endif; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($R['rows'] as $i => $c): $s = $S[$c['source']]; ?>
                <tr>
                    <td><?= $i + 1 ?></td>
                    <td data-order="<?= e($c['created_at']) ?>"><?= e(date('j M Y', strtotime($c['created_at']))) ?><small><?= e(date('H:i', strtotime($c['created_at']))) ?></small></td>
                    <td><a class="v" href="<?= BASE_URL ?>/modules/cars/view.php?id=<?= (int)$c['id'] ?>"><?= e(inCarName($c)) ?></a>
                        <small><?= e(implode(' · ', array_filter([(string)($c['product_id'] ?? ''), (string)($c['color'] ?? '')]))) ?: '&nbsp;' ?></small></td>
                    <td><?php if ($c['registration_number']): ?><span class="ag-plate"><?= e(strtoupper($c['registration_number'])) ?></span><?php endif; ?>
                        <small><?= e($c['chassis_number'] ?: '—') ?></small></td>
                    <td><span class="si-src" style="--c:<?= $s[2] ?>"><i class="fa <?= $s[1] ?>"></i><?= e($s[0]) ?></span>
                        <?php if ($c['import_ref'] !== ''): ?><small><?= e($c['import_ref']) ?></small><?php endif; ?></td>
                    <td><?= e($c['location_name'] ?: '—') ?></td>
                    <td><?= statusBadge((string)($c['status'] ?: 'arrived')) ?></td>
                    <td><?= $c['entered_by'] !== '' ? e($c['entered_by']) : '<span class="text-muted">—</span>' ?></td>
                    <td class="r" data-order="<?= (float)($c['price'] ?? 0) ?>"><?= $c['price'] ? e(money((float)$c['price'])) : '<span class="text-muted">—</span>' ?></td>
                    <?php if ($seeCost): ?>
                    <td class="r" data-order="<?= (float)($c['cost'] ?? 0) ?>"><?= $c['cost'] ? e(money((float)$c['cost'])) : '<span class="text-muted">Not costed</span>' ?></td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>
</section>

<?php if ($R['rows']): ?>
<div class="ca-row b">
    <!-- By make -->
    <section class="ca-panel" style="--t-rgb:124,77,219">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-car"></i></span>By make</h2>
            <span class="aside"><?= count($R['byMake']) ?> make<?= count($R['byMake']) === 1 ? '' : 's' ?></span></div>
        <div class="ca-panel-b">
            <div class="table-responsive">
            <table class="ag-table">
                <thead><tr><th>Make</th><th class="r">Cars</th><th class="r">Share</th><th class="r">Sold</th><th class="r"><?= $seeCost ? 'Landed cost' : 'Asking price' ?></th></tr></thead>
                <tbody>
                <?php foreach ($R['byMake'] as $m): ?>
                    <tr>
                        <td><a class="v" href="stock_intake.php?<?= e(inQuery($f, ['make' => $m['name']])) ?>#register"><?= e($m['name']) ?></a></td>
                        <td class="r"><b><?= number_format($m['n']) ?></b></td>
                        <td class="r"><?= $share($m['n']) ?></td>
                        <td class="r<?= $m['sold'] ? '' : ' si-zero' ?>"><?= number_format($m['sold']) ?></td>
                        <td class="r"><?= ($seeCost ? $m['cost'] : $m['value']) ? e(inMoney($seeCost ? $m['cost'] : $m['value'])) : '<span class="si-zero">—</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
    </section>

    <!-- By showroom -->
    <section class="ca-panel" style="--t-rgb:43,143,214">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-location-dot"></i></span>By showroom</h2>
            <span class="aside">where they are now</span></div>
        <div class="ca-panel-b">
            <div class="table-responsive">
            <table class="ag-table">
                <thead><tr><th>Showroom</th><th class="r">Cars</th><?php foreach ($S as $s): ?><th class="r"><?= e($s[0]) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($R['byLoc'] as $l): ?>
                    <tr>
                        <td><b><?= e($l['name']) ?></b></td>
                        <td class="r"><b><?= number_format($l['n']) ?></b></td>
                        <?php foreach ($S as $k => $s): ?><td class="r<?= $l[$k] ? '' : ' si-zero' ?>"><?= number_format($l[$k]) ?></td><?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
    </section>
</div>
<?php endif; ?>

</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
