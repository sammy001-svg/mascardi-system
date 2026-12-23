<?php
/**
 * Finance Reports — the Income section from Workshop Reports alone
 * (Quotation, Invoice, LPO, Income, and Expense), inside the Finance portal.
 */

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_shell.php';
require_once __DIR__ . '/../workshop/_reports.php';
requireLogin();

$hasFinAccess = canAccess('reports')
    && (canAccess('invoices') || canAccess('quotations') || canAccess('lpo') || canAccess('expenses') || canAccess('payments'));
if (!$hasFinAccess) {
    setFlash('error', 'The finance reports are not open to your account.');
    redirect(BASE_URL . '/modules/finance/index.php');
}
finEnterWorkspace();

$db        = getDB();
$inc       = wkrNormalizeIncomeOpts($_GET);
$period    = wkrPeriod($db, $_GET);
$incSecs   = wkrIncomeSections();
$incScopes = wkrIncomeScopes();
$incHeads  = wkrIncomeHeadlines($db, $period);

// Filter to sections the account can access (if specific sub is restricted, fallback cleanly)
$allowedSubs = array_filter($incSecs, static function ($_, $sk): bool {
    return match ($sk) {
        'quotation' => canAccess('quotations') || canAccess('invoices'),
        'invoice'   => canAccess('invoices'),
        'lpo'       => canAccess('lpo') || canAccess('invoices'),
        'expense'   => canAccess('expenses') || canAccess('invoices'),
        default     => canAccess('invoices') || canAccess('payments'),
    };
}, ARRAY_FILTER_USE_BOTH);
if (!$allowedSubs) $allowedSubs = $incSecs;
if (!isset($allowedSubs[$inc['sub']])) {
    $inc = wkrNormalizeIncomeOpts(['sub' => (string)array_key_first($allowedSubs), 'scope' => $inc['scope']]);
}

$R = null;
try {
    $R = wkrBuild($db, 'income', $period, $inc);
} catch (\Throwable $e) {
    error_log('finance report ' . $inc['sub'] . ': ' . $e->getMessage());
}

$pageTitle = 'Finance Reports';
$finRepUrl = static function (array $params) use ($period): string {
    return '?' . http_build_query(array_merge($params, $period['query']));
};
$incQuery = array_filter(['sub' => $inc['sub'], 'scope' => $inc['scope']], fn($v) => $v !== '');
$dl = fn(string $format) => BASE_URL . '/modules/finance/report_export.php?'
      . http_build_query(array_merge(['report' => 'income'], $incQuery, $period['query'], ['format' => $format]));

$toneVar = [
    'accent' => 'var(--wk-blue)', 'good' => 'var(--wk-good)', 'warn' => 'var(--wk-warn)',
    'serious' => 'var(--wk-serious)', 'critical' => 'var(--wk-critical)', 'info' => 'var(--wk-s1)',
    'mute' => 'var(--wk-ink-3)',
];

$extraJs = <<<'JS'
<script>
(function () {
    'use strict';
    var strip = document.querySelector('.wkr-tabs');
    var onTab = strip && strip.querySelector('.wkr-tab.on');
    if (onTab && strip.scrollWidth > strip.clientWidth) {
        strip.scrollLeft = Math.max(0, onTab.offsetLeft - strip.offsetLeft - 14);
    }

    var sel = document.getElementById('wkrPeriod');
    var custom = document.getElementById('wkrCustom');
    if (sel && custom) {
        sel.addEventListener('change', function () {
            if (sel.value === 'custom') {
                custom.hidden = false;
                var f = custom.querySelector('input');
                if (f) f.focus();
            } else {
                custom.hidden = true;
                sel.form.submit();
            }
        });
    }
}());
</script>
JS;

