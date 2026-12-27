<?php
/**
 * The CRM report: the leads, the Customer Relations team and their activity
 * for a period, as a formal document on the company letterhead.
 *
 * Opened from the CRM analytics page's Report button with the same period and
 * person. A4, to save as PDF or print (includes/report_doc.php): the summary in
 * plain words and the headline figures against the period before; the pipeline
 * and what became of the period's new leads; each person's performance, those
 * below the lead target in red; where the leads came from, what was done and
 * when, follow-up discipline, losses and test drives; twelve months of trend;
 * sign-off. ?format=csv gives the same figures as a spreadsheet.
 *
 * A Customer Relations agent gets the report for themselves only.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/report_doc.php';
require_once __DIR__ . '/_analytics.php';
requireLogin();
if (!canAccess('crm')) {
    http_response_code(403);
    exit('Sales & CRM is not open to your account.');
}

$db = getDB();
$f  = crmaFilters($db, $_GET);
$R  = crmaReport($db, $f);
$K  = $R['kpi']; $P = $R['prev']; $C = $R['cohort']; $SP = $R['speed']; $D = $R['discipline'];
$stages = crmaStages(); $sources = crmaSources(); $types = crmaActivityTypes();

$opts       = isset($_GET['opts']);
$withTeam   = $opts ? !empty($_GET['team']) : true;
$withDetail = $opts ? !empty($_GET['detail']) : true;
$withSign   = $opts ? !empty($_GET['sign']) : true;

$me = authUser();
try { $now = (string)$db->query("SELECT NOW()")->fetchColumn(); } catch (\Throwable $e) { $now = date('Y-m-d H:i:s'); }
$ref = 'CRM-' . date('Ymd-Hi', strtotime($now));
$co  = rdCompany();

$who = '';
if ($f['agent'] > 0) {
    try {
        $st = $db->prepare("SELECT name FROM users WHERE id = ?");
        $st->execute([$f['agent']]);
        $who = (string)$st->fetchColumn();
    } catch (\Throwable $e) {}
}
$scope = $who !== '' ? $who : 'Everybody';
logActivity('export', 'crm_leads', 0, 'CRM report ' . ($_GET['format'] ?? '') . ' for ' . $f['label'] . ', ' . $scope);

/* ── The spreadsheet ──────────────────────────────────────────────────────── */
if (($_GET['format'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="crm-report-' . $f['from'] . '-to-' . $f['to'] . '.csv"');
    header('Cache-Control: no-store');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    $put = static function (array $row) use ($o) { fputcsv($o, $row); };
    $put([$co['name'] . ' — CRM & Customer Relations Report']);
    $put(['Period', $f['label']]); $put(['Scope', $scope]); $put(['Reference', $ref]);
    $put(['Generated', date('j M Y H:i', strtotime($now)) . ' by ' . ($me['name'] ?? '')]);
    $put([]);
    $put(['Summary', 'This period', 'Previous period']);
    $put(['Leads added', $K['added'], $P['added']]);
    $put(['Activities logged', $K['activities'], $P['activities']]);
    $put(['Leads contacted', $K['contacted'], $P['contacted']]);
    $put(['Delivered', $K['delivered'], $P['delivered']]);
    $put(['Lost', $K['lost'], $P['lost']]);
    $put(['Win rate %', $K['winRate'] !== null ? round($K['winRate'], 1) : '', $P['winRate'] !== null ? round($P['winRate'], 1) : '']);
    $put(['Speed to lead (median, hours)', $SP['median'] !== null ? round($SP['median'] / 60, 1) : '']);
    $put(['New leads contacted within a day %', $SP['withinPct'] !== null ? round($SP['withinPct'], 1) : '']);
    $put(['New leads converted %', $C['conv'] !== null ? round($C['conv'], 1) : '']);
    $put([]);
    $put(['Team', 'Role', 'Leads entered', 'Target', 'On target', 'Leads assigned', 'Won % of assigned', 'Activities', 'Calls', 'WhatsApp',
          'Visits', 'Test drives', 'Notes', 'Leads contacted', 'Speed to lead (hours)', 'Delivered', 'Lost', 'Overdue now', 'Inactive now', 'Last activity', 'Warnings']);
    foreach ($R['team'] as $t) {
        $put([$t['name'], $t['isCr'] ? 'Customer Relations' : ucwords(str_replace('_', ' ', $t['role'])), $t['entered'],
              $t['target'] ?? '', $t['met'] === null ? '' : ($t['met'] ? 'Yes' : 'No'), $t['assigned'],
              $t['conv'] !== null ? round($t['conv'], 1) : '', $t['activities'],
              $t['types']['call'] ?? 0, $t['types']['whatsapp'] ?? 0, $t['types']['visit'] ?? 0, $t['types']['test_drive'] ?? 0, $t['types']['note'] ?? 0,
              $t['contacted'], $t['speed'] !== null ? round($t['speed'] / 60, 1) : '', $t['delivered'], $t['lost'], $t['overdue'], $t['inactive'],
              $t['last_activity'] ?? '', $t['warnings']]);
    }
    $put([]);
    $put(['Source', 'Leads', 'Delivered', 'Lost', 'Open', 'Converted %']);
    foreach ($R['sources'] as $r) $put([crmaLabel($sources, $r['k']), $r['n'], $r['won'], $r['lost'], $r['open_n'], (int)$r['n'] ? round($r['won'] / $r['n'] * 100, 1) : 0]);
    $put([]);
    $put(['Activity', 'Count']);
    foreach ($R['actTypes'] as $r) $put([crmaLabel($types, $r['k']), $r['n']]);
    $put([]);
    $put(['Lost reason', 'Leads']);
    foreach ($R['lostWhy'] as $r) $put([$r['k'], $r['n']]);
    $put([]);
    $put(['Month', 'Leads added', 'Delivered', 'Lost', 'Activities']);
    foreach ($R['trend']['keys'] as $i => $k) $put([$k, $R['trend']['added'][$i], $R['trend']['delivered'][$i], $R['trend']['lost'][$i], $R['trend']['activities'][$i]]);
    fclose($o);
    exit;
}

/* ── The document ─────────────────────────────────────────────────────────── */
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$dl = static function (float $a, float $b): string {
    $d = crmaDelta($a, $b);
    if (!$d) return '';
    return '<span class="dl ' . $d[1] . '">' . ($d[1] === 'up' ? '▲' : ($d[1] === 'down' ? '▼' : '•')) . ' ' . htmlspecialchars($d[0]) . '</span>';
};
$pipeTotal = array_sum(array_map(static fn($r) => (int)$r['n'], $R['pipeline']));
$pipeMax   = max(1, (int)max(array_map(static fn($r) => (int)$r['n'], $R['pipeline'] ?: [['n' => 0]])));
$actTotal  = array_sum(array_map(static fn($r) => (int)$r['n'], $R['actTypes']));
$wdMax     = max(1, (int)max($R['byWeekday'] ?: [0]));
$days      = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
$csvUrl    = 'analytics_report.php?' . crmaQuery($f, ['format' => 'csv']);
$red       = array_values(array_filter($R['team'], static fn($t) => $t['met'] === false));
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $h($co['name']) ?> — CRM Report — <?= $h($f['label']) ?></title>
<link href="<?= BASE_URL ?>/assets/vendor/inter/inter.css?v=1" rel="stylesheet">
<link href="<?= BASE_URL ?>/assets/vendor/fontawesome/css/all.min.css?v=6.5.0" rel="stylesheet">
<?= rdStyles($co['name'] . ' · CRM & Customer Relations Report · ' . $ref) ?>
<style>
.team td, .team th { font-size: 7.6pt; padding: 5px 5px; }
.team td small { font-size: 6.8pt; }
.redlist { margin: 8px 0 0; padding: 8px 11px; border-radius: 6px; background: #fdeceb; border: 1px solid #f5c2bd; font-size: 8.4pt; color: #7f1d1d; }
.redlist b { color: #b8281f; }
</style>
</head>
<body>

<?php rdToolbar(BASE_URL . '/modules/crm/reports.php?' . crmaQuery($f), 'Back to analytics', 'CRM Report', $f['label'] . ' · ' . $scope, $csvUrl); ?>

<main class="sheet">
    <?php rdLetterhead($co); ?>

    <div class="title">
        <div>
            <h1>CRM &amp; Customer Relations Report</h1>
            <p><?= $h($f['label']) ?><?= $who !== '' ? ' · ' . $h($who) : '' ?></p>
        </div>
        <span class="badge">Management · Confidential</span>
    </div>

    <div class="meta">
        <div><small>Reference</small><b><?= $h($ref) ?></b></div>
        <div><small>Period</small><b><?= $h($f['label']) ?></b></div>
        <div><small>Compared with</small><b><?= $h($f['prevLabel']) ?></b></div>
        <div><small>Generated</small><b><?= $h(date('j M Y, H:i', strtotime($now))) ?></b></div>
        <div><small>Prepared by</small><b><?= $h($me['name'] ?? '') ?></b></div>
        <div><small>Covers</small><b><?= $h($scope) ?></b></div>
    </div>

    <h2>Summary</h2>
    <p class="story"><?= $h(crmaStory($R, $f, $who)) ?></p>
    <div class="kpis">
        <div class="kpi"><small>Leads added</small><b><?= number_format($K['added']) ?></b><em><?= $dl($K['added'], $P['added']) ?> vs <?= number_format($P['added']) ?></em></div>
        <div class="kpi" style="--k:#2f55c2"><small>Activities</small><b><?= number_format($K['activities']) ?></b><em><?= $dl($K['activities'], $P['activities']) ?> on <?= number_format($K['contacted']) ?> leads</em></div>
        <div class="kpi" style="--k:#c8963e"><small>Speed to lead</small><b><?= $h(crmaDuration($SP['median'])) ?></b><em><?= $SP['withinPct'] !== null ? number_format($SP['withinPct']) . '% within a day' : 'No new leads' ?></em></div>
        <div class="kpi" style="--k:#12a37f"><small>Delivered</small><b><?= number_format($K['delivered']) ?></b><em><?= $K['winRate'] !== null ? number_format($K['winRate']) . '% win rate' : '&nbsp;' ?> <?= $dl($K['delivered'], $P['delivered']) ?></em></div>
        <div class="kpi" style="--k:#e0483e"><small>New leads converted</small><b><?= $C['conv'] !== null ? number_format($C['conv'], 1) . '%' : '—' ?></b><em><?= (int)$C['won'] ?> of <?= (int)$C['n'] ?> so far</em></div>
    </div>

    <h2>Pipeline and outcomes</h2>
    <div class="two">
        <div>
            <h3>Open leads by stage, now</h3>
            <?php if (!$R['pipeline']): ?><div class="empty">No open leads.</div><?php else: ?>
            <div class="bars">
                <?php foreach ($R['pipeline'] as $r): ?>
                <div><span><?= $h($stages[$r['k']][0] ?? crmaLabel([], $r['k'])) ?></span><i style="width:<?= round((int)$r['n'] / $pipeMax * 100) ?>%"></i><span><?= (int)$r['n'] ?></span></div>
                <?php endforeach; ?>
            </div>
            <p style="font-size:8pt;color:#5e4a52;margin:6px 0 0"><?= number_format($pipeTotal) ?> open leads in all.</p>
            <?php endif; ?>
        </div>
        <div>
            <h3>What became of the <?= number_format($C['n']) ?> leads added</h3>
            <table>
                <tbody>
                    <tr><td>Delivered</td><td class="r"><b><?= (int)$C['won'] ?></b></td></tr>
                    <tr><td>Reserved or on import order</td><td class="r"><?= (int)$C['reserved'] ?></td></tr>
                    <tr><td>Lost</td><td class="r"><?= (int)$C['lost'] ?></td></tr>
                    <tr><td>Still open</td><td class="r"><?= (int)$C['open'] ?></td></tr>
                    <tr><td>Never contacted yet</td><td class="r"><?= (int)$SP['never'] ? '<span class="neg">' . (int)$SP['never'] . '</span>' : '0' ?></td></tr>
                    <tr><td>Closed in the period (any age)</td><td class="r"><?= (int)$K['delivered'] ?> delivered, <?= (int)$K['lost'] ?> lost</td></tr>
                    <tr><td>Average days from lead to delivery</td><td class="r"><?= $K['daysToClose'] !== null ? number_format($K['daysToClose'], 1) : '—' ?></td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($withTeam): ?>
    <h2>Team performance</h2>
    <?php if (!$R['team']): ?>
    <div class="empty">Nobody has leads or activity in this period.</div>
    <?php else: ?>
    <table class="team">
        <thead>
            <tr>
                <th>Person</th><th class="r">Entered</th><th class="r">Assigned</th><th>Activities</th><th class="r">Contacted</th>
                <th class="r">Speed</th><th class="r">Delivered</th><th class="r">Lost</th><th class="r">Overdue</th><th class="r">Inactive</th><th>Last active</th><th class="r">Warn.</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($R['team'] as $t): ?>
            <tr class="<?= $t['met'] === false ? 'red' : '' ?>">
                <td><b><?= $h($t['name']) ?></b><small><?= $t['isCr'] ? 'Customer Relations' : $h(ucwords(str_replace('_', ' ', $t['role']))) ?></small></td>
                <td class="r"><b class="<?= $t['met'] === false ? 'neg' : ($t['met'] ? 'pos' : '') ?>"><?= (int)$t['entered'] ?></b><?= $t['target'] !== null ? '<small>of ' . (int)$t['target'] . '</small>' : '' ?></td>
                <td class="r"><?= (int)$t['assigned'] ?><?= $t['conv'] !== null ? '<small>' . number_format($t['conv']) . '% won</small>' : '' ?></td>
                <td><b><?= (int)$t['activities'] ?></b><small><?= (int)($t['types']['call'] ?? 0) ?> calls · <?= (int)($t['types']['whatsapp'] ?? 0) ?> WA · <?= (int)($t['types']['visit'] ?? 0) ?> visits · <?= (int)($t['types']['test_drive'] ?? 0) ?> TD</small></td>
                <td class="r"><?= (int)$t['contacted'] ?></td>
                <td class="r"><?= $t['speedN'] ? $h(crmaDuration($t['speed'])) : '—' ?></td>
                <td class="r"><?= (int)$t['delivered'] ?></td>
                <td class="r"><?= (int)$t['lost'] ?></td>
                <td class="r"><?= $t['overdue'] ? '<span class="neg">' . (int)$t['overdue'] . '</span>' : '0' ?></td>
                <td class="r"><?= $t['inactive'] ? '<span class="neg">' . (int)$t['inactive'] . '</span>' : '0' ?></td>
                <td><?= $t['last_activity'] ? $h(date('j M', strtotime($t['last_activity']))) : 'never' ?></td>
                <td class="r"><?= (int)$t['warnings'] ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if ($red): ?>
    <div class="redlist"><b>Below the lead target:</b>
        <?= $h(implode('; ', array_map(static fn($t) => $t['name'] . ' (' . $t['entered'] . ' of ' . $t['target'] . ')', $red))) ?>.</div>
    <?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($withDetail): ?>
    <h2>Sources and activity</h2>
    <div class="two">
        <div>
            <h3>Where the leads came from</h3>
            <table>
                <thead><tr><th>Source</th><th class="r">Leads</th><th class="r">Delivered</th><th class="r">Lost</th><th class="r">Conv.</th></tr></thead>
                <tbody>
                <?php foreach ($R['sources'] as $r): $n = (int)$r['n']; ?>
                <tr><td><?= $h(crmaLabel($sources, $r['k'])) ?></td><td class="r"><b><?= $n ?></b></td><td class="r"><?= (int)$r['won'] ?></td>
                    <td class="r"><?= (int)$r['lost'] ?></td><td class="r"><?= $n ? number_format((int)$r['won'] / $n * 100) : 0 ?>%</td></tr>
                <?php endforeach; ?>
                <?php if (!$R['sources']): ?><tr><td colspan="5" class="c" style="color:#9c8891">No new leads</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <div>
            <h3>What was done (<?= number_format($actTotal) ?> activities)</h3>
            <table>
                <thead><tr><th>Activity</th><th class="r">Count</th><th class="r">Share</th></tr></thead>
                <tbody>
                <?php foreach ($R['actTypes'] as $r): ?>
                <tr><td><?= $h(crmaLabel($types, $r['k'])) ?></td><td class="r"><b><?= (int)$r['n'] ?></b></td><td class="r"><?= $actTotal ? number_format((int)$r['n'] / $actTotal * 100) : 0 ?>%</td></tr>
                <?php endforeach; ?>
                <?php if (!$R['actTypes']): ?><tr><td colspan="3" class="c" style="color:#9c8891">Nothing logged</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="two" style="margin-top:12px">
        <div>
            <h3>Activity by day of the week</h3>
            <div class="bars">
                <?php foreach ($R['byWeekday'] as $i => $n): ?>
                <div><span><?= $h($days[$i]) ?></span><i style="width:<?= round($n / $wdMax * 100) ?>%"></i><span><?= (int)$n ?></span></div>
                <?php endforeach; ?>
            </div>
        </div>
        <div>
            <h3>Follow-up discipline, now</h3>
            <table>
                <tbody>
                    <tr><td>Open leads</td><td class="r"><b><?= number_format($D['open']) ?></b></td></tr>
                    <tr><td>With a follow-up date</td><td class="r"><?= $D['datedPct'] !== null ? number_format($D['datedPct']) . '%' : '—' ?></td></tr>
                    <tr><td>Follow-ups overdue</td><td class="r"><?= $D['overdue'] ? '<span class="neg">' . number_format($D['overdue']) . '</span>' : '0' ?></td></tr>
                    <tr><td>No contact for <?= (int)$R['settings']['inactive'] ?>+ days</td><td class="r"><?= $D['inactive'] ? '<span class="neg">' . number_format($D['inactive']) . '</span>' : '0' ?></td></tr>
                    <tr><td>Average days since last contact</td><td class="r"><?= $D['silent'] !== null ? number_format($D['silent'], 1) : '—' ?></td></tr>
                </tbody>
            </table>
        </div>
    </div>
    <div class="two" style="margin-top:12px">
        <div>
            <h3>Why leads were lost</h3>
            <table>
                <thead><tr><th>Reason</th><th class="r">Leads</th></tr></thead>
                <tbody>
                <?php foreach ($R['lostWhy'] as $r): ?><tr><td><?= $h($r['k']) ?></td><td class="r"><?= (int)$r['n'] ?></td></tr><?php endforeach; ?>
                <?php if (!$R['lostWhy']): ?><tr><td colspan="2" class="c" style="color:#9c8891">None lost</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <div>
            <h3>Test drives</h3>
            <?php $TD = $R['testDrives']; ?>
            <table>
                <tbody>
                    <tr><td>Booked</td><td class="r"><b><?= (int)$TD['n'] ?></b></td></tr>
                    <tr><td>Completed</td><td class="r"><?= (int)$TD['done'] ?></td></tr>
                    <tr><td>Cancelled or no-show</td><td class="r"><?= (int)$TD['missed'] ?></td></tr>
                    <tr><td>Reserved or bought after the drive</td><td class="r"><?= (int)$TD['converted'] ?><?= $TD['done'] ? ' (' . number_format($TD['converted'] / $TD['done'] * 100) . '%)' : '' ?></td></tr>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <h2>Twelve months</h2>
    <table>
        <thead><tr><th>Month</th><th class="r">Leads added</th><th class="r">Delivered</th><th class="r">Lost</th><th class="r">Activities</th></tr></thead>
        <tbody>
        <?php foreach ($R['trend']['keys'] as $i => $k): ?>
            <tr><td><?= $h(date('F Y', strtotime($k . '-01'))) ?></td><td class="r"><?= (int)$R['trend']['added'][$i] ?></td><td class="r"><?= (int)$R['trend']['delivered'][$i] ?></td>
                <td class="r"><?= (int)$R['trend']['lost'][$i] ?></td><td class="r"><?= (int)$R['trend']['activities'][$i] ?></td></tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td>Twelve months</td><td class="r"><?= array_sum($R['trend']['added']) ?></td><td class="r"><?= array_sum($R['trend']['delivered']) ?></td>
            <td class="r"><?= array_sum($R['trend']['lost']) ?></td><td class="r"><?= array_sum($R['trend']['activities']) ?></td></tr></tfoot>
    </table>

    <div class="notes">
        <p>Leads entered count for the person who typed them in; each Customer Relations agent is held to <?= (int)$R['settings']['target'] ?> a week, scaled for leave and for the length of the period.</p>
        <p>Speed to lead is the time from a lead being added to the first call, message, visit or note from a person (median). A lead is inactive when nothing has been logged on it for <?= (int)$R['settings']['inactive'] ?> days.</p>
        <p>A delivery counts on its delivery date; a loss counts on the day the lead was marked lost. Changes compare with <?= $h($f['prevLabel']) ?>.</p>
    </div>

    <?php if ($withSign) rdSignoff((string)($me['name'] ?? ''), ['Checked by (Sales Manager)', 'Approved by (General Manager)']); ?>

    <div class="foot">
        <span><?= $h($co['name']) ?> · CRM &amp; Customer Relations Report · <?= $h($ref) ?></span>
        <span>Confidential: for management use</span>
    </div>
</main>
</body>
</html>
