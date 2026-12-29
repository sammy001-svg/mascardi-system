<?php
/**
 * The HR dashboard: the HR portal's front door.
 *
 * Who works here and where, who is in today and who is away, what leave is
 * waiting for a decision, which contracts, probations and papers are coming
 * due, and where payroll stands. Every number is a count of real rows; a
 * panel with nothing to show says so. Every action hands off to the page that
 * owns it.
 *
 * The HR manager lives here (index.php sends them). Opening it steps an
 * administrator into the HR portal, menu and all, until "Back to the main
 * system". Anyone else with HR access (the general manager) gets the same
 * panels in their own frame. Figures come from _dash_data.php.
 */
require_once __DIR__ . '/../../includes/functions.php';
// All the portals' rules, so "which interface is this?" is answered the same
// way here, before the header, as it is in the header.
require_once __DIR__ . '/../workshop/_shell.php';
require_once __DIR__ . '/../finance/_shell.php';
require_once __DIR__ . '/../crm/_shell.php';
require_once __DIR__ . '/../inventory/_shell.php';
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_shell.php';
requireLogin();

if (!canAccess('hr')) {
    hrpLeaveWorkspace();
    setFlash('error', 'HR is not open to your account.');
    redirect(BASE_URL . '/index.php');
}

$db = getDB();
hrMigrate($db);

hrpEnterWorkspace();                 // the administration tier only; the HR manager is already home
$hrpLookOutsidePortal = true;        // anyone else who opens it gets the same panels in their own frame

require_once __DIR__ . '/_dash_data.php';
$D        = hrpDashData($db);
$b        = BASE_URL;
$me       = authUser();
$inPortal = hrpChromeActive();
$C        = $D['cnt'];
$canPay   = canAccess('payroll');

/** A date from the database as text, or '' when there is none. */
$fd = function (?string $s, string $fmt = 'j M'): string {
    if (!$s) return '';
    try { return (new DateTimeImmutable($s))->format($fmt); } catch (\Throwable $e) { return ''; }
};
$monthName = function (int $y, int $m, string $fmt = 'F Y'): string {
    $d = DateTimeImmutable::createFromFormat('!Y-n', $y . '-' . $m);
    return $d ? $d->format($fmt) : '';
};
$empLink = fn(string $key) => $key !== '' ? $b . '/modules/hr/employee.php?staff=' . urlencode($key) : '';

/* ── What needs a person ─────────────────────────────────────────────────── */
$attn = [];
$add = function (int $n, string $ico, string $tone, string $one, string $many, string $url, bool $may = true) use (&$attn) {
    if ($n < 1 || !$may) return;
    $attn[] = [number_format($n), $ico, $tone, $n === 1 ? $one : $many, $url];
};
$say = function (string $ico, string $tone, string $text, string $url, bool $may = true) use (&$attn) {
    if ($may) $attn[] = ['', $ico, $tone, $text, $url];
};
$isSunday    = $D['today']->format('N') === '7';
$day         = (int)$D['today']->format('j');
$thisMonth   = $monthName($D['year'], $D['month']);

$add($C['contractEnded'], 'fa-file-circle-xmark', 'critical',
     'contract has ended and the employee is still active', 'contracts have ended and the employees are still active',
     '#hrpRenew');
$add($C['docsExpired'], 'fa-file-circle-exclamation', 'critical',
     'employee document has expired', 'employee documents have expired',
     $b . '/modules/hr/documents.php?expiry=expired');
$add($D['pendingUrgent'], 'fa-plane-circle-exclamation', 'serious',
     'leave request starts within 3 days and is still undecided', 'leave requests start within 3 days and are still undecided',
     $b . '/modules/hr/leave.php');
$add($C['probOver'], 'fa-user-clock', 'serious',
     'probation review is overdue', 'probation reviews are overdue', '#hrpRenew');
if (!$D['thisRun'] && $day >= 25) {
    $say('fa-money-bill-wave', 'serious', $thisMonth . ' payroll has not been run yet',
         $b . '/modules/payroll/' . (canWrite('payroll') ? 'create.php' : 'index.php'), $canPay);
}
if ($D['head'] > 0 && !$isSunday) {
    if ($D['marked'] === 0) {
        $say('fa-clipboard-user', 'warn', "Today's register has not been taken yet", $b . '/modules/hr/attendance.php');
    }
}
$add($D['pendingN'] - $D['pendingUrgent'], 'fa-plane-departure', 'warn',
     'leave request is waiting for a decision', 'leave requests are waiting for a decision',
     $b . '/modules/hr/leave.php');
$add($C['contractSoon'], 'fa-file-signature', 'warn',
     'contract ends within 30 days', 'contracts end within 30 days', '#hrpRenew');
$add($C['docsSoon'], 'fa-file-contract', 'warn',
     'document expires within 30 days', 'documents expire within 30 days',
     $b . '/modules/hr/documents.php?expiry=expiring');
$add($D['noRecord'], 'fa-id-card', 'warn',
     'person has no employment record yet', 'people have no employment record yet',
     $b . '/modules/hr/employees.php?missing=1');
$add($D['noSalary'], 'fa-wallet', 'warn',
     'person has no salary profile', 'people have no salary profile',
     $b . '/modules/payroll/staff.php', $canPay);
