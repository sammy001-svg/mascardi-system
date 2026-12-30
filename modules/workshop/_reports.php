<?php
/**
 * The workshop's reports, each worked out once.
 *
 * The checks the floor carries out (VIP, PDI, MQC, CS, Insurance), the money
 * the workshop brings in, and the Vehicle Summaries: every CS car booked, with
 * what it cost and earned (built in _vehicle_summary.php). Each is built here into one plain
 * structure, and the screen, the Excel workbook and the PDF all draw that same
 * structure. That is the point of this file. Three outputs computed three
 * times will one day disagree, and a download that says something different
 * from the screen it was downloaded from is worse than no report at all.
 *
 * A report:
 *   key, short, title, doc_title, blurb, icon
 *   period     from wkrPeriod()
 *   kpis       [['label', 'value', 'type', 'note', 'tone'], …]
 *   groups     [[section, section, …], …]   sections in a group sit side by side
 *   register   a section, plus 'hrefs' (row index => url) and 'href_col'
 *   notes      [string, …]   what the figures mean, in words
 *
 * A section: title, aside, span, min, cols, rows, total. On the page, span is
 *            its share of a row and min the narrowest it can be (in pixels)
 *            before it moves to a row of its own.
 * A column:  label, type, w (relative width), xw (Excel width), sum (Excel
 *            totals it with a formula), pdf (false to leave it off the PDF),
 *            screen (false to leave it off the page), wrap (false to keep a
 *            short label on one line on the page), sub (on the page, the
 *            columns whose values are written under this one in small type).
 *            The downloads always carry every column; the page folds a few
 *            together so a register still fits a laptop screen.
 *
 * Column types: text, int, money, pct, date, km, chip. Values are kept raw
 * (numbers as numbers, dates as Y-m-d, percentages as fractions, chips as
 * ['t' => text, 'tone' => role]) and each output formats them its own way.
 * Excel gets real numbers and dates it can sum and sort; the screen and the
 * PDF get them written out.
 *
 * Dates are settled by the database, not by PHP. PHP runs UTC on the server
 * and MySQL runs Nairobi time, so "this month" worked out in PHP is three hours
 * adrift, which on the first and last day of a month is a whole month wrong.
 * The workshop dashboard follows the same rule for the same reason.
 */

require_once __DIR__ . '/_shell.php';
require_once __DIR__ . '/../assessments/_schema.php';
require_once __DIR__ . '/../lpo/_lpo.php';

