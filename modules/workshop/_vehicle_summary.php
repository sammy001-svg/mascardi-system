<?php
/**
 * The Vehicle Summary: what one car's visit to the workshop cost and earned.
 *
 * Step 9 of the workshop's ten (includes/workflow.php): once the quotation,
 * the LPOs and the invoice are done, the car's file is closed with one page:
 *
 *   Expenses   every LPO raised for the visit, with its supplier
 *   Incomes    every invoice raised for the visit
 *   Result     income less expenses: the profit on the car, and its margin
 *
 * and, from the Workshop Reports (step 10), the same for every CS car booked
 * in a period: one row each, with its expenses, income and profit.
 *
 * A visit is one service booking: the car booked in, its CS, the job cards
 * raised from it, and the paperwork hanging off them. Records are linked as
 * the workshop links them:
 *
 *   job card   by its booking (workshop_jobs.booking_id), its CS
 *              (quick_assessment_id) or its checklist assessment
 *              (assessment_id, where that assessment names the booking);
 *              and, for a booking with none of those, a job card raised on
 *              the same car without a booking, within 30 days of the booking
 *              (vsAdoptJobs)
 *   quotation  by its job card
 *   LPO        by its job card, its quotation or its parts request
 *   invoice    by its job card or its quotation
 *
 * A CS made without a booking (a walk-in) is a visit of its own. Opened from
 * a record with neither (a job card raised directly, a quotation with no job),
 * the visit is that record and what hangs off it. Opened with only a car, it
 * is everything ever done on that car.
 *
 * Amounts are document totals, VAT included, as on the documents themselves;
 * the figures net of VAT are worked out alongside. Cancelled LPOs and
 * cancelled invoices are not counted.
 *
 * Everything is gathered in batches (vsCollect), a handful of queries however
 * many visits are asked for, so the register of a busy month costs the same
 * as one car's page.
 */

require_once __DIR__ . '/../../includes/workflow.php';
require_once __DIR__ . '/../assessments/_schema.php';
require_once __DIR__ . '/../lpo/_lpo.php';
require_once __DIR__ . '/../quick_assessments/_schema.php';

if (!function_exists('vsCollect')) {

/** The link columns the summary reads, added where an install lacks them. */
function vsEnsure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    wfJobAssessmentMigrate($db);
    assessmentBookingEnsure($db);
    lpoSchemaEnsure($db);
    qaEnsureSchema($db);
}

/** Whether a column exists, asked once per request. */
function vsHasCol(PDO $db, string $table, string $col): bool
{
    static $seen = [];
    $k = $table . '.' . $col;
    if (!isset($seen[$k])) {
        try {
            if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $seen[$k] = in_array($col, array_column($db->query("PRAGMA table_info(`$table`)")->fetchAll(PDO::FETCH_ASSOC), 'name'), true);
            } else {
                $seen[$k] = (bool)$db->query("SHOW COLUMNS FROM `$table` LIKE " . $db->quote($col))->fetch();
            }
        } catch (\Throwable $_) { $seen[$k] = false; }
    }
    return $seen[$k];
}

/** "4,9,12" from a list of ids; "0" when there are none, so IN () never breaks. */
function vsIn(array $ids): string
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($v) => $v > 0)));
    return $ids ? implode(',', $ids) : '0';
}

/** A visit with nothing in it yet. */
function vsBlank(string $key, int $carId = 0): array
{
    return ['key' => $key, 'booking' => null, 'car_id' => $carId, 'whole_car' => false,
            'booking_ids' => [], 'qa_ids' => [], 'job_ids' => [], 'quotation_ids' => [], 'invoice_ids' => []];
}

/** The visit a service booking starts. */
function vsBookingVisit(array $b): array
{
    $v = vsBlank('b' . (int)$b['id'], (int)($b['car_id'] ?? 0));
    $v['booking'] = $b;
    $v['booking_ids'] = [(int)$b['id']];
    return $v;
}

/** The statuses a visit can be in, best first: [label, tone]. */
function vsStatuses(): array
{
    return [
        'complete'  => ['Complete',             'good'],
        'balance'   => ['Invoiced, balance due', 'warn'],
        'awaiting'  => ['Awaiting invoice',     'serious'],
        'quoted'    => ['Quoted',               'info'],
        'workshop'  => ['In workshop',          'info'],
        'assessed'  => ['Assessed',             'mute'],
        'booked'    => ['Booked',               'mute'],
    ];
}

/**
 * The job cards a booking is taken to own although nothing links them to it.
 *
 * A job card opened straight from the vehicle, rather than from the booking,
 * its CS or its assessment, carries no booking. When a booking has no job card
 * of its own, the car's unlinked job cards raised from the day before it was
 * booked to 30 days after are taken to be its own, which is what the floor did
 * with the car it booked in. Each such job card goes to one booking only: the
 * latest booking of that car whose window it falls in. A job card that names
 * another booking, through its CS or its assessment, is never taken.
 *
 * @param array $bookings visit key => service_bookings row (with car_id)
 * @return array visit key => list of job rows
 */
