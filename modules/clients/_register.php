<?php
/**
 * Every client's money at once, for the client list.
 *
 * caAccount() (_account.php) works out one client in full: every row, every
 * receipt. Run for every client that would be hundreds of queries, so this
 * reads each table once and works the same figures out in PHP, by the same
 * rules, so the list and the account page always agree:
 *
 *   documents  belong to a client by its id, or (older paperwork raised without
 *              picking the client) by the same name and the same phone or
 *              e-mail, exactly as clientDocumentMatch() matches them;
 *   service    per invoice, the larger of what the invoice says was paid and
 *              the payments recorded against it; payments against no listed
 *              invoice count too;
 *   cars       the agreed price vs the deposits; delivered without finance is
 *              settled; on finance, what was not put down moves to the plan;
 *   charges    registration and the like on a purchase, vs paid;
 *   finance    each plan's instalments vs what has been paid on them.
 *
 * Every unpaid amount also gets the date it fell (or falls) due, so balances
 * can be aged: not yet due, 1–30, 31–60, 61–90, over 90 days. (Debtors &
 * collections now lives in the finance portal, modules/finance/debtors.php,
 * and reads the Receivables book instead.)
 *
 *   caRegister($db)            [client id => figures]
 *   caAgeBuckets()             the age groups, in order, with labels
 *   caReminderText(...)        the balance reminder, worded for one client
 *   caSendReminder(...)        sends it on the channels picked, and logs it
 */

require_once __DIR__ . '/_account.php';
require_once __DIR__ . '/../../includes/client_notify.php';

