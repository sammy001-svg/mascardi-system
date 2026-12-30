<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_schema.php';
require_once __DIR__ . '/../../includes/workflow.php';
/* imgSrcset()/imgBestUrl() live here and includes/functions.php does not
   pull this in, so the photograph gallery below needs it by name. */
require_once __DIR__ . '/../../includes/images.php';
requireLogin();
$id = (int)($_GET['id'] ?? 0);
if (!$id) redirect(BASE_URL . '/modules/assessments/index.php');
$db = getDB();
assessmentBookingEnsure($db);
assessmentPartyEnsure($db);
assessmentImagesEnsure($db);

/* The names the workshop uses for each kind of check. ucwords() on the raw
   column turned 'workshop' into "Workshop", which is the one assessment type
   the floor has its own name for — MQC, a Mechanical Quality Check — so the
   view disagreed with the form that created it, the list beside it and the
   printed report. */
$asTypeLabels = [
    'arrival'        => 'Vehicle Intake Protocol',
    'pre_delivery'   => 'Pre-Delivery Inspection',
    'workshop'       => 'Mechanical Quality Check',
    'client_service' => 'Client Service Assessment',
    'insurance'      => 'Insurance Assessment',
    'yard'           => 'Showroom Assessment',
    'pre_departure'  => 'Pre-Departure Check',
    'pre_sales'      => 'Pre-Sales Inspection',
];
$asTypeLabel = function (?string $t) use ($asTypeLabels): string {
    return $asTypeLabels[$t] ?? ucwords(str_replace('_', ' ', (string)$t));
};

// Handle Check In to Workshop
if (isset($_GET['action']) && $_GET['action'] === 'check_in') {
    canAccess('assessments') || die('Permission denied.');
    $tmp = $db->prepare("SELECT car_id FROM car_assessments WHERE id = ?");
    $tmp->execute([$id]);
    $carId = $tmp->fetchColumn();
    if ($carId) {
        $db->prepare("UPDATE cars SET status = 'in_workshop' WHERE id = ?")->execute([$carId]);
        logActivity('update', 'cars', $carId, 'Checked in to workshop via assessment #' . $id);
        // The car's booking is now Accepted (includes/booking_status.php).
        require_once __DIR__ . '/../../includes/booking_status.php';
        bkSyncForCar($db, (int)$carId, 'checked in from assessment #' . $id);
        setFlash('success', 'Vehicle checked in to Workshop.');
    }
    redirect(BASE_URL . '/modules/assessments/view.php?id=' . $id);
}

