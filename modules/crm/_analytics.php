<?php
/**
 * CRM analytics: the leads, the Customer Relations team and everything they
 * did on them, for a period. Read once here for the analytics page
 * (reports.php) and its printed report (analytics_report.php), so the two
 * always agree.
 *
 * What it answers:
 *
 *  - Leads: how many came in, from where, and what became of them (the cohort
 *    added in the period: delivered, lost, still open), plus what closed in the
 *    period whenever it started (delivered, lost, the win rate, days to close).
 *  - Speed to lead: how long a new lead waited for its first call, message or
 *    note from a person; how many were reached within a day; how many never.
 *  - Activity: every call, WhatsApp, visit, test drive and note logged, by type,
 *    by person, by day of the week and hour.
 *  - Discipline, as things stand: open leads with a follow-up date, overdue
 *    follow-ups, leads gone quiet, days since the last contact.
 *  - The team: per person, leads entered against the lead target (the same
 *    rule as the compliance report, _compliance.php), leads assigned, activity
 *    by type, leads contacted, speed to lead, deliveries, losses, conversion,
 *    overdue and inactive leads now, warnings received.
 *
 * A Customer Relations agent sees only their own: their leads (assigned to
 * them) and their activity (logged by them). Anybody else sees everybody, or
 * one person picked from the list. Dates are the database's (Nairobi time).
 */
require_once __DIR__ . '/_compliance.php';

if (!function_exists('crmaFilters')) {

function crmaPeriods(): array
{
    return ['month' => 'This month', 'last_month' => 'Last month', 'last_30' => 'Last 30 days',
            'quarter' => 'This quarter', '3m' => 'Last 3 months', 'year' => 'This year', 'custom' => 'Custom'];
}

/** stage => [label, colour] */
function crmaStages(): array
{
    return [
        'new' => ['New', '#7c4ddb'], 'hot' => ['Hot', '#e0483e'], 'lukewarm' => ['Lukewarm', '#e39a19'],
        'cold' => ['Cold', '#2b8fd6'], 'reserved' => ['Reserved', '#b0306a'], 'import_order' => ['Import order', '#3563d9'],
        'delivered' => ['Delivered', '#12a37f'], 'lost' => ['Lost', '#64748b'],
    ];
}

function crmaSources(): array
{
    return ['walk_in' => 'Walk-in', 'referral' => 'Referral', 'facebook' => 'Facebook', 'instagram' => 'Instagram',
            'website' => 'Website', 'phone_call' => 'Phone call', 'whatsapp' => 'WhatsApp', 'other' => 'Other'];
}

/** type => [label, icon, colour] */
function crmaActivityTypes(): array
{
    return [
        'call' => ['Calls', 'fa-phone', '#12a37f'], 'whatsapp' => ['WhatsApp', 'fa-comment-dots', '#25a35a'],
        'email' => ['E-mails', 'fa-envelope', '#3563d9'], 'visit' => ['Visits', 'fa-location-dot', '#e39a19'],
        'test_drive' => ['Test drives', 'fa-car-side', '#7c4ddb'], 'meeting' => ['Meetings', 'fa-users', '#2b8fd6'],
        'note' => ['Notes', 'fa-note-sticky', '#64748b'],
    ];
}

function crmaLabel(array $map, ?string $k): string
{
    $k = (string)$k;
    if (isset($map[$k])) return is_array($map[$k]) ? $map[$k][0] : $map[$k];
    return $k === '' ? 'Not recorded' : ucwords(str_replace('_', ' ', $k));
}

/** The filters from a query string; the period turned into dates. */
function crmaFilters(PDO $db, array $q): array
{
    $me = authUser() ?? [];
    $isAgent = ($me['role'] ?? '') === 'customer_relations';
    try { $today = (string)$db->query("SELECT CURDATE()")->fetchColumn(); } catch (\Throwable $e) { $today = date('Y-m-d'); }

    // Links from the old page carried these names.
    $legacy = ['this_month' => 'month', 'last_3_months' => '3m', 'this_year' => 'year', 'last_30_days' => 'last_30'];
    $period = (string)($q['period'] ?? 'month');
    $period = $legacy[$period] ?? $period;
    if (!array_key_exists($period, crmaPeriods())) $period = 'month';

    $t = strtotime($today); $y = (int)date('Y', $t); $m = (int)date('n', $t);
    $isDate = static fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v);
    switch ($period) {
        case 'last_month': $from = date('Y-m-01', strtotime('first day of last month', $t)); $to = date('Y-m-t', strtotime($from)); break;
        case 'last_30':    $from = date('Y-m-d', strtotime('-29 days', $t)); $to = $today; break;
        case 'quarter':    $from = sprintf('%04d-%02d-01', $y, (int)(floor(($m - 1) / 3) * 3 + 1)); $to = $today; break;
        case '3m':         $from = date('Y-m-01', strtotime('-2 months', strtotime(date('Y-m-01', $t)))); $to = $today; break;
        case 'year':       $from = $y . '-01-01'; $to = $today; break;
        case 'custom':
            $from = $isDate($q['date_from'] ?? null) ? (string)$q['date_from'] : date('Y-m-01', $t);
            $to   = $isDate($q['date_to'] ?? null) ? (string)$q['date_to'] : $today;
            if ($from > $to) [$from, $to] = [$to, $from];
            break;
        default:           $from = date('Y-m-01', $t); $to = $today;
    }
    $days     = (int)round((strtotime($to) - strtotime($from)) / 86400) + 1;
    $prevTo   = date('Y-m-d', strtotime($from . ' -1 day'));
    $prevFrom = date('Y-m-d', strtotime($prevTo . ' -' . ($days - 1) . ' days'));
    if ($period === 'last_month') { $prevFrom = date('Y-m-01', strtotime($from . ' -1 month')); $prevTo = date('Y-m-t', strtotime($prevFrom)); }

    $fmt = static fn($d) => date('j M Y', strtotime($d));
    return [
        'period' => $period, 'from' => $from, 'to' => $to, 'today' => $today, 'days' => $days,
        'label' => $from === $to ? $fmt($from) : $fmt($from) . ' – ' . $fmt($to),
        'prevFrom' => $prevFrom, 'prevTo' => $prevTo, 'prevLabel' => $fmt($prevFrom) . ' – ' . $fmt($prevTo),
        'isAgent' => $isAgent,
        'agent'   => $isAgent ? (int)($me['id'] ?? 0) : max(0, (int)($q['agent'] ?? 0)),
    ];
}

