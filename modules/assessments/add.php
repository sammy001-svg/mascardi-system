<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_schema.php';
require_once __DIR__ . '/../../includes/workflow.php';
requireLogin();

$pageTitle = 'New Assessment';
$db   = getDB();
assessmentTypesEnsure($db);
assessmentBookingEnsure($db);
assessmentPartyEnsure($db);
assessmentImagesEnsure($db);
$user = authUser();
$role = $user['role'];
$linkedId = (int)($user['linked_id'] ?? 0);

// ── Allowed types and car scope per role ────────────────────────────────────
/* The four checks the workshop actually carries out, plus the two the yard
   does. 'workshop' — the Mechanical Quality Check the floor calls MQC — was
   missing: the sidebar has offered an MQC filter since the workshop menu was
   built, and the column has held the value since phase 4, but neither form
   would accept it, so the one assessment type the workshop itself performs
   could be searched for and never recorded. Anything submitted as 'workshop'
   was silently rewritten to 'arrival'. */
$allowedTypes = ['arrival', 'pre_delivery', 'workshop', 'client_service', 'yard'];
$defaultType  = 'arrival';
/* ── The two kinds of vehicle on the ramp ──────────────────────────────────
   A workshop assesses two quite different things and the form used to show
   them as one list. A customer's car is inspected for the customer: their name
   goes on the document, their details are already on file from the day they
   were registered, and the work is billed to them. A yard car is inspected for
   the yard: it is stock, and the bill is internal.

   Reading them as one list meant whoever was assessing had to know, from the
   registration alone, which of those two situations they were in -- and the
   printed document could not say either way, because nothing recorded it. */
