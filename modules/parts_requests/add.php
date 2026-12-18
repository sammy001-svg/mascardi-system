<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/workflow.php';
require_once __DIR__ . '/_assessment.php';
requireWrite('parts_requests');
$pageTitle = 'New Quote Request';
$db   = getDB();
$user = authUser();
prAssessmentEnsure($db);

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
        "SELECT c.id, c.make, c.model, c.year, c.registration_number, c.chassis_number, c.car_type,
                COALESCE(cl.name, scl.name, c.owner_name)  AS owner_display_name,
                COALESCE(cl.phone, scl.phone, c.owner_phone) AS owner_display_phone,
                COALESCE(cl.email, scl.email, c.owner_email) AS owner_display_email
           FROM cars c
      LEFT JOIN clients cl  ON cl.id  = c.client_id
      LEFT JOIN clients scl ON scl.id = c.service_client_id
       ORDER BY c.make, c.model"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) { $fleet = []; }

$latestAssessByCar = [];
try {
    $laRows = $db->query("
        SELECT ca.id, ca.car_id, ca.assessment_type, ca.assessment_date, ca.overall_status,
               (SELECT COUNT(*) FROM assessment_items ai
                 WHERE ai.assessment_id = ca.id AND ai.`condition` <> 'good') AS issue_count
          FROM car_assessments ca
          JOIN (
              SELECT car_id, MAX(id) AS max_id
                FROM car_assessments
            GROUP BY car_id
          ) latest ON latest.max_id = ca.id
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($laRows as $lar) {
        [$bShort, $bColor] = prAssessmentBadge($lar['assessment_type'] ?? '');
        $ic = (int)($lar['issue_count'] ?? 0);
        $cond = !empty($lar['overall_status'])
              ? ucfirst((string)$lar['overall_status']) . ($ic > 0 ? " ({$ic} issue" . ($ic === 1 ? '' : 's') . ')' : '')
              : '';
        $latestAssessByCar[(int)$lar['car_id']] = [
            'id'    => (int)$lar['id'],
            'short' => $bShort,
            'color' => $bColor,
            'label' => implode(' · ', array_filter([
                prAssessmentTypeLabel($lar['assessment_type'] ?? ''),
                !empty($lar['assessment_date']) ? fmtDate($lar['assessment_date']) : '',
                $cond,
            ])),
        ];
    }
} catch (\Throwable $e) { $latestAssessByCar = []; }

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

$preJobId    = (int)($_POST['job_id']              ?? $_GET['job_id']              ?? 0);
$preCarId    = (int)($_POST['car_id']              ?? $_GET['car_id']              ?? 0);
$preAssessId = (int)($_POST['car_assessment_id']   ?? $_GET['assessment_id']       ?? 0);
$preQaId     = (int)($_POST['quick_assessment_id'] ?? $_GET['quick_assessment_id'] ?? 0);
$preJob      = null;
$pre         = ['client_name' => '', 'client_phone' => '', 'client_email' => '',
                'car_make' => '', 'car_model' => '', 'car_registration' => '',
                'car_chassis' => '', 'car_id' => ''];

if ($preJobId) {
    try {
        $jq = $db->prepare("
            SELECT j.id, j.job_number, j.car_id, j.booking_id, j.assessment_id, j.quick_assessment_id,
                   c.make, c.model, c.registration_number, c.chassis_number,
                   c.owner_name, c.owner_phone, c.owner_email,
                   COALESCE(cl.name, scl.name, sb.client_name)   AS client_name,
                   COALESCE(cl.phone, scl.phone, sb.client_phone) AS client_phone,
                   COALESCE(cl.email, scl.email, sb.client_email) AS client_email
              FROM workshop_jobs j
         LEFT JOIN cars             c   ON c.id   = j.car_id
         LEFT JOIN clients          cl  ON cl.id  = c.client_id
         LEFT JOIN clients          scl ON scl.id = c.service_client_id
         LEFT JOIN service_bookings sb  ON sb.id  = j.booking_id
             WHERE j.id = ?
        ");
        $jq->execute([$preJobId]);
        $preJob = $jq->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) { $preJob = null; }

    if (!$preJob) {
        $preJobId = 0;   // a job that is not there carries nothing
    } else {
        if (!$preCarId && !empty($preJob['car_id'])) $preCarId = (int)$preJob['car_id'];
        $pre['car_id']           = $preJob['car_id'] ?: '';
        $pre['car_make']         = $preJob['make'] ?? '';
        $pre['car_model']        = $preJob['model'] ?? '';
        $pre['car_registration'] = $preJob['registration_number'] ?? '';
        $pre['car_chassis']      = $preJob['chassis_number'] ?? '';
        $pre['client_name']      = ($preJob['client_name']  ?: ($preJob['owner_name']  ?? ''));
        $pre['client_phone']     = ($preJob['client_phone'] ?: ($preJob['owner_phone'] ?? ''));
        $pre['client_email']     = ($preJob['client_email'] ?: ($preJob['owner_email'] ?? ''));
        if (!$preAssessId && !empty($preJob['assessment_id'])) {
            $preAssessId = (int)$preJob['assessment_id'];
        }
        if (!$preAssessId && !empty($preJob['booking_id'])) {
            try {
                $ba = $db->prepare("SELECT id FROM car_assessments WHERE booking_id = ? ORDER BY id DESC LIMIT 1");
                $ba->execute([(int)$preJob['booking_id']]);
                $preAssessId = (int)($ba->fetchColumn() ?: 0);
            } catch (\Throwable $_e) {}
        }
        if (!$preQaId && !empty($preJob['quick_assessment_id'])) {
            $preQaId = (int)$preJob['quick_assessment_id'];
        }
    }
}

/* Fallback to the latest assessment on the vehicle when arriving from a job or
   vehicle whose job row did not carry assessment_id directly. */
if (!$preAssessId && !$preQaId && $preCarId && isset($latestAssessByCar[$preCarId])) {
    $preAssessId = (int)$latestAssessByCar[$preCarId]['id'];
}

$linkedAssessment = $preAssessId ? prLoadCarAssessment($db, $preAssessId) : null;
if (!$linkedAssessment) $preAssessId = 0;
if ($linkedAssessment) {
    if (!$preCarId && !empty($linkedAssessment['car_id'])) $preCarId = (int)$linkedAssessment['car_id'];
    $pre['car_id']           = $pre['car_id']           ?: ($linkedAssessment['car_id'] ?: '');
    $pre['car_make']         = $pre['car_make']         ?: ($linkedAssessment['make'] ?? '');
    $pre['car_model']        = $pre['car_model']        ?: ($linkedAssessment['model'] ?? '');
    $pre['car_registration'] = $pre['car_registration'] ?: ($linkedAssessment['registration_number'] ?? '');
    $pre['car_chassis']      = $pre['car_chassis']      ?: ($linkedAssessment['chassis_number'] ?? '');
    $pre['client_name']      = $pre['client_name']      ?: ($linkedAssessment['resolved_client_name'] ?? '');
    $pre['client_phone']     = $pre['client_phone']     ?: ($linkedAssessment['resolved_client_phone'] ?? '');
    $pre['client_email']     = $pre['client_email']     ?: ($linkedAssessment['resolved_client_email'] ?? '');
}

$linkedQa = (!$linkedAssessment && $preQaId) ? prLoadQuickAssessment($db, $preQaId) : null;
if (!$linkedQa && !$linkedAssessment) $preQaId = 0;
if ($linkedQa) {
    if (!$preCarId && !empty($linkedQa['car_id'])) $preCarId = (int)$linkedQa['car_id'];
    $pre['car_id']           = $pre['car_id']           ?: ($linkedQa['car_id'] ?: '');
    $pre['car_make']         = $pre['car_make']         ?: ($linkedQa['car_make'] ?? '');
    $pre['car_model']        = $pre['car_model']        ?: ($linkedQa['car_model'] ?? '');
    $pre['car_registration'] = $pre['car_registration'] ?: ($linkedQa['car_registration'] ?? '');
    $pre['car_chassis']      = $pre['car_chassis']      ?: ($linkedQa['resolved_chassis'] ?? '');
    $pre['client_name']      = $pre['client_name']      ?: ($linkedQa['client_name'] ?? '');
    $pre['client_phone']     = $pre['client_phone']     ?: ($linkedQa['client_phone'] ?? '');
    $pre['client_email']     = $pre['client_email']     ?: ($linkedQa['resolved_client_email'] ?? '');
}

/* A vehicle may also be named on its own, when the request starts from the
   vehicle page rather than from a job card. */
if (!$pre['car_id'] && $preCarId) {
    try {
        $cq = $db->prepare("
            SELECT c.id, c.make, c.model, c.registration_number, c.chassis_number,
                   COALESCE(cl.name, scl.name, c.owner_name)   AS client_name,
                   COALESCE(cl.phone, scl.phone, c.owner_phone) AS client_phone,
                   COALESCE(cl.email, scl.email, c.owner_email) AS client_email
              FROM cars c
         LEFT JOIN clients cl  ON cl.id  = c.client_id
         LEFT JOIN clients scl ON scl.id = c.service_client_id
             WHERE c.id = ?
        ");
        $cq->execute([$preCarId]);
        if ($cr = $cq->fetch(PDO::FETCH_ASSOC)) {
            $pre['car_id']           = $cr['id'];
            $pre['car_make']         = $cr['make'] ?? '';
            $pre['car_model']        = $cr['model'] ?? '';
            $pre['car_registration'] = $cr['registration_number'] ?? '';
            $pre['car_chassis']      = $cr['chassis_number'] ?? '';
            $pre['client_name']      = $pre['client_name']  ?: ($cr['client_name']  ?? '');
            $pre['client_phone']     = $pre['client_phone'] ?: ($cr['client_phone'] ?? '');
            $pre['client_email']     = $pre['client_email'] ?: ($cr['client_email'] ?? '');
        }
    } catch (\Throwable $e) {}
}

/** What a field should show: what was just typed wins over what we prefilled. */
$fieldVal = function (string $k) use ($pre): string {
    if (isset($_POST[$k]) && $_POST[$k] !== '') return (string)$_POST[$k];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') return '';   // cleared on purpose
    return (string)($pre[$k] ?? '');
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $carAssessId  = (int)($_POST['car_assessment_id']   ?? 0) ?: null;
    $qaId         = (int)($_POST['quick_assessment_id'] ?? 0) ?: null;
    if ($carAssessId) {
        $av = $db->prepare("SELECT id FROM car_assessments WHERE id = ?");
        $av->execute([$carAssessId]);
        if (!$av->fetchColumn()) $carAssessId = null;
    }
    if ($qaId) {
        $qv = $db->prepare("SELECT id FROM quick_assessments WHERE id = ?");
        $qv->execute([$qaId]);
        if (!$qv->fetchColumn()) $qaId = null;
    }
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
            if (!$carAssessId && !$qaId && $carId && isset($latestAssessByCar[$carId])) {
                $carAssessId = (int)$latestAssessByCar[$carId]['id'];
            }
            $reqNum = nextNumber('parts_requests', 'request_number', 'QR');
            $db->prepare("
                INSERT INTO parts_requests
                    (request_number, quick_assessment_id, assessment_id, job_id, mechanic_id, requested_by,
                     client_name, client_phone, client_email,
                     car_make, car_model, car_registration, car_chassis, car_id, notes)
                VALUES (?,?,?,?,?,?, ?,?,?, ?,?,?,?,?,?)
            ")->execute([
                $reqNum, $qaId, $carAssessId, $jobId, null, $user['id'],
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
    'job_id'              => $preJobId,
    'car_id'              => (int)($pre['car_id'] ?: 0),
    'assessment_id'       => $preAssessId,
    'quick_assessment_id' => $preQaId,
]), null, [], false);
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
<div class="card mb-3" style="border-left:4px solid #0284c7">
    <div class="card-body py-2 px-3 d-flex align-items-center gap-2">
        <i class="fa fa-screwdriver-wrench text-info"></i>
        <span>
            Raising parts for job card
            <a href="<?= BASE_URL ?>/modules/jobs/view.php?id=<?= (int)$preJob['id'] ?>" class="fw-semibold"><?= e($preJob['job_number']) ?></a>
            <?php if ($preJob['make']): ?>
                — <?= e(trim($preJob['make'] . ' ' . $preJob['model'])) ?><?= $preJob['registration_number'] ? ' · ' . e($preJob['registration_number']) : '' ?>
            <?php endif; ?>.
            Assessment, client and vehicle details below are populated automatically.
        </span>
    </div>
</div>
<?php endif; ?>

<form method="POST" id="qrForm">
<?php /* Keeps the job and assessment this request was raised against across a failed submit. */ ?>
<input type="hidden" name="job_id" value="<?= (int)$preJobId ?>">
<input type="hidden" name="car_assessment_id" id="carAssessmentId" value="<?= (int)$preAssessId ?>">
<input type="hidden" name="quick_assessment_id" id="quickAssessmentId" value="<?= (int)$preQaId ?>">

    <!-- ── Assessment (top, full width, auto-filled & locked) ─────────────── -->
    <div class="card mb-4 border-primary border-opacity-50">
        <div class="card-header fw-semibold bg-primary bg-opacity-10">
            <i class="fa fa-clipboard-check me-2 text-primary"></i>Assessment
            <span class="text-muted fw-normal small ms-1">— automatically populated from the workflow</span>
        </div>
        <div class="card-body">
            <div id="assessmentAutoBox"
                 class="form-control d-flex align-items-center gap-2 flex-wrap"
                 style="background:var(--surface-alt,#f8fafc);cursor:default;min-height:40px"
                 aria-readonly="true"
                 data-locked="<?= ($linkedAssessment || $linkedQa) ? '1' : '0' ?>">
                <?php if ($linkedAssessment):
                    $caVeh = trim(($linkedAssessment['make'] ?? '') . ' ' . ($linkedAssessment['model'] ?? ''));
                    if (!empty($linkedAssessment['registration_number'])) {
                        $caVeh = trim($caVeh . ' · ' . strtoupper((string)$linkedAssessment['registration_number']));
                    }
                    $caIc = (int)($linkedAssessment['issue_count'] ?? 0);
                ?>
                    <span class="badge text-white" style="background:<?= e($linkedAssessment['badge_color']) ?>;font-size:11.5px">
                        <i class="fa <?= e($linkedAssessment['badge_icon']) ?> me-1"></i><?= e($linkedAssessment['badge_short']) ?>
                    </span>
                    <a href="<?= BASE_URL ?>/modules/assessments/view.php?id=<?= (int)$linkedAssessment['id'] ?>"
                       target="_blank" class="fw-semibold text-decoration-none">
                        <?= e($linkedAssessment['type_label']) ?>
                    </a>
                    <?php if (!empty($linkedAssessment['assessment_date'])): ?>
                    <span class="text-muted small">· <?= fmtDate($linkedAssessment['assessment_date']) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($linkedAssessment['overall_status'])): ?>
                    <span class="text-muted small">
                        · Condition: <strong><?= e(ucfirst((string)$linkedAssessment['overall_status'])) ?></strong><?= $caIc > 0 ? ' (' . $caIc . ' issue' . ($caIc === 1 ? '' : 's') . ')' : '' ?>
                    </span>
                    <?php endif; ?>
                    <?php if ($caVeh || !empty($linkedAssessment['resolved_client_name'])): ?>
                    <span class="text-muted small text-truncate">
                        — <?= e(implode(' · ', array_filter([$linkedAssessment['resolved_client_name'] ?? '', $caVeh]))) ?>
                    </span>
                    <?php endif; ?>
                    <i class="fa fa-lock text-muted small ms-auto" title="Automatically filled from assessment"></i>
                <?php elseif ($linkedQa):
                    $qaVeh = trim(($linkedQa['car_make'] ?? '') . ' ' . ($linkedQa['car_model'] ?? ''));
                    if (!empty($linkedQa['car_registration'])) {
                        $qaVeh = trim($qaVeh . ' · ' . strtoupper((string)$linkedQa['car_registration']));
                    }
                ?>
                    <span class="badge bg-primary" style="font-size:11.5px">
                        <i class="fa fa-clipboard-check me-1"></i>ASSESSMENT
                    </span>
                    <a href="<?= BASE_URL ?>/modules/quick_assessments/view.php?id=<?= (int)$linkedQa['id'] ?>"
                       target="_blank" class="fw-semibold text-decoration-none">
                        <?= e($linkedQa['assessment_number']) ?>
                    </a>
                    <?php if (!empty($linkedQa['assessment_date'])): ?>
                    <span class="text-muted small">· <?= fmtDate($linkedQa['assessment_date']) ?></span>
                    <?php endif; ?>
                    <?php if ($qaVeh || !empty($linkedQa['client_name'])): ?>
                    <span class="text-muted small text-truncate">
                        — <?= e(implode(' · ', array_filter([$linkedQa['client_name'] ?? '', $qaVeh]))) ?>
                    </span>
                    <?php endif; ?>
                    <i class="fa fa-lock text-muted small ms-auto" title="Automatically filled from assessment"></i>
                <?php else: ?>
                    <span id="assessmentAutoDynamic" class="text-muted">
                        <?= $preJob ? 'No assessment recorded on this job yet — vehicle and client details populated from the job card.' : 'Auto-populates when opened from an assessment / job card (or when a vehicle is selected below).' ?>
                    </span>
                    <i class="fa fa-lock text-muted small ms-auto" title="Automatically populated"></i>
                <?php endif; ?>
            </div>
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
                                <?php foreach ($fleet as $fc):
                                    $fcAssess = $latestAssessByCar[(int)$fc['id']] ?? null;
                                ?>
                                    <option value="<?= (int)$fc['id'] ?>"
                                            data-make="<?= e($fc['make']) ?>"
                                            data-model="<?= e($fc['model']) ?>"
                                            data-reg="<?= e($fc['registration_number'] ?? '') ?>"
                                            data-chassis="<?= e($fc['chassis_number'] ?? '') ?>"
                                            data-client-name="<?= e($fc['owner_display_name'] ?? '') ?>"
                                            data-client-phone="<?= e($fc['owner_display_phone'] ?? '') ?>"
                                            data-client-email="<?= e($fc['owner_display_email'] ?? '') ?>"
                                            data-assess-id="<?= $fcAssess ? (int)$fcAssess['id'] : '' ?>"
                                            data-assess-short="<?= e($fcAssess['short'] ?? '') ?>"
                                            data-assess-color="<?= e($fcAssess['color'] ?? '') ?>"
                                            data-assess-label="<?= e($fcAssess['label'] ?? '') ?>"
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

    // ── Vehicle from inventory (also auto-populates Assessment & Client when standalone) ──
    var fleetSel  = document.getElementById('fleetCar');
    var assessBox = document.getElementById('assessmentAutoBox');
    var assessDyn = document.getElementById('assessmentAutoDynamic');
    var assessHid = document.getElementById('carAssessmentId');

    function applyFleet(fromUserChange) {
        if (!fleetSel) return;
        var chassis = document.getElementById('carChassis');
        var opt = fleetSel.options[fleetSel.selectedIndex];
        var isLockedAssess = assessBox && assessBox.getAttribute('data-locked') === '1';

        if (!opt || !opt.value) {
            if (chassis) { chassis.readOnly = false; chassis.title = ''; }
            if (!isLockedAssess && assessDyn) {
                if (assessHid) assessHid.value = '0';
                assessDyn.textContent = 'Auto-populates when opened from an assessment / job card (or when a vehicle is selected below).';
                assessDyn.className = 'text-muted';
            }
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
        if (fromUserChange) {
            var cn = document.getElementById('clientName');
            if (cn && !cn.value && opt.dataset.clientName) {
                setField('clientName',  opt.dataset.clientName);
                setField('clientPhone', opt.dataset.clientPhone);
                setField('clientEmail', opt.dataset.clientEmail);
            }
        }
        if (!isLockedAssess && assessDyn) {
            if (opt.dataset.assessId) {
                if (assessHid) assessHid.value = opt.dataset.assessId;
                assessDyn.className = 'fw-semibold text-primary';
                assessDyn.textContent = (opt.dataset.assessShort ? '[' + opt.dataset.assessShort + '] ' : '') + opt.dataset.assessLabel;
            } else {
                if (assessHid) assessHid.value = '0';
                assessDyn.className = 'text-muted';
                assessDyn.textContent = 'No prior assessment on file for this vehicle.';
            }
        }
    }
    if (fleetSel) {
        fleetSel.addEventListener('change', function () { applyFleet(true); });
        applyFleet(false);
    }
})();
</script>
JS;
include __DIR__ . '/../../includes/footer.php';
?>