/** The query string that reproduces a filter set. */
function crmaQuery(array $f, array $over = []): string
{
    $p = ['period' => $f['period']];
    if ($f['period'] === 'custom') { $p['date_from'] = $f['from']; $p['date_to'] = $f['to']; }
    if (!$f['isAgent'] && $f['agent'] > 0) $p['agent'] = $f['agent'];
    $p = array_filter(array_merge($p, $over), static fn($v) => $v !== null && $v !== '');
    return http_build_query($p);
}

/** When a delivered lead was delivered: its delivered_at where kept, else its last update. */
function crmaDeliveredExpr(PDO $db): string
{
    static $expr = null;
    if ($expr !== null) return $expr;
    try {
        $has = (bool)$db->query("SHOW COLUMNS FROM crm_leads LIKE 'delivered_at'")->fetch();
    } catch (\Throwable $e) { $has = false; }
    return $expr = $has ? 'COALESCE(l.delivered_at, l.updated_at)' : 'l.updated_at';
}

/** The middle value of a list of numbers, or null. */
function crmaMedian(array $v): ?float
{
    $v = array_values(array_filter($v, static fn($x) => $x !== null));
    if (!$v) return null;
    sort($v);
    $n = count($v);
    return $n % 2 ? (float)$v[intdiv($n, 2)] : ((float)$v[$n / 2 - 1] + (float)$v[$n / 2]) / 2;
}

/** "45 min", "3.5 h", "2.1 days". */
function crmaDuration(?float $minutes): string
{
    if ($minutes === null) return '—';
    if ($minutes < 60)   return round($minutes) . ' min';
    if ($minutes < 1440) return rtrim(rtrim(number_format($minutes / 60, 1), '0'), '.') . ' h';
    return rtrim(rtrim(number_format($minutes / 1440, 1), '0'), '.') . ' days';
}

