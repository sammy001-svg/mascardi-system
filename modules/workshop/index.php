<?php
/**
 * The workshop dashboard.
 *
 * One screen that answers, in the order a day runs: what is on the floor, what
 * is booked in, what has been checked, and what has been billed. Everything on
 * it is a count of real rows — nothing is illustrative, and a panel with no
 * data says so rather than drawing a flat line through zero.
 *
 * Two rules the queries all follow:
 *
 *   Dates are compared inside the database, never in PHP. PHP runs UTC on this
 *   server and MySQL runs EAT, so "this month" worked out in PHP is three hours
 *   adrift — which on the first and last day of a month is a whole month wrong.
 *
 *   Every read is wrapped. The workshop spans eight modules and any one of them
 *   can be mid-migration on a given install; a table that is not there yet must
 *   cost its own panel and not the whole screen.
 */

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_shell.php';
requireLogin();

if (!canAccess('jobs')) {
    setFlash('error', 'The workshop is not open to your account.');
    redirect(BASE_URL . '/index.php');
}

$db = getDB();

/** A single number, or 0 if the table it counts is not there yet. */
function wkNum(PDO $db, string $sql, array $args = []): float
{
    try { $st = $db->prepare($sql); $st->execute($args); return (float)$st->fetchColumn(); }
    catch (\Throwable $e) { return 0; }
}
/** Rows, or none at all if the table it reads is not there yet. */
function wkRows(PDO $db, string $sql, array $args = []): array
{
    try { $st = $db->prepare($sql); $st->execute($args); return $st->fetchAll(PDO::FETCH_ASSOC); }
    catch (\Throwable $e) { return []; }
}
/** Did that table exist at all? Distinguishes "none" from "not installed". */
function wkHas(PDO $db, string $table): bool
{
    static $seen = [];
    if (isset($seen[$table])) return $seen[$table];
    try { $db->query("SELECT 1 FROM `{$table}` LIMIT 1"); return $seen[$table] = true; }
    catch (\Throwable $e) { return $seen[$table] = false; }
}
/** Change against the period before, as a percentage, or null when there is no before. */
function wkDelta(float $now, float $was): ?float
{
    if ($was <= 0) return $now > 0 ? null : 0.0;
    return (($now - $was) / $was) * 100;
}
/** The chip for a flow figure: this period against the one before it. */
function wkChipPct(?float $pct): ?array
{
    if ($pct === null || abs($pct) < 0.5) return null;
    return [($pct > 0 ? '+' : '') . round($pct) . '%', $pct > 0 ? 'up' : 'down',
            'against the same period before'];
}
function wkAgo(?string $ts): string
{
    if (!$ts) return '';
    $t = strtotime($ts);
    if (!$t) return '';
    $s = time() - $t;
    if ($s < 60)     return 'just now';
    if ($s < 3600)   return floor($s / 60) . ' min ago';
    if ($s < 86400)  return floor($s / 3600) . ' hrs ago';
    if ($s < 604800) return floor($s / 86400) . ' days ago';
    return date('j M', $t);
}

/* ── The four figures across the top ─────────────────────────────────────── */
/* A count of what is open right now is a level, not a flow, and this database
   does not record when a job card stopped being open — so there is no honest
   way to say what the level was a month ago. Rather than dress a backlog figure
   up as a trend, the chip beside each level says how much arrived this week,
   which is a number we can actually stand behind. */
