<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/workflow.php';
require_once __DIR__ . '/../../includes/notifications.php';
require_once __DIR__ . '/../../includes/mailer.php';
requireWrite('service_bookings');
$pageTitle = 'New Service Booking';
$db   = getDB();
$user = authUser();

// Inline migration for location columns
foreach ([
    "ALTER TABLE service_bookings ADD COLUMN intake_location_id INT NULL AFTER sales_person",
    "ALTER TABLE service_bookings ADD COLUMN return_location_id  INT NULL AFTER intake_location_id",
    "ALTER TABLE service_bookings ADD COLUMN return_transfer_id  INT NULL AFTER return_location_id",
    "ALTER TABLE service_bookings ADD COLUMN client_notified_at  DATETIME NULL AFTER return_transfer_id",
] as $_mig) { try { $db->exec($_mig); } catch (\Throwable $_e) {} }

$locations = $db->query("SELECT id, name FROM locations WHERE status='active' ORDER BY name")->fetchAll();

$serviceTypes = [
    'Engine Service',
    'Major Service',
    'Diagnostics',
    'Paint Job',
    'Body Work',
    'Buffing',
];

$serviceIcons = [
    'Engine Service' => 'fa-engine',
    'Major Service'  => 'fa-screwdriver-wrench',
    'Diagnostics'    => 'fa-stethoscope',
    'Paint Job'      => 'fa-brush',
    'Body Work'      => 'fa-car-burst',
    'Buffing'        => 'fa-circle-dot',
];

$timeSlots = ['08:00','09:00','10:00','11:00','12:00','13:00','14:00','15:00'];