function vsAdoptJobs(PDO $db, array $bookings, bool $hasJQ): array
{
    $cars = vsIn(array_map(static fn($b) => (int)($b['car_id'] ?? 0), $bookings));
    if ($cars === '0') return [];
    try {
        $jobs = $db->query("SELECT j.id, j.job_number, j.car_id, j.status, j.start_date, j.end_date, j.assessment_id, j.booking_id,
                                   " . ($hasJQ ? 'j.quick_assessment_id' : 'NULL AS quick_assessment_id') . ",
                                   j.created_at, m.name AS mechanic
                              FROM workshop_jobs j LEFT JOIN mechanics m ON m.id = j.mechanic_id
                             WHERE j.car_id IN ($cars) AND (j.booking_id IS NULL OR j.booking_id = 0)
                               AND j.status <> 'cancelled'
                          ORDER BY j.id")->fetchAll(PDO::FETCH_ASSOC);
        if (!$jobs) return [];

        // Job cards that belong to another booking through their CS or assessment.
        $tiedQa = $tiedCa = [];
        $qaIds = vsIn(array_column($jobs, 'quick_assessment_id'));
        if ($qaIds !== '0') {
            foreach ($db->query("SELECT id FROM quick_assessments WHERE id IN ($qaIds) AND service_booking_id > 0")->fetchAll(PDO::FETCH_COLUMN) as $id) $tiedQa[(int)$id] = true;
        }
        $caIds = vsIn(array_column($jobs, 'assessment_id'));
        if ($caIds !== '0' && vsHasCol($db, 'car_assessments', 'booking_id')) {
            foreach ($db->query("SELECT id FROM car_assessments WHERE id IN ($caIds) AND booking_id > 0")->fetchAll(PDO::FETCH_COLUMN) as $id) $tiedCa[(int)$id] = true;
        }

        // Every live booking of these cars: where one visit's window ends and the next begins.
        $all = $db->query("SELECT id, car_id, booking_date, created_at FROM service_bookings
                            WHERE car_id IN ($cars) AND (status IS NULL OR status <> 'cancelled')")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) { error_log('vsAdoptJobs: ' . $e->getMessage()); return []; }

    $keysOf = [];
    foreach ($bookings as $k => $b) $keysOf[(int)$b['id']][] = $k;
    $byCar = [];
    foreach ($all as $b) {
        $start = substr((string)($b['booking_date'] ?: $b['created_at']), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) continue;
        $byCar[(int)$b['car_id']][] = [
            'id'    => (int)$b['id'],
            'start' => $start,
            'from'  => date('Y-m-d', strtotime($start . ' -1 day')),
            'to'    => date('Y-m-d', strtotime($start . ' +30 days')),
        ];
    }
    foreach ($byCar as &$list) usort($list, static fn($a, $b) => [$a['start'], $a['id']] <=> [$b['start'], $b['id']]);
    unset($list);

    $out = [];
    foreach ($jobs as $j) {
        if (!empty($tiedQa[(int)$j['quick_assessment_id']]) || !empty($tiedCa[(int)$j['assessment_id']])) continue;
        $d = substr((string)$j['created_at'], 0, 10);
        $owner = null;
        foreach ($byCar[(int)$j['car_id']] ?? [] as $o) {
            if ($o['from'] <= $d && $d <= $o['to']) $owner = $o['id'];   // sorted, so the latest wins
        }
        foreach ($keysOf[$owner] ?? [] as $k) $out[$k][] = $j;
    }
    return $out;
}

/**
 * Everything on a set of visits, gathered in one pass.
 *
 * @param array $visits  from vsBookingVisit()/vsBlank(), each with a unique key
 * @return array key => ['cs', 'jobs', 'quotations', 'lpos', 'invoices', 't', 'status']
 */
function vsCollect(PDO $db, array $visits): array
{
    vsEnsure($db);
    $out = [];
    $by  = ['b' => [], 'qa' => [], 'ca' => [], 'job' => [], 'quote' => [], 'inv' => [], 'car' => []];
    $add = static function (array &$map, int $id, string $key): void { if ($id > 0) $map[$id][$key] = true; };

    foreach ($visits as $v) {
        $k = $v['key'];
        $out[$k] = ['cs' => [], 'assessments' => [], 'jobs' => [], 'quotations' => [], 'lpos' => [], 'invoices' => []];
        foreach ($v['booking_ids'] as $id)   $add($by['b'], (int)$id, $k);
        foreach ($v['qa_ids'] as $id)        $add($by['qa'], (int)$id, $k);
        foreach ($v['job_ids'] as $id)       $add($by['job'], (int)$id, $k);
        foreach ($v['quotation_ids'] as $id) $add($by['quote'], (int)$id, $k);
        foreach ($v['invoice_ids'] as $id)   $add($by['inv'], (int)$id, $k);
        if (!empty($v['whole_car']))         $add($by['car'], (int)$v['car_id'], $k);
    }
    if (!$out) return $out;
    $keysOf = static function (array $map, $id): array { return array_keys($map[(int)$id] ?? []); };
    $wc = vsIn(array_keys($by['car']));

    /* ── The CS assessments: the booking's, and any named outright ──────── */
    try {
        $rows = $db->query("SELECT id, assessment_number, desk, service_booking_id, car_id, assessment_date, overall_condition, assessed_by
                              FROM quick_assessments
                             WHERE service_booking_id IN (" . vsIn(array_keys($by['b'])) . ")
                                OR id IN (" . vsIn(array_keys($by['qa'])) . ")
                                OR car_id IN ($wc)
                          ORDER BY assessment_date, id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $keys = array_unique(array_merge($keysOf($by['b'], $r['service_booking_id']), $keysOf($by['qa'], $r['id']), $keysOf($by['car'], $r['car_id'])));
            foreach ($keys as $k) {
                $out[$k]['cs'][(int)$r['id']] = $r;
                $add($by['qa'], (int)$r['id'], $k);   // so the jobs raised from it are found
            }
        }
    } catch (\Throwable $e) { error_log('vsCollect cs: ' . $e->getMessage()); }

    /* ── The checklist assessments that name the booking ───────────────── */
    if (vsHasCol($db, 'car_assessments', 'booking_id')) {
        try {
            $rows = $db->query("SELECT id, booking_id, car_id, assessment_type, assessment_date FROM car_assessments
                                 WHERE booking_id IN (" . vsIn(array_keys($by['b'])) . ") OR car_id IN ($wc)")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                foreach (array_unique(array_merge($keysOf($by['b'], $r['booking_id']), $keysOf($by['car'], $r['car_id']))) as $k) {
                    $out[$k]['assessments'][(int)$r['id']] = $r;
                    $add($by['ca'], (int)$r['id'], $k);
                }
            }
        } catch (\Throwable $e) { error_log('vsCollect assessments: ' . $e->getMessage()); }
    }

    /* ── The job cards ──────────────────────────────────────────────────── */
    $hasJB = vsHasCol($db, 'workshop_jobs', 'booking_id');
    $hasJQ = vsHasCol($db, 'workshop_jobs', 'quick_assessment_id');
    $jobs  = [];
    try {
        $where = ['j.id IN (' . vsIn(array_keys($by['job'])) . ')', "j.car_id IN ($wc)",
                  'j.assessment_id IN (' . vsIn(array_keys($by['ca'])) . ')'];
        if ($hasJB) $where[] = 'j.booking_id IN (' . vsIn(array_keys($by['b'])) . ')';
        if ($hasJQ) $where[] = 'j.quick_assessment_id IN (' . vsIn(array_keys($by['qa'])) . ')';
        $jobs = $db->query("SELECT j.id, j.job_number, j.car_id, j.status, j.start_date, j.end_date, j.assessment_id,
                                   " . ($hasJB ? 'j.booking_id' : 'NULL AS booking_id') . ",
                                   " . ($hasJQ ? 'j.quick_assessment_id' : 'NULL AS quick_assessment_id') . ",
                                   m.name AS mechanic
                              FROM workshop_jobs j LEFT JOIN mechanics m ON m.id = j.mechanic_id
                             WHERE " . implode(' OR ', $where) . "
                          ORDER BY j.id")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) { error_log('vsCollect jobs: ' . $e->getMessage()); }
    $jobKeys = [];
    foreach ($jobs as $r) {
        $keys = array_unique(array_merge(
            $keysOf($by['job'], $r['id']), $keysOf($by['b'], $r['booking_id']), $keysOf($by['qa'], $r['quick_assessment_id']),
            $keysOf($by['ca'], $r['assessment_id']), $keysOf($by['car'], $r['car_id'])));
        $jobKeys[(int)$r['id']] = $keys;
        foreach ($keys as $k) $out[$k]['jobs'][(int)$r['id']] = $r;
    }

    /* ── Job cards raised on the car and never tied to its booking ──────── */
    $orphans = [];
    foreach ($visits as $v) {
        if (!empty($v['booking']) && (int)($v['booking']['car_id'] ?? 0) > 0 && empty($v['whole_car']) && !$out[$v['key']]['jobs']) {
            $orphans[$v['key']] = $v['booking'];
        }
    }
    if ($orphans && $hasJB && vsHasCol($db, 'workshop_jobs', 'created_at')) {
        foreach (vsAdoptJobs($db, $orphans, $hasJQ) as $k => $rows) {
            foreach ($rows as $r) {
                $r['adopted'] = true;
                $out[$k]['jobs'][(int)$r['id']] = $r;
                $jobKeys[(int)$r['id']] = array_values(array_unique(array_merge($jobKeys[(int)$r['id']] ?? [], [$k])));
            }
        }
    }
    $J = vsIn(array_keys($jobKeys));

    /* ── Parts requests: only to find the LPOs raised from them ─────────── */
    $prKeys = [];
    try {
        $prCar = vsHasCol($db, 'parts_requests', 'car_id') ? " OR car_id IN ($wc)" : '';
        $rows  = $db->query("SELECT id, job_id" . ($prCar ? ', car_id' : ', NULL AS car_id') . " FROM parts_requests
                              WHERE job_id IN ($J)$prCar")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $prKeys[(int)$r['id']] = array_unique(array_merge($jobKeys[(int)$r['job_id']] ?? [], $keysOf($by['car'], $r['car_id'])));
        }
    } catch (\Throwable $e) { error_log('vsCollect parts requests: ' . $e->getMessage()); }

    /* ── Quotations ─────────────────────────────────────────────────────── */
    $qKeys = [];
    try {
        $rows = $db->query("SELECT id, quotation_number, job_id, car_id, date, status, subtotal, tax_amount, total
                              FROM quotations
                             WHERE job_id IN ($J) OR id IN (" . vsIn(array_keys($by['quote'])) . ") OR car_id IN ($wc)
                          ORDER BY date, id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $keys = array_unique(array_merge($jobKeys[(int)$r['job_id']] ?? [], $keysOf($by['quote'], $r['id']), $keysOf($by['car'], $r['car_id'])));
            $qKeys[(int)$r['id']] = $keys;
            foreach ($keys as $k) $out[$k]['quotations'][(int)$r['id']] = $r;
        }
    } catch (\Throwable $e) { error_log('vsCollect quotations: ' . $e->getMessage()); }
    $Q = vsIn(array_keys($qKeys));

    /* ── LPOs: the expenses ─────────────────────────────────────────────── */
    try {
        $hasLQ = vsHasCol($db, 'lpo', 'quotation_id');
        $hasLP = vsHasCol($db, 'lpo', 'parts_request_id');
        $hasPd = vsHasCol($db, 'lpo', 'amount_paid');
        $where = ["l.job_id IN ($J)"];
        if ($hasLQ) $where[] = "l.quotation_id IN ($Q)";
        if ($hasLP) $where[] = 'l.parts_request_id IN (' . vsIn(array_keys($prKeys)) . ')';
        $rows = $db->query("SELECT l.id, l.lpo_number, l.job_id, l.date, l.status, l.subtotal, l.tax_amount, l.total,
                                   " . ($hasLQ ? 'l.quotation_id' : 'NULL AS quotation_id') . ",
                                   " . ($hasLP ? 'l.parts_request_id' : 'NULL AS parts_request_id') . ",
                                   " . ($hasPd ? 'l.amount_paid' : '0 AS amount_paid') . ",
                                   COALESCE(NULLIF(s.name, ''), 'Supplier not recorded') AS supplier
                              FROM lpo l LEFT JOIN suppliers s ON s.id = l.supplier_id
                             WHERE (" . implode(' OR ', $where) . ") AND l.status <> 'cancelled'
                          ORDER BY l.date, l.id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $keys = array_unique(array_merge($jobKeys[(int)$r['job_id']] ?? [], $qKeys[(int)$r['quotation_id']] ?? [],
                                             $prKeys[(int)$r['parts_request_id']] ?? []));
            foreach ($keys as $k) $out[$k]['lpos'][(int)$r['id']] = $r;
        }
    } catch (\Throwable $e) { error_log('vsCollect lpo: ' . $e->getMessage()); }

    /* ── Invoices: the income ───────────────────────────────────────────── */
    try {
        $rows = $db->query("SELECT id, invoice_number, job_id, quotation_id, car_id, date, due_date, status,
                                   subtotal, discount, tax_amount, total, amount_paid
                              FROM invoices
                             WHERE (job_id IN ($J) OR quotation_id IN ($Q) OR id IN (" . vsIn(array_keys($by['inv'])) . ") OR car_id IN ($wc))
                               AND status <> 'cancelled'
                          ORDER BY date, id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $keys = array_unique(array_merge($jobKeys[(int)$r['job_id']] ?? [], $qKeys[(int)$r['quotation_id']] ?? [],
                                             $keysOf($by['inv'], $r['id']), $keysOf($by['car'], $r['car_id'])));
            foreach ($keys as $k) $out[$k]['invoices'][(int)$r['id']] = $r;
        }
    } catch (\Throwable $e) { error_log('vsCollect invoices: ' . $e->getMessage()); }

    /* ── The figures, and where the visit has got to ────────────────────── */
    $S = vsStatuses();
    foreach ($out as $k => &$o) {
        foreach (['cs', 'assessments', 'jobs', 'quotations', 'lpos', 'invoices'] as $part) $o[$part] = array_values($o[$part]);
        $t = ['income' => 0.0, 'income_net' => 0.0, 'collected' => 0.0, 'expense' => 0.0, 'expense_net' => 0.0,
              'lpo_paid' => 0.0, 'quoted' => 0.0];
        foreach ($o['invoices'] as $i) {
            $t['income']     += (float)$i['total'];
            $t['income_net'] += (float)$i['total'] - (float)$i['tax_amount'];
            $t['collected']  += min((float)$i['amount_paid'], (float)$i['total']);
        }
        foreach ($o['lpos'] as $l) {
            $t['expense']     += (float)$l['total'];
            $t['expense_net'] += (float)$l['total'] - (float)$l['tax_amount'];
            $t['lpo_paid']    += (float)$l['amount_paid'];
        }
        foreach ($o['quotations'] as $q) if (!in_array($q['status'], ['rejected', 'cancelled'], true)) $t['quoted'] += (float)$q['total'];
        $t['balance']    = max(0.0, $t['income'] - $t['collected']);
        $t['profit']     = $t['income'] - $t['expense'];
        $t['profit_net'] = $t['income_net'] - $t['expense_net'];
        $t['margin']     = $t['income'] > 0 ? $t['profit'] / $t['income'] : null;
        $o['t'] = $t;

        $jobDone = (bool)array_filter($o['jobs'], static fn($j) => $j['status'] === 'completed');
        $lpoIn   = (bool)array_filter($o['lpos'], static fn($l) => in_array($l['status'], ['received', 'partial'], true));
        $st = match (true) {
            (bool)$o['invoices']       => $t['balance'] < 0.5 ? 'complete' : 'balance',
            $jobDone || $lpoIn         => 'awaiting',
            (bool)$o['quotations']     => 'quoted',
            (bool)$o['jobs']           => 'workshop',
            (bool)$o['cs'] || (bool)$o['assessments'] => 'assessed',
            default                    => 'booked',
        };
        $o['status'] = ['key' => $st, 'label' => $S[$st][0], 'tone' => $S[$st][1]];
    }
    unset($o);
    return $out;
}

/**
 * The visit a request points at: ?booking_id=, ?cs_id= (or quick_assessment_id),
 * ?job_id=, ?parts_request_id=, ?quotation_id=, ?invoice_id= or ?car_id=, the
 * first one present winning. Each is followed up to the booking it belongs to,
 * so the summary opened from an invoice is the summary of the whole visit.
 */
function vsResolve(PDO $db, array $q): ?array
{
    vsEnsure($db);
    $one = static function (string $sql, int $id) use ($db): ?array {
        if ($id <= 0) return null;
        try { $st = $db->prepare($sql); $st->execute([$id]); return $st->fetch(PDO::FETCH_ASSOC) ?: null; }
        catch (\Throwable $_) { return null; }
    };
    $booking = static fn(int $id): ?array => $one("SELECT * FROM service_bookings WHERE id = ?", $id);

    $fromCs = static function (int $id) use ($one, $booking): ?array {
        $qa = $one("SELECT id, car_id, service_booking_id FROM quick_assessments WHERE id = ?", $id);
        if (!$qa) return null;
        if ($qa['service_booking_id'] && ($b = $booking((int)$qa['service_booking_id']))) {
            $v = vsBookingVisit($b);
        } else {
            $v = vsBlank('cs' . (int)$qa['id'], (int)$qa['car_id']);
        }
        $v['qa_ids'][] = (int)$qa['id'];
        return $v;
    };
    $fromJob = static function (int $id) use ($one, $booking, $fromCs, $db): ?array {
        $cols = 'id, car_id' . (vsHasCol($db, 'workshop_jobs', 'booking_id') ? ', booking_id' : ', NULL AS booking_id')
              . (vsHasCol($db, 'workshop_jobs', 'quick_assessment_id') ? ', quick_assessment_id' : ', NULL AS quick_assessment_id');
        $j = $one("SELECT $cols FROM workshop_jobs WHERE id = ?", $id);
        if (!$j) return null;
        if ($j['booking_id'] && ($b = $booking((int)$j['booking_id']))) $v = vsBookingVisit($b);
        elseif ($j['quick_assessment_id'] && ($v = $fromCs((int)$j['quick_assessment_id']))) { /* the CS's visit */ }
        else $v = vsBlank('j' . (int)$j['id'], (int)$j['car_id']);
        $v['job_ids'][] = (int)$j['id'];
        if (!$v['car_id']) $v['car_id'] = (int)$j['car_id'];
        return $v;
    };
    $fromQuote = static function (int $id) use ($one, $fromJob): ?array {
        $qt = $one("SELECT id, job_id, car_id FROM quotations WHERE id = ?", $id);
        if (!$qt) return null;
        $v = $qt['job_id'] ? $fromJob((int)$qt['job_id']) : null;
        $v ??= vsBlank('q' . (int)$qt['id'], (int)$qt['car_id']);
        $v['quotation_ids'][] = (int)$qt['id'];
        return $v;
    };

    if ($b = $booking((int)($q['booking_id'] ?? 0))) return vsBookingVisit($b);
    $cs = (int)($q['cs_id'] ?? $q['quick_assessment_id'] ?? 0);
    if ($cs && ($v = $fromCs($cs))) return $v;
    if (($id = (int)($q['job_id'] ?? 0)) && ($v = $fromJob($id))) return $v;
    if ($id = (int)($q['parts_request_id'] ?? 0)) {
        $pr = $one("SELECT id, job_id" . (vsHasCol($db, 'parts_requests', 'car_id') ? ', car_id' : ', NULL AS car_id') . " FROM parts_requests WHERE id = ?", $id);
        if ($pr && $pr['job_id'] && ($v = $fromJob((int)$pr['job_id']))) return $v;
        if ($pr && $pr['car_id']) $q['car_id'] = (int)$pr['car_id'];
    }
    if (($id = (int)($q['quotation_id'] ?? 0)) && ($v = $fromQuote($id))) return $v;
    if ($id = (int)($q['invoice_id'] ?? 0)) {
        $in = $one("SELECT id, job_id, quotation_id, car_id FROM invoices WHERE id = ?", $id);
        if ($in) {
            $v = ($in['job_id'] ? $fromJob((int)$in['job_id']) : null)
              ?? ($in['quotation_id'] ? $fromQuote((int)$in['quotation_id']) : null)
              ?? vsBlank('i' . (int)$in['id'], (int)$in['car_id']);
            $v['invoice_ids'][] = (int)$in['id'];
            return $v;
        }
    }
    if (($id = (int)($q['car_id'] ?? 0)) && $one("SELECT id FROM cars WHERE id = ?", $id)) {
        $v = vsBlank('c' . $id, $id);
        $v['whole_car'] = true;
        return $v;
    }
    return null;
}

/** The car, the customer and the references at the top of a summary. */
function vsHeader(PDO $db, array $visit, array $data): array
{
    $b   = $visit['booking'];
    $car = null;
    $carId = (int)($visit['car_id'] ?: ($data['jobs'][0]['car_id'] ?? 0) ?: ($data['invoices'][0]['car_id'] ?? 0));
    if ($carId) {
        try {
            $st = $db->prepare("SELECT id, make, model, year, color, registration_number, chassis_number, car_type FROM cars WHERE id = ?");
            $st->execute([$carId]);
            $car = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (\Throwable $_) {}
    }
    $party = wfResolveParty($db, [
        'client_id'  => (int)($b['client_id'] ?? 0),
        'booking_id' => (int)($b['id'] ?? 0),
        'job_id'     => (int)($data['jobs'][0]['id'] ?? 0),
        'car_id'     => $carId,
    ]);
    $make  = trim((string)($car['make'] ?? '') ?: (string)($b['car_make'] ?? ''));
    $model = trim((string)($car['model'] ?? '') ?: (string)($b['car_model'] ?? ''));
    $reg   = strtoupper(trim((string)($car['registration_number'] ?? '') ?: (string)($b['car_registration'] ?? '')));
    $cs    = $data['cs'][0] ?? null;

    // A reference for the document: the visit's own number, not a new one.
    $ref = $b ? 'VS-' . $b['booking_number']
         : ($cs ? 'VS-' . $cs['assessment_number']
         : (!empty($data['jobs']) ? 'VS-' . $data['jobs'][0]['job_number']
         : ($visit['whole_car'] ? 'VS-CAR-' . $carId : 'VS-' . strtoupper($visit['key']))));
    return [
        'car'       => $car,
        'car_id'    => $carId,
        'vehicle'   => trim(($car['year'] ?? '') . ' ' . $make . ' ' . $model),
        'reg'       => $reg,
        'chassis'   => (string)($car['chassis_number'] ?? ''),
        'colour'    => (string)($car['color'] ?? ''),
        'client'    => $party['name'] !== '' ? $party['name'] : (string)($b['client_name'] ?? ''),
        'phone'     => $party['phone'] !== '' ? $party['phone'] : (string)($b['client_phone'] ?? ''),
        'client_id' => (int)$party['client_id'],
        'booking'   => $b,
        'cs'        => $cs,
        'ref'       => $ref,
        'scope'     => $visit['whole_car'] ? 'Everything recorded on this vehicle'
                     : ($b ? 'Service booking ' . $b['booking_number'] : ($cs ? 'Walk-in, ' . $cs['assessment_number'] : 'This job')),
    ];
}

/** One car's summary, from a request. Null when the request names nothing found. */
function vsSummary(PDO $db, array $q): ?array
{
    $visit = vsResolve($db, $q);
    if (!$visit) return null;
    $data = vsCollect($db, [$visit])[$visit['key']];
    return ['visit' => $visit, 'data' => $data, 'head' => vsHeader($db, $visit, $data)];
}

/** The query string that reopens a visit's summary. */
function vsQuery(array $visit): string
{
    if ($visit['booking'])     return 'booking_id=' . (int)$visit['booking']['id'];
    if ($visit['whole_car'])   return 'car_id=' . (int)$visit['car_id'];
    if ($visit['qa_ids'])      return 'cs_id=' . (int)$visit['qa_ids'][0];
    if ($visit['job_ids'])     return 'job_id=' . (int)$visit['job_ids'][0];
    if ($visit['quotation_ids']) return 'quotation_id=' . (int)$visit['quotation_ids'][0];
    if ($visit['invoice_ids']) return 'invoice_id=' . (int)$visit['invoice_ids'][0];
    return 'car_id=' . (int)$visit['car_id'];
}

/** An invoice's standing on a given day: [label, tone]. */
function vsInvoiceStatus(array $i, string $today): array
{
    if ($i['status'] === 'paid') return ['Paid', 'good'];
    if (!empty($i['due_date']) && $i['due_date'] < $today) return ['Overdue', 'critical'];
    return $i['status'] === 'partial' ? ['Part-paid', 'warn'] : ['Unpaid', 'serious'];
}

/** "A, B" from one field of some rows, or a dash. */
function vsList(array $rows, string $k): string
{
    return $rows ? implode(', ', array_map(static fn($r) => (string)$r[$k], $rows)) : '-';
}

/**
 * One car's summary as a PDF file (includes/pdf_report.php and _reports.php
 * must be loaded): the masthead, the headline figures, the vehicle and the
 * visit, Expenses, Incomes and the Result, and what the figures mean.
 *
 * @param array $S     from vsSummary()
 * @param array $meta  company (rdCompany()), generated, author, logo (a file), today (Y-m-d)
 */
function vsPdf(array $S, array $meta): ReportPdf
{
    $V = $S['visit']; $D = $S['data']; $H = $S['head']; $t = $D['t']; $co = $meta['company'];
    $hasInv  = (bool)$D['invoices'];
    $money   = static fn(float $v): string => number_format($v, 2);
    $client  = $H['client'] !== '' ? $H['client'] : 'Walk-in client';
    $vehicle = $H['vehicle'] !== '' ? $H['vehicle'] : 'Vehicle';
    $profitLabel = $hasInv && $t['profit'] < 0 ? 'Loss' : 'Profit';
    $marginText  = $hasInv && $t['margin'] !== null ? 'margin ' . number_format($t['margin'] * 100, 1) . '%' : '';

    $pdf = new ReportPdf([
        'title'     => 'Vehicle Summary Report',
        'subtitle'  => $vehicle . ($H['reg'] !== '' ? '  ·  ' . $H['reg'] : '') . '  ·  ' . $client,
        'company'   => $co['name'],
        'contact'   => implode('  ·  ', array_filter([implode(', ', $co['addr']), $co['phone'], $co['email'],
                                                      $co['pin'] !== '' ? 'PIN ' . $co['pin'] : ''])),
        'generated' => (string)$meta['generated'],
        'author'    => (string)$meta['author'],
        'footer'    => $co['name'] . '  ·  Vehicle Summary Report  ·  ' . $H['ref'] . '  ·  Confidential',
        'logo'      => (string)$meta['logo'],
        'landscape' => false,
    ]);
    $pdf->kpis([
        ['label' => 'Income', 'value' => 'KES ' . number_format($t['income']), 'note' => wkrPlural(count($D['invoices']), 'invoice'), 'tone' => 'good'],
        ['label' => 'Expenses', 'value' => 'KES ' . number_format($t['expense']), 'note' => wkrPlural(count($D['lpos']), 'LPO'), 'tone' => 'serious'],
        ['label' => $profitLabel, 'value' => $hasInv ? 'KES ' . number_format($t['profit']) : '-',
         'note' => $hasInv ? $marginText : 'not yet invoiced',
         'tone' => !$hasInv ? 'mute' : ($t['profit'] < 0 ? 'critical' : 'accent')],
        ['label' => 'Balance due', 'value' => 'KES ' . number_format($t['balance']), 'note' => 'KES ' . number_format($t['collected']) . ' collected',
         'tone' => $t['balance'] > 0.5 ? 'warn' : 'good'],
    ]);
    $bookedOn = $H['booking'] ? date('j M Y', strtotime((string)($H['booking']['booking_date'] ?: $H['booking']['created_at']))) : '';
    $pdf->group([
        ['title' => 'The vehicle', 'span' => 1,
         'cols' => [['label' => 'Detail', 'w' => 1, 'align' => 'L'], ['label' => '', 'w' => 2.2, 'align' => 'L']],
         'rows' => [['Vehicle', $vehicle], ['Registration', $H['reg'] ?: '-'], ['Chassis', $H['chassis'] ?: '-'],
                    ['Colour', $H['colour'] ?: '-'], ['Reference', $H['ref']]]],
        ['title' => 'The visit', 'span' => 1.2,
         'cols' => [['label' => 'Detail', 'w' => 1, 'align' => 'L'], ['label' => '', 'w' => 2.4, 'align' => 'L']],
         'rows' => [['Client', $client . ($H['phone'] !== '' ? '  ·  ' . $H['phone'] : '')],
                    ['Booking', $H['booking'] ? $H['booking']['booking_number'] . '  ·  ' . $bookedOn : $H['scope']],
                    ['CS', vsList($D['cs'], 'assessment_number')], ['Job card', vsList($D['jobs'], 'job_number')],
                    ['Status', ['t' => $D['status']['label'], 'tone' => $D['status']['tone']]]]],
    ]);
    $expRows = [];
    foreach ($D['lpos'] as $l) {
        [$sl, $st] = wkrLpoStatus((string)$l['status']);
        $expRows[] = [(string)$l['lpo_number'], (string)$l['supplier'], date('j M Y', strtotime((string)$l['date'])),
                      ['t' => $sl, 'tone' => $st], $money((float)$l['total'])];
    }
    $pdf->table(['title' => 'Expenses', 'aside' => 'LPOs raised for this car, VAT included',
                 'cols' => [['label' => 'LPO No.', 'w' => 1.3], ['label' => 'Supplier', 'w' => 3], ['label' => 'Date', 'w' => 1.2],
                            ['label' => 'Status', 'w' => 1.3], ['label' => 'Amount (KES)', 'w' => 1.6, 'align' => 'R']],
                 'rows' => $expRows, 'empty' => 'No LPO has been raised for this car.',
                 'total' => ['Total expenses', '', '', '', $money($t['expense'])]]);
    $incRows = [];
    foreach ($D['invoices'] as $i) {
        [$il, $it] = vsInvoiceStatus($i, (string)$meta['today']);
        $incRows[] = [(string)$i['invoice_number'], date('j M Y', strtotime((string)$i['date'])), ['t' => $il, 'tone' => $it],
                      $money((float)$i['amount_paid']), $money((float)$i['total'])];
    }
    $pdf->table(['title' => 'Incomes', 'aside' => 'invoices raised for this car, VAT included',
                 'cols' => [['label' => 'Invoice No.', 'w' => 1.4], ['label' => 'Date', 'w' => 1.2], ['label' => 'Status', 'w' => 1.3],
                            ['label' => 'Paid (KES)', 'w' => 1.6, 'align' => 'R'], ['label' => 'Amount (KES)', 'w' => 1.6, 'align' => 'R']],
                 'rows' => $incRows, 'empty' => 'No invoice has been raised for this car yet.',
                 'total' => ['Total income', '', '', $money($t['collected']), $money($t['income'])]]);
    $pdf->table(['title' => 'Result', 'aside' => 'income less expenses',
                 'cols' => [['label' => '', 'w' => 3], ['label' => 'Incl. VAT (KES)', 'w' => 1.6, 'align' => 'R'],
                            ['label' => 'Net of VAT (KES)', 'w' => 1.6, 'align' => 'R']],
                 'rows' => [['Income', $money($t['income']), $money($t['income_net'])],
                            ['Expenses', $money($t['expense']), $money($t['expense_net'])]],
                 'total' => [$profitLabel . ($marginText !== '' ? '  (' . $marginText . ')' : ($hasInv ? '' : '  (not yet invoiced)')),
                             $money($t['profit']), $money($t['profit_net'])]]);
    $pdf->section('About these figures');
    $pdf->note('•  Expenses are the LPOs raised for this ' . ($V['whole_car'] ? 'vehicle' : 'visit') . "'s job cards, quotations and parts requests; income is the invoices raised for them. Cancelled LPOs and invoices are not counted.");
    $pdf->note('•  Amounts are document totals including VAT, as printed on the documents; the Result also gives them net of VAT.');
    if ($D['quotations']) {
        $pdf->note('•  Quoted: ' . vsList($D['quotations'], 'quotation_number') . ', KES ' . number_format($t['quoted'], 2) . '. Quotations are not income until invoiced.');
    }
    return $pdf;
}

/** The file name a summary's PDF downloads as. */
function vsPdfName(array $H): string
{
    return trim(preg_replace('/[^\pL\pN\s\-\.()&,]+/u', '', 'Vehicle Summary ' . $H['ref'] . ' ' . $H['reg']) ?? 'Vehicle Summary') . '.pdf';
}

/** Who may see the summaries: the workshop, and only those who may see its money. */
function vsCanSee(): bool
{
    return canAccess('jobs') && canAccess('invoices');
}

/* ────────────────────────────────────────────────────────────────────────────
   Every CS car booked in a period: the Workshop Reports' Vehicle Summaries
   ──────────────────────────────────────────────────────────────────────────── */

/**
 * One row per CS car booked in the period, in the shape the workshop reports
 * share (see _reports.php), so the page, the Excel workbook and the PDF all
 * come from it.
 *
 * A CS car is a customer's car: a service booking in the period (by its
 * booking date) that is not cancelled and is not one of the company's own
 * cars (stock or trade-in, billed as Internal Service), and a CS assessment
 * made with no booking (a walk-in), by its assessment date.
 */
function vsRegisterReport(PDO $db, array $p): array
{
    vsEnsure($db);
    $visits = []; $rowsMeta = [];
    $internalN = 0;

    $st = $db->prepare("SELECT sb.*, c.car_type, c.make AS c_make, c.model AS c_model, c.year AS c_year,
                               c.registration_number AS c_reg, cl.name AS cl_name
                          FROM service_bookings sb
                     LEFT JOIN cars c     ON c.id  = sb.car_id
                     LEFT JOIN clients cl ON cl.id = sb.client_id
                         WHERE COALESCE(sb.booking_date, DATE(sb.created_at)) BETWEEN ? AND ?
                           AND sb.status <> 'cancelled'
                      ORDER BY COALESCE(sb.booking_date, DATE(sb.created_at)), sb.id");
    $st->execute([$p['from'], $p['to']]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $internal = in_array((string)$b['car_type'], ['inventory', 'trade_in'], true)
                 || stripos((string)($b['cl_name'] ?: $b['client_name']), 'mascardi') !== false;
        if ($internal) { $internalN++; continue; }
        $v = vsBookingVisit($b);
        $visits[$v['key']] = $v;
        $rowsMeta[$v['key']] = [
            'ref' => (string)$b['booking_number'], 'date' => $b['booking_date'] ?: substr((string)$b['created_at'], 0, 10),
            'client' => (string)($b['cl_name'] ?: $b['client_name']),
            'vehicle' => trim(($b['c_year'] ? $b['c_year'] . ' ' : '') . ($b['c_make'] ?: $b['car_make']) . ' ' . ($b['c_model'] ?: $b['car_model'])),
            'reg' => strtoupper(trim((string)($b['c_reg'] ?: $b['car_registration']))),
            'service' => (string)$b['service_type'],
        ];
    }

    // Walk-ins: a CS with no booking behind it.
    try {
        $st = $db->prepare("SELECT qa.*, c.car_type, c.make AS c_make, c.model AS c_model, c.year AS c_year, c.registration_number AS c_reg
                              FROM quick_assessments qa
                         LEFT JOIN service_bookings sb ON sb.id = qa.service_booking_id
                         LEFT JOIN cars c ON c.id = qa.car_id
                             WHERE qa.desk = 'cs' AND sb.id IS NULL AND qa.assessment_date BETWEEN ? AND ?
                          ORDER BY qa.assessment_date, qa.id");
        $st->execute([$p['from'], $p['to']]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $qa) {
            if (in_array((string)$qa['car_type'], ['inventory', 'trade_in'], true)) { $internalN++; continue; }
            $v = vsBlank('cs' . (int)$qa['id'], (int)$qa['car_id']);
            $v['qa_ids'] = [(int)$qa['id']];
            $visits[$v['key']] = $v;
            $year = (string)($qa['c_year'] ?: $qa['car_year']);
            $rowsMeta[$v['key']] = [
                'ref' => (string)$qa['assessment_number'], 'date' => $qa['assessment_date'],
                'client' => (string)$qa['client_name'],
                'vehicle' => trim(($year !== '' ? $year . ' ' : '') . ($qa['c_make'] ?: $qa['car_make']) . ' ' . ($qa['c_model'] ?: $qa['car_model'])),
                'reg' => strtoupper(trim((string)($qa['c_reg'] ?: $qa['car_registration']))),
                'service' => 'Walk-in (no booking)',
            ];
        }
    } catch (\Throwable $e) { error_log('vsRegisterReport walk-ins: ' . $e->getMessage()); }

    // One register in date order, walk-ins among the bookings.
    uksort($visits, static fn($a, $b) => [(string)$rowsMeta[$a]['date'], $rowsMeta[$a]['ref']] <=> [(string)$rowsMeta[$b]['date'], $rowsMeta[$b]['ref']]);
    $data = vsCollect($db, array_values($visits));

    $T = ['income' => 0.0, 'income_net' => 0.0, 'collected' => 0.0, 'balance' => 0.0, 'expense' => 0.0,
          'expense_net' => 0.0, 'profit' => 0.0, 'profit_net' => 0.0];
    $statusN = array_fill_keys(array_keys(vsStatuses()), ['n' => 0, 'income' => 0.0, 'expense' => 0.0, 'profit' => 0.0]);
    $months  = wkrMonthBuckets($p, ['n' => 0, 'income' => 0.0, 'expense' => 0.0, 'profit' => 0.0]);
    $rows = []; $hrefs = []; $nInvoiced = 0; $nLoss = 0;
    $i = 0;
    foreach ($visits as $k => $v) {
        $d = $data[$k]; $t = $d['t']; $m = $rowsMeta[$k];
        foreach ($T as $f => $_) $T[$f] += $t[$f];
        if ($d['invoices']) $nInvoiced++;
        if ($d['invoices'] && $t['profit'] < 0) $nLoss++;
        $sk = $d['status']['key'];
        $statusN[$sk]['n']++; $statusN[$sk]['income'] += $t['income']; $statusN[$sk]['expense'] += $t['expense']; $statusN[$sk]['profit'] += $t['profit'];
        $mk = substr((string)$m['date'], 0, 7);
        if (isset($months[$mk])) { $months[$mk]['n']++; $months[$mk]['income'] += $t['income']; $months[$mk]['expense'] += $t['expense']; $months[$mk]['profit'] += $t['profit']; }

        $rows[] = [
            $m['ref'],
            $m['date'],
            $m['client'] !== '' ? $m['client'] : 'Walk-in client',
            $m['vehicle'] !== '' ? $m['vehicle'] : '—',
            $m['reg'],
            implode(', ', array_map(static fn($x) => $x['assessment_number'], $d['cs'])),
            implode(', ', array_map(static fn($x) => $x['job_number'], $d['jobs'])),
            count($d['lpos']),
            $t['expense'],
            implode(', ', array_map(static fn($x) => $x['invoice_number'], $d['invoices'])),
            $t['income'],
            $t['collected'],
            $t['balance'],
            $d['invoices'] ? $t['profit'] : null,
            $t['margin'],
            ['t' => $d['status']['label'], 'tone' => $d['status']['tone']],
        ];
        $hrefs[$i++] = BASE_URL . '/modules/workshop/vehicle_summary.php?' . vsQuery($v);
    }
    $n = count($rows);
    $margin = $T['income'] > 0 ? $T['profit'] / $T['income'] : null;

    $kpis = [
        ['label' => 'CS cars booked', 'value' => $n, 'type' => 'int',
         'note' => wkrPlural($nInvoiced, 'car') . ' invoiced', 'tone' => 'accent'],
        ['label' => 'Income (invoiced)', 'value' => $T['income'], 'type' => 'money',
         'note' => 'KES ' . number_format($T['collected']) . ' collected', 'tone' => 'good'],
        ['label' => 'Expenses (LPOs)', 'value' => $T['expense'], 'type' => 'money',
         'note' => 'supplier orders for these cars', 'tone' => 'serious'],
        ['label' => 'Profit', 'value' => $T['profit'], 'type' => 'money',
         'note' => 'KES ' . number_format($T['profit_net']) . ' net of VAT', 'tone' => $T['profit'] < 0 ? 'critical' : 'good'],
        ['label' => 'Margin', 'value' => $margin, 'type' => 'pct',
         'note' => $nLoss ? wkrPlural($nLoss, 'car') . ' at a loss' : 'profit on income', 'tone' => $nLoss ? 'warn' : 'info'],
        ['label' => 'Balance due', 'value' => $T['balance'], 'type' => 'money',
         'note' => 'still owed on these invoices', 'tone' => $T['balance'] > 0 ? 'warn' : 'good'],
    ];

    $statusRows = [];
    foreach (vsStatuses() as $sk => [$label, $tone]) {
        $s = $statusN[$sk];
        if (!$s['n']) continue;
        $statusRows[] = [['t' => $label, 'tone' => $tone], $s['n'], $s['income'], $s['expense'], $s['profit']];
    }
    $monthRows = [];
    foreach ($months as $mm) {
        $monthRows[] = [$mm['label'], $mm['n'], $mm['income'], $mm['expense'], $mm['profit'],
                        $mm['income'] > 0 ? $mm['profit'] / $mm['income'] : null];
    }

    $groups = [[
        ['title' => 'Where the cars are', 'aside' => 'by status', 'span' => 1, 'min' => 420,
         'cols' => [['label' => 'Status', 'type' => 'chip', 'w' => 1.8],
                    ['label' => 'Cars', 'type' => 'int', 'w' => 0.8],
                    ['label' => 'Income (KES)', 'type' => 'money', 'w' => 1.6],
                    ['label' => 'Expenses (KES)', 'type' => 'money', 'w' => 1.6],
                    ['label' => 'Profit (KES)', 'type' => 'money', 'w' => 1.6]],
         'rows' => $statusRows,
         'total' => ['Total', $n, $T['income'], $T['expense'], $T['profit']],
         'empty' => 'No CS car was booked in this period.'],
        ['title' => 'By month', 'aside' => 'by booking date', 'span' => 1.2, 'min' => 460,
         'cols' => [['label' => 'Month', 'type' => 'text', 'w' => 1.4, 'wrap' => false],
                    ['label' => 'Cars', 'type' => 'int', 'w' => 0.8],
                    ['label' => 'Income (KES)', 'type' => 'money', 'w' => 1.6],
                    ['label' => 'Expenses (KES)', 'type' => 'money', 'w' => 1.6],
                    ['label' => 'Profit (KES)', 'type' => 'money', 'w' => 1.6],
                    ['label' => 'Margin', 'type' => 'pct', 'w' => 1]],
         'rows' => $monthRows,
         'total' => ['Total', $n, $T['income'], $T['expense'], $T['profit'], $margin]],
    ]];

    $register = [
        'title' => 'Vehicle summary of every CS car booked',
        'aside' => wkrPlural($n, 'car'),
        'cols'  => [
            ['label' => 'Booking / CS', 'type' => 'text',  'w' => 7,   'xw' => 15],
            ['label' => 'Date',         'type' => 'date',  'w' => 6,   'xw' => 12],
            ['label' => 'Client',       'type' => 'text',  'w' => 11,  'xw' => 24],
            ['label' => 'Vehicle',      'type' => 'text',  'w' => 11,  'xw' => 24, 'sub' => [4]],
            ['label' => 'Reg. No.',     'type' => 'text',  'w' => 6,   'xw' => 12, 'screen' => false],
            ['label' => 'CS',           'type' => 'text',  'w' => 6,   'xw' => 12, 'screen' => false],
            ['label' => 'Job card',     'type' => 'text',  'w' => 6.5, 'xw' => 14],
            ['label' => 'LPOs',         'type' => 'int',   'w' => 3.5, 'xw' => 7,  'sum' => true, 'screen' => false],
            ['label' => 'Expenses',     'type' => 'money', 'w' => 7.5, 'xw' => 15, 'sum' => true],
            ['label' => 'Invoice',      'type' => 'text',  'w' => 7,   'xw' => 15, 'screen' => false],
            ['label' => 'Income',       'type' => 'money', 'w' => 7.5, 'xw' => 15, 'sum' => true],
            ['label' => 'Collected',    'type' => 'money', 'w' => 7.5, 'xw' => 15, 'sum' => true, 'screen' => false],
            ['label' => 'Balance',      'type' => 'money', 'w' => 7,   'xw' => 15, 'sum' => true],
            ['label' => 'Profit',       'type' => 'money', 'w' => 7.5, 'xw' => 15, 'sum' => true],
            ['label' => 'Margin',       'type' => 'pct',   'w' => 5,   'xw' => 10],
            ['label' => 'Status',       'type' => 'chip',  'w' => 8,   'xw' => 20],
        ],
        'rows'  => $rows,
        'total' => ['Total', null, wkrPlural($n, 'car'), '', '', '', '', array_sum(array_column($rows, 7)), $T['expense'], '',
                    $T['income'], $T['collected'], $T['balance'], $T['profit'], $margin, ''],
        'hrefs' => $hrefs,
        'href_col' => 0,
        'empty' => 'No CS car was booked in this period.',
    ];

    return [
        'key'       => 'vehicles',
        'short'     => 'Vehicle Summaries',
        'title'     => 'Vehicle Summaries',
        'doc_title' => 'CS Vehicle Summary Report',
        'icon'      => 'fa-car-side',
        'blurb'     => 'Every CS car booked in the period, with what its LPOs cost, what was invoiced and the profit on it. Open a car for its own summary.',
        'period'    => $p,
        'kpis'      => $kpis,
        'groups'    => $groups,
        'register'  => $register,
        'notes'     => [
            'A CS car is a customer\'s car booked for service in the period (by booking date), or a CS assessment made without a booking (a walk-in). Cancelled bookings are left out'
            . ($internalN ? ', as are ' . wkrPlural($internalN, 'booking') . ' of the company\'s own cars (Internal Service).' : '.'),
            'Expenses are the LPOs raised for the car\'s job cards, quotations and parts requests; income is the invoices raised for them. Both are document totals including VAT; cancelled LPOs and invoices are not counted.',
            'Profit is income less expenses, shown once the car has been invoiced; margin is profit as a share of income. The figures net of VAT are on each car\'s own summary.',
            'Each figure belongs to the booking whose car it was raised for, whatever date the LPO or invoice carries.',
        ],
    ];
}

} // function_exists('vsCollect')
