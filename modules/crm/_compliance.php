<?php
/**
 * Customer Relations compliance: keeping the agents active on the system.
 *
 * The rules, in one place so the warnings, the dashboard, the report and the
 * e-mail all agree:
 *
 *  - Every Customer Relations agent enters at least TARGET leads a week (ten
 *    unless an administrator sets otherwise). A lead counts for the agent who
 *    typed it in (crm_leads.created_by), not whoever it was later given to:
 *    the website and the visitors book create leads too, and an agent handed
 *    one has not done the data entry this is about. Leads from before
 *    created_by was recorded count for their assignee.
 *  - A lead goes inactive when it is still open and nothing has been logged
 *    on it for INACTIVE days (three unless set otherwise).
 *  - The target is fair to the time somebody actually had: an agent on
 *    approved leave, or who joined part-way through, is held to the share of
 *    the six working days (Monday to Saturday) they were there for.
 *
 * What it does with them:
 *
 *  - Every working day each agent who is behind on the last seven days, has
 *    inactive leads, or has let follow-ups pass their date (the proactive
 *    follow-up that did not happen) gets a warning: recorded (crm_compliance_warnings),
 *    sent as a notification, shown as a red bar on every CRM page and as a
 *    pop-up the first time they open the system that day, which they have to
 *    acknowledge. The acknowledgement is recorded.
 *  - Every Monday, last week's report (Monday to Sunday) goes to the general
 *    manager and the administrators (by role, whoever holds it) and anybody
 *    else named in the settings, as a
 *    notification and an e-mail, with the agents below target in a red list.
 *    Each agent is told their own result.
 *
 * Both runs are claimed in crm_compliance_runs, one row per day or week, so
 * they happen once however they are started: by scripts/cron/crm_compliance.php
 * on a schedule, or by the first person to open the system that day
 * (api/compliance_tick.php, called from footer.php).
 *
 * Dates come from the database, which runs on Nairobi time.
 */

