<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/workflow.php';
requireLogin();
canWrite('lpo') || die('Permission denied.');
$pageTitle = 'Create LPO';
$db = getDB();
$errors = [];

// Inline migration: add parts_request_id column to lpo if not yet present
try { $db->exec("ALTER TABLE lpo ADD COLUMN parts_request_id INT NULL"); } catch (\Throwable $_e) {}
// ...and the quotation an order was raised from, so the two can be read back
// against each other once the parts arrive and the client is invoiced.
try { $db->exec("ALTER TABLE lpo ADD COLUMN quotation_id INT NULL"); } catch (\Throwable $_e) {}

$suppliers     = $db->query("SELECT id, name FROM suppliers WHERE status='active' ORDER BY name")->fetchAll();
$partsRequests = $db->query("SELECT id, request_number, client_name, car_make, car_model, car_registration FROM parts_requests ORDER BY id DESC LIMIT 200")->fetchAll();
$inventory     = $db->query("SELECT id, part_number, part_name, unit, unit_price FROM inventory ORDER BY part_name")->fetchAll();

// ── Pre-fill from Quote Request ──────────────────────────────────────────────
$fromQrId = (int)($_GET['from_qr'] ?? 0);
$fromQr   = null;
$preItems = [];

/* ── Several suppliers from one parts request ──────────────────────────────
   One list of parts needed rarely comes from one supplier: the filters come
   from one, the brake pads from another, the trim from a third. The workshop's
   own note for this step reads "generate different LPO's to different
   suppliers from one part needed", and until now the page could not do it —
   ?from_qr= loaded every line of the request into a single order, with no way
   to say which lines this supplier is being asked for, and no sign that a
   previous order had already covered some of them.

   Two things make the fan-out work:
     - a supplier can be named in the link, so "Raise LPO → Supplier B" opens
       the form already pointed at them;
     - the lines already on an LPO for this request are counted, so the form
       opens with those unticked and says which order took them.
   Nothing is hidden: an already-ordered line is still listed and can be
   re-ticked, because a part does sometimes have to be ordered twice. */
$preSupplierId = (int)($_GET['supplier_id'] ?? 0);
$preJobId      = (int)($_GET['job_id'] ?? 0);
$qrSiblings    = [];     // LPOs already raised from this parts request
$qrOrderedQty  = [];     // lower-cased part name => quantity already ordered

