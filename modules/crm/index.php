<?php
/**
 * The sales pipeline: every open lead, by stage, on one board.
 *
 * Read left to right the way a sale moves: New, Hot, Lukewarm, Cold, then the
 * two stages where money has changed hands, Reserved and Import order. Above
 * the board, what the pipeline is worth (and what it is likely to bring in);
 * below it, who is due a call this week, what was done lately, and what closed.
 *
 * A card can be dragged between Hot, Lukewarm and Cold, which is a
 * salesperson's own judgement of a lead (api/move_stage.php). Reserving,
 * import orders, delivering and losing a lead all have steps of their own
 * (deposits, approvals, the delivery protocol, a reason) and are done from the
 * lead's page, so those columns take no drops.
 *
 * A Customer Relations agent sees their own leads, as on every CRM page. The
 * page wears the Sales & CRM look in the portal and outside it alike.
 */

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../workshop/_shell.php';
require_once __DIR__ . '/../finance/_shell.php';
require_once __DIR__ . '/_shell.php';
requireLogin();
canAccess('crm') || redirect(BASE_URL . '/index.php');

$crmLookOutsidePortal = true;
$db   = getDB();
$me   = authUser();
$uid  = (int)$me['id'];
$b    = BASE_URL;
$isAgent  = ($me['role'] === 'customer_relations');
$canEdit  = canWrite('crm');
$inPortal = crmChromeActive();

$sourceLabels = [
    'walk_in'  => 'Walk-in',  'referral'   => 'Referral',   'facebook' => 'Facebook',
    'instagram'=> 'Instagram','website'    => 'Website',    'phone_call' => 'Phone call',
    'whatsapp' => 'WhatsApp', 'other'      => 'Other',
];

/* The columns, in the order a sale moves. [label, icon, tone, probability %,
   shown only when it has leads]. The probability is what the weighted
   forecast multiplies each budget by. */
$columns = [
    'new'          => ['New',          'fa-star',             'mute',     10, true],
    'hot'          => ['Hot',          'fa-fire',             'critical', 60, false],
    'lukewarm'     => ['Lukewarm',     'fa-temperature-half', 'warn',     30, false],
    'cold'         => ['Cold',         'fa-snowflake',        'sky',      10, false],
    'reserved'     => ['Reserved',     'fa-bookmark',         'plum',     90, false],
    'import_order' => ['Import order', 'fa-ship',             'serious',  80, true],
];
$movableFrom = ['new', 'hot', 'lukewarm', 'cold'];
$droppable   = ['hot', 'lukewarm', 'cold'];

/* ── Filters ─────────────────────────────────────────────────────────────── */
$agentF  = $isAgent ? 0 : max(0, (int)($_GET['agent'] ?? 0));
$sourceF = array_key_exists((string)($_GET['source'] ?? ''), $sourceLabels) ? (string)$_GET['source'] : '';
$where = ['1=1'];
$args  = [];
if ($isAgent)        { $where[] = 'l.assigned_to = ?'; $args[] = $uid; }
elseif ($agentF > 0) { $where[] = 'l.assigned_to = ?'; $args[] = $agentF; }
if ($sourceF !== '') { $where[] = 'l.source = ?';      $args[] = $sourceF; }
$W = implode(' AND ', $where);

$q = function (string $sql, array $extra = []) use ($db, $args): array {
    try { $st = $db->prepare($sql); $st->execute(array_merge($args, $extra)); return $st->fetchAll(PDO::FETCH_ASSOC); }
    catch (\Throwable $e) { error_log('pipeline: ' . $e->getMessage()); return []; }
};