if (!function_exists('wkrCatalog')) {

/** The five reports, in the order the workshop does the work. */
function wkrCatalog(): array
{
    $about = [
        'VIP' => ['fa-right-to-bracket',
                  'Every vehicle intake check in the period: the condition each vehicle arrived in, who checked it, and every defect noted.'],
        'PDI' => ['fa-clipboard-check',
                  'Every pre-delivery inspection in the period: the condition vehicles were handed over in, and any defect still open.'],
        'MQC' => ['fa-gears',
                  'Every mechanical quality check in the period: outcomes, who carried them out, and the defects they raised.'],
        'CS'  => ['fa-handshake',
                  'Every client service assessment in the period: whose vehicle it was, its condition, and what was found.'],
        'Insurance' => ['fa-shield-halved',
                  'Every insurance assessment in the period: condition, accident, or policy evaluations carried out for cover or claims.'],
    ];
    $out = [];
    foreach (wkAssessmentKinds() as $short => [$long, $type]) {
        $out[strtolower($short)] = [
            'short' => $short, 'title' => $long, 'type' => $type, 'module' => 'assessments',
            'doc_title' => $long . ' (' . $short . ') Report',
            'icon' => $about[$short][0] ?? 'fa-clipboard-check', 'blurb' => $about[$short][1] ?? '',
        ];
    }
    $out['income'] = [
        'short' => 'Income', 'title' => 'Workshop Income', 'type' => null, 'module' => 'invoices',
        'doc_title' => 'Workshop Income Report', 'icon' => 'fa-sack-dollar',
        'blurb' => 'What the workshop invoiced in the period, what has been collected against it, and what is still owed.',
    ];
    // Every CS car booked: what each cost in LPOs, what it was invoiced and
    // the profit on it (_vehicle_summary.php). Money, so it follows invoices.
    $out['vehicles'] = [
        'short' => 'Vehicle Summaries', 'title' => 'CS Vehicle Summaries', 'type' => null, 'module' => 'invoices',
        'doc_title' => 'CS Vehicle Summary Report', 'icon' => 'fa-car-side',
        'blurb' => 'Every CS car booked in the period, with what its LPOs cost, what was invoiced and the profit on it.',
    ];
    return $out;
}

/** Which reports this person may open. Each follows its own module's access. */
function wkrAllowed(): array
{
    return array_filter(wkrCatalog(), fn($r) => canAccess($r['module']));
}

/* ── The period ──────────────────────────────────────────────────────────── */

function wkrPresets(): array
{
    return [
        'this_month'   => 'This month',
        'last_month'   => 'Last month',
        'this_quarter' => 'This quarter',
        'last_quarter' => 'Last quarter',
        'this_year'    => 'This year',
        'last_year'    => 'Last year',
        'last_30'      => 'Last 30 days',
        'custom'       => 'Custom range',
    ];
}

/** A Y-m-d string, if that is what it is. */
function wkrDate(?string $s): ?DateTimeImmutable
{
    $s = trim((string)$s);
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return ($d && $d->format('Y-m-d') === $s) ? $d : null;
}

/**
 * The period a request asks for.
 *
 * @return array{key:string, from:string, to:string, name:string, range:string,
 *               label:string, today:string, query:array}
 */
function wkrPeriod(PDO $db, array $q): array
{
    $today = wkrDate((string)$db->query('SELECT CURDATE()')->fetchColumn()) ?? new DateTimeImmutable('today');
    $key   = (string)($q['period'] ?? 'this_month');
    if (!isset(wkrPresets()[$key])) $key = 'this_month';

    $y = (int)$today->format('Y');
    $qStart = $today->setDate($y, intdiv((int)$today->format('n') - 1, 3) * 3 + 1, 1);

    switch ($key) {
        case 'last_month':
            $from = $today->modify('first day of last month');
            $to   = $from->modify('last day of this month');
            $name = $from->format('F Y');
            break;
        case 'this_quarter':
            $from = $qStart;
            $to   = $qStart->modify('+2 months')->modify('last day of this month');
            $name = 'Q' . (intdiv((int)$from->format('n') - 1, 3) + 1) . ' ' . $from->format('Y');
            break;
        case 'last_quarter':
            $from = $qStart->modify('-3 months');
            $to   = $qStart->modify('-1 day');
            $name = 'Q' . (intdiv((int)$from->format('n') - 1, 3) + 1) . ' ' . $from->format('Y');
            break;
        case 'this_year':
            $from = $today->setDate($y, 1, 1);
            $to   = $today->setDate($y, 12, 31);
            $name = (string)$y;
            break;
        case 'last_year':
            $from = $today->setDate($y - 1, 1, 1);
            $to   = $today->setDate($y - 1, 12, 31);
            $name = (string)($y - 1);
            break;
        case 'last_30':
            $from = $today->modify('-29 days');
            $to   = $today;
            $name = 'Last 30 days';
            break;
        case 'custom':
            $from = wkrDate($q['from'] ?? null) ?? $today->modify('first day of this month');
            $to   = wkrDate($q['to'] ?? null)   ?? $today;
            if ($from > $to) [$from, $to] = [$to, $from];
            $name = '';
            break;
        default:
            $from = $today->modify('first day of this month');
            $to   = $from->modify('last day of this month');
            $name = $from->format('F Y');
    }

    $range = $from->format('j M Y') . ' – ' . $to->format('j M Y');
    $query = ['period' => $key];
    if ($key === 'custom') { $query['from'] = $from->format('Y-m-d'); $query['to'] = $to->format('Y-m-d'); }

    return [
        'key'   => $key,
        'from'  => $from->format('Y-m-d'),
        'to'    => $to->format('Y-m-d'),
        'name'  => $name,
        'range' => $range,
        'label' => $name !== '' ? $name . ' (' . $range . ')' : $range,
        'today' => $today->format('Y-m-d'),
        'query' => $query,
    ];
}

/* ── Formatting, shared by the screen and the PDF ────────────────────────── */

/** Whether a column holds figures, which line up on the right. */
function wkrNumeric(string $type): bool
{
    return in_array($type, ['int', 'money', 'pct', 'km'], true);
}

/** A value written out for reading. */
function wkrFmt($v, string $type): string
{
    if ($type === 'chip') return is_array($v) ? (string)($v['t'] ?? '') : (string)$v;
    if ($v === null || $v === '') return '—';
    // A label in a figure's column, which is what a totals row puts there.
    if (wkrNumeric($type) && !is_numeric($v)) return (string)$v;
    if ($type === 'date' && !wkrDate(substr((string)$v, 0, 10))) return (string)$v;
    return match ($type) {
        'int'   => number_format((float)$v),
        'money' => number_format((float)$v, 2),
        'pct'   => number_format((float)$v * 100, 1) . '%',
        'km'    => number_format((float)$v) . ' km',
        'date'  => date('j M Y', strtotime((string)$v)),
        default => (string)$v,
    };
}

/** A headline figure: whole shillings, because a tile is read at a glance. */
function wkrKpiFmt(array $k): string
{
    $v = $k['value'];
    return match ($k['type'] ?? 'int') {
        'money' => 'KES ' . number_format((float)$v),
        'pct'   => $v === null ? '—' : number_format((float)$v * 100, 1) . '%',
        'int'   => number_format((float)$v),
        default => (string)$v,
    };
}

/** KES 4.6M, KES 830K: for a label, where the exact figure is one click away. */
function wkrCompactMoney(float $v): string
{
    $a = abs($v);
    if ($a >= 1e6) return 'KES ' . rtrim(rtrim(number_format($v / 1e6, 1), '0'), '.') . 'M';
    if ($a >= 1e3) return 'KES ' . number_format($v / 1e3) . 'K';
    return 'KES ' . number_format($v);
}

function wkrShare(float $part, float $whole): ?float
{
    return $whole > 0 ? $part / $whole : null;
}

function wkrPlural(int $n, string $one, ?string $many = null): string
{
    return number_format($n) . ' ' . ($n === 1 ? $one : ($many ?? $one . 's'));
}

/* ── The four checks ─────────────────────────────────────────────────────── */

/** The five overall conditions, best first, with the tone each reads in. */
function wkrConditions(): array
{
    return [
        'excellent' => ['Excellent', 'good'],
        'good'      => ['Good',      'good'],
        'fair'      => ['Fair',      'warn'],
        'poor'      => ['Poor',      'serious'],
        'critical'  => ['Critical',  'critical'],
    ];
}

function wkrFuel(?string $f): string
{
    return [
        'empty' => 'Empty', 'quarter' => '¼', 'half' => '½', 'three_quarter' => '¾', 'full' => 'Full',
    ][(string)$f] ?? '';
}

/** One of VIP, PDI, MQC or CS, for the period. */
function wkrAssessmentReport(PDO $db, string $key, array $p): array
{
    $cat  = wkrCatalog()[$key];
    $type = $cat['type'];
    // The two columns that say whose vehicle it was arrived by migration; ask
    // for them the way the assessment pages themselves do.
    assessmentBookingEnsure($db);
    assessmentPartyEnsure($db);

    $args = [$type, $p['from'], $p['to']];

    /* Whose vehicle: the customer recorded at the time if there is one, else
       the same fallback assessmentParty() uses for older rows (the vehicle's
       own client, then its owner). Worked out in SQL so a register of a
       thousand rows is one query, not a thousand and one. */
    $st = $db->prepare("
        SELECT ca.id, ca.car_id, ca.assessment_date, ca.overall_status, ca.mileage, ca.fuel_level,
               c.make, c.model, c.year, c.registration_number, c.chassis_number,
               CASE WHEN COALESCE(NULLIF(ca.bill_to, ''),
                         CASE WHEN c.car_type IN ('client', 'sale_on_behalf') THEN 'client' ELSE 'internal' END) = 'client'
                    THEN COALESCE(NULLIF(cl.name, ''), NULLIF(cc.name, ''), NULLIF(c.owner_name, ''),
                                  NULLIF(sb.client_name, ''), 'Client not recorded')
                    ELSE NULL END                                 AS client_name,
               m.name                                             AS assessed_by,
               COALESCE(x.defects, 0)                             AS defects,
               COALESCE(x.open_defects, 0)                        AS open_defects
        FROM car_assessments ca
        JOIN cars c                 ON c.id  = ca.car_id
        LEFT JOIN clients cl        ON cl.id = ca.client_id
        LEFT JOIN clients cc        ON cc.id = COALESCE(NULLIF(c.client_id, 0), NULLIF(c.service_client_id, 0))
        LEFT JOIN service_bookings sb ON sb.id = ca.booking_id
        LEFT JOIN mechanics m       ON m.id  = ca.mechanic_id
        LEFT JOIN (
            SELECT ai.assessment_id, COUNT(*) AS defects, SUM(ai.is_resolved = 0) AS open_defects
            FROM assessment_items ai
            JOIN car_assessments a2 ON a2.id = ai.assessment_id
            WHERE a2.assessment_type = ? AND a2.assessment_date BETWEEN ? AND ?
              AND ai.`condition` <> 'good'
            GROUP BY ai.assessment_id
        ) x ON x.assessment_id = ca.id
        WHERE ca.assessment_type = ? AND ca.assessment_date BETWEEN ? AND ?
        ORDER BY ca.assessment_date, ca.id
    ");
    $st->execute(array_merge($args, $args));
    $list = $st->fetchAll(PDO::FETCH_ASSOC);

    /* CS checks are recorded on the Quick Assessment form now (assessments/
       cs.php), with its own condition scale and no parts checklist, so they
       join the register as checks with no defects itemised. */
    if ($type === 'client_service') {
        require_once BASE_PATH . '/modules/quick_assessments/_schema.php';
        qaEnsureSchema($db);
        try {
            $qs = $db->prepare("
                SELECT qa.id, qa.assessment_number, qa.car_id, qa.assessment_date, qa.overall_condition,
                       qa.check_mileage, qa.check_fuel_level, qa.client_name, qa.assessed_by,
                       COALESCE(NULLIF(c.make, ''), qa.car_make)                  AS make,
                       COALESCE(NULLIF(c.model, ''), qa.car_model)                AS model,
                       COALESCE(c.year, qa.car_year)                              AS year,
                       COALESCE(NULLIF(c.registration_number, ''), qa.car_registration) AS registration_number,
                       c.chassis_number
                  FROM quick_assessments qa
             LEFT JOIN cars c ON c.id = qa.car_id
                 WHERE qa.desk = 'cs' AND qa.assessment_date BETWEEN ? AND ?");
            $qs->execute([$p['from'], $p['to']]);
            foreach ($qs->fetchAll(PDO::FETCH_ASSOC) as $q) {
                $plate = strtoupper(preg_replace('/\s+/', '', (string)$q['registration_number']) ?? '');
                $list[] = [
                    'id' => (int)$q['id'], 'ref' => (string)$q['assessment_number'],
                    'href' => BASE_URL . '/modules/quick_assessments/view.php?id=' . (int)$q['id'],
                    'car_id' => (int)$q['car_id'],
                    'car_key' => $q['car_id'] ? 'c' . (int)$q['car_id'] : ($plate !== '' ? 'r' . $plate : 'q' . (int)$q['id']),
                    'assessment_date' => $q['assessment_date'],
                    'overall_status' => qaConditionAsStatus($q['overall_condition']),
                    'mileage' => is_numeric($q['check_mileage']) ? (int)$q['check_mileage'] : null,
                    'fuel_level' => null, 'fuel_text' => (string)$q['check_fuel_level'],
                    'make' => (string)$q['make'], 'model' => (string)$q['model'], 'year' => $q['year'],
                    'registration_number' => (string)$q['registration_number'], 'chassis_number' => (string)($q['chassis_number'] ?? ''),
                    'client_name' => trim((string)$q['client_name']) !== '' ? $q['client_name'] : 'Client not recorded',
                    'assessed_by' => (string)$q['assessed_by'],
                    'defects' => 0, 'open_defects' => 0,
                ];
            }
            usort($list, static fn($a, $b) => [$a['assessment_date'], (int)$a['id']] <=> [$b['assessment_date'], (int)$b['id']]);
        } catch (\Throwable $e) { error_log('wkrAssessmentReport CS: ' . $e->getMessage()); }
    }

    $st = $db->prepare("
        SELECT COALESCE(NULLIF(TRIM(ai.part_category), ''), 'Other') AS area,
               SUM(ai.`condition` = 'minor_damage')  AS minor,
               SUM(ai.`condition` = 'major_damage')  AS major,
               SUM(ai.`condition` = 'missing')       AS missing,
               SUM(ai.`condition` = 'needs_service') AS service,
               COUNT(*)                              AS total,
               SUM(ai.is_resolved = 0)               AS open_n
        FROM assessment_items ai
        JOIN car_assessments ca ON ca.id = ai.assessment_id
        WHERE ca.assessment_type = ? AND ca.assessment_date BETWEEN ? AND ?
          AND ai.`condition` <> 'good'
        GROUP BY area
        ORDER BY total DESC, area
    ");
    $st->execute($args);
    $areas = $st->fetchAll(PDO::FETCH_ASSOC);

    /* ── Figures ── */
    $conds   = wkrConditions();
    $n       = count($list);
    $byCond  = array_fill_keys(array_keys($conds), 0);
    $byWho   = [];
    $cars    = [];
    $defects = 0;
    $open    = 0;
    foreach ($list as $r) {
        $c = (string)$r['overall_status'];
        if (isset($byCond[$c])) $byCond[$c]++;
        $who = trim((string)$r['assessed_by']) !== '' ? $r['assessed_by'] : 'Not recorded';
        $byWho[$who] ??= ['n' => 0, 'good' => 0];
        $byWho[$who]['n']++;
        if ($c === 'excellent' || $c === 'good') $byWho[$who]['good']++;
        $cars[$r['car_key'] ?? ('c' . (int)$r['car_id'])] = true;
        $defects += (int)$r['defects'];
        $open    += (int)$r['open_defects'];
    }
    // Most checks first; checks with nobody recorded against them go last
    // whatever their number, because they are a gap and not a person.
    uksort($byWho, fn($a, $b) => (($a === 'Not recorded') <=> ($b === 'Not recorded'))
                              ?: ($byWho[$b]['n'] <=> $byWho[$a]['n']) ?: strcmp($a, $b));
    $good    = $byCond['excellent'] + $byCond['good'];
    $bad     = $byCond['poor'] + $byCond['critical'];
    $nCars   = count($cars);

    $kpis = [
        ['label' => 'Checks carried out', 'value' => $n, 'type' => 'int',
         'note' => wkrPlural($nCars, 'vehicle'), 'tone' => 'accent'],
        ['label' => 'Good or better', 'value' => wkrShare($good, $n), 'type' => 'pct',
         'note' => $n ? number_format($good) . ' of ' . number_format($n) . ' checks' : 'No checks yet', 'tone' => 'good'],
        ['label' => 'Poor or critical', 'value' => $bad, 'type' => 'int',
         'note' => $n ? number_format((wkrShare($bad, $n) ?? 0) * 100, 1) . '% of checks' : 'No checks yet',
         'tone' => $bad > 0 ? 'critical' : 'good'],
        ['label' => 'Defects recorded', 'value' => $defects, 'type' => 'int',
         'note' => $n ? number_format($defects / $n, 1) . ' per check' : 'No checks yet', 'tone' => 'warn'],
        ['label' => 'Defects still open', 'value' => $open, 'type' => 'int',
         'note' => number_format($defects - $open) . ' resolved', 'tone' => $open > 0 ? 'critical' : 'good'],
    ];

    /* ── Breakdowns ── */
    $condRows = [];
    foreach ($conds as $k => [$label, $tone]) {
        $condRows[] = [['t' => $label, 'tone' => $tone], $byCond[$k], wkrShare($byCond[$k], $n)];
    }
    $whoRows = [];
    foreach ($byWho as $who => $w) {
        $whoRows[] = [$who, $w['n'], wkrShare($w['n'], $n), wkrShare($w['good'], $w['n'])];
    }
    $areaRows = [];
    $aTot = ['minor' => 0, 'major' => 0, 'missing' => 0, 'service' => 0, 'total' => 0, 'open_n' => 0];
    foreach ($areas as $a) {
        $areaRows[] = [$a['area'], (int)$a['minor'], (int)$a['major'], (int)$a['missing'],
                       (int)$a['service'], (int)$a['total'], (int)$a['open_n']];
        foreach ($aTot as $f => $_) $aTot[$f] += (int)$a[$f];
    }

    $groups = [[
        ['title' => 'Condition on the day', 'span' => 0.95, 'min' => 300,
         'cols'  => [['label' => 'Condition', 'type' => 'chip', 'w' => 2],
                     ['label' => 'Checks', 'type' => 'int', 'w' => 1.2],
                     ['label' => 'Share', 'type' => 'pct', 'w' => 1.2]],
         'rows'  => $condRows,
         'total' => ['Total', $n, $n ? 1.0 : null]],
        ['title' => 'Carried out by', 'span' => 1.2, 'min' => 425,
         'cols'  => [['label' => 'Mechanic', 'type' => 'text', 'w' => 2.4],
                     ['label' => 'Checks', 'type' => 'int', 'w' => 1],
                     ['label' => 'Share', 'type' => 'pct', 'w' => 1],
                     ['label' => 'Good or better', 'type' => 'pct', 'w' => 1.5]],
         'rows'  => $whoRows,
         'total' => ['Total', $n, $n ? 1.0 : null, wkrShare($good, $n)]],
        ['title' => 'Defects by area', 'span' => 1.35, 'min' => 480,
         'cols'  => [['label' => 'Area', 'type' => 'text', 'w' => 2.6],
                     ['label' => 'Minor', 'type' => 'int', 'w' => 1],
                     ['label' => 'Major', 'type' => 'int', 'w' => 1],
                     ['label' => 'Missing', 'type' => 'int', 'w' => 1.1],
                     ['label' => 'Service', 'type' => 'int', 'w' => 1.1],
                     ['label' => 'Total', 'type' => 'int', 'w' => 1],
                     ['label' => 'Open', 'type' => 'int', 'w' => 1]],
         'rows'  => $areaRows,
         'total' => $areaRows ? ['Total', $aTot['minor'], $aTot['major'], $aTot['missing'],
                                 $aTot['service'], $aTot['total'], $aTot['open_n']] : null,
         'empty' => 'No defects recorded in this period.'],
    ]];

    /* ── The register ── */
    $rows  = [];
    $hrefs = [];
    foreach ($list as $i => $r) {
        [$cLabel, $cTone] = $conds[(string)$r['overall_status']] ?? [ucfirst((string)$r['overall_status']), 'mute'];
        $rows[] = [
            $r['assessment_date'],
            $r['ref'] ?? ('#' . $r['id']),
            trim(($r['year'] ? $r['year'] . ' ' : '') . $r['make'] . ' ' . $r['model']),
            (string)($r['registration_number'] ?? ''),
            (string)($r['chassis_number'] ?? ''),
            $r['client_name'] ?? 'Yard stock',
            trim((string)$r['assessed_by']) !== '' ? $r['assessed_by'] : '—',
            $r['mileage'] !== null && (int)$r['mileage'] > 0 ? (int)$r['mileage'] : null,
            $r['fuel_text'] ?? wkrFuel($r['fuel_level']),
            ['t' => $cLabel, 'tone' => $cTone],
            (int)$r['defects'],
            (int)$r['open_defects'],
        ];
        $hrefs[$i] = $r['href'] ?? (BASE_URL . '/modules/assessments/view.php?id=' . (int)$r['id']);
    }

    $register = [
        'title' => 'Register of checks',
        'aside' => wkrPlural($n, 'check'),
        'cols'  => [
            ['label' => 'Date',        'type' => 'date', 'w' => 6.5, 'xw' => 13],
            ['label' => 'Ref.',        'type' => 'text', 'w' => 4.2, 'xw' => 8],
            ['label' => 'Vehicle',     'type' => 'text', 'w' => 13,  'xw' => 28, 'sub' => [3, 4]],
            ['label' => 'Reg. No.',    'type' => 'text', 'w' => 7,   'xw' => 12, 'screen' => false],
            ['label' => 'Chassis',     'type' => 'text', 'w' => 11,  'xw' => 22, 'screen' => false],
            ['label' => 'Client',      'type' => 'text', 'w' => 12,  'xw' => 26],
            ['label' => 'Carried out by', 'type' => 'text', 'w' => 10, 'xw' => 20],
            ['label' => 'Mileage',     'type' => 'km',   'w' => 6.5, 'xw' => 12],
            ['label' => 'Fuel',        'type' => 'text', 'w' => 4,   'xw' => 7],
            ['label' => 'Condition',   'type' => 'chip', 'w' => 6.5, 'xw' => 12],
            ['label' => 'Defects',     'type' => 'int',  'w' => 5,   'xw' => 9, 'sum' => true],
            ['label' => 'Open',        'type' => 'int',  'w' => 4,   'xw' => 8, 'sum' => true],
        ],
        'rows'  => $rows,
        'total' => ['Total', '', wkrPlural($n, 'check') . ' · ' . wkrPlural($nCars, 'vehicle'),
                    '', '', '', '', null, '', '', $defects, $open],
        'hrefs' => $hrefs,
        'href_col' => 1,
        'empty' => 'No ' . $cat['short'] . ' checks were carried out in this period.',
    ];

    return $cat + [
        'key'      => $key,
        'period'   => $p,
        'kpis'     => $kpis,
        'groups'   => $groups,
        'register' => $register,
        'notes'    => [
            'Each check is counted on the date it was carried out.',
            'Good or better counts the checks whose overall condition was recorded as Excellent or Good.',
            'A defect is any checklist item recorded as anything other than good: minor or major damage, '
            . 'missing, or needing service. Open means it has not yet been marked resolved.',
            'Client is the customer the vehicle was checked for. Yard stock means the vehicle was the yard\'s own.',
        ],
    ];
}

/* ── Workshop income ─────────────────────────────────────────────────────── */

/** Payment status as the register shows it. */
function wkrPayStatus(string $s): array
{
    return [
        'paid'    => ['Paid',      'good'],
        'partial' => ['Part-paid', 'warn'],
        'unpaid'  => ['Unpaid',    'critical'],
    ][$s] ?? [ucfirst($s), 'mute'];
}

/**
 * What the workshop invoiced in the period, and where that money is.
 *
 * Workshop income is the invoices module: invoices are raised from job cards
 * and quotations for work on a vehicle. Vehicle sales are recorded separately
 * and are not part of it.
 *
 * Paid and balance come from the invoice's own amount_paid, which is what every
 * payment, M-Pesa confirmation and reversal keeps up to date, and what the
 * invoice itself shows as Amount Paid.
 */
function wkrIncomeReport(PDO $db, array $p): array
{
    $cat  = wkrCatalog()['income'];
    $args = [$p['from'], $p['to']];

    $st = $db->prepare("
        SELECT i.id, i.invoice_number, i.date, i.due_date, i.status,
               i.subtotal, i.discount, i.tax_amount, i.total, i.amount_paid,
               COALESCE(NULLIF(i.customer_name, ''), NULLIF(cl.name, ''), 'Customer not recorded') AS customer,
               c.make, c.model, c.year, c.registration_number,
               j.job_number
        FROM invoices i
        LEFT JOIN cars c          ON c.id  = i.car_id
        LEFT JOIN clients cl      ON cl.id = i.client_id
        LEFT JOIN workshop_jobs j ON j.id  = i.job_id
        WHERE i.date BETWEEN ? AND ? AND i.status <> 'cancelled'
        ORDER BY i.date, i.invoice_number
    ");
    $st->execute($args);
    $list = $st->fetchAll(PDO::FETCH_ASSOC);

    $st = $db->prepare("
        SELECT ii.invoice_id, ii.item_type, SUM(ii.total) AS amt
        FROM invoice_items ii
        JOIN invoices i ON i.id = ii.invoice_id
        WHERE i.date BETWEEN ? AND ? AND i.status <> 'cancelled'
        GROUP BY ii.invoice_id, ii.item_type
    ");
    $st->execute($args);
    $items = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $it) {
        $items[(int)$it['invoice_id']][(string)$it['item_type']] = (float)$it['amt'];
    }

    $st = $db->prepare("SELECT COUNT(*), COALESCE(SUM(total), 0) FROM invoices
                        WHERE date BETWEEN ? AND ? AND status = 'cancelled'");
    $st->execute($args);
    [$cancelN, $cancelV] = $st->fetch(PDO::FETCH_NUM);

    $today = new DateTimeImmutable($p['today']);

    /* ── Walk the invoices once ── */
    $T = ['gross' => 0.0, 'disc' => 0.0, 'net' => 0.0, 'vat' => 0.0, 'total' => 0.0,
          'paid' => 0.0, 'bal' => 0.0, 'overdue' => 0.0];
    $types = ['part' => 0.0, 'labour' => 0.0, 'service' => 0.0, 'none' => 0.0];
    $status = [];
    $months = [];
    $ages   = ['current' => [0, 0.0], 'd30' => [0, 0.0], 'd60' => [0, 0.0], 'd90' => [0, 0.0], 'over' => [0, 0.0]];
    $cust   = [];
    $nOwing = 0;
    $nOverdue = 0;

    // Every month in the period, so a month with nothing in it shows as nothing
    // rather than disappearing from the table.
    for ($m = new DateTimeImmutable(substr($p['from'], 0, 7) . '-01'); $m->format('Y-m') <= substr($p['to'], 0, 7); $m = $m->modify('+1 month')) {
        $months[$m->format('Y-m')] = ['label' => $m->format('M Y'), 'n' => 0, 'net' => 0.0, 'vat' => 0.0,
                                      'total' => 0.0, 'paid' => 0.0, 'bal' => 0.0];
    }

    $rows  = [];
    $hrefs = [];
    foreach ($list as $i => $r) {
        $sub  = (float)$r['subtotal'];
        $disc = (float)$r['discount'];
        $net  = $sub - $disc;
        $vat  = (float)$r['tax_amount'];
        $tot  = (float)$r['total'];
        $paid = (float)$r['amount_paid'];
        $bal  = max(0.0, round($tot - $paid, 2));
        $due  = wkrDate(substr((string)($r['due_date'] ?: $r['date']), 0, 10)) ?? $today;
        $late = ($bal > 0 && $today > $due) ? (int)$due->diff($today)->days : 0;

        $T['gross'] += $sub;  $T['disc'] += $disc; $T['net'] += $net; $T['vat'] += $vat;
        $T['total'] += $tot;  $T['paid'] += $paid; $T['bal'] += $bal;
        if ($bal > 0) $nOwing++;
        if ($late > 0) { $T['overdue'] += $bal; $nOverdue++; }

        /* By type. An invoice's lines are before discount and VAT and should
           add up to its subtotal. Where they do not (an invoice raised before
           lines were kept, or edited by hand), the whole subtotal counts as
           not itemised, so the table always adds up to the gross. */
        $lines = $items[(int)$r['id']] ?? [];
        if ($lines && abs(array_sum($lines) - $sub) < 0.01) {
            foreach ($lines as $t => $amt) {
                $types[isset($types[$t]) && $t !== 'none' ? $t : 'service'] += $amt;
            }
        } else {
            $types['none'] += $sub;
        }

        $sk = (string)$r['status'];
        $status[$sk] ??= ['n' => 0, 'total' => 0.0, 'paid' => 0.0, 'bal' => 0.0];
        $status[$sk]['n']++;
        $status[$sk]['total'] += $tot; $status[$sk]['paid'] += $paid; $status[$sk]['bal'] += $bal;

        $mk = substr((string)$r['date'], 0, 7);
        if (isset($months[$mk])) {
            $months[$mk]['n']++;
            $months[$mk]['net'] += $net; $months[$mk]['vat'] += $vat; $months[$mk]['total'] += $tot;
            $months[$mk]['paid'] += $paid; $months[$mk]['bal'] += $bal;
        }

        if ($bal > 0) {
            $a = $late <= 0 ? 'current' : ($late <= 30 ? 'd30' : ($late <= 60 ? 'd60' : ($late <= 90 ? 'd90' : 'over')));
            $ages[$a][0]++;
            $ages[$a][1] += $bal;
        }

        $who = (string)$r['customer'];
        $cust[$who] ??= ['n' => 0, 'total' => 0.0, 'paid' => 0.0, 'bal' => 0.0];
        $cust[$who]['n']++;
        $cust[$who]['total'] += $tot; $cust[$who]['paid'] += $paid; $cust[$who]['bal'] += $bal;

        [$sLabel, $sTone] = wkrPayStatus($sk);
        $rows[] = [
            (string)$r['invoice_number'],
            $r['date'],
            $who,
            trim(($r['year'] ? $r['year'] . ' ' : '') . $r['make'] . ' ' . $r['model']),
            (string)($r['registration_number'] ?? ''),
            (string)($r['job_number'] ?? ''),
            $net, $vat, $tot, $paid, $bal,
            ['t' => $sLabel, 'tone' => $sTone],
            $due->format('Y-m-d'),
            $late > 0 ? $late : null,
        ];
        $hrefs[$i] = BASE_URL . '/modules/invoices/view.php?id=' . (int)$r['id'];
    }
    $n = count($list);

    $kpis = [
        ['label' => 'Invoiced (incl. VAT)', 'value' => $T['total'], 'type' => 'money',
         'note' => wkrPlural($n, 'invoice'), 'tone' => 'accent'],
        ['label' => 'Net of VAT', 'value' => $T['net'], 'type' => 'money',
         'note' => 'VAT KES ' . number_format($T['vat']), 'tone' => 'info'],
        ['label' => 'Collected', 'value' => $T['paid'], 'type' => 'money',
         'note' => $T['total'] > 0 ? number_format(($T['paid'] / $T['total']) * 100, 1) . '% of invoiced' : 'Nothing invoiced',
         'tone' => 'good'],
        ['label' => 'Outstanding', 'value' => $T['bal'], 'type' => 'money',
         'note' => wkrPlural($nOwing, 'invoice') . ' with a balance', 'tone' => $T['bal'] > 0 ? 'warn' : 'good'],
        ['label' => 'Overdue', 'value' => $T['overdue'], 'type' => 'money',
         'note' => wkrPlural($nOverdue, 'invoice') . ' past due', 'tone' => $T['overdue'] > 0 ? 'critical' : 'good'],
        ['label' => 'Average invoice', 'value' => $n ? $T['total'] / $n : 0, 'type' => 'money',
         'note' => 'incl. VAT', 'tone' => 'mute'],
    ];

    /* ── Breakdowns ── */
    $typeLabels = ['part' => 'Parts', 'labour' => 'Labour', 'service' => 'Service', 'none' => 'Not itemised'];
    $typeRows = [];
    foreach ($typeLabels as $k => $label) {
        if ($k === 'none' && $types['none'] <= 0) continue;
        $typeRows[] = [$label, $types[$k], wkrShare($types[$k], $T['gross'])];
    }

    $recon = [
        ['Gross, before discounts', $T['gross']],
        ['Less discounts', -$T['disc']],
        ['Net, excluding VAT', $T['net']],
        ['VAT', $T['vat']],
    ];

    $statusRows = [];
    foreach (['paid', 'partial', 'unpaid'] as $k) {
        $s = $status[$k] ?? ['n' => 0, 'total' => 0.0, 'paid' => 0.0, 'bal' => 0.0];
        [$label, $tone] = wkrPayStatus($k);
        $statusRows[] = [['t' => $label, 'tone' => $tone], $s['n'], $s['total'], $s['paid'], $s['bal']];
    }

    $monthRows = [];
    foreach ($months as $mm) {
        $monthRows[] = [$mm['label'], $mm['n'], $mm['net'], $mm['vat'], $mm['total'], $mm['paid'], $mm['bal'],
                        wkrShare($mm['paid'], $mm['total'])];
    }

    $ageLabels = ['current' => 'Not yet due', 'd30' => '1–30 days', 'd60' => '31–60 days',
                  'd90' => '61–90 days', 'over' => 'Over 90 days'];
    $ageTones  = ['current' => 'info', 'd30' => 'warn', 'd60' => 'serious', 'd90' => 'critical', 'over' => 'critical'];
    $ageRows = [];
    foreach ($ageLabels as $k => $label) {
        $ageRows[] = [['t' => $label, 'tone' => $ageTones[$k]], $ages[$k][0], $ages[$k][1], wkrShare($ages[$k][1], $T['bal'])];
    }

    uasort($cust, fn($a, $b) => $b['total'] <=> $a['total']);
    $custRows = [];
    foreach (array_slice($cust, 0, 10, true) as $who => $c) {
        $custRows[] = [$who, $c['n'], $c['total'], $c['paid'], $c['bal']];
    }

    $groups = [
        [
            ['title' => 'Income by type', 'aside' => 'before discounts and VAT', 'span' => 1, 'min' => 345,
             'cols'  => [['label' => 'Type', 'type' => 'text', 'w' => 2],
                         ['label' => 'Amount (KES)', 'type' => 'money', 'w' => 2],
                         ['label' => 'Share', 'type' => 'pct', 'w' => 1.1]],
             'rows'  => $typeRows,
             'total' => ['Gross', $T['gross'], $T['gross'] > 0 ? 1.0 : null]],
            ['title' => 'From gross to invoiced', 'span' => 1, 'min' => 300,
             'cols'  => [['label' => 'Line', 'type' => 'text', 'w' => 2.6],
                         ['label' => 'Amount (KES)', 'type' => 'money', 'w' => 2]],
             'rows'  => $recon,
             'total' => ['Total invoiced', $T['total']]],
            ['title' => 'By payment status', 'span' => 1.45, 'min' => 510,
             'cols'  => [['label' => 'Status', 'type' => 'chip', 'w' => 1.6],
                         ['label' => 'Invoices', 'type' => 'int', 'w' => 1.1],
                         ['label' => 'Invoiced', 'type' => 'money', 'w' => 1.9],
                         ['label' => 'Collected', 'type' => 'money', 'w' => 1.9],
                         ['label' => 'Outstanding', 'type' => 'money', 'w' => 1.9]],
             'rows'  => $statusRows,
             'total' => ['Total', $n, $T['total'], $T['paid'], $T['bal']]],
        ],
        [
            ['title' => 'By month', 'aside' => 'by invoice date',
             'cols'  => [['label' => 'Month', 'type' => 'text', 'w' => 1.6, 'wrap' => false],
                         ['label' => 'Invoices', 'type' => 'int', 'w' => 1.1],
                         ['label' => 'Net (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'VAT (KES)', 'type' => 'money', 'w' => 1.6],
                         ['label' => 'Invoiced (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'Collected (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'Outstanding (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'Collected', 'type' => 'pct', 'w' => 1.1]],
             'rows'  => $monthRows,
             'total' => ['Total', $n, $T['net'], $T['vat'], $T['total'], $T['paid'], $T['bal'],
                         wkrShare($T['paid'], $T['total'])]],
        ],
        [
            ['title' => 'Outstanding by age', 'aside' => 'as of ' . date('j M Y', strtotime($p['today'])), 'span' => 1, 'min' => 445,
             'cols'  => [['label' => 'Overdue by', 'type' => 'chip', 'w' => 2],
                         ['label' => 'Invoices', 'type' => 'int', 'w' => 1],
                         ['label' => 'Amount (KES)', 'type' => 'money', 'w' => 1.7],
                         ['label' => 'Share', 'type' => 'pct', 'w' => 1]],
             'rows'  => $ageRows,
             'total' => ['Total outstanding', $nOwing, $T['bal'], $T['bal'] > 0 ? 1.0 : null]],
            ['title' => 'Largest customers', 'aside' => 'top ' . min(10, count($cust)) . ' by amount invoiced', 'span' => 1.3, 'min' => 530,
             'cols'  => [['label' => 'Customer', 'type' => 'text', 'w' => 2.6],
                         ['label' => 'Invoices', 'type' => 'int', 'w' => 1],
                         ['label' => 'Invoiced', 'type' => 'money', 'w' => 1.7],
                         ['label' => 'Collected', 'type' => 'money', 'w' => 1.7],
                         ['label' => 'Outstanding', 'type' => 'money', 'w' => 1.7]],
             'rows'  => $custRows,
             'empty' => 'No invoices in this period.'],
        ],
    ];

    $register = [
        'title' => 'Register of invoices',
        'aside' => wkrPlural($n, 'invoice'),
        'cols'  => [
            ['label' => 'Invoice',      'type' => 'text',  'w' => 7.5, 'xw' => 15],
            ['label' => 'Date',         'type' => 'date',  'w' => 6.2, 'xw' => 13],
            ['label' => 'Customer',     'type' => 'text',  'w' => 12,  'xw' => 28],
            ['label' => 'Vehicle',      'type' => 'text',  'w' => 11,  'xw' => 26, 'sub' => [4]],
            ['label' => 'Reg. No.',     'type' => 'text',  'w' => 6.4, 'xw' => 12, 'screen' => false],
            ['label' => 'Job card',     'type' => 'text',  'w' => 6.4, 'xw' => 13],
            ['label' => 'Net',          'type' => 'money', 'w' => 7,   'xw' => 15, 'sum' => true, 'screen' => false],
            ['label' => 'VAT',          'type' => 'money', 'w' => 6,   'xw' => 13, 'sum' => true, 'screen' => false],
            ['label' => 'Total',        'type' => 'money', 'w' => 7,   'xw' => 15, 'sum' => true],
            ['label' => 'Paid',         'type' => 'money', 'w' => 7,   'xw' => 15, 'sum' => true],
            ['label' => 'Balance',      'type' => 'money', 'w' => 7,   'xw' => 15, 'sum' => true],
            ['label' => 'Status',       'type' => 'chip',  'w' => 5.6, 'xw' => 11],
            ['label' => 'Due',          'type' => 'date',  'w' => 6.2, 'xw' => 13, 'pdf' => false, 'screen' => false],
            ['label' => 'Days overdue', 'type' => 'int',   'w' => 5.4, 'xw' => 13],
        ],
        'rows'  => $rows,
        'total' => ['Total', null, wkrPlural($n, 'invoice'), '', '', '',
                    $T['net'], $T['vat'], $T['total'], $T['paid'], $T['bal'], '', null, null],
        'hrefs' => $hrefs,
        'href_col' => 0,
        'empty' => 'No invoices were raised in this period.',
    ];

    return $cat + [
        'key'      => 'income',
        'period'   => $p,
        'kpis'     => $kpis,
        'groups'   => $groups,
        'register' => $register,
        'notes'    => [
            'Workshop income is every invoice dated within the period. Cancelled invoices are left out'
            . ((int)$cancelN > 0
                ? ': ' . wkrPlural((int)$cancelN, 'invoice') . ' in this period, worth KES ' . number_format((float)$cancelV, 2) . '.'
                : '; none were cancelled in this period.'),
            'Collected is what had been paid against these invoices when this report was produced, whenever it '
            . 'was received. It is not the cash taken during the period.',
            'Income by type is taken from each invoice\'s lines, before discounts and VAT. An invoice whose lines '
            . 'do not add up to its subtotal is counted as not itemised, so the table always adds up to the gross.',
            'Overdue is the balance on invoices whose due date has passed. An invoice with no due date is treated '
            . 'as due on the day it was raised.',
        ],
    ];
}

/** Build any of the workshop reports (or one of the five Income sections). */
function wkrBuild(PDO $db, string $key, array $p, array $opts = []): array
{
    if ($key === 'vehicles') {
        require_once __DIR__ . '/_vehicle_summary.php';
        return vsRegisterReport($db, $p);
    }
    if ($key !== 'income') return wkrAssessmentReport($db, $key, $p);
    $inc = wkrNormalizeIncomeOpts($opts);
    return match ($inc['sub']) {
        'quotation' => wkrQuotationReport($db, $p, $inc['scope']),
        'invoice'   => wkrInvoiceScopeReport($db, $p, $inc['scope']),
        'internal'  => wkrInternalServiceReport($db, $p),
        'lpo'       => wkrLpoReport($db, $p),
        'expense'   => wkrExpenseReport($db, $p),
        default     => wkrIncomeReport($db, $p) + ['sub' => 'income', 'scope' => ''],
    };
}

/* ── Income section split: Quotation, Invoice, Internal Service, LPO, Income & Expense ── */

/** The six sections under Workshop Income. */
function wkrIncomeSections(): array
{
    return [
        'quotation' => [
            'short'     => 'Quotation',
            'title'     => 'Service Quotations',
            'icon'      => 'fa-file-lines',
            'desc'      => 'Workshop estimates and quotations raised in the period.',
            'has_scope' => false,
        ],
        'invoice' => [
            'short'     => 'Invoice',
            'title'     => 'Workshop Invoices',
            'icon'      => 'fa-file-invoice-dollar',
            'desc'      => 'Workshop invoices raised, collected, and outstanding.',
            'has_scope' => false,
        ],
        'internal' => [
            'short'     => 'Internal Service',
            'title'     => 'Internal Service — Inventory Billing',
            'icon'      => 'fa-warehouse',
            'desc'      => 'Vehicle charges billed on inventory cars (plates, registration, valuation, detailing, etc.).',
            'has_scope' => false,
        ],
        'lpo' => [
            'short'     => 'LPO',
            'title'     => 'Local Purchase Orders',
            'icon'      => 'fa-cart-shopping',
            'desc'      => 'Supplier orders for workshop parts and sublet work.',
            'has_scope' => false,
        ],
        'income' => [
            'short'     => 'Income',
            'title'     => 'Workshop Income',
            'icon'      => 'fa-sack-dollar',
            'desc'      => 'Overall invoiced revenue, collections, balances, and aging.',
            'has_scope' => false,
        ],
        'expense' => [
            'short'     => 'Expense',
            'title'     => 'Workshop Expenses',
            'icon'      => 'fa-receipt',
            'desc'      => 'Recorded operational expenses by category, method, and vendor.',
            'has_scope' => false,
        ],
    ];
}

/** The two legacy billing scopes (kept for optional URL filtering). */
function wkrIncomeScopes(): array
{
    return [
        'cs' => [
            'short' => 'Client Service (CS)',
            'title' => 'Client Service (CS)',
            'desc'  => 'Customer-owned and external service vehicles',
        ],
        'internal' => [
            'short' => 'Internal Service',
            'title' => 'Internal Service',
            'desc'  => 'Vehicles billed from inventory',
        ],
    ];
}

/** Normalise the chosen Income sub-section and optional legacy scope. */
function wkrNormalizeIncomeOpts(array $q): array
{
    $secs  = wkrIncomeSections();
    $sub   = (string)($q['sub'] ?? 'income');
    if (!isset($secs[$sub])) $sub = 'income';
    $scope = '';
    if (!empty($secs[$sub]['has_scope'])) {
        $raw   = (string)($q['scope'] ?? 'all');
        $scope = isset(wkrIncomeScopes()[$raw]) ? $raw : 'all';
    } elseif (in_array($sub, ['quotation', 'invoice'], true)) {
        $raw   = (string)($q['scope'] ?? '');
        $scope = isset(wkrIncomeScopes()[$raw]) ? $raw : 'all';
    }
    return ['sub' => $sub, 'scope' => $scope];
}

/** Whether a table or column exists, without throwing. */
function wkrDbHas(PDO $db, string $table, ?string $column = null): bool
{
    try {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            if ($column === null) {
                return (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name=" . $db->quote($table))->fetchColumn();
            }
            foreach ($db->query("PRAGMA table_info(`{$table}`)")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                if (($c['name'] ?? '') === $column) return true;
            }
            return false;
        }
        if ($column === null) return (bool)$db->query("SHOW TABLES LIKE " . $db->quote($table))->fetchColumn();
        return (bool)$db->query("SHOW COLUMNS FROM `{$table}` LIKE " . $db->quote($column))->fetchColumn();
    } catch (\Throwable $e) {
        return false;
    }
}

/** SQL condition matching vehicles billed from Mascardi inventory (Internal Service). */
function wkrInternalCondSql(string $docAlias, string $carAlias = 'c', string $clientAlias = 'cl'): string
{
    return "(COALESCE({$carAlias}.car_type, '') IN ('inventory', 'trade_in')"
         . " OR LOWER(COALESCE({$docAlias}.customer_name, '')) LIKE '%mascardi%'"
         . " OR LOWER(COALESCE({$clientAlias}.name, '')) LIKE '%mascardi%')";
}

/** SQL predicate for optional 'internal' or 'cs' scope ('all'/empty matches all rows). */
function wkrScopeSql(string $scope, string $docAlias, string $carAlias = 'c', string $clientAlias = 'cl'): string
{
    if ($scope === '' || $scope === 'all') return '1=1';
    $internal = wkrInternalCondSql($docAlias, $carAlias, $clientAlias);
    return $scope === 'internal' ? $internal : "(NOT {$internal})";
}

/** Empty monthly buckets spanning a period. */
function wkrMonthBuckets(array $p, array $template): array
{
    $months = [];
    for ($m = new DateTimeImmutable(substr($p['from'], 0, 7) . '-01');
         $m->format('Y-m') <= substr($p['to'], 0, 7);
         $m = $m->modify('+1 month')) {
        $months[$m->format('Y-m')] = ['label' => $m->format('M Y')] + $template;
    }
    return $months;
}

function wkrQuoteStatus(string $s): array
{
    return [
        'converted' => ['Converted', 'good'],
        'approved'  => ['Approved',  'info'],
        'sent'      => ['Sent',      'warn'],
        'draft'     => ['Draft',     'mute'],
        'rejected'  => ['Rejected',  'critical'],
        'cancelled' => ['Cancelled', 'critical'],
        'expired'   => ['Expired',   'mute'],
    ][$s] ?? [ucfirst($s), 'mute'];
}

function wkrLpoStatus(string $s): array
{
    return [
        'received'     => ['Received',      'good'],
        'partial'      => ['Part-received', 'warn'],
        'acknowledged' => ['Acknowledged',  'info'],
        'sent'         => ['Sent',          'accent'],
        'draft'        => ['Draft',         'mute'],
        'cancelled'    => ['Cancelled',     'critical'],
    ][$s] ?? [ucfirst($s), 'mute'];
}

/** Service Quotations report (all quotations by default, or filtered by CS/Internal if requested). */
function wkrQuotationReport(PDO $db, array $p, string $scope = 'all'): array
{
    $sec       = wkrIncomeSections()['quotation'];
    $isFiltered = isset(wkrIncomeScopes()[$scope]);
    $scopeInfo = $isFiltered ? wkrIncomeScopes()[$scope] : null;
    $scopeCond = wkrScopeSql($scope, 'q');
    $args      = [$p['from'], $p['to']];

    $st = $db->prepare("
        SELECT q.id, q.quotation_number, q.date, q.valid_until, q.status,
               q.subtotal, q.discount, q.tax_amount, q.total,
               COALESCE(NULLIF(q.customer_name, ''), NULLIF(cl.name, ''),
                        CASE WHEN " . wkrInternalCondSql('q') . " THEN 'Mascardi Inventory' ELSE 'Customer not recorded' END) AS customer,
               c.make, c.model, c.year, c.registration_number,
               j.job_number
        FROM quotations q
        LEFT JOIN cars c          ON c.id  = q.car_id
        LEFT JOIN clients cl      ON cl.id = q.client_id
        LEFT JOIN workshop_jobs j ON j.id  = q.job_id
        WHERE q.date BETWEEN ? AND ? AND {$scopeCond}
        ORDER BY q.date, q.quotation_number
    ");
    $st->execute($args);
    $list = $st->fetchAll(PDO::FETCH_ASSOC);

    $st = $db->prepare("
        SELECT qi.quotation_id, qi.item_type, SUM(qi.total) AS amt
        FROM quotation_items qi
        JOIN quotations q     ON q.id  = qi.quotation_id
        LEFT JOIN cars c      ON c.id  = q.car_id
        LEFT JOIN clients cl  ON cl.id = q.client_id
        WHERE q.date BETWEEN ? AND ? AND {$scopeCond}
        GROUP BY qi.quotation_id, qi.item_type
    ");
    $st->execute($args);
    $items = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $it) {
        $items[(int)$it['quotation_id']][(string)$it['item_type']] = (float)$it['amt'];
    }

    $T      = ['gross' => 0.0, 'disc' => 0.0, 'net' => 0.0, 'vat' => 0.0, 'total' => 0.0, 'approved' => 0.0, 'pending' => 0.0];
    $types  = ['part' => 0.0, 'labour' => 0.0, 'service' => 0.0, 'none' => 0.0];
    $status = [];
    $months = wkrMonthBuckets($p, ['n' => 0, 'net' => 0.0, 'vat' => 0.0, 'total' => 0.0, 'conv' => 0]);
    $cust   = [];
    $nApp   = 0;
    $nPend  = 0;

    $rows  = [];
    $hrefs = [];
    foreach ($list as $i => $r) {
        $sub  = (float)$r['subtotal'];
        $disc = (float)$r['discount'];
        $net  = $sub - $disc;
        $vat  = (float)$r['tax_amount'];
        $tot  = (float)$r['total'];
        $sk   = (string)$r['status'];

        $T['gross'] += $sub; $T['disc'] += $disc; $T['net'] += $net; $T['vat'] += $vat; $T['total'] += $tot;
        if (in_array($sk, ['approved', 'converted'], true)) { $T['approved'] += $tot; $nApp++; }
        if (in_array($sk, ['draft', 'sent'], true))         { $T['pending']  += $tot; $nPend++; }

        $lines = $items[(int)$r['id']] ?? [];
        if ($lines && abs(array_sum($lines) - $sub) < 0.01) {
            foreach ($lines as $t => $amt) {
                $types[isset($types[$t]) && $t !== 'none' ? $t : 'service'] += $amt;
            }
        } else {
            $types['none'] += $sub;
        }

        $status[$sk] ??= ['n' => 0, 'total' => 0.0];
        $status[$sk]['n']++;
        $status[$sk]['total'] += $tot;

        $mk = substr((string)$r['date'], 0, 7);
        if (isset($months[$mk])) {
            $months[$mk]['n']++;
            $months[$mk]['net']   += $net;
            $months[$mk]['vat']   += $vat;
            $months[$mk]['total'] += $tot;
            if ($sk === 'converted') $months[$mk]['conv']++;
        }

        $who = (string)$r['customer'];
        $cust[$who] ??= ['n' => 0, 'total' => 0.0, 'approved' => 0.0];
        $cust[$who]['n']++;
        $cust[$who]['total'] += $tot;
        if (in_array($sk, ['approved', 'converted'], true)) $cust[$who]['approved'] += $tot;

        [$sLabel, $sTone] = wkrQuoteStatus($sk);
        $rows[] = [
            (string)$r['quotation_number'],
            $r['date'],
            $who,
            trim(($r['year'] ? $r['year'] . ' ' : '') . $r['make'] . ' ' . $r['model']),
            (string)($r['registration_number'] ?? ''),
            (string)($r['job_number'] ?? ''),
            $net, $vat, $tot,
            ['t' => $sLabel, 'tone' => $sTone],
            $r['valid_until'] ?: null,
        ];
        $hrefs[$i] = BASE_URL . '/modules/quotations/view.php?id=' . (int)$r['id'];
    }
    $n = count($list);

    $kpis = [
        ['label' => 'Quoted (incl. VAT)', 'value' => $T['total'], 'type' => 'money',
         'note' => wkrPlural($n, 'quotation'), 'tone' => 'accent'],
        ['label' => 'Net of VAT', 'value' => $T['net'], 'type' => 'money',
         'note' => 'VAT KES ' . number_format($T['vat']), 'tone' => 'info'],
        ['label' => 'Approved / Converted', 'value' => $T['approved'], 'type' => 'money',
         'note' => wkrPlural($nApp, 'quotation'), 'tone' => 'good'],
        ['label' => 'Awaiting decision', 'value' => $T['pending'], 'type' => 'money',
         'note' => wkrPlural($nPend, 'quotation') . ' draft or sent', 'tone' => $nPend > 0 ? 'warn' : 'good'],
        ['label' => 'Average quotation', 'value' => $n ? $T['total'] / $n : 0, 'type' => 'money',
         'note' => 'incl. VAT', 'tone' => 'mute'],
    ];

    $typeLabels = ['part' => 'Parts', 'labour' => 'Labour', 'service' => 'Service', 'none' => 'Not itemised'];
    $typeRows   = [];
    foreach ($typeLabels as $k => $label) {
        if ($k === 'none' && $types['none'] <= 0) continue;
        $typeRows[] = [$label, $types[$k], wkrShare($types[$k], $T['gross'])];
    }

    $statusRows = [];
    foreach (['converted', 'approved', 'sent', 'draft', 'rejected'] as $k) {
        $s = $status[$k] ?? ['n' => 0, 'total' => 0.0];
        [$label, $tone] = wkrQuoteStatus($k);
        $statusRows[] = [['t' => $label, 'tone' => $tone], $s['n'], $s['total'], wkrShare($s['total'], $T['total'])];
    }

    $monthRows = [];
    foreach ($months as $mm) {
        $monthRows[] = [$mm['label'], $mm['n'], $mm['conv'], $mm['net'], $mm['vat'], $mm['total']];
    }

    uasort($cust, fn($a, $b) => $b['total'] <=> $a['total']);
    $custRows = [];
    foreach (array_slice($cust, 0, 10, true) as $who => $c) {
        $custRows[] = [$who, $c['n'], $c['total'], $c['approved']];
    }

    $whoCol = $scope === 'internal' ? 'Vehicle / Account' : 'Customer';
    $scopeTitleSuffix = $scopeInfo ? ' — ' . $scopeInfo['short'] : '';
    $scopeRegPrefix   = $scopeInfo ? strtolower($scopeInfo['short']) . ' ' : '';
    $groups = [
        [
            ['title' => 'Quoted by type', 'aside' => 'before discounts and VAT', 'span' => 1, 'min' => 340,
             'cols'  => [['label' => 'Type', 'type' => 'text', 'w' => 2],
                         ['label' => 'Amount (KES)', 'type' => 'money', 'w' => 2],
                         ['label' => 'Share', 'type' => 'pct', 'w' => 1.1]],
             'rows'  => $typeRows,
             'total' => ['Gross', $T['gross'], $T['gross'] > 0 ? 1.0 : null]],
            ['title' => 'By status', 'span' => 1.35, 'min' => 440,
             'cols'  => [['label' => 'Status', 'type' => 'chip', 'w' => 1.6],
                         ['label' => 'Quotations', 'type' => 'int', 'w' => 1.1],
                         ['label' => 'Value (KES)', 'type' => 'money', 'w' => 1.9],
                         ['label' => 'Share', 'type' => 'pct', 'w' => 1.1]],
             'rows'  => $statusRows,
             'total' => ['Total', $n, $T['total'], $T['total'] > 0 ? 1.0 : null]],
        ],
        [
            ['title' => 'By month', 'aside' => 'by quotation date', 'span' => 1.3, 'min' => 480,
             'cols'  => [['label' => 'Month', 'type' => 'text', 'w' => 1.6, 'wrap' => false],
                         ['label' => 'Quotations', 'type' => 'int', 'w' => 1.1],
                         ['label' => 'Converted', 'type' => 'int', 'w' => 1.1],
                         ['label' => 'Net (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'VAT (KES)', 'type' => 'money', 'w' => 1.6],
                         ['label' => 'Quoted (KES)', 'type' => 'money', 'w' => 1.8]],
             'rows'  => $monthRows,
             'total' => ['Total', $n, (int)($status['converted']['n'] ?? 0), $T['net'], $T['vat'], $T['total']]],
            ['title' => $scope === 'internal' ? 'Accounts / Units quoted' : 'Largest customers quoted',
             'aside' => 'top ' . min(10, count($cust)), 'span' => 1, 'min' => 400,
             'cols'  => [['label' => $whoCol, 'type' => 'text', 'w' => 2.5],
                         ['label' => 'Quotes', 'type' => 'int', 'w' => 1],
                         ['label' => 'Quoted (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'Approved (KES)', 'type' => 'money', 'w' => 1.8]],
             'rows'  => $custRows,
             'empty' => 'No quotations in this period.'],
        ],
    ];

    $register = [
        'title' => 'Register of ' . $scopeRegPrefix . 'quotations',
        'aside' => wkrPlural($n, 'quotation'),
        'cols'  => [
            ['label' => 'Quotation',  'type' => 'text',  'w' => 8,   'xw' => 16],
            ['label' => 'Date',       'type' => 'date',  'w' => 6.4, 'xw' => 13],
            ['label' => $whoCol,      'type' => 'text',  'w' => 13,  'xw' => 28],
            ['label' => 'Vehicle',    'type' => 'text',  'w' => 12,  'xw' => 26, 'sub' => [4]],
            ['label' => 'Reg. No.',   'type' => 'text',  'w' => 6.5, 'xw' => 13, 'screen' => false],
            ['label' => 'Job card',   'type' => 'text',  'w' => 6.5, 'xw' => 13],
            ['label' => 'Net',        'type' => 'money', 'w' => 7.5, 'xw' => 15, 'sum' => true, 'screen' => false],
            ['label' => 'VAT',        'type' => 'money', 'w' => 6.5, 'xw' => 13, 'sum' => true, 'screen' => false],
            ['label' => 'Total',      'type' => 'money', 'w' => 8,   'xw' => 16, 'sum' => true],
            ['label' => 'Status',     'type' => 'chip',  'w' => 6.2, 'xw' => 13],
            ['label' => 'Valid until','type' => 'date',  'w' => 6.4, 'xw' => 13, 'screen' => false],
        ],
        'rows'  => $rows,
        'total' => ['Total', null, wkrPlural($n, 'quotation'), '', '', '', $T['net'], $T['vat'], $T['total'], '', null],
        'hrefs' => $hrefs,
        'href_col' => 0,
        'empty' => 'No ' . $scopeRegPrefix . 'quotations were raised in this period.',
    ];

    return [
        'key'       => 'income',
        'sub'       => 'quotation',
        'scope'     => $isFiltered ? $scope : '',
        'short'     => $sec['short'],
        'title'     => $sec['title'] . $scopeTitleSuffix,
        'doc_title' => 'Workshop Quotations' . $scopeTitleSuffix,
        'icon'      => $sec['icon'],
        'blurb'     => $scope === 'internal'
            ? 'Quotations raised for vehicles billed from Mascardi inventory during the period.'
            : ($scope === 'cs'
                ? 'Quotations raised for external client service (CS) vehicles during the period.'
                : 'Service quotations raised across the workshop during the period.'),
        'period'    => $p,
        'kpis'      => $kpis,
        'groups'    => $groups,
        'register'  => $register,
        'notes'     => [
            $scope === 'internal'
                ? 'Internal Service includes quotations linked to inventory vehicles (cars in stock) or billed to Mascardi.'
                : ($scope === 'cs'
                    ? 'Client Service (CS) includes quotations for customer-owned and external service vehicles.'
                    : 'Includes all service quotations dated within the period; vehicle charges billed on inventory cars are reported under Internal Service.'),
            'Each quotation is counted once on its quotation date.',
            'Approved / Converted counts quotations accepted by the customer or converted into an invoice.',
        ],
    ];
}

/** Workshop Invoices report (all invoices by default, or filtered by CS/Internal if requested). */
function wkrInvoiceScopeReport(PDO $db, array $p, string $scope = 'all'): array
{
    $sec        = wkrIncomeSections()['invoice'];
    $isFiltered = isset(wkrIncomeScopes()[$scope]);
    $scopeInfo  = $isFiltered ? wkrIncomeScopes()[$scope] : null;
    $scopeCond  = wkrScopeSql($scope, 'i');
    $args       = [$p['from'], $p['to']];

    $st = $db->prepare("
        SELECT i.id, i.invoice_number, i.date, i.due_date, i.status,
               i.subtotal, i.discount, i.tax_amount, i.total, i.amount_paid,
               COALESCE(NULLIF(i.customer_name, ''), NULLIF(cl.name, ''),
                        CASE WHEN " . wkrInternalCondSql('i') . " THEN 'Mascardi Inventory' ELSE 'Customer not recorded' END) AS customer,
               c.make, c.model, c.year, c.registration_number,
               j.job_number
        FROM invoices i
        LEFT JOIN cars c          ON c.id  = i.car_id
        LEFT JOIN clients cl      ON cl.id = i.client_id
        LEFT JOIN workshop_jobs j ON j.id  = i.job_id
        WHERE i.date BETWEEN ? AND ? AND i.status <> 'cancelled' AND {$scopeCond}
        ORDER BY i.date, i.invoice_number
    ");
    $st->execute($args);
    $list = $st->fetchAll(PDO::FETCH_ASSOC);

    $st = $db->prepare("
        SELECT ii.invoice_id, ii.item_type, SUM(ii.total) AS amt
        FROM invoice_items ii
        JOIN invoices i       ON i.id  = ii.invoice_id
        LEFT JOIN cars c      ON c.id  = i.car_id
        LEFT JOIN clients cl  ON cl.id = i.client_id
        WHERE i.date BETWEEN ? AND ? AND i.status <> 'cancelled' AND {$scopeCond}
        GROUP BY ii.invoice_id, ii.item_type
    ");
    $st->execute($args);
    $items = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $it) {
        $items[(int)$it['invoice_id']][(string)$it['item_type']] = (float)$it['amt'];
    }

    $st = $db->prepare("
        SELECT COUNT(*), COALESCE(SUM(i.total), 0)
        FROM invoices i
        LEFT JOIN cars c     ON c.id  = i.car_id
        LEFT JOIN clients cl ON cl.id = i.client_id
        WHERE i.date BETWEEN ? AND ? AND i.status = 'cancelled' AND {$scopeCond}
    ");
    $st->execute($args);
    [$cancelN, $cancelV] = $st->fetch(PDO::FETCH_NUM);

    $today  = new DateTimeImmutable($p['today']);
    $T      = ['gross' => 0.0, 'disc' => 0.0, 'net' => 0.0, 'vat' => 0.0, 'total' => 0.0, 'paid' => 0.0, 'bal' => 0.0, 'overdue' => 0.0];
    $types  = ['part' => 0.0, 'labour' => 0.0, 'service' => 0.0, 'none' => 0.0];
    $status = [];
    $months = wkrMonthBuckets($p, ['n' => 0, 'net' => 0.0, 'vat' => 0.0, 'total' => 0.0, 'paid' => 0.0, 'bal' => 0.0]);
    $cust   = [];
    $nOwing = 0;
    $nOver  = 0;

    $rows  = [];
    $hrefs = [];
    foreach ($list as $i => $r) {
        $sub  = (float)$r['subtotal'];
        $disc = (float)$r['discount'];
        $net  = $sub - $disc;
        $vat  = (float)$r['tax_amount'];
        $tot  = (float)$r['total'];
        $paid = (float)$r['amount_paid'];
        $bal  = max(0.0, round($tot - $paid, 2));
        $due  = wkrDate(substr((string)($r['due_date'] ?: $r['date']), 0, 10)) ?? $today;
        $late = ($bal > 0 && $today > $due) ? (int)$due->diff($today)->days : 0;

        $T['gross'] += $sub; $T['disc'] += $disc; $T['net'] += $net; $T['vat'] += $vat;
        $T['total'] += $tot; $T['paid'] += $paid; $T['bal'] += $bal;
        if ($bal > 0) $nOwing++;
        if ($late > 0) { $T['overdue'] += $bal; $nOver++; }

        $lines = $items[(int)$r['id']] ?? [];
        if ($lines && abs(array_sum($lines) - $sub) < 0.01) {
            foreach ($lines as $t => $amt) {
                $types[isset($types[$t]) && $t !== 'none' ? $t : 'service'] += $amt;
            }
        } else {
            $types['none'] += $sub;
        }

        $sk = (string)$r['status'];
        $status[$sk] ??= ['n' => 0, 'total' => 0.0, 'paid' => 0.0, 'bal' => 0.0];
        $status[$sk]['n']++;
        $status[$sk]['total'] += $tot; $status[$sk]['paid'] += $paid; $status[$sk]['bal'] += $bal;

        $mk = substr((string)$r['date'], 0, 7);
        if (isset($months[$mk])) {
            $months[$mk]['n']++;
            $months[$mk]['net'] += $net; $months[$mk]['vat'] += $vat; $months[$mk]['total'] += $tot;
            $months[$mk]['paid'] += $paid; $months[$mk]['bal'] += $bal;
        }

        $who = (string)$r['customer'];
        $cust[$who] ??= ['n' => 0, 'total' => 0.0, 'paid' => 0.0, 'bal' => 0.0];
        $cust[$who]['n']++;
        $cust[$who]['total'] += $tot; $cust[$who]['paid'] += $paid; $cust[$who]['bal'] += $bal;

        [$sLabel, $sTone] = wkrPayStatus($sk);
        $rows[] = [
            (string)$r['invoice_number'],
            $r['date'],
            $who,
            trim(($r['year'] ? $r['year'] . ' ' : '') . $r['make'] . ' ' . $r['model']),
            (string)($r['registration_number'] ?? ''),
            (string)($r['job_number'] ?? ''),
            $net, $vat, $tot, $paid, $bal,
            ['t' => $sLabel, 'tone' => $sTone],
            $due->format('Y-m-d'),
            $late > 0 ? $late : null,
        ];
        $hrefs[$i] = BASE_URL . '/modules/invoices/view.php?id=' . (int)$r['id'];
    }
    $n = count($list);

    $kpis = [
        ['label' => 'Invoiced (incl. VAT)', 'value' => $T['total'], 'type' => 'money',
         'note' => wkrPlural($n, 'invoice'), 'tone' => 'accent'],
        ['label' => 'Net of VAT', 'value' => $T['net'], 'type' => 'money',
         'note' => 'VAT KES ' . number_format($T['vat']), 'tone' => 'info'],
        ['label' => 'Collected', 'value' => $T['paid'], 'type' => 'money',
         'note' => $T['total'] > 0 ? number_format(($T['paid'] / $T['total']) * 100, 1) . '% of invoiced' : 'Nothing invoiced',
         'tone' => 'good'],
        ['label' => 'Outstanding', 'value' => $T['bal'], 'type' => 'money',
         'note' => wkrPlural($nOwing, 'invoice') . ' with a balance', 'tone' => $T['bal'] > 0 ? 'warn' : 'good'],
        ['label' => 'Overdue', 'value' => $T['overdue'], 'type' => 'money',
         'note' => wkrPlural($nOver, 'invoice') . ' past due', 'tone' => $T['overdue'] > 0 ? 'critical' : 'good'],
        ['label' => 'Average invoice', 'value' => $n ? $T['total'] / $n : 0, 'type' => 'money',
         'note' => 'incl. VAT', 'tone' => 'mute'],
    ];

    $typeLabels = ['part' => 'Parts', 'labour' => 'Labour', 'service' => 'Service', 'none' => 'Not itemised'];
    $typeRows   = [];
    foreach ($typeLabels as $k => $label) {
        if ($k === 'none' && $types['none'] <= 0) continue;
        $typeRows[] = [$label, $types[$k], wkrShare($types[$k], $T['gross'])];
    }

    $statusRows = [];
    foreach (['paid', 'partial', 'unpaid'] as $k) {
        $s = $status[$k] ?? ['n' => 0, 'total' => 0.0, 'paid' => 0.0, 'bal' => 0.0];
        [$label, $tone] = wkrPayStatus($k);
        $statusRows[] = [['t' => $label, 'tone' => $tone], $s['n'], $s['total'], $s['paid'], $s['bal']];
    }

    $monthRows = [];
    foreach ($months as $mm) {
        $monthRows[] = [$mm['label'], $mm['n'], $mm['net'], $mm['vat'], $mm['total'], $mm['paid'], $mm['bal'],
                        wkrShare($mm['paid'], $mm['total'])];
    }

    uasort($cust, fn($a, $b) => $b['total'] <=> $a['total']);
    $custRows = [];
    foreach (array_slice($cust, 0, 10, true) as $who => $c) {
        $custRows[] = [$who, $c['n'], $c['total'], $c['paid'], $c['bal']];
    }

    $whoCol = $scope === 'internal' ? 'Account / Billed to' : 'Customer';
    $scopeTitleSuffix = $scopeInfo ? ' — ' . $scopeInfo['short'] : '';
    $scopeRegPrefix   = $scopeInfo ? strtolower($scopeInfo['short']) . ' ' : '';
    $groups = [
        [
            ['title' => 'By type', 'aside' => 'before discounts and VAT', 'span' => 1, 'min' => 340,
             'cols'  => [['label' => 'Type', 'type' => 'text', 'w' => 2],
                         ['label' => 'Amount (KES)', 'type' => 'money', 'w' => 2],
                         ['label' => 'Share', 'type' => 'pct', 'w' => 1.1]],
             'rows'  => $typeRows,
             'total' => ['Gross', $T['gross'], $T['gross'] > 0 ? 1.0 : null]],
            ['title' => 'By payment status', 'span' => 1.45, 'min' => 500,
             'cols'  => [['label' => 'Status', 'type' => 'chip', 'w' => 1.6],
                         ['label' => 'Invoices', 'type' => 'int', 'w' => 1.1],
                         ['label' => 'Invoiced', 'type' => 'money', 'w' => 1.9],
                         ['label' => 'Collected', 'type' => 'money', 'w' => 1.9],
                         ['label' => 'Outstanding', 'type' => 'money', 'w' => 1.9]],
             'rows'  => $statusRows,
             'total' => ['Total', $n, $T['total'], $T['paid'], $T['bal']]],
        ],
        [
            ['title' => 'By month', 'aside' => 'by invoice date', 'span' => 1.4, 'min' => 540,
             'cols'  => [['label' => 'Month', 'type' => 'text', 'w' => 1.6, 'wrap' => false],
                         ['label' => 'Invoices', 'type' => 'int', 'w' => 1.1],
                         ['label' => 'Net (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'VAT (KES)', 'type' => 'money', 'w' => 1.6],
                         ['label' => 'Invoiced (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'Collected (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'Outstanding (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'Collected', 'type' => 'pct', 'w' => 1.1]],
             'rows'  => $monthRows,
             'total' => ['Total', $n, $T['net'], $T['vat'], $T['total'], $T['paid'], $T['bal'],
                         wkrShare($T['paid'], $T['total'])]],
            ['title' => $scope === 'internal' ? 'Internal billing summary' : 'Largest customers',
             'aside' => 'top ' . min(10, count($cust)), 'span' => 1, 'min' => 420,
             'cols'  => [['label' => $whoCol, 'type' => 'text', 'w' => 2.5],
                         ['label' => 'Invoices', 'type' => 'int', 'w' => 1],
                         ['label' => 'Invoiced', 'type' => 'money', 'w' => 1.7],
                         ['label' => 'Collected', 'type' => 'money', 'w' => 1.7],
                         ['label' => 'Outstanding', 'type' => 'money', 'w' => 1.7]],
             'rows'  => $custRows,
             'empty' => 'No invoices in this period.'],
        ],
    ];

    $register = [
        'title' => 'Register of ' . $scopeRegPrefix . 'invoices',
        'aside' => wkrPlural($n, 'invoice'),
        'cols'  => [
            ['label' => 'Invoice',      'type' => 'text',  'w' => 7.5, 'xw' => 15],
            ['label' => 'Date',         'type' => 'date',  'w' => 6.2, 'xw' => 13],
            ['label' => $whoCol,        'type' => 'text',  'w' => 12,  'xw' => 28],
            ['label' => 'Vehicle',      'type' => 'text',  'w' => 11,  'xw' => 26, 'sub' => [4]],
            ['label' => 'Reg. No.',     'type' => 'text',  'w' => 6.4, 'xw' => 12, 'screen' => false],
            ['label' => 'Job card',     'type' => 'text',  'w' => 6.4, 'xw' => 13],
            ['label' => 'Net',          'type' => 'money', 'w' => 7,   'xw' => 15, 'sum' => true, 'screen' => false],
            ['label' => 'VAT',          'type' => 'money', 'w' => 6,   'xw' => 13, 'sum' => true, 'screen' => false],
            ['label' => 'Total',        'type' => 'money', 'w' => 7,   'xw' => 15, 'sum' => true],
            ['label' => 'Paid',         'type' => 'money', 'w' => 7,   'xw' => 15, 'sum' => true],
            ['label' => 'Balance',      'type' => 'money', 'w' => 7,   'xw' => 15, 'sum' => true],
            ['label' => 'Status',       'type' => 'chip',  'w' => 5.6, 'xw' => 11],
            ['label' => 'Due',          'type' => 'date',  'w' => 6.2, 'xw' => 13, 'pdf' => false, 'screen' => false],
            ['label' => 'Days overdue', 'type' => 'int',   'w' => 5.4, 'xw' => 13],
        ],
        'rows'  => $rows,
        'total' => ['Total', null, wkrPlural($n, 'invoice'), '', '', '',
                    $T['net'], $T['vat'], $T['total'], $T['paid'], $T['bal'], '', null, null],
        'hrefs' => $hrefs,
        'href_col' => 0,
        'empty' => 'No ' . $scopeRegPrefix . 'invoices were raised in this period.',
    ];

    return [
        'key'       => 'income',
        'sub'       => 'invoice',
        'scope'     => $isFiltered ? $scope : '',
        'short'     => $sec['short'],
        'title'     => $sec['title'] . $scopeTitleSuffix,
        'doc_title' => 'Workshop Invoices' . $scopeTitleSuffix,
        'icon'      => $sec['icon'],
        'blurb'     => $scope === 'internal'
            ? 'Workshop invoices for vehicles billed from Mascardi inventory during the period.'
            : ($scope === 'cs'
                ? 'Workshop invoices billed to Client Service (CS) customers during the period.'
                : 'Workshop invoices raised in the period, with collections and balances.'),
        'period'    => $p,
        'kpis'      => $kpis,
        'groups'    => $groups,
        'register'  => $register,
        'notes'     => [
            $scope === 'internal'
                ? 'Internal Service covers invoices for inventory vehicles (cars in stock) or billed internally to Mascardi.'
                : ($scope === 'cs'
                    ? 'Client Service (CS) covers invoices for customer-owned and external service vehicles.'
                    : 'Includes all active invoices dated within the period; vehicle charges billed on inventory cars are reported under Internal Service.'),
            'Cancelled invoices are left out' . ((int)$cancelN > 0
                ? ': ' . wkrPlural((int)$cancelN, 'invoice') . ' worth KES ' . number_format((float)$cancelV, 2) . '.'
                : '; none were cancelled in this period.'),
        ],
    ];
}

/** Internal Service report: Vehicle Charges (car_charges) recorded on inventory vehicles & collections. */
function wkrInternalServiceReport(PDO $db, array $p): array
{
    $sec = wkrIncomeSections()['internal'];
    $hasCharges = wkrDbHas($db, 'car_charges');
    $hasUsers   = wkrDbHas($db, 'users');
    $hasLeads   = wkrDbHas($db, 'crm_leads');
    $hasPay     = wkrDbHas($db, 'crm_lead_charge_payments');

    $list = [];
    if ($hasCharges) {
        $recSel  = $hasUsers ? 'u.name AS recorded_by_name' : "'' AS recorded_by_name";
        $recJoin = $hasUsers ? 'LEFT JOIN users u ON u.id = cc.created_by' : '';
        $st = $db->prepare("
            SELECT cc.id, cc.car_id, cc.item, cc.amount, cc.notes,
                   DATE(COALESCE(cc.created_at, c.created_at)) AS charge_date,
                   {$recSel},
                   c.make, c.model, c.year, c.registration_number, c.chassis_number,
                   c.car_type, c.status AS car_status, c.owner_name,
                   cl.name AS car_client_name
            FROM car_charges cc
            JOIN cars c ON c.id = cc.car_id
            LEFT JOIN clients cl ON cl.id = c.client_id
            {$recJoin}
            WHERE DATE(COALESCE(cc.created_at, c.created_at)) BETWEEN ? AND ?
            ORDER BY DATE(COALESCE(cc.created_at, c.created_at)), cc.car_id, cc.id
        ");
        $st->execute([$p['from'], $p['to']]);
        $list = $st->fetchAll(PDO::FETCH_ASSOC);
    }

    $carIds = array_values(array_unique(array_map(fn($r) => (int)$r['car_id'], $list)));
    $leadByCar = [];
    $paidByCar = [];
    if ($carIds && $hasLeads) {
        $in = implode(',', array_fill(0, count($carIds), '?'));
        try {
            $ls = $db->prepare("SELECT id, pinned_car_id, name, phone, status FROM crm_leads WHERE pinned_car_id IN ($in) ORDER BY id DESC");
            $ls->execute($carIds);
            foreach ($ls->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                $cid = (int)$lr['pinned_car_id'];
                if (!isset($leadByCar[$cid])) {
                    $leadByCar[$cid] = trim((string)($lr['name'] ?? ''));
                }
            }
        } catch (\Throwable $e) {}
        if ($hasPay) {
            try {
                $ps = $db->prepare("
                    SELECT l.pinned_car_id AS car_id, COALESCE(SUM(p.amount), 0) AS paid
                    FROM crm_lead_charge_payments p
                    JOIN crm_leads l ON l.id = p.lead_id
                    WHERE l.pinned_car_id IN ($in) AND p.voided_at IS NULL
                    GROUP BY l.pinned_car_id
                ");
                $ps->execute($carIds);
                foreach ($ps->fetchAll(PDO::FETCH_ASSOC) as $pr) {
                    $paidByCar[(int)$pr['car_id']] = (float)$pr['paid'];
                }
            } catch (\Throwable $e) {}
        }
    }

    $vehTypeMeta = static function (string $ct, string $cs): array {
        if ($ct === 'inventory')      return ['Inventory Stock',     'info'];
        if ($ct === 'trade_in')       return ['Trade-In Stock',      'warn'];
        if ($ct === 'sale_on_behalf') return ['Sale on Behalf',      'accent'];
        if ($cs === 'delivered')      return ['Delivered (Ex-Stock)','good'];
        return ['Stock / Vehicle', 'mute'];
    };

    $tot      = 0.0;
    $byItem   = [];
    $byType   = [];
    $byCar    = [];
    $months   = wkrMonthBuckets($p, ['cars' => [], 'n' => 0, 'total' => 0.0]);
    $rows     = [];
    $hrefs    = [];

    foreach ($list as $i => $r) {
        $cid  = (int)$r['car_id'];
        $amt  = (float)$r['amount'];
        $item = trim((string)$r['item']) ?: 'Charge';
        $dt   = (string)($r['charge_date'] ?: $p['from']);
        $veh  = trim(($r['year'] ? $r['year'] . ' ' : '') . $r['make'] . ' ' . $r['model']);
        $reg  = strtoupper(trim((string)($r['registration_number'] ?? '')));
        $chas = trim((string)($r['chassis_number'] ?? ''));
        $who  = ($leadByCar[$cid] ?? '') ?: trim((string)($r['car_client_name'] ?? '')) ?: trim((string)($r['owner_name'] ?? '')) ?: 'Mascardi Inventory';
        [$tLabel, $tTone] = $vehTypeMeta((string)($r['car_type'] ?? ''), (string)($r['car_status'] ?? ''));

        $tot += $amt;

        $byItem[$item] ??= ['n' => 0, 'cars' => [], 'total' => 0.0];
        $byItem[$item]['n']++;
        $byItem[$item]['cars'][$cid] = true;
        $byItem[$item]['total'] += $amt;

        $byType[$tLabel] ??= ['tone' => $tTone, 'cars' => [], 'n' => 0, 'total' => 0.0];
        $byType[$tLabel]['cars'][$cid] = true;
        $byType[$tLabel]['n']++;
        $byType[$tLabel]['total'] += $amt;

        $byCar[$cid] ??= [
            'veh' => $veh . ($reg !== '' ? ' (' . $reg . ')' : ($chas !== '' ? ' (' . $chas . ')' : '')),
            'who' => $who,
            'n'   => 0,
            'tot' => 0.0,
        ];
        $byCar[$cid]['n']++;
        $byCar[$cid]['tot'] += $amt;

        $mk = substr($dt, 0, 7);
        if (isset($months[$mk])) {
            $months[$mk]['cars'][$cid] = true;
            $months[$mk]['n']++;
            $months[$mk]['total'] += $amt;
        }

        $rows[] = [
            $dt,
            $veh,
            $reg,
            $chas,
            ['t' => $tLabel, 'tone' => $tTone],
            $who,
            $item,
            trim((string)($r['notes'] ?? '')),
            trim((string)($r['recorded_by_name'] ?? '')),
            $amt,
        ];
        $hrefs[$i] = BASE_URL . '/modules/cars/view.php?id=' . $cid . '#charges';
    }

    $nItems = count($list);
    $nCars  = count($byCar);

    // Note: crm_lead_charge_payments pays against total charges on each car
    $allChargesByCar = [];
    if ($carIds && $hasCharges) {
        $in = implode(',', array_fill(0, count($carIds), '?'));
        try {
            $cs = $db->prepare("SELECT car_id, COALESCE(SUM(amount), 0) FROM car_charges WHERE car_id IN ($in) GROUP BY car_id");
            $cs->execute($carIds);
            $allChargesByCar = $cs->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (\Throwable $e) {}
    }

    $totCollected = 0.0;
    $totOutstanding = 0.0;
    foreach ($byCar as $cid => $cd) {
        $carFullCharge = (float)($allChargesByCar[$cid] ?? $cd['tot']);
        $paid = min($carFullCharge, (float)($paidByCar[$cid] ?? 0.0));
        $totCollected   += $paid;
        $totOutstanding += max(0.0, round($carFullCharge - $paid, 2));
    }

    uasort($byItem, fn($a, $b) => $b['total'] <=> $a['total']);
    uasort($byType, fn($a, $b) => $b['total'] <=> $a['total']);
    uasort($byCar,  fn($a, $b) => $b['tot']   <=> $a['tot']);

    $topItemKey = array_key_first($byItem);
    $topItemVal = $topItemKey !== null ? $byItem[$topItemKey]['total'] : 0.0;

    $kpis = [
        ['label' => 'Charges Billed', 'value' => $tot, 'type' => 'money',
         'note' => wkrPlural($nCars, 'vehicle') . ' · ' . wkrPlural($nItems, 'item'), 'tone' => 'accent'],
        ['label' => 'Collected (Lead Payments)', 'value' => $totCollected, 'type' => 'money',
         'note' => ($tot > 0 ? number_format(min(100.0, ($totCollected / max($tot, 1.0)) * 100), 1) . '% collected' : 'No charges billed'),
         'tone' => 'good'],
        ['label' => 'Outstanding Charges', 'value' => $totOutstanding, 'type' => 'money',
         'note' => 'Across billed inventory cars', 'tone' => $totOutstanding > 0 ? 'warn' : 'good'],
        ['label' => 'Vehicles Billed', 'value' => $nCars, 'type' => 'int',
         'note' => $nCars ? 'Avg KES ' . number_format($tot / $nCars, 0) . ' / car' : 'None in period', 'tone' => 'info'],
        ['label' => 'Top Charge Item', 'value' => $topItemVal, 'type' => 'money',
         'note' => $topItemKey ?? 'None recorded', 'tone' => 'mute'],
    ];

    $itemRows = [];
    foreach ($byItem as $k => $c) {
        $itemRows[] = [$k, $c['n'], count($c['cars']), $c['total'], wkrShare($c['total'], $tot)];
    }

    $typeRows = [];
    foreach ($byType as $k => $c) {
        $typeRows[] = [['t' => $k, 'tone' => $c['tone']], count($c['cars']), $c['n'], $c['total'], wkrShare($c['total'], $tot)];
    }

    $monthRows = [];
    foreach ($months as $mm) {
        $monthRows[] = [$mm['label'], count($mm['cars']), $mm['n'], $mm['total'], wkrShare($mm['total'], $tot)];
    }

    $carRows = [];
    foreach (array_slice($byCar, 0, 12, true) as $cid => $cd) {
        $carFullCharge = (float)($allChargesByCar[$cid] ?? $cd['tot']);
        $paid = min($carFullCharge, (float)($paidByCar[$cid] ?? 0.0));
        $bal  = max(0.0, round($carFullCharge - $paid, 2));
        $carRows[] = [$cd['veh'], $cd['who'], $cd['n'], $cd['tot'], $paid, $bal];
    }

    $groups = [
        [
            ['title' => 'By charge item', 'span' => 1.25, 'min' => 420,
             'cols'  => [['label' => 'Charge Item', 'type' => 'text', 'w' => 2.2],
                         ['label' => 'Entries', 'type' => 'int', 'w' => 1],
                         ['label' => 'Vehicles', 'type' => 'int', 'w' => 1],
                         ['label' => 'Amount (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'Share', 'type' => 'pct', 'w' => 1.1]],
             'rows'  => $itemRows,
             'total' => ['Total', $nItems, $nCars, $tot, $tot > 0 ? 1.0 : null],
             'empty' => 'No vehicle charges recorded in this period.'],
            ['title' => 'By vehicle stock status', 'span' => 1, 'min' => 380,
             'cols'  => [['label' => 'Status', 'type' => 'chip', 'w' => 1.8],
                         ['label' => 'Vehicles', 'type' => 'int', 'w' => 1],
                         ['label' => 'Items', 'type' => 'int', 'w' => 1],
                         ['label' => 'Amount (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'Share', 'type' => 'pct', 'w' => 1.1]],
             'rows'  => $typeRows,
             'total' => ['Total', $nCars, $nItems, $tot, $tot > 0 ? 1.0 : null],
             'empty' => 'No vehicle charges recorded in this period.'],
        ],
        [
            ['title' => 'By month', 'aside' => 'by charge date', 'span' => 1, 'min' => 380,
             'cols'  => [['label' => 'Month', 'type' => 'text', 'w' => 1.6, 'wrap' => false],
                         ['label' => 'Vehicles', 'type' => 'int', 'w' => 1],
                         ['label' => 'Items', 'type' => 'int', 'w' => 1],
                         ['label' => 'Charged (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'Share', 'type' => 'pct', 'w' => 1.1]],
             'rows'  => $monthRows,
             'total' => ['Total', $nCars, $nItems, $tot, $tot > 0 ? 1.0 : null]],
            ['title' => 'Top inventory vehicles billed', 'aside' => 'top ' . min(12, count($byCar)), 'span' => 1.3, 'min' => 480,
             'cols'  => [['label' => 'Vehicle', 'type' => 'text', 'w' => 2.4],
                         ['label' => 'Client / Account', 'type' => 'text', 'w' => 1.8],
                         ['label' => 'Items', 'type' => 'int', 'w' => 0.8],
                         ['label' => 'Charged', 'type' => 'money', 'w' => 1.6],
                         ['label' => 'Collected', 'type' => 'money', 'w' => 1.6],
                         ['label' => 'Balance', 'type' => 'money', 'w' => 1.6]],
             'rows'  => $carRows,
             'empty' => 'No inventory vehicle charges recorded in this period.'],
        ],
    ];

    $register = [
        'title' => 'Register of inventory vehicle charges',
        'aside' => wkrPlural($nItems, 'charge') . ' · ' . wkrPlural($nCars, 'vehicle'),
        'cols'  => [
            ['label' => 'Date',         'type' => 'date',  'w' => 6.4, 'xw' => 13],
            ['label' => 'Vehicle',      'type' => 'text',  'w' => 12,  'xw' => 26, 'sub' => [2, 3]],
            ['label' => 'Reg. No.',     'type' => 'text',  'w' => 6.5, 'xw' => 13, 'screen' => false],
            ['label' => 'Chassis',      'type' => 'text',  'w' => 8,   'xw' => 18, 'screen' => false],
            ['label' => 'Stock Status', 'type' => 'chip',  'w' => 7.2, 'xw' => 16],
            ['label' => 'Client / Account', 'type' => 'text', 'w' => 10, 'xw' => 22],
            ['label' => 'Charge Item',  'type' => 'text',  'w' => 11,  'xw' => 22, 'sub' => [7]],
            ['label' => 'Notes',        'type' => 'text',  'w' => 9,   'xw' => 22, 'screen' => false],
            ['label' => 'Recorded By',  'type' => 'text',  'w' => 7.5, 'xw' => 16],
            ['label' => 'Amount',       'type' => 'money', 'w' => 7.8, 'xw' => 16, 'sum' => true],
        ],
        'rows'     => $rows,
        'total'    => [null, wkrPlural($nCars, 'vehicle'), '', '', '', '', wkrPlural($nItems, 'item'), '', '', $tot],
        'hrefs'    => $hrefs,
        'href_col' => 1,
        'empty'    => 'No inventory vehicle charges were recorded in this period.',
    ];

    return [
        'key'       => 'income',
        'sub'       => 'internal',
        'scope'     => '',
        'short'     => $sec['short'],
        'title'     => $sec['title'],
        'doc_title' => 'Internal Service — Inventory Vehicle Billing',
        'icon'      => $sec['icon'],
        'blurb'     => 'Ancillary vehicle charges billed on inventory cars (plates, registration, transfer, insurance, valuation, detailing, etc.) and lead collections.',
        'period'    => $p,
        'kpis'      => $kpis,
        'groups'    => $groups,
        'register'  => $register,
        'notes'     => [
            'Covers vehicle charges (car_charges) recorded on inventory vehicles dated within the selected period.',
            'Collected and Outstanding reflect non-voided ancillary charge receipts recorded on linked CRM deals.',
            'Click any vehicle row in the register to inspect or update its ancillary charges.',
        ],
    ];
}

/** Local Purchase Orders (LPO) report for the period. */
function wkrLpoReport(PDO $db, array $p): array
{
    $sec      = wkrIncomeSections()['lpo'];
    $hasPrCol = wkrDbHas($db, 'lpo', 'parts_request_id');
    $prSelect = $hasPrCol ? 'pr.request_number AS quote_request' : "'' AS quote_request";
    $prJoin   = $hasPrCol ? 'LEFT JOIN parts_requests pr ON pr.id = l.parts_request_id' : '';
    $args     = [$p['from'], $p['to']];

    $st = $db->prepare("
        SELECT l.id, l.lpo_number, l.date, l.expected_delivery, l.delivery_date, l.status,
               l.subtotal, l.tax_amount, l.total,
               COALESCE(NULLIF(s.name, ''), 'Supplier not recorded') AS supplier_name,
               {$prSelect},
               j.job_number,
               c.make, c.model, c.year, c.registration_number
        FROM lpo l
        LEFT JOIN suppliers s     ON s.id = l.supplier_id
        {$prJoin}
        LEFT JOIN workshop_jobs j ON j.id = l.job_id
        LEFT JOIN cars c          ON c.id = j.car_id
        WHERE l.date BETWEEN ? AND ? AND l.status <> 'cancelled'
        ORDER BY l.date, l.lpo_number
    ");
    $st->execute($args);
    $list = $st->fetchAll(PDO::FETCH_ASSOC);

    $st = $db->prepare("SELECT COUNT(*), COALESCE(SUM(total), 0) FROM lpo WHERE date BETWEEN ? AND ? AND status = 'cancelled'");
    $st->execute($args);
    [$cancelN, $cancelV] = $st->fetch(PDO::FETCH_NUM);

    $T      = ['net' => 0.0, 'vat' => 0.0, 'total' => 0.0, 'received' => 0.0, 'open' => 0.0, 'draft' => 0.0];
    $status = [];
    $months = wkrMonthBuckets($p, ['n' => 0, 'net' => 0.0, 'vat' => 0.0, 'total' => 0.0, 'rec' => 0]);
    $supp   = [];
    $nRec   = 0;
    $nOpen  = 0;

    $rows  = [];
    $hrefs = [];
    foreach ($list as $i => $r) {
        $net = (float)$r['subtotal'];
        $vat = (float)$r['tax_amount'];
        $tot = (float)$r['total'];
        $sk  = (string)$r['status'];

        $T['net'] += $net; $T['vat'] += $vat; $T['total'] += $tot;
        if ($sk === 'received') { $T['received'] += $tot; $nRec++; }
        elseif (in_array($sk, ['sent', 'acknowledged', 'partial'], true)) { $T['open'] += $tot; $nOpen++; }
        elseif ($sk === 'draft') { $T['draft'] += $tot; }

        $status[$sk] ??= ['n' => 0, 'total' => 0.0];
        $status[$sk]['n']++;
        $status[$sk]['total'] += $tot;

        $mk = substr((string)$r['date'], 0, 7);
        if (isset($months[$mk])) {
            $months[$mk]['n']++;
            $months[$mk]['net'] += $net; $months[$mk]['vat'] += $vat; $months[$mk]['total'] += $tot;
            if ($sk === 'received') $months[$mk]['rec']++;
        }

        $who = (string)$r['supplier_name'];
        $supp[$who] ??= ['n' => 0, 'total' => 0.0, 'received' => 0.0];
        $supp[$who]['n']++;
        $supp[$who]['total'] += $tot;
        if ($sk === 'received') $supp[$who]['received'] += $tot;

        [$sLabel, $sTone] = wkrLpoStatus($sk);
        $veh = trim(($r['year'] ? $r['year'] . ' ' : '') . ($r['make'] ?? '') . ' ' . ($r['model'] ?? ''));
        $rows[] = [
            (string)$r['lpo_number'],
            $r['date'],
            $who,
            (string)($r['quote_request'] ?? ''),
            (string)($r['job_number'] ?? ''),
            $veh,
            (string)($r['registration_number'] ?? ''),
            $net, $vat, $tot,
            ['t' => $sLabel, 'tone' => $sTone],
            $r['expected_delivery'] ?: null,
        ];
        $hrefs[$i] = BASE_URL . '/modules/lpo/view.php?id=' . (int)$r['id'];
    }
    $n = count($list);

    $kpis = [
        ['label' => 'LPO Total (incl. VAT)', 'value' => $T['total'], 'type' => 'money',
         'note' => wkrPlural($n, 'order'), 'tone' => 'accent'],
        ['label' => 'Net of VAT', 'value' => $T['net'], 'type' => 'money',
         'note' => 'VAT KES ' . number_format($T['vat']), 'tone' => 'info'],
        ['label' => 'Received Orders', 'value' => $T['received'], 'type' => 'money',
         'note' => wkrPlural($nRec, 'order') . ' delivered', 'tone' => 'good'],
        ['label' => 'Open / In Transit', 'value' => $T['open'], 'type' => 'money',
         'note' => wkrPlural($nOpen, 'order') . ' awaiting delivery', 'tone' => $nOpen > 0 ? 'warn' : 'good'],
        ['label' => 'Average LPO', 'value' => $n ? $T['total'] / $n : 0, 'type' => 'money',
         'note' => 'incl. VAT', 'tone' => 'mute'],
    ];

    $statusRows = [];
    foreach (['received', 'partial', 'acknowledged', 'sent', 'draft'] as $k) {
        $s = $status[$k] ?? ['n' => 0, 'total' => 0.0];
        [$label, $tone] = wkrLpoStatus($k);
        $statusRows[] = [['t' => $label, 'tone' => $tone], $s['n'], $s['total'], wkrShare($s['total'], $T['total'])];
    }

    uasort($supp, fn($a, $b) => $b['total'] <=> $a['total']);
    $suppRows = [];
    foreach (array_slice($supp, 0, 10, true) as $who => $c) {
        $suppRows[] = [$who, $c['n'], $c['total'], $c['received'], wkrShare($c['total'], $T['total'])];
    }

    $monthRows = [];
    foreach ($months as $mm) {
        $monthRows[] = [$mm['label'], $mm['n'], $mm['rec'], $mm['net'], $mm['vat'], $mm['total']];
    }

    $groups = [
        [
            ['title' => 'By order status', 'span' => 1, 'min' => 400,
             'cols'  => [['label' => 'Status', 'type' => 'chip', 'w' => 1.6],
                         ['label' => 'Orders', 'type' => 'int', 'w' => 1],
                         ['label' => 'Total (KES)', 'type' => 'money', 'w' => 1.9],
                         ['label' => 'Share', 'type' => 'pct', 'w' => 1.1]],
             'rows'  => $statusRows,
             'total' => ['Total', $n, $T['total'], $T['total'] > 0 ? 1.0 : null]],
            ['title' => 'Top suppliers', 'aside' => 'top ' . min(10, count($supp)), 'span' => 1.3, 'min' => 460,
             'cols'  => [['label' => 'Supplier', 'type' => 'text', 'w' => 2.5],
                         ['label' => 'Orders', 'type' => 'int', 'w' => 1],
                         ['label' => 'Ordered (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'Received (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'Share', 'type' => 'pct', 'w' => 1.1]],
             'rows'  => $suppRows,
             'empty' => 'No LPOs in this period.'],
        ],
        [
            ['title' => 'By month', 'aside' => 'by LPO date',
             'cols'  => [['label' => 'Month', 'type' => 'text', 'w' => 1.6, 'wrap' => false],
                         ['label' => 'Orders', 'type' => 'int', 'w' => 1.1],
                         ['label' => 'Received', 'type' => 'int', 'w' => 1.1],
                         ['label' => 'Net (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'VAT (KES)', 'type' => 'money', 'w' => 1.6],
                         ['label' => 'Total (KES)', 'type' => 'money', 'w' => 1.8]],
             'rows'  => $monthRows,
             'total' => ['Total', $n, $nRec, $T['net'], $T['vat'], $T['total']]],
        ],
    ];

    $register = [
        'title' => 'Register of Local Purchase Orders',
        'aside' => wkrPlural($n, 'order'),
        'cols'  => [
            ['label' => 'LPO No.',      'type' => 'text',  'w' => 7.5, 'xw' => 15],
            ['label' => 'Date',         'type' => 'date',  'w' => 6.2, 'xw' => 13],
            ['label' => 'Supplier',     'type' => 'text',  'w' => 13,  'xw' => 28],
            ['label' => 'Quote Req.',   'type' => 'text',  'w' => 7.5, 'xw' => 15],
            ['label' => 'Job card',     'type' => 'text',  'w' => 6.5, 'xw' => 13],
            ['label' => 'Vehicle',      'type' => 'text',  'w' => 11,  'xw' => 24, 'sub' => [6]],
            ['label' => 'Reg. No.',     'type' => 'text',  'w' => 6.2, 'xw' => 12, 'screen' => false],
            ['label' => 'Net',          'type' => 'money', 'w' => 7,   'xw' => 15, 'sum' => true, 'screen' => false],
            ['label' => 'VAT',          'type' => 'money', 'w' => 6,   'xw' => 13, 'sum' => true, 'screen' => false],
            ['label' => 'Total',        'type' => 'money', 'w' => 7.5, 'xw' => 16, 'sum' => true],
            ['label' => 'Status',       'type' => 'chip',  'w' => 6.2, 'xw' => 13],
            ['label' => 'Expected',     'type' => 'date',  'w' => 6.2, 'xw' => 13, 'screen' => false],
        ],
        'rows'  => $rows,
        'total' => ['Total', null, wkrPlural($n, 'order'), '', '', '', '', $T['net'], $T['vat'], $T['total'], '', null],
        'hrefs' => $hrefs,
        'href_col' => 0,
        'empty' => 'No LPOs were raised in this period.',
    ];

    return [
        'key'       => 'income',
        'sub'       => 'lpo',
        'scope'     => '',
        'short'     => $sec['short'],
        'title'     => $sec['title'],
        'doc_title' => 'Workshop LPO Report',
        'icon'      => $sec['icon'],
        'blurb'     => 'Local Purchase Orders raised with suppliers in the period, excluding cancelled orders.',
        'period'    => $p,
        'kpis'      => $kpis,
        'groups'    => $groups,
        'register'  => $register,
        'notes'     => [
            'Each LPO is counted on the date it was issued. Cancelled LPOs are excluded'
            . ((int)$cancelN > 0
                ? ': ' . wkrPlural((int)$cancelN, 'order') . ' worth KES ' . number_format((float)$cancelV, 2) . '.'
                : '; none were cancelled in this period.'),
            'Received Orders counts LPOs marked received when this report was generated.',
        ],
    ];
}

/** Workshop Expenses report for the period (including auto-recorded paid & unpaid LPOs). */
function wkrExpenseReport(PDO $db, array $p): array
{
    lpoSchemaEnsure($db);
    $sec = wkrIncomeSections()['expense'];
    $catLabels = [
        'lpo' => 'LPO / Parts & Supplies',
        'salaries' => 'Salaries & Wages', 'rent' => 'Rent & Premises', 'fuel' => 'Fuel & Transport',
        'utilities' => 'Utilities', 'marketing' => 'Marketing & Ads', 'maintenance' => 'Premises Maintenance',
        'office' => 'Office & Stationery', 'insurance' => 'Insurance', 'taxes' => 'Taxes & Levies', 'other' => 'Other',
    ];
    $methodLabels = ['cash' => 'Cash', 'mpesa' => 'M-Pesa', 'bank' => 'Bank Transfer', 'cheque' => 'Cheque', 'unpaid' => 'Unpaid'];

    $list = [];
    if (wkrDbHas($db, 'expenses')) {
        $hasRec  = wkrDbHas($db, 'expenses', 'recorded_by');
        $hasNum  = wkrDbHas($db, 'expenses', 'expense_number');
        $hasLpo  = wkrDbHas($db, 'expenses', 'lpo_id');
        $hasPst  = wkrDbHas($db, 'expenses', 'payment_status');
        $numCol  = $hasNum ? 'e.expense_number' : "CONCAT('EXP-', e.id) AS expense_number";
        $recCol  = $hasRec ? 'u.name AS recorded_by_name' : "'' AS recorded_by_name";
        $lpoCol  = $hasLpo ? 'e.lpo_id' : 'NULL AS lpo_id';
        $pstCol  = $hasPst ? "COALESCE(e.payment_status, 'paid') AS payment_status" : "'paid' AS payment_status";
        $recJoin = $hasRec ? 'LEFT JOIN users u ON u.id = e.recorded_by' : '';
        $st = $db->prepare("
            SELECT e.id, {$numCol}, {$lpoCol}, e.category, e.description, e.amount, e.expense_date,
                   e.payment_method, {$pstCol}, e.reference, e.vendor, {$recCol}
            FROM expenses e
            {$recJoin}
            WHERE DATE(e.expense_date) BETWEEN ? AND ?
            ORDER BY e.expense_date, e.id
        ");
        $st->execute([$p['from'], $p['to']]);
        $list = $st->fetchAll(PDO::FETCH_ASSOC);
    }

    $tot      = 0.0;
    $paidTot  = 0.0;
    $unpaidTot = 0.0;
    $byCat    = [];
    $byMeth   = [];
    $byVend   = [];
    $months   = wkrMonthBuckets($p, ['n' => 0, 'total' => 0.0]);
    $rows     = [];
    $hrefs    = [];
    $canEdit  = canWrite('expenses');
    $payTone  = static fn(string $ps): array => match ($ps) {
        'unpaid'  => ['Unpaid', 'critical'],
        'partial' => ['Partial', 'warn'],
        default   => ['Paid', 'good'],
    };

    foreach ($list as $i => $r) {
        $amt = (float)$r['amount'];
        $cat = (string)($r['category'] ?? 'other');
        $mth = (string)($r['payment_method'] ?? 'cash');
        $pst = (string)($r['payment_status'] ?? 'paid');
        $vnd = trim((string)($r['vendor'] ?? '')) ?: 'Unspecified vendor';
        $tot += $amt;
        if ($pst === 'unpaid') $unpaidTot += $amt;
        elseif ($pst === 'paid') $paidTot += $amt;

        $byCat[$cat]   = ($byCat[$cat] ?? ['n' => 0, 'total' => 0.0]);
        $byCat[$cat]['n']++; $byCat[$cat]['total'] += $amt;

        $byMeth[$mth]  = ($byMeth[$mth] ?? ['n' => 0, 'total' => 0.0]);
        $byMeth[$mth]['n']++; $byMeth[$mth]['total'] += $amt;

        $byVend[$vnd]  = ($byVend[$vnd] ?? ['n' => 0, 'total' => 0.0]);
        $byVend[$vnd]['n']++; $byVend[$vnd]['total'] += $amt;

        $mk = substr((string)$r['expense_date'], 0, 7);
        if (isset($months[$mk])) {
            $months[$mk]['n']++;
            $months[$mk]['total'] += $amt;
        }

        [$pLbl, $pTn] = $payTone($pst);
        $rows[] = [
            (string)$r['expense_number'],
            substr((string)$r['expense_date'], 0, 10),
            $catLabels[$cat] ?? ucfirst($cat),
            (string)$r['description'],
            trim((string)($r['vendor'] ?? '')),
            $methodLabels[$mth] ?? ucfirst($mth),
            ['t' => $pLbl, 'tone' => $pTn],
            trim((string)($r['reference'] ?? '')),
            trim((string)($r['recorded_by_name'] ?? '')),
            $amt,
        ];
        if (!empty($r['lpo_id'])) {
            $hrefs[$i] = BASE_URL . '/modules/lpo/view.php?id=' . (int)$r['lpo_id'];
        } elseif ($canEdit) {
            $hrefs[$i] = BASE_URL . '/modules/expenses/edit.php?id=' . (int)$r['id'];
        }
    }
    $n = count($list);

    uasort($byCat, fn($a, $b) => $b['total'] <=> $a['total']);
    uasort($byMeth, fn($a, $b) => $b['total'] <=> $a['total']);
    uasort($byVend, fn($a, $b) => $b['total'] <=> $a['total']);

    $topCatKey = array_key_first($byCat);
    $topCatVal = $topCatKey !== null ? $byCat[$topCatKey]['total'] : 0.0;
    $topMetKey = array_key_first($byMeth);
    $topMetVal = $topMetKey !== null ? $byMeth[$topMetKey]['total'] : 0.0;

    $kpis = [
        ['label' => 'Total Expenses', 'value' => $tot, 'type' => 'money',
         'note' => wkrPlural($n, 'expense') . ($unpaidTot > 0 ? ' (incl. unpaid LPOs)' : ''), 'tone' => 'critical'],
        ['label' => 'Paid Expenses', 'value' => $paidTot, 'type' => 'money',
         'note' => $tot > 0 ? number_format(($paidTot / $tot) * 100, 1) . '% settled' : 'None settled', 'tone' => 'good'],
        ['label' => 'Unpaid LPOs', 'value' => $unpaidTot, 'type' => 'money',
         'note' => $unpaidTot > 0 ? 'Awaiting supplier payment' : 'No unpaid LPOs', 'tone' => $unpaidTot > 0 ? 'warn' : 'good'],
        ['label' => 'Top Category', 'value' => $topCatVal, 'type' => 'money',
         'note' => $topCatKey !== null ? ($catLabels[$topCatKey] ?? ucfirst($topCatKey)) : 'None recorded', 'tone' => 'info'],
        ['label' => 'Average Expense', 'value' => $n ? $tot / $n : 0, 'type' => 'money',
         'note' => 'per entry', 'tone' => 'mute'],
    ];

    $catRows = [];
    foreach ($byCat as $k => $c) {
        $catRows[] = [$catLabels[$k] ?? ucfirst($k), $c['n'], $c['total'], wkrShare($c['total'], $tot)];
    }

    $methRows = [];
    foreach ($byMeth as $k => $c) {
        $methRows[] = [$methodLabels[$k] ?? ucfirst($k), $c['n'], $c['total'], wkrShare($c['total'], $tot)];
    }

    $monthRows = [];
    foreach ($months as $mm) {
        $monthRows[] = [$mm['label'], $mm['n'], $mm['total'], wkrShare($mm['total'], $tot)];
    }

    $vendRows = [];
    foreach (array_slice($byVend, 0, 10, true) as $who => $c) {
        $vendRows[] = [$who, $c['n'], $c['total'], wkrShare($c['total'], $tot)];
    }

    $groups = [
        [
            ['title' => 'By category', 'span' => 1.2, 'min' => 400,
             'cols'  => [['label' => 'Category', 'type' => 'text', 'w' => 2.2],
                         ['label' => 'Entries', 'type' => 'int', 'w' => 1],
                         ['label' => 'Amount (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'Share', 'type' => 'pct', 'w' => 1.1]],
             'rows'  => $catRows,
             'total' => ['Total', $n, $tot, $tot > 0 ? 1.0 : null],
             'empty' => 'No expenses recorded in this period.'],
            ['title' => 'By payment method', 'span' => 1, 'min' => 360,
             'cols'  => [['label' => 'Method', 'type' => 'text', 'w' => 1.8],
                         ['label' => 'Entries', 'type' => 'int', 'w' => 1],
                         ['label' => 'Amount (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'Share', 'type' => 'pct', 'w' => 1.1]],
             'rows'  => $methRows,
             'total' => ['Total', $n, $tot, $tot > 0 ? 1.0 : null],
             'empty' => 'No expenses recorded in this period.'],
        ],
        [
            ['title' => 'By month', 'aside' => 'by expense date', 'span' => 1, 'min' => 360,
             'cols'  => [['label' => 'Month', 'type' => 'text', 'w' => 1.6, 'wrap' => false],
                         ['label' => 'Entries', 'type' => 'int', 'w' => 1],
                         ['label' => 'Amount (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'Share', 'type' => 'pct', 'w' => 1.1]],
             'rows'  => $monthRows,
             'total' => ['Total', $n, $tot, $tot > 0 ? 1.0 : null]],
            ['title' => 'Top vendors / payees', 'aside' => 'top ' . min(10, count($byVend)), 'span' => 1.1, 'min' => 380,
             'cols'  => [['label' => 'Vendor', 'type' => 'text', 'w' => 2.2],
                         ['label' => 'Entries', 'type' => 'int', 'w' => 1],
                         ['label' => 'Amount (KES)', 'type' => 'money', 'w' => 1.8],
                         ['label' => 'Share', 'type' => 'pct', 'w' => 1.1]],
             'rows'  => $vendRows,
             'empty' => 'No expenses recorded in this period.'],
        ],
    ];

    $register = [
        'title' => 'Register of expenses',
        'aside' => wkrPlural($n, 'expense'),
        'cols'  => [
            ['label' => 'Expense No.', 'type' => 'text',  'w' => 8,   'xw' => 16],
            ['label' => 'Date',        'type' => 'date',  'w' => 6.4, 'xw' => 13],
            ['label' => 'Category',    'type' => 'text',  'w' => 10,  'xw' => 22],
            ['label' => 'Description', 'type' => 'text',  'w' => 14,  'xw' => 30, 'sub' => [4, 7]],
            ['label' => 'Vendor',      'type' => 'text',  'w' => 9,   'xw' => 20, 'screen' => false],
            ['label' => 'Method',      'type' => 'text',  'w' => 6.4, 'xw' => 13],
            ['label' => 'Payment',     'type' => 'chip',  'w' => 5.8, 'xw' => 12],
            ['label' => 'Reference',   'type' => 'text',  'w' => 7,   'xw' => 15, 'screen' => false],
            ['label' => 'Recorded By', 'type' => 'text',  'w' => 8,   'xw' => 18],
            ['label' => 'Amount',      'type' => 'money', 'w' => 8,   'xw' => 16, 'sum' => true],
        ],
        'rows'  => $rows,
        'total' => ['Total', null, wkrPlural($n, 'expense'), '', '', '', '', '', '', $tot],
        'hrefs' => $hrefs,
        'href_col' => $hrefs ? 0 : null,
        'empty' => 'No expenses were recorded in this period.',
    ];

    return [
        'key'       => 'income',
        'sub'       => 'expense',
        'scope'     => '',
        'short'     => $sec['short'],
        'title'     => $sec['title'],
        'doc_title' => 'Workshop Expense Report',
        'icon'      => $sec['icon'],
        'blurb'     => 'Operational expenses and LPO obligations (paid and unpaid) recorded for the period.',
        'period'    => $p,
        'kpis'      => $kpis,
        'groups'    => $groups,
        'register'  => $register,
        'notes'     => [
            'All non-cancelled LPOs (both paid and unpaid) are automatically recorded as expenses under LPO / Parts & Supplies.',
            'Payment status shows Paid, Partial, or Unpaid; LPO payments recorded on the LPO screen update both the LPO and its linked expense.',
        ],
    ];
}

/** Compact badges for the six Income sections shown in the modal & tabs. */
function wkrIncomeHeadlines(PDO $db, array $p): array
{
    $out = [
        'quotation'          => '',
        'quotation_cs'       => 0,
        'quotation_internal' => 0,
        'invoice'            => '',
        'invoice_cs'         => 0,
        'invoice_internal'   => 0,
        'internal'           => '',
        'lpo'                => '',
        'income'             => '',
        'expense'            => '',
    ];
    $args = [$p['from'], $p['to']];
    try {
        $qInt = wkrInternalCondSql('q');
        $row  = $db->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(q.total), 0) AS tot,
                                     SUM(CASE WHEN NOT {$qInt} THEN 1 ELSE 0 END) AS n_cs,
                                     SUM(CASE WHEN {$qInt} THEN 1 ELSE 0 END) AS n_int
                              FROM quotations q
                              LEFT JOIN cars c ON c.id = q.car_id
                              LEFT JOIN clients cl ON cl.id = q.client_id
                              WHERE q.date BETWEEN ? AND ?");
        $row->execute($args);
        if ($r = $row->fetch(PDO::FETCH_ASSOC)) {
            $out['quotation']          = wkrCompactMoney((float)$r['tot']);
            $out['quotation_cs']       = (int)$r['n_cs'];
            $out['quotation_internal'] = (int)$r['n_int'];
        }
    } catch (\Throwable $e) {}

    try {
        $iInt = wkrInternalCondSql('i');
        $row  = $db->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(i.total), 0) AS tot,
                                     SUM(CASE WHEN NOT {$iInt} THEN 1 ELSE 0 END) AS n_cs,
                                     SUM(CASE WHEN {$iInt} THEN 1 ELSE 0 END) AS n_int
                              FROM invoices i
                              LEFT JOIN cars c ON c.id = i.car_id
                              LEFT JOIN clients cl ON cl.id = i.client_id
                              WHERE i.date BETWEEN ? AND ? AND i.status <> 'cancelled'");
        $row->execute($args);
        if ($r = $row->fetch(PDO::FETCH_ASSOC)) {
            $tot = wkrCompactMoney((float)$r['tot']);
            $out['invoice']          = $tot;
            $out['income']           = $tot;
            $out['invoice_cs']       = (int)$r['n_cs'];
            $out['invoice_internal'] = (int)$r['n_int'];
        }
    } catch (\Throwable $e) {}

    try {
        if (wkrDbHas($db, 'car_charges')) {
            $st = $db->prepare("SELECT COALESCE(SUM(cc.amount), 0)
                                FROM car_charges cc
                                JOIN cars c ON c.id = cc.car_id
                                WHERE DATE(COALESCE(cc.created_at, c.created_at)) BETWEEN ? AND ?");
            $st->execute($args);
            $out['internal'] = wkrCompactMoney((float)$st->fetchColumn());
        }
    } catch (\Throwable $e) {}

    try {
        $st = $db->prepare("SELECT COALESCE(SUM(total), 0) FROM lpo WHERE date BETWEEN ? AND ? AND status <> 'cancelled'");
        $st->execute($args);
        $out['lpo'] = wkrCompactMoney((float)$st->fetchColumn());
    } catch (\Throwable $e) {}

    try {
        lpoSchemaEnsure($db);
        if (wkrDbHas($db, 'expenses')) {
            $st = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE DATE(expense_date) BETWEEN ? AND ?");
            $st->execute($args);
            $out['expense'] = wkrCompactMoney((float)$st->fetchColumn());
        }
    } catch (\Throwable $e) {}

    return $out;
}

/**
 * One headline per report for the switcher across the top: how many checks of
 * each kind, and how much was invoiced. Two small queries, so the whole row can
 * be shown without building five reports.
 */
function wkrHeadlines(PDO $db, array $p): array
{
    $out = [];
    try {
        $st = $db->prepare("SELECT assessment_type, COUNT(*) FROM car_assessments
                            WHERE assessment_date BETWEEN ? AND ? GROUP BY assessment_type");
        $st->execute([$p['from'], $p['to']]);
        $byType = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        // CS checks are recorded on the Quick Assessment form now.
        require_once BASE_PATH . '/modules/quick_assessments/_schema.php';
        $byType['client_service'] = (int)($byType['client_service'] ?? 0) + qaCsCount($db, $p['from'], $p['to']);
    } catch (\Throwable $e) { $byType = null; }
    foreach (wkrCatalog() as $k => $c) {
        if ($c['type'] === null) continue;
        $out[$k] = $byType === null ? '' : wkrPlural((int)($byType[$c['type']] ?? 0), 'check');
    }
    try {
        $st = $db->prepare("SELECT COALESCE(SUM(total), 0) FROM invoices
                            WHERE date BETWEEN ? AND ? AND status <> 'cancelled'");
        $st->execute([$p['from'], $p['to']]);
        $out['income'] = wkrCompactMoney((float)$st->fetchColumn());
    } catch (\Throwable $e) { $out['income'] = ''; }
    // The CS cars booked in the period (the company's own cars left out), as
    // the Vehicle Summaries count them.
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM service_bookings sb LEFT JOIN cars c ON c.id = sb.car_id
                             WHERE COALESCE(sb.booking_date, DATE(sb.created_at)) BETWEEN ? AND ?
                               AND sb.status <> 'cancelled' AND COALESCE(c.car_type, '') NOT IN ('inventory', 'trade_in')
                               AND LOWER(COALESCE(sb.client_name, '')) NOT LIKE '%mascardi%'");
        $st->execute([$p['from'], $p['to']]);
        $out['vehicles'] = wkrPlural((int)$st->fetchColumn(), 'car');
    } catch (\Throwable $e) { $out['vehicles'] = ''; }
    return $out;
}

/** A file name that says what the file is, safe on every operating system. */
function wkrFileName(array $r, string $ext): string
{
    $company = getSetting('company_name', 'Mascardi');
    $label = in_array($r['key'], ['income', 'vehicles'], true) ? ($r['doc_title'] ?? 'Workshop Report') : ($r['short'] . ' Report');
    $name = $company . ' - ' . $label . ' - '
          . $r['period']['from'] . ' to ' . $r['period']['to'];
    return trim(preg_replace('/[^\pL\pN\s\-\.()&,]+/u', '', $name) ?? 'Workshop Report') . '.' . $ext;
}

/** One table cell, formatted for the screen (shared across Workshop & Finance report pages). */
function wkrCellHtml($v, array $col, bool $total = false, ?string $href = null, string $sub = ''): string
{
    $type = $col['type'];
    $num  = wkrNumeric($type);
    if ($total && ($v === null || $v === '')) return '<td' . ($num ? ' class="n"' : '') . '></td>';

    if ($type === 'chip' && is_array($v)) {
        $html = '<span class="wk-chip wk-chip-' . e($v['tone'] ?? 'mute') . '">' . e($v['t'] ?? '') . '</span>';
        return '<td>' . $html . '</td>';
    }
    $text = e(wkrFmt($v, $type));
    if ($href !== null) $text = '<a href="' . e($href) . '">' . $text . '</a>';
    if ($sub !== '') $text .= '<span class="wkr-sub">' . e($sub) . '</span>';

    $order = '';
    if (!$total && ($type === 'date' || $num)) {
        $order = ' data-order="' . e($v === null || $v === '' ? ($num ? '-1' : '') : (string)$v) . '"';
    }
    if ($type === 'pct' && !$total && $v !== null && !empty($col['bar'])) {
        $w = max(0, min(100, (float)$v * 100));
        $text = '<span class="wkr-share"><i style="width:' . round($w, 1) . '%"></i></span>' . $text;
    }
    $cls = $num ? ' class="n"'
         : ($type === 'text' && $href === null && ($col['wrap'] ?? true) ? ' class="tx"' : '');
    return '<td' . $cls . $order . '>' . $text . '</td>';
}

/** A short breakdown table (shared across Workshop & Finance report pages). */
function wkrSectionHtml(array $s): void
{
    $cols = $s['cols'];
    foreach ($cols as &$c) { if ($c['type'] === 'pct') { $c['bar'] = true; break; } }
    unset($c);
    ?>
    <section class="wk-card wk-panel wkr-panel">
        <div class="wk-panel-head">
            <h2><?= e($s['title']) ?></h2>
            <?php if (!empty($s['aside'])): ?><span class="wk-sub-note"><?= e($s['aside']) ?></span><?php endif; ?>
        </div>
        <div class="wkr-tw">
            <table class="wk-tv wkr-t">
                <thead><tr>
                    <?php foreach ($cols as $c): ?>
                    <th<?= wkrNumeric($c['type']) ? ' class="n"' : '' ?> scope="col"><?= e($c['label']) ?></th>
                    <?php endforeach; ?>
                </tr></thead>
                <tbody>
                <?php if (!$s['rows']): ?>
                    <tr><td colspan="<?= count($cols) ?>" class="wkr-empty"><?= e($s['empty'] ?? 'Nothing recorded in this period.') ?></td></tr>
                <?php endif; ?>
                <?php foreach ($s['rows'] as $r): ?>
                    <tr><?php foreach ($cols as $i => $c) echo wkrCellHtml($r[$i] ?? null, $c); ?></tr>
                <?php endforeach; ?>
                </tbody>
                <?php if (!empty($s['total'])): ?>
                <tfoot><tr><?php foreach ($cols as $i => $c) echo wkrCellHtml($s['total'][$i] ?? null, $c, true); ?></tr></tfoot>
                <?php endif; ?>
            </table>
        </div>
    </section>
    <?php
}

} // function_exists('wkrCatalog')
