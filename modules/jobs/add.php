<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/workflow.php';
requireLogin();
canAccess('jobs') || die('Access denied.');
canWrite('jobs') || die('Permission denied.');
$pageTitle = 'Create Job Card';
$db = getDB();
$errors = [];
wfJobAssessmentMigrate($db);

$preCarId       = (int)($_GET['car_id'] ?? 0);
$preAssessId    = (int)($_GET['assessment_id'] ?? 0);

/* The booking and the quick assessment this job comes from. The service
   booking page has passed ?booking_id= since it was written and this page has
   never read it, so the job card lost the booking that caused it — which is
   why the booking could not show its own job card. */
$preBookingId   = (int)($_GET['booking_id'] ?? 0);
$preQuickId     = (int)($_GET['quick_assessment_id'] ?? 0);
$preBooking     = null;
if ($preBookingId) {
    try {
        $bq = $db->prepare("SELECT id, booking_number, car_id, client_name, service_type, description
                              FROM service_bookings WHERE id = ?");
        $bq->execute([$preBookingId]);
        $preBooking = $bq->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) { $preBooking = null; }
    if (!$preBooking) {
        $preBookingId = 0;
    } else {
        // The booking names its own vehicle; the URL does not get to disagree.
        if ($preBooking['car_id']) $preCarId = (int)$preBooking['car_id'];
        // An assessment raised against this booking is the natural source for
        // the job's description, so pick it up when the link did not name one.
        if (!$preAssessId) {
            try {
                $aq = $db->prepare("SELECT id FROM car_assessments
                                     WHERE booking_id = ?
                                  ORDER BY assessment_date DESC, id DESC LIMIT 1");
                $aq->execute([$preBookingId]);
                $preAssessId = (int)($aq->fetchColumn() ?: 0);
            } catch (\Throwable $e) { /* the column may not be there yet */ }
        }
    }
}

$mechanics = $db->query("SELECT id, name FROM mechanics WHERE status='active' ORDER BY name")->fetchAll();

// ── Auto-populate from assessment when launched from assessment view ──────────
// If we arrive here with an assessment_id, pre-fill the form with data from
// the assessment so the workshop manager does not have to transcribe what was
// already documented in the checklist.
$preAssessData    = null;
$preDescription   = '';
$preMechanicId    = 0;
if ($preAssessId) {
    try {
        $astStmt = $db->prepare("
            SELECT ca.*, m.id AS mech_id
            FROM car_assessments ca
            LEFT JOIN mechanics m ON m.id = ca.mechanic_id
            WHERE ca.id = ?
        ");
        $astStmt->execute([$preAssessId]);
        $preAssessData = $astStmt->fetch(PDO::FETCH_ASSOC);

        if ($preAssessData) {
            $preMechanicId = (int)($preAssessData['mech_id'] ?? 0);

            // Build the description from all non-good assessment items
            $issStmt = $db->prepare("
                /* `condition` is a reserved word, so it has to be quoted.
                   Unquoted it raised a 1064 on every call — and because the
                   whole block sits in a try/catch, that failure was swallowed
                   and the job card simply opened with an empty description.
                   The assessment-to-job-card prefill has therefore never
                   actually worked; it only looked as though it had. */
                SELECT part_category, part_name, `condition`, notes
                FROM assessment_items
                WHERE assessment_id = ? AND `condition` <> 'good'
                ORDER BY part_category, part_name
            ");
            $issStmt->execute([$preAssessId]);
            $issues = $issStmt->fetchAll(PDO::FETCH_ASSOC);

            if ($issues) {
                $condLabels = [
                    'minor_damage'  => 'Minor Damage',
                    'major_damage'  => 'Major Damage',
                    'missing'       => 'Missing',
                    'needs_service' => 'Needs Service',
                ];
                $lines = ['Issues identified during assessment:'];
                $currentCat = '';
                foreach ($issues as $iss) {
                    if ($iss['part_category'] !== $currentCat) {
                        $currentCat = $iss['part_category'];
                        $lines[] = '';
                        $lines[] = '[' . $currentCat . ']';
                    }
                    $condText = $condLabels[$iss['condition']] ?? ucfirst(str_replace('_', ' ', $iss['condition']));
                    $line = '- ' . $iss['part_name'] . ' (' . $condText . ')';
                    if (!empty($iss['notes'])) {
                        $line .= ': ' . $iss['notes'];
                    }
                    $lines[] = $line;
                }
                $preDescription = implode("\n", $lines);
            } elseif ($preAssessData['notes']) {
                $preDescription = $preAssessData['notes'];
            }
        }
    } catch (\Throwable $e) {
        /* Logged, not silent. A bare catch here is what let a reserved-word
           error hide for as long as this prefill has existed: the page kept
           working, so nobody had a reason to look. Prefilling is still a
           convenience and must not take the form down, but the reason it did
           not happen now leaves a trace. */
        error_log('jobs/add assessment prefill: ' . $e->getMessage());
    }
}

/* Raised from a Client Service Assessment (or an older Quick Assessment): what
   it found and what it recommends become the job's description, as a checklist
   assessment's issues do above, and it names the vehicle if the link did not. */
if ($preQuickId) {
    try {
        $qq = $db->prepare("SELECT id, assessment_number, car_id, observations, recommended_services, check_dents
                              FROM quick_assessments WHERE id = ?");
        $qq->execute([$preQuickId]);
        $qaSrc = $qq->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$qaSrc) {
            $preQuickId = 0;
        } else {
            if (!$preCarId && !empty($qaSrc['car_id'])) $preCarId = (int)$qaSrc['car_id'];
            if ($preDescription === '') {
                $parts = [];
                foreach (['observations' => 'Found at assessment ' . $qaSrc['assessment_number'] . ':',
                          'check_dents' => 'Dents / scratches:', 'recommended_services' => 'Recommended:'] as $k => $head) {
                    $v = trim((string)($qaSrc[$k] ?? ''));
                    if ($v !== '') $parts[] = $head . "\n" . $v;
                }
                $preDescription = implode("\n\n", $parts);
            }
        }
    } catch (\Throwable $e) {
        error_log('jobs/add quick assessment prefill: ' . $e->getMessage());
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $carId    = (int)($_POST['car_id'] ?? 0);
    $mechId   = $_POST['mechanic_id'] ? (int)$_POST['mechanic_id'] : null;
    $assessId = (int)($_POST['assessment_id'] ?? 0) ?: null;
    // Where this job came from. Each is checked against its own table so a
    // tampered-with form cannot leave the job pointing at a record that is not
    // there — and so assessment_id keeps meaning car_assessments, which is the
    // ambiguity includes/workflow.php exists to prevent.
    $bookingId = (int)($_POST['booking_id'] ?? 0) ?: null;
    if ($bookingId) {
        $v = $db->prepare("SELECT id FROM service_bookings WHERE id = ?");
        $v->execute([$bookingId]);
        if (!$v->fetchColumn()) $bookingId = null;
    }
    $quickId = (int)($_POST['quick_assessment_id'] ?? 0) ?: null;
    if ($quickId) {
        $v = $db->prepare("SELECT id FROM quick_assessments WHERE id = ?");
        $v->execute([$quickId]);
        if (!$v->fetchColumn()) $quickId = null;
    }
    if ($assessId) {
        $v = $db->prepare("SELECT id FROM car_assessments WHERE id = ?");
        $v->execute([$assessId]);
        if (!$v->fetchColumn()) $assessId = null;
    }
    $start    = $_POST['start_date'] ?: null;
    $end      = $_POST['end_date'] ?: null;
    $status   = $_POST['status'] ?? 'pending';
    $priority = $_POST['priority'] ?? 'normal';
    $desc     = trim($_POST['description'] ?? '');
    $notes    = trim($_POST['notes'] ?? '');

    if (!$carId) $errors[] = 'Please select a car.';

    if (empty($errors)) {
        try {
            $jobNumber = nextNumber('workshop_jobs', 'job_number', getSetting('job_prefix','JOB'));
            $db->prepare("INSERT INTO workshop_jobs (job_number,car_id,booking_id,mechanic_id,assessment_id,quick_assessment_id,start_date,end_date,status,priority,description,notes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
               ->execute([$jobNumber,$carId,$bookingId,$mechId,$assessId,$quickId,$start,$end,$status,$priority,$desc,$notes]);
            $jobId = $db->lastInsertId();
            // Do NOT automatically set the car to 'in_workshop' here.
            // The car is only physically checked into the workshop via the
            // explicit "Check In to Workshop" button on the job card view.
            logActivity('create', 'jobs', $jobId, "Created job card {$jobNumber}");
            // A job card opened already under way moves its booking on.
            require_once __DIR__ . '/../../includes/booking_status.php';
            bkSyncForJob($db, (int)$jobId, 'job card ' . $jobNumber . ' raised');
            setFlash('success',"Job card {$jobNumber} created.");
            redirect(BASE_URL.'/modules/jobs/view.php?id='.$jobId);
        } catch (\PDOException $e) {
            $errors[] = "Database error: " . $e->getMessage();
        }
    }
}
include __DIR__ . '/../../includes/header.php';
?>

<?php /* The workshop's nine-step rail: where this record is, and one
         click to the step that comes next. */
wfRail(wfStepOf('jobs'), wfContext([
    'car_id'        => $preCarId,
    'booking_id'    => $preBookingId,
    'assessment_id' => $preAssessId,
])); ?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0">Create Job Card</h5>
    <a href="index.php" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back</a>
</div>
<?php if (!empty($errors)): ?><div class="alert alert-danger"><ul class="mb-0"><?php foreach($errors as $err) echo "<li>".e($err)."</li>"; ?></ul></div><?php endif; ?>
<div class="card"><div class="card-body">
    <form method="POST">
    <?php /* Where this job came from, kept across a failed submit so the link
             back to the booking and the assessment is not lost on a retry. */ ?>
    <input type="hidden" name="booking_id" value="<?= (int)($_POST['booking_id'] ?? $preBookingId) ?>">
    <input type="hidden" name="quick_assessment_id" value="<?= (int)($_POST['quick_assessment_id'] ?? $preQuickId) ?>">
        <div class="row g-3">
            <div class="col-md-5">
                <label class="form-label">Vehicle <span class="text-danger">*</span></label>
                <select name="car_id" class="form-select select2" required>
                    <option value="">Select car...</option>
                    <?php 
                    $cars = $db->query("SELECT id, chassis_number, make, model, year, car_type, owner_name FROM cars ORDER BY make,model")->fetchAll();
                    foreach ($cars as $c): ?>
                    <option value="<?= $c['id'] ?>" <?= (($_POST['car_id']??$preCarId)==$c['id'])?'selected':'' ?>>
                        <?= e($c['make'].' '.$c['model'].' '.$c['year']) ?> 
                        <?= $c['car_type']==='client' ? ' — [CLIENT: '.e($c['owner_name']).']' : '' ?>
                        — <?= e($c['chassis_number']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">Assign Mechanic</label>
                <select name="mechanic_id" class="form-select select2">
                    <option value="">Select mechanic...</option>
                    <?php foreach ($mechanics as $m): ?>
                    <option value="<?= $m['id'] ?>" <?= ($_POST['mechanic_id'] ?? $preMechanicId) == $m['id'] ? 'selected' : '' ?>><?= e($m['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Priority</label>
                <select name="priority" class="form-select">
                    <?php foreach (['low','normal','high','urgent'] as $p): ?>
                    <option value="<?= $p ?>" <?= ($_POST['priority']??'normal')===$p?'selected':'' ?>><?= ucfirst($p) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Status</label>
                <select name="status" class="form-select">
                    <?php foreach (['pending','in_progress','waiting_parts','on_hold','completed','cancelled'] as $s): ?>
                    <option value="<?= $s ?>" <?= ($_POST['status']??'pending')===$s?'selected':'' ?>><?= ucwords(str_replace('_',' ',$s)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">Start Date</label>
                <input type="date" name="start_date" class="form-control" value="<?= e($_POST['start_date']??date('Y-m-d')) ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label">Expected End Date</label>
                <input type="date" name="end_date" class="form-control" value="<?= e($_POST['end_date']??'') ?>">
            </div>
            <?php if ($preAssessId): ?><input type="hidden" name="assessment_id" value="<?= $preAssessId ?>"><?php endif; ?>
            <div class="col-12">
                <label class="form-label">Work Description</label>
                <textarea name="description" class="form-control" rows="4" placeholder="Describe work to be done..."><?= e($_POST['description'] ?? $preDescription) ?></textarea>
            </div>
            <div class="col-12">
                <label class="form-label">Internal Notes</label>
                <textarea name="notes" class="form-control" rows="2"><?= e($_POST['notes']??'') ?></textarea>
            </div>
        </div>
        <div class="mt-4 d-flex gap-2">
            <button type="submit" class="btn btn-primary"><i class="fa fa-save me-1"></i>Create Job Card</button>
            <a href="index.php" class="btn btn-outline-secondary">Cancel</a>
        </div>
    </form>
</div></div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
