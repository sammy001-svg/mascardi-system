<?php
/**
 * The Inventory dashboard: the portal's front door.
 *
 * What the company is holding and what needs doing about it: how much stock
 * there is and what it is worth, how long it has been standing, what came in
 * and went out, which parts are running out, and which papers are lapsing.
 * Every number is a count of real rows; a panel with nothing to show says so.
 *
 * Opening it steps an administrator into the Inventory portal, menu and all,
 * until "Back to the main system". Figures come from _dash_data.php.
 */

require_once __DIR__ . '/../../includes/functions.php';
// All the portals' rules, so "which interface is this?" is answered the same
// way here, before the header, as it is in the header.
require_once __DIR__ . '/../workshop/_shell.php';
require_once __DIR__ . '/../finance/_shell.php';
require_once __DIR__ . '/../crm/_shell.php';
require_once __DIR__ . '/_shell.php';
requireLogin();

if (!canAccess('cars') && !canAccess('inventory')) {
    ivpLeaveWorkspace();
    setFlash('error', 'Inventory is not open to your account.');
    redirect(BASE_URL . '/index.php');
}

ivpEnterWorkspace();                 // the administration tier only; nobody else is taken in
$ivpLookOutsidePortal = true;        // anyone else who opens it gets the same panels in their own frame

require_once __DIR__ . '/_dash_data.php';
require_once BASE_PATH . '/includes/images.php';

$db     = getDB();
$me     = authUser();
$months = (string)($_GET['p'] ?? '') === '12' ? 12 : 6;
$D      = ivpDashData($db, $months);
$photos = ivpdHeroPhotos($db);
$b      = BASE_URL;
$inPortal = ivpChromeActive();

/* ── What needs a person ─────────────────────────────────────────────────── */
$A = $D['attn'];
$attn = [];
$add = function (int $n, string $ico, string $tone, string $one, string $many, string $url, bool $may = true) use (&$attn) {
    if ($n < 1 || !$may) return;
    $attn[] = [number_format($n), $ico, $tone, $n === 1 ? $one : $many, $url];
};
$add($A['partsOut'], 'fa-box-open', 'critical', 'part has run out completely', 'parts have run out completely',
     $b . '/modules/inventory/reorder.php', canAccess('inventory'));
$add($A['docsExpired'], 'fa-file-circle-exclamation', 'critical', 'vehicle document has expired', 'vehicle documents have expired',
     $b . '/modules/car_documents/index.php', canAccess('car_documents'));
$add($A['aged90'], 'fa-hourglass-end', 'serious', 'vehicle has stood more than 90 days', 'vehicles have stood more than 90 days',
     $b . '/modules/cars/index.php', canAccess('cars'));
$add($A['partsLow'], 'fa-arrow-trend-down', 'serious', 'part is at its reorder level', 'parts are at their reorder level',
     $b . '/modules/inventory/reorder.php', canAccess('inventory'));
$add($A['docsSoon'], 'fa-file-contract', 'warn', 'document expires within 30 days', 'documents expire within 30 days',
     $b . '/modules/car_documents/index.php', canAccess('car_documents'));
$add($A['noPhoto'], 'fa-camera', 'warn', 'vehicle in stock has no photographs', 'vehicles in stock have no photographs',
     $b . '/modules/cars/index.php', canAccess('cars'));
$add($A['unpriced'], 'fa-tag', 'warn', 'vehicle in stock has no asking price', 'vehicles in stock have no asking price',
     $b . '/modules/cars/index.php', canAccess('cars'));
$add($A['staleDelivered'], 'fa-truck-ramp-box', 'info', 'delivered vehicle is still listed as stock', 'delivered vehicles are still listed as stock',
     $b . '/modules/cars/index.php?section=inventory', canAccess('cars'));
$add($A['pendingRes'], 'fa-hourglass-half', 'info', 'reservation is waiting for approval', 'reservations are waiting for approval',
     $b . '/modules/reservations/index.php', in_array(authRole(), ['admin', 'super_admin'], true));
