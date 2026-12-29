<?php
/**
 * The Cars Bought Report as a formal document on the company letterhead, or
 * (?format=csv) as a spreadsheet.
 *
 * Opened from the report page with the same month and filters. A4, to save as
 * PDF or print (includes/report_doc.php): the month in plain words and the
 * headline figures; where the cars came from and what has become of them;
 * twelve months, month by month; every car bought in the month, in the order
 * it was entered; by make and by showroom; definitions; sign-off. Landed costs
 * appear only for people who may see vehicle costs. Data from _intake.php.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/report_doc.php';
require_once __DIR__ . '/_intake.php';
requireLogin();
if (!canAccess('reports')) {
    http_response_code(403);
    exit('Reports are not open to your account.');
}

$db = getDB();
[$now, $today] = inClock($db);
$f  = inFilters($_GET, $today);
$R  = inReport($db, $f, $now);
$K  = $R['kpi'];
$S  = inSources();
$T  = inStates();
$seeCost = $R['seeCost'];
$me    = authUser();
$mon   = inMonthLabel($f['month']);
$isNow = $f['month'] === $f['now'];
$ref   = 'CB-' . str_replace('-', '', $f['month']);
$co    = rdCompany();
$scope = inScope($R);
$csv   = ($_GET['format'] ?? '') === 'csv';
logActivity('export', 'cars', 0, 'Cars bought report ' . ($csv ? 'spreadsheet' : 'document') . ' for ' . $mon . ', ' . $scope);

$label = static fn(?string $s): string => $s ? ucwords(str_replace('_', ' ', $s)) : 'Arrived';
$delta = $K['prev'] !== null ? $K['n'] - $K['prev'] : null;
$tr    = array_reverse($R['trend']);   // newest first
$before = static fn(int $i): ?int => $tr[$i + 1]['n'] ?? $K['ago'];

/* ── The spreadsheet ──────────────────────────────────────────────────────── */
if ($csv) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="cars-bought-' . $f['month'] . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    // Text typed in by people never opens as a spreadsheet formula.
    $cell = static fn($v) => is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !preg_match('/^[+-]?[\d\s().-]+$/', $v) ? "'" . $v : $v;
    $put  = static function (array $row) use ($out, $cell) { fputcsv($out, array_map($cell, $row)); };

    $put([$co['name'] . ' — Cars Bought Report']);
    $put(['Month', $mon . ($isNow ? ' (so far)' : '')]);
    $put(['Covers', $scope]); $put(['Reference', $ref]);
    $put(['Generated', date('j M Y H:i', strtotime($now)) . ' by ' . ($me['name'] ?? '')]);
    $put(['Counted', 'Cars entered into the system as our own stock in the month. Trade-ins, sale on behalf, client cars and cancelled entries are not counted.']);
    $put([]);
    $put(['Summary', '']);
    $put(['Cars bought', $K['n']]);
    foreach ($S as $k => $s) $put(['  ' . $s[0], $K[$k]]);
    $put(['Cars bought in ' . $K['prevLabel'], $K['prev'] ?? '']);
    $put(['Change on the month before', $delta ?? '']);
    $put(['Cars bought in ' . $K['agoLabel'], $K['ago'] ?? '']);
    $put(['Cars bought in ' . $K['year'] . ' to ' . date('F', strtotime($f['month'] . '-01')), $K['ytd']]);
    $put(['Cars bought in the 12 months to ' . $mon, $K['t12']]);
    $put(['Average a month, those 12 months', round($K['avg12'], 1)]);
    if ($seeCost) { $put(['Landed cost', round($K['cost'], 2)]); $put(['Cars with a landed cost recorded', $K['costN']]); }
    $put(['Asking price, those priced', round($K['value'], 2)]);
    foreach ($T as $k => $t) $put(['Status now: ' . $t[0], $R['states'][$k]]);
    if ($K['cancelled']) $put(['Entries since cancelled (not counted)', $K['cancelled']]);
    $put([]);
    $put(array_merge(['Month', 'Cars bought', 'Change'], array_map(static fn($s) => $s[0], array_values($S)), $seeCost ? ['Landed cost'] : [], ['Sold since']));
    foreach ($tr as $i => $m) {
        $b = $before($i);
        $put(array_merge([$m['label'], $m['n'], $b !== null ? $m['n'] - $b : ''], array_map(static fn($k) => $m[$k], array_keys($S)),
                         $seeCost ? [round($m['cost'], 2)] : [], [$m['sold']]));
    }
    $put([]);
    $put(array_merge(['#', 'Entered', 'MSC number', 'Year', 'Make', 'Model', 'Colour', 'Registration', 'Chassis', 'Source', 'Import reference',
                      'Showroom', 'Status now', 'Entered by', 'Asking price'], $seeCost ? ['Landed cost'] : []));
    foreach ($R['rows'] as $i => $c) {
        $put(array_merge([$i + 1, substr((string)$c['created_at'], 0, 16), (string)($c['product_id'] ?? ''), $c['year'], $c['make'], $c['model'],
                          $c['color'] ?? '', $c['registration_number'] ?? '', $c['chassis_number'] ?? '', $S[$c['source']][0], $c['import_ref'],
                          $c['location_name'] ?? '', $label($c['status']), $c['entered_by'] ?? '', $c['price'] !== null ? round($c['price'], 2) : ''],
                         $seeCost ? [$c['cost'] !== null ? round($c['cost'], 2) : ''] : []));
    }
    $put([]);
    $put(['Make', 'Cars', 'Sold', $seeCost ? 'Landed cost' : 'Asking price']);
    foreach ($R['byMake'] as $m) $put([$m['name'], $m['n'], $m['sold'], round($seeCost ? $m['cost'] : $m['value'], 2)]);
    fclose($out);
    exit;
}

