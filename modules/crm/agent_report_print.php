<?php
/**
 * Individual Customer Relations reports as a formal document on the company
 * letterhead: one agent's, or every agent's in one pack.
 *
 *   ?agent=ID       one agent (an agent opening it gets their own, whatever ID)
 *   ?agent=all      a cover page with the team at a glance, then each agent's
 *                   report on pages of its own
 *   &weeks=4|8|12   weeks of leads entered and leads updated   (default 8)
 *   &days=7|14|28   days of time on the system                 (default 14)
 *   &format=csv     the same figures as a spreadsheet
 *
 * Each report: a summary in plain words and the headline figures; then, in
 * the order management asked for them, 1 recent activity, 2 overdue
 * follow-ups, 3 upcoming follow-ups, 4 and 5 leads entered and leads updated
 * per week, 6 time active on the system per day with why each short day was
 * short (its sessions and what was logged); definitions; sign-off.
 *
 * A4, saved as PDF through the browser's own PDF writer or printed
 * (includes/report_doc.php). Data from _agent_report.php.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/report_doc.php';
require_once __DIR__ . '/_agent_report.php';
requireLogin();
if (!canAccess('crm')) {
    http_response_code(403);
    exit('Sales & CRM is not open to your account.');
}

$db      = getDB();
$me      = authUser();
$isAgent = ($me['role'] ?? '') === 'customer_relations';
if (!$isAgent && !crmcCanView()) {
    http_response_code(403);
    exit('Customer Relations reports are for the general manager, the sales manager and the administrators.');
}
$pick = static function (string $k, array $ok, int $def): int {
    $v = (int)($_GET[$k] ?? $def);
    return in_array($v, $ok, true) ? $v : $def;
};
$weeks = $pick('weeks', [4, 8, 12], 8);
$days  = $pick('days', [7, 14, 28], 14);
$want  = trim((string)($_GET['agent'] ?? ''));
$pack  = !$isAgent && ($want === 'all' || $want === '');

if ($isAgent) {
    $agents = array_values(array_filter([crarAgentRow($db, (int)$me['id'])]));
} elseif ($pack) {
    $agents = crmcAgents($db);
} else {
    $agents = array_values(array_filter([crarAgentRow($db, (int)$want)]));
    if (!$agents) {
        http_response_code(404);
        exit('That person is not a Customer Relations agent.');
    }
}

$reports = [];
foreach ($agents as $a) $reports[] = crarAgent($db, $a, $weeks, $days);
$overview = [];
if ($pack) foreach (crarOverview($db) as $o) $overview[$o['id']] = $o;

$S     = crmcSettings();
$C     = crmcClock($db);
$now   = $C['now'];
$since = presenceSince($db);
$crSince = crmcSince($db);
$co    = rdCompany();
$ref   = 'CRR-' . date('Ymd-Hi', strtotime($now)) . ($pack ? '-ALL' : '-' . (int)($agents[0]['id'] ?? 0));
$scope = $pack ? 'All Customer Relations agents' : (string)($agents[0]['name'] ?? '');
logActivity('export', 'crm_leads', 0, 'Customer Relations report ' . ($_GET['format'] ?? 'document') . ' for ' . $scope . ", $weeks weeks, $days days");

$types = ['call' => 'Call', 'whatsapp' => 'WhatsApp', 'email' => 'E-mail', 'visit' => 'Visit', 'test_drive' => 'Test drive', 'meeting' => 'Meeting', 'note' => 'Note'];
$label = static fn(?string $v): string => ucwords(str_replace('_', ' ', (string)$v));
$typeOf = static fn(?string $t): string => $types[(string)$t] ?? $label($t);
$weekEnd = static fn(string $monday): string => date('Y-m-d', strtotime($monday . ' +6 days'));

/* ── The spreadsheet ──────────────────────────────────────────────────────── */
if (($_GET['format'] ?? '') === 'csv') {
    $file = 'cr-report-' . ($pack ? 'all' : preg_replace('/[^a-z0-9]+/', '-', strtolower($scope))) . '-' . $C['today'];
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $file . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    // Text typed in by people never opens as a spreadsheet formula.
    $cell = static fn($v) => is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !preg_match('/^[+-]?[\d\s().-]+$/', $v) ? "'" . $v : $v;
    $put  = static function (array $row) use ($out, $cell) { fputcsv($out, array_map($cell, $row)); };
    $tm   = static fn(?string $v): string => $v ? date('H:i', strtotime($v)) : '';

    $put([$co['name'] . ' — Customer Relations Report']);
    $put(['Covers', $scope]); $put(['Reference', $ref]);
    $put(['Weeks of leads', $weeks]); $put(['Days of time on the system', $days]);
    $put(['Weekly lead target', $S['target']]);
    $put(['Generated', date('j M Y H:i', strtotime($now)) . ' by ' . ($me['name'] ?? '')]);
    if ($pack) {
        $put([]);
        $put(['Week of ' . date('j M Y', strtotime($C['monday'])), 'Leads entered', 'Target', 'On target', 'Leads updated', 'Activities', 'Overdue follow-ups',
              'Inactive leads', 'Follow-ups next 7 days', 'Active today (min)', 'Average active per working day, 2 weeks (min)', 'Last seen', 'On leave today']);
        foreach ($overview as $v) {
            $put([$v['name'], $v['entered'], $v['target'], $v['target'] === 0 ? '' : ($v['met'] ? 'Yes' : 'No'), $v['updated'], $v['activities'], $v['overdue'],
                  $v['inactive'], $v['upcoming'], $v['today'], $v['avg'] ?? '', $v['last_seen'] ?? '', $v['onLeave'] ? 'Yes' : 'No']);
        }
    }
    foreach ($reports as $R) {
        $put([]);
        $put([(string)$R['agent']['name']]);
        $put(['Summary', crarStory($R)]);
        $put([]);
        $put(['Week of', 'Leads entered', 'Target', 'On target', 'Leads updated', 'Activities', 'Active on the system (min)']);
        foreach ($R['weeks'] as $w) {
            $put([$w['start'], $w['entered'], $w['target'], $w['target'] === 0 ? '' : ($w['met'] ? 'Yes' : 'No'), $w['updated'], $w['activities'], $w['minutes']]);
        }
        $put([]);
        $put(['Date', 'Day', 'Active (min)', 'First seen', 'Last seen', 'Sessions', 'Pages opened', 'Leads entered', 'Activities', 'Leads updated', 'Why']);
        foreach (array_reverse($R['days']) as $d) {
            $put([$d['date'], date('l', strtotime($d['date'])), $d['minutes'], $tm($d['first']), $tm($d['last']), count($d['spans']), $d['pages'],
                  $d['entered'], $d['activities'], $d['updated'], implode('; ', array_column($d['notes'], 1))]);
        }
        $put([]);
        $put(['Overdue follow-up', 'Phone', 'Stage', 'Due', 'Days over', 'Last contact']);
        foreach ($R['overdue'] as $l) $put([$l['name'], $l['phone'] ?? '', $label($l['stage']), $l['follow_up_date'], (int)$l['days'], $l['last_contact'] ?? 'never']);
        $put([]);
        $put(['Upcoming follow-up', 'Due', 'Phone', 'Stage', 'Interested in']);
        foreach ($R['upcoming'] as $l) $put([$l['name'], $l['follow_up_date'], $l['phone'] ?? '', $label($l['stage']), $l['interested_in'] ?? '']);
        $put([]);
        $put(['Recent activity', 'Type', 'Lead', 'Summary', 'Outcome']);
        foreach ($R['recent'] as $x) $put([$x['created_at'], $typeOf($x['type']), $x['lead_name'] ?? '', $x['summary'] ?? '', $x['outcome'] ?? '']);
    }
    fclose($out);
    exit;
}

