<?php
/**
 * Vehicle sales: the sales book, read for a period.
 *
 * Opens on this month, compared with the stretch just before it: cars sold,
 * revenue, gross profit and margin (for those who may see costs), the average
 * sale, and what buyers still owe. Then twelve months of trend, how the period
 * was paid for, who sold it and which makes, and every sale in it.
 *
 * Report opens the same period and filters as a formal document on the
 * company's letterhead (report.php), to save as PDF or print, or as a
 * spreadsheet. _report_data.php reads the book for both, so the page and the
 * document always agree.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/images.php';
requireLogin();
canAccess('sales') || redirect(BASE_URL . '/index.php');
$pageTitle = 'Sales';
$db = getDB();

// Inline migration — silent no-op if column already exists
try { $db->exec("ALTER TABLE car_sales ADD COLUMN cost_price DECIMAL(15,2) NULL DEFAULT NULL"); } catch (\Throwable $_) {}

// Every car delivered through the CRM belongs in this book. Marking a lead
// Delivered used to change the vehicle's status and nothing else, so the sale
// was never written down and this page showed a fraction of what had gone out
// the gate. Syncing on the way in means opening Sales is always current,
// whatever else has or has not run.
require_once __DIR__ . '/_sync.php';
salesSyncFromLeads($db);

require_once __DIR__ . '/_report_data.php';
$canSeeProfit = salesCanSeeProfit();
$f   = salesFilters($db, $_GET);
$D   = salesReport($db, $f);
$K   = $D['kpi'];
$P   = $D['prev'];
$st  = salesStatuses();
$mt  = salesMethods();

// Who has sold, for the salesperson box.
$salespeople = [];
try {
    $salespeople = $db->query("SELECT DISTINCT u.id, u.name FROM users u
                                 JOIN car_sales cs ON cs.sold_by = u.id ORDER BY u.name")->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {}

// The register, 25 a page.
$perPage = 25;
$total   = count($D['list']);
$pages   = max(1, (int)ceil($total / $perPage));
$page    = min($pages, max(1, (int)($_GET['p'] ?? 1)));
$rows    = array_slice($D['list'], ($page - 1) * $perPage, $perPage);

$link = static fn(array $over = []) => 'index.php?' . salesFilterQuery($f, $over);
$filtered = $f['status'] !== '' || $f['method'] !== '' || $f['seller'] > 0 || $f['q'] !== '';
$teamMax  = max(1.0, (float)max(array_map(static fn($r) => (float)$r['revenue'], $D['bySeller'] ?: [['revenue' => 0]])));
$makeMax  = max(1, (int)max(array_map(static fn($r) => (int)$r['units'], $D['byMake'] ?: [['units' => 0]])));

$extraJs = '<script src="' . BASE_URL . '/assets/vendor/chartjs/chart.umd.min.js"></script>
<script>
(function () {
    if (!window.Chart) return;
    var dark = document.documentElement.getAttribute("data-theme") === "dark";
    var ink  = dark ? "#c9b3bc" : "#5e4a52", grid = dark ? "rgba(255,255,255,.06)" : "rgba(60,16,30,.07)";
    Chart.defaults.font.family = "Inter, system-ui, sans-serif";
    Chart.defaults.color = ink;
    var S = ' . json_encode($D['series']) . ';
    var showProfit = ' . ($canSeeProfit ? 'true' : 'false') . ';
    var trend = document.getElementById("spTrend");
    if (trend) {
        var sets = [{ type: "bar", label: "Revenue", data: S.revenue, backgroundColor: dark ? "rgba(224,87,127,.75)" : "rgba(142,27,58,.82)",
                      borderRadius: 6, maxBarThickness: 34, order: 2 }];
        if (showProfit) sets.push({ type: "bar", label: "Gross profit", data: S.profit, backgroundColor: dark ? "rgba(47,199,156,.7)" : "rgba(18,163,127,.75)",
                      borderRadius: 6, maxBarThickness: 34, order: 3 });
        sets.push({ type: "line", label: "Cars sold", data: S.units, yAxisID: "u", borderColor: "#d9ab55", backgroundColor: "#d9ab55",
                    tension: .35, pointRadius: 3.5, pointHoverRadius: 5, borderWidth: 2.5, order: 1 });
        new Chart(trend, {
            data: { labels: S.labels, datasets: sets },
            options: {
                responsive: true, maintainAspectRatio: false, interaction: { mode: "index", intersect: false },
                plugins: { legend: { display: false },
                    tooltip: { callbacks: { label: function (c) {
                        return c.dataset.yAxisID === "u" ? " " + c.formattedValue + " cars" : " KES " + Number(c.raw).toLocaleString();
                    } } } },
                scales: {
                    x: { grid: { display: false } },
                    y: { beginAtZero: true, grid: { color: grid }, ticks: { callback: function (v) {
                        return v >= 1e6 ? (v / 1e6) + "M" : v >= 1e3 ? (v / 1e3) + "K" : v; } } },
                    u: { beginAtZero: true, position: "right", grid: { display: false }, ticks: { precision: 0 } }
                }
            }
        });
    }
    var mix = document.getElementById("spMix");
    if (mix) {
        var M = JSON.parse(mix.getAttribute("data-mix"));
        new Chart(mix, {
            type: "doughnut",
            data: { labels: M.labels, datasets: [{ data: M.values, backgroundColor: M.colors, borderWidth: 0, hoverOffset: 4 }] },
            options: { responsive: true, maintainAspectRatio: false, cutout: "72%",
                       plugins: { legend: { display: false },
                                  tooltip: { callbacks: { label: function (c) { return " KES " + Number(c.raw).toLocaleString(); } } } } }
        });
    }
}());
</script>';

$pageStyles = ['leads.css', 'sales.css'];
include __DIR__ . '/../../includes/header.php';

$mixColors = ['emerald' => '#12a37f', 'gold' => '#c8963e', 'sapphire' => '#3563d9', 'coral' => '#e0483e'];
$mix = ['labels' => [], 'values' => [], 'colors' => []];
foreach ($D['byStatus'] as $r) {
    [$lbl, $tone] = $st[$r['k']] ?? [ucwords(str_replace('_', ' ', (string)$r['k'])), 'coral'];
    $mix['labels'][] = $lbl; $mix['values'][] = round((float)$r['revenue']); $mix['colors'][] = $mixColors[$tone];
}
$deltaHtml = static function (?array $d, string $vs) {
    if (!$d) return '';
    $ico = $d[1] === 'up' ? 'fa-arrow-trend-up' : ($d[1] === 'down' ? 'fa-arrow-trend-down' : 'fa-minus');
    return '<span class="sp-delta ' . $d[1] . '" title="Compared with ' . e($vs) . '"><i class="fa ' . $ico . '"></i>' . e($d[0]) . ' <em>vs before</em></span>';
};
?>
<div class="ld sp">

<header class="ld-head">
    <div class="ld-title">
        <span class="ld-title-ico"><i class="fa fa-tag" aria-hidden="true"></i></span>
        <div>
            <h1>Vehicle sales <span class="n"><?= e($f['label']) ?></span></h1>
            <p><?= $P ? 'Compared with ' . e($f['prevLabel']) . '.' : 'Every sale on the books.' ?>
               <?= $filtered ? ' Filters are on.' : '' ?></p>
        </div>
    </div>
    <div class="ld-actions">
        <a href="followups.php" class="ld-btn"><i class="fa fa-clipboard-check"></i>Follow-ups</a>
        <button type="button" class="ld-btn" data-bs-toggle="modal" data-bs-target="#spReport"><i class="fa fa-file-pdf"></i>Report</button>
        <?php if (canWrite('sales')): ?>
        <a href="add.php" class="ld-btn primary"><i class="fa fa-plus"></i>Record sale</a>
        <?php endif; ?>
    </div>
</header>

<!-- ── The period ───────────────────────────────────────────────────────── -->
<div class="sp-periods">
<nav class="ld-tabs" aria-label="Period">
    <?php foreach (salesPeriods() as $k => $lbl): if ($k === 'custom') continue; ?>
    <a class="ld-tab s-all<?= $f['period'] === $k ? ' on' : '' ?>" href="<?= e($link(['period' => $k, 'date_from' => null, 'date_to' => null])) ?>">
        <span class="dot"></span><?= e($lbl) ?>
    </a>
    <?php endforeach; ?>
</nav>
    <?php /* Outside the strip, which scrolls sideways and would clip its menu. */ ?>
    <div class="dropdown">
        <button type="button" class="ld-tab s-all<?= $f['period'] === 'custom' ? ' on' : '' ?>" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
            <span class="dot"></span>Custom<?= $f['period'] === 'custom' ? ': ' . e($f['label']) : '' ?> <i class="fa fa-chevron-down ms-1" style="font-size:9px"></i>
        </button>
        <form method="GET" class="dropdown-menu p-3" style="min-width:280px">
            <input type="hidden" name="period" value="custom">
            <?php foreach (['payment_status' => $f['status'], 'payment_method' => $f['method'], 'sold_by' => $f['seller'] ?: '', 'q' => $f['q']] as $hk => $hv): if ($hv === '' || $hv === 0) continue; ?>
            <input type="hidden" name="<?= e($hk) ?>" value="<?= e((string)$hv) ?>">
            <?php endforeach; ?>
            <div class="row g-2">
                <div class="col-6"><label class="form-label small fw-semibold mb-1">From</label>
                    <input type="date" name="date_from" class="form-control form-control-sm" value="<?= e($f['period'] === 'custom' ? $f['from'] : '') ?>" max="<?= e($f['today']) ?>"></div>
                <div class="col-6"><label class="form-label small fw-semibold mb-1">To</label>
                    <input type="date" name="date_to" class="form-control form-control-sm" value="<?= e($f['period'] === 'custom' ? $f['to'] : '') ?>" max="<?= e($f['today']) ?>"></div>
            </div>
            <button class="btn btn-primary btn-sm w-100 mt-2"><i class="fa fa-check me-1"></i>Show this period</button>
        </form>
    </div>
