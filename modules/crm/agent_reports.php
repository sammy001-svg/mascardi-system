<?php
/**
 * Individual Customer Relations reports, from the Sales Pipeline.
 *
 * Without ?agent: every agent as a card (leads entered this week against the
 * target, leads updated, overdue and upcoming follow-ups, time on the system
 * today and on an average working day, whether they are on now), each opening
 * its own report, and the lot downloadable as one document.
 *
 * With ?agent: that agent alone. Their recent activity, overdue and upcoming
 * follow-ups, leads entered and leads updated week by week, and their time on
 * the system day by day, each day with the reasons it looks the way it does
 * and, opened, its sessions and everything they logged. Downloadable as a
 * document on the company letterhead (agent_report_print.php).
 *
 * An agent sees their own report only; the general manager, the sales manager
 * and the administrators see everybody's. Data from _agent_report.php.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_agent_report.php';
requireLogin();
canAccess('crm') || redirect(BASE_URL . '/index.php');

$db      = getDB();
$me      = authUser();
$isAgent = ($me['role'] ?? '') === 'customer_relations';
if (!$isAgent && !crmcCanView()) {
    setFlash('error', 'Customer Relations reports are for the general manager, the sales manager and the administrators.');
    redirect(BASE_URL . '/modules/crm/index.php');
}
$agentId = $isAgent ? (int)$me['id'] : max(0, (int)($_GET['agent'] ?? 0));
$weeks   = in_array((int)($_GET['weeks'] ?? 8), [4, 8, 12], true) ? (int)($_GET['weeks'] ?? 8) : 8;
$days    = in_array((int)($_GET['days'] ?? 14), [7, 14, 28], true) ? (int)($_GET['days'] ?? 14) : 14;
$b       = BASE_URL;

$initials = static function (string $n): string {
    $o = ''; foreach (array_slice(preg_split('/\s+/', trim($n)) ?: [], 0, 2) as $w) $o .= mb_strtoupper(mb_substr($w, 0, 1));
    return $o ?: '?';
};
// Times are the database's (Nairobi); PHP's clock may not be, so measure from the database's now.
$nowTs = strtotime(crmcClock($db)['now']);
$ago = static function (?string $at) use ($nowTs): string {
    if (!$at) return 'never';
    $s = $nowTs - strtotime($at);
    if ($s < 300)   return 'now';
    if ($s < 3600)  return floor($s / 60) . ' min ago';
    if ($s < 86400) return floor($s / 3600) . ' h ago';
    $d = (int)floor($s / 86400);
    return $d === 1 ? 'yesterday' : $d . ' days ago';
};

$R = null; $O = null; $agent = null;
if ($agentId) {
    $agent = crarAgentRow($db, $agentId);
    if (!$agent) {
        setFlash('warning', 'That person is not a Customer Relations agent.');
        redirect($b . '/modules/crm/agent_reports.php');
    }
    $R = crarAgent($db, $agent, $weeks, $days);
} else {
    $O = crarOverview($db);
}
$types = [
    'call' => ['Call', 'fa-phone', '#12a37f'], 'whatsapp' => ['WhatsApp', 'fa-comment-dots', '#25a35a'], 'email' => ['E-mail', 'fa-envelope', '#3563d9'],
    'visit' => ['Visit', 'fa-location-dot', '#e39a19'], 'test_drive' => ['Test drive', 'fa-car-side', '#7c4ddb'],
    'meeting' => ['Meeting', 'fa-users', '#2b8fd6'], 'note' => ['Note', 'fa-note-sticky', '#8a7d83'],
];

$extraJs = '';
if ($R) {
    $W = $R['weeks'];
    $extraJs = '<script src="' . $b . '/assets/vendor/chartjs/chart.umd.min.js"></script>
<script>
(function () {
    if (!window.Chart) return;
    var dark = document.documentElement.getAttribute("data-theme") === "dark";
    Chart.defaults.font.family = "Inter, system-ui, sans-serif";
    Chart.defaults.color = dark ? "#c9b3bc" : "#5e4a52";
    var grid = dark ? "rgba(255,255,255,.06)" : "rgba(60,16,30,.07)";
    var labels = ' . json_encode(array_column($W, 'label')) . ';
    var entered = ' . json_encode(array_column($W, 'entered')) . ';
    var target = ' . json_encode(array_column($W, 'target')) . ';
    var met = ' . json_encode(array_map(static fn($w) => $w['met'], $W)) . ';
    var updated = ' . json_encode(array_column($W, 'updated')) . ';
    var activities = ' . json_encode(array_column($W, 'activities')) . ';
    var opts = { responsive: true, maintainAspectRatio: false, interaction: { mode: "index", intersect: false },
                 plugins: { legend: { display: false } },
                 scales: { x: { grid: { display: false } }, y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: grid } } } };
    var e = document.getElementById("arEntered");
    if (e) new Chart(e, { data: { labels: labels, datasets: [
        { type: "bar", label: "Leads entered", data: entered, borderRadius: 6, maxBarThickness: 34,
          backgroundColor: met.map(function (m) { return m ? (dark ? "rgba(47,199,156,.8)" : "rgba(18,163,127,.85)") : (dark ? "rgba(248,113,113,.8)" : "rgba(220,38,38,.8)"); }) },
        { type: "line", label: "Target", data: target, borderColor: "#d9ab55", borderDash: [6, 4], pointRadius: 0, borderWidth: 2, stepped: "middle" }
    ] }, options: opts });
    var u = document.getElementById("arUpdated");
    if (u) new Chart(u, { data: { labels: labels, datasets: [
        { type: "bar", label: "Leads updated", data: updated, borderRadius: 6, maxBarThickness: 34, backgroundColor: dark ? "rgba(110,143,240,.8)" : "rgba(53,99,217,.82)" },
        { type: "line", label: "Activities logged", data: activities, borderColor: "#d9ab55", backgroundColor: "#d9ab55", tension: .35, pointRadius: 3, borderWidth: 2 }
    ] }, options: opts });

    // A day opens to show its sessions and what was logged.
    document.querySelectorAll(".ar-days tr.day").forEach(function (row) {
        row.addEventListener("click", function () {
            var d = document.getElementById(row.getAttribute("data-detail"));
            if (!d) return;
            var open = d.hidden;
            d.hidden = !open;
            row.setAttribute("aria-expanded", open ? "true" : "false");
        });
    });
}());
</script>';
}

$pageTitle  = $R ? $agent['name'] . ' · Customer Relations report' : 'Customer Relations reports';
$pageStyles = ['leads.css', 'crm_analytics.css', 'agent_report.css'];
include __DIR__ . '/../../includes/header.php';
?>
<div class="ld ca ar">

<?php if ($O !== null): /* ═══════════════════ every agent ═══════════════════ */
    $onTarget = count(array_filter($O, static fn($a) => $a['met']));
    $onNow    = count(array_filter($O, static fn($a) => $a['online']));
    $overdueT = array_sum(array_column($O, 'overdue'));