include __DIR__ . '/../../includes/header.php';
?>
<div class="wkr">

    <section class="wk-card wkr-head">
        <div class="wkr-head-text">
            <h1>Finance reports</h1>
            <p>Quotations, invoices, LPOs, income, and expenses for any period &mdash; ready to download as Excel or PDF.</p>
        </div>
        <form class="wkr-period" method="get" action="">
            <input type="hidden" name="sub" value="<?= e($inc['sub']) ?>">
            <?php if ($inc['scope'] !== ''): ?>
            <input type="hidden" name="scope" value="<?= e($inc['scope']) ?>">
            <?php endif; ?>
            <label class="wkr-period-label" for="wkrPeriod">Period</label>
            <select class="form-select form-select-sm" name="period" id="wkrPeriod">
                <?php foreach (wkrPresets() as $pk => $pl): ?>
                <option value="<?= e($pk) ?>"<?= $period['key'] === $pk ? ' selected' : '' ?>><?= e($pl) ?></option>
                <?php endforeach; ?>
            </select>
            <span class="wkr-custom" id="wkrCustom"<?= $period['key'] === 'custom' ? '' : ' hidden' ?>>
                <input type="date" class="form-control form-control-sm" name="from" value="<?= e($period['from']) ?>" aria-label="From">
                <span class="wkr-to">to</span>
                <input type="date" class="form-control form-control-sm" name="to" value="<?= e($period['to']) ?>" aria-label="To">
                <button type="submit" class="btn btn-primary btn-sm">Apply</button>
            </span>
            <noscript><button type="submit" class="btn btn-primary btn-sm">Apply</button></noscript>
        </form>
    </section>

    <nav class="wkr-tabs" aria-label="Income report sections">
        <?php foreach ($allowedSubs as $sk => $sc):
            $on = $sk === $inc['sub'];
            $tParams = ['sub' => $sk];
            if (!empty($sc['has_scope'])) $tParams['scope'] = ($on && $inc['scope'] !== '') ? $inc['scope'] : 'cs';
            $headVal = $incHeads[$sk] ?? '';
        ?>
        <a class="wkr-tab<?= $on ? ' on' : '' ?>" href="<?= e($finRepUrl($tParams)) ?>"
           <?= $on ? 'aria-current="page"' : '' ?> title="<?= e($sc['title']) ?>">
            <span class="wkr-tab-ico"><i class="fa <?= e($sc['icon']) ?>" aria-hidden="true"></i></span>
            <span class="wkr-tab-text">
                <span class="wkr-tab-top">
                    <strong><?= e($sc['short']) ?></strong>
                    <?php if ($headVal !== ''): ?>
                    <span class="wkr-tab-n"><?= e($headVal) ?></span>
                    <?php endif; ?>
                </span>
                <em><?= e($sc['title']) ?></em>
            </span>
        </a>
        <?php endforeach; ?>
    </nav>

    <?php if (!empty($allowedSubs[$inc['sub']]['has_scope'])): ?>
    <section class="wk-card wkr-subbar" aria-label="Service type">
        <div class="wkr-subpills">
            <span class="wk-sub-note" style="font-weight:600;color:var(--wk-ink-2);padding:0 4px">
                <i class="fa <?= e($allowedSubs[$inc['sub']]['icon']) ?> me-1" aria-hidden="true"></i>
                <?= e($allowedSubs[$inc['sub']]['short']) ?> scope:
            </span>
        </div>
        <div class="wkr-scope-switch" role="group" aria-label="Service type">
            <?php foreach ($incScopes as $ck => $cv):
                $cOn = $inc['scope'] === $ck;
                $cnt = (int)($incHeads[$inc['sub'] . '_' . $ck] ?? 0);
            ?>
            <a class="wkr-scope-btn<?= $cOn ? ' on' : '' ?>"
               href="<?= e($finRepUrl(['sub' => $inc['sub'], 'scope' => $ck])) ?>"
               title="<?= e($cv['desc']) ?>">
                <i class="fa <?= $ck === 'internal' ? 'fa-warehouse' : 'fa-user-check' ?>" aria-hidden="true"></i>
                <span><?= e($cv['short']) ?></span>
                <span class="wkr-tab-n"><?= number_format($cnt) ?></span>
            </a>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if (!$R): ?>
    <section class="wk-card wkr-fail" role="alert">
        <i class="fa fa-triangle-exclamation" aria-hidden="true"></i>
        <div>
            <strong>This report could not be produced.</strong>
            <p>Nothing is shown rather than figures that might be wrong. Try again in a moment.</p>
        </div>
    </section>
    <?php else: ?>

    <section class="wk-card wkr-bar">
        <div class="wkr-bar-text">
            <h2><i class="fa <?= e($R['icon']) ?>" aria-hidden="true"></i><?= e($R['doc_title']) ?></h2>
            <p><strong><?= e($period['label']) ?></strong> · <?= e($R['blurb']) ?></p>
        </div>
        <div class="wkr-dl" role="group" aria-label="Download this report">
            <a class="wkr-btn wkr-btn-xlsx" href="<?= e($dl('xlsx')) ?>">
                <i class="fa fa-file-excel" aria-hidden="true"></i><span>Excel</span>
            </a>
            <a class="wkr-btn wkr-btn-pdf" href="<?= e($dl('pdf')) ?>">
                <i class="fa fa-file-pdf" aria-hidden="true"></i><span>PDF</span>
            </a>
        </div>
    </section>

    <div class="wkr-kpis" data-n="<?= count($R['kpis']) ?>" style="--n: <?= count($R['kpis']) ?>">
        <?php foreach ($R['kpis'] as $k): ?>
        <div class="wk-card wkr-kpi" style="--wkr-tone: <?= $toneVar[$k['tone'] ?? 'accent'] ?? 'var(--wk-blue)' ?>">
            <span class="wkr-kpi-label"><?= e($k['label']) ?></span>
            <?php $kv = wkrKpiFmt($k); ?>
            <span class="wkr-kpi-value"><?php if (str_starts_with($kv, 'KES ')): ?><small>KES</small><?= e(substr($kv, 4)) ?><?php else: ?><?= e($kv) ?><?php endif; ?></span>
            <?php if (!empty($k['note'])): ?><span class="wkr-kpi-note"><?= e($k['note']) ?></span><?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>

    <?php foreach ($R['groups'] as $g): ?>
    <div class="wkr-group">
        <?php foreach ($g as $s): ?>
        <div class="wkr-cell" style="flex: <?= (float)($s['span'] ?? 1) ?> 1 <?= (int)($s['min'] ?? 320) ?>px">
            <?php wkrSectionHtml($s); ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endforeach; ?>

    <?php
    $reg     = $R['register'];
    $hasRows = (bool)$reg['rows'];
    $vis     = array_keys(array_filter($reg['cols'], fn($c) => ($c['screen'] ?? true) !== false));
    ?>
    <section class="wk-card wk-panel wkr-panel wkr-register">
        <div class="wk-panel-head">
            <h2><i class="fa fa-list" aria-hidden="true"></i><?= e($reg['title']) ?></h2>
            <span class="wk-sub-note"><?= e($reg['aside']) ?> · <?= e($period['range']) ?></span>
        </div>
        <div class="wkr-reg-body">
            <div class="table-responsive">
                <table class="table table-hover mb-0 wkr-reg<?= $hasRows ? ' datatable' : '' ?>" data-auto-width="false">
                    <thead><tr>
                        <?php foreach ($vis as $ci): $c = $reg['cols'][$ci]; ?>
                        <th<?= wkrNumeric($c['type']) ? ' class="n"' : '' ?> scope="col"><?= e($c['label']) ?></th>
                        <?php endforeach; ?>
                    </tr></thead>
                    <tbody>
                    <?php if (!$hasRows): ?>
                        <tr><td colspan="<?= count($vis) ?>" class="wkr-empty"><?= e($reg['empty']) ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($reg['rows'] as $ri => $r): ?>
                        <tr><?php foreach ($vis as $ci) {
                            $c   = $reg['cols'][$ci];
                            $sub = implode(' · ', array_filter(
                                array_map(fn($k) => trim((string)($r[$k] ?? '')), $c['sub'] ?? []),
                                fn($x) => $x !== '' && $x !== '—'));
                            echo wkrCellHtml($r[$ci] ?? null, $c, false,
                                             $ci === $reg['href_col'] ? ($reg['hrefs'][$ri] ?? null) : null, $sub);
                        } ?></tr>
                    <?php endforeach; ?>
                    </tbody>
                    <?php if ($hasRows && !empty($reg['total'])): ?>
                    <tfoot><tr><?php foreach ($vis as $ci) echo wkrCellHtml($reg['total'][$ci] ?? null, $reg['cols'][$ci], true); ?></tr></tfoot>
                    <?php endif; ?>
                </table>
            </div>
            <?php if ($hasRows): ?>
            <p class="wkr-reg-foot">Totals are for the whole period. In the Excel download they follow whatever you filter.</p>
            <?php endif; ?>
        </div>
    </section>

    <section class="wkr-notes" aria-labelledby="wkrNotesH">
        <h3 id="wkrNotesH"><i class="fa fa-circle-info" aria-hidden="true"></i>About these figures</h3>
        <ul>
            <?php foreach ($R['notes'] as $n): ?><li><?= e($n) ?></li><?php endforeach; ?>
        </ul>
    </section>

    <?php endif; ?>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>

