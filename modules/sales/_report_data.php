<?php
/**
 * The sales book, read for a period: what the Sales page shows and what the
 * Sales Report prints, from one place so the two can never disagree.
 *
 * A period is one of the presets (this month, last month, this quarter, this
 * year, last year, all time) or a custom range, and is compared with the period
 * of the same length just before it. Filters narrow it further: payment
 * status, payment method, the salesperson.
 *
 * Profit is only ever worked out on sales whose cost is known: a sale with no
 * cost recorded is counted, and said to be uncosted, rather than being treated
 * as pure margin. Dates come from the database (Nairobi time).
 */

if (!function_exists('salesPeriods')) {

function salesPeriods(): array
{
    return [
        'month'      => 'This month',
        'last_month' => 'Last month',
        'quarter'    => 'This quarter',
        'year'       => 'This year',
        'last_year'  => 'Last year',
        'all'        => 'All time',
        'custom'     => 'Custom',
    ];
}

function salesStatuses(): array
{
    return [
        'paid_full' => ['Paid in full', 'emerald'],
        'partial'   => ['Part paid',    'gold'],
        'financed'  => ['Financed',     'sapphire'],
        'pending'   => ['Pending',      'coral'],
    ];
}

function salesMethods(): array
{
    return ['cash' => 'Cash', 'bank_transfer' => 'Bank transfer', 'mpesa' => 'M-Pesa', 'cheque' => 'Cheque', 'financing' => 'Financing'];
}

/** Who may see costs and profit. */
function salesCanSeeProfit(): bool
{
    return hasRole(['admin', 'super_admin', 'general_manager', 'sales_manager', 'finance_manager', 'finance_officer']);
}

/** The filters, from a query string, with the period turned into dates. */
function salesFilters(PDO $db, array $q): array
{
    try { $today = (string)$db->query("SELECT CURDATE()")->fetchColumn(); } catch (\Throwable $e) { $today = date('Y-m-d'); }
    $isDate = static fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v);

    $period = array_key_exists((string)($q['period'] ?? ''), salesPeriods()) ? (string)$q['period'] : 'month';
    // An old link carrying only dates is a custom range.
    if (!isset($q['period']) && ($isDate($q['date_from'] ?? null) || $isDate($q['date_to'] ?? null))) $period = 'custom';

    $t = strtotime($today);
    $y = (int)date('Y', $t); $m = (int)date('n', $t);
    switch ($period) {
        case 'last_month':
            $from = date('Y-m-01', strtotime('first day of last month', $t));
            $to   = date('Y-m-t', strtotime($from));
            break;
        case 'quarter':
            $qm   = (int)(floor(($m - 1) / 3) * 3 + 1);
            $from = sprintf('%04d-%02d-01', $y, $qm);
            $to   = $today;
            break;
        case 'year':
            $from = $y . '-01-01'; $to = $today;
            break;
        case 'last_year':
            $from = ($y - 1) . '-01-01'; $to = ($y - 1) . '-12-31';
            break;
        case 'all':
            $from = ''; $to = '';
            break;
        case 'custom':
            $from = $isDate($q['date_from'] ?? null) ? (string)$q['date_from'] : '';
            $to   = $isDate($q['date_to'] ?? null) ? (string)$q['date_to'] : '';
            if ($from !== '' && $to !== '' && $from > $to) [$from, $to] = [$to, $from];
            break;
        default: // month
            $from = date('Y-m-01', $t); $to = $today;
    }

    // The period just before, of the same length, to compare with.
    $prevFrom = $prevTo = '';
    if ($from !== '' && $to !== '') {
        $days     = (int)round((strtotime($to) - strtotime($from)) / 86400) + 1;
        $prevTo   = date('Y-m-d', strtotime($from . ' -1 day'));
        $prevFrom = date('Y-m-d', strtotime($prevTo . ' -' . ($days - 1) . ' days'));
        if ($period === 'last_month') { $prevFrom = date('Y-m-01', strtotime($from . ' -1 month')); $prevTo = date('Y-m-t', strtotime($prevFrom)); }
        if ($period === 'last_year')  { $prevFrom = ($y - 2) . '-01-01'; $prevTo = ($y - 2) . '-12-31'; }
    }

    $fmt = static fn(string $d) => date('j M Y', strtotime($d));
    if ($from === '' && $to === '')      $label = 'All time';
    elseif ($from === '')                $label = 'Up to ' . $fmt($to);
    elseif ($to === '')                  $label = 'From ' . $fmt($from);
    elseif ($from === $to)               $label = $fmt($from);
    else                                 $label = $fmt($from) . ' – ' . $fmt($to);

    $status = array_key_exists((string)($q['payment_status'] ?? ''), salesStatuses()) ? (string)$q['payment_status'] : '';
    $method = array_key_exists((string)($q['payment_method'] ?? ''), salesMethods()) ? (string)$q['payment_method'] : '';

    return [
        'period' => $period, 'from' => $from, 'to' => $to, 'label' => $label, 'today' => $today,
        'prevFrom' => $prevFrom, 'prevTo' => $prevTo,
        'prevLabel' => $prevFrom !== '' ? $fmt($prevFrom) . ' – ' . $fmt($prevTo) : '',
        'status' => $status, 'method' => $method,
        'seller' => max(0, (int)($q['sold_by'] ?? 0)),
        'q'      => trim((string)($q['q'] ?? '')),
    ];
}