?>
<header class="ld-head">
    <div class="ld-title">
        <span class="ld-title-ico"><i class="fa fa-id-badge" aria-hidden="true"></i></span>
        <div>
            <h1>Customer Relations reports <span class="n"><?= count($O) ?> agent<?= count($O) === 1 ? '' : 's' ?></span></h1>
            <p>One agent at a time: what they did, their follow-ups, the leads they entered and updated, and their time on the system.</p>
        </div>
    </div>
    <div class="ld-actions">
        <a href="index.php" class="ld-btn"><i class="fa fa-table-columns"></i>Pipeline</a>
        <a href="compliance.php" class="ld-btn"><i class="fa fa-user-check"></i>Compliance</a>
        <?php if ($O): ?>
        <a href="agent_report_print.php?agent=all" target="_blank" class="ld-btn primary"><i class="fa fa-file-pdf"></i>Download all reports</a>
        <?php endif; ?>
    </div>
</header>

<section class="ld-stats" aria-label="Summary">
    <div class="ld-stat t-wine"><span class="ic"><i class="fa fa-users"></i></span><div><b><?= count($O) ?></b><span>Customer Relations agents</span></div></div>
    <div class="ld-stat <?= $onTarget < count($O) ? 't-coral' : 't-emerald' ?>"><span class="ic"><i class="fa fa-bullseye"></i></span><div><b><?= $onTarget ?> / <?= count($O) ?></b><span>on this week's lead target</span></div></div>
    <div class="ld-stat t-sapphire"><span class="ic"><i class="fa fa-user-plus"></i></span><div><b><?= array_sum(array_column($O, 'entered')) ?></b><span>leads entered this week</span></div></div>
    <div class="ld-stat t-coral"><span class="ic"><i class="fa fa-phone-slash"></i></span><div><b><?= $overdueT ?></b><span>overdue follow-ups</span></div></div>
    <div class="ld-stat t-emerald"><span class="ic"><i class="fa fa-signal"></i></span><div><b><?= $onNow ?></b><span>on the system now</span></div></div>
