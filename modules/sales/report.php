<?php
/**
 * The Sales Report: the sales book for a period, as a formal document on the
 * company's letterhead.
 *
 * Opened from the Sales page's Report button with the period and filters on
 * that page. A4, ready to save as PDF (Download PDF uses the browser's own PDF
 * writer, as every document in the system does) or to print: the letterhead
 * with the company's name, address, phone, e-mail and KRA PIN from Settings;
 * the report's reference, period and who prepared it; a summary with the
 * comparison against the period before; breakdowns by salesperson, payment,
 * month and make; every sale line by line; and a sign-off block. Page numbers
 * run along the foot of each printed page.
 *
 * ?format=csv gives the same figures as a spreadsheet.
 *
 * Costs and profit appear only for those who may see them, and can be left out
 * of a copy meant for outside management.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_sync.php';
require_once __DIR__ . '/_report_data.php';
requireLogin();
if (!canAccess('sales')) {
    http_response_code(403);
    exit('Sales are not open to your account.');
}

$db = getDB();
salesSyncFromLeads($db);
$f = salesFilters($db, $_GET);
$D = salesReport($db, $f);
$K = $D['kpi'];
$P = $D['prev'];

$opts         = isset($_GET['opts']);
$withRegister = $opts ? !empty($_GET['register']) : true;
$withProfit   = salesCanSeeProfit() && ($opts ? !empty($_GET['profit']) : true);
$withSign     = $opts ? !empty($_GET['sign']) : true;

$st = salesStatuses();
$mt = salesMethods();
$me = authUser();
try { $now = (string)$db->query("SELECT NOW()")->fetchColumn(); } catch (\Throwable $e) { $now = date('Y-m-d H:i:s'); }
$ref = 'SLR-' . date('Ymd-Hi', strtotime($now));

// The company, from Settings.
$co      = getSetting('company_name', 'Mascardi');
$contact = function_exists('companyContact') ? companyContact() : ['phone' => getSetting('company_phone', ''), 'email' => getSetting('company_email', '')];
$addr    = array_values(array_filter([trim(getSetting('company_address', '')), trim(getSetting('company_address_2', ''))]));
$pin     = trim(getSetting('company_pin', ''));
$logo    = function_exists('companyLogo') ? companyLogo() : ['exists' => false, 'url' => ''];
$phone   = trim((string)($contact['phone'] ?? ''));
$email   = trim((string)($contact['email'] ?? ''));

// What the filters narrowed it to, in words.
$filterBits = [];
if ($f['status'] !== '') $filterBits[] = 'Payment: ' . ($st[$f['status']][0] ?? $f['status']);
if ($f['method'] !== '') $filterBits[] = 'Method: ' . ($mt[$f['method']] ?? $f['method']);
if ($f['seller'] > 0) {
    try {
        $q = $db->prepare("SELECT name FROM users WHERE id = ?");
        $q->execute([$f['seller']]);
        $filterBits[] = 'Salesperson: ' . ((string)$q->fetchColumn() ?: '#' . $f['seller']);
    } catch (\Throwable $e) {}
}
if ($f['q'] !== '') $filterBits[] = 'Search: "' . $f['q'] . '"';

logActivity('export', 'car_sales', 0, 'Sales report ' . ($_GET['format'] ?? '') . ' for ' . $f['label'] . ($filterBits ? ' (' . implode('; ', $filterBits) . ')' : ''));

/* ── The spreadsheet ──────────────────────────────────────────────────────── */
if (($_GET['format'] ?? '') === 'csv') {
    $name = 'sales-report-' . ($f['from'] ?: 'start') . '-to-' . ($f['to'] ?: date('Y-m-d', strtotime($now))) . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // so Excel reads the accents and the shilling figures right
    fputcsv($out, [$co . ' — Vehicle Sales Report']);
    fputcsv($out, ['Period', $f['label']]);
    if ($filterBits) fputcsv($out, ['Filters', implode('; ', $filterBits)]);
    fputcsv($out, ['Reference', $ref]);
    fputcsv($out, ['Generated', date('j M Y H:i', strtotime($now)) . ' by ' . ($me['name'] ?? '')]);
    fputcsv($out, []);
    $head = ['Sale No.', 'Sale date', 'Make', 'Model', 'Year', 'Registration', 'Chassis', 'Buyer', 'Buyer phone',
             'Payment status', 'Payment method', 'Finance company', 'Sale price (KES)'];
    if ($withProfit) array_push($head, 'Cost (KES)', 'Gross profit (KES)', 'Margin %');
    array_push($head, 'Paid (KES)', 'Balance (KES)', 'Delivered', 'Sold by');
    fputcsv($out, $head);
    foreach ($D['list'] as $s) {
        $profit = $s['cost_price'] !== null ? (float)$s['sale_price'] - (float)$s['cost_price'] : null;
        $row = [$s['sale_number'], $s['sale_date'], $s['make'], $s['model'], $s['year'], $s['registration_number'], $s['chassis_number'],
                $s['buyer_name'], $s['buyer_phone'], $st[$s['payment_status']][0] ?? $s['payment_status'],
                $mt[$s['payment_method']] ?? $s['payment_method'], $s['finance_company'], round((float)$s['sale_price'], 2)];
        if ($withProfit) {
            array_push($row, $s['cost_price'] !== null ? round((float)$s['cost_price'], 2) : '',
                       $profit !== null ? round($profit, 2) : '',
                       ($profit !== null && (float)$s['sale_price'] > 0) ? round($profit / (float)$s['sale_price'] * 100, 1) : '');
        }
        array_push($row, round((float)$s['deposit_amount'], 2), round((float)$s['balance_amount'], 2),
                   $s['delivered_at'] ? substr((string)$s['delivered_at'], 0, 10) : '', $s['sold_by_name'] ?? '');
        fputcsv($out, $row);
    }
    fputcsv($out, []);
    fputcsv($out, ['Totals', count($D['list']) . ' sales', '', '', '', '', '', '', '', '', '', '', round($K['revenue'], 2)]);
    if ($withProfit) fputcsv($out, ['Gross profit', round($K['profit'], 2), 'Margin %', $K['margin'] !== null ? round($K['margin'], 1) : '', 'Costed sales', $K['costed']]);
    fputcsv($out, ['Still owed', round($K['outstanding'], 2)]);
    fclose($out);
    exit;
}