if ($D['marked'] > 0) {
    $add($D['notMarked'], 'fa-user-pen', 'info',
         'person has not been marked today', 'people have not been marked today',
         $b . '/modules/hr/attendance.php');
}
$add($C['probSoon'], 'fa-hourglass-half', 'info',
     'probation review falls due within 30 days', 'probation reviews fall due within 30 days', '#hrpRenew');
$add($D['drafts'], 'fa-file-invoice-dollar', 'info',
     'payroll run is still a draft', 'payroll runs are still drafts',
     $b . '/modules/payroll/index.php', $canPay);
$add($D['zkPending'], 'fa-fingerprint', 'info',
     'biometric device is waiting for approval', 'biometric devices are waiting for approval',
     $b . '/modules/hr/biometric.php');
$add($D['zkUnlinked'], 'fa-link-slash', 'info',
     'fingerprint number is not linked to an employee', 'fingerprint numbers are not linked to an employee',
     $b . '/modules/hr/biometric.php');

/* ── The four figures ────────────────────────────────────────────────────── */
$stats = [
    ['value' => number_format($D['head']), 'label' => 'People on the payroll', 'icon' => 'fa-users', 'tone' => 't1',
     'href' => $b . '/modules/hr/employees.php',
     'chip' => $D['joined90'] > 0 ? ['+' . $D['joined90'] . ' in 90 days', 'up', 'Joined in the last 90 days'] : null],
    ['value' => $D['rate'] !== null ? $D['rate'] . '%' : '—', 'label' => 'In today, of those expected', 'icon' => 'fa-user-check', 'tone' => 't3',
     'href' => $b . '/modules/hr/attendance.php',
     'chip' => $D['marked'] === 0
         ? ['Not taken', 'warn', "Today's register has not been taken"]
         : ($D['notMarked'] > 0 ? [$D['notMarked'] . ' unmarked', 'flat', 'Not yet marked on today\'s register'] : ['All marked', 'up', 'Everybody has been marked today'])],
    ['value' => number_format($D['awayN']), 'label' => 'On leave today', 'icon' => 'fa-plane-departure', 'tone' => 't4',
     'href' => $b . '/modules/hr/leave.php',
     'chip' => $D['pendingN'] > 0 ? [$D['pendingN'] . ' to decide', 'warn', 'Leave requests waiting for a decision'] : null],
];
if ($canPay) {
    $stats[] = ['value' => hrpdShort($D['bill']), 'money' => true, 'label' => 'Monthly gross pay bill', 'icon' => 'fa-money-bill-wave', 'tone' => 't2',
                'href' => $b . '/modules/payroll/staff.php',
                'chip' => $D['noSalary'] > 0 ? [$D['noSalary'] . ' no profile', 'warn', 'People without a salary profile'] : null];
} else {
    $due = $C['docsExpired'] + $C['docsSoon'];
    $stats[] = ['value' => number_format($due), 'label' => 'Documents to renew', 'icon' => 'fa-file-contract', 'tone' => 't2',
                'href' => $b . '/modules/hr/documents.php',
                'chip' => $C['docsExpired'] > 0 ? [$C['docsExpired'] . ' expired', 'down', 'Already expired'] : null];
}

$quick = array_slice(array_values(array_filter([
    canAccess('hr') || canAccess('attendance') ? ['Take the register', 'fa-clipboard-user', $b . '/modules/hr/attendance.php'] : null,
    ['Record leave',      'fa-plane-departure', $b . '/modules/hr/leave.php'],
    ['Upload a document', 'fa-file-arrow-up',   $b . '/modules/hr/documents.php'],
    canWrite('payroll') ? ['New payroll run', 'fa-file-invoice-dollar', $b . '/modules/payroll/create.php'] : null,
    canAccess('team') || canAccess('attendance') ? ['Leave calendar', 'fa-calendar-week', $b . '/modules/team/leave_calendar.php'] : null,
    canAccess('attendance') ? ['Attendance report', 'fa-chart-column', $b . '/modules/attendance/report.php'] : null,
    ['Employee register', 'fa-users', $b . '/modules/hr/employees.php'],
])), 0, 6);

