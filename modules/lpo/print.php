<?php
/**
 * An LPO ready to print or save as PDF; or, with ?batch=, every order raised
 * together in one go, one supplier per page, so a set can be printed and
 * signed in one sitting rather than opened and printed one tab at a time.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_lpo.php';
requireLogin();
canAccess('lpo') || die('Access denied.');
$db=getDB();
$id=(int)($_GET['id']??0);
$batch=preg_replace('/[^A-Za-z0-9]/','',(string)($_GET['batch']??''));
$sheets=[];
if($batch!==''){
    $sheets=lpoBatch($db,$batch);
}elseif($id){
    $stmt=$db->prepare("SELECT l.*,s.name AS supplier_name,s.contact_person,s.phone AS supplier_phone,s.email AS supplier_email,s.address AS supplier_address,s.pin_number AS supplier_pin FROM lpo l JOIN suppliers s ON s.id=l.supplier_id WHERE l.id=?");
    $stmt->execute([$id]); if($row=$stmt->fetch()) $sheets=[$row];
}
if(!$sheets) die('Not found');
$itemQ=$db->prepare("SELECT * FROM lpo_items WHERE lpo_id=? ORDER BY id");
$company=['name'=>getSetting('company_name','Mascardi Showroom'),'address'=>getSetting('company_address','Nairobi, Kenya'),'phone'=>getSetting('company_phone',''),'email'=>getSetting('company_email',''),'pin'=>getSetting('company_pin','')];
$backUrl=$batch!==''?'batch.php?ref='.urlencode($batch):'view.php?id='.(int)$sheets[0]['id'];
$docTitle=count($sheets)>1?count($sheets).' LPOs: '.implode(', ',array_column($sheets,'lpo_number')):'LPO '.$sheets[0]['lpo_number'];
?><!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><title><?= e($docTitle) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="<?= BASE_URL ?>/assets/css/style.css" rel="stylesheet">
<style>body{background:#f1f5f9;font-size:13px}.print-wrapper{max-width:800px;margin:30px auto;background:#fff;padding:40px;box-shadow:0 2px 8px rgba(0,0,0,.1);border-radius:8px}@media print{body{background:#fff}.no-print{display:none!important}.print-wrapper{box-shadow:none;margin:0;padding:20px}.print-wrapper+.print-wrapper{break-before:page;page-break-before:always}}</style>
</head><body>
<div class="no-print text-center py-3"><button onclick="window.print()" class="btn btn-primary"><i class="fa fa-print me-1"></i>Print / Save as PDF</button><a href="<?= e($backUrl) ?>" class="btn btn-outline-secondary ms-2">Back</a><?php if(count($sheets)>1): ?><div class="small text-muted mt-2"><?= count($sheets) ?> orders, one per page</div><?php endif; ?></div>
<?php foreach($sheets as $lpo): $itemQ->execute([(int)$lpo['id']]); $items=$itemQ->fetchAll(); ?>
<div class="print-wrapper">
    <div class="row mb-4">
        <div class="col-6">
            <?php $__logo = getSetting('company_logo',''); ?>
            <?php if ($__logo && file_exists(BASE_PATH.'/assets/images/'.$__logo)): ?>
            <img src="<?= BASE_URL ?>/assets/images/<?= e($__logo) ?>" alt="<?= e($company['name']) ?>" style="height:52px;max-width:180px;object-fit:contain;margin-bottom:6px;display:block">
            <?php else: ?>
            <div style="font-size:22px;font-weight:800;color:#0f172a;margin-bottom:4px"><?= e($company['name']) ?></div>
            <?php endif; ?>
            <div class="text-muted small"><?= e($company['address']) ?></div>
            <?php if($company['phone']): ?><div class="small">Tel: <?= e($company['phone']) ?></div><?php endif; ?>
            <?php if($company['email']): ?><div class="small">Email: <?= e($company['email']) ?></div><?php endif; ?>
            <?php if($company['pin']): ?><div class="small">KRA PIN: <?= e($company['pin']) ?></div><?php endif; ?>
        </div>
        <div class="col-6 text-end">
            <div style="font-size:26px;font-weight:700;color:#d97706">LOCAL PURCHASE ORDER</div>
            <div class="fw-bold"><?= e($lpo['lpo_number']) ?></div>
            <div class="text-muted small">Date: <?= fmtDate($lpo['date']) ?></div>
            <?php if($lpo['expected_delivery']): ?><div class="text-muted small">Expected Delivery: <?= fmtDate($lpo['expected_delivery']) ?></div><?php endif; ?>
            <div class="mt-1"><?= statusBadge($lpo['status']) ?></div>
        </div>
    </div>
    <hr>
    <div class="row mb-4">
        <div class="col-6">
            <div class="text-muted small fw-bold text-uppercase mb-1">To (Supplier)</div>
            <div class="fw-semibold"><?= e($lpo['supplier_name']) ?></div>
            <?php if($lpo['contact_person']): ?><div class="small">Attn: <?= e($lpo['contact_person']) ?></div><?php endif; ?>
            <?php if($lpo['supplier_phone']): ?><div class="small"><?= e($lpo['supplier_phone']) ?></div><?php endif; ?>
            <?php if($lpo['supplier_email']): ?><div class="small"><?= e($lpo['supplier_email']) ?></div><?php endif; ?>
            <?php if($lpo['supplier_pin']): ?><div class="small">PIN: <?= e($lpo['supplier_pin']) ?></div><?php endif; ?>
        </div>
        <div class="col-6">
            <div class="text-muted small fw-bold text-uppercase mb-1">Deliver To</div>
            <div class="small"><?= e($lpo['delivery_address'] ?: $company['address']) ?></div>
            <?php if($lpo['approved_by']): ?><div class="mt-2 small"><strong>Approved By:</strong> <?= e($lpo['approved_by']) ?></div><?php endif; ?>
        </div>
    </div>
    <table class="table table-bordered mb-0" style="font-size:12px">
        <thead style="background:#d97706;color:#fff">
            <tr><th class="ps-2">#</th><th>Description</th><th class="text-center">Qty</th><th>Unit</th><th class="text-end">Unit Price (KES)</th><th class="text-end">Total (KES)</th></tr>
        </thead>
        <tbody>
            <?php foreach($items as $i=>$item): ?>
            <tr>
                <td class="ps-2"><?= $i+1 ?></td>
                <td><?= e($item['description']) ?></td>
                <td class="text-center"><?= $item['quantity'] ?></td>
                <td><?= e($item['unit']) ?></td>
                <td class="text-end"><?= number_format($item['unit_price'],2) ?></td>
                <td class="text-end fw-semibold"><?= number_format($item['total'],2) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <div class="row mt-3">
        <div class="col-7">
            <?php if($lpo['notes']): ?><div class="small text-muted mb-3"><strong>Notes:</strong><br><?= e($lpo['notes']) ?></div><?php endif; ?>
            <div class="mt-3">
                <h6 class="fw-bold mb-1" style="font-size:11px;text-decoration:underline">TERMS & CONDITIONS:</h6>
                <ol class="text-muted ps-3 mb-0" style="font-size:10.5px;line-height:1.4">
                    <li>Goods/services must meet requirements specifications and quantities.</li>
                    <li>Price are final unless changed in writing.</li>
                </ol>
            </div>
        </div>
        <div class="col-5">
            <table class="table table-sm mb-0" style="font-size:12px">
                <tr><td class="text-muted border-0">Subtotal</td><td class="text-end border-0">KES <?= number_format($lpo['subtotal'],2) ?></td></tr>
                <tr><td class="text-muted border-0">VAT (<?= $lpo['tax_rate'] ?>%)</td><td class="text-end border-0">KES <?= number_format($lpo['tax_amount'],2) ?></td></tr>
                <tr style="background:#d97706;color:#fff"><td class="border-0"><strong>TOTAL</strong></td><td class="text-end border-0"><strong>KES <?= number_format($lpo['total'],2) ?></strong></td></tr>
            </table>
        </div>
    </div>

    <div class="mt-5 pt-4">
        <div class="row g-4" style="font-size:11px;color:#334155">
            <div class="col-6">
                <div class="p-3 border rounded-3 bg-light bg-opacity-10">
                    <div class="mb-4"><strong>Prepared by:</strong></div>
                    <div style="border-top:1px dashed #cbd5e1;margin-top:20px;padding-top:5px" class="text-muted">Signature & Date</div>
                </div>
            </div>
            <div class="col-6">
                <div class="p-3 border rounded-3 bg-light bg-opacity-10">
                    <div class="mb-4"><strong>Approved by:</strong></div>
                    <div style="border-top:1px dashed #cbd5e1;margin-top:20px;padding-top:5px" class="text-muted">Signature & Date</div>
                </div>
            </div>
        </div>
    </div>

    <div class="text-center mt-5 text-muted border-top pt-3" style="font-size:10px">
        <?= e($company['name']) ?> &bull; <?= e($company['phone']) ?> &bull; <?= e($company['email']) ?>
    </div>
</div>
<?php endforeach; ?>
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
</body></html>
