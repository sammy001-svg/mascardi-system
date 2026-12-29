<?php
/**
 * A stock count sheet, on the company's letterhead: the list a branch counts
 * its vehicles and keys against, one table per floor, with a box to tick for
 * the car and one for its keys, room for what was found that is not listed,
 * and the counters' sign-off.
 *
 * Opened from Vehicle stock > Count sheets. Saved as PDF through the
 * browser's own PDF writer, as every document in the system is, or printed;
 * ?format=csv gives the same list as a spreadsheet. ?print=1 opens the print
 * window as soon as the sheet has loaded.
 *
 *   ?sheet=sv | b1 | b3   one of the three sheets (see _count_sheets.php)
 *   ?sheet=loc-<id>       any single location, with its floors
 *   ?date=YYYY-MM-DD      the count date printed on the sheet (today)
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once BASE_PATH . '/includes/report_doc.php';
require_once __DIR__ . '/_count_sheets.php';
requireLogin();
canAccess('cars') || redirect(BASE_URL . '/index.php');

$db       = getDB();
$me       = authUser();
$locs     = scLocations($db);
$sheets   = scLoad($locs);
$onlyLoc  = supervisorLocationId();
$canSetup = canWrite('cars');
$h        = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

/* ── Which sheet ─────────────────────────────────────────────────────────── */
$pick = (string)($_GET['sheet'] ?? '');
if (preg_match('/^loc-(\d+)$/', $pick, $mm) && isset($locs[(int)$mm[1]])) {
    $L = $locs[(int)$mm[1]];
    $sheet = ['key'   => 'loc-' . $L['id'],
              'name'  => $L['name'] . ' Keys and Car Count',
              'title' => 'Keys & Car Count',
              'place' => $L['parent_name'] ? $L['parent_name'] . ' · ' . $L['name'] : $L['name'],
              'locs'  => [$L['id']]];
} else {
    $sheet = $sheets[$pick] ?? reset($sheets);
}
$ids = scResolve($sheet['locs'], $locs, $onlyLoc);

