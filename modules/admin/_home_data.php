<?php
/**
 * The admin dashboard's figures, worked out in one place.
 *
 * Every panel on the admin home reads from here, and each figure says what it
 * counts in the same words the panel uses:
 *
 *   Cars in workshop   on the floor now (includes/workshop_floor.php: checked
 *                      in with a job card under way), the same figure as the
 *                      workshop dashboard; with the cars that came in this month
 *   Reservations       leads reserved (deposit taken) this month
 *   Deliveries         leads delivered this month, dated the way the
 *                      Delivered Cars report dates them
 *   LPOs               purchase orders raised this month, cancelled ones excluded
 *
 * Dates are compared inside the database. PHP runs UTC on the server and MySQL
 * runs Nairobi time, so a month worked out in PHP is three hours adrift, which
 * on the first and last day of a month is a whole month wrong. The workshop
 * dashboard and reports follow the same rule.
 *
 * Every read is guarded: a table that is not there yet on some install costs
 * its own panel, never the page.
 */

if (!function_exists('admHomeData')) {

/** One number, or 0 when the table it counts is not there. */
function admNum(PDO $db, string $sql, array $args = []): float
{
    try { $st = $db->prepare($sql); $st->execute($args); return (float)$st->fetchColumn(); }
    catch (\Throwable $e) { error_log('admin home: ' . $e->getMessage()); return 0.0; }
}

/** Rows, or none when the table they read is not there. */
function admRows(PDO $db, string $sql, array $args = []): array
{
    try { $st = $db->prepare($sql); $st->execute($args); return $st->fetchAll(PDO::FETCH_ASSOC); }
    catch (\Throwable $e) { error_log('admin home: ' . $e->getMessage()); return []; }
}

/**
 * This month against last month, as the chip under a figure says it.
 * A count of nothing last month is not "+∞%": it is new, and says so.
 */
function admDelta(float $now, float $was): array
{
    if ($was <= 0 && $now <= 0) return ['text' => 'No change', 'dir' => 'flat'];
    if ($was <= 0)               return ['text' => 'New this month', 'dir' => 'up'];
    $pct = ($now - $was) / $was * 100;
    if (abs($pct) < 0.05)        return ['text' => '0.0%', 'dir' => 'flat'];
    return ['text' => number_format(abs($pct), 1) . '%', 'dir' => $pct > 0 ? 'up' : 'down'];
}

/** Lead stages in pipeline order, with the colour role each one wears. */
function admLeadStages(): array
{
    return [
        'hot'       => ['Hot',       'hot'],
        'lukewarm'  => ['Lukewarm',  'warm'],
        'cold'      => ['Cold',      'cold'],
        'reserved'  => ['Reserved',  'reserved'],
        'delivered' => ['Delivered', 'done'],
        'lost'      => ['Lost',      'lost'],
    ];
}

function admInitials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $out = '';
    foreach (array_slice($parts, 0, 2) as $p) $out .= mb_strtoupper(mb_substr($p, 0, 1));
    return $out !== '' ? $out : '?';
}

function admShortMoney(float $v): string
{
    $a = abs($v);
    if ($a >= 1e6) return 'KES ' . rtrim(rtrim(number_format($v / 1e6, 2), '0'), '.') . 'M';
    if ($a >= 1e3) return 'KES ' . number_format($v / 1e3, $a >= 1e5 ? 0 : 1) . 'K';
    return 'KES ' . number_format($v);
}

/**
 * The welcome banner: the three figures the office banner always carried, and
 * the yard's own photographs to set behind them.
 *
 * The figures keep the definitions they had on the old banner, so the numbers
 * people are used to reading there do not change under them:
 *
 *   Total fleet     every vehicle on the books
 *   Open jobs       job cards not completed and not cancelled
 *   Revenue (MTD)   paid invoices raised this month
 *
 * Photographs are chosen the way the workshop's banner chooses them: one per
 * vehicle, stock still in the yard, the newest first, and every file opened
 * before it is offered. A half-finished upload leaves a file with a JPEG header
 * and nothing behind it, and a thumbnail stretched across a banner is not a
 * photograph of a car, so both are left out. At most six files are opened.
 */
