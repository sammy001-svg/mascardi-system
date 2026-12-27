<?php
/**
 * Inventory ageing: how long every unsold car has stood in stock, and what
 * that stock is worth.
 *
 * Read here for the report page (inventory_aging.php) and its document
 * (inventory_aging_print.php). A snapshot, always: ageing is the state of the
 * stock now, not a period.
 *
 *   Stock      Mascardi's own cars (car_type 'inventory') not yet sold or
 *              delivered, in transit and reserved included.
 *   Age        days since the car was added to stock (cars.created_at).
 *   Value      the price it is offered at (the offer price where set, else the
 *              asking price).
 *   Cost       the landed cost recorded against it (car_costs: purchase,
 *              freight, insurance, port, duty, clearing, transport, workshop,
 *              other). Shown only to people who may see vehicle costs.
 *
 * Bands: 0–30 Fresh, 31–60 Healthy, 61–90 Watch, 91–180 Aged, over 180
 * Critical, each with the action the stock controller takes.
 *
 * Dates are the database's (Nairobi); PHP's clock is not used for any of them.
 */

if (!function_exists('agBands')) {

/** key => [label, from day, to day (null: no end), name, rgb, action] */
function agBands(): array
{
    return [
        'fresh'    => ['0–30 days',     0,   30,   'Fresh',    '18,163,127', 'No action needed'],
        'healthy'  => ['31–60 days',    31,  60,   'Healthy',  '37,99,235',  'Keep it promoted'],
        'watch'    => ['61–90 days',    61,  90,   'Watch',    '217,119,6',  'Review the price'],
        'aged'     => ['91–180 days',   91,  180,  'Aged',     '234,88,12',  'Reprice and promote; consider a transfer'],
        'critical' => ['Over 180 days', 181, null, 'Critical', '220,38,38',  'Escalate: clear, transfer or wholesale'],
    ];
}

function agBandOf(int $days): string
{
    foreach (agBands() as $k => $b) {
        if ($days >= $b[1] && ($b[2] === null || $days <= $b[2])) return $k;
    }
    return 'critical';
}

/** The stock-status views. */
function agStatusGroups(): array
{
    return ['' => 'All unsold stock', 'on_hand' => 'On hand', 'in_transit' => 'In transit', 'reserved' => 'Reserved'];
}

/** Vehicle costs are for the people who may see them. */
function agCanSeeCost(): bool
{
    return canAccess('car_costs');
}

/** The filters, from a query string. */
function agFilters(array $q): array
{
    $sup = function_exists('supervisorLocationId') ? (int)(supervisorLocationId() ?? 0) : 0;
    return [
        'q'      => trim((string)($q['q'] ?? '')),
        // A supervisor sees their own showroom's stock, whatever is asked for.
        'loc'    => $sup ?: max(0, (int)($q['loc'] ?? 0)),
        'locked' => $sup > 0,
        'make'   => trim((string)($q['make'] ?? '')),
        'status' => array_key_exists((string)($q['status'] ?? ''), agStatusGroups()) ? (string)($q['status'] ?? '') : '',
        'band'   => array_key_exists((string)($q['band'] ?? ''), agBands()) ? (string)($q['band'] ?? '') : '',
    ];
}

/** The query string that reproduces a filter set, with changes. */
function agQuery(array $f, array $over = []): string
{
    $p = array_merge(['q' => $f['q'], 'loc' => $f['locked'] ? '' : ($f['loc'] ?: ''), 'make' => $f['make'],
                      'status' => $f['status'], 'band' => $f['band']], $over);
    return http_build_query(array_filter($p, static fn($v) => $v !== '' && $v !== null && $v !== 0));
}

/** "KES 61.2M", "KES 840K", "KES 0". */
function agMoney(float $v): string
{
    $trim = static fn(string $s): string => rtrim(rtrim($s, '0'), '.');
    if (abs($v) >= 1e6) return 'KES ' . $trim(number_format($v / 1e6, 1)) . 'M';
    if (abs($v) >= 1e4) return 'KES ' . number_format($v / 1e3) . 'K';
    return 'KES ' . number_format($v);
}

/** The middle value; null when there is none. */
function agMedian(array $xs): ?float
{
    if (!$xs) return null;
    sort($xs);
    $n = count($xs);
    return $n % 2 ? (float)$xs[intdiv($n, 2)] : ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2;
}

/** The whole report for a filter set. */
function agReport(PDO $db, array $f): array
{
    try { $db->exec("ALTER TABLE cars ADD COLUMN offer_price DECIMAL(15,2) NULL DEFAULT NULL"); } catch (\Throwable $_) {}
    $R = ['filters' => $f, 'seeCost' => agCanSeeCost()];
    try {
        $r = $db->query("SELECT NOW() n, CURDATE() d")->fetch(PDO::FETCH_ASSOC);
        $R['now'] = (string)$r['n']; $R['today'] = (string)$r['d'];
    } catch (\Throwable $e) { $R['now'] = date('Y-m-d H:i:s'); $R['today'] = date('Y-m-d'); }

    /* ── The cars ─────────────────────────────────────────────────────────── */
    $where = ["c.car_type = 'inventory'", "(c.status IS NULL OR c.status NOT IN ('sold','delivered','cancelled'))"];
    $args  = [];
    if ($f['loc'] > 0)    { $where[] = 'c.location_id = ?'; $args[] = $f['loc']; }
    if ($f['make'] !== '') { $where[] = 'c.make = ?'; $args[] = $f['make']; }
    if ($f['status'] === 'on_hand')    $where[] = "(c.status IS NULL OR c.status NOT IN ('in_transit','reserved'))";
    if ($f['status'] === 'in_transit') $where[] = "c.status = 'in_transit'";
    if ($f['status'] === 'reserved')   $where[] = "c.status = 'reserved'";
    $search = '';
    if ($f['q'] !== '') {
        $search = " AND (c.make LIKE ? OR c.model LIKE ? OR CONCAT(c.make, ' ', c.model) LIKE ? OR c.registration_number LIKE ?
                         OR c.chassis_number LIKE ? OR c.color LIKE ? %PID%)";
        $like = '%' . $f['q'] . '%';
        array_push($args, $like, $like, $like, $like, $like, $like);
    }
    $whereSql = implode(' AND ', $where);
    $costSql  = "(cc.purchase_price + cc.freight + cc.marine_insurance + cc.port_charges + cc.duty_tax
                  + cc.clearing_fees + cc.transport_to_yard + cc.workshop_costs + cc.other_costs)";
    // The fullest query first; older databases lack the product number or the
    // cost table, and the report still runs without them.
    $variants = [
        ['c.product_id', "$costSql AS cost", 'LEFT JOIN car_costs cc ON cc.car_id = c.id', 'OR c.product_id LIKE ?'],
        ['NULL',         "$costSql AS cost", 'LEFT JOIN car_costs cc ON cc.car_id = c.id', ''],
        ['NULL',         'NULL AS cost',     '',                                            ''],
    ];
    $rows = null;
    foreach ($variants as [$pid, $cost, $join, $pidLike]) {
        try {
            $a = $args;
            if ($f['q'] !== '' && $pidLike !== '') $a[] = '%' . $f['q'] . '%';
            $st = $db->prepare("SELECT c.id, $pid AS product_id, c.make, c.model, c.year, c.color, c.registration_number, c.chassis_number,
                                       c.status, c.location_id, l.name AS location_name, c.created_at,
                                       GREATEST(0, DATEDIFF(CURDATE(), DATE(c.created_at))) AS days,
                                       COALESCE(NULLIF(c.offer_price, 0), c.asking_price) AS price, $cost
                                  FROM cars c
                             LEFT JOIN locations l ON l.id = c.location_id
                                  $join
                                 WHERE $whereSql" . str_replace('%PID%', $pidLike, $search) . "
                              ORDER BY days DESC, c.id ASC");
            $st->execute($a);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            break;
        } catch (\Throwable $e) { error_log('agReport: ' . $e->getMessage()); }
    }
    $rows = $rows ?? [];
    foreach ($rows as &$r) {
        $r['days']  = (int)$r['days'];
        $r['price'] = $r['price'] !== null ? (float)$r['price'] : null;
        $r['cost']  = $r['cost'] !== null ? (float)$r['cost'] : null;
        $r['band']  = agBandOf($r['days']);
    }
    unset($r);
    $R['rows'] = $f['band'] !== '' ? array_values(array_filter($rows, static fn($r) => $r['band'] === $f['band'])) : $rows;
    $R['oldest5'] = array_slice($rows, 0, 5);

    /* ── The figures, over every car the filters allow (all bands) ───────── */
    $n = count($rows);
    $days = array_column($rows, 'days');
    $K = [
        'n' => $n, 'value' => 0.0, 'cost' => 0.0, 'costN' => 0, 'priced' => 0,
        'avg' => $n ? array_sum($days) / $n : null, 'median' => agMedian($days),
        'over90' => 0, 'over90Value' => 0.0, 'over90Cost' => 0.0,
        'inTransit' => 0, 'reserved' => 0, 'oldest' => $rows[0] ?? null,
    ];
    $bands = [];
    foreach (agBands() as $k => $_) $bands[$k] = ['n' => 0, 'value' => 0.0, 'cost' => 0.0, 'days' => 0];
    $byLoc = []; $byMake = [];
    foreach ($rows as $r) {
        $v = (float)($r['price'] ?? 0);
        $K['value'] += $v;
        if ($r['price'] !== null && $r['price'] > 0) $K['priced']++;
        if ($r['cost'] !== null && $r['cost'] > 0) { $K['cost'] += $r['cost']; $K['costN']++; }
        if ($r['days'] > 90) { $K['over90']++; $K['over90Value'] += $v; $K['over90Cost'] += (float)($r['cost'] ?? 0); }
        if ($r['status'] === 'in_transit') $K['inTransit']++;
        if ($r['status'] === 'reserved')   $K['reserved']++;

        $b = &$bands[$r['band']];
        $b['n']++; $b['value'] += $v; $b['cost'] += (float)($r['cost'] ?? 0); $b['days'] += $r['days'];
        unset($b);

        $lk = (string)($r['location_name'] ?: 'No showroom');
        $byLoc[$lk] ??= ['name' => $lk, 'n' => 0, 'value' => 0.0, 'days' => 0, 'over90' => 0, 'bands' => array_fill_keys(array_keys(agBands()), 0)];
        $byLoc[$lk]['n']++; $byLoc[$lk]['value'] += $v; $byLoc[$lk]['days'] += $r['days'];
        $byLoc[$lk]['bands'][$r['band']]++;
        if ($r['days'] > 90) $byLoc[$lk]['over90']++;

        $mk = trim((string)$r['make']) !== '' ? (string)$r['make'] : 'Unknown';
        $byMake[$mk] ??= ['name' => $mk, 'n' => 0, 'value' => 0.0, 'days' => 0, 'over90' => 0, 'oldest' => 0];
        $byMake[$mk]['n']++; $byMake[$mk]['value'] += $v; $byMake[$mk]['days'] += $r['days'];
        $byMake[$mk]['oldest'] = max($byMake[$mk]['oldest'], $r['days']);
        if ($r['days'] > 90) $byMake[$mk]['over90']++;
    }
    foreach ($bands as &$b) $b['avg'] = $b['n'] ? $b['days'] / $b['n'] : null;
    unset($b);
    $avgOf = static function (array $xs): array {
        foreach ($xs as &$x) $x['avg'] = $x['n'] ? $x['days'] / $x['n'] : null;
        unset($x);
        return $xs;
    };
    $byLoc  = $avgOf(array_values($byLoc));
    $byMake = $avgOf(array_values($byMake));
    usort($byLoc,  static fn($a, $b) => $b['n'] <=> $a['n'] ?: strcmp($a['name'], $b['name']));
    usort($byMake, static fn($a, $b) => $b['n'] <=> $a['n'] ?: $b['avg'] <=> $a['avg']);
    $R['kpi'] = $K; $R['bands'] = $bands; $R['byLoc'] = $byLoc; $R['byMake'] = $byMake;

    /* ── Against the rate of sale: the last 90 days ───────────────────────── */
    $locSql = $f['loc'] > 0 ? ' AND c.location_id = ' . (int)$f['loc'] : '';
    $R['sold90'] = 0; $R['sellDays'] = null;
    try {
        $r = $db->query("SELECT COUNT(*) n, AVG(GREATEST(0, DATEDIFF(cs.sale_date, DATE(c.created_at)))) d
                           FROM car_sales cs JOIN cars c ON c.id = cs.car_id
                          WHERE cs.status = 'active' AND c.car_type = 'inventory' AND cs.sale_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)$locSql")
                ->fetch(PDO::FETCH_ASSOC);
        $R['sold90']   = (int)($r['n'] ?? 0);
        $R['sellDays'] = $r['d'] !== null ? (float)$r['d'] : null;
    } catch (\Throwable $e) { error_log('agReport sales: ' . $e->getMessage()); }
    // How long the stock in view would take to sell at that rate.
    $R['perMonth']     = $R['sold90'] / 3;
    $R['monthsCover']  = $R['perMonth'] > 0 ? $n / $R['perMonth'] : null;

    /* ── Twelve months: cars added to stock and cars sold ─────────────────── */
    $months = [];
    for ($i = 11; $i >= 0; $i--) {
        $k = date('Y-m', strtotime(substr($R['today'], 0, 7) . '-01 -' . $i . ' months'));
        $months[$k] = ['label' => date('M y', strtotime($k . '-01')), 'added' => 0, 'sold' => 0];
    }
    $from = array_key_first($months) . '-01';
    try {
        $st = $db->prepare("SELECT DATE_FORMAT(c.created_at, '%Y-%m') m, COUNT(*) n FROM cars c
                             WHERE c.car_type = 'inventory' AND c.created_at >= ?$locSql GROUP BY m");
        $st->execute([$from]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($months[$r['m']])) $months[$r['m']]['added'] = (int)$r['n'];
        $st = $db->prepare("SELECT DATE_FORMAT(cs.sale_date, '%Y-%m') m, COUNT(*) n FROM car_sales cs JOIN cars c ON c.id = cs.car_id
                             WHERE cs.status = 'active' AND c.car_type = 'inventory' AND cs.sale_date >= ?$locSql GROUP BY m");
        $st->execute([$from]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($months[$r['m']])) $months[$r['m']]['sold'] = (int)$r['n'];
    } catch (\Throwable $e) { error_log('agReport flow: ' . $e->getMessage()); }
    $R['flow'] = array_values($months);

    /* ── For the filter boxes ─────────────────────────────────────────────── */
    $R['makes'] = []; $R['locations'] = [];
    try {
        $R['makes'] = $db->query("SELECT DISTINCT make FROM cars WHERE car_type = 'inventory' AND make <> ''
                                    AND (status IS NULL OR status NOT IN ('sold','delivered','cancelled')) ORDER BY make")->fetchAll(PDO::FETCH_COLUMN);
        if (!$f['locked']) {
            $R['locations'] = $db->query("SELECT id, name FROM locations ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (\Throwable $_) {}
    $R['locName'] = '';
    if ($f['loc'] > 0) {
        try {
            $st = $db->prepare("SELECT name FROM locations WHERE id = ?");
            $st->execute([$f['loc']]);
            $R['locName'] = (string)$st->fetchColumn();
        } catch (\Throwable $_) {}
    }
    return $R;
}

/** What the filters cover, in words. */
function agScope(array $R): string
{
    $f = $R['filters'];
    $parts = [$R['locName'] !== '' ? $R['locName'] : 'All showrooms'];
    if ($f['make'] !== '')   $parts[] = $f['make'];
    if ($f['status'] !== '') $parts[] = agStatusGroups()[$f['status']];
    if ($f['band'] !== '')   $parts[] = agBands()[$f['band']][0];
    if ($f['q'] !== '')      $parts[] = '"' . $f['q'] . '"';
    return implode(' · ', $parts);
}

/** The report in a few plain sentences. */
function agStory(array $R): string
{
    $K = $R['kpi'];
    if (!$K['n']) return 'There are no unsold cars in stock for this selection.';
    $car = static fn(int $n): string => number_format($n) . ' car' . ($n === 1 ? '' : 's');
    $s = [];
    $s[] = $car($K['n']) . ' ' . ($K['n'] === 1 ? 'is' : 'are') . ' in stock'
         . ($K['inTransit'] ? ', ' . number_format($K['inTransit']) . ' of them still in transit' : '')
         . ', offered at ' . agMoney($K['value']) . ' in all.';
    $s[] = 'On average a car has stood ' . number_format((float)$K['avg']) . ' days (the middle car ' . number_format((float)$K['median']) . ').';
    if ($K['over90']) {
        $s[] = $car($K['over90']) . ' (' . number_format($K['over90'] / $K['n'] * 100) . '%) ' . ($K['over90'] === 1 ? 'has' : 'have')
             . ' been in stock more than 90 days, worth ' . agMoney($K['over90Value']) . '.';
    } else {
        $s[] = 'No car has been in stock more than 90 days.';
    }
    if ($K['oldest']) {
        $o = $K['oldest'];
        $s[] = 'The longest-standing is the ' . trim($o['year'] . ' ' . $o['make'] . ' ' . $o['model']) . ', at ' . number_format($o['days']) . ' days.';
    }
    if ($R['sellDays'] !== null) {
        $s[] = 'Cars sold in the last 90 days took ' . number_format($R['sellDays']) . ' days on average to sell'
             . ($R['monthsCover'] !== null ? '; at that rate of ' . number_format($R['perMonth'], 1) . ' a month, the stock in view would last about '
               . number_format($R['monthsCover'], 1) . ' months' : '') . '.';
    }
    return implode(' ', $s);
}

} // function_exists('agBands')
