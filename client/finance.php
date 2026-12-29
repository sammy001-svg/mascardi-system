<?php
/**
 * Client portal: Finance plan. Each credit agreement: how much of it is paid
 * (a ring), what is due next and when, anything overdue, the full schedule
 * and every payment made against it.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/includes/portal.php';
requireClientLogin();
$cl  = clientAuth();
$cid = (int)$cl['id'];
$db  = getDB();

$ags   = cpCredit($db, $cid);
$today = (string)cpVal($db, "SELECT CURDATE()", [], date('Y-m-d'));
$wa    = cpWhatsApp();

$pageTitle = 'Finance plan';
$pageSub   = 'Your instalments, what is paid and what is next.';
$cpNav     = 'finance';
include __DIR__ . '/includes/header.php';
?>

<?php if (!$ags): ?>
<section class="cp-card"><div class="cp-empty t-teal" style="padding:56px 20px">
    <div class="ic"><i class="fa fa-hand-holding-dollar"></i></div><h4>No finance plan</h4>
    <p>If you buy a car on a payment plan with us, your schedule and payments appear here.</p></div></section>
<?php endif; ?>

<?php foreach ($ags as $a):
    $lastDue = $a['schedule'] ? (string)$a['schedule'][count($a['schedule']) - 1]['due_date'] : null; ?>
<section class="cp-hero <?= $a['overdue'] > 0 ? 'amber' : 'dark' ?>">
    <div class="cp-hero-row">
        <div style="display:flex;gap:22px;align-items:center;flex-wrap:wrap">
            <div class="cp-ring" style="--p:<?= $a['pct'] ?>;background:conic-gradient(#34d399 calc(var(--p) * 1%), rgba(255,255,255,.2) 0)">
                <div style="background:rgba(15,23,42,.55)"><b style="color:#fff"><?= $a['pct'] ?>%</b><span style="color:#cbd5e1">paid</span></div>
            </div>
            <div>
                <div class="cp-hero-kick">Finance plan · <?= e($a['reference'] ?: '#' . $a['id']) ?></div>
                <h2><?= e(cpCarName($a) ?: 'Your car') ?></h2>
                <p><?= e(cpMoney($a['paid_total'])) ?> paid of <?= e(cpMoney($a['due_total'])) ?><?= (int)$a['installments'] > 0 ? ' · ' . (int)$a['installments'] . ' instalments' : '' ?></p>
            </div>
        </div>
        <div class="cp-hero-stat">
            <?php if ($a['overdue'] > 0): ?>
            <span><?= $a['overdue_n'] ?> instalment<?= $a['overdue_n'] === 1 ? '' : 's' ?> overdue</span><b><?= e(cpMoney($a['overdue'])) ?></b>
            <?php elseif ($a['next']): ?>
            <span>Next, <?= e(cpDate($a['next']['due_date'], 'D j M')) ?></span><b><?= e(cpMoney($a['next']['left'])) ?></b>
            <?php else: ?>
            <span>Status</span><b>All paid</b>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="cp-tiles">
    <div class="cp-tile t-indigo"><span class="ic"><i class="fa fa-coins"></i></span><div><b><?= e(cpMoney($a['monthly_payment'])) ?></b><span>Monthly instalment</span></div></div>
    <div class="cp-tile t-emerald"><span class="ic"><i class="fa fa-circle-check"></i></span><div><b><?= e(cpMoney($a['paid_total'])) ?></b><span>Paid so far</span></div></div>
    <div class="cp-tile t-violet"><span class="ic"><i class="fa fa-scale-balanced"></i></span><div><b><?= e(cpMoney($a['balance'])) ?></b><span>Remaining</span></div></div>
    <div class="cp-tile <?= $a['overdue'] > 0 ? 't-rose' : 't-teal' ?>"><span class="ic"><i class="fa fa-flag-checkered"></i></span><div><b><?= e(cpDate($a['completion_date'] ?: $lastDue, 'M Y') ?: '—') ?></b><span>Final instalment</span></div></div>
</section>

<div class="cp-grid" style="margin-bottom:22px">
    <section class="cp-card">
        <div class="cp-card-h t-teal"><span class="ic"><i class="fa fa-calendar-days"></i></span><div><h3>Payment schedule</h3><p>Every instalment and where it stands</p></div></div>
        <div class="cp-card-b cp-table-wrap">
            <table class="cp-table">
                <thead><tr><th>#</th><th>Due</th><th class="r">Amount</th><th class="r">Paid</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($a['schedule'] as $s):
                    $amt  = (float)$s['amount'] + (float)($s['penalty_charged'] ?? 0);
                    $left = $amt - (float)$s['amount_paid'];
                    $st   = $left <= 0.009 ? ['Paid', 'emerald'] : ($s['due_date'] < $today ? ['Overdue', 'rose'] : ((float)$s['amount_paid'] > 0 ? ['Part paid', 'amber'] : ['Upcoming', 'slate']));
                    if ($a['next'] && (int)$a['next']['id'] === (int)$s['id']) $st = ['Next', 'indigo']; ?>
                <tr>
                    <td><b><?= (int)$s['seq'] ?></b></td>
                    <td><?= e(cpDate($s['due_date'], 'D j M Y')) ?></td>
                    <td class="r"><?= e(cpMoney($amt)) ?><?php if ((float)($s['penalty_charged'] ?? 0) > 0): ?><div style="font-size:11px;color:#e11d48">incl. <?= e(cpMoney($s['penalty_charged'])) ?> penalty</div><?php endif; ?></td>
                    <td class="r"><?= e(cpMoney($s['amount_paid'])) ?></td>
                    <td><span class="cp-chip t-<?= $st[1] ?>"><i class="d"></i><?= $st[0] ?></span></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <div class="cp-stack">
        <section class="cp-card">
            <div class="cp-card-h t-emerald"><span class="ic"><i class="fa fa-receipt"></i></span><div><h3>Payments made</h3><p><?= count($a['payments']) ?> payment<?= count($a['payments']) === 1 ? '' : 's' ?></p></div></div>
            <div class="cp-card-b flush">
                <?php if (!$a['payments']): ?><div class="cp-empty t-emerald" style="padding:22px"><p style="margin:0">No payments recorded yet.</p></div><?php endif; ?>
                <?php foreach ($a['payments'] as $pay): ?>
                <div class="cp-row t-emerald"><span class="ic"><i class="fa fa-circle-check"></i></span>
                    <div class="b"><b><?= e(cpMoney($pay['amount'])) ?></b><span><?= e(cpDate($pay['paid_on'])) ?><?= $pay['method'] ? ' · ' . e(ucwords(str_replace('_', ' ', (string)$pay['method']))) : '' ?><?= $pay['receipt_number'] ? ' · ' . e($pay['receipt_number']) : '' ?></span></div></div>
                <?php endforeach; ?>
            </div>
        </section>
        <section class="cp-card"><div class="cp-card-b">
            <div class="cp-person" style="margin-bottom:12px"><span class="av" style="background:linear-gradient(135deg,#14b8a6,#6366f1)"><i class="fa fa-circle-question"></i></span>
                <div><span>A question about your plan?</span><b>Talk to our accounts team</b></div></div>
            <?php if ($wa !== ''): ?><a class="cp-btn wa sm" target="_blank" rel="noopener" href="https://wa.me/<?= e($wa) ?>?text=<?= rawurlencode('Hello, this is ' . $cl['name'] . ', about my finance plan ' . ($a['reference'] ?: '') . '.') ?>"><i class="fab fa-whatsapp"></i>WhatsApp accounts</a><?php endif; ?>
        </div></section>
    </div>
</div>
<?php endforeach; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
