<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_schema.php';
requireLogin();
$pageTitle = 'Assessments';
$db   = getDB();
$user = authUser();

$typeMeta = [
    'arrival'        => ['Vehicle Intake Protocol',   'bg-info text-dark'],
    'pre_delivery'   => ['Pre-Delivery',              'bg-success'],
    'client_service' => ['Client Service Assessment', 'bg-purple'],
    'insurance'      => ['Insurance Assessment',      'bg-primary'],
    'yard'           => ['Showroom Assessment',        'bg-warning text-dark'],
    'workshop'       => ['Mechanical Quality Check',  'bg-secondary'],
];

// ── One kind at a time, when asked for ──────────────────────────────────────
// The workshop menu links straight to a single kind, so ?type= has to narrow
// the list rather than be ignored. Only a key of $typeMeta is honoured; it
// still goes in as a bound parameter, since the day somebody adds a key with
// a quote in it should not be the day this becomes an injection.
$filterType = (string)($_GET['type'] ?? '');
if (!isset($typeMeta[$filterType])) $filterType = '';

$where = $filterType !== '' ? 'WHERE ca.assessment_type = ?' : '';
$stmt  = $db->prepare("
    SELECT ca.*, c.chassis_number, c.make, c.model, m.name AS mechanic_name
    FROM car_assessments ca
    JOIN cars c ON c.id = ca.car_id
    LEFT JOIN mechanics m ON m.id = ca.mechanic_id
    {$where}
    ORDER BY ca.assessment_date DESC, ca.id DESC
");
$stmt->execute($filterType !== '' ? [$filterType] : []);
$assessments = $stmt->fetchAll();

/* Client Service Assessments are recorded on their own form (cs.php, the form
   that was the Quick Assessment) and kept in quick_assessments, so the CS list
   shows those as well as the ones recorded here before. The Quick Assessment
   is no longer on the workshop's menu, so the quick assessments made on that
   form before it became the CS (numbered QA-) are listed here too, marked as
   such: the workshop keeps every record of a client car's condition in one
   place. Only the CS ones count as CS in the workshop's figures. */
$quickCs = [];
$qaPhotoN = [];
if ($filterType === '' || $filterType === 'client_service') {
    require_once __DIR__ . '/../quick_assessments/_schema.php';
    qaEnsureSchema($db);
    try {
        $quickCs = $db->query("SELECT qa.id, qa.desk, qa.assessment_number, qa.assessment_date, qa.car_make, qa.car_model, qa.car_registration,
                                      qa.overall_condition, qa.check_mileage, qa.assessed_by, qa.client_name, c.chassis_number
                                 FROM quick_assessments qa LEFT JOIN cars c ON c.id = qa.car_id
                             ORDER BY qa.assessment_date DESC, qa.id DESC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) { $quickCs = []; }
    $qaPhotoN = qaImageCounts($db, array_column($quickCs, 'id'));
}

include __DIR__ . '/../../includes/header.php';
$filterDesk = $filterType !== '' ? assessmentDeskByType($filterType) : null;
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <h5 class="mb-0">
        <?= $filterType !== '' ? e($typeMeta[$filterType][0]) : 'Assessments' ?>
        <span class="badge bg-secondary ms-2"><?= count($assessments) + count($quickCs) ?></span>
    </h5>
    <?php if ($filterDesk): ?>
    <a href="<?= e($filterDesk['page']) ?>" class="btn btn-primary btn-sm">
        <i class="fa fa-plus me-1"></i>New <?= e($filterDesk['short']) ?>
    </a>
    <?php elseif ($filterType === 'yard'): ?>
    <a href="add.php?type=yard" class="btn btn-primary btn-sm"><i class="fa fa-plus me-1"></i>New Showroom Assessment</a>
    <?php else: ?>
    <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#assessTypeModal">
        <i class="fa fa-plus me-1"></i>New Assessment
    </button>
    <?php endif; ?>
</div>

<div class="d-flex flex-wrap gap-2 mb-3">
    <a href="index.php" class="btn btn-sm <?= $filterType === '' ? 'btn-primary' : 'btn-outline-secondary' ?>">All</a>
    <?php foreach ($typeMeta as $tKey => [$tLabel, $tCls]): ?>
    <a href="index.php?type=<?= urlencode($tKey) ?>"
       class="btn btn-sm <?= $filterType === $tKey ? 'btn-primary' : 'btn-outline-secondary' ?>"><?= e($tLabel) ?></a>
    <?php endforeach; ?>
</div>


<div class="card">
    <div class="card-body p-0">
        <table class="table table-hover datatable mb-0">
            <thead>
                <tr>
                    <th class="ps-3">Date</th>
                    <th>Chassis</th>
                    <th>Vehicle</th>
                    <th>Type</th>
                    <th>Condition</th>
                    <th>Mileage</th>
                    <th>Assessed By</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($quickCs as $q): ?>
                <tr>
                    <td class="ps-3"><?= fmtDate($q['assessment_date']) ?></td>
                    <td><code><?= e($q['chassis_number'] ?: '—') ?></code></td>
                    <td><?= e(trim($q['car_make'] . ' ' . $q['car_model'])) ?>
                        <?php if ($q['car_registration']): ?><span class="badge bg-dark ms-1" style="font-size:10px"><?= e($q['car_registration']) ?></span><?php endif; ?>
                        <?php if ($q['client_name']): ?><div class="text-muted small"><?= e($q['client_name']) ?></div><?php endif; ?></td>
                    <td><?php if (($q['desk'] ?? '') === 'cs'): ?>
                        <span class="badge <?= $typeMeta['client_service'][1] ?>"><?= e($typeMeta['client_service'][0]) ?></span>
                        <?php else: ?>
                        <span class="badge bg-light text-dark border" title="Recorded as a Quick Assessment, on the form the CS now uses">Quick Assessment</span>
                        <?php endif; ?>
                        <div class="text-muted small"><?= e($q['assessment_number']) ?>
                            <?php if (!empty($qaPhotoN[$q['id']])): ?><span class="ms-1" title="Photographs attached"><i class="fa fa-camera"></i> <?= (int)$qaPhotoN[$q['id']] ?></span><?php endif; ?></div></td>
                    <td><?= statusBadge(qaConditionAsStatus($q['overall_condition'])) ?></td>
                    <td><?= is_numeric($q['check_mileage']) && (float)$q['check_mileage'] > 0 ? number_format((float)$q['check_mileage']) . ' km' : '—' ?></td>
                    <td class="text-muted small"><?= e($q['assessed_by'] ?: '—') ?></td>
                    <td>
                        <a href="<?= BASE_URL ?>/modules/quick_assessments/view.php?id=<?= (int)$q['id'] ?>" class="btn btn-xs btn-outline-primary"><i class="fa fa-eye"></i></a>
                        <a href="<?= BASE_URL ?>/modules/quick_assessments/print.php?id=<?= (int)$q['id'] ?>&amp;print=1" target="_blank" class="btn btn-xs btn-outline-secondary" title="Print for signature"><i class="fa fa-print"></i></a>
                        <a href="<?= BASE_URL ?>/modules/quick_assessments/print.php?id=<?= (int)$q['id'] ?>&amp;pdf=1" target="_blank" class="btn btn-xs btn-outline-danger" title="Download PDF"><i class="fa fa-file-pdf"></i></a>
                        <?php if (qaCanDelete(($q['desk'] ?? '') === 'cs')): ?>
                        <a href="<?= BASE_URL ?>/modules/quick_assessments/delete.php?id=<?= (int)$q['id'] ?>" class="btn btn-xs btn-outline-danger confirm-delete"><i class="fa fa-trash"></i></a>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php foreach ($assessments as $a):
                    [$typeLabel, $typeCls] = $typeMeta[$a['assessment_type']] ?? [ucwords(str_replace('_',' ',$a['assessment_type'])), 'bg-light text-dark border'];
                    $assessedBy = $a['mechanic_name'] ?? '—';
                ?>
                <tr>
                    <td class="ps-3"><?= fmtDate($a['assessment_date']) ?></td>
                    <td><code><?= e($a['chassis_number']) ?></code></td>
                    <td><?= e($a['make'] . ' ' . $a['model']) ?></td>
                    <td><span class="badge <?= $typeCls ?>"><?= $typeLabel ?></span></td>
                    <td><?= statusBadge($a['overall_status']) ?></td>
                    <td><?= $a['mileage'] ? number_format($a['mileage']) . ' km' : '—' ?></td>
                    <td class="text-muted small"><?= e($assessedBy) ?></td>
                    <td>
                        <a href="view.php?id=<?= $a['id'] ?>" class="btn btn-xs btn-outline-primary"><i class="fa fa-eye"></i></a>
                        <?php if (canDelete('assessments')): ?>
                        <a href="delete.php?id=<?= $a['id'] ?>" class="btn btn-xs btn-outline-danger confirm-delete"><i class="fa fa-trash"></i></a>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php
if (!$filterDesk && $filterType !== 'yard') {
    $extraModal = assessmentPickerModal(['id' => 'assessTypeModal', 'show_yard' => true]);
}
include __DIR__ . '/../../includes/footer.php'; ?>