</section>

<?php if (!$O): ?>
<div class="ld-empty"><span class="ld-empty-ico"><i class="fa fa-user-slash"></i></span><h3>No Customer Relations agents</h3>
    <p>Nobody active has the Customer Relations role.</p></div>
<?php else: ?>
<div class="ar-grid">
    <?php foreach ($O as $a): $red = !$a['met'] || $a['overdue'] > 0; ?>
    <article class="ar-card<?= $red ? ' is-red' : '' ?>">
        <div class="ar-who">
            <span class="ar-av"><?= e($initials($a['name'])) ?><i class="dot<?= $a['online'] ? ' on' : '' ?>" title="<?= $a['online'] ? 'On the system now' : 'Last seen ' . e($ago($a['last_seen'])) ?>"></i></span>
            <div><b><?= e($a['name']) ?></b><span><?= $a['online'] ? 'On the system now' : 'Last seen ' . e($ago($a['last_seen'])) ?></span></div>
            <?php if ($a['onLeave']): ?><span class="ar-chip info">On leave</span>
            <?php elseif (!$a['met']): ?><span class="ar-chip bad">Behind target</span>
            <?php else: ?><span class="ar-chip ok">On target</span><?php endif; ?>
        </div>
        <div class="ar-mini">
            <div class="<?= $a['met'] ? '' : 'bad' ?>"><b><?= (int)$a['entered'] ?> / <?= (int)$a['target'] ?></b><span>leads entered this week</span></div>
            <div><b><?= (int)$a['updated'] ?></b><span>leads updated this week</span></div>
            <div><b><?= (int)$a['activities'] ?></b><span>activities this week</span></div>
            <div class="<?= $a['overdue'] ? 'bad' : '' ?>"><b><?= (int)$a['overdue'] ?></b><span>overdue follow-ups</span></div>
            <div><b><?= (int)$a['upcoming'] ?></b><span>follow-ups next 7 days</span></div>
            <div class="<?= $a['avg'] !== null && $a['avg'] < 120 ? 'bad' : '' ?>"><b><?= e(crarMinutes((int)$a['today'])) ?></b><span>today · avg <?= $a['avg'] !== null ? e(crarMinutes($a['avg'])) : '—' ?></span></div>
        </div>
        <div class="ar-acts">
            <a class="ld-btn primary" href="agent_reports.php?agent=<?= (int)$a['id'] ?>"><i class="fa fa-chart-simple"></i>Open report</a>
            <a class="ld-btn" href="agent_report_print.php?agent=<?= (int)$a['id'] ?>" target="_blank"><i class="fa fa-file-pdf"></i>PDF</a>
        </div>
    </article>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php else: /* ═══════════════════ one agent ═══════════════════ */
    $St = $R['status'];
    $W  = $R['weeks'];
    $thisWeek = end($W) ?: ['updated' => 0];
    $todayRow = $R['days'][0] ?? ['minutes' => 0];
?>
<header class="ld-head">
    <div class="ld-title">
        <span class="ar-av" style="width:52px;height:52px;flex-basis:52px;font-size:17px"><?= e($initials($agent['name'])) ?>
            <i class="dot<?= $R['lastSeen'] && strtotime($R['lastSeen']) >= $nowTs - 300 ? ' on' : '' ?>"></i></span>
        <div>
            <?php if (!$isAgent): ?><a href="agent_reports.php" class="small text-decoration-none"><i class="fa fa-arrow-left me-1"></i>All agents</a><?php endif; ?>
            <h1><?= e($agent['name']) ?> <span class="n">Customer Relations</span></h1>
            <p>Last seen <?= e($ago($R['lastSeen'])) ?> · last activity <?= e($ago($St['lastActivity'])) ?>
               <?= !empty($agent['created_at']) ? ' · with us since ' . e(fmtDate($agent['created_at'], 'j M Y')) : '' ?></p>
        </div>
    </div>
    <div class="ld-actions">
        <form method="GET" class="d-flex gap-2">
            <?php if (!$isAgent): ?><input type="hidden" name="agent" value="<?= (int)$agentId ?>"><?php endif; ?>
            <select name="weeks" class="form-select ca-who" style="min-width:140px" onchange="this.form.submit()" aria-label="Weeks">
                <?php foreach ([4, 8, 12] as $n): ?><option value="<?= $n ?>" <?= $weeks === $n ? 'selected' : '' ?>><?= $n ?> weeks</option><?php endforeach; ?>
            </select>
            <select name="days" class="form-select ca-who" style="min-width:140px" onchange="this.form.submit()" aria-label="Days">
                <?php foreach ([7, 14, 28] as $n): ?><option value="<?= $n ?>" <?= $days === $n ? 'selected' : '' ?>>Last <?= $n ?> days</option><?php endforeach; ?>
            </select>
        </form>
        <a href="agent_report_print.php?<?= e(http_build_query(['agent' => $agentId, 'weeks' => $weeks, 'days' => $days])) ?>" target="_blank" class="ld-btn primary"><i class="fa fa-file-pdf"></i>Download report</a>
    </div>
