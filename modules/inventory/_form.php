<?php
/**
 * The part form, for adding a part (add.php) and changing one (edit.php).
 *
 * Expects: $mode ('add' or 'edit'), $f (the values to show), $error,
 * $suppliers, $sugg (piSuggestions), $added (parts saved so far in this run
 * of "Save & add another"), and for edit $item and $moves.
 *
 * Five short sections down the left, in the order somebody holding the box
 * reads it: what it is, what it fits, how many, what it costs, who sells it.
 * On the right, the part as the list will show it, drawn as it is typed, and
 * the buttons, which stay in view however long the form gets.
 */
$isAdd   = $mode === 'add';
$val     = static fn(string $k, $d = '') => (string)($f[$k] ?? $d);
$cats    = piCategories();
$curCat  = $val('category');
if ($curCat !== '' && !isset($cats[$curCat])) $cats[$curCat] = 'fa-box';   // one typed in before the list was fixed
$qtyNow  = $isAdd ? null : (float)$item['quantity'];
$unitNow = $val('unit', 'piece');
?>
<div class="pi pf<?= $isAdd ? '' : ' is-edit' ?>">

<header class="pf-head">
    <span class="pf-ico"><i class="fa <?= $isAdd ? 'fa-box-open' : 'fa-pen-ruler' ?>" aria-hidden="true"></i></span>
    <div class="pf-title">
        <small>Parts Inventory</small>
        <h1><?= $isAdd ? 'Add a part' : e($item['part_name']) ?></h1>
        <p><?= $isAdd
            ? 'What it is, what it fits, how many you hold, what it costs and who sells it.'
            : 'Change its details here. The quantity moves through Stock in / out, so every movement is on record.' ?></p>
    </div>
    <div class="pf-head-acts">
        <?php if (!$isAdd && piCanAdjust()): ?>
        <a class="pf-ghost" href="adjust.php?id=<?= (int)$item['id'] ?>"><i class="fa fa-right-left" aria-hidden="true"></i> Stock in / out</a>
        <?php endif; ?>
        <a class="pf-ghost" href="index.php">Back</a>
    </div>
</header>

<?php if ($error !== ''): ?>
<div class="pf-alert" role="alert"><i class="fa fa-circle-exclamation" aria-hidden="true"></i><span><?= e($error) ?></span></div>
<?php endif; ?>