</div>

<!-- ── The figures ──────────────────────────────────────────────────────── -->
<section class="ld-stats<?= $canSeeProfit ? '' : ' four' ?>" aria-label="Summary">
    <div class="ld-stat t-wine">
        <span class="ic"><i class="fa fa-car-side"></i></span>
        <div><b><?= number_format($K['units']) ?></b><span>cars sold</span><?= $deltaHtml($P ? salesDelta($K['units'], $P['units']) : null, $f['prevLabel']) ?></div>
    </div>
    <div class="ld-stat t-sapphire" title="KES <?= e(number_format($K['revenue'])) ?>">
        <span class="ic"><i class="fa fa-sack-dollar"></i></span>
        <div><b><?= e(salesShort($K['revenue'])) ?></b><span>revenue</span><?= $deltaHtml($P ? salesDelta($K['revenue'], $P['revenue']) : null, $f['prevLabel']) ?></div>
    </div>
    <?php if ($canSeeProfit): ?>
    <div class="ld-stat t-emerald" title="On <?= (int)$K['costed'] ?> of <?= (int)$K['units'] ?> sales with a cost recorded">
        <span class="ic"><i class="fa fa-chart-line"></i></span>
        <div><b><?= e(salesShort($K['profit'])) ?></b>
            <span>gross profit<?= $K['margin'] !== null ? ' · ' . number_format($K['margin'], 1) . '% margin' : '' ?></span>
            <?= $deltaHtml($P ? salesDelta($K['profit'], $P['profit']) : null, $f['prevLabel']) ?></div>
    </div>
    <?php endif; ?>
    <div class="ld-stat t-gold" title="KES <?= e(number_format($K['avg'])) ?>">
        <span class="ic"><i class="fa fa-scale-balanced"></i></span>
        <div><b><?= e(salesShort($K['avg'])) ?></b><span>average sale</span><?= $deltaHtml($P ? salesDelta($K['avg'], $P['avg']) : null, $f['prevLabel']) ?></div>
    </div>
    <a class="ld-stat t-coral" href="<?= e($link(['payment_status' => $f['status'] ?: 'partial'])) ?>" title="Balances on sales not yet paid in full">
        <span class="ic"><i class="fa fa-hand-holding-dollar"></i></span>
        <div><b><?= e(salesShort($K['outstanding'])) ?></b><span>still owed · <?= (int)$K['pending_delivery'] ?> awaiting delivery</span></div>
    </a>
