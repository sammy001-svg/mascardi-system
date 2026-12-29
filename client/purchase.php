<?php
/**
 * Client portal: My purchase. For each car the customer is buying (or has
 * bought): where it is on its way to them, what it costs, what they have paid
 * and what is left, the charges for registration and the like, and who is
 * looking after them. Below that, any car they are selling through us.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/includes/portal.php';
requireClientLogin();
$cl  = clientAuth();
$cid = (int)$cl['id'];
$db  = getDB();

$leads = cpLeads($db, $cid);
$cons  = cpConsignments($db, $cid);
$wa    = cpWhatsApp();

$pageTitle = 'My purchase';
$pageSub   = 'Your car, what you have paid, and every step to delivery.';
$cpNav     = 'purchase';
include __DIR__ . '/includes/header.php';
?>

<?php if (!$leads && !$cons): ?>
<section class="cp-card"><div class="cp-empty t-violet" style="padding:56px 20px">
    <div class="ic"><i class="fa fa-key"></i></div><h4>No purchase yet</h4>
    <p>When you reserve a car with us, you can follow it here, from your deposit to the day you drive it home.</p>
    <a class="cp-btn primary" href="<?= BASE_URL ?>/showroom/vehicles.php" target="_blank" rel="noopener"><i class="fa fa-magnifying-glass"></i>Find your next car</a>
</div></section>
<?php endif; ?>

<?php foreach ($leads as $l): $p = cpPurchase($db, $l); $car = $p['car']; $done = $l['stage'] === 'delivered'; ?>
<section class="cp-hero <?= $done ? 'emerald' : 'violet' ?>">
    <div class="cp-hero-row">
        <div>
            <div class="cp-hero-kick"><i class="fa <?= $done ? 'fa-flag-checkered' : 'fa-route' ?> me-1"></i><?= $done ? 'Delivered' . (!empty($l['delivered_at']) ? ' on ' . e(cpDate($l['delivered_at'])) : '') : ($l['stage'] === 'import_order' ? 'On order' : 'Reserved for you') ?></div>
            <h2><?= e(cpCarName($car ?? []) ?: ($l['interested_in'] ?: 'Your car')) ?></h2>
            <p><?= $done ? 'Thank you for buying with us. Your documents and service record live in this portal.' : 'Every step from here to the day you collect it, updated by our team as it happens.' ?></p>
        </div>
        <div class="cp-hero-stat">
            <span><?= $done ? 'Price' : 'Balance to pay' ?></span>
            <b><?= e(cpMoney($done ? $p['price'] : $p['balance'] + $p['charge_balance'])) ?></b>
        </div>
    </div>
</section>

<section class="cp-card" style="margin-bottom:18px">
    <div class="cp-card-h t-violet"><span class="ic"><i class="fa fa-route"></i></span><div><h3>The journey</h3><p><?= $done ? 'Completed' : 'Where your car is now' ?></p></div></div>
    <div class="cp-card-b">
        <div class="cp-steps">
            <?php foreach ($p['steps'] as $s): ?>
            <div class="cp-step <?= $s['state'] ?>"><div class="dot"><i class="fa <?= $s['state'] === 'done' ? 'fa-check' : $s['icon'] ?>"></i></div><div><b><?= e($s['label']) ?></b><span><?= e($s['sub']) ?></span></div></div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<div class="cp-grid" style="margin-bottom:22px">
    <div class="cp-stack">
        <section class="cp-card">
            <div class="cp-card-h t-indigo"><span class="ic"><i class="fa fa-wallet"></i></span><div><h3>The car</h3><p>Price and payments</p></div></div>
            <div class="cp-card-b">
                <div class="cp-money">
                    <div><span>Agreed price</span><b><?= e(cpMoney($p['price'])) ?></b></div>
                    <?php foreach ($p['deposit_rows'] as $d): ?>
                    <div class="minus"><span><?= e($d['what']) ?><?= $d['date'] ? ' · ' . e(cpDate($d['date'])) : '' ?></span><b>− <?= e(cpMoney($d['amount'])) ?></b></div>
                    <?php endforeach; ?>
                    <div class="total"><span>Balance on the car</span><b><?= e(cpMoney($p['balance'])) ?></b></div>
                </div>
                <?php if ($p['price'] > 0): $pct = (int)round(min(100, $p['deposits'] / $p['price'] * 100)); ?>
                <div class="cp-ink-2" style="display:flex;justify-content:space-between;font-size:12.5px;margin:16px 0 6px"><span>Paid so far</span><b><?= $pct ?>%</b></div>
                <div class="cp-bar"><i style="width:<?= $pct ?>%"></i></div>
                <?php endif; ?>
            </div>
        </section>

        <?php if ($p['charges']): ?>
        <section class="cp-card">
            <div class="cp-card-h t-sky"><span class="ic"><i class="fa fa-id-card"></i></span><div><h3>Registration and other charges</h3><p>Paid separately from the car</p></div></div>
            <div class="cp-card-b">
                <div class="cp-money">
                    <?php foreach ($p['charges'] as $c): ?><div><span><?= e($c['item']) ?></span><b><?= e(cpMoney($c['amount'])) ?></b></div><?php endforeach; ?>
                    <?php if ($p['charge_paid'] > 0): ?><div class="minus"><span>Paid</span><b>− <?= e(cpMoney($p['charge_paid'])) ?></b></div><?php endif; ?>
                    <div class="total"><span>Charges to pay</span><b><?= e(cpMoney($p['charge_balance'])) ?></b></div>
                </div>
            </div>
        </section>
        <?php endif; ?>
    </div>

    <div class="cp-stack">
        <?php if ($car): ?>
        <a class="cp-car" href="<?= BASE_URL ?>/client/my_car.php?id=<?= (int)$car['id'] ?>">
            <div class="cp-car-ph">
                <?php if ($car['photo']): ?><img src="<?= e(cpPhotoUrl($car['photo'])) ?>" alt=""><?php else: ?><i class="fa fa-car-side"></i><?php endif; ?>
                <?php if (!empty($car['registration_number'])): ?><span class="plate"><?= e(strtoupper((string)$car['registration_number'])) ?></span><?php endif; ?>
            </div>
            <div class="cp-car-b"><b><?= e(cpCarName($car)) ?></b>
                <span><?= e(implode(' · ', array_filter([$car['color'] ?? '', ucfirst((string)($car['fuel_type'] ?? '')), ucfirst((string)($car['transmission'] ?? ''))]))) ?></span></div>
        </a>
        <?php endif; ?>
        <section class="cp-card"><div class="cp-card-b">
            <div class="cp-person" style="margin-bottom:14px">
                <span class="av"><?= e(cpInitials((string)($l['manager_name'] ?: getSetting('company_name', 'M')))) ?></span>
                <div><span>Looking after your purchase</span><b><?= e($l['manager_name'] ?: 'Our sales team') ?></b></div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <?php if (!empty($l['manager_phone'])): ?><a class="cp-btn sm" href="tel:<?= e(preg_replace('/[^\d+]/', '', (string)$l['manager_phone'])) ?>"><i class="fa fa-phone"></i>Call</a><?php endif; ?>
                <?php if ($wa !== ''): ?><a class="cp-btn wa sm" target="_blank" rel="noopener" href="https://wa.me/<?= e($wa) ?>?text=<?= rawurlencode('Hello, this is ' . $cl['name'] . ', about my ' . (cpCarName($car ?? []) ?: 'purchase') . '.') ?>"><i class="fab fa-whatsapp"></i>WhatsApp</a><?php endif; ?>
                <a class="cp-btn sm" href="<?= BASE_URL ?>/client/documents.php"><i class="fa fa-folder-open"></i>Documents</a>
            </div>
        </div></section>
    </div>
</div>
<?php endforeach; ?>

<?php if ($cons): ?>
<section class="cp-card">
    <div class="cp-card-h t-amber"><span class="ic"><i class="fa fa-handshake"></i></span><div><h3>Cars you are selling with us</h3><p>Sale on your behalf and trade-ins</p></div></div>
    <div class="cp-card-b flush">
        <?php foreach ($cons as $k): $sold = in_array((string)$k['status'], ['sold', 'completed', 'paid_out'], true); ?>
        <div class="cp-row t-amber">
            <?php if ($k['photo']): ?><img src="<?= e(cpPhotoUrl($k['photo'])) ?>" alt="" style="width:56px;height:42px;border-radius:12px;object-fit:cover;flex:0 0 56px"><?php else: ?><span class="ic"><i class="fa fa-car"></i></span><?php endif; ?>
            <div class="b"><b><?= e(cpCarName($k) ?: 'Your car') ?></b>
                <span><?= e(ucwords(str_replace('_', ' ', (string)($k['deal_type'] ?? 'sale')))) ?> · <?= e($k['reference'] ?: '') ?><?= !empty($k['listing_price']) ? ' · listed at ' . e(cpMoney($k['listing_price'])) : '' ?></span></div>
            <div class="e">
                <?php if ($sold && (float)($k['payout_amount'] ?? 0) > 0): ?><b><?= e(cpMoney($k['payout_amount'])) ?></b><?php endif; ?>
                <span class="cp-chip t-<?= $sold ? 'emerald' : 'amber' ?>"><i class="d"></i><?= e(ucwords(str_replace('_', ' ', (string)$k['status']))) ?></span>
                <?php if (!empty($k['payout_status'])): ?><div class="cp-ink-3" style="font-size:11.5px;margin-top:4px">Payout: <?= e(ucwords(str_replace('_', ' ', (string)$k['payout_status']))) ?></div><?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