</header>

<section class="ld-stats" aria-label="Summary">
    <div class="ld-stat <?= $St['weekAdded'] < $St['weekTarget'] ? 't-coral' : 't-emerald' ?>">
        <span class="ic"><i class="fa fa-user-plus"></i></span>
        <div><b><?= (int)$St['weekAdded'] ?> / <?= (int)$St['weekTarget'] ?></b><span>leads entered this week · <?= (int)$St['daysLeft'] ?> day<?= $St['daysLeft'] === 1 ? '' : 's' ?> left</span></div>
    </div>
    <div class="ld-stat t-sapphire"><span class="ic"><i class="fa fa-pen-to-square"></i></span><div><b><?= (int)$thisWeek['updated'] ?></b><span>leads updated this week</span></div></div>
    <div class="ld-stat t-coral"><span class="ic"><i class="fa fa-phone-slash"></i></span><div><b><?= count($R['overdue']) ?></b><span>overdue follow-ups</span></div></div>
    <div class="ld-stat t-gold"><span class="ic"><i class="fa fa-calendar-day"></i></span><div><b><?= count($R['upcoming']) ?></b><span>follow-ups in the next 14 days</span></div></div>
    <div class="ld-stat t-wine" title="Minutes actively using the system">
        <span class="ic"><i class="fa fa-stopwatch"></i></span>
        <div><b><?= e(crarMinutes((int)$todayRow['minutes'])) ?></b><span>active today · avg <?= $R['avgMinutes'] !== null ? e(crarMinutes($R['avgMinutes'])) : '—' ?> a working day</span></div>
    </div>
</section>

<!-- ── 1, 2, 3: what they did, what is overdue, what is coming ─────────── -->
<div class="ar-row3">
    <section class="ca-panel" style="--t-rgb:43,143,214">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-clock-rotate-left"></i></span>Recent activity</h2><span class="aside">latest 25</span></div>
        <div class="ca-panel-b">
            <?php if (!$R['recent']): ?><div class="ca-none">Nothing logged yet.</div><?php else: ?>
            <div class="ca-feed">
                <?php foreach ($R['recent'] as $a): $ty = $types[$a['type']] ?? [ucwords(str_replace('_', ' ', (string)$a['type'])), 'fa-pen', '#8a7d83']; ?>
                <a href="<?= $a['lead_id'] ? 'view_lead.php?id=' . (int)$a['lead_id'] : '#' ?>" style="--c:<?= e($ty[2]) ?>">
                    <span class="ic"><i class="fa <?= e($ty[1]) ?>"></i></span>
                    <span class="tx"><b><?= e($ty[0]) ?></b> · <?= e($a['lead_name'] ?: 'no lead') ?><span><?= e((string)$a['summary']) ?></span></span>
                    <time><?= e(fmtDate($a['created_at'], 'j M, H:i')) ?></time>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>
    <section class="ca-panel" style="--t-rgb:224,72,62">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-phone-slash"></i></span>Overdue follow-ups</h2><span class="aside"><?= count($R['overdue']) ?></span></div>
        <div class="ca-panel-b">
            <?php if (!$R['overdue']): ?><div class="ca-none"><i class="fa fa-circle-check me-1"></i>Nothing overdue.</div><?php else: ?>
            <div class="ar-list">
                <?php foreach ($R['overdue'] as $l): ?>
                <a class="ar-item" href="view_lead.php?id=<?= (int)$l['id'] ?>">
                    <b><?= e($l['name']) ?></b>
                    <em class="bad"><?= (int)$l['days'] ?> day<?= (int)$l['days'] === 1 ? '' : 's' ?> over</em>
                    <small>Due <?= e(fmtDate($l['follow_up_date'], 'j M')) ?> · <?= e(ucwords(str_replace('_', ' ', (string)$l['stage']))) ?>
                        · last contact <?= $l['last_contact'] ? e(fmtDate($l['last_contact'], 'j M')) : 'never' ?></small>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>
    <section class="ca-panel" style="--t-rgb:200,150,62">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-calendar-day"></i></span>Upcoming follow-ups</h2><span class="aside">next 14 days</span></div>
        <div class="ca-panel-b">
            <?php if (!$R['upcoming']): ?><div class="ca-none">Nothing scheduled.</div><?php else: ?>
            <div class="ar-list">
                <?php foreach ($R['upcoming'] as $l): $dd = (int)$l['days']; ?>
                <a class="ar-item" href="view_lead.php?id=<?= (int)$l['id'] ?>">
                    <b><?= e($l['name']) ?></b>
                    <em class="<?= $dd === 0 ? 'soon' : 'ok' ?>"><?= $dd === 0 ? 'Today' : ($dd === 1 ? 'Tomorrow' : e(fmtDate($l['follow_up_date'], 'D j M'))) ?></em>
                    <small><?= e(ucwords(str_replace('_', ' ', (string)$l['stage']))) ?><?= $l['phone'] ? ' · ' . e($l['phone']) : '' ?><?= $l['interested_in'] ? ' · ' . e(mb_strimwidth((string)$l['interested_in'], 0, 40, '…')) : '' ?></small>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- ── 4, 5: leads entered and leads updated, week by week ─────────────── -->