$openJobs  = wkNum($db, "SELECT COUNT(*) FROM workshop_jobs
                         WHERE status NOT IN ('completed','cancelled')");
$openWeek  = wkNum($db, "SELECT COUNT(*) FROM workshop_jobs
                         WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)");

$bookMonth = wkNum($db, "SELECT COUNT(*) FROM service_bookings
                         WHERE YEAR(COALESCE(preferred_date, booking_date, created_at)) = YEAR(CURDATE())
                           AND MONTH(COALESCE(preferred_date, booking_date, created_at)) = MONTH(CURDATE())");
$bookPrev  = wkNum($db, "SELECT COUNT(*) FROM service_bookings
                         WHERE COALESCE(preferred_date, booking_date, created_at)
                               BETWEEN DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01')
                                   AND LAST_DAY(DATE_SUB(CURDATE(), INTERVAL 1 MONTH))");

$mechanics = wkNum($db, "SELECT COUNT(*) FROM mechanics WHERE status = 'active'");
$mechAll   = wkNum($db, "SELECT COUNT(*) FROM mechanics");

/* 'issued' means the part left the store, 'rejected' that it never will, so
   what is outstanding is only what is asked for or agreed but not yet handed
   over. The enum here is pending/approved/rejected/issued. */
$partsOpen = wkNum($db, "SELECT COUNT(*) FROM parts_requests
                         WHERE status IN ('pending','approved')");
$partsWeek = wkNum($db, "SELECT COUNT(*) FROM parts_requests
                         WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)");

/* [label, value, chip, icon, icon background, icon ink, where it goes]
   chip = [text, tone (up|down|flat), what it means on hover] or null */
$stats = [
    ['Vehicles on the floor', $openJobs,
     $openWeek > 0 ? ['+' . (int)$openWeek . ' this week', 'up', 'job cards opened in the last seven days'] : null,
     'fa-car-side',       '#eaf1ff', '#257de0', BASE_URL . '/modules/jobs/index.php'],

    ['Bookings this month',   $bookMonth,
     wkChipPct(wkDelta($bookMonth, $bookPrev)),
     'fa-calendar-check', '#fdeee5', '#f47230', BASE_URL . '/modules/service_bookings/index.php'],

    ['Mechanics available',   $mechanics,
     $mechAll > 0 ? [(int)$mechanics . '/' . (int)$mechAll, 'flat', 'active out of everybody on the books'] : null,
     'fa-user-gear',      '#e6f8f3', '#00b894', BASE_URL . '/modules/mechanics/index.php'],

    ['Parts outstanding',     $partsOpen,
     $partsWeek > 0 ? ['+' . (int)$partsWeek . ' this week', 'up', 'parts requested in the last seven days'] : null,
     'fa-gears',          '#fdf3e0', '#f2a600', BASE_URL . '/modules/parts_requests/index.php'],
];

/* ── Job cards opened over time ──────────────────────────────────────────── */
$period = in_array(($_GET['p'] ?? ''), ['30', '90'], true) ? $_GET['p'] : 'month';
$periodLabel = ['month' => 'This month', '30' => 'Last 30 days', '90' => 'Last 90 days'][$period];
if ($period === 'month') {
    $line = wkRows($db, "SELECT DATE(created_at) d, COUNT(*) n FROM workshop_jobs
                         WHERE YEAR(created_at) = YEAR(CURDATE()) AND MONTH(created_at) = MONTH(CURDATE())
                         GROUP BY DATE(created_at) ORDER BY d");
    $from = date('Y-m-01');
    /* To today, not to the end of the month: days that have not happened yet
       are not quiet days, and a flat line running out to the 31st says the
       workshop stopped rather than that the month has. */
    $to   = date('Y-m-d');
} else {
    $days = (int)$period;
    $line = wkRows($db, "SELECT DATE(created_at) d, COUNT(*) n FROM workshop_jobs
                         WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
                         GROUP BY DATE(created_at) ORDER BY d", [$days]);
    $from = date('Y-m-d', strtotime("-{$days} days"));
    $to   = date('Y-m-d');
}
/* Filled day by day so a quiet Tuesday is a zero rather than a gap the line
   skates over, which would make the slope between two busy days a lie. */
$byDay = array_column($line, 'n', 'd');
$lineLabels = $linePoints = [];
for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
    $lineLabels[]  = date('j M', strtotime($d));
    $linePoints[]  = (int)($byDay[$d] ?? 0);
}
$lineTotal = array_sum($linePoints);
$linePeak  = $linePoints ? max($linePoints) : 0;
$linePeakAt = $lineTotal > 0 ? array_search($linePeak, $linePoints, true) : null;

/* ── Calendar: which days have vehicles booked in ────────────────────────── */
$monthRaw = (string)($_GET['m'] ?? '');
$monthTs  = preg_match('/^\d{4}-\d{2}$/', $monthRaw) ? strtotime($monthRaw . '-01') : strtotime(date('Y-m-01'));
if (!$monthTs) $monthTs = strtotime(date('Y-m-01'));
$calFirst = date('Y-m-01', $monthTs);
$calLast  = date('Y-m-t',  $monthTs);
$calBook  = array_column(
    wkRows($db, "SELECT DATE(COALESCE(preferred_date, booking_date, created_at)) d, COUNT(*) n
                 FROM service_bookings
                 WHERE DATE(COALESCE(preferred_date, booking_date, created_at)) BETWEEN ? AND ?
                 GROUP BY d", [$calFirst, $calLast]),
    'n', 'd');

/* ── What has just come in ───────────────────────────────────────────────── */
$recent = wkRows($db, "SELECT j.id, j.job_number, j.status, j.priority, j.created_at,
                              c.make, c.model, c.registration_number, c.chassis_number
                       FROM workshop_jobs j
                       LEFT JOIN cars c ON c.id = j.car_id
                       ORDER BY j.created_at DESC, j.id DESC
                       LIMIT 5");
$statusChip = [
    'pending'       => ['Pending',       'wk-chip-mute'],
    'in_progress'   => ['In progress',   'wk-chip-info'],
    'waiting_parts' => ['Waiting parts', 'wk-chip-warn'],
    'on_hold'       => ['On hold',       'wk-chip-serious'],
    'completed'     => ['Completed',     'wk-chip-good'],
    'cancelled'     => ['Cancelled',     'wk-chip-critical'],
];

/* ── Checks carried out, by kind ─────────────────────────────────────────── */
$kinds = wkAssessmentKinds();
$assessCounts = array_column(
    wkRows($db, "SELECT assessment_type t, COUNT(*) n FROM car_assessments
                 WHERE assessment_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
                 GROUP BY assessment_type"),
    'n', 't');
$donut = [];
$i = 0;
foreach ($kinds as $short => [$long, $type]) {
    $donut[] = ['short' => $short, 'long' => $long, 'type' => $type,
                'n' => (int)($assessCounts[$type] ?? 0), 'slot' => ++$i];
}
$donutTotal = array_sum(array_column($donut, 'n'));

/* ── Six months of work, and six months of billing ───────────────────────── */
$months = [];
for ($k = 5; $k >= 0; $k--) $months[date('Y-m', strtotime("first day of -{$k} month"))] = date('M', strtotime("first day of -{$k} month"));
$jobsBy = array_column(wkRows($db, "SELECT DATE_FORMAT(created_at, '%Y-%m') m, COUNT(*) n FROM workshop_jobs
                                    WHERE created_at >= DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 5 MONTH)
                                    GROUP BY m"), 'n', 'm');
$invBy  = array_column(wkRows($db, "SELECT DATE_FORMAT(date, '%Y-%m') m, COUNT(*) n FROM invoices
                                    WHERE date >= DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 5 MONTH)
                                    GROUP BY m"), 'n', 'm');
$barLabels = array_values($months);
$barJobs   = $barInv = [];
foreach (array_keys($months) as $ym) { $barJobs[] = (int)($jobsBy[$ym] ?? 0); $barInv[] = (int)($invBy[$ym] ?? 0); }
$barTotal  = array_sum($barJobs) + array_sum($barInv);

/* ── Where somebody goes next ────────────────────────────────────────────── */
$quick = array_values(array_filter([
    canAccess('service_bookings') ? ['Book a vehicle in', 'fa-calendar-plus', BASE_URL . '/modules/service_bookings/add.php'] : null,
    canAccess('assessments')      ? ['New assessment',    'fa-clipboard-check', BASE_URL . '/modules/assessments/add.php'] : null,
    canAccess('jobs')             ? ['Open a job card',   'fa-screwdriver-wrench', BASE_URL . '/modules/jobs/add.php'] : null,
    canAccess('parts_requests')   ? ['Request parts',     'fa-gears', BASE_URL . '/modules/parts_requests/add.php'] : null,
]));

/* The dashboard goes through the same chrome as every other page. It used to
   build its own document, which meant the workshop had two sets of screen
   furniture that had to be kept looking alike by hand — and the dashboard was
   the one missing the notification bell, the toasts and the CSRF stamping that
   the rest of the system gets for free. */
$pageTitle = 'Dashboard';
include __DIR__ . '/../../includes/header.php';
?>

<!-- ── Welcome ─────────────────────────────────────────────────────────── -->
<section class="wk-hero">
    <div class="wk-hero-text">
        <div class="k">Welcome to the</div>
        <h1><?= e(getSetting('company_name', 'Mascardi')) ?> Workshop</h1>
        <p>Every vehicle on the floor, from the day it is booked in to the day it is billed.</p>
        <a class="wk-hero-cta" href="<?= BASE_URL ?>/modules/jobs/dashboard.php">
            Open the floor <i class="fa fa-arrow-right-long" aria-hidden="true"></i>
        </a>
    </div>
    <div class="wk-hero-art" aria-hidden="true">
        <svg viewBox="0 0 420 180" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle cx="330" cy="54" r="76" fill="#ffffff" fill-opacity=".42"/>
            <circle cx="248" cy="138" r="52" fill="#ffffff" fill-opacity=".28"/>
            <g stroke="#1740b8" stroke-opacity=".30" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" fill="none">
                <!-- the lift -->
                <path d="M196 146 H364"/>
                <path d="M280 146 V118"/>
                <path d="M252 118 H308"/>
                <!-- the vehicle -->
                <path d="M224 112 l12 -27 a9 9 0 0 1 8 -5 h72 a9 9 0 0 1 8 5 l12 27"/>
                <path d="M216 112 h128 a7 7 0 0 1 7 7 v10 a5 5 0 0 1 -5 5 h-132 a5 5 0 0 1 -5 -5 v-10 a7 7 0 0 1 7 -7 z"/>
                <path d="M243 85 h74"/>
                <circle cx="248" cy="134" r="10"/>
                <circle cx="312" cy="134" r="10"/>
            </g>
            <g stroke="#1740b8" stroke-opacity=".20" stroke-width="2.2" stroke-linecap="round" fill="none">
                <path d="M372 96 l16 -16 m-22 10 a9 9 0 0 1 12 -12 l14 -14 6 6 -14 14 a9 9 0 0 1 -12 12 z"/>
                <circle cx="200" cy="52" r="13"/>
                <path d="M200 39 v-7 M200 72 v-7 M187 52 h-7 M220 52 h-7"/>
            </g>
        </svg>
    </div>
</section>

<!-- ── The four figures ────────────────────────────────────────────────── -->
<div class="wk-grid wk-stats">
<?php foreach ($stats as [$label, $value, $chip, $icon, $bg, $fg, $href]): ?>
    <a class="wk-card wk-stat" href="<?= e($href) ?>">
        <span class="wk-stat-ico" style="background:<?= $bg ?>;color:<?= $fg ?>"><i class="fa <?= $icon ?>" aria-hidden="true"></i></span>
        <span class="wk-stat-body">
            <span class="wk-stat-top">
                <span class="wk-stat-value"><?= number_format((float)$value) ?></span>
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

<!-- ── Row one ─────────────────────────────────────────────────────────── -->
<div class="wk-grid wk-row-a">

    <!-- Job cards opened -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-chart-line" aria-hidden="true"></i>Job cards opened</h2>
            <div class="wk-panel-tools">
                <form method="get" style="margin:0">
                    <select class="wk-pill" name="p" onchange="this.form.submit()" aria-label="Period">
                        <?php /* (string) because PHP turns a numeric array key into an int,
                                 and '30' === 30 is false — which left the box reading
                                 "This month" while a ninety-day chart was on screen. */
                        foreach (['month' => 'This month', '30' => 'Last 30 days', '90' => 'Last 90 days'] as $k => $v): ?>
                        <option value="<?= $k ?>"<?= (string)$k === $period ? ' selected' : '' ?>><?= e($v) ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <?php if ($lineTotal > 0): ?>
                <button class="wk-pill" type="button" data-tv="tvLine" aria-expanded="false">Table</button>
                <?php endif; ?>
            </div>
        </div>
        <div class="wk-panel-body">
            <?php if ($lineTotal > 0): ?>
            <div class="wk-plot"><canvas id="wkLine" aria-label="Job cards opened per day, <?= e($periodLabel) ?>" role="img"></canvas></div>
            <div class="wk-table-view" id="tvLine" hidden>
                <table class="wk-tv"><caption class="visually-hidden">Job cards opened per day</caption>
                    <thead><tr><th>Day</th><th class="n">Job cards</th></tr></thead>
                    <tbody>
                    <?php foreach ($lineLabels as $ix => $lb): if (!$linePoints[$ix]) continue; ?>
                        <tr><td><?= e($lb) ?></td><td class="n"><?= (int)$linePoints[$ix] ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><th>Total</th><td class="n"><?= (int)$lineTotal ?></td></tr></tfoot>
                </table>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-chart-line" aria-hidden="true"></i>
                <div>No job cards opened <?= e(strtolower($periodLabel)) ?>.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Calendar -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-calendar-days" aria-hidden="true"></i>Booked in</h2>
            <div class="wk-panel-tools">
                <a class="wk-link" href="<?= BASE_URL ?>/modules/service_bookings/index.php">All bookings</a>
            </div>
        </div>
        <div class="wk-panel-body">
            <?php
            $prevM = date('Y-m', strtotime($calFirst . ' -1 month'));
            $nextM = date('Y-m', strtotime($calFirst . ' +1 month'));
            ?>
            <div class="wk-cal-head">
                <strong><?= date('F Y', $monthTs) ?></strong>
                <span class="wk-cal-nav">
                    <a href="?m=<?= $prevM ?>&amp;p=<?= e($period) ?>" aria-label="Previous month"><i class="fa fa-chevron-left" aria-hidden="true"></i></a>
                    <a href="?m=<?= $nextM ?>&amp;p=<?= e($period) ?>" aria-label="Next month"><i class="fa fa-chevron-right" aria-hidden="true"></i></a>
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
                    $iso    = date('Y-m-', $monthTs) . str_pad((string)$day, 2, '0', STR_PAD_LEFT);
                    $isDay  = $iso === date('Y-m-d');
                    $n      = (int)($calBook[$iso] ?? 0);
                    $cls    = 'd' . ($isDay ? ' today' : '');
                    $title  = $n > 0 ? $n . ' booked in on ' . date('j M', strtotime($iso)) : '';
                    if ($n > 0) {
                        printf('<td><a class="%s" href="%s/modules/service_bookings/index.php?date=%s" title="%s">%d<span class="bk"></span></a></td>',
                               $cls, BASE_URL, $iso, e($title), $day);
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
            <div class="wk-cal-key"><span class="bk"></span> a day with vehicles booked in</div>
        </div>
    </section>

    <!-- Latest job cards -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-clock-rotate-left" aria-hidden="true"></i>Latest in</h2>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= BASE_URL ?>/modules/jobs/index.php">All job cards</a></div>
        </div>
        <div class="wk-panel-body">
            <?php if ($recent): ?>
            <div class="wk-feed">
            <?php foreach ($recent as $r):
                [$sLabel, $sCls] = $statusChip[$r['status']] ?? [ucfirst((string)$r['status']), 'wk-chip-mute'];
                $vehicle = trim(($r['make'] ?? '') . ' ' . ($r['model'] ?? '')) ?: 'Vehicle';
                $ident   = $r['registration_number'] ?: ($r['chassis_number'] ?: ($r['job_number'] ?? ''));
            ?>
                <a class="wk-feed-row" href="<?= BASE_URL ?>/modules/jobs/view.php?id=<?= (int)$r['id'] ?>">
                    <span class="wk-feed-ico"><i class="fa fa-car-side" aria-hidden="true"></i></span>
                    <span class="wk-feed-main">
                        <strong><?= e($vehicle) ?></strong>
                        <span><?= e($r['job_number'] ?: '—') ?><?= $ident && $ident !== $r['job_number'] ? ' · ' . e($ident) : '' ?></span>
                    </span>
                    <span class="wk-feed-side">
                        <span class="wk-chip <?= $sCls ?>"><?= e($sLabel) ?></span>
                        <span class="ago"><?= e(wkAgo($r['created_at'])) ?></span>
                    </span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-screwdriver-wrench" aria-hidden="true"></i>
                <div>No job cards yet.<?= canAccess('jobs') ? ' <a class="wk-link" href="' . BASE_URL . '/modules/jobs/add.php">Open the first one</a>.' : '' ?></div></div>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- ── Row two ─────────────────────────────────────────────────────────── -->
<div class="wk-grid wk-row-b">

    <!-- Checks by kind -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-clipboard-check" aria-hidden="true"></i>Checks carried out
                <span class="wk-sub-note">last 6 months</span></h2>
            <?php if ($donutTotal > 0): ?>
            <div class="wk-panel-tools"><button class="wk-pill" type="button" data-tv="tvDonut" aria-expanded="false">Table</button></div>
            <?php endif; ?>
        </div>
        <div class="wk-panel-body">
            <?php if ($donutTotal > 0): ?>
            <div class="wk-donut-wrap">
                <div class="wk-donut">
                    <canvas id="wkDonut" aria-label="Assessments by kind over six months" role="img"></canvas>
                    <div class="wk-donut-centre"><strong><?= number_format($donutTotal) ?></strong><span>checks</span></div>
                </div>
                <div class="wk-legend">
                <?php foreach ($donut as $d): $pc = $donutTotal ? round($d['n'] / $donutTotal * 100) : 0; ?>
                    <a class="wk-legend-row" href="<?= BASE_URL ?>/modules/assessments/index.php?type=<?= e($d['type']) ?>" title="<?= e($d['long']) ?>">
                        <span class="sw" style="background:var(--wk-s<?= $d['slot'] ?>)"></span>
                        <span class="nm"><?= e($d['short']) ?></span>
                        <span class="vl"><?= (int)$d['n'] ?></span>
                        <span class="pc"><?= $pc ?>%</span>
                    </a>
                <?php endforeach; ?>
                </div>
            </div>
            <div class="wk-table-view" id="tvDonut" hidden>
                <table class="wk-tv"><caption class="visually-hidden">Assessments by kind</caption>
                    <thead><tr><th>Check</th><th>Full name</th><th class="n">Count</th><th class="n">Share</th></tr></thead>
                    <tbody>
                    <?php foreach ($donut as $d): ?>
                        <tr>
                            <td><span class="sw" style="background:var(--wk-s<?= $d['slot'] ?>)"></span><?= e($d['short']) ?></td>
                            <td><?= e($d['long']) ?></td>
                            <td class="n"><?= (int)$d['n'] ?></td>
                            <td class="n"><?= $donutTotal ? round($d['n'] / $donutTotal * 100) : 0 ?>%</td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-clipboard-check" aria-hidden="true"></i>
                <div>No checks recorded in the last six months.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Six months -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <!-- The range is on the x axis already; the head carries the key instead. -->
            <h2><i class="fa fa-chart-column" aria-hidden="true"></i>Work and billing</h2>
            <?php if ($barTotal > 0): ?>
            <div class="wk-key">
                <span><i style="background:var(--wk-s1)"></i>Job cards</span>
                <span><i style="background:var(--wk-s2)"></i>Invoices</span>
            </div>
            <div class="wk-panel-tools">
                <button class="wk-pill" type="button" data-tv="tvBar" aria-expanded="false">Table</button>
            </div>
            <?php endif; ?>
        </div>
        <div class="wk-panel-body">
            <?php if ($barTotal > 0): ?>
            <div class="wk-plot"><canvas id="wkBar" aria-label="Job cards and invoices by month" role="img"></canvas></div>
            <div class="wk-table-view" id="tvBar" hidden>
                <table class="wk-tv"><caption class="visually-hidden">Job cards and invoices by month</caption>
                    <thead><tr><th>Month</th><th class="n">Job cards</th><th class="n">Invoices</th></tr></thead>
                    <tbody>
                    <?php foreach ($barLabels as $ix => $lb): ?>
                        <tr><td><?= e($lb) ?></td><td class="n"><?= (int)$barJobs[$ix] ?></td><td class="n"><?= (int)$barInv[$ix] ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-chart-column" aria-hidden="true"></i>
                <div>Nothing to compare yet — no job cards or invoices in the last six months.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Quick links -->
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

<?php
/* The chart colours are read off the stylesheet rather than repeated here, so
   the legend swatches beside them can never drift out of step. */
?>
<script src="<?= BASE_URL ?>/assets/vendor/chartjs/chart.umd.min.js?v=4.4.0"></script>
<script>
(function () {
    'use strict';
    if (!window.Chart) return;
    var css = getComputedStyle(document.body);
    var tok = function (n) { return css.getPropertyValue(n).trim(); };
    var S = [tok('--wk-s1'), tok('--wk-s2'), tok('--wk-s3'), tok('--wk-s4')];
    var INK2 = tok('--wk-ink-2'), GRID = tok('--wk-grid'), AXIS = tok('--wk-axis');
    var SURFACE = tok('--wk-surface');

    Chart.defaults.font.family = "'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif";
    Chart.defaults.font.size = 11;
    Chart.defaults.color = INK2;
    Chart.defaults.animation = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? false : { duration: 420 };

    var tip = {
        backgroundColor: '#101828', padding: 10, cornerRadius: 8, displayColors: true,
        boxWidth: 8, boxHeight: 8, boxPadding: 4, titleFont: { weight: '600' }
    };
    /* Solid hairlines. A dashed grid reads as a threshold or a projection when
       it is only a grid. */
    var gridX = { display: false, drawBorder: false };
    var gridY = { color: GRID, drawBorder: false, drawTicks: false };

    var line = document.getElementById('wkLine');
    if (line) {
        new Chart(line, {
            type: 'line',
            data: {
                labels: <?= json_encode($lineLabels) ?>,
                datasets: [{
                    label: 'Job cards',
                    data: <?= json_encode($linePoints) ?>,
                    borderColor: S[0], borderWidth: 2,
                    backgroundColor: 'rgba(37,125,224,.08)', fill: true,
                    /* Monotone, not a free spline: a plain tension curve dips
                       below zero between a busy day and a quiet one, drawing
                       job cards that were never opened. */
                    cubicInterpolationMode: 'monotone',
                    pointRadius: 0, pointHoverRadius: 5,
                    pointBackgroundColor: S[0], pointBorderColor: SURFACE, pointBorderWidth: 2,
                    pointHitRadius: 24
                }]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: { legend: { display: false }, tooltip: tip },
                scales: {
                    x: { grid: gridX, border: { color: AXIS }, ticks: { maxRotation: 0, autoSkipPadding: 18 } },
                    y: { beginAtZero: true, grid: gridY, border: { display: false },
                         ticks: { precision: 0, padding: 6 } }
                }
            }
        });
    }

    var donut = document.getElementById('wkDonut');
    if (donut) {
        new Chart(donut, {
            type: 'doughnut',
            data: {
                labels: <?= json_encode(array_map(fn($d) => $d['short'] . ' — ' . $d['long'], $donut)) ?>,
                datasets: [{
                    data: <?= json_encode(array_map(fn($d) => $d['n'], $donut)) ?>,
                    backgroundColor: S,
                    /* A 2px ring the colour of the surface, not a border drawn
                       round each arc — the gap is the separator. */
                    borderColor: SURFACE, borderWidth: 2, hoverOffset: 4
                }]
            },
            options: {
                responsive: true, maintainAspectRatio: false, cutout: '68%',
                plugins: { legend: { display: false }, tooltip: tip }
            }
        });
    }

    var bar = document.getElementById('wkBar');
    if (bar) {
        new Chart(bar, {
            type: 'bar',
            data: {
                labels: <?= json_encode($barLabels) ?>,
                datasets: [
                    { label: 'Job cards', data: <?= json_encode($barJobs) ?>, backgroundColor: S[0],
                      borderRadius: 4, borderSkipped: 'bottom', maxBarThickness: 16 },
                    { label: 'Invoices',  data: <?= json_encode($barInv) ?>,  backgroundColor: S[1],
                      borderRadius: 4, borderSkipped: 'bottom', maxBarThickness: 16 }
                ]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                /* The key is HTML in the panel head, not drawn on the canvas:
                   it survives a screen reader, a text zoom and a failed script. */
                plugins: { legend: { display: false }, tooltip: tip },
                scales: {
                    x: { grid: gridX, border: { color: AXIS }, stacked: false },
                    y: { beginAtZero: true, grid: gridY, border: { display: false },
                         ticks: { precision: 0, padding: 6 } }
                }
            }
        });
    }

    /* Table twins. The chart is the quick read; the table is the one that
       survives colour blindness, printing and a screen reader. */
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
<?php
include __DIR__ . '/../../includes/footer.php';
