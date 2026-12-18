<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/workflow.php';
requireWrite('parts_requests');
$pageTitle = 'New Quote Request';
$db   = getDB();
$user = authUser();

// ── Inline migration (runs once, safe to repeat) ──────────────────────────
foreach ([
    "ALTER TABLE parts_requests MODIFY COLUMN mechanic_id INT NULL",
    "ALTER TABLE parts_requests ADD COLUMN quick_assessment_id INT NULL AFTER request_number",
    "ALTER TABLE parts_requests ADD COLUMN client_name      VARCHAR(150) NULL",
    "ALTER TABLE parts_requests ADD COLUMN client_phone     VARCHAR(50)  NULL",
    "ALTER TABLE parts_requests ADD COLUMN client_email     VARCHAR(150) NULL",
    "ALTER TABLE parts_requests ADD COLUMN car_make         VARCHAR(100) NULL",
    "ALTER TABLE parts_requests ADD COLUMN car_model        VARCHAR(100) NULL",
    "ALTER TABLE parts_requests ADD COLUMN car_registration VARCHAR(50)  NULL",
    "ALTER TABLE parts_requests ADD COLUMN car_chassis      VARCHAR(100) NULL",
    // The vehicle was only ever free text on a quote request, so its chassis was
    // typed or guessed and then frozen — which is how the same car ended up with
    // one chassis here and another on its service booking. Linking to the actual
    // vehicle lets the number be READ from inventory rather than copied.
    "ALTER TABLE parts_requests ADD COLUMN car_id INT NULL AFTER job_id",
    "CREATE INDEX idx_pr_car ON parts_requests (car_id)",
    "ALTER TABLE parts_request_items ADD COLUMN part_number VARCHAR(100) NULL AFTER id",
] as $_mig) {
    try { $db->exec($_mig); } catch (\Throwable $_e) { /* already applied */ }
}

