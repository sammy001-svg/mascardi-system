<?php
/**
 * The Sales & CRM dashboard's figures, worked out in one place.
 *
 * Whose leads: a Customer Relations agent sees their own, which is what every
 * page behind the dashboard lists for them; everybody else sees the whole book.
 *
 * The figures say what they count in the panel's own words:
 *
 *   Active leads        not lost and not delivered
 *   Follow-ups due      an active lead whose follow-up date is today or past
 *   Reserved            a deposit taken this month (deposit_date)
 *   Delivered           delivered this month, dated as the Delivered Cars
 *                       report dates it: delivered_at, else converted_at, else
 *                       the last update
 *
 * Dates are compared in the database. PHP runs UTC here and MySQL runs Nairobi
 * time, so a day or a month worked out in PHP is three hours adrift.
 *
 * Every read is guarded: a table that is not there yet costs its own panel,
 * never the page. The agent's own id is the only value ever written into the
 * SQL directly, and it is cast to an integer first.
 */

if (!function_exists('crmDashData')) {

function crmdNum(PDO $db, string $sql, array $args = []): float
{
    try { $st = $db->prepare($sql); $st->execute($args); return (float)$st->fetchColumn(); }
    catch (\Throwable $e) { error_log('crm dashboard: ' . $e->getMessage()); return 0.0; }
}

function crmdRows(PDO $db, string $sql, array $args = []): array
{
    try { $st = $db->prepare($sql); $st->execute($args); return $st->fetchAll(PDO::FETCH_ASSOC); }
    catch (\Throwable $e) { error_log('crm dashboard: ' . $e->getMessage()); return []; }
}

/** This period against the last, as the chip beside a figure says it. */
function crmdChip(float $now, float $was): ?array
{
    if ($was <= 0) return $now > 0 ? ['New this month', 'up', 'nothing in the same period last month'] : null;
    $pct = ($now - $was) / $was * 100;
    if (abs($pct) < 0.5) return ['0%', 'flat', 'the same as last month'];
    return [($pct > 0 ? '+' : '') . round($pct) . '%', $pct > 0 ? 'up' : 'down', 'against last month'];
}

function crmdAgo(?string $ts, int $now): string
{
    $t = $ts ? strtotime($ts) : 0;
    if (!$t) return '';
    $s = max(0, $now - $t);
    if ($s < 60)     return 'just now';
    if ($s < 3600)   return floor($s / 60) . ' min ago';
    if ($s < 86400)  return floor($s / 3600) . ' hrs ago';
    if ($s < 604800) return floor($s / 86400) . ' days ago';
    return date('j M', $t);
}

/** The stages, in pipeline order, with the tone each one wears. */
function crmdStages(): array
{
    return [
        'new'          => ['New',          'mute'],
        'hot'          => ['Hot',          'critical'],
        'lukewarm'     => ['Lukewarm',     'warn'],
        'cold'         => ['Cold',         'sky'],
        'reserved'     => ['Reserved',     'plum'],
        'import_order' => ['Import order', 'serious'],
        'delivered'    => ['Delivered',    'good'],
        'lost'         => ['Lost',         'mute'],
    ];
}

function crmdSources(): array
{
    return [
        'walk_in'  => 'Walk-in',  'referral'   => 'Referral',   'facebook' => 'Facebook',
        'instagram'=> 'Instagram','website'    => 'Website',    'phone_call' => 'Phone call',
        'whatsapp' => 'WhatsApp', 'other'      => 'Other',
    ];
}

/**
 * Everything the dashboard shows.
 *
 * @param array  $me      the signed-in user
 * @param string $period  'month' | '30' | '90', for the leads-in chart
 * @param string $calYm   YYYY-MM for the calendar, '' for this month
 */
function crmDashData(PDO $db, array $me, string $period = 'month', string $calYm = ''): array
{
    $uid  = (int)($me['id'] ?? 0);
    $role = (string)($me['role'] ?? '');
    $mine = $role === 'customer_relations';
    $W    = $mine ? ' AND l.assigned_to = ' . $uid : '';   // an integer, never user text

    $now   = new DateTimeImmutable((string)($db->query('SELECT NOW()')->fetchColumn() ?: 'now'));
    $today = $now->setTime(0, 0);
    $mFrom = $today->modify('first day of this month');
    $mTo   = $mFrom->modify('last day of this month');
    $pFrom = $mFrom->modify('-1 month');
    $pTo   = $pFrom->modify('last day of this month');
    $M = [$mFrom->format('Y-m-d'), $mTo->format('Y-m-d')];
    $P = [$pFrom->format('Y-m-d'), $pTo->format('Y-m-d')];
    $nowTs = $now->getTimestamp();

    // ── The four figures ────────────────────────────────────────────────────
    $active   = crmdNum($db, "SELECT COUNT(*) FROM crm_leads l WHERE l.stage NOT IN ('lost','delivered') $W");
    $newWeek  = crmdNum($db, "SELECT COUNT(*) FROM crm_leads l WHERE l.created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY) $W");
    $due      = crmdNum($db, "SELECT COUNT(*) FROM crm_leads l WHERE l.follow_up_date <= CURDATE() AND l.stage NOT IN ('lost','delivered') $W");
    $overdue  = crmdNum($db, "SELECT COUNT(*) FROM crm_leads l WHERE l.follow_up_date <  CURDATE() AND l.stage NOT IN ('lost','delivered') $W");
    $resSql   = "SELECT COUNT(*) FROM crm_leads l WHERE l.deposit_date BETWEEN ? AND ? $W";
    $resNow   = crmdNum($db, $resSql, $M);
    $resWas   = crmdNum($db, $resSql, $P);
    $delExpr  = "DATE(COALESCE(l.delivered_at, l.converted_at, l.updated_at))";
    $delSql   = "SELECT COUNT(*) FROM crm_leads l WHERE l.stage = 'delivered' AND $delExpr BETWEEN ? AND ? $W";
    $delNow   = crmdNum($db, $delSql, $M);
    $delWas   = crmdNum($db, $delSql, $P);
    $lostNow  = crmdNum($db, "SELECT COUNT(*) FROM crm_leads l WHERE l.stage = 'lost' AND DATE(l.updated_at) BETWEEN ? AND ? $W", $M);
    $pipeVal  = crmdNum($db, "SELECT COALESCE(SUM(l.budget),0) FROM crm_leads l WHERE l.stage NOT IN ('lost','delivered') $W");

    $b = BASE_URL;
    $stats = [
        ['Active leads', $active,
         $newWeek > 0 ? ['+' . (int)$newWeek . ' this week', 'up', 'leads added in the last seven days'] : null,
         'fa-user-group', 't1', $b . '/modules/crm/leads.php?clear=1'],
        ['Follow-ups due', $due,
         $overdue > 0 ? [(int)$overdue . ' overdue', 'down', 'follow-up date already past'] : ($due > 0 ? null : ['All on track', 'flat', 'nothing due or overdue']),
         'fa-phone-volume', 't2', $b . '/modules/crm/my_tasks.php?tab=' . ($overdue > 0 ? 'overdue' : 'today')],
        ['Reserved this month', $resNow, crmdChip($resNow, $resWas),
         'fa-bookmark', 't3', $b . '/modules/reservations/index.php'],
        ['Delivered this month', $delNow, crmdChip($delNow, $delWas),
         'fa-key', 't4', $b . '/modules/delivered_cars/index.php'],
    ];

    // ── Leads coming in, by day ─────────────────────────────────────────────
    if ($period === 'month') {
        $from = $mFrom;
    } else {
        $from = $today->modify('-' . (int)$period . ' days');
    }
    $byDay = array_column(crmdRows($db, "
        SELECT DATE(l.created_at) d, COUNT(*) n FROM crm_leads l
         WHERE DATE(l.created_at) BETWEEN ? AND ? $W
      GROUP BY DATE(l.created_at)", [$from->format('Y-m-d'), $today->format('Y-m-d')]), 'n', 'd');
    $lineLabels = $linePoints = $lineDates = [];
    for ($d = $from; $d <= $today; $d = $d->modify('+1 day')) {
        $iso = $d->format('Y-m-d');
        $lineDates[]  = $iso;
        $lineLabels[] = $d->format('j M');
        $linePoints[] = (int)($byDay[$iso] ?? 0);
    }

    // ── The calendar: follow-ups due and test drives booked ─────────────────
    $cal = DateTimeImmutable::createFromFormat('!Y-m', $calYm) ?: $mFrom;
    $cFrom = $cal->modify('first day of this month');
    $cTo   = $cFrom->modify('last day of this month');
    $C = [$cFrom->format('Y-m-d'), $cTo->format('Y-m-d')];
    $calDays = [];
    foreach (crmdRows($db, "
        SELECT l.id, l.name, l.phone, l.stage, l.interested_in, l.follow_up_date d
          FROM crm_leads l
         WHERE l.follow_up_date BETWEEN ? AND ? AND l.stage NOT IN ('lost','delivered') $W
      ORDER BY l.follow_up_date, l.name", $C) as $r) {
        $calDays[$r['d']]['fu'][] = [
            'name' => (string)$r['name'],
            'sub'  => trim((string)($r['interested_in'] ?: $r['phone'] ?: '')),
            'stage'=> (string)$r['stage'],
            'url'  => $b . '/modules/crm/view_lead.php?id=' . (int)$r['id'],
        ];
    }
    foreach (crmdRows($db, "
        SELECT td.id, td.scheduled_date d, td.scheduled_time t, td.status, l.id lead_id, l.name,
               c.make, c.model, c.registration_number
          FROM crm_test_drives td
          JOIN crm_leads l ON l.id = td.lead_id
     LEFT JOIN cars c ON c.id = td.car_id
         WHERE td.scheduled_date BETWEEN ? AND ? AND td.status IN ('scheduled','completed') $W
      ORDER BY td.scheduled_date, td.scheduled_time", $C) as $r) {
        $calDays[$r['d']]['td'][] = [
            'name'   => (string)$r['name'],
            'time'   => substr((string)$r['t'], 0, 5),
            'sub'    => trim(($r['make'] ?? '') . ' ' . ($r['model'] ?? '') . ($r['registration_number'] ? ' · ' . strtoupper((string)$r['registration_number']) : '')),
            'status' => (string)$r['status'],
            'url'    => $b . '/modules/crm/view_lead.php?id=' . (int)$r['lead_id'],
        ];
    }

    // ── What has just come in ───────────────────────────────────────────────
    $latest = crmdRows($db, "
        SELECT l.id, l.name, l.stage, l.source, l.interested_in, l.created_at, u.name agent
          FROM crm_leads l
     LEFT JOIN users u ON u.id = l.assigned_to
         WHERE 1 $W
      ORDER BY l.created_at DESC, l.id DESC
         LIMIT 5");
    foreach ($latest as &$r) $r['ago'] = crmdAgo($r['created_at'], $nowTs);
    unset($r);

    // ── The pipeline, stage by stage ────────────────────────────────────────
    $stageRows = crmdRows($db, "
        SELECT l.stage, COUNT(*) n, COALESCE(SUM(l.budget),0) v
          FROM crm_leads l
         WHERE l.stage NOT IN ('lost','delivered') $W
      GROUP BY l.stage");
    $stageMap = [];
    foreach ($stageRows as $r) $stageMap[(string)$r['stage']] = ['n' => (int)$r['n'], 'v' => (float)$r['v']];
    $pipeline = [];
    foreach (crmdStages() as $key => [$label, $tone]) {
        if (in_array($key, ['delivered', 'lost'], true)) continue;
        if (!isset($stageMap[$key]) && !in_array($key, ['hot', 'lukewarm', 'cold', 'reserved'], true)) continue;
        $pipeline[] = ['key' => $key, 'label' => $label, 'tone' => $tone,
                       'n' => $stageMap[$key]['n'] ?? 0, 'v' => $stageMap[$key]['v'] ?? 0.0];
        unset($stageMap[$key]);
    }
    foreach ($stageMap as $key => $s) {      // a stage this list does not know yet
        $pipeline[] = ['key' => $key, 'label' => ucwords(str_replace('_', ' ', $key)) ?: 'Unstaged', 'tone' => 'mute', 'n' => $s['n'], 'v' => $s['v']];
    }
    $pipeMax = max(1, ...array_map(fn($s) => $s['n'], $pipeline ?: [['n' => 0]]));

    // ── Where leads come from (90 days) ─────────────────────────────────────
    $srcNames = crmdSources();
    $sources = [];
    foreach (crmdRows($db, "
        SELECT COALESCE(NULLIF(l.source,''),'other') s, COUNT(*) n FROM crm_leads l
         WHERE l.created_at >= DATE_SUB(CURDATE(), INTERVAL 90 DAY) $W
      GROUP BY s ORDER BY n DESC") as $r) {
        $sources[] = ['key' => (string)$r['s'], 'label' => $srcNames[$r['s']] ?? ucwords(str_replace('_', ' ', (string)$r['s'])), 'n' => (int)$r['n']];
    }
    // Five slices and the rest together: a pie of nine slivers says nothing.
    if (count($sources) > 5) {
        $rest = array_slice($sources, 4);
        $sources = array_slice($sources, 0, 4);
        $sources[] = ['key' => '', 'label' => 'Everything else', 'n' => array_sum(array_column($rest, 'n'))];
    }
    $srcTotal = array_sum(array_column($sources, 'n'));

    // ── The follow-up queue ─────────────────────────────────────────────────
    $queue = crmdRows($db, "
        SELECT l.id, l.name, l.phone, l.stage, l.interested_in, l.follow_up_date,
               DATEDIFF(l.follow_up_date, CURDATE()) days_out, u.name agent
          FROM crm_leads l
     LEFT JOIN users u ON u.id = l.assigned_to
         WHERE l.follow_up_date IS NOT NULL AND l.stage NOT IN ('lost','delivered') $W
      ORDER BY l.follow_up_date ASC, l.updated_at DESC
         LIMIT 6");

    // ── Recent activity ─────────────────────────────────────────────────────
    $actWhere = $mine ? 'WHERE a.created_by = ' . $uid : '';
    $activity = crmdRows($db, "
        SELECT a.type, a.summary, a.created_at, l.id lead_id, l.name lead_name, u.name who
          FROM crm_activities a
     LEFT JOIN crm_leads l ON l.id = a.lead_id
     LEFT JOIN users u ON u.id = a.created_by
          $actWhere
      ORDER BY a.created_at DESC, a.id DESC
         LIMIT 6");
    foreach ($activity as &$r) $r['ago'] = crmdAgo($r['created_at'], $nowTs);
    unset($r);

    // ── The team this month (for whoever runs it) ───────────────────────────
    $team = [];
    if (!$mine) {
        $team = crmdRows($db, "
            SELECT u.id, u.name, u.role,
                   COALESCE(SUM(l.stage NOT IN ('lost','delivered')), 0) open_n,
                   COALESCE(SUM(l.stage NOT IN ('lost','delivered') AND l.follow_up_date < CURDATE()), 0) late_n,
                   COALESCE(SUM(l.deposit_date BETWEEN ? AND ?), 0) res_n,
                   COALESCE(SUM(l.stage = 'delivered' AND DATE(COALESCE(l.delivered_at, l.converted_at, l.updated_at)) BETWEEN ? AND ?), 0) del_n
              FROM users u
         LEFT JOIN crm_leads l ON l.assigned_to = u.id
             WHERE u.status = 'active'
               AND u.role IN ('customer_relations','sales_person','sales_officer','sales_manager')
          GROUP BY u.id, u.name, u.role
          ORDER BY del_n DESC, res_n DESC, open_n DESC, u.name
             LIMIT 6", [$M[0], $M[1], $M[0], $M[1]]);
    }

    // ── The agent's own month ───────────────────────────────────────────────
    $myMonth = [
        'activities' => (int)crmdNum($db, "SELECT COUNT(*) FROM crm_activities WHERE created_by = ? AND DATE(created_at) BETWEEN ? AND ?", [$uid, $M[0], $M[1]]),
        'calls'      => (int)crmdNum($db, "SELECT COUNT(*) FROM crm_activities WHERE created_by = ? AND type IN ('call','whatsapp') AND DATE(created_at) BETWEEN ? AND ?", [$uid, $M[0], $M[1]]),
        'delivered'  => (int)crmdNum($db, "SELECT COUNT(*) FROM crm_leads l WHERE l.assigned_to = ? AND l.stage = 'delivered' AND $delExpr BETWEEN ? AND ?", [$uid, $M[0], $M[1]]),
        'target'     => crmdRows($db, "SELECT * FROM crm_targets WHERE user_id = ? AND month = ? LIMIT 1", [$uid, $mFrom->format('Y-m')])[0] ?? null,
    ];

    // ── What needs a person ─────────────────────────────────────────────────
    $noDate   = crmdNum($db, "SELECT COUNT(*) FROM crm_leads l WHERE l.stage = 'hot' AND l.follow_up_date IS NULL $W");
    $stale    = crmdNum($db, "
        SELECT COUNT(*) FROM crm_leads l
         WHERE l.stage NOT IN ('lost','delivered') AND l.created_at < DATE_SUB(NOW(), INTERVAL 7 DAY) $W
           AND NOT EXISTS (SELECT 1 FROM crm_activities a WHERE a.lead_id = l.id AND a.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY))");
    $tdToday  = crmdNum($db, "SELECT COUNT(*) FROM crm_test_drives td JOIN crm_leads l ON l.id = td.lead_id
                               WHERE td.scheduled_date = CURDATE() AND td.status = 'scheduled' $W");
    $unowned  = $mine ? 0 : crmdNum($db, "SELECT COUNT(*) FROM crm_leads l WHERE l.stage NOT IN ('lost','delivered') AND (l.assigned_to IS NULL OR l.assigned_to = 0)");
    $pendingRes = 0;
    if (in_array($role, ['admin', 'super_admin'], true)) {
        $pendingRes = crmdNum($db, "SELECT COUNT(*) FROM crm_leads WHERE reservation_status = 'pending_approval'");
    }
    $inquiries = crmdNum($db, "SELECT COUNT(*) FROM showroom_inquiries WHERE status = 'new'");
    $importsLate = crmdNum($db, "SELECT COUNT(*) FROM crm_leads l WHERE l.stage = 'import_order'
                                  AND l.expected_arrival_date IS NOT NULL AND l.expected_arrival_date < CURDATE() $W");

    return [
        'now' => $now, 'today' => $today, 'mine' => $mine,
        'stats' => $stats, 'pipeVal' => $pipeVal, 'lostNow' => (int)$lostNow, 'delNow' => (int)$delNow,
        'line' => ['labels' => $lineLabels, 'points' => $linePoints, 'dates' => $lineDates, 'total' => array_sum($linePoints)],
        'cal' => ['month' => $cFrom, 'days' => $calDays],
        'latest' => $latest, 'pipeline' => $pipeline, 'pipeMax' => $pipeMax,
        'sources' => $sources, 'srcTotal' => $srcTotal,
        'queue' => $queue, 'activity' => $activity, 'team' => $team, 'myMonth' => $myMonth,
        'attn' => [
            'overdue' => (int)$overdue, 'noDate' => (int)$noDate, 'stale' => (int)$stale,
            'tdToday' => (int)$tdToday, 'unowned' => (int)$unowned, 'pendingRes' => (int)$pendingRes,
            'inquiries' => (int)$inquiries, 'importsLate' => (int)$importsLate,
        ],
    ];
}

/**
 * Photographs of the stock for sale, for the welcome banner: one per vehicle,
 * still in the yard, newest first, every file opened before it is offered (a
 * half-finished upload is a header with nothing behind it) and nothing under
 * 640px wide. At most six files are opened.
 */
function crmdHeroPhotos(PDO $db): array
{
    $pick = fn(string $order): array => crmdRows($db, "
        SELECT c.id, c.make, c.model, c.year, c.registration_number, ci.file_path
          FROM cars c
          JOIN car_images ci ON ci.id = (SELECT ci2.id FROM car_images ci2 WHERE ci2.car_id = c.id {$order} LIMIT 1)
         WHERE COALESCE(c.status, '') NOT IN ('sold', 'archived', 'delivered')
      ORDER BY c.id DESC
         LIMIT 16");
    $rows = $pick('ORDER BY ci2.sort_order ASC, ci2.is_primary DESC, ci2.id ASC')
         ?: $pick('ORDER BY ci2.is_primary DESC, ci2.id ASC');
    $out = [];
    foreach ($rows as $r) {
        if (empty($r['file_path'])) continue;
        $size = @getimagesize(BASE_PATH . '/uploads/cars/' . $r['file_path']);
        if (!$size || (int)$size[0] < 640) continue;
        $r['caption'] = trim(($r['year'] ? $r['year'] . ' ' : '') . ($r['make'] ?? '') . ' ' . ($r['model'] ?? ''));
        $out[] = $r;
        if (count($out) === 6) break;
    }
    return $out;
}

} // function_exists('crmDashData')
