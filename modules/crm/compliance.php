<?php
/**
 * The Customer Relations report: who is entering leads and working them, and
 * who is not.
 *
 * For any week (this week so far by default): each agent's leads entered
 * against the target, the activities they logged and the leads they
 * contacted, the cars delivered off their leads, and where their leads stand
 * now (overdue follow-ups, leads gone quiet), with the warnings the system has
 * issued them. Those below target are listed first, in red. Under it, eight
 * weeks side by side, so a pattern is visible and not just a bad week.
 *
 * The same report goes out by itself every Monday for the week before
 * (_compliance.php); from here it can be sent at any time, and the general
 * manager or an administrator can set the target, when a lead counts as
 * inactive, and who besides themselves receives it.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../workshop/_shell.php';
require_once __DIR__ . '/../finance/_shell.php';
require_once __DIR__ . '/_shell.php';
require_once __DIR__ . '/_compliance.php';
requireLogin();
if (!crmcCanView()) {
    setFlash('error', 'The Customer Relations report is for the general manager, the sales manager and the administrators.');
    redirect(BASE_URL . '/index.php');
}

$db = getDB();
crmcEnsureSchema($db);
$C    = crmcClock($db);
$self = BASE_URL . '/modules/crm/compliance.php';

// The week shown: a Monday, at most a year back.
$w = (string)($_GET['w'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $w) || (int)date('N', strtotime($w)) !== 1 || $w > $C['monday'] || $w < date('Y-m-d', strtotime($C['monday'] . ' -52 weeks'))) {
    $w = $C['monday'];
}

/* ── Changes ──────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    if (!crmcCanManage()) {
        setFlash('danger', 'Only the general manager or an administrator can change this.');
        redirect($self . '?w=' . urlencode($w));
    }
    $act = (string)($_POST['act'] ?? '');
    if ($act === 'settings') {
        $target   = max(1, min(200, (int)($_POST['target'] ?? 10)));
        $inactive = max(1, min(30, (int)($_POST['inactive'] ?? 3)));
        $ids      = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['recipients'] ?? [])))));
        $put = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $put->execute(['crm_cr_weekly_target', (string)$target]);
        $put->execute(['crm_cr_inactive_days', (string)$inactive]);
        $put->execute(['crm_cr_report_recipients', implode(',', $ids)]);
        logActivity('update', 'settings', 0, "Customer Relations compliance: target {$target} leads a week, inactive after {$inactive} days, " . count($ids) . ' named recipient(s)');
        setFlash('success', "Saved. Agents are now held to {$target} leads a week, and a lead counts as inactive after {$inactive} days without contact.");
        redirect($self . '?w=' . urlencode($w));
    }
    if ($act === 'send') {
        $R = crmcWeekReport($db, $w);
        $sent = crmcSendReport($db, $R);
        logActivity('update', 'crm_compliance_runs', 0, 'Sent the Customer Relations report for the week of ' . $R['label'] . ' by hand');
        setFlash($sent['failed'] && !$sent['emailed'] ? 'warning' : 'success',
            'Report for ' . $R['label'] . ' sent: ' . $sent['notified'] . ' notified in the system'
            . ($sent['emailed'] ? ', ' . $sent['emailed'] . ' by e-mail' : '')
            . ($sent['failed'] ? '. ' . $sent['failed'] . ' e-mail(s) could not be sent; check Settings › Email.' : '.'));
        redirect($self . '?w=' . urlencode($w));
    }
    redirect($self . '?w=' . urlencode($w));
}

/* ── The week ─────────────────────────────────────────────────────────────── */
$R = crmcWeekReport($db, $w);
$T = $R['totals'];

// Warnings issued that week, and how many the agents acknowledged.
$warnN = 0; $ackN = 0;
try {
    $st = $db->prepare("SELECT COUNT(*), SUM(acknowledged_at IS NOT NULL) FROM crm_compliance_warnings
                         WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 7 DAY)");
    $st->execute([$w . ' 00:00:00', $w]);
    [$warnN, $ackN] = array_map('intval', $st->fetch(PDO::FETCH_NUM) ?: [0, 0]);
} catch (\Throwable $e) {}