$add($A['inTransit'], 'fa-ship', 'info', 'vehicle is still in transit', 'vehicles are still in transit',
     $b . '/modules/cars/index.php', canAccess('cars'));

$quick = array_slice(array_values(array_filter([
    canWrite('cars')      ? ['Add a vehicle',  'fa-car-side',      $b . '/modules/cars/add.php'] : null,
    canWrite('inventory') ? ['Add a part',     'fa-box',           $b . '/modules/inventory/add.php'] : null,
    canAccess('inventory')? ['Reorder parts',  'fa-cart-flatbed',  $b . '/modules/inventory/reorder.php'] : null,
    canWrite('suppliers') ? ['Add a supplier', 'fa-truck-field',   $b . '/modules/suppliers/add.php'] : null,
    canAccess('car_documents') ? ['Car documents', 'fa-folder-open', $b . '/modules/car_documents/index.php'] : null,
    canAccess('cars')     ? ['Vehicle stock',  'fa-warehouse',     $b . '/modules/cars/index.php'] : null,
])), 0, 6);

$hour     = (int)$D['now']->format('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$first    = trim(explode(' ', trim((string)$me['name']))[0] ?? '') ?: 'there';
$ageMax   = max(1, ...array_column($D['age'], 'n'));
$locMax   = max(1, ...array_map('intval', array_column($D['byLocation'], 'n') ?: [0]));

$pageTitle = 'Dashboard';
include __DIR__ . '/../../includes/header.php';
?>
<div class="ivp-dash<?= $inPortal ? '' : ' wk ivp-tone ivp-scope' ?>">

<!-- ── Welcome ─────────────────────────────────────────────────────────── -->
<section class="wk-hero ivp-hero<?= $photos ? ' has-reel' : '' ?>">
    <?php if ($photos): ?>
    <div class="wk-hero-reel" id="ivpReel" aria-hidden="true">
        <?php foreach ($photos as $i => $p): $set = imgSrcset('cars', $p['file_path']); ?>
        <div class="wk-hero-frame<?= $i === 0 ? ' on' : '' ?>" data-cap="<?= e($p['caption']) ?>" data-reg="<?= e(strtoupper((string)$p['registration_number'])) ?>">
            <img src="<?= $b ?>/uploads/cars/<?= e($p['file_path']) ?>" alt=""
                 <?php if ($set): ?>srcset="<?= e($set) ?>" sizes="(max-width: 1100px) 100vw, 62vw"<?php endif; ?>
                 loading="<?= $i === 0 ? 'eager' : 'lazy' ?>" decoding="async">
        </div>
        <?php endforeach; ?>
    </div>
    <div class="wk-hero-veil" aria-hidden="true"></div>
    <span class="ivp-hero-cap" id="ivpReelCap" aria-hidden="true"<?= $photos[0]['caption'] === '' ? ' hidden' : '' ?>>
        <i class="fa fa-car-side"></i><span><?= e($photos[0]['caption']) ?></span>
        <em<?= $photos[0]['registration_number'] ? '' : ' hidden' ?>><?= e(strtoupper((string)$photos[0]['registration_number'])) ?></em>
    </span>
    <?php endif; ?>
    <div class="wk-hero-text">
        <div class="k"><?= e($greeting) ?>, <?= e($first) ?> <span class="ivp-dot" aria-hidden="true"></span> <?= e($D['today']->format('l, j F Y')) ?></div>
        <h1><?= e(getSetting('company_name', 'Mascardi')) ?> Inventory</h1>
        <p>Every vehicle in the yard and every part on the shelf, and what needs doing about them.</p>
        <div class="ivp-hero-actions">
            <?php if ($attn): ?>
            <a class="wk-hero-cta" href="#ivpAttn"><?= count($attn) === 1 ? 'One thing needs a look' : count($attn) . ' things need a look' ?>
                <i class="fa fa-arrow-down-long" aria-hidden="true"></i></a>
            <?php else: ?>
            <a class="wk-hero-cta" href="<?= $b ?>/modules/cars/index.php">Open the stock <i class="fa fa-arrow-right-long" aria-hidden="true"></i></a>
            <?php endif; ?>
            <?php if (canWrite('cars')): ?>
            <a class="ivp-hero-ghost" href="<?= $b ?>/modules/cars/add.php"><i class="fa fa-plus" aria-hidden="true"></i> Add a vehicle</a>
            <?php endif; ?>
            <span class="ivp-hero-pill" title="Average time in stock, from the day a vehicle was entered">
                <i class="fa fa-clock" aria-hidden="true"></i><?= number_format($D['ageAvg']) ?> days average in stock
            </span>
        </div>
    </div>
    <?php if (!$photos): ?>
    <div class="wk-hero-art" aria-hidden="true">
        <svg viewBox="0 0 420 180" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle cx="330" cy="54" r="76" fill="currentColor" fill-opacity=".12"/>
            <circle cx="236" cy="140" r="50" fill="currentColor" fill-opacity=".08"/>
            <g stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
                <path d="M196 150 V78 L290 36 L384 78 V150"/>
                <path d="M196 150 H384"/>
                <path d="M226 150 V104 H354 V150"/>
                <path d="M226 120 H354 M226 136 H354"/>
                <rect x="268" y="62" width="44" height="22" rx="3"/>
            </g>
        </svg>
    </div>
    <?php endif; ?>
</section>

<!-- ── The four figures ────────────────────────────────────────────────── -->
<div class="wk-grid wk-stats">
<?php foreach ($D['stats'] as $s): $c = $s['chip']; ?>
    <a class="wk-card wk-stat" href="<?= e($s['href']) ?>">
        <span class="wk-stat-ico <?= e($s['tone']) ?>"><i class="fa <?= e($s['icon']) ?>" aria-hidden="true"></i></span>
        <span class="wk-stat-body">
            <span class="wk-stat-top">
                <span class="wk-stat-value<?= !empty($s['money']) ? ' wk-stat-value-sm' : '' ?>"><?= e($s['value']) ?></span>
                <?php if ($c): [$ct, $cTone, $cWhy] = $c; ?>
                <span class="wk-delta <?= e($cTone) ?>" title="<?= e($cWhy) ?>">
                    <?php if ($cTone === 'up' || $cTone === 'down'): ?><i class="fa fa-arrow-<?= $cTone ?>" aria-hidden="true"></i><?php endif; ?>
                    <?= e($ct) ?>
                </span>
                <?php endif; ?>
            </span>
            <span class="wk-stat-label"><?= e($s['label']) ?></span>
        </span>
    </a>
<?php endforeach; ?>
</div>

<!-- ── Needs attention ─────────────────────────────────────────────────── -->
<section class="wk-card wk-attn<?= $attn ? '' : ' clear' ?>" id="ivpAttn">
    <div class="wk-attn-head">
        <h2><i class="fa <?= $attn ? 'fa-bell' : 'fa-circle-check' ?>" aria-hidden="true"></i>Needs attention</h2>
        <?php if ($attn): ?><span class="wk-attn-n"><?= count($attn) ?></span><?php endif; ?>
    </div>
    <?php if ($attn): ?>
    <div class="wk-attn-list">
    <?php foreach ($attn as [$n, $ico, $tone, $say, $url]): ?>
        <a class="wk-attn-row t-<?= e($tone) ?>" href="<?= e($url) ?>">
            <span class="ic"><i class="fa <?= e($ico) ?>" aria-hidden="true"></i></span>
            <span class="tx"><strong><?= e($n) ?></strong> <?= e($say) ?></span>
            <i class="fa fa-chevron-right go" aria-hidden="true"></i>
        </a>
    <?php endforeach; ?>
    </div>
    <?php else: ?>
    <p class="wk-attn-clear">No part has run out, no paperwork has lapsed, and nothing has been standing too long.</p>
    <?php endif; ?>
</section>

<!-- ── Row one ─────────────────────────────────────────────────────────── -->
<div class="wk-grid wk-row-a">

    <!-- In and out -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-chart-column" aria-hidden="true"></i>Vehicles in and out</h2>
            <?php if ($D['flow']['total'] > 0): ?>
            <div class="wk-key">
                <span><i style="background:var(--wk-s1)"></i>Into stock</span>
                <span><i style="background:var(--wk-s2)"></i>Delivered</span>
            </div>
            <?php endif; ?>
            <div class="wk-panel-tools">
                <form method="get" style="margin:0">
                    <select class="wk-pill" name="p" onchange="this.form.submit()" aria-label="Period">
                        <option value="6"<?= $months === 6 ? ' selected' : '' ?>>Last 6 months</option>
                        <option value="12"<?= $months === 12 ? ' selected' : '' ?>>Last 12 months</option>
                    </select>
                </form>
                <?php if ($D['flow']['total'] > 0): ?>
                <button class="wk-pill" type="button" data-tv="tvFlow" aria-expanded="false">Table</button>
                <?php endif; ?>
            </div>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['flow']['total'] > 0): ?>
            <div class="wk-plot"><canvas id="ivpFlow" aria-label="Vehicles into stock and delivered, by month" role="img"></canvas></div>
            <div class="wk-table-view" id="tvFlow" hidden>
                <table class="wk-tv"><caption class="visually-hidden">Vehicles into stock and delivered, by month</caption>
                    <thead><tr><th>Month</th><th class="n">Into stock</th><th class="n">Delivered</th></tr></thead>
                    <tbody>
                    <?php foreach ($D['flow']['labels'] as $ix => $lb): ?>
                        <tr><td><?= e($lb) ?></td><td class="n"><?= (int)$D['flow']['in'][$ix] ?></td><td class="n"><?= (int)$D['flow']['out'][$ix] ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><th>Total</th><td class="n"><?= array_sum($D['flow']['in']) ?></td><td class="n"><?= array_sum($D['flow']['out']) ?></td></tr></tfoot>
                </table>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-chart-column" aria-hidden="true"></i>
                <div>Nothing came in or went out in the last <?= $months ?> months.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- How long it has stood -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-hourglass-half" aria-hidden="true"></i>Time in stock</h2>
            <div class="wk-panel-tools"><span class="wk-sub-note"><?= number_format($D['inStock']) ?> vehicle<?= $D['inStock'] === 1 ? '' : 's' ?></span></div>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['inStock'] > 0): ?>
            <div class="ivp-age">
            <?php foreach ($D['age'] as $a): $w = $a['n'] > 0 ? max(4, round($a['n'] / $ageMax * 100)) : 0;
                $pc = $D['inStock'] ? round($a['n'] / $D['inStock'] * 100) : 0; ?>
                <div class="ivp-age-row t-<?= e($a['tone']) ?>">
                    <span class="nm"><?= e($a['label']) ?></span>
                    <span class="bar"><i style="width:<?= $w ?>%"></i></span>
                    <span class="n"><?= number_format($a['n']) ?></span>
                    <span class="pc"><?= $pc ?>%</span>
                </div>
            <?php endforeach; ?>
            </div>
            <div class="ivp-age-foot">
                <div><strong><?= number_format($D['ageAvg']) ?></strong><span>days on average</span></div>
                <div><strong><?= e(ivpdShort($D['value'])) ?></strong><span>asking, all stock</span></div>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-warehouse" aria-hidden="true"></i><div>No vehicles in stock.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Latest arrivals -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-clock-rotate-left" aria-hidden="true"></i>Latest into stock</h2>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= $b ?>/modules/cars/index.php">All vehicles</a></div>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['arrivals']): ?>
            <div class="wk-feed">
            <?php foreach ($D['arrivals'] as $v):
                [$sl, $st] = ivpdStatus($v['status']);
                $name  = trim(($v['year'] ? $v['year'] . ' ' : '') . $v['make'] . ' ' . $v['model']);
                $ident = $v['registration_number'] ? strtoupper((string)$v['registration_number']) : (string)$v['chassis_number'];
            ?>
                <a class="wk-feed-row" href="<?= $b ?>/modules/cars/view.php?id=<?= (int)$v['id'] ?>">
                    <span class="ivp-thumb">
                        <?php if ($v['photo']): $set = imgSrcset('cars', $v['photo']); ?>
                        <img src="<?= $b ?>/uploads/cars/<?= e($v['photo']) ?>" alt="" loading="lazy" decoding="async"
                             <?php if ($set): ?>srcset="<?= e($set) ?>" sizes="64px"<?php endif; ?>>
                        <?php else: ?>
                        <i class="fa fa-car-side" aria-hidden="true"></i>
                        <?php endif; ?>
                    </span>
                    <span class="wk-feed-main">
                        <strong><?= e($name) ?></strong>
                        <span><?= e($ident) ?><?= (float)$v['asking_price'] > 0 ? ' · ' . e(ivpdShort((float)$v['asking_price'])) : '' ?></span>
                    </span>
                    <span class="wk-feed-side">
                        <span class="wk-chip wk-chip-<?= e($st) ?>"><?= e($sl) ?></span>
                        <span class="ago"><?= e($v['ago']) ?></span>
                    </span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-car-side" aria-hidden="true"></i>
                <div>No vehicles in stock.<?= canWrite('cars') ? ' <a class="wk-link" href="' . $b . '/modules/cars/add.php">Add the first one</a>.' : '' ?></div></div>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- ── Row two ─────────────────────────────────────────────────────────── -->
