<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/notifications.php';
require_once __DIR__ . '/../../includes/mailer.php';
require_once __DIR__ . '/../../includes/workflow.php';
require_once __DIR__ . '/_lpo.php';
require_once __DIR__ . '/../finance/_accounts.php';
requireLogin();
canAccess('lpo') || die('Access denied.');
$id=(int)($_GET['id']??0); if(!$id) redirect(BASE_URL.'/modules/lpo/index.php');
$db=getDB();
lpoSchemaEnsure($db);
$stmt=$db->prepare("SELECT l.*,s.name AS supplier_name,s.contact_person,s.phone AS supplier_phone,s.email AS supplier_email,s.address AS supplier_address,s.pin_number AS supplier_pin,pr.request_number AS linked_qr_number,pr.id AS linked_qr_id FROM lpo l JOIN suppliers s ON s.id=l.supplier_id LEFT JOIN parts_requests pr ON pr.id=l.parts_request_id WHERE l.id=?");
$stmt->execute([$id]); $lpo=$stmt->fetch();
if(!$lpo){setFlash('error','Not found.');redirect(BASE_URL.'/modules/lpo/index.php');}
$items=$db->prepare("SELECT * FROM lpo_items WHERE lpo_id=? ORDER BY id"); $items->execute([$id]); $items=$items->fetchAll();

// Ensure this LPO is synced with expenses (unpaid, partial, or paid)
lpoSyncExpense($db, $id);
$stmt->execute([$id]);
$lpo = $stmt->fetch();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['lpo_action'])) {
    verifyCsrf();
    $meId = (int)(authUser()['id'] ?? 0);
    if ($_POST['lpo_action'] === 'record_payment') {
        lpoCanPay() || die('Permission denied.');
        $res = lpoRecordPayment($db, $id, $_POST, $meId);
        if ($res['ok']) {
            setFlash('success', "Recorded payment {$res['payment_number']} (" . money((float)$_POST['amount']) . "). LPO & Expense updated to " . ucfirst($res['payment_status']) . '.');
        } else {
            setFlash('error', $res['error']);
        }
        redirect('view.php?id=' . $id . '#lpoPayments');
    } elseif ($_POST['lpo_action'] === 'void_payment') {
        lpoCanVoidPayment() || die('Permission denied.');
        $payId = (int)($_POST['payment_id'] ?? 0);
        $res = lpoVoidPayment($db, $payId, $meId, (string)($_POST['void_reason'] ?? ''));
        setFlash($res['ok'] ? 'success' : 'error', $res['ok'] ? 'Payment reversed and expense updated.' : $res['error']);
        redirect('view.php?id=' . $id . '#lpoPayments');
    }
}

