<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/workflow.php';
require_once __DIR__ . '/_assessment.php';
requireLogin();
canAccess('parts_requests') || die('Access denied.');
$db   = getDB();
prAssessmentEnsure($db);
$user = authUser();
$role = $user['role'];

$id = (int)($_GET['id'] ?? 0);
if (!$id) redirect(BASE_URL . '/modules/parts_requests/index.php');

$stmt = $db->prepare("
    SELECT pr.*,
           ca.id AS ca_id, ca.assessment_type AS ca_type, ca.assessment_date AS ca_date,
           qa.assessment_number, qa.assessment_date,
           m.name AS mechanic_name,
           -- When the request is linked to a vehicle, the vehicle is the truth.
           -- The car columns on the request are a copy taken when it was raised,
           -- and a copy drifts: correcting a chassis in inventory must show here.
           COALESCE(NULLIF(c.chassis_number, ''),      pr.car_chassis)      AS chassis_shown,
           COALESCE(NULLIF(c.registration_number, ''), pr.car_registration) AS reg_shown,
           COALESCE(NULLIF(c.make, ''),  pr.car_make)  AS make_shown,
           COALESCE(NULLIF(c.model, ''), pr.car_model) AS model_shown,
           c.id AS linked_car_id
    FROM parts_requests pr
    LEFT JOIN workshop_jobs j     ON j.id  = pr.job_id
    LEFT JOIN car_assessments ca  ON ca.id = COALESCE(pr.assessment_id, j.assessment_id)
    LEFT JOIN quick_assessments qa ON qa.id = pr.quick_assessment_id
    LEFT JOIN mechanics m ON m.id = pr.mechanic_id
    LEFT JOIN cars c ON c.id = pr.car_id
    WHERE pr.id = ?
");
$stmt->execute([$id]);

/* ── Several suppliers from one parts request ──────────────────────────────
   The workshop's note for this step asks to "generate different LPO's to
   different suppliers from one part needed". Naming the supplier in the link
   is what makes that one click rather than a form to re-find: each entry opens
   the LPO form already pointed at that supplier, with the lines another order
   has already taken shown as such. */
$prSuppliers = [];
$prLpos      = [];
try {
    $prSuppliers = $db->query(
        "SELECT id, name FROM suppliers WHERE status = 'active' ORDER BY name"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) { $prSuppliers = []; }
try {
    $lq = $db->prepare("
        SELECT l.id, l.lpo_number, l.status, l.total, l.date,
               s.name AS supplier_name,
               (SELECT COUNT(*) FROM lpo_items li WHERE li.lpo_id = l.id) AS line_count
          FROM lpo l
     LEFT JOIN suppliers s ON s.id = l.supplier_id
         WHERE l.parts_request_id = ?
      ORDER BY l.id DESC
    ");
    $lq->execute([$id]);
    $prLpos = $lq->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) { $prLpos = []; }
$req = $stmt->fetch();
if (!$req) { setFlash('error', 'Request not found.'); redirect(BASE_URL . '/modules/parts_requests/index.php'); }

$items = $db->prepare("
    SELECT pri.*, i.quantity AS stock_qty
    FROM parts_request_items pri
    LEFT JOIN inventory i ON i.id = pri.inventory_id
    WHERE pri.request_id = ?
    ORDER BY pri.id
");
$items->execute([$id]);
$items = $items->fetchAll();

// ── Approve / Reject / Issue ─────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && canWrite('parts_requests')) {
    $action     = $_POST['action'] ?? '';
    $adminNotes = trim($_POST['admin_notes'] ?? '');

    if ($action === 'approved' || $action === 'rejected') {
        $db->prepare("UPDATE parts_requests SET status=?, admin_notes=?, approved_by=?, updated_at=NOW() WHERE id=?")
           ->execute([$action, $adminNotes, $user['name'], $id]);
        require_once __DIR__ . '/../../includes/notifications.php';
        $actionLabel = ucfirst($action);
        if ($req['mechanic_id']) {
            $mechUsr = $db->prepare("SELECT id FROM users WHERE linked_type='mechanic' AND linked_id=? AND status='active' LIMIT 1");
            $mechUsr->execute([$req['mechanic_id']]);
            $mechUsrId = (int)$mechUsr->fetchColumn();
            if ($mechUsrId) {
                createNotification($mechUsrId, 'info',
                    "Parts Request {$actionLabel}: {$req['request_number']}",
                    $adminNotes ?: "Your parts request has been {$action}.",
                    BASE_URL . '/modules/parts_requests/view.php?id=' . $id
                );
            }
        }
        setFlash('success', 'Request ' . $action . '.');
        redirect(BASE_URL . '/modules/parts_requests/view.php?id=' . $id);
    }

    if ($action === 'issued') {
        $db->beginTransaction();
        try {
            foreach ($items as $it) {
                $issued = (float)($_POST['issued_qty'][$it['id']] ?? $it['quantity_requested']);
                if ($issued <= 0) continue;
                $db->prepare("UPDATE parts_request_items SET quantity_issued=? WHERE id=?")
                   ->execute([$issued, $it['id']]);
                if ($it['inventory_id']) {
                    $db->prepare("UPDATE inventory SET quantity = quantity - ? WHERE id=?")
                       ->execute([$issued, $it['inventory_id']]);
                    $nq = (float)$db->query("SELECT quantity FROM inventory WHERE id={$it['inventory_id']}")->fetchColumn();
                    $db->prepare("INSERT INTO inventory_transactions (inventory_id, transaction_type, quantity, balance, reference_type, reference_id, notes, created_by) VALUES (?,?,?,?,?,?,?,?)")
                       ->execute([$it['inventory_id'], 'out', $issued, $nq, 'parts_request', $id, 'Issued for ' . $req['request_number'], $user['name']]);
                }
            }
            $db->prepare("UPDATE parts_requests SET status='issued', admin_notes=?, approved_by=?, updated_at=NOW() WHERE id=?")
               ->execute([$adminNotes ?: $req['admin_notes'], $user['name'], $id]);
            $db->commit();
            require_once __DIR__ . '/../../includes/notifications.php';
            if ($req['mechanic_id']) {
                $mechUsr = $db->prepare("SELECT id FROM users WHERE linked_type='mechanic' AND linked_id=? AND status='active' LIMIT 1");
                $mechUsr->execute([$req['mechanic_id']]);
                $mechUsrId = (int)$mechUsr->fetchColumn();
                if ($mechUsrId) {
                    createNotification($mechUsrId, 'info',
                        "Parts Issued: {$req['request_number']}",
                        "Your requested parts have been issued from stock.",
                        BASE_URL . '/modules/parts_requests/view.php?id=' . $id
                    );
                }
            }
            setFlash('success', 'Parts issued and stock updated.');
            redirect(BASE_URL . '/modules/parts_requests/view.php?id=' . $id);
        } catch (\Throwable $e) {
            $db->rollBack();
            setFlash('error', 'Issue failed: ' . $e->getMessage());
        }
    }
}

$statusMeta = [
    'pending'  => ['warning', 'fa-clock',        'Pending'],
    'approved' => ['success', 'fa-check-circle',  'Approved'],
    'rejected' => ['danger',  'fa-times-circle',  'Rejected'],
    'issued'   => ['info',    'fa-box-open',      'Issued'],
];
[$statusColor, $statusIcon, $statusLabel] = $statusMeta[$req['status']] ?? ['secondary','fa-question','Unknown'];

$pageTitle = 'Quote Request ' . $req['request_number'];
include __DIR__ . '/../../includes/header.php';
?>

<?php
/* Step 5 of nine. The context is read from the request itself, so the forward
   links carry the job and vehicle this request was raised against. */
wfRail(wfStepOf('parts_requests'), wfContext([
    'parts_request_id'    => $id,
    'job_id'              => (int)($req['job_id'] ?? 0),
    'car_id'              => (int)($req['linked_car_id'] ?? 0),
    'assessment_id'       => (int)($req['ca_id'] ?? $req['assessment_id'] ?? 0),
    'quick_assessment_id' => (int)($req['quick_assessment_id'] ?? 0),
]));
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <div>
        <h5 class="mb-1">
            <i class="fa fa-file-invoice me-2 text-primary"></i><?= e($req['request_number']) ?>
        </h5>
        <div class="text-muted small">
            Submitted by <strong><?= e($user['name']) ?></strong>
            on <?= fmtDate($req['created_at'], 'd M Y, H:i') ?>
        </div>
    </div>
    <div class="d-flex align-items-center gap-2">
        <span class="badge bg-<?= $statusColor ?> fs-6 px-3 py-2">
            <i class="fa <?= $statusIcon ?> me-1"></i><?= $statusLabel ?>
        </span>
        <?php if (canAccess('quotations') && canWrite('quotations') && $req['status'] !== 'rejected'): ?>
        <a href="<?= BASE_URL ?>/modules/quotations/add.php?from_qr=<?= $id ?>"
           class="btn btn-sm btn-success">
            <i class="fa fa-file-invoice-dollar me-1"></i>Quote from Stock
        </a>
        <?php endif; ?>
        <?php if (canAccess('lpo') && canWrite('lpo') && $req['status'] !== 'rejected'): ?>
        <?php /* A split button: the left half behaves as it always did and
                 opens a blank-supplier LPO; the right half names a supplier so
                 one request can be fanned out to several of them. */ ?>
        <div class="btn-group btn-group-sm">
            <a href="<?= BASE_URL ?>/modules/lpo/add.php?from_qr=<?= $id ?>"
               class="btn btn-warning text-dark">
                <i class="fa fa-file-contract me-1"></i>Generate LPO
            </a>
            <?php if ($prSuppliers): ?>
            <button type="button" class="btn btn-warning text-dark dropdown-toggle dropdown-toggle-split"
                    data-bs-toggle="dropdown" aria-expanded="false">
                <span class="visually-hidden">Choose a supplier</span>
            </button>
            <ul class="dropdown-menu dropdown-menu-end" style="max-height:340px;overflow-y:auto">
                <li><h6 class="dropdown-header">Raise an order to…</h6></li>
                <?php foreach ($prSuppliers as $sp): ?>
                <li>
                    <a class="dropdown-item d-flex align-items-center justify-content-between gap-3"
                       href="<?= BASE_URL ?>/modules/lpo/add.php?from_qr=<?= $id ?>&amp;supplier_id=<?= (int)$sp['id'] ?>">
                        <span><?= e($sp['name']) ?></span>
                        <?php
                        // How many orders this request has already sent them —
                        // so nobody double-orders without meaning to.
                        $sent = 0;
                        foreach ($prLpos as $pl) if ($pl['supplier_name'] === $sp['name']) $sent++;
                        if ($sent): ?>
                            <span class="badge bg-secondary bg-opacity-75" title="Orders already raised to this supplier"><?= $sent ?></span>
                        <?php endif; ?>
                    </a>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if (canWrite('parts_requests') && $req['status'] === 'pending'): ?>
        <a href="edit.php?id=<?= $id ?>" class="btn btn-sm btn-outline-warning">
            <i class="fa fa-pen me-1"></i>Edit
        </a>
        <?php endif; ?>
        <a href="print.php?id=<?= $id ?>" class="btn btn-sm btn-outline-dark" target="_blank">
            <i class="fa fa-print me-1"></i>Print
        </a>
        <a href="index.php" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back</a>
        <?php if (canDelete('parts_requests')): ?>
        <a href="delete.php?id=<?= $id ?>" class="btn btn-sm btn-danger"
           onclick="return confirm('Permanently delete quote request <?= e($req['request_number']) ?>? This cannot be undone.')">
            <i class="fa fa-trash me-1"></i>Delete
        </a>
        <?php endif; ?>
    </div>
</div>

<!-- Client + Vehicle row -->
<div class="row g-4 mb-4">
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header fw-semibold"><i class="fa fa-user me-2 text-primary"></i>Client</div>
            <div class="card-body">
                <?php if ($req['client_name'] || $req['client_phone'] || $req['client_email']): ?>
                <div class="fw-bold fs-6 mb-1"><?= e($req['client_name'] ?: 'Walk-in') ?></div>
                <?php if ($req['client_phone']): ?>
                <div class="text-muted small mb-1">
                    <i class="fa fa-phone me-1"></i>
                    <a href="tel:<?= e($req['client_phone']) ?>"><?= e($req['client_phone']) ?></a>
                </div>
                <?php endif; ?>
                <?php if ($req['client_email']): ?>
                <div class="text-muted small">
                    <i class="fa fa-envelope me-1"></i>
                    <a href="mailto:<?= e($req['client_email']) ?>"><?= e($req['client_email']) ?></a>
                </div>
                <?php endif; ?>
                <?php else: ?>
                <span class="text-muted">No client details recorded.</span>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header fw-semibold"><i class="fa fa-car me-2 text-primary"></i>Vehicle</div>
            <div class="card-body">
                <?php if ($req['car_make'] || $req['car_model'] || $req['car_registration']): ?>
                <div class="fw-bold fs-6 mb-1"><?= e(trim(($req['car_make'] ?? '') . ' ' . ($req['car_model'] ?? ''))) ?></div>
                <div class="d-flex flex-wrap gap-3 mt-2">
                    <?php if ($req['car_registration']): ?>
                    <div>
                        <div class="text-muted" style="font-size:11px;text-transform:uppercase;letter-spacing:.5px">Registration</div>
                        <span class="badge bg-dark"><?= e($req['car_registration']) ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if (($req['chassis_shown'] ?? $req['car_chassis'])): ?>
                    <div>
                        <div class="text-muted" style="font-size:11px;text-transform:uppercase;letter-spacing:.5px">Chassis No.</div>
                        <code class="small"><?= e(($req['chassis_shown'] ?? $req['car_chassis'])) ?></code>
                    </div>
                    <?php endif; ?>
                </div>
                <?php else: ?>
                <span class="text-muted">No vehicle details recorded.</span>
                <?php endif; ?>
                <?php if (!empty($req['ca_id'])): ?>
                <div class="mt-3 pt-2 border-top">
                    <span class="text-muted small">Linked Assessment: </span>
                    <a href="<?= BASE_URL ?>/modules/assessments/view.php?id=<?= (int)$req['ca_id'] ?>" class="fw-medium text-decoration-none">
                        <i class="fa fa-clipboard-check me-1 text-primary"></i><?= e(prAssessmentTypeLabel($req['ca_type'] ?? '')) ?>
                        <?php if (!empty($req['ca_date'])): ?><span class="text-muted small"> · <?= fmtDate($req['ca_date']) ?></span><?php endif; ?>
                    </a>
                </div>
                <?php elseif ($req['assessment_number']): ?>
                <div class="mt-3 pt-2 border-top">
                    <span class="text-muted small">Linked Assessment: </span>
                    <a href="<?= BASE_URL ?>/modules/quick_assessments/view.php?id=<?= $req['quick_assessment_id'] ?>" class="fw-medium text-decoration-none">
                        <i class="fa fa-clipboard-check me-1 text-primary"></i><?= e($req['assessment_number']) ?>
                    </a>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Parts table -->
<div class="card mb-4">
    <div class="card-header fw-semibold"><i class="fa fa-list-ul me-2"></i>Parts for Quotation</div>

    <?php if ($req['status'] === 'approved' && canWrite('parts_requests')): ?>
    <!-- Issue form -->
    <form method="POST">
        <input type="hidden" name="action" value="issued">
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="ps-4">#</th>
                        <th>Part No.</th>
                        <th>Part Name</th>
                        <th>Requested Qty</th>
                        <th>In Stock</th>
                        <th>Issue Qty</th>
                        <th>Note</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $idx => $it): ?>
                    <tr>
                        <td class="ps-4 text-muted"><?= $idx + 1 ?></td>
                        <td><code class="small"><?= $it['part_number'] ? e($it['part_number']) : '—' ?></code></td>
                        <td class="fw-medium"><?= e($it['part_name']) ?></td>
                        <td><?= number_format($it['quantity_requested'], 2) ?></td>
                        <td>
                            <?php if ($it['inventory_id']): ?>
                            <span class="<?= (float)$it['stock_qty'] < (float)$it['quantity_requested'] ? 'text-danger fw-semibold' : 'text-success' ?>">
                                <?= number_format((float)$it['stock_qty'], 2) ?>
                            </span>
                            <?php else: ?><span class="text-muted small">—</span><?php endif; ?>
                        </td>
                        <td style="width:120px">
                            <input type="number" name="issued_qty[<?= $it['id'] ?>]"
                                   class="form-control form-control-sm"
                                   value="<?= number_format($it['quantity_requested'], 2) ?>"
                                   min="0" step="0.01">
                        </td>
                        <td class="text-muted small"><?= $it['notes'] ? e($it['notes']) : '—' ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
        <div class="card-body border-top">
            <div class="row g-3 align-items-end">
                <div class="col-md-8">
                    <label class="form-label">Issue Note</label>
                    <input type="text" name="admin_notes" class="form-control"
                           placeholder="e.g. Parts collected from store room B"
                           value="<?= e($req['admin_notes'] ?? '') ?>">
                </div>
                <div class="col-md-4 text-end">
                    <button type="submit" class="btn btn-info px-4">
                        <i class="fa fa-box-open me-2"></i>Issue &amp; Deduct Stock
                    </button>
                </div>
            </div>
        </div>
    </form>

    <?php else: ?>
    <!-- Read-only view -->
    <div class="card-body p-0">
        <div class="table-responsive">
        <table class="table table-hover mb-0">
            <thead class="table-light">
                <tr>
                    <th class="ps-4">#</th>
                    <th>Part No.</th>
                    <th>Part Name</th>
                    <th>QTY</th>
                    <?php if ($req['status'] === 'issued'): ?><th>Issued</th><?php endif; ?>
                    <th>Note</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $idx => $it): ?>
                <tr>
                    <td class="ps-4 text-muted"><?= $idx + 1 ?></td>
                    <td><code class="small"><?= $it['part_number'] ? e($it['part_number']) : '—' ?></code></td>
                    <td class="fw-medium"><?= e($it['part_name']) ?></td>
                    <td><?= number_format($it['quantity_requested'], 2) ?></td>
                    <?php if ($req['status'] === 'issued'): ?>
                    <td class="fw-semibold text-info"><?= number_format((float)$it['quantity_issued'], 2) ?></td>
                    <?php endif; ?>
                    <td class="text-muted small"><?= $it['notes'] ? e($it['notes']) : '—' ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Notes / Admin Response -->
<div class="row g-4 mb-4">
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header">Request Notes</div>
            <div class="card-body">
                <p class="mb-0 text-muted"><?= $req['notes'] ? nl2br(e($req['notes'])) : 'No notes.' ?></p>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header">Response</div>
            <div class="card-body">
                <?php if ($req['admin_notes']): ?>
                <p class="mb-1"><?= nl2br(e($req['admin_notes'])) ?></p>
                <?php if ($req['approved_by']): ?>
                <div class="text-muted small">— <?= e($req['approved_by']) ?></div>
                <?php endif; ?>
                <?php else: ?>
                <p class="text-muted mb-0">No response yet.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Approve / Reject action -->
<?php if (canWrite('parts_requests') && $req['status'] === 'pending'): ?>
<div class="card" style="border-top:3px solid #2563eb">
    <div class="card-header fw-semibold"><i class="fa fa-gavel me-2"></i>Take Action</div>
    <div class="card-body">
        <form method="POST" class="row g-3">
            <div class="col-md-8">
                <label class="form-label">Note</label>
                <input type="text" name="admin_notes" class="form-control"
                       placeholder="e.g. Approved — proceed with quotation">
            </div>
            <div class="col-md-4 d-flex align-items-end gap-2">
                <button type="submit" name="action" value="approved" class="btn btn-success flex-grow-1">
                    <i class="fa fa-check me-1"></i>Approve
                </button>
                <button type="submit" name="action" value="rejected" class="btn btn-danger flex-grow-1">
                    <i class="fa fa-xmark me-1"></i>Reject
                </button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php /* ── Orders raised from this request ───────────────────────────────────
         One parts request can become several orders, one per supplier. Listing
         them here is what makes the fan-out legible: without it, the only way
         to know whether the brake pads had already been ordered was to open
         every LPO in the system. */ ?>
<?php if ($prLpos && canAccess('lpo')): ?>
<div class="card mt-4">
    <div class="card-header fw-semibold d-flex align-items-center justify-content-between">
        <span><i class="fa fa-truck-ramp-box me-2 text-warning"></i>Purchase Orders from this request</span>
        <span class="badge bg-warning text-dark"><?= count($prLpos) ?></span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0 align-middle">
            <thead class="table-light">
                <tr>
                    <th>LPO</th><th>Supplier</th><th>Date</th>
                    <th class="text-center">Lines</th><th class="text-end">Total</th><th>Status</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($prLpos as $pl): ?>
                <tr>
                    <td><a href="<?= BASE_URL ?>/modules/lpo/view.php?id=<?= (int)$pl['id'] ?>" class="fw-semibold text-decoration-none"><?= e($pl['lpo_number']) ?></a></td>
                    <td><?= e($pl['supplier_name'] ?: '—') ?></td>
                    <td class="small text-muted"><?= fmtDate($pl['date']) ?></td>
                    <td class="text-center"><?= (int)$pl['line_count'] ?></td>
                    <td class="text-end"><?= number_format((float)$pl['total'], 2) ?></td>
                    <td><span class="badge bg-secondary bg-opacity-75"><?= e(ucfirst($pl['status'])) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