if ($fromQrId && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $s = $db->prepare("SELECT * FROM parts_requests WHERE id = ?");
        $s->execute([$fromQrId]);
        $fromQr = $s->fetch() ?: null;
    } catch (\Throwable $e) {}

    if ($fromQr) {
        $s = $db->prepare("SELECT * FROM parts_request_items WHERE request_id = ? ORDER BY id");
        $s->execute([$fromQrId]);
        foreach ($s->fetchAll() as $it) {
            $inv = null;
            if (!empty($it['part_number'])) {
                $q = $db->prepare("SELECT id, part_name, unit_price, unit FROM inventory WHERE part_number = ? LIMIT 1");
                $q->execute([$it['part_number']]);
                $inv = $q->fetch() ?: null;
            }
            if (!$inv) {
                $q = $db->prepare("SELECT id, part_name, unit_price, unit FROM inventory WHERE LOWER(part_name) = LOWER(?) LIMIT 1");
                $q->execute([$it['part_name']]);
                $inv = $q->fetch() ?: null;
            }
            $preItems[] = [
                'desc'   => $it['part_name'],
                'inv_id' => $inv ? $inv['id'] : '',
                'qty'    => $it['quantity_requested'],
                'unit'   => ($inv && !empty($inv['unit'])) ? $inv['unit'] : 'piece',
                'price'  => $inv ? (float)$inv['unit_price'] : 0,
            ];
        }
        if (empty($preItems)) {
            $preItems[] = ['desc' => '', 'inv_id' => '', 'qty' => 1, 'unit' => 'piece', 'price' => 0];
        }

        // Orders already raised against this request, and what they took.
        try {
            $sib = $db->prepare("
                SELECT l.id, l.lpo_number, l.status, l.total,
                       s.name AS supplier_name,
                       (SELECT COUNT(*) FROM lpo_items li WHERE li.lpo_id = l.id) AS line_count
                  FROM lpo l
             LEFT JOIN suppliers s ON s.id = l.supplier_id
                 WHERE l.parts_request_id = ?
              ORDER BY l.id DESC
            ");
            $sib->execute([$fromQrId]);
            $qrSiblings = $sib->fetchAll(PDO::FETCH_ASSOC);

            // Matched on description because an LPO line need not come from
            // inventory — a supplier's own part name is often all there is.
            $ord = $db->prepare("
                SELECT LOWER(TRIM(li.description)) AS k, SUM(li.quantity) AS q
                  FROM lpo_items li
                  JOIN lpo l ON l.id = li.lpo_id
                 WHERE l.parts_request_id = ?
                   AND l.status <> 'cancelled'
              GROUP BY LOWER(TRIM(li.description))
            ");
            $ord->execute([$fromQrId]);
            foreach ($ord->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $qrOrderedQty[$r['k']] = (float)$r['q'];
            }
        } catch (\Throwable $e) { $qrSiblings = []; $qrOrderedQty = []; }

        // Mark each prefilled line with how much of it is already on an order.
        foreach ($preItems as $i => $it) {
            $k = strtolower(trim((string)$it['desc']));
            $already = $k === '' ? 0.0 : (float)($qrOrderedQty[$k] ?? 0);
            $preItems[$i]['ordered'] = $already;
            // Outstanding, never negative — a line ordered twice over is done,
            // not owed back.
            $preItems[$i]['outstanding'] = max(0.0, (float)$it['qty'] - $already);
        }
    }
}

/* ── Arriving from a quotation ─────────────────────────────────────────────
   Step 6 hands over to step 7 here. "Next: Purchase Order" on a quotation
   means "order what we just quoted", and it used to open an empty form: the
   whole quotation had to be retyped against the screen it was copied from,
   which is how a line goes missing and a client is billed for a part nobody
   ordered.

   Every line comes across, labour and service included, because the person
   raising the order is the one who knows which of them a supplier is actually
   being asked for -- and a line that is not theirs is one click to remove,
   where a line that was never shown is invisible.

   Prices are the one thing not copied across blindly. A quotation carries what
   the client is charged; an order carries what we pay. Where the part is in
   stock its own cost is used, and where it is not the quoted figure is offered
   as a starting point and said to be one, so nobody orders at the retail price
   without having seen it. */
$fromQuoteId = (int)($_GET['quotation_id'] ?? 0);
$fromQuote   = null;
$quoteRetail = [];   // line index => the quoted price, where it is standing in for a cost

if ($fromQuoteId && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $qq = $db->prepare("SELECT q.*, c.name AS client_name,
                                   car.make, car.model, car.registration_number
                              FROM quotations q
                         LEFT JOIN clients c ON c.id = q.client_id
                         LEFT JOIN cars car  ON car.id = q.car_id
                             WHERE q.id = ?");
        $qq->execute([$fromQuoteId]);
        $fromQuote = $qq->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) { $fromQuote = null; }

    if (!$fromQuote) {
        $fromQuoteId = 0;
    } else {
        // The job the quotation was raised against, so the order keeps the
        // same thread even when the link was opened from the quotation alone.
        if (empty($preJobId) && !empty($fromQuote['job_id'])) {
            $preJobId = (int)$fromQuote['job_id'];
        }

        /* A parts request is the more exact ordering document -- it is written
           supplier-side, with part numbers -- so when both are in the link it
           keeps the items and the quotation is only recorded alongside. */
        if (empty($preItems)) {
            $qi = $db->prepare("SELECT item_type, inventory_id, description, quantity, unit_price
                                  FROM quotation_items WHERE quotation_id = ? ORDER BY id");
            $qi->execute([$fromQuoteId]);
            foreach ($qi->fetchAll(PDO::FETCH_ASSOC) as $n => $it) {
                $inv = null;
                if (!empty($it['inventory_id'])) {
                    $g = $db->prepare("SELECT id, part_name, unit_price, unit FROM inventory WHERE id = ? LIMIT 1");
                    $g->execute([(int)$it['inventory_id']]);
                    $inv = $g->fetch(PDO::FETCH_ASSOC) ?: null;
                }
                if (!$inv && $it['description'] !== '') {
                    $g = $db->prepare("SELECT id, part_name, unit_price, unit FROM inventory WHERE LOWER(part_name) = LOWER(?) LIMIT 1");
                    $g->execute([$it['description']]);
                    $inv = $g->fetch(PDO::FETCH_ASSOC) ?: null;
                }
                $isPart = ($it['item_type'] ?? 'part') === 'part';
                if (!$inv) $quoteRetail[$n] = (float)$it['unit_price'];
                $preItems[] = [
                    'desc'   => $it['description'],
                    'inv_id' => $inv ? $inv['id'] : '',
                    'qty'    => $it['quantity'],
                    'unit'   => $inv && !empty($inv['unit']) ? $inv['unit'] : ($isPart ? 'piece' : 'service'),
                    'price'  => $inv ? (float)$inv['unit_price'] : (float)$it['unit_price'],
                    'kind'   => $it['item_type'] ?? 'part',
                ];
            }
            if (empty($preItems)) {
                $preItems[] = ['desc' => '', 'inv_id' => '', 'qty' => 1, 'unit' => 'piece', 'price' => 0];
            }
        }
    }
}

/* A job card can also start an LPO directly — its "New LPO" button has always
   passed ?job_id= and this page has never read it, so the order lost the link
   to the work it was for. */
$preJob = null;
if ($preJobId) {
    try {
        $jq = $db->prepare("SELECT id, job_number, car_id FROM workshop_jobs WHERE id = ?");
        $jq->execute([$preJobId]);
        $preJob = $jq->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) { $preJob = null; }
    if (!$preJob) $preJobId = 0;
}
$usePreFill = !empty($preItems) && !isset($_POST['item_desc']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $suppId = (int)($_POST['supplier_id'] ?? 0);
    $prId   = (int)($_POST['parts_request_id'] ?? 0) ?: null;
    // The quotation this order was raised from. Checked against the table for
    // the same reason the job is: a dangling id is worse than none.
    $quoteId = (int)($_POST['quotation_id'] ?? 0) ?: null;
    if ($quoteId) {
        $qv = $db->prepare("SELECT id FROM quotations WHERE id = ?");
        $qv->execute([$quoteId]);
        if (!$qv->fetchColumn()) $quoteId = null;
    }
    // The job this order is for, when the order started from a job card.
    $jobId  = (int)($_POST['job_id'] ?? 0) ?: null;
    if ($jobId) {
        $jv = $db->prepare("SELECT id FROM workshop_jobs WHERE id = ?");
        $jv->execute([$jobId]);
        if (!$jv->fetchColumn()) $jobId = null;
    }
    $date     = $_POST['date'] ?? date('Y-m-d');
    $expDel   = $_POST['expected_delivery'] ?: null;
    $taxRate  = (float)($_POST['tax_rate'] ?? 16);
    $delAddr  = trim($_POST['delivery_address'] ?? '');
    $notes    = trim($_POST['notes'] ?? '');
    $approvedBy = trim($_POST['approved_by'] ?? '');

    $itemDescs  = $_POST['item_desc'] ?? [];
    $itemInvIds = $_POST['item_inv_id'] ?? [];
    $itemQtys   = $_POST['item_qty'] ?? [];
    $itemUnits  = $_POST['item_unit'] ?? [];
    $itemPrices = $_POST['item_price'] ?? [];

    if (!$suppId) $errors[] = 'Please select a supplier.';
    if (empty(array_filter($itemDescs))) $errors[] = 'Add at least one item.';

    if (empty($errors)) {
        $db->beginTransaction();
        try {
            $subtotal = 0;
            foreach ($itemQtys as $i => $qty) { $subtotal += $qty * (float)($itemPrices[$i] ?? 0); }
            $taxAmt = $subtotal * ($taxRate / 100);
            $total  = $subtotal + $taxAmt;

            $lpoNum = nextNumber('lpo','lpo_number', getSetting('lpo_prefix','LPO'));
            $db->prepare("INSERT INTO lpo (lpo_number,supplier_id,parts_request_id,quotation_id,job_id,date,expected_delivery,tax_rate,subtotal,tax_amount,total,delivery_address,notes,approved_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
               ->execute([$lpoNum,$suppId,$prId,$quoteId,$jobId,$date,$expDel,$taxRate,$subtotal,$taxAmt,$total,$delAddr,$notes,$approvedBy]);
            $lpoId = $db->lastInsertId();

            $iStmt = $db->prepare("INSERT INTO lpo_items (lpo_id,inventory_id,description,quantity,unit,unit_price,total) VALUES (?,?,?,?,?,?,?)");
            foreach ($itemDescs as $i => $desc) {
                if (!$desc) continue;
                $qty   = (float)($itemQtys[$i] ?? 1);
                $price = (float)($itemPrices[$i] ?? 0);
                $unit  = $itemUnits[$i] ?? 'piece';
                $invId = $itemInvIds[$i] ?: null;
                $iStmt->execute([$lpoId,$invId,$desc,$qty,$unit,$price,$qty*$price]);
            }
            $db->commit();
            setFlash('success',"LPO {$lpoNum} created.");
            redirect(BASE_URL.'/modules/lpo/view.php?id='.$lpoId);
        } catch(Exception $e){ $db->rollBack(); $errors[]=$e->getMessage(); }
    }
}
$vatRate = getSetting('vat_rate','16');
include __DIR__ . '/../../includes/header.php';
?>
<?php
/* Step 7 of the workshop's nine. */
wfRail(wfStepOf('lpo'), wfContext([
    'parts_request_id' => $fromQrId,
    'quotation_id'     => $fromQuoteId,
    'job_id'           => $preJobId,
    'car_id'           => (int)($preJob['car_id'] ?? 0),
    'supplier_id'      => $preSupplierId,
]));
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <nav aria-label="breadcrumb" class="mb-1">
            <ol class="breadcrumb mb-0" style="font-size:12px">
                <li class="breadcrumb-item"><a href="index.php" class="text-decoration-none">LPOs</a></li>
                <li class="breadcrumb-item active">New</li>
            </ol>
        </nav>
        <h5 class="mb-0 d-flex align-items-center gap-2">
            <span style="width:32px;height:32px;background:#d97706;color:#fff;border-radius:7px;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0">
                <i class="fa fa-file-contract" style="font-size:13px"></i>
            </span>
            Create Local Purchase Order
        </h5>
    </div>
    <a href="index.php" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back</a>
</div>

<?php if ($errors): ?>
<div class="alert alert-danger d-flex gap-2 align-items-start mb-3" style="border-radius:8px;border:none">
    <i class="fa fa-circle-exclamation mt-1 flex-shrink-0"></i>
    <ul class="mb-0 ps-2"><?php foreach($errors as $err) echo "<li>".e($err)."</li>"; ?></ul>
</div>
<?php endif; ?>

<?php if ($fromQr): ?>
<div class="d-flex gap-3 align-items-start p-3 mb-4 rounded-3" style="background:#fffbeb;border:1px solid #fde68a">
    <span style="width:32px;height:32px;background:#d97706;color:#fff;border-radius:7px;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:1px">
        <i class="fa fa-bolt" style="font-size:13px"></i>
    </span>
    <div class="flex-fill">
        <div class="fw-semibold mb-1" style="color:#92400e">
            Pre-filling from Quote Request
            <a href="<?= BASE_URL ?>/modules/parts_requests/view.php?id=<?= $fromQrId ?>"
               class="fw-bold text-decoration-none ms-1" style="color:#d97706">
                <?= e($fromQr['request_number']) ?>
            </a>
        </div>
        <div class="small text-muted">
            <?php $parts = array_filter([
                $fromQr['client_name'] ?? '',
                trim(($fromQr['car_make'] ?? '') . ' ' . ($fromQr['car_model'] ?? '')),
                $fromQr['car_registration'] ? strtoupper($fromQr['car_registration']) : '',
            ]); ?>
            <?= e(implode(' — ', $parts)) ?>
            &nbsp;·&nbsp; <?= count($preItems) ?> item<?= count($preItems) !== 1 ? 's' : '' ?> pre-filled
        </div>
    </div>
</div>
<?php endif; ?>

<form method="POST">
<?php /* Keeps the job and the quotation this order was raised for across a
         failed submit -- a validation bounce used to drop them silently, and
         the order that eventually saved had no link to the work it was for. */ ?>
<input type="hidden" name="job_id" value="<?= (int)($_POST['job_id'] ?? $preJobId) ?>">
<input type="hidden" name="quotation_id" value="<?= (int)($_POST['quotation_id'] ?? $fromQuoteId) ?>">
<?php if ($fromQuote): ?>
<div class="d-flex gap-3 align-items-start p-3 mb-4 rounded-3" style="background:#eef2ff;border:1px solid #c7d2fe">
    <span style="width:32px;height:32px;background:#4f46e5;color:#fff;border-radius:7px;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:1px">
        <i class="fa fa-file-invoice" style="font-size:13px"></i>
    </span>
    <div class="flex-fill">
        <div class="fw-semibold mb-1" style="color:#3730a3">
            Ordering what was quoted on
            <a href="<?= BASE_URL ?>/modules/quotations/view.php?id=<?= (int)$fromQuoteId ?>"
               class="fw-bold text-decoration-none ms-1" style="color:#4f46e5">
                <?= e($fromQuote['quotation_number']) ?>
            </a>
        </div>
        <div class="small text-muted">
            <?php $qp = array_filter([
                $fromQuote['client_name'] ?: ($fromQuote['customer_name'] ?? ''),
                trim(($fromQuote['make'] ?? '') . ' ' . ($fromQuote['model'] ?? '')),
                !empty($fromQuote['registration_number']) ? strtoupper($fromQuote['registration_number']) : '',
            ]); ?>
            <?= e(implode(' — ', $qp)) ?>
            <?php if ($usePreFill && $fromQuoteId && !$fromQrId): ?>
            &nbsp;·&nbsp; <?= count($preItems) ?> line<?= count($preItems) !== 1 ? 's' : '' ?> brought across
            <?php endif; ?>
            <?php if ($quoteRetail): ?>
            <div class="mt-1" style="color:#92400e">
                <i class="fa fa-triangle-exclamation me-1"></i>
                <?= count($quoteRetail) ?> line<?= count($quoteRetail) !== 1 ? 's are' : ' is' ?>
                priced at what the client was quoted, not at what a supplier charges —
                check <?= count($quoteRetail) !== 1 ? 'those figures' : 'that figure' ?> before sending.
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>
<?php if ($preJob): ?>
<div class="alert alert-info d-flex align-items-center gap-2 py-2 mb-3">
    <i class="fa fa-screwdriver-wrench"></i>
    <span>Ordering for job card
        <a href="<?= BASE_URL ?>/modules/jobs/view.php?id=<?= (int)$preJob['id'] ?>" class="fw-semibold"><?= e($preJob['job_number']) ?></a>.
    </span>
</div>
<?php endif; ?>
<?php if ($qrSiblings): ?>
<?php /* What this request has already been ordered against, so a second
          supplier's order is raised knowing what the first one took. */ ?>
<div class="card mb-3 border-warning border-opacity-50">
    <div class="card-header bg-warning bg-opacity-10 fw-semibold py-2" style="font-size:13px">
        <i class="fa fa-layer-group me-2 text-warning"></i>
        Orders already raised from this quote request
        <span class="badge bg-warning text-dark ms-1"><?= count($qrSiblings) ?></span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm mb-0 align-middle" style="font-size:12.5px">
            <thead class="table-light">
                <tr><th>LPO</th><th>Supplier</th><th class="text-center">Lines</th><th class="text-end">Total</th><th>Status</th></tr>
            </thead>
            <tbody>
            <?php foreach ($qrSiblings as $sb): ?>
                <tr>
                    <td><a href="<?= BASE_URL ?>/modules/lpo/view.php?id=<?= (int)$sb['id'] ?>" class="fw-semibold"><?= e($sb['lpo_number']) ?></a></td>
                    <td><?= e($sb['supplier_name'] ?: '—') ?></td>
                    <td class="text-center"><?= (int)$sb['line_count'] ?></td>
                    <td class="text-end"><?= number_format((float)$sb['total'], 2) ?></td>
                    <td><span class="badge bg-secondary bg-opacity-75"><?= e(ucfirst($sb['status'])) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
<div class="row g-4">
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header"><i class="fa fa-list me-2"></i>Items to Order</div>
            <div class="card-body line-items-wrapper">
                <div class="table-responsive">
                    <table class="table table-sm mb-2">
                        <thead><tr><th>Description</th><th>Part (Stock)</th><th>Qty</th><th>Unit</th><th>Unit Price</th><th>Total</th><th></th></tr></thead>
                        <tbody class="line-items-body">
                            <?php
                            $lineItems = isset($_POST['item_desc'])
                                ? array_keys($_POST['item_desc'])
                                : ($usePreFill ? array_keys($preItems) : [0]);
                            ?>
                            <?php foreach($lineItems as $i):
                                $pre    = $usePreFill ? ($preItems[$i] ?? []) : [];
                                $pDesc  = $_POST['item_desc'][$i]   ?? $pre['desc']   ?? '';
                                $pInvId = $_POST['item_inv_id'][$i] ?? $pre['inv_id'] ?? '';
                                $pOrd   = (float)($pre['ordered'] ?? 0);
                                $pAsked = (float)($pre['qty'] ?? 0);
                                /* Opens at what this request still has outstanding, so a
                                   second supplier's order does not arrive pre-filled with
                                   parts the first supplier is already bringing.

                                   A line another order has taken in full opens EMPTY, not
                                   at its original quantity: filling it back in would make
                                   double-ordering the default and the warning beside it a
                                   formality. Blank means somebody has to type the figure,
                                   which is the deliberate act that re-ordering should be. */
                                if (isset($_POST['item_qty'][$i])) {
                                    $pQty = $_POST['item_qty'][$i];
                                } elseif (isset($pre['outstanding'])) {
                                    $pQty = $pre['outstanding'] > 0 ? $pre['outstanding'] : '';
                                } else {
                                    $pQty = $pre['qty'] ?? 1;
                                }
                                $pUnit  = $_POST['item_unit'][$i]   ?? $pre['unit']   ?? 'piece';
                                $pPrice = $_POST['item_price'][$i]  ?? $pre['price']  ?? 0;
                            ?>
                            <tr class="line-item-row<?= $pOrd > 0 ? ' table-warning' : '' ?>">
                                <td>
                                    <input type="text" name="item_desc[]" class="form-control form-control-sm item-desc" value="<?= e($pDesc) ?>" placeholder="Item description..." required>
                                    <?php /* A quotation's labour and service lines come across with
                                             everything else, but they are not things a parts supplier
                                             sells. Saying so beside the line is the difference between
                                             an order somebody tidied and an order somebody sent. */ ?>
                                    <?php $pKind = $pre['kind'] ?? 'part'; if ($pKind !== 'part'): ?>
                                    <div class="form-text" style="font-size:11px;color:#4f46e5">
                                        <i class="fa fa-circle-info me-1"></i>
                                        Quoted as <?= e($pKind) ?>, not a part — remove it unless the supplier is doing this work
                                    </div>
                                    <?php endif; ?>
                                    <?php if ($pOrd > 0): ?>
                                    <div class="form-text text-warning-emphasis" style="font-size:11px">
                                        <i class="fa fa-triangle-exclamation me-1"></i>
                                        <?= rtrim(rtrim(number_format($pOrd, 2, '.', ''), '0'), '.') ?>
                                        of <?= rtrim(rtrim(number_format($pAsked, 2, '.', ''), '0'), '.') ?>
                                        already on another order for this request<?php
                                        if ($pOrd >= $pAsked && $pAsked > 0) {
                                            echo ' — nothing outstanding, so the quantity is blank';
                                        } ?>
                                    </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <select name="item_inv_id[]" class="form-select form-select-sm select2 inventory-select" style="min-width:150px">
                                        <option value="">Not in stock</option>
                                        <?php foreach($inventory as $inv): ?>
                                        <option value="<?= $inv['id'] ?>" data-price="<?= $inv['unit_price'] ?>" data-desc="<?= e($inv['part_name']) ?>" <?= $pInvId==$inv['id']?'selected':'' ?>>
                                            <?= e(($inv['part_number']?$inv['part_number'].' — ':'').$inv['part_name']) ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td><input type="number" name="item_qty[]" class="form-control form-control-sm item-qty" style="width:70px" value="<?= e($pQty) ?>" min="0.01" step="0.01"></td>
                                <td><input type="text" name="item_unit[]" class="form-control form-control-sm" style="width:80px" value="<?= e($pUnit) ?>"></td>
                                <td><input type="number" name="item_price[]" class="form-control form-control-sm item-price" style="width:90px" value="<?= e($pPrice) ?>" min="0" step="0.01"></td>
                                <td><strong class="item-total">0.00</strong></td>
                                <td><button type="button" class="btn btn-xs btn-outline-danger remove-line-item"><i class="fa fa-times"></i></button></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <button type="button" class="btn btn-sm btn-outline-primary add-line-item"><i class="fa fa-plus me-1"></i>Add Item</button>
            </div>
        </div>
        <div class="card mt-3"><div class="card-body">
            <div class="row g-3">
                <div class="col-md-6"><label class="form-label">Delivery Address</label><textarea name="delivery_address" class="form-control" rows="2" placeholder="Nairobi Workshop, ..."><?= e($_POST['delivery_address']??'') ?></textarea></div>
                <div class="col-md-6"><label class="form-label">Notes / Special Instructions</label><textarea name="notes" class="form-control" rows="2"><?= e($_POST['notes'] ?? ($fromQr['notes'] ?? '')) ?></textarea></div>
            </div>
        </div></div>
    </div>

    <div class="col-lg-4">
        <div class="card mb-3"><div class="card-header">LPO Details</div><div class="card-body">
            <div class="row g-3">
                <div class="col-12"><label class="form-label">Supplier <span class="text-danger">*</span></label>
                    <select name="supplier_id" class="form-select select2" required>
                        <option value="">Select supplier...</option>
                        <?php foreach($suppliers as $s): ?><option value="<?= $s['id'] ?>" <?= (int)($_POST['supplier_id'] ?? $preSupplierId)===(int)$s['id']?'selected':'' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12"><label class="form-label">Linked Quote Request</label>
                    <select name="parts_request_id" class="form-select select2">
                        <option value="">None</option>
                        <?php foreach($partsRequests as $pr): ?>
                        <option value="<?= (int)$pr['id'] ?>"
                                <?= (($_POST['parts_request_id'] ?? $fromQrId) == $pr['id']) ? 'selected' : '' ?>>
                            <?= e($pr['request_number']) ?>
                            <?= $pr['client_name'] ? ' — '.e($pr['client_name']) : '' ?>
                            <?php if ($pr['car_make'] || $pr['car_registration']): ?>
                            (<?= e(trim(($pr['car_make']??'').' '.($pr['car_model']??''))) ?><?= $pr['car_registration'] ? ' · '.e($pr['car_registration']) : '' ?>)
                            <?php endif; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6"><label class="form-label">LPO Date</label><input type="date" name="date" class="form-control" value="<?= e($_POST['date']??date('Y-m-d')) ?>"></div>
                <div class="col-6"><label class="form-label">Expected Delivery</label><input type="date" name="expected_delivery" class="form-control" value="<?= e($_POST['expected_delivery']??'') ?>"></div>
                <div class="col-12"><label class="form-label">Approved By</label><input type="text" name="approved_by" class="form-control" value="<?= e($_POST['approved_by']??'') ?>"></div>
            </div>
        </div></div>

        <div class="card"><div class="card-header"><i class="fa fa-calculator me-2"></i>Totals</div><div class="card-body">
            <table class="table table-sm mb-0">
                <tr><td class="text-muted">Subtotal</td><td class="text-end fw-semibold">KES <span id="subtotal_display">0.00</span></td></tr>
                <tr><td class="text-muted">VAT</td>
                    <td class="text-end">
                        <div class="input-group input-group-sm justify-content-end" style="max-width:110px;margin-left:auto"><input type="number" id="tax_rate" name="tax_rate" class="form-control form-control-sm" value="<?= e($_POST['tax_rate']??$vatRate) ?>" min="0" max="100" step="0.01"><span class="input-group-text">%</span></div>
                        <div class="mt-1">KES <span id="tax_display">0.00</span></div>
                    </td>
                </tr>
                <tr class="table-warning"><td><strong>Total</strong></td><td class="text-end"><strong>KES <span id="total_display">0.00</span></strong></td></tr>
            </table>
            <input type="hidden" id="overall_discount" value="0">
            <input type="hidden" id="hidden_subtotal" name="hidden_subtotal"><input type="hidden" id="hidden_discount" name="hidden_discount"><input type="hidden" id="hidden_tax" name="hidden_tax"><input type="hidden" id="hidden_total" name="hidden_total">
            <button type="submit" class="btn btn-warning w-100 mt-3 text-dark"><i class="fa fa-save me-1"></i>Save LPO</button>
        </div></div>
    </div>
</div>
</form>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