if(isset($_GET['status'])){
    canWrite('lpo') || die('Permission denied.');
    $db->prepare("UPDATE lpo SET status=? WHERE id=?")->execute([$_GET['status'],$id]);
    lpoSyncExpense($db, $id, (int)(authUser()['id'] ?? 0) ?: null);
    // Email supplier when LPO is marked sent
    if ($_GET['status'] === 'sent' && $lpo['supplier_email'] && filter_var($lpo['supplier_email'], FILTER_VALIDATE_EMAIL)) {
        $subj = "Purchase Order " . $lpo['lpo_number'] . " from " . getSetting('company_name', 'Mascardi System');
        $rows = '';
        foreach ($items as $it) {
            $rows .= '<tr><td>' . e($it['description']) . '</td><td style="text-align:center">' . $it['quantity'] . ' ' . e($it['unit']) . '</td><td style="text-align:right">' . money((float)$it['unit_price']) . '</td><td style="text-align:right">' . money((float)$it['total']) . '</td></tr>';
        }
        $attn = $lpo['contact_person'] ? ' (' . e($lpo['contact_person']) . ')' : '';
        $body = "<p>Dear " . e($lpo['supplier_name']) . "{$attn},</p>
                <p>Please find below our Purchase Order <strong>" . e($lpo['lpo_number']) . "</strong>. Kindly acknowledge receipt and confirm delivery details.</p>
                <table class='data'>
                  <thead><tr><th>Description</th><th>Qty</th><th>Unit Price</th><th>Total</th></tr></thead>
                  <tbody>{$rows}</tbody>
                </table>
                <table class='data' style='margin-top:8px'>
                  <tr><td>Subtotal</td><td style='text-align:right'>" . money((float)$lpo['subtotal']) . "</td></tr>
                  <tr><td>VAT (" . $lpo['tax_rate'] . "%)</td><td style='text-align:right'>" . money((float)$lpo['tax_amount']) . "</td></tr>
                  <tr class='total-row'><td><strong>Total</strong></td><td style='text-align:right'><strong>" . money((float)$lpo['total']) . "</strong></td></tr>
                </table>
                " . ($lpo['expected_delivery'] ? "<p>Expected delivery: <strong>" . fmtDate($lpo['expected_delivery']) . "</strong></p>" : '') . "
                " . ($lpo['notes'] ? "<p><em>" . e($lpo['notes']) . "</em></p>" : '') . "
                <p>Please deliver to: " . e(getSetting('company_address', '')) . "</p>";
        sendMail($lpo['supplier_email'], $lpo['supplier_name'], $subj, mailTemplate($subj, $body), 'lpo', $id);
    }
    // If received, update inventory
    if($_GET['status']==='received'){
        foreach($items as $item){
            if($item['inventory_id']){
                $db->prepare("UPDATE inventory SET quantity=quantity+? WHERE id=?")->execute([$item['quantity'],$item['inventory_id']]);
                $newQty=$db->query("SELECT quantity FROM inventory WHERE id={$item['inventory_id']}")->fetchColumn();
                $db->prepare("INSERT INTO inventory_transactions (inventory_id,transaction_type,quantity,balance,reference_type,reference_id,notes) VALUES (?,?,?,?,?,?,?)")->execute([$item['inventory_id'],'in',$item['quantity'],$newQty,'lpo',$id,'Received from LPO '.$lpo['lpo_number']]);
            }
        }
        notifyRoles(['admin','workshop_manager'], 'lpo',
            "LPO Received: {$lpo['lpo_number']}",
            count($items) . ' item(s) added to inventory from ' . $lpo['supplier_name'],
            BASE_URL . '/modules/lpo/view.php?id=' . $id
        );
        setFlash('success','LPO marked as received. Inventory updated.');
    } else { setFlash('success','Status updated.'); }
    redirect('view.php?id='.$id);
}

/* Where this order sits in the job, and the orders raised alongside it. */
$lpoPayments = lpoPaymentsFor($db, $id, true);
$lpoExpense  = lpoLinkedExpense($db, $id);
$lpoTotal    = (float)$lpo['total'];
$lpoPaid     = (float)($lpo['amount_paid'] ?? 0);
$lpoBalance  = max(0.0, round($lpoTotal - $lpoPaid, 2));
$lpoPayStat  = (string)($lpo['payment_status'] ?? lpoPaymentStatusFor($lpoTotal, $lpoPaid));
$canPayLpo   = lpoCanPay() && $lpoBalance > 0.009 && (string)$lpo['status'] !== 'cancelled';

$lpoQuote = null; $lpoJob = null;
try {
    if (!empty($lpo['quotation_id'])) {
        $s = $db->prepare("SELECT id, quotation_number, client_id, car_id FROM quotations WHERE id = ?");
        $s->execute([(int)$lpo['quotation_id']]); $lpoQuote = $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!empty($lpo['job_id'])) {
        $s = $db->prepare("SELECT id, job_number, car_id FROM workshop_jobs WHERE id = ?");
        $s->execute([(int)$lpo['job_id']]); $lpoJob = $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }
} catch (\Throwable $e) {}
$siblings = array_values(array_filter(lpoBatch($db, (string)($lpo['batch_ref'] ?? '')), fn($b) => (int)$b['id'] !== $id));

