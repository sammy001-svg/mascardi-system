<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/workflow.php';
require_once __DIR__ . '/_assessment.php';
requireWrite('parts_requests');
$db   = getDB();
$user = authUser();
prAssessmentEnsure($db);

$id = (int)($_GET['id'] ?? 0);
if (!$id) redirect(BASE_URL . '/modules/parts_requests/index.php');

$stmt = $db->prepare("
    SELECT pr.*,
           COALESCE(pr.assessment_id, j.assessment_id) AS resolved_assessment_id,
           qa.assessment_number
    FROM parts_requests pr
    LEFT JOIN workshop_jobs j ON j.id = pr.job_id
    LEFT JOIN quick_assessments qa ON qa.id = pr.quick_assessment_id
    WHERE pr.id = ?
");
$stmt->execute([$id]);
$req = $stmt->fetch();
if (!$req) {
    setFlash('error', 'Quote request not found.');
    redirect(BASE_URL . '/modules/parts_requests/index.php');
}

if (!in_array($req['status'], ['pending'])) {
    setFlash('error', 'Only pending quote requests can be edited.');
    redirect(BASE_URL . '/modules/parts_requests/view.php?id=' . $id);
}

$existingItems = $db->prepare("SELECT * FROM parts_request_items WHERE request_id = ? ORDER BY id");
$existingItems->execute([$id]);
$existingItems = $existingItems->fetchAll();

$resolvedAssessId = (int)($req['resolved_assessment_id'] ?? 0);
if (!$resolvedAssessId && empty($req['quick_assessment_id']) && !empty($req['car_id'])) {
    try {
        $la = $db->prepare("SELECT id FROM car_assessments WHERE car_id = ? ORDER BY id DESC LIMIT 1");
        $la->execute([(int)$req['car_id']]);
        $resolvedAssessId = (int)($la->fetchColumn() ?: 0);
    } catch (\Throwable $_e) {}
}
$linkedAssessment = $resolvedAssessId ? prLoadCarAssessment($db, $resolvedAssessId) : null;
if (!$linkedAssessment) $resolvedAssessId = 0;
$linkedQa = (!$linkedAssessment && !empty($req['quick_assessment_id']))
          ? prLoadQuickAssessment($db, (int)$req['quick_assessment_id']) : null;

$errors = [];
$d = $req; // working data, overwritten on POST

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $d['assessment_id']       = $resolvedAssessId ?: null;
    $d['quick_assessment_id'] = $req['quick_assessment_id'] ?: null;
    $d['client_name']         = trim($_POST['client_name']    ?? '');
    $d['client_phone']        = trim($_POST['client_phone']   ?? '');
    $d['client_email']        = trim($_POST['client_email']   ?? '');
    $d['car_make']            = trim($_POST['car_make']        ?? '');
    $d['car_model']           = trim($_POST['car_model']       ?? '');
    $d['car_registration']    = strtoupper(trim($_POST['car_registration'] ?? ''));
    $d['car_chassis']         = trim($_POST['car_chassis']     ?? '');
    $d['notes']               = trim($_POST['notes']           ?? '');

    $partNos   = $_POST['part_number'] ?? [];
    $partNames = $_POST['part_name']   ?? [];
    $qtys      = $_POST['qty']         ?? [];
    $itemNotes = $_POST['item_notes']  ?? [];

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
            $db->prepare("
                UPDATE parts_requests SET
                    assessment_id=?, quick_assessment_id=?, client_name=?, client_phone=?, client_email=?,
                    car_make=?, car_model=?, car_registration=?, car_chassis=?,
                    notes=?, updated_at=NOW()
                WHERE id=?
            ")->execute([
                $d['assessment_id'], $d['quick_assessment_id'],
                $d['client_name'] ?: null, $d['client_phone'] ?: null, $d['client_email'] ?: null,
                $d['car_make'] ?: null, $d['car_model'] ?: null,
                $d['car_registration'] ?: null, $d['car_chassis'] ?: null,
                $d['notes'] ?: null, $id,
            ]);

            $db->prepare("DELETE FROM parts_request_items WHERE request_id = ?")->execute([$id]);

            $ins = $db->prepare("
                INSERT INTO parts_request_items
                    (request_id, part_number, part_name, quantity_requested, unit, notes)
                VALUES (?,?,?,?,?,?)
            ");
            foreach ($items as $it) {
                $ins->execute([$id, $it['part_number'], $it['part_name'], $it['qty'], 'piece', $it['notes']]);
            }

            $db->commit();
            logActivity('update', 'parts_requests', $id, "Edited quote request {$req['request_number']}");
            setFlash('success', "Quote request {$req['request_number']} updated successfully.");
            redirect(BASE_URL . '/modules/parts_requests/view.php?id=' . $id);
        } catch (\Throwable $e) {
            $db->rollBack();
            $errors[] = 'Save failed: ' . $e->getMessage();
        }
    }
}

