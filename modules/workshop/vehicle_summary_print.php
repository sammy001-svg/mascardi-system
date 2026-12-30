<?php
/**
 * The Vehicle Summary Report as a company document.
 *
 *   ?format=pdf   a PDF file, written directly (includes/pdf_report.php), so
 *                 "Download PDF" downloads a file rather than opening a print
 *                 window: the company's masthead, the headline figures, the
 *                 vehicle and the visit, Expenses (LPOs and suppliers),
 *                 Incomes (invoices) and the result.
 *   otherwise     the same on an A4 page on the letterhead (includes/
 *                 report_doc.php), to print and sign; ?print=1 opens the print
 *                 window by itself.
 *
 * The visit is the one vehicle_summary.php shows, from the same query string.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/report_doc.php';
require_once __DIR__ . '/../../includes/pdf_report.php';
require_once __DIR__ . '/_reports.php';
require_once __DIR__ . '/_vehicle_summary.php';
requireLogin();
if (!vsCanSee()) {
    http_response_code(403);
    exit('The vehicle summaries are not open to your account.');
}

$db = getDB();
$S  = vsSummary($db, $_GET);
if (!$S) {
    setFlash('error', 'That vehicle summary could not be found.');
    redirect(BASE_URL . '/modules/workshop/reports.php?report=vehicles');
}
$V = $S['visit']; $D = $S['data']; $H = $S['head']; $t = $D['t'];
$q      = vsQuery($V);
$me     = authUser();
$now    = (string)$db->query('SELECT NOW()')->fetchColumn();
$today  = substr($now, 0, 10);
$co     = rdCompany();
$hasInv = (bool)$D['invoices'];
$money  = static fn(float $v): string => number_format($v, 2);
$client = $H['client'] !== '' ? $H['client'] : 'Walk-in client';
$vehicle = $H['vehicle'] !== '' ? $H['vehicle'] : 'Vehicle';
$invStatus = static fn(array $i): array => vsInvoiceStatus($i, $today);
$lists = static fn(array $rows, string $k): string => $rows ? vsList($rows, $k) : '—';
$pdfMode = ($_GET['format'] ?? '') === 'pdf';

logActivity('export', 'workshop', null, 'Vehicle summary ' . $H['ref'] . ' (' . trim($vehicle . ' ' . $H['reg']) . ') as ' . ($pdfMode ? 'PDF' : 'printable document'));

/* ── The PDF file ─────────────────────────────────────────────────────────── */
if ($pdfMode) {
    $logo = companyLogo();
    vsPdf($S, [
        'company'   => $co,
        'generated' => 'Generated ' . date('j M Y, H:i', strtotime($now)) . ' by ' . ($me['name'] ?? 'the system'),
        'author'    => (string)($me['name'] ?? ''),
        'logo'      => $logo['exists'] ? $logo['file'] : BASE_PATH . '/assets/images/brand/wordmark.png',
        'today'     => $today,
    ])->send(vsPdfName($H));
    exit;
}

/* ── The A4 document ──────────────────────────────────────────────────────── */
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$chip = static fn(string $tone): string => in_array($tone, ['good'], true) ? 'ok' : (in_array($tone, ['critical', 'serious'], true) ? 'bad' : 'mute');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Vehicle Summary <?= $h($H['ref']) ?> <?= $h($H['reg']) ?></title>
<link href="<?= BASE_URL ?>/assets/vendor/inter/inter.css?v=1" rel="stylesheet">
<link href="<?= BASE_URL ?>/assets/vendor/fontawesome/css/all.min.css?v=6.5.0" rel="stylesheet">
<?= rdStyles($co['name'] . ' · Vehicle Summary Report · ' . $H['ref']) ?>
<style>
.ledger td { font-size: 9pt; }
.ledger tr.sec td { background: #fff !important; font-size: 8pt; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--wine);
                    border-bottom: 1.5px solid var(--wine); padding-top: 12px; }
