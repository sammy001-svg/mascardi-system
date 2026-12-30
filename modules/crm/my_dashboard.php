<?php
/**
 * The Sales & CRM dashboard: the portal's front door.
 *
 * What a sales day needs, in the order it needs it: who to call back, what has
 * come in, where every lead sits in the pipeline, where they come from, and
 * what was done about them. Every number is a count of real rows, and a panel
 * with nothing to show says so rather than drawing a flat line.
 *
 * Who sees what:
 *   Customer Relations   their own leads, in the portal (their whole system)
 *   admin / super admin  everybody's; opening this steps them into the portal
 *   other sales roles    everybody's, as before, in their own office interface
 *
 * Figures come from _dash_data.php; this file only draws them.
 */

require_once __DIR__ . '/../../includes/functions.php';
// All three portals' rules, so "which interface is this?" is answered the
// same way here, before the header, as it is in the header.
require_once __DIR__ . '/../workshop/_shell.php';
require_once __DIR__ . '/../finance/_shell.php';
require_once __DIR__ . '/_shell.php';
requireLogin();

if (!canAccess('crm')) {
    crmLeaveWorkspace();
    setFlash('error', 'Sales & CRM is not open to your account.');
    redirect(BASE_URL . '/index.php');
}

/* Opening the dashboard is stepping into the portal, for the administration
   tier: from here every page wears its menu until "Back to the main system".
   Nobody else is taken in. Done before anything asks which interface this
   request wears. */
crmEnterWorkspace();
$crmLookOutsidePortal = true;   // the sales roles get the same panels in their own frame

require_once __DIR__ . '/_dash_data.php';
require_once BASE_PATH . '/includes/images.php';

$db   = getDB();
$me   = authUser();
$uid  = (int)$me['id'];
$role = (string)$me['role'];

$period = in_array((string)($_GET['p'] ?? ''), ['30', '90'], true) ? (string)$_GET['p'] : 'month';
$periodLabel = ['month' => 'This month', '30' => 'Last 30 days', '90' => 'Last 90 days'][$period];
$calYm  = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['m'] ?? '')) ? (string)$_GET['m'] : '';

$D      = crmDashData($db, $me, $period, $calYm);
$photos = crmdHeroPhotos($db);
$stages = crmdStages();
$mine   = $D['mine'];
$b      = BASE_URL;

$short = static function (float $v): string {
    $a = abs($v);
    if ($a >= 1e6) return 'KES ' . rtrim(rtrim(number_format($v / 1e6, 1), '0'), '.') . 'M';
    if ($a >= 1e3) return 'KES ' . number_format($v / 1e3, 0) . 'K';
    return 'KES ' . number_format($v);
};
$chip = static function (string $stage) use ($stages): string {
    [$label, $tone] = $stages[$stage] ?? [ucwords(str_replace('_', ' ', $stage)) ?: 'Unstaged', 'mute'];
    return '<span class="wk-chip wk-chip-' . e($tone) . '">' . e($label) . '</span>';
};
$initials = static function (string $name): string {
    $out = '';
    foreach (array_slice(preg_split('/\s+/', trim($name)) ?: [], 0, 2) as $p) $out .= mb_strtoupper(mb_substr($p, 0, 1));
    return $out !== '' ? $out : '?';
};

/* ── What needs a person ─────────────────────────────────────────────────── */
/* Each line is a count phrased as the thing somebody has to do, ordered by
   what it costs to leave undone, and shown only when the person looking can
   reach the page it points at. */
$A = $D['attn'];
$attn = [];
$add = function (int $n, string $ico, string $tone, string $one, string $many, string $url, bool $may = true) use (&$attn) {
    if ($n < 1 || !$may) return;
    $attn[] = [number_format($n), $ico, $tone, $n === 1 ? $one : $many, $url];
};
$add($A['overdue'], 'fa-phone-slash', 'critical', 'follow-up is overdue', 'follow-ups are overdue',
     $b . '/modules/crm/my_tasks.php?tab=overdue');
$add($A['pendingRes'], 'fa-hourglass-half', 'serious', 'reservation is waiting for approval', 'reservations are waiting for approval',
     $b . '/modules/reservations/index.php');
$add($A['noDate'], 'fa-fire', 'serious', 'hot lead has no follow-up date', 'hot leads have no follow-up date',
     $b . '/modules/crm/leads.php?stage=hot');
$add($A['unowned'], 'fa-user-slash', 'warn', 'active lead has nobody on it', 'active leads have nobody on them',
     $b . '/modules/crm/leads.php?clear=1');
$add($A['stale'], 'fa-snowflake', 'warn', 'lead has gone a week without contact', 'leads have gone a week without contact',
     $b . '/modules/crm/my_tasks.php?tab=stale');
$add($A['importsLate'], 'fa-ship', 'warn', 'import order is past its arrival date', 'import orders are past their arrival date',
     $b . '/modules/import_orders/index.php', canAccess('trade_in'));
$add($A['inquiries'], 'fa-inbox', 'info', 'website inquiry is unanswered', 'website inquiries are unanswered',
     $b . '/modules/showroom/index.php', canAccess('showroom') || hasRole(['general_manager', 'sales_manager', 'customer_relations']));
$add($A['tdToday'], 'fa-car-side', 'info', 'test drive is booked for today', 'test drives are booked for today',
     $b . '/modules/crm/test_drives.php');
// The delivery protocol steps waiting on this person, one line each: they are
// named handovers, not a count.
$dpItems = [];
try {
    require_once BASE_PATH . '/includes/notifications.php';
    $dpItems = getPendingDeliveryProtocolActions($role, $mine ? $uid : 0);
} catch (\Throwable $e) { $dpItems = []; }

