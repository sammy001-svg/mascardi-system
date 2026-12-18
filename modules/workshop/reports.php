<?php
/**
 * Workshop reports.
 *
 * Five reports and nothing else: the four checks the floor carries out (VIP,
 * PDI, MQC, CS) and the workshop's income. Each can be read here and taken
 * away as an Excel workbook or a PDF, and all three are drawn from the same
 * build in _reports.php, so what is downloaded is exactly what is on screen.
 *
 * This replaces the old workshop tab of the company reports, which mixed
 * mechanic league tables and parts usage under the company's own report
 * navigation (Financial, Sales, CRM and the rest). None of that was the
 * workshop's business, and none of it could be downloaded.
 *
 * Each report follows its own module's access (assessments for the four
 * checks, invoices for income), so somebody who cannot open invoices does not
 * see the workshop's money here either.
 */

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_reports.php';
requireLogin();

$allowed = (canAccess('jobs') && canAccess('reports')) ? wkrAllowed() : [];
if (!$allowed) {
    setFlash('error', 'The workshop reports are not open to your account.');
    redirect(BASE_URL . '/index.php');
}
// Opening the workshop's reports is opening the workshop.
wkEnterWorkspace();

$db     = getDB();
$key    = (string)($_GET['report'] ?? '');
if (!isset($allowed[$key])) $key = (string)array_key_first($allowed);
$period = wkrPeriod($db, $_GET);
$heads  = wkrHeadlines($db, $period);

$R = null;
try {
    $R = wkrBuild($db, $key, $period);
} catch (\Throwable $e) {
    error_log('workshop report ' . $key . ': ' . $e->getMessage());
}

$pageTitle = 'Workshop Reports';
$dl = fn(string $format) => BASE_URL . '/modules/workshop/report_export.php?'
      . http_build_query(array_merge(['report' => $key], $period['query'], ['format' => $format]));

/** One table cell, formatted for the screen. */
function wkrCellHtml($v, array $col, bool $total = false, ?string $href = null, string $sub = ''): string
{
    $type = $col['type'];
    $num  = wkrNumeric($type);
    if ($total && ($v === null || $v === '')) return '<td' . ($num ? ' class="n"' : '') . '></td>';

    if ($type === 'chip' && is_array($v)) {
        $html = '<span class="wk-chip wk-chip-' . e($v['tone'] ?? 'mute') . '">' . e($v['t'] ?? '') . '</span>';
        return '<td>' . $html . '</td>';
    }
    $text = e(wkrFmt($v, $type));
    if ($href !== null) $text = '<a href="' . e($href) . '">' . $text . '</a>';
    if ($sub !== '') $text .= '<span class="wkr-sub">' . e($sub) . '</span>';

    // DataTables sorts on data-order: the raw date or number, not the words.
    $order = '';
    if (!$total && ($type === 'date' || $num)) {
        $order = ' data-order="' . e($v === null || $v === '' ? ($num ? '-1' : '') : (string)$v) . '"';
    }
    if ($type === 'pct' && !$total && $v !== null && !empty($col['bar'])) {
        $w = max(0, min(100, (float)$v * 100));
        $text = '<span class="wkr-share"><i style="width:' . round($w, 1) . '%"></i></span>' . $text;
    }
    // Names may wrap; dates, references, figures and short labels never do.
    $cls = $num ? ' class="n"'
         : ($type === 'text' && $href === null && ($col['wrap'] ?? true) ? ' class="tx"' : '');
    return '<td' . $cls . $order . '>' . $text . '</td>';
}

/** A short breakdown table. */
function wkrSectionHtml(array $s): void
{
    // A bar beside the first share in a table and nowhere else: one picture of
    // the proportions, not a column of them competing for the same width.
    $cols = $s['cols'];
    foreach ($cols as &$c) { if ($c['type'] === 'pct') { $c['bar'] = true; break; } }
    unset($c);
    ?>
    <section class="wk-card wk-panel wkr-panel">
        <div class="wk-panel-head">
            <h2><?= e($s['title']) ?></h2>
            <?php if (!empty($s['aside'])): ?><span class="wk-sub-note"><?= e($s['aside']) ?></span><?php endif; ?>
        </div>
        <div class="wkr-tw">
            <table class="wk-tv wkr-t">
                <thead><tr>
                    <?php foreach ($cols as $c): ?>
                    <th<?= wkrNumeric($c['type']) ? ' class="n"' : '' ?> scope="col"><?= e($c['label']) ?></th>
                    <?php endforeach; ?>
                </tr></thead>
                <tbody>
                <?php if (!$s['rows']): ?>
                    <tr><td colspan="<?= count($cols) ?>" class="wkr-empty"><?= e($s['empty'] ?? 'Nothing recorded in this period.') ?></td></tr>
                <?php endif; ?>
                <?php foreach ($s['rows'] as $r): ?>
                    <tr><?php foreach ($cols as $i => $c) echo wkrCellHtml($r[$i] ?? null, $c); ?></tr>
                <?php endforeach; ?>
                </tbody>
                <?php if (!empty($s['total'])): ?>
                <tfoot><tr><?php foreach ($cols as $i => $c) echo wkrCellHtml($s['total'][$i] ?? null, $c, true); ?></tr></tfoot>
                <?php endif; ?>
            </table>
        </div>
    </section>
    <?php
}

