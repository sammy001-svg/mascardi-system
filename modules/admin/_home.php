<?php
/**
 * The admin home: what the company is doing this month, on one screen.
 *
 * Included by index.php for the administration tier (admin, super_admin), with
 * $db, $user and $role already set. Figures come from _home_data.php; this file
 * only draws them.
 *
 * Laid out the way the business reads its day: four monthly figures across the
 * top; then the sales pipeline and the reservations it produced on the left;
 * and on the right the workshop's calendar, the money coming in, and the cars
 * on the floor.
 */

require_once __DIR__ . '/_home_data.php';
require_once BASE_PATH . '/includes/images.php';

$calParam = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['cal'] ?? '')) ? (string)$_GET['cal'] : '';
$D = admHomeData($db, $calParam);

$pageTitle    = 'Dashboard';
$firstName    = trim(explode(' ', trim((string)($user['name'] ?? '')))[0] ?? '') ?: 'there';
$pageSubtitle = 'Welcome back, ' . $firstName . '. Here\'s your month at a glance.';

$stages = admLeadStages();
$dpPendingItems = [];
try {
    require_once BASE_PATH . '/includes/notifications.php';
    $dpPendingItems = getPendingDeliveryProtocolActions($role);
} catch (\Throwable $e) { $dpPendingItems = []; }
$approvals = $role === 'super_admin' ? $D['pendingApprovals'] : [];

/** A lead's stage as a chip. Unknown stages (old data) read as themselves. */
$stageChip = function (?string $stage) use ($stages): string {
    [$label, $tone] = $stages[(string)$stage] ?? [ucwords(str_replace('_', ' ', (string)$stage)) ?: 'Unstaged', 'other'];
    return '<span class="adm-chip st-' . e($tone) . '"><i aria-hidden="true"></i>' . e($label) . '</span>';
};

/** A reservation's state, read the way the reservations page reads it. */
$resChip = function (array $r): string {
    if (($r['reservation_status'] ?? '') === 'pending_approval') return '<span class="adm-chip st-warm"><i aria-hidden="true"></i>Pending approval</span>';
    return match ((string)$r['stage']) {
        'reserved'  => '<span class="adm-chip st-reserved"><i aria-hidden="true"></i>Reserved</span>',
        'delivered' => '<span class="adm-chip st-done"><i aria-hidden="true"></i>Delivered</span>',
        'lost'      => '<span class="adm-chip st-lost"><i aria-hidden="true"></i>Cancelled</span>',
        default     => '<span class="adm-chip st-other"><i aria-hidden="true"></i>' . e(ucfirst((string)$r['stage'])) . '</span>',
    };
};

$jobStatus = [
    'pending' => 'Pending', 'in_progress' => 'In progress', 'waiting_parts' => 'Waiting for parts',
    'on_hold' => 'On hold', 'completed' => 'Completed',
];

// ── Calendar ────────────────────────────────────────────────────────────────
$calMonth  = $D['cal']['month'];
$calDays   = $D['cal']['days'];
$todayStr  = $D['today']->format('Y-m-d');
$lead      = (int)$calMonth->format('w');            // blanks before the 1st, Sunday first
$daysInMon = (int)$calMonth->format('t');
$calOptions = [];
for ($k = -6; $k <= 6; $k++) {
    $m = $D['today']->modify('first day of this month')->modify(($k >= 0 ? '+' : '') . $k . ' month');
    $calOptions[$m->format('Y-m')] = $m->format('F Y');
}
// What the pop-up shows for each day, read by the script below.
$calJson = [];
foreach ($calDays as $date => $list) {
    $calJson[$date] = [
        'label' => (new DateTimeImmutable($date))->format('l, j F Y'),
        'items' => array_slice($list, 0, 6),
        'more'  => max(0, count($list) - 6),
        'total' => count($list),
        'url'   => BASE_URL . '/modules/service_bookings/index.php?' . http_build_query(['range' => 'custom', 'date_from' => $date, 'date_to' => $date]),
    ];
}