/* ── The calendar's day card ─────────────────────────────────────────────── */
$calMonth = $D['cal']['month'];
$calJson  = [];
foreach ($D['cal']['days'] as $iso => $day) {
    $calJson[$iso] = [
        'label' => (new DateTimeImmutable($iso))->format('l, j F'),
        'fu'    => array_slice($day['fu'] ?? [], 0, 5), 'fuMore' => max(0, count($day['fu'] ?? []) - 5),
        'td'    => array_slice($day['td'] ?? [], 0, 4), 'tdMore' => max(0, count($day['td'] ?? []) - 4),
    ];
}
$todayIso = $D['today']->format('Y-m-d');
/** Where a day goes when clicked: its test drives, or the follow-up list that holds it. */
$dayUrl = function (string $iso, array $day) use ($b, $todayIso): string {
    if (!empty($day['td']) && empty($day['fu'])) return $b . '/modules/crm/test_drives.php';
    $diff = (int)round((strtotime($iso) - strtotime($todayIso)) / 86400);
    $tab = $diff < 0 ? 'overdue' : ($diff === 0 ? 'today' : ($diff === 1 ? 'tomorrow' : ($diff <= 7 ? 'this_week' : 'upcoming')));
    return $b . '/modules/crm/my_tasks.php?tab=' . $tab;
};

/* ── Where somebody goes next ────────────────────────────────────────────── */
$inPortal = crmChromeActive();
$quick = array_values(array_filter([
    canWrite('crm') ? ['New lead', 'fa-user-plus', $b . '/modules/crm/add_lead.php', ''] : null,
    ($inPortal && canWrite('crm')) ? ['Walk-in capture', 'fa-person-walking-arrow-right', '#', 'walkin'] : null,
    ['Book a test drive', 'fa-car-side', $b . '/modules/crm/test_drives.php', ''],
    ['Follow-ups', 'fa-list-check', $b . '/modules/crm/my_tasks.php', ''],
    canAccess('whatsapp') ? ['WhatsApp', 'fab fa-whatsapp', $b . '/modules/whatsapp/index.php', ''] : null,
    canAccess('cars') ? ['Vehicle stock', 'fa-car', $b . '/modules/cars/index.php', ''] : null,
]));
$quick = array_slice($quick, 0, 6);

/* ── The lead target (_compliance.php) ───────────────────────────────────── */
/* An agent sees their own week first thing; the general manager and the
   administrators see every agent's, with the ones behind in red. */
require_once __DIR__ . '/_compliance.php';
$cmp = null; $cmpList = []; $cmpTeam = null;
try {
    if ($role === 'customer_relations') {
        crmcEnsureSchema($db);
        $agentRow = ['id' => $uid, 'name' => (string)$me['name'], 'created_at' => null];
        try {
            $st = $db->prepare("SELECT created_at FROM users WHERE id = ?");
            $st->execute([$uid]);
            $agentRow['created_at'] = $st->fetchColumn() ?: null;
        } catch (\Throwable $e) {}
        $cmp     = crmcAgentStatus($db, $agentRow);
        $cmpList = $cmp['inactive'] > 0 ? crmcInactiveLeads($db, $uid, $cmp['inactive_days'], 8) : [];
    } elseif (crmcCanView()) {
        $cmpTeam = crmcWeekReport($db, crmcClock($db)['monday']);
    }
} catch (\Throwable $e) {
    error_log('dashboard compliance: ' . $e->getMessage());
}