/** The query string that reproduces a filter set (for the report button). */
function salesFilterQuery(array $f, array $over = []): string
{
    $p = ['period' => $f['period']];
    if ($f['period'] === 'custom') { $p['date_from'] = $f['from']; $p['date_to'] = $f['to']; }
    if ($f['status'] !== '') $p['payment_status'] = $f['status'];
    if ($f['method'] !== '') $p['payment_method'] = $f['method'];
    if ($f['seller'] > 0)    $p['sold_by'] = $f['seller'];
    if ($f['q'] !== '')      $p['q'] = $f['q'];
    $p = array_merge($p, $over);
    $p = array_filter($p, static fn($v) => $v !== '' && $v !== null);
    return http_build_query($p);
}

/** WHERE for the sales in a filter set, optionally for its comparison period. */
function salesWhere(array $f, bool $previous = false, bool $withDates = true): array
{
    $w = ["cs.status = 'active'"]; $a = [];
    if ($withDates) {
        $from = $previous ? $f['prevFrom'] : $f['from'];
        $to   = $previous ? $f['prevTo']   : $f['to'];
        if ($from !== '') { $w[] = 'cs.sale_date >= ?'; $a[] = $from; }
        if ($to !== '')   { $w[] = 'cs.sale_date <= ?'; $a[] = $to; }
    }
    if ($f['status'] !== '') { $w[] = 'cs.payment_status = ?'; $a[] = $f['status']; }
    if ($f['method'] !== '') { $w[] = 'cs.payment_method = ?'; $a[] = $f['method']; }
    if ($f['seller'] > 0)    { $w[] = 'cs.sold_by = ?';        $a[] = $f['seller']; }
    if ($f['q'] !== '') {
        $w[] = '(cs.sale_number LIKE ? OR cs.buyer_name LIKE ? OR cs.buyer_phone LIKE ? OR c.make LIKE ? OR c.model LIKE ?
                 OR c.registration_number LIKE ? OR c.chassis_number LIKE ?)';
        $like = '%' . $f['q'] . '%';
        array_push($a, $like, $like, $like, $like, $like, $like, $like);
    }
    return [implode(' AND ', $w), $a];
}

