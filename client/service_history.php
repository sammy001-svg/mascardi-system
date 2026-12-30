<?php
/**
 * Client portal: Service history. Every completed visit to the workshop, on a
 * timeline, filterable by car, with the invoice for each where there is one.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/includes/portal.php';
requireClientLogin();
$cl  = clientAuth();
$cid = (int)$cl['id'];
$db  = getDB();

$cars   = cpCars($db, $cid);
$carId  = (int)($_GET['car'] ?? 0);
if ($carId && !in_array($carId, array_map(static fn($c) => (int)$c['id'], $cars), true)) $carId = 0;
$visits = array_values(array_filter(cpBookings($db, $cid, $carId ?: null), static fn($b) => in_array($b['status'], ['completed', 'collected'], true) || ($b['job_status'] ?? '') === 'completed'));

// The invoice raised for each visit: the same car, within a month of it.
$invoices = cpInvoices($db, $cid);
$invFor = static function (array $b) use ($invoices): ?array {
    foreach ($invoices as $i) {
        if ((int)$i['car_id'] === (int)$b['car_id'] && $i['date'] >= substr((string)$b['created_at'], 0, 10)
            && $i['date'] <= date('Y-m-d', strtotime((string)$b['created_at'] . ' +30 days'))) return $i;
    }
    return null;
};
$spent = 0.0;
foreach ($visits as $v) { if ($i = $invFor($v)) $spent += (float)$i['total']; }

$pageTitle = 'Service history';
$pageSub   = 'Every visit to our workshop.';
$cpNav     = 'history';
include __DIR__ . '/includes/header.php';
?>

<section class="cp-tiles" style="grid-template-columns:repeat(3,minmax(0,1fr))">
    <div class="cp-tile t-sky"><span class="ic"><i class="fa fa-screwdriver-wrench"></i></span><div><b><?= count($visits) ?></b><span>Completed visits</span></div></div>
    <div class="cp-tile t-emerald"><span class="ic"><i class="fa fa-calendar-check"></i></span><div><b><?= $visits ? e(cpDate($visits[0]['preferred_date'] ?: $visits[0]['booking_date'], 'j M Y')) : '—' ?></b><span>Last service</span></div></div>
    <div class="cp-tile t-violet"><span class="ic"><i class="fa fa-coins"></i></span><div><b><?= e(cpMoney($spent)) ?></b><span>Invoiced for these visits</span></div></div>
</section>

<?php if (count($cars) > 1): ?>
<nav class="cp-tabs">
    <a href="?" class="<?= $carId ? '' : 'on' ?>">All cars</a>
    <?php foreach ($cars as $c): ?><a href="?car=<?= (int)$c['id'] ?>" class="<?= $carId === (int)$c['id'] ? 'on' : '' ?>"><?= e(trim($c['make'] . ' ' . $c['model'])) ?></a><?php endforeach; ?>
</nav>
<?php endif; ?>

<section class="cp-card">
    <div class="cp-card-h t-sky"><span class="ic"><i class="fa fa-timeline"></i></span><div><h3>Visits</h3><p>Newest first</p></div>
        <a class="more" href="<?= BASE_URL ?>/client/bookings.php?new=1#book"><i class="fa fa-calendar-plus"></i> Book the next one</a></div>
    <div class="cp-card-b">
        <?php if (!$visits): ?>
        <div class="cp-empty t-sky"><div class="ic"><i class="fa fa-screwdriver-wrench"></i></div><h4>No completed visits yet</h4>
            <p>When a service is finished it moves here, with its invoice.</p></div>
        <?php else: ?>
        <ul class="cp-tl">
            <?php foreach ($visits as $v): $inv = $invFor($v); ?>
            <li class="t-emerald"><span class="ic"><i class="fa fa-wrench"></i></span>
                <div class="b" style="flex:1">
                    <b><?= e($v['service_type'] ?: 'Service') ?> · <?= e(cpCarName($v) ?: trim((string)($v['car_make'] . ' ' . $v['car_model']))) ?></b>
                    <span><?= e($v['booking_number']) ?><?= !empty($v['job_number']) ? ' · job ' . e($v['job_number']) : '' ?><?= !empty($v['description']) ? ' · ' . e(mb_strimwidth((string)$v['description'], 0, 100, '…')) : '' ?></span>
                    <time><?= e(cpDate($v['preferred_date'] ?: $v['booking_date'], 'l j F Y')) ?></time>
                    <?php if ($inv): ?>
                    <a class="cp-btn sm" style="margin-top:8px" href="<?= BASE_URL ?>/modules/invoices/print.php?id=<?= (int)$inv['id'] ?>" target="_blank" rel="noopener">
                        <i class="fa fa-file-invoice"></i>Invoice <?= e($inv['invoice_number']) ?> · <?= e(cpMoney($inv['total'])) ?></a>
                    <?php endif; ?>
                </div></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </div>
</section>

<?php include __DIR__ . '/includes/footer.php'; ?>