/* ── The document ─────────────────────────────────────────────────────────── */
$h  = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$dt = static fn(?string $v, string $f): string => $v ? date($f, strtotime($v)) : '—';

/** Where an agent stands: [chip tone, words]. */
$standing = static function (array $St): array {
    if ($St['onLeave']) return ['mute', 'On leave'];
    if ($St['behind'])  return ['bad', 'Needs attention'];
    return ['ok', 'On track'];
};

/** One agent's report, on pages of its own. */
$section = static function (array $R, int $n, int $of) use ($h, $dt, $label, $typeOf, $weekEnd, $standing, $co, $me, $ref, $now, $isAgent, $pack, $since, $crSince, $S): void {
    $a   = $R['agent'];
    $St  = $R['status'];
    $W   = $R['weeks'];
    $cur = $W ? $W[count($W) - 1] : ['updated' => 0, 'activities' => 0];
    $cap = $pack ? 12 : 20;
    $rec = $pack ? 10 : 15;
    $std = $standing($St);
    $today = $R['clock']['today'];
    $daysAsc = array_reverse($R['days']);
    $wMax  = max(1, ...array_map(static fn($w) => max($w['entered'], $w['target']), $W ?: [['entered' => 0, 'target' => 0]]));
    $todayN = count(array_filter($R['upcoming'], static fn($l) => (int)$l['days'] === 0));
    $roles = $isAgent ? ['Checked by (Sales Manager)', 'Approved by (General Manager)']
                      : ['Acknowledged by ' . $a['name'], 'Approved by (General Manager)'];
    $tracked = static fn(string $d): bool => $since !== '' && $d >= $since;
    $mins = static function (string $t): int { $ts = strtotime($t); return (int)date('G', $ts) * 60 + (int)date('i', $ts); };
    $tones = ['ok' => 'ok', 'bad' => 'bad', 'warn' => 'warn', 'info' => 'info', 'mute' => 'mute'];
    $sumMin = array_sum(array_column($R['days'], 'minutes'));
?>
<main class="sheet">
    <?php rdLetterhead($co); ?>

    <div class="title">
        <div>
            <h1>Customer Relations Report</h1>
            <p><?= $h($a['name']) ?><?= !empty($a['email']) ? ' · ' . $h($a['email']) : '' ?></p>
        </div>
        <span class="badge"><?= $pack ? 'Report ' . $n . ' of ' . $of : 'Individual' ?> · Confidential</span>
    </div>

    <div class="meta">
        <div><small>Reference</small><b><?= $h($ref) ?><?= $pack ? '/' . $n : '' ?></b></div>
        <div><small>Customer Relations</small><b><?= $h($a['name']) ?></b></div>
        <div><small>Standing</small><b><span class="chip <?= $std[0] ?>"><?= $h($std[1]) ?></span></b></div>
        <div><small>Weeks covered</small><b><?= $W ? $h($dt($W[0]['start'], 'j M') . ' – ' . $dt($weekEnd($W[count($W) - 1]['start']), 'j M Y')) : '—' ?></b></div>
        <div><small>Days covered</small><b><?= $h($dt($daysAsc[0]['date'] ?? null, 'j M') . ' – ' . $dt($today, 'j M Y')) ?></b></div>
        <div><small>Last seen on the system</small><b><?= $R['lastSeen'] ? $h($dt($R['lastSeen'], 'j M Y, H:i')) : 'Not yet' ?></b></div>
        <div><small>Generated</small><b><?= $h($dt($now, 'j M Y, H:i')) ?></b></div>
        <div><small>Prepared by</small><b><?= $h($me['name'] ?? '') ?></b></div>
        <div><small>Time recorded since</small><b><?= $since !== '' ? $h($dt($since, 'j M Y')) : 'Not yet' ?></b></div>
    </div>

    <h2>Summary</h2>
    <p class="story"><?= $h(crarStory($R)) ?></p>
    <div class="kpis" style="--n:5">
        <div class="kpi" style="--k:<?= $St['weekShort'] > 0 ? '#dc2626' : '#12a37f' ?>"><small>Leads entered this week</small>
            <b><?= (int)$St['weekAdded'] ?> <span class="of">/ <?= (int)$St['weekTarget'] ?></span></b>
            <em><?= $St['weekShort'] > 0 ? (int)$St['weekShort'] . ' short · ' . (int)$St['daysLeft'] . ' day' . ((int)$St['daysLeft'] === 1 ? '' : 's') . ' left' : 'On target' ?></em></div>
        <div class="kpi" style="--k:#3563d9"><small>Leads updated this week</small><b><?= (int)$cur['updated'] ?></b><em><?= (int)$cur['activities'] ?> activities logged</em></div>
        <div class="kpi" style="--k:#e0483e"><small>Overdue follow-ups</small><b><?= (int)$St['overdue'] ?></b><em><?= (int)$St['inactive'] ?> lead<?= (int)$St['inactive'] === 1 ? '' : 's' ?> with no contact <?= (int)$St['inactive_days'] ?>+ days</em></div>
        <div class="kpi" style="--k:#c8963e"><small>Upcoming follow-ups</small><b><?= count($R['upcoming']) ?></b><em>next 14 days<?= $todayN ? ' · ' . $todayN . ' today' : '' ?></em></div>
        <div class="kpi" style="--k:#7b1d30"><small>Active per working day</small><b><?= $R['avgMinutes'] !== null ? $h(crarMinutes((int)$R['avgMinutes'])) : '—' ?></b>
            <em><?= $R['lowDays'] ? (int)$R['lowDays'] . ' day' . ($R['lowDays'] === 1 ? '' : 's') . ' under an hour' : 'average, last ' . count($R['days']) . ' days' ?></em></div>
    </div>

    <h2>1 · Recent activity</h2>
    <?php if (!$R['recent']): ?><div class="empty">Nothing logged yet.</div><?php else: ?>
    <table>
        <thead><tr><th style="width:17%">When</th><th style="width:11%">Type</th><th style="width:22%">Lead</th><th>What was done</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($R['recent'], 0, $rec) as $x): ?>
            <tr>
                <td><?= $h($dt($x['created_at'], 'D j M, H:i')) ?></td>
                <td><?= $h($typeOf($x['type'])) ?></td>
                <td><?= $h($x['lead_name'] ?: 'No lead') ?><?php if (!empty($x['stage'])): ?><small><?= $h($label($x['stage'])) ?></small><?php endif; ?></td>
                <td><?= $h(mb_strimwidth((string)$x['summary'], 0, 160, '…')) ?><?php if (!empty($x['outcome'])): ?><small>Outcome: <?= $h(mb_strimwidth((string)$x['outcome'], 0, 120, '…')) ?></small><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if (count($R['recent']) > $rec): ?><p class="more">The latest <?= $rec ?> are shown.</p><?php endif; ?>
    <?php endif; ?>

    <h2>2 · Overdue follow-ups</h2>
    <?php if (!$R['overdue']): ?><div class="empty">Nothing overdue.</div><?php else: ?>
    <table>
        <thead><tr><th>Lead</th><th>Phone</th><th>Stage</th><th>Interested in</th><th>Was due</th><th class="r">Days over</th><th>Last contact</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($R['overdue'], 0, $cap) as $l): ?>
            <tr<?= (int)$l['days'] > 7 ? ' class="red"' : '' ?>>
                <td><b><?= $h($l['name']) ?></b></td>
                <td><?= $h($l['phone'] ?? '') ?></td>
                <td><?= $h($label($l['stage'])) ?></td>
                <td><?= $h(mb_strimwidth((string)($l['interested_in'] ?? ''), 0, 40, '…')) ?></td>
                <td><?= $h($dt($l['follow_up_date'], 'j M Y')) ?></td>
                <td class="r"><b class="neg"><?= (int)$l['days'] ?></b></td>
                <td><?= $l['last_contact'] ? $h($dt($l['last_contact'], 'j M Y')) : '<span class="neg">Never</span>' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if ((int)$St['overdue'] > $cap): ?><p class="more">The <?= $cap ?> longest overdue are shown, of <?= (int)$St['overdue'] ?>. Rows in red are more than a week over.</p>
    <?php else: ?><p class="more">Rows in red are more than a week over.</p><?php endif; ?>
    <?php endif; ?>

    <h2>3 · Upcoming follow-ups</h2>
    <?php if (!$R['upcoming']): ?><div class="empty">Nothing scheduled for the next 14 days.</div><?php else: ?>
    <table>
        <thead><tr><th style="width:16%">Due</th><th>Lead</th><th>Phone</th><th>Stage</th><th>Interested in</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($R['upcoming'], 0, $cap) as $l): $dd = (int)$l['days']; ?>
            <tr>
                <td><b><?= $dd === 0 ? 'Today' : ($dd === 1 ? 'Tomorrow' : $h($dt($l['follow_up_date'], 'D j M'))) ?></b></td>
                <td><?= $h($l['name']) ?></td>
                <td><?= $h($l['phone'] ?? '') ?></td>
                <td><?= $h($label($l['stage'])) ?></td>
                <td><?= $h(mb_strimwidth((string)($l['interested_in'] ?? ''), 0, 48, '…')) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if (count($R['upcoming']) > $cap): ?><p class="more">The next <?= $cap ?> are shown, of <?= count($R['upcoming']) ?>.</p><?php endif; ?>
    <?php endif; ?>

    <h2>4 &amp; 5 · Leads entered and leads updated, per week</h2>
    <table class="wk">
        <thead><tr>
            <th>Week of</th><th class="r">Leads entered</th><th class="r">Target</th><th style="width:22%">Against the target</th><th class="c">Standing</th>
            <th class="r">Leads updated</th><th class="r">Activities</th><th class="r">Active on the system</th>
        </tr></thead>
        <tbody>
        <?php foreach ($W as $w):
            $red = !$w['current'] && $w['target'] > 0 && !$w['met'];
            $wTracked = $tracked($weekEnd($w['start'])); ?>
            <tr<?= $red ? ' class="red"' : '' ?>>
                <td><b><?= $h($dt($w['start'], 'j M Y')) ?></b><?php if ($w['current']): ?><small>this week, so far</small><?php endif; ?></td>
                <td class="r"><b><?= (int)$w['entered'] ?></b></td>
                <td class="r"><?= $w['target'] ? (int)$w['target'] : '—' ?></td>
                <td><div class="wbar"><i class="<?= $w['met'] ? '' : 'no' ?>" style="width:<?= round($w['entered'] / $wMax * 100, 1) ?>%"></i><?php if ($w['target']): ?><u style="left:<?= round($w['target'] / $wMax * 100, 1) ?>%"></u><?php endif; ?></div></td>
                <td class="c"><?php if ($w['target'] === 0): ?><span class="chip mute">No target</span>
                    <?php elseif ($w['met']): ?><span class="chip ok">Met</span>
                    <?php elseif ($w['current']): ?><span class="chip warn"><?= (int)($w['target'] - $w['entered']) ?> to go</span>
                    <?php else: ?><span class="chip bad"><?= (int)($w['target'] - $w['entered']) ?> short</span><?php endif; ?></td>
                <td class="r"><?= (int)$w['updated'] ?></td>
                <td class="r"><?= (int)$w['activities'] ?></td>
                <td class="r"><?= $wTracked ? $h(crarMinutes((int)$w['minutes'])) : '<small>not recorded</small>' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr>
            <td><?= count($W) ?> weeks</td>
            <td class="r"><?= array_sum(array_column($W, 'entered')) ?></td>
            <td class="r"><?= array_sum(array_column($W, 'target')) ?></td>
            <td colspan="2"><?= count(array_filter($W, static fn($w) => !$w['current'] && $w['target'] > 0 && $w['met'])) ?> of <?= count(array_filter($W, static fn($w) => !$w['current'] && $w['target'] > 0)) ?> past weeks met</td>
            <td class="r"><?= array_sum(array_column($W, 'updated')) ?></td>
            <td class="r"><?= array_sum(array_column($W, 'activities')) ?></td>
            <td class="r"><?= $h(crarMinutes(array_sum(array_column($W, 'minutes')))) ?></td>
        </tr></tfoot>
    </table>
    <p class="more">Bars: leads entered, green when the target (the gold mark) was met. Leads updated counts different leads, so a lead worked on twice in a week counts once.</p>

    <h2>6 · Time active on the system, per day</h2>
    <table class="days">
        <thead><tr>
            <th style="width:11%">Day</th><th class="r" style="width:8%">Active</th><th style="width:10%">First – last</th><th class="c" style="width:5%">Sessions</th>
            <th style="width:20%">On the system <span class="tk">7:00 · 12:00 · 20:00</span></th>
            <th class="r" style="width:5%">Leads in</th><th class="r" style="width:6%">Activities</th><th class="r" style="width:6%">Updated</th><th>Why</th>
        </tr></thead>
        <tbody>
        <?php foreach ($daysAsc as $d):
            $off  = crarDayOff($d, $R);
            $low  = crarDayLow($d, $R);
            $flag = array_values(array_filter($d['notes'], static fn($x) => in_array($x[0], ['bad', 'warn'], true)));
            $cls  = trim(($off ? 'off' : '') . ($low ? ' red' : '') . ((int)date('N', strtotime($d['date'])) === 1 ? ' mon' : '')); ?>
            <tr<?= $cls !== '' ? ' class="' . $cls . '"' : '' ?>>
                <td><b><?= $h($dt($d['date'], 'D j M')) ?></b><?php if ($d['date'] === $today): ?><small>today</small><?php endif; ?></td>
                <td class="r"><b><?= $tracked($d['date']) ? $h(crarMinutes((int)$d['minutes'])) : '—' ?></b></td>
                <td><?= $d['first'] ? $h($dt($d['first'], 'H:i') . ' – ' . $dt($d['last'], 'H:i')) : '—' ?></td>
                <td class="c"><?= $d['spans'] ? count($d['spans']) : '—' ?></td>
                <td>
                    <?php if (!$tracked($d['date'])): ?><small>not recorded</small>
                    <?php else: ?>
                    <div class="trk"><u style="left:<?= round(300 / 780 * 100, 2) ?>%"></u><?php
                        foreach ($d['spans'] as $s):
                            $s0 = max(0, min(780, $mins((string)$s['start_at']) - 420));
                            $e0 = max(0, min(780, $mins((string)$s['end_at']) - 420 + 1));
                            if ($e0 <= $s0) continue; ?><i style="left:<?= round($s0 / 780 * 100, 2) ?>%;width:<?= round(($e0 - $s0) / 780 * 100, 2) ?>%"></i><?php
                        endforeach; ?></div>
                    <?php endif; ?>
                </td>
                <td class="r"><?= (int)$d['entered'] ?: '·' ?></td>
                <td class="r"><?= (int)$d['activities'] ?: '·' ?></td>
                <td class="r"><?= (int)$d['updated'] ?: '·' ?></td>
                <td class="why">
                    <?php foreach ($d['notes'] as $x): ?><span class="chip <?= $tones[$x[0]] ?? 'mute' ?>"><?= $h($x[1]) ?></span> <?php endforeach; ?>
                    <?php if ($flag && $d['spans']): ?>
                    <small>Sessions: <?= $h(implode(', ', array_map(static fn($s) => date('H:i', strtotime($s['start_at'])) . '–' . date('H:i', strtotime($s['end_at'])) . ' (' . (int)$s['beats'] . ' min)', array_slice($d['spans'], 0, 4)))) ?><?= count($d['spans']) > 4 ? ' and ' . (count($d['spans']) - 4) . ' more' : '' ?></small>
                    <?php endif; ?>
                    <?php if ($flag && $d['acts']): ?>
                    <small>Logged: <?= $h(implode('; ', array_map(static fn($x) => $typeOf($x['type']) . ($x['lead_name'] ? ', ' . $x['lead_name'] : '') . ' at ' . date('H:i', strtotime($x['created_at'])), array_slice($d['acts'], 0, 3)))) ?><?= count($d['acts']) > 3 ? ' and ' . (count($d['acts']) - 3) . ' more' : '' ?></small>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr>
            <td><?= count($R['days']) ?> days</td>
            <td class="r"><?= $h(crarMinutes($sumMin)) ?></td>
            <td colspan="3"><?= $R['avgMinutes'] !== null ? 'Average working day: ' . $h(crarMinutes((int)$R['avgMinutes'])) : '' ?></td>
            <td class="r"><?= array_sum(array_column($R['days'], 'entered')) ?></td>
            <td class="r"><?= array_sum(array_column($R['days'], 'activities')) ?></td>
            <td class="r"></td>
            <td><?= $R['lowDays'] ? (int)$R['lowDays'] . ' working day' . ($R['lowDays'] === 1 ? '' : 's') . ' under an hour' : '' ?></td>
        </tr></tfoot>
    </table>

    <div class="notes">
        <p><b>Leads entered</b>: leads <?= $h($a['name']) ?> typed into the system<?= $crSince !== '' ? ' (before ' . $h($dt($crSince, 'j M Y')) . ', when this began to be recorded, the leads assigned to them)' : '' ?>.
            The target is <?= (int)$S['target'] ?> a week over six working days, Monday to Saturday, less approved leave and any days before they joined.</p>
        <p><b>Leads updated</b>: different leads they logged contact on or saved a change to. <b>Activities</b>: calls, messages, visits, test drives, meetings and notes they logged.</p>
        <p><b>Time active</b>: minutes the system was open in front of them and in use, counted once a minute. Idle time (no typing, clicking or scrolling for two minutes) and tabs in the background are not counted, so a full working day is rarely the whole day.
            A session is unbroken use; a gap of more than three minutes starts a new one. Red days are finished working days with under an hour on the system.</p>
    </div>

    <?php rdSignoff((string)($me['name'] ?? ''), $roles); ?>
    <div class="foot"><span><?= $h($co['name']) ?> · Customer Relations Report · <?= $h($ref) ?><?= $pack ? '/' . $n : '' ?></span><span>Generated <?= $h($dt($now, 'j M Y, H:i')) ?></span></div>