<div class="wk-grid ivp-row-b">

    <!-- By make -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-car" aria-hidden="true"></i>What is in stock</h2>
            <?php if ($D['makesTotal'] > 0): ?>
            <div class="wk-panel-tools"><button class="wk-pill" type="button" data-tv="tvMakes" aria-expanded="false">Table</button></div>
            <?php endif; ?>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['makesTotal'] > 0): ?>
            <div class="wk-donut-wrap">
                <div class="wk-donut">
                    <canvas id="ivpMakes" aria-label="Vehicles in stock by make" role="img"></canvas>
                    <div class="wk-donut-centre"><strong><?= number_format($D['makesTotal']) ?></strong><span>vehicles</span></div>
                </div>
                <div class="wk-legend">
                <?php foreach ($D['makes'] as $ix => $m): ?>
                    <span class="wk-legend-row">
                        <span class="sw" style="background:var(--wk-s<?= $ix + 1 ?>)"></span>
                        <span class="nm"><?= e($m['label']) ?></span>
                        <span class="vl"><?= number_format($m['n']) ?></span>
                        <span class="pc"><?= round($m['n'] / $D['makesTotal'] * 100) ?>%</span>
                    </span>
                <?php endforeach; ?>
                </div>
            </div>
            <div class="wk-table-view" id="tvMakes" hidden>
                <table class="wk-tv"><caption class="visually-hidden">Vehicles in stock by make</caption>
                    <thead><tr><th>Make</th><th class="n">Vehicles</th><th class="n">Share</th></tr></thead>
                    <tbody>
                    <?php foreach ($D['makes'] as $ix => $m): ?>
                        <tr><td><span class="sw" style="background:var(--wk-s<?= $ix + 1 ?>)"></span><?= e($m['label']) ?></td>
                            <td class="n"><?= number_format($m['n']) ?></td>
                            <td class="n"><?= round($m['n'] / $D['makesTotal'] * 100) ?>%</td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-car" aria-hidden="true"></i><div>No vehicles in stock.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Parts to reorder -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-boxes-stacked" aria-hidden="true"></i>Parts running low</h2>
            <?php if (canAccess('inventory')): ?>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= $b ?>/modules/inventory/reorder.php">Reorder</a></div>
            <?php endif; ?>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['reorder']): ?>
            <div class="ivp-parts">
            <?php foreach ($D['reorder'] as $p):
                $q = (float)$p['quantity']; $lv = (float)$p['reorder_level'];
                $pct = $lv > 0 ? max(0, min(100, round($q / $lv * 100))) : 0;
                $fmt = fn(float $x) => rtrim(rtrim(number_format($x, 2), '0'), '.');
            ?>
                <a class="ivp-part<?= $q <= 0 ? ' out' : '' ?>" href="<?= $b ?>/modules/inventory/edit.php?id=<?= (int)$p['id'] ?>">
                    <span class="ivp-part-main">
                        <strong><?= e($p['part_name']) ?></strong>
                        <span><?= e(implode(' · ', array_filter([(string)$p['part_number'], (string)($p['supplier'] ?? '')])) ?: 'No supplier set') ?></span>
                    </span>
                    <span class="ivp-part-level">
                        <span class="ivp-part-n"><b><?= e($fmt($q)) ?></b> / <?= e($fmt($lv)) ?> <?= e((string)$p['unit']) ?></span>
                        <span class="ivp-part-bar"><i style="width:<?= $pct ?>%"></i></span>
                    </span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php elseif ($D['partsAll'] > 0): ?>
            <div class="wk-empty"><i class="fa fa-circle-check" aria-hidden="true"></i><div>Every part is above its reorder level.</div></div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-boxes-stacked" aria-hidden="true"></i><div>No parts on the books yet.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Start something -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head"><h2><i class="fa fa-bolt" aria-hidden="true"></i>Start something</h2></div>
        <div class="wk-panel-body">
            <?php if ($quick): ?>
            <div class="wk-quick">
            <?php foreach ($quick as [$lbl, $ico, $url]): ?>
                <a href="<?= e($url) ?>"><i class="fa <?= e($ico) ?>" aria-hidden="true"></i><?= e($lbl) ?></a>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-lock" aria-hidden="true"></i><div>Nothing here is open to your account.</div></div>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- ── Row three ───────────────────────────────────────────────────────── -->
