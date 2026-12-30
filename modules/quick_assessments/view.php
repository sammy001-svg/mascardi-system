<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_schema.php';
require_once __DIR__ . '/../../includes/images.php';
requireLogin();

$id = (int)($_GET['id'] ?? 0);
$db = getDB();
qaEnsureSchema($db);

$stmt = $db->prepare("
    SELECT qa.*,
           sb.booking_number,
           c.chassis_number,
           c.status AS car_status,
           u.name AS creator_name
    FROM quick_assessments qa
    LEFT JOIN service_bookings sb ON sb.id = qa.service_booking_id
    LEFT JOIN cars c ON c.id = qa.car_id
    LEFT JOIN users u ON u.id = qa.created_by
    WHERE qa.id = ?
");
$stmt->execute([$id]);
$a = $stmt->fetch();

if (!$a) {
    setFlash('danger', 'Assessment not found.');
    redirect('index.php');
}
// A Client Service Assessment is open to whoever may see the workshop's checks.
$isCs = qaIsCs($a);
qaCanSee($isCs) || die('Access denied.');

// Resolve which car record to check in — direct link or match by registration
$workshopCarId     = $a['car_id'] ?: null;
$workshopCarStatus = $a['car_status'] ?? null;

if (!$workshopCarId && !empty($a['car_registration'])) {
    $lk = $db->prepare("SELECT id, status FROM cars WHERE registration_number = ? LIMIT 1");
    $lk->execute([$a['car_registration']]);
    $lkRow = $lk->fetch();
    if ($lkRow) {
        $workshopCarId     = (int)$lkRow['id'];
        $workshopCarStatus = $lkRow['status'];
    }
}

// Handle Check In to Workshop
if (isset($_GET['action']) && $_GET['action'] === 'check_in') {
    if ($workshopCarId) {
        $db->prepare("UPDATE cars SET status = 'in_workshop' WHERE id = ?")->execute([$workshopCarId]);
        logActivity('update', 'cars', $workshopCarId, 'Checked in to workshop via quick assessment #' . $id);
        // The car's booking is now Accepted (includes/booking_status.php).
        require_once __DIR__ . '/../../includes/booking_status.php';
        bkSyncForCar($db, (int)$workshopCarId, 'checked in from ' . ($a['assessment_number'] ?? ('CS #' . $id)));
        setFlash('success', 'Vehicle checked in to Workshop.');
    } else {
        setFlash('error', 'No matching vehicle record found. Please link this assessment to a car first.');
    }
    redirect(BASE_URL . '/modules/quick_assessments/view.php?id=' . $id);
}

$pageTitle = ($isCs ? 'CS' : 'QA') . " — {$a['assessment_number']}";
$photos    = qaImages($db, $id);
$canEdit   = qaCanWrite($isCs);

// The job card raised from this assessment, if there is one: the next step of
// the workshop's flow, so it is offered here as it is on the other checks.
$job = null;
try {
    $jq = $db->prepare("SELECT id, job_number, status FROM workshop_jobs WHERE quick_assessment_id = ? ORDER BY id DESC LIMIT 1");
    $jq->execute([$id]);
    $job = $jq->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (\Throwable $_) { /* the column arrives with includes/workflow.php */ }
$jobCarId = (int)($workshopCarId ?: 0);
include __DIR__ . '/../../includes/header.php';

$conditionMeta = [
    'good'            => ['success', 'fa-circle-check',         'Good'],
    'fair'            => ['warning', 'fa-circle-minus',         'Fair'],
    'needs_attention' => ['primary', 'fa-triangle-exclamation', 'Needs Attention'],
    'critical'        => ['danger',  'fa-circle-xmark',         'Critical'],
];
[$cc, $ci, $cl] = $conditionMeta[$a['overall_condition']] ?? ['secondary','fa-circle-question', ucfirst((string)$a['overall_condition'])];

// Check items (standard text fields)
$checkItems = [
    'tyres'      => ['Tyres',           'fa-circle-dot'],
    'lights'     => ['Lights',          'fa-lightbulb'],
    'exterior'   => ['Exterior Body',   'fa-car-side'],
    'engine'     => ['Engine Bay',      'fa-gears'],
    'interior'   => ['Interior',        'fa-couch'],
    'brakes'     => ['Brakes',          'fa-circle-stop'],
    'fluids'     => ['Fluid Levels',    'fa-droplet'],
    'electrical' => ['Electrical',      'fa-microchip'],
    'jack'       => ['Jack & Tools',    'fa-wrench'],
    'radio'      => ['Radio / Audio',   'fa-radio'],
];
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h5 class="mb-0">
            <?php if ($isCs): ?><span class="badge me-1" style="background:#7c3aed;font-size:12px"><i class="fa fa-user-check me-1"></i>CS</span><?php endif; ?>
            <?= e(qaTitle($a)) ?>: <?= e($a['assessment_number']) ?>
        </h5>
        <div class="text-muted small">Recorded on <?= fmtDate($a['assessment_date']) ?><?= $photos ? ' · ' . count($photos) . ' photograph' . (count($photos) === 1 ? '' : 's') : '' ?> · print it or download it as a PDF for the customer to sign, with the Terms of Business</div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($workshopCarStatus === 'in_workshop'): ?>
        <span class="btn btn-sm btn-warning text-dark pe-none">
            <i class="fa fa-screwdriver-wrench me-1"></i>In Workshop
        </span>
        <?php elseif ($workshopCarId): ?>
        <a href="view.php?id=<?= $id ?>&action=check_in"
           class="btn btn-sm btn-warning text-dark"
           onclick="return confirm('Check this vehicle into the Workshop?')">
            <i class="fa fa-screwdriver-wrench me-1"></i>Check In to Workshop
        </a>
        <?php endif; ?>
        <?php if ($job && canAccess('jobs')): ?>
        <a href="<?= BASE_URL ?>/modules/jobs/view.php?id=<?= (int)$job['id'] ?>" class="btn btn-sm btn-outline-primary" title="The job card raised from this assessment">
            <i class="fa fa-toolbox me-1"></i><?= e($job['job_number'] ?: 'Job card') ?>
        </a>
        <?php elseif ($jobCarId && canAccess('jobs') && canWrite('jobs')): ?>
        <a href="<?= BASE_URL ?>/modules/jobs/add.php?car_id=<?= $jobCarId ?>&amp;quick_assessment_id=<?= $id ?><?= !empty($a['service_booking_id']) ? '&amp;booking_id=' . (int)$a['service_booking_id'] : '' ?>"
           class="btn btn-sm btn-outline-primary">
            <i class="fa fa-toolbox me-1"></i>Create Job Card
        </a>
        <?php endif; ?>
        <a href="<?= e(qaListUrl($a)) ?>" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back</a>
        <a href="print.php?id=<?= $id ?>&amp;print=1" target="_blank" class="btn btn-sm btn-outline-dark" title="Print the report, with the Terms of Business, for the customer to sign"><i class="fa fa-print me-1"></i>Print</a>
        <a href="print.php?id=<?= $id ?>&amp;pdf=1" target="_blank" class="btn btn-sm btn-primary" title="Opens the report: choose Save as PDF in the print window"><i class="fa fa-file-pdf me-1"></i>Download PDF</a>
        <?php if ($canEdit): ?>
        <a href="<?= e(qaEditUrl($a)) ?>" class="btn btn-sm btn-outline-secondary"><i class="fa fa-pen me-1"></i>Edit</a>
        <?php endif; ?>
        <?php if (qaCanDelete($isCs)): ?>
        <a href="delete.php?id=<?= $a['id'] ?>" class="btn btn-sm btn-outline-danger confirm-delete" title="Delete this assessment and its photographs"><i class="fa fa-trash"></i></a>
        <?php endif; ?>
    </div>
</div>

<div class="row g-4">

    <!-- ── Left: Checklist + Observations ─────────────────────────────────── -->
    <div class="col-lg-8">

        <!-- Checklist -->
        <div class="card mb-4">
            <div class="card-header bg-white fw-bold d-flex align-items-center justify-content-between">
                <span><i class="fa fa-list-check me-2 text-primary"></i>Checklist Results</span>
                <span class="badge bg-<?= $cc ?>">
                    <i class="fa <?= $ci ?> me-1"></i><?= $cl ?>
                </span>
            </div>
            <div class="card-body">

                <!-- Standard check items -->
                <div class="row g-2 mb-4">
                    <?php foreach ($checkItems as $key => [$label, $icon]):
                        $val = $a["check_{$key}"] ?? null;
                    ?>
                    <div class="col-md-6">
                        <div class="d-flex align-items-start gap-2 p-2 border rounded bg-light bg-opacity-50">
                            <i class="fa <?= $icon ?> text-muted mt-1" style="width:18px;text-align:center;flex-shrink:0"></i>
                            <div style="min-width:0;flex:1">
                                <div class="fw-semibold" style="font-size:12px;color:#6c757d;text-transform:uppercase;letter-spacing:.4px"><?= $label ?></div>
                                <?php if ($val): ?>
                                <div style="font-size:13px;color:#212529;word-break:break-word"><?= nl2br(e($val)) ?></div>
                                <?php else: ?>
                                <div style="font-size:12px;color:#adb5bd;font-style:italic">Not checked</div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- Readings row -->
                <div class="row g-3 mb-4">
                    <div class="col-md-4">
                        <div class="border rounded p-3 text-center bg-light bg-opacity-50">
                            <div class="text-muted mb-1" style="font-size:11px;text-transform:uppercase;letter-spacing:.5px"><i class="fa fa-gauge-high me-1"></i>Mileage</div>
                            <div class="fw-bold fs-5">
                                <?= $a['check_mileage'] ? number_format((float)$a['check_mileage']) . ' km' : '<span class="text-muted" style="font-size:14px">—</span>' ?>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="border rounded p-3 text-center bg-light bg-opacity-50">
                            <div class="text-muted mb-1" style="font-size:11px;text-transform:uppercase;letter-spacing:.5px"><i class="fa fa-gas-pump me-1"></i>Fuel Level</div>
                            <div class="fw-bold fs-6"><?= $a['check_fuel_level'] ? e($a['check_fuel_level']) : '<span class="text-muted" style="font-size:14px">—</span>' ?></div>
                        </div>
                    </div>
                </div>

                <!-- Dents / Scratches -->
                <?php if ($a['check_dents'] || true): ?>
                <div class="mb-3">
                    <h6 class="fw-bold mb-2 small text-uppercase text-muted" style="letter-spacing:.5px">
                        <i class="fa fa-car-burst me-2"></i>Dents / Scratches
                    </h6>
                    <div class="p-3 bg-light rounded small border">
                        <?= $a['check_dents'] ? nl2br(e($a['check_dents'])) : '<span class="text-muted fst-italic">None noted.</span>' ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Items Left in Car -->
                <div class="mb-4">
                    <h6 class="fw-bold mb-2 small text-uppercase text-muted" style="letter-spacing:.5px">
                        <i class="fa fa-box-open me-2"></i>Items Left in Car
                    </h6>
                    <div class="p-3 bg-light rounded small border">
                        <?= $a['check_items_left'] ? nl2br(e($a['check_items_left'])) : '<span class="text-muted fst-italic">None recorded.</span>' ?>
                    </div>
                </div>

                <hr class="my-3">

                <!-- Observations -->
                <div class="mb-3">
                    <h6 class="fw-bold mb-2"><i class="fa fa-note-sticky me-2 text-warning"></i>Observations</h6>
                    <div class="p-3 bg-light rounded small border">
                        <?= $a['observations'] ? nl2br(e($a['observations'])) : '<span class="text-muted fst-italic">No specific observations noted.</span>' ?>
                    </div>
                </div>

                <!-- Recommendations -->
                <div>
                    <h6 class="fw-bold mb-2"><i class="fa fa-wrench me-2 text-primary"></i>Recommended Services</h6>
                    <div class="p-3 bg-light rounded small border">
                        <?= $a['recommended_services'] ? nl2br(e($a['recommended_services'])) : '<span class="text-muted fst-italic">No specific recommendations.</span>' ?>
                    </div>
                </div>

            </div>
        </div>

        <!-- Photographs of the vehicle as found -->
        <div class="card mb-4" id="qaPhotos">
            <div class="card-header bg-white fw-bold d-flex align-items-center justify-content-between gap-2 flex-wrap">
                <span><i class="fa fa-camera me-2 text-primary"></i>Photographs
                    <?php if ($photos): ?><span class="badge bg-secondary ms-1"><?= count($photos) ?></span><?php endif; ?></span>
                <?php if ($canEdit): ?>
                <a href="<?= e(qaEditUrl($a)) ?>#asPhotoCard" class="btn btn-xs btn-outline-primary"><i class="fa fa-plus me-1"></i><?= $photos ? 'Add or remove' : 'Add photographs' ?></a>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if ($photos): ?>
                <div class="qa-view-grid">
                    <?php foreach ($photos as $ph): ?>
                    <figure class="qa-view-photo">
                        <a href="<?= e(imgBestUrl('assessments', $ph['file_path'])) ?>" target="_blank" title="Open full size">
                            <img src="<?= e(thumbUrl('assessments', $ph['file_path'])) ?>"
                                 srcset="<?= e(imgSrcset('assessments', $ph['file_path'])) ?>"
                                 sizes="(max-width: 600px) 45vw, 220px"
                                 alt="<?= e($ph['caption'] ?: 'Assessment photograph') ?>"
                                 width="220" height="165" loading="lazy">
                        </a>
                        <?php if ($ph['source'] === 'camera'): ?>
                        <span class="qa-view-src" title="Taken with the device camera at the time of the assessment"><i class="fa fa-camera"></i></span>
                        <?php endif; ?>
                        <?php if ($ph['caption']): ?><figcaption><?= e($ph['caption']) ?></figcaption><?php endif; ?>
                    </figure>
                    <?php endforeach; ?>
                </div>
                <?php else: ?>
                <div class="text-muted small fst-italic">No photographs attached.<?= $canEdit ? ' Add them from the device, or take them with its camera, so the report shows the vehicle as it was found.' : '' ?></div>
                <?php endif; ?>
            </div>
        </div>
        <style>
        .qa-view-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 12px; }
        .qa-view-photo { position: relative; margin: 0; border: 1px solid var(--border); border-radius: var(--r); overflow: hidden; background: var(--surface-alt); }
        .qa-view-photo img { display: block; width: 100%; height: 150px; object-fit: cover; transition: transform .25s ease; }
        .qa-view-photo a { display: block; overflow: hidden; }
        .qa-view-photo a:hover img { transform: scale(1.04); }
        .qa-view-photo figcaption { padding: 7px 9px; font-size: 12px; color: var(--text-2); border-top: 1px solid var(--border); word-break: break-word; }
        .qa-view-src { position: absolute; top: 8px; left: 8px; width: 24px; height: 24px; display: grid; place-items: center; border-radius: 50%; background: rgba(15,23,42,.72); color: #fff; font-size: 11px; }
        </style>

    </div>

    <!-- ── Right: Vehicle + Client + Meta ─────────────────────────────────── -->
    <div class="col-lg-4">

        <!-- Overall Condition -->
        <div class="card mb-4 border-<?= $cc ?>">
            <div class="card-body d-flex align-items-center gap-3 py-3">
                <div class="bg-<?= $cc ?> bg-opacity-15 text-<?= $cc ?> rounded-circle d-flex align-items-center justify-content-center" style="width:48px;height:48px;flex-shrink:0">
                    <i class="fa <?= $ci ?> fa-lg"></i>
                </div>
                <div>
                    <div class="text-muted" style="font-size:11px;text-transform:uppercase;letter-spacing:.5px">Overall Condition</div>
                    <div class="fw-bold fs-5 text-<?= $cc ?>"><?= $cl ?></div>
                </div>
            </div>
        </div>

        <!-- Vehicle Card -->
        <div class="card mb-4 shadow-sm border-0">
            <div class="card-body">
                <h6 class="card-title fw-bold mb-3"><i class="fa fa-car me-2 text-primary"></i>Vehicle</h6>
                <div class="d-flex align-items-center gap-3 mb-3">
                    <div class="bg-primary bg-opacity-10 text-primary p-3 rounded-circle">
                        <i class="fa fa-car-side fa-lg"></i>
                    </div>
                    <div>
                        <div class="fw-bold fs-5"><?= e(trim($a['car_make'] . ' ' . $a['car_model'])) ?></div>
                        <div class="text-muted small"><?= $a['car_year'] ? e($a['car_year']) : 'Year N/A' ?></div>
                    </div>
                </div>
                <div>
                    <?php if ($a['car_registration']): ?>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted small">Registration:</span>
                        <span class="badge bg-dark"><?= e($a['car_registration']) ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if ($a['chassis_number']): ?>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted small">Chassis No:</span>
                        <code class="small"><?= e($a['chassis_number']) ?></code>
                    </div>
                    <?php endif; ?>
                    <?php if ($a['car_id']): ?>
                    <a href="<?= BASE_URL ?>/modules/cars/view.php?id=<?= $a['car_id'] ?>" class="btn btn-xs btn-outline-primary w-100 mt-2">
                        View Vehicle File
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Client Card -->
        <div class="card mb-4 shadow-sm border-0">
            <div class="card-body">
                <h6 class="card-title fw-bold mb-3"><i class="fa fa-user me-2 text-primary"></i>Client</h6>
                <div class="fw-bold mb-1"><?= e($a['client_name'] ?: 'Walk-in Client') ?></div>
                <?php if ($a['client_phone']): ?>
                <div class="text-muted small mb-1"><i class="fa fa-phone me-1"></i><?= e($a['client_phone']) ?></div>
                <?php endif; ?>
                <?php if ($a['client_email']): ?>
                <div class="text-muted small mb-2">
                    <i class="fa fa-envelope me-1"></i>
                    <a href="mailto:<?= e($a['client_email']) ?>" class="text-muted"><?= e($a['client_email']) ?></a>
                </div>
                <?php endif; ?>
                <?php if ($a['booking_number']): ?>
                <div class="border-top pt-2 mt-2">
                    <div class="text-muted small mb-1">Linked Booking:</div>
                    <a href="<?= BASE_URL ?>/modules/service_bookings/view.php?id=<?= $a['service_booking_id'] ?>" class="text-decoration-none fw-medium">
                        <i class="fa fa-calendar-check me-1 text-success"></i><?= e($a['booking_number']) ?>
                    </a>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Metadata -->
        <div class="card bg-light border-0">
            <div class="card-body small">
                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Assessed By:</span>
                    <span class="fw-medium"><?= e($a['assessed_by'] ?: '—') ?></span>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Created By:</span>
                    <span class="fw-medium"><?= e($a['creator_name'] ?: '—') ?></span>
                </div>
                <div class="d-flex justify-content-between">
                    <span class="text-muted">Recorded:</span>
                    <span class="fw-medium"><?= fmtDate($a['created_at'], 'd M Y, H:i') ?></span>
                </div>
            </div>
        </div>

    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