/** The headline figures for a filter set (or its comparison period). */
function salesKpis(PDO $db, array $f, bool $previous = false): array
{
    [$w, $a] = salesWhere($f, $previous);
    $zero = ['units' => 0, 'revenue' => 0.0, 'profit' => 0.0, 'costed_revenue' => 0.0, 'costed' => 0, 'outstanding' => 0.0,
             'pending_delivery' => 0, 'avg' => 0.0, 'margin' => null];
    try {
        $st = $db->prepare("SELECT COUNT(*) AS units,
                                   COALESCE(SUM(cs.sale_price), 0) AS revenue,
                                   COALESCE(SUM(CASE WHEN cs.cost_price IS NOT NULL THEN cs.sale_price - cs.cost_price END), 0) AS profit,
                                   COALESCE(SUM(CASE WHEN cs.cost_price IS NOT NULL THEN cs.sale_price END), 0) AS costed_revenue,
                                   SUM(cs.cost_price IS NOT NULL) AS costed,
                                   COALESCE(SUM(CASE WHEN cs.payment_status <> 'paid_full' THEN cs.balance_amount END), 0) AS outstanding,
                                   SUM(cs.delivered_at IS NULL) AS pending_delivery
                              FROM car_sales cs JOIN cars c ON c.id = cs.car_id
                             WHERE $w");
        $st->execute($a);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (\Throwable $e) {
        error_log('salesKpis: ' . $e->getMessage());
        return $zero;
    }
    $k = [
        'units' => (int)($r['units'] ?? 0), 'revenue' => (float)($r['revenue'] ?? 0), 'profit' => (float)($r['profit'] ?? 0),
        'costed_revenue' => (float)($r['costed_revenue'] ?? 0), 'costed' => (int)($r['costed'] ?? 0),
        'outstanding' => (float)($r['outstanding'] ?? 0), 'pending_delivery' => (int)($r['pending_delivery'] ?? 0),
    ];
    $k['avg']    = $k['units'] ? $k['revenue'] / $k['units'] : 0.0;
    $k['margin'] = $k['costed_revenue'] > 0 ? $k['profit'] / $k['costed_revenue'] * 100 : null;
    return $k;
}

/** Everything the page and the report need for a filter set. */
function salesReport(PDO $db, array $f): array
{
    [$w, $a] = salesWhere($f);
    $q = static function (string $sql, array $args) use ($db): array {
        try { $st = $db->prepare($sql); $st->execute($args); return $st->fetchAll(PDO::FETCH_ASSOC); }
        catch (\Throwable $e) { error_log('salesReport: ' . $e->getMessage()); return []; }
    };
    $base = "FROM car_sales cs JOIN cars c ON c.id = cs.car_id LEFT JOIN users u ON u.id = cs.sold_by WHERE $w";

    $out = [
        'kpi'  => salesKpis($db, $f),
        'prev' => $f['prevFrom'] !== '' ? salesKpis($db, $f, true) : null,
    ];
    $out['list'] = $q("SELECT cs.*, c.make, c.model, c.year, c.color, c.chassis_number, c.registration_number,
                              u.name AS sold_by_name,
                              (SELECT ci.file_path FROM car_images ci WHERE ci.car_id = c.id ORDER BY ci.is_primary DESC, ci.id ASC LIMIT 1) AS photo
                       $base ORDER BY cs.sale_date DESC, cs.id DESC", $a);
    $out['bySeller'] = $q("SELECT COALESCE(u.name, 'Unassigned') AS name, cs.sold_by AS id, COUNT(*) AS units,
                                  COALESCE(SUM(cs.sale_price), 0) AS revenue,
                                  COALESCE(SUM(CASE WHEN cs.cost_price IS NOT NULL THEN cs.sale_price - cs.cost_price END), 0) AS profit
                           $base GROUP BY cs.sold_by, u.name ORDER BY revenue DESC, units DESC", $a);
    $out['byStatus'] = $q("SELECT cs.payment_status AS k, COUNT(*) AS units, COALESCE(SUM(cs.sale_price), 0) AS revenue,
                                  COALESCE(SUM(cs.balance_amount), 0) AS balance
                           $base GROUP BY cs.payment_status ORDER BY revenue DESC", $a);
    $out['byMethod'] = $q("SELECT cs.payment_method AS k, COUNT(*) AS units, COALESCE(SUM(cs.sale_price), 0) AS revenue
                           $base GROUP BY cs.payment_method ORDER BY revenue DESC", $a);
    $out['byMake']   = $q("SELECT c.make AS k, COUNT(*) AS units, COALESCE(SUM(cs.sale_price), 0) AS revenue
                           $base GROUP BY c.make ORDER BY units DESC, revenue DESC LIMIT 8", $a);
    $out['byMonth']  = $q("SELECT DATE_FORMAT(cs.sale_date, '%Y-%m') AS k, COUNT(*) AS units, COALESCE(SUM(cs.sale_price), 0) AS revenue,
                                  COALESCE(SUM(CASE WHEN cs.cost_price IS NOT NULL THEN cs.sale_price - cs.cost_price END), 0) AS profit
                           $base GROUP BY DATE_FORMAT(cs.sale_date, '%Y-%m') ORDER BY k", $a);

    // Twelve months to the period's end (or today), under the same filters
    // other than the dates, for the trend.
    [$w12, $a12] = salesWhere($f, false, false);
    $end   = $f['to'] !== '' ? $f['to'] : $f['today'];
    $start = date('Y-m-01', strtotime(date('Y-m-01', strtotime($end)) . ' -11 months'));
    $rows  = $q("SELECT DATE_FORMAT(cs.sale_date, '%Y-%m') AS k, COUNT(*) AS units, COALESCE(SUM(cs.sale_price), 0) AS revenue,
                        COALESCE(SUM(CASE WHEN cs.cost_price IS NOT NULL THEN cs.sale_price - cs.cost_price END), 0) AS profit
                   FROM car_sales cs JOIN cars c ON c.id = cs.car_id
                  WHERE $w12 AND cs.sale_date >= ? AND cs.sale_date <= ?
               GROUP BY DATE_FORMAT(cs.sale_date, '%Y-%m')", array_merge($a12, [$start, $end]));
    $map = [];
    foreach ($rows as $r) $map[$r['k']] = $r;
    $series = ['labels' => [], 'revenue' => [], 'profit' => [], 'units' => []];
    for ($i = 0; $i < 12; $i++) {
        $k = date('Y-m', strtotime($start . ' +' . $i . ' months'));
        $series['labels'][]  = date('M y', strtotime($k . '-01'));
        $series['revenue'][] = round((float)($map[$k]['revenue'] ?? 0));
        $series['profit'][]  = round((float)($map[$k]['profit'] ?? 0));
        $series['units'][]   = (int)($map[$k]['units'] ?? 0);
    }
    $out['series'] = $series;
    return $out;
}

/** "KES 12.4M", "KES 850K". */
function salesShort(float $v): string
{
    $a = abs($v);
    $trim = static fn(string $s): string => rtrim(rtrim($s, '0'), '.');
    if ($a >= 1e9) return 'KES ' . $trim(number_format($v / 1e9, 2)) . 'B';
    if ($a >= 1e6) return 'KES ' . $trim(number_format($v / 1e6, 2)) . 'M';
    if ($a >= 1e4) return 'KES ' . number_format($v / 1e3) . 'K';
    return 'KES ' . number_format($v);
}

/** Change against the comparison period: [text, 'up'|'down'|'flat'] or null. */
function salesDelta(float $now, ?float $was): ?array
{
    if ($was === null) return null;
    if ($was == 0.0) return $now > 0 ? ['new', 'up'] : null;
    $pct = ($now - $was) / abs($was) * 100;
    if (abs($pct) < 0.5) return ['0%', 'flat'];
    return [($pct > 0 ? '+' : '') . number_format($pct, abs($pct) < 10 ? 1 : 0) . '%', $pct > 0 ? 'up' : 'down'];
}

} // function_exists('salesPeriods')
