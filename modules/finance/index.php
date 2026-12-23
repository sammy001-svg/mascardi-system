<?php
/**
 * The finance dashboard — styled with the Workshop dashboard architecture.
 *
 * Hero welcome -> 4 KPI tiles -> Needs Attention band ->
 * Row 1 (Collections vs Shortfall, Collection Calendar, Latest Payments) ->
 * Row 2 (Account Standings, Arrears Ageing, Quick Actions) ->
 * Row 3 (Top Credit Balances table).
 */

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_credit.php';
require_once __DIR__ . '/_shell.php';
require_once __DIR__ . '/_dash.php';
require_once __DIR__ . '/../../includes/images.php';
requireLogin();

(creditCanView() || canAccess('payments')) || die('Access denied.');
finEnterWorkspace();

$db = getDB();
creditMigrate($db);

$period = in_array(($_GET['p'] ?? ''), ['6', '12'], true) ? (int)$_GET['p'] : 12;

$due      = dashDueSoon($db, 7);
$overdue  = dashOverdue($db);
$got      = dashCollected($db);
$book     = dashOutstanding($db);
$months   = dashMonths($db, $period);
$ageing   = dashAgeing($db);
$standing = dashStanding($db);
$top      = dashTopClients($db, 8);
$attn     = dashAttention($db);
$recent   = dashRecentPayments($db, 5);

// Collection calendar for chosen month
$monthRaw = (string)($_GET['m'] ?? '');
$monthTs  = preg_match('/^\d{4}-\d{2}$/', $monthRaw) ? strtotime($monthRaw . '-01') : strtotime(date('Y-m-01'));
if (!$monthTs) $monthTs = strtotime(date('Y-m-01'));
$calFirst = date('Y-m-01', $monthTs);
$calLast  = date('Y-m-t', $monthTs);
$calDue   = dashCalendarDue($db, $calFirst, $calLast);

