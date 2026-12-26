<?php
/**
 * The Inventory dashboard's figures, worked out in one place.
 *
 * "In stock" means what the Vehicle Stock list means by it: an inventory
 * vehicle (not a client's car, not a consignment) that has not been delivered
 * or sold. Its age is counted from the day it was entered.
 *
 * Parts are "to reorder" at or below their reorder level, and "out" at zero.
 *
 * Dates are compared in the database: PHP runs UTC here and MySQL runs Nairobi
 * time. Every read is guarded, so a table that is not there yet costs its own
 * panel and never the page. No user input reaches the SQL.
 */

if (!function_exists('ivpDashData')) {

function ivpdNum(PDO $db, string $sql, array $args = []): float
{
    try { $st = $db->prepare($sql); $st->execute($args); return (float)$st->fetchColumn(); }
    catch (\Throwable $e) { error_log('inventory dashboard: ' . $e->getMessage()); return 0.0; }
}

function ivpdRows(PDO $db, string $sql, array $args = []): array
{
    try { $st = $db->prepare($sql); $st->execute($args); return $st->fetchAll(PDO::FETCH_ASSOC); }
    catch (\Throwable $e) { error_log('inventory dashboard: ' . $e->getMessage()); return []; }
}

function ivpdShort(float $v): string
{
    $a = abs($v);
    if ($a >= 1e9) return 'KES ' . rtrim(rtrim(number_format($v / 1e9, 2), '0'), '.') . 'B';
    if ($a >= 1e6) return 'KES ' . rtrim(rtrim(number_format($v / 1e6, 1), '0'), '.') . 'M';
    if ($a >= 1e3) return 'KES ' . number_format($v / 1e3, 0) . 'K';
    return 'KES ' . number_format($v);
}

function ivpdAgo(?string $ts, int $now): string
{
    $t = $ts ? strtotime($ts) : 0;
    if (!$t) return '';
    $s = max(0, $now - $t);
    if ($s < 3600)    return max(1, (int)floor($s / 60)) . ' min ago';
    if ($s < 86400)   return floor($s / 3600) . ' hrs ago';
    if ($s < 2592000) return floor($s / 86400) . ' days ago';
    return date('j M Y', $t);
}

/** A vehicle's status, as the yard says it, with the chip tone it wears. */
function ivpdStatus(?string $s): array
{
    return match ((string)$s) {
        'in_transit'    => ['In transit',     'info'],
        'arrived'       => ['In the yard',    'good'],
        'available'     => ['Available',      'good'],
        'in_assessment' => ['Being assessed', 'warn'],
        'in_workshop'   => ['In the workshop','serious'],
        'completed'     => ['Ready',          'good'],
        ''              => ['Not set',        'mute'],
        default         => [ucwords(str_replace('_', ' ', (string)$s)), 'mute'],
    };
}

/**
 * Everything the dashboard shows.
 *
 * @param int $months  6 or 12, for the in-and-out chart
 */
function ivpDashData(PDO $db, int $months = 6): array
{
    $now   = new DateTimeImmutable((string)($db->query('SELECT NOW()')->fetchColumn() ?: 'now'));
    $today = $now->setTime(0, 0);
    $mFrom = $today->modify('first day of this month');
    $M = [$mFrom->format('Y-m-d'), $mFrom->modify('last day of this month')->format('Y-m-d')];
    $pFrom = $mFrom->modify('-1 month');
    $P = [$pFrom->format('Y-m-d'), $pFrom->modify('last day of this month')->format('Y-m-d')];
    $nowTs = $now->getTimestamp();
    $b = BASE_URL;

    $STOCK = "c.car_type = 'inventory' AND (c.status IS NULL OR c.status NOT IN ('delivered','sold'))";

    // ── The four figures ────────────────────────────────────────────────────
    $inStock   = ivpdNum($db, "SELECT COUNT(*) FROM cars c WHERE $STOCK");
    $added     = ivpdNum($db, "SELECT COUNT(*) FROM cars c WHERE c.car_type = 'inventory' AND DATE(c.created_at) BETWEEN ? AND ?", $M);
    $value     = ivpdNum($db, "SELECT COALESCE(SUM(c.asking_price), 0) FROM cars c WHERE $STOCK");
    $unpriced  = ivpdNum($db, "SELECT COUNT(*) FROM cars c WHERE $STOCK AND (c.asking_price IS NULL OR c.asking_price <= 0)");
    $reserved  = 0;
    try {
        require_once BASE_PATH . '/modules/reservations/_bootstrap.php';
        $reserved = reservationsCount($db);
    } catch (\Throwable $e) { $reserved = 0; }
    $pendingRes = ivpdNum($db, "SELECT COUNT(*) FROM crm_leads WHERE reservation_status = 'pending_approval'");
    $partsLow  = ivpdNum($db, "SELECT COUNT(*) FROM inventory WHERE quantity <= reorder_level");
    $partsOut  = ivpdNum($db, "SELECT COUNT(*) FROM inventory WHERE quantity <= 0");
    $partsAll  = ivpdNum($db, "SELECT COUNT(*) FROM inventory");
    $partsVal  = ivpdNum($db, "SELECT COALESCE(SUM(quantity * unit_price), 0) FROM inventory WHERE quantity > 0");

    $stats = [
        ['label' => 'Vehicles in stock', 'value' => number_format($inStock), 'icon' => 'fa-car-side', 'tone' => 't1',
         'chip' => $added > 0 ? ['+' . number_format($added) . ' this month', 'up', 'vehicles entered into stock this month'] : null,
         'href' => $b . '/modules/cars/index.php'],
        ['label' => 'Reserved for a buyer', 'value' => number_format($reserved), 'icon' => 'fa-bookmark', 'tone' => 't2',
         'chip' => $pendingRes > 0 ? [number_format($pendingRes) . ' to approve', 'flat', 'reservations waiting for approval'] : null,
         'href' => $b . '/modules/reservations/index.php'],
        ['label' => 'Stock value (asking)', 'value' => ivpdShort($value), 'money' => true, 'icon' => 'fa-sack-dollar', 'tone' => 't3',
         'chip' => $unpriced > 0 ? [number_format($unpriced) . ' unpriced', 'down', 'in stock with no asking price, so not counted'] : null,
         'href' => $b . '/modules/cars/index.php'],
        ['label' => 'Parts to reorder', 'value' => number_format($partsLow), 'icon' => 'fa-boxes-stacked', 'tone' => 't4',
         'chip' => $partsOut > 0 ? [number_format($partsOut) . ' out of stock', 'down', 'none left at all']
                 : ($partsAll > 0 && $partsLow == 0 ? ['All stocked', 'flat', 'every part is above its reorder level'] : null),
         'href' => $b . '/modules/inventory/reorder.php'],
    ];

    // ── In and out, month by month ──────────────────────────────────────────
    $start = $mFrom->modify('-' . ($months - 1) . ' months');
    $monthKeys = [];
    for ($k = 0; $k < $months; $k++) {
        $m = $start->modify('+' . $k . ' months');
        $monthKeys[$m->format('Y-m')] = $m->format('M');
    }
    $inBy = array_column(ivpdRows($db, "
        SELECT DATE_FORMAT(c.created_at, '%Y-%m') m, COUNT(*) n FROM cars c
         WHERE c.car_type = 'inventory' AND c.created_at >= ?
      GROUP BY m", [$start->format('Y-m-d')]), 'n', 'm');
    $outExpr = "COALESCE(l.delivered_at, l.converted_at, l.updated_at)";
    $outBy = array_column(ivpdRows($db, "
        SELECT DATE_FORMAT($outExpr, '%Y-%m') m, COUNT(*) n FROM crm_leads l
         WHERE l.stage = 'delivered' AND $outExpr >= ?
      GROUP BY m", [$start->format('Y-m-d')]), 'n', 'm');
    $flowIn = $flowOut = [];
    foreach (array_keys($monthKeys) as $ym) {
        $flowIn[]  = (int)($inBy[$ym] ?? 0);
        $flowOut[] = (int)($outBy[$ym] ?? 0);
    }

    // ── How long the stock has been standing ────────────────────────────────
    $ageExpr = "DATEDIFF(CURDATE(), DATE(c.created_at))";
    $ageRows = array_column(ivpdRows($db, "
        SELECT CASE WHEN $ageExpr <= 30 THEN 'a' WHEN $ageExpr <= 60 THEN 'b' WHEN $ageExpr <= 90 THEN 'c'
                    WHEN $ageExpr <= 180 THEN 'd' ELSE 'e' END bucket, COUNT(*) n
          FROM cars c WHERE $STOCK GROUP BY bucket"), 'n', 'bucket');
    $age = [];
    foreach (['a' => ['Under 30 days', 'good'], 'b' => ['31 to 60 days', 'info'], 'c' => ['61 to 90 days', 'warn'],
              'd' => ['91 to 180 days', 'serious'], 'e' => ['Over 180 days', 'critical']] as $k => [$label, $tone]) {
        $age[] = ['label' => $label, 'tone' => $tone, 'n' => (int)($ageRows[$k] ?? 0)];
    }
    $ageAvg = (int)round(ivpdNum($db, "SELECT AVG($ageExpr) FROM cars c WHERE $STOCK"));
    $aged90 = (int)(($ageRows['d'] ?? 0) + ($ageRows['e'] ?? 0));

    // ── The newest stock ────────────────────────────────────────────────────
    $arrivals = ivpdRows($db, "
        SELECT c.id, c.make, c.model, c.year, c.registration_number, c.chassis_number, c.status, c.asking_price, c.created_at,
               (SELECT ci.file_path FROM car_images ci WHERE ci.car_id = c.id ORDER BY ci.is_primary DESC, ci.id ASC LIMIT 1) photo
          FROM cars c
         WHERE $STOCK
      ORDER BY c.created_at DESC, c.id DESC
         LIMIT 5");
    foreach ($arrivals as &$r) $r['ago'] = ivpdAgo($r['created_at'], $nowTs);
    unset($r);

    // ── What the stock is ───────────────────────────────────────────────────
    $makes = [];
    foreach (ivpdRows($db, "SELECT COALESCE(NULLIF(TRIM(c.make), ''), 'Unknown') mk, COUNT(*) n FROM cars c WHERE $STOCK GROUP BY mk ORDER BY n DESC, mk") as $r) {
        $makes[] = ['label' => (string)$r['mk'], 'n' => (int)$r['n']];
    }
    if (count($makes) > 5) {
        $rest  = array_slice($makes, 4);
        $makes = array_slice($makes, 0, 4);
        $makes[] = ['label' => 'Other makes', 'n' => array_sum(array_column($rest, 'n'))];
    }
    $makesTotal = array_sum(array_column($makes, 'n'));

    // ── Where the stock is: by status and by location ───────────────────────
    $byStatus = [];
    foreach (ivpdRows($db, "SELECT COALESCE(c.status, '') s, COUNT(*) n FROM cars c WHERE $STOCK GROUP BY s ORDER BY n DESC") as $r) {
        [$label, $tone] = ivpdStatus($r['s']);
        $byStatus[] = ['label' => $label, 'tone' => $tone, 'n' => (int)$r['n']];
    }
    $byLocation = ivpdRows($db, "
        SELECT COALESCE(l.name, 'No location set') loc, COUNT(*) n
          FROM cars c LEFT JOIN locations l ON l.id = c.location_id
         WHERE $STOCK
      GROUP BY loc ORDER BY n DESC LIMIT 6");

    // ── Parts ───────────────────────────────────────────────────────────────
    $reorder = ivpdRows($db, "
        SELECT i.id, i.part_name, i.part_number, i.quantity, i.reorder_level, i.unit, s.name supplier
          FROM inventory i
     LEFT JOIN suppliers s ON s.id = i.supplier_id
         WHERE i.quantity <= i.reorder_level
      ORDER BY (i.quantity <= 0) DESC, (i.quantity / NULLIF(i.reorder_level, 0)) ASC, i.part_name
         LIMIT 6");
    $moves = ivpdRows($db, "
        SELECT t.transaction_type, t.quantity, t.balance, t.reference_type, t.created_by, t.created_at,
               i.id inv_id, i.part_name, i.unit
          FROM inventory_transactions t
          JOIN inventory i ON i.id = t.inventory_id
      ORDER BY t.created_at DESC, t.id DESC
         LIMIT 6");
    foreach ($moves as &$r) $r['ago'] = ivpdAgo($r['created_at'], $nowTs);
    unset($r);

    // ── Paperwork ───────────────────────────────────────────────────────────
    $docs = ivpdRows($db, "
        SELECT d.id, d.title, d.doc_type, d.expiry_date, DATEDIFF(d.expiry_date, CURDATE()) days_left,
               c.id car_id, c.make, c.model, c.registration_number
          FROM car_documents d
          JOIN cars c ON c.id = d.car_id
         WHERE d.expiry_date IS NOT NULL AND d.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 60 DAY)
           AND (c.status IS NULL OR c.status NOT IN ('delivered','sold'))
      ORDER BY d.expiry_date ASC
         LIMIT 6");
    $docsExpired = ivpdNum($db, "SELECT COUNT(*) FROM car_documents d JOIN cars c ON c.id = d.car_id
                                  WHERE d.expiry_date < CURDATE() AND (c.status IS NULL OR c.status NOT IN ('delivered','sold'))");
    $docsSoon    = ivpdNum($db, "SELECT COUNT(*) FROM car_documents d JOIN cars c ON c.id = d.car_id
                                  WHERE d.expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)
                                    AND (c.status IS NULL OR c.status NOT IN ('delivered','sold'))");

    // ── What needs a person ─────────────────────────────────────────────────
    $noPhoto = ivpdNum($db, "SELECT COUNT(*) FROM cars c WHERE $STOCK AND NOT EXISTS (SELECT 1 FROM car_images ci WHERE ci.car_id = c.id)");
    $staleDelivered = ivpdNum($db, "
        SELECT COUNT(DISTINCT c.id) FROM cars c JOIN crm_leads l ON l.pinned_car_id = c.id
         WHERE l.stage = 'delivered' AND (c.status IS NULL OR c.status NOT IN ('delivered','sold'))");
    $inTransit = ivpdNum($db, "SELECT COUNT(*) FROM cars c WHERE $STOCK AND c.status = 'in_transit'");

    return [
        'now' => $now, 'today' => $today,
        'stats' => $stats, 'value' => $value, 'partsVal' => $partsVal, 'partsAll' => (int)$partsAll,
        'flow' => ['labels' => array_values($monthKeys), 'in' => $flowIn, 'out' => $flowOut,
                   'total' => array_sum($flowIn) + array_sum($flowOut)],
        'age' => $age, 'ageAvg' => $ageAvg, 'inStock' => (int)$inStock,
        'arrivals' => $arrivals, 'makes' => $makes, 'makesTotal' => $makesTotal,
        'byStatus' => $byStatus, 'byLocation' => $byLocation,
        'reorder' => $reorder, 'moves' => $moves, 'docs' => $docs,
        'attn' => [
            'partsOut' => (int)$partsOut, 'partsLow' => (int)max(0, $partsLow - $partsOut),
            'docsExpired' => (int)$docsExpired, 'docsSoon' => (int)$docsSoon,
            'aged90' => $aged90, 'noPhoto' => (int)$noPhoto, 'unpriced' => (int)$unpriced,
            'staleDelivered' => (int)$staleDelivered, 'pendingRes' => (int)$pendingRes, 'inTransit' => (int)$inTransit,
        ],
    ];
}

/**
 * Photographs of the stock, for the welcome banner: one per vehicle, newest
 * first, every file opened before it is offered and nothing under 640px wide.
 * At most six files are opened.
 */
function ivpdHeroPhotos(PDO $db): array
{
    $pick = fn(string $order): array => ivpdRows($db, "
        SELECT c.id, c.make, c.model, c.year, c.registration_number, ci.file_path
          FROM cars c
          JOIN car_images ci ON ci.id = (SELECT ci2.id FROM car_images ci2 WHERE ci2.car_id = c.id {$order} LIMIT 1)
         WHERE c.car_type = 'inventory' AND (c.status IS NULL OR c.status NOT IN ('delivered','sold'))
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

} // function_exists('ivpDashData')