function admHero(PDO $db): array
{
    $fleet   = (int)admNum($db, "SELECT COUNT(*) FROM cars");
    $inStock = (int)admNum($db, "SELECT COUNT(*) FROM cars WHERE COALESCE(status, '') NOT IN ('sold', 'archived')");
    $open    = (int)admNum($db, "SELECT COUNT(*) FROM workshop_jobs WHERE status NOT IN ('completed', 'cancelled')");
    $revenue = admNum($db, "SELECT COALESCE(SUM(total), 0) FROM invoices
                             WHERE status = 'paid'
                               AND created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
                               AND created_at <  DATE_FORMAT(CURDATE(), '%Y-%m-01') + INTERVAL 1 MONTH");

    // $order names columns, which no bound parameter can do; it is only ever
    // one of the two literals below.
    $pick = fn(string $order): array => admRows($db, "
        SELECT c.id, c.make, c.model, c.year, c.registration_number, ci.file_path
          FROM cars c
          JOIN car_images ci ON ci.id = (SELECT ci2.id FROM car_images ci2 WHERE ci2.car_id = c.id {$order} LIMIT 1)
         WHERE COALESCE(c.status, '') NOT IN ('sold', 'archived')
      ORDER BY c.id DESC
         LIMIT 16");
    // sort_order came with gallery reordering; an install without it yet falls
    // back to the order every query used before it existed.
    $rows = $pick('ORDER BY ci2.sort_order ASC, ci2.is_primary DESC, ci2.id ASC')
         ?: $pick('ORDER BY ci2.is_primary DESC, ci2.id ASC');

    $photos = [];
    foreach ($rows as $r) {
        if (empty($r['file_path'])) continue;
        $size = @getimagesize(BASE_PATH . '/uploads/cars/' . $r['file_path']);
        if (!$size || (int)$size[0] < 640) continue;
        $r['caption'] = trim(($r['year'] ? $r['year'] . ' ' : '') . ($r['make'] ?? '') . ' ' . ($r['model'] ?? ''));
        $photos[] = $r;
        if (count($photos) === 6) break;
    }

    return ['fleet' => $fleet, 'inStock' => $inStock, 'openJobs' => $open, 'revenue' => $revenue, 'photos' => $photos];
}

/**
 * Everything the admin home shows.
 *
 * @param string $calMonth  YYYY-MM of the calendar month to show, '' for this month
 */
function admHomeData(PDO $db, string $calMonth = ''): array
{
    // ── The month, settled by the database ──────────────────────────────────
    $today  = new DateTimeImmutable((string)$db->query('SELECT CURDATE()')->fetchColumn());
    $mFrom  = $today->modify('first day of this month');
    $mTo    = $mFrom->modify('last day of this month');
    $pFrom  = $mFrom->modify('-1 month');
    $pTo    = $pFrom->modify('last day of this month');
    $M  = [$mFrom->format('Y-m-d'), $mTo->format('Y-m-d')];
    $P  = [$pFrom->format('Y-m-d'), $pTo->format('Y-m-d')];

    // ── 1. Cars in the workshop: on the floor now, as the workshop counts them ─
    /* A level, not a flow: nothing records when a car left the floor, so there
       is no honest figure for last month to set it against. Beside it go the
       cars that came in this week; under it, those that came in this month. */
    require_once BASE_PATH . '/includes/workshop_floor.php';
    $onFloor  = wsFloorCount($db);
    $inWeek   = wsFloorArrivals($db, 7);
    $carsNow  = admNum($db, "SELECT COUNT(DISTINCT car_id) FROM workshop_jobs
                              WHERE status <> 'cancelled' AND DATE(created_at) BETWEEN ? AND ?", $M);

    // ── 2. Reservations taken this month ────────────────────────────────────
    $resSql = "SELECT COUNT(*) FROM crm_leads WHERE deposit_date BETWEEN ? AND ?";
    $resNow = admNum($db, $resSql, $M);
    $resWas = admNum($db, $resSql, $P);
    $resActive = 0;
    $resWhere  = "l.stage = 'reserved'";
    try {
        require_once BASE_PATH . '/modules/reservations/_bootstrap.php';
        $resWhere  = reservationsWhere($db, 'l');
        $resActive = reservationsCount($db);
    } catch (\Throwable $e) {
        $resActive = (int)admNum($db, "SELECT COUNT(*) FROM crm_leads l WHERE $resWhere");
    }

    // ── 3. Deliveries this month, dated as the Delivered Cars report dates them
    $delExpr = "COALESCE(delivered_at, converted_at, updated_at)";
    $delSql  = "SELECT COUNT(*) FROM crm_leads WHERE stage = 'delivered' AND DATE($delExpr) BETWEEN ? AND ?";
    $delNow  = admNum($db, $delSql, $M);
    $delWas  = admNum($db, $delSql, $P);
    $delTarget = admNum($db, "SELECT target_value FROM kpi_targets WHERE metric_key = 'cars_sold' AND target_month = ? AND target_year = ?",
                        [(int)$mFrom->format('n'), (int)$mFrom->format('Y')]);

    // ── 4. LPOs raised this month ───────────────────────────────────────────
    $lpoSql = "SELECT COUNT(*) FROM lpo WHERE date BETWEEN ? AND ? AND status <> 'cancelled'";
    $lpoNow = admNum($db, $lpoSql, $M);
    $lpoWas = admNum($db, $lpoSql, $P);
    $lpoVal = admNum($db, "SELECT COALESCE(SUM(total), 0) FROM lpo WHERE date BETWEEN ? AND ? AND status <> 'cancelled'", $M);

    $kpis = [
        ['key' => 'cars', 'label' => 'Total Cars in Workshop', 'value' => number_format($onFloor), 'icon' => 'fa-car-side',
         'delta' => $inWeek > 0 ? ['text' => '+' . number_format($inWeek) . ' this week', 'dir' => 'up']
                                : ['text' => 'None in this week', 'dir' => 'flat'],
         'foot_icon' => 'fa-screwdriver-wrench', 'foot' => number_format($carsNow) . ' came in this month',
         'href' => BASE_URL . '/modules/cars/index.php?section=workshop'],
        ['key' => 'res', 'label' => 'Total Reservations', 'value' => number_format($resNow), 'icon' => 'fa-bookmark',
         'delta' => admDelta($resNow, $resWas),
         'foot_icon' => 'fa-hourglass-half', 'foot' => number_format($resActive) . ' held right now',
         'href' => BASE_URL . '/modules/reservations/index.php'],
        ['key' => 'del', 'label' => 'Total Delivery', 'value' => number_format($delNow), 'icon' => 'fa-truck-ramp-box',
         'delta' => admDelta($delNow, $delWas),
         'target' => $delTarget > 0 ? $delTarget : null,
         'foot_icon' => 'fa-bullseye',
         'foot' => $delTarget > 0
             ? number_format($delNow) . ' of ' . number_format($delTarget) . ' target'
             : 'No delivery target set',
         'href' => BASE_URL . '/modules/delivered_cars/index.php'],
        ['key' => 'lpo', 'label' => 'LPO This Month', 'value' => number_format($lpoNow), 'icon' => 'fa-file-contract',
         'delta' => admDelta($lpoNow, $lpoWas),
         'foot_icon' => 'fa-coins', 'foot' => admShortMoney($lpoVal) . ' ordered',
         'href' => BASE_URL . '/modules/lpo/index.php'],
    ];

    // ── Leads status ────────────────────────────────────────────────────────
    $leads = admRows($db, "
        SELECT l.id, l.name, l.stage, l.interested_in, l.budget, l.follow_up_date, l.deposit_amount, l.updated_at,
               c.make, c.model, c.year, u.name AS agent
          FROM crm_leads l
     LEFT JOIN cars  c ON c.id = l.pinned_car_id
     LEFT JOIN users u ON u.id = l.assigned_to
      ORDER BY l.updated_at DESC, l.id DESC
         LIMIT 8");
    $stageCounts = array_fill_keys(array_keys(admLeadStages()), 0);
    foreach (admRows($db, "SELECT stage, COUNT(*) n FROM crm_leads WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY stage", $M) as $r) {
        if (isset($stageCounts[$r['stage']])) $stageCounts[$r['stage']] = (int)$r['n'];
    }
    $leadsMonth = (int)admNum($db, "SELECT COUNT(*) FROM crm_leads WHERE DATE(created_at) BETWEEN ? AND ?", $M);

    // ── Service bookings calendar ───────────────────────────────────────────
    $cal = DateTimeImmutable::createFromFormat('!Y-m', $calMonth) ?: $mFrom;
    $calFrom = $cal->modify('first day of this month');
    $calTo   = $calFrom->modify('last day of this month');
    // The same date the bookings list filters on, so a day's count agrees
    // with the list that clicking it opens.
    $bDate = "COALESCE(sb.preferred_date, sb.booking_date, DATE(sb.created_at))";
    $days  = [];
    foreach (admRows($db, "
        SELECT sb.id, sb.booking_number, sb.client_name, sb.car_make, sb.car_model, sb.car_registration,
               sb.service_type, sb.preferred_time, sb.status, $bDate AS d
          FROM service_bookings sb
         WHERE $bDate BETWEEN ? AND ? AND sb.status <> 'cancelled'
      ORDER BY d, sb.preferred_time, sb.id", [$calFrom->format('Y-m-d'), $calTo->format('Y-m-d')]) as $b) {
        $days[$b['d']][] = [
            'no'      => (string)$b['booking_number'],
            'client'  => (string)($b['client_name'] ?: 'Walk-in'),
            'vehicle' => trim(($b['car_make'] ?? '') . ' ' . ($b['car_model'] ?? '')),
            'reg'     => strtoupper((string)($b['car_registration'] ?? '')),
            'service' => trim(str_replace(['[', ']', '"'], '', (string)$b['service_type'])),
            'time'    => substr((string)($b['preferred_time'] ?? ''), 0, 5),
            'status'  => (string)$b['status'],
            'url'     => BASE_URL . '/modules/service_bookings/view.php?id=' . (int)$b['id'],
        ];
    }
    $weekFrom = $today->modify('monday this week')->format('Y-m-d');
    $weekTo   = $today->modify('sunday this week')->format('Y-m-d');
    $bookingsWeek = (int)admNum($db, "SELECT COUNT(*) FROM service_bookings sb WHERE $bDate BETWEEN ? AND ? AND sb.status <> 'cancelled'",
                                [$weekFrom, $weekTo]);

    // ── Revenue, last 7 days: paid invoices, as the dashboard has always counted it
    $rFrom = $today->modify('-6 days');
    $byDay = [];
    foreach (admRows($db, "SELECT DATE(created_at) d, SUM(total) t, COUNT(*) n FROM invoices
                            WHERE status = 'paid' AND DATE(created_at) BETWEEN ? AND ? GROUP BY DATE(created_at)",
                      [$rFrom->format('Y-m-d'), $today->format('Y-m-d')]) as $r) {
        $byDay[$r['d']] = ['t' => (float)$r['t'], 'n' => (int)$r['n']];
    }
    $bars = []; $week = 0.0; $paidN = 0;
    for ($d = $rFrom; $d <= $today; $d = $d->modify('+1 day')) {
        $k = $d->format('Y-m-d');
        $t = $byDay[$k]['t'] ?? 0.0;
        $bars[] = ['label' => $d->format('D'), 'date' => $d->format('D j M'), 'value' => $t, 'today' => $k === $today->format('Y-m-d')];
        $week += $t; $paidN += $byDay[$k]['n'] ?? 0;
    }
    $prevWeek = admNum($db, "SELECT COALESCE(SUM(total),0) FROM invoices WHERE status = 'paid' AND DATE(created_at) BETWEEN ? AND ?",
                       [$rFrom->modify('-7 days')->format('Y-m-d'), $rFrom->modify('-1 day')->format('Y-m-d')]);
    $revenue = [
        'range' => $rFrom->format('M j') . ' – ' . $today->format('M j'),
        'total' => $week, 'delta' => admDelta($week, $prevWeek), 'bars' => $bars,
        'max'   => max(array_column($bars, 'value') ?: [0]),
        'avg'   => $week / 7, 'paid' => $paidN, 'prev' => $prevWeek,
    ];

    // ── Recent reservations ─────────────────────────────────────────────────
    $reservations = admRows($db, "
        SELECT l.id, l.name, l.phone, l.email, l.stage, l.reservation_status, l.deposit_amount, l.deposit_date, l.due_date,
               c.make, c.model, c.year, c.registration_number
          FROM crm_leads l
     LEFT JOIN cars c ON c.id = l.pinned_car_id
         WHERE ($resWhere) OR l.deposit_date IS NOT NULL
      ORDER BY COALESCE(l.deposit_date, DATE(l.updated_at)) DESC, l.id DESC
         LIMIT 5");

    // ── Vehicles in the workshop now ────────────────────────────────────────
    $vehicles = admRows($db, "
        SELECT j.id, j.job_number, j.status, j.priority, j.start_date, j.end_date, DATE(j.created_at) AS opened,
               c.id AS car_id, c.make, c.model, c.year, c.registration_number, m.name AS mechanic,
               (SELECT ci.file_path FROM car_images ci WHERE ci.car_id = c.id ORDER BY ci.is_primary DESC, ci.sort_order, ci.id LIMIT 1) AS photo
          FROM workshop_jobs j
          JOIN cars c ON c.id = j.car_id
     LEFT JOIN mechanics m ON m.id = j.mechanic_id
         WHERE j.status NOT IN ('completed','cancelled')
           AND c.status = 'in_workshop'
      ORDER BY FIELD(j.priority, 'urgent', 'high', 'normal', 'low'), j.created_at DESC
         LIMIT 4");
    foreach ($vehicles as &$v) {
        $start = new DateTimeImmutable((string)($v['start_date'] ?: $v['opened']));
        $day   = max(1, (int)$start->diff($today)->format('%r%a') + 1);
        $v['day'] = $day; $v['pct'] = null; $v['late'] = 0; $v['planned'] = null;
        if (!empty($v['end_date'])) {
            $end  = new DateTimeImmutable((string)$v['end_date']);
            $span = max(1, (int)$start->diff($end)->format('%r%a') + 1);
            $v['planned'] = $span;
            $v['pct']  = max(0, min(100, round($day / $span * 100)));
            $v['late'] = $today > $end ? (int)$end->diff($today)->days : 0;
        }
    }
    unset($v);

    // ── What needs a person ─────────────────────────────────────────────────
    $pendingApprovals = admRows($db, "
        SELECT cl.id, cl.name, cl.deposit_amount, cl.agreed_sale_price, c.make, c.model, c.registration_number, u.name AS assigned_name
          FROM crm_leads cl
     LEFT JOIN cars c  ON c.id = cl.pinned_car_id
     LEFT JOIN users u ON u.id = cl.assigned_to
         WHERE cl.reservation_status = 'pending_approval'
      ORDER BY cl.updated_at DESC");

    return [
        'today' => $today, 'month' => $mFrom->format('F Y'), 'kpis' => $kpis,
        'leads' => $leads, 'stageCounts' => $stageCounts, 'leadsMonth' => $leadsMonth,
        'cal' => ['month' => $calFrom, 'days' => $days, 'week' => $bookingsWeek],
        'revenue' => $revenue, 'reservations' => $reservations, 'vehicles' => $vehicles,
        'onFloor' => (int)$onFloor, 'pendingApprovals' => $pendingApprovals,
    ];
}

} // function_exists('admHomeData')
