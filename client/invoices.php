<?php
/**
 * Client portal: Payments & invoices. Three views of the customer's money:
 *   · Invoices: each one, what it was for, paid or not, to open and print;
 *   · Payments: every payment they have made, from every book that keeps one
 *     (service payments, deposits, registration charges, finance instalments);
 *   · Statement: invoiced, paid and outstanding, invoice by invoice, printable.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/includes/portal.php';
requireClientLogin();
$cl  = clientAuth();
$cid = (int)$cl['id'];
$db  = getDB();

$tab      = in_array($_GET['tab'] ?? '', ['invoices', 'payments', 'statement'], true) ? $_GET['tab'] : 'invoices';
$invoices = cpInvoices($db, $cid);
$payments = cpPaymentsAll($db, $cid);
$billed = 0.0; $paid = 0.0;
foreach ($invoices as $i) { $billed += (float)$i['total']; $paid += (float)$i['amount_paid']; }
$owed      = max(0.0, $billed - $paid);
$totalPaid = array_sum(array_map(static fn($p) => $p['amount'], $payments));
$client    = cpClient($db, $cid);

$pageTitle = 'Payments & invoices';
$pageSub   = 'What you have been billed, what you have paid, and your statement.';
$cpNav     = 'billing';
include __DIR__ . '/includes/header.php';
?>

<section class="cp-tiles" style="grid-template-columns:repeat(3,minmax(0,1fr))">
    <div class="cp-tile t-indigo"><span class="ic"><i class="fa fa-file-invoice"></i></span><div><b><?= e(cpMoney($billed)) ?></b><span><?= count($invoices) ?> invoice<?= count($invoices) === 1 ? '' : 's' ?></span></div></div>
    <div class="cp-tile t-emerald"><span class="ic"><i class="fa fa-circle-check"></i></span><div><b><?= e(cpMoney($totalPaid)) ?></b><span>All payments made</span></div></div>
    <div class="cp-tile <?= $owed > 0 ? 't-rose' : 't-teal' ?>"><span class="ic"><i class="fa fa-scale-balanced"></i></span><div><b><?= e(cpMoney($owed)) ?></b><span><?= $owed > 0 ? 'Outstanding on invoices' : 'Invoices all paid' ?></span></div></div>
</section>

<nav class="cp-tabs">
    <a href="?tab=invoices" class="<?= $tab === 'invoices' ? 'on' : '' ?>"><i class="fa fa-file-invoice"></i>Invoices<span class="n"><?= count($invoices) ?></span></a>
    <a href="?tab=payments" class="<?= $tab === 'payments' ? 'on' : '' ?>"><i class="fa fa-receipt"></i>Payments<span class="n"><?= count($payments) ?></span></a>
    <a href="?tab=statement" class="<?= $tab === 'statement' ? 'on' : '' ?>"><i class="fa fa-scroll"></i>Statement</a>
</nav>

<?php if ($tab === 'invoices'): ?>
<section class="cp-card"><div class="cp-card-b flush">
    <?php if (!$invoices): ?><div class="cp-empty t-indigo"><div class="ic"><i class="fa fa-file-invoice"></i></div><h4>No invoices</h4><p>Invoices for work on your cars appear here.</p></div><?php endif; ?>
    <?php foreach ($invoices as $i): $left = max(0, (float)$i['total'] - (float)$i['amount_paid']); [, $tone] = cpStatus((string)$i['status']); ?>
    <a class="cp-row t-<?= $tone ?>" href="<?= BASE_URL ?>/modules/invoices/print.php?id=<?= (int)$i['id'] ?>" target="_blank" rel="noopener">
        <span class="ic"><i class="fa fa-file-invoice"></i></span>
        <div class="b"><b><?= e($i['invoice_number']) ?><?= cpCarName($i) !== '' ? ' · ' . e(cpCarName($i)) : '' ?></b>
            <span><?= e(cpDate($i['date'])) ?><?= $i['due_date'] && $left > 0 ? ' · due ' . e(cpDate($i['due_date'])) : '' ?><?= $left > 0 && (float)$i['amount_paid'] > 0 ? ' · ' . e(cpMoney($left)) . ' left' : '' ?></span></div>
        <div class="e"><b><?= e(cpMoney($i['total'])) ?></b><?= cpChip((string)$i['status']) ?></div>
    </a>
    <?php endforeach; ?>
</div></section>

<?php elseif ($tab === 'payments'): ?>
<section class="cp-card"><div class="cp-card-b flush">
    <?php if (!$payments): ?><div class="cp-empty t-emerald"><div class="ic"><i class="fa fa-receipt"></i></div><h4>No payments yet</h4><p>Every payment you make to us is listed here.</p></div><?php endif; ?>
    <?php foreach ($payments as $p): ?>
    <div class="cp-row t-<?= e($p['tone']) ?>"><span class="ic"><i class="fa <?= e($p['icon']) ?>"></i></span>
        <div class="b"><b><?= e($p['what']) ?></b>
            <span><?= e(cpDate($p['date'])) ?><?= $p['method'] ? ' · ' . e(ucwords(str_replace('_', ' ', $p['method']))) : '' ?><?= $p['ref'] ? ' · ' . e($p['ref']) : '' ?></span></div>
        <div class="e"><b style="color:#059669">+ <?= e(cpMoney($p['amount'])) ?></b></div></div>
    <?php endforeach; ?>
</div></section>

<?php else: ?>
<section class="cp-card">
    <div class="cp-card-h t-violet"><span class="ic"><i class="fa fa-scroll"></i></span>
        <div><h3>Statement of account</h3><p><?= e($client['name'] ?? '') ?> · as at <?= e(cpDate((string)cpVal($db, "SELECT NOW()", [], date('Y-m-d H:i:s')), 'j M Y')) ?></p></div>
        <a class="more" href="#" onclick="window.print();return false;"><i class="fa fa-print"></i> Print</a></div>
    <div class="cp-card-b cp-table-wrap">
        <?php if (!$invoices): ?><div class="cp-empty t-violet"><p style="margin:0">Nothing has been invoiced yet.</p></div><?php else: ?>
        <table class="cp-table">
            <thead><tr><th>Date</th><th>Invoice</th><th>For</th><th class="r">Amount</th><th class="r">Paid</th><th class="r">Balance</th></tr></thead>
            <tbody>
            <?php $run = 0.0; foreach (array_reverse($invoices) as $i): $bal = (float)$i['total'] - (float)$i['amount_paid']; $run += $bal; ?>
            <tr><td><?= e(cpDate($i['date'])) ?></td><td><b><?= e($i['invoice_number']) ?></b></td><td><?= e(cpCarName($i) ?: '—') ?></td>
                <td class="r"><?= e(cpMoney($i['total'])) ?></td><td class="r" style="color:#059669"><?= e(cpMoney($i['amount_paid'])) ?></td><td class="r"><b><?= e(cpMoney($run)) ?></b></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div class="cp-money" style="max-width:380px;margin:14px 0 0 auto">
            <div><span>Total invoiced</span><b><?= e(cpMoney($billed)) ?></b></div>
            <div class="minus"><span>Total paid</span><b>− <?= e(cpMoney($paid)) ?></b></div>
            <div class="total"><span>Outstanding</span><b><?= e(cpMoney($owed)) ?></b></div>
        </div>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
