<?php
/**
 * Client portal: Documents. Everything with the customer's name on it, in one
 * place: the paperwork on their purchase, the documents kept for their cars,
 * their invoices, quotations and inspection reports.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/includes/portal.php';
requireClientLogin();
$cl  = clientAuth();
$cid = (int)$cl['id'];
$db  = getDB();

// Paperwork on their purchases: filed against them, or against their leads.
$leadDocs = cpRows($db, "SELECT d.id, d.doc_type, d.title, d.file_name, d.file_size, d.created_at, d.context
                           FROM crm_lead_documents d
                          WHERE d.client_id = ? OR d.lead_id IN (SELECT id FROM crm_leads WHERE client_id = ?)
                       ORDER BY d.created_at DESC, d.id DESC", [$cid, $cid]);
$carIds  = cpCarIds($db, $cid);
$carDocs = $carIds ? cpRows($db, "SELECT d.id, d.doc_type, d.title, d.file_name, d.expiry_date, d.created_at, c.make, c.model, c.year
                                    FROM car_documents d JOIN cars c ON c.id = d.car_id
                                   WHERE d.car_id IN (" . cpIn($carIds) . ") ORDER BY d.created_at DESC", $carIds) : [];
$invoices = cpInvoices($db, $cid);
$quotes   = cpQuotations($db, $cid);
$reports  = cpAssessments($db, $cid);
$types    = [];
try { require_once __DIR__ . '/../modules/crm/_documents.php'; $types = leadDocTypes(); } catch (\Throwable $_) {}

$tab = in_array($_GET['tab'] ?? '', ['all', 'purchase', 'cars', 'invoices', 'quotes', 'reports'], true) ? $_GET['tab'] : 'all';
$sections = [
    'purchase' => ['Purchase paperwork', 'fa-file-signature', 'violet', count($leadDocs)],
    'cars'     => ['Car documents', 'fa-car', 'sky', count($carDocs)],
    'invoices' => ['Invoices', 'fa-file-invoice', 'emerald', count($invoices)],
    'quotes'   => ['Quotations', 'fa-file-lines', 'amber', count($quotes)],
    'reports'  => ['Inspection reports', 'fa-clipboard-check', 'teal', count($reports)],
];
$total = array_sum(array_column($sections, 3));
$show  = static fn(string $k): bool => $tab === 'all' || $tab === $k;

$pageTitle = 'Documents';
$pageSub   = $total . ' document' . ($total === 1 ? '' : 's') . ' with your name on them.';
$cpNav     = 'documents';
include __DIR__ . '/includes/header.php';
?>

<nav class="cp-tabs">
    <a href="?tab=all" class="<?= $tab === 'all' ? 'on' : '' ?>"><i class="fa fa-layer-group"></i>All<span class="n"><?= $total ?></span></a>
    <?php foreach ($sections as $k => [$lbl, $ic, $tone, $n]): if (!$n) continue; ?>
    <a href="?tab=<?= $k ?>" class="<?= $tab === $k ? 'on' : '' ?>"><i class="fa <?= $ic ?>"></i><?= e($lbl) ?><span class="n"><?= $n ?></span></a>
    <?php endforeach; ?>
</nav>

<?php if ($total === 0): ?>
<section class="cp-card"><div class="cp-empty t-pink" style="padding:56px 20px"><div class="ic"><i class="fa fa-folder-open"></i></div>
    <h4>No documents yet</h4><p>Invoices, quotations, reports and the paperwork on your purchase will be kept here for you.</p></div></section>
<?php endif; ?>

<div class="cp-grid even">
<?php if ($show('purchase') && $leadDocs): ?>
<section class="cp-card"><div class="cp-card-h t-violet"><span class="ic"><i class="fa fa-file-signature"></i></span><div><h3>Purchase paperwork</h3><p>Agreements, receipts and forms</p></div></div>
    <div class="cp-card-b flush">
    <?php foreach ($leadDocs as $d): ?>
        <a class="cp-row t-violet" href="<?= BASE_URL ?>/client/download.php?t=lead&id=<?= (int)$d['id'] ?>&view=1" target="_blank" rel="noopener">
            <span class="ic"><i class="fa fa-file-pdf"></i></span>
            <div class="b"><b><?= e($d['title'] ?: ($types[$d['doc_type']] ?? ucwords(str_replace('_', ' ', (string)$d['doc_type'])))) ?></b>
                <span><?= e(cpDate($d['created_at'])) ?> · <?= e($d['file_name'] ?: '') ?></span></div>
            <i class="fa fa-download" style="color:#cbd5e1"></i></a>
    <?php endforeach; ?>
    </div></section>
<?php endif; ?>

<?php if ($show('cars') && $carDocs): ?>
<section class="cp-card"><div class="cp-card-h t-sky"><span class="ic"><i class="fa fa-car"></i></span><div><h3>Car documents</h3><p>Kept by us for your cars</p></div></div>
    <div class="cp-card-b flush">
    <?php foreach ($carDocs as $d): ?>
        <a class="cp-row t-sky" href="<?= BASE_URL ?>/client/download.php?t=car&id=<?= (int)$d['id'] ?>&view=1" target="_blank" rel="noopener">
            <span class="ic"><i class="fa fa-file-arrow-down"></i></span>
            <div class="b"><b><?= e($d['title'] ?: ucwords(str_replace('_', ' ', (string)$d['doc_type']))) ?></b>
                <span><?= e(cpCarName($d)) ?> · <?= e(cpDate($d['created_at'])) ?><?= $d['expiry_date'] ? ' · expires ' . e(cpDate($d['expiry_date'])) : '' ?></span></div>
            <i class="fa fa-download" style="color:#cbd5e1"></i></a>
    <?php endforeach; ?>
    </div></section>
<?php endif; ?>

<?php if ($show('invoices') && $invoices): ?>
<section class="cp-card"><div class="cp-card-h t-emerald"><span class="ic"><i class="fa fa-file-invoice"></i></span><div><h3>Invoices</h3><p>Open to view or print</p></div></div>
    <div class="cp-card-b flush">
    <?php foreach ($invoices as $i): ?>
        <a class="cp-row t-emerald" href="<?= BASE_URL ?>/modules/invoices/print.php?id=<?= (int)$i['id'] ?>" target="_blank" rel="noopener">
            <span class="ic"><i class="fa fa-file-invoice"></i></span>
            <div class="b"><b><?= e($i['invoice_number']) ?></b><span><?= e(cpDate($i['date'])) ?><?= cpCarName($i) !== '' ? ' · ' . e(cpCarName($i)) : '' ?></span></div>
            <div class="e"><b><?= e(cpMoney($i['total'])) ?></b></div></a>
    <?php endforeach; ?>
    </div></section>
<?php endif; ?>

<?php if ($show('quotes') && $quotes): ?>
<section class="cp-card"><div class="cp-card-h t-amber"><span class="ic"><i class="fa fa-file-lines"></i></span><div><h3>Quotations</h3></div></div>
    <div class="cp-card-b flush">
    <?php foreach ($quotes as $q): ?>
        <a class="cp-row t-amber" href="<?= BASE_URL ?>/modules/quotations/print.php?id=<?= (int)$q['id'] ?>" target="_blank" rel="noopener">
            <span class="ic"><i class="fa fa-file-lines"></i></span>
            <div class="b"><b><?= e($q['quotation_number']) ?></b><span><?= e(cpDate($q['date'])) ?><?= cpCarName($q) !== '' ? ' · ' . e(cpCarName($q)) : '' ?></span></div>
            <div class="e"><b><?= e(cpMoney($q['total'])) ?></b></div></a>
    <?php endforeach; ?>
    </div></section>
<?php endif; ?>

<?php if ($show('reports') && $reports): ?>
<section class="cp-card"><div class="cp-card-h t-teal"><span class="ic"><i class="fa fa-clipboard-check"></i></span><div><h3>Inspection reports</h3></div></div>
    <div class="cp-card-b flush">
    <?php foreach ($reports as $a): ?>
        <a class="cp-row t-teal" href="<?= BASE_URL ?>/modules/quick_assessments/print.php?id=<?= (int)$a['id'] ?>" target="_blank" rel="noopener">
            <span class="ic"><i class="fa fa-clipboard-check"></i></span>
            <div class="b"><b><?= e($a['assessment_number']) ?></b><span><?= e(cpDate($a['assessment_date'] ?: $a['created_at'])) ?> · <?= e(cpCarName($a) ?: trim((string)($a['car_make'] . ' ' . $a['car_model']))) ?></span></div>
            <i class="fa fa-arrow-up-right-from-square" style="color:#cbd5e1"></i></a>
    <?php endforeach; ?>
    </div></section>
<?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