$hour     = (int)$D['now']->format('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$first    = trim(explode(' ', trim((string)$me['name']))[0] ?? '') ?: 'there';

/* The register's segments, in the series colours the chart uses. */
$segs = [
    ['present',  'Present',  '--wk-s3'],
    ['late',     'Late',     '--wk-s4'],
    ['half_day', 'Half day', '--wk-s1'],
    ['leave',    'On leave', '--wk-s5'],
    ['absent',   'Absent',   '--wk-s2'],
];
$regDen = max(1, $D['marked'] + $D['notMarked']);

$statusChip = ['active' => 'good', 'probation' => 'warn', 'suspended' => 'critical', 'exited' => 'mute'];
$runChip    = ['draft' => ['Draft', 'warn'], 'approved' => ['Approved', 'info'], 'paid' => ['Paid', 'good']];
$daysChip   = function (int $d, int $warnAt = 14): array {
    if ($d < 0)   return [abs($d) . 'd overdue', 'critical'];
    if ($d === 0) return ['Today', 'critical'];
    if ($d <= $warnAt) return ['In ' . $d . 'd', 'warn'];
    return ['In ' . $d . 'd', 'mute'];
};

$pageTitle = 'HR Dashboard';
include __DIR__ . '/../../includes/header.php';
?>
<div class="hrp-dash<?= $inPortal ? '' : ' wk hrp-tone hrp-scope' ?>">

<!-- ── Welcome ─────────────────────────────────────────────────────────── -->
<section class="wk-hero hrp-hero">
    <div class="wk-hero-text">
        <div class="k"><?= e($greeting) ?>, <?= e($first) ?> <span class="hrp-dot" aria-hidden="true"></span> <?= e($D['today']->format('l, j F Y')) ?></div>
        <h1>Human Resources</h1>
        <p>Everyone on the payroll at <?= e(getSetting('company_name', 'Mascardi')) ?>: who is in today, who is away, and what HR needs to act on.</p>
        <div class="hrp-hero-actions">
            <?php if ($attn): ?>
            <a class="wk-hero-cta" href="#hrpAttn"><?= count($attn) === 1 ? 'One thing needs a look' : count($attn) . ' things need a look' ?>
                <i class="fa fa-arrow-down-long" aria-hidden="true"></i></a>
            <?php elseif ($D['marked'] === 0 && $D['head'] > 0): ?>
            <a class="wk-hero-cta" href="<?= $b ?>/modules/hr/attendance.php">Take today's register <i class="fa fa-arrow-right-long" aria-hidden="true"></i></a>
            <?php else: ?>
            <a class="wk-hero-cta" href="<?= $b ?>/modules/hr/employees.php">Open the employee register <i class="fa fa-arrow-right-long" aria-hidden="true"></i></a>
            <?php endif; ?>
            <?php if ($attn && $D['marked'] === 0 && $D['head'] > 0): ?>
            <a class="hrp-hero-ghost" href="<?= $b ?>/modules/hr/attendance.php"><i class="fa fa-clipboard-user" aria-hidden="true"></i> Take the register</a>
            <?php else: ?>
            <a class="hrp-hero-ghost" href="<?= $b ?>/modules/hr/leave.php"><i class="fa fa-plane-departure" aria-hidden="true"></i> Record leave</a>
            <?php endif; ?>
            <span class="hrp-hero-pill" title="Office staff, mechanics and drivers">
                <i class="fa fa-people-group" aria-hidden="true"></i><?= number_format($D['byType']['user']) ?> office · <?= number_format($D['byType']['mechanic']) ?> mechanics · <?= number_format($D['byType']['driver']) ?> drivers
            </span>
        </div>
    </div>
    <div class="wk-hero-art" aria-hidden="true">
        <svg viewBox="0 0 420 180" fill="none" xmlns="http://www.w3.org/2000/svg">
            <circle cx="330" cy="58" r="78" fill="currentColor" fill-opacity=".12"/>
            <circle cx="226" cy="142" r="48" fill="currentColor" fill-opacity=".08"/>
            <g stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="248" cy="78" r="15"/>
                <path d="M218 150 C218 118 278 118 278 150"/>
                <circle cx="318" cy="62" r="18"/>
                <path d="M282 150 C282 110 354 110 354 150"/>
                <circle cx="384" cy="80" r="14"/>
                <path d="M358 150 C358 120 410 120 410 150"/>
                <path d="M200 150 H414"/>
                <path d="M300 30 l6 6 l12 -14"/>
            </g>
        </svg>
    </div>
</section>

<!-- ── The four figures ────────────────────────────────────────────────── -->
<div class="wk-grid wk-stats">
<?php foreach ($stats as $s): $c = $s['chip']; ?>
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
<section class="wk-card wk-attn<?= $attn ? '' : ' clear' ?>" id="hrpAttn">
    <div class="wk-attn-head">
        <h2><i class="fa <?= $attn ? 'fa-bell' : 'fa-circle-check' ?>" aria-hidden="true"></i>Needs attention</h2>
        <?php if ($attn): ?><span class="wk-attn-n"><?= count($attn) ?></span><?php endif; ?>
    </div>
    <?php if ($attn): ?>
    <div class="wk-attn-list">
    <?php foreach ($attn as [$n, $ico, $tone, $text, $url]): ?>
        <a class="wk-attn-row t-<?= e($tone) ?>" href="<?= e($url) ?>">
            <span class="ic"><i class="fa <?= e($ico) ?>" aria-hidden="true"></i></span>
            <span class="tx"><?php if ($n !== ''): ?><strong><?= e($n) ?></strong> <?php endif; ?><?= e($text) ?></span>
            <i class="fa fa-chevron-right go" aria-hidden="true"></i>
        </a>
    <?php endforeach; ?>
    </div>
    <?php else: ?>
    <p class="wk-attn-clear">The register is taken, no leave is waiting, and no contract, probation or document is falling due.</p>
    <?php endif; ?>
</section>

<!-- ── Row one ─────────────────────────────────────────────────────────── -->
<div class="wk-grid wk-row-a">

    <!-- The last fortnight -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-chart-column" aria-hidden="true"></i>Attendance, last 14 days</h2>
            <?php if ($D['trend']['total'] > 0): ?>
            <div class="wk-key">
                <?php foreach ($segs as [$k, $lbl, $var]): ?>
                <span><i style="background:var(<?= $var ?>)"></i><?= e($lbl) ?></span>
                <?php endforeach; ?>
            </div>
            <div class="wk-panel-tools"><button class="wk-pill" type="button" data-tv="tvTrend" aria-expanded="false">Table</button></div>
            <?php endif; ?>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['trend']['total'] > 0): ?>
            <div class="wk-plot"><canvas id="hrpTrend" aria-label="Attendance by status over the last 14 days" role="img"></canvas></div>
            <div class="wk-table-view" id="tvTrend" hidden>
                <table class="wk-tv"><caption class="visually-hidden">Attendance by status over the last 14 days</caption>
                    <thead><tr><th>Day</th><?php foreach ($segs as [$k, $lbl]): ?><th class="n"><?= e($lbl) ?></th><?php endforeach; ?></tr></thead>
                    <tbody>
                    <?php foreach ($D['trend']['labels'] as $ix => $lb): ?>
                        <tr><td><?= e($lb . ' ' . substr($D['trend']['dates'][$ix], -3)) ?></td>
                        <?php foreach ($segs as [$k]): ?><td class="n"><?= (int)$D['trend'][$k][$ix] ?></td><?php endforeach; ?></tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><th>Total</th><?php foreach ($segs as [$k]): ?><td class="n"><?= array_sum($D['trend'][$k]) ?></td><?php endforeach; ?></tr></tfoot>
                </table>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-chart-column" aria-hidden="true"></i>
                <div>No attendance has been recorded in the last 14 days.
                    <a class="wk-link" href="<?= $b ?>/modules/hr/attendance.php">Take the register</a></div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Today -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-clipboard-user" aria-hidden="true"></i>Today's register</h2>
            <div class="wk-panel-tools"><span class="wk-sub-note"><?= e($D['today']->format('D j M')) ?></span></div>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['head'] === 0): ?>
            <div class="wk-empty"><i class="fa fa-users" aria-hidden="true"></i><div>No staff on record yet.</div></div>
            <?php else: ?>
            <div class="hrp-reg-top">
                <?php if ($D['rate'] !== null): ?>
                <strong><?= (int)$D['rate'] ?>%</strong><span>of those expected are in: <?= number_format($D['inToday']) ?> of <?= number_format($D['marked'] - $D['att']['leave']) ?></span>
                <?php else: ?>
                <strong><?= number_format($D['marked']) ?><small style="font-size:16px;color:var(--wk-ink-3)"> / <?= number_format($D['head']) ?></small></strong><span>marked so far</span>
                <?php endif; ?>
            </div>
            <div class="hrp-reg-bar" role="img" aria-label="Today's register: <?= e(implode(', ', array_map(fn($s) => $s[1] . ' ' . $D['att'][$s[0]], $segs))) ?>, not marked <?= (int)$D['notMarked'] ?>">
                <?php foreach ($segs as [$k, $lbl, $var]): if (!$D['att'][$k]) continue; ?>
                <i style="width:<?= round($D['att'][$k] / $regDen * 100, 2) ?>%;background:var(<?= $var ?>)" title="<?= e($lbl) ?>: <?= (int)$D['att'][$k] ?>"></i>
                <?php endforeach; ?>
            </div>
            <div class="hrp-reg-list">
                <?php foreach ($segs as [$k, $lbl, $var]): ?>
                <span class="hrp-reg-row<?= $D['att'][$k] ? '' : ' mute' ?>"><span class="sw" style="background:var(<?= $var ?>)"></span><span class="nm"><?= e($lbl) ?></span><span class="vl"><?= number_format($D['att'][$k]) ?></span></span>
                <?php endforeach; ?>
                <span class="hrp-reg-row<?= $D['notMarked'] ? '' : ' mute' ?>"><span class="sw" style="background:var(--wk-line)"></span><span class="nm">Not marked</span><span class="vl"><?= number_format($D['notMarked']) ?></span></span>
            </div>
            <div class="hrp-reg-cta">
                <a href="<?= $b ?>/modules/hr/attendance.php"><i class="fa fa-<?= $D['notMarked'] > 0 ? 'pen-to-square' : 'eye' ?>" aria-hidden="true"></i>
                    <?= $D['marked'] === 0 ? 'Take the register' : ($D['notMarked'] > 0 ? 'Finish the register' : 'Open the register') ?></a>
            </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Who is away -->
    <section class="wk-card wk-panel" id="hrpAway">
        <div class="wk-panel-head">
            <h2><i class="fa fa-umbrella-beach" aria-hidden="true"></i>Who is away</h2>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= $b ?>/modules/team/leave_calendar.php">Calendar</a></div>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['awayToday'] || $D['absent'] || $D['soon']): ?>
            <?php if ($D['awayToday'] || $D['absent']): ?>
            <div class="hrp-h">Today<?= $D['awayN'] + count($D['absent']) > 0 ? ' · ' . number_format($D['awayN'] + count($D['absent'])) : '' ?></div>
            <div class="hrp-people">
            <?php foreach ($D['awayToday'] as $l):
                $key = ($D['known'])((string)$l['staff_type'], (int)$l['staff_id']) ? hrKey((string)$l['staff_type'], (int)$l['staff_id']) : '';
                $nm  = (string)$l['user_name'];
                $url = $empLink($key);
                $left = (int)$l['left_days']; ?>
                <<?= $url ? 'a href="' . e($url) . '"' : 'div' ?> class="hrp-person">
                    <span class="hrp-av" style="background:<?= e(hrAvatarColor($key ?: $nm)) ?>"><?= e(hrInitials($nm)) ?></span>
                    <span class="hrp-person-main">
                        <strong><?= e($nm) ?></strong>
                        <span><?= e(hrpLeaveTypeLabel((string)$l['leave_type'])) ?> leave · until <?= e($fd($l['end_date'], 'D j M')) ?></span>
                    </span>
                    <span class="hrp-person-side"><span class="wk-chip wk-chip-info"><?= $left === 0 ? 'Back tomorrow' : $left . 'd left' ?></span></span>
                </<?= $url ? 'a' : 'div' ?>>
            <?php endforeach; ?>
            <?php foreach ($D['absent'] as $a): $url = $empLink($a['key']); ?>
                <<?= $url ? 'a href="' . e($url) . '"' : 'div' ?> class="hrp-person">
                    <span class="hrp-av" style="background:<?= e(hrAvatarColor($a['key'] ?: $a['name'])) ?>"><?= e(hrInitials($a['name'])) ?></span>
                    <span class="hrp-person-main">
                        <strong><?= e($a['name']) ?></strong>
                        <span><?= e($a['note'] !== '' ? $a['note'] : 'Marked absent, no leave on record') ?></span>
                    </span>
                    <span class="hrp-person-side"><span class="wk-chip wk-chip-serious">Absent</span></span>
                </<?= $url ? 'a' : 'div' ?>>
            <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php if ($D['soon']): ?>
            <div class="hrp-h">Starting in the next 14 days</div>
            <div class="hrp-people">
            <?php foreach ($D['soon'] as $l):
                $key = ($D['known'])((string)$l['staff_type'], (int)$l['staff_id']) ? hrKey((string)$l['staff_type'], (int)$l['staff_id']) : '';
                $nm  = (string)$l['user_name'];
                $url = $empLink($key); ?>
                <<?= $url ? 'a href="' . e($url) . '"' : 'div' ?> class="hrp-person">
                    <span class="hrp-av" style="background:<?= e(hrAvatarColor($key ?: $nm)) ?>"><?= e(hrInitials($nm)) ?></span>
                    <span class="hrp-person-main">
                        <strong><?= e($nm) ?></strong>
                        <span><?= e(hrpLeaveTypeLabel((string)$l['leave_type'])) ?> · <?= e($fd($l['start_date'])) ?>–<?= e($fd($l['end_date'])) ?> · <?= e(hrpdDays((float)$l['days_count'])) ?>d</span>
                    </span>
                    <span class="hrp-person-side"><span class="ago"><?= e(hrpdWhen((int)$l['starts_in'])) ?></span></span>
                </<?= $url ? 'a' : 'div' ?>>
            <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-circle-check" aria-hidden="true"></i>
                <div>Nobody is on leave or marked absent today, and no leave starts in the next 14 days.</div></div>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- ── Row two ─────────────────────────────────────────────────────────── -->