$stmt = $db->prepare("
    SELECT ca.*, c.chassis_number, c.make, c.model, c.year, c.color, c.status AS car_status,
           c.car_type, c.owner_name, c.owner_phone, c.owner_email,
           c.client_id AS car_client_id, c.service_client_id,
           m.name AS mechanic_name
    FROM car_assessments ca
    JOIN cars c ON c.id = ca.car_id
    LEFT JOIN mechanics m ON m.id = ca.mechanic_id
    WHERE ca.id = ?
");
$stmt->execute([$id]);
$assessment = $stmt->fetch();
if (!$assessment) { setFlash('error', 'Assessment not found.'); redirect(BASE_URL . '/modules/assessments/index.php'); }

$items = $db->prepare("SELECT * FROM assessment_items WHERE assessment_id = ? ORDER BY part_category, part_name");
$items->execute([$id]);
$items = $items->fetchAll();

// Group by category
$byCategory = [];
foreach ($items as $item) {
    $byCategory[$item['part_category']][] = $item;
}

$totalItems   = count($items);
$issuedItems  = array_filter($items, fn($i) => $i['condition'] !== 'good');
$issueCount   = count($issuedItems);
$goodCount    = $totalItems - $issueCount;

$condMeta = [
    'good'          => ['label' => 'Good',          'badge' => 'success', 'icon' => 'fa-check'],
    'minor_damage'  => ['label' => 'Minor Damage',  'badge' => 'warning', 'icon' => 'fa-triangle-exclamation'],
    'major_damage'  => ['label' => 'Major Damage',  'badge' => 'danger',  'icon' => 'fa-circle-xmark'],
    'missing'       => ['label' => 'Missing',        'badge' => 'dark',    'icon' => 'fa-ban'],
    'needs_service' => ['label' => 'Needs Service',  'badge' => 'primary', 'icon' => 'fa-wrench'],
];

$catIcons = [
    'Exterior'            => 'fa-car-side',
    'Lighting'            => 'fa-lightbulb',
    'Wheels & Tyres'      => 'fa-circle-dot',
    'Interior'            => 'fa-couch',
    'Electronics'         => 'fa-microchip',
    'Engine & Mechanical' => 'fa-gears',
    'Documents'           => 'fa-file-lines',
];

$fuelLabels = ['empty' => 'Empty', 'quarter' => '¼ Tank', 'half' => 'Half', 'three_quarter' => '¾ Tank', 'full' => 'Full'];

$pageTitle = 'Assessment — ' . $assessment['make'] . ' ' . $assessment['model'];
include __DIR__ . '/../../includes/header.php';
?>

<?php
/* Step 3 of the workshop's nine. The job card is the usual next move, and the
   rail carries this assessment to it so the job opens already describing what
   the inspection found. */
wfRail(wfStepOf('assessments'), wfContext([
    'assessment_id' => $id,
    'car_id'        => (int)($assessment['car_id'] ?? 0),
    'booking_id'    => (int)($assessment['booking_id'] ?? 0),
]));
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <div>
        <h5 class="mb-1">
            <?= e($assessment['make'] . ' ' . $assessment['model'] . ' ' . $assessment['year']) ?>
            <span class="text-muted fw-normal">&mdash; Assessment</span>
        </h5>
        <div class="text-muted small">
            <code><?= e($assessment['chassis_number']) ?></code>
            &bull; <?= fmtDate($assessment['assessment_date']) ?>
            &bull; <?= e($asTypeLabel($assessment['assessment_type'])) ?>
        </div>
        <?php /* Whose vehicle this is, said once at the top. It is the first
                 thing anyone opening an assessment wants to know and the thing
                 the record could not previously answer. */
        $party = assessmentParty($db, $assessment); ?>
        <div class="mt-2">
            <?php if ($party['kind'] === 'client'): ?>
            <span class="badge rounded-pill" style="background:#ede9fe;color:#5b21b6;font-weight:600">
                <i class="fa fa-user-check me-1"></i>For client
            </span>
            <span class="ms-1 fw-semibold"><?= e($party['name'] ?: 'Owner not recorded') ?></span>
            <?php if (!empty($party['phone'])): ?>
            <span class="text-muted small ms-1">&bull; <?= e($party['phone']) ?></span>
            <?php endif; ?>
            <?php if (!empty($party['id']) && canAccess('clients')): ?>
            <a href="<?= BASE_URL ?>/modules/clients/view.php?id=<?= (int)$party['id'] ?>"
               class="small ms-1 text-decoration-none">open client</a>
            <?php endif; ?>
            <?php else: ?>
            <span class="badge rounded-pill" style="background:#fef3c7;color:#92400e;font-weight:600">
                <i class="fa fa-warehouse me-1"></i>Internal
            </span>
            <span class="text-muted small ms-1">
                Mascardi stock &mdash; billed to <?= e($party['name']) ?>, not to a customer.
            </span>
            <?php endif; ?>
        </div>
    </div>
    <div class="d-flex gap-2 flex-wrap no-print">
        <?php if (canAccess('assessments')): ?>
            <?php if ($assessment['car_status'] === 'in_workshop'): ?>
            <span class="btn btn-sm btn-warning text-dark pe-none">
                <i class="fa fa-screwdriver-wrench me-1"></i>In Workshop
            </span>
            <?php else: ?>
            <a href="view.php?id=<?= $id ?>&action=check_in"
               class="btn btn-sm btn-warning text-dark"
               onclick="return confirm('Check this vehicle into the Workshop?')">
                <i class="fa fa-screwdriver-wrench me-1"></i>Check In to Workshop
            </a>
            <?php endif; ?>
        <?php endif; ?>
        <?php /* canEditDelete() is admin and super_admin only, so the workshop
         manager — the person whose job this is — could not raise a job card
         from an assessment. canWrite('jobs') is the permission that actually
         governs creating one, and jobs/add.php enforces it again on arrival. */ ?>
<?php if (canAccess('jobs') && canWrite('jobs')): ?>
        <a href="<?= BASE_URL ?>/modules/jobs/add.php?car_id=<?= $assessment['car_id'] ?>&assessment_id=<?= $id ?><?= !empty($assessment['booking_id']) ? '&booking_id=' . (int)$assessment['booking_id'] : '' ?>"
           class="btn btn-sm btn-primary">
            <i class="fa fa-toolbox me-1"></i>Create Job Card
        </a>
        <?php endif; ?>
        <?php if (canAccess('cars')): ?>
        <a href="<?= BASE_URL ?>/modules/cars/view.php?id=<?= $assessment['car_id'] ?>"
           class="btn btn-sm btn-outline-secondary">
            <i class="fa fa-car me-1"></i>View Car
        </a>
        <?php endif; ?>
        <?php if (canWrite('assessments')): ?>
        <a href="edit.php?id=<?= $id ?>" class="btn btn-sm btn-outline-secondary">
            <i class="fa fa-pen me-1"></i>Edit
        </a>
        <?php endif; ?>
        <?php if (canDelete('assessments')): ?>
        <a href="delete.php?id=<?= $id ?>" class="btn btn-sm btn-outline-danger confirm-delete">
            <i class="fa fa-trash me-1"></i>Delete
        </a>
        <?php endif; ?>
        <a href="print.php?id=<?= $id ?>" target="_blank" class="btn btn-sm btn-outline-dark">
            <i class="fa fa-print me-1"></i>Print Report
        </a>
        <a href="index.php" class="btn btn-sm btn-outline-secondary">
            <i class="fa fa-arrow-left me-1"></i>Back
        </a>
    </div>
</div>

<!-- ── Summary KPI Strip ─────────────────────────────────────────────────── -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="stat-card" style="border-left:4px solid <?= $issueCount > 0 ? '#dc2626' : '#16a34a' ?>">
            <div class="stat-icon" style="background:<?= $issueCount > 0 ? '#fee2e2;color:#dc2626' : '#dcfce7;color:#16a34a' ?>">
                <i class="fa <?= $issueCount > 0 ? 'fa-triangle-exclamation' : 'fa-circle-check' ?>"></i>
            </div>
            <div class="stat-info">
                <div class="stat-label">Issues Found</div>
                <div class="stat-value"><?= $issueCount ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="stat-card" style="border-left:4px solid #16a34a">
            <div class="stat-icon" style="background:#dcfce7;color:#16a34a">
                <i class="fa fa-check-double"></i>
            </div>
            <div class="stat-info">
                <div class="stat-label">Parts Good</div>
                <div class="stat-value"><?= $goodCount ?> <span style="font-size:13px;font-weight:500" class="text-muted">/ <?= $totalItems ?></span></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="stat-card" style="border-left:4px solid #2563eb">
            <div class="stat-icon" style="background:#dbeafe;color:#2563eb">
                <i class="fa fa-gauge-high"></i>
            </div>
            <div class="stat-info">
                <div class="stat-label">Mileage</div>
                <div class="stat-value stat-value-sm"><?= $assessment['mileage'] ? number_format((int)$assessment['mileage']) . ' km' : '—' ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="stat-card" style="border-left:4px solid #16a34a">
            <div class="stat-icon" style="background:#dcfce7;color:#16a34a">
                <i class="fa fa-gas-pump"></i>
            </div>
            <div class="stat-info">
                <div class="stat-label">Fuel Level</div>
                <div class="stat-value stat-value-sm"><?= e($fuelLabels[$assessment['fuel_level']] ?? ucfirst($assessment['fuel_level'])) ?></div>
            </div>
        </div>
    </div>
</div>

<!-- ── Meta Row ──────────────────────────────────────────────────────────── -->
<div class="card mb-4">
    <div class="card-body py-3">
        <div class="row g-2 text-center">
            <div class="col-6 col-md-3 border-end">
                <div class="text-muted small mb-1">Overall Condition</div>
                <?= statusBadge($assessment['overall_status']) ?>
            </div>
            <div class="col-6 col-md-3 border-end">
                <div class="text-muted small mb-1">Assessed By</div>
                <div class="fw-semibold small"><?= e($assessment['mechanic_name'] ?? $assessment['driver_name'] ?? '—') ?></div>
            </div>
            <div class="col-6 col-md-3 border-end">
                <div class="text-muted small mb-1">Assessment Type</div>
                <div class="fw-semibold small"><?= e($asTypeLabel($assessment['assessment_type'])) ?></div>
            </div>
            <div class="col-6 col-md-3">
                <div class="text-muted small mb-1">Date</div>
                <div class="fw-semibold small"><?= fmtDate($assessment['assessment_date']) ?></div>
            </div>
        </div>
        <?php if ($assessment['notes']): ?>
        <hr class="my-2">
        <div class="text-muted small"><i class="fa fa-info-circle me-1"></i><?= e($assessment['notes']) ?></div>
        <?php endif; ?>
    </div>
</div>

<!-- ── Issues Summary (only if any) ─────────────────────────────────────── -->
<?php if ($issueCount > 0): ?>
<div class="card mb-4 border-danger-subtle">
    <div class="card-header" style="background:#fff5f5;border-color:#fca5a5">
        <i class="fa fa-triangle-exclamation text-danger me-2"></i>
        <span class="fw-semibold text-danger"><?= $issueCount ?> Issue<?= $issueCount > 1 ? 's' : '' ?> Found</span>
        <span class="text-muted small ms-2">— Items requiring attention</span>
    </div>
    <div class="card-body p-0">
        <table class="table table-hover mb-0">
            <thead>
                <tr>
                    <th class="ps-3">Category</th>
                    <th>Part</th>
                    <th>Condition</th>
                    <th>Notes</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($issuedItems as $item):
                    $meta = $condMeta[$item['condition']] ?? $condMeta['needs_service'];
                ?>
                <tr>
                    <td class="ps-3 text-muted small"><?= e($item['part_category']) ?></td>
                    <td class="fw-medium"><?= e($item['part_name']) ?></td>
                    <td>
                        <span class="badge bg-<?= $meta['badge'] ?>">
                            <i class="fa <?= $meta['icon'] ?> me-1"></i><?= $meta['label'] ?>
                        </span>
                    </td>
                    <td class="text-muted small"><?= $item['notes'] ? e($item['notes']) : '—' ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- ── Full Checklist by Category ───────────────────────────────────────── -->
<h6 class="fw-semibold mb-3"><i class="fa fa-list-check me-2 text-primary"></i>Full Parts Checklist</h6>

<?php foreach ($byCategory as $cat => $catItems):
    $catIssues = count(array_filter($catItems, fn($i) => $i['condition'] !== 'good'));
    $icon = $catIcons[$cat] ?? 'fa-box';
?>
<div class="assess-category mb-3">
    <div class="assess-cat-header" onclick="toggleCat(this)" style="cursor:pointer">
        <div class="d-flex align-items-center gap-2">
            <i class="fa fa-chevron-down assess-chevron" style="font-size:12px;transition:transform .2s"></i>
            <i class="fa <?= $icon ?> text-primary"></i>
            <span class="fw-semibold"><?= e($cat) ?></span>
            <span class="badge bg-light text-dark border ms-1"><?= count($catItems) ?></span>
        </div>
        <?php if ($catIssues > 0): ?>
        <span class="badge bg-danger"><?= $catIssues ?> issue<?= $catIssues > 1 ? 's' : '' ?></span>
        <?php else: ?>
        <span class="badge bg-success"><i class="fa fa-check me-1"></i>All Good</span>
        <?php endif; ?>
    </div>
    <div class="assess-cat-body">
        <?php foreach ($catItems as $item):
            $meta = $condMeta[$item['condition']] ?? $condMeta['good'];
            $isIssue = $item['condition'] !== 'good';
        ?>
        <div class="assess-part-row<?= $isIssue ? ' view-issue-row' : '' ?>">
            <span class="assess-part-name"><?= e($item['part_name']) ?></span>
            <span class="badge bg-<?= $meta['badge'] ?> ms-auto">
                <i class="fa <?= $meta['icon'] ?> me-1"></i><?= $meta['label'] ?>
            </span>
            <?php if ($item['notes']): ?>
            <span class="text-muted small fst-italic" style="min-width:200px"><?= e($item['notes']) ?></span>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endforeach; ?>

<?php /* ── The photographs ───────────────────────────────────────────────────
         The checklist says "front bumper — minor damage"; these say what that
         looked like on the day. Clicking one opens it full size, because the
         point of the evidence is the detail in it. */ ?>
<?php $photos = assessmentImages($db, $id); ?>
<?php if ($photos): ?>
<div class="card mb-4">
    <div class="card-header d-flex align-items-center justify-content-between">
        <span><i class="fa fa-camera me-2 text-primary"></i>Photographs</span>
        <span class="badge bg-secondary"><?= count($photos) ?></span>
    </div>
    <div class="card-body">
        <div class="as-view-grid">
            <?php foreach ($photos as $ph): ?>
            <figure class="as-view-photo">
                <a href="<?= e(imgBestUrl('assessments', $ph['file_path'])) ?>" target="_blank"
                   title="Open full size">
                    <img src="<?= e(thumbUrl('assessments', $ph['file_path'])) ?>"
                         srcset="<?= e(imgSrcset('assessments', $ph['file_path'])) ?>"
                         sizes="(max-width: 600px) 45vw, 220px"
                         alt="<?= e($ph['caption'] ?: 'Assessment photograph') ?>"
                         width="220" height="165" loading="lazy">
                </a>
                <?php if ($ph['source'] === 'camera'): ?>
                <span class="as-view-src" title="Taken with the device camera at the time of inspection"><i class="fa fa-camera"></i></span>
                <?php endif; ?>
                <?php if ($ph['caption']): ?>
                <figcaption><?= e($ph['caption']) ?></figcaption>
                <?php endif; ?>
            </figure>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<style>
.as-view-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 14px; }
.as-view-photo { position: relative; margin: 0; border: 1px solid var(--border); border-radius: var(--r); overflow: hidden; background: var(--surface-alt); }
.as-view-photo img { display: block; width: 100%; height: 165px; object-fit: cover; transition: transform .25s ease; }
.as-view-photo a { display: block; text-decoration: none; overflow: hidden; }
.as-view-photo a:hover img { transform: scale(1.04); }
.as-view-photo figcaption { padding: 7px 9px; font-size: 12px; color: var(--text-2); border-top: 1px solid var(--border); word-break: break-word; }
.as-view-src { position: absolute; top: 8px; left: 8px; width: 24px; height: 24px; display: grid; place-items: center; border-radius: 50%; background: rgba(15,23,42,.72); color: #fff; font-size: 11px; }
@media print { .as-view-photo a:hover img { transform: none; } }
</style>
<?php endif; ?>

<?php
$extraJs = <<<'JS'
<script>
function toggleCat(header) {
    var body    = header.nextElementSibling;
    var chevron = header.querySelector('.assess-chevron');
    var open    = body.style.display !== 'none';
    body.style.display      = open ? 'none' : '';
    chevron.style.transform = open ? 'rotate(-90deg)' : '';
}
</script>
JS;
include __DIR__ . '/../../includes/footer.php';
?>
