<?php
/**
 * Individual Customer Relations reports: one agent at a time, never the whole
 * sales group added together.
 *
 * For each agent:
 *   1. their recent activity (what they logged, on which lead, when);
 *   2. their overdue follow-ups;
 *   3. their upcoming follow-ups;
 *   4. leads entered per week, against the weekly target;
 *   5. leads updated per week (different leads they logged contact on or
 *      changed: crm_activities and the audit log);
 *   6. time active on the system per day (includes/presence.php), with the
 *      reasons a day was short spelled out: a Sunday, leave, not signed in,
 *      started late, left early, brief sessions, signed in but logged nothing.
 *
 * Read here for the page (agent_reports.php) and the document
 * (agent_report_print.php). Uses the compliance rules (_compliance.php) for
 * what counts as a lead entered and what the target is. Dates are the
 * database's (Nairobi time).
 */
require_once __DIR__ . '/_compliance.php';
require_once BASE_PATH . '/includes/presence.php';

if (!function_exists('crarAgent')) {

/** One agent's account, or null if they are not a Customer Relations agent. */
function crarAgentRow(PDO $db, int $uid): ?array
{
    try {
        $st = $db->prepare("SELECT * FROM users WHERE id = ? AND role = 'customer_relations'");
        $st->execute([$uid]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        return $u ?: null;
    } catch (\Throwable $e) { return null; }
}

/** Leads an agent entered: the compliance rule, as SQL on l, with its arguments. */
function crarEnteredSql(PDO $db, int $uid): array
{
    $since = crmcSince($db) ?: '9999-12-31';
    return ["(l.created_by = ? OR (l.created_by IS NULL AND l.created_at < ? AND l.assigned_to = ?))", [$uid, $since, $uid]];
}

/**
 * Different leads an agent updated, grouped by a SQL expression over the
 * moment (`ts`): contact logged on them, or a change saved to them.
 */
function crarUpdated(PDO $db, int $uid, string $from, string $groupExpr): array
{
    $out = [];
    try {
        $st = $db->prepare("SELECT $groupExpr AS g, COUNT(DISTINCT lead) AS n FROM (
                                SELECT a.created_at AS ts, a.lead_id AS lead FROM crm_activities a
                                 WHERE a.created_by = ? AND a.created_at >= ? AND a.lead_id IS NOT NULL
                                UNION ALL
                                SELECT g.created_at, g.record_id FROM audit_logs g
                                 WHERE g.user_id = ? AND g.module = 'crm_leads' AND g.action = 'update' AND g.created_at >= ? AND g.record_id IS NOT NULL
                            ) x GROUP BY g");
        $st->execute([$uid, $from, $uid, $from]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['g']] = (int)$r['n'];
    } catch (\Throwable $e) {
        // No audit log on this database: contact logged is still an update.
        try {
            $st = $db->prepare("SELECT $groupExpr AS g, COUNT(DISTINCT lead) AS n FROM (
                                    SELECT a.created_at AS ts, a.lead_id AS lead FROM crm_activities a
                                     WHERE a.created_by = ? AND a.created_at >= ? AND a.lead_id IS NOT NULL) x GROUP BY g");
            $st->execute([$uid, $from]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['g']] = (int)$r['n'];
        } catch (\Throwable $e2) {}
    }
    return $out;
}

/** Approved leave in a range: date => leave type. */
function crarLeave(PDO $db, int $uid, string $from, string $to): array
{
    $out = [];
    try {
        $st = $db->prepare("SELECT start_date, end_date, leave_type FROM leave_requests
                             WHERE staff_type = 'user' AND staff_id = ? AND status = 'approved' AND start_date <= ? AND end_date >= ?");
        $st->execute([$uid, $to, $from]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
            for ($t = strtotime(max($from, (string)$l['start_date'])); $t <= strtotime(min($to, (string)$l['end_date'])); $t += 86400) {
                $out[date('Y-m-d', $t)] = (string)$l['leave_type'];
            }
        }
    } catch (\Throwable $e) {}
    return $out;
}

/** "3 h 20 min", "45 min", "—". */
function crarMinutes(int $m): string
{
    if ($m <= 0) return '—';
    if ($m < 60) return $m . ' min';
    return intdiv($m, 60) . ' h' . ($m % 60 ? ' ' . ($m % 60) . ' min' : '');
}

/**
 * Why a day looks the way it does: [[tone, text], ...]. Tone is ok, info,
 * warn, bad or mute.
 */
function crarDayNotes(array $d, string $since, ?string $joined, string $today): array
{
    $n = [];
    if ($joined && $d['date'] < $joined)          return [['mute', 'Before joining']];
    if ($d['sunday'])                              $n[] = ['mute', 'Sunday'];
    if ($d['leave'] !== '')                        $n[] = ['info', 'On ' . str_replace('_', ' ', $d['leave']) . ' leave'];
    $tracked = $since !== '' && $d['date'] >= $since;
    if (!$tracked) {
        $n[] = ['mute', 'Time not yet tracked'];
        return $n;
    }
    if ($d['date'] === $today) $n[] = ['info', 'Today, so far'];
    if ($d['minutes'] === 0) {
        if ($d['activities'] > 0 || $d['entered'] > 0) $n[] = ['warn', 'Logged work but no time on the system (another device or browser?)'];
        elseif (!$d['sunday'] && $d['leave'] === '')    $n[] = ['bad', 'Not signed in'];
        return $n;
    }
    if (!$d['sunday'] && $d['leave'] === '') {
        if ($d['first'] && (int)date('G', strtotime($d['first'])) >= 10) $n[] = ['warn', 'Started late: first seen ' . date('H:i', strtotime($d['first']))];
        if ($d['last'] && $d['date'] < $today && (int)date('G', strtotime($d['last'])) < 15) $n[] = ['warn', 'Left early: last seen ' . date('H:i', strtotime($d['last']))];
        if ($d['minutes'] < 60 && $d['date'] < $today) $n[] = ['bad', 'Only ' . crarMinutes($d['minutes']) . ' active'];
        if ($d['minutes'] >= 30 && $d['activities'] === 0 && $d['entered'] === 0) $n[] = ['warn', 'Signed in but logged nothing'];
        if (count($d['spans']) >= 6) $n[] = ['info', count($d['spans']) . ' short sessions'];
    }
    if (!$n) $n[] = ['ok', 'Full day'];
    return $n;
}

/** Every agent, one line each: for the overview. */
function crarOverview(PDO $db): array
{
    crmcEnsureSchema($db);
    presenceEnsure($db);
    $S = crmcSettings();
    $C = crmcClock($db);
    $agents = crmcAgents($db);
    if (!$agents) return [];
    $ids = array_map(static fn($a) => (int)$a['id'], $agents);
    $in  = implode(',', $ids);
    $week = crmcWindowStats($db, $ids, $C['monday'] . ' 00:00:00', $C['now']);
    $now  = crmcNowStats($db, $ids, $S['inactive']);
    $q = static function (string $sql) use ($db): array {
        try { return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC); } catch (\Throwable $e) { return []; }
    };
    $upcoming = []; foreach ($q("SELECT assigned_to u, COUNT(*) n FROM crm_leads WHERE assigned_to IN ($in) AND stage NOT IN ('lost','delivered')
                                   AND follow_up_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY) GROUP BY assigned_to") as $r) $upcoming[(int)$r['u']] = (int)$r['n'];
    $today = []; $last = []; foreach ($q("SELECT user_id u, SUM(CASE WHEN day = CURDATE() THEN beats ELSE 0 END) t, MAX(end_at) l
                                            FROM user_presence WHERE user_id IN ($in) GROUP BY user_id") as $r) { $today[(int)$r['u']] = (int)$r['t']; $last[(int)$r['u']] = $r['l']; }
    // The average over the last two weeks' working days that were tracked.
    $since = presenceSince($db);
    $from14 = date('Y-m-d', strtotime($C['today'] . ' -13 days'));
    $avgFrom = $since !== '' ? max($since, $from14) : $C['today'];
    $avgTo   = date('Y-m-d', strtotime($C['today'] . ' -1 day'));
    $tot = []; foreach ($q("SELECT user_id u, SUM(beats) n FROM user_presence WHERE user_id IN ($in) AND day >= " . $db->quote($avgFrom) . "
                              AND day <= " . $db->quote($avgTo) . " GROUP BY user_id") as $r) $tot[(int)$r['u']] = (int)$r['n'];
    $workDays = $avgFrom <= $avgTo ? count(crmcWorkingDays($avgFrom, $avgTo)) : 0;

    $out = [];
    foreach ($agents as $a) {
        $id  = (int)$a['id'];
        $t   = crmcTargetFor($db, $a, $C['monday'], date('Y-m-d', strtotime($C['monday'] . ' +6 days')), $S['target'])['target'];
        $upd = crarUpdated($db, $id, $C['monday'] . ' 00:00:00', "'w'")['w'] ?? 0;
        $leave = crarLeave($db, $id, $C['today'], $C['today']);
        $out[] = [
            'id' => $id, 'name' => (string)$a['name'], 'email' => (string)($a['email'] ?? ''),
            'entered' => $week[$id]['added'], 'target' => $t, 'met' => $t === 0 || $week[$id]['added'] >= $t,
            'updated' => $upd, 'activities' => $week[$id]['activities'],
            'overdue' => $now[$id]['overdue'], 'inactive' => $now[$id]['inactive'], 'open' => $now[$id]['open'],
            'upcoming' => $upcoming[$id] ?? 0,
            'today' => $today[$id] ?? 0, 'avg' => $workDays ? (int)round(($tot[$id] ?? 0) / $workDays) : null,
            'last_seen' => $last[$id] ?? null, 'last_activity' => $now[$id]['last_activity'],
            'online' => isset($last[$id]) && strtotime((string)$last[$id]) >= strtotime($C['now']) - 300,
            'onLeave' => (bool)$leave,
        ];
    }
    return $out;
}

/** Everything for one agent. */
function crarAgent(PDO $db, array $agent, int $weeks = 8, int $days = 14): array
{
    crmcEnsureSchema($db);
    presenceEnsure($db);
    $S   = crmcSettings();
    $C   = crmcClock($db);
    $uid = (int)$agent['id'];
    $all = static function (string $sql, array $args = []) use ($db): array {
        try { $st = $db->prepare($sql); $st->execute($args); return $st->fetchAll(PDO::FETCH_ASSOC); }
        catch (\Throwable $e) { error_log('crarAgent: ' . $e->getMessage()); return []; }
    };
    $R = ['agent' => $agent, 'settings' => $S, 'clock' => $C, 'status' => crmcAgentStatus($db, $agent)];

    // 1. What they did lately
    $R['recent'] = $all("SELECT a.type, a.summary, a.outcome, a.created_at, l.id AS lead_id, l.name AS lead_name, l.stage
                           FROM crm_activities a LEFT JOIN crm_leads l ON l.id = a.lead_id
                          WHERE a.created_by = ? ORDER BY a.created_at DESC LIMIT 25", [$uid]);

    // 2. Their follow-ups that have passed
    $R['overdue'] = $all("SELECT l.id, l.name, l.phone, l.stage, l.interested_in, l.follow_up_date,
                                 DATEDIFF(CURDATE(), l.follow_up_date) AS days,
                                 (SELECT MAX(a.created_at) FROM crm_activities a WHERE a.lead_id = l.id AND a.created_by IS NOT NULL) AS last_contact
                            FROM crm_leads l
                           WHERE l.assigned_to = ? AND l.stage NOT IN ('lost','delivered') AND l.follow_up_date < CURDATE()
                        ORDER BY l.follow_up_date ASC, l.id ASC LIMIT 60", [$uid]);

    // 3. Their follow-ups coming up (two weeks)
    $R['upcoming'] = $all("SELECT l.id, l.name, l.phone, l.stage, l.interested_in, l.follow_up_date,
                                  DATEDIFF(l.follow_up_date, CURDATE()) AS days
                             FROM crm_leads l
                            WHERE l.assigned_to = ? AND l.stage NOT IN ('lost','delivered')
                              AND l.follow_up_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 14 DAY)
                         ORDER BY l.follow_up_date ASC, l.name ASC LIMIT 60", [$uid]);

    // 4 and 5. Week by week
    $weekStarts = [];
    for ($i = $weeks - 1; $i >= 0; $i--) $weekStarts[] = date('Y-m-d', strtotime($C['monday'] . ' -' . $i . ' weeks'));
    $fromW = $weekStarts[0] . ' 00:00:00';
    $wkExpr = static fn(string $col) => "DATE_SUB(DATE($col), INTERVAL WEEKDAY($col) DAY)";
    [$eSql, $eArgs] = crarEnteredSql($db, $uid);
    $entered = []; foreach ($all("SELECT {$wkExpr('l.created_at')} AS g, COUNT(*) n FROM crm_leads l WHERE $eSql AND l.created_at >= ? GROUP BY g",
                                  array_merge($eArgs, [$fromW])) as $r) $entered[$r['g']] = (int)$r['n'];
    $updated = crarUpdated($db, $uid, $fromW, $wkExpr('ts'));
    $acts = []; foreach ($all("SELECT {$wkExpr('created_at')} AS g, COUNT(*) n FROM crm_activities WHERE created_by = ? AND created_at >= ? GROUP BY g",
                               [$uid, $fromW]) as $r) $acts[$r['g']] = (int)$r['n'];
    $active = []; foreach ($all("SELECT DATE_SUB(day, INTERVAL WEEKDAY(day) DAY) AS g, SUM(beats) n FROM user_presence WHERE user_id = ? AND day >= ? GROUP BY g",
                                 [$uid, $weekStarts[0]]) as $r) $active[$r['g']] = (int)$r['n'];
    $R['weeks'] = [];
    foreach ($weekStarts as $w) {
        $t = crmcTargetFor($db, $agent, $w, date('Y-m-d', strtotime($w . ' +6 days')), $S['target'])['target'];
        $e = $entered[$w] ?? 0;
        $R['weeks'][] = [
            'start' => $w, 'label' => date('j M', strtotime($w)), 'current' => $w === $C['monday'],
            'entered' => $e, 'target' => $t, 'met' => $t === 0 || $e >= $t,
            'updated' => $updated[$w] ?? 0, 'activities' => $acts[$w] ?? 0, 'minutes' => $active[$w] ?? 0,
        ];
    }

    // 6. Day by day: time on the system, and the work done
    $fromD  = date('Y-m-d', strtotime($C['today'] . ' -' . ($days - 1) . ' days'));
    $since  = presenceSince($db);
    $joined = !empty($agent['created_at']) ? substr((string)$agent['created_at'], 0, 10) : null;
    $spans = [];
    foreach ($all("SELECT day, start_at, end_at, beats, pages, first_path, last_path FROM user_presence
                    WHERE user_id = ? AND day >= ? ORDER BY start_at", [$uid, $fromD]) as $r) $spans[(string)$r['day']][] = $r;
    $dEntered = []; foreach ($all("SELECT DATE(l.created_at) g, COUNT(*) n FROM crm_leads l WHERE $eSql AND l.created_at >= ? GROUP BY g",
                                   array_merge($eArgs, [$fromD . ' 00:00:00'])) as $r) $dEntered[$r['g']] = (int)$r['n'];
    $dActs = []; foreach ($all("SELECT DATE(created_at) g, COUNT(*) n FROM crm_activities WHERE created_by = ? AND created_at >= ? GROUP BY g",
                                [$uid, $fromD . ' 00:00:00']) as $r) $dActs[$r['g']] = (int)$r['n'];
    $dUpd   = crarUpdated($db, $uid, $fromD . ' 00:00:00', 'DATE(ts)');
    $dayActs = [];
    foreach ($all("SELECT a.type, a.summary, a.created_at, l.id AS lead_id, l.name AS lead_name FROM crm_activities a
                    LEFT JOIN crm_leads l ON l.id = a.lead_id WHERE a.created_by = ? AND a.created_at >= ? ORDER BY a.created_at", [$uid, $fromD . ' 00:00:00']) as $r) {
        $dayActs[substr((string)$r['created_at'], 0, 10)][] = $r;
    }
    $leave = crarLeave($db, $uid, $fromD, $C['today']);
    $R['days'] = [];
    for ($t = strtotime($C['today']); $t >= strtotime($fromD); $t -= 86400) {
        $d  = date('Y-m-d', $t);
        $sp = $spans[$d] ?? [];
        $row = [
            'date' => $d, 'sunday' => (int)date('w', $t) === 0, 'leave' => $leave[$d] ?? '',
            'minutes' => array_sum(array_map(static fn($s) => (int)$s['beats'], $sp)),
            'pages' => array_sum(array_map(static fn($s) => (int)$s['pages'], $sp)),
            'first' => $sp ? (string)$sp[0]['start_at'] : null,
            'last'  => $sp ? (string)max(array_map(static fn($s) => (string)$s['end_at'], $sp)) : null,
            'spans' => $sp,
            'entered' => $dEntered[$d] ?? 0, 'activities' => $dActs[$d] ?? 0, 'updated' => $dUpd[$d] ?? 0,
            'acts' => $dayActs[$d] ?? [],
        ];
        $row['notes'] = crarDayNotes($row, $since, $joined, $C['today']);
        $R['days'][] = $row;
    }
    $R['since']  = $since;
    $R['joined'] = $joined;
    try {
        $st = $db->prepare("SELECT MAX(end_at) FROM user_presence WHERE user_id = ?");
        $st->execute([$uid]);
        $R['lastSeen'] = $st->fetchColumn() ?: null;
    } catch (\Throwable $e) { $R['lastSeen'] = null; }

    // Averages over the working days shown that were tracked (not today, leave or Sundays).
    $work = array_filter($R['days'], static fn($d) => !$d['sunday'] && $d['leave'] === '' && $d['date'] < $C['today']
                                                      && $since !== '' && $d['date'] >= $since && (!$joined || $d['date'] >= $joined));
    $R['avgMinutes'] = $work ? (int)round(array_sum(array_column($work, 'minutes')) / count($work)) : null;
    $R['lowDays']    = count(array_filter($work, static fn($d) => $d['minutes'] < 60));
    return $R;
}

/** A day off: a Sunday, leave, or before they joined. */
function crarDayOff(array $d, array $R): bool
{
    return $d['sunday'] || $d['leave'] !== '' || (!empty($R['joined']) && $d['date'] < $R['joined']);
}

/** A finished working day, with time tracked, under an hour on the system. */
function crarDayLow(array $d, array $R): bool
{
    return !crarDayOff($d, $R) && $d['date'] < $R['clock']['today']
        && $R['since'] !== '' && $d['date'] >= $R['since'] && $d['minutes'] < 60;
}

/** The agent's report in a few plain sentences. */
function crarStory(array $R): string
{
    $St    = $R['status'];
    $first = preg_split('/\s+/', trim((string)$R['agent']['name']))[0] ?: 'The agent';
    $W     = $R['weeks'];
    $cur   = end($W) ?: ['updated' => 0, 'activities' => 0];
    $plural = static fn(int $n, string $one, string $many = '') => $n . ' ' . ($n === 1 ? $one : ($many !== '' ? $many : $one . 's'));
    $s = [];

    if ($St['onLeave']) $s[] = $first . ' is on leave today.';
    if ((int)$St['weekTarget'] === 0) {
        $s[] = $first . ' has no lead target this week and has entered ' . $plural((int)$St['weekAdded'], 'lead') . '.';
    } else {
        $s[] = $first . ' has entered ' . (int)$St['weekAdded'] . ' of the ' . (int)$St['weekTarget'] . ' leads expected this week'
             . ($St['weekShort'] > 0 ? ', ' . (int)$St['weekShort'] . ' short with ' . $plural((int)$St['daysLeft'], 'working day') . ' left' : ', on target')
             . ', updated ' . $plural((int)$cur['updated'], 'different lead') . ' and logged ' . $plural((int)$cur['activities'], 'activity', 'activities') . '.';
    }
    $past = array_values(array_filter($W, static fn($w) => !$w['current'] && $w['target'] > 0));
    if ($past) {
        $met = count(array_filter($past, static fn($w) => $w['met']));
        $s[] = $met . ' of the ' . count($past) . ' past weeks shown were on target.';
    }

    if ($St['overdue'] > 0) {
        $oldest = $R['overdue'] ? (int)$R['overdue'][0]['days'] : 0;
        $s[] = $plural((int)$St['overdue'], 'follow-up is', 'follow-ups are') . ' overdue' . ($oldest > 0 ? ', the oldest by ' . $plural($oldest, 'day') : '') . '.';
    } else {
        $s[] = 'No follow-ups are overdue.';
    }
    if ($St['inactive'] > 0) {
        $s[] = $plural((int)$St['inactive'], 'open lead has', 'open leads have') . ' had no contact for ' . (int)$St['inactive_days'] . ' days or more.';
    }
    if ($R['upcoming']) {
        $todayN = count(array_filter($R['upcoming'], static fn($l) => (int)$l['days'] === 0));
        $s[] = $plural(count($R['upcoming']), 'follow-up is', 'follow-ups are') . ' due in the next 14 days' . ($todayN ? ', ' . $todayN . ' of them today' : '') . '.';
    }

    if ($R['since'] === '') {
        $s[] = 'Time on the system is not being recorded yet.';
    } elseif ($R['avgMinutes'] === null) {
        $s[] = 'Time on the system has been recorded since ' . date('j M Y', strtotime($R['since'])) . '; there is no finished working day to average yet.';
    } else {
        $low = array_values(array_filter($R['days'], static fn($d) => crarDayLow($d, $R)));
        $why = array_map(static function ($d) {
            $n = array_values(array_filter($d['notes'], static fn($x) => in_array($x[0], ['bad', 'warn'], true)));
            return date('D j M', strtotime($d['date'])) . ($n ? ' (' . lcfirst($n[0][1]) . ')' : '');
        }, array_slice($low, 0, 4));
        $s[] = 'Over the last ' . count($R['days']) . ' days ' . $first . ' was active on the system for ' . crarMinutes((int)$R['avgMinutes']) . ' on an average working day'
             . ($low ? '; ' . $plural(count($low), 'working day was', 'working days were') . ' under an hour: ' . implode(', ', $why) . (count($low) > 4 ? ' and more' : '') . '.' : '.');
    }
    return implode(' ', $s);
}

} // function_exists('crarAgent')