<div class="wk-grid hrp-row-b">

    <!-- Headcount -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-sitemap" aria-hidden="true"></i>Headcount by department</h2>
            <?php if ($D['head'] > 0): ?>
            <div class="wk-panel-tools"><button class="wk-pill" type="button" data-tv="tvDept" aria-expanded="false">Table</button></div>
            <?php endif; ?>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['head'] > 0): ?>
            <div class="wk-donut-wrap">
                <div class="wk-donut">
                    <canvas id="hrpDept" aria-label="Headcount by department" role="img"></canvas>
                    <div class="wk-donut-centre"><strong><?= number_format($D['head']) ?></strong><span>people</span></div>
                </div>
                <div class="wk-legend">
                <?php foreach ($D['depts'] as $ix => $d): ?>
                    <span class="wk-legend-row">
                        <span class="sw" style="background:var(--wk-s<?= $ix + 1 ?>)"></span>
                        <span class="nm"><?= e($d['label']) ?></span>
                        <span class="vl"><?= number_format($d['n']) ?></span>
                        <span class="pc"><?= round($d['n'] / $D['head'] * 100) ?>%</span>
                    </span>
                <?php endforeach; ?>
                </div>
            </div>
            <div class="wk-table-view" id="tvDept" hidden>
                <table class="wk-tv"><caption class="visually-hidden">Headcount by department</caption>
                    <thead><tr><th>Department</th><th class="n">People</th><th class="n">Share</th></tr></thead>
                    <tbody>
                    <?php foreach ($D['depts'] as $ix => $d): ?>
                        <tr><td><span class="sw" style="background:var(--wk-s<?= $ix + 1 ?>)"></span><?= e($d['label']) ?></td>
                            <td class="n"><?= number_format($d['n']) ?></td>
                            <td class="n"><?= round($d['n'] / $D['head'] * 100) ?>%</td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="hrp-foot">
                <div><strong><?= number_format($D['byStatus']['active'] ?? 0) ?></strong><span>active</span></div>
                <div><strong><?= number_format($D['byStatus']['probation'] ?? 0) ?></strong><span>on probation</span></div>
                <div><strong><?= number_format($D['byStatus']['suspended'] ?? 0) ?></strong><span>suspended</span></div>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-users" aria-hidden="true"></i><div>No staff on record yet.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Leave to decide -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-plane-departure" aria-hidden="true"></i>Leave to decide</h2>
            <div class="wk-panel-tools">
                <?php if ($D['pendingN'] > 0): ?><span class="wk-sub-note"><?= number_format($D['pendingN']) ?> waiting</span><?php endif; ?>
                <a class="wk-link" href="<?= $b ?>/modules/hr/leave.php">Leave requests</a>
            </div>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['pending']): ?>
            <div class="hrp-people">
            <?php foreach ($D['pending'] as $l):
                $nm = (string)$l['user_name'];
                $key = ($D['known'])((string)$l['staff_type'], (int)$l['staff_id']) ? hrKey((string)$l['staff_type'], (int)$l['staff_id']) : '';
                $si = (int)$l['starts_in'];
                [$when, $wt] = $si < 0 ? ['Started ' . abs($si) . 'd ago', 'critical'] : ($si === 0 ? ['Starts today', 'critical'] : ($si <= 3 ? ['In ' . $si . 'd', 'serious'] : ['In ' . $si . 'd', 'mute'])); ?>
                <a class="hrp-person" href="<?= $b ?>/modules/hr/leave.php">
                    <span class="hrp-av" style="background:<?= e(hrAvatarColor($key ?: $nm)) ?>"><?= e(hrInitials($nm)) ?></span>
                    <span class="hrp-person-main">
                        <strong><?= e($nm) ?></strong>
                        <span><?= e(hrpLeaveTypeLabel((string)$l['leave_type'])) ?> · <?= e($fd($l['start_date'])) ?>–<?= e($fd($l['end_date'])) ?> · <?= e(hrpdDays((float)$l['days_count'])) ?> day<?= (float)$l['days_count'] == 1.0 ? '' : 's' ?></span>
                    </span>
                    <span class="hrp-person-side"><span class="wk-chip wk-chip-<?= $wt ?>"><?= e($when) ?></span></span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-circle-check" aria-hidden="true"></i><div>No leave is waiting for a decision.</div></div>
            <?php endif; ?>
            <?php if ($D['taken']): ?>
            <div class="hrp-h">Leave taken in <?= (int)$D['year'] ?></div>
            <div class="hrp-taken">
                <?php foreach ($D['taken'] as $t): ?>
                <span class="wk-chip wk-chip-mute"><?= e($t['label']) ?> <b><?= e(hrpdDays($t['d'])) ?>d</b></span>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Start something -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head"><h2><i class="fa fa-bolt" aria-hidden="true"></i>Start something</h2></div>
        <div class="wk-panel-body">
            <div class="wk-quick">
            <?php foreach ($quick as [$lbl, $ico, $url]): ?>
                <a href="<?= e($url) ?>"><i class="fa <?= e($ico) ?>" aria-hidden="true"></i><?= e($lbl) ?></a>
            <?php endforeach; ?>
            </div>
        </div>
    </section>
