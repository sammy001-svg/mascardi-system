<?php
/**
 * A client's whole account with the company, for the account page (view.php)
 * and the statement (statement.php).
 *
 * caAccount() gathers everything: their cars, bookings, quotations, invoices,
 * every receipt, their purchases and finance, and the money: what they have
 * spent with us and what they owe, account by account.
 *
 * caStatementLedgers() turns the money into statements for a period: one
 * ledger per account (service, each car purchase, its charges, each finance
 * plan) with an opening balance, the lines, a running balance and a closing
 * balance.
 *
 * Documents are matched the way the rest of the clients module matches them
 * (clientDocumentMatch: the client's id, or for older paperwork raised without
 * picking the client, the same name and the same phone or e-mail).
 *
 * The money model, so the account page and the statement always agree:
 *   service   invoiced vs paid on the invoices.
 *   vehicle   a car being bought: the agreed price vs the deposits paid. A car
 *             delivered without a finance plan is settled. A car on a finance
 *             plan moves what is left into the finance account.
 *   charges   registration, insurance and the like on a purchase, vs paid.
 *   finance   each plan's instalments vs what has been paid on it.
 * Spent = everything paid across them; owed = every balance added up.
 */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../client/includes/portal.php';

if (!function_exists('caAccount')) {

/** All rows, or [] if anything goes wrong. */
function caRows(PDO $db, string $sql, array $args = []): array
{
    return cpRows($db, $sql, $args);
}

/** A service payment that counts: confirmed (older rows carry no status). */
function caConfirmed(array $p): bool
{
    $s = (string)($p['status'] ?? '');
    return $s === '' || $s === 'confirmed';
}

/** Every car that is the client's, with what it is to them. */
function caCars(PDO $db, array $client, array $leads, array $sales, array $cons): array
{
    $id = (int)$client['id'];
    $roles = [];
    foreach (caRows($db, "SELECT id FROM cars WHERE client_id = ? OR service_client_id = ?", [$id, $id]) as $r) $roles[(int)$r['id']] = 'owned';
    foreach ($sales as $s) $roles[(int)$s['car_id']] = 'bought';
    foreach ($leads as $l) {
        if (empty($l['pinned_car_id'])) continue;
        $roles[(int)$l['pinned_car_id']] = $l['stage'] === 'delivered' ? 'bought' : ($l['stage'] === 'reserved' ? 'reserved' : 'ordered');
    }
    foreach ($cons as $k) if (!empty($k['car_id'])) $roles[(int)$k['car_id']] = $roles[(int)$k['car_id']] ?? 'selling';
    if (!$roles) return [];
    $ids = array_keys($roles);
    $cars = caRows($db, "SELECT c.*, l.name AS location_name,
                                (SELECT file_path FROM car_images ci WHERE ci.car_id = c.id ORDER BY ci.is_primary DESC, ci.id ASC LIMIT 1) AS photo,
                                (SELECT COUNT(*) FROM service_bookings b WHERE b.car_id = c.id) AS visits,
                                (SELECT MAX(COALESCE(b.preferred_date, b.booking_date)) FROM service_bookings b WHERE b.car_id = c.id AND b.status IN ('completed','collected')) AS last_service
                           FROM cars c LEFT JOIN locations l ON l.id = c.location_id
                          WHERE c.id IN (" . cpIn($ids) . ") ORDER BY c.make, c.model", $ids);
    foreach ($cars as &$c) $c['role'] = $roles[(int)$c['id']];
    unset($c);
    return $cars;
}

/** [label, tone, icon] for what a car is to the client. */
function caCarRole(string $role): array
{
    return match ($role) {
        'bought'   => ['Bought from us', 'emerald', 'fa-key'],
        'reserved' => ['Reserved', 'violet', 'fa-bookmark'],
        'ordered'  => ['On order', 'sky', 'fa-ship'],
        'selling'  => ['Selling with us', 'amber', 'fa-handshake'],
        default    => ['Their car', 'indigo', 'fa-car'],
    };
}

/**
 * The whole account.
 * @return array<string,mixed>
 */
function caAccount(PDO $db, array $client): array
{
    $id = (int)$client['id'];

    $mInv = clientDocumentMatch($client, 'i', 'customer_name', 'customer_phone', 'customer_email');
    $invoices = caRows($db, "SELECT i.*, c.make, c.model, c.year, c.registration_number
                               FROM invoices i LEFT JOIN cars c ON c.id = i.car_id
                              WHERE " . $mInv['sql'] . " ORDER BY i.date DESC, i.id DESC", $mInv['params']);
    $mQuo = clientDocumentMatch($client, 'q', 'customer_name', 'customer_phone', 'customer_email');
    $quotes = caRows($db, "SELECT q.*, c.make, c.model, c.year, c.registration_number
                             FROM quotations q LEFT JOIN cars c ON c.id = q.car_id
                            WHERE " . $mQuo['sql'] . " ORDER BY q.date DESC, q.id DESC", $mQuo['params']);
    $mBk = clientDocumentMatch($client, 'sb', 'client_name', 'client_phone', 'client_email');
    $bookings = caRows($db, "SELECT sb.*, c.make, c.model, c.year, c.registration_number,
                                    (SELECT wj.status FROM workshop_jobs wj LEFT JOIN quick_assessments qa ON qa.id = wj.quick_assessment_id
                                      WHERE wj.booking_id = sb.id OR qa.service_booking_id = sb.id ORDER BY wj.id DESC LIMIT 1) AS job_status,
                                    (SELECT wj.job_number FROM workshop_jobs wj LEFT JOIN quick_assessments qa ON qa.id = wj.quick_assessment_id
                                      WHERE wj.booking_id = sb.id OR qa.service_booking_id = sb.id ORDER BY wj.id DESC LIMIT 1) AS job_number
                               FROM service_bookings sb LEFT JOIN cars c ON c.id = sb.car_id
                              WHERE " . $mBk['sql'] . " ORDER BY sb.created_at DESC, sb.id DESC", $mBk['params']);
    $mPay = clientDocumentMatch($client, 'p', 'client_name', 'client_phone');
    $payments = caRows($db, "SELECT p.*, i.invoice_number, i.id AS inv_id, sb.booking_number
                               FROM payments p
                          LEFT JOIN invoices i ON i.id = p.invoice_id
                          LEFT JOIN service_bookings sb ON sb.id = p.service_booking_id
                              WHERE " . $mPay['sql'] . " OR i.client_id = ? OR sb.client_id = ?
                           ORDER BY p.payment_date DESC, p.id DESC", array_merge($mPay['params'], [$id, $id]));

    $leads = caRows($db, "SELECT l.*, u.name AS manager_name FROM crm_leads l LEFT JOIN users u ON u.id = l.assigned_to
                           WHERE l.client_id = ? AND l.stage IN ('reserved','import_order','delivered')
                        ORDER BY l.updated_at DESC, l.id DESC", [$id]);
    $sOr = ['cs.client_id = ?']; $sArgs = [$id];
    if (!empty($client['phone'])) { $sOr[] = "REPLACE(cs.buyer_phone,' ','') = ?"; $sArgs[] = str_replace(' ', '', (string)$client['phone']); }
    if (!empty($client['email'])) { $sOr[] = 'LOWER(cs.buyer_email) = ?'; $sArgs[] = strtolower((string)$client['email']); }
    $sales = caRows($db, "SELECT cs.*, c.make, c.model, c.year, c.registration_number, c.chassis_number
                            FROM car_sales cs JOIN cars c ON c.id = cs.car_id
                           WHERE (cs.status IS NULL OR cs.status = 'active') AND (" . implode(' OR ', $sOr) . ")
                        ORDER BY cs.sale_date DESC", $sArgs);
    $cons   = cpConsignments($db, $id);
    $credit = cpCredit($db, $id);

    // ── Purchases and the money on each ──────────────────────────────────
    $creditByLead = [];
    foreach ($credit as $a) if (!empty($a['lead_id'])) $creditByLead[(int)$a['lead_id']] = $a;
    $purchases = [];
    $vehValue = 0.0; $vehPaid = 0.0; $vehBal = 0.0; $chTotal = 0.0; $chPaid = 0.0; $chBal = 0.0;
    $leadIds = [];
    foreach ($leads as $l) {
        $p = cpPurchase($db, $l);
        $leadIds[] = (int)$l['id'];
        $cr = $creditByLead[(int)$l['id']] ?? null;
        $financed = 0.0;
        if ($cr) {
            // What was not put down moved to the finance plan: paid there, owed there.
            $paid = min($p['price'], $p['deposits']); $bal = 0.0; $financed = max(0.0, $p['price'] - $p['deposits']);
        } elseif ($l['stage'] === 'delivered') {
            $paid = $p['price']; $bal = 0.0;
        } else {
            $paid = min($p['price'], $p['deposits']); $bal = max(0.0, $p['price'] - $p['deposits']);
        }
        $p['paid'] = $paid; $p['vehicle_balance'] = $bal; $p['financed'] = $financed; $p['credit'] = $cr;
        $purchases[] = $p;
        $vehValue += $p['price']; $vehPaid += $paid; $vehBal += $bal;
        $chTotal += $p['charge_total']; $chPaid += $p['charge_paid']; $chBal += $p['charge_balance'];
    }
    // Sales from before the CRM tracked them, not tied to any purchase above.
    $legacy = [];
    foreach ($sales as $s) {
        if (!empty($s['lead_id']) && in_array((int)$s['lead_id'], $leadIds, true)) continue;
        $price = (float)$s['sale_price'];
        $paid  = $s['balance_amount'] !== null ? max(0.0, $price - (float)$s['balance_amount'])
               : (($s['payment_status'] ?? '') === 'paid_full' ? $price : (float)($s['deposit_amount'] ?? 0));
        $s['paid'] = $paid; $s['balance'] = max(0.0, $price - $paid);
        $legacy[] = $s;
        $vehValue += $price; $vehPaid += $paid; $vehBal += $s['balance'];
    }

    // Service: what was invoiced, and what was paid. Per invoice, the larger of
    // what the invoice says was paid and the payments recorded against it (the
    // two can drift); plus payments that are not against any invoice listed.
    $svcBilled = 0.0; $svcPaid = 0.0; $linked = [];
    foreach ($payments as $p) {
        if (!caConfirmed($p)) continue;
        $linked[(int)($p['inv_id'] ?? 0)] = ($linked[(int)($p['inv_id'] ?? 0)] ?? 0) + (float)$p['amount'];
    }
    $live = [];
    foreach ($invoices as $i) {
        if ($i['status'] === 'cancelled') continue;
        $live[(int)$i['id']] = true;
        $svcBilled += (float)$i['total'];
        $svcPaid   += max((float)$i['amount_paid'], $linked[(int)$i['id']] ?? 0);
    }
    foreach ($linked as $invId => $amt) if (!isset($live[$invId])) $svcPaid += $amt;
    $today  = (string)cpVal($db, "SELECT CURDATE()", [], date('Y-m-d'));
    $finDue = 0.0; $finPaid = 0.0; $finBal = 0.0; $finOver = 0.0; $finFuture = 0.0;
    foreach ($credit as $a) {
        $finDue += $a['due_total']; $finPaid += $a['paid_total']; $finBal += $a['balance']; $finOver += $a['overdue'];
        $finFuture += caPlanAsAt($a, $today, $today)['future'];
    }

    // ── Receipts: every payment, from every book ─────────────────────────
    $receipts = [];
    foreach ($payments as $p) {
        $receipts[] = ['date' => (string)$p['payment_date'], 'amount' => (float)$p['amount'], 'kind' => 'Service payment',
                       'ref' => (string)$p['payment_number'], 'for' => $p['invoice_number'] ? 'Invoice ' . $p['invoice_number'] : ($p['booking_number'] ? 'Booking ' . $p['booking_number'] : (string)($p['description'] ?? '')),
                       'method' => (string)$p['payment_method'], 'status' => caConfirmed($p) ? 'confirmed' : (string)$p['status'], 'tone' => 'emerald',
                       'href' => ($p['status'] ?? '') !== 'reversed' ? BASE_URL . '/modules/payments/print.php?id=' . (int)$p['id'] : ''];
    }
    foreach ($purchases as $p) {
        $lid = (int)$p['lead']['id'];
        $car = cpCarName($p['car'] ?? []) ?: (string)($p['lead']['interested_in'] ?? '');
        foreach ($p['deposit_rows'] as $d) {
            $receipts[] = ['date' => (string)$d['date'], 'amount' => (float)$d['amount'], 'kind' => $d['what'], 'ref' => '', 'for' => $car,
                           'method' => '', 'status' => 'confirmed', 'tone' => 'violet', 'href' => BASE_URL . '/modules/crm/deposit_receipt.php?lead_id=' . $lid];
        }
        foreach (caRows($db, "SELECT * FROM crm_lead_charge_payments WHERE lead_id = ? AND voided_at IS NULL", [$lid]) as $c) {
            $receipts[] = ['date' => (string)$c['paid_on'], 'amount' => (float)$c['amount'], 'kind' => 'Registration & charges', 'ref' => (string)$c['receipt_number'],
                           'for' => $car, 'method' => (string)$c['method'], 'status' => 'confirmed', 'tone' => 'sky',
                           'href' => BASE_URL . '/modules/crm/charge_receipt.php?id=' . (int)$c['id']];
        }
    }
    foreach ($credit as $a) {
        foreach ($a['payments'] as $p) {
            $receipts[] = ['date' => (string)$p['paid_on'], 'amount' => (float)$p['amount'], 'kind' => 'Finance instalment', 'ref' => (string)$p['receipt_number'],
                           'for' => ($a['reference'] ?: cpCarName($a)), 'method' => (string)$p['method'], 'status' => 'confirmed', 'tone' => 'indigo',
                           'href' => !empty($a['lead_id']) ? BASE_URL . '/modules/crm/credit_receipt.php?lead_id=' . (int)$a['lead_id'] . '&payment_id=' . (int)$p['id'] : ''];
        }
    }
    usort($receipts, static fn($x, $y) => strcmp($y['date'], $x['date']));

    // Twelve months of money received, for the chart.
    $months = [];
    for ($k = 11; $k >= 0; $k--) {
        $m = date('Y-m', strtotime(substr($today, 0, 7) . '-01 -' . $k . ' months'));
        $months[$m] = ['label' => date('M', strtotime($m . '-01')), 'paid' => 0.0];
    }
    foreach ($receipts as $r) {
        if ($r['status'] !== 'confirmed') continue;
        $m = substr($r['date'], 0, 7);
        if (isset($months[$m])) $months[$m]['paid'] += $r['amount'];
    }

    $spent = $svcPaid + $vehPaid + $chPaid + $finPaid;
    $owed  = ($svcBilled - $svcPaid) + $vehBal + $chBal + $finBal;   // below zero: they are in credit

    return [
        'client' => $client, 'cars' => caCars($db, $client, $leads, $sales, $cons),
        'bookings' => $bookings, 'quotes' => $quotes, 'invoices' => $invoices, 'payments' => $payments,
        'receipts' => $receipts, 'leads' => $leads, 'purchases' => $purchases, 'legacy_sales' => $legacy,
        'credit' => $credit, 'consignments' => $cons, 'months' => array_values($months), 'today' => $today,
        'totals' => [
            'service_billed' => $svcBilled, 'service_paid' => $svcPaid, 'service_balance' => $svcBilled - $svcPaid,
            'vehicle_value' => $vehValue, 'vehicle_paid' => $vehPaid, 'vehicle_balance' => $vehBal,
            'charges_total' => $chTotal, 'charges_paid' => $chPaid, 'charges_balance' => $chBal,
            'finance_due' => $finDue, 'finance_paid' => $finPaid, 'finance_balance' => $finBal, 'finance_overdue' => $finOver, 'finance_future' => $finFuture,
            'spent' => $spent, 'owed' => $owed, 'business' => $svcBilled + $vehValue + $chTotal,
        ],
    ];
}

/**
 * On a finance plan, as at a date: what was overdue (instalments due before it,
 * less what had been paid by then) and what had not yet fallen due.
 * @return array{overdue:float, future:float}
 */
function caPlanAsAt(array $a, string $asAt, string $today): array
{
    if ($asAt >= $today) return ['overdue' => (float)$a['overdue'], 'future' => array_sum(array_map(static fn($s) =>
        $s['due_date'] >= $today ? max(0.0, (float)$s['amount'] + (float)($s['penalty_charged'] ?? 0) - (float)$s['amount_paid']) : 0.0, $a['schedule']))];
    $due = 0.0; $all = 0.0; $paid = 0.0;
    foreach ($a['schedule'] as $s) { $v = (float)$s['amount'] + (float)($s['penalty_charged'] ?? 0); $all += $v; if ($s['due_date'] < $asAt) $due += $v; }
    foreach ($a['payments'] as $p) if ((string)$p['paid_on'] <= $asAt) $paid += (float)$p['amount'];
    return ['overdue' => max(0.0, $due - $paid), 'future' => max(0.0, $all - max($due, $paid))];
}

/** A client's standing, from what they have done with us. [label, tone, icon] */
function caTier(float $business): array
{
    if ($business >= 10000000) return ['Platinum client', 'platinum', 'fa-gem'];
    if ($business >= 3000000)  return ['Gold client', 'gold', 'fa-crown'];
    if ($business >= 500000)   return ['Silver client', 'silver', 'fa-medal'];
    return ['Client', 'base', 'fa-user'];
}

/**
 * One ledger for a period: opening balance (everything before $from), the
 * lines inside it with a running balance, and the closing balance.
 * @param array $lines each: date, ref, desc, debit, credit, href?
 */
function caLedger(array $lines, ?string $from, ?string $to): array
{
    usort($lines, static fn($a, $b) => strcmp((string)$a['date'], (string)$b['date']) ?: ($b['debit'] <=> $a['debit']));
    $open = 0.0; $rows = []; $run = 0.0; $dr = 0.0; $cr = 0.0;
    foreach ($lines as $l) {
        $d = substr((string)$l['date'], 0, 10);
        if ($from && $d < $from) { $open += $l['debit'] - $l['credit']; continue; }
        if ($to && $d > $to) continue;
        $rows[] = $l;
    }
    $run = $open;
    $adj = 0.0;
    foreach ($rows as &$r) {
        $run += $r['debit'] - $r['credit']; $r['balance'] = $run; $dr += $r['debit'];
        if (!empty($r['adjust'])) $adj += $r['credit']; else $cr += $r['credit'];
    }
    unset($r);
    // credits: money paid. adjust: credits that are not a payment.
    return ['opening' => $open, 'rows' => $rows, 'debits' => $dr, 'credits' => $cr, 'adjust' => $adj, 'closing' => $run];
}

/**
 * The client's statements for a period, one ledger per account.
 * @return array<int, array{key:string, title:string, sub:string, tone:string, icon:string, ledger:array}>
 */
function caStatementLedgers(PDO $db, array $A, ?string $from, ?string $to): array
{
    $out = [];

    // Service: invoices raised, and the payments against them.
    $lines = []; $byInvoice = [];
    foreach ($A['invoices'] as $i) {
        if ($i['status'] === 'cancelled') continue;
        $lines[] = ['date' => $i['date'] ?: substr((string)$i['created_at'], 0, 10), 'ref' => $i['invoice_number'],
                    'desc' => 'Invoice' . (cpCarName($i) !== '' ? ' · ' . cpCarName($i) : ''), 'debit' => (float)$i['total'], 'credit' => 0.0,
                    'href' => BASE_URL . '/modules/invoices/print.php?id=' . (int)$i['id']];
        $byInvoice[(int)$i['id']] = ['row' => $i, 'linked' => 0.0];
    }
    foreach ($A['payments'] as $p) {
        if (!caConfirmed($p)) continue;
        $lines[] = ['date' => (string)$p['payment_date'], 'ref' => (string)$p['payment_number'],
                    'desc' => 'Payment' . ($p['invoice_number'] ? ' — invoice ' . $p['invoice_number'] : '') . ($p['payment_method'] ? ' · ' . ucwords(str_replace('_', ' ', (string)$p['payment_method'])) : ''),
                    'debit' => 0.0, 'credit' => (float)$p['amount'], 'href' => BASE_URL . '/modules/payments/print.php?id=' . (int)$p['id']];
        if (!empty($p['inv_id']) && isset($byInvoice[(int)$p['inv_id']])) $byInvoice[(int)$p['inv_id']]['linked'] += (float)$p['amount'];
    }
    // Money recorded straight on an invoice, without a payment record behind it.
    foreach ($byInvoice as $x) {
        $gap = (float)$x['row']['amount_paid'] - $x['linked'];
        if ($gap > 0.5) {
            $lines[] = ['date' => $x['row']['date'] ?: substr((string)$x['row']['created_at'], 0, 10), 'ref' => $x['row']['invoice_number'],
                        'desc' => 'Paid on invoice ' . $x['row']['invoice_number'], 'debit' => 0.0, 'credit' => $gap, 'href' => ''];
        }
    }
    if ($lines) $out[] = ['key' => 'service', 'title' => 'Service account', 'sub' => 'Workshop invoices and payments', 'tone' => 'sky', 'icon' => 'fa-screwdriver-wrench', 'ledger' => caLedger($lines, $from, $to)];

    // Each car purchase, and its charges. A car bought on finance is one
    // account from the price to the last instalment: the price, the deposits,
    // any finance charges on the plan, and every instalment paid. What is left
    // is what is still owed on the plan, due or not yet due.
    $onPurchase = [];
    foreach ($A['purchases'] as $p) {
        $l = $p['lead']; $car = cpCarName($p['car'] ?? []) ?: (string)($l['interested_in'] ?: 'Vehicle');
        // The price goes on the account the day the deal began: the first
        // deposit, or for a car on finance the plan or its first payment if
        // either came earlier (so the account never shows paid before bought).
        $dates = array_merge([(string)$l['deposit_date']], array_map(static fn($d) => (string)$d['date'], $p['deposit_rows']));
        if ($p['credit']) {
            $dates[] = (string)$p['credit']['agreement_date'];
            foreach ($p['credit']['payments'] as $py) $dates[] = (string)$py['paid_on'];
        }
        $dates = array_filter($dates);
        $start = $dates ? min($dates) : substr((string)$l['created_at'], 0, 10);
        $vl = [['date' => $start, 'ref' => 'L-' . (int)$l['id'], 'desc' => 'Agreed price · ' . $car, 'debit' => $p['price'], 'credit' => 0.0, 'href' => '']];
        foreach ($p['deposit_rows'] as $d) $vl[] = ['date' => (string)($d['date'] ?: $start), 'ref' => '', 'desc' => $d['what'], 'debit' => 0.0, 'credit' => (float)$d['amount'],
                                                     'href' => BASE_URL . '/modules/crm/deposit_receipt.php?lead_id=' . (int)$l['id']];
        $left  = max(0.0, $p['price'] - $p['deposits']);
        $a     = $p['credit'];
        $title = 'Vehicle purchase';
        $sub   = $car;
        if ($a) {
            $onPurchase[(int)$a['id']] = true;
            $ad  = max($start, (string)($a['agreement_date'] ?: $start));
            $ref = (string)($a['reference'] ?: '#' . $a['id']);
            // The plan repays more than was left (interest, penalties) or less.
            $adj = (float)$a['due_total'] - $left;
            if ($adj > 0.5)      $vl[] = ['date' => $ad, 'ref' => $ref, 'desc' => 'Finance charges on plan ' . $ref, 'debit' => $adj, 'credit' => 0.0, 'href' => ''];
            elseif ($adj < -0.5) $vl[] = ['date' => $ad, 'ref' => $ref, 'desc' => 'Adjustment: plan ' . $ref . ' repays less than the balance', 'debit' => 0.0, 'credit' => -$adj, 'href' => '', 'adjust' => true];
            foreach ($a['payments'] as $py) {
                $vl[] = ['date' => (string)$py['paid_on'], 'ref' => (string)$py['receipt_number'], 'desc' => 'Instalment payment', 'debit' => 0.0, 'credit' => (float)$py['amount'],
                         'href' => BASE_URL . '/modules/crm/credit_receipt.php?lead_id=' . (int)$l['id'] . '&payment_id=' . (int)$py['id']];
            }
            $title = 'Vehicle purchase on finance';
            $sub   = $car . ' · plan ' . $ref;
        } elseif ($l['stage'] === 'delivered' && $left > 0) {
            $vl[] = ['date' => max($start, (string)($l['delivered_at'] ? substr((string)$l['delivered_at'], 0, 10) : $start)), 'ref' => '', 'desc' => 'Balance settled on delivery', 'debit' => 0.0, 'credit' => $left, 'href' => ''];
        }
        $out[] = ['key' => 'vehicle' . (int)$l['id'], 'title' => $title, 'sub' => $sub, 'tone' => 'violet', 'icon' => 'fa-key', 'ledger' => caLedger($vl, $from, $to), 'credit' => $a];

        if ($p['charge_total'] > 0) {
            $cl = [['date' => $start, 'ref' => '', 'desc' => 'Registration & charges · ' . implode(', ', array_map(static fn($c) => $c['item'], $p['charges'])), 'debit' => $p['charge_total'], 'credit' => 0.0, 'href' => '']];
            foreach (cpRows($db, "SELECT * FROM crm_lead_charge_payments WHERE lead_id = ? AND voided_at IS NULL", [(int)$l['id']]) as $c) {
                $cl[] = ['date' => (string)$c['paid_on'], 'ref' => (string)$c['receipt_number'], 'desc' => 'Payment towards charges', 'debit' => 0.0, 'credit' => (float)$c['amount'],
                         'href' => BASE_URL . '/modules/crm/charge_receipt.php?id=' . (int)$c['id']];
            }
            $out[] = ['key' => 'charges' . (int)$l['id'], 'title' => 'Registration & charges', 'sub' => $car, 'tone' => 'teal', 'icon' => 'fa-id-card', 'ledger' => caLedger($cl, $from, $to)];
        }
    }

    // Sales recorded before the CRM tracked purchases: as the sale was written down.
    foreach ($A['legacy_sales'] as $s) {
        $car = cpCarName($s) ?: 'Vehicle';
        $sl = [['date' => (string)$s['sale_date'], 'ref' => (string)$s['sale_number'], 'desc' => 'Vehicle sale · ' . $car, 'debit' => (float)$s['sale_price'], 'credit' => 0.0,
                'href' => BASE_URL . '/modules/sales/view.php?id=' . (int)$s['id']]];
        if ($s['paid'] > 0) $sl[] = ['date' => (string)$s['sale_date'], 'ref' => (string)$s['sale_number'], 'desc' => 'Paid, as recorded on the sale', 'debit' => 0.0, 'credit' => (float)$s['paid'], 'href' => ''];
        $out[] = ['key' => 'sale' . (int)$s['id'], 'title' => 'Vehicle purchase', 'sub' => $car . ' · sale ' . $s['sale_number'], 'tone' => 'violet', 'icon' => 'fa-key', 'ledger' => caLedger($sl, $from, $to)];
    }

    // Finance plans not tied to a purchase above: what is repayable, and the payments.
    foreach ($A['credit'] as $a) {
        if (isset($onPurchase[(int)$a['id']])) continue;
        $ref = (string)($a['reference'] ?: '#' . $a['id']);
        $fl = [['date' => (string)($a['agreement_date'] ?: $a['first_due_date']), 'ref' => $ref, 'desc' => 'Repayable under plan ' . $ref . ' · ' . (int)$a['installments'] . ' instalments',
                'debit' => (float)$a['due_total'], 'credit' => 0.0, 'href' => '']];
        foreach ($a['payments'] as $py) {
            $fl[] = ['date' => (string)$py['paid_on'], 'ref' => (string)$py['receipt_number'], 'desc' => 'Instalment payment', 'debit' => 0.0, 'credit' => (float)$py['amount'],
                     'href' => !empty($a['lead_id']) ? BASE_URL . '/modules/crm/credit_receipt.php?lead_id=' . (int)$a['lead_id'] . '&payment_id=' . (int)$py['id'] : ''];
        }
        $out[] = ['key' => 'credit' . (int)$a['id'], 'title' => 'Finance plan ' . $ref, 'sub' => cpCarName($a) ?: (string)($a['ext_vehicle'] ?? ''),
                  'tone' => 'indigo', 'icon' => 'fa-hand-holding-dollar', 'ledger' => caLedger($fl, $from, $to), 'credit' => $a];
    }
    return $out;
}

/**
 * A statement for a period, worked out: the ledgers, the totals across them,
 * and what of it is overdue or not yet due on finance plans.
 * @return array{A:array, today:string, ledgers:array, S:array, hasAdj:bool, overdue:float, future:float,
 *               period:string, asAt:string, clientNo:string, ref:string}
 */
function caStatement(PDO $db, array $client, ?string $from, ?string $to, ?array $A = null): array
{
    $A       = $A ?? caAccount($db, $client);
    $today   = (string)$A['today'];
    $ledgers = caStatementLedgers($db, $A, $from, $to);
    $fmtD    = static fn(?string $d) => $d ? date('j M Y', strtotime($d)) : '';
    $S = ['opening' => 0.0, 'debits' => 0.0, 'credits' => 0.0, 'adjust' => 0.0, 'closing' => 0.0];
    foreach ($ledgers as $L) foreach ($S as $kk => $_) $S[$kk] += $L['ledger'][$kk];
    $asAt = $to ?: $today;
    $overdue = 0.0; $future = 0.0;
    foreach ($A['credit'] as $a) { $x = caPlanAsAt($a, $asAt, $today); $overdue += $x['overdue']; $future += $x['future']; }
    $id = (int)$client['id'];
    return [
        'A' => $A, 'today' => $today, 'ledgers' => $ledgers, 'S' => $S, 'hasAdj' => $S['adjust'] > 0.5,
        'overdue' => $overdue, 'future' => $future, 'asAt' => $asAt,
        'period' => $from && $to ? $fmtD($from) . ' – ' . $fmtD($to) : ($from ? 'From ' . $fmtD($from) : ($to ? 'Up to ' . $fmtD($to) : 'All transactions')),
        'clientNo' => 'CL-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT),
        'ref' => 'ST-' . $id . '-' . date('Ymd', strtotime($asAt)),
    ];
}

/**
 * E-mails a client their statement for a period, on the letterhead, and
 * records it on their account (Messages).
 * @param array|null $ST  a caStatement() result for the same period, if already worked out
 * @return array{ok:bool, error:string, to:string}
 */
function caEmailStatement(PDO $db, array $client, ?string $from, ?string $to, ?int $by = null, ?array $ST = null, string $event = 'statement'): array
{
    require_once __DIR__ . '/../../includes/client_notify.php';
    require_once __DIR__ . '/../../includes/mailer.php';
    $email = trim((string)$client['email']);
    $avail = cnChannels($client)['email'];
    $id    = (int)$client['id'];
    if (!$avail['ok']) {
        cnLog($db, $id, 'email', $event, 'Your statement of account', 'Statement not sent.', $email, 'skipped', $avail['why'], $by);
        return ['ok' => false, 'error' => $avail['why'], 'to' => $email];
    }

    $ST = $ST ?? caStatement($db, $client, $from, $to);
    $ledgers = $ST['ledgers']; $S = $ST['S']; $period = $ST['period']; $asAt = $ST['asAt'];
    $overdue = $ST['overdue']; $future = $ST['future']; $ref = $ST['ref'];
    $company = (string)getSetting('company_name', 'Mascardi');
    $h    = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $m    = static fn($v) => number_format((float)$v, 2);
    $fmtD = static fn(?string $d) => $d ? date('j M Y', strtotime($d)) : '';
    $row  = static fn($c) => '<td style="padding:7px 10px;border-bottom:1px solid #e2e8f0;' . $c . '">';
    $cell = 'padding:6px 8px;border-bottom:1px solid #e2e8f0';

    $html = '<p>Dear ' . $h(cpFirstName((string)$client['name'])) . ',</p><p>Please find your statement of account with ' . $h($company) . ' below, for <b>' . $h($period) . '</b>.</p>';
    $html .= '<table style="width:100%;border-collapse:collapse;font-size:13px;margin:14px 0"><tr style="background:#1d4ed8;color:#fff">'
           . '<th style="text-align:left;padding:8px 10px">Account</th><th style="text-align:right;padding:8px 10px">Opening</th><th style="text-align:right;padding:8px 10px">Charged</th>'
           . '<th style="text-align:right;padding:8px 10px">Paid</th><th style="text-align:right;padding:8px 10px">Balance</th></tr>';
    foreach ($ledgers as $L) {
        $html .= '<tr>' . $row('') . '<b>' . $h($L['title']) . '</b><br><span style="color:#64748b;font-size:12px">' . $h($L['sub']) . '</span></td>'
               . $row('text-align:right') . $m($L['ledger']['opening']) . '</td>' . $row('text-align:right') . $m($L['ledger']['debits']) . '</td>'
               . $row('text-align:right;color:#047857') . $m($L['ledger']['credits'] + $L['ledger']['adjust']) . '</td>' . $row('text-align:right;font-weight:700') . $m($L['ledger']['closing']) . '</td></tr>';
    }
    $html .= '<tr style="background:#eff6ff;font-weight:800">' . $row('') . 'All accounts (KES)</td>' . $row('text-align:right') . $m($S['opening']) . '</td>'
           . $row('text-align:right') . $m($S['debits']) . '</td>' . $row('text-align:right') . $m($S['credits'] + $S['adjust']) . '</td>' . $row('text-align:right') . $m($S['closing']) . '</td></tr></table>';
    $html .= '<p style="font-size:15px">' . ($S['closing'] > 0.5 ? 'Balance owed as at ' . $h($fmtD($asAt)) . ': <b>KES ' . $m($S['closing']) . '</b>'
           : ($S['closing'] < -0.5 ? 'Your account is in credit by <b>KES ' . $m(-$S['closing']) . '</b>.' : 'Your account is fully settled. Thank you.')) . '</p>';
    if ($overdue > 0.5 || $future > 0.5) $html .= '<p style="color:#475569;font-size:12.5px">Of this, on your finance plan' . (count($ST['A']['credit']) > 1 ? 's' : '') . ': '
        . ($overdue > 0.5 ? '<b style="color:#be123c">KES ' . $m($overdue) . ' overdue</b>' : 'nothing overdue') . ($future > 0.5 ? ', and KES ' . $m($future) . ' in instalments not yet due' : '') . '.</p>';
    foreach ($ledgers as $L) {
        if (!$L['ledger']['rows']) continue;
        $html .= '<h3 style="font-size:14px;margin:20px 0 6px;color:#1d4ed8">' . $h($L['title']) . ' <span style="color:#64748b;font-weight:400">· ' . $h($L['sub']) . '</span></h3>'
               . '<table style="width:100%;border-collapse:collapse;font-size:12.5px"><tr style="background:#f1f5f9;color:#475569">'
               . '<th style="text-align:left;padding:6px 8px">Date</th><th style="text-align:left;padding:6px 8px">Details</th><th style="text-align:right;padding:6px 8px">Charged</th><th style="text-align:right;padding:6px 8px">Paid</th><th style="text-align:right;padding:6px 8px">Balance</th></tr>';
        if ($from) $html .= '<tr><td style="' . $cell . '">' . $h($fmtD($from)) . '</td><td style="' . $cell . '"><i>Opening balance</i></td><td></td><td></td><td style="text-align:right;' . $cell . '">' . $m($L['ledger']['opening']) . '</td></tr>';
        foreach (array_slice($L['ledger']['rows'], 0, 80) as $r) {
            $html .= '<tr><td style="' . $cell . ';white-space:nowrap">' . $h($fmtD((string)$r['date'])) . '</td>'
                   . '<td style="' . $cell . '">' . $h($r['desc']) . ($r['ref'] !== '' ? ' <span style="color:#94a3b8">' . $h($r['ref']) . '</span>' : '') . '</td>'
                   . '<td style="text-align:right;' . $cell . '">' . ($r['debit'] ? $m($r['debit']) : '') . '</td>'
                   . '<td style="text-align:right;' . $cell . ';color:#047857">' . ($r['credit'] ? $m($r['credit']) : '') . '</td>'
                   . '<td style="text-align:right;' . $cell . '">' . $m($r['balance']) . '</td></tr>';
        }
        $html .= '</table>';
    }
    $html .= '<p style="margin-top:20px">You can see your account, invoices and receipts at any time in your client portal.</p>'
           . '<p style="margin-top:14px"><a class="btn" href="' . $h(BASE_URL . '/client/login.php') . '">OPEN MY CLIENT PORTAL</a></p>'
           . '<p style="color:#64748b;font-size:12px;margin-top:18px">If anything on this statement looks wrong, just reply to this e-mail and we will look into it. Reference ' . $h($ref) . '.</p>';
    $subject = 'Your statement of account — ' . $period;
    $res = sendMail($email, (string)$client['name'], $subject, mailTemplate('Statement of account', $html), 'client_statement', $id);
    $ok  = !empty($res['ok']);
    cnLog($db, $id, 'email', $event, $subject, 'Statement for ' . $period . '. Balance ' . ($S['closing'] < -0.5 ? 'in credit KES ' . $m(-$S['closing']) : 'KES ' . $m($S['closing'])) . '.',
          $email, $ok ? 'sent' : 'failed', (string)($res['error'] ?? ''), $by);
    return ['ok' => $ok, 'error' => (string)($res['error'] ?? ''), 'to' => $email];
}

} // function_exists('caAccount')
