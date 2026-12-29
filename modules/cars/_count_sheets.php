<?php
/**
 * Stock count sheets: the printed lists the yard counts its cars and keys
 * against.
 *
 * Three sheets, the three the branches count on paper:
 *
 *   SV Inventory Audit       Spring Valley
 *   B1 Keys and Car Count    Lavington, building B1 (the showroom)
 *   B3 Keys and Car Count    Lavington, building B3 (workshop, trade-in / sale
 *                            on behalf, showroom, reserved) and the cars out
 *                            at external vendors
 *
 * A sheet is a set of floors, and a floor is a location: the Location column
 * of the paper sheets is the branch (the parent location) and the Floor
 * column the sub-location. Ticking a branch takes in every floor under it.
 * Until somebody chooses a sheet's floors (Vehicle stock > Count sheets >
 * Set up the sheets) they are suggested from the locations' names, so the
 * sheets work on the day they are uploaded.
 *
 * What is listed: every vehicle the company is holding at those floors
 * (stock, trade-in, sale on behalf) that has not been delivered or sold.
 * Client cars in for service are not company stock and are left off, as the
 * stock take leaves them off.
 */

if (!function_exists('scDefinitions')) {

if (!defined('SC_SETTING')) define('SC_SETTING', 'stock_count_sheets');

/**
 * The three sheets as shipped: what they are called, and how their floors are
 * recognised by name until somebody chooses them.
 */
function scDefinitions(): array
{
    return [
        'sv' => ['name'  => 'SV Inventory Audit',    'title' => 'Inventory Audit',  'place' => 'Spring Valley',
                 'match' => ['/spring\s*valley/i', '/^\s*sv\b/i']],
        'b1' => ['name'  => 'B1 Keys and Car Count', 'title' => 'Keys & Car Count', 'place' => 'Lavington B1',
                 'match' => ['/\bb\s*-?\s*1\b/i']],
        'b3' => ['name'  => 'B3 Keys and Car Count', 'title' => 'Keys & Car Count', 'place' => 'Lavington B3',
                 'match' => ['/\bb\s*-?\s*3\b/i', '/external\s*vendor/i']],
    ];
}

/**
 * Every location, branches first and each branch's floors under it, keyed by
 * id. An install that predates sub-locations has no parent_id column; then
 * every location is a branch of its own.
 */
function scLocations(PDO $db): array
{
    $rows = [];
    try {
        $rows = $db->query("SELECT l.id, l.name, l.type, l.status, l.parent_id, p.name AS parent_name
                              FROM locations l
                              LEFT JOIN locations p ON p.id = l.parent_id
                             ORDER BY COALESCE(p.name, l.name), (l.parent_id IS NOT NULL), l.name")
                   ->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        try {
            $rows = $db->query("SELECT id, name, type, status, NULL AS parent_id, NULL AS parent_name
                                  FROM locations ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e2) { $rows = []; }
    }
    $out = [];
    foreach ($rows as $r) {
        $r['id']        = (int)$r['id'];
        $r['parent_id'] = $r['parent_id'] !== null ? (int)$r['parent_id'] : null;
        $out[$r['id']]  = $r;
    }
    // A floor whose branch has gone is a branch of its own.
    foreach ($out as $id => $r) {
        if ($r['parent_id'] !== null && !isset($out[$r['parent_id']])) {
            $out[$id]['parent_id'] = null; $out[$id]['parent_name'] = null;
        }
    }
    return $out;
}

/** The floors a branch is split into, in name order. */
function scChildren(array $locs, int $id): array
{
    $kids = [];
    foreach ($locs as $l) if ($l['parent_id'] === $id) $kids[] = $l['id'];
    return $kids;
}

/** The floors a sheet is suggested to cover, from the locations' names. */
function scSuggest(array $def, array $locs): array
{
    $ids = [];
    foreach ($locs as $l) {
        foreach ($def['match'] as $rx) {
            if (preg_match($rx, (string)$l['name'])) { $ids[] = $l['id']; break; }
        }
    }
    return $ids;
}

/**
 * The three sheets, each with its floors: as chosen and saved, or as
 * suggested. 'chosen' says which.
 */
function scLoad(array $locs): array
{
    $saved = json_decode((string)getSetting(SC_SETTING, ''), true);
    if (!is_array($saved)) $saved = [];
    $out = [];
    foreach (scDefinitions() as $key => $def) {
        $s = is_array($saved[$key] ?? null) ? $saved[$key] : [];
        $locIds = array_values(array_filter(array_map('intval', (array)($s['locs'] ?? [])), fn($id) => isset($locs[$id])));
        $chosen = array_key_exists('locs', $s);
        $out[$key] = [
            'key'    => $key,
            'name'   => trim((string)($s['name']  ?? '')) ?: $def['name'],
            'title'  => trim((string)($s['title'] ?? '')) ?: $def['title'],
            'place'  => trim((string)($s['place'] ?? '')) ?: $def['place'],
            'locs'   => $chosen ? $locIds : scSuggest($def, $locs),
            'chosen' => $chosen,
        ];
    }
    return $out;
}

/** Saves the sheets as given: [key => [name, title, place, locs]]. */
function scSave(PDO $db, array $sheets): void
{
    $keep = [];
    foreach (scDefinitions() as $key => $def) {
        if (!isset($sheets[$key])) continue;
        $s = $sheets[$key];
        $keep[$key] = [
            'name'  => mb_substr(trim((string)($s['name']  ?? '')), 0, 80),
            'title' => mb_substr(trim((string)($s['title'] ?? '')), 0, 80),
            'place' => mb_substr(trim((string)($s['place'] ?? '')), 0, 80),
            'locs'  => array_values(array_unique(array_map('intval', (array)($s['locs'] ?? [])))),
        ];
    }
    $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
                  ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
       ->execute([SC_SETTING, json_encode($keep, JSON_UNESCAPED_UNICODE)]);
}

/** Back to the suggested floors and the names as shipped. */
function scReset(PDO $db): void
{
    $db->prepare("DELETE FROM settings WHERE setting_key = ?")->execute([SC_SETTING]);
}

/**
 * The floors a sheet covers, in the order they print: each chosen location,
 * every floor under a chosen branch, branches before their floors. A
 * supervisor only ever sees their own location and the floors under it.
 */
function scResolve(array $locIds, array $locs, ?int $onlyLoc = null): array
{
    $want = [];
    foreach ($locIds as $id) {
        if (!isset($locs[$id])) continue;
        $want[$id] = true;
        foreach (scChildren($locs, $id) as $k) $want[$k] = true;
    }
    if ($onlyLoc) {
        $want = array_filter($want, fn($v, $id) => $id === $onlyLoc || ($locs[$id]['parent_id'] ?? null) === $onlyLoc,
                             ARRAY_FILTER_USE_BOTH);
    }
    // In the locations' own order: branch, then its floors.
    return array_values(array_filter(array_keys($locs), fn($id) => isset($want[$id])));
}

/** The branch a floor belongs to (the floor itself when it is a branch). */
function scBranch(array $locs, int $id): string
{
    $l = $locs[$id] ?? null;
    if (!$l) return '';
    return (string)($l['parent_name'] ?? '') !== '' ? (string)$l['parent_name'] : (string)$l['name'];
}

/** The SQL that says "a vehicle the company is holding". */
function scHeldSql(string $c = 'c'): string
{
    return "($c.car_type IS NULL OR $c.car_type <> 'client')
            AND ($c.status IS NULL OR $c.status NOT IN ('delivered','sold','cancelled'))";
}

/** How many vehicles each location is holding: [location_id => n]. */
function scCountsByLocation(PDO $db): array
{
    $out = [];
    try {
        foreach ($db->query("SELECT c.location_id, COUNT(*) n FROM cars c
                              WHERE c.location_id IS NOT NULL AND " . scHeldSql() . "
                              GROUP BY c.location_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['location_id']] = (int)$r['n'];
        }
    } catch (\Throwable $e) {}
    return $out;
}

/** The vehicles on a set of floors, by make and model. */
function scCars(PDO $db, array $ids): array
{
    if (!$ids) return [];
    $in = implode(',', array_map('intval', $ids));
    try {
        return $db->query("SELECT c.id, c.product_id, c.make, c.model, c.year, c.color,
                                  c.registration_number, c.chassis_number, c.status, c.car_type, c.location_id
                             FROM cars c
                            WHERE c.location_id IN ($in) AND " . scHeldSql() . "
                            ORDER BY c.make ASC, c.model ASC, c.year DESC, c.id ASC")
                  ->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        error_log('count sheet cars: ' . $e->getMessage());
        return [];
    }
}

/**
 * The key register for a set of cars: [car_id => [n, missing, away]] where
 * away is a key in transit or with a driver.
 */
function scKeys(PDO $db, array $carIds): array
{
    if (!$carIds) return [];
    $in  = implode(',', array_map('intval', $carIds));
    $out = [];
    try {
        foreach ($db->query("SELECT car_id, COUNT(*) n,
                                    SUM(status = 'missing') missing,
                                    SUM(status IN ('in_transit','with_driver')) away
                               FROM car_keys WHERE car_id IN ($in) GROUP BY car_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['car_id']] = ['n' => (int)$r['n'], 'missing' => (int)$r['missing'], 'away' => (int)$r['away']];
        }
    } catch (\Throwable $e) {}
    return $out;
}

/** What a vehicle is, when that is worth saying on the sheet: [label, tone]. */
function scFlags(array $c): array
{
    $f = [];
    if ($c['car_type'] === 'trade_in')       $f[] = ['Trade-in', 'info'];
    if ($c['car_type'] === 'sale_on_behalf') $f[] = ['Sale on behalf', 'info'];
    $st = [
        'reserved'      => ['Reserved', 'warn'],
        'in_transit'    => ['In transit', 'bad'],
        'in_workshop'   => ['In workshop', 'mute'],
        'in_assessment' => ['In assessment', 'mute'],
    ][(string)$c['status']] ?? null;
    if ($st) $f[] = $st;
    return $f;
}

/**
 * What the Vehicle stock menu shows for each sheet: how many floors and
 * vehicles, and the floors' names when there are few.
 */
function scSummaries(array $sheets, array $locs, array $counts, ?int $onlyLoc = null): array
{
    $out = [];
    foreach ($sheets as $key => $s) {
        $ids = scResolve($s['locs'], $locs, $onlyLoc);
        $n   = 0;
        foreach ($ids as $id) $n += $counts[$id] ?? 0;
        $names = array_map(fn($id) => $locs[$id]['name'], $ids);
        $out[$key] = [
            'floors'  => count($ids),
            'cars'    => $n,
            'where'   => !$ids ? 'No floors chosen yet'
                       : (count($ids) <= 2 ? implode(' · ', $names) : count($ids) . ' floors · ' . scBranch($locs, $ids[0])),
        ];
    }
    return $out;
}

} // function_exists('scDefinitions')