<div class="ca-row b">
    <section class="ca-panel" style="--t-rgb:18,163,127">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-user-plus"></i></span>Leads entered per week</h2>
            <span class="aside"><?= count(array_filter($W, static fn($w) => $w['met'] && !$w['current'])) ?> of <?= count($W) - 1 ?> past weeks on target</span></div>
        <div class="ca-panel-b">
            <div class="ca-key"><span><i style="background:#12a37f"></i>On target</span><span><i style="background:#dc2626"></i>Below target</span><span><i class="line" style="background:#d9ab55"></i>Target</span></div>
            <div class="ar-plot"><canvas id="arEntered" role="img" aria-label="Leads entered per week against the target"></canvas></div>
        </div>
    </section>
    <section class="ca-panel" style="--t-rgb:53,99,217">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-pen-to-square"></i></span>Leads updated per week</h2>
            <span class="aside">different leads worked on</span></div>
        <div class="ca-panel-b">
            <div class="ca-key"><span><i style="background:#3563d9"></i>Leads updated</span><span><i class="line" style="background:#d9ab55"></i>Activities logged</span></div>
            <div class="ar-plot"><canvas id="arUpdated" role="img" aria-label="Leads updated and activities logged per week"></canvas></div>
        </div>
    </section>
</div>

<!-- ── 6: time on the system, day by day ───────────────────────────────── -->
<section class="ca-panel full" style="--t-rgb:142,27,58">
    <div class="ca-panel-h">
        <h2><span class="ic"><i class="fa fa-stopwatch"></i></span>Time active on the system, per day</h2>
        <span class="aside">Click a day to see its sessions and everything logged.<?= $R['lowDays'] ? ' ' . (int)$R['lowDays'] . ' working day' . ($R['lowDays'] === 1 ? '' : 's') . ' under an hour.' : '' ?></span>
    </div>
    <div class="ca-panel-b">
        <?php if ($R['since'] !== ''): ?>
        <p class="ar-since"><i class="fa fa-circle-info me-1"></i>Counted while the system is open in front of them and being used; idle time and background tabs are not counted. Kept since <?= e(fmtDate($R['since'], 'j M Y')) ?>.</p>
        <?php endif; ?>
        <div class="table-responsive">
        <table class="ar-days">
            <thead><tr>
                <th>Day</th><th>Time on the system <span class="text-muted fw-normal">7:00 – 20:00</span></th><th>Active</th>
                <th class="hide-sm">First – last seen</th><th class="hide-sm">Sessions</th><th>Entered</th><th>Activities</th><th>Updated</th><th>Why</th>
            </tr></thead>
            <tbody>
            <?php foreach ($R['days'] as $i => $d):
                $off  = crarDayOff($d, $R);
                $low  = crarDayLow($d, $R);
                $did  = 'arDay' . $i;
            ?>
                <tr class="day<?= $off ? ' off' : '' ?><?= $low ? ' low' : '' ?>" data-detail="<?= $did ?>" aria-expanded="false" title="Click for the detail">
                    <td class="ar-date"><b><?= e(date('D j M', strtotime($d['date']))) ?></b><span><?= $d['date'] === $R['clock']['today'] ? 'Today' : e(date('Y', strtotime($d['date']))) ?></span></td>
                    <td class="ar-time">
                        <div class="ar-track">
                            <span class="noon" style="left:<?= round((12 - 7) / 13 * 100, 2) ?>%"></span>
                            <?php foreach ($d['spans'] as $s):
                                $st0 = (int)date('G', strtotime($s['start_at'])) * 60 + (int)date('i', strtotime($s['start_at'])) - 420;
                                $en0 = (int)date('G', strtotime($s['end_at'])) * 60 + (int)date('i', strtotime($s['end_at'])) - 420 + 1;
                                $st0 = max(0, min(780, $st0)); $en0 = max(0, min(780, $en0));
                                if ($en0 <= $st0) continue; ?>
                            <i style="left:<?= round($st0 / 780 * 100, 2) ?>%;width:<?= round(($en0 - $st0) / 780 * 100, 2) ?>%"
                               title="<?= e(date('H:i', strtotime($s['start_at'])) . '–' . date('H:i', strtotime($s['end_at'])) . ', ' . (int)$s['beats'] . ' min active') ?>"></i>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($i === 0): ?><div class="ar-ticks"><span>7</span><span>10</span><span>13</span><span>16</span><span>20</span></div><?php endif; ?>
                    </td>
                    <td><span class="ar-mins<?= $low ? ' bad' : '' ?>"><?= e(crarMinutes((int)$d['minutes'])) ?></span></td>
                    <td class="hide-sm small"><?= $d['first'] ? e(date('H:i', strtotime($d['first'])) . ' – ' . date('H:i', strtotime($d['last']))) : '—' ?></td>
                    <td class="hide-sm"><?= count($d['spans']) ?: '—' ?></td>
                    <td><?= (int)$d['entered'] ?: '<span class="ca-muted">0</span>' ?></td>
                    <td><?= (int)$d['activities'] ?: '<span class="ca-muted">0</span>' ?></td>
                    <td><?= (int)$d['updated'] ?: '<span class="ca-muted">0</span>' ?></td>
                    <td><div class="ar-notes"><?php foreach ($d['notes'] as [$tone, $txt]): ?><span class="ar-note <?= e($tone) ?>"><?= e($txt) ?></span><?php endforeach; ?></div></td>
                </tr>
                <tr class="ar-detail" id="<?= $did ?>" hidden>
                    <td colspan="9">
                        <div class="ar-detail-grid">
                            <div>
                                <h4>Sessions on the system</h4>
                                <?php if (!$d['spans']): ?><p class="small ca-muted mb-0">None.</p><?php else: ?>
                                <ul>
                                    <?php foreach ($d['spans'] as $s): ?>
                                    <li><time><?= e(date('H:i', strtotime($s['start_at'])) . ' – ' . date('H:i', strtotime($s['end_at']))) ?></time>
                                        <span><?= (int)$s['beats'] ?> min active · <?= (int)$s['pages'] ?> page<?= (int)$s['pages'] === 1 ? '' : 's' ?>
                                            <?= $s['last_path'] ? ' · last on ' . e(basename((string)$s['last_path'])) : '' ?></span></li>
                                    <?php endforeach; ?>
                                </ul>
                                <?php endif; ?>
                            </div>
                            <div>
                                <h4>What they logged</h4>
                                <?php if (!$d['acts']): ?><p class="small ca-muted mb-0">Nothing logged<?= $d['entered'] ? ' (but ' . (int)$d['entered'] . ' lead' . ($d['entered'] === 1 ? '' : 's') . ' entered)' : '' ?>.</p><?php else: ?>
                                <ul>
                                    <?php foreach ($d['acts'] as $a): $ty = $types[$a['type']] ?? [ucwords(str_replace('_', ' ', (string)$a['type'])), 'fa-pen', '#8a7d83']; ?>
                                    <li><time><?= e(date('H:i', strtotime($a['created_at']))) ?> · <?= e($ty[0]) ?></time>
                                        <span><?php if ($a['lead_id']): ?><a href="view_lead.php?id=<?= (int)$a['lead_id'] ?>"><?= e($a['lead_name']) ?></a> — <?php endif; ?><?= e((string)$a['summary']) ?></span></li>
                                    <?php endforeach; ?>
                                </ul>
                                <?php endif; ?>
                            </div>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>
</section>
<?php endif; ?>

</div><!-- /.ar -->
<?php include __DIR__ . '/../../includes/footer.php'; ?>
