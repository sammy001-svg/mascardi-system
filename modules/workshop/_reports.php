<?php
/**
 * The workshop's reports, each worked out once.
 *
 * Five reports: the four checks the floor carries out (VIP, PDI, MQC, CS) and
 * the money the workshop brings in. Each is built here into one plain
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
        $cars[(int)$r['car_id']] = true;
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
            '#' . $r['id'],
            trim(($r['year'] ? $r['year'] . ' ' : '') . $r['make'] . ' ' . $r['model']),
            (string)($r['registration_number'] ?? ''),
            (string)($r['chassis_number'] ?? ''),
            $r['client_name'] ?? 'Yard stock',
            trim((string)$r['assessed_by']) !== '' ? $r['assessed_by'] : '—',
            $r['mileage'] !== null && (int)$r['mileage'] > 0 ? (int)$r['mileage'] : null,
            wkrFuel($r['fuel_level']),
            ['t' => $cLabel, 'tone' => $cTone],
            (int)$r['defects'],
            (int)$r['open_defects'],
        ];
        $hrefs[$i] = BASE_URL . '/modules/assessments/view.php?id=' . (int)$r['id'];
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

/** Build any of the five. */
function wkrBuild(PDO $db, string $key, array $p): array
{
    return $key === 'income' ? wkrIncomeReport($db, $p) : wkrAssessmentReport($db, $key, $p);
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
    return $out;
}

/** A file name that says what the file is, safe on every operating system. */
function wkrFileName(array $r, string $ext): string
{
    $company = getSetting('company_name', 'Mascardi');
    $name = $company . ' - ' . ($r['key'] === 'income' ? 'Workshop Income' : $r['short']) . ' Report - '
          . $r['period']['from'] . ' to ' . $r['period']['to'];
    return trim(preg_replace('/[^\pL\pN\s\-\.()&,]+/u', '', $name) ?? 'Workshop Report') . '.' . $ext;
}

} // function_exists('wkrCatalog')
