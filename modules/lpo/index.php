<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_lpo.php';
requireLogin();
canAccess('lpo') || die('Access denied.');
$pageTitle = 'Local Purchase Orders';
$db = getDB();
lpoSchemaEnsure($db);
$lpos = $db->query("SELECT l.*, s.name AS supplier_name, pr.request_number AS linked_qr FROM lpo l JOIN suppliers s ON s.id=l.supplier_id LEFT JOIN parts_requests pr ON pr.id=l.parts_request_id ORDER BY l.created_at DESC")->fetchAll();
include __DIR__ . '/../../includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0">Local Purchase Orders <span class="badge bg-secondary ms-2"><?= count($lpos) ?></span></h5>
    <a href="add.php" class="btn btn-primary btn-sm"><i class="fa fa-plus me-1"></i>Create LPO</a>
</div>
<div class="card">
    <div class="card-body p-0">
        <table class="table table-hover datatable mb-0">
            <thead><tr><th class="ps-3">LPO No.</th><th>Date</th><th>Supplier</th><th>Quote Request</th><th>Expected Del.</th><th>Total</th><th>Paid</th><th>Balance</th><th>Order</th><th>Payment</th><th>Actions</th></tr></thead>
            <tbody>
                <?php foreach ($lpos as $l):
                    $lTot = (float)$l['total'];
                    $lPaid = (float)($l['amount_paid'] ?? 0);
                    $lBal = max(0.0, round($lTot - $lPaid, 2));
                    $lPayStat = (string)($l['payment_status'] ?? lpoPaymentStatusFor($lTot, $lPaid));
                ?>
                <tr>
                    <td class="ps-3"><strong><?= e($l['lpo_number']) ?></strong></td>
                    <td><?= fmtDate($l['date']) ?></td>
                    <td><?= e($l['supplier_name']) ?></td>
                    <td><?= $l['linked_qr'] ? e($l['linked_qr']) : '—' ?></td>
                    <td><?= fmtDate($l['expected_delivery']) ?></td>
                    <td><strong><?= money($lTot) ?></strong></td>
                    <td class="text-success"><?= money($lPaid) ?></td>
                    <td class="<?= $lBal > 0.009 ? 'text-danger fw-semibold' : 'text-muted' ?>"><?= money($lBal) ?></td>
                    <td><?= statusBadge($l['status']) ?></td>
                    <td><?= statusBadge($lPayStat) ?></td>
                    <td>
                        <a href="view.php?id=<?= $l['id'] ?>" class="btn btn-xs btn-outline-primary" title="View LPO"><i class="fa fa-eye"></i></a>
                        <?php if ($lBal > 0.009 && $l['status'] !== 'cancelled' && lpoCanPay()): ?>
                        <a href="view.php?id=<?= $l['id'] ?>#lpoPayments" class="btn btn-xs btn-outline-success" title="Record payment"><i class="fa fa-money-bill-wave"></i></a>
                        <?php endif; ?>
                        <a href="print.php?id=<?= $l['id'] ?>" class="btn btn-xs btn-outline-dark" target="_blank" title="Print / PDF"><i class="fa fa-print"></i></a>
                        <?php if (hasRole('admin')): ?>
                        <a href="delete.php?id=<?= $l['id'] ?>" class="btn btn-xs btn-outline-danger"
                           onclick="return confirm('Delete LPO <?= e($l['lpo_number']) ?>? This cannot be undone.')">
                            <i class="fa fa-trash"></i>
                        </a>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