/* ── The date (the database's: PHP runs UTC, the yard runs Nairobi time) ─── */
try {
    [$today, $nowTxt] = $db->query("SELECT CURDATE(), DATE_FORMAT(NOW(), '%d %b %Y %H:%i')")->fetch(PDO::FETCH_NUM);
} catch (\Throwable $e) {
    $today = date('Y-m-d'); $nowTxt = date('d M Y H:i');
}
$date = (string)($_GET['date'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) $date = (string)$today;
$dt = new DateTimeImmutable($date);

/* ── The vehicles, floor by floor ────────────────────────────────────────── */
$cars    = scCars($db, $ids);
$keys    = scKeys($db, array_map('intval', array_column($cars, 'id')));
$byFloor = array_fill_keys($ids, []);
foreach ($cars as $c) $byFloor[(int)$c['location_id']][] = $c;
$keysOn  = fn(array $list) => array_sum(array_map(fn($c) => $keys[(int)$c['id']]['n'] ?? 0, $list));
$total      = count($cars);
$keysOnFile = $keysOn($cars);
$branches   = array_values(array_unique(array_filter(array_map(fn($id) => scBranch($locs, $id), $ids))));
$ref        = 'SC-' . strtoupper(preg_replace('/[^a-z0-9]/i', '', $sheet['key'])) . '-' . $dt->format('ymd');
$co         = rdCompany();
$fileName   = trim(preg_replace('/[^A-Za-z0-9 ._&-]/', '', $sheet['name'])) . ' ' . $dt->format('d.m.y');

$reg = static fn(array $c) => trim((string)$c['registration_number']) !== '' ? strtoupper(trim((string)$c['registration_number'])) : '';

/* ── As a spreadsheet ────────────────────────────────────────────────────── */
if (($_GET['format'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fileName . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [$co['name'] . ' — ' . $sheet['name']]);
    fputcsv($out, ['Count date', $dt->format('d M Y'), 'Reference', $ref, 'Printed', $nowTxt]);
    fputcsv($out, []);
    fputcsv($out, ['#', 'Location', 'Floor', 'Car make', 'Model', 'Year', 'Colour', 'Reg. no.', 'Chassis no.', 'MSC no.',
                   'Notes', 'Keys on file', 'Count', 'Car seen', 'Keys held', 'Remarks']);
    $i = 0;
    foreach ($ids as $fid) {
        foreach ($byFloor[$fid] as $c) {
            $k = $keys[(int)$c['id']] ?? null;
            fputcsv($out, [++$i, scBranch($locs, $fid), $locs[$fid]['name'], $c['make'], $c['model'], $c['year'],
                           ucfirst((string)$c['color']), $reg($c), $c['chassis_number'], $c['product_id'],
                           implode(', ', array_column(scFlags($c), 0)), $k ? $k['n'] : '', 1, '', '', '']);
        }
    }
    fputcsv($out, ['', 'Grand total', '', '', '', '', '', '', '', '', '', $keysOnFile, $total]);
    fclose($out);
    exit;
}

$qs = fn(array $over = []) => 'count_sheet.php?' . http_build_query(array_merge(['sheet' => $sheet['key'], 'date' => $date], $over));
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $h($fileName) ?></title>
<link href="<?= BASE_URL ?>/assets/vendor/inter/inter.css?v=1" rel="stylesheet">
<link href="<?= BASE_URL ?>/assets/vendor/fontawesome/css/all.min.css?v=6.5.0" rel="stylesheet">
<?= rdStyles($co['name'] . ' · ' . $sheet['name'] . ' · ' . $dt->format('d M Y') . ' · ' . $ref) ?>
<style>
/* The sheet's own: the picker in the bar, the tick boxes, the floor tables. */
body { padding-top: 84px; }
.bar { flex-wrap: wrap; row-gap: 8px; }
.bar form { display: flex; gap: 6px; align-items: center; margin: 0; }
.bar select, .bar input[type=date] {
    height: 38px; border-radius: 10px; border: 1px solid rgba(255,255,255,.22); background: rgba(255,255,255,.08);
    color: #fff; padding: 0 10px; font: 600 13px Inter, sans-serif; color-scheme: dark; max-width: 300px;
}
.bar select option, .bar select optgroup { color: #0f172a; background: #fff; }
@media (max-width: 1180px) { body { padding-top: 140px; } }
h2 small { font-size: 8pt; font-weight: 600; letter-spacing: 0; text-transform: none; color: var(--ink-3); }
.cnt td { padding: 5px 6px; vertical-align: middle; }
.cnt td.mk { font-weight: 700; }
.cnt td.n { color: var(--ink-3); font-size: 7.8pt; text-align: center; }
.cnt small .chip { margin-right: 3px; }
.bx { display: inline-block; width: 12px; height: 12px; border: 1.4px solid var(--ink); border-radius: 2px; vertical-align: middle; background: #fff; }
td.c small { margin-top: 2px; }
.chip.warn { background: #fff4e0; color: #8a5300; }
.chip.info { background: #eaf1ff; color: #1c3f9c; }
.fill { display: inline-block; min-width: 34px; border-bottom: 1px solid var(--ink-2); height: 12px; vertical-align: bottom; }
.wr { height: 20px; }
.grand { display: flex; align-items: center; gap: 14px; margin-top: 12px; padding: 9px 13px; border: 2px solid var(--wine); border-radius: 8px; page-break-inside: avoid; break-inside: avoid; }
.grand span { font-size: 7.4pt; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: var(--ink-3); }
.grand b { font-size: 13pt; font-weight: 800; color: var(--wine); }
.grand em { margin-left: auto; font-style: normal; font-size: 8.5pt; color: var(--ink-2); }
.blank td { height: 22px; }
.floor { break-inside: auto; }
</style>
</head>
<body>

<div class="bar">
    <a href="<?= BASE_URL ?>/modules/cars/index.php"><i class="fa fa-arrow-left"></i>Vehicle stock</a>
    <div class="sp"><b><?= $h($sheet['name']) ?></b> <span><?= number_format($total) ?> vehicle<?= $total === 1 ? '' : 's' ?> · <?= count($ids) ?> floor<?= count($ids) === 1 ? '' : 's' ?></span></div>
    <form method="GET" action="count_sheet.php">
        <select name="sheet" onchange="this.form.submit()" aria-label="Sheet">
            <optgroup label="Count sheets">
                <?php foreach ($sheets as $k => $s): ?>
                <option value="<?= $h($k) ?>"<?= $sheet['key'] === $k ? ' selected' : '' ?>><?= $h($s['name']) ?></option>
                <?php endforeach; ?>
            </optgroup>
            <optgroup label="One location">
                <?php foreach ($locs as $l):
                    if ($onlyLoc && $l['id'] !== $onlyLoc && $l['parent_id'] !== $onlyLoc) continue; ?>
                <option value="loc-<?= (int)$l['id'] ?>"<?= $sheet['key'] === 'loc-' . $l['id'] ? ' selected' : '' ?>><?= $h(($l['parent_name'] ? $l['parent_name'] . ' › ' : '') . $l['name']) ?></option>
                <?php endforeach; ?>
            </optgroup>
        </select>
        <input type="date" name="date" value="<?= $h($date) ?>" onchange="this.form.submit()" aria-label="Count date">
    </form>
    <a href="<?= $h($qs(['format' => 'csv'])) ?>"><i class="fa fa-file-excel"></i>Spreadsheet</a>
    <?php if ($canSetup): ?><a href="<?= BASE_URL ?>/modules/cars/count_sheets.php"><i class="fa fa-sliders"></i>Set up</a><?php endif; ?>
    <button type="button" class="go" onclick="window.print()"><i class="fa fa-file-pdf"></i>Download PDF</button>
</div>
<p class="tip">In the print window choose <b>Save as PDF</b> as the destination, or your printer. For a clean page, open <b>More settings</b> and untick <b>Headers and footers</b>.</p>

<main class="sheet">
    <?php rdLetterhead($co); ?>

    <div class="title">
        <div>
            <h1><?= $h($sheet['title']) ?></h1>
            <p><?= $h($sheet['place']) ?></p>
        </div>
        <span class="badge"><?= $h($dt->format('d M Y')) ?></span>
    </div>

    <div class="meta">
        <div><small>Location</small><b><?= $h($branches ? implode(', ', $branches) : '—') ?></b></div>
        <div><small>Floors</small><b><?= count($ids) ?></b></div>
        <div><small>Count date</small><b><?= $h($dt->format('l, d F Y')) ?></b></div>
        <div><small>Vehicles on record</small><b><?= number_format($total) ?></b></div>
        <div><small>Keys on file</small><b><?= number_format($keysOnFile) ?></b></div>
        <div><small>Reference</small><b><?= $h($ref) ?></b></div>
        <div><small>Printed by</small><b><?= $h($me['name'] ?? '—') ?></b></div>
        <div><small>Printed on</small><b><?= $h($nowTxt) ?></b></div>
        <div><small>Time of count</small><b><span class="fill" style="min-width:90px"></span></b></div>
    </div>

    <?php if (!$ids): ?>
    <div class="empty">
        This sheet has no floors yet.
        <?php if ($canSetup): ?>Choose them under <b>Vehicle stock › Count sheets › Set up the sheets</b>.<?php endif; ?>
    </div>
    <?php else: ?>

    <?php if (count($ids) > 1): ?>
    <h2>Summary by floor</h2>
    <table>
        <thead><tr><th>Floor</th><th>Location</th><th class="c">On record</th><th class="c">Keys on file</th>
            <th class="c">Cars counted</th><th class="c">Keys counted</th><th class="c">Difference</th></tr></thead>
        <tbody>
        <?php foreach ($ids as $fid): $list = $byFloor[$fid]; ?>
            <tr class="wr">
                <td><b><?= $h($locs[$fid]['name']) ?></b></td>
                <td><?= $h(scBranch($locs, $fid)) ?></td>
                <td class="c"><?= count($list) ?></td>
                <td class="c"><?= $keysOn($list) ?></td>
                <td class="c"><span class="fill"></span></td>
                <td class="c"><span class="fill"></span></td>
                <td class="c"><span class="fill"></span></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td colspan="2">Grand total</td><td class="c"><?= number_format($total) ?></td><td class="c"><?= number_format($keysOnFile) ?></td>
            <td class="c"><span class="fill"></span></td><td class="c"><span class="fill"></span></td><td class="c"><span class="fill"></span></td></tr></tfoot>
    </table>
    <?php endif; ?>

    <?php $row = 0; foreach ($ids as $fid): $list = $byFloor[$fid]; $fk = $keysOn($list); ?>
    <section class="floor">
        <h2><?= $h($locs[$fid]['name']) ?> <small><?= $h(scBranch($locs, $fid)) ?> · <?= count($list) ?> vehicle<?= count($list) === 1 ? '' : 's' ?></small></h2>
        <?php if (!$list): ?>
        <div class="empty">No vehicles on record on this floor. Write any you find in the table at the end.</div>
        <?php else: ?>
        <table class="cnt">
            <thead><tr>
                <th style="width:5%" class="c">#</th>
                <th style="width:14%">Car make</th>
                <th style="width:28%">Model</th>
                <th style="width:10%">Colour</th>
                <th style="width:17%">Reg. / Chassis</th>
                <th style="width:6%" class="c">Car</th>
                <th style="width:8%" class="c">Keys</th>
                <th>Remarks</th>
            </tr></thead>
            <tbody>
            <?php foreach ($list as $c):
                $k = $keys[(int)$c['id']] ?? null;
                $plate = $reg($c);
                $sub = array_filter([$c['year'] ? (string)$c['year'] : '', $c['product_id'] ? (string)$c['product_id'] : '']); ?>
                <tr>
                    <td class="n"><?= ++$row ?></td>
                    <td class="mk"><?= $h($c['make']) ?></td>
                    <td><?= $h($c['model']) ?>
                        <?php if ($sub || scFlags($c)): ?><small><?php foreach (scFlags($c) as [$fl, $ft]): ?><span class="chip <?= $h($ft) ?>"><?= $h($fl) ?></span><?php endforeach; ?><?= $h(implode(' · ', $sub)) ?></small><?php endif; ?>
                    </td>
                    <td><?= $h(ucfirst((string)$c['color']) ?: '—') ?></td>
                    <td><?php if ($plate !== ''): ?><b><?= $h($plate) ?></b><?php else: ?><span style="color:var(--ink-3)">Unregistered</span><?php endif; ?>
                        <?php if (trim((string)$c['chassis_number']) !== ''): ?><small><?= $h($c['chassis_number']) ?></small><?php endif; ?></td>
                    <td class="c"><span class="bx"></span></td>
                    <td class="c"><span class="bx"></span>
                        <?php if ($k && $k['missing'] > 0): ?><small class="neg"><?= $k['missing'] ?> missing</small>
                        <?php elseif ($k && $k['away'] > 0): ?><small><?= $k['away'] ?> out</small>
                        <?php elseif ($k): ?><small><?= $k['n'] ?> on file</small><?php endif; ?>
                    </td>
                    <td></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr>
                <td colspan="5">Total · <?= $h($locs[$fid]['name']) ?></td>
                <td class="c"><?= count($list) ?></td>
                <td class="c"><?= $fk ?: '' ?></td>
                <td style="font-weight:600">Counted: <span class="fill"></span> cars, <span class="fill"></span> keys</td>
            </tr></tfoot>
        </table>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>

    <div class="grand">
        <span>Grand total</span>
        <b><?= number_format($total) ?> vehicle<?= $total === 1 ? '' : 's' ?></b>
        <em><?= number_format($keysOnFile) ?> key<?= $keysOnFile === 1 ? '' : 's' ?> on file · <?= count($ids) ?> floor<?= count($ids) === 1 ? '' : 's' ?></em>
    </div>

    <h2>Found but not on this sheet</h2>
    <table>
        <thead><tr><th style="width:18%">Floor</th><th style="width:28%">Make &amp; model</th><th style="width:11%">Colour</th>
            <th style="width:18%">Reg. / Chassis</th><th style="width:7%" class="c">Keys</th><th>Remarks</th></tr></thead>
        <tbody>
        <?php for ($i = 0; $i < 4; $i++): ?><tr class="blank"><td></td><td></td><td></td><td></td><td class="c"><span class="bx"></span></td><td></td></tr><?php endfor; ?>
        </tbody>
    </table>
    <?php endif; ?>

    <div class="notes">
        <p><b>How to count.</b> Tick <b>Car</b> for every vehicle seen on the floor and <b>Keys</b> when its key is in the key box.
           Where a vehicle or a key is not there, say where it is under Remarks (with a driver, at a vendor, with finance).
           Write any vehicle found that is not listed in the table above.</p>
        <p>Listed: the stock, trade-in and sale-on-behalf vehicles recorded at these floors that are not delivered or sold,
           as the system held them at <?= $h($nowTxt) ?>. Client cars in for service are not listed.
           Keys on file are from the key register.</p>
    </div>

    <div class="sign">
        <div><div class="ln"></div>Counted by<small>Name: ________________________</small><small>Date: ________________________</small></div>
        <div><div class="ln"></div>Verified by<small>Name: ________________________</small><small>Date: ________________________</small></div>
        <div><div class="ln"></div>Approved by (Manager)<small>Name: ________________________</small><small>Date: ________________________</small></div>
    </div>

    <div class="foot">
        <span><?= $h($co['name']) ?> · <?= $h($sheet['name']) ?> · Printed <?= $h($nowTxt) ?> by <?= $h($me['name'] ?? '') ?></span>
        <span><?= $h($ref) ?></span>
    </div>
</main>

<?php if (($_GET['print'] ?? '') === '1'): ?>
<script>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 350); });</script>
<?php endif; ?>
</body>
</html>