</section>

<!-- ── Trend and payment mix ────────────────────────────────────────────── -->
<div class="sp-row a">
    <section class="sp-panel">
        <div class="sp-panel-h">
            <h2><span class="ic"><i class="fa fa-chart-column"></i></span>Twelve months</h2>
            <span class="aside">to <?= e(date('M Y', strtotime($f['to'] !== '' ? $f['to'] : $f['today']))) ?><?= $filtered ? ', filters on' : '' ?></span>
        </div>
        <div class="sp-panel-b">
            <div class="sp-key">
                <span><i style="background:var(--brand)"></i>Revenue</span>
                <?php if ($canSeeProfit): ?><span><i style="background:#12a37f"></i>Gross profit</span><?php endif; ?>
                <span><i class="line" style="background:#d9ab55"></i>Cars sold</span>
            </div>
            <div class="sp-plot"><canvas id="spTrend" role="img" aria-label="Revenue and cars sold by month"></canvas></div>
        </div>
    </section>
    <section class="sp-panel" style="--t-rgb:53,99,217">
        <div class="sp-panel-h"><h2><span class="ic"><i class="fa fa-wallet"></i></span>How it was paid</h2></div>
        <div class="sp-panel-b">
            <?php if (!$D['byStatus']): ?>
            <div class="sp-empty-note">No sales in this period.</div>
            <?php else: ?>
            <div class="sp-mix">
                <div class="sp-donut">
                    <canvas id="spMix" data-mix="<?= e(json_encode($mix)) ?>" role="img" aria-label="Revenue by payment status"></canvas>
                    <div class="sp-donut-mid"><b><?= number_format($K['units']) ?></b><span>sales</span></div>
                </div>
                <div class="sp-mix-list">
                    <?php foreach ($D['byStatus'] as $r): [$lbl, $tone] = $st[$r['k']] ?? [ucwords(str_replace('_', ' ', (string)$r['k'])), 'coral']; ?>
                    <a class="sp-mix-row s-<?= e($tone) ?> text-decoration-none" href="<?= e($link(['payment_status' => $r['k']])) ?>">
                        <i></i><span><?= e($lbl) ?><small><?= (int)$r['units'] ?> sale<?= (int)$r['units'] === 1 ? '' : 's' ?></small></span>
                        <b><?= e(salesShort((float)$r['revenue'])) ?><small><?= $K['revenue'] > 0 ? number_format((float)$r['revenue'] / $K['revenue'] * 100) : 0 ?>%</small></b>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php if ($K['outstanding'] > 0): ?>
            <div class="sp-owed"><i class="fa fa-circle-exclamation me-1"></i>Buyers owe <b>KES <?= number_format($K['outstanding']) ?></b> on sales from this period.</div>
            <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- ── Who sold, and what ───────────────────────────────────────────────── -->
