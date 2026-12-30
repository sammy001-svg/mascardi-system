<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/mailer.php';
require_once __DIR__ . '/../../includes/workflow.php';
require_once __DIR__ . '/../../includes/booking_status.php';
requireLogin();
canAccess('service_bookings') || die('Access denied.');
$db   = getDB();
wfJobAssessmentMigrate($db);
$user = authUser();
$id   = (int)($_GET['id'] ?? 0);
if (!$id) redirect('index.php');

/* The status follows the workshop's records (includes/booking_status.php):
   brought up to date before the booking is read, so the page shows where the
   car really is. */
bkSync($db, [$id], 'booking opened');

$booking = $db->prepare("
    SELECT sb.*, cl.name AS client_link_name, cl.email AS client_link_email,
           ca.make, ca.model, ca.year, ca.chassis_number, ca.registration_number,
           /* The job card for this booking. workshop_jobs.booking_id is the
              direct link; the quick-assessment hop is kept as a fallback for
              jobs raised before that column existed. */
           COALESCE(wjd.id, wj.id) AS job_id,
           il.name AS intake_location_name,
           rl.name AS return_location_name
    FROM service_bookings sb
    LEFT JOIN clients cl   ON cl.id = sb.client_id
    LEFT JOIN cars ca      ON ca.id = sb.car_id
    LEFT JOIN locations il ON il.id = sb.intake_location_id
    LEFT JOIN locations rl ON rl.id = sb.return_location_id
    LEFT JOIN quick_assessments qa ON qa.service_booking_id = sb.id
    LEFT JOIN workshop_jobs wj     ON wj.quick_assessment_id = qa.id
    LEFT JOIN workshop_jobs wjd    ON wjd.booking_id = sb.id
    WHERE sb.id = ?
");
$booking->execute([$id]); $booking = $booking->fetch();
if (!$booking) { setFlash('error','Not found.'); redirect('index.php'); }

/* Assessments raised against this booking — step 3 of the workshop's nine.
   Matched on booking_id where it is set, and otherwise on the vehicle and a
   date at or after the booking, so inspections recorded before the column
   existed still show against the booking that produced them. */
require_once __DIR__ . '/../assessments/_schema.php';
assessmentBookingEnsure($db);
$bookingAssessments = [];
try {
    $baq = $db->prepare("
        SELECT id, assessment_type, assessment_date, overall_status
          FROM car_assessments
         WHERE booking_id = ?
            OR (booking_id IS NULL
                AND ? > 0 AND car_id = ?
                AND assessment_date >= ?)
      ORDER BY assessment_date DESC, id DESC
         LIMIT 10
    ");
    $baq->execute([
        $id,
        (int)$booking['car_id'], (int)$booking['car_id'],
        $booking['booking_date'] ?: $booking['created_at'],
    ]);
    $bookingAssessments = $baq->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) { $bookingAssessments = []; }

/* Client Service Assessments are recorded on the Quick Assessment form
   (assessments/cs.php) and kept with the quick assessments. */
$bookingQuickCs = [];
try {
    require_once __DIR__ . '/../quick_assessments/_schema.php';
    qaEnsureSchema($db);
    $bqc = $db->prepare("SELECT id, assessment_number, assessment_date, overall_condition FROM quick_assessments
                          WHERE desk = 'cs' AND service_booking_id = ? ORDER BY assessment_date DESC, id DESC LIMIT 10");
    $bqc->execute([$id]);
    $bookingQuickCs = $bqc->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) { $bookingQuickCs = []; }
$bookingChecksDone = count($bookingAssessments) + count($bookingQuickCs);

// Handle status update + notes
if ($_SERVER['REQUEST_METHOD'] === 'POST' && canWrite('service_bookings')) {
    /* Hand the status back to the records after it was set by hand. */
    if (($_POST['action'] ?? '') === 'follow_records') {
        $ch = bkFollowRecords($db, $id);
        logActivity('update', 'service_bookings', $id, $booking['booking_number'] . ': status set to follow the workshop records');
        setFlash('success', isset($ch[$id])
            ? 'The status now follows the workshop records: ' . bkLabel($ch[$id]['to']) . ' (' . $ch[$id]['why'] . ').'
            : 'The status now follows the workshop records.');
        redirect('view.php?id=' . $id);
    }

    $was        = (string)$booking['status'];
    $offered    = array_merge(['pending', 'accepted', 'completed', 'collected', 'cancelled'], $was === 'confirmed' ? ['confirmed'] : []);
    $newStatus  = in_array($_POST['status'] ?? '', $offered, true) ? (string)$_POST['status'] : $was;
    $adminNotes = trim($_POST['admin_notes'] ?? '');
    $db->prepare("UPDATE service_bookings SET admin_notes=?, updated_at=NOW() WHERE id=?")
       ->execute([$adminNotes ?: $booking['admin_notes'], $id]);

    $final = $was;
    $flash = ['success', 'Booking updated.'];
    if ($newStatus !== $was && bkSetManual($db, $id, $newStatus)) {
        logActivity('update', 'service_bookings', $id,
            $booking['booking_number'] . ' status ' . bkLabel($was) . ' → ' . bkLabel($newStatus) . ' set by hand');
        $final = $newStatus;
        $flash = ['success', 'Status set to ' . bkLabel($newStatus) . '.'];
        /* The records only move a status forward: set behind them, it goes
           straight back to where they say, and the person is told why. */
        $ch = bkSync($db, [$id], 'after a change by hand');
        if (isset($ch[$id])) {
            $final = $ch[$id]['to'];
            $flash = ['warning', 'Saved as ' . bkLabel($newStatus) . ', but ' . $ch[$id]['why']
                               . ', so the booking stays ' . bkLabel($final) . '.'];
        }
    }

    // Notify client by email if status changed
    if (bkStage($final) !== bkStage($was) && $booking['client_email']) {
        $lbl  = bkLabel($final);
        $subj = 'Service Booking ' . $booking['booking_number'] . ' — ' . $lbl;
        $body = '<p>Dear ' . htmlspecialchars($booking['client_name']) . ',</p>
                 <p>Your service booking status has been updated to <strong>' . e($lbl) . '</strong>.</p>
                 <table class="data"><tr><th>Booking #</th><td>' . e($booking['booking_number']) . '</td></tr>
                 <tr><th>Service</th><td>' . e($booking['service_type'] ?? 'General Service') . '</td></tr></table>'
                 . ($adminNotes ? '<p>' . nl2br(e($adminNotes)) . '</p>' : '');
        sendMail($booking['client_email'], $booking['client_name'], $subj, mailTemplate($subj, $body), 'service_booking', $id);
    }

    setFlash($flash[0], $flash[1]);
    redirect('view.php?id=' . $id);
}

/* What the records say, for the stepper: the visit's job cards and invoices,
   gathered as the Vehicle Summary gathers them. */
$bkF      = bkFacts($db, [$id])[$id] ?? null;
$bkFacts  = $bkF['facts'] ?? null;
$bkVisit  = $bkF['visit'] ?? ['jobs' => [], 'invoices' => []];
$stageNow = bkStage($booking['status']);
/* A job card raised on the car alone, taken to be this booking's, stands in
   for the linked one the booking does not have. */
if (empty($booking['job_id']) && !empty($bkFacts['jobs'])) $booking['job_id'] = (int)$bkFacts['jobs'][0]['id'];

$pageTitle  = $booking['booking_number'];
$pageStyles = ['booking_status.css'];
include __DIR__ . '/../../includes/header.php';
?>
<?php
/* Step 2 of the workshop's nine. Proceeding forward from a booking always goes
   to Assessment via the VIP / PDI / MQC / CS selection modal — even for
   walk-in or online bookings whose vehicle row isn't linked yet. */
$canAssess   = canWrite('assessments');
$assessHooks = $canAssess
    ? [3 => 'data-bs-toggle="modal" data-bs-target="#assessTypeModal"']
    : [];
wfRail(wfStepOf('service_bookings'), wfContext([
    'booking_id'    => $id,
    'client_id'     => (int)($booking['client_id'] ?? 0),
    'car_id'        => (int)($booking['car_id'] ?? 0),
    'job_id'        => (int)($booking['job_id'] ?? 0),
    'assessment_id' => (int)($bookingAssessments[0]['id'] ?? 0),
]), $canAssess ? 'Next: Assessment' : null, $assessHooks);
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <div>
        <h5 class="mb-1"><i class="fa fa-calendar-check me-2 text-primary"></i><?= e($booking['booking_number']) ?></h5>
        <div class="text-muted small">Booked by <strong><?= e($booking['client_name']) ?></strong> on <?= fmtDate($booking['booking_date']) ?></div>
    </div>
    <div class="d-flex align-items-center gap-2">
        <?= bkBadge($booking['status'], 'fs-6 px-3 py-2') ?>
        <?php if (canWrite('service_bookings') && !in_array($stageNow, ['completed', 'collected', 'cancelled'], true)): ?>
        <a href="edit.php?id=<?= $id ?>" class="btn btn-sm btn-outline-secondary"><i class="fa fa-pen me-1"></i>Edit</a>
        <?php endif; ?>
        <a href="index.php" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back</a>
        <?php if (canDelete('service_bookings')): ?>
        <a href="delete.php?id=<?= $id ?>" class="btn btn-sm btn-danger"
           onclick="return confirm('Permanently delete booking <?= e($booking['booking_number']) ?>? This cannot be undone.')">
            <i class="fa fa-trash me-1"></i>Delete
        </a>
        <?php endif; ?>
    </div>
</div>

<div class="row g-4">
    <div class="col-md-5">
        <!-- Client -->
        <div class="card mb-4">
            <div class="card-header"><i class="fa fa-user me-2"></i>Client</div>
            <div class="card-body">
                <dl class="row mb-0" style="font-size:13.5px">
                    <dt class="col-5 text-muted">Name</dt>
                    <dd class="col-7 fw-medium">
                        <?= e($booking['client_name']) ?>
                        <?php if ($booking['client_id']): ?>
                        <a href="<?= BASE_URL ?>/modules/clients/view.php?id=<?= $booking['client_id'] ?>" class="ms-1 small"><i class="fa fa-external-link-alt"></i></a>
                        <?php endif; ?>
                    </dd>
                    <dt class="col-5 text-muted">Phone</dt>
                    <dd class="col-7">
                        <?php if ($booking['client_phone']): ?>
                        <i class="fa-brands fa-whatsapp text-success me-1"></i><?= e($booking['client_phone']) ?>
                        <?php else: ?>—<?php endif; ?>
                    </dd>
                    <dt class="col-5 text-muted">Email</dt>
                    <dd class="col-7 small"><?= e($booking['client_email'] ?: '—') ?></dd>
                </dl>
            </div>
        </div>
        <!-- Vehicle -->
        <div class="card mb-4">
            <div class="card-header"><i class="fa fa-car me-2"></i>Vehicle</div>
            <div class="card-body">
                <?php
                $vMake = $booking['car_make'] ?: $booking['make'];
                $vModel= $booking['car_model'] ?: $booking['model'];
                $vReg  = $booking['car_registration'] ?: $booking['registration_number'];
                ?>
                <dl class="row mb-0" style="font-size:13.5px">
                    <dt class="col-5 text-muted">Make</dt><dd class="col-7 fw-medium"><?= e($vMake ?: '—') ?></dd>
                    <dt class="col-5 text-muted">Model</dt><dd class="col-7"><?= e($vModel ?: '—') ?></dd>
                    <dt class="col-5 text-muted">Registration</dt><dd class="col-7"><span class="badge bg-dark"><?= e($vReg ?: '—') ?></span></dd>
                    <?php if ($booking['car_id']): ?>
                    <dt class="col-5 text-muted">System Car</dt>
                    <dd class="col-7"><a href="<?= BASE_URL ?>/modules/cars/view.php?id=<?= $booking['car_id'] ?>" class="btn btn-xs btn-outline-primary"><i class="fa fa-eye me-1"></i>View</a></dd>
                    <?php endif; ?>
                </dl>
            </div>
        </div>
        <!-- Service -->
        <div class="card">
            <div class="card-header"><i class="fa fa-wrench me-2"></i>Service Details</div>
            <div class="card-body">
                <dl class="row mb-0" style="font-size:13.5px">
                    <dt class="col-5 text-muted">Type</dt>
                    <dd class="col-7 fw-semibold">
                        <?php 
                        $types = explode(', ', $booking['service_type'] ?? '');
                        foreach($types as $t): ?>
                            <span class="badge bg-light text-dark border me-1 mb-1"><?= e($t) ?></span>
                        <?php endforeach; ?>
                    </dd>
                    <dt class="col-5 text-muted">Preferred Date</dt><dd class="col-7"><?= $booking['preferred_date'] ? fmtDate($booking['preferred_date']) : '—' ?></dd>
                    <dt class="col-5 text-muted">Start Time</dt><dd class="col-7"><?= e($booking['preferred_time'] ?? '—') ?></dd>
                    <dt class="col-5 text-muted">Sales Person</dt><dd class="col-7"><?= e($booking['sales_person'] ?? '—') ?></dd>
                    <?php if ($booking['description']): ?>
                    <dt class="col-12 text-muted mt-2">Issues / Symptoms</dt>
                    <dd class="col-12 text-muted small" style="white-space:pre-wrap"><?= e($booking['description']) ?></dd>
                    <?php endif; ?>
                </dl>
            </div>
        </div>
    </div>

    <div class="col-md-7">
        <!-- Where the car is: Pending → Accepted → Completed → Paid & Collected -->
        <?php
        $bkS      = bkStages();
        $rankNow  = $bkS[$stageNow]['rank'];
        $source   = (string)($booking['status_source'] ?? '');
        $stepSub  = ['pending' => 'Booked', 'accepted' => 'Checked in', 'completed' => 'Out of the workshop', 'collected' => 'Invoice paid'];
        $stepAt   = ['pending'   => $booking['booking_date'] ?: $booking['created_at'],
                     'accepted'  => $booking['accepted_at'] ?? null,
                     'completed' => $booking['completed_at'] ?? null,
                     'collected' => $booking['collected_at'] ?? null];
        $recStage = $bkFacts['stage'] ?? null;
        ?>
        <div class="card mb-4">
            <div class="card-header d-flex align-items-center justify-content-between gap-2">
                <span><i class="fa fa-route me-2 text-primary"></i>Where the car is</span>
                <?= bkBadge($booking['status']) ?>
            </div>
            <div class="bks">
                <?php if ($stageNow === 'cancelled'): ?>
                <div class="bks-now cancelled"><i class="fa fa-ban"></i>
                    <div><b>This booking is cancelled.</b>
                        <p>A cancelled booking is not moved automatically. Set it back to Pending below to put it on the way again.</p></div>
                </div>
                <?php else: ?>
                <div class="bks-steps" role="list">
                    <?php foreach (['pending', 'accepted', 'completed', 'collected'] as $k):
                        $r    = $bkS[$k]['rank'];
                        $done = $r < $rankNow || ($k === 'collected' && $rankNow === 3);
                        $cls  = $done ? 'done' : ($r === $rankNow ? 'now' : '');
                        $when = $r <= $rankNow && !empty($stepAt[$k]) ? fmtDate($stepAt[$k]) : $stepSub[$k];
                    ?>
                    <div class="bks-step <?= $cls ?>" role="listitem">
                        <div class="bks-dot"><i class="fa <?= $done ? 'fa-check' : $bkS[$k]['icon'] ?>" aria-hidden="true"></i></div>
                        <b><?= e($bkS[$k]['label']) ?></b>
                        <small><?= e($when) ?></small>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div class="bks-now"><i class="fa fa-circle-info" aria-hidden="true"></i>
                    <div>
                        <b><?= e($bkS[$stageNow]['hint']) ?></b>
                        <?php if ($source === 'auto' && !empty($bkFacts['why']) && $recStage === $stageNow): ?>
                        Set from the records: <?= e($bkFacts['why']) ?>.
                        <?php elseif ($source === 'manual'): ?>
                        Set by hand.
                        <?php endif; ?>
                        <?php if ($bkS[$stageNow]['moves'] !== ''): ?><p><?= e($bkS[$stageNow]['moves']) ?></p><?php endif; ?>
                    </div>
                </div>
                <?php if ($source === 'manual' && $recStage !== null && $recStage !== $stageNow): ?>
                <div class="bks-manual">
                    <span><i class="fa fa-hand me-1"></i>Set by hand to <b><?= e(bkLabel($booking['status'])) ?></b>. The workshop records say
                        <b><?= e(bkLabel($recStage)) ?></b><?= !empty($bkFacts['why']) ? ' (' . e($bkFacts['why']) . ')' : '' ?>.</span>
                    <?php if (canWrite('service_bookings')): ?>
                    <form method="POST" onsubmit="return confirm('Let the workshop records set this booking\'s status from now on?')">
                        <input type="hidden" name="action" value="follow_records">
                        <button type="submit" class="btn btn-sm btn-outline-dark"><i class="fa fa-rotate me-1"></i>Follow the records</button>
                    </form>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <?php endif; ?>

                <?php $recJobs = $bkFacts['jobs'] ?? []; $recInv = $bkVisit['invoices'] ?? []; ?>
                <?php if ($recJobs || $recInv): ?>
                <ul class="bks-recs">
                    <?php foreach ($recJobs as $j): ?>
                    <li><i class="fa fa-toolbox text-muted"></i>
                        <?php if (canAccess('jobs')): ?><a href="<?= BASE_URL ?>/modules/jobs/view.php?id=<?= (int)$j['id'] ?>"><?= e($j['job_number']) ?></a><?php else: ?><b><?= e($j['job_number']) ?></b><?php endif; ?>
                        <?= statusBadge((string)$j['status']) ?>
                        <?php if (!empty($j['adopted'])): ?><span class="bks-note">raised on the car and not linked to this booking; counted as its job card</span><?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                    <?php foreach ($recInv as $i): $left = max(0, (float)$i['total'] - (float)$i['amount_paid']); ?>
                    <li><i class="fa fa-file-invoice-dollar text-muted"></i>
                        <?php if (canAccess('invoices')): ?><a href="<?= BASE_URL ?>/modules/invoices/view.php?id=<?= (int)$i['id'] ?>"><?= e($i['invoice_number']) ?></a><?php else: ?><b><?= e($i['invoice_number']) ?></b><?php endif; ?>
                        <?= money((float)$i['total']) ?>
                        <?php if ($i['status'] === 'paid' || $left < 0.5): ?>
                        <span class="badge bg-success">Paid</span>
                        <?php else: ?>
                        <span class="badge bg-warning"><?= money($left) ?> to pay</span>
                        <?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </div>
        </div>

        <!-- Update Status -->
        <?php if (canWrite('service_bookings')): ?>
        <div class="card mb-4" style="border-top:3px solid #2563eb">
            <div class="card-header"><i class="fa fa-gavel me-2"></i>Update Booking</div>
            <div class="card-body">
                <form method="POST" class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">Status</label>
                        <select name="status" class="form-select">
                            <?php
                            $statusOpts = ['pending' => 'Pending — booked', 'accepted' => 'Accepted — in the workshop',
                                           'completed' => 'Completed — out of the workshop', 'collected' => 'Paid & Collected',
                                           'cancelled' => 'Cancelled'];
                            if ($booking['status'] === 'confirmed') $statusOpts = ['confirmed' => 'Pending — confirmed with the client'] + $statusOpts;
                            foreach ($statusOpts as $s => $sl): ?>
                            <option value="<?= $s ?>" <?= $booking['status'] === $s ? 'selected' : '' ?>><?= e($sl) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Moves on its own as the job card and invoice move. Set it here only to correct it.</div>
                    </div>
                    <div class="col-md-6 d-flex align-items-end">
                        <button type="submit" class="btn btn-primary w-100"><i class="fa fa-save me-1"></i>Update Status</button>
                    </div>
                    <div class="col-12">
                        <label class="form-label">Admin Notes / Message to Client</label>
                        <textarea name="admin_notes" class="form-control" rows="3" placeholder="Notes visible to the client when emailed…"><?= e($booking['admin_notes'] ?? '') ?></textarea>
                        <?php if ($booking['client_email']): ?>
                        <div class="text-muted small mt-1"><i class="fa fa-info-circle me-1"></i>Status change email will be sent to <?= e($booking['client_email']) ?></div>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <!-- Admin Notes display -->
        <?php if ($booking['admin_notes']): ?>
        <div class="card mb-4">
            <div class="card-header">Admin Notes</div>
            <div class="card-body"><p class="mb-0"><?= e($booking['admin_notes']) ?></p></div>
        </div>
        <?php endif; ?>

        <!-- Create Quotation -->
        <?php if (canAccess('dispatch') && canWrite('dispatch') && !in_array($booking['status'],['cancelled'])): ?>
        <div class="card mb-4">
            <div class="card-header"><i class="fa fa-map-location-dot me-2 text-primary"></i>Dispatch</div>
            <div class="card-body">
                <p class="text-muted small mb-2">Schedule a driver to collect or return this vehicle.</p>
                <div class="d-flex gap-2 flex-wrap">
                    <?php if ($stageNow === 'pending'): ?>
                    <a href="<?= BASE_URL ?>/modules/dispatch/add.php?type=client_pickup&booking_id=<?= $id ?><?= $booking['car_id'] ? '&car_id='.$booking['car_id'] : '' ?>"
                       class="btn btn-sm btn-outline-info">
                        <i class="fa fa-person-walking-arrow-right me-1"></i>Schedule Pickup
                    </a>
                    <?php endif; ?>
                    <?php if ($stageNow === 'completed'): ?>
                    <a href="<?= BASE_URL ?>/modules/dispatch/add.php?type=client_return&booking_id=<?= $id ?><?= $booking['car_id'] ? '&car_id='.$booking['car_id'] : '' ?>"
                       class="btn btn-sm btn-outline-success">
                        <i class="fa fa-person-walking-arrow-loop-left me-1"></i>Schedule Return
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php if (canAccess('quotations') && canWrite('quotations')): ?>
        <div class="card mb-4">
            <div class="card-header"><i class="fa fa-file-invoice-dollar me-2"></i>Quotation</div>
            <div class="card-body">
                <p class="text-muted small mb-2">Generate a quotation for this service booking.</p>
                <a href="<?= BASE_URL ?>/modules/quotations/add.php?booking_id=<?= $id ?>" class="btn btn-outline-primary"><i class="fa fa-plus me-1"></i>Create Quotation</a>
            </div>
        </div>
        <?php endif; ?>

        <!-- ── Tracking Link (Phase 9) ─────────────────────────────────── -->
        <div class="card mb-4" style="border-top:3px solid #10b981">
            <div class="card-header"><i class="fa fa-search-location me-2 text-success"></i>Client Tracking Link</div>
            <div class="card-body">
                <p class="text-muted small mb-2">Share this link with the client so they can track their service status without logging in.</p>
                <?php $trackUrl = BASE_URL . '/portal/track.php?q=' . urlencode($booking['booking_number']); ?>
                <div class="input-group input-group-sm">
                    <input type="text" id="trackingLinkInput" class="form-control" value="<?= e($trackUrl) ?>" readonly style="font-size:12px;font-family:monospace">
                    <button class="btn btn-outline-success" onclick="copyTrackLink()" title="Copy link">
                        <i class="fa fa-copy" id="copyIcon"></i>
                    </button>
                    <a href="<?= e($trackUrl) ?>" target="_blank" class="btn btn-outline-secondary" title="Open in new tab">
                        <i class="fa fa-external-link-alt"></i>
                    </a>
                </div>
                <?php if ($booking['client_phone']): ?>
                <a href="https://wa.me/<?= preg_replace('/[^0-9]/', '', $booking['client_phone']) ?>?text=<?= urlencode('Hi ' . $booking['client_name'] . ', you can track your service booking ' . $booking['booking_number'] . ' here: ' . $trackUrl) ?>"
                   target="_blank" class="btn btn-sm btn-success mt-2" style="border-radius:8px">
                    <i class="fa-brands fa-whatsapp me-1"></i>Send via WhatsApp
                </a>
                <?php endif; ?>
            </div>
        </div>
        <script>
        function copyTrackLink() {
            var input = document.getElementById('trackingLinkInput');
            input.select(); input.setSelectionRange(0, 99999);
            navigator.clipboard.writeText(input.value).then(function() {
                var icon = document.getElementById('copyIcon');
                icon.className = 'fa fa-check text-success';
                setTimeout(function() { icon.className = 'fa fa-copy'; }, 2000);
            });
        }
        </script>

        <!-- Assessment — step 3, always opens VIP / PDI / MQC / CS / Insurance picker -->
        <?php if ($canAssess): ?>
        <div class="card mb-4" style="border-top:3px solid #2563eb">
            <div class="card-header d-flex align-items-center justify-content-between">
                <span><i class="fa fa-clipboard-check me-2 text-primary"></i>Assessment</span>
                <?php if ($bookingChecksDone): ?>
                <span class="badge bg-success"><?= $bookingChecksDone ?> done</span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if ($bookingChecksDone): ?>
                <ul class="list-unstyled mb-3 small">
                    <?php foreach ($bookingQuickCs as $bq): ?>
                    <li class="mb-1 d-flex align-items-center gap-2 flex-wrap">
                        <i class="fa fa-circle-check text-success"></i>
                        <a href="<?= BASE_URL ?>/modules/quick_assessments/view.php?id=<?= (int)$bq['id'] ?>" class="fw-semibold">
                            CS — Client Service Assessment
                        </a>
                        <span class="text-muted">· <?= e($bq['assessment_number']) ?> · <?= fmtDate($bq['assessment_date']) ?></span>
                        <a href="<?= BASE_URL ?>/modules/quick_assessments/print.php?id=<?= (int)$bq['id'] ?>" target="_blank" class="text-decoration-none" title="Print for the customer to sign">
                            <i class="fa fa-print"></i></a>
                    </li>
                    <?php endforeach; ?>
                    <?php foreach ($bookingAssessments as $ba):
                        $baDesk = assessmentDeskByType($ba['assessment_type']);
                        $baLbl  = $baDesk ? ($baDesk['short'] . ' — ' . $baDesk['title']) : ucwords(str_replace('_', ' ', $ba['assessment_type']));
                    ?>
                    <li class="mb-1 d-flex align-items-center gap-2">
                        <i class="fa fa-circle-check text-success"></i>
                        <a href="<?= BASE_URL ?>/modules/assessments/view.php?id=<?= (int)$ba['id'] ?>" class="fw-semibold">
                            <?= e($baLbl) ?>
                        </a>
                        <span class="text-muted">· <?= fmtDate($ba['assessment_date']) ?></span>
                        <?php if ($ba['overall_status']): ?>
                        <span class="badge bg-light text-dark border"><?= e(ucfirst($ba['overall_status'])) ?></span>
                        <?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php else: ?>
                <p class="text-muted small mb-2">Proceed to vehicle inspection (VIP, PDI, MQC, CS, or Insurance) with client and vehicle details pre-filled.</p>
                <?php endif; ?>
                <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#assessTypeModal">
                    <i class="fa fa-clipboard-check me-1"></i><?= $bookingChecksDone ? 'New / Another Assessment' : 'Proceed to Assessment' ?>
                </button>
            </div>
        </div>
        <?php endif; ?>

        <!-- Create Job Card -->
        <?php if (canAccess('jobs') && canWrite('jobs') && $stageNow !== 'cancelled'): ?>
        <div class="card mb-4">
            <div class="card-header"><i class="fa fa-toolbox me-2"></i>Linked Job Card</div>
            <div class="card-body">
                <?php if (!empty($booking['job_id'])): ?>
                <a href="<?= BASE_URL ?>/modules/jobs/view.php?id=<?= $booking['job_id'] ?>" class="btn btn-outline-primary"><i class="fa fa-external-link-alt me-1"></i>View Job Card</a>
                <?php elseif ($booking['car_id']): ?>
                <p class="text-muted small mb-2">Create a workshop job card for this booking.</p>
                <a href="<?= BASE_URL ?>/modules/jobs/add.php?car_id=<?= $booking['car_id'] ?>&booking_id=<?= $id ?>" class="btn btn-outline-success"><i class="fa fa-plus me-1"></i>Create Job Card</a>
                <?php else: ?>
                <p class="text-muted small mb-0">Link a vehicle from the system first to create a job card.</p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Locations + Return Transfer -->
        <?php if ($booking['intake_location_name'] || $booking['return_location_name']): ?>
        <div class="card <?= (in_array($stageNow, ['completed', 'collected'], true) && $booking['return_location_id'] && $booking['return_location_id'] != $booking['intake_location_id'] && !$booking['return_transfer_id']) ? 'border-warning' : '' ?>">
            <div class="card-header"><i class="fa fa-location-dot me-2"></i>Service Locations</div>
            <div class="card-body">
                <div class="d-flex gap-4 flex-wrap mb-3">
                    <?php if ($booking['intake_location_name']): ?>
                    <div>
                        <div class="text-muted small">Dropped off at</div>
                        <div class="fw-semibold"><i class="fa fa-location-dot me-1 text-danger"></i><?= e($booking['intake_location_name']) ?></div>
                    </div>
                    <?php endif; ?>
                    <?php if ($booking['return_location_name']): ?>
                    <div>
                        <div class="text-muted small">Client collects at</div>
                        <div class="fw-semibold"><i class="fa fa-location-dot me-1 text-success"></i><?= e($booking['return_location_name']) ?></div>
                    </div>
                    <?php endif; ?>
                </div>
                <?php
                $needsReturn = in_array($stageNow, ['completed', 'collected'], true)
                    && $booking['return_location_id']
                    && $booking['return_location_id'] != $booking['intake_location_id']
                    && !$booking['return_transfer_id'];
                ?>
                <?php if ($needsReturn && canAccess('showroom_transfers')): ?>
                <div class="alert alert-warning d-flex align-items-center gap-2 mb-2 py-2">
                    <i class="fa fa-triangle-exclamation"></i>
                    <span class="small">Service complete but car needs to be returned to <strong><?= e($booking['return_location_name']) ?></strong>.</span>
                </div>
                <a href="<?= BASE_URL ?>/modules/showroom_transfers/add.php?<?= $booking['car_id'] ? 'car_id='.$booking['car_id'].'&' : '' ?>type=service_return"
                   class="btn btn-warning btn-sm">
                    <i class="fa fa-right-left me-1"></i>Raise Return Transfer
                </a>
                <?php elseif ($booking['return_transfer_id']): ?>
                <a href="<?= BASE_URL ?>/modules/showroom_transfers/view.php?id=<?= $booking['return_transfer_id'] ?>" class="btn btn-outline-primary btn-sm">
                    <i class="fa fa-right-left me-1"></i>View Return Transfer
                </a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php
if ($canAssess) {
    $doneCounts = [];
    foreach ($bookingAssessments as $ba) {
        $t = (string)($ba['assessment_type'] ?? '');
        if ($t !== '') $doneCounts[$t] = ($doneCounts[$t] ?? 0) + 1;
    }
    if ($bookingQuickCs) $doneCounts['client_service'] = ($doneCounts['client_service'] ?? 0) + count($bookingQuickCs);
    $modalVehMake  = $booking['car_make'] ?: ($booking['make'] ?? '');
    $modalVehModel = $booking['car_model'] ?: ($booking['model'] ?? '');
    $modalVehReg   = $booking['car_registration'] ?: ($booking['registration_number'] ?? '');
    $extraModal = assessmentPickerModal([
        'id'             => 'assessTypeModal',
        'booking_id'     => $id,
        'car_id'         => (int)($booking['car_id'] ?? 0),
        'client_id'      => (int)($booking['client_id'] ?? 0),
        'booking_number' => (string)($booking['booking_number'] ?? ''),
        'client_name'    => (string)($booking['client_name'] ?? $booking['client_link_name'] ?? ''),
        'vehicle_label'  => trim($modalVehMake . ' ' . $modalVehModel),
        'vehicle_reg'    => (string)$modalVehReg,
        'done_counts'    => $doneCounts,
        'show_yard'      => false,
    ]);
    if (!empty($_GET['pick_assessment'])) {
        $extraJs = <<<'JS'
<script>
document.addEventListener('DOMContentLoaded', function () {
    var el = document.getElementById('assessTypeModal');
    if (el && window.bootstrap && bootstrap.Modal) {
        bootstrap.Modal.getOrCreateInstance(el).show();
    }
    if (window.history && window.history.replaceState) {
        var u = new URL(window.location.href);
        u.searchParams.delete('pick_assessment');
        window.history.replaceState({}, '', u.toString());
    }
});
</script>
JS;
    }
}
include __DIR__ . '/../../includes/footer.php'; ?>
