<?php
/**
 * Client portal: Quotations. Every quote we have sent the customer: what it
 * is for, how much, whether it is still valid, and the full quote to open.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/includes/portal.php';
requireClientLogin();
$cl  = clientAuth();
$cid = (int)$cl['id'];
$db  = getDB();

$quotes = cpQuotations($db, $cid);
$today  = (string)cpVal($db, "SELECT CURDATE()", [], date('Y-m-d'));
$wa     = cpWhatsApp();

$pageTitle = 'Quotations';
$pageSub   = 'Quotes we have prepared for you.';
$cpNav     = 'quotes';
include __DIR__ . '/includes/header.php';
?>

<?php if (!$quotes): ?>
<section class="cp-card"><div class="cp-empty t-amber" style="padding:56px 20px">
    <div class="ic"><i class="fa fa-file-lines"></i></div><h4>No quotations yet</h4>
    <p>Need a price for work on your car? Ask us and the quote will appear here.</p>
    <?php if ($wa !== ''): ?><a class="cp-btn wa" target="_blank" rel="noopener" href="https://wa.me/<?= e($wa) ?>?text=<?= rawurlencode('Hello, this is ' . $cl['name'] . '. Could I get a quotation for my car?') ?>"><i class="fab fa-whatsapp"></i>Ask for a quote</a><?php endif; ?>
</div></section>
<?php else: ?>
<div class="cp-grid even">
    <?php foreach ($quotes as $q): $expired = !empty($q['valid_until']) && $q['valid_until'] < $today && !in_array($q['status'], ['accepted', 'rejected'], true); ?>
    <section class="cp-card">
        <div class="cp-card-h t-<?= $expired ? 'slate' : 'amber' ?>">
            <span class="ic"><i class="fa fa-file-lines"></i></span>
            <div><h3><?= e($q['quotation_number']) ?></h3><p><?= e(cpCarName($q) ?: 'General') ?> · <?= e(cpDate($q['date'])) ?></p></div>
            <span class="more"><?= $expired ? cpChip('expired') : cpChip((string)$q['status']) ?></span>
        </div>
        <div class="cp-card-b">
            <div class="cp-kv" style="margin-bottom:14px">
                <div><small>Total</small><b><?= e(cpMoney($q['total'])) ?></b></div>
                <div><small>Valid until</small><b><?= e($q['valid_until'] ? cpDate($q['valid_until']) : '—') ?></b></div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <a class="cp-btn sm primary" href="<?= BASE_URL ?>/modules/quotations/print.php?id=<?= (int)$q['id'] ?>" target="_blank" rel="noopener"><i class="fa fa-file-lines"></i>Open the quote</a>
                <?php if ($wa !== '' && !$expired): ?><a class="cp-btn sm wa" target="_blank" rel="noopener" href="https://wa.me/<?= e($wa) ?>?text=<?= rawurlencode('Hello, this is ' . $cl['name'] . ', about quotation ' . $q['quotation_number'] . '.') ?>"><i class="fab fa-whatsapp"></i>Discuss it</a><?php endif; ?>
            </div>
        </div>
    </section>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
