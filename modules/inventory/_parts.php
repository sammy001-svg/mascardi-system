<?php
/**
 * Parts Inventory: what the list, the form and the delete page share.
 *
 * The parts on the shelf, as the workshop portal (Parts Inventory, under LPOs)
 * and the Inventory portal both show them. One page, one set of rules, so the
 * two portals can never disagree about whether a part is running low.
 */

if (!function_exists('piCategories')) {

/** The categories a part can be filed under, each with the icon it wears. */
function piCategories(): array
{
    return [
        'Engine Parts'        => 'fa-gear',
        'Body Parts'          => 'fa-car-side',
        'Electrical'          => 'fa-bolt',
        'Tyres & Wheels'      => 'fa-circle-dot',
        'Brakes'              => 'fa-compact-disc',
        'Suspension'          => 'fa-arrows-up-down',
        'Filters'             => 'fa-filter',
        'Fluids & Lubricants' => 'fa-oil-can',
        'Interior'            => 'fa-couch',
        'Tools'               => 'fa-toolbox',
        'Other'               => 'fa-box',
    ];
}

/** The icon for a category, including ones typed in before the list was fixed. */
function piCatIcon(?string $category): string
{
    $category = trim((string)$category);
    if ($category === '') return 'fa-box-open';
    return piCategories()[$category] ?? 'fa-box';
}

/** The units a part is counted in. */
function piUnits(): array
{
    return ['piece', 'litre', 'kg', 'set', 'pair', 'box', 'roll', 'metre'];
}

/** The unit as it reads after a number: 1 piece, 4 pieces, 2 boxes, 3 kg. */
function piUnitLabel(?string $unit, $qty): string
{
    $unit = trim((string)$unit) ?: 'piece';
    if (abs((float)$qty - 1) < 0.001) return $unit;
    $plural = ['piece' => 'pieces', 'litre' => 'litres', 'kg' => 'kg', 'set' => 'sets', 'pair' => 'pairs',
               'box' => 'boxes', 'roll' => 'rolls', 'metre' => 'metres'];
    return $plural[strtolower($unit)] ?? $unit;
}

/**
 * Where a part stands: out (nothing left), low (at or below the reorder
 * level) or ok. The same test the reorder page and the dashboards use.
 *
 * @return array{0:string,1:string} [key, label]
 */
function piState(float $qty, float $reorderAt): array
{
    if ($qty <= 0)          return ['out', 'Out of stock'];
    if ($qty <= $reorderAt) return ['low', 'Running low'];
    return ['ok', 'In stock'];
}

/**
 * How full the shelf is, 0–100, for the little meter on each part. Three
 * times the reorder level reads as full, so the reorder line sits a third of
 * the way along and a part about to need ordering looks it.
 */
function piFill(float $qty, float $reorderAt): int
{
    if ($qty <= 0) return 0;
    if ($reorderAt <= 0) return 100;
    return (int)max(4, min(100, round($qty / ($reorderAt * 3) * 100)));
}

/** Shillings, with cents only when there are any: KES 1,250 or KES 99.50. */
function piMoney($n): string
{
    $n = (float)$n;
    return 'KES ' . number_format($n, abs($n - round($n)) >= 0.005 ? 2 : 0);
}

/** Shillings in short, for the banner: KES 950, KES 48.2K, KES 3.1M. */
function piCompact($n): string
{
    $n = (float)$n;
    $a = abs($n);
    if ($a >= 1e9) return 'KES ' . rtrim(rtrim(number_format($n / 1e9, 2), '0'), '.') . 'B';
    if ($a >= 1e6) return 'KES ' . rtrim(rtrim(number_format($n / 1e6, 1), '0'), '.') . 'M';
    if ($a >= 1e4) return 'KES ' . rtrim(rtrim(number_format($n / 1e3, 1), '0'), '.') . 'K';
    return 'KES ' . number_format($n);
}

/** A quantity without trailing zeros: 4, 2.5, 0.25. */
function piQty($n): string
{
    $s = number_format((float)$n, 2, '.', ',');
    return rtrim(rtrim($s, '0'), '.');
}

/**
 * May this person move stock in or out (adjust.php)? The page itself has
 * always asked for an administrator or a manager, so the buttons ask the same
 * question instead of offering a door that then refuses.
 */
function piCanAdjust(): bool
{
    return hasRole(['admin', 'manager']);
}

/** May this person delete a part? Administrators only, as before. */
function piCanDelete(): bool
{
    return canEditDelete();
}

/**
 * The reorder quantity column used to be added only when somebody opened the
 * reorder page, yet the add and edit forms write to it. Make sure it is there
 * first. Harmless when it already is.
 */
function piEnsureColumns(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db->query("SELECT reorder_qty FROM inventory LIMIT 0");
    } catch (\Throwable $e) {
        try { $db->exec("ALTER TABLE inventory ADD COLUMN reorder_qty DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER reorder_level"); }
        catch (\Throwable $_) {}
    }
}

/**
 * Reads and checks the form. Returns [values, error]; error is '' when the
 * part may be saved.
 *
 * @return array{0:array<string,mixed>,1:string}
 */
function piReadForm(array $in, bool $withQuantity): array
{
    $num = static function ($v): float {
        $v = str_replace([',', ' '], '', (string)$v);
        return is_numeric($v) ? max(0.0, round((float)$v, 2)) : 0.0;
    };
    $txt = static fn($k) => trim((string)($in[$k] ?? ''));

    $unit = $txt('unit');
    $d = [
        'part_number'   => $txt('part_number'),
        'part_name'     => $txt('part_name'),
        'description'   => $txt('description'),
        'category'      => $txt('category'),
        'brand'         => $txt('brand'),
        'make'          => $txt('make'),
        'model'         => $txt('model'),
        'code'          => $txt('code'),
        'unit'          => in_array($unit, piUnits(), true) ? $unit : 'piece',
        'unit_price'    => $num($in['unit_price'] ?? 0),
        'selling_price' => $num($in['selling_price'] ?? 0),
        'reorder_level' => $num($in['reorder_level'] ?? 5),
        'reorder_qty'   => $num($in['reorder_qty'] ?? 0),
        'supplier_id'   => (int)($in['supplier_id'] ?? 0) ?: null,
    ];
    if ($withQuantity) $d['quantity'] = $num($in['quantity'] ?? 0);

    $len = static fn($s) => function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
    $err = '';
    if ($d['part_name'] === '')            $err = 'Give the part a name: it is what people search for.';
    elseif ($len($d['part_name']) > 100)   $err = 'The part name is too long (100 characters at most).';
    elseif ($len($d['part_number']) > 50)  $err = 'The part number is too long (50 characters at most).';
    elseif ($len($d['category']) > 50)     $err = 'The category is too long (50 characters at most).';
    return [$d, $err];
}

/** The brands, makes and models already on file, for the form's suggestions. */
function piSuggestions(PDO $db): array
{
    $out = ['brand' => [], 'make' => [], 'model' => []];
    foreach (array_keys($out) as $col) {
        try {
            $out[$col] = $db->query("SELECT DISTINCT $col FROM inventory
                                      WHERE $col IS NOT NULL AND $col <> ''
                                      ORDER BY $col LIMIT 300")->fetchAll(PDO::FETCH_COLUMN);
        } catch (\Throwable $e) { $out[$col] = []; }
    }
    return $out;
}

} // function_exists('piCategories')
