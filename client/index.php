<?php
/**
 * Client portal: the dashboard. Everything at a glance, and the next thing to
 * do: the car being bought and where it is on its way, a car in the workshop
 * and how far it has got, what is owed and when, and what happened lately.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/includes/portal.php';
requireClientLogin();
$cl  = clientAuth();
$cid = (int)$cl['id'];
$db  = getDB();

$cars     = cpCars($db, $cid);
$leads    = cpLeads($db, $cid);
$open     = array_values(array_filter($leads, static fn($l) => $l['stage'] !== 'delivered'));
$buy      = $open ? cpPurchase($db, $open[0]) : null;
$bookings = cpBookings($db, $cid, null, 12);
$inShop   = null;
foreach ($bookings as $b) { if (cpBookingStage($b)[0] === 2) { $inShop = $b; break; } }
$activeN  = count(array_filter($bookings, static fn($b) => !in_array($b['status'], ['completed', 'cancelled'], true)));
$credit   = cpCredit($db, $cid);
$nextDue  = null;
foreach ($credit as $a) { if ($a['next'] && (!$nextDue || $a['next']['due_date'] < $nextDue['due_date'])) $nextDue = $a['next'] + ['ref' => $a['reference']]; }
$owed     = cpInvoiceBalance($db, $cid);
foreach ($leads as $l) { if ($l['stage'] !== 'delivered') { $p = cpPurchase($db, $l); $owed += $p['balance'] + $p['charge_balance']; } }
$unread   = cpUnreadNotices($db, $cid);
$timeline = cpTimeline($db, $cid, 8);
$mgr      = cpManager($db, $cid);
$wa       = cpWhatsApp();
$hour     = (int)cpVal($db, "SELECT HOUR(NOW())", [], (int)date('G'));
$greet    = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');

$pageTitle = 'Dashboard';
$pageSub   = 'Everything about your cars with ' . getSetting('company_name', 'Mascardi') . ', in one place.';
$cpNav     = 'dashboard';
include __DIR__ . '/includes/header.php';
?>

<section class="cp-hero">
    <div class="cp-hero-row">
        <div>
            <div class="cp-hero-kick"><i class="fa <?= $hour < 17 ? 'fa-sun' : 'fa-moon' ?> me-1"></i><?= e($greet) ?></div>
            <h2>Welcome back, <?= e(cpFirstName((string)$cl['name'])) ?></h2>
            <p><?php if ($buy): ?>Your <?= e(cpCarName($buy['car'] ?? []) ?: 'new car') ?> is on its way to you. Follow every step below.
               <?php elseif ($inShop): ?>Your <?= e(cpCarName($inShop) ?: 'car') ?> is with our workshop right now.
               <?php else: ?>Book a service, follow your car in the workshop, and keep every invoice and document in one place.<?php endif; ?></p>
            <div class="cp-hero-acts">
                <a href="<?= BASE_URL ?>/client/bookings.php?new=1#book" class="cp-btn light"><i class="fa fa-calendar-plus"></i>Book a service</a>
                <?php if (cpMpesaReady() && cpInvoiceBalance($db, $cid) >= 1): ?>
                <a href="<?= BASE_URL ?>/client/invoices.php" class="cp-btn light"><i class="fa fa-mobile-screen-button"></i>Pay with M-Pesa</a>
                <?php endif; ?>
                <a href="<?= BASE_URL ?>/client/garage.php" class="cp-btn light"><i class="fa fa-car-side"></i>My garage</a>
                <?php if ($wa !== ''): ?>
                <a href="https://wa.me/<?= e($wa) ?>" target="_blank" rel="noopener" class="cp-btn light"><i class="fab fa-whatsapp"></i>WhatsApp us</a>
                <?php endif; ?>
            </div>
        </div>
        <div class="cp-hero-stat">
            <?php if ($nextDue): ?>
            <span>Next instalment, <?= e(cpDate($nextDue['due_date'], 'j M')) ?></span><b><?= e(cpMoney($nextDue['left'])) ?></b>
            <?php else: ?>
            <span>Balance to pay</span><b><?= e(cpMoney($owed)) ?></b>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="cp-tiles">
    <a class="cp-tile t-sky" href="<?= BASE_URL ?>/client/garage.php">
        <span class="ic"><i class="fa fa-car-side"></i></span><div><b><?= count($cars) ?></b><span>My cars</span></div></a>
    <a class="cp-tile t-orange" href="<?= BASE_URL ?>/client/bookings.php">
        <span class="ic"><i class="fa fa-calendar-check"></i></span><div><b><?= $activeN ?></b><span>Active bookings</span></div></a>
    <a class="cp-tile <?= $owed > 0 ? 't-rose' : 't-emerald' ?>" href="<?= BASE_URL ?>/client/invoices.php">
        <span class="ic"><i class="fa fa-wallet"></i></span><div><b><?= e(cpMoney($owed)) ?></b><span><?= $owed > 0 ? 'Balance to pay' : 'All paid up' ?></span></div></a>
    <a class="cp-tile t-pink" href="<?= BASE_URL ?>/client/notices.php">
        <span class="ic"><i class="fa fa-envelope"></i></span><div><b><?= $unread ?></b><span>New messages</span></div></a>
</section>

<?php if ($buy): $car = $buy['car']; ?>
<section class="cp-card" style="margin-bottom:18px">
    <div class="cp-card-h t-violet">
        <span class="ic"><i class="fa fa-route"></i></span>
        <div><h3>Your car's journey</h3><p><?= e(cpCarName($car ?? []) ?: 'Your purchase') ?><?= !empty($car['registration_number']) ? ' · ' . e($car['registration_number']) : '' ?></p></div>
        <a class="more" href="<?= BASE_URL ?>/client/purchase.php">Full details <i class="fa fa-arrow-right"></i></a>
    </div>
    <div class="cp-card-b">
        <div class="cp-steps">
            <?php foreach ($buy['steps'] as $s): ?>
            <div class="cp-step <?= $s['state'] ?>"><div class="dot"><i class="fa <?= $s['state'] === 'done' ? 'fa-check' : $s['icon'] ?>"></i></div><div><b><?= e($s['label']) ?></b><span><?= e($s['sub']) ?></span></div></div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if ($inShop): [$stage, $stLbl] = cpBookingStage($inShop); ?>
<section class="cp-card" style="margin-bottom:18px">
    <div class="cp-card-h t-violet">
        <span class="ic"><i class="fa fa-screwdriver-wrench"></i></span>
        <div><h3>Live from the workshop</h3><p><?= e(cpCarName($inShop) ?: 'Your car') ?> · <?= e($inShop['booking_number']) ?> · <?= e($stLbl) ?></p></div>
        <a class="more" href="<?= BASE_URL ?>/client/bookings.php#b<?= (int)$inShop['id'] ?>">Follow it <i class="fa fa-arrow-right"></i></a>
    </div>
    <div class="cp-card-b">
        <div class="cp-steps">
            <?php foreach ([['Received', 'fa-inbox'], ['Confirmed', 'fa-calendar-check'], ['In the workshop', 'fa-screwdriver-wrench'], ['Ready', 'fa-flag-checkered']] as $i => [$l, $ic]): ?>
            <div class="cp-step <?= $i < $stage ? 'done' : ($i === $stage ? 'now' : '') ?>"><div class="dot"><i class="fa <?= $i < $stage ? 'fa-check' : $ic ?>"></i></div><div><b><?= e($l) ?></b></div></div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<div class="cp-grid">
    <div class="cp-stack">
        <?php if ($nextDue): ?>
        <section class="cp-card">
            <div class="cp-card-h t-teal">
                <span class="ic"><i class="fa fa-hand-holding-dollar"></i></span>
                <div><h3>Finance plan</h3><p>Instalment <?= (int)$nextDue['seq'] ?> is due on <?= e(cpDate($nextDue['due_date'], 'l j F')) ?></p></div>
                <a class="more" href="<?= BASE_URL ?>/client/finance.php">Schedule <i class="fa fa-arrow-right"></i></a>
            </div>
            <div class="cp-card-b">
                <?php foreach ($credit as $a): ?>
                <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:6px">
                    <span><?= e($a['reference'] ?: cpCarName($a)) ?></span><b><?= $a['pct'] ?>% paid</b>
                </div>
                <div class="cp-bar" style="margin-bottom:12px"><i style="width:<?= $a['pct'] ?>%"></i></div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <section class="cp-card">
            <div class="cp-card-h t-indigo">
                <span class="ic"><i class="fa fa-clock-rotate-left"></i></span>
                <div><h3>Recent activity</h3><p>The latest on your account</p></div>
            </div>
            <div class="cp-card-b">
                <?php if (!$timeline): ?>
                <div class="cp-empty t-indigo"><div class="ic"><i class="fa fa-seedling"></i></div><h4>Nothing yet</h4>
                    <p>Bookings, invoices and payments will appear here as they happen.</p></div>
                <?php else: ?>
                <ul class="cp-tl">
                    <?php foreach ($timeline as $t): ?>
                    <li class="t-<?= e($t['tone']) ?>">
                        <span class="ic"><i class="fa <?= e($t['icon']) ?>"></i></span>
                        <a class="b" href="<?= e($t['href']) ?>" style="color:inherit"><b><?= e($t['title']) ?></b><span><?= e($t['sub']) ?></span><time><?= e(cpDate($t['at'], 'j M Y, g:ia')) ?></time></a>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <div class="cp-stack">
        <section class="cp-card">
            <div class="cp-card-h t-sky">
                <span class="ic"><i class="fa fa-car-side"></i></span>
                <div><h3>My garage</h3><p><?= count($cars) ?> car<?= count($cars) === 1 ? '' : 's' ?></p></div>
                <a class="more" href="<?= BASE_URL ?>/client/garage.php">See all <i class="fa fa-arrow-right"></i></a>
            </div>
            <div class="cp-card-b flush">
                <?php if (!$cars): ?>
                <div class="cp-empty t-sky"><div class="ic"><i class="fa fa-car"></i></div><h4>No cars yet</h4>
                    <p>Cars you buy or service with us appear here.</p>
                    <a class="cp-btn primary sm" href="<?= BASE_URL ?>/showroom/vehicles.php" target="_blank" rel="noopener"><i class="fa fa-magnifying-glass"></i>Browse our cars</a></div>
                <?php endif; ?>
                <?php foreach (array_slice($cars, 0, 4) as $c): [$role, $tone, $ic] = cpCarRole((string)$c['role']); ?>
                <a class="cp-row t-<?= $tone ?>" href="<?= BASE_URL ?>/client/my_car.php?id=<?= (int)$c['id'] ?>">
                    <?php if ($c['photo']): ?><img src="<?= e(cpPhotoUrl($c['photo'])) ?>" alt="" style="width:56px;height:42px;border-radius:12px;object-fit:cover;flex:0 0 56px">
                    <?php else: ?><span class="ic"><i class="fa <?= $ic ?>"></i></span><?php endif; ?>
                    <div class="b"><b><?= e(cpCarName($c)) ?></b><span><?= e($c['registration_number'] ?: $role) ?></span></div>
                    <i class="fa fa-chevron-right" style="color:#cbd5e1;font-size:12px"></i>
                </a>
                <?php endforeach; ?>
            </div>
        </section>

        <section class="cp-card">
            <div class="cp-card-b">
                <?php if ($mgr): ?>
                <div class="cp-person" style="margin-bottom:14px">
                    <span class="av"><?= e(cpInitials($mgr['name'])) ?></span>
                    <div><span>Your account manager</span><b><?= e($mgr['name']) ?></b></div>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <?php if (!empty($mgr['phone'])): ?><a class="cp-btn sm" href="tel:<?= e(preg_replace('/[^\d+]/', '', $mgr['phone'])) ?>"><i class="fa fa-phone"></i>Call</a><?php endif; ?>
                    <?php if ($wa !== ''): ?><a class="cp-btn wa sm" href="https://wa.me/<?= e($wa) ?>" target="_blank" rel="noopener"><i class="fab fa-whatsapp"></i>WhatsApp</a><?php endif; ?>
                    <?php if (!empty($mgr['email'])): ?><a class="cp-btn sm" href="mailto:<?= e($mgr['email']) ?>"><i class="fa fa-envelope"></i>E-mail</a><?php endif; ?>
                </div>
                <?php else: ?>
                <div class="cp-person" style="margin-bottom:14px">
                    <span class="av" style="background:linear-gradient(135deg,#10b981,#0ea5e9)"><i class="fa fa-headset"></i></span>
                    <div><span>Questions?</span><b>Our team is a message away</b></div>
                </div>
                <?php if ($wa !== ''): ?><a class="cp-btn wa sm" href="https://wa.me/<?= e($wa) ?>" target="_blank" rel="noopener"><i class="fab fa-whatsapp"></i>Chat on WhatsApp</a><?php endif; ?>
                <?php endif; ?>
            </div>
        </section>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
