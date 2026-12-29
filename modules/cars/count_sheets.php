<?php
/**
 * Setting up the stock count sheets: which floors each of the three sheets
 * covers, and what it is called on the menu, on the page and in the PDF's
 * file name. See _count_sheets.php.
 *
 * Until this is saved the floors are suggested from the locations' names
 * (Spring Valley / SV, B1, B3 and External Vendor). Whoever may edit vehicles
 * may set the sheets up; anyone who can see the stock can look.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_count_sheets.php';
requireLogin();
canAccess('cars') || redirect(BASE_URL . '/index.php');

$db       = getDB();
$canSetup = canWrite('cars');
$locs     = scLocations($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canSetup) {
    verifyCsrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'reset') {
            scReset($db);
            logActivity('update', 'settings', 0, 'Stock count sheets put back to the suggested floors');
            setFlash('success', 'The count sheets are back to the suggested floors and names.');
        } elseif ($action === 'save') {
            $in   = (array)($_POST['sheets'] ?? []);
            $save = [];
            foreach (scDefinitions() as $k => $def) {
                $s = is_array($in[$k] ?? null) ? $in[$k] : [];
                $save[$k] = [
                    'name'  => (string)($s['name']  ?? ''),
                    'title' => (string)($s['title'] ?? ''),
                    'place' => (string)($s['place'] ?? ''),
                    'locs'  => array_values(array_filter(array_map('intval', (array)($s['locs'] ?? [])), fn($id) => isset($locs[$id]))),
                ];
            }
            scSave($db, $save);
            logActivity('update', 'settings', 0, 'Updated the stock count sheets (' . implode(', ', array_map(
                fn($k) => strtoupper($k) . ': ' . count($save[$k]['locs']) . ' location(s)', array_keys($save))) . ')');
            setFlash('success', 'Count sheets saved.');
        }
    } catch (\Throwable $e) {
        error_log('count sheets save: ' . $e->getMessage());
        setFlash('error', 'Could not save the count sheets: ' . $e->getMessage());
    }
    redirect(BASE_URL . '/modules/cars/count_sheets.php');
}

$sheets  = scLoad($locs);
$counts  = scCountsByLocation($db);
$onlyLoc = supervisorLocationId();
$sums    = scSummaries($sheets, $locs, $counts, $onlyLoc);

// Branches and their floors, for the checklists.
$branches = [];
foreach ($locs as $l) {
    if ($l['parent_id'] === null) $branches[$l['id']] = ['loc' => $l, 'floors' => []];
}
foreach ($locs as $l) {
    if ($l['parent_id'] !== null && isset($branches[$l['parent_id']])) $branches[$l['parent_id']]['floors'][] = $l;
}
$branchTotal = function (array $b) use ($counts): int {
    $n = $counts[$b['loc']['id']] ?? 0;
    foreach ($b['floors'] as $f) $n += $counts[$f['id']] ?? 0;
    return $n;
};
$anySuggested = (bool)array_filter($sheets, fn($s) => !$s['chosen']);

$pageTitle = 'Count Sheets';
include __DIR__ . '/../../includes/header.php';
?>
<style>
.sc-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 14px; flex-wrap: wrap; margin-bottom: 16px; }
.sc-head h1 { font-size: 21px; font-weight: 800; letter-spacing: -.4px; margin: 0; color: var(--text); }
.sc-head p { font-size: 13px; color: var(--text-2, #64748b); margin: 3px 0 0; max-width: 760px; }
.sc-card { background: var(--surface); border: 1px solid var(--border); border-radius: 16px; box-shadow: var(--sh-sm); height: 100%; display: flex; flex-direction: column; }
.sc-card-top { display: flex; align-items: center; gap: 12px; padding: 14px 16px; border-bottom: 1px solid var(--border); }
.sc-ico { width: 40px; height: 40px; border-radius: 11px; flex: 0 0 40px; display: flex; align-items: center; justify-content: center;
          background: var(--brand-soft); color: var(--brand); font-size: 16px; }
.sc-card-top b { display: block; font-size: 14px; color: var(--text); }
.sc-card-top small { display: block; font-size: 12px; color: var(--text-3, #94a3b8); }
.sc-card-top .ms-auto { flex: 0 0 auto; }
.sc-body { padding: 14px 16px; flex: 1; }
.sc-body .form-label { font-size: 11px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--text-3, #94a3b8); margin-bottom: 4px; }
.sc-tree { border: 1px solid var(--border); border-radius: 12px; max-height: 340px; overflow-y: auto; padding: 6px; background: var(--surface-alt); }
.sc-loc { display: flex; align-items: center; gap: 9px; padding: 6px 8px; border-radius: 8px; cursor: pointer; font-size: 13px; color: var(--text); margin: 0; }
.sc-loc:hover { background: var(--surface); }
.sc-loc.floor { padding-left: 30px; }
.sc-loc.branch span.nm { font-weight: 700; }
.sc-loc .n { margin-left: auto; font-size: 11px; font-weight: 700; color: var(--text-3, #94a3b8); font-variant-numeric: tabular-nums; }
.sc-loc input:disabled + span.nm { opacity: .65; }
.sc-loc .off { font-size: 10.5px; color: var(--text-3, #94a3b8); font-weight: 500; }
.sc-hint { font-size: 11.5px; color: var(--text-3, #94a3b8); margin-top: 6px; }
.sc-foot { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-top: 16px; }
.sc-chip { font-size: 10.5px; font-weight: 700; padding: 2px 8px; border-radius: 20px; background: rgba(245, 158, 11, .14); color: #b45309; white-space: nowrap; }
[data-theme="dark"] .sc-chip { color: #fbbf24; }
</style>

<div class="sc-head">
    <div>
        <h1><i class="fa fa-clipboard-list me-2" style="color:var(--brand)"></i>Stock count sheets</h1>
        <p>The lists each branch counts its vehicles and keys against, on the company letterhead, ready to print or save as PDF.
           Choose the floors each sheet covers: ticking a location takes in every floor under it.</p>
    </div>
    <a href="<?= BASE_URL ?>/modules/cars/index.php" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Vehicle stock</a>
</div>

<?php if (!$locs): ?>
<div class="sc-card p-4 text-center text-muted">
    No locations exist yet. Add the branches and their floors under <b>Locations</b> first.
</div>
<?php else: ?>

<form method="POST" id="scForm">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="save">
    <div class="row g-3">
    <?php foreach ($sheets as $k => $s): $sum = $sums[$k]; ?>
        <div class="col-xl-4 col-lg-6">
            <div class="sc-card">
                <div class="sc-card-top">
                    <span class="sc-ico"><i class="fa <?= $k === 'sv' ? 'fa-clipboard-check' : 'fa-key' ?>"></i></span>
                    <div style="min-width:0">
                        <b><?= e($s['name']) ?></b>
                        <small><?= e($sum['where']) ?> · <?= number_format($sum['cars']) ?> vehicle<?= $sum['cars'] === 1 ? '' : 's' ?></small>
                    </div>
                    <div class="ms-auto d-flex align-items-center gap-2">
                        <?php if (!$s['chosen']): ?><span class="sc-chip" title="Suggested from the locations' names; save to keep it">Suggested</span><?php endif; ?>
                        <a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener"
                           href="<?= BASE_URL ?>/modules/cars/count_sheet.php?sheet=<?= e($k) ?>"><i class="fa fa-file-pdf me-1"></i>Open</a>
                    </div>
                </div>
                <div class="sc-body">
                    <div class="mb-2">
                        <label class="form-label" for="scName<?= e($k) ?>">Name on the menu and the PDF</label>
                        <input class="form-control form-control-sm" id="scName<?= e($k) ?>" name="sheets[<?= e($k) ?>][name]"
                               value="<?= e($s['name']) ?>" maxlength="80" <?= $canSetup ? '' : 'disabled' ?>>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label" for="scTitle<?= e($k) ?>">Heading</label>
                            <input class="form-control form-control-sm" id="scTitle<?= e($k) ?>" name="sheets[<?= e($k) ?>][title]"
                                   value="<?= e($s['title']) ?>" maxlength="80" <?= $canSetup ? '' : 'disabled' ?>>
                        </div>
                        <div class="col-6">
                            <label class="form-label" for="scPlace<?= e($k) ?>">Place</label>
                            <input class="form-control form-control-sm" id="scPlace<?= e($k) ?>" name="sheets[<?= e($k) ?>][place]"
                                   value="<?= e($s['place']) ?>" maxlength="80" <?= $canSetup ? '' : 'disabled' ?>>
                        </div>
                    </div>
                    <label class="form-label">Floors on this sheet</label>
                    <div class="sc-tree" data-sheet="<?= e($k) ?>">
                    <?php foreach ($branches as $bid => $b): $bl = $b['loc']; $bOn = in_array($bid, $s['locs'], true); ?>
                        <label class="sc-loc branch">
                            <input type="checkbox" class="form-check-input m-0 sc-branch" name="sheets[<?= e($k) ?>][locs][]"
                                   value="<?= $bid ?>" data-branch="<?= $bid ?>" <?= $bOn ? 'checked' : '' ?> <?= $canSetup ? '' : 'disabled' ?>>
                            <span class="nm"><?= e($bl['name']) ?><?= ($bl['status'] ?? 'active') !== 'active' ? ' <span class="off">(inactive)</span>' : '' ?></span>
                            <span class="n" title="Vehicles held here and on its floors"><?= number_format($branchTotal($b)) ?></span>
                        </label>
                        <?php foreach ($b['floors'] as $f): $fOn = in_array($f['id'], $s['locs'], true); ?>
                        <label class="sc-loc floor">
                            <input type="checkbox" class="form-check-input m-0 sc-floor" name="sheets[<?= e($k) ?>][locs][]"
                                   value="<?= (int)$f['id'] ?>" data-parent="<?= $bid ?>" <?= $fOn ? 'checked' : '' ?> <?= $canSetup ? '' : 'disabled' ?>>
                            <span class="nm"><?= e($f['name']) ?><?= ($f['status'] ?? 'active') !== 'active' ? ' <span class="off">(inactive)</span>' : '' ?></span>
                            <span class="n"><?= number_format($counts[$f['id']] ?? 0) ?></span>
                        </label>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    </div>
                    <div class="sc-hint">Numbers are vehicles held there now (stock, trade-in, sale on behalf; not delivered or sold).</div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
    </div>

    <?php if ($canSetup): ?>
    <div class="sc-foot">
        <button class="btn btn-primary"><i class="fa fa-floppy-disk me-1"></i>Save the sheets</button>
        <?php if ($anySuggested): ?>
        <span class="text-muted small">Sheets marked <b>Suggested</b> were matched from the locations' names. Check them and save to keep them.</span>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</form>

<?php if ($canSetup): ?>
<form method="POST" class="mt-2" onsubmit="return confirm('Put all three sheets back to the floors suggested from the locations\' names, and their original names?')">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="reset">
    <button class="btn btn-sm btn-link text-muted px-0"><i class="fa fa-rotate-left me-1"></i>Go back to the suggested floors</button>
</form>
<?php endif; ?>

<script>
/* A ticked location takes in every floor under it, so its floors show ticked
   and are set aside while it is ticked. */
(function () {
    document.querySelectorAll('.sc-tree').forEach(function (tree) {
        function sync(branch) {
            tree.querySelectorAll('.sc-floor[data-parent="' + branch.getAttribute('data-branch') + '"]').forEach(function (f) {
                if (branch.checked) { f.dataset.was = f.checked ? '1' : ''; f.checked = true; f.disabled = true; }
                else if (f.disabled && !branch.disabled) { f.disabled = false; f.checked = f.dataset.was === '1'; }
            });
        }
        tree.querySelectorAll('.sc-branch').forEach(function (b) {
            if (b.checked) sync(b);
            b.addEventListener('change', function () { sync(b); });
        });
    });
}());
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