$extraJs = <<<'JS'
<script>
(function () {
    'use strict';
    /* ── The calendar's day card ───────────────────────────────────────────
       Hover (or keyboard focus) on a day shows that day's service bookings in
       a small card. A tap on a touch screen shows it too, and the card's own
       link opens the day in the bookings list. */
    var cal  = document.getElementById('admCal');
    var pop  = document.getElementById('admCalPop');
    var data = {};
    try { data = JSON.parse(document.getElementById('admCalData').textContent || '{}'); } catch (e) {}
    if (!cal || !pop) return;

    var statusLabel = { pending: 'Pending', confirmed: 'Confirmed', completed: 'Completed', in_progress: 'In progress' };
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }

    var hideTimer = null, current = null;
    function show(cell) {
        var d = data[cell.getAttribute('data-date')];
        if (!d) { hide(); return; }
        clearTimeout(hideTimer);
        current = cell;
        var rows = d.items.map(function (b) {
            return '<a class="adm-pop-row" href="' + esc(b.url) + '">'
                 +   '<span class="adm-pop-time">' + esc(b.time || '—') + '</span>'
                 +   '<span class="adm-pop-main"><strong>' + esc(b.client) + '</strong>'
                 +     '<em>' + esc([b.vehicle, b.reg].filter(Boolean).join(' · ') || 'Vehicle not given') + '</em>'
                 +     (b.service ? '<em>' + esc(b.service) + '</em>' : '') + '</span>'
                 +   '<span class="adm-chip sb-' + esc(b.status) + '"><i aria-hidden="true"></i>' + esc(statusLabel[b.status] || b.status) + '</span>'
                 + '</a>';
        }).join('');
        pop.innerHTML = '<div class="adm-pop-head"><strong>' + esc(d.label) + '</strong>'
                      + '<span>' + d.total + ' booking' + (d.total === 1 ? '' : 's') + '</span></div>'
                      + '<div class="adm-pop-list">' + rows + '</div>'
                      + '<a class="adm-pop-foot" href="' + esc(d.url) + '">'
                      + (d.more ? '+' + d.more + ' more · ' : '') + 'Open this day <i class="fa fa-arrow-right" aria-hidden="true"></i></a>';
        pop.hidden = false;
        // Beside the day, kept inside the card.
        var box = cal.getBoundingClientRect(), r = cell.getBoundingClientRect();
        var w = pop.offsetWidth, h = pop.offsetHeight;
        var left = r.left - box.left + r.width / 2 - w / 2;
        left = Math.max(8, Math.min(left, box.width - w - 8));
        var top = r.bottom - box.top + 8;
        if (r.bottom + h + 16 > window.innerHeight && r.top - h - 8 > 0) top = r.top - box.top - h - 8;
        pop.style.left = left + 'px';
        pop.style.top  = top + 'px';
    }
    function hide() { hideTimer = setTimeout(function () { pop.hidden = true; current = null; }, 140); }

    cal.querySelectorAll('.adm-day.has').forEach(function (cell) {
        cell.addEventListener('mouseenter', function () { show(cell); });
        cell.addEventListener('mouseleave', hide);
        cell.addEventListener('focus', function () { show(cell); });
        cell.addEventListener('blur', hide);
        // First tap on a touch screen shows the card; the card links onward.
        cell.addEventListener('touchstart', function (e) {
            if (current !== cell) { e.preventDefault(); show(cell); }
        }, { passive: false });
    });
    pop.addEventListener('mouseenter', function () { clearTimeout(hideTimer); });
    pop.addEventListener('mouseleave', hide);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { pop.hidden = true; current = null; } });
}());
</script>
JS;

include BASE_PATH . '/includes/header.php';
?>
<div class="adm-home">