/* ── The document ─────────────────────────────────────────────────────────── */
$h      = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$pct    = static fn(int $n): string => $K['n'] ? number_format($n / $K['n'] * 100) . '%' : '0%';
$qs     = inQuery($f);
$csvUrl = 'stock_intake_print.php?' . inQuery($f, ['format' => 'csv']);
$tMax   = max(array_merge([1], array_column($R['trend'], 'n')));
$dl     = static fn(?int $d): string => $d === null ? '<span class="dl flat">—</span>'
        : '<span class="dl ' . ($d > 0 ? 'up' : ($d < 0 ? 'down' : 'flat')) . '">' . ($d > 0 ? '+' : '') . number_format($d) . '</span>';
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Cars Bought Report <?= $h($mon) ?></title>
<link href="<?= BASE_URL ?>/assets/vendor/inter/inter.css?v=1" rel="stylesheet">
<link href="<?= BASE_URL ?>/assets/vendor/fontawesome/css/all.min.css?v=6.5.0" rel="stylesheet">
<?= rdStyles($co['name'] . ' · Cars Bought Report · ' . $mon . ' · ' . $ref) ?>
<style>
.kpi b .u { font-size: 8pt; font-weight: 600; color: var(--ink-3); }
.src { display: inline-flex; align-items: center; gap: 4px; padding: 1px 6px; border-radius: 4px; font-size: 7pt; font-weight: 700; white-space: nowrap;
       background: rgba(var(--c), .13); color: rgb(var(--c)); }