/* ── The document ─────────────────────────────────────────────────────────── */
$h     = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
// For text inside the <style> block (the printed page footer), where HTML
// entities are not decoded: a CSS string, with nothing that could close it.
$cssStr = static fn($v) => str_replace(['\\', '"', "\n", "\r", '<'], ['\\\\', '\\"', ' ', ' ', '\\3C '], (string)$v);
$kes   = static fn(float $v) => 'KES ' . number_format($v);
$pct   = static fn(float $part, float $whole) => $whole > 0 ? number_format($part / $whole * 100, 1) . '%' : '—';
$delta = static function (?array $d): string {
    if (!$d) return '';
    $arrow = $d[1] === 'up' ? '▲' : ($d[1] === 'down' ? '▼' : '•');
    return '<span class="dl ' . $d[1] . '">' . $arrow . ' ' . htmlspecialchars($d[0]) . '</span>';
};

// The paragraph at the top, in plain words.
$story = number_format($K['units']) . ' car' . ($K['units'] === 1 ? ' was' : 's were') . ' sold for ' . $kes($K['revenue']);
if ($P && $P['revenue'] > 0) {
    $chg = ($K['revenue'] - $P['revenue']) / $P['revenue'] * 100;
    $story .= ', ' . (abs($chg) < 0.5 ? 'level with' : number_format(abs($chg), 1) . '% ' . ($chg > 0 ? 'up on' : 'down on')) . ' the previous period (' . $kes($P['revenue']) . ')';
}
$story .= '.';
if ($withProfit && $K['costed'] > 0) {
    $story .= ' Gross profit was ' . $kes($K['profit']) . ($K['margin'] !== null ? ', a ' . number_format($K['margin'], 1) . '% margin' : '')
            . ' on the ' . $K['costed'] . ' sale' . ($K['costed'] === 1 ? '' : 's') . ' with a recorded cost.';
}
if ($K['units'] > 0) $story .= ' The average sale was ' . $kes($K['avg']) . '.';
if ($K['outstanding'] > 0) $story .= ' Buyers still owe ' . $kes($K['outstanding']) . ' on sales from the period.';
if ($D['bySeller']) {
    $top = $D['bySeller'][0];
    $story .= ' The leading salesperson was ' . $top['name'] . ' with ' . (int)$top['units'] . ' car' . ((int)$top['units'] === 1 ? '' : 's') . ' (' . $kes((float)$top['revenue']) . ').';
}

