<?php
/**
 * Service booking status: where a booked car has got to.
 *
 *   Pending            booked; the car is not in the workshop yet
 *   Accepted           checked into the workshop
 *   Completed          out of the workshop: the work is done
 *   Paid & Collected   the visit's invoices are paid in full and the car has gone
 *   Cancelled          set by hand only, and never changed automatically
 *
 * The status follows the workshop's own records, so nobody has to remember to
 * change it:
 *
 *   Accepted          a job card for the booking is checked in (In Progress,
 *                     Waiting Parts or On Hold), or the car is checked into the
 *                     workshop from its job card, CS or assessment
 *   Completed         every job card for the booking is marked complete
 *   Paid & Collected  after that, the visit's invoices are paid in full
 *
 * "For the booking" is what the Vehicle Summary counts as the visit
 * (modules/workshop/_vehicle_summary.php, vsCollect): one definition, so the
 * booking's status and its summary cannot disagree.
 *
 * It moves when the records move: on the job card's Check In and Mark Complete,
 * on a job card being saved, on a car being checked in or out, on a payment
 * being recorded, confirmed, reversed or deleted, and whenever the bookings
 * list or a booking is opened (which is what brings older bookings up to date).
 *
 * Somebody can still set it by hand on the booking (status_source = 'manual').
 * The records then move it forward but never back behind what was set. A status
 * the records set (status_source = 'auto') follows them back too: a job card
 * reopened, a payment reversed.
 *
 * Stored values: pending, accepted, completed, collected, cancelled. Two older
 * values are still understood: 'confirmed' (confirmed with the client, still
 * Pending) and 'in_progress' (renamed to 'accepted' when the table is updated).
 */