<div class="wk-grid ivp-row-c">

    <!-- Where the stock is -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head"><h2><i class="fa fa-location-dot" aria-hidden="true"></i>Where the stock is</h2></div>
        <div class="wk-panel-body">
            <?php if ($D['byStatus']): ?>
            <div class="ivp-where-h">By status</div>
            <div class="ivp-status">
            <?php foreach ($D['byStatus'] as $s): ?>
                <span class="wk-chip wk-chip-<?= e($s['tone']) ?>"><?= e($s['label']) ?> <b><?= number_format($s['n']) ?></b></span>
            <?php endforeach; ?>
            </div>
            <div class="ivp-where-h">By location</div>
            <div class="ivp-locs">
            <?php foreach ($D['byLocation'] as $l): ?>
                <div class="ivp-loc">
                    <span class="nm"><?= e($l['loc']) ?></span>
                    <span class="bar"><i style="width:<?= max(4, round((int)$l['n'] / $locMax * 100)) ?>%"></i></span>
                    <span class="n"><?= number_format((int)$l['n']) ?></span>
                </div>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-location-dot" aria-hidden="true"></i><div>No vehicles in stock.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Parts movements -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-right-left" aria-hidden="true"></i>Parts in and out</h2>
            <?php if (canAccess('inventory')): ?>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= $b ?>/modules/inventory/index.php">Parts stock</a></div>
            <?php endif; ?>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['moves']): ?>
            <div class="ivp-moves">
            <?php foreach ($D['moves'] as $m):
                $t = (string)$m['transaction_type'];
                [$mIco, $mTone, $mSign] = $t === 'in' ? ['fa-arrow-down', 'good', '+'] : ($t === 'out' ? ['fa-arrow-up', 'serious', '−'] : ['fa-sliders', 'mute', '±']);
                $qty = rtrim(rtrim(number_format(abs((float)$m['quantity']), 2), '0'), '.');
            ?>
                <a class="ivp-move" href="<?= $b ?>/modules/inventory/edit.php?id=<?= (int)$m['inv_id'] ?>">
                    <span class="ivp-move-ico t-<?= $mTone ?>"><i class="fa <?= $mIco ?>" aria-hidden="true"></i></span>
                    <span class="ivp-move-main">
                        <strong><?= e($m['part_name']) ?></strong>
                        <span><?= e(trim(($m['created_by'] ? $m['created_by'] . ' · ' : '') . $m['ago'])) ?></span>
                    </span>
                    <span class="ivp-move-q t-<?= $mTone ?>"><?= $mSign . e($qty) ?> <small><?= e((string)$m['unit']) ?></small></span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-right-left" aria-hidden="true"></i><div>No parts have moved yet.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Paperwork -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-file-contract" aria-hidden="true"></i>Papers to renew</h2>
            <?php if (canAccess('car_documents')): ?>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= $b ?>/modules/car_documents/index.php">All documents</a></div>
            <?php endif; ?>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['docs']): ?>
            <div class="ivp-docs">
            <?php foreach ($D['docs'] as $d):
                $dl = (int)$d['days_left'];
                [$when, $wt] = $dl < 0 ? ['Expired ' . abs($dl) . 'd ago', 'critical'] : ($dl === 0 ? ['Expires today', 'critical'] : ($dl <= 30 ? ['In ' . $dl . ' days', 'warn'] : ['In ' . $dl . ' days', 'mute']));
                $car = trim($d['make'] . ' ' . $d['model']) . ($d['registration_number'] ? ' · ' . strtoupper((string)$d['registration_number']) : '');
            ?>
                <a class="ivp-doc" href="<?= $b ?>/modules/cars/view.php?id=<?= (int)$d['car_id'] ?>">
                    <span class="ivp-doc-main">
                        <strong><?= e($d['title'] ?: ucwords(str_replace('_', ' ', (string)$d['doc_type']))) ?></strong>
                        <span><?= e($car) ?></span>
                    </span>
                    <span class="wk-chip wk-chip-<?= $wt ?>"><?= e($when) ?></span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-circle-check" aria-hidden="true"></i><div>No vehicle paperwork lapses in the next 60 days.</div></div>
            <?php endif; ?>
        </div>
    </section>
