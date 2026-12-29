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
$canPay    = cpMpesaReady();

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
<?php if ($canPay && $owed > 0): ?>
<div class="cp-paynote t-emerald"><span class="ic"><i class="fa fa-mobile-screen-button"></i></span>
    <div><b>Pay online with M-Pesa</b><span>Tap <em>Pay</em> on an invoice: we send a prompt to your phone, you enter your PIN, and the receipt is here in seconds.</span></div></div>
<?php endif; ?>
<section class="cp-card"><div class="cp-card-b flush">
    <?php if (!$invoices): ?><div class="cp-empty t-indigo"><div class="ic"><i class="fa fa-file-invoice"></i></div><h4>No invoices</h4><p>Invoices for work on your cars appear here.</p></div><?php endif; ?>
    <?php foreach ($invoices as $i):
        $left = in_array($i['status'], ['unpaid', 'partial'], true) ? cpInvoiceLeft($db, $i) : 0.0;
        [, $tone] = cpStatus((string)$i['status']);
        $url = BASE_URL . '/modules/invoices/print.php?id=' . (int)$i['id']; ?>
    <div class="cp-row cp-inv t-<?= $tone ?>">
        <a class="ic" href="<?= e($url) ?>" target="_blank" rel="noopener" aria-label="Open invoice <?= e($i['invoice_number']) ?>"><i class="fa fa-file-invoice"></i></a>
        <a class="b" href="<?= e($url) ?>" target="_blank" rel="noopener"><b><?= e($i['invoice_number']) ?><?= cpCarName($i) !== '' ? ' · ' . e(cpCarName($i)) : '' ?></b>
            <span><?= e(cpDate($i['date'])) ?><?= $i['due_date'] && $left > 0 ? ' · due ' . e(cpDate($i['due_date'])) : '' ?><?= $left > 0 && $left < (float)$i['total'] - 0.5 ? ' · ' . e(cpMoney($left)) . ' left' : '' ?></span></a>
        <div class="e"><b><?= e(cpMoney($i['total'])) ?></b><?= cpChip((string)$i['status']) ?></div>
        <?php if ($canPay && $left >= 1): ?>
        <button type="button" class="cp-btn sm primary cp-paybtn" data-invoice="<?= (int)$i['id'] ?>" data-number="<?= e($i['invoice_number']) ?>" data-left="<?= (int)ceil($left) ?>">
            <i class="fa fa-mobile-screen-button"></i>Pay</button>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
</div></section>

<?php elseif ($tab === 'payments'): ?>
<section class="cp-card"><div class="cp-card-b flush">
    <?php if (!$payments): ?><div class="cp-empty t-emerald"><div class="ic"><i class="fa fa-receipt"></i></div><h4>No payments yet</h4><p>Every payment you make to us is listed here.</p></div><?php endif; ?>
    <?php foreach ($payments as $p): ?>
    <div class="cp-row t-<?= e($p['tone']) ?>"><span class="ic"><i class="fa <?= e($p['icon']) ?>"></i></span>
        <div class="b"><b><?= e($p['what']) ?></b>
            <span><?= e(cpDate($p['date'])) ?><?= $p['method'] ? ' · ' . e(ucwords(str_replace('_', ' ', $p['method']))) : '' ?><?= $p['ref'] ? ' · ' . e($p['ref']) : '' ?></span></div>
        <div class="e"><b class="cp-ok">+ <?= e(cpMoney($p['amount'])) ?></b></div></div>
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
                <td class="r"><?= e(cpMoney($i['total'])) ?></td><td class="r cp-ok"><?= e(cpMoney($i['amount_paid'])) ?></td><td class="r"><b><?= e(cpMoney($run)) ?></b></td></tr>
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