$pageTitle = 'Edit Quote Request ' . $req['request_number'];
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0">
        <i class="fa fa-file-invoice me-2 text-primary"></i>Edit Quote Request
        <span class="text-muted fw-normal ms-1"><?= e($req['request_number']) ?></span>
    </h5>
    <a href="view.php?id=<?= $id ?>" class="btn btn-sm btn-outline-secondary">
        <i class="fa fa-arrow-left me-1"></i>Back
    </a>
</div>

<?php if ($errors): ?>
<div class="alert alert-danger mb-3">
    <?php foreach ($errors as $err) echo '<div><i class="fa fa-circle-exclamation me-2"></i>' . e($err) . '</div>'; ?>
</div>
<?php endif; ?>

<form method="POST" id="qrEditForm">

    <!-- ── Assessment (auto-filled & locked) ──────────────────────────────── -->
    <div class="card mb-4 border-primary border-opacity-50">
        <div class="card-header fw-semibold bg-primary bg-opacity-10">
            <i class="fa fa-clipboard-check me-2 text-primary"></i>Assessment
            <span class="text-muted fw-normal small ms-1">— automatically populated from the workflow</span>
        </div>
        <div class="card-body">
            <input type="hidden" name="car_assessment_id" value="<?= (int)$resolvedAssessId ?>">
            <div class="form-control d-flex align-items-center gap-2 flex-wrap"
                 style="background:var(--surface-alt,#f8fafc);cursor:default;min-height:40px"
                 aria-readonly="true">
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
                    <span class="text-muted">Direct / Walk-in (no linked assessment)</span>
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
                               value="<?= e($d['client_name'] ?? '') ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Phone</label>
                        <input type="text" name="client_phone" id="clientPhone" class="form-control"
                               value="<?= e($d['client_phone'] ?? '') ?>">
                    </div>
                    <div>
                        <label class="form-label small fw-semibold">Email</label>
                        <input type="email" name="client_email" id="clientEmail" class="form-control"
                               value="<?= e($d['client_email'] ?? '') ?>">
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
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Make</label>
                            <input type="text" name="car_make" id="carMake" class="form-control"
                                   value="<?= e($d['car_make'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Model</label>
                            <input type="text" name="car_model" id="carModel" class="form-control"
                                   value="<?= e($d['car_model'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Registration No.</label>
                            <input type="text" name="car_registration" id="carReg" class="form-control text-uppercase"
                                   value="<?= e($d['car_registration'] ?? '') ?>"
                                   oninput="this.value=this.value.toUpperCase()">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Chassis Number</label>
                            <input type="text" name="car_chassis" id="carChassis" class="form-control"
                                   value="<?= e($d['car_chassis'] ?? '') ?>">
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
                    <?php if ($existingItems): ?>
                        <?php foreach ($existingItems as $idx => $it): ?>
                        <tr class="part-row">
                            <td class="ps-3 text-muted row-num"><?= $idx + 1 ?></td>
                            <td><input type="text" name="part_number[]" class="form-control form-control-sm"
                                       value="<?= e($it['part_number'] ?? '') ?>"></td>
                            <td><input type="text" name="part_name[]" class="form-control form-control-sm"
                                       value="<?= e($it['part_name']) ?>" required></td>
                            <td><input type="number" name="qty[]" class="form-control form-control-sm"
                                       min="0.01" step="0.01" value="<?= (float)$it['quantity_requested'] ?>" required></td>
                            <td><input type="text" name="item_notes[]" class="form-control form-control-sm"
                                       value="<?= e($it['notes'] ?? '') ?>"></td>
                            <td class="pe-2">
                                <button type="button" class="btn btn-xs btn-outline-danger remove-row" title="Remove row">
                                    <i class="fa fa-trash"></i>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr class="part-row">
                            <td class="ps-3 text-muted row-num">1</td>
                            <td><input type="text" name="part_number[]" class="form-control form-control-sm"></td>
                            <td><input type="text" name="part_name[]" class="form-control form-control-sm" required></td>
                            <td><input type="number" name="qty[]" class="form-control form-control-sm" min="0.01" step="0.01" value="1" required></td>
                            <td><input type="text" name="item_notes[]" class="form-control form-control-sm"></td>
                            <td class="pe-2">
                                <button type="button" class="btn btn-xs btn-outline-danger remove-row" title="Remove row">
                                    <i class="fa fa-trash"></i>
                                </button>
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>
    </div>

    <!-- ── Notes + Submit ────────────────────────────────────────────────── -->
    <div class="card mb-4">
        <div class="card-body">
            <label class="form-label fw-semibold">Additional Notes</label>
            <textarea name="notes" class="form-control" rows="3"><?= e($d['notes'] ?? '') ?></textarea>
        </div>
    </div>

    <div class="d-flex justify-content-end gap-2">
        <a href="view.php?id=<?= $id ?>" class="btn btn-outline-secondary">Cancel</a>
        <button type="submit" class="btn btn-primary px-4">
            <i class="fa fa-floppy-disk me-2"></i>Save Changes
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

    // ── Dynamic rows (zero external library dependency) ──────────────────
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
})();
</script>
JS;
include __DIR__ . '/../../includes/footer.php';
?>