</div>

</div><!-- /.ivp-dash -->

<script>
(function () {
    'use strict';
    /* ── The banner's reel, and the name of the vehicle showing ────────────── */
    var reel = document.getElementById('ivpReel');
    var frames = reel ? [].slice.call(reel.children) : [];
    var cap = document.getElementById('ivpReelCap');
    if (frames.length > 1 && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        var at = 0, timer = null;
        var step = function () {
            var from = frames[at];
            at = (at + 1) % frames.length;
            var to = frames[at];
            from.classList.remove('on'); from.classList.add('out');
            to.classList.add('on');
            if (cap) {
                cap.classList.add('swap');
                setTimeout(function () {
                    var c = to.getAttribute('data-cap') || '', r = to.getAttribute('data-reg') || '';
                    cap.querySelector('span').textContent = c;
                    var em = cap.querySelector('em'); em.textContent = r; em.hidden = !r;
                    cap.hidden = !c;
                    cap.classList.remove('swap');
                }, 480);
            }
            setTimeout(function () { from.classList.remove('out'); }, 1300);
        };
        var start = function () { if (!timer) timer = setInterval(step, 6500); };
        var stop  = function () { clearInterval(timer); timer = null; };
        document.addEventListener('visibilitychange', function () { document.hidden ? stop() : start(); });
        if (!document.hidden) start();
    }
    /* ── Table twins ───────────────────────────────────────────────────────── */
    [].forEach.call(document.querySelectorAll('.ivp-dash [data-tv]'), function (btn) {
        btn.addEventListener('click', function () {
            var view = document.getElementById(btn.getAttribute('data-tv'));
            if (!view) return;
            var show = view.hidden;
            view.hidden = !show;
            [].forEach.call(view.parentNode.querySelectorAll('.wk-plot, .wk-donut-wrap'), function (p) { p.style.display = show ? 'none' : ''; });
            btn.setAttribute('aria-expanded', show ? 'true' : 'false');
            btn.textContent = show ? 'Chart' : 'Table';
        });
    });
}());
</script>