</main>
<?php
};

$back = BASE_URL . '/modules/crm/agent_reports.php';
if (!$pack && !$isAgent) $back .= '?' . http_build_query(['agent' => (int)$agents[0]['id'], 'weeks' => $weeks, 'days' => $days]);
elseif ($isAgent) $back .= '?' . http_build_query(['weeks' => $weeks, 'days' => $days]);
$csvUrl = 'agent_report_print.php?' . http_build_query(['agent' => $pack ? 'all' : (int)($agents[0]['id'] ?? 0), 'weeks' => $weeks, 'days' => $days, 'format' => 'csv']);

// The team at a glance, for the cover of the pack.
$team = array_values($overview);
$T = [
    'entered'  => array_sum(array_column($team, 'entered')),
    'target'   => array_sum(array_column($team, 'target')),
    'updated'  => array_sum(array_column($team, 'updated')),
    'acts'     => array_sum(array_column($team, 'activities')),
    'overdue'  => array_sum(array_column($team, 'overdue')),
    'inactive' => array_sum(array_column($team, 'inactive')),
];
$avgs   = array_values(array_filter(array_column($team, 'avg'), static fn($v) => $v !== null));
$T['avg'] = $avgs ? (int)round(array_sum($avgs) / count($avgs)) : null;
$reached = array_values(array_filter($team, static fn($v) => $v['target'] > 0 && $v['met']));
$behind  = array_values(array_filter($team, static fn($v) => !$v['onLeave'] && $v['target'] > 0 && !$v['met']));
$byId = [];
foreach ($reports as $R) $byId[(int)$R['agent']['id']] = $R;
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $h($co['name']) ?> — Customer Relations Report — <?= $h($scope) ?></title>
<link href="<?= BASE_URL ?>/assets/vendor/inter/inter.css?v=1" rel="stylesheet">
<link href="<?= BASE_URL ?>/assets/vendor/fontawesome/css/all.min.css?v=6.5.0" rel="stylesheet">
<?= rdStyles($co['name'] . ' · Customer Relations Report · ' . $ref) ?>
<style>
.sheet + .sheet { margin-top: 22px; }
.kpi b .of { font-size: 9pt; font-weight: 600; color: var(--ink-3); }
.more { margin: 4px 0 0; font-size: 7.4pt; color: var(--ink-3); }
.chip.warn { background: #fff1d6; color: #925400; } .chip.info { background: #e6eefc; color: #2a55b8; }
.wbar { position: relative; height: 8px; margin-top: 4px; border-radius: 4px; background: #f1ecee; }
.wbar i { position: absolute; left: 0; top: 0; bottom: 0; border-radius: 4px; background: #12a37f; }
.wbar i.no { background: #dc2626; }
.wbar u { position: absolute; top: -3px; bottom: -3px; border-left: 2px solid #c8963e; }
.days th, .days td { font-size: 7.3pt; padding: 4.5px 5px; }
.days th .tk { display: block; font-size: 5.8pt; letter-spacing: .02em; font-weight: 600; opacity: .8; }
.days tr.off td { color: var(--ink-3); }
.days tr.mon td { border-top: 1.5px solid #d9c5cc; }
.days .why .chip { margin: 0 2px 2px 0; font-size: 6.6pt; }
.days .why small { font-size: 6.6pt; margin-top: 1px; }
.trk { position: relative; height: 9px; margin-top: 3px; border-radius: 3px; background: #f1ecee; overflow: hidden; }
.trk i { position: absolute; top: 0; bottom: 0; min-width: 1.5px; background: linear-gradient(90deg, var(--wine), var(--wine-2)); border-radius: 2px; }
.trk u { position: absolute; top: 0; bottom: 0; border-left: 1px dashed #c4b0b8; }
.glance th, .glance td { font-size: 7.4pt; padding: 5px 5px; }
.redlist { margin: 8px 0 0; padding: 8px 11px; border-radius: 6px; background: #fdeceb; border: 1px solid #f5c2bd; font-size: 8.4pt; color: #7f1d1d; }
.redlist b { color: #b8281f; }
.toc { margin: 0; padding: 0; list-style: none; counter-reset: toc; columns: 2; column-gap: 16px; }
.toc li { counter-increment: toc; display: flex; gap: 8px; align-items: baseline; padding: 5px 0; border-bottom: 1px dotted var(--line); font-size: 9pt; break-inside: avoid; }
.toc li::before { content: counter(toc); min-width: 18px; font-weight: 800; color: var(--wine); }
.toc li b { flex: 1; }
@media print {
    .sheet + .sheet { margin-top: 0; break-before: page; page-break-before: always; }
}
</style>
</head>
<body>

<?php rdToolbar($back, $pack || !$isAgent ? 'Back to the reports' : 'Back to my report', 'Customer Relations Report',
                $scope . ' · ' . $weeks . ' weeks · ' . $days . ' days', $csvUrl); ?>

<?php if ($pack): ?>
<main class="sheet">
    <?php rdLetterhead($co); ?>

    <div class="title">
        <div>
            <h1>Customer Relations Reports</h1>
            <p>An individual report for each of the <?= count($reports) ?> Customer Relations agent<?= count($reports) === 1 ? '' : 's' ?> · week of <?= $h($dt($C['monday'], 'j M Y')) ?></p>
        </div>
        <span class="badge">Management · Confidential</span>
    </div>

    <div class="meta">
        <div><small>Reference</small><b><?= $h($ref) ?></b></div>
        <div><small>Week of</small><b><?= $h($dt($C['monday'], 'j M Y')) ?></b></div>
        <div><small>Agents</small><b><?= count($reports) ?></b></div>
        <div><small>Weeks of leads</small><b>Last <?= $weeks ?> weeks</b></div>
        <div><small>Days of time on the system</small><b>Last <?= $days ?> days</b></div>
        <div><small>Weekly lead target</small><b><?= (int)$S['target'] ?> per agent</b></div>
        <div><small>Generated</small><b><?= $h($dt($now, 'j M Y, H:i')) ?></b></div>
        <div><small>Prepared by</small><b><?= $h($me['name'] ?? '') ?></b></div>
        <div><small>Time recorded since</small><b><?= $since !== '' ? $h($dt($since, 'j M Y')) : 'Not yet' ?></b></div>
    </div>

    <?php if (!$reports): ?>
    <div class="empty">There are no active Customer Relations agents.</div>
    <?php else: ?>
    <h2>Summary</h2>
    <p class="story">
        <?= count($team) ?> agent<?= count($team) === 1 ? '' : 's' ?> this week. <?= count($reached) ?> <?= count($reached) === 1 ? 'has' : 'have' ?> already reached the week's lead target<?= $behind ? '; ' . count($behind) . ' still short: ' . $h(implode(', ', array_map(static fn($v) => $v['name'] . ' (' . $v['entered'] . ' of ' . $v['target'] . ')', $behind))) : '' ?>.
        Between them they have entered <?= $T['entered'] ?> lead<?= $T['entered'] === 1 ? '' : 's' ?> against <?= $T['target'] ?> expected, updated <?= $T['updated'] ?> and logged <?= $T['acts'] ?> activit<?= $T['acts'] === 1 ? 'y' : 'ies' ?>.
        <?= $T['overdue'] ?> follow-up<?= $T['overdue'] === 1 ? ' is' : 's are' ?> overdue and <?= $T['inactive'] ?> open lead<?= $T['inactive'] === 1 ? ' has' : 's have' ?> had no contact for <?= (int)$S['inactive'] ?> days or more.
        <?= $T['avg'] !== null ? 'Over the last two weeks an agent was active on the system for ' . $h(crarMinutes((int)$T['avg'])) . ' on an average working day.' : '' ?>
    </p>
    <div class="kpis" style="--n:4">
        <div class="kpi" style="--k:<?= $T['entered'] < $T['target'] ? '#dc2626' : '#12a37f' ?>"><small>Leads entered this week</small><b><?= $T['entered'] ?> <span class="of">/ <?= $T['target'] ?></span></b><em><?= count($reached) ?> of <?= count($team) ?> agents on target</em></div>
        <div class="kpi" style="--k:#3563d9"><small>Leads updated this week</small><b><?= $T['updated'] ?></b><em><?= $T['acts'] ?> activities logged</em></div>
        <div class="kpi" style="--k:#e0483e"><small>Overdue follow-ups</small><b><?= $T['overdue'] ?></b><em><?= $T['inactive'] ?> inactive leads</em></div>
        <div class="kpi" style="--k:#7b1d30"><small>Active per working day</small><b><?= $T['avg'] !== null ? $h(crarMinutes((int)$T['avg'])) : '—' ?></b><em>average agent, last 2 weeks</em></div>
    </div>

    <h2>The team at a glance, this week</h2>
    <table class="glance">
        <thead><tr>
            <th>Agent</th><th class="r">Entered</th><th class="r">Target</th><th class="c">Standing</th><th class="r">Updated</th><th class="r">Activities</th>
            <th class="r">Overdue</th><th class="r">Inactive</th><th class="r">Due in 7 days</th><th class="r">Active today</th><th class="r">Avg a day</th><th>Last seen</th>
        </tr></thead>
        <tbody>
        <?php foreach ($team as $v):
            $vs = isset($byId[$v['id']]) ? $standing($byId[$v['id']]['status']) : ['mute', '']; ?>
            <tr<?= !$v['onLeave'] && $v['target'] > 0 && !$v['met'] ? ' class="red"' : '' ?>>
                <td><b><?= $h($v['name']) ?></b><?php if ($v['onLeave']): ?><small>on leave today</small><?php endif; ?></td>
                <td class="r"><b><?= (int)$v['entered'] ?></b></td>
                <td class="r"><?= $v['target'] ? (int)$v['target'] : '—' ?></td>
                <td class="c"><span class="chip <?= $vs[0] ?>"><?= $h($vs[1]) ?></span></td>
                <td class="r"><?= (int)$v['updated'] ?></td>
                <td class="r"><?= (int)$v['activities'] ?></td>
                <td class="r<?= $v['overdue'] ? ' neg' : '' ?>"><?= (int)$v['overdue'] ?></td>
                <td class="r<?= $v['inactive'] ? ' neg' : '' ?>"><?= (int)$v['inactive'] ?></td>
                <td class="r"><?= (int)$v['upcoming'] ?></td>
                <td class="r"><?= $h(crarMinutes((int)$v['today'])) ?></td>
                <td class="r"><?= $v['avg'] !== null ? $h(crarMinutes((int)$v['avg'])) : '—' ?></td>
                <td><?= $v['last_seen'] ? $h($dt($v['last_seen'], 'j M, H:i')) : 'Not yet' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr>
            <td>Team</td><td class="r"><?= $T['entered'] ?></td><td class="r"><?= $T['target'] ?></td><td></td>
            <td class="r"><?= $T['updated'] ?></td><td class="r"><?= $T['acts'] ?></td><td class="r"><?= $T['overdue'] ?></td><td class="r"><?= $T['inactive'] ?></td>
            <td class="r"><?= array_sum(array_column($team, 'upcoming')) ?></td><td class="r"><?= $h(crarMinutes(array_sum(array_column($team, 'today')))) ?></td>
            <td class="r"><?= $T['avg'] !== null ? $h(crarMinutes((int)$T['avg'])) : '—' ?></td><td></td>
        </tr></tfoot>
    </table>
    <?php if ($behind): ?>
    <p class="redlist"><b>Below the lead target this week so far:</b> <?= $h(implode(', ', array_map(static fn($v) => $v['name'] . ' ' . $v['entered'] . ' of ' . $v['target'], $behind))) ?>.</p>
    <?php endif; ?>

    <h2>In this pack</h2>
    <ol class="toc">
        <?php foreach ($reports as $R): $vs = $standing($R['status']); ?>
        <li><b><?= $h($R['agent']['name']) ?></b><span class="chip <?= $vs[0] ?>"><?= $h($vs[1]) ?></span></li>
        <?php endforeach; ?>
    </ol>
    <div class="notes">
        <p>Each agent's report follows on pages of its own, so it can be printed and handed to them on its own: their recent activity, overdue and upcoming follow-ups, leads entered and updated for each of the last <?= $weeks ?> weeks, and their time on the system for each of the last <?= $days ?> days with why each short day was short.</p>
        <p>"Needs attention" means fewer leads than the target over the last seven days, an overdue follow-up, or an open lead left without contact for <?= (int)$S['inactive'] ?> days or more.</p>
    </div>
    <?php endif; ?>
    <div class="foot"><span><?= $h($co['name']) ?> · Customer Relations Reports · <?= $h($ref) ?></span><span>Generated <?= $h($dt($now, 'j M Y, H:i')) ?></span></div>
</main>
<?php endif; ?>

<?php foreach ($reports as $i => $R) $section($R, $i + 1, count($reports)); ?>

</body>
</html>