if (!function_exists('crmcSettings')) {

/** The two numbers an administrator can change. */
function crmcSettings(): array
{
    $db = getDB();
    $get = static function (string $k, string $def) use ($db): string {
        try {
            $st = $db->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
            $st->execute([$k]);
            $v = $st->fetchColumn();
            return $v === false || $v === null || $v === '' ? $def : (string)$v;
        } catch (\Throwable $e) { return $def; }
    };
    return [
        'target'   => max(1, min(200, (int)$get('crm_cr_weekly_target', '10'))),
        'inactive' => max(1, min(30, (int)$get('crm_cr_inactive_days', '3'))),
    ];
}

/** Who may read the report, and who may change its settings. */
function crmcCanView(): bool   { return hasRole(['general_manager', 'sales_manager']); }
function crmcCanManage(): bool { return in_array(authRole(), ['super_admin', 'admin', 'general_manager'], true); }

function crmcEnsureSchema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    foreach ([
        "CREATE TABLE IF NOT EXISTS crm_compliance_runs (
            job        VARCHAR(30)  NOT NULL,
            period_key VARCHAR(20)  NOT NULL,
            ran_at     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            summary    VARCHAR(500) NULL,
            PRIMARY KEY (job, period_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS crm_compliance_warnings (
            id              INT AUTO_INCREMENT PRIMARY KEY,
            user_id         INT          NOT NULL,
            kind            VARCHAR(20)  NOT NULL,
            period_key      VARCHAR(20)  NOT NULL,
            leads_added     INT          NOT NULL DEFAULT 0,
            target          INT          NOT NULL DEFAULT 0,
            inactive_leads  INT          NOT NULL DEFAULT 0,
            overdue         INT          NOT NULL DEFAULT 0,
            message         VARCHAR(500) NOT NULL,
            acknowledged_at DATETIME     NULL,
            created_at      TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_crmcw (user_id, kind, period_key),
            KEY idx_crmcw_user (user_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS crm_compliance_weeks (
            week_start     DATE       NOT NULL,
            user_id        INT        NOT NULL,
            leads_added    INT        NOT NULL DEFAULT 0,
            target         INT        NOT NULL DEFAULT 0,
            activities     INT        NOT NULL DEFAULT 0,
            contacted      INT        NOT NULL DEFAULT 0,
            delivered      INT        NOT NULL DEFAULT 0,
            overdue        INT        NOT NULL DEFAULT 0,
            inactive_leads INT        NOT NULL DEFAULT 0,
            met            TINYINT(1) NOT NULL DEFAULT 0,
            created_at     TIMESTAMP  DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (week_start, user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ] as $sql) {
        try { $db->exec($sql); } catch (\Throwable $e) { error_log('crm compliance schema: ' . $e->getMessage()); }
    }
    // Who typed each lead in, and from when that has been recorded.
    if (crmcSince($db, false) === '') {
        try { $db->exec("ALTER TABLE crm_leads ADD COLUMN created_by INT NULL DEFAULT NULL"); } catch (\Throwable $_) {}
        try { $db->exec("ALTER TABLE crm_leads ADD INDEX idx_crm_leads_created_by (created_by)"); } catch (\Throwable $_) {}
        try {
            $db->prepare("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('crm_created_by_since', NOW())")->execute();
        } catch (\Throwable $_) {}
        crmcSince($db, true);
    }
}

/** When crm_leads.created_by started being filled in ('' if it has not). */
function crmcSince(PDO $db, bool $reload = false): string
{
    static $since = null;
    if ($since !== null && !$reload) return $since;
    try {
        $st = $db->query("SELECT setting_value FROM settings WHERE setting_key = 'crm_created_by_since'");
        $since = (string)($st->fetchColumn() ?: '');
    } catch (\Throwable $e) { $since = ''; }
    return $since;
}

/** Records who typed a lead in. Called by every form a person enters leads through. */
function crmcStampCreatedBy(PDO $db, int $leadId): void
{
    $me = authUser();
    if (!$me || $leadId <= 0) return;
    crmcEnsureSchema($db);
    try {
        $db->prepare("UPDATE crm_leads SET created_by = ? WHERE id = ? AND created_by IS NULL")->execute([(int)$me['id'], $leadId]);
    } catch (\Throwable $e) { error_log('crmcStampCreatedBy: ' . $e->getMessage()); }
    // The agent's red bar counts again on their next page, with this lead in it.
    unset($_SESSION['crmc_banner']);
}

/** The day, the week, as the database sees them. */
function crmcClock(PDO $db): array
{
    try {
        $r = $db->query("SELECT NOW() AS now, CURDATE() AS today,
                                DATE_SUB(CURDATE(), INTERVAL WEEKDAY(CURDATE()) DAY) AS monday,
                                DAYOFWEEK(CURDATE()) AS dow")->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        $r = ['now' => date('Y-m-d H:i:s'), 'today' => date('Y-m-d'), 'monday' => date('Y-m-d', strtotime('monday this week')), 'dow' => (int)date('w') + 1];
    }
    return ['now' => (string)$r['now'], 'today' => (string)$r['today'], 'monday' => (string)$r['monday'], 'sunday' => (int)$r['dow'] === 1];
}

/** The Customer Relations agents. */
function crmcAgents(PDO $db): array
{
    foreach (["SELECT id, name, email, created_at FROM users WHERE role = 'customer_relations' AND status = 'active' ORDER BY name",
              "SELECT id, name, email, NULL AS created_at FROM users WHERE role = 'customer_relations' AND status = 'active' ORDER BY name"] as $sql) {
        try { return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC); } catch (\Throwable $e) {}
    }
    return [];
}

/** Working days (Monday to Saturday) from $from to $to, both dates included. */
function crmcWorkingDays(string $from, string $to): array
{
    $days = [];
    for ($t = strtotime($from); $t <= strtotime($to); $t += 86400) {
        if ((int)date('w', $t) !== 0) $days[] = date('Y-m-d', $t);
    }
    return $days;
}

/**
 * The target an agent is held to between two dates: the weekly target, scaled
 * to the working days they were there for. 0 means none at all (on leave the
 * whole time, or not yet with us).
 */
function crmcTargetFor(PDO $db, array $agent, string $from, string $to, int $weekly, bool $capWeek = true): array
{
    // $capWeek false: a longer stretch (a month, a quarter) is held to the
    // weekly target for every six working days in it, not to one week's.
    $days = crmcWorkingDays($from, $to);
    $base = count($days);
    if ($base === 0) return ['target' => 0, 'leave' => 0];
    $joined = !empty($agent['created_at']) ? substr((string)$agent['created_at'], 0, 10) : '';
    $leave = [];
    try {
        $st = $db->prepare("SELECT start_date, end_date FROM leave_requests
                             WHERE staff_type = 'user' AND staff_id = ? AND status = 'approved'
                               AND start_date <= ? AND end_date >= ?");
        $st->execute([(int)$agent['id'], $to, $from]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
            foreach (crmcWorkingDays(max($from, (string)$l['start_date']), min($to, (string)$l['end_date'])) as $d) $leave[$d] = true;
        }
    } catch (\Throwable $e) {}
    $there = 0;
    foreach ($days as $d) {
        if (isset($leave[$d])) continue;
        if ($joined !== '' && $d < $joined) continue;
        $there++;
    }
    // The full week is six working days; the rolling seven days are six too.
    return ['target' => $there <= 0 ? 0 : (int)ceil($weekly * ($capWeek ? min($there, 6) : $there) / 6), 'leave' => count($leave)];
}

/**
 * What a set of agents did between two moments: leads entered, activities
 * logged, leads contacted, cars delivered. [agent id => [...]].
 */
function crmcWindowStats(PDO $db, array $ids, string $from, string $to): array
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    $out = [];
    foreach ($ids as $id) $out[$id] = ['added' => 0, 'activities' => 0, 'contacted' => 0, 'delivered' => 0, 'last_lead' => null];
    if (!$ids) return $out;
    $in = implode(',', $ids);
    $since = crmcSince($db) ?: '9999-12-31';
    try {
        $st = $db->prepare("SELECT agent, COUNT(*) AS n, MAX(created_at) AS last_at FROM (
                                SELECT CASE WHEN l.created_by IS NOT NULL THEN l.created_by
                                            WHEN l.created_at < ? THEN l.assigned_to END AS agent, l.created_at
                                  FROM crm_leads l
                                 WHERE l.created_at >= ? AND l.created_at < ?
                            ) x WHERE agent IN ($in) GROUP BY agent");
        $st->execute([$since, $from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['agent']]['added'] = (int)$r['n'];
            $out[(int)$r['agent']]['last_lead'] = $r['last_at'];
        }
    } catch (\Throwable $e) { error_log('crmcWindowStats leads: ' . $e->getMessage()); }
    try {
        $st = $db->prepare("SELECT created_by, COUNT(*) AS n, COUNT(DISTINCT lead_id) AS leads
                              FROM crm_activities
                             WHERE created_by IN ($in) AND created_at >= ? AND created_at < ?
                          GROUP BY created_by");
        $st->execute([$from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['created_by']]['activities'] = (int)$r['n'];
            $out[(int)$r['created_by']]['contacted']  = (int)$r['leads'];
        }
    } catch (\Throwable $e) { error_log('crmcWindowStats activities: ' . $e->getMessage()); }
    try {
        $st = $db->prepare("SELECT assigned_to, COUNT(*) AS n FROM crm_leads
                             WHERE assigned_to IN ($in) AND delivered_at >= ? AND delivered_at < ?
                          GROUP BY assigned_to");
        $st->execute([$from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['assigned_to']]['delivered'] = (int)$r['n'];
    } catch (\Throwable $e) { /* no delivered_at on this database yet */ }
    return $out;
}

/** Where a set of agents' leads stand right now. [agent id => [...]]. */
function crmcNowStats(PDO $db, array $ids, int $inactiveDays): array
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    $out = [];
    foreach ($ids as $id) $out[$id] = ['open' => 0, 'overdue' => 0, 'inactive' => 0, 'last_activity' => null];
    if (!$ids) return $out;
    $in = implode(',', $ids);
    try {
        foreach ($db->query("SELECT assigned_to, COUNT(*) AS open_n,
                                    SUM(follow_up_date IS NOT NULL AND follow_up_date < CURDATE()) AS overdue_n
                               FROM crm_leads
                              WHERE assigned_to IN ($in) AND stage NOT IN ('lost','delivered')
                           GROUP BY assigned_to")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['assigned_to']]['open']    = (int)$r['open_n'];
            $out[(int)$r['assigned_to']]['overdue'] = (int)$r['overdue_n'];
        }
    } catch (\Throwable $e) {}
    try {
        $st = $db->prepare("SELECT l.assigned_to, COUNT(*) AS n FROM crm_leads l
                             WHERE l.assigned_to IN ($in) AND l.stage NOT IN ('lost','delivered')
                               AND l.created_at < DATE_SUB(NOW(), INTERVAL ? DAY)
                               AND NOT EXISTS (SELECT 1 FROM crm_activities a
                                                WHERE a.lead_id = l.id AND a.created_by IS NOT NULL
                                                  AND a.created_at >= DATE_SUB(NOW(), INTERVAL ? DAY))
                          GROUP BY l.assigned_to");
        $st->execute([$inactiveDays, $inactiveDays]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['assigned_to']]['inactive'] = (int)$r['n'];
    } catch (\Throwable $e) {}
    try {
        foreach ($db->query("SELECT created_by, MAX(created_at) AS last_at FROM crm_activities
                              WHERE created_by IN ($in) GROUP BY created_by")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['created_by']]['last_activity'] = $r['last_at'];
        }
    } catch (\Throwable $e) {}
    return $out;
}

/** An agent's inactive leads, the longest-silent first. */
function crmcInactiveLeads(PDO $db, int $uid, int $inactiveDays, int $limit = 8): array
{
    try {
        $st = $db->prepare("SELECT l.id, l.name, l.stage, l.phone,
                                   DATEDIFF(CURDATE(), DATE(COALESCE((SELECT MAX(a.created_at) FROM crm_activities a WHERE a.lead_id = l.id AND a.created_by IS NOT NULL), l.created_at))) AS silent_days
                              FROM crm_leads l
                             WHERE l.assigned_to = ? AND l.stage NOT IN ('lost','delivered')
                               AND l.created_at < DATE_SUB(NOW(), INTERVAL ? DAY)
                               AND NOT EXISTS (SELECT 1 FROM crm_activities a
                                                WHERE a.lead_id = l.id AND a.created_by IS NOT NULL
                                                  AND a.created_at >= DATE_SUB(NOW(), INTERVAL ? DAY))
                          ORDER BY silent_days DESC, l.id ASC
                             LIMIT " . max(1, min(50, $limit)));
        $st->execute([$uid, $inactiveDays, $inactiveDays]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) { return []; }
}

/**
 * One agent's standing: the last seven days against their target, this
 * calendar week so far, their inactive and overdue leads, last week's result.
 */
function crmcAgentStatus(PDO $db, array $agent): array
{
    crmcEnsureSchema($db);
    $S   = crmcSettings();
    $C   = crmcClock($db);
    $uid = (int)$agent['id'];

    $from7  = date('Y-m-d', strtotime($C['today'] . ' -6 days'));
    $roll   = crmcWindowStats($db, [$uid], $from7 . ' 00:00:00', $C['now'])[$uid];
    $t7     = crmcTargetFor($db, $agent, $from7, $C['today'], $S['target']);
    $week   = crmcWindowStats($db, [$uid], $C['monday'] . ' 00:00:00', $C['now'])[$uid];
    $sunday = date('Y-m-d', strtotime($C['monday'] . ' +6 days'));
    $tW     = crmcTargetFor($db, $agent, $C['monday'], $sunday, $S['target']);
    $now    = crmcNowStats($db, [$uid], $S['inactive'])[$uid];
    $left   = count(crmcWorkingDays(date('Y-m-d', strtotime($C['today'] . ' +1 day')), $sunday));

    $onLeave = false;
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM leave_requests WHERE staff_type = 'user' AND staff_id = ? AND status = 'approved'
                             AND start_date <= CURDATE() AND end_date >= CURDATE()");
        $st->execute([$uid]);
        $onLeave = (int)$st->fetchColumn() > 0;
    } catch (\Throwable $e) {}

    $lastWeek = null;
    try {
        $st = $db->prepare("SELECT leads_added, target, met FROM crm_compliance_weeks WHERE week_start = ? AND user_id = ?");
        $st->execute([date('Y-m-d', strtotime($C['monday'] . ' -7 days')), $uid]);
        $lastWeek = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) {}

    $warnings = 0;
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM crm_compliance_warnings WHERE user_id = ? AND created_at >= ?");
        $st->execute([$uid, $C['monday'] . ' 00:00:00']);
        $warnings = (int)$st->fetchColumn();
    } catch (\Throwable $e) {}

    return [
        'target_weekly' => $S['target'],
        'inactive_days' => $S['inactive'],
        'added7'   => $roll['added'],
        'target7'  => $t7['target'],
        'short7'   => max(0, $t7['target'] - $roll['added']),
        'weekAdded'  => $week['added'],
        'weekTarget' => $tW['target'],
        'weekShort'  => max(0, $tW['target'] - $week['added']),
        'daysLeft'   => $left,
        'activities7'=> $roll['activities'],
        'inactive'   => $now['inactive'],
        'overdue'    => $now['overdue'],
        'open'       => $now['open'],
        'lastActivity' => $now['last_activity'],
        'onLeave'    => $onLeave,
        'lastWeek'   => $lastWeek,
        'warnings'   => $warnings,
        'behind'     => !$onLeave && ($roll['added'] < $t7['target'] || $now['inactive'] > 0 || $now['overdue'] > 0),
    ];
}

/** Takes a run for a period; true only for the first caller. */
function crmcClaim(PDO $db, string $job, string $key): bool
{
    try {
        $st = $db->prepare("INSERT IGNORE INTO crm_compliance_runs (job, period_key) VALUES (?, ?)");
        $st->execute([$job, $key]);
        return $st->rowCount() === 1;
    } catch (\Throwable $e) { return false; }
}

/**
 * Today's warnings for one agent, if they are behind. Idempotent: each kind is
 * recorded and sent once a day. Returns the kinds newly issued.
 */
function crmcDailyFor(PDO $db, array $agent, ?array $status = null): array
{
    require_once BASE_PATH . '/includes/notifications.php';
    $C = crmcClock($db);
    if ($C['sunday']) return [];
    $s = $status ?? crmcAgentStatus($db, $agent);
    if ($s['onLeave']) return [];
    $uid = (int)$agent['id'];
    $issued = [];
    $put = static function (string $kind, string $msg) use ($db, $uid, $C, $s): bool {
        try {
            $st = $db->prepare("INSERT IGNORE INTO crm_compliance_warnings
                                    (user_id, kind, period_key, leads_added, target, inactive_leads, overdue, message)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $st->execute([$uid, $kind, $C['today'], $s['added7'], $s['target7'], $s['inactive'], $s['overdue'], mb_substr($msg, 0, 500)]);
            return $st->rowCount() === 1;
        } catch (\Throwable $e) { return false; }
    };
    if ($s['target7'] > 0 && $s['added7'] < $s['target7']) {
        $msg = 'You have entered ' . $s['added7'] . ' of ' . $s['target7'] . ' leads in the last 7 days. Add '
             . $s['short7'] . ' more to reach the weekly target. Leads entered are reported to management every Monday.';
        if ($put('volume', $msg)) {
            createNotification($uid, 'warning', 'Lead target: ' . $s['added7'] . ' of ' . $s['target7'] . ' this week', $msg,
                BASE_URL . '/modules/crm/add_lead.php');
            $issued[] = 'volume';
        }
    }
    if ($s['inactive'] > 0) {
        $msg = $s['inactive'] . ' of your leads ' . ($s['inactive'] === 1 ? 'has' : 'have') . ' had no call, message or note for '
             . $s['inactive_days'] . ' days or more. Contact them and log it on each lead.';
        if ($put('inactive', $msg)) {
            createNotification($uid, 'warning', $s['inactive'] . ' inactive lead' . ($s['inactive'] === 1 ? '' : 's') . ' need a follow-up', $msg,
                BASE_URL . '/modules/crm/my_dashboard.php#cmp');
            $issued[] = 'inactive';
        }
    }
    // Follow-ups the agent set and let pass: the proactive follow-up that did
    // not happen.
    if ($s['overdue'] > 0) {
        $msg = $s['overdue'] . ' follow-up' . ($s['overdue'] === 1 ? ' is' : 's are') . ' past the date you set. '
             . 'Call each customer, log the call on the lead and set the next date.';
        if ($put('overdue', $msg)) {
            createNotification($uid, 'warning', $s['overdue'] . ' overdue follow-up' . ($s['overdue'] === 1 ? '' : 's'), $msg,
                BASE_URL . '/modules/crm/my_tasks.php?tab=overdue');
            $issued[] = 'overdue';
        }
    }
    return $issued;
}

/** The daily run: every agent's warnings, once per working day. */
function crmcDailyRun(PDO $db): ?array
{
    crmcEnsureSchema($db);
    $C = crmcClock($db);
    if ($C['sunday'] || !crmcClaim($db, 'daily', $C['today'])) return null;
    $volume = 0; $inactive = 0; $overdue = 0; $agents = crmcAgents($db);
    foreach ($agents as $a) {
        $k = crmcDailyFor($db, $a);
        $volume   += in_array('volume', $k, true) ? 1 : 0;
        $inactive += in_array('inactive', $k, true) ? 1 : 0;
        $overdue  += in_array('overdue', $k, true) ? 1 : 0;
    }
    $sum = count($agents) . ' agents checked; ' . $volume . ' behind on leads, ' . $inactive . ' with inactive leads, '
         . $overdue . ' with overdue follow-ups.';
    // Housekeeping while we are here: time-on-system sessions past keeping.
    require_once BASE_PATH . '/includes/presence.php';
    presencePrune($db);
    try { $db->prepare("UPDATE crm_compliance_runs SET summary = ? WHERE job = 'daily' AND period_key = ?")->execute([$sum, $C['today']]); } catch (\Throwable $e) {}
    return ['agents' => count($agents), 'volume' => $volume, 'inactive' => $inactive, 'overdue' => $overdue];
}

/**
 * A week's report: every agent's figures from Monday $weekStart to the Sunday
 * after it (or to now, for the week under way), worst first.
 */
function crmcWeekReport(PDO $db, string $weekStart): array
{
    crmcEnsureSchema($db);
    $S = crmcSettings();
    $C = crmcClock($db);
    $start   = date('Y-m-d', strtotime($weekStart));
    $sunday  = date('Y-m-d', strtotime($start . ' +6 days'));
    $current = $start === $C['monday'];
    $endAt   = $current ? $C['now'] : date('Y-m-d', strtotime($sunday . ' +1 day')) . ' 00:00:00';
    $agents  = crmcAgents($db);
    $ids     = array_map(static fn($a) => (int)$a['id'], $agents);
    $win     = crmcWindowStats($db, $ids, $start . ' 00:00:00', $endAt);
    $now     = crmcNowStats($db, $ids, $S['inactive']);

    $warn = [];
    if ($ids) {
        try {
            $st = $db->prepare("SELECT user_id, COUNT(*) AS n FROM crm_compliance_warnings
                                 WHERE user_id IN (" . implode(',', $ids) . ") AND created_at >= ? AND created_at < ?
                              GROUP BY user_id");
            $st->execute([$start . ' 00:00:00', $endAt]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $warn[(int)$r['user_id']] = (int)$r['n'];
        } catch (\Throwable $e) {}
    }

    $rows = [];
    foreach ($agents as $a) {
        $id = (int)$a['id'];
        $t  = crmcTargetFor($db, $a, $start, $sunday, $S['target']);
        $w  = $win[$id];
        $rows[] = [
            'id' => $id, 'name' => (string)$a['name'], 'email' => (string)($a['email'] ?? ''),
            'added' => $w['added'], 'target' => $t['target'], 'leave' => $t['leave'],
            'short' => max(0, $t['target'] - $w['added']),
            'met'   => $t['target'] === 0 || $w['added'] >= $t['target'],
            'activities' => $w['activities'], 'contacted' => $w['contacted'], 'delivered' => $w['delivered'],
            'overdue' => $now[$id]['overdue'], 'inactive' => $now[$id]['inactive'], 'open' => $now[$id]['open'],
            'last_activity' => $now[$id]['last_activity'], 'last_lead' => $w['last_lead'],
            'warnings' => $warn[$id] ?? 0,
        ];
    }
    usort($rows, static fn($x, $y) => [$x['met'], $x['added'] - $x['target'], $x['name']] <=> [$y['met'], $y['added'] - $y['target'], $y['name']]);
    $red = array_values(array_filter($rows, static fn($r) => !$r['met']));

    return [
        'start' => $start, 'end' => $sunday, 'current' => $current,
        'label' => date('j M', strtotime($start)) . ' – ' . date('j M Y', strtotime($sunday)),
        'target' => $S['target'], 'inactive_days' => $S['inactive'],
        'rows' => $rows, 'red' => $red,
        'totals' => [
            'agents' => count($rows),
            'met' => count($rows) - count($red),
            'added' => array_sum(array_column($rows, 'added')),
            'target' => array_sum(array_column($rows, 'target')),
            'activities' => array_sum(array_column($rows, 'activities')),
            'inactive' => array_sum(array_column($rows, 'inactive')),
            'overdue' => array_sum(array_column($rows, 'overdue')),
            'delivered' => array_sum(array_column($rows, 'delivered')),
        ],
    ];
}

/**
 * Anybody else named in the report's settings to receive it. The general
 * manager and the administrators get it by their role, whoever holds it, so
 * this starts empty.
 */
function crmcExtraRecipientIds(PDO $db): array
{
    try {
        $st = $db->query("SELECT setting_value FROM settings WHERE setting_key = 'crm_cr_report_recipients'");
        $raw = $st->fetchColumn();
        return array_values(array_filter(array_map('intval', explode(',', (string)($raw ?: '')))));
    } catch (\Throwable $e) { return []; }
}

/** Everybody the weekly report goes to: the GM, the administrators, the named. */
function crmcRecipients(PDO $db): array
{
    $extra = crmcExtraRecipientIds($db);
    try {
        $sql = "SELECT id, name, email, role FROM users
                 WHERE status = 'active' AND (role IN ('super_admin','admin','general_manager')"
             . ($extra ? ' OR id IN (' . implode(',', $extra) . ')' : '') . ")
              ORDER BY FIELD(role,'general_manager','super_admin','admin'), name";
        return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) { return []; }
}

/** The report as an e-mail body. */
function crmcReportEmail(array $R): string
{
    $h  = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $T  = $R['totals'];
    $url = rtrim(BASE_URL, '/') . '/modules/crm/compliance.php?w=' . urlencode($R['start']);
    $out  = '<p style="margin:0 0 14px;color:#334155">Week of <b>' . $h($R['label']) . '</b>. Each Customer Relations agent is expected to enter at least <b>'
          . (int)$R['target'] . ' leads</b> a week.</p>';
    if (!empty($R['baseline'])) {
        $out .= '<p style="margin:0 0 14px;padding:10px 12px;border-radius:8px;background:#fffbeb;color:#92400e;font-size:13px">'
              . 'This week ended before the lead target was introduced, so it is a baseline: agents were not warned for it. '
              . 'From this week on, every agent below target is warned daily and named here.</p>';
    }
    $out .= '<table class="data"><tr>'
          . '<td style="text-align:center"><div style="font-size:22px;font-weight:800;color:#16a34a">' . (int)$T['met'] . ' / ' . (int)$T['agents'] . '</div><div style="font-size:11px;color:#64748b">agents on target</div></td>'
          . '<td style="text-align:center"><div style="font-size:22px;font-weight:800;color:#0f172a">' . (int)$T['added'] . ' / ' . (int)$T['target'] . '</div><div style="font-size:11px;color:#64748b">leads entered</div></td>'
          . '<td style="text-align:center"><div style="font-size:22px;font-weight:800;color:#0f172a">' . (int)$T['activities'] . '</div><div style="font-size:11px;color:#64748b">activities logged</div></td>'
          . '<td style="text-align:center"><div style="font-size:22px;font-weight:800;color:#dc2626">' . (int)$T['inactive'] . '</div><div style="font-size:11px;color:#64748b">inactive leads now</div></td>'
          . '</tr></table>';
    if ($R['red']) {
        $out .= '<div style="margin:18px 0 8px;padding:12px 14px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca">'
              . '<div style="font-weight:800;color:#b91c1c;margin-bottom:6px">Red list: below the lead target</div>';
        foreach ($R['red'] as $r) {
            $out .= '<div style="color:#7f1d1d;font-size:13px;padding:2px 0"><b>' . $h($r['name']) . '</b>: ' . (int)$r['added'] . ' of ' . (int)$r['target']
                  . ' leads (' . (int)$r['short'] . ' short), ' . (int)$r['activities'] . ' activities, ' . (int)$r['inactive'] . ' inactive leads'
                  . ($r['warnings'] ? ', ' . (int)$r['warnings'] . ' warnings this week' : '') . '</div>';
        }
        $out .= '</div>';
    } else {
        $out .= '<div style="margin:18px 0 8px;padding:12px 14px;border-radius:10px;background:#f0fdf4;border:1px solid #bbf7d0;color:#166534;font-weight:700">Every agent met the lead target.</div>';
    }
    $out .= '<table class="data"><tr><th>Agent</th><th style="text-align:right">Leads</th><th style="text-align:right">Activities</th>'
          . '<th style="text-align:right">Contacted</th><th style="text-align:right">Delivered</th><th style="text-align:right">Overdue</th><th style="text-align:right">Inactive</th></tr>';
    foreach ($R['rows'] as $r) {
        $c = $r['met'] ? '#166534' : '#b91c1c';
        $out .= '<tr' . ($r['met'] ? '' : ' style="background:#fef2f2"') . '><td><b style="color:' . $c . '">' . $h($r['name']) . '</b>'
              . ($r['leave'] ? '<br><span style="font-size:11px;color:#64748b">' . (int)$r['leave'] . ' day(s) on leave</span>' : '') . '</td>'
              . '<td style="text-align:right;color:' . $c . ';font-weight:700">' . (int)$r['added'] . ' / ' . (int)$r['target'] . '</td>'
              . '<td style="text-align:right">' . (int)$r['activities'] . '</td><td style="text-align:right">' . (int)$r['contacted'] . '</td>'
              . '<td style="text-align:right">' . (int)$r['delivered'] . '</td><td style="text-align:right">' . (int)$r['overdue'] . '</td>'
              . '<td style="text-align:right">' . (int)$r['inactive'] . '</td></tr>';
    }
    $out .= '</table><a class="btn" href="' . $h($url) . '">Open the full report</a>';
    return $out;
}

/**
 * Sends a week's report: a notification to every recipient, and an e-mail to
 * those with an address. Returns [notified, emailed, failed].
 */
function crmcSendReport(PDO $db, array $R): array
{
    require_once BASE_PATH . '/includes/notifications.php';
    require_once BASE_PATH . '/includes/mailer.php';
    $T = $R['totals'];
    $title = 'Customer Relations weekly report: ' . (count($R['red']) ? count($R['red']) . ' below target' : 'everyone on target')
           . (!empty($R['baseline']) ? ' (baseline)' : '');
    $names = implode(', ', array_map(static fn($r) => $r['name'] . ' (' . $r['added'] . '/' . $r['target'] . ')', array_slice($R['red'], 0, 6)));
    $msg   = 'Week of ' . $R['label'] . ': ' . $T['met'] . ' of ' . $T['agents'] . ' agents entered at least ' . $R['target'] . ' leads; '
           . $T['added'] . ' leads in all.' . ($names !== '' ? ' Below target: ' . $names . (count($R['red']) > 6 ? ' and others' : '') . '.' : '');
    $link  = BASE_URL . '/modules/crm/compliance.php?w=' . urlencode($R['start']);
    $html  = mailTemplate('Customer Relations weekly report', crmcReportEmail($R));
    $subject = getSetting('company_name', 'Mascardi') . ': Customer Relations report, week of ' . $R['label'];

    $notified = 0; $emailed = 0; $failed = 0;
    foreach (crmcRecipients($db) as $u) {
        createNotification((int)$u['id'], count($R['red']) ? 'warning' : 'info', $title, $msg, $link);
        $notified++;
        if (!empty($u['email'])) {
            $res = sendMail((string)$u['email'], (string)$u['name'], $subject, $html, 'crm_compliance', 0);
            if (!empty($res['ok'])) $emailed++; else $failed++;
        }
    }
    return ['notified' => $notified, 'emailed' => $emailed, 'failed' => $failed];
}

/**
 * The weekly run, on the first visit or schedule on or after Monday: last
 * week's figures are kept, each agent is told how they did, and the report goes
 * out.
 */
function crmcWeeklyRun(PDO $db): ?array
{
    crmcEnsureSchema($db);
    require_once BASE_PATH . '/includes/notifications.php';
    $C    = crmcClock($db);
    $last = date('Y-m-d', strtotime($C['monday'] . ' -7 days'));
    if (!crmcClaim($db, 'weekly', $last)) return null;

    $R = crmcWeekReport($db, $last);
    // A week that began before the rule existed is reported to management as
    // a baseline, but no agent is warned for a target they had not been set.
    $R['baseline'] = $last < substr(crmcSince($db), 0, 10);
    foreach ($R['rows'] as $r) {
        try {
            $db->prepare("REPLACE INTO crm_compliance_weeks
                            (week_start, user_id, leads_added, target, activities, contacted, delivered, overdue, inactive_leads, met)
                          VALUES (?,?,?,?,?,?,?,?,?,?)")
               ->execute([$last, $r['id'], $r['added'], $r['target'], $r['activities'], $r['contacted'], $r['delivered'],
                          $r['overdue'], $r['inactive'], $r['met'] ? 1 : 0]);
        } catch (\Throwable $e) {}
        if ($r['target'] === 0 || $R['baseline']) continue;
        if (!$r['met']) {
            $msg = 'Last week (' . $R['label'] . ') you entered ' . $r['added'] . ' of ' . $r['target'] . ' leads, '
                 . $r['short'] . ' short of the target. This has been reported to management.';
            try {
                $db->prepare("INSERT IGNORE INTO crm_compliance_warnings (user_id, kind, period_key, leads_added, target, inactive_leads, overdue, message)
                              VALUES (?, 'weekly', ?, ?, ?, ?, ?, ?)")
                   ->execute([$r['id'], $last, $r['added'], $r['target'], $r['inactive'], $r['overdue'], $msg]);
            } catch (\Throwable $e) {}
            createNotification($r['id'], 'warning', 'Weekly lead target missed: ' . $r['added'] . ' of ' . $r['target'], $msg,
                BASE_URL . '/modules/crm/my_dashboard.php#cmp');
        } else {
            createNotification($r['id'], 'success', 'Weekly lead target met: ' . $r['added'] . ' leads',
                'Last week (' . $R['label'] . ') you entered ' . $r['added'] . ' leads against a target of ' . $r['target'] . '. Well done.',
                BASE_URL . '/modules/crm/my_dashboard.php');
        }
    }
    $sent = crmcSendReport($db, $R);
    $sum  = $R['totals']['met'] . '/' . $R['totals']['agents'] . ' on target; notified ' . $sent['notified'] . ', e-mailed ' . $sent['emailed']
          . ($sent['failed'] ? ', ' . $sent['failed'] . ' e-mails failed' : '') . '.';
    try { $db->prepare("UPDATE crm_compliance_runs SET summary = ? WHERE job = 'weekly' AND period_key = ?")->execute([$sum, $last]); } catch (\Throwable $e) {}
    return ['week' => $last, 'red' => count($R['red'])] + $sent;
}

/** Both runs, whichever are due. */
function crmcTick(PDO $db): array
{
    $out = [];
    if ($w = crmcWeeklyRun($db)) $out['weekly'] = $w;
    if ($d = crmcDailyRun($db))  $out['daily']  = $d;
    return $out;
}

} // function_exists('crmcSettings')