<form method="post" class="pf-grid" id="pfForm"<?= $isAdd ? '' : ' data-qty="' . e((string)$qtyNow) . '"' ?>>
    <?= csrfField() ?>

    <div class="pf-main">

        <!-- 1 · What it is -->
        <section class="pf-sec">
            <div class="pf-sec-h">
                <span class="pf-n">1</span>
                <div><h2>What it is</h2><p>The name people search for, and the numbers on the box.</p></div>
            </div>
            <div class="pf-body">
                <label class="pf-field">
                    <span class="pf-lbl">Part name <em>*</em></span>
                    <input type="text" name="part_name" class="form-control pf-lg" required maxlength="100"
                           placeholder="e.g. Oil filter, Toyota Hilux 2.5D" value="<?= e($val('part_name')) ?>"
                           <?= $isAdd && $error === '' ? 'autofocus' : '' ?>>
                </label>
                <div class="pf-cols">
                    <label class="pf-field">
                        <span class="pf-lbl">Part number</span>
                        <input type="text" name="part_number" class="form-control pf-mono" maxlength="50"
                               placeholder="e.g. OIL-FILTER-001" value="<?= e($val('part_number')) ?>">
                    </label>
                    <label class="pf-field">
                        <span class="pf-lbl">Code <i>OEM or barcode</i></span>
                        <input type="text" name="code" class="form-control pf-mono" maxlength="100"
                               placeholder="e.g. 90915-YZZD4" value="<?= e($val('code')) ?>">
                    </label>
                </div>
                <div class="pf-field">
                    <span class="pf-lbl" id="pfCatLbl">Category</span>
                    <div class="pf-cats" role="radiogroup" aria-labelledby="pfCatLbl">
                        <?php foreach ($cats as $cn => $ci): ?>
                        <label class="pf-cat">
                            <input type="radio" name="category" value="<?= e($cn) ?>" data-icon="<?= e($ci) ?>"<?= $curCat === $cn ? ' checked' : '' ?>>
                            <span><i class="fa <?= e($ci) ?>" aria-hidden="true"></i><?= e($cn) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <label class="pf-field">
                    <span class="pf-lbl">Description <i>optional</i></span>
                    <textarea name="description" class="form-control" rows="2"
                              placeholder="Size, specification, anything that tells it apart"><?= e($val('description')) ?></textarea>
                </label>
            </div>
        </section>

        <!-- 2 · What it fits -->
        <section class="pf-sec">
            <div class="pf-sec-h">
                <span class="pf-n">2</span>
                <div><h2>What it fits</h2><p>Leave make and model empty for a part that fits any vehicle.</p></div>
            </div>
            <div class="pf-body">
                <div class="pf-cols three">
                    <label class="pf-field">
                        <span class="pf-lbl">Brand <i>who made the part</i></span>
                        <input type="text" name="brand" class="form-control" maxlength="100" list="pfBrands"
                               placeholder="e.g. Denso, Bosch, NGK" value="<?= e($val('brand')) ?>">
                    </label>
                    <label class="pf-field">
                        <span class="pf-lbl">Make <i>of the car</i></span>
                        <input type="text" name="make" class="form-control" maxlength="100" list="pfMakes"
                               placeholder="e.g. Toyota, BMW, Isuzu" value="<?= e($val('make')) ?>">
                    </label>
                    <label class="pf-field">
                        <span class="pf-lbl">Model <i>of the car</i></span>
                        <input type="text" name="model" class="form-control" maxlength="100" list="pfModels"
                               placeholder="e.g. Hilux, X5, D-Max" value="<?= e($val('model')) ?>">
                    </label>
                </div>
                <?php foreach (['pfBrands' => 'brand', 'pfMakes' => 'make', 'pfModels' => 'model'] as $dl => $col): ?>
                <datalist id="<?= $dl ?>"><?php foreach ($sugg[$col] ?? [] as $o): ?><option value="<?= e($o) ?>"><?php endforeach; ?></datalist>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- 3 · Stock -->
        <section class="pf-sec">
            <div class="pf-sec-h">
                <span class="pf-n">3</span>
                <div><h2>Stock</h2><p>How many you hold, and when the reorder list should pick it up.</p></div>
            </div>
            <div class="pf-body">
                <?php if (!$isAdd):
                    [$sk, $sl] = piState($qtyNow, (float)$item['reorder_level']); ?>
                <div class="pf-onhand s-<?= $sk ?>">
                    <span class="pf-onhand-n"><b><?= piQty($qtyNow) ?></b> <?= e(piUnitLabel($item['unit'], $qtyNow)) ?></span>
                    <span class="pi-pill <?= $sk ?>"><?= e($sl) ?></span>
                    <span class="pf-onhand-t">on the shelf now<?= piCanAdjust() ? '. Use Stock in / out to change it.' : '. A manager records stock in and out.' ?></span>
                </div>
                <?php endif; ?>
                <div class="pf-cols three">
                    <?php if ($isAdd): ?>
                    <label class="pf-field">
                        <span class="pf-lbl">Opening quantity</span>
                        <span class="pf-group">
                            <input type="number" name="quantity" class="form-control" min="0" step="0.01" inputmode="decimal"
                                   value="<?= e($val('quantity', '0')) ?>">
                            <select name="unit" class="form-select" aria-label="Unit">
                                <?php foreach (piUnits() as $u): ?>
                                <option value="<?= $u ?>"<?= $unitNow === $u ? ' selected' : '' ?>><?= ucfirst($u) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </span>
                    </label>
                    <?php else: ?>
                    <label class="pf-field">
                        <span class="pf-lbl">Counted in</span>
                        <select name="unit" class="form-select">
                            <?php foreach (piUnits() as $u): ?>
                            <option value="<?= $u ?>"<?= $unitNow === $u ? ' selected' : '' ?>><?= ucfirst($u) ?></option>
                            <?php endforeach; ?>
                            <?php if (!in_array($unitNow, piUnits(), true)): ?>
                            <option value="<?= e($unitNow) ?>" selected><?= e(ucfirst($unitNow)) ?></option>
                            <?php endif; ?>
                        </select>
                    </label>
                    <?php endif; ?>
                    <label class="pf-field">
                        <span class="pf-lbl">Reorder at</span>
                        <input type="number" name="reorder_level" class="form-control" min="0" step="0.01" inputmode="decimal"
                               value="<?= e($val('reorder_level', '5')) ?>">
                        <small class="pf-help">It goes on the reorder list at this level.</small>
                    </label>
                    <label class="pf-field">
                        <span class="pf-lbl">Order this many</span>
                        <input type="number" name="reorder_qty" class="form-control" min="0" step="0.01" inputmode="decimal"
                               value="<?= e($val('reorder_qty', '0')) ?>">
                        <small class="pf-help">What an LPO from the reorder list asks for.</small>
                    </label>
                </div>
            </div>
        </section>

        <!-- 4 · Price -->
        <section class="pf-sec">
            <div class="pf-sec-h">
                <span class="pf-n">4</span>
                <div><h2>Price</h2><p>What you pay for one, and what the client is charged.</p></div>
            </div>
            <div class="pf-body">
                <div class="pf-cols">
                    <label class="pf-field">
                        <span class="pf-lbl">Buying price</span>
                        <span class="pf-money"><b>KES</b>
                            <input type="number" name="unit_price" class="form-control" min="0" step="0.01" inputmode="decimal"
                                   value="<?= e($val('unit_price', '0')) ?>">
                        </span>
                    </label>
                    <label class="pf-field">
                        <span class="pf-lbl">Selling price</span>
                        <span class="pf-money"><b>KES</b>
                            <input type="number" name="selling_price" class="form-control" min="0" step="0.01" inputmode="decimal"
                                   value="<?= e($val('selling_price', '0')) ?>">
                        </span>
                    </label>
                </div>
                <div class="pf-margin" id="pfMargin" aria-live="polite">
                    <i class="fa fa-chart-line" aria-hidden="true"></i><span>Enter both prices to see the margin.</span>
                </div>
            </div>
        </section>

        <!-- 5 · Supplier -->
        <section class="pf-sec">
            <div class="pf-sec-h">
                <span class="pf-n">5</span>
                <div><h2>Supplier</h2><p>Who the reorder list groups it under when it is time to buy more.</p></div>
            </div>
            <div class="pf-body">
                <label class="pf-field">
                    <span class="pf-lbl">Supplier</span>
                    <select name="supplier_id" class="form-select select2">
                        <option value="">No supplier yet</option>
                        <?php foreach ($suppliers as $s): ?>
                        <option value="<?= (int)$s['id'] ?>"<?= $val('supplier_id') === (string)$s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
        </section>
    </div>

    <aside class="pf-side">
        <div class="pf-sticky">
            <div class="pf-pv">
                <div class="pf-pv-h"><span>How it will look</span><i class="fa fa-eye" aria-hidden="true"></i></div>
                <article class="pi-card pf-pv-card s-ok" id="pvCard">
                    <div class="pi-card-top">
                        <span class="pi-tile"><i class="fa fa-box-open" id="pvIcon" aria-hidden="true"></i></span>
                        <span class="pi-pill ok" id="pvPill">In stock</span>
                    </div>
                    <h3 class="pi-card-name" id="pvName">New part</h3>
                    <div class="pi-mono" id="pvNum">No part no.</div>
                    <div class="pi-card-fits"><i class="fa fa-car" aria-hidden="true"></i> <span id="pvFits">Any vehicle</span></div>
                    <div class="pi-card-stock"><b id="pvQty">0</b><span id="pvUnit">pieces</span><small id="pvRl">Reorder at 5</small></div>
                    <div class="pi-meter" aria-hidden="true"><i id="pvMeter" style="width:0"></i><em></em></div>
                    <div class="pf-pv-price"><b id="pvSell">KES 0</b><span id="pvCost">Cost KES 0</span></div>
                </article>
            </div>

            <div class="pf-actions">
                <button type="submit" class="pf-save" name="then" value="list">
                    <i class="fa fa-check" aria-hidden="true"></i> <?= $isAdd ? 'Save part' : 'Save changes' ?>
                </button>
                <?php if ($isAdd): ?>
                <button type="submit" class="pf-save-2" name="then" value="another">
                    <i class="fa fa-plus" aria-hidden="true"></i> Save &amp; add another
                </button>
                <?php endif; ?>
                <?php /* "Cancel" closes a pop-up as it stands. After a save, the
                         list behind it is out of date, so "Done" goes to the
                         list instead, and the pop-up takes the page with it. */ ?>
                <a class="pf-cancel" href="index.php"><?= $isAdd && $added > 0 ? 'Done' : 'Cancel' ?></a>
                <?php if ($isAdd && $added > 0): ?>
                <p class="pf-tally"><i class="fa fa-circle-check" aria-hidden="true"></i> <?= $added ?> <?= $added === 1 ? 'part' : 'parts' ?> added so far</p>
                <?php endif; ?>
            </div>

            <?php if (!$isAdd): ?>
            <div class="pf-meta">
                <div><span>Added</span><b><?= e(fmtDate($item['created_at'] ?? null, 'd M Y')) ?></b></div>
                <div><span>Last changed</span><b><?= e(fmtDate($item['updated_at'] ?? null, 'd M Y')) ?></b></div>
                <?php if ($moves): ?>
                <div class="pf-moves">
                    <span>Recent movements</span>
                    <?php foreach ($moves as $mv):
                        $t = (string)$mv['transaction_type'];
                        $sign = $t === 'in' ? '+' : ($t === 'out' ? '−' : '='); ?>
                    <div class="pf-move t-<?= e($t) ?>">
                        <b><?= $sign . piQty($mv['quantity']) ?></b>
                        <span><?= e($mv['notes'] ?: ($t === 'in' ? 'Stock in' : ($t === 'out' ? 'Stock out' : 'Count set'))) ?></span>
                        <em><?= e(fmtDate($mv['created_at'], 'd M')) ?></em>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </aside>