$csvUrl = 'report.php?' . salesFilterQuery($f, ['format' => 'csv', 'opts' => $opts ? 1 : null,
            'register' => $withRegister ? 1 : null, 'profit' => $withProfit ? 1 : null, 'sign' => $withSign ? 1 : null]);
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $h($co) ?> — Vehicle Sales Report — <?= $h($f['label']) ?></title>
<link href="<?= BASE_URL ?>/assets/vendor/inter/inter.css?v=1" rel="stylesheet">
<link href="<?= BASE_URL ?>/assets/vendor/fontawesome/css/all.min.css?v=6.5.0" rel="stylesheet">
<style>
:root { --wine: #7b1d30; --wine-2: #a3324b; --gold: #c8963e; --ink: #1f1418; --ink-2: #5e4a52; --ink-3: #9c8891; --line: #e9dde1; --soft: #faf6f7; }
* { box-sizing: border-box; }
html, body { margin: 0; background: #e7e1e3; color: var(--ink); font-family: Inter, 'Helvetica Neue', Arial, sans-serif; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
body { padding: 76px 0 40px; }

/* The toolbar, on screen only */
.bar { position: fixed; top: 0; left: 0; right: 0; z-index: 10; display: flex; align-items: center; gap: 10px; padding: 12px 20px;
       background: rgba(35, 12, 20, .92); color: #fff; backdrop-filter: blur(12px); box-shadow: 0 6px 24px rgba(0,0,0,.2); }
.bar b { font-size: 14px; } .bar span { font-size: 12px; opacity: .7; }
.bar .sp { flex: 1; }
.bar a, .bar button { display: inline-flex; align-items: center; gap: 8px; height: 38px; padding: 0 16px; border-radius: 10px; border: 1px solid rgba(255,255,255,.22);
       background: rgba(255,255,255,.08); color: #fff; font: 600 13px Inter, sans-serif; text-decoration: none; cursor: pointer; }
.bar .go { background: linear-gradient(135deg, #f3d9a0, #d9ab55); color: #3b0c17; border-color: transparent; }
.tip { max-width: 210mm; margin: 0 auto 14px; font-size: 12px; color: #6b5a61; text-align: center; }

/* The sheet */
.sheet { width: 210mm; min-height: 297mm; margin: 0 auto; background: #fff; padding: 15mm 14mm 16mm; box-shadow: 0 18px 50px rgba(40, 10, 20, .18); font-size: 9.5pt; line-height: 1.5; }

/* Letterhead */
.lh { display: flex; justify-content: space-between; align-items: flex-start; gap: 20px; }
.lh-brand { display: flex; align-items: center; gap: 14px; }
.lh-logo { width: 62px; height: 62px; object-fit: contain; }
.lh-mark { width: 58px; height: 58px; border-radius: 14px; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 22pt; font-weight: 800;
           background: linear-gradient(135deg, var(--wine), var(--wine-2)); }
.lh-name { font-size: 19pt; font-weight: 800; letter-spacing: .04em; color: var(--wine); line-height: 1.05; text-transform: uppercase; }
.lh-tag { font-size: 7.5pt; letter-spacing: .22em; text-transform: uppercase; color: var(--ink-3); margin-top: 4px; }
.lh-contact { text-align: right; font-size: 8.5pt; color: var(--ink-2); line-height: 1.65; }
.lh-contact b { color: var(--ink); font-weight: 700; }
.lh-rule { height: 4px; margin: 12px 0 16px; border-radius: 2px; background: linear-gradient(90deg, var(--wine) 0%, var(--wine-2) 55%, var(--gold) 100%); }

/* Title */
.title { display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; margin-bottom: 12px; }
.title h1 { margin: 0; font-size: 17pt; font-weight: 800; letter-spacing: .02em; color: var(--ink); }
.title p { margin: 2px 0 0; font-size: 10pt; color: var(--ink-2); }
.badge { display: inline-block; padding: 5px 12px; border-radius: 4px; background: var(--wine); color: #fff; font-size: 7.5pt; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; }
.meta { display: grid; grid-template-columns: repeat(3, 1fr); gap: 0; border: 1px solid var(--line); border-radius: 8px; overflow: hidden; margin-bottom: 14px; }
.meta div { padding: 7px 10px; border-right: 1px solid var(--line); border-bottom: 1px solid var(--line); }
.meta div:nth-child(3n) { border-right: 0; }
.meta div:nth-last-child(-n+3) { border-bottom: 0; }
.meta small { display: block; font-size: 6.8pt; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: var(--ink-3); }
.meta b { font-size: 9pt; font-weight: 600; color: var(--ink); }

/* Summary */
h2 { font-size: 10.5pt; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: var(--wine); margin: 16px 0 8px; display: flex; align-items: center; gap: 8px; }
h2::after { content: ''; flex: 1; height: 1px; background: var(--line); }
.story { margin: 0 0 10px; font-size: 9.5pt; color: var(--ink-2); text-align: justify; }
.kpis { display: grid; grid-template-columns: repeat(<?= $withProfit ? 5 : 4 ?>, 1fr); gap: 8px; }
.kpi { border: 1px solid var(--line); border-radius: 8px; padding: 9px 10px; background: var(--soft); border-top: 3px solid var(--k, var(--wine)); }
.kpi small { display: block; font-size: 6.8pt; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: var(--ink-3); }
.kpi b { display: block; font-size: 12.5pt; font-weight: 800; color: var(--ink); margin-top: 2px; white-space: nowrap; }
.kpi em { display: block; font-style: normal; font-size: 7.5pt; color: var(--ink-3); margin-top: 1px; }
.dl { font-size: 7.5pt; font-weight: 700; }
.dl.up { color: #0a7a5a; } .dl.down { color: #b8281f; } .dl.flat { color: var(--ink-3); }

/* Tables */
.two { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
table { width: 100%; border-collapse: collapse; font-size: 8.6pt; }
thead { display: table-header-group; }
th { text-align: left; font-size: 6.8pt; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: #fff; background: var(--wine); padding: 6px 7px; }
th.r, td.r { text-align: right; }
td { padding: 5.5px 7px; border-bottom: 1px solid var(--line); vertical-align: top; color: var(--ink); }
tbody tr:nth-child(even) td { background: var(--soft); }
tr { page-break-inside: avoid; break-inside: avoid; }
tfoot td { font-weight: 800; background: #f3e9ec !important; border-top: 2px solid var(--wine); border-bottom: 0; }
td small { display: block; color: var(--ink-3); font-size: 7.4pt; }
.neg { color: #b8281f; } .pos { color: #0a7a5a; }
.reg td { font-size: 8pt; }
.chip { display: inline-block; padding: 1px 6px; border-radius: 4px; font-size: 7pt; font-weight: 700; }
.c-paid_full { background: #e3f6ef; color: #0a6b52; } .c-partial { background: #fbf1df; color: #8a5a12; }
.c-financed { background: #e8eefc; color: #1c3f9c; } .c-pending { background: #fde8e6; color: #b8281f; }
.empty { padding: 18px; text-align: center; color: var(--ink-3); border: 1px dashed var(--line); border-radius: 8px; }

/* Notes and sign-off */
.notes { margin-top: 12px; padding: 8px 11px; border-left: 3px solid var(--gold); background: #fdf9f1; font-size: 8pt; color: var(--ink-2); }
.notes p { margin: 2px 0; }
.sign { display: grid; grid-template-columns: repeat(3, 1fr); gap: 18px; margin-top: 22px; page-break-inside: avoid; break-inside: avoid; }
.sign div { font-size: 8pt; color: var(--ink-2); }
.sign .ln { height: 34px; border-bottom: 1.2px solid var(--ink); margin-bottom: 5px; display: flex; align-items: flex-end; padding-bottom: 3px; font-weight: 700; color: var(--ink); font-size: 9pt; }
.sign small { display: block; color: var(--ink-3); font-size: 7.2pt; margin-top: 8px; }
.foot { margin-top: 18px; padding-top: 8px; border-top: 1px solid var(--line); display: flex; justify-content: space-between; font-size: 7.4pt; color: var(--ink-3); }

@page {
    size: A4; margin: 13mm 12mm 15mm;
    @bottom-left  { content: "<?= $cssStr($co) ?> · Vehicle Sales Report · <?= $cssStr($ref) ?>"; font: 7pt Inter, sans-serif; color: #9c8891; }
    @bottom-right { content: "Page " counter(page) " of " counter(pages); font: 7pt Inter, sans-serif; color: #9c8891; }
}
@media print {
    html, body { background: #fff; }
    body { padding: 0; }
    .bar, .tip { display: none !important; }
    .sheet { width: auto; min-height: 0; margin: 0; padding: 0; box-shadow: none; }
    .foot { display: none; }
    h2 { page-break-after: avoid; break-after: avoid; }
}
</style>
</head>
<body>

<div class="bar">
    <a href="<?= BASE_URL ?>/modules/sales/index.php?<?= $h(salesFilterQuery($f)) ?>"><i class="fa fa-arrow-left"></i>Back to Sales</a>
    <div class="sp"><b>Vehicle Sales Report</b> <span><?= $h($f['label']) ?></span></div>
    <a href="<?= $h($csvUrl) ?>"><i class="fa fa-file-excel"></i>Spreadsheet</a>
    <button type="button" class="go" onclick="window.print()"><i class="fa fa-file-pdf"></i>Download PDF</button>
</div>
<p class="tip">In the print window choose <b>Save as PDF</b> as the destination. For a clean page, open <b>More settings</b> and untick <b>Headers and footers</b>.</p>

<main class="sheet">

    <header class="lh">
        <div class="lh-brand">
            <?php if (!empty($logo['exists'])): ?>
            <img class="lh-logo" src="<?= $h($logo['url']) ?>" alt="">
            <?php else: ?>
            <span class="lh-mark"><?= $h(mb_strtoupper(mb_substr($co, 0, 1))) ?></span>
            <?php endif; ?>
            <div>
                <div class="lh-name"><?= $h($co) ?></div>
                <div class="lh-tag">Vehicle sales &amp; services</div>
            </div>
        </div>
        <div class="lh-contact">
            <?php foreach ($addr as $a): ?><?= $h($a) ?><br><?php endforeach; ?>
            <?php if ($phone !== ''): ?>Tel: <b><?= $h($phone) ?></b><br><?php endif; ?>
            <?php if ($email !== ''): ?><?= $h($email) ?><br><?php endif; ?>
            <?php if ($pin !== ''): ?>KRA PIN: <b><?= $h($pin) ?></b><?php endif; ?>
        </div>
    </header>
    <div class="lh-rule"></div>

    <div class="title">
        <div>
            <h1>Vehicle Sales Report</h1>
            <p><?= $h($f['label']) ?></p>
        </div>
        <span class="badge"><?= $withProfit ? 'Management · Confidential' : 'Sales summary' ?></span>
    </div>

    <div class="meta">
        <div><small>Reference</small><b><?= $h($ref) ?></b></div>
        <div><small>Period</small><b><?= $h($f['label']) ?></b></div>
        <div><small>Compared with</small><b><?= $P ? $h($f['prevLabel']) : 'No comparison' ?></b></div>
        <div><small>Generated</small><b><?= $h(date('j M Y, H:i', strtotime($now))) ?></b></div>
        <div><small>Prepared by</small><b><?= $h($me['name'] ?? '') ?></b></div>
        <div><small>Filters</small><b><?= $filterBits ? $h(implode('; ', $filterBits)) : 'All sales' ?></b></div>
    </div>

    <h2>Summary</h2>
    <p class="story"><?= $h($story) ?></p>
    <div class="kpis">
        <div class="kpi"><small>Cars sold</small><b><?= number_format($K['units']) ?></b>
            <em><?= $P ? $delta(salesDelta($K['units'], $P['units'])) . ' vs ' . number_format($P['units']) : '&nbsp;' ?></em></div>
        <div class="kpi" style="--k:#2f55c2"><small>Revenue</small><b><?= $h(salesShort($K['revenue'])) ?></b>
            <em><?= $P ? $delta(salesDelta($K['revenue'], $P['revenue'])) . ' vs ' . $h(salesShort($P['revenue'])) : '&nbsp;' ?></em></div>
        <?php if ($withProfit): ?>
        <div class="kpi" style="--k:#12a37f"><small>Gross profit</small><b><?= $h(salesShort($K['profit'])) ?></b>
            <em><?= $K['margin'] !== null ? number_format($K['margin'], 1) . '% margin' : 'No costs recorded' ?></em></div>
        <?php endif; ?>
        <div class="kpi" style="--k:#c8963e"><small>Average sale</small><b><?= $h(salesShort($K['avg'])) ?></b>
            <em><?= $P ? $delta(salesDelta($K['avg'], $P['avg'])) : '&nbsp;' ?></em></div>
        <div class="kpi" style="--k:#e0483e"><small>Still owed</small><b><?= $h(salesShort($K['outstanding'])) ?></b>
            <em><?= (int)$K['pending_delivery'] ?> awaiting delivery</em></div>
    </div>

    <h2>Breakdown</h2>
    <div class="two">
        <div>
            <table>
                <thead><tr><th>Salesperson</th><th class="r">Cars</th><th class="r">Revenue</th><th class="r">Share</th><?php if ($withProfit): ?><th class="r">Profit</th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($D['bySeller'] as $r): ?>
                <tr><td><?= $h($r['name']) ?></td><td class="r"><?= (int)$r['units'] ?></td><td class="r"><?= $h(number_format((float)$r['revenue'])) ?></td>
                    <td class="r"><?= $pct((float)$r['revenue'], $K['revenue']) ?></td>
                    <?php if ($withProfit): ?><td class="r"><?= $h(number_format((float)$r['profit'])) ?></td><?php endif; ?></tr>
                <?php endforeach; ?>
                <?php if (!$D['bySeller']): ?><tr><td colspan="<?= $withProfit ? 5 : 4 ?>" class="r" style="text-align:center;color:#9c8891">No sales</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <div>
            <table>
                <thead><tr><th>Payment status</th><th class="r">Cars</th><th class="r">Revenue</th><th class="r">Balance owed</th></tr></thead>
                <tbody>
                <?php foreach ($D['byStatus'] as $r): ?>
                <tr><td><span class="chip c-<?= $h($r['k']) ?>"><?= $h($st[$r['k']][0] ?? ucwords(str_replace('_', ' ', (string)$r['k']))) ?></span></td>
                    <td class="r"><?= (int)$r['units'] ?></td><td class="r"><?= $h(number_format((float)$r['revenue'])) ?></td>
                    <td class="r"><?= $r['k'] === 'paid_full' ? '—' : $h(number_format((float)$r['balance'])) ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$D['byStatus']): ?><tr><td colspan="4" style="text-align:center;color:#9c8891">No sales</td></tr><?php endif; ?>
                </tbody>
            </table>
            <table style="margin-top:10px">
                <thead><tr><th>Payment method</th><th class="r">Cars</th><th class="r">Revenue</th></tr></thead>
                <tbody>
                <?php foreach ($D['byMethod'] as $r): ?>
                <tr><td><?= $h($mt[$r['k']] ?? ucwords(str_replace('_', ' ', (string)$r['k']))) ?></td><td class="r"><?= (int)$r['units'] ?></td><td class="r"><?= $h(number_format((float)$r['revenue'])) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="two" style="margin-top:12px">
        <div>
            <table>
                <thead><tr><th>Month</th><th class="r">Cars</th><th class="r">Revenue</th><?php if ($withProfit): ?><th class="r">Profit</th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($D['byMonth'] as $r): ?>
                <tr><td><?= $h(date('F Y', strtotime($r['k'] . '-01'))) ?></td><td class="r"><?= (int)$r['units'] ?></td><td class="r"><?= $h(number_format((float)$r['revenue'])) ?></td>
                    <?php if ($withProfit): ?><td class="r"><?= $h(number_format((float)$r['profit'])) ?></td><?php endif; ?></tr>
                <?php endforeach; ?>
                <?php if (!$D['byMonth']): ?><tr><td colspan="<?= $withProfit ? 4 : 3 ?>" style="text-align:center;color:#9c8891">No sales</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <div>
            <table>
                <thead><tr><th>Make</th><th class="r">Cars</th><th class="r">Revenue</th><th class="r">Share</th></tr></thead>
                <tbody>
                <?php foreach ($D['byMake'] as $r): ?>
                <tr><td><?= $h($r['k'] ?: 'Unknown') ?></td><td class="r"><?= (int)$r['units'] ?></td><td class="r"><?= $h(number_format((float)$r['revenue'])) ?></td>
                    <td class="r"><?= $pct((float)$r['units'], (float)$K['units']) ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$D['byMake']): ?><tr><td colspan="4" style="text-align:center;color:#9c8891">No sales</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($withRegister): ?>
    <h2>Sales register</h2>
    <?php if (!$D['list']): ?>
    <div class="empty">No sales in this period.</div>
    <?php else: ?>
    <table class="reg">
        <thead>
            <tr>
                <th style="width:22px">#</th>
                <th>Sale</th>
                <th>Vehicle</th>
                <th>Buyer</th>
                <th>Payment</th>
                <th class="r">Price</th>
                <?php if ($withProfit): ?><th class="r">Profit</th><?php endif; ?>
                <th class="r">Balance</th>
                <th>Sold by</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($D['list'] as $i => $s):
            $profit = $s['cost_price'] !== null ? (float)$s['sale_price'] - (float)$s['cost_price'] : null; ?>
            <tr>
                <td><?= $i + 1 ?></td>
                <td><b><?= $h($s['sale_number']) ?></b><small><?= $h(date('j M Y', strtotime($s['sale_date']))) ?></small></td>
                <td><?= $h(trim($s['year'] . ' ' . $s['make'] . ' ' . $s['model'])) ?>
                    <small><?= $h($s['registration_number'] ? strtoupper((string)$s['registration_number']) : (string)$s['chassis_number']) ?></small></td>
                <td><?= $h($s['buyer_name']) ?><?php if ($s['buyer_phone']): ?><small><?= $h($s['buyer_phone']) ?></small><?php endif; ?></td>
                <td><span class="chip c-<?= $h($s['payment_status']) ?>"><?= $h($st[$s['payment_status']][0] ?? $s['payment_status']) ?></span>
                    <small><?= $h($mt[$s['payment_method']] ?? $s['payment_method']) ?><?= $s['delivered_at'] ? ' · delivered ' . $h(date('j M', strtotime($s['delivered_at']))) : ' · not delivered' ?></small></td>
                <td class="r"><?= $h(number_format((float)$s['sale_price'])) ?></td>
                <?php if ($withProfit): ?>
                <td class="r"><?php if ($profit !== null): ?><span class="<?= $profit >= 0 ? 'pos' : 'neg' ?>"><?= $h(number_format($profit)) ?></span>
                    <small><?= (float)$s['sale_price'] > 0 ? number_format($profit / (float)$s['sale_price'] * 100, 1) . '%' : '' ?></small><?php else: ?><span style="color:#9c8891">—</span><?php endif; ?></td>
                <?php endif; ?>
                <td class="r"><?= $s['payment_status'] !== 'paid_full' && (float)$s['balance_amount'] > 0 ? '<span class="neg">' . $h(number_format((float)$s['balance_amount'])) . '</span>' : '—' ?></td>
                <td><?= $h($s['sold_by_name'] ?? '—') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr>
                <td colspan="5"><?= number_format(count($D['list'])) ?> sale<?= count($D['list']) === 1 ? '' : 's' ?> · totals in KES</td>
                <td class="r"><?= $h(number_format($K['revenue'])) ?></td>
                <?php if ($withProfit): ?><td class="r"><?= $h(number_format($K['profit'])) ?></td><?php endif; ?>
                <td class="r"><?= $h(number_format($K['outstanding'])) ?></td>
                <td></td>
            </tr>
        </tfoot>
    </table>
    <?php endif; ?>
    <?php endif; ?>

    <div class="notes">
        <p>All amounts are in Kenya Shillings. A sale is counted on its sale date; cancelled sales are excluded.</p>
        <?php if ($withProfit): ?>
        <p>Gross profit is the sale price less the recorded cost of the vehicle, worked out only on the <?= (int)$K['costed'] ?> of <?= (int)$K['units'] ?> sales with a cost on file.</p>
        <?php endif; ?>
        <?php if ($P): ?><p>Changes compare with <?= $h($f['prevLabel']) ?>, the period of the same length just before.</p><?php endif; ?>
    </div>

    <?php if ($withSign): ?>
    <div class="sign">
        <div><div class="ln"><?= $h($me['name'] ?? '') ?></div>Prepared by<small>Date: ____________________</small></div>
        <div><div class="ln"></div>Checked by (Finance)<small>Date: ____________________</small></div>
        <div><div class="ln"></div>Approved by (General Manager)<small>Date: ____________________</small></div>
    </div>
    <?php endif; ?>

    <div class="foot">
        <span><?= $h($co) ?> · Vehicle Sales Report · <?= $h($ref) ?></span>
        <span><?= $withProfit ? 'Confidential: for management use' : 'Generated ' . $h(date('j M Y', strtotime($now))) ?></span>
    </div>
</main>
<?php if (!empty($_GET['print'])): ?>
<script>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 300); });</script>
<?php endif; ?>
</body>
</html>