$hour     = (int)$D['now']->format('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$first    = trim(explode(' ', trim((string)$me['name']))[0] ?? '') ?: 'there';
$company  = getSetting('company_name', 'Mascardi');
$due      = (int)$D['stats'][1][1];

$pageTitle = 'Dashboard';
include __DIR__ . '/../../includes/header.php';
?>
<div class="crm-dash<?= $inPortal ? '' : ' wk crm-tone crm-scope' ?>">

<!-- ── Welcome ─────────────────────────────────────────────────────────── -->
<section class="wk-hero crm-hero<?= $photos ? ' has-reel' : '' ?>">
    <?php if ($photos): ?>
    <div class="wk-hero-reel" id="crmReel" aria-hidden="true">
        <?php foreach ($photos as $i => $p): $set = imgSrcset('cars', $p['file_path']); ?>
        <div class="wk-hero-frame<?= $i === 0 ? ' on' : '' ?>" data-cap="<?= e($p['caption']) ?>">
            <img src="<?= $b ?>/uploads/cars/<?= e($p['file_path']) ?>" alt=""
                 <?php if ($set): ?>srcset="<?= e($set) ?>" sizes="(max-width: 1100px) 100vw, 62vw"<?php endif; ?>
                 loading="<?= $i === 0 ? 'eager' : 'lazy' ?>" decoding="async">
        </div>
        <?php endforeach; ?>
    </div>
    <div class="wk-hero-veil" aria-hidden="true"></div>
    <span class="crm-hero-cap" id="crmReelCap" aria-hidden="true"<?= $photos[0]['caption'] === '' ? ' hidden' : '' ?>>
        <i class="fa fa-tag"></i><span><?= e($photos[0]['caption']) ?></span>
    </span>
    <?php endif; ?>
    <div class="wk-hero-text">
        <div class="k"><?= e($greeting) ?>, <?= e($first) ?> <span class="crm-dot" aria-hidden="true"></span> <?= e($D['today']->format('l, j F Y')) ?></div>
        <h1><?= e($company) ?> Sales &amp; CRM</h1>
        <p><?= $mine ? 'Your leads, follow-ups and deliveries, in the order the day needs them.'
                     : 'Every lead, from the first enquiry to the keys changing hands.' ?></p>
        <div class="crm-hero-actions">
            <?php if ($due > 0): ?>
            <a class="wk-hero-cta" href="#crmAttn"><?= $due === 1 ? 'One follow-up due' : number_format($due) . ' follow-ups due' ?>
                <i class="fa fa-arrow-down-long" aria-hidden="true"></i></a>
            <?php elseif (canWrite('crm')): ?>
            <a class="wk-hero-cta" href="<?= $b ?>/modules/crm/add_lead.php">New lead <i class="fa fa-arrow-right-long" aria-hidden="true"></i></a>
            <?php else: ?>
            <a class="wk-hero-cta" href="<?= $b ?>/modules/crm/leads.php">Open the leads <i class="fa fa-arrow-right-long" aria-hidden="true"></i></a>
            <?php endif; ?>
            <?php if ($inPortal && canWrite('crm')): ?>
            <button type="button" class="crm-hero-ghost" data-bs-toggle="modal" data-bs-target="#walkInModal">
                <i class="fa fa-person-walking-arrow-right" aria-hidden="true"></i> Walk-in
            </button>
            <?php endif; ?>
            <?php /* The pipeline's money total is left off the Customer Relations
                     portal for now; the main system's CRM dashboard keeps it. */ ?>
            <?php if (!$inPortal): ?>
            <span class="crm-hero-pill" title="The budgets on every active lead">
                <i class="fa fa-coins" aria-hidden="true"></i><?= e($short($D['pipeVal'])) ?> in the pipeline
            </span>
            <?php endif; ?>
        </div>
    </div>
    <?php if (!$photos): ?>
    <div class="wk-hero-art" aria-hidden="true">
        <svg viewBox="0 0 420 180" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle cx="330" cy="54" r="76" fill="currentColor" fill-opacity=".12"/>
            <circle cx="236" cy="140" r="50" fill="currentColor" fill-opacity=".08"/>
            <g stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
                <path d="M206 146 H372"/>
                <rect x="222" y="104" width="22" height="42" rx="4"/>
                <rect x="256" y="84" width="22" height="62" rx="4"/>
                <rect x="290" y="62" width="22" height="84" rx="4"/>
                <rect x="324" y="44" width="22" height="102" rx="4"/>
                <path d="M214 90 L260 66 L296 74 L350 30"/>
                <path d="M336 30 H350 V44"/>
            </g>
        </svg>
    </div>
    <?php endif; ?>
</section>

<?php if ($cmp):
    $cBehind = $cmp['behind'];
    $cPct    = $cmp['target7'] > 0 ? min(100, (int)round($cmp['added7'] / $cmp['target7'] * 100)) : 100;
    $lw      = $cmp['lastWeek'];
?>
<!-- ── The agent's week: the lead target ───────────────────────────────── -->
<section class="wk-card cmp-card<?= $cBehind ? ' is-red' : '' ?>" id="cmp">
    <div class="cmp-card-head">
        <h2><i class="fa fa-bullseye" aria-hidden="true"></i>Your week</h2>
        <span class="text-muted small">At least <?= (int)$cmp['target_weekly'] ?> new leads a week, and every lead contacted within <?= (int)$cmp['inactive_days'] ?> days</span>
        <span class="cmp-status">
            <i class="fa <?= $cmp['onLeave'] ? 'fa-umbrella-beach' : ($cBehind ? 'fa-triangle-exclamation' : 'fa-circle-check') ?>" aria-hidden="true"></i>
            <?= $cmp['onLeave'] ? 'On leave' : ($cBehind ? 'Behind' : 'On target') ?>
        </span>
    </div>
    <div class="cmp-card-body">
        <div class="cmp-ring" style="--p:<?= $cPct ?>" role="img" aria-label="<?= (int)$cmp['added7'] ?> of <?= (int)$cmp['target7'] ?> leads in the last 7 days">
            <b><?= (int)$cmp['added7'] ?></b><span>of <?= (int)$cmp['target7'] ?> leads</span>
        </div>
        <div class="cmp-facts">
            <div class="cmp-fact<?= $cmp['short7'] > 0 ? ' bad' : '' ?>">
                <b><?= $cmp['short7'] > 0 ? (int)$cmp['short7'] : '<i class="fa fa-check" aria-hidden="true"></i>' ?></b>
                <span><?= $cmp['short7'] > 0 ? 'more leads needed for the last 7 days' : 'lead target met for the last 7 days' ?></span>
            </div>
            <div class="cmp-fact">
                <b><?= (int)$cmp['weekAdded'] ?> / <?= (int)$cmp['weekTarget'] ?></b>
                <span>this week so far, <?= (int)$cmp['daysLeft'] ?> working day<?= $cmp['daysLeft'] === 1 ? '' : 's' ?> left</span>
            </div>
            <div class="cmp-fact">
                <b><?= (int)$cmp['activities7'] ?></b>
                <span>calls, messages and notes logged in 7 days</span>
            </div>
            <div class="cmp-fact<?= $cmp['inactive'] > 0 ? ' bad' : '' ?>">
                <b><?= (int)$cmp['inactive'] ?></b>
                <span>lead<?= $cmp['inactive'] === 1 ? '' : 's' ?> with no contact for <?= (int)$cmp['inactive_days'] ?>+ days</span>
            </div>
            <div class="cmp-fact<?= $cmp['overdue'] > 0 ? ' bad' : '' ?>">
                <b><?= (int)$cmp['overdue'] ?></b>
                <span>overdue follow-up<?= $cmp['overdue'] === 1 ? '' : 's' ?></span>
            </div>
        </div>
    </div>
    <?php if ($cmpList): ?>
    <div class="cmp-quiet">
        <div class="cmp-quiet-k">Gone quiet: call these and log it on the lead</div>
        <div class="cmp-quiet-list">
            <?php foreach ($cmpList as $q): ?>
            <a href="<?= $b ?>/modules/crm/view_lead.php?id=<?= (int)$q['id'] ?>"><span><?= e($q['name']) ?></span><em><?= (int)$q['silent_days'] ?> days</em></a>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
    <div class="cmp-card-foot">
        <?php if ($lw): ?>
        <span class="cmp-last <?= (int)$lw['met'] ? 'ok' : 'bad' ?>">
            Last week: <?= (int)$lw['leads_added'] ?> of <?= (int)$lw['target'] ?> leads<?= (int)$lw['met'] ? ', target met' : ', reported to management' ?>
        </span>
        <?php else: ?>
        <span class="text-muted small">Your weekly result is reported to management every Monday.</span>
        <?php endif; ?>
        <?php if (canWrite('crm')): ?>
        <a class="cmp-btn<?= $cBehind ? '' : ' ghost' ?>" href="<?= $b ?>/modules/crm/add_lead.php"><i class="fa fa-user-plus" aria-hidden="true"></i>Add a lead</a>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($cmpTeam && $cmpTeam['rows']): ?>
<!-- ── Every agent's week, for management ──────────────────────────────── -->
<section class="wk-card cmp-team">
    <h2><i class="fa fa-user-check" aria-hidden="true"></i>Customer Relations this week</h2>
    <span class="text-muted small"><?= (int)$cmpTeam['totals']['met'] ?> of <?= (int)$cmpTeam['totals']['agents'] ?> on target so far</span>
    <div class="names">
        <?php foreach (array_slice($cmpTeam['rows'], 0, 10) as $r): ?>
        <span class="cmp-name <?= $r['met'] ? 'ok' : 'bad' ?>" title="<?= (int)$r['activities'] ?> activities, <?= (int)$r['inactive'] ?> inactive leads">
            <?= e(strtok($r['name'], ' ')) ?> <?= (int)$r['added'] ?>/<?= (int)$r['target'] ?>
        </span>
        <?php endforeach; ?>
    </div>
    <a class="wk-link" href="<?= $b ?>/modules/crm/compliance.php">Full report <i class="fa fa-arrow-right" aria-hidden="true"></i></a>
</section>
<?php endif; ?>

<!-- ── The four figures ────────────────────────────────────────────────── -->
<div class="wk-grid wk-stats">
<?php foreach ($D['stats'] as [$label, $value, $c, $icon, $tone, $href]): ?>
    <a class="wk-card wk-stat" href="<?= e($href) ?>">
        <span class="wk-stat-ico <?= e($tone) ?>"><i class="fa <?= e($icon) ?>" aria-hidden="true"></i></span>
        <span class="wk-stat-body">
            <span class="wk-stat-top">
                <span class="wk-stat-value"><?= number_format((float)$value) ?></span>
                <?php if ($c): [$ct, $cTone, $cWhy] = $c; ?>
                <span class="wk-delta <?= e($cTone) ?>" title="<?= e($cWhy) ?>">
                    <?php if ($cTone === 'up' || $cTone === 'down'): ?><i class="fa fa-arrow-<?= $cTone ?>" aria-hidden="true"></i><?php endif; ?>
                    <?= e($ct) ?>
                </span>
                <?php endif; ?>
            </span>
            <span class="wk-stat-label"><?= e($label) ?></span>
        </span>
    </a>
<?php endforeach; ?>
</div>

<!-- ── Needs attention ─────────────────────────────────────────────────── -->
<section class="wk-card wk-attn<?= ($attn || $dpItems) ? '' : ' clear' ?>" id="crmAttn">
    <div class="wk-attn-head">
        <h2><i class="fa <?= ($attn || $dpItems) ? 'fa-bell' : 'fa-circle-check' ?>" aria-hidden="true"></i>Needs attention</h2>
        <?php if ($attn || $dpItems): ?><span class="wk-attn-n"><?= count($attn) + count($dpItems) ?></span><?php endif; ?>
    </div>
    <?php if ($attn || $dpItems): ?>
    <div class="wk-attn-list">
    <?php foreach ($attn as [$n, $ico, $tone, $say, $url]): ?>
        <a class="wk-attn-row t-<?= e($tone) ?>" href="<?= e($url) ?>">
            <span class="ic"><i class="fa <?= e($ico) ?>" aria-hidden="true"></i></span>
            <span class="tx"><strong><?= e($n) ?></strong> <?= e($say) ?></span>
            <i class="fa fa-chevron-right go" aria-hidden="true"></i>
        </a>
    <?php endforeach; ?>
    <?php foreach ($dpItems as $it): ?>
        <a class="wk-attn-row t-serious" href="<?= e($it['link']) ?>" title="<?= e($it['message']) ?>">
            <span class="ic"><i class="fa fa-truck-fast" aria-hidden="true"></i></span>
            <span class="tx">Delivery protocol, <?= e($it['step']) ?>: <strong><?= e($it['lead_name']) ?></strong></span>
            <i class="fa fa-chevron-right go" aria-hidden="true"></i>
        </a>
    <?php endforeach; ?>
    </div>
    <?php else: ?>
    <p class="wk-attn-clear">No follow-up is overdue, no hot lead is undated, and nothing is waiting on an approval.</p>
    <?php endif; ?>
</section>

<!-- ── Row one ─────────────────────────────────────────────────────────── -->
<div class="wk-grid wk-row-a">

    <!-- Leads coming in -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-chart-line" aria-hidden="true"></i>Leads coming in</h2>
            <div class="wk-panel-tools">
                <form method="get" style="margin:0">
                    <?php if ($calYm !== ''): ?><input type="hidden" name="m" value="<?= e($calYm) ?>"><?php endif; ?>
                    <select class="wk-pill" name="p" onchange="this.form.submit()" aria-label="Period">
                        <?php foreach (['month' => 'This month', '30' => 'Last 30 days', '90' => 'Last 90 days'] as $k => $v): ?>
                        <option value="<?= $k ?>"<?= (string)$k === $period ? ' selected' : '' ?>><?= e($v) ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <?php if ($D['line']['total'] > 0): ?>
                <button class="wk-pill" type="button" data-tv="tvLine" aria-expanded="false">Table</button>
                <?php endif; ?>
            </div>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['line']['total'] > 0): ?>
            <div class="crm-line-sum"><strong><?= number_format($D['line']['total']) ?></strong> lead<?= $D['line']['total'] === 1 ? '' : 's' ?> <?= e(strtolower($periodLabel)) ?>
                <span>Click a day to open its leads</span></div>
            <div class="wk-plot"><canvas id="crmLine" aria-label="Leads added per day, <?= e($periodLabel) ?>" role="img"></canvas></div>
            <div class="wk-table-view" id="tvLine" hidden>
                <table class="wk-tv"><caption class="visually-hidden">Leads added per day</caption>
                    <thead><tr><th>Day</th><th class="n">Leads</th></tr></thead>
                    <tbody>
                    <?php foreach ($D['line']['labels'] as $ix => $lb): if (!$D['line']['points'][$ix]) continue; ?>
                        <tr><td><a class="wk-link" href="<?= $b ?>/modules/crm/leads.php?date_from=<?= e($D['line']['dates'][$ix]) ?>&amp;date_to=<?= e($D['line']['dates'][$ix]) ?>"><?= e($lb) ?></a></td>
                            <td class="n"><?= (int)$D['line']['points'][$ix] ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><th>Total</th><td class="n"><?= (int)$D['line']['total'] ?></td></tr></tfoot>
                </table>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-chart-line" aria-hidden="true"></i>
                <div>No leads added <?= e(strtolower($periodLabel)) ?>.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Calendar -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-calendar-days" aria-hidden="true"></i>Follow-ups &amp; test drives</h2>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= $b ?>/modules/crm/my_tasks.php">All follow-ups</a></div>
        </div>
        <div class="wk-panel-body crm-cal-wrap" id="crmCal">
            <?php
            $prevM = $calMonth->modify('-1 month')->format('Y-m');
            $nextM = $calMonth->modify('+1 month')->format('Y-m');
            $q = static fn(string $m) => '?' . http_build_query(array_filter(['m' => $m, 'p' => $period !== 'month' ? $period : null]));
            ?>
            <div class="wk-cal-head">
                <strong><?= e($calMonth->format('F Y')) ?></strong>
                <span class="wk-cal-nav">
                    <a href="<?= e($q($prevM)) ?>" aria-label="Previous month"><i class="fa fa-chevron-left" aria-hidden="true"></i></a>
                    <a href="<?= e($q($nextM)) ?>" aria-label="Next month"><i class="fa fa-chevron-right" aria-hidden="true"></i></a>
                </span>
            </div>
            <table class="wk-cal crm-cal">
                <thead><tr><?php foreach (['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $dn): ?><th scope="col"><?= $dn ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php
                $lead  = (int)$calMonth->format('w');
                $total = (int)$calMonth->format('t');
                $cell  = 0;
                echo '<tr>';
                for ($x = 0; $x < $lead; $x++) { echo '<td><span class="d out"></span></td>'; $cell++; }
                for ($day = 1; $day <= $total; $day++) {
                    $iso  = $calMonth->format('Y-m-') . str_pad((string)$day, 2, '0', STR_PAD_LEFT);
                    $info = $D['cal']['days'][$iso] ?? [];
                    $nFu  = count($info['fu'] ?? []);
                    $nTd  = count($info['td'] ?? []);
                    $cls  = 'd' . ($iso === $todayIso ? ' today' : '') . ($iso < $todayIso && $nFu ? ' late' : '');
                    if ($nFu || $nTd) {
                        $title = trim(($nFu ? $nFu . ' follow-up' . ($nFu === 1 ? '' : 's') : '') . ($nFu && $nTd ? ', ' : '') . ($nTd ? $nTd . ' test drive' . ($nTd === 1 ? '' : 's') : ''));
                        printf('<td><a class="%s has" href="%s" data-date="%s" aria-label="%s, %s">%d<span class="dots">%s%s</span></a></td>',
                               $cls, e($dayUrl($iso, $info)), $iso, e(date('j F', strtotime($iso))), e($title), $day,
                               $nFu ? '<i class="fu"></i>' : '', $nTd ? '<i class="td"></i>' : '');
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
            <div class="wk-cal-key crm-cal-key">
                <span><i class="fu"></i>Follow-up due</span>
                <span><i class="td"></i>Test drive</span>
                <span class="hint">Point at a day to see who</span>
            </div>
            <div class="crm-cal-pop" id="crmCalPop" role="tooltip" hidden></div>
            <script type="application/json" id="crmCalData"><?= json_encode($calJson, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
        </div>
    </section>

    <!-- Latest leads -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-clock-rotate-left" aria-hidden="true"></i>Latest leads</h2>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= $b ?>/modules/crm/leads.php?sort=updated">All leads</a></div>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['latest']): $srcNames = crmdSources(); ?>
            <div class="wk-feed">
            <?php foreach ($D['latest'] as $l):
                $sub = array_filter([trim((string)$l['interested_in']), $srcNames[$l['source'] ?? ''] ?? '', !$mine ? (string)($l['agent'] ?? '') : '']);
            ?>
                <a class="wk-feed-row" href="<?= $b ?>/modules/crm/view_lead.php?id=<?= (int)$l['id'] ?>">
                    <span class="wk-feed-ico crm-av"><?= e($initials((string)$l['name'])) ?></span>
                    <span class="wk-feed-main">
                        <strong><?= e($l['name']) ?></strong>
                        <span><?= e(implode(' · ', $sub) ?: 'No details yet') ?></span>
                    </span>
                    <span class="wk-feed-side">
                        <?= $chip((string)$l['stage']) ?>
                        <span class="ago"><?= e($l['ago']) ?></span>
                    </span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-user-plus" aria-hidden="true"></i>
                <div>No leads yet.<?= canWrite('crm') ? ' <a class="wk-link" href="' . $b . '/modules/crm/add_lead.php">Add the first one</a>.' : '' ?></div></div>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- ── Row two ─────────────────────────────────────────────────────────── -->
<div class="wk-grid crm-row-b">

    <!-- The pipeline -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-layer-group" aria-hidden="true"></i>Pipeline by stage</h2>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= $b ?>/modules/crm/index.php">Open the board</a></div>
        </div>
        <div class="wk-panel-body">
            <?php $pipeN = array_sum(array_column($D['pipeline'], 'n')); ?>
            <?php if ($pipeN > 0): ?>
            <div class="crm-stages">
            <?php foreach ($D['pipeline'] as $s): $w = $s['n'] > 0 ? max(4, round($s['n'] / $D['pipeMax'] * 100)) : 0; ?>
                <a class="crm-stage t-<?= e($s['tone']) ?>" href="<?= $b ?>/modules/crm/leads.php?stage=<?= e(urlencode($s['key'])) ?>">
                    <span class="nm"><?= e($s['label']) ?></span>
                    <span class="bar"><i style="width:<?= $w ?>%"></i></span>
                    <span class="n"><?= number_format($s['n']) ?></span>
                    <span class="v"><?= $s['v'] > 0 ? e($short($s['v'])) : '—' ?></span>
                </a>
            <?php endforeach; ?>
            </div>
            <div class="crm-stage-foot">
                <span><b><?= number_format($pipeN) ?></b> active</span>
                <span><i class="good"></i><b><?= number_format($D['delNow']) ?></b> won this month</span>
                <span><i class="bad"></i><b><?= number_format($D['lostNow']) ?></b> lost this month</span>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-layer-group" aria-hidden="true"></i><div>The pipeline is empty.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Where leads come from -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-bullhorn" aria-hidden="true"></i>Where leads come from <span class="wk-sub-note">last 90 days</span></h2>
            <?php if ($D['srcTotal'] > 0): ?>
            <div class="wk-panel-tools"><button class="wk-pill" type="button" data-tv="tvSrc" aria-expanded="false">Table</button></div>
            <?php endif; ?>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['srcTotal'] > 0): ?>
            <div class="wk-donut-wrap">
                <div class="wk-donut">
                    <canvas id="crmDonut" aria-label="Leads by source over 90 days" role="img"></canvas>
                    <div class="wk-donut-centre"><strong><?= number_format($D['srcTotal']) ?></strong><span>leads</span></div>
                </div>
                <div class="wk-legend">
                <?php foreach ($D['sources'] as $ix => $s): $pc = round($s['n'] / $D['srcTotal'] * 100); ?>
                    <<?= $s['key'] !== '' ? 'a href="' . $b . '/modules/crm/leads.php?source=' . e(urlencode($s['key'])) . '"' : 'span' ?> class="wk-legend-row">
                        <span class="sw" style="background:var(--wk-s<?= $ix + 1 ?>)"></span>
                        <span class="nm"><?= e($s['label']) ?></span>
                        <span class="vl"><?= number_format($s['n']) ?></span>
                        <span class="pc"><?= $pc ?>%</span>
                    </<?= $s['key'] !== '' ? 'a' : 'span' ?>>
                <?php endforeach; ?>
                </div>
            </div>
            <div class="wk-table-view" id="tvSrc" hidden>
                <table class="wk-tv"><caption class="visually-hidden">Leads by source</caption>
                    <thead><tr><th>Source</th><th class="n">Leads</th><th class="n">Share</th></tr></thead>
                    <tbody>
                    <?php foreach ($D['sources'] as $ix => $s): ?>
                        <tr><td><span class="sw" style="background:var(--wk-s<?= $ix + 1 ?>)"></span><?= e($s['label']) ?></td>
                            <td class="n"><?= number_format($s['n']) ?></td>
                            <td class="n"><?= round($s['n'] / $D['srcTotal'] * 100) ?>%</td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-bullhorn" aria-hidden="true"></i><div>No leads in the last 90 days.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- The follow-up queue -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-phone-volume" aria-hidden="true"></i>Call next</h2>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= $b ?>/modules/crm/my_tasks.php">Follow-ups</a></div>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['queue']): ?>
            <div class="crm-queue">
            <?php foreach ($D['queue'] as $f):
                $dd = (int)$f['days_out'];
                [$when, $wt] = $dd < 0 ? [abs($dd) === 1 ? '1 day late' : abs($dd) . ' days late', 'critical']
                             : ($dd === 0 ? ['Today', 'warn'] : ($dd === 1 ? ['Tomorrow', 'info'] : [date('D j M', strtotime((string)$f['follow_up_date'])), 'mute']));
            ?>
                <a class="crm-q" href="<?= $b ?>/modules/crm/view_lead.php?id=<?= (int)$f['id'] ?>">
                    <span class="wk-chip wk-chip-<?= $wt ?> crm-q-when"><?= e($when) ?></span>
                    <span class="crm-q-main">
                        <strong><?= e($f['name']) ?></strong>
                        <span><?= e(trim((string)($f['phone'] ?: $f['interested_in'] ?: '—'))) ?><?= !$mine && !empty($f['agent']) ? ' · ' . e($f['agent']) : '' ?></span>
                    </span>
                    <?= $chip((string)$f['stage']) ?>
                </a>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-circle-check" aria-hidden="true"></i><div>Nobody is waiting on a call back.</div></div>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- ── Row three ───────────────────────────────────────────────────────── -->
<div class="wk-grid crm-row-c">

    <?php if (!$mine): ?>
    <!-- The team this month -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-ranking-star" aria-hidden="true"></i>The team this month</h2>
            <?php if (hasRole(['general_manager', 'sales_manager'])): ?>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= $b ?>/modules/crm/team_performance.php">Team performance</a></div>
            <?php endif; ?>
        </div>
        <div class="wk-panel-body crm-team-body">
            <?php if ($D['team']): ?>
            <div class="crm-team" role="table" aria-label="Sales team this month">
                <div class="crm-team-row crm-team-head" role="row">
                    <span role="columnheader">Agent</span><span role="columnheader">Active</span><span role="columnheader">Late</span>
                    <span role="columnheader">Reserved</span><span role="columnheader">Delivered</span>
                </div>
                <?php foreach ($D['team'] as $t): ?>
                <a class="crm-team-row" role="row" href="<?= $b ?>/modules/crm/leads.php?assigned=<?= (int)$t['id'] ?>">
                    <span class="who" role="cell"><span class="crm-av"><?= e($initials((string)$t['name'])) ?></span>
                        <span><b><?= e($t['name']) ?></b><em><?= e(ucwords(str_replace('_', ' ', (string)$t['role']))) ?></em></span></span>
                    <span class="n" role="cell"><?= (int)$t['open_n'] ?></span>
                    <span class="n<?= (int)$t['late_n'] > 0 ? ' bad' : '' ?>" role="cell"><?= (int)$t['late_n'] ?></span>
                    <span class="n" role="cell"><?= (int)$t['res_n'] ?></span>
                    <span class="n strong" role="cell"><?= (int)$t['del_n'] ?></span>
                </a>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-users" aria-hidden="true"></i><div>No active sales staff on the books.</div></div>
            <?php endif; ?>
        </div>
    </section>
    <?php else: $mm = $D['myMonth']; $tg = $mm['target']; ?>
    <!-- My month -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-bullseye" aria-hidden="true"></i>My <?= e($D['today']->format('F')) ?></h2>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= $b ?>/modules/crm/reports.php">My reports</a></div>
        </div>
        <div class="wk-panel-body">
            <?php
            $goals = [
                ['Deliveries',      $mm['delivered'],  (int)($tg['target_deliveries'] ?? 0), 'fa-key'],
                ['Activities',      $mm['activities'], (int)($tg['target_activities'] ?? 0), 'fa-list-check'],
                ['Calls & WhatsApp', $mm['calls'],     (int)($tg['target_calls'] ?? 0),      'fa-phone'],
            ];
            ?>
            <div class="crm-goals">
            <?php foreach ($goals as [$gl, $gv, $gt, $gi]): $pct = $gt > 0 ? min(100, (int)round($gv / $gt * 100)) : null; ?>
                <div class="crm-goal">
                    <span class="crm-goal-ico"><i class="fa <?= $gi ?>" aria-hidden="true"></i></span>
                    <div class="crm-goal-main">
                        <div class="crm-goal-top"><span><?= e($gl) ?></span>
                            <b><?= number_format($gv) ?><?= $gt > 0 ? '<em> / ' . number_format($gt) . '</em>' : '' ?></b></div>
                        <?php if ($pct !== null): ?>
                        <span class="crm-goal-bar<?= $pct >= 100 ? ' done' : '' ?>"><i style="width:<?= $pct ?>%"></i></span>
                        <?php else: ?>
                        <span class="crm-goal-note">No target set for this month</span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <!-- Recent activity -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-wave-square" aria-hidden="true"></i><?= $mine ? 'My recent activity' : 'Recent activity' ?></h2>
        </div>
        <div class="wk-panel-body">
            <?php
            $actIco = [
                'call' => ['fa-phone', 'good'], 'whatsapp' => ['fab fa-whatsapp', 'good'], 'email' => ['fa-envelope', 'info'],
                'visit' => ['fa-location-dot', 'warn'], 'test_drive' => ['fa-car-side', 'plum'], 'meeting' => ['fa-users', 'sky'],
                'note' => ['fa-note-sticky', 'mute'],
            ];
            ?>
            <?php if ($D['activity']): ?>
            <div class="crm-acts">
            <?php foreach ($D['activity'] as $a):
                [$ai, $at] = $actIco[$a['type']] ?? ['fa-note-sticky', 'mute'];
                $aiCls = str_starts_with($ai, 'fab ') ? $ai : 'fa ' . $ai; ?>
                <a class="crm-act" href="<?= $a['lead_id'] ? $b . '/modules/crm/view_lead.php?id=' . (int)$a['lead_id'] : '#' ?>">
                    <span class="crm-act-ico t-<?= $at ?>"><i class="<?= e($aiCls) ?>" aria-hidden="true"></i></span>
                    <span class="crm-act-main">
                        <span class="tx"><b><?= e($a['lead_name'] ?: 'A lead') ?></b> <?= e(mb_strimwidth(trim((string)$a['summary']), 0, 90, '…')) ?></span>
                        <span class="meta"><?= !$mine && $a['who'] ? e($a['who']) . ' · ' : '' ?><?= e($a['ago']) ?></span>
                    </span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-wave-square" aria-hidden="true"></i>
                <div>Nothing logged yet. Open a lead and record a call, a visit or a note.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Start something -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head"><h2><i class="fa fa-bolt" aria-hidden="true"></i>Start something</h2></div>
        <div class="wk-panel-body">
            <div class="wk-quick">
            <?php foreach ($quick as [$lbl, $ico, $url, $kind]):
                $icoCls = str_starts_with($ico, 'fab ') ? $ico : 'fa ' . $ico; ?>
                <?php if ($kind === 'walkin'): ?>
                <a href="#" data-bs-toggle="modal" data-bs-target="#walkInModal"><i class="<?= e($icoCls) ?>" aria-hidden="true"></i><?= e($lbl) ?></a>
                <?php else: ?>
                <a href="<?= e($url) ?>"><i class="<?= e($icoCls) ?>" aria-hidden="true"></i><?= e($lbl) ?></a>
                <?php endif; ?>
            <?php endforeach; ?>
            </div>
        </div>
    </section>
</div>

</div><!-- /.crm-dash -->

<script>
(function () {
    'use strict';
    /* ── The banner's reel, and the name of the vehicle showing ────────────── */
    var reel = document.getElementById('crmReel');
    var frames = reel ? [].slice.call(reel.children) : [];
    var cap = document.getElementById('crmReelCap');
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
                    var c = to.getAttribute('data-cap') || '';
                    cap.querySelector('span').textContent = c;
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

    /* ── The calendar's day card ─────────────────────────────────────────────
       Pointing at (or tabbing to) a day shows who is due a call and who is
       booked for a drive; the first tap does the same on a touch screen. */
    var cal = document.getElementById('crmCal'), pop = document.getElementById('crmCalPop');
    var data = {};
    try { data = JSON.parse((document.getElementById('crmCalData') || {}).textContent || '{}'); } catch (e) {}
    if (cal && pop) {
        var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
        var hideT = null, current = null;
        var show = function (cell) {
            var d = data[cell.getAttribute('data-date')];
            if (!d) return;
            clearTimeout(hideT); current = cell;
            var html = '<div class="crm-pop-head"><strong>' + esc(d.label) + '</strong></div>';
            if (d.fu.length) {
                html += '<div class="crm-pop-sec"><i class="fu"></i>Follow-ups</div>';
                d.fu.forEach(function (x) {
                    html += '<a class="crm-pop-row" href="' + esc(x.url) + '"><span class="crm-pop-main"><strong>' + esc(x.name) + '</strong>'
                          + (x.sub ? '<em>' + esc(x.sub) + '</em>' : '') + '</span></a>';
                });
                if (d.fuMore) html += '<div class="crm-pop-more">+' + d.fuMore + ' more</div>';
            }
            if (d.td.length) {
                html += '<div class="crm-pop-sec"><i class="td"></i>Test drives</div>';
                d.td.forEach(function (x) {
                    html += '<a class="crm-pop-row" href="' + esc(x.url) + '"><span class="crm-pop-time">' + esc(x.time || '—') + '</span>'
                          + '<span class="crm-pop-main"><strong>' + esc(x.name) + '</strong>' + (x.sub ? '<em>' + esc(x.sub) + '</em>' : '') + '</span>'
                          + (x.status === 'completed' ? '<span class="wk-chip wk-chip-good">Done</span>' : '') + '</a>';
                });
                if (d.tdMore) html += '<div class="crm-pop-more">+' + d.tdMore + ' more</div>';
            }
            pop.innerHTML = html;
            pop.hidden = false;
            var box = cal.getBoundingClientRect(), r = cell.getBoundingClientRect();
            var w = pop.offsetWidth, h = pop.offsetHeight;
            var left = Math.max(6, Math.min(r.left - box.left + r.width / 2 - w / 2, box.width - w - 6));
            var top = r.bottom - box.top + 6;
            if (r.bottom + h + 14 > window.innerHeight && r.top - h - 6 > 0) top = r.top - box.top - h - 6;
            pop.style.left = left + 'px'; pop.style.top = top + 'px';
        };
        var hide = function () { hideT = setTimeout(function () { pop.hidden = true; current = null; }, 150); };
        [].forEach.call(cal.querySelectorAll('a.d.has'), function (cell) {
            cell.addEventListener('mouseenter', function () { show(cell); });
            cell.addEventListener('mouseleave', hide);
            cell.addEventListener('focus', function () { show(cell); });
            cell.addEventListener('blur', hide);
            cell.addEventListener('touchstart', function (e) { if (current !== cell) { e.preventDefault(); show(cell); } }, { passive: false });
        });
        pop.addEventListener('mouseenter', function () { clearTimeout(hideT); });
        pop.addEventListener('mouseleave', hide);
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { pop.hidden = true; current = null; } });
    }

    /* ── Table twins: the chart is the quick read, the table is the one that
       survives colour blindness, printing and a screen reader. ────────────── */
    [].forEach.call(document.querySelectorAll('.crm-dash [data-tv]'), function (btn) {
        btn.addEventListener('click', function () {
            var view = document.getElementById(btn.getAttribute('data-tv'));
            if (!view) return;
            var plot = view.parentNode.querySelector('.wk-plot, .wk-donut-wrap, .crm-line-sum');
            var show = view.hidden;
            view.hidden = !show;
            [].forEach.call(view.parentNode.querySelectorAll('.wk-plot, .wk-donut-wrap, .crm-line-sum'), function (p) { p.style.display = show ? 'none' : ''; });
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
    /* Colours are read back out of the stylesheet, so a theme change is a
       re-read rather than a second set of hex codes. */
    var scope = document.querySelector('.crm-dash.wk') || document.body;
    function palette() {
        var css = getComputedStyle(scope);
        var t = function (n) { return css.getPropertyValue(n).trim(); };
        return { S: [t('--wk-s1'), t('--wk-s2'), t('--wk-s3'), t('--wk-s4'), t('--wk-s5')],
                 ink2: t('--wk-ink-2'), grid: t('--wk-grid'), axis: t('--wk-axis'),
                 surface: t('--wk-surface'), fill: t('--wk-area'), tipBg: t('--wk-tip-bg') };
    }
    var P = palette(), charts = [];
    Chart.defaults.color = P.ink2;
    Chart.defaults.font.family = "'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif";
    Chart.defaults.font.size = 11;
    Chart.defaults.animation = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? false : { duration: 420 };
    var tip = { backgroundColor: P.tipBg, padding: 10, cornerRadius: 8, displayColors: true,
                boxWidth: 8, boxHeight: 8, boxPadding: 4, titleFont: { weight: '600' } };

    var dates = <?= json_encode($D['line']['dates']) ?>;
    var line = document.getElementById('crmLine');
    if (line) {
        charts.push(new Chart(line, {
            type: 'line',
            data: {
                labels: <?= json_encode($D['line']['labels']) ?>,
                datasets: [{
                    label: 'Leads', data: <?= json_encode($D['line']['points']) ?>,
                    borderColor: P.S[0], backgroundColor: P.fill, borderWidth: 2, fill: true,
                    cubicInterpolationMode: 'monotone',
                    pointRadius: 0, pointHoverRadius: 5, pointBorderWidth: 2,
                    pointBackgroundColor: P.S[0], pointBorderColor: P.surface, pointHitRadius: 24
                }]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: { legend: { display: false }, tooltip: tip },
                onHover: function (e, els) { e.native.target.style.cursor = els.length ? 'pointer' : 'default'; },
                // A day's point opens that day's leads.
                onClick: function (e, els) {
                    if (!els.length) return;
                    var d = dates[els[0].index];
                    if (d) location.href = '<?= $b ?>/modules/crm/leads.php?date_from=' + d + '&date_to=' + d;
                },
                scales: {
                    x: { grid: { display: false }, border: { color: P.axis }, ticks: { maxRotation: 0, autoSkipPadding: 18 } },
                    y: { beginAtZero: true, grid: { color: P.grid, drawTicks: false }, border: { display: false }, ticks: { precision: 0, padding: 6 } }
                }
            }
        }));
    }

    var donut = document.getElementById('crmDonut');
    if (donut) {
        charts.push(new Chart(donut, {
            type: 'doughnut',
            data: {
                labels: <?= json_encode(array_column($D['sources'], 'label')) ?>,
                datasets: [{ data: <?= json_encode(array_column($D['sources'], 'n')) ?>,
                             backgroundColor: P.S, borderColor: P.surface, borderWidth: 2, hoverOffset: 4 }]
            },
            options: { responsive: true, maintainAspectRatio: false, cutout: '68%',
                       plugins: { legend: { display: false }, tooltip: tip } }
        }));
    }

    function paint() {
        P = palette();
        Chart.defaults.color = P.ink2;
        charts.forEach(function (c) {
            c.options.plugins.tooltip.backgroundColor = P.tipBg;
            if (c.config.type === 'line') {
                var d = c.data.datasets[0];
                d.borderColor = P.S[0]; d.backgroundColor = P.fill;
                d.pointBackgroundColor = P.S[0]; d.pointBorderColor = P.surface;
                c.options.scales.x.border = { color: P.axis };
                c.options.scales.y.grid.color = P.grid;
            } else {
                c.data.datasets[0].backgroundColor = P.S;
                c.data.datasets[0].borderColor = P.surface;
            }
            c.update('none');
        });
    }
    new MutationObserver(paint).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
}());
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