<div class="sp-row b">
    <section class="sp-panel" style="--t-rgb:200,150,62">
        <div class="sp-panel-h"><h2><span class="ic"><i class="fa fa-trophy"></i></span>The sales team</h2><span class="aside"><?= e($f['label']) ?></span></div>
        <div class="sp-panel-b">
            <?php if (!$D['bySeller']): ?>
            <div class="sp-empty-note">Nobody has sold a car in this period yet.</div>
            <?php else: ?>
            <table class="sp-team">
                <thead><tr><th></th><th>Salesperson</th><th class="text-end">Cars</th><th class="text-end">Revenue</th><?php if ($canSeeProfit): ?><th class="text-end">Profit</th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach (array_slice($D['bySeller'], 0, 8) as $i => $r): ?>
                <tr>
                    <td><span class="sp-rank<?= $i < 3 ? ' r' . ($i + 1) : '' ?>"><?= $i + 1 ?></span></td>
                    <td><b><?= e($r['name']) ?></b><div class="sp-share"><i style="width:<?= round((float)$r['revenue'] / $teamMax * 100) ?>%"></i></div></td>
                    <td class="text-end fw-bold"><?= (int)$r['units'] ?></td>
                    <td class="text-end"><?= e(salesShort((float)$r['revenue'])) ?></td>
                    <?php if ($canSeeProfit): ?><td class="text-end"><?= e(salesShort((float)$r['profit'])) ?></td><?php endif; ?>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
    </section>
    <section class="sp-panel" style="--t-rgb:18,163,127">
        <div class="sp-panel-h"><h2><span class="ic"><i class="fa fa-car"></i></span>Makes sold</h2></div>
        <div class="sp-panel-b">
            <?php if (!$D['byMake']): ?>
            <div class="sp-empty-note">No sales in this period.</div>
            <?php else: ?>
            <div class="sp-makes">
                <?php foreach ($D['byMake'] as $r): ?>
                <div class="sp-make">
                    <b><?= e($r['k'] ?: 'Unknown') ?></b>
                    <span><?= (int)$r['units'] ?> car<?= (int)$r['units'] === 1 ? '' : 's' ?> · <?= e(salesShort((float)$r['revenue'])) ?></span>
                    <div class="sp-share"><i style="width:<?= round((int)$r['units'] / $makeMax * 100) ?>%"></i></div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- ── The register ─────────────────────────────────────────────────────── -->