// Hero background stock photos (same verified reel logic as Workshop)
$heroRows = dashRows($db, "SELECT c.id, ci.file_path
                             FROM cars c
                             JOIN car_images ci ON ci.id = (SELECT ci2.id FROM car_images ci2
                                                             WHERE ci2.car_id = c.id
                                                          ORDER BY ci2.is_primary DESC, ci2.id ASC LIMIT 1)
                            WHERE COALESCE(c.status, '') NOT IN ('sold', 'archived')
                         ORDER BY c.id DESC
                            LIMIT 12");
$heroCars = [];
foreach ($heroRows as $r) {
    if (empty($r['file_path'])) continue;
    $size = @getimagesize(BASE_PATH . '/uploads/cars/' . $r['file_path']);
    if (!$size || (int)$size[0] < 640) continue;
    $heroCars[] = $r;
    if (count($heroCars) === 6) break;
}

// Top 4 KPI cards matching Workshop .wk-stats structure
$stats = [
    [
        'Due in next 7 days',
        $due['amount'],
        $due['count'] > 0
            ? [$due['count'] . ' inst.', 'flat', (int)$due['accounts'] . ' account(s) falling due']
            : null,
        'fa-calendar-day',
        't1',
        BASE_URL . '/modules/finance/month.php',
    ],
    [
        'Collected this month',
        $got['amount'],
        $got['delta'] !== null
            ? [($got['delta'] >= 0 ? '+' : '') . round($got['delta']) . '%', $got['delta'] >= 0 ? 'up' : 'down', 'against last month']
            : ($got['payments'] > 0 ? [$got['payments'] . ' paid', 'up', 'payments received this month'] : null),
        'fa-coins',
        't3',
        BASE_URL . '/modules/finance/month.php',
    ],
    [
        'Overdue credit',
        $overdue['amount'],
        $overdue['amount'] > 0.009
            ? [$overdue['accounts'] . ' acct' . ($overdue['accounts'] === 1 ? '' : 's'), 'down', 'worst ' . (int)$overdue['worst'] . ' days late']
            : ['Clear', 'up', 'no overdue instalments'],
        'fa-triangle-exclamation',
        't2',
        BASE_URL . '/modules/finance/receivables.php?year=all&standing=overdue',
    ],
    [
        'Still owed on credit',
        $book['amount'],
        $book['accounts'] > 0
            ? [(int)$book['accounts'] . ' live', 'flat', 'active credit agreements']
            : null,
        'fa-file-invoice-dollar',
        't4',
        BASE_URL . '/modules/finance/receivables.php',
    ],
];

// Standings donut data (slot 1..4/reserved tones)
$standOrder = [
    'on_schedule' => 1,
    'due_soon'    => 4,
    'overdue'     => 2,
    'legal'       => 3,
    'cleared'     => 3,
];
$standTotal = array_sum(array_column($standing, 'n'));
$ageTotal   = array_sum(array_column($ageing, 'amount'));
$monthColTotal = array_sum(array_column($months, 'collected')) + array_sum(array_column($months, 'owed'));

$quick = array_values(array_filter([
    canAccess('installments') ? ['Receivables book',   'fa-hand-holding-dollar', BASE_URL . '/modules/finance/receivables.php'] : null,
    canAccess('payments')     ? ['Record payment',     'fa-cash-register',       BASE_URL . '/modules/payments/add.php'] : null,
    canAccess('installments') ? ['Monthly collection', 'fa-calendar-check',      BASE_URL . '/modules/finance/month.php'] : null,
    (canAccess('payments') || canAccess('expenses'))
                              ? ['Company accounts',   'fa-building-columns',    BASE_URL . '/modules/finance/accounts.php'] : null,
]));

$pageTitle = 'Dashboard';
include __DIR__ . '/../../includes/header.php';
?>

<!-- ── Welcome Hero ────────────────────────────────────────────────────── -->
<section class="wk-hero<?= $heroCars ? ' has-reel' : '' ?>">
    <?php if ($heroCars): ?>
    <div class="wk-hero-reel" id="finReel" aria-hidden="true">
        <?php foreach ($heroCars as $i => $hc): $set = imgSrcset('cars', $hc['file_path']); ?>
        <div class="wk-hero-frame<?= $i === 0 ? ' on' : '' ?>">
            <img src="<?= BASE_URL ?>/uploads/cars/<?= e($hc['file_path']) ?>" alt=""
                 <?php if ($set): ?>srcset="<?= e($set) ?>" sizes="(max-width: 1100px) 100vw, 62vw"<?php endif; ?>
                 loading="<?= $i === 0 ? 'eager' : 'lazy' ?>" decoding="async">
        </div>
        <?php endforeach; ?>
    </div>
    <div class="wk-hero-veil" aria-hidden="true"></div>
    <?php endif; ?>

    <div class="wk-hero-text">
        <div class="k">Welcome to</div>
        <h1><?= e(getSetting('company_name', 'Mascardi')) ?> Finance</h1>
        <p>Every credit account, collection, and overdue balance &mdash; tracked from sale to settlement.</p>
        <?php if ($attn): ?>
        <a class="wk-hero-cta" href="#finAttn">
            <?= count($attn) === 1 ? 'One thing needs a look' : count($attn) . ' things need a look' ?>
            <i class="fa fa-arrow-down-long" aria-hidden="true"></i>
        </a>
        <?php else: ?>
        <a class="wk-hero-cta" href="<?= BASE_URL ?>/modules/finance/receivables.php">
            Open receivables book <i class="fa fa-arrow-right-long" aria-hidden="true"></i>
        </a>
        <?php endif; ?>
    </div>

    <?php if (!$heroCars): ?>
    <div class="wk-hero-art" aria-hidden="true">
        <svg viewBox="0 0 420 180" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle cx="330" cy="58" r="76" fill="currentColor" fill-opacity=".12"/>
            <circle cx="250" cy="138" r="52" fill="currentColor" fill-opacity=".08"/>
            <g stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
                <rect x="206" y="48" width="150" height="96" rx="12"/>
                <path d="M226 116 L256 88 L286 102 L332 66"/>
                <circle cx="332" cy="66" r="5"/>
                <path d="M226 128 H336"/>
            </g>
        </svg>
    </div>
    <?php endif; ?>
</section>

<!-- ── Top 4 KPI Tiles ─────────────────────────────────────────────────── -->
<div class="wk-grid wk-stats">
<?php foreach ($stats as [$label, $value, $chip, $icon, $tone, $href]): ?>
    <a class="wk-card wk-stat" href="<?= e($href) ?>" title="<?= e(money((float)$value)) ?>">
        <span class="wk-stat-ico <?= e($tone) ?>"><i class="fa <?= $icon ?>" aria-hidden="true"></i></span>
        <span class="wk-stat-body">
            <span class="wk-stat-top">
                <span class="wk-stat-value wk-stat-value-sm"><small>KES</small><?= e(str_replace('KES ', '', dashShort((float)$value))) ?></span>
                <?php if ($chip): [$chipText, $chipTone, $chipWhy] = $chip; ?>
                <span class="wk-delta <?= e($chipTone) ?>" title="<?= e($chipWhy) ?>">
                    <?php if ($chipTone !== 'flat'): ?><i class="fa fa-arrow-<?= $chipTone === 'up' ? 'up' : 'down' ?>" aria-hidden="true"></i><?php endif; ?>
                    <?= e($chipText) ?>
                </span>
                <?php endif; ?>
            </span>
            <span class="wk-stat-label"><?= e($label) ?></span>
        </span>
    </a>
<?php endforeach; ?>
</div>

<!-- ── Needs Attention ─────────────────────────────────────────────────── -->
<section class="wk-card wk-attn<?= $attn ? '' : ' clear' ?>" id="finAttn">
    <div class="wk-attn-head">
        <h2><i class="fa <?= $attn ? 'fa-bell' : 'fa-circle-check' ?>" aria-hidden="true"></i>Needs attention</h2>
        <?php if ($attn): ?>
        <span class="wk-attn-n"><?= count($attn) ?></span>
        <?php endif; ?>
    </div>
    <?php if ($attn): ?>
    <div class="wk-attn-list">
    <?php foreach ($attn as [$n, $ico, $tone, $say, $url]): ?>
        <a class="wk-attn-row t-<?= e($tone) ?>" href="<?= e($url) ?>">
            <span class="ic"><i class="fa <?= $ico ?>" aria-hidden="true"></i></span>
            <span class="tx"><strong><?= number_format($n) ?></strong> <?= e($say) ?></span>
            <i class="fa fa-chevron-right go" aria-hidden="true"></i>
        </a>
    <?php endforeach; ?>
    </div>
    <?php else: ?>
    <p class="wk-attn-clear">Nothing is overdue, unconfirmed or falling behind.</p>
    <?php endif; ?>
</section>

<!-- ── Row One: Monthly Collections + Calendar + Latest Payments ───────── -->
<div class="wk-grid wk-row-a">

    <!-- Monthly Collections & Shortfall -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-chart-column" aria-hidden="true"></i>Collected vs still owed</h2>
            <div class="wk-key">
                <span><i style="background:var(--wk-s1)"></i>Collected</span>
                <span><i style="background:var(--wk-s2)"></i>Still owed</span>
            </div>
            <div class="wk-panel-tools">
                <form method="get" style="margin:0">
                    <?php if ($monthRaw !== ''): ?><input type="hidden" name="m" value="<?= e($monthRaw) ?>"><?php endif; ?>
                    <select class="wk-pill" name="p" onchange="this.form.submit()" aria-label="Period">
                        <option value="12"<?= $period === 12 ? ' selected' : '' ?>>Last 12 months</option>
                        <option value="6"<?= $period === 6 ? ' selected' : '' ?>>Last 6 months</option>
                    </select>
                </form>
                <?php if ($monthColTotal > 0): ?>
                <button class="wk-pill" type="button" data-tv="tvFinMonths" aria-expanded="false">Table</button>
                <?php endif; ?>
            </div>
        </div>
        <div class="wk-panel-body">
            <?php if ($monthColTotal > 0): ?>
            <div class="wk-plot"><canvas id="finMonths" aria-label="Monthly collected vs still owed" role="img"></canvas></div>
            <div class="wk-table-view" id="tvFinMonths" hidden>
                <table class="wk-tv">
                    <caption class="visually-hidden">Monthly collections and shortfalls</caption>
                    <thead><tr><th>Month</th><th class="n">Collected</th><th class="n">Still owed</th></tr></thead>
                    <tbody>
                    <?php foreach ($months as $m): ?>
                        <tr>
                            <td><?= e($m['label']) ?></td>
                            <td class="n"><?= number_format($m['collected']) ?></td>
                            <td class="n"><?= number_format($m['owed']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-chart-column" aria-hidden="true"></i>
                <div>No credit collections or scheduled dues in this window yet.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Collection Calendar -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-calendar-days" aria-hidden="true"></i>Due schedule</h2>
            <div class="wk-panel-tools">
                <a class="wk-link" href="<?= BASE_URL ?>/modules/finance/month.php?m=<?= date('Y-m', $monthTs) ?>">Month view</a>
            </div>
        </div>
        <div class="wk-panel-body">
            <?php
            $prevM = date('Y-m', strtotime($calFirst . ' -1 month'));
            $nextM = date('Y-m', strtotime($calFirst . ' +1 month'));
            $mYm   = date('Y-m', $monthTs);
            ?>
            <div class="wk-cal-head">
                <strong><?= date('F Y', $monthTs) ?></strong>
                <span class="wk-cal-nav">
                    <a href="?m=<?= $prevM ?>&amp;p=<?= $period ?>" aria-label="Previous month"><i class="fa fa-chevron-left" aria-hidden="true"></i></a>
                    <a href="?m=<?= $nextM ?>&amp;p=<?= $period ?>" aria-label="Next month"><i class="fa fa-chevron-right" aria-hidden="true"></i></a>
                </span>
            </div>
            <table class="wk-cal">
                <thead><tr><?php foreach (['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $dn): ?><th scope="col"><?= $dn ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php
                $lead  = (int)date('w', strtotime($calFirst));
                $total = (int)date('t', $monthTs);
                $cell  = 0;
                echo '<tr>';
                for ($x = 0; $x < $lead; $x++) { echo '<td><span class="d out"></span></td>'; $cell++; }
                for ($day = 1; $day <= $total; $day++) {
                    $iso   = date('Y-m-', $monthTs) . str_pad((string)$day, 2, '0', STR_PAD_LEFT);
                    $isDay = $iso === date('Y-m-d');
                    $n     = (int)($calDue[$iso] ?? 0);
                    $cls   = 'd' . ($isDay ? ' today' : '');
                    $title = $n > 0 ? $n . ' instalment' . ($n === 1 ? '' : 's') . ' falling due on ' . date('j M', strtotime($iso)) : '';
                    if ($n > 0) {
                        printf('<td><a class="%s" href="%s/modules/finance/month.php?m=%s" title="%s">%d<span class="bk"></span></a></td>',
                               $cls, BASE_URL, $mYm, e($title), $day);
                    } else {
                        printf('<td><span class="%s">%d</span></td>', $cls, $day);
                    }
                    $cell++;
                    if ($cell % 7 === 0 && $day < $total) echo '</tr><tr>';
                }
                while ($cell % 7 !== 0) { echo '<td><span class="d out"></span></td>'; $cell++; }
                echo '</tr>';
                ?>
                </tbody>
            </table>
            <div class="wk-cal-key"><span class="bk"></span> a day with instalments due</div>
        </div>
    </section>

    <!-- Latest Collections Feed -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-clock-rotate-left" aria-hidden="true"></i>Latest collections</h2>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= BASE_URL ?>/modules/finance/month.php">See all</a></div>
        </div>
        <div class="wk-panel-body">
            <?php if ($recent): ?>
            <div class="wk-feed">
            <?php foreach ($recent as $r):
                $meth = strtoupper((string)($r['method'] ?: 'Credit'));
                $sub  = implode(' · ', array_filter([$r['receipt_number'] ?? '', $r['reg_ref'] ?? '']));
            ?>
                <a class="wk-feed-row" href="<?= BASE_URL ?>/modules/finance/account.php?id=<?= (int)$r['agreement_id'] ?>">
                    <span class="wk-feed-ico"><i class="fa fa-coins" aria-hidden="true"></i></span>
                    <span class="wk-feed-main">
                        <strong><?= e((string)($r['buyer'] ?: 'Unnamed')) ?></strong>
                        <span><?= e($sub ?: $meth) ?></span>
                    </span>
                    <span class="wk-feed-side">
                        <span class="wk-chip wk-chip-good">KES <?= number_format((float)$r['amount']) ?></span>
                        <span class="ago"><?= e(dashAgo($r['paid_on'] ?: $r['created_at'])) ?></span>
                    </span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-coins" aria-hidden="true"></i>
                <div>No credit payments recorded yet.</div></div>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- ── Row Two: Account Standings + Arrears Ageing + Quick Links ───────── -->
<div class="wk-grid wk-row-b" style="margin-bottom:18px">

    <!-- Account Standings Donut -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-chart-pie" aria-hidden="true"></i>Account standings</h2>
            <?php if ($standTotal > 0): ?>
            <div class="wk-panel-tools"><button class="wk-pill" type="button" data-tv="tvFinStand" aria-expanded="false">Table</button></div>
            <?php endif; ?>
        </div>
        <div class="wk-panel-body">
            <?php if ($standTotal > 0): ?>
            <div class="wk-donut-wrap">
                <div class="wk-donut">
                    <canvas id="finDonut" aria-label="Credit accounts by standing" role="img"></canvas>
                    <div class="wk-donut-centre"><strong><?= number_format($standTotal) ?></strong><span>accounts</span></div>
                </div>
                <div class="wk-legend">
                <?php $si = 0; foreach ($standing as $sk => $sb):
                    $slot = ($si++ % 4) + 1;
                    $pc = $standTotal ? round($sb['n'] / $standTotal * 100) : 0;
                    $stUrl = BASE_URL . '/modules/finance/receivables.php?year=all&standing=' . urlencode($sk);
                ?>
                    <a class="wk-legend-row" href="<?= e($stUrl) ?>">
                        <span class="sw" style="background:var(--wk-s<?= $slot ?>)"></span>
                        <span class="nm"><?= e($sb['label']) ?></span>
                        <span class="vl"><?= (int)$sb['n'] ?></span>
                        <span class="pc"><?= $pc ?>%</span>
                    </a>
                <?php endforeach; ?>
                </div>
            </div>
            <div class="wk-table-view" id="tvFinStand" hidden>
                <table class="wk-tv">
                    <caption class="visually-hidden">Credit accounts by standing</caption>
                    <thead><tr><th>Standing</th><th class="n">Accounts</th><th class="n">Share</th></tr></thead>
                    <tbody>
                    <?php $si = 0; foreach ($standing as $sb): $slot = ($si++ % 4) + 1; ?>
                        <tr>
                            <td><span class="sw" style="background:var(--wk-s<?= $slot ?>)"></span><?= e($sb['label']) ?></td>
                            <td class="n"><?= (int)$sb['n'] ?></td>
                            <td class="n"><?= $standTotal ? round($sb['n'] / $standTotal * 100) : 0 ?>%</td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-chart-pie" aria-hidden="true"></i>
                <div>No credit agreements recorded yet.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Arrears Ageing Bar -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-hourglass-half" aria-hidden="true"></i>How late arrears are</h2>
            <?php if ($ageTotal > 0): ?>
            <div class="wk-panel-tools">
                <button class="wk-pill" type="button" data-tv="tvFinAge" aria-expanded="false">Table</button>
            </div>
            <?php endif; ?>
        </div>
        <div class="wk-panel-body">
            <?php if ($ageTotal > 0): ?>
            <div class="wk-plot"><canvas id="finAgeBar" aria-label="Overdue arrears by age band" role="img"></canvas></div>
            <div class="wk-table-view" id="tvFinAge" hidden>
                <table class="wk-tv">
                    <caption class="visually-hidden">Overdue arrears by age band</caption>
                    <thead><tr><th>Age band</th><th class="n">Instalments</th><th class="n">Amount (KES)</th></tr></thead>
                    <tbody>
                    <?php foreach ($ageing as $ab): ?>
                        <tr>
                            <td><?= e($ab['label']) ?></td>
                            <td class="n"><?= (int)$ab['count'] ?></td>
                            <td class="n"><?= number_format((float)$ab['amount']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-circle-check" aria-hidden="true"></i>
                <div>Nothing is overdue across the credit book.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Quick Links -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head"><h2><i class="fa fa-bolt" aria-hidden="true"></i>Start something</h2></div>
        <div class="wk-panel-body">
            <?php if ($quick): ?>
            <div class="wk-quick">
            <?php foreach ($quick as [$lbl, $ico, $url]): ?>
                <a href="<?= e($url) ?>"><i class="fa <?= $ico ?>" aria-hidden="true"></i><?= e($lbl) ?></a>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-lock" aria-hidden="true"></i><div>Nothing here is open to your account.</div></div>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- ── Row Three: Largest Balances ─────────────────────────────────────── -->
<section class="wk-card wk-panel">
    <div class="wk-panel-head">
        <h2><i class="fa fa-ranking-star" aria-hidden="true"></i>Credit clients who owe the most</h2>
        <div class="wk-panel-tools">
            <a class="wk-link" href="<?= BASE_URL ?>/modules/finance/receivables.php">Open receivables book &rarr;</a>
        </div>
    </div>
    <div class="wk-panel-body">
        <?php if ($top): ?>
        <div class="table-responsive">
            <table class="wk-tv">
                <thead>
                    <tr>
                        <th>Client / Reference</th>
                        <th class="n">Still owed (KES)</th>
                        <th class="n">Of which overdue</th>
                        <th class="n"></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($top as $r): ?>
                    <tr>
                        <td><strong><?= e((string)$r['name']) ?></strong></td>
                        <td class="n"><?= number_format((float)$r['owed'], 2) ?></td>
                        <td class="n">
                            <?php if ((float)$r['overdue'] > 0.009): ?>
                            <span class="wk-chip wk-chip-critical">KES <?= number_format((float)$r['overdue']) ?></span>
                            <?php else: ?>&mdash;<?php endif; ?>
                        </td>
                        <td class="n">
                            <a class="wk-link" href="<?= BASE_URL ?>/modules/finance/account.php?id=<?= (int)$r['id'] ?>">Open &rarr;</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="wk-empty"><i class="fa fa-file-contract" aria-hidden="true"></i>
            <div>No active credit balances at the moment.</div></div>
        <?php endif; ?>
    </div>
</section>

<script>
(function () {
    'use strict';
    var reel = document.getElementById('finReel');
    var frames = reel ? [].slice.call(reel.children) : [];
    if (frames.length > 1 && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        var at = 0, timer = null;
        var step = function () {
            var from = frames[at];
            at = (at + 1) % frames.length;
            var to = frames[at];
            from.classList.remove('on');
            from.classList.add('out');
            to.classList.add('on');
            window.setTimeout(function () { from.classList.remove('out'); }, 1300);
        };
        var start = function () { if (!timer) timer = window.setInterval(step, 6500); };
        var stop  = function () { window.clearInterval(timer); timer = null; };
        document.addEventListener('visibilitychange', function () {
            document.hidden ? stop() : start();
        });
        if (!document.hidden) start();
    }
}());
</script>

<script src="<?= BASE_URL ?>/assets/vendor/chartjs/chart.umd.min.js?v=4.4.0"></script>
<script>
(function () {
    'use strict';
    if (!window.Chart) return;
    function palette() {
        var css = getComputedStyle(document.body);
        var tok = function (n) { return css.getPropertyValue(n).trim(); };
        return {
            S: [tok('--wk-s1'), tok('--wk-s2'), tok('--wk-s3'), tok('--wk-s4')],
            ink2: tok('--wk-ink-2'), grid: tok('--wk-grid'), axis: tok('--wk-axis'),
            surface: tok('--wk-surface'), fill: tok('--wk-area'),
            tipBg: tok('--wk-tip-bg')
        };
    }
    var P = palette();
    var charts = [];

    function shortKes(v) {
        var a = Math.abs(v), s = v < 0 ? '-' : '';
        if (a >= 1e6) return s + (a / 1e6).toFixed(a >= 1e7 ? 0 : 1).replace(/\.0$/, '') + 'M';
        if (a >= 1e3) return s + Math.round(a / 1e3) + 'K';
        return s + Math.round(a);
    }

    Chart.defaults.color = P.ink2;
    Chart.defaults.font.family = "'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif";
    Chart.defaults.font.size = 11;
    Chart.defaults.animation = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? false : { duration: 420 };

    var tip = {
        backgroundColor: P.tipBg, padding: 10, cornerRadius: 8, displayColors: true,
        boxWidth: 8, boxHeight: 8, boxPadding: 4, titleFont: { weight: '600' },
        callbacks: {
            label: function (ctx) {
                var val = ctx.parsed && typeof ctx.parsed.y === 'number' ? ctx.parsed.y : ctx.parsed;
                if (ctx.chart.config.type === 'doughnut') return ctx.label + ': ' + val + ' account(s)';
                return ctx.dataset.label + ': KES ' + Math.round(val).toLocaleString();
            }
        }
    };
    var gridX = { display: false, drawBorder: false };
    var gridY = { color: P.grid, drawBorder: false, drawTicks: false };

    var mData = <?= json_encode($months, JSON_UNESCAPED_UNICODE) ?>;
    var elM = document.getElementById('finMonths');
    if (elM && mData.length) {
        charts.push(new Chart(elM, {
            type: 'bar',
            data: {
                labels: mData.map(function (x) { return x.label; }),
                datasets: [
                    { label: 'Collected',  data: mData.map(function (x) { return x.collected; }),
                      backgroundColor: P.S[0], borderRadius: 4, borderSkipped: 'bottom', maxBarThickness: 16 },
                    { label: 'Still owed', data: mData.map(function (x) { return x.owed; }),
                      backgroundColor: P.S[1], borderRadius: 4, borderSkipped: 'bottom', maxBarThickness: 16 }
                ]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false }, tooltip: tip },
                scales: {
                    x: { grid: gridX, border: { color: P.axis } },
                    y: { beginAtZero: true, grid: gridY, border: { display: false },
                         ticks: { padding: 6, callback: function (v) { return shortKes(v); } } }
                }
            }
        }));
    }

    var stData = <?= json_encode(array_values($standing), JSON_UNESCAPED_UNICODE) ?>;
    var elD = document.getElementById('finDonut');
    if (elD && stData.length) {
        charts.push(new Chart(elD, {
            type: 'doughnut',
            data: {
                labels: stData.map(function (x) { return x.label; }),
                datasets: [{
                    data: stData.map(function (x) { return x.n; }),
                    backgroundColor: stData.map(function (_, idx) { return P.S[idx % P.S.length]; }),
                    borderColor: P.surface, borderWidth: 2, hoverOffset: 4
                }]
            },
            options: {
                responsive: true, maintainAspectRatio: false, cutout: '68%',
                plugins: { legend: { display: false }, tooltip: tip }
            }
        }));
    }

    var ageData = <?= json_encode($ageing, JSON_UNESCAPED_UNICODE) ?>;
    var elA = document.getElementById('finAgeBar');
    if (elA && ageData.length) {
        charts.push(new Chart(elA, {
            type: 'bar',
            data: {
                labels: ageData.map(function (x) { return x.label; }),
                datasets: [{
                    label: 'Overdue (KES)',
                    data: ageData.map(function (x) { return x.amount; }),
                    backgroundColor: P.S[1],
                    borderRadius: 6, borderSkipped: 'bottom', maxBarThickness: 28
                }]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false }, tooltip: tip },
                scales: {
                    x: { grid: gridX, border: { color: P.axis } },
                    y: { beginAtZero: true, grid: gridY, border: { display: false },
                         ticks: { padding: 6, callback: function (v) { return shortKes(v); } } }
                }
            }
        }));
    }

    function paint() {
        P = palette();
        Chart.defaults.color = P.ink2;
        charts.forEach(function (c) {
            c.options.plugins.tooltip.backgroundColor = P.tipBg;
            if (c.config.type === 'doughnut') {
                c.data.datasets[0].backgroundColor = c.data.datasets[0].data.map(function (_, i) { return P.S[i % P.S.length]; });
                c.data.datasets[0].borderColor = P.surface;
            } else {
                c.data.datasets.forEach(function (d, i) { d.backgroundColor = i === 0 && c.canvas.id === 'finAgeBar' ? P.S[1] : P.S[i % P.S.length]; });
            }
            if (c.options.scales) {
                if (c.options.scales.x) c.options.scales.x.border = { color: P.axis };
                if (c.options.scales.y) c.options.scales.y.grid.color = P.grid;
            }
            c.update('none');
        });
    }

    new MutationObserver(paint).observe(document.documentElement, {
        attributes: true, attributeFilter: ['data-theme']
    });

    [].forEach.call(document.querySelectorAll('[data-tv]'), function (btn) {
        btn.addEventListener('click', function () {
            var view = document.getElementById(btn.getAttribute('data-tv'));
            if (!view) return;
            var plot = view.parentNode.querySelector('.wk-plot, .wk-donut-wrap');
            var show = view.hidden;
            view.hidden = !show;
            if (plot) plot.style.display = show ? 'none' : '';
            btn.setAttribute('aria-expanded', show ? 'true' : 'false');
            btn.textContent = show ? 'Chart' : 'Table';
        });
    });
}());
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