// Vehicles on the books, so the chassis on a quote comes from inventory rather
// than from whatever was typed. Sold cars are still listed: a quote can be for
// work on a vehicle that has already been handed over.
try {
    $fleet = $db->query(
        "SELECT id, make, model, year, registration_number, chassis_number, car_type
           FROM cars
       ORDER BY make, model"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) { $fleet = []; }

// One-time backfill: link requests raised before car_id existed, but ONLY where
// the identifier picks out a single vehicle. Chassis first, because it is the
// unique one; a registration is trusted only when nothing else shares it.
// Anything ambiguous is left alone rather than linked to a guess.
if (getSetting('parts_requests_car_link_version', '') !== '1') {
    try {
        $db->exec(
            "UPDATE parts_requests pr
                SET pr.car_id = (
                    SELECT CASE WHEN COUNT(*) = 1 THEN MAX(c.id) END FROM cars c
                     WHERE NULLIF(TRIM(pr.car_chassis), '') IS NOT NULL
                       AND c.chassis_number = pr.car_chassis)
              WHERE pr.car_id IS NULL"
        );
        $db->exec(
            "UPDATE parts_requests pr
                SET pr.car_id = (
                    SELECT CASE WHEN COUNT(*) = 1 THEN MAX(c.id) END FROM cars c
                     WHERE NULLIF(TRIM(pr.car_registration), '') IS NOT NULL
                       AND c.registration_number = pr.car_registration)
              WHERE pr.car_id IS NULL"
        );
        $db->prepare("INSERT INTO settings (setting_key, setting_value)
                      VALUES ('parts_requests_car_link_version', '1')
                      ON DUPLICATE KEY UPDATE setting_value = '1'")->execute();
    } catch (\Throwable $e) {
        error_log('parts_requests car backfill: ' . $e->getMessage());
    }
}

$errors = [];

/* ── Arriving from a job card ──────────────────────────────────────────────
   The job card's "Request parts" button has always passed ?job_id=, and this
   page has always ignored it: the mechanic had to find the vehicle and retype
   the client in front of a screen that already knew both. Worse, job_id was
   never written to the row either, so a parts request could not be traced back
   to the work that needed the parts — which is why the job card's own parts
   list could only ever show requests somebody had linked by hand.

   Reading it here closes both halves: the form opens filled in, and the saved
   row remembers which job it belongs to. Everything is taken from the job's
   own vehicle record rather than from the URL, so a tampered-with query string
   cannot put one client's details on another's paperwork. */
wfJobAssessmentMigrate($db);

$preJobId   = (int)($_GET['job_id'] ?? 0);
$preCarId   = (int)($_GET['car_id'] ?? 0);
$preQaId    = (int)($_GET['quick_assessment_id'] ?? 0);
$preJob     = null;
$pre        = ['client_name' => '', 'client_phone' => '', 'client_email' => '',
               'car_make' => '', 'car_model' => '', 'car_registration' => '',
               'car_chassis' => '', 'car_id' => '', 'assessment_id' => ''];

if ($preJobId) {
    try {
        $jq = $db->prepare("
            SELECT j.id, j.job_number, j.car_id, j.quick_assessment_id,
                   c.make, c.model, c.registration_number, c.chassis_number,
                   c.owner_name, c.owner_phone,
                   cl.id AS client_id, cl.name AS client_name,
                   cl.phone AS client_phone, cl.email AS client_email
              FROM workshop_jobs j
         LEFT JOIN cars    c  ON c.id  = j.car_id
         LEFT JOIN clients cl ON cl.id = c.client_id
             WHERE j.id = ?
        ");
        $jq->execute([$preJobId]);
        $preJob = $jq->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) { $preJob = null; }

    if (!$preJob) {
        $preJobId = 0;   // a job that is not there carries nothing
    } else {
        $pre['car_id']           = $preJob['car_id'] ?: '';
        $pre['car_make']         = $preJob['make'] ?? '';
        $pre['car_model']        = $preJob['model'] ?? '';
        $pre['car_registration'] = $preJob['registration_number'] ?? '';
        $pre['car_chassis']      = $preJob['chassis_number'] ?? '';
        $pre['client_name']      = ($preJob['client_name'] ?: ($preJob['owner_name'] ?? ''));
        $pre['client_phone']     = ($preJob['client_phone'] ?: ($preJob['owner_phone'] ?? ''));
        $pre['client_email']     = $preJob['client_email'] ?? '';
        if (!$preQaId && $preJob['quick_assessment_id']) {
            $preQaId = (int)$preJob['quick_assessment_id'];
        }
    }
}

/* A vehicle may also be named on its own, when the request starts from the
   vehicle page rather than from a job card. */
if (!$pre['car_id'] && $preCarId) {
    try {
        $cq = $db->prepare("
            SELECT c.id, c.make, c.model, c.registration_number, c.chassis_number,
                   cl.name AS client_name, cl.phone AS client_phone, cl.email AS client_email
              FROM cars c
         LEFT JOIN clients cl ON cl.id = c.client_id
             WHERE c.id = ?
        ");
        $cq->execute([$preCarId]);
        if ($cr = $cq->fetch(PDO::FETCH_ASSOC)) {
            $pre['car_id']           = $cr['id'];
            $pre['car_make']         = $cr['make'] ?? '';
            $pre['car_model']        = $cr['model'] ?? '';
            $pre['car_registration'] = $cr['registration_number'] ?? '';
            $pre['car_chassis']      = $cr['chassis_number'] ?? '';
            $pre['client_name']      = $pre['client_name'] ?: ($cr['client_name']  ?? '');
            $pre['client_phone']     = $pre['client_phone'] ?: ($cr['client_phone'] ?? '');
            $pre['client_email']     = $pre['client_email'] ?: ($cr['client_email'] ?? '');
        }
    } catch (\Throwable $e) {}
}
if ($preQaId) $pre['assessment_id'] = $preQaId;

/** What a field should show: what was just typed wins over what we prefilled. */
$fieldVal = function (string $k) use ($pre): string {
    if (isset($_POST[$k]) && $_POST[$k] !== '') return (string)$_POST[$k];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') return '';   // cleared on purpose
    return (string)($pre[$k] ?? '');
};

// Quick Assessments for the selector
$assessments = [];
try {
    $assessments = $db->query("
        SELECT qa.id, qa.assessment_number, qa.assessment_date,
               qa.client_name, qa.client_phone,
               COALESCE(NULLIF(qa.client_email,''), cl.email) AS client_email,
               qa.car_make, qa.car_model, qa.car_registration,
               -- A correlated subquery, not a join. Joining on the registration
               -- multiplied the row: an assessment with a blank plate matched every
               -- car with a blank plate, so one assessment appeared once per such
               -- car, and duplicate plates did the same. A scalar subquery can only
               -- ever return one value, so the list is one row per assessment.
               COALESCE(
                   c.chassis_number,
                   -- Only when the plate identifies ONE car. Two vehicles can carry the
                   -- same registration in the records, and taking the lower id put a
                   -- confident but wrong chassis on the quote — one that disagreed with
                   -- what the service booking showed for the very same vehicle. A blank
                   -- field somebody fills in is honest; a wrong chassis on paperwork is not.
                   (SELECT CASE WHEN COUNT(*) = 1 THEN MAX(c2.chassis_number) END
                      FROM cars c2
                     WHERE qa.car_id IS NULL
                       AND NULLIF(TRIM(qa.car_registration), '') IS NOT NULL
                       AND c2.registration_number = qa.car_registration)
               ) AS chassis_number
        FROM quick_assessments qa
        LEFT JOIN clients cl  ON cl.id  = qa.client_id
        LEFT JOIN cars c      ON c.id   = qa.car_id
        ORDER BY qa.id DESC
        LIMIT 150
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) { $assessments = []; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $assessmentId = (int)($_POST['assessment_id'] ?? 0) ?: null;
    // The job this request belongs to, carried through the form as a hidden
    // field so it survives a validation bounce.
    $jobId        = (int)($_POST['job_id'] ?? 0) ?: null;
    if ($jobId) {
        $jv = $db->prepare("SELECT id FROM workshop_jobs WHERE id = ?");
        $jv->execute([$jobId]);
        if (!$jv->fetchColumn()) $jobId = null;
    }
    $clientName   = trim($_POST['client_name']    ?? '');
    $clientPhone  = trim($_POST['client_phone']   ?? '');
    $clientEmail  = trim($_POST['client_email']   ?? '');
    $carMake      = trim($_POST['car_make']        ?? '');
    $carModel     = trim($_POST['car_model']       ?? '');
    $carReg       = strtoupper(trim($_POST['car_registration'] ?? ''));
    $carChassis   = trim($_POST['car_chassis']     ?? '');
    $carId        = (int)($_POST['car_id'] ?? 0) ?: null;

    // When a real vehicle was chosen, its details are the truth — not whatever
    // happens to be sitting in the text boxes.
    if ($carId) {
        $cq = $db->prepare("SELECT make, model, registration_number, chassis_number
                               FROM cars WHERE id = ?");
        $cq->execute([$carId]);
        if ($row = $cq->fetch(PDO::FETCH_ASSOC)) {
            $carMake    = $row['make']  ?: $carMake;
            $carModel   = $row['model'] ?: $carModel;
            $carReg     = $row['registration_number'] ?: $carReg;
            $carChassis = $row['chassis_number']      ?: $carChassis;
        } else {
            $carId = null;
        }
    }
    $notes        = trim($_POST['notes']           ?? '');

    $partNos   = $_POST['part_number'] ?? [];
    $partNames = $_POST['part_name']   ?? [];
    $qtys      = $_POST['qty']         ?? [];
    $itemNotes = $_POST['item_notes']  ?? [];

    // Build validated items list
    $items = [];
    foreach ($partNames as $i => $pname) {
        $pname = trim($pname);
        $qty   = (float)($qtys[$i] ?? 0);
        if (!$pname || $qty <= 0) continue;
        $items[] = [
            'part_number' => trim($partNos[$i] ?? '') ?: null,
            'part_name'   => $pname,
            'qty'         => $qty,
            'notes'       => trim($itemNotes[$i] ?? ''),
        ];
    }

    if (empty($items)) $errors[] = 'Add at least one part to the quote request.';

    if (empty($errors)) {
        $db->beginTransaction();
        try {
            $reqNum = nextNumber('parts_requests', 'request_number', 'QR');
            $db->prepare("
                INSERT INTO parts_requests
                    (request_number, quick_assessment_id, job_id, mechanic_id, requested_by,
                     client_name, client_phone, client_email,
                     car_make, car_model, car_registration, car_chassis, car_id, notes)
                VALUES (?,?,?,?,?, ?,?,?, ?,?,?,?,?,?)
            ")->execute([
                $reqNum, $assessmentId, $jobId, null, $user['id'],
                $clientName ?: null, $clientPhone ?: null, $clientEmail ?: null,
                $carMake ?: null, $carModel ?: null, $carReg ?: null, $carChassis ?: null, $carId,
                $notes ?: null,
            ]);
            $reqId = (int)$db->lastInsertId();

            $ins = $db->prepare("
                INSERT INTO parts_request_items
                    (request_id, part_number, part_name, quantity_requested, unit, notes)
                VALUES (?,?,?,?,?,?)
            ");
            foreach ($items as $it) {
                $ins->execute([$reqId, $it['part_number'], $it['part_name'], $it['qty'], 'piece', $it['notes']]);
            }

            $db->commit();
            logActivity('create', 'parts_requests', $reqId, "Created quote request {$reqNum} with " . count($items) . " item(s)");
            setFlash('success', "Quote request {$reqNum} submitted successfully.");
            redirect(BASE_URL . '/modules/parts_requests/view.php?id=' . $reqId);
        } catch (\Throwable $e) {
            $db->rollBack();
            $errors[] = 'Save failed: ' . $e->getMessage();
        }
    }
}

include __DIR__ . '/../../includes/header.php';
?>

<?php
/* Step 5 of the workshop's nine. The rail is what makes the chain visible:
   whoever is at this desk can see the parts request sits between the job card
   and the quotation, and reach either without going back to a menu. */
wfRail(wfStepOf('parts_requests'), wfContext([
    'job_id' => $preJobId,
    'car_id' => (int)($pre['car_id'] ?: 0),
    'quick_assessment_id' => $preQaId,
]));
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0"><i class="fa fa-file-invoice me-2 text-primary"></i>New Quote Request</h5>
    <a href="index.php" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back</a>
</div>

<?php if ($errors): ?>
<div class="alert alert-danger mb-3">
    <?php foreach ($errors as $err) echo '<div><i class="fa fa-circle-exclamation me-2"></i>' . e($err) . '</div>'; ?>
</div>
<?php endif; ?>

<?php if ($preJob): ?>
<div class="alert alert-info d-flex align-items-center gap-2 py-2 mb-3">
    <i class="fa fa-screwdriver-wrench"></i>
    <span>
        Raising parts for job card
        <a href="<?= BASE_URL ?>/modules/jobs/view.php?id=<?= (int)$preJob['id'] ?>" class="fw-semibold"><?= e($preJob['job_number']) ?></a>
        <?php if ($preJob['make']): ?>
            — <?= e(trim($preJob['make'] . ' ' . $preJob['model'])) ?><?= $preJob['registration_number'] ? ' · ' . e($preJob['registration_number']) : '' ?>
        <?php endif; ?>.
        Client and vehicle below came from that job.
    </span>
</div>
<?php endif; ?>

<form method="POST" id="qrForm">
<?php /* Keeps the job this request was raised against across a failed submit. */ ?>
<input type="hidden" name="job_id" value="<?= (int)($_POST['job_id'] ?? $preJobId) ?>">

    <!-- ── Quick Assessment (top, full width) ─────────────────────────────── -->
    <div class="card mb-4 border-primary border-opacity-50">
        <div class="card-header fw-semibold bg-primary bg-opacity-10">
            <i class="fa fa-magnifying-glass-chart me-2 text-primary"></i>Quick Assessment
            <span class="text-muted fw-normal small ms-1">— select to auto-fill client &amp; vehicle details</span>
        </div>
        <div class="card-body">
            <select name="assessment_id" id="assessmentSelect" class="form-select select2">
                <option value="">— No linked assessment / Walk-in —</option>
                <?php foreach ($assessments as $qa): ?>
                <option value="<?= $qa['id'] ?>"
                        data-client-name="<?= e($qa['client_name']    ?? '') ?>"
                        data-client-phone="<?= e($qa['client_phone']   ?? '') ?>"
                        data-client-email="<?= e($qa['client_email']   ?? '') ?>"
                        data-car-make="<?= e($qa['car_make']       ?? '') ?>"
                        data-car-model="<?= e($qa['car_model']      ?? '') ?>"
                        data-car-reg="<?= e($qa['car_registration'] ?? '') ?>"
                        data-chassis="<?= e($qa['chassis_number']  ?? '') ?>"
                        <?= $fieldVal('assessment_id') === (string)$qa['id'] ? 'selected' : '' ?>>
                    <?= e($qa['assessment_number']) ?>
                    — <?= e($qa['client_name'] ?: 'No name') ?>
                    <?php if ($qa['car_make']): ?>
                     (<?= e(trim($qa['car_make'] . ' ' . $qa['car_model'])) ?><?= $qa['car_registration'] ? ' · ' . e($qa['car_registration']) : '' ?>)
                    <?php endif; ?>
                    — <?= fmtDate($qa['assessment_date']) ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>

    <div class="row g-4 mb-4">

        <!-- ── Client Details ─────────────────────────────────────────────── -->
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header fw-semibold">
                    <i class="fa fa-user me-2 text-primary"></i>Client Details
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Client Name</label>
                        <input type="text" name="client_name" id="clientName" class="form-control"
                               placeholder="Auto-filled from assessment"
                               value="<?= e($fieldVal('client_name')) ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Phone</label>
                        <input type="text" name="client_phone" id="clientPhone" class="form-control"
                               placeholder="Auto-filled from assessment"
                               value="<?= e($fieldVal('client_phone')) ?>">
                    </div>
                    <div>
                        <label class="form-label small fw-semibold">Email</label>
                        <input type="email" name="client_email" id="clientEmail" class="form-control"
                               placeholder="Auto-filled from assessment"
                               value="<?= e($fieldVal('client_email')) ?>">
                    </div>
                </div>
            </div>
        </div>

        <!-- ── Vehicle Details ────────────────────────────────────────────── -->
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header fw-semibold">
                    <i class="fa fa-car me-2 text-primary"></i>Vehicle Details
                </div>
                <div class="card-body">
                    <div class="row g-3">
                                                <div class="col-12">
                            <label class="form-label small fw-semibold">
                                Vehicle from inventory
                                <span class="text-muted fw-normal">— chassis is taken from the record</span>
                            </label>
                            <select name="car_id" id="fleetCar" class="form-select">
                                <option value="">— not one of ours / type it below —</option>
                                <?php foreach ($fleet as $fc): ?>
                                    <option value="<?= (int)$fc['id'] ?>"
                                            data-make="<?= e($fc['make']) ?>"
                                            data-model="<?= e($fc['model']) ?>"
                                            data-reg="<?= e($fc['registration_number'] ?? '') ?>"
                                            data-chassis="<?= e($fc['chassis_number'] ?? '') ?>"
                                            <?= $fieldVal('car_id') === (string)$fc['id'] ? 'selected' : '' ?>>
                                        <?= e(trim(($fc['year'] ? $fc['year'] . ' ' : '') . $fc['make'] . ' ' . $fc['model'])) ?>
                                        <?= $fc['registration_number'] ? ' — ' . e($fc['registration_number']) : '' ?>
                                        <?= $fc['chassis_number'] ? ' · ' . e($fc['chassis_number']) : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text" style="font-size:11.5px">
                                Choosing a vehicle here keeps the chassis on this quote identical to the
                                one on its service booking. Leave it blank only for a vehicle we do not
                                have on file.
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Make</label>
                            <input type="text" name="car_make" id="carMake" class="form-control"
                                   placeholder="e.g. Toyota"
                                   value="<?= e($fieldVal('car_make')) ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Model</label>
                            <input type="text" name="car_model" id="carModel" class="form-control"
                                   placeholder="e.g. Hilux"
                                   value="<?= e($fieldVal('car_model')) ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Registration No.</label>
                            <input type="text" name="car_registration" id="carReg" class="form-control text-uppercase"
                                   placeholder="KDA 000Q"
                                   value="<?= e($fieldVal('car_registration')) ?>"
                                   oninput="this.value=this.value.toUpperCase()">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Chassis Number</label>
                            <input type="text" name="car_chassis" id="carChassis" class="form-control"
                                   placeholder="Auto-filled if linked"
                                   value="<?= e($fieldVal('car_chassis')) ?>">
                        </div>
                    </div>
                </div>
            </div>
        </div>

    </div><!-- /row -->

    <!-- ── Parts Needed ──────────────────────────────────────────────────── -->
    <div class="card mb-4">
        <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
            <span><i class="fa fa-list-ul me-2 text-primary"></i>Parts Needed for Quotation</span>
            <button type="button" class="btn btn-sm btn-outline-primary" id="addPartBtn">
                <i class="fa fa-plus me-1"></i>Add Part
            </button>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover mb-0" id="partsTable">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3" style="width:3%">#</th>
                        <th style="width:15%">Part No.</th>
                        <th>Part Name <span class="text-danger">*</span></th>
                        <th style="width:10%">QTY <span class="text-danger">*</span></th>
                        <th>Note</th>
                        <th style="width:48px"></th>
                    </tr>
                </thead>
                <tbody id="partsBody">
                    <?php
                    $postPartNos   = $_POST['part_number'] ?? [];
                    $postPartNames = $_POST['part_name']   ?? [];
                    $postQtys      = $_POST['qty']         ?? [];
                    $postItemNotes = $_POST['item_notes']  ?? [];
                    $initialRows   = [];
                    if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_array($postPartNames) && count($postPartNames) > 0) {
                        foreach ($postPartNames as $ri => $rName) {
                            $initialRows[] = [
                                'part_number' => (string)($postPartNos[$ri]   ?? ''),
                                'part_name'   => (string)$rName,
                                'qty'         => (string)($postQtys[$ri]      ?? '1'),
                                'notes'       => (string)($postItemNotes[$ri] ?? ''),
                            ];
                        }
                    }
                    if (!$initialRows) {
                        $initialRows[] = ['part_number' => '', 'part_name' => '', 'qty' => '1', 'notes' => ''];
                    }
                    foreach ($initialRows as $rIdx => $rIt):
                    ?>
                    <tr class="part-row">
                        <td class="ps-3 text-muted row-num"><?= $rIdx + 1 ?></td>
                        <td><input type="text" name="part_number[]" class="form-control form-control-sm" placeholder="e.g. OIL-001" value="<?= e($rIt['part_number']) ?>"></td>
                        <td><input type="text" name="part_name[]" class="form-control form-control-sm" placeholder="Part name / description" value="<?= e($rIt['part_name']) ?>" required></td>
                        <td><input type="number" name="qty[]" class="form-control form-control-sm" min="0.01" step="0.01" value="<?= e($rIt['qty'] !== '' ? $rIt['qty'] : '1') ?>" required></td>
                        <td><input type="text" name="item_notes[]" class="form-control form-control-sm" placeholder="Any additional note…" value="<?= e($rIt['notes']) ?>"></td>
                        <td class="pe-2">
                            <button type="button" class="btn btn-xs btn-outline-danger remove-row" title="Remove row">
                                <i class="fa fa-trash"></i>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
    </div>

    <!-- ── Notes + Submit ────────────────────────────────────────────────── -->
    <div class="card mb-4">
        <div class="card-body">
            <label class="form-label fw-semibold">Additional Notes</label>
            <textarea name="notes" class="form-control" rows="3"
                      placeholder="e.g. Parts needed urgently for brake service on KDA 000Q…"><?= e($_POST['notes'] ?? '') ?></textarea>
        </div>
    </div>

    <div class="d-flex justify-content-end gap-2">
        <a href="index.php" class="btn btn-outline-secondary">Cancel</a>
        <button type="submit" class="btn btn-primary px-4">
            <i class="fa fa-paper-plane me-2"></i>Submit Quote Request
        </button>
    </div>

</form>

<?php
$extraJs = <<<'JS'
<script>
(function () {
    function setField(id, val) {
        var el = document.getElementById(id);
        if (el) el.value = val || '';
    }

    // ── Dynamic rows (bound first, zero external library dependency) ─────
    var partsBody  = document.getElementById('partsBody');
    var addPartBtn = document.getElementById('addPartBtn');

    function renumberRows() {
        if (!partsBody) return;
        var rows = partsBody.querySelectorAll('.part-row');
        rows.forEach(function (r, i) {
            var n = r.querySelector('.row-num');
            if (n) n.textContent = i + 1;
            var rm = r.querySelector('.remove-row');
            if (rm) {
                rm.disabled = (rows.length <= 1);
                rm.style.opacity = (rows.length <= 1) ? '0.4' : '';
            }
        });
    }

    function createPartRow() {
        var tr = document.createElement('tr');
        tr.className = 'part-row';
        tr.innerHTML =
            '<td class="ps-3 text-muted row-num"></td>' +
            '<td><input type="text" name="part_number[]" class="form-control form-control-sm" placeholder="e.g. OIL-001"></td>' +
            '<td><input type="text" name="part_name[]" class="form-control form-control-sm" placeholder="Part name / description" required></td>' +
            '<td><input type="number" name="qty[]" class="form-control form-control-sm" min="0.01" step="0.01" value="1" required></td>' +
            '<td><input type="text" name="item_notes[]" class="form-control form-control-sm" placeholder="Any additional note\u2026"></td>' +
            '<td class="pe-2"><button type="button" class="btn btn-xs btn-outline-danger remove-row" title="Remove row"><i class="fa fa-trash"></i></button></td>';
        return tr;
    }

    if (partsBody) {
        partsBody.addEventListener('click', function (e) {
            var btn = e.target.closest && e.target.closest('.remove-row');
            if (!btn) return;
            var rows = partsBody.querySelectorAll('.part-row');
            var row  = btn.closest('.part-row');
            if (!row) return;
            if (rows.length > 1) {
                row.remove();
                renumberRows();
            } else {
                row.querySelectorAll('input').forEach(function (inp) {
                    inp.value = inp.type === 'number' ? '1' : '';
                });
            }
        });
        renumberRows();
    }

    if (addPartBtn && partsBody) {
        addPartBtn.addEventListener('click', function (e) {
            e.preventDefault();
            var newRow = createPartRow();
            partsBody.appendChild(newRow);
            renumberRows();
            var nameInp = newRow.querySelector('input[name="part_name[]"]');
            if (nameInp) nameInp.focus();
        });
    }

    // ── Assessment → auto-fill client + vehicle ──────────────────────────
    var assessSel = document.getElementById('assessmentSelect');
    function applyAssessmentFill() {
        if (!assessSel) return;
        var opt = assessSel.options[assessSel.selectedIndex];
        if (!opt || !opt.value) {
            ['clientName','clientPhone','clientEmail','carMake','carModel','carReg','carChassis']
                .forEach(function (id) { setField(id, ''); });
            return;
        }
        setField('clientName',  opt.dataset.clientName);
        setField('clientPhone', opt.dataset.clientPhone);
        setField('clientEmail', opt.dataset.clientEmail);
        setField('carMake',     opt.dataset.carMake);
        setField('carModel',    opt.dataset.carModel);
        setField('carReg',      (opt.dataset.carReg || '').toUpperCase());
        setField('carChassis',  opt.dataset.chassis);
    }
    if (assessSel) {
        assessSel.addEventListener('change', applyAssessmentFill);
        if (window.jQuery) {
            window.jQuery(assessSel).on('select2:select select2:clear', applyAssessmentFill);
        }
    }

    // ── Vehicle from inventory ───────────────────────────────────────────
    var fleetSel = document.getElementById('fleetCar');
    function applyFleet() {
        if (!fleetSel) return;
        var chassis = document.getElementById('carChassis');
        var opt = fleetSel.options[fleetSel.selectedIndex];
        if (!opt || !opt.value) {
            if (chassis) { chassis.readOnly = false; chassis.title = ''; }
            return;
        }
        setField('carMake',    opt.dataset.make);
        setField('carModel',   opt.dataset.model);
        setField('carReg',     (opt.dataset.reg || '').toUpperCase());
        setField('carChassis', opt.dataset.chassis);
        if (chassis) {
            chassis.readOnly = true;
            chassis.title = 'Taken from the vehicle record. Clear the vehicle above to type one.';
        }
    }
    if (fleetSel) {
        fleetSel.addEventListener('change', applyFleet);
        applyFleet();
    }
})();
</script>
JS;
include __DIR__ . '/../../includes/footer.php';
?>
