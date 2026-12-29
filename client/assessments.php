<?php
/**
 * Client portal: Inspections. Every condition report our team made on the
 * customer's cars, with the checks at a glance and the full report to open.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/includes/portal.php';
requireClientLogin();
$cl  = clientAuth();
$cid = (int)$cl['id'];
$db  = getDB();

$items = cpAssessments($db, $cid);
$checks = ['tyres' => 'Tyres', 'lights' => 'Lights', 'exterior' => 'Body', 'engine' => 'Engine', 'interior' => 'Interior',
           'brakes' => 'Brakes', 'fluids' => 'Fluids', 'electrical' => 'Electrics'];
// The overall conditions the inspection form records.
$cond = ['good' => 'emerald', 'fair' => 'amber', 'needs_attention' => 'sky', 'critical' => 'rose'];

$pageTitle = 'Inspections';
$pageSub   = 'Condition reports on your cars.';
$cpNav     = 'assessments';
include __DIR__ . '/includes/header.php';
?>

<?php if (!$items): ?>
<section class="cp-card"><div class="cp-empty t-teal" style="padding:56px 20px">
    <div class="ic"><i class="fa fa-clipboard-check"></i></div><h4>No inspections yet</h4>
    <p>When our team inspects one of your cars, the report appears here.</p></div></section>
<?php else: ?>
<div class="cp-grid even">
    <?php foreach ($items as $a): $tone = $cond[strtolower((string)$a['overall_condition'])] ?? 'slate'; ?>
    <section class="cp-card">
        <div class="cp-card-h t-<?= $tone ?>">
            <span class="ic"><i class="fa fa-clipboard-check"></i></span>
            <div><h3><?= e(cpCarName($a) ?: trim((string)($a['car_make'] . ' ' . $a['car_model']))) ?></h3>
                <p><?= e($a['assessment_number']) ?> · <?= e(cpDate($a['assessment_date'] ?: $a['created_at'])) ?></p></div>
            <?php if (!empty($a['overall_condition'])): ?><span class="more"><span class="cp-chip solid t-<?= $tone ?>"><?= e(ucfirst(str_replace('_', ' ', (string)$a['overall_condition']))) ?></span></span><?php endif; ?>
        </div>
        <div class="cp-card-b">
            <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:12px">
                <?php /* The checks are written in words on the form ("Good", a remark,
                         or "na" when not checked), so a remark is shown as a note
                         rather than as a fault. */ ?>
                <?php foreach ($checks as $k => $lbl): $raw = trim((string)($a['check_' . $k] ?? '')); $v = strtolower($raw);
                    if ($v === '' || in_array($v, ['na', 'n/a', '-'], true)) continue;
                    $ok = in_array($v, ['ok', 'good', 'pass', 'yes', '1', 'excellent', 'fine'], true); ?>
                <span class="cp-chip t-<?= $ok ? 'emerald' : 'sky' ?>" title="<?= e($raw) ?>"><i class="fa <?= $ok ? 'fa-check' : 'fa-comment' ?>"></i><?= e($lbl) ?><?= $ok ? '' : ': ' . e(mb_strimwidth($raw, 0, 24, '…')) ?></span>
                <?php endforeach; ?>
            </div>
            <?php if (!empty($a['observations'])): ?><p style="font-size:13px;color:#475569;margin:0 0 8px"><b style="color:#0f172a">Notes:</b> <?= e(mb_strimwidth((string)$a['observations'], 0, 220, '…')) ?></p><?php endif; ?>
            <?php if (!empty($a['recommended_services'])): ?><p style="font-size:13px;color:#475569;margin:0 0 12px"><b style="color:#0f172a">Recommended:</b> <?= e(mb_strimwidth((string)$a['recommended_services'], 0, 220, '…')) ?></p><?php endif; ?>
            <a class="cp-btn sm tone t-<?= $tone ?>" href="<?= BASE_URL ?>/modules/quick_assessments/print.php?id=<?= (int)$a['id'] ?>" target="_blank" rel="noopener"><i class="fa fa-file-lines"></i>Open the full report</a>
        </div>
    </section>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