$toneVar = [
    'accent' => 'var(--wk-blue)', 'good' => 'var(--wk-good)', 'warn' => 'var(--wk-warn)',
    'serious' => 'var(--wk-serious)', 'critical' => 'var(--wk-critical)', 'info' => 'var(--wk-s1)',
    'mute' => 'var(--wk-ink-3)',
];

$extraJs = <<<'JS'
<script>
(function () {
    'use strict';
    /* A preset applies the moment it is chosen. A custom range needs two dates
       first, so choosing it only reveals the date fields and the button. */
    /* On a phone the switcher is a row to swipe along. Start it at the report
       being shown, not at the first one, so it is clear which report this is. */
    var strip = document.querySelector('.wkr-tabs');
    var onTab = strip && strip.querySelector('.wkr-tab.on');
    if (onTab && strip.scrollWidth > strip.clientWidth) {
        strip.scrollLeft = Math.max(0, onTab.offsetLeft - strip.offsetLeft - 14);
    }

    var sel = document.getElementById('wkrPeriod');
    var custom = document.getElementById('wkrCustom');
    if (!sel || !custom) return;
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
}());
</script>
JS;

include __DIR__ . '/../../includes/header.php';
?>
<div class="wkr">

    <section class="wk-card wkr-head">
        <div class="wkr-head-text">
            <h1>Workshop reports</h1>
            <p>The four checks and the money the workshop brings in, for any period, ready to download as Excel or PDF.</p>
        </div>
        <form class="wkr-period" method="get" action="">
            <input type="hidden" name="report" value="<?= e($key) ?>">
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

    <nav class="wkr-tabs" aria-label="Reports">
        <?php foreach ($allowed as $rk => $rc): $on = $rk === $key; ?>
        <a class="wkr-tab<?= $on ? ' on' : '' ?>" href="<?= e('?' . http_build_query(array_merge(['report' => $rk], $period['query']))) ?>"
           <?= $on ? 'aria-current="page"' : '' ?> title="<?= e($rc['title']) ?>">
            <span class="wkr-tab-ico"><i class="fa <?= e($rc['icon']) ?>" aria-hidden="true"></i></span>
            <span class="wkr-tab-text">
                <span class="wkr-tab-top">
                    <strong><?= e($rc['short']) ?></strong>
                    <?php if (($heads[$rk] ?? '') !== ''): ?>
                    <span class="wkr-tab-n"><?= e($heads[$rk]) ?></span>
                    <?php endif; ?>
                </span>
                <em><?= e($rc['title']) ?></em>
            </span>
        </a>
        <?php endforeach; ?>
    </nav>

    <?php if (!$R): ?>
    <section class="wk-card wkr-fail" role="alert">
        <i class="fa fa-triangle-exclamation" aria-hidden="true"></i>
        <div>
            <strong>This report could not be produced.</strong>
            <p>Nothing is shown rather than figures that might be wrong. Try again in a moment; if it keeps happening,
               let the system administrator know which report and period you asked for.</p>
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

    <?php /* Panels share a row by their span, and each keeps the width its
             figures need: when the row runs out of room the next panel moves
             down to a row of its own instead of squeezing its columns. */ ?>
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
    // The columns the page shows. A few fold under the vehicle instead (see
    // 'sub'); the downloads still carry every one of them separately.
    $vis = array_keys(array_filter($reg['cols'], fn($c) => ($c['screen'] ?? true) !== false));
    ?>
    <section class="wk-card wk-panel wkr-panel wkr-register">
        <div class="wk-panel-head">
            <h2><i class="fa fa-list" aria-hidden="true"></i><?= e($reg['title']) ?></h2>
            <span class="wk-sub-note"><?= e($reg['aside']) ?> · <?= e($period['range']) ?></span>
        </div>
        <div class="wkr-reg-body">
            <div class="table-responsive">
                <?php /* data-auto-width: DataTables otherwise fixes every column's
                         width from a measuring pass before the wrapping rules
                         apply, and the register comes out a column too wide. */ ?>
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
