<?php
/**
 * Raise purchase orders: one per supplier, from one form.
 *
 * Every line names the supplier it is being ordered from. Lines that do not
 * are ordered from the default supplier chosen on the right. Saving raises one
 * LPO for each supplier the lines name, each with its own number, its own lines
 * and its own totals, in one transaction (see _lpo.php). The panel on the right
 * shows exactly which orders saving will produce before anything is saved.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/workflow.php';
require_once __DIR__ . '/_lpo.php';
requireLogin();
canWrite('lpo') || die('Permission denied.');
$pageTitle = 'Create LPO';
$db = getDB();
$errors = [];

lpoSchemaEnsure($db);

$suppliers     = lpoSuppliers($db);
// supplier_id: a stocked part's usual supplier, offered as that line's supplier.
$inventory     = $db->query("SELECT id, part_number, part_name, unit, unit_price, supplier_id FROM inventory ORDER BY part_name")->fetchAll();

/** A stocked part's usual supplier, if that supplier is still active. */
$usualSupplier = function (?array $inv) use ($suppliers): int {
    $sid = (int)($inv['supplier_id'] ?? 0);
    return isset($suppliers[$sid]) ? $sid : 0;
};

// ── Upstream workflow context (auto-linked, survives POST validation bounces) ─
$fromQrId      = (int)($_POST['parts_request_id'] ?? $_GET['from_qr'] ?? $_GET['parts_request_id'] ?? 0);
$fromQuoteId   = (int)($_POST['quotation_id']     ?? $_GET['quotation_id'] ?? 0);
$preJobId      = (int)($_POST['job_id']           ?? $_GET['job_id'] ?? 0);
$preSupplierId = (int)($_GET['supplier_id'] ?? 0);
if ($preSupplierId && !isset($suppliers[$preSupplierId])) $preSupplierId = 0;

$fromQr      = null;
$fromQuote   = null;
$preItems    = [];
$quoteRetail = [];   // line index => the quoted price, where it is standing in for a cost
$qrSiblings  = [];   // LPOs already raised from this parts request
$qrOrderedQty = [];  // lower-cased part name => quantity already ordered

