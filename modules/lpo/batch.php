<?php
/**
 * The orders raised together from one LPO form, one per supplier.
 *
 * Where a single order lands on its own page, a set lands here: every order it
 * produced, to whom, for how much, and the one-click ways on from there (view,
 * print each, print all, and the workflow's next step).
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/workflow.php';
require_once __DIR__ . '/_lpo.php';
requireLogin();
canAccess('lpo') || die('Access denied.');

$db   = getDB();
$ref  = preg_replace('/[^A-Za-z0-9]/', '', (string)($_GET['ref'] ?? ''));
$lpos = $ref !== '' ? lpoBatch($db, $ref) : [];
if (!$lpos) {
    setFlash('error', 'Those orders could not be found.');
    redirect(BASE_URL . '/modules/lpo/index.php');
}

$first = $lpos[0];
$grand = array_sum(array_map(fn($l) => (float)$l['total'], $lpos));

// What the set was raised from: the same for every order in it.
$src = ['qr' => null, 'quote' => null, 'job' => null];
try {
    if ($first['parts_request_id']) {
        $s = $db->prepare("SELECT id, request_number FROM parts_requests WHERE id = ?"); $s->execute([(int)$first['parts_request_id']]);
        $src['qr'] = $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if ($first['quotation_id']) {
        $s = $db->prepare("SELECT id, quotation_number, client_id, car_id FROM quotations WHERE id = ?"); $s->execute([(int)$first['quotation_id']]);
        $src['quote'] = $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if ($first['job_id']) {
        $s = $db->prepare("SELECT id, job_number, car_id FROM workshop_jobs WHERE id = ?"); $s->execute([(int)$first['job_id']]);
        $src['job'] = $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }
} catch (\Throwable $e) {}

$pageTitle = count($lpos) . ' purchase orders';
include __DIR__ . '/../../includes/header.php';

wfRail(wfStepOf('lpo'), wfContext([
    'parts_request_id' => (int)($first['parts_request_id'] ?? 0),
    'quotation_id'     => (int)($first['quotation_id'] ?? 0),
    'job_id'           => (int)($first['job_id'] ?? 0),
    'car_id'           => (int)($src['quote']['car_id'] ?? $src['job']['car_id'] ?? 0),
    'client_id'        => (int)($src['quote']['client_id'] ?? 0),
]));
?>
<div class="d-flex justify-content-between align-items-start mb-3 flex-wrap gap-2">
    <div>
        <nav aria-label="breadcrumb" class="mb-1">
            <ol class="breadcrumb mb-0" style="font-size:12px">
                <li class="breadcrumb-item"><a href="index.php" class="text-decoration-none">LPOs</a></li>
                <li class="breadcrumb-item active">Raised together</li>
            </ol>
        </nav>
        <h5 class="mb-1"><?= count($lpos) ?> purchase orders, one for each supplier</h5>
        <div class="text-muted small">
            Raised <?= e(fmtDate($first['date'])) ?>
            <?php if ($src['qr']): ?> · from quote request <a href="<?= BASE_URL ?>/modules/parts_requests/view.php?id=<?= (int)$src['qr']['id'] ?>"><?= e($src['qr']['request_number']) ?></a><?php endif; ?>
            <?php if ($src['quote']): ?> · for quotation <a href="<?= BASE_URL ?>/modules/quotations/view.php?id=<?= (int)$src['quote']['id'] ?>"><?= e($src['quote']['quotation_number']) ?></a><?php endif; ?>
            <?php if ($src['job']): ?> · job card <a href="<?= BASE_URL ?>/modules/jobs/view.php?id=<?= (int)$src['job']['id'] ?>"><?= e($src['job']['job_number']) ?></a><?php endif; ?>
        </div>
    </div>
    <div class="d-flex gap-2">
        <a href="print.php?batch=<?= e(urlencode($ref)) ?>" target="_blank" class="btn btn-sm btn-dark"><i class="fa fa-print me-1"></i>Print all <?= count($lpos) ?></a>
        <a href="index.php" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>All LPOs</a>
    </div>
</div>

<div class="row g-3">
    <?php foreach ($lpos as $i => $l): ?>
    <div class="col-md-6 col-xxl-4">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span class="d-flex align-items-center gap-2">
                    <span class="badge rounded-pill" style="background:#d97706"><?= $i + 1 ?></span>
                    <a href="view.php?id=<?= (int)$l['id'] ?>" class="fw-bold text-decoration-none"><?= e($l['lpo_number']) ?></a>
                </span>
                <?= statusBadge($l['status']) ?>
            </div>
            <div class="card-body">
                <div class="fw-semibold mb-1"><i class="fa fa-truck me-2 text-muted"></i><?= e($l['supplier_name']) ?></div>
                <div class="small text-muted mb-3">
                    <?= e(implode(' · ', array_filter([$l['contact_person'] ?? '', $l['supplier_phone'] ?? '', $l['supplier_email'] ?? '']))) ?: 'No contact details on file' ?>
                </div>
                <table class="table table-sm mb-0" style="font-size:13px">
                    <tr><td class="text-muted ps-0">Lines</td><td class="text-end pe-0"><?= (int)$l['line_count'] ?></td></tr>
                    <tr><td class="text-muted ps-0">Subtotal</td><td class="text-end pe-0"><?= money((float)$l['subtotal']) ?></td></tr>
                    <tr><td class="text-muted ps-0">VAT (<?= e((string)(float)$l['tax_rate']) ?>%)</td><td class="text-end pe-0"><?= money((float)$l['tax_amount']) ?></td></tr>
                    <tr><td class="fw-semibold ps-0">Total</td><td class="text-end pe-0 fw-bold"><?= money((float)$l['total']) ?></td></tr>
                </table>
            </div>
            <div class="card-footer d-flex gap-2">
                <a href="view.php?id=<?= (int)$l['id'] ?>" class="btn btn-sm btn-outline-primary flex-fill"><i class="fa fa-eye me-1"></i>View</a>
                <a href="print.php?id=<?= (int)$l['id'] ?>" target="_blank" class="btn btn-sm btn-outline-dark flex-fill"><i class="fa fa-print me-1"></i>Print</a>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<div class="d-flex justify-content-end mt-3">
    <div class="card"><div class="card-body py-2 px-3">
        <span class="text-muted me-3">Total across all <?= count($lpos) ?> orders</span>
        <strong><?= money($grand) ?></strong>
    </div></div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
