<?php
/**
 * The client portal's data: everything a customer may see about themselves.
 *
 * One rule runs through every function here: the customer is identified by
 * the id in their own session ($_SESSION['_client']), and every query is
 * narrowed by it. Nothing takes an id from the address bar without checking
 * that it belongs to them.
 *
 * What belongs to a customer:
 *   · their cars: the ones on their record (client_id, service_client_id),
 *     the ones they bought (car_sales.client_id) and the one pinned to a
 *     purchase they have open (crm_leads.client_id, reserved / import order /
 *     delivered);
 *   · their purchases (those leads): the price, deposits, charges, balance and
 *     the delivery steps;
 *   · their finance (credit_agreements), service bookings and workshop jobs,
 *     assessments, invoices, quotations, payments of every kind, documents,
 *     cars they are selling with us (consignments) and notices.
 *
 * Every read tolerates a table that does not exist yet: the portal shows less,
 * it never breaks.
 */

if (!function_exists('cpRows')) {

require_once __DIR__ . '/auth.php';

/** All rows, or [] if anything goes wrong. */
function cpRows(PDO $db, string $sql, array $args = []): array
{
    try {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        error_log('client portal: ' . $e->getMessage());
        return [];
    }
}

/** One row, or null. */
function cpRow(PDO $db, string $sql, array $args = []): ?array
{
    $r = cpRows($db, $sql, $args);
    return $r[0] ?? null;
}

/** One value, or $default. */
function cpVal(PDO $db, string $sql, array $args = [], $default = 0)
{
    try {
        $st = $db->prepare($sql);
        $st->execute($args);
        $v = $st->fetchColumn();
        return $v === false || $v === null ? $default : $v;
    } catch (\Throwable $e) {
        return $default;
    }
}

/** "?,?,?" for an IN list; never empty (an empty list matches nothing). */
function cpIn(array $ids): string
{
    return $ids ? implode(',', array_fill(0, count($ids), '?')) : 'NULL';
}

function cpMoney($v): string
{
    return 'KES ' . number_format((float)$v);
}

function cpDate(?string $d, string $f = 'j M Y'): string
{
    return $d ? date($f, strtotime($d)) : '';
}

/** "2019 Toyota Prado". */
function cpCarName(array $r): string
{
    return trim(preg_replace('/\s+/', ' ', ((string)($r['year'] ?? '')) . ' ' . ($r['make'] ?? '') . ' ' . ($r['model'] ?? '')));
}

function cpFirstName(string $name): string
{
    $f = trim(explode(' ', trim($name))[0] ?? '');
    return $f !== '' ? $f : 'there';
}

function cpInitials(string $name): string
{
    $o = '';
    foreach (array_slice(preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 2) as $w) {
        $o .= mb_strtoupper(mb_substr($w, 0, 1));
    }
    return $o !== '' ? $o : '?';
}

/** A status chip: [label, tone] for the common states across the system. */
function cpStatus(string $s): array
{
    $map = [
        // bookings and jobs
        'pending'       => ['Received', 'amber'],
        'confirmed'     => ['Confirmed', 'sky'],
        'in_progress'   => ['In progress', 'violet'],
        'waiting_parts' => ['Waiting for parts', 'orange'],
        'on_hold'       => ['On hold', 'slate'],
        'completed'     => ['Completed', 'emerald'],
        'collected'     => ['Paid & collected', 'emerald'],
        'cancelled'     => ['Cancelled', 'slate'],
        // invoices and quotations
        'unpaid'        => ['Unpaid', 'rose'],
        'partial'       => ['Part paid', 'amber'],
        'paid'          => ['Paid', 'emerald'],
        'sent'          => ['Sent', 'sky'],
        'accepted'      => ['Accepted', 'emerald'],
        'rejected'      => ['Declined', 'slate'],
        'expired'       => ['Expired', 'slate'],
        'draft'         => ['Draft', 'slate'],
        // purchases
        'reserved'      => ['Reserved', 'violet'],
        'import_order'  => ['Import order', 'sky'],
        'delivered'     => ['Delivered', 'emerald'],
        // finance
        'active'        => ['Active', 'indigo'],
        'overdue'       => ['Overdue', 'rose'],
        'settled'       => ['Settled', 'emerald'],
        'defaulted'     => ['In arrears', 'rose'],
    ];
    return $map[$s] ?? [ucwords(str_replace('_', ' ', $s ?: 'Unknown')), 'slate'];
}

function cpChip(string $status, ?string $label = null): string
{
    [$lbl, $tone] = cpStatus($status);
    return '<span class="cp-chip t-' . $tone . '"><i class="d"></i>' . e($label ?? $lbl) . '</span>';
}

/* ── Who and what ──────────────────────────────────────────────────────── */
function cpClient(PDO $db, int $cid): array
{
    return cpRow($db, "SELECT * FROM clients WHERE id = ?", [$cid]) ?? ['id' => $cid, 'name' => clientAuth()['name'] ?? '', 'email' => '', 'phone' => ''];
}

/** The customer's purchases: their leads that became (or are becoming) a sale. */
function cpLeads(PDO $db, int $cid): array
{
    return cpRows($db, "SELECT l.*, u.name AS manager_name, u.phone AS manager_phone, u.email AS manager_email
                          FROM crm_leads l
                     LEFT JOIN users u ON u.id = l.assigned_to
                         WHERE l.client_id = ? AND l.stage IN ('reserved','import_order','delivered')
                      ORDER BY (l.stage = 'delivered') ASC, l.updated_at DESC, l.id DESC", [$cid]);
}

/** Every car that is the customer's, with what it is to them. */
function cpCars(PDO $db, int $cid): array
{
    $leads = cpLeads($db, $cid);
    $roles = [];   // car id => role
    foreach (cpRows($db, "SELECT id FROM cars WHERE client_id = ? OR service_client_id = ?", [$cid, $cid]) as $r) $roles[(int)$r['id']] = 'owned';
    foreach (cpRows($db, "SELECT car_id FROM car_sales WHERE client_id = ? AND (status IS NULL OR status <> 'cancelled')", [$cid]) as $r) $roles[(int)$r['car_id']] = 'bought';
    foreach ($leads as $l) {
        if (!empty($l['pinned_car_id'])) {
            $roles[(int)$l['pinned_car_id']] = $l['stage'] === 'delivered' ? 'bought' : ($l['stage'] === 'reserved' ? 'reserved' : 'ordered');
        }
    }
    if (!$roles) return [];
    $ids  = array_keys($roles);
    $cars = cpRows($db, "SELECT c.*, l.name AS location_name,
                                (SELECT file_path FROM car_images ci WHERE ci.car_id = c.id ORDER BY ci.is_primary DESC, ci.id ASC LIMIT 1) AS photo
                           FROM cars c LEFT JOIN locations l ON l.id = c.location_id
                          WHERE c.id IN (" . cpIn($ids) . ")
                       ORDER BY c.make, c.model", $ids);
    foreach ($cars as &$c) $c['role'] = $roles[(int)$c['id']] ?? 'owned';
    unset($c);
    return $cars;
}

function cpCarIds(PDO $db, int $cid): array
{
    return array_map(static fn($c) => (int)$c['id'], cpCars($db, $cid));
}

/** [label, tone, icon] for what a car is to the customer. */
function cpCarRole(string $role): array
{
    return match ($role) {
        'bought'   => ['Bought from us', 'emerald', 'fa-key'],
        'reserved' => ['Reserved for you', 'violet', 'fa-bookmark'],
        'ordered'  => ['On order', 'sky', 'fa-ship'],
        default    => ['Your car', 'indigo', 'fa-car'],
    };
}

function cpPhotoUrl(?string $p): string
{
    return $p ? BASE_URL . '/uploads/cars/' . rawurlencode($p) : '';
}

/* ── A purchase ────────────────────────────────────────────────────────── */
/**
 * The money and the journey of one purchase.
 * @return array{lead:array, car:?array, price:float, deposits:float, deposit_rows:array,
 *               balance:float, charges:array, charge_paid:float, charge_balance:float,
 *               steps:array, now:int}
 */
function cpPurchase(PDO $db, array $lead): array
{
    $out = ['lead' => $lead, 'car' => null, 'price' => (float)($lead['agreed_sale_price'] ?? 0),
            'deposits' => (float)($lead['deposit_amount'] ?? 0), 'deposit_rows' => [], 'balance' => 0.0,
            'charges' => [], 'charge_total' => 0.0, 'charge_paid' => 0.0, 'charge_balance' => 0.0,
            'steps' => [], 'now' => 0];
    if (!empty($lead['pinned_car_id'])) {
        $out['car'] = cpRow($db, "SELECT c.*, (SELECT file_path FROM car_images ci WHERE ci.car_id = c.id ORDER BY ci.is_primary DESC, ci.id ASC LIMIT 1) AS photo
                                     FROM cars c WHERE c.id = ?", [(int)$lead['pinned_car_id']]);
        if ($out['price'] <= 0 && $out['car']) {
            $out['price'] = (float)(($out['car']['offer_price'] ?? 0) > 0 ? $out['car']['offer_price'] : ($out['car']['asking_price'] ?? 0));
        }
    }
    // Deposits: the first one on the lead, and any added since.
    if ((float)($lead['deposit_amount'] ?? 0) > 0) {
        $out['deposit_rows'][] = ['date' => $lead['deposit_date'] ?? null, 'amount' => (float)$lead['deposit_amount'], 'what' => 'Reservation deposit'];
    }
    foreach (cpRows($db, "SELECT amount, deposit_date FROM crm_lead_deposits WHERE lead_id = ? AND voided_at IS NULL ORDER BY deposit_date, id", [(int)$lead['id']]) as $d) {
        $out['deposit_rows'][] = ['date' => $d['deposit_date'], 'amount' => (float)$d['amount'], 'what' => 'Further deposit'];
        $out['deposits'] += (float)$d['amount'];
    }
    $out['balance'] = max(0.0, $out['price'] - $out['deposits']);

    // Ancillary charges (registration, insurance...), on the car, paid separately.
    if (!empty($lead['pinned_car_id'])) {
        $out['charges'] = cpRows($db, "SELECT item, amount FROM car_charges WHERE car_id = ? ORDER BY id", [(int)$lead['pinned_car_id']]);
        foreach ($out['charges'] as $c) $out['charge_total'] += (float)$c['amount'];
        $out['charge_paid'] = (float)cpVal($db, "SELECT COALESCE(SUM(amount),0) FROM crm_lead_charge_payments WHERE lead_id = ? AND voided_at IS NULL", [(int)$lead['id']], 0);
        $out['charge_balance'] = max(0.0, $out['charge_total'] - $out['charge_paid']);
    }

    [$out['steps'], $out['now']] = cpDeliverySteps($db, $lead);
    return $out;
}

/**
 * The road from reserved to delivered, in the customer's words, read from the
 * delivery protocol the team works through.
 * @return array{0: array<int,array{label:string,sub:string,icon:string,state:string}>, 1:int}
 */
function cpDeliverySteps(PDO $db, array $lead): array
{
    $dp = cpRow($db, "SELECT * FROM crm_delivery_protocol WHERE lead_id = ?", [(int)$lead['id']]) ?? [];
    $delivered = ($lead['stage'] ?? '') === 'delivered' || !empty($dp['s6_approved_at']);
    $reserved  = $delivered || ($lead['stage'] ?? '') === 'reserved' || !empty($dp['s1_approved_at']);
    $defs = [
        ['Reserved',        'Your deposit holds the car',         'fa-bookmark',          $reserved],
        ['Preparation',     'Service and detailing',              'fa-screwdriver-wrench', $delivered || !empty($dp['s2_workshop_done_at'])],
        ['Registration',    'Payment and number plates',          'fa-id-card',            $delivered || !empty($dp['s3_completed_at'])],
        ['Final inspection','Pre-delivery checks',                'fa-clipboard-check',    $delivered || !empty($dp['s4_completed_at'])],
        ['Handover ready',  'Documents and items prepared',       'fa-box-open',           $delivered || !empty($dp['s5_confirmed_at'])],
        ['Delivered',       'Enjoy your new car',                 'fa-flag-checkered',     $delivered],
    ];
    $steps = []; $now = count($defs);
    foreach ($defs as $i => [$label, $sub, $icon, $done]) {
        if (!$done && $now === count($defs)) $now = $i;
        $steps[] = ['label' => $label, 'sub' => $sub, 'icon' => $icon, 'state' => $done ? 'done' : 'todo'];
    }
    if ($now < count($steps)) $steps[$now]['state'] = 'now';
    // An import order has not reached the yard: the journey starts at "on its way".
    if (($lead['stage'] ?? '') === 'import_order') {
        $steps[0] = ['label' => 'On order', 'sub' => 'Being shipped to us' . (!empty($lead['expected_arrival_date']) ? ', due ' . cpDate($lead['expected_arrival_date'], 'j M') : ''),
                     'icon' => 'fa-ship', 'state' => 'now'];
        $now = 0;
    }
    return [$steps, $now];
}

/* ── Finance ───────────────────────────────────────────────────────────── */
/** Credit agreements, each with its schedule, payments and figures. */
function cpCredit(PDO $db, int $cid): array
{
    $leadIds = array_map(static fn($l) => (int)$l['id'], cpLeads($db, $cid));
    $args = array_merge([$cid], $leadIds);
    $ags = cpRows($db, "SELECT a.*, c.make, c.model, c.year, c.registration_number
                          FROM credit_agreements a LEFT JOIN cars c ON c.id = a.car_id
                         WHERE a.client_id = ?" . ($leadIds ? " OR a.lead_id IN (" . cpIn($leadIds) . ")" : '') . "
                      ORDER BY a.agreement_date DESC, a.id DESC", $args);
    foreach ($ags as &$a) {
        $a['schedule'] = cpRows($db, "SELECT * FROM credit_installments WHERE agreement_id = ? ORDER BY seq", [(int)$a['id']]);
        $a['payments'] = cpRows($db, "SELECT * FROM credit_payments WHERE agreement_id = ? AND voided_at IS NULL ORDER BY paid_on DESC, id DESC", [(int)$a['id']]);
        $due = 0.0; $paid = 0.0; $over = 0.0; $overN = 0; $next = null;
        $today = (string)cpVal($db, "SELECT CURDATE()", [], date('Y-m-d'));
        foreach ($a['schedule'] as $s) {
            $amt = (float)$s['amount'] + (float)($s['penalty_charged'] ?? 0);
            $due += $amt; $paid += (float)$s['amount_paid'];
            $left = $amt - (float)$s['amount_paid'];
            if ($left > 0.009) {
                if ($s['due_date'] < $today) { $over += $left; $overN++; }
                elseif ($next === null) $next = $s + ['left' => $left];
            }
        }
        $a['due_total'] = $due; $a['paid_total'] = $paid; $a['balance'] = max(0.0, $due - $paid);
        $a['overdue'] = $over; $a['overdue_n'] = $overN; $a['next'] = $next;
        $a['pct'] = $due > 0 ? (int)round(min(100, $paid / $due * 100)) : 0;
    }
    unset($a);
    return $ags;
}

/* ── Service ───────────────────────────────────────────────────────────── */
/** Bookings with the workshop job behind each, newest first. */
function cpBookings(PDO $db, int $cid, ?int $carId = null, ?int $limit = null): array
{
    $args = [$cid];
    $carSql = '';
    if ($carId) { $carSql = ' AND sb.car_id = ?'; $args[] = $carId; }
    return cpRows($db, "SELECT sb.*, c.make, c.model, c.year, c.registration_number,
                               (SELECT wj.status FROM workshop_jobs wj
                                 LEFT JOIN quick_assessments qa ON qa.id = wj.quick_assessment_id
                                 WHERE wj.booking_id = sb.id OR qa.service_booking_id = sb.id
                                 ORDER BY wj.id DESC LIMIT 1) AS job_status,
                               (SELECT wj.job_number FROM workshop_jobs wj
                                 LEFT JOIN quick_assessments qa ON qa.id = wj.quick_assessment_id
                                 WHERE wj.booking_id = sb.id OR qa.service_booking_id = sb.id
                                 ORDER BY wj.id DESC LIMIT 1) AS job_number
                          FROM service_bookings sb
                     LEFT JOIN cars c ON c.id = sb.car_id
                         WHERE sb.client_id = ?$carSql
                      ORDER BY (sb.status IN ('completed','collected','cancelled')) ASC, sb.created_at DESC, sb.id DESC"
                      . ($limit ? ' LIMIT ' . (int)$limit : ''), $args);
}

/** The four steps a customer follows a booking through, as the workshop does
 *  (includes/booking_status.php): [label, icon]. */
function cpBookingSteps(): array
{
    return [['Booked', 'fa-calendar-check'], ['Accepted', 'fa-screwdriver-wrench'],
            ['Completed', 'fa-flag-checkered'], ['Paid & collected', 'fa-circle-check']];
}

/**
 * Where a booking stands, in those four steps:
 * booked → accepted (in the workshop) → completed (ready) → paid & collected.
 * The booking's own status leads; the job card fills in while it catches up.
 * @return array{0:int, 1:string, 2:string} step index, label, tone
 */
function cpBookingStage(array $b): array
{
    $bs = (string)($b['status'] ?? 'pending');
    $js = (string)($b['job_status'] ?? '');
    if ($bs === 'cancelled') return [-1, 'Cancelled', 'slate'];
    if ($bs === 'collected') return [3, 'Paid & collected', 'emerald'];
    if ($bs === 'completed' || $js === 'completed') return [2, 'Completed: ready for collection', 'teal'];
    if (in_array($bs, ['accepted', 'in_progress'], true) || in_array($js, ['in_progress', 'waiting_parts', 'on_hold'], true)) {
        return [1, match ($js) { 'waiting_parts' => 'Accepted: waiting for parts', 'on_hold' => 'Accepted: on hold', default => 'Accepted: in the workshop' }, 'violet'];
    }
    return [0, $bs === 'confirmed' ? 'Booked: confirmed' : 'Booked', 'amber'];
}

/** Still to come back to the customer: not cancelled or collected, and not a
 *  car finished more than a month ago. */
function cpBookingOpen(array $b): bool
{
    $bs = (string)($b['status'] ?? '');
    if (in_array($bs, ['cancelled', 'collected'], true)) return false;
    if ($bs === 'completed') {
        $at = (string)($b['completed_at'] ?? '') ?: (string)($b['updated_at'] ?? '');
        return $at !== '' && strtotime($at) >= strtotime('-30 days');
    }
    return true;
}

function cpAssessments(PDO $db, int $cid): array
{
    $carIds = cpCarIds($db, $cid);
    $args = array_merge([$cid, $cid], $carIds);
    return cpRows($db, "SELECT qa.*, c.make, c.model, c.year, c.registration_number
                          FROM quick_assessments qa
                     LEFT JOIN cars c ON c.id = qa.car_id
                     LEFT JOIN service_bookings sb ON sb.id = qa.service_booking_id
                         WHERE qa.client_id = ? OR sb.client_id = ?"
                         . ($carIds ? " OR qa.car_id IN (" . cpIn($carIds) . ")" : '') . "
                      ORDER BY qa.created_at DESC, qa.id DESC", $args);
}

/* ── Money ─────────────────────────────────────────────────────────────── */
function cpInvoices(PDO $db, int $cid): array
{
    return cpRows($db, "SELECT i.*, c.make, c.model, c.year, c.registration_number
                          FROM invoices i LEFT JOIN cars c ON c.id = i.car_id
                         WHERE i.client_id = ? AND i.status <> 'cancelled'
                      ORDER BY i.date DESC, i.id DESC", [$cid]);
}

function cpQuotations(PDO $db, int $cid): array
{
    return cpRows($db, "SELECT q.*, c.make, c.model, c.year, c.registration_number
                          FROM quotations q LEFT JOIN cars c ON c.id = q.car_id
                         WHERE q.client_id = ?
                      ORDER BY q.date DESC, q.id DESC", [$cid]);
}

/**
 * Every payment the customer has made, from every book that records one:
 * service payments, reservation deposits, charges and finance instalments.
 * @return array<int,array{date:string, amount:float, what:string, ref:string, method:string, tone:string, icon:string}>
 */
function cpPaymentsAll(PDO $db, int $cid): array
{
    $out = [];
    foreach (cpRows($db, "SELECT payment_date, amount, description, payment_number, payment_method, mpesa_code, reference_number
                            FROM payments WHERE client_id = ? AND (status IS NULL OR status NOT IN ('failed','cancelled','voided','pending'))", [$cid]) as $p) {
        $out[] = ['date' => (string)$p['payment_date'], 'amount' => (float)$p['amount'],
                  'what' => trim((string)$p['description']) ?: 'Payment', 'ref' => (string)($p['mpesa_code'] ?: $p['reference_number'] ?: $p['payment_number']),
                  'method' => (string)$p['payment_method'], 'tone' => 'emerald', 'icon' => 'fa-receipt'];
    }
    foreach (cpLeads($db, $cid) as $l) {
        $car = '';
        if (!empty($l['pinned_car_id'])) $car = cpCarName(cpRow($db, "SELECT year, make, model FROM cars WHERE id = ?", [(int)$l['pinned_car_id']]) ?? []);
        foreach (cpPurchase($db, $l)['deposit_rows'] as $d) {
            $out[] = ['date' => (string)$d['date'], 'amount' => (float)$d['amount'], 'what' => $d['what'] . ($car !== '' ? ' — ' . $car : ''),
                      'ref' => '', 'method' => '', 'tone' => 'violet', 'icon' => 'fa-bookmark'];
        }
        foreach (cpRows($db, "SELECT amount, paid_on, receipt_number, method FROM crm_lead_charge_payments WHERE lead_id = ? AND voided_at IS NULL", [(int)$l['id']]) as $c) {
            $out[] = ['date' => (string)$c['paid_on'], 'amount' => (float)$c['amount'], 'what' => 'Registration & charges' . ($car !== '' ? ' — ' . $car : ''),
                      'ref' => (string)$c['receipt_number'], 'method' => (string)$c['method'], 'tone' => 'sky', 'icon' => 'fa-id-card'];
        }
    }
    foreach (cpCredit($db, $cid) as $a) {
        foreach ($a['payments'] as $p) {
            $out[] = ['date' => (string)$p['paid_on'], 'amount' => (float)$p['amount'], 'what' => 'Finance instalment — ' . ($a['reference'] ?: cpCarName($a)),
                      'ref' => (string)$p['receipt_number'], 'method' => (string)$p['method'], 'tone' => 'indigo', 'icon' => 'fa-calendar-check'];
        }
    }
    usort($out, static fn($a, $b) => strcmp($b['date'], $a['date']));
    return $out;
}

/** What is owed on service invoices. */
function cpInvoiceBalance(PDO $db, int $cid): float
{
    return (float)cpVal($db, "SELECT COALESCE(SUM(total - amount_paid),0) FROM invoices
                               WHERE client_id = ? AND status IN ('unpaid','partial')", [$cid], 0);
}

/* ── Other ─────────────────────────────────────────────────────────────── */
function cpUnreadNotices(PDO $db, int $cid): int
{
    return (int)cpVal($db, "SELECT COUNT(*) FROM client_notices WHERE client_id = ? AND is_read = 0", [$cid], 0);
}

function cpConsignments(PDO $db, int $cid): array
{
    return cpRows($db, "SELECT k.*, c.make, c.model, c.year, c.registration_number,
                               (SELECT file_path FROM car_images ci WHERE ci.car_id = k.car_id ORDER BY ci.is_primary DESC, ci.id ASC LIMIT 1) AS photo
                          FROM consignments k LEFT JOIN cars c ON c.id = k.car_id
                         WHERE k.client_id = ? ORDER BY k.created_at DESC", [$cid]);
}

/** The person looking after the customer: whoever has their latest purchase. */
function cpManager(PDO $db, int $cid): ?array
{
    $m = cpRow($db, "SELECT u.name, u.phone, u.email FROM crm_leads l JOIN users u ON u.id = l.assigned_to
                      WHERE l.client_id = ? AND u.status = 'active' ORDER BY l.updated_at DESC LIMIT 1", [$cid]);
    return $m && trim((string)$m['name']) !== '' ? $m : null;
}

/** Whether customers can pay online by M-Pesa (Settings › M-Pesa filled in). */
function cpMpesaReady(): bool
{
    foreach (['mpesa_consumer_key', 'mpesa_consumer_secret', 'mpesa_shortcode', 'mpesa_passkey', 'mpesa_callback_url'] as $k) {
        if (trim((string)getSetting($k, '')) === '') return false;
    }
    return true;
}

/** What is left to pay on an invoice: the larger of what it says was paid and the confirmed payments on it. */
function cpInvoiceLeft(PDO $db, array $inv): float
{
    $paid = (float)cpVal($db, "SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id = ? AND (status IS NULL OR status IN ('','confirmed'))", [(int)$inv['id']], 0);
    return max(0.0, (float)$inv['total'] - max((float)$inv['amount_paid'], $paid));
}

/** A Kenyan mobile number as 2547XXXXXXXX / 2541XXXXXXXX, or ''. */
function cpMpesaPhone(string $raw): string
{
    $d = preg_replace('/\D+/', '', $raw);
    if (str_starts_with($d, '0')) $d = '254' . substr($d, 1);
    elseif (strlen($d) === 9 && ($d[0] === '7' || $d[0] === '1')) $d = '254' . $d;
    return preg_match('/^254[17]\d{8}$/', $d) ? $d : '';
}

/** The company's WhatsApp number as digits, or ''. */
function cpWhatsApp(): string
{
    $n = getSetting('whatsapp_number', '') ?: (companyContact()['phone'] ?? '') ?: getSetting('company_phone', '');
    $d = preg_replace('/\D+/', '', (string)$n);
    if (str_starts_with($d, '0')) $d = '254' . substr($d, 1);
    return $d;
}

/** Recent things that happened on the account, newest first. */
function cpTimeline(PDO $db, int $cid, int $limit = 8): array
{
    $t = [];
    foreach (cpBookings($db, $cid, null, 6) as $b) {
        [, $lbl, $tone] = cpBookingStage($b);
        $t[] = ['at' => (string)($b['updated_at'] ?? $b['created_at']), 'title' => 'Service booking ' . $b['booking_number'],
                'sub' => $lbl . (cpCarName($b) !== '' ? ' · ' . cpCarName($b) : ''), 'tone' => $tone, 'icon' => 'fa-calendar-check',
                'href' => BASE_URL . '/client/bookings.php#b' . (int)$b['id']];
    }
    foreach (array_slice(cpInvoices($db, $cid), 0, 5) as $i) {
        [$lbl, $tone] = cpStatus((string)$i['status']);
        $t[] = ['at' => (string)($i['date'] ?: $i['created_at']), 'title' => 'Invoice ' . $i['invoice_number'],
                'sub' => cpMoney($i['total']) . ' · ' . $lbl, 'tone' => $tone, 'icon' => 'fa-file-invoice', 'href' => BASE_URL . '/client/invoices.php'];
    }
    foreach (array_slice(cpPaymentsAll($db, $cid), 0, 5) as $p) {
        $t[] = ['at' => $p['date'], 'title' => 'Payment received ' . cpMoney($p['amount']), 'sub' => $p['what'],
                'tone' => 'emerald', 'icon' => 'fa-circle-check', 'href' => BASE_URL . '/client/invoices.php?tab=payments'];
    }
    foreach (cpRows($db, "SELECT subject, created_at FROM client_notices WHERE client_id = ? ORDER BY created_at DESC LIMIT 3", [$cid]) as $n) {
        $t[] = ['at' => (string)$n['created_at'], 'title' => (string)$n['subject'], 'sub' => 'Message from the team',
                'tone' => 'pink', 'icon' => 'fa-envelope', 'href' => BASE_URL . '/client/notices.php'];
    }
    usort($t, static fn($a, $b) => strcmp($b['at'], $a['at']));
    return array_slice($t, 0, $limit);
}

} // function_exists('cpRows')