<?php if ($canPay): ?>
<div class="modal fade" id="cpPay" tabindex="-1" aria-hidden="true" data-bs-backdrop="static"><div class="modal-dialog modal-dialog-centered"><div class="modal-content cp-paymodal">
    <div class="cp-pay-h">
        <span class="ic"><i class="fa fa-mobile-screen-button"></i></span>
        <div><h3>Pay with M-Pesa</h3><p>Invoice <b id="cpPayNo"></b></p></div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
    </div>
    <form id="cpPayForm" class="cp-pay-b">
        <?= csrfField() ?>
        <input type="hidden" name="invoice_id" id="cpPayInv">
        <div class="cp-pay-step" data-step="form">
            <label for="cpPayAmt">Amount (KES)</label>
            <div class="cp-pay-amt"><span>KES</span><input type="number" id="cpPayAmt" name="amount" min="1" step="1" required inputmode="numeric"></div>
            <div class="cp-pay-hint">Up to <b id="cpPayLeft"></b>, the balance on this invoice. You can pay part of it.</div>
            <label for="cpPayPhone">M-Pesa phone number</label>
            <input type="tel" id="cpPayPhone" name="phone" class="cp-pay-in" required value="<?= e((string)($client['phone'] ?? '')) ?>" placeholder="07XX XXX XXX" autocomplete="tel">
            <div class="cp-pay-err" id="cpPayErr" hidden></div>
            <button type="submit" class="cp-btn primary w-100 mt-3" id="cpPayGo"><i class="fa fa-paper-plane"></i>Send the payment prompt</button>
            <div class="cp-pay-safe"><i class="fa fa-lock"></i>You confirm with your own M-Pesa PIN, on your phone. We never see it.</div>
        </div>
        <div class="cp-pay-step" data-step="wait" hidden>
            <div class="cp-pay-anim"><i class="fa fa-mobile-screen-button"></i></div>
            <h4>Check your phone</h4>
            <p id="cpPayMsg">Enter your M-Pesa PIN to complete the payment.</p>
            <div class="cp-pay-dots"><i></i><i></i><i></i></div>
        </div>
        <div class="cp-pay-step" data-step="done" hidden>
            <div class="cp-pay-res ok"><i class="fa fa-circle-check"></i></div>
            <h4>Payment received</h4>
            <p id="cpPayDone"></p>
            <a href="#" id="cpPayReceipt" class="cp-btn primary w-100" target="_blank" rel="noopener"><i class="fa fa-receipt"></i>View my receipt</a>
            <button type="button" class="cp-btn w-100 mt-2" onclick="location.reload()">Done</button>
        </div>
        <div class="cp-pay-step" data-step="fail" hidden>
            <div class="cp-pay-res bad"><i class="fa fa-circle-xmark"></i></div>
            <h4>Not completed</h4>
            <p id="cpPayFail"></p>
            <button type="button" class="cp-btn primary w-100" id="cpPayRetry"><i class="fa fa-rotate-right"></i>Try again</button>
        </div>
    </form>
</div></div></div>
<script>
// Runs once the page has loaded: Bootstrap's script comes in with the footer, below.
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var modalEl = document.getElementById('cpPay');
    if (!modalEl || !window.bootstrap) return;
    var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    var form = document.getElementById('cpPayForm'), err = document.getElementById('cpPayErr'), go = document.getElementById('cpPayGo');
    var timer = null, tries = 0, paid = false;
    function step(n) { form.querySelectorAll('.cp-pay-step').forEach(function (s) { s.hidden = s.getAttribute('data-step') !== n; }); }
    function fmt(n) { return 'KES ' + Number(n).toLocaleString('en-KE'); }
    document.querySelectorAll('.cp-paybtn').forEach(function (b) {
        b.addEventListener('click', function () {
            document.getElementById('cpPayInv').value = b.getAttribute('data-invoice');
            document.getElementById('cpPayNo').textContent = b.getAttribute('data-number');
            var left = b.getAttribute('data-left');
            var amt = document.getElementById('cpPayAmt'); amt.value = left; amt.max = left;
            document.getElementById('cpPayLeft').textContent = fmt(left);
            err.hidden = true; step('form'); modal.show();
        });
    });
    form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        err.hidden = true; go.disabled = true; go.innerHTML = '<i class="fa fa-spinner fa-spin"></i>Sending…';
        fetch('<?= BASE_URL ?>/client/pay.php', { method: 'POST', body: new FormData(form), credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (!j.success) throw new Error(j.error || 'Something went wrong.');
                document.getElementById('cpPayMsg').textContent = j.message;
                step('wait'); tries = 0; poll(j.checkout);
            })
            .catch(function (e) { err.textContent = e.message || 'We could not send the prompt. Please try again.'; err.hidden = false; })
            .finally(function () { go.disabled = false; go.innerHTML = '<i class="fa fa-paper-plane"></i>Send the payment prompt'; });
    });
    function poll(co) {
        clearTimeout(timer);
        timer = setTimeout(function () {
            tries++;
            fetch('<?= BASE_URL ?>/client/pay_status.php?checkout=' + encodeURIComponent(co), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    if (j.status === 'confirmed') {
                        paid = true;
                        document.getElementById('cpPayDone').textContent = j.message;
                        document.getElementById('cpPayReceipt').href = j.receipt;
                        step('done');
                    } else if (j.status === 'failed' || j.status === 'expired') {
                        document.getElementById('cpPayFail').textContent = j.message; step('fail');
                    } else {
                        document.getElementById('cpPayMsg').textContent = j.message;
                        if (tries < 60) poll(co); else { document.getElementById('cpPayFail').textContent = 'We have not heard back from M-Pesa yet. If you paid, it will show on this page shortly.'; step('fail'); }
                    }
                })
                .catch(function () { if (tries < 60) poll(co); });
        }, tries < 5 ? 3000 : 4000);
    }
    document.getElementById('cpPayRetry').addEventListener('click', function () { step('form'); });
    modalEl.addEventListener('hidden.bs.modal', function () { clearTimeout(timer); if (paid) location.reload(); });
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
