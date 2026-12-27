<?php
/**
 * The logbook transfer form, shared by add.php and edit.php.
 *
 * Expects: $db, $d (the fields), $errors, $cars and $prefill (lbtCarChoices()),
 * $isEdit, and $cancelHref.
 *
 * Picking a car and a direction fills both sides in from what the system
 * already knows: the company's own name and KRA PIN, the car's owner (a
 * client's car, a trade-in), and the buyer it was reserved for or sold to.
 * Only empty boxes, or boxes still holding what was filled in before, are
 * written to; anything somebody typed stays.
 */

$company    = (string)getSetting('company_name', 'Mascardi');
$companyPin = (string)getSetting('company_pin', '');
$companyTel = (string)getSetting('company_phone', '');

// Cars whose logbook is held as security on a credit sale still being paid.
$holds = [];
try {
    foreach ($db->query("SELECT car_id, id, reference FROM credit_agreements
                          WHERE logbook_held = 1 AND status IN ('active','defaulted') AND car_id IS NOT NULL")
                ->fetchAll(PDO::FETCH_ASSOC) as $h) {
        $holds[(int)$h['car_id']] = ['id' => (int)$h['id'], 'ref' => (string)($h['reference'] ?: '#' . $h['id'])];
    }
} catch (\Throwable $_) {}

$dirs   = lbtDirections();
$docs   = lbtDocs();
$payers = lbtPayers();
$carStatus = static fn(?string $s): string => $s ? ucwords(str_replace('_', ' ', $s)) : '';
?>
<?php if ($errors): ?>
<div class="alert alert-danger mb-3">
    <?php foreach ($errors as $err): ?>
    <div><i class="fa fa-circle-exclamation me-2"></i><?= e($err) ?></div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<form method="POST" class="lb-form" id="lbForm" autocomplete="off">
    <input type="hidden" name="lead_id"   value="<?= (int)$d['lead_id'] ?>">
    <input type="hidden" name="client_id" value="<?= (int)$d['client_id'] ?>">

    <!-- ── The car, and which way the logbook goes ───────────────────── -->
    <section class="lb-card">
        <div class="lb-card-h"><span class="ic"><i class="fa fa-car-side"></i></span>The car</div>
        <div class="lb-card-b">
            <label class="form-label" for="lbCar">Vehicle <span class="text-danger">*</span></label>
            <select name="car_id" id="lbCar" class="form-select select2" required>
                <option value="">Search by make, plate or chassis…</option>
                <?php foreach ($cars as $c): ?>
                <option value="<?= (int)$c['id'] ?>" <?= (int)$d['car_id'] === (int)$c['id'] ? 'selected' : '' ?>>
                    <?= e(lbtCarLabel($c, false)) ?><?= $c['color'] ? ' · ' . e(ucfirst((string)$c['color'])) : '' ?>
                    · <?= e($c['registration_number'] ? strtoupper((string)$c['registration_number']) : 'unregistered') ?>
                    <?= $c['chassis_number'] ? ' · ' . e((string)$c['chassis_number']) : '' ?>
                    <?= $c['status'] ? ' [' . e($carStatus($c['status'])) . ']' : '' ?>
                </option>
                <?php endforeach; ?>
            </select>
            <div class="form-text">Sold and reserved cars are listed first. Picking one fills in what the system already knows about both sides.</div>

            <div class="lb-hold mt-3" id="lbHold" hidden>
                <i class="fa fa-lock"></i>
                <div>
                    <b>This car's logbook is held as security on credit account <span data-hold-ref></span>.</b>
                    The transfer can be prepared and lodged, but the new logbook is not handed to the buyer
                    until the account is completed and finance releases it.
                    <a href="#" data-hold-link target="_blank" rel="noopener">Open the account</a>
                </div>
            </div>

            <div class="lb-dirs" role="radiogroup" aria-label="Which way the logbook goes">
                <?php foreach ($dirs as $k => [$long, $short, $icon]): ?>
                <label class="lb-dir-opt">
                    <input type="radio" name="direction" value="<?= e($k) ?>" <?= $d['direction'] === $k ? 'checked' : '' ?>>
                    <span><i class="fa <?= e($icon) ?>"></i><span><b><?= e($short) ?></b><?= e($long) ?></span></span>
                </label>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- ── The two names ─────────────────────────────────────────────── -->
    <div class="lb-parties">
        <?php foreach (['from' => ['In the name of now', 'fa-user-minus'], 'to' => ['Going into the name of', 'fa-user-plus']] as $side => [$title, $icon]): ?>
        <?php if ($side === 'to'): ?><div class="lb-arrow" aria-hidden="true"><i class="fa fa-arrow-right"></i></div><?php endif; ?>
        <section class="lb-card lb-party">
            <div class="lb-card-h">
                <span class="ic"><i class="fa <?= $icon ?>"></i></span><?= e($title) ?>
                <button type="button" class="us" data-us="<?= $side ?>" title="Fill in <?= e($company) ?>'s details">
                    <i class="fa fa-building me-1"></i>Us
                </button>
            </div>
            <div class="lb-card-b">
                <div class="mb-2">
                    <label class="form-label" for="lb_<?= $side ?>_name">Full name or company <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="lb_<?= $side ?>_name" name="<?= $side ?>_name" maxlength="150" required
                           value="<?= e($d[$side . '_name']) ?>">
                </div>
                <div class="row g-2">
                    <div class="col-sm-6">
                        <label class="form-label" for="lb_<?= $side ?>_id">ID / company reg. no.</label>
                        <input type="text" class="form-control" id="lb_<?= $side ?>_id" name="<?= $side ?>_id_number" maxlength="50"
                               value="<?= e($d[$side . '_id_number']) ?>">
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="lb_<?= $side ?>_pin">KRA PIN</label>
                        <input type="text" class="form-control text-uppercase" id="lb_<?= $side ?>_pin" name="<?= $side ?>_kra_pin" maxlength="11"
                               placeholder="A123456789B" pattern="[A-Za-z][0-9]{9}[A-Za-z]" value="<?= e($d[$side . '_kra_pin']) ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="lb_<?= $side ?>_phone">Phone</label>
                        <input type="tel" class="form-control" id="lb_<?= $side ?>_phone" name="<?= $side ?>_phone" maxlength="30"
                               value="<?= e($d[$side . '_phone']) ?>">
                    </div>
                </div>
            </div>
        </section>
        <?php endforeach; ?>
    </div>

    <!-- ── The logbook and NTSA ──────────────────────────────────────── -->
    <section class="lb-card">
        <div class="lb-card-h"><span class="ic"><i class="fa fa-book"></i></span>Logbook and NTSA</div>
        <div class="lb-card-b">
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label" for="lbSerial">Current logbook serial</label>
                    <input type="text" class="form-control" id="lbSerial" name="logbook_serial" maxlength="60" value="<?= e($d['logbook_serial']) ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="lbFin">Bank or financier on the logbook</label>
                    <input type="text" class="form-control" id="lbFin" name="financier" maxlength="150" placeholder="None"
                           value="<?= e($d['financier']) ?>">
                    <div class="form-text">A joint registration has to be discharged before the transfer.</div>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="lbRef">NTSA reference</label>
                    <input type="text" class="form-control" id="lbRef" name="ntsa_reference" maxlength="80" placeholder="Added once lodged"
                           value="<?= e($d['ntsa_reference']) ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="lbFee">Transfer fee (KES)</label>
                    <input type="text" inputmode="decimal" class="form-control" id="lbFee" name="fee" value="<?= e((string)$d['fee']) ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="lbPaid">Fee paid by</label>
                    <select class="form-select" id="lbPaid" name="fee_paid_by">
                        <?php foreach ($payers as $k => $lbl): ?>
                        <option value="<?= e($k) ?>" <?= $d['fee_paid_by'] === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>
    </section>

    <!-- ── Papers in hand ────────────────────────────────────────────── -->
    <section class="lb-card">
        <div class="lb-card-h"><span class="ic"><i class="fa fa-folder-open"></i></span>Papers in hand
            <span class="aside">NTSA needs all six to lodge the transfer</span>
        </div>
        <div class="lb-card-b">
            <div class="lb-papers">
                <?php foreach ($docs as $k => [$lbl, $icon]): ?>
                <label class="lb-paper">
                    <input type="checkbox" name="<?= e($k) ?>" value="1" <?= $d[$k] ? 'checked' : '' ?>>
                    <span><span class="box"><i class="fa fa-check"></i></span><i class="fa <?= e($icon) ?>"></i><?= e($lbl) ?></span>
                </label>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <section class="lb-card">
        <div class="lb-card-b">
            <label class="form-label" for="lbNotes">Notes</label>
            <textarea class="form-control" id="lbNotes" name="notes" rows="3"
                      placeholder="Anything whoever takes this to NTSA should know"><?= e($d['notes']) ?></textarea>
        </div>
    </section>

    <div class="lb-actions">
        <a href="<?= e($cancelHref) ?>" class="btn btn-light" data-modal-close>Cancel</a>
        <button type="submit" class="btn btn-primary px-4">
            <i class="fa fa-check me-1"></i><?= $isEdit ? 'Save changes' : 'Open the transfer' ?>
        </button>
    </div>
</form>

<?php ob_start(); ?>
<script>
(function () {
    var form = document.getElementById('lbForm');
    if (!form) return;
    var PREFILL = <?= json_encode($prefill, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var HOLDS   = <?= json_encode($holds, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var US      = <?= json_encode(['name' => $company, 'id' => '', 'pin' => $companyPin, 'phone' => $companyTel], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var ACCOUNT = <?= json_encode(BASE_URL . '/modules/finance/account.php?id=') ?>;
    var IS_EDIT = <?= $isEdit ? 'true' : 'false' ?>;
    var car = document.getElementById('lbCar');
    var el  = form.elements;

    /* A box is filled only while empty or still holding the last thing
       filled into it, so nothing typed is ever overwritten. */
    function put(name, val) {
        var f = el[name];
        if (!f) return;
        val = val == null ? '' : String(val);
        var last = f.getAttribute('data-auto') || '';
        if (f.value === '' || f.value === last) f.value = val;
        f.setAttribute('data-auto', val);
    }
    function side(s, who) {
        who = who || {};
        put(s + '_name', who.name); put(s + '_id_number', who.id);
        put(s + '_kra_pin', who.pin); put(s + '_phone', who.phone);
    }
    function dir() {
        var r = form.querySelector('input[name="direction"]:checked');
        return r ? r.value : 'to_buyer';
    }
    function apply() {
        var p = PREFILL[car.value] || {};
        var d = dir();
        if (d === 'to_buyer')        { side('from', US);      side('to', p.buyer); }
        else if (d === 'to_company') { side('from', p.owner); side('to', US); }
        else                         { side('from', p.owner); side('to', p.buyer); }
        var buyerSide = d !== 'to_company' && p.buyer;
        el['lead_id'].value   = buyerSide ? (p.buyer.lead || 0) : 0;
        el['client_id'].value = buyerSide ? (p.buyer.client || 0) : 0;
        hold();
    }
    function hold() {
        var box = document.getElementById('lbHold');
        var h = HOLDS[car.value];
        if (!box) return;
        box.hidden = !h || dir() === 'to_company';
        if (h) {
            box.querySelector('[data-hold-ref]').textContent = h.ref;
            box.querySelector('[data-hold-link]').href = ACCOUNT + h.id;
        }
    }

    if (window.jQuery) window.jQuery(car).on('change', apply);
    else car.addEventListener('change', apply);
    form.querySelectorAll('input[name="direction"]').forEach(function (r) { r.addEventListener('change', apply); });
    form.querySelectorAll('[data-us]').forEach(function (b) {
        b.addEventListener('click', function () {
            var s = b.getAttribute('data-us');
            ['name', 'id_number', 'kra_pin', 'phone'].forEach(function (k) { el[s + '_' + k].value = ''; });
            side(s, US);
        });
    });
    form.querySelectorAll('input[name$="_kra_pin"]').forEach(function (f) {
        f.addEventListener('input', function () { f.value = f.value.toUpperCase().replace(/\s+/g, ''); });
    });

    // A new transfer opened for a car (?car_id=) starts filled in; an edit
    // starts as it was saved.
    if (!IS_EDIT && car.value) apply(); else hold();
}());
</script>
<?php $extraJs = ($extraJs ?? '') . ob_get_clean(); ?>