<?php if ($approvals || $dpPendingItems): ?>
<section class="adm-attn" aria-labelledby="admAttnH">
    <h2 id="admAttnH"><i class="fa fa-bell" aria-hidden="true"></i>Needs your attention
        <span class="adm-attn-n"><?= count($approvals) + count($dpPendingItems) ?></span></h2>
    <div class="adm-attn-list">
        <?php foreach ($approvals as $r): ?>
        <div class="adm-attn-row">
            <span class="adm-attn-ico"><i class="fa fa-hourglass-half" aria-hidden="true"></i></span>
            <div class="adm-attn-text">
                <strong>Reservation awaiting approval: <a href="<?= BASE_URL ?>/modules/crm/view_lead.php?id=<?= (int)$r['id'] ?>&dp_open=1"><?= e($r['name']) ?></a></strong>
                <span><?= e(trim(($r['make'] ?? '') . ' ' . ($r['model'] ?? '')) ?: 'No vehicle linked') ?><?= $r['registration_number'] ? ' · ' . e($r['registration_number']) : '' ?>
                    · Deposit <?= money((float)($r['deposit_amount'] ?? 0)) ?><?= $r['assigned_name'] ? ' · by ' . e($r['assigned_name']) : '' ?></span>
            </div>
            <div class="adm-attn-act">
                <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>/modules/crm/view_lead.php?id=<?= (int)$r['id'] ?>&dp_open=1">Review</a>
                <form method="POST" action="<?= BASE_URL ?>/modules/crm/view_lead.php?id=<?= (int)$r['id'] ?>" class="d-inline"
                      onsubmit="return confirm('Approve this reservation for <?= e(addslashes($r['name'])) ?>?')">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="approve_reservation">
                    <button type="submit" class="btn btn-sm btn-primary"><i class="fa fa-check me-1" aria-hidden="true"></i>Approve</button>
                </form>
            </div>
        </div>
        <?php endforeach; ?>
        <?php foreach ($dpPendingItems as $it): ?>
        <div class="adm-attn-row">
            <span class="adm-attn-ico"><i class="fa fa-truck-fast" aria-hidden="true"></i></span>
            <div class="adm-attn-text">
                <strong>Delivery protocol, <?= e($it['step']) ?>: <a href="<?= e($it['link']) ?>"><?= e($it['lead_name']) ?></a></strong>
                <span><?= e($it['message']) ?></span>
            </div>
            <div class="adm-attn-act"><a class="btn btn-sm btn-outline-secondary" href="<?= e($it['link']) ?>">Open</a></div>
        </div>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<!-- ── Four monthly figures ──────────────────────────────────────────────── -->
<div class="adm-kpis">
    <?php foreach ($D['kpis'] as $k): $dl = $k['delta']; ?>
    <a class="adm-card adm-kpi" href="<?= e($k['href']) ?>">
        <span class="adm-kpi-ico"><i class="fa <?= e($k['icon']) ?>" aria-hidden="true"></i></span>
        <div class="adm-kpi-body">
            <span class="adm-kpi-label"><?= e($k['label']) ?></span>
            <span class="adm-kpi-value"><?= e($k['value']) ?></span>
            <span class="adm-kpi-cmp">
                <span class="adm-delta <?= e($dl['dir']) ?>">
                    <?php if ($dl['dir'] !== 'flat'): ?><i class="fa fa-arrow-<?= $dl['dir'] === 'up' ? 'up' : 'down' ?>" aria-hidden="true"></i><?php endif; ?>
                    <?= e($dl['text']) ?>
                </span>
                <?php if (str_ends_with($dl['text'], '%')): ?><span class="adm-kpi-vs">vs last month</span><?php endif; ?>
            </span>
            <?php if (!empty($k['target'])):
                $pct = min(100, round((float)str_replace(',', '', $k['value']) / $k['target'] * 100)); ?>
            <span class="adm-kpi-bar" role="img" aria-label="<?= $pct ?>% of this month's target"><i style="width:<?= $pct ?>%"></i></span>
            <?php endif; ?>
            <span class="adm-kpi-foot"><i class="fa <?= e($k['foot_icon']) ?>" aria-hidden="true"></i><?= e($k['foot']) ?></span>
        </div>
    </a>
    <?php endforeach; ?>
