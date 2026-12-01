<?php
require_once __DIR__ . '/../../includes/functions.php';
$pageTitle = 'Cars';
$db = getDB();

$section = $_GET['section'] ?? 'inventory';
if (!in_array($section, ['inventory', 'client', 'workshop', 'consignment'])) $section = 'inventory';

// Header cells and the DataTables column config must agree — a mismatch is what
// triggers "Incorrect column count" warnings.
$usesInventoryLayout = ($section === 'inventory');

// ── Delivered-but-still-in-inventory reconciliation ──────────────────────────
// Historically a lead could reach Delivered without its linked vehicle being
// retired (see the stage-sync note in modules/crm/view_lead.php), leaving sold
// stock sitting in the inventory list. New deliveries no longer do this; this
// surfaces and repairs the existing backlog. Deliberately user-initiated rather
// than an automatic bulk update, since it changes vehicle records.
$staleDelivered = 0;
try {
    $staleDelivered = (int)$db->query("
        SELECT COUNT(DISTINCT c.id)
        FROM cars c
        JOIN crm_leads l ON l.pinned_car_id = c.id
        WHERE l.stage = 'delivered'
          AND (c.status IS NULL OR c.status NOT IN ('delivered','sold'))
    ")->fetchColumn();
} catch (\Throwable $_) { $staleDelivered = 0; }

// POST only: verifyCsrf() returns early on GET, so a link would carry no
// protection for what is a bulk state change.
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'reconcile_delivered'
    && $staleDelivered > 0 && isSuperAdmin()) {
    verifyCsrf();
    try {
        $n = $db->exec("
            UPDATE cars c
            JOIN crm_leads l ON l.pinned_car_id = c.id
            SET c.status = 'delivered', c.show_on_website = 0, c.updated_at = NOW()
            WHERE l.stage = 'delivered'
              AND (c.status IS NULL OR c.status NOT IN ('delivered','sold'))
        ");
        logActivity('update', 'cars', 0, "Reconciled {$n} delivered vehicle(s) out of inventory");
        setFlash('success', $n . ' delivered vehicle(s) moved out of inventory. They now appear under Delivered Cars.');
    } catch (\Throwable $e) {
        error_log('cars reconcile_delivered: ' . $e->getMessage());
        setFlash('error', 'Could not reconcile delivered vehicles: ' . $e->getMessage());
    }
    redirect(BASE_URL . '/modules/cars/index.php?section=inventory');
}

// ── Vehicles with an unrecognised car_type ───────────────────────────────────
// Before the ENUM was widened, saving "Sale on Behalf"/"Trade-In" from the car
// edit form stored '' (MySQL coerces unknown ENUM values when strict mode is
// off). Those rows match no tab and are unreachable in the UI. Detect them so
// they can be brought back and re-assigned.
$orphanTypes = 0;
try {
    $orphanTypes = (int)$db->query("
        SELECT COUNT(*) FROM cars
        WHERE car_type IS NULL
           OR car_type NOT IN ('inventory','client','trade_in','sale_on_behalf')
    ")->fetchColumn();
} catch (\Throwable $_) { $orphanTypes = 0; }

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'fix_car_types'
    && $orphanTypes > 0 && isSuperAdmin()) {
    verifyCsrf();
    try {
        // Widen the ENUM first, otherwise the repair itself cannot store a value.
        $__ct = $db->query("SHOW COLUMNS FROM cars LIKE 'car_type'")->fetch(PDO::FETCH_ASSOC);
        if ($__ct && !str_contains(strtolower($__ct['Type']), 'sale_on_behalf')) {
            $db->exec("ALTER TABLE cars MODIFY COLUMN car_type
                       ENUM('inventory','client','trade_in','sale_on_behalf') DEFAULT 'inventory'");
        }
        // The original choice is unrecoverable — the value never reached the
        // database. Return them to Inventory so they are visible and editable,
        // then the correct type can be set again (and will now stick).
        $n = $db->exec("
            UPDATE cars SET car_type = 'inventory', updated_at = NOW()
            WHERE car_type IS NULL
               OR car_type NOT IN ('inventory','client','trade_in','sale_on_behalf')
        ");
        logActivity('update', 'cars', 0, "Restored {$n} vehicle(s) with an invalid car_type back to Inventory");
        setFlash('success', $n . ' vehicle(s) restored to Inventory. Re-set their vehicle type — it will now save correctly.');
    } catch (\Throwable $e) {
        error_log('cars fix_car_types: ' . $e->getMessage());
        setFlash('error', 'Could not restore vehicles: ' . $e->getMessage());
    }
    redirect(BASE_URL . '/modules/cars/index.php?section=inventory');
}

// Location scope for supervisors
$supLocId  = supervisorLocationId();
$locFilter = $supLocId ? " AND location_id = $supLocId" : '';

// Tab badge counts — scoped for supervisors
$cntInv  = (int)$db->query("SELECT COUNT(*) FROM cars WHERE car_type='inventory' AND (status IS NULL OR status NOT IN ('delivered','sold'))$locFilter")->fetchColumn();
$cntCli  = (int)$db->query("SELECT COUNT(*) FROM cars WHERE car_type='client'$locFilter")->fetchColumn();
$cntWork = (int)$db->query("SELECT COUNT(*) FROM cars WHERE status='in_workshop'$locFilter")->fetchColumn();
// Consignment vehicles (trade-in / sale on behalf) belong to customers; without
// their own tab they would appear in none of the sections above.
$cntCons = 0;
try {
    $cntCons = (int)$db->query("SELECT COUNT(*) FROM cars WHERE car_type IN ('trade_in','sale_on_behalf')$locFilter")->fetchColumn();
} catch (\Throwable $_) {}

// Filter dropdowns — only needed on inventory tab, scoped for supervisors
$invMakes     = [];
$invLocations = [];
if ($section === 'inventory') {
    $invMakes = $db->query(
        "SELECT DISTINCT make FROM cars WHERE car_type='inventory' AND make != ''$locFilter ORDER BY make ASC"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (!$supLocId) {
        $invLocations = $db->query(
            "SELECT l.id, l.name FROM locations l
             INNER JOIN cars c ON c.location_id = l.id AND c.car_type = 'inventory'
             GROUP BY l.id, l.name ORDER BY l.name ASC"
        )->fetchAll();
    }
}

// All locations for stock take modal (supervisors only see their own location)
$allLocations = $supLocId
    ? $db->query("SELECT id, name FROM locations WHERE id = $supLocId")->fetchAll()
    : $db->query("SELECT id, name FROM locations ORDER BY name ASC")->fetchAll();

$extraJs = '<script>
(function () {
    var section = ' . json_encode($section) . ';
    var apiUrl  = ' . json_encode(BASE_URL . '/modules/cars/api/list.php') . ';

    var table = $("#carsTable").DataTable({
        serverSide  : true,
        processing  : true,
        ajax: {
            url  : apiUrl,
            data : function (d) {
                d.section         = section;
                d.filter_make     = $("#filterMake").val()     || "";
                d.filter_location = $("#filterLocation").val() || "";
            },
            error: function () {
                if (typeof window.showToast === "function") {
                    window.showToast("Could not load vehicle data. Please refresh.", "error");
                }
            }
        },
        columns: ' . ($usesInventoryLayout
            ? '[{orderable:true},{orderable:true},{orderable:true},{orderable:true},{orderable:true},{orderable:true},{orderable:true},{orderable:false}]'
            : '[{orderable:true},{orderable:true},{orderable:true},{orderable:true},{orderable:true},{orderable:false}]') . ',
        order      : [[0, "asc"]],
        pageLength : 25,
        dom        : \'<"d-flex justify-content-between align-items-center mb-3"lf>t<"d-flex justify-content-between align-items-center mt-3"ip>\',
        language   : {
            search            : \'\',
            searchPlaceholder : \'Search ID, make, chassis, reg…\',
            emptyTable        : \'No vehicles found.\',
            zeroRecords       : \'No vehicles matched your search.\',
            processing        : \'<div class="text-center py-3 text-muted"><i class="fa fa-spinner fa-spin me-2"></i>Loading…</div>\',
            lengthMenu        : \'Show _MENU_ vehicles\',
            info              : \'Showing _START_–_END_ of _TOTAL_ vehicles\',
            infoEmpty         : \'No vehicles to show\',
            infoFiltered      : \'(filtered from _MAX_ total)\',
        },
    });

    $(document).on("click",  "#filterApply", function () { table.ajax.reload(); });
    $(document).on("click",  "#filterReset", function () {
        $("#filterMake, #filterLocation").val("").trigger("change");
    });

    // ── Export to Excel ──────────────────────────────────────────────────────
    $(document).on("click", "#exportExcelBtn", function () {
        var base = ' . json_encode(BASE_URL . '/modules/cars/api/export_excel.php') . ';
        var make = $("#filterMake").val()     || "";
        var loc  = $("#filterLocation").val() || "";
        var url  = base;
        var sep  = "?";
        if (make) { url += sep + "filter_make="     + encodeURIComponent(make); sep = "&"; }
        if (loc)  { url += sep + "filter_location=" + encodeURIComponent(loc); }
        window.location.href = url;
    });
}());
</script>';

include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <h5 class="mb-0">
        <i class="fa fa-car-side me-2 text-primary"></i>
        <?= $section === 'inventory' ? 'Mascardi Inventory'
          : ($section === 'client'   ? 'Client Cars'
          : 'Workshop') ?>
    </h5>
    <div class="d-flex gap-2 flex-wrap">
        <button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#stockTakeModal">
            <i class="fa fa-clipboard-check me-1"></i>Stock Taking
        </button>
        <?php if ($section === 'inventory'): ?>
        <button class="btn btn-outline-success btn-sm" id="exportExcelBtn" title="Download inventory as Excel spreadsheet">
            <i class="fa fa-file-excel me-1"></i>Export to Excel
        </button>
        <?php endif; ?>
        <?php if (canWrite('cars')): ?>
        <a href="<?= BASE_URL ?>/modules/cars/add.php" class="btn btn-primary btn-sm">
            <i class="fa fa-plus me-1"></i>Add Car
        </a>
        <?php endif; ?>
    </div>
</div>

<!-- ── Section tabs ──────────────────────────────────────────────────────── -->
<div class="d-flex gap-2 mb-4 flex-wrap">
    <a href="?section=inventory"
       class="btn btn-lg <?= $section === 'inventory' ? 'btn-primary' : 'btn-outline-primary' ?> flex-fill text-center" style="min-width:160px">
        <i class="fa fa-warehouse me-2"></i>Mascardi Inventory
        <span class="badge <?= $section === 'inventory' ? 'bg-white text-primary' : 'bg-primary' ?> ms-1"><?= $cntInv ?></span>
    </a>
    <a href="?section=client"
       class="btn btn-lg <?= $section === 'client' ? 'btn-info text-dark' : 'btn-outline-info' ?> flex-fill text-center" style="min-width:160px">
        <i class="fa fa-user-tie me-2"></i>Client Cars
        <span class="badge <?= $section === 'client' ? 'bg-white text-dark' : 'bg-info' ?> ms-1"><?= $cntCli ?></span>
    </a>
    <a href="?section=workshop"
       class="btn btn-lg <?= $section === 'workshop' ? 'btn-warning text-dark' : 'btn-outline-warning' ?> flex-fill text-center" style="min-width:160px">
        <i class="fa fa-screwdriver-wrench me-2"></i>Workshop
        <?php if ($cntWork): ?>
        <span class="badge <?= $section === 'workshop' ? 'bg-dark' : 'bg-warning text-dark border' ?> ms-1"><?= $cntWork ?></span>
        <?php endif; ?>
    </a>
    <?php if (canAccess('trade_in')): ?>
    <a href="?section=consignment"
       class="btn btn-lg <?= $section === 'consignment' ? 'btn-info text-dark' : 'btn-outline-info' ?> flex-fill text-center" style="min-width:160px">
        <i class="fa fa-handshake me-2"></i>Trade-In / On Behalf
        <?php if ($cntCons): ?>
        <span class="badge <?= $section === 'consignment' ? 'bg-white text-dark' : 'bg-info' ?> ms-1"><?= $cntCons ?></span>
        <?php endif; ?>
    </a>
    <?php endif; ?>
</div>

<?php if ($section === 'consignment'): ?>
<div class="alert alert-info py-2 small d-flex align-items-center justify-content-between flex-wrap gap-2">
    <span>
        <i class="fa fa-circle-info me-1"></i>
        These vehicles belong to customers. Owners, commission and payouts are managed in the dedicated module.
    </span>
    <a href="<?= BASE_URL ?>/modules/trade_in/index.php" class="btn btn-sm btn-info">
        <i class="fa fa-handshake me-1"></i>Open Trade-In &amp; Sale on Behalf
    </a>
</div>
<?php endif; ?>

<?php if ($orphanTypes > 0): ?>
<div class="alert alert-danger d-flex align-items-center justify-content-between flex-wrap gap-2 py-2">
    <span class="small">
        <i class="fa fa-triangle-exclamation me-1"></i>
        <strong><?= $orphanTypes ?></strong> vehicle<?= $orphanTypes !== 1 ? 's have' : ' has' ?> an unrecognised
        vehicle type and <?= $orphanTypes !== 1 ? 'are' : 'is' ?> not showing under any tab.
        This happened when "Sale on Behalf" / "Trade-In" was saved before the database accepted those values.
    </span>
    <?php if (isSuperAdmin()): ?>
    <form method="POST" action="?section=inventory" class="d-inline"
          onsubmit="return confirm('Restore <?= $orphanTypes ?> vehicle(s) to Inventory?\n\nTheir original type could not be saved, so it cannot be recovered — they will return to Inventory where you can set the correct type again.\n\nNothing is deleted.')">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="fix_car_types">
        <button type="submit" class="btn btn-sm btn-danger">
            <i class="fa fa-rotate-left me-1"></i>Restore them
        </button>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($section === 'inventory' && $staleDelivered > 0): ?>
<div class="alert alert-warning d-flex align-items-center justify-content-between flex-wrap gap-2 py-2">
    <span class="small">
        <i class="fa fa-triangle-exclamation me-1"></i>
        <strong><?= $staleDelivered ?></strong> vehicle<?= $staleDelivered !== 1 ? 's are' : ' is' ?>
        linked to a lead marked <strong>Delivered</strong> but still listed in inventory.
    </span>
    <?php if (isSuperAdmin()): ?>
    <form method="POST" action="?section=inventory" class="d-inline"
          onsubmit="return confirm('Move <?= $staleDelivered ?> delivered vehicle(s) out of inventory?\n\nThey will be set to Delivered, hidden from the website, and listed under \'Sold / Delivered\'.\n\nNo records are deleted.')">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="reconcile_delivered">
        <button type="submit" class="btn btn-sm btn-warning">
            <i class="fa fa-wand-magic-sparkles me-1"></i>Move them out of inventory
        </button>
    </form>
    <?php else: ?>
    <span class="small text-muted">Ask a Super Admin to reconcile these.</span>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($section === 'inventory' && ($invMakes || $invLocations)): ?>
<!-- ── Inventory filters ─────────────────────────────────────────────────── -->
<div class="card mb-3">
    <div class="card-body py-2">
        <div class="row g-2 align-items-end">
            <div class="col-md-4 col-sm-6">
                <label class="form-label small text-muted mb-1">Make</label>
                <select id="filterMake" class="form-select form-select-sm">
                    <option value="">All Makes</option>
                    <?php foreach ($invMakes as $mk): ?>
                    <option value="<?= e($mk) ?>"><?= e($mk) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4 col-sm-6">
                <label class="form-label small text-muted mb-1">Location</label>
                <select id="filterLocation" class="form-select form-select-sm">
                    <option value="">All Locations</option>
                    <?php foreach ($invLocations as $loc): ?>
                    <option value="<?= $loc['id'] ?>"><?= e($loc['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-auto d-flex gap-2">
                <button id="filterApply" class="btn btn-sm btn-primary">
                    <i class="fa fa-filter me-1"></i>Filter
                </button>
                <button id="filterReset" class="btn btn-sm btn-outline-secondary">
                    <i class="fa fa-xmark me-1"></i>Reset
                </button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ── Cars Table — empty shell, DataTables fills via AJAX ──────────────── -->
<div class="card">
    <div class="card-body p-0">
        <table id="carsTable" class="table table-hover mb-0" style="width:100%">
            <thead>
                <tr>
                    <th class="ps-3">Vehicle</th>
                    <th>Chassis</th>
                    <?php if ($usesInventoryLayout): ?>
                    <th>Mileage</th>
                    <th>Location</th>
                    <th>Price</th>
                    <th>Offer / Sale Price</th>
                    <?php else: ?>
                    <th>Owner</th>
                    <th>Owner's Number</th>
                    <?php endif; ?>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody></tbody>
        </table>
    </div>
</div>

<?php
// STOCK TAKE MODAL — captured here, echoed by footer.php line 120 as a direct child of <body>.
// Must be OUTSIDE .page-body stacking context to prevent Bootstrap backdrop z-index bug.
ob_start(); ?>
<div class="modal fade" id="stockTakeModal" tabindex="-1" aria-labelledby="stockTakeModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">

            <div class="modal-header border-0 pb-0" style="background:#1e293b;border-radius:8px 8px 0 0">
                <div class="d-flex align-items-center gap-2">
                    <div style="width:36px;height:36px;background:rgba(37,99,235,.25);border-radius:8px;display:flex;align-items:center;justify-content:center">
                        <i class="fa fa-clipboard-check text-white" style="font-size:15px"></i>
                    </div>
                    <div>
                        <h5 class="modal-title text-white mb-0 fw-bold" id="stockTakeModalLabel">Stock Taking</h5>
                        <div style="font-size:11px;color:#94a3b8">Physical vehicle count &amp; verification</div>
                    </div>
                </div>
                <button type="button" class="btn-close btn-close-white ms-auto" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body p-0">

                <!-- ── Form controls ──────────────────────────────────────── -->
                <div class="p-4 border-bottom" style="background:#f8fafc">
                    <div class="row g-3">
                        <div class="col-md-3 col-sm-6">
                            <label class="form-label small fw-semibold text-secondary mb-1">
                                <i class="fa fa-calendar me-1"></i>Date of Stock Take
                            </label>
                            <input type="date" id="stDate" class="form-control form-control-sm shadow-none"
                                   value="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="col-md-2 col-sm-6">
                            <label class="form-label small fw-semibold text-secondary mb-1">
                                <i class="fa fa-clock me-1"></i>Time
                            </label>
                            <input type="time" id="stTime" class="form-control form-control-sm shadow-none"
                                   value="<?= date('H:i') ?>">
                        </div>
                        <div class="col-md-4 col-sm-6">
                            <label class="form-label small fw-semibold text-secondary mb-1">
                                <i class="fa fa-location-dot me-1"></i>Location
                            </label>
                            <select id="stLocation" class="form-select form-select-sm shadow-none">
                                <option value="">— Select location —</option>
                                <?php foreach ($allLocations as $loc): ?>
                                <option value="<?= $loc['id'] ?>"><?= e($loc['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3 col-sm-6">
                            <label class="form-label small fw-semibold text-secondary mb-1">
                                <i class="fa fa-note-sticky me-1"></i>Notes <span class="fw-normal text-muted">(optional)</span>
                            </label>
                            <input type="text" id="stNotes" class="form-control form-control-sm shadow-none"
                                   placeholder="Any remarks…">
                        </div>
                    </div>
                </div>

                <!-- ── Summary bar ────────────────────────────────────────── -->
                <div id="stSummary" class="d-none px-4 py-2 border-bottom d-flex align-items-center justify-content-between flex-wrap gap-2"
                     style="background:#eff6ff">
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-primary rounded-pill" style="font-size:12px" id="stTotalCount">0</span>
                        <span class="fw-semibold" id="stLocName"></span>
                        <span class="text-muted small">— vehicles in system</span>
                    </div>
                    <div class="d-flex align-items-center gap-3">
                        <span class="text-success fw-semibold small">
                            <i class="fa fa-check-circle me-1"></i><span id="stCheckedCount">0 confirmed</span>
                        </span>
                        <span class="text-danger small" id="stMissingWrap" style="display:none">
                            <i class="fa fa-circle-xmark me-1"></i><span id="stMissingCount">0 unconfirmed</span>
                        </span>
                    </div>
                </div>

                <!-- ── Car checklist ──────────────────────────────────────── -->
                <div id="stCarList" style="min-height:220px;max-height:55vh;overflow-y:auto">
                    <div class="text-center py-5 text-muted">
                        <i class="fa fa-location-dot fa-2x mb-3 d-block" style="color:#2563eb;opacity:.35"></i>
                        <div class="fw-semibold">Select a location to begin</div>
                        <div class="small mt-1">The vehicle list will load automatically</div>
                    </div>
                </div>

            </div><!-- /modal-body -->

            <div class="modal-footer border-top d-flex justify-content-between align-items-center"
                 style="background:#f8fafc">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">
                    <i class="fa fa-xmark me-1"></i>Cancel
                </button>
                <button type="button" id="stSaveBtn" class="btn btn-primary px-4">
                    <i class="fa fa-save me-1"></i>Save &amp; Print
                </button>
            </div>

        </div>
    </div>
</div>

<script>
/* Stock Take JS — runs here, AFTER the modal HTML above is in the DOM */
(function () {
    var stApiUrl  = '<?= BASE_URL ?>/modules/cars/api/stocktake.php';
    var printUrl  = '<?= BASE_URL ?>/modules/cars/stocktake_print.php';
    var _savedId  = null;

    function esc(s) {
        return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }
    function updateCounts() {
        var total = $('.st-car-check').length;
        var chk   = $('.st-car-check:checked').length;
        $('#stCheckedCount').text(chk + ' confirmed');
        $('#stMissingCount').text((total - chk) + ' unconfirmed');
        $('#stMissingWrap').toggle(total - chk > 0);
        $('#stSelectAll').prop('indeterminate', chk > 0 && chk < total)
                         .prop('checked', chk === total && total > 0);
    }

    function renderCarList(cars, total, location) {
        if (!cars.length) {
            $('#stCarList').html('<div class="alert alert-info m-3"><i class="fa fa-info-circle me-2"></i>No vehicles on record at this location.</div>');
            $('#stSummary').addClass('d-none');
            return;
        }
        $('#stTotalCount').text(total);
        $('#stLocName').text(location ? location.name : '');
        $('#stSummary').removeClass('d-none');

        var statusLabel = {in_transit:'In Transit',arrived:'Arrived',in_assessment:'In Assessment',in_workshop:'In Workshop',completed:'Completed',sold:'Sold',delivered:'Delivered',reserved:'Reserved'};
        var statusColor = {arrived:'success',in_transit:'secondary',in_assessment:'warning',in_workshop:'warning',completed:'info',sold:'dark',delivered:'dark',reserved:'purple'};

        var rows = '';
        cars.forEach(function(car, i) {
            var sc = statusColor[car.status] || 'secondary';
            var sl = statusLabel[car.status] || car.status;
            rows += '<tr>' +
                '<td class="text-center" style="width:44px"><input type="checkbox" class="form-check-input st-car-check" value="' + car.id + '"></td>' +
                '<td class="text-muted" style="width:36px">' + (i+1) + '</td>' +
                '<td><strong>' + esc(car.make + ' ' + car.model) + '</strong> <span class="text-muted small">' + esc(car.year||'') + '</span></td>' +
                '<td><code style="font-size:11px">' + esc(car.chassis_number||'—') + '</code></td>' +
                '<td>' + esc(car.registration_number||'—') + '</td>' +
                '<td>' + esc(car.color||'—') + '</td>' +
                '<td><span class="badge bg-' + sc + '">' + sl + '</span></td>' +
                '</tr>';
        });

        $('#stCarList').html(
            '<div class="table-responsive">' +
            '<table class="table table-sm table-hover align-middle mb-0" style="font-size:13px">' +
            '<thead style="background:#f8fafc;position:sticky;top:0;z-index:1"><tr>' +
            '<th style="width:44px" class="text-center"><input type="checkbox" id="stSelectAll" class="form-check-input" title="Select all"></th>' +
            '<th style="width:36px">#</th><th>Vehicle</th><th>Chassis</th><th>Reg. No.</th><th>Color</th><th>Status</th>' +
            '</tr></thead><tbody>' + rows + '</tbody></table></div>'
        );
        updateCounts();

        $('#stCarList').off('change').on('change', '#stSelectAll', function () {
            $('.st-car-check').prop('checked', $(this).is(':checked'));
            updateCounts();
        }).on('change', '.st-car-check', function () {
            updateCounts();
        });
    }

    // Location change — reload car list
    $(document).on('change', '#stLocation', function () {
        var locId = $(this).val();
        _savedId = null;
        resetSaveBtn();
        if (!locId) {
            $('#stCarList').html('<div class="text-center py-5 text-muted"><i class="fa fa-location-dot fa-2x mb-3 d-block" style="color:#2563eb;opacity:.35"></i><div class="fw-semibold">Select a location to begin</div><div class="small mt-1">The vehicle list will load automatically</div></div>');
            $('#stSummary').addClass('d-none');
            return;
        }
        $('#stCarList').html('<div class="text-center py-5 text-muted"><i class="fa fa-spinner fa-spin fa-2x mb-3 d-block text-primary"></i>Loading vehicles…</div>');
        $('#stSummary').addClass('d-none');

        fetch(stApiUrl + '?location_id=' + locId)
            .then(function(r){ return r.json(); })
            .then(function(d){ renderCarList(d.cars||[], d.total||0, d.location); })
            .catch(function(){ $('#stCarList').html('<div class="alert alert-danger m-3">Failed to load vehicles. Please try again.</div>'); });
    });

    // Reset modal on close
    $(document).on('hidden.bs.modal', '#stockTakeModal', function () {
        _savedId = null;
        resetSaveBtn();
        $('#stLocation').val('');
        $('#stNotes').val('');
        $('#stSummary').addClass('d-none');
        $('#stCarList').html('<div class="text-center py-5 text-muted"><i class="fa fa-location-dot fa-2x mb-3 d-block" style="color:#2563eb;opacity:.35"></i><div class="fw-semibold">Select a location to begin</div><div class="small mt-1">The vehicle list will load automatically</div></div>');
    });

    function resetSaveBtn() {
        $('#stSaveBtn').off('click').prop('disabled', false)
            .html('<i class="fa fa-save me-1"></i>Save &amp; Print')
            .on('click', doSaveAndPrint);
    }

    function doSaveAndPrint() {
        if (_savedId) { window.open(printUrl + '?id=' + _savedId, '_blank'); return; }
        var locId = $('#stLocation').val();
        var date  = $('#stDate').val();
        var time  = $('#stTime').val();
        if (!locId) { alert('Please select a location.'); return; }
        if (!date)  { alert('Please enter the date.'); return; }
        if (!time)  { alert('Please enter the time.'); return; }

        var ids = [];
        $('.st-car-check:checked').each(function(){ ids.push(parseInt(this.value)); });

        var btn = $('#stSaveBtn');
        btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin me-1"></i>Saving…');

        /* The token travels in the body as well as the header footer.php adds.
           Either alone is enough; both means a page that somehow loads without
           that patch still saves rather than failing for a reason nobody can
           see from here. */
        var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

        fetch(stApiUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type':'application/json', 'Accept':'application/json',
                      'X-CSRF-Token': csrf},
            body: JSON.stringify({ location_id: parseInt(locId), date: date, time: time,
                                   confirmed_ids: ids, notes: $('#stNotes').val().trim(),
                                   csrf_token: csrf })
        })
        /* Read it as text and parse it here, rather than calling .json() and
           letting it throw. When the server answers with something that is not
           JSON -- a session page, a PHP error, a refusal -- .json() throws
           "unexpected token <", every branch below is skipped, and the catch
           says "Failed to save. Please try again." The reason was on the wire
           the whole time and was being thrown away. */
        .then(function(r){
            return r.text().then(function(txt){
                var data = null;
                try { data = JSON.parse(txt); } catch (e) {}
                return { ok: r.ok, status: r.status, data: data, text: txt };
            });
        })
        .then(function(res) {
            function stop(msg) {
                alert(msg);
                btn.prop('disabled', false).html('<i class="fa fa-save me-1"></i>Save &amp; Print');
            }
            if (res.data && res.data.error) { stop('Could not save: ' + res.data.error); return; }
            if (!res.ok || !res.data) {
                // Say which answer came back, so the next person to see this
                // has somewhere to start.
                var hint = res.status === 403 ? 'The server refused the request.'
                         : res.status === 0   ? 'The server could not be reached.'
                         : 'The server answered ' + res.status + ' and not in the expected format.';
                stop('Could not save the stock take. ' + hint
                     + '

Reload the page and sign in again if it keeps happening.');
                return;
            }
            _savedId = res.data.id;
            window.open(printUrl + '?id=' + res.data.id, '_blank');
            btn.prop('disabled', false).html('<i class="fa fa-print me-1"></i>Print Again');
        })
        .catch(function(err) {
            alert('Could not reach the server to save the stock take.

'
                  + (err && err.message ? err.message : 'Check the connection and try again.'));
            btn.prop('disabled', false).html('<i class="fa fa-save me-1"></i>Save &amp; Print');
        });
    }

    resetSaveBtn();
}());
</script>
<?php $extraModal = ob_get_clean(); ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