.ledger tr.tot td { font-weight: 800; background: #eff6ff !important; }
.ledger tr.none td { color: var(--ink-3); font-style: italic; }
.result { margin-top: 12px; display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 11px 14px; border-radius: 8px;
          background: #e3f6ef; border: 1px solid #b7e4d2; color: #0a6b52; }
.result.loss { background: #fde8e6; border-color: #f5c2bc; color: #b8281f; }
.result.open { background: var(--soft); border-color: var(--line); color: var(--ink-2); }
.result b { font-size: 13pt; font-weight: 800; }
.result span { font-size: 9pt; font-weight: 700; }
.result small { display: block; font-size: 7.5pt; font-weight: 600; opacity: .85; }
.netline { margin: 6px 2px 0; font-size: 8pt; color: var(--ink-2); }
</style>
</head>
<body>

<div class="bar">
    <a href="vehicle_summary.php?<?= $h($q) ?>"><i class="fa fa-arrow-left"></i>Back to the summary</a>
    <div class="sp"><b>Vehicle Summary Report</b> <span><?= $h($H['ref']) ?> · <?= $h(trim($vehicle . ' ' . $H['reg'])) ?></span></div>
    <a href="vehicle_summary_print.php?<?= $h($q) ?>&amp;format=pdf"><i class="fa fa-file-pdf"></i>Download PDF</a>
    <button type="button" class="go" onclick="window.print()"><i class="fa fa-print"></i>Print</button>
</div>
<p class="tip">Print this page to sign it, or use <b>Download PDF</b> for the file. When printing, open <b>More settings</b> and untick <b>Headers and footers</b> for a clean page.</p>

<main class="sheet">
    <?php rdLetterhead($co); ?>

    <div class="title">
        <div>
            <h1>Vehicle Summary Report</h1>
            <p><?= $h($vehicle) ?><?= $H['reg'] !== '' ? ' · ' . $h($H['reg']) : '' ?> · <?= $h($client) ?></p>
        </div>
        <span class="badge">Workshop · Confidential</span>
    </div>

    <div class="meta">
        <div><small>Reference</small><b><?= $h($H['ref']) ?></b></div>
        <div><small>Vehicle</small><b><?= $h($vehicle) ?></b></div>
        <div><small>Registration · chassis</small><b><?= $h($H['reg'] ?: '—') ?><?= $H['chassis'] !== '' ? ' · ' . $h($H['chassis']) : '' ?></b></div>
        <div><small>Client</small><b><?= $h($client) ?><?= $H['phone'] !== '' ? ' · ' . $h($H['phone']) : '' ?></b></div>
        <div><small>Service booking</small><b><?= $H['booking'] ? $h($H['booking']['booking_number']) . ' · ' . $h(date('j M Y', strtotime((string)($H['booking']['booking_date'] ?: $H['booking']['created_at'])))) : $h($H['scope']) ?></b></div>
        <div><small>CS assessment</small><b><?= $h($lists($D['cs'], 'assessment_number')) ?></b></div>
        <div><small>Job card</small><b><?= $h($lists($D['jobs'], 'job_number')) ?></b></div>
        <div><small>Status</small><b><?= $h($D['status']['label']) ?></b></div>
        <div><small>Prepared</small><b><?= $h(date('j M Y, H:i', strtotime($now))) ?></b></div>
    </div>

    <h2>Summary</h2>
    <div class="kpis" style="--n:4">
        <div class="kpi" style="--k:#12a37f"><small>Income</small><b>KES <?= number_format($t['income']) ?></b><em><?= $h(wkrPlural(count($D['invoices']), 'invoice')) ?></em></div>
        <div class="kpi" style="--k:#ea580c"><small>Expenses</small><b>KES <?= number_format($t['expense']) ?></b><em><?= $h(wkrPlural(count($D['lpos']), 'LPO')) ?></em></div>
        <div class="kpi" style="--k:<?= !$hasInv ? '#94a3b8' : ($t['profit'] < 0 ? '#dc2626' : '#2563eb') ?>"><small><?= $hasInv && $t['profit'] < 0 ? 'Loss' : 'Profit' ?></small>
            <b><?= $hasInv ? 'KES ' . number_format($t['profit']) : '—' ?></b><em><?= $hasInv ? ($t['margin'] !== null ? 'margin ' . number_format($t['margin'] * 100, 1) . '%' : '&nbsp;') : 'not yet invoiced' ?></em></div>
        <div class="kpi" style="--k:<?= $t['balance'] > 0.5 ? '#f59e0b' : '#12a37f' ?>"><small>Balance due</small><b>KES <?= number_format($t['balance']) ?></b><em>KES <?= number_format($t['collected']) ?> collected</em></div>
    </div>

    <h2>Vehicle summary</h2>
    <table class="ledger">
        <thead><tr><th style="width:50%">Item</th><th>Date</th><th>Status</th><th class="r">Amount (KES)</th></tr></thead>
        <tbody>
            <tr class="sec"><td colspan="4">Expenses</td></tr>
            <?php if (!$D['lpos']): ?><tr class="none"><td colspan="4">No LPO has been raised for this car.</td></tr><?php endif; ?>
            <?php foreach ($D['lpos'] as $l): [$sl, $st] = wkrLpoStatus((string)$l['status']); ?>
            <tr><td><b><?= $h($l['lpo_number']) ?></b> · <?= $h($l['supplier']) ?></td>
                <td><?= $h(date('j M Y', strtotime((string)$l['date']))) ?></td>
                <td><span class="chip <?= $chip($st) ?>"><?= $h($sl) ?></span></td>
                <td class="r"><?= $money((float)$l['total']) ?></td></tr>
            <?php endforeach; ?>
            <tr class="tot"><td colspan="3">Total expenses</td><td class="r"><?= $money($t['expense']) ?></td></tr>

            <tr class="sec"><td colspan="4">Incomes</td></tr>
            <?php if (!$D['invoices']): ?><tr class="none"><td colspan="4">No invoice has been raised for this car yet.</td></tr><?php endif; ?>
            <?php foreach ($D['invoices'] as $i): [$il, $it] = $invStatus($i); ?>
            <tr><td><b><?= $h($i['invoice_number']) ?></b><?php if ((float)$i['amount_paid'] > 0 && $i['status'] !== 'paid'): ?><small>KES <?= $money((float)$i['amount_paid']) ?> paid</small><?php endif; ?></td>
                <td><?= $h(date('j M Y', strtotime((string)$i['date']))) ?></td>
                <td><span class="chip <?= $chip($it) ?>"><?= $h($il) ?></span></td>
                <td class="r">KES <?= $money((float)$i['total']) ?></td></tr>
            <?php endforeach; ?>
            <tr class="tot"><td colspan="3">Total income</td><td class="r">KES <?= $money($t['income']) ?></td></tr>
        </tbody>
    </table>

    <div class="result <?= !$hasInv ? 'open' : ($t['profit'] < 0 ? 'loss' : '') ?>">
        <span><?= $hasInv && $t['profit'] < 0 ? 'Loss' : 'Profit' ?> (income less expenses)
            <small><?= $hasInv ? ($t['margin'] !== null ? 'Margin ' . number_format($t['margin'] * 100, 1) . '% of income' : '') : 'Not yet invoiced' ?></small></span>
        <b>KES <?= $money($t['profit']) ?></b>
    </div>
    <p class="netline">Net of VAT: income KES <?= $money($t['income_net']) ?> · expenses KES <?= $money($t['expense_net']) ?> · profit KES <?= $money($t['profit_net']) ?></p>

    <div class="notes">
        <p><b>Expenses</b> are the LPOs raised for this <?= $V['whole_car'] ? 'vehicle' : 'visit' ?>'s job cards, quotations and parts requests; <b>income</b> is the invoices raised for them. Cancelled LPOs and invoices are not counted.</p>
        <p>Amounts are document totals including VAT, as printed on the documents.<?php if ($D['quotations']): ?> Quoted for reference: <?= $h($lists($D['quotations'], 'quotation_number')) ?> (KES <?= $money($t['quoted']) ?>); a quotation is not income until it is invoiced.<?php endif; ?></p>
    </div>

    <?php rdSignoff((string)($me['name'] ?? ''), ['Checked by (Workshop Manager)', 'Approved by (General Manager)']); ?>
    <div class="foot"><span><?= $h($co['name']) ?> · Vehicle Summary Report · <?= $h($H['ref']) ?></span><span>Prepared <?= $h(date('j M Y, H:i', strtotime($now))) ?></span></div>
</main>
<?php if (!empty($_GET['print'])): ?>
<script>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 300); });</script>
<?php endif; ?>
</body>
</html>