</div>

<div class="adm-grid">
<div class="adm-col">

    <!-- ── Leads status ──────────────────────────────────────────────────── -->
    <section class="adm-card adm-leads" aria-labelledby="admLeadsH">
        <header class="adm-card-head">
            <div>
                <h2 id="admLeadsH">Leads Status</h2>
                <p><?= number_format($D['leadsMonth']) ?> lead<?= $D['leadsMonth'] === 1 ? '' : 's' ?> this month <span aria-hidden="true">•</span> Live overview</p>
            </div>
            <div class="adm-head-side">
                <ul class="adm-legend" aria-label="Lead stages">
                    <?php foreach ($stages as $s => [$label, $tone]): if ($s === 'lost') continue; ?>
                    <li><i class="dot st-<?= e($tone) ?>" aria-hidden="true"></i><?= e($label) ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php if (canAccess('crm')): ?>
                <a class="adm-link" href="<?= BASE_URL ?>/modules/crm/leads.php">View All Leads <i class="fa fa-chevron-right" aria-hidden="true"></i></a>
                <?php endif; ?>
            </div>
        </header>
        <?php if ($D['leads']): ?>
        <div class="adm-lead-grid">
            <?php foreach ($D['leads'] as $l):
                $veh = trim(($l['year'] ? $l['year'] . ' ' : '') . ($l['make'] ?? '') . ' ' . ($l['model'] ?? ''));
                $veh = $veh !== '' ? $veh : trim((string)$l['interested_in']);
                $fu  = !empty($l['follow_up_date']) ? date('M j', strtotime((string)$l['follow_up_date'])) : '';
            ?>
            <a class="adm-lead" href="<?= BASE_URL ?>/modules/crm/view_lead.php?id=<?= (int)$l['id'] ?>">
                <strong class="adm-lead-name"><?= e($l['name']) ?></strong>
                <span class="adm-lead-sub"><?= e($veh !== '' ? $veh : 'Vehicle not chosen yet') ?></span>
                <?= $stageChip($l['stage']) ?>
                <span class="adm-lead-meta">
                    <?php if (!empty($l['agent'])): ?>
                    <span class="adm-avatar sm"><?= e(admInitials($l['agent'])) ?></span>
                    <span class="adm-lead-who"><b><?= e($l['agent']) ?></b><em><?= $fu ? 'Follow-up ' . e($fu) : (((float)$l['budget'] > 0) ? 'Budget ' . e(admShortMoney((float)$l['budget'])) : 'No follow-up set') ?></em></span>
                    <?php else: ?>
                    <span class="adm-avatar sm empty"><i class="fa fa-user" aria-hidden="true"></i></span>
                    <span class="adm-lead-who"><b>Unassigned</b><em><?= ((float)$l['budget'] > 0) ? 'Budget ' . e(admShortMoney((float)$l['budget'])) : 'Needs an owner' ?></em></span>
                    <?php endif; ?>
                </span>
            </a>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="adm-empty"><i class="fa fa-user-plus" aria-hidden="true"></i><strong>No leads yet</strong><span>New enquiries will appear here as they come in.</span></div>
        <?php endif; ?>
        <?php $other = $D['leadsMonth'] - array_sum($D['stageCounts']); ?>
        <footer class="adm-stage-strip">
            <?php foreach ($stages as $s => [$label, $tone]): ?>
            <span><i class="dot st-<?= e($tone) ?>" aria-hidden="true"></i><b><?= number_format($D['stageCounts'][$s]) ?></b> <?= e($label) ?></span>
            <?php endforeach; ?>
            <?php if ($other > 0): ?><span><i class="dot st-other" aria-hidden="true"></i><b><?= number_format($other) ?></b> Other</span><?php endif; ?>
        </footer>
    </section>

    <!-- ── Recent reservations ───────────────────────────────────────────── -->
    <section class="adm-card adm-res" aria-labelledby="admResH">
        <header class="adm-card-head">
            <div><h2 id="admResH">Recent Reservations</h2><p>Latest vehicles reserved by customers</p></div>
            <a class="adm-btn-ghost" href="<?= BASE_URL ?>/modules/reservations/index.php">View All <i class="fa fa-arrow-right" aria-hidden="true"></i></a>
        </header>
        <?php if ($D['reservations']): ?>
        <div class="table-responsive">
            <table class="adm-table">
                <thead><tr><th>Client</th><th>Vehicle</th><th>Reserved</th><th>Balance due</th><th>Status</th><th class="n">Deposit</th><th class="act"><span class="visually-hidden">Actions</span></th></tr></thead>
                <tbody>
                <?php foreach ($D['reservations'] as $r):
                    $veh = trim(($r['make'] ?? '') . ' ' . ($r['model'] ?? '')); ?>
                <tr>
                    <td><span class="adm-person"><span class="adm-avatar sm"><?= e(admInitials((string)$r['name'])) ?></span>
                        <span><b><?= e($r['name']) ?></b><em><?= e($r['email'] ?: ($r['phone'] ?: '—')) ?></em></span></span></td>
                    <td><?= e($veh !== '' ? $veh : 'Not linked') ?><?php if (!empty($r['registration_number'])): ?><em class="adm-sub"><?= e($r['registration_number']) ?></em><?php endif; ?></td>
                    <td><?= $r['deposit_date'] ? e(date('M j, Y', strtotime((string)$r['deposit_date']))) : '—' ?></td>
                    <td><?= $r['due_date'] ? e(date('M j, Y', strtotime((string)$r['due_date']))) : '—' ?></td>
                    <td><?= $resChip($r) ?></td>
                    <td class="n"><b><?= (float)$r['deposit_amount'] > 0 ? e('KES ' . number_format((float)$r['deposit_amount'])) : '—' ?></b></td>
                    <td class="act"><a class="adm-icon-btn" href="<?= BASE_URL ?>/modules/crm/view_lead.php?id=<?= (int)$r['id'] ?>" title="Open <?= e($r['name']) ?>" aria-label="Open <?= e($r['name']) ?>"><i class="fa fa-ellipsis" aria-hidden="true"></i></a></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="adm-empty"><i class="fa fa-bookmark" aria-hidden="true"></i><strong>No reservations yet</strong><span>When a customer puts a deposit on a vehicle it will be listed here.</span></div>
        <?php endif; ?>
    </section>