<script src="<?= $b ?>/assets/vendor/chartjs/chart.umd.min.js?v=4.4.0"></script>
<script>
(function () {
    'use strict';
    if (!window.Chart) return;
    var scope = document.querySelector('.ivp-dash.wk') || document.body;
    function palette() {
        var css = getComputedStyle(scope);
        var t = function (n) { return css.getPropertyValue(n).trim(); };
        return { S: [t('--wk-s1'), t('--wk-s2'), t('--wk-s3'), t('--wk-s4'), t('--wk-s5')],
                 ink2: t('--wk-ink-2'), grid: t('--wk-grid'), axis: t('--wk-axis'),
                 surface: t('--wk-surface'), tipBg: t('--wk-tip-bg') };
    }
    var P = palette(), charts = [];
    Chart.defaults.color = P.ink2;
    Chart.defaults.font.family = "'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif";
    Chart.defaults.font.size = 11;
    Chart.defaults.animation = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? false : { duration: 420 };
    var tip = { backgroundColor: P.tipBg, padding: 10, cornerRadius: 8, displayColors: true,
                boxWidth: 8, boxHeight: 8, boxPadding: 4, titleFont: { weight: '600' } };

    var flow = document.getElementById('ivpFlow');
    if (flow) {
        charts.push(new Chart(flow, {
            type: 'bar',
            data: {
                labels: <?= json_encode($D['flow']['labels']) ?>,
                datasets: [
                    { label: 'Into stock', data: <?= json_encode($D['flow']['in']) ?>,  backgroundColor: P.S[0], borderRadius: 4, borderSkipped: 'bottom', maxBarThickness: 18 },
                    { label: 'Delivered',  data: <?= json_encode($D['flow']['out']) ?>, backgroundColor: P.S[1], borderRadius: 4, borderSkipped: 'bottom', maxBarThickness: 18 }
                ]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false }, tooltip: tip },
                scales: {
                    x: { grid: { display: false }, border: { color: P.axis } },
                    y: { beginAtZero: true, grid: { color: P.grid, drawTicks: false }, border: { display: false }, ticks: { precision: 0, padding: 6 } }
                }
            }
        }));
    }
    var makes = document.getElementById('ivpMakes');
    if (makes) {
        charts.push(new Chart(makes, {
            type: 'doughnut',
            data: {
                labels: <?= json_encode(array_column($D['makes'], 'label')) ?>,
                datasets: [{ data: <?= json_encode(array_column($D['makes'], 'n')) ?>,
                             backgroundColor: P.S, borderColor: P.surface, borderWidth: 2, hoverOffset: 4 }]
            },
            options: { responsive: true, maintainAspectRatio: false, cutout: '68%', plugins: { legend: { display: false }, tooltip: tip } }
        }));
    }
    /* A theme switch re-reads the colours; a canvas keeps whatever it was
       painted with otherwise. */
    new MutationObserver(function () {
        P = palette();
        Chart.defaults.color = P.ink2;
        charts.forEach(function (c) {
            c.options.plugins.tooltip.backgroundColor = P.tipBg;
            if (c.config.type === 'bar') {
                c.data.datasets.forEach(function (d, i) { d.backgroundColor = P.S[i]; });
                c.options.scales.x.border = { color: P.axis };
                c.options.scales.y.grid.color = P.grid;
            } else {
                c.data.datasets[0].backgroundColor = P.S;
                c.data.datasets[0].borderColor = P.surface;
            }
            c.update('none');
        });
    }).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
}());
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