</div>

<!-- ── Row three ───────────────────────────────────────────────────────── -->
<div class="wk-grid hrp-row-c">

    <!-- Contracts, reviews and papers -->
    <section class="wk-card wk-panel" id="hrpRenew">
        <div class="wk-panel-head">
            <h2><i class="fa fa-file-signature" aria-hidden="true"></i>Contracts, reviews &amp; papers</h2>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= $b ?>/modules/hr/documents.php">Documents</a></div>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['renew']): ?>
            <div class="hrp-people">
            <?php foreach ($D['renew'] as $r):
                [$chip, $ct] = $daysChip((int)$r['days'], $r['kind'] === 'document' ? 30 : 14);
                $url = $r['kind'] === 'document'
                    ? $b . '/modules/hr/documents.php' . ($r['key'] !== '' ? '?staff=' . urlencode($r['key']) : '')
                    : $empLink($r['key']); ?>
                <a class="hrp-person" href="<?= e($url ?: $b . '/modules/hr/employees.php') ?>">
                    <span class="hrp-av ic t-<?= e($ct) ?>"><i class="fa <?= e($r['icon']) ?>" aria-hidden="true"></i></span>
                    <span class="hrp-person-main">
                        <strong><?= e($r['name']) ?></strong>
                        <span><?= e($r['what']) ?> · <?= e($fd($r['date'], 'j M Y')) ?></span>
                    </span>
                    <span class="hrp-person-side"><span class="wk-chip wk-chip-<?= $ct ?>"><?= e($chip) ?></span></span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-circle-check" aria-hidden="true"></i>
                <div>No contract ends, no probation falls due and no document lapses in the coming weeks.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Payroll -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-money-check-dollar" aria-hidden="true"></i>Payroll</h2>
            <?php if ($canPay && $D['runs']): ?>
            <div class="wk-key">
                <span><i style="background:var(--wk-s1)"></i>Gross</span>
                <span><i style="background:var(--wk-s3)"></i>Net</span>
            </div>
            <div class="wk-panel-tools"><button class="wk-pill" type="button" data-tv="tvPay" aria-expanded="false">Table</button></div>
            <?php endif; ?>
        </div>
        <div class="wk-panel-body">
            <?php if (!$canPay): ?>
            <div class="wk-empty"><i class="fa fa-lock" aria-hidden="true"></i><div>Payroll is not open to your account.</div></div>
            <?php else:
                $tr = $D['thisRun'];
                if (!$tr) {
                    $nowIco = ['fa-hourglass-half', 'warn'];
                    $nowTxt = 'Not run yet';
                    $nowUrl = canWrite('payroll') ? [$b . '/modules/payroll/create.php', 'Start the run'] : null;
                } else {
                    $st = (string)$tr['status'];
                    $nowIco = $st === 'paid' ? ['fa-circle-check', 'good'] : ($st === 'approved' ? ['fa-stamp', 'info'] : ['fa-pen-to-square', 'warn']);
                    $nowTxt = $st === 'paid'
                        ? 'Paid' . ($tr['paid_at'] ? ' on ' . $fd($tr['paid_at'], 'j M') : '') . ' · ' . money((float)$tr['total_net']) . ' net'
                        : ($st === 'approved' ? 'Approved, waiting to be paid · ' . money((float)$tr['total_net']) . ' net'
                                              : 'Draft · ' . money((float)$tr['total_net']) . ' net so far');
                    $nowUrl = [$b . '/modules/payroll/run.php?id=' . (int)$tr['id'], 'Open the run'];
                } ?>
            <div class="hrp-pay-now">
                <span class="hrp-av ic t-<?= e($nowIco[1]) ?>"><i class="fa <?= e($nowIco[0]) ?>" aria-hidden="true"></i></span>
                <span class="hrp-pay-now-main">
                    <strong><?= e($thisMonth) ?> payroll</strong>
                    <span><?= e($nowTxt) ?></span>
                </span>
                <?php if ($nowUrl): ?><a class="wk-link" href="<?= e($nowUrl[0]) ?>"><?= e($nowUrl[1]) ?></a><?php endif; ?>
            </div>
            <?php if ($D['runs']): ?>
            <div class="wk-plot hrp-plot-sm"><canvas id="hrpPay" aria-label="Gross and net pay, by payroll run" role="img"></canvas></div>
            <div class="wk-table-view" id="tvPay" hidden>
                <table class="wk-tv"><caption class="visually-hidden">Gross and net pay, by payroll run</caption>
                    <thead><tr><th>Month</th><th>Status</th><th class="n">Gross</th><th class="n">Net</th></tr></thead>
                    <tbody>
                    <?php foreach ($D['runs'] as $r): [$rl] = $runChip[$r['status']] ?? $runChip['draft']; ?>
                        <tr><td><a class="wk-link" href="<?= $b ?>/modules/payroll/run.php?id=<?= (int)$r['id'] ?>"><?= e($monthName((int)$r['period_year'], (int)$r['period_month'], 'M Y')) ?></a></td>
                            <td><?= e($rl) ?></td>
                            <td class="n"><?= e(money((float)$r['total_gross'])) ?></td>
                            <td class="n"><?= e(money((float)$r['total_net'])) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-money-bill-wave" aria-hidden="true"></i><div>No payroll has been run yet.</div></div>
            <?php endif; ?>
            <div class="hrp-pay-figs">
                <div><strong><?= e(hrpdShort($D['bill'])) ?></strong><span>gross a month, from profiles</span></div>
                <div><strong><?= number_format($D['unpaid']) ?></strong><span>run<?= $D['unpaid'] === 1 ? '' : 's' ?> not yet paid</span></div>
                <div><strong><?= number_format($D['noSalary']) ?></strong><span>without a profile</span></div>
            </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Joiners and anniversaries -->
    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-user-plus" aria-hidden="true"></i>Joiners &amp; anniversaries</h2>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= $b ?>/modules/hr/employees.php">Employees</a></div>
        </div>
        <div class="wk-panel-body">
            <?php if ($D['joiners'] || $D['anniv']): ?>
            <?php if ($D['joiners']): ?>
            <div class="hrp-h">Joined in the last 90 days</div>
            <div class="hrp-people">
            <?php foreach ($D['joiners'] as $j): [$sl] = hrEmploymentBadge($j['emp_status']); ?>
                <a class="hrp-person" href="<?= e($empLink($j['key'])) ?>">
                    <span class="hrp-av" style="background:<?= e(hrAvatarColor($j['key'])) ?>"><?= e(hrInitials($j['name'])) ?></span>
                    <span class="hrp-person-main">
                        <strong><?= e($j['name']) ?></strong>
                        <span><?= e($j['job_title'] ?: hrStaffTypes()[$j['staff_type']]['label']) ?> · joined <?= e($fd($j['hire_date'], 'j M Y')) ?></span>
                    </span>
                    <span class="hrp-person-side"><span class="wk-chip wk-chip-<?= $statusChip[$j['emp_status']] ?? 'good' ?>"><?= e($sl) ?></span></span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php if ($D['anniv']): ?>
            <div class="hrp-h">Work anniversaries, next 30 days</div>
            <div class="hrp-people">
            <?php foreach ($D['anniv'] as $a): ?>
                <a class="hrp-person" href="<?= e($empLink($a['key'])) ?>">
                    <span class="hrp-av" style="background:<?= e(hrAvatarColor($a['key'])) ?>"><?= e(hrInitials($a['name'])) ?></span>
                    <span class="hrp-person-main">
                        <strong><?= e($a['name']) ?></strong>
                        <span><?= (int)$a['years'] ?> year<?= (int)$a['years'] === 1 ? '' : 's' ?> on <?= e($a['on']->format('D j M')) ?></span>
                    </span>
                    <span class="hrp-person-side"><span class="ago"><?= e(hrpdWhen((int)$a['in'])) ?></span></span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-user-clock" aria-hidden="true"></i>
                <div>No recent hires and no anniversaries coming up.<br>Hire dates are set on each employee's record.</div></div>
            <?php endif; ?>
            <div class="hrp-foot-note">
                <?= number_format($D['joined90']) ?> joined in the last 90 days · <?= number_format($D['exits12']) ?> left in the last 12 months
            </div>
        </div>
    </section>
