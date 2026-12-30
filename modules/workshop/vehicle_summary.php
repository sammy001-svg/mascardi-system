<?php
/**
 * Step 9: the Vehicle Summary Report.
 *
 * When a car's quotation, LPOs and invoice are done, its file is closed here:
 * every LPO raised for it as an expense, with its supplier; every invoice as
 * income; and income less expenses, the profit on the car. Opened from the
 * workshop's rail with whatever the page knew (?booking_id=, ?cs_id=,
 * ?job_id=, ?quotation_id=, ?invoice_id=, ?car_id=), and followed up to the
 * whole visit; see vsResolve() in _vehicle_summary.php.
 *
 * Printable and downloadable as a company document (vehicle_summary_print.php:
 * a real PDF file, or the A4 page to print). Every CS car's summary, for a
 * period, is the Workshop Reports' Vehicle Summaries (step 10).
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_reports.php';
require_once __DIR__ . '/_vehicle_summary.php';
requireLogin();

if (!vsCanSee()) {
    setFlash('error', 'The vehicle summaries are not open to your account.');
    redirect(BASE_URL . '/index.php');
}
$db = getDB();
$S  = vsSummary($db, $_GET);
if (!$S) {
    setFlash('error', 'That vehicle summary could not be found. Open it from a booking, CS, job card, quotation, LPO or invoice, or from the Vehicle Summaries report.');
    redirect(BASE_URL . '/modules/workshop/reports.php?report=vehicles');
}
// A summary is the workshop's page: open it in the workshop.
wkEnterWorkspace();

$V = $S['visit']; $D = $S['data']; $H = $S['head']; $t = $D['t'];
$q     = vsQuery($V);
$today = (string)$db->query('SELECT CURDATE()')->fetchColumn();
$kes   = static fn(float $v, int $d = 2): string => 'KES ' . number_format($v, $d);
$last  = static fn(array $rows, string $k): int => (int)($rows ? end($rows)[$k] : 0);

// The rail: every step behind this one links back to its record.
$ctx = wfContext([
    'client_id'           => $H['client_id'],
    'car_id'              => $H['car_id'],
    'booking_id'          => (int)($H['booking']['id'] ?? 0),
    'quick_assessment_id' => (int)($D['cs'][0]['id'] ?? 0),
    'assessment_id'       => (int)($D['assessments'][0]['id'] ?? 0),
    'job_id'              => (int)($D['jobs'][0]['id'] ?? 0),
    'quotation_id'        => $last($D['quotations'], 'id'),
    'lpo_id'              => $last($D['lpos'], 'id'),
    'invoice_id'          => $last($D['invoices'], 'id'),
]);

$invStatus = static fn(array $i): array => vsInvoiceStatus($i, $today);
$hasInv   = (bool)$D['invoices'];
$resultCls = !$hasInv ? 'open' : ($t['profit'] < 0 ? 'loss' : '');

$pageTitle  = 'Vehicle Summary · ' . ($H['reg'] ?: $H['ref']);
$pageStyles = ['vehicle_summary.css'];
include __DIR__ . '/../../includes/header.php';

wfRail(9, $ctx, null, [], true);
?>
<div class="vs">

    <section class="wk-card vs-head">
        <div class="vs-head-main">
            <span class="vs-kicker"><i class="fa fa-file-contract" aria-hidden="true"></i>Step 9 · Vehicle Summary Report</span>
            <h1><?= e($H['vehicle'] !== '' ? $H['vehicle'] : 'Vehicle') ?><?php if ($H['reg'] !== ''): ?> <span class="vs-plate"><?= e($H['reg']) ?></span><?php endif; ?></h1>
            <p><?= e($H['client'] !== '' ? $H['client'] : 'Walk-in client') ?><?= $H['phone'] !== '' ? ' · ' . e($H['phone']) : '' ?> · <?= e($H['scope']) ?></p>
            <div class="vs-tags">
                <span class="vs-ref"><i class="fa fa-hashtag" aria-hidden="true"></i><?= e($H['ref']) ?></span>
                <span class="wk-chip wk-chip-<?= e($D['status']['tone']) ?>"><?= e($D['status']['label']) ?></span>
            </div>
        </div>
        <div class="vs-act" role="group" aria-label="Print or download this summary">
            <a class="wkr-btn wkr-btn-pdf" href="vehicle_summary_print.php?<?= e($q) ?>&amp;format=pdf">
                <i class="fa fa-file-pdf" aria-hidden="true"></i><span>Download PDF</span>
            </a>
            <a class="vs-btn" href="vehicle_summary_print.php?<?= e($q) ?>&amp;print=1" target="_blank">
                <i class="fa fa-print" aria-hidden="true"></i><span>Print</span>
            </a>
            <?php if (canAccess('reports')): ?>
            <a class="vs-btn" href="reports.php?report=vehicles" title="Step 10: every CS car's summary">
                <i class="fa fa-chart-column" aria-hidden="true"></i><span>All CS cars</span>
            </a>
            <?php endif; ?>
        </div>
    </section>

    <div class="wkr-kpis" data-n="4" style="--n: 4">
        <div class="wk-card wkr-kpi" style="--wkr-tone: var(--wk-good)">
            <span class="wkr-kpi-label">Income</span>
            <span class="wkr-kpi-value"><small>KES</small><?= number_format($t['income']) ?></span>
            <span class="wkr-kpi-note"><?= wkrPlural(count($D['invoices']), 'invoice') ?></span>
        </div>
        <div class="wk-card wkr-kpi" style="--wkr-tone: var(--wk-serious)">
            <span class="wkr-kpi-label">Expenses</span>
            <span class="wkr-kpi-value"><small>KES</small><?= number_format($t['expense']) ?></span>
            <span class="wkr-kpi-note"><?= wkrPlural(count($D['lpos']), 'LPO') ?></span>
        </div>
        <div class="wk-card wkr-kpi" style="--wkr-tone: <?= !$hasInv ? 'var(--wk-ink-3)' : ($t['profit'] < 0 ? 'var(--wk-critical)' : 'var(--wk-blue)') ?>">
            <span class="wkr-kpi-label">Profit</span>
            <span class="wkr-kpi-value"><?php if ($hasInv): ?><small>KES</small><?= number_format($t['profit']) ?><?php else: ?>—<?php endif; ?></span>
            <span class="wkr-kpi-note"><?= $hasInv ? 'margin ' . ($t['margin'] !== null ? number_format($t['margin'] * 100, 1) . '%' : '—') : 'once the car is invoiced' ?></span>
        </div>
        <div class="wk-card wkr-kpi" style="--wkr-tone: <?= $t['balance'] > 0.5 ? 'var(--wk-warn)' : 'var(--wk-good)' ?>">
            <span class="wkr-kpi-label">Balance due</span>
            <span class="wkr-kpi-value"><small>KES</small><?= number_format($t['balance']) ?></span>
            <span class="wkr-kpi-note">KES <?= number_format($t['collected']) ?> collected</span>
        </div>
    </div>

    <div class="vs-grid">
        <section class="wk-card wk-panel">
            <div class="wk-panel-head">
                <h2><i class="fa fa-scale-balanced" aria-hidden="true"></i>Vehicle summary report</h2>
                <span class="wk-sub-note">document totals, VAT included</span>
            </div>
            <div class="vs-ledger-wrap">
                <table class="vs-ledger">
                    <tbody>
                        <tr class="vs-sec exp"><td colspan="4"><i class="fa fa-arrow-up-from-bracket" aria-hidden="true"></i>Expenses</td></tr>
                        <?php if (!$D['lpos']): ?>
                        <tr class="vs-none"><td colspan="4">No LPO has been raised for this car.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($D['lpos'] as $l): [$ll, $lt] = wkrLpoStatus((string)$l['status']); ?>
                        <tr>
                            <td><?php if (canAccess('lpo')): ?><a href="<?= BASE_URL ?>/modules/lpo/view.php?id=<?= (int)$l['id'] ?>"><?= e($l['lpo_number']) ?></a><?php else: ?><b><?= e($l['lpo_number']) ?></b><?php endif; ?>
                                · <?= e($l['supplier']) ?></td>
                            <td class="d"><?= e(date('j M Y', strtotime((string)$l['date']))) ?></td>
                            <td><span class="wk-chip wk-chip-<?= e($lt) ?>"><?= e($ll) ?></span></td>
                            <td class="n"><?= number_format((float)$l['total'], 2) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <tr class="vs-tot"><td colspan="3">Total expenses</td><td class="n"><?= number_format($t['expense'], 2) ?></td></tr>

                        <tr class="vs-gap"><td colspan="4"></td></tr>
                        <tr class="vs-sec inc"><td colspan="4"><i class="fa fa-hand-holding-dollar" aria-hidden="true"></i>Incomes</td></tr>
                        <?php if (!$D['invoices']): ?>
                        <tr class="vs-none"><td colspan="4">No invoice has been raised for this car yet.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($D['invoices'] as $i): [$il, $it] = $invStatus($i); ?>
                        <tr>
                            <td><a href="<?= BASE_URL ?>/modules/invoices/view.php?id=<?= (int)$i['id'] ?>"><?= e($i['invoice_number']) ?></a>
                                <?php if ((float)$i['amount_paid'] > 0 && $i['status'] !== 'paid'): ?><small>KES <?= number_format((float)$i['amount_paid'], 2) ?> paid</small><?php endif; ?></td>
                            <td class="d"><?= e(date('j M Y', strtotime((string)$i['date']))) ?></td>
                            <td><span class="wk-chip wk-chip-<?= e($it) ?>"><?= e($il) ?></span></td>
                            <td class="n"><?= e($kes((float)$i['total'])) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <tr class="vs-tot"><td colspan="3">Total income</td><td class="n"><?= e($kes($t['income'])) ?></td></tr>

                        <tr class="vs-gap"><td colspan="4"></td></tr>
                        <tr class="vs-result <?= $resultCls ?>">
                            <td colspan="3"><?= $t['profit'] < 0 && $hasInv ? 'Loss' : 'Profit' ?> <small>income less expenses<?= $hasInv && $t['margin'] !== null ? ' · margin ' . number_format($t['margin'] * 100, 1) . '%' : '' ?><?= !$hasInv ? ' · not yet invoiced' : '' ?></small></td>
                            <td class="n"><?= e($kes($t['profit'])) ?></td>
                        </tr>
                    </tbody>
                </table>
                <p class="vs-net">Net of VAT: income <b><?= e($kes($t['income_net'])) ?></b> · expenses <b><?= e($kes($t['expense_net'])) ?></b> · profit <b><?= e($kes($t['profit_net'])) ?></b></p>
            </div>
        </section>

        <aside class="vs-side">
            <section class="wk-card wk-panel">
                <div class="wk-panel-head"><h2><i class="fa fa-route" aria-hidden="true"></i>The visit</h2></div>
                <ul class="vs-facts">
                    <?php if ($H['booking']): $b = $H['booking']; ?>
                    <li><span>Service booking</span>
                        <b><a href="<?= BASE_URL ?>/modules/service_bookings/view.php?id=<?= (int)$b['id'] ?>"><?= e($b['booking_number']) ?></a>
                           <small><?= e(fmtDate($b['booking_date'] ?: $b['created_at'])) ?> · <?= e($b['service_type']) ?></small></b></li>
                    <?php endif; ?>
                    <li><span>CS assessment</span>
                        <b><?php if ($D['cs']): foreach ($D['cs'] as $n => $c): ?><?= $n ? ', ' : '' ?><a href="<?= BASE_URL ?>/modules/quick_assessments/view.php?id=<?= (int)$c['id'] ?>"><?= e($c['assessment_number']) ?></a><?php endforeach; ?>
                           <small><?= e(fmtDate($D['cs'][0]['assessment_date'])) ?> · <?= e(ucwords(str_replace('_', ' ', (string)$D['cs'][0]['overall_condition']))) ?></small>
                           <?php else: ?>—<?php endif; ?></b></li>
                    <li><span>Job card<?= count($D['jobs']) === 1 ? '' : 's' ?></span>
                        <b><?php if ($D['jobs']): foreach ($D['jobs'] as $n => $j): ?><?= $n ? ', ' : '' ?><a href="<?= BASE_URL ?>/modules/jobs/view.php?id=<?= (int)$j['id'] ?>"><?= e($j['job_number']) ?></a><?php endforeach; ?>
                           <small><?= e(implode(' · ', array_unique(array_map(static fn($j) => ucwords(str_replace('_', ' ', (string)$j['status'])), $D['jobs'])))) ?><?= !empty($D['jobs'][0]['mechanic']) ? ' · ' . e($D['jobs'][0]['mechanic']) : '' ?></small>
                           <?php else: ?>—<?php endif; ?></b></li>
                    <li><span>Quotation<?= count($D['quotations']) === 1 ? '' : 's' ?></span>
                        <b><?php if ($D['quotations']): foreach ($D['quotations'] as $n => $qt): ?><?= $n ? ', ' : '' ?><a href="<?= BASE_URL ?>/modules/quotations/view.php?id=<?= (int)$qt['id'] ?>"><?= e($qt['quotation_number']) ?></a><?php endforeach; ?>
                           <small><?= e($kes($t['quoted'])) ?> quoted · not counted</small>
                           <?php else: ?>—<?php endif; ?></b></li>
                    <li><span>Collected</span><b><?= e($kes($t['collected'])) ?><small>of <?= e($kes($t['income'])) ?> invoiced</small></b></li>
                    <li><span>Paid to suppliers</span><b><?= e($kes($t['lpo_paid'])) ?><small>of <?= e($kes($t['expense'])) ?> on LPOs</small></b></li>
                    <?php if ($H['chassis'] !== ''): ?><li><span>Chassis</span><b><?= e($H['chassis']) ?></b></li><?php endif; ?>
                </ul>
            </section>
        </aside>
    </div>

    <section class="wkr-notes" aria-labelledby="vsNotesH">
        <h3 id="vsNotesH"><i class="fa fa-circle-info" aria-hidden="true"></i>About these figures</h3>
        <ul>
            <li>Expenses are the LPOs raised for this <?= $V['whole_car'] ? 'vehicle' : 'visit' ?>'s job cards, quotations and parts requests; income is the invoices raised for them. Cancelled LPOs and invoices are not counted.</li>
            <li>Amounts are the documents' totals, VAT included, as printed on them; the line under the summary gives the same figures net of VAT.</li>
            <li>Quotations are shown for reference: they are not income until they are invoiced.</li>
        </ul>
    </section>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
