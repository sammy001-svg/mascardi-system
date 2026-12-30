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
    wkLeaveWorkspace();
    setFlash('error', 'The workshop is not open to your account.');
    redirect(BASE_URL . '/index.php');
}

/* Opening the dashboard is stepping into the workshop. From here every page
   wears the workshop's interface, menu and all, until the person chooses
   "Back to the main system". Not just the pages whose address happens to
   read /modules/workshop/. */
wkEnterWorkspace();

$db = getDB();

/* Booking statuses follow the job cards and invoices (includes/booking_status.php);
   brought up to date at most every five minutes from here, so the no-shows
   counted below are bookings whose car really never came in. */
require_once __DIR__ . '/../../includes/booking_status.php';
bkSyncOpen($db, 300);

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
/* Vehicles on the floor: cars checked in with a job card under way, each car
   once (includes/workshop_floor.php), the same figure as the admin home. A car
   leaves it when it is checked out or its last job card is closed. */
require_once __DIR__ . '/../../includes/workshop_floor.php';
$openJobs  = wsFloorCount($db);
$openWeek  = wsFloorArrivals($db, 7);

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

/* [label, value, chip, icon, tone, where it goes]
   chip = [text, tone (up|down|flat), what it means on hover] or null
   tone = t1..t4, matched to the four chart series. A colour written in here
   could not know which theme it was going to be rendered in. */
