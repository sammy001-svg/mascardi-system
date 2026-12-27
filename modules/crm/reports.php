<?php
/**
 * CRM analytics: the leads, the Customer Relations team and their activity
 * across the system, for a period.
 *
 * The figures: leads added, activity logged, speed to lead, deliveries and the
 * win rate, and how many of the period's new leads have converted, each against
 * the period before. Then twelve months of trend and the pipeline as it stands;
 * the team, person by person (leads entered against the target, activity by
 * type, speed to lead, deliveries, overdue and quiet leads, warnings); what the
 * activity was and when in the week it happened; where the leads came from and
 * how each source converts; follow-up discipline; why leads were lost; test
 * drives; the latest activity.
 *
 * A Customer Relations agent sees all of it for themselves only. Report opens
 * the same as a formal document on the company letterhead
 * (analytics_report.php); _analytics.php reads the data for both.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_analytics.php';
requireLogin();
canAccess('crm') || redirect(BASE_URL . '/index.php');

$db = getDB();
$f  = crmaFilters($db, $_GET);
$R  = crmaReport($db, $f);
$K  = $R['kpi']; $P = $R['prev']; $C = $R['cohort']; $SP = $R['speed']; $D = $R['discipline'];
$stages = crmaStages(); $sources = crmaSources(); $types = crmaActivityTypes();
$isAgent   = $f['isAgent'];
$pageTitle = $isAgent ? 'My Performance' : 'CRM Analytics';

// People to pick from (not for an agent, who sees themselves).
$people = [];
if (!$isAgent) {
    try {
        $people = $db->query("SELECT u.id, u.name, u.role FROM users u
                               WHERE u.status = 'active' AND (u.role = 'customer_relations'
                                  OR u.id IN (SELECT DISTINCT assigned_to FROM crm_leads WHERE assigned_to IS NOT NULL))
                            ORDER BY (u.role = 'customer_relations') DESC, u.name")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {}
}
$whoName = '';
if ($f['agent'] > 0) {
    foreach ($people as $p) if ((int)$p['id'] === $f['agent']) $whoName = $p['name'];
    if ($whoName === '' && $isAgent) $whoName = (string)(authUser()['name'] ?? '');
}

$link  = static fn(array $over = []) => 'reports.php?' . crmaQuery($f, $over);
$delta = static function (float $now, float $was, string $vs): string {
    $d = crmaDelta($now, $was);
    if (!$d) return '';
    $ico = $d[1] === 'up' ? 'fa-arrow-trend-up' : ($d[1] === 'down' ? 'fa-arrow-trend-down' : 'fa-minus');
    return '<span class="ca-delta ' . $d[1] . '" title="Compared with ' . e($vs) . '"><i class="fa ' . $ico . '"></i>' . e($d[0]) . '</span>';
};
$initials = static function (string $n): string {
    $o = ''; foreach (array_slice(preg_split('/\s+/', trim($n)) ?: [], 0, 2) as $w) $o .= mb_strtoupper(mb_substr($w, 0, 1));
    return $o ?: '?';
};
$ago = static function (?string $at): string {
    if (!$at) return 'never';
    $d = (int)floor((time() - strtotime($at)) / 86400);
    return $d <= 0 ? 'today' : ($d === 1 ? 'yesterday' : $d . ' days ago');
};
$pipeTotal = array_sum(array_map(static fn($r) => (int)$r['n'], $R['pipeline']));
$pipeValue = array_sum(array_map(static fn($r) => (float)$r['v'], $R['pipeline']));
$pipeMax   = max(1, (int)max(array_map(static fn($r) => (int)$r['n'], $R['pipeline'] ?: [['n' => 0]])));
$actTotal  = array_sum(array_map(static fn($r) => (int)$r['n'], $R['actTypes']));
$actMax    = max(1, (int)max(array_map(static fn($r) => (int)$r['n'], $R['actTypes'] ?: [['n' => 0]])));
$lostMax   = max(1, (int)max(array_map(static fn($r) => (int)$r['n'], $R['lostWhy'] ?: [['n' => 0]])));

$extraJs = '<script src="' . BASE_URL . '/assets/vendor/chartjs/chart.umd.min.js"></script>
<script>
(function () {
    var el = document.getElementById("caTrend");
    if (!el || !window.Chart) return;
    var dark = document.documentElement.getAttribute("data-theme") === "dark";
    Chart.defaults.font.family = "Inter, system-ui, sans-serif";
    Chart.defaults.color = dark ? "#c9b3bc" : "#5e4a52";
    var T = ' . json_encode($R['trend']) . ';
    new Chart(el, {
        data: { labels: T.labels, datasets: [
            { type: "bar", label: "Leads added", data: T.added, backgroundColor: dark ? "rgba(224,87,127,.75)" : "rgba(142,27,58,.82)", borderRadius: 6, maxBarThickness: 26, order: 3 },
            { type: "bar", label: "Delivered", data: T.delivered, backgroundColor: dark ? "rgba(47,199,156,.75)" : "rgba(18,163,127,.8)", borderRadius: 6, maxBarThickness: 26, order: 2 },
            { type: "bar", label: "Lost", data: T.lost, backgroundColor: dark ? "rgba(168,153,159,.55)" : "rgba(138,125,131,.45)", borderRadius: 6, maxBarThickness: 26, order: 4 },
            { type: "line", label: "Activities", data: T.activities, yAxisID: "a", borderColor: "#d9ab55", backgroundColor: "#d9ab55",
              tension: .35, pointRadius: 3, borderWidth: 2.5, order: 1 }
        ] },
        options: { responsive: true, maintainAspectRatio: false, interaction: { mode: "index", intersect: false },
            plugins: { legend: { display: false } },
            scales: { x: { grid: { display: false } },
                      y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: dark ? "rgba(255,255,255,.06)" : "rgba(60,16,30,.07)" },
                           title: { display: true, text: "Leads" } },
                      a: { beginAtZero: true, position: "right", grid: { display: false }, ticks: { precision: 0 },
                           title: { display: true, text: "Activities" } } } }
    });
}());
</script>';

$pageStyles = ['leads.css', 'crm_analytics.css'];
include __DIR__ . '/../../includes/header.php';
?>
<div class="ld ca">

<header class="ld-head">
    <div class="ld-title">
        <span class="ld-title-ico"><i class="fa fa-chart-pie" aria-hidden="true"></i></span>
        <div>
            <h1><?= $isAgent ? 'My performance' : 'CRM analytics' ?> <span class="n"><?= e($f['label']) ?></span></h1>
            <p><?= $isAgent ? 'Your leads and everything you did on them, against the period before.'
                             : ($whoName !== '' ? e($whoName) . ': their leads and activity, against the period before.'
                                                : 'Every lead, the Customer Relations team and their activity across the system.') ?></p>
        </div>
    </div>
    <div class="ld-actions">
        <?php if (!$isAgent && $people): ?>
        <form method="GET" class="d-flex">
            <input type="hidden" name="period" value="<?= e($f['period']) ?>">
            <?php if ($f['period'] === 'custom'): ?><input type="hidden" name="date_from" value="<?= e($f['from']) ?>"><input type="hidden" name="date_to" value="<?= e($f['to']) ?>"><?php endif; ?>
            <select name="agent" class="form-select ca-who" onchange="this.form.submit()" aria-label="Person">
                <option value="">Everybody</option>
                <?php foreach ($people as $p): ?>
                <option value="<?= (int)$p['id'] ?>" <?= $f['agent'] === (int)$p['id'] ? 'selected' : '' ?>>
                    <?= e($p['name']) ?><?= $p['role'] === 'customer_relations' ? '' : ' (' . e(ucwords(str_replace('_', ' ', (string)$p['role']))) . ')' ?>
                </option>
                <?php endforeach; ?>
            </select>
        </form>
        <?php endif; ?>
        <?php if (!$isAgent && crmcCanView()): ?>
        <a href="compliance.php" class="ld-btn"><i class="fa fa-user-check"></i>Compliance</a>
        <?php endif; ?>
        <button type="button" class="ld-btn primary" data-bs-toggle="modal" data-bs-target="#caReport"><i class="fa fa-file-pdf"></i>Report</button>
    </div>
</header>

<div class="ca-periods">
    <nav class="ld-tabs" aria-label="Period">
        <?php foreach (crmaPeriods() as $k => $lbl): if ($k === 'custom') continue; ?>
        <a class="ld-tab s-all<?= $f['period'] === $k ? ' on' : '' ?>" href="<?= e($link(['period' => $k, 'date_from' => null, 'date_to' => null])) ?>"><span class="dot"></span><?= e($lbl) ?></a>
        <?php endforeach; ?>
    </nav>
    <div class="dropdown">
        <button type="button" class="ld-tab s-all<?= $f['period'] === 'custom' ? ' on' : '' ?>" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
            <span class="dot"></span>Custom <i class="fa fa-chevron-down ms-1" style="font-size:9px"></i>
        </button>
        <form method="GET" class="dropdown-menu dropdown-menu-end p-3" style="min-width:280px">
            <input type="hidden" name="period" value="custom">
            <?php if (!$isAgent && $f['agent']): ?><input type="hidden" name="agent" value="<?= (int)$f['agent'] ?>"><?php endif; ?>
            <div class="row g-2">
                <div class="col-6"><label class="form-label small fw-semibold mb-1">From</label>
                    <input type="date" name="date_from" class="form-control form-control-sm" value="<?= e($f['from']) ?>" max="<?= e($f['today']) ?>"></div>
                <div class="col-6"><label class="form-label small fw-semibold mb-1">To</label>
                    <input type="date" name="date_to" class="form-control form-control-sm" value="<?= e($f['to']) ?>" max="<?= e($f['today']) ?>"></div>
            </div>
            <button class="btn btn-primary btn-sm w-100 mt-2"><i class="fa fa-check me-1"></i>Show this period</button>
        </form>
    </div>
</div>

<!-- ── The figures ──────────────────────────────────────────────────────── -->
<section class="ld-stats" aria-label="Summary">
    <div class="ld-stat t-wine">
        <span class="ic"><i class="fa fa-user-plus"></i></span>
        <div><b><?= number_format($K['added']) ?></b><span>leads added</span><?= $delta($K['added'], $P['added'], $f['prevLabel']) ?></div>
    </div>
    <div class="ld-stat t-sapphire">
        <span class="ic"><i class="fa fa-phone-volume"></i></span>
        <div><b><?= number_format($K['activities']) ?></b><span>activities on <?= number_format($K['contacted']) ?> leads</span><?= $delta($K['activities'], $P['activities'], $f['prevLabel']) ?></div>
    </div>
    <div class="ld-stat t-gold" title="How long a new lead waited for its first call, message or note from a person (median)">
        <span class="ic"><i class="fa fa-stopwatch"></i></span>
        <div><b><?= e(crmaDuration($SP['median'])) ?></b><span>to first contact · <?= $SP['withinPct'] !== null ? number_format($SP['withinPct']) . '% in a day' : 'no new leads' ?></span></div>
    </div>
    <div class="ld-stat t-emerald">
        <span class="ic"><i class="fa fa-handshake"></i></span>
        <div><b><?= number_format($K['delivered']) ?></b><span>delivered<?= $K['winRate'] !== null ? ' · ' . number_format($K['winRate']) . '% win rate' : '' ?></span><?= $delta($K['delivered'], $P['delivered'], $f['prevLabel']) ?></div>
    </div>
    <div class="ld-stat t-coral" title="Of the leads added in this period, how many have been delivered so far">
        <span class="ic"><i class="fa fa-filter"></i></span>
        <div><b><?= $C['conv'] !== null ? number_format($C['conv'], 1) . '%' : '—' ?></b><span>of new leads converted · <?= (int)$C['reserved'] ?> reserved</span></div>
    </div>
</section>

<!-- ── Trend and pipeline ───────────────────────────────────────────────── -->
<div class="ca-row a">
    <section class="ca-panel">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-chart-column"></i></span>Twelve months</h2>
            <span class="aside">to <?= e(date('M Y', strtotime($f['to']))) ?></span></div>
        <div class="ca-panel-b">
            <div class="ca-key">
                <span><i style="background:var(--brand)"></i>Leads added</span>
                <span><i style="background:#12a37f"></i>Delivered</span>
                <span><i style="background:#8a7d83"></i>Lost</span>
                <span><i class="line" style="background:#d9ab55"></i>Activities</span>
            </div>
            <div class="ca-plot"><canvas id="caTrend" role="img" aria-label="Leads, deliveries, losses and activities by month"></canvas></div>
        </div>
    </section>
    <section class="ca-panel" style="--t-rgb:124,77,219">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-layer-group"></i></span>Pipeline now</h2><span class="aside">open leads</span></div>
        <div class="ca-panel-b">
            <?php if (!$R['pipeline']): ?><div class="ca-none">No open leads.</div><?php else: ?>
            <div class="ca-bars">
                <?php foreach ($R['pipeline'] as $r): [$sl, $sc] = $stages[$r['k']] ?? [crmaLabel([], $r['k']), '#8a7d83']; ?>
                <a class="ca-bar text-decoration-none" style="--c:<?= e($sc) ?>" href="leads.php?stage=<?= e(urlencode((string)$r['k'])) ?>">
                    <b><i class="fa fa-circle" style="font-size:8px"></i><span><?= e($sl) ?></span></b>
                    <em><?= (int)$r['n'] ?><small><?= (float)$r['v'] > 0 ? 'KES ' . number_format((float)$r['v'] / 1e6, 1) . 'M' : '' ?></small></em>
                    <span class="ca-track"><i style="width:<?= round((int)$r['n'] / $pipeMax * 100) ?>%"></i></span>
                </a>
                <?php endforeach; ?>
            </div>
            <div class="ca-pipe-total"><span><b><?= number_format($pipeTotal) ?></b> open leads</span><span>budgets <b>KES <?= number_format($pipeValue) ?></b></span></div>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- ── The team ─────────────────────────────────────────────────────────── -->
<section class="ca-panel full" style="--t-rgb:200,150,62">
    <div class="ca-panel-h">
        <h2><span class="ic"><i class="fa fa-people-group"></i></span><?= $isAgent ? 'Your numbers' : 'Customer Relations and the sales team' ?></h2>
        <span class="aside">Leads entered are held to <?= (int)$R['settings']['target'] ?> a week; red is below it</span>
    </div>
    <?php if (!$R['team']): ?>
    <div class="ca-none">Nobody has leads or activity in this period.</div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-hover ca-team">
            <thead>
                <tr>
                    <th class="ps-3">Person</th>
                    <th>Leads entered</th>
                    <th class="text-end">Assigned</th>
                    <th>Activities</th>
                    <th class="text-end">Leads contacted</th>
                    <th class="text-end" title="Median time to first contact on their new leads">Speed to lead</th>
                    <th class="text-end">Delivered / lost</th>
                    <th class="text-end" title="As things stand now">Overdue</th>
                    <th class="text-end" title="As things stand now">Inactive</th>
                    <th>Last activity</th>
                    <th class="text-end pe-3">Warnings</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($R['team'] as $t):
                $pct = $t['target'] ? min(100, (int)round($t['entered'] / $t['target'] * 100)) : 100; ?>
                <tr class="<?= $t['met'] === false ? 'is-red' : '' ?>">
                    <td class="ps-3">
                        <div class="ca-person">
                            <span class="ca-av"><?= e($initials($t['name'])) ?></span>
                            <span><b><?php if (!$isAgent): ?><a class="text-reset text-decoration-none" href="<?= e($link(['agent' => $t['id']])) ?>"><?= e($t['name']) ?></a><?php else: ?><?= e($t['name']) ?><?php endif; ?></b>
                                <span class="ca-role<?= $t['isCr'] ? ' cr' : '' ?>"><?= $t['isCr'] ? 'Customer Relations' : e(ucwords(str_replace('_', ' ', $t['role']))) ?></span></span>
                        </div>
                    </td>
                    <td class="ca-target">
                        <?php if ($t['target'] !== null): ?>
                        <span class="v <?= $t['met'] ? 'ok' : 'bad' ?>"><?= (int)$t['entered'] ?></span> <span class="ca-muted">/ <?= (int)$t['target'] ?></span>
                        <div class="ca-meter" style="--c:<?= $t['met'] ? '#12a37f' : '#dc2626' ?>"><i style="width:<?= $pct ?>%"></i></div>
                        <?php else: ?><span class="ca-num"><?= (int)$t['entered'] ?></span> <span class="ca-muted small">no target</span><?php endif; ?>
                    </td>
                    <td class="text-end"><span class="ca-num"><?= (int)$t['assigned'] ?></span><?= $t['conv'] !== null ? '<div class="small ca-muted">' . number_format($t['conv']) . '% won</div>' : '' ?></td>
                    <td>
                        <span class="ca-num"><?= (int)$t['activities'] ?></span>
                        <div class="ca-acts">
                            <?php foreach (['call', 'whatsapp', 'visit', 'test_drive'] as $tk): if (empty($t['types'][$tk])) continue; ?>
                            <span title="<?= e($types[$tk][0]) ?>"><i class="fa <?= e($types[$tk][1]) ?>" style="color:<?= e($types[$tk][2]) ?>"></i><?= (int)$t['types'][$tk] ?></span>
                            <?php endforeach; ?>
                        </div>
                    </td>
                    <td class="text-end"><?= (int)$t['contacted'] ?></td>
                    <td class="text-end"><?= $t['speedN'] ? e(crmaDuration($t['speed'])) : '<span class="ca-muted">—</span>' ?></td>
                    <td class="text-end"><span class="ca-num"><?= (int)$t['delivered'] ?></span> <span class="ca-muted">/ <?= (int)$t['lost'] ?></span></td>
                    <td class="text-end"><?= $t['overdue'] ? '<span class="ca-bad">' . (int)$t['overdue'] . '</span>' : '0' ?></td>
                    <td class="text-end"><?= $t['inactive'] ? '<span class="ca-bad">' . (int)$t['inactive'] . '</span>' : '0' ?></td>
                    <td class="small ca-muted"><?= e($ago($t['last_activity'])) ?></td>
                    <td class="text-end pe-3"><?= (int)$t['warnings'] ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<!-- ── The activity ─────────────────────────────────────────────────────── -->
<div class="ca-row b">
    <section class="ca-panel" style="--t-rgb:53,99,217">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-list-check"></i></span>What was done</h2><span class="aside"><?= number_format($actTotal) ?> activities</span></div>
        <div class="ca-panel-b">
            <?php if (!$R['actTypes']): ?><div class="ca-none">Nothing was logged in this period.</div><?php else: ?>
            <div class="ca-bars">
                <?php foreach ($R['actTypes'] as $r): $ty = $types[$r['k']] ?? [crmaLabel([], $r['k']), 'fa-circle', '#8a7d83']; ?>
                <div class="ca-bar" style="--c:<?= e($ty[2]) ?>">
                    <b><i class="fa <?= e($ty[1]) ?>"></i><span><?= e($ty[0]) ?></span></b>
                    <em><?= number_format((int)$r['n']) ?><small><?= $actTotal ? number_format((int)$r['n'] / $actTotal * 100) : 0 ?>%</small></em>
                    <span class="ca-track"><i style="width:<?= round((int)$r['n'] / $actMax * 100) ?>%"></i></span>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>
    <section class="ca-panel" style="--t-rgb:142,27,58">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-calendar-week"></i></span>When the work happens</h2><span class="aside">by day and hour</span></div>
        <div class="ca-panel-b">
            <?php $hm = $R['heat']; $days = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']; ?>
            <div class="ca-heat" role="img" aria-label="Activities by weekday and hour">
                <span></span>
                <?php for ($h = 7; $h <= 20; $h++): ?><span class="hl"><?= $h % 2 ? '' : $h ?></span><?php endfor; ?>
                <?php foreach ($hm['grid'] as $d => $hours): ?>
                <span class="dl"><?= e($days[$d]) ?></span>
                <?php foreach ($hours as $h => $n): ?>
                <span class="c" style="--v:<?= $hm['max'] ? number_format($n / $hm['max'], 2, '.', '') : 0 ?>" title="<?= e($days[$d]) ?> <?= $h ?>:00 — <?= (int)$n ?> activities"></span>
                <?php endforeach; ?>
                <?php endforeach; ?>
            </div>
            <div class="ca-heat-key">
                Fewer <i style="background:rgba(var(--brand-rgb),.1)"></i><i style="background:rgba(var(--brand-rgb),.4)"></i><i style="background:rgba(var(--brand-rgb),.7)"></i><i style="background:rgba(var(--brand-rgb),.96)"></i> More
                <?php if ($hm['outside']): ?><span class="ms-auto"><?= (int)$hm['outside'] ?> outside 7am–9pm</span><?php endif; ?>
            </div>
        </div>
    </section>
</div>

<!-- ── Sources, discipline, losses ──────────────────────────────────────── -->
<div class="ca-row c">
    <section class="ca-panel" style="--t-rgb:18,163,127">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-bullhorn"></i></span>Where the leads came from</h2></div>
        <div class="ca-panel-b">
            <?php if (!$R['sources']): ?><div class="ca-none">No new leads in this period.</div><?php else: ?>
            <table class="ca-src">
                <thead><tr><th>Source</th><th class="text-end">Leads</th><th class="text-end">Delivered</th><th class="text-end">Lost</th><th class="text-end">Converted</th></tr></thead>
                <tbody>
                <?php foreach ($R['sources'] as $r): $n = (int)$r['n']; ?>
                <tr><td><?= e(crmaLabel($sources, $r['k'])) ?></td><td class="text-end fw-bold"><?= $n ?></td>
                    <td class="text-end"><?= (int)$r['won'] ?></td><td class="text-end"><?= (int)$r['lost'] ?></td>
                    <td class="text-end"><span class="ca-conv"><?= $n ? number_format((int)$r['won'] / $n * 100) : 0 ?>%</span></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
    </section>
    <section class="ca-panel" style="--t-rgb:224,72,62">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-clipboard-check"></i></span>Follow-up discipline</h2><span class="aside">now</span></div>
        <div class="ca-panel-b">
            <div class="ca-disc">
                <div class="ca-tile <?= $D['datedPct'] !== null && $D['datedPct'] >= 90 ? 'ok' : 'bad' ?>"><b><?= $D['datedPct'] !== null ? number_format($D['datedPct']) . '%' : '—' ?></b><span>of <?= number_format($D['open']) ?> open leads have a follow-up date</span></div>
                <div class="ca-tile <?= $D['overdue'] ? 'bad' : 'ok' ?>"><b><?= number_format($D['overdue']) ?></b><span>overdue follow-ups</span></div>
                <div class="ca-tile <?= $D['inactive'] ? 'bad' : 'ok' ?>"><b><?= number_format($D['inactive']) ?></b><span>no contact for <?= (int)$R['settings']['inactive'] ?>+ days</span></div>
                <div class="ca-tile"><b><?= $D['silent'] !== null ? number_format($D['silent'], 1) : '—' ?></b><span>days since last contact, on average</span></div>
            </div>
        </div>
    </section>
    <section class="ca-panel" style="--t-rgb:138,125,131">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-circle-xmark"></i></span>Why leads were lost</h2></div>
        <div class="ca-panel-b">
            <?php if (!$R['lostWhy']): ?><div class="ca-none">No leads were lost in this period.</div><?php else: ?>
            <div class="ca-bars">
                <?php foreach ($R['lostWhy'] as $r): ?>
                <div class="ca-bar" style="--c:#8a7d83">
                    <b><span title="<?= e($r['k']) ?>"><?= e($r['k']) ?></span></b><em><?= (int)$r['n'] ?></em>
                    <span class="ca-track"><i style="width:<?= round((int)$r['n'] / $lostMax * 100) ?>%"></i></span>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- ── Test drives and the latest activity ──────────────────────────────── -->
<div class="ca-row b">
    <section class="ca-panel" style="--t-rgb:124,77,219">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-car-side"></i></span>Test drives</h2></div>
        <div class="ca-panel-b">
            <?php $TD = $R['testDrives']; ?>
            <div class="ca-td">
                <div class="ca-tile"><b><?= (int)$TD['n'] ?></b><span>booked</span></div>
                <div class="ca-tile ok"><b><?= (int)$TD['done'] ?></b><span>completed</span></div>
                <div class="ca-tile <?= $TD['missed'] ? 'bad' : '' ?>"><b><?= (int)$TD['missed'] ?></b><span>cancelled or no-show</span></div>
                <div class="ca-tile"><b><?= $TD['done'] ? number_format($TD['converted'] / $TD['done'] * 100) . '%' : '—' ?></b><span>reserved or bought after</span></div>
            </div>
            <div class="mt-3 small ca-muted">
                <i class="fa fa-circle-info me-1"></i><?= (int)$C['n'] ?> leads added in the period: <?= (int)$C['won'] ?> delivered, <?= (int)$C['reserved'] ?> reserved,
                <?= (int)$C['lost'] ?> lost, <?= (int)$C['open'] ?> still open. <?= (int)$SP['never'] ?> of them have not been contacted yet.
            </div>
        </div>
    </section>
    <section class="ca-panel" style="--t-rgb:43,143,214">
        <div class="ca-panel-h"><h2><span class="ic"><i class="fa fa-clock-rotate-left"></i></span>Latest activity</h2></div>
        <div class="ca-panel-b">
            <?php if (!$R['feed']): ?><div class="ca-none">Nothing logged in this period.</div><?php else: ?>
            <div class="ca-feed">
                <?php foreach ($R['feed'] as $a): $ty = $types[$a['type']] ?? [crmaLabel([], $a['type']), 'fa-pen', '#8a7d83']; ?>
                <a href="<?= $a['lead_id'] ? 'view_lead.php?id=' . (int)$a['lead_id'] : '#' ?>" style="--c:<?= e($ty[2]) ?>">
                    <span class="ic"><i class="fa <?= e($ty[1]) ?>"></i></span>
                    <span class="tx"><b><?= e($a['user_name'] ?: 'System') ?></b> · <?= e(rtrim($ty[0], 's')) ?> on <b><?= e($a['lead_name'] ?: 'a lead') ?></b>
                        <span><?= e((string)$a['summary']) ?></span></span>
                    <time><?= e(fmtDate($a['created_at'], 'j M, H:i')) ?></time>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>
</div>

</div><!-- /.ca -->

<?php ob_start(); ?>
<div class="modal fade ld-modal ld ca" id="caReport" tabindex="-1" aria-labelledby="caReportTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="GET" action="analytics_report.php" target="_blank">
            <input type="hidden" name="opts" value="1">
            <input type="hidden" name="period" value="<?= e($f['period']) ?>">
            <?php if ($f['period'] === 'custom'): ?><input type="hidden" name="date_from" value="<?= e($f['from']) ?>"><input type="hidden" name="date_to" value="<?= e($f['to']) ?>"><?php endif; ?>
            <?php if (!$isAgent && $f['agent']): ?><input type="hidden" name="agent" value="<?= (int)$f['agent'] ?>"><?php endif; ?>
            <div class="modal-header">
                <span class="ld-modal-ico"><i class="fa fa-file-pdf"></i></span>
                <h5 class="modal-title" id="caReportTitle">CRM report<small>On the company letterhead, ready to save as PDF or print</small></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="ca-scope">Covers <b><?= e($f['label']) ?></b><?= $whoName !== '' ? ' for <b>' . e($whoName) . '</b>' : ', everybody' ?>:
                    <?= number_format($K['added']) ?> new leads, <?= number_format($K['activities']) ?> activities, <?= number_format($K['delivered']) ?> delivered.</div>
                <div class="ca-opts">
                    <label class="ca-opt"><input type="checkbox" name="team" value="1" checked>
                        <span><b>Team performance</b><span>Each person's leads, activity, speed to lead and target, with those below it in red.</span></span></label>
                    <label class="ca-opt"><input type="checkbox" name="detail" value="1" checked>
                        <span><b>Sources, activity and discipline</b><span>Where leads came from, what was done and when, follow-ups, losses and test drives.</span></span></label>
                    <label class="ca-opt"><input type="checkbox" name="sign" value="1" checked>
                        <span><b>Sign-off block</b><span>Prepared by, checked by and approved by.</span></span></label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" name="format" value="csv" formtarget="_self" class="btn btn-light"><i class="fa fa-file-excel me-1"></i>Spreadsheet</button>
                <button type="submit" class="btn btn-primary"><i class="fa fa-file-pdf me-1"></i>Open the report</button>
            </div>
        </form>
    </div>
</div>
<?php $extraModal = ob_get_clean(); ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
