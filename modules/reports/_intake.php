<?php
/**
 * Cars bought: how many cars Mascardi adds to its own stock, month by month.
 *
 * Read here for the report page (stock_intake.php) and its document and
 * spreadsheet (stock_intake_print.php).
 *
 *   Bought     a car entered into the system as Mascardi's own stock (car_type
 *              'inventory') in the month, counted on the day it was entered
 *              (cars.created_at). Every way in counts: Add Car, an import's
 *              "create the car record", a customer import order arriving, Carl.
 *   Left out   trade-ins and sale-on-behalf cars: by their type, and also any
 *              car with a consignment record, so a trade-in later converted to
 *              stock is still left out. Client cars. Entries since cancelled
 *              (counted apart, so the difference can be explained).
 *   Source     Import: the car came in through Imports (with its reference).
 *              Customer order: imported for a customer, from the CRM.
 *              Added directly: entered through Add Car (or Carl).
 *   Status     what has become of the car since: in stock, in transit,
 *              reserved, sold.
 *   Cost       the landed cost recorded against the car (car_costs), only for
 *              the people who may see vehicle costs.
 *
 * Dates are the database's (Nairobi); PHP's clock is not used for any of them.
 */

if (!function_exists('inFilters')) {

/** key => [label, icon, rgb, what it means] */
function inSources(): array
{
    return [
        'import' => ['Import',         'fa-ship',     '37,99,235',  'Came in through Imports'],
        'order'  => ['Customer order', 'fa-user-tag', '217,119,6',  'Imported for a customer, from the CRM'],
        'direct' => ['Added directly', 'fa-plus',     '18,163,127', 'Entered through Add Car'],
    ];
}

/** key => [label, rgb] */
function inStates(): array
{
    return [
        'stock'    => ['In stock',   '18,163,127'],
        'transit'  => ['In transit', '217,119,6'],
        'reserved' => ['Reserved',   '124,77,219'],
        'sold'     => ['Sold',       '100,116,139'],
    ];
}

function inStateOf(?string $status): string
{
    if (in_array($status, ['sold', 'delivered'], true)) return 'sold';
    if ($status === 'reserved')   return 'reserved';
    if ($status === 'in_transit') return 'transit';
    return 'stock';
}

/** Vehicle costs are for the people who may see them. */
function inCanSeeCost(): bool
{
    return canAccess('car_costs');
}

/** "2026-12" → "December 2026", or "Dec 26". */
function inMonthLabel(string $ym, bool $short = false): string
{
    return date($short ? 'M y' : 'F Y', strtotime($ym . '-01'));
}

/** A month moved by n months: inShift('2026-01', -1) is '2025-12'. */
function inShift(string $ym, int $n): string
{
    return date('Y-m', strtotime($ym . '-01 ' . ($n >= 0 ? '+' : '') . $n . ' months'));
}

/** The database's clock: [now, today]. */
function inClock(PDO $db): array
{
    try {
        $r = $db->query("SELECT NOW() n, CURDATE() d")->fetch(PDO::FETCH_ASSOC);
        return [(string)$r['n'], (string)$r['d']];
    } catch (\Throwable $_) {
        return [date('Y-m-d H:i:s'), date('Y-m-d')];
    }
}

/** Whether a table can be read: the optional modules create theirs on first use. */
function inHas(PDO $db, string $table): bool
{
    static $seen = [];
    if (!isset($seen[$table])) {
        try { $db->query("SELECT 1 FROM `$table` LIMIT 0"); $seen[$table] = true; }
        catch (\Throwable $_) { $seen[$table] = false; }
    }
    return $seen[$table];
}

/** The filters, from a query string. The month defaults to this month. */
function inFilters(array $q, string $today): array
{
    $sup = function_exists('supervisorLocationId') ? (int)(supervisorLocationId() ?? 0) : 0;
    $now = substr($today, 0, 7);
    $m   = (string)($q['month'] ?? '');
    if (!preg_match('/^(19|20)\d{2}-(0[1-9]|1[0-2])$/', $m) || $m > $now) $m = $now;
    $src = (string)($q['source'] ?? '');
    return [
        'month'  => $m,
        'now'    => $now,
        // A supervisor sees their own showroom's cars, whatever is asked for.
        'loc'    => $sup ?: max(0, (int)($q['loc'] ?? 0)),
        'locked' => $sup > 0,
        'make'   => trim((string)($q['make'] ?? '')),
        'source' => array_key_exists($src, inSources()) ? $src : '',
    ];
}

/** The query string that reproduces a filter set, with changes. */
function inQuery(array $f, array $over = []): string
{
    $p = array_merge(['month' => $f['month'], 'loc' => $f['locked'] ? '' : ($f['loc'] ?: ''),
                      'make' => $f['make'], 'source' => $f['source']], $over);
    return http_build_query(array_filter($p, static fn($v) => $v !== '' && $v !== null && $v !== 0));
}

/** A showroom and the floors under it. */
function inLocIds(PDO $db, int $loc): array
{
    if ($loc <= 0) return [];
    $ids = [$loc];
    try {
        $st = $db->prepare("SELECT id FROM locations WHERE parent_id = ?");
        $st->execute([$loc]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $ids[] = (int)$id;
    } catch (\Throwable $_) {}   // no parent_id: a flat list of locations
    return array_values(array_unique($ids));
}

/** "KES 61.2M", "KES 840K", "KES 0". */
function inMoney(float $v): string
{
    $trim = static fn(string $s): string => rtrim(rtrim($s, '0'), '.');
    if (abs($v) >= 1e6) return 'KES ' . $trim(number_format($v / 1e6, 1)) . 'M';
    if (abs($v) >= 1e4) return 'KES ' . number_format($v / 1e3) . 'K';
    return 'KES ' . number_format($v);
}

function inCarName(array $c): string
{
    return trim(($c['year'] ? $c['year'] . ' ' : '') . $c['make'] . ' ' . $c['model']);
}

/** The whole report for a filter set. */
function inReport(PDO $db, array $f, string $now): array
{
    $R = ['filters' => $f, 'now' => $now, 'seeCost' => inCanSeeCost()];
    $month = $f['month'];

    // The months read: the year before the chosen month (for last year's
    // figure), and the last two years for the month picker.
    $first = min(inShift($month, -12), inShift($f['now'], -23));
    $from  = $first . '-01';
    $to    = inShift($f['now'], 1) . '-01';

    $months = [];
    for ($ym = $first; $ym <= $f['now']; $ym = inShift($ym, 1)) {
        $months[$ym] = ['ym' => $ym, 'label' => inMonthLabel($ym), 'short' => inMonthLabel($ym, true),
                        'n' => 0, 'import' => 0, 'order' => 0, 'direct' => 0, 'sold' => 0,
                        'cost' => 0.0, 'costN' => 0, 'value' => 0.0, 'cancelled' => 0];
    }

    /* ── The cars entered in those months ─────────────────────────────────── */
    $where = ["c.car_type = 'inventory'", 'c.created_at >= ?', 'c.created_at < ?'];
    $locIds = inLocIds($db, $f['loc']);
    if ($locIds) $where[] = 'c.location_id IN (' . implode(',', array_map('intval', $locIds)) . ')';
    $whereSql = implode(' AND ', $where);
    $costSql  = "(cc.purchase_price + cc.freight + cc.marine_insurance + cc.port_charges + cc.duty_tax
                  + cc.clearing_fees + cc.transport_to_yard + cc.workshop_costs + cc.other_costs)";
    // The fullest query first; older databases lack the product number, the
    // asking price or the cost table, and the report still runs without them.
    $variants = [
        ['c.product_id', 'c.asking_price', "$costSql AS cost", 'LEFT JOIN car_costs cc ON cc.car_id = c.id'],
        ['NULL',         'c.asking_price', "$costSql AS cost", 'LEFT JOIN car_costs cc ON cc.car_id = c.id'],
        ['NULL',         'NULL',           'NULL AS cost',     ''],
    ];
    $rows = null;
    foreach ($variants as [$pid, $price, $cost, $join]) {
        try {
            $st = $db->prepare("SELECT c.id, $pid AS product_id, c.make, c.model, c.year, c.color, c.registration_number,
                                       c.chassis_number, c.status, c.location_id, l.name AS location_name, c.created_at,
                                       DATE_FORMAT(c.created_at, '%Y-%m') AS ym, $price AS price, $cost
                                  FROM cars c
                             LEFT JOIN locations l ON l.id = c.location_id
                                  $join
                                 WHERE $whereSql
                              ORDER BY c.created_at ASC, c.id ASC");
            $st->execute([$from, $to]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            break;
        } catch (\Throwable $e) { error_log('inReport: ' . $e->getMessage()); }
    }
    $rows = $rows ?? [];

    /* ── Where each came from, and the trade-ins to leave out ─────────────── */
    $imports = []; $orders = []; $consigned = [];
    if (inHas($db, 'car_imports')) {
        try {
            foreach ($db->query("SELECT car_id, ref FROM car_imports WHERE car_id IS NOT NULL ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $imports[(int)$r['car_id']] ??= (string)$r['ref'];
            }
        } catch (\Throwable $e) { error_log('inReport imports: ' . $e->getMessage()); }
    }
    if (inHas($db, 'import_placements')) {
        try {
            foreach ($db->query("SELECT car_id FROM import_placements WHERE car_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $id) $orders[(int)$id] = true;
        } catch (\Throwable $e) { error_log('inReport orders: ' . $e->getMessage()); }
    }
    if (inHas($db, 'consignments')) {
        try {
            foreach ($db->query("SELECT DISTINCT car_id FROM consignments")->fetchAll(PDO::FETCH_COLUMN) as $id) $consigned[(int)$id] = true;
        } catch (\Throwable $e) { error_log('inReport consignments: ' . $e->getMessage()); }
    }

    /* ── Sort them into the months ────────────────────────────────────────── */
    $makes = [];
    $reg   = [];
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        if (isset($consigned[$id]) || !isset($months[$r['ym']])) continue;
        $mk = trim((string)$r['make']);
        if ($mk !== '') $makes[strtolower($mk)] = $mk;
        if ($f['make'] !== '' && strcasecmp($mk, $f['make']) !== 0) continue;

        $r['source']     = isset($imports[$id]) ? 'import' : (isset($orders[$id]) ? 'order' : 'direct');
        $r['import_ref'] = $imports[$id] ?? '';
        if ($f['source'] !== '' && $r['source'] !== $f['source']) continue;

        $m = &$months[$r['ym']];
        if ($r['status'] === 'cancelled') { $m['cancelled']++; unset($m); continue; }
        $r['price'] = $r['price'] !== null && (float)$r['price'] > 0 ? (float)$r['price'] : null;
        $r['cost']  = $r['cost']  !== null && (float)$r['cost']  > 0 ? (float)$r['cost']  : null;
        $r['state'] = inStateOf($r['status']);
        $m['n']++;
        $m[$r['source']]++;
        if ($r['state'] === 'sold') $m['sold']++;
        if ($r['cost'] !== null)  { $m['cost'] += $r['cost']; $m['costN']++; }
        if ($r['price'] !== null) $m['value'] += $r['price'];
        unset($m);
        if ($r['ym'] === $month) $reg[] = $r;
    }
    natcasesort($makes);
    $R['makes'] = array_values($makes);

    /* ── Who entered each car, from the activity log ──────────────────────── */
    if ($reg) {
        $ids = implode(',', array_map(static fn($r) => (int)$r['id'], $reg));
        $by  = [];
        try {
            $st = $db->prepare("SELECT a.record_id, u.name FROM audit_logs a JOIN users u ON u.id = a.user_id
                                 WHERE a.module = 'cars' AND a.action = 'create' AND a.record_id IN ($ids)
                                   AND a.created_at >= DATE_SUB(?, INTERVAL 1 DAY)
                              ORDER BY a.id");
            $st->execute([$month . '-01']);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) $by[(int)$a['record_id']] ??= (string)$a['name'];
        } catch (\Throwable $e) { error_log('inReport entered by: ' . $e->getMessage()); }
        foreach ($reg as &$r) $r['entered_by'] = $by[(int)$r['id']] ?? '';
        unset($r);
    }
    $R['rows'] = $reg;

    /* ── The figures ──────────────────────────────────────────────────────── */
    $cur  = $months[$month];
    $prev = $months[inShift($month, -1)] ?? null;
    $ago  = $months[inShift($month, -12)] ?? null;
    $year = substr($month, 0, 4);
    $ytd  = 0;
    foreach ($months as $ym => $m) if (substr($ym, 0, 4) === $year && $ym <= $month) $ytd += $m['n'];
    $trend = [];
    for ($i = 11; $i >= 0; $i--) $trend[] = $months[inShift($month, -$i)];
    $t12 = array_sum(array_column($trend, 'n'));

    $states = array_fill_keys(array_keys(inStates()), 0);
    $byMake = []; $byLoc = [];
    foreach ($reg as $r) {
        $states[$r['state']]++;
        $mk = trim((string)$r['make']) !== '' ? (string)$r['make'] : 'Unknown';
        $byMake[$mk] ??= ['name' => $mk, 'n' => 0, 'cost' => 0.0, 'value' => 0.0, 'sold' => 0];
        $byMake[$mk]['n']++;
        $byMake[$mk]['cost']  += (float)($r['cost'] ?? 0);
        $byMake[$mk]['value'] += (float)($r['price'] ?? 0);
        if ($r['state'] === 'sold') $byMake[$mk]['sold']++;
        $lk = (string)($r['location_name'] ?: 'No showroom');
        $byLoc[$lk] ??= ['name' => $lk, 'n' => 0, 'import' => 0, 'order' => 0, 'direct' => 0];
        $byLoc[$lk]['n']++;
        $byLoc[$lk][$r['source']]++;
    }
    $byMake = array_values($byMake);
    $byLoc  = array_values($byLoc);
    usort($byMake, static fn($a, $b) => $b['n'] <=> $a['n'] ?: strcasecmp($a['name'], $b['name']));
    usort($byLoc,  static fn($a, $b) => $b['n'] <=> $a['n'] ?: strcasecmp($a['name'], $b['name']));

    $R['kpi'] = [
        'n'         => $cur['n'],
        'import'    => $cur['import'], 'order' => $cur['order'], 'direct' => $cur['direct'],
        'cost'      => $cur['cost'], 'costN' => $cur['costN'], 'value' => $cur['value'],
        'priced'    => count(array_filter($reg, static fn($r) => $r['price'] !== null)),
        'cancelled' => $cur['cancelled'],
        'prev'      => $prev ? $prev['n'] : null, 'prevLabel' => inMonthLabel(inShift($month, -1)),
        'ago'       => $ago ? $ago['n'] : null,   'agoLabel'  => inMonthLabel(inShift($month, -12)),
        'ytd'       => $ytd, 'year' => $year, 'ytdMonths' => (int)substr($month, 5, 2),
        't12'       => $t12, 'avg12' => $t12 / 12,
    ];
    $R['states'] = $states;
    $R['byMake'] = $byMake;
    $R['byLoc']  = $byLoc;
    $R['trend']  = $trend;
    // The month picker: the last two years, newest first, and the chosen month
    // if it is older than that.
    $pick = [];
    for ($i = 0; $i < 24; $i++) { $ym = inShift($f['now'], -$i); $pick[$ym] = $months[$ym]['n'] ?? 0; }
    if (!isset($pick[$month])) $pick[$month] = $cur['n'];
    krsort($pick);
    $R['picker'] = $pick;

    /* ── For the filter boxes ─────────────────────────────────────────────── */
    $R['locations'] = [];
    if (!$f['locked']) {
        try {
            $R['locations'] = $db->query("SELECT id, name FROM locations ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $_) {}
    }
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
function inScope(array $R): string
{
    $f = $R['filters'];
    $parts = [$R['locName'] !== '' ? $R['locName'] : 'All showrooms'];
    if ($f['make'] !== '')   $parts[] = $f['make'];
    if ($f['source'] !== '') $parts[] = inSources()[$f['source']][0];
    return implode(' · ', $parts);
}

/** The month in a few plain sentences. */
function inStory(array $R): string
{
    $K = $R['kpi'];
    $f = $R['filters'];
    $car = static fn(int $n): string => number_format($n) . ' car' . ($n === 1 ? '' : 's');
    $mon = inMonthLabel($f['month']);
    $soFar = $f['month'] === $f['now'] ? ' so far' : '';
    $s = [];
    if (!$K['n']) {
        $s[] = 'No car was bought into stock in ' . $mon . $soFar . '.';
    } else {
        $parts = [];
        foreach (['import' => 'through Imports', 'order' => 'on customer orders', 'direct' => 'added directly'] as $k => $how) {
            if ($K[$k]) $parts[] = number_format($K[$k]) . ' ' . $how;
        }
        $s[] = $car($K['n']) . ' ' . ($K['n'] === 1 ? 'was' : 'were') . ' bought into stock in ' . $mon . $soFar
             . (count($parts) > 1 ? ': ' . implode(', ', $parts) : '') . '.';
    }
    if ($K['prev'] !== null) {
        $d = $K['n'] - $K['prev'];
        $s[] = $d === 0 ? 'That is the same as ' . $K['prevLabel'] . '.'
             : 'That is ' . number_format(abs($d)) . ($d > 0 ? ' more' : ' fewer') . ' than ' . $K['prevLabel'] . ' (' . number_format($K['prev']) . ')'
               . ($K['ago'] !== null && $K['ago'] > 0 ? ', against ' . number_format($K['ago']) . ' in ' . $K['agoLabel'] : '') . '.';
    }
    if ($K['ytdMonths'] > 1) {
        $s[] = 'From January to ' . date('F', strtotime($f['month'] . '-01')) . ' ' . $K['year'] . ', ' . $car($K['ytd']) . ' '
             . ($K['ytd'] === 1 ? 'was' : 'were') . ' bought, about ' . number_format($K['ytd'] / $K['ytdMonths'], 1) . ' a month.';
    }
    if ($K['n'] && $R['states']['sold']) {
        $s[] = 'Of ' . date('F', strtotime($f['month'] . '-01')) . "'s cars, " . number_format($R['states']['sold']) . ' ' . ($R['states']['sold'] === 1 ? 'has' : 'have') . ' already been sold'
             . ($R['states']['reserved'] ? ' and ' . number_format($R['states']['reserved']) . ' ' . ($R['states']['reserved'] === 1 ? 'is' : 'are') . ' reserved' : '') . '.';
    }
    if ($K['cancelled']) {
        $s[] = number_format($K['cancelled']) . ' entr' . ($K['cancelled'] === 1 ? 'y' : 'ies') . ' made in the month ' . ($K['cancelled'] === 1 ? 'was' : 'were') . ' later cancelled and ' . ($K['cancelled'] === 1 ? 'is' : 'are') . ' not counted.';
    }
    return implode(' ', $s);
}

} // function_exists('inFilters')