$cars = $db->query("
    SELECT c.id, c.chassis_number, c.registration_number, c.make, c.model, c.year,
           c.color, c.car_type, c.owner_name, c.owner_phone, c.owner_email,
           c.mileage, c.engine_number, c.fuel_type, c.transmission,
           c.client_id, c.service_client_id,
           COALESCE(cl.name, scl.name) AS linked_client_name
      FROM cars c
 LEFT JOIN clients cl  ON cl.id  = c.client_id
 LEFT JOIN clients scl ON scl.id = c.service_client_id
     WHERE c.status NOT IN ('delivered')
  ORDER BY c.make, c.model")->fetchAll(PDO::FETCH_ASSOC);

/* 'client' and 'sale_on_behalf' are both somebody else's vehicle; 'inventory'
   and 'trade_in' are both the yard's. A trade-in has been bought, so work on
   it is work on stock. */
$clientCarTypes = ['client', 'sale_on_behalf'];
$carsByClient   = [];   // client id => their vehicles
$carsInventory  = [];
$carOwnerOf     = [];   // car id => the client id it belongs to, where there is one
foreach ($cars as $c) {
    if (in_array($c['car_type'], $clientCarTypes, true)) {
        $owner = (int)($c['client_id'] ?: $c['service_client_id']);
        $carOwnerOf[(int)$c['id']] = $owner;
        $carsByClient[$owner][] = $c;
    } else {
        $carsInventory[] = $c;
    }
}

/* Only clients with a vehicle on the premises. A picker listing every client
   the yard has ever had, most of them with nothing to assess, is a list you
   scroll past rather than one you choose from. */
$clients = [];
if ($carsByClient) {
    $ids = array_values(array_filter(array_keys($carsByClient)));
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        $clients = $db->query("SELECT id, name, phone, email, kra_pin, id_number
                                 FROM clients WHERE id IN ($in) ORDER BY name")
                      ->fetchAll(PDO::FETCH_ASSOC);
    }
}

/* The yard's own details, for the internal case. An assessment of stock is
   still billed to somebody. */
$houseParty = [
    'name'  => getSetting('company_name',  'Mascardi Ventures Limited'),
    'phone' => getSetting('company_phone', ''),
    'email' => getSetting('company_email', ''),
    'kra'   => getSetting('company_pin',   ''),
];

$mechanics = $db->query("SELECT id, name FROM mechanics WHERE status='active' ORDER BY name")->fetchAll();
$partsList = getPartsList();

$allParts = [];
foreach ($partsList as $category => $parts) {
    foreach ($parts as $part) {
        $allParts[] = ['name' => $part, 'category' => $category];
    }
}

$preCarId = (int)($_GET['car_id'] ?? 0);
$errors   = [];

/* ── Arriving from a service booking ──────────────────────────────────────────
   Step 2 of the nine hands over to step 3 here. The booking page used to offer
   only "Create Job Card", which skipped the inspection entirely — the vehicle
   went on the ramp before anyone had recorded what was wrong with it, and the
   job card had nothing to describe.

   The vehicle is taken from the booking's own row rather than from the URL, so
   the assessment cannot be attached to a car the booking is not for. */
$preBookingId = (int)($_GET['booking_id'] ?? 0);
$preBooking   = null;
if ($preBookingId) {
    try {
        $bq = $db->prepare("SELECT id, booking_number, car_id, client_name,
                                   service_type, description, preferred_date
                              FROM service_bookings WHERE id = ?");
        $bq->execute([$preBookingId]);
        $preBooking = $bq->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) { $preBooking = null; }

    if (!$preBooking) {
        $preBookingId = 0;
    } elseif ($preBooking['car_id']) {
        // The booking names the vehicle; a contradicting ?car_id= does not win.
        $preCarId = (int)$preBooking['car_id'];
    }
}

// ── POST handler ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    /* Which of the two the assessor said they were doing. The vehicle is still
       the thing that decides -- a car cannot be a client's and the yard's at
       once -- so the claim is checked against it rather than trusted, and the
       vehicle wins. Taking the submitted value at face value would let a
       mistyped radio bill a customer's repair to the yard. */
    $assessFor = ($_POST['assessment_for'] ?? '') === 'client' ? 'client' : 'internal';
    $carId     = (int)($_POST['car_id'] ?? 0);
    /* The client picker is only consulted in client mode; in inventory mode
       the form does not submit one and a stale value must not survive. */
    $clientId  = $assessFor === 'client' ? ((int)($_POST['client_id'] ?? 0) ?: null) : null;
    // The booking that sent the vehicle in, carried as a hidden field so it
    // survives a validation bounce. Checked against the table: a booking id
    // that is not there is stored as nothing rather than as a dangling link.
    $bookingId = (int)($_POST['booking_id'] ?? 0) ?: null;
    if ($bookingId) {
        $bv = $db->prepare("SELECT id FROM service_bookings WHERE id = ?");
        $bv->execute([$bookingId]);
        if (!$bv->fetchColumn()) $bookingId = null;
    }
    $date     = $_POST['assessment_date'] ?? '';
    $type     = $_POST['assessment_type'] ?? $defaultType;
    $status   = $_POST['overall_status'] ?? 'fair';
    $mileage  = $_POST['mileage'] ? (int)$_POST['mileage'] : null;
    $fuel     = $_POST['fuel_level'] ?? 'half';
    $notes    = trim($_POST['notes'] ?? '');

    // Enforce allowed types
    if (!in_array($type, $allowedTypes)) $type = $defaultType;

    $mechId = $role === 'mechanic'
        ? ($linkedId ?: ((int)($_POST['mechanic_id'] ?? 0) ?: null))
        : ($_POST['mechanic_id'] ? (int)$_POST['mechanic_id'] : null);

    if (!$carId) $errors[] = 'Please select a vehicle.';
    if (!$date)  $errors[] = 'Assessment date is required.';

    /* What the vehicle itself says, which is what gets recorded. */
    if ($carId) {
        $cv = $db->prepare("SELECT car_type, client_id, service_client_id FROM cars WHERE id = ?");
        $cv->execute([$carId]);
        $cr = $cv->fetch(PDO::FETCH_ASSOC);
        if (!$cr) {
            $errors[] = 'That vehicle is no longer on file.';
        } else {
            $isClientCar = in_array($cr['car_type'], ['client', 'sale_on_behalf'], true);
            $ownerId     = (int)($cr['client_id'] ?: $cr['service_client_id']);

            if ($assessFor === 'client' && !$isClientCar) {
                $errors[] = 'That vehicle is Mascardi stock, so the assessment cannot be billed to a client. '
                          . 'Choose Mascardi Inventory, or pick a client vehicle.';
            } elseif ($assessFor === 'internal' && $isClientCar) {
                $errors[] = 'That vehicle belongs to a client, so the assessment cannot be billed internally. '
                          . 'Choose Client, or pick a vehicle from stock.';
            } elseif ($assessFor === 'client') {
                /* A client car whose owner was detached can still be assessed:
                   the vehicle carries the owner's name. What is refused is
                   naming a *different* client than the one it belongs to. */
                if ($clientId && $ownerId && $clientId !== $ownerId) {
                    $errors[] = 'That vehicle is registered to a different client. '
                              . 'Pick the client first and the list will show only their vehicles.';
                } elseif (!$ownerId) {
                    /* Nobody is on file for this vehicle. Whoever happened to
                       be selected in the picker is not evidence that the car is
                       theirs, so nothing is recorded and the document falls back
                       to the owner's name carried on the vehicle itself.
                       Attaching it here would be a guess wearing the clothes of
                       a fact. */
                    $clientId = null;
                } elseif (!$clientId) {
                    $clientId = $ownerId;
                }
            }
        }
    }

    if (empty($errors)) {
        $db->beginTransaction();
        try {
            $db->prepare("INSERT INTO car_assessments (car_id, client_id, bill_to, booking_id, mechanic_id, assessment_date, assessment_type, overall_status, mileage, fuel_level, notes) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
               ->execute([$carId, $clientId, $assessFor, $bookingId, $mechId, $date, $type, $status, $mileage, $fuel, $notes]);
            $assessmentId = (int)$db->lastInsertId();

            // Save part-level checklist
            $parts  = $_POST['part_name']      ?? [];
            $conds  = $_POST['part_condition'] ?? [];
            $pnotes = $_POST['part_notes']     ?? [];
            $cats   = $_POST['part_category']  ?? [];

            $ins = $db->prepare("INSERT INTO assessment_items (assessment_id, part_category, part_name, `condition`, notes) VALUES (?,?,?,?,?)");
            foreach ($parts as $idx => $pname) {
                if (!$pname) continue;
                $ins->execute([$assessmentId, $cats[$idx] ?? '', $pname, $conds[$idx] ?? 'good', $pnotes[$idx] ?? '']);
            }

            // Only update the car status for arrival assessments — this confirms
            // the vehicle has physically arrived on the lot. For all other types
            // (pre_delivery, client_service, yard) the car is already somewhere and
            // the assessment is just an inspection; leave the status unchanged so the
            // car list shows the correct real-world location.
            // Moving a car to 'in_workshop' requires an explicit Check-In action.
            if ($type === 'arrival') {
                $db->prepare("UPDATE cars SET status='arrived' WHERE id=?")->execute([$carId]);
            }

            $db->commit();

            /* The photographs, after the commit rather than inside it. Writing
               files is not transactional — a rolled-back transaction would
               leave the images on disk anyway — and a photograph that will not
               store must not throw away an assessment somebody has just spent
               ten minutes filling in. Anything that fails is reported on the
               next page instead. */
            $photoProblems = [];
            if (!empty($_FILES['photos']['name'])) {
                $photoProblems = assessmentImagesSave(
                    $db, $assessmentId, $_FILES['photos'],
                    $_POST['photo_caption'] ?? [], $_POST['photo_source'] ?? [],
                    (int)($user['id'] ?? 0) ?: null
                );
            }

            logActivity('create', 'assessments', $assessmentId, "New {$type} assessment for car #{$carId} — status: {$status}");
            if ($photoProblems) {
                setFlash('warning', 'Assessment saved, but some photographs did not attach: '
                                    . implode('; ', array_slice($photoProblems, 0, 3)));
            } else {
                setFlash('success', 'Assessment saved successfully.');
            }
            redirect(BASE_URL . '/modules/assessments/view.php?id=' . $assessmentId);
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $errors[] = 'Save failed: ' . $e->getMessage();
        }
    }
}

// Re-populate on validation error
$postConditions = $_POST['part_condition'] ?? [];
$postNotes      = $_POST['part_notes']     ?? [];
$postCarId      = (int)($_POST['car_id']          ?? $preCarId);
/* Which side the form opens on. After a failed submit it is whatever was
   chosen; arriving with a vehicle already named (a booking, a job card) it is
   whatever that vehicle is; otherwise the client side, because that is the
   commoner job and the one with a customer waiting. */
$postFor = $_POST['assessment_for'] ?? null;
if ($postFor !== 'client' && $postFor !== 'internal') {
    $postFor = $postCarId && !isset($carOwnerOf[$postCarId]) ? 'internal' : 'client';
}
$postClientId = (int)($_POST['client_id'] ?? ($carOwnerOf[$postCarId] ?? 0));
$postMechId     = (int)($_POST['mechanic_id']     ?? ($role === 'mechanic' ? $linkedId : 0));
$postDate       = $_POST['assessment_date']  ?? date('Y-m-d');
$postType       = in_array($_POST['assessment_type'] ?? '', $allowedTypes) ? $_POST['assessment_type'] : $defaultType;
$postStatus     = $_POST['overall_status']   ?? 'fair';
$postMileage    = $_POST['mileage']          ?? '';
$postFuel       = $_POST['fuel_level']       ?? 'half';
$postGeneralNotes = $_POST['notes']          ?? '';

// Type metadata
$typesMeta = [
    'arrival'        => ['Vehicle Intake Protocol',   'fa-anchor',          '#0284c7'],
    'pre_delivery'   => ['Pre-Delivery',              'fa-flag-checkered',  '#16a34a'],
    /* MQC on the floor; the column has always called it 'workshop'. Teal so it
       is not mistaken for intake blue or pre-delivery green at a glance. */
    'workshop'       => ['Mechanical Quality Check', 'fa-screwdriver-wrench', '#0f766e'],
    'client_service' => ['Client Service Assessment', 'fa-user-check',      '#7c3aed'],
    'yard'           => ['Showroom Assessment',        'fa-warehouse',       '#d97706'],
];

include __DIR__ . '/../../includes/header.php';
?>

<?php
/* Step 3 of the workshop's nine. */
wfRail(wfStepOf('assessments'), wfContext([
    'car_id'     => $preCarId,
    'booking_id' => $preBookingId,
]));
?>

<?php if ($preBooking): ?>
<div class="alert alert-info d-flex align-items-start gap-2 py-2 mb-3">
    <i class="fa fa-calendar-check mt-1"></i>
    <div>
        Assessing the vehicle from service booking
        <a href="<?= BASE_URL ?>/modules/service_bookings/view.php?id=<?= (int)$preBooking['id'] ?>" class="fw-semibold"><?= e($preBooking['booking_number']) ?></a><?php if ($preBooking['client_name']): ?>
        for <?= e($preBooking['client_name']) ?><?php endif; ?>.
        <?php if (!empty($preBooking['service_type'])): ?>
        <div class="small text-muted mt-1">
            Booked for: <?= e($preBooking['service_type']) ?><?php if (!empty($preBooking['description'])): ?> — <?= e($preBooking['description']) ?><?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0"><i class="fa fa-clipboard-check me-2 text-primary"></i>New Assessment</h5>
    <a href="index.php" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back</a>
</div>

<?php if ($errors): ?>
<div class="alert alert-danger mb-3">
    <i class="fa fa-circle-exclamation me-2"></i>
    <?php foreach ($errors as $err) echo e($err) . ' '; ?>
</div>
<?php endif; ?>

<?php if(true): ?>

<form method="POST" id="assessmentForm" enctype="multipart/form-data">
<?php /* Keeps the booking this assessment belongs to across a failed submit. */ ?>
<input type="hidden" name="booking_id" value="<?= (int)($_POST['booking_id'] ?? $preBookingId) ?>">

<!-- ── Vehicle & Assessment Details ─────────────────────────────────────── -->
<div class="card mb-4">
    <div class="card-header"><i class="fa fa-car me-2"></i>Vehicle &amp; Assessment Details</div>
    <div class="card-body">
        <div class="row g-3">

            <?php /* ── Who is this for ───────────────────────────────────────
                     The choice comes first because it changes what the rest of
                     the card means. Picking the client first also makes the
                     vehicle list short and certain: a customer's own cars,
                     rather than every registration in the yard. */ ?>
            <div class="col-12">
                <label class="form-label">Who is this assessment for? <span class="text-danger">*</span></label>
                <div class="d-flex gap-2 flex-wrap">
                    <div class="type-option">
                        <input type="radio" name="assessment_for" id="for_client" value="client"
                               class="type-radio" <?= $postFor === 'client' ? 'checked' : '' ?>>
                        <label for="for_client" class="type-btn" style="--type-color:#7c3aed">
                            <i class="fa fa-user-check"></i> A Client
                        </label>
                    </div>
                    <div class="type-option">
                        <input type="radio" name="assessment_for" id="for_internal" value="internal"
                               class="type-radio" <?= $postFor === 'internal' ? 'checked' : '' ?>>
                        <label for="for_internal" class="type-btn" style="--type-color:#d97706">
                            <i class="fa fa-warehouse"></i> Mascardi Inventory
                        </label>
                    </div>
                </div>
                <div class="form-text" id="forHint"></div>
            </div>

            <div class="col-md-5" id="clientPickWrap">
                <label class="form-label">Client <span class="text-danger">*</span></label>
                <select name="client_id" class="form-select select2" id="clientPick">
                    <option value="">— Select client —</option>
                    <?php foreach ($clients as $cl): ?>
                    <option value="<?= (int)$cl['id'] ?>"
                            data-phone="<?= e($cl['phone'] ?? '') ?>"
                            data-email="<?= e($cl['email'] ?? '') ?>"
                            data-kra="<?= e($cl['kra_pin'] ?? '') ?>"
                            data-idno="<?= e($cl['id_number'] ?? '') ?>"
                            <?= $postClientId === (int)$cl['id'] ? 'selected' : '' ?>>
                        <?= e($cl['name']) ?>
                        (<?= count($carsByClient[(int)$cl['id']] ?? []) ?>
                         vehicle<?= count($carsByClient[(int)$cl['id']] ?? []) === 1 ? '' : 's' ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
                <?php if (!$clients): ?>
                <div class="form-text text-warning-emphasis">
                    <i class="fa fa-triangle-exclamation me-1"></i>
                    No client has a vehicle on file yet. Register the client with their
                    vehicle details first and it will appear here.
                </div>
                <?php endif; ?>
            </div>

            <div class="col-md-5">
                <label class="form-label">Vehicle <span class="text-danger">*</span></label>
                <select name="car_id" class="form-select select2" id="carPick" required>
                    <option value="">— Select vehicle —</option>
                </select>
                <div class="form-text" id="carHint"></div>
            </div>

            <?php /* Filled in by the browser from the vehicle and client already
                     chosen -- nothing here is typed, and nothing here is posted.
                     It exists so the person assessing can see they have the right
                     car and the right customer before they start. */ ?>
            <div class="col-12" id="partyPanel" hidden>
                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="border rounded-3 h-100" style="border-color:#e2e8f0!important">
                            <div class="px-3 py-2 fw-semibold d-flex align-items-center gap-2"
                                 style="background:#f8fafc;border-bottom:1px solid #e2e8f0;font-size:13px;border-radius:.5rem .5rem 0 0">
                                <i class="fa fa-user" id="partyIcon"></i><span id="partyTitle">Client</span>
                            </div>
                            <div class="px-3 py-2" style="font-size:13px" id="partyBody"></div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="border rounded-3 h-100" style="border-color:#e2e8f0!important">
                            <div class="px-3 py-2 fw-semibold d-flex align-items-center gap-2"
                                 style="background:#f8fafc;border-bottom:1px solid #e2e8f0;font-size:13px;border-radius:.5rem .5rem 0 0">
                                <i class="fa fa-car"></i><span>Vehicle</span>
                            </div>
                            <div class="px-3 py-2" style="font-size:13px" id="vehicleBody"></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-4">
                <label class="form-label">Assessed By (Mechanic)</label>
                <select name="mechanic_id" class="form-select select2">
                    <option value="">— Select mechanic —</option>
                    <?php foreach ($mechanics as $m): ?>
                    <option value="<?= $m['id'] ?>" <?= $postMechId === (int)$m['id'] ? 'selected' : '' ?>>
                        <?= e($m['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-md-3">
                <label class="form-label">Date <span class="text-danger">*</span></label>
                <input type="date" name="assessment_date" class="form-control" value="<?= e($postDate) ?>" required>
            </div>

            <!-- Assessment Type -->
            <div class="col-md-6">
                <label class="form-label">Assessment Type</label>
                <div class="d-flex gap-2 flex-wrap">
                    <?php foreach ($allowedTypes as $val):
                        [$lbl, $icon, $color] = $typesMeta[$val];
                    ?>
                    <div class="type-option">
                        <input type="radio" name="assessment_type" id="type_<?= $val ?>" value="<?= $val ?>"
                            class="type-radio"
                            <?= $postType === $val ? 'checked' : '' ?>
                            <?= count($allowedTypes) === 1 ? 'required' : '' ?>>
                        <label for="type_<?= $val ?>" class="type-btn" style="--type-color:<?= $color ?>">
                            <i class="fa <?= $icon ?>"></i> <?= $lbl ?>
                        </label>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Overall Status -->
            <div class="col-md-4">
                <label class="form-label">Overall Condition</label>
                <div class="d-flex gap-2 flex-wrap">
                    <?php
                    $statuses = ['excellent'=>['#16a34a','Excellent'],'good'=>['#2563eb','Good'],'fair'=>['#d97706','Fair'],'poor'=>['#ea580c','Poor'],'critical'=>['#dc2626','Critical']];
                    foreach ($statuses as $val => [$color, $lbl]):
                    ?>
                    <div>
                        <input type="radio" name="overall_status" id="os_<?= $val ?>" value="<?= $val ?>"
                            class="os-radio" <?= $postStatus === $val ? 'checked' : '' ?>>
                        <label for="os_<?= $val ?>" class="os-btn" style="--os-color:<?= $color ?>"><?= $lbl ?></label>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="col-md-2">
                <label class="form-label">Mileage (km)</label>
                <input type="number" name="mileage" class="form-control" min="0" value="<?= e($postMileage) ?>" placeholder="e.g. 45000">
            </div>

            <div class="col-md-4">
                <label class="form-label">Fuel Level</label>
                <div class="fuel-gauge">
                    <?php $fuelOpts = ['empty'=>'E','quarter'=>'¼','half'=>'½','three_quarter'=>'¾','full'=>'F'];
                    foreach ($fuelOpts as $val => $lbl): ?>
                    <input type="radio" name="fuel_level" id="fuel_<?= $val ?>" value="<?= $val ?>"
                        class="fuel-radio" <?= $postFuel === $val ? 'checked' : '' ?>>
                    <label for="fuel_<?= $val ?>" class="fuel-btn"><?= $lbl ?></label>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="col-12">
                <label class="form-label">General Notes</label>
                <textarea name="notes" class="form-control" rows="2" placeholder="Overall observations about the vehicle..."><?= e($postGeneralNotes) ?></textarea>
            </div>
        </div>
    </div>
</div>

<!-- ── Parts Checklist ───────────────────────────────────────────────────── -->
<div class="d-flex align-items-center justify-content-between mb-3">
    <h6 class="mb-0 fw-semibold"><i class="fa fa-list-check me-2 text-primary"></i>Parts Condition Checklist</h6>
    <div class="d-flex align-items-center gap-3">
        <span class="text-muted small" id="progressText">0 / <?= count($allParts) ?> assessed</span>
        <span class="badge bg-danger d-none" id="globalIssuesBadge">0 issues</span>
        <button type="button" class="btn btn-sm btn-outline-success" id="markAllGoodBtn">
            <i class="fa fa-check-double me-1"></i>Mark All Good
        </button>
    </div>
</div>

<?php
$idx = 0;
$catIcons = ['Exterior'=>'fa-car-side','Lighting'=>'fa-lightbulb','Wheels & Tyres'=>'fa-circle-dot','Interior'=>'fa-couch','Electronics'=>'fa-microchip','Engine & Mechanical'=>'fa-gears','Documents'=>'fa-file-lines'];
foreach ($partsList as $category => $parts):
    $icon = $catIcons[$category] ?? 'fa-box';
?>
<div class="assess-category mb-3" data-category="<?= e($category) ?>">
    <div class="assess-cat-header" onclick="toggleCat(this)">
        <div class="d-flex align-items-center gap-2">
            <i class="fa fa-chevron-down assess-chevron" style="font-size:12px;transition:transform .2s"></i>
            <i class="fa <?= $icon ?> text-primary"></i>
            <span class="fw-semibold"><?= e($category) ?></span>
            <span class="badge bg-light text-dark border ms-1"><?= count($parts) ?></span>
        </div>
        <div class="d-flex align-items-center gap-2">
            <span class="badge bg-danger cat-issues-badge d-none">0 issues</span>
            <button type="button" class="btn btn-xs btn-outline-success cat-mark-good" onclick="event.stopPropagation(); markCatGood(this)">
                <i class="fa fa-check me-1"></i>All Good
            </button>
        </div>
    </div>
    <div class="assess-cat-body">
        <?php foreach ($parts as $part):
            $savedCond = $postConditions[$idx] ?? 'good';
            $savedNote = $postNotes[$idx] ?? '';
        ?>
        <div class="assess-part-row" data-idx="<?= $idx ?>">
            <input type="hidden" name="part_name[<?= $idx ?>]"     value="<?= e($part) ?>">
            <input type="hidden" name="part_category[<?= $idx ?>]" value="<?= e($category) ?>">
            <span class="assess-part-name"><?= e($part) ?></span>
            <div class="cond-group" role="group">
                <?php
                $conditions = ['good'=>['fa-check','Good','cond-good'],'minor_damage'=>['fa-triangle-exclamation','Minor','cond-minor'],'major_damage'=>['fa-circle-xmark','Major','cond-major'],'missing'=>['fa-ban','Missing','cond-missing'],'needs_service'=>['fa-wrench','Service','cond-service']];
                foreach ($conditions as $cval => [$icon2, $clbl, $cls]):
                ?>
                <input type="radio" name="part_condition[<?= $idx ?>]" id="c<?= $idx ?>_<?= $cval ?>"
                    value="<?= $cval ?>" class="cond-radio"
                    <?= $savedCond === $cval ? 'checked' : '' ?>
                    onchange="onCondChange(this)">
                <label for="c<?= $idx ?>_<?= $cval ?>" class="cond-btn <?= $cls ?>">
                    <i class="fa <?= $icon2 ?>"></i><span><?= $clbl ?></span>
                </label>
                <?php endforeach; ?>
            </div>
            <div class="assess-part-notes" style="<?= $savedCond === 'good' ? 'display:none' : '' ?>">
                <input type="text" name="part_notes[<?= $idx ?>]" class="form-control form-control-sm"
                    placeholder="Describe the issue…" value="<?= e($savedNote) ?>">
            </div>
        </div>
        <?php $idx++; endforeach; ?>
    </div>
</div>
<?php endforeach; ?>

<div style="height:80px"></div>

<?php /* Photographs of the vehicle as found. Nothing is attached yet, so the
         panel opens with an empty queue. */ ?>
<?php $existing = []; include __DIR__ . '/_photos.php'; ?>

<div class="assess-footer no-print">
    <div class="d-flex align-items-center gap-4">
        <div>
            <span class="fw-bold fs-5 text-danger" id="issueCount">0</span>
            <span class="text-muted small ms-1">issues found</span>
        </div>
        <div class="vr"></div>
        <div class="text-muted small" id="footerProgress">0 / <?= count($allParts) ?> parts reviewed</div>
    </div>
    <div class="d-flex gap-2">
        <a href="index.php" class="btn btn-outline-secondary">Cancel</a>
        <button type="submit" class="btn btn-primary px-4">
            <i class="fa fa-save me-2"></i>Save Assessment
        </button>
    </div>
</div>

</form>
<?php endif; ?>

<?php
$totalParts = count($allParts);
/* ── What the browser needs to fill the two panels in ──────────────────────
   Handed over as data rather than fetched: the whole list is already in memory
   here, and a picker that has to wait for the network to tell you whose car
   you are holding is a picker people stop trusting. */
$jsCars = [];
foreach ($cars as $c) {
    $jsCars[] = [
        'id'    => (int)$c['id'],
        'kind'  => in_array($c['car_type'], $clientCarTypes, true) ? 'client' : 'internal',
        'owner' => (int)($c['client_id'] ?: $c['service_client_id']),
        'label' => trim($c['make'] . ' ' . $c['model'] . ' ' . $c['year']),
        'reg'   => strtoupper((string)$c['registration_number']),
        'vin'   => (string)$c['chassis_number'],
        'colour'=> (string)$c['color'],
        'fuel'  => (string)$c['fuel_type'],
        'gear'  => (string)$c['transmission'],
        'miles' => $c['mileage'] !== null ? (int)$c['mileage'] : null,
        'type'  => (string)$c['car_type'],
        'owner_name'  => (string)($c['linked_client_name'] ?: $c['owner_name']),
        'owner_phone' => (string)$c['owner_phone'],
        'owner_email' => (string)$c['owner_email'],
    ];
}
$carsJson   = json_encode($jsCars, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$houseJson  = json_encode($houseParty, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$presetCar  = (int)$postCarId;
$presetFor  = $postFor === 'internal' ? 'internal' : 'client';
/* A vehicle handed over by a booking or a job card is not up for debate:
   locking the choice stops the assessment being attached to a different car
   than the one that was booked in. */
$lockedCar  = ($preBookingId && $preCarId) ? 1 : 0;

$extraJs = <<<SCRIPT
<script>
var totalParts = {$totalParts};

function onCondChange(radio) {
    var row = radio.closest('.assess-part-row');
    var notes = row.querySelector('.assess-part-notes');
    if (notes) notes.style.display = radio.value === 'good' ? 'none' : '';
    updateCounts();
}

function updateCounts() {
    var rows = document.querySelectorAll('.assess-part-row');
    var issues = 0, touched = 0;
    rows.forEach(function (row) {
        var checked = row.querySelector('input[type=radio]:checked');
        if (checked) { touched++; if (checked.value !== 'good') issues++; }
    });
    document.getElementById('issueCount').textContent    = issues;
    document.getElementById('progressText').textContent  = touched + ' / ' + totalParts + ' assessed';
    document.getElementById('footerProgress').textContent = touched + ' / ' + totalParts + ' parts reviewed';
    var gb = document.getElementById('globalIssuesBadge');
    if (issues > 0) { gb.textContent = issues + ' issue' + (issues > 1 ? 's' : ''); gb.classList.remove('d-none'); }
    else gb.classList.add('d-none');
    document.querySelectorAll('.assess-category').forEach(function (cat) {
        var catIssues = 0;
        cat.querySelectorAll('.assess-part-row').forEach(function (r) {
            var c = r.querySelector('input[type=radio]:checked');
            if (c && c.value !== 'good') catIssues++;
        });
        var badge = cat.querySelector('.cat-issues-badge');
        if (badge) {
            if (catIssues > 0) { badge.textContent = catIssues + ' issue' + (catIssues > 1 ? 's' : ''); badge.classList.remove('d-none'); }
            else badge.classList.add('d-none');
        }
    });
    var worstVal = 0;
    rows.forEach(function (row) {
        var c = row.querySelector('input[type=radio]:checked');
        if (!c) return;
        var rank = {good:0, needs_service:1, minor_damage:2, major_damage:3, missing:4};
        worstVal = Math.max(worstVal, rank[c.value] || 0);
    });
    var osMap = {0:'excellent',1:'good',2:'fair',3:'poor',4:'critical'};
    var sr = document.getElementById('os_' + (osMap[worstVal] || 'fair'));
    if (sr && !document.querySelector('.os-radio:checked[data-user-set]')) sr.checked = true;
}

function toggleCat(header) {
    var body = header.nextElementSibling;
    var chevron = header.querySelector('.assess-chevron');
    var open = body.style.display !== 'none';
    body.style.display = open ? 'none' : '';
    chevron.style.transform = open ? 'rotate(-90deg)' : 'rotate(0deg)';
}

function markCatGood(btn) {
    btn.closest('.assess-category').querySelectorAll('.assess-part-row').forEach(function (row) {
        var goodRadio = row.querySelector('input[value="good"]');
        if (goodRadio) { goodRadio.checked = true; var n = row.querySelector('.assess-part-notes'); if (n) n.style.display = 'none'; }
    });
    updateCounts();
}

document.getElementById('markAllGoodBtn') && document.getElementById('markAllGoodBtn').addEventListener('click', function () {
    document.querySelectorAll('input[type=radio][value="good"]').forEach(function (r) { if (r.name.startsWith('part_condition')) r.checked = true; });
    document.querySelectorAll('.assess-part-notes').forEach(function (n) { n.style.display = 'none'; });
    updateCounts();
});

document.querySelectorAll('.os-radio').forEach(function (r) {
    r.addEventListener('change', function () {
        document.querySelectorAll('.os-radio').forEach(function(x){ x.dataset.userSet = ''; });
        this.dataset.userSet = 'yes';
    });
});

updateCounts();

/* ── Client or inventory ───────────────────────────────────────────────────
   One list of every vehicle in the yard told the assessor nothing about which
   of two jobs they were doing. Choosing first, then choosing the customer,
   leaves a vehicle list that is short enough to be certain about -- and fills
   in the details that were already captured the day the client was registered,
   so nobody retypes a phone number off a screen and gets it wrong.

   Everything below is display. The server checks the pairing again and takes
   the vehicle's word over the form's. */
(function () {
    var CARS   = {$carsJson};
    var HOUSE  = {$houseJson};
    var LOCKED = {$lockedCar};

    var carPick    = document.getElementById('carPick');
    var clientPick = document.getElementById('clientPick');
    var clientWrap = document.getElementById('clientPickWrap');
    var panel      = document.getElementById('partyPanel');
    if (!carPick) return;

    var wantCar    = {$presetCar};
    var jq = window.jQuery;

    function mode() {
        var r = document.querySelector('input[name="assessment_for"]:checked');
        return r ? r.value : '{$presetFor}';
    }
    function clientId() { return parseInt(clientPick && clientPick.value, 10) || 0; }

    function esc(v) { return (v === null || v === undefined || v === '') ? '' : String(v); }
    function row(label, value) {
        if (!esc(value)) return '';
        var d = document.createElement('div');
        d.className = 'd-flex gap-2';
        var k = document.createElement('span');
        k.className = 'text-muted'; k.style.minWidth = '74px'; k.textContent = label;
        var v = document.createElement('span');
        v.className = 'fw-semibold'; v.textContent = value;
        d.appendChild(k); d.appendChild(v);
        return d.outerHTML;
    }

    /* Rebuilt rather than hidden: select2 reads the options it is given, and
       an option that is merely hidden is still an option it will offer. */
    function fillCars() {
        var m = mode(), cid = clientId();
        var list = CARS.filter(function (c) {
            if (c.kind !== m) return false;
            if (m !== 'client') return true;
            /* Deleting a client detaches their cars rather than removing them
               (cars.client_id is ON DELETE SET NULL), so a vehicle with nobody
               on file is a real thing that still has to be assessable. It is
               offered whoever is picked, and labelled, rather than being
               filtered into somewhere nobody can reach it. */
            if (!c.owner) return true;
            return cid ? c.owner === cid : false;
        });
        var keep = parseInt(carPick.value, 10) || wantCar || 0;
        carPick.innerHTML = '';
        var none = document.createElement('option');
        none.value = '';
        none.textContent = list.length ? '— Select vehicle —'
                         : (m === 'client'
                             ? (cid ? '— This client has no vehicle on file —' : '— Choose a client first —')
                             : '— No vehicle in stock to assess —');
        carPick.appendChild(none);
        list.forEach(function (c) {
            var o = document.createElement('option');
            o.value = c.id;
            o.textContent = c.label + (c.reg ? ' — ' + c.reg : '') + (c.vin ? ' — ' + c.vin : '')
                          + (m === 'client' && !c.owner ? '  [no client on file]' : '');
            if (c.id === keep) o.selected = true;
            carPick.appendChild(o);
        });
        if (jq && jq.fn.select2 && jq(carPick).data('select2')) jq(carPick).trigger('change.select2');
        paint();
    }

    function paint() {
        var m = mode();
        var car = CARS.filter(function (c) { return c.id === (parseInt(carPick.value, 10) || 0); })[0] || null;

        document.getElementById('forHint').textContent = m === 'client'
            ? 'The client\u2019s own details and vehicle are already on file \u2014 pick them and the rest fills itself in.'
            : 'An internal inspection of Mascardi stock. The work is billed to the yard, not to a customer.';

        clientWrap.hidden = (m !== 'client');
        if (clientPick) clientPick.required = (m === 'client');

        var title = document.getElementById('partyTitle');
        var icon  = document.getElementById('partyIcon');
        var body  = document.getElementById('partyBody');
        var veh   = document.getElementById('vehicleBody');

        if (m === 'client') {
            var opt = clientPick && clientPick.selectedOptions[0];
            var nm  = (opt && opt.value) ? opt.textContent.replace(/\s*\([^)]*\)\s*$/, '').trim()
                                         : (car ? car.owner_name : '');
            title.textContent = 'Client';
            icon.className = 'fa fa-user';
            body.innerHTML = nm
                ? (row('Name', nm)
                   + row('Phone', (opt && opt.dataset.phone) || (car && car.owner_phone))
                   + row('Email', (opt && opt.dataset.email) || (car && car.owner_email))
                   + row('ID no.', opt && opt.dataset.idno)
                   + row('KRA PIN', opt && opt.dataset.kra))
                : '<span class="text-muted">Pick a client to see their details.</span>';
        } else {
            title.textContent = 'Billed to';
            icon.className = 'fa fa-warehouse';
            body.innerHTML = row('Name', HOUSE.name) + row('Phone', HOUSE.phone)
                           + row('Email', HOUSE.email) + row('KRA PIN', HOUSE.kra)
                           + '<div class="text-muted mt-1" style="font-size:12px">'
                           + 'Internal inspection of the yard\u2019s own stock.</div>';
        }

        veh.innerHTML = car
            ? (row('Vehicle', car.label) + row('Reg.', car.reg) + row('Chassis', car.vin)
               + row('Colour', car.colour) + row('Fuel', car.fuel) + row('Gearbox', car.gear)
               + row('Mileage', car.miles === null ? '' : car.miles.toLocaleString() + ' km'))
            : '<span class="text-muted">Pick a vehicle to see its details.</span>';

        document.getElementById('carHint').textContent = car && m === 'client' && !car.owner
            ? 'This vehicle has no client record attached — the owner\u2019s name on the vehicle will be used.'
            : '';

        panel.hidden = false;
    }

    document.querySelectorAll('input[name="assessment_for"]').forEach(function (r) {
        r.addEventListener('change', function () { wantCar = 0; fillCars(); });
    });
    if (clientPick) {
        clientPick.addEventListener('change', function () { wantCar = 0; fillCars(); });
        if (jq) jq(clientPick).on('select2:select select2:clear', function () { wantCar = 0; fillCars(); });
    }
    carPick.addEventListener('change', paint);
    if (jq) jq(carPick).on('select2:select select2:clear', paint);

    if (LOCKED) {
        /* Came in from a booking: the vehicle is settled, so neither side of
           the choice can move it. */
        document.querySelectorAll('input[name="assessment_for"]').forEach(function (r) { r.disabled = true; });
        if (clientPick) clientPick.disabled = true;
    }

    fillCars();
})();
</script>
SCRIPT;
include __DIR__ . '/../../includes/footer.php';
?>