.src::before { content: ''; width: 5px; height: 5px; border-radius: 50%; background: rgb(var(--c)); }
.share { height: 7px; border-radius: 4px; background: #f1f5f9; overflow: hidden; min-width: 60px; }
.share i { display: block; height: 100%; border-radius: 4px; background: rgb(var(--c, 29,78,216)); }
tr.on td { background: #eff6ff !important; font-weight: 700; }
tr.on td:first-child { box-shadow: inset 3px 0 0 var(--wine); }
.reg td, .reg th { font-size: 7.4pt; padding: 4.5px 5px; }
.reg td small { font-size: 6.8pt; }
.zero { color: var(--ink-3); }
</style>
</head>
<body>

<?php rdToolbar(BASE_URL . '/modules/reports/stock_intake.php' . ($qs !== '' ? '?' . $qs : ''), 'Back to the report', 'Cars Bought Report', $mon . ' · ' . $scope, $csvUrl); ?>

<main class="sheet">
    <?php rdLetterhead($co); ?>

    <div class="title">
        <div>
            <h1>Cars Bought Report</h1>
            <p><?= $h($mon) ?><?= $isNow ? ' (to ' . $h(date('j F', strtotime($today))) . ')' : '' ?> · <?= $h($scope) ?></p>
        </div>
        <span class="badge">Inventory · Confidential</span>
    </div>

    <div class="meta">
        <div><small>Reference</small><b><?= $h($ref) ?></b></div>
        <div><small>Month</small><b><?= $h($mon) ?><?= $isNow ? ' (so far)' : '' ?></b></div>
        <div><small>Covers</small><b><?= $h($scope) ?></b></div>
        <div><small>Cars bought</small><b><?= number_format($K['n']) ?></b></div>
        <div><small>On <?= $h($K['prevLabel']) ?></small><b><?= $K['prev'] !== null ? ($delta > 0 ? '+' : '') . number_format($delta) . ' (from ' . number_format($K['prev']) . ')' : '—' ?></b></div>
        <div><small><?= $h($K['year']) ?> to <?= $h(date('F', strtotime($f['month'] . '-01'))) ?></small><b><?= number_format($K['ytd']) ?> cars</b></div>
        <div><small>Prepared by</small><b><?= $h($me['name'] ?? '') ?></b></div>
        <div><small>Generated</small><b><?= $h(date('j M Y, H:i', strtotime($now))) ?></b></div>
        <div><small>Counted from</small><b>The date each car was entered</b></div>
    </div>

    <h2>Summary</h2>
    <p class="story"><?= $h(inStory($R)) ?></p>
    <div class="kpis" style="--n:5">
        <div class="kpi"><small>Cars bought</small><b><?= number_format($K['n']) ?></b><em><?= $h($mon) ?></em></div>
        <div class="kpi" style="--k:<?= $delta === null || $delta === 0 ? '#2563eb' : ($delta > 0 ? '#12a37f' : '#dc2626') ?>"><small>On the month before</small>
            <b><?= $delta === null ? '—' : ($delta > 0 ? '+' : '') . number_format($delta) ?></b><em><?= $K['prev'] !== null ? number_format($K['prev']) . ' in ' . $h($K['prevLabel']) : '&nbsp;' ?></em></div>
        <div class="kpi" style="--k:#2563eb"><small>Year to date</small><b><?= number_format($K['ytd']) ?></b>
            <em><?= number_format($K['ytd'] / max(1, $K['ytdMonths']), 1) ?> a month in <?= $h($K['year']) ?></em></div>
        <?php if ($seeCost): ?>
        <div class="kpi" style="--k:#f59e0b"><small>Landed cost</small><b><?= $K['costN'] ? $h(inMoney($K['cost'])) : '—' ?></b><em><?= number_format($K['costN']) ?> of <?= number_format($K['n']) ?> costed</em></div>
        <?php else: ?>
        <div class="kpi" style="--k:#f59e0b"><small>Asking price</small><b><?= $K['priced'] ? $h(inMoney($K['value'])) : '—' ?></b><em><?= number_format($K['priced']) ?> of <?= number_format($K['n']) ?> priced</em></div>
        <?php endif; ?>
        <div class="kpi" style="--k:#12a37f"><small>Already sold</small><b><?= number_format($R['states']['sold']) ?></b><em><?= number_format($K['n'] - $R['states']['sold']) ?> still with us</em></div>
    </div>

    <h2>Where they came from</h2>
    <div class="two">
        <table>
            <thead><tr><th>Source</th><th class="r">Cars</th><th style="width:30%">Share</th></tr></thead>
            <tbody>
            <?php foreach ($S as $k => $s): ?>
                <tr>
                    <td><span class="src" style="--c:<?= $s[2] ?>"><?= $h($s[0]) ?></span><small><?= $h($s[3]) ?></small></td>
                    <td class="r"><b><?= number_format($K[$k]) ?></b></td>
                    <td><div class="share" style="--c:<?= $s[2] ?>"><i style="width:<?= $K['n'] ? round($K[$k] / $K['n'] * 100, 1) : 0 ?>%"></i></div><small><?= $pct($K[$k]) ?></small></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr><td>All</td><td class="r"><?= number_format($K['n']) ?></td><td>100%</td></tr></tfoot>
        </table>
        <table>
            <thead><tr><th>Status now</th><th class="r">Cars</th><th style="width:30%">Share</th></tr></thead>
            <tbody>
            <?php foreach ($T as $k => $t): $n = $R['states'][$k]; ?>
                <tr>
                    <td><span class="src" style="--c:<?= $t[1] ?>"><?= $h($t[0]) ?></span></td>
                    <td class="r"><b><?= number_format($n) ?></b></td>
                    <td><div class="share" style="--c:<?= $t[1] ?>"><i style="width:<?= $K['n'] ? round($n / $K['n'] * 100, 1) : 0 ?>%"></i></div><small><?= $pct($n) ?></small></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr><td>All</td><td class="r"><?= number_format($K['n']) ?></td><td>100%</td></tr></tfoot>
        </table>
    </div>

    <h2>Month by month</h2>
    <table>
        <thead><tr>
            <th>Month</th><th class="r">Bought</th><th style="width:16%"></th><th class="r">Change</th>
            <?php foreach ($S as $s): ?><th class="r"><?= $h($s[0]) ?></th><?php endforeach; ?>
            <?php if ($seeCost): ?><th class="r">Landed cost</th><?php endif; ?><th class="r">Sold since</th>
        </tr></thead>
        <tbody>
        <?php foreach ($tr as $i => $m): $b = $before($i); ?>
            <tr<?= $m['ym'] === $f['month'] ? ' class="on"' : '' ?>>
                <td><?= $h($m['label']) ?><?= $m['ym'] === $f['now'] ? ' <small style="display:inline">(so far)</small>' : '' ?></td>
                <td class="r"><b><?= number_format($m['n']) ?></b></td>
                <td><div class="share"><i style="width:<?= round($m['n'] / $tMax * 100, 1) ?>%"></i></div></td>
                <td class="r"><?= $dl($b !== null ? $m['n'] - $b : null) ?></td>
                <?php foreach ($S as $k => $s): ?><td class="r<?= $m[$k] ? '' : ' zero' ?>"><?= number_format($m[$k]) ?></td><?php endforeach; ?>
                <?php if ($seeCost): ?><td class="r"><?= $m['costN'] ? $h(money($m['cost'])) : '<span class="zero">—</span>' ?></td><?php endif; ?>
                <td class="r<?= $m['sold'] ? '' : ' zero' ?>"><?= number_format($m['sold']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr>
            <td>12 months</td><td class="r"><?= number_format($K['t12']) ?></td><td colspan="2"><?= number_format($K['avg12'], 1) ?> a month</td>
            <?php foreach ($S as $k => $s): ?><td class="r"><?= number_format(array_sum(array_column($R['trend'], $k))) ?></td><?php endforeach; ?>
            <?php if ($seeCost): ?><td class="r"><?= $h(money(array_sum(array_column($R['trend'], 'cost')))) ?></td><?php endif; ?>
            <td class="r"><?= number_format(array_sum(array_column($R['trend'], 'sold'))) ?></td>
        </tr></tfoot>
    </table>

    <h2>Every car bought in <?= $h($mon) ?></h2>
    <?php if (!$R['rows']): ?><div class="empty">No car was bought into stock in <?= $h($mon) ?><?= $isNow ? ' yet' : '' ?> for this selection.</div><?php else: ?>
    <table class="reg">
        <thead><tr>
            <th>#</th><th>Entered</th><th>Vehicle</th><th>Plate · chassis</th><th>Source</th><th>Showroom</th><th>Status</th><th>Entered by</th><th class="r">Asking price</th>
            <?php if ($seeCost): ?><th class="r">Landed cost</th><?php endif; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($R['rows'] as $i => $c): $s = $S[$c['source']]; ?>
            <tr>
                <td><?= $i + 1 ?></td>
                <td><?= $h(date('j M', strtotime($c['created_at']))) ?><small><?= $h(date('H:i', strtotime($c['created_at']))) ?></small></td>
                <td><b><?= $h(inCarName($c)) ?></b><small><?= $h(implode(' · ', array_filter([(string)($c['product_id'] ?? ''), (string)($c['color'] ?? '')]))) ?></small></td>
                <td><?= $h($c['registration_number'] ? strtoupper($c['registration_number']) : '—') ?><small><?= $h($c['chassis_number'] ?: '') ?></small></td>
                <td><span class="src" style="--c:<?= $s[2] ?>"><?= $h($s[0]) ?></span><?php if ($c['import_ref'] !== ''): ?><small><?= $h($c['import_ref']) ?></small><?php endif; ?></td>
                <td><?= $h($c['location_name'] ?: '—') ?></td>
                <td><?= $h($label($c['status'])) ?></td>
                <td><?= $h($c['entered_by'] ?: '—') ?></td>
                <td class="r"><?= $c['price'] ? $h(money($c['price'])) : '—' ?></td>
                <?php if ($seeCost): ?><td class="r"><?= $c['cost'] ? $h(money($c['cost'])) : '—' ?></td><?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr>
            <td colspan="8"><?= number_format(count($R['rows'])) ?> car<?= count($R['rows']) === 1 ? '' : 's' ?> bought in <?= $h($mon) ?></td>
            <td class="r"><?= $h(money($K['value'])) ?></td>
            <?php if ($seeCost): ?><td class="r"><?= $h(money($K['cost'])) ?></td><?php endif; ?>
        </tr></tfoot>
    </table>

    <h2>By make and by showroom</h2>
    <div class="two">
        <table>
            <thead><tr><th>Make</th><th class="r">Cars</th><th class="r">Share</th><th class="r">Sold</th><th class="r"><?= $seeCost ? 'Landed cost' : 'Asking' ?></th></tr></thead>
            <tbody>
            <?php foreach ($R['byMake'] as $m): $v = $seeCost ? $m['cost'] : $m['value']; ?>
                <tr><td><?= $h($m['name']) ?></td><td class="r"><b><?= number_format($m['n']) ?></b></td><td class="r"><?= $pct($m['n']) ?></td>
                    <td class="r"><?= number_format($m['sold']) ?></td><td class="r"><?= $v ? $h(inMoney($v)) : '—' ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <table>
            <thead><tr><th>Showroom (now)</th><th class="r">Cars</th><?php foreach ($S as $s): ?><th class="r"><?= $h($s[0]) ?></th><?php endforeach; ?></tr></thead>
            <tbody>
            <?php foreach ($R['byLoc'] as $l): ?>
                <tr><td><?= $h($l['name']) ?></td><td class="r"><b><?= number_format($l['n']) ?></b></td>
                    <?php foreach ($S as $k => $s): ?><td class="r<?= $l[$k] ? '' : ' zero' ?>"><?= number_format($l[$k]) ?></td><?php endforeach; ?></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <div class="notes">
        <p><b>Cars bought</b>: cars entered into the system as our own stock, counted in the month they were entered. Every way in counts: Add Car, a car created from an import, a customer import order on arrival.</p>
        <p><b>Not counted</b>: trade-ins and sale-on-behalf cars (including a trade-in later moved into stock), client cars, and entries later cancelled<?= $K['cancelled'] ? ' (' . number_format($K['cancelled']) . ' this month)' : '' ?>.</p>
        <p><b>Source</b>: <i>Import</i>, came in through Imports; <i>Customer order</i>, imported for a customer from the CRM; <i>Added directly</i>, entered through Add Car. <b>Status</b> is the car's status today.<?php if ($seeCost): ?> <b>Landed cost</b>: purchase, freight, insurance, port charges, duty, clearing, transport, workshop and other costs recorded against the car.<?php endif; ?></p>
    </div>

    <?php rdSignoff((string)($me['name'] ?? ''), ['Checked by (Stock Controller)', 'Approved by (General Manager)']); ?>
    <div class="foot"><span><?= $h($co['name']) ?> · Cars Bought Report · <?= $h($ref) ?></span><span>Generated <?= $h(date('j M Y, H:i', strtotime($now))) ?></span></div>
</main>
</body>
</html>