</div>

<div class="adm-col">

    <!-- ── Workshop booking calendar ─────────────────────────────────────── -->
    <section class="adm-card adm-cal" id="admCal" aria-labelledby="admCalH">
        <header class="adm-card-head">
            <div><h2 id="admCalH">Booking Calendar</h2><p>Workshop service bookings</p></div>
            <form method="get" class="adm-cal-pick">
                <label class="visually-hidden" for="admCalMonth">Month</label>
                <select id="admCalMonth" name="cal" class="form-select form-select-sm" onchange="this.form.submit()">
                    <?php foreach ($calOptions as $val => $lbl): ?>
                    <option value="<?= e($val) ?>"<?= $val === $calMonth->format('Y-m') ? ' selected' : '' ?>><?= e($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
                <noscript><button class="btn btn-sm btn-outline-secondary">Go</button></noscript>
            </form>
        </header>
        <table class="adm-cal-grid" aria-describedby="admCalHint">
            <thead><tr><?php foreach (['Su','Mo','Tu','We','Th','Fr','Sa'] as $wd): ?><th scope="col"><?= $wd ?></th><?php endforeach; ?></tr></thead>
            <tbody>
            <?php
            $cell = 0;
            echo '<tr>';
            for ($b = 0; $b < $lead; $b++, $cell++) echo '<td></td>';
            for ($d = 1; $d <= $daysInMon; $d++, $cell++) {
                if ($cell > 0 && $cell % 7 === 0) echo '</tr><tr>';
                $date  = $calMonth->format('Y-m-') . str_pad((string)$d, 2, '0', STR_PAD_LEFT);
                $list  = $calDays[$date] ?? [];
                $done  = count(array_filter($list, fn($x) => $x['status'] === 'completed'));
                $open  = count($list) - $done;
                $cls   = 'adm-day' . ($list ? ' has' : '') . ($date === $todayStr ? ' today' : '');
                $aria  = (new DateTimeImmutable($date))->format('l j F') . ($list ? ', ' . count($list) . ' booking' . (count($list) === 1 ? '' : 's') : ', no bookings');
                echo '<td>';
                if ($list) {
                    echo '<a class="' . $cls . '" data-date="' . $date . '" aria-label="' . e($aria) . '" href="' . e($calJson[$date]['url']) . '">';
                } else {
                    echo '<span class="' . $cls . '" aria-label="' . e($aria) . '">';
                }
                echo '<span class="adm-day-n">' . $d . '</span><span class="adm-day-dots">'
                   . ($open ? '<i class="dot booked"></i>' : '') . ($done ? '<i class="dot completed"></i>' : '') . '</span>';
                echo $list ? '</a>' : '</span>';
                echo '</td>';
            }
            while ($cell % 7 !== 0) { echo '<td></td>'; $cell++; }
            echo '</tr>';
            ?>
            </tbody>
        </table>
        <footer class="adm-cal-foot">
            <span><i class="dot booked" aria-hidden="true"></i>Booked</span>
            <span><i class="dot completed" aria-hidden="true"></i>Completed</span>
            <span class="ms-auto"><?= number_format($D['cal']['week']) ?> booking<?= $D['cal']['week'] === 1 ? '' : 's' ?> this week</span>
        </footer>
        <p id="admCalHint" class="visually-hidden">Hover over or focus a day to see its bookings.</p>
        <div class="adm-cal-pop" id="admCalPop" role="tooltip" hidden></div>
        <script type="application/json" id="admCalData"><?= json_encode($calJson, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
    </section>

    <!-- ── Revenue, last seven days ──────────────────────────────────────── -->
    <?php $R = $D['revenue']; ?>
    <section class="adm-card adm-rev" aria-labelledby="admRevH">
        <header class="adm-card-head">
            <div><h2 id="admRevH">Revenue Overview</h2><p>Last 7 days · paid invoices</p></div>
            <span class="adm-pill"><?= e($R['range']) ?></span>
        </header>
        <div class="adm-rev-total">
            <strong><?= e('KES ' . number_format($R['total'])) ?></strong>
            <span class="adm-delta <?= e($R['delta']['dir']) ?>">
                <?php if ($R['delta']['dir'] !== 'flat'): ?><i class="fa fa-arrow-<?= $R['delta']['dir'] === 'up' ? 'up' : 'down' ?>" aria-hidden="true"></i><?php endif; ?><?= e($R['delta']['text']) ?>
            </span>
        </div>
        <p class="adm-rev-sub">Total this week<?= str_ends_with($R['delta']['text'], '%') ? ', against the 7 days before' : '' ?></p>
        <div class="adm-bars" role="img" aria-label="Paid invoices by day: <?= e(implode(', ', array_map(fn($b) => $b['date'] . ' KES ' . number_format($b['value']), $R['bars']))) ?>">
            <?php foreach ($R['bars'] as $b):
                $h = $R['max'] > 0 ? max(4, round($b['value'] / $R['max'] * 100)) : 4; ?>
            <div class="adm-bar<?= $b['today'] ? ' today' : '' ?>" title="<?= e($b['date'] . ': KES ' . number_format($b['value'])) ?>">
                <span class="adm-bar-col"><i style="height:<?= $h ?>%"<?= $b['value'] <= 0 ? ' class="zero"' : '' ?>></i></span>
                <span class="adm-bar-lbl"><?= e($b['label']) ?></span>
            </div>
            <?php endforeach; ?>
            <?php if ($R['total'] <= 0): ?><span class="adm-bars-empty">No invoices were paid in the last 7 days.</span><?php endif; ?>
        </div>
        <div class="adm-rev-stats">
            <div><span>Avg per day</span><b><?= e(admShortMoney($R['avg'])) ?></b></div>
            <div><span>Invoices paid</span><b><?= number_format($R['paid']) ?></b></div>
            <div><span>Previous 7 days</span><b><?= e(admShortMoney($R['prev'])) ?></b></div>
        </div>
    </section>

    <!-- ── Vehicles in the workshop ──────────────────────────────────────── -->
    <section class="adm-card adm-vehicles" aria-labelledby="admVehH">
        <header class="adm-card-head">
            <div><h2 id="admVehH">Vehicles in Workshop</h2><p>On the floor now, most urgent first</p></div>
            <span class="adm-pill"><?= number_format($D['onFloor']) ?> on the floor</span>
        </header>
        <?php if ($D['vehicles']): ?>
        <ul class="adm-veh-list">
            <?php foreach ($D['vehicles'] as $v):
                $name = trim(($v['year'] ? $v['year'] . ' ' : '') . $v['make'] . ' ' . $v['model']);
                $thumb = '';
                if (!empty($v['photo'])) {
                    $thumb = function_exists('imgFallbackUrl') ? imgFallbackUrl('cars', (string)$v['photo'], 320) : BASE_URL . '/uploads/cars/' . $v['photo'];
                }
            ?>
            <li>
                <a class="adm-veh" href="<?= BASE_URL ?>/modules/jobs/view.php?id=<?= (int)$v['id'] ?>">
                    <span class="adm-veh-img"><?php if ($thumb): ?><img src="<?= e($thumb) ?>" alt="" loading="lazy"><?php else: ?><i class="fa fa-car-side" aria-hidden="true"></i><?php endif; ?></span>
                    <span class="adm-veh-main">
                        <b><?= e($name) ?></b>
                        <em><?= e(implode(' · ', array_filter([(string)$v['registration_number'], (string)$v['job_number'], $jobStatus[$v['status']] ?? ucfirst((string)$v['status'])]))) ?></em>
                    </span>
                    <span class="adm-veh-prog">
                        <?php if ($v['planned']): ?>
                        <span class="adm-veh-day"><?= $v['late'] ? 'Overdue ' . $v['late'] . ' day' . ($v['late'] === 1 ? '' : 's') : 'Day ' . $v['day'] . ' of ' . $v['planned'] ?><b><?= (int)$v['pct'] ?>%</b></span>
                        <span class="adm-veh-bar<?= $v['late'] ? ' late' : '' ?>"><i style="width:<?= (int)$v['pct'] ?>%"></i></span>
                        <?php else: ?>
                        <span class="adm-veh-day">Day <?= (int)$v['day'] ?> in workshop<b><?= $v['mechanic'] ? e(admInitials($v['mechanic'])) : '' ?></b></span>
                        <span class="adm-veh-note"><?= $v['mechanic'] ? e($v['mechanic']) : 'No mechanic assigned' ?></span>
                        <?php endif; ?>
                    </span>
                </a>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php else: ?>
        <div class="adm-empty"><i class="fa fa-warehouse" aria-hidden="true"></i><strong>The floor is clear</strong><span>No vehicle has an open job card.</span></div>
        <?php endif; ?>
        <footer class="adm-card-foot"><a href="<?= BASE_URL ?>/modules/jobs/index.php">View all job cards <i class="fa fa-chevron-right" aria-hidden="true"></i></a></footer>
    </section>
</div>
</div>
</div>
<?php include BASE_PATH . '/includes/footer.php'; ?>
