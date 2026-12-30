<?php
/**
 * Client portal: My garage. Every car that is the customer's: the ones on
 * their record, the ones they bought, and the one reserved or on order for
 * them, each with what it is to them.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/includes/portal.php';
requireClientLogin();
$cl  = clientAuth();
$cid = (int)$cl['id'];
$db  = getDB();

$cars = cpCars($db, $cid);
$lastService = [];
foreach (cpRows($db, "SELECT car_id, MAX(COALESCE(preferred_date, booking_date)) d FROM service_bookings
                       WHERE client_id = ? AND status IN ('completed','collected') GROUP BY car_id", [$cid]) as $r) {
    $lastService[(int)$r['car_id']] = $r['d'];
}

$pageTitle = 'My garage';
$pageSub   = count($cars) . ' car' . (count($cars) === 1 ? '' : 's') . ' on your account';
$cpNav     = 'garage';
include __DIR__ . '/includes/header.php';
?>

<?php if (!$cars): ?>
<section class="cp-card"><div class="cp-empty t-sky" style="padding:56px 20px">
    <div class="ic"><i class="fa fa-car-side"></i></div>
    <h4>Your garage is empty</h4>
    <p>Cars you buy from us, or bring to us for service, appear here with their full history.</p>
    <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
        <a class="cp-btn primary" href="<?= BASE_URL ?>/showroom/vehicles.php" target="_blank" rel="noopener"><i class="fa fa-magnifying-glass"></i>Browse our cars</a>
        <a class="cp-btn" href="<?= BASE_URL ?>/client/bookings.php?new=1#book"><i class="fa fa-calendar-plus"></i>Book a service</a>
    </div>
</div></section>
<?php else: ?>
<div class="cp-cars">
    <?php foreach ($cars as $c): [$role, $tone, $ic] = cpCarRole((string)$c['role']); ?>
    <a class="cp-car" href="<?= BASE_URL ?>/client/my_car.php?id=<?= (int)$c['id'] ?>">
        <div class="cp-car-ph">
            <?php if ($c['photo']): ?><img src="<?= e(cpPhotoUrl($c['photo'])) ?>" alt="<?= e(cpCarName($c)) ?>" loading="lazy"><?php else: ?><i class="fa fa-car-side"></i><?php endif; ?>
            <span class="cp-chip solid t-<?= $tone ?>"><i class="fa <?= $ic ?>"></i><?= e($role) ?></span>
            <?php if (!empty($c['registration_number'])): ?><span class="plate"><?= e(strtoupper((string)$c['registration_number'])) ?></span><?php endif; ?>
        </div>
        <div class="cp-car-b">
            <b><?= e(cpCarName($c)) ?></b>
            <span><?= e(implode(' · ', array_filter([$c['color'] ?? '', ucfirst((string)($c['fuel_type'] ?? '')), ucfirst((string)($c['transmission'] ?? ''))]))) ?: '&nbsp;' ?></span>
            <div class="cp-car-meta">
                <?php if (!empty($lastService[(int)$c['id']])): ?>
                <span class="cp-chip t-emerald"><i class="fa fa-screwdriver-wrench"></i>Serviced <?= e(cpDate($lastService[(int)$c['id']], 'M Y')) ?></span>
                <?php endif; ?>
                <?php if (!empty($c['chassis_number'])): ?><span class="cp-chip t-slate">VIN …<?= e(substr((string)$c['chassis_number'], -6)) ?></span><?php endif; ?>
            </div>
        </div>
    </a>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
