<?php
/**
 * Client portal: Bookings. Book a service (for one of your cars or another
 * one), and follow every booking through four steps: received, confirmed, in
 * the workshop, ready. The workshop step reads the job card, so "waiting for
 * parts" or "on hold" is said as it is.
 *
 * A booking made here is the same record the website's booking form makes,
 * with the customer and the car already attached, and the same people are
 * told about it.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/includes/portal.php';
requireClientLogin();
$cl  = clientAuth();
$cid = (int)$cl['id'];
$db  = getDB();

$serviceTypes = [
    'General service' => ['fa-oil-can', 'sky'],
    'Major service'   => ['fa-screwdriver-wrench', 'indigo'],
    'Diagnostics'     => ['fa-stethoscope', 'violet'],
    'Brakes & tyres'  => ['fa-circle-dot', 'orange'],
    'Body work'       => ['fa-car-burst', 'rose'],
    'Paint job'       => ['fa-brush', 'pink'],
    'Buffing & detailing' => ['fa-spray-can-sparkles', 'teal'],
    'Other'           => ['fa-ellipsis', 'slate'],
];
$slots = ['08:00' => '8:00am', '09:00' => '9:00am', '10:00' => '10:00am', '11:00' => '11:00am',
          '12:00' => '12:00pm', '14:00' => '2:00pm', '15:00' => '3:00pm', '16:00' => '4:00pm'];
$cars  = cpCars($db, $cid);
// Cars they have first; one still reserved or on order for them last.
usort($cars, static fn($a, $b) => (in_array($a['role'], ['reserved', 'ordered'], true) <=> in_array($b['role'], ['reserved', 'ordered'], true)));
$today = (string)cpVal($db, "SELECT CURDATE()", [], date('Y-m-d'));
$errors = [];
$d = ['car' => (int)($_GET['car'] ?? 0), 'make' => '', 'model' => '', 'reg' => '', 'services' => [], 'date' => '', 'time' => '', 'notes' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'book') {
    verifyCsrf();
    $d = [
        'car'      => (int)($_POST['car'] ?? 0),
        'make'     => trim((string)($_POST['make'] ?? '')),
        'model'    => trim((string)($_POST['model'] ?? '')),
        'reg'      => strtoupper(trim((string)($_POST['reg'] ?? ''))),
        'services' => array_values(array_intersect(array_keys($serviceTypes), (array)($_POST['services'] ?? []))),
        'date'     => trim((string)($_POST['date'] ?? '')),
        'time'     => array_key_exists($_POST['time'] ?? '', $slots) ? (string)$_POST['time'] : '',
        'notes'    => mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 1000),
    ];
    $car = null;
    if ($d['car'] > 0) {
        foreach ($cars as $c) if ((int)$c['id'] === $d['car']) $car = $c;
        if (!$car) $errors[] = 'Choose one of your cars, or "another car".';
    } elseif ($d['make'] === '' && $d['model'] === '') {
        $errors[] = 'Tell us which car: its make and model.';
    }
    if (!$d['services']) $errors[] = 'Pick at least one service.';
    if ($d['date'] !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d['date']) || $d['date'] < $today)) {
        $errors[] = 'Choose a date from today onwards.';
    }
    $recent = (int)cpVal($db, "SELECT COUNT(*) FROM service_bookings WHERE client_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)", [$cid], 0);
    if ($recent >= 5) $errors[] = 'You have made several bookings today already. Our team will be in touch, or WhatsApp us.';

    if (!$errors) {
        try {
            $client  = cpClient($db, $cid);
            $num     = nextNumber('service_bookings', 'booking_number', 'BK');
            $make    = $car ? (string)$car['make'] : $d['make'];
            $model   = $car ? (string)$car['model'] : $d['model'];
            $reg     = $car ? strtoupper((string)($car['registration_number'] ?? '')) : $d['reg'];
            $svc     = implode(', ', $d['services']);
            $db->prepare("INSERT INTO service_bookings
                            (booking_number, client_id, client_name, client_email, client_phone, car_id,
                             car_make, car_model, car_registration, car_description, service_type, description,
                             booking_date, preferred_date, preferred_time, status, created_by)
                          VALUES (?,?,?,?,?,?, ?,?,?,?,?,?, CURDATE(),?,?, 'pending', 'client-portal')")
               ->execute([$num, $cid, $client['name'], $client['email'] ?: null, $client['phone'] ?: null, $car ? (int)$car['id'] : null,
                          $make, $model, $reg ?: null, trim("$make $model $reg"), $svc, $d['notes'] ?: null,
                          $d['date'] ?: null, $d['time'] ?: null]);
            $newId = (int)$db->lastInsertId();

            // The same people the website's booking form tells.
            try {
                require_once __DIR__ . '/../includes/notifications.php';
                notifyRoles(['admin', 'workshop_manager'], 'booking', 'Portal booking: ' . $num,
                            $client['name'] . ' — ' . $svc . ' · ' . trim("$make $model $reg"),
                            BASE_URL . '/modules/service_bookings/view.php?id=' . $newId);
            } catch (\Throwable $_) {}
            if (!empty($client['email'])) {
                try {
                    require_once __DIR__ . '/../includes/mailer.php';
                    $when = $d['date'] ? date('l j F Y', strtotime($d['date'])) . ($d['time'] ? ' at ' . $slots[$d['time']] : '') : 'To be confirmed';
                    $body = '<p>Hello ' . e(cpFirstName((string)$client['name'])) . ',</p><p>Thank you. We have your booking and will confirm the time with you shortly.</p>'
                          . '<table class="data"><tr><th>Booking</th><td><strong>' . e($num) . '</strong></td></tr>'
                          . '<tr><th>Car</th><td>' . e(trim("$make $model $reg")) . '</td></tr>'
                          . '<tr><th>Service</th><td>' . e($svc) . '</td></tr><tr><th>Preferred</th><td>' . e($when) . '</td></tr></table>'
                          . '<p>You can follow it in your client portal.</p>';
                    sendMail((string)$client['email'], (string)$client['name'], 'Booking received — ' . $num,
                             mailTemplate('Booking received', $body), 'service_booking', $newId);
                } catch (\Throwable $_) {}
            }
            setFlash('success', 'Booking ' . $num . ' is in. We will confirm the time with you shortly.');
            header('Location: ' . BASE_URL . '/client/bookings.php#b' . $newId);
            exit;
        } catch (\Throwable $e) {
            error_log('client booking: ' . $e->getMessage());
            $errors[] = 'The booking could not be saved. Please try again, or WhatsApp us.';
        }
    }
}

$bookings = cpBookings($db, $cid);
$active   = array_values(array_filter($bookings, static fn($b) => !in_array($b['status'], ['completed', 'cancelled'], true)));
$past     = array_values(array_filter($bookings, static fn($b) => in_array($b['status'], ['completed', 'cancelled'], true)));
$showForm = !empty($_GET['new']) || $errors || !$bookings;

$pageTitle = 'Bookings';
$pageSub   = 'Book a service and follow your car through the workshop.';
$cpNav     = 'bookings';
include __DIR__ . '/includes/header.php';
?>

<section class="cp-card" id="book" style="margin-bottom:18px">
    <div class="cp-card-h t-orange">
        <span class="ic"><i class="fa fa-calendar-plus"></i></span>
        <div><h3>Book a service</h3><p>Tell us what the car needs and when suits you. We confirm the time with you.</p></div>
        <?php if (!$showForm): ?><a class="more" href="?new=1#book">Open the form <i class="fa fa-chevron-down"></i></a><?php endif; ?>
    </div>
    <?php if ($showForm): ?>
    <div class="cp-card-b">
        <?php if ($errors): ?>
        <div class="cp-flash bad"><i class="fa fa-circle-exclamation" style="margin-top:2px"></i><div><?= implode('<br>', array_map('e', $errors)) ?></div></div>
        <?php endif; ?>
        <form method="POST" class="cp-form" id="cpBook">
            <?= csrfField() ?><input type="hidden" name="action" value="book">
            <div class="row g-3">
                <div class="col-md-6">
                    <label for="bkCar">Which car?</label>
                    <select name="car" id="bkCar" class="form-select">
                        <?php foreach ($cars as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= $d['car'] === (int)$c['id'] ? 'selected' : '' ?>><?= e(cpCarName($c)) ?><?= !empty($c['registration_number']) ? ' · ' . e($c['registration_number']) : '' ?></option>
                        <?php endforeach; ?>
                        <option value="0" <?= $d['car'] === 0 && ($d['make'] !== '' || !$cars) ? 'selected' : '' ?>>Another car…</option>
                    </select>
                </div>
                <div class="col-md-6" id="bkOther" style="<?= $cars && $d['car'] !== 0 ? 'display:none' : '' ?>">
                    <label>The other car</label>
                    <div class="row g-2">
                        <div class="col-4"><input type="text" name="make" class="form-control" placeholder="Make" value="<?= e($d['make']) ?>"></div>
                        <div class="col-4"><input type="text" name="model" class="form-control" placeholder="Model" value="<?= e($d['model']) ?>"></div>
                        <div class="col-4"><input type="text" name="reg" class="form-control" placeholder="Reg no." value="<?= e($d['reg']) ?>"></div>
                    </div>
                </div>
                <div class="col-12">
                    <label>What does it need?</label>
                    <div class="cp-pills">
                        <?php foreach ($serviceTypes as $s => [$ic, $tone]): $sid = 'sv' . md5($s); ?>
                        <span class="t-<?= $tone ?>"><input type="checkbox" name="services[]" value="<?= e($s) ?>" id="<?= $sid ?>" <?= in_array($s, $d['services'], true) ? 'checked' : '' ?>>
                        <label for="<?= $sid ?>"><i class="fa <?= $ic ?>"></i><?= e($s) ?></label></span>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="col-md-4">
                    <label for="bkDate">Preferred day</label>
                    <input type="date" name="date" id="bkDate" class="form-control" min="<?= e($today) ?>" value="<?= e($d['date']) ?>">
                </div>
                <div class="col-md-8">
                    <label>Preferred time</label>
                    <div class="cp-pills">
                        <?php foreach ($slots as $k => $lbl): ?>
                        <span><input type="radio" name="time" value="<?= $k ?>" id="tm<?= str_replace(':', '', $k) ?>" <?= $d['time'] === $k ? 'checked' : '' ?>>
                        <label for="tm<?= str_replace(':', '', $k) ?>"><?= $lbl ?></label></span>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="col-12">
                    <label for="bkNotes">Anything we should know? <span class="cp-ink-3" style="font-weight:500">(optional)</span></label>
                    <textarea name="notes" id="bkNotes" class="form-control" rows="3" placeholder="e.g. A squeak from the front left when braking."><?= e($d['notes']) ?></textarea>
                </div>
                <div class="col-12" style="display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap">
                    <button class="cp-btn primary"><i class="fa fa-paper-plane"></i>Send booking</button>
                </div>
            </div>
        </form>
    </div>
    <?php endif; ?>
</section>

<?php
$stepNames = [['Received', 'fa-inbox'], ['Confirmed', 'fa-calendar-check'], ['In the workshop', 'fa-screwdriver-wrench'], ['Ready', 'fa-flag-checkered']];
$card = static function (array $b) use ($stepNames): void {
    [$stage, $lbl, $tone] = cpBookingStage($b); ?>
    <section class="cp-card" id="b<?= (int)$b['id'] ?>">
        <div class="cp-card-h t-<?= $tone ?>">
            <span class="ic"><i class="fa fa-car-side"></i></span>
            <div><h3><?= e(cpCarName($b) ?: trim((string)($b['car_make'] . ' ' . $b['car_model'])) ?: 'Your car') ?></h3>
                <p><?= e($b['booking_number']) ?> · <?= e($b['service_type'] ?: 'Service') ?></p></div>
            <span class="more"><span class="cp-chip t-<?= $tone ?>"><i class="d"></i><?= e($lbl) ?></span></span>
        </div>
        <div class="cp-card-b">
            <?php if ($stage >= 0): ?>
            <div class="cp-steps" style="margin-bottom:14px">
                <?php foreach ($stepNames as $i => [$l, $ic]): ?>
                <div class="cp-step <?= $i < $stage || ($stage === 3 && $i === 3) ? 'done' : ($i === $stage ? 'now' : '') ?>"><div class="dot"><i class="fa <?= $i < $stage || ($stage === 3 && $i === 3) ? 'fa-check' : $ic ?>"></i></div><div><b><?= e($l) ?></b></div></div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <div class="cp-kv">
                <div><small>Preferred</small><b><?= e($b['preferred_date'] ? cpDate($b['preferred_date'], 'D j M Y') : 'To be confirmed') ?><?= $b['preferred_time'] ? ' · ' . e(substr((string)$b['preferred_time'], 0, 5)) : '' ?></b></div>
                <div><small>Booked</small><b><?= e(cpDate($b['booking_date'] ?: $b['created_at'])) ?></b></div>
                <?php if (!empty($b['job_number'])): ?><div><small>Job card</small><b><?= e($b['job_number']) ?></b></div><?php endif; ?>
                <?php if (!empty($b['description'])): ?><div style="grid-column:1/-1"><small>Your note</small><b style="white-space:normal;font-weight:500"><?= e((string)$b['description']) ?></b></div><?php endif; ?>
            </div>
        </div>
    </section>
<?php }; ?>

<?php if ($active): ?>
<h2 style="font-size:15px;font-weight:800;margin:6px 0 12px">In progress</h2>
<div class="cp-grid even" style="margin-bottom:22px"><?php foreach ($active as $b) $card($b); ?></div>
<?php endif; ?>

<?php if ($past): ?>
<h2 style="font-size:15px;font-weight:800;margin:6px 0 12px">Earlier</h2>
<section class="cp-card"><div class="cp-card-b flush">
    <?php foreach ($past as $b): [, $lbl, $tone] = cpBookingStage($b); ?>
    <div class="cp-row t-<?= $tone ?>" id="b<?= (int)$b['id'] ?>"><span class="ic"><i class="fa fa-wrench"></i></span>
        <div class="b"><b><?= e(cpCarName($b) ?: trim((string)($b['car_make'] . ' ' . $b['car_model'])) ?: 'Your car') ?> · <?= e($b['service_type'] ?: 'Service') ?></b>
            <span><?= e($b['booking_number']) ?> · <?= e(cpDate($b['preferred_date'] ?: $b['booking_date'])) ?></span></div>
        <div class="e"><span class="cp-chip t-<?= $tone ?>"><i class="d"></i><?= e($lbl) ?></span></div></div>
    <?php endforeach; ?>
</div></section>
<?php endif; ?>

<?php
$extraJs = '<script>(function(){var s=document.getElementById("bkCar"),o=document.getElementById("bkOther");if(!s||!o)return;function f(){o.style.display=s.value==="0"?"":"none";}s.addEventListener("change",f);f();}());</script>';
include __DIR__ . '/includes/footer.php';