</div>

</div><!-- /.hrp-dash -->

<script>
(function () {
    'use strict';
    /* ── Table twins ───────────────────────────────────────────────────────── */
    [].forEach.call(document.querySelectorAll('.hrp-dash [data-tv]'), function (btn) {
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
    var scope = document.querySelector('.hrp-dash.wk') || document.body;
    function css(n) { return getComputedStyle(scope).getPropertyValue(n).trim(); }
    function palette() {
        return { S: [css('--wk-s1'), css('--wk-s2'), css('--wk-s3'), css('--wk-s4'), css('--wk-s5')],
                 ink2: css('--wk-ink-2'), grid: css('--wk-grid'), axis: css('--wk-axis'),
                 surface: css('--wk-surface'), tipBg: css('--wk-tip-bg') };
    }
    var P = palette(), charts = [];
    Chart.defaults.color = P.ink2;
    Chart.defaults.font.family = "'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif";
    Chart.defaults.font.size = 11;
    Chart.defaults.animation = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? false : { duration: 420 };
    var tip = { backgroundColor: P.tipBg, padding: 10, cornerRadius: 8, displayColors: true,
                boxWidth: 8, boxHeight: 8, boxPadding: 4, titleFont: { weight: '600' } };
    /* Each bar series names the colour token it wears, so a theme switch can
       re-read it. */
    function bars(label, data, token, extra) {
        var d = { label: label, data: data, backgroundColor: css(token), _token: token,
                  borderRadius: 3, borderSkipped: false, maxBarThickness: 20 };
        for (var k in (extra || {})) d[k] = extra[k];
        return d;
    }

    var trend = document.getElementById('hrpTrend');
    if (trend) {
        charts.push(new Chart(trend, {
            type: 'bar',
            data: {
                labels: <?= json_encode($D['trend']['labels']) ?>,
                datasets: [
                    <?php foreach ($segs as [$k, $lbl, $var]): ?>
                    bars(<?= json_encode($lbl) ?>, <?= json_encode(array_values($D['trend'][$k])) ?>, <?= json_encode($var) ?>),
                    <?php endforeach; ?>
                ]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: { legend: { display: false }, tooltip: tip },
                scales: {
                    x: { stacked: true, grid: { display: false }, border: { color: P.axis } },
                    y: { stacked: true, beginAtZero: true, grid: { color: P.grid, drawTicks: false }, border: { display: false }, ticks: { precision: 0, padding: 6 } }
                }
            }
        }));
    }

    var pay = document.getElementById('hrpPay');
    if (pay) {
        var kes = function (v) {
            v = Number(v) || 0;
            if (Math.abs(v) >= 1e6) return 'KES ' + (v / 1e6).toFixed(2).replace(/\.?0+$/, '') + 'M';
            if (Math.abs(v) >= 1e3) return 'KES ' + (v / 1e3).toFixed(0) + 'K';
            return 'KES ' + v.toFixed(0);
        };
        charts.push(new Chart(pay, {
            type: 'bar',
            data: {
                labels: <?= json_encode(array_map(fn($r) => $monthName((int)$r['period_year'], (int)$r['period_month'], 'M y'), $D['runs'])) ?>,
                datasets: [
                    bars('Gross', <?= json_encode(array_map(fn($r) => round((float)$r['total_gross'], 2), $D['runs'])) ?>, '--wk-s1', { maxBarThickness: 16 }),
                    bars('Net',   <?= json_encode(array_map(fn($r) => round((float)$r['total_net'], 2), $D['runs'])) ?>,   '--wk-s3', { maxBarThickness: 16 })
                ]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false },
                           tooltip: Object.assign({ callbacks: { label: function (c) { return ' ' + c.dataset.label + ': ' + kes(c.parsed.y); } } }, tip) },
                scales: {
                    x: { grid: { display: false }, border: { color: P.axis } },
                    y: { beginAtZero: true, grid: { color: P.grid, drawTicks: false }, border: { display: false },
                         ticks: { padding: 6, maxTicksLimit: 5, callback: function (v) { return kes(v); } } }
                }
            }
        }));
    }

    var dept = document.getElementById('hrpDept');
    if (dept) {
        charts.push(new Chart(dept, {
            type: 'doughnut',
            data: {
                labels: <?= json_encode(array_column($D['depts'], 'label')) ?>,
                datasets: [{ data: <?= json_encode(array_column($D['depts'], 'n')) ?>,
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
                c.data.datasets.forEach(function (d) { if (d._token) d.backgroundColor = css(d._token); });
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