if ($canPayLpo) {
    ob_start();
    $acctHtml = acctSelect($db, 'account_id', 0, 'form-select');
    ?>
    <style>
    #lpoPayModal .modal-content{background:#ffffff !important;color:#101828 !important;border:1px solid #d0d9e8 !important;border-radius:16px !important;opacity:1 !important}
    #lpoPayModal .modal-content::before,#lpoPayModal .modal-content::after{display:none !important}
    [data-theme="dark"] #lpoPayModal .modal-content{background:#101a30 !important;color:#e6edf7 !important;border:1px solid #2a3f66 !important}
    </style>
    <div class="modal fade" id="lpoPayModal" tabindex="-1" aria-labelledby="lpoPayModalH" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" class="modal-content">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="lpo_action" value="record_payment">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title mb-0" id="lpoPayModalH"><i class="fa fa-money-bill-wave me-2 text-success"></i>Record LPO Payment</h5>
                        <div class="text-muted small"><?= e($lpo['lpo_number']) ?> · <?= e($lpo['supplier_name']) ?></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-sm-6">
                            <label class="form-label fw-semibold">Amount (KES) <span class="text-danger">*</span></label>
                            <input type="number" name="amount" class="form-control" step="0.01" min="0.01"
                                   max="<?= number_format($lpoBalance, 2, '.', '') ?>"
                                   value="<?= number_format($lpoBalance, 2, '.', '') ?>" required>
                            <div class="form-text">Remaining balance: <?= money($lpoBalance) ?></div>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label fw-semibold">Payment Date <span class="text-danger">*</span></label>
                            <input type="date" name="payment_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label fw-semibold">Method <span class="text-danger">*</span></label>
                            <select name="payment_method" class="form-select" required>
                                <option value="bank">Bank Transfer</option>
                                <option value="mpesa">M-Pesa</option>
                                <option value="cash">Cash</option>
                                <option value="cheque">Cheque</option>
                            </select>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label fw-semibold">Reference / Txn Code</label>
                            <input type="text" name="reference" class="form-control" maxlength="120" placeholder="e.g. EFT / M-Pesa code">
                        </div>
                        <?php if ($acctHtml !== ''): ?>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Paid From Account</label>
                            <?= $acctHtml ?>
                        </div>
                        <?php endif; ?>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Notes</label>
                            <input type="text" name="notes" class="form-control" maxlength="255" placeholder="Optional payment note">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-success"><i class="fa fa-check me-1"></i>Save Payment</button>
                </div>
            </form>
        </div>
    </div>
    <?php
    $extraModal = ob_get_clean();
}

$pageTitle=$lpo['lpo_number'];
include __DIR__ . '/../../includes/header.php';

/* Step 7 of the workshop's nine. Next is the invoice, which bills the client
   for what was quoted; the quotation and job travel with it. */
wfRail(wfStepOf('lpo'), wfContext([
    'parts_request_id' => (int)($lpo['parts_request_id'] ?? 0),
    'quotation_id'     => (int)($lpo['quotation_id'] ?? 0),
    'job_id'           => (int)($lpo['job_id'] ?? 0),
    'supplier_id'      => (int)$lpo['supplier_id'],
    'car_id'           => (int)($lpoQuote['car_id'] ?? $lpoJob['car_id'] ?? 0),
    'client_id'        => (int)($lpoQuote['client_id'] ?? 0),
]));
?>
<?php if ($siblings): ?>
<div class="alert alert-light border d-flex flex-wrap align-items-center gap-2 py-2 mb-3" style="font-size:13px">
    <i class="fa fa-layer-group text-warning"></i>
    <span>Raised together with</span>
    <?php foreach ($siblings as $sb): ?>
    <a href="view.php?id=<?= (int)$sb['id'] ?>" class="badge text-bg-light border text-decoration-none fw-semibold">
        <?= e($sb['lpo_number']) ?> <span class="fw-normal text-muted">· <?= e($sb['supplier_name']) ?></span>
    </a>
    <?php endforeach; ?>
    <a href="batch.php?ref=<?= e(urlencode((string)$lpo['batch_ref'])) ?>" class="ms-auto small">See all <?= count($siblings) + 1 ?> orders</a>