// Fetch data for auto-fill
$clients = $db->query("
    SELECT c.id, c.name, c.email, c.phone,
           ca.id AS car_id, ca.make AS car_make, ca.model AS car_model, ca.registration_number AS car_reg
    FROM clients c
    LEFT JOIN cars ca ON ca.client_id = c.id AND ca.id = (
        SELECT MIN(id) FROM cars WHERE client_id = c.id LIMIT 1
    )
    WHERE c.status='active'
    ORDER BY c.name
")->fetchAll(PDO::FETCH_ASSOC);
// Chassis and type come through as well: the booking desk identifies a vehicle
// by its chassis as often as by its plate, and knowing which cars are our own
// stock is what lets the picker fall back to inventory for a client who has
// none of their own on file.
$cars    = $db->query("
    SELECT c.id, c.make, c.model, c.year, c.registration_number, c.chassis_number,
           c.car_type, c.status,
           cl.id AS client_id, cl.name AS client_name, cl.email AS client_email,
           cl.phone AS client_phone
      FROM cars c
 LEFT JOIN clients cl ON cl.id = c.client_id
     WHERE c.status IS NULL OR c.status NOT IN ('sold')
  ORDER BY c.make, c.model
")->fetchAll(PDO::FETCH_ASSOC);

$errors = [];
$d = [
    'client_id'        => '',
    'client_name'      => '',
    'client_email'     => '',
    'client_phone'     => '',
    'car_id'           => '',
    'car_make'         => '',
    'car_model'        => '',
    'car_registration' => '',
    'service_type'       => [],
    'description'        => '',
    'preferred_date'     => '',
    'preferred_time'     => '',
    'admin_notes'        => '',
    'sales_person'       => '',
    'booking_date'       => date('Y-m-d'),
    'intake_location_id' => '',
    'return_location_id' => '',
];

/* ── Arriving from a client, or from a vehicle ─────────────────────────────
   Step 1 of the workshop's nine is the client and step 2 is this page, but
   until now nothing joined them: a booking always started from an empty form,
   so the clerk looking at Jane Mwangi's record had to go to Bookings, open
   New, and find Jane again in a list of every client on the books.

   Both ids are read from the database rather than trusted from the URL, and a
   vehicle is only accepted together with its own client — otherwise a guessed
   ?car_id= could attach one customer's car to another customer's booking. */
$preClientId = (int)($_GET['client_id'] ?? 0);
$preCarId    = (int)($_GET['car_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($preClientId || $preCarId)) {
    // The vehicle first: it names its own owner, which is the safer direction.
    if ($preCarId) {
        try {
            $cq = $db->prepare("SELECT id, client_id, make, model, registration_number
                                  FROM cars WHERE id = ?");
            $cq->execute([$preCarId]);
            if ($cr = $cq->fetch(PDO::FETCH_ASSOC)) {
                // A car_id that contradicts the client_id in the same link is
                // not guesswork to resolve — the vehicle's own owner wins.
                if (!$preClientId || !$cr['client_id'] || (int)$cr['client_id'] === $preClientId) {
                    $d['car_id']           = $cr['id'];
                    $d['car_make']         = $cr['make'] ?? '';
                    $d['car_model']        = $cr['model'] ?? '';
                    $d['car_registration'] = $cr['registration_number'] ?? '';
                    if (!$preClientId && $cr['client_id']) $preClientId = (int)$cr['client_id'];
                }
            }
        } catch (\Throwable $e) {}
    }
    if ($preClientId) {
        try {
            $clq = $db->prepare("SELECT id, name, email, phone FROM clients WHERE id = ?");
            $clq->execute([$preClientId]);
            if ($clr = $clq->fetch(PDO::FETCH_ASSOC)) {
                $d['client_id']    = $clr['id'];
                $d['client_name']  = $clr['name']  ?? '';
                $d['client_email'] = $clr['email'] ?? '';
                $d['client_phone'] = $clr['phone'] ?? '';
            }
        } catch (\Throwable $e) {}

        /* A client with exactly one vehicle on file has nothing to choose
           between, so it is filled in, the same rule the picker below applies
           when a client is chosen by hand. It used to apply only then, so a
           booking started from the client's own page opened without the car
           the client was obviously bringing. Several vehicles, or none, are
           left for the clerk to choose. */
        if ($d['client_id'] && !$d['car_id']) {
            try {
                $oq = $db->prepare("SELECT id, make, model, registration_number FROM cars
                                     WHERE client_id = ? AND (status IS NULL OR status NOT IN ('sold'))
                                     LIMIT 2");
                $oq->execute([(int)$d['client_id']]);
                $own = $oq->fetchAll(PDO::FETCH_ASSOC);
                if (count($own) === 1) {
                    $d['car_id']           = $own[0]['id'];
                    $d['car_make']         = $own[0]['make'] ?? '';
                    $d['car_model']        = $own[0]['model'] ?? '';
                    $d['car_registration'] = $own[0]['registration_number'] ?? '';
                }
            } catch (\Throwable $e) {}
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($d as $k => $_) {
        if ($k === 'service_type') {
            $d[$k] = $_POST[$k] ?? [];
        } else {
            $d[$k] = trim($_POST[$k] ?? '');
        }
    }
    $d['booking_date']       = date('Y-m-d');
    $d['intake_location_id'] = (int)($_POST['intake_location_id'] ?? 0) ?: null;
    $d['return_location_id'] = (int)($_POST['return_location_id'] ?? 0) ?: null;

    if (!$d['client_name'])  $errors[] = 'Client name is required.';
    if (!$d['client_phone']) $errors[] = 'Phone number is required.';
    if (empty($d['service_type'])) $errors[] = 'Please select at least one service type.';

    if (empty($errors)) {
        try {
            $bNum = nextNumber('service_bookings', 'booking_number', 'BK');
            $serviceStr = implode(', ', $d['service_type']);
            
            $db->prepare("
                INSERT INTO service_bookings
                    (booking_number, client_id, client_name, client_email, client_phone,
                     car_id, car_make, car_model, car_registration, car_description,
                     service_type, description,
                     booking_date, preferred_date, preferred_time,
                     admin_notes, sales_person, created_by,
                     intake_location_id, return_location_id)
                VALUES (?,?,?,?,?, ?,?,?,?,?, ?,?, ?,?,?, ?,?,?, ?,?)
            ")->execute([
                $bNum,
                $d['client_id'] ?: null, $d['client_name'], $d['client_email'], $d['client_phone'],
                $d['car_id'] ?: null, $d['car_make'], $d['car_model'], $d['car_registration'],
                trim($d['car_make'].' '.$d['car_model'].' '.$d['car_registration']),
                $serviceStr, $d['description'],
                $d['booking_date'],
                $d['preferred_date'] ?: null,
                $d['preferred_time'] ?: null,
                $d['admin_notes'], $d['sales_person'],
                $user['name'],
                $d['intake_location_id'], $d['return_location_id'],
            ]);
            $newId = $db->lastInsertId();
            logActivity('create', 'service_bookings', $newId, "Created booking {$bNum} for {$d['client_name']}");
            require_once __DIR__ . '/../../includes/dispatch.php';
            dispatchToRoles(['admin','workshop_manager','sales_officer'], 'booking', [
                'title'   => "New Booking: {$bNum}",
                'message' => "{$d['client_name']} — {$serviceStr}",
                'link'    => BASE_URL . '/modules/service_bookings/view.php?id=' . $newId,
            ]);

            // The customer gets the same confirmation on WhatsApp that they have
            // been getting by email — except most customers give a phone number
            // and no email, so for most of them this is the first time they have
            // been told anything at all.
            $co      = getSetting('company_name', 'Mascardi');
            $vehicle = trim("{$d['car_make']} {$d['car_model']} {$d['car_registration']}");
            $when    = $d['preferred_date']
                     ? date('D j M Y', strtotime($d['preferred_date']))
                       . ($d['preferred_time'] ? ' at ' . $d['preferred_time'] : '')
                     : 'to be confirmed';
            $link = dispatchDocLink('booking', (int)$newId, (int)($d['client_id'] ?: 0));
            dispatchToClient((string)$d['client_phone'], 'booking',
                "Hello " . ($d['client_name'] ?: 'there') . ",\n\n"
                . "Your service booking *{$bNum}* with {$co} is confirmed.\n\n"
                . "*Service:* {$serviceStr}\n"
                . ($vehicle !== '' ? "*Vehicle:* {$vehicle}\n" : '')
                . "*Date:* {$when}\n\n"
                . "We will be in touch to confirm the appointment."
                . ($link !== '' ? "\n\nYour booking details:" : ''),
                $link);
            // Confirmation email to client
            if (getSetting('alert_email_booking', '1') === '1' && $d['client_email'] && filter_var($d['client_email'], FILTER_VALIDATE_EMAIL)) {
                $company = getSetting('company_name', 'Mascardi System');
                $subj    = "Booking Confirmation — {$bNum}";
                $dateStr = $d['preferred_date'] ? date('d M Y', strtotime($d['preferred_date'])) : 'To be confirmed';
                $timeStr = $d['preferred_time'] ?: '';
                $vehicle = trim("{$d['car_make']} {$d['car_model']} {$d['car_registration']}");
                $body    = "<p>Dear " . e($d['client_name']) . ",</p>
                           <p>Thank you! Your service booking has been received. Here are the details:</p>
                           <table class='data'>
                             <tr><th>Booking No.</th><td><strong>{$bNum}</strong></td></tr>
                             <tr><th>Service</th><td>" . e($serviceStr) . "</td></tr>
                             <tr><th>Vehicle</th><td>" . e($vehicle ?: 'Not specified') . "</td></tr>
                             <tr><th>Preferred Date</th><td>{$dateStr}" . ($timeStr ? " at {$timeStr}" : '') . "</td></tr>
                           </table>
                           <p>We will contact you shortly to confirm your appointment. If you have any questions, please don't hesitate to get in touch.</p>";
                sendMail($d['client_email'], $d['client_name'], $subj, mailTemplate($subj, $body), 'service_booking', (int)$newId);
            }
            setFlash('success', "Booking {$bNum} created.");
            $afterSave = (($_POST['after_save'] ?? '') === 'assess' && canWrite('assessments')) ? '&pick_assessment=1' : '';
            redirect(BASE_URL . '/modules/service_bookings/view.php?id=' . $newId . $afterSave);
        } catch (\Throwable $e) {
            $errors[] = 'Save failed: ' . $e->getMessage();
        }
    }
}

include __DIR__ . '/../../includes/header.php';
?>
<style>
.service-card input[type=checkbox] { display:none; }
.service-card label {
    display:flex; flex-direction:column; align-items:center; justify-content:center;
    gap:8px; border:2px solid #e2e8f0; border-radius:12px; padding:18px 12px;
    cursor:pointer; transition:.15s; background:#fff; text-align:center;
    font-size:13px; font-weight:600; color:#475569; height:100%; position:relative;
}
.service-card label i.fa { font-size:22px; color:#94a3b8; transition:.15s; }
.service-card input[type=checkbox]:checked + label {
    border-color:#2563eb; background:#eff6ff; color:#1d4ed8;
}
.service-card input[type=checkbox]:checked + label i.fa { color:#2563eb; }
.service-card input[type=checkbox]:checked + label::after {
    content:'\f058'; font-family:'Font Awesome 6 Free'; font-weight:900;
    position:absolute; top:8px; right:8px; color:#2563eb; font-size:16px;
}
.service-card label:hover { border-color:#93c5fd; background:#f8fafc; }
</style>

<?php
/* Step 2 of the workshop's nine. Don't jump ahead to later steps before the
   booking itself has been saved — saving leads straight to Assessment. */
wfRail(wfStepOf('service_bookings'), wfContext([
    'client_id' => (int)($d['client_id'] ?: 0),
    'car_id'    => (int)($d['car_id'] ?: 0),
]), null, [], false);
?>
<?php if ($_SERVER['REQUEST_METHOD'] === 'GET' && $d['client_id']): ?>
<div class="alert alert-info d-flex align-items-center gap-2 py-2 mb-3">
    <i class="fa fa-user-check"></i>
    <span>
        Booking for
        <a href="<?= BASE_URL ?>/modules/clients/view.php?id=<?= (int)$d['client_id'] ?>" class="fw-semibold"><?= e($d['client_name']) ?></a><?php if ($d['car_registration']): ?>
        — <?= e(trim($d['car_make'] . ' ' . $d['car_model'])) ?> · <?= e($d['car_registration']) ?><?php endif; ?>.
        Change either below if this is not right.
    </span>
</div>
<?php endif; ?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h5 class="mb-0"><i class="fa fa-calendar-plus me-2 text-primary"></i>New Service Booking</h5>
    <a href="index.php" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back</a>
</div>

<?php if ($errors): ?>
<div class="alert alert-danger mb-4"><?php foreach ($errors as $err) echo '<div><i class="fa fa-circle-exclamation me-1"></i>'.e($err).'</div>'; ?></div>
<?php endif; ?>

<form method="POST">
<div class="row g-4">

    <!-- ── Left column ── -->
    <div class="col-lg-8">

        <!-- Client Info -->
        <div class="card mb-4">
            <div class="card-header fw-semibold"><i class="fa fa-user me-2 text-primary"></i>Client Information</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Search Existing Client <span class="text-muted fw-normal">(optional)</span></label>
                    <select name="client_id" class="form-select select2" id="clientSelect">
                        <option value="">— Walk-in / Manual Entry —</option>
                        <?php foreach ($clients as $c): ?>
                        <option value="<?= $c['id'] ?>"
                                data-name="<?= e($c['name']) ?>"
                                data-email="<?= e($c['email']) ?>"
                                data-phone="<?= e($c['phone'] ?? '') ?>"
                                data-car-id="<?= e($c['car_id'] ?? '') ?>"
                                data-car-make="<?= e($c['car_make'] ?? '') ?>"
                                data-car-model="<?= e($c['car_model'] ?? '') ?>"
                                data-car-reg="<?= e($c['car_reg'] ?? '') ?>"
                                <?= ($d['client_id'] == $c['id']) ? 'selected' : '' ?>>
                            <?= e($c['name']) ?><?= $c['phone'] ? ' — '.e($c['phone']) : '' ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label">Client Name <span class="text-danger">*</span></label>
                        <input type="text" name="client_name" id="clientName" class="form-control" placeholder="Full name" value="<?= e($d['client_name']) ?>" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Email</label>
                        <input type="email" name="client_email" id="clientEmail" class="form-control" placeholder="client@example.com" value="<?= e($d['client_email']) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Phone <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-brands fa-whatsapp text-success"></i></span>
                            <input type="text" name="client_phone" id="clientPhone" class="form-control" placeholder="e.g. 0712 345 678" value="<?= e($d['client_phone']) ?>" required>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Vehicle Info -->
        <div class="card mb-4">
            <div class="card-header fw-semibold"><i class="fa fa-car me-2 text-primary"></i>Vehicle Details</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Search Existing Car <span class="text-muted fw-normal">(optional)</span></label>
                    <select name="car_id" class="form-select select2" id="carSelect">
                        <option value="">— Walk-in / Manual Entry —</option>
                        <?php foreach ($cars as $c): ?>
                        <option value="<?= $c['id'] ?>"
                                data-make="<?= e($c['make']) ?>"
                                data-model="<?= e($c['model']) ?>"
                                data-reg="<?= e($c['registration_number'] ?? '') ?>"
                                data-client-id="<?= e($c['client_id'] ?? '') ?>"
                                data-client-name="<?= e($c['client_name'] ?? '') ?>"
                                data-client-email="<?= e($c['client_email'] ?? '') ?>"
                                data-client-phone="<?= e($c['client_phone'] ?? '') ?>"
                                data-chassis="<?= e($c['chassis_number'] ?? '') ?>"
                                data-car-type="<?= e($c['car_type'] ?? '') ?>"
                                data-year="<?= e($c['year'] ?? '') ?>"
                                <?= ($d['car_id'] == $c['id']) ? 'selected' : '' ?>>
                            <?= e(trim(($c['year'] ? $c['year'].' ' : '').$c['make'].' '.$c['model'])) ?>
                            <?= $c['registration_number'] ? ' — '.e($c['registration_number']) : '' ?>
                            <?= $c['chassis_number'] ? ' · '.e($c['chassis_number']) : '' ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text mt-1" id="carSourceNote" hidden
                         style="font-size:11.5px"></div>
                </div>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label">Car Make</label>
                        <input type="text" name="car_make" id="carMake" class="form-control" placeholder="e.g. BMW, Audi, Toyota" value="<?= e($d['car_make']) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Car Model</label>
                        <input type="text" name="car_model" id="carModel" class="form-control" placeholder="e.g. 320i, SQ5, GLE" value="<?= e($d['car_model']) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Registration Number</label>
                        <input type="text" name="car_registration" id="carReg" class="form-control" placeholder="e.g. KDA 000Q" value="<?= e($d['car_registration']) ?>" style="text-transform:uppercase" oninput="this.value=this.value.toUpperCase()">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Chassis Number</label>
                        <input type="text" id="carChassis" class="form-control" readonly
                               placeholder="Filled in from the selected vehicle"
                               style="background:var(--surface-alt,#f8fafc)">
                    </div>
                </div>
            </div>
        </div>

        <!-- Service Type -->
        <div class="card mb-4">
            <div class="card-header fw-semibold"><i class="fa fa-wrench me-2 text-primary"></i>Service Type Requested <span class="text-danger">*</span></div>
            <div class="card-body">
                <div class="row g-3">
                    <?php foreach ($serviceTypes as $st): ?>
                    <div class="col-6 col-md-4 service-card">
                        <input type="checkbox" name="service_type[]" id="st_<?= md5($st) ?>" value="<?= e($st) ?>" <?= in_array($st, $d['service_type']) ? 'checked' : '' ?>>
                        <label for="st_<?= md5($st) ?>">
                            <i class="fa <?= $serviceIcons[$st] ?? 'fa-gear' ?>"></i>
                            <?= e($st) ?>
                        </label>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Issues / Description -->
        <div class="card">
            <div class="card-header fw-semibold"><i class="fa fa-comment-dots me-2 text-primary"></i>Vehicle Issues / Symptoms</div>
            <div class="card-body">
                <textarea name="description" class="form-control" rows="4" placeholder="Describe any issues, warning lights, noises, or symptoms the client has reported…"><?= e($d['description']) ?></textarea>
            </div>
        </div>
    </div>

    <!-- ── Right column ── -->
    <div class="col-lg-4">

        <!-- Schedule -->
        <div class="card mb-4">
            <div class="card-header fw-semibold"><i class="fa fa-calendar-days me-2 text-primary"></i>Desired Slot</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label">Preferred Date <small class="text-muted fw-normal">(Mon – Sat)</small></label>
                    <input type="date" name="preferred_date" class="form-control" value="<?= e($d['preferred_date']) ?>">
                    <div class="form-text"><i class="fa fa-circle-info me-1 text-primary"></i>We will check availability and confirm.</div>
                </div>
                <div class="mb-1">
                    <label class="form-label">Preferred Start Time <small class="text-muted fw-normal">(last start 15:00)</small></label>
                    <select name="preferred_time" class="form-select">
                        <option value="">— Any time —</option>
                        <?php foreach ($timeSlots as $ts): ?>
                        <option value="<?= $ts ?>" <?= $d['preferred_time']===$ts?'selected':'' ?>><?= $ts ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>

        <!-- Locations -->
        <div class="card mb-4">
            <div class="card-header fw-semibold"><i class="fa fa-location-dot me-2 text-primary"></i>Locations</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label">Intake Location <span class="text-muted small">(where car was dropped)</span></label>
                    <select name="intake_location_id" class="form-select select2">
                        <option value="">— Walk-in / Not specified —</option>
                        <?php foreach ($locations as $loc): ?>
                        <option value="<?= $loc['id'] ?>" <?= ($d['intake_location_id'] == $loc['id']) ? 'selected' : '' ?>><?= e($loc['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label">Return Location <span class="text-muted small">(where client collects)</span></label>
                    <select name="return_location_id" class="form-select select2">
                        <option value="">— Same as intake —</option>
                        <?php foreach ($locations as $loc): ?>
                        <option value="<?= $loc['id'] ?>" <?= ($d['return_location_id'] == $loc['id']) ? 'selected' : '' ?>><?= e($loc['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text"><i class="fa fa-circle-info me-1 text-warning"></i>If different from intake, a return transfer will be needed on completion.</div>
                </div>
            </div>
        </div>

        <!-- Comment & Sales Person -->
        <div class="card mb-4">
            <div class="card-header fw-semibold"><i class="fa fa-pen-to-square me-2 text-primary"></i>Additional Info</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label">Comment</label>
                    <textarea name="admin_notes" class="form-control" rows="3" placeholder="Any other notes or special requests…"><?= e($d['admin_notes']) ?></textarea>
                </div>
                <div class="mb-1">
                    <label class="form-label">Sales Person In Charge</label>
                    <input type="text" name="sales_person" class="form-control" placeholder="Staff name" value="<?= e($d['sales_person']) ?>">
                </div>
            </div>
        </div>

        <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold">
            <i class="fa fa-calendar-check me-2"></i>Create Booking
        </button>
        <?php if (canWrite('assessments')): ?>
        <button type="submit" name="after_save" value="assess" class="btn btn-outline-primary w-100 py-2 fw-semibold mt-2">
            <i class="fa fa-clipboard-check me-2"></i>Save &amp; Proceed to Assessment
        </button>
        <?php endif; ?>
    </div>

</div>
</form>

<?php include __DIR__ . '/../../includes/footer.php'; ?>

<script>
$(document).ready(function() {
    // Client select auto-fill
    /* ── Narrowing the vehicle list to the client ──────────────────────────────
       The picker used to list every vehicle on the books regardless of who was
       being served, and the client dropdown only ever carried ONE of a client's
       cars, so anyone with two vehicles could not reach the second at all.

       Selecting a client now rebuilds the list from their own vehicles. A client
       with none on file gets our inventory instead, because that is what they are
       there to be shown — and every entry carries its chassis, which is how the
       desk identifies a car when the plate is missing or not yet issued.

       The full list is kept in memory once at load, so switching client is a
       redraw rather than a request. */
    var CARL_ALL_CARS = (function () {
        var out = [];
        var sel = document.getElementById('carSelect');
        if (!sel) return out;
        Array.prototype.forEach.call(sel.options, function (o) {
            if (!o.value) return;
            out.push({
                id: o.value,
                label: o.textContent.replace(/\s+/g, ' ').trim(),
                clientId: o.dataset.clientId || '',
                carType: o.dataset.carType || '',
                make: o.dataset.make || '',
                model: o.dataset.model || '',
                reg: o.dataset.reg || '',
                chassis: o.dataset.chassis || '',
                clientName: o.dataset.clientName || '',
                clientEmail: o.dataset.clientEmail || '',
                clientPhone: o.dataset.clientPhone || ''
            });
        });
        return out;
    }());

    function carlOption(car) {
        var o = document.createElement('option');
        o.value = car.id;
        o.textContent = car.label;
        o.dataset.make = car.make;
        o.dataset.model = car.model;
        o.dataset.reg = car.reg;
        o.dataset.chassis = car.chassis;
        o.dataset.carType = car.carType;
        o.dataset.clientId = car.clientId;
        o.dataset.clientName = car.clientName;
        o.dataset.clientEmail = car.clientEmail;
        o.dataset.clientPhone = car.clientPhone;
        return o;
    }

    /* Rebuilds the vehicle picker for one client. Returns how many of their own
       vehicles were found, so the caller can decide what to auto-fill. */
    function carlFilterCars(clientId, keepSelected) {
        var sel = document.getElementById('carSelect');
        var note = document.getElementById('carSourceNote');
        if (!sel) return 0;

        var mine = clientId
            ? CARL_ALL_CARS.filter(function (c) { return c.clientId === String(clientId); })
            : [];
        var stock = CARL_ALL_CARS.filter(function (c) { return c.carType === 'inventory'; });

        sel.innerHTML = '';
        var blank = document.createElement('option');
        blank.value = '';
        blank.textContent = '— Walk-in / Manual Entry —';
        sel.appendChild(blank);

        if (mine.length) {
            var g1 = document.createElement('optgroup');
            g1.label = 'Vehicles on file for this client';
            mine.forEach(function (c) { g1.appendChild(carlOption(c)); });
            sel.appendChild(g1);
            if (note) {
                note.textContent = mine.length === 1
                    ? 'One vehicle is on file for this client and has been filled in below.'
                    : mine.length + ' vehicles are on file for this client — choose which one.';
                note.hidden = false;
            }
        } else if (clientId && stock.length) {
            var g2 = document.createElement('optgroup');
            g2.label = 'From our inventory';
            stock.forEach(function (c) { g2.appendChild(carlOption(c)); });
            sel.appendChild(g2);
            if (note) {
                note.textContent = 'No vehicle is on file for this client, so our inventory is listed '
                                 + 'instead — each with its registration and chassis number.';
                note.hidden = false;
            }
        } else {
            // No client chosen: everything, as before.
            var g3 = document.createElement('optgroup');
            g3.label = 'All vehicles';
            CARL_ALL_CARS.forEach(function (c) { g3.appendChild(carlOption(c)); });
            sel.appendChild(g3);
            if (note) { note.hidden = true; }
        }

        if (keepSelected && sel.querySelector('option[value="' + keepSelected + '"]')) {
            sel.value = keepSelected;
        }
        if (window.jQuery) { $(sel).trigger('change.select2'); }
        return mine.length;
    }

    /* Copies a vehicle's details into the manual fields. */
    function carlFillVehicle(car) {
        var mk = document.getElementById('carMake');
        var md = document.getElementById('carModel');
        var rg = document.getElementById('carReg');
        var ch = document.getElementById('carChassis');
        if (mk) mk.value = car ? (car.make || '') : '';
        if (md) md.value = car ? (car.model || '') : '';
        if (rg) rg.value = car ? (car.reg || '') : '';
        if (ch) ch.value = car ? (car.chassis || '') : '';
    }

    $('#clientSelect').on('change', function() {
        var opt = this.options[this.selectedIndex];
        if (!opt) return;

        document.getElementById('clientName').value  = opt.dataset.name  || '';
        document.getElementById('clientEmail').value = opt.dataset.email || '';
        document.getElementById('clientPhone').value = opt.dataset.phone || '';

        // Keep whatever vehicle is already chosen if it survives the rebuild —
        // picking a car sets the client, which lands back here, and clearing the
        // selection at that point would undo what the user just did.
        var wasSelected = document.getElementById('carSelect').value;
        var owned = carlFilterCars(this.value, wasSelected);
        if (wasSelected && document.getElementById('carSelect').value === wasSelected) {
            return;
        }

        if (owned === 1) {
            // Exactly one vehicle on file, so there is nothing to choose between.
            var only = CARL_ALL_CARS.filter(function (c) {
                return c.clientId === String(document.getElementById('clientSelect').value);
            })[0];
            if (only) {
                $('#carSelect').val(only.id).trigger('change.select2');
                carlFillVehicle(only);
            }
        } else {
            // Several to pick from, or none of their own — leave the fields empty
            // rather than guessing which vehicle is being brought in.
            $('#carSelect').val('').trigger('change.select2');
            carlFillVehicle(null);
        }
    });

    $('#carSelect').on('change', function() {
        const opt = this.options[this.selectedIndex];
        if (!opt) return;
        
        document.getElementById('carMake').value  = opt.dataset.make  || '';
        document.getElementById('carModel').value = opt.dataset.model || '';
        document.getElementById('carReg').value   = opt.dataset.reg   || '';
        var __ch = document.getElementById('carChassis');
        if (__ch) __ch.value = opt.dataset.chassis || '';
        
        if (opt.dataset.clientId) {
            if ($('#clientSelect').val() !== opt.dataset.clientId) {
                $('#clientSelect').val(opt.dataset.clientId).trigger('change');
            }
        } else if (opt.dataset.clientName) {
            document.getElementById('clientName').value = opt.dataset.clientName;
            document.getElementById('clientEmail').value = opt.dataset.clientEmail || '';
            document.getElementById('clientPhone').value = opt.dataset.clientPhone || '';
        } else {
            // If empty car chosen, only clear car fields
            if (!opt.value) {
                document.getElementById('carMake').value = '';
                document.getElementById('carModel').value = '';
                document.getElementById('carReg').value = '';
                var __chClear = document.getElementById('carChassis');
                if (__chClear) __chClear.value = '';
            }
        }
    });
});
</script>