// Eight weeks, agent by agent: leads entered against each week's target.
$weeks = [];
for ($i = 7; $i >= 0; $i--) $weeks[] = date('Y-m-d', strtotime($C['monday'] . ' -' . $i . ' weeks'));
$agents  = crmcAgents($db);
$history = [];
$S = crmcSettings();
if ($agents) {
    $ids   = array_map(static fn($a) => (int)$a['id'], $agents);
    $since = crmcSince($db) ?: '9999-12-31';
    $counts = [];
    try {
        $st = $db->prepare("SELECT agent, DATE_SUB(DATE(created_at), INTERVAL WEEKDAY(created_at) DAY) AS wk, COUNT(*) AS n FROM (
                                SELECT CASE WHEN l.created_by IS NOT NULL THEN l.created_by
                                            WHEN l.created_at < ? THEN l.assigned_to END AS agent, l.created_at
                                  FROM crm_leads l WHERE l.created_at >= ?
                            ) x WHERE agent IN (" . implode(',', $ids) . ") GROUP BY agent, wk");
        $st->execute([$since, $weeks[0] . ' 00:00:00']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $counts[(int)$r['agent']][(string)$r['wk']] = (int)$r['n'];
    } catch (\Throwable $e) { error_log('compliance history: ' . $e->getMessage()); }
    foreach ($agents as $a) {
        $row = ['name' => $a['name'], 'cells' => []];
        foreach ($weeks as $wk) {
            $t = crmcTargetFor($db, $a, $wk, date('Y-m-d', strtotime($wk . ' +6 days')), $S['target'])['target'];
            $n = $counts[(int)$a['id']][$wk] ?? 0;
            $row['cells'][$wk] = ['n' => $n, 't' => $t, 'current' => $wk === $C['monday']];
        }
        $history[] = $row;
    }
}

// Who receives it, and when it last went out.
$recipients = crmcRecipients($db);
$extraIds   = crmcExtraRecipientIds($db);
$lastRun    = null;
try {
    $lastRun = $db->query("SELECT period_key, ran_at, summary FROM crm_compliance_runs WHERE job = 'weekly' ORDER BY period_key DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (\Throwable $e) {}
$staff = [];
if (crmcCanManage()) {
    try {
        $staff = $db->query("SELECT id, name, role FROM users WHERE status = 'active' AND role <> 'customer_relations' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {}
}

$ago = static function (?string $at): string {
    if (!$at) return 'never';
    $d = (int)floor((time() - strtotime($at)) / 86400);
    return $d <= 0 ? 'today' : ($d === 1 ? 'yesterday' : $d . ' days ago');
};
$weekOpts = [];
for ($i = 0; $i < 12; $i++) {
    $wk = date('Y-m-d', strtotime($C['monday'] . ' -' . $i . ' weeks'));
    $weekOpts[$wk] = $i === 0 ? 'This week so far' : ($i === 1 ? 'Last week' : 'Week of ' . date('j M Y', strtotime($wk)));
}

$crmLookOutsidePortal = true;
$pageTitle  = 'Customer Relations Report';
$pageStyles = ['leads.css'];
include __DIR__ . '/../../includes/header.php';
?>
<div class="ld cmp">

<header class="ld-head">
    <div class="ld-title">
        <span class="ld-title-ico"><i class="fa fa-user-check" aria-hidden="true"></i></span>
        <div>
            <h1>Customer Relations report <span class="n"><?= e($R['label']) ?></span></h1>
            <p>Every agent enters at least <b><?= (int)$R['target'] ?> leads a week</b>; a lead counts as inactive after <?= (int)$R['inactive_days'] ?> days without contact.</p>
        </div>
    </div>
    <div class="ld-actions">
        <form method="GET" class="d-flex">
            <select name="w" class="form-select" onchange="this.form.submit()" aria-label="Week" style="height:38px;border-radius:11px;min-width:190px">
                <?php foreach ($weekOpts as $k => $lbl): ?>
                <option value="<?= e($k) ?>" <?= $k === $w ? 'selected' : '' ?>><?= e($lbl) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
        <?php if (crmcCanManage()): ?>
        <form method="POST" onsubmit="return confirm('Send this report now to <?= count($recipients) ?> people?')">
            <input type="hidden" name="act" value="send">
            <button class="ld-btn"><i class="fa fa-paper-plane"></i>Email this report</button>
        </form>
        <button type="button" class="ld-btn primary" data-bs-toggle="modal" data-bs-target="#cmpSettings"><i class="fa fa-sliders"></i>Settings</button>
        <?php endif; ?>
    </div>
</header>

<section class="ld-stats" aria-label="Summary">
    <div class="ld-stat <?= $T['met'] < $T['agents'] ? 't-coral' : 't-emerald' ?>">
        <span class="ic"><i class="fa fa-user-check"></i></span>
        <div><b><?= (int)$T['met'] ?> / <?= (int)$T['agents'] ?></b><span>agents on target</span></div>
    </div>
    <div class="ld-stat t-wine">
        <span class="ic"><i class="fa fa-user-plus"></i></span>
        <div><b><?= (int)$T['added'] ?> / <?= (int)$T['target'] ?></b><span>leads entered<?= $R['current'] ? ' so far' : '' ?></span></div>
    </div>
    <div class="ld-stat t-sapphire">
        <span class="ic"><i class="fa fa-phone-volume"></i></span>
        <div><b><?= number_format((int)$T['activities']) ?></b><span>calls, messages and notes</span></div>
    </div>
    <div class="ld-stat t-coral">
        <span class="ic"><i class="fa fa-snowflake"></i></span>
        <div><b><?= number_format((int)$T['inactive']) ?></b><span>inactive leads now</span></div>
    </div>
    <div class="ld-stat t-gold">
        <span class="ic"><i class="fa fa-bell"></i></span>
        <div><b><?= $warnN ?></b><span>warnings issued, <?= $ackN ?> acknowledged</span></div>
    </div>
</section>

<?php if (!$R['rows']): ?>
<div class="ld-empty">
    <span class="ld-empty-ico"><i class="fa fa-user-slash"></i></span>
    <h3>No Customer Relations agents</h3>
    <p>Nobody active has the Customer Relations role, so there is nobody to report on.</p>
</div>
<?php else: ?>

<?php if ($R['red']): ?>
<section class="cmp-red" aria-label="Below target">
    <h2><i class="fa fa-triangle-exclamation"></i>Red list: <?= count($R['red']) ?> below the lead target<?= $R['current'] ? ' so far this week' : '' ?></h2>
    <div class="cmp-red-grid">
        <?php foreach ($R['red'] as $r): $p = $r['target'] ? min(100, (int)round($r['added'] / $r['target'] * 100)) : 100; ?>
        <div class="cmp-red-card">
            <b><?= e($r['name']) ?></b>
            <div class="n"><?= (int)$r['added'] ?> <small>of <?= (int)$r['target'] ?> leads · <?= (int)$r['short'] ?> short</small></div>
            <div class="cmp-meter"><i style="width:<?= $p ?>%"></i></div>
            <div class="why">
                <?= (int)$r['activities'] ?> activities · <?= (int)$r['inactive'] ?> inactive · <?= (int)$r['overdue'] ?> overdue
                · last activity <?= e($ago($r['last_activity'])) ?><?= $r['warnings'] ? ' · ' . (int)$r['warnings'] . ' warnings' : '' ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</section>
<?php else: ?>
<div class="cmp-ok-note"><i class="fa fa-circle-check me-2"></i>Every agent <?= $R['current'] ? 'has reached' : 'reached' ?> the lead target<?= $R['current'] ? ' so far this week' : '' ?>.</div>
<?php endif; ?>

<section class="lb-card mb-3" style="border-radius:18px;overflow:hidden;background:var(--surface);border:1px solid var(--border)">
    <div class="table-responsive">
        <table class="table table-hover cmp-table">
            <thead>
                <tr>
                    <th class="ps-3">Agent</th>
                    <th>Leads entered</th>
                    <th class="text-end">Activities</th>
                    <th class="text-end">Leads contacted</th>
                    <th class="text-end">Delivered</th>
                    <th class="text-end" title="As things stand now">Overdue now</th>
                    <th class="text-end" title="As things stand now">Inactive now</th>
                    <th>Last activity</th>
                    <th class="text-end">Warnings</th>
                    <th class="pe-3">Status</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($R['rows'] as $r): $p = $r['target'] ? min(100, (int)round($r['added'] / $r['target'] * 100)) : 100; ?>
                <tr class="<?= $r['met'] ? '' : 'is-red' ?>">
                    <td class="ps-3"><span class="who"><?= e($r['name']) ?></span>
                        <?php if ($r['leave']): ?><div class="small text-muted"><?= (int)$r['leave'] ?> day<?= $r['leave'] === 1 ? '' : 's' ?> on leave</div><?php endif; ?></td>
                    <td class="cmp-lead-cell" style="--t:<?= $r['met'] ? 'var(--cmp-green)' : 'var(--cmp-red)' ?>">
                        <span class="v"><?= (int)$r['added'] ?></span> <span class="text-muted">/ <?= (int)$r['target'] ?></span>
                        <div class="cmp-meter"><i style="width:<?= $p ?>%"></i></div>
                    </td>
                    <td class="text-end"><?= (int)$r['activities'] ?></td>
                    <td class="text-end"><?= (int)$r['contacted'] ?></td>
                    <td class="text-end"><?= (int)$r['delivered'] ?></td>
                    <td class="text-end<?= $r['overdue'] ? ' text-danger fw-bold' : '' ?>"><?= (int)$r['overdue'] ?></td>
                    <td class="text-end<?= $r['inactive'] ? ' text-danger fw-bold' : '' ?>"><?= (int)$r['inactive'] ?></td>
                    <td class="small text-muted" title="<?= e((string)$r['last_activity']) ?>"><?= e($ago($r['last_activity'])) ?></td>
                    <td class="text-end"><?= (int)$r['warnings'] ?></td>
                    <td class="pe-3">
                        <?php if ($r['target'] === 0): ?><span class="cmp-chip mute">On leave</span>
                        <?php elseif ($r['met']): ?><span class="cmp-chip ok"><i class="fa fa-check"></i>On target</span>
                        <?php else: ?><span class="cmp-chip bad"><i class="fa fa-xmark"></i><?= (int)$r['short'] ?> short</span><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="lb-card mb-3" style="border-radius:18px;background:var(--surface);border:1px solid var(--border);padding:14px 16px">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
        <h2 class="m-0" style="font-size:15px;font-weight:800"><i class="fa fa-calendar-week me-2 text-primary"></i>Eight weeks, leads entered against target</h2>
        <span class="small text-muted">Green met the target, red fell short. This week is still under way.</span>
    </div>
    <div class="cmp-hist">
        <table>
            <thead><tr><th>Agent</th>
                <?php foreach ($weeks as $wk): ?><th><?= e(date('j M', strtotime($wk))) ?><?= $wk === $C['monday'] ? '*' : '' ?></th><?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($history as $h): ?>
                <tr><td><?= e($h['name']) ?></td>
                <?php foreach ($h['cells'] as $cell):
                    $cls = $cell['t'] === 0 ? 'na' : ($cell['n'] >= $cell['t'] ? 'ok' : ($cell['current'] ? 'na' : 'bad')); ?>
                    <td class="<?= $cls ?>" title="<?= (int)$cell['n'] ?> of <?= (int)$cell['t'] ?>"><?= $cell['t'] === 0 ? '–' : (int)$cell['n'] ?></td>
                <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<p class="small text-muted">
    <i class="fa fa-paper-plane me-1"></i>Sent every Monday for the week before, in the system and by e-mail, to
    <?= e(implode(', ', array_map(static fn($u) => $u['name'], $recipients)) ?: 'nobody yet') ?>.
    <?php if ($lastRun): ?>Last sent <?= e(fmtDate($lastRun['ran_at'], 'D j M Y, H:i')) ?> for the week of <?= e(fmtDate($lastRun['period_key'], 'j M')) ?><?= $lastRun['summary'] ? ': ' . e($lastRun['summary']) : '' ?>.<?php endif; ?>
</p>

</div><!-- /.cmp -->

<?php if (crmcCanManage()): ob_start(); ?>
<div class="modal fade ld-modal ld" id="cmpSettings" tabindex="-1" aria-labelledby="cmpSettingsTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <form method="POST" class="modal-content">
            <input type="hidden" name="act" value="settings">
            <div class="modal-header">
                <span class="ld-modal-ico"><i class="fa fa-sliders"></i></span>
                <h5 class="modal-title" id="cmpSettingsTitle">Customer Relations compliance<small>The target, when a lead goes inactive, and who gets the report</small></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-semibold" for="cmpTarget">Leads each agent must enter per week</label>
                        <input type="number" class="form-control" id="cmpTarget" name="target" min="1" max="200" value="<?= (int)$S['target'] ?>" required>
                        <div class="form-text">Scaled down for anyone on approved leave or who joined part-way through a week.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold" for="cmpInactive">A lead is inactive after this many days without contact</label>
                        <input type="number" class="form-control" id="cmpInactive" name="inactive" min="1" max="30" value="<?= (int)$S['inactive'] ?>" required>
                        <div class="form-text">A call, message, visit or note logged on the lead counts as contact.</div>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-semibold" for="cmpRecipients">Also send the weekly report to</label>
                        <select class="form-select" id="cmpRecipients" name="recipients[]" multiple size="6">
                            <?php foreach ($staff as $u): ?>
                            <option value="<?= (int)$u['id'] ?>" <?= in_array((int)$u['id'], $extraIds, true) ? 'selected' : '' ?>>
                                <?= e($u['name']) ?> (<?= e(ucwords(str_replace('_', ' ', (string)$u['role']))) ?>)
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">The general manager and the administrators always receive it.</div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fa fa-check me-1"></i>Save</button>
            </div>
        </form>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    // The picker inside the pop-up needs to open inside it.
    if (window.jQuery && jQuery.fn.select2) {
        jQuery('#cmpRecipients').select2({ theme: 'bootstrap-5', width: '100%', dropdownParent: jQuery('#cmpSettings') });
    }
});
</script>
<?php $extraModal = ob_get_clean(); endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