<form method="GET" class="ld-bar" role="search">
    <input type="hidden" name="period" value="<?= e($f['period']) ?>">
    <?php if ($f['period'] === 'custom'): ?>
    <input type="hidden" name="date_from" value="<?= e($f['from']) ?>"><input type="hidden" name="date_to" value="<?= e($f['to']) ?>">
    <?php endif; ?>
    <div class="ld-search">
        <i class="fa fa-magnifying-glass" aria-hidden="true"></i>
        <input type="search" name="q" class="form-control" value="<?= e($f['q']) ?>" placeholder="Search sale number, buyer, make, plate, chassis…" aria-label="Search sales">
    </div>
    <select name="payment_status" class="form-select" aria-label="Payment status" onchange="this.form.submit()">
        <option value="">Every payment status</option>
        <?php foreach ($st as $k => [$lbl]): ?><option value="<?= e($k) ?>" <?= $f['status'] === $k ? 'selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?>
    </select>
    <select name="payment_method" class="form-select" aria-label="Payment method" onchange="this.form.submit()">
        <option value="">Every method</option>
        <?php foreach ($mt as $k => $lbl): ?><option value="<?= e($k) ?>" <?= $f['method'] === $k ? 'selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?>
    </select>
    <?php if ($salespeople): ?>
    <select name="sold_by" class="form-select" aria-label="Salesperson" onchange="this.form.submit()">
        <option value="">Every salesperson</option>
        <?php foreach ($salespeople as $sp): ?><option value="<?= (int)$sp['id'] ?>" <?= $f['seller'] === (int)$sp['id'] ? 'selected' : '' ?>><?= e($sp['name']) ?></option><?php endforeach; ?>
    </select>
    <?php endif; ?>
    <button class="ld-btn primary"><i class="fa fa-magnifying-glass"></i>Search</button>
    <?php if ($filtered): ?>
    <a href="<?= e('index.php?' . salesFilterQuery(array_merge($f, ['status' => '', 'method' => '', 'seller' => 0, 'q' => '']))) ?>" class="ld-btn"><i class="fa fa-rotate-left"></i>Clear</a>
    <?php endif; ?>
</form>

