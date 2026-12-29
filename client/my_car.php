<?php
/**
 * Client portal: one car. Its details, everything done to it with us
 * (bookings, inspections, invoices) and its documents. Only a car that is the
 * customer's opens: the id is checked against their own list.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/includes/portal.php';
requireClientLogin();
$cl  = clientAuth();
$cid = (int)$cl['id'];
$db  = getDB();

$carId = (int)($_GET['id'] ?? 0);
$car = null;
foreach (cpCars($db, $cid) as $c) { if ((int)$c['id'] === $carId) { $car = $c; break; } }
if (!$car) {
    setFlash('error', 'That car is not on your account.');
    header('Location: ' . BASE_URL . '/client/garage.php');
    exit;
}
[$role, $tone, $roleIc] = cpCarRole((string)$car['role']);

$bookings    = cpBookings($db, $cid, $carId);
$assessments = array_values(array_filter(cpAssessments($db, $cid), static fn($a) => (int)$a['car_id'] === $carId));
$invoices    = array_values(array_filter(cpInvoices($db, $cid), static fn($i) => (int)$i['car_id'] === $carId));
$docs        = cpRows($db, "SELECT id, doc_type, title, file_name, expiry_date, created_at FROM car_documents WHERE car_id = ? ORDER BY created_at DESC", [$carId]);

$specs = array_filter([
    'Make' => $car['make'] ?? '', 'Model' => $car['model'] ?? '', 'Year' => $car['year'] ?? '',
    'Colour' => $car['color'] ?? '', 'Body' => ucfirst((string)($car['body_type'] ?? '')),
    'Fuel' => ucfirst((string)($car['fuel_type'] ?? '')), 'Transmission' => ucfirst((string)($car['transmission'] ?? '')),
    'Engine' => !empty($car['engine_cc']) ? number_format((float)$car['engine_cc']) . ' cc' : '',
    'Registration' => $car['registration_number'] ?? '', 'Chassis / VIN' => $car['chassis_number'] ?? '',
    'Engine no.' => $car['engine_number'] ?? '',
], static fn($v) => trim((string)$v) !== '');

$pageTitle = cpCarName($car);
$pageSub   = $role . (!empty($car['registration_number']) ? ' · ' . $car['registration_number'] : '');
$cpNav     = 'garage';
include __DIR__ . '/includes/header.php';
?>

<section class="cp-hero sky" style="padding:0;overflow:hidden">
    <div style="display:grid;grid-template-columns:minmax(0,1.1fr) minmax(0,1fr);gap:0;align-items:stretch" class="cp-carhero">
        <div style="padding:28px 30px">
            <div class="cp-hero-kick"><i class="fa <?= $roleIc ?> me-1"></i><?= e($role) ?></div>
            <h2><?= e(cpCarName($car)) ?></h2>
            <p><?= e(implode(' · ', array_filter([$car['color'] ?? '', ucfirst((string)($car['fuel_type'] ?? '')), ucfirst((string)($car['transmission'] ?? ''))]))) ?></p>
            <div class="cp-hero-acts">
                <a class="cp-btn light" href="<?= BASE_URL ?>/client/bookings.php?new=1&car=<?= $carId ?>#book"><i class="fa fa-calendar-plus"></i>Book a service</a>
                <a class="cp-btn light" href="<?= BASE_URL ?>/client/garage.php"><i class="fa fa-arrow-left"></i>My garage</a>
            </div>
        </div>
        <div style="min-height:220px;background:rgba(255,255,255,.1);display:flex;align-items:center;justify-content:center">
            <?php if ($car['photo']): ?><img src="<?= e(cpPhotoUrl($car['photo'])) ?>" alt="" style="width:100%;height:100%;object-fit:cover"><?php else: ?><i class="fa fa-car-side" style="font-size:64px;opacity:.6"></i><?php endif; ?>
        </div>
    </div>
</section>
<style>@media (max-width: 767.98px) { .cp-carhero { grid-template-columns: minmax(0,1fr) !important; } }</style>

<div class="cp-grid">
    <div class="cp-stack">
        <section class="cp-card">
            <div class="cp-card-h t-orange"><span class="ic"><i class="fa fa-screwdriver-wrench"></i></span>
                <div><h3>Service record</h3><p>Every visit to our workshop</p></div></div>
            <div class="cp-card-b">
                <?php if (!$bookings): ?>
                <div class="cp-empty t-orange"><div class="ic"><i class="fa fa-screwdriver-wrench"></i></div><h4>No visits yet</h4>
                    <p>When this car comes in for service, each visit is recorded here.</p>
                    <a class="cp-btn primary sm" href="<?= BASE_URL ?>/client/bookings.php?new=1&car=<?= $carId ?>#book"><i class="fa fa-calendar-plus"></i>Book its first service</a></div>
                <?php else: ?>
                <ul class="cp-tl">
                    <?php foreach ($bookings as $b): [, $lbl, $t] = cpBookingStage($b); ?>
                    <li class="t-<?= $t ?>"><span class="ic"><i class="fa fa-wrench"></i></span>
                        <div class="b"><b><?= e($b['service_type'] ?: 'Service') ?> · <?= e($b['booking_number']) ?></b>
                            <span><?= e($lbl) ?><?= !empty($b['description']) ? ' · ' . e(mb_strimwidth((string)$b['description'], 0, 90, '…')) : '' ?></span>
                            <time><?= e(cpDate($b['preferred_date'] ?: $b['booking_date'])) ?></time></div></li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </div>
        </section>

        <?php if ($assessments || $invoices): ?>
        <section class="cp-card">
            <div class="cp-card-h t-emerald"><span class="ic"><i class="fa fa-file-lines"></i></span>
                <div><h3>Reports and invoices</h3><p>For this car</p></div></div>
            <div class="cp-card-b flush">
                <?php foreach ($assessments as $a): ?>
                <a class="cp-row t-teal" href="<?= BASE_URL ?>/modules/quick_assessments/print.php?id=<?= (int)$a['id'] ?>" target="_blank" rel="noopener">
                    <span class="ic"><i class="fa fa-clipboard-check"></i></span>
                    <div class="b"><b>Inspection <?= e($a['assessment_number']) ?></b><span><?= e(cpDate($a['assessment_date'] ?: $a['created_at'])) ?><?= $a['overall_condition'] ? ' · ' . e(ucfirst((string)$a['overall_condition'])) . ' condition' : '' ?></span></div>
                    <i class="fa fa-arrow-up-right-from-square" style="color:#cbd5e1"></i></a>
                <?php endforeach; ?>
                <?php foreach ($invoices as $i): ?>
                <a class="cp-row t-emerald" href="<?= BASE_URL ?>/modules/invoices/print.php?id=<?= (int)$i['id'] ?>" target="_blank" rel="noopener">
                    <span class="ic"><i class="fa fa-file-invoice"></i></span>
                    <div class="b"><b>Invoice <?= e($i['invoice_number']) ?></b><span><?= e(cpDate($i['date'])) ?></span></div>
                    <div class="e"><b><?= e(cpMoney($i['total'])) ?></b><?= cpChip((string)$i['status']) ?></div></a>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>
    </div>

    <div class="cp-stack">
        <section class="cp-card">
            <div class="cp-card-h t-sky"><span class="ic"><i class="fa fa-circle-info"></i></span><div><h3>Details</h3></div></div>
            <div class="cp-card-b">
                <div class="cp-kv">
                    <?php foreach ($specs as $k => $v): ?><div><small><?= e($k) ?></small><b title="<?= e((string)$v) ?>"><?= e((string)$v) ?></b></div><?php endforeach; ?>
                </div>
            </div>
        </section>

        <section class="cp-card">
            <div class="cp-card-h t-pink"><span class="ic"><i class="fa fa-folder-open"></i></span><div><h3>Car documents</h3><p>Kept by us for this car</p></div></div>
            <div class="cp-card-b flush">
                <?php if (!$docs): ?><div class="cp-empty t-pink" style="padding:22px"><p style="margin:0">No documents for this car yet.</p></div><?php endif; ?>
                <?php foreach ($docs as $d): ?>
                <a class="cp-row t-pink" href="<?= BASE_URL ?>/client/download.php?t=car&id=<?= (int)$d['id'] ?>">
                    <span class="ic"><i class="fa fa-file-arrow-down"></i></span>
                    <div class="b"><b><?= e($d['title'] ?: ucwords(str_replace('_', ' ', (string)$d['doc_type']))) ?></b>
                        <span><?= e(cpDate($d['created_at'])) ?><?= $d['expiry_date'] ? ' · expires ' . e(cpDate($d['expiry_date'])) : '' ?></span></div>
                    <i class="fa fa-download" style="color:#cbd5e1"></i></a>
                <?php endforeach; ?>
            </div>
        </section>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