</div>
<?php endif; ?>
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <h5 class="mb-0">LPO: <strong><?= e($lpo['lpo_number']) ?></strong> <?= statusBadge($lpo['status']) ?> <?= statusBadge($lpoPayStat) ?></h5>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($canPayLpo): ?>
        <button type="button" class="btn btn-sm btn-success" data-bs-toggle="modal" data-bs-target="#lpoPayModal">
            <i class="fa fa-money-bill-wave me-1"></i>Record Payment
        </button>
        <?php endif; ?>
        <a href="print.php?id=<?= $id ?>" class="btn btn-sm btn-outline-dark" target="_blank"><i class="fa fa-print me-1"></i>Print / PDF</a>
        <?php if($lpo['status']==='draft' && canWrite('lpo')): ?>
        <a href="edit.php?id=<?= $id ?>" class="btn btn-sm btn-outline-secondary"><i class="fa fa-pen me-1"></i>Edit</a>
        <?php endif; ?>
        <?php if($lpo['status']==='draft'): ?>
        <a href="?id=<?= $id ?>&status=sent" class="btn btn-sm btn-outline-info">Mark Sent</a>
        <a href="?id=<?= $id ?>&status=acknowledged" class="btn btn-sm btn-outline-primary">Acknowledged</a>
        <?php endif; ?>
        <?php if(in_array($lpo['status'],['sent','acknowledged','partial'])): ?>
        <a href="?id=<?= $id ?>&status=received" class="btn btn-sm btn-success" onclick="return confirm('Mark as received and update inventory?')"><i class="fa fa-check me-1"></i>Mark Received</a>
        <?php endif; ?>
        <a href="index.php" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back</a>
        <?php if (hasRole('admin')): ?>
        <a href="delete.php?id=<?= $id ?>" class="btn btn-sm btn-danger"
           onclick="return confirm('Permanently delete LPO <?= e($lpo['lpo_number']) ?>? This cannot be undone.')">
            <i class="fa fa-trash me-1"></i>Delete
        </a>
        <?php endif; ?>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-4">
        <div class="card mb-3"><div class="card-header"><i class="fa fa-truck me-2"></i>Supplier</div><div class="card-body">
            <dl class="row mb-0" style="font-size:13.5px">
                <dt class="col-5 text-muted">Supplier</dt><dd class="col-7 fw-semibold"><?= e($lpo['supplier_name']) ?></dd>
                <dt class="col-5 text-muted">Contact</dt><dd class="col-7"><?= e($lpo['contact_person']??'—') ?></dd>
                <dt class="col-5 text-muted">Phone</dt><dd class="col-7"><?= e($lpo['supplier_phone']??'—') ?></dd>
                <dt class="col-5 text-muted">Email</dt><dd class="col-7"><?= e($lpo['supplier_email']??'—') ?></dd>
                <dt class="col-5 text-muted">PIN</dt><dd class="col-7"><?= e($lpo['supplier_pin']??'—') ?></dd>
            </dl>
        </div></div>
        <div class="card mb-3"><div class="card-header">LPO Info</div><div class="card-body">
            <dl class="row mb-0" style="font-size:13.5px">
                <dt class="col-5 text-muted">LPO No.</dt><dd class="col-7 fw-bold"><?= e($lpo['lpo_number']) ?></dd>
                <dt class="col-5 text-muted">Date</dt><dd class="col-7"><?= fmtDate($lpo['date']) ?></dd>
                <dt class="col-5 text-muted">Expected Del.</dt><dd class="col-7"><?= fmtDate($lpo['expected_delivery']) ?></dd>
                <dt class="col-5 text-muted">Delivery Date</dt><dd class="col-7"><?= fmtDate($lpo['delivery_date']) ?></dd>
                <dt class="col-5 text-muted">Quote Request</dt>
                <dd class="col-7">
                    <?php if (!empty($lpo['linked_qr_number'])): ?>
                    <a href="<?= BASE_URL ?>/modules/parts_requests/view.php?id=<?= $lpo['linked_qr_id'] ?>" class="fw-medium text-decoration-none">
                        <?= e($lpo['linked_qr_number']) ?>
                    </a>
                    <?php else: ?>—<?php endif; ?>
                </dd>
                <?php if ($lpoQuote): ?>
                <dt class="col-5 text-muted">Quotation</dt>
                <dd class="col-7"><a href="<?= BASE_URL ?>/modules/quotations/view.php?id=<?= (int)$lpoQuote['id'] ?>" class="fw-medium text-decoration-none"><?= e($lpoQuote['quotation_number']) ?></a></dd>
                <?php endif; ?>
                <?php if ($lpoJob): ?>
                <dt class="col-5 text-muted">Job Card</dt>
                <dd class="col-7"><a href="<?= BASE_URL ?>/modules/jobs/view.php?id=<?= (int)$lpoJob['id'] ?>" class="fw-medium text-decoration-none"><?= e($lpoJob['job_number']) ?></a></dd>
                <?php endif; ?>
                <dt class="col-5 text-muted">Approved By</dt><dd class="col-7"><?= e($lpo['approved_by']??'—') ?></dd>
            </dl>
        </div></div>
        <div class="card"><div class="card-header d-flex justify-content-between align-items-center"><span>Totals &amp; Payment</span><?= statusBadge($lpoPayStat) ?></div><div class="card-body">
            <table class="table table-sm mb-0">
                <tr><td class="text-muted">Subtotal</td><td class="text-end"><?= money($lpo['subtotal']) ?></td></tr>
                <tr><td class="text-muted">VAT (<?= $lpo['tax_rate'] ?>%)</td><td class="text-end"><?= money($lpo['tax_amount']) ?></td></tr>
                <tr class="table-warning"><td><strong>Total</strong></td><td class="text-end"><strong><?= money($lpoTotal) ?></strong></td></tr>
                <tr><td class="text-muted">Amount Paid</td><td class="text-end text-success fw-semibold"><?= money($lpoPaid) ?></td></tr>
                <tr><td class="text-muted">Balance Due</td><td class="text-end fw-bold <?= $lpoBalance > 0.009 ? 'text-danger' : 'text-success' ?>"><?= money($lpoBalance) ?></td></tr>
                <?php if ($lpoExpense): ?>
                <tr>
                    <td class="text-muted">Expense Ref</td>
                    <td class="text-end">
                        <a href="<?= BASE_URL ?>/modules/expenses/index.php?period=all&q=<?= urlencode((string)$lpo['lpo_number']) ?>" class="small fw-semibold text-decoration-none">
                            <?= e($lpoExpense['expense_number'] ?: 'Recorded') ?>
                        </a>
                    </td>
                </tr>
                <?php endif; ?>
            </table>
        </div></div>
    </div>
    <div class="col-lg-8">
        <div class="card"><div class="card-header">Items</div>
            <div class="card-body p-0">
                <table class="table mb-0">
                    <thead><tr><th class="ps-3">#</th><th>Description</th><th>Qty</th><th>Unit</th><th>Unit Price</th><th>Total</th></tr></thead>
                    <tbody>
                        <?php foreach($items as $i=>$item): ?>
                        <tr>
                            <td class="ps-3"><?= $i+1 ?></td>
                            <td><?= e($item['description']) ?></td>
                            <td><?= $item['quantity'] ?></td>
                            <td><?= e($item['unit']) ?></td>
                            <td><?= money($item['unit_price']) ?></td>
                            <td><strong><?= money($item['total']) ?></strong></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card mt-3" id="lpoPayments">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fa fa-money-bill-wave me-2 text-success"></i>Supplier Payments</span>
                <?php if ($canPayLpo): ?>
                <button type="button" class="btn btn-xs btn-success" data-bs-toggle="modal" data-bs-target="#lpoPayModal">
                    <i class="fa fa-plus me-1"></i>Record Payment
                </button>
                <?php endif; ?>
            </div>
            <div class="card-body p-0">
                <?php if (!$lpoPayments): ?>
                <div class="p-3 text-muted small">
                    No payments recorded yet. This LPO is automatically tracked as an <strong>Unpaid</strong> expense (<?= money($lpoTotal) ?>).
                </div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm mb-0" style="font-size:13px">
                        <thead>
                            <tr>
                                <th class="ps-3">Receipt</th>
                                <th>Date</th>
                                <th>Method</th>
                                <th>Account</th>
                                <th>Reference</th>
                                <th class="text-end">Amount</th>
                                <th>Recorded By</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($lpoPayments as $lp): $isVoid = !empty($lp['voided_at']); ?>
                        <tr class="<?= $isVoid ? 'opacity-50 text-decoration-line-through' : '' ?>">
                            <td class="ps-3"><code><?= e($lp['payment_number']) ?></code></td>
                            <td><?= fmtDate($lp['payment_date']) ?></td>
                            <td><span class="badge bg-light text-dark border"><?= e(ucfirst($lp['payment_method'])) ?></span></td>
                            <td class="small"><?= e($lp['account_name'] ?: '—') ?></td>
                            <td class="small"><code><?= e($lp['reference'] ?: '—') ?></code></td>
                            <td class="text-end fw-semibold <?= $isVoid ? 'text-muted' : 'text-success' ?>"><?= money((float)$lp['amount']) ?></td>
                            <td class="small text-muted"><?= e($lp['by_name'] ?: '—') ?></td>
                            <td class="pe-3 text-end">
                                <?php if (!$isVoid && lpoCanVoidPayment()): ?>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Reverse payment <?= e($lp['payment_number']) ?>?')">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                    <input type="hidden" name="lpo_action" value="void_payment">
                                    <input type="hidden" name="payment_id" value="<?= (int)$lp['id'] ?>">
                                    <input type="hidden" name="void_reason" value="Reversed on LPO">
                                    <button type="submit" class="btn btn-xs btn-outline-danger" title="Reverse payment"><i class="fa fa-rotate-left"></i></button>
                                </form>
                                <?php elseif ($isVoid): ?>
                                <span class="badge bg-secondary">Voided</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php if($lpo['notes']): ?><div class="card mt-3"><div class="card-body small text-muted"><?= e($lpo['notes']) ?></div></div><?php endif; ?>
    </div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