/* ── The board ───────────────────────────────────────────────────────────── */
$leads = $q("
    SELECT l.*, u.name AS agent_name, c.make AS car_make, c.model AS car_model, c.year AS car_year,
           DATEDIFF(CURDATE(), DATE(l.created_at)) AS age_days,
           DATEDIFF(l.follow_up_date, CURDATE())   AS fu_days
      FROM crm_leads l
 LEFT JOIN users u ON u.id = l.assigned_to
 LEFT JOIN cars  c ON c.id = l.pinned_car_id
     WHERE l.stage NOT IN ('lost','delivered') AND $W
  ORDER BY (l.follow_up_date IS NULL), l.follow_up_date ASC, l.updated_at DESC");

$board = [];
foreach ($leads as $l) $board[(string)$l['stage']][] = $l;
// A stage this page does not know yet still gets a column, rather than its
// leads silently going missing from the board.
foreach (array_keys($board) as $s) {
    if (!isset($columns[$s])) $columns[$s] = [ucwords(str_replace('_', ' ', $s)) ?: 'Unstaged', 'fa-circle', 'mute', 0, false];
}
$shown = array_filter($columns, fn($c, $k) => !$c[4] || !empty($board[$k]), ARRAY_FILTER_USE_BOTH);

/* ── The figures ─────────────────────────────────────────────────────────── */
$active = count($leads);
$value = $weighted = 0.0;
$overdue = $dueToday = $newWeek = $ageSum = 0;
foreach ($leads as $l) {
    $bud = (float)($l['budget'] ?? 0);
    $value    += $bud;
    $weighted += $bud * (($columns[$l['stage']][3] ?? 0) / 100);
    $fd = $l['fu_days'];
    if ($fd !== null && (int)$fd < 0)   $overdue++;
    if ($fd !== null && (int)$fd === 0) $dueToday++;
    if ((int)$l['age_days'] <= 7)       $newWeek++;
    $ageSum += (int)$l['age_days'];
}
$avgAge = $active ? (int)round($ageSum / $active) : 0;

$closedExpr = "COALESCE(l.delivered_at, l.converted_at, l.updated_at)";
$closed = $q("SELECT SUM(l.stage = 'delivered') won, SUM(l.stage = 'lost') lost
                FROM crm_leads l
               WHERE l.stage IN ('delivered','lost') AND DATE($closedExpr) >= DATE_SUB(CURDATE(), INTERVAL 90 DAY) AND $W")
       ?: $q("SELECT SUM(l.stage = 'delivered') won, SUM(l.stage = 'lost') lost
                FROM crm_leads l
               WHERE l.stage IN ('delivered','lost') AND DATE(l.updated_at) >= DATE_SUB(CURDATE(), INTERVAL 90 DAY) AND $W");
$won90  = (int)($closed[0]['won'] ?? 0);
$lost90 = (int)($closed[0]['lost'] ?? 0);
$winRate = ($won90 + $lost90) > 0 ? (int)round($won90 / ($won90 + $lost90) * 100) : null;

/* ── Below the board ─────────────────────────────────────────────────────── */
$dueWeek = array_values(array_filter($leads, fn($l) => $l['fu_days'] !== null && (int)$l['fu_days'] <= 7));
usort($dueWeek, fn($a, $b2) => (int)$a['fu_days'] <=> (int)$b2['fu_days']);
$dueWeek = array_slice($dueWeek, 0, 7);

$actWhere = $isAgent ? 'a.created_by = ?' : ($agentF > 0 ? 'l.assigned_to = ?' : '1=1');
$actArgs  = $isAgent ? [$uid] : ($agentF > 0 ? [$agentF] : []);
if ($sourceF !== '') { $actWhere .= ' AND l.source = ?'; $actArgs[] = $sourceF; }
$activity = [];
try {
    $st = $db->prepare("SELECT a.type, a.summary, a.created_at, l.id lead_id, l.name lead_name, u.name by_name
                          FROM crm_activities a
                     LEFT JOIN crm_leads l ON l.id = a.lead_id
                     LEFT JOIN users u ON u.id = a.created_by
                         WHERE $actWhere
                      ORDER BY a.created_at DESC, a.id DESC
                         LIMIT 7");
    $st->execute($actArgs);
    $activity = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) { error_log('pipeline activity: ' . $e->getMessage()); }

$recentClosed = $q("SELECT l.id, l.name, l.stage, l.budget, l.lost_reason, u.name agent, $closedExpr closed_at
                      FROM crm_leads l LEFT JOIN users u ON u.id = l.assigned_to
                     WHERE l.stage IN ('delivered','lost') AND DATE($closedExpr) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY) AND $W
                  ORDER BY closed_at DESC LIMIT 6")
             ?: $q("SELECT l.id, l.name, l.stage, l.budget, NULL lost_reason, u.name agent, l.updated_at closed_at
                      FROM crm_leads l LEFT JOIN users u ON u.id = l.assigned_to
                     WHERE l.stage IN ('delivered','lost') AND DATE(l.updated_at) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY) AND $W
                  ORDER BY closed_at DESC LIMIT 6");

$agents = [];
if (!$isAgent) {
    try {
        $agents = $db->query("SELECT DISTINCT u.id, u.name, u.role FROM users u JOIN crm_leads l ON l.assigned_to = u.id
                               WHERE l.stage NOT IN ('lost','delivered') ORDER BY u.name")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) { $agents = []; }
}
$agentName = '';
$agentIsCr = false;
foreach ($agents as $a) {
    if ((int)$a['id'] !== $agentF) continue;
    $agentName = (string)$a['name'];
    $agentIsCr = ($a['role'] ?? '') === 'customer_relations';
}
// The individual Customer Relations reports (agent_reports.php): an agent's own, or the managers' view of everyone.
$crReportUrl = null;
if ($isAgent) {
    $crReportUrl = $b . '/modules/crm/agent_reports.php';
} elseif (hasRole(['general_manager', 'sales_manager'])) {
    $crReportUrl = $b . '/modules/crm/agent_reports.php' . ($agentIsCr ? '?agent=' . $agentF : '');
}

/* ── Small helpers for the cards ─────────────────────────────────────────── */
$short = static function (float $v): string {
    $a = abs($v);
    if ($a >= 1e6) return 'KES ' . rtrim(rtrim(number_format($v / 1e6, 1), '0'), '.') . 'M';
    if ($a >= 1e3) return 'KES ' . number_format($v / 1e3, 0) . 'K';
    return 'KES ' . number_format($v);
};
$initials = static function (?string $name): string {
    $out = '';
    foreach (array_slice(preg_split('/\s+/', trim((string)$name)) ?: [], 0, 2) as $p) $out .= mb_strtoupper(mb_substr($p, 0, 1));
    return $out !== '' ? $out : '?';
};
/** A Kenyan number as wa.me wants it: country code, digits only. */
$waNumber = static function (?string $p): string {
    $d = preg_replace('/\D+/', '', (string)$p);
    if ($d === '') return '';
    if (str_starts_with($d, '0'))                                   $d = '254' . substr($d, 1);
    elseif (strlen($d) === 9 && in_array($d[0], ['7', '1'], true)) $d = '254' . $d;
    return strlen($d) >= 11 ? $d : '';
};
$when = static function ($fd): array {
    if ($fd === null) return ['', ''];
    $fd = (int)$fd;
    if ($fd < 0)   return [abs($fd) === 1 ? '1 day late' : abs($fd) . ' days late', 'late'];
    if ($fd === 0) return ['Today', 'today'];
    if ($fd === 1) return ['Tomorrow', 'soon'];
    if ($fd <= 7)  return ['In ' . $fd . ' days', 'soon'];
    return ['In ' . $fd . ' days', ''];
};
$activityIcons = [
    'call' => ['fa-phone', 'good'], 'whatsapp' => ['fab fa-whatsapp', 'good'], 'email' => ['fa-envelope', 'info'],
    'visit' => ['fa-location-dot', 'warn'], 'test_drive' => ['fa-car-side', 'plum'], 'meeting' => ['fa-users', 'sky'],
    'note' => ['fa-note-sticky', 'mute'],
];
$filtered = $agentF > 0 || $sourceF !== '';

$pageTitle = 'Sales Pipeline';
include __DIR__ . '/../../includes/header.php';
?>
<div class="pl<?= $inPortal ? '' : ' wk crm-tone crm-scope' ?>" id="pl">

<!-- ── Head ────────────────────────────────────────────────────────────── -->
<header class="wk-card pl-head">
    <div class="pl-head-text">
        <h1><span class="pl-head-ico"><i class="fa fa-layer-group" aria-hidden="true"></i></span><?= $isAgent ? 'My sales pipeline' : 'Sales pipeline' ?></h1>
        <p>
            <b><?= number_format($active) ?></b> open lead<?= $active === 1 ? '' : 's' ?>
            <?php if ($agentName !== ''): ?> for <b><?= e($agentName) ?></b><?php endif; ?>
            <?php if ($sourceF !== ''): ?> from <b><?= e($sourceLabels[$sourceF]) ?></b><?php endif; ?>
            <?php if ($canEdit): ?><span class="pl-head-hint"><i class="fa fa-hand-pointer" aria-hidden="true"></i>Drag a card between Hot, Lukewarm and Cold to re-rate it</span><?php endif; ?>
        </p>
    </div>
    <div class="pl-head-actions">
        <a class="pl-btn" href="<?= $b ?>/modules/crm/leads.php"><i class="fa fa-list" aria-hidden="true"></i>List view</a>
        <?php if ($crReportUrl): ?>
        <a class="pl-btn" href="<?= e($crReportUrl) ?>"><i class="fa fa-id-card" aria-hidden="true"></i><?= $isAgent ? 'My report' : ($agentIsCr ? e($agentName) . '’s report' : 'CR reports') ?></a>
        <?php endif; ?>
        <?php if ($canEdit): ?>
        <a class="pl-btn primary" href="<?= $b ?>/modules/crm/add_lead.php"><i class="fa fa-plus" aria-hidden="true"></i>New lead</a>
        <?php endif; ?>
    </div>
</header>

<!-- ── The figures ─────────────────────────────────────────────────────── -->
<div class="pl-kpis">
    <div class="wk-card pl-kpi">
        <span class="pl-kpi-ico t1"><i class="fa fa-user-group" aria-hidden="true"></i></span>
        <div><span class="pl-kpi-l">Open leads</span><strong><?= number_format($active) ?></strong>
            <em><?= $newWeek ? '+' . number_format($newWeek) . ' in the last 7 days' : 'None new this week' ?></em></div>
    </div>
    <div class="wk-card pl-kpi">
        <span class="pl-kpi-ico t3"><i class="fa fa-coins" aria-hidden="true"></i></span>
        <div><span class="pl-kpi-l">Pipeline value</span><strong id="plValue"><?= e($short($value)) ?></strong>
            <em>The budgets on every open lead</em></div>
    </div>
    <div class="wk-card pl-kpi" title="Each lead's budget times the chance its stage closes: Reserved 90%, Import order 80%, Hot 60%, Lukewarm 30%, Cold 10%, New 10%.">
        <span class="pl-kpi-ico t5"><i class="fa fa-scale-balanced" aria-hidden="true"></i></span>
        <div><span class="pl-kpi-l">Weighted forecast</span><strong id="plWeighted"><?= e($short($weighted)) ?></strong>
            <em>Value by each stage's odds of closing</em></div>
    </div>
    <div class="wk-card pl-kpi">
        <span class="pl-kpi-ico t2"><i class="fa fa-trophy" aria-hidden="true"></i></span>
        <div><span class="pl-kpi-l">Win rate, 90 days</span><strong><?= $winRate === null ? '—' : $winRate . '%' ?></strong>
            <em><?= number_format($won90) ?> won · <?= number_format($lost90) ?> lost</em></div>
    </div>
    <a class="wk-card pl-kpi<?= $overdue ? ' bad' : '' ?>" href="<?= $b ?>/modules/crm/my_tasks.php?tab=<?= $overdue ? 'overdue' : 'today' ?>">
        <span class="pl-kpi-ico t4"><i class="fa fa-phone-volume" aria-hidden="true"></i></span>
        <div><span class="pl-kpi-l">Overdue follow-ups</span><strong><?= number_format($overdue) ?></strong>
            <em><?= $dueToday ? number_format($dueToday) . ' more due today' : 'Nothing else due today' ?> · avg. age <?= $avgAge ?>d</em></div>
    </a>
</div>

<!-- ── The mix ─────────────────────────────────────────────────────────── -->
<?php if ($active > 0): ?>
<div class="wk-card pl-mix-card">
    <div class="pl-mix" id="plMix" role="img" aria-label="Open leads by stage">
        <?php foreach ($shown as $k => [$label, , $tone]): $n = count($board[$k] ?? []); ?>
        <span class="pl-mix-seg t-<?= e($tone) ?>" data-stage="<?= e($k) ?>" style="flex-grow:<?= $n ?>" title="<?= e($label) ?>: <?= $n ?>"></span>
        <?php endforeach; ?>
    </div>
    <div class="pl-mix-key">
        <?php foreach ($shown as $k => [$label, , $tone]): $n = count($board[$k] ?? []); ?>
        <a href="#col-<?= e($k) ?>" class="t-<?= e($tone) ?>" data-stage="<?= e($k) ?>"><i aria-hidden="true"></i><?= e($label) ?>
            <b class="pl-key-n"><?= $n ?></b><span class="pl-key-p"><?= $active ? round($n / $active * 100) : 0 ?>%</span></a>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<!-- ── Toolbar ─────────────────────────────────────────────────────────── -->
<form class="pl-tools" method="get" role="search">
    <label class="pl-search">
        <i class="fa fa-magnifying-glass" aria-hidden="true"></i>
        <input type="search" id="plSearch" placeholder="Filter by name, phone, car or agent…" aria-label="Filter the board" autocomplete="off">
    </label>
    <button type="button" class="pl-chip" id="plLate" aria-pressed="false"><i class="fa fa-clock" aria-hidden="true"></i>Overdue only</button>
    <select class="pl-select" id="plSort" aria-label="Order the cards by">
        <option value="fu">Follow-up date</option>
        <option value="budget">Highest budget</option>
        <option value="score">Highest score</option>
        <option value="new">Newest first</option>
    </select>
    <?php if (!$isAgent): ?>
    <select class="pl-select" name="agent" aria-label="Agent" onchange="this.form.submit()">
        <option value="0">All agents</option>
        <?php foreach ($agents as $a): ?>
        <option value="<?= (int)$a['id'] ?>"<?= (int)$a['id'] === $agentF ? ' selected' : '' ?>><?= e($a['name']) ?></option>
        <?php endforeach; ?>
    </select>
    <?php endif; ?>
    <select class="pl-select" name="source" aria-label="Source" onchange="this.form.submit()">
        <option value="">All sources</option>
        <?php foreach ($sourceLabels as $k => $v): ?>
        <option value="<?= e($k) ?>"<?= $k === $sourceF ? ' selected' : '' ?>><?= e($v) ?></option>
        <?php endforeach; ?>
    </select>
    <?php if ($filtered): ?>
    <a class="pl-clear" href="<?= $b ?>/modules/crm/index.php"><i class="fa fa-xmark" aria-hidden="true"></i>Clear filters</a>
    <?php endif; ?>
    <span class="pl-count" id="plCount" aria-live="polite"></span>
</form>

<!-- ── The board ───────────────────────────────────────────────────────── -->
<div class="pl-board" id="plBoard">
<?php foreach ($shown as $k => [$label, $icon, $tone, $prob]):
    $cards = $board[$k] ?? [];
    $sum   = array_sum(array_map(fn($l) => (float)($l['budget'] ?? 0), $cards));
    $drop  = $canEdit && in_array($k, $droppable, true);
?>
    <section class="pl-col t-<?= e($tone) ?><?= $drop ? ' droppable' : '' ?>" id="col-<?= e($k) ?>"
             data-stage="<?= e($k) ?>" data-prob="<?= (int)$prob ?>" aria-label="<?= e($label) ?>">
        <header class="pl-col-head">
            <span class="pl-col-ico"><i class="fa <?= e($icon) ?>" aria-hidden="true"></i></span>
            <span class="pl-col-title">
                <b><?= e($label) ?></b>
                <em><span class="pl-col-n"><?= count($cards) ?></span> · <span class="pl-col-v"><?= e($short($sum)) ?></span></em>
            </span>
            <?php if ($prob > 0): ?><span class="pl-col-prob" title="Odds used for the weighted forecast"><?= (int)$prob ?>%</span><?php endif; ?>
        </header>
        <div class="pl-col-body">
        <?php foreach ($cards as $l):
            $vehicle = trim(($l['car_year'] ? $l['car_year'] . ' ' : '') . ($l['car_make'] ?? '') . ' ' . ($l['car_model'] ?? ''));
            if ($vehicle === '') $vehicle = trim((string)($l['interested_in'] ?? ''));
            [$fuText, $fuCls] = $when($l['fu_days']);
            $score = (int)($l['lead_score'] ?? 0);
            $band  = $score >= 70 ? 'good' : ($score >= 50 ? 'info' : ($score >= 35 ? 'warn' : 'mute'));
            $move  = $canEdit && in_array($k, $movableFrom, true);
            $wa    = $waNumber($l['phone'] ?? '');
            $bud   = (float)($l['budget'] ?? 0);
            $search = mb_strtolower(implode(' ', array_filter([$l['name'], $l['phone'], $vehicle, $l['agent_name'] ?? '', $sourceLabels[$l['source'] ?? ''] ?? ''])));
        ?>
            <article class="pl-card<?= $fuCls === 'late' ? ' is-late' : ($fuCls === 'today' ? ' is-today' : '') ?>"
                     draggable="<?= $move ? 'true' : 'false' ?>" data-id="<?= (int)$l['id'] ?>" data-stage="<?= e($k) ?>"
                     data-search="<?= e($search) ?>" data-late="<?= $fuCls === 'late' ? 1 : 0 ?>"
                     data-fu="<?= $l['fu_days'] === null ? 99999 : (int)$l['fu_days'] ?>" data-budget="<?= $bud ?>"
                     data-score="<?= $score ?>" data-age="<?= (int)$l['age_days'] ?>">
                <div class="pl-card-top">
                    <span class="pl-av"><?= e($initials($l['name'])) ?></span>
                    <span class="pl-card-id">
                        <a class="pl-card-link" href="<?= $b ?>/modules/crm/view_lead.php?id=<?= (int)$l['id'] ?>" draggable="false"><?= e($l['name']) ?></a>
                        <span class="pl-card-sub"><?= e($vehicle !== '' ? $vehicle : 'No vehicle chosen yet') ?></span>
                    </span>
                    <?php if ($score > 0): ?><span class="pl-score s-<?= $band ?>" title="Lead score"><?= $score ?></span><?php endif; ?>
                </div>
                <div class="pl-card-meta">
                    <?php if ($bud > 0): ?><span class="pl-tag money"><i class="fa fa-coins" aria-hidden="true"></i><?= e($short($bud)) ?></span><?php endif; ?>
                    <?php if ($fuText !== ''): ?><span class="pl-tag fu <?= $fuCls ?>" title="Follow-up <?= e(date('D j M', strtotime((string)$l['follow_up_date']))) ?>"><i class="fa fa-calendar" aria-hidden="true"></i><?= e($fuText) ?></span>
                    <?php else: ?><span class="pl-tag none"><i class="fa fa-calendar-xmark" aria-hidden="true"></i>No follow-up</span><?php endif; ?>
                    <span class="pl-tag age" title="Days since the lead came in"><i class="fa fa-clock" aria-hidden="true"></i><?= (int)$l['age_days'] ?>d</span>
                    <?php if (($l['reservation_status'] ?? '') === 'pending_approval'): ?><span class="pl-tag warn"><i class="fa fa-hourglass-half" aria-hidden="true"></i>Awaiting approval</span><?php endif; ?>
                </div>
                <div class="pl-card-foot">
                    <?php if (!$isAgent): ?>
                    <span class="pl-agent" title="Assigned to"><span class="pl-av sm"><?= e($initials($l['agent_name'] ?? '')) ?></span><?= e($l['agent_name'] ? explode(' ', trim((string)$l['agent_name']))[0] : 'Unassigned') ?></span>
                    <?php else: ?>
                    <span class="pl-agent"><?= e($sourceLabels[$l['source'] ?? ''] ?? '') ?></span>
                    <?php endif; ?>
                    <span class="pl-acts">
                        <?php if (!empty($l['phone'])): ?>
                        <a class="pl-act" href="tel:<?= e(preg_replace('/[^\d+]/', '', (string)$l['phone'])) ?>" title="Call <?= e($l['phone']) ?>" aria-label="Call <?= e($l['name']) ?>"><i class="fa fa-phone" aria-hidden="true"></i></a>
                        <?php endif; ?>
                        <?php if ($wa !== ''): ?>
                        <a class="pl-act wa" href="https://wa.me/<?= e($wa) ?>" target="_blank" rel="noopener" title="WhatsApp" aria-label="WhatsApp <?= e($l['name']) ?>"><i class="fab fa-whatsapp" aria-hidden="true"></i></a>
                        <?php endif; ?>
                        <?php if ($move): ?>
                        <details class="pl-move">
                            <summary class="pl-act" title="Move to another stage" aria-label="Move <?= e($l['name']) ?> to another stage"><i class="fa fa-arrow-right-arrow-left" aria-hidden="true"></i></summary>
                            <div class="pl-move-menu" role="menu">
                                <span class="pl-move-h">Move to</span>
                                <?php foreach ($droppable as $d): if ($d === $k) continue; ?>
                                <button type="button" role="menuitem" class="t-<?= e($columns[$d][2]) ?>" data-move="<?= e($d) ?>"><i aria-hidden="true"></i><?= e($columns[$d][0]) ?></button>
                                <?php endforeach; ?>
                            </div>
                        </details>
                        <?php endif; ?>
                    </span>
                </div>
            </article>
        <?php endforeach; ?>
            <div class="pl-col-empty"<?= $cards ? ' hidden' : '' ?>>
                <i class="fa <?= e($icon) ?>" aria-hidden="true"></i>
                <span><?= $drop ? 'Nothing here. Drag a lead in to re-rate it.' : 'Nothing here.' ?></span>
            </div>
        </div>
        <?php if (!in_array($k, $droppable, true) && !in_array($k, ['new'], true)): ?>
        <footer class="pl-col-foot"><i class="fa fa-circle-info" aria-hidden="true"></i>Set on the lead's page, with its steps</footer>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
</div>

<!-- ── Below the board ─────────────────────────────────────────────────── -->
<div class="wk-grid pl-lower">

    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-phone-volume" aria-hidden="true"></i>Due this week</h2>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= $b ?>/modules/crm/my_tasks.php">All follow-ups</a></div>
        </div>
        <div class="wk-panel-body">
            <?php if ($dueWeek): ?>
            <div class="pl-list">
            <?php foreach ($dueWeek as $f): [$t, $c] = $when($f['fu_days']); $col = $columns[$f['stage']] ?? ['—', '', 'mute']; ?>
                <a class="pl-row" href="<?= $b ?>/modules/crm/view_lead.php?id=<?= (int)$f['id'] ?>">
                    <span class="pl-when <?= $c ?>"><?= e($t) ?></span>
                    <span class="pl-row-main"><strong><?= e($f['name']) ?></strong>
                        <span><?= e(trim((string)($f['phone'] ?: $f['interested_in'] ?: '—'))) ?><?= !$isAgent && $f['agent_name'] ? ' · ' . e($f['agent_name']) : '' ?></span></span>
                    <span class="pl-stage-chip t-<?= e($col[2]) ?>"><?= e($col[0]) ?></span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-circle-check" aria-hidden="true"></i><div>Nobody is due a call this week.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <section class="wk-card wk-panel">
        <div class="wk-panel-head"><h2><i class="fa fa-wave-square" aria-hidden="true"></i><?= $isAgent ? 'My recent activity' : 'Recent activity' ?></h2></div>
        <div class="wk-panel-body">
            <?php if ($activity): ?>
            <div class="pl-list">
            <?php foreach ($activity as $a):
                [$ai, $at] = $activityIcons[$a['type']] ?? ['fa-note-sticky', 'mute'];
                $aiCls = str_starts_with($ai, 'fab ') ? $ai : 'fa ' . $ai; ?>
                <a class="pl-row" href="<?= $a['lead_id'] ? $b . '/modules/crm/view_lead.php?id=' . (int)$a['lead_id'] : '#' ?>">
                    <span class="pl-act-ico t-<?= $at ?>"><i class="<?= e($aiCls) ?>" aria-hidden="true"></i></span>
                    <span class="pl-row-main"><strong><?= e($a['lead_name'] ?: 'A lead') ?></strong>
                        <span><?= e(mb_strimwidth(trim((string)$a['summary']), 0, 80, '…')) ?></span></span>
                    <span class="pl-row-side"><?= e($a['by_name'] ? explode(' ', trim((string)$a['by_name']))[0] : '') ?><br><?= e(fmtDate($a['created_at'], 'j M, H:i')) ?></span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-wave-square" aria-hidden="true"></i><div>Nothing logged yet.</div></div>
            <?php endif; ?>
        </div>
    </section>

    <section class="wk-card wk-panel">
        <div class="wk-panel-head">
            <h2><i class="fa fa-flag-checkered" aria-hidden="true"></i>Closed, last 30 days</h2>
            <div class="wk-panel-tools"><a class="wk-link" href="<?= $b ?>/modules/delivered_cars/index.php">Delivered cars</a></div>
        </div>
        <div class="wk-panel-body">
            <?php if ($recentClosed): ?>
            <div class="pl-list">
            <?php foreach ($recentClosed as $c): $won = $c['stage'] === 'delivered'; ?>
                <a class="pl-row" href="<?= $b ?>/modules/crm/view_lead.php?id=<?= (int)$c['id'] ?>">
                    <span class="pl-act-ico t-<?= $won ? 'good' : 'bad' ?>"><i class="fa <?= $won ? 'fa-key' : 'fa-xmark' ?>" aria-hidden="true"></i></span>
                    <span class="pl-row-main"><strong><?= e($c['name']) ?></strong>
                        <span><?= $won ? 'Delivered' : 'Lost' . ($c['lost_reason'] ? ': ' . e(mb_strimwidth((string)$c['lost_reason'], 0, 48, '…')) : '') ?><?= !$isAgent && $c['agent'] ? ' · ' . e($c['agent']) : '' ?></span></span>
                    <span class="pl-row-side<?= $won ? ' good' : '' ?>"><?= (float)$c['budget'] > 0 ? e($short((float)$c['budget'])) : '' ?><br><?= e(fmtDate($c['closed_at'], 'j M')) ?></span>
                </a>
            <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="wk-empty"><i class="fa fa-flag-checkered" aria-hidden="true"></i><div>Nothing won or lost in the last 30 days.</div></div>
            <?php endif; ?>
        </div>
    </section>
</div>

</div><!-- /.pl -->

<script>
(function () {
    'use strict';
    var root  = document.getElementById('pl');
    var board = document.getElementById('plBoard');
    if (!root || !board) return;
    var MOVE_URL = '<?= $b ?>/modules/crm/api/move_stage.php';
    var CSRF = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function short(v) {
        var a = Math.abs(v);
        if (a >= 1e6) return 'KES ' + (Math.round(v / 1e5) / 10).toString().replace(/\.0$/, '') + 'M';
        if (a >= 1e3) return 'KES ' + Math.round(v / 1e3).toLocaleString() + 'K';
        return 'KES ' + Math.round(v).toLocaleString();
    }
    function cards(col) { return [].slice.call(col.querySelectorAll('.pl-card')); }
    function cols() { return [].slice.call(board.querySelectorAll('.pl-col')); }

    /* ── Totals: column heads, the mix bar and the weighted forecast follow
       whatever is on the board (after a move, or a filter). ───────────────── */
    function totals() {
        var all = 0, shown = 0, weighted = 0, value = 0;
        cols().forEach(function (col) {
            var list = cards(col), vis = 0, sum = 0, prob = (+col.getAttribute('data-prob') || 0) / 100;
            list.forEach(function (c) {
                var bud = +c.getAttribute('data-budget') || 0;
                all++; value += bud; weighted += bud * prob;
                if (!c.hidden) { vis++; sum += bud; }
            });
            shown += vis;
            col.querySelector('.pl-col-n').textContent = vis === list.length ? list.length : vis + ' of ' + list.length;
            col.querySelector('.pl-col-v').textContent = short(sum);
            var empty = col.querySelector('.pl-col-empty');
            if (empty) empty.hidden = vis > 0;
            var st = col.getAttribute('data-stage');
            var seg = root.querySelector('.pl-mix-seg[data-stage="' + st + '"]');
            if (seg) seg.style.flexGrow = list.length;
            var key = root.querySelector('.pl-mix-key a[data-stage="' + st + '"]');
            if (key) key.querySelector('.pl-key-n').textContent = list.length;
        });
        root.querySelectorAll('.pl-mix-key a').forEach(function (a) {
            var n = +a.querySelector('.pl-key-n').textContent || 0;
            a.querySelector('.pl-key-p').textContent = (all ? Math.round(n / all * 100) : 0) + '%';
        });
        var w = document.getElementById('plWeighted'); if (w) w.textContent = short(weighted);
        var v = document.getElementById('plValue');    if (v) v.textContent = short(value);
        var count = document.getElementById('plCount');
        if (count) count.textContent = shown === all ? '' : shown + ' of ' + all + ' leads shown';
    }

    /* ── Filter and order, on the page: nothing reloads ─────────────────── */
    var search = document.getElementById('plSearch'), late = document.getElementById('plLate'), sort = document.getElementById('plSort');
    function apply() {
        var term = (search.value || '').trim().toLowerCase();
        var onlyLate = late.getAttribute('aria-pressed') === 'true';
        board.querySelectorAll('.pl-card').forEach(function (c) {
            var ok = (!term || c.getAttribute('data-search').indexOf(term) !== -1)
                  && (!onlyLate || c.getAttribute('data-late') === '1');
            c.hidden = !ok;
        });
        totals();
    }
    function order() {
        var by = sort.value;
        var key = {
            fu:     function (c) { return +c.getAttribute('data-fu'); },
            budget: function (c) { return -(+c.getAttribute('data-budget')); },
            score:  function (c) { return -(+c.getAttribute('data-score')); },
            'new':  function (c) { return +c.getAttribute('data-age'); }
        }[by];
        cols().forEach(function (col) {
            var body = col.querySelector('.pl-col-body'), empty = col.querySelector('.pl-col-empty');
            cards(col).sort(function (a, b) { return key(a) - key(b); })
                      .forEach(function (c) { body.insertBefore(c, empty); });
        });
    }
    search.addEventListener('input', apply);
    late.addEventListener('click', function () {
        late.setAttribute('aria-pressed', late.getAttribute('aria-pressed') === 'true' ? 'false' : 'true');
        apply();
    });
    sort.addEventListener('change', order);

    /* ── Moving a card: by dragging, or from its own menu ───────────────── */
    function move(card, toStage) {
        var from = card.parentNode, fromStage = card.getAttribute('data-stage');
        var col = board.querySelector('.pl-col[data-stage="' + toStage + '"]');
        if (!col || toStage === fromStage) return;
        var body = col.querySelector('.pl-col-body');
        body.insertBefore(card, body.firstChild);         // optimistic: the board answers at once
        card.setAttribute('data-stage', toStage);
        card.classList.add('just-moved');
        setTimeout(function () { card.classList.remove('just-moved'); }, 900);
        totals();
        var fd = new FormData();
        fd.append('lead_id', card.getAttribute('data-id'));
        fd.append('stage', toStage);
        fd.append('csrf_token', CSRF);
        fetch(MOVE_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Unexpected answer from the server.' }; }); })
            .then(function (d) {
                if (!d.ok) throw new Error(d.error || 'The lead could not be moved.');
                rebuildMenu(card, toStage);
                // showToast writes HTML, so a customer's name goes in escaped.
                if (window.showToast) window.showToast(esc(card.querySelector('.pl-card-link').textContent) + ' is now ' + esc(d.label) + '.', 'success');
            })
            .catch(function (err) {
                // Put it back where it was, and say why.
                from.insertBefore(card, from.querySelector('.pl-col-empty'));
                card.setAttribute('data-stage', fromStage);
                totals();
                if (window.showToast) window.showToast(esc(err.message), 'error', 6000); else alert(err.message);
            });
    }
    /* The card's own "Move to" menu lists the other two temperatures. */
    var LABELS = { hot: 'Hot', lukewarm: 'Lukewarm', cold: 'Cold' };
    var TONES  = { hot: 'critical', lukewarm: 'warn', cold: 'sky' };
    function rebuildMenu(card, stage) {
        var menu = card.querySelector('.pl-move-menu');
        if (!menu) return;
        var details = menu.parentNode; details.open = false;
        var html = '<span class="pl-move-h">Move to</span>';
        Object.keys(LABELS).forEach(function (s) {
            if (s !== stage) html += '<button type="button" role="menuitem" class="t-' + TONES[s] + '" data-move="' + s + '"><i aria-hidden="true"></i>' + LABELS[s] + '</button>';
        });
        menu.innerHTML = html;
    }
    board.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-move]');
        if (!btn) return;
        e.preventDefault();
        move(btn.closest('.pl-card'), btn.getAttribute('data-move'));
    });
    // Only one menu open at a time, and a click elsewhere closes it.
    document.addEventListener('click', function (e) {
        board.querySelectorAll('.pl-move[open]').forEach(function (d) { if (!d.contains(e.target)) d.open = false; });
    });
    // An open menu lifts its card above the next one, which would otherwise
    // be painted over it. "toggle" does not bubble, so this listens on the way down.
    board.addEventListener('toggle', function (e) {
        var d = e.target;
        if (!d.classList || !d.classList.contains('pl-move')) return;
        var card = d.closest('.pl-card');
        if (card) card.classList.toggle('menu-open', d.open);
    }, true);
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') board.querySelectorAll('.pl-move[open]').forEach(function (d) { d.open = false; });
    });

    var dragged = null;
    board.addEventListener('dragstart', function (e) {
        var card = e.target.closest && e.target.closest('.pl-card[draggable="true"]');
        if (!card) return;
        dragged = card;
        card.classList.add('dragging');
        board.classList.add('is-dragging');
        e.dataTransfer.effectAllowed = 'move';
        try { e.dataTransfer.setData('text/plain', card.getAttribute('data-id')); } catch (_) {}
    });
    board.addEventListener('dragend', function () {
        if (dragged) dragged.classList.remove('dragging');
        dragged = null;
        board.classList.remove('is-dragging');
        board.querySelectorAll('.pl-col.over').forEach(function (c) { c.classList.remove('over'); });
    });
    board.addEventListener('dragover', function (e) {
        var col = e.target.closest && e.target.closest('.pl-col.droppable');
        if (!dragged || !col || col.getAttribute('data-stage') === dragged.getAttribute('data-stage')) return;
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
        board.querySelectorAll('.pl-col.over').forEach(function (c) { if (c !== col) c.classList.remove('over'); });
        col.classList.add('over');
    });
    board.addEventListener('dragleave', function (e) {
        var col = e.target.closest && e.target.closest('.pl-col');
        if (col && !col.contains(e.relatedTarget)) col.classList.remove('over');
    });
    board.addEventListener('drop', function (e) {
        var col = e.target.closest && e.target.closest('.pl-col.droppable');
        if (!dragged || !col) return;
        e.preventDefault();
        col.classList.remove('over');
        move(dragged, col.getAttribute('data-stage'));
    });

    totals();
}());
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