$stats = [
    ['Vehicles on the floor', $openJobs,
     $openWeek > 0 ? ['+' . (int)$openWeek . ' this week', 'up', 'cars that came in over the last seven days'] : null,
     'fa-car-side',       't1', BASE_URL . '/modules/cars/index.php?section=workshop'],

    ['Bookings this month',   $bookMonth,
     wkChipPct(wkDelta($bookMonth, $bookPrev)),
     'fa-calendar-check', 't2', BASE_URL . '/modules/service_bookings/index.php?range=this_month'],

    ['Mechanics available',   $mechanics,
     $mechAll > 0 ? [(int)$mechanics . '/' . (int)$mechAll, 'flat', 'active out of everybody on the books'] : null,
     'fa-user-gear',      't3', BASE_URL . '/modules/mechanics/index.php'],

    ['Parts outstanding',     $partsOpen,
     $partsWeek > 0 ? ['+' . (int)$partsWeek . ' this week', 'up', 'parts requested in the last seven days'] : null,
     'fa-gears',          't4', BASE_URL . '/modules/parts_requests/index.php'],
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
// CS checks are recorded on the Quick Assessment form now (assessments/cs.php).
require_once __DIR__ . '/../quick_assessments/_schema.php';
[$__csFrom, $__csTo] = array_values(wkRows($db, "SELECT DATE_SUB(CURDATE(), INTERVAL 6 MONTH) f, CURDATE() t")[0] ?? ['', '']);
if ($__csFrom !== '') {
    $assessCounts['client_service'] = (int)($assessCounts['client_service'] ?? 0) + qaCsCount($db, (string)$__csFrom, (string)$__csTo);
}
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

/* ── What actually needs a person ────────────────────────────────────────── */
/* This is what the separate floor board existed to say. It was a second
   dashboard for the same room, and two dashboards means two answers to "how is
   the workshop doing" and a daily argument about which is right. The board's
   seven triage lists are elsewhere in the system already — on the job cards
   list, the parts list, the bookings list — so what is carried over here is the
   one thing none of them has: the sentence that sends you to the right one.
   Each line is a count of rows, phrased as the thing somebody has to do, and
   ordered by how much it costs to leave undone. A line only appears when the
   person looking can reach the page it points at. */
$aOverdue  = wkNum($db, "SELECT COUNT(*) FROM workshop_jobs
                         WHERE status NOT IN ('completed','cancelled')
                           AND end_date IS NOT NULL AND end_date < CURDATE()");
$aNoMech   = wkNum($db, "SELECT COUNT(*) FROM workshop_jobs
                         WHERE status NOT IN ('completed','cancelled')
                           AND (mechanic_id IS NULL OR mechanic_id = 0)");
$aPartsNew = wkNum($db, "SELECT COUNT(*) FROM parts_requests WHERE status = 'pending'");
$aNoShow   = wkNum($db, "SELECT COUNT(*) FROM service_bookings
                         WHERE preferred_date < CURDATE()
                           AND status IN ('pending','confirmed')");
$aOutStock = wkNum($db, "SELECT COUNT(*) FROM inventory WHERE quantity <= 0");
$aCritical = wkNum($db, "SELECT COUNT(*) FROM car_issues
                         WHERE status NOT IN ('closed','resolved') AND severity = 'critical'");
/* Ninety days on purpose: a job finished two years ago and never invoiced is
   history, not a task, and listing it alongside the collectable ones buries
   them. */
$aUnbilled = wkNum($db, "SELECT COUNT(*) FROM workshop_jobs j
                         WHERE j.status = 'completed'
                           AND j.updated_at >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
                           AND NOT EXISTS (SELECT 1 FROM invoices i WHERE i.job_id = j.id)");

/** One line of the band: [count, icon, tone, sentence, where it goes]. */
$attn = [];
$add = function (float $n, string $ico, string $tone, callable $say, string $url, bool $may = true) use (&$attn) {
    if ($n < 1 || !$may) return;
    $attn[] = [(int)$n, $ico, $tone, $say((int)$n), $url];
};
$add($aCritical, 'fa-triangle-exclamation', 'critical',
     fn($n) => $n === 1 ? 'critical fault still open' : 'critical faults still open',
     BASE_URL . '/modules/issues/index.php', canAccess('issues'));
$add($aOverdue, 'fa-clock', 'critical',
     fn($n) => $n === 1 ? 'job card past its promised date' : 'job cards past their promised date',
     BASE_URL . '/modules/jobs/index.php', canAccess('jobs'));
$add($aOutStock, 'fa-boxes-stacked', 'serious',
     fn($n) => $n === 1 ? 'part has run out completely' : 'parts have run out completely',
     BASE_URL . '/modules/inventory/index.php', canAccess('inventory'));
$add($aNoMech, 'fa-user-slash', 'serious',
     fn($n) => $n === 1 ? 'open job card with nobody on it' : 'open job cards with nobody on them',
     BASE_URL . '/modules/jobs/index.php', canAccess('jobs'));
$add($aPartsNew, 'fa-gears', 'warn',
     fn($n) => $n === 1 ? 'parts request waiting for approval' : 'parts requests waiting for approval',
     BASE_URL . '/modules/parts_requests/index.php', canAccess('parts_requests'));
$add($aNoShow, 'fa-calendar-xmark', 'warn',
     fn($n) => $n === 1 ? 'booked vehicle never came in' : 'booked vehicles never came in',
     BASE_URL . '/modules/service_bookings/index.php', canAccess('service_bookings'));
$add($aUnbilled, 'fa-file-invoice-dollar', 'info',
     fn($n) => $n === 1 ? 'finished job has not been invoiced' : 'finished jobs have not been invoiced',
     BASE_URL . '/modules/jobs/index.php?status=completed', canAccess('jobs'));

/* ── The vehicles behind the welcome ─────────────────────────────────────── */
/* The hero carried a drawing of a car on a lift. Photographs of the yard's own
   stock say more than a drawing can, and they stay current by themselves — the
   reel changes as the stock changes, with nobody maintaining it.

   One photograph per vehicle, so the reel is never the same car twice running,
   and vehicles on the workshop floor come first because that is the room this
   screen is about.

   Every file is opened before it is offered, not merely found. is_file() was
   the first guard here and it was not enough: a half-finished upload leaves a
   file on disk with a JPEG header and nothing behind it, which the browser
   cannot decode — and the system's own broken-image handler then greys it to
   a quarter opacity, so the reel shows a washed-out rectangle for a full dwell.
   getimagesize() reads the header and says so for the price of a few hundred
   bytes. The width floor is for the same reason from the other end: a 64px
   tracking pixel stretched across a wall screen is not a photograph of a car.
   The loop stops at six, so on a healthy yard it opens six files, not sixteen. */
require_once __DIR__ . '/../../includes/images.php';

/* $order is written here, never passed in — it names columns, which no bound
   parameter can do. */
$heroPick = function (string $order) use ($db): array {
    return wkRows($db, "SELECT c.id, c.make, c.model, c.year, c.registration_number, ci.file_path
                          FROM cars c
                          JOIN car_images ci ON ci.id = (SELECT ci2.id FROM car_images ci2
                                                          WHERE ci2.car_id = c.id
                                                          {$order} LIMIT 1)
                         WHERE COALESCE(c.status, '') NOT IN ('sold', 'archived')
                      ORDER BY (c.status = 'in_workshop') DESC, c.id DESC
                         LIMIT 16");
};
$heroRows = $heroPick('ORDER BY ci2.sort_order ASC, ci2.is_primary DESC, ci2.id ASC');
/* sort_order arrived with the gallery reordering, and it is added by a
   migration a dashboard has no business running. Where it is not there yet,
   fall back to the ordering every query used before it existed. */
if (!$heroRows) $heroRows = $heroPick('ORDER BY ci2.is_primary DESC, ci2.id ASC');

$heroCars = [];
foreach ($heroRows as $r) {
    if (!$r['file_path']) continue;
    $size = @getimagesize(BASE_PATH . '/uploads/cars/' . $r['file_path']);
    if (!$size || (int)$size[0] < 640) continue;
    $heroCars[] = $r;
    if (count($heroCars) === 6) break;
}

/* The dashboard goes through the same chrome as every other page. It used to
   build its own document, which meant the workshop had two sets of screen
   furniture that had to be kept looking alike by hand — and the dashboard was
   the one missing the notification bell, the toasts and the CSRF stamping that
   the rest of the system gets for free. */
$pageTitle = 'Dashboard';
include __DIR__ . '/../../includes/header.php';
?>

<!-- ── Welcome ─────────────────────────────────────────────────────────── -->
<section class="wk-hero<?= $heroCars ? ' has-reel' : '' ?>">
    <?php if ($heroCars): ?>
    <?php /* Decorative, so no alt text and no place in the reading order: the
             welcome beside it already says where you are, and a screen reader
             announcing six vehicle photographs before the first figure would be
             six interruptions that tell nobody anything. */ ?>
    <div class="wk-hero-reel" id="wkReel" aria-hidden="true">
        <?php foreach ($heroCars as $i => $hc): $set = imgSrcset('cars', $hc['file_path']); ?>
        <div class="wk-hero-frame<?= $i === 0 ? ' on' : '' ?>">
            <img src="<?= BASE_URL ?>/uploads/cars/<?= e($hc['file_path']) ?>" alt=""
                 <?php if ($set): ?>srcset="<?= e($set) ?>" sizes="(max-width: 1100px) 100vw, 62vw"<?php endif; ?>
                 loading="<?= $i === 0 ? 'eager' : 'lazy' ?>" decoding="async">
        </div>
        <?php endforeach; ?>
    </div>
    <?php /* The photographs sit under a veil that is solid where the words are
             and clears to the right, so the welcome is read against the hero's
             own colour whatever the next picture turns out to be. */ ?>
    <div class="wk-hero-veil" aria-hidden="true"></div>
    <?php endif; ?>
    <div class="wk-hero-text">
        <div class="k">Welcome to the</div>
        <h1><?= e(getSetting('company_name', 'Mascardi')) ?> Workshop</h1>
        <p>Every vehicle on the floor, from the day it is booked in to the day it is billed.</p>
        <?php if ($attn): ?>
        <a class="wk-hero-cta" href="#wkAttn">
            <?= count($attn) === 1 ? 'One thing needs a look' : count($attn) . ' things need a look' ?>
            <i class="fa fa-arrow-down-long" aria-hidden="true"></i>
        </a>
        <?php else: ?>
        <a class="wk-hero-cta" href="<?= BASE_URL ?>/modules/jobs/index.php">
            Open job cards <i class="fa fa-arrow-right-long" aria-hidden="true"></i>
        </a>
        <?php endif; ?>
    </div>
    <?php /* The drawing is the understudy: it appears only when the yard has no
             photographs on file, so the hero is never an empty block. */ ?>
    <?php if (!$heroCars): ?>
    <div class="wk-hero-art" aria-hidden="true">
        <svg viewBox="0 0 420 180" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle cx="330" cy="54" r="76" fill="currentColor" fill-opacity=".12"/>
            <circle cx="248" cy="138" r="52" fill="currentColor" fill-opacity=".08"/>
            <g stroke="currentColor" stroke-opacity="1" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" fill="none">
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
            <g stroke="currentColor" stroke-opacity=".7" stroke-width="2.2" stroke-linecap="round" fill="none">
                <path d="M372 96 l16 -16 m-22 10 a9 9 0 0 1 12 -12 l14 -14 6 6 -14 14 a9 9 0 0 1 -12 12 z"/>
                <circle cx="200" cy="52" r="13"/>
                <path d="M200 39 v-7 M200 72 v-7 M187 52 h-7 M220 52 h-7"/>
            </g>
        </svg>
    </div>
    <?php endif; ?>
</section>

<!-- ── The four figures ────────────────────────────────────────────────── -->
<div class="wk-grid wk-stats">
<?php foreach ($stats as [$label, $value, $chip, $icon, $tone, $href]): ?>
    <a class="wk-card wk-stat" href="<?= e($href) ?>">
        <span class="wk-stat-ico <?= e($tone) ?>"><i class="fa <?= $icon ?>" aria-hidden="true"></i></span>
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

<!-- ── Needs attention ─────────────────────────────────────────────────── -->
<section class="wk-card wk-attn<?= $attn ? '' : ' clear' ?>" id="wkAttn">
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
    <p class="wk-attn-clear">Nothing is overdue, unassigned or waiting on an approval.</p>
    <?php endif; ?>
</section>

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
/* The hero's reel is driven here rather than inside the chart script below,
   because it must not stop working on a day the chart library does not load. */
?>
<script>
(function () {
    'use strict';
    /* ── The reel ────────────────────────────────────────────────────────────
       One photograph at a time, the next sliding in from the right. */
    var reel = document.getElementById('wkReel');
    var frames = reel ? [].slice.call(reel.children) : [];
    /* One photograph is a picture, not a reel — and somebody who has asked
       their machine to stop moving things has asked this to stop too. It still
       shows the first vehicle; it just stays on it. */
    if (frames.length > 1 && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        var at = 0, timer = null;
        var step = function () {
            var from = frames[at];
            at = (at + 1) % frames.length;
            var to = frames[at];
            from.classList.remove('on');
            from.classList.add('out');
            to.classList.add('on');
            /* Parked back on the right, ready to come round again. Done after
               the slide rather than at once, or the outgoing photograph would
               jump across the hero on its way to the starting line. */
            window.setTimeout(function () { from.classList.remove('out'); }, 1300);
        };
        var start = function () { if (!timer) timer = window.setInterval(step, 6500); };
        var stop  = function () { window.clearInterval(timer); timer = null; };
        /* A hidden tab is often a wall screen on a dimmed monitor or a window
           behind another. Browsers throttle the timer there rather than stop
           it, which leaves the reel to catch up in a rush when it comes back. */
        document.addEventListener('visibilitychange', function () {
            document.hidden ? stop() : start();
        });
        if (!document.hidden) start();
    }
}());
</script>

<?php
/* The chart colours are read off the stylesheet rather than repeated here, so
   the legend swatches beside them can never drift out of step. */
?>
<script src="<?= BASE_URL ?>/assets/vendor/chartjs/chart.umd.min.js?v=4.4.0"></script>
<script>
(function () {
    'use strict';
    if (!window.Chart) return;
    /* Every colour is read back out of the stylesheet rather than written here,
       so there is exactly one place each of them is defined — and so a theme
       change is a re-read rather than a second set of hex codes to maintain. */
    function palette() {
        var css = getComputedStyle(document.body);
        var tok = function (n) { return css.getPropertyValue(n).trim(); };
        return {
            S: [tok('--wk-s1'), tok('--wk-s2'), tok('--wk-s3'), tok('--wk-s4'), tok('--wk-s5')],
            ink2: tok('--wk-ink-2'), grid: tok('--wk-grid'), axis: tok('--wk-axis'),
            surface: tok('--wk-surface'), fill: tok('--wk-area'),
            tipBg: tok('--wk-tip-bg')
        };
    }
    var P = palette();
    var charts = [];

    Chart.defaults.color = P.ink2;
    Chart.defaults.font.family = "'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif";
    Chart.defaults.font.size = 11;
    Chart.defaults.animation = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? false : { duration: 420 };

    var tip = {
        backgroundColor: P.tipBg, padding: 10, cornerRadius: 8, displayColors: true,
        boxWidth: 8, boxHeight: 8, boxPadding: 4, titleFont: { weight: '600' }
    };
    /* Solid hairlines. A dashed grid reads as a threshold or a projection when
       it is only a grid. */
    var gridX = { display: false, drawBorder: false };
    var gridY = { color: P.grid, drawBorder: false, drawTicks: false };

    var line = document.getElementById('wkLine');
    if (line) {
        charts.push(new Chart(line, {
            type: 'line',
            data: {
                labels: <?= json_encode($lineLabels) ?>,
                datasets: [{
                    label: 'Job cards',
                    data: <?= json_encode($linePoints) ?>,
                    borderColor: P.S[0], backgroundColor: P.fill, borderWidth: 2, fill: true,
                    /* Monotone, not a free spline: a plain tension curve dips
                       below zero between a busy day and a quiet one, drawing
                       job cards that were never opened. */
                    cubicInterpolationMode: 'monotone',
                    pointRadius: 0, pointHoverRadius: 5, pointBorderWidth: 2,
                    pointBackgroundColor: P.S[0], pointBorderColor: P.surface,
                    pointHitRadius: 24
                }]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: { legend: { display: false }, tooltip: tip },
                scales: {
                    x: { grid: gridX, border: { color: P.axis }, ticks: { maxRotation: 0, autoSkipPadding: 18 } },
                    y: { beginAtZero: true, grid: gridY, border: { display: false },
                         ticks: { precision: 0, padding: 6 } }
                }
            }
        }));
    }

    var donut = document.getElementById('wkDonut');
    if (donut) {
        charts.push(new Chart(donut, {
            type: 'doughnut',
            data: {
                labels: <?= json_encode(array_map(fn($d) => $d['short'] . ' — ' . $d['long'], $donut)) ?>,
                datasets: [{
                    data: <?= json_encode(array_map(fn($d) => $d['n'], $donut)) ?>,
                    backgroundColor: P.S,
                    /* A 2px ring the colour of the surface, not a border drawn
                       round each arc — the gap is the separator. */
                    borderColor: P.surface, borderWidth: 2, hoverOffset: 4
                }]
            },
            options: {
                responsive: true, maintainAspectRatio: false, cutout: '68%',
                plugins: { legend: { display: false }, tooltip: tip }
            }
        }));
    }

    var bar = document.getElementById('wkBar');
    if (bar) {
        charts.push(new Chart(bar, {
            type: 'bar',
            data: {
                labels: <?= json_encode($barLabels) ?>,
                datasets: [
                    { label: 'Job cards', data: <?= json_encode($barJobs) ?>, backgroundColor: P.S[0],
                      borderRadius: 4, borderSkipped: 'bottom', maxBarThickness: 16 },
                    { label: 'Invoices',  data: <?= json_encode($barInv) ?>,  backgroundColor: P.S[1],
                      borderRadius: 4, borderSkipped: 'bottom', maxBarThickness: 16 }
                ]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                /* The key is HTML in the panel head, not drawn on the canvas:
                   it survives a screen reader, a text zoom and a failed script. */
                plugins: { legend: { display: false }, tooltip: tip },
                scales: {
                    x: { grid: gridX, border: { color: P.axis }, stacked: false },
                    y: { beginAtZero: true, grid: gridY, border: { display: false },
                         ticks: { precision: 0, padding: 6 } }
                }
            }
        }));
    }

    /* ── Re-painting ─────────────────────────────────────────────────────────
       Chart.js writes to a canvas, and no stylesheet reaches inside one after
       it is drawn: without this, switching to light would leave three dark
       charts sitting in a white page.

       This runs on a theme change only, never at load — the charts are built
       with the colours above already on them. Handing Chart.js a dataset with
       no colour and painting it a frame later looks tidier and is not: the
       animator takes the missing value as the start of a colour transition,
       has nothing to interpolate from, and throws on its first tick, leaving
       three blank canvases. */
    function paint() {
        P = palette();
        Chart.defaults.color = P.ink2;
        charts.forEach(function (c) {
            c.options.plugins.tooltip.backgroundColor = P.tipBg;
            if (c.config.type === 'line') {
                var d = c.data.datasets[0];
                d.borderColor = P.S[0];
                d.backgroundColor = P.fill;
                d.pointBackgroundColor = P.S[0];
                d.pointBorderColor = P.surface;
            } else if (c.config.type === 'doughnut') {
                c.data.datasets[0].backgroundColor = P.S;
                c.data.datasets[0].borderColor = P.surface;
            } else {
                c.data.datasets.forEach(function (d, i) { d.backgroundColor = P.S[i]; });
            }
            if (c.options.scales) {
                if (c.options.scales.x) c.options.scales.x.border = { color: P.axis };
                if (c.options.scales.y) c.options.scales.y.grid.color = P.grid;
            }
            c.update('none');
        });
    }

    /* The switch in the top bar sets data-theme on <html>; watching the
       attribute means this needs no hook into the toggle itself. */
    new MutationObserver(paint).observe(document.documentElement, {
        attributes: true, attributeFilter: ['data-theme']
    });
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