if (!function_exists('caRegister')) {

/** [key => label] for the age groups, oldest last. */
function caAgeBuckets(): array
{
    return ['0' => 'Not yet due', '30' => '1–30 days', '60' => '31–60 days', '90' => '61–90 days', '91' => 'Over 90 days'];
}

/** The age group a due date falls in, as at $today. */
function caAgeKey(?string $due, string $today): string
{
    if (!$due || $due >= $today) return '0';
    $days = (int)floor((strtotime($today) - strtotime(substr($due, 0, 10))) / 86400);
    return $days <= 30 ? '30' : ($days <= 60 ? '60' : ($days <= 90 ? '90' : '91'));
}

/** Lower-case, trimmed: how names and e-mails are compared. */
function caNorm(?string $v): string
{
    return mb_strtolower(trim((string)$v));
}

/** A phone without spaces or dashes: how phones are compared. */
function caPhone(?string $v): string
{
    return str_replace([' ', '-'], '', trim((string)$v));
}

/**
 * The figures for every client.
 * @return array<int, array<string,mixed>>
 */
function caRegister(PDO $db): array
{
    $today = (string)cpVal($db, "SELECT CURDATE()", [], date('Y-m-d'));
    $R = [];
    $byName = [];   // normalised name => [client ids]
    foreach (cpRows($db, "SELECT id, name, email, phone, id_number, status, portal_enabled, portal_last_login, created_at,
                                 (portal_password IS NOT NULL AND portal_password <> '') AS has_pw
                            FROM clients") as $c) {
        $id = (int)$c['id'];
        $R[$id] = [
            'id' => $id, 'name' => (string)$c['name'], 'email' => (string)$c['email'], 'phone' => (string)$c['phone'],
            'id_number' => (string)$c['id_number'], 'status' => (string)($c['status'] ?: 'active'),
            'portal' => !empty($c['portal_enabled']) ? (!empty($c['has_pw']) ? 'active' : 'nopw') : 'off',
            'created_at' => (string)$c['created_at'], 'last_login' => $c['portal_last_login'],
            'cars' => 0, 'bookings' => 0, 'invoices' => 0, 'last_visit' => null, 'last_payment' => null, 'last_reminder' => null,
            'svc_billed' => 0.0, 'svc_paid' => 0.0, 'veh_value' => 0.0, 'veh_paid' => 0.0, 'veh_bal' => 0.0,
            'ch_total' => 0.0, 'ch_paid' => 0.0, 'ch_bal' => 0.0, 'fin_due' => 0.0, 'fin_paid' => 0.0, 'fin_bal' => 0.0, 'fin_over' => 0.0,
            'items' => [],
            '_n' => caNorm($c['name']), '_p' => caPhone($c['phone']), '_e' => caNorm($c['email']),
            '_p_sp' => str_replace(' ', '', (string)$c['phone']), '_e_raw' => strtolower((string)$c['email']),
        ];
        if ($R[$id]['_n'] !== '' && ($R[$id]['_p'] !== '' || $R[$id]['_e'] !== '')) $byName[$R[$id]['_n']][] = $id;
    }
    if (!$R) return [];

    // Which clients a document belongs to: its id, or the same name with the
    // same phone or e-mail when it carries no id.
    $owners = static function ($cid, $name, $phone, $email) use (&$R, $byName): array {
        $out = [];
        $cid = (int)$cid;
        if ($cid > 0 && isset($R[$cid])) $out[$cid] = true;
        if ($cid <= 0) {
            $n = caNorm($name);
            foreach ($byName[$n] ?? [] as $k) {
                $c = $R[$k];
                if (($c['_p'] !== '' && $phone !== null && caPhone($phone) === $c['_p'])
                    || ($c['_e'] !== '' && $email !== null && caNorm($email) === $c['_e'])) $out[$k] = true;
            }
        }
        return array_keys($out);
    };
    $later = static fn(?string $a, ?string $b): ?string => !$a ? $b : (!$b ? $a : max($a, $b));

    // ── Cars on their record ─────────────────────────────────────────────
    $carSets = [];
    foreach (cpRows($db, "SELECT id, client_id, service_client_id FROM cars WHERE client_id > 0 OR service_client_id > 0") as $r) {
        foreach ([(int)$r['client_id'], (int)$r['service_client_id']] as $k) if ($k > 0 && isset($R[$k])) $carSets[$k][(int)$r['id']] = true;
    }
    foreach (cpRows($db, "SELECT client_id, car_id FROM consignments WHERE client_id > 0 AND car_id > 0") as $r) {
        if (isset($R[(int)$r['client_id']])) $carSets[(int)$r['client_id']][(int)$r['car_id']] = true;
    }

    // ── Bookings ─────────────────────────────────────────────────────────
    $bookingOwner = [];
    foreach (cpRows($db, "SELECT id, client_id, client_name, client_phone, client_email, preferred_date, booking_date, created_at FROM service_bookings") as $b) {
        $bookingOwner[(int)$b['id']] = (int)$b['client_id'];
        $d = $b['preferred_date'] ?: $b['booking_date'] ?: substr((string)$b['created_at'], 0, 10);
        foreach ($owners($b['client_id'], $b['client_name'], $b['client_phone'], $b['client_email']) as $k) {
            $R[$k]['bookings']++;
            if ($d && $d <= $today) $R[$k]['last_visit'] = $later($R[$k]['last_visit'], $d);
        }
    }

    // ── Service: invoices and payments ───────────────────────────────────
    $invoices = []; $invOwner = []; $mine = [];
    foreach (cpRows($db, "SELECT id, client_id, customer_name, customer_phone, customer_email, date, due_date, created_at, status, total, amount_paid FROM invoices") as $i) {
        $iid = (int)$i['id'];
        $invoices[$iid] = $i;
        $invOwner[$iid] = (int)$i['client_id'];
        foreach ($owners($i['client_id'], $i['customer_name'], $i['customer_phone'], $i['customer_email']) as $k) {
            $R[$k]['invoices']++;
            if ($i['status'] !== 'cancelled') $mine[$k][$iid] = true;
        }
    }
    $linked = [];   // client => [invoice id (0: none) => confirmed paid]
    foreach (cpRows($db, "SELECT id, client_id, client_name, client_phone, invoice_id, service_booking_id, amount, status, payment_date FROM payments") as $p) {
        $who = $owners($p['client_id'], $p['client_name'], $p['client_phone'], null);
        $inv = (int)$p['invoice_id'];
        if ($inv && !empty($invOwner[$inv]) && isset($R[$invOwner[$inv]])) $who[] = $invOwner[$inv];
        $bk = (int)$p['service_booking_id'];
        if ($bk && !empty($bookingOwner[$bk]) && isset($R[$bookingOwner[$bk]])) $who[] = $bookingOwner[$bk];
        if (!caConfirmed($p)) continue;
        $key = $inv && isset($invoices[$inv]) ? $inv : 0;
        foreach (array_unique($who) as $k) {
            $linked[$k][$key] = ($linked[$k][$key] ?? 0) + (float)$p['amount'];
            $R[$k]['last_payment'] = $later($R[$k]['last_payment'], substr((string)$p['payment_date'], 0, 10));
        }
    }
    foreach ($R as $k => &$c) {
        $credit = 0.0; $svcItems = [];
        foreach (array_keys($mine[$k] ?? []) as $iid) {
            $i = $invoices[$iid];
            $paid = max((float)$i['amount_paid'], $linked[$k][$iid] ?? 0);
            $c['svc_billed'] += (float)$i['total'];
            $c['svc_paid']   += $paid;
            $left = (float)$i['total'] - $paid;
            if ($left > 0.5) $svcItems[] = ['due' => $i['due_date'] ?: ($i['date'] ?: substr((string)$i['created_at'], 0, 10)), 'amt' => $left, 'acct' => 'service'];
            elseif ($left < 0) $credit += -$left;
        }
        foreach ($linked[$k] ?? [] as $iid => $amt) if (!isset($mine[$k][$iid])) { $c['svc_paid'] += $amt; $credit += $amt; }
        // Money paid on account settles the oldest invoices first.
        usort($svcItems, static fn($a, $b) => strcmp((string)$a['due'], (string)$b['due']));
        foreach ($svcItems as $it) {
            $use = min($credit, $it['amt']); $credit -= $use; $it['amt'] -= $use;
            if ($it['amt'] > 0.5) $c['items'][] = $it;
        }
    }
    unset($c);

    // ── Purchases, charges and finance ───────────────────────────────────
    $leads = cpRows($db, "SELECT id, client_id, stage, agreed_sale_price, deposit_amount, deposit_date, due_date, delivered_at, pinned_car_id
                            FROM crm_leads WHERE client_id > 0 AND stage IN ('reserved','import_order','delivered')");
    $pinIds  = array_values(array_unique(array_filter(array_map(static fn($l) => (int)$l['pinned_car_id'], $leads))));
    $pinCars = [];
    if ($pinIds) foreach (cpRows($db, "SELECT id, offer_price, asking_price FROM cars WHERE id IN (" . cpIn($pinIds) . ")", $pinIds) as $r) $pinCars[(int)$r['id']] = $r;
    $charges = [];
    foreach (cpRows($db, "SELECT car_id, SUM(amount) AS t FROM car_charges GROUP BY car_id") as $r) $charges[(int)$r['car_id']] = (float)$r['t'];
    $deps = [];
    foreach (cpRows($db, "SELECT lead_id, SUM(amount) AS t, MAX(deposit_date) AS d FROM crm_lead_deposits WHERE voided_at IS NULL GROUP BY lead_id") as $r) $deps[(int)$r['lead_id']] = $r;
    $chPays = [];
    foreach (cpRows($db, "SELECT lead_id, SUM(amount) AS t, MAX(paid_on) AS d FROM crm_lead_charge_payments WHERE voided_at IS NULL GROUP BY lead_id") as $r) $chPays[(int)$r['lead_id']] = $r;

    $leadOf = [];   // lead id => client id (purchase leads)
    foreach ($leads as $l) if (isset($R[(int)$l['client_id']])) $leadOf[(int)$l['id']] = (int)$l['client_id'];

    // Finance plans: the client's own, or on one of their purchases.
    $plans = []; $planOf = []; $planByLead = [];
    foreach (cpRows($db, "SELECT id, client_id, lead_id FROM credit_agreements ORDER BY agreement_date DESC, id DESC") as $a) {
        $who = [];
        if ((int)$a['client_id'] > 0 && isset($R[(int)$a['client_id']])) $who[] = (int)$a['client_id'];
        if ((int)$a['lead_id'] > 0 && isset($leadOf[(int)$a['lead_id']])) $who[] = $leadOf[(int)$a['lead_id']];
        if (!$who) continue;
        $aid = (int)$a['id'];
        $plans[$aid] = ['due' => 0.0, 'paid' => 0.0, 'over' => 0.0, 'items' => []];
        $planOf[$aid] = array_values(array_unique($who));
        if ((int)$a['lead_id'] > 0) $planByLead[(int)$a['lead_id']][$aid] = true;
    }
    if ($plans) {
        $aids = array_keys($plans);
        foreach (cpRows($db, "SELECT agreement_id, due_date, amount, amount_paid, penalty_charged FROM credit_installments WHERE agreement_id IN (" . cpIn($aids) . ")", $aids) as $s) {
            $P = &$plans[(int)$s['agreement_id']];
            $amt = (float)$s['amount'] + (float)($s['penalty_charged'] ?? 0);
            $P['due'] += $amt; $P['paid'] += (float)$s['amount_paid'];
            $left = $amt - (float)$s['amount_paid'];
            if ($left > 0.009) {
                if ((string)$s['due_date'] < $today) $P['over'] += $left;
                $P['items'][] = ['due' => (string)$s['due_date'], 'amt' => $left, 'acct' => 'finance'];
            }
            unset($P);
        }
        foreach (cpRows($db, "SELECT agreement_id, MAX(paid_on) AS d FROM credit_payments WHERE voided_at IS NULL AND agreement_id IN (" . cpIn($aids) . ") GROUP BY agreement_id", $aids) as $r) {
            foreach ($planOf[(int)$r['agreement_id']] as $k) $R[$k]['last_payment'] = $later($R[$k]['last_payment'], (string)$r['d']);
        }
        foreach ($plans as $aid => $P) foreach ($planOf[$aid] as $k) {
            $R[$k]['fin_due'] += $P['due']; $R[$k]['fin_paid'] += $P['paid']; $R[$k]['fin_bal'] += max(0.0, $P['due'] - $P['paid']); $R[$k]['fin_over'] += $P['over'];
            foreach ($P['items'] as $it) $R[$k]['items'][] = $it;
        }
    }

    $buyLeads = [];   // client => [lead ids]
    foreach ($leads as $l) {
        $lid = (int)$l['id']; $k = $leadOf[$lid] ?? 0;
        if (!$k) continue;
        $buyLeads[$k][$lid] = true;
        $car = (int)$l['pinned_car_id'];
        if ($car) $carSets[$k][$car] = true;
        $price = (float)$l['agreed_sale_price'];
        if ($price <= 0 && $car && isset($pinCars[$car])) $price = (float)((float)$pinCars[$car]['offer_price'] > 0 ? $pinCars[$car]['offer_price'] : $pinCars[$car]['asking_price']);
        $dep = (float)$l['deposit_amount'] + (float)($deps[$lid]['t'] ?? 0);
        foreach ([$l['deposit_date'], $deps[$lid]['d'] ?? null] as $d) if ($d) $R[$k]['last_payment'] = $later($R[$k]['last_payment'], (string)$d);
        $onPlan = false;
        foreach (array_keys($planByLead[$lid] ?? []) as $aid) if (in_array($k, $planOf[$aid], true)) $onPlan = true;
        if ($onPlan)                         { $paid = min($price, $dep); $bal = 0.0; }
        elseif ($l['stage'] === 'delivered') { $paid = $price; $bal = 0.0; }
        else                                 { $paid = min($price, $dep); $bal = max(0.0, $price - $dep); }
        $R[$k]['veh_value'] += $price; $R[$k]['veh_paid'] += $paid; $R[$k]['veh_bal'] += $bal;
        if ($bal > 0.5) $R[$k]['items'][] = ['due' => $l['due_date'] ?: null, 'amt' => $bal, 'acct' => 'vehicle'];
        if ($car) {
            $ct = $charges[$car] ?? 0.0; $cp = (float)($chPays[$lid]['t'] ?? 0);
            if (!empty($chPays[$lid]['d'])) $R[$k]['last_payment'] = $later($R[$k]['last_payment'], (string)$chPays[$lid]['d']);
            $cb = max(0.0, $ct - $cp);
            $R[$k]['ch_total'] += $ct; $R[$k]['ch_paid'] += $cp; $R[$k]['ch_bal'] += $cb;
            if ($cb > 0.5) $R[$k]['items'][] = ['due' => $l['stage'] === 'delivered' && $l['delivered_at'] ? substr((string)$l['delivered_at'], 0, 10) : ($l['due_date'] ?: null),
                                                'amt' => $cb, 'acct' => 'charges'];
        }
    }

    // Sales in the sales book, matched as the account page matches them.
    $phoneIdx = []; $mailIdx = [];
    foreach ($R as $k => $c) {
        if ($c['_p_sp'] !== '') $phoneIdx[$c['_p_sp']][] = $k;
        if ($c['_e_raw'] !== '') $mailIdx[$c['_e_raw']][] = $k;
    }
    foreach (cpRows($db, "SELECT id, car_id, client_id, buyer_phone, buyer_email, sale_price, deposit_amount, balance_amount, payment_status, sale_date, lead_id
                            FROM car_sales WHERE status IS NULL OR status = 'active'") as $s) {
        $who = [];
        if ((int)$s['client_id'] > 0 && isset($R[(int)$s['client_id']])) $who[] = (int)$s['client_id'];
        foreach ($phoneIdx[str_replace(' ', '', (string)$s['buyer_phone'])] ?? [] as $k) if ((string)$s['buyer_phone'] !== '') $who[] = $k;
        foreach ($mailIdx[strtolower((string)$s['buyer_email'])] ?? [] as $k) if ((string)$s['buyer_email'] !== '') $who[] = $k;
        foreach (array_unique($who) as $k) {
            if ((int)$s['car_id']) $carSets[$k][(int)$s['car_id']] = true;
            if ((int)$s['lead_id'] && isset($buyLeads[$k][(int)$s['lead_id']])) continue;
            $price = (float)$s['sale_price'];
            $paid  = $s['balance_amount'] !== null ? max(0.0, $price - (float)$s['balance_amount'])
                   : (($s['payment_status'] ?? '') === 'paid_full' ? $price : (float)($s['deposit_amount'] ?? 0));
            $bal = max(0.0, $price - $paid);
            $R[$k]['veh_value'] += $price; $R[$k]['veh_paid'] += $paid; $R[$k]['veh_bal'] += $bal;
            if ($bal > 0.5) $R[$k]['items'][] = ['due' => (string)$s['sale_date'], 'amt' => $bal, 'acct' => 'vehicle'];
        }
    }

    // When each client was last sent a reminder or a statement.
    cnSchema($db);
    foreach (cpRows($db, "SELECT client_id, MAX(created_at) AS d FROM client_notification_log
                           WHERE status = 'sent' AND event IN ('reminder','statement','invoice_due','monthly_statement') GROUP BY client_id") as $r) {
        if (isset($R[(int)$r['client_id']])) $R[(int)$r['client_id']]['last_reminder'] = (string)$r['d'];
    }

    // ── The figures ──────────────────────────────────────────────────────
    foreach ($R as $k => &$c) {
        $c['cars'] = count($carSets[$k] ?? []);
        $c['svc_bal']  = $c['svc_billed'] - $c['svc_paid'];
        $c['spent']    = $c['svc_paid'] + $c['veh_paid'] + $c['ch_paid'] + $c['fin_paid'];
        $c['owed']     = $c['svc_bal'] + $c['veh_bal'] + $c['ch_bal'] + $c['fin_bal'];
        $c['business'] = $c['svc_billed'] + $c['veh_value'] + $c['ch_total'];
        $c['tier']     = caTier($c['business'])[1];
        $age = array_fill_keys(array_keys(caAgeBuckets()), 0.0);
        $byAcct = ['service' => 0.0, 'vehicle' => 0.0, 'charges' => 0.0, 'finance' => 0.0];
        $oldest = null;
        foreach ($c['items'] as $it) {
            $key = caAgeKey($it['due'], $today);
            $age[$key] += $it['amt'];
            $byAcct[$it['acct']] += $it['amt'];
            if ($key !== '0' && (!$oldest || $it['due'] < $oldest)) $oldest = $it['due'];
        }
        $c['age'] = $age; $c['by_acct'] = $byAcct;
        $c['overdue'] = $age['30'] + $age['60'] + $age['90'] + $age['91'];
        $c['oldest_due'] = $oldest;
        unset($c['items'], $c['_n'], $c['_p'], $c['_e'], $c['_p_sp'], $c['_e_raw']);
    }
    unset($c);
    return $R;
}

/**
 * The balance reminder for one client: [subject, message].
 * @param array $r  the client's figures from caRegister()
 */
function caReminderText(array $r, string $sender = ''): array
{
    $company = (string)getSetting('company_name', 'Mascardi');
    $first   = cpFirstName((string)$r['name']);
    $portal  = BASE_URL . '/client/login.php';
    $over    = (float)($r['overdue'] ?? 0);
    $msg = "Dear {$first},\n\nThis is a friendly reminder that your account with {$company} has a balance of " . money((float)$r['owed'])
         . ($over > 0.5 ? ", of which " . money($over) . " is now overdue" : '') . ".\n\n"
         . "You can see the details, and every receipt, in your client portal: {$portal}\n\n"
         . "If you have already paid, thank you, and please ignore this message. If anything is unclear, just reply and we will help.\n\n"
         . "Kind regards,\n" . ($sender !== '' ? $sender . "\n" : '') . $company;
    return [$over > 0.5 ? 'Your account has an overdue balance' : 'A reminder about your account balance', $msg];
}

/**
 * Sends the balance reminder to one client on the channels asked for.
 * The e-mail carries a button to their portal.
 * @return array<string, array{ok:bool, error:string}>
 */
function caSendReminder(PDO $db, array $client, array $r, array $channels, string $sender = '', string $event = 'reminder', ?int $by = null): array
{
    [$subject, $message] = caReminderText($r, $sender);
    $opts = ['event' => $event];
    if ($by !== null || $event !== 'reminder') $opts['sent_by'] = $by;
    $res = [];
    $rest = array_values(array_diff($channels, ['email']));
    if ($rest) $res += cnSend($db, $client, $subject, $message, $rest, $opts);
    if (in_array('email', $channels, true)) {
        $res += cnSend($db, $client, $subject, $message, ['email'], $opts + ['link_url' => BASE_URL . '/client/login.php', 'link_label' => 'Open my client portal']);
    }
    return $res;
}

} // function_exists('caRegister')