if (!function_exists('bkStages')) {

/** The stages in order, with how each is shown. */
function bkStages(): array
{
    return [
        'pending'   => ['label' => 'Pending',          'tone' => 'warning', 'icon' => 'fa-clock',              'rank' => 0,
                        'hint'  => 'Booked. The car is not in the workshop yet.',
                        'moves' => 'Moves to Accepted when the car is checked in on its job card.'],
        'accepted'  => ['label' => 'Accepted',         'tone' => 'primary', 'icon' => 'fa-screwdriver-wrench', 'rank' => 1,
                        'hint'  => 'Checked into the workshop.',
                        'moves' => 'Moves to Completed when its job card is marked complete.'],
        'completed' => ['label' => 'Completed',        'tone' => 'info',    'icon' => 'fa-flag-checkered',     'rank' => 2,
                        'hint'  => 'Out of the workshop: the work is done.',
                        'moves' => 'Moves to Paid & Collected when the invoice is paid in full.'],
        'collected' => ['label' => 'Paid & Collected', 'tone' => 'success', 'icon' => 'fa-circle-check',       'rank' => 3,
                        'hint'  => 'Paid in full and collected.',
                        'moves' => ''],
        'cancelled' => ['label' => 'Cancelled',        'tone' => 'danger',  'icon' => 'fa-ban',                'rank' => -1,
                        'hint'  => 'Cancelled.',
                        'moves' => ''],
    ];
}

/** The stage a stored status value means. */
function bkStage(?string $status): string
{
    return match ((string)$status) {
        'accepted', 'in_progress' => 'accepted',
        'completed'               => 'completed',
        'collected'               => 'collected',
        'cancelled'               => 'cancelled',
        default                   => 'pending',      // pending, confirmed, empty
    };
}

/** A stage's display details, with its key. */
function bkMeta(?string $status): array
{
    $k = bkStage($status);
    return bkStages()[$k] + ['key' => $k];
}

function bkLabel(?string $status): string
{
    return bkMeta($status)['label'];
}

/** The status as a badge. */
function bkBadge(?string $status, string $class = ''): string
{
    $m = bkMeta($status);
    $title = $m['hint'] . ((string)$status === 'confirmed' ? ' Confirmed with the client.' : '');
    return '<span class="badge bg-' . $m['tone'] . ($class !== '' ? ' ' . $class : '') . '" title="' . e($title) . '">'
         . '<i class="fa ' . $m['icon'] . ' me-1" aria-hidden="true"></i>' . e($m['label']) . '</span>';
}

/** The stored values that mean a stage, for a filter. */
function bkValues(string $stage): array
{
    return match ($stage) {
        'pending'  => ['pending', 'confirmed'],
        'accepted' => ['accepted', 'in_progress'],
        default    => [$stage],
    };
}

/** Booked and not yet out of the workshop. */
function bkOpenValues(): array
{
    return ['pending', 'confirmed', 'accepted', 'in_progress'];
}

/** "'a','b'" for an IN () of fixed values. */
function bkSqlIn(array $values): string
{
    return implode(',', array_map(static fn($v) => "'" . preg_replace('/[^a-z_]/', '', (string)$v) . "'", $values));
}

/**
 * The status column takes the new values, and the columns that remember when
 * each stage was reached and who set it are there. Once per request; nothing is
 * changed where it is already so.
 */
function bkEnsure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    try {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') { $done = true; return; }
        if ($db->inTransaction()) return;          // ALTER would commit somebody else's work
        $done = true;
        $col = $db->query("SHOW COLUMNS FROM service_bookings LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
        $type = strtolower((string)($col['Type'] ?? ''));
        if (str_starts_with($type, 'enum') && !str_contains($type, "'collected'")) {
            $db->exec("ALTER TABLE service_bookings MODIFY COLUMN status
                       ENUM('pending','confirmed','accepted','in_progress','completed','collected','cancelled') NULL DEFAULT 'pending'");
            // The workshop's old word for a car it had taken in.
            $db->exec("UPDATE service_bookings SET status = 'accepted', updated_at = updated_at WHERE status = 'in_progress'");
        }
        $have = array_column($db->query("SHOW COLUMNS FROM service_bookings")->fetchAll(PDO::FETCH_ASSOC), 'Field');
        foreach (['status_source' => 'VARCHAR(10) NULL', 'accepted_at' => 'DATETIME NULL',
                  'completed_at'  => 'DATETIME NULL',    'collected_at' => 'DATETIME NULL'] as $c => $def) {
            if (!in_array($c, $have, true)) $db->exec("ALTER TABLE service_bookings ADD COLUMN `$c` $def");
        }
    } catch (\Throwable $e) {
        error_log('bkEnsure: ' . $e->getMessage());
    }
}

/**
 * Where the records say a booking has got to.
 *
 * @param array $b      the service_bookings row, with car_status (cars.status)
 * @param array $o      the visit from vsCollect()
 * @param array $paidOn invoice id => the date of its last payment
 * @return array stage, why (a sentence fragment), at (stage => date or null),
 *               jobs, owed, invoiced
 */
function bkDerive(array $b, array $o, array $paidOn = []): array
{
    $jobs    = array_values(array_filter($o['jobs'] ?? [], static fn($j) => ($j['status'] ?? '') !== 'cancelled'));
    $started = array_values(array_filter($jobs, static fn($j) => in_array($j['status'] ?? '', ['in_progress', 'waiting_parts', 'on_hold', 'completed'], true)));
    $done    = array_values(array_filter($jobs, static fn($j) => ($j['status'] ?? '') === 'completed'));
    $allDone = $jobs && count($done) === count($jobs);
    $engaged = $jobs || !empty($o['cs']) || !empty($o['assessments']);
    $inShop  = $engaged && ($b['car_status'] ?? '') === 'in_workshop';

    $invoices = $o['invoices'] ?? [];
    $owed = 0.0;
    $settled = (bool)$invoices;
    $lastPaid = null;
    foreach ($invoices as $i) {
        $left = (float)$i['total'] - (float)$i['amount_paid'];
        if (($i['status'] ?? '') !== 'paid' && $left >= 0.5) { $settled = false; $owed += $left; }
        $p = $paidOn[(int)$i['id']] ?? null;
        if ($p && (!$lastPaid || $p > $lastPaid)) $lastPaid = $p;
    }

    $nums = static fn(array $rows, string $col): string => implode(', ', array_filter(array_map(static fn($r) => (string)($r[$col] ?? ''), $rows)));
    $jobWord = static fn(array $rows): string => (count($rows) === 1 ? 'job card ' : 'job cards ') . $nums($rows, 'job_number');
    $dates = static function (array $rows, string $col): array {
        return array_values(array_filter(array_map(static fn($r) => substr((string)($r[$col] ?? ''), 0, 10), $rows),
            static fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && $d > '1971-01-01'));
    };
    $startDates = $dates($started, 'start_date');
    $endDates   = $dates($done, 'end_date');
    $at = [
        'accepted'  => $startDates ? min($startDates) : null,
        'completed' => $allDone && $endDates ? max($endDates) : null,
        'collected' => $lastPaid ? substr((string)$lastPaid, 0, 19) : null,
    ];

    if ($allDone && $settled) {
        $stage = 'collected';
        $why   = (count($invoices) === 1 ? 'invoice ' : 'invoices ') . $nums($invoices, 'invoice_number') . ' paid in full';
    } elseif ($allDone) {
        $stage = 'completed';
        $why   = $jobWord($jobs) . ' marked complete';
    } elseif ($started) {
        $stage = 'accepted';
        $why   = $jobWord($started) . ' checked in';
    } elseif ($inShop) {
        $stage = 'accepted';
        $why   = 'the car checked into the workshop';
    } else {
        $stage = 'pending';
        $why   = '';
    }
    return ['stage' => $stage, 'why' => $why, 'at' => $at, 'jobs' => $jobs,
            'owed' => $owed, 'invoiced' => (bool)$invoices, 'settled' => $settled];
}

/** The stage a booking should move to, or null to leave it as it is. */
function bkDecide(array $b, string $target): ?string
{
    $S = bkStages();
    $cur = bkStage($b['status'] ?? '');
    if ($cur === 'cancelled' || !isset($S[$target]) || $target === 'cancelled') return null;
    $rc = $S[$cur]['rank'];
    $rt = $S[$target]['rank'];
    if ($rt > $rc) return $target;
    if ($rt < $rc && ($b['status_source'] ?? '') === 'auto') return $target;
    return null;
}

/** The last payment date of each invoice of some visits. */
function bkPaidOn(PDO $db, array $collected): array
{
    $ids = [];
    foreach ($collected as $o) foreach ($o['invoices'] ?? [] as $i) $ids[] = (int)$i['id'];
    $ids = array_values(array_unique(array_filter($ids)));
    if (!$ids) return [];
    try {
        $rows = $db->query("SELECT invoice_id, MAX(payment_date) AS d FROM payments
                             WHERE invoice_id IN (" . implode(',', $ids) . ")
                               AND (status IS NULL OR status IN ('', 'confirmed'))
                          GROUP BY invoice_id")->fetchAll(PDO::FETCH_ASSOC);
        return array_column($rows, 'd', 'invoice_id');
    } catch (\Throwable $_) {
        return [];
    }
}

/**
 * The rows, with their cars' status and what the records say about each.
 * @return array booking id => ['row' => …, 'facts' => bkDerive() result]
 */
function bkFacts(PDO $db, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($v) => $v > 0)));
    if (!$ids) return [];
    require_once __DIR__ . '/../modules/workshop/_vehicle_summary.php';
    $rows = $db->query("SELECT sb.*, c.status AS car_status
                          FROM service_bookings sb LEFT JOIN cars c ON c.id = sb.car_id
                         WHERE sb.id IN (" . implode(',', $ids) . ")")->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $visits = [];
    foreach ($rows as $r) $visits[] = vsBookingVisit($r);
    $C = vsCollect($db, $visits);
    $paidOn = bkPaidOn($db, $C);
    $out = [];
    foreach ($rows as $r) {
        $o = $C['b' . (int)$r['id']] ?? null;
        if ($o === null) continue;
        $out[(int)$r['id']] = ['row' => $r, 'visit' => $o, 'facts' => bkDerive($r, $o, $paidOn)];
    }
    return $out;
}

/**
 * The SET clause and arguments that put a booking at a stage: the status, who
 * set it, and when each stage was reached (kept where already known; cleared for
 * stages it is no longer at).
 */
function bkSetClause(string $status, string $source, array $at = []): array
{
    $rank = bkMeta($status)['rank'];
    $set  = ['status = ?', 'status_source = ?', 'updated_at = NOW()'];
    $args = [$status, $source];
    foreach (['accepted' => 1, 'completed' => 2, 'collected' => 3] as $st => $r) {
        if ($rank < $r) {
            $set[] = "{$st}_at = NULL";
        } else {
            $set[]  = "{$st}_at = COALESCE({$st}_at, ?, NOW())";
            $args[] = $at[$st] ?? null;
        }
    }
    return [implode(', ', $set), $args];
}

/**
 * Bring bookings up to date with their records. Never throws: a status that
 * cannot be worked out is left as it was, and the work that called it goes on.
 *
 * @return array booking id => ['from' => status, 'to' => status, 'why' => text]
 */
function bkSync(PDO $db, array $ids, string $trigger = ''): array
{
    try {
        if ($db->inTransaction()) return [];
        bkEnsure($db);
        $changes = [];
        foreach (array_chunk(array_values(array_unique(array_filter(array_map('intval', $ids)))), 300) as $chunk) {
            foreach (bkFacts($db, $chunk) as $id => $F) {
                $b  = $F['row'];
                $d  = $F['facts'];
                $to = bkDecide($b, $d['stage']);
                if ($to === null) continue;
                [$set, $args] = bkSetClause($to, 'auto', $d['at']);
                $args[] = $id;
                $db->prepare("UPDATE service_bookings SET $set WHERE id = ?")->execute($args);
                $why = $d['why'] !== '' ? $d['why'] : 'no job card checked in';
                $changes[$id] = ['from' => (string)$b['status'], 'to' => $to, 'why' => $why];
                if (function_exists('logActivity')) {
                    logActivity('update', 'service_bookings', $id,
                        ($b['booking_number'] ?? ('Booking #' . $id)) . ' status ' . bkLabel($b['status']) . ' → ' . bkLabel($to)
                        . ' automatically: ' . $why . ($trigger !== '' ? ' (' . $trigger . ')' : ''));
                }
            }
        }
        return $changes;
    } catch (\Throwable $e) {
        error_log('bkSync: ' . $e->getMessage());
        return [];
    }
}

/** The bookings a job card belongs to, brought up to date. */
function bkSyncForJob(PDO $db, int $jobId, string $trigger = ''): array
{
    if ($jobId <= 0) return [];
    try {
        require_once __DIR__ . '/../modules/workshop/_vehicle_summary.php';
        vsEnsure($db);
        $cols = 'id, car_id'
              . (vsHasCol($db, 'workshop_jobs', 'booking_id') ? ', booking_id' : ', NULL AS booking_id')
              . (vsHasCol($db, 'workshop_jobs', 'quick_assessment_id') ? ', quick_assessment_id' : ', NULL AS quick_assessment_id')
              . ', assessment_id';
        $st = $db->prepare("SELECT $cols FROM workshop_jobs WHERE id = ?");
        $st->execute([$jobId]);
        $j = $st->fetch(PDO::FETCH_ASSOC);
        if (!$j) return [];
        $ids = [(int)$j['booking_id']];
        if ((int)$j['quick_assessment_id'] > 0) {
            $q = $db->prepare("SELECT service_booking_id FROM quick_assessments WHERE id = ?");
            $q->execute([(int)$j['quick_assessment_id']]);
            $ids[] = (int)$q->fetchColumn();
        }
        if ((int)$j['assessment_id'] > 0 && vsHasCol($db, 'car_assessments', 'booking_id')) {
            $q = $db->prepare("SELECT booking_id FROM car_assessments WHERE id = ?");
            $q->execute([(int)$j['assessment_id']]);
            $ids[] = (int)$q->fetchColumn();
        }
        // A job card raised on the car alone may still be its booking's (vsAdoptJobs).
        $ids = array_merge($ids, bkCarBookings($db, (int)$j['car_id']));
        return bkSync($db, $ids, $trigger);
    } catch (\Throwable $e) {
        error_log('bkSyncForJob: ' . $e->getMessage());
        return [];
    }
}

/** A car's recent bookings that are not cancelled. */
function bkCarBookings(PDO $db, int $carId): array
{
    if ($carId <= 0) return [];
    try {
        $st = $db->prepare("SELECT id FROM service_bookings
                             WHERE car_id = ? AND (status IS NULL OR status <> 'cancelled')
                          ORDER BY id DESC LIMIT 5");
        $st->execute([$carId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (\Throwable $_) {
        return [];
    }
}

/** A car's bookings, brought up to date (it was checked in or out). */
function bkSyncForCar(PDO $db, int $carId, string $trigger = ''): array
{
    return bkSync($db, bkCarBookings($db, $carId), $trigger);
}

/** The booking an invoice was raised for, brought up to date (a payment moved). */
function bkSyncForInvoice(PDO $db, int $invoiceId, string $trigger = ''): array
{
    if ($invoiceId <= 0) return [];
    try {
        $st = $db->prepare("SELECT i.car_id, i.job_id, q.job_id AS quote_job_id
                              FROM invoices i LEFT JOIN quotations q ON q.id = i.quotation_id
                             WHERE i.id = ?");
        $st->execute([$invoiceId]);
        $i = $st->fetch(PDO::FETCH_ASSOC);
        if (!$i) return [];
        $jobId = (int)($i['job_id'] ?: $i['quote_job_id']);
        if ($jobId > 0) return bkSyncForJob($db, $jobId, $trigger);
        return bkSyncForCar($db, (int)$i['car_id'], $trigger);
    } catch (\Throwable $e) {
        error_log('bkSyncForInvoice: ' . $e->getMessage());
        return [];
    }
}

/**
 * Every booking still on its way through the workshop, brought up to date:
 * what the bookings list runs before it is drawn. Bookings older than about
 * thirteen months are left as they are.
 *
 * @param int $every seconds to wait before doing it again for the same person (0: always)
 */
function bkSyncOpen(PDO $db, int $every = 0): array
{
    if ($every > 0 && session_status() === PHP_SESSION_ACTIVE
        && isset($_SESSION['bk_synced_at']) && time() - (int)$_SESSION['bk_synced_at'] < $every) {
        return [];
    }
    if (session_status() === PHP_SESSION_ACTIVE) $_SESSION['bk_synced_at'] = time();
    try {
        $st = $db->prepare("SELECT id FROM service_bookings
                             WHERE status IN (" . bkSqlIn(array_merge(bkOpenValues(), ['completed'])) . ")
                               AND COALESCE(booking_date, DATE(created_at)) >= ?");
        $st->execute([date('Y-m-d', strtotime('-400 days'))]);
        return bkSync($db, array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), 'bookings brought up to date');
    } catch (\Throwable $e) {
        error_log('bkSyncOpen: ' . $e->getMessage());
        return [];
    }
}

/**
 * Set a booking's status by hand. The records may still move it forward later;
 * they will not move it back behind this.
 */
function bkSetManual(PDO $db, int $id, string $status): bool
{
    if (!isset(bkStages()[$status]) && $status !== 'confirmed') return false;
    try {
        bkEnsure($db);
        [$set, $args] = bkSetClause($status, 'manual');
        $args[] = $id;
        $db->prepare("UPDATE service_bookings SET $set WHERE id = ?")->execute($args);
        return true;
    } catch (\Throwable $e) {
        error_log('bkSetManual: ' . $e->getMessage());
        return false;
    }
}

/** Hand the setting back to the records: the status follows them from now on. */
function bkFollowRecords(PDO $db, int $id): array
{
    try {
        bkEnsure($db);
        $db->prepare("UPDATE service_bookings SET status_source = 'auto' WHERE id = ? AND status <> 'cancelled'")->execute([$id]);
    } catch (\Throwable $e) {
        error_log('bkFollowRecords: ' . $e->getMessage());
        return [];
    }
    return bkSync($db, [$id], 'set to follow the records');
}

}