/** Everything, for a filter set. */
function crmaReport(PDO $db, array $f): array
{
    crmcEnsureSchema($db);
    $S   = crmcSettings();
    $ag  = (int)$f['agent'];
    $L   = $ag ? ' AND l.assigned_to = ' . $ag : '';
    // Activity is the team's: what the system logged by itself (Karl's automatic
    // messages, website enquiries, the visitor book) has no person on it.
    $A   = $ag ? ' AND a.created_by = ' . $ag : ' AND a.created_by IS NOT NULL';
    $dx  = crmaDeliveredExpr($db);
    $end = static fn(string $d) => date('Y-m-d', strtotime($d . ' +1 day')) . ' 00:00:00';
    $fromT = $f['from'] . ' 00:00:00';      $toT = $end($f['to']);
    $pFromT = $f['prevFrom'] . ' 00:00:00'; $pToT = $end($f['prevTo']);

    $all = static function (string $sql, array $args = []) use ($db): array {
        try { $st = $db->prepare($sql); $st->execute($args); return $st->fetchAll(PDO::FETCH_ASSOC); }
        catch (\Throwable $e) { error_log('crmaReport: ' . $e->getMessage() . ' — ' . substr(preg_replace('/\s+/', ' ', $sql), 0, 160)); return []; }
    };
    $one = static fn(string $sql, array $args = []) => $all($sql, $args)[0] ?? [];

    /* ── The headline figures, now and before ──────────────────────────── */
    $kpi = static function (string $a, string $b) use ($one, $L, $A, $dx): array {
        $added = (int)($one("SELECT COUNT(*) n FROM crm_leads l WHERE l.created_at >= ? AND l.created_at < ? $L", [$a, $b])['n'] ?? 0);
        $act   = $one("SELECT COUNT(*) n, COUNT(DISTINCT a.lead_id) leads FROM crm_activities a
                        WHERE a.created_at >= ? AND a.created_at < ? $A", [$a, $b]);
        $won   = $one("SELECT COUNT(*) n, AVG(DATEDIFF($dx, l.created_at)) d FROM crm_leads l
                        WHERE l.stage = 'delivered' AND $dx >= ? AND $dx < ? $L", [$a, $b]);
        $lost  = (int)($one("SELECT COUNT(*) n FROM crm_leads l WHERE l.stage = 'lost' AND l.updated_at >= ? AND l.updated_at < ? $L", [$a, $b])['n'] ?? 0);
        $wonN  = (int)($won['n'] ?? 0);
        return [
            'added' => $added, 'activities' => (int)($act['n'] ?? 0), 'contacted' => (int)($act['leads'] ?? 0),
            'delivered' => $wonN, 'lost' => $lost,
            'winRate' => ($wonN + $lost) > 0 ? $wonN / ($wonN + $lost) * 100 : null,
            'daysToClose' => isset($won['d']) && $won['d'] !== null ? (float)$won['d'] : null,
        ];
    };
    $R = ['kpi' => $kpi($fromT, $toT), 'prev' => $kpi($pFromT, $pToT), 'settings' => $S];

    /* ── The leads added in the period, and what became of them ─────────── */
    $c = $one("SELECT COUNT(*) n, SUM(l.stage = 'delivered') won, SUM(l.stage = 'lost') lost,
                      SUM(l.stage IN ('reserved','import_order')) reserved
                 FROM crm_leads l WHERE l.created_at >= ? AND l.created_at < ? $L", [$fromT, $toT]);
    $R['cohort'] = ['n' => (int)($c['n'] ?? 0), 'won' => (int)($c['won'] ?? 0), 'lost' => (int)($c['lost'] ?? 0), 'reserved' => (int)($c['reserved'] ?? 0)];
    $R['cohort']['open'] = $R['cohort']['n'] - $R['cohort']['won'] - $R['cohort']['lost'];
    $R['cohort']['conv'] = $R['cohort']['n'] > 0 ? $R['cohort']['won'] / $R['cohort']['n'] * 100 : null;

    /* ── Speed to lead: the first touch by a person ─────────────────────── */
    $speedRows = $all("SELECT l.id, l.assigned_to, TIMESTAMPDIFF(MINUTE, l.created_at, MIN(a.created_at)) AS m
                         FROM crm_leads l
                         LEFT JOIN crm_activities a ON a.lead_id = l.id AND a.created_at >= l.created_at AND a.created_by IS NOT NULL
                        WHERE l.created_at >= ? AND l.created_at < ? $L
                     GROUP BY l.id, l.assigned_to", [$fromT, $toT]);
    $mins = []; $perAgent = [];
    foreach ($speedRows as $r) {
        $m = $r['m'] === null ? null : max(0, (int)$r['m']);
        $mins[] = $m;
        $perAgent[(int)$r['assigned_to']][] = $m;
    }
    $reached = array_values(array_filter($mins, static fn($m) => $m !== null));
    $R['speed'] = [
        'median'  => crmaMedian($mins),
        'within'  => count(array_filter($reached, static fn($m) => $m <= 1440)),
        'reached' => count($reached),
        'never'   => count($mins) - count($reached),
        'total'   => count($mins),
    ];
    $R['speed']['withinPct'] = $R['speed']['total'] > 0 ? $R['speed']['within'] / $R['speed']['total'] * 100 : null;

    /* ── The pipeline as it stands ───────────────────────────────────────── */
    $R['pipeline'] = $all("SELECT l.stage AS k, COUNT(*) n, COALESCE(SUM(l.budget), 0) v FROM crm_leads l
                            WHERE l.stage NOT IN ('lost','delivered') $L GROUP BY l.stage ORDER BY n DESC");

    /* ── Activity ────────────────────────────────────────────────────────── */
    $R['actTypes'] = $all("SELECT a.type AS k, COUNT(*) n FROM crm_activities a
                            WHERE a.created_at >= ? AND a.created_at < ? $A GROUP BY a.type ORDER BY n DESC", [$fromT, $toT]);
    $heat = array_fill(0, 7, array_fill(7, 14, 0)); $heatMax = 0; $heatOut = 0;
    foreach ($all("SELECT WEEKDAY(a.created_at) d, HOUR(a.created_at) h, COUNT(*) n FROM crm_activities a
                    WHERE a.created_at >= ? AND a.created_at < ? $A GROUP BY d, h", [$fromT, $toT]) as $r) {
        $d = (int)$r['d']; $h = (int)$r['h']; $n = (int)$r['n'];
        if ($h >= 7 && $h <= 20) { $heat[$d][$h] += $n; $heatMax = max($heatMax, $heat[$d][$h]); } else { $heatOut += $n; }
    }
    $R['heat'] = ['grid' => $heat, 'max' => $heatMax, 'outside' => $heatOut];
    $R['byWeekday'] = array_map(static fn($row) => array_sum($row), $heat);

    /* ── Where the leads came from, and how each source converts ─────────── */
    $R['sources'] = $all("SELECT l.source AS k, COUNT(*) n, SUM(l.stage = 'delivered') won, SUM(l.stage = 'lost') lost,
                                 SUM(l.stage NOT IN ('lost','delivered')) open_n
                            FROM crm_leads l WHERE l.created_at >= ? AND l.created_at < ? $L
                        GROUP BY l.source ORDER BY n DESC", [$fromT, $toT]);

    /* ── Discipline, as things stand ─────────────────────────────────────── */
    $d = $one("SELECT COUNT(*) open_n, SUM(l.follow_up_date IS NOT NULL) dated, SUM(l.follow_up_date < CURDATE()) overdue,
                      AVG(DATEDIFF(CURDATE(), DATE(COALESCE((SELECT MAX(a.created_at) FROM crm_activities a WHERE a.lead_id = l.id AND a.created_by IS NOT NULL), l.created_at)))) silent
                 FROM crm_leads l WHERE l.stage NOT IN ('lost','delivered') $L");
    $inactive = (int)($one("SELECT COUNT(*) n FROM crm_leads l
                             WHERE l.stage NOT IN ('lost','delivered') $L
                               AND l.created_at < DATE_SUB(NOW(), INTERVAL ? DAY)
                               AND NOT EXISTS (SELECT 1 FROM crm_activities a WHERE a.lead_id = l.id AND a.created_by IS NOT NULL AND a.created_at >= DATE_SUB(NOW(), INTERVAL ? DAY))",
                           [$S['inactive'], $S['inactive']])['n'] ?? 0);
    $R['discipline'] = [
        'open' => (int)($d['open_n'] ?? 0), 'dated' => (int)($d['dated'] ?? 0), 'overdue' => (int)($d['overdue'] ?? 0),
        'silent' => isset($d['silent']) && $d['silent'] !== null ? (float)$d['silent'] : null, 'inactive' => $inactive,
    ];
    $R['discipline']['datedPct'] = $R['discipline']['open'] > 0 ? $R['discipline']['dated'] / $R['discipline']['open'] * 100 : null;

    /* ── Why leads were lost ─────────────────────────────────────────────── */
    $R['lostWhy'] = $all("SELECT COALESCE(NULLIF(TRIM(l.lost_reason), ''), 'No reason given') AS k, COUNT(*) n FROM crm_leads l
                           WHERE l.stage = 'lost' AND l.updated_at >= ? AND l.updated_at < ? $L
                        GROUP BY k ORDER BY n DESC LIMIT 8", [$fromT, $toT]);

    /* ── Test drives ─────────────────────────────────────────────────────── */
    $td = $one("SELECT COUNT(*) n, SUM(td.status = 'completed') done, SUM(td.status IN ('cancelled','no_show')) missed,
                       COUNT(DISTINCT CASE WHEN td.status = 'completed' AND l.stage IN ('reserved','import_order','delivered') THEN l.id END) converted
                  FROM crm_test_drives td JOIN crm_leads l ON l.id = td.lead_id
                 WHERE td.created_at >= ? AND td.created_at < ? $L", [$fromT, $toT]);
    $R['testDrives'] = ['n' => (int)($td['n'] ?? 0), 'done' => (int)($td['done'] ?? 0), 'missed' => (int)($td['missed'] ?? 0), 'converted' => (int)($td['converted'] ?? 0)];

    /* ── Twelve months to the end of the period ──────────────────────────── */
    $tEnd   = $end($f['to']);
    $tStart = date('Y-m-01', strtotime(date('Y-m-01', strtotime($f['to'])) . ' -11 months')) . ' 00:00:00';
    $byMonth = static function (array $rows): array { $m = []; foreach ($rows as $r) $m[$r['k']] = (int)$r['n']; return $m; };
    $tAdded = $byMonth($all("SELECT DATE_FORMAT(l.created_at, '%Y-%m') k, COUNT(*) n FROM crm_leads l WHERE l.created_at >= ? AND l.created_at < ? $L GROUP BY k", [$tStart, $tEnd]));
    $tWon   = $byMonth($all("SELECT DATE_FORMAT($dx, '%Y-%m') k, COUNT(*) n FROM crm_leads l WHERE l.stage = 'delivered' AND $dx >= ? AND $dx < ? $L GROUP BY k", [$tStart, $tEnd]));
    $tLost  = $byMonth($all("SELECT DATE_FORMAT(l.updated_at, '%Y-%m') k, COUNT(*) n FROM crm_leads l WHERE l.stage = 'lost' AND l.updated_at >= ? AND l.updated_at < ? $L GROUP BY k", [$tStart, $tEnd]));
    $tAct   = $byMonth($all("SELECT DATE_FORMAT(a.created_at, '%Y-%m') k, COUNT(*) n FROM crm_activities a WHERE a.created_at >= ? AND a.created_at < ? $A GROUP BY k", [$tStart, $tEnd]));
    $R['trend'] = ['labels' => [], 'keys' => [], 'added' => [], 'delivered' => [], 'lost' => [], 'activities' => []];
    for ($i = 0; $i < 12; $i++) {
        $k = date('Y-m', strtotime(substr($tStart, 0, 10) . ' +' . $i . ' months'));
        $R['trend']['keys'][]       = $k;
        $R['trend']['labels'][]     = date('M y', strtotime($k . '-01'));
        $R['trend']['added'][]      = $tAdded[$k] ?? 0;
        $R['trend']['delivered'][]  = $tWon[$k] ?? 0;
        $R['trend']['lost'][]       = $tLost[$k] ?? 0;
        $R['trend']['activities'][] = $tAct[$k] ?? 0;
    }

    /* ── The team ────────────────────────────────────────────────────────── */
    $people = [];
    foreach (["SELECT u.id, u.name, u.role, u.created_at FROM users u", "SELECT u.id, u.name, u.role, NULL AS created_at FROM users u"] as $sel) {
        $where = $ag
            ? " WHERE u.id = $ag"
            : " WHERE u.status = 'active' AND (u.role = 'customer_relations'
                    OR u.id IN (SELECT assigned_to FROM crm_leads WHERE created_at >= ? AND created_at < ?)
                    OR u.id IN (SELECT created_by FROM crm_activities WHERE created_at >= ? AND created_at < ?))";
        try {
            $st = $db->prepare($sel . $where . ' ORDER BY u.name');
            $st->execute($ag ? [] : [$fromT, $toT, $fromT, $toT]);
            $people = $st->fetchAll(PDO::FETCH_ASSOC);
            break;
        } catch (\Throwable $e) { $people = []; }
    }
    $team = [];
    if ($people) {
        $ids = array_map(static fn($p) => (int)$p['id'], $people);
        $in  = implode(',', $ids);
        $win = crmcWindowStats($db, $ids, $fromT, $toT);
        $now = crmcNowStats($db, $ids, $S['inactive']);
        $types = [];
        foreach ($all("SELECT created_by u, type k, COUNT(*) n FROM crm_activities WHERE created_by IN ($in) AND created_at >= ? AND created_at < ? GROUP BY created_by, type", [$fromT, $toT]) as $r) {
            $types[(int)$r['u']][(string)$r['k']] = (int)$r['n'];
        }
        $assigned = [];
        foreach ($all("SELECT assigned_to u, COUNT(*) n, SUM(stage = 'delivered') won FROM crm_leads WHERE assigned_to IN ($in) AND created_at >= ? AND created_at < ? GROUP BY assigned_to", [$fromT, $toT]) as $r) {
            $assigned[(int)$r['u']] = ['n' => (int)$r['n'], 'won' => (int)$r['won']];
        }
        $won = []; $lost = [];
        foreach ($all("SELECT l.assigned_to u, COUNT(*) n FROM crm_leads l WHERE l.assigned_to IN ($in) AND l.stage = 'delivered' AND $dx >= ? AND $dx < ? GROUP BY l.assigned_to", [$fromT, $toT]) as $r) $won[(int)$r['u']] = (int)$r['n'];
        foreach ($all("SELECT assigned_to u, COUNT(*) n FROM crm_leads WHERE assigned_to IN ($in) AND stage = 'lost' AND updated_at >= ? AND updated_at < ? GROUP BY assigned_to", [$fromT, $toT]) as $r) $lost[(int)$r['u']] = (int)$r['n'];
        $warn = [];
        foreach ($all("SELECT user_id u, COUNT(*) n FROM crm_compliance_warnings WHERE user_id IN ($in) AND created_at >= ? AND created_at < ? GROUP BY user_id", [$fromT, $toT]) as $r) $warn[(int)$r['u']] = (int)$r['n'];

        foreach ($people as $p) {
            $id   = (int)$p['id'];
            $isCr = $p['role'] === 'customer_relations';
            $t    = $isCr ? crmcTargetFor($db, $p, $f['from'], $f['to'], $S['target'], false)['target'] : null;
            $sp   = $perAgent[$id] ?? [];
            $asg  = $assigned[$id] ?? ['n' => 0, 'won' => 0];
            $team[] = [
                'id' => $id, 'name' => (string)$p['name'], 'role' => (string)$p['role'], 'isCr' => $isCr,
                'entered' => $win[$id]['added'], 'target' => $t,
                'met' => $t === null ? null : ($t === 0 || $win[$id]['added'] >= $t),
                'assigned' => $asg['n'], 'conv' => $asg['n'] > 0 ? $asg['won'] / $asg['n'] * 100 : null,
                'activities' => $win[$id]['activities'], 'contacted' => $win[$id]['contacted'],
                'types' => $types[$id] ?? [],
                'speed' => crmaMedian($sp), 'speedN' => count($sp),
                'delivered' => $won[$id] ?? 0, 'lost' => $lost[$id] ?? 0,
                'open' => $now[$id]['open'], 'overdue' => $now[$id]['overdue'], 'inactive' => $now[$id]['inactive'],
                'last_activity' => $now[$id]['last_activity'], 'warnings' => $warn[$id] ?? 0,
            ];
        }
        usort($team, static fn($a, $b) => [$b['isCr'], $b['activities'], $b['entered']] <=> [$a['isCr'], $a['activities'], $a['entered']]);
    }
    $R['team'] = $team;

    /* ── The latest activity ─────────────────────────────────────────────── */
    $R['feed'] = $all("SELECT a.type, a.summary, a.created_at, l.id AS lead_id, l.name AS lead_name, u.name AS user_name
                         FROM crm_activities a
                         LEFT JOIN crm_leads l ON l.id = a.lead_id
                         LEFT JOIN users u ON u.id = a.created_by
                        WHERE a.created_at >= ? AND a.created_at < ? $A
                     ORDER BY a.created_at DESC LIMIT 15", [$fromT, $toT]);
    return $R;
}

/** Change against the comparison period: [text, 'up'|'down'|'flat'] or null. */
function crmaDelta(float $now, float $was): ?array
{
    if ($was == 0.0) return $now > 0 ? ['new', 'up'] : null;
    $pct = ($now - $was) / abs($was) * 100;
    if (abs($pct) < 0.5) return ['0%', 'flat'];
    return [($pct > 0 ? '+' : '') . number_format($pct, abs($pct) < 10 ? 1 : 0) . '%', $pct > 0 ? 'up' : 'down'];
}

/** The report's opening paragraph, in plain words. */
function crmaStory(array $R, array $f, string $who = ''): string
{
    $K = $R['kpi']; $P = $R['prev']; $S = $R['speed']; $D = $R['discipline'];
    $s  = ($who !== '' ? $who . ': ' : '') . number_format($K['added']) . ' new lead' . ($K['added'] === 1 ? ' was' : 's were') . ' added';
    if ($P['added'] > 0) {
        $chg = ($K['added'] - $P['added']) / $P['added'] * 100;
        $s .= ' (' . (abs($chg) < 0.5 ? 'level with' : number_format(abs($chg)) . '% ' . ($chg > 0 ? 'more than' : 'fewer than')) . ' the previous period)';
    }
    $s .= ', and ' . number_format($K['activities']) . ' calls, messages, visits and notes were logged on ' . number_format($K['contacted']) . ' leads.';
    if ($K['delivered'] || $K['lost']) {
        $s .= ' ' . $K['delivered'] . ' lead' . ($K['delivered'] === 1 ? '' : 's') . ' ended in a delivery and ' . $K['lost'] . ' ' . ($K['lost'] === 1 ? 'was' : 'were') . ' lost'
            . ($K['winRate'] !== null ? ', a ' . number_format($K['winRate']) . '% win rate' : '') . '.';
    }
    if ($S['total'] > 0) {
        $s .= ' New leads were first contacted after ' . crmaDuration($S['median']) . ' (median); '
            . number_format((float)$S['withinPct']) . '% within a day' . ($S['never'] ? ', and ' . $S['never'] . ' not at all yet' : '') . '.';
    }
    if ($D['open'] > 0) {
        $s .= ' Of ' . number_format($D['open']) . ' open leads, ' . number_format($D['overdue']) . ' have an overdue follow-up and '
            . number_format($D['inactive']) . ' have had no contact for ' . (int)$R['settings']['inactive'] . ' days or more.';
    }
    return $s;
}

} // function_exists('crmaFilters')