$loadQuote = function (int $qid) use ($db): ?array {
    if ($qid <= 0) return null;
    try {
        $qq = $db->prepare("SELECT q.*, c.name AS client_name,
                                   car.make, car.model, car.registration_number
                              FROM quotations q
                         LEFT JOIN clients c ON c.id = q.client_id
                         LEFT JOIN cars car  ON car.id = q.car_id
                             WHERE q.id = ?");
        $qq->execute([$qid]);
        return $qq->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) { return null; }
};

$loadQr = function (int $prid) use ($db): ?array {
    if ($prid <= 0) return null;
    try {
        $s = $db->prepare("SELECT * FROM parts_requests WHERE id = ?");
        $s->execute([$prid]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) { return null; }
};

// 1. Direct Quotation link
if ($fromQuoteId) {
    $fromQuote = $loadQuote($fromQuoteId);
    if (!$fromQuote) {
        $fromQuoteId = 0;
    } else {
        if (!$preJobId && !empty($fromQuote['job_id'])) {
            $preJobId = (int)$fromQuote['job_id'];
        }
        if (!$fromQrId && !empty($fromQuote['parts_request_id'])) {
            $fromQrId = (int)$fromQuote['parts_request_id'];
        }
    }
}

// 2. Direct or quotation-linked Quote Request
if ($fromQrId) {
    $fromQr = $loadQr($fromQrId);
    if (!$fromQr) {
        $fromQrId = 0;
    } elseif (!$preJobId && !empty($fromQr['job_id'])) {
        $preJobId = (int)$fromQr['job_id'];
    }
}

// 3. Fill missing Quotation from Quote Request or Job Card
if (!$fromQuoteId && $fromQrId) {
    try {
        $qf = $db->prepare("SELECT id FROM quotations WHERE parts_request_id = ? AND status <> 'rejected' ORDER BY id DESC LIMIT 1");
        $qf->execute([$fromQrId]);
        $foundQ = (int)($qf->fetchColumn() ?: 0);
        if ($foundQ && ($qRow = $loadQuote($foundQ))) {
            $fromQuoteId = $foundQ;
            $fromQuote   = $qRow;
            if (!$preJobId && !empty($fromQuote['job_id'])) $preJobId = (int)$fromQuote['job_id'];
        }
    } catch (\Throwable $e) {}
}
if (!$fromQuoteId && $preJobId) {
    try {
        $qf = $db->prepare("SELECT id FROM quotations WHERE job_id = ? AND status <> 'rejected' ORDER BY id DESC LIMIT 1");
        $qf->execute([$preJobId]);
        $foundQ = (int)($qf->fetchColumn() ?: 0);
        if ($foundQ && ($qRow = $loadQuote($foundQ))) {
            $fromQuoteId = $foundQ;
            $fromQuote   = $qRow;
            if (!$fromQrId && !empty($fromQuote['parts_request_id'])) {
                $fromQrId = (int)$fromQuote['parts_request_id'];
                $fromQr   = $loadQr($fromQrId);
            }
        }
    } catch (\Throwable $e) {}
}

// 4. Fill missing Quote Request from Job Card or unambiguous car match
if (!$fromQrId && $preJobId) {
    try {
        $pf = $db->prepare("SELECT id FROM parts_requests WHERE job_id = ? AND status <> 'rejected' ORDER BY id DESC LIMIT 1");
        $pf->execute([$preJobId]);
        $foundPr = (int)($pf->fetchColumn() ?: 0);
        if ($foundPr && ($prRow = $loadQr($foundPr))) {
            $fromQrId = $foundPr;
            $fromQr   = $prRow;
        }
    } catch (\Throwable $e) {}
}
if (!$fromQrId && $fromQuote && !empty($fromQuote['car_id'])) {
    try {
        $pf = $db->prepare("SELECT id FROM parts_requests WHERE car_id = ? AND status <> 'rejected' ORDER BY id DESC LIMIT 2");
        $pf->execute([(int)$fromQuote['car_id']]);
        $cMatches = $pf->fetchAll(PDO::FETCH_COLUMN);
        if (count($cMatches) === 1 && ($prRow = $loadQr((int)$cMatches[0]))) {
            $fromQrId = (int)$cMatches[0];
            $fromQr   = $prRow;
        }
    } catch (\Throwable $e) {}
}

// 5. Load sibling LPO tracking when a Quote Request is linked
if ($fromQr) {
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
}

// 6. Pre-fill line items on initial GET load
if (!isset($_POST['item_desc'])) {
    $seenKeys = [];
    if ($fromQr) {
        $s = $db->prepare("SELECT * FROM parts_request_items WHERE request_id = ? ORDER BY id");
        $s->execute([$fromQrId]);
        foreach ($s->fetchAll() as $it) {
            $inv = null;
            if (!empty($it['inventory_id'])) {
                $q = $db->prepare("SELECT id, part_name, unit_price, unit, supplier_id FROM inventory WHERE id = ? LIMIT 1");
                $q->execute([(int)$it['inventory_id']]);
                $inv = $q->fetch() ?: null;
            }
            if (!$inv && !empty($it['part_number'])) {
                $q = $db->prepare("SELECT id, part_name, unit_price, unit, supplier_id FROM inventory WHERE part_number = ? LIMIT 1");
                $q->execute([$it['part_number']]);
                $inv = $q->fetch() ?: null;
            }
            if (!$inv) {
                $q = $db->prepare("SELECT id, part_name, unit_price, unit, supplier_id FROM inventory WHERE LOWER(part_name) = LOWER(?) LIMIT 1");
                $q->execute([$it['part_name']]);
                $inv = $q->fetch() ?: null;
            }
            $k = strtolower(trim((string)$it['part_name']));
            if ($k !== '') $seenKeys[$k] = true;
            $already = $k === '' ? 0.0 : (float)($qrOrderedQty[$k] ?? 0);
            $preItems[] = [
                'desc'        => $it['part_name'],
                'inv_id'      => $inv ? $inv['id'] : '',
                'qty'         => $it['quantity_requested'],
                'unit'        => ($inv && !empty($inv['unit'])) ? $inv['unit'] : ($it['unit'] ?: 'piece'),
                'price'       => $inv ? (float)$inv['unit_price'] : 0,
                'supp'        => $usualSupplier($inv),
                'ordered'     => $already,
                'outstanding' => max(0.0, (float)$it['quantity_requested'] - $already),
            ];
        }
    }

    if ($fromQuote) {
        $qi = $db->prepare("SELECT item_type, inventory_id, description, quantity, unit_price
                              FROM quotation_items WHERE quotation_id = ? ORDER BY id");
        $qi->execute([$fromQuoteId]);
        foreach ($qi->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $k = strtolower(trim((string)$it['description']));
            if (!empty($seenKeys[$k])) continue; // already loaded with supplier part detail from $fromQr
            if ($k !== '') $seenKeys[$k] = true;

            $inv = null;
            if (!empty($it['inventory_id'])) {
                $g = $db->prepare("SELECT id, part_name, unit_price, unit, supplier_id FROM inventory WHERE id = ? LIMIT 1");
                $g->execute([(int)$it['inventory_id']]);
                $inv = $g->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            if (!$inv && $it['description'] !== '') {
                $g = $db->prepare("SELECT id, part_name, unit_price, unit, supplier_id FROM inventory WHERE LOWER(part_name) = LOWER(?) LIMIT 1");
                $g->execute([$it['description']]);
                $inv = $g->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            $isPart = ($it['item_type'] ?? 'part') === 'part';
            $idx = count($preItems);
            if (!$inv) $quoteRetail[$idx] = (float)$it['unit_price'];
            $preItems[] = [
                'desc'   => $it['description'],
                'inv_id' => $inv ? $inv['id'] : '',
                'qty'    => $it['quantity'],
                'unit'   => $inv && !empty($inv['unit']) ? $inv['unit'] : ($isPart ? 'piece' : 'service'),
                'price'  => $inv ? (float)$inv['unit_price'] : (float)$it['unit_price'],
                'kind'   => $it['item_type'] ?? 'part',
                'supp'   => $usualSupplier($inv),
            ];
        }
    }

    if (($fromQr || $fromQuote) && empty($preItems)) {
        $preItems[] = ['desc' => '', 'inv_id' => '', 'qty' => 1, 'unit' => 'piece', 'price' => 0, 'supp' => 0];
    }
}

/* A job card can also start an LPO directly: its "New LPO" button has always
   passed ?job_id=, and the order keeps the link to the work it was for. */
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
    $defaultSupp = (int)($_POST['supplier_id'] ?? 0);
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
    $date     = wfValidDate($_POST['date'] ?? '') ?? date('Y-m-d');
    $expDel   = wfValidDate($_POST['expected_delivery'] ?? '');
    $taxRate  = max(0.0, min(100.0, (float)($_POST['tax_rate'] ?? 16)));

    $itemDescs  = $_POST['item_desc'] ?? [];
    $itemInvIds = $_POST['item_inv_id'] ?? [];
    $itemSupps  = $_POST['item_supplier'] ?? [];
    $itemQtys   = $_POST['item_qty'] ?? [];
    $itemUnits  = $_POST['item_unit'] ?? [];
    $itemPrices = $_POST['item_price'] ?? [];

    /* Sort the lines into one order per supplier, in the order the suppliers
       first appear, so the numbers run down the page the way the lines do. */
    $groups = []; $noSupplier = []; $unknown = []; $leftOut = 0;
    foreach ($itemDescs as $i => $desc) {
        $desc = trim((string)$desc);
        if ($desc === '') continue;
        $qty = (float)($itemQtys[$i] ?? 0);
        // A described line with no quantity is not ordered this time. That is
        // how a line another order already covered is left off this one.
        if ($qty <= 0) { $leftOut++; continue; }
        $sid = (int)($itemSupps[$i] ?? 0) ?: $defaultSupp;
        if (!$sid)                      { $noSupplier[] = $desc; continue; }
        if (!isset($suppliers[$sid]))   { $unknown[] = $desc;    continue; }
        $groups[$sid][] = [
            'desc'   => $desc,
            'inv_id' => (int)($itemInvIds[$i] ?? 0) ?: null,
            'qty'    => $qty,
            'unit'   => trim((string)($itemUnits[$i] ?? '')),
            'price'  => max(0.0, (float)($itemPrices[$i] ?? 0)),
        ];
    }

    if ($noSupplier) {
        $errors[] = (count($noSupplier) === 1 ? 'One line has' : count($noSupplier) . ' lines have')
                  . ' no supplier (' . implode(', ', array_slice($noSupplier, 0, 3)) . (count($noSupplier) > 3 ? ', …' : '')
                  . '). Choose a supplier on each line, or a default supplier for the lines left on Default.';
    }
    if ($unknown) {
        $errors[] = 'A supplier chosen for ' . implode(', ', array_slice($unknown, 0, 3))
                  . ' is no longer active. Choose another.';
    }
    if (!$groups && !$noSupplier && !$unknown) {
        $errors[] = $leftOut ? 'Every line has a blank quantity, so there is nothing to order. Give at least one line a quantity.'
                             : 'Add at least one item.';
    }

    if (empty($errors)) {
        try {
            $res = lpoCreateBatch($db, [
                'date'              => $date,
                'expected_delivery' => $expDel,
                'tax_rate'          => $taxRate,
                'delivery_address'  => trim($_POST['delivery_address'] ?? ''),
                'notes'             => trim($_POST['notes'] ?? ''),
                'approved_by'       => trim($_POST['approved_by'] ?? ''),
                'parts_request_id'  => $prId,
                'quotation_id'      => $quoteId,
                'job_id'            => $jobId,
            ], $groups);

            $made = $res['lpos'];
            if (count($made) === 1) {
                setFlash('success', 'LPO ' . $made[0]['number'] . ' created for '
                    . $suppliers[$made[0]['supplier_id']]['name'] . '.'
                    . ($leftOut ? ' ' . $leftOut . ' line' . ($leftOut === 1 ? '' : 's') . ' with no quantity left off.' : ''));
                redirect(BASE_URL . '/modules/lpo/view.php?id=' . $made[0]['id']);
            }
            setFlash('success', count($made) . ' LPOs created, one for each supplier: '
                . implode(', ', array_map(fn($m) => $m['number'], $made)) . '.');
            redirect(BASE_URL . '/modules/lpo/batch.php?ref=' . urlencode((string)$res['batch']));
        } catch (\Throwable $e) {
            error_log('lpo add: ' . $e->getMessage());
            $errors[] = 'The orders could not be saved, and none were raised. ' . $e->getMessage();
        }
    }
}
$vatRate = getSetting('vat_rate','16');

$extraJs = <<<'JS'
<script>
(function () {
    'use strict';
    var body   = document.querySelector('.lpo-lines');
    var tpl    = document.getElementById('lpoLineTpl');
    var defSel = document.getElementById('lpoDefaultSupplier');
    var taxIn  = document.getElementById('tax_rate');
    var plan   = document.getElementById('lpoPlan');
    var submit = document.getElementById('lpoSubmit');
    if (!body || !plan) return;

    function money(n) { return n.toLocaleString('en-KE', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }
    function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
    function supplierName(id) {
        var o = defSel.querySelector('option[value="' + id + '"]');
        return o ? o.textContent.trim() : 'Supplier';
    }

    /* What saving will produce: one order per supplier the lines name. Worked
       out the same way the server works it out, so the panel never promises an
       order that the save will not raise. */
    function render() {
        var groups = {}, order = [], noSupp = 0, leftOut = 0, grand = 0;
        var tax = parseFloat(taxIn.value) || 0;
        body.querySelectorAll('.line-item-row').forEach(function (row) {
            var desc = row.querySelector('.item-desc').value.trim();
            var qty  = parseFloat(row.querySelector('.item-qty').value) || 0;
            var pr   = parseFloat(row.querySelector('.item-price').value) || 0;
            var sel  = row.querySelector('.line-supplier');
            var sid  = sel.value || defSel.value;
            var lt   = row.querySelector('.item-total');
            if (lt) lt.textContent = money(qty * pr);
            row.classList.toggle('lpo-row-missing', !!desc && qty > 0 && !sid);
            sel.classList.toggle('is-default', !sel.value);
            if (!desc) return;
            if (qty <= 0) { leftOut++; return; }
            if (!sid) { noSupp++; return; }
            if (!groups[sid]) { groups[sid] = {lines: 0, sub: 0}; order.push(sid); }
            groups[sid].lines++;
            groups[sid].sub += Math.round(qty * pr * 100) / 100;
        });

        var html = '';
        order.forEach(function (sid, i) {
            var g = groups[sid], t = Math.round(g.sub * tax) / 100, tot = g.sub + t;
            grand += tot;
            html += '<div class="lpo-plan-row">'
                  +   '<span class="lpo-plan-n">' + (i + 1) + '</span>'
                  +   '<div class="lpo-plan-who"><strong>' + esc(supplierName(sid)) + '</strong>'
                  +     '<span>' + g.lines + ' line' + (g.lines === 1 ? '' : 's') + ' · VAT ' + money(t) + '</span></div>'
                  +   '<div class="lpo-plan-amt">KES ' + money(tot) + '</div>'
                  + '</div>';
        });
        if (!order.length) {
            html = '<div class="lpo-plan-empty">Lines with a supplier and a quantity will appear here, one order per supplier.</div>';
        }
        if (noSupp) {
            html += '<div class="lpo-plan-warn"><i class="fa fa-triangle-exclamation me-1"></i>'
                  + noSupp + ' line' + (noSupp === 1 ? ' has' : 's have') + ' no supplier. Choose one on the line, or set a default supplier.</div>';
        }
        if (leftOut) {
            html += '<div class="lpo-plan-note"><i class="fa fa-circle-minus me-1"></i>'
                  + leftOut + ' line' + (leftOut === 1 ? '' : 's') + ' with no quantity will be left off.</div>';
        }
        plan.innerHTML = html;
        document.getElementById('lpoGrand').textContent = money(grand);
        var n = order.length;
        submit.querySelector('span').textContent = n > 1 ? 'Generate ' + n + ' LPOs' : 'Generate LPO';
        document.getElementById('lpoPlanCount').textContent = n ? n + ' order' + (n === 1 ? '' : 's') : '';
    }

    // A new line is built from a clean template, not copied from the first
    // line, so it does not inherit that line's warnings or its search widget.
    document.querySelector('.lpo-add-line').addEventListener('click', function () {
        var row = tpl.content.firstElementChild.cloneNode(true);
        body.appendChild(row);
        if (window.jQuery && jQuery.fn.select2) {
            jQuery(row).find('.select2').select2({ theme: 'bootstrap-5', width: '100%' });
        }
        row.querySelector('.item-desc').focus();
        render();
    });

    // Choosing a stocked part offers its usual supplier, where the line has none.
    if (window.jQuery) {
        jQuery(document).on('change', '.lpo-lines .inventory-select', function () {
            var row = this.closest('.line-item-row');
            var opt = this.options[this.selectedIndex];
            var sup = opt ? opt.getAttribute('data-supplier') : '';
            var sel = row.querySelector('.line-supplier');
            if (sup && !sel.value && sel.querySelector('option[value="' + sup + '"]')) sel.value = sup;
            setTimeout(render, 0);
        });
        jQuery(document).on('click', '.lpo-lines .remove-line-item', function () { setTimeout(render, 0); });
    }

    // "Use for every line": puts the default supplier on each line explicitly.
    var allBtn = document.getElementById('lpoApplyAll');
    if (allBtn) allBtn.addEventListener('click', function () {
        if (!defSel.value) { defSel.focus(); return; }
        body.querySelectorAll('.line-supplier').forEach(function (s) { s.value = defSel.value; });
        render();
    });

    body.addEventListener('input', render);
    body.addEventListener('change', render);
    defSel.addEventListener('change', render);
    if (window.jQuery) jQuery(defSel).on('change select2:select', render);
    taxIn.addEventListener('input', render);
    render();
}());
</script>
JS;

include __DIR__ . '/../../includes/header.php';

/** One line of the order table. */
function lpoLineRow(array $suppliers, array $inventory, array $v, array $notes = []): void
{
    ?>
    <tr class="line-item-row<?= !empty($v['warn']) ? ' table-warning' : '' ?>">
        <td>
            <input type="text" name="item_desc[]" class="form-control form-control-sm item-desc" value="<?= e($v['desc'] ?? '') ?>" placeholder="Item description…" required>
            <?php foreach ($notes as [$cls, $icon, $text]): ?>
            <div class="form-text <?= $cls ?>" style="font-size:11px"><i class="fa <?= $icon ?> me-1"></i><?= $text ?></div>
            <?php endforeach; ?>
        </td>
        <td>
            <select name="item_inv_id[]" class="form-select form-select-sm select2 inventory-select" style="min-width:150px">
                <option value="">Not in stock</option>
                <?php foreach ($inventory as $inv): ?>
                <option value="<?= (int)$inv['id'] ?>" data-price="<?= e($inv['unit_price']) ?>" data-desc="<?= e($inv['part_name']) ?>"
                        data-supplier="<?= (int)($inv['supplier_id'] ?? 0) ?: '' ?>"
                        <?= (string)($v['inv_id'] ?? '') === (string)$inv['id'] ? 'selected' : '' ?>>
                    <?= e(($inv['part_number'] ? $inv['part_number'] . ' — ' : '') . $inv['part_name']) ?>
                </option>
                <?php endforeach; ?>
            </select>
        </td>
        <td>
            <select name="item_supplier[]" class="form-select form-select-sm line-supplier" style="min-width:150px" aria-label="Supplier for this line">
                <option value="">Default supplier</option>
                <?php foreach ($suppliers as $sid => $s): ?>
                <option value="<?= (int)$sid ?>" <?= (int)($v['supp'] ?? 0) === (int)$sid ? 'selected' : '' ?>><?= e($s['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </td>
        <td><input type="number" name="item_qty[]" class="form-control form-control-sm item-qty" style="width:72px" value="<?= e($v['qty'] ?? '') ?>" min="0" step="0.01"></td>
        <td><input type="text" name="item_unit[]" class="form-control form-control-sm" style="width:72px" value="<?= e($v['unit'] ?? 'piece') ?>"></td>
        <td><input type="number" name="item_price[]" class="form-control form-control-sm item-price" style="width:96px" value="<?= e($v['price'] ?? '') ?>" min="0" step="0.01"></td>
        <td class="text-end"><strong class="item-total">0.00</strong></td>
        <td><button type="button" class="btn btn-xs btn-outline-danger remove-line-item" aria-label="Remove line"><i class="fa fa-times"></i></button></td>
    </tr>
    <?php
}
?>
<?php
/* Step 7 of the workshop's nine. */
wfRail(wfStepOf('lpo'), wfContext([
    'parts_request_id' => $fromQrId,
    'quotation_id'     => $fromQuoteId,
    'job_id'           => $preJobId,
    'car_id'           => (int)($preJob['car_id'] ?? 0),
    'supplier_id'      => $preSupplierId,
]), null, [], false);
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
            Create Local Purchase Orders
        </h5>
        <div class="text-muted small mt-1">Give each line its supplier. Saving raises one LPO per supplier, each with its own number.</div>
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
<div class="d-flex gap-3 align-items-start p-3 mb-3 rounded-3" style="background:#fffbeb;border:1px solid #fde68a">
    <span style="width:32px;height:32px;background:#d97706;color:#fff;border-radius:7px;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:1px">
        <i class="fa fa-bolt" style="font-size:13px"></i>
    </span>
    <div class="flex-fill">
        <div class="fw-semibold mb-1" style="color:#92400e">
            Ordering the parts on quote request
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
            &nbsp;·&nbsp; <?= count($preItems) ?> item<?= count($preItems) !== 1 ? 's' : '' ?> brought across
        </div>
    </div>
</div>
<?php endif; ?>

<form method="POST" id="lpoForm">
<?php /* Keeps the job, quotation and quote request this order was raised for
         across a failed submit: auto-linked from the workflow process so the
         user never has to manually select them. */ ?>
<input type="hidden" name="job_id" value="<?= (int)$preJobId ?>">
<input type="hidden" name="quotation_id" value="<?= (int)$fromQuoteId ?>">
<input type="hidden" name="parts_request_id" value="<?= (int)$fromQrId ?>">
<?php if ($fromQuote): ?>
<div class="d-flex gap-3 align-items-start p-3 mb-3 rounded-3" style="background:#eef2ff;border:1px solid #c7d2fe">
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
                priced at what the client was quoted, not at what a supplier charges:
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
<?php /* What this request has already been ordered against, so a further
          order is raised knowing what the earlier ones took. */ ?>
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

<?php if (!$suppliers): ?>
<div class="alert alert-warning">
    <i class="fa fa-triangle-exclamation me-1"></i>
    There are no active suppliers yet. <?php if (canWrite('suppliers')): ?><a href="<?= BASE_URL ?>/modules/suppliers/add.php">Add a supplier</a> first.<?php else: ?>Ask an administrator to add one.<?php endif; ?>
</div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
        <span class="fw-semibold"><i class="fa fa-list me-2"></i>Items to order</span>
        <?php /* The default supplier sits directly above the Supplier column it
                 fills in: it is a property of the lines, not of the paperwork. */ ?>
        <div class="lpo-default d-flex align-items-center gap-2 flex-wrap">
            <label class="form-label mb-0 small text-muted" for="lpoDefaultSupplier">Default supplier</label>
            <div style="min-width:230px">
                <select name="supplier_id" id="lpoDefaultSupplier" class="form-select form-select-sm select2">
                    <option value="">None: every line names its own</option>
                    <?php foreach ($suppliers as $sid => $s): ?>
                    <option value="<?= (int)$sid ?>" <?= (int)($_POST['supplier_id'] ?? $preSupplierId) === (int)$sid ? 'selected' : '' ?>><?= e($s['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="lpoApplyAll" title="Put the default supplier on every line">Use for every line</button>
        </div>
    </div>
    <div class="card-body line-items-wrapper">
        <div class="table-responsive">
            <table class="table table-sm mb-2 align-middle lpo-table">
                <thead><tr>
                    <th class="lpo-c-desc">Description</th><th class="lpo-c-part">Part (stock)</th><th class="lpo-c-supp">Supplier</th>
                    <th>Qty</th><th>Unit</th><th>Unit price</th><th class="text-end">Total</th><th></th>
                </tr></thead>
                <tbody class="line-items-body lpo-lines">
                <?php
                if (isset($_POST['item_desc'])) {
                    // A failed save: every line comes back exactly as it was sent.
                    foreach (array_keys($_POST['item_desc']) as $i) {
                        lpoLineRow($suppliers, $inventory, [
                            'desc'   => $_POST['item_desc'][$i] ?? '',
                            'inv_id' => $_POST['item_inv_id'][$i] ?? '',
                            'supp'   => (int)($_POST['item_supplier'][$i] ?? 0),
                            'qty'    => $_POST['item_qty'][$i] ?? '',
                            'unit'   => $_POST['item_unit'][$i] ?? 'piece',
                            'price'  => $_POST['item_price'][$i] ?? '',
                        ]);
                    }
                } elseif ($usePreFill) {
                    foreach ($preItems as $pre) {
                        $pOrd   = (float)($pre['ordered'] ?? 0);
                        $pAsked = (float)($pre['qty'] ?? 0);
                        /* Opens at what this request still has outstanding, so a
                           further order does not arrive pre-filled with parts an
                           earlier order is already bringing.

                           A line another order has taken in full opens EMPTY, not
                           at its original quantity: filling it back in would make
                           double-ordering the default and the warning beside it a
                           formality. Blank means it is left off this order unless
                           somebody types a figure, which is the deliberate act
                           re-ordering should be. */
                        if (isset($pre['outstanding'])) {
                            $pQty = $pre['outstanding'] > 0 ? $pre['outstanding'] : '';
                        } else {
                            $pQty = $pre['qty'] ?? 1;
                        }
                        $notes = [];
                        $pKind = $pre['kind'] ?? 'part';
                        if ($pKind !== 'part') {
                            /* A quotation's labour and service lines come across with
                               everything else, but they are not things a parts supplier
                               sells. Saying so beside the line is the difference between
                               an order somebody tidied and an order somebody sent. */
                            $notes[] = ['', 'fa-circle-info', 'Quoted as ' . e($pKind) . ', not a part: remove it unless a supplier is doing this work'];
                        }
                        if ($pOrd > 0) {
                            $notes[] = ['text-warning-emphasis', 'fa-triangle-exclamation',
                                e(rtrim(rtrim(number_format($pOrd, 2, '.', ''), '0'), '.')) . ' of '
                                . e(rtrim(rtrim(number_format($pAsked, 2, '.', ''), '0'), '.'))
                                . ' already on another order for this request'
                                . ($pOrd >= $pAsked && $pAsked > 0 ? '. Nothing outstanding, so it is left off unless you enter a quantity.' : '')];
                        }
                        lpoLineRow($suppliers, $inventory, [
                            'desc' => $pre['desc'], 'inv_id' => $pre['inv_id'], 'supp' => $pre['supp'] ?? 0,
                            'qty' => $pQty, 'unit' => $pre['unit'], 'price' => $pre['price'], 'warn' => $pOrd > 0,
                        ], $notes);
                    }
                } else {
                    lpoLineRow($suppliers, $inventory, ['qty' => 1, 'unit' => 'piece']);
                }
                ?>
                </tbody>
            </table>
        </div>
        <template id="lpoLineTpl"><?php lpoLineRow($suppliers, $inventory, ['qty' => 1, 'unit' => 'piece']); ?></template>
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <button type="button" class="btn btn-sm btn-outline-primary lpo-add-line"><i class="fa fa-plus me-1"></i>Add item</button>
            <span class="text-muted small">Lines on <em>Default supplier</em> go to the default supplier above. A line with no quantity is left off.</span>
        </div>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card h-100"><div class="card-header fw-semibold">Order details</div><div class="card-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label">Linked quote request</label>
                    <?php
                    $linkedParty = '';
                    $linkedVeh   = '';
                    if ($fromQuote) {
                        $linkedParty = (string)($fromQuote['client_name'] ?: ($fromQuote['customer_name'] ?? ''));
                        $linkedVeh   = trim(
                            trim(($fromQuote['make'] ?? '') . ' ' . ($fromQuote['model'] ?? ''))
                            . (!empty($fromQuote['registration_number']) ? ' · ' . strtoupper($fromQuote['registration_number']) : '')
                        );
                    } elseif ($fromQr) {
                        $linkedParty = (string)($fromQr['client_name'] ?? '');
                        $linkedVeh   = trim(
                            trim(($fromQr['car_make'] ?? '') . ' ' . ($fromQr['car_model'] ?? ''))
                            . (!empty($fromQr['car_registration']) ? ' · ' . strtoupper($fromQr['car_registration']) : '')
                        );
                    }
                    ?>
                    <div class="form-control d-flex align-items-center gap-2 flex-wrap"
                         style="background:var(--surface-alt,#f8fafc);cursor:default;min-height:38px"
                         aria-readonly="true">
                        <?php if ($fromQuote || $fromQr): ?>
                            <?php if ($fromQuote): ?>
                            <span class="fw-semibold text-primary">
                                <i class="fa fa-file-invoice me-1"></i><?= e($fromQuote['quotation_number']) ?>
                            </span>
                            <?php endif; ?>
                            <?php if ($fromQuote && $fromQr): ?>
                            <span class="text-muted">·</span>
                            <?php endif; ?>
                            <?php if ($fromQr): ?>
                            <span class="fw-semibold" style="color:#d97706">
                                <i class="fa fa-bolt me-1"></i><?= e($fromQr['request_number']) ?>
                            </span>
                            <?php endif; ?>
                            <?php if ($linkedParty || $linkedVeh): ?>
                            <span class="text-muted small text-truncate">
                                — <?= e(implode(' · ', array_filter([$linkedParty, $linkedVeh]))) ?>
                            </span>
                            <?php endif; ?>
                            <i class="fa fa-lock text-muted small ms-auto" title="Automatically filled from the workflow process"></i>
                        <?php elseif ($preJob): ?>
                            <span class="fw-semibold"><?= e($preJob['job_number']) ?></span>
                            <span class="text-muted small">(no quotation yet)</span>
                            <i class="fa fa-lock text-muted small ms-auto" title="Automatically filled from job card"></i>
                        <?php else: ?>
                            <span class="text-muted">Direct order (no linked quotation)</span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="col-md-6"><label class="form-label">Approved by</label><input type="text" name="approved_by" class="form-control" value="<?= e($_POST['approved_by']??'') ?>"></div>
                <div class="col-md-6"><label class="form-label">LPO date</label><input type="date" name="date" class="form-control" value="<?= e($_POST['date']??date('Y-m-d')) ?>"></div>
                <div class="col-md-6"><label class="form-label">Expected delivery</label><input type="date" name="expected_delivery" class="form-control" value="<?= e($_POST['expected_delivery']??'') ?>"></div>
                <div class="col-md-6"><label class="form-label">Delivery address</label><textarea name="delivery_address" class="form-control" rows="2" placeholder="Nairobi Workshop, …"><?= e($_POST['delivery_address'] ?? '') ?></textarea></div>
                <div class="col-md-6"><label class="form-label">Notes / special instructions</label><textarea name="notes" class="form-control" rows="2"><?= e($_POST['notes'] ?? ($fromQr['notes'] ?? '')) ?></textarea></div>
                <div class="col-12"><div class="form-text m-0"><i class="fa fa-circle-info me-1"></i>These details are the same on every order raised here.</div></div>
            </div>
        </div></div>
    </div>

    <div class="col-lg-5">
        <div class="card h-100 lpo-plan-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span class="fw-semibold"><i class="fa fa-layer-group me-2"></i>Orders to be generated</span>
                <span class="badge bg-primary bg-opacity-10 text-primary" id="lpoPlanCount"></span>
            </div>
            <div class="card-body d-flex flex-column">
                <div id="lpoPlan" class="lpo-plan" aria-live="polite"></div>
                <div class="mt-auto">
                    <div class="d-flex justify-content-between align-items-center mt-3 pt-2 border-top">
                        <label class="form-label mb-0 text-muted small" for="tax_rate">VAT on each order</label>
                        <div class="input-group input-group-sm" style="max-width:104px">
                            <input type="number" id="tax_rate" name="tax_rate" class="form-control form-control-sm" value="<?= e($_POST['tax_rate']??$vatRate) ?>" min="0" max="100" step="0.01">
                            <span class="input-group-text">%</span>
                        </div>
                    </div>
                    <div class="d-flex justify-content-between align-items-baseline mt-2">
                        <span class="fw-semibold">Total, all orders</span>
                        <span class="fw-bold fs-6">KES <span id="lpoGrand">0.00</span></span>
                    </div>
                    <button type="submit" id="lpoSubmit" class="btn btn-warning w-100 mt-3 text-dark fw-semibold" <?= $suppliers ? '' : 'disabled' ?>>
                        <i class="fa fa-file-contract me-1"></i><span>Generate LPO</span>
                    </button>
                    <div class="form-text text-center mt-2">Each supplier gets its own order and its own number.</div>
                </div>
            </div>
        </div>
    </div>
</div>
</form>
<style>
.lpo-table th { white-space: nowrap; }
.lpo-table .lpo-c-desc { min-width: 260px; }
.lpo-table .lpo-c-part { min-width: 200px; }
.lpo-table .lpo-c-supp { min-width: 180px; }
.lpo-table td { vertical-align: top; }
.lpo-table .item-total { display: inline-block; padding-top: 6px; }
.lpo-table .line-supplier.is-default { color: var(--text-muted, #64748b); }
.lpo-row-missing .line-supplier { border-color: #dc2626; box-shadow: 0 0 0 2px rgba(220, 38, 38, .12); }
.lpo-plan { display: flex; flex-direction: column; gap: 8px; }
.lpo-plan-row { display: flex; align-items: center; gap: 10px; padding: 9px 11px; border-radius: 9px;
                background: var(--surface-alt, #f8fafc); border: 1px solid var(--border, #e2e8f0); }
.lpo-plan-n { width: 22px; height: 22px; border-radius: 50%; flex: 0 0 22px; font-size: 11px; font-weight: 700;
              display: flex; align-items: center; justify-content: center; background: #d97706; color: #fff; }
.lpo-plan-who { min-width: 0; flex: 1; display: flex; flex-direction: column; line-height: 1.3; }
.lpo-plan-who strong { font-size: 13px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.lpo-plan-who span { font-size: 11.5px; color: var(--text-muted, #64748b); }
.lpo-plan-amt { font-size: 13px; font-weight: 700; white-space: nowrap; font-variant-numeric: tabular-nums; }
.lpo-plan-empty, .lpo-plan-note { font-size: 12px; color: var(--text-muted, #64748b); }
.lpo-plan-warn { font-size: 12px; color: #b42318; font-weight: 600; }
</style>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