<section class="sp-panel">
    <?php if (!$rows): ?>
    <div class="sp-empty-note" style="padding:44px 10px">
        <i class="fa fa-tag d-block mb-2" style="font-size:26px;opacity:.5"></i>
        No sales <?= $filtered ? 'match these filters' : 'in this period' ?>.
        <?php if (canWrite('sales')): ?><div class="mt-3"><a href="add.php" class="ld-btn primary d-inline-flex"><i class="fa fa-plus"></i>Record a sale</a></div><?php endif; ?>
    </div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-hover sp-table">
            <thead>
                <tr>
                    <th class="ps-3">Sale</th>
                    <th>Vehicle</th>
                    <th>Buyer</th>
                    <th class="text-end">Price</th>
                    <?php if ($canSeeProfit): ?><th class="text-end">Profit</th><?php endif; ?>
                    <th>Payment</th>
                    <th class="text-end">Balance</th>
                    <th>Delivery</th>
                    <th>Sold by</th>
                    <th class="pe-3"></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $s):
                $profit = ($s['cost_price'] !== null) ? (float)$s['sale_price'] - (float)$s['cost_price'] : null;
                $margin = ($profit !== null && (float)$s['sale_price'] > 0) ? $profit / (float)$s['sale_price'] * 100 : null;
                [$sl, $stone] = $st[$s['payment_status']] ?? [ucwords(str_replace('_', ' ', (string)$s['payment_status'])), 'coral'];
                $photo = (string)($s['photo'] ?? '');
            ?>
                <tr>
                    <td class="ps-3">
                        <a class="sp-num" href="view.php?id=<?= (int)$s['id'] ?>"><?= e($s['sale_number']) ?></a>
                        <span class="sp-date"><?= e(fmtDate($s['sale_date'], 'j M Y')) ?></span>
                    </td>
                    <td>
                        <div class="sp-car">
                            <span class="sp-thumb">
                                <?php if ($photo !== ''): ?><img src="<?= e(imgFallbackUrl('cars', $photo, 320)) ?>" alt="" loading="lazy" decoding="async">
                                <?php else: ?><i class="fa fa-car-side"></i><?php endif; ?>
                            </span>
                            <span>
                                <b><?= e(trim($s['year'] . ' ' . $s['make'] . ' ' . $s['model'])) ?></b>
                                <?php if ($s['registration_number']): ?><span class="sp-plate"><?= e(strtoupper((string)$s['registration_number'])) ?></span>
                                <?php else: ?><span class="sp-chassis"><?= e((string)$s['chassis_number']) ?></span><?php endif; ?>
                            </span>
                        </div>
                    </td>
                    <td class="sp-buyer"><b><?= e($s['buyer_name']) ?></b><?php if ($s['buyer_phone']): ?><span><?= e($s['buyer_phone']) ?></span><?php endif; ?></td>
                    <td class="text-end"><span class="sp-money">KES <?= number_format((float)$s['sale_price']) ?></span></td>
                    <?php if ($canSeeProfit): ?>
                    <td class="text-end">
                        <?php if ($profit !== null): ?>
                        <span class="sp-profit <?= $profit >= 0 ? 'pos' : 'neg' ?>">KES <?= number_format($profit) ?><small><?= number_format((float)$margin, 1) ?>% margin</small></span>
                        <?php else: ?><span class="text-muted small" title="No cost recorded for this car">No cost</span><?php endif; ?>
                    </td>
                    <?php endif; ?>
                    <td>
                        <span class="ld-chip s-<?= e($stone) ?>"><?= e($sl) ?></span>
                        <span class="sp-method"><?= e($mt[$s['payment_method']] ?? ucwords(str_replace('_', ' ', (string)$s['payment_method']))) ?><?= $s['finance_company'] ? ' · ' . e($s['finance_company']) : '' ?></span>
                    </td>
                    <td class="text-end"><?= (float)$s['balance_amount'] > 0 && $s['payment_status'] !== 'paid_full'
                        ? '<span class="sp-money text-danger">KES ' . number_format((float)$s['balance_amount']) . '</span>' : '<span class="text-muted">—</span>' ?></td>
                    <td>
                        <?php if ($s['delivered_at']): ?><span class="sp-deliv done"><i class="fa fa-circle-check"></i><?= e(fmtDate($s['delivered_at'], 'j M')) ?></span>
                        <?php else: ?><span class="sp-deliv wait"><i class="fa fa-clock"></i>Awaiting</span><?php endif; ?>
                    </td>
                    <td class="small"><?= e($s['sold_by_name'] ?? '—') ?></td>
                    <td class="pe-3">
                        <div class="sp-acts">
                            <a href="view.php?id=<?= (int)$s['id'] ?>" class="btn btn-sm btn-outline-primary">Open</a>
                            <a href="contract.php?id=<?= (int)$s['id'] ?>" class="btn btn-sm btn-light" target="_blank" title="Sale agreement"><i class="fa fa-file-signature"></i></a>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr class="sp-totals">
                    <td class="ps-3" colspan="3"><?= number_format($total) ?> sale<?= $total === 1 ? '' : 's' ?> in <?= e($f['label']) ?></td>
                    <td class="text-end">KES <?= number_format($K['revenue']) ?></td>
                    <?php if ($canSeeProfit): ?><td class="text-end">KES <?= number_format($K['profit']) ?></td><?php endif; ?>
                    <td></td>
                    <td class="text-end">KES <?= number_format($K['outstanding']) ?></td>
                    <td colspan="3"></td>
                </tr>
            </tfoot>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php if ($pages > 1):
    $win = array_unique(array_merge([1, $pages], range(max(1, $page - 2), min($pages, $page + 2))));
    sort($win);