</form>
</div>

<script>
/* The preview and the margin, as the form is filled in. Plain script: jQuery
   arrives later, in the footer. */
(function () {
    'use strict';
    var form = document.getElementById('pfForm');
    if (!form) return;
    var el = function (id) { return document.getElementById(id); };
    var fixedQty = form.hasAttribute('data-qty') ? parseFloat(form.getAttribute('data-qty')) || 0 : null;
    var plural = { piece: 'pieces', litre: 'litres', kg: 'kg', set: 'sets', pair: 'pairs', box: 'boxes', roll: 'rolls', metre: 'metres' };

    function text(name) {
        var f = form.elements[name];
        return f && 'value' in f ? String(f.value || '').trim() : '';
    }
    function num(name) {
        var v = parseFloat(text(name).replace(/[, ]/g, ''));
        return isFinite(v) && v > 0 ? v : 0;
    }
    function fmt(n) { return (Math.round(n * 100) / 100).toLocaleString('en-KE', { maximumFractionDigits: 2 }); }
    function money(n) {
        var cents = Math.abs(n - Math.round(n)) >= 0.005;
        return 'KES ' + n.toLocaleString('en-KE', { minimumFractionDigits: cents ? 2 : 0, maximumFractionDigits: 2 });
    }
    function unitLabel(u, q) {
        u = u || 'piece';
        return Math.abs(q - 1) < 0.001 ? u : (plural[u.toLowerCase()] || u);
    }

    function draw() {
        var name = text('part_name'), pno = text('part_number'), code = text('code');
        var make = text('make'), model = text('model'), brand = text('brand');
        var qty = fixedQty !== null ? fixedQty : num('quantity');
        var rl = num('reorder_level'), buy = num('unit_price'), sell = num('selling_price');
        var cat = form.querySelector('input[name="category"]:checked');

        el('pvName').textContent = name || 'New part';
        el('pvNum').textContent = (pno || 'No part no.') + (code ? ' · ' + code : '');
        var fits = (make + ' ' + model).trim();
        el('pvFits').textContent = (fits || 'Any vehicle') + (brand ? ' · ' + brand : '');
        el('pvIcon').className = 'fa ' + (cat ? cat.getAttribute('data-icon') : 'fa-box-open');

        el('pvQty').textContent = fmt(qty);
        el('pvUnit').textContent = unitLabel(text('unit'), qty);
        el('pvRl').textContent = 'Reorder at ' + fmt(rl);
        var state = qty <= 0 ? ['out', 'Out of stock'] : (qty <= rl ? ['low', 'Running low'] : ['ok', 'In stock']);
        el('pvCard').className = 'pi-card pf-pv-card s-' + state[0];
        el('pvPill').className = 'pi-pill ' + state[0];
        el('pvPill').textContent = state[1];
        var fill = qty <= 0 ? 0 : (rl <= 0 ? 100 : Math.max(4, Math.min(100, Math.round(qty / (rl * 3) * 100))));
        el('pvMeter').style.width = fill + '%';

        el('pvSell').textContent = money(sell);
        var pct = sell > 0 && buy > 0 ? Math.round((sell - buy) / sell * 100) : null;
        el('pvCost').textContent = 'Cost ' + money(buy) + (pct !== null ? ' · ' + pct + '%' : '');

        var box = el('pfMargin'), say, tone = '';
        if (sell > 0 && buy > 0) {
            var each = sell - buy;
            if (each < 0) {
                tone = 'bad';
                say = 'Selling below cost: ' + money(-each) + ' lost on every ' + (text('unit') || 'piece') + '.';
            } else {
                tone = pct < 10 ? 'warn' : 'good';
                say = money(each) + ' earned on each ' + (text('unit') || 'piece') + ', a ' + pct + '% margin.'
                    + (qty > 0 ? ' ' + money(each * qty) + ' across the ' + fmt(qty) + ' on the shelf.' : '');
            }
        } else if (sell > 0 || buy > 0) {
            say = 'Add the ' + (sell > 0 ? 'buying' : 'selling') + ' price to see the margin.';
        } else {
            say = 'Enter both prices to see the margin.';
        }
        box.className = 'pf-margin' + (tone ? ' ' + tone : '');
        box.lastElementChild.textContent = say;
    }

    form.addEventListener('input', draw);
    form.addEventListener('change', draw);
    draw();
}());
</script>