?>
<nav class="ld-pager" aria-label="Pages">
    <span>Page <?= $page ?> of <?= $pages ?></span>
    <div class="ld-pages">
        <?php $prev = 0; foreach ($win as $n): ?>
            <?php if ($prev && $n > $prev + 1): ?><span class="gap">…</span><?php endif; ?>
            <?php if ($n === $page): ?><span class="on" aria-current="page"><?= $n ?></span>
            <?php else: ?><a href="<?= e($link(['p' => $n])) ?>"><?= $n ?></a><?php endif; ?>
        <?php $prev = $n; endforeach; ?>
    </div>
</nav>
<?php endif; ?>

</div><!-- /.sp -->

<?php ob_start(); ?>
<div class="modal fade ld-modal ld sp" id="spReport" tabindex="-1" aria-labelledby="spReportTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="GET" action="report.php" target="_blank" id="spReportForm">
            <input type="hidden" name="opts" value="1">
            <?php foreach (explode('&', salesFilterQuery($f)) as $pair): if ($pair === '') continue; [$pk, $pv] = array_map('urldecode', explode('=', $pair, 2) + [1 => '']); ?>
            <input type="hidden" name="<?= e($pk) ?>" value="<?= e($pv) ?>">
            <?php endforeach; ?>
            <div class="modal-header">
                <span class="ld-modal-ico"><i class="fa fa-file-pdf"></i></span>
                <h5 class="modal-title" id="spReportTitle">Sales report<small>On the company letterhead, ready to save as PDF or print</small></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="sp-report-scope">
                    Covers <b><?= e($f['label']) ?></b>: <?= number_format($K['units']) ?> sale<?= $K['units'] === 1 ? '' : 's' ?>, KES <?= number_format($K['revenue']) ?>.
                    <?= $filtered ? 'The filters on this page apply to it.' : '' ?>
                    Change the period or filters on the page to report on something else.
                </div>
                <div class="sp-opts">
                    <label class="sp-opt"><input type="checkbox" name="register" value="1" checked>
                        <span><b>Every sale, line by line</b><span>The full register after the summary and breakdowns.</span></span></label>
                    <?php if ($canSeeProfit): ?>
                    <label class="sp-opt"><input type="checkbox" name="profit" value="1" checked>
                        <span><b>Costs and profit</b><span>Untick for a copy that can go outside management.</span></span></label>
                    <?php endif; ?>
                    <label class="sp-opt"><input type="checkbox" name="sign" value="1" checked>
                        <span><b>Sign-off block</b><span>Prepared by, checked by and approved by, with dates.</span></span></label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" name="format" value="csv" formtarget="_self" class="btn btn-light"><i class="fa fa-file-excel me-1"></i>Spreadsheet</button>
                <button type="submit" class="btn btn-primary"><i class="fa fa-file-pdf me-1"></i>Open the report</button>
            </div>
        </form>
    </div>
</div>
<?php $extraModal = ob_get_clean(); ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
